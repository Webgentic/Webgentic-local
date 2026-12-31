<?php

declare(strict_types=1);

use Webgentic\Local\Http\SecurityHeaders;
use Webgentic\Local\Http\View;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Tests\Harness;

/*
 * The full page with the website beside the chat. The interface frames the
 * website, and dock.js in that frame talks to it instead of drawing a drawer of its own.
 */

return static function (Harness $h): void {
    $read = static fn (string $file): string => (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    $page = static function (array $settings, array $state = []): DOMXPath {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8">' . View::page(
            new Config(array_replace_recursive(Config::defaults(), $settings)),
            $state + ['claimed' => true, 'signed_in' => true, 'cms_route' => true, 'cms_label' => 'WordPress']
        ));

        return new DOMXPath($dom);
    };

    $h->run('the interface may frame the website and nothing more', static function (Harness $h): void {
        $with = SecurityHeaders::all(true, ["'self'", 'https://example.com', 'https://www.example.com']);
        $h->assertContains("frame-src 'self' https://example.com https://www.example.com;", $with['Content-Security-Policy']);
        $h->assertNotContains('frame-src *', $with['Content-Security-Policy']);
        // With no website known, default-src 'self' stands and no frame-src is written.
        $h->assertNotContains('frame-src', SecurityHeaders::all(true)['Content-Security-Policy']);
        $h->assertNotContains('frame-src', SecurityHeaders::all(true, ["'self'", 'data:'])['Content-Security-Policy']);
    });

    $h->run('the full page has a part for the website, hidden until the script shows it', static function (Harness $h) use ($page): void {
        $x = $page(['site_url' => 'https://example.com/blog/']);
        $h->assertSame(1, $x->query('//section[@id="live-site"][@hidden]//iframe[@id="live-frame"][not(@src)]')->length);
        $h->assertSame(1, $x->query('//header//a[@id="back-to-site"][@hidden]')->length);
        // The way back is the first thing in the header.
        $h->assertSame('back-to-site', $x->query('//header/div[1]/*[1]')->item(0)->getAttribute('id'));
        $h->assertSame(1, $x->query('//header//button[@id="see-site"][@hidden]')->length);
        $h->assertSame(
            'https://example.com/blog/wp-login.php?redirect_to=' . rawurlencode('https://example.com/blog/'),
            $x->query('//a[@id="live-signin"]')->item(0)->getAttribute('href')
        );
        $h->assertSame('WordPress', $x->query('//section[@id="live-site"]')->item(0)->getAttribute('data-cms'));
    });

    $h->run('no website part without a website address, or with the drawer switched off', static function (Harness $h) use ($page): void {
        foreach ([['site_url' => ''], ['site_url' => 'javascript:alert(1)'], ['site_url' => 'https://example.com', 'dock' => ['enabled' => false]]] as $settings) {
            $x = $page($settings);
            $h->assertSame(0, $x->query('//*[@id="live-site"] | //*[@id="back-to-site"] | //*[@id="see-site"]')->length);
        }

        // Nor on the sign-in screen.
        $h->assertSame(0, $page(['site_url' => 'https://example.com'], ['signed_in' => false])->query('//iframe')->length);
    });

    $h->run('the page in the frame is answered by the interface only: window and origin are both checked', static function (Harness $h) use ($read): void {
        $dock = $read('public/assets/dock.js');
        $app = $read('public/assets/app.js');

        // The website's side: hello goes to the interface's origin alone, and the answer has to
        // come from the parent window and from that origin. The referrer is never asked.
        $h->assertContains("window.parent.postMessage({ webgentic: 1, type: 'frame-hello' }, ORIGIN);", $dock);
        $h->assertContains('if (!from || event.source !== from || event.origin !== ORIGIN) {', $dock);
        $h->assertNotContains('document.referrer', $dock);
        // The interface's side: the same two checks, and only the origin that said hello after that.
        $h->assertContains('if (!from || event.source !== from || siteOrigins.indexOf(event.origin) === -1) {', $app);
        $h->assertContains('if (!inDock && event.origin !== livePeer) {', $app);
        $h->assertContains('liveFrame.contentWindow.postMessage(message, livePeer);', $app);
        $h->assertNotContains("postMessage(message, '*')", $app . $dock);
    });

    $h->run('a frame nobody answered is left as it was, and what belongs to one page stays with it', static function (Harness $h) use ($read): void {
        $dock = $read('public/assets/dock.js');
        $app = $read('public/assets/app.js');

        $h->assertContains("return framed ? welcomed : panel.classList.contains('open');", $dock);
        $h->assertContains('var link = !unanswered() && ', $dock);
        $h->assertContains('if (!unanswered() && event.altKey', $dock);
        // The full page is not loaded again with each page, as the drawer is.
        $h->assertContains('// What was pointed at is on the page that was left.', $app);
        $h->assertContains("if (liveFrame && sent.from !== '' && liveNow !== sent.from) {", $app);
        $h->assertSame(0, preg_match("/(?<!function answerEdits)\btoPage\('page-edits-result', \{/", $app), 'Every answer goes by the page the edits came from.');
        $h->assertContains("keptSent()[String(data.batch || '')]", $dock);
    });

    $h->run('a path for the frame starts with one slash and stays on the website', static function (Harness $h) use ($read): void {
        $app = $read('public/assets/app.js');
        $h->assertContains('function sitePath(value) {', $app);
        $h->assertContains("value.charAt(0) !== '/' || value.charAt(1) === '/'", $app);
        $h->assertContains('there.origin === liveOrigin', $app);
        $h->assertContains("'/?page=' + encodeURIComponent(", $app);
    });

    $h->run('the button that opens the window has the mark in the middle of its tile, named Edit with AI', static function (Harness $h) use ($read): void {
        $dock = $read('public/assets/dock.js');
        $h->assertContains('+ \'height:56px;padding:0 20px 0 9px;border:0;border-radius:28px;', $dock);
        $h->assertContains('{.launch{width:56px;padding:0;justify-content:center}.launch .says{display:none}', $dock, 'On a phone the mark alone, 56 pixels each way.');
        $h->assertContains('<span class="tile"><svg viewBox="21.15 22.55 365 365"', $dock);
        $h->assertContains('<svg viewBox="21.15 22.55 365 365"', $read('src/Http/View.php'), 'The same drawing at the top of the window.');
        $h->assertContains('launch.append(note);', $dock);
        $h->assertContains("launch.title = label || 'Edit with AI';", $dock);
        $h->assertContains("launch.setAttribute('aria-label', (label || 'Edit with AI') + (says.aloud && ', ' + says.aloud));", $dock);
    });

    $h->run('a site that switches the microphone off is told what to change, in one sentence', static function (Harness $h) use ($read): void {
        $js = $read('public/assets/dictate.js');
        $h->assertContains('to the Permissions-Policy header your website sends', $js);
        $h->assertNotContains('Open the full page', $js);
    });
};
