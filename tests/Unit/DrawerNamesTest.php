<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * A second function of one name silently takes the first one's place, and only the browser notices.
 */

return static function (Harness $h): void {
    $h->run('drawer names: no function of app.js is declared twice at its top level', function (Harness $h): void {
        preg_match_all('~^    function (\w+)\(~m', (string) file_get_contents(__DIR__ . '/../../public/assets/app.js'), $found);
        $twice = array_keys(array_filter(array_count_values($found[1]), static fn (int $n): bool => $n > 1));
        $h->assertSame([], $twice);
    });
};
