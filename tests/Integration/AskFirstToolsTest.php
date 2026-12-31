<?php

declare(strict_types=1);

use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Tests\SeoSite;

require_once dirname(__DIR__) . '/FeatureFixture.php';
require_once dirname(__DIR__) . '/SeoSite.php';

/**
 * A draft that can take a page out of search, move an address or state a fact goes live by no way
 * at all without the person's yes to exactly that. What asks is in tests/Unit/AskFirstTest.php; here
 * it is that every way to publish stops for it.
 */
return static function (Harness $h): void {
    $hero = 'wp-content/themes/demo/hero.php';
    $blocked = "<meta name=\"robots\" content=\"noindex\">\n<h1>Boiler repair in Leeds</h1>\n";
    $boot = static function (Harness $h) use ($hero): array {
        $f = F::make($h, ['site_url' => SeoSite::HOME]);
        $h->writeFile($f['site'] . '/' . $hero, "<h1>Boiler repair in Leeds</h1>\n");
        $f['live'] = static fn (): string => (string) file_get_contents($f['site'] . '/' . $hero);
        $f['ai'] = static function (int $id) use ($f): int {
            $f['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at) SELECT conversation_id, 'edit', 'x', 'complete', '', 0 FROM changes WHERE id = ?", [$id]);
            $f['db']->execute('UPDATE changes SET turn_id = (SELECT MAX(id) FROM turns) WHERE id = ?', [$id]);

            return $id;
        };
        $f['print'] = static fn (int $id): string => (string) $f['db']->selectOne('SELECT diff_fingerprint FROM changes WHERE id = ?', [$id])['diff_fingerprint'];
        $f['asks'] = static fn (int $id): array => array_column(array_filter(
            $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id])['change']['checks'],
            static fn (array $c): bool => str_starts_with($c['kind'], 'ask-') || $c['kind'] === 'unfinished'
        ), 'message', 'kind');

        return $f;
    };

    $h->run('YOUR YES: Publish waits for the yes to exactly what the draft changes', function (Harness $h) use ($boot, $hero, $blocked): void {
        $f = $boot($h);
        $id = F::waiting($f, $f['owner'], [$hero => $blocked]);
        $publish = static fn (array $more = []): array => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id] + $more);
        $h->assertContains('Adds: <meta name="robots" content="noindex">', $f['asks']($id)['ask-noindex']);

        foreach ([[], ['confirm_large' => true], ['yes' => true], ['yes' => 'ask-noindex'], ['yes' => ['ask-canonical', 'noindex', 1]]] as $more) {
            $said = F::refusal(static fn () => $publish($more));
            $h->assertContains('this needs your yes first', $said);
            $h->assertContains('<meta name="robots" content="noindex">', $said, 'It says what, to somebody whose card does not.');
        }

        $h->assertSame("<h1>Boiler repair in Leeds</h1>\n", $f['live'](), 'Nothing went live.');
        // A yes is to the draft that was on the card, and not to what somebody made of it since.
        $print = $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $id])['change']['print'];
        $h->assertSame($f['print']($id), $print);

        foreach ([[], ['print' => ''], ['print' => true], ['print' => str_repeat('a', 64)]] as $more) {
            $h->assertContains('The draft was changed after you said yes', F::refusal(static fn () => $publish(['yes' => ['ask-noindex']] + $more)));
        }

        $h->assertSame("<h1>Boiler repair in Leeds</h1>\n", $f['live']());
        $h->assertTrue($publish(['yes' => ['ask-noindex', 'ask-robots'], 'print' => $print])['applied']);
        $h->assertSame($blocked, $f['live']());
        $h->assertContains('with a yes to: ask-noindex', $f['db']->selectOne("SELECT detail FROM audit WHERE action = 'change.applied'")['detail'], 'Who said yes, and to what, is kept.');
        // To have it as it was is no new decision.
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame("<h1>Boiler repair in Leeds</h1>\n", $f['live']());
    });

    $h->run('YOUR YES: a draft with no question stored on it is asked all the same', function (Harness $h) use ($boot, $hero, $blocked): void {
        $f = $boot($h);
        $id = F::waiting($f, $f['owner'], [$hero => $blocked]);
        $f['db']->execute("UPDATE changes SET checks = '[]' WHERE id = ?", [$id]);
        $h->assertSame(['ask-noindex'], array_keys($f['asks']($id)));
    });

    $h->run('YOUR YES: only what is published is asked, when some files are left out', function (Harness $h) use ($boot, $hero, $blocked): void {
        $f = $boot($h);
        $other = 'wp-content/themes/demo/footer-note.php';
        $h->writeFile($f['site'] . '/' . $other, "<p>Old</p>\n");
        $id = F::waiting($f, $f['owner'], [$hero => $blocked, $other => "<p>New</p>\n"]);
        $h->assertTrue($f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'files' => [$other]])['applied']);
        $h->assertSame("<h1>Boiler repair in Leeds</h1>\n", $f['live']());
    });

    $h->run('YOUR YES: a time to publish is set only with the yes, and the timer goes by the one that was given', function (Harness $h) use ($boot, $hero, $blocked): void {
        $f = $boot($h);
        $id = F::waiting($f, $f['owner'], [$hero => $blocked]);
        $later = static fn (array $more = []): array => $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600] + $more);
        $h->assertContains('this needs your yes first', F::refusal(static fn () => $later()));
        $h->assertSame(null, $f['db']->selectOne('SELECT publish_at FROM changes WHERE id = ?', [$id])['publish_at']);
        $later(['yes' => ['ask-noindex', 'ask-anything'], 'print' => $f['print']($id)]);
        $h->assertSame(['print' => $f['print']($id), 'yes' => ['ask-noindex']], json_decode($f['db']->selectOne('SELECT schedule_yes FROM changes WHERE id = ?', [$id])['schedule_yes'], true));

        // Edited since, by whatever is asked under the same name: the timer does not decide that.
        $f['verb']('change.edit_file', $f['owner']['auth'] + ['change_id' => $id, 'path' => $hero, 'content' => str_replace('noindex', 'noindex, nofollow', $blocked)]);
        $h->assertNull($f['db']->selectOne('SELECT publish_at FROM changes WHERE id = ?', [$id])['publish_at'], 'The time comes off with the edit.');
        $h->assertContains('changed after the time was set', $f['db']->selectOne('SELECT schedule_error FROM changes WHERE id = ?', [$id])['schedule_error']);
        $f['clock']->advance(601);
        $h->assertSame([], $f['handler']->runSchedules()['published']);
        $h->assertSame("<h1>Boiler repair in Leeds</h1>\n", $f['live']());

        $later(['yes' => ['ask-noindex'], 'print' => $f['print']($id)]);
        $f['clock']->advance(601);
        $h->assertSame([$id], $f['handler']->runSchedules()['published']);
        $h->assertSame(str_replace('noindex', 'noindex, nofollow', $blocked), $f['live']());
    });

    $h->run('YOUR YES: a draft that still asks for a fact is published by nobody', function (Harness $h) use ($boot, $hero): void {
        $f = $boot($h);
        $id = F::waiting($f, $f['owner'], [$hero => "<h1>Boiler repair in Leeds</h1>\n<p>Open TO CONFIRM: the opening hours</p>\n"]);
        $h->assertSame(['unfinished'], array_keys($f['asks']($id)));

        foreach ([[], ['yes' => ['unfinished', 'ask-facts'], 'print' => $f['print']($id), 'confirm_large' => true]] as $more) {
            $said = F::refusal(static fn () => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id] + $more));
            $h->assertContains('the draft is not finished', $said);
            $h->assertContains('TO CONFIRM: the opening hours', $said);
        }

        $h->assertContains('the draft is not finished', F::refusal(static fn () => $f['verb']('change.schedule', $f['owner']['auth'] + ['change_id' => $id, 'what' => 'publish', 'at' => $f['clock']->now() + 600])));
        $h->assertSame("<h1>Boiler repair in Leeds</h1>\n", $f['live']());
    });

    $h->run('YOUR YES: page content of the CMS is held to the same', function (Harness $h) use ($boot, $hero): void {
        $f = $boot($h);
        $id = F::waiting($f, $f['owner'], [$hero => "<h1>Boiler repair in all of Leeds</h1>\n"]);
        $row = static function (string $ref, string $before, string $after) use ($f, $id): array {
            $f['db']->execute('DELETE FROM change_content');
            $f['db']->execute(
                'INSERT INTO change_content (cms, change_id, path, ref, label, url, before_value, after_value, before_sha, after_sha) VALUES (\'wordpress\', ?, ?, ?, ?, ?, ?, ?, \'a\', \'b\')',
                [$id, 'wordpress:' . $ref, $ref, '"Prices" page', SeoSite::HOME . '/prices/', $before, $after]
            );

            return $f['asks']($id);
        };
        $h->assertSame([], $row('page/3/content', '<p>Old</p>', '<p>New</p>'));
        $h->assertContains('Takes /prices/ off the site.', $row('page/3/status', 'publish', 'draft')['ask-address']);
        // Page content is part of what the yes is to: other words than the reviewed ones are not published by it.
        $h->assertContains('different from the one that was reviewed', F::refusal(static fn () => $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'yes' => ['ask-address'], 'print' => $f['print']($id)])));
        $h->assertContains('TO CONFIRM: the price', $row('page/3/content', '<p>Old</p>', '<p>TO CONFIRM: the price</p>')['unfinished']);
        $h->assertContains('the draft is not finished', F::refusalOf(static fn () => $f['call']('refuseWithoutYes', [$id, $f['call']('diffsFor', [$id, $f['call']('stageFor', [$id])]), $f['call']('stageFor', [$id]), [], ''])));
    });

    $h->run('YOUR YES: facts and many pages are asked of a draft the AI wrote, against the files of the site', function (Harness $h) use ($boot, $hero): void {
        $f = $boot($h);
        $h->writeFile($f['site'] . '/wp-content/themes/demo/footer-note.php', "<p>LS1 4AP</p>\n");
        $data = "<h1>Boiler repair in Leeds</h1>\n<script type=\"application/ld+json\">{\"@type\":\"Plumber\",\"postalCode\":\"LS1 4AP\",\"ratingValue\":\"4.9\"}</script>\n";
        $id = F::waiting($f, $f['owner'], [$hero => $data]);
        $h->assertSame([], $f['asks']($id), 'Written by hand.');
        $f['ai']($id);
        $said = $f['asks']($id)['ask-facts'];
        $h->assertContains('ratingValue "4.9"', $said);
        $h->assertNotContains('LS1', $said, 'The footer says it.');
        // What the person asked for, in their own words, is a source. What the AI answered is none.
        $say = static fn (string $phase, string $text) => $f['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at) SELECT conversation_id, ?, ?, 'complete', '', 0 FROM changes WHERE id = ?", [$phase, $text, $id]);
        $say('edit', 'We are rated 4.9 out of 5.');
        $h->assertSame(['ask-facts'], array_keys($f['asks']($id)));
        $say('plan', 'Add our rating to the page, 4.9 out of 5.');
        $h->assertSame([], $f['asks']($id));
    });

    $h->run('YOUR YES: over the web it is a list of names, and nothing else counts', function (Harness $h) use ($boot, $hero, $blocked): void {
        $f = $boot($h);
        $f['db']->execute('INSERT OR REPLACE INTO install (id, claimed_at, created_at) VALUES (1, 1, 1)');
        $id = F::waiting($f, $f['owner'], [$hero => $blocked]);
        $kernel = new Kernel($f['app']->config(), $f['client']);
        $post = static fn (string $what, array $body): object => $kernel->handle(new Request(
            'POST',
            '/api/changes/' . $id . '/' . $what,
            [],
            ['cookie' => 'wgl_session=' . $f['owner']['auth']['token'], 'content-type' => 'application/json', 'x-wgl-csrf' => $f['owner']['auth']['csrf']],
            '',
            $body + ['print' => $f['print']($id)],
            '203.0.113.9'
        ));

        foreach ([[], ['yes' => true], ['yes' => ['all']], ['yes' => [['ask-noindex']]]] as $body) {
            $h->assertContains('this needs your yes first', $post('approve', $body)->body);
        }

        $h->assertContains('this needs your yes first', $post('schedule', ['what' => 'publish', 'at' => $f['clock']->now() + 600])->body);
        $h->assertContains('this needs your yes first', $post('approve', ['yes' => ['ask-noindex'], 'print' => 'x'])->body);
        $yes = ['yes' => ['ask-noindex'], 'print' => $f['print']($id)];
        $h->assertSame(200, $post('schedule', ['what' => 'publish', 'at' => $f['clock']->now() + 600] + $yes)->status);
        $h->assertSame(200, $post('approve', $yes)->status);
    });
};
