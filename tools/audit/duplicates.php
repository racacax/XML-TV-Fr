<?php

/*
 * Channel audit: find XMLTV ids which are the same channel, by comparing three days of programs of every
 * French-speaking channel with all the others.
 *
 * Usage: php tools/audit/duplicates.php
 * Writes var/audit/grids.json (the grid used for each id, kept to resume) and var/audit/duplicates.json.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\Component\ResourcePath;

date_default_timezone_set('Europe/Paris');
ini_set('memory_limit', '-1');
const DAYS = [1, 2, 3];
const SUFFIXES = '/\.(fr|be|ch|frdrom)$/';
// Cogeco (one request per program) and TVHebdo (Canadian IPs only) are left out
const ORDER = ['orange', 'bouygues', 'sfr', 'mycanal', 'telerama', 'teleboy', 'proximus', 'oqee', 'playtv', 'srgssr',
    'teleloisirs', 'nouvelobs', 'francetv', '6play', 'sudinfo', 'ouestfrance', 'letelegramme', 'tele7jours', 'telecablesat'];
const OUTPUT = __DIR__ . '/../../var/audit/';
if (!is_dir(OUTPUT)) {
    mkdir(OUTPUT, 0777, true);
}

function normalize(string $title): string
{
    $title = iconv('UTF-8', 'ASCII//TRANSLIT', mb_strtolower($title)) ?: mb_strtolower($title);

    return preg_replace('/[^a-z0-9]/', '', $title);
}

$classes = [];
foreach (glob(__DIR__ . '/../../src/Component/Provider/*.php') as $file) {
    if (preg_match('/channels_(\w+)\.json/', file_get_contents($file), $m) && !str_starts_with(basename($file), 'Abstract')) {
        $classes[$m[1]] = 'racacax\\XmlTv\\Component\\Provider\\' . basename($file, '.php');
    }
}
$lists = [];
foreach (ORDER as $provider) {
    $path = ResourcePath::getInstance()->getChannelPath("channels_$provider.json");
    if (isset($classes[$provider]) && is_file($path)) {
        $lists[$provider] = json_decode(file_get_contents($path), true);
    }
}
$ids = array_values(array_filter(array_keys(array_merge(...array_values($lists))), fn ($id) => preg_match(SUFFIXES, $id)));
sort($ids);

$client = new GuzzleHttp\Client(['timeout' => 60]);
$params = array_fill_keys(array_map(fn ($p) => "{$p}_enable_details", array_keys($lists)), false);
ProviderCache::clearCache();
$grids = is_file(OUTPUT . 'grids.json') ? json_decode(file_get_contents(OUTPUT . 'grids.json'), true) : [];
$instances = [];
foreach ($ids as $i => $id) {
    if (isset($grids[$id])) {
        continue;
    }
    $grids[$id] = ['provider' => null, 'programs' => []];
    foreach ($lists as $provider => $list) {
        if (!isset($list[$id])) {
            continue;
        }
        $programs = [];
        foreach (DAYS as $day) {
            try {
                $instances[$provider] ??= new $classes[$provider]($client, null, $params);
                $epg = $instances[$provider]->constructEPG($id, date('Y-m-d', strtotime("+$day day")));
                foreach ($epg ? $epg->getPrograms() : [] as $program) {
                    $xml = $program->asXML();
                    preg_match('#<title[^>]*>(.*?)</title>#s', $xml, $title);
                    preg_match('#start="(\d{14} [+-]\d{4})"#', $xml, $start);
                    $programs[] = [DateTime::createFromFormat('YmdHis O', $start[1])->getTimestamp(), html_entity_decode($title[1] ?? '')];
                }
            } catch (Throwable $e) {
                fwrite(STDERR, "$provider $id: {$e->getMessage()}\n");
            }
            // No need to ask for the other days when the first one is empty
            if (!$programs) {
                break;
            }
        }
        if ($programs) {
            $grids[$id] = ['provider' => $provider, 'programs' => $programs];

            break;
        }
    }
    if ($i % 20 === 0) {
        fwrite(STDERR, ($i + 1) . '/' . count($ids) . " $id\n");
        file_put_contents(OUTPUT . 'grids.json', json_encode($grids));
    }
}
file_put_contents(OUTPUT . 'grids.json', json_encode($grids));

// Grids which are too short or only repeat one or two titles prove nothing
$usable = [];
$index = [];
foreach ($grids as $id => $grid) {
    $programs = array_map(fn ($p) => [$p[0], normalize($p[1])], $grid['programs']);
    if (count($programs) < 10 || count(array_unique(array_column($programs, 1))) < 4) {
        continue;
    }
    $usable[$id] = $programs;
    foreach ($programs as [$start, $title]) {
        $index[$title][] = [$id, $start];
    }
}

// First pass on identical titles, to only score the pairs which have something in common
$common = [];
foreach ($usable as $id => $programs) {
    foreach ($programs as [$start, $title]) {
        $seen = [];
        foreach ($index[$title] as [$other, $otherStart]) {
            if (strcmp($id, $other) < 0 && abs($start - $otherStart) <= 300 && !isset($seen[$other])) {
                $seen[$other] = true;
                $common["$id $other"] = ($common["$id $other"] ?? 0) + 1;
            }
        }
    }
}

$pairs = [];
foreach ($common as $key => $count) {
    [$a, $b] = explode(' ', $key);
    [$short, $long] = count($usable[$a]) <= count($usable[$b]) ? [$a, $b] : [$b, $a];
    if ($count / count($usable[$short]) < 0.2) {
        continue;
    }
    $matched = 0;
    foreach ($usable[$short] as [$start, $title]) {
        foreach ($usable[$long] as [$otherStart, $otherTitle]) {
            similar_text($title, $otherTitle, $percent);
            if (abs($start - $otherStart) <= 300 && $percent >= 80) {
                $matched++;

                break;
            }
        }
    }
    $score = (int) round($matched / count($usable[$short]) * 100);
    if ($score >= 50) {
        $pairs[] = ['a' => $a, 'b' => $b, 'score' => $score, 'programs' => [count($usable[$a]), count($usable[$b])],
            'providers' => [$grids[$a]['provider'], $grids[$b]['provider']]];
    }
}
usort($pairs, fn ($x, $y) => $y['score'] <=> $x['score']);
file_put_contents(OUTPUT . 'duplicates.json', json_encode($pairs, JSON_PRETTY_PRINT));
fwrite(STDERR, count($ids) . ' ids, ' . count($usable) . ' usable grids, ' . count($pairs) . " pairs\n");
