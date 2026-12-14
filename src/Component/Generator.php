<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component;

use racacax\XmlTv\Component\Exception\GenerationAbortedException;
use racacax\XmlTv\Configurator;
use racacax\XmlTv\StaticComponent\ChannelInformation;
use racacax\XmlTv\ValueObject\EPGDate;

abstract class Generator
{
    /**
     * @var XmlExporter
     */
    protected XmlExporter $exporter;
    /**
     * @var XmlFormatter
     */
    protected XmlFormatter $formatter;
    /**
     * @var CacheFile
     */
    protected CacheFile $cache;

    protected Configurator $configurator;

    public function __construct(Configurator $configurator)
    {
        $this->configurator = $configurator;
    }


    public array $guides;

    /**
     * @var array<string, bool> Providers that blocked us: they are ignored for the rest of the grab
     */
    protected array $blockedProviders = [];
    /**
     * @var array<string, int> Consecutive blocks by provider
     */
    protected array $blockCounters = [];
    protected ?string $abortProvider = null;
    /**
     * @var array<string, string[]> Dates (Y-m-d) gathered by channel (also the ones of the previous run when resuming)
     */
    protected array $doneDates = [];
    protected bool $resuming = false;
    protected ?ResumeState $resumeState = null;

    /**
     * @var ProviderInterface[] list of all provider
     */
    protected array $providers;

    public function addGuides(array $guidesAsArray): void
    {
        $this->guides = $guidesAsArray;
    }

    /**
     * @param ProviderInterface[] $providers
     */
    public function setProviders(array $providers): void
    {
        $this->providers = $providers;
    }

    /**
     * @return ProviderInterface[]
     */
    public function getProviders(array $list = []): array
    {
        $providers = $this->providers;
        if (!empty($this->blockedProviders)) {
            $providers = array_filter(
                $providers,
                fn (ProviderInterface $provider) => !isset($this->blockedProviders[Utils::extractProviderName($provider)])
            );
        }
        if (empty($list)) {
            return $providers;
        }

        return array_filter(
            $providers,
            function (ProviderInterface $provider) use ($list) {
                return
                    in_array(Utils::extractProviderName($provider), $list, true) ||
                    in_array(get_class($provider), $list, true);
            }
        );
    }

    public function getResumeState(): ResumeState
    {
        return $this->resumeState ??= new ResumeState();
    }

    public function setResumeState(ResumeState $resumeState): void
    {
        $this->resumeState = $resumeState;
    }

    /**
     * Continue a previous interrupted grab: channels/days already gathered won't be fetched again.
     * @return bool false if there is no usable state (the grab will start from scratch)
     */
    public function enableResume(): bool
    {
        $done = $this->getResumeState()->load();
        if ($done === null) {
            return false;
        }
        $this->resuming = true;
        $this->doneDates = $done;
        Logger::restoreLogData($this->getResumeState()->loadLog());

        return true;
    }

    /**
     * @return array<string, string[]>
     */
    public function getDoneDates(): array
    {
        return $this->doneDates;
    }

    public function markDone(string $channel, string $date): void
    {
        if (!in_array($date, $this->doneDates[$channel] ?? [], true)) {
            $this->doneDates[$channel][] = $date;
        }
    }

    /**
     * Records that a provider refused to serve us (access denied). Once the threshold of consecutive blocks is
     * reached, the provider is ignored for the rest of the grab, or the whole grab is stopped (exit_on_provider_block).
     */
    public function recordProviderBlock(string $provider): void
    {
        $this->blockCounters[$provider] = ($this->blockCounters[$provider] ?? 0) + 1;
        if ($this->blockCounters[$provider] < $this->configurator->getProviderBlockThreshold() || isset($this->blockedProviders[$provider])) {
            return;
        }
        $this->blockedProviders[$provider] = true;
        if ($this->configurator->isExitOnProviderBlock()) {
            $this->abortProvider ??= $provider;
            Logger::addAdditionalError('provider_blocked', "$provider blocked: generation stopped");
        } else {
            Logger::addAdditionalError('provider_blocked', "$provider blocked: disabled for the rest of the generation");
        }
    }

    public function recordProviderSuccess(string $provider): void
    {
        unset($this->blockCounters[$provider]);
    }

    public function isProviderBlocked(string $provider): bool
    {
        return isset($this->blockedProviders[$provider]);
    }

    public function isAborting(): bool
    {
        return $this->abortProvider !== null;
    }

    public function getAbortProvider(): ?string
    {
        return $this->abortProvider;
    }

    abstract protected function generateEpg(): void;

    /**
     * @throws GenerationAbortedException if a provider blocked us and exit_on_provider_block is enabled
     */
    public function generate(): void
    {
        if (!$this->resuming) {
            ProviderCache::clearCache();
        }
        $this->generateEpg();
        if ($this->isAborting()) {
            $this->getResumeState()->save($this->doneDates, $this->abortProvider, null, Logger::getLogData());
            Logger::save($this->guides);

            throw new GenerationAbortedException($this->abortProvider);
        }
        ProviderCache::clearCache();
        $this->getResumeState()->clear();
        Logger::save($this->guides);
    }

    public function getCache(): CacheFile
    {
        return $this->cache;
    }
    public function getConfigurator(): Configurator
    {
        return $this->configurator;
    }
    public function getFormatter(): XmlFormatter
    {
        return $this->formatter;
    }

    /**
     * @throws \Exception
     */
    public function exportEpg(string $exportPath): void
    {
        @mkdir($exportPath, 0777, true);

        foreach ($this->guides as $guide) {
            $channels = Utils::getChannelsFromGuide($guide);
            $defaultInfo = ChannelInformation::getInstance();
            $this->exporter->startExport($exportPath, $guide['filename']);
            $listCacheKey = [];
            $listAliases = [];
            foreach ($channels as $channelKey => $channelInfo) {
                $icon = $channelInfo['icon'] ?? $defaultInfo->getDefaultIcon($channelKey);
                $name = $channelInfo['name'] ?? $defaultInfo->getDefaultName($channelKey) ?? $channelKey;
                $alias = $channelInfo['alias'] ?? $channelKey;
                if ($alias != $channelKey) {
                    $listAliases[$channelKey] = $alias;
                }
                $this->exporter->addChannel($alias, $name, $icon);
                $listCacheKey = array_merge($listCacheKey, array_map(
                    function (EPGDate $epgDate) use ($channelKey) {
                        return sprintf('%s_%s.xml', $channelKey, $epgDate->getFormattedDate());
                    },
                    $this->configurator->getEpgDates()
                ));
            }
            foreach ($listCacheKey as $keyCache) {
                if (!$this->cache->getState($keyCache)) {
                    continue;
                }
                $cache = $this->cache->get($keyCache);
                $channelId = explode('_', $keyCache)[0];
                if (array_key_exists($channelId, $listAliases)) {
                    $cache = str_replace('channel="' . $channelId . '"', 'channel="' . $listAliases[$channelId] . '"', $cache);
                }

                try {
                    $this->exporter->addProgramsAsString(
                        $cache
                    );
                } catch (\Throwable $e) {
                    $this->cache->clear($keyCache);
                }
            }
            $this->exporter->stopExport();
        }
    }

    public function setExporter(XmlExporter $exporter): void
    {
        $this->exporter = $exporter;
        $this->formatter = $exporter->getFormatter();
    }


    public function setCache(CacheFile $cache): void
    {
        $this->cache = $cache;
    }

    public function clearCache(int $maxCacheDay): void
    {
        $this->cache->clearCache($maxCacheDay);
    }
}
