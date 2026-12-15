<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Provider;

use GuzzleHttp\Client;
use racacax\XmlTv\Component\ProviderInterface;
use racacax\XmlTv\Component\ResourcePath;
use racacax\XmlTv\ValueObject\Channel;
use racacax\XmlTv\ValueObject\Program;

// Original script by lazel from https://github.com/lazel/XML-TV-Fr/blob/master/classes/SFR.php
class SFR extends AbstractProvider implements ProviderInterface
{
    public function __construct(Client $client, ?float $priority = null)
    {
        parent::__construct($client, ResourcePath::getInstance()->getChannelPath('channels_sfr.json'), $priority ?? 0.85);
    }

    private function fixBrokenJson(string $json): string
    {
        // Sometimes, SFR JSON is invalid and " are not escaped.
        $fields = ['description', 'title', 'longSynopsis'];
        foreach ($fields as $field) {
            $json = preg_replace_callback(
                '/("'.$field.'"\s*:\s*")(.+?)("(?=\s*[},]))/s',
                function ($m) {
                    $value = preg_replace('/(?<!\\\\)"/', '\\"', $m[2]);

                    return $m[1] . $value . $m[3];
                },
                $json
            );
        }

        return $json;
    }

    private function parseJSON(string $string): ?array
    {
        $parsed = json_decode($string, true);
        if (!$parsed) {
            $parsed = json_decode($this->fixBrokenJson($string), true);
        }
        if (!is_array($parsed)) {
            return null;
        }
        // The JSON contains HTML entities (&#34;, &#39;...) inside its strings. They must be decoded
        // after parsing: decoding the raw body turns &#34; into a bare " and breaks the JSON.
        array_walk_recursive($parsed, static function (&$value) {
            if (is_string($value)) {
                $value = html_entity_decode($value, ENT_QUOTES);
            }
        });

        return $parsed;
    }

    public function constructEPG(string $channel, string $date): Channel|bool
    {
        $channelObj = parent::constructEPG($channel, $date);
        if (!$this->channelExists($channel)) {
            return false;
        }

        $channelId = $this->getChannelsList()[$channel];
        $selectedDate = new \DateTimeImmutable($date);
        $contentDayBefore = $this->getContentFromURL($this->generateUrl($channelObj, $selectedDate->modify('-1 day')), [], false, false);
        $content = $this->getContentFromURL($this->generateUrl($channelObj, $selectedDate), [], false, false);
        $jsonDayBefore = $this->parseJSON($contentDayBefore);
        $json = $this->parseJSON($content);

        if (!$json) {
            return false;
        }
        [$minDate, $maxDate] = $this->getMinMaxDate($date);
        $programsDayBefore = @$jsonDayBefore['epg'];
        $programs = @$json['epg'];

        $programsForChannel = $programs[$channelId];
        if (empty($programsForChannel)) {
            return false;
        }

        if (!empty($programsDayBefore[$channelId])) {
            $programsForChannel = array_merge($programsDayBefore[$channelId], $programsForChannel);
        }


        foreach ($programsForChannel as $program) {
            $startDate = new \DateTimeImmutable('@'.($program['startDate'] / 1000));
            if ($startDate < $minDate) {
                continue;
            } elseif ($startDate > $maxDate) {
                break;
            }
            if (isset($program['moralityLevel'])) {
                $csa = match ($program['moralityLevel']) {
                    '2' => '-10',
                    '3' => '-12',
                    '4' => '-16',
                    '5' => '-18',
                    default => 'Tout public',
                };
            } else {
                $csa = 'Tout public';
            }
            $programTitle = $program['title'] ?? '';
            if (@$program['eventName']) {
                $programTitle .= ' | '.$program['eventName'];
            }
            $programObj = Program::withTimestamp($program['startDate'] / 1000, $program['endDate'] / 1000);
            $programObj->addTitle($programTitle);
            $programObj->addSubTitle(@$program['subTitle']);
            $programObj->setEpisodeNum(@$program['seasonNumber'], @$program['episodeNumber']);
            $programObj->addDesc(@$program['description']);
            $programObj->addCategory(@$program['genre']);
            $programObj->addIcon(@$program['images'][0]['url']);
            $programObj->setRating($csa);

            $channelObj->addProgram($programObj);
        }

        return $channelObj;
    }


    public function generateUrl(Channel $channel, \DateTimeImmutable $date): string
    {
        return 'https://static-cdn.tv.sfr.net/data/epg/gen8/guide_web_' . $date->format('Ymd') . '.json';
    }
}
