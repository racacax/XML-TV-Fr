<?php

namespace racacax\XmlTvTest\Unit\Component\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\Provider\SFR;
use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\Component\XmlFormatter;
use racacax\XmlTv\ValueObject\Channel;

class SFRTest extends TestCase
{
    /**
     * @var Client|\PHPUnit\Framework\MockObject\MockObject
     */
    private $client;

    public function setUp(): void
    {
        parent::setUp();
        ProviderCache::clearCache();
        $this->client = $this->createMock(Client::class);
    }

    public function tearDown(): void
    {
        ProviderCache::clearCache();
        parent::tearDown();
    }

    /**
     * SFR escapes quotes as HTML entities (&#34;) inside valid JSON strings.
     * Decoding the raw body before json_decode would break the JSON.
     */
    public function testEntitiesInJsonStringsDoNotBreakParsing(): void
    {
        $date = '2026-12-15';
        $channelId = (new SFR($this->client))->getChannelsList()['TF1.fr'];
        $start = (new \DateTimeImmutable($date . ' 10:00', new \DateTimeZone('Europe/Paris')))->getTimestamp() * 1000;
        $json = json_encode(['epg' => [$channelId => [[
            'title' => 'Magazine',
            'startDate' => $start,
            'endDate' => $start + 3600000,
            'description' => 'Il dit &#34;oui&#34;, &#34;non&#34;}, l&#39;arsenal &quot;test&quot;',
        ]]]]);
        $this->assertNotFalse($json);

        $this->client->method('get')->willReturnCallback(
            fn (string $url) => str_contains($url, 'guide_web_20261215') ? new Response(200, [], $json) : new Response(404, [], '')
        );

        $provider = new SFR($this->client);
        $channelObj = $provider->constructEPG('TF1.fr', $date);

        $this->assertInstanceOf(Channel::class, $channelObj);
        $this->assertSame(1, $channelObj->getProgramCount());
        $xml = (new XmlFormatter())->formatChannel($channelObj, $provider);
        $this->assertStringContainsString('Il dit &quot;oui&quot;, &quot;non&quot;}, l\'arsenal &quot;test&quot;', $xml);
    }
}
