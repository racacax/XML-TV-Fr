<?php

/*
 * Channel audit: check through the provider itself which channels of its list return programs. Works for any provider,
 * without a list of the channels offered (see collect.php for that).
 *
 * Usage: php tools/audit/presence.php <provider> [delay]   (name of channels_<provider>.json)
 * With a delay (seconds between channels), only the channels without programs in the previous run are checked again,
 * slowly: rate limited sites otherwise look like missing channels.
 * Writes var/audit/presence/<provider>.json: {"<XMLTV id>": int|null}, null when the check failed.
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\Component\ResourcePath;

date_default_timezone_set('Europe/Paris');
ini_set('memory_limit', '-1');
// Tomorrow first: a complete day for every provider. The next ones only if nothing was found
const DAYS = [1, 2, 6];

$provider = $argv[1];
$class = null;
foreach (glob(__DIR__ . '/../../src/Component/Provider/*.php') as $file) {
    if (basename($file) !== 'AbstractProvider.php' && str_contains(file_get_contents($file), "channels_$provider.json")) {
        $class = 'racacax\\XmlTv\\Component\\Provider\\' . basename($file, '.php');
    }
}
if ($class === null) {
    fwrite(STDERR, "No provider class uses channels_$provider.json\n");
    exit(1);
}
$params = [];
foreach (['mycanal', 'telerama', 'teleloisirs', 'tele7jours', 'sudinfo', 'telecablesat', 'tivi5mondeusa', 'oqee', 'proximus', 'voo', 'tv5global', 'linternaute', 'nouvelobs', 'ouestfrance', 'tele2semaines', 'tvhebdo'] as $name) {
    $params[$name . '_enable_details'] = false;
}
$channels = array_keys(json_decode(file_get_contents(ResourcePath::getInstance()->getChannelPath("channels_$provider.json")), true));
$output = __DIR__ . "/../../var/audit/presence/$provider.json";
if (!is_dir(dirname($output))) {
    mkdir(dirname($output), 0777, true);
}
ProviderCache::clearCache();
$instance = new $class(new GuzzleHttp\Client(['timeout' => 60]), null, $params);
$delay = (float) ($argv[2] ?? 0);
$results = [];
if ($delay > 0) {
    $results = json_decode(file_get_contents($output), true);
    $channels = array_values(array_filter($channels, fn ($c) => empty($results[$c])));
}
foreach ($channels as $i => $channel) {
    $count = null;
    usleep((int) ($delay * 1e6));
    foreach (DAYS as $day) {
        try {
            $epg = $instance->constructEPG((string) $channel, date('Y-m-d', strtotime("+$day day")));
            $count = max($count ?? 0, $epg ? count($epg->getPrograms()) : 0);
        } catch (Throwable $e) {
            fwrite(STDERR, "$channel: " . get_class($e) . ' ' . $e->getMessage() . "\n");
        }
        if ($count > 0) {
            break;
        }
    }
    $results[$channel] = $count;
    if ($i % 20 === 0 || $i === count($channels) - 1) {
        file_put_contents($output, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        fwrite(STDERR, ($i + 1) . '/' . count($channels) . "\n");
    }
}
echo "$provider: " . count($results) . ' channels, ' . count(array_filter($results, fn ($c) => $c === 0)) . " without programs\n";
