<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Allowed, or refused with a reason.
 *
 * The reason is what the agent reads back when the guard refuses a call, and what the audit
 * log records. Every refusal should say what was refused and why, in a sentence a person can
 * act on, naming the path.
 */
final class Verdict
{
    private function __construct(
        public readonly bool $allowed,
        public readonly string $reason
    ) {
    }

    public static function allow(): self
    {
        return new self(true, '');
    }

    public static function refuse(string $reason): self
    {
        return new self(false, $reason);
    }
}
