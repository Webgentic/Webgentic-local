<?php

declare(strict_types=1);

namespace Webgentic\Local\Support;

/** The real clock. The only implementation used outside tests. */
final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }

    public function iso(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $this->now());
    }
}
