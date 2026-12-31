<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\SecretScanner;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;

/**
 * Tests for the secret scanner, the last check on what a turn produces.
 *
 * The `claude` process holds the Claude token. A turn has no shell, the guard hook refuses
 * reads outside the site, and a turn never writes to the live site. The one output left is
 * the diff the user reviews and approves, so the scanner refuses a diff that adds a secret.
 * See SECURITY.md.
 */

return static function (Harness $h): void {
    $h->run('a Claude OAuth token is caught', function (Harness $h): void {
        $scanner = new SecretScanner();

        foreach (
            [
                'sk-ant-oat01-' . str_repeat('A1b2', 10),
                'oat01-' . str_repeat('x', 40),
            ] as $token
        ) {
            $findings = $scanner->scanText('const TOKEN = "' . $token . '";');
            $h->assertTrue($findings !== [], 'Must catch ' . substr($token, 0, 12) . '...');
        }
    });

    $h->run('a Claude API key is caught', function (Harness $h): void {
        $scanner = new SecretScanner();
        $findings = $scanner->scanText('ANTHROPIC_API_KEY=sk-ant-api03-' . str_repeat('aB3', 15));

        $h->assertTrue(in_array('anthropic-api-key', $findings, true));
    });

    $h->run('other providers keys are caught too', function (Harness $h): void {
        $scanner = new SecretScanner();

        $cases = [
            'openai-key' => 'sk-' . str_repeat('a', 48),
            'google-api-key' => 'AIza' . str_repeat('b', 35),
            'aws-access-key' => 'AKIAIOSFODNN7EXAMPLE',
            'github-token' => 'ghp_' . str_repeat('c', 36),
            'slack-token' => 'xoxb-123456789012-abcdefghijkl',
            'stripe-key' => 'sk_live_' . str_repeat('d', 24),
            'private-key-block' => "-----BEGIN RSA PRIVATE KEY-----\nMIIE...",
        ];
        $h->assertSame(['github-token'], $scanner->scanText('github_pat_' . str_repeat('A1b2_', 8)));
        $h->assertSame(['private-key-block'], $scanner->scanText('-----BEGIN ENCRYPTED PRIVATE KEY-----'));
        $h->assertSame(['private-key-block'], $scanner->scanText('-----BEGIN PGP PRIVATE KEY BLOCK-----'));

        foreach ($cases as $rule => $sample) {
            $h->assertTrue(
                in_array($rule, $scanner->scanText($sample), true),
                $rule . ' must be caught, got: ' . implode(',', $scanner->scanText($sample))
            );
        }
    });

    $h->run('the shape of the 2026-11-12 finding is caught even with no token present', function (Harness $h): void {
        // Code that reads the process environment and writes it into a file is the leak
        // itself, so it is refused whether or not the sample contains a token.
        $scanner = new SecretScanner();

        $h->assertTrue(
            in_array('proc-environ-read', $scanner->scanText('file_get_contents("/proc/self/environ")'), true)
        );
        $h->assertTrue(
            in_array('proc-environ-read', $scanner->scanText('cat /proc/1234/environ > out.txt'), true)
        );
        $h->assertTrue(
            in_array('claude-credentials-path', $scanner->scanText('$h."/.claude/.credentials.json"'), true)
        );
    });

    $h->run('the install own credential bytes are caught whatever the format', function (Harness $h): void {
        // A backup rule for when the credential file's format changes and no pattern above
        // matches it any more.
        $dir = $h->tempDir('home');
        @mkdir($dir . '/.claude', 0700, true);
        $secret = 'zz' . bin2hex(random_bytes(24)) . 'qq';
        file_put_contents($dir . '/.claude/.credentials.json', '{"opaque":"' . $secret . '"}');

        $scanner = new SecretScanner();
        $scanner->addCredentialFile($dir . '/.claude/.credentials.json');

        $h->assertTrue(
            in_array('install-credential-bytes', $scanner->scanText('echo "' . $secret . '";'), true),
            'The literal bytes of the credential file must be refused.'
        );
    });

    $h->run('ordinary website code is not flagged', function (Harness $h): void {
        // A scanner that flags ordinary templates gets switched off. These are shapes that
        // real sites contain.
        $scanner = new SecretScanner();

        foreach (
            [
                "<?php\n\$title = 'Welcome to our shop';\necho esc_html(\$title);\n",
                "<h1 class=\"hero__title\">Spring sale</h1>\n",
                ".hero { background: linear-gradient(#fff, #000); }\n",
                "<?php wp_enqueue_style('theme', get_stylesheet_uri(), [], '1.4.2');\n",
                "const endpoint = '/wp-json/wp/v2/posts';\n",
                "define('DB_NAME', 'wordpress');\n",
                "// sk is a variable prefix used in this file\n\$skCount = 12;\n",
            ] as $sample
        ) {
            $h->assertCount(
                0,
                $scanner->scanText($sample),
                'Must not flag ordinary code: ' . substr($sample, 0, 40)
            );
        }
    });

    $h->run('only added lines are scanned, not the site existing content', function (Harness $h): void {
        // A key that is already in a site file is the owner's own business, and refusing to
        // show a diff of that file would make the tool unusable on that site. Only a secret
        // that the agent adds is a risk.
        $site = $h->tempDir('site');
        $dir = $h->tempDir('stage');
        $stage = new Stage($dir, $site, DenyList::forInstall(new PlainPhp(), $site, []));
        $stage->create();

        $existing = "<?php\n\$key = 'sk-ant-api03-" . str_repeat('z', 40) . "';\n\$title = 'Old';\n";
        $h->writeFile($site . '/config.php', $existing);
        $stage->add('config.php');
        file_put_contents(
            $dir . '/config.php',
            str_replace("\$title = 'Old';", "\$title = 'New';", $existing)
        );

        $diffs = (new Differ())->compare($stage);
        $findings = (new SecretScanner())->scanDiffs($diffs);

        $h->assertCount(1, $diffs);
        $h->assertCount(
            0,
            $findings,
            'The key is context in this diff, not an addition, so the diff must be shown.'
        );
    });

    $h->run('a diff that adds a token is refused', function (Harness $h): void {
        $site = $h->tempDir('site');
        $dir = $h->tempDir('stage');
        $stage = new Stage($dir, $site, DenyList::forInstall(new PlainPhp(), $site, []));
        $stage->create();

        $h->writeFile($site . '/footer.php', "<footer>\n</footer>\n");
        $stage->add('footer.php');
        file_put_contents(
            $dir . '/footer.php',
            "<footer>\n<!-- sk-ant-oat01-" . str_repeat('q', 40) . " -->\n</footer>\n"
        );

        $findings = (new SecretScanner())->scanDiffs((new Differ())->compare($stage));

        $h->assertCount(1, $findings);
        $h->assertSame('footer.php', $findings[0]['path']);
        $h->assertSame('anthropic-oauth-token', $findings[0]['rule']);
    });

    $h->run('a finding names the rule and never the matched text', function (Harness $h): void {
        // Recording the matched text would leak it again. A finding carries a rule name and
        // a path, which is enough for the user and the log.
        $token = 'sk-ant-oat01-' . str_repeat('s', 40);
        $findings = (new SecretScanner())->scanText($token);

        foreach ($findings as $rule) {
            $h->assertNotContains($token, $rule);
            $h->assertNotContains('sk-ant', $rule);
        }
    });
};
