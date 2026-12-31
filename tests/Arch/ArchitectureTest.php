<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Vcs\TreeGuard;

/**
 * Architectural rules, checked by reading the source.
 *
 * Running the code cannot check these, because what breaks one is a line nobody has written
 * yet: a git command that rewrites the live tree, a web process running as the user that holds
 * the token, PHP's default session cookie, a request that reports home. A text search is crude,
 * and it fits a rule about what the source may contain.
 */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);

    /** @return array<string, string> path => contents */
    $sources = static function (string $root, array $dirs): array {
        $files = [];

        foreach ($dirs as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)
            );

            /** @var SplFileInfo $entry */
            foreach ($iterator as $entry) {
                if (!$entry->isFile()) {
                    continue;
                }

                $extension = strtolower($entry->getExtension());

                if ($extension !== 'php' && $extension !== '') {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
                $files[$relative] = (string) file_get_contents($entry->getPathname());
            }
        }

        return $files;
    };

    /** @return array<string, string> path => contents, for every file of the repository that a person can read */
    $everyText = static function (string $root): array {
        $kinds = ['', 'php', 'md', 'json', 'conf', 'js', 'mjs', 'css', 'dist', 'yml', 'yaml', 'txt', 'xml', 'neon', 'service', 'sh', 'html', 'svg', 'twig', 'patch', 'pot', 'po'];
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                // browser/browsers is Chrome as `wgl browser:install` downloads it: not the repository's.
                static fn (SplFileInfo $entry): bool => !in_array($entry->getFilename(), ['.git', 'vendor', 'node_modules'], true)
                    && !str_ends_with(str_replace('\\', '/', $entry->getPathname()), '/browser/browsers')
            )
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->isFile() && in_array(strtolower($entry->getExtension()), $kinds, true)) {
                $files[str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1))] = (string) file_get_contents($entry->getPathname());
            }
        }

        return $files;
    };

    /**
     * The same files with comments removed.
     *
     * These rules are about what the source may DO, and this codebase deliberately explains in
     * comments why each forbidden thing is forbidden, naming it. Grepping the raw text fires on
     * every one of those explanations, which is the fastest way to get a useful test deleted
     * for being noisy. token_get_all does the stripping properly, so a forbidden call inside a
     * string literal is still caught while prose about it is not.
     *
     * @param array<string, string> $files
     * @return array<string, string>
     */
    $withoutComments = static function (array $files): array {
        $stripped = [];

        foreach ($files as $path => $contents) {
            if (!str_contains($contents, '<?php')) {
                $stripped[$path] = $contents;
                continue;
            }

            $out = '';

            foreach (token_get_all($contents) as $token) {
                if (is_array($token)) {
                    if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                        continue;
                    }
                    $out .= $token[1];
                    continue;
                }
                $out .= $token;
            }

            $stripped[$path] = $out;
        }

        return $stripped;
    };

    $h->run('no forbidden git verb appears anywhere in the source', function (Harness $h) use ($root, $sources, $withoutComments): void {
        $offenders = [];

        foreach ($withoutComments($sources($root, ['src', 'bin', 'public'])) as $path => $contents) {
            // TreeGuard itself names every verb, and the deny-list names them to refuse them
            // through Bash. Those are the two places the words are allowed to appear.
            if ($path === 'src/Vcs/TreeGuard.php' || $path === 'src/Change/DenyList.php') {
                continue;
            }

            foreach (TreeGuard::FORBIDDEN as $verb) {
                // Every git call in this codebase is an argv ARRAY, so a forbidden verb would
                // appear as a quoted array element. Matching `git <verb>` as a phrase instead
                // would fire on the update instructions bin/wgl prints for the operator, which
                // are text for a human and not a call.
                foreach (["'" . $verb . "'", '"' . $verb . '"'] as $needle) {
                    if (str_contains($contents, $needle)) {
                        $offenders[] = $path . ' contains ' . $needle;
                    }
                }
            }
        }

        $h->assertCount(
            0,
            $offenders,
            "A tree-mutating git command would discard uncommitted out-of-band edits:\n      "
            . implode("\n      ", $offenders)
        );
    });

    $h->run('session_start is never called', function (Harness $h) use ($root, $sources, $withoutComments): void {
        $offenders = [];

        foreach ($withoutComments($sources($root, ['src', 'bin', 'public'])) as $path => $contents) {
            if (preg_match('/\bsession_start\s*\(/', $contents) === 1) {
                $offenders[] = $path;
            }

            if (str_contains($contents, 'PHPSESSID')) {
                $offenders[] = $path . ' names PHPSESSID';
            }
        }

        $h->assertCount(
            0,
            $offenders,
            "PHP's session handling is never used: its default cookie name is the one the "
            . "site's own application uses, and the two then share a session. "
            . implode(', ', $offenders)
        );
    });

    $h->run('nothing makes an outbound request but the updater, the doctor, the content bridge, notifications, site watch, pull requests and the SEO check', function (Harness $h) use ($root, $sources, $withoutComments): void {
        $offenders = [];

        // The README promises no telemetry. This test holds the source to it.
        $patterns = [
            '/\bcurl_(init|exec|setopt)\s*\(/',
            '/\bfsockopen\s*\(/',
            '/\bfile_get_contents\s*\(\s*[\'"]https?:/',
            '/\bstream_socket_client\s*\(\s*[\'"]tcp:\/\/(?!127\.0\.0\.1|\[::1\]|localhost)/',
            '/\bsocket_create\s*\(/',
            // Any HTTP request made through a stream context, whatever its address.
            '/\bstream_context_create\s*\(\s*\[\s*[\'"]https?[\'"]/',
            '/[\'"]https?[\'"]\s*=>\s*\[[^\]]*[\'"](?:method|timeout|header)[\'"]\s*=>/s',
        ];

        // The documented exceptions, each off until someone turns it on, none sending an
        // identifier of the install: `check-updates` and the demo; the doctor's checks of the
        // site's own address; the signed content bridge to the website's own host; one
        // notification address set on the server; site watch of the site's own pages; the
        // project's own repository, connected on the server with `wgl pr:connect`; the SEO check,
        // which reads the site's own pages and no other address; image generation, connected on the
        // server with `wgl images:connect`, which sends the words typed for the image.
        $allowed = [
            'src/Cli/commands/requests.php',
            'src/Cli/Doctor.php',
            'src/Cms/ContentBridge.php',
            'src/Notify/Webhook.php',
            'src/Bridge/SiteTools.php',
            'src/Vcs/PullHost.php',
            'src/Seo/SiteReader.php',
            'src/Picture/Maker.php',
        ];

        foreach ($withoutComments($sources($root, ['src', 'bin', 'public'])) as $path => $contents) {
            if (in_array($path, $allowed, true)) {
                continue;
            }

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $offenders[] = $path . ' matches ' . $pattern;
                }
            }
        }

        $h->assertCount(
            0,
            $offenders,
            "Nothing in this product calls home:\n      " . implode("\n      ", $offenders)
        );
    });

    $h->run('the web tier holds no state and no credential', function (Harness $h) use ($root, $sources, $withoutComments): void {
        $offenders = [];

        // The web tier is the part a stranger can reach, so it is the part that must hold
        // nothing. Every piece of information it serves comes from a bridge call, and the
        // bridge speaks a closed verb list carrying no path and no filename.
        $forbidden = [
            'Storage\\Database',
            'Database::open',
            'Storage\\Migrations',
            'PDO',
            'SessionStore',
            'UserStore',
            'PasswordHasher',
            'claude_home',
            'DirectClient',
        ];

        foreach ($withoutComments($sources($root, ['src/Http'])) as $path => $contents) {
            foreach ($forbidden as $needle) {
                if (str_contains($contents, $needle)) {
                    $offenders[] = $path . ' mentions ' . $needle;
                }
            }
        }

        // And the entry point itself must never build the in-process bridge, which would put
        // the database and the credential's path inside the process serving HTTP.
        $entry = (string) file_get_contents($root . '/public/index.php');

        if (str_contains($entry, 'DirectClient')) {
            $offenders[] = 'public/index.php builds a DirectClient';
        }

        if (!str_contains($entry, 'AgentClient')) {
            $offenders[] = 'public/index.php does not build an AgentClient';
        }

        $h->assertCount(
            0,
            $offenders,
            "The web tier must reach everything through the socket:\n      "
            . implode("\n      ", $offenders)
        );
    });

    $h->run('every source file is strict-typed', function (Harness $h) use ($root, $sources): void {
        $offenders = [];

        foreach ($sources($root, ['src', 'bin', 'public', 'tests']) as $path => $contents) {
            if (trim($contents) === '') {
                continue;
            }

            if (!str_contains($contents, 'declare(strict_types=1)')) {
                $offenders[] = $path;
            }
        }

        $h->assertCount(0, $offenders, 'Missing declare(strict_types=1): ' . implode(', ', $offenders));
    });

    $h->run('no file holds anything that looks like a secret', function (Harness $h) use ($root, $everyText): void {
        // Open source means no secrets, ever, including in git history. A test is cheaper than
        // remembering, and it covers the fixture and test files that are easiest to forget.
        $offenders = [];

        $patterns = [
            '/\bsk-ant-(?:api|sid|oat)[0-9]{2}-[A-Za-z0-9_\-]{20,}/',
            '/\boat01-[A-Za-z0-9_\-]{30,}/',
            '/\bAIza[0-9A-Za-z_\-]{35}/',
            '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
            '/\bgh[pousr]_[A-Za-z0-9]{36,}/',
            '/-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----/',
        ];

        foreach ($everyText($root) as $path => $contents) {
            // The scanner's own rule table and its tests contain these shapes on purpose, and
            // the test samples are built from str_repeat rather than from a real key.
            if (
                $path === 'src/Change/SecretScanner.php'
                || $path === 'src/Support/Logger.php'
                || str_contains($path, 'SecretScannerTest')
                || str_contains($path, 'ArchitectureTest')
            ) {
                continue;
            }

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $offenders[] = $path;
                }
            }
        }

        $h->assertCount(0, $offenders, 'Possible secret in: ' . implode(', ', $offenders));
    });

    $h->run('no private hostname or internal name is in the repository', function (Harness $h) use ($root, $everyText): void {
        // The maintainers keep a list of names that must never appear here: their own private
        // hostnames and internal systems. The list is theirs, so it is not in the repository. It
        // is a file with one SHA-256 on each line, and the public host's own hash first.
        $list = (string) getenv('WGL_PRIVATE_NAMES');

        if ($list === '') {
            return;
        }

        $forbiddenHashes = array_values(array_filter(array_map('trim', (array) file($list))));
        $h->assertTrue(count($forbiddenHashes) > 1, 'The list of private names could not be read.');
        $forbidden = array_flip($forbiddenHashes);
        // Where to write to us, and the hosted service the README compares with, are published on
        // purpose: that one host, bare, in these files.
        // A name under it, or the host in any other file, is still refused.
        $contactHost = $forbiddenHashes[0];
        $contactFiles = ['CODE_OF_CONDUCT.md', 'README.md', 'SECURITY.md', 'TRADEMARKS.md'];
        $offenders = [];

        foreach ($everyText($root) as $relative => $contents) {
            preg_match_all('/[a-z0-9][a-z0-9._-]*/', strtolower($contents), $matches);

            foreach (array_unique($matches[0]) as $token) {
                if (in_array($relative, $contactFiles, true) && hash('sha256', rtrim($token, '.-_')) === $contactHost) {
                    continue;
                }

                $candidates = [rtrim($token, '.-_')];

                for ($dot = strpos($token, '.'); $dot !== false; $dot = strpos($token, '.', $dot + 1)) {
                    $candidates[] = rtrim(substr($token, $dot + 1), '.-_');
                }

                foreach ($candidates as $candidate) {
                    if ($candidate !== '' && isset($forbidden[hash('sha256', $candidate)])) {
                        $offenders[] = $relative . ' (a token hashing to ' . substr(hash('sha256', $candidate), 0, 12) . ')';
                    }
                }
            }
        }

        $h->assertCount(0, $offenders, implode(', ', array_unique($offenders)));
    });

    $h->run('every shell command is built as an array, never concatenated', function (Harness $h) use ($root, $sources, $withoutComments): void {
        $offenders = [];

        // A branch name that reaches a shell string can carry a command. proc_open with an array
        // takes no shell, so there is nothing to inject into.
        foreach ($withoutComments($sources($root, ['src', 'bin'])) as $path => $contents) {
            foreach (['shell_exec(', 'exec(', 'system(', 'passthru(', 'popen('] as $function) {
                // bin/wgl uses shell_exec for `stty -echo` only, with a literal argument, to
                // stop a password echoing to the terminal.
                if ($path === 'bin/wgl' && $function === 'shell_exec(') {
                    continue;
                }

                // Not preceded by -> or :: : PDO::exec() and $pdo->exec() are SQL, not a shell,
                // and flagging them would make this test noise on the one class that
                // legitimately calls a method of that name.
                if (preg_match('/(?<![a-z_>:])' . preg_quote($function, '/') . '/i', $contents) === 1) {
                    $offenders[] = $path . ' uses ' . $function;
                }
            }
        }

        $h->assertCount(0, $offenders, implode(', ', $offenders));
    });

    $h->run('the documentation a stranger needs is present', function (Harness $h) use ($root): void {
        foreach (
            [
                'README.md', 'INSTALL.md', 'SECURITY.md', 'CONTRIBUTING.md', 'docs/threat-model.md',
                'LICENSE', 'CHANGELOG.md',
                'server/apache.conf', 'server/nginx.conf',
            ] as $file
        ) {
            $h->assertTrue(is_file($root . '/' . $file), $file . ' must exist.');
            $h->assertTrue(filesize($root . '/' . $file) > 200, $file . ' must have content.');
        }
    });
};
