<?php

declare(strict_types=1);

use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A large request as a list of steps: kept on the server, each step with the state of the one
 * change it made, so publish, reject, undo and "Publish again" need no second bookkeeping.
 */
return static function (Harness $h): void {
    $steps = ['Add the page', 'Link to it from the menu', 'Make the headings larger'];

    // A turn is refused before anything else when Claude Code is not installed, so a test that wants a later
    // answer names the stand-in: the computer that runs the suite may have no Claude Code.
    $installed = static fn (Harness $h): array => ['agent' => ['claude_binary' => $h->fakeClaude()]];

    $setUp = static function (Harness $h, array $overrides = []) use ($steps): array {
        $f = FeatureFixture::make($h, $overrides);
        $conversation = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'work'])['id'];
        $job = $f['client']->call('job.start', $f['owner']['auth'] + [
            'conversation_id' => $conversation, 'title' => 'Summer', 'request' => 'Get the site ready for summer.', 'steps' => $steps,
        ])['job'];

        return [$f, $conversation, $job];
    };

    // A step's change, made the way the turn worker makes one, and tied to the step as turnStart does.
    $make = static function (array $f, int $stepId, string $css): int {
        $change = FeatureFixture::waiting($f, $f['owner'], [FeatureFixture::CSS => $css]);
        $f['db']->execute('UPDATE job_steps SET change_id = ? WHERE id = ?', [$change, $stepId]);

        return $change;
    };
    $jobOf = static fn (array $f, int $conversation): ?array => $f['client']->call('conversation.show', $f['owner']['auth'] + ['conversation_id' => $conversation])['job'];
    $states = static fn (?array $job): array => array_column($job['steps'] ?? [], 'state');

    $h->run('STEPS: A LIST IS KEPT WITH THE CONVERSATION; 2 TO 10 STEPS; ANOTHER PERSON CANNOT SEE OR CHANGE IT', function (Harness $h) use ($setUp, $jobOf, $states, $steps): void {
        [$f, $conversation, $job] = $setUp($h);
        $h->assertSame($steps, array_column($job['steps'], 'title'));
        $h->assertSame(['todo', 'todo', 'todo'], $states($jobOf($f, $conversation)), 'It is read back from the server.');
        $h->assertSame($job['steps'][0]['id'], $job['next']);
        $h->assertTrue($job['ready']);

        $start = static fn (array $who, array $list): string => FeatureFixture::refusal(static fn () => $f['client']->call('job.start', $who['auth'] + [
            'conversation_id' => $conversation, 'title' => 'x', 'request' => 'x', 'steps' => $list,
        ]));
        $h->assertContains('2 to 10 steps', $start($f['owner'], ['Only one', '  ']));
        $h->assertContains('2 to 10 steps', $start($f['owner'], array_fill(0, 11, 'One more')));
        $h->assertTrue($start($f['editor'], ['a', 'b']) !== '', 'Not in another person\'s conversation.');
        $h->assertContains('was not found', FeatureFixture::refusal(static fn () => $f['client']->call('job.update', $f['editor']['auth'] + ['job_id' => $job['id'], 'do' => 'stop'])));
        $h->assertFalse($jobOf($f, $conversation)['stopped']);
        $h->assertContains('stop, go or skip', FeatureFixture::refusal(static fn () => $f['client']->call('job.update', $f['owner']['auth'] + ['job_id' => $job['id'], 'do' => 'drop'])));
    });

    $h->run('STEPS: ONE LEFT OUT BEFORE THE START IS KEPT IN THE LIST AND NEVER MADE; A POSITION THAT IS NOT THERE IS REFUSED', function (Harness $h) use ($setUp, $make, $jobOf, $states, $steps): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $start = static fn (mixed $leftOut): array => $f['client']->call('job.start', $owner + [
            'conversation_id' => $conversation, 'title' => 'Summer', 'request' => 'Get the site ready.', 'steps' => $steps, 'left_out' => $leftOut,
            'known_job' => $jobOf($f, $conversation)['id'],
        ]);
        $refused = static fn (mixed $leftOut): string => FeatureFixture::refusal(static fn () => $start($leftOut));

        foreach ([[4], [0], [-1], ['2'], [1, 9], 'all'] as $wrong) {
            $h->assertContains('not in the list', $refused($wrong), 'Refused, never ignored: ' . json_encode($wrong));
        }

        $h->assertContains('Keep at least one', $refused([1, 2, 3]));
        $h->assertSame($old['id'], $jobOf($f, $conversation)['id'], 'A refused start keeps no list and leaves the one before as it was.');
        $h->assertFalse($jobOf($f, $conversation)['stopped']);

        $job = $start([2])['job'];
        $h->assertSame($steps, array_column($job['steps'], 'title'), 'Every step is in the list, the one left out too.');
        $h->assertSame(['todo', 'skipped', 'todo'], $states($jobOf($f, $conversation)));
        $h->assertSame($job['steps'][0]['id'], $job['next']);
        $h->assertContains('left out', FeatureFixture::refusalOf(
            static fn () => $f['call']('stepOfTurn', [$conversation, ['step_id' => $job['steps'][1]['id']]])
        ), 'No turn starts for a step that was left out.');

        $f['client']->call('change.approve', $owner + ['change_id' => $make($f, $job['steps'][0]['id'], "h1 { color: teal; }\n")]);
        $now = $jobOf($f, $conversation);
        $h->assertSame(['live', 'skipped', 'todo'], $states($now));
        $h->assertSame([$job['steps'][2]['id'], true], [$now['next'], $now['ready']], 'The next one is the third.');

        $h->assertSame($start([1])['job']['steps'][1]['id'], $jobOf($f, $conversation)['next'], 'The first left out: it starts with the second.');
    });

    $h->run('STEPS: STOP WHILE A STEP IS EDITED LEAVES NO HALF-MADE DRAFT; A FINISHED ONE STAYS', function (Harness $h) use ($setUp, $make, $jobOf, $states): void {
        [$f, $conversation, $job] = $setUp($h);
        $owner = $f['owner']['auth'];
        $change = $make($f, $job['steps'][0]['id'], "h1 { color: teal; }\n");
        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id) VALUES (?, 'edit', 'x', 'interrupted', '', 0, '', ?)",
            [$conversation, $job['steps'][0]['id']]
        );
        $turn = $f['db']->lastInsertId();
        $f['db']->execute("UPDATE turns SET status = 'running' WHERE id = ?", [$turn]);
        $h->assertFalse($f['call']('dropStoppedStep', [$turn, $change, false]), 'The list goes on: an edit that failed by itself is handled as before.');

        $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'stop']);
        $f['db']->execute("UPDATE turns SET status = 'running' WHERE id = ?", [$turn]);
        $h->assertFalse($f['call']('dropStoppedStep', [$turn, $change, true]), 'Finished before the Stop reached it: a draft like any other.');
        $h->assertTrue($f['call']('dropStoppedStep', [$turn, $change, false]));
        $f['db']->execute("UPDATE turns SET status = 'interrupted' WHERE id = ?", [$turn]);
        $h->assertSame(['todo', 'todo', 'todo'], $states($jobOf($f, $conversation)));
        $h->assertSame('refused', $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$change])['status']);

        $now = $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'go'])['job'];
        $h->assertSame($job['steps'][0]['id'], $now['next'], 'Carry on makes the same step again, whole.');
    });

    $h->run('STEPS: STOP FROM ANOTHER CONVERSATION, WHICH DOES NOT STOP THE LIST, LEAVES NO HALF-MADE DRAFT EITHER', function (Harness $h) use ($setUp, $make, $jobOf, $states): void {
        [$f, $conversation, $job] = $setUp($h);
        $change = $make($f, $job['steps'][0]['id'], "h1 { color: teal; }\n");
        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id) VALUES (?, 'edit', 'x', 'interrupted', '', 0, '', ?)",
            [$conversation, $job['steps'][0]['id']]
        );
        $h->assertTrue($f['call']('dropStoppedStep', [$f['db']->lastInsertId(), $change, false]), 'The turn was stopped, the list was not.');
        $h->assertSame(['todo', 'todo', 'todo'], $states($jobOf($f, $conversation)), 'Half a step is not a draft.');
    });

    $h->run('STEPS: A SECOND TAB CANNOT START THE SAME PLAN WHILE A STEP IS BEING MADE', function (Harness $h) use ($setUp, $jobOf, $steps): void {
        [$f, $conversation, $job] = $setUp($h);
        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id) VALUES (?, 'plan', 'x', 'running', '', 0, '', ?)",
            [$conversation, $job['steps'][0]['id']]
        );
        $start = static fn (): array => $f['client']->call('job.start', $f['owner']['auth'] + [
            'conversation_id' => $conversation, 'title' => 'Summer', 'request' => 'x', 'steps' => $steps, 'known_job' => $job['id'],
        ]);
        $h->assertContains('is running', FeatureFixture::refusal($start));
        $h->assertSame([$job['id'], false], [$jobOf($f, $conversation)['id'], $jobOf($f, $conversation)['stopped']], 'The list that is being made is left as it was.');
        $f['db']->execute("UPDATE turns SET status = 'complete'");
        $h->assertTrue($start()['job']['id'] > $job['id']);
    });

    $h->run('STEPS: A SECOND TAB CANNOT REPLACE A LIST IT DOES NOT KNOW OF, BEFORE ITS FIRST STEP HAS BEGUN', function (Harness $h) use ($setUp, $jobOf, $steps): void {
        [$f, $conversation, $job] = $setUp($h);
        $start = static fn (array $known): array => $f['client']->call('job.start', $f['owner']['auth'] + $known + [
            'conversation_id' => $conversation, 'title' => 'Summer', 'request' => 'x', 'steps' => $steps,
        ]);

        foreach ([[], ['known_job' => 0], ['known_job' => $job['id'] + 7]] as $known) {
            $h->assertContains('Another list of steps', FeatureFixture::refusal(static fn (): array => $start($known)));
            $h->assertSame([$job['id'], false], [$jobOf($f, $conversation)['id'], $jobOf($f, $conversation)['stopped']], 'The list of the first tab is left as it was.');
        }

        // The tab that shows the list may put another in its place.
        $next = $start(['known_job' => $job['id']])['job'];
        $h->assertTrue($next['id'] > $job['id']);
        // A list that was stopped is in nobody's way.
        $f['client']->call('job.update', $f['owner']['auth'] + ['job_id' => $next['id'], 'do' => 'stop']);
        $h->assertTrue($start([])['job']['id'] > $next['id']);
    });

    $h->run('STEPS: A REQUEST THAT BEGINS IN ANOTHER TAB WHILE START IS ON ITS WAY KEEPS ITS LIST', function (Harness $h) use ($setUp, $jobOf, $steps): void {
        [$f, $conversation, $job] = $setUp($h);
        // The other tab's request appears at the first write of Start, after anything read before it.
        $f['db']->execute(
            "CREATE TRIGGER other_tab AFTER UPDATE OF stopped_at ON jobs BEGIN
             INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id)
             VALUES (NEW.conversation_id, 'plan', 'x', 'queued', '', 0, '', NULL); END"
        );
        $h->assertContains('is running', FeatureFixture::refusal(static fn (): array => $f['client']->call('job.start', $f['owner']['auth'] + [
            'conversation_id' => $conversation, 'title' => 'Summer', 'request' => 'x', 'steps' => $steps, 'known_job' => $job['id'],
        ])));
        $f['db']->execute('DROP TRIGGER other_tab');
        $h->assertSame([$job['id'], false], [$jobOf($f, $conversation)['id'], $jobOf($f, $conversation)['stopped']], 'Nothing of the second start is kept.');
    });

    $h->run('STEPS: A BLANK STEP IN A REQUEST DOES NOT MOVE THE POSITION THAT IS LEFT OUT', function (Harness $h) use ($setUp): void {
        [$f, $conversation, $job] = $setUp($h);
        $auth = $f['owner']['auth'];
        $f['db']->execute('UPDATE install SET claimed_at = 1');
        $answer = (new Kernel($f['app']->config(), $f['client']))->handle(new Request(
            'POST',
            '/api/jobs',
            [],
            ['cookie' => 'wgl_session=' . $auth['token'], 'x-wgl-csrf' => $auth['csrf'], 'content-type' => 'application/json'],
            '',
            ['conversation_id' => $conversation, 'title' => 'x', 'request' => 'x', 'steps' => ['A', '', 'B', 'C'], 'left_out' => [3], 'known_job' => $job['id']],
            '203.0.113.9'
        ));
        $h->assertSame(200, $answer->status, $answer->body);
        $made = array_column(json_decode($answer->body, true)['job']['steps'], 'state', 'title');
        $h->assertSame(['A' => 'todo', 'B' => 'skipped', 'C' => 'todo'], $made, 'The third as it was sent is B.');
    });

    $h->run('PLAN: WHAT THE OWNER LEFT OUT STAYS LEFT OUT WHEN THE CONVERSATION IS READ AGAIN, SO TRY AGAIN DOES NOT MAKE IT', function (Harness $h) use ($setUp): void {
        [$f, $conversation] = $setUp($h);
        $agreed = "Make it warmer.\n\nThe owner left these files out of the plan; do not change them: theme.json, inc/a.php."
            . "\n\nCHANGES:\n- A new heading\n\nThe owner unticked these parts of the plan; do not make them: Terracotta buttons.";
        $f['db']->execute("INSERT INTO changes (conversation_id, summary, plan, title, status, created_at) VALUES (?, '', ?, 'Warm', 'refused', 1)", [$conversation, $agreed]);
        $shown = $f['client']->call('conversation.show', $f['owner']['auth'] + ['conversation_id' => $conversation])['changes'][0];
        $h->assertSame($agreed, $shown['agreed']['plan'] ?? null, 'The plan as it was agreed to, not as the AI first wrote it.');
        $h->assertSame(['theme.json', 'inc/a.php'], $shown['agreed']['left_files'] ?? null);

        // As the drawer writes them now: a list, so a name with a comma and a space stays whole.
        $f['db']->execute('UPDATE changes SET plan = ?', ["Make it warmer.\n\nThe owner left these files out of the plan; do not change them: [\"a, b.css\",\"inc/a.php\"].\n\nCHANGES:\n- A new heading"]);
        $shown = $f['client']->call('conversation.show', $f['owner']['auth'] + ['conversation_id' => $conversation])['changes'][0];
        $h->assertSame(['a, b.css', 'inc/a.php'], $shown['agreed']['left_files'] ?? null);

        $f['db']->execute("UPDATE changes SET plan = 'Make it warmer.'");
        $shown = $f['client']->call('conversation.show', $f['owner']['auth'] + ['conversation_id' => $conversation])['changes'][0];
        $h->assertSame([], $shown['agreed']['left_files'] ?? null);
    });

    $h->run('STEPS: ONE AT A TIME; A STEP FOLLOWS ITS CHANGE THROUGH REVIEW, PUBLISH, UNDO AND PUBLISH AGAIN', function (Harness $h) use ($setUp, $make, $jobOf, $states): void {
        [$f, $conversation, $job] = $setUp($h);
        $owner = $f['owner']['auth'];
        $first = $make($f, $job['steps'][0]['id'], "h1 { color: teal; }\n");
        $now = $jobOf($f, $conversation);
        $h->assertSame(['review', 'todo', 'todo'], $states($now));
        $h->assertSame(0, $now['next'], 'Nothing starts while a step waits for review.');

        $f['client']->call('change.approve', $owner + ['change_id' => $first]);
        $now = $jobOf($f, $conversation);
        $h->assertSame(['live', 'todo', 'todo'], $states($now));
        $h->assertSame([$job['steps'][1]['id'], true], [$now['next'], $now['ready']]);

        $second = $make($f, $job['steps'][1]['id'], "h1 { color: teal; }\nh2 { color: red; }\n");
        $f['client']->call('change.approve', $owner + ['change_id' => $second]);
        $undo = $f['client']->call('change.revert', $owner + ['change_id' => $second]);
        $now = $jobOf($f, $conversation);
        $h->assertSame(['live', 'undone', 'todo'], $states($now), 'Only its own step is undone.');
        $h->assertFalse($now['ready'], 'The next step does not start by itself after an Undo.');
        $h->assertSame("h1 { color: teal; }\n", (string) file_get_contents($f['site'] . '/' . FeatureFixture::CSS));

        $row = $f['db']->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$second]);
        $f['client']->call('change.revert', $owner + ['change_id' => (int) $row['reverted_by']]);
        $now = $jobOf($f, $conversation);
        $h->assertSame(['live', 'live', 'todo'], $states($now), 'Publish again.');
        $f['client']->call('change.revert', $owner + ['change_id' => $now['steps'][1]['change_id']]);
        $h->assertSame(['live', 'undone', 'todo'], $states($jobOf($f, $conversation)), 'The step names the change that is live, so its Undo works again.');
        $h->assertTrue(is_array($undo));
    });

    $h->run('STEPS: REJECTED, LEFT OUT, STOPPED AND CARRIED ON', function (Harness $h) use ($setUp, $make, $jobOf, $states): void {
        [$f, $conversation, $job] = $setUp($h);
        $owner = $f['owner']['auth'];
        $f['client']->call('change.reject', $owner + ['change_id' => $make($f, $job['steps'][0]['id'], "h1 { color: teal; }\n")]);
        $now = $jobOf($f, $conversation);
        $h->assertSame(['rejected', 'todo', 'todo'], $states($now));
        $h->assertSame([$job['steps'][1]['id'], false], [$now['next'], $now['ready']], 'Offered, not started.');

        $now = $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'skip', 'step_id' => $job['steps'][1]['id']])['job'];
        $h->assertSame(['rejected', 'skipped', 'todo'], $states($now));

        $now = $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'stop'])['job'];
        $h->assertSame([true, 0], [$now['stopped'], $now['next']]);
        $turn = static fn (int $step): string => FeatureFixture::refusalOf(static fn () => $f['call']('stepOfTurn', [$conversation, ['step_id' => $step]]));
        $h->assertContains('was stopped', $turn($job['steps'][2]['id']), 'No turn starts for a stopped list.');
        $h->assertContains('step was not found', $turn(999));

        $now = $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'go'])['job'];
        $h->assertSame([false, $job['steps'][2]['id']], [$now['stopped'], $now['next']]);
        $h->assertSame('', $turn($job['steps'][2]['id']));

        // A step that waits, or is live, is neither left out nor made a second time.
        $third = $make($f, $job['steps'][2]['id'], "h1 { color: teal; }\n");
        $skip = static fn (): string => FeatureFixture::refusal(static fn () => $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'skip', 'step_id' => $job['steps'][2]['id']]));
        $h->assertContains('waiting for review', $skip());
        $h->assertContains('waiting for review', $turn($job['steps'][2]['id']));
        $h->assertContains('waiting for review', $turn($job['steps'][0]['id']), 'Nor another step meanwhile.');
        $f['client']->call('change.approve', $owner + ['change_id' => $third]);
        $h->assertContains('on your site already', $skip());
        $h->assertContains('on your site already', $turn($job['steps'][2]['id']));

        // A newer list takes the place of this one for good.
        $f['client']->call('job.start', $owner + ['conversation_id' => $conversation, 'title' => 'Next', 'request' => 'x', 'steps' => ['a', 'b'], 'known_job' => $job['id']]);
        $h->assertContains('newer list', FeatureFixture::refusal(static fn () => $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'go'])));
    });

    // Five steps that do not build on one another; the first two are made, and then Stop.
    $stoppedAtTwo = static function (Harness $h) use ($make): array {
        $f = FeatureFixture::make($h);
        $owner = $f['owner']['auth'];
        $conversation = (int) $f['client']->call('conversation.create', $owner + ['title' => 'work'])['id'];
        $job = $f['client']->call('job.start', $owner + [
            'conversation_id' => $conversation, 'title' => 'Search', 'request' => 'x', 'steps' => ['a', 'b', 'c', 'd', 'e'], 'after' => [0, 0, 0, 0, 0],
        ])['job'];
        $ids = array_column($job['steps'], 'id');
        $drafts = [$make($f, $ids[0], "h1 { color: teal; }\n"), $make($f, $ids[1], "h1 { color: olive; }\n")];
        $do = static fn (string $what): array => $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => $what])['job'];

        return [$f, $conversation, $job, $ids, $drafts, $do];
    };

    $h->run('STEPS: STOPPED AT 2 OF 5, CARRY ON MAKES 3, 4 AND 5 AND NEVER 1 OR 2, HOWEVER OFTEN IT IS STOPPED', function (Harness $h) use ($stoppedAtTwo, $make, $jobOf, $states): void {
        [$f, $conversation, $job, $ids, $drafts, $do] = $stoppedAtTwo($h);
        $now = $do('stop');
        $h->assertSame([true, 0, 3], [$now['stopped'], $now['next'], $now['from']], 'Nothing starts by itself, and the list says where Carry on begins.');
        $h->assertSame(['review', 'review', 'todo', 'todo', 'todo'], $states($now), 'The drafts that were made are kept.');
        $h->assertSame($now, $jobOf($f, $conversation), 'Any browser reads the same.');

        $made = [];

        foreach ([2, 3, 4] as $at) {
            $now = $do('go');
            $h->assertSame([false, 0], [$now['stopped'], $now['from']], 'A list at work has nothing to carry on.');
            $made[] = array_search($now['next'], $ids, true) + 1;
            $make($f, $now['next'], 'p { margin: ' . $at . "px; }\n");
            $now = $do('stop');
            $h->assertSame($at < 4 ? $at + 2 : 0, $now['from']);
        }

        $h->assertSame([3, 4, 5], $made);
        $h->assertSame(0, $do('go')['next'], 'Every step has its draft: nothing is left to make.');
        $h->assertSame($drafts, array_slice(array_column($jobOf($f, $conversation)['steps'], 'change_id'), 0, 2), 'The first two are the same drafts still.');
    });

    $h->run('STEPS: A STEP THAT IS PUBLISHED, DISCARDED, UNDONE OR LEFT OUT WHILE THE LIST IS STOPPED IS NOT MADE AGAIN BY CARRY ON', function (Harness $h) use ($stoppedAtTwo, $states): void {
        [$f, , $job, $ids, $drafts, $do] = $stoppedAtTwo($h);
        $owner = $f['owner']['auth'];
        $do('stop');
        $f['client']->call('change.approve', $owner + ['change_id' => $drafts[0]]);
        $f['client']->call('change.reject', $owner + ['change_id' => $drafts[1]]);
        $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'skip', 'step_id' => $ids[2]]);
        $now = $do('stop');
        $h->assertSame([['live', 'rejected', 'skipped', 'todo', 'todo'], 4], [$states($now), $now['from']]);
        $now = $do('go');
        $h->assertSame([['live', 'rejected', 'skipped', 'todo', 'todo'], $ids[3]], [$states($now), $now['next']], 'Published stays published.');

        $do('stop');
        $f['client']->call('change.revert', $owner + ['change_id' => $drafts[0]]);
        $now = $do('stop');
        $h->assertSame(['undone', 4], [$states($now)[0], $now['from']], 'An Undo does not put its step back in the list.');
    });

    $h->run('STEPS: WHERE CARRY ON BEGINS IS NOT SAID WHILE NO STEP CAN BE MADE', function (Harness $h) use ($setUp, $make): void {
        [$f, , $job] = $setUp($h);
        $owner = $f['owner']['auth'];
        $draft = $make($f, $job['steps'][0]['id'], "h1 { color: teal; }\n");
        $stop = static fn (): array => $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'stop'])['job'];
        $h->assertSame(0, $stop()['from'], 'Steps 2 and 3 need the draft that waits.');
        $f['client']->call('change.approve', $owner + ['change_id' => $draft]);
        $h->assertSame(2, $stop()['from']);
    });

    $h->run('STEPS: ONLY THE PERSON WHOSE LIST IT IS CARRIES IT ON, AND ONLY THAT PERSON IS BROUGHT BACK TO IT', function (Harness $h) use ($stoppedAtTwo, $make): void {
        [$f, $conversation, $job, $ids, , $do] = $stoppedAtTwo($h);
        $back = static fn (string $who): int => $f['client']->call('conversation.list', $f[$who]['auth'])['carry_on'];
        // The drafts of this test were made in chats of their own: the list is what was used last.
        $used = static fn (int $id, int $at): bool => $f['db']->execute('UPDATE conversations SET updated_at = updated_at + ? WHERE id = ?', [$at, $id]) !== null;
        $used($conversation, 100);
        $do('stop');
        $h->assertContains('was not found', FeatureFixture::refusal(static fn () => $f['client']->call('job.update', $f['editor']['auth'] + ['job_id' => $job['id'], 'do' => 'go'])));
        $h->assertSame([$conversation, 0], [$back('owner'), $back('editor')]);

        // Closed in the middle without Stop: the same. While a step is being made there is nothing to carry on.
        $do('go');
        $h->assertSame($conversation, $back('owner'));
        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id) VALUES (?, 'plan', 'x', 'running', '', 0, '', ?)",
            [$conversation, $ids[2]]
        );
        $h->assertSame(0, $back('owner'));
        $f['db']->execute("UPDATE turns SET status = 'interrupted'");
        $h->assertSame($conversation, $back('owner'));

        // The last thing this person did, or nothing: a list from before that is in History.
        $f['db']->execute('UPDATE conversations SET archived_at = 1 WHERE id = ?', [$conversation]);
        $h->assertSame(0, $back('owner'), 'Put away by the person.');
        $f['db']->execute('UPDATE conversations SET archived_at = NULL WHERE id = ?', [$conversation]);
        $newer = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'something else'])['id'];
        $used($newer, 200);
        $h->assertSame(0, $back('owner'));
        $f['db']->execute('DELETE FROM conversations WHERE id = ?', [$newer]);

        foreach ([2, 3, 4] as $at) {
            $make($f, $ids[$at], 'p { margin: ' . $at . "px; }\n");
        }

        $h->assertSame([$conversation, 0], [$back('owner'), $back('editor')], 'Every step is made, and their drafts wait: that list is what the person comes back to.');

        // Decided on, one by one: published, or discarded. The last draft that waits still brings the person back.
        $drafts = array_column($f['db']->select("SELECT s.change_id FROM job_steps s JOIN changes c ON c.id = s.change_id WHERE s.job_id = ? AND c.status = 'proposed' ORDER BY s.position", [$job['id']]), 'change_id');
        $h->assertTrue(count($drafts) >= 3);

        foreach ($drafts as $at => $draft) {
            $h->assertSame($conversation, $back('owner'), 'A draft of the list still waits.');
            $at === 0 ? $f['db']->execute("UPDATE changes SET status = 'applied' WHERE id = ?", [$draft])
                : $f['client']->call('change.reject', $f['owner']['auth'] + ['change_id' => (int) $draft]);
            $used($conversation, 300);
        }

        $h->assertSame(0, $back('owner'), 'Every step is published, discarded or left out: nothing waits.');
    });

    // A list whose steps say which one they need, in place of the chain setUp() starts.
    $free = static function (array $f, int $conversation, array $old, array $steps, array $after, array $leftOut = []): array {
        return $f['client']->call('job.start', $f['owner']['auth'] + [
            'conversation_id' => $conversation, 'title' => 'Free', 'request' => 'x', 'steps' => $steps, 'after' => $after, 'left_out' => $leftOut, 'known_job' => $old['id'],
        ])['job'];
    };
    $turnOf = static function (array $f, int $conversation, int $step, string $status, string $phase = 'plan', int $at = 0): void {
        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id) VALUES (?, ?, 'x', ?, '', ?, '', ?)",
            [$conversation, $phase, $status, $at, $step]
        );
    };

    $h->run('STEPS: A LIST THAT ENDED, FAILED OR WAS DISCARDED BRINGS NOBODY BACK TO IT', function (Harness $h) use ($setUp, $free, $make, $turnOf): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $back = static function () use ($f, $conversation, $owner): int {
            // The chat of the list is the one used last.
            $f['db']->execute('UPDATE conversations SET updated_at = (SELECT MAX(updated_at) FROM conversations) + 1 WHERE id = ?', [$conversation]);

            return $f['client']->call('conversation.list', $owner)['carry_on'];
        };
        $h->assertSame($conversation, $back(), 'Closed before its first step: left in the middle.');

        // It ended: the last step found nothing to change, or was left out.
        $job = $free($f, $conversation, $old, ['A', 'B', 'C'], [0, 0, 0], [3]);
        $draft = $make($f, $job['steps'][0]['id'], "h1 { color: teal; }\n");
        $turnOf($f, $conversation, $job['steps'][1]['id'], 'complete', 'plan', 5);
        $h->assertSame($conversation, $back(), 'Its draft waits.');
        $f['client']->call('change.reject', $owner + ['change_id' => $draft]);
        $h->assertSame(0, $back(), 'Nothing waits, and nothing is left that Carry on would make.');

        // The AI failed: that is said in the chat, and only a person tries again.
        $job = $free($f, $conversation, $job, ['A', 'B'], [0, 0]);
        $turnOf($f, $conversation, $job['steps'][0]['id'], 'failed', 'plan', 6);
        $h->assertSame(0, $back());

        // The draft the others build on was discarded.
        $job = $free($f, $conversation, $job, ['A', 'B', 'C'], [0, 1, 1]);
        $draft = $make($f, $job['steps'][0]['id'], "h1 { color: olive; }\n");
        $h->assertSame($conversation, $back(), 'A draft of the list waits.');
        $f['client']->call('change.reject', $owner + ['change_id' => $draft]);
        $h->assertSame(0, $back());

        // The same list, stopped by the person: that one is there again.
        $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'stop']);
        $h->assertSame($conversation, $back());
    });

    $h->run('STEPS: A PLAN THAT FINISHED AFTER THE BROWSER WAS CLOSED BRINGS THE PERSON BACK, ALSO WHEN NO OTHER STEP CAN START', function (Harness $h) use ($setUp, $free, $make, $turnOf, $jobOf): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $back = static function () use ($f, $conversation, $owner): int {
            $f['db']->execute('UPDATE conversations SET updated_at = (SELECT MAX(updated_at) FROM conversations) + 1 WHERE id = ?', [$conversation]);

            return $f['client']->call('conversation.list', $owner)['carry_on'];
        };
        $file = $f['app']->config()->requireString('data_dir') . '/held-plan.jsonl';
        // What the AI answered in the last turn, read back from its transcript as every reply is.
        $said = static function (string $words) use ($f, $file): void {
            file_put_contents($file, json_encode(['kind' => 'claude', 'at' => 'x', 'event' => ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $words]]]]]) . "\n");
            $f['db']->execute('UPDATE turns SET stream_path = ? WHERE id = (SELECT MAX(id) FROM turns)', [$file]);
        };
        $plan = "TITLE: Teal\n\nPLAN: The headings become teal.\n\nFILES:\n" . FeatureFixture::CSS;

        // Each step needs the one before: nothing else can start, so the list is not "ready".
        $job = $free($f, $conversation, $old, ['A', 'B', 'C'], [0, 1, 2]);
        $ids = array_column($job['steps'], 'id');
        $turnOf($f, $conversation, $ids[0], 'complete', 'plan', 5);
        $said($plan);
        $now = $jobOf($f, $conversation);
        $h->assertSame([$ids[0], false], [$now['next'], $now['ready']]);
        $h->assertSame($conversation, $back(), 'The plan of step 1 waits to be made.');

        $css = FeatureFixture::CSS;
        $cms = $f['app']->adapter()->id();

        // A file of the site, or a page in the words the plan names pages with.
        foreach (
            ["FILES:\n\n- `{$css}`\n", 'FILES: ' . $css, "FILES: `{$css}`", "FILES: {$css}\nassets/print.css", "FILES:\nassets/print.css\n{$css}",
            "FILES: {$cms}:page/5/content", "FILES:\n- `{$cms}:product/58/title`", "FILES:\n{$cms}:post/7", "FILES:\n{$cms}:new/page/opening-hours"] as $files
        ) {
            $said("PLAN: Teal.\n" . $files);
            $h->assertSame($conversation, $back(), 'However the files are listed.');
        }

        // Words after FILES: on its own line are read as the lines below it are: a sentence is no file.
        foreach (
            ['', 'Nothing has to change: the headings are teal.', "PLAN: Nothing to do.\n\nFILES:\n", "PLAN: Nothing to do.\n\nFILES:\nNo file has to change.",
            "PLAN: Nothing to do.\n\nFILES: No file has to change.", "PLAN: Nothing to do.\nFILES: No file has to change.\n", "PLAN: Teal.\nFILES: the stylesheet and the header", 'Which files: all of them?',
            // One word, or a name, that is no file of the site; a folder; a way out of the site's folder.
            'FILES: None', 'FILES: none.', "FILES:\nNone", "FILES:\n- none.", 'FILES: a.css, b.css', "FILES:\na.css\nb.css", 'FILES: ' . dirname($css), 'FILES: .',
            'FILES: ../../../../../../../../../../../../../../../../' . ltrim((string) preg_replace('~^[A-Za-z]:~', '', str_replace('\\', '/', __FILE__)), '/'),
            "FILES:\n" . str_replace('\\', '/', __FILE__), "FILES: a\0b.css", "FILES:\nNo file has to change.\n" . $css, "PLAN: Nothing to do.\nFILES: No file has to change.\n" . $css, "FILES: {$cms}:page/none/content", 'FILES: page/5/content'] as $none
        ) {
            $said($none);
            $h->assertSame(0, $back(), 'Nothing to make: ' . $none);
        }

        $said($plan);

        foreach (['failed', 'limit_reached'] as $ended) {
            $f['db']->execute('UPDATE turns SET status = ? WHERE id = (SELECT MAX(id) FROM turns)', [$ended]);
            $h->assertSame(0, $back(), 'A plan that ended ' . $ended . '.');
        }

        // The plan was acted on, and that came to nothing: said in the chat, and the person tries again.
        $f['db']->execute("UPDATE turns SET status = 'complete' WHERE id = (SELECT MAX(id) FROM turns)");
        $turnOf($f, $conversation, $ids[0], 'complete', 'edit', 6);
        $h->assertSame(0, $back());

        // The last step of all, once the ones before it are live; not after one of them was undone.
        $live = [];

        foreach ([0, 1] as $at) {
            $live[$at] = $make($f, $ids[$at], 'h1 { margin: ' . $at . "px; }\n");
            $h->assertSame($conversation, $back(), 'Its draft waits.');
            $f['client']->call('change.approve', $owner + ['change_id' => $live[$at]]);
        }

        $turnOf($f, $conversation, $ids[2], 'complete', 'plan', $f['clock']->now() + 5);
        $said($plan);
        $h->assertSame($conversation, $back(), 'The plan of the last step waits to be made.');
        $f['client']->call('change.revert', $owner + ['change_id' => $live[1]]);
        $h->assertSame(0, $back(), 'What it builds on is gone.');
    });

    $h->run('DRAFTS: STEPS THAT DO NOT NEED ONE ANOTHER ARE MADE WHILE OTHER DRAFTS WAIT; ONE LEFT OUT IS NOT', function (Harness $h) use ($setUp, $free, $make, $jobOf, $states): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $job = $free($f, $conversation, $old, ['A', 'B', 'C', 'D', 'E'], [0, 0, 0, 0, 0], [4]);
        $ids = array_column($job['steps'], 'id');
        $turn = static fn (int $step): string => FeatureFixture::refusalOf(static fn () => $f['call']('stepOfTurn', [$conversation, ['step_id' => $step]]));

        foreach ([[0, 1], [1, 2], [2, 4]] as [$made, $next]) {
            $h->assertSame('', $turn($ids[$made]));
            $change[$made] = $make($f, $ids[$made], "h1 { color: teal; }\n");
            $now = $jobOf($f, $conversation);
            $h->assertSame([$ids[$next], true], [$now['next'], $now['ready']], 'A draft waits and the next step is ready.');
        }

        $change[4] = $make($f, $ids[4], "h1 { color: red; }\n");
        $now = $jobOf($f, $conversation);
        $h->assertSame(['review', 'review', 'review', 'skipped', 'review'], $states($now));
        $h->assertSame([0, false], [$now['next'], $now['ready']], 'Four drafts, and the one left out is not made.');
        $h->assertContains('left out', $turn($ids[3]));

        $f['client']->call('change.approve', $owner + ['change_id' => $change[0]]);
        $f['client']->call('change.reject', $owner + ['change_id' => $change[1]]);
        $f['client']->call('change.revert', $owner + ['change_id' => $change[0]]);
        $h->assertSame(['undone', 'rejected', 'review', 'skipped', 'review'], $states($jobOf($f, $conversation)), 'Each draft has its own publish, discard and undo.');
    });

    $h->run('DRAFTS: A STEP WAITS FOR THE ONE IT NEEDS, UNTIL THAT ONE IS PUBLISHED OR LEFT OUT', function (Harness $h) use ($setUp, $free, $make, $jobOf): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $job = $free($f, $conversation, $old, ['Base', 'Needs the base', 'Free', 'Needs the second'], [0, 1, 0, 2]);
        $ids = array_column($job['steps'], 'id');
        $turn = static fn (int $step): string => FeatureFixture::refusalOf(static fn () => $f['call']('stepOfTurn', [$conversation, ['step_id' => $step]]));
        $next = static function () use ($f, $conversation, $jobOf): array {
            $now = $jobOf($f, $conversation);

            return [$now['next'], $now['ready']];
        };
        $h->assertContains('needs step 1', $turn($ids[1]), 'Nothing is made on a step that is not there.');
        $base = $make($f, $ids[0], "h1 { color: teal; }\n");
        $h->assertSame([$ids[2], true], $next(), 'The free one goes before the one that waits.');
        $h->assertContains('waiting for review', $turn($ids[1]));
        $make($f, $ids[2], "h2 { color: red; }\n");
        $h->assertSame([0, false], $next());

        $f['client']->call('change.reject', $owner + ['change_id' => $base]);
        $h->assertSame([$ids[1], false], $next(), 'Discarded: offered, never started by itself.');
        $f['client']->call('change.approve', $owner + ['change_id' => $make($f, $ids[0], "h1 { color: teal; }\n")]);
        $h->assertSame([$ids[1], true], $next());
        $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'skip', 'step_id' => $ids[1]]);
        $h->assertSame([$ids[3], true], $next(), 'Left out on purpose: the one after it goes on.');
    });

    $h->run('DRAFTS: A STEP THE AI ANSWERED WITH A QUESTION IS NOT ASKED AGAIN BY ITSELF; A STOPPED ONE IS; A FAILURE STOPS THE LIST', function (Harness $h) use ($setUp, $free, $jobOf, $turnOf): void {
        [$f, $conversation, $old] = $setUp($h);
        $ids = array_column($free($f, $conversation, $old, ['A', 'B', 'C'], [0, 0, 0])['steps'], 'id');
        $next = static function () use ($f, $conversation, $jobOf): array {
            $now = $jobOf($f, $conversation);

            return [$now['next'], $now['ready']];
        };
        $turnOf($f, $conversation, $ids[0], 'interrupted');
        $h->assertSame([$ids[0], true], $next(), 'Stopped, and carried on: the same step, whole.');
        $turnOf($f, $conversation, $ids[0], 'complete');
        $h->assertSame([$ids[1], true], $next(), 'The next one, not the same one again.');
        $turnOf($f, $conversation, $ids[1], 'complete');
        $turnOf($f, $conversation, $ids[2], 'complete');
        $h->assertSame([$ids[0], false], $next(), 'Every one was asked once: only a person asks again.');

        $f['db']->execute('DELETE FROM turns');
        $turnOf($f, $conversation, $ids[0], 'limit_reached');
        $h->assertSame([$ids[0], false], $next(), 'The limit was reached: no other step is tried after it.');
    });

    $h->run('DRAFTS: TWO STEPS THAT CHANGE ONE FILE: THE SECOND IS HELD, WITH THE REASON, AND MADE ONCE THE FIRST IS DECIDED', function (Harness $h) use ($setUp, $free, $make, $jobOf, $turnOf): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $ids = array_column($free($f, $conversation, $old, ['A', 'B', 'C'], [0, 0, 0])['steps'], 'id');
        $first = $make($f, $ids[0], "h1 { color: teal; }\n");
        $turnOf($f, $conversation, $ids[1], 'complete');
        $count = static fn (): int => (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];
        $before = $count();
        $edit = static fn (string $file): string => FeatureFixture::refusalOf(static fn () => $f['call']('prepareStage', [$conversation, ['step_id' => $ids[1], 'files' => [$file], 'plan' => 'x', 'prompt' => 'x']]));
        $h->assertContains('same file as step 1. Publish or discard that one first.', $edit('./' . FeatureFixture::CSS), 'However the file is written.');
        $h->assertSame($before, $count(), 'Nothing is left behind by the refusal.');
        $now = $jobOf($f, $conversation);
        $h->assertSame([1, $ids[2], true], [$now['steps'][1]['after'], $now['next'], $now['ready']], 'It needs step 1 now, and the third goes on.');

        $f['client']->call('job.update', $owner + ['job_id' => $now['id'], 'do' => 'skip', 'step_id' => $ids[2]]);
        $f['client']->call('change.approve', $owner + ['change_id' => $first]);
        $now = $jobOf($f, $conversation);
        $h->assertSame([$ids[1], true], [$now['next'], $now['ready']], 'Published: the held step is made, although it was planned before.');
        $h->assertSame('', $edit(FeatureFixture::CSS), 'And its copy starts from the file as it is now.');
    });

    // A draft of a step on a file of its own, so an Undo of one never stands in the way of another.
    $draftOf = static function (array $f, int $stepId, string $file, string $words): int {
        $change = FeatureFixture::waiting($f, $f['owner'], [$file => $words]);
        $f['db']->execute('UPDATE job_steps SET change_id = ? WHERE id = ?', [$change, $stepId]);

        return $change;
    };

    $h->run('DRAFTS: A STEP HELD BY A DRAFT OF THE SAME FILE STILL NEEDS THE STEP IT NEEDED BEFORE', function (Harness $h) use ($setUp, $free, $draftOf, $jobOf, $turnOf): void {
        $other = 'wp-content/themes/demo/other.css';

        // Step 2 needs step 1. In the second list step 3, whose file it shares, needs step 1 as well.
        foreach ([[[0, 1, 0], 1], [[0, 1, 1], 3]] as [$after, $held]) {
            [$f, $conversation, $old] = $setUp($h);
            $owner = $f['owner']['auth'];
            $ids = array_column($free($f, $conversation, $old, ['Base', 'Needs the base', 'Shares a file'], $after)['steps'], 'id');
            $next = static function () use ($f, $conversation, $jobOf): array {
                $now = $jobOf($f, $conversation);

                return [$now['next'], $now['ready']];
            };
            $base = $draftOf($f, $ids[0], $other, "p { margin: 1px; }\n");
            $f['client']->call('change.approve', $owner + ['change_id' => $base]);
            $third = $draftOf($f, $ids[2], FeatureFixture::CSS, "h1 { color: teal; }\n");
            $turnOf($f, $conversation, $ids[1], 'complete');
            $h->assertContains('same file as step 3', FeatureFixture::refusalOf(static fn () => $f['call']('prepareStage', [$conversation, ['step_id' => $ids[1], 'files' => [FeatureFixture::CSS], 'plan' => 'x', 'prompt' => 'x']])));

            $f['client']->call('change.revert', $owner + ['change_id' => $base]);
            $f['client']->call('change.approve', $owner + ['change_id' => $third]);
            $h->assertSame([$ids[1], false], $next(), 'What it builds on was undone: offered, never started by itself.');
            $h->assertSame($held, $jobOf($f, $conversation)['steps'][1]['after'], 'The step it waits for, only where that one needs the base too.');
        }

        $f['client']->call('change.revert', $owner + ['change_id' => $f['db']->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$base])['reverted_by']]);
        $h->assertSame([$ids[1], true], $next(), 'The base is on the site again, and so is the draft that held it: it goes on by itself.');
    });

    $h->run('DRAFTS: THE REFUSAL OF A SHARED FILE SAYS WHAT TO DO AND PROMISES NOTHING, BECAUSE A DISCARDED STEP IS NOT MADE BY ITSELF', function (Harness $h) use ($setUp, $free, $make, $jobOf): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $ids = array_column($free($f, $conversation, $old, ['A', 'B'], [0, 0])['steps'], 'id');
        $f['client']->call('change.reject', $owner + ['change_id' => $make($f, $ids[1], "h1 { color: red; }\n")]);
        $first = $make($f, $ids[0], "h1 { color: teal; }\n");
        $again = static fn (): string => FeatureFixture::refusalOf(static fn () => $f['call']('prepareStage', [$conversation, ['step_id' => $ids[1], 'files' => [FeatureFixture::CSS], 'plan' => 'x', 'prompt' => 'x']]));
        $h->assertSame('This step changes the same file as step 1. Publish or discard that one first.', $again());

        $f['client']->call('change.approve', $owner + ['change_id' => $first]);
        $now = $jobOf($f, $conversation);
        $h->assertSame([0, false], [$now['next'], $now['ready']], 'Step 1 was decided on, and the discarded step does not start.');
        $h->assertSame('', $again(), 'Asked for again, it is made.');
    });

    $h->run('DRAFTS: TWO DRAFTS THAT BOTH ADD A FILE NO PLAN NAMED: PUBLISH REFUSES THE SECOND AND WRITES NOTHING', function (Harness $h) use ($setUp, $free, $jobOf, $states): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $ids = array_column($free($f, $conversation, $old, ['A', 'B'], [0, 0])['steps'], 'id');
        $added = 'wp-content/themes/demo/notice.css';
        $changes = [];

        foreach ([[FeatureFixture::CSS, "h1 { color: teal; }\n", "b { color: teal; }\n"], ['wp-content/themes/demo/other.css', "p { margin: 1px; }\n", "b { color: red; }\n"]] as $at => [$named, $words, $new]) {
            // The plan names one file; the AI makes a second one in its working copy.
            $change = (int) $f['call']('prepareStage', [$conversation, ['step_id' => $ids[$at], 'files' => [$named], 'plan' => 'x', 'prompt' => 'x']]);
            $f['db']->execute('UPDATE job_steps SET change_id = ? WHERE id = ?', [$change, $ids[$at]]);
            $stage = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$change])['stage_dir'];
            file_put_contents($stage . '/' . $named, $words);
            file_put_contents($stage . '/' . $added, $new);
            $h->assertNull($f['call']('finaliseProposal', [$change, 'Done.'])['refused'] ?? null);
            $h->assertSame('add', $f['db']->selectOne('SELECT operation FROM change_files WHERE change_id = ? AND path = ?', [$change, $added])['operation'] ?? '', 'The new file is in the draft.');
            $changes[] = $change;
        }

        $h->assertSame(['review', 'review'], $states($jobOf($f, $conversation)), 'Nothing held them apart: neither plan named the file.');
        $f['client']->call('change.approve', $owner + ['change_id' => $changes[0]]);
        $why = FeatureFixture::refusal(static fn () => $f['client']->call('change.approve', $owner + ['change_id' => $changes[1]]));
        $h->assertContains('was not applied', $why, 'The second is refused.');
        $h->assertSame("b { color: teal; }\n", (string) file_get_contents($f['site'] . '/' . $added), 'The first one\'s file is as it was published.');
        $h->assertSame("p { margin: 0; }\n", (string) file_get_contents($f['site'] . '/wp-content/themes/demo/other.css'), 'And no other file of the second went live.');
        $h->assertSame(['live', 'review'], $states($jobOf($f, $conversation)));
    });

    $h->run('WHO PAYS: NO REQUEST STARTS IN ANOTHER PERSON\'S CONVERSATION, OR FOR A STEP OR A DRAFT OF ONE; NOT FOR THE OWNER, NOT AFTER A DRAFT WAS HANDED OVER', function (Harness $h) use ($steps, $installed): void {
        $f = FeatureFixture::make($h, $installed($h));
        $home = $f['app']->config()->requireString('data_dir') . '/claude-home/.claude';
        is_dir($home) || mkdir($home, 0700, true);
        file_put_contents($home . '/.credentials.json', '{}');
        $list = static fn (string $who, int $conversation, int $known = 0): array => $f['client']->call('job.start', $f[$who]['auth'] + [
            'conversation_id' => $conversation, 'title' => 'Summer', 'request' => 'x', 'steps' => $steps, 'after' => [0, 0, 0], 'known_job' => $known,
        ])['job'];
        $rows = static fn (): array => [
            $f['db']->selectOne('SELECT COUNT(*) AS n FROM turns')['n'], $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'],
            $f['db']->selectOne('SELECT COUNT(*) AS n FROM jobs')['n'], $f['db']->selectOne('SELECT COUNT(*) AS n FROM jobs WHERE stopped_at IS NOT NULL')['n'],
        ];

        // Whose conversation it is, and who opens it: the owner and a member see no more of one another.
        foreach ([['editor', 'owner'], ['owner', 'editor'], ['editor', 'third']] as [$whose, $who]) {
            $theirs = (int) $f['client']->call('conversation.create', $f[$whose]['auth'] + ['title' => 'theirs'])['id'];
            $job = $list($whose, $theirs);
            $step = $job['steps'][1]['id'];
            $h->assertSame([$job['steps'][0]['id'], true], [$job['next'], $job['ready']], 'A step that would start by itself.');
            $draft = (int) $f['call']('prepareStage', [$theirs, ['step_id' => $job['steps'][0]['id'], 'files' => [FeatureFixture::CSS], 'plan' => 'x', 'prompt' => 'x']]);
            $f['db']->execute('UPDATE job_steps SET change_id = ? WHERE id = ?', [$draft, $job['steps'][0]['id']]);

            if ($who === 'owner') {
                $f['client']->call('change.hand_over', $f[$whose]['auth'] + ['change_id' => $draft]);
                $h->assertSame($draft, (int) $f['client']->call('change.show', $f['owner']['auth'] + ['change_id' => $draft])['change']['id'], 'The draft is the owner\'s to publish.');
            }

            $mine = (int) $f['client']->call('conversation.create', $f[$who]['auth'] + ['title' => 'mine'])['id'];
            $before = $rows();
            $ask = static fn (string $verb, array $payload): string => FeatureFixture::refusal(static fn () => $f['client']->call($verb, $f[$who]['auth'] + $payload));
            $plan = ['phase' => 'plan', 'prompt' => 'x'];
            $edit = ['phase' => 'edit', 'prompt' => 'x', 'plan' => 'x', 'files' => ['wp-content/themes/demo/other.css']];

            foreach (
                [
                ['conversation.show', []], ['turn.start', $plan], ['turn.start', $plan + ['step_id' => $step]],
                ['turn.start', $edit + ['step_id' => $step]], ['turn.start', $edit + ['revise_of' => $draft]],
                // The id of the person who asks is the session's, whatever the request says.
                ['turn.start', $plan + ['step_id' => $step, 'user_id' => $f[$whose]['id']]],
                ['job.start', ['title' => 'x', 'request' => 'x', 'steps' => $steps, 'known_job' => $job['id']]],
                ] as [$verb, $payload]
            ) {
                $h->assertSame('No such conversation.', $ask($verb, $payload + ['conversation_id' => $theirs]), $who . ' in the conversation of ' . $whose . ': ' . $verb);
            }

            // Nor from a conversation of their own.
            $h->assertSame('That step was not found.', $ask('turn.start', $plan + ['conversation_id' => $mine, 'step_id' => $step]));
            $h->assertSame('That step was not found.', $ask('turn.start', $edit + ['conversation_id' => $mine, 'step_id' => $step]));
            $h->assertContains('no longer waiting', $ask('turn.start', $edit + ['conversation_id' => $mine, 'revise_of' => $draft]));

            foreach (['go', 'stop', 'skip'] as $do) {
                $h->assertContains('was not found', $ask('job.update', ['job_id' => $job['id'], 'do' => $do, 'step_id' => $step]));
            }

            $h->assertSame($before, $rows(), 'No request, no draft, no list, and theirs goes on.');
        }
    });

    $h->run('DRAFTS: A CORRECTION OF A STEP\'S DRAFT DOES NOT TAKE A FILE OF ANOTHER DRAFT THAT WAITS; THE DRAFT AND ITS STEP STAY AS THEY WERE', function (Harness $h) use ($setUp, $free, $jobOf, $states): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $ids = array_column($free($f, $conversation, $old, ['A', 'B', 'C'], [0, 0, 0])['steps'], 'id');
        $other = 'wp-content/themes/demo/other.css';
        $both = 'wp-content/themes/demo/both.css';
        $prepare = static fn (array $of, array $files): int => (int) $f['call']('prepareStage', [$conversation, $of + ['files' => $files, 'plan' => 'x', 'prompt' => 'x']]);
        $finish = static function (int $change, array $files) use ($f, $h): void {
            foreach ($files as $path => $words) {
                file_put_contents($f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$change])['stage_dir'] . '/' . $path, $words);
            }

            $h->assertNull($f['call']('finaliseProposal', [$change, 'Done.'])['refused'] ?? null);
        };
        $drafts = [];

        // Both drafts hold a file that neither plan named.
        foreach ([[FeatureFixture::CSS, "h1 { color: teal; }\n"], [$other, "p { margin: 1px; }\n"]] as $at => [$path, $words]) {
            $drafts[$at] = $prepare(['step_id' => $ids[$at]], [$path]);
            $f['db']->execute('UPDATE job_steps SET change_id = ? WHERE id = ?', [$drafts[$at], $ids[$at]]);
            $finish($drafts[$at], [$path => $words, $both => "b { margin: 0; }\n"]);
        }

        $before = $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];
        $refused = static fn (array $files): string => FeatureFixture::refusalOf(static fn () => $prepare(['revise_of' => $drafts[1]], $files));
        $h->assertSame('This step changes the same file as step 1. Publish or discard that one first.', $refused([$other, './' . FeatureFixture::CSS]));
        $h->assertSame($before, $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'], 'Nothing is left behind by the refusal.');
        $now = $jobOf($f, $conversation);
        $h->assertSame([['review', 'review', 'todo'], [0, 0, 0]], [$states($now), array_column($now['steps'], 'after')], 'The draft that waits is a good one: its step waits for no other.');

        // Its own files are never in its way, the one it shares already among them.
        $newer = $prepare(['revise_of' => $drafts[1]], [$other, $both]);
        $finish($newer, [$other => "p { margin: 2px; }\n"]);
        $h->assertSame($newer, $jobOf($f, $conversation)['steps'][1]['change_id'], 'The newer version is the draft of the step.');

        // A change that is no step of the list is held by none of its drafts.
        $loose = $prepare([], ['wp-content/themes/demo/loose.css']);
        $finish($loose, ['wp-content/themes/demo/loose.css' => "i { margin: 0; }\n"]);
        $h->assertSame('', FeatureFixture::refusalOf(static fn () => $prepare(['revise_of' => $loose], [FeatureFixture::CSS])));

        // Only that file of step 1: the one both hold stays as it was, or the newer draft would be refused as out of date.
        $f['client']->call('change.approve', $owner + ['change_id' => $drafts[0], 'files' => [FeatureFixture::CSS]]);
        $h->assertSame('', FeatureFixture::refusalOf(static fn () => $prepare(['revise_of' => $newer], [$other, FeatureFixture::CSS])), 'Step 1 is published: its file is free.');
    });

    $h->run('STEPS: WHAT A WAITING DRAFT BUILDS ON IS NOT MADE AGAIN BEFORE THAT DRAFT IS DECIDED, SO NO TWO STEPS WAIT FOR ONE ANOTHER', function (Harness $h) use ($setUp, $free, $draftOf, $jobOf): void {
        [$f, $conversation, $old] = $setUp($h);
        $owner = $f['owner']['auth'];
        $ids = array_column($free($f, $conversation, $old, ['Base', 'Needs the base'], [0, 1])['steps'], 'id');
        $base = $draftOf($f, $ids[0], 'wp-content/themes/demo/other.css', "p { margin: 1px; }\n");
        $f['client']->call('change.approve', $owner + ['change_id' => $base]);
        $draftOf($f, $ids[1], FeatureFixture::CSS, "h1 { color: teal; }\n");
        $f['client']->call('change.revert', $owner + ['change_id' => $base]);
        $h->assertContains('waiting for review', FeatureFixture::refusalOf(static fn () => $f['call']('stepOfTurn', [$conversation, ['step_id' => $ids[0]]])));
        $h->assertSame([0, 1], array_column($jobOf($f, $conversation)['steps'], 'after'));
    });

    $h->run('DRAFTS: TWO TABS THAT ASK IN ONE MOMENT DO NOT BOTH MAKE THE STEP', function (Harness $h) use ($setUp, $installed): void {
        [$f, $conversation, $job] = $setUp($h, $installed($h));
        $home = $f['app']->config()->requireString('data_dir') . '/claude-home/.claude';
        is_dir($home) || mkdir($home, 0700, true);
        file_put_contents($home . '/.credentials.json', '{}');
        // The other tab's turn appears at the first write of this one, after everything read before it.
        $f['db']->execute(
            "CREATE TRIGGER other_tab AFTER INSERT ON turns WHEN NEW.prompt = 'mine' BEGIN
             INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id)
             VALUES (NEW.conversation_id, 'plan', 'theirs', 'queued', '', 0, '', NEW.step_id); END"
        );
        $h->assertContains('is running', FeatureFixture::refusal(static fn (): array => $f['client']->call('turn.start', $f['owner']['auth'] + [
            'conversation_id' => $conversation, 'phase' => 'plan', 'prompt' => 'mine', 'step_id' => $job['steps'][0]['id'],
        ])));
        $f['db']->execute('DROP TRIGGER other_tab');
        $h->assertSame(null, $f['db']->selectOne("SELECT id FROM turns WHERE prompt = 'mine'"), 'Nothing of the second one is kept.');
    });

    $h->run('STEPS: THE AI IS TOLD WHICH STEP IT MAKES AND WHAT BECAME OF THE OTHERS; WITHOUT A LIST IT MAY PROPOSE ONE', function (Harness $h) use ($setUp, $make): void {
        [$f, $conversation, $job] = $setUp($h);
        $f['client']->call('change.approve', $f['owner']['auth'] + ['change_id' => $make($f, $job['steps'][0]['id'], "h1 { color: teal; }\n")]);
        $turn = static function (?int $step) use ($f, $conversation): int {
            $f['db']->execute(
                "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id) VALUES (?, 'plan', 'x', 'complete', '', 0, '', ?)",
                [$conversation, $step]
            );

            return $f['db']->lastInsertId();
        };
        $words = $f['call']('stepBlock', ['plan', $turn($job['steps'][1]['id'])]);
        $h->assertContains('step 2 of 3', $words);
        $h->assertContains('1. Add the page (published, on the site now)', $words);
        $h->assertContains('2. Link to it from the menu (THIS STEP)', $words);
        $h->assertContains('3. Make the headings larger (later, not now)', $words);
        $make($f, $job['steps'][2]['id'], "h1 { color: red; }\n");
        $h->assertContains('3. Make the headings larger (a draft, not on the site: do not build on it)', $f['call']('stepBlock', ['plan', $turn($job['steps'][1]['id'])]));
        $h->assertContains('STEPS:', $f['call']('stepBlock', ['plan', $turn(null)]));
        // One plan in groups is told apart from the list of steps, to the same turns and no others.
        [$told] = $f['call']('planForTurn', ['plan', $turn(null), null]);
        $h->assertContains('GROUP: <what it does, as the owner would say it> | <one line on why it matters>', $told);
        $h->assertContains('the most important first', $told);
        $h->assertContains('separate things to put right are a plan in groups, never steps', $f['call']('stepBlock', ['plan', $turn(null)]));
        $h->assertSame('', $f['call']('planForTurn', ['plan', $turn($job['steps'][1]['id']), null])[0]);
        $h->assertSame('', $f['call']('planForTurn', ['edit', $turn(null), null])[0]);
        $h->assertSame(false, str_contains($f['call']('stepBlock', ['plan', $turn($job['steps'][1]['id'])]), 'GROUP:'), 'A step of a list is never asked for groups.');
        $h->assertSame('', $f['call']('stepBlock', ['edit', $turn(null)]), 'An editing step is never offered a list.');
    });

    $h->run('STEPS: A LIST FROM BEFORE SCHEMA 22 IS STILL A CHAIN AFTER THE UPDATE', function (Harness $h) use ($setUp): void {
        [$f, , $job] = $setUp($h);

        // Renamed, not dropped: SQLite before 3.35 cannot drop a column.
        foreach (['page', 'kept', 'after_position'] as $column) {
            $f['db']->execute('ALTER TABLE job_steps RENAME COLUMN ' . $column . ' TO old_' . $column);
        }

        $f['db']->execute('ALTER TABLE turns RENAME COLUMN recorded TO old_recorded');
        $f['db']->execute('ALTER TABLE jobs RENAME COLUMN example TO old_example');
        $f['db']->execute('ALTER TABLE changes RENAME COLUMN schedule_yes TO old_schedule_yes');
        $f['db']->execute('DELETE FROM schema_version WHERE version >= 22');
        $h->assertSame('022_step_changes', Migrations::run($f['db'])[0] ?? '');
        $rows = $f['db']->select('SELECT page, kept, after_position FROM job_steps WHERE job_id = ? ORDER BY position', [$job['id']]);
        $h->assertSame([0, 1, 2], array_map(intval(...), array_column($rows, 'after_position')));
        $h->assertSame([['', 0], ['', 0], ['', 0]], array_map(static fn (array $row): array => [$row['page'], (int) $row['kept']], $rows));

        // From the version before the example of a list: the list is kept, and has none.
        $f['db']->execute('ALTER TABLE jobs RENAME COLUMN example TO older_example');
        $f['db']->execute('ALTER TABLE changes RENAME COLUMN schedule_yes TO older_schedule_yes');
        $f['db']->execute('DELETE FROM schema_version WHERE version >= 24');
        $h->assertSame(['024_jobs_example', '025_schedule_yes', '026_improve_and_proof', '027_plans', '028_images'], Migrations::run($f['db']));
        $h->assertSame([0], array_map(intval(...), array_column($f['db']->select('SELECT example FROM jobs WHERE id = ?', [$job['id']]), 'example')));
        $h->assertSame(3, count($f['db']->select('SELECT id FROM job_steps WHERE job_id = ?', [$job['id']])));
    });

    $h->run('CHANGES: EVERY STEP WITH A DRAFT, IN THE ORDER OF THE PLAN, NAMED BY ITS STEP; ONE LEFT OUT OR NOT MADE IS NOT THERE', function (Harness $h) use ($setUp, $make, $jobOf): void {
        [$f, $conversation, $job] = $setUp($h);
        $owner = $f['owner']['auth'];
        $ids = array_column($job['steps'], 'id');
        $h->assertSame([], $job['changes'] ?? null, 'No draft yet, so no change.');
        $h->assertSame([0, 1, 2], array_column($job['steps'], 'after'), 'A list is a chain unless it says otherwise.');

        $first = $make($f, $ids[0], "h1 { color: teal; }\n");
        $f['client']->call('change.approve', $owner + ['change_id' => $first]);
        $f['client']->call('job.update', $owner + ['job_id' => $job['id'], 'do' => 'skip', 'step_id' => $ids[1]]);
        $third = $make($f, $ids[2], "h1 { color: red; }\n");
        $h->assertSame([
            ['id' => $ids[0], 'job' => $job['id'], 'step' => 1, 'page' => '', 'change_id' => $first, 'state' => 'published'],
            ['id' => $ids[2], 'job' => $job['id'], 'step' => 3, 'page' => '', 'change_id' => $third, 'state' => 'waiting'],
        ], $jobOf($f, $conversation)['changes']);

        $f['client']->call('change.reject', $owner + ['change_id' => $third]);
        $f['client']->call('change.revert', $owner + ['change_id' => $first]);
        $now = $jobOf($f, $conversation)['changes'];
        $h->assertSame([$ids[0], $ids[2]], array_column($now, 'id'), 'A decided change stays in the list.');
        $h->assertSame(['undone', 'dropped'], array_column($now, 'state'));

        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id) VALUES (?, 'edit', 'x', 'running', '', 0, '', ?)",
            [$conversation, $ids[2]]
        );
        $h->assertSame([$ids[0]], array_column($jobOf($f, $conversation)['changes'], 'id'), 'One that is being made is not a change yet.');
    });

    $h->run('STEPS: START TAKES THE PAGE OF EACH STEP AND THE STEP IT NEEDS; A PAGE IS NEVER GUESSED, A WRONG PLACE IS REFUSED', function (Harness $h) use ($setUp, $jobOf): void {
        [$f, $conversation, $old] = $setUp($h);
        $auth = $f['owner']['auth'];
        $f['db']->execute('UPDATE install SET claimed_at = 1');
        $send = static fn (array $more): object => (new Kernel($f['app']->config(), $f['client']))->handle(new Request(
            'POST',
            '/api/jobs',
            [],
            ['cookie' => 'wgl_session=' . $auth['token'], 'x-wgl-csrf' => $auth['csrf'], 'content-type' => 'application/json'],
            '',
            // Start is sent as the tab that shows the newest list sends it (known_job): a start from a tab that
            // has not seen it is refused, and that is another test.
            $more + ['conversation_id' => $conversation, 'title' => 'x', 'request' => 'x', 'steps' => ['A', '', 'B', 'C'], 'known_job' => $jobOf($f, $conversation)['id']],
            '203.0.113.9'
        ));
        $pages = static fn (int $job): array => array_column($f['db']->select('SELECT page FROM job_steps WHERE job_id = ? ORDER BY position', [$job]), 'page');

        foreach ([[1], [0, null, 3], [0, null, -1], [0, null, '1'], [0, null, 2], [0, 0, 0, 0, 0], 'all'] as $wrong) {
            $answer = $send(['after' => $wrong]);
            $h->assertTrue($answer->status >= 400 && str_contains($answer->body, 'Nothing was started'), json_encode($wrong) . ': ' . $answer->body);
        }

        $h->assertSame($old['id'], $jobOf($f, $conversation)['id'], 'A refused start keeps no list.');

        // Positions are counted in the list as it was sent: the third is B, the second in the list kept.
        $job = json_decode($send(['pages' => ['/', '', '/rooms.php?a=1', 'rooms'], 'after' => [0, null, 0, 3]])->body, true)['job'];
        $h->assertSame([0, 0, 2], array_column($job['steps'], 'after'));
        $h->assertSame(['/', '/rooms.php?a=1', ''], $pages($job['id']));

        $job = json_decode($send(['pages' => ['//example.test/a', '', "/a\nb", ['/x']], 'after' => [null, null, 1]])->body, true)['job'];
        $h->assertSame([0, 1, 2], array_column($job['steps'], 'after'), 'One that says nothing needs the step before it.');
        $h->assertSame(['', '', ''], $pages($job['id']), 'Another site, two lines and a list are not a page.');

        // A browser reads the first of these as another site; none is a plain address on this one.
        foreach (
            [
            '/\\example.test/a', '/rooms\\a', '/.//example.test/a', '/..//example.test/a', '/a/..//example.test/a', '/%2e//example.test/a',
            '/rooms//a', '/./rooms', '/a/../rooms', '/a/%2E%2e/rooms', '/a/..', '/.', "/a\rb", "/a\tb", "/a\n", 'https://example.test/a', '/' . str_repeat('a', 2000),
            ] as $wrong
        ) {
            $job = json_decode($send(['pages' => [$wrong]])->body, true)['job'];
            $h->assertSame(['', '', ''], $pages($job['id']), json_encode(substr($wrong, 0, 40)) . ' is not a page of this site.');
        }

        $job = json_decode($send(['pages' => ['/.well-known/a..b', '', '/a.b/...', '/r%C3%A9sum%C3%A9/?a=1&b=./c#d']])->body, true)['job'];
        $h->assertSame(['/.well-known/a..b', '/a.b/...', '/r%C3%A9sum%C3%A9/?a=1&b=./c#d'], $pages($job['id']), 'A dot in a name is not a step up.');

        $job = json_decode($send([])->body, true)['job'];
        $h->assertSame([0, 1, 2], array_column($job['steps'], 'after'));
        $h->assertSame(['', '', ''], $pages($job['id']));
    });

    $h->run('CHANGES: KEEP IS A MARK ON A DRAFT THAT WAITS; IT PUBLISHES NOTHING AND GOES WHEN THE DRAFT IS ANOTHER ONE', function (Harness $h) use ($setUp, $make, $jobOf, $states): void {
        [$f, $conversation, $job] = $setUp($h);
        $owner = $f['owner']['auth'];
        $id = $job['steps'][0]['id'];
        $change = static fn (): array => $jobOf($f, $conversation)['changes'][0];
        // As the tab that shows the draft of the moment sends it, unless a test names another draft.
        $do = static fn (string $do, int $step, ?int $draft = null): array => $f['client']->call('job.update', $owner + [
            'job_id' => $job['id'], 'do' => $do, 'step_id' => $step, 'change_id' => $draft ?? $jobOf($f, $conversation)['changes'][0]['change_id'] ?? 0,
        ])['job'];
        $refused = static fn (string $what, int $step, ?int $draft = null): string => FeatureFixture::refusal(static fn () => $do($what, $step, $draft));

        foreach (['keep', 'unkeep'] as $what) {
            $h->assertContains('no draft waiting', $refused($what, $id), 'Not made yet.');
            $h->assertContains('was not found', $refused($what, 999));
        }

        $first = $make($f, $id, "h1 { color: teal; }\n");
        $now = $do('keep', $id);
        $h->assertSame(['kept', 'review'], [$now['changes'][0]['state'], $now['steps'][0]['state']], 'The step still waits for review.');
        $h->assertSame('kept', $change()['state'], 'It is read back from the server.');
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . FeatureFixture::CSS), 'The site is as it was.');
        $h->assertSame('proposed', $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$first])['status']);
        $h->assertSame('waiting', $do('unkeep', $id)['changes'][0]['state']);

        // Edited by hand: the owner kept the words from before.
        $do('keep', $id);
        $f['client']->call('change.edit_file', $owner + ['change_id' => $first, 'path' => FeatureFixture::CSS, 'content' => "h1 { color: olive; }\n"]);
        $h->assertSame([$first, 'waiting'], [$change()['change_id'], $change()['state']]);

        // "Ask for a change": another draft takes its place.
        $do('keep', $id);
        $second = FeatureFixture::waiting($f, $f['owner'], [FeatureFixture::CSS => "h1 { color: plum; }\n"]);
        $f['db']->execute('UPDATE changes SET replaces = ? WHERE id = ?', [$first, $second]);
        $f['call']('retireReplaced', [$second]);
        $h->assertSame([$id, $second, 'waiting'], [$change()['id'], $change()['change_id'], $change()['state']], 'The same change, with a draft nobody has read yet.');

        // A tab that still shows the first draft, or one that does not say which draft it shows.
        foreach ([$first, 0, $second + 1] as $other) {
            $h->assertContains('not the draft', $refused('keep', $id, $other));
            $h->assertSame('waiting', $change()['state'], 'Nobody has read the newer draft.');
        }

        // The same through the address the drawer calls.
        $f['db']->execute('UPDATE install SET claimed_at = 1');
        $send = static fn (array $body): object => (new Kernel($f['app']->config(), $f['client']))->handle(new Request(
            'POST',
            '/api/jobs/' . $job['id'],
            [],
            ['cookie' => 'wgl_session=' . $owner['token'], 'x-wgl-csrf' => $owner['csrf'], 'content-type' => 'application/json'],
            '',
            $body + ['step_id' => $id],
            '203.0.113.9'
        ));
        $h->assertContains('not the draft', $send(['do' => 'keep', 'change_id' => $first])->body);
        $h->assertContains('not the draft', $send(['do' => 'keep'])->body);
        $h->assertSame('waiting', $change()['state']);
        $h->assertSame('kept', json_decode($send(['do' => 'keep', 'change_id' => $second])->body, true)['job']['changes'][0]['state']);
        $h->assertSame('waiting', json_decode($send(['do' => 'unkeep'])->body, true)['job']['changes'][0]['state'], 'Taking the mark off needs no draft.');

        $do('keep', $id);
        $f['client']->call('change.approve', $owner + ['change_id' => $second]);
        $h->assertSame('published', $change()['state']);
        $h->assertContains('no draft waiting', $refused('keep', $id), 'Published already.');
        $h->assertContains('no draft waiting', $refused('unkeep', $id));
        $h->assertContains('was not found', FeatureFixture::refusal(static fn () => $f['client']->call('job.update', $f['editor']['auth'] + ['job_id' => $job['id'], 'do' => 'keep', 'step_id' => $id, 'change_id' => $second])));
    });
};
