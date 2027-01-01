<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/** What a plan offers next after something of it went live. plan.js's own function, run with Node. */

return static function (Harness $h): void {
    $h->run('plan next: the first three groups not started, in the plan\'s order, never one that waits to be chosen on purpose', function (Harness $h): void {
        $script = (string) file_get_contents(__DIR__ . '/../../public/assets/plan.js');

        if (preg_match('~^    function planNext\(.*?^    \}\r?$~ms', $script, $found) !== 1) {
            throw new RuntimeException('plan.js has no function planNext');
        }

        $groups = [['id' => 1, 'state' => 'done', 'off' => ''], ['id' => 2, 'state' => 'out', 'off' => 'States facts.'], ['id' => 3, 'state' => 'out', 'off' => ''],
            ['id' => 4, 'state' => 'out', 'off' => ''], ['id' => 5, 'state' => 'out', 'off' => ''], ['id' => 6, 'state' => 'out', 'off' => '']];
        if (!Harness::hasNode()) {
            return;
        }

        $process = @proc_open(['node', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return;
        }

        fwrite($pipes[0], $found[0] . "\nprocess.stdout.write(JSON.stringify(planNext(" . json_encode($groups) . ').map(function (g) { return g.id; })));');
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        $h->assertSame([3, 4, 5], json_decode($out, true));
    });
};
