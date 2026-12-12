<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Provider;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use racacax\XmlTv\Component\ChannelFactory;
use racacax\XmlTv\Component\Exception\NetworkConnectionException;
use racacax\XmlTv\Component\Exception\ProviderBlockedException;
use racacax\XmlTv\Component\ProviderCache;
use racacax\XmlTv\Component\Utils;
use racacax\XmlTv\Configurator;
use racacax\XmlTv\ValueObject\Channel;
use racacax\XmlTv\ValueObject\EPGEnum;

abstract class AbstractProvider
{
    /**
     * @var Client
     */
    protected $client;

    /**
     * @var array<string, string|number|array<string, string|number>>
     */
    protected $channelsList = [];

    /**
     * @var array<string, float>
     */
    protected static $priority;
    /**
     * Minimum delay in seconds between two requests actually sent by this provider (cache hits do not count), shared by
     * all the processes. 0 means no limit. For websites that are very sensitive to rate limit.
     */
    protected float $minRequestInterval = 0.0;
    private ?\Amp\Sync\Channel $workerChannel;

    // Todo: Add logo priority
    public function __construct(Client $client, string $jsonPath, float $priority)
    {
        if (empty($this->channelsList) && file_exists($jsonPath)) {
            $list = json_decode(
                file_get_contents($jsonPath) ?: '{}',
                true
            );
            $this->channelsList = is_array($list) ? $list : [];
        }

        //todo: to improve
        self::$priority[static::class] = $priority;
        $this->client = $client;
        $this->workerChannel = null;
    }

    public function setWorkerChannel(\Amp\Sync\Channel $channel): void
    {
        $this->workerChannel = $channel;
    }

    public static function getPriority(): float
    {
        return self::$priority[static::class];
    }

    public function getInstancePriority(): float
    {
        return static::getPriority();
    }

    public function setStatus(string $status): void
    {
        $this->workerChannel?->send($status);
    }

    /**
     * @return Channel|false
     */
    public function constructEPG(string $channel, string $date): Channel|bool
    {
        return ChannelFactory::createChannel($channel);
    }

    public function getLogo(string $channel): ?string
    {
        if (!$this->channelExists($channel)) {
            throw new \Exception("Channel $channel does not exist in this provider");
        }

        return null;
    }

    /**
     * @return array<string, string|number|array<string, string|number>>
     */
    public function getChannelsList(): array
    {
        return $this->channelsList;
    }

    public function channelExists(string $channel): bool
    {
        return isset($this->channelsList[$channel]);
    }

    public static function getMinMaxDate(string $date): array
    {
        $minStart = new \DateTimeImmutable($date, new \DateTimeZone('Europe/Paris'));
        $maxStart = $minStart->modify('+1 day')->modify('-1 second');

        return [$minStart, $maxStart];
    }

    private function throttle(): void
    {
        if ($this->minRequestInterval <= 0) {
            return;
        }
        $state = new ProviderCache('throttle_' . md5(static::class));
        @mkdir(dirname($state->getLockPath()), 0777, true);
        $fp = fopen($state->getLockPath(), 'c');
        if ($fp === false) {
            return;
        }
        flock($fp, LOCK_EX);
        $wait = (float) $state->getContent() + $this->minRequestInterval - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1000000));
        }
        $state->setContent((string) microtime(true));
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /**
     * For guides that only give the time of the programs: the hour when the clocks go back (02:00 to 03:00 in October)
     * exists twice. The second one is the right one when the first one would start before the end of the previous
     * program (the end is only known when the guide gives a duration).
     */
    protected function resolveRepeatedHour(\DateTimeImmutable $start, ?\DateTimeImmutable $previousEnd): \DateTimeImmutable
    {
        $second = $start->setTimestamp($start->getTimestamp() + 3600);
        $isRepeatedHour = $second->format('H:i') === $start->format('H:i') && $second->getOffset() !== $start->getOffset();
        if ($isRepeatedHour && $previousEnd !== null && $start->getTimestamp() < $previousEnd->getTimestamp() - 120) {
            return $second;
        }

        return $start;
    }

    /**
     * @param string $url
     * @param array<string, string> $headers
     * @param string|null $body If set, a POST request with this body is sent instead of a GET one
     * @return string
     */
    protected function getContentFromURL(string $url, array $headers = [], bool $ignoreCache = false, bool $decodeEntities = true, ?string $body = null): string
    {
        if (empty($headers['User-Agent'])) {
            $headers['User-Agent'] = 'Mozilla/5.0 (X11; Linux x86_64; rv:95.0) Gecko/20100101 Firefox/95.0';
        }
        $cache = new ProviderCache(md5($url.json_encode($headers).$body));
        if (!$ignoreCache) {
            $content = $cache->getContent();
            if (!empty($content)) {
                return $content;
            }
        }

        @mkdir(dirname($cache->getLockPath()), 0777, true);
        $fp = fopen($cache->getLockPath(), 'c');
        if ($fp !== false) {
            if (!flock($fp, LOCK_EX | LOCK_NB)) {
                $this->setStatus(Utils::colorize('Cache en attente...', 'yellow'));
                flock($fp, LOCK_EX);
            }
            // Another thread may have fetched and cached while we were waiting for the lock
            if (!$ignoreCache) {
                $content = $cache->getContent();
                if (!empty($content)) {
                    flock($fp, LOCK_UN);
                    fclose($fp);

                    return $content;
                }
            }
        }

        $this->throttle();

        try {
            $options = [
                'headers' => $headers,
                'connect_timeout' => 1,
                'timeout' => 20
            ];
            $response = $body === null
                ? $this->client->get($url, $options)
                : $this->client->post($url, $options + ['body' => $body]);
        } catch (ConnectException $e) {
            if ($fp !== false) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }

            throw new NetworkConnectionException('Connection failed: '.$e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            if ($fp !== false) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }

            return '';
        }
        $status = $response->getStatusCode();
        $rawContent = $response->getBody()->getContents();
        $content = $decodeEntities ? html_entity_decode($rawContent, ENT_QUOTES) : $rawContent;
        $isBlocked = $this->isBlockedResponse($status, $content);
        // Error pages (403, 429, 5xx...) must never be cached: they would be served again on the next call
        if (!$isBlocked && $status < 400) {
            $cache->setContent($content);
        }

        if ($fp !== false) {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
        if ($isBlocked) {
            throw new ProviderBlockedException(static::class." blocked (HTTP $status) on $url");
        }

        return $content;
    }

    /**
     * Tells if an answer means that the provider refuses to serve us (WAF, "Access Denied" page, etc.).
     * Providers sensitive to this should override it. A blocked answer throws ProviderBlockedException
     * from getContentFromURL() and is never cached.
     */
    public function isBlockedResponse(int $status, string $body): bool
    {
        return false;
    }


    public function getChannelStateFromTimes(array $startTimes, array $endTimes, Configurator $config): int
    {
        if (count($startTimes) == 0) {
            return EPGEnum::$NO_CACHE;
        }

        if (Utils::getTimeSpanFromStartAndEndTimes($startTimes, $endTimes) > $config->getMinEndTime()) {
            return EPGEnum::$FULL_CACHE;
        } else {
            return EPGEnum::$PARTIAL_CACHE;
        }
    }

    public function __toString()
    {
        return get_class($this);
    }
}
