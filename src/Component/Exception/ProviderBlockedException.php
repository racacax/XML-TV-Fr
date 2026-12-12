<?php

declare(strict_types=1);

namespace racacax\XmlTv\Component\Exception;

/**
 * Thrown when a provider answers but refuses to serve us (e.g. "Access Denied" page, HTTP 403 from a WAF).
 * Distinct from NetworkConnectionException (no answer) and from plain data errors (valid answer, no usable content).
 */
class ProviderBlockedException extends \RuntimeException
{
}
