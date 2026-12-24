<?php

declare(strict_types=1);

namespace racacax\XmlTvTest\Unit\Component\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\Provider\Bouygues;
use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\Component\XmlFormatter;

class BouyguesTest extends TestCase
{
    protected function setUp(): void
    {
        ProviderCache::clearCache();
    }

    protected function tearDown(): void
    {
        ProviderCache::clearCache();
    }

    private function getProvider(array $programs): Bouygues
    {
        $client = $this->createMock(Client::class);
        $client->method('post')->willReturnCallback(function (string $url) use ($programs) {
            $result = match (true) {
                str_ends_with($url, 'anonymousLogin') => ['ks' => 'session'],
                str_ends_with($url, 'lineup/action/get') => ['objects' => [['id' => 2781003, 'externalEpgIngestId' => '192']]],
                default => ['objects' => $programs],
            };

            return new Response(200, [], json_encode(['result' => $result]));
        });

        return new Bouygues($client);
    }

    private function getProgram(string $start, array $metas = []): array
    {
        $values = fn (array $list) => ['objects' => array_map(fn ($value) => ['value' => $value], $list)];

        return [
            'name' => 'Title',
            'description' => 'Description',
            'startDate' => strtotime($start),
            'endDate' => strtotime($start) + 3600,
            'metas' => array_map(fn ($value) => ['value' => $value], $metas),
            'tags' => [
                'genre' => $values(['Film']),
                'subGenre' => $values(['Drame']),
                'castCrew' => $values(['Jane Doe|Acteur|0|Kayla']),
                'ParentalRating' => $values(['CSA2']),
                'subtitles' => $values(['SME']),
            ],
            'images' => [['imageTypeName' => 'PIC_LANDSCAPE', 'url' => 'https://images.example/a']],
        ];
    }

    public function testProgramFields(): void
    {
        $date = date('Y-m-d', strtotime('+2 days'));
        $provider = $this->getProvider([
            $this->getProgram("$date 12:00 Europe/Paris", ['secondaryTitle' => 'Sub title', 'SeasonNumber' => '2', 'EpisodeNumber' => '5']),
        ]);

        $channel = $provider->constructEPG('TF1.fr', $date);

        $this->assertNotFalse($channel);
        $xml = (new XmlFormatter())->formatChannel($channel, $provider);
        foreach (['<title lang="fr">Title</title>', '<sub-title lang="fr">Sub title</sub-title>', '<desc lang="fr">Description</desc>', '<category lang="fr">Film</category>', '<category lang="fr">Drame</category>', 'Jane Doe</actor>', '<episode-num system="xmltv_ns">1.4.</episode-num>', '<icon src="https://images.example/a/width/640/height/360"/>', '<value>-10</value>', '<subtitles type="teletext"/>'] as $expected) {
            $this->assertStringContainsString($expected, $xml);
        }
    }

    public function testBegunDayWithoutItsFirstHoursIsRejected(): void
    {
        $date = date('Y-m-d');
        $provider = $this->getProvider([$this->getProgram("$date 14:00 Europe/Paris")]);

        $this->assertFalse($provider->constructEPG('TF1.fr', $date));
    }

    public function testBegunDayWithItsFirstHoursIsAccepted(): void
    {
        $date = date('Y-m-d');
        $provider = $this->getProvider([$this->getProgram("$date 00:30 Europe/Paris")]);

        $this->assertNotFalse($provider->constructEPG('TF1.fr', $date));
    }

    public function testNoProgramOrUnknownChannelReturnsFalse(): void
    {
        $date = date('Y-m-d', strtotime('+2 days'));

        $this->assertFalse($this->getProvider([])->constructEPG('TF1.fr', $date));
        $this->assertFalse($this->getProvider([])->constructEPG('Unknown.fr', $date));
    }
}
