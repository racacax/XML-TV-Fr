<?php

declare(strict_types=1);

namespace racacax\XmlTvTest\Unit\Component;

use PHPUnit\Framework\TestCase;
use racacax\XmlTv\Component\ResumeState;

class ResumeStateTest extends TestCase
{
    private string $path = 'var/test/resume/state.json';

    protected function setUp(): void
    {
        parent::setUp();
        @unlink($this->path);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    public function testLoadWithoutFileReturnsNull(): void
    {
        $this->assertNull((new ResumeState($this->path))->load());
    }

    public function testSaveThenLoad(): void
    {
        $state = new ResumeState($this->path);
        $state->save(['TF1.fr' => ['2026-12-12', '2026-12-13']], 'MyCanal', '2026-12-12');

        $this->assertTrue($state->exists());
        $this->assertSame(['TF1.fr' => ['2026-12-12', '2026-12-13']], $state->load('2026-12-12'));
    }

    public function testStateOfAnotherDayIsIgnored(): void
    {
        $state = new ResumeState($this->path);
        $state->save(['TF1.fr' => ['2026-12-12']], null, '2026-12-12');

        $this->assertNull($state->load('2026-12-13'));
    }

    public function testCorruptedOrUnknownVersionIsIgnored(): void
    {
        @mkdir(dirname($this->path), 0777, true);
        $state = new ResumeState($this->path);

        file_put_contents($this->path, 'not json');
        $this->assertNull($state->load('2026-12-12'));

        file_put_contents($this->path, json_encode(['version' => 99, 'day' => '2026-12-12', 'done' => []]));
        $this->assertNull($state->load('2026-12-12'));
    }

    public function testClear(): void
    {
        $state = new ResumeState($this->path);
        $state->save([], null);
        $state->clear();

        $this->assertFalse($state->exists());
        // Clearing twice is harmless
        $state->clear();
    }

    public function testLogsAreKeptWithTheState(): void
    {
        $state = new ResumeState($this->path);
        $log = ['channels' => ['2026-12-12' => ['TF1.fr' => ['success' => true, 'provider' => 'Orange']]]];
        $state->save(['TF1.fr' => ['2026-12-12']], 'MyCanal', '2026-12-12', $log);

        $this->assertSame($log, $state->loadLog('2026-12-12'));
        $this->assertSame([], $state->loadLog('2026-12-13'), 'Logs of another day are ignored');
        $this->assertSame([], (new ResumeState('var/test/resume/missing.json'))->loadLog());
    }

    public function testInvalidUtf8InLogsDoesNotCorruptTheState(): void
    {
        $state = new ResumeState($this->path);
        $state->save(['TF1.fr' => ['2026-12-12']], 'MyCanal', '2026-12-12', ['title' => "bad \xB1 byte"]);

        $this->assertSame(['TF1.fr' => ['2026-12-12']], $state->load('2026-12-12'));
        $this->assertFileDoesNotExist($this->path.'.tmp');
    }

    public function testSaveKeepsPreviousStateWhenItCannotBeWritten(): void
    {
        $state = new ResumeState($this->path);
        $state->save(['TF1.fr' => ['2026-12-12']], null, '2026-12-12');
        // A directory in place of the temp file makes the write fail
        mkdir($this->path.'.tmp');

        try {
            $state->save(['M6.fr' => ['2026-12-12']], null, '2026-12-12');
            $this->assertSame(['TF1.fr' => ['2026-12-12']], $state->load('2026-12-12'));
        } finally {
            rmdir($this->path.'.tmp');
        }
    }
}
