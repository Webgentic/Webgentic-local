<?php

declare(strict_types=1);

namespace Webgentic\Local\Support;

/**
 * Reading a file of the website.
 *
 * Whoever can write to the website can turn a name into a link between a look at it and the open.
 * The service may read things the website may not, its Claude token among them, so it judges the
 * file it holds open and not only the name it asked for.
 */
final class PlainFile
{
    /**
     * @return resource|null Open for reading, or null when this is not a plain file that others
     *                       than its owner may read.
     */
    public static function open(string $path)
    {
        clearstatcache(true);
        $named = @lstat($path);

        // Looked at first as well, so that a pipe is never waited on.
        if ($named === false || ($named['mode'] & 0170000) !== 0100000) {
            return null;
        }

        $handle = @fopen($path, 'rbn');

        if ($handle === false) {
            return null;
        }

        $held = fstat($handle);

        if (
            $held === false || !self::forOthers($held['mode'])
            || $held['ino'] !== $named['ino'] || $held['dev'] !== $named['dev']
        ) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * Whether a mode is that of a plain file its group or everybody may read. The service's own
     * secrets are for their owner alone. Windows reports every file as readable by all.
     */
    public static function forOthers(int $mode): bool
    {
        return ($mode & 0170000) === 0100000 && ($mode & 0044) !== 0;
    }

    /** The real path of a folder as it is now, not as PHP remembers it, or null. */
    public static function folder(string $path): ?string
    {
        clearstatcache(true);
        $real = realpath($path);

        return $real === false ? null : $real;
    }
}
