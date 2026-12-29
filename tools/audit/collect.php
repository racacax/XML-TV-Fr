<?php

/*
 * Channel audit, step 1: for each provider, fetch the list of the channels currently offered and check which channels
 * have programs. Nothing in resources/ is modified. Results are written in var/audit/listings/<provider>.json:
 *   {"hasList": bool, "channels": {"<source id>": {"name": ?string, "listed": bool, "programs": int|null}}}
 * "programs" is null when the check failed (unknown, which is not the same as 0).
 *
 * Usage: php tools/audit/collect.php [orange sfr bouygues telerama mycanal]
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

const ROOT = __DIR__ . '/../..';
const OUTPUT = ROOT . '/var/audit/listings';
// Days checked for programs, relative to today
const DAYS = [0, 2, 6];
const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:148.0) Gecko/20100101 Firefox/148.0';

date_default_timezone_set('Europe/Paris');
ini_set('memory_limit', '2G');

$client = new GuzzleHttp\Client(['timeout' => 90, 'http_errors' => false]);

function request(string $url, array $headers = [], ?string $body = null): ?array
{
    global $client;
    for ($try = 0; $try < 3; $try++) {
        try {
            $response = $client->request($body === null ? 'GET' : 'POST', $url, [
                'headers' => $headers + ['User-Agent' => UA], 'body' => $body,
            ]);
            $content = (string) $response->getBody();
            if ($response->getStatusCode() === 200) {
                $json = json_decode($content, true) ?? json_decode(fixBrokenJson($content), true);
                if (is_array($json)) {
                    return $json;
                }
            }
            fwrite(STDERR, "HTTP {$response->getStatusCode()} on $url\n");
            if ($response->getStatusCode() === 403) {
                return null;
            }
        } catch (GuzzleHttp\Exception\GuzzleException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
        }
        sleep(2 * ($try + 1));
    }

    return null;
}

// Same repair as the SFR provider: quotes are sometimes not escaped
function fixBrokenJson(string $json): string
{
    foreach (['description', 'title', 'longSynopsis'] as $field) {
        $json = preg_replace_callback(
            '/("' . $field . '"\s*:\s*")(.+?)("(?=\s*[},]))/s',
            fn ($m) => $m[1] . preg_replace('/(?<!\\\\)"/', '\\"', $m[2]) . $m[3],
            $json
        ) ?? $json;
    }

    return $json;
}

function day(int $offset): string
{
    return date('Y-m-d', strtotime("$offset day"));
}

function channelList(string $provider): array
{
    return json_decode(file_get_contents(ROOT . "/resources/channel_config/channels_$provider.json"), true);
}

function entry(?string $name, bool $listed, ?int $programs = null): array
{
    return ['name' => $name, 'listed' => $listed, 'programs' => $programs];
}

/** Adds the programs of a day grid, ids of our list which are in neither the list nor a grid get 0 */
function applyGrids(array &$channels, array $grids, array $ourIds): void
{
    foreach ($ourIds as $id) {
        $channels[$id] ??= entry(null, false);
    }
    foreach ($grids as $counts) {
        foreach ($counts as $id => $count) {
            $channels[$id] ??= entry(null, false);
        }
    }
    foreach ($channels as $id => &$channel) {
        $channel['programs'] = array_sum(array_map(fn ($counts) => $counts[$id] ?? 0, $grids));
    }
}

function collectOrange(): array
{
    $base = 'https://rp-ott-mediation-tv.woopic.com/api-gw';
    $list = request("$base/pds/v1/live/ew?everywherePopulation=OTT_Metro&hierarchy=/")['channels'] ?? throw new RuntimeException('no list');
    $channels = [];
    foreach ($list as $c) {
        $channels[(string) $c['idEPG']] = entry($c['name'], true);
    }
    $programsUrl = "$base/live/v3/applications/PC/programs?mco=OFR&period=";
    $grids = [];
    foreach (DAYS as $offset) {
        $programs = request($programsUrl . day($offset)) ?? throw new RuntimeException('no grid');
        $grids[] = array_count_values(array_column($programs, 'channelId'));
    }
    $ourIds = array_map('strval', array_values(channelList('orange')));
    applyGrids($channels, $grids, $ourIds);

    // The full grid could be partial: ask again, by id, for our channels which have nothing
    $empty = array_values(array_filter($ourIds, fn ($id) => $channels[$id]['programs'] === 0));
    foreach (array_chunk($empty, 20) as $chunk) {
        foreach (DAYS as $offset) {
            $programs = request($programsUrl . day($offset) . '&epgIds=' . implode(',', $chunk)) ?? [];
            foreach ($programs as $p) {
                if (isset($p['channelId'])) {
                    $channels[$p['channelId']]['programs']++;
                }
            }
        }
    }

    return [true, $channels];
}

function collectSfr(): array
{
    $list = request('https://ws-backendtv.sfr.fr/sekai-service-plan/public/v2/service-list?app=gen8&device=browser')
        ?? throw new RuntimeException('no list');
    $channels = [];
    foreach ($list as $c) {
        if (!empty($c['epgId'])) {
            $channels[(string) $c['epgId']] = entry($c['name'], true);
        }
    }
    $grids = [];
    foreach (DAYS as $offset) {
        $guide = request('https://static-cdn.tv.sfr.net/data/epg/gen8/guide_web_' . str_replace('-', '', day($offset)) . '.json');
        $grids[] = array_map('count', $guide['epg'] ?? throw new RuntimeException('no grid'));
    }
    applyGrids($channels, $grids, array_map('strval', array_values(channelList('sfr'))));

    return [true, $channels];
}

function collectTelerama(): array
{
    $headers = ['User-Agent' => 'TLR/4.11 (free; fr; ABTest 322) Android/13/33 (tablet; Galaxy Tab S6 Samsung Device)'];
    $grids = [];
    foreach (DAYS as $offset) {
        $grid = request('https://apps.telerama.fr/tlr/v1/free-android-phone/tv-program/grid?date=' . day($offset), $headers);
        $grids[] = array_map(fn ($c) => count($c['broadcasts'] ?? []), $grid['channels'] ?? throw new RuntimeException('no grid'));
    }
    // The API has no channel list, the one of the website does: the logo of each channel is named after its grid id
    global $client;
    $page = (string) $client->get('https://television.telerama.fr/chaine', ['headers' => ['User-Agent' => UA]])->getBody();
    preg_match_all('#/clear-(\d+)\.png" alt="([^"]*)"#', $page, $matches, PREG_SET_ORDER);
    if (!$matches) {
        throw new RuntimeException('no list');
    }
    $channels = [];
    foreach ($matches as [, $id, $name]) {
        $channels[$id] = entry(html_entity_decode($name, ENT_QUOTES), true);
    }
    applyGrids($channels, $grids, array_map('strval', array_values(channelList('telerama'))));

    return [true, $channels];
}

function collectBouygues(): array
{
    $call = function (string $service, array $params): ?array {
        return request(
            'https://api.bgp1.ott.kaltura.com/api_v3/service/' . $service,
            ['Content-Type' => 'application/json'],
            json_encode(['apiVersion' => '5.4.0'] + $params)
        )['result'] ?? null;
    };
    $session = $call('ottUser/action/anonymousLogin', ['partnerId' => 3199])['ks'] ?? throw new RuntimeException('no session');
    $lineup = $call('lineup/action/get', [
        'ks' => $session,
        'pager' => ['objectType' => 'KalturaFilterPager', 'pageSize' => 800, 'pageIndex' => 1],
    ])['objects'] ?? throw new RuntimeException('no list');

    $channels = [];
    foreach ($lineup as $c) {
        $id = (string) ($c['externalEpgIngestId'] ?? '');
        if ($id === '') {
            continue;
        }
        // The API only gives what is on air and after: one request covers the coming week
        $result = $call('asset/action/list', [
            'ks' => $session,
            'filter' => [
                'objectType' => 'KalturaSearchAssetFilter',
                'kSql' => sprintf(
                    "(and asset_type='epg' linear_media_id='%d' start_date>='%d' start_date<='%d')",
                    $c['id'],
                    time(),
                    strtotime('+7 days')
                ),
            ],
            'pager' => ['objectType' => 'KalturaFilterPager', 'pageSize' => 5, 'pageIndex' => 1],
        ]);
        $channels[$id] = entry($c['name'], true, $result === null ? null : (int) ($result['totalCount'] ?? 0));
        usleep(100000);
    }
    foreach (channelList('bouygues') as $id) {
        // Without the channel in the line-up, there is no way to ask for its programs
        $channels[(string) $id] ??= entry(null, false, 0);
    }

    return [true, $channels];
}

/** Source ids are "<region>:<id>" */
function collectMyCanal(): array
{
    $provider = (new ReflectionClass(racacax\XmlTv\Component\Provider\MyCanal::class));
    $zones = $provider->getStaticPropertyValue('OFFER_ZONES');
    // Missing in the provider, value used by https://www.canalplus.com/pf/programme-tv/
    $zones += ['pf' => 'cppyf'];
    $headers = $provider->getStaticPropertyValue('HEADERS');
    $headers['Accept-Encoding'] = 'gzip, deflate';
    $api = 'https://hodor.canalplus.pro/api/v2/mycanal';

    $ours = [];
    foreach (channelList('mycanal') as $c) {
        $ours[$c['region']][] = (string) $c['id'];
    }
    $channels = [];
    foreach ($ours as $region => $ids) {
        fwrite(STDERR, "region $region\n");
        $token = request("$api/authenticate.json/android/6.0?appLocation=$region&offerZone={$zones[$region]}", $headers)['token'] ?? null;
        $grid = $token ? request("$api/epgGrid/$token/day/0?channelImageColor=white&discoverMode=true", $headers) : null;
        if (empty($grid['channels'])) {
            fwrite(STDERR, "region $region skipped: no list\n");

            continue;
        }
        $listed = [];
        foreach ($grid['channels'] as $c) {
            $path = explode('/', explode('/broadcasts/day/', $c['URLChannelSchedule'])[0]);
            $listed[end($path)] = $c['name'];
        }
        foreach (array_unique(array_merge(array_map('strval', array_keys($listed)), $ids)) as $id) {
            $programs = null;
            $failed = false;
            foreach (DAYS as $offset) {
                $day = request("$api/channels/$token/$id/broadcasts/day/$offset", $headers);
                usleep(100000);
                if ($day === null) {
                    $failed = true;

                    continue;
                }
                $programs = array_sum(array_map(fn ($s) => count($s['contents'] ?? []), $day['timeSlices'] ?? []));
                if ($programs > 0) {
                    break;
                }
            }
            // A day which failed may have had programs
            if ($failed && $programs === 0) {
                $programs = null;
            }
            $channels["$region:$id"] = entry($listed[$id] ?? null, isset($listed[$id]), $programs);
        }
    }

    return [true, $channels];
}

$collectors = [
    'orange' => 'collectOrange',
    'sfr' => 'collectSfr',
    'bouygues' => 'collectBouygues',
    'telerama' => 'collectTelerama',
    'mycanal' => 'collectMyCanal',
];
if (!is_dir(OUTPUT)) {
    mkdir(OUTPUT, 0777, true);
}
foreach (array_slice($argv, 1) ?: array_keys($collectors) as $provider) {
    fwrite(STDERR, "== $provider\n");

    try {
        [$hasList, $channels] = $collectors[$provider]();
    } catch (RuntimeException $e) {
        fwrite(STDERR, "$provider failed: {$e->getMessage()}\n");

        continue;
    }
    ksort($channels);
    file_put_contents(
        OUTPUT . "/$provider.json",
        json_encode(['date' => date('c'), 'hasList' => $hasList, 'channels' => $channels], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    );
    $empty = count(array_filter($channels, fn ($c) => $c['programs'] === 0));
    echo "$provider: " . count($channels) . " channels, $empty without programs\n";
}
