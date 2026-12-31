<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Undo never loses work done outside Webgentic. Webgentic's git record is only as new as its
 * last commit, so a file edited or added over SFTP since has to be recorded before a change is
 * written over it, or the Undo would put back a version older than the one it replaced.
 */
return static function (Harness $h): void {
    $theme = 'wp-content/themes/demo/';
    $css = F::CSS;

    $h->run('UNDO KEEPS AN SFTP EDIT: a file edited outside Webgentic before a change reads the same after its Undo', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $edited = "h1 { color: navy; }\n/* added over SFTP */\np { color: green; }\n";
        $h->writeFile($f['site'] . '/' . $css, $edited);
        $id = F::waiting($f, $f['owner'], [$css => str_replace('navy', 'red', $edited)]);

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'files' => []]);
        $h->assertContains('red', (string) file_get_contents($f['site'] . '/' . $css));
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame($edited, (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('UNDO KEEPS A FILE ADDED OVER SFTP: it goes back to how it was, not away', function (Harness $h) use ($theme): void {
        $f = F::make($h);
        $page = $theme . 'new-page.php';
        $h->writeFile($f['site'] . '/' . $page, "<h1>Added over SFTP</h1>\n");
        $id = F::waiting($f, $f['owner'], [$page => "<h1>Changed</h1>\n"]);

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'files' => []]);
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertTrue(is_file($f['site'] . '/' . $page), 'The file is still there.');
        $h->assertSame("<h1>Added over SFTP</h1>\n", (string) file_get_contents($f['site'] . '/' . $page));
    });

    $h->run('A CHANGE WITH NO SAVED EARLIER VERSION: when the version it was made from was never saved, Undo says so and writes nothing', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'files' => []]);
        $ask = $f['owner']['auth'] + ['change_id' => $id];
        $h->assertTrue($f['verb']('change.undo_check', $ask)['can_undo']);

        // As an older release left it: made from a file edited over SFTP, which git never saw.
        $f['db']->execute('UPDATE change_files SET before_sha = ? WHERE change_id = ?', [hash('sha256', "h1 { color: teal; }\n"), $id]);
        $check = $f['verb']('change.undo_check', $ask);
        $h->assertFalse($check['can_undo']);
        $h->assertContains('was not saved', $check['reason']);
        $h->assertContains('would lose the edit', F::refusalOf(fn () => $f['verb']('change.revert', $ask)));
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'Nothing is written.');
    });

    $h->run('ONLY THE FILES OF THE CHANGE are recorded first: another file someone is editing stays as it is', function (Harness $h) use ($theme, $css): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $css, "h1 { color: teal; }\n");
        $h->writeFile($f['site'] . '/' . $theme . 'other.css', "p { margin: 9px; }\n");
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'files' => []]);

        $dirty = $f['app']->git()->dirtyPaths();
        $h->assertTrue(isset($dirty[$theme . 'other.css']), 'Still not committed: it is not part of the change.');
        $h->assertFalse(isset($dirty[$css]));
        $h->assertSame(2, count(array_filter(explode("\n", $f['app']->git()->run(['log', '--format=%s', '-2'])['stdout']))));
        $h->assertContains('Edits made outside Webgentic', $f['app']->git()->run(['log', '--format=%s', '-2'])['stdout']);

        // Nothing edited outside: no extra commit.
        $next = F::waiting($f, $f['owner'], [$css => "h1 { color: pink; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $next, 'files' => []]);
        $h->assertNotContains('outside', $f['app']->git()->run(['log', '--format=%s', '-1'])['stdout']);
    });

    // ---- An older change, with a later one in the same file ----

    $sheet = static fn (string $top, string $foot): string => "h1 { color: " . $top . "; }\n" . str_repeat("p { margin: 0; }\n", 8) . "footer { color: " . $foot . "; }\n";
    $publish = static function (array $f, array $files): int {
        $id = F::waiting($f, $f['owner'], $files);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'files' => []]);

        return $id;
    };

    $h->run('UNDO AN OLDER CHANGE: only its own lines go back, and the later change in the same file stays', function (Harness $h) use ($css, $sheet, $publish): void {
        $f = F::make($h);
        $live = $f['site'] . '/' . $css;
        $read = static fn (): string => (string) file_get_contents($live);
        $publish($f, [$css => $sheet('navy', 'grey')]);
        $first = $publish($f, [$css => $sheet('red', 'grey')]);
        $second = $publish($f, [$css => $sheet('red', 'black')]);
        $ask = $f['owner']['auth'] + ['change_id' => $first];

        $check = $f['verb']('change.undo_check', $ask);
        $h->assertTrue($check['can_undo']);
        $h->assertSame([['path' => $css, 'state' => 'ready', 'beside' => true]], $check['files']);
        $h->assertSame($sheet('red', 'black'), $read(), 'The check writes nothing.');

        $f['verb']('change.revert', $ask);
        $h->assertSame($sheet('navy', 'black'), $read());

        // The Undo can be undone, and that keeps the later change too.
        $undo = (int) $f['db']->selectOne('SELECT MAX(id) AS id FROM changes')['id'];
        $h->assertSame([['path' => $css, 'state' => 'ready']], $f['verb']('change.undo_check', $f['owner']['auth'] + ['change_id' => $undo])['files']);
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $undo]);
        $h->assertSame($sheet('red', 'black'), $read());

        // And the later one, whose file has been through both, still comes out on its own.
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $second]);
        $h->assertSame($sheet('red', 'grey'), $read());
    });

    $h->run('UNDO AN OLDER CHANGE keeps an edit made on the server, also one Webgentic has not saved yet, and stops for one on the same lines', function (Harness $h) use ($css, $sheet, $publish): void {
        $f = F::make($h);
        $live = $f['site'] . '/' . $css;
        $publish($f, [$css => $sheet('navy', 'grey')]);
        $first = $publish($f, [$css => $sheet('red', 'grey')]);
        // Three lines away from either change.
        $byHand = static fn (string $css): string => substr_replace($css, 'margin: 1px', (int) strpos($css, 'margin: 0', 80), 9);
        $ask = $f['owner']['auth'] + ['change_id' => $first];
        $h->writeFile($live, str_replace('red', 'teal', $sheet('red', 'grey')));
        $h->assertSame('unsaved', $f['verb']('change.undo_check', $ask)['files'][0]['state']);
        $h->assertContains('stopped', F::refusalOf(fn () => $f['verb']('change.revert', $ask)));
        $h->assertSame(str_replace('red', 'teal', $sheet('red', 'grey')), (string) file_get_contents($live), 'Nothing is written.');
        $commits = static fn (): array => array_filter(explode("\n", $f['app']->git()->run(['log', '--format=%s', '-9'])['stdout']));
        $before = count($commits());

        $h->writeFile($live, $byHand($sheet('red', 'grey')));
        $h->assertSame([['path' => $css, 'state' => 'ready', 'beside' => true]], $f['verb']('change.undo_check', $ask)['files']);
        $f['verb']('change.revert', $ask);
        $h->assertSame($byHand($sheet('navy', 'grey')), (string) file_get_contents($live));
        $h->assertSame($before + 2, count($commits()), 'The edit is saved on its own, then the Undo.');
        $h->assertContains('Edits made outside Webgentic', array_values($commits())[1]);

        // "Publish again" goes back to the moment before: with the edit.
        $undo = (int) $f['db']->selectOne('SELECT MAX(id) AS id FROM changes')['id'];
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $undo]);
        $h->assertSame($byHand($sheet('red', 'grey')), (string) file_get_contents($live));
    });

    $h->run('UNDO stops when another file has come to use what it takes away, and names it; not for a name that was used before', function (Harness $h) use ($theme, $publish): void {
        $f = F::make($h);
        [$one, $two, $sheet, $page] = [$theme . 'one.php', $theme . 'two.php', $theme . 'one.css', $theme . 'two.css'];
        $publish($f, [$one => "<?php\necho 1;\n", $two => "<?php\necho 2;\n", $sheet => "a { top: 0; }\n", $page => "b { top: 0; }\n"]);
        $check = static fn (int $id): array => $f['verb']('change.undo_check', $f['owner']['auth'] + ['change_id' => $id]);
        $undo = static fn (int $id): string => F::refusalOf(fn () => $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $id]));

        foreach (
            [
            [$one, "<?php\necho 1;\nfunction demo_vat() { return 2; }\n", $two, "<?php\necho demo_vat();\n", 'demo_vat'],
            [$one, "<?php\necho 1;\nfunction demo_hook() { return 2; }\n", $two, "<?php\nadd_filter('price', 'demo_hook');\n", 'demo_hook'],
            [$one, "<?php\necho 1;\nclass DemoCart { function add() {} }\n", $two, "<?php\nnew DemoCart();\n", 'DemoCart'],
            [$one, "<?php\necho 1;\ndefine('DEMO_RATE', 2);\n", $two, "<?php\necho DEMO_RATE;\n", 'DEMO_RATE'],
            [$sheet, "a { top: 0; }\n:root { --brand: red; }\n", $page, "b { color: var(--brand); }\n", '--brand'],
            ] as [$path, $brings, $other, $uses, $name]
        ) {
            [$was, $had] = [(string) file_get_contents($f['site'] . '/' . $path), (string) file_get_contents($f['site'] . '/' . $other)];
            $first = $publish($f, [$path => $brings]);
            $later = $publish($f, [$other => $uses]);
            $h->assertSame([false, 'used'], [$check($first)['can_undo'], $check($first)['files'][0]['state']], $name);
            $h->assertContains(basename($other) . ' uses ' . $name, $check($first)['reason']);
            $h->assertContains(basename($other) . ' uses ' . $name, $undo($first));
            $h->assertSame([$brings, $uses], [(string) file_get_contents($f['site'] . '/' . $path), (string) file_get_contents($f['site'] . '/' . $other)], 'Nothing is written.');

            // The later one first, then this one.
            $h->assertSame(['', ''], [$undo($later), $undo($first)], $name);
            $h->assertSame([$was, $had], [(string) file_get_contents($f['site'] . '/' . $path), (string) file_get_contents($f['site'] . '/' . $other)]);
        }

        // An edit on the server that uses it counts too. A word that only looks like it does not.
        $first = $publish($f, [$one => "<?php\necho 1;\nfunction demo_tax() { return 2; }\n"]);
        $h->writeFile($f['site'] . '/' . $two, "<?php\necho demo_tax();\n");
        $h->assertSame('used', $check($first)['files'][0]['state']);
        $h->writeFile($f['site'] . '/' . $two, "<?php\necho demo_tax_free();\n");
        $h->assertTrue($check($first)['can_undo']);
        $h->assertSame('', $undo($first));

        // It was called before the change that brings a second one like it.
        $publish($f, [$two => "<?php\nif (function_exists('demo_old')) { demo_old(); }\n"]);
        $first = $publish($f, [$one => "<?php\necho 1;\nfunction demo_old() { return 2; }\n"]);
        $publish($f, [$two => "<?php\nif (function_exists('demo_old')) { demo_old(); }\necho 5;\n"]);
        $h->assertSame('', $undo($first));
    });

    $h->run('UNDO AN OLDER CHANGE stops for an edit somebody has told git to record, and where there is nothing left to take back', function (Harness $h) use ($css, $sheet, $publish): void {
        $f = F::make($h);
        $live = $f['site'] . '/' . $css;
        $publish($f, [$css => $sheet('navy', 'grey')]);
        $first = $publish($f, [$css => $sheet('red', 'grey')]);
        $ask = $f['owner']['auth'] + ['change_id' => $first];

        // By hand, with git add; then the file is put back as it was.
        $h->writeFile($live, $sheet('red', 'gold'));
        exec('git -C ' . escapeshellarg($f['site']) . ' add ' . escapeshellarg($css) . ' 2>&1', $said, $code);
        $h->assertSame(0, $code, implode("\n", $said));
        $h->writeFile($live, $sheet('red', 'grey'));
        $h->assertSame('unsaved', $f['verb']('change.undo_check', $ask)['files'][0]['state']);
        $h->assertContains('stopped', F::refusalOf(fn () => $f['verb']('change.revert', $ask)));
        $h->assertContains('gold', $f['app']->git()->run(['show', ':' . $css])['stdout'], 'What was to be recorded still is.');
        exec('git -C ' . escapeshellarg($f['site']) . ' reset -q -- ' . escapeshellarg($css) . ' 2>&1', $said, $code);

        // Somebody has taken it back by hand already.
        $h->writeFile($live, $sheet('navy', 'gold'));
        $h->assertFalse($f['verb']('change.undo_check', $ask)['can_undo']);
        $h->assertContains('stopped', F::refusalOf(fn () => $f['verb']('change.revert', $ask)));
        $h->assertSame($sheet('navy', 'gold'), (string) file_get_contents($live));
    });

    $h->run('UNDO AN OLDER CHANGE stops when both changed the same lines, and writes no file at all', function (Harness $h) use ($css, $sheet, $publish, $theme): void {
        $f = F::make($h);
        $other = $theme . 'other.css';
        $publish($f, [$css => $sheet('navy', 'grey')]);
        $first = $publish($f, [$other => "p { margin: 5px; }\n", $css => $sheet('red', 'grey')]);
        $publish($f, [$css => $sheet('pink', 'grey')]);
        $ask = $f['owner']['auth'] + ['change_id' => $first];
        $check = $f['verb']('change.undo_check', $ask);
        $h->assertFalse($check['can_undo']);
        $h->assertSame(['ready', 'changed'], [array_column($check['files'], 'state', 'path')[$other], array_column($check['files'], 'state', 'path')[$css]]);
        $h->assertContains('stopped', F::refusalOf(fn () => $f['verb']('change.revert', $ask)));
        $h->assertSame($sheet('pink', 'grey'), (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertSame("p { margin: 5px; }\n", (string) file_get_contents($f['site'] . '/' . $other));
    });

    $h->run('UNDO AN OLDER CHANGE stops when the later one uses what it brought, or the file would not work', function (Harness $h) use ($theme, $publish): void {
        $gap = str_repeat("// nothing\n", 6);
        $cases = [
            // path, before, after the first change, after the second, goes back?
            'a function the later change calls' => ['a.php', "<?php\n\n" . $gap . "echo 1;\n", "<?php\nfunction demo_vat(\$n) { return \$n * 1.2; }\n" . $gap . "echo 1;\n", "<?php\nfunction demo_vat(\$n) { return \$n * 1.2; }\n" . $gap . "echo demo_vat(1);\n", false],
            'a function called by its name in words' => ['b.php', "<?php\n\n" . $gap . "echo 1;\n", "<?php\nfunction demo_vat() { return 2; }\n" . $gap . "echo 1;\n", "<?php\nfunction demo_vat() { return 2; }\n" . $gap . "add_filter('price', 'demo_vat');\n", false],
            'a value the later change reads' => ['c.php', "<?php\n\n" . $gap . "echo 1;\n", "<?php\n\$rate = 2;\n" . $gap . "echo 1;\n", "<?php\n\$rate = 2;\n" . $gap . "echo \$rate;\n", false],
            'a function the later change took away, which a line coming back calls' => ['i.php', "<?php\necho demo_tax();\n" . $gap . "function demo_tax() { return 2; }\n", "<?php\necho 2;\n" . $gap . "function demo_tax() { return 2; }\n", "<?php\necho 2;\n" . $gap . "echo 3;\n", false],
            'a value set with define()' => ['j.php', "<?php\n\n" . $gap . "echo 1;\n", "<?php\ndefine('DEMO_RATE', 2);\n" . $gap . "echo 1;\n", "<?php\ndefine('DEMO_RATE', 2);\n" . $gap . "echo DEMO_RATE;\n", false],
            'a file it included, whose names are not known' => ['k.php', "<?php\n\n" . $gap . "echo 1;\n", "<?php\nrequire 'demo-lib.php';\n" . $gap . "echo 1;\n", "<?php\nrequire 'demo-lib.php';\n" . $gap . "echo demo_from_lib();\n", false],
            'a script in the page the later change uses' => ['l.php', "<p>Hi</p>\n" . $gap . "<p>End</p>\n", "<script>var demoMenu = 1;</script>\n" . $gap . "<p>End</p>\n", "<script>var demoMenu = 1;</script>\n" . $gap . "<script>demoMenu++;</script>\n", false],
            'an object the later change uses' => ['m.php', "<?php\n\n" . $gap . "echo 1;\n", "<?php\n\$menu = new ArrayObject([]);\n" . $gap . "echo 1;\n", "<?php\n\$menu = new ArrayObject([]);\n" . $gap . "echo \$menu->count();\n", false],
            'a value the later change takes from' => ['n.php', "<?php\n\n" . $gap . "echo 1;\n", "<?php\ndefine('DEMO_FEE', 2);\n" . $gap . "echo 1;\n", "<?php\ndefine('DEMO_FEE', 2);\n" . $gap . "echo DEMO_FEE-1;\n", false],
            'a function the later change wrote again, which would be there twice' => ['o.php', "<?php\nfunction demo_foo() { return 1; }\n" . $gap . "echo 1;\n", "<?php\n\n" . $gap . "echo 1;\n", "<?php\n\n" . $gap . "function demo_foo() { return 2; }\n", false],
            'how a function is called' => ['p.php', "<?php\nfunction demo_bar(\$a) { return 1; }\n" . $gap . "echo demo_bar(1);\n", "<?php\nfunction demo_bar(\$a = 1) { return 1; }\n" . $gap . "echo demo_bar(1);\n", "<?php\nfunction demo_bar(\$a = 1) { return 1; }\n" . $gap . "echo demo_bar();\n", false],
            'one more file included beside another' => ['q.php', "<?php\nrequire 'one.php';\n\n" . $gap . "echo 1;\n", "<?php\nrequire 'one.php';\nrequire 'two.php';\n" . $gap . "echo 1;\n", "<?php\nrequire 'one.php';\nrequire 'two.php';\n" . $gap . "echo demo_from_two();\n", false],
            'a value made safe, which the later change prints' => ['r.php', "<?php\n\$id = \$_GET['id'];\n" . $gap . "echo 1;\n", "<?php\n\$id = intval(\$_GET['id']);\n" . $gap . "echo 1;\n", "<?php\n\$id = intval(\$_GET['id']);\n" . $gap . "echo \$id;\n", false],
            'a line of its own, whole' => ['d.php', "<?php\necho 0;\n" . $gap . "echo 1;\n", "<?php\nif (true) { echo 0; }\n" . $gap . "echo 1;\n", "<?php\nif (true) { echo 0; }\n" . $gap . "echo 3;\n", true],
            'a colour name the later change uses' => ['e.css', "a { top: 0; }\n" . $gap . "b { top: 0; }\n", ":root { --brand: red; }\n" . $gap . "b { top: 0; }\n", ":root { --brand: red; }\n" . $gap . "b { color: var(--brand); }\n", false],
            'a script name the later change uses' => ['f.js', "var a = 1;\n" . $gap . "a = 2;\n", "var a = 1, menu = 3;\n" . $gap . "a = 2;\n", "var a = 1, menu = 3;\n" . $gap . "a = menu;\n", false],
            'words a visitor reads' => ['g.php', "<h2>Old</h2>\n" . $gap . "<h2>Other</h2>\n", "<h2>The first change</h2>\n" . $gap . "<h2>Other</h2>\n", "<h2>The first change</h2>\n" . $gap . "<h2>The second change</h2>\n", true],
            'a kind of file whose rules are not known here' => ['h.yml', "a: 1\n" . $gap . "b: 1\n", "a: 2\n" . $gap . "b: 1\n", "a: 2\n" . $gap . "b: 2\n", false],
        ];
        $f = F::make($h);

        foreach ($cases as $what => [$name, $before, $after, $later, $back]) {
            $path = $theme . $name;
            $publish($f, [$path => $before]);
            $first = $publish($f, [$path => $after]);
            $publish($f, [$path => $later]);
            $ask = $f['owner']['auth'] + ['change_id' => $first];
            $h->assertSame($back, $f['verb']('change.undo_check', $ask)['can_undo'], $what);
            $said = F::refusalOf(fn () => $f['verb']('change.revert', $ask));
            $h->assertSame($back, $said === '', $what . ': ' . $said);

            if (!$back) {
                $h->assertSame($later, (string) file_get_contents($f['site'] . '/' . $path), $what);
            }
        }
    });
};
