<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * Each change an answer tells of has its Undo beside it, and one that cannot be undone says why.
 * The drawer's own functions are cut out of app.js and run with Node, when this computer has it.
 */

return static function (Harness $h): void {
    $h->run('ANSWER CHANGES: AN UNDO BESIDE EACH CHANGE THAT CAN BE UNDONE, AND WHY BESIDE ONE THAT CANNOT', function (Harness $h): void {
        $script = (string) file_get_contents(__DIR__ . '/../../public/assets/app.js');
        // Just enough of a screen: what a row holds, read back as its words and its buttons.
        $code = 'function el(tag, cls, text) { return { words: text || "", kids: [], appendChild: function (k) { this.kids.push(k); }, setAttribute: function () {} }; }'
            . 'function button(label) { var b = el("button", "", label); b.button = true; return b; }'
            . 'var rows = [{ id: 1, status: "applied", title: "A" }, { id: 2, status: "reverted", title: "B" }, { id: 3, status: "revert_conflict", title: "C" }];'
            . 'function api() { return Promise.resolve({ changes: rows }); } function revert() {} function askAgain() {} var turnRunning = false;';

        foreach (['answerLines', 'answerExtras'] as $name) {
            if (preg_match('~^    function ' . $name . '\(.*?^    \}\r?$~ms', $script, $found) !== 1) {
                throw new RuntimeException('app.js has no function ' . $name);
            }

            $code .= "\n" . $found[0];
        }

        $code .= "\nvar node = el('div'); answerExtras(node, " . json_encode("CHANGE: 1 | one\nCHANGE: 2 | two\nCHANGE: 3 | three") . ');'
            . 'function read(n, out) { if (n.words) { out.push((n.button ? "[" + n.words + "]" : n.words)); } n.kids.forEach(function (k) { read(k, out); }); return out; }'
            . 'setTimeout(function () { process.stdout.write(JSON.stringify(node.kids[0].kids.map(function (row) { return read(row, []).join(" "); }))); }, 0);';
        if (!Harness::hasNode()) {
            return;
        }

        $process = @proc_open(['node', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return;
        }

        fwrite($pipes[0], $code);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('node: ' . $error);
        }

        $h->assertSame([
            'one In History: A [Undo]',
            'two In History: B Already undone.',
            'three In History: C An undo was stopped by a later edit: open History.',
        ], json_decode($out, true));
    });
};
