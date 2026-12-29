<?php

/*
 * Channel audit, step 2: compare var/audit/listings/*.json (see collect.php) with resources/channel_config/.
 * The comparison is made on the id used by the provider, never on the XMLTV id. Nothing in resources/ is modified.
 * Writes var/audit/report.md and var/audit/channels.csv.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

// Providers whose numeric ids come from the same platform
const SHARED_IDS = ['orange', 'sfr', 'bouygues', 'telerama', 'telecablesat'];

function normalize(?string $name): string
{
    $name = mb_strtolower(str_replace('+', 'plus', $name ?? ''));
    $name = strtr($name, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ç' => 'c']);
    $name = preg_replace('/\b(hd|uhd|4k)\b/', '', $name);

    return preg_replace('/[^a-z0-9]/', '', $name);
}

function similar(string $a, string $b): bool
{
    similar_text($a, $b, $percent);

    return str_contains($a, $b) || str_contains($b, $a) || $percent >= 70;
}

function xmltvIds(array $list): array
{
    $ids = [];
    foreach ($list as $xmltvId => $value) {
        $ids[sourceId($value)][] = $xmltvId;
    }

    return $ids;
}

$infos = readJson(ROOT . '/resources/information/default_channels_infos.json');
$default = readJson(ROOT . '/resources/config/default_channels.json');

$ours = [];
foreach (SHARED_IDS as $provider) {
    $ours[$provider] = xmltvIds(readJson(ROOT . "/resources/channel_config/channels_$provider.json"));
}
$listings = [];
foreach (glob(ROOT . '/var/audit/listings/*.json') as $file) {
    $provider = basename($file, '.json');
    $listings[$provider] = readJson($file);
    $ours[$provider] = xmltvIds(readJson(ROOT . "/resources/channel_config/channels_$provider.json"));
}

// XMLTV ids known by any provider, by normalized name
$byName = [];
foreach (glob(ROOT . '/resources/channel_config/channels_*.json') as $file) {
    foreach (array_keys(readJson($file)) as $xmltvId) {
        $byName[normalize($infos[$xmltvId]['name'] ?? preg_replace('/\.[a-z]+$/i', '', $xmltvId))][$xmltvId] = true;
    }
}

// Pilot providers which currently have programs for an XMLTV id
$working = [];
foreach ($listings as $provider => $listing) {
    foreach ($listing['channels'] as $sourceId => $channel) {
        foreach ($ours[$provider][$sourceId] ?? [] as $xmltvId) {
            if ($channel['programs'] > 0) {
                $working[$xmltvId][$provider] = true;
            }
        }
    }
}

$rows = [];
foreach ($listings as $provider => $listing) {
    $new = [];
    $gone = [];
    foreach ($listing['channels'] as $sourceId => $channel) {
        $sourceId = (string) $sourceId;
        $name = $channel['name'];
        $programs = $channel['programs'];
        if (isset($ours[$provider][$sourceId])) {
            foreach ($ours[$provider][$sourceId] as $xmltvId) {
                $ourName = $infos[$xmltvId]['name'] ?? preg_replace('/\.[a-z]+$/i', '', $xmltvId);
                $status = match (true) {
                    $programs === null => 'non_verifiee',
                    !$channel['listed'] && $programs === 0 => $listing['hasList'] ? 'probablement_disparue' : 'indeterminee',
                    !$channel['listed'] => 'hors_liste_mais_diffuse',
                    $name !== null && !similar(normalize($name), normalize($ourName)) => 'nom_different',
                    $programs === 0 => 'sans_programme',
                    default => 'ok',
                };
                $elsewhere = array_keys(array_diff_key($working[$xmltvId] ?? [], [$provider => true]));
                $rows[] = [
                    'provider' => $provider, 'status' => $status, 'source_id' => $sourceId, 'xmltv_id' => $xmltvId,
                    'our_name' => $ourName, 'provider_name' => $name, 'programs' => $programs,
                    'default' => in_array($xmltvId, $default) || isset($default[$xmltvId]) ? 'oui' : '',
                    'note' => $elsewhere ? 'programmes chez : ' . implode(', ', $elsewhere) : '',
                ];
                if ($status === 'probablement_disparue') {
                    $gone[$xmltvId] = normalize($ourName);
                }
            }
        } elseif ($channel['listed']) {
            $new[$sourceId] = $channel;
        }
    }

    foreach ($new as $sourceId => $channel) {
        $sourceId = (string) $sourceId;
        $name = $channel['name'];
        $notes = [];
        $suggested = [];
        if (in_array($provider, SHARED_IDS)) {
            foreach (SHARED_IDS as $other) {
                foreach ($ours[$other][$sourceId] ?? [] as $xmltvId) {
                    $suggested[$xmltvId] = true;
                }
                $name ??= $listings[$other]['channels'][$sourceId]['name'] ?? null;
            }
            if ($suggested) {
                $notes[] = 'même ID plateforme';
            }
        }
        if (!$suggested && normalize($name) !== '' && isset($byName[normalize($name)])) {
            $suggested = $byName[normalize($name)];
            $notes[] = 'même nom';
        }
        foreach ($gone as $xmltvId => $goneName) {
            if ($goneName !== '' && normalize($name) === $goneName) {
                $notes[] = "ID source changé ? (ancien : $xmltvId)";
            }
        }
        $rows[] = [
            'provider' => $provider, 'status' => 'nouvelle', 'source_id' => $sourceId,
            'xmltv_id' => implode(' ', array_keys($suggested)), 'our_name' => '', 'provider_name' => $name,
            'programs' => $channel['programs'], 'default' => '', 'note' => implode(' ; ', $notes),
        ];
    }
}

if (!$rows) {
    fwrite(STDERR, "Nothing to report: run collect.php or lists.php first\n");
    exit(1);
}

$csv = fopen(ROOT . '/var/audit/channels.csv', 'w');
fputcsv($csv, array_keys($rows[0]), ';', '"', '');
foreach ($rows as $row) {
    fputcsv($csv, $row, ';', '"', '');
}
fclose($csv);

$sections = [
    'probablement_disparue' => 'Probablement disparues (absentes de la liste et sans programme)',
    'indeterminee' => 'Indéterminées (sans programme, pas de liste de chaînes chez ce provider)',
    'nom_different' => 'Nom différent chez le provider (renommage ou ID réattribué ?)',
    'hors_liste_mais_diffuse' => 'Hors liste mais avec des programmes (conservées)',
    'sans_programme' => 'Listées mais sans programme (conservées, pour information)',
    'non_verifiee' => 'Non vérifiées (requête en échec)',
    'nouvelle' => 'Nouvelles (programmes non testés hors des providers pilotes)',
];
$md = '# Audit des chaînes, ' . date('d/m/Y') . "\n\nDétail complet : `channels.csv`. Rien n'a été modifié dans `resources/`.\n\n";
$md .= "Limites : programmes testés à J, J+2 et J+6 (Bouygues : 7 jours à venir). Des chaînes MyCanal hors liste (surtout `mg`) diffusent encore des programmes. "
    . "« Même nom » et « ID source changé ? » sont des indices à confirmer par les programmes.\n\n";
$md .= '| Provider | ' . implode(' | ', array_merge(['ok'], array_keys($sections))) . " |\n|" . str_repeat('---|', count($sections) + 2) . "\n";
$selected = fn (string $provider, string $status) => array_filter(
    $rows,
    fn ($r) => $r['provider'] === $provider && $r['status'] === $status && ($status !== 'nouvelle' || $r['programs'] !== 0)
);
foreach (array_keys($listings) as $provider) {
    $counts = array_map(fn ($status) => count($selected($provider, $status)), array_merge(['ok'], array_keys($sections)));
    $md .= "| $provider | " . implode(' | ', $counts) . " |\n";
}
foreach ($sections as $status => $title) {
    $md .= "\n## $title\n";
    foreach (array_keys($listings) as $provider) {
        $found = $selected($provider, $status);
        if (!$found) {
            continue;
        }
        $md .= "\n### $provider\n\n| ID source | ID XMLTV" . ($status === 'nouvelle' ? ' proposé' : '') . " | Nom chez nous | Nom chez le provider | Sélection par défaut | Note |\n|---|---|---|---|---|---|\n";
        foreach ($found as $r) {
            $cells = [$r['source_id'], $r['xmltv_id'], $r['our_name'], $r['provider_name'], $r['default'], $r['note']];
            $md .= '| ' . implode(' | ', array_map(fn ($c) => str_replace('|', '\\|', (string) $c), $cells)) . " |\n";
        }
    }
}
file_put_contents(ROOT . '/var/audit/report.md', $md);
echo implode("\n", array_slice(explode("\n", $md), 6, count($listings) + 2)) . "\n";
