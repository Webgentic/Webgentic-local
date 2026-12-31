<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Cms\WordPress;
use Webgentic\Local\Site\Profile;
use Webgentic\Local\Tests\Harness;

/**
 * Tests for the site map handed to the AI with each request.
 */

return static function (Harness $h): void {
    $buildSite = static function (Harness $h): string {
        $site = $h->tempDir('site');
        $theme = $site . '/wp-content/themes/acme';

        $h->writeFile($site . '/wp-config.php', "<?php define('DB_PASSWORD', 'hunter2-secret');");
        $h->writeFile($site . '/.env', 'API_KEY=topsecretvalue');
        $h->writeFile($theme . '/header.php', '<?php // header');
        $h->writeFile($theme . '/footer.php', '<?php // footer');
        $h->writeFile($theme . '/functions.php', '<?php // functions');
        $h->writeFile($theme . '/template-parts/hero.php', '<?php // hero');
        $h->writeFile(
            $theme . '/style.css',
            ":root {\n  --primary: #1a2b3c;\n  --font-body: \"Inter\", sans-serif;\n  --gap: 12px;\n}\n"
            . "body { color: #1A2B3C; background: #fff; font-family: \"Inter\", sans-serif; }\n"
            . ".a { color: #1a2b3c; }\n"
        );
        $h->writeFile($theme . '/theme.json', json_encode([
            'settings' => [
                'color' => ['palette' => [['slug' => 'brand', 'color' => '#ff6600', 'name' => 'Brand']]],
                'typography' => ['fontFamilies' => [['name' => 'Merriweather', 'slug' => 'm', 'fontFamily' => 'serif']]],
            ],
        ], JSON_THROW_ON_ERROR));
        $h->writeFile($theme . '/assets/app.js', 'console.log(1);');
        $h->writeFile($theme . '/node_modules/pkg/index.js', 'x');
        $h->writeFile($theme . '/node_modules/pkg/dep.css', ':root{--leak:#abcdef;}');
        $h->writeFile($theme . '/.env', 'SECRET=1');

        return $site;
    };

    $build = static function (string $site, int $max = 6000, array $inUse = []): array {
        $adapter = new WordPress();

        return Profile::build($adapter, $site, DenyList::forInstall($adapter, $site, []), $max, $inUse);
    };

    $h->run('the map names the theme files with their roles', function (Harness $h) use ($buildSite, $build): void {
        $text = $build($buildSite($h))['text'];

        $h->assertContains('Site map for the AI, built by Webgentic from the files (not the database).', $text);
        $h->assertContains('wp-content/themes/acme/header.php (the header on every page)', $text);
        $h->assertContains('wp-content/themes/acme/footer.php (the footer on every page)', $text);
        $h->assertContains('wp-content/themes/acme/functions.php (theme functions)', $text);
        $h->assertContains('template-parts/hero.php (a reusable part of a page)', $text);
        $h->assertContains('wp-content/themes/acme/assets/app.js', $text);
    });

    $h->run('the map lists colours, fonts and the theme.json palette', function (Harness $h) use ($buildSite, $build): void {
        $text = $build($buildSite($h))['text'];

        $h->assertContains('--primary: #1a2b3c', $text);
        $h->assertContains('--font-body: "Inter", sans-serif', $text);
        $h->assertNotContains('--gap', $text, 'A spacing property is not a colour or a font.');
        $h->assertContains('#1a2b3c (3)', $text, 'Hex colours are lower-cased and counted together.');
        $h->assertContains('"Inter", sans-serif (1)', $text);
        $h->assertContains('Palette: brand #ff6600', $text);
        $h->assertContains('Font families: Merriweather', $text);
        $h->assertContains('wp-content/themes/acme/style.css', $text);
    });

    $h->run('secrets and dependency folders are never mentioned', function (Harness $h) use ($buildSite, $build): void {
        $text = $build($buildSite($h))['text'];

        foreach (['wp-config', '.env', 'hunter2', 'topsecret', 'node_modules', '#abcdef', '--leak'] as $needle) {
            $h->assertNotContains($needle, $text);
        }
    });

    $h->run('a small byte budget cuts at a line and says so', function (Harness $h) use ($buildSite, $build): void {
        $text = $build($buildSite($h), 300)['text'];

        $h->assertTrue(strlen($text) <= 300, 'The text must fit the budget, got ' . strlen($text));
        $h->assertTrue(str_ends_with($text, "\n(cut short)"), 'The marker is its own last line.');
        $h->assertContains('Site map for the AI', $text);
    });

    $h->run('the hash changes when a file changes and not otherwise', function (Harness $h) use ($buildSite, $build): void {
        $site = $buildSite($h);
        $first = $build($site);

        $h->assertSame($first['built_at_hash'], $build($site)['built_at_hash']);
        $h->assertTrue($first['files'] >= 6, 'Files looked at: ' . $first['files']);

        file_put_contents($site . '/wp-content/themes/acme/header.php', '<?php // header, changed and longer');

        $h->assertNotSame($first['built_at_hash'], $build($site)['built_at_hash']);
    });

    $h->run('a plain PHP site is mapped from its root', function (Harness $h): void {
        $site = $h->tempDir('plain');
        $h->writeFile($site . '/index.php', '<?php // home');
        $h->writeFile($site . '/about.phtml', '<p>about</p>');
        $h->writeFile($site . '/css/site.css', "a { color: #123; }\n");
        $h->writeFile($site . '/vendor/lib/x.php', '<?php');
        $h->writeFile($site . '/.env', 'K=v');

        $adapter = new PlainPhp();
        $text = Profile::build($adapter, $site, DenyList::forInstall($adapter, $site, []))['text'];

        $h->assertContains('Templates in . (site root):', $text);
        $h->assertContains('- index.php', $text);
        $h->assertContains('- about.phtml', $text);
        $h->assertContains('css/site.css', $text);
        $h->assertContains('#112233 (1)', $text, 'Three digit hex is expanded to six.');
        $h->assertNotContains('vendor', $text);
        $h->assertNotContains('.env', $text);
    });

    $h->run('the same files give the same text', function (Harness $h) use ($buildSite, $build): void {
        $site = $buildSite($h);

        $h->assertSame($build($site)['text'], $build($site)['text']);
    });

    $h->run('the most recently changed theme comes first', function (Harness $h) use ($build): void {
        $site = $h->tempDir('site');
        $h->writeFile($site . '/wp-config.php', '<?php');
        $h->writeFile($site . '/wp-content/themes/aaa-old/index.php', '<?php');
        $h->writeFile($site . '/wp-content/themes/zzz-new/index.php', '<?php');
        touch($site . '/wp-content/themes/aaa-old/index.php', time() - 86400);
        touch($site . '/wp-content/themes/aaa-old', time() - 86400);

        $text = $build($site)['text'];

        $h->assertTrue(
            strpos($text, 'Templates in wp-content/themes/zzz-new') < strpos($text, 'Templates in wp-content/themes/aaa-old'),
            'The newer theme leads.'
        );
    });

    $h->run('the theme WordPress says the site uses is the one mapped, whichever folder changed last; the others are only named', function (Harness $h) use ($build): void {
        $site = $h->tempDir('site');
        $h->writeFile($site . '/wp-config.php', '<?php');
        // A WordPress update has just touched the bundled theme nobody uses.
        $h->writeFile($site . '/wp-content/themes/bundled/templates/index.html', '<!-- wp:paragraph -->');
        $h->writeFile($site . '/wp-content/themes/bundled/style.css', 'body { color: #123456; }');
        $h->writeFile($site . '/wp-content/themes/quay/templates/index.html', '<!-- wp:paragraph -->');
        $h->writeFile($site . '/wp-content/themes/quay/style.css', 'body { color: #abcdef; }');
        $h->writeFile($site . '/wp-content/themes/quay-child/style.css', 'body { color: #fedcba; }');
        $h->writeFile($site . '/wp-content/themes/quay-child/templates/home.html', '<!-- wp:paragraph -->');
        $h->writeFile($site . '/wp-content/plugins/shop/templates/cart.php', '<?php');

        foreach (['quay', 'quay-child'] as $old) {
            touch($site . '/wp-content/themes/' . $old . '/style.css', time() - 86400);
            touch($site . '/wp-content/themes/' . $old, time() - 86400);
        }

        $guess = $build($site)['text'];
        $h->assertTrue(strpos($guess, 'Templates in wp-content/themes/bundled:') < strpos($guess, 'Templates in wp-content/themes/quay:'), 'With nothing said, the newest folder leads as before.');

        $text = $build($site, 6000, ['wp-content/themes/quay'])['text'];
        $h->assertContains('Templates in wp-content/themes/quay (the theme the site uses):', $text);
        $h->assertTrue(!str_contains($text, 'wp-content/themes/bundled/'), 'No file of a theme that is not in use: ' . $text);
        $h->assertTrue(!str_contains($text, '#123456'), 'Nor its colours.');
        $h->assertContains('#abcdef', $text);
        $h->assertContains('Themes that are installed and not in use: bundled, quay-child.', $text);
        $h->assertContains('wp-content/plugins/shop/templates/cart.php', $text);

        // A child theme and the one it is a child of, in that order.
        $text = $build($site, 6000, ['wp-content/themes/quay-child', 'wp-content/themes/quay'])['text'];
        $h->assertContains('Templates in wp-content/themes/quay-child (the theme the site uses):', $text);
        $h->assertTrue(strpos($text, 'Templates in wp-content/themes/quay-child (') < strpos($text, 'Templates in wp-content/themes/quay ('), 'The child leads: ' . $text);
        $h->assertTrue(str_contains($text, '#fedcba') && str_contains($text, '#abcdef'), 'The colours of both.');
        $h->assertContains('Templates in wp-content/themes/quay (the theme it is a child of):', $text);
        $h->assertContains('not in use: bundled.', $text);

        // A folder that is not there is not believed: nothing is left out on its word. And a theme that is missing does
        // not make the one it is a child of "the theme the site uses".
        $h->assertSame($guess, $build($site, 6000, ['wp-content/themes/gone'])['text']);
        $h->assertSame($guess, $build($site, 6000, ['wp-content/themes/gone', 'wp-content/themes/quay'])['text']);

        // One theme only: the same files, and yet another map once it is known to be the one in use.
        $single = $h->tempDir('site');
        $h->writeFile($single . '/wp-config.php', '<?php');
        $h->writeFile($single . '/wp-content/themes/quay/templates/index.html', '<!-- wp:paragraph -->');
        $h->assertTrue($build($single)['built_at_hash'] !== $build($single, 6000, ['wp-content/themes/quay'])['built_at_hash']);
        $h->assertSame($guess, $build($site, 6000, ['wp-content/plugins/shop', '../x'])['text']);
        $h->assertTrue($build($site)['built_at_hash'] !== $build($site, 6000, ['wp-content/themes/quay'])['built_at_hash']);
    });
};
