<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Protocol;
use Webgentic\Local\Http\SharePage;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A recorded answer of the demo says "Recorded answer" wherever its words are shown: the drawer's
 * own lists, and what leaves it (a download, a share page, a report, a commit, a pull request, an
 * AI app). The same change with an ordinary turn says it nowhere.
 */
return static function (Harness $h): void {
    $words = 'Navy headings became red so that they stand out.';
    $says = static fn (string $text): bool => stripos($text, 'recorded answer') !== false;
    $text = static fn (mixed $answer): string => (string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $git = static function (string $dir, string $arguments): string {
        return (string) shell_exec('git -C ' . escapeshellarg($dir) . ' ' . $arguments . ' 2>&1');
    };

    /** A waiting change made by a turn whose reply is $words, marked as recorded or not. */
    $make = static function (Harness $h, int $recorded) use ($words): array {
        $f = F::make($h, ['base_url' => 'https://agent.example.test']);
        $id = F::waiting($f, $f['owner'], [F::CSS => "h1 { color: red; }\n"], 'Make the headings red.', $words);
        $conversation = (int) $f['db']->selectOne('SELECT conversation_id FROM changes WHERE id = ?', [$id])['conversation_id'];
        $file = $f['app']->config()->requireString('data_dir') . '/reply-' . $id . '.jsonl';
        file_put_contents($file, json_encode(['kind' => 'claude', 'at' => 'x', 'event' => ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $words]]]]]) . "\n");
        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, ended_at, recorded) VALUES (?, 'edit', 'Red headings', 'complete', ?, ?, ?, ?)",
            [$conversation, $file, $f['clock']->now(), $f['clock']->now(), $recorded]
        );
        $f['db']->execute("UPDATE changes SET title = 'Red headings', turn_id = (SELECT MAX(id) FROM turns) WHERE id = ?", [$id]);

        return $f + ['id' => $id, 'conversation' => $conversation];
    };

    foreach ([1 => 'A RECORDED CHANGE SAYS SO', 0 => 'AN ORDINARY CHANGE SAYS NOTHING OF IT'] as $recorded => $name) {
        $marked = $recorded === 1;

        $h->run('RECORDED ANSWERS, EVERY READER: ' . $name . ' IN THE DOWNLOAD OF A CONVERSATION', function (Harness $h) use ($make, $recorded, $words): void {
            $f = $make($h, $recorded);
            $file = $f['verb']('conversation.export', $f['owner']['auth'] + ['conversation_id' => $f['conversation']])['markdown'];
            [$turns, $changes] = explode("\n## Changes\n", $file);
            $h->assertContains($words . ($recorded === 1 ? "\n\nRecorded answer.\n" : "\n"), $turns);
            $h->assertContains(($recorded === 1 ? "\n\nRecorded answer.\n\n" : "(Waiting for review)\n\n") . $words, $changes);
            $h->assertSame($recorded * 2, substr_count($file, 'Recorded answer'));
        });

        $h->run('RECORDED ANSWERS, EVERY READER: ' . $name . ' ON THE SHARE PAGE', function (Harness $h) use ($make, $recorded, $words): void {
            $f = $make($h, $recorded);
            $url = (string) $f['verb']('share.create', $f['owner']['auth'] + ['change_id' => $f['id']])['url'];
            $html = SharePage::html($f['verb']('share.view', ['token' => basename($url)]), '/share/x');
            $h->assertContains($words, $html);
            $h->assertSame($recorded, substr_count($html, 'Recorded answer'));
        });

        $h->run('RECORDED ANSWERS, EVERY READER: ' . $name . ' TO AN AI APP', function (Harness $h) use ($make, $marked, $says, $words): void {
            $f = $make($h, $marked ? 1 : 0);
            $shown = $f['call']('mcpShowChange', [$f['owner']['id'], ['number' => $f['id']]]);
            $h->assertContains($words, $shown);
            $h->assertSame($marked, $says($shown));
        });

        $h->run('RECORDED ANSWERS, EVERY READER: ' . $name . ' IN THE COMMIT AND THE MONTH REPORT', function (Harness $h) use ($make, $git, $marked, $says, $words): void {
            $f = $make($h, $marked ? 1 : 0);
            $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $f['id']]);
            $message = $git($f['site'], 'log -1 --format=%B');
            $h->assertSame(
                "Red headings\n\n" . ($marked ? "Recorded answer.\n\n" : '') . $words . "\n\nApproved by owner@example.test via Webgentic Local.",
                trim(str_replace("\r", '', $message))
            );
            $report = $f['verb']('change.report', $f['owner']['auth'] + ['month' => gmdate('Y-m', $f['clock']->now())])['html'];
            $h->assertContains($words, $report);
            $h->assertSame($marked, $says($report));
            $h->assertNotContains('Made without AI', $report);
        });

        $h->run('RECORDED ANSWERS, EVERY READER: ' . $name . ' IN ITS UNDO, AND IN THE UNDO OF THAT', function (Harness $h) use ($make, $git, $marked, $words): void {
            $f = $make($h, $marked ? 1 : 0);
            $mark = $marked ? "Recorded answer.\n\n" : '';
            $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $f['id']]);
            $undone = $f['id'];

            // The first subject is the change's title when it is marked, as in the commit of a publish.
            foreach (['Undo: ' . ($marked ? "Red headings\n\n" : ''), 'Undo: Undo: '] as $step => $start) {
                $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $undone]);
                $row = $f['db']->selectOne('SELECT id, summary FROM changes ORDER BY id DESC LIMIT 1');
                $h->assertTrue((int) $row['id'] > $undone, 'the Undo has a row of its own');
                $h->assertSame(str_repeat('Undo: ', $step + 1) . $mark . $words, (string) $row['summary']);
                $message = trim(str_replace("\r", '', $git($f['site'], 'log -1 --format=%B')));
                $h->assertSame($start . $mark . $words, (string) preg_replace('/\n\nReverts [0-9a-f]{12}\.$/', '', $message));
                $undone = (int) $row['id'];
            }
        });

        $h->run('RECORDED ANSWERS, EVERY READER: ' . $name . ' IN A PULL REQUEST', function (Harness $h) use ($make, $git, $marked, $words): void {
            $f = $make($h, $marked ? 1 : 0);
            $work = $h->tempDir('wgl-pr-work');
            $bare = $h->tempDir('wgl-pr-host');
            $h->writeFile($work . '/' . F::CSS, "h1 { color: navy; }\n");
            $git($work, 'init -q --initial-branch=main');
            $git($work, 'add -A');
            $git($work, '-c user.name=T -c user.email=t@localhost commit -qm First');
            $git($bare, 'init -q --bare --initial-branch=main');
            $git($work, 'push -q ' . escapeshellarg($bare) . ' main');
            $asked = new ArrayObject();
            $f['handler']->usePullTransport(static function (string $method, string $url, ?string $body) use ($asked): array {
                if ($method !== 'POST') {
                    return str_ends_with($url, '/pulls/7')
                        ? ['status' => 200, 'body' => (string) json_encode(['state' => 'open', 'merged' => false, 'head' => ['sha' => str_repeat('a', 40)]])]
                        : ['status' => 200, 'body' => (string) json_encode(['check_runs' => [], 'state' => 'x', 'statuses' => []])];
                }

                $asked[] = json_decode((string) $body, true);

                return ['status' => 201, 'body' => (string) json_encode(['number' => 7, 'html_url' => 'https://git.example.test/acme/site/pull/7', 'head' => ['ref' => $asked[0]['head']]])];
            });
            $f['call']('keepRepo', [
                ['web' => 'https://git.example.test/acme/site', 'api' => 'https://git.example.test/api/v1', 'repo' => 'acme/site', 'git' => $bare, 'base' => 'main'],
                'secret-token-for-the-repository-0001', [],
            ]);
            $f['handler']->runPull($f['id'], 'open');
            $mark = $marked ? "Recorded answer.\n\n" : '';
            $h->assertTrue(str_starts_with((string) $asked[0]['body'], $mark . $words . "\n\nMade in Webgentic Local"), (string) $asked[0]['body']);
            $h->assertSame("Red headings\n\n" . $mark . $words, trim(str_replace("\r", '', $git($bare, 'log -1 --format=%B ' . escapeshellarg((string) $asked[0]['head'])))));
        });

        // Whoever adds a request that reads a change is caught here: every request with a reading
        // name is asked about the change, and one that answers with its words must carry the mark.
        $h->run('RECORDED ANSWERS, EVERY READER: ' . $name . ' IN ANY REQUEST THAT READS A CHANGE', function (Harness $h) use ($make, $marked, $text, $words): void {
            $f = $make($h, $marked ? 1 : 0);
            $token = basename((string) $f['verb']('share.create', $f['owner']['auth'] + ['change_id' => $f['id']])['url']);
            $turn = (int) $f['db']->selectOne('SELECT MAX(id) AS id FROM turns')['id'];
            $ask = $f['owner']['auth'] + ['change_id' => $f['id'], 'conversation_id' => $f['conversation'], 'turn_id' => $turn, 'offset' => 0, 'month' => gmdate('Y-m', $f['clock']->now())];
            $read = [];

            foreach (Protocol::VERBS as $verb) {
                if (preg_match('/\.(show|list|export|receipt|log|report|view|summary|events|detail|attention|profile|outside|patch|preview|undo_check)$/', $verb) !== 1) {
                    continue;
                }

                try {
                    $answer = $text($f['verb']($verb, $verb === 'share.view' ? ['token' => $token] : $ask));
                } catch (Throwable) {
                    continue;
                }

                if (str_contains($answer, $words)) {
                    $read[] = $verb;
                    $h->assertSame($marked, preg_match('/"recorded":1\b|recorded answer/i', $answer) === 1, $verb);
                }
            }

            // change.report has the words of published changes only: see the month report above.
            foreach (['change.list', 'change.show', 'change.receipt', 'conversation.export', 'conversation.show', 'share.view', 'turn.events'] as $verb) {
                $h->assertTrue(in_array($verb, $read, true), $verb . ' was asked and gave the words: ' . implode(', ', $read));
            }
        });
    }
};
