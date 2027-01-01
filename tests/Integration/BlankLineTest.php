<?php

declare(strict_types=1);

use Webgentic\Local\Cms\PageMarkup;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * A line left for the owner to fill in, "[your ...]", is never published as it stands.
 */
return static function (Harness $h): void {
    $css = F::CSS;
    $other = 'wp-content/themes/demo/other.css';
    $read = static fn (array $f, string $path): string => (string) file_get_contents($f['site'] . '/' . $path);

    $h->run('BLANK: a draft that adds a line to fill in is not published, and the rest of it can be', function (Harness $h) use ($css, $other, $read): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [
            $css => "h1 { color: red; }\n",
            $other => "p::after { content: '[your opening hours]'; }\n",
        ]);
        $approve = static fn (array $more = []) => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id] + $more);

        $why = F::refusal($approve);
        $h->assertContains('Fill in [your opening hours] first', $why);
        $h->assertContains('Nothing was published.', $why);
        $h->assertSame("h1 { color: navy; }\n", $read($f, $css), 'Not the other part either.');
        $h->assertSame("p { margin: 0; }\n", $read($f, $other));

        $approve(['files' => [$css]]);
        $h->assertSame("h1 { color: red; }\n", $read($f, $css), 'The part without the blank goes live.');
        $h->assertSame("p { margin: 0; }\n", $read($f, $other));
    });

    $h->run('BLANK: one that is live already, a shortcode and code in brackets hold nothing back', function (Harness $h) use ($css, $read): void {
        $f = F::make($h);
        file_put_contents($f['site'] . '/' . $css, "/* [your phone number] */\nh1 { color: navy; }\n");
        $new = "/* [your phone number] */\nh1 { color: red; }\n/* [contact-form-7 id=\"3\"] \$a['x'] [your-name] */\n";
        $id = F::waiting($f, $f['owner'], [$css => $new]);

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame($new, $read($f, $css));

        // A second blank of the same words is a new one.
        $again = F::waiting($f, $f['owner'], [$css => $new . "/* [your phone number] */\n"]);
        $h->assertContains('Fill in [your phone number] first', F::refusal(static fn () => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $again])));
    });

    $h->run('BLANK: a long one, or one wrapped over two lines, is held back too', function (Harness $h) use ($css, $read): void {
        $f = F::make($h);

        foreach (["[your opening hours\n   for each day]", '[your ' . str_repeat('opening hours ', 6) . ']'] as $blank) {
            $id = F::waiting($f, $f['owner'], [$css => "h1 { color: navy; }\n/* $blank */\n"]);
            $why = F::refusal(static fn () => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]));
            $h->assertContains('Fill in [your', $why);
        }

        $h->assertSame("h1 { color: navy; }\n", $read($f, $css));
    });

    $h->run('BLANK: a timed publish of such a draft does not go out', function (Harness $h) use ($css, $read): void {
        $f = F::make($h);
        $id = F::waiting($f, $f['owner'], [$css => "h1::after { content: '[Your address]'; }\n"]);
        $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600]);
        $f['clock']->advance(700);

        $h->assertSame([$id], $f['handler']->runSchedules()['failed']);
        $h->assertSame("h1 { color: navy; }\n", $read($f, $css));
        $h->assertContains('Fill in [Your address] first', (string) $f['db']->selectOne('SELECT schedule_error FROM changes WHERE id = ?', [$id])['schedule_error']);
    });

    $h->run('BLANK: a draft\'s page content may hold one, and nothing else in brackets', function (Harness $h): void {
        $problem = static fn (string $after, bool $blanks = true): ?string => PageMarkup::problem('<p>About.</p>', '<p>About.</p>' . $after, [], $blanks);

        $h->assertNull($problem('<p>[your opening hours]</p>'));
        $h->assertContains('shortcode', (string) $problem('<p>[your opening hours]</p>', false), 'A plan\'s writer is still held to words.');

        foreach (['[gallery]', '[yours now]', '[your <b>]', '[your x="1"]', '[your x] and [/your]', '<p title="[your x]">a</p>', '<[your x]>'] as $other) {
            $h->assertTrue($problem($other) !== null, $other);
        }
    });

    $h->run('BLANK: in page content it is refused and nothing is written to the site', function (Harness $h): void {
        $f = F::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        $site = new ArrayObject(['page/1/content' => '<p>About us.</p>', 'writes' => 0]);
        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site): array {
            $d = json_decode($body, true);
            $ref = (string) ($d['ref'] ?? 'page/1/content');

            if (($d['op'] ?? '') === 'write') {
                $site['writes'] = $site['writes'] + 1;
                $site[$ref] = $d['value'];

                return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'sha' => hash('sha256', $d['value'])])];
            }

            $item = static fn (string $one): array => ['ref' => $one, 'type' => 'page', 'id' => 1, 'field' => 'content', 'title' => 'About',
                'url' => 'https://site.example/about', 'builder' => '', 'value' => $site['page/1/content']];

            return ['status' => 200, 'body' => (string) json_encode(isset($d['refs'])
                ? ['ok' => true, 'items' => array_map($item, $d['refs'])] : ['ok' => true, 'item' => $item($ref)])];
        });
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'about'])['id'];
        $id = (int) $f['call']('prepareStage', [$chat, ['files' => ['wordpress:page/1/content'], 'plan' => 'Add the hours.']]);
        $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];
        file_put_contents($dir . '/.wgl/pages/page-1.html', '<p>About us.</p><p>[your opening hours]</p>');
        $f['call']('finaliseProposal', [$id, 'Added the hours.']);

        $h->assertContains('Fill in [your opening hours] first', F::refusal(static fn () => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id])));
        $h->assertSame([0, '<p>About us.</p>'], [$site['writes'], $site['page/1/content']]);
    });
};
