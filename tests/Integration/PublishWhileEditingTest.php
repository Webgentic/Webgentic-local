<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Publish and Undo while the AI is making another change. Its working copy took the live files as
 * they were, so writing one of them now would let the other change take these words out again.
 */
return static function (Harness $h): void {
    $css = F::CSS;
    $other = 'wp-content/themes/demo/other.css';
    $wait = 'A change that is being made now uses the same file. Wait for it to finish, then press ';

    // An edit that runs, with its own files in its working copy, tied together as turnStart does.
    $editing = static function (array $f, array $files, string $status = 'running', int $reviseOf = 0): array {
        $conversation = $reviseOf > 0
            ? (int) $f['db']->selectOne('SELECT conversation_id FROM changes WHERE id = ?', [$reviseOf])['conversation_id']
            : (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'the next step'])['id'];
        $change = (int) $f['call']('prepareStage', [$conversation, ['files' => $files, 'plan' => 'x', 'prompt' => 'x', 'revise_of' => $reviseOf]]);
        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context) VALUES (?, 'edit', 'x', ?, '', ?, '')",
            [$conversation, $status, $f['clock']->now()]
        );
        $turn = $f['db']->lastInsertId();
        $f['db']->execute('UPDATE changes SET turn_id = ? WHERE id = ?', [$turn, $change]);

        return [$change, $turn, $f['call']('stageFor', [$change])];
    };
    $ends = static function (array $f, int $change, int $turn): void {
        $f['call']('finaliseProposal', [$change, 'Done.']);
        $f['db']->execute("UPDATE turns SET status = 'complete' WHERE id = ?", [$turn]);
    };
    $live = static fn (array $f, string $path): string => (string) file_get_contents($f['site'] . '/' . $path);
    $press = static fn (array $f, string $verb, int $id): string => F::refusal(static fn () => $f['verb']($verb, $f['owner']['auth'] + ['change_id' => $id]));

    $h->run('WHILE ONE IS MADE: A DRAFT PUBLISHED MEANWHILE IS NOT TAKEN OFF THE SITE AGAIN BY THE NEXT ONE', function (Harness $h) use ($css, $other, $wait, $editing, $ends, $live, $press): void {
        $f = F::make($h);
        $first = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
        // The plan of the second names another file; the AI opens the first one's in its copy, as the guard lets it.
        [$second, $turn, $stage] = $editing($f, [$other]);
        $stage->add($css);
        file_put_contents($stage->stagedPath($other), "p { margin: 1px; }\n");
        $row = $f['db']->selectOne('SELECT * FROM changes WHERE id = ?', [$first]);

        $why = $press($f, 'change.approve', $first);
        $then = [$f['db']->selectOne('SELECT * FROM changes WHERE id = ?', [$first]), $live($f, $css)];
        $ends($f, $second, $turn);
        $again = $press($f, 'change.approve', $first);
        $press($f, 'change.approve', $second);
        $h->assertSame("h1 { color: teal; }\n", $live($f, $css), 'What the first one changed is still on the site.');

        $h->assertSame($wait . 'Publish again.', $why);
        $h->assertSame([$row, "h1 { color: navy; }\n"], $then, 'The refusal wrote nothing: no row and no file.');
        $h->assertSame('', $again, 'The edit is finished: Publish works.');
    });

    $h->run('WHILE ONE IS MADE: AN UNDO MEANWHILE IS NOT BROUGHT BACK BY THE NEXT ONE; "PUBLISH AGAIN" IS CALLED THAT', function (Harness $h) use ($css, $other, $wait, $editing, $ends, $live, $press): void {
        $f = F::make($h);
        $first = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
        $h->assertSame('', $press($f, 'change.approve', $first));
        [$second, $turn, $stage] = $editing($f, [$other], 'queued');
        $stage->add($css);
        file_put_contents($stage->stagedPath($other), "p { margin: 1px; }\n");

        $h->assertSame($wait . 'Undo again.', $press($f, 'change.revert', $first));
        $h->assertSame("h1 { color: teal; }\n", $live($f, $css));
        $h->assertSame('applied', $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$first])['status']);

        $ends($f, $second, $turn);
        $h->assertSame('', $press($f, 'change.revert', $first));
        $press($f, 'change.approve', $second);
        $h->assertSame("h1 { color: navy; }\n", $live($f, $css), 'What was undone stays undone.');

        $undo = (int) $f['db']->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$first])['reverted_by'];
        [, , $stage] = $editing($f, [$css]);
        $h->assertSame($wait . 'Publish again.', $press($f, 'change.revert', $undo), 'The button of an Undo says Publish again.');
    });

    $h->run('WHILE ONE IS MADE: WITH NO EDIT RUNNING, OR ONE THAT HOLDS OTHER FILES, PUBLISH AND UNDO WORK AS BEFORE', function (Harness $h) use ($css, $other, $editing, $live, $press): void {
        // Finished, failed, stopped, or dead for longer than a request may take: none of them runs.
        foreach (['', 'complete', 'failed', 'interrupted', 'dead', 'other file'] as $case) {
            $f = F::make($h);
            $first = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);

            if ($case !== '') {
                $status = in_array($case, ['dead', 'other file'], true) ? 'running' : $case;
                [, $turn] = $editing($f, [$case === 'other file' ? $other : $css], $status);

                if ($case === 'dead') {
                    $f['db']->execute('UPDATE turns SET started_at = ? WHERE id = ?', [$f['clock']->now() - 86400, $turn]);
                }
            }

            $h->assertSame('', $press($f, 'change.approve', $first), 'Publish: ' . $case);
            $h->assertSame("h1 { color: teal; }\n", $live($f, $css), $case);
            $h->assertSame('', $press($f, 'change.revert', $first), 'Undo: ' . $case);
            $h->assertSame("h1 { color: navy; }\n", $live($f, $css), $case);
        }
    });

    $h->run('WHILE ONE IS MADE: A DRAFT CAN BE PUBLISHED WHILE ITS OWN NEWER VERSION IS MADE, WHICH KEEPS ITS WORDS; ITS UNDO WAITS', function (Harness $h) use ($css, $wait, $editing, $ends, $live, $press): void {
        $f = F::make($h);
        $first = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
        [$newer, $turn, $stage] = $editing($f, [$css], 'running', $first);
        file_put_contents($stage->stagedPath($css), "h1 { color: teal; }\nh2 { color: red; }\n");

        $h->assertSame('', $press($f, 'change.approve', $first), 'The newer version started from this draft, not from the live file.');
        $h->assertSame($wait . 'Undo again.', $press($f, 'change.revert', $first), 'Its copy holds these words, so it would bring them back.');
        $ends($f, $newer, $turn);
        $h->assertSame('', $press($f, 'change.approve', $newer));
        $h->assertSame("h1 { color: teal; }\nh2 { color: red; }\n", $live($f, $css));
    });

    $moved = 'This draft was made before another change to the same file went live. Discard it and ask again, so that the new draft starts from your site as it is now.';

    $h->run('A DRAFT ASKED FOR A CHANGE: REFUSED ONCE A FILE IT HOLDS HAS CHANGED ON THE SITE, SO WHAT WENT LIVE STAYS LIVE', function (Harness $h) use ($css, $other, $moved, $editing, $ends, $live, $press): void {
        // The first draft opened style.css: once without changing it, and once with a change of its own.
        foreach (['only opened' => "h1 { color: navy; }\n", 'changed' => "h1 { color: red; }\n"] as $case => $words) {
            $f = F::make($h);
            $draft = F::waiting($f, $f['owner'], [$css => $words, $other => "p { margin: 1px; }\n"]);
            $published = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
            $h->assertSame('', $press($f, 'change.approve', $published));
            $h->assertContains('Discard it and ask again', $press($f, 'change.approve', $draft), $case);
            $rows = $f['db']->select('SELECT * FROM changes ORDER BY id');

            $why = F::refusalOf(static function () use ($f, $other, $draft, $editing, $ends, $press): void {
                [$newer, $turn, $stage] = $editing($f, [$other], 'running', $draft);
                file_put_contents($stage->stagedPath($other), "p { margin: 2px; }\n");
                $ends($f, $newer, $turn);
                $press($f, 'change.approve', $newer);
            });

            $h->assertSame("h1 { color: teal; }\n", $live($f, $css), 'What was published is still on the site: ' . $case);
            $h->assertSame($moved, $why, $case);
            $h->assertSame($rows, $f['db']->select('SELECT * FROM changes ORDER BY id'), 'The refusal wrote no row: ' . $case);
        }
    });

    $h->run('A DRAFT ASKED FOR A CHANGE: AN UNDO IS NOT BROUGHT BACK BY THE DRAFT MADE ON TOP OF IT', function (Harness $h) use ($css, $other, $moved, $editing, $live, $press): void {
        $f = F::make($h);
        $published = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
        $h->assertSame('', $press($f, 'change.approve', $published));
        $draft = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n", $other => "p { margin: 1px; }\n"]);
        $h->assertSame('', $press($f, 'change.revert', $published));

        $h->assertSame($moved, F::refusalOf(static fn () => $editing($f, [$other], 'running', $draft)));
        $h->assertSame("h1 { color: navy; }\n", $live($f, $css));
    });

    $h->run('A DRAFT ASKED FOR A CHANGE: WORKS AS BEFORE WHILE ITS FILES HAVE NOT MOVED, WHATEVER ELSE WENT LIVE', function (Harness $h) use ($css, $other, $editing, $ends, $live, $press): void {
        $f = F::make($h);
        $draft = F::waiting($f, $f['owner'], [$other => "p { margin: 1px; }\n"]);
        $h->assertSame('', $press($f, 'change.approve', F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"])));
        [$newer, $turn, $stage] = $editing($f, [$other], 'running', $draft);
        $h->assertSame("p { margin: 1px; }\n", $stage->readStaged($other), 'It starts from the words of the draft.');
        file_put_contents($stage->stagedPath($other), "p { margin: 2px; }\n");
        $ends($f, $newer, $turn);

        $h->assertSame('', $press($f, 'change.approve', $newer));
        $h->assertSame(["h1 { color: teal; }\n", "p { margin: 2px; }\n"], [$live($f, $css), $live($f, $other)]);
    });

    $h->run('A DRAFT EDITED BY HAND: REFUSED ONCE A FILE IT HOLDS HAS CHANGED ON THE SITE, SO WHAT WENT LIVE STAYS LIVE', function (Harness $h) use ($css, $other, $moved, $live, $press): void {
        // The draft opened style.css: once without changing it, and once with a change of its own.
        foreach (['only opened' => "h1 { color: navy; }\n", 'changed' => "h1 { color: red; }\n"] as $case => $words) {
            $f = F::make($h);
            $draft = F::waiting($f, $f['owner'], [$css => $words, $other => "p { margin: 1px; }\n"]);
            $published = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
            $h->assertSame('', $press($f, 'change.approve', $published));
            $h->assertContains('Discard it and ask again', $press($f, 'change.approve', $draft), $case);
            $rows = [$f['db']->select('SELECT * FROM changes ORDER BY id'), $f['db']->select('SELECT * FROM change_files ORDER BY change_id, path')];
            $staged = $f['call']('stageFor', [$draft])->readStaged($other);

            $why = F::refusal(static fn () => $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $draft, 'path' => $other, 'content' => "p { margin: 2px; }\n"]));
            $after = $press($f, 'change.approve', $draft);

            $h->assertSame("h1 { color: teal; }\n", $live($f, $css), 'What was published is still on the site: ' . $case);
            $h->assertSame($moved, $why, $case);
            $h->assertContains('Discard it and ask again', $after, 'Publish still refuses it: ' . $case);
            $h->assertSame($rows, [$f['db']->select('SELECT * FROM changes ORDER BY id'), $f['db']->select('SELECT * FROM change_files ORDER BY change_id, path')], 'The refusal wrote no row: ' . $case);
            $h->assertSame($staged, $f['call']('stageFor', [$draft])->readStaged($other), 'And left the working copy as it was: ' . $case);
        }
    });

    $h->run('A DRAFT EDITED BY HAND: A PICTURE DESCRIBED AGAIN IS REFUSED THE SAME WAY', function (Harness $h) use ($css, $moved, $live, $press): void {
        $f = F::make($h);
        $page = 'wp-content/themes/demo/page.php';
        $h->writeFile($f['site'] . '/' . $page, "<p>Welcome</p>\n");
        $with = "<p>Welcome</p>\n<img src=\"/img/hero.png\" alt=\"Old\">\n";
        $draft = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n", $page => $with]);
        $ask = $f['owner']['auth'] + ['change_id' => $draft];
        $one = ['path' => $page, 'src' => $f['verb']('change.show', $ask)['pictures'][0]['src']];
        $h->assertSame('', F::refusal(static fn () => $f['verb']('change.describe', $ask + $one + ['alt' => 'Our house'])), 'While nothing has moved it works as before.');
        $h->assertSame('', $press($f, 'change.approve', F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"])));
        $staged = $f['call']('stageFor', [$draft])->readStaged($page);
        $rows = $f['db']->select('SELECT * FROM changes ORDER BY id');

        $why = F::refusal(static fn () => $f['verb']('change.describe', $ask + $one + ['alt' => 'Our new house', 'was' => 'Our house']));
        $after = $press($f, 'change.approve', $draft);

        $h->assertSame("h1 { color: teal; }\n", $live($f, $css), 'What was published is still on the site.');
        $h->assertSame($moved, $why);
        $h->assertContains('Discard it and ask again', $after, 'Publish still refuses it.');
        $h->assertSame([$rows, $staged], [$f['db']->select('SELECT * FROM changes ORDER BY id'), $f['call']('stageFor', [$draft])->readStaged($page)], 'The refusal wrote nothing.');
    });

    $h->run('A DRAFT EDITED BY HAND: WORKS AS BEFORE WHILE ITS FILES HAVE NOT MOVED, WHATEVER ELSE WENT LIVE, AND TWICE', function (Harness $h) use ($css, $other, $live, $press): void {
        $f = F::make($h);
        $draft = F::waiting($f, $f['owner'], [$other => "p { margin: 1px; }\n"]);
        $h->assertSame('', $press($f, 'change.approve', F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"])));

        foreach (["p { margin: 2px; }\n", "p { margin: 3px; }\n"] as $words) {
            $h->assertSame('', F::refusal(static fn () => $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $draft, 'path' => $other, 'content' => $words])), $words);
        }

        $h->assertSame('', $press($f, 'change.approve', $draft));
        $h->assertSame(["h1 { color: teal; }\n", "p { margin: 3px; }\n"], [$live($f, $css), $live($f, $other)]);
    });

    $newer = 'A newer version of this draft is being made. Wait for it or stop it, then change the version that is waiting.';
    $page = 'wp-content/themes/demo/page.php';

    // One edit by hand, by either way in: another text for style.css, or other words for the picture.
    $byHand = static function (array $f, int $draft, string $verb) use ($css, $page): string {
        $ask = $f['owner']['auth'] + ['change_id' => $draft];
        $what = $verb === 'change.edit_file'
            ? ['path' => $css, 'content' => "h1 { color: blue; }\n"]
            : ['path' => $page, 'src' => '/img/hero.png', 'alt' => 'Our house'];

        return F::refusal(static fn () => $f['verb']($verb, $ask + $what));
    };
    // A draft with a colour and a picture, and what each way in would leave on the site.
    $colourAndPicture = static function (Harness $h) use ($css, $page): array {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $page, "<p>Welcome</p>\n");

        return [$f, F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n", $page => "<p>Welcome</p>\n<img src=\"/img/hero.png\" alt=\"Old\">\n"])];
    };
    $words = ['change.edit_file' => [$css, 'color: blue'], 'change.describe' => [$page, 'alt="Our house"']];

    $h->run('A DRAFT EDITED BY HAND: REFUSED WHILE ITS NEWER VERSION IS MADE, WHICH WOULD TAKE THE EDIT OFF THE SITE AGAIN', function (Harness $h) use ($css, $page, $newer, $words, $byHand, $colourAndPicture, $editing, $ends, $live, $press): void {
        foreach ($words as $verb => [$path, $mine]) {
            foreach (['queued', 'running'] as $status) {
                [$f, $draft] = $colourAndPicture($h);
                [$next, $turn, $stage] = $editing($f, [$css], $status, $draft);
                $kept = static fn (): array => [
                    $f['db']->select('SELECT * FROM changes ORDER BY id'),
                    $f['db']->select('SELECT * FROM change_files ORDER BY change_id, path'),
                    $f['call']('stageFor', [$draft])->readStaged($css),
                    $f['call']('stageFor', [$draft])->readStaged($page),
                ];
                $before = $kept();

                $why = $byHand($f, $draft, $verb);
                $after = $kept();
                $h->assertSame('', $press($f, 'change.approve', $draft), 'The draft itself can still be published.');
                $shown = str_contains($live($f, $path), $mine);
                file_put_contents($stage->stagedPath($css), "h1 { color: red; }\nh2 { color: red; }\n");
                $ends($f, $next, $turn);
                $h->assertSame('', $press($f, 'change.approve', $next));

                $h->assertSame($shown, str_contains($live($f, $path), $mine), 'What was published by hand is still on the site: ' . $verb . ', ' . $status);
                $h->assertSame($newer, $why, $verb . ', ' . $status);
                $h->assertSame($before, $after, 'The refusal wrote no row and no file: ' . $verb . ', ' . $status);
            }
        }
    });

    $h->run('A DRAFT EDITED BY HAND: WORKS WITH NO NEWER VERSION BEING MADE, ONE THAT ENDED, FAILED OR WAS STOPPED, OR ONE OF ANOTHER DRAFT', function (Harness $h) use ($css, $words, $byHand, $colourAndPicture, $editing, $live, $press): void {
        foreach ($words as $verb => [$path, $mine]) {
            foreach (['', 'complete', 'failed', 'interrupted', 'dead', 'another draft', 'no draft'] as $case) {
                [$f, $draft] = $colourAndPicture($h);

                if ($case === 'another draft') {
                    $editing($f, [$css], 'running', F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]));
                } elseif ($case !== '') {
                    $status = in_array($case, ['dead', 'no draft'], true) ? 'running' : $case;
                    [, $turn] = $editing($f, [$css], $status, $case === 'no draft' ? 0 : $draft);

                    if ($case === 'dead') {
                        $f['db']->execute('UPDATE turns SET started_at = ? WHERE id = ?', [$f['clock']->now() - 86400, $turn]);
                    }
                }

                $h->assertSame('', $byHand($f, $draft, $verb), $verb . ': ' . $case);
                $f['db']->execute("UPDATE turns SET status = 'complete'");
                $h->assertSame('', $press($f, 'change.approve', $draft), $verb . ': ' . $case);
                $h->assertContains($mine, $live($f, $path), $verb . ': ' . $case);
            }
        }
    });

    $h->run('A DRAFT EDITED BY HAND: A WORKING COPY THAT IS NOT SAFE IS REFUSED IN PLAIN WORDS, AND NOTHING IS WRITTEN', function (Harness $h) use ($css, $other): void {
        $f = F::make($h);
        $page = 'wp-content/themes/demo/page.php';
        $h->writeFile($f['site'] . '/' . $page, "<p>Welcome</p>\n");
        $draft = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n", $other => "p { margin: 1px; }\n", $page => "<p>Welcome</p>\n<img src=\"/img/hero.png\" alt=\"Old\">\n"]);
        $ask = $f['owner']['auth'] + ['change_id' => $draft];
        $one = ['path' => $page, 'src' => $f['verb']('change.show', $ask)['pictures'][0]['src']];
        $stage = $f['call']('stageFor', [$draft]);
        $h->assertTrue(link($stage->stagedPath($css), dirname($stage->stagedPath($css)) . '/twin.css'), 'A hard link can be made in the working copy.');
        clearstatcache();
        $rows = [$f['db']->select('SELECT * FROM changes ORDER BY id'), $f['db']->select('SELECT * FROM change_files ORDER BY change_id, path')];
        $unsafe = 'The working copy holds something that is not an ordinary file.';

        // Another file of the draft, the linked file itself, and a picture's description.
        $h->assertSame($unsafe, F::refusal(static fn () => $f['verb']('change.edit_file', $ask + ['path' => $other, 'content' => "p { margin: 2px; }\n"])));
        $h->assertSame($unsafe, F::refusal(static fn () => $f['verb']('change.edit_file', $ask + ['path' => $css, 'content' => "h1 { color: gold; }\n"])));
        $h->assertSame($unsafe, F::refusal(static fn () => $f['verb']('change.describe', $ask + $one + ['alt' => 'Our house'])));
        $h->assertSame(["p { margin: 1px; }\n", "h1 { color: red; }\n"], [(string) file_get_contents($stage->stagedPath($other)), (string) file_get_contents($stage->stagedPath($css))], 'The working copy is as it was.');
        $h->assertSame($rows, [$f['db']->select('SELECT * FROM changes ORDER BY id'), $f['db']->select('SELECT * FROM change_files ORDER BY change_id, path')], 'No row was written.');
    });

    $h->run('WHILE ONE IS MADE: A PUBLISH AND AN UNDO AT A SET TIME WAIT, AND RUN ONCE THE EDIT IS FINISHED', function (Harness $h) use ($css, $other, $editing, $ends, $live): void {
        $f = F::make($h);
        $none = ['published' => [], 'undone' => [], 'failed' => []];
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);

        foreach (['publish' => ['published', "h1 { color: navy; }\n", "h1 { color: teal; }\n"], 'undo' => ['undone', "h1 { color: teal; }\n", "h1 { color: navy; }\n"]] as $what => [$list, $before, $after]) {
            $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => $what, 'at' => $f['clock']->now() + 600]);
            $f['clock']->advance(700);
            [$second, $turn, $stage] = $editing($f, [$other]);
            $stage->add($css);
            $h->assertSame([$none, $none], [$f['handler']->runSchedules(), $f['handler']->runSchedules()], $what . ' waits, and has not failed.');
            $h->assertSame($before, $live($f, $css));
            $h->assertNull($f['db']->selectOne('SELECT schedule_error FROM changes WHERE id = ?', [$id])['schedule_error']);

            $ends($f, $second, $turn);
            $h->assertSame([$id], $f['handler']->runSchedules()[$list], $what . ' runs when the edit is finished.');
            $h->assertSame($after, $live($f, $css));
            $h->assertSame($none, $f['handler']->runSchedules(), 'And once only.');
        }
    });
};
