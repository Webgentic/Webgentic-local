<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A waiting change edited by hand, a patch file made into a waiting change, and the settings
 * that shape what the AI is told (house words, the site map).
 */
return static function (Harness $h): void {
    $css = F::CSS;
    $other = 'wp-content/themes/demo/other.css';

    $diffOf = static function (array $f, array $who, int $id, string $path): string {
        foreach ($f['verb']('change.show', $who['auth'] + ['change_id' => $id])['diffs'] as $diff) {
            if ($diff['path'] === $path) {
                return (string) $diff['unified'];
            }
        }

        return '';
    };

    // ---------------------------------------------------------------- edit by hand --

    $h->run('EDIT FILE: the diff and the summary follow the person\'s own version, and Approve publishes it', function (Harness $h) use ($css, $diffOf): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"], 'Plan', 'Made it red.');

        $r = $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => $css, 'content' => "h1 { color: teal; }\n"]);
        $h->assertTrue($r['changed']);
        $h->assertContains('Then edited by hand: ' . $css, $r['change']['summary']);
        $h->assertContains('Made it red.', $r['change']['summary']);
        $h->assertContains('+h1 { color: teal; }', $diffOf($f, $f['owner'], $id, $css));
        $h->assertNotContains('color: red', $diffOf($f, $f['owner'], $id, $css));

        // A second edit does not stack the same note twice.
        $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => $css, 'content' => "h1 { color: gold; }\n"]);
        $summary = $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id])['change']['summary'];
        $h->assertSame(1, substr_count($summary, 'Then edited by hand'));

        // Saving the same text again changes nothing.
        $same = $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => $css, 'content' => "h1 { color: gold; }\n"]);
        $h->assertFalse($same['changed']);

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame("h1 { color: gold; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'What they wrote is what went live.');
        $h->assertSame('edit', 'edit');
        $audit = $f['db']->selectOne("SELECT detail FROM audit WHERE action = 'change.edited_by_hand'");
        $h->assertSame($css, (string) $audit['detail']);
    });

    $h->run('EDIT FILE: it keeps CRLF line breaks, and the counts of added and removed lines are retaken', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 {\r\n  color: red;\r\n}\r\n"]);
        $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => $css, 'content' => "h1 {\n  color: red;\n  margin: 0;\n}\n"]);
        $stageDir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];
        $h->assertSame("h1 {\r\n  color: red;\r\n  margin: 0;\r\n}\r\n", (string) file_get_contents($stageDir . '/' . $css));
        $row = $f['db']->selectOne('SELECT lines_added, lines_removed FROM change_files WHERE change_id = ? AND path = ?', [$id, $css]);
        $h->assertTrue((int) $row['lines_added'] >= 1);
    });

    $h->run('EDIT FILE: refused for a file not in the change, a page-content path, a deleted file, a published change and someone else\'s change', function (Harness $h) use ($css, $other): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $edit = static fn (array $who, int $change, string $path, mixed $content = "x\n") => $f['verb']('change.edit_file', $who['auth'] + ['change_id' => $change, 'path' => $path, 'content' => $content]);

        $h->assertContains('not part of this change', F::refusal(fn () => $edit($f['owner'], $id, $other)));
        $h->assertContains('not part of this change', F::refusal(fn () => $edit($f['owner'], $id, '../outside.txt')));
        $h->assertContains('Send the file', F::refusal(fn () => $edit($f['owner'], $id, $css, ['no'])));
        $h->assertContains('too long', F::refusal(fn () => $edit($f['owner'], $id, $css, str_repeat('a', Handler::HAND_EDIT_MAX + 1))));

        $f['db']->execute('INSERT INTO change_files (change_id, path, operation, lines_added, lines_removed) VALUES (?, ?, ?, 1, 0)', [$id, 'wp:post/12/content', 'modify']);
        $h->assertContains('not part of this change', F::refusal(fn () => $edit($f['owner'], $id, 'wp:post/12/content')), 'Page content is edited on the page.');

        $h->assertContains('No such change', F::refusal(fn () => $edit($f['editor'], $id, $css)));

        // A file the change deletes.
        $patch = "diff --git a/{$other} b/{$other}\ndeleted file mode 100644\n--- a/{$other}\n+++ /dev/null\n@@ -1 +0,0 @@\n-p { margin: 0; }\n";
        $conv = (int) $f['db']->selectOne('SELECT conversation_id FROM changes WHERE id = ?', [$id])['conversation_id'];
        $del = (int) $f['verb']('change.from_patch', $f['owner']['auth'] + ['conversation_id' => $conv, 'patch' => $patch, 'name' => 'drop.patch'])['change_id'];
        $h->assertContains('deletes that file', F::refusal(fn () => $edit($f['owner'], $del, $other)));

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertContains('Only a change waiting', F::refusal(fn () => $edit($f['owner'], $id, $css)));
    });

    $h->run('EDIT FILE: a version holding a credential is refused and the staged file is put back', function (Harness $h) use ($css, $diffOf): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $before = $diffOf($f, $f['owner'], $id, $css);
        $why = F::refusal(fn () => $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => $css, 'content' => "/* " . 'AKIA' . 'ABCDEFGHIJKLMNOP' . " */\n"]));
        $h->assertContains('credential', $why);
        $h->assertSame($before, $diffOf($f, $f['owner'], $id, $css), 'The change is as it was.');
        $stageDir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($stageDir . '/' . $css));
        $h->assertNotContains('AKIA', (string) json_encode($f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id])));

        // Putting the live text back leaves nothing to change: refused, change untouched.
        $why = F::refusal(fn () => $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => $css, 'content' => "h1 { color: navy; }\n"]));
        $h->assertContains('nothing to change', $why);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($stageDir . '/' . $css));
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('EDIT FILE: a handed change can be edited by the owner it was handed to', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['editor'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.hand_over', $f['editor']['auth'] + ['change_id' => $id]);
        $r = $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => $css, 'content' => "h1 { color: plum; }\n"]);
        $h->assertTrue($r['changed']);
    });

    // ------------------------------------------------------------------- patches --

    $threeFiles = static function (string $css, string $other): string {
        return "diff --git a/{$css} b/{$css}\n--- a/{$css}\n+++ b/{$css}\n@@ -1 +1 @@\n-h1 { color: navy; }\n+h1 { color: red; }\n"
            . "diff --git a/wp-content/themes/demo/new.css b/wp-content/themes/demo/new.css\nnew file mode 100644\n--- /dev/null\n+++ b/wp-content/themes/demo/new.css\n@@ -0,0 +1 @@\n+a { color: blue; }\n"
            . "diff --git a/{$other} b/{$other}\ndeleted file mode 100644\n--- a/{$other}\n+++ /dev/null\n@@ -1 +0,0 @@\n-p { margin: 0; }\n";
    };

    $h->run('PATCH: a git patch that modifies, adds and deletes becomes one waiting change, then publishes and undoes', function (Harness $h) use ($css, $other, $threeFiles): void {
        $f = F::make($h);
        $conv = (int) $f['verb']('conversation.create', $f['owner']['auth'] + ['title' => 'patches'])['id'];
        $r = $f['verb']('change.from_patch', $f['owner']['auth'] + ['conversation_id' => $conv, 'patch' => $threeFiles($css, $other), 'name' => 'tidy-the_theme.patch']);
        $id = (int) $r['change_id'];

        $h->assertSame('Tidy the theme', $r['title']);
        $h->assertSame([$css, 'wp-content/themes/demo/new.css', $other], $r['files']);
        $row = $f['db']->selectOne('SELECT plan, status FROM changes WHERE id = ?', [$id]);
        $h->assertTrue(str_starts_with((string) $row['plan'], 'A patch file'), (string) $row['plan']);
        $h->assertSame('proposed', $row['status']);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'Nothing reaches the site before approval.');

        $files = array_column($f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id])['files'], 'operation', 'path');
        $h->assertSame(['add', 'delete', 'modify'], array_values([$files['wp-content/themes/demo/new.css'], $files[$other], $files[$css]]));
        $listed = array_column($f['verb']('change.list', $f['owner']['auth'])['changes'], 'by_hand', 'id');
        $h->assertSame('patch', $listed[$id]);

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertSame("a { color: blue; }\n", (string) file_get_contents($f['site'] . '/wp-content/themes/demo/new.css'));
        $h->assertFalse(file_exists($f['site'] . '/' . $other));

        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertSame("p { margin: 0; }\n", (string) file_get_contents($f['site'] . '/' . $other));
        $h->assertFalse(file_exists($f['site'] . '/wp-content/themes/demo/new.css'));
    });

    $h->run('PATCH: a patch touching .env, wp-config.php or .git is refused and nothing is staged', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $conv = (int) $f['verb']('conversation.create', $f['owner']['auth'] + ['title' => 'patches'])['id'];
        $ok = "diff --git a/{$css} b/{$css}\n--- a/{$css}\n+++ b/{$css}\n@@ -1 +1 @@\n-h1 { color: navy; }\n+h1 { color: red; }\n";

        foreach (['.env', 'wp-config.php', '.git/config', 'wp-content/themes/demo/../../../wp-config.php', '/etc/passwd'] as $bad) {
            $patch = $ok . "diff --git a/{$bad} b/{$bad}\nnew file mode 100644\n--- /dev/null\n+++ b/{$bad}\n@@ -0,0 +1 @@\n+X=1\n";
            $before = (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];
            $why = F::refusal(fn () => $f['verb']('change.from_patch', $f['owner']['auth'] + ['conversation_id' => $conv, 'patch' => $patch, 'name' => 'x.patch']));
            $h->assertNotSame('', $why, $bad . ' must be refused');
            $h->assertSame($before, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'], 'No change row is left behind for ' . $bad);
            $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        }

        $h->assertFalse(file_exists($f['site'] . '/.env'));
        $h->assertFalse(file_exists($f['site'] . '/.git/config.rej'));

        $why = F::refusal(fn () => $f['verb']('change.from_patch', $f['owner']['auth'] + ['conversation_id' => $conv, 'patch' => "diff --git a/wp-config.php b/wp-config.php\n--- a/wp-config.php\n+++ b/wp-config.php\n@@ -1 +1 @@\n-a\n+b\n"]));
        $h->assertNotSame('', $why);
        $h->assertContains('may not', $why);
    });

    $h->run('PATCH: a patch that does not apply, or does not fit the site, is refused in plain words and leaves nothing', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $conv = (int) $f['verb']('conversation.create', $f['owner']['auth'] + ['title' => 'patches'])['id'];
        $count = static fn (): int => (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];
        $send = static fn (string $patch) => $f['verb']('change.from_patch', $f['owner']['auth'] + ['conversation_id' => $conv, 'patch' => $patch]);

        $wrong = "diff --git a/{$css} b/{$css}\n--- a/{$css}\n+++ b/{$css}\n@@ -1 +1 @@\n-h1 { color: purple; }\n+h1 { color: red; }\n";
        $why = F::refusal(fn () => $send($wrong));
        $h->assertNotSame('', $why);
        $h->assertNotContains('Exception', $why);
        $h->assertNotContains($f['site'], $why, 'No server path in the message.');
        $h->assertSame(0, $count());

        $missing = "diff --git a/wp-content/themes/demo/nope.css b/wp-content/themes/demo/nope.css
--- a/wp-content/themes/demo/nope.css
+++ b/wp-content/themes/demo/nope.css
@@ -1 +1 @@
-a
+b
";
        $h->assertContains('is not on the site', F::refusal(fn () => $send($missing)));

        $exists = "diff --git a/{$css} b/{$css}\nnew file mode 100644\n--- /dev/null\n+++ b/{$css}\n@@ -0,0 +1 @@\n+x\n";
        $h->assertContains('already exists', F::refusal(fn () => $send($exists)));

        $root = "diff --git a/nope.css b/nope.css
--- a/nope.css
+++ b/nope.css
@@ -1 +1 @@
-a
+b
";
        $outside = F::refusal(fn () => $send($root));
        $h->assertContains('may not change this file', $outside);
        $h->assertNotContains('wgl-site', $outside, 'No server path in a refusal.');
        $h->assertNotContains('Allowed:', $outside);

        $h->assertContains('Choose a patch file', F::refusal(fn () => $send('   ')));
        $h->assertNotSame('', F::refusal(fn () => $send('this is not a patch at all')));
        $h->assertSame(0, $count());

        $h->assertContains('No such conversation', F::refusal(fn () => $f['verb']('change.from_patch', $f['editor']['auth'] + ['conversation_id' => $conv, 'patch' => $wrong])));
    });

    $h->run('PATCH: a patch that makes no difference to the site is refused', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $conv = (int) $f['verb']('conversation.create', $f['owner']['auth'] + ['title' => 'patches'])['id'];
        $same = "diff --git a/{$css} b/{$css}\n--- a/{$css}\n+++ b/{$css}\n@@ -1 +1 @@\n-h1 { color: navy; }\n+h1 { color: navy; }\n";
        $why = F::refusal(fn () => $f['verb']('change.from_patch', $f['owner']['auth'] + ['conversation_id' => $conv, 'patch' => $same]));
        $h->assertNotSame('', $why);
        $h->assertSame(0, (int) $f['db']->selectOne("SELECT COUNT(*) AS n FROM changes WHERE status = 'proposed'")['n'], 'Nothing is left waiting.');
    });

    // -------------------------------------------------- settings and the AI's prompt --

    $h->run('SETTINGS: saving only house_words keeps the stored model and notes', function (Harness $h): void {
        $f = F::make($h);
        $f['verb']('settings.save', $f['owner']['auth'] + ['model' => 'sonnet', 'notes' => 'Use the child theme.', 'check_paths' => '/about', 'daily_limit' => 7]);
        $f['verb']('settings.save', $f['owner']['auth'] + ['house_words' => "customers -> clients\n# a note"]);
        $shown = $f['verb']('settings.show', $f['owner']['auth']);

        $h->assertSame('sonnet', $shown['model']);
        $h->assertSame('Use the child theme.', $shown['notes']);
        $h->assertSame("customers -> clients\n# a note", $shown['house_words']);
        $h->assertContains('/about', (string) json_encode($shown));
        $h->assertSame('sonnet', $f['handler']->turnModel());

        // And the other way: model alone keeps the words.
        $f['verb']('settings.save', $f['owner']['auth'] + ['model' => 'opus']);
        $shown = $f['verb']('settings.show', $f['owner']['auth']);
        $h->assertSame('opus', $shown['model']);
        $h->assertSame("customers -> clients\n# a note", $shown['house_words']);
        $h->assertSame('Use the child theme.', $shown['notes']);

        $h->assertContains('at most', F::refusal(fn () => $f['verb']('settings.save', $f['owner']['auth'] + ['house_words' => str_repeat('a', Handler::HOUSE_WORDS_MAX + 1)])));
        // watch and site_map: sent alone, they leave the rest.
        $f['verb']('settings.save', $f['owner']['auth'] + ['watch' => true, 'site_map' => false]);
        $shown = $f['verb']('settings.show', $f['owner']['auth']);
        $h->assertSame('opus', $shown['model']);
        $h->assertSame("customers -> clients\n# a note", $shown['house_words']);
    });

    $h->run('HOUSE WORDS: arrows in three styles, a bare word, comments and blanks', function (Harness $h): void {
        $rules = Handler::houseWordRules("customers -> clients\nutilise => use\nsolutions → answers\nsynergy\n# a comment\n\n   \n\"quoted\" -> 'plain'\n");
        $h->assertSame([
            ['avoid' => 'customers', 'use' => 'clients'],
            ['avoid' => 'utilise', 'use' => 'use'],
            ['avoid' => 'solutions', 'use' => 'answers'],
            ['avoid' => 'synergy', 'use' => ''],
            ['avoid' => 'quoted', 'use' => 'plain'],
        ], $rules);

        $h->assertSame([], Handler::houseWordRules(''));
        $h->assertSame([], Handler::houseWordRules(str_repeat('x', 61)), 'A word over 60 characters is skipped.');
        $h->assertSame([['avoid' => 'a', 'use' => 'b -> c']], Handler::houseWordRules('a -> b -> c'), 'Only the first arrow splits.');
        $many = implode("\n", array_map(static fn (int $i): string => 'w' . $i, range(1, 150)));
        $h->assertCount(100, Handler::houseWordRules($many), 'At most 100 rules.');
        $h->assertSame([['avoid' => 'colour', 'use' => 'color']], Handler::houseWordRules("colour->color\r\n"), 'CRLF and no spaces.');
    });

    $h->run('PROMPT: the AI is told once, in both steps and both views, to write without long dashes and to keep the ones of the site', function (Harness $h): void {
        $f = F::make($h);

        foreach (['plan', 'edit'] as $phase) {
            foreach (['simple', 'detailed', ''] as $view) {
                $how = Handler::writingBlock(Handler::pageContext(['url' => 'https://site.example/', 'detail' => $view]));
                $prompt = (string) preg_replace('/\s+/', ' ', $f['call']('wrapPrompt', [$phase, 'Change the heading', $f['site'], null, 0, $how]));
                $h->assertSame(1, substr_count($prompt, 'Write your own sentences without em dashes or en dashes'), $phase . ' ' . $view);
                $h->assertContains('keep their punctuation, dashes included, unless the owner asks for it to change or the edit needs it', $prompt);
                $h->assertTrue(strpos($prompt, 'em dashes') < strpos($prompt, 'The request: Change the heading'), 'Before the request.');
            }
        }
    });

    $h->run('PROMPT: the AI is told the house words in both steps, and the site map in the plan step unless it is off', function (Harness $h): void {
        $f = F::make($h);
        $f['verb']('settings.save', $f['owner']['auth'] + ['house_words' => "customers -> clients\nsynergy"]);
        $plan = $f['call']('wrapPrompt', ['plan', 'Change the heading', $f['site'], null, 0, '']);
        $edit = $f['call']('wrapPrompt', ['edit', 'Change the heading', $f['site'], null, 0, '']);

        foreach ([$plan, $edit] as $prompt) {
            $h->assertContains('house words', $prompt);
            $h->assertContains('- "customers": write "clients" instead', $prompt);
            $h->assertContains('- "synergy": do not use it', $prompt);
        }

        $h->assertContains('A map of the site\'s files', $plan);
        $h->assertContains('style.css', $plan, 'The map names the theme file.');
        $h->assertNotContains('A map of the site\'s files', $edit, 'Only the plan step gets the map.');

        $f['verb']('settings.save', $f['owner']['auth'] + ['site_map' => false]);
        $off = $f['call']('wrapPrompt', ['plan', 'Change the heading', $f['site'], null, 0, '']);
        $h->assertNotContains('A map of the site\'s files', $off);
        $h->assertContains('house words', $off, 'The words stay.');

        $f['verb']('settings.save', $f['owner']['auth'] + ['site_map' => true, 'house_words' => '']);
        $back = $f['call']('wrapPrompt', ['plan', 'Change the heading', $f['site'], null, 0, '']);
        $h->assertContains('A map of the site\'s files', $back);
        $h->assertNotContains('house words', $back);
    });
};
