<?php

declare(strict_types=1);

use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A plan's words belong to one thing: what another already says is asked for again, and the
 * writer is told what it needs to know to say something of its own. Website and AI stood in for.
 */
return static function (Harness $h): void {
    /**
     * @param array<int, string> $names product names by id
     * @param array<string, string> $values what the site holds, by reference
     */
    $setUp = static function (Harness $h, array $names, array $values = [], array $links = []): array {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        $site = new ArrayObject($values);

        foreach ($names as $id => $name) {
            $site["product/$id/content"] ??= '';
        }

        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site, $names, $links): array {
            $d = json_decode($body, true);
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];

            if ($d['op'] === 'things') {
                $items = [];

                foreach ($names as $id => $name) {
                    $items[] = ['id' => $id, 'type' => 'product', 'title' => $name, 'url' => "https://site.example/product/thing-$id/",
                        'words' => trim(strip_tags($site["product/$id/content"] ?? '')), 'excerpt' => $site["product/$id/excerpt"] ?? '', 'links' => $links[$id] ?? []];
                }

                return $say(200, ['items' => $items, 'pictures' => [], 'others' => [], 'total' => count($items)]);
            }

            $ref = (string) ($d['ref'] ?? '');

            if (!isset($site[$ref])) {
                return $say(404, ['error' => 'no such page content']);
            }

            [$type, $id, $field] = explode('/', $ref);

            return $say(200, ['item' => ['ref' => $ref, 'type' => $type, 'id' => (int) $id, 'field' => $field, 'title' => $names[(int) $id],
                'url' => "https://site.example/product/thing-$id/", 'builder' => '', 'value' => $site[$ref]]]);
        });

        // The AI: answers each call with what the test says, and keeps what it was given.
        $ai = new ArrayObject(['answer' => null, 'asked' => [], 'prompt' => '']);
        $f['handler']->useImprove(null, null, static function (string $prompt, string $folder, ?Closure $onEvent = null) use ($ai): array {
            $things = json_decode(substr($prompt, (int) strpos($prompt, "\n\n[") + 2), true);
            $ai['prompt'] = $prompt;
            $ai['asked'] = [...$ai['asked'], $things];
            $out = [];

            foreach ($things as $thing) {
                $out[$thing['ref']] = ($ai['answer'])($thing, count($ai['asked']));
            }

            return ['text' => json_encode($out)];
        });
        $f['handler']->planLauncher = static fn (int $plan): bool => true;
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];
        $make = static function (string $items, string $request = 'What is wrong with my shop?') use ($f, $chat): array {
            $plan = $f['call']('planKeep', [$chat, 'My shop', $request, PlanReply::parse("GROUP: A | a\nEACH: Write.\nITEMS: $items")]);
            $f['client']->call('plan.run', $f['owner']['auth'] + ['plan_id' => $plan['id']]);
            $f['handler']->runPlan($plan['id']);

            $show = static fn (array $more = []): array => $f['client']->call('plan.show', $f['owner']['auth'] + ['plan_id' => $plan['id']] + $more);

            // The counts of the plan, and every item of its group with the reason it has.
            return $show() + $show(['group_id' => $plan['groups'][0]['id']]);
        };
        $kept = static fn (): array => array_column($f['db']->select('SELECT ref, after_value FROM change_content ORDER BY ref'), 'after_value', 'ref');

        return [$f, $ai, $make, $kept];
    };

    $table = 'A low table for the living room, a place for a cup or a book.';

    $h->run('PLAN: TWO THINGS OF ONE NAME DO NOT GET THE SAME WORDS; THE SECOND IS ASKED AGAIN AND TOLD WHAT TO DIFFER FROM', function (Harness $h) use ($setUp, $table): void {
        [, $ai, $make, $kept] = $setUp($h, [1 => 'Vetch Oak Table', 2 => 'Vetch Oak Table']);
        $ai['answer'] = static fn (array $thing, int $turn): string => $turn === 1 ? "<p>The Vetch Oak Table. $table</p>" : '<p>Oak, low and wide, made to sit beside a sofa.</p>';
        $now = $make('product/1/content, product/2/content');

        $h->assertSame(2, $now['counts']['review'] ?? 0, json_encode($now));
        $h->assertSame(['product/1/content' => "<p>The Vetch Oak Table. $table</p>", 'product/2/content' => '<p>Oak, low and wide, made to sit beside a sofa.</p>'], $kept());
        $h->assertSame(['product/2/content'], array_column($ai['asked'][1], 'ref'), 'Only the repeated one is asked again.');
        $h->assertContains($table, implode(' ', $ai['asked'][1][0]['differ_from'] ?? []), json_encode($ai['asked'][1]));
    });

    $h->run('PLAN: STILL THE SAME WORDS THE SECOND TIME, IT IS LEFT OUT WITH THE REASON', function (Harness $h) use ($setUp, $table): void {
        [, $ai, $make, $kept] = $setUp($h, [1 => 'Vetch Oak Table', 2 => 'Vetch Oak Table']);
        // Levelled before they are compared: capitals, spaces and the thing's own name do not make words new.
        $ai['answer'] = static fn (array $thing): string => $thing['ref'] === 'product/1/content' ? "<p>Vetch Oak Table: $table</p>" : '<p>  ' . strtoupper($table) . '</p>';
        $now = $make('product/1/content, product/2/content');

        $h->assertSame([1, 1, 0], [$now['counts']['review'] ?? 0, $now['counts']['left_out'] ?? 0, $now['counts']['failed'] ?? 0], json_encode($now));
        $h->assertSame([1, 0], [$now['sum']['left_out'], $now['rest']], 'Left out, and not what "Do the rest" starts.');
        $h->assertContains('The same words as Vetch Oak Table. Ask for it alone.', json_encode($now));
        $h->assertSame(['product/1/content'], array_keys($kept()));
        $h->assertSame(2, count($ai['asked']), 'Asked again once, not more.');
    });

    $h->run('PLAN: WORDS THE SITE ALREADY HAS ON ANOTHER THING, OR THAT THE PLAN MADE IN AN EARLIER TURN, ARE NOT GIVEN AGAIN', function (Harness $h) use ($setUp, $table): void {
        $names = [1 => 'Alder Table', 2 => 'Bramble Table', 3 => 'Cedar Table', 4 => 'Dune Table', 5 => 'Eddy Table', 6 => 'Fen Table'];
        [, $ai, $make, $kept] = $setUp($h, $names, ['product/6/content' => "<p>$table</p>"]);
        $ai['answer'] = static function (array $thing) use ($table): string {
            return match ($thing['ref']) {
                // As the site's sixth product says already.
                'product/1/content' => "<p>$table</p>",
                'product/2/content' => '<p>Bramble Table is sturdy, plain and made for daily meals.</p>',
                'product/3/content' => '<p>Cedar is a warm wood that suits a kitchen or a hall.</p>',
                // As the second, written one turn earlier.
                'product/4/content' => '<p>Dune Table is sturdy, plain and made for daily meals.</p>',
                default => '<p>Eddy stands on four turned legs and tucks into a corner.</p>',
            };
        };
        $now = $make(implode(', ', array_map(static fn (int $id): string => "product/$id/content", range(1, 5))));

        $h->assertSame(['product/2/content', 'product/3/content', 'product/5/content'], array_keys($kept()), json_encode($now));
        $h->assertContains('The same words as Fen Table. Ask for it alone.', json_encode($now));
        $h->assertContains('The same words as Bramble Table. Ask for it alone.', json_encode($now));
    });

    $h->run('PLAN: A SMALL MEND OF WORDS THAT WERE ALIKE ALREADY IS NOT A REPEAT', function (Harness $h) use ($setUp): void {
        $old = '<p>A low table for the living room, a plaec for a cup or a book.</p>';
        [, $ai, $make] = $setUp($h, [1 => 'Vetch Oak Table', 2 => 'Vetch Oak Table'], ['product/1/content' => $old, 'product/2/content' => $old]);
        $ai['answer'] = static fn (): string => str_replace('plaec', 'place', $old);
        $now = $make('product/1/content, product/2/content');

        $h->assertSame(2, $now['counts']['review'] ?? 0, json_encode($now));
        $h->assertSame(1, count($ai['asked']));
    });

    $h->run('PLAN: THE WRITER IS TOLD WHICH THINGS SHARE A NAME AND WHAT TELLS THEM APART, AND THAT A THING IN DOUBT IS LEFT OUT, NOT WRITTEN AROUND', function (Harness $h) use ($setUp): void {
        [, $ai, $make] = $setUp($h, [1 => 'Vetch Oak Table', 2 => 'Vetch Oak Table', 3 => 'Alder Stool'], ['product/2/excerpt' => 'A table with two drawers and a shelf below.']);
        $ai['answer'] = static fn (array $thing): string => '<p>Words written for number ' . $thing['ref'] . ' and no other.</p>';
        $make('product/1/content, product/3/content');
        [$table, $stool] = $ai['asked'][0];

        $h->assertSame(['this_one' => ['address' => 'thing-1'], 'others' => [['address' => 'thing-2']]], $table['same_name'] ?? null, json_encode($table));
        $h->assertTrue(!isset($stool['same_name']), json_encode($stool));
        $h->assertContains('disagree', $ai['prompt']);
        $h->assertTrue(!str_contains($ai['prompt'], 'state that fact nowhere'), $ai['prompt']);
        $h->assertContains('same_name', $ai['prompt']);
    });

    $h->run('PLAN: A SHORT TEXT IS WRITTEN FROM THE WORDS AS THE PLAN LEAVES THEM, NOT AS THEY WERE', function (Harness $h) use ($setUp): void {
        [$f, $ai, $make] = $setUp($h, [1 => 'Mallow Oak Table'], ['product/1/content' => '<p>Lorem ipsum about an oak table.</p>', 'product/1/excerpt' => '']);
        $ai['answer'] = static fn (array $thing): string => $thing['field'] === 'content' ? '<p>A table made of pine for four people to eat at.</p>' : 'A pine table that seats four.';
        $make("product/1/content\nGROUP: B | b\nEACH: Shorten.\nITEMS: product/1/excerpt");

        $asked = array_merge(...$ai['asked']);
        $excerpt = array_values(array_filter($asked, static fn (array $t): bool => $t['field'] === 'excerpt'))[0];
        $h->assertSame('A table made of pine for four people to eat at.', $excerpt['about'] ?? '', json_encode($asked));
    });

    $h->run('PLAN: WORDS THE OWNER GAVE TO BE PUT ON MANY THINGS ARE NOT TOUCHED', function (Harness $h) use ($setUp): void {
        [, $ai, $make] = $setUp(
            $h,
            [1 => 'Alder Table', 2 => 'Bramble Table', 3 => 'Cedar Table'],
            ['product/1/excerpt' => '', 'product/2/excerpt' => '', 'product/3/excerpt' => '']
        );
        $ai['answer'] = static fn (): string => '<p>Delivered to your door in five working days.</p>';
        $now = $make('product/1/excerpt, product/2/excerpt, product/3/excerpt', 'Put "Delivered to your door in five working days." as the short description of every product');

        $h->assertSame(3, $now['counts']['review'] ?? 0, json_encode($now));
        $h->assertSame(1, count($ai['asked']), 'Nothing is asked again.');
        $h->assertContains('unless the request gives the words', $ai['prompt']);
    });

    $h->run('PLAN: A SENTENCE THE OWNER GAVE IS ADDED TO TWO THINGS WHOSE WORDS WERE ALIKE', function (Harness $h) use ($setUp, $table): void {
        [, $ai, $make] = $setUp($h, [1 => 'Vetch Oak Table', 2 => 'Vetch Oak Table'], ['product/1/content' => "<p>$table</p>", 'product/2/content' => "<p>$table</p>"]);
        $ai['answer'] = static fn (array $thing): string => $thing['now'] . '<p>Every order is packed by hand in our own workshop and sent out on a weekday.</p>';
        $now = $make('product/1/content, product/2/content', 'Add "Every order is packed by hand in our own workshop and sent out on a weekday." to every product');

        $h->assertSame(2, $now['counts']['review'] ?? 0, json_encode($now));
    });

    $h->run('PLAN: A LINE THE OWNER GAVE WITH EACH THING\'S NAME IN IT IS NOT A REPEAT', function (Harness $h) use ($setUp): void {
        $names = [1 => 'Alder Table', 2 => 'Bramble Table', 3 => 'Cedar Table'];
        [, $ai, $make] = $setUp($h, $names, ['product/1/excerpt' => '', 'product/2/excerpt' => '', 'product/3/excerpt' => '']);
        $ai['answer'] = static fn (array $thing): string => 'Buy the ' . $thing['title'] . ' online with free delivery to your door.';
        $now = $make('product/1/excerpt, product/2/excerpt, product/3/excerpt', 'Set every short description to "Buy the [name] online with free delivery to your door."');

        $h->assertSame(3, $now['counts']['review'] ?? 0, json_encode($now));
        $h->assertSame(1, count($ai['asked']), 'Nothing is asked again.');
    });

    $h->run('PLAN: WORDS THE OWNER GAVE TAKE THE PLACE OF OTHERS IN EVERY SHORT TEXT THAT HELD THEM', function (Harness $h) use ($setUp): void {
        $old = 'Sent by second class post.';
        [, $ai, $make] = $setUp($h, [1 => 'Alder Table', 2 => 'Bramble Table', 3 => 'Cedar Table'], ['product/1/excerpt' => $old, 'product/2/excerpt' => $old, 'product/3/excerpt' => $old]);
        $ai['answer'] = static fn (): string => 'Sent by tracked courier.';
        $now = $make('product/1/excerpt, product/2/excerpt, product/3/excerpt', 'We send by tracked courier now, please say so on every product.');

        $h->assertSame(3, $now['counts']['review'] ?? 0, json_encode($now));
        $h->assertSame(1, count($ai['asked']), 'Nothing is asked again.');
    });

    $h->run('PLAN: THE WRITER IS TOLD THAT A MEND STAYS A MEND, WHATEVER ANOTHER THING OF THE NAME SAYS', function (Harness $h) use ($setUp, $table): void {
        [, $ai, $make] = $setUp($h, [1 => 'Vetch Oak Table', 2 => 'Vetch Oak Table'], ['product/1/content' => "<p>$table</p>", 'product/2/content' => "<p>$table</p>"]);
        $ai['answer'] = static fn (array $thing): string => str_replace('cup', 'mug', $thing['now']);
        $make('product/1/content, product/2/content', 'Say mug, not cup.');

        $h->assertContains('Where this group only asks for a mend', $ai['prompt']);
    });

    $h->run('PLAN: MANY THINGS WITH ONE LONG TEXT ARE MENDED WITHOUT THE SERVER GRINDING', function (Harness $h) use ($setUp): void {
        $old = '<p>' . str_repeat('A low table for the living room, a plaec for a cup or a book. ', 20) . '</p>';
        $names = $values = [];

        foreach (range(1, 48) as $id) {
            $names[$id] = "Table $id";
            $values["product/$id/content"] = $old;
        }

        [, $ai, $make] = $setUp($h, $names, $values);
        $ai['answer'] = static fn (): string => str_replace('plaec', 'place', $old);
        $from = microtime(true);
        $now = $make(implode(', ', array_map(static fn (int $id): string => "product/$id/content", range(1, 48))));

        $h->assertSame(48, $now['counts']['review'] ?? 0, json_encode($now['counts']));
        $h->assertTrue(microtime(true) - $from < 12, sprintf('Took %.1f s.', microtime(true) - $from));
    });

    $h->run('PLAN: TAKING AWAY THE ONE SENTENCE THAT TOLD TWO THINGS APART IS NOT A SMALL MEND', function (Harness $h) use ($setUp, $table): void {
        [, $ai, $make] = $setUp(
            $h,
            [1 => 'Vetch Oak Table', 2 => 'Vetch Oak Table'],
            ['product/1/content' => "<p>$table</p><p>This one is small.</p>", 'product/2/content' => "<p>$table</p><p>It has two deep drawers, a shelf under them and four turned legs, and seats six people at a push.</p>"]
        );
        $ai['answer'] = static fn (): string => "<p>$table</p>";
        $now = $make('product/1/content, product/2/content');

        $h->assertSame([1, 1], [$now['counts']['review'] ?? 0, $now['counts']['left_out'] ?? 0], json_encode($now));
    });

    $h->run('PLAN: THE SAME SENTENCE NAMING ONE OF THE TWO IS STILL THE SAME SENTENCE', function (Harness $h) use ($setUp): void {
        [, $ai, $make] = $setUp($h, [1 => 'Oak Table', 2 => 'Dining Table']);
        $ai['answer'] = static fn (): string => '<p>Our Oak Table is made to be used each and every day.</p>';
        $now = $make('product/1/content, product/2/content');

        $h->assertSame([1, 1], [$now['counts']['review'] ?? 0, $now['counts']['left_out'] ?? 0], json_encode($now));
    });

    $h->run('PLAN: WORDS THE PLAN HAS WRITTEN OVER ARE FREE AGAIN', function (Harness $h) use ($setUp, $table): void {
        $names = [1 => 'Alder Table', 2 => 'Bramble Table', 3 => 'Cedar Table', 4 => 'Dune Table'];
        [, $ai, $make, $kept] = $setUp($h, $names, ['product/1/content' => "<p>$table</p>"]);
        $ai['answer'] = static fn (array $thing): string => $thing['ref'] === 'product/4/content' ? "<p>$table</p>" : '<p>Words written for number ' . $thing['ref'] . ' and no other.</p>';
        $now = $make(implode(', ', array_map(static fn (int $id): string => "product/$id/content", range(1, 4))));

        $h->assertSame(4, $now['counts']['review'] ?? 0, json_encode($now));
        $h->assertSame("<p>$table</p>", $kept()['product/4/content'] ?? '');
    });

    $h->run('PLAN: THE WORDS OF A DISCARDED DRAFT ARE NOT TAKEN', function (Harness $h) use ($setUp, $table): void {
        $names = [1 => 'Alder Table', 2 => 'Bramble Table', 3 => 'Cedar Table', 4 => 'Dune Table'];
        [$f, $ai, $make] = $setUp($h, $names);
        $ai['answer'] = static function (array $thing, int $turn) use ($f, $table): string {
            if ($turn > 1) {
                $f['db']->execute("UPDATE changes SET status = 'rejected'");
            }

            return in_array($thing['ref'], ['product/1/content', 'product/4/content'], true) ? "<p>$table</p>" : '<p>Words written for number ' . $thing['ref'] . ' and no other.</p>';
        };
        $now = $make(implode(', ', array_map(static fn (int $id): string => "product/$id/content", range(1, 4))));

        $h->assertTrue(!str_contains((string) json_encode($now), 'The same words as'), json_encode($now));
        $h->assertSame(2, count($ai['asked']), 'Nothing is asked again.');
    });

    $h->run('PLAN: THE WRITER IS TOLD THAT HOW IT KNOWS A THING IS NEVER PART OF THE WORDS', function (Harness $h) use ($setUp): void {
        [, $ai, $make] = $setUp($h, [1 => 'Alder Stool']);
        $ai['answer'] = static fn (): string => '<p>A stool for the hall or the kitchen.</p>';
        $make('product/1/content');

        $h->assertContains('never how you know a fact or what you worked out', $ai['prompt']);
    });

    $h->run('PLAN: THE WRITER IS TOLD NOT TO CUT A DATE SO THAT AN OLD NOTICE READS AS CURRENT', function (Harness $h) use ($setUp): void {
        [, $ai, $make] = $setUp($h, [1 => 'Alder Stool'], ['product/1/content' => '<p>Orders for spring 2023 are now open.</p>']);
        $ai['answer'] = static fn (array $thing): string => $thing['now'];
        $make('product/1/content');

        $h->assertContains('Never cut or change only the date of an offer, notice or event that is over', $ai['prompt']);
        $weigh = (string) file_get_contents(__DIR__ . '/../../skills/plan/SKILL.md');
        $h->assertContains('is never made current by changing or cutting its date', $weigh);
    });

    $h->run('PLAN: THE WRITER IS GIVEN THE ADDRESSES THAT ARE LINKED AND DO NOT EXIST, SO NO WORDS PROMISE THEM', function (Harness $h) use ($setUp): void {
        [, $ai, $make] = $setUp($h, [1 => 'Alder Stool', 2 => 'Fen Table'], [], [
            2 => ['/product/before-and-after/', 'https://site.example/product/thing-1/', '#', 'https://elsewhere.example/product/x/'],
        ]);
        $ai['answer'] = static fn (): string => '<p>A stool for the hall or the kitchen.</p>';
        $make('product/1/content');

        $h->assertContains('Never promise a page, a picture or a feature the site does not have.', $ai['prompt']);
        $h->assertContains('do not exist: /product/before-and-after/.', $ai['prompt']);
    });
};
