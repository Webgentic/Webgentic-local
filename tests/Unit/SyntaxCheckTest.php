<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;

/**
 * The checks before Approve: php -l on staged PHP, and parsing JSON and XML. They run on the
 * staging copy, report the line, and never run the file.
 */

return static function (Harness $h): void {
    $staged = static function (Harness $h, array $files): array {
        $site = $h->tempDir('wgl-lint-site');
        $stageDir = $h->tempDir('wgl-lint-stage');
        $stage = new Stage($stageDir, $site, DenyList::forInstall(new PlainPhp(), $site, []));

        foreach ($files as $path => $content) {
            $h->writeFile($stageDir . '/' . $path, $content);
        }

        return [$stage, (new Differ())->compare($stage)];
    };

    $h->run('a PHP file that parses passes, naming the PHP version', function (Harness $h) use ($staged): void {
        [$stage, $diffs] = $staged($h, ['ok.php' => "<?php\necho 'hi';\n"]);
        $results = (new SyntaxCheck(PHP_BINARY))->check($stage, $diffs);

        $h->assertCount(1, $results);
        $h->assertSame('passed', $results[0]['status']);
        $h->assertContains('PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $results[0]['message']);
    });

    $h->run('a PHP file that does not parse fails, with the line and the relative path', function (Harness $h) use ($staged): void {
        [$stage, $diffs] = $staged($h, ['theme/header.php' => "<?php\nif (true) {\n    echo 'x';\n}}\n"]);
        $results = (new SyntaxCheck(PHP_BINARY))->check($stage, $diffs);

        $h->assertSame('failed', $results[0]['status']);
        $h->assertSame(4, $results[0]['line']);
        $h->assertContains("'}'", $results[0]['message']);
        $h->assertNotContains($stage->dir(), $results[0]['message'], 'The staging path is never shown.');
        $h->assertCount(1, SyntaxCheck::failures($results));
    });

    $h->run('php -l does not run the file', function (Harness $h) use ($staged): void {
        $marker = $h->tempDir('wgl-lint-marker') . '/ran';
        [$stage, $diffs] = $staged($h, ['x.php' => "<?php\nfile_put_contents(" . var_export($marker, true) . ", 'yes');\n"]);
        (new SyntaxCheck(PHP_BINARY))->check($stage, $diffs);

        $h->assertFalse(is_file($marker));
    });

    $h->run('JSON, XML and stylesheets are parsed', function (Harness $h) use ($staged): void {
        [$stage, $diffs] = $staged($h, [
            'theme.json' => "{\n  \"version\": 3,\n  \"styles\": {},\n}\n",
            'layout.xml' => "<page>\n  <body>\n</page>\n",
            'style.css' => "h1 {\n",
        ]);
        $results = (new SyntaxCheck(PHP_BINARY))->check($stage, $diffs);
        $byPath = array_column($results, null, 'path');

        $h->assertCount(3, $results, 'JSON, XML and the stylesheet.');
        $h->assertSame('failed', $byPath['theme.json']['status']);
        $h->assertSame(4, $byPath['theme.json']['line']);
        $h->assertSame('failed', $byPath['layout.xml']['status']);
        $h->assertNotNull($byPath['layout.xml']['line']);
    });

    $h->run('a PHP that cannot be started is reported as not checked, not as a pass', function (Harness $h) use ($staged): void {
        [$stage, $diffs] = $staged($h, ['ok.php' => "<?php\n"]);
        $results = (new SyntaxCheck('/no/such/php-binary'))->check($stage, $diffs);

        $h->assertNotSame('passed', $results[0]['status']);
        $h->assertCount(0, SyntaxCheck::failures($results), 'Not checked does not block Approve.');
    });

    $h->run('a minified file is not checked rather than refused, and export default /x/ is a pattern', function (Harness $h): void {
        $min = SyntaxCheck::js('dist/app.min.js', 'var a=' . str_repeat('[1,', 400) . '1' . str_repeat(']', 399) . ';');
        $h->assertSame(SyntaxCheck::SKIPPED, $min['status'], 'A build output with a missing bracket is not blocked.');
        $h->assertContains('minified', $min['message']);
        $h->assertSame(SyntaxCheck::SKIPPED, SyntaxCheck::css('a.min.css', str_repeat('a{b:c}', 300) . 'x{')['status']);

        $pattern = SyntaxCheck::js('regex.mjs', "export default /[`(]/;
");
        $h->assertSame(SyntaxCheck::PASSED, $pattern['status'], $pattern['message']);
        $h->assertSame(SyntaxCheck::FAILED, SyntaxCheck::js('menu.js', "if (a) {
  run(];
")['status']);
        // From Magento's editor plugins: a pattern after => and after +.
        $h->assertSame(SyntaxCheck::PASSED, SyntaxCheck::js('a.js', "const f = c => /^[(\[{ ]$/.test(c);
")['status']);
        $h->assertSame(SyntaxCheck::PASSED, SyntaxCheck::js('b.js', "var r = RegExp(/(a)/.source + '(?:' + /\"[^\"]*\"|<[^<>]*>/.source + ')');
")['status']);
        $h->assertSame(SyntaxCheck::PASSED, SyntaxCheck::js('c.js', "var n = i++ / 2; var m = (a) / (b);
")['status']);
    });
};
