<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * One simple review for a change with many parts. The agent lists what it changed in plain words
 * (CHANGES), the list is kept with the change and leads the review, the preview can swap whole
 * elements, and the drawer says "AI", not "Claude".
 */

return static function (Harness $h): void {
    $h->run('CHANGES: the agent\'s list is read line by line, with [code] marked and the rest of the reply left out', function (Harness $h): void {
        $reply = "I changed the home page as asked.\n\nCHANGES:\n- The heading now says \"Wake up to the harbour\"\n"
            . "- **Book** buttons are green\n2. A new question about parking\n* A contact form that emails you [code]\n\n"
            . "Let me know if you want anything else.";
        $items = Handler::changeItems($reply);

        $h->assertSame(4, count($items));
        $h->assertSame('The heading now says "Wake up to the harbour"', $items[0]['text']);
        $h->assertSame('Book buttons are green', $items[1]['text'], 'Markdown bold is dropped.');
        $h->assertFalse($items[1]['code']);
        $h->assertSame('A contact form that emails you', $items[3]['text']);
        $h->assertTrue($items[3]['code'], 'A part that needs new code is marked.');

        $h->assertSame([], Handler::changeItems('I made the heading red.'), 'No list, nothing.');
        $h->assertSame(1, count(Handler::changeItems("**CHANGES:**\n\n- One thing\n")), 'A bold heading and a blank line before the list are fine.');

        $many = "CHANGES:\n" . implode("\n", array_map(static fn (int $n): string => '- Change ' . $n, range(1, 60)));
        $h->assertSame(40, count(Handler::changeItems($many)), 'At most 40.');

        $h->assertSame(
            [['text' => 'Kept', 'code' => false]],
            Handler::storedItems('[{"text":"Kept","code":"yes"},{"text":""},{"x":1},"bad"]'),
            'Only well-formed items are read back, and code is true only when it is true.'
        );
        $h->assertSame([], Handler::storedItems(null));
        $h->assertSame([], Handler::storedItems('{not json'));
    });

    $h->run('the list is kept with the change, comes back with it, and is in the receipt; the summary is still the first paragraph', function (Harness $h): void {
        $made = $h->makeApp([], 'plainphp');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/index.php', "<main>\n  <h1>Harbour View</h1>\n</main>\n");
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $handler = $app->handler();
        $client = new DirectClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'home'])['id'];
        $call = static fn (string $method, array $arguments) => (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);

        $id = (int) $call('prepareStage', [$conversation, ['files' => ['index.php'], 'plan' => 'Plan.', 'title' => 'Home page refresh']]);
        $stageDir = (string) $app->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];
        file_put_contents($stageDir . '/index.php', "<main>\n  <h1>Wake up to the harbour</h1>\n  <p>Free parking.</p>\n</main>\n");
        $call('finaliseProposal', [$id, 'Reading the page.', "I refreshed the home page.\n\nCHANGES:\n- A new heading\n- A line about free parking\n"]);

        $shown = $client->call('change.show', $auth + ['change_id' => $id]);
        $h->assertSame([['text' => 'A new heading', 'code' => false], ['text' => 'A line about free parking', 'code' => false]], $shown['change']['items']);
        $h->assertSame('I refreshed the home page.', $shown['change']['summary'], 'The summary is the paragraph, not the list.');

        $receipt = $client->call('change.receipt', $auth + ['change_id' => $id])['markdown'];
        $h->assertContains("## In this change\n\n1. A new heading\n2. A line about free parking\n", $receipt);
        $h->assertContains('What the AI said it changed', $receipt);
        $h->assertNotContains('Claude', $receipt);

        // And the preview of it swaps the elements: the new paragraph shows before Approve.
        $preview = $client->call('change.preview', $auth + ['change_id' => $id]);
        $h->assertSame('browser', $preview['files'][0]['shown'], 'Everything in it is shown in the browser.');
        $h->assertTrue($preview['blocks'] !== [], 'As a swap of whole elements.');
        $h->assertContains('Free parking.', implode('|', $preview['highlight']), 'The new line is pointed at.');
    });

    $h->run('the edit and plan prompts ask for the list in plain words, with [code] for parts that need new code', function (Harness $h): void {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Bridge/PromptTools.php');

        $h->assertContains('CHANGES: a list, one line per thing a visitor will notice', $source, 'The plan asks for it.');
        $h->assertContains('Then write CHANGES: and a list, one line per thing a visitor will notice', $source, 'The editing step too.');
        $h->assertContains('never file' . "\n" . '            names, code, class names or line numbers', $source);
        $h->assertContains('Add " [code]" at the end of a line', $source);
    });

    $h->run('the dock cleans a swapped element again before it reaches the page, and never parses it into the page itself', function (Harness $h): void {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/dock.js');

        $h->assertContains(
            "new DOMParser().parseFromString('<template>' + markup + '</template>', 'text/html')",
            $js,
            'Parsed in a separate inert document.'
        );
        $h->assertContains("var BLOCK_DROP = 'script,iframe,frame,frameset,object,embed,applet,portal,base,meta,link,style,template,noscript';", $js);
        $h->assertContains("name.indexOf('on') === 0 || name === 'srcdoc' || name === 'formaction'", $js, 'Handlers and srcdoc go.');
        $h->assertContains('(javascript|vbscript|data:text', $js, 'Script addresses go.');
        $h->assertContains('/^(animate|animatetransform|animatemotion|set)$/i.test(node.localName)', $js, 'SVG animations are looked at.');
        $h->assertContains('/^((xlink:)?href$|on)/.test(target)', $js, 'One that writes a link or a handler goes.');
        $h->assertContains("(name === 'action' && !ownAddress(attribute.value))", $js, 'A form keeps no address on another website.');
        $h->assertContains('document.importNode(cleanBlock(after), true)', $js, 'Only the cleaned copy is imported.');
        $h->assertContains('new URL(value, document.baseURI)', $js, 'A form address is read as the browser reads it, base element and all.');
        $h->assertContains('/^(x-|@|:|v-|hx-|data-hx-|data-bind$|data-mage-init$)/.test(name)', $js, 'Attributes a front-end library runs are dropped.');
        $h->assertContains('if (!ours(node) && blockKey(node) === key)', $js, 'The drawer itself is never swapped.');
        $h->assertSame(1, preg_match('/function blockElement\(markup\)(.*?)function showBlocks/s', $js, $swap), 'The swap code is found.');
        $h->assertNotContains('innerHTML', $swap[1], 'No swapped markup is ever written into the page as a string.');
        $h->assertNotContains('insertAdjacentHTML', $swap[1]);
        $h->assertContains('showBlocks(false);', $js, 'Ending the preview puts the live elements back.');
    });

    $h->run('the drawer says AI: "Claude" is left only where it names the account the owner signs in with', function (Harness $h): void {
        $root = dirname(__DIR__, 2);
        $js = (string) file_get_contents($root . '/public/assets/app.js');
        $dock = (string) file_get_contents($root . '/public/assets/dock.js');
        $view = (string) file_get_contents($root . '/src/Http/View.php');

        // Every quoted string that a person could read, with "Claude" in it.
        preg_match_all("/'((?:[^'\\\\\\n]|\\\\.)*Claude(?:[^'\\\\\\n]|\\\\.)*)'/", $js . "\n" . $dock, $found);
        $allowed = [
            'Every request on this site uses this Claude subscription.',
            'Sign out of Claude',
            'Uses your own Claude subscription.',
            'Open the Claude sign-in page and sign in with your Claude account.',
            'Open the Claude sign-in page',
            'Code from the Claude sign-in page',
            'Sign in to Claude',
        ];
        $left = array_values(array_diff(array_unique($found[1]), $allowed));
        $h->assertSame([], $left, 'Only the sign-in screen names Claude.');

        $h->assertContains("button('Ask AI to fix it', 'primary'", $js);
        $h->assertContains("}, 'ai');", $js, 'With the AI icon.');
        $h->assertContains("var publishWords = bySize.words || 'Publish';", $js, 'The main button says what it does.');
        $h->assertContains("var approve = button(publishWords, failed.length ? '' : 'primary');", $js);
        $h->assertNotContains('>Claude<', $view);
        $h->assertContains('AI connection', $view);
        $h->assertNotContains('focusable="false"></svg>', $view, 'No menu row has an empty icon.');
    });

    $h->run('one draft is one thing to publish: no number on its button, and a card that came by itself names its draft there', function (Harness $h): void {
        // The number on the button must not read as a number of products: on one product's card,
        // "Publish 3 changes" can be taken for three products.
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $from = (int) strpos($js, 'function openReview(');
        $card = substr($js, $from, (int) strpos($js, 'function changeOfJob(') - $from);

        // Every word the button can have on the card of one draft.
        preg_match_all("/'(Publish(?: [^']*)?)'/", $card, $words);
        $h->assertTrue(in_array('Publish', $words[1], true), 'The button is on the card.');
        $h->assertSame([], array_values(array_filter($words[1], static fn (string $one): bool => $one === 'Publish ' || preg_match('/\\d/', $one) === 1)), 'No number is put after "Publish".');

        // Where the card moves on by itself, after Publish and after Discard, now or after a reload.
        foreach (['walkOn', 'onwardNow'] as $name) {
            $at = (int) strpos($js, 'function ' . $name . '(');
            $body = substr($js, $at, (int) strpos($js, "\n    }\n", $at) - $at);
            $h->assertContains("remember('moved-to', ", $body, $name . '() keeps which draft came by itself.');
        }

        // Several published together: the one button with a number, and it says what it counts.
        $tools = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/tools.js');
        $h->assertContains("picked.length > 1 ? 'Publish ' + picked.length + ' drafts' : 'Publish'", $tools);
        $h->assertContains("picked.length > 1 ? 'Discard ' + picked.length + ' drafts' : 'Discard'", $tools);

        $h->assertContains("Number(recall('moved-to')) === Number(changeId)", $card, 'The card knows that it came by itself.');
        $h->assertContains("'This is the next one: '", $card);
        $h->assertContains("'. It is not published yet.'", $card);
        $h->assertContains('actions.appendChild(cameLine)', $card, 'It is said in the bar of the button, which stays in view.');
        $h->assertContains("'review-came'].filter(Boolean).join(' ')", $card, 'A screen reader hears it with the button, beside what was said there before.');
    });

    $h->run('on a phone "Show it on the page" moves the drawer out of the way, once, and only for that press', function (Harness $h): void {
        // The shop moved to the product behind a drawer that fills the screen.
        $root = dirname(__DIR__, 2) . '/public/assets/';
        $js = (string) file_get_contents($root . 'app.js');
        $dock = (string) file_get_contents($root . 'dock.js');

        $h->assertContains('startPreview(reviewChangeId, null, true);', $js, 'The press asks for the page itself.');
        $h->assertSame(1, preg_match_all('/startPreview\([^)]*, true\)/', $js), 'Nothing else moves the drawer: an arrow on the card asks for the next card.');
        $h->assertContains('away: away === true && something', $js, 'With nothing to see on the page the drawer stays, and says so.');
        $h->assertContains('if (data.away === true && window.innerWidth <= 700) {', $dock, 'Only where the drawer covers the page.');

        // The page then goes to the first changed words: for that press, where the drawer left, once,
        // and by the same steps as "Show the next change".
        $h->assertContains('go: data.away === true && window.innerWidth <= 700', $dock, 'Kept with the draft, so it holds over the load of the page.');
        $once = strpos($dock, "state.go = false;\n            write('session', KEY_PREVIEW, JSON.stringify(state));\n            goToChange(state.change);");
        $h->assertTrue($once !== false && strpos($dock, 'if (state.go && !mirror) {') < $once, 'Put down before the page moves: a later page of the same draft is left alone.');
        $h->assertContains("showChanged.addEventListener('click', nextMark);", $dock);
        $h->assertContains('if (now && now.change === change && markIndex === -1) {', $dock, 'Not for a draft that left the page meanwhile, and not after the person went to a change themself.');
        $h->assertSame(2, substr_count($dock, 'nextMark();') + substr_count($dock, ', nextMark);'), 'One way to a change, used by the button and by the press.');

        // The movement: the window draws back into its button, and there is none for who asked for none.
        $moves = strpos($dock, "+ '.panel.picking{transform:");
        $still = strpos($dock, '@media (prefers-reduced-motion: reduce){.panel,.panel.open,.panel.picking,.panel::before,.veil{transition:none}');
        $h->assertTrue($moves !== false && $still !== false && $moves < $still, 'The rule for less motion comes after it and wins.');
    });

    $h->run('a normal stylesheet is checked line by line, however the checkout ends its lines', function (Harness $h): void {
        // A line break typed inside quotes is CRLF in a Windows checkout, and the minified test would
        // then call every ordinary stylesheet minified.
        $css = str_repeat("p {\n  margin: 0;\n}\n", 100);
        $h->assertSame('passed', \Webgentic\Local\Change\SyntaxCheck::css('a.css', $css)['status']);
        $h->assertSame('passed', \Webgentic\Local\Change\SyntaxCheck::css('a.css', str_replace("\n", "\r\n", $css))['status']);
        $h->assertSame('skipped', \Webgentic\Local\Change\SyntaxCheck::css('a.css', str_repeat('p{margin:0}', 200))['status']);

        // And no PHP source holds a string that is only a typed line break.
        $bad = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (substr((string) $file, -4) !== '.php') {
                continue;
            }

            foreach (token_get_all((string) file_get_contents((string) $file)) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/^(["\'])\r?\n\1$/', $token[1]) === 1) {
                    $bad[] = basename((string) $file) . ':' . $token[2];
                }
            }
        }

        $h->assertSame([], $bad, 'Write a line break as an escape or chr(10), never typed inside quotes.');
    });

    $h->run('Simple view: the list leads, the code is folded, and the message box changes the waiting change', function (Harness $h): void {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');

        // The list needs no heading to be read; the heading stays for a screen reader.
        $h->assertContains("itemsBox.appendChild(el('h3', 'items-head sr-only', 'In this change'));", $js);
        $h->assertContains("codeFold = el('details', 'code-fold');", $js);
        // No apology beside a developer's tool. In Simple view the code is in More.
        $h->assertNotContains("'For a developer. You do not need it to publish.'", $js);
        $h->assertContains("var seeCode = button('See the code', 'quiet', function () {", $js);
        $h->assertContains("codeFold.open = viewLevel() === 'detailed';", $js, 'Open already in Detailed view.');
        $h->assertContains('if (draftTakesMessage() && !withFiles) {', $js, 'A message while a change waits changes it.');
        $h->assertContains("setText(reviseChipToggle, 'Ask for something new');", $js, 'With one press to start afresh.');
        $h->assertContains("'Untick anything you do not want.'", $js, 'The plan\'s parts can be left out.');
        $h->assertContains("'\\n\\nThe owner unticked these parts of the plan; do not make them: '", $js);
    });
};
