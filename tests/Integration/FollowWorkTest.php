<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * The page follows the work, and the preview bar.
 *
 * While the AI edits, the drawer works out where on the page each edit lands and the page
 * frames that part and scrolls to it. What crosses from the interface to the website's page
 * for that is the place only: words the live page already shows, selectors from the site's own
 * files, and a label of ours. These tests pin that down, and pin the preview bar's rule that
 * nothing on the website's page can publish.
 */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);
    // Line ends as in the repository, whatever the checkout did to them.
    $app = str_replace("\r\n", "\n", (string) file_get_contents($root . '/public/assets/app.js'));
    $dock = str_replace("\r\n", "\n", (string) file_get_contents($root . '/public/assets/dock.js'));

    $h->run('the drawer follows only editing steps, and places an edit by the words it replaces', function (Harness $h) use ($app): void {
        // Only an editing step: a planning step reads files and changes nothing.
        $h->assertContains("live.follow = true;\n        var body = {\n            conversation_id: conversationId,\n            phase: 'edit',", $app);
        $h->assertContains('live.follow = editing;', $app, 'A rejoined step follows only when it is an editing step.');
        $h->assertContains("if (live.follow && /^(Edit|MultiEdit|Write)$/.test(block.name)) {", $app);
        // The words searched for are the ones being replaced, which the live page shows now. The
        // new words are used for the label only and are never sent before the change is reviewed.
        $h->assertContains('var words = wordsShown(before);', $app);
        $h->assertContains("var newWords = wordsShown(after).join(' ');", $app);
        $h->assertSame(1, substr_count($app, 'wordsShown(after)'), 'New words never become a place to find.');
        // Settings-like strings in PHP are never sent.
        $h->assertContains('pass|secret|token|key|smtp|dsn|host', $app);
        // At most the three newest places per poll, and only while a step runs.
        $h->assertContains("if (spots.length && turnRunning) {\n                                toPage('working', { spots: spots.slice(-3) });", $app);
    });

    $h->run('a product is marked on its own page only, and Stop takes the mark at once', function (Harness $h) use ($app, $dock): void {
        // Two products can have the same words: the page's own number says which one is in view.
        $h->assertContains('var here = !product || product[1] === productInView();', $app);
        $h->assertContains('var spot = here ? spotOfPiece(path, before, after, whole, at) : null;', $app);
        $h->assertContains("if (poll.status !== 'complete') {\n                                toPage('working-end', { stopped: true });", $app);
        $h->assertContains('if (stopped || !workNodes.length ||', $dock);
        // 200 ms, by transform and opacity alone.
        $h->assertContains('.work.moved{animation:wgl-work .2s ease-out}', $dock);
        $h->assertContains('@keyframes wgl-work{0%{opacity:0;transform:scale(1.03)}}', $dock);
    });

    $h->run('only the copy of a product counts as one, and its words are looked for in its description first', function (Harness $h) use ($app, $dock): void {
        // The folder is the one PageTools writes the copies in: a site's own product-1.html is a page like any other.
        $h->assertContains("private const PAGES_DIR = '.wgl/pages';", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Bridge/PageTools.php'));
        $h->assertContains('var PRODUCT_FILE = /(?:^|\/)\.wgl\/pages\/product-([1-9]\d*)\.html$/;', $app);
        $h->assertContains("var PRODUCT_PART = ['#tab-description'];", $app);
        $h->assertContains("var part = spot.selectors[0] === '#tab-description' && document.getElementById('tab-description');", $dock);
        $h->assertContains('if ((part && !part.contains(nodes[i])) || plainWords(nodes[i].nodeValue).indexOf(want) === -1) {', $dock);
    });

    $h->run('the page takes a place only in bounded pieces and never guesses one', function (Harness $h) use ($dock): void {
        $h->assertContains("words: strings(spot.words, 3, 300),", $dock);
        $h->assertContains("selectors: strings(spot.selectors, 4, 200),", $dock);
        // A variable's name only, looked up in this site's own stylesheets the browser loaded.
        $h->assertContains("vars: strings(spot.vars, 4, 64).filter(function (name) { return /^--[A-Za-z0-9_-]+$/.test(name); }),", $dock);
        $h->assertContains("rules = sheet.cssRules;\n            } catch (e) {\n                rules = null;", $dock);
        $h->assertContains("label: typeof spot.label === 'string' ? squash(spot.label).slice(0, 60) : ''", $dock);
        // A selector that matches too much, or a place as big as the page, frames nothing.
        $h->assertContains('if (!list.length || list.length > 60) {', $dock);
        $h->assertContains('if (area && area.bottom - area.top > window.innerHeight * 2.5) {', $dock);
        // The person is in charge of the scroll: after they scroll, the page is left alone a while.
        $h->assertContains('if (!area || Date.now() - handsOnAt < WORK_HANDS_OFF) {', $dock);
        $h->assertContains("window[how]('wheel', noteHandsOn, { passive: true });", $dock);
        // Reduced motion: no smooth scroll and no pulse.
        $h->assertContains("var smooth = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;", $dock);
        $h->assertContains('@media (prefers-reduced-motion: reduce){.work.moved{animation:none}}', $dock);
    });

    $h->run('the preview bar cannot publish, and every button says what it does in words', function (Harness $h) use ($dock): void {
        // "Review and publish" on the page only opens the drawer; Publish is pressed in the frame.
        $h->assertContains("barReview.addEventListener('click', function () {\n        setOpen(true);\n    });", $dock);
        $h->assertSame(0, preg_match("/send\\(['\"](approve|publish)/i", $dock), 'The page never asks the frame to publish.');
        // Draft or live page is a choice that stays, not a button to hold down.
        $h->assertNotContains("peekButton.addEventListener('pointerdown'", $dock);
        $h->assertContains("peekButton.addEventListener('click', function () {\n        peekLive(true);", $dock);
        // Icons are drawn here, with their words beside them.
        $h->assertContains("var label = document.createElement('span');\n        label.textContent = words;\n        made.appendChild(label);", $dock);
        $h->assertContains("document.createElementNS(SVG_NS, 'svg')", $dock);
        // Another page: Next and Back in the bar go there, on this site only.
        $h->assertContains("return url.origin === origin && url.pathname.slice(0, 2) !== '//' ? url.pathname + url.search : '';", $dock);
        $h->assertNotContains('Other pages', $dock);
    });

    $h->run('the button on the page says running, then ready, and never ready for a request that failed', function (Harness $h) use ($app, $dock): void {
        $h->assertContains("sayTurn(poll.status === 'complete' ? 'ready' : 'stopped');", $app);
        $h->assertContains("toPage('turn', { state: 'running' });", $app);
        // One poll that failed is no end: the request may still run on the server.
        $h->assertContains("sayTurn('lost', false, 1000);", $app);
        // Kept from page to page in this tab: that a request runs, and nothing about it.
        $h->assertContains("write('session', KEY_TURN, turnOn ? '1' : null);", $dock);
        // The drawer is loaded behind a closed panel only while a request runs.
        $h->assertContains("if (read('session', KEY_TURN) === '1') {\n            followOn();", $dock);
        // Closed, it neither scrolls the page nor takes the keyboard.
        $h->assertContains('panel.inert = !open;', $dock);
        $h->assertContains("function bringIntoView(nodes) {\n        // Somebody reading with the drawer closed is left where they are.\n        if (!drawerOpen()) {\n            return;", $dock);
    });

    // A second `var` of the same name in one function scope silently becomes the first, so one
    // button's handler can take over another's, and a flag can replace a function.
    $h->run('neither script declares one name twice in its outer scope', function (Harness $h) use ($app, $dock): void {
        foreach (['app.js' => $app, 'dock.js' => $dock] as $name => $js) {
            preg_match_all('/^    (?:var|function) ([A-Za-z_$][\w$]*)/m', $js, $found);
            $twice = array_keys(array_filter(array_count_values($found[1]), static fn (int $n): bool => $n > 1));
            $h->assertSame([], $twice, $name . ' declares a name twice: ' . implode(', ', $twice));
        }
    });
};
