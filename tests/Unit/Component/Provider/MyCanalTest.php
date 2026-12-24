<?php

namespace racacax\XmlTvTest\Unit\Component\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\Provider\MyCanal;
use racacax\XmlTv\Component\ProviderCache;

class MyCanalTest extends TestCase
{
    public function testPeopleOfAProgramAreConvertedToCredits(): void
    {
        $person = fn (string $name) => ['title' => $name, 'onClick' => ['displayName' => $name]];
        $credits = MyCanal::getCredits([
            ['prefix' => 'De :', 'personnalitiesList' => [$person('Catherine Corsini')]],
            ['prefix' => 'Avec :', 'personnalitiesList' => [$person('Cécile de France'), $person('Izïa Higelin')]],
            ['prefix' => 'Produit par :', 'personnalitiesList' => [$person('Un producteur')]],
            ['prefix' => 'Présenté par :', 'personnalitiesList' => [$person('Un présentateur')]],
            ['prefix' => 'Musique :', 'personnalitiesList' => [$person('Un compositeur')]],
            ['prefix' => 'Scénario :', 'personnalitiesList' => [$person('Un scénariste')]],
            ['prefix' => 'Auteur :', 'personnalitiesList' => [$person('Un auteur')]],
            // Without equivalent in XMLTV
            ['prefix' => 'Chorégraphie :', 'personnalitiesList' => [$person('Un chorégraphe')]],
            ['prefix' => 'Voix française :', 'personnalitiesList' => [$person('Une voix')]],
            ['personnalitiesList' => [$person('Sans rôle')]],
            ['prefix' => 'Avec :', 'personnalitiesList' => [['title' => '']]],
        ]);

        $this->assertSame([
            ['Catherine Corsini', 'director'],
            ['Cécile de France', 'actor'],
            ['Izïa Higelin', 'actor'],
            ['Un producteur', 'producer'],
            ['Un présentateur', 'presenter'],
            ['Un compositeur', 'composer'],
            ['Un scénariste', 'writer'],
            ['Un auteur', 'writer'],
        ], $credits);
    }

    public function testProgramsOutOfOrderAreSorted(): void
    {
        ProviderCache::clearCache();
        $item = fn (string $title, string $start) => [
            'title' => $title,
            'startTime' => strtotime($start) * 1000,
            'onClick' => ['URLPage' => 'https://example.com'],
        ];
        $days = [
            [$item('Day before', '2026-01-14T12:00:00Z')],
            [
                $item('First', '2026-01-15T20:00:00Z'),
                $item('Third', '2026-01-15T22:00:00Z'),
                $item('Second', '2026-01-15T21:00:00Z'),
            ],
            [$item('Next day', '2026-01-16T05:00:00Z')],
        ];
        $client = $this->createMock(Client::class);
        $client->method('get')->willReturnCallback(function (string $url) use (&$days) {
            if (str_contains($url, 'authenticate')) {
                return new Response(200, [], json_encode(['token' => 'token']));
            }
            $contents = array_shift($days) ?? [];

            return new Response(200, [], json_encode(['timeSlices' => [['contents' => $contents]]]));
        });
        $provider = new MyCanal($client, null, ['mycanal_enable_details' => false]);

        $channel = $provider->constructEPG('ZeeMagic.af', '2026-01-15');
        ProviderCache::clearCache();

        $this->assertNotFalse($channel);
        $programs = $channel->getPrograms();
        $this->assertCount(3, $programs);
        $this->assertEquals(strtotime('2026-01-15T21:00:00Z'), $programs[0]->getEnd()->getTimestamp());
        $this->assertEquals(strtotime('2026-01-15T22:00:00Z'), $programs[1]->getEnd()->getTimestamp());
        $this->assertEquals(strtotime('2026-01-16T05:00:00Z'), $programs[2]->getEnd()->getTimestamp());
    }

    public function testNoPeople(): void
    {
        $this->assertSame([], MyCanal::getCredits([]));
    }
}
