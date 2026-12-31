<?php

declare(strict_types=1);

use Webgentic\Local\Support\PhpVersion;
use Webgentic\Local\Tests\Harness;

/** Which PHP it asks for, which it still starts on, and that an older one is told so in words. */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);

    $h->run('8.3 and newer are fine, 8.2 starts with a warning, older is refused', function (Harness $h): void {
        $h->assertSame(['refused', 'refused', 'old', 'old', 'ok', 'ok', 'ok'], array_map(PhpVersion::state(...), [70433, 80134, 80200, 80237, 80300, 80429, 80514]));
        $h->assertContains('8.3 or newer', (string) PhpVersion::warning(80237));
        $h->assertSame(null, PhpVersion::warning(80300));
    });

    $h->run('the files a person starts can be read by an older PHP, up to the sentence that says what is needed', function (Harness $h) use ($root): void {
        foreach (['bin/wgl', 'public/index.php'] as $file) {
            $code = (string) file_get_contents($root . '/' . $file);
            // What PHP 7.4 cannot read would end in a parse error, before the sentence.
            $newer = array_filter(PhpToken::tokenize($code), static fn (PhpToken $t): bool => $t->is([T_MATCH, T_NULLSAFE_OBJECT_OPERATOR, T_ATTRIBUTE, T_ENUM, T_READONLY]));
            $h->assertSame([], array_values(array_map(static fn (PhpToken $t): string => $t->text . ' on line ' . $t->line, $newer)), $file);
            $check = strpos($code, 'PHP_VERSION_ID < ' . PhpVersion::OLDEST);
            $h->assertTrue($check !== false && $check < strpos($code, "/src/autoload.php'"), $file . ' asks before it loads anything.');
            $h->assertContains('needs PHP 8.3 or newer', $code);
        }
    });

    $h->run('the installer script and composer.json say the same', function (Harness $h) use ($root): void {
        $script = (string) file_get_contents($root . '/install.sh');
        $h->assertContains('PHP_VERSION_ID >= ' . PhpVersion::OLDEST, $script);
        $h->assertContains('needs PHP 8.3 or newer', $script);
        $h->assertSame('>=8.3', json_decode((string) file_get_contents($root . '/composer.json'), true)['require']['php']);
    });
};
