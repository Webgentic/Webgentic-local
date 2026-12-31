<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\ConflictException;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\UnsafeStageException;

/**
 * When a change goes live or comes down, and who decides it.
 *
 *  - Publish later and undo later: a time on a change that the daemon's timer acts on, as the
 *    person who set it, through the same changeApprove() and changeRevert() a press uses, so
 *    every check still runs. A failed attempt clears the time and keeps the reason, and the
 *    person is told; the timer never tries again by itself, because a check that failed once
 *    (publishing paused, a file edited since) needs a person to look.
 *  - Try it live: publish now with an undo time set; Keep it clears the time.
 *  - Undo back to here: this change and every change published after it, newest first.
 *  - Hand to the owner: the person who asked lets the owner publish or reject it.
 *
 * Part of Handler; it uses the handler's database, clock and decision methods.
 */
trait ScheduleTools
{
    /** The longest a publish or an undo can be put off. */
    public const SCHEDULE_MAX_SECONDS = 366 * 86400;

    /** "Try it live" lengths a person can choose, in seconds. */
    public const TRIAL_CHOICES = [900, 3600, 86400];

    /**
     * Set or clear a time on a change: when to publish it (a waiting change) or when to undo it
     * (a published one). `at` is a Unix time, or null to clear it. Clearing the undo time of a
     * change being tried live keeps it for good.
     *
     * @param array<string, mixed> $payload change_id, what ('publish'|'undo'), at, files, confirm_large, yes
     * @return array<string, mixed>
     */
    private function changeSchedule(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $what = ($payload['what'] ?? '') === 'undo' ? 'undo' : 'publish';
        $at = $payload['at'] ?? null;
        $now = $this->clock->now();
        $userId = (int) ($payload['user_id'] ?? 0);

        if ($at !== null && !is_int($at)) {
            throw new UserFacingException('Choose a date and time.');
        }

        if ($at !== null && $at < $now + 60) {
            throw new UserFacingException('Choose a time at least a minute from now.');
        }

        if ($at !== null && $at > $now + self::SCHEDULE_MAX_SECONDS) {
            throw new UserFacingException('Choose a time within a year.');
        }

        if ($what === 'publish') {
            if ($change['status'] !== 'proposed') {
                throw new UserFacingException('Only a change waiting for review can be published later.');
            }

            $files = $payload['files'] ?? [];

            // No list means every file, so a list that cannot be read is not taken for none.
            if (!is_array($files) || $files !== array_values(array_filter($files, 'is_string'))) {
                throw new UserFacingException('The list of files could not be read. Choose them again.');
            }

            if ($at !== null && !self::saidYes($payload)) {
                $this->refuseAnotherDraft($change, $payload['print'] ?? null);
            }

            // Asked now: at that time nobody is there to say yes.
            $yes = $at === null ? [] : $this->scheduleYes($changeId, $files, $payload['yes'] ?? null, $payload['print'] ?? null);

            if ($at !== null) {
                $this->refuseAnotherDraft($change, $payload['print'] ?? null);
            }

            $this->db->execute(
                'UPDATE changes SET publish_at = ?, scheduled_by = ?, schedule_files = ?, schedule_confirm_large = ?, schedule_yes = ?,
                     schedule_error = NULL WHERE id = ?',
                [
                    $at,
                    $at === null ? null : $userId,
                    $at === null || $files === [] ? null : json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ($payload['confirm_large'] ?? false) === true ? 1 : 0,
                    // The draft the time was given to, whether or not it asked for a yes.
                    $at === null ? null : json_encode(['print' => (string) $payload['print'], 'yes' => $yes]),
                    $changeId,
                ]
            );
        } else {
            if ($change['status'] !== 'applied') {
                throw new UserFacingException('Only a published change can be undone later.');
            }

            if ($this->isUndoRow($changeId)) {
                throw new UserFacingException('This is an Undo. Use Publish again instead.');
            }

            $this->db->execute(
                'UPDATE changes SET undo_at = ?, scheduled_by = ?, schedule_error = NULL, trial = CASE WHEN ? IS NULL THEN 0 ELSE trial END
                 WHERE id = ?',
                [$at, $at === null ? null : $userId, $at, $changeId]
            );
        }

        $this->audit(
            'user:' . $userId,
            $at === null ? 'change.unscheduled' : 'change.scheduled',
            (string) $changeId,
            $what . ($at === null ? ' cleared' : ' at ' . gmdate('Y-m-d H:i', $at) . ' UTC'),
            (string) ($payload['ip'] ?? '')
        );

        return $this->scheduleOf($changeId);
    }

    /**
     * What the person said yes to, of what this draft asks. Refused while it asks more than that.
     *
     * @param list<string> $files the files they chose, [] for all
     * @return list<string>
     */
    private function scheduleYes(int $changeId, array $files, mixed $yes, mixed $print): array
    {
        $stage = $this->stageFor($changeId);

        try {
            $diffs = $this->diffsFor($changeId, $stage);
        } catch (UnsafeStageException) {
            throw new UserFacingException('This change cannot be published: its working copy holds something that is not an ordinary file.');
        }

        return $this->refuseWithoutYes($changeId, $files === [] ? $diffs : array_values(array_filter($diffs, static fn (FileDiff $d): bool => in_array($d->path, $files, true))), $stage, $yes, $print);
    }

    /**
     * What is set on a change: its publish or undo time, whether it is being tried live, and why
     * the last timed attempt did not run.
     *
     * @return array<string, mixed>
     */
    private function scheduleOf(int $changeId): array
    {
        $row = $this->db->selectOne(
            'SELECT publish_at, undo_at, trial, schedule_error, handed_to, handed_at FROM changes WHERE id = ?',
            [$changeId]
        ) ?? [];

        return [
            'change_id' => $changeId,
            'publish_at' => isset($row['publish_at']) ? (int) $row['publish_at'] : null,
            'undo_at' => isset($row['undo_at']) ? (int) $row['undo_at'] : null,
            'trial' => (int) ($row['trial'] ?? 0) === 1,
            'schedule_error' => isset($row['schedule_error']) ? (string) $row['schedule_error'] : null,
            'handed_to' => isset($row['handed_to']) ? (int) $row['handed_to'] : null,
            'handed_at' => isset($row['handed_at']) ? (int) $row['handed_at'] : null,
        ];
    }

    /** An Undo is itself a published change: the one whose reverted_by points at it. */
    private function isUndoRow(int $changeId): bool
    {
        return count(self::undoChain($this->db, $changeId)) % 2 === 0;
    }

    /**
     * A row of History, what it undid, what that undid, and so on back to the first publish. An
     * odd number of rows makes it a publish, an even one an Undo: "Publish again" is the Undo
     * of an Undo, so it is a publish.
     *
     * @return list<array<string, mixed>> id and decided_at, the newest first
     */
    public static function undoChain(\Webgentic\Local\Storage\Database $db, int $changeId): array
    {
        $chain = [];
        $row = $db->selectOne('SELECT id, decided_at FROM changes WHERE id = ?', [$changeId]);

        while ($row !== null && !isset($chain[(int) $row['id']])) {
            $chain[(int) $row['id']] = $row;
            $row = $db->selectOne('SELECT id, decided_at FROM changes WHERE reverted_by = ? ORDER BY id LIMIT 1', [(int) $row['id']]);
        }

        return array_values($chain);
    }

    /**
     * After a publish with "try it live": the change comes down by itself at the chosen time
     * unless the person keeps it.
     */
    private function startTrial(int $changeId, int $userId, int $seconds): ?int
    {
        if (!in_array($seconds, self::TRIAL_CHOICES, true)) {
            return null;
        }

        $at = $this->clock->now() + $seconds;
        $this->db->execute(
            'UPDATE changes SET undo_at = ?, trial = 1, scheduled_by = ?, schedule_error = NULL WHERE id = ?',
            [$at, $userId, $changeId]
        );

        return $at;
    }

    /**
     * The timer's work: publish and undo what is due. Each change is taken off the timer before
     * it is tried, so a crash in the middle never tries it twice. One refused only because an edit
     * that runs now has the same file goes back on the timer, and is tried again the next time.
     *
     * @return array{published: list<int>, undone: list<int>, failed: list<int>}
     */
    public function runSchedules(): array
    {
        $now = $this->clock->now();
        $done = ['published' => [], 'undone' => [], 'failed' => []];

        $due = $this->db->select(
            "SELECT id, publish_at, scheduled_by, schedule_files, schedule_confirm_large, schedule_yes, title FROM changes
             WHERE status = 'proposed' AND publish_at IS NOT NULL AND publish_at <= ? ORDER BY publish_at, id LIMIT 20",
            [$now]
        );

        foreach ($due as $row) {
            $changeId = (int) $row['id'];

            // Only if the time is still the one read: it may have been taken off or moved since.
            if (!$this->claimTimer($changeId, 'publish_at', $row)) {
                continue;
            }

            $files = json_decode((string) ($row['schedule_files'] ?? '[]'), true);
            $yes = json_decode((string) ($row['schedule_yes'] ?? ''), true);

            try {
                $this->refuseGoneAccount((int) $row['scheduled_by']);

                if (!is_array($files)) {
                    throw new UserFacingException('The list of files to publish could not be read. Look at the draft again, then set the time.');
                }

                $this->changeApprove([
                    'change_id' => $changeId,
                    'user_id' => (int) $row['scheduled_by'],
                    'files' => $files,
                    'confirm_large' => (int) $row['schedule_confirm_large'] === 1,
                    // To the draft as it was then: one edited since is not published.
                    'yes' => $yes['yes'] ?? null,
                    'print' => $yes['print'] ?? null,
                    'ip' => 'timer',
                ]);
                $done['published'][] = $changeId;
            } catch (\Throwable $e) {
                if ($this->putBackOnTimer($changeId, 'publish_at', $row, $e)) {
                    continue;
                }

                $done['failed'][] = $changeId;
                $this->scheduleFailed($changeId, 'publish', $e);
            }
        }

        $due = $this->db->select(
            "SELECT id, undo_at, scheduled_by, title FROM changes
             WHERE status = 'applied' AND undo_at IS NOT NULL AND undo_at <= ? ORDER BY undo_at, id LIMIT 20",
            [$now]
        );

        foreach ($due as $row) {
            $changeId = (int) $row['id'];

            if (!$this->claimTimer($changeId, 'undo_at', $row)) {
                continue;
            }

            try {
                $this->refuseGoneAccount((int) $row['scheduled_by']);
                $this->changeRevert(['change_id' => $changeId, 'user_id' => (int) $row['scheduled_by'], 'ip' => 'timer']);
                $this->db->execute('UPDATE changes SET trial = 0 WHERE id = ?', [$changeId]);
                $done['undone'][] = $changeId;
            } catch (\Throwable $e) {
                if ($this->putBackOnTimer($changeId, 'undo_at', $row, $e)) {
                    continue;
                }

                $done['failed'][] = $changeId;
                $this->scheduleFailed($changeId, 'undo', $e);
            }
        }

        return $done;
    }

    /**
     * Take a change off the timer, if it is still on it as it was read. False means somebody
     * else decided meanwhile, so nothing is done.
     *
     * @param string $column publish_at or undo_at
     * @param array<string, mixed> $row
     */
    private function claimTimer(int $changeId, string $column, array $row): bool
    {
        return $this->db->execute(
            'UPDATE changes SET ' . $column . ' = NULL WHERE id = ? AND ' . $column . ' = ? AND scheduled_by IS ?',
            [$changeId, (int) $row[$column], $row['scheduled_by']]
        ) === 1;
    }

    /**
     * Give a change its time back when it was refused for a reason that passes by itself. Not
     * when the person who set it was signed out meanwhile, or a new time was set.
     *
     * @param string $column publish_at or undo_at
     * @param array<string, mixed> $row
     */
    private function putBackOnTimer(int $changeId, string $column, array $row, \Throwable $e): bool
    {
        if (!$e instanceof UserFacingException || $e->getCode() !== UserFacingException::TRY_LATER) {
            return false;
        }

        $this->db->execute(
            'UPDATE changes SET ' . $column . ' = ? WHERE id = ? AND ' . $column . ' IS NULL AND scheduled_by IS ?',
            [(int) $row[$column], $changeId, $row['scheduled_by']]
        );

        return true;
    }

    private function scheduleFailed(int $changeId, string $what, \Throwable $e): void
    {
        $reason = $e instanceof UserFacingException
            ? $e->getMessage()
            : ($e instanceof ConflictException
                ? 'A file in it was edited since: ' . implode(', ', array_slice($e->paths, 0, 3)) . '.'
                : 'Something went wrong. The log on the server says what.');
        $partWay = $e instanceof UserFacingException && $e->getCode() === UserFacingException::PART_WAY;
        $words = 'The timed ' . $what . ' did not ' . ($partWay ? 'finish. ' : 'run. ') . $reason;
        $this->db->execute('UPDATE changes SET schedule_error = ? WHERE id = ?', [mb_substr($words, 0, 500), $changeId]);
        $this->audit('timer', 'change.schedule_failed', (string) $changeId, mb_substr($words, 0, 200), 'timer');
        $this->logger->warn('A timed ' . $what . ' did not run', ['change' => $changeId, 'reason' => $reason, 'error' => $e->getMessage()]);
        $this->notify('schedule.failed', 'Change #' . $changeId . ' "' . $this->titleOf($changeId) . '": ' . $words, ['change_id' => $changeId]);
    }

    /**
     * A time is given to the draft as it was read. When the draft becomes another one the time
     * comes off at once, so nobody waits for a publish that would be refused.
     *
     * @param string $before the draft's print before it was changed
     */
    private function takeOffTimerIfChanged(int $changeId, string $before): void
    {
        if ($this->printOf($changeId) === $before) {
            return;
        }

        if ($this->db->execute('UPDATE changes SET publish_at = NULL WHERE id = ? AND publish_at IS NOT NULL', [$changeId]) === 0) {
            return;
        }

        $this->scheduleFailed($changeId, 'publish', new UserFacingException(
            'The draft was changed after the time was set. Look at it again, then set the time.'
        ));
    }

    /**
     * A timer acts as the person who set it. Without that account nobody stands behind it, and
     * the decision could not be recorded after the site had already changed.
     *
     * @throws UserFacingException
     */
    private function refuseGoneAccount(int $userId): void
    {
        if ($this->users->findById($userId) === null) {
            throw new UserFacingException('The account that set the time has been removed, so the website was left as it is.');
        }
    }

    private function titleOf(int $changeId): string
    {
        $row = $this->db->selectOne('SELECT title, summary FROM changes WHERE id = ?', [$changeId]);

        $title = trim((string) ($row['title'] ?? ''));

        return $title !== '' ? $title : mb_substr(trim((string) ($row['summary'] ?? '')), 0, 80);
    }

    /**
     * Undo a change and every change published after it, newest first. It stops, and says why,
     * at a change it may not undo (someone else's), at an Undo of an older change (going back
     * past that would publish the older change again), or at the first undo that fails.
     *
     * With `together`, the numbers of changes published together, it undoes exactly those or
     * nothing: the plan is made here as always, and is refused when it is not that list. Sending
     * the key at all asks for this, so an empty list is refused: ignoring it would undo
     * everything since. The answer repeats the list, so the interface knows it was read.
     *
     * @param array<string, mixed> $payload change_id, dry_run, together (list of change ids)
     */
    private function changeUndoSince(array $payload): array
    {
        if (!array_key_exists('together', $payload)) {
            return $this->undoSinceOne($payload);
        }

        $together = self::publishedTogether($payload['together'], (int) ($payload['change_id'] ?? 0));
        $first = null;

        foreach ($together as $id) {
            $change = $this->ownedChange(['change_id' => $id] + $payload);

            if ($change['status'] !== 'applied') {
                throw new UserFacingException('Nothing was undone: “' . $this->titleOf($id) . '” is not on the site any more. Undo the others one at a time in History.');
            }

            $at = [(int) ($change['decided_at'] ?? $change['created_at']), $id];
            $first = $first === null ? $at : min($first, $at);
        }

        $answer = $this->undoPublishedAfter($first[0], $first[1], $payload, $together);

        return $answer['stopped_at'] === null ? $answer + ['together' => $together] : $answer;
    }

    /**
     * The numbers of `together`: two or more different changes, the one in the address among them.
     *
     * @return non-empty-list<int>
     */
    private static function publishedTogether(mixed $ids, int $changeId): array
    {
        $sound = is_array($ids) && array_is_list($ids) && count($ids) >= 2 && count($ids) <= 200
            && array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id < 1) === []
            && count(array_unique($ids)) === count($ids) && in_array($changeId, $ids, true);

        if (!$sound) {
            throw new UserFacingException('Nothing was undone: it was not clear which changes were published together. Undo them one at a time in History.');
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function undoSinceOne(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];

        if ($change['status'] !== 'applied' || $this->isUndoRow($changeId)) {
            throw new UserFacingException('Choose a published change to go back to.');
        }

        $since = (int) ($change['decided_at'] ?? $change['created_at']);

        return $this->undoPublishedAfter($since, $changeId, $payload);
    }

    /**
     * Whether a change is on the site now, and whether it was at a moment (see undoPublishedAfter).
     *
     * @return array{0: bool, 1: bool}
     */
    private function onSince(int $changeId, int $since, int $fromId): array
    {
        $chain = self::undoChain($this->db, $changeId);

        // The newest of its rows from before the moment says.
        foreach ($chain as $back => $step) {
            $at = (int) $step['decided_at'];

            if ($at < $since || ($at === $since && (int) $step['id'] < $fromId)) {
                return [count($chain) % 2 === 1, (count($chain) - $back) % 2 === 1];
            }
        }

        return [count($chain) % 2 === 1, false];
    }

    /**
     * The shared part of going back: everything published after a moment, undone newest first.
     * A change at exactly $since counts only when its id is $fromId or higher, so a restore
     * point (which has no change of its own) passes PHP_INT_MAX and takes nothing from that
     * very second.
     *
     * @param array<string, mixed> $payload user_id, dry_run, ip
     * @param list<int>|null $only when given, the plan must be exactly these changes: it is checked
     *                             on the plan that is then carried out, not on an earlier one
     * @return array<string, mixed>
     */
    private function undoPublishedAfter(int $since, int $fromId, array $payload, ?array $only = null): array
    {
        $later = $this->db->select(
            "SELECT c.id, c.title, c.summary, c.decided_at, v.user_id AS asked_by, c.handed_to
             FROM changes c JOIN conversations v ON v.id = c.conversation_id
             WHERE c.status = 'applied' AND (c.decided_at > ? OR (c.decided_at = ? AND c.id >= ?))
             ORDER BY c.decided_at DESC, c.id DESC",
            [$since, $since, $fromId]
        );

        $userId = (int) ($payload['user_id'] ?? 0);
        $plan = [];

        foreach ($later as $row) {
            $id = (int) $row['id'];
            [$on, $wasOn] = $this->onSince($id, $since, $fromId);

            // Published and undone since, or undone and published again: it is as it was then.
            if ($on === $wasOn) {
                continue;
            }

            // An Undo of something older: going back would publish that again.
            if (!$on) {
                return [
                    'undone' => [],
                    'planned' => array_column($plan, 'id'),
                    'stopped_at' => $id,
                    'reason' => 'Change #' . $id . ' undid an older change. Going back past it would publish that change again, so go back one change at a time from there.',
                ];
            }

            if ((int) $row['asked_by'] !== $userId && (int) ($row['handed_to'] ?? 0) !== $userId) {
                return [
                    'undone' => [],
                    'planned' => array_column($plan, 'id'),
                    'stopped_at' => $id,
                    'reason' => 'Change #' . $id . ' is someone else\'s, and only they can undo it. Nothing was undone.',
                ];
            }

            $plan[] = ['id' => $id];
        }

        $planned = array_column($plan, 'id');

        if ($only !== null && ($other = [...array_diff($planned, $only), ...array_diff($only, $planned)]) !== []) {
            throw new UserFacingException('Nothing was undone: “' . $this->titleOf($other[0]) . '” '
                . (in_array($other[0], $planned, true) ? 'was published since the first of them, and would be undone too.' : 'is not on the site as it was published.')
                . ' Undo them one at a time in History.');
        }

        if ($only !== null) {
            $plan = $this->lastPublishedFirst($planned);
        }

        if (($payload['dry_run'] ?? false) === true) {
            return ['undone' => [], 'planned' => array_column($plan, 'id'), 'stopped_at' => null, 'reason' => ''];
        }

        $undone = [];
        // The cache commands of the last undo, which clear what the ones before it left.
        $commands = [];

        foreach ($plan as $item) {
            try {
                $commands = $this->changeRevert(['change_id' => $item['id'], 'user_id' => $userId, 'ip' => (string) ($payload['ip'] ?? '')])['platform_commands'];
                $undone[] = $item['id'];
            } catch (\Throwable $e) {
                $why = $e instanceof ConflictException
                    ? 'a file in it was edited since (' . implode(', ', array_slice($e->paths, 0, 3)) . ')'
                    : ($e instanceof UserFacingException ? $e->getMessage() : 'something went wrong, and the log on the server says what');

                if (!$e instanceof UserFacingException) {
                    $this->logger->error('An undo stopped', ['change' => $item['id'], 'error' => $e->getMessage()]);
                }

                return [
                    'undone' => $undone,
                    'planned' => array_column($plan, 'id'),
                    'stopped_at' => $item['id'],
                    'reason' => 'Stopped at change #' . $item['id'] . ': ' . rtrim($why, '.') . '. '
                        . ($undone === [] ? ($e->getCode() === UserFacingException::PART_WAY ? 'No other change was undone.' : 'Nothing was undone.') : count($undone) . ' newer ' . (count($undone) === 1 ? 'change was' : 'changes were') . ' undone first.'),
                    'platform_commands' => $commands,
                ];
            }
        }

        return ['undone' => $undone, 'planned' => array_column($plan, 'id'), 'stopped_at' => null, 'reason' => '', 'platform_commands' => $commands];
    }

    /**
     * These changes as a plan, the one published last first. The time of a publish is kept in whole
     * seconds and a number says when a draft was made, so neither gives the order of changes
     * published together. The log does: each publish writes its line there as it happens.
     *
     * @param list<int> $ids
     * @return list<array{id: int}>
     */
    private function lastPublishedFirst(array $ids): array
    {
        $lines = $this->db->select(
            "SELECT subject, MAX(id) AS line FROM audit WHERE action = 'change.applied'
             AND subject IN (" . implode(', ', array_fill(0, count($ids), '?')) . ') GROUP BY subject ORDER BY line DESC',
            array_map('strval', $ids)
        );

        if (count($lines) !== count($ids)) {
            throw new UserFacingException('Nothing was undone: the order these changes were published in is not known. Undo them one at a time in History.');
        }

        return array_map(static fn (array $row): array => ['id' => (int) $row['subject']], $lines);
    }

    /**
     * Hand a waiting change to the install's owner to publish, or take it back. The person who
     * asked keeps it too. Handing it over is what lets the owner open it at all.
     *
     * @param array<string, mixed> $payload change_id, back (bool)
     * @return array<string, mixed>
     */
    private function changeHandOver(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $userId = (int) ($payload['user_id'] ?? 0);

        if ($change['status'] !== 'proposed') {
            throw new UserFacingException('Only a change waiting for review can be handed over.');
        }

        if (($payload['back'] ?? false) === true) {
            $this->db->execute('UPDATE changes SET handed_to = NULL, handed_at = NULL WHERE id = ?', [$changeId]);
            $this->audit('user:' . $userId, 'change.taken_back', (string) $changeId, '', (string) ($payload['ip'] ?? ''));

            return $this->scheduleOf($changeId);
        }

        $owner = $this->db->selectOne('SELECT id, display_name, email FROM users WHERE is_owner = 1 ORDER BY id LIMIT 1');

        if ($owner === null) {
            throw new UserFacingException('This install has no owner to hand it to.');
        }

        if ((int) $owner['id'] === $userId) {
            throw new UserFacingException('You are the owner: publish it yourself.');
        }

        $this->db->execute('UPDATE changes SET handed_to = ?, handed_at = ? WHERE id = ?', [(int) $owner['id'], $this->clock->now(), $changeId]);
        $this->audit('user:' . $userId, 'change.handed_over', (string) $changeId, 'to user ' . (int) $owner['id'], (string) ($payload['ip'] ?? ''));

        $asker = $this->users->findById($userId);
        $this->notify(
            'change.waiting',
            ($asker === null ? 'Someone' : (string) ($asker['display_name'] ?: $asker['email'])) . ' handed you change #' . $changeId
                . ' "' . $this->titleOf($changeId) . '" to publish.',
            ['change_id' => $changeId, 'handed' => true]
        );

        return $this->scheduleOf($changeId) + ['owner' => (string) ($owner['display_name'] ?: $owner['email'])];
    }
}
