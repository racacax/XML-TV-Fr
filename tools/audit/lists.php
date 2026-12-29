<?php

/*
 * Channel audit: list of the channels offered by the providers not covered by collect.php, then merged with the program
 * check of presence.php into var/audit/listings/<provider>.json. Providers without a usable list keep "hasList": false.
 *
 * Usage: php tools/audit/lists.php [provider ...]   (default: all providers checked by presence.php)
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/lib.php';

const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:148.0) Gecko/20100101 Firefox/148.0';

date_default_timezone_set('Europe/Paris');
ini_set('memory_limit', '-1');
$client = new GuzzleHttp\Client(['timeout' => 90]);

function get(string $url, array $headers = []): string
{
    global $client;
    usleep(200000);

    return (string) $client->get($url, ['headers' => $headers + ['User-Agent' => UA, 'Accept' => 'text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8', 'Accept-Language' => 'fr-FR,fr;q=0.9']])->getBody();
}

function json(string $url, array $headers = []): array
{
    return json_decode(get($url, $headers), true, 512, JSON_THROW_ON_ERROR);
}

/** @return array<string, ?string> source id => name, from the matches of a pattern (group $id, group $name) */
function scrape(string $content, string $pattern, int $id = 1, ?int $name = 2): array
{
    preg_match_all($pattern, $content, $matches, PREG_SET_ORDER);
    $list = [];
    foreach ($matches as $m) {
        $label = $name === null ? null : trim(html_entity_decode(strip_tags($m[$name]), ENT_QUOTES | ENT_HTML5));
        $list[$m[$id]] ??= $label ?: null;
    }

    return $list;
}

$lists = [
    'oqee' => fn () => array_column(array_map(
        fn ($id, $c) => [(string) $id, $c['name'] ?? null],
        array_keys($channels = json('https://api.oqee.net/api/v6/service_plan')['result']['channels']),
        $channels
    ), 1, 0),
    'playtv' => fn () => array_column(json('https://api.playtv.fr/channels')['data'], 'name', 'id'),
    'proximus' => function () {
        $list = [];
        // Pages of 100 channels
        for ($from = 0; $from < 1000; $from += 100) {
            $data = json("https://api.prod-ntvbe.tvapi-web.pickx.be/AGL/1.5/A/FRA/WEB/PXS/TRAY/LIVECHANNELS?from=$from&to=" . ($from + 99), ['Origin' => 'https://tv.pickx.be', 'Referer' => 'https://tv.pickx.be/']);
            foreach ($data['resultObj']['containers'] ?? [] as $c) {
                $list[$c['metadata']['channelId']] = $c['metadata']['channelName'] ?? null;
            }
            if ($from + 100 >= ($data['resultObj']['total'] ?? 0)) {
                break;
            }
        }

        return $list;
    },
    'letelegramme' => function () {
        $list = [];
        foreach ([299, 302] as $listId) {
            $url = 'https://telegramme.libreserviceweb.fr/television/programmes-chaine.html?' . http_build_query(['np_television_fronttvprogramschannelfiltertype' => ['date' => date('Y-m-d'), 'tvChannelListId' => $listId, 'tvChannelId' => 4]]);
            $list += scrape(get($url), '#\[tvChannelId\]"\s+value="(\d+)"[^>]*>\s*<img [^>]*?title="([^"]*)"#');
        }

        return $list;
    },
    // The API only gives ids
    'voo' => fn () => array_fill_keys(array_column(json('https://publisher.voomotion.be/traxis/web/Channels?output=json')['Channels']['Channel'], 'id'), null),
    'virginplus' => function () {
        $headers = ['X-Bell-API-Key' => 'fonse-web-2d842ffc', 'Referer' => 'https://tv.virginplus.ca/guide'];
        $base = 'https://tv.virginplus.ca/api/epg/v3/';
        $version = json($base . 'epgInfo', $headers)['version'];
        $list = [];
        foreach (json("{$base}channels?tvService=volt&epgChannelMap=MAP_TORONTO&epgVersion=$version", $headers) as $c) {
            $list[$c['callSign']] = $c['name'] ?? null;
        }

        return $list;
    },
    'teleboy' => function () {
        preg_match('/tvapiKey:\s*\'([^\']+)\'/', get('https://www.teleboy.ch/fr/'), $key);

        return array_column(json('https://api.teleboy.ch/epg/stations', ['x-teleboy-apikey' => $key[1] ?? ''])['data']['items'], 'name', 'id');
    },
    'teleloisirs' => fn () => scrape(get('https://www.programme-tv.net/_esi/channel-list/?bouquet=perso&modal=0'), '#<a[^>]+href="[^"]*/(programme-[^"/]+\.html)"[^>]*title="([^"]*)"#'),
    'sudinfo' => fn () => scrape(get('https://programmestv.sudinfo.be/'), '#<a title="([^"]*)" data-channel-id="(\d+)"#', 2, 1),
    'ouestfrance' => fn () => scrape(get('https://programmetv.ouest-france.fr/chaines/'), '#/chaines/(programme-tv-[a-z0-9-]+)#', 1, null),
    'nouvelobs' => fn () => scrape(get('https://programme-tv.nouvelobs.com/'), '#/chaine/([a-z0-9-]{2,})/#', 1, null),
    'tele7jours' => fn () => scrape(get('https://www.programme-television.org/tv/chaines'), '#/tv/chaines/([a-z0-9-]+)#', 1, null),
    'tele2semaines' => fn () => scrape(get('https://www.programme.tv/chaine/'), '#href="/chaine/([a-z0-9-]+-\d+)/"#', 1, null),
    'telecablesat' => function () {
        $list = [];
        for ($page = 1; $page <= 40; $page++) {
            $found = scrape(get('https://tv-programme.telecablesat.fr/programmes-tele/?date=' . date('Y-m-d') . "&page=$page"), '#href="/chaine/(\d+)/[^"]*"><img alt="([^"]*)"#');
            if (!array_diff_key($found, $list)) {
                break;
            }
            $list += $found;
            sleep(1);
        }

        return $list;
    },
];

/** Cogeco limits the program details requests: the grid is enough to know which channels have programs */
function cogecoGrid(): array
{
    $url = 'https://tvmds.tvpassport.com/tvmds/cogeco/grid_v3/grid.php?subid=tvpassport&lu=823D&wd=1138&ht=100000&mode=json&style=blue&wid=wh&ch=1&tz=EST5EDT&lang=fr-ca&ctrlpos=top&items=99999&filter=&st=' . time();
    $channels = $numbers = [];
    foreach (array_slice(explode('<!-- channel row -->', json($url)['data']), 1) as $row) {
        preg_match('/tvm_txt_chan_name">(.*?)<\/span>/', $row, $name);
        // Placeholders have an empty program id
        $count = preg_match_all('/prgm_details\(\d+,/', $row);
        $channels[$name[1]] = $count;
        // The provider also accepts the channel number as id
        preg_match('/tvm_txt_chan_num">(.*?)<\/span>/', $row, $number);
        $numbers[str_replace('&nbsp;', '', $number[1] ?? '')] = $count;
    }

    return [$channels, $numbers];
}

$presence = array_map(fn ($f) => basename($f, '.json'), glob(ROOT . '/var/audit/presence/*.json'));
foreach (array_slice($argv, 1) ?: $presence as $provider) {
    $list = [];
    if (isset($lists[$provider])) {
        try {
            $list = $lists[$provider]();
        } catch (Throwable $e) {
            fwrite(STDERR, "$provider list failed: " . substr($e->getMessage(), 0, 200) . "\n");
        }
    }
    $counts = readJson(ROOT . "/var/audit/presence/$provider.json");
    // A whole list without any program means the provider is down or blocks us, not that every channel disappeared
    if (count($counts) > 5 && !array_filter($counts)) {
        fwrite(STDERR, "$provider: no program at all, program check ignored\n");
        $counts = [];
    }
    $channels = [];
    foreach ($list as $id => $name) {
        // Not tested: the program check only covers the channels of our list
        $channels[$id] = ['name' => $name, 'listed' => true, 'programs' => null];
    }
    foreach (readJson(ROOT . "/resources/channel_config/channels_$provider.json") as $xmltvId => $value) {
        $id = sourceId($value);
        $count = $counts[$xmltvId] ?? null;
        $channels[$id] ??= ['name' => null, 'listed' => false, 'programs' => null];
        $channels[$id]['programs'] = $count === null ? $channels[$id]['programs'] : max($count, (int) $channels[$id]['programs']);
    }
    if ($provider === 'cogeco') {
        [$grid, $numbers] = cogecoGrid();
        $ourIds = array_map('sourceId', readJson(ROOT . '/resources/channel_config/channels_cogeco.json'));
        $grid += array_intersect_key($numbers, array_flip($ourIds));
        $list = array_combine(array_keys($grid), array_keys($grid));
        foreach (array_unique(array_merge(array_keys($channels), array_keys($grid))) as $id) {
            $channels[$id] = ['name' => isset($grid[$id]) ? (string) $id : null, 'listed' => isset($grid[$id]), 'programs' => $grid[$id] ?? 0];
        }
    }
    ksort($channels);
    if (!is_dir(ROOT . '/var/audit/listings')) {
        mkdir(ROOT . '/var/audit/listings', 0777, true);
    }
    file_put_contents(
        ROOT . "/var/audit/listings/$provider.json",
        json_encode(['date' => date('c'), 'hasList' => $list !== [], 'channels' => $channels], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    );
    echo "$provider: " . count($list) . ' listed, ' . count(array_intersect_key($channels, $list)) . ' ; ours found in list: '
        . count(array_filter(readJson(ROOT . "/resources/channel_config/channels_$provider.json"), fn ($v) => array_key_exists(sourceId($v), $list))) . '/' . count($counts) . "\n";
}
