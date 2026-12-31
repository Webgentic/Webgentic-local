<?php

declare(strict_types=1);

use Webgentic\Local\Seo\AskFirst;
use Webgentic\Local\Seo\Facts;
use Webgentic\Local\Seo\Words;
use Webgentic\Local\Tests\Harness;

/**
 * The readers behind Seo\AskFirst, at their edges: Blocks (what a line of code stands under),
 * RuleFiles (the settings of a server or a host), Facts and Words. What they cannot tell must
 * lead to a question.
 */

return static function (Harness $h): void {
    $one = static fn (string $path, ?string $before, ?string $after, string $site = ''): array => array_values(array_unique(array_map(
        static fn (array $row): string => substr($row['kind'], strlen(AskFirst::PREFIX)),
        AskFirst::of([['path' => $path, 'before' => $before, 'after' => $after]], [], true, static fn (): array => [$site])
    )));
    $tag = '<meta name="robots" content="noindex">';

    $h->run('READERS: a line that is reached no more, or in more cases than before', function (Harness $h) use ($one, $tag): void {
        $print = "<?php\nfunction tag() {\n%s    echo '$tag';\n}\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($print, ''), sprintf($print, "    return;\n")), 'The function leaves first.');
        $h->assertSame([], $one('a.php', sprintf($print, ''), sprintf($print, "    foo(function () { return 1; });\n")), 'Another function leaves, and not this one.');
        $case = "<?php\nswitch (\$page) {\n%s    case 'cart':\n        \$robots = 'noindex';\n        break;\n    case 'a': foo(); break;\n}\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($case, ''), sprintf($case, "    case 'products':\n")), 'One more label on the same line.');
        $h->assertSame(['noindex'], $one('a.php', sprintf($case, ''), sprintf($case, "    case 'products': foo();\n")), 'One that goes on into it.');
        $h->assertSame([], $one('a.php', sprintf($case, ''), sprintf($case, "    case 'products': foo(); break;\n")));
        $some = "<?php\nif (array_filter(\$p, function (\$x) { return \$x === '%s'; })) {\n    echo '$tag';\n}\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($some, 'a'), sprintf($some, 'b')), 'A function in the condition.');
        $try = "<?php\nif (is_page('%s')) {\n    try { render(); return; } catch (E \$e) { }\n}\necho '$tag';\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($try, 'a'), sprintf($try, 'b')), 'One that leaves from a block of its own.');
        $h->assertSame(['noindex'], $one('a.php', sprintf($print, ''), sprintf($print, "    try { return; } finally { }\n")));
        $h->assertSame([], $one('a.php', sprintf($case, ''), sprintf($case, "    case 'products': return 1;\n")), 'Another case leaves, and this one is reached as before.');
        $h->assertSame([], $one('a.php', sprintf($case, ''), sprintf($case, "    case 'products': { foo(); break; }\n")), 'It leaves from a block of its own.');
        $h->assertSame(['noindex'], $one('a.php', sprintf($case, ''), sprintf($case, "    case 'products': try { foo(); break; } catch (E \$e) { }\n")), 'A catch may take it, and then it goes on into the next.');
        $h->assertSame(['noindex'], $one('a.php', sprintf($case, "    case 'products': try { foo(); break; } catch (E \$e) { }\n"), sprintf($case, "    case 'products': try { foo(); } catch (E \$e) { }\n")), 'Without its break it always goes on.');
        $h->assertSame(['noindex'], $one('a.php', sprintf($case, "    case 'products': if (\$x) { break; }\n"), sprintf($case, "    case 'products': if (\$x) { foo(); }\n")));
        $label = "<?php\nswitch (\$page) {\n    case %s:\n        \$a = 1;\n        \$robots = 'noindex';\n        break;\n}\n";

        foreach ([['Page::CART', 'Page::PRODUCTS'], ["'a:b'", "'a:c'"], ["'{a'", "'{b'"], ['"a\\": b"', '"a\\": c"']] as [$from, $to]) {
            $h->assertSame(['noindex'], $one('a.php', sprintf($label, $from), sprintf($label, $to)), $from . ' to ' . $to);
        }

        $loop = "<?php\nforeach (\$all as \$p) {\n    if (\$p === '%s') {\n        try { continue; } finally { }\n    }\n    echo '$tag';\n}\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($loop, 'a'), sprintf($loop, 'b')));
        $within = "<?php\nif (is_page('%s')) {\n    foreach (\$all as \$p) { break; }\n}\necho '$tag';\n";
        $h->assertSame([], $one('a.php', sprintf($within, 'a'), sprintf($within, 'b')), 'It leaves the loop, and what follows is reached as before.');
    });

    $h->run('READERS: what a browser runs or shows is no remark', function (Harness $h) use ($one, $tag): void {
        $h->assertSame(['noindex'], $one('a.html', '<p>A</p>', "<p>A</p><script>// a</script>$tag"));
        $h->assertSame(['noindex'], $one('a.html', '<p>A</p>', "<p>A</p><script>/* a</script>$tag"));
        $h->assertSame(['noindex'], $one('a.html', '<p>A</p>', "<p>A</p><!-->$tag"));
        $h->assertSame(['noindex'], $one('a.html', '<p>A</p>', "<p>A</p>{# $tag #}"), 'Plain markup has no such remark.');
        $h->assertSame(['noindex'], $one('a.php', '<p>A</p>', "<p>A</p>{{-- $tag --}}"));
        $h->assertSame([], $one('a.html.twig', '<p>A</p>', "<p>A</p>{# $tag #}"));
        $h->assertSame([], $one('a.blade.php', '<p>A</p>', "<p>A</p>{{-- $tag --}}"));
        $h->assertSame(['redirect'], $one('a.html', '<p>A</p>', "<p>A</p><script>// <?php header('Location: /x'); ?>\n</script>"));
    });

    $h->run('READERS: every way a host reads its settings', function (Harness $h) use ($one): void {
        $build = "publish = \"%s\"\n";
        $h->assertSame(['redirect'], $one('netlify.toml', sprintf($build, 'a'), "redirects = [{ from = \"/a\", to = \"/b\" }]\n" . sprintf($build, 'a')));
        $list = sprintf($build, '%s') . "redirects = [\n  { from = \"/a\", to = \"%s\" },\n]\n";
        $h->assertSame(['redirect'], $one('netlify.toml', sprintf($list, 'a', '/b'), sprintf($list, 'a', '/c')));
        $h->assertSame([], $one('netlify.toml', sprintf($list, 'a', '/b'), sprintf($list, 'b', '/b')));
        $sub = "[[redirects]]\nfrom = \"/a\"\n%s[[redirects]]\nfrom = \"/b\"\n%s";
        $only = "[redirects.query]\nid = \"1\"\n";
        $h->assertSame(['redirect'], $one('netlify.toml', sprintf($sub, $only, ''), sprintf($sub, '', $only)), 'What limits one redirect limits another.');
        $h->assertSame(['redirect'], $one('netlify.toml', '', "[[\"redirects\"]]\nfrom = \"/a\"\nto = \"/b\"\n"));
        $h->assertSame(['redirect'], $one('netlify.toml', "[site]\na = 1\n", "[site]\na = 1\n[[site.redirects]]\nfrom = \"/a\"\nto = \"/b\"\n"));
        $h->assertSame(['noindex'], $one('_headers', "/a\n  X-Frame-Options: DENY\n", "/a\nX-Robots-Tag: noindex\n  X-Frame-Options: DENY\n"), 'Not set in, and read all the same.');
        $h->assertSame(['noindex'], $one('web.config', '<configuration></configuration>', '<configuration><add name="X&#45;Robots&#45;Tag" value="no&#105;ndex" /></configuration>'));
        $h->assertSame(['canonical'], $one('web.config', '<configuration></configuration>', '<configuration><add name="Link" value="&lt;/a&gt;; rel=&quot;canonical&quot;" /></configuration>'));
        $broken = '<configuration><rewrite></rules><rule><action url="%s" /></rule></rewrite></configuration>';
        $h->assertSame(['redirect'], $one('web.config', sprintf($broken, '/a'), sprintf($broken, '/b')), 'One that does not go together is asked.');
        $h->assertSame(['noindex'], $one('.htaccess', '', "Header set X-Robots-\\\nTag \"noindex\"\n"));
        $h->assertSame(['redirect'], $one('functions.php', "<?php\n", "<?php\n\$rules .= 'RewriteRule ^old$ /new [R=301,L]';\n"), 'Code that writes them.');
        $h->assertSame(['redirect'], $one('apache.conf', "ServerName a\n", "ServerName a\nRedirect 301 /old /new\n"));
        $jekyll = "title: %s\ncollections:\n  posts:\n    permalink: %s\n";
        $h->assertSame(['address'], $one('_config.yml', sprintf($jekyll, 'A', '/blog/:title/'), sprintf($jekyll, 'A', '/news/:title/')));
        $h->assertSame([], $one('_config.yml', sprintf($jekyll, 'A', '/a/'), sprintf($jekyll, 'B', '/a/')));
        $h->assertSame([], $one('config.yml', "api:\n  url: /a\n", "api:\n  url: /b\n"));
        $h->assertSame(['robots', 'training'], $one('robots.txt.liquid', "User-agent: GPTBot\nDisallow: /\n", "User-agent: GPTBot\nAllow: /\n"));
    });

    $h->run('READERS: a fact in a script is one too, and one number does not stand for another', function (Harness $h) use ($one): void {
        $js = "export const d = { '@type': 'Product', %s }\n";

        foreach (['price: 49', 'aggregateRating: { ratingValue: 4.9, reviewCount: 312 }', "telephone: '0113 496 9999'"] as $more) {
            $h->assertSame(['facts'], $one('src/data.tsx', sprintf($js, 'a: 1'), sprintf($js, $more)), $more);
        }

        $h->assertSame(['facts'], $one('A.jsx', '<p>A</p>', '<p itemScope><meta itemProp="price" content="49" /></p>'));
        $h->assertSame(['facts'], $one('a.html', '<p>A</p>', '<p itemscope><meta itemprop="price" content="0"></p>'));
        $data = '<script type="application/ld+json">{"ratingValue":"%s","bestRating":"5"}</script>';
        $h->assertSame(['facts'], $one('a.html', sprintf($data, '4.2'), sprintf($data, '5')), 'The best there is, and not theirs.');

        foreach (
            [['{"ratingValue":5}', 'reviewCount', '5'], ['{"bestRating":5}', 'ratingValue', '5'], ['{"ratingCount":5}', 'ratingValue', '5'], ['From £49', 'priceRange', '£49 - £999'], ['{"priceValidUntil":"2026"}', 'price', '2026'],
            ['<span itemprop="ratingCount">5</span>', 'ratingValue', '5'], ['<span class="reviews-rating">5</span>', 'reviewCount', '5'],
            ['<span class="rating" itemprop="ratingCount">5</span>', 'ratingValue', '5'], ['<span itemprop="ratingCount" class="rating">5</span>', 'ratingValue', '5'], ['<meta itemprop="bestRating" class="rating" content="5">', 'ratingValue', '5'],
            ['<meta class="rating" content="5" itemprop="bestRating">', 'ratingValue', '5'], ['<b itemprop="ratingCount" data-a="' . str_repeat('a ', 400) . '" class="rating">5</b>', 'ratingValue', '5']] as [$text, $key, $value]
        ) {
            $h->assertSame(false, Facts::said($text, $key, $value), $text);
        }

        foreach ([['{"avg_rating":4.9}', 'ratingValue', '4.9'], ['{"review_count":312}', 'reviewCount', '312'], ['From £49 to £999', 'priceRange', '£49 - £999'], ['Nur 1.299,50 €', 'price', '1299.50'], ['Only £1,299.50', 'price', '1.299,50']] as [$text, $key, $value]) {
            $h->assertSame(true, Facts::said($text, $key, $value), $text);
        }

        foreach ([['<div itemprop="offers" class="price">49</div>', 'price', '49'], ['<div class="price" itemprop="offers">49</div>', 'price', '49'], ['<meta itemprop="lowPrice" content="49">', 'lowPrice', '49'], ['<b itemprop="ratingCount" class="rating">5</b><b itemprop="ratingValue" class="big">5</b>', 'ratingValue', '5']] as [$text, $key, $value]) {
            $h->assertSame(true, Facts::said($text, $key, $value), $text);
        }

        $h->assertSame(['facts'], $one('a.php', "<p>A</p>", "<p>A</p><script type=\"application/ld+json\">{\"priceRange\":\"\xA349\"}</script>"), 'In another encoding.');
        $h->assertSame('A B', Words::shown('<p>A</p><script>x</script><style>y</style ><p>B</p>'));
    });

    $h->run('READERS: made to be slow, on one line', function (Harness $h) use ($one): void {
        $files = [
            'a.php' => ['{if ', '<?php case ', '<?php #?>', '<?php //?>', "<?php if (\$a) { return; ", '<!--', '<script>//', 'price', 'ratingValue: 1, ', '<b itemprop="ratingCount" '],
            'a.js' => ['case ', 'case 1:', 'case A::B ', '// ', '/**/', 'price: 1,', 'if (a) '],
        ];
        // The best of three: a machine at other work is not a slow reader.
        $quick = static function (string $what, Closure $work) use ($h): void {
            $best = INF;

            for ($try = 0; $try < 3 && $best > 3; $try++) {
                $from = microtime(true);
                $work();
                $best = min($best, microtime(true) - $from);
            }

            $h->assertTrue($best < 6, $what . ' took ' . round($best, 1) . ' s');
        };

        foreach ($files as $path => $pieces) {
            foreach ($pieces as $piece) {
                $big = str_repeat($piece, intdiv(1_000_000, strlen($piece))) . (str_starts_with($piece, 'case ') ? '1: ' : '');
                $quick($path . ' ' . $piece, static fn () => $one($path, $big . 'canonical = 1', $big . 'canonical = 2; "ratingValue": 4.9 <?', $big));
            }
        }

        foreach (["SetEnvIf Host a A%d\nHeader set X-Robots-Tag noindex env=A%d\n", "<IfModule a%d>\n", "SetEnvIf Host a%d A\nHeader set X-Robots-Tag noindex env=A\n"] as $line) {
            $big = implode('', array_map(static fn (int $i): string => sprintf($line, $i, $i), range(1, 20_000)));
            $quick($line, static fn () => $one('.htaccess', $big, $big . "Redirect /a /b\n"));
        }

        $long = '<IfModule ' . str_repeat('a', 500_000) . ">\n" . str_repeat("Redirect /a /b\n", 20_000);
        $quick('one long section', static fn () => $one('.htaccess', $long, $long . "Redirect /a /c\n"));
    });
};
