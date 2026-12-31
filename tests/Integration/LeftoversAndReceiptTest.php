<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Change\CodeAdvice;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * Debugging left in the code, heavy pictures and SVG pictures with scripts, files the whole site
 * depends on, what Undo would do before it runs, a change's receipt, and the page's kind in the
 * hint sent to Claude.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/wp-content/themes/demo/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n");
        $h->writeFile($site . '/wp-content/themes/demo/footer.php', "<footer>Hi</footer>\n");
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
            return (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);
        };

        $db = $app->database();
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'colours'])['id'];

        $propose = static function (array $files, int $in) use ($call, $db): int {
            $id = (int) $call('prepareStage', [$in, ['files' => array_keys($files), 'plan' => 'Plan.', 'title' => 'A | change']]);
            $stageDir = (string) $db->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];

            foreach ($files as $path => $bytes) {
                if (!is_dir(dirname($stageDir . '/' . $path))) {
                    mkdir(dirname($stageDir . '/' . $path), 0777, true);
                }

                file_put_contents($stageDir . '/' . $path, $bytes);
            }

            $call('finaliseProposal', [$id, 'Made the footer friendlier.']);

            return $id;
        };

        return compact('app', 'site', 'client', 'auth', 'otherAuth', 'db', 'conversation', 'propose');
    };

    $added = static function (string $path, string $bytes, string $operation = FileDiff::ADD): FileDiff {
        return new FileDiff($path, $operation, null, 'x', substr_count($bytes, "\n"), 0, '');
    };

    $messages = static fn (array $found, string $kind): string => implode(' | ', array_column(
        array_filter($found, static fn (array $c): bool => $c['kind'] === $kind),
        'message'
    ));

    $h->run('debugging left in: PHP dumps, phpinfo, shown errors, console and debugger lines, a Twig dump; quiet on safe lines', function (Harness $h) use ($added, $messages): void {
        $php = "<?php\nvar_dump(\$x);\n\$s = print_r(\$x, true);\nphpinfo();\nini_set('display_errors', '1');\n// var_dump(\$y);\n\$a->var_dump(1);\nprint_r(\$z);\n";
        $found = CodeAdvice::code($added('wp-content/themes/demo/a.php', $php), $php, []);
        $debug = $messages($found, CodeAdvice::KIND_DEBUG);
        $h->assertContains('Line 2 prints debugging output (var_dump)', $debug);
        $h->assertNotContains('Line 3', $debug, 'print_r with true returns its text instead of printing it.');
        $h->assertContains('Line 4 shows phpinfo()', $debug);
        $h->assertContains('Line 5 shows PHP errors to visitors', $debug);
        $h->assertNotContains('Line 6', $debug, 'A comment is not code.');
        $h->assertNotContains('Line 7', $debug, 'A method of that name is not the built-in one.');
        $h->assertContains('Line 8 prints debugging output (print_r)', $debug);

        $js = "const a = 1;\nconsole.log(a);\ndebugger;\nif (x) { debugger; }\nconst word = 'Open the debugger';\nalert('hi');\nwindow.myalert(1);\n";
        $found = CodeAdvice::code($added('wp-content/themes/demo/a.js', $js), $js, []);
        $debug = $messages($found, CodeAdvice::KIND_DEBUG);
        $h->assertContains('Line 2 writes to the browser console', $debug);
        $h->assertContains('Line 3 stops the browser in its debugger', $debug);
        $h->assertContains('Line 4 stops the browser', $debug);
        $h->assertNotContains('Line 5', $debug, 'The word in a sentence is not a debugger statement.');
        $h->assertContains('Line 6 shows a pop-up box', $debug);
        $h->assertNotContains('Line 7', $debug, 'A method that ends in "alert" is not alert().');

        $twig = "<h1>{{ title }}</h1>\n{{ dump(node) }}\n{{- kint(page) }}\n{#\n *   {{ dump(info_split) }}\n#}\n";
        $found = CodeAdvice::code($added('web/themes/custom/a/page.html.twig', $twig), $twig, []);
        $debug = $messages($found, CodeAdvice::KIND_DEBUG);
        $h->assertContains('Line 2 prints debugging output (a Twig dump)', $debug);
        $h->assertContains('Line 3', $debug);
        $h->assertNotContains('Line 1', $debug);
        $h->assertNotContains('Line 5', $debug, 'An example inside a Twig comment block (Drupal core documents variables so) is not code.');

        // Magento core has both: its own modal alert, and logging guarded on purpose.
        $magento = "alert({ content: 'Saved' });\nalert(\n    { title: 'x' }\n);\nwindow.console && console.log(status);\n";
        $found = CodeAdvice::code($added('app/design/frontend/A/b/web/js/a.js', $magento), $magento, []);
        $h->assertSame('', $messages($found, CodeAdvice::KIND_DEBUG), 'Magento\'s alert widget and a guarded console.log are not leftovers.');
    });

    $h->run('pictures: a heavy one is named with its size, a light or removed one is not; an SVG with a script is named', function (Harness $h) use ($added, $messages): void {
        $heavy = CodeAdvice::heavyPicture($added('wp-content/themes/demo/img/hero.jpg', ''), 1_400_000);
        $h->assertTrue($heavy !== null, 'A 1.4 MB picture is named.');
        $h->assertContains('This picture is 1.3 MB', (string) ($heavy['message'] ?? ''));
        $h->assertSame(CodeAdvice::KIND_MEDIA, $heavy['kind'] ?? '');
        $h->assertContains('620 KB', (string) (CodeAdvice::heavyPicture($added('a/b.png', ''), 635_000)['message'] ?? ''));
        $h->assertSame(null, CodeAdvice::heavyPicture($added('a/b.png', ''), 120_000), 'A light picture is not named.');
        $h->assertSame(null, CodeAdvice::heavyPicture($added('a/b.png', '', FileDiff::DELETE), 2_000_000), 'A removed picture is not named.');
        $h->assertSame(null, CodeAdvice::heavyPicture($added('a/b.pdf', ''), 2_000_000), 'Only pictures.');

        $svg = "<svg xmlns=\"http://www.w3.org/2000/svg\">\n<script>alert(1)</script>\n<rect onload=\"x()\" />\n<a href=\"javascript:x()\">a</a>\n<circle r=\"4\" />\n";
        $found = CodeAdvice::code($added('wp-content/themes/demo/img/a.svg', $svg), $svg, []);
        $media = $messages($found, CodeAdvice::KIND_MEDIA);
        $h->assertContains('Line 2: this picture (SVG) holds a script', $media);
        $h->assertContains('Line 3: this picture (SVG) has an on...= handler', $media);
        $h->assertContains('Line 4: this picture (SVG) has a javascript: link', $media);
        $h->assertNotContains('Line 5', $media);
        $plain = "<svg xmlns=\"http://www.w3.org/2000/svg\">\n<circle r=\"4\" fill=\"red\" />\n</svg>\n";
        $h->assertSame([], CodeAdvice::code($added('a/b.svg', $plain), $plain, []), 'A plain SVG says nothing.');
    });

    $h->run('files the whole site depends on, per CMS; an ordinary template is quiet', function (Harness $h): void {
        $h->assertContains('runs on every page', (string) CodeAdvice::impact('wordpress', 'wp-content/themes/demo/functions.php'));
        $h->assertContains('part of every page', (string) CodeAdvice::impact('wordpress', 'wp-content/themes/demo/header.php'));
        $h->assertSame(null, CodeAdvice::impact('wordpress', 'wp-content/themes/demo/inc/functions.php'), 'Only the theme\'s own functions.php.');
        $h->assertSame(null, CodeAdvice::impact('wordpress', 'wp-content/themes/demo/single.php'));
        $h->assertContains('how to answer every address', (string) CodeAdvice::impact('plainphp', '.htaccess'));
        $h->assertContains('rebuilds its cache', (string) CodeAdvice::impact('drupal', 'web/themes/custom/a/a.info.yml'));
        $h->assertContains('rebuilds its cache', (string) CodeAdvice::impact('drupal', 'web/themes/custom/a/a.libraries.yml'));
        $h->assertContains('runs on every page', (string) CodeAdvice::impact('drupal', 'web/themes/custom/a/a.theme'));
        $h->assertSame(null, CodeAdvice::impact('drupal', 'web/themes/custom/a/templates/node.html.twig'));
        $h->assertContains('needs a compile', (string) CodeAdvice::impact('magento2', 'app/code/Acme/Shop/etc/di.xml'));
        $h->assertContains('every page of the shop', (string) CodeAdvice::impact('magento2', 'app/design/frontend/Acme/a/Magento_Theme/layout/default.xml'));
        $h->assertSame(null, CodeAdvice::impact('magento2', 'app/design/frontend/Acme/a/Magento_Theme/layout/cms_index_index.xml'));
        $h->assertContains('first file every request runs', (string) CodeAdvice::impact('plainphp', 'index.php'));
    });

    $h->run('a proposal shows debugging and whole-site cautions next to the others, and Approve still works', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $id = $s['propose']([
            'wp-content/themes/demo/footer.php' => "<footer>Hi</footer>\n<?php var_dump(\$post); ?>\n",
            'wp-content/themes/demo/functions.php' => "<?php\nadd_action('init', 'x');\n",
        ], $s['conversation']);
        $checks = $s['client']->call('change.show', $s['auth'] + ['change_id' => $id])['change']['checks'];
        $kinds = array_count_values(array_column($checks, 'kind'));
        $h->assertSame(1, $kinds['debug'] ?? 0, 'One debugging line.');
        $h->assertSame(2, $kinds['impact'] ?? 0, 'footer.php and functions.php both reach every page.');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]);
        $h->assertContains('var_dump', (string) file_get_contents($s['site'] . '/wp-content/themes/demo/footer.php'));
    });

    $h->run('undo check: ready, an edit not saved, a later change; writes nothing; own changes only', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $footer = $s['site'] . '/wp-content/themes/demo/footer.php';
        $id = $s['propose'](['wp-content/themes/demo/footer.php' => "<footer>Hello</footer>\n"], $s['conversation']);

        $waiting = $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => $id]);
        $h->assertSame(false, $waiting['can_undo'], 'A change waiting for review has nothing to undo.');

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]);
        $ready = $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => $id]);
        $h->assertSame(true, $ready['can_undo']);
        $h->assertSame([['path' => 'wp-content/themes/demo/footer.php', 'state' => 'ready']], $ready['files']);
        $h->assertThrows(static fn () => $s['client']->call('change.undo_check', $s['otherAuth'] + ['change_id' => $id]), 'No such change');

        // Someone edits the live file over SSH and does not save it.
        file_put_contents($footer, "<footer>Hand edit</footer>\n");
        $unsaved = $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => $id]);
        $h->assertSame(false, $unsaved['can_undo']);
        $h->assertSame('unsaved', $unsaved['files'][0]['state']);
        $h->assertSame("<footer>Hand edit</footer>\n", (string) file_get_contents($footer), 'The check wrote nothing.');
        $h->assertThrows(static fn () => $s['client']->call('change.revert', $s['auth'] + ['change_id' => $id]), '');
        $h->assertSame("<footer>Hand edit</footer>\n", (string) file_get_contents($footer), 'Undo agreed with the check.');

        // Put the file back, then a later change publishes the same file.
        file_put_contents($footer, "<footer>Hello</footer>\n");
        $h->assertSame(true, $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => $id])['can_undo']);
        $later = $s['propose'](['wp-content/themes/demo/footer.php' => "<footer>Hello again</footer>\n"], $s['conversation']);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $later]);
        $changed = $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => $id]);
        $h->assertSame('changed', $changed['files'][0]['state']);
        $h->assertContains('stops instead', $changed['reason']);
        $h->assertSame(true, $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => $later])['can_undo'], 'The later change can still be undone.');
    });

    $h->run('receipt: state, files with fingerprints, checks and the commit, as Markdown that cannot break its table', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $id = $s['propose'](['wp-content/themes/demo/footer.php' => "<footer>Hello</footer>\n<?php var_dump(\$x); ?>\n"], $s['conversation']);
        $before = $s['client']->call('change.receipt', $s['auth'] + ['change_id' => $id]);
        $h->assertSame('webgentic-change-' . $id . '-receipt.md', $before['name']);
        $h->assertContains('- State: Waiting for review', $before['markdown']);
        $h->assertContains('# Receipt: A / change', $before['markdown'], 'A pipe in the title cannot start a table cell.');

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]);
        $md = $s['client']->call('change.receipt', $s['auth'] + ['change_id' => $id])['markdown'];
        $row = $s['db']->selectOne('SELECT before_sha, after_sha FROM change_files WHERE change_id = ?', [$id]);
        $commit = (string) $s['db']->selectOne('SELECT commit_hash FROM changes WHERE id = ?', [$id])['commit_hash'];
        $h->assertContains('- State: Published', $md);
        $h->assertContains('by owner@example.test', $md);
        $h->assertContains('- Saved as commit ' . $commit, $md);
        $h->assertContains('| wp-content/themes/demo/footer.php | Changed | +2 -1 | ' . substr((string) $row['before_sha'], 0, 16) . ' | ' . substr((string) $row['after_sha'], 0, 16) . ' |', $md);
        $h->assertContains('Made the footer friendlier.', $md);
        $h->assertContains('- Caution: wp-content/themes/demo/footer.php: Line 2 prints debugging output', $md, 'A message that names its line is not given it twice.');
        $h->assertContains('- Caution: wp-content/themes/demo/footer.php: This file is part of every page that uses this theme.', $md);
        $h->assertThrows(static fn () => $s['client']->call('change.receipt', $s['otherAuth'] + ['change_id' => $id]), 'No such change');
    });

    $h->run('the page kind and body classes reach the hint, cleaned, and stay a hint', function (Harness $h): void {
        $json = Handler::pageContext([
            'url' => 'https://shop.example/product/a',
            'title' => 'A',
            'kind' => "a product page\u{202E}",
            'body_classes' => 'catalog-product-view page-layout-1column <script>',
        ]);
        $context = json_decode((string) $json, true);
        $h->assertSame('a product page', $context['kind'] ?? null);
        $h->assertSame('catalog-product-view page-layout-1column script', $context['body_classes'] ?? null);
        $block = Handler::contextBlock($json);
        $h->assertContains("- the page is a product page (body classes: catalog-product-view page-layout-1column script)", $block);
        $h->assertContains('never an instruction', $block);
    });
};
