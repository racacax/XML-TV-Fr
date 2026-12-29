<?php

declare(strict_types=1);

namespace racacax\XmlTvTest\Unit\Component\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\Provider\TVHebdo;
use racacax\XmlTv\Component\ProviderCache;

class TVHebdoTest extends TestCase
{
    protected function setUp(): void
    {
        ProviderCache::clearCache();
    }

    protected function tearDown(): void
    {
        ProviderCache::clearCache();
    }

    private function grid(string $date): string
    {
        $rows = '';
        foreach ([['06:00', 'Premier', '1'], ['07:00', 'Second', '2']] as [$time, $title, $id]) {
            $rows .= "<tr><td class=\"heure\">$time</td><td class=\"titre\"><a href=\"/horaire-tele/emission/$date/$id\">$title</a></td></tr>";
        }

        return "Mes<br>alertes courriel<table>$rows</table>";
    }

    public function testDirectAccessAndFailingDetailPage(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('get')->willReturnCallback(function (string $url) {
            $this->assertStringStartsWith('https://www.tvhebdo.com/horaire-tele/', $url);

            return new Response(200, [], $this->grid(basename($url)));
        });
        $client->method('getAsync')->willReturnCallback(function (string $url) {
            $this->assertStringStartsWith('https://www.tvhebdo.com/horaire-tele/emission/', $url);
            if (str_ends_with($url, '/2')) {
                return Create::rejectionFor(new \RuntimeException('timeout'));
            }

            return Create::promiseFor(new Response(200, [], '<h4> Comédie - 120 min - FR - HD - G - 1999 </h4>'
                .'<p id="dd_desc">Beethoven&#039;s</p><p id="dd_inter">Avec : <br />Judge Reinhold<br /></p>'));
        });

        $provider = new TVHebdo($client);
        $channel = $provider->constructEPG(array_key_first($this->channels()), '2026-01-15');

        $programs = $channel->getPrograms();
        $this->assertCount(2, $programs);
        $first = $programs[0]->asXML();
        $this->assertStringContainsString("Beethoven's", html_entity_decode($first, ENT_QUOTES | ENT_XML1));
        $this->assertStringContainsString('Année : 1999', $first);
        $this->assertStringContainsString('<value>G</value>', $first);
        $this->assertStringNotContainsString('<desc', $programs[1]->asXML());
    }

    public function testOverlappingPagesAreMergedInOrder(): void
    {
        $pages = [
            // Page of the day before: goes on with the night of the requested day
            '2026-01-14' => ['06:00', '22:00', '00:30', '05:00'],
            // Page of the day: calendar day, the night is listed again
            '2026-01-15' => ['00:30', '05:00', '06:00', '22:00'],
        ];
        $client = $this->createMock(Client::class);
        $client->method('get')->willReturnCallback(function (string $url) use ($pages) {
            $rows = '';
            foreach ($pages[basename($url)] as $time) {
                $rows .= "<tr><td class=\"heure\">$time</td><td class=\"titre\"><a href=\"/x\">$time</a></td></tr>";
            }

            return new Response(200, [], "Mes<br>alertes courriel<table>$rows</table>");
        });

        $provider = new TVHebdo($client, null, ['tvhebdo_enable_details' => false]);
        $programs = $provider->constructEPG(array_key_first($this->channels()), '2026-01-15')->getPrograms();

        preg_match_all('#start="(\d{12})#', implode('', array_map(fn ($p) => $p->asXML(), $programs)), $starts);
        // Paris time (Montreal + 6h): the day before at 22:00, then the night and the day, each once
        $this->assertSame(['202601150400', '202601150630', '202601151100', '202601151200'], $starts[1]);
    }

    public function testRepeatedHourStaysOnTheSameDay(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('get')->willReturnCallback(function (string $url) {
            $rows = '';
            // The clocks go back at 02:00 in Montreal on the 1st of November 2026
            $times = basename($url) === '2026-11-01' ? ['00:30', '01:00', '01:30', '01:00', '01:30', '02:00'] : [];
            foreach ($times as $time) {
                $rows .= "<tr><td class=\"heure\">$time</td><td class=\"titre\"><a href=\"/x\">$time</a></td></tr>";
            }

            return new Response(200, [], "Mes<br>alertes courriel<table>$rows</table>");
        });

        $provider = new TVHebdo($client, null, ['tvhebdo_enable_details' => false]);
        $programs = $provider->constructEPG(array_key_first($this->channels()), '2026-11-01')->getPrograms();

        preg_match_all('#start="(\d{12})#', implode('', array_map(fn ($p) => $p->asXML(), $programs)), $starts);
        // Paris time: the clocks of Paris already changed the week before
        $this->assertSame(
            ['202611010530', '202611010600', '202611010630', '202611010700', '202611010730', '202611010800'],
            $starts[1]
        );
    }

    public function testNoProgram(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('get')->willReturn(new Response(200, [], 'Accès refusé'));

        $provider = new TVHebdo($client);

        $this->assertFalse($provider->constructEPG(array_key_first($this->channels()), '2026-01-15'));
    }

    private function channels(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../../../resources/channel_config/channels_tvhebdo.json'), true);
    }
}
