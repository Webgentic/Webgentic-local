<?php

declare(strict_types=1);

namespace Webgentic\Local\Agent;

use Webgentic\Local\Support\Json;

/**
 * One append-only JSONL file per turn: the transcript's source of truth.
 *
 * It is a file and not a database table because an append-only file is cheap to poll by byte
 * offset and survives a restart of either end. The `turns` row holds the path and the byte
 * count; the events live here.
 *
 * A reader asks for everything past the byte offset it already has, so a long turn is not
 * re-read on every poll.
 */
final class StreamLog
{
    public function __construct(private string $path)
    {
    }

    public function path(): string
    {
        return $this->path;
    }

    public function create(): void
    {
        $dir = dirname($this->path);

        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        if (!is_file($this->path)) {
            @touch($this->path);
            @chmod($this->path, 0600);
        }
    }

    /**
     * Append one event.
     *
     * @param array<string, mixed> $event
     */
    public function append(array $event): void
    {
        $line = Json::encodeCapped($event);

        // Lock so two writers cannot interleave bytes: a torn line would break later reads.
        @file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    public function bytes(): int
    {
        clearstatcache(true, $this->path);

        return is_file($this->path) ? (int) filesize($this->path) : 0;
    }

    /**
     * Read events from $offset onwards.
     *
     * Returns the new offset so the caller can poll again from where this stopped. A partial
     * final line (a write still in progress) is not returned, and the offset stops before it,
     * so the next poll picks it up whole.
     *
     * @return array{events: list<array<string, mixed>>, offset: int, total: int}
     */
    public function read(int $offset = 0, int $maxBytes = 0): array
    {
        $total = $this->bytes();

        if ($total === 0 || $offset >= $total) {
            return ['events' => [], 'offset' => max(0, min($offset, $total)), 'total' => $total];
        }

        // A negative offset reads from the start. An offset past the end returned above, with
        // the offset clamped to the file size.
        if ($offset < 0) {
            $offset = 0;
        }

        $handle = @fopen($this->path, 'rb');

        if ($handle === false) {
            return ['events' => [], 'offset' => $offset, 'total' => $total];
        }

        try {
            fseek($handle, $offset);
            // $maxBytes bounds one reply. Lines are capped well below it, so a bounded chunk
            // still ends in at least one complete line, and the caller resumes from the offset.
            $length = max(0, $total - $offset);
            $length = $maxBytes > 0 ? min($length, $maxBytes) : $length;
            $chunk = (string) fread($handle, $length);
        } finally {
            fclose($handle);
        }

        $lastNewline = strrpos($chunk, "\n");

        if ($lastNewline === false) {
            return ['events' => [], 'offset' => $offset, 'total' => $total];
        }

        $complete = substr($chunk, 0, $lastNewline + 1);
        $events = [];

        foreach (explode("\n", $complete) as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            try {
                $events[] = Json::decodeObject($line);
            } catch (\JsonException) {
                // Report a line that will not parse, so the transcript shows a gap and not
                // a silent loss.
                $events[] = ['kind' => 'unparseable', 'bytes' => strlen($line)];
            }
        }

        return ['events' => $events, 'offset' => $offset + strlen($complete), 'total' => $total];
    }
}
