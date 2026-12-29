<?php

/*
 * Channel audit: before adding a channel to a provider, check that its programs are those of the providers which
 * already have this XMLTV id. The candidate lines must already be in the channel lists (use a copy of resources/).
 *
 * Usage: php tools/audit/compare.php candidates.json   ([["TF1.fr", "orange"], ...])
 * Writes var/audit/compare.json: for each candidate, the best score against a reference provider.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\Component\ResourcePath;

date_default_timezone_set('Europe/Paris');
ini_set('memory_limit', '-1');
const MAX_REFERENCES = 3;
// Tomorrow and the day after: complete days for every provider
const DAYS = [1, 2];

$classes = [];
foreach (glob(__DIR__ . '/../../src/Component/Provider/*.php') as $file) {
    if (preg_match('/channels_(\w+)\.json/', file_get_contents($file), $m) && !str_starts_with(basename($file), 'Abstract')) {
        $classes[$m[1]] = 'racacax\\XmlTv\\Component\\Provider\\' . basename($file, '.php');
    }
}
$client = new GuzzleHttp\Client(['timeout' => 60]);
$params = ['mycanal_enable_details' => false, 'telerama_enable_details' => false, 'teleloisirs_enable_details' => false,
    'tele7jours_enable_details' => false, 'sudinfo_enable_details' => false, 'telecablesat_enable_details' => false];

function normalize(string $title): string
{
    $title = iconv('UTF-8', 'ASCII//TRANSLIT', mb_strtolower($title)) ?: mb_strtolower($title);

    return preg_replace('/[^a-z0-9]/', '', $title);
}

/** @return list<array{int, string}> */
function programs(string $provider, string $channel): array
{
    static $instances = [], $results = [];
    global $classes, $client, $params;

    return $results["$provider $channel"] ??= (function () use (&$instances, $provider, $channel, $classes, $client, $params) {
        $list = [];
        foreach (DAYS as $day) {
            try {
                $instances[$provider] ??= new $classes[$provider]($client, null, $params);
                $epg = $instances[$provider]->constructEPG($channel, date('Y-m-d', strtotime("+$day day")));
                foreach ($epg ? $epg->getPrograms() : [] as $program) {
                    preg_match('#<title[^>]*>(.*?)</title>#s', $program->asXML(), $m);
                    preg_match('#start="(\d{14} [+-]\d{4})"#', $program->asXML(), $s);
                    $list[] = [DateTime::createFromFormat('YmdHis O', $s[1])->getTimestamp(), normalize(html_entity_decode($m[1] ?? ''))];
                }
            } catch (Throwable $e) {
                fwrite(STDERR, "$provider $channel: {$e->getMessage()}\n");
            }
        }

        return $list;
    })();
}

/** Share of the programs starting at the same time (±5 min), and among all programs, of those with a close title too */
function score(array $candidate, array $reference): array
{
    $times = $titles = 0;
    foreach ($candidate as [$start, $title]) {
        $sameTime = false;
        foreach ($reference as [$otherStart, $otherTitle]) {
            if (abs($start - $otherStart) > 300) {
                continue;
            }
            $sameTime = true;
            similar_text($title, $otherTitle, $percent);
            if ($percent >= 60 || ($title !== '' && $otherTitle !== '' && (str_contains($title, $otherTitle) || str_contains($otherTitle, $title)))) {
                $titles++;

                break;
            }
        }
        $times += $sameTime ? 1 : 0;
    }
    $total = max(1, min(count($candidate), count($reference)));

    return ['times' => (int) round(min(1, $times / $total) * 100), 'titles' => (int) round(min(1, $titles / $total) * 100)];
}

ProviderCache::clearCache();
$candidates = json_decode(file_get_contents($argv[1]), true);
$added = [];
foreach ($candidates as [$channel, $provider]) {
    $added["$provider $channel"] = true;
}
$order = array_unique(array_merge(['orange', 'bouygues', 'sfr', 'mycanal', 'telerama'], array_keys($classes)));
$results = [];
foreach ($candidates as $i => [$channel, $provider]) {
    fwrite(STDERR, ($i + 1) . '/' . count($candidates) . " $provider $channel\n");
    $own = programs($provider, $channel);
    $compared = [];
    foreach ($order as $reference) {
        $list = json_decode(@file_get_contents(ResourcePath::getInstance()->getChannelPath("channels_$reference.json")) ?: '[]', true);
        if ($reference === $provider || !isset($list[$channel]) || isset($added["$reference $channel"]) || !isset($classes[$reference])) {
            continue;
        }
        $other = programs($reference, $channel);
        if (!$other) {
            continue;
        }
        $compared[$reference] = score($own, $other) + ['count' => count($other)];
        if (count($compared) >= MAX_REFERENCES || $compared[$reference]['titles'] >= 80) {
            break;
        }
    }
    // A grid with a single repeated title is filler, it proves nothing and is no fallback
    $distinct = count(array_unique(array_column($own, 1)));
    $results[] = ['channel' => $channel, 'provider' => $provider, 'programs' => count($own), 'distinctTitles' => $distinct, 'compared' => $compared];
}
if (!is_dir(__DIR__ . '/../../var/audit')) {
    mkdir(__DIR__ . '/../../var/audit', 0777, true);
}
file_put_contents(__DIR__ . '/../../var/audit/compare.json', json_encode($results, JSON_PRETTY_PRINT));
