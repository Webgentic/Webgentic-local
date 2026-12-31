<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * Tests that the shipped web-server configs refuse the paths they say they refuse.
 *
 * The test extracts the real patterns from server/apache.conf and server/nginx.conf and
 * matches them against a list of paths, so a typo in a pattern or a deleted rule fails the
 * suite.
 *
 * It tests the patterns only, not the server's own rule precedence or module support.
 * `bin/wgl doctor` requests those paths from a running install, and INSTALL.md says to run it
 * last. This test can run offline, before anything is deployed.
 */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);

    // Every path that must be refused, with the reason.
    $mustDeny = [
        '.git/config' => 'remotes and sometimes credentials',
        '.git/HEAD' => 'the repository itself',
        'wp-content/themes/active/.git/config' => 'a nested repository inside a theme',
        'README.md' => 'describes the layout of the box',
        'INSTALL.md' => 'describes the layout of the box',
        'SECURITY.md' => 'internal documentation',
        'composer.json' => 'every dependency and its version: a CVE shopping list',
        'composer.lock' => 'exact dependency versions',
        'package-lock.json' => 'exact dependency versions',
        '.env' => 'credentials',
        '.gitignore' => 'reveals what exists',
        'webgentic-local-data/webgentic.sqlite' => 'accounts, sessions and the audit log',
        'webgentic-local-data/streams/1.jsonl' => 'the full text of every turn',
        'webgentic-local/src/App.php' => 'application source',
        'webgentic-local/bin/wgl-guard' => 'the sandbox hook itself',
        'webgentic-local/tests/run.php' => 'not a web surface',
        'dump.sql' => 'a database dump somebody left behind',
        'backup.sqlite' => 'a database somebody left behind',
        'config.php.bak' => 'an editor backup of a config file',
        'error_log' => 'paths and sometimes query text',
    ];

    // Paths that must keep working. A rule that breaks the site it protects gets removed.
    $mustAllow = [
        'index.php',
        'wp-content/themes/active/style.css',
        'wp-content/themes/active/header.php',
        'wp-content/uploads/2026/11/photo.jpg',
        'assets/app.js',
        'robots.txt',
        'favicon.ico',
        '.well-known/acme-challenge/token-abc123',
    ];

    /**
     * Translate the Apache FilesMatch / DirectoryMatch patterns into something testable.
     *
     * @return list<array{kind: string, pattern: string}>
     */
    $apachePatterns = static function (string $conf): array {
        $patterns = [];

        // Only blocks whose body really denies. A rule flipped to "Require all granted" must
        // make the deny tests fail, not pass.
        if (preg_match_all('/<(FilesMatch|DirectoryMatch|LocationMatch)\s+"([^"]+)"\s*>(.*?)<\/\1>/s', $conf, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                if (preg_match('/^\s*Require\s+all\s+denied\s*$/m', $match[3]) === 1) {
                    $patterns[] = ['kind' => $match[1], 'pattern' => $match[2]];
                }
            }
        }

        return $patterns;
    };

    /** @return list<string> */
    $nginxPatterns = static function (string $conf): array {
        $patterns = [];

        // Only the deny blocks. The `location ^~ /webgentic-local` block is a handler, not a
        // denial, and including it would make every path look refused.
        if (preg_match_all('/location\s+(~\*?)\s+([^\s{]+)\s*\{([^}]*)\}/s', $conf, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                if (str_contains($match[3], 'deny all')) {
                    $patterns[] = $match[2];
                }
            }
        }

        return $patterns;
    };

    $h->run('the Apache rules refuse every path that must be refused', function (Harness $h) use ($root, $apachePatterns, $mustDeny): void {
        $conf = (string) file_get_contents($root . '/server/apache.conf');
        $patterns = $apachePatterns($conf);

        $h->assertTrue(count($patterns) >= 5, 'The file should carry several match blocks.');

        $notDenied = [];

        foreach (array_keys($mustDeny) as $path) {
            $denied = false;

            foreach ($patterns as $rule) {
                if ($rule['kind'] === 'LocationMatch') {
                    continue;
                }

                // DirectoryMatch matches the whole path; FilesMatch matches the basename.
                $subject = $rule['kind'] === 'FilesMatch' ? basename($path) : '/' . $path;

                if (@preg_match('#' . $rule['pattern'] . '#', $subject) === 1) {
                    $denied = true;
                    break;
                }
            }

            if (!$denied) {
                $notDenied[] = $path . ' (' . $mustDeny[$path] . ')';
            }
        }

        $h->assertCount(0, $notDenied, "Apache would serve:\n      " . implode("\n      ", $notDenied));
    });

    $h->run('the Apache rules keep the site working', function (Harness $h) use ($root, $apachePatterns, $mustAllow): void {
        $conf = (string) file_get_contents($root . '/server/apache.conf');
        $patterns = $apachePatterns($conf);
        $wronglyDenied = [];

        foreach ($mustAllow as $path) {
            foreach ($patterns as $rule) {
                if ($rule['kind'] === 'LocationMatch') {
                    continue;
                }

                $subject = $rule['kind'] === 'FilesMatch' ? basename($path) : '/' . $path;

                if (@preg_match('#' . $rule['pattern'] . '#', $subject) === 1) {
                    $wronglyDenied[] = $path . ' by ' . $rule['pattern'];
                }
            }
        }

        $h->assertCount(
            0,
            $wronglyDenied,
            "A denial that breaks the site gets switched off:\n      " . implode("\n      ", $wronglyDenied)
        );
    });

    $h->run('the nginx rules refuse every path that must be refused', function (Harness $h) use ($root, $nginxPatterns, $mustDeny): void {
        $conf = (string) file_get_contents($root . '/server/nginx.conf');
        $patterns = $nginxPatterns($conf);

        $h->assertTrue(count($patterns) >= 4, 'The file should carry several deny blocks.');

        $notDenied = [];

        foreach (array_keys($mustDeny) as $path) {
            $denied = false;

            foreach ($patterns as $pattern) {
                if (@preg_match('#' . $pattern . '#i', '/' . $path) === 1) {
                    $denied = true;
                    break;
                }
            }

            if (!$denied) {
                $notDenied[] = $path . ' (' . $mustDeny[$path] . ')';
            }
        }

        $h->assertCount(0, $notDenied, "nginx would serve:\n      " . implode("\n      ", $notDenied));
    });

    $h->run('the nginx rules keep the site working', function (Harness $h) use ($root, $nginxPatterns, $mustAllow): void {
        $conf = (string) file_get_contents($root . '/server/nginx.conf');
        $patterns = $nginxPatterns($conf);
        $wronglyDenied = [];

        foreach ($mustAllow as $path) {
            foreach ($patterns as $pattern) {
                if (@preg_match('#' . $pattern . '#i', '/' . $path) === 1) {
                    $wronglyDenied[] = $path . ' by ' . $pattern;
                }
            }
        }

        $h->assertCount(0, $wronglyDenied, implode("\n      ", $wronglyDenied));
    });

    $h->run('ACME challenges are not caught by the dotfile rule', function (Harness $h) use ($root): void {
        // A dotfile rule that also refuses /.well-known/ breaks certificate renewal. It fails
        // without warning, and the certificate expires about 90 days later.
        $nginx = (string) file_get_contents($root . '/server/nginx.conf');

        $h->assertContains('well-known', $nginx, 'The dotfile rule must exempt .well-known.');
    });

    $h->run('both files set the headers the application also sets', function (Harness $h) use ($root): void {
        foreach (['apache.conf', 'nginx.conf'] as $file) {
            $conf = (string) file_get_contents($root . '/server/' . $file);

            foreach (
                [
                    'X-Content-Type-Options',
                    'X-Frame-Options',
                    'Referrer-Policy',
                    'Content-Security-Policy',
                    // The interface path may be framed by the same origin (the drawer on the
                    // site's pages, when the interface shares the site's hostname), never by
                    // another site.
                    "frame-ancestors 'self'",
                ] as $needle
            ) {
                $h->assertContains($needle, $conf, $file . ' must set ' . $needle);
            }
        }
    });

    $h->run('the nginx file warns about regex location ordering', function (Harness $h) use ($root): void {
        // In nginx the first matching regex location wins. A `location ~ \.php$` block placed
        // above these rules would hand a denied path to PHP-FPM, and the rules would do
        // nothing. The config file warns about this, and the test checks that it still does.
        $conf = (string) file_get_contents($root . '/server/nginx.conf');

        $h->assertContains('ORDER MATTERS', $conf);
    });

    $h->run('the nginx file keeps the web tier in its own FPM pool', function (Harness $h) use ($root): void {
        // The user split is set in this file, not in code. If the web tier ran in the site's
        // pool or the agent's, a web request could reach the Claude token.
        $conf = (string) file_get_contents($root . '/server/nginx.conf');

        $h->assertContains('php-fpm-wgl-web.sock', $conf);
        $h->assertContains('wgl-web', $conf);
    });

    $h->run('the microphone is allowed for the interface\'s own origin only, and nothing else is', function (Harness $h) use ($root): void {
        // Dictate needs it. The application and the shipped files say the same: a server file
        // that still said microphone=() would switch Dictate off without a word.
        $policy = 'camera=(), geolocation=(), microphone=(self), usb=(), payment=()';
        $h->assertSame($policy, \Webgentic\Local\Http\SecurityHeaders::all(true)['Permissions-Policy']);

        foreach (['apache.conf', 'apache-ui-vhost.conf', 'nginx.conf'] as $file) {
            $found = preg_match_all('/Permissions-Policy "([^"]*)"/', (string) file_get_contents($root . '/server/' . $file), $lines);
            $h->assertTrue($found > 0, $file . ' sets it.');
            $h->assertSame([$policy], array_values(array_unique($lines[1])), $file);
        }
    });

    $h->run('the rules added to the website set no header on the website itself', function (Harness $h) use ($root): void {
        // The owner adds apache.conf to their own site. X-Frame-Options DENY there stops visual
        // editors that show the site in a frame, and Permissions-Policy payment=() stops
        // payment buttons. Headers belong to the interface's own path only.
        $conf = (string) file_get_contents($root . '/server/apache.conf');
        $outside = (string) preg_replace('#<LocationMatch "\^/webgentic\(-local\)\?\(/\|\$\)">.*?</LocationMatch>#s', '', $conf);

        $h->assertSame(0, preg_match('/^\s*Header\s/m', $outside), 'No Header line outside the interface\'s path.');
    });
};
