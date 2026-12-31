<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Agent\StreamLog;
use Webgentic\Local\Agent\TurnRunner;

/**
 * A request to the AI as the browser sees it: start it, its attachments, its events, stop
 * it, and usage.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 *
 * @phpstan-import-type Record from \Webgentic\Local\Attach\UploadStore
 */
trait TurnTools
{
    // ------------------------------------------------------------------ turns --

    /**
     * Start a turn in one of two phases, whichever the caller asked for.
     *
     * Phase `plan` runs in the site's folder with the tools Read, Glob and Grep, so it can read
     * the site but has no tool that writes. Phase `edit` runs in the staging copy, a folder
     * outside the site, with Edit and Write added. It can read the live site but change only
     * the staging copy.
     *
     * `attachments` is a list of at most ten upload ids. Each must be one of the caller's own and
     * finished, or the whole turn is refused before anything is written. The files then move
     * into the conversation's folder in the same transaction that records the turn.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function turnStart(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $prompt = trim((string) ($payload['prompt'] ?? ''));
        $phase = (string) ($payload['phase'] ?? Sandbox::PHASE_PLAN);

        if ($prompt === '') {
            throw new UserFacingException('Say what you would like changed.');
        }

        // Checked first and without writing anything, so a refused attachment leaves no trace.
        $userId = (int) ($payload['user_id'] ?? 0);
        $uploads = $this->finishedUploads($userId, $payload['attachments'] ?? []);

        // The owner's daily limit counts new requests. The editing step that follows a plan is part
        // of that request; one with no plan waiting for it is not, whatever it calls itself.
        if ($phase !== Sandbox::PHASE_EDIT || !$this->planWaitsForEdit((int) $conversation['id'])) {
            $limit = $this->dailyLimit();
            $owner = $this->db->selectOne('SELECT is_owner FROM users WHERE id = ?', [$userId]);

            if ($limit > 0 && !(bool) ($owner['is_owner'] ?? false) && $this->requestsToday($userId) >= $limit) {
                throw new UserFacingException(
                    'You have sent ' . $limit . ($limit === 1 ? ' request' : ' requests') . ' today, the most the owner '
                    . 'allows in a day. You can send more tomorrow, or ask the owner to raise the limit.'
                );
            }
        }

        // Refuse before anything is written if the CLI is missing or signed out. A demo with
        // recorded answers and nobody signed in goes on with a step it has an answer for.
        $recorded = $this->playsRecordings();

        if ($recorded) {
            $this->refuseUnrecorded((int) $conversation['id'], $payload, $phase, $prompt);
        }

        $check = $recorded ? ['ok' => true, 'message' => ''] : $this->claudeCheck();

        if (!$check['ok']) {
            throw new UserFacingException($check['message']);
        }

        if (!in_array($phase, [Sandbox::PHASE_PLAN, Sandbox::PHASE_EDIT], true)) {
            throw new UserFacingException('Unknown turn phase.');
        }

        $conversationId = (int) $conversation['id'];

        // One turn at a time per conversation. Two turns that resume the same Claude session
        // can lose a reply.
        $live = $this->db->selectOne(
            "SELECT id FROM turns WHERE conversation_id = ? AND status IN ('queued','running')",
            [$conversationId]
        );

        if ($live !== null) {
            throw new UserFacingException(
                'This conversation is already working on turn ' . $live['id'] . '. Wait for it '
                . 'to finish, or interrupt it.'
            );
        }

        $stepId = $this->stepOfTurn($conversationId, $payload);
        // Read before anything is written: a step whose product is not there leaves nothing behind.
        $context = $this->contextOfStep($stepId, self::pageContext($payload['context'] ?? null));
        $changeId = $phase === Sandbox::PHASE_EDIT
            ? $this->prepareStage($conversationId, $payload)
            : null;

        $dataDir = $this->config->requireString('data_dir');
        $streamPath = $dataDir . '/streams/' . $conversationId . '-' . $this->clock->now()
            . '-' . bin2hex(random_bytes(4)) . '.jsonl';

        $ownerDir = $uploads === [] ? '' : $this->uploads()->ownerDir($userId);

        // The turn and its files are recorded together. If the files cannot be moved, there is
        // no turn, and the uploads are still waiting to be sent again.
        $attached = [];

        try {
            $turnId = $this->db->transaction(function () use (
                $conversationId,
                $phase,
                $prompt,
                $streamPath,
                $userId,
                $ownerDir,
                $uploads,
                $context,
                $changeId,
                $stepId,
                $recorded,
                &$attached
            ): int {
                // `recorded` decides who answers, once: the worker plays a marked turn and never an
                // unmarked one, so the mark on screen cannot differ from what happened.
                $this->db->execute(
                    'INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context, step_id, recorded)
                     VALUES (?, ?, ?, \'queued\', ?, ?, ?, ?, ?)',
                    [$conversationId, $phase, $prompt, $streamPath, $this->clock->now(), $context, $stepId, $recorded ? 1 : 0]
                );
                $turnId = $this->db->lastInsertId();

                // Two tabs may have asked in one moment, both after the look above and before this
                // row, which holds the database: only the first one begins.
                if ($this->db->selectOne("SELECT id FROM turns WHERE conversation_id = ? AND id <> ? AND status IN ('queued','running')", [$conversationId, $turnId]) !== null) {
                    throw new UserFacingException('Another request is running in this conversation. Wait for it, or press Stop first.');
                }

                if ($changeId !== null && $stepId !== null) {
                    $this->db->execute('UPDATE job_steps SET change_id = ?, kept = 0 WHERE id = ?', [$changeId, $stepId]);
                }

                // The change this editing step makes, so the conversation can show what became
                // of it under the step that made it.
                if ($changeId !== null) {
                    $this->db->execute('UPDATE changes SET turn_id = ? WHERE id = ?', [$turnId, $changeId]);
                }

                if ($uploads !== []) {
                    $attached = $this->conversationFiles()
                        ->claim($conversationId, $turnId, $userId, $ownerDir, $uploads);
                }

                return $turnId;
            });
        } catch (\Throwable $e) {
            // No turn will run, so the working copy made for it is of no use to anyone.
            if ($changeId !== null) {
                $this->stageFor($changeId)->destroy();
                $this->db->execute(
                    'UPDATE changes SET status = \'refused\', refused_reason = ?, decided_at = ? WHERE id = ?',
                    ['The turn could not be started.', $this->clock->now(), $changeId]
                );
            }

            throw $e;
        }

        foreach ($uploads as $upload) {
            $this->uploads()->release($userId, $upload['id']);
        }

        // Hand the turn to a detached worker (bin/wgl-turn) and return at once. A turn takes
        // minutes and an HTTP request must not. The caller gets a turn id and polls the
        // transcript, which survives a proxy timeout, a browser refresh or a daemon restart,
        // and leaves the daemon's accept loop free to answer those polls.
        $this->startWorker($turnId, $changeId);

        return [
            'turn_id' => $turnId,
            'change_id' => $changeId,
            'status' => 'running',
            'attachments' => $attached,
            'recorded' => $recorded ? 1 : 0,
            'typical_seconds' => $recorded ? null : $this->typicalSeconds($phase, $turnId),
        ];
    }

    /**
     * How long a step of this kind usually takes on this site: the median of the last 15 that
     * finished, or null with fewer than 3 to go on. Shown while Claude works, so a person knows
     * whether to wait or come back later.
     */
    private function typicalSeconds(string $phase, int $exceptTurnId): ?int
    {
        $rows = $this->db->select(
            "SELECT ended_at - started_at AS took FROM turns
             WHERE phase = ? AND status = 'complete' AND ended_at IS NOT NULL AND id <> ? AND recorded = 0
             ORDER BY id DESC LIMIT 15",
            [$phase, $exceptTurnId]
        );
        $took = array_values(array_filter(
            array_map(static fn (array $row): int => (int) $row['took'], $rows),
            static fn (int $seconds): bool => $seconds > 0
        ));

        if (count($took) < 3) {
            return null;
        }

        sort($took);
        $middle = intdiv(count($took), 2);

        return count($took) % 2 === 1 ? $took[$middle] : intdiv($took[$middle - 1] + $took[$middle], 2);
    }

    /**
     * The uploads a turn names, checked and loaded. Nothing is changed.
     *
     * @param mixed $ids What the caller sent as `attachments`: a list of upload ids.
     * @return list<Record>
     * @throws UserFacingException for a list that is too long, an id that is not the caller's,
     *                             and an upload that is unfinished, refused or gone.
     */
    private function finishedUploads(int $userId, mixed $ids): array
    {
        if ($ids === null || $ids === []) {
            return [];
        }

        if (!is_array($ids) || count($ids) > 10) {
            throw new UserFacingException(
                is_array($ids)
                    ? 'You can attach up to 10 files at once.'
                    : 'The attached files were not understood. Attach them again.'
            );
        }

        $store = $this->uploads();
        $ownerDir = $store->ownerDir($userId);
        $found = [];

        foreach ($ids as $id) {
            if (!is_string($id)) {
                throw new UserFacingException('The attached files were not understood. Attach them again.');
            }

            $record = $store->find($userId, $id);

            if ($record === null) {
                // With no record there is no file name to put in the message.
                throw new UserFacingException('An attached file is no longer on the server (attach it again)');
            }

            // Keyed by id, so the same upload named twice is still one upload.
            $found[$record['id']] = $record;
        }

        foreach ($found as $record) {
            if ($record['status'] === 'open') {
                throw new UserFacingException($record['name'] . ' had not finished uploading');
            }

            if ($record['status'] !== 'ready') {
                $reason = $record['refused'][0]['reason'] ?? 'it cannot be used';

                throw new UserFacingException($record['name'] . ' could not be used: ' . $reason);
            }

            foreach ($record['results'] as $result) {
                $names = array_filter([$result['file'], $result['text_file']]);

                foreach ($names as $name) {
                    // A name in a record is a bare file name this daemon made.
                    if ($name !== basename($name) || !is_file($ownerDir . '/' . $name)) {
                        throw new UserFacingException(
                            $record['name'] . ' is no longer on the server (attach it again)'
                        );
                    }
                }
            }
        }

        return array_values($found);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function uploadBegin(array $payload): array
    {
        return $this->uploads()->begin(
            (int) ($payload['user_id'] ?? 0),
            (string) ($payload['name'] ?? ''),
            (int) ($payload['size'] ?? 0),
            (string) ($payload['type'] ?? '')
        );
    }

    /**
     * One piece of an upload, as base64. The web tier decoded nothing and wrote nothing: it
     * forwards the bytes it was sent, and the daemon is the only process that keeps them.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function uploadPiece(array $payload): array
    {
        $bytes = base64_decode((string) ($payload['data'] ?? ''), true);

        if ($bytes === false) {
            throw new UserFacingException('That part of the file could not be read.');
        }

        return $this->uploads()->piece(
            (int) ($payload['user_id'] ?? 0),
            (string) ($payload['upload_id'] ?? ''),
            (int) ($payload['offset'] ?? -1),
            $bytes
        );
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function uploadDiscard(array $payload): array
    {
        return [
            'discarded' => $this->uploads()->discard(
                (int) ($payload['user_id'] ?? 0),
                (string) ($payload['upload_id'] ?? '')
            ),
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function attachmentPreview(array $payload): array
    {
        return $this->conversationFiles()->preview(
            (int) ($payload['user_id'] ?? 0),
            (int) ($payload['attachment_id'] ?? 0)
        );
    }

    /**
     * Start the detached worker that runs one turn.
     *
     * This is a separate process, not a fork, because pcntl_fork does not exist on Windows.
     * The worker receives only the turn id and the config path, and reads the rest from the
     * database.
     */
    private function startWorker(int $turnId, ?int $changeId): void
    {
        $argv = [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/bin/wgl-turn',
            '--config',
            (string) $this->config->get('config_path', ''),
            '--turn',
            (string) $turnId,
        ];

        if ($changeId !== null) {
            $argv[] = '--change';
            $argv[] = (string) $changeId;
        }

        $cwd = dirname(__DIR__, 2);
        $ok = DIRECTORY_SEPARATOR === '\\'
            ? self::launchDetachedWindows($argv, $cwd)
            : self::launchDetachedPosix($argv, $cwd);

        if (!$ok) {
            $this->db->execute(
                'UPDATE turns SET status = \'failed\', failure_reason = ?, ended_at = ? WHERE id = ?',
                [
                    'The turn worker could not be started. Run: php bin/wgl doctor',
                    $this->clock->now(),
                    $turnId,
                ]
            );

            throw new UserFacingException('The turn could not be started. The server log has the detail.');
        }

        // No pid is recorded here. The process that proc_open returns (the `cmd start`
        // wrapper or the backgrounding shell) is a launcher, not the worker, and it has
        // exited by the time anyone could use its pid. Instead runTurn() stores the pid of the
        // `claude` process in turns.child_pid once it starts.
    }

    /**
     * Start the worker through `cmd /c start` so that it is not tied to this process.
     *
     * PHP waits for a child to exit whenever its process handle is destroyed (proc_close(),
     * unset(), or the variable leaving scope), so the handle cannot simply be dropped. Instead
     * we wait on something that exits at once: cmd.exe runs `start`, which launches the worker
     * detached and returns. The proc_close() below waits for cmd.exe, not for the turn.
     *
     * Standard I/O goes to NUL files, not pipes. Windows lets child processes inherit pipe
     * handles, so a pipe given to cmd.exe is also held by the worker and by the `claude`
     * process it starts, and reading it to EOF would block until the turn ends.
     *
     * @param list<string> $argv PHP binary, script path and arguments for the worker
     * @param string       $cwd  Working directory for the worker
     */
    private static function launchDetachedWindows(array $argv, string $cwd): bool
    {
        // `start` is a cmd.exe builtin, not a program, so it needs one command-line string
        // rather than an argv array. Each argument is quoted by hand. The arguments are the PHP
        // binary, the script path, the config path and the turn id, which come from this
        // install's configuration and database, never from a request or from the model.
        $quoted = array_map(
            static fn (string $a): string => '"' . str_replace('"', '""', $a) . '"',
            $argv
        );

        // The empty quoted title comes first, then /B (no new window), then the command. Without
        // the title, cmd would read the first quoted argument as the window title.
        $line = 'start "" /B ' . implode(' ', $quoted);

        $descriptors = [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']];
        $process = @proc_open($line, $descriptors, $pipes, $cwd);

        if (!is_resource($process)) {
            return false;
        }

        // This waits for cmd.exe, which returns as soon as `start` has launched the worker.
        // It does not wait for the turn.
        proc_close($process);

        return true;
    }

    /**
     * Start the worker on Linux and macOS with the usual shell idiom for a detached job.
     *
     * `sh -c` backgrounds the command with `&` and exits at once, and the worker is then
     * adopted by init. As on Windows, the handle we wait on belongs to `sh`, not to the turn.
     *
     * The shell line sends the worker's stdin, stdout and stderr to /dev/null before it runs.
     * The launcher's own descriptors are files too, because a pipe could be inherited by the
     * background job in the moment before that redirection takes effect.
     *
     * @param list<string> $argv PHP binary, script path and arguments for the worker
     * @param string       $cwd  Working directory for the worker
     */
    private static function launchDetachedPosix(array $argv, string $cwd): bool
    {
        $line = 'exec ' . implode(' ', array_map('escapeshellarg', $argv))
            . ' < /dev/null > /dev/null 2>&1 &';

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];
        $process = @proc_open(['sh', '-c', $line], $descriptors, $pipes, $cwd, null, ['bypass_shell' => true]);

        if (!is_resource($process)) {
            return false;
        }

        proc_close($process);

        return true;
    }

    // ------------------------------------------------------------------ turns --

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function turnEvents(array $payload): array
    {
        $turnId = (int) ($payload['turn_id'] ?? 0);
        $userId = (int) ($payload['user_id'] ?? 0);

        $turn = $this->db->selectOne(
            'SELECT t.* FROM turns t
             JOIN conversations c ON c.id = t.conversation_id
             WHERE t.id = ? AND c.user_id = ?',
            [$turnId, $userId]
        );

        if ($turn === null) {
            throw new UserFacingException('No such turn.');
        }

        $log = new StreamLog((string) $turn['stream_path']);
        // Return at most 1 MiB of events per reply. The browser asks for the rest with the
        // returned offset, so a long transcript stays under the web tier's read limit.
        $read = $log->read(max(0, (int) ($payload['offset'] ?? 0)), 1048576);

        return [
            'status' => (string) $turn['status'],
            'reason' => $turn['failure_reason'],
            'events' => $read['events'],
            'offset' => $read['offset'],
            'total' => $read['total'],
            'usage' => self::usageOf($turn['usage'] ?? null),
            'recorded' => (int) ($turn['recorded'] ?? 0),
        ];
    }

    /**
     * A stored usage record as numbers, or null. Only the known keys are passed on.
     *
     * @return array<string, int|float|null>|null
     */
    private static function usageOf(mixed $stored): ?array
    {
        $usage = is_string($stored) && $stored !== '' ? json_decode($stored, true) : null;

        if (!is_array($usage)) {
            return null;
        }

        $out = [];

        foreach (['input', 'output', 'cached', 'steps', 'seconds', 'cost'] as $key) {
            $value = $usage[$key] ?? null;
            $out[$key] = is_int($value) || is_float($value) ? $value : null;
        }

        return $out;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function turnInterrupt(array $payload): array
    {
        $turnId = (int) ($payload['turn_id'] ?? 0);
        $userId = (int) ($payload['user_id'] ?? 0);

        $turn = $this->db->selectOne(
            'SELECT t.* FROM turns t
             JOIN conversations c ON c.id = t.conversation_id
             WHERE t.id = ? AND c.user_id = ?',
            [$turnId, $userId]
        );

        if ($turn === null) {
            throw new UserFacingException('No such turn.');
        }

        $pid = $turn['child_pid'] === null ? 0 : (int) $turn['child_pid'];

        if ($pid === 0 || !in_array($turn['status'], ['queued', 'running'], true)) {
            return ['interrupted' => false, 'reason' => 'That turn is not running any more.'];
        }

        // Said before the process is stopped: its worker reads this status as soon as it ends.
        $this->db->execute(
            'UPDATE turns SET status = \'interrupted\', failure_reason = ?, ended_at = ?
             WHERE id = ? AND status IN (\'queued\', \'running\')',
            ['Stopped at your request.', $this->clock->now(), $turnId]
        );

        // child_pid is the CLI's own pid, stored when it started. On Linux and macOS it leads
        // its own process group, so stopping the group stops the CLI and anything it started.
        // On Windows taskkill stops the process tree.
        TurnRunner::stopProcessGroup($pid);

        $this->audit('user:' . $userId, 'turn.interrupted', (string) $turnId, '', (string) ($payload['ip'] ?? ''));

        return ['interrupted' => true];
    }

    /**
     * Tokens and the CLI's own cost estimate added up over the last day, 7 days and 30 days:
     * the caller's own requests, and for the owner everyone's too. Only requests whose usage
     * the CLI reported are counted, and the count says how many that was.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function usageSummary(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $owner = (bool) ($this->db->selectOne('SELECT is_owner FROM users WHERE id = ?', [$userId])['is_owner'] ?? false);
        $now = $this->clock->now();
        $spans = ['day' => 86400, 'week' => 7 * 86400, 'month' => 30 * 86400];
        $blank = static fn (): array => ['requests' => 0, 'tokens' => 0, 'cached' => 0, 'output' => 0, 'cost' => 0.0, 'priced' => 0];
        $mine = array_map($blank, $spans);
        $everyone = array_map($blank, $spans);

        $rows = $this->db->select(
            'SELECT t.usage, t.started_at, c.user_id FROM turns t
             JOIN conversations c ON c.id = t.conversation_id
             WHERE t.started_at >= ? AND t.usage IS NOT NULL',
            [$now - $spans['month']]
        );

        foreach ($rows as $row) {
            $usage = self::usageOf($row['usage']);

            if ($usage === null) {
                continue;
            }

            $age = max(0, $now - (int) $row['started_at']);

            foreach ($spans as $name => $seconds) {
                if ($age > $seconds) {
                    continue;
                }

                $everyone[$name] = self::addUsage($everyone[$name], $usage);

                if ((int) $row['user_id'] === $userId) {
                    $mine[$name] = self::addUsage($mine[$name], $usage);
                }
            }
        }

        $round = static function (array $sums): array {
            foreach ($sums as $name => $sum) {
                $sums[$name]['cost'] = round((float) $sum['cost'], 2);
            }

            return $sums;
        };

        return ['mine' => $round($mine), 'everyone' => $owner ? $round($everyone) : null];
    }

    /**
     * One request's usage added to a running sum.
     *
     * @param array<string, int|float> $sum
     * @param array<string, int|float|null> $usage
     * @return array<string, int|float>
     */
    private static function addUsage(array $sum, array $usage): array
    {
        $sum['requests']++;
        $sum['tokens'] += (int) ($usage['input'] ?? 0) + (int) ($usage['output'] ?? 0);
        $sum['cached'] += (int) ($usage['cached'] ?? 0);
        $sum['output'] += (int) ($usage['output'] ?? 0);

        if ($usage['cost'] !== null) {
            $sum['cost'] += (float) $usage['cost'];
            $sum['priced']++;
        }

        return $sum;
    }
}
