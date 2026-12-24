<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Provider;

use GuzzleHttp\Client;
use racacax\XmlTv\Component\ProviderInterface;
use racacax\XmlTv\Component\ResourcePath;
use racacax\XmlTv\ValueObject\Channel;
use racacax\XmlTv\ValueObject\Program;

/*
 * @author Racacax
 * @version 0.1 : 18/12/2021
 */
class ICIRadioCanadaTele extends AbstractProvider implements ProviderInterface
{
    public function __construct(Client $client, ?float $priority = null)
    {
        parent::__construct($client, ResourcePath::getInstance()->getChannelPath('channels_iciradiocanada.json'), $priority ?? 0.65);
    }

    public function constructEPG(string $channel, string $date): Channel|bool
    {
        $channelObj = parent::constructEPG($channel, $date);
        if (!$this->channelExists($channel)) {
            return false;
        }
        $dateObj = new \DateTimeImmutable($date);
        // A broadcast day starts in the morning (Canadian time), so the previous one is needed for the Paris day
        $previousDayBroadcasts = $this->getBroadcasts($channelObj, $dateObj->modify('-1 day'));
        $broadcasts = $this->getBroadcasts($channelObj, $dateObj);
        if (empty($previousDayBroadcasts) || empty($broadcasts)) {
            return false;
        }

        [$minDate, $maxDate] = $this->getMinMaxDate($date);
        foreach (array_merge($previousDayBroadcasts, $broadcasts) as $broadcast) {
            $startDate = new \DateTimeImmutable($broadcast['airDateBegin']);
            if ($startDate < $minDate || $startDate > $maxDate) {
                continue;
            }
            $program = new Program($startDate, new \DateTimeImmutable($broadcast['airDateEnd']));
            $program->addTitle($broadcast['title']);
            $subTitle = $broadcast['episodeTitle'] ?? null;
            if ($subTitle && mb_strtolower($subTitle) !== mb_strtolower($broadcast['title'])) {
                $program->addSubTitle($subTitle);
            }
            $program->addDesc(strip_tags(($broadcast['episodeDescription'] ?? null) ?: ($broadcast['description'] ?? null) ?: 'Aucune description'));
            foreach ($broadcast['genres'] ?? [] as $genre) {
                $program->addCategory($genre);
            }
            $program->addIcon(str_replace('(_Size_)', '635', $broadcast['images']['card']['url'] ?? ''));
            // Some TV films have an episode number of 0
            if (($broadcast['seasonNumber'] ?? 0) > 0 && ($broadcast['episodeNumber'] ?? 0) > 0) {
                $program->setEpisodeNum($broadcast['seasonNumber'], $broadcast['episodeNumber']);
            }
            if ($broadcast['videoDescriptionAvailable'] ?? false) {
                $program->setAudioDescribed();
            }
            if ($broadcast['closedCaptionAvailable'] ?? false) {
                $program->addSubtitles('teletext');
            }
            $channelObj->addProgram($program);
        }

        return $channelObj->getProgramCount() > 0 ? $channelObj : false;
    }

    private function getBroadcasts(Channel $channel, \DateTimeImmutable $date): array
    {
        $json = json_decode($this->getContentFromURL($this->generateUrl($channel, $date), [], false, false), true);

        return $json['schedule']['items'] ?? [];
    }

    public function generateUrl(Channel $channel, \DateTimeImmutable $date): string
    {
        $slug = $this->channelsList[$channel->getId()];

        return 'https://services.radio-canada.ca/ott/catalog/v3/toutv/channel/'.$slug.'?device=web&date='.$date->format('Y-m-d');
    }
}
