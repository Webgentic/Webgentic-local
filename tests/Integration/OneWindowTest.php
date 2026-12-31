<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * The window on the website: as tall as what is in it, drawn in while a request runs, large for
 * before and after. The two sides (dock.js on the page, app.js in the frame) only have messages in
 * common, so what each says and does with them is read here. How it looks is walked in a browser.
 */

return static function (Harness $h): void {
    $read = static fn (string $name): string => str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/' . $name));
    $dock = $read('dock.js');
    $app = $read('app.js');
    $css = $read('app.css');

    $h->run('the page takes a height from the frame only as a number within bounds', static function (Harness $h) use ($dock): void {
        $h->assertContains("case 'size':\n                setTall(data.height);", $dock);
        $h->assertContains("px = Math.round(Number(px));\n\n        if (!isFinite(px) || px < LEAST_TALL || px > 20000 || px === tall) {\n            return;", $dock);
        $h->assertContains('height:min(var(--tall,480px),var(--full),var(--most,820px));', $dock, 'And never over the edges of the browser window.');
        $h->assertContains('var MOST_TALL = 820;', $dock, 'The frame is told the same number.');
    });

    $h->run('at a side the page moves over, unless somebody chose that it stays', static function (Harness $h) use ($dock): void {
        $h->assertContains("return read('local', KEY_SIDE) !== '0';", $dock);
        $h->assertContains("!onPhone() && place.at === 'side' && sideWanted() && sideFits() ? place.side : '';", $dock, 'Nowhere else.');
        $h->assertContains("var KEY_SIDE = 'webgentic-dock-beside';", $dock, 'A name of its own: an answer given to the drawer is not one about the window.');
    });

    $h->run('a request rings the window from its start to its end, and a publish until its answer', static function (Harness $h) use ($app, $dock): void {
        $h->assertContains("case 'glow':\n                panel.classList.toggle('busy', data.on === true);", $dock);
        $h->assertContains("turnRunning = on;\n        glow();", $app);
        $h->assertContains("toPage('glow', { on: !!turnRunning || publishing });", $app, 'One does not switch off the ring of the other.');
        $h->assertSame(1, substr_count($app, "publishing = true;\n                glow();"), 'As Publish is pressed.');
        $h->assertSame(2, substr_count($app, "publishing = false;\n                        glow();"), 'And off again when it is live, and when it was refused.');
        $h->assertContains("panel.classList.remove('busy');\n                setLarge(false, true);\n                greet();", $dock, 'A frame that loaded again starts without either.');
    });

    $h->run('drawn in, Stop is the real Stop and never has the focus by itself', static function (Harness $h) use ($app): void {
        $h->assertContains("stop.addEventListener('click', function () { stopButton.click(); });", $app);
        $h->assertContains('strip.tabIndex = -1;', $app);
        $h->assertContains("line.setAttribute('role', 'status');", $app, 'The line that is hidden cannot be heard: this one is.');
        $h->assertContains('return inDock && !steady && turnRunning && !chatOpened && !view;', $app, 'Not on the full page, not when its height is fixed, and not once the chat was opened.');
    });

    $h->run('what is not shown can be asked for, and a list of steps is never cut', static function (Harness $h) use ($app): void {
        $h->assertContains("earlier = button('Show the whole chat', 'quiet'", $app);
        $h->assertContains('var short = inDock && !steady && !wholeChat && !job;', $app);
        $h->assertSame(2, substr_count($app, "wholeChat = true;\n                openConversation("), 'A chat opened from History is whole.');
        $h->assertSame(1, substr_count($app, 'wholeChat = true; openConversation('), 'And one opened from Find.');
        $h->assertContains("chatOpened = true;\n            wholeChat = true;\n            showNow();", $app, 'And one opened while a request runs.');
    });

    $h->run('the large before and after goes when the page is needed, and its buttons are the real ones', static function (Harness $h) use ($app, $dock, $read): void {
        $proof = $read('proof.js');
        $h->assertContains("endReport();\n            setLarge(false);\n        }\n\n        switch", $dock);
        $h->assertContains("'report-wide', 'report-narrow', 'large'];", $app);
        $h->assertContains("'report-closed', 'large-closed'];", $app);
        $h->assertContains("if (real.isConnected && !real.hidden && !real.disabled) {\n                    real.click();", $proof, 'Never the button of a draft that is no longer there.');
        $h->assertContains('pair.copy.disabled = pair.real.disabled;', $proof, 'A draft that still needs an answer cannot be published from there.');
        $h->assertContains("if (on && !panel.classList.contains('open')) {\n            send('large-closed');", $dock, 'No veil over a page with the window closed.');
    });

    $h->run('the bubble on the page has our words only, never the request or the reply', static function (Harness $h) use ($dock): void {
        preg_match_all('/(?<!function )sayBeside\(([^;]*)\);/', $dock, $said);
        $allowed = ["''", 'DRAFT_READY', "'Your reply is ready.'"];
        $h->assertSame([], array_values(array_diff($said[1], $allowed)));
    });

    $h->run('nothing moves for people who asked for less motion', static function (Harness $h) use ($dock, $css): void {
        $h->assertContains('{.panel,.panel.open,.panel.picking,.panel::before,.veil{transition:none}', $dock);
        $h->assertContains("@media (prefers-reduced-motion: no-preference) {\n    .work-line strong { animation:", $css);
        $h->assertContains('@media (prefers-reduced-motion:no-preference){.rise.on{animation:', $dock);
    });
};
