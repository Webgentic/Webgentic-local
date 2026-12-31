<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Cms\Drupal;
use Webgentic\Local\Cms\Magento2;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Cms\Registry;
use Webgentic\Local\Cms\WordPress;
use Webgentic\Local\Tests\Harness;

/**
 * The Drupal adapter, against fixture trees built in a temporary directory.
 *
 * Nothing here needs Drupal, composer or a network: the adapter recognises a site by the files
 * it can see, so a fixture is a handful of empty files in the right places.
 */

return static function (Harness $h): void {
    /**
     * A composer-layout Drupal site.
     *
     * @param array{web?: string, declared?: string|null, drush?: bool} $options
     *        web:      the folder holding core/, on disk.
     *        declared: what composer.json says the web root is; null leaves the setting out.
     *        drush:    whether vendor/bin/drush exists.
     */
    $site = static function (Harness $h, array $options = []): string {
        $web = $options['web'] ?? 'web';
        $declared = array_key_exists('declared', $options) ? $options['declared'] : $web . '/';
        $root = $h->tempDir('wgl-drupal');

        $composer = [
            'name' => 'example/site',
            'type' => 'project',
            'require' => ['drupal/core-recommended' => '^10'],
        ];

        if ($declared !== null) {
            $composer['extra'] = ['drupal-scaffold' => ['locations' => ['web-root' => $declared]]];
        }

        $json = json_encode($composer, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $h->writeFile($root . '/composer.json', $json);
        $h->writeFile($root . '/' . $web . '/core/lib/Drupal.php', "<?php\n");
        $h->writeFile($root . '/' . $web . '/sites/default/settings.php', "<?php\n");
        $h->writeFile($root . '/vendor/autoload.php', "<?php\n");

        if (($options['drush'] ?? false) === true) {
            $h->writeFile($root . '/vendor/bin/drush', "#!/usr/bin/env php\n");
        }

        return $root;
    };

    /**
     * Index of the first adapter of a given class in the registry, or -1.
     *
     * @param list<AdapterInterface> $adapters
     */
    $indexOf = static function (array $adapters, string $class): int {
        foreach ($adapters as $index => $adapter) {
            if ($adapter instanceof $class) {
                return $index;
            }
        }

        return -1;
    };

    // ------------------------------------------------------------------ detection --

    $h->run(
        'a Drupal site is detected from the composer root',
        function (Harness $h) use ($site): void {
            $root = $site($h);

            $h->assertTrue((new Drupal())->detect($root));
        }
    );

    $h->run(
        'a Drupal site is detected from its web folder',
        function (Harness $h) use ($site): void {
            $root = $site($h);

            $h->assertTrue((new Drupal())->detect($root . '/web'));
            $h->assertTrue((new Drupal())->detect($root . '/web/'), 'Trailing slash.');
        }
    );

    $h->run('a tree with no Drupal in it is not detected', function (Harness $h): void {
        $plain = $h->tempDir('wgl-plain');
        $h->writeFile($plain . '/index.php', "<?php\n");

        $h->assertFalse((new Drupal())->detect($plain));
        $h->assertFalse((new Drupal())->detect($plain . '/missing'), 'A missing folder.');
        $h->assertFalse((new Drupal())->detect(''), 'An empty root probes nothing.');
    });

    $h->run(
        'composer.json alone is not Drupal, and neither is core without composer.json',
        function (Harness $h): void {
            // Many PHP projects have a composer.json, so it is not evidence of Drupal by itself.
            $onlyComposer = $h->tempDir('wgl-composer');
            $h->writeFile($onlyComposer . '/composer.json', '{}');
            $h->writeFile($onlyComposer . '/web/index.php', "<?php\n");

            // Drupal core with no composer.json above it is not a layout this adapter handles,
            // because there is no Composer root to act as the application root.
            $onlyCore = $h->tempDir('wgl-core');
            $h->writeFile($onlyCore . '/web/core/lib/Drupal.php', "<?php\n");

            $drupal = new Drupal();

            $h->assertFalse($drupal->detect($onlyComposer));
            $h->assertFalse($drupal->detect($onlyComposer . '/web'));
            $h->assertFalse($drupal->detect($onlyCore));
            $h->assertFalse($drupal->detect($onlyCore . '/web'));
        }
    );

    $h->run('a WordPress site is not detected as Drupal', function (Harness $h): void {
        // A classic install.
        $classic = $h->tempDir('wgl-wp');
        $h->writeFile($classic . '/wp-config.php', "<?php\n");
        $h->writeFile($classic . '/wp-includes/version.php', "<?php\n");
        $h->writeFile($classic . '/wp-content/themes/theme/style.css', '');

        // A composer-managed WordPress, which has a composer.json and a web/ folder just as
        // a Drupal project does.
        $composerWp = $h->tempDir('wgl-wp-composer');
        $h->writeFile($composerWp . '/composer.json', '{"name":"example/site"}');
        $h->writeFile($composerWp . '/web/wp/wp-includes/version.php', "<?php\n");
        $h->writeFile($composerWp . '/web/wp-config.php', "<?php\n");
        $h->writeFile($composerWp . '/web/app/themes/theme/style.css', '');

        $drupal = new Drupal();

        $h->assertFalse($drupal->detect($classic));
        $h->assertFalse($drupal->detect($composerWp));
        $h->assertFalse($drupal->detect($composerWp . '/web'));

        $h->assertTrue((new WordPress())->detect($classic), 'The fixture really is WordPress.');
        $h->assertSame('wordpress', (new Registry())->detect($classic)->id());
    });

    // -------------------------------------------------------------------- appRoot --

    $h->run(
        'appRoot is the composer root from either entry point',
        function (Harness $h) use ($site): void {
            $root = $site($h);
            $drupal = new Drupal();

            $h->assertSame($root, $drupal->appRoot($root), 'Entered at the composer root.');
            $h->assertSame($root, $drupal->appRoot($root . '/web'), 'Entered at web/.');
            $h->assertSame($root, $drupal->appRoot($root . '/web/'), 'From web/, trailing slash.');
            $h->assertSame($root, $drupal->appRoot($root . '/'), 'From the root, trailing slash.');
        }
    );

    $h->run(
        'appRoot of a tree that is not Drupal is the folder it was given',
        function (Harness $h): void {
            $plain = $h->tempDir('wgl-plain');

            $h->assertSame($plain, (new Drupal())->appRoot($plain . '/'));
        }
    );

    $h->run(
        'appRoot holds vendor and composer.json, which web/ does not',
        function (Harness $h) use ($site): void {
            $root = $site($h);
            $appRoot = (new Drupal())->appRoot($root . '/web');

            // The application root is the Composer root, not the web root. A repository made
            // at the web root would not contain composer.json or vendor/.
            $h->assertTrue(is_file($appRoot . '/composer.json'));
            $h->assertTrue(is_dir($appRoot . '/vendor'));
            $h->assertFalse(is_file($root . '/web/composer.json'));
        }
    );

    // ------------------------------------------------------------ the web root name --

    $h->run(
        'a web root named in composer.json is detected and used',
        function (Harness $h) use ($site): void {
            foreach (['docroot', 'public'] as $name) {
                $root = $site($h, ['web' => $name]);

                foreach ([$root, $root . '/' . $name] as $entry) {
                    $drupal = new Drupal();

                    $h->assertTrue($drupal->detect($entry), $name . ' from ' . basename($entry));
                    $h->assertSame($root, $drupal->appRoot($entry));
                    $h->assertSame(
                        [$name . '/themes/custom', $name . '/modules/custom'],
                        $drupal->contentPaths()
                    );
                    $h->assertTrue(in_array($name . '/core', $drupal->ignorePaths(), true));
                    $ignored = $drupal->ignorePaths();

                    $h->assertTrue(in_array($name . '/sites/*/files', $ignored, true));
                    $h->assertFalse(in_array('web/core', $ignored, true), 'No leftover web/.');
                }
            }
        }
    );

    $h->run(
        'what composer.json declares wins over a folder that happens to be called web',
        function (Harness $h) use ($site): void {
            // Declared docroot/, but core only exists under web/. Guessing would hide a broken
            // install, so this is not detected from the composer root.
            $root = $site($h, ['web' => 'web', 'declared' => 'docroot/']);

            $h->assertFalse((new Drupal())->detect($root));
        }
    );

    $h->run(
        'with no setting in composer.json the folder is web',
        function (Harness $h) use ($site): void {
            $root = $site($h, ['declared' => null]);
            $drupal = new Drupal();

            $h->assertTrue($drupal->detect($root));
            $h->assertSame(['web/themes/custom', 'web/modules/custom'], $drupal->contentPaths());
        }
    );

    $h->run(
        'a web root of ./ means the composer root is the web root',
        function (Harness $h): void {
            // The legacy single-folder layout: core/ sits beside composer.json and vendor/.
            $root = $h->tempDir('wgl-drupal-legacy');
            $h->writeFile(
                $root . '/composer.json',
                '{"extra":{"drupal-scaffold":{"locations":{"web-root":"./"}}}}'
            );
            $h->writeFile($root . '/core/lib/Drupal.php', "<?php\n");

            $drupal = new Drupal();

            $h->assertTrue($drupal->detect($root));
            $h->assertSame($root, $drupal->appRoot($root));
            $h->assertSame(['themes/custom', 'modules/custom'], $drupal->contentPaths());
            $h->assertTrue(in_array('core', $drupal->ignorePaths(), true));
            $h->assertTrue(in_array('sites/*/settings*.php', $drupal->ignorePaths(), true));
        }
    );

    $h->run(
        'a web root that would climb out of the application is never used',
        function (Harness $h) use ($site): void {
            // composer.json belongs to the site owner, but the value ends up in the write
            // allow-list. Whatever it says, the allow-list stays inside the application root.
            $hostileValues = [
                '../../outside/', '/var/www/html', 'a/../../b', 'web/..', 'we*b', '..',
            ];

            foreach ($hostileValues as $hostile) {
                $root = $site($h, ['declared' => $hostile]);
                $drupal = new Drupal();

                $h->assertTrue($drupal->detect($root), 'Falls back to web/: ' . $hostile);

                foreach (array_merge($drupal->contentPaths(), $drupal->ignorePaths()) as $path) {
                    $h->assertFalse(str_contains($path, '..'), 'No parent reference in ' . $path);
                    $h->assertFalse(str_starts_with($path, '/'), 'No absolute path in ' . $path);
                }

                $h->assertSame(
                    ['web/themes/custom', 'web/modules/custom'],
                    $drupal->contentPaths()
                );
            }
        }
    );

    $h->run(
        'a broken composer.json does not break detection or throw',
        function (Harness $h) use ($site): void {
            $root = $site($h);
            $h->writeFile($root . '/composer.json', '{ this is not json');

            $drupal = new Drupal();

            // Unreadable settings fall back to the standard web/ folder, which is where core is.
            $h->assertTrue($drupal->detect($root));
            $h->assertSame(['web/themes/custom', 'web/modules/custom'], $drupal->contentPaths());
        }
    );

    // ----------------------------------------------------------------- allow-list --

    $h->run(
        'the write allow-list is custom themes and custom modules, and nothing else',
        function (Harness $h) use ($site): void {
            $root = $site($h);
            $drupal = new Drupal();
            $drupal->detect($root);

            $h->assertSame(['web/themes/custom', 'web/modules/custom'], $drupal->contentPaths());
        }
    );

    $h->run('no content path can reach a settings file', function (Harness $h) use ($site): void {
        // sites/default/settings.php holds the database password. Check every layout, because
        // the web root name is the one part of the path that varies.
        foreach (['web', 'docroot', 'public'] as $name) {
            $root = $site($h, ['web' => $name]);
            $drupal = new Drupal();
            $drupal->detect($root);

            foreach ($drupal->contentPaths() as $path) {
                $h->assertFalse(str_contains(strtolower($path), 'settings'), $path);
                $h->assertFalse(str_contains($path, 'sites'), $path);
                $custom = str_ends_with($path, '/themes/custom')
                    || str_ends_with($path, '/modules/custom');

                $h->assertTrue($custom, 'Only the two custom folders: ' . $path);
            }
        }

        // And an instance that has never been asked still answers with the safe default.
        foreach ((new Drupal())->contentPaths() as $path) {
            $h->assertFalse(str_contains(strtolower($path), 'settings'));
        }
    });

    $h->run(
        'the real deny-list allows custom code and refuses settings, core, contrib and vendor',
        function (Harness $h) use ($site): void {
            $root = $site($h);
            @mkdir($root . '/web/themes/custom/brand/templates', 0700, true);
            @mkdir($root . '/web/modules/custom/shop', 0700, true);
            @mkdir($root . '/web/modules/contrib/views', 0700, true);

            $drupal = new Drupal();
            $drupal->detect($root);
            $deny = DenyList::forInstall($drupal, $root, []);

            $template = $root . '/web/themes/custom/brand/templates/page.html.twig';
            $module = $root . '/web/modules/custom/shop/shop.module';

            $h->assertTrue($deny->mayWrite($template)->allowed);
            $h->assertTrue($deny->mayWrite($module)->allowed);

            foreach (
                [
                    '/web/sites/default/settings.php',
                    '/web/sites/default/settings.local.php',
                    '/web/sites/default/services.yml',
                    '/web/sites/default/files/photo.jpg',
                    '/web/core/lib/Drupal.php',
                    '/web/modules/contrib/views/views.module',
                    '/vendor/autoload.php',
                    '/composer.json',
                    '/web/themes/custom/../../sites/default/settings.php',
                ] as $relative
            ) {
                $verdict = $deny->mayWrite($root . $relative);

                $h->assertFalse($verdict->allowed, $relative . ' must be refused.');
            }
        }
    );

    $h->run(
        'generated and secret locations are ignored by git',
        function (Harness $h) use ($site): void {
            $root = $site($h);
            $drupal = new Drupal();
            $drupal->detect($root);
            $ignored = $drupal->ignorePaths();

            foreach (
                [
                    'vendor',
                    'web/core',
                    'web/modules/contrib',
                    'web/themes/contrib',
                    'web/profiles/contrib',
                    'web/libraries',
                    'web/sites/*/files',
                    'web/sites/*/settings*.php',
                    'web/sites/*/services*.yml',
                    'private',
                    'node_modules',
                    'web/themes/custom/*/node_modules',
                ] as $expected
            ) {
                $h->assertTrue(in_array($expected, $ignored, true), 'Not ignored: ' . $expected);
            }

            foreach ($ignored as $path) {
                $h->assertFalse(str_starts_with($path, '/'), 'Not relative: ' . $path);
                $h->assertFalse(str_contains($path, '..'), $path);
            }

            // The ignore list and the allow-list must not overlap: nothing the agent may
            // write is ignored by git.
            foreach ($drupal->contentPaths() as $content) {
                $h->assertFalse(in_array($content, $ignored, true), $content . ' is also ignored.');
            }
        }
    );

    // ------------------------------------------------------------------ afterApply --

    $h->run(
        'afterApply rebuilds the cache with the site\'s own drush',
        function (Harness $h) use ($site): void {
            $root = $site($h, ['drush' => true]);
            $drupal = new Drupal();
            $drupal->detect($root);

            $commands = $drupal->afterApply(['web/themes/custom/brand/templates/page.html.twig']);

            $h->assertSame([['vendor/bin/drush', 'cr']], $commands);

            // An argv list, never a shell string: the runner passes it to proc_open as it is.
            foreach ($commands as $argv) {
                $h->assertTrue(array_is_list($argv));

                foreach ($argv as $argument) {
                    $h->assertTrue(is_string($argument));
                }
            }
        }
    );

    $h->run(
        'afterApply runs nothing when the site has no drush',
        function (Harness $h) use ($site): void {
            $root = $site($h, ['drush' => false]);
            $drupal = new Drupal();
            $drupal->detect($root);

            $h->assertSame([], $drupal->afterApply(['web/themes/custom/brand/brand.theme']));
        }
    );

    $h->run(
        'afterApply looks for drush when it is asked, not once at detection',
        function (Harness $h) use ($site): void {
            $root = $site($h, ['drush' => true]);
            $drupal = new Drupal();
            $drupal->detect($root);

            $h->assertCount(1, $drupal->afterApply(['web/modules/custom/shop/shop.module']));

            unlink($root . '/vendor/bin/drush');

            $h->assertSame([], $drupal->afterApply(['web/modules/custom/shop/shop.module']));
        }
    );

    $h->run(
        'afterApply works when the site was found from web/ as well',
        function (Harness $h) use ($site): void {
            $root = $site($h, ['drush' => true]);
            $drupal = new Drupal();
            $drupal->detect($root . '/web');

            $h->assertSame(
                [['vendor/bin/drush', 'cr']],
                $drupal->afterApply(['web/themes/custom/a.twig'])
            );
        }
    );

    $h->run(
        'afterApply runs nothing for an adapter that has not located a site',
        function (Harness $h): void {
            // No root means no vendor/bin to look in. A command that cannot be checked is not
            // offered.
            $h->assertSame([], (new Drupal())->afterApply(['web/themes/custom/a.twig']));
        }
    );

    // -------------------------------------------------------------------- sign-in --

    $h->run(
        'there is no Drupal sign-in route yet, so local accounts are the only way in',
        function (Harness $h): void {
            $drupal = new Drupal();

            $h->assertNull($drupal->identityUrl('state-value', 'https://example.test'));
            $query = ['ticket' => 'a.b', 'state' => 'x'];

            $h->assertNull($drupal->verifyTicket($query, str_repeat('s', 64), 1000, 120));
            $h->assertNull($drupal->verifyTicket([], '', 0, 0));
        }
    );

    $h->run('the adapter identifies itself', function (Harness $h): void {
        $drupal = new Drupal();

        $h->assertSame('drupal', $drupal->id());
        $h->assertSame('Drupal', $drupal->label());
    });

    // -------------------------------------------------------------------- registry --

    $h->run(
        'the registry tries Drupal after Magento and before PlainPhp, and PlainPhp stays last',
        function (Harness $h) use ($indexOf): void {
            $adapters = (new Registry())->all();

            $drupal = $indexOf($adapters, Drupal::class);
            $magento = $indexOf($adapters, Magento2::class);
            $plain = $indexOf($adapters, PlainPhp::class);

            $h->assertTrue($drupal >= 0, 'Drupal is registered.');
            $h->assertTrue($drupal > $magento, 'Drupal comes after Magento 2.');
            $h->assertTrue($drupal < $plain, 'Drupal comes before PlainPhp.');
            $h->assertSame(count($adapters) - 1, $plain, 'PlainPhp must be last.');
        }
    );

    $h->run(
        'the registry picks Drupal for a Drupal site and PlainPhp for anything else',
        function (Harness $h) use ($site): void {
            $root = $site($h);
            $registry = new Registry();

            $h->assertSame('drupal', $registry->detect($root)->id());
            $h->assertSame('drupal', $registry->detect($root . '/web')->id());
            $h->assertSame('drupal', $registry->byId('drupal')->id());

            $plain = $h->tempDir('wgl-plain');
            $h->writeFile($plain . '/index.php', "<?php\n");

            $h->assertSame('plainphp', $registry->detect($plain)->id());
        }
    );

    $h->run(
        'Drupal wins over PlainPhp and takes the narrow allow-list',
        function (Harness $h) use ($site): void {
            $root = $site($h);
            $adapter = (new Registry())->detect($root . '/web');

            // PlainPhp would have answered with the whole application root, core and contrib
            // included. The point of this adapter is that it does not.
            $h->assertNotSame(['.'], $adapter->contentPaths());
            $h->assertSame($root, $adapter->appRoot($root . '/web'));
        }
    );
};
