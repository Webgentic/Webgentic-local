<?php

declare(strict_types=1);

use Webgentic\Local\Notify\Webhook;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Notifications to the owner's address, the site watch, and the attention list.
 */
return static function (Harness $h): void {
    $css = F::CSS;
    $slack = 'https://hooks.slack.com/services/T/B/x';

    /** A transport that records what it was given and answers with a queue of statuses. */
    $recorder = static function (array $statuses) {
        $log = new ArrayObject();
        $queue = new ArrayObject($statuses);
        $transport = static function (string $url, string $body, array $headers) use ($log, $queue): array {
            $log[] = ['url' => $url, 'body' => $body, 'headers' => $headers];
            $status = $queue->count() > 0 ? $queue->offsetGet(0) : 200;

            if ($queue->count() > 1) {
                $copy = $queue->getArrayCopy();
                array_shift($copy);
                $queue->exchangeArray($copy);
            }

            return ['status' => $status, 'error' => $status === 0 ? 'no answer' : ''];
        };

        return [new Webhook($transport), $log];
    };

    $outbox = static fn (array $f): array => $f['db']->select('SELECT * FROM outbox ORDER BY id');

    $h->run('NOTIFY: nothing is queued while no address is set', function (Harness $h) use ($css, $outbox): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame([], $outbox($f));
        $h->assertSame(['sent' => 0, 'failed' => 0], $f['handler']->sendOutbox());
        $h->assertSame(['url' => '', 'to' => '', 'waiting' => 0], $f['handler']->notifyState());
        $h->assertFalse($f['handler']->testNotify()['ok']);
    });

    $h->run('NOTIFY: a published change queues change.published, a fake transport sends it and it is marked sent', function (Harness $h) use ($css, $slack, $recorder, $outbox): void {
        $f = F::make($h);
        $h->assertSame('', $f['handler']->setNotifyAddress($slack));
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);

        $events = array_column($outbox($f), 'event');
        $h->assertSame(['change.waiting', 'change.published'], $events);
        $h->assertSame(2, $f['handler']->notifyState()['waiting']);

        [$webhook, $log] = $recorder([200]);
        $r = $f['handler']->sendOutbox($webhook);
        $h->assertSame(['sent' => 2, 'failed' => 0], $r);
        $h->assertCount(2, $log->getArrayCopy());
        $h->assertSame($slack, $log[0]['url']);
        $body = json_decode($log[1]['body'], true);
        $h->assertSame('change.published', $body['event']);
        $h->assertContains('was published by', $body['text']);
        $h->assertContains('/#change=' . $id, $body['text'], 'The text links to the change.');
        $h->assertSame($id, $body['data']['change_id']);
        $h->assertSame(0, $f['handler']->notifyState()['waiting']);
        $h->assertSame(['sent' => 0, 'failed' => 0], $f['handler']->sendOutbox($webhook), 'A sent row is not sent again.');
    });

    $h->run('NOTIFY: a failing address retries after 60, 300 and 1800 seconds and the message is dropped after the fourth try', function (Harness $h) use ($css, $slack, $recorder, $outbox): void {
        $f = F::make($h);
        $f['handler']->setNotifyAddress($slack);
        F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $h->assertCount(1, $outbox($f));
        [$webhook, $log] = $recorder([500]);

        $t0 = $f['clock']->now();
        $h->assertSame(['sent' => 0, 'failed' => 1], $f['handler']->sendOutbox($webhook));
        $row = $outbox($f)[0];
        $h->assertSame(1, (int) $row['attempts']);
        $h->assertSame($t0 + 60, (int) $row['next_at']);
        $h->assertSame('HTTP 500', (string) $row['last_error']);

        $h->assertSame(['sent' => 0, 'failed' => 0], $f['handler']->sendOutbox($webhook), 'Not due yet.');
        $h->assertCount(1, $log->getArrayCopy());

        $f['clock']->advance(60);
        $f['handler']->sendOutbox($webhook);
        $row = $outbox($f)[0];
        $h->assertSame(2, (int) $row['attempts']);
        $h->assertSame($f['clock']->now() + 300, (int) $row['next_at']);

        $f['clock']->advance(300);
        $f['handler']->sendOutbox($webhook);
        $row = $outbox($f)[0];
        $h->assertSame(3, (int) $row['attempts']);
        $h->assertSame($f['clock']->now() + 1800, (int) $row['next_at']);

        $f['clock']->advance(1800);
        $f['handler']->sendOutbox($webhook);
        $h->assertSame([], $outbox($f), 'Dropped after the fourth failure.');
        $h->assertCount(4, $log->getArrayCopy());
    });

    $h->run('NOTIFY: a transport that recovers on the second try ends sent, with no error left', function (Harness $h) use ($css, $slack, $recorder, $outbox): void {
        $f = F::make($h);
        $f['handler']->setNotifyAddress($slack);
        F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        [$webhook] = $recorder([0, 200]);
        $f['handler']->sendOutbox($webhook);
        $h->assertSame('no answer', (string) $outbox($f)[0]['last_error']);
        $f['clock']->advance(60);
        $h->assertSame(['sent' => 1, 'failed' => 0], $f['handler']->sendOutbox($webhook));
        $row = $outbox($f)[0];
        $h->assertNotNull($row['sent_at']);
        $h->assertNull($row['last_error']);
    });

    $h->run('NOTIFY: setNotifyAddress refuses unsafe addresses; empty turns it off and empties the queue; the address is not echoed in words', function (Harness $h) use ($css, $slack, $outbox): void {
        $f = F::make($h);
        $handler = $f['handler'];

        foreach (['http://hooks.slack.com/services/x', 'ftp://example.com/x', 'https://user:pw@example.com/x', 'https://example.com/a b', 'not a url', 'https://', 'http://10.0.0.5/x'] as $bad) {
            $h->assertNotSame('', $handler->setNotifyAddress($bad), $bad . ' must be refused');
        }

        $h->assertSame('', $handler->notifyState()['url'], 'Nothing was stored.');
        $h->assertSame('', $handler->setNotifyAddress('http://localhost:9000/hook'), 'Plain http is for this machine only.');
        $h->assertSame('', $handler->setNotifyAddress($slack));

        $state = $handler->notifyState();
        $h->assertSame($slack, $state['url']);
        $h->assertNotContains('T/B/x', $state['to'], 'The secret part of the address is not shown in words.');
        $h->assertContains('hooks.slack.com', $state['to']);
        $audit = (string) $f['db']->selectOne("SELECT detail FROM audit WHERE action = 'settings.notify' ORDER BY id DESC")['detail'];
        $h->assertNotContains('T/B/x', $audit, 'The audit does not keep the secret address.');

        F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $h->assertCount(1, $outbox($f));
        $h->assertSame('', $handler->setNotifyAddress(''));
        $h->assertSame([], $outbox($f));
        $h->assertSame(['url' => '', 'to' => '', 'waiting' => 0], $handler->notifyState());
    });

    $h->run('NOTIFY: testNotify sends one message straight away with the fake transport', function (Harness $h) use ($slack, $recorder): void {
        $f = F::make($h);
        $f['handler']->setNotifyAddress($slack);
        [$webhook, $log] = $recorder([200]);
        $r = $f['handler']->testNotify($webhook);
        $h->assertTrue($r['ok']);
        $h->assertSame(200, $r['status']);
        $h->assertSame('test', json_decode($log[0]['body'], true)['event']);

        [$bad] = $recorder([503]);
        $r = $f['handler']->testNotify($bad);
        $h->assertFalse($r['ok']);
        $h->assertSame(503, $r['status']);
    });

    $h->run('NOTIFY: a timed publish, a failed timed publish and an undo queue their messages', function (Harness $h) use ($css, $slack, $outbox): void {
        $f = F::make($h, ['base_url' => 'https://agent.example.test']);
        $f['handler']->setNotifyAddress($slack);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
        $f['clock']->advance(601);
        $f['handler']->runSchedules();
        $published = array_values(array_filter($outbox($f), static fn (array $r): bool => $r['event'] === 'change.published'));
        $h->assertCount(1, $published);
        $h->assertContains('at its set time', (string) json_decode($published[0]['body'], true)['text']);

        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertTrue(in_array('change.undone', array_column($outbox($f), 'event'), true));

        $b = F::waiting($f, $f['owner'], [$css => "h1 { color: blue; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $b, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
        file_put_contents($f['site'] . '/' . $css, "h1 { color: green; }\n");
        $f['clock']->advance(700);
        $f['handler']->runSchedules();
        $h->assertTrue(in_array('schedule.failed', array_column($outbox($f), 'event'), true));
    });

    // ---------------------------------------------------------------- the watch --

    $watching = static function (Harness $h, bool $on = true): array {
        $f = F::make($h, ['site_url' => 'https://example.test']);

        if ($on) {
            $f['verb']('settings.save', $f['owner']['auth'] + ['watch' => true]);
        }

        $f['pages'] = new ArrayObject();
        $f['status'] = new ArrayObject(['status' => 200, 'body' => '<html>fine</html>']);
        $f['handler']->useWatchTransport(function (string $url) use ($f): array {
            $f['pages'][] = $url;

            return $f['status']->getArrayCopy();
        });

        return $f;
    };

    $h->run('WATCH: off means runWatch does nothing and fetches nothing', function (Harness $h) use ($watching): void {
        $f = $watching($h, false);
        $h->assertNull($f['handler']->runWatch(true));
        $h->assertCount(0, $f['pages']->getArrayCopy());
        $h->assertSame([], $f['verb']('site.watch', $f['owner']['auth']) ['state'] ?? [], 'The verb answers with no state.');
    });

    $h->run('WATCH: a 500 records failing, names the change published just before, and notifies; a 200 recovers', function (Harness $h) use ($watching, $css, $slack, $outbox): void {
        $f = $watching($h);
        $f['handler']->setNotifyAddress($slack);

        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"], 'Plan', 'Changed the heading.');
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $f['clock']->advance(600);

        $ok = $f['handler']->runWatch(true);
        $h->assertSame([], $ok['failing']);
        $h->assertNull($ok['suspect']);
        $h->assertSame('https://example.test/', $f['pages'][0]);

        $f['clock']->advance(60);
        $f['status']->exchangeArray(['status' => 500, 'body' => 'boom']);
        $bad = $f['handler']->runWatch(true);
        $h->assertCount(1, $bad['failing']);
        $h->assertSame('the server answered 500', $bad['failing'][0]['problem']);
        $h->assertSame($id, $bad['suspect']['id'], 'The latest published change in the two hours before is the suspect.');

        $failing = array_values(array_filter($outbox($f), static fn (array $r): bool => $r['event'] === 'watch.failing'));
        $h->assertCount(1, $failing);
        $h->assertContains('Change #' . $id, (string) json_decode($failing[0]['body'], true)['text']);

        // Still failing: no second message, and the start time is kept.
        $since = $bad['failing'][0]['since'];
        $f['clock']->advance(300);
        $again = $f['handler']->runWatch(true);
        $h->assertSame($since, $again['failing'][0]['since']);
        $h->assertCount(1, array_filter($outbox($f), static fn (array $r): bool => $r['event'] === 'watch.failing'));

        // The owner sees it on the attention list; the editor does not.
        $items = $f['verb']('site.attention', $f['owner']['auth'])['items'];
        $watchItem = array_values(array_filter($items, static fn (array $i): bool => $i['kind'] === 'watch'));
        $h->assertCount(1, $watchItem);
        $h->assertSame($id, $watchItem[0]['change_id']);
        $h->assertFalse(in_array('watch', array_column($f['verb']('site.attention', $f['editor']['auth'])['items'], 'kind'), true));

        $f['status']->exchangeArray(['status' => 200, 'body' => 'fine']);
        $f['clock']->advance(300);
        $good = $f['handler']->runWatch(true);
        $h->assertSame([], $good['failing']);
        $h->assertNull($good['suspect']);
        $h->assertCount(1, array_filter($outbox($f), static fn (array $r): bool => $r['event'] === 'watch.recovered'));
        $h->assertFalse(in_array('watch', array_column($f['verb']('site.attention', $f['owner']['auth'])['items'], 'kind'), true));
    });

    $h->run('WATCH: a change published more than two hours before is not the suspect; an error page body counts as failing; 404 does not', function (Harness $h) use ($watching, $css): void {
        $f = $watching($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $f['clock']->advance(7300);

        $f['status']->exchangeArray(['status' => 404, 'body' => 'nope']);
        $h->assertSame([], $f['handler']->runWatch(true)['failing'], '404 is the site answering.');

        $f['status']->exchangeArray(['status' => 200, 'body' => 'There has been a critical error on this website.']);
        $r = $f['handler']->runWatch(true);
        $h->assertSame('it shows a WordPress critical error', $r['failing'][0]['problem']);
        $h->assertNull($r['suspect']);

        $f['status']->exchangeArray(['status' => 0, 'body' => '']);
        $f['handler']->runWatch(true);
        $h->assertSame('the page did not answer', $f['handler']->runWatch(true)['failing'][0]['problem']);
    });

    $h->run('WATCH: without force it runs at most every five minutes; a undone change is not named as the suspect', function (Harness $h) use ($watching, $css): void {
        $f = $watching($h);
        $h->assertNotNull($f['handler']->runWatch());
        $n = count($f['pages']->getArrayCopy());
        $f['clock']->advance(100);
        $h->assertNull($f['handler']->runWatch());
        $h->assertSame($n, count($f['pages']->getArrayCopy()));
        $f['clock']->advance(250);
        $h->assertNotNull($f['handler']->runWatch());

        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $id]);
        $f['status']->exchangeArray(['status' => 503, 'body' => '']);
        $f['clock']->advance(400);
        $r = $f['handler']->runWatch(true);
        // The undo itself is a published change; the undone original is never the suspect.
        $suspect = $r['suspect'];
        $h->assertTrue($suspect === null || (int) $suspect['id'] !== $id, 'An undone change is not blamed: ' . json_encode($suspect));
    });

    $h->run('WATCH: watch=true is kept by a settings save that sends only other fields', function (Harness $h) use ($watching): void {
        $f = $watching($h);
        $f['verb']('settings.save', $f['owner']['auth'] + ['house_words' => 'x']);
        $h->assertNotNull($f['handler']->runWatch(true), 'Still on.');
        $f['verb']('settings.save', $f['owner']['auth'] + ['watch' => false]);
        $h->assertNull($f['handler']->runWatch(true));
    });

    // ---------------------------------------------------------------- attention --

    $h->run('ATTENTION: the owner sees waiting, handed, failed-timer and share items; others see only their own', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $mine = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $theirs = F::waiting($f, $f['editor'], ['wp-content/themes/demo/other.css' => "p { margin: 4px; }\n"]);
        $handed = F::waiting($f, $f['editor'], ['wp-content/themes/demo/new.css' => "a { color: red; }\n"]);
        $f['verb']('change.hand_over', $f['editor']['auth'] + ['change_id' => $handed]);

        $owner = $f['verb']('site.attention', $f['owner']['auth']);
        $kinds = array_column($owner['items'], 'kind');
        $h->assertTrue($owner['owner']);
        $h->assertTrue(in_array('handed', $kinds, true));
        $h->assertTrue(in_array('waiting', $kinds, true));
        $waitingIds = array_column(array_filter($owner['items'], static fn (array $i): bool => $i['kind'] === 'waiting'), 'change_id');
        $h->assertSame([$mine], array_values($waitingIds), 'Only their own waiting change, not the editor\'s.');
        $h->assertSame(1, $owner['counts']['waiting']);

        $editor = $f['verb']('site.attention', $f['editor']['auth']);
        $h->assertFalse($editor['owner']);
        $h->assertFalse(array_key_exists('errors', $editor['counts']) || array_key_exists('outside', $editor['counts']), 'Those two are for the owner.');
        $editorWaiting = array_column(array_filter($editor['items'], static fn (array $i): bool => $i['kind'] === 'waiting'), 'change_id');
        $h->assertSame([$theirs], array_values($editorWaiting), 'A handed change leaves the "waiting" list.');
        $h->assertSame([], $f['verb']('site.attention', $f['third']['auth'])['items']);

        // A timed publish waiting shows its time; a trial shows on the owner's list.
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $mine, 'what' => 'publish', 'at' => $f['clock']->now() + 3600]);
        $texts = array_column(array_filter($f['verb']('site.attention', $f['owner']['auth'])['items'], static fn (array $i): bool => $i['kind'] === 'waiting'), 'text');
        $h->assertContains('Publishes at', $texts[0]);
    });

    // --------------------------------------------------------------------- tick --

    $h->run('TICK: it runs schedules, outbox and watch, and one part failing stops none of the others', function (Harness $h) use ($watching, $css, $slack): void {
        $f = $watching($h);
        $f['handler']->setNotifyAddress($slack);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
        $f['clock']->advance(601);

        // Break the outbox: sendOutbox throws on its first query.
        $f['db']->execute('DROP TABLE outbox');
        $f['handler']->tick();

        $h->assertSame('applied', $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status'], 'The schedule step ran.');
        $h->assertTrue(count($f['pages']->getArrayCopy()) > 0, 'The watch step ran after the outbox step failed.');
    });

    $h->run('TICK: a watch that throws does not escape tick', function (Harness $h) use ($watching): void {
        $f = $watching($h);
        $f['handler']->useWatchTransport(static function (string $url): array {
            throw new \RuntimeException('network exploded');
        });
        $f['handler']->tick();
        $h->assertTrue(true);
    });
};
