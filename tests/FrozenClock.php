<?php

declare(strict_types=1);

namespace Webgentic\Local\Tests;

use Webgentic\Local\Support\Clock;

/** A clock the caller moves by hand, so that a test can reach an expiry without waiting. */
final class FrozenClock implements Clock
{
    public function __construct(private int $at = 1763640000)
    {
    }

    public function now(): int
    {
        return $this->at;
    }

    public function iso(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $this->at);
    }

    /** Move forward by $seconds and return the new time. */
    public function advance(int $seconds): int
    {
        return $this->at += $seconds;
    }

    public function set(int $at): void
    {
        $this->at = $at;
    }
}
