<?php

declare(strict_types=1);

/**
 * A stand-in for `claude`, used only by tests/Integration/TurnWiringTest.php.
 *
 * Answers the version and help checks, reads the one stream-json user message from stdin,
 * sleeps for WGL_TEST_SLEEP_SECONDS (default 2), then prints a minimal stream-json transcript
 * and exits 0. The sleep stands in for a turn that takes a while, so the test can check that
 * starting a turn returns long before the turn ends.
 */

// Agent\ClaudeCheck runs `--help` (to look for --restricted) and `--version` before a turn.
if (in_array('--help', $argv, true)) {
    echo "Usage: claude [options]
  --restricted  Restricted mode
";

    exit(0);
}

if (in_array('--version', $argv, true)) {
    echo "2.1.300 (Claude Code)
";

    exit(0);
}

$message = fgets(STDIN);

// When a test asks, keep what the CLI was given: the one stream-json message on stdin and the
// arguments, so the test can check the prompt and the directories the turn was allowed to read.
$dump = getenv('WGL_TEST_DUMP_DIR');

if (is_string($dump) && $dump !== '' && is_dir($dump)) {
    file_put_contents($dump . '/stdin.json', (string) $message);
    file_put_contents($dump . '/argv.json', json_encode(array_slice($argv, 1)));
}

$seconds = (int) (getenv('WGL_TEST_SLEEP_SECONDS') ?: 2);
sleep($seconds);

echo json_encode([
    'type' => 'system',
    'subtype' => 'init',
    'session_id' => 'test-session-' . getmypid(),
]) . "\n";

echo json_encode([
    'type' => 'assistant',
    'message' => [
        'role' => 'assistant',
        'content' => [['type' => 'text', 'text' => "PLAN: nothing to do\nFILES:\n"]],
    ],
]) . "\n";

exit(0);
