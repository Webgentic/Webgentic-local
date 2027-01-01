<?php

declare(strict_types=1);

use Webgentic\Local\Cms\ContentBridge;
use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A plan makes heavy library pictures lighter: the server does it, the AI is asked nothing, nothing
 * changes before Publish, a picture the website cannot do is named and not counted, and Undo puts
 * the others back. Website stood in for.
 */
return static function (Harness $h): void {
    $h->run('PLAN: A PICTURE SAVE THAT ANSWERS LATE IS SETTLED BY READING, AND SAID TRUTHFULLY', function (Harness $h): void {
        $now = 'as uploaded';
        $late = static function (string $after) use (&$now): ContentBridge {
            return new ContentBridge('https://site.example/x', str_repeat('c', 64), static function (string $url, string $body) use (&$now, $after): array {
                $d = json_decode($body, true);

                if ($d['op'] === 'write') {
                    $now = $after;

                    return ['status' => 0, 'body' => ''];
                }

                return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'item' => ['ref' => $d['ref'], 'title' => 'a.jpg', 'url' => '', 'value' => $now, 'builder' => '']])];
            });
        };

        $h->assertSame(hash('sha256', 'lighter'), $late('lighter')->write('attachment/11/weight', hash('sha256', 'as uploaded'), 'lighter'));
        $now = 'as uploaded';
        $said = $h->assertThrows(static fn () => $late('as uploaded')->write('attachment/11/weight', hash('sha256', 'as uploaded'), 'lighter'), 'did not confirm that the picture was changed');
    });

    $h->run('PLAN: A HEAVY PICTURE IS MADE LIGHTER WITH NO AI, ITS SIZES ARE SAID, AND UNDO PUTS IT BACK', function (Harness $h): void {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        $site = new ArrayObject(['attachment/11/weight' => 'as uploaded', 'attachment/13/weight' => 'as uploaded', 'loads' => 0]);
        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site): array {
            $d = json_decode($body, true);
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];

            if ($d['op'] === 'things') {
                return $say(200, ['items' => [], 'pictures' => [['id' => 11, 'name' => 'a.jpg', 'url' => 'https://site.example/up/a.jpg', 'alt' => 'A', 'bytes' => 2097152]], 'total' => 0, 'images' => 1]);
            }

            // This website takes several saves in one request. A picture is heavy work, so each has a request of its own.
            if ($d['op'] === 'writes') {
                $site['loads']++;
                $done = [];

                foreach ($d['writes'] as $one) {
                    $site[$one['ref']] = $one['value'];
                    $done[] = ['ref' => $one['ref'], 'status' => 200, 'sha' => hash('sha256', $one['value'])];
                }

                return $say(200, ['items' => $done]);
            }

            $ref = (string) ($d['ref'] ?? '');

            if (!isset($site[$ref])) {
                return $say(422, ['item' => true, 'error' => 'its file is missing']);
            }

            if ($d['op'] === 'write') {
                $site[$ref] = $d['value'];

                return $say(200, ['sha' => hash('sha256', $d['value'])]);
            }

            $light = $site[$ref] === 'lighter';

            return $say(200, ['item' => ['ref' => $ref, 'title' => 'a.jpg', 'url' => 'https://site.example/up/a.jpg', 'value' => $site[$ref], 'builder' => '',
                'bytes' => $light ? 307200 : 2097152, 'printed' => 0]]);
        });
        $f['handler']->useImprove(null, null, static function (): array {
            throw new RuntimeException('the AI is not asked about a picture');
        });
        $f['handler']->planLauncher = static fn (int $plan): bool => true;
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];
        $call = static fn (string $verb, array $more): array => $f['client']->call($verb, $f['owner']['auth'] + $more);

        $plan = $f['call']('planKeep', [$chat, 'Slow', 'Why is my shop slow? Fix it.',
            PlanReply::parse("GROUP: Lighter pictures | 2.0 MB each.\nEACH: The server does it.\nITEMS: attachment/11/weight, attachment/12/weight, attachment/13/weight")]);
        $call('plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $now = $call('plan.show', ['plan_id' => $plan['id']]);
        $h->assertSame(2, $now['ready'], json_encode($now));
        $h->assertContains('a.jpg: 2.0 MB now.', (string) json_encode($now));
        $h->assertContains('its file is missing', (string) json_encode($now));
        $h->assertSame('as uploaded', $site['attachment/11/weight'], 'Nothing before Publish.');

        $call('plan.publish', ['plan_id' => $plan['id'], 'print' => $now['print']]);
        $h->assertSame(['lighter', 'lighter'], [$site['attachment/11/weight'], $site['attachment/13/weight']]);
        $h->assertContains('2.0 MB as uploaded, 300 KB made lighter.', (string) json_encode($call('plan.show', ['plan_id' => $plan['id']])));

        $call('plan.undo', ['plan_id' => $plan['id']]);
        $h->assertSame(['as uploaded', 'as uploaded'], [$site['attachment/11/weight'], $site['attachment/13/weight']]);
        $h->assertSame(0, $site['loads'], 'A picture is never one of several in a request.');
    });
};
