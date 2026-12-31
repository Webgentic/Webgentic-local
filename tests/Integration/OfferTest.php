<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/** The three suggestions a new drawer opens with, and the plan made from the checks with no AI. */
return static function (Harness $h): void {
    $setUp = static function (Harness $h, bool $ai = false): array {
        $data = $h->tempDir('offer-claude');
        $agent = ['claude_binary' => $data . '/no-such-claude', 'claude_home' => $data];

        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64), 'agent' => $agent]);
        $row = static fn (int $id, string $words): array => ['id' => $id, 'type' => 'product', 'title' => "Thing $id",
            'url' => "https://site.example/?p=$id", 'words' => $words, 'length' => strlen($words), 'categories' => ['Chairs'], 'picture' => 0];
        $good = 'A solid oak stool with three legs. ' . str_repeat('It sits well in a small kitchen or a hall. ', 6);
        $f['handler']->useContentTransport(static fn (): array => ['status' => 200, 'body' => (string) json_encode([
            'ok' => true, 'next' => 0, 'total' => 3, 'search' => false, 'items' => [$row(1, ''), $row(2, ''), $row(3, $good)], 'pictures' => [],
        ])]);
        // The reader is the stand-in the suite already has for an AI that is there.
        if ($ai) {
            $f['handler']->useImprove(null, null, static fn (): array => []);
        }

        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];

        return [$f, $chat];
    };

    $h->run('OFFER: WITH NO AI A TYPED REQUEST GETS THE PLAN FROM THE CHECKS, WITH ITS WORDS KEPT AND NO RUN BUTTON', function (Harness $h) use ($setUp): void {
        [$f, $chat] = $setUp($h);
        $made = $f['client']->call('offer.plan', $f['owner']['auth'] + ['conversation_id' => $chat, 'request' => "What's wrong with my site?"]);
        $plan = $f['client']->call('plan.show', $f['owner']['auth'] + ['plan_id' => $made['plan_id']]);

        $h->assertSame(false, $plan['ai']);
        $h->assertSame('Write words for what has none', $plan['groups'][0]['name']);
        $h->assertSame(2, $plan['groups'][0]['total']);
        $h->assertContains("What's wrong with my site?", $plan['note']);
        $h->assertContains('picture', $plan['you'][0]['what']);
    });

    $h->run('OFFER: WITH AN AI A TYPED REQUEST IS LEFT TO THE AI', function (Harness $h) use ($setUp): void {
        [$f, $chat] = $setUp($h, true);
        $made = $f['client']->call('offer.plan', $f['owner']['auth'] + ['conversation_id' => $chat, 'request' => 'Change the headline']);

        $h->assertSame(['plan_id' => 0, 'words' => ''], $made);
        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM plans')['n']);
    });

    $h->run('OFFER: THREE SUGGESTIONS, THE WHOLE PLAN WITH THE SIZE THE PLAN THEN HAS, AND ONE PRESS OF ONE GROUP MAKES THAT GROUP ALONE', function (Harness $h) use ($setUp): void {
        [$f, $chat] = $setUp($h, true);
        $offers = $f['client']->call('offer.list', $f['owner']['auth'])['offers'];
        $h->assertSame(3, count($offers));
        $h->assertSame(1, preg_match('/^See the (\d+) things worth fixing$/', $offers[0]['words'], $size));

        $whole = $f['client']->call('offer.plan', $f['owner']['auth'] + ['conversation_id' => $chat, 'request' => $offers[0]['words'], 'offer' => true]);
        $h->assertSame((int) $size[1], $f['client']->call('plan.show', $f['owner']['auth'] + ['plan_id' => $whole['plan_id']])['total']);

        $one = $f['client']->call('offer.plan', $f['owner']['auth'] + ['conversation_id' => $chat, 'request' => $offers[1]['words'], 'offer' => true, 'only' => $offers[1]['only']]);
        $h->assertSame(1, count($f['client']->call('plan.show', $f['owner']['auth'] + ['plan_id' => $one['plan_id']])['groups']));
    });

    $h->run('OFFER: ANOTHER PERSON\'S CONVERSATION IS NOT GIVEN A PLAN', function (Harness $h) use ($setUp): void {
        [$f, $chat] = $setUp($h);
        $refused = FeatureFixture::refusalOf(static fn () => $f['client']->call('offer.plan', $f['editor']['auth'] + ['conversation_id' => $chat, 'request' => 'x']));

        $h->assertTrue($refused !== '');
        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM plans')['n']);
    });
};
