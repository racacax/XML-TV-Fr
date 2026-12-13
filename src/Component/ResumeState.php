<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component;

/**
 * Keeps track of the channels/days already gathered when a grab is interrupted (ex: provider blocking us),
 * so the next run started with --resume only does the remaining work.
 *
 * The state only makes sense for the day it has been written (the dates to gather are relative to today).
 */
class ResumeState
{
    public const DEFAULT_PATH = 'var/resume_state.json';
    private const VERSION = 1;

    private string $path;

    public function __construct(string $path = self::DEFAULT_PATH)
    {
        $this->path = $path;
    }

    public function exists(): bool
    {
        return file_exists($this->path);
    }

    /**
     * @param string|null $today Date (Y-m-d) the state must have been written on. Default: today (Europe/Paris)
     * @return array<string, string[]>|null Dates done by channel (['TF1.fr' => ['2026-12-12']]), null if there is no usable state
     */
    public function load(?string $today = null): ?array
    {
        if (!file_exists($this->path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($this->path), true);
        if (!is_array($data) || ($data['version'] ?? null) !== self::VERSION || !is_array($data['done'] ?? null)) {
            return null;
        }
        if (($data['day'] ?? null) !== ($today ?? self::today())) {
            return null;
        }
        $done = [];
        foreach ($data['done'] as $channel => $dates) {
            if (is_string($channel) && is_array($dates)) {
                $done[$channel] = array_values(array_unique(array_filter($dates, 'is_string')));
            }
        }

        return $done;
    }

    /**
     * @param array<string, string[]> $done Dates done by channel
     * @param array $logData Logs collected so far (Logger::getLogData()), so the logs of a resumed grab are complete
     */
    public function save(array $done, ?string $blockedProvider = null, ?string $today = null, array $logData = []): void
    {
        @mkdir(dirname($this->path), 0777, true);
        $json = json_encode([
            'version' => self::VERSION,
            'day' => $today ?? self::today(),
            'blocked_provider' => $blockedProvider,
            'done' => $done,
            'log' => $logData,
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false) {
            return;
        }
        // atomic write: a crash must not leave a truncated state
        $tmp = $this->path.'.tmp';
        if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $this->path)) {
            @unlink($tmp);
        }
    }

    /**
     * @return array Logs saved with the state (empty if there is no usable state)
     */
    public function loadLog(?string $today = null): array
    {
        if ($this->load($today) === null) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->path), true);

        return is_array($data['log'] ?? null) ? $data['log'] : [];
    }

    public function clear(): void
    {
        if (file_exists($this->path)) {
            @unlink($this->path);
        }
    }

    private static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
    }
}
