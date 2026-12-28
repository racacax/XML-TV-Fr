<?php

// Shared by the channel audit scripts

declare(strict_types=1);

const ROOT = __DIR__ . '/../..';

function readJson(string $path): array
{
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

/** Id of a channel for its provider, from a value of a channel list (scalar, object or list of sources) */
function sourceId(mixed $value): string
{
    if (!is_array($value)) {
        return (string) $value;
    }
    if (isset($value['region'])) {
        return "{$value['region']}:{$value['id']}";
    }

    return (string) ($value['id'] ?? $value['slug'] ?? json_encode($value));
}
