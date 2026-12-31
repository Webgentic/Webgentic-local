<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Vcs\PullHost;
use Webgentic\Local\Vcs\RemoteRepo;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A waiting change as a pull request: a real git repository on this machine takes the branch,
 * and answers in the shape of GitHub and Gitea stand in for the host.
 */
return static function (Harness $h): void {
    $git = static function (string $dir, array $argv): string {
        $process = proc_open(array_merge(['git', '-c', 'user.name=T', '-c', 'user.email=t@localhost', '-c', 'core.autocrlf=false'], $argv), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('git ' . implode(' ', $argv) . ': ' . $err);
        }

        return $out;
    };

    /** An install whose theme is in a repository on this machine, folder web/, and what the host was asked. */
    $make = static function (Harness $h, array $options = []) use ($git): array {
        $f = F::make($h, ['base_url' => 'https://agent.example.test']);
        $work = $h->tempDir('wgl-pr-work');
        $bare = $h->tempDir('wgl-pr-host');
        $h->writeFile($work . '/web/' . F::CSS, "h1 { color: navy; }\n");
        $h->writeFile($work . '/web/wp-content/themes/demo/other.css', "p { margin: 0; }\n");
        $h->writeFile($work . '/README.md', "Acme\n");
        $git($work, ['init', '-q', '--initial-branch=main']);
        $git($work, ['add', '-A']);
        $git($work, ['commit', '-qm', 'First']);
        $git($bare, ['init', '-q', '--bare', '--initial-branch=main']);
        $git($work, ['push', '-q', $bare, 'main']);
        $host = new ArrayObject(['asked' => [], 'checks' => [], 'merged' => false, 'pulls' => 0, 'down' => false]);
        $f['handler']->usePullTransport(static function (string $method, string $url, ?string $body, array $headers) use ($host, $git, $bare): array {
            $host['asked'] = array_merge($host['asked'], [[$method, $url, json_decode((string) $body, true), $headers]]);

            if ($host['down']) {
                return ['status' => 0, 'body' => ''];
            }

            $sha = $host['pulls'] ? trim($git($bare, ['for-each-ref', '--format=%(objectname)', 'refs/heads/webgentic'])) : '';
            $answer = match (true) {
                $method === 'POST' && $host['pulls'] > 0 => [422, ['message' => 'A pull request already exists']],
                $method === 'POST' => [201, ['number' => 7, 'html_url' => 'https://git.example.test/acme/site/pull/7', 'head' => ['ref' => json_decode((string) $body, true)['head']]]],
                str_contains($url, '/pulls?') => [200, [['number' => 7, 'html_url' => 'https://git.example.test/acme/site/pull/7', 'head' => ['ref' => trim($git($bare, ['for-each-ref', '--format=%(refname:lstrip=2)', 'refs/heads/webgentic']))]]]],
                str_ends_with($url, '/pulls/7') => [200, ['state' => $host['merged'] ? 'closed' : 'open', 'merged' => $host['merged'], 'head' => ['sha' => $sha]]],
                str_ends_with($url, '/check-runs') => [404, []],
                str_ends_with($url, '/status') => [200, ['state' => 'x', 'statuses' => $host['checks']]],
                default => [404, ['message' => 'no']],
            };
            $host['pulls'] = $method === 'POST' ? $host['pulls'] + 1 : $host['pulls'];

            return ['status' => $answer[0], 'body' => (string) json_encode($answer[1])];
        });
        $repo = $f['call']('keepRepo', [
            ['web' => 'https://git.example.test/acme/site', 'api' => 'https://git.example.test/api/v1', 'repo' => 'acme/site', 'git' => $bare, 'base' => 'main'],
            'secret-token-for-the-repository-0001', $options,
        ]);

        return $f + ['bare' => $bare, 'work' => $work, 'host' => $host, 'repo' => $repo];
    };

    $css = F::CSS;

    $h->run('CONNECT: finds the folder that holds the site and keeps the token where only the agent reads it', function (Harness $h) use ($make): void {
        $f = $make($h);
        $h->assertSame(['web', '', 2, 3], [$f['repo']['repo_folder'], $f['repo']['site_folder'], $f['repo']['matches'], $f['repo']['files']]);
        $file = $f['app']->config()->requireString('data_dir') . '/pull-token';
        $h->assertContains('secret-token', (string) file_get_contents($file));

        if (DIRECTORY_SEPARATOR === '/') {
            $h->assertSame(0600, fileperms($file) & 0777);
        }

        $h->assertNotContains('secret-token', (string) json_encode($f['db']->select('SELECT * FROM settings')));
        $shown = $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => F::waiting($f, $f['owner'], [F::CSS => "h1 { color: red; }\n"])]);
        $h->assertNotContains('secret-token', (string) json_encode($shown));
        $h->assertTrue($f['handler']->disconnectRepo());
        $h->assertFalse(is_file($file), 'Disconnecting deletes the token.');
    });

    $h->run('OPEN: one commit on one webgentic/ branch, only the change in it, and the live site and its repository untouched', function (Harness $h) use ($make, $git, $css): void {
        $f = $make($h);
        $before = $git($f['site'], ['rev-parse', 'HEAD']) . $git($f['site'], ['status', '--porcelain']);
        $change = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n", 'wp-content/themes/demo/new.css' => "a { color: blue; }\n"]);
        $f['host']['checks'] = [['context' => 'tests', 'status' => 'pending'], ['context' => 'style', 'status' => 'success', 'target_url' => 'https://git.example.test/run/1']];
        $pull = $f['handler']->runPull($change, 'open');

        $h->assertSame([7, 'open', 'running', false], [$pull['number'], $pull['state'], $pull['result'], $pull['busy']]);
        $h->assertTrue(str_starts_with($pull['branch'], 'webgentic/' . $change), $pull['branch']);
        $h->assertSame(
            ["M\tweb/" . $css, "A\tweb/wp-content/themes/demo/new.css"],
            array_values(array_filter([...array_reverse(explode("\n", trim($git($f['bare'], ['diff', '--name-status', 'main', $pull['branch']]))))]))
        );
        $h->assertSame("h1 { color: red; }\n", $git($f['bare'], ['show', $pull['branch'] . ':web/' . $css]));
        $h->assertSame('1', trim($git($f['bare'], ['rev-list', '--count', 'main..' . $pull['branch']])));
        $asked = array_values(array_filter($f['host']['asked'], static fn (array $one): bool => $one[0] === 'POST'))[0];
        $h->assertSame(['https://git.example.test/api/v1/repos/acme/site/pulls', 'main', $pull['branch']], [$asked[1], $asked[2]['base'], $asked[2]['head']]);
        $h->assertTrue(in_array('Authorization: Bearer secret-token-for-the-repository-0001', $asked[3], true));
        $h->assertContains('/webgentic-local/#change=' . $change, $asked[2]['body']);
        $h->assertSame($before, $git($f['site'], ['rev-parse', 'HEAD']) . $git($f['site'], ['status', '--porcelain']), 'The live site is as it was.');
        $h->assertSame('proposed', $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $change])['change']['status']);
    });

    $h->run('OPEN: what needs a yes here is named to whoever merges it there, without the site\'s own words', function (Harness $h) use ($make, $git): void {
        $f = $make($h);
        $hero = 'wp-content/themes/demo/hero.php';
        $h->writeFile($f['site'] . '/' . $hero, "<link rel=\"canonical\" href=\"/old-secret\">\n<h1>Hi</h1>\n");
        $h->writeFile($f['work'] . '/web/' . $hero, "<link rel=\"canonical\" href=\"/old-secret\">\n<h1>Hi</h1>\n");
        $git($f['work'], ['add', '-A']);
        $git($f['work'], ['commit', '-qm', 'Hero']);
        $git($f['work'], ['push', '-q', $f['bare'], 'main']);
        $change = F::waiting($f, $f['owner'], [$hero => "<meta name=\"robots\" content=\"noindex\">\n<h1>Hi</h1>\n"]);
        $f['db']->execute(
            "INSERT INTO change_content (cms, change_id, path, ref, label, url, before_value, after_value, before_sha, after_sha) VALUES ('wordpress', ?, 'wordpress:page/3/content', 'page/3/content', 'Prices', '', ?, ?, 'a', 'b')",
            [$change, '<p>A</p>', '<script>window.location = "/private-page";</script>']
        );
        $f['handler']->runPull($change, 'open');
        $body = array_values(array_filter($f['host']['asked'], static fn (array $one): bool => $one[0] === 'POST'))[0][2]['body'];
        $h->assertContains('Think twice about: This changes whether search engines may list a page, or what they may show of it. (' . $hero . ')', $body);
        $h->assertContains('This changes which address search engines take as the real one for a page. (' . $hero . ')', $body);

        foreach (['old-secret', 'private-page', 'where an address leads', '<meta'] as $not) {
            $h->assertNotContains($not, $body);
        }
    });

    $h->run('CHECKS: passed, failed and running are told apart, newest first, and a merge shows', function (Harness $h) use ($make, $css): void {
        $f = $make($h);
        $change = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['host']['checks'] = [['context' => 'tests', 'status' => 'failure'], ['context' => 'tests', 'status' => 'success'], ['context' => 'style', 'state' => 'success']];
        $pull = $f['handler']->runPull($change, 'open');
        $h->assertSame('failed', $pull['result']);
        $h->assertSame(['tests' => 'failed', 'style' => 'passed'], array_column($pull['checks'], 'state', 'name'));

        $f['host']['checks'] = [['context' => 'tests', 'status' => 'success']];
        $f['host']['merged'] = true;
        $pull = $f['handler']->runPull($change, 'check');
        $h->assertSame(['passed', 'merged'], [$pull['result'], $pull['state']]);
    });

    $h->run('AGAIN: an edited change adds to the same branch and the same pull request', function (Harness $h) use ($make, $git, $css): void {
        $f = $make($h);
        $change = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n", 'wp-content/themes/demo/new.css' => "a { color: blue; }\n"]);
        $first = $f['handler']->runPull($change, 'open');
        $stage = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$change])['stage_dir'];
        file_put_contents($stage . '/' . $css, "h1 { color: green; }\n");
        unlink($stage . '/wp-content/themes/demo/new.css');
        $f['call']('refreshProposal', [$change, '']);
        $h->assertTrue($f['handler']->pullState($change)['behind'], 'The drawer can say the pull request is older than the change.');

        $second = $f['handler']->runPull($change, 'open');
        $h->assertSame([$first['branch'], 7, false], [$second['branch'], $second['number'], $second['behind']]);
        $h->assertSame("h1 { color: green; }\n", $git($f['bare'], ['show', $second['branch'] . ':web/' . $css]));
        $h->assertSame("M\tweb/" . $css, trim($git($f['bare'], ['diff', '--name-status', 'main', $second['branch']])), 'A file taken out of the change leaves the branch.');
        $h->assertSame('2', trim($git($f['bare'], ['rev-list', '--count', 'main..' . $second['branch']])));
    });

    $h->run('MOVED ON: a repository ahead of the site keeps its own lines; when both changed the same line nothing is sent', function (Harness $h) use ($make, $git, $css): void {
        $f = $make($h);
        $long = static fn (string $top, string $end): string => $top . implode('', array_map(static fn (int $i): string => ".r{$i} { margin: 0; }\n", range(1, 20))) . $end;
        file_put_contents($f['site'] . '/' . $css, $long("h1 { color: navy; }\n", "p { margin: 0; }\n"));
        $push = static function (string $bytes) use ($f, $git, $css): void {
            file_put_contents($f['work'] . '/web/' . $css, $bytes);
            $git($f['work'], ['commit', '-qam', 'Ahead']);
            $git($f['work'], ['push', '-q', $f['bare'], 'main']);
        };
        $push($long("h1 { color: navy; }\n", "p { margin: 9px; }\n"));
        $change = F::waiting($f, $f['owner'], [$css => $long("h1 { color: red; }\n", "p { margin: 0; }\n")]);
        $pull = $f['handler']->runPull($change, 'open');
        $h->assertSame($long("h1 { color: red; }\n", "p { margin: 9px; }\n"), $git($f['bare'], ['show', $pull['branch'] . ':web/' . $css]));

        $push($long("h1 { color: gold; }\n", "p { margin: 9px; }\n"));
        $other = F::waiting($f, $f['owner'], [$css => $long("h1 { color: pink; }\n", "p { margin: 0; }\n")]);
        $refused = F::refusalOf(static fn () => $f['handler']->runPull($other, 'open'));
        $h->assertContains('has a different version of ' . $css, $refused);
        $h->assertSame(1, count(explode("\n", trim($git($f['bare'], ['for-each-ref', 'refs/heads/webgentic'])))), 'No second branch was pushed.');
        $h->assertSame($refused, $f['handler']->pullState($other)['error'], 'The drawer says the same.');
    });

    $h->run('REFUSED: a stranger\'s change, a published one, and anything without a repository', function (Harness $h) use ($make, $css): void {
        $f = $make($h);
        $change = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $ask = static fn (array $who, int $id, string $do): string => F::refusalOf(static fn () => $f['verb']('change.pull', $who['auth'] + ['change_id' => $id, 'do' => $do]));
        $h->assertNotSame('', $ask($f['third'], $change, 'open'));
        $h->assertNotSame('', $ask($f['third'], $change, 'look'));
        $h->assertContains('no pull request yet', $ask($f['owner'], $change, 'check'));
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $change]);
        $h->assertContains('already been applied', $ask($f['owner'], $change, 'open'));
        $f['handler']->disconnectRepo();
        $h->assertContains('No repository is connected', $ask($f['owner'], $change, 'open'));
        $h->assertSame(null, $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $change])['pull_request']);
    });

    $h->run('REQUIRED: with --require-checks Publish waits until this version of the change passed', function (Harness $h) use ($make, $css): void {
        $f = $make($h, ['require-checks' => '1']);
        $change = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $publish = static fn (): string => F::refusalOf(static fn () => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $change]));
        $h->assertContains('open its pull request first', $publish());
        $f['host']['checks'] = [['context' => 'tests', 'status' => 'failure']];
        $f['handler']->runPull($change, 'open');
        $h->assertContains('a check on its pull request failed', $publish());
        $f['host']['checks'] = [['context' => 'tests', 'status' => 'success']];
        $f['handler']->runPull($change, 'check');
        $h->assertTrue($f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $change])['applied']);
    });

    $h->run('REQUIRED: checks of an earlier version, or of a commit somebody else added, do not count', function (Harness $h) use ($make, $git, $css): void {
        $f = $make($h, ['require-checks' => '1']);
        $change = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $publish = static fn (): string => F::refusalOf(static fn () => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $change]));
        $f['host']['checks'] = [['context' => 'tests', 'status' => 'success']];
        $pull = $f['handler']->runPull($change, 'open');
        $h->assertSame(['passed', false], [$pull['result'], $pull['moved']]);

        // The change is edited and sent again, and the host does not answer afterwards.
        $stage = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$change])['stage_dir'];
        file_put_contents($stage . '/' . $css, "h1 { color: green; }\n");
        $f['call']('refreshProposal', [$change, '']);
        $f['host']['down'] = true;
        $h->assertNotSame('', F::refusalOf(static fn () => $f['handler']->runPull($change, 'open')));
        $h->assertNotSame('passed', $f['handler']->pullState($change)['result'], 'Those checks were for the earlier version.');
        $h->assertNotSame('', $publish());
        $f['host']['down'] = false;
        $h->assertSame('passed', $f['handler']->runPull($change, 'open')['result'], 'Another try carries on from what was pushed.');

        // Somebody else puts other code on the branch, and its checks pass.
        $git($f['work'], ['fetch', '-q', $f['bare'], $pull['branch']]);
        $git($f['work'], ['checkout', '-q', 'FETCH_HEAD']);
        file_put_contents($f['work'] . '/web/' . $css, "h1 { color: black; }\n");
        $git($f['work'], ['commit', '-qam', 'Mine']);
        $git($f['work'], ['push', '-q', $f['bare'], 'HEAD:refs/heads/' . $pull['branch']]);
        $moved = $f['handler']->runPull($change, 'check');
        $h->assertSame([true, 'none'], [$moved['moved'], $moved['result']]);
        $h->assertContains('somebody else added', $publish());

        file_put_contents($stage . '/' . $css, "h1 { color: blue; }\n");
        $f['call']('refreshProposal', [$change, '']);
        $h->assertContains('Somebody else added', F::refusalOf(static fn () => $f['handler']->runPull($change, 'open')));
        $h->assertSame("h1 { color: black; }\n", $git($f['bare'], ['show', $pull['branch'] . ':web/' . $css]), 'Their work stays.');
    });

    $h->run('ANOTHER REPOSITORY: it starts afresh there, and the token goes nowhere else', function (Harness $h) use ($make, $css): void {
        $f = $make($h, ['require-checks' => '1']);
        $change = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['host']['checks'] = [['context' => 'tests', 'status' => 'success']];
        $f['handler']->runPull($change, 'open');
        $old = $f['handler']->pullRepo();
        $new = ['git' => 'https://other.example.test/a/b.git', 'api' => 'https://other.example.test/api/v1'] + $old;
        $h->assertSame('', $f['call']('pullToken', [$new]));
        $h->assertContains('secret-token', $f['call']('pullToken', [$old]));
        $f['call']('putSetting', ['pull_repo', (string) json_encode($new)]);
        $h->assertSame([0, 'none'], [$f['handler']->pullState($change)['number'], $f['handler']->pullState($change)['result']]);
    });

    $h->run('NOT SENT: a change that fails its checks here, and a file that decides what the repository runs', function (Harness $h) use ($make, $git): void {
        $f = $make($h);
        $bad = F::waiting($f, $f['owner'], ['wp-content/themes/demo/a.php' => "<?php\necho \$_GET['q'];\n"]);
        $h->assertContains('does not pass its checks', F::refusalOf(static fn () => $f['handler']->runPull($bad, 'open')));
        $open = F::waiting($f, $f['owner'], ['wp-content/themes/demo/a.html' => "<p>Open TO CONFIRM: the opening hours</p>\n"]);
        $h->assertContains('The draft is not finished, so it was not sent.', F::refusalOf(static fn () => $f['handler']->runPull($open, 'open')));
        $h->assertSame('', trim($git($f['bare'], ['for-each-ref', 'refs/heads/webgentic'])));
        $h->assertSame([true, true, true, false, false], array_map(static fn (string $path): bool => $f['call']('startsWork', [$path]), ['.github/workflows/a.yml', '.gitlab-ci.yml', 'Jenkinsfile', 'web/github/a.yml', 'style.css']));
        $h->assertContains('--api starts with https://', F::refusalOf(static fn () => $f['handler']->connectRepo('https://git.example.test/a/b', 'x', ['api' => 'http://git.example.test/api'])));
    });

    $h->run('ADDRESS: only a plain https repository address, or this machine', function (Harness $h): void {
        $h->assertSame('acme/site', PullHost::parse('https://github.com/acme/site.git')['repo']);
        $h->assertSame('http://127.0.0.1:3000/a/b.git', PullHost::parse('http://127.0.0.1:3000/a/b')['git']);

        foreach (['http://github.com/a/b', 'https://user:pass@github.com/a/b', 'git@github.com:a/b.git', 'file:///etc', 'https://github.com/a', 'https://github.com/a/b/tree/main', 'https://github.com/--upload-pack=x/b', 'ext::sh -c x'] as $bad) {
            $h->assertNotSame('', F::refusalOf(static fn () => PullHost::parse($bad)), $bad);
        }

        $h->assertSame('https://api.github.com', PullHost::apiFor('https://github.com'));
    });

    $h->run('PUSH: nothing but a webgentic/ branch, and the token never on a command line', function (Harness $h): void {
        $remote = new RemoteRepo($h->tempDir('wgl-pr-none'), 'a-token');
        $h->assertContains('Only a webgentic/ branch', F::refusalOf(static fn () => $remote->push('main')));
        $code = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Vcs/RemoteRepo.php');
        $h->assertSame(1, substr_count($code, '$this->token'), 'Read in one place, for the environment.');
    });
};
