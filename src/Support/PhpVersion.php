<?php

declare(strict_types=1);

namespace Webgentic\Local\Support;

/**
 * Which PHP Webgentic Local runs on. It is the server's own copy, and the website may run another.
 *
 * 8.3 or newer is what it asks for. 8.2 still starts, with a warning, so that somebody who is moving a
 * server to a newer PHP is not locked out half way: php.net stopped mending security faults in 8.2 on
 * 31 December 2026. Anything older cannot read this code. `install.sh`, `bin/wgl` and `public/index.php`
 * say the same in words of their own, because they have to work where this class cannot be loaded.
 */
final class PhpVersion
{
    public const WANTED = 80300;
    public const OLDEST = 80200;

    /** @return 'ok'|'old'|'refused' */
    public static function state(int $id = PHP_VERSION_ID): string
    {
        return $id >= self::WANTED ? 'ok' : ($id >= self::OLDEST ? 'old' : 'refused');
    }

    /** What to say about a PHP that works but should be replaced, or null when there is nothing to say. */
    public static function warning(int $id = PHP_VERSION_ID): ?string
    {
        return self::state($id) === 'old'
            ? 'Webgentic Local runs on this PHP, but asks for 8.3 or newer: php.net stopped mending security faults in 8.2 on 31 December 2026.'
            : null;
    }
}
