<?php

declare(strict_types=1);

namespace racacax\XmlTvTest\Unit\Component\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\Provider\ICIRadioCanadaTele;
use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\Component\XmlFormatter;

class ICIRadioCanadaTeleTest extends TestCase
{
    protected function setUp(): void
    {
        ProviderCache::clearCache();
    }

    protected function tearDown(): void
    {
        ProviderCache::clearCache();
    }

    private function getProvider(array $itemsByDate): ICIRadioCanadaTele
    {
        $client = $this->createMock(Client::class);
        $client->method('get')->willReturnCallback(function (string $url) use ($itemsByDate) {
            $this->assertStringStartsWith('https://services.radio-canada.ca/ott/catalog/v3/toutv/channel/ici-tele-montreal?device=web&date=', $url);

            return new Response(200, [], json_encode(['schedule' => ['items' => $itemsByDate[substr($url, -10)] ?? []]]));
        });

        return new ICIRadioCanadaTele($client);
    }

    private function getItem(string $title, string $begin, string $end): array
    {
        return [
            'title' => $title,
            'episodeTitle' => 'Episode title',
            'episodeDescription' => 'Description',
            'airDateBegin' => $begin,
            'airDateEnd' => $end,
            'genres' => ['Magazine'],
            'seasonNumber' => 2,
            'episodeNumber' => 38,
            'images' => ['card' => ['url' => 'https://images.tou.tv/a.jpg?im=Resize=(_Size_)']],
        ];
    }

    public function testConstructEPGKeepsProgramsStartingDuringTheParisDay(): void
    {
        $provider = $this->getProvider([
            '2026-01-14' => [
                $this->getItem('Too early', '2026-01-14T12:00:00Z', '2026-01-14T13:00:00Z'),
                $this->getItem('Previous broadcast day', '2026-01-15T02:00:00Z', '2026-01-15T03:00:00Z'),
            ],
            '2026-01-15' => [
                $this->getItem('Current broadcast day', '2026-01-15T11:30:00Z', '2026-01-15T12:00:00Z'),
                $this->getItem('Too late', '2026-01-16T02:00:00Z', '2026-01-16T03:00:00Z'),
            ],
        ]);

        $channel = $provider->constructEPG('CBFT.ca', '2026-01-15');

        $this->assertNotFalse($channel);
        $programs = $channel->getPrograms();
        $this->assertCount(2, $programs);
        $this->assertEquals(strtotime('2026-01-15T03:00:00Z'), $programs[0]->getEnd()->getTimestamp());
        $this->assertEquals(strtotime('2026-01-15T11:30:00Z'), $programs[1]->getStart()->getTimestamp());
    }

    public function testConstructEPGMapsProgramFields(): void
    {
        $film = $this->getItem('FILM', '2026-01-15T13:00:00Z', '2026-01-15T14:00:00Z');
        $film['episodeNumber'] = 0;
        $film['episodeTitle'] = 'Film';
        $film['episodeDescription'] = '';
        $film['description'] = 'Film description';
        $provider = $this->getProvider([
            '2026-01-14' => [$this->getItem('SERIES', '2026-01-15T12:00:00Z', '2026-01-15T13:00:00Z')],
            '2026-01-15' => [$film],
        ]);

        $channel = $provider->constructEPG('CBFT.ca', '2026-01-15');

        $this->assertNotFalse($channel);
        [$series, $film] = explode('</programme>', (new XmlFormatter())->formatChannel($channel, $provider));
        $this->assertStringContainsString('<title lang="fr">SERIES</title>', $series);
        $this->assertStringContainsString('<sub-title lang="fr">Episode title</sub-title>', $series);
        $this->assertStringContainsString('<desc lang="fr">Description</desc>', $series);
        $this->assertStringContainsString('<category lang="fr">Magazine</category>', $series);
        $this->assertStringContainsString('<episode-num system="xmltv_ns">1.37.</episode-num>', $series);
        $this->assertStringContainsString('<icon src="https://images.tou.tv/a.jpg?im=Resize=635"/>', $series);
        $this->assertStringContainsString('<desc lang="fr">Film description</desc>', $film);
        $this->assertStringNotContainsString('<episode-num', $film);
        $this->assertStringNotContainsString('<sub-title', $film);
    }

    public function testConstructEPGReturnsFalseWithoutPreviousDay(): void
    {
        $provider = $this->getProvider([
            '2026-01-15' => [$this->getItem('Alone', '2026-01-15T12:00:00Z', '2026-01-15T13:00:00Z')],
        ]);

        $this->assertFalse($provider->constructEPG('CBFT.ca', '2026-01-15'));
    }

    public function testConstructEPGReturnsFalseWithoutSchedule(): void
    {
        $this->assertFalse($this->getProvider([])->constructEPG('CBFT.ca', '2026-01-15'));
    }
}
