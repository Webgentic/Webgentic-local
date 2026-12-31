<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;

/**
 * The stylesheet, script and template checks, the Magento layout rule, and the accessibility
 * cautions. Checks fail only on what is certainly broken; cautions never block.
 */

return static function (Harness $h): void {
    $check = static function (Harness $h, array $site, array $files): array {
        $siteDir = $h->tempDir('wgl-adv-site');
        $stageDir = $h->tempDir('wgl-adv-stage');

        foreach ($site as $path => $content) {
            $h->writeFile($siteDir . '/' . $path, $content);
        }

        $stage = new Stage($stageDir, $siteDir, DenyList::forInstall(new PlainPhp(), $siteDir, []));

        foreach ($files as $path => $content) {
            $h->writeFile($stageDir . '/' . $path, $content);
        }

        return (new SyntaxCheck(PHP_BINARY))->check($stage, (new Differ())->compare($stage));
    };

    $css = static fn (string $bytes): array => SyntaxCheck::css('a.css', $bytes);
    $js = static fn (string $bytes): array => SyntaxCheck::js('a.js', $bytes);
    $twig = static fn (string $bytes): array => SyntaxCheck::twig('a.twig', $bytes);

    $h->run('css: balanced braces pass', function (Harness $h) use ($css): void {
        $r = $css("/* c */\nbody { color: red; }\n@media (min-width: 1px) {\n  a { b: c }\n}\n");
        $h->assertSame('passed', $r['status']);
    });

    $h->run('css: an unclosed brace fails on the line it opened', function (Harness $h) use ($css): void {
        $r = $css("a { x: y }\n\nb {\n  c: d;\n");
        $h->assertSame('failed', $r['status']);
        $h->assertSame(3, $r['line']);
        $h->assertContains('A { opened on line 3 is never closed.', $r['message']);

        $stray = $css("a { x: y }\n}\n");
        $h->assertSame(2, $stray['line']);
        $h->assertContains('There is a } on line 2 with no { before it.', $stray['message']);
    });

    $h->run('css: a brace in a comment or a string is ignored; an open comment or string fails', function (Harness $h) use ($css): void {
        $h->assertSame('passed', $css("/* { */\na::before { content: \"}\"; }\nb::after { content: '{'; }\n")['status']);

        $comment = $css("a { }\n\n/* never ends\n");
        $h->assertSame('failed', $comment['status']);
        $h->assertSame(3, $comment['line']);
        $h->assertContains('A comment opened on line 3 is never closed.', $comment['message']);

        $string = $css("a { content: \"abc;\n}\n");
        $h->assertSame('failed', $string['status']);
        $h->assertSame(1, $string['line']);
    });

    $h->run('js: a valid file with a pattern, a template with ${} and comments passes', function (Harness $h) use ($js): void {
        $source = <<<'JS'
// it's a comment with a ( bracket
/* and a { block comment ' */
const re = /[/)]+\/x(y)/gi;
const a = 10 / 2 / 5;
function f(items) {
    const t = `row ${items.map((i) => `<li>${i}</li>`).join('')} done {`;
    if (/^a\/b$/.test(t)) { return [1, 2]; }
    return t.replace(/'/g, "\"") + '}';
}
JS;
        $r = $js($source);
        $h->assertSame('passed', $r['status'], $r['message']);
    });

    $h->run('js: mismatched and unclosed brackets, comments and strings fail on the right line', function (Harness $h) use ($js): void {
        $mismatch = $js("function f() {\n  return [1, 2);\n}\n");
        $h->assertSame('failed', $mismatch['status']);
        $h->assertSame(2, $mismatch['line']);
        $h->assertContains('The [ opened on line 2 does not match the ) on line 2.', $mismatch['message']);

        $open = $js("if (a) {\n  b();\n\nfoo(\n");
        $h->assertSame(4, $open['line']);
        $h->assertContains('A ( opened on line 4 is never closed.', $open['message']);

        $stray = $js("a();\n}\n");
        $h->assertSame(2, $stray['line']);
        $h->assertContains('There is a } on line 2 with no { before it.', $stray['message']);

        $comment = $js("a();\n/* oops\nb();\n");
        $h->assertSame(2, $comment['line']);

        $string = $js("a();\nvar s = 'abc;\nb();\n");
        $h->assertSame(2, $string['line']);

        $template = $js("a();\nvar s = `abc\n\nb();\n");
        $h->assertSame(2, $template['line']);
    });

    $h->run('twig: balanced if, for and block tags pass', function (Harness $h) use ($twig): void {
        $source = "{% extends 'base.twig' %}\n{# note {% if #}\n{% block body %}\n{%- if a -%}\n{% for x in y %}{{ {k: {j: 1}} }}{% else %}none{% endfor %}\n{% elseif b %}x{% else %}y{% endif %}\n{% set c %}cap{% endset %}{% set d = 1 %}\n{% block title page_title %}\n{% endblock body %}\n";
        $r = $twig($source);
        $h->assertSame('passed', $r['status'], $r['message']);
    });

    $h->run('twig: an unclosed tag, a mismatched end tag and a stray else fail', function (Harness $h) use ($twig): void {
        $open = $twig("a\n\n\n\n{% if x %}\nb\n");
        $h->assertSame('failed', $open['status']);
        $h->assertSame(5, $open['line']);
        $h->assertContains('{% if %} on line 5 is never closed with {% endif %}.', $open['message']);

        $mismatch = $twig("{% if a %}\n\n{% endfor %}\n");
        $h->assertSame(3, $mismatch['line']);
        $h->assertContains('{% endfor %} on line 3 does not match {% if %} opened on line 1.', $mismatch['message']);

        $delimiter = $twig("a\n{{ name\n");
        $h->assertContains('A {{ opened on line 2 is never closed.', $delimiter['message']);

        $else = $twig("{% block a %}{% else %}{% endblock %}");
        $h->assertSame('failed', $else['status']);
    });

    $h->run('twig: the contents of verbatim are not parsed', function (Harness $h) use ($twig): void {
        $r = $twig("{% verbatim %}{% if x %} {{ never {% endverbatim %}\n{% if y %}z{% endif %}\n");
        $h->assertSame('passed', $r['status'], $r['message']);
        $h->assertSame('failed', $twig("{% verbatim %} no end")['status']);
    });

    $h->run('magento layout xml must start with page or layout', function (Harness $h) use ($check): void {
        $results = $check($h, [], [
            'app/design/view/layout/bad.xml' => "<config>\n</config>\n",
            'app/design/view/layout/good.xml' => "<page>\n</page>\n",
            'etc/other.xml' => "<config>\n</config>\n",
        ]);
        $byPath = array_column($results, null, 'path');

        $h->assertSame('failed', $byPath['app/design/view/layout/bad.xml']['status']);
        $h->assertContains('must start with <page> or <layout>; this one starts with <config>', $byPath['app/design/view/layout/bad.xml']['message']);
        $h->assertSame('passed', $byPath['app/design/view/layout/good.xml']['status']);
        $h->assertSame('passed', $byPath['etc/other.xml']['status']);
    });

    $h->run('an image without alt on an added line gives one caution, and an empty alt gives none', function (Harness $h) use ($check): void {
        $results = $check($h, [], [
            'a.html' => "<p>hi</p>\n<img src=\"a.png\">\n<img src=\"b.png\" alt=\"\">\n<img src=\"<?= \$x ?>\" alt=\"<?= \$y ?>\">\n",
        ]);

        $h->assertCount(1, $results);
        $h->assertSame(SyntaxCheck::CAUTION, $results[0]['status']);
        $h->assertSame('a11y', $results[0]['kind']);
        $h->assertSame(2, $results[0]['line']);
        $h->assertContains('An image on line 2 has no alt text', $results[0]['message']);
        $h->assertCount(0, SyntaxCheck::failures($results), 'A caution never blocks Approve.');
    });

    $h->run('lines the change did not add never produce cautions', function (Harness $h) use ($check): void {
        $old = "<img src=\"old.png\">\n<p>one</p>\n<p>two</p>\n";
        $results = $check($h, ['t.phtml' => $old], ['t.phtml' => $old . "<p>three</p>\n"]);

        $h->assertCount(0, array_filter($results, static fn (array $r): bool => $r['kind'] === 'a11y'));
    });

    $h->run('links, buttons, fields and headings are cautioned only when clearly wrong', function (Harness $h) use ($check): void {
        $results = $check($h, [], ['t.twig' => implode("\n", [
            '<a href="/x"></a>',
            '<a href="/x"><img src="i.png" alt="Home"></a>',
            '<a href="/x" aria-label="Home"><svg></svg></a>',
            '<a href="/x">{{ label }}</a>',
            '<button><svg></svg></button>',
            '<button>Save</button>',
            '<input type="text" name="q">',
            '<input type="text" id="q" name="q">',
            '<input type="hidden" name="t">',
            '<label>Name <input name="n"></label>',
            '<h2>A</h2>',
            '<h4>B</h4>',
            '',
        ])]);
        $messages = array_column(array_filter($results, static fn (array $r): bool => $r['kind'] === 'a11y'), 'message', 'line');

        $h->assertSame(
            [1, 5, 7, 12],
            array_keys($messages)
        );
        $h->assertContains('A link on line 1 has no text', $messages[1]);
        $h->assertContains('A button on line 5 has no text', $messages[5]);
        $h->assertContains('A form field on line 7 may have no label.', $messages[7]);
        $h->assertContains('A heading on line 12 jumps from h2 to h4.', $messages[12]);
    });

    $h->run('at most five cautions per file, then a count of the rest', function (Harness $h) use ($check): void {
        $lines = array_fill(0, 8, '<img src="a.png">');
        $results = $check($h, [], ['many.html' => implode("\n", $lines) . "\n"]);

        $h->assertCount(6, $results, 'Five cautions and the count line.');
        $h->assertSame('and 3 more places', $results[5]['message']);
        $h->assertNull($results[5]['line']);
    });
};
