<?php

declare(strict_types=1);

use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A plan in groups, made by the server. The website and the AI are stood in for; publish and
 * undo are the real ones.
 */
return static function (Harness $h): void {
    $setUp = static function (Harness $h, int $products): array {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        $site = new ArrayObject();

        for ($id = 1; $id <= $products; $id++) {
            $site["product/$id/content"] = '';
        }

        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site): array {
            $d = json_decode($body, true);
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];
            $ref = (string) ($d['ref'] ?? '');

            // A shop with categories says so; the others know neither question.
            if (isset($site['categories']) && ($d['op'] === 'categories' || $d['op'] === 'things')) {
                return $say(200, $d['op'] === 'categories' ? ['items' => $site['categories']] : ['items' => [], 'pictures' => []]);
            }

            // A website that does not answer for these, though it has them.
            if (in_array($ref, $site['down'] ?? [], true)) {
                return $say(500, ['error' => 'database is away']);
            }

            if (!isset($site[$ref])) {
                return $say(404, ['error' => 'no such page content']);
            }

            if ($d['op'] === 'write') {
                if (hash('sha256', $site[$ref]) !== $d['expect']) {
                    return $say(409, ['error' => 'changed']);
                }

                // As WooCommerce does when a plugin refuses the save: "ok", and the old words kept.
                if (in_array($ref, $site['refuses'] ?? [], true)) {
                    return $say(200, ['sha' => hash('sha256', $site[$ref])]);
                }

                $site[$ref] = $d['value'];

                return $say(200, ['sha' => hash('sha256', $d['value'])]);
            }

            [$type, $id, $field] = explode('/', $ref);

            return $say(200, ['item' => ['ref' => $ref, 'type' => $type, 'id' => (int) $id, 'field' => $field, 'title' => $field === 'name' ? $site[$ref] : "Thing $id",
                'url' => "https://site.example/?p=$id", 'builder' => '', 'value' => $site[$ref]]]);
        });

        // The AI: new words for every thing it is given, but never for product 3.
        $ai = new ArrayObject(['turns' => 0, 'during' => null, 'says' => null]);
        $f['handler']->useImprove(null, null, static function (string $prompt, string $folder, ?Closure $onEvent = null) use ($ai): array {
            $ai['turns'] = $ai['turns'] + 1;
            $ai['folder'] = $folder;
            $ai['prompt'] = $prompt;

            if ($ai['during'] !== null) {
                ($ai['during'])($ai['turns']);
            }

            // As the real runner does for each thing the AI says on its way.
            if ($onEvent !== null) {
                $onEvent([]);
            }

            if ($ai['says'] !== null) {
                return ['text' => $ai['says']];
            }

            $things = json_decode(substr($prompt, (int) strpos($prompt, "\n\n[") + 2), true);

            if (($ai['answer'] ?? null) !== null) {
                return ['text' => ($ai['answer'])($things)];
            }

            $out = [];

            foreach ($things as $thing) {
                if ($thing['ref'] !== 'product/3/content') {
                    $out[$thing['ref']] = '<p>Words for ' . $thing['title'] . '.</p>';
                }
            }

            return ['text' => "Here they are.\n" . json_encode($out)];
        });
        $f['handler']->planLauncher = static fn (int $plan): bool => true;
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];

        return [$f, $site, $ai, $chat];
    };

    $keep = static function (array $f, int $chat, string $reply): array {
        return $f['call']('planKeep', [$chat, 'My shop', 'What is wrong with my shop?', PlanReply::parse($reply)]);
    };
    $refs = static fn (int $from, int $to): string => implode(', ', array_map(static fn (int $id): string => "product/$id/content", range($from, $to)));
    // A press of Publish sends what it was shown, as the card does.
    $verb = static function (array $f, string $name, array $more, string $who = 'owner'): array {
        if ($name === 'plan.publish' && !array_key_exists('print', $more)) {
            $more['print'] = $f['client']->call('plan.show', $f[$who]['auth'] + ['plan_id' => $more['plan_id']])['print'];
        }

        return $f['client']->call($name, $f[$who]['auth'] + $more);
    };

    $h->run('PLAN: THE AI WRITES GROUPS AND A RULE, THE SERVER FILLS 1,000 ITEMS; A GROUP HOLDS 300; ONE THING ONCE; NEVER A PRICE', function (Harness $h) use ($setUp, $keep, $verb): void {
        [$f, , , $chat] = $setUp($h, 1);
        $h->assertSame([], PlanReply::parse("STEPS:\nGROUP: Old list | why\n1. A step"), 'The older list of steps is not a plan of this kind.');
        $f['handler']->planChecks['no_words'] = static fn (): array => array_map(static fn (int $id): string => "product/$id/content", range(1, 1000));
        $plan = $keep($f, $chat, "TITLE: x\nGROUP: Write the descriptions | Nothing sells without words.\nEACH: Two sentences.\nALL: no_words\n"
            . "GROUP: Better names | Found more.\nTICKED: no | It renames products.\nEACH: A clear name.\nITEMS: product/1/content, product/1/title, product/2/price, order/5/status\n"
            . "GROUP: Something | x\nALL: no_such_check");

        $h->assertSame(1002, $plan['total']);
        $h->assertSame([300, 300, 300, 100, 2], array_column($plan['groups'], 'total'));
        $h->assertSame([5, 5, 5, 5, 2], array_map(static fn (array $g): int => count($g['items']), $plan['groups']), 'The first few of each.');
        $h->assertSame(300, count($verb($f, 'plan.show', ['plan_id' => $plan['id'], 'group_id' => $plan['groups'][0]['id']])['group']['items']));
        $h->assertSame('Write the descriptions (4 of 4)', $plan['groups'][3]['name']);
        $h->assertSame(['product/1/content', 'product/1/title'], array_column($plan['groups'][4]['items'], 'ref'), 'Once in a group, and never a price or an order.');
        $h->assertFalse($plan['groups'][4]['ticked']);
        $h->assertContains('no_such_check', $plan['note']);
        $h->assertContains('was not found', FeatureFixture::refusal(static fn () => $verb($f, 'plan.show', ['plan_id' => $plan['id']], 'editor')));

        $from = hrtime(true);
        $verb($f, 'plan.show', ['plan_id' => $plan['id']]);
        $took = (hrtime(true) - $from) / 1e6;
        $h->assertTrue($took < 100, 'Asked for again and again while it is made: ' . round($took) . ' ms.');
    });

    $h->run('PLAN: A BUTTON IS TAKEN OFF ONLY BY A GROUP THAT SAYS SO; FILLER IN BRACKETS GOES WHEN THE SITE NAMES ITS SHORTCODES', function (Harness $h) use ($setUp, $keep, $verb): void {
        [$f, $site, $ai, $chat] = $setUp($h, 0);
        $page = '<p>Oak. [Write something about the finish here]</p><a href="#">Ask us</a>';
        $site['page/1/content'] = $site['page/2/content'] = $site['page/3/content'] = $site['page/4/content'] = $page;
        $asked = new ArrayObject();
        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site, $asked): array {
            $d = json_decode($body, true);
            $say = static fn (array $more): array => ['status' => 200, 'body' => (string) json_encode(['ok' => true] + $more)];

            if ($d['op'] === 'codes') {
                $asked[] = $url;

                return $say(['codes' => ['gallery']]);
            }

            [$type, $id, $field] = explode('/', (string) ($d['ref'] ?? 'page/1/content'));

            return isset($d['ref']) ? $say(['item' => ['ref' => $d['ref'], 'type' => $type, 'id' => (int) $id, 'field' => $field, 'title' => "Page $id",
                'url' => "https://site.example/?p=$id", 'builder' => '', 'value' => $site[$d['ref']]]]) : ['status' => 404, 'body' => '{"ok":false}'];
        });
        $ai['answer'] = static function (array $things): string {
            $out = [];

            foreach ($things as $thing) {
                $words = str_replace('[Write something about the finish here]', 'Oiled.', $thing['now']);
                // Pages 2, 3 and 4 come back without their button.
                $out[$thing['ref']] = in_array($thing['ref'], ['page/2/content', 'page/3/content', 'page/4/content'], true)
                    ? str_replace('<a href="#">Ask us</a>', '', $words) : str_replace('href="#"', 'href="/contact/"', $words);
            }

            return (string) json_encode($out);
        };
        $plan = $keep($f, $chat, "GROUP: Make the dead buttons work | a\nEACH: Point.\nITEMS: page/1/content, page/2/content\n"
            . "GROUP: Take the button off | b\nTICKED: no, removes | An old button.\nEACH: Remove it.\nITEMS: page/4/content\n"
            . "GROUP: State the hours | c\nTICKED: no | Confirm the hours.\nEACH: Write.\nITEMS: page/3/content");
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $items = $verb($f, 'plan.show', $id + ['group_id' => $plan['groups'][0]['id']])['group']['items'];

        $h->assertSame('', $items[0]['why'], 'The filler went and the button points at a page.');
        $h->assertContains('remove or replace a link or button', $items[1]['why']);
        $h->assertSame('https://site.example/?p=1&wgl_codes=1', $asked[0], 'Asked as a visitor loads the page being changed.');

        $verb($f, 'plan.run', $id + ['groups' => [$plan['groups'][1]['id'], $plan['groups'][2]['id']]]);
        $f['handler']->runPlan($plan['id']);
        $item = static fn (int $at): array => $verb($f, 'plan.show', $id + ['group_id' => $plan['groups'][$at]['id']])['group']['items'][0];
        $h->assertSame(['review', ''], [$item(1)['state'], $item(1)['why']], 'The group that says so took it off.');
        $h->assertContains('Takes something off: An old button.', $plan['groups'][1]['off']);
        // Unticked for another reason: that says nothing about taking a button off.
        $h->assertContains('remove or replace a link or button', $item(2)['why']);
    });

    $h->run('PLAN: PUBLISH ASKS THE WEBSITE ONCE FOR WHAT A DRAFT HOLDS, AND STILL LEAVES ALONE WHAT WAS CHANGED BY HAND', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, $site, , $chat] = $setUp($h, 6);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(1, 6));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $site['product/2/content'] = 'Written by hand.';
        $drafts = count($verb($f, 'plan.show', $id)['print']);
        $asked = new ArrayObject();

        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site, $asked): array {
            $d = json_decode($body, true);
            $asked[] = $d['op'];
            $item = static fn (string $ref): array => ['ref' => $ref, 'type' => 'product', 'id' => (int) explode('/', $ref)[1], 'field' => 'content',
                'title' => 'Thing', 'url' => 'https://site.example/', 'builder' => '', 'value' => $site[$ref]];
            $say = static fn (array $more, int $status = 200): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];

            if ($d['op'] === 'reads') {
                // Product 4 is not in the answer, so it is read by itself.
                return $say(['items' => array_map($item, array_values(array_diff($d['refs'], ['product/4/content'])))]);
            }

            if ($d['op'] === 'write') {
                if (hash('sha256', $site[$d['ref']]) !== $d['expect']) {
                    return $say(['error' => 'changed'], 409);
                }

                $site[$d['ref']] = $d['value'];

                return $say(['sha' => hash('sha256', $d['value'])]);
            }

            // A request it does not know names no page.
            if (!isset($d['ref'])) {
                return $say(['error' => 'no such page content'], 404);
            }

            return $say(['item' => $item($d['ref'])]);
        });
        $verb($f, 'plan.publish', $id + ['sure' => true]);

        $count = array_count_values($asked->getArrayCopy());
        $h->assertSame($drafts, $count['reads'] ?? 0, 'One request for each draft, however many things it holds.');
        $h->assertSame(1, $count['read'] ?? 0, 'Only the one the answer did not hold.');
        $h->assertSame('Written by hand.', $site['product/2/content']);
        $h->assertSame('<p>Words for Thing 4.</p>', $site['product/4/content']);
        $h->assertSame('<p>Words for Thing 6.</p>', $site['product/6/content']);
    });

    $h->run('PLAN: A CATEGORY IS RENAMED BY ITS OWN LINE, SAID BY ITS NAME, PUBLISHED, AND UNDONE TO THE LETTER', function (Harness $h) use ($setUp, $keep, $verb): void {
        [$f, $site, $ai, $chat] = $setUp($h, 1);
        $site['product_cat/12/name'] = 'Odds & ends';
        $site['categories'] = [['id' => 12, 'name' => 'Odds & ends']];
        $ai['answer'] = static fn (array $things): string => (string) json_encode(['product_cat/12/name' => 'Gifts & more']);
        $plan = $keep($f, $chat, "GROUP: Rename the category | Asked.\nEACH: Call it Gifts & more.\nITEMS: product_cat/12/name, post_tag/3/name, product_cat/12/slug, page/4/name");
        $h->assertSame(1, $plan['total'], 'Only the name, and only of a category.');
        $h->assertContains('Odds & ends', $plan['groups'][0]['items'][0]['label']);
        $h->assertContains('menus too', $plan['groups'][0]['why'], 'The card says where else the name changes.');
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $plan = $verb($f, 'plan.show', $id);
        $h->assertSame(1, $plan['counts']['review'] ?? 0, json_encode($plan));
        $h->assertContains('category', $plan['groups'][0]['items'][0]['label']);
        $h->assertSame('Odds & ends', $site['product_cat/12/name'], 'Nothing is live before Publish.');

        $done = $verb($f, 'plan.publish', $id);
        $h->assertSame(1, count($done['published']), json_encode($done['held']));
        $h->assertSame('Gifts & more', $site['product_cat/12/name']);

        $back = $verb($f, 'plan.undo', $id);
        $h->assertSame(1, count($back['undone']), json_encode($back['held']));
        $h->assertSame('Odds & ends', $site['product_cat/12/name']);
    });

    $h->run('PLAN: THE SERVER MAKES THE TICKED GROUPS WITH NO BROWSER; PUBLISH AND UNDO ARE ONE ACT; A HAND EDIT IS LEFT ALONE; COUNTS ARE TRUE', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, $site, $ai, $chat] = $setUp($h, 40);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(1, 32) . "\nGROUP: B | b\nTICKED: no | Ask first.\nEACH: Write.\nITEMS: " . $refs(33, 40));
        $id = ['plan_id' => $plan['id']];
        $h->assertSame('running', $verb($f, 'plan.run', $id)['state']);
        $back = static fn (): int => $verb($f, 'conversation.list', [])['carry_on'];
        $h->assertSame($chat, $back(), 'A browser opened while it is made goes back to it.');
        $f['handler']->runPlan($plan['id']);
        $h->assertSame($chat, $back(), 'And while drafts wait for Publish.');

        $plan = $verb($f, 'plan.show', $id);
        $h->assertSame('done', $plan['state']);
        $h->assertSame(['failed' => 1, 'review' => 31, 'todo' => 8], [
            'failed' => $plan['counts']['failed'] ?? 0, 'review' => $plan['counts']['review'] ?? 0, 'todo' => $plan['counts']['todo'] ?? 0,
        ], json_encode($plan['counts']) . $plan['note']);
        $h->assertSame(3, $ai['turns'], '32 things, 15 to a turn.');
        $h->assertFalse(str_starts_with($ai['folder'], $f['app']->config()->requireString('data_dir') . '/'), 'The guard refuses the program\'s own folders.');
        $h->assertSame('', $site['product/1/content'], 'Nothing is live before Publish.');

        // Written by hand since the draft was made.
        $site['product/2/content'] = '<p>By hand.</p>';
        // One call publishes a few drafts and says how many wait, so that no request runs for minutes.
        $one = $verb($f, 'plan.publish', $id + ['most' => 1]);
        $h->assertSame(2, $one['more'], json_encode($one['held']));
        $held = $verb($f, 'plan.publish', $id);
        $h->assertContains('large change', $held['held'][0]['why'], 'Asked here as for any change.');
        $done = $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertSame(3, count($one['published']) + count($held['published']) + count($done['published']), json_encode($done['held']));
        $h->assertSame('<p>Words for Thing 1.</p>', $site['product/1/content']);
        $h->assertSame('<p>By hand.</p>', $site['product/2/content'], 'Never written over.');
        $h->assertSame(30, $done['plan']['counts']['live']);
        $h->assertSame(1, $done['plan']['counts']['left_out']);

        $back = $verb($f, 'plan.undo', $id);
        $h->assertSame(3, count($back['undone']), json_encode($back['held']));
        $h->assertSame('', $site['product/32/content']);
        $h->assertSame('<p>By hand.</p>', $site['product/2/content']);
        $h->assertSame(30, $back['plan']['counts']['undone']);
    });

    $h->run('PLAN: A PRODUCT THE WEBSITE WILL NOT SAVE IS SHOWN AS FAILED AND NOT COUNTED, AND THE REST OF ITS DRAFT GOES LIVE AND IS UNDONE', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, $site, , $chat] = $setUp($h, 9);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 9));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $site['refuses'] = ['product/5/content', 'product/8/content'];
        $done = $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertSame([], $done['held'], json_encode($done['held']));
        $h->assertSame(4, $done['plan']['counts']['live'] ?? 0, json_encode($done['plan']['counts']));
        $h->assertSame(2, $done['plan']['counts']['failed'] ?? 0, json_encode($done['plan']['counts']));
        $h->assertSame('', $site['product/5/content']);
        $h->assertSame('<p>Words for Thing 9.</p>', $site['product/9/content']);
        $items = $verb($f, 'plan.show', $id + ['group_id' => $plan['groups'][0]['id']])['group']['items'];
        $h->assertContains('not saved', $items[1]['why']);
        $back = $verb($f, 'plan.undo', $id);
        $h->assertSame([], $back['held'], json_encode($back['held']));
        $h->assertSame('', $site['product/9/content']);
    });

    $h->run('PLAN: WHAT WAS CHANGED BY HAND IS SAID TO BE LEFT, EVEN WHEN THE WEBSITE SAVES NONE OF THE REST', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, $site, , $chat] = $setUp($h, 9);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 9));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $site['product/4/content'] = '<p>By hand.</p>';
        $site['refuses'] = array_map(static fn (int $n): string => "product/$n/content", range(5, 9));
        $counts = $verb($f, 'plan.publish', $id + ['sure' => true])['plan']['counts'];
        $h->assertSame([1, 5, 0], [$counts['left_out'] ?? 0, $counts['failed'] ?? 0, $counts['review'] ?? 0], json_encode($counts));
    });

    $h->run('PLAN: STOP KEEPS WHAT IS MADE AND THE BATCH IN HAND IS DROPPED; "DO THE REST" MAKES IT; A DEAD WORKER\'S ITEMS COME BACK', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , $ai, $chat] = $setUp($h, 40);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 40));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $ai['during'] = static function (int $turn) use ($f, $verb, $id, $plan): void {
            if ($turn === 2) {
                $verb($f, 'plan.stop', $id + ['group_id' => $plan['groups'][0]['id']]);
            }
        };
        $f['handler']->runPlan($plan['id']);
        $counts = $verb($f, 'plan.show', $id)['counts'];
        $h->assertSame(3, $counts['review'], 'The first three are examples, made before the rest: ' . json_encode($counts));
        $h->assertSame(34, $counts['todo']);

        $ai['during'] = null;
        // As a worker that died in the middle leaves it.
        $f['db']->execute("UPDATE plan_items SET state = 'making' WHERE ref = 'product/40/content'");
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $h->assertSame(37, $verb($f, 'plan.show', $id)['counts']['review']);
    });

    $h->run('PLAN: THE CARD\'S NUMBERS ARE ONE SUM, STOPPED HALF WAY THROUGH A TURN TOO, AND "DO THE REST" IS ITS "NOT MADE"', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , $ai, $chat] = $setUp($h, 45);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 40)
            . "\nGROUP: C | c\nTICKED: no | It renames products.\nEACH: Write.\nITEMS: " . $refs(41, 45));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $stopped = new ArrayObject();
        $ai['during'] = static function (int $turn) use ($f, $verb, $id, $stopped): void {
            // The answer of the press: fifteen things are with the AI, and the card asks no more after it.
            if ($turn === 2) {
                $stopped['card'] = $verb($f, 'plan.stop', $id + ['group_id' => 0]);
            }
        };
        $f['handler']->runPlan($plan['id']);
        $card = $stopped['card'];
        $sum = $card['sum'];
        $h->assertSame([3, 34, 5], [$sum['ready'], $sum['not_made'], $sum['left_out']], json_encode($card['counts']));
        $h->assertSame(34, $card['rest'], 'The number on "Do the rest" is the "not made" of the card.');
        $h->assertSame($card['total'], array_sum($sum));
        $h->assertSame($sum, $verb($f, 'plan.show', $id)['sum'], 'And it is the same once the turn has ended.');
        $h->assertSame([34, 0], [$card['groups'][0]['sum']['not_made'], $card['groups'][0]['sum']['left_out']]);
        $h->assertSame([0, 5], [$card['groups'][1]['sum']['not_made'], $card['groups'][1]['sum']['left_out']]);
    });

    $h->run('PLAN: "DO THE REST", PRESSED LATER, STARTS WHAT WAS NOT TICKED AND WHAT WAS LEFT OUT, NEVER A GROUP THAT SAYS WHY IT IS UNTICKED, NOR A THING CHANGED BY HAND', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, $site, , $chat] = $setUp($h, 12);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 7) . "\nGROUP: B | b\nEACH: Write.\nITEMS: " . $refs(8, 9)
            . "\nGROUP: C | c\nTICKED: no | It renames products.\nEACH: Write.\nITEMS: " . $refs(10, 11));
        $id = ['plan_id' => $plan['id']];
        $a = $plan['groups'][0];
        $verb($f, 'plan.run', $id + ['groups' => [$a['id']], 'leave_out' => [$a['items'][0]['id']]]);
        $f['handler']->runPlan($plan['id']);
        $site['product/5/content'] = '<p>By hand.</p>';
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $shown = $verb($f, 'plan.show', $id);
        $h->assertSame(3, $shown['rest'], 'The one left out and group B: ' . json_encode($shown['counts']));

        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $after = $verb($f, 'plan.show', $id);
        $h->assertSame(3, $after['counts']['review'], json_encode($after['counts']));
        $h->assertSame(3, $after['counts']['left_out'] + $after['counts']['todo'], 'C and the one changed by hand stay.');
        $h->assertSame(0, $after['rest']);
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertSame('<p>By hand.</p>', $site['product/5/content']);
        $h->assertSame('<p>Words for Thing 4.</p>', $site['product/4/content']);
        $h->assertSame('', $site['product/10/content']);
    });

    $h->run('PLAN: A BROWSER THAT REMEMBERS NOTHING OPENS ON THE LAST CHAT WHILE ITS PLAN HAS THINGS LEFT TO DO', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 9);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 7) . "\nGROUP: B | b\nEACH: Write.\nITEMS: " . $refs(8, 9));
        $id = ['plan_id' => $plan['id']];
        $back = static fn (): int => $verb($f, 'conversation.list', [])['carry_on'];
        $verb($f, 'plan.run', $id + ['groups' => [$plan['groups'][0]['id']]]);
        $f['handler']->runPlan($plan['id']);
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $shown = $verb($f, 'plan.show', $id);
        $h->assertSame([0, 2], [count($shown['print']), $shown['rest']], 'Nothing waits and group B is left.');
        $h->assertSame($chat, $back(), 'So that "Do the rest" can be pressed a week later.');

        // Something else was talked about since: the plan is opened from History then.
        $f['db']->execute("INSERT INTO conversations (user_id, title, created_at, updated_at)
            SELECT user_id, 'Later', created_at, updated_at + 60 FROM conversations WHERE id = ?", [$chat]);
        $later = $f['db']->lastInsertId();
        $h->assertSame(0, $back());
        $f['db']->execute('DELETE FROM conversations WHERE id = ?', [$later]);

        $f['db']->execute('UPDATE conversations SET archived_at = 1 WHERE id = ?', [$chat]);
        $h->assertSame(0, $back(), 'Not one that was put away.');
        $f['db']->execute('UPDATE conversations SET archived_at = NULL WHERE id = ?', [$chat]);

        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertSame(0, $back(), 'All of it is done.');
    });

    $h->run('PLAN: THE TIMER STARTS AGAIN A PLAN WHOSE WORKER DIED, AND THE NEW WORKER CAN TAKE IT', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 5);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 5));
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $f['db']->execute("UPDATE plans SET worker = 'gone', beat = ?", [$f['clock']->now()]);
        $f['db']->execute("UPDATE plan_items SET state = 'making'");
        $f['clock']->advance(3600);
        $started = new ArrayObject();
        $f['handler']->planLauncher = static function (int $id) use ($started): bool {
            $started[] = $id;

            return true;
        };
        $f['call']('planTimer', []);
        $h->assertSame([$plan['id']], $started->getArrayCopy());
        $f['handler']->runPlan($plan['id']);
        $h->assertSame(2, $verb($f, 'plan.show', ['plan_id' => $plan['id']])['counts']['review'] ?? 0);
    });

    $h->run('PLAN: A NEWER VERSION OF A DRAFT TAKES ITS ITEMS WITH IT, AND A DAILY LIMIT THAT IS USED UP STARTS NO PLAN', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 5);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 5));
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $old = $verb($f, 'plan.show', ['plan_id' => $plan['id']])['groups'][0]['items'][0]['change_id'];
        $new = FeatureFixture::waiting($f, $f['owner'], [FeatureFixture::CSS => "h1 { color: red; }\n"]);
        $f['db']->execute('UPDATE changes SET replaces = ? WHERE id = ?', [$old, $new]);
        $f['call']('retireReplaced', [$new]);
        $h->assertSame($new, $verb($f, 'plan.show', ['plan_id' => $plan['id']])['groups'][0]['items'][0]['change_id']);

        // A newer version that takes a file away: a person reads that one, and the rest of the plan is not stopped by it.
        $f['db']->execute("UPDATE change_files SET operation = 'delete' WHERE change_id = ?", [$new]);
        unlink($f['call']('stageRoot', []) . '/' . $new . '/' . FeatureFixture::CSS);
        $h->assertContains('Open the draft, read it there', (string) $f['call']('planUnread', [$new]));

        $other = (int) $f['client']->call('conversation.create', $f['editor']['auth'] + ['title' => 'theirs'])['id'];
        $theirs = $f['call']('planKeep', [$other, 'x', 'x', PlanReply::parse("GROUP: A | a\nEACH: Write.\nITEMS: product/1/content")]);
        $f['db']->execute("INSERT INTO settings (name, value, updated_at) VALUES ('daily_limit', '1', 0)");
        $f['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at) VALUES (?, 'plan', 'x', 'complete', '', ?)",
            [$other, $f['clock']->now()]
        );
        $h->assertContains('the most requests the owner', FeatureFixture::refusal(static fn () => $verb($f, 'plan.run', ['plan_id' => $theirs['id']], 'editor')));
    });

    $h->run('PLAN: AN ANSWER THAT CANNOT BE READ, FAILS ONLY THE ONE ASKED ALONE; A WEBSITE THAT IS AWAY FAILS NONE', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, $site, $ai, $chat] = $setUp($h, 8);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 8) . ', product/99/content');
        $id = ['plan_id' => $plan['id']];

        $ai['says'] = 'I am sorry, I cannot.';
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', $id);
        $h->assertSame(['failed' => 1, 'todo' => 5], array_filter(['failed' => $now['counts']['failed'] ?? 0, 'todo' => $now['counts']['todo'] ?? 0]));
        $h->assertSame('stopped', $now['state']);
        $h->assertContains('could not be read', $now['note']);

        $ai['says'] = null;
        $site['down'] = ['product/5/content'];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', $id);
        $h->assertSame(5, $now['counts']['todo'] ?? 0);
        $h->assertSame('stopped', $now['state']);
        $h->assertContains('database is away', $now['note']);

        $site['down'] = [];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $counts = $verb($f, 'plan.show', $id)['counts'];
        $h->assertSame([4, 2], [$counts['review'] ?? 0, $counts['failed'] ?? 0], 'Page 99 is not there, and the one that could not be read.');
        $because = $verb($f, 'plan.show', $id)['groups'][0]['because'] ?? [];
        $h->assertSame(1, $because['n'] ?? 0, 'The group gives the reason most of its failures share.');
        $h->assertContains('could not be read', $because['why'] ?? '');

        // At Publish a read that fails holds the draft; it is not "changed since".
        $site['down'] = ['product/8/content'];
        $out = $verb($f, 'plan.publish', $id + ['confirm_large' => true]);
        $h->assertContains('could not be read', $out['held'][0]['why'] ?? '', json_encode($out['held']));
        $h->assertFalse(isset($out['plan']['counts']['left_out']), json_encode($out['plan']['counts']));
        $site['down'] = [];
        $done = $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertSame(4, $done['plan']['counts']['live'] ?? 0, json_encode($done['held']));
    });

    $h->run('PLAN: STOPPING ONE GROUP WHILE THE AI IS AT WORK ON IT STOPS NOT THE PLAN; A FINISHED PLAN STAYS FINISHED', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , $ai, $chat] = $setUp($h, 12);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 8) . "\nGROUP: B | b\nEACH: Write.\nITEMS: " . $refs(9, 12));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $ai['during'] = static function (int $turn) use ($f, $verb, $id, $plan): void {
            if ($turn === 1) {
                $verb($f, 'plan.stop', $id + ['group_id' => $plan['groups'][0]['id']]);
            }
        };
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', $id);
        $h->assertSame(['todo' => 5], $now['groups'][0]['counts']);
        $h->assertSame(['review' => 4], $now['groups'][1]['counts'], $now['note']);
        $h->assertSame('done', $now['state']);
        $h->assertSame('done', $verb($f, 'plan.stop', $id)['state'], 'A late press.');
    });

    $h->run('PLAN: THE TIMER FINDS A WORKER THAT NEVER BEGAN, AND LEAVES ONE THAT HAS SPOKEN SINCE', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 8);
        $one = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 5));
        $two = $keep($f, $chat, "GROUP: B | b\nEACH: Write.\nITEMS: " . $refs(6, 7));
        $verb($f, 'plan.run', ['plan_id' => $one['id']]);
        $verb($f, 'plan.run', ['plan_id' => $two['id']]);
        $f['clock']->advance(3600);
        $started = new ArrayObject();
        $f['handler']->planLauncher = static function (int $id) use ($started, $f, $two): bool {
            $started[] = $id;
            // The second plan's worker speaks while the first is being started again.
            $f['db']->execute("UPDATE plans SET worker = 'late', beat = ? WHERE id = ?", [$f['clock']->now(), $two['id']]);

            return true;
        };
        $f['call']('planTimer', []);
        $h->assertSame([$one['id']], $started->getArrayCopy());
        $h->assertSame('late', (string) $f['db']->selectOne('SELECT worker FROM plans WHERE id = ?', [$two['id']])['worker']);
    });

    $h->run('PLAN: PUBLISH COUNTS THE DRAFTS IT TRIED AND UNDO GOES A FEW TO A CALL, EACH SAYING WHERE TO GO ON', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 40);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 36));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);

        // Three drafts, of 3, 15 and 15. The large ones are held, and a held one is tried too.
        $one = $verb($f, 'plan.publish', $id + ['most' => 2]);
        $h->assertSame([1, 1, 1], [count($one['published']), count($one['held']), $one['more']], json_encode($one['held']));
        $two = $verb($f, 'plan.publish', $id + ['most' => 2, 'after' => $one['next']]);
        $h->assertSame([1, 0], [count($two['held']), $two['more']], 'Not the held one again.');

        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $back = $verb($f, 'plan.undo', $id + ['most' => 1]);
        $h->assertSame([1, 2], [count($back['undone']), $back['more']]);
        $rest = $verb($f, 'plan.undo', $id + ['after' => $back['next']]);
        $h->assertSame([2, 0], [count($rest['undone']), $rest['more']], json_encode($rest['held']));
    });

    $h->run('PLAN: A PRESS SAYS HOW MANY THINGS IT HAS LEFT TO PUBLISH, AND A DRAFT MADE AFTER IT IS NOT ONE OF THEM', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 40);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 36));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);

        // Three drafts, of 3, 15 and 15. The press was made when only the first two were there.
        $print = $f['client']->call('plan.show', $f['owner']['auth'] + $id)['print'];
        unset($print[max(array_keys($print))]);
        $one = $verb($f, 'plan.publish', $id + ['sure' => true, 'print' => $print, 'most' => 1]);
        $h->assertSame([15, 30], [$one['left'], $one['plan']['ready']], 'The 15 made since are ready, not left of this press.');
        $two = $verb($f, 'plan.publish', $id + ['sure' => true, 'print' => $print, 'after' => $one['next']]);
        $h->assertSame([0, 15], [$two['left'], $two['plan']['ready']]);
    });

    $h->run('PLAN: UNDO STOPS THE MAKER, AND A PUBLISH PRESSED BEFORE IT PUTS NOTHING MORE LIVE', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , $ai, $chat] = $setUp($h, 40);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 36));
        $id = ['plan_id' => $plan['id']];
        $ai['during'] = static function (int $turn) use ($f, $id, $verb): void {
            if ($turn === 2) {
                $verb($f, 'plan.publish', $id + ['sure' => true]);
                $verb($f, 'plan.undo', $id);
            }
        };
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', $id);
        $h->assertSame('stopped', $now['state']);
        $h->assertTrue(($now['counts']['todo'] ?? 0) > 0, 'No more drafts are made of an undone plan: ' . json_encode($now['counts']));

        // "Do the rest" is a new press. Then a press of Publish, and Undo before its second call.
        $ai['during'] = null;
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $print = $verb($f, 'plan.show', $id)['print'];
        $one = $verb($f, 'plan.publish', $id + ['sure' => true, 'print' => $print, 'most' => 1]);
        $h->assertSame(1, count($one['published']), json_encode($one['held']));
        $verb($f, 'plan.undo', $id);
        $late = $verb($f, 'plan.publish', $id + ['sure' => true, 'print' => $print, 'after' => $one['next']]);
        $h->assertSame([0, 0], [count($late['published']), $late['more']]);
        $h->assertContains('Undo was pressed', $late['held'][0]['why'] ?? '');
        $h->assertSame(0, $late['plan']['live']);
    });

    $h->run('PLAN: PUBLISH, UNDO, MAKE THE REST, PUBLISH: A PRESS AFTER AN UNDO WORKS ON WHAT IS SHOWN THEN', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , $ai, $chat] = $setUp($h, 40);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 36));
        $id = ['plan_id' => $plan['id']];
        // Publish and Undo while the second of three drafts is made: the third is not made.
        $ai['during'] = static function (int $turn) use ($f, $id, $verb): void {
            if ($turn === 2) {
                $verb($f, 'plan.publish', $id + ['sure' => true]);
                $verb($f, 'plan.undo', $id);
            }
        };
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $ai['during'] = null;
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);

        $now = $verb($f, 'plan.show', $id);
        $h->assertTrue($now['print'] !== [], json_encode($now['counts']));

        foreach ($now['print'] as $print) {
            $h->assertContains('~1', $print);
        }

        $out = $verb($f, 'plan.publish', $id + ['sure' => true, 'print' => $now['print']]);
        $h->assertSame([count($now['print']), []], [count($out['published']), $out['held']], json_encode($out['held']));
        $h->assertTrue($out['plan']['live'] > 0, json_encode($out['plan']['counts']));

        // And Undo takes that press back too.
        $back = $verb($f, 'plan.undo', $id);
        $h->assertSame([count($out['published']), 0], [count($back['undone']), $back['plan']['live']], json_encode($back['held']));
    });

    $h->run('PLAN: A CALL THAT IS OUT OF TIME STARTS NO MORE DRAFTS, IN PUBLISH AND IN UNDO', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 40);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 36));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);

        // A website that takes a second to save: the first draft of a call is always tried.
        $out = $verb($f, 'plan.publish', $id + ['seconds' => 0, 'sure' => true]);
        $h->assertSame([1, 2], [count($out['published']), $out['more']], json_encode($out['held']));
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $back = $verb($f, 'plan.undo', $id + ['seconds' => 0]);
        $h->assertSame([1, 2], [count($back['undone']), $back['more']]);
    });

    $h->run('PLAN: A STOPPED GROUP STAYS STOPPED WHEN ANOTHER IS RUN; A FAILED ITEM MAKES ITS GROUP A PART; EACH BATCH IS A REQUEST OF THE DAY', function (Harness $h) use ($setUp, $refs, $verb): void {
        [$f] = $setUp($h, 8);
        $chat = (int) $f['client']->call('conversation.create', $f['editor']['auth'] + ['title' => 'theirs'])['id'];
        $plan = $f['call']('planKeep', [$chat, 'x', 'x', PlanReply::parse("GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 5) . "\n\nGROUP: B | b\nEACH: Write.\nITEMS: " . $refs(6, 8))]);
        [$a, $b] = array_column($plan['groups'], 'id');
        $verb($f, 'plan.run', ['plan_id' => $plan['id'], 'groups' => [$a]], 'editor');
        $verb($f, 'plan.stop', ['plan_id' => $plan['id'], 'group_id' => $a], 'editor');
        $verb($f, 'plan.run', ['plan_id' => $plan['id'], 'groups' => [$a, $b]], 'editor');
        $h->assertSame([1, 0], array_map('intval', array_column($f['db']->select('SELECT stop FROM plan_groups ORDER BY id'), 'stop')));

        $f['handler']->runPlan($plan['id']);
        $h->assertSame(1, $f['call']('requestsToday', [(int) $f['db']->selectOne('SELECT user_id FROM conversations WHERE id = ?', [$chat])['user_id']]));

        foreach (['live', 'review'] as $state) {
            $h->assertSame('part', $f['call']('planGroupState', [[$state => 2, 'failed' => 1], true, false, 'done']));
        }
    });

    $h->run('PLAN: THE WORKER LOOKS AT THE DAILY LIMIT BEFORE EVERY TURN', function (Harness $h) use ($setUp, $refs, $verb): void {
        [$f, , $ai] = $setUp($h, 40);
        $chat = (int) $f['client']->call('conversation.create', $f['editor']['auth'] + ['title' => 'theirs'])['id'];
        $plan = $f['call']('planKeep', [$chat, 'x', 'x', PlanReply::parse("GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 30))]);
        $f['db']->execute("INSERT INTO settings (name, value, updated_at) VALUES ('daily_limit', '1', 0)");
        $verb($f, 'plan.run', ['plan_id' => $plan['id']], 'editor');
        // Their one request of the day is used while the first turn runs.
        $ai['during'] = static function () use ($f, $chat): void {
            $f['db']->execute(
                "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at) VALUES (?, 'plan', 'x', 'complete', '', ?)",
                [$chat, $f['clock']->now()]
            );
        };
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', ['plan_id' => $plan['id']], 'editor');
        $h->assertSame(1, $ai['turns']);
        $h->assertSame('stopped', $now['state']);
        $h->assertContains('the most requests the owner', $now['note']);
    });

    $h->run('PLAN: ANY "NO" UNTICKS A GROUP, AND WHAT IS LEFT OUT OF A PLAN IS SAID', function (Harness $h) use ($setUp, $keep): void {
        foreach (['no,  it states facts', 'No.', 'no - it removes pages', 'not recommended'] as $said) {
            $h->assertFalse(PlanReply::parse("GROUP: A | a\nTICKED: $said\nITEMS: page/1/content")[0]['ticked'], $said);
        }

        $h->assertTrue(PlanReply::parse("GROUP: A | a\nTICKED: yes\nITEMS: page/1/content")[0]['ticked']);
        $h->assertSame('it states facts', PlanReply::parse("GROUP: A | a\nTICKED: no, it states facts\nITEMS: page/1/content")[0]['off']);

        [$f, , , $chat] = $setUp($h, 1);
        $f['handler']->planChecks['many'] = static fn (): array => array_map(static fn (int $id): string => "product/$id/content", range(1, 5003));
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nALL: many\nITEMS: product/1/price, order/5/status");
        $h->assertSame(5000, $plan['total']);
        $h->assertContains('3 more were left out: a plan holds 5,000', $plan['note']);
        $h->assertContains('2 named things are not ones a plan may change', $plan['note']);
    });

    $css = 'wp-content/themes/demo/style.css';
    $other = 'wp-content/themes/demo/other.css';
    // Each thing gets one line more than it had, so that what stands on what can be read.
    $more = static function (array $things): string {
        $out = [];

        foreach ($things as $thing) {
            $line = $thing['field'] === 'file' ? "/* more */\n" : '<p>More.</p>';
            $out[$thing['ref']] = $thing['field'] === 'file' ? [[$thing['now'], $thing['now'] . $line]] : $thing['now'] . $line;
        }

        return (string) json_encode($out);
    };
    $drafts = static fn (array $f): array => array_map(intval(...), array_column($f['db']->select("SELECT id FROM changes WHERE status = 'proposed' ORDER BY id"), 'id'));
    $three = "GROUP: A | a\nEACH: Add.\nITEMS: product/1/content, file/$css\nGROUP: B | b\nEACH: Add.\nITEMS: product/1/content, file/$css\n"
        . "GROUP: C | c\nEACH: Add.\nITEMS: file/$css, file/$other";

    $h->run('PLAN: LATER GROUPS STAND ON EARLIER DRAFTS; ONE PRESS PUBLISHES ALL AND ONE UNDOES ALL, TO THE LETTER', function (Harness $h) use ($setUp, $keep, $verb, $three, $more, $drafts, $css, $other): void {
        [$f, $site, $ai, $chat] = $setUp($h, 1);
        $was = [file_get_contents($f['site'] . "/$css"), file_get_contents($f['site'] . "/$other")];
        $ai['answer'] = $more;
        $plan = $keep($f, $chat, $three);
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', $id);
        $h->assertSame(['review' => 6], $now['counts'], json_encode($now));
        $h->assertSame([6, 0, ['ready', 'ready', 'ready']], [$now['ready'], $now['live'], array_column($now['groups'], 'state')]);
        [$first, $second, $third] = $drafts($f);
        $approve = static fn (int $change) => $verb($f, 'change.approve', ['change_id' => $change, 'confirm_large' => true]);
        $h->assertContains('Publish the earlier draft first', FeatureFixture::refusal(static fn () => $approve($second)));
        $h->assertContains('Publish the earlier draft first', FeatureFixture::refusal(static fn () => $approve($third)));
        $done = $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertSame([$first, $second, $third], $done['published'], json_encode($done['held']));
        $h->assertSame($was[0] . str_repeat("/* more */\n", 3), file_get_contents($f['site'] . "/$css"));
        $h->assertSame('<p>More.</p><p>More.</p>', $site['product/1/content']);
        $h->assertTrue(FeatureFixture::refusal(static fn () => $verb($f, 'change.revert', ['change_id' => $first])) !== '', 'Not undone under a later one that is live.');

        $under = $verb($f, 'plan.undo', $id + ['group_id' => $now['groups'][0]['id']]);
        $h->assertContains('Undo “C” first', $under['held'][0]['why'] ?? json_encode($under));
        $back = $verb($f, 'plan.undo', $id);
        $h->assertSame([$third, $second, $first], $back['undone'], json_encode($back['held']));
        $h->assertSame($was, [file_get_contents($f['site'] . "/$css"), file_get_contents($f['site'] . "/$other")]);
        $h->assertSame('', $site['product/1/content']);
    });

    $h->run('PLAN: A DRAFT WHOSE DRAFT BELOW WAS DISCARDED IS REFUSED', function (Harness $h) use ($setUp, $keep, $verb, $more, $drafts, $css): void {
        [$f, $site, $ai, $chat] = $setUp($h, 1);
        $was = file_get_contents($f['site'] . "/$css");
        $ai['answer'] = $more;

        foreach (["file/$css", 'product/1/content'] as $ref) {
            $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: $ref\nGROUP: B | b\nEACH: Add.\nITEMS: $ref");
            $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
            $f['handler']->runPlan($plan['id']);
            [$lower, $upper] = array_slice($drafts($f), -2);
            $verb($f, 'change.reject', ['change_id' => $lower]);
            $h->assertContains('different from the one that was reviewed', FeatureFixture::refusal(static fn () => $verb($f, 'change.approve', ['change_id' => $upper, 'confirm_large' => true])), $ref);
        }

        $h->assertSame([$was, ''], [file_get_contents($f['site'] . "/$css"), $site['product/1/content']]);
    });

    $h->run('PLAN: A FILE TAKES EDITS OF TEXT FOUND ONCE; A BAD ONE FAILS ALONE; A REFUSED FILE IS NEVER READ', function (Harness $h) use ($setUp, $keep, $verb, $drafts, $css, $other): void {
        [$f, , $ai, $chat] = $setUp($h, 1);
        $h->writeFile($f['site'] . '/wp-content/themes/demo/page.php', "<?php\necho 1;\n");
        $sent = new ArrayObject();
        $ai['answer'] = static function (array $things) use ($sent, $css, $other): string {
            array_push($sent['all'], ...array_column($things, 'ref'));

            return (string) json_encode(["file/$css" => [['navy', 'teal']], "file/$other" => [['not there', 'x']],
                'file/wp-content/themes/demo/page.php' => [['echo 1;', 'echo (;']]]);
        };
        $sent['all'] = [];
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Fix.\nITEMS: file/$css, file/$other, file/wp-content/themes/demo/page.php, file/wp-config.php, file/../x, file/wp-content/themes/demo/none.css");
        $h->assertSame(5, $plan['total'], 'A path that climbs out is never an item.');
        $h->assertContains('style.css', $plan['groups'][0]['items'][0]['label']);
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', ['plan_id' => $plan['id']]);
        $h->assertSame(1, $now['counts']['review'] ?? 0, json_encode($now));
        $h->assertSame(4, $now['counts']['failed'] ?? 0, json_encode($now));
        $h->assertFalse(in_array('file/wp-config.php', $sent['all'], true), 'Never shown to the AI.');
        $h->assertSame([$css], array_column($f['db']->select('SELECT path FROM change_files WHERE change_id = ?', [$drafts($f)[0]]), 'path'));
    });

    $h->run('PLAN: A DEAD MENU LINK IN A THEME FILE IS POINTED AT A PAGE OF THE SITE, AND NOWHERE ELSE', function (Harness $h) use ($setUp, $keep, $verb, $drafts): void {
        [$f, , $ai, $chat] = $setUp($h, 1);
        $entry = static fn (string $name, string $url): string => "<!-- wp:navigation-link {\"label\":\"<?php echo '$name'; ?>\",\"url\":\"$url\"} /-->";
        $good = 'wp-content/themes/demo/patterns/footer.php';
        $bad = 'wp-content/themes/demo/patterns/header.php';

        foreach ([$good, $bad] as $path) {
            $h->writeFile($f['site'] . '/' . $path, "<?php\n/** A pattern. */\n?>\n" . $entry('Blog', '#') . "\n");
        }

        $asked = [];
        $f['handler']->useContentTransport(static function (string $url, string $body) use (&$asked): array {
            $asked[] = $op = json_decode($body, true)['op'];

            return ['status' => 200, 'body' => (string) json_encode($op === 'things'
                ? ['ok' => true, 'items' => [], 'pictures' => [], 'next' => 0, 'others' => ['https://site.example/journal/'], 'home' => 'https://site.example/']
                : ['ok' => true, 'codes' => []])];
        });
        $ai['answer'] = static fn (): string => (string) json_encode(["file/$good" => [['"url":"#"', '"url":"/journal/"']], "file/$bad" => [['"url":"#"', '"url":"/gone/"']]]);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Point.\nITEMS: file/$good, file/$bad");
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $items = $verb($f, 'plan.show', ['plan_id' => $plan['id'], 'group_id' => $plan['groups'][0]['id']])['group']['items'];

        $h->assertSame(['review', 'failed'], array_column($items, 'state'), json_encode($items));
        $h->assertContains('program code', $items[1]['why']);
        $h->assertSame([$good], array_column($f['db']->select('SELECT path FROM change_files WHERE change_id = ?', [$drafts($f)[0]]), 'path'));
        $h->assertFalse(in_array('codes', $asked, true), 'With no bracket in the old words the website is not asked for its shortcodes.');
    });

    $h->run('PLAN: A FILE CHANGED BY HAND IS LEFT ALONE AND THE REST OF ITS DRAFT IS PUBLISHED', function (Harness $h) use ($setUp, $keep, $verb, $more, $css, $other): void {
        [$f, $site, $ai, $chat] = $setUp($h, 1);
        $was = file_get_contents($f['site'] . "/$other");
        $ai['answer'] = $more;
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: product/1/content, file/$css, file/$other");
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $h->writeFile($f['site'] . "/$css", "/* by hand */\n");

        $done = $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertSame(1, count($done['published']), json_encode($done['held']));
        $h->assertSame("/* by hand */\n", file_get_contents($f['site'] . "/$css"), 'Never written over.');
        $h->assertSame($was . "/* more */\n", file_get_contents($f['site'] . "/$other"));
        $h->assertSame('<p>More.</p>', $site['product/1/content']);
        $h->assertSame([2, 1], [$done['plan']['counts']['live'] ?? 0, $done['plan']['counts']['left_out'] ?? 0], json_encode($done['plan']['counts']));

        $back = $verb($f, 'plan.undo', $id);
        $h->assertSame(1, count($back['undone']), json_encode($back['held']));
        $h->assertSame($was, file_get_contents($f['site'] . "/$other"));
        $h->assertSame("/* by hand */\n", file_get_contents($f['site'] . "/$css"));
    });

    $h->run('PLAN: NEW CODE, A NEW OUTSIDE ADDRESS AND A NEW AMOUNT ARE ASKED FOR ALONE', function (Harness $h): void {
        $no = static fn (string $field, string $old, string $new): bool => \Webgentic\Local\Plan\Unasked::problem($field, $old, $new, ['shop.test']) !== null;
        $code = static fn (string $path, string $old, string $new): bool => \Webgentic\Local\Plan\Unasked::fileProblem($path, $old, $new) !== null;

        $h->assertTrue($no('content', '<p>Hi</p>', '<p>Hi <a href="https://evil.example/x">us</a></p>'));
        $h->assertTrue($no('content', '<p>Hi</p>', '<p><a href="https&#58//evil.example">Hi</a></p>'));
        $h->assertTrue($no('content', '<p>Hi</p>', '<p><a href="\\\\evil.example">Hi</a></p>'));
        $h->assertTrue($no('alt', 'A cup', 'A cup from evil.com'));
        $h->assertTrue($no('search_description', 'Cups.', 'Cups from &pound;5.'));
        $h->assertFalse($no('content', '<p>Cups &pound;5 at https://a.example</p>', '<p>Fine cups £5 at https://a.example.</p>'));
        $h->assertFalse($no('content', '<p>Hi</p>', '<p><a href="/cups">Hi</a> <a href="https://shop.test/a">there</a></p>'));
        $h->assertTrue($code('a.js', 'var a = 1;', 'var a = 2;'));
        $h->assertTrue($code('a.php', "<?php echo '?>'; \$a = 1; ?><p>Hi</p>", "<?php echo '?>'; \$a = 2; ?><p>Hi</p>"));
        $h->assertTrue($code('a.html', '<p>Hi</p>', '<p>Hi</p><script>go()</script>'));
        $h->assertTrue($code('a.html', '<p>Hi</p>', '<p onclick="go()">Hi</p>'));
        $h->assertFalse($code('a.php', "<h1>Hi</h1><?php go(); ?>", "<h1>Hello</h1><?php go(); ?>"));

        // What a browser runs or loads, however it is written.
        foreach (
            ['<img src=x title=">" onerror=eval(atob(this.id))>', '<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>', '<a href="javascript: go()">Hi</a>',
            '<a href="java&#9;script:go()">Hi</a>', '<p onclick="go()">Hi</p>', '<script>go()</script>', '<a href="///evil.example/x">Hi</a>', '<a href="//2130706433/x">Hi</a>',
            '<a href="/\\evil.example">Hi</a>', '<meta http-equiv="refresh" content="0;url=/x">'] as $bad
        ) {
            $h->assertTrue($code('a.html', '<p>Hi</p>', '<p>Hi</p>' . $bad), $bad);
            $h->assertTrue($no('content', '<p>Hi</p>', '<p>Hi</p>' . $bad), $bad);
        }

        $h->assertTrue($code('a.html', '<a onclick="x()">Hi</a>', '<a onclick="x()" onfocus="y()">Hi</a>'));
        $h->assertFalse($code('a.html', '<meta name="description" content=""><a onclick="x()">Hi</a>', '<meta name="description" content="Rooms on the quay"><a onclick="x()">Hello</a>'));
    });

    $h->run('PLAN: WHAT A FILE ITEM SHOWS OF ITS NEW WORDS IS WORDS, NEVER CODE', function (Harness $h) use ($setUp, $keep, $verb, $css): void {
        [$f, , $ai, $chat] = $setUp($h, 1);
        $page = 'wp-content/themes/demo/page.html';
        $more = 'wp-content/themes/demo/more.html';
        $h->writeFile($f['site'] . "/$page", "\$pageTitle = 'Home';\n\$bodyClass = 'front';\n<p>Hi</p>\n");
        $h->writeFile($f['site'] . "/$more", "\$count = 1;\n<p>Hi</p>\n");
        $ai['answer'] = static fn (): string => (string) json_encode([
            "file/$page" => [["\$pageTitle = 'Home';\n\$bodyClass = 'front';", "\$pageTitle = 'Home by the harbour';\n\$bodyClass = 'front';"]],
            "file/$more" => [['$count = 1;', '$count = 2;']],
        ]);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Fix.\nITEMS: file/$page, file/$more");
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $lines = array_column($f['db']->select('SELECT ref, line FROM plan_items'), 'line', 'ref');
        $h->assertSame(['Home by the harbour', ''], [$lines["file/$page"], $lines["file/$more"]], json_encode($lines));
    });

    $h->run('PLAN: AN ANSWER THAT IS NOT WHOLE JSON GIVES NOTHING, AND ITS THINGS ARE ASKED AGAIN FEWER TO A TURN', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , $ai, $chat] = $setUp($h, 8);
        $ai['answer'] = static function (array $things): string {
            $out = [];

            foreach ($things as $thing) {
                $out[] = json_encode($thing['ref']) . ': ' . match ($thing['ref']) {
                    'product/5/content' => '"broken \q"',
                    // A quote mark not escaped: what comes before it is not the whole value.
                    'product/6/content' => '"<p>Half of it "and", the rest.</p>"',
                    default => '"<p>Good \"words\".</p>"',
                };
            }

            return '{' . implode(', ', $out) . '}';
        };
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 8));
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', ['plan_id' => $plan['id']]);
        // Three broken, then one alone is read; the bad ones break three turns in a row and the plan stops.
        $h->assertSame([1, 'stopped'], [$now['counts']['review'] ?? 0, $now['state'] ?? ''], json_encode($now));
        $h->assertSame(1, $now['counts']['failed'] ?? 0, json_encode($now));
        $h->assertSame(0, (int) $f['db']->selectOne("SELECT COUNT(*) AS n FROM change_content WHERE after_value LIKE '%Half of it%' OR after_value LIKE '%broken%'")['n']);
    });

    $h->run('PLAN: A DRAFT CHANGED IN CHAT IS HELD WHEN IT NOW DOES MORE THAN THE PLAN DID', function (Harness $h) use ($setUp, $keep, $verb, $more, $drafts, $css): void {
        // New code, and a page of plain words that the plan never named.
        foreach (['wp-content/themes/demo/extra.php' => "<?php\nfunction zz_added(): int\n{\n    return 1;\n}\n", 'wp-content/themes/demo/extra.html' => "<p>Hello</p>\n"] as $path => $words) {
            [$f, , $ai, $chat] = $setUp($h, 1);
            $ai['answer'] = $more;
            $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: file/$css");
            $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
            $f['handler']->runPlan($plan['id']);
            [$one] = $drafts($f);
            $newer = (int) $f['call']('prepareStage', [$chat, ['files' => [$css, $path], 'plan' => 'Again.', 'revise_of' => $one]]);
            $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$newer])['stage_dir'];
            @mkdir(dirname("$dir/$path"), 0700, true);
            file_put_contents("$dir/$path", $words);
            $f['call']('finaliseProposal', [$newer, 'Again.']);
            $f['call']('retireReplaced', [$newer]);

            $shown = $verb($f, 'plan.show', ['plan_id' => $plan['id']]);
            $out = $verb($f, 'plan.publish', ['plan_id' => $plan['id'], 'sure' => true, 'print' => $shown['print']]);
            $h->assertSame([], $out['published'], $path);
            $h->assertSame([$newer], array_column($out['held'], 'change_id'), $path);
            $h->assertContains('changed in chat', $out['held'][0]['why']);
            $h->assertFalse(is_file($f['site'] . "/$path"), "$path is not live");
        }
    });

    $h->run('PLAN: A DRAFT CHANGED IN CHAT TO REMOVE A FILE THE PLAN NAMED IS HELD', function (Harness $h) use ($setUp, $keep, $verb, $more, $drafts, $css): void {
        [$f, , $ai, $chat] = $setUp($h, 1);
        $ai['answer'] = $more;
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: file/$css");
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        [$one] = $drafts($f);
        $newer = (int) $f['call']('prepareStage', [$chat, ['files' => [$css], 'plan' => 'Again.', 'revise_of' => $one]]);
        $f['call']('stageFor', [$newer])->markDeleted($css);
        $f['call']('finaliseProposal', [$newer, 'Again.']);
        $f['call']('retireReplaced', [$newer]);

        $shown = $verb($f, 'plan.show', ['plan_id' => $plan['id']]);
        $out = $verb($f, 'plan.publish', ['plan_id' => $plan['id'], 'sure' => true, 'print' => $shown['print']]);
        $h->assertSame([[], [$newer]], [$out['published'], array_column($out['held'], 'change_id')]);
        $h->assertContains('changed in chat', $out['held'][0]['why']);
        $h->assertTrue(is_file($f['site'] . "/$css"), 'Still there.');
    });

    $h->run('PLAN: A NEWER VERSION OF A LATER DRAFT STANDS ON THE SAME ONE, AND PUBLISHES AFTER IT', function (Harness $h) use ($setUp, $keep, $verb, $more, $drafts, $css): void {
        [$f, , $ai, $chat] = $setUp($h, 1);
        $ai['answer'] = $more;
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: file/$css\nGROUP: B | b\nEACH: Add.\nITEMS: file/$css");
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $f['handler']->runPlan($plan['id']);
        [$lower, $upper] = $drafts($f);
        $newer = (int) $f['call']('prepareStage', [$chat, ['files' => [$css], 'plan' => 'Again.', 'revise_of' => $upper]]);
        $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$newer])['stage_dir'];
        file_put_contents("$dir/$css", "/* again */\n", FILE_APPEND);
        $f['call']('finaliseProposal', [$newer, 'Again.']);
        $approve = static fn (int $change) => $verb($f, 'change.approve', ['change_id' => $change, 'confirm_large' => true]);
        $h->assertContains('Publish the earlier draft first', FeatureFixture::refusal(static fn () => $approve($newer)));
        // A newer version of the lower one has the highest number and still lies lowest.
        $lowest = (int) $f['call']('prepareStage', [$chat, ['files' => [$css], 'plan' => 'Once more.', 'revise_of' => $lower]]);
        $f['call']('finaliseProposal', [$lowest, 'Once more.']);
        $out = $verb($f, 'plan.publish', ['plan_id' => $plan['id'], 'sure' => true]);
        $h->assertSame([$lowest, $newer], $out['published'], json_encode($out['held']));
        $h->assertContains("/* more */\n/* more */\n/* again */\n", (string) file_get_contents($f['site'] . "/$css"));
    });

    $h->run('PLAN: A PRESS PUBLISHES WHAT THE CARD SHOWED, NOTHING MADE OR CHANGED SINCE; A FILE MOSTLY TAKEN AWAY KEEPS ITS OWN YES', function (Harness $h) use ($setUp, $keep, $refs, $verb, $drafts): void {
        [$f, , , $chat] = $setUp($h, 40);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 36));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        [$first, $second] = $drafts($f);
        $shown = $verb($f, 'plan.show', $id)['print'];
        $h->assertSame(3, count($shown));
        $h->assertContains('Nothing was published', FeatureFixture::refusal(static fn () => $verb($f, 'plan.publish', $id + ['sure' => true, 'print' => null])));
        $f['db']->execute('UPDATE changes SET diff_fingerprint = ? WHERE id = ?', ['other', $second]);
        $out = $verb($f, 'plan.publish', $id + ['sure' => true, 'print' => [$first => $shown[$first], $second => $shown[$second]]]);
        $h->assertSame([[$first], [$second]], [$out['published'], array_column($out['held'], 'change_id')], json_encode($out));
        $h->assertSame(2, count($out['plan']['print']), 'The third stays a draft.');
    });

    $h->run('PLAN: A PLAN\'S DRAFTS ARE THE AI\'S, SO NEW WORDS ON MANY PAGES ARE ASKED, AND ONLY THE PRESS ANSWERS', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 20);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 18));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $asked = $verb($f, 'plan.publish', $id + ['confirm_large' => true]);
        $h->assertContains('many pages', $asked['held'][0]['why'] ?? json_encode($asked));
        $h->assertSame(1, count($verb($f, 'plan.publish', $id + ['sure' => true])['published']));
    });

    $h->run('PLAN: ONE PRESS DOES NOT SAY YES TO TAKING MOST OF A FILE AWAY', function (Harness $h) use ($setUp, $keep, $verb): void {
        [$f, , $ai, $chat] = $setUp($h, 1);
        $css = 'wp-content/themes/demo/style.css';
        $was = str_repeat(".a { color: navy; }\n", 100);
        file_put_contents($f['site'] . "/$css", $was);
        $ai['answer'] = static fn (array $things): string => (string) json_encode([$things[0]['ref'] => [[$things[0]['now'], ".a { color: navy; }\n"]]]);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Tidy.\nITEMS: file/$css");
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $out = $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertContains($css . ': Removes', $out['held'][0]['why'] ?? json_encode($out));
        $h->assertSame([[], $was], [$out['published'], file_get_contents($f['site'] . "/$css")]);
    });

    // A website that says when it is read, so that something can happen at that moment.
    $reading = static function (array $f, ArrayObject $site, Closure $then): void {
        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site, $then): array {
            $d = json_decode($body, true);
            $say = static fn (array $more, int $status = 200): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];
            $item = static fn (string $ref): array => ['ref' => $ref, 'type' => 'product', 'id' => (int) explode('/', $ref)[1], 'field' => 'content',
                'title' => 'Thing', 'url' => 'https://site.example/', 'builder' => '', 'value' => $site[$ref]];

            if ($d['op'] === 'write') {
                $site[$d['ref']] = $d['value'];

                return $say(['sha' => hash('sha256', $d['value'])]);
            }

            // Some requests name no page at all.
            if ($d['op'] !== 'reads' && !isset($d['ref'])) {
                return $say(['error' => 'no such page content'], 404);
            }

            $then();

            return $say($d['op'] === 'reads' ? ['items' => array_map($item, $d['refs'])] : ['item' => $item($d['ref'])]);
        });
    };

    $h->run('PLAN: A DRAFT REWRITTEN WHILE THE WEBSITE WAS BEING READ AT PUBLISH IS HELD', function (Harness $h) use ($setUp, $keep, $verb, $more, $drafts, $reading, $css): void {
        [$f, $site, $ai, $chat] = $setUp($h, 2);
        $was = file_get_contents($f['site'] . "/$css");
        $ai['answer'] = $more;
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: product/1/content, product/2/content, file/$css");
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        [$draft] = $drafts($f);
        $shown = $verb($f, 'plan.show', $id)['print'];
        $once = new ArrayObject();
        $reading($f, $site, static function () use ($f, $draft, $once, $css): void {
            if (count($once) === 0) {
                $once[] = 1;
                $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$draft])['stage_dir'];
                file_put_contents("$dir/$css", "/* not seen */\n", FILE_APPEND);
                $f['call']('finaliseProposal', [$draft, 'Again.']);
            }
        });

        $out = $verb($f, 'plan.publish', $id + ['sure' => true, 'print' => $shown]);
        $h->assertSame([[], [$draft]], [$out['published'], array_column($out['held'], 'change_id')], json_encode($out['held']));
        $h->assertSame($was, file_get_contents($f['site'] . "/$css"), 'What was not seen never goes live.');
    });

    $h->run('PLAN: UNDO TAKES DOWN THE NEWEST TO GO LIVE FIRST, WHATEVER STOOD ON WHAT', function (Harness $h) use ($setUp, $keep, $verb, $more, $css): void {
        [$f, , $ai, $chat] = $setUp($h, 1);
        $was = file_get_contents($f['site'] . "/$css");
        $ai['answer'] = $more;
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: file/$css\nGROUP: B | b\nEACH: Add.\nITEMS: file/$css\nGROUP: C | c\nTICKED: no | Ask.\nEACH: Add.\nITEMS: file/$css");
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $f['clock']->advance(60);
        $verb($f, 'plan.run', $id + ['groups' => array_column($plan['groups'], 'id')]);
        $f['handler']->runPlan($plan['id']);
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $back = $verb($f, 'plan.undo', $id);
        $h->assertSame([3, []], [count($back['undone']), $back['held']], json_encode($back['held']));
        $h->assertSame($was, file_get_contents($f['site'] . "/$css"));
    });

    $h->run('PLAN: A LIVE GROUP ON OTHER THINGS IS NOT BLAMED WHEN AN UNDO IS REFUSED', function (Harness $h) use ($setUp, $keep, $verb, $more): void {
        [$f, $site, $ai, $chat] = $setUp($h, 2);
        $ai['answer'] = $more;
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: product/1/content\nGROUP: B | b\nEACH: Add.\nITEMS: product/2/content");
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $site['product/1/content'] = 'By hand.';
        $back = $verb($f, 'plan.undo', $id + ['group_id' => $plan['groups'][0]['id']]);
        $h->assertSame(1, count($back['held']), json_encode($back));
        $h->assertFalse(str_contains($back['held'][0]['why'], 'Undo “B” first'), $back['held'][0]['why']);
    });

    $h->run('PLAN: AN ITEM LEFT OUT WHILE THE WORKER IS READING IS NOT DRAFTED', function (Harness $h) use ($setUp, $keep, $refs, $verb, $reading): void {
        [$f, $site, , $chat] = $setUp($h, 8);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 5));
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $reading($f, $site, static function () use ($f): void {
            $f['db']->execute("UPDATE plan_items SET state = 'left_out' WHERE ref = 'product/5/content' AND state = 'todo'");
        });
        $f['handler']->runPlan($plan['id']);
        $counts = $verb($f, 'plan.show', ['plan_id' => $plan['id']])['counts'];
        $h->assertSame([1, 1], [$counts['review'] ?? 0, $counts['left_out'] ?? 0], json_encode($counts));
    });

    $h->run('PLAN: A DRAFT IS LINKED TO ALL ITS ITEMS OR NOT KEPT, AND A STOP OR UNTICK THAT LANDS WHILE IT IS WRITTEN DROPS IT', function (Harness $h) use ($setUp, $keep, $refs, $verb, $drafts): void {
        foreach (
            [
            "BEFORE UPDATE OF state ON plan_items WHEN NEW.state = 'made' AND NEW.ref = 'product/5/content' BEGIN SELECT RAISE(ABORT, 'disk'); END",
            'AFTER INSERT ON changes BEGIN UPDATE plan_groups SET stop = 1; END',
            'AFTER INSERT ON changes BEGIN UPDATE plan_groups SET ticked = 0; END',
            ] as $when
        ) {
            [$f, , , $chat] = $setUp($h, 8);
            $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 5));
            $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
            $f['db']->execute('CREATE TRIGGER t ' . $when);
            $f['handler']->runPlan($plan['id']);
            $states = array_column($f['db']->select('SELECT state FROM plan_items ORDER BY id'), 'state');
            $h->assertSame([[], ['todo', 'todo']], [$drafts($f), $states], $when);
        }
    });

    $h->run('PLAN: THE DAY\'S LAST REQUEST IS TAKEN BY ONE WORKER ONLY', function (Harness $h) use ($setUp, $refs, $verb, $reading): void {
        [$f, $site, $ai] = $setUp($h, 8);
        $chat = (int) $f['client']->call('conversation.create', $f['editor']['auth'] + ['title' => 'theirs'])['id'];
        $plan = $f['call']('planKeep', [$chat, 'x', 'x', PlanReply::parse("GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 4))]);
        $f['db']->execute("INSERT INTO settings (name, value, updated_at) VALUES ('daily_limit', '1', 0)");
        $verb($f, 'plan.run', ['plan_id' => $plan['id']], 'editor');
        // Another worker of theirs takes it while this one reads the website.
        $reading($f, $site, static function () use ($f, $chat): void {
            $f['db']->execute(
                "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at) VALUES (?, 'plan', 'x', 'complete', '', ?)",
                [$chat, $f['clock']->now()]
            );
        });
        $f['handler']->runPlan($plan['id']);
        $h->assertSame(0, $ai['turns']);
        $now = $verb($f, 'plan.show', ['plan_id' => $plan['id']], 'editor');
        $h->assertSame(['stopped', 1], [$now['state'], $now['counts']['todo'] ?? 0]);
    });

    $h->run('PLAN: "DO THIS GROUP" ON A STOPPED PLAN STARTS THAT GROUP ONLY', function (Harness $h) use ($setUp, $keep, $refs, $verb): void {
        [$f, , , $chat] = $setUp($h, 8);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 5) . "\nGROUP: B | b\nTICKED: no | Ask.\nEACH: Write.\nITEMS: " . $refs(6, 7));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $verb($f, 'plan.stop', $id);
        $verb($f, 'plan.run', $id + ['groups' => array_column($plan['groups'], 'id')]);
        $f['handler']->runPlan($plan['id']);
        $now = $verb($f, 'plan.show', $id);
        $h->assertSame([['todo' => 2], ['review' => 2]], array_column($now['groups'], 'counts'), json_encode($now));
    });

    $h->run('PLAN: A FILE MADE ON A DRAFT THAT WAS DISCARDED MID-TURN IS ASKED AGAIN', function (Harness $h) use ($setUp, $keep, $verb, $more, $drafts, $css): void {
        [$f, , $ai, $chat] = $setUp($h, 1);
        $ai['answer'] = $more;
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Add.\nITEMS: file/$css\nGROUP: B | b\nEACH: Add.\nITEMS: file/$css");
        $verb($f, 'plan.run', ['plan_id' => $plan['id']]);
        $seen = new ArrayObject();
        $ai['answer'] = static function (array $things) use ($more, $seen): string {
            $seen[] = $things[0]['now'];

            return $more($things);
        };
        $ai['during'] = static function (int $turn) use ($f, $verb, $drafts): void {
            if ($turn === 2) {
                $verb($f, 'change.reject', ['change_id' => $drafts($f)[0]]);
            }
        };
        $f['handler']->runPlan($plan['id']);
        $counts = $verb($f, 'plan.show', ['plan_id' => $plan['id']])['counts'];
        $h->assertSame([3, 1, 0], [$ai['turns'], $counts['review'] ?? 0, $counts['failed'] ?? 0], json_encode($counts));
        $h->assertContains('/* more */', $seen[1], 'The second group is shown the words of the draft it stands on.');
    });

    // A website that takes several writes in one request. $site['how']: 'late' saves after the answer is given up on,
    // 'dies' saves two and then answers nothing whole, 'old' does not know the request.
    $loads = static function (array $f, ArrayObject $site, ArrayObject $asked): void {
        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site, $asked): array {
            $d = json_decode($body, true);
            $asked[] = $d['op'];
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];
            $item = static fn (string $ref): array => ['ref' => $ref, 'type' => 'product', 'id' => (int) explode('/', $ref)[1], 'field' => 'content',
                'title' => 'Thing', 'url' => 'https://site.example/', 'builder' => '', 'value' => $site[$ref]];
            $write = static function (array $one) use ($site): array {
                if (hash('sha256', $site[$one['ref']]) !== $one['expect']) {
                    return [409, ['error' => 'changed']];
                }

                if (in_array($one['ref'], $site['refuses'] ?? [], true)) {
                    return [200, ['sha' => hash('sha256', $site[$one['ref']])]];
                }

                $site[$one['ref']] = $one['value'];

                return [200, ['sha' => hash('sha256', $one['value'])]];
            };

            if ($d['op'] === 'writes' && ($site['how'] ?? '') !== 'old') {
                $done = [];

                foreach ($d['writes'] as $place => $one) {
                    if (($site['how'] ?? '') === 'late' || (($site['how'] ?? '') === 'dies' && $place === 2)) {
                        return ['status' => 500, 'body' => '<p>There has been a critical error.</p>'];
                    }

                    [$status, $answer] = $write($one);
                    $done[] = ['ref' => $one['ref'], 'status' => $status] + $answer;

                    if ($status !== 200 || ($answer['sha'] === $one['expect'] && $one['value'] !== $site[$one['ref']])) {
                        break;
                    }
                }

                return $say(200, ['items' => $done]);
            }

            if ($d['op'] === 'write') {
                return $say(...$write($d));
            }

            if ($d['op'] === 'reads') {
                return $say(200, ['items' => array_map($item, $d['refs'])]);
            }

            return isset($d['ref'], $site[$d['ref']]) ? $say(200, ['item' => $item($d['ref'])]) : $say(404, ['error' => 'no such page content']);
        });
    };
    $made = static function (Harness $h, string $how) use ($setUp, $keep, $refs, $verb, $loads): array {
        [$f, $site, , $chat] = $setUp($h, 8);
        $plan = $keep($f, $chat, "GROUP: A | a\nEACH: Write.\nITEMS: " . $refs(4, 6));
        $id = ['plan_id' => $plan['id']];
        $verb($f, 'plan.run', $id);
        $f['handler']->runPlan($plan['id']);
        $site['how'] = $how;
        $asked = new ArrayObject();
        $loads($f, $site, $asked);
        $words = static fn (): array => array_map(static fn (int $n): bool => $site["product/$n/content"] !== '', range(4, 6));

        return [$f, $site, $asked, $id, $words];
    };
    $count = static fn (ArrayObject $asked, string $op): int => array_count_values($asked->getArrayCopy())[$op] ?? 0;

    $h->run('PLAN: A DRAFT IS SAVED AND UNDONE IN ONE LOAD OF THE WEBSITE; AN OLDER PLUGIN GETS ONE AT A TIME', function (Harness $h) use ($made, $verb, $count): void {
        foreach (['' => [1, 0], 'old' => [1, 3]] as $how => [$many, $single]) {
            [$f, , $asked, $id, $words] = $made($h, $how);
            $out = $verb($f, 'plan.publish', $id + ['sure' => true]);
            $h->assertSame([1, array_fill(0, 3, true)], [count($out['published']), $words()], json_encode($out['held']));
            $h->assertSame([$many, $single], [$count($asked, 'writes'), $count($asked, 'write')], $how);
            $asked->exchangeArray([]);
            $out = $verb($f, 'plan.undo', $id);
            $h->assertSame([1, array_fill(0, 3, false)], [count($out['undone']), $words()], json_encode($out['held']));
            $h->assertSame([$many, $single], [$count($asked, 'writes'), $count($asked, 'write')], $how);
        }
    });

    $h->run('PLAN: ONE THING THE WEBSITE REFUSES IN A LOAD IS LEFT OUT AND THE REST ARE SAVED', function (Harness $h) use ($made, $verb): void {
        [$f, $site, , $id, $words] = $made($h, '');
        $site['refuses'] = ['product/5/content'];
        $out = $verb($f, 'plan.publish', $id + ['sure' => true]);
        $h->assertSame([1, [true, false, true]], [count($out['published']), $words()], json_encode($out['held']));
        $h->assertSame([1, 2], [$out['plan']['counts']['failed'] ?? 0, $out['plan']['counts']['live'] ?? 0], json_encode($out['plan']['counts']));
    });

    $h->run('PLAN: A LOAD THAT ANSWERS LATE OR DIES HALF WAY IS NOT CONFIRMED AND NOTHING IS WRITTEN TWICE', function (Harness $h) use ($made, $verb, $count): void {
        // Nothing to be seen yet, then two saved: those two are put back, one at a time.
        foreach (['late' => 0, 'dies' => 2] as $how => $back) {
            [$f, , $asked, $id, $words] = $made($h, $how);
            $out = $verb($f, 'plan.publish', $id + ['sure' => true]);
            $h->assertSame([[], array_fill(0, 3, false)], [$out['published'], $words()], $how . json_encode($out['held']));
            $h->assertContains('did not confirm', $out['held'][0]['why'], $how);
            $h->assertSame([1, $back, 1], [$count($asked, 'writes'), $count($asked, 'write'), $count($asked, 'reads') - 1], $how);
            $h->assertSame(0, $verb($f, 'plan.show', $id)['counts']['live'] ?? 0, $how);
        }
    });

    $h->run('PLAN: AN UNDO WHOSE LOAD DIES HALF WAY PUTS BACK WHAT IT TOOK DOWN AND SAYS IT IS NOT CONFIRMED', function (Harness $h) use ($made, $verb): void {
        [$f, $site, , $id, $words] = $made($h, '');
        $verb($f, 'plan.publish', $id + ['sure' => true]);
        $site['how'] = 'dies';
        $out = $verb($f, 'plan.undo', $id);
        $h->assertSame([[], array_fill(0, 3, true)], [$out['undone'], $words()], json_encode($out['held']));
        $h->assertContains('did not confirm', $out['held'][0]['why']);
    });
};
