<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * The lines an answer writes for the machine are never words to read, whole or half arrived.
 * One function of the drawer decides it, and it is run here as it stands.
 */

return static function (Harness $h): void {
    $app = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js'));

    $h->run('PLAN: NO LINE MADE FOR THE MACHINE SHOWS WHILE THE ANSWER ARRIVES, AND AN ORDINARY ANSWER KEEPS ITS WORDS', function (Harness $h) use ($app): void {
        $source = '';

        foreach (['readable', 'isServerPlan'] as $name) {
            preg_match('/\n    function ' . $name . '\(text\) \{\n.*?\n    \}\n/s', $app, $found);
            $source .= $found[0] ?? '';
        }

        $plan = "TITLE: Fix links\nPLAN: This repairs what words can.\nGROUP: Mend links | They go nowhere.\nEACH: Point it at its page.\n"
            . "ITEMS: page/1/content\nTICKED: no | It takes things off.\nYOU: Sort the mailbox | At the email provider\n";
        $ordinary = "Here is what I saw.\nITEMS: two chairs and a table.\nTITLE: Oak chairs, made to order\nYOU: choose the one you like.\nA";
        $script = $source . '
            var plan = ' . json_encode($plan) . ', seen = [], n;
            for (n = 1; n <= plan.length; n++) { seen.push(readable(plan.slice(0, n))); }
            console.log(JSON.stringify({seen: seen, ordinary: readable(' . json_encode($ordinary) . ')}));';
        $file = $h->tempDir('arriving') . '/readable.js';
        file_put_contents($file, $script);

        // No Node.js on this computer: the browser's own code cannot be run here. With Node.js, it must start.
        if (\Webgentic\Local\Agent\ClaudeCheck::resolve('node', (string) getenv('PATH')) === null) {
            return;
        }

        $process = proc_open(['node', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $h->assertTrue(is_resource($process), 'Node.js is here and could not be started.');
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $h->assertSame(0, proc_close($process), $err);
        $got = json_decode($out, true);
        $words = 'This repairs what words can.';

        foreach ($got['seen'] as $at => $shown) {
            $h->assertTrue($shown === '' || str_starts_with($words, $shown), 'After ' . ($at + 1) . ' characters: ' . $shown);
        }

        $h->assertSame($words, end($got['seen']));
        $h->assertSame($ordinary, $got['ordinary']);
    });

    $h->run('PLAN TOLD: A NUMBER OF THINGS COMES FROM A CHECK, NEVER FROM THE AI COUNTING', function (Harness $h): void {
        $told = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(dirname(__DIR__, 2) . '/skills/plan/SKILL.md'));
        $h->assertContains('A number of things said to the owner is one a check counted', $told);
        $h->assertContains('never a number you counted by reading', $told);
    });

    $h->run('PLAN TOLD: A FORM OF A SITE KEPT IN FILES IS NO GROUP', function (Harness $h): void {
        $told = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(dirname(__DIR__, 2) . '/skills/plan/SKILL.md'));
        $h->assertContains('files build are program code too', $told);
    });

    $h->run('PLAN TOLD: THE WRITER PUTS NO MONEY INTO A TITLE OR A DESCRIPTION', function (Harness $h): void {
        $writer = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Bridge/PlanTools.php');
        $h->assertContains('A thing that only tells of something now over', $writer);
        $h->assertContains('Put no amount of money into a title, a short description or a description for search', $writer);
    });

    $h->run('PLAN TOLD: WHAT IS OUT OF DATE GETS NO DESCRIPTION, AND THE OWNER IS TOLD', function (Harness $h): void {
        $told = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(dirname(__DIR__, 2) . '/skills/plan/SKILL.md'));
        $h->assertContains('is not worth a description for search', $told);
        $h->assertContains('which kind you left out and why', $told);
    });
};
