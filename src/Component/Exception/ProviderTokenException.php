<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Exception;

/**
 * Thrown when a provider cannot retrieve its authentication token (ex: blocked while asking for it).
 * It is not counted as a provider block (the IP may just be temporarily refused), but the channel/day must be retried
 * on a resumed run instead of being considered done.
 */
class ProviderTokenException extends \RuntimeException
{
}
