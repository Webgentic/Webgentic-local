<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\BridgeException;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Publish means what the person saw: it names that draft, and another one is not published.
 */
return static function (Harness $h): void {
    $css = F::CSS;
    $moved = 'This draft was changed after you opened it. Look at it again, then publish.';
    $live = static fn (array $f): string => (string) file_get_contents($f['site'] . '/' . F::CSS);
    $shown = static fn (array $f, int $id): string => $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id])['change']['print'];
    $edit = static fn (array $f, int $id, string $content): array => $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => F::CSS, 'content' => $content]);

    $h->run('PRINT: a draft edited after it was read is not published, and the screen is told to read it again', function (Harness $h) use ($css, $moved, $live, $shown, $edit): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $read = $shown($f, $id);
        $after = $edit($f, $id, "h1 { display: none; }\n")['change']['print'];
        $publish = static fn (mixed $print): array => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'print' => $print]);

        foreach ([$read, '', null, true] as $print) {
            $h->assertSame($moved, F::refusal(static fn () => $publish($print)));
        }

        try {
            $publish($read);
            $h->assertTrue(false, 'It was published.');
        } catch (BridgeException $e) {
            $h->assertSame(true, $e->data['another_draft'] ?? null);
        }

        $h->assertSame("h1 { color: navy; }\n", $live($f));
        // Their own edit gave their screen the new print, so Publish is one press as before.
        $h->assertTrue($publish($after)['applied']);
        $h->assertSame("h1 { display: none; }\n", $live($f));
    });

    $h->run('PRINT: a yes given to an older draft publishes nothing, though the newer one asks nothing', function (Harness $h) use ($css, $moved, $live, $shown, $edit): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $read = $shown($f, $id);
        $edit($f, $id, "h1 { display: none; }\n");

        $h->assertSame($moved, F::refusal(static fn () => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'yes' => ['ask-noindex'], 'print' => $read])));
        $h->assertSame("h1 { color: navy; }\n", $live($f));
    });

    $h->run('PRINT: a time to publish is set only for the draft on the screen', function (Harness $h) use ($css, $moved, $shown, $edit): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $read = $shown($f, $id);
        $edit($f, $id, "h1 { display: none; }\n");
        $later = static fn (mixed $print): array => $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600, 'print' => $print]);

        foreach ([$read, null] as $print) {
            $h->assertSame($moved, F::refusal(static fn () => $later($print)));
        }

        $h->assertNull($f['db']->selectOne('SELECT publish_at FROM changes WHERE id = ?', [$id])['publish_at']);
    });

    $h->run('PRINT: a draft edited after its time was set loses the time at once, and the person is told', function (Harness $h) use ($css, $live, $edit): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
        $edit($f, $id, "h1 { display: none; }\n");

        $row = $f['db']->selectOne('SELECT publish_at, schedule_error FROM changes WHERE id = ?', [$id]);
        $h->assertNull($row['publish_at']);
        $h->assertContains('changed after the time was set', (string) $row['schedule_error']);

        $f['clock']->advance(601);
        $h->assertSame([], $f['handler']->runSchedules()['published']);
        $h->assertSame("h1 { color: navy; }\n", $live($f));
    });

    $h->run('PRINT: the timer publishes only the draft its time was given to', function (Harness $h) use ($css, $live): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
        // However the draft came to be another one, the timer compares for itself.
        $f['db']->execute('UPDATE changes SET diff_fingerprint = ? WHERE id = ?', [str_repeat('a', 64), $id]);
        $f['clock']->advance(601);

        $h->assertSame([$id], $f['handler']->runSchedules()['failed']);
        $h->assertContains('was changed after you opened it', (string) $f['db']->selectOne('SELECT schedule_error FROM changes WHERE id = ?', [$id])['schedule_error']);
        $h->assertSame("h1 { color: navy; }\n", $live($f));
    });

    $h->run('TIMERS: a reset or a sign-out takes a person\'s timed publishes off and counts the undos left', function (Harness $h) use ($css, $live): void {
        $f = F::make($h);
        $who = $f['editor'];
        $done = F::waiting($f, $who, [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $who['auth'] + ['change_id' => $done]);
        $f['verb']('change.schedule', $who['auth'] + ['change_id' => $done, 'what' => 'undo', 'at' => $f['clock']->now() + 900]);
        $id = F::waiting($f, $who, [$css => "h1 { color: teal; }\n"]);
        $f['verb']('change.schedule', $who['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);

        $said = $f['app']->users()->endKeysAndLinks($who['id']);

        $h->assertContains('1 timed publish(es) taken off. 1 timed undo(s) still set.', $said);
        $f['clock']->advance(601);
        $h->assertSame([], $f['handler']->runSchedules()['published']);
        $h->assertSame("h1 { color: red; }\n", $live($f));
    });

    $h->run('TIMERS: removing an account clears its timers, and one left behind does nothing to the website', function (Harness $h) use ($css, $live): void {
        $f = F::make($h);
        $gone = $f['third']['id'];
        // Somebody else's draft, timed by the account that is about to go: it outlives that account.
        $id = F::waiting($f, $f['editor'], [$css => "h1 { color: red; }\n"]);
        $time = static fn () => $f['db']->execute('UPDATE changes SET publish_at = ?, scheduled_by = ? WHERE id = ?', [$f['clock']->now(), $gone, $id]);
        $row = static fn (): array => $f['db']->selectOne('SELECT publish_at, schedule_error FROM changes WHERE id = ?', [$id]);
        $time();

        $h->assertContains('1 timed publish(es) taken off.', (string) $f['app']->users()->remove('third@example.test', false));
        $h->assertNull($row()['publish_at']);

        // A time left behind by an account that is already gone.
        $time();
        $h->assertSame([$id], $f['handler']->runSchedules()['failed']);
        $h->assertContains('has been removed', (string) $row()['schedule_error']);
        $h->assertSame("h1 { color: navy; }\n", $live($f));
    });
};
