<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\CodeAdvice;
use Webgentic\Local\Change\ConflictException;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Change\UnsafeStageException;

/**
 * Publishing and discarding a change, and every reason to refuse it.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait PublishTools
{
    /**
     * Approve a proposed change. This is the only way a change reaches the live website.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function changeApprove(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];

        if ($change['status'] !== 'proposed') {
            throw new UserFacingException('That change has already been ' . $change['status'] . '.');
        }

        // A yes to an older draft is answered further down, which can say what is open again.
        if (!self::saidYes($payload)) {
            $this->refuseAnotherDraft($change, $payload['print'] ?? null);
        }

        $this->refuseIfPaused();
        $this->refuseAboveWaiting($changeId);
        $this->refuseWithoutChecks($changeId);

        $stage = $this->stageFor($changeId);

        try {
            $diffs = $this->diffsFor($changeId, $stage);
        } catch (UnsafeStageException) {
            throw new UserFacingException('This change cannot be applied: its working copy holds something that is not an ordinary file.');
        }

        if ($diffs === []) {
            throw new UserFacingException('There is nothing left to apply: the files already match.');
        }

        // Apply exactly what was reviewed.
        if (!self::isAsReviewed($change, $diffs)) {
            throw new UserFacingException('This change is different from the one that was reviewed, so it was not applied. Discard it and ask again, so that the new draft starts from your site as it is now.');
        }

        // The reviewer may publish some of the files and leave the rest out. Only paths that are
        // in the reviewed change count; the checks below run on exactly the chosen files.
        $chosen = is_array($payload['files'] ?? null)
            ? array_values(array_filter($payload['files'], 'is_string'))
            : [];
        $skipped = [];

        if ($chosen !== []) {
            $keep = [];

            foreach ($diffs as $diff) {
                if (in_array($diff->path, $chosen, true)) {
                    $keep[] = $diff;
                } else {
                    $skipped[] = $diff->path;
                }
            }

            if ($keep === []) {
                throw new UserFacingException('Choose at least one file to publish.');
            }

            $diffs = $keep;
        }

        // Scan again, this time the content that is about to go live.
        $findings = $this->secretScanner()->scanDiffs($diffs);

        if ($findings !== []) {
            throw new UserFacingException('This change contains something that looks like a credential, so it was not applied.');
        }

        // A line left for the owner to fill in never goes live as it stands.
        $this->refuseBlanks($changeId, $diffs, $stage);

        // Page content goes to the CMS; files go through the applier. Checks read the files.
        $contentPaths = array_values(array_map(
            static fn (FileDiff $d): string => $d->path,
            array_filter($diffs, static fn (FileDiff $d): bool => self::isContentPath($d->path))
        ));
        $allDiffs = $diffs;
        $diffs = self::fileDiffs($diffs);

        // A file that does not parse would take the page down, and one the security rules refuse
        // would open the site to a visitor, so neither goes live. PHP nobody could check waits.
        $checks = $this->codeChecks($stage, $diffs);
        $failures = SyntaxCheck::failures($checks);

        foreach ($checks as $check) {
            if ($check['kind'] === 'php' && $check['status'] === SyntaxCheck::SKIPPED) {
                $failures[] = $check['path'] . ': ' . $check['message'];
            }
        }

        if ($failures !== []) {
            throw new UserFacingException(
                'Not published: ' . (count($failures) === 1 ? 'a file does' : count($failures) . ' files do')
                . ' not pass the check before Publish. ' . implode(' ', array_slice($failures, 0, 3))
                . ' Discard it and ask again, saying what the check found.'
            );
        }

        // A large change is published only when the reviewer has said they read all of it. The
        // button asks; this is the check that counts, on exactly the files being published.
        $sizes = CodeAdvice::size($allDiffs, $this->liveLines($stage));

        if ($sizes !== [] && ($payload['confirm_large'] ?? false) !== true) {
            throw new UserFacingException('This is a large change, so it was not published yet. Tick "I have read all of this change", then press Publish again.');
        }

        // One press for a whole plan never says yes to taking a file, or most of one, away.
        foreach (($payload['by_press'] ?? false) === true ? $sizes : [] as $size) {
            if (preg_match('/^(?:Deletes|Removes) /', $size['message']) === 1) {
                throw new UserFacingException('Not published yet: ' . $size['path'] . ': ' . $size['message'] . ' Open the draft, read it there, then press Publish.');
            }
        }

        // Changes to facts, or to what search engines and incoming links rely on, need their own yes.
        $yes = $this->refuseWithoutYes($changeId, $allDiffs, $stage, $payload['yes'] ?? null, $payload['print'] ?? null);
        // The newer draft may ask nothing, and the yes was still given to another one.
        $this->refuseAnotherDraft($change, $payload['print'] ?? null);

        // Each live file must still match what the reviewer saw. Otherwise applying the change
        // would overwrite someone else's edit.
        $expected = [];

        foreach ($this->db->select('SELECT path, before_sha FROM change_files WHERE change_id = ?', [$changeId]) as $row) {
            $expected[(string) $row['path']] = $row['before_sha'] === null ? null : (string) $row['before_sha'];
        }

        $applier = new Applier($stage, $this->denyList(), $this->git, $this->adapter);
        $user = $this->users->findById((int) ($payload['user_id'] ?? 0));
        $actor = $user === null ? 'unknown' : (string) $user['email'];

        // The title is the commit's first line, so `git log --oneline` reads like History.
        $summary = (string) $change['summary'];
        $title = (string) ($change['title'] ?? '');
        $message = ($title !== '' ? $title : ($summary !== '' ? mb_substr($summary, 0, 72) : 'Change approved in Webgentic Local'))
            . "\n\n" . $this->recordedLine($change['turn_id'] ?? null)
            . ($summary !== '' && $summary !== $title ? wordwrap($summary, 72) . "\n\n" : '')
            . 'Approved by ' . $actor . ' via Webgentic Local.';

        // The version made from this draft starts from its words, so that one is not in the way.
        $this->refuseWhileEdited(array_map(static fn (FileDiff $d): string => $d->path, $diffs), 'Publish', $changeId);

        // Page content first: it is the part that can meet an edit made in the CMS since, and
        // it is all or nothing. If the files then fail, the content is put back.
        $contentWritten = $contentPaths === [] ? 0 : $this->publishContent($changeId, $contentPaths);

        try {
            $result = $diffs === []
                ? ['commit' => null, 'parent' => null, 'written' => [], 'after' => $this->adapter->afterApply([])]
                : $applier->apply($diffs, $message, 'Webgentic Local', 'webgentic-local@localhost', $expected);
        } catch (\RuntimeException $e) {
            if ($contentWritten > 0) {
                $this->revertContent($changeId, false, $contentPaths);
            }

            if ($e instanceof ConflictException) {
                throw $e;
            }

            throw UserFacingException::from($e, $this->pathWords());
        }

        $this->db->transaction(function () use ($changeId, $result, $payload, $actor, $skipped, $yes): void {
            // History lists what went live, so the files left out are no longer part of it.
            foreach ($skipped as $path) {
                $this->db->execute('DELETE FROM change_files WHERE change_id = ? AND path = ?', [$changeId, $path]);
                $this->db->execute('DELETE FROM change_content WHERE change_id = ? AND path = ?', [$changeId, $path]);
            }

            $this->db->execute(
                'UPDATE changes SET status = \'applied\', commit_hash = ?, parent_commit = ?,
                     decided_at = ?, decided_by = ? WHERE id = ?',
                [
                    $result['commit'],
                    $result['parent'],
                    $this->clock->now(),
                    (int) ($payload['user_id'] ?? 0),
                    $changeId,
                ]
            );
            $this->audit(
                $actor,
                'change.applied',
                (string) $changeId,
                count($result['written']) . ' files' . ($skipped === [] ? '' : ' (' . count($skipped) . ' left out)')
                . ($result['commit'] === null ? ', page content only' : ', commit ' . substr((string) $result['commit'], 0, 12))
                . ($yes === [] ? '' : ', with a yes to: ' . implode(', ', $yes)),
                (string) ($payload['ip'] ?? '')
            );
        });

        $stage->destroy();
        $this->preview($stage)->discard($changeId);
        $this->db->execute('UPDATE changes SET publish_at = NULL, schedule_error = NULL WHERE id = ?', [$changeId]);
        // "Try it live": the change undoes itself at the chosen time unless the person keeps it.
        $trialUntil = is_int($payload['undo_after'] ?? null)
            ? $this->startTrial($changeId, (int) ($payload['user_id'] ?? 0), $payload['undo_after'])
            : null;
        // The site's files changed, so the map the AI is given is out of date.
        $this->putSetting('site_map_cache', '');
        $this->notify(
            'change.published',
            'Change #' . $changeId . ' "' . $this->titleOf($changeId) . '" was published'
                . (($payload['ip'] ?? '') === 'timer' ? ' at its set time' : ' by ' . $actor)
                . ($trialUntil !== null ? ', on trial until ' . gmdate('H:i', $trialUntil) . ' UTC' : '') . '.',
            ['change_id' => $changeId]
        );

        $commands = $this->runSiteCommands($result['after']);
        // After them: the live page is looked at once the site's cache is cleared.
        $this->startProof($changeId, 'live');

        return [
            'trial_until' => $trialUntil,
            'applied' => true,
            'commit' => $result['commit'],
            'files' => array_merge($result['written'], $contentPaths === [] ? [] : array_values(array_diff($contentPaths, $skipped))),
            'skipped' => $skipped,
            'platform_commands' => $commands,
            'drafts' => $this->draftsSaid($changeId, array_values(array_diff($contentPaths, $skipped))),
        ] + $this->madeSaid($changeId, false, array_values(array_diff($contentPaths, $skipped)));
    }

    /**
     * Refuse to publish words such as "[your opening hours]" that the draft adds. The text before
     * and after is compared whole, not by the diff shown, which can be cut short. A blank that is
     * on the site already holds nothing back.
     *
     * @param list<FileDiff> $diffs what is about to be published
     */
    private function refuseBlanks(int $changeId, array $diffs, Stage $stage): void
    {
        $content = [];

        foreach ($this->contentRowsOf($changeId) as $row) {
            $content[(string) $row['path']] = [(string) $row['before_value'], (string) $row['after_value']];
        }

        $count = static function (string $text): array {
            // Wider than what a draft may hold: a long or wrapped one is a blank all the same.
            preg_match_all('/\[your\s[^\[\]]{1,200}\]/i', $text, $found);

            return array_count_values($found[0]);
        };
        $new = [];

        foreach ($diffs as $diff) {
            [$before, $after] = self::isContentPath($diff->path)
                ? ($content[$diff->path] ?? ['', ''])
                : [(string) $stage->readLive($diff->path), (string) $stage->readStaged($diff->path)];
            $had = $count($before);

            foreach ($count($after) as $blank => $times) {
                if ($times > ($had[$blank] ?? 0)) {
                    $new[$blank] = true;
                }
            }
        }

        if ($new !== []) {
            throw new UserFacingException('Fill in ' . implode(' and ', array_slice(array_keys($new), 0, 3))
                . ' first: send it to me in a message, or ask me to take that line out, then publish. Nothing was published.');
        }
    }

    /**
     * What was done with the pages and posts a change made, in words: they are not "page content
     * put back". `made_paths` are theirs, so the screen does not count them a second time.
     *
     * @param list<string>|null $paths only these, or null for all
     * @return array{made_said: string, made_paths: list<string>}
     */
    private function madeSaid(int $changeId, bool $binned, ?array $paths = null): array
    {
        $count = [];
        $made = [];

        foreach ($this->db->select("SELECT ref, path, made, hold FROM change_content WHERE change_id = ? AND made <> '' ORDER BY id", [$changeId]) as $row) {
            if ($paths !== null && !in_array((string) $row['path'], $paths, true)) {
                continue;
            }

            $made[] = (string) $row['path'];

            if (!$binned || (((array) json_decode((string) $row['hold'], true))['gone'] ?? false)) {
                $draft = !$binned && in_array($row['made'], ['keep', 'unkeep'], true) ? 1 : 0;
                $type = explode('/', (string) $row['ref'])[0];
                $count[$draft][$type] = ($count[$draft][$type] ?? 0) + 1;
            }
        }

        $parts = [];
        $total = 0;

        foreach ($count as $draft => $types) {
            foreach ($types as $type => $n) {
                $total += $n;
                $parts[] = $binned
                    ? 'the ' . ($n === 1 ? 'new ' . $type : $n . ' new ' . $type . 's')
                    : ($n === 1 ? 'a new ' . $type : $n . ' new ' . $type . 's')
                        . ($draft === 1 ? ($n === 1 ? ' saved as a draft in ' : ' saved as drafts in ') . $this->adapter->label() : ' published');
            }
        }

        $said = $parts === [] ? '' : ucfirst(implode(' and ', $parts))
            . ($binned ? ($total === 1 ? ' is' : ' are') . ' in ' . $this->adapter->label() . "'s bin." : '.');

        return ['made_said' => $said, 'made_paths' => $made];
    }

    /**
     * What is said of a publish that left new pages or posts as drafts: no visitor sees those, so
     * "Published" alone would not be true of them. Null when it made none.
     *
     * @param list<string>|null $paths only these, or null for all
     * @return array{head: string, said: string, note: string, only: bool}|null only: nothing else was written
     */
    private function draftsSaid(int $changeId, ?array $paths = null): ?array
    {
        $types = [];
        $drafts = 0;
        // A file the site runs or shows was written too: the pages' own rows are not such a file.
        $only = array_filter($this->db->select('SELECT path FROM change_files WHERE change_id = ?', [$changeId]), static fn (array $file): bool => !self::isContentPath((string) $file['path'])) === [];

        foreach ($this->contentRowsOf($changeId) as $row) {
            if ($paths !== null && !in_array((string) $row['path'], $paths, true)) {
                continue;
            }

            if ($row['made'] !== 'keep') {
                $only = false;

                continue;
            }

            $drafts++;
            $types[explode('/', (string) $row['ref'])[0]] = true;
        }

        if ($drafts === 0) {
            return null;
        }

        $lists = array_intersect_key(['post' => 'Posts', 'page' => 'Pages'], $types);
        $where = count($lists) === count($types) ? ', under ' . implode(' and ', $lists) : ', with your other drafts';
        $them = $drafts === 1 ? 'it' : 'them';

        return [
            'head' => !$only ? 'Published' : ($drafts === 1 ? 'Saved as a draft' : 'Saved as drafts'),
            'said' => $this->madeSaid($changeId, false, $paths)['made_said'],
            'note' => 'Visitors cannot see ' . ($only ? $them : ($drafts === 1 ? 'the draft' : 'the drafts')) . '. You find ' . $them . ' in ' . $this->adapter->label() . $where . '.',
            'only' => $only,
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function changeReject(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];

        if ($change['status'] !== 'proposed') {
            throw new UserFacingException('That change has already been ' . $change['status'] . '.');
        }

        // The live site was never changed, so rejecting only deletes the staging copy, any
        // preview copy made from it, and the drafts and pictures made for it in the CMS.
        $this->dropMade($changeId);
        $stage = $this->stageFor($changeId);
        $stage->destroy();
        $this->preview($stage)->discard($changeId);

        $user = $this->users->findById((int) ($payload['user_id'] ?? 0));

        $this->db->execute(
            'UPDATE changes SET status = \'rejected\', decided_at = ?, decided_by = ?, publish_at = NULL WHERE id = ?',
            [$this->clock->now(), (int) ($payload['user_id'] ?? 0), $changeId]
        );
        $this->audit(
            $user === null ? 'unknown' : (string) $user['email'],
            'change.rejected',
            (string) $changeId,
            '',
            (string) ($payload['ip'] ?? '')
        );

        return ['rejected' => true];
    }

    /**
     * What each file of a change was made from, for the Undo to check its saved copy against.
     *
     * @param list<array<string, mixed>> $rows from fileRowsOf()
     * @return array<string, string> path => sha256
     */
    private static function beforeShas(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            if ($row['operation'] !== 'add' && $row['before_sha'] !== null && !self::isContentPath((string) $row['path'])) {
                $out[(string) $row['path']] = (string) $row['before_sha'];
            }
        }

        return $out;
    }

    /**
     * Whether everything a change covered can be put back: it recorded something, and it still has
     * the words of every page it lists. A file is kept by git; its own checks come later.
     *
     * @param list<string> $listed every path the change lists, files and page content
     * @param list<string> $content the paths of the page content it has a copy of
     */
    private static function keptWhole(array $listed, array $content): bool
    {
        return ($listed !== [] || $content !== [])
            && array_diff(array_filter($listed, self::isContentPath(...)), $content) === [];
    }

    /**
     * Whether a change would still do what its review showed. The fingerprint was taken when the
     * proposal was made and holds each file before and after, so a difference means that the staging
     * copy or a live file under it has changed since.
     *
     * @param array<string, mixed> $change The row, with its diff_fingerprint.
     * @param list<FileDiff> $diffs What it would do now, from diffsFor().
     */
    private static function isAsReviewed(array $change, array $diffs): bool
    {
        $reviewed = (string) ($change['diff_fingerprint'] ?? '');

        return $reviewed !== '' && hash_equals($reviewed, Differ::fingerprint($diffs));
    }

    /**
     * Publish is a yes to what was on the person's screen, so it names that draft by its print.
     * Without this, a draft edited after it was read goes live in the reader's name.
     *
     * @param array<string, mixed> $change The row, with its diff_fingerprint.
     * @param mixed                $print  The print of the draft the screen showed.
     * @throws UserFacingException
     */
    private function refuseAnotherDraft(array $change, mixed $print): void
    {
        if (!is_string($print) || !hash_equals((string) ($change['diff_fingerprint'] ?? ''), $print)) {
            throw new UserFacingException(
                'This draft was changed after you opened it. Look at it again, then publish.',
                UserFacingException::ANOTHER_DRAFT
            );
        }
    }

    /** @param array<string, mixed> $payload */
    private static function saidYes(array $payload): bool
    {
        return is_array($payload['yes'] ?? null) && $payload['yes'] !== [];
    }

    private function printOf(int $changeId): string
    {
        return (string) ($this->db->selectOne('SELECT diff_fingerprint FROM changes WHERE id = ?', [$changeId])['diff_fingerprint'] ?? '');
    }

    /**
     * Stop when a waiting draft would no longer do what its review showed. Whatever builds on it, or
     * takes its fingerprint again (a newer version, an edit by hand, a picture described again),
     * would make its old copies count as reviewed, and Publish would then take off what went live.
     *
     * @param array<string, mixed> $change The row, with its diff_fingerprint.
     * @throws UserFacingException
     */
    private function refuseOutOfDate(int $changeId, array $change): void
    {
        try {
            $diffs = $this->diffsFor($changeId, $this->stageFor($changeId));
        } catch (UnsafeStageException) {
            throw new UserFacingException('The working copy holds something that is not an ordinary file.');
        }

        if (!self::isAsReviewed($change, $diffs)) {
            throw new UserFacingException(
                'This draft was made before another change to the same file went live. Discard it and ask again, '
                . 'so that the new draft starts from your site as it is now.'
            );
        }
    }

    /** Refuse to publish while the owner has paused publishing, with the owner's reason. */
    private function refuseIfPaused(): void
    {
        if ($this->setting('publish_paused') !== '1') {
            return;
        }

        $reason = $this->setting('pause_reason');

        throw new UserFacingException(
            'Publishing is paused by the owner' . ($reason === '' ? '.' : ': ' . $reason . '.')
            . ' Nothing was changed on your site. The change stays here, ready for when publishing is back on.'
        );
    }

    /**
     * The working copies of the edits running now, each with the draft it is a newer version of.
     * An edit older than a request may take is one whose worker died, and is left out.
     *
     * @return list<array<string, mixed>> stage_dir, replaces
     */
    private function editsRunning(): array
    {
        $oldest = $this->clock->now() - $this->config->getInt('agent.turn_timeout_seconds', 3600) - 600;

        return $this->db->select(
            "SELECT c.stage_dir, c.replaces FROM changes c JOIN turns t ON t.id = c.turn_id
             WHERE t.phase = 'edit' AND t.status IN ('queued', 'running') AND t.started_at >= ? AND c.stage_dir <> ''",
            [$oldest]
        );
    }

    /**
     * Refuse to change a waiting draft while a newer version of it is being made. That version took
     * the draft's files as they were, so publishing it would take this edit off the site again.
     *
     * @throws UserFacingException
     */
    private function refuseWhileRevised(int $changeId): void
    {
        if (in_array($changeId, array_map('intval', array_column($this->editsRunning(), 'replaces')), true)) {
            throw new UserFacingException(
                'A newer version of this draft is being made. Wait for it or stop it, then change the version that is waiting.',
                UserFacingException::TRY_LATER
            );
        }
    }

    /**
     * Refuse to write a file that an edit running now has in its working copy. That copy was taken
     * before this write, and the edit is compared with the live file when it ends, so its draft
     * would quietly take this write out again. A copy taken after the write is the new file.
     *
     * @param list<string> $paths about to be written, relative to the application root
     * @param string $button what the person presses again
     * @param int $exceptVersionOf a draft whose newer version is not in the way
     */
    private function refuseWhileEdited(array $paths, string $button, int $exceptVersionOf = 0): void
    {
        foreach ($this->editsRunning() as $edit) {
            if ($exceptVersionOf > 0 && (int) $edit['replaces'] === $exceptVersionOf) {
                continue;
            }

            foreach ($paths as $path) {
                if (@lstat($edit['stage_dir'] . '/' . $path) !== false) {
                    throw new UserFacingException(
                        'A change that is being made now uses the same file. Wait for it to finish, then press ' . $button . ' again.',
                        UserFacingException::TRY_LATER
                    );
                }
            }
        }
    }
}
