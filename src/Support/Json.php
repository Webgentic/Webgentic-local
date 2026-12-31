<?php

declare(strict_types=1);

namespace Webgentic\Local\Support;

use JsonException;

/**
 * JSON with exceptions on, and a hard cap on what a single encoded line may be.
 *
 * One very large event, such as an inline base64 image, would make every later read of an
 * append-only log slow. So a line over the cap has its long string fields truncated, and a
 * line still over the cap after that is replaced by a minimal record. Small events are not
 * touched, because the check only runs on a line that is already large.
 */
final class Json
{
    public const MAX_LINE_BYTES = 262144;
    public const MAX_FIELD_BYTES = 131072;

    /**
     * @param mixed $value
     * @throws JsonException
     */
    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, mixed>
     * @throws JsonException when the payload is not a JSON object.
     */
    public static function decodeObject(string $json): array
    {
        $value = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

        if (!is_array($value)) {
            throw new JsonException('Expected a JSON object.');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * Encode for an append-only log line, capping the result.
     *
     * @param array<string, mixed> $event
     */
    public static function encodeCapped(array $event): string
    {
        $line = self::encode($event);

        if (strlen($line) <= self::MAX_LINE_BYTES) {
            return $line;
        }

        $truncated = self::truncateStrings($event, self::MAX_FIELD_BYTES);
        $truncated['_truncated'] = true;
        $line = self::encode($truncated);

        if (strlen($line) <= self::MAX_LINE_BYTES) {
            return $line;
        }

        return self::encode([
            '_truncated' => true,
            '_dropped' => true,
            'kind' => is_string($event['kind'] ?? null) ? $event['kind'] : 'unknown',
            'at' => $event['at'] ?? null,
        ]);
    }

    /**
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function truncateStrings(array $node, int $limit): array
    {
        foreach ($node as $key => $value) {
            if (is_string($value) && strlen($value) > $limit) {
                $node[$key] = substr($value, 0, $limit) . '...[truncated]';
            } elseif (is_array($value)) {
                $node[$key] = self::truncateStrings($value, $limit);
            }
        }

        return $node;
    }
}
