<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/*
 * `wgl propose`: a patch file from the command line becomes a change waiting for review, and
 * nothing more. `wgl status`: the state of an install, with an exit code a monitor can read.
 */
return static function (Harness $h): void {
    $css = F::CSS;
    $patch = "diff --git a/{$css} b/{$css}\n--- a/{$css}\n+++ b/{$css}\n@@ -1 +1 @@\n-h1 { color: navy; }\n+h1 { color: red; }\n";

    $h->run('PROPOSE: a patch waits in the owner\'s History, named, linked and not published; another person can be named', function (Harness $h) use ($css, $patch): void {
        $f = F::make($h, ['base_url' => 'https://agent.example.test']);
        $made = $f['handler']->proposePatch('', 'red-headings.patch', $patch);

        $h->assertSame('Red headings', $made['title']);
        $h->assertSame([$css], $made['files']);
        $h->assertSame('owner@example.test', $made['for']);
        $h->assertSame('https://agent.example.test/webgentic-local/#change=' . $made['change_id'], $made['link']);
        $listed = array_column($f['verb']('change.list', $f['owner']['auth'])['changes'], 'status', 'id');
        $h->assertSame('proposed', $listed[$made['change_id']]);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'Nothing reaches the site before approval.');

        $other = $f['handler']->proposePatch('EDITOR@example.test', '', $patch);
        $h->assertSame('editor@example.test', $other['for']);
        $h->assertSame([], array_filter($f['verb']('change.list', $f['third']['auth'])['changes']), 'Nobody else sees it as theirs.');
    });

    $h->run('PROPOSE: a patch that is refused, or for nobody, leaves no change and no conversation behind', function (Harness $h) use ($patch): void {
        $f = F::make($h);
        $rows = static fn (): array => [
            (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'],
            (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM conversations')['n'],
        ];

        foreach (
            [
            "not a patch\n",
            '',
            "diff --git a/wp-config.php b/wp-config.php\n--- a/wp-config.php\n+++ b/wp-config.php\n@@ -1 +1 @@\n-a\n+b\n",
            str_replace('navy', 'purple', $patch),
            ] as $bad
        ) {
            $h->assertNotSame('', F::refusalOf(fn () => $f['handler']->proposePatch('', 'x.patch', $bad)));
            $h->assertSame([0, 0], $rows(), 'Nothing is left behind.');
        }

        $h->assertContains('Nobody signs in as', F::refusalOf(fn () => $f['handler']->proposePatch('no-one@example.test', 'x.patch', $patch)));
        $h->assertSame([0, 0], $rows());
    });

    $h->run('STATUS: counts what waits and what was published last, and names what needs attention', function (Harness $h) use ($css, $patch): void {
        $f = F::make($h);
        $first = $f['handler']->statusReport();
        $h->assertSame(0, $first['waiting']);
        $h->assertSame(null, $first['last_published']);

        $one = $f['handler']->proposePatch('', 'red-headings.patch', $patch);
        $f['handler']->proposePatch('', 'red-again.patch', $patch);
        $h->assertSame(2, $f['handler']->statusReport()['waiting']);

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $one['change_id']]);
        $after = $f['handler']->statusReport();
        $h->assertSame(1, $after['waiting']);
        $h->assertSame($one['change_id'], $after['last_published']['id']);
        $h->assertTrue(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $after['last_published']['at']) === 1, (string) $after['last_published']['at']);

        // A publish that could not happen by itself is a problem; a pause is only a note.
        $f['verb']('settings.save', $f['owner']['auth'] + ['publish_paused' => true, 'pause_reason' => 'Stock take']);
        $f['db']->execute("UPDATE changes SET schedule_error = 'The file was changed.' WHERE status = 'proposed'");
        $last = $f['handler']->statusReport();
        $h->assertFalse($last['ok']);
        $h->assertTrue($last['publishing_paused']);
        $h->assertContains('A change set to publish or undo by itself could not', implode(' ', $last['problems']));
        $h->assertContains('Publishing is paused: Stock take', implode(' ', $last['notes']));
        $h->assertNotContains($f['site'], (string) json_encode($last, JSON_UNESCAPED_SLASHES), 'No server path in the report.');
    });

    $h->run('WGL PROPOSE and WGL STATUS on the command line: standard input, exit codes, JSON, and no change on a wrong command', function (Harness $h) use ($css, $patch): void {
        $dir = $h->tempDir('wgl-cli-propose');
        $f = F::make($h, ['database_path' => $dir . '/wgl.sqlite']);
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($f['app']->config()->all(), true) . ';');

        $run = static function (string $command, array $args, string $stdin = '') use ($config, $dir): array {
            file_put_contents($dir . '/stdin', $stdin);
            $process = proc_open(
                array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl', $command, '--config', $config], $args),
                [0 => ['file', $dir . '/stdin', 'r'], 1 => ['file', $dir . '/stdout', 'w'], 2 => ['file', $dir . '/stderr', 'w']],
                $pipes
            );

            return [proc_close($process), (string) file_get_contents($dir . '/stdout'), (string) file_get_contents($dir . '/stderr')];
        };

        file_put_contents($dir . '/red-headings.patch', $patch);
        [$code, $out, $err] = $run('propose', [$dir . '/red-headings.patch']);
        $h->assertSame(0, $code, $err);
        $h->assertContains('is waiting for owner@example.test to review: Red headings', $out);
        $h->assertContains($css, $out);

        [$code, $out, $err] = $run('propose', ['-', '--name', 'From git diff'], $patch);
        $h->assertSame(0, $code, $err);
        $h->assertContains('From git diff', $out);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        foreach ([[], ['a.patch', '--publish'], ['a.patch', '--name']] as $wrong) {
            [$code, , $err] = $run('propose', $wrong);
            $h->assertSame(2, $code, json_encode($wrong));
            $h->assertContains('Usage: wgl propose', $err);
        }

        [$code, , $err] = $run('propose', [$dir . '/missing.patch']);
        $h->assertSame(1, $code);
        $h->assertContains('could not be read', $err);
        [$code, , $err] = $run('propose', ['-'], "nothing like a patch\n");
        $h->assertSame(1, $code);
        $h->assertNotSame('', trim($err));

        [$code, $out] = $run('status', ['--json']);
        $state = json_decode($out, true);
        $h->assertSame(2, $state['waiting'] ?? null, $out);
        $h->assertSame(($state['ok'] ?? null) ? 0 : 1, $code, 'The exit code says what the report says.');
        [$code, $out] = $run('status', []);
        $h->assertContains('Waiting for review:  2', $out);
        $h->assertContains('Last published:      nothing yet', $out);
        [$code] = $run('status', ['--loud']);
        $h->assertSame(2, $code);
    });
};
