<?php

declare(strict_types=1);

use Webgentic\Local\Http\Assets;
use Webgentic\Local\Http\View;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Tests\Harness;

/**
 * One job at a time: the top of the drawer says where the person is, the draft is one card with
 * Discard and Publish under it, the message box is at the bottom, and everything off the surface
 * keeps a named way in (docs/interface.md).
 */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);
    $page = static function (array $state, array $settings = []): DOMDocument {
        $html = View::page(new Config($settings + Config::defaults()), $state);
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8">' . $html);
        libxml_clear_errors();

        return $dom;
    };
    $app = $page(['claimed' => true, 'signed_in' => true]);
    $find = static function (DOMDocument $dom, string $query): array {
        return iterator_to_array((new DOMXPath($dom))->query($query));
    };
    $words = static fn (DOMNode $node): string => trim((string) preg_replace('/\s+/', ' ', $node->textContent));
    $ids = static function (DOMDocument $dom) use ($find): array {
        return array_map(static fn (DOMNode $node): string => $node->getAttribute('id'), $find($dom, '//*[@id]'));
    };

    $h->run('the top of the drawer: where you are, then History, the window, Menu and Close', function (Harness $h) use ($app, $find, $words): void {
        $right = $find($app, '//header[contains(@class,"drawer-header")]/div[contains(@class,"header-right")]/button');
        $h->assertSame(['choice-history', 'window-button', 'account-button', 'dock-close'], array_map(static fn (DOMNode $b): string => $b->getAttribute('id'), $right));
        $h->assertSame('History', $words($right[0]), 'History says History.');
        $h->assertSame('Move the window', $right[1]->getAttribute('aria-label'), 'The one tool that is an icon alone says what it is when asked.');
        $h->assertTrue($right[1]->hasAttribute('hidden'), 'And it waits until the page says that the window can be moved.');
        $h->assertSame(['Left', 'Right', 'Corner', 'Small'], array_map($words, $find($app, '//*[@id="window-menu"]//button[@data-place]')), 'Four places, each with its word.');
        $h->assertSame('Menu', $words($right[2]), 'The menu says Menu.');
        $h->assertCount(1, $find($app, '//*[@id="header-where"][@hidden]'), 'The line for "Private draft" waits until a draft is open.');
        $h->assertCount(1, $find($app, '//*[@id="header-title"][contains(@class,"sr-only")]'), 'The name of a chat is read out, not shown.');
        $new = $find($app, '//header//div[contains(@class,"header-left")]/button[@id="header-new"][@hidden]');
        $h->assertCount(1, $new, 'New chat waits until the chat has a message.');
        $h->assertSame('New chat', $words($new[0]), 'New chat has the same words as its row in the Menu.');
        $h->assertCount(1, $find($app, '//*[@id="menu-new"]'), 'The Menu keeps its row.');
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $h->assertTrue(!str_contains($script, 'context-where'), 'The page the drawer is on is not named at the top.');
        $h->assertCount(1, $find($app, '//*[@id="nav-back"][@hidden]'), 'Back shows only inside another view.');

        // The three tabs, the plus and the list button are gone: their functions are below.
        foreach (['nav-toggle', 'new-conversation', 'choice-ask', 'context-line', 'more-settings'] as $gone) {
            $h->assertCount(0, $find($app, '//*[@id="' . $gone . '"]'), $gone . ' is not on the page.');
        }

        $h->assertCount(0, $find($app, '//*[contains(@class,"main-choices")]'));
    });

    $h->run('pointing: Expand selection, then Back to original, which goes to what was pointed at first', function (Harness $h): void {
        $assets = dirname(__DIR__, 2) . '/public/assets/';
        $drawer = (string) file_get_contents($assets . 'app.js');
        $page = (string) file_get_contents($assets . 'dock.js');
        $h->assertTrue(str_contains($drawer, "sizeButton('Expand selection', 'wider'") && str_contains($drawer, "sizeButton('Back to original', 'narrower'"));
        $h->assertTrue(!str_contains($drawer, 'Point at the bigger part') && !str_contains($drawer, 'Back to the smaller part'), 'One name for one thing.');
        // The page keeps every step out. Going back takes the first, not the last, and empties them.
        $h->assertTrue(preg_match('/var back = narrower\[0\];\s+narrower = \[\];/', $page) === 1 && !str_contains($page, 'narrower.pop()'));
    });

    $h->run('pointing: More is one list in the drawer\'s own menu, and holds every line it held', function (Harness $h): void {
        $tools = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/tools.js');
        $h->assertTrue(str_contains($tools, "'menu-popover point-menu'") && str_contains($tools, "btn('More', 'quiet'"), 'A quiet control that opens the drawer\'s menu.');

        foreach (
            ["action('Add another like this', 'plus', addForm, true)", "action('Move or take out', 'swap', moveForm, true)", 'more.push(rewrite)',
            "action('Add to my to do list', 'check', todoForm, true)", "action('See its code', 'file', codePanel, { classes: 'detail-only' })"] as $line
        ) {
            $h->assertTrue(str_contains($tools, $line), $line . ' is behind More.');
        }

        $h->assertTrue(str_contains($tools, 'make(thing, later ? open : node)'), 'Cancel goes back to a button that can be seen.');
        // What the list does with Escape, a button beside it and no line in sight is driven in a browser.
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.css');
        $h->assertTrue(str_contains($css, 'html:not(.view-detailed) .detail-only { display: none !important; }'), 'A line of the Detailed view stays out of the simple one, whatever holds it.');
        $h->assertTrue(!str_contains($css, '.view-detailed .point-row .picked-chip'), 'In the Detailed view the chip gives way first too, so the row stays one row.');
    });

    $h->run('no id is used twice, on any of the three pages', function (Harness $h) use ($page, $app, $ids): void {
        foreach ([$app, $page(['claimed' => false]), $page(['claimed' => true, 'signed_in' => false])] as $dom) {
            $twice = array_keys(array_filter(array_count_values($ids($dom)), static fn (int $times): bool => $times > 1));
            $h->assertSame([], $twice, 'An id names one element.');
        }
    });

    $h->run('the Menu holds every way in that left the surface', function (Harness $h) use ($app, $find, $words): void {
        $rows = array_map($words, $find($app, '//*[@id="account-menu"]//*[contains(@class,"menu-row")]//span[contains(@class,"menu-row-left")]'));
        $h->assertSame(['New chat', 'Improve', 'Settings', 'Find anything',
            'Open the full page', 'Download this conversation', 'Sign out'], $rows);
        $h->assertCount(1, $find($app, '//*[@id="menu-settings"]//*[@id="claude-line"]'), 'Whether the AI is connected is read on the row Settings, with no press more than the Menu.');

        foreach ($find($app, '//*[@id="account-menu"]//*[contains(@class,"menu-row")]') as $row) {
            $h->assertCount(1, (new DOMXPath($app))->query('.//*[local-name()="svg"]/*', $row)->length > 0 ? [1] : [], 'Each row has its icon drawn.');
        }
    });

    $h->run('Improve holds what left the Menu: the to do list and saved requests, under a name each', function (Harness $h) use ($app, $find, $words): void {
        $h->assertCount(1, $find($app, '//*[@id="improve-view"]//*[@id="improve-body"]'), 'What Improve draws comes first.');
        $h->assertSame(['To do', 'Saved requests'], array_map($words, $find($app, '//*[@id="improve-view"]//*[@id="own-jobs"]/h3')));

        foreach (['todo-body', 'own-saved'] as $id) {
            $h->assertCount(1, $find($app, '//*[@id="own-jobs"]//*[@id="' . $id . '"]'), $id . ' is in Improve.');
        }

        foreach (['menu-todo', 'menu-saved'] as $id) {
            $h->assertCount(0, $find($app, '//*[@id="' . $id . '"]'), $id . ' left the Menu.');
        }

        $h->assertCount(1, $find($app, '//*[@id="menu-improve"]//*[@id="menu-todo-count"]'), 'How many wait is counted on the row Improve.');
    });

    $h->run('the message box: Attach, Point and Edit with their words, Dictate where the browser can, Saved once something is saved', function (Harness $h) use ($app, $find, $words): void {
        $tools = $find($app, '//*[@id="ask-form"]//div[contains(@class,"composer-tools")]/button');
        $h->assertSame(['attach-button', 'point-button', 'edit-button', 'dictate-button', 'saved-button'], array_map(static fn (DOMNode $b): string => $b->getAttribute('id'), $tools));
        $h->assertSame(['Attach', 'Point', 'Edit', 'Dictate', 'Saved'], array_map($words, $tools));
        $h->assertTrue($tools[3]->hasAttribute('hidden'), 'Dictate waits until app.js has seen that the browser has speech recognition.');
        $h->assertTrue($tools[4]->hasAttribute('hidden'), 'Saved waits until there is something saved.');
        $h->assertFalse($tools[2]->hasAttribute('hidden'), 'Edit is on the surface.');
        $h->assertCount(1, $find($app, '//label[@for="prompt"]'), 'The message box has a label of its own, not only a placeholder.');
    });

    $h->run('the AI connection is the first part of Settings, open, and every way to it goes there', function (Harness $h) use ($app, $find): void {
        $h->assertCount(1, $find($app, '//*[@id="settings-view"]/div/div[1][@id="claude"]'), 'First, so it is on the screen when Settings opens.');
        $h->assertCount(0, $find($app, '//*[@id="claude"]/ancestor-or-self::details'), 'In no fold: a fold would cost its jobs a press.');

        foreach (['claude-title', 'claude-state', 'claude-status', 'claude-actions'] as $id) {
            $h->assertCount(1, $find($app, '//*[@id="claude"]//*[@id="' . $id . '"]'), $id . ' moved with it.');
        }

        $h->assertCount(0, $find($app, '//*[@id="claude-view" or @id="menu-claude"]'), 'The old screen and its row are gone.');
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $tools = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/tools.js');
        $h->assertNotContains("showView('claude')", $script, 'Nothing opens the old screen.');
        $h->assertNotContains('menu-claude', $script . $tools);
        $h->assertContains("add('AI connection', 'ai', press('menu-settings'), 'connect sign in account login');", $tools, 'Its old name finds it.');
        $h->assertContains("signOut.setAttribute('data-not-first', '');", $script, 'Opening Settings never puts the keyboard on Sign out of Claude.');
        $h->assertContains('button:not([hidden]):not([data-not-first])', $script);
        $h->assertNotContains('AI connection from the account menu', implode('', array_map('file_get_contents', glob(dirname(__DIR__, 2) . '/src/Bridge/*.php'))));
        $h->assertContains("'Not signed in. This demo plays recorded answers.': 'AI: recorded answers',", $script, 'In a recorded demo the row Settings is the only door to the AI, so it names the AI.');

        // Every sentence that says where to sign in names the place there is.
        foreach (['INSTALL.md', 'src/Agent/ClaudeCheck.php', 'src/Cli/Doctor.php'] as $file) {
            $said = (string) preg_replace('/\\s+/', ' ', (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file));
            $h->assertNotContains('choose **AI connection**', $said, $file);
            $h->assertNotContains('Claude page', $said, $file);
            $h->assertContains('Settings', $said, $file);
        }
    });

    $h->run('the keyboard shortcuts are a list Find anything opens, and no part of Settings', function (Harness $h) use ($app, $find, $words): void {
        $h->assertCount(0, $find($app, '//*[@id="settings-view"]//kbd'), 'No key is listed in Settings.');
        $h->assertSame(['Anywhere', 'In a review', 'In History', 'In the message box'], array_map($words, $find($app, '//*[@id="shortcuts-list"]/h3')), 'The whole list is on the page, once.');
        $h->assertCount(18, $find($app, '//*[@id="shortcuts-list"]/dl/div'), 'Every key that was listed in Settings is in it.');
        $tools = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/tools.js');
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $h->assertContains("el('div', 'find-foot')", $tools, 'One link at the foot of Find anything.');
        $h->assertContains("items.push({ words: 'Keyboard shortcuts', icon: 'keyboard', run: W.shortcuts, also: 'keys help settings', kind: 'typed' });", $tools, 'Its old name finds it.');
        $h->assertContains('onKeys: openKeys', $tools, 'And ? opens the same list.');
        $h->assertContains('hook.onKeys();', $script);
        $h->assertSame(1, preg_match('/event\\.preventDefault\\(\\);\\s+if \\(event\\.key === \'\\?\'\\) \\{\\s+event\\.stopPropagation\\(\\);\\s+\\}\\s+sheet\\.close\\(\\);/', $tools), 'A key that closes the list is never typed into the box the keyboard goes back to.');
        $h->assertNotContains('(pointer: coarse)', $tools, 'The link is there on a touch screen too, as the part of Settings was: a tablet can have a keyboard.');
        $h->assertContains("body.querySelectorAll('kbd')", $tools, 'The keys that close the list are read from the list.');
        $h->assertContains('names.indexOf(event.key) !== -1', $tools, 'A key the list does not name leaves it open.');
        $h->assertNotContains('fold-shortcuts', $script . $tools);
    });

    $h->run('Settings opens as a short list: two choices open, every other part a named fold', function (Harness $h) use ($app, $find, $words): void {
        $open = array_map($words, $find($app, '//*[@id="settings-view"]/div/div[contains(@class,"flat-section")]/h3'));
        $h->assertSame(['AI connection', 'How much to show', 'Appearance'], $open);
        $folds = $find($app, '//*[@id="settings-view"]/div/details[contains(@class,"settings-fold")]');
        $names = [];

        foreach ($folds as $fold) {
            $name = (new DOMXPath($app))->query('./summary/span[contains(@class,"section-heading")]', $fold);
            $h->assertSame(1, $name->length, 'A fold has one name, of the class Find anything reads.');
            $h->assertFalse($fold->hasAttribute('open'), 'Closed until its name is pressed.');
            $names[] = $words($name->item(0));
        }

        $h->assertSame(['The AI, publishing and limits', 'Your editor', 'Site tools', 'Usage and reports',
            'Sign-ins and AI apps'], $names);

        // What only the owner sees is marked, so Find anything does not offer it to anyone else.
        foreach (
            ['owner-fields' => 1, 'owner-fields-more' => 1, 'settings-map' => 1, 'people-section' => 1, 'site-tools' => 1, 'settings-watch' => 1, 'settings-notify' => 1,
            'settings-house' => 0, 'usage-box' => 0, 'settings-report' => 0, 'end-sessions' => 0, 'mcp-make' => 0] as $id => $marks
        ) {
            $h->assertCount($marks, $find($app, '//*[@id="' . $id . '"]/ancestor-or-self::*[@data-owner]'), $id . ' is marked as the owner\'s, or is not.');
        }

        // Everything that was in Settings is still in it.
        foreach (
            ['straight-on', 'side-by-side', 'tips-again', 'setting-model', 'setting-notes',
            'setting-check-paths', 'publish-paused', 'setting-pause-reason', 'setting-daily-limit', 'setting-default-view',
            'editor-template', 'clear-cache', 'path-check', 'health-run', 'diagnostics-link', 'people-box', 'usage-box',
            'end-sessions', 'mcp-keys', 'mcp-make',
            'settings-house', 'settings-map', 'settings-report', 'settings-watch', 'settings-notify'] as $id
        ) {
            $h->assertCount(1, $find($app, '//*[@id="settings-view"]//*[@id="' . $id . '"]'), $id . ' is in Settings.');
        }

        // The site watch stands in Site tools, above Notifications.
        $h->assertCount(1, $find($app, '//*[@id="site-tools"]//*[@id="settings-watch"]/following-sibling::*[@id="settings-notify"]'));

        // Two of the choices about how changes are shown stand under Appearance, which is always open.
        // The third is first in the fold of the AI, above the line that says the rest is the owner's.
        foreach (['side-by-side', 'tips-again'] as $id) {
            $h->assertCount(1, $find($app, '//*[@id="how-you-work"]//*[@id="' . $id . '"][preceding::*[@id="theme-label"]]'), $id . ' is under Appearance.');
        }

        $h->assertCount(1, $find($app, '//*[@id="agent-settings"]/div/*[1][self::label][@for="straight-on"]/following-sibling::*[1][@id="settings-owner-note"]'), 'Each person\'s own switch comes before what only the owner can change.');
        $h->assertCount(0, $find($app, '//*[@id="straight-on"]/ancestor::*[@data-owner]'), 'Everyone sees it.');

        // Find anything looks through the names of Settings and the words kept with them: each old name is there.
        $known = static fn (string $id): string => strtolower($find($app, $id)[0]->textContent . ' ' . $find($app, $id)[0]->getAttribute('data-find'));

        foreach (
            ['//*[@id="theme-label"]' => ['How changes are shown and made', 'Keep the page beside Webgentic, not under it', 'Show the tips again'],
            '//*[@id="agent-settings"]/summary/span' => ['How changes are shown and made', 'Make the changes straight away']] as $id => $names
        ) {
            foreach ($names as $name) {
                $h->assertContains(strtolower($name), $known($id));
            }
        }

        // The drawer decides these two (wantsAutoPreview and pageReloadsItself in app.js): nobody is asked.
        foreach (['auto-preview', 'auto-reload'] as $id) {
            $h->assertCount(0, $find($app, '//*[@id="' . $id . '"]'), $id . ' is not a switch any more.');
        }
    });

    $h->run('after the account is made, the owner of a WordPress site has one button to the drawer there, through WordPress\'s own sign-in', function (Harness $h) use ($find, $words): void {
        $owner = ['claimed' => true, 'signed_in' => true, 'owner' => true, 'instance' => '', 'cms_route' => true, 'cms_label' => 'WordPress'];
        $links = static function (array $settings, array $state) use ($find): array {
            $dom = new DOMDocument();
            @$dom->loadHTML('<?xml encoding="utf-8">' . View::page(new Config(array_replace_recursive(Config::defaults(), $settings)), $state));

            return $find($dom, '//*[@id="welcome"]/*[@id="welcome-site"][@hidden]/a[contains(@class,"btn-primary")]');
        };

        // Both addresses are the site's own, from the config; #webgentic is what opens the drawer there.
        foreach (['https://shop.example' => 'https://shop.example', 'https://shop.example/' => 'https://shop.example', 'http://127.0.0.1:8972' => 'http://127.0.0.1:8972', 'https://example.com/blog/' => 'https://example.com/blog'] as $url => $site) {
            $found = $links(['site_url' => $url], $owner);
            $h->assertCount(1, $found, $url);
            $h->assertSame($site . '/wp-login.php?redirect_to=' . rawurlencode($site . '/#webgentic'), $found[0]->getAttribute('href'));
            $h->assertSame('Sign in to WordPress and open your site', $words($found[0]));
            // WordPress shows its form to somebody already signed in too: they have a link past it.
            $past = $find($found[0]->ownerDocument, '//*[@id="welcome-site"]/p/a');
            $h->assertSame([$site . '/#webgentic'], array_map(static fn (DOMElement $a): string => $a->getAttribute('href'), $past));
        }

        // A value of the request never reaches it.
        $_GET['redirect_to'] = $_SERVER['HTTP_HOST'] = 'evil.example';
        $h->assertNotContains('evil.example', $links(['site_url' => 'https://shop.example'], $owner)[0]->getAttribute('href'));
        unset($_GET['redirect_to'], $_SERVER['HTTP_HOST']);

        // Not offered where it would lead nowhere: an address that is not a plain web address, the drawer
        // switched off, a site without WordPress or without its plugin, and anybody but the owner.
        foreach (['', 'javascript:alert(1)', '//evil.example', 'https://a@evil.example', 'https://shop.example/?x=1', 'https://shop.example/#x', "https://shop.example\n", 'https://shop.example\\@evil.example'] as $url) {
            $h->assertCount(0, $links(['site_url' => $url], $owner), json_encode($url));
        }

        $h->assertCount(0, $links(['site_url' => 'https://shop.example', 'dock' => ['enabled' => false]], $owner));

        foreach ([['cms_label' => 'Drupal'], ['cms_label' => 'Magento'], ['cms_route' => false], ['owner' => false], ['signed_in' => false], ['claimed' => false]] as $other) {
            $h->assertCount(0, $links(['site_url' => 'https://shop.example'], $other + $owner), json_encode($other));
        }
    });

    $h->run('Settings tells the owner how a person is added: on the server, with the command the README gives', function (Harness $h) use ($root, $page, $find, $words): void {
        $part = '//*[@id="settings-view"]//*[@id="sign-ins"]//*[@data-owner]/*[@id="people-add"]';
        $owner = ['claimed' => true, 'signed_in' => true, 'owner' => true, 'instance' => ''];
        $app = $page($owner);
        $commands = static fn (DOMDocument $dom): array => array_map($words, $find($dom, $part . '//code[contains(@class,"site-code")]'));

        $h->assertCount(1, $find($app, $part), 'Under "Sign-ins and AI apps", where two strangers looked for it.');
        $h->assertCount(1, $find($app, '//*[@id="people-add"]'), 'And nowhere else.');
        $h->assertCount(1, $find($app, '//*[@id="usage-section"]//*[@id="people-section"][@data-owner][@hidden]//*[@id="people-box"]'), 'What each person used stays with the usage.');
        $h->assertCount(0, $find($app, '//*[@id="usage-section"]//code'), 'With no command there.');
        $h->assertCount(1, $find($app, $part . '/following::*[@id="mcp-section"]'), 'Above the keys of AI apps, whose list grows.');
        $h->assertContains('A new person is added on the server: no web page can add one.', $words($find($app, $part)[0]));
        $h->assertContains('This person can publish changes, code included.', $words($find($app, $part)[0]));
        $h->assertSame(['sudo php bin/wgl user:add them@example.com'], $commands($app));

        // Where the site's own sign-in is on offer, its administrators need no new password.
        $shop = $page(['cms_route' => true, 'cms_label' => 'WordPress'] + $owner);
        $h->assertSame(['sudo php bin/wgl user:add --cms them@example.com', 'sudo php bin/wgl user:add them@example.com'], $commands($shop));
        $h->assertContains('WordPress administrator', $words($find($shop, $part)[0]));
        $h->assertNotContains('WordPress', $words($find($app, $part)[0]), 'Not offered where it cannot work.');

        // An owner with only a phone cannot run it: one sentence, after the last command, says who does.
        foreach ([$app, $shop] as $dom) {
            $phone = $find($dom, $part . '/*[last()][self::p][@id="people-add-phone"]');
            $h->assertCount(1, $phone);
            $h->assertSame('With only a phone: the command is run once, on the server, by whoever looks after it, and Copy puts it on the clipboard to send to them.', $words($phone[0]));
        }

        // On a server with several installs, both name this one.
        $h->assertSame(
            ['sudo php bin/wgl user:add --instance shop --cms them@example.com', 'sudo php bin/wgl user:add --instance shop them@example.com'],
            $commands($page(['cms_route' => true, 'cms_label' => 'WordPress', 'instance' => 'shop'] + $owner))
        );

        // A demo, or an install made with --config: the file is named, and sudo is there only where the server says so.
        $h->assertSame(['sudo php bin/wgl user:add --config /srv/x/config.php them@example.com'], $commands($page(['config' => '/srv/x/config.php'] + $owner)));
        $h->assertSame(
            ['php bin/wgl user:add --config \'/home/ann/my demo/conf/config.php\' --cms them@example.com', 'php bin/wgl user:add --config \'/home/ann/my demo/conf/config.php\' them@example.com'],
            $commands($page(['cms_route' => true, 'cms_label' => 'WordPress', 'instance' => 'shop', 'config' => '/home/ann/my demo/conf/config.php', 'sudo' => false] + $owner))
        );

        // Each command is one line that scrolls in its own box, with one Copy button beside it: on a phone
        // its end is past the edge, and a person who cannot take the whole of it stops here.
        foreach ([$app, $shop, $page(['config' => '/srv/x/config.php'] + $owner)] as $dom) {
            $rows = $find($dom, $part . '//code[contains(@class,"site-code-line")]/parent::*[contains(@class,"inline-form")][count(code)=1]');
            $h->assertCount(count($commands($dom)), $rows, 'Every command has a row of its own.');
            $copies = $find($dom, $part . '//code[contains(@class,"site-code-line")]/following-sibling::button[@type="button"][@data-copy-code]');
            $h->assertSame(array_fill(0, count($rows), 'Copy'), array_map($words, $copies), 'And one Copy, beside it.');
            $h->assertCount(count($rows), $find($dom, $part . '//button'), 'No other button.');

            foreach ($copies as $copy) {
                $h->assertCount(1, $find($dom, '//p[@id="' . $copy->getAttribute('aria-describedby') . '"]'), 'It says which command it copies.');
            }
        }

        // The whole command or none: not where the name is not known, and not for anyone but the owner.
        foreach ([['instance' => null] + $owner, ['owner' => false] + $owner, ['claimed' => true, 'signed_in' => true]] as $state) {
            $h->assertNotContains('user:add', $page($state)->saveHTML());
        }

        // Both are commands that exist, and nobody who is not signed in is told them.
        foreach (['user:add <email>', 'user:add --cms <email>'] as $real) {
            $h->assertContains('php bin/wgl ' . $real, (string) file_get_contents($root . '/docs/guide.md'));
        }

        $h->assertNotContains('user:add', $page(['claimed' => true, 'signed_in' => false, 'cms_route' => true, 'cms_label' => 'WordPress'])->saveHTML());

        // Find anything reads the heading, and these words with it.
        $heading = $find($app, $part . '//h4[contains(@class,"field-label")]')[0];
        $h->assertSame('Add a person', $words($heading));

        foreach (['new', 'user', 'invite', 'second', 'another', 'colleague', 'team', 'staff', 'account'] as $word) {
            $h->assertContains($word, $heading->getAttribute('data-find'));
        }
    });

    $h->run('every element the scripts look up by id is on a page, or made by a script', function (Harness $h) use ($root, $page, $app, $ids): void {
        $onPage = array_flip(array_merge(
            $ids($app),
            $ids($page(['claimed' => false])),
            $ids($page(['claimed' => true, 'signed_in' => false])),
            $ids($page(['claimed' => true, 'signed_in' => false, 'cms_route' => true, 'cms_label' => 'WordPress'])),
            $ids($page(['claimed' => true, 'signed_in' => true, 'owner' => true, 'cms_route' => true, 'cms_label' => 'WordPress', 'images' => 'OpenAI'], ['site_url' => 'https://shop.example']))
        ));
        $js = '';

        foreach (Assets::SCRIPTS as $file) {
            $js .= (string) file_get_contents($root . '/public/assets/' . $file) . "\n";
        }

        preg_match_all("/getElementById\\('([a-z0-9-]+)'\\)/", $js, $asked);
        $missing = [];

        foreach (array_unique($asked[1]) as $id) {
            // Made by a script: `.id = 'x'`, or built into an id from parts.
            if (!isset($onPage[$id]) && preg_match("/\\.id = '" . preg_quote($id, '/') . "'|setAttribute\\('id', '" . preg_quote($id, '/') . "'\\)/", $js) !== 1) {
                $missing[] = $id;
            }
        }

        $h->assertSame([], $missing, 'A script asks for an element that no page has and no script makes.');

        // Find anything presses buttons by id: each of them is on the page.
        preg_match_all("/press\\('([a-z0-9-]+)'\\)/", (string) file_get_contents($root . '/public/assets/tools.js'), $pressed);
        $h->assertTrue(count($pressed[1]) >= 5, 'Find anything has its buttons.');
        $h->assertSame(
            [],
            array_values(array_filter(array_unique($pressed[1]), static fn (string $id): bool => !isset($onPage[$id]))),
            'Find anything presses a button that is not there.'
        );
    });

    $h->run('one name for one thing: Draft, Published, Undone, Discarded', function (Harness $h) use ($root): void {
        $read = '';

        foreach ([...array_map(static fn (string $name): string => 'public/assets/' . $name, [...Assets::SCRIPTS, ...Assets::SITE_SCRIPTS]), 'src/Http/View.php'] as $file) {
            $read .= (string) file_get_contents($root . '/' . $file) . "\n";
        }

        // Every quoted string a person could read.
        preg_match_all("/'((?:[^'\\\\\\n]|\\\\.)*)'/", $read, $found);
        $old = array_values(array_filter(array_unique($found[1]), static function (string $said): bool {
            return preg_match('/\bReject(ed|ing)?\b|\breject it\b|Not live yet|Preview is on\.|Waiting for (your )?review|Close preview|For a developer\. You do not need it/', $said) === 1;
        }));
        $h->assertSame([], $old, 'The old words are gone from the drawer and the page.');

        $js = (string) file_get_contents($root . '/public/assets/app.js');
        $h->assertContains("case 'proposed': return ['Draft', 'warn'];", $js);
        $h->assertContains("case 'rejected': return ['Discarded', 'muted'];", $js);
        $h->assertContains("var state = el('span', 'header-state', 'Private draft');", $js, 'The top of the drawer says the draft is private.');
        $h->assertContains("barTitle.textContent = 'Private draft: ' + what;", (string) file_get_contents($root . '/public/assets/dock.js'), 'And so does the bar on the page.');

        foreach (['src/Bridge/Handler.php', 'src/Bridge/SignInTools.php', 'src/Bridge/ConversationTools.php', 'src/Bridge/TurnTools.php', 'src/Bridge/TurnRunTools.php', 'src/Bridge/PromptTools.php', 'src/Bridge/ChangeListTools.php', 'src/Bridge/ReviewTools.php', 'src/Bridge/PublishTools.php', 'src/Bridge/UndoTools.php', 'src/Bridge/TextFixTools.php', 'src/Bridge/PageEditTools.php', 'src/Bridge/ContentTools.php', 'src/Bridge/SettingsTools.php', 'src/Bridge/UpkeepTools.php', 'src/Bridge/JobTools.php', 'src/Bridge/SiteTools.php'] as $file) {
            $h->assertSame(0, preg_match('/Reject (it|the change)|or reject it/', (string) file_get_contents($root . '/' . $file)), $file . ' says Discard.');
        }
    });

    $h->run('the draft card: Discard then Publish under what they decide, the rest one press away', function (Harness $h) use ($root): void {
        $js = str_replace("\r\n", "\n", (string) file_get_contents($root . '/public/assets/app.js'));
        $css = (string) file_get_contents($root . '/public/assets/app.css');

        $h->assertContains("actions.appendChild(reject);\n            actions.appendChild(fix || approve);", $js, 'Discard on the left, the main button on the right.');
        $h->assertContains("var reject = button('Discard draft', '');", $js, 'The button says what it throws away.');
        $h->assertContains(
            "decideFoot.appendChild(el('span', 'review-private', 'Visitors cannot see this draft.'));",
            $js,
            'Who cannot see the draft is said where the decision is made, in words that stay true when it is handed to the owner.'
        );
        $h->assertContains("setText(reviseChipText, 'A message changes this draft.');", $js, 'And what a message typed now does.');
        $h->assertContains('tuckReply(items.length > 0);', $js, 'The reply above a draft that lists its changes folds to one line.');
        $h->assertContains('.review > .card-actions.review-decide { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);', $css, 'The two are the same size.');
        $h->assertContains("var seeCode = button('See the code', 'quiet', function () {", $js, 'The code is the first thing in More.');
        $h->assertContains('html:not(.view-detailed) #review .code-fold:not([open]) { display: none; }', $css, 'And is not on the surface in Simple view.');
        $h->assertContains(
            "foot.appendChild(el('span', 'elapsed detail-only', (verb || 'Took') + ' ' + duration(seconds)));",
            $js,
            'The time a reply took is for Detailed view; Copy stays in both.'
        );
        $h->assertContains("'Some parts can only be seen after you publish.'", $js, 'What the page cannot show is still said, once.');
        $h->assertContains("'The new picture shows on the page once you publish.'", $js, 'By name, when it is the picture.');
        $h->assertContains("box.appendChild(pictureThumb(changeId, shown));", $js, 'A new picture is shown as the picture.');
        $h->assertContains(
            "&& data.pictures.every(function (picture) { return pictureFile(picture, pictureFiles) !== ''; });",
            $js,
            'The line that names the picture steps aside only when every picture can be shown.'
        );
        $h->assertContains("return exact.length === 1 ? exact[0] : (named.length === 1 ? named[0] : '');", $js, 'Two files of one name: no guess.');
        $h->assertContains("if (!answer.ok || Number(answer.headers.get('Content-Length') || 0) > limit) {", $js, 'A picture too large is not read at all.');
        $h->assertContains(
            "window.fetch(base + '/api/changes/' + Number(changeId) + '/file?path=' + encodeURIComponent(path), { credentials: 'same-origin' })",
            $js,
            'Read through this service, which asks who is signed in: never from another address.'
        );
        $h->assertContains("reject.title = 'Throws this draft away. Your site stays as it is.';", $js, 'Discard says what it does.');
        $h->assertContains("var closeWords = reviewed ? 'Close Webgentic. Your draft is kept.' : 'Close Webgentic';", $js, 'Closing the drawer is not discarding.');
        $h->assertContains("var backToLive = toolButton('Stop previewing', 'close', 'quiet');", (string) file_get_contents($root . '/public/assets/dock.js'));
    });

    $h->run('no coloured edge down the side of anything, and a report with no badges', function (Harness $h) use ($root): void {
        foreach (glob($root . '/public/assets/*.{css,js}', GLOB_BRACE) ?: [] as $file) {
            $text = (string) file_get_contents($file);
            // Rule by rule. A square turned round, with two of its edges drawn, is the arrow of a fold.
            preg_match_all('/[^{}]*\{[^{}]*\}/', $text, $rules);
            $edges = [];

            foreach ($rules[0] as $rule) {
                if (!str_contains($rule, 'rotate(') && preg_match('/border-(?:left|right|inline(?:-start|-end)?)(?:-width)?\s*:\s*(?:[2-9]|\d{2,})px[^;}]*/', $rule, $edge) === 1) {
                    $edges[] = $edge[0];
                }
            }

            $h->assertSame([], $edges, basename($file) . ' marks something with a thick edge on one side.');
        }

        $report = (string) file_get_contents($root . '/public/assets/improve.css') . (string) file_get_contents($root . '/public/assets/improve.js');

        foreach (['im-chip', 'im-glyph', 'im-kind'] as $gone) {
            $h->assertFalse(str_contains($report, $gone), $gone . ': how much a finding matters is said in words and by its place.');
        }
    });

    $h->run('before and after on the draft card: the part of the page that changed is found, and nothing is shown when nothing did', function (Harness $h) use ($root): void {
        $js = (string) file_get_contents($root . '/public/assets/proof.js');
        $h->assertContains("side + '-desktop-full.jpg'", $js, 'The pictures the second look has already taken, by the names it gives them.');
        $h->assertContains("kind !== 'draft' || proof.state === 'waiting' || proof.stale", $js, 'Never a picture of a draft that has changed since.');
        $h->assertSame(1, preg_match('#// wgl:changed-part:start(.*?)// wgl:changed-part:end#s', $js, $m), 'The helper is marked.');

        // Run the helper when Node is installed. The string checks above run without it.
        $probe = @shell_exec('node --version 2>&1');

        if (!is_string($probe) || !str_starts_with(trim($probe), 'v')) {
            return;
        }

        $dir = $h->tempDir('wgl-js');
        // A page 120 across and 400 down: grey, with a black part from x to X and from y to Y.
        file_put_contents($dir . '/t.js', $m[1] . "\n"
            . 'function page(rows, x, X, y, Y) { var d = new Uint8ClampedArray(120 * rows * 4).fill(200);'
            . ' for (var r = y; r < Y; r++) { for (var c = x; c < X; c++) { d.fill(0, (r * 120 + c) * 4, (r * 120 + c) * 4 + 3); } } return d; }'
            . 'var plain = page(400, 0, 0, 0, 0); var noise = page(400, 0, 0, 0, 0); noise[0] = 215;'
            . 'var low = changedPart(plain, page(400, 30, 50, 300, 306), 120);'
            . 'var edge = changedPart(plain, page(400, 100, 120, 396, 400), 120);'
            . 'var all = changedPart(plain, page(380, 0, 120, 0, 380), 120);'
            . 'process.stdout.write(JSON.stringify([changedPart(plain, plain, 120), changedPart(plain, noise, 120), low, edge, all, changedPart(plain, page(401, 0, 0, 0, 0), 120), changedPart(plain, page(440, 0, 0, 0, 0), 120), changedPart(page(440, 0, 0, 0, 0), plain, 120)]));');
        $said = json_decode((string) shell_exec('node ' . escapeshellarg($dir . '/t.js')), true);
        $h->assertSame([null, null], array_slice($said, 0, 2), 'The same page, or one a camera saw a little differently, is no change.');
        [, , $low, $edge, $all, $rounding, $grew, $shrank] = $said;
        $h->assertSame(null, $rounding, 'One row more or less is rounding.');
        $h->assertTrue($grew !== null && $grew === $shrank && ($grew['y'] + $grew['w'] * 9 / 16) * 120 > 400, 'What was added or taken away at the foot of the page is found.');
        $h->assertTrue($low['w'] == 0.5 && $low['x'] + $low['w'] >= 50 / 120, 'A small part is shown twice as large, and whole.');
        $h->assertTrue($low['x'] * 120 <= 30 - 23, 'With room before it, for the words that are the same in both.');
        $h->assertTrue($low['y'] * 120 < 300 && ($low['y'] + $low['w'] * 9 / 16) * 120 > 306, 'Far down the page is found too.');
        $h->assertTrue($edge['x'] + $edge['w'] <= 1 && ($edge['y'] + $edge['w'] * 9 / 16) * 120 <= 400, 'It never looks past the edge of the picture.');
        $h->assertTrue($all['w'] == 1 && $all['x'] == 0 && $all['y'] == 0, 'A page that is all new is shown from its top, at its full width.');
    });
};
