<?php

declare(strict_types=1);

namespace Webgentic\Local\Browser;

/**
 * What `wgl browser:install` runs, and what it says when Chrome lacks a system library.
 *
 * Kept apart from the command so that both can be read and tested without installing anything.
 */
final class Installation
{
    public const SIZE = 'the Playwright library (about 14 MB) and Chrome\'s headless shell (about 120 MB to download, about 300 MB on disk)';

    /**
     * The two commands, in order. npm runs no package's scripts, and Chrome is put in the
     * product's own folder rather than in anybody's home.
     *
     * @param list<string> $npm How npm is started here.
     * @return list<array{title: string, argv: list<string>, env: array<string, string>}>
     */
    public static function steps(string $node, array $npm, string $folder): array
    {
        return [
            [
                'title' => 'The Playwright library, from the npm registry',
                'argv' => [...$npm, 'ci', '--omit=dev', '--ignore-scripts', '--no-audit', '--no-fund'],
                'env' => [],
            ],
            [
                'title' => 'Chrome\'s headless shell, from Playwright\'s download server',
                'argv' => [$node, $folder . '/node_modules/playwright-core/cli.js', 'install', 'chromium-headless-shell'],
                'env' => ['PLAYWRIGHT_BROWSERS_PATH' => $folder . '/browsers'],
            ],
        ];
    }

    /**
     * What to do when Chrome could not start for want of a system library, or of its sandbox.
     *
     * @return list<string> Lines to print; none when the error is about something else.
     */
    public static function librariesHelp(string $error): array
    {
        if (str_contains($error, 'does not allow its sandbox')) {
            return [
                'Pages carry other people\'s scripts, so Chrome is only started inside its own sandbox.',
                'Ubuntu 23.10 and newer: allow it for this one program, then check again. docs/threat-model.md, T17, has the lines to paste.',
                'Elsewhere: sudo sysctl user.max_user_namespaces (it must not be 0).',
                'To do without it: \'browser\' => [\'without_sandbox\' => true] in the settings. A fault in Chrome could then reach the website\'s files.',
            ];
        }

        if (preg_match('/shared librar|missing dependencies|\blib[\w+-]+\.so/i', $error) !== 1) {
            return [];
        }

        preg_match_all('/\blib[\w+-]+\.so(\.\d+)*/', $error, $named);
        $missing = array_values(array_unique($named[0]));

        return [
            'Chrome needs system libraries this server does not have' . ($missing === [] ? '.' : ': ' . implode(', ', $missing) . '.'),
            'AlmaLinux, RHEL, Rocky:',
            '  sudo dnf install nss nspr atk at-spi2-atk cups-libs libdrm libxkbcommon libXcomposite libXdamage libXfixes libXrandr mesa-libgbm alsa-lib pango cairo liberation-fonts',
            'Debian 13, Ubuntu 24.04 and newer:',
            '  sudo apt install libnss3 libnspr4 libatk1.0-0t64 libatk-bridge2.0-0t64 libcups2t64 libdrm2 libxkbcommon0 libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libgbm1 libasound2t64 libpango-1.0-0 libcairo2 fonts-liberation',
            'Debian 12, Ubuntu 22.04:',
            '  sudo apt install libnss3 libnspr4 libatk1.0-0 libatk-bridge2.0-0 libcups2 libdrm2 libxkbcommon0 libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libgbm1 libasound2 libpango-1.0-0 libcairo2 fonts-liberation',
        ];
    }

    /**
     * Can nobody but root change what this path leads to? Root must not run, or write into,
     * anything else. Every folder, link and file on the way has to be root's and closed to
     * everybody else, so that nobody can swap it afterwards. A link is followed and checked the
     * same way.
     *
     * @param ?\Closure(string): (array{mode: int, uid: int, target?: string}|false) $look For
     *        tests: what lstat and readlink would say.
     */
    public static function rootOnly(string $path, ?\Closure $look = null): bool
    {
        if (!str_starts_with($path, '/')) {
            return false;
        }

        $look ??= static function (string $at): array|false {
            clearstatcache(true, $at);
            $stat = @lstat($at);

            return $stat === false ? false : ['mode' => $stat['mode'], 'uid' => $stat['uid'], 'target' => is_link($at) ? (string) readlink($at) : ''];
        };
        // Group write counts too, and shows here for an access list as well.
        $closed = static fn (array|false $stat): bool => $stat !== false && $stat['uid'] === 0 && ($stat['mode'] & 0022) === 0;

        if (!$closed($look('/'))) {
            return false;
        }

        $left = explode('/', $path);
        $at = [];
        $links = 0;

        while ($left !== []) {
            $part = array_shift($left);

            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($at);
                continue;
            }

            $stat = $look('/' . implode('/', [...$at, $part]));

            // A link's own mode is always open, so only its owner counts.
            if ($stat !== false && ($stat['mode'] & 0170000) === 0120000) {
                $target = (string) ($stat['target'] ?? '');

                if ($stat['uid'] !== 0 || $target === '' || ++$links > 20) {
                    return false;
                }

                $at = str_starts_with($target, '/') ? [] : $at;
                $left = [...explode('/', $target), ...$left];
                continue;
            }

            if (!$closed($stat)) {
                return false;
            }

            $at[] = $part;
        }

        return true;
    }
}
