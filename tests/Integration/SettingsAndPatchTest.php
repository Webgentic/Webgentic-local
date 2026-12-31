<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\BridgeException;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * The owner's settings (the model and the notes for Claude) and a change as a patch file,
 * through the bridge verbs the browser uses.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/wp-content/themes/demo/style.css', "h1 { color: navy; }\n");
        $h->writeFile($site . '/wp-includes/version.php', "<?php\n");
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $handler = $app->handler();
        $client = new \Webgentic\Local\Tests\ScreenClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $other = $app->users()->createLocal('editor@example.test', 'a long enough password 12', '', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];

        $call = static function (string $method, array $arguments) use ($handler) {
            $reflection = new ReflectionMethod(Handler::class, $method);

            return $reflection->invokeArgs($handler, $arguments);
        };

        return compact('app', 'site', 'handler', 'client', 'auth', 'otherAuth', 'call');
    };

    $h->run('settings start empty and offer only the listed models', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $shown = $s['client']->call('settings.show', $s['auth']);

        $h->assertSame('', $shown['model']);
        $h->assertSame('', $shown['notes']);
        $h->assertTrue($shown['can_edit']);
        $h->assertSame(['', 'sonnet', 'opus'], array_column($shown['models'], 'name'));
        $h->assertNull($s['handler']->turnModel(), 'No choice and no config: the CLI default.');
        $h->assertSame('', $s['handler']->notesBlock());
    });

    $h->run('the owner saves a model and notes; both reach the next turn', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $saved = $s['client']->call('settings.save', $s['auth'] + [
            'model' => 'sonnet',
            'notes' => "Use the child theme.\r\nBritish spelling.\x07",
        ]);

        $h->assertSame('sonnet', $saved['model']);
        $h->assertSame("Use the child theme.\nBritish spelling.", $saved['notes'], 'CRLF becomes LF, the bell character goes.');
        $h->assertSame('sonnet', $s['handler']->turnModel());
        $h->assertContains("Use the child theme.\nBritish spelling.", $s['handler']->notesBlock());

        $plan = $s['call']('wrapPrompt', ['plan', 'Make the heading red', '/site', null, 0, '']);
        $h->assertContains('standing notes for every change', $plan);
        $h->assertContains('British spelling.', $plan);

        $audit = $s['app']->database()->selectOne("SELECT detail FROM audit WHERE action = 'settings.save'");
        $h->assertContains('model=sonnet', (string) $audit['detail']);
        $h->assertNotContains('child theme', (string) $audit['detail'], 'The audit records the size of the notes, not the words.');
    });

    $h->run('a model outside the list is refused, not stored', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);

        $h->assertThrows(
            static fn () => $s['client']->call('settings.save', $s['auth'] + ['model' => 'opus --dangerously-skip-permissions', 'notes' => '']),
            'Choose one of the models'
        );
        $h->assertSame('', $s['client']->call('settings.show', $s['auth'])['model']);
    });

    $h->run('notes over the limit are refused', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);

        $h->assertThrows(
            static fn () => $s['client']->call('settings.save', $s['auth'] + ['model' => '', 'notes' => str_repeat('a', Handler::NOTES_MAX + 1)]),
            'too long'
        );
    });

    $h->run('only the owner can save settings, and only with the CSRF token', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);

        $h->assertFalse($s['client']->call('settings.show', $s['otherAuth'])['can_edit']);
        $h->assertThrows(
            static fn () => $s['client']->call('settings.save', $s['otherAuth'] + ['model' => 'opus', 'notes' => 'x']),
            'Only the owner'
        );
        $h->assertThrows(
            static fn () => $s['client']->call('settings.save', ['token' => $s['auth']['token'], 'csrf' => 'wrong', 'model' => 'opus', 'notes' => 'x']),
            'refused'
        );
        $h->assertSame('', $s['client']->call('settings.show', $s['auth'])['model']);
    });

    $h->run('a model in config.php is used until the owner chooses one', function (Harness $h): void {
        $made = $h->makeApp(['agent' => ['model' => 'claude-sonnet-5-5']], 'wordpress');
        Migrations::run($made['app']->database());

        $h->assertSame('claude-sonnet-5-5', $made['app']->handler()->turnModel());
    });

    $h->run('a waiting change downloads as a patch git can apply, and so does a published one', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $conversation = (int) $s['client']->call('conversation.create', $s['auth'] + ['title' => 'colours'])['id'];
        $changeId = (int) $s['call']('prepareStage', [$conversation, ['files' => ['wp-content/themes/demo/style.css', 'wp-content/themes/demo/new.css'], 'plan' => 'Red.']]);
        $stageDir = (string) $s['app']->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];
        file_put_contents($stageDir . '/wp-content/themes/demo/style.css', "h1 { color: red; }\n");
        file_put_contents($stageDir . '/wp-content/themes/demo/new.css', "p { margin: 0; }\n");
        $s['call']('finaliseProposal', [$changeId, 'Made the heading red.']);

        $waiting = $s['client']->call('change.patch', $s['auth'] + ['change_id' => $changeId]);
        $h->assertSame('webgentic-change-' . $changeId . '.patch', $waiting['name']);
        $h->assertContains("--- a/wp-content/themes/demo/style.css\n+++ b/wp-content/themes/demo/style.css\n", $waiting['patch']);
        $h->assertContains("-h1 { color: navy; }\n+h1 { color: red; }", $waiting['patch']);
        $h->assertContains("new file mode 100644\n--- /dev/null\n+++ b/wp-content/themes/demo/new.css", $waiting['patch']);

        // The patch applies to a copy of the live file (the product never runs git apply on
        // the site: TreeGuard refuses it). git apply works on a plain folder too.
        $copy = $h->tempDir();
        $h->writeFile($copy . '/wp-content/themes/demo/style.css', "h1 { color: navy; }\n");
        file_put_contents($copy . '/change.patch', $waiting['patch']);
        $process = proc_open(['git', 'apply', 'change.patch'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $copy);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $h->assertSame(0, proc_close($process), 'git apply: ' . $err);
        // A git with core.autocrlf on (Windows) writes CRLF; the content is what counts here.
        $read = static fn (string $f): string => str_replace("\r\n", "\n", (string) file_get_contents($copy . '/' . $f));
        $h->assertSame("h1 { color: red; }\n", $read('wp-content/themes/demo/style.css'));
        $h->assertSame("p { margin: 0; }\n", $read('wp-content/themes/demo/new.css'));

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $changeId]);
        $published = $s['client']->call('change.patch', $s['auth'] + ['change_id' => $changeId]);
        $h->assertContains('+h1 { color: red; }', $published['patch']);
        $h->assertContains('wp-content/themes/demo/new.css', $published['patch']);
    });

    $h->run('another person cannot download someone else\'s change', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $conversation = (int) $s['client']->call('conversation.create', $s['auth'] + ['title' => 'mine'])['id'];
        $changeId = (int) $s['call']('prepareStage', [$conversation, ['files' => ['wp-content/themes/demo/style.css'], 'plan' => 'Red.']]);

        try {
            $s['client']->call('change.patch', $s['otherAuth'] + ['change_id' => $changeId]);
            $h->assertTrue(false, 'The download must be refused.');
        } catch (BridgeException) {
            $h->assertTrue(true);
        }
    });

    $h->run('a binary file in a change is named at the top of the patch, not written into it', function (Harness $h): void {
        $skipped = [];
        $text = Handler::patchSection(['path' => 'logo.png', 'is_binary' => true, 'unified' => 'Binary file.'], $skipped);

        $h->assertSame('', $text);
        $h->assertSame(['logo.png'], $skipped);
    });
};
