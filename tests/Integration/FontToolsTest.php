<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/** The site's fonts: found, changed everywhere, and nothing written until review and publish. */
return static function (Harness $h): void {
    $theme = 'wp-content/themes/demo/';

    $conversation = static fn (array $f): int =>
        (int) $f['verb']('conversation.create', $f['owner']['auth'] + ['title' => 'work'])['id'];

    $staged = static function (array $f, int $id, string $path): string {
        $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];

        return (string) @file_get_contents($dir . '/' . $path);
    };

    $sheet = "body { font-family: Georgia,   \"Times New Roman\", serif; color: #111 }\n"
        . "h1, h2 { font-family: Georgia, \"Times New Roman\", serif !important; }\n"
        . "/* p { font-family: Comic Sans MS, cursive } */\n"
        . "@font-face { font-family: \"Brand\"; src: url(brand.woff2) }\n"
        . ".i { font-family: \"Font Awesome 6 Free\", sans-serif }\n"
        . ".j { font-family: inherit }\n"
        . ".k { font-family: var(--body) }\n"
        . "button { font-family: Verdana, Geneva, sans-serif }\n"
        . ":root { --body: Verdana, Geneva, sans-serif; --gap: 4px; --x: Georgia, \"Times New Roman\", serif }\n";

    $h->run('FONT: found by what is a font list, not by what looks like one', function (Harness $h) use ($theme, $sheet): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . F::CSS, $sheet);
        $h->writeFile($f['site'] . '/' . $theme . 'other.css', "p { font-family: Georgia, \"Times New Roman\", serif }\n");
        $r = $f['verb']('site.fonts', $f['owner']['auth']);
        $first = $r['fonts'][0];
        $h->assertSame('Georgia, "Times New Roman", serif', $first['value']);
        $h->assertSame('Georgia', $first['name']);
        $h->assertSame(4, $first['count']);
        $h->assertSame(2, $first['files']);
        $h->assertTrue(in_array('headings', $first['where'], true) && in_array('the whole page', $first['where'], true));
        $values = array_column($r['fonts'], 'value');
        $h->assertSame(2, count($values), 'Only Georgia and Verdana: no @font-face, icon, comment, inherit or var().');
        $h->assertTrue(in_array('Verdana, Geneva, sans-serif', $values, true));
        $h->assertSame('Arial, Helvetica, sans-serif', $r['choices'][0]['value']);
        $h->assertSame('Georgia', array_column($r['choices'], 'name', 'value')['Georgia, "Times New Roman", serif']);
    });

    $h->run('FONT: a name that holds a size too is not a font list', function (Harness $h): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . F::CSS, ":root{--a:400 16px/1.5 \"Open Sans\", sans-serif;--b:italic medium Georgia, serif;--c:\"Source Sans 3\", sans-serif}\nbody{font:var(--a)}\n");
        $h->assertSame(['"Source Sans 3", sans-serif'], array_column($f['verb']('site.fonts', $f['owner']['auth'])['fonts'], 'value'));
    });
};
