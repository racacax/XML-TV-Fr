<?php

namespace racacax\XmlTvTest\Unit\Component\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\Exception\ProviderBlockedException;
use racacax\XmlTv\Component\Exception\ProviderTokenException;
use racacax\XmlTv\Component\Provider\AbstractProvider;
use racacax\XmlTv\Component\Provider\MyCanal;
use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\Component\Utils;

class ProviderBlockedTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        ProviderCache::clearCache();
        $this->resetMyCanalToken();
    }

    public function tearDown(): void
    {
        ProviderCache::clearCache();
        $this->resetMyCanalToken();
        parent::tearDown();
    }

    private function resetMyCanalToken(): void
    {
        $prop = new \ReflectionProperty(MyCanal::class, 'apiKey');
        $prop->setAccessible(true);
        $prop->setValue(null, []);
    }

    private function client(Response ...$responses): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler($responses)), 'http_errors' => false]);
    }

    private function genericProvider(Client $client, bool $detectBlocks)
    {
        return new class ($client, $detectBlocks) extends AbstractProvider {
            private bool $detectBlocks;

            public function __construct(Client $client, bool $detectBlocks)
            {
                $this->detectBlocks = $detectBlocks;
                parent::__construct($client, 'unknown.json', 0.5);
            }

            public function isBlockedResponse(int $status, string $body): bool
            {
                return $this->detectBlocks && $status === 403;
            }

            public function fetch(string $url): string
            {
                return $this->getContentFromURL($url);
            }
        };
    }

    public function testBlockedResponseThrowsAndIsNeverCached(): void
    {
        $provider = $this->genericProvider($this->client(
            new Response(403, [], '<HTML>Access Denied</HTML>'),
            new Response(200, [], 'real content')
        ), true);

        try {
            $provider->fetch('https://example.com/a');
            $this->fail('A blocked response must throw');
        } catch (ProviderBlockedException $e) {
            $this->assertStringContainsString('example.com/a', $e->getMessage());
        }

        // Same URL again: the block was not cached, the network is hit again
        $this->assertSame('real content', $provider->fetch('https://example.com/a'));
    }

    public function testErrorPagesAreNotCachedEvenWhenProviderDoesNotDetectBlocks(): void
    {
        $provider = $this->genericProvider($this->client(
            new Response(403, [], 'forbidden'),
            new Response(200, [], 'ok')
        ), false);

        $this->assertSame('forbidden', $provider->fetch('https://example.com/b'));
        $this->assertSame('ok', $provider->fetch('https://example.com/b'));
    }

    public function testSuccessfulResponsesAreStillCached(): void
    {
        $provider = $this->genericProvider($this->client(new Response(200, [], 'ok')), true);

        $this->assertSame('ok', $provider->fetch('https://example.com/c'));
        // MockHandler has no response left: only the cache can answer
        $this->assertSame('ok', $provider->fetch('https://example.com/c'));
    }

    public function testMyCanalBlockDetection(): void
    {
        $provider = new MyCanal($this->client());

        $this->assertTrue($provider->isBlockedResponse(403, ''));
        $this->assertTrue($provider->isBlockedResponse(200, '<HTML><H1>Access Denied</H1></HTML>'));
        $this->assertTrue($provider->isBlockedResponse(200, '{"message":"Access Denied"}'));
        $this->assertFalse($provider->isBlockedResponse(200, '{"timeSlices":[]}'));
        $this->assertFalse($provider->isBlockedResponse(200, '{"detail":{"informations":{"title":"Access Denied"}}}'));
        $this->assertFalse($provider->isBlockedResponse(200, '{"timeSlices":[{"contents":[{"title":"Access Denied"}]}]}'));
        $this->assertFalse($provider->isBlockedResponse(500, 'oops'));
    }

    public function testMyCanalBlockedTokenIsATokenErrorNotABlock(): void
    {
        $provider = new MyCanal($this->client(new Response(403, [], 'Access Denied')));

        $this->expectException(ProviderTokenException::class);
        $provider->getApiKey();
    }

    public function testMyCanalBlockedOnProgramsIsReportedAsBlocked(): void
    {
        $provider = new MyCanal($this->client(
            new Response(200, [], '{"token":"abc"}'),
            new Response(403, [], '<HTML>Access Denied</HTML>')
        ));
        $channel = array_key_first($provider->getChannelsList());

        $this->assertSame('blocked', Utils::getChannelDataFromProvider($provider, $channel, date('Y-m-d')));
    }

    public function testMyCanalTokenErrorIsReportedAsRetry(): void
    {
        $provider = new MyCanal($this->client(new Response(403, [], 'Access Denied')));
        $channel = array_key_first($provider->getChannelsList());

        $this->assertSame('retry', Utils::getChannelDataFromProvider($provider, $channel, date('Y-m-d')));
    }
}
