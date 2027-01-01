<?php

declare(strict_types=1);

use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * New words a plan may not keep are asked for once more, with the reason, and then given up.
 * Website and AI stood in for.
 */
return static function (Harness $h): void {
    $old = '<p>A low table for the living room.</p>';
    $money = '<p>A low table for the living room, now £20 off.</p>';
    $fine = '<p>A low table with room for a cup and a book.</p>';

    /** @param callable(array<string, mixed>, int): string $answer */
    $setUp = static function (Harness $h, callable $answer, string $also = '', string $ref = 'product/1/content') use ($old): array {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        // A page kept in a file, for the tests that name one.
        $h->writeFile($f['site'] . '/wp-content/themes/demo/page.php', "<p>We mow lawns.</p>\n");

        $f['handler']->useContentTransport(static function (string $url, string $body) use ($old, $also): array {
            $d = json_decode($body, true);
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];

            if ($d['op'] === 'things') {
                return $say(200, ['items' => [['id' => 1, 'type' => 'product', 'title' => 'Alder Table', 'url' => 'https://site.example/product/alder/',
                    'words' => trim(strip_tags($old) . ' ' . $also), 'excerpt' => '', 'links' => []]], 'pictures' => [], 'others' => [], 'total' => 1]);
            }

            return $say(200, ['item' => ['ref' => 'product/1/content', 'type' => 'product', 'id' => 1, 'field' => 'content', 'title' => 'Alder Table',
                'url' => 'https://site.example/product/alder/', 'builder' => '', 'value' => $old]]);
        });
        $ai = new ArrayObject(['asked' => [], 'prompts' => []]);
        $f['handler']->useImprove(null, null, static function (string $prompt, string $folder, ?Closure $onEvent = null) use ($ai, $answer): array {
            $things = json_decode(substr($prompt, (int) strpos($prompt, "\n\n[") + 2), true);
            $ai['asked'] = [...$ai['asked'], $things];
            $ai['prompts'] = [...$ai['prompts'], $prompt];

            return ['text' => json_encode([$things[0]['ref'] => $answer($things[0], count($ai['asked']))])];
        });
        $f['handler']->planLauncher = static fn (int $plan): bool => true;
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];
        $plan = $f['call']('planKeep', [$chat, 'My shop', 'What is wrong with my shop?', PlanReply::parse("GROUP: A | a\nEACH: Write.\nITEMS: $ref")]);
        $run = static function () use ($f, $plan): array {
            $f['client']->call('plan.run', $f['owner']['auth'] + ['plan_id' => $plan['id']]);
            $f['handler']->runPlan($plan['id']);
            $show = static fn (array $more = []): array => $f['client']->call('plan.show', $f['owner']['auth'] + ['plan_id' => $plan['id']] + $more);

            return $show() + $show(['group_id' => $plan['groups'][0]['id']]);
        };

        return [$f, $ai, $run];
    };

    $h->run('PLAN: REFUSED WORDS ARE ASKED FOR ONCE MORE, WITH THE REASON AND WHAT STOOD THERE', function (Harness $h) use ($setUp, $old, $money, $fine): void {
        [$f, $ai, $run] = $setUp($h, static fn (array $thing, int $turn): string => $turn === 1 ? $money : $fine);
        $now = $run();

        $h->assertSame(2, count($ai['asked']), json_encode($now));
        $h->assertTrue(!isset($ai['asked'][0][0]['refused']));
        $h->assertContains('new amount of money', (string) ($ai['asked'][1][0]['refused'] ?? ''));
        $h->assertSame($old, $ai['asked'][1][0]['now']);
        $h->assertContains('A thing with "refused"', $ai['prompts'][1]);
        $h->assertSame([1, 0], [$now['counts']['review'] ?? 0, $now['counts']['failed'] ?? 0], json_encode($now));
        $h->assertSame([['after_value' => $fine]], $f['db']->select('SELECT after_value FROM change_content'));
        $h->assertTrue(!str_contains((string) json_encode($now), 'amount of money'), 'A thing that was made says no reason: ' . json_encode($now));
    });

    $h->run('PLAN: WORDS ABOUT THE NAME OF A THING ARE NOT KEPT, AND ASKED FOR ONCE MORE', function (Harness $h) use ($setUp, $fine): void {
        foreach (['<p>A coffee table with oak in its name and a wide top.</p>', '<p>As the name suggests, this is oak.</p>', '<p>A low table. Its name tells you the wood.</p>', '<p>A stool, going by its name in walnut.</p>'] as $told) {
            [$f, $ai, $run] = $setUp($h, static fn (array $thing, int $turn): string => $turn === 1 ? $told : $fine);
            $now = $run();

            $h->assertSame(2, count($ai['asked']), $told);
            $h->assertContains('speaks of its name', (string) ($ai['asked'][1][0]['refused'] ?? ''), $told);
            $h->assertSame([['after_value' => $fine]], $f['db']->select('SELECT after_value FROM change_content'), $told);
        }

        foreach (['<p>A low table named after the alder tree.</p>', '<p>A name plate for the front door, with your family name.</p>'] as $good) {
            [, $ai, $run] = $setUp($h, static fn (): string => $good);
            $run();
            $h->assertSame(1, count($ai['asked']), $good);
        }
    });

    $h->run('PLAN: REFUSED TWICE, IT FAILS WITH ITS REASON AND IS NOT ASKED A THIRD TIME', function (Harness $h) use ($setUp, $money): void {
        [$f, $ai, $run] = $setUp($h, static fn (): string => $money);
        $now = $run();

        $h->assertSame(2, count($ai['asked']), json_encode($now));
        $h->assertSame([0, 1], [$now['counts']['review'] ?? 0, $now['counts']['failed'] ?? 0], json_encode($now));
        $h->assertContains('new amount of money', (string) json_encode($now));
        $h->assertSame([], $f['db']->select('SELECT after_value FROM change_content'));
    });

    $h->run('PLAN: LEFT OUT THE SECOND TIME, IT FAILS WITH THE FIRST REASON', function (Harness $h) use ($setUp, $money): void {
        [, $ai, $run] = $setUp($h, static fn (array $thing, int $turn): string => $turn === 1 ? $money : '');
        $now = $run();

        $h->assertSame([2, 1], [count($ai['asked']), $now['counts']['failed'] ?? 0], json_encode($now));
        $h->assertContains('new amount of money', (string) json_encode($now));
    });

    $h->run('PLAN: A WORKER THAT DIES BEFORE THE SECOND ASKING LEAVES IT WAITING, AND IT IS STILL ASKED ONLY ONCE MORE', function (Harness $h) use ($setUp, $money): void {
        [$f, $ai, $run] = $setUp($h, static function (array $thing, int $turn) use ($money): string {
            if ($turn === 2) {
                throw new \RuntimeException('The worker dies.');
            }

            return $money;
        });
        $now = $run();

        $h->assertSame([1, 0], [$now['rest'], $now['counts']['failed'] ?? 0], 'It waits: ' . json_encode($now));
        $h->assertTrue(!str_contains((string) json_encode($now), 'amount of money'), 'A thing that waits says no reason: ' . json_encode($now));

        $now = $run();
        $h->assertSame([3, 1], [count($ai['asked']), $now['counts']['failed'] ?? 0], json_encode($now));
        $h->assertContains('new amount of money', (string) ($ai['asked'][2][0]['refused'] ?? ''));
    });

    $h->run('PLAN: THE SITE\'S OWN TELEPHONE NUMBER MAY BE WRITTEN, ANOTHER NUMBER MAY NOT', function (Harness $h) use ($setUp): void {
        $call = '<p>A low table. Call 01632 960482 to see it.</p>';
        [, $ai, $run] = $setUp($h, static fn (): string => $call, 'Ring us on 01632 960 482.');
        $now = $run();
        $h->assertSame([1, 1], [count($ai['asked']), $now['counts']['review'] ?? 0], json_encode($now));

        [, $ai, $run] = $setUp($h, static fn (): string => $call, 'Ring us on 01632 960 483.');
        $now = $run();
        $h->assertSame([2, 1], [count($ai['asked']), $now['counts']['failed'] ?? 0], json_encode($now));
    });

    $h->run('PLAN: A FILE REFUSED ONCE AND THEN LEFT OUT FAILS WITH THE FIRST REASON', function (Harness $h) use ($setUp): void {
        [, $ai, $run] = $setUp($h, static fn (array $thing, int $turn): ?array => $turn === 1 ? [['We mow lawns.', 'We mow lawns, £20 off.']] : null, '', 'file/wp-content/themes/demo/page.php');
        $now = $run();

        $h->assertSame([2, 1], [count($ai['asked']), $now['counts']['failed'] ?? 0], json_encode($now));
        $h->assertContains('new amount of money', (string) json_encode($now));
    });

    $h->run('PLAN: WHAT THE SECRET SCAN REFUSED IS NOT ASKED FOR AGAIN', function (Harness $h) use ($setUp): void {
        $key = 'AKIA' . 'IOSFODNN7EXAMPLQ';
        [, $ai, $run] = $setUp($h, static fn (): string => "<p>The key is aws_access_key_id = $key here.</p>");
        $now = $run();

        $h->assertSame([1, 1], [count($ai['asked']), $now['counts']['failed'] ?? 0], json_encode($now));
    });
};
