<?php

declare(strict_types=1);

use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/** A plan that takes posts off the site: back to a draft, only when ticked, and Undo puts them back. */
return static function (Harness $h): void {
    $h->run('PLAN: POSTS COME OFF THE SITE ONLY WHEN TICKED, AS DRAFTS, WITH NO WORDS FROM THE AI, AND UNDO PUTS THEM BACK', function (Harness $h): void {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        $site = new ArrayObject(['page/9/status' => 'publish', 'post/8/status' => 'draft']);

        for ($id = 1; $id <= 5; $id++) {
            $site["post/$id/status"] = 'publish';
        }

        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site): array {
            $d = json_decode($body, true);
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];
            $item = static function (string $ref) use ($site): array {
                [$type, $id, $field] = explode('/', $ref);

                return ['ref' => $ref, 'type' => $type, 'id' => (int) $id, 'field' => $field, 'title' => "News $id",
                    'url' => "https://site.example/news-$id/", 'builder' => '', 'value' => $site[$ref]];
            };

            if ($d['op'] === 'reads') {
                return $say(200, ['items' => array_map($item, array_values(array_filter($d['refs'], static fn (string $r): bool => isset($site[$r]))))]);
            }

            // Several saves in one load, as the plugin takes them: each as one alone, and the first refused stops the rest.
            if ($d['op'] === 'writes') {
                $items = [];

                foreach ($d['writes'] as $one) {
                    $ok = hash('sha256', (string) ($site[$one['ref']] ?? '')) === $one['expect'];

                    if ($ok) {
                        $site[$one['ref']] = $one['value'];
                    }

                    $items[] = ['ref' => $one['ref'], 'status' => $ok ? 200 : 409] + ($ok ? ['ok' => true, 'sha' => hash('sha256', $one['value'])] : ['ok' => false, 'error' => 'changed']);

                    if (!$ok) {
                        break;
                    }
                }

                return $say(200, ['items' => $items]);
            }

            $ref = (string) ($d['ref'] ?? '');

            if (!isset($site[$ref])) {
                return $say(404, ['error' => 'no such page content']);
            }

            if ($d['op'] !== 'write') {
                return $say(200, ['item' => $item($ref)]);
            }

            if (hash('sha256', $site[$ref]) !== $d['expect']) {
                return $say(409, ['error' => 'changed']);
            }

            $site[$ref] = $d['value'];

            return $say(200, ['sha' => hash('sha256', $d['value']), 'url' => $item($ref)['url']]);
        });
        $asked = new ArrayObject();
        $f['handler']->useImprove(null, null, static function (string $prompt) use ($asked): array {
            $asked[] = $prompt;

            return ['text' => '{}'];
        });
        $f['handler']->planLauncher = static fn (int $plan): bool => true;
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'news'])['id'];
        $verb = static function (string $name, array $more) use ($f): array {
            if ($name === 'plan.publish') {
                $more['print'] = $f['client']->call('plan.show', $f['owner']['auth'] + ['plan_id' => $more['plan_id']])['print'];
            }

            return $f['client']->call($name, $f['owner']['auth'] + $more);
        };
        $refs = implode(', ', array_map(static fn (int $n): string => "post/$n/status", [1, 2, 3, 4, 5, 8]));

        // The AI recommends it: it starts unticked all the same, and says why.
        $plan = $f['call']('planKeep', [$chat, 'Old news', 'Delete the old posts', PlanReply::parse(
            "GROUP: Take the old posts off | Old news.\nITEMS: $refs, page/9/status"
        )]);
        $group = $plan['groups'][0];
        $h->assertFalse($group['ticked']);
        $h->assertContains('Undo puts them back', (string) $group['off']);
        $id = ['plan_id' => $plan['id']];

        $verb('plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $h->assertSame([], $verb('plan.show', $id)['print'], 'Not ticked, so nothing was made ready.');

        $verb('plan.run', $id + ['groups' => [$group['id']]]);
        $f['handler']->runPlan($plan['id']);
        $shown = $verb('plan.show', $id);
        $h->assertCount(0, $asked->getArrayCopy(), 'The AI writes nothing for them.');
        $h->assertSame(1, count($shown['print']), 'One draft for the group.');
        $h->assertSame('publish', $site['post/1/status'], 'Nothing is off before Publish.');
        $said = (string) json_encode($verb('plan.show', $id + ['group_id' => $group['id']]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h->assertContains('“News 1” post, taken off', $said);
        $h->assertContains('Only a published post without a password can be taken off', $said);

        $h->assertSame(5, $shown['groups'][0]['takes'], 'The card is told to ask before they come off.');
        // Without that yes the posts stay where they are.
        $h->assertSame([], $verb('plan.publish', $id + ['sure' => true])['published']);
        $h->assertSame('publish', $site['post/1/status']);
        // Changed in chat: each post has its own file that says what happens to it, never a file of its words.
        $one = (int) array_key_first($shown['print']);
        $newer = (int) $f['call']('prepareStage', [$chat, ['files' => ['wordpress:post/3/status'], 'plan' => 'Keep news 3.', 'revise_of' => $one]]);
        $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$newer])['stage_dir'] . '/.wgl/pages';
        $h->assertSame('draft', (string) @file_get_contents($dir . '/post-3-status.txt'));
        $h->assertFalse(is_file($dir . '/post-3.html'));
        $h->assertContains("write publish to leave it on the site", (string) $f['call']('pagesEditBlock', [$newer]));
        file_put_contents($dir . '/post-3-status.txt', "publish\n");
        $f['call']('finaliseProposal', [$newer, 'News 3 stays.']);
        $f['call']('retireReplaced', [$newer]);
        $h->assertSame(4, $verb('plan.show', $id)['groups'][0]['takes'], 'The yes counts the posts that would come off.');
        $verb('plan.publish', $id + ['sure' => true, 'off' => true]);
        $statuses = static fn (): array => array_map(static fn (string $ref): string => $site[$ref], [
            'post/1/status', 'post/2/status', 'post/3/status', 'post/4/status', 'post/5/status', 'post/8/status', 'page/9/status',
        ]);
        $h->assertSame(['draft', 'draft', 'publish', 'draft', 'draft', 'draft', 'publish'], $statuses(), 'The posts are off; the page is not.');

        // Put back by hand in WordPress first: that is no reason to keep the others off.
        $site['post/1/status'] = 'publish';
        $verb('plan.undo', $id);
        $h->assertSame(['publish', 'publish', 'publish', 'publish', 'publish', 'draft', 'publish'], $statuses(), 'Back as they were; the one that was a draft stays one.');
    });
};
