<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Agent\ClaudeInvocation;
use Webgentic\Local\Agent\RecordedAnswers;
use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Agent\StreamLog;
use Webgentic\Local\Agent\TurnRunner;
use Webgentic\Local\Attach\FilePolicy;
use Webgentic\Local\Change\CheckRecord;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\UnsafeStageException;
use Webgentic\Local\Seo\Guide;

/**
 * The run of one turn in the worker: the stage, the AI, the proposal it leaves, and the
 * demo's recordings.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait TurnRunTools
{
    /**
     * Run one queued turn to completion. Called by bin/wgl-turn, in the worker process.
     *
     * @return array<string, mixed>
     */
    public function executeTurn(int $turnId, ?int $changeId): array
    {
        $turn = $this->db->selectOne('SELECT * FROM turns WHERE id = ?', [$turnId]);

        if ($turn === null) {
            throw new UserFacingException('No such turn: ' . $turnId);
        }

        // Do not start a turn twice. Two processes that resume the same Claude session can
        // lose a reply.
        if ($turn['status'] !== 'queued') {
            throw new UserFacingException('Turn ' . $turnId . ' is ' . $turn['status'] . ', not queued.');
        }

        $this->db->execute('UPDATE turns SET status = \'running\' WHERE id = ?', [$turnId]);

        return $this->runTurn(
            (int) $turn['conversation_id'],
            $turnId,
            (string) $turn['phase'],
            (string) $turn['prompt'],
            (string) $turn['stream_path'],
            $changeId
        );
    }

    /**
     * Run the `claude` process for one turn and record how it ended.
     *
     * @param bool $isRetry True on the second attempt after a stale session id. The retry
     *                      starts a fresh Claude session and uses its own rules files.
     * @return array<string, mixed>
     */
    private function runTurn(
        int $conversationId,
        int $turnId,
        string $phase,
        string $prompt,
        string $streamPath,
        ?int $changeId,
        bool $isRetry = false
    ): array {
        $appRoot = $this->config->requireString('site_app_root');
        $dataDir = $this->config->requireString('data_dir');
        $claudeHome = $this->config->requireString('agent.claude_home');
        $stageDir = $changeId === null ? null : $this->stageRoot() . '/' . $changeId;
        $denyList = $this->denyList();
        $patterns = DenyList::patterns();

        $contextRow = $this->db->selectOne('SELECT context, recorded FROM turns WHERE id = ?', [$turnId]);
        $contextJson = is_string($contextRow['context'] ?? null) ? $contextRow['context'] : null;
        $rewrite = self::rewriteOf($contextJson);
        // Pages the CMS keeps in its database: copies to read, gone when the turn ends.
        $pages = $rewrite === null ? $this->pagesForTurn($phase, $conversationId, $changeId, $contextJson) : null;

        [$plans, $pages] = $rewrite === null ? $this->planForTurn($phase, $turnId, $pages) : ['', $pages];

        // The conversation's attached files, when it has any that are still on disk. They are
        // readable in both phases and never writable.
        $files = $this->conversationFiles();
        $sandbox = new Sandbox(
            $phase,
            $appRoot,
            $phase === Sandbox::PHASE_EDIT ? $stageDir : null,
            $this->ownPaths(),
            $denyList->allowedRoots(),
            $this->noRead(),
            $patterns['no_write'],
            $files->listing($conversationId) === [] && $pages === null ? null : $files->dir($conversationId)
        );

        $log = new StreamLog($streamPath);
        $turnFiles = $sandbox->writeFiles($dataDir . '/agent/turn-' . $turnId . ($isRetry ? '-retry' : ''));

        try {
            $guardProblem = TurnRunner::checkGuard(
                $sandbox->hookCommand($turnFiles['rules']),
                $sandbox->guardSelfTest(),
                $sandbox->workDir()
            );

            if ($guardProblem !== null) {
                $this->logger->security('Turn refused: the guard failed its self-test', ['turn' => $turnId, 'problem' => $guardProblem]);
                $reason = 'The turn was not started because the safety check that guards every tool call '
                    . 'is not working on this server. Run php bin/wgl doctor.';
                $log->create();
                $log->append(['kind' => 'error', 'at' => $this->clock->iso(), 'message' => $reason]);
                $this->db->execute(
                    'UPDATE turns SET status = \'failed\', failure_reason = ?, ended_at = ? WHERE id = ?',
                    [$reason, $this->clock->now(), $turnId]
                );

                return ['status' => 'failed', 'reason' => $reason, 'text' => '', 'diff' => null, 'stream_bytes' => $log->bytes()];
            }

            // Only the plan phase continues a Claude session. The CLI stores a session under its
            // working directory, and the edit phase works in the staging copy, so it starts a
            // new session and gets the agreed plan in its prompt.
            $sessionId = null;

            if ($phase === Sandbox::PHASE_PLAN && !$isRetry) {
                $conversation = $this->db->selectOne('SELECT claude_session FROM conversations WHERE id = ?', [$conversationId]);
                $stored = $conversation['claude_session'] ?? null;
                $sessionId = is_string($stored) && $stored !== '' ? $stored : null;
            }

            $invocation = new ClaudeInvocation(
                $this->config->requireString('agent.claude_binary'),
                $sandbox,
                $turnFiles['settings'],
                $turnFiles['mcp'],
                $sessionId,
                $this->turnModel()
            );

            // Which page each copy is, for the line that says what is being read or changed. An answer
            // that is played back reads nothing, so nothing is said about copies.
            if ($pages !== null && (int) ($contextRow['recorded'] ?? 0) !== 1) {
                $log->create();
                $log->append([
                    'kind' => 'pages', 'at' => $this->clock->iso(),
                    'dir' => str_replace('\\', '/', $pages['dir']), 'here' => $pages['here'], 'names' => (object) $pages['names'],
                    'work' => $phase === Sandbox::PHASE_EDIT
                        ? ['dir' => str_replace('\\', '/', $sandbox->workDir()) . '/' . self::PAGES_DIR, 'files' => $pages['files']] : null,
                ]);
            }

            $db = $this->db;
            $runner = new TurnRunner(
                $invocation,
                $log,
                $this->clock,
                $this->logger,
                $sandbox->workDir(),
                $claudeHome,
                $this->config->getInt('agent.turn_timeout_seconds', 3600),
                $this->claudeLogin()->token(),
                // Store the CLI's pid. It leads its own process group, so Stop can end the group.
                static function (int $pid) use ($db, $turnId): void {
                    $db->execute('UPDATE turns SET child_pid = ? WHERE id = ?', [$pid, $turnId]);
                }
            );

            $outcome = (int) ($contextRow['recorded'] ?? 0) === 1 ? $this->playRecorded($turnId, $phase, $changeId, $log) : $runner->run(
                $phase === Sandbox::PHASE_PLAN && $rewrite !== null
                    ? $this->rewritePrompt($prompt, $rewrite)
                    : $this->wrapPrompt(
                        $phase,
                        $prompt,
                        $sandbox->workDir(),
                        $changeId,
                        $conversationId,
                        ($pages['block'] ?? '') . $plans . $this->stepBlock($phase, $turnId) . self::contextBlock($contextJson) . self::writingBlock($contextJson)
                            . Guide::block($prompt, $this->adapter->id(), dirname(__DIR__, 2) . '/skills/seo')
                    )
            );
        } finally {
            Sandbox::removeFiles($turnFiles['dir']);

            if ($pages !== null) {
                self::removePages($pages['dir']);
            }
        }

        // The CLI deletes old transcripts after about 30 days, so a stored session id can go
        // stale. Forget it and run once more with a new session. A second failure is final.
        if ($outcome['reason'] === 'resume_failed' && !$isRetry) {
            $this->db->execute('UPDATE conversations SET claude_session = NULL WHERE id = ?', [$conversationId]);
            $log->append([
                'kind' => 'retry',
                'at' => $this->clock->iso(),
                'reason' => 'The earlier session had expired, so this request started a fresh one.',
            ]);

            return $this->runTurn($conversationId, $turnId, $phase, $prompt, $streamPath, $changeId, true);
        }

        if ($phase === Sandbox::PHASE_PLAN && $outcome['session_id'] !== null) {
            $this->db->execute(
                'UPDATE conversations SET claude_session = ?, updated_at = ? WHERE id = ?',
                [$outcome['session_id'], $this->clock->now(), $conversationId]
            );
        }

        $reason = $outcome['reason'] === 'resume_failed' ? null : $outcome['reason'];

        // The proposal is recorded (diff fingerprint, summary, checks) BEFORE the turn is marked
        // finished. The browser opens the review as soon as it sees the turn end; in the other
        // order it could read the change before its checks and fingerprint were written.
        $diffSummary = null;

        if ($phase === Sandbox::PHASE_EDIT && $changeId !== null && !$this->dropStoppedStep($turnId, $changeId, $outcome['status'] === 'complete')) {
            try {
                // The person watching sees which check is running. Nothing waits for that to be seen.
                $starts = function (string $check) use ($log): void {
                    $log->append(['kind' => 'check', 'at' => $this->clock->iso(), 'check' => $check]);
                };
                $diffSummary = $this->finaliseProposal($changeId, $outcome['text'], (string) ($outcome['last_text'] ?? ''), $starts);
            } catch (\Throwable $e) {
                $this->logger->error('Recording the proposal failed', ['change' => $changeId, 'error' => $e->getMessage()]);
                $this->dropMade($changeId);
                $this->stageFor($changeId)->destroy();
                $this->db->execute(
                    'UPDATE changes SET status = \'refused\', refused_reason = ?, decided_at = ? WHERE id = ?',
                    ['The change could not be prepared for review.', $this->clock->now(), $changeId]
                );
                $diffSummary = ['files' => [], 'refused' => 'The change could not be prepared for review. Nothing has been applied.'];
            }
        }

        // Kept before the turn is marked finished, so the drawer finds the plan when it sees the end.
        if ($phase === Sandbox::PHASE_PLAN && $rewrite === null && $outcome['status'] === 'complete') {
            $this->planFromTurn($conversationId, $turnId, $prompt, (string) $outcome['text'], $log);
        }

        // An interrupt marks the turn 'interrupted' before the CLI has stopped. Keep that status.
        $this->db->execute(
            'UPDATE turns SET status = CASE WHEN status = \'interrupted\' THEN status ELSE ? END,
                 failure_reason = CASE WHEN status = \'interrupted\' THEN failure_reason ELSE ? END,
                 exit_code = ?, ended_at = ?, stream_bytes = ?, child_pid = NULL, usage = ?
             WHERE id = ?',
            [
                $outcome['status'], $reason, $outcome['exit_code'], $this->clock->now(), $log->bytes(),
                is_array($outcome['usage'] ?? null) ? json_encode($outcome['usage']) : null, $turnId,
            ]
        );

        return [
            'status' => $outcome['status'],
            'reason' => $reason,
            'text' => $outcome['text'],
            'diff' => $diffSummary,
            'stream_bytes' => $log->bytes(),
        ];
    }

    // ---------------------------------------------------------------- changes --

    /**
     * Create the change row and copy the files named in the plan into a new staging folder.
     *
     * Reads `files` (paths relative to the site root) and `plan` from the payload and returns
     * the new change id.
     *
     * @param array<string, mixed> $payload
     */
    private function prepareStage(int $conversationId, array $payload): int
    {
        /** @var list<string> $paths */
        $paths = is_array($payload['files'] ?? null) ? array_values($payload['files']) : [];
        $plan = (string) ($payload['plan'] ?? '');

        if ($paths === []) {
            throw new UserFacingException(
                'The plan named no files, so there is nothing to edit. Ask again, more specifically.'
            );
        }

        // "Ask for a change" from a review: the new working copy starts from the waiting one, not
        // from the live files, so Claude builds on its own work. The waiting change stays as it is
        // until the new one is ready (finaliseProposal retires it), so a failed turn loses nothing.
        $reviseOf = (int) ($payload['revise_of'] ?? 0);

        if ($reviseOf > 0) {
            $draft = $this->db->selectOne(
                "SELECT diff_fingerprint FROM changes WHERE id = ? AND conversation_id = ? AND status = 'proposed'",
                [$reviseOf, $conversationId]
            );

            if ($draft === null) {
                throw new UserFacingException(
                    'That change is no longer waiting for review, so it cannot be changed further. Ask again from the start.'
                );
            }

            $this->refuseChosenByHand($reviseOf);

            // Every file of the draft goes into the new copy, also one that was only opened. If the
            // site has moved on since, the old copy would take off what went live, so it stops here.
            $this->refuseOutOfDate($reviseOf, $draft);
        }

        [$paths, $pageRefs, $newPages] = $this->planPages(array_map('strval', $paths), $reviseOf > 0);
        $this->refuseBeyondProduct((int) ($payload['step_id'] ?? 0), $reviseOf, $paths, $pageRefs, $newPages);
        $this->refuseSharedFile((int) ($payload['step_id'] ?? 0), $reviseOf, $paths, $pageRefs, $newPages);

        if (count($paths) > 200) {
            throw new UserFacingException(
                'That plan names ' . count($paths) . ' files. Break the request into smaller '
                . 'pieces so the diff stays readable.'
            );
        }

        $title = self::changeTitle((string) ($payload['title'] ?? ''), (string) ($payload['prompt'] ?? ''));

        $this->db->execute(
            'INSERT INTO changes (conversation_id, summary, plan, title, status, created_at)
             VALUES (?, \'\', ?, ?, \'proposed\', ?)',
            [$conversationId, $plan, $title, $this->clock->now()]
        );
        $changeId = $this->db->lastInsertId();

        // A newer version of a plan's draft stands on what the older one stood on.
        if ($reviseOf > 0) {
            $this->db->execute('INSERT INTO change_under (change_id, under_id) SELECT ?, under_id FROM change_under WHERE change_id = ?', [$changeId, $reviseOf]);
        }

        $stage = $this->stageFor($changeId);
        $stage->create();

        $this->db->execute(
            'UPDATE changes SET stage_dir = ? WHERE id = ?',
            [$stage->dir(), $changeId]
        );

        $refused = [];

        foreach ($paths as $path) {
            $verdict = $stage->add((string) $path);

            if (!$verdict->allowed) {
                $refused[] = $verdict->reason;
            }
        }

        $refused = array_merge($refused, $this->stagePages($changeId, $stage, $pageRefs, $newPages, $reviseOf));

        if ($reviseOf > 0) {
            $refused = array_merge($refused, self::carryOver($this->stageFor($reviseOf), $stage));
            $this->db->execute('UPDATE changes SET replaces = ? WHERE id = ?', [$reviseOf, $changeId]);
        }

        if ($refused !== []) {
            $this->logger->security('Staging refused paths', ['change' => $changeId, 'reasons' => $refused]);
        }

        if ($stage->files() === [] && !$this->hasPages($changeId)) {
            $stage->destroy();
            $this->db->execute(
                'UPDATE changes SET status = \'refused\', refused_reason = ? WHERE id = ?',
                [implode(' ', $refused), $changeId]
            );

            throw UserFacingException::from(
                new RuntimeException('None of the files in that plan may be changed. ' . implode(' ', $refused)),
                $this->pathWords()
            );
        }

        return $changeId;
    }

    /**
     * Compare the staging copy with the live site, scan the result for secrets and record it.
     * Called when an edit turn ends. $lastText is the agent's last message, its report of what
     * it did, which becomes the change's summary.
     *
     * @param (\Closure(string): void)|null $starts Told the name of each check as it starts.
     * @return array<string, mixed>
     */
    private function finaliseProposal(int $changeId, string $assistantText, string $lastText = '', ?\Closure $starts = null): array
    {
        $stage = $this->stageFor($changeId);

        try {
            // Attached files the agent asked for are copied in first, so the diff, the secret
            // scan and the fingerprint all see them like any other added file.
            $placements = $this->placeAttachments($changeId, $stage);
            $pagesRefused = $this->takePages($changeId, $stage);

            if ($pagesRefused !== null) {
                $this->dropMade($changeId);
                $stage->destroy();
                $this->db->execute(
                    'UPDATE changes SET status = \'refused\', refused_reason = ?, decided_at = ? WHERE id = ?',
                    [$pagesRefused, $this->clock->now(), $changeId]
                );
                $this->logger->security('Change refused: page content', ['change' => $changeId, 'reason' => $pagesRefused]);

                return ['files' => [], 'refused' => $pagesRefused];
            }

            $diffs = $this->diffsFor($changeId, $stage);
        } catch (UnsafeStageException $e) {
            $this->dropMade($changeId);
            $stage->destroy();
            $this->db->execute(
                'UPDATE changes SET status = \'refused\', refused_reason = ?, decided_at = ? WHERE id = ?',
                ['Refused: the working copy held something that is not an ordinary file.', $this->clock->now(), $changeId]
            );
            $this->logger->security('Change refused: unsafe entry in the stage', ['change' => $changeId, 'error' => $e->getMessage()]);

            return ['files' => [], 'refused' => 'This change was refused because the working copy held a link or another file that is not an ordinary file. Nothing has been applied.'];
        }

        $rejected = $stage->rejectedDeletions();

        if ($rejected !== []) {
            $this->logger->security('Deletion requests refused', ['change' => $changeId, 'count' => count($rejected)]);
        }

        if ($placements['rejected'] !== []) {
            $this->logger->security('Attached-file placements refused', [
                'change' => $changeId,
                'count' => count($placements['rejected']),
                'reasons' => array_values(array_unique(array_column($placements['rejected'], 'reason'))),
            ]);
        }

        if ($diffs === []) {
            $stage->destroy();
            $this->db->execute(
                'UPDATE changes SET status = \'refused\', refused_reason = ?, decided_at = ? WHERE id = ?',
                ['Nothing was changed.', $this->clock->now(), $changeId]
            );

            return ['files' => [], 'refused' => 'Nothing was changed.'];
        }

        // The agent has no shell or web tool, so the diff is the main way data can leave a
        // turn. Refuse a diff that contains a secret instead of showing it. See docs/threat-model.md, T2.
        $starts?->__invoke(CheckRecord::SECRETS);
        $findings = $this->secretScanner()->scanDiffs($diffs);

        if ($findings !== []) {
            $rules = implode(', ', array_unique(array_column($findings, 'rule')));
            $paths = implode(', ', array_unique(array_column($findings, 'path')));

            $this->dropMade($changeId);
            $stage->destroy();
            $this->db->execute(
                'UPDATE changes SET status = \'refused\', refused_reason = ?, decided_at = ? WHERE id = ?',
                ['Refused: the proposed change contained a secret (' . $rules . ').', $this->clock->now(), $changeId]
            );
            $this->logger->security('Diff refused: secret in proposed change', [
                'change' => $changeId,
                'rules' => $rules,
                'paths' => $paths,
            ]);
            $this->audit('agent', 'change.refused', (string) $changeId, 'secret in diff: ' . $rules, '');

            return [
                'files' => [],
                'refused' => 'This change was not shown because it contained something that looks '
                    . 'like a credential (' . $rules . ') in ' . $paths . '. Nothing has been applied.',
            ];
        }

        // The summary says what was left as it is, whether or not the agent did.
        $summary = $this->withLeftAlone($changeId, self::changeSummary($assistantText, $lastText));
        $items = self::changeItems(trim($lastText) !== '' ? $lastText : $assistantText);
        $itemsJson = $items === [] ? null : (json_encode($items, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null);

        $fingerprint = Differ::fingerprint($diffs);

        // php -l, JSON and XML, on the files as they would go live. A failure does not refuse
        // the proposal: the owner sees the line and can reject it or ask again. Approve refuses.
        $checks = array_merge($this->draftChecks($stage, $diffs, $starts), $this->seoStops($changeId, $diffs, $stage));
        $checksJson = json_encode($checks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';

        $before = $this->printOf($changeId);

        $this->db->transaction(function () use ($changeId, $diffs, $summary, $itemsJson, $fingerprint, $checksJson): void {
            $this->db->execute(
                'UPDATE changes SET summary = ?, items = ?, diff_fingerprint = ?, checks = ? WHERE id = ?',
                [$summary, $itemsJson, $fingerprint, $checksJson, $changeId]
            );
            // The summary holds it from now on. One transaction, so a failed save loses neither.
            $this->db->execute('DELETE FROM settings WHERE name = ?', ['left_alone_' . $changeId]);
            $this->db->execute('DELETE FROM change_files WHERE change_id = ?', [$changeId]);

            foreach ($diffs as $diff) {
                $this->db->execute(
                    'INSERT INTO change_files
                        (change_id, path, operation, before_sha, after_sha, lines_added, lines_removed)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        $changeId,
                        $diff->path,
                        $diff->operation,
                        $diff->beforeSha,
                        $diff->afterSha,
                        $diff->linesAdded,
                        $diff->linesRemoved,
                    ]
                );
            }
        });

        $this->takeOffTimerIfChanged($changeId, $before);
        $this->retireReplaced($changeId);
        $this->startProof($changeId, 'draft');
        $this->notify('change.waiting', 'A change is waiting for review: #' . $changeId . ' "' . $this->titleOf($changeId) . '".', ['change_id' => $changeId]);

        return [
            'files' => array_map(static fn (FileDiff $d): array => $d->toArray(), $diffs),
            'summary' => $summary,
            'checks' => $checks,
            'refused' => null,
            'refused_deletions' => count($rejected),
            'refused_placements' => count($placements['rejected']),
        ];
    }

    /**
     * Copy the attached files the agent asked for into the staging copy.
     *
     * The agent names them in `.wgl/attachments`. Each line is checked twice: Stage checks the
     * path (clean, not under `.wgl`, a path the adapter allows to be written), and here the
     * reference is checked against this conversation's own files. The reference must name a
     * picture or a PDF that is still on disk, and the path must end in the same extension the
     * file was kept with, so a picture cannot be placed as a script. A line that fails is
     * dropped and reported; nothing is staged for it.
     *
     * @return array{placed: list<string>, rejected: list<array{line: string, reason: string}>}
     * @throws UnsafeStageException when the list is not a plain file.
     */
    private function placeAttachments(int $changeId, Stage $stage): array
    {
        $requested = $stage->requestedPlacements();
        $rejected = $requested['rejected'];
        $placed = [];

        if ($requested['accepted'] === []) {
            return ['placed' => [], 'rejected' => $rejected];
        }

        $change = $this->db->selectOne('SELECT conversation_id FROM changes WHERE id = ?', [$changeId]);
        $conversationId = (int) ($change['conversation_id'] ?? 0);
        $files = $this->conversationFiles();

        foreach ($requested['accepted'] as $request) {
            $line = $request['ref'] . ' ' . $request['path'];
            $attachment = $files->byRef($conversationId, $request['ref']);

            if ($attachment === null) {
                $rejected[] = ['line' => $line, 'reason' => 'No such attached file in this conversation.'];
                continue;
            }

            if (!in_array($attachment['kind'], [FilePolicy::KIND_IMAGE, FilePolicy::KIND_PDF], true)) {
                $rejected[] = ['line' => $line, 'reason' => 'Only pictures and PDFs can be placed this way.'];
                continue;
            }

            $extension = strtolower(pathinfo($request['path'], PATHINFO_EXTENSION));

            if ($extension !== $attachment['ext'] && !($attachment['ext'] === 'jpg' && $extension === 'jpeg')) {
                $rejected[] = ['line' => $line, 'reason' => 'The path must end in .' . $attachment['ext'] . '.'];
                continue;
            }

            $verdict = $stage->place($request['path'], $attachment['path']);

            if (!$verdict->allowed) {
                $rejected[] = ['line' => $line, 'reason' => $verdict->reason];
                continue;
            }

            $placed[] = $request['path'];
        }

        return ['placed' => $placed, 'rejected' => $rejected];
    }

    /**
     * Whether this is a demo that plays recorded answers now: `agent.recorded` is true in the
     * server's own config file (`wgl demo --recorded` writes it, nothing else does), and there is
     * no Claude sign-in of any kind. With one, the AI answers, or its own problem is said.
     */
    private function playsRecordings(): bool
    {
        return $this->config->get('agent.recorded', false) === true
            && !ClaudeCheck::signedIn($this->config->requireString('agent.claude_home'), $this->tokenFile());
    }

    /**
     * What the drawer is told about the sign-in, with whether recorded answers are played.
     *
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    private function withRecordings(array $status): array
    {
        return $status + ['recorded' => $this->playsRecordings() ? 1 : 0];
    }

    /**
     * Refuse a request that has no recorded answer. One has: a step of the Search job, in the list
     * as the server stored it (the job's own instructions, the step's own words), asked for with
     * nothing added. What a person typed or attached, another list about the same pages, or a
     * change to a plan or a draft, is never answered with a recording.
     *
     * @param array<string, mixed> $payload
     */
    private function refuseUnrecorded(int $conversationId, array $payload, string $phase, string $prompt): void
    {
        $none = new UserFacingException('This demo has no AI signed in, and its recordings do not cover that. Sign in the AI to ask.');
        $answers = RecordedAnswers::ofTheDemo();
        $step = $this->db->selectOne(
            'SELECT s.id, s.job_id, s.position, s.title, s.page, s.after_position, j.request FROM job_steps s JOIN jobs j ON j.id = s.job_id
             WHERE s.id = ? AND s.job_id = (SELECT MAX(id) FROM jobs WHERE conversation_id = ?)',
            [(int) ($payload['step_id'] ?? 0), $conversationId]
        );

        if (
            $step === null || $prompt !== 'Step ' . $step['position'] . ': ' . $step['title']
            || !empty($payload['revise_of']) || !empty($payload['attachments'])
            || !$answers->has((string) $step['page'], $phase) || !$answers->isOfJob((string) $step['request'])
        ) {
            throw $none;
        }

        if ($step['title'] !== $answers->stepWords((string) $step['page'])) {
            throw $answers->isOtherHeading((string) $step['page'], (string) $step['title'])
                ? new UserFacingException('The page had another main heading when this answer was recorded. Undo that change and ask again.')
                : $none;
        }

        // A page's answer writes a description into the place an earlier step makes, in this list or
        // in one before it. Without that step on the site the description would show nowhere, and the
        // answer would not be true.
        $needs = $this->db->selectOne('SELECT * FROM job_steps WHERE job_id = ? AND position = ?', [(int) $step['job_id'], (int) $step['after_position']]);

        if ($needs !== null && $this->stepNow($needs)[0] !== 'live') {
            throw new UserFacingException('This answer was recorded with step ' . $needs['position'] . ' on the site. Publish step ' . $needs['position'] . ' first.');
        }

        if ($step['page'] !== '') {
            $places = $this->db->select("SELECT * FROM job_steps WHERE page = '' AND title = ? AND change_id IS NOT NULL", [(string) $answers->stepWords('')]);

            if (array_filter($places, fn (array $place): bool => $this->stepNow($place)[0] === 'live') === []) {
                throw new UserFacingException('This answer was recorded with a place for search descriptions on the site. Publish step 1 first.');
            }
        }

        // An edit follows its own plan: one an AI made before it was signed out is not a recording's.
        // And it makes that plan whole: a part left out or put in would be answered with the same patch.
        if ($phase === Sandbox::PHASE_EDIT) {
            $plan = $this->db->selectOne("SELECT recorded, status FROM turns WHERE step_id = ? AND phase = 'plan' ORDER BY id DESC LIMIT 1", [(int) $step['id']]);

            if ($plan === null || (int) $plan['recorded'] !== 1 || $plan['status'] !== 'complete') {
                throw $none;
            }

            if (!$answers->isPlan((string) $step['page'], (string) ($payload['plan'] ?? ''), (string) ($payload['title'] ?? ''), is_array($payload['files'] ?? null) ? $payload['files'] : [])) {
                throw new UserFacingException('This demo has no AI signed in. A recorded answer is made as it was planned, with nothing changed or left out.');
            }
        }
    }

    /**
     * Answer a turn that turnStart() marked from the recordings, in the place of the AI.
     *
     * @return array<string, mixed> What TurnRunner::run() returns.
     */
    private function playRecorded(int $turnId, string $phase, ?int $changeId, StreamLog $log): array
    {
        $step = $this->db->selectOne('SELECT s.page FROM turns t JOIN job_steps s ON s.id = t.step_id WHERE t.id = ?', [$turnId]);
        $answers = $this->config->get('agent.recorded', false) === true && $step !== null ? RecordedAnswers::ofTheDemo() : new RecordedAnswers('');

        return $answers->play((string) ($step['page'] ?? ''), $phase, $changeId === null ? null : $this->stageFor($changeId), $log, $this->clock);
    }

    /**
     * Copy a waiting change's working copy into a new one, so a revision starts from it.
     *
     * Every file is added to the new stage first, which runs the deny-list again, and only then
     * gets the earlier bytes. Requested deletions carry over too.
     *
     * @return list<string> Reasons for files that could not be carried over.
     */
    private static function carryOver(Stage $from, Stage $into): array
    {
        $refused = [];
        $have = array_flip($into->files());

        foreach ($from->files() as $relative) {
            if (!isset($have[$relative])) {
                $verdict = $into->add($relative);

                if (!$verdict->allowed) {
                    $refused[] = $verdict->reason;

                    continue;
                }
            }

            if (@file_put_contents($into->stagedPath($relative), $from->readStaged($relative)) === false) {
                $refused[] = 'Could not copy ' . $relative . ' from the earlier version.';
            }
        }

        foreach ($from->deletions() as $relative) {
            $into->markDeleted($relative);
        }

        return $refused;
    }

    /**
     * When a revision is ready for review, the version it replaces stops waiting. Left alone if
     * someone published or rejected it in the meantime.
     */
    private function retireReplaced(int $changeId): void
    {
        $row = $this->db->selectOne('SELECT replaces FROM changes WHERE id = ?', [$changeId]);
        $old = (int) ($row['replaces'] ?? 0);

        if ($old <= 0 || $this->db->selectOne("SELECT id FROM changes WHERE id = ? AND status = 'proposed'", [$old]) === null) {
            return;
        }

        $stage = $this->stageFor($old);

        // Keep what the old version would have done, so the new one can be compared with it.
        try {
            $snapshot = self::diffSnapshot($this->diffsFor($old, $stage));
        } catch (\Throwable) {
            $snapshot = null;
        }

        // The step of a larger job it was for goes on with the new version, which nobody has kept yet.
        $this->db->execute('UPDATE job_steps SET change_id = ?, kept = 0 WHERE change_id = ?', [$changeId, $old]);
        $this->db->execute('UPDATE plan_items SET change_id = ? WHERE change_id = ?', [$changeId, $old]);
        $this->db->execute('UPDATE change_under SET under_id = ? WHERE under_id = ? AND change_id <> ?', [$changeId, $old, $changeId]);
        // The new version has drafts of its own; pictures it kept go on with it.
        $this->db->execute('UPDATE change_media SET change_id = ? WHERE change_id = ?', [$changeId, $old]);
        $this->dropMade($old);
        $stage->destroy();
        $this->preview($stage)->discard($old);
        $this->db->execute(
            'UPDATE changes SET status = \'rejected\', refused_reason = ?, decided_at = ?, diff_snapshot = ? WHERE id = ?',
            ['Replaced by a newer version of the change.', $this->clock->now(), $snapshot, $old]
        );
        $this->audit('agent', 'change.replaced', (string) $old, 'by change ' . $changeId, '');
    }
}
