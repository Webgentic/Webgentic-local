<?php

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeInvocation;
use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Tests\Harness;

/**
 * What a turn may do: the tool lists, the permission rules, the hook binding and the child's
 * environment. Each list here is meant to stay short, so growing one is a deliberate act with
 * a test change attached.
 */

return static function (Harness $h): void {
    $patterns = DenyList::patterns();

    $make = static fn (string $phase): Sandbox => new Sandbox(
        $phase,
        '/srv/site',
        $phase === Sandbox::PHASE_EDIT ? '/var/lib/webgentic-local-stage/7' : null,
        ['/var/lib/webgentic-local', '/opt/webgentic-local'],
        ['/srv/site/wp-content/themes'],
        $patterns['no_read'],
        $patterns['no_write']
    );

    $h->run('the planning phase reads and searches, and nothing else', function (Harness $h) use ($make): void {
        $sandbox = $make(Sandbox::PHASE_PLAN);

        $h->assertSame(['Read', 'Glob', 'Grep'], $sandbox->tools());
        $h->assertSame('dontAsk', $sandbox->permissionMode());
        $h->assertSame([], $sandbox->addDirs());
        $h->assertSame('/srv/site', $sandbox->workDir());

        foreach (['Edit', 'Write', 'Bash'] as $tool) {
            $h->assertTrue(in_array($tool, $sandbox->disallowedTools(), true), $tool . ' must be named as never allowed.');
        }
    });

    $h->run('the editing phase adds Edit and Write, works in the staging copy, and reads the site', function (Harness $h) use ($make): void {
        $sandbox = $make(Sandbox::PHASE_EDIT);

        $h->assertSame(['Read', 'Glob', 'Grep', 'Edit', 'Write'], $sandbox->tools());
        $h->assertSame('acceptEdits', $sandbox->permissionMode());
        $h->assertSame('/var/lib/webgentic-local-stage/7', $sandbox->workDir());
        $h->assertSame(['/srv/site'], $sandbox->addDirs());
    });

    $h->run('no shell, no web access, no sub-agents and no tool loader in either phase', function (Harness $h) use ($make): void {
        foreach ([Sandbox::PHASE_PLAN, Sandbox::PHASE_EDIT] as $phase) {
            $sandbox = $make($phase);

            foreach (['Bash', 'PowerShell', 'WebFetch', 'WebSearch', 'Task', 'Agent', 'ToolSearch', 'Skill', 'NotebookEdit', 'SendMessage', 'CronCreate'] as $tool) {
                $h->assertFalse(in_array($tool, $sandbox->tools(), true), $tool . ' must not be available in ' . $phase . '.');
                $h->assertTrue(in_array($tool, $sandbox->disallowedTools(), true), $tool . ' must be disallowed in ' . $phase . '.');
            }
        }
    });

    $h->run('an editing turn without a staging directory is refused', function (Harness $h): void {
        $h->assertThrows(static fn () => new Sandbox(Sandbox::PHASE_EDIT, '/srv/site', null, [], []), 'staging directory');
        $h->assertThrows(static fn () => new Sandbox('anything', '/srv/site', null, [], []), 'Unknown turn phase');
    });

    $h->run('deny rules use the CLI\'s absolute form and cover the install, the live site and secrets', function (Harness $h) use ($make): void {
        $deny = $make(Sandbox::PHASE_EDIT)->settings('/tmp/rules.json')['permissions']['deny'];

        $h->assertTrue(in_array('Read(//var/lib/webgentic-local/**)', $deny, true), 'The data directory is unreadable.');
        $h->assertTrue(in_array('Edit(//opt/webgentic-local/**)', $deny, true), 'The install itself is not editable.');
        $h->assertTrue(in_array('Edit(//srv/site/**)', $deny, true), 'The live site is never edited by a turn.');
        $h->assertTrue(in_array('Read(//srv/site/**/wp-config.php)', $deny, true), 'Database credentials are unreadable.');
        $h->assertTrue(in_array('Read(~/.claude/**)', $deny, true), 'The CLI\'s own credential directory is unreadable.');

        foreach ($deny as $rule) {
            $h->assertFalse(str_starts_with($rule, 'Write('), 'The CLI rejects Write(...) rules; Edit(...) covers writes.');
            $h->assertFalse(preg_match('#^(Read|Edit)\(/[^/~]#', $rule) === 1, 'A single leading slash is relative to the settings file: ' . $rule);
        }
    });

    $h->run('the hook runs for every tool, not a named list', function (Harness $h) use ($make): void {
        $hooks = $make(Sandbox::PHASE_PLAN)->settings('/tmp/rules.json')['hooks']['PreToolUse'];

        $h->assertCount(1, $hooks);
        $h->assertSame('*', $hooks[0]['matcher']);
        $h->assertContains('wgl-guard', $hooks[0]['hooks'][0]['command']);
    });

    $h->run('the rules file names the phase, the roots and the allow-list', function (Harness $h) use ($make): void {
        $rules = $make(Sandbox::PHASE_EDIT)->rules();

        $h->assertSame('edit', $rules['phase']);
        $h->assertSame('/srv/site', $rules['app_root']);
        $h->assertSame('/var/lib/webgentic-local-stage/7', $rules['stage_dir']);
        $h->assertSame(['/srv/site/wp-content/themes'], $rules['content_paths']);
        $h->assertSame(['Read', 'Glob', 'Grep', 'Edit', 'Write'], $rules['tools']);
    });

    $h->run('each turn gets fresh private files, and an existing directory is never reused', function (Harness $h) use ($make): void {
        $dir = $h->tempDir('agent') . '/turn-1';
        $files = $make(Sandbox::PHASE_PLAN)->writeFiles($dir);

        foreach (['settings', 'mcp', 'rules'] as $name) {
            $h->assertTrue(is_file($files[$name]), $name . ' must be written.');
        }

        $h->assertThrows(static fn () => $make(Sandbox::PHASE_PLAN)->writeFiles($dir), 'already exists');

        Sandbox::removeFiles($dir);
        $h->assertFalse(is_dir($dir));
    });

    $h->run('the MCP config is empty', function (Harness $h) use ($make): void {
        $h->assertSame('{"mcpServers":{}}', json_encode($make(Sandbox::PHASE_EDIT)->emptyMcpConfig()));
    });

    $h->run('every list option is one argv word and the prompt never appears on the argv', function (Harness $h) use ($make): void {
        $argv = (new ClaudeInvocation('claude', $make(Sandbox::PHASE_EDIT), '/s', '/m'))->argv();

        foreach (['--tools', '--disallowedTools', '--mcp-config', '--add-dir'] as $flag) {
            $at = array_search($flag, $argv, true);
            $h->assertTrue($at !== false, $flag . ' must be present.');
            $next = $argv[$at + 1] ?? '';
            $h->assertFalse(str_starts_with($next, '--'), $flag . ' must be followed by its value.');
        }

        $h->assertSame('--disallowedTools', $argv[count($argv) - 2], 'The disallowed list is last.');
        $h->assertFalse(in_array('-p', $argv, true));
    });

    $h->run('resume is passed only when there is a session', function (Harness $h) use ($make): void {
        $without = (new ClaudeInvocation('claude', $make(Sandbox::PHASE_PLAN), '/s', '/m'))->argv();
        $with = (new ClaudeInvocation('claude', $make(Sandbox::PHASE_PLAN), '/s', '/m', 'abc'))->argv();

        $h->assertFalse(in_array('--resume', $without, true));
        $h->assertSame('abc', $with[array_search('--resume', $with, true) + 1]);
    });

    $h->run('the child environment is a closed list and carries a browser token only when given', function (Harness $h) use ($make): void {
        $invocation = new ClaudeInvocation('claude', $make(Sandbox::PHASE_EDIT), '/s', '/m');
        putenv('WGL_TEST_LEAK=secret');

        $env = $invocation->env('/home/agent', '/usr/bin');
        $h->assertFalse(isset($env['WGL_TEST_LEAK']), 'Nothing is inherited that is not on the list.');
        $h->assertFalse(isset($env['CLAUDE_CODE_OAUTH_TOKEN']));
        $h->assertSame('/home/agent', $env['HOME']);
        $h->assertSame('1', $env['DO_NOT_TRACK']);

        $withToken = $invocation->env('/home/agent', '/usr/bin', 'sk-ant-oat01-example');
        $h->assertSame('sk-ant-oat01-example', $withToken['CLAUDE_CODE_OAUTH_TOKEN']);
        putenv('WGL_TEST_LEAK');
    });

    $h->run('the guard self-test asks for one refusal and one allowed call', function (Harness $h) use ($make): void {
        $cases = $make(Sandbox::PHASE_PLAN)->guardSelfTest();

        $h->assertSame([2, 0], array_column($cases, 'expect'));
    });

    $withAttachments = static fn (string $phase): Sandbox => new Sandbox(
        $phase,
        '/srv/site',
        $phase === Sandbox::PHASE_EDIT ? '/var/lib/webgentic-local-stage/7' : null,
        ['/var/lib/webgentic-local', '/opt/webgentic-local'],
        ['/srv/site/wp-content/themes'],
        $patterns['no_read'],
        $patterns['no_write'],
        '/var/lib/webgentic-local-files/c-7'
    );

    $h->run('the rules file is version 3 and names the folder of attached files, or null', function (Harness $h) use ($make, $withAttachments): void {
        $h->assertSame(4, Sandbox::VERSION, 'The shape of the rules file changed, so the version moved.');

        foreach ([Sandbox::PHASE_PLAN, Sandbox::PHASE_EDIT] as $phase) {
            $rules = $withAttachments($phase)->rules();

            $h->assertSame(4, $rules['version']);
            $h->assertSame('/var/lib/webgentic-local-files/c-7', $rules['attach_dir']);
            $h->assertNull($make($phase)->rules()['attach_dir'], 'A conversation with no files has no such folder.');
        }
    });

    $h->run('the folder of attached files is readable in both phases and added after the website', function (Harness $h) use ($make, $withAttachments): void {
        $h->assertSame(['/var/lib/webgentic-local-files/c-7'], $withAttachments(Sandbox::PHASE_PLAN)->addDirs());
        $h->assertSame(['/srv/site', '/var/lib/webgentic-local-files/c-7'], $withAttachments(Sandbox::PHASE_EDIT)->addDirs());
        $h->assertSame([], $make(Sandbox::PHASE_PLAN)->addDirs(), 'No attached files, no extra folder.');
        $h->assertSame(['/srv/site'], $make(Sandbox::PHASE_EDIT)->addDirs());

        // The phase's tools do not change because files are attached.
        $h->assertSame(['Read', 'Glob', 'Grep'], $withAttachments(Sandbox::PHASE_PLAN)->tools());
        $h->assertSame(['Read', 'Glob', 'Grep', 'Edit', 'Write'], $withAttachments(Sandbox::PHASE_EDIT)->tools());
    });

    $h->run('the permission rules deny every edit under the folder of attached files, in both spellings', function (Harness $h) use ($make, $withAttachments): void {
        foreach ([Sandbox::PHASE_PLAN, Sandbox::PHASE_EDIT] as $phase) {
            $deny = $withAttachments($phase)->settings('/tmp/rules.json')['permissions']['deny'];

            $h->assertTrue(in_array('Edit(//var/lib/webgentic-local-files/c-7/**)', $deny, true), $phase . ': edits are denied.');
            $h->assertFalse(in_array('Read(//var/lib/webgentic-local-files/c-7/**)', $deny, true), $phase . ': reading is not denied.');

            foreach ($deny as $rule) {
                $h->assertFalse(str_starts_with($rule, 'Write('), 'The CLI rejects Write(...) rules.');
            }

            $without = $make($phase)->settings('/tmp/rules.json')['permissions']['deny'];
            $h->assertSame([], array_values(array_filter($without, static fn (string $rule): bool => str_contains($rule, 'webgentic-local-files'))));
        }

        // On Windows (development only) the rule is written in both spellings of the path.
        $windows = new Sandbox(Sandbox::PHASE_PLAN, 'C:/site', null, [], [], [], [], 'C:/files/c-7');
        $deny = $windows->settings('/tmp/rules.json')['permissions']['deny'];

        $h->assertTrue(in_array('Edit(//C:/files/c-7/**)', $deny, true));
        $h->assertTrue(in_array('Edit(//c/files/c-7/**)', $deny, true));
    });

    $h->run('a turn with attached files starts the CLI with that folder as a readable directory, one flag', function (Harness $h) use ($withAttachments): void {
        $argv = (new ClaudeInvocation('claude', $withAttachments(Sandbox::PHASE_EDIT), '/s', '/m'))->argv();
        $dirs = [];

        foreach ($argv as $i => $word) {
            if ($word === '--add-dir') {
                $dirs[] = $argv[$i + 1];
            }
        }

        $h->assertSame(['/srv/site', '/var/lib/webgentic-local-files/c-7'], $dirs);
        $h->assertSame('--disallowedTools', $argv[count($argv) - 2], 'The disallowed list is still last.');
    });
    // A real run of the guard on a small site: what it answers one tool call.
    $guard = static function (Harness $h, string $tool, array $input) use ($patterns): int {
        $base = str_replace('\\', '/', (string) realpath($h->tempDir('guard')));
        $h->writeFile($base . '/site/index.php', "<?php\n");
        $s = new Sandbox(Sandbox::PHASE_PLAN, $base . '/site', null, [$base . '/data'], [$base . '/site'], $patterns['no_read'], $patterns['no_write']);
        $files = $s->writeFiles($h->tempDir('turn') . '/t');
        $process = proc_open($s->hookCommand($files['rules']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $s->workDir());
        fwrite($pipes[0], json_encode(['tool_name' => $tool, 'tool_input' => $input, 'cwd' => $s->workDir()]) . "\n");
        fclose($pipes[0]);
        stream_get_contents($pipes[2]);

        return proc_close($process);
    };

    $h->run('the permission rules refuse the denied folders inside the site and the working copy', function (Harness $h) use ($make): void {
        $deny = $make(Sandbox::PHASE_EDIT)->settings('/tmp/rules.json')['permissions']['deny'];

        foreach (['.git', '.ssh', '.aws', '.gnupg', '.config', '.docker', '.claude'] as $folder) {
            foreach (['//srv/site', '//var/lib/webgentic-local-stage/7'] as $root) {
                $h->assertTrue(in_array('Read(' . $root . '/**/' . $folder . '/**)', $deny, true), $root . ' ' . $folder);
                $h->assertTrue(in_array('Edit(' . $root . '/**/' . $folder . '/**)', $deny, true), $root . ' ' . $folder);
            }
        }
    });

    $h->run('a search that names a secret file or a denied folder is refused', function (Harness $h) use ($guard): void {
        foreach (
            [
            ['Glob', ['pattern' => '**/wp-config.php']], ['Glob', ['pattern' => '.ssh/*']], ['Glob', ['pattern' => '**/.env*']],
            ['Glob', ['pattern' => '{index,wp-config}.php']], ['Glob', ['pattern' => 'a/{b,.aws}/**']], ['Glob', ['pattern' => '{/etc,x}/*']],
            // Braces can put ".." together out of single dots.
            ['Glob', ['pattern' => '.{.}/secret']], ['Glob', ['pattern' => '.{.,x}/secret']], ['Grep', ['pattern' => 'x', 'glob' => 'a/.{.}/b']],
            ['Grep', ['pattern' => 'password', 'glob' => 'wp-config.php']], ['Grep', ['pattern' => 'KEY', 'glob' => '*.pem']],
            ['Grep', ['pattern' => 'x', 'glob' => '*.txt,.env']], ['Grep', ['pattern' => 'x', 'glob' => '*.txt .docker/**']],
            ['Grep', ['pattern' => 'x', 'path' => '.ssh']], ['Grep', ['pattern' => 'x', 'path' => 'wp-config.php']],
            ] as [$tool, $input]
        ) {
            $h->assertSame(2, $guard($h, $tool, $input), $tool . ' ' . json_encode($input));
        }

        foreach (
            [
            ['Glob', ['pattern' => '**/*.php']], ['Glob', ['pattern' => 'wp-content/**/*.{css,js}']],
            // What is searched for is words, not a file name; "!" leaves files out.
            ['Grep', ['pattern' => 'wp-config.php']], ['Grep', ['pattern' => '~ .nav', 'glob' => '*.css']],
            ['Grep', ['pattern' => 'x', 'glob' => '!**/node_modules/**']],
            ] as [$tool, $input]
        ) {
            $h->assertSame(0, $guard($h, $tool, $input), $tool . ' ' . json_encode($input));
        }
    });

    $h->run('a path or file pattern that starts with ~ is refused', function (Harness $h) use ($guard): void {
        foreach (
            [
            ['Read', ['file_path' => '~/../claude-token/token.json']], ['Read', ['file_path' => '~']],
            ['Glob', ['pattern' => '~/x/*']], ['Glob', ['pattern' => '*', 'path' => '~']], ['Glob', ['pattern' => '{a,~}/*']],
            ['Grep', ['pattern' => 'x', 'path' => '~root/..']], ['Grep', ['pattern' => 'x', 'glob' => '~/*.json']],
            ['Read', ['file_path' => ' ~/.ssh/id_rsa']], ['Glob', ['pattern' => "\t~/x"]], ['Grep', ['pattern' => 'x', 'path' => "\n~"]],
            ] as [$tool, $input]
        ) {
            $h->assertSame(2, $guard($h, $tool, $input), $tool . ' ' . json_encode($input));
        }
    });

    $h->run('an editing turn may open and write the copy of a category\'s name, and no other thing of a term', function (Harness $h) use ($patterns): void {
        $base = str_replace('\\', '/', (string) realpath($h->tempDir('guard')));
        $h->writeFile($base . '/site/index.php', "<?php\n");
        $h->writeFile($base . '/stage/.wgl/pages/product_cat-3-name.txt', "Misc\n");
        $s = new Sandbox(Sandbox::PHASE_EDIT, $base . '/site', $base . '/stage', [$base . '/data'], [$base . '/site'], $patterns['no_read'], $patterns['no_write']);
        $files = $s->writeFiles($h->tempDir('turn') . '/t');
        $ask = static function (string $tool, string $name) use ($s, $files, $base): int {
            $process = proc_open($s->hookCommand($files['rules']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $s->workDir());
            fwrite($pipes[0], json_encode(['tool_name' => $tool, 'tool_input' => ['file_path' => $base . '/stage/.wgl/pages/' . $name], 'cwd' => $s->workDir()]) . "\n");
            fclose($pipes[0]);
            stream_get_contents($pipes[2]);

            return proc_close($process);
        };

        foreach (['product_cat-3-name.txt', 'category-9-name.txt'] as $name) {
            $h->assertSame([0, 0], [$ask('Read', $name), $ask('Write', $name)], $name);
        }

        foreach (['product_cat-3.html', 'product_cat-3-title.txt', 'category-0-name.txt', 'post_tag-3-name.txt', 'product_cat-3-name.txt.php'] as $name) {
            $h->assertSame(2, $ask('Write', $name), $name);
        }
    });

    $h->run('an editing turn may open and write the copy of a menu, and nothing else of one', function (Harness $h) use ($patterns): void {
        $base = str_replace('\\', '/', (string) realpath($h->tempDir('guard')));
        $h->writeFile($base . '/site/index.php', "<?php\n");
        $h->writeFile($base . '/stage/.wgl/pages/wp_navigation-9.html', "<!-- wp:page-list /-->\n");
        $s = new Sandbox(Sandbox::PHASE_EDIT, $base . '/site', $base . '/stage', [$base . '/data'], [$base . '/site'], $patterns['no_read'], $patterns['no_write']);
        $files = $s->writeFiles($h->tempDir('turn') . '/t');
        $ask = static function (string $tool, string $name) use ($s, $files, $base): int {
            $process = proc_open($s->hookCommand($files['rules']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $s->workDir());
            fwrite($pipes[0], json_encode(['tool_name' => $tool, 'tool_input' => ['file_path' => $base . '/stage/.wgl/pages/' . $name], 'cwd' => $s->workDir()]) . "\n");
            fclose($pipes[0]);
            stream_get_contents($pipes[2]);

            return proc_close($process);
        };

        $h->assertSame([0, 0], [$ask('Read', 'wp_navigation-9.html'), $ask('Write', 'wp_navigation-9.html')]);

        foreach (['wp_navigation-9-title.txt', 'wp_navigation-0.html', 'wp_template-9.html', 'wp_navigation-9.html.php'] as $name) {
            $h->assertSame(2, $ask('Write', $name), $name);
        }
    });
};
