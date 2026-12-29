<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Provider;

use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use racacax\XmlTv\Component\Exception\NetworkConnectionException;
use racacax\XmlTv\Component\ProviderInterface;
use racacax\XmlTv\Component\ResourcePath;
use racacax\XmlTv\ValueObject\Channel;
use racacax\XmlTv\ValueObject\Program;

class TVHebdo extends AbstractProvider implements ProviderInterface
{
    private const BASE_URL = 'https://www.tvhebdo.com';
    // Detail pages fetched at the same time
    private const CONCURRENCY = 5;

    private ?array $proxy;
    private bool $enableDetails;
    private DateTimeZone $timezone;


    public function __construct(Client $client, ?float $priority = null, array $extraParam = [])
    {
        parent::__construct($client, ResourcePath::getInstance()->getChannelPath('channels_tvhebdo.json'), $priority ?? 0.2);
        // The website only answers to Canadian IP addresses: a proxy ([prefix, suffix]) can be used from elsewhere
        $this->proxy = $extraParam['tvhebdo_proxy'] ?? null;
        $this->enableDetails = $extraParam['tvhebdo_enable_details'] ?? true;
        $this->timezone = new \DateTimeZone('America/Montreal');
    }

    public function getDataPerDay(Channel $channelObj, \DateTimeImmutable $dateObj)
    {
        $url = $this->generateUrl($channelObj, $dateObj);

        try {
            $content = $this->getContentFromURL($url);
        } catch (NetworkConnectionException) {
            $content = '';
        }
        if (empty($content)) {
            // One more try, the website sometimes fails or takes too long to answer
            sleep(1);
            $content = $this->getContentFromURL($url);
        }
        $host = $this->proxy === null ? self::BASE_URL : 'http://'.explode('/', $this->proxy[0])[2];
        $content = str_replace('href="/', 'href="'.$host.'/', $content);
        $content = html_entity_decode($content, ENT_QUOTES);
        @$content = explode('Mes<br>alertes courriel', $content)[1];
        if (empty($content)) {
            return [];
        }
        preg_match_all('/class="heure"\>(.*?)\<\/td\>/', $content, $time);
        preg_match_all('/class="titre"\>.*?href="(.*?)"\>(.*?)\<\/a\>/', $content, $titlesAndUrls);
        if (count($time[1]) != count($titlesAndUrls[1])) {
            return [];
        }
        // A page lists either the calendar day, or goes on with the night of the following day.
        // It may also begin with the program which started the evening before.
        $day = $dateObj;
        if (count($time[1]) > 1 && $time[1][0] >= '20:00' && $time[1][1] < $time[1][0]) {
            $day = $dateObj->modify('-1 day');
        }
        $data = [];
        $startDate = null;
        for ($i = 0; $i < count($titlesAndUrls[1]); $i++) {
            // The time goes back by more than an hour when the date changes (it goes back by less when the clocks change)
            if ($i > 0 && strtotime($time[1][$i]) < strtotime($time[1][$i - 1]) - 3600) {
                $day = $day->modify('+1 day');
            }
            // A time which doesn't move forward during the repeated hour is its second occurrence
            $startDate = $this->resolveRepeatedHour(
                new \DateTimeImmutable($day->format('Y-m-d').' '.$time[1][$i], $this->timezone),
                $startDate?->setTimestamp($startDate->getTimestamp() + 180)
            );
            $data[] = ['startDate' => $startDate, 'title' => $titlesAndUrls[2][$i], 'url' => $titlesAndUrls[1][$i]];
        }

        return $data;
    }
    public function fetchPrograms(Channel $channelObj, string $date)
    {
        $dateObj = new \DateTimeImmutable($date);
        $dateDayBefore = $dateObj->modify('-1 day');
        // Both pages may list the same night: keep one program per start time, in order
        $byStart = [];
        foreach ([...$this->getDataPerDay($channelObj, $dateDayBefore), ...$this->getDataPerDay($channelObj, $dateObj)] as $entry) {
            $byStart[$entry['startDate']->getTimestamp()] = $entry;
        }
        ksort($byStart);
        $data = array_values($byStart);
        $programsWithDetailUrl = [];
        [$minDate, $maxDate] = $this->getMinMaxDate($date);
        for ($i = 0; $i < count($data); $i++) {
            if ($data[$i]['startDate'] < $minDate) {
                continue;
            } elseif ($data[$i]['startDate'] > $maxDate) {
                return $programsWithDetailUrl;
            }
            $program = new Program($data[$i]['startDate'], @$data[$i + 1]['startDate'] ?? ($data[$i]['startDate']->modify('+1 hour')));
            $program->addTitle($data[$i]['title']);
            $programsWithDetailUrl[] = [$program, $data[$i]['url']];
            $channelObj->addProgram($program);
        }

        return $programsWithDetailUrl;
    }

    public function fillProgramDetails(Program $program, string $content)
    {
        try {
            $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5);
            $infos = str_replace("\n", ' ', explode('</h4>', explode('<h4>', $content)[1] ?? '')[0]);
            $infos = explode(' - ', $infos);
            $genre = @trim($infos[0] ?? '');
            $lang = @trim(strtolower($infos[2] ?? ''));
            // After the language: "HD", the rating and the year, all of them optional
            foreach (array_slice($infos, 3) as $info) {
                $info = trim($info);
                if (preg_match('/^(19|20)\d\d$/', $info)) {
                    $year = $info;
                } elseif ($info !== '' && $info !== 'HD') {
                    $rating = $info;
                }
            }
            $desc = @explode('</p>', explode('<p id="dd_desc">', $content)[1] ?? '')[0];
            if (isset($year)) {
                $desc .= "\n\nAnnée : ".$year;
            }
            $intervenants = @explode('</p>', explode('<p id="dd_inter">', $content)[1] ?? '')[0];
            $desc = str_replace('<br />', "\n", $desc.$intervenants);
            $tmp_desc = '';
            $splited_desc = explode("\n", $desc);
            foreach ($splited_desc as $line) {
                $tmp_desc .= @trim($line)."\n";
            }
            $desc = $tmp_desc;
            $program->addDesc($desc, $lang);
            $program->addCategory($genre, $lang);
            $current_role = 'guest';
            $intervenants_split = explode('<br />', $intervenants);
            foreach ($intervenants_split as $line) {
                $line = @trim($line);
                if ($line == 'Réalisation :') {
                    $current_role = 'director';
                } elseif (strpos($line, ':') !== false) {
                    $current_role = 'guest';
                } else {
                    $program->addCredit($line, $current_role);
                }
            }
            $program->addIcon('https://i.imgur.com/5CHM14O.png');
            if (isset($rating) && strlen($rating) < 4) {
                $rating_system = \racacax\XmlTv\Component\Utils::getCanadianRatingSystem($rating, $lang);
                if (isset($rating_system)) {
                    $program->setRating($rating, $rating_system);
                }
            }
        } catch (\Throwable) {
            // We allow details to fail
        }
    }
    public function fillDetails(array $programsWithDetailUrl)
    {
        $count = count($programsWithDetailUrl);
        $done = 0;
        $requests = function () use ($programsWithDetailUrl) {
            foreach ($programsWithDetailUrl as [$program, $url]) {
                yield fn () => $this->client->getAsync($url, ['timeout' => 30]);
            }
        };
        $progress = function () use (&$done, $count) {
            $done++;
            $this->setStatus(round($done * 100 / $count, 2).' %');
        };
        // A detail page which fails only leaves its program without details
        $pool = new Pool($this->client, $requests(), [
            'concurrency' => self::CONCURRENCY,
            'fulfilled' => function ($response, $index) use ($programsWithDetailUrl, $progress) {
                $progress();
                $this->fillProgramDetails($programsWithDetailUrl[$index][0], (string) $response->getBody());
            },
            'rejected' => $progress,
        ]);
        $pool->promise()->wait();
    }
    public function constructEPG(string $channel, string $date): Channel | bool
    {
        $channelObj = parent::constructEPG($channel, $date);
        if (!$this->channelExists($channel)) {
            return false;
        }
        $programsWithDetailUrl = $this->fetchPrograms($channelObj, $date);
        if ($channelObj->getProgramCount() === 0) {
            return false;
        }
        if ($this->enableDetails) {
            $this->fillDetails($programsWithDetailUrl);
        }

        return $channelObj;
    }

    public function generateUrl(Channel $channel, \DateTimeImmutable $date): string
    {
        $url = self::BASE_URL.'/horaire-tele/'.$this->channelsList[$channel->getId()].'/date/'.$date->format('Y-m-d');

        return $this->proxy === null ? $url : $this->proxy[0].urlencode($url).$this->proxy[1];
    }
}
