<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * The plugin's contact form, run for real against a small stand-in for WordPress in a separate
 * PHP process. Anyone may POST to it: it mails the administrator's address and no other, adds no
 * header from what was typed, goes back only to this site, holds to its limits, and never says a
 * message was sent when it was not.
 */

return static function (Harness $h): void {
    $plugin = dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';

    // $posts: each one POST of the form (fields over a good message), with 'method' and 'address' of its own.
    $run = static function (Harness $h, array $posts, array $more = []) use ($plugin): array {
        $dir = $h->tempDir('wgl-contact');
        @mkdir($dir . '/site', 0755, true);
        $stub = <<<'PHP'
        <?php
        $o = json_decode((string) file_get_contents($argv[1]), true);
        define('ABSPATH', $o['dir'] . '/');
        foreach ($o['defines'] as $name) { define($name, '1'); }
        $GLOBALS['transients'] = $o['transients'];
        $GLOBALS['mail'] = [];
        function add_filter($n, $c, $p = 10, $a = 1) {}
        function add_action($n, $c, $p = 10, $a = 1) {}
        function add_shortcode($tag, $call) { $GLOBALS['shortcodes'][$tag] = $call; }
        function home_url($path = '') { return 'https://www.site.example.test' . $path; }
        function admin_url($path = '') { return 'https://www.site.example.test/wp-admin/' . $path; }
        function get_permalink() { return 'https://www.site.example.test/contact/'; }
        function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
        function wp_hash($data) { return hash_hmac('md5', $data, 'a-salt'); }
        function wp_unslash($v) { return stripslashes($v); }
        // As WordPress: a relative address or this host is let through, anything else is the fallback.
        function wp_validate_redirect($to, $fallback) { $host = parse_url($to, PHP_URL_HOST); return $to !== '' && ($host === null || $host === 'www.site.example.test' || $host === 'allowed.example.test') ? $to : $fallback; }
        function esc_attr($t) { return htmlspecialchars($t, ENT_QUOTES); }
        function esc_html($t) { return htmlspecialchars($t, ENT_QUOTES); }
        function esc_textarea($t) { return htmlspecialchars($t, ENT_QUOTES); }
        function esc_url($u) { return str_replace('&', '&#038;', $u); }
        function is_email($e) { return preg_match('/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$/D', $e) === 1; }
        $GLOBALS['options'] = ['admin_email' => 'boss@site.example.test'] + ($o['fresh'] ? [] : ['wgl_contact_shown' => 1]);
        function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
        function update_option($name, $value) { $GLOBALS['options'][$name] = $value; return true; }
        function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
        function set_transient($k, $v, $t) { $GLOBALS['transients'][$k] = $v; return true; }
        function wp_mail($to, $subject, $body, $headers) { $GLOBALS['mail'][] = [$to, $subject, $body, $headers]; return $GLOBALS['o']['mails']; }
        // In admin-post.php these print the admin's bar, so the page must not call them.
        function wp_head() { echo 'ADMIN-HOOKS'; }
        function wp_footer() { echo 'ADMIN-HOOKS'; }
        function get_stylesheet_uri() { return 'theme.css'; }
        function get_template_directory_uri() { return 'parent'; }
        function wp_get_global_stylesheet() { return 'body{font-family:theirs}'; }
        function get_bloginfo($what) { return 'en-GB'; }
        // Where WordPress says PHP can write: not always the system's temp folder.
        function get_temp_dir() { return $GLOBALS['o']['dir'] . '/'; }
        function get_posts($q) { return $GLOBALS['o']['posts'][$q['post_type']] ?? [] ? array_map(fn ($p) => (object) $p, $GLOBALS['o']['posts'][$q['post_type']]) : []; }
        class Ninja_Forms {}
        $wpdb = new class { public $prefix = 'wp_'; public $asked = []; public function get_results($q) { $this->asked[] = $q; return [(object) ['id' => '4', 'title' => 'Bookings']]; } };
        require $o['plugin'];
        wgl_bridge_contact_register();
        $out = ['shortcodes' => array_keys($GLOBALS['shortcodes']), 'forms' => wgl_bridge_forms(), 'asked' => $wpdb->asked, 'answers' => [], 'pages' => []];
        foreach ($o['posts_sent'] as $p) {
            $post = $p['post'] + ['wgl_stamp' => wgl_bridge_contact_stamp(time() - 30)];
            if (isset($p['age'])) { $post['wgl_stamp'] = wgl_bridge_contact_stamp(time() - $p['age']); }
            // A signature that begins like "3e5" must not be read as part of the time.
            if (!empty($p['e'])) { for ($a = 30; preg_match('/\.\d+e\d/', wgl_bridge_contact_stamp(time() - $a)) !== 1; $a++) {} $post['wgl_stamp'] = wgl_bridge_contact_stamp(time() - $a); }
            // As the plugin's own handler asks: whom the send is counted against.
            $from = isset($p['server']) ? wgl_bridge_contact_from($p['server']) : $p['address'];
            $answer = wgl_bridge_contact_answer($p['method'], $post, $from);
            $out['answers'][] = $answer;
            $out['pages'][] = isset($answer['to']) ? '' : wgl_bridge_contact_page($answer);
        }
        $_GET = $o['get'];
        $out['form'] = wgl_bridge_contact_form();
        // What the POSTs above did, kept apart from what the one below does.
        $out += ['mail' => $GLOBALS['mail'], 'transients' => $GLOBALS['transients']];
        $first = $o['posts_sent'][0]['post'] ?? [];
        $out['after'] = wgl_bridge_contact_answer('POST', $first + ['wgl_stamp' => wgl_bridge_contact_stamp(time() - 30)], '192.0.2.9');
        $out['shown'] = get_option('wgl_contact_shown');
        echo json_encode($out + ['locks' => count(glob(ABSPATH . 'wgl-search-*.lock')), 'after_mail' => count($GLOBALS['mail']) - count($out['mail'])]);
        PHP;
        $good = ['wgl_name' => 'Ann', 'wgl_email' => 'ann@visitor.example', 'wgl_message' => 'A room for two, please.', 'wgl_back' => 'https://www.site.example.test/contact/', 'wgl_leave' => ''];
        file_put_contents($dir . '/run.php', $stub);
        file_put_contents($dir . '/input.json', (string) json_encode([
            'dir' => $dir . '/site', 'plugin' => $plugin,
            'posts_sent' => array_map(static fn (array $p): array => ['post' => ($p['post'] ?? []) + $good] + $p + ['method' => 'POST', 'address' => '192.0.2.1'], $posts),
        ] + $more + ['fresh' => false, 'mails' => true, 'transients' => [], 'get' => [], 'defines' => [], 'posts' => []]));
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . (php_ini_loaded_file() ? '-c ' . escapeshellarg((string) php_ini_loaded_file()) . ' ' : '') . escapeshellarg($dir . '/run.php') . ' ' . escapeshellarg($dir . '/input.json'));
        $result = json_decode($output, true);
        $h->assertTrue(is_array($result), 'The stand-in ran: ' . $output);

        return $result;
    };
    $sent = 'https://www.site.example.test/contact/?wgl_contact=sent#wgl-contact';

    $h->run('contact form: a good message goes to the administrator only, with headers of our own', function (Harness $h) use ($run, $sent): void {
        $r = $run($h, [['post' => ['wgl_name' => "Ann\r\nBcc: all@evil.example", 'to' => 'all@evil.example', 'wgl_message' => "Don\\'t mind.\r\nBye"]]]);
        $h->assertSame(['to' => $sent], $r['answers'][0]);
        $h->assertCount(1, $r['mail']);
        [$to, $subject, $body, $headers] = $r['mail'][0];
        $h->assertSame('boss@site.example.test', $to);
        $h->assertSame('A message from the contact form on site.example.test', $subject);
        $h->assertSame(['From: Website contact form <wordpress@site.example.test>', 'Reply-To: ann@visitor.example'], $headers);
        $h->assertContains("Name: Ann Bcc: all@evil.example\n", $body);
        $h->assertContains("Don't mind.\nBye", $body);
        $h->assertNotContains('visitor.example', (string) json_encode($r['transients']), 'Nothing of the message is stored.');
        $h->assertNotContains('192.0.2.1', (string) json_encode($r['transients']), 'The address is hashed.');
        $h->assertSame(['to' => $sent], $run($h, [['e' => true]])['answers'][0], 'Whatever the signature looks like.');
    });

    $h->run('contact form: what is wrong is said at the box, what was typed stays, and nothing is sent', function (Harness $h) use ($run): void {
        $r = $run($h, [
            ['post' => ['wgl_email' => "ann@visitor.example\r\nBcc: all@evil.example", 'wgl_message' => '<script>x()</script>']],
            ['post' => ['wgl_name' => str_repeat('n', 101)]],
            ['post' => ['wgl_message' => str_repeat('m', 5001)]],
            ['post' => ['wgl_name' => ['a'], 'wgl_message' => '   ']],
        ]);
        $h->assertSame([['email'], ['name'], ['message'], ['name', 'message']], array_map(static fn (array $a): array => array_keys($a['errors']), $r['answers']));
        $h->assertSame([], $r['mail']);
        $h->assertContains('aria-invalid="true"', $r['pages'][0]);
        $h->assertContains('&lt;script&gt;x()&lt;/script&gt;</textarea>', $r['pages'][0]);
        $h->assertNotContains('<script>', $r['pages'][0]);
        $h->assertContains('theme.css', $r['pages'][0], 'With the theme\'s styles.');
        $h->assertContains('body{font-family:theirs}', $r['pages'][0]);
        $h->assertContains('<html lang="en-GB">', $r['pages'][0]);
        $h->assertNotContains('ADMIN-HOOKS', $r['pages'][0]);
        $h->assertNotContains('has been sent', $r['pages'][0]);
    });

    $h->run('contact form: the trap and the clock send nothing, and only a GET-free POST is read', function (Harness $h) use ($run, $sent): void {
        $r = $run($h, [
            ['post' => ['wgl_leave' => 'https://spam.example']],
            ['age' => 0],
            ['post' => ['wgl_stamp' => '1.made-up']],
            ['method' => 'GET'],
        ]);
        $h->assertSame(['to' => $sent], $r['answers'][0], 'The trap answers as a sent message does.');
        $h->assertContains('not sent', $r['answers'][1]['notice']);
        $h->assertContains('not sent', $r['answers'][2]['notice']);
        $h->assertSame(['to' => 'https://www.site.example.test/'], $r['answers'][3]);
        $h->assertSame([], $r['mail']);
    });

    $h->run('contact form: the way back is a page of this site, whatever it was asked', function (Harness $h) use ($run): void {
        $backs = ['https://evil.example/x', '//evil.example/x', 'https://allowed.example.test/x', 'https://www.site.example.test@evil.example/', '/relative', 'javascript:alert(1)',
            "https://www.site.example.test/a\r\nSet-Cookie: x=1", 'https://www.site.example.test/?p=4&wgl_contact=sent#top', 'https://evil.example@www.site.example.test/'];
        $r = $run($h, array_map(static fn (string $back, int $i): array => ['post' => ['wgl_back' => $back], 'address' => '192.0.2.' . $i], $backs, array_keys($backs)));
        $home = 'https://www.site.example.test/?wgl_contact=sent#wgl-contact';
        $h->assertSame([$home, $home, $home, $home, $home, $home, $home, 'https://www.site.example.test/?p=4&wgl_contact=sent#wgl-contact', $home], array_column($r['answers'], 'to'));
    });

    $h->run('contact form: five an hour from one address, sixty a day in all, and a failed send is said', function (Harness $h) use ($run, $sent): void {
        $r = $run($h, array_merge(array_fill(0, 6, []), [['address' => '192.0.2.2']]));
        $h->assertCount(6, $r['mail']);
        $h->assertContains('too many', $r['answers'][5]['notice']);
        $h->assertSame(['to' => $sent], $r['answers'][6], 'Another address still may.');

        $r = $run($h, [[]], ['transients' => ['wgl_contact_all' => array_fill(0, 60, time() - 7200)]]);
        $h->assertSame([], $r['mail']);
        $h->assertContains('too many', $r['answers'][0]['notice']);

        $r = $run($h, [[]], ['transients' => ['wgl_contact_all' => array_fill(0, 60, time() - 90000)]]);
        $h->assertCount(1, $r['mail'], 'Yesterday does not count.');

        $r = $run($h, [[]], ['mails' => false]);
        $h->assertContains('could not be sent', $r['answers'][0]['notice']);
        $h->assertNotContains('has been sent', $r['pages'][0]);
    });

    $h->run('contact form: its lock is made where WordPress can write, so a closed temp folder does not stop it', function (Harness $h) use ($run): void {
        $r = $run($h, [[]]);
        $h->assertCount(1, $r['mail']);
        $h->assertSame(1, $r['locks']);
    });

    $h->run('contact form: one sender with many IPv6 addresses is one sender', function (Harness $h) use ($run): void {
        $from = static fn (string $address): array => ['server' => ['REMOTE_ADDR' => $address]];
        $same = array_map(static fn (int $i): array => $from('2a02:8010:1:2::' . dechex($i)), range(1, 6));
        // IPv4 written as IPv6 is still counted one address at a time, not all of IPv4 as one.
        $r = $run($h, array_merge($same, [$from('2a02:8010:1:3::1')], array_fill(0, 5, $from('::ffff:203.0.113.5')), [$from('203.0.113.5'), $from('::ffff:203.0.113.6')]));
        $h->assertContains('too many', $r['answers'][5]['notice'] ?? '');
        $h->assertTrue(isset($r['answers'][6]['to']), 'The next /64 may.');
        $h->assertContains('too many', $r['answers'][12]['notice'] ?? '');
        $h->assertTrue(isset($r['answers'][13]['to']), 'Another IPv4 address may.');
    });

    $h->run('contact form: where every visitor seems to share one address, only the whole site is counted', function (Harness $h) use ($run): void {
        foreach (
            [
            'a proxy on this server' => ['REMOTE_ADDR' => '127.0.0.1'],
            'a proxy on the private network' => ['REMOTE_ADDR' => '10.1.2.3'],
            'a private IPv6 address' => ['REMOTE_ADDR' => 'fd00::7'],
            'a proxy the site has not resolved' => ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.4'],
            'Cloudflare before another proxy, not resolved' => ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.4, 203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.4'],
            'Cloudflare not resolved' => ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.4'],
            ] as $what => $server
        ) {
            $r = $run($h, array_fill(0, 21, ['server' => $server]));
            $h->assertCount(20, $r['mail'], $what . ': twenty an hour for the whole site.');
            $h->assertContains('too many', $r['answers'][20]['notice'] ?? '', $what);
        }

        // Resolved: the visitor's own address is the one the header names, so five each.
        $r = $run($h, array_fill(0, 6, ['server' => ['REMOTE_ADDR' => '198.51.100.4', 'HTTP_X_FORWARDED_FOR' => '198.51.100.4, 203.0.113.9']]));
        $h->assertCount(5, $r['mail']);

        // The day's total holds either way.
        $r = $run($h, [['server' => ['REMOTE_ADDR' => '127.0.0.1']]], ['transients' => ['wgl_contact_all' => array_fill(0, 60, time() - 7200)]]);
        $h->assertSame([], $r['mail']);
    });

    $h->run('contact form: a site that never showed the form sends nothing through the address', function (Harness $h) use ($run): void {
        $r = $run($h, [[]], ['fresh' => true]);
        $h->assertSame(['to' => 'https://www.site.example.test/'], $r['answers'][0]);
        $h->assertSame([], $r['mail']);
        $h->assertSame(1, $r['shown'], 'From the first time a page shows the form, it sends.');
        $h->assertContains('wgl_contact=sent', $r['after']['to']);
        $h->assertSame(1, $r['after_mail']);
    });

    $h->run('contact form: the shortcode prints labelled boxes, and thanks only after sending', function (Harness $h) use ($run): void {
        $r = $run($h, []);
        $h->assertSame(['wgl_contact_form'], $r['shortcodes']);

        foreach (
            ['for="wgl-name"', 'for="wgl-email"', 'for="wgl-message"', 'type="email"', 'value="wgl_contact"', 'action="https://www.site.example.test/wp-admin/admin-post.php"',
            'name="wgl_back" value="https://www.site.example.test/contact/"', 'tabindex="-1"', 'Send message</button>',
            // The boxes stay inside the page's column, and any rule of the theme still wins.
            ':where(.wgl-contact input,.wgl-contact textarea){box-sizing:border-box;width:100%;'] as $part
        ) {
            $h->assertContains($part, $r['form']);
        }

        $h->assertNotContains('nonce', $r['form'], 'Pages are cached.');
        $h->assertContains('Thank you', $run($h, [], ['get' => ['wgl_contact' => 'sent']])['form']);
    });

    $h->run('contact form: the words a person reads say which form comes, as its title is written', function (Harness $h): void {
        // Needs Node. The word view is a script of the browser; there is nothing to run it in without.
        if (!str_starts_with(trim((string) @shell_exec('node --version 2>&1')), 'v')) {
            return;
        }

        $dir = $h->tempDir('wgl-words');
        file_put_contents($dir . '/t.js', 'global.window = {}; require(process.argv[2]);'
            . 'var seen = function (l) { return l.replace(/<[^>]*>/g, " "); };'
            . 'process.stdout.write(JSON.stringify([\'[contact-form-7 id="1" title=""]\', \'[contact-form-7 id="3" title="Rooms <b>and</b> <img src=x> tables"]\']'
            . '.map(function (l) { return window.WebgenticWords.newWords([{ path: "p.html", label: "Contact", unified: "+" + l + "\n" }], seen)[0].words; })));');
        $out = (string) shell_exec('node ' . escapeshellarg($dir . '/t.js') . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/public/assets/words.js'));
        $h->assertSame([['A contact form comes here'], ['A contact form comes here (Rooms <b>and</b> <img src=x> tables)']], json_decode($out, true));

        // The Words tab of a change reads it line by line, with the drawer's own function.
        $app = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js'));
        $start = (int) strpos($app, '    function visibleWords(');
        file_put_contents($dir . '/l.js', 'global.window = {}; require(process.argv[2]);' . substr($app, $start, (int) strpos($app, "\n    }\n", $start) + 7 - $start)
            . 'process.stdout.write(JSON.stringify([\'[wgl_contact_form]\', \'  [contact-form-7 id="12" title="Rooms"]\', \'[gallery ids="1"]\']'
            . '.map(function (l) { return visibleWords(l, { label: "Contact" }); })));');
        $out = (string) shell_exec('node ' . escapeshellarg($dir . '/l.js') . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/public/assets/words.js'));
        $h->assertSame(['A contact form comes here', 'A contact form comes here (Rooms)', ''], json_decode($out, true));
    });

    $h->run('contact form: the list of forms names those of running plugins and our own, ids and titles only', function (Harness $h) use ($run): void {
        $posts = ['wpcf7_contact_form' => [['ID' => 12, 'post_title' => 'Contact form 1', 'post_content' => 'secret@x.example']], 'wpforms' => [['ID' => 9, 'post_title' => 'Not running']]];
        $r = $run($h, [], ['posts' => $posts, 'defines' => ['WPCF7_VERSION']]);
        $h->assertSame([200, ['ok' => true, 'forms' => [
            ['kind' => 'contact-form-7', 'id' => 12, 'title' => 'Contact form 1'],
            ['kind' => 'ninja_form', 'id' => 4, 'title' => 'Bookings'],
            ['kind' => 'wgl_contact_form', 'id' => 0, 'title' => ''],
        ]]], $r['forms']);
        $h->assertSame(['SELECT id, title FROM wp_nf3_forms ORDER BY id LIMIT 20'], $r['asked']);
    });
};
