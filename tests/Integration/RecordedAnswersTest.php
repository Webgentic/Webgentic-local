<?php

declare(strict_types=1);

use Webgentic\Local\Agent\RecordedAnswers;
use Webgentic\Local\App;
use Webgentic\Local\Bridge\BridgeException;
use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Support\SystemClock;
use Webgentic\Local\Tests\Harness;

/**
 * `wgl demo --recorded`: the Search job on the sample website with no AI signed in. Only the
 * answers are recorded; the drafts, the checks, Publish and Undo here are the real ones, made by
 * the real worker in a process of its own.
 */

return static function (Harness $h): void {
    $repo = dirname(__DIR__, 2);

    // The Search job's list, in the words the drawer writes (job-search.js): RULES, PLACE and pageStep().
    $end = ', write a title of 60 characters or fewer and a search description of about 155.';
    $pageNow = static fn (string $path, string $title, string $heading): string => ' The page ' . $path . '. Title: "' . $title . '". Search description: none. Main heading: "' . $heading . '".';
    $searchJob = [
        'request' => json_decode((string) file_get_contents($repo . '/demo/recorded/search.json'), true)['request']
            . $pageNow('/', 'Harbour View Guest House, by the sea in Porthmellow', 'Harbour View Guest House') . $pageNow('/rooms.php', 'Rooms at Harbour View', 'Rooms'),
        'steps' => [
            'Let each page have a search description of its own, kept with that page. No page changes yet.',
            'On the home page (/), about "Harbour View Guest House"' . $end, 'On the page /rooms.php, about "Rooms"' . $end, 'On the page /nobody.php, about "Nobody"' . $end,
        ],
    ];

    /**
     * The sample website with an owner, and the Search job's list on it.
     *
     * @return array<string, mixed>
     */
    $demo = static function (Harness $h, mixed $recorded) use ($repo, $searchJob): array {
        $made = $h->makeApp();
        $site = $made['site'];
        $data = $made['data'];

        foreach (array_merge(glob($repo . '/demo/site/*.*') ?: [], glob($repo . '/demo/site/includes/*.php') ?: []) as $file) {
            $h->writeFile($site . substr($file, strlen($repo . '/demo/site')), str_replace('{{base_url}}', 'http://127.0.0.1:8080/webgentic-local', (string) file_get_contents($file)));
        }

        $path = $data . '/config.php';
        $config = $made['app']->config()->all();
        // The worker is a separate process, so it needs a database file it can open itself.
        $config['database_path'] = $data . '/demo.sqlite';
        $config['config_path'] = $path;
        $config['agent']['claude_binary'] = '/no/such/claude';

        if ($recorded !== null) {
            $config['agent']['recorded'] = $recorded;
        }

        file_put_contents($path, "<?php\nreturn " . var_export($config, true) . ";\n");
        $app = App::fromConfigFile($path, new SystemClock());
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost');
        $client = new \Webgentic\Local\Tests\ScreenClient($app->handler());
        $session = $app->sessions()->create($app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true));
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'Search'])['id'];
        $job = $client->call('job.start', $auth + [
            'conversation_id' => $conversation, 'title' => 'Better titles and descriptions', 'request' => $searchJob['request'],
            'steps' => $searchJob['steps'], 'pages' => ['', '/', '/rooms.php', '/nobody.php'], 'after' => [0, 1, 1, 1],
        ])['job'];

        return ['app' => $app, 'client' => $client, 'auth' => $auth, 'site' => $site, 'data' => $data, 'path' => $path, 'conversation' => $conversation, 'job' => $job, 'db' => $app->database()];
    };
    $refusal = static function (callable $work): string {
        try {
            $work();
        } catch (BridgeException $e) {
            return $e->getMessage();
        }

        return '';
    };
    $asked = static fn (array $d, int $n, array $more = []): array => $more + $d['auth'] + [
        'conversation_id' => $d['conversation'], 'phase' => 'plan', 'prompt' => 'Step ' . $n . ': ' . $d['job']['steps'][$n - 1]['title'], 'step_id' => $d['job']['steps'][$n - 1]['id'],
    ];
    $turns = static fn (array $d): int => (int) $d['db']->selectOne('SELECT COUNT(*) AS c FROM turns')['c'];

    /** Start a turn and wait for the worker: the start's answer and the end's, in one. */
    $run = static function (array $d, array $payload): array {
        $started = $d['client']->call('turn.start', $payload);

        for ($i = 0; $i < 150; $i++) {
            $end = $d['client']->call('turn.events', $d['auth'] + ['turn_id' => (int) $started['turn_id'], 'offset' => 0]);

            if (!in_array($end['status'], ['queued', 'running'], true)) {
                return $end + ['change_id' => $started['change_id'], 'started' => $started];
            }

            usleep(200000);
        }

        return ['status' => 'never ended', 'reason' => '', 'change_id' => null, 'started' => $started];
    };
    $words = static fn (array $end): string => (string) ($end['events'][0]['event']['message']['content'][0]['text'] ?? '');

    // The plan as "Make these changes" sends it: its words, then its list.
    $agreed = static fn (string $text): string => explode("\n\nFILES:", explode('PLAN: ', $text)[1])[0];

    /** Plan a step and make it, as the drawer does: the files are the ones the plan names. */
    $make = static function (Harness $h, array $d, int $n) use ($run, $asked, $words, $agreed): array {
        $plan = $run($d, $asked($d, $n));
        $h->assertSame(['complete', 1, 1], [$plan['status'], $plan['recorded'] ?? null, $plan['started']['recorded']], 'The plan of step ' . $n . ': ' . $plan['reason']);
        $text = $words($plan);
        $files = array_values(array_filter(array_map(trim(...), explode("\n", explode("FILES:\n", $text)[1]))));

        return $run($d, $asked($d, $n, ['phase' => 'edit', 'plan' => $agreed($text), 'files' => $files]));
    };
    $publish = static fn (array $d, int $change): array => $d['client']->call('change.approve', $d['auth'] + ['change_id' => $change]);

    $h->run('RECORDED ANSWERS: NO REQUEST CAN SWITCH THEM ON, OR HAVE ITS TURN MARKED', function (Harness $h) use ($demo, $refusal, $asked, $turns): void {
        $h->assertFalse(in_array('agent.recorded', Config::WEB_KEYS, true));
        $wanted = ['recorded' => true, 'agent.recorded' => true, 'agent' => ['recorded' => true]];

        // Off, and values that only look like "on" in the config file.
        foreach ([null, false, 1, 'true'] as $value) {
            $d = $demo($h, $value);
            $before = (string) file_get_contents($d['path']);
            $h->assertFalse(isset($d['app']->config()->webSubset()['agent']), 'The web tier is told nothing about it.');
            $d['client']->call('settings.save', $wanted + $d['auth'] + ['notes' => 'x']);

            foreach ([$wanted, ['recorded' => 1], ['recorded' => '1'], ['context' => $wanted]] as $more) {
                $h->assertContains('claude command was not found', $refusal(static fn () => $d['client']->call('turn.start', $asked($d, 1, $more))));
            }

            $h->assertSame(0, $d['client']->call('claude.status', $d['auth'])['recorded']);
            $h->assertSame([0, $before], [$turns($d), (string) file_get_contents($d['path'])], 'No turn, and the config is byte for byte as it was.');
        }

        // The same through the web's own routes, as a browser sends it.
        $d = $demo($h, null);
        $d['db']->execute('INSERT OR REPLACE INTO install (id, claimed_at, created_at) VALUES (1, 1, 1)');
        $send = static fn (string $path, array $json): object => (new Kernel($d['app']->config(), $d['client']))->handle(new Request(
            'POST',
            $path,
            [],
            ['cookie' => 'wgl_session=' . $d['auth']['token'], 'x-wgl-csrf' => $d['auth']['csrf'], 'content-type' => 'application/json'],
            '',
            $json,
            '203.0.113.9'
        ));
        $saved = $send('/api/settings', $wanted + ['notes' => 'x']);
        $h->assertSame(200, $saved->status, $saved->body);
        $answer = $send('/api/turns', $wanted + array_diff_key($asked($d, 1), $d['auth']));
        $h->assertContains('claude command was not found', $answer->body);
        $h->assertSame([0, false], [$turns($d), isset($d['app']->config()->all()['agent']['recorded'])]);
    });

    $h->run('RECORDED ANSWERS: A SIGNED-IN AI IS NEVER BYPASSED, WHICHEVER WAY IT SIGNED IN', function (Harness $h) use ($demo, $refusal, $asked, $turns): void {
        foreach (['/claude-home/.claude/.credentials.json', '/claude-token/token.json'] as $file) {
            $d = $demo($h, true);
            $h->assertSame(1, $d['client']->call('claude.status', $d['auth'])['recorded']);
            $h->writeFile($d['data'] . $file, (string) json_encode(['token' => 'made-up', 'created_at' => 1, 'expires_at' => time() + 86400]));
            $h->assertSame(0, $d['client']->call('claude.status', $d['auth'])['recorded'], $file);
            // The AI's own trouble is said: here its command is missing.
            $h->assertContains('claude command was not found', $refusal(static fn () => $d['client']->call('turn.start', $asked($d, 1))));
            $h->assertSame(0, $turns($d));
        }
    });

    $h->run('RECORDED ANSWERS: ONLY A STEP IN ITS OWN WORDS HAS ONE; ANYTHING TYPED, ADDED OR UNKNOWN IS REFUSED BEFORE IT IS WRITTEN', function (Harness $h) use ($demo, $refusal, $asked, $turns): void {
        $d = $demo($h, true);
        $step = $asked($d, 1);
        $no = static fn (array $payload): string => $refusal(static fn () => $d['client']->call('turn.start', $payload));
        $line = 'This demo has no AI signed in, and its recordings do not cover that. Sign in the AI to ask.';
        $h->assertSame($line, $no(['prompt' => 'Make the heading blue', 'step_id' => 0] + $step));
        $h->assertSame($line, $no(['prompt' => 'Make the heading blue'] + $step), 'Typed while a step was open: still the person\'s own words.');
        $h->assertSame($line, $no(['step_id' => 9999] + $step));
        $h->assertSame($line, $no(['revise_of' => 1] + $step));
        $h->assertSame($line, $no(['phase' => 'edit', 'files' => ['index.php'], 'plan' => 'x'] + $step), 'An edit with no recorded plan before it.');
        $h->assertSame($line, $no($asked($d, 4)), 'A page nobody recorded.');
        $d['client']->call('job.update', $d['auth'] + ['job_id' => $d['job']['id'], 'do' => 'skip', 'step_id' => $d['job']['steps'][0]['id']]);
        $h->assertContains('Publish step 1 first', $no($asked($d, 2)), 'Its description would show nowhere.');

        // A list that is not the Search job's has no pages: its first step is not "the place".
        $other = (int) $d['client']->call('conversation.create', $d['auth'] + ['title' => 'Other'])['id'];
        $job = $d['client']->call('job.start', $d['auth'] + ['conversation_id' => $other, 'title' => 'x', 'request' => 'x', 'steps' => ['Add a page', 'Link to it']])['job'];
        $h->assertSame($line, $no($asked(['conversation' => $other, 'job' => $job] + $d, 1)));
        $h->assertSame([0, 0], [$turns($d), (int) $d['db']->selectOne('SELECT COUNT(*) AS c FROM changes')['c']]);
    });

    $h->run('RECORDED ANSWERS: ANOTHER LIST ABOUT THE SAME PAGES, AND A PLAN THAT WAS CHANGED, GET NONE', function (Harness $h) use ($demo, $refusal, $asked, $turns, $run, $words, $agreed, $make, $publish, $searchJob, $end): void {
        $d = $demo($h, true);
        $line = 'This demo has no AI signed in, and its recordings do not cover that. Sign in the AI to ask.';
        // A list of its own conversation: what its steps are answered with.
        $list = static function (string $request, array $steps, array $pages, array $after) use ($d): array {
            $chat = (int) $d['client']->call('conversation.create', $d['auth'] + ['title' => 'Other'])['id'];
            $job = $d['client']->call('job.start', $d['auth'] + ['conversation_id' => $chat, 'title' => 'Better titles and descriptions', 'request' => $request, 'steps' => $steps, 'pages' => $pages, 'after' => $after])['job'];

            return ['conversation' => $chat, 'job' => $job] + $d;
        };
        $no = static fn (array $on, int $n, array $more = []): string => $refusal(static fn () => $d['client']->call('turn.start', $asked($on, $n, $more)));
        [$request, $steps] = [$searchJob['request'], array_slice($searchJob['steps'], 0, 3)];
        $pages = ['', '/', '/rooms.php'];
        $h->assertSame($line, $no($list($request, ['Make the headings blue', 'Take the prices off', 'Close the site'], $pages, [0, 1, 1]), 1), 'Other words about the same pages.');

        foreach (['Write them in French.', 'Better. ' . $request, $request . ' Write them in French.', $request . ' The page /x. Title: "a" and write in French. Search description: none. Main heading: none.', substr($request, 0, (int) strpos($request, ' The page /'))] as $other) {
            $h->assertSame($line, $no($list($other, $steps, $pages, [0, 1, 1]), 1), 'Other instructions: ' . substr($other, -60));
        }

        $h->assertContains('Publish step 1 first', $no($list($request, $steps, $pages, [0, 0, 0]), 2), 'A list that leaves out what the step needs.');
        $h->assertSame(0, $turns($d));
        $publish($d, $make($h, $d, 1)['change_id']);
        $again = $list($request, [$steps[1], str_replace('about "Rooms"', 'about "Our rooms"', $steps[2])], ['/', '/rooms.php'], [0, 0]);
        $h->assertContains('another main heading', $no($again, 2));

        // The page's step in a later list has its answer: the place is on the site.
        $plan = $run($d, $asked($again, 1));
        $h->assertSame('complete', $plan['status'], (string) $plan['reason']);
        $text = $words($plan);
        $good = ['phase' => 'edit', 'plan' => $agreed($text), 'files' => ['index.php'], 'title' => 'Better home page title and search description'];
        $whole = 'This demo has no AI signed in. A recorded answer is made as it was planned, with nothing changed or left out.';
        $count = $turns($d);

        foreach (
            [
            ['plan' => 'Take the prices off the page.'], ['plan' => ''], ['plan' => $good['plan'] . "\n\nThe owner unticked these parts of the plan; do not make them: the title."],
            ['plan' => (string) preg_replace('/\n- [^\n]+$/D', '', $good['plan'])], ['files' => ['index.php', 'rooms.php']], ['files' => ['rooms.php']], ['files' => []], ['files' => 'index.php'], ['title' => 'Something else'],
            ] as $other
        ) {
            $h->assertSame($whole, $no($again, 1, $other + $good), (string) json_encode($other));
        }

        $h->assertSame($count, $turns($d), 'Refused before anything is written.');
        $made = $run($d, $asked($again, 1, $good));
        $h->assertSame('complete', $made['status'], (string) $made['reason']);
        $h->assertSame($good['plan'], $d['db']->selectOne('SELECT plan FROM changes WHERE id = ?', [$made['change_id']])['plan']);
    });

    $h->run('RECORDED ANSWERS: A STEP IS A REAL DRAFT WITH REAL CHECKS, MARKED WHEREVER IT IS READ, AND PUBLISH AND UNDO WORK', function (Harness $h) use ($demo, $make, $publish, $repo): void {
        $d = $demo($h, true);
        $first = $make($h, $d, 1);
        $h->assertSame('complete', $first['status'], (string) $first['reason']);
        $show = $d['client']->call('change.show', $d['auth'] + ['change_id' => $first['change_id']]);
        $h->assertSame(['proposed', 1], [$show['change']['status'], $show['change']['recorded']]);
        $passed = array_filter($show['change']['checks'], static fn (array $check): bool => ($check['path'] ?? '') === 'includes/header.php' && $check['status'] === 'passed');
        $h->assertTrue($passed !== [], 'php -l ran on the file: ' . json_encode($show['change']['checks']));
        $h->assertFalse(str_contains((string) file_get_contents($d['site'] . '/includes/header.php'), 'name="description"'), 'Nothing is live before Publish.');

        // The records a person takes away with them, and History's rows.
        $receipt = $d['client']->call('change.receipt', $d['auth'] + ['change_id' => $first['change_id']])['markdown'];
        $h->assertContains('- Made with: A recorded answer, no AI request used', $receipt);
        $h->assertContains('## What the recorded answer said it changed', $receipt);
        $h->assertFalse(str_contains($receipt, 'An AI request') || str_contains($receipt, 'the AI said'), $receipt);
        $csv = $d['client']->call('change.log', $d['auth'])['csv'];
        $h->assertContains('"A recorded answer, no AI request used"', $csv);
        $h->assertFalse(str_contains($csv, 'An AI request'), $csv);
        $h->assertSame(['A recorded answer, no AI request used'], array_column($d['client']->call('change.log', $d['auth'] + ['format' => 'json'])['changes'], 'made_with'));
        $h->assertSame([1], array_column($d['client']->call('change.list', $d['auth'])['changes'], 'recorded'));

        $publish($d, $first['change_id']);
        $before = (string) file_get_contents($d['site'] . '/index.php');
        $home = $make($h, $d, 2);
        $h->assertSame('complete', $home['status'], (string) $home['reason']);
        $h->assertSame($before, (string) file_get_contents($d['site'] . '/index.php'));
        $publish($d, $home['change_id']);
        $h->assertContains('$pageDescription = ', (string) file_get_contents($d['site'] . '/index.php'));
        $d['client']->call('change.revert', $d['auth'] + ['change_id' => $home['change_id']]);
        $h->assertSame($before, (string) file_get_contents($d['site'] . '/index.php'), 'Undo gives the page back byte for byte.');
        $h->assertSame([0, 1, 1], array_column($d['client']->call('change.list', $d['auth'])['changes'], 'recorded'), 'The Undo is no answer of anyone\'s.');

        // The same change with an AI's turn is said to be the AI's.
        $d['db']->execute('UPDATE turns SET recorded = 0');
        $h->assertSame([0, 0, 0], array_column($d['client']->call('change.list', $d['auth'])['changes'], 'recorded'));
        $h->assertContains('What the AI said it changed', $d['client']->call('change.receipt', $d['auth'] + ['change_id' => $first['change_id']])['markdown']);
        $d['db']->execute('UPDATE turns SET recorded = 1');

        $read = $d['client']->call('conversation.show', $d['auth'] + ['conversation_id' => $d['conversation']]);
        $h->assertSame([1, 1, 1, 1], array_column($read['turns'], 'recorded'), 'After a reload too.');
        $h->assertSame(json_decode((string) file_get_contents($repo . '/demo/recorded/search.json'), true)['steps'][1]['edit']['text'], $read['turns'][3]['reply']);
        $h->assertSame([null, null, null, null], array_column($read['turns'], 'usage'), 'No usage is shown for an AI that did not run.');
    });

    $h->run('RECORDED ANSWERS: A PAGE THE VISITOR CHANGED IS REFUSED, AND NOTHING HALF MADE STAYS', function (Harness $h) use ($demo, $make, $publish): void {
        $d = $demo($h, true);
        $publish($d, $make($h, $d, 1)['change_id']);
        $mine = str_replace('$pageTitle = ', '$pageTitle = \'My own words\' . ', (string) file_get_contents($d['site'] . '/index.php'));
        file_put_contents($d['site'] . '/index.php', $mine);
        $made = $make($h, $d, 2);
        $h->assertSame(['failed', RecordedAnswers::CHANGED], [$made['status'], $made['reason']]);
        $h->assertSame($mine, (string) file_get_contents($d['site'] . '/index.php'));
        $change = $d['db']->selectOne('SELECT status, stage_dir FROM changes WHERE id = ?', [$made['change_id']]);
        $h->assertSame(['refused', false], [$change['status'], is_dir((string) $change['stage_dir'])]);
        $job = $d['client']->call('conversation.show', $d['auth'] + ['conversation_id' => $d['conversation']])['job'];
        $h->assertSame('todo', $job['steps'][1]['state'], 'It can be asked for again.');
    });

    $h->run('RECORDED ANSWERS: A PATCH OF TWO FILES WITH ONE THAT DOES NOT FIT WRITES NEITHER', function (Harness $h) use ($demo): void {
        $d = $demo($h, true);
        $stage = (new ReflectionMethod($d['app']->handler(), 'stageFor'))->invoke($d['app']->handler(), 77);
        $stage->create();
        $stage->add('index.php');
        $stage->add('rooms.php');
        $was = $stage->readStaged('index.php');
        $line = explode("\n", $was)[1];
        $file = $h->tempDir('recorded') . '/two.json';
        $patch = static fn (string $path, string $old): string => "--- a/{$path}\n+++ b/{$path}\n@@ -2,1 +2,1 @@\n-{$old}\n+// new\n";
        $play = static function (string $text) use ($file, $stage, $h): array {
            file_put_contents($file, json_encode(['steps' => [['page' => '/', 'edit' => ['text' => 'Done.', 'patch' => $text]]]]));

            return (new RecordedAnswers($file))->play('/', 'edit', $stage, new \Webgentic\Local\Agent\StreamLog($h->tempDir('log') . '/one.jsonl'), new SystemClock());
        };
        $h->assertSame(RecordedAnswers::CHANGED, $play($patch('index.php', rtrim($line, "\r")) . $patch('rooms.php', 'not there'))['reason']);
        $h->assertSame($was, $stage->readStaged('index.php'));
        $h->assertSame(RecordedAnswers::CHANGED, $play($patch('contact.php', 'x'))['reason'], 'A file the plan did not name is not brought in.');
        $h->assertSame('complete', $play($patch('index.php', rtrim($line, "\r")))['status'], 'The same patch alone fits.');
    });

    $h->run('RECORDED ANSWERS: A WRITE THAT FAILS LEAVES EVERY FILE AS IT WAS, OR NO WORKING COPY AT ALL', function (Harness $h) use ($demo): void {
        $d = $demo($h, true);
        $file = $h->tempDir('recorded') . '/two.json';
        $patch = '';
        $stages = [];

        foreach ([78, 79] as $id) {
            $stages[$id] = (new ReflectionMethod($d['app']->handler(), 'stageFor'))->invoke($d['app']->handler(), $id);
            $stages[$id]->create();
            $stages[$id]->add('index.php');
            $stages[$id]->add('rooms.php');
        }

        $was = [$stages[78]->readStaged('index.php'), $stages[78]->readStaged('rooms.php')];

        foreach (['index.php', 'rooms.php'] as $i => $path) {
            $patch .= "--- a/{$path}\n+++ b/{$path}\n@@ -2,1 +2,1 @@\n-" . rtrim(explode("\n", $was[$i])[1], "\r") . "\n+// new\n";
        }

        file_put_contents($file, json_encode(['steps' => [['page' => '/', 'edit' => ['text' => 'Done.', 'patch' => $patch]]]]));
        $play = static fn (\Closure $write, object $stage): array => (new RecordedAnswers($file, $write))->play('/', 'edit', $stage, new \Webgentic\Local\Agent\StreamLog($h->tempDir('log') . '/one.jsonl'), new SystemClock());
        $writes = 0;
        $fails = static fn (int $from, int $to): \Closure => static function (string $path, string $content) use (&$writes, $from, $to): void {
            $writes++;

            if ($writes >= $from && $writes <= $to) {
                throw new RuntimeException('Short write to ' . $path);
            }

            \Webgentic\Local\Change\Applier::writeAtomic($path, $content);
        };
        $h->assertSame(['failed', RecordedAnswers::NOT_WRITTEN], array_values(array_intersect_key($play($fails(2, 2), $stages[78]), ['status' => 1, 'reason' => 1])));
        $h->assertSame($was, [$stages[78]->readStaged('index.php'), $stages[78]->readStaged('rooms.php')], 'The first file is put back.');
        $writes = 0;
        $h->assertSame(RecordedAnswers::NOT_WRITTEN, $play($fails(2, 99), $stages[79])['reason']);
        $h->assertFalse(is_dir($stages[79]->dir()), 'What cannot be put back is thrown away.');
        $h->assertSame('There is no recorded answer for this step.', (new RecordedAnswers(''))->play('/', 'plan', null, new \Webgentic\Local\Agent\StreamLog($h->tempDir('log') . '/two.jsonl'), new SystemClock())['reason'], 'No file of answers is a refusal, not a crash.');
    });

    $h->run('RECORDED ANSWERS: THE RECORDINGS HOLD NO ADDRESS, FOLDER, EMAIL OR KEY, AND EVERY PATCH FITS THE SAMPLE WEBSITE', function (Harness $h) use ($repo): void {
        $decoded = json_decode((string) file_get_contents($repo . '/demo/recorded/search.json'), true);
        $all = '';
        array_walk_recursive($decoded, static function (mixed $value) use (&$all): void {
            $all .= $value . "\n";
        });
        $h->assertSame(0, preg_match('~127\.0\.0\.1|localhost|\b[A-Za-z]:[/\\\\]|/home/|/tmp/|AppData|[\w.]+@[\w-]+\.\w|sk-ant~i', $all));
        $steps = $decoded['steps'];
        $h->assertTrue(count($steps) >= 3);

        foreach ($steps as $step) {
            $h->assertTrue(RecordedAnswers::ofTheDemo()->has($step['page'], 'plan') && RecordedAnswers::ofTheDemo()->has($step['page'], 'edit'), $step['page']);

            foreach (\Webgentic\Local\Change\UnifiedDiff::parse($step['edit']['patch']) as $file) {
                $now = (string) file_get_contents($repo . '/demo/site/' . $file['path']);
                $h->assertTrue(\Webgentic\Local\Change\UnifiedDiff::apply($now, $file) !== $now, $file['path']);
                $h->assertContains("\n" . $file['path'], explode('FILES:', $step['plan']['text'])[1], 'The plan names the file its patch is for.');
            }
        }
    });

    $h->run('RECORDED ANSWERS: MIGRATION 23 ADDS THE MARK, AND A TURN FROM BEFORE IT IS NOT MARKED', function (Harness $h) use ($demo): void {
        $d = $demo($h, null);
        // Renamed, not dropped: SQLite before 3.35 cannot drop a column.
        $d['db']->execute('ALTER TABLE turns RENAME COLUMN recorded TO old_recorded');
        $d['db']->execute('ALTER TABLE jobs RENAME COLUMN example TO old_example');
        $d['db']->execute('ALTER TABLE changes RENAME COLUMN schedule_yes TO old_schedule_yes');
        $d['db']->execute('DELETE FROM schema_version WHERE version >= 23');
        $d['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at) VALUES (?, 'plan', 'x', 'complete', '', 0)", [$d['conversation']]);
        $h->assertSame('023_turns_recorded', Migrations::run($d['db'])[0]);
        $h->assertSame(0, $d['client']->call('conversation.show', $d['auth'] + ['conversation_id' => $d['conversation']])['turns'][0]['recorded']);
    });
};
