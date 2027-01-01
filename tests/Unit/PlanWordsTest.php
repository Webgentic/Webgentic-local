<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/** What a plan's card says of itself. The drawer's own functions are run with Node, when this computer has it. */

return static function (Harness $h): void {
    $ask = static function (string $call): mixed {
        $code = "var window = {};\n" . file_get_contents(__DIR__ . '/../../public/assets/plan.js')
            . "\nprocess.stdout.write(JSON.stringify(window.WebgenticPlan." . $call . '));';
        if (!Harness::hasNode()) {
            return null;
        }

        $process = @proc_open(['node', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return null;
        }

        fwrite($pipes[0], $code);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('node: ' . $error);
        }

        return json_decode($out, true);
    };

    $h->run('plan words: a group says how many failed and the reason they share', function (Harness $h) use ($ask): void {
        $all = $ask('failWords(9, {why: "Not kept: it holds a new address.", n: 9})');

        if ($all === null) {
            return;
        }

        $h->assertSame('9 could not be made: it holds a new address.', $all);
        $h->assertSame('9 could not be made. For 6 of them: the AI gave no words for it.', $ask('failWords(9, {why: "The AI gave no words for it.", n: 6})'));
        $h->assertSame('', $ask('failWords(0, null)'));
    });

    $h->run('plan words: a group says "not made" of what "Do the rest" starts and "left out" of the rest, as the card\'s sum does', function (Harness $h) use ($ask): void {
        $group = '{state: "stopped", stopped: true, total: 120, counts: {review: 78, todo: 42}, sum: {ready: 78, not_made: 42}}';
        $said = $ask('progressWords(' . $group . ', false)');

        if ($said === null) {
            return;
        }

        $h->assertSame('78 of 120 made, 42 not made, stopped', $said);
        $out = static fn (string $sum): mixed => str_replace("\u{a0}", ' ', (string) $ask('progressWords({state: "out", total: 30, counts: {todo: 30}, sum: ' . $sum . '}, false)'));
        $h->assertSame('Left out: 30 things', $out('{left_out: 30}'));
        $h->assertSame('Not made: 30 things', $out('{not_made: 30}'));
    });

    $h->run('plan words: publishing says how far it is, and that it needs the page open', function (Harness $h) use ($ask): void {
        $said = $ask('publishingWords(132, 267)');

        if ($said === null) {
            return;
        }

        $h->assertSame("Publishing: 132\u{a0}things live so far, 267 still to publish. Keep this page open: leaving it stops here, and the rest stay drafts.", $said);
    });

    $h->run('plan words: the line for the folded groups gives each count, so the sum can be done', function (Harness $h) use ($ask): void {
        $line = $ask('moreWords([{name: "Links", total: 3, ticked: true}, {name: "Old posts", total: 12, ticked: false}])');

        if ($line === null) {
            return;
        }

        $h->assertSame('2 more groups with 15 things: Links (3), Old posts (12, not ticked).', str_replace("\u{a0}", ' ', $line));
    });
};
