<?php

declare(strict_types=1);

namespace Webgentic\Local\Support;

/**
 * Time, behind an interface, so expiry and lockout can be tested without sleeping.
 *
 * Every expiry check reads the clock through this, including the CMS sign-in ticket's `exp`,
 * which is checked against this server's clock and not the CMS's.
 */
interface Clock
{
    /** Unix seconds. */
    public function now(): int;

    /** ISO-8601 in UTC, for log lines and API responses. */
    public function iso(): string;
}
