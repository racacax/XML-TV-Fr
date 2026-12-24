<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Provider;

use GuzzleHttp\Client;
use racacax\XmlTv\Component\ProviderInterface;
use racacax\XmlTv\Component\ResourcePath;
use racacax\XmlTv\ValueObject\Channel;
use racacax\XmlTv\ValueObject\Program;

/*
 * Bouygues Telecom TV guide, from the Kaltura platform used by B.tv (https://www.bouyguestelecom.fr/tv-direct/).
 *
 * It is read with an anonymous session, which only gives the programs from the one currently on air onwards: past days
 * are not available, and today is only returned if the guide is still complete (see MISSING_START_TOLERANCE).
 *
 * The values of the channel list are the EPG ids of the line-up (externalEpgIngestId).
 */
class Bouygues extends AbstractProvider implements ProviderInterface
{
    private const API_URL = 'https://api.bgp1.ott.kaltura.com/api_v3/service/';
    private const PARTNER_ID = 3199;
    // A day already begun whose first program starts later than this after midnight has lost its beginning
    private const MISSING_START_TOLERANCE = '+2 hours';
    private const RATINGS = ['CSA2' => '-10', 'CSA3' => '-12', 'CSA4' => '-16', 'CSA5' => '-18'];

    public function __construct(Client $client, ?float $priority = null)
    {
        parent::__construct($client, ResourcePath::getInstance()->getChannelPath('channels_bouygues.json'), $priority ?? 0.9);
    }

    public function constructEPG(string $channel, string $date): Channel|bool
    {
        $channelObj = parent::constructEPG($channel, $date);
        if (!$this->channelExists($channel)) {
            return false;
        }
        [$minDate, $maxDate] = $this->getMinMaxDate($date);

        $session = $this->call('ottUser/action/anonymousLogin', ['partnerId' => self::PARTNER_ID])['ks'] ?? null;
        if (empty($session)) {
            return false;
        }
        $mediaId = $this->getMediaId($session, (string) $this->channelsList[$channel]);
        if ($mediaId === null) {
            return false;
        }

        $programs = $this->call('asset/action/list', [
            'ks' => $session,
            'filter' => [
                'objectType' => 'KalturaSearchAssetFilter',
                'kSql' => sprintf(
                    "(and asset_type='epg' linear_media_id='%d' start_date>='%d' start_date<='%d')",
                    $mediaId,
                    $minDate->getTimestamp(),
                    $maxDate->getTimestamp()
                ),
                'orderBy' => 'START_DATE_ASC',
            ],
            'pager' => ['objectType' => 'KalturaFilterPager', 'pageSize' => 500, 'pageIndex' => 1],
        ])['objects'] ?? [];

        if (empty($programs)) {
            return false;
        }
        if ($minDate->getTimestamp() <= time() && $programs[0]['startDate'] > $minDate->modify(self::MISSING_START_TOLERANCE)->getTimestamp()) {
            return false;
        }

        foreach ($programs as $program) {
            $channelObj->addProgram($this->createProgram($program));
        }

        return $channelObj;
    }

    private function createProgram(array $data): Program
    {
        $meta = fn (string $key) => $data['metas'][$key]['value'] ?? null;
        $tags = fn (string $key): array => array_column($data['tags'][$key]['objects'] ?? [], 'value');

        $program = Program::withTimestamp($data['startDate'], $data['endDate']);
        $program->addTitle($data['name']);
        $program->addSubTitle($meta('secondaryTitle'));
        $program->addDesc(($data['description'] ?? null) ?: $meta('shortDescription'));
        foreach (array_unique(array_merge(array_slice($tags('genre'), 0, 1), array_slice($tags('subGenre'), 0, 1))) as $category) {
            $program->addCategory($category);
        }
        foreach ($tags('castCrew') as $person) {
            // Name|Role|Order|Character
            [$name, $role] = array_pad(explode('|', $person), 2, '');
            $program->addCredit($name, $this->getCreditType($role));
        }
        if ($meta('EpisodeNumber') > 0) {
            $program->setEpisodeNum($meta('SeasonNumber'), $meta('EpisodeNumber'));
        }
        foreach ($data['images'] ?? [] as $image) {
            if (($image['imageTypeName'] ?? null) === 'PIC_LANDSCAPE') {
                $program->addIcon($image['url'] . '/width/640/height/360');

                break;
            }
        }
        $program->setRating(self::RATINGS[$tags('ParentalRating')[0] ?? ''] ?? 'Tout public');
        if (in_array('SME', $tags('subtitles'))) {
            $program->addSubtitles('teletext');
        }
        if ($meta('countryOfOrigin')) {
            $program->setCountry($meta('countryOfOrigin'), 'fr');
        }
        if ($meta('year')) {
            $program->setDate((string) $meta('year'));
        }

        return $program;
    }

    private function getMediaId(string $session, string $epgId): ?int
    {
        $channels = $this->call('lineup/action/get', [
            'ks' => $session,
            'pager' => ['objectType' => 'KalturaFilterPager', 'pageSize' => 800, 'pageIndex' => 1],
        ])['objects'] ?? [];

        foreach ($channels as $channel) {
            if ((string) ($channel['externalEpgIngestId'] ?? '') === $epgId) {
                return (int) $channel['id'];
            }
        }

        return null;
    }

    /**
     * Identical requests are only sent once per run (HTTP cache), so the session and the line-up are shared
     */
    private function call(string $service, array $params): array
    {
        $body = json_encode(['apiVersion' => '5.4.0'] + $params);
        $content = $this->getContentFromURL(self::API_URL . $service, ['Content-Type' => 'application/json'], false, false, $body);

        return json_decode($content, true)['result'] ?? [];
    }

    private function getCreditType(string $type): string
    {
        return match ($type) {
            'Acteur' => 'actor',
            'Réalisateur' => 'director',
            'Scénariste' => 'writer',
            'Producteur' => 'producer',
            'Musique' => 'composer',
            'Créateur' => 'editor',
            'Présentateur', 'Présentateur vedette', 'Autre présentateur' => 'presenter',
            'Commentateur' => 'commentator',
            default => 'guest',
        };
    }
}
