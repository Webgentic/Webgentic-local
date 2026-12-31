<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use RuntimeException;

/** A publish or an undo stopped, and some files of the website could not be put back as they were. */
final class LeftChangedException extends RuntimeException
{
    /** @param list<string> $paths */
    public static function after(\Throwable $failure, array $paths): self
    {
        return new self($failure->getMessage() . ' These files could not be put back, so check them on the website: '
            . implode(', ', $paths) . '.', 0, $failure);
    }
}
