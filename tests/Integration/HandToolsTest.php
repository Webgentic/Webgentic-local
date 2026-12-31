<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Changes made by pointing at the page, without the AI: where a link goes, a picture, and a
 * notice on every page. Each is a waiting change; none of them writes to the site.
 */
return static function (Harness $h): void {
    $theme = 'wp-content/themes/demo/';

    $conversation = static fn (array $f, string $who = 'owner'): int =>
        (int) $f['verb']('conversation.create', $f[$who]['auth'] + ['title' => 'work'])['id'];

    $staged = static function (array $f, int $id, string $path): string {
        $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];

        return (string) @file_get_contents($dir . '/' . $path);
    };

    /** A PNG of one colour, $w by $hgt. */
    $png = static function (int $w, int $hgt): string {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $row = "\0" . str_repeat("\x20\x60\xA0", $w);

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $hgt, 8, 2, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat($row, $hgt))) . $chunk('IEND', '');
    };

    $upload = static function (array $f, string $name, string $bytes, string $type = 'image/png', string $who = 'owner'): string {
        $begun = $f['verb']('upload.begin', $f[$who]['auth'] + ['name' => $name, 'size' => strlen($bytes), 'type' => $type]);
        $f['verb']('upload.piece', $f[$who]['auth'] + ['upload_id' => $begun['upload_id'], 'offset' => 0, 'data' => base64_encode($bytes)]);

        return (string) $begun['upload_id'];
    };

    // ---------------------------------------------------------------- a link --

    $h->run('CHANGE A LINK: the link with those words goes to the new address, as a waiting change', function (Harness $h) use ($theme, $conversation, $staged): void {
        $f = F::make($h);
        $page = $theme . 'page.php';
        $live = "<?php \$a = 1; ?>\n<p><a class=\"x\" href=\"/old?a=1&amp;b=2\">Book a <b>room</b></a> or <a href=\"/old?a=1&amp;b=2\">look around</a></p>\n";
        $h->writeFile($f['site'] . '/' . $page, $live);

        $r = $f['verb']('change.link', $f['owner']['auth'] + [
            'conversation_id' => $conversation($f), 'href' => '/old?a=1&b=2', 'words' => 'Book a room', 'to' => '/book?x=1&y=2',
        ]);
        $h->assertSame('made', $r['status']);
        $h->assertSame([$page], $r['places']);
        $h->assertContains('href="/book?x=1&amp;y=2">Book a <b>room</b>', $staged($f, $r['change_id'], $page));
        $h->assertContains('<a href="/old?a=1&amp;b=2">look around', $staged($f, $r['change_id'], $page), 'The other link stays.');
        $h->assertSame($live, (string) file_get_contents($f['site'] . '/' . $page), 'The site is untouched.');

        $row = $f['db']->selectOne('SELECT status, title, plan FROM changes WHERE id = ?', [$r['change_id']]);
        $h->assertSame('proposed', $row['status']);
        $h->assertContains('Book a room', (string) $row['title']);
        $list = array_column($f['verb']('change.list', $f['owner']['auth'])['changes'], null, 'id');
        $h->assertSame('page_edit', $list[$r['change_id']]['by_hand'], 'History says it was made by hand.');

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $r['change_id'], 'files' => []]);
        $h->assertContains('/book?x=1&amp;y=2', (string) file_get_contents($f['site'] . '/' . $page));
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $r['change_id']]);
        $h->assertSame($live, (string) file_get_contents($f['site'] . '/' . $page), 'Undo puts the old link back.');
    });

    $h->run('CHANGE A LINK: in several places it asks which; one, or all, then changes', function (Harness $h) use ($theme, $conversation, $staged): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'a.php', "<a href='/old'>Book</a>\n");
        $h->writeFile($f['site'] . '/' . $theme . 'b.php', "<a href=\"/old\">Book</a>\n<link href=\"/old\">\n<p data-href=\"/old\">/old</p>\n");
        $conv = $conversation($f);
        $ask = $f['owner']['auth'] + ['conversation_id' => $conv, 'href' => '/old', 'words' => 'Book', 'to' => '/new'];

        $r = $f['verb']('change.link', $ask);
        $h->assertSame('many', $r['status']);
        $h->assertSame(2, count($r['places']), 'A <link> and a data-href are not links.');
        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'], 'Nothing is made while it asks.');

        $one = $f['verb']('change.link', $ask + ['place' => ['path' => $r['places'][1]['path'], 'n' => 2]]);
        $h->assertSame([$r['places'][1]['path']], $one['places']);

        $all = $f['verb']('change.link', $ask + ['place' => 'all']);
        $h->assertSame(2, count($all['places']));
        $h->assertContains("href='/new'", $staged($f, $all['change_id'], $theme . 'a.php'));

        $why = F::refusal(fn () => $f['verb']('change.link', $ask + ['place' => ['path' => $theme . 'a.php', 'n' => 9]]));
        $h->assertContains('has changed since', $why);
    });

    $h->run('CHANGE A LINK: addresses that could run or break code are refused; plain ones get what they need', function (Harness $h) use ($theme, $conversation, $staged): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'a.php', "<a href=\"/old\">Book</a>\n");
        $conv = $conversation($f);
        $ask = static fn (string $to): array => $f['owner']['auth'] + ['conversation_id' => $conv, 'href' => '/old', 'words' => 'Book', 'to' => $to];

        foreach (['javascript:alert(1)', 'data:text/html,x', 'vbscript:x', '/a"onclick="x', "/a' b", '/a b', '<script>', '//evil.example/x', '{{ x }}', '${x}', '/x`y', 'JaVaScRiPt:x', '', '/x\\y', 'file:///etc/passwd'] as $bad) {
            $h->assertTrue(F::refusal(fn () => $f['verb']('change.link', $ask($bad))) !== '', 'Refused: ' . $bad);
        }

        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n']);

        $goes = [
            '/book' => '/book', 'book.php' => 'book.php', '#prices' => '#prices', 'https://example.com/a?b=1' => 'https://example.com/a?b=1',
            'example.com/a' => 'https://example.com/a', 'www.example.co.uk' => 'https://www.example.co.uk',
            'hello@example.com' => 'mailto:hello@example.com', '+44 20 7946 0000' => 'tel:+442079460000',
        ];

        foreach ($goes as $typed => $written) {
            $r = $f['verb']('change.link', $ask($typed));
            $h->assertContains('href="' . $written . '"', $staged($f, $r['change_id'], $theme . 'a.php'), $typed);
        }
    });

    $h->run('CHANGE A LINK: not in the files says so; a file outside the allow-list is never offered; another person\'s conversation is refused', function (Harness $h) use ($conversation): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/wp-includes/menu.php', "<a href=\"/core\">Core</a>\n");
        $conv = $conversation($f);
        $ask = ['conversation_id' => $conv, 'href' => '/core', 'words' => 'Core', 'to' => '/new'];
        $r = $f['verb']('change.link', $f['owner']['auth'] + $ask);
        $h->assertSame('not_found', $r['status']);
        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n']);
        $h->assertContains('No such conversation', F::refusal(fn () => $f['verb']('change.link', $f['editor']['auth'] + $ask)));
    });

    // ------------------------------------------------------------- a picture --

    $h->run('REPLACE A PICTURE: the new file goes beside the old one, the tag names it, and Undo puts both back', function (Harness $h) use ($theme, $conversation, $staged, $png, $upload): void {
        $f = F::make($h);
        $page = $theme . 'page.php';
        $live = "<img src=\"<?= \$base ?>/img/hero.png?v=2\" srcset=\"/img/hero-2x.png 2x\" width=\"400\" height=\"300\" alt=\"Old\" class=\"a>b\">\n<img src=\"/img/not-hero.png\" alt=\"\">\n";
        $h->writeFile($f['site'] . '/' . $page, $live);
        $h->writeFile($f['site'] . '/' . $theme . 'img/hero.png', $png(4, 3));

        $r = $f['verb']('change.picture', $f['owner']['auth'] + [
            'conversation_id' => $conversation($f), 'src' => '/' . $theme . 'img/hero.png?v=2',
            'upload_id' => $upload($f, 'Our New House!.png', $png(8, 2)), 'alt' => 'The "house" {{ x }} $y',
        ]);
        $h->assertSame('made', $r['status'], json_encode($r));
        $now = $staged($f, $r['change_id'], $page);
        $h->assertSame(1, preg_match('#<img src="<\?= \$base \?>/img/(our-new-house-[0-9a-f]{8}\.png)" width="400" height="100" alt="([^"]*)" class="a>b">#', $now, $m), $now);
        $h->assertSame('The &quot;house&quot; &#123;&#123; x &#125;&#125; &#36;y', $m[2]);
        $h->assertContains('/img/not-hero.png', $now, 'A name that only ends the same is left alone.');

        // Its description, put right in the review: this picture only, and never as code.
        $ask = $f['owner']['auth'] + ['change_id' => $r['change_id']];
        $shown = $f['verb']('change.show', $ask);
        $h->assertSame([['The "house" {{ x }} $y', $page]], array_map(static fn (array $one): array => [$one['alt'], $one['path']], $shown['pictures']));
        $one = ['path' => $page, 'src' => $shown['pictures'][0]['src']];
        $made = $f['verb']('change.describe', $ask + $one + ['alt' => 'Our house <?php "now" ?>']);
        $h->assertSame('Our house <?php "now" ?>', $made['pictures'][0]['alt']);
        $h->assertSame(str_replace($m[2], 'Our house &lt;?php &quot;now&quot; ?&gt;', $now), $staged($f, $r['change_id'], $page));
        $h->assertSame($shown['change']['items'], $f['verb']('change.show', $ask)['change']['items'], 'what it does still says the same');
        $h->assertContains('not part of this change', F::refusal(fn () => $f['verb']('change.describe', $ask + ['path' => $page, 'src' => '/img/not-hero.png', 'alt' => 'x'])));
        $h->assertContains('not part of this change', F::refusal(fn () => $f['verb']('change.describe', $ask + ['path' => 'wp-config.php', 'src' => $one['src'], 'alt' => 'x'])));
        $h->assertTrue(F::refusal(fn () => $f['verb']('change.describe', $f['editor']['auth'] + ['change_id' => $r['change_id']] + $one + ['alt' => 'x'])) !== '', 'another person\'s change');

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $r['change_id'], 'files' => []]);
        $new = $f['site'] . '/' . $theme . 'img/' . $m[1];
        $h->assertSame($png(8, 2), (string) file_get_contents($new), 'The picture is published as it was sent.');
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $r['change_id']]);
        $h->assertFalse(is_file($new), 'Undo takes the new file away.');
        $h->assertSame($live, (string) file_get_contents($f['site'] . '/' . $page));
    });

    $h->run('REPLACE A PICTURE: its description alone, with no upload', function (Harness $h) use ($theme, $conversation, $staged): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'page.php', "<?php echo \"<img src='/img/a.jpg'>\"; ?>\n<img src=\"/img/b.jpg\" alt=\"\">\n");
        $conv = $conversation($f);
        $r = $f['verb']('change.picture', $f['owner']['auth'] + ['conversation_id' => $conv, 'src' => '/img/a.jpg', 'alt' => 'It\'s "nice" $x']);
        $h->assertSame('not_found', $r['status'], 'Inside a PHP string the words could end it and run as code: left to the AI.');
        $r = $f['verb']('change.picture', $f['owner']['auth'] + ['conversation_id' => $conv, 'src' => '/img/b.jpg', 'alt' => 'A room']);
        $h->assertContains('<img src="/img/b.jpg" alt="A room">', $staged($f, $r['change_id'], $theme . 'page.php'));
    });

    $h->run('REPLACE A PICTURE: what is not a picture, not the person\'s upload, or not in the allow-list is refused', function (Harness $h) use ($theme, $conversation, $png, $upload): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'page.php', "<img src=\"/wp-content/uploads/a.png\" alt=\"\">\n<picture><source srcset=\"/img/b.webp\"><img src=\"/wp-content/themes/demo/b.png\"></picture>\n");
        $h->writeFile($f['site'] . '/wp-content/uploads/a.png', $png(2, 2));
        $h->writeFile($f['site'] . '/' . $theme . 'b.png', $png(2, 2));
        $conv = $conversation($f);
        $ask = $f['owner']['auth'] + ['conversation_id' => $conv];

        $r = $f['verb']('change.picture', $ask + ['src' => '/wp-content/uploads/a.png', 'upload_id' => $upload($f, 'n.png', $png(2, 2))]);
        $h->assertSame('not_found', $r['status'], 'The uploads folder is not one Webgentic may write to.');
        $r = $f['verb']('change.picture', $ask + ['src' => '/' . $theme . 'b.png', 'upload_id' => $upload($f, 'n.png', $png(2, 2))]);
        $h->assertSame('not_found', $r['status'], 'A <picture> is left to the AI.');
        $r = $f['verb']('change.picture', $ask + ['src' => 'https://elsewhere.example/a.png', 'upload_id' => $upload($f, 'n.png', $png(2, 2))]);
        $h->assertSame('not_found', $r['status'], 'A picture on another site has no folder here.');

        $h->assertContains('picture', F::refusal(fn () => $f['verb']('change.picture', $ask + ['src' => '/wp-content/uploads/a.png', 'upload_id' => $upload($f, 'x.txt', "hello\n", 'text/plain')])));
        $theirs = $upload($f, 'n.png', $png(2, 2), 'image/png', 'editor');
        $h->assertContains('no longer on the server', F::refusal(fn () => $f['verb']('change.picture', $ask + ['src' => '/wp-content/uploads/a.png', 'upload_id' => $theirs])));
        $h->assertTrue(F::refusal(fn () => $f['verb']('change.picture', $ask + ['src' => '/wp-content/uploads/../../../secret.txt', 'alt' => 'x'])) !== '');
        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n']);
    });

    $h->run('BY HAND NEVER INSIDE CODE: a tag in a PHP or Twig string, a script or a comment is left to the AI', function (Harness $h) use ($theme, $conversation): void {
        $f = F::make($h);
        $held = [
            'a.php' => "<?php echo '<a href=\"/old\">Book</a><img src=\"/img/a.jpg\" alt=\"x\">'; ?>\n",
            'b.php' => "<script>\nvar x = '<a href=\"/old\">Book</a><img src=\"/img/a.jpg\" alt=\"x\">';\n</script>\n",
            'c.php' => "<!-- <a href=\"/old\">Book</a><img src=\"/img/a.jpg\" alt=\"x\"> -->\n",
            'e.php' => "<a <?php echo 'href=\"/old\"'; ?>>Book</a>\n<img <?php echo 'src=\"/img/a.jpg\"'; ?>>\n",
            'd.twig' => "{# <a href=\"/old\">Book</a> #}\n{{ '<a href=\"/old\">Book</a><img src=\"/img/a.jpg\" alt=\"x\">'|raw }}\n",
            'f.php' => "<?php echo \"<?xml version='1.0'?>\"; echo \"<img src='/img/a.jpg'>\"; echo '<a href=\"/old\">Book</a>'; ?>\n",
            'g.php' => "<img src=\"/img/a.jpg\"<?php if (\$t) echo \" alt='\$t'\"; ?>>\n",
            'h.php' => "<div data-html=\"<img src='/img/a.jpg'><a href='/old'>Book</a>\">x</div>\n",
            'i.blade.php' => "@php echo \"<img src='/img/a.jpg'><a href='/old'>Book</a>\"; @endphp\n",
            'j.js.liquid' => "var x = \"<img src='/img/a.jpg'><a href='/old'>Book</a>\";\n",
            'k.php' => "<? echo \"<img src='/img/a.jpg'><a href='/old'>Book</a>\"; ?>\n",
            'l.htm' => "title = \"x\"\n==\nfunction onStart() { echo \"<img src='/img/a.jpg'><a href='/old'>Book</a>\"; }\n==\n<p>Hi</p>\n",
            'm.php' => "<textarea><img src=\"/img/a.jpg\"><a href=\"/old\">Book</a></textarea>\n<p <i><img src=\"/img/a.jpg\"><a href=\"/old\">Book</a>\n",
        ];

        foreach ($held as $name => $bytes) {
            $h->writeFile($f['site'] . '/' . $theme . $name, $bytes);
        }

        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f)];
        $h->assertTrue(F::refusal(fn () => $f['verb']('change.link', $ask + ['href' => '/old', 'words' => 'Book', 'to' => "/x');system(1);("])) !== '');
        $h->assertSame('not_found', $f['verb']('change.link', $ask + ['href' => '/old', 'words' => 'Book', 'to' => '/new'])['status']);
        $h->assertSame('not_found', $f['verb']('change.picture', $ask + ['src' => '/img/a.jpg', 'alt' => ".print(md5(1))."])['status']);
        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n']);
    });

    $h->run('CHANGE A LINK: other words on the same address are a question, not a guess', function (Harness $h) use ($theme, $conversation, $staged): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'a.php', "<a href=\"/old\">Look around</a>\n");
        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f), 'href' => '/old', 'words' => 'Book', 'to' => '/new'];
        $r = $f['verb']('change.link', $ask);
        $h->assertSame(['many', 1], [$r['status'], $r['count']]);
        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n']);
        $r = $f['verb']('change.link', $ask + ['place' => ['path' => $r['places'][0]['path'], 'n' => $r['places'][0]['n']]]);
        $h->assertSame('made', $r['status'], 'The person says it is the one.');
        $h->assertContains('href="/new">Look around', $staged($f, $r['change_id'], $theme . 'a.php'));

        // Words the template prints: the link may be it, and it is the only one.
        $h->writeFile($f['site'] . '/' . $theme . 'a.php', "<a href=\"/old\"><?= \$label ?></a>\n<a href=\"/old\">Look around</a>\n");
        $r = $f['verb']('change.link', $ask);
        $h->assertSame('made', $r['status']);
        $h->assertContains('href="/new"><?=', $staged($f, $r['change_id'], $theme . 'a.php'));
    });

    $h->run('CHANGE A LINK: an address that reads as a shortcode or a Blade directive is written as plain characters', function (Harness $h) use ($theme, $conversation, $staged): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'a.php', "<a href=\"/old\">Book</a>\n");
        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f), 'href' => '/old', 'words' => 'Book'];
        $made = $f['verb']('change.link', $ask + ['to' => '/@php/a?x[]=1']);
        $h->assertContains('href="/&#64;php/a?x&#91;&#93;=1"', $staged($f, $made['change_id'], $theme . 'a.php'));
        $made = $f['verb']('change.link', $ask + ['to' => 'hello@example.com']);
        $h->assertContains('href="mailto:hello@example.com"', $staged($f, $made['change_id'], $theme . 'a.php'));
    });

    $h->run('REPLACE A PICTURE: two pictures with one name are told apart by folder, and code in an attribute is stepped over', function (Harness $h) use ($theme, $conversation, $staged): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'page.php', "<img src=\"/img/team/anna.jpg\" alt=\"\">\n<img src=\"<?= \$base ?>/img/home/anna.jpg\" alt=\"<?php bloginfo(\"name\"); ?>\">\n");
        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f)];
        $r = $f['verb']('change.picture', $ask + ['src' => '/img/team/anna.jpg', 'alt' => 'Anna']);
        $now = $staged($f, $r['change_id'], $theme . 'page.php');
        $h->assertContains('<img src="/img/team/anna.jpg" alt="Anna">', $now);
        $h->assertContains('alt="<?php bloginfo("name"); ?>"', $now, 'The other one stays.');
        $r = $f['verb']('change.picture', $ask + ['src' => '/shop/img/home/anna.jpg', 'alt' => 'At home']);
        $h->assertContains('<img src="<?= $base ?>/img/home/anna.jpg" alt="At home">' . "\n", $staged($f, $r['change_id'], $theme . 'page.php'));
        $h->assertSame('not_found', $f['verb']('change.picture', $ask + ['src' => '/img/shop/anna.jpg', 'alt' => 'x'])['status']);

        // Not another site's picture, nor the theme's when it is a plugin's, nor a name with code after it.
        $h->writeFile($f['site'] . '/' . $theme . 'page.php', "<img src=\"https://cdn.example/img/a.png\">\n<img src=\"<?= \$u ?>/img/b.png\">\n<img src=\"/img/c.png?v=<?= \$v ?>\" srcset=\"/img/c2.png 2x\">\n");

        foreach (['/img/a.png', '/wp-content/plugins/p/img/b.png', '/img/c.png'] as $src) {
            $h->assertSame('not_found', $f['verb']('change.picture', $ask + ['src' => $src, 'alt' => 'x'])['status'], $src);
        }

        // What real templates look like is still found.
        $h->writeFile($f['site'] . '/' . $theme . 'page.php', "<?php if (\$a): ?>\n<html <?php language_attributes(); ?>>\n<body <?php body_class(); ?>>\n<style>.x{#y}</style><script>if (a < b) { x = '<b'; }</script>\n<!-- <img> -->\n<p>1 < 2 & it's</p>\n<a href=\"<?php echo esc_url(\"/x\"); ?>\" class='a>b'><img\n  class=\"c <?= \$x ? 'y' : \"z\" ?>\" loading=lazy\n  src=\"<?php echo get_template_directory_uri(); ?>/img/b.png\" alt='' /></a>\n<?php endif; ?>\n");
        $r = $f['verb']('change.picture', $ask + ['src' => '/wp-content/themes/demo/img/b.png', 'alt' => 'A "b"']);
        $h->assertSame('made', $r['status']);
        $h->assertContains('/img/b.png" alt="A &quot;b&quot;" /></a>', $staged($f, $r['change_id'], $theme . 'page.php'));
    });

    $h->run('CSRF: a link and a picture refuse without the token; nobody signed out may ask', function (Harness $h): void {
        $f = F::make($h);

        foreach (['change.link', 'change.picture'] as $verb) {
            foreach ([[], ['csrf' => 'nope']] as $csrf) {
                $h->assertContains('refused', F::refusal(fn () => $f['verb']($verb, ['token' => $f['owner']['auth']['token']] + $csrf)), $verb);
            }
        }

        foreach (['change.link', 'change.picture'] as $verb) {
            $h->assertTrue(F::refusal(fn () => $f['verb']($verb, [])) !== '', $verb);
        }
    });
};
