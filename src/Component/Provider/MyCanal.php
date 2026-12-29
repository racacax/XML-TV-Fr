<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Provider;

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use racacax\XmlTv\Component\Exception\ProviderBlockedException;
use racacax\XmlTv\Component\Exception\ProviderTokenException;
use racacax\XmlTv\Component\ProviderInterface;
use racacax\XmlTv\Component\ResourcePath;
use racacax\XmlTv\ValueObject\Channel;
use racacax\XmlTv\ValueObject\Program;

// Edited by lazel from https://github.com/lazel/XML-TV-Fr/blob/master/classes/MyCanal.php
class MyCanal extends AbstractProvider implements ProviderInterface
{
    protected static array $apiKey = [];
    protected string $region = 'fr';
    protected bool $enableDetails;
    private static array $HEADERS = [
        'User-Agent' => 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:148.0) Gecko/20100101 Firefox/148.0',
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language' => 'fr-FR,fr-CA;q=0.9,en;q=0.8,en-US;q=0.7',
        'Accept-Encoding' => 'gzip, deflate, br, zstd',
        'Sec-GPC' => '1',
        'Connection' => 'keep-alive',
        'Upgrade-Insecure-Requests' => '1',
        'Sec-Fetch-Dest' => 'document',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-User' => '?1',
        'Priority' => 'u=0, i'];

    private const CREDIT_TYPES = [
        'de' => 'director',
        'avec' => 'actor',
        'produit par' => 'producer',
        'présenté par' => 'presenter',
        'musique' => 'composer',
        'scénario' => 'writer',
        'auteur' => 'writer',
    ];

    private static array $OFFER_ZONES = [
        'fr' => 'cpfra',
        'bj' => 'cpafr',
        'bf' => 'cpafr',
        'bi' => 'cpafr',
        'cm' => 'cpafr',
        'cv' => 'cpafr',
        'cg' => 'cpafr',
        'ci' => 'cpafr',
        'dj' => 'cpafr',
        'ga' => 'cpafr',
        'gm' => 'cpafr',
        'gh' => 'cpafr',
        'gp' => 'cpant',
        'gn' => 'cpafr',
        'gw' => 'cpafr',
        'gq' => 'cpafr',
        'gf' => 'cpant',
        'mg' => 'cpmdg',
        'ml' => 'cpafr',
        'mq' => 'cpant',
        'mu' => 'cpmus',
        'mr' => 'cpafr',
        'yt' => 'cpreu',
        'nc' => 'cpncl',
        'ne' => 'cpafr',
        'pf' => 'cppyf',
        'pl' => 'cppol',
        'cf' => 'cpafr',
        'cd' => 'cpafr',
        're' => 'cpreu',
        'rw' => 'cpafr',
        'bl' => 'cpant',
        'mf' => 'cpant',
        'sn' => 'cpafr',
        'sl' => 'cpafr',
        'ch' => 'cpche',
        'td' => 'cpafr',
        'tg' => 'cpafr',
        'wf' => 'cpncl'
    ];
    public function __construct(Client $client, ?float $priority = null, array $extraParam = [])
    {
        if (isset($extraParam['mycanal_enable_details'])) {
            $this->enableDetails = $extraParam['mycanal_enable_details'];
        } else {
            $this->enableDetails = true;
        }
        parent::__construct($client, ResourcePath::getInstance()->getChannelPath('channels_mycanal.json'), $priority ?? 0.7);
    }

    private const EXPECTED_KEYS = ['timeSlices', 'detail', 'token'];

    /**
     * MyCanal is behind a WAF which answers with an "Access Denied" page (HTTP 403) when it dislikes the IP.
     */
    public function isBlockedResponse(int $status, string $body): bool
    {
        if ($status === 403) {
            return true;
        }
        if (stripos($body, 'Access Denied') === false) {
            return false;
        }
        $json = json_decode($body, true);

        // The phrase alone proves nothing (a title or synopsis can contain it): only a body
        // without any key a real answer carries (grid, details, token) is a block
        return !is_array($json) || count(array_intersect_key($json, array_flip(self::EXPECTED_KEYS))) === 0;
    }

    /**
     * @throws ProviderTokenException if the token can't be retrieved. Not counted as a provider block.
     */
    public function getApiKey()
    {
        if (!isset(self::$apiKey[$this->region])) {
            try {
                $result = $this->getContentFromURL('https://hodor.canalplus.pro/api/v2/mycanal/authenticate.json/android/6.0?appLocation='.$this->region.'&offerZone='.self::$OFFER_ZONES[$this->region], self::$HEADERS, true);
            } catch (ProviderBlockedException $e) {
                throw new ProviderTokenException('Impossible to retrieve MyCanal API Key (access denied)', 0, $e);
            }
            $token = @json_decode($result, true)['token'];
            if (empty($token)) {
                throw new ProviderTokenException('Impossible to retrieve MyCanal API Key');
            }
            self::$apiKey[$this->region] = $token;
        }

        return self::$apiKey[$this->region];
    }

    private function getProgramList(Channel $channelObj, string $date): array
    {
        $programList = [];
        $lastIndex = -1;
        [$minStart, $maxStart] = $this->getMinMaxDate($date);
        $startDate = (new \DateTimeImmutable($date))->modify('-1 day');
        while (true) {
            $this->setStatus('Délimitation des programmes');
            $url = $this->generateUrl($channelObj, $startDate);
            $json = @json_decode($this->getContentFromURL($url, self::$HEADERS), true);
            if (empty($json['timeSlices'])) {
                return $programList;
            }
            $programsSummary = [];
            foreach ($json['timeSlices'] as $section) {
                $programsSummary = array_merge($programsSummary, $section['contents']);
            }
            if (count($programsSummary) == 0) {
                return $programList;
            }
            // Some channels have programs out of order, end times are deduced from the next start
            usort($programsSummary, fn (array $a, array $b) => $a['startTime'] <=> $b['startTime']);
            foreach ($programsSummary as $program) {
                $startTime = new DateTimeImmutable('@'.($program['startTime'] / 1000));
                if ($lastIndex >= 0) {
                    $programList[$lastIndex]['endTime'] = $startTime;
                }
                if ($startTime >= $minStart && $startTime <= $maxStart) {
                    $lastIndex++;
                    $programList[] = [
                        'startTime'     => $startTime,
                        'title'         => $program['title'],
                        'subTitle'      => @$program['subtitle'] ?? null,
                        'URLPage'       => $program['onClick']['URLPage']
                    ];
                } elseif ($startTime > $maxStart) {
                    return $programList;
                }
            }
            $startDate = $startDate->modify('+1 day');
        }
    }

    private function fetchDetails(array &$programList): void
    {
        $count = count($programList);
        $promises = [];
        $blocked = false;
        foreach ($programList as $index => $program) {
            $percent = round($index * 100 / $count, 2) . ' %';
            $this->setStatus($percent);
            $url = $program['URLPage'];
            $promises[] = $this->client->requestAsync('GET', $url, ['headers' => self::$HEADERS])->then(function ($response) use (&$programList, &$blocked, $index) {
                $content = $response->getBody()->getContents();
                if ($this->isBlockedResponse($response->getStatusCode(), $content)) {
                    $blocked = true;

                    return;
                }
                $detail = json_decode($content, true);
                $programList[$index]['title'] = @$detail['detail']['informations']['title'] ?? $programList[$index]['title'] ?? 'Aucun titre';
                $programList[$index]['subTitle'] = @$detail['episodes']['contents'][0]['subtitle'] ?? $programList[$index]['subTitle'];
                $programList[$index]['description'] = @$detail['episodes']['contents'][0]['summary'] ?? @$detail['detail']['informations']['summary'];
                $programList[$index]['season'] = @$detail['detail']['selectedEpisode']['seasonNumber'];
                $programList[$index]['episode'] = @$detail['detail']['selectedEpisode']['episodeNumber'];
                $programList[$index]['genre'] = @$detail['tracking']['dataLayer']['genre'];
                $programList[$index]['genreDetailed'] = @$detail['tracking']['dataLayer']['subgenre'];
                $programList[$index]['closedCaptioning'] = @$detail['detail']['informations']['closedCaptioning'];
                $programList[$index]['reviews'] = @$detail['detail']['informations']['reviews'];
                $programList[$index]['productionYear'] = @$detail['detail']['informations']['productionYear'];
                $programList[$index]['personnalities'] = @$detail['detail']['informations']['personnalities'];

                $icon = $detail['episodes']['contents'][0]['URLImage'] ?? @$detail['detail']['informations']['URLImage'];
                $icon = str_replace(['{resolutionXY}', '{imageQualityPercentage}'], ['640x360', '80'], $icon ?? '');
                $programList[$index]['icon'] = $icon;
                $programList[$index]['year'] = @$detail['detail']['informations']['productionYear'];
                $parentalRating = $detail['episodes']['contents'][0]['parentalRatings'][0]['value'] ?? @$detail['detail']['informations']['parentalRatings'][0]['value'];
                $csa = match ($parentalRating) {
                    '2' => '-10',
                    '3' => '-12',
                    '4' => '-16',
                    '5' => '-18',
                    default => 'Tout public',
                };
                $programList[$index]['csa'] = $csa;
            });
            usleep(100000); # To avoid rate limit
        }

        try {
            Utils::all($promises)->wait();
        } catch (\Throwable $t) {
            ##return false; We allow failures on details
        }
        if ($blocked) {
            // Never keep programs without details because of a block: the whole day will be retried
            throw new ProviderBlockedException('MyCanal blocked while fetching program details');
        }
    }

    /**
     * Converts the people of a program ("De :" => director, "Avec :" => actors, ...) into credits.
     * Roles without equivalent in XMLTV (choreography, voices, ...) are ignored.
     * @param array<int, array{prefix?: string, personnalitiesList?: array<int, array{title?: string}>}> $personnalities
     * @return array<int, array{string, string}> List of [name, credit type]
     */
    public static function getCredits(array $personnalities): array
    {
        $credits = [];
        foreach ($personnalities as $category) {
            $role = mb_strtolower(trim(rtrim(trim($category['prefix'] ?? ''), ':')));
            $type = self::CREDIT_TYPES[$role] ?? null;
            foreach ($category['personnalitiesList'] ?? [] as $person) {
                if ($type !== null && !empty($person['title'])) {
                    $credits[] = [$person['title'], $type];
                }
            }
        }

        return $credits;
    }

    public function constructEPG(string $channel, string $date): Channel | bool
    {
        $channelObj = parent::constructEPG($channel, $date);
        if (!$this->channelExists($channel)) {
            return false;
        }
        $this->region = $this->channelsList[$channel]['region'];

        $programList = $this->getProgramList($channelObj, $date);

        if ($this->enableDetails) {
            $this->fetchDetails($programList);
        }

        foreach ($programList as $program) {
            $programObj = new Program($program['startTime'], $program['endTime']);
            $programObj->addTitle($program['title']);
            $programObj->addSubTitle(@$program['subTitle']);
            $programObj->addDesc(@$program['description']);
            $programObj->setEpisodeNum(@$program['season'], @$program['episode']);
            $programObj->addCategory(@$program['genre']);
            $programObj->addCategory(@$program['genreDetailed']);
            $programObj->addIcon(@$program['icon']);
            $programObj->setRating(@$program['csa']);
            if (@$program['productionYear']) {
                $programObj->setDate(strval($program['productionYear']));
            }
            foreach (self::getCredits($program['personnalities'] ?? []) as [$name, $type]) {
                $programObj->addCredit($name, $type);
            }
            if (@$program['closedCaptioning']) {
                $programObj->addSubtitles('teletext');
            }
            foreach (($program['reviews'] ?? []) as $review) {
                if (@$review['review']) {
                    $programObj->addReview($review['review'], $review['name']);
                }
                if (@$review['stars']['value']) {
                    $programObj->addStarRating($review['stars']['value'], 5, $review['stars']['type']);
                }
            }
            $channelObj->addProgram($programObj);
        }

        return $channelObj;
    }


    public function generateUrl(Channel $channel, \DateTimeImmutable $date): string
    {
        $channelId = $this->channelsList[$channel->getId()]['id'];
        $day = round(($date->getTimestamp() - strtotime(date('Y-m-d'))) / 86400);

        return 'https://hodor.canalplus.pro/api/v2/mycanal/channels/' . $this->getApiKey() . '/' . $channelId . '/broadcasts/day/'. $day;
    }

    public function getLogo(string $channel): ?string
    {
        parent::getLogo($channel);
        $channelInfo = $this->channelsList[$channel];
        $this->region = $channelInfo['region'];
        $url = "https://hodor.canalplus.pro/api/v2/mycanal/epgGrid/{$this->getApiKey()}/day/0?channelImageColor=white&discoverMode=true";
        $payload = json_decode($this->getContentFromURL($url, self::$HEADERS), true);
        foreach ($payload['channels'] as $channelData) {
            $spl = explode('/', explode('/broadcasts/day/', $channelData['URLChannelSchedule'])[0]);
            $id = end($spl);
            if ($id == strval($channelInfo['id'])) {
                if (isset($channelData['URLLogoChannel'])) {
                    return str_replace('{imageQualityPercentage}', '100', str_replace('{resolutionXY}', '640x480', $channelData['URLLogoChannel'])).'?=.png';
                }

                break;
            }
        }

        return null;
    }
}
