<?php

declare(strict_types=1);

use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A search description of a page that offers something says where, and is not the page's first
 * sentence again; a link a plan writes has the page's whole address. Website and AI stood in for.
 */
return static function (Harness $h): void {
    $words = 'We cut lawns and keep them neat all year. Based in Larkfield, we visit weekly.';
    $opening = 'We cut lawns and keep them neat all year.';
    $placed = 'Weekly lawn care for gardens in Larkfield, with a free quote before any work starts.';
    $bare = 'Weekly lawn care for your garden, with a free quote before any work starts at all.';

    /** @param callable(array<string, mixed>, int): string $answer */
    $setUp = static function (Harness $h, string $ref, string $old, callable $answer, string $place) use ($words): array {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);

        $f['handler']->useContentTransport(static function (string $url, string $body) use ($old, $words): array {
            $d = json_decode($body, true);
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];

            if ($d['op'] === 'things') {
                return $say(200, ['items' => [
                    ['id' => 1, 'type' => 'page', 'title' => 'Lawn care', 'url' => 'https://site.example/services/lawn-care/', 'words' => $words, 'excerpt' => '', 'links' => []],
                ], 'pictures' => [], 'others' => [], 'total' => 1]);
            }

            return $say(200, ['item' => ['ref' => (string) ($d['ref'] ?? ''), 'type' => 'page', 'id' => 1, 'field' => basename((string) ($d['ref'] ?? '')), 'title' => 'Lawn care',
                'url' => 'https://site.example/services/lawn-care/', 'builder' => '', 'value' => $old]]);
        });
        $ai = new ArrayObject(['asked' => [], 'prompts' => []]);
        $f['handler']->useImprove(null, null, static function (string $prompt, string $folder, ?Closure $onEvent = null) use ($ai, $answer): array {
            $things = json_decode(substr($prompt, (int) strpos($prompt, "\n\n[") + 2), true);
            $ai['asked'] = [...$ai['asked'], $things];
            $ai['prompts'] = [...$ai['prompts'], $prompt];

            return ['text' => json_encode([$things[0]['ref'] => $answer($things[0], count($ai['asked']))])];
        });
        $f['handler']->planLauncher = static fn (int $plan): bool => true;
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'site'])['id'];
        $reply = "GROUP: A | a\nEACH: Write.\nITEMS: $ref\n$place";
        $plan = $f['call']('planKeep', [$chat, 'My site', 'Improve my SEO.', PlanReply::parse($reply), [], 0, PlanReply::place($reply)]);
        $f['client']->call('plan.run', $f['owner']['auth'] + ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $kept = array_column($f['db']->select('SELECT after_value FROM change_content'), 'after_value');

        return [$ai, $kept];
    };

    $h->run('PLACE: A DESCRIPTION WITH NO PLACE GOES BACK ONCE WITH THE REASON', function (Harness $h) use ($setUp, $bare, $placed): void {
        [$ai, $kept] = $setUp($h, 'page/1/search_description', '', static fn (array $t, int $turn): string => $turn === 1 ? $bare : $placed, 'PLACE: Larkfield, Nowhereville | page/1');

        $h->assertSame(['Larkfield'], $ai['asked'][0][0]['place'] ?? null, 'Only a place the site names: ' . json_encode($ai['asked'][0]));
        $h->assertContains('where this is offered', (string) ($ai['asked'][1][0]['refused'] ?? ''));
        $h->assertSame([$placed], $kept);
    });

    $h->run('PLACE: THE FIRST SENTENCE AGAIN GOES BACK ONCE; STILL SO THE SECOND TIME, IT IS KEPT AND NOT LOST', function (Harness $h) use ($setUp, $opening): void {
        [$ai, $kept] = $setUp($h, 'page/1/search_description', '', static fn (): string => $opening, 'PLACE: Larkfield | page/1');

        $h->assertSame(2, count($ai['asked']));
        $h->assertSame([$opening], $kept);
    });

    $h->run('PLACE: A SITE WITH NO PLACE, OR A PAGE THAT OFFERS NOTHING, IS ASKED ONCE', function (Harness $h) use ($setUp, $bare): void {
        foreach (['', 'PLACE: Larkfield | page/9', 'PLACE: Atlantis | page/1'] as $place) {
            [$ai, $kept] = $setUp($h, 'page/1/search_description', '', static fn (): string => $bare, $place);

            $h->assertSame([1, [$bare]], [count($ai['asked']), $kept], $place);
        }
    });

    $h->run('PLAN LINKS: A NEW LINK HAS THE PAGE\'S WHOLE ADDRESS AS THE SITE LISTS IT', function (Harness $h) use ($setUp): void {
        [, $kept] = $setUp($h, 'page/1/content', '<p>See our work.</p>', static fn (): string => '<p>See our <a href="/lawn-care/">work</a>.</p>', '');

        $h->assertSame(['<p>See our <a href="/services/lawn-care/">work</a>.</p>'], $kept);
    });

    $h->run('PLAN LINKS: AN OLD LINK THAT ONLY STARTS THE SAME DOES NOT STOP THE NEW ONE BEING MADE WHOLE', function (Harness $h) use ($setUp): void {
        $old = '<p>See our <a href="/lawn-care-tips/">tips</a>.</p>';
        [, $kept] = $setUp($h, 'page/1/content', $old, static fn (): string => $old . '<p><a href="/lawn-care?x=1">Work</a></p>', '');

        $h->assertSame([$old . '<p><a href="/services/lawn-care/?x=1">Work</a></p>'], $kept);
    });

    $h->run('PLACE: A NAME INSIDE A LONGER WORD IS NOT THE PLACE', function (Harness $h) use ($setUp, $bare): void {
        foreach (['Lark', 'field'] as $part) {
            [$ai] = $setUp($h, 'page/1/search_description', '', static fn (): string => $bare, "PLACE: $part | page/1");

            $h->assertSame(1, count($ai['asked']), $part);
        }
    });
};
