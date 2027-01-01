<?php

declare(strict_types=1);

use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A description for a picture reaches the pages that show it with none of their own: the plan takes
 * them in by code, fills them from the pictures' words and changes nothing else. Website and AI
 * stood in for.
 */
return static function (Harness $h): void {
    $img = static fn (int $id, string $alt = '', string $size = '-300x200'): string
        => "<!-- wp:image {\"id\":$id} -->\n<figure class=\"wp-block-image\"><img src=\"https://site.example/up/p$id$size.jpg\" alt=\"$alt\" class=\"wp-image-$id\"/></figure>\n<!-- /wp:image -->";

    $pages = [
        // Two of the pictures, and words that stay.
        5 => "<p>Our work.</p>\n" . $img(11) . "\n" . $img(12, '', ''),
        // Its own words: left alone.
        6 => $img(11, 'My own words'),
        // By its address only, with no number.
        7 => '<p><img src="/up/p12-1024x768.jpg"> and <!-- <img src="/up/p11.jpg"> --></p>',
        // A number brought from another site: another file, so it is not this picture.
        8 => '<p><img src="https://site.example/up/other.jpg" class="wp-image-11" alt=""></p>',
    ];

    $setUp = static function (Harness $h, array $pages): array {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        $site = new ArrayObject(['attachment/11/alt' => '', 'attachment/12/alt' => '']);

        foreach ($pages as $id => $content) {
            $site["page/$id/content"] = $content;
        }

        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site, $pages): array {
            $d = json_decode($body, true);
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];

            if ($d['op'] === 'things') {
                if (isset($site['down'])) {
                    return $say(500, ['error' => 'down']);
                }

                $items = [];

                foreach (array_keys($pages) as $id) {
                    // As the plugin tells it: the pictures of the page with no description.
                    preg_match_all('/<img\b[^>]*>/', preg_replace('/<!-- <img.*?-->/', '', $site["page/$id/content"]), $tags);
                    $bare = [];

                    foreach ($tags[0] as $tag) {
                        if (!preg_match('/alt="[^"]+"/', $tag)) {
                            preg_match('/src="([^"]+)"/', $tag, $src);
                            $bare[] = ['src' => $src[1], 'id' => preg_match('/wp-image-(\d+)/', $tag, $m) ? (int) $m[1] : 0];
                        }
                    }

                    $items[] = ['id' => $id, 'type' => 'page', 'title' => "Page $id", 'url' => "https://site.example/page-$id/", 'bare' => $bare];
                }

                $pictures = array_map(static fn (int $id): array => ['id' => $id, 'name' => "p$id", 'url' => "https://site.example/up/p$id.jpg", 'alt' => ''], [11, 12]);

                return $say(200, ['items' => $items, 'pictures' => $pictures, 'total' => count($items), 'images' => 2]);
            }

            $ref = (string) ($d['ref'] ?? '');

            if (!isset($site[$ref])) {
                return $say(404, ['error' => 'no such page content']);
            }

            if ($d['op'] === 'write') {
                $site[$ref] = $d['value'];

                return $say(200, ['sha' => hash('sha256', $d['value'])]);
            }

            [$type, $id, $field] = explode('/', $ref);

            return $say(200, ['item' => ['ref' => $ref, 'type' => $type, 'id' => (int) $id, 'field' => $field, 'title' => "Thing $id",
                'url' => "https://site.example/thing-$id/", 'builder' => '', 'value' => $site[$ref]]]);
        });

        $ai = new ArrayObject(['asked' => []]);
        $f['handler']->useImprove(null, null, static function (string $prompt, string $folder, ?Closure $onEvent = null) use ($ai): array {
            $things = json_decode(substr($prompt, (int) strpos($prompt, "\n\n[") + 2), true);
            $out = [];

            foreach ($things as $thing) {
                $ai['asked'] = [...$ai['asked'], $thing['ref']];
                $out[$thing['ref']] = str_starts_with($thing['ref'], 'attachment/11') ? 'A red bicycle' : 'A "blue" door';
            }

            return ['text' => json_encode($out)];
        });
        $f['handler']->planLauncher = static fn (int $plan): bool => true;
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];
        $call = static fn (string $verb, array $more): array => $f['client']->call($verb, $f['owner']['auth'] + $more);

        return [$f, $site, $ai, $chat, $call];
    };

    $h->run('PLAN: PICTURES DESCRIBED ARE DESCRIBED ON THE PAGES THAT SHOW THEM, ONE DRAFT FOR A PAGE, AND UNDO PUTS BOTH BACK', function (Harness $h) use ($setUp, $pages, $img): void {
        [$f, $site, $ai, $chat, $call] = $setUp($h, $pages);
        $plan = $f['call']('planKeep', [$chat, 'Pictures', 'Add a description to every picture that has none.',
            PlanReply::parse("GROUP: Picture descriptions | Screen readers need them.\nEACH: Say what it shows.\nITEMS: attachment/11/alt, attachment/12/alt")]);
        $group = $plan['groups'][0];
        $h->assertSame(4, $group['total'], json_encode($plan));
        $h->assertContains('2 pages', $group['why']);

        $call('plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $now = $call('plan.show', ['plan_id' => $plan['id']]);
        $h->assertSame(4, $now['ready'], json_encode($now));
        $h->assertSame(['attachment/11/alt', 'attachment/12/alt'], $ai['asked'], 'The AI is asked about the pictures only.');
        $h->assertSame($pages[5], $site['page/5/content'], 'Nothing before Publish.');

        $call('plan.publish', ['plan_id' => $plan['id'], 'print' => $now['print']]);
        $blue = 'A &quot;blue&quot; door';
        $h->assertSame(str_replace([$img(11), $img(12, '', '')], [$img(11, 'A red bicycle'), $img(12, $blue, '')], $pages[5]), $site['page/5/content']);
        $h->assertSame("<p><img alt=\"$blue\" src=\"/up/p12-1024x768.jpg\"> and <!-- <img src=\"/up/p11.jpg\"> --></p>", $site['page/7/content']);
        $h->assertSame([$pages[6], $pages[8]], [$site['page/6/content'], $site['page/8/content']]);
        $after = $call('plan.show', ['plan_id' => $plan['id']]);
        $h->assertSame(4, $after['live'], json_encode($after));
        $h->assertContains('on 2 pages that show the pictures now', $after['groups'][0]['why']);

        $call('plan.undo', ['plan_id' => $plan['id']]);
        $h->assertSame([$pages[5], $pages[7], '', ''], [$site['page/5/content'], $site['page/7/content'], $site['attachment/11/alt'], $site['attachment/12/alt']]);
        $h->assertSame('Screen readers need them.', $call('plan.show', ['plan_id' => $plan['id']])['groups'][0]['why'], 'Nothing is said to be on a page after Undo.');
    });

    $h->run('PLAN: A PAGE IS TAKEN IN ONCE, ALSO WHEN THE PLAN NAMED IT, AND A PICTURE LEFT OUT STAYS AS IT IS', function (Harness $h) use ($setUp, $pages, $img): void {
        [$f, $site, $ai, $chat, $call] = $setUp($h, $pages);
        $plan = $f['call']('planKeep', [$chat, 'Pictures', 'Add a description to every picture that has none.',
            PlanReply::parse("GROUP: Picture descriptions | x\nEACH: Say what it shows.\nITEMS: attachment/11/alt, page/5/content")]);
        $h->assertSame(['attachment/11/alt', 'page/5/content'], array_column($plan['groups'][0]['items'], 'ref'));
        $call('plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $now = $call('plan.show', ['plan_id' => $plan['id']]);
        $call('plan.publish', ['plan_id' => $plan['id'], 'print' => $now['print']]);

        $h->assertSame(['attachment/11/alt'], $ai['asked']);
        $h->assertSame(str_replace($img(11), $img(11, 'A red bicycle'), $pages[5]), $site['page/5/content']);
        $h->assertSame($pages[7], $site['page/7/content']);
    });

    $h->run('PLAN: A PAGE NAMED BESIDE SOMETHING ELSE IN ITS GROUP STAYS THE AI\'S TO WRITE', function (Harness $h) use ($setUp, $pages): void {
        [$f, , , $chat] = $setUp($h, $pages);
        $plan = $f['call']('planKeep', [$chat, 'Pictures', 'Tidy my pages and describe the pictures.',
            PlanReply::parse("GROUP: Tidy | x\nEACH: Tidy it.\nITEMS: attachment/11/alt, page/5/content, page/6/content")]);
        $items = array_column($plan['groups'][0]['items'], 'line', 'ref');

        $h->assertSame(['attachment/11/alt', 'page/5/content', 'page/6/content'], array_keys($items), 'Once each.');
        $h->assertSame('', $items['page/5/content'], 'The AI writes it.');
    });

    $h->run('PLAN: THE AI IS TOLD THAT THE SERVER ADDS THE PAGES SHOWING A DESCRIBED PICTURE, SO IT LISTS NONE OF THEM', function (Harness $h): void {
        $told = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(dirname(__DIR__, 2) . '/skills/plan/SKILL.md'));

        $h->assertContains('## Picture descriptions', $told);
        $h->assertContains('Do not list them, and make no group for them', $told);
    });

    $h->run('PLAN: A PAGE THAT SHOWS A DESCRIBED PICTURE KEEPS THE OTHER WORK A GROUP NAMES IT FOR, ALONE OR BESIDE OTHERS', function (Harness $h) use ($setUp, $pages): void {
        [$f, , , $chat] = $setUp($h, $pages);
        $plan = $f['call']('planKeep', [$chat, 'Pictures', 'Mend my spelling and describe the pictures.',
            PlanReply::parse("GROUP: Mend spelling mistakes | y\nEACH: Mend it.\nITEMS: page/5/content\n"
                . "GROUP: Picture descriptions | x\nEACH: Say what it shows.\nITEMS: attachment/11/alt\n"
                . "GROUP: Tidy | z\nEACH: Tidy it.\nITEMS: page/5/content, page/6/content")]);

        $h->assertSame(['Mend spelling mistakes', 'Picture descriptions', 'Tidy'], array_column($plan['groups'], 'name'), 'No group of other work is dropped.');
        $h->assertSame(['page/5/content'], array_column($plan['groups'][0]['items'], 'ref'));
        $h->assertSame(['attachment/11/alt', 'page/5/content'], array_column($plan['groups'][1]['items'], 'ref'));
        $h->assertSame(['page/5/content', 'page/6/content'], array_column($plan['groups'][2]['items'], 'ref'));
    });

    $h->run('PLAN: A COVER KEEPS A PICTURE\'S DESCRIPTION IN ITS SETTINGS TOO, ALSO WHEN IT HAD NONE, SO THE EDITOR STILL OPENS IT', function (Harness $h): void {
        $img = '<img class="wp-block-cover__image-background wp-image-11" alt="" src="https://site.example/up/p11.jpg" data-object-fit="cover"/>';
        $cover = "<!-- wp:cover {\"url\":\"https://site.example/up/p11.jpg\",\"id\":11} -->\n<div class=\"wp-block-cover\">$img</div>\n<!-- /wp:cover -->";
        $new = \Webgentic\Local\Bridge\Handler::swapPicture($cover, ['tag' => $img, 'offset' => strpos($cover, $img), 'src' => 'https://site.example/up/p11.jpg'], null, 'A "red" bicycle');

        $h->assertContains('<!-- wp:cover {"alt":"A \\u0022red\\u0022 bicycle","url":', $new);
        $h->assertContains('alt="A &quot;red&quot; bicycle"', $new);
    });

    $h->run('PLAN: A SITE THAT CANNOT BE READ FOR A MOMENT FAILS NO PAGE, AND NOTHING IS SAID OF WORDS THAT WERE WRITTEN', function (Harness $h) use ($setUp, $pages): void {
        [$f, $site, , $chat, $call] = $setUp($h, $pages);
        $plan = $f['call']('planKeep', [$chat, 'Pictures', 'Describe the pictures.',
            PlanReply::parse("GROUP: Picture descriptions | x\nEACH: Say what it shows.\nITEMS: attachment/11/alt")]);
        $call('plan.run', ['plan_id' => $plan['id']]);
        $site['down'] = true;
        $f['handler']->runPlan($plan['id']);
        $now = $call('plan.show', ['plan_id' => $plan['id']]);

        $h->assertSame(0, $now['sum']['failed'] ?? 0, json_encode($now));
        $h->assertNotContains('No description was written', (string) json_encode($now));
    });
};
