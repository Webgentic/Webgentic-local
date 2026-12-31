<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Publish later, undo later, try it live, undo back to here and hand to the owner.
 */
return static function (Harness $h): void {
    $css = F::CSS;

    $h->run('SCHEDULE: a publish time under a minute or over a year is refused, and only a waiting change takes one', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $now = $f['clock']->now();
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $schedule = static fn (array $extra) => $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish'] + $extra);

        $h->assertContains('at least a minute', F::refusal(static fn () => $schedule(['at' => $now + 30])));
        $h->assertContains('within a year', F::refusal(static fn () => $schedule(['at' => $now + 367 * 86400])));
        $h->assertContains('Choose a date', F::refusal(static fn () => $schedule(['at' => '2030-01-01'])));

        $ok = $schedule(['at' => $now + 3600]);
        $h->assertSame($now + 3600, $ok['publish_at']);
        $h->assertSame('waiting', $f['verb']('change.list', $f['owner']['auth'])['changes'][0]['publish_at'] === $now + 3600 ? 'waiting' : 'lost');

        // A change that is already published cannot be scheduled for publishing.
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertContains('Only a change waiting', F::refusal(static fn () => $schedule(['at' => $now + 3600])));
    });

    $h->run('SCHEDULE: runSchedules does nothing before the time and publishes as the scheduler after it', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $now = $f['clock']->now();
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $now + 600]);

        $f['clock']->advance(300);
        $none = $f['handler']->runSchedules();
        $h->assertSame(['published' => [], 'undone' => [], 'failed' => []], $none);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        $f['clock']->advance(400);
        $done = $f['handler']->runSchedules();
        $h->assertSame([$id], $done['published']);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        $row = $f['db']->selectOne('SELECT status, publish_at, decided_by FROM changes WHERE id = ?', [$id]);
        $h->assertSame('applied', $row['status']);
        $h->assertNull($row['publish_at']);
        $h->assertSame($f['owner']['id'], (int) $row['decided_by'], 'It is published as the person who set the time.');
        $audit = $f['db']->selectOne("SELECT ip FROM audit WHERE action = 'change.applied' AND subject = ?", [(string) $id]);
        $h->assertSame('timer', (string) ($audit['ip'] ?? ''), 'The audit says the timer did it.');
        $h->assertSame([], $f['handler']->runSchedules()['published'], 'It is never tried twice.');
    });

    $h->run('SCHEDULE: a timed publish that fails keeps the reason, tells the person and is not retried', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $now = $f['clock']->now();
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $now + 600]);
        // Someone edits the live file after the change was reviewed: the approval is refused.
        file_put_contents($f['site'] . '/' . $css, "h1 { color: green; }\n");

        $f['clock']->advance(700);
        $done = $f['handler']->runSchedules();
        $h->assertSame([$id], $done['failed']);
        $row = $f['db']->selectOne('SELECT status, publish_at, schedule_error FROM changes WHERE id = ?', [$id]);
        $h->assertSame('proposed', $row['status']);
        $h->assertNull($row['publish_at']);
        $h->assertContains('The timed publish did not run.', (string) $row['schedule_error']);
        $h->assertSame("h1 { color: green; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        $attention = $f['verb']('site.attention', $f['owner']['auth']);
        $kinds = array_column($attention['items'], 'kind');
        $h->assertTrue(in_array('schedule_failed', $kinds, true), 'The failure is on the attention list: ' . json_encode($kinds));
        $h->assertSame('schedule_failed', $kinds[0], 'It comes first.');

        $h->assertSame([], $f['handler']->runSchedules()['failed'], 'No second try.');

        // Setting a new time clears the old error.
        $again = $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
        $h->assertNull($again['schedule_error']);
    });

    $h->run('SCHEDULE: a time moved or taken off while the timer is at work is respected', function (Harness $h) use ($css): void {
        foreach (['NULL', '4000000000'] as $moved) {
            $f = F::make($h);
            $first = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
            $second = F::waiting($f, $f['owner'], [$css => "h1 { color: blue; }\n"]);

            foreach ([$first, $second] as $id) {
                $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
            }

            // Somebody changes the second while the first is being published.
            $f['db']->execute('CREATE TRIGGER meanwhile AFTER UPDATE OF status ON changes WHEN NEW.id = ' . $first
                . ' BEGIN UPDATE changes SET publish_at = ' . $moved . ' WHERE id = ' . $second . '; END');
            $f['clock']->advance(700);
            $done = $f['handler']->runSchedules();
            $h->assertSame([$first], $done['published']);
            $h->assertSame([], $done['failed']);
            $row = $f['db']->selectOne('SELECT status, publish_at FROM changes WHERE id = ?', [$second]);
            $h->assertSame('proposed', $row['status']);
            $h->assertSame($moved === 'NULL' ? null : (int) $moved, $row['publish_at'] === null ? null : (int) $row['publish_at']);
        }
    });

    $h->run('SCHEDULE: a list of files that cannot be read never publishes them all', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $schedule = static fn (mixed $files) => $f['verb']('change.schedule', $f['owner']['auth']
            + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600, 'files' => $files]);

        foreach (['style.css', [$css, 7], ['a' => $css]] as $files) {
            $h->assertContains('could not be read', F::refusal(static fn () => $schedule($files)));
        }

        $schedule([$css]);
        $f['db']->execute("UPDATE changes SET schedule_files = '{broken' WHERE id = ?", [$id]);
        $f['clock']->advance(700);
        $h->assertSame([$id], $f['handler']->runSchedules()['failed']);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('SCHEDULE: clearing a publish time works, and rejecting clears it too', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $now = $f['clock']->now();
        $a = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $a, 'what' => 'publish', 'at' => $now + 600]);
        $cleared = $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $a, 'what' => 'publish', 'at' => null]);
        $h->assertNull($cleared['publish_at']);
        $f['clock']->advance(700);
        $h->assertSame([], $f['handler']->runSchedules()['published'], 'A cleared time never fires.');

        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $a, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
        $f['verb']('change.reject', $f['owner']['auth'] + ['change_id' => $a]);
        $h->assertNull($f['db']->selectOne('SELECT publish_at FROM changes WHERE id = ?', [$a])['publish_at']);
    });

    $h->run('SCHEDULE: undo later on a published change, and an Undo row cannot be scheduled', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $h->assertContains('Only a published change', F::refusal(fn () => $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'undo', 'at' => $f['clock']->now() + 600])));

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $at = $f['clock']->now() + 600;
        $set = $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'undo', 'at' => $at]);
        $h->assertSame($at, $set['undo_at']);
        $h->assertFalse($set['trial']);

        $f['clock']->advance(300);
        $h->assertSame([], $f['handler']->runSchedules()['undone']);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        $f['clock']->advance(400);
        $done = $f['handler']->runSchedules();
        $h->assertSame([$id], $done['undone']);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $row = $f['db']->selectOne('SELECT undo_at, trial, reverted_by FROM changes WHERE id = ?', [$id]);
        $h->assertNull($row['undo_at']);
        $h->assertNotNull($row['reverted_by']);

        $undoRow = (int) $row['reverted_by'];
        $h->assertContains('This is an Undo', F::refusal(fn () => $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $undoRow, 'what' => 'undo', 'at' => $f['clock']->now() + 600])));
    });

    $h->run('SCHEDULE: try it live sets a trial, Keep it clears it, and an unlisted length is no trial', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $a = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $now = $f['clock']->now();
        $r = $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $a, 'undo_after' => 900]);
        $h->assertSame($now + 900, $r['trial_until']);
        $row = $f['db']->selectOne('SELECT undo_at, trial, scheduled_by FROM changes WHERE id = ?', [$a]);
        $h->assertSame($now + 900, (int) $row['undo_at']);
        $h->assertSame(1, (int) $row['trial']);
        $h->assertTrue(in_array('trial', array_column($f['verb']('site.attention', $f['owner']['auth'])['items'], 'kind'), true));

        $kept = $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $a, 'what' => 'undo', 'at' => null]);
        $h->assertNull($kept['undo_at']);
        $h->assertFalse($kept['trial'], 'Keep it ends the trial.');
        $f['clock']->advance(2000);
        $h->assertSame([], $f['handler']->runSchedules()['undone']);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        // A trial that is not kept comes down by itself.
        $b = F::waiting($f, $f['owner'], [$css => "h1 { color: blue; }\n"]);
        $r = $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $b, 'undo_after' => 3600]);
        $h->assertNotNull($r['trial_until']);
        $f['clock']->advance(3601);
        $h->assertSame([$b], $f['handler']->runSchedules()['undone']);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertSame(0, (int) $f['db']->selectOne('SELECT trial FROM changes WHERE id = ?', [$b])['trial']);

        $c = F::waiting($f, $f['owner'], [$css => "h1 { color: black; }\n"]);
        $r = $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $c, 'undo_after' => 5]);
        $h->assertNull($r['trial_until'], 'Only 15 minutes, an hour or a day.');
    });

    $h->run('SCHEDULE: a timed undo that cannot run keeps the reason', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'undo', 'at' => $f['clock']->now() + 600]);
        file_put_contents($f['site'] . '/' . $css, "h1 { color: green; }\n");
        $f['clock']->advance(700);

        $done = $f['handler']->runSchedules();
        $h->assertSame([$id], $done['failed']);
        $row = $f['db']->selectOne('SELECT undo_at, schedule_error FROM changes WHERE id = ?', [$id]);
        $h->assertNull($row['undo_at']);
        $h->assertContains('The timed undo did not run.', (string) $row['schedule_error']);
        $h->assertSame("h1 { color: green; }\n", (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('UNDO SINCE: a dry run lists newest first and changes nothing; the real run undoes them', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $other = 'wp-content/themes/demo/other.css';
        $ids = [];

        foreach ([[$css, "h1 { color: red; }\n"], [$other, "p { margin: 1px; }\n"], [$css, "h1 { color: blue; }\n"]] as [$path, $text]) {
            $ids[] = $id = F::waiting($f, $f['owner'], [$path => $text]);
            $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
            $f['clock']->advance(60);
        }

        $dry = $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $ids[0], 'dry_run' => true]);
        $h->assertSame([$ids[2], $ids[1], $ids[0]], $dry['planned'], 'Newest first.');
        $h->assertSame([], $dry['undone']);
        $h->assertSame("h1 { color: blue; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'Nothing changed.');

        $real = $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $ids[0]]);
        $h->assertSame([$ids[2], $ids[1], $ids[0]], $real['undone']);
        $h->assertNull($real['stopped_at']);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertSame("p { margin: 0; }\n", (string) file_get_contents($f['site'] . '/' . $other));

        $h->assertContains('Choose a published change', F::refusal(fn () => $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $ids[0]])));
    });

    $h->run('UNDO SINCE: it stops before a change that belongs to someone else, and says why', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $other = 'wp-content/themes/demo/other.css';
        $mine = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $mine]);
        $f['clock']->advance(60);
        $theirs = F::waiting($f, $f['editor'], [$other => "p { margin: 2px; }\n"]);
        $f['verb']('change.approve', $f['editor']['auth'] + ['change_id' => $theirs]);

        $dry = $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $mine, 'dry_run' => true]);
        $h->assertSame([], $dry['planned']);
        $h->assertSame($theirs, $dry['stopped_at']);
        $h->assertContains('someone else', $dry['reason']);

        $real = $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $mine]);
        $h->assertSame([], $real['undone'], 'Nothing is undone when the newest is not theirs to undo.');
        $h->assertContains('Nothing was undone', $real['reason']);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('UNDO TOGETHER: exactly the changes published together, planned and undone by the server', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $files = [$css, 'wp-content/themes/demo/other.css', 'wp-content/themes/demo/third.css'];
        $publish = static function (array $who, string $path, string $text) use ($f): int {
            $id = F::waiting($f, $who, [$path => $text]);
            $f['verb']('change.approve', $who['auth'] + ['change_id' => $id]);

            return $id;
        };
        $undo = static fn (array $ids, array $more = []): array => $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $ids[0], 'together' => $ids] + $more);
        $read = static fn (string $path): string => is_file($f['site'] . '/' . $path) ? (string) file_get_contents($f['site'] . '/' . $path) : '';
        $status = static fn (int $id): string => (string) $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status'];

        $old = $publish($f['owner'], 'wp-content/themes/demo/old.css', "a { margin: 1px; }\n");
        $f['clock']->advance(60);
        // Drafts are published in the order of the list, the newest first, and here in one second.
        $drafts = array_map(static fn (string $path): int => F::waiting($f, $f['owner'], [$path => "b { margin: 2px; }\n"]), $files);
        $ids = array_reverse($drafts);

        foreach ($ids as $id) {
            $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        }

        // The one published last is undone first, whatever its number is: here that is the lowest.
        $newestFirst = array_reverse($ids);
        $dry = $undo($ids, ['dry_run' => true]);
        $h->assertSame($newestFirst, $dry['planned']);
        $h->assertSame($ids, $dry['together'], 'The answer repeats the numbers it checked.');
        $h->assertSame([], $dry['undone']);
        $h->assertSame("b { margin: 2px; }\n", $read($css), 'A dry run changes nothing.');

        // A list that says nothing is refused, never ignored: without it this undoes everything since.
        foreach ([null, [], '', 'x', true, [$ids[0]], [$ids[0], $ids[0]], [$ids[0], (string) $ids[1]], ['a' => $ids[0], 'b' => $ids[1]], [$ids[1], $ids[2]], [$ids[0], -1], [$ids[0], 999999]] as $wrong) {
            foreach ([true, false] as $isDry) {
                $h->assertTrue(F::refusal(fn () => $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $ids[0], 'together' => $wrong, 'dry_run' => $isDry])) !== '', 'Refused: ' . json_encode($wrong));
            }
        }

        $h->assertSame("b { margin: 2px; }\n", $read($css));

        // Two of the three: the third was published with them, so the plan is not the list.
        $h->assertContains('Nothing was undone', F::refusal(fn () => $undo([$ids[0], $ids[2]])));

        // Another change of the same person in between is named, and stays.
        $f['clock']->advance(60);
        $fourth = $publish($f['owner'], 'wp-content/themes/demo/fourth.css', "c { margin: 3px; }\n");
        $f['db']->execute('UPDATE changes SET title = ? WHERE id = ?', ['A fourth thing', $fourth]);

        foreach ([['dry_run' => true], []] as $more) {
            $says = F::refusal(fn () => $undo($ids, $more));
            $h->assertContains('A fourth thing', $says);
            $h->assertContains('Nothing was undone', $says);
        }

        $h->assertSame('applied', $status($ids[0]));
        $h->assertSame('applied', $status($fourth));
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $fourth]);

        // Somebody else's change in between: the server stops before it.
        $theirs = $publish($f['editor'], 'wp-content/themes/demo/theirs.css', "d { margin: 4px; }\n");
        $stopped = $undo($ids, ['dry_run' => true]);
        $h->assertSame($theirs, $stopped['stopped_at']);
        $h->assertFalse(isset($stopped['together']), 'Not repeated, so nothing is offered.');
        $h->assertSame([], $undo($ids)['undone']);

        // Somebody else's number in the list, or somebody else asking: refused when it only asks, too.
        foreach ([['dry_run' => true], []] as $more) {
            $h->assertContains('No such change', F::refusal(fn () => $undo([$ids[0], $theirs], $more)));
            $h->assertContains('No such change', F::refusal(fn () => $f['verb']('change.undo_since', $f['third']['auth'] + ['change_id' => $ids[0], 'together' => $ids] + $more)));
        }

        $h->assertSame('applied', $status($ids[2]));
        $f['verb']('change.revert', $f['editor']['auth'] + ['change_id' => $theirs]);

        $real = $undo($ids);
        $h->assertSame($newestFirst, $real['undone']);
        $h->assertNull($real['stopped_at']);
        $log = static fn (string $action): array => array_values(array_filter(array_map(
            static fn (array $row): int => (int) $row['subject'],
            $f['db']->select('SELECT subject FROM audit WHERE action = ? ORDER BY id', [$action])
        ), static fn (int $id): bool => in_array($id, $ids, true)));
        $h->assertSame(array_reverse($log('change.applied')), $log('change.reverted'), 'The undos are the publishes, backwards.');
        $h->assertSame("h1 { color: navy; }\n", $read($css));
        $h->assertSame("p { margin: 0; }\n", $read($files[1]));
        $h->assertSame('', $read($files[2]));
        $h->assertSame('applied', $status($old), 'What was published before them stays.');
        $h->assertTrue(F::refusal(fn () => $undo($ids)) !== '', 'A second press undoes nothing more.');
        $h->assertSame('applied', $status($old));
    });

    $h->run('UNDO TOGETHER: one undone already is refused, and a file edited since stops it part way and says so', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $files = [$css, 'wp-content/themes/demo/other.css', 'wp-content/themes/demo/third.css'];
        $make = static function () use ($f, $files): array {
            $ids = [];

            foreach ($files as $path) {
                $ids[] = $id = F::waiting($f, $f['owner'], [$path => 'b { margin: ' . random_int(10, 99999) . "px; }\n"]);
                $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
                $f['clock']->advance(5);
            }

            return $ids;
        };
        $undo = static fn (array $ids): array => $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $ids[0], 'together' => $ids]);
        $status = static fn (int $id): string => (string) $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status'];

        $ids = $make();
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $ids[1]]);
        $h->assertContains('Nothing was undone', F::refusal(fn () => $undo($ids)));
        $h->assertSame(['applied', 'reverted', 'applied'], array_map($status, $ids));

        $f['clock']->advance(60);
        $ids = $make();
        file_put_contents($f['site'] . '/' . $files[1], "by hand { }\n");
        $part = $undo($ids);
        $h->assertSame([$ids[2]], $part['undone']);
        $h->assertSame($ids[1], $part['stopped_at']);
        $h->assertContains('edited since', $part['reason']);
        $h->assertSame("by hand { }\n", (string) file_get_contents($f['site'] . '/' . $files[1]), 'The hand edit is kept.');
        $h->assertSame(['applied', 'applied', 'reverted'], array_map($status, $ids));
    });

    $h->run('UNDO TOGETHER: two on one file in one second go back in turn, and without a line in the log for each nothing is undone', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $undo = static fn (array $ids, array $more = []): array => $f['verb']('change.undo_since', $f['owner']['auth'] + ['change_id' => $ids[0], 'together' => $ids] + $more);
        $before = (string) file_get_contents($f['site'] . '/' . $css);
        // The last published has the lowest number, and the two before it changed one file.
        $low = F::waiting($f, $f['owner'], ['wp-content/themes/demo/other.css' => "b { margin: 2px; }\n"]);
        $first = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $first]);
        $second = F::waiting($f, $f['owner'], [$css => "h1 { color: green; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $second]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $low]);
        $ids = [$first, $second, $low];

        $line = $f['db']->selectOne("SELECT id FROM audit WHERE action = 'change.applied' AND subject = ?", [(string) $second]);
        $f['db']->execute("UPDATE audit SET action = 'x' WHERE id = ?", [(int) $line['id']]);

        foreach ([['dry_run' => true], []] as $more) {
            $h->assertContains('Nothing was undone', F::refusal(fn () => $undo($ids, $more)));
        }

        $h->assertSame("h1 { color: green; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $f['db']->execute("UPDATE audit SET action = 'change.applied' WHERE id = ?", [(int) $line['id']]);
        $h->assertSame([$low, $second, $first], $undo($ids)['undone']);
        $h->assertSame($before, (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('UNDO TOGETHER: over the web a wrong list is refused, never left out of account', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $f['db']->execute('INSERT OR REPLACE INTO install (id, claimed_at, created_at) VALUES (1, 1, 1)');
        $ids = [];

        foreach ([$css, 'wp-content/themes/demo/other.css', 'wp-content/themes/demo/third.css'] as $path) {
            $ids[] = $id = F::waiting($f, $f['owner'], [$path => "b { margin: 2px; }\n"]);
            $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        }

        $kernel = new \Webgentic\Local\Http\Kernel($f['app']->config(), $f['client']);
        $post = static fn (array $body, array $without = []): object => $kernel->handle(new \Webgentic\Local\Http\Request(
            'POST',
            '/api/changes/' . $ids[0] . '/undo-since',
            [],
            array_diff_key(['cookie' => 'wgl_session=' . $f['owner']['auth']['token'], 'content-type' => 'application/json', 'x-wgl-csrf' => $f['owner']['auth']['csrf']], array_flip($without)),
            '',
            $body,
            '203.0.113.9'
        ));
        $on = static fn (): int => (int) $f['db']->selectOne("SELECT COUNT(*) AS n FROM changes WHERE status = 'applied'")['n'];

        // The key is there and says nothing: each of these would undo all three if it were dropped.
        foreach ([null, [], false, 0, '', 'all', [$ids[0], $ids[1]], ['x' => 1], [[$ids[0]], $ids[1]]] as $wrong) {
            $answer = $post(['together' => $wrong]);
            $h->assertTrue($answer->status >= 400, 'Refused: ' . json_encode($wrong));
            $h->assertContains('Nothing was undone', $answer->body);
            $h->assertSame(3, $on());
        }

        // Signed out, or without the form's token: neither the question nor the yes is answered.
        foreach (['cookie', 'x-wgl-csrf'] as $missing) {
            foreach ([true, false] as $isDry) {
                $answer = $post(['together' => $ids, 'dry_run' => $isDry], [$missing]);
                $h->assertTrue(in_array($answer->status, [401, 403], true), 'Without ' . $missing . ': ' . $answer->status);
                $h->assertSame(3, $on());
            }
        }

        $dry = $post(['together' => $ids, 'dry_run' => true]);
        $h->assertSame(200, $dry->status);
        $h->assertSame($ids, json_decode($dry->body, true)['together']);
        $h->assertSame(3, $on());
        $h->assertSame(200, $post(['together' => $ids])->status);
        $h->assertSame(['reverted', 'reverted', 'reverted'], array_map(static fn (int $id): string => (string) $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status'], $ids));
    });

    $h->run('HAND OVER: the owner sees, shows, approves and rejects a change handed to them; back takes it back', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['editor'], [$css => "h1 { color: red; }\n"]);

        $h->assertContains('No such change', F::refusal(fn () => $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id])), 'Not visible before it is handed over.');
        $h->assertSame([], $f['verb']('change.list', $f['owner']['auth'])['changes']);

        $r = $f['verb']('change.hand_over', $f['editor']['auth'] + ['change_id' => $id]);
        $h->assertSame($f['owner']['id'], $r['handed_to']);
        $h->assertSame('Owner', $r['owner']);

        $list = $f['verb']('change.list', $f['owner']['auth'])['changes'];
        $h->assertCount(1, $list);
        $h->assertSame(0, (int) $list[0]['mine']);
        $h->assertSame('Editor', $list[0]['asked_by']);
        $h->assertSame($f['owner']['id'], (int) $list[0]['handed_to']);
        // The person who asked still sees it.
        $h->assertSame(1, (int) $f['verb']('change.list', $f['editor']['auth'])['changes'][0]['mine']);

        $shown = $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame($id, (int) ($shown['change']['id'] ?? $shown['id'] ?? 0), json_encode(array_keys($shown)));
        $kinds = array_column($f['verb']('site.attention', $f['owner']['auth'])['items'], 'kind');
        $h->assertTrue(in_array('handed', $kinds, true), json_encode($kinds));
        $h->assertFalse(in_array('waiting', $kinds, true), 'A handed change is not also "waiting for you".');

        // A third person cannot see it.
        $h->assertContains('No such change', F::refusal(fn () => $f['verb']('change.show', $f['third']['auth'] + ['change_id' => $id])));
        $h->assertContains('No such change', F::refusal(fn () => $f['verb']('change.hand_over', $f['third']['auth'] + ['change_id' => $id])));

        // Take it back: the owner loses sight of it.
        $back = $f['verb']('change.hand_over', $f['editor']['auth'] + ['change_id' => $id, 'back' => true]);
        $h->assertNull($back['handed_to']);
        $h->assertContains('No such change', F::refusal(fn () => $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id])));

        // Hand over again: the owner can approve it.
        $f['verb']('change.hand_over', $f['editor']['auth'] + ['change_id' => $id]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertContains('Only a change waiting', F::refusal(fn () => $f['verb']('change.hand_over', $f['editor']['auth'] + ['change_id' => $id])));

        // And reject.
        $other = F::waiting($f, $f['editor'], ['wp-content/themes/demo/other.css' => "p { margin: 3px; }\n"]);
        $f['verb']('change.hand_over', $f['editor']['auth'] + ['change_id' => $other]);
        $f['verb']('change.reject', $f['owner']['auth'] + ['change_id' => $other]);
        $h->assertSame('rejected', $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$other])['status']);
    });

    $h->run('HAND OVER: the owner cannot hand a change to themselves, and a handed change queues a notice', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $h->assertContains('You are the owner', F::refusal(fn () => $f['verb']('change.hand_over', $f['owner']['auth'] + ['change_id' => $id])));

        $f['handler']->setNotifyAddress('https://hooks.slack.com/services/T/B/x');
        $other = F::waiting($f, $f['editor'], [$css => "h1 { color: green; }\n"]);
        $f['verb']('change.hand_over', $f['editor']['auth'] + ['change_id' => $other]);
        $texts = array_map(static fn (array $r): string => (string) json_decode((string) $r['body'], true)['text'], $f['db']->select("SELECT body FROM outbox WHERE event = 'change.waiting'"));
        $h->assertTrue(count(array_filter($texts, static fn (string $t): bool => str_contains($t, 'handed you change #' . $other))) === 1, json_encode($texts));
    });

    $h->run('CSRF: every new verb that changes state refuses without the token, and site tools refuse a non-owner', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $conv = (int) $f['db']->selectOne('SELECT conversation_id FROM changes WHERE id = ?', [$id])['conversation_id'];
        $noCsrf = ['token' => $f['owner']['auth']['token']];
        $wrong = ['token' => $f['owner']['auth']['token'], 'csrf' => 'nope'];

        $payloads = [
            'change.schedule' => ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600],
            'change.undo_since' => ['change_id' => $id],
            'change.hand_over' => ['change_id' => $id],
            'change.edit_file' => ['change_id' => $id, 'path' => $css, 'content' => "x\n"],
            'change.from_patch' => ['conversation_id' => $conv, 'patch' => "--- a/x\n+++ b/x\n"],
            'share.create' => ['change_id' => $id],
            'share.revoke' => ['change_id' => $id, 'share_id' => 1],
            'site.watch' => [],
        ];

        foreach ($payloads as $verb => $payload) {
            foreach ([$noCsrf, $wrong] as $auth) {
                $why = F::refusal(fn () => $f['verb']($verb, $auth + $payload));
                $h->assertContains('refused', $why, $verb . ' must need the CSRF token');
            }
        }

        $h->assertSame('proposed', $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status']);
        $h->assertNull($f['db']->selectOne('SELECT publish_at FROM changes WHERE id = ?', [$id])['publish_at']);

        foreach (['site.profile', 'site.watch'] as $verb) {
            $h->assertContains('Only the owner', F::refusal(fn () => $f['verb']($verb, $f['editor']['auth'])), $verb . ' is owner only');
        }

        // site.attention is open to everyone signed in.
        $h->assertTrue(is_array($f['verb']('site.attention', $f['editor']['auth'])['items']));
    });
};
