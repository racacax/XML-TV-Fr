<?php

namespace racacax\XmlTvTest\Unit\Component\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\Provider\SixPlay;
use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\ValueObject\Channel;

class SixPlayTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        ProviderCache::clearCache();
    }

    public function tearDown(): void
    {
        ProviderCache::clearCache();
        parent::tearDown();
    }

    public function testPlannedDatesAreUsedWhenRealDatesAreMissing(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('get')->willReturn(new Response(200, [], json_encode(['gulli' => [[
            'title' => 'Gulli Midi',
            'diffusion_start_date' => '2026-01-15 12:00:00',
            'diffusion_end_date' => '2026-01-15 13:15:00',
            'real_diffusion_start_date' => null,
            'real_diffusion_end_date' => null,
            'images' => [],
        ]]])));

        $channel = (new SixPlay($client, 1))->constructEPG('Gulli.fr', '2026-01-15');

        $this->assertInstanceOf(Channel::class, $channel);
        $this->assertSame(1, $channel->getProgramCount());
    }
}
