<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Restore points: name a moment, go back to it by undoing what was published after it.
 */
return static function (Harness $h): void {
    $css = F::CSS;
    $other = 'wp-content/themes/demo/other.css';

    // Publish a change as the person and let a minute pass, so each has its own second.
    $publish = static function (array $f, array $who, string $path, string $text): int {
        $id = F::waiting($f, $who, [$path => $text]);
        $f['verb']('change.approve', $who['auth'] + ['change_id' => $id]);
        $f['clock']->advance(60);

        return $id;
    };

    $h->run('POINTS: add, list newest first, empty name, long name and delete', function (Harness $h): void {
        $f = F::make($h);
        $auth = $f['owner']['auth'];

        $first = $f['verb']('point.add', $auth + ['title' => "  Before the\n Christmas sale  "]);
        $h->assertSame(20, $first['max']);
        $h->assertSame('Before the Christmas sale', $first['points'][0]['title']);
        $h->assertSame(0, $first['points'][0]['later']);

        $f['clock']->advance(60);
        $second = $f['verb']('point.add', $auth + ['title' => '   ']);
        $h->assertSame('Restore point', $second['points'][0]['title'], 'Newest first, and an empty name gets a default.');
        $h->assertCount(2, $second['points']);

        $f['clock']->advance(60);
        $long = $f['verb']('point.add', $auth + ['title' => str_repeat('x', 200)]);
        $h->assertSame(80, mb_strlen($long['points'][0]['title']));

        $h->assertCount(0, $f['verb']('point.list', $f['editor']['auth'])['points'], 'Each person sees only their own.');

        $left = $f['verb']('point.delete', $auth + ['point_id' => $long['points'][0]['id']]);
        $h->assertCount(2, $left['points']);
    });

    $h->run('POINTS: no more than twenty each', function (Harness $h): void {
        $f = F::make($h);

        for ($i = 0; $i < 20; $i++) {
            $f['verb']('point.add', $f['owner']['auth'] + ['title' => 'P' . $i]);
        }

        $h->assertContains('20 restore points', F::refusal(fn () => $f['verb']('point.add', $f['owner']['auth'] + ['title' => 'One more'])));
        $h->assertCount(1, $f['verb']('point.add', $f['editor']['auth'] + ['title' => 'Theirs'])['points']);
    });

    $h->run('POINTS: going back undoes only what was published after, and a dry run changes nothing', function (Harness $h) use ($css, $other, $publish): void {
        $f = F::make($h);
        $auth = $f['owner']['auth'];
        $before = $publish($f, $f['owner'], $css, "h1 { color: red; }\n");
        $point = $f['verb']('point.add', $auth + ['title' => 'Before the sale'])['points'][0];
        $f['clock']->advance(60);
        $a = $publish($f, $f['owner'], $other, "p { margin: 1px; }\n");
        $b = $publish($f, $f['owner'], $css, "h1 { color: blue; }\n");

        $h->assertSame(2, $f['verb']('point.list', $auth)['points'][0]['later']);

        $dry = $f['verb']('point.restore', $auth + ['point_id' => $point['id'], 'dry_run' => true]);
        $h->assertSame([$b, $a], $dry['planned'], 'Newest first.');
        $h->assertSame([], $dry['undone']);
        $h->assertSame("h1 { color: blue; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertSame(2, $f['verb']('point.list', $auth)['points'][0]['later']);

        $real = $f['verb']('point.restore', $auth + ['point_id' => $point['id']]);
        $h->assertSame([$b, $a], $real['undone']);
        $h->assertNull($real['stopped_at']);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'What came before the point stays.');
        $h->assertSame("p { margin: 0; }\n", (string) file_get_contents($f['site'] . '/' . $other));
        $h->assertSame('applied', $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$before])['status']);
        $h->assertSame(0, $f['verb']('point.list', $auth)['points'][0]['later'], 'The Undos are not counted as later changes.');
    });

    $h->run('POINTS: "Publish again" after the point is undone; undone and put back since is left alone', function (Harness $h) use ($css, $other, $publish): void {
        $f = F::make($h);
        $auth = $f['owner']['auth'];
        $undo = static function (int $id) use ($f, $auth): int {
            $f['verb']('change.revert', $auth + ['change_id' => $id]);
            $f['clock']->advance(60);

            return (int) $f['db']->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$id])['reverted_by'];
        };
        $kept = $publish($f, $f['owner'], $other, "p { margin: 1px; }\n");
        $old = $publish($f, $f['owner'], $css, "h1 { color: red; }\n");
        $off = $undo($old);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        $point = $f['verb']('point.add', $auth + ['title' => 'While it was off'])['points'][0];
        $f['clock']->advance(60);
        $again = $undo($off);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'Published again.');
        // Taken down and put back since: it is as it was at the point.
        $undo($undo($kept));
        $h->assertSame("p { margin: 1px; }\n", (string) file_get_contents($f['site'] . '/' . $other));

        $h->assertSame(1, $f['verb']('point.list', $auth)['points'][0]['later']);
        $dry = $f['verb']('point.restore', $auth + ['point_id' => $point['id'], 'dry_run' => true]);
        $h->assertNull($dry['stopped_at'], $dry['reason']);
        $h->assertSame([$again], $dry['planned']);

        $real = $f['verb']('point.restore', $auth + ['point_id' => $point['id']]);
        $h->assertSame([$again], $real['undone']);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'Off, as it was.');
        $h->assertSame("p { margin: 1px; }\n", (string) file_get_contents($f['site'] . '/' . $other), 'On, as it was.');

        // Something from before the point, undone since: putting it back is left to the person.
        $last = $undo((int) $f['db']->selectOne("SELECT MAX(c.id) AS id FROM changes c JOIN change_files x ON x.change_id = c.id WHERE c.status = 'applied' AND x.path = ?", [$other])['id']);
        $stop = $f['verb']('point.restore', $auth + ['point_id' => $point['id']]);
        $h->assertSame($last, $stop['stopped_at']);
        $h->assertContains('publish that change again', $stop['reason']);
    });

    $h->run('POINTS: "Undo back to here" leaves a change published in the same second before it, and takes "Publish again"', function (Harness $h) use ($css, $other): void {
        $f = F::make($h);
        $auth = $f['owner']['auth'];
        $x = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $y = F::waiting($f, $f['owner'], [$other => "p { margin: 1px; }\n"]);
        $f['verb']('change.approve', $auth + ['change_id' => $x]);
        $f['verb']('change.approve', $auth + ['change_id' => $y]);
        $by = static fn (int $id): int => (int) $f['db']->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$id])['reverted_by'];
        $f['clock']->advance(60);
        $f['verb']('change.revert', $auth + ['change_id' => $x]);
        $f['clock']->advance(60);
        $f['verb']('change.revert', $auth + ['change_id' => $by($x)]);
        $again = $by($by($x));

        $dry = $f['verb']('change.undo_since', $auth + ['change_id' => $y, 'dry_run' => true]);
        $h->assertSame([$y], $dry['planned'], $dry['reason']);
        $dry = $f['verb']('change.undo_since', $auth + ['change_id' => $again, 'dry_run' => true]);
        $h->assertSame([$again], $dry['planned'], 'Published again is a publish to go back to.');
    });

    $h->run('POINTS: nothing published since says so and does nothing', function (Harness $h) use ($css, $publish): void {
        $f = F::make($h);
        $publish($f, $f['owner'], $css, "h1 { color: red; }\n");
        $point = $f['verb']('point.add', $f['owner']['auth'] + ['title' => 'Now'])['points'][0];

        $r = $f['verb']('point.restore', $f['owner']['auth'] + ['point_id' => $point['id']]);
        $h->assertSame([], $r['planned']);
        $h->assertSame([], $r['undone']);
        $h->assertSame('Nothing has been published since then.', $r['reason']);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('POINTS: another person\'s point is refused, and they cannot remove it', function (Harness $h): void {
        $f = F::make($h);
        $point = $f['verb']('point.add', $f['owner']['auth'] + ['title' => 'Mine'])['points'][0];

        $h->assertContains('not there any more', F::refusal(fn () => $f['verb']('point.restore', $f['editor']['auth'] + ['point_id' => $point['id']])));
        $h->assertContains('not there any more', F::refusal(fn () => $f['verb']('point.restore', $f['owner']['auth'] + ['point_id' => 9999])));

        $f['verb']('point.delete', $f['editor']['auth'] + ['point_id' => $point['id']]);
        $h->assertCount(1, $f['verb']('point.list', $f['owner']['auth'])['points']);

        $f['verb']('point.delete', $f['owner']['auth'] + ['point_id' => $point['id']]);
        $h->assertCount(0, $f['verb']('point.list', $f['owner']['auth'])['points']);
    });

    $h->run('POINTS: another person\'s later change stops it and nothing is undone', function (Harness $h) use ($css, $other, $publish): void {
        $f = F::make($h);
        $point = $f['verb']('point.add', $f['owner']['auth'] + ['title' => 'Start'])['points'][0];
        $f['clock']->advance(60);
        $theirs = $publish($f, $f['editor'], $other, "p { margin: 2px; }\n");
        $publish($f, $f['owner'], $css, "h1 { color: red; }\n");

        $dry = $f['verb']('point.restore', $f['owner']['auth'] + ['point_id' => $point['id'], 'dry_run' => true]);
        $h->assertSame($theirs, $dry['stopped_at']);
        $h->assertContains('someone else', $dry['reason']);

        $real = $f['verb']('point.restore', $f['owner']['auth'] + ['point_id' => $point['id']]);
        $h->assertSame([], $real['undone']);
        $h->assertContains('Nothing was undone', $real['reason']);
    });
};
