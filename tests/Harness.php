<?php

declare(strict_types=1);

namespace Webgentic\Local\Tests;

use Webgentic\Local\App;
use Webgentic\Local\Support\Config;

/**
 * The test runner: no dependency and no network.
 *
 * PHPUnit is not used, so a contributor can clone the repository and run the suite with
 * nothing installed but PHP. The cost is that there is no mocking library and only simple
 * assertions, so the tests run real code.
 *
 * Every test file returns a function that takes the harness and registers its tests with
 * run(). See tests/run.php.
 */
final class Harness
{
    private int $passed = 0;

    /** @var list<array{test: string, message: string}> */
    private array $failures = [];

    private string $current = '';

    /** The folder every temporary directory of this run is in, made with the first. */
    private ?string $temporary = null;

    public function group(string $name): void
    {
        $this->current = $name;
    }

    public function run(string $name, callable $test): void
    {
        $label = ($this->current !== '' ? $this->current . ' / ' : '') . $name;

        try {
            $test($this);
            $this->passed++;
            echo '.';
        } catch (AssertionFailed $e) {
            $this->failures[] = ['test' => $label, 'message' => $e->getMessage()];
            echo 'F';
        } catch (\Throwable $e) {
            $this->failures[] = [
                'test' => $label,
                'message' => get_class($e) . ': ' . $e->getMessage()
                    . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
            ];
            echo 'E';
        }
    }

    // ------------------------------------------------------------------ assertions --

    public function assertTrue(bool $condition, string $message = ''): void
    {
        if (!$condition) {
            throw new AssertionFailed($message !== '' ? $message : 'Expected true.');
        }
    }

    public function assertFalse(bool $condition, string $message = ''): void
    {
        if ($condition) {
            throw new AssertionFailed($message !== '' ? $message : 'Expected false.');
        }
    }

    public function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ' ' : '')
                . 'Expected ' . self::describe($expected) . ', got ' . self::describe($actual) . '.'
            );
        }
    }

    public function assertNotSame(mixed $unexpected, mixed $actual, string $message = ''): void
    {
        if ($unexpected === $actual) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ' ' : '')
                . 'Expected anything but ' . self::describe($unexpected) . '.'
            );
        }
    }

    public function assertContains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ' ' : '')
                . 'Expected to find ' . self::describe($needle) . ' in '
                . self::describe(mb_substr($haystack, 0, 400)) . '.'
            );
        }
    }

    public function assertNotContains(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ' ' : '')
                . 'Did not expect to find ' . self::describe($needle) . '.'
            );
        }
    }

    public function assertCount(int $expected, array $actual, string $message = ''): void
    {
        if (count($actual) !== $expected) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ' ' : '')
                . 'Expected ' . $expected . ' item(s), got ' . count($actual)
                . ': ' . self::describe(array_slice($actual, 0, 10)) . '.'
            );
        }
    }

    public function assertNull(mixed $value, string $message = ''): void
    {
        if ($value !== null) {
            throw new AssertionFailed(
                ($message !== '' ? $message . ' ' : '') . 'Expected null, got ' . self::describe($value) . '.'
            );
        }
    }

    public function assertNotNull(mixed $value, string $message = ''): void
    {
        if ($value === null) {
            throw new AssertionFailed(($message !== '' ? $message . ' ' : '') . 'Expected not null.');
        }
    }

    /** Assert that $work throws, and that its message contains $expectedMessage. */
    public function assertThrows(callable $work, string $expectedMessage = '', string $message = ''): \Throwable
    {
        try {
            $work();
        } catch (\Throwable $e) {
            if ($expectedMessage !== '' && !str_contains($e->getMessage(), $expectedMessage)) {
                throw new AssertionFailed(
                    ($message !== '' ? $message . ' ' : '')
                    . 'Threw, but the message was ' . self::describe($e->getMessage())
                    . ' and should contain ' . self::describe($expectedMessage) . '.'
                );
            }

            return $e;
        }

        throw new AssertionFailed(
            ($message !== '' ? $message . ' ' : '') . 'Expected a throwable, nothing was thrown.'
        );
    }

    // --------------------------------------------------------------------- fixtures --

    /**
     * A temporary directory, removed when the run ends.
     *
     * They are all in one folder that only this user can write to, so what the code or a test
     * makes beside one goes too, and nobody else can plant a thing for the clean-up to find.
     */
    public function tempDir(string $prefix = 'wgl'): string
    {
        if ($this->temporary === null) {
            $this->temporary = str_replace('\\', '/', sys_get_temp_dir()) . '/wgl-tests-' . bin2hex(random_bytes(4));
            self::newDir($this->temporary, 0711);
        }

        $path = $this->temporary . '/' . $prefix . '-' . bin2hex(random_bytes(4));
        self::newDir($path, 0700);

        return $path;
    }

    private static function newDir(string $path, int $mode): void
    {
        if (!@mkdir($path, $mode)) {
            throw new \RuntimeException('Cannot create ' . $path);
        }
    }

    /**
     * A fully wired App against a temporary site and an in-memory database.
     *
     * It uses the real App, Handler and DenyList, not test doubles.
     *
     * @param array<string, mixed> $overrides
     * @return array{app: App, site: string, data: string, clock: FrozenClock}
     */
    public function makeApp(array $overrides = [], string $cms = 'plainphp'): array
    {
        $site = $this->tempDir('wgl-site');
        $data = $this->tempDir('wgl-data');
        $stage = $this->tempDir('wgl-stage');

        foreach (['/streams', '/agent', '/logs', '/claude-home'] as $sub) {
            @mkdir($data . $sub, 0700, true);
        }

        $clock = new FrozenClock(1763640000);

        $values = array_replace_recursive([
            'site_doc_root' => $site,
            'site_app_root' => $site,
            'cms' => $cms,
            'base_path' => '/webgentic-local',
            'base_url' => 'http://127.0.0.1:8080',
            'data_dir' => $data,
            'stage_root' => $stage,
            // ':memory:' keeps the database off the disk, so no test leaves a file behind or
            // sees another test's rows. The staging copies and transcripts still need real
            // directories, so this is its own key and data_dir stays a real path.
            'database_path' => ':memory:',
            'bridge' => [
                'transport' => 'tcp',
                'allow_tcp' => true,
                'tcp_host' => '127.0.0.1',
                'tcp_port' => 0,
                'secret' => str_repeat('a', 64),
            ],
            'agent' => [
                'claude_binary' => 'claude',
                'claude_home' => $data . '/claude-home',
            ],
            'auth' => [
                'pepper' => str_repeat('b', 64),
                'cms_shared_secret' => str_repeat('c', 64),
            ],
            'log' => ['path' => $data . '/logs/test.log'],
        ], $overrides);

        $app = new App(new Config($values), $clock);

        return ['app' => $app, 'site' => $site, 'data' => $data, 'clock' => $clock];
    }

    /**
     * Whether Node.js is on this computer. A test that runs the browser's own code is skipped without it.
     * Asked before the start, because a program that is not there starts and then ends with 127 on some systems.
     */
    public static function hasNode(): bool
    {
        static $has = null;

        return $has ??= \Webgentic\Local\Agent\ClaudeCheck::resolve('node', (string) getenv('PATH')) !== null;
    }

    /**
     * A stand-in for `claude`: answers --help and --version, otherwise sleeps $seconds and
     * prints a plan. It is a wrapper script around the PHP fixture because agent.claude_binary
     * names one executable, and the CLI flags must reach the fixture, not php.
     *
     * A test that needs "Claude Code is installed" names this one in agent.claude_binary: the suite
     * must pass on a computer that has no Claude Code at all.
     *
     * @param int    $seconds How long it waits before it answers a request.
     * @param string $dumpDir A folder to write the prompt and the arguments into, for a test that reads them.
     * @return string The path of the program.
     */
    public function fakeClaude(int $seconds = 0, string $dumpDir = ''): string
    {
        $dir = $this->tempDir('fake-claude');
        $fixture = $dir . '/slow-echo.php';
        copy(__DIR__ . '/fixtures/slow-echo.php', $fixture);

        if (DIRECTORY_SEPARATOR === '\\') {
            $wrapper = $dir . '/fake-claude.bat';
            file_put_contents(
                $wrapper,
                "@echo off\r\nset WGL_TEST_SLEEP_SECONDS=" . $seconds . "\r\n"
                . ($dumpDir !== '' ? 'set WGL_TEST_DUMP_DIR=' . $dumpDir . "\r\n" : '')
                . '"' . PHP_BINARY . '" "' . $fixture . "\" %*\r\n"
            );
        } else {
            $wrapper = $dir . '/fake-claude';
            file_put_contents(
                $wrapper,
                "#!/bin/sh\nexport WGL_TEST_SLEEP_SECONDS=" . $seconds . "\n"
                . ($dumpDir !== '' ? 'export WGL_TEST_DUMP_DIR=' . escapeshellarg($dumpDir) . "\n" : '')
                . 'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . " \"\$@\"\n"
            );
            chmod($wrapper, 0755);
        }

        return $wrapper;
    }

    /** Write a file inside a fixture site, creating directories as needed. */
    public function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);

        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        file_put_contents($path, $content);
    }

    // ------------------------------------------------------------------- reporting --

    public function report(): int
    {
        echo "\n\n";

        if ($this->failures === []) {
            echo $this->passed . " tests passed.\n";
            $this->cleanup();

            return 0;
        }

        echo count($this->failures) . ' of ' . ($this->passed + count($this->failures))
            . " tests FAILED:\n\n";

        foreach ($this->failures as $failure) {
            echo '  ' . $failure['test'] . "\n      " . $failure['message'] . "\n\n";
        }

        $this->cleanup();

        return 1;
    }

    private function cleanup(): void
    {
        if ($this->temporary !== null) {
            self::removeTree($this->temporary);
        }
    }

    /** A link is taken away and never followed: what it points at may be this computer's own. */
    public static function removeTree(string $dir): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var \SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();

            if ($entry->isLink()) {
                // On Windows a link to a folder is removed as a folder.
                @unlink($path) || @rmdir($path);
            } elseif ($entry->isDir()) {
                @rmdir($path);
            } else {
                @chmod($path, 0600);
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    private static function describe(mixed $value): string
    {
        if (is_string($value)) {
            return '"' . (mb_strlen($value) > 200 ? mb_substr($value, 0, 200) . '...' : $value) . '"';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES) ?: 'array';
        }

        if (is_object($value)) {
            return get_class($value);
        }

        return (string) $value;
    }
}
