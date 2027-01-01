<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * Which plans the drawer makes at once, and which still wait for "Make these changes". The
 * drawer's own functions are cut out of app.js and run with Node, when this computer has it.
 */

return static function (Harness $h): void {
    $ask = static function (string $reply): ?array {
        $script = (string) file_get_contents(__DIR__ . '/../../public/assets/app.js');
        $code = 'var WebgenticPlan = { groupLine: function () { return null; } };';

        foreach (['asksSomething', 'changeItem', 'isServerPlan', 'parsePlan', 'clearPlan', 'readable', 'answerLines'] as $name) {
            if (preg_match('~^    function ' . $name . '\(.*?^    \}\r?$~ms', $script, $found) !== 1) {
                throw new RuntimeException('app.js has no function ' . $name);
            }

            $code .= "\n" . $found[0];
        }

        $code .= "\nvar reply = " . json_encode($reply) . ';'
            . 'var parsed = parsePlan(reply);'
            . 'process.stdout.write(JSON.stringify({ clear: clearPlan(parsed), groups: isServerPlan(reply), plan: parsed.plan, files: parsed.files, shown: readable(reply), lines: answerLines(reply) }));';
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

        return (array) json_decode($out, true);
    };
    $reply = static fn (string $changes, string $more = '', string $plan = 'The new number goes everywhere.'): string
        => "TITLE: New number\n\nPLAN: {$plan}\n\nCHANGES:\n{$changes}\n\n{$more}FILES:\nindex.php\ncontact.php\n";

    $h->run('clear plan: one change with its files goes straight on', function (Harness $h) use ($ask, $reply): void {
        $answer = $ask($reply("- Home page: new number\n- Contact page: new number\n- Footer: new number\n- Menu: new number"));

        if ($answer === null) {
            return;
        }

        $h->assertTrue($answer['clear']);
    });

    $h->run('clear plan: new code, a removal or an open choice still waits', function (Harness $h) use ($ask, $reply): void {
        if ($ask('Hello.') === null) {
            return;
        }

        $h->assertFalse($ask($reply('- A form that sends [code]'))['clear']);
        $h->assertFalse($ask($reply('- The offers page goes', "CONFIRM: it takes a page off the site.\n\n"))['clear']);
        $h->assertFalse($ask($reply('- A new look', "**CONFIRM:** you did not say what is wrong.\n\n"))['clear']);
        $h->assertFalse($ask($reply('- A new number', '', 'Which number should it be?'))['clear']);
        $h->assertFalse($ask('What would you like to be better?')['clear']);
        $h->assertFalse($ask("PLAN: Two jobs.\n\nSTEPS:\n- One\n- Two\n")['clear']);
    });

    $h->run('clear plan: a change told and a next step offered are drawn, never read as lines', function (Harness $h) use ($ask): void {
        $answer = $ask("Two changes last week.\nCHANGE: 12 | 25 December, Contact: one working day\n**CHANGE:** #9 | Services\nCHANGE: none | x\n"
            . "OFFER: Write the missing search descriptions\nOFFER: b\nOFFER: c\nOFFER: d");

        if ($answer === null) {
            return;
        }

        $h->assertSame('Two changes last week.', $answer['shown']);
        $h->assertSame('Two changes last week.', $answer['plan'], 'Nor in the words the drawer draws from the parsed answer.');
        $h->assertSame([['id' => 12, 'words' => '25 December, Contact: one working day'], ['id' => 9, 'words' => 'Services']], $answer['lines']['told']);
        $h->assertSame(['Write the missing search descriptions', 'b', 'c'], $answer['lines']['offers']);
    });

    $h->run('clear plan: a CHANGE line that cannot be drawn as a change is left to read', function (Harness $h) use ($ask): void {
        $answer = $ask("One thing.\nCHANGE: the footer phone number");

        if ($answer === null) {
            return;
        }

        $h->assertContains('CHANGE: the footer phone number', $answer['shown']);
        $h->assertSame([], $answer['lines']['told']);
    });

    $h->run('clear plan: the CONFIRM line is never shown', function (Harness $h) use ($ask, $reply): void {
        foreach ([$reply('- Gone', "CONFIRM: a page goes.\n\n"), "PLAN: Gone.\nCONFIRM: a page goes.\n", $reply('- Gone') . "CONFIRM: a page goes.\n"] as $text) {
            $answer = $ask($text);

            if ($answer === null) {
                return;
            }

            $h->assertNotContains('CONFIRM', $answer['plan'] . $answer['shown'] . implode(' ', $answer['files']));
            $h->assertFalse($answer['clear']);
        }
    });

    $h->run('clear plan: a plan in groups is never made as one change, and one change is never a plan in groups', function (Harness $h) use ($ask, $reply): void {
        if ($ask('Hello.') === null) {
            return;
        }

        $group = "GROUP: Say what the pictures show | A picture with no words is not found.\n";

        // The server draws the card of such a plan. When it could not keep the plan, the reply
        // still is not one clear change, whatever lists the AI added.
        foreach (["ALL: missing_alt\n\n", "EACH: Say it.\nITEMS: attachment/44/alt\n\n"] as $lines) {
            $answer = $ask($reply('- Pictures are described', $group . $lines));
            $h->assertTrue($answer['groups']);
            $h->assertFalse($answer['clear']);
        }

        $single = $ask($reply('- Home page: new number'));
        $h->assertFalse($single['groups']);
        $h->assertTrue($single['clear']);
        $h->assertFalse($ask("PLAN: Two jobs.\n\nSTEPS:\nGROUP: Words | Why.\n1. One\n2. Two\n")['groups']);
    });
};
