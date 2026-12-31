<?php

declare(strict_types=1);

namespace Webgentic\Local\Agent;

use Webgentic\Local\Support\Clock;
use Webgentic\Local\Support\Json;
use Webgentic\Local\Support\Logger;

/**
 * Run one turn and write its output to the transcript.
 *
 * A turn is one run of the `claude` CLI, either planning a change or editing a working copy.
 * It runs under the turn worker (`bin/wgl-turn`), not under PHP-FPM, so reloading the web
 * server does not stop it. On Linux and macOS the CLI is started through `setsid`, so it
 * leads its own process group, and an interrupt or a timeout stops it together with anything
 * it started.
 */
final class TurnRunner
{
    public const STATUS_COMPLETE = 'complete';
    public const STATUS_FAILED = 'failed';
    public const STATUS_INTERRUPTED = 'interrupted';
    public const STATUS_LIMIT = 'limit_reached';

    /** A turn that has written nothing for this long gets a "still waiting" line. */
    private const QUIET_SECONDS = 30;

    private const NOT_STARTED = 'The claude command could not be started. Run php bin/wgl doctor on the server.';

    /** @var resource|null */
    private $process = null;

    private ?int $childPid = null;

    /**
     * @param string        $claudeHome     HOME for the CLI: where its own login lives.
     * @param int           $timeoutSeconds Hard limit for the whole turn.
     * @param string|null   $token          Long-lived token from a browser sign-in, or null.
     * @param callable|null $onStart        Called with the CLI's pid once it is running.
     */
    public function __construct(
        private ClaudeInvocation $invocation,
        private StreamLog $log,
        private Clock $clock,
        private Logger $logger,
        private string $workDir,
        private string $claudeHome,
        private int $timeoutSeconds = 3600,
        private ?string $token = null,
        private $onStart = null
    ) {
    }

    /** The CLI's pid while it runs, which is also its process group id on POSIX. */
    public function childPid(): ?int
    {
        return $this->childPid;
    }

    /**
     * Run the turn to completion.
     *
     * @param string        $prompt  The full prompt, already wrapped with the phase rules.
     * @param callable|null $onEvent Called with each event as it is written, for a live reader.
     * @return array{status: string, exit_code: int, session_id: ?string, reason: ?string, text: string, last_text: string}
     */
    public function run(string $prompt, ?callable $onEvent = null): array
    {
        $this->log->create();

        $argv = self::inOwnProcessGroup($this->invocation->argv());
        $env = $this->invocation->env($this->claudeHome, getenv('PATH') ?: '/usr/bin:/bin', $this->token);

        $this->emit($onEvent, [
            'kind' => 'spawn',
            'at' => $this->clock->iso(),
            'argv' => $argv,
            'cwd' => $this->workDir,
        ]);

        // The CLI's output goes to two files next to the transcript, read as they grow. Pipes
        // would be simpler and are wrong here: on Windows PHP cannot read a process pipe
        // without blocking, and a helper process the CLI starts can inherit the pipe and hold
        // it open after the CLI has finished, so the read never returns.
        $outPath = $this->log->path() . '.stdout';
        $errPath = $this->log->path() . '.stderr';
        $old = umask(0077);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $errPath, 'w']];
        $this->process = @proc_open($argv, $descriptors, $pipes, $this->workDir, $env);
        umask($old);

        if (!is_resource($this->process)) {
            @unlink($outPath);
            @unlink($errPath);
            $reason = self::NOT_STARTED;
            $this->emit($onEvent, ['kind' => 'error', 'at' => $this->clock->iso(), 'message' => $reason]);

            return [
                'status' => self::STATUS_FAILED,
                'exit_code' => 127,
                'session_id' => null,
                'reason' => $reason,
                'text' => '',
                'last_text' => '',
            ];
        }

        $status = proc_get_status($this->process);
        $this->childPid = is_array($status) ? ($status['pid'] ?? null) : null;

        if ($this->onStart !== null && $this->childPid !== null) {
            ($this->onStart)($this->childPid);
        }

        // One stream-json message, then end of input: this is a one-shot turn. A command that has
        // ended already cannot take it, and its exit code says why.
        @fwrite($pipes[0], Json::encode(ClaudeInvocation::userMessage($prompt)) . "\n");
        fclose($pipes[0]);

        $sessionId = null;
        $assistantText = '';
        // The last message with words in it: the agent's report of what it did.
        $lastText = '';
        $stdoutBuffer = '';
        $offset = 0;
        $exitCode = null;
        $deadline = $this->clock->now() + $this->timeoutSeconds;
        $lastOutputAt = $this->clock->now();
        $timedOut = false;
        $limitReached = false;
        $limitEnds = '';
        $resumeFailed = false;
        $usage = null;

        $handleLine = function (string $line) use (&$sessionId, &$assistantText, &$lastText, &$limitReached, &$limitEnds, &$usage, $onEvent): void {
            $line = trim($line);

            if ($line === '') {
                return;
            }

            try {
                $event = Json::decodeObject($line);
            } catch (\JsonException) {
                $this->emit($onEvent, ['kind' => 'stdout_unparsed', 'at' => $this->clock->iso(), 'bytes' => strlen($line)]);

                return;
            }

            // A partial event repeats the session and message ids around a few words of text.
            // Only the words are kept, as a small `delta` line, and every other partial event
            // (block starts and stops, tool input as it is typed) is dropped: the complete
            // message that follows carries all of it.
            if (($event['type'] ?? null) === 'stream_event') {
                $text = self::deltaTextFrom($event);

                if ($text !== '') {
                    $this->emit($onEvent, ['kind' => 'delta', 'text' => $text]);
                }

                return;
            }

            $sessionId = self::sessionIdFrom($event) ?? $sessionId;
            $piece = self::assistantTextFrom($event);
            $assistantText = self::appendText($assistantText, $piece);
            $lastText = $piece !== '' ? $piece : $lastText;
            $limitReached = $limitReached || self::isLimitEvent($event);
            $limitEnds = self::limitEnds($event, $this->clock->now()) ?: $limitEnds;
            $usage = self::usageFrom($event) ?? $usage;

            $this->emit($onEvent, ['kind' => 'claude', 'at' => $this->clock->iso(), 'event' => $event]);
        };

        $drain = function () use ($outPath, &$offset, &$stdoutBuffer, &$lastOutputAt, $handleLine): void {
            clearstatcache(true, $outPath);
            $size = (int) @filesize($outPath);

            if ($size <= $offset) {
                return;
            }

            $handle = @fopen($outPath, 'rb');

            if ($handle === false) {
                return;
            }

            fseek($handle, $offset);
            $data = (string) fread($handle, $size - $offset);
            fclose($handle);
            $offset += strlen($data);
            $lastOutputAt = $this->clock->now();
            $stdoutBuffer .= $data;

            while (($newline = strpos($stdoutBuffer, "\n")) !== false) {
                $handleLine(substr($stdoutBuffer, 0, $newline));
                $stdoutBuffer = substr($stdoutBuffer, $newline + 1);
            }
        };

        while (true) {
            $drain();
            $live = proc_get_status($this->process);

            if (is_array($live) && $live['running'] === false) {
                // proc_get_status reports the exit code once only, so keep it now.
                $exitCode = (int) $live['exitcode'];

                break;
            }

            if ($this->clock->now() > $deadline) {
                $timedOut = true;
                $this->terminate();

                break;
            }

            // A silent turn is recorded as silent while it is happening, not inferred later.
            if ($this->clock->now() - $lastOutputAt >= self::QUIET_SECONDS) {
                $this->emit($onEvent, [
                    'kind' => 'waiting',
                    'at' => $this->clock->iso(),
                    'seconds' => $this->clock->now() - $lastOutputAt,
                ]);
                $lastOutputAt = $this->clock->now();
            }

            usleep(200000);
        }

        $drain();
        $handleLine($stdoutBuffer);
        $stderr = (string) @file_get_contents($errPath, false, null, 0, 65536);
        @unlink($outPath);
        @unlink($errPath);

        $closed = proc_close($this->process);
        $exitCode = $exitCode !== null && $exitCode >= 0 ? $exitCode : $closed;
        $this->process = null;

        if ($stderr !== '') {
            $this->emit($onEvent, [
                'kind' => 'stderr',
                'at' => $this->clock->iso(),
                'text' => substr(Logger::scrub($stderr), 0, 8000),
            ]);

            $resumeFailed = stripos($stderr, 'No conversation found with session ID') !== false;
        }

        $status = self::STATUS_COMPLETE;
        $reason = null;

        if ($timedOut) {
            $status = self::STATUS_INTERRUPTED;
            $reason = 'The turn passed its ' . $this->timeoutSeconds . '-second limit and was stopped.';
        } elseif ($limitReached) {
            $status = self::STATUS_LIMIT;
            $reason = 'The AI subscription on this site has reached its limit. '
                . ($limitEnds !== '' ? 'It resets ' . $limitEnds . '. The conversation is kept and can be continued then.'
                    : 'The conversation is kept and can be continued when the limit resets.');
        } elseif ($resumeFailed) {
            $status = self::STATUS_FAILED;
            $reason = 'resume_failed';
        } elseif ($sessionId === null && in_array($exitCode, [126, 127], true)) {
            // On Linux a command that is missing or may not be run is only known by its exit code.
            $status = self::STATUS_FAILED;
            $reason = self::NOT_STARTED;
            $this->emit($onEvent, ['kind' => 'error', 'at' => $this->clock->iso(), 'message' => $reason]);
        } elseif ($exitCode !== 0) {
            $status = self::STATUS_FAILED;
            $reason = 'claude exited with code ' . $exitCode . '.';
        }

        $this->emit($onEvent, [
            'kind' => 'exit',
            'at' => $this->clock->iso(),
            'code' => $exitCode,
            'status' => $status,
            'reason' => $reason,
        ]);

        return [
            'status' => $status,
            'exit_code' => $exitCode,
            'session_id' => $sessionId,
            'reason' => $reason,
            'text' => $assistantText,
            'last_text' => $lastText,
            'usage' => $usage,
        ];
    }

    /**
     * What the request cost, from the CLI's closing "result" line: tokens in (with the cached
     * part counted in), tokens out, the agent's steps, seconds, and the CLI's own cost
     * estimate in US dollars. Only these numbers are kept. Null for any other line.
     *
     * @param array<string, mixed> $event
     * @return array{input: int, output: int, cached: int, steps: int, seconds: float, cost: ?float}|null
     */
    public static function usageFrom(array $event): ?array
    {
        if (($event['type'] ?? null) !== 'result' || !is_array($event['usage'] ?? null)) {
            return null;
        }

        $u = $event['usage'];
        $int = static fn (mixed $v): int => is_int($v) || is_float($v) ? max(0, (int) $v) : 0;
        $cached = $int($u['cache_read_input_tokens'] ?? 0) + $int($u['cache_creation_input_tokens'] ?? 0);
        $cost = $event['total_cost_usd'] ?? null;

        return [
            'input' => $int($u['input_tokens'] ?? 0) + $cached,
            'output' => $int($u['output_tokens'] ?? 0),
            'cached' => $cached,
            'steps' => $int($event['num_turns'] ?? 0),
            'seconds' => round(max(0, (float) ($int($event['duration_ms'] ?? 0))) / 1000, 1),
            'cost' => is_int($cost) || is_float($cost) ? round(max(0.0, (float) $cost), 4) : null,
        ];
    }

    /** Stop the CLI and everything it started. */
    public function terminate(): void
    {
        if (!is_resource($this->process)) {
            return;
        }

        if ($this->childPid !== null) {
            self::stopProcessGroup($this->childPid);

            return;
        }

        @proc_terminate($this->process, 15);
    }

    /**
     * Stop a process group started by inOwnProcessGroup(): SIGTERM, up to five seconds to
     * finish, then SIGKILL. On Windows, taskkill stops the process tree.
     */
    public static function stopProcessGroup(int $pid): void
    {
        if ($pid <= 0) {
            return;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            self::runQuietly(['taskkill', '/PID', (string) $pid, '/T', '/F']);

            return;
        }

        if (!function_exists('posix_kill')) {
            self::runQuietly(['kill', '-TERM', '--', '-' . $pid]);
            usleep(2000000);
            self::runQuietly(['kill', '-KILL', '--', '-' . $pid]);

            return;
        }

        @posix_kill(-$pid, 15);

        for ($i = 0; $i < 50; $i++) {
            if (!@posix_kill(-$pid, 0)) {
                return;
            }

            usleep(100000);
        }

        @posix_kill(-$pid, 9);
    }

    /**
     * Prefix the argv with setsid where it exists, so the CLI leads a new process group whose
     * id is its own pid. proc_open forks a child that is not a group leader, so setsid can
     * start the new session without forking again and the pid proc_open reports is the CLI's.
     *
     * @param list<string> $argv
     * @return list<string>
     */
    public static function inOwnProcessGroup(array $argv): array
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return $argv;
        }

        foreach (['/usr/bin/setsid', '/bin/setsid'] as $setsid) {
            if (is_executable($setsid)) {
                return array_merge([$setsid], $argv);
            }
        }

        return $argv;
    }

    /**
     * Run the guard hook exactly as the CLI will, with tool calls whose answers are known,
     * before the turn starts. The CLI treats a hook that fails to run as "no objection", so a
     * guard that is broken (a missing PHP binary, a syntax error, a moved install) must stop
     * the turn here instead.
     *
     * @param list<array{payload: array<string, mixed>, expect: int}> $cases
     * @return string|null Null when every case gave the expected answer, else what went wrong.
     */
    public static function checkGuard(string $hookCommand, array $cases, string $cwd): ?string
    {
        foreach ($cases as $case) {
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = @proc_open($hookCommand, $descriptors, $pipes, $cwd);

            if (!is_resource($process)) {
                return 'The guard could not be started.';
            }

            fwrite($pipes[0], Json::encode($case['payload']) . "\n");
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);

            if ($code !== $case['expect']) {
                return 'The guard answered ' . $code . ' where ' . $case['expect'] . ' was expected for '
                    . (string) ($case['payload']['tool_name'] ?? '?') . '. '
                    . trim(substr(Logger::scrub($stderr), 0, 300));
            }
        }

        return null;
    }

    /** @param list<string> $argv */
    private static function runQuietly(array $argv): void
    {
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $descriptors = [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']];
        $process = @proc_open($argv, $descriptors, $pipes);

        if (is_resource($process)) {
            proc_close($process);
        }
    }

    /** @param array<string, mixed> $event */
    private function emit(?callable $onEvent, array $event): void
    {
        $this->log->append($event);

        if ($onEvent !== null) {
            try {
                $onEvent($event);
            } catch (\Throwable $e) {
                $this->logger->warn('Stream consumer threw', ['error' => $e->getMessage()]);
            }
        }
    }

    /** @param array<string, mixed> $event */
    public static function sessionIdFrom(array $event): ?string
    {
        return isset($event['session_id']) && is_string($event['session_id']) ? $event['session_id'] : null;
    }

    /**
     * Add one message's words to the reply so far. Each message from the agent is its own
     * paragraph: run together, "I will check it." and "No other page uses it." read as
     * "it.No other".
     */
    public static function appendText(string $reply, string $text): string
    {
        if ($text === '') {
            return $reply;
        }

        return $reply . ($reply === '' || str_ends_with($reply, "\n") ? '' : "\n\n") . $text;
    }

    /** @param array<string, mixed> $event */
    public static function assistantTextFrom(array $event): string
    {
        if (($event['type'] ?? null) !== 'assistant') {
            return '';
        }

        $content = $event['message']['content'] ?? null;

        if (!is_array($content)) {
            return '';
        }

        $text = '';

        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && isset($block['text'])) {
                $text .= (string) $block['text'];
            }
        }

        return $text;
    }

    /**
     * The words in one partial event (`--include-partial-messages`), or '' for any other kind.
     *
     * @param array<string, mixed> $event
     */
    public static function deltaTextFrom(array $event): string
    {
        $inner = $event['event'] ?? null;

        if (!is_array($inner) || ($inner['type'] ?? null) !== 'content_block_delta') {
            return '';
        }

        $delta = $inner['delta'] ?? null;

        if (!is_array($delta) || ($delta['type'] ?? null) !== 'text_delta') {
            return '';
        }

        // A reply from the agent's helper (a sub-task) is not the reply the person is reading.
        if (($event['parent_tool_use_id'] ?? null) !== null) {
            return '';
        }

        return is_string($delta['text'] ?? null) ? $delta['text'] : '';
    }

    /**
     * Whether the CLI reported a subscription or rate limit. A limit is not retried: a retry
     * cannot change the answer and would spend the rest of the user's allowance.
     *
     * @param array<string, mixed> $event
     */
    public static function isLimitEvent(array $event): bool
    {
        $subtype = $event['subtype'] ?? null;

        if (is_string($subtype) && (str_contains($subtype, 'rate_limit') || str_contains($subtype, 'usage_limit'))) {
            return true;
        }

        // The CLI's own mark on a message the service refused.
        if (($event['type'] ?? null) === 'assistant' && ($event['error'] ?? null) === 'rate_limit') {
            return true;
        }

        if (($event['type'] ?? null) !== 'result') {
            return false;
        }

        $error = isset($event['error']) ? (is_string($event['error']) ? $event['error'] : Json::encode($event['error'])) : '';

        if (stripos($error, 'rate limit') !== false || stripos($error, 'usage limit') !== false) {
            return true;
        }

        // "You've hit your session limit", in a result the CLI itself calls an error. The same
        // words in an answer that worked are only words.
        return ($event['is_error'] ?? false) === true && is_string($event['result'] ?? null)
            && preg_match('/^\W*(?:API Error: *)?(?:You.{1,3}ve (?:hit|reached) your\b.{0,60}\blimit\b|You.{1,3}re out of usage credits|(?:Claude (?:AI )?)?usage limit reached|(?:\d{3} )?rate limit)/i', $event['result']) === 1;
    }

    /**
     * When the limit ends, for a person to read: the CLI's own words ("at 9pm (Europe/London)"), or
     * the time in its rate-limit event. '' when this line does not say.
     *
     * @param array<string, mixed> $event
     */
    public static function limitEnds(array $event, int $now): string
    {
        if (self::isLimitEvent($event) && is_string($event['result'] ?? null)) {
            return preg_match('/\bresets (?:at )?([A-Za-z0-9][A-Za-z0-9 :,]{1,30}(?:\([A-Za-z0-9_\/+-]{1,40}\))?)\s*(?:$|[\r\n.])/', $event['result'], $m) === 1
                ? (preg_match('/^\d[\d:]* ?[ap]m\b/i', $m[1]) === 1 ? 'at ' : '') . trim($m[1]) : '';
        }

        $info = ($event['type'] ?? null) === 'rate_limit_event' ? ($event['rate_limit_info'] ?? null) : null;
        $at = is_array($info) && ($info['status'] ?? null) === 'rejected' ? ($info['resetsAt'] ?? null) : null;

        return is_int($at) && $at > $now && $at < $now + 40 * 86400 ? 'on ' . gmdate('j F \\a\\t H:i', $at) . ' UTC' : '';
    }
}
