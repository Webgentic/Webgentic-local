<?php

declare(strict_types=1);

use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Agent\TurnRunner;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Support\Json;
use Webgentic\Local\Tests\Harness;

/**
 * The guard on a server the installer set up. The install's own folders are called
 * webgentic-local-..., a name the deny-list protects, so the names here come from the installer.
 */

return static function (Harness $h): void {
    /** @return array{site: string, data: string, stage: string, files: string} */
    $layout = static function (Harness $h, string $instance, string $siteFolder = 'www'): array {
        $base = str_replace('\\', '/', (string) realpath($h->tempDir('box')));
        $site = $base . '/' . $siteFolder;
        $h->writeFile($site . '/index.php', "<?php echo 'hello';\n");
        $config = Installer::buildConfig([
            'doc_root' => $site, 'cms' => 'plainphp', 'instance' => $instance,
            'data_dir' => $base . Installer::names($instance)['data_dir'],
        ])['config'];
        $paths = ['site' => $site, 'data' => (string) $config['data_dir'],
            'stage' => $config['stage_root'] . '/12', 'files' => $config['files_root'] . '/c-18'];
        $h->writeFile($paths['data'] . '/webgentic.txt', 'private');
        $h->writeFile($paths['files'] . '/pages/page-5.html', '<p>Hello</p>');
        $h->writeFile($paths['stage'] . '/index.php', "<?php echo 'hello';\n");

        return $paths;
    };

    $sandbox = static fn (array $p, string $phase): Sandbox => new Sandbox(
        $phase,
        $p['site'],
        $phase === Sandbox::PHASE_EDIT ? $p['stage'] : null,
        [$p['data']],
        [$p['site']],
        DenyList::patterns()['no_read'],
        DenyList::patterns()['no_write'],
        $p['files']
    );

    $ask = static function (Harness $h, Sandbox $s, string $tool, string $path): int {
        $files = $s->writeFiles($h->tempDir('turn') . '/t');
        $process = proc_open($s->hookCommand($files['rules']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $s->workDir());
        fwrite($pipes[0], Json::encode(['tool_name' => $tool, 'tool_input' => ['file_path' => $path], 'cwd' => $s->workDir()]) . "\n");
        fclose($pipes[0]);
        stream_get_contents($pipes[2]);

        return proc_close($process);
    };

    foreach (['', 'wp'] as $instance) {
        $h->run('the guard lets a turn start on an installed server, instance "' . $instance . '"', function (Harness $h) use ($layout, $sandbox, $instance): void {
            $p = $layout($h, $instance);

            foreach ([Sandbox::PHASE_PLAN, Sandbox::PHASE_EDIT] as $phase) {
                $s = $sandbox($p, $phase);
                $files = $s->writeFiles($h->tempDir('turn') . '/t');
                $h->assertNull(TurnRunner::checkGuard($s->hookCommand($files['rules']), $s->guardSelfTest(), $s->workDir()));
            }
        });

        $h->run('page copies are readable and secrets stay refused, instance "' . $instance . '"', function (Harness $h) use ($layout, $sandbox, $ask, $instance): void {
            $p = $layout($h, $instance);
            $edit = $sandbox($p, Sandbox::PHASE_EDIT);
            $h->assertSame(0, $ask($h, $sandbox($p, Sandbox::PHASE_PLAN), 'Read', $p['files'] . '/pages/page-5.html'));
            $h->assertSame(0, $ask($h, $edit, 'Edit', $p['stage'] . '/index.php'));

            foreach (
                [
                $p['stage'] . '/wp-config.php', $p['stage'] . '/.git/config',
                $p['stage'] . '/wp-content/webgentic-local-key.php', $p['files'] . '/pages/.env',
                $p['data'] . '/webgentic.txt', $p['stage'] . '/../13/index.php',
                $p['files'] . '/../c-19/pages/page-5.html', $p['stage'] . '/../../webgentic-local/webgentic.txt',
                '/proc/self/environ',
                ] as $path
            ) {
                $h->assertSame(2, $ask($h, $edit, 'Read', $path), $path);
            }

            if (@symlink($p['data'], $p['stage'] . '/link')) {
                $h->assertSame(2, $ask($h, $edit, 'Read', $p['stage'] . '/link/webgentic.txt'), 'A link to the data folder.');
            }
        });
    }

    foreach (['site.old', 'webgentic-local-site'] as $folder) {
        $h->run('a website kept in a folder called ' . $folder . ' can be read and edited', function (Harness $h) use ($layout, $sandbox, $ask, $folder): void {
            $p = $layout($h, 'wp', $folder);
            $h->assertTrue(DenyList::forInstall(new PlainPhp(), $p['site'], [$p['data']])->mayWrite($p['site'] . '/index.php')->allowed);
            $h->assertSame(0, $ask($h, $sandbox($p, Sandbox::PHASE_PLAN), 'Read', $p['site'] . '/index.php'));
            $h->assertSame(0, $ask($h, $sandbox($p, Sandbox::PHASE_EDIT), 'Edit', $p['stage'] . '/index.php'));
            $h->assertSame(2, $ask($h, $sandbox($p, Sandbox::PHASE_PLAN), 'Read', $p['site'] . '/wp-config.php'));
        });
    }

    $h->run('the MCP reader is given no staging or files folder', function (Harness $h) use ($layout): void {
        $p = $layout($h, 'wp');
        $deny = DenyList::forInstall(new PlainPhp(), $p['site'], [$p['data']]);
        $h->assertFalse($deny->mayReadOverMcp($p['files'] . '/pages/page-5.html')->allowed);
        $h->assertFalse($deny->mayReadOverMcp($p['stage'] . '/index.php')->allowed);
        $h->assertTrue($deny->mayReadOverMcp($p['site'] . '/index.php')->allowed);

        $hidden = $layout($h, 'wp', '.config/site');
        $deny = DenyList::forInstall(new PlainPhp(), $hidden['site'], [$hidden['data']]);
        $h->assertFalse($deny->mayReadOverMcp($hidden['site'] . '/index.php')->allowed, 'No wider than before.');
    });

    // A refused folder NAME (.git, .config, .ssh) counts on the whole path, above a handed root
    // too: only the file PATTERNS are judged below the root.
    $h->run('a refused folder name above the website still refuses, for the AI and for an AI app', function (Harness $h) use ($layout, $sandbox, $ask): void {
        $p = $layout($h, 'wp', '.config/site');
        $deny = DenyList::forInstall(new PlainPhp(), $p['site'], [$p['data']]);
        $h->assertFalse($deny->mayWrite($p['site'] . '/index.php')->allowed);
        $h->assertFalse($deny->mayRead($p['site'] . '/index.php')->allowed);
        $h->assertFalse($deny->mayReadOverMcp($p['site'] . '/index.php')->allowed);
        $h->assertSame(2, $ask($h, $sandbox($p, Sandbox::PHASE_PLAN), 'Read', $p['site'] . '/index.php'));
    });

    // A protected pattern WITH a slash (sites/*/settings.php, app/etc/env.php) counts on the
    // whole path, so the folder a site is kept in cannot cut it in two.
    foreach (['sites/example.com' => 'settings.php', 'app' => 'etc/env.php'] as $folder => $secret) {
        $h->run('the AI cannot read ' . $secret . ' of a site kept in ' . $folder, function (Harness $h) use ($layout, $sandbox, $ask, $folder, $secret): void {
            $p = $layout($h, 'wp', $folder);
            $h->writeFile($p['site'] . '/' . $secret, "<?php\n");
            $h->assertSame(2, $ask($h, $sandbox($p, Sandbox::PHASE_PLAN), 'Read', $p['site'] . '/' . $secret));
            $h->assertSame(0, $ask($h, $sandbox($p, Sandbox::PHASE_PLAN), 'Read', $p['site'] . '/index.php'));
        });

        $h->run('the AI cannot edit ' . $secret . ' in the staging copy of a site kept in ' . $folder, function (Harness $h) use ($layout, $sandbox, $ask, $folder, $secret): void {
            $p = $layout($h, 'wp', $folder);
            $h->writeFile($p['site'] . '/' . $secret, "<?php\n");
            $edit = $sandbox($p, Sandbox::PHASE_EDIT);
            $h->assertSame(2, $ask($h, $edit, 'Edit', $p['stage'] . '/' . $secret));
            $h->assertFalse(is_file($p['stage'] . '/' . $secret), 'Nothing was copied.');
            $h->assertSame(0, $ask($h, $edit, 'Edit', $p['stage'] . '/index.php'));
        });
    }
};
