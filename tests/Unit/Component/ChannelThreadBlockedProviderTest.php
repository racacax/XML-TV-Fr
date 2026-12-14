<?php

declare(strict_types=1);

namespace racacax\XmlTvTest\Unit\Component;

use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\CacheFile;
use racacax\XmlTv\Component\ChannelThread;
use racacax\XmlTv\Component\ChannelsManager;
use racacax\XmlTv\Component\Generator;
use racacax\XmlTv\Component\Logger;
use racacax\XmlTv\Component\ProviderInterface;
use racacax\XmlTv\Configurator;
use racacax\XmlTv\ValueObject\EPGDate;
use ReflectionClass;

class ChannelThreadBlockedProviderTest extends TestCase
{
    private function setProperty(object $obj, string $name, mixed $value): void
    {
        $prop = (new ReflectionClass(ChannelThread::class))->getProperty($name);
        $prop->setAccessible(true);
        $prop->setValue($obj, $value);
    }

    private function getProperty(object $obj, string $name): mixed
    {
        $prop = (new ReflectionClass(ChannelThread::class))->getProperty($name);
        $prop->setAccessible(true);

        return $prop->getValue($obj);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Logger::reset();
    }

    public function testBlockedResultIsRecordedAndMarksTheDay(): void
    {
        $manager = $this->createMock(ChannelsManager::class);
        $generator = $this->createMock(Generator::class);
        $generator->method('getCache')->willReturn($this->createMock(CacheFile::class));
        $generator->method('getConfigurator')->willReturn($this->createMock(Configurator::class));
        $generator->expects($this->once())->method('recordProviderBlock')->with('Stub');
        $generator->expects($this->never())->method('recordProviderSuccess');

        $thread = $this->getMockBuilder(ChannelThread::class)
            ->setConstructorArgs([$manager, $generator])
            ->onlyMethods(['getProviderResult'])
            ->getMock();
        $thread->method('getProviderResult')->willReturn('blocked');
        $this->setProperty($thread, 'channel', 'TF1.fr');
        $this->setProperty($thread, 'failedProviders', []);

        $method = (new ReflectionClass($thread))->getMethod('getDataFromProvider');
        $method->setAccessible(true);
        $result = $method->invoke($thread, 'Stub', $this->createMock(ProviderInterface::class), '2026-12-12', 'key.xml');

        $this->assertFalse($result['success']);
        $this->assertTrue($this->getProperty($thread, 'dateBlocked'));
        $this->assertSame(['Stub'], $this->getProperty($thread, 'failedProviders'));
    }

    public function testTokenRetryMarksTheDayWithoutCountingABlock(): void
    {
        $manager = $this->createMock(ChannelsManager::class);
        $generator = $this->createMock(Generator::class);
        $generator->method('getCache')->willReturn($this->createMock(CacheFile::class));
        $generator->method('getConfigurator')->willReturn($this->createMock(Configurator::class));
        $generator->expects($this->never())->method('recordProviderBlock');

        $thread = $this->getMockBuilder(ChannelThread::class)
            ->setConstructorArgs([$manager, $generator])
            ->onlyMethods(['getProviderResult'])
            ->getMock();
        $thread->method('getProviderResult')->willReturn('retry');
        $this->setProperty($thread, 'channel', 'TF1.fr');
        $this->setProperty($thread, 'failedProviders', []);

        $method = (new ReflectionClass($thread))->getMethod('getDataFromProvider');
        $method->setAccessible(true);
        $result = $method->invoke($thread, 'Stub', $this->createMock(ProviderInterface::class), '2026-12-12', 'key.xml');

        $this->assertFalse($result['success']);
        $this->assertTrue($this->getProperty($thread, 'dateBlocked'));
    }

    /**
     * @param array<int, array{success: bool, blocked: bool}> $days
     * @return string[] Days reported as done to the generator
     */
    private function runDays(array $days, bool $aborting = false, ?CacheFile $cache = null, bool $dummy = false): array
    {
        $epgDates = [];
        foreach (array_keys($days) as $i) {
            $epgDates[] = new EPGDate(new \DateTimeImmutable('2026-12-1'.(2 + $i)), EPGDate::$CACHE_FIRST);
        }
        $configurator = $this->createMock(Configurator::class);
        $configurator->method('getEpgDates')->willReturn($epgDates);
        $configurator->method('isEnableDummy')->willReturn($dummy);
        $generator = $this->createMock(Generator::class);
        $generator->method('getCache')->willReturn($cache ?? $this->createMock(CacheFile::class));
        $generator->method('getConfigurator')->willReturn($configurator);
        $generator->method('getFormatter');
        $generator->method('isAborting')->willReturn($aborting);
        $done = [];
        $generator->method('markDone')->willReturnCallback(function (string $channel, string $date) use (&$done) {
            $done[] = $date;
        });

        $thread = $this->getMockBuilder(ChannelThread::class)
            ->setConstructorArgs([$this->createMock(ChannelsManager::class), $generator])
            ->onlyMethods(['gatherData'])
            ->getMock();
        $index = 0;
        $thread->method('gatherData')->willReturnCallback(function () use (&$index, $days, $thread) {
            $day = $days[$index++];
            $this->setProperty($thread, 'dateBlocked', $day['blocked']);

            return ['success' => $day['success'], 'provider' => 'Stub', 'isCache' => false];
        });
        $this->setProperty($thread, 'channel', 'TF1.fr');
        $this->setProperty($thread, 'failedProviders', []);
        $this->setProperty($thread, 'datesGathered', []);

        $method = (new ReflectionClass($thread))->getMethod('run');
        $method->setAccessible(true);
        $method->invoke($thread);

        return $done;
    }

    public function testDayFailedBecauseOfABlockIsNotDone(): void
    {
        $done = $this->runDays([
            ['success' => true, 'blocked' => false],
            ['success' => false, 'blocked' => true],
            ['success' => false, 'blocked' => false], // Plain failure without block: nothing to retry
            ['success' => true, 'blocked' => true],   // A fallback provider succeeded despite a block
        ]);

        $this->assertSame(['2026-12-12', '2026-12-14', '2026-12-15'], $done);
    }

    public function testNothingIsGatheredOnceAborting(): void
    {
        $this->assertSame([], $this->runDays([['success' => true, 'blocked' => false]], true));
    }

    public function testDummyIsNotCachedWhenTheDayFailedBecauseOfABlock(): void
    {
        $cache = $this->createMock(CacheFile::class);
        $cache->expects($this->never())->method('store');

        $this->runDays([['success' => false, 'blocked' => true]], false, $cache, true);
    }

    public function testDummyIsCachedWhenTheDayFailedWithoutBlock(): void
    {
        $cache = $this->createMock(CacheFile::class);
        $cache->expects($this->once())->method('store')->with('TF1.fr_2026-12-12.xml');

        $this->runDays([['success' => false, 'blocked' => false]], false, $cache, true);
    }
}
