<?php

declare(strict_types=1);

namespace racacax\XmlTvTest\Unit\Component;

use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\ChannelsManager;
use racacax\XmlTv\Component\Exception\GenerationAbortedException;
use racacax\XmlTv\Component\Generator;
use racacax\XmlTv\Component\Logger;
use racacax\XmlTv\Component\ResumeState;
use racacax\XmlTv\Configurator;
use racacax\XmlTv\ValueObject\EPGDate;
use racacax\XmlTvTest\Ressources\Provider\StubHighPriorityProviderA;
use racacax\XmlTvTest\Ressources\Provider\StubLowPriorityProvider;

class GeneratorBlockedProviderTest extends TestCase
{
    private string $statePath = 'var/test/generator_blocked/state.json';

    protected function setUp(): void
    {
        parent::setUp();
        Logger::reset();
        @unlink($this->statePath);
    }

    protected function tearDown(): void
    {
        @unlink($this->statePath);
        parent::tearDown();
    }

    private function makeGenerator(bool $exitOnBlock, int $threshold = 3, array $epgDates = []): Generator
    {
        $config = new Configurator($epgDates, providerBlockThreshold: $threshold, exitOnProviderBlock: $exitOnBlock);
        $generator = new class ($config) extends Generator {
            protected function generateEpg(): void
            {
                // Nothing to gather in this test
            }
        };
        $generator->addGuides([]);
        $generator->setResumeState(new ResumeState($this->statePath));

        return $generator;
    }

    public function testProviderIsDisabledAtThreshold(): void
    {
        $generator = $this->makeGenerator(false, 3);
        $providerA = new StubHighPriorityProviderA();
        $generator->setProviders([$providerA, new StubLowPriorityProvider()]);
        $name = \racacax\XmlTv\Component\Utils::extractProviderName($providerA);

        $generator->recordProviderBlock($name);
        $generator->recordProviderBlock($name);
        $this->assertCount(2, $generator->getProviders());
        $this->assertFalse($generator->isProviderBlocked($name));

        $generator->recordProviderBlock($name);
        $this->assertTrue($generator->isProviderBlocked($name));
        $this->assertCount(1, $generator->getProviders());
        $this->assertFalse($generator->isAborting(), 'By default the grab goes on without the provider');
    }

    public function testSuccessResetsConsecutiveBlocks(): void
    {
        $generator = $this->makeGenerator(false, 2);
        $generator->setProviders([]);

        $generator->recordProviderBlock('MyCanal');
        $generator->recordProviderSuccess('MyCanal');
        $generator->recordProviderBlock('MyCanal');

        $this->assertFalse($generator->isProviderBlocked('MyCanal'));
    }

    public function testExitModeAbortsAtThreshold(): void
    {
        $generator = $this->makeGenerator(true, 2);
        $generator->setProviders([]);

        $generator->recordProviderBlock('MyCanal');
        $this->assertFalse($generator->isAborting());
        $generator->recordProviderBlock('MyCanal');

        $this->assertTrue($generator->isAborting());
        $this->assertSame('MyCanal', $generator->getAbortProvider());
    }

    public function testGenerateThrowsAndSavesStateWhenAborted(): void
    {
        $generator = $this->makeGenerator(true, 1);
        $generator->setProviders([]);
        $generator->markDone('TF1.fr', '2026-12-12');
        $generator->markDone('TF1.fr', '2026-12-12');
        $generator->recordProviderBlock('MyCanal');

        try {
            $generator->generate();
            $this->fail('generate() must throw when aborted');
        } catch (GenerationAbortedException $e) {
            $this->assertSame('MyCanal', $e->getProvider());
        }

        $done = (new ResumeState($this->statePath))->load();
        $this->assertSame(['TF1.fr' => ['2026-12-12']], $done);
    }

    public function testResumeKeepsTheLogsOfThePreviousRun(): void
    {
        $generator = $this->makeGenerator(true, 1);
        $generator->setProviders([]);
        Logger::setChannelSuccessfulProvider('TF1.fr', '2026-12-12', 'Orange');
        $generator->recordProviderBlock('MyCanal');

        try {
            $generator->generate();
        } catch (GenerationAbortedException $_) {
        }

        // New process: the logger is empty until the grab is resumed
        Logger::reset();
        Logger::restoreLogData([]);
        $resumed = $this->makeGenerator(true, 1);
        $this->assertTrue($resumed->enableResume());

        $this->assertTrue(Logger::hasChannelSuccessfulProvider('TF1.fr', '2026-12-12'));
    }

    public function testSuccessfulGenerationClearsState(): void
    {
        $generator = $this->makeGenerator(true, 1);
        $generator->setProviders([]);
        (new ResumeState($this->statePath))->save(['TF1.fr' => ['2026-12-12']]);

        $generator->generate();

        $this->assertFalse((new ResumeState($this->statePath))->exists());
    }

    public function testEnableResumeLoadsDoneDates(): void
    {
        $generator = $this->makeGenerator(true);
        $this->assertFalse($generator->enableResume(), 'No state yet');

        (new ResumeState($this->statePath))->save(['TF1.fr' => ['2026-12-12']]);
        $this->assertTrue($generator->enableResume());
        $this->assertSame(['TF1.fr' => ['2026-12-12']], $generator->getDoneDates());
    }

    public function testChannelsManagerSkipsDatesAlreadyDone(): void
    {
        $day1 = new EPGDate(new \DateTimeImmutable('2026-12-12'), EPGDate::$CACHE_FIRST);
        $day2 = new EPGDate(new \DateTimeImmutable('2026-12-13'), EPGDate::$CACHE_FIRST);
        $generator = $this->makeGenerator(false, 3, [$day1, $day2]);
        $generator->setProviders([new StubLowPriorityProvider()]);

        $manager = new ChannelsManager(['ch1' => [], 'ch2' => []], $generator, [], ['ch1' => ['2026-12-12'], 'unknown' => ['2026-12-12']]);
        $channelData = $manager->shiftChannel();

        $this->assertSame('ch1', $channelData['key']);
        $this->assertSame([$day1], $channelData['datesGathered']);
        $this->assertSame([], $manager->shiftChannel()['datesGathered'] ?? [], 'ch2 has nothing done');
    }
}
