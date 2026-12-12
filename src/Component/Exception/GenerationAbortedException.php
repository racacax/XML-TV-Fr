<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Exception;

/**
 * Thrown by the generator when the EPG grab has been stopped because a provider is blocking us
 * (only when exit_on_provider_block is enabled). The state has been saved so the grab can be resumed with --resume.
 */
class GenerationAbortedException extends \RuntimeException
{
    public const EXIT_CODE = 3;

    private string $provider;

    public function __construct(string $provider)
    {
        $this->provider = $provider;
        parent::__construct("Provider $provider blocked: generation stopped.");
    }

    public function getProvider(): string
    {
        return $this->provider;
    }
}
