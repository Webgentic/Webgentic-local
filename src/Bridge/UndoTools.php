<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\ConflictException;
use Webgentic\Local\Change\Reverter;
use Webgentic\Local\Change\Stage;

/**
 * Undo, publish again, and the receipt of what was done.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait UndoTools
{
    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function changeRevert(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];

        if ($change['status'] !== 'applied') {
            throw new UserFacingException('Only an applied change can be undone.');
        }

        // "Publish again" would show a picture that the Undo took out of the media library.
        if ($this->db->selectOne("SELECT 1 AS yes FROM change_media m JOIN changes c ON c.id = m.change_id WHERE c.reverted_by = ? AND m.kept = 'gone'", [$changeId]) !== null) {
            throw new UserFacingException('The picture this change added was taken out of the media library by Undo, so it cannot be published again. Attach the picture and ask again.');
        }

        $commit = (string) $change['commit_hash'];
        $rows = $this->fileRowsOf($changeId);
        $paths = array_values(array_filter(
            array_column($rows, 'path'),
            static fn (mixed $path): bool => !self::isContentPath((string) $path)
        ));

        if (!self::keptWhole(array_map('strval', array_column($rows, 'path')), array_keys($this->contentOf($changeId)))) {
            throw new UserFacingException(self::NOT_KEPT);
        }

        $this->refuseWhileEdited(array_map('strval', $paths), $this->isUndoRow($changeId) ? 'Publish' : 'Undo');
        $contentPut = 0;
        $putContent = function () use ($changeId, &$contentPut): void {
            $contentPut = $this->revertContent($changeId);
        };

        $reverter = new Reverter($this->git, $this->denyList(), $this->adapter);
        $user = $this->users->findById((int) ($payload['user_id'] ?? 0));
        $actor = $user === null ? 'unknown' : (string) $user['email'];

        $afterSha = [];

        foreach ($rows as $row) {
            $afterSha[(string) $row['path']] = $row['after_sha'] === null ? null : (string) $row['after_sha'];
        }

        // The Undo quotes the change's words, so a recorded answer is marked here too. The mark is
        // in the stored summary because an Undo has no turn to ask, and so "Publish again" keeps it.
        // The commit of a marked one starts with the title, as the commit of its publish did.
        $mark = $this->recordedLine($change['turn_id'] ?? null);
        $words = $mark . (string) $change['summary'];
        $title = (string) ($change['title'] ?? '');

        if ($commit === '') {
            // Page content only: there is no commit to undo.
            $putContent();
            $result = ['commit' => null, 'restored' => [], 'deleted' => [], 'after' => $this->adapter->afterApply([]), 'beside' => [], 'from' => null];
        } else {
            try {
                $result = $reverter->revert(
                    $commit,
                    $change['parent_commit'] === null ? null : (string) $change['parent_commit'],
                    array_map('strval', $paths),
                    ($mark !== '' && $title !== '' ? $title . "\n\n" : '') . $words,
                    'Webgentic Local',
                    'webgentic-local@localhost',
                    $afterSha,
                    self::beforeShas($rows),
                    // The page is written once every file has passed its checks, never before.
                    $putContent
                );
            } catch (\RuntimeException $e) {
                if ($contentPut > 0) {
                    try {
                        $this->publishContent($changeId);
                    } catch (\RuntimeException $left) {
                        $this->logger->error('Page content could not be put back after an undo stopped', [
                            'change' => $changeId, 'error' => $left->getMessage(), 'stopped' => $e->getMessage(),
                        ]);

                        throw new UserFacingException(
                            'This stopped part of the way. The words of the page were changed on the site, a file was not, '
                            . 'and the page could not be set back. Look at the page on your site and correct it there.',
                            UserFacingException::PART_WAY
                        );
                    }
                }

                if ($e instanceof ConflictException || $e->getCode() === UserFacingException::PART_WAY) {
                    throw $e;
                }

                throw UserFacingException::from($e, $this->pathWords());
            }
        }

        // The Undo gets its own name, so History and the welcome screen say it is an Undo and
        // never show it as a second publish of the original request. Curly quotes, because
        // changeTitle() trims straight ones from the ends.
        $undoTitle = self::undoTitle($title, $words);

        // The Undo keeps the page of the change it undoes, so History lists both under that page
        // however often the change is undone and published again.
        $undoContext = $this->changeContext($change);

        $undoId = 0;
        $this->db->transaction(function () use ($changeId, $change, $result, $payload, $actor, $undoTitle, $undoContext, $words, &$undoId): void {
            $this->db->execute(
                'INSERT INTO changes
                    (conversation_id, summary, plan, title, status, commit_hash, parent_commit, created_at,
                     decided_at, decided_by, context)
                 VALUES (?, ?, \'\', ?, \'applied\', ?, ?, ?, ?, ?, ?)',
                [
                    (int) $change['conversation_id'],
                    'Undo: ' . $words,
                    $undoTitle,
                    $result['commit'],
                    // What "Publish again" goes back to. With a later change kept, that is the
                    // site as it was a moment ago, not as this change left it.
                    $result['beside'] === [] ? (string) $change['commit_hash'] : $result['from'],
                    $this->clock->now(),
                    $this->clock->now(),
                    (int) ($payload['user_id'] ?? 0),
                    $undoContext,
                ]
            );
            $undoId = $this->db->lastInsertId();

            // Its page content too, so "Publish again" puts that back with the files.
            foreach ($this->contentRowsOf($changeId) as $row) {
                $this->insertContent($undoId, (string) $row['ref'], [
                    'value' => $row['after_value'], 'now' => $row['before_value'], 'label' => $row['label'], 'url' => $row['url'],
                    'made' => ['publish' => 'draft', 'draft' => 'publish', 'keep' => 'unkeep', 'unkeep' => 'keep'][(string) $row['made']] ?? '', 'hold' => $row['hold'],
                ]);
            }

            // The Undo's own files, the other way round, so the Undo can itself be undone
            // ("Publish again") and History reads them from it.
            foreach ($this->fileRowsOf($changeId) as $row) {
                $this->db->execute(
                    'INSERT INTO change_files (change_id, path, operation, before_sha, after_sha, lines_added, lines_removed)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        $undoId,
                        (string) $row['path'],
                        ['add' => 'delete', 'delete' => 'add'][(string) $row['operation']] ?? 'modify',
                        $result['beside'][(string) $row['path']][0] ?? $row['after_sha'],
                        $result['beside'][(string) $row['path']][1] ?? $row['before_sha'],
                        (int) $row['lines_removed'],
                        (int) $row['lines_added'],
                    ]
                );
            }

            $this->db->execute(
                'UPDATE changes SET status = \'reverted\', reverted_by = ? WHERE id = ?',
                [$undoId, $changeId]
            );
            $this->audit(
                $actor,
                'change.reverted',
                (string) $changeId,
                $result['commit'] === null ? 'page content' : 'commit ' . substr((string) $result['commit'], 0, 12),
                (string) ($payload['ip'] ?? '')
            );
        });

        $binned = '';
        $keptNew = $this->removeMade($changeId, $undoId, $binned);
        $pictures = $this->takeBackPictures($changeId, $binned);
        $this->putSetting('site_map_cache', '');
        $this->notify(
            'change.undone',
            'Change #' . $changeId . ' "' . $this->titleOf($changeId) . '" was undone'
                . (($payload['ip'] ?? '') === 'timer' ? ' at its set time.' : ' by ' . $actor . '.'),
            ['change_id' => $changeId]
        );

        return [
            'reverted' => true,
            'commit' => $result['commit'],
            'content' => $contentPut,
            'restored' => $result['restored'],
            'deleted' => $result['deleted'],
            'beside' => count($result['beside']),
            'kept' => $keptNew,
            'pictures' => $pictures,
            'platform_commands' => $this->runSiteCommands($result['after'] ?? []),
        ] + ($this->isUndoRow($changeId) ? $this->madeSaid($changeId, false) : [
            'made_said' => $this->madeSaid($undoId, true)['made_said'],
            'made_paths' => $this->madeSaid($changeId, true)['made_paths'],
        ]);
    }

    /**
     * A change's files (path, operation, before_sha, after_sha, lines), ordered by path. For an
     * Undo with no rows of its own, these are the files of the change it undid, the other way
     * round, so it can still be undone ("Publish again").
     *
     * @return list<array<string, mixed>>
     */
    private function fileRowsOf(int $changeId): array
    {
        $select = 'SELECT path, operation, before_sha, after_sha, lines_added, lines_removed FROM change_files
                   WHERE change_id = ? ORDER BY path';
        $rows = $this->db->select($select, [$changeId]);

        if ($rows !== []) {
            return $rows;
        }

        $undone = $this->db->selectOne('SELECT id FROM changes WHERE reverted_by = ? LIMIT 1', [$changeId]);

        if ($undone === null) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'path' => $row['path'],
            'operation' => ['add' => 'delete', 'delete' => 'add'][(string) $row['operation']] ?? 'modify',
            'before_sha' => $row['after_sha'],
            'after_sha' => $row['before_sha'],
            'lines_added' => $row['lines_removed'],
            'lines_removed' => $row['lines_added'],
        ], $this->db->select($select, [(int) $undone['id']]));
    }

    /**
     * What Undo would do to each file of a published change, before anyone presses it. Runs
     * the same checks as change.revert and writes nothing.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function changeUndoCheck(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];

        if ($change['status'] !== 'applied') {
            return ['can_undo' => false, 'files' => [], 'reason' => 'Only a published change can be undone.'];
        }

        $afterSha = [];

        foreach ($this->fileRowsOf($changeId) as $row) {
            $afterSha[(string) $row['path']] = $row['after_sha'] === null ? null : (string) $row['after_sha'];
        }

        $content = $this->contentOf($changeId);
        $listed = array_map('strval', array_keys($afterSha));
        $afterSha = array_filter($afterSha, static fn (string $path): bool => !self::isContentPath($path), ARRAY_FILTER_USE_KEY);

        if (!self::keptWhole($listed, array_keys($content))) {
            return ['can_undo' => false, 'files' => [], 'reason' => self::NOT_KEPT];
        }

        $reverter = new Reverter($this->git, $this->denyList(), $this->adapter);

        try {
            $files = $afterSha === [] ? [] : $reverter->check(
                (string) $change['commit_hash'],
                array_map('strval', array_keys($afterSha)),
                $afterSha,
                $change['parent_commit'] === null ? null : (string) $change['parent_commit']
            );
            $lost = $afterSha === [] ? [] : $reverter->unsavedBefore(
                $change['parent_commit'] === null ? null : (string) $change['parent_commit'],
                self::beforeShas($this->fileRowsOf($changeId))
            );
        } catch (\RuntimeException $e) {
            throw UserFacingException::from($e, $this->pathWords());
        }

        foreach ($files as $i => $file) {
            if ($file['state'] === 'ready' && in_array($file['path'], $lost, true)) {
                $files[$i]['state'] = 'changed';
            }
        }

        if ($content !== []) {
            try {
                $this->revertContent($changeId, true);
                $state = 'ready';
            } catch (UserFacingException) {
                $state = 'changed';
            }

            foreach ($content as $path => $item) {
                $files[] = ['path' => $path, 'state' => $state, 'label' => $item['label']];
            }
        }

        $blocked = array_values(array_filter($files, static fn (array $file): bool => $file['state'] !== 'ready'));

        return [
            'can_undo' => $blocked === [],
            'files' => $files,
            'reason' => match (true) {
                $blocked === [] => '',
                in_array('used', array_column($blocked, 'state'), true) => (string) array_column($blocked, 'why')[0] . ', so Undo stops rather than break it.',
                $lost !== [] => 'A file was edited on the server before this change and that version was not saved, so Undo stops rather than lose the edit.',
                default => 'Undo would overwrite work that came after this change, so it stops instead.',
            },
        ];
    }

    /**
     * A change's receipt as Markdown: what was asked, what Claude said, each file with its
     * fingerprint before and after, the checks, who decided and when, and the saved commit.
     *
     * @param array<string, mixed> $payload
     * @return array{name: string, markdown: string}
     */
    private function changeReceipt(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $at = static fn (?int $t): string => $t === null ? '' : gmdate('j M Y H:i', $t) . ' UTC';
        $oneLine = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', $text));
        // A table cell or a heading must not end the table or start new markup.
        $cell = static fn (string $text): string => str_replace(['|', '`'], ['/', "'"], $oneLine($text));
        $words = [
            'proposed' => 'Waiting for review', 'applied' => 'Published', 'rejected' => 'Rejected',
            'reverted' => 'Published, then undone', 'revert_conflict' => 'Undo refused', 'refused' => 'Not made',
        ];

        $asked = '';

        if ($change['turn_id'] !== null) {
            $asked = (string) ($this->db->selectOne(
                "SELECT prompt FROM turns WHERE conversation_id = ? AND phase = 'plan' AND id <= ? ORDER BY id DESC LIMIT 1",
                [(int) $change['conversation_id'], (int) $change['turn_id']]
            )['prompt'] ?? '');
        }

        $decider = $change['decided_by'] === null ? null : $this->users->findById((int) $change['decided_by']);
        $title = $oneLine((string) ($change['title'] ?? ''));
        $title = $title === '' ? 'Change ' . $changeId : $title;

        $out = '# Receipt: ' . $cell($title) . "\n\n"
            . 'Webgentic Local, change ' . $changeId . '. Written ' . $at($this->clock->now()) . ".\n\n"
            . '- State: ' . ($words[(string) $change['status']] ?? (string) $change['status']) . "\n"
            . '- Made: ' . $at((int) $change['created_at']) . "\n";
        $isUndo = $this->db->selectOne('SELECT id FROM changes WHERE reverted_by = ? LIMIT 1', [$changeId]) !== null;
        $recorded = $this->isRecorded($change['turn_id'] ?? null);
        $madeWith = self::madeWith((string) ($change['plan'] ?? ''), $isUndo, $recorded);

        if ($madeWith !== '') {
            $out .= '- Made with: ' . $madeWith . "\n";
        }

        $page = self::pageWords($this->changeContext($change));

        if ($page !== '') {
            $out .= '- Asked on: ' . $cell($page) . "\n";
        }

        if ($change['decided_at'] !== null) {
            $out .= '- Decided: ' . $at((int) $change['decided_at'])
                . ($decider !== null ? ' by ' . $cell((string) $decider['email']) : '') . "\n";
        }

        if (preg_match('/^[0-9a-f]{40}$/D', (string) $change['commit_hash']) === 1) {
            $out .= '- Saved as commit ' . (string) $change['commit_hash']
                . (preg_match('/^[0-9a-f]{40}$/D', (string) $change['parent_commit']) === 1 ? ', after ' . (string) $change['parent_commit'] : '')
                . "\n";
        }

        if ($change['refused_reason'] !== null && $change['refused_reason'] !== '') {
            $out .= '- Refused because: ' . $oneLine((string) $change['refused_reason']) . "\n";
        }

        if (trim($asked) !== '') {
            $out .= "\n## What was asked\n\n> " . str_replace("\n", "\n> ", trim($asked)) . "\n";
        }

        if (trim((string) ($change['note'] ?? '')) !== '') {
            $out .= "\n## Note\n\n" . trim((string) $change['note']) . "\n";
        }

        if (trim((string) $change['summary']) !== '') {
            $out .= "\n## " . ($recorded ? 'What the recorded answer said it changed' : 'What the AI said it changed') . "\n\n" . trim((string) $change['summary']) . "\n";
        }

        $items = self::storedItems($change['items'] ?? null);

        if ($items !== []) {
            $out .= "\n## In this change\n\n";

            foreach ($items as $number => $item) {
                $out .= ($number + 1) . '. ' . $item['text'] . ($item['code'] ? ' (new code: shows only once published)' : '') . "\n";
            }
        }

        $files = $this->db->select(
            'SELECT path, operation, before_sha, after_sha, lines_added, lines_removed FROM change_files WHERE change_id = ? ORDER BY path',
            [$changeId]
        );

        if ($files !== []) {
            $ops = ['add' => 'Added', 'modify' => 'Changed', 'delete' => 'Removed'];
            $out .= "\n## Files\n\n| File | What happened | Lines | Before (sha256) | After (sha256) |\n|---|---|---|---|---|\n";

            foreach ($files as $file) {
                $out .= '| ' . $cell((string) $file['path']) . ' | ' . ($ops[(string) $file['operation']] ?? (string) $file['operation'])
                    . ' | +' . (int) $file['lines_added'] . ' -' . (int) $file['lines_removed']
                    . ' | ' . ($file['before_sha'] === null ? 'none' : substr((string) $file['before_sha'], 0, 16))
                    . ' | ' . ($file['after_sha'] === null ? 'none' : substr((string) $file['after_sha'], 0, 16)) . " |\n";
            }

            $out .= "\nFingerprints are the first 16 characters of each file's SHA-256.\n";
        }

        $checks = json_decode((string) ($change['checks'] ?? ''), true);

        if (is_array($checks) && $checks !== []) {
            $state = ['passed' => 'Passed', 'failed' => 'Failed', 'caution' => 'Caution', 'skipped' => 'Not checked'];
            $out .= "\n## Checks before Publish\n\n";

            foreach ($checks as $check) {
                if (!is_array($check)) {
                    continue;
                }

                $where = (string) ($check['path'] ?? '');
                // A message that already names its line is not given the line twice.
                $named = preg_match('/^Line \d/', (string) ($check['message'] ?? '')) === 1;
                $where = $where === '' ? '' : $cell($where) . (isset($check['line']) && $check['line'] !== null && !$named ? ', line ' . (int) $check['line'] : '') . ': ';
                $out .= '- ' . ($state[(string) ($check['status'] ?? '')] ?? 'Note') . ': ' . $where
                    . $oneLine((string) ($check['message'] ?? '')) . "\n";
            }
        }

        return ['name' => 'webgentic-change-' . $changeId . '-receipt.md', 'markdown' => $out];
    }

    /**
     * The name of an Undo: "Undo: <the change's title>", at most 80 characters. A change with no
     * title is named from the first sentence of its summary. No quotes round the title: a text
     * fix's own title has quotes, and quotes in quotes are hard to read.
     */
    public static function undoTitle(string $title, string $summary): string
    {
        $name = self::changeTitle($title, $summary);

        // Undoing an Undo puts the change back: "Publish again: X" (the button's own words), not
        // "Undo: Undo: X". A stored title may also start with "Redo: ".
        if (preg_match('/^Undo: (.*)$/u', $name, $inner) === 1) {
            return 'Publish again: ' . self::shortText($inner[1], 65);
        }

        if (preg_match('/^(?:Redo|Publish again): (.*)$/u', $name, $inner) === 1) {
            return 'Undo: ' . self::shortText($inner[1], 74);
        }

        return 'Undo: ' . self::shortText($name, 74);
    }

    /**
     * "Restore to before this change": a new change, waiting for review like any other, that
     * puts back the files as they were before the chosen change, taking back that change and
     * every later one of this person's. It never writes the live site: it fills a working copy
     * and the person reviews the diff, the checks and the preview, then publishes or rejects.
     *
     * A file is left out, and named, when someone else's later change touched it or when it
     * was edited outside Webgentic since: restoring it would throw that work away.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function changeRestore(array $payload): array
    {
        $target = $this->ownedChange($payload);
        $userId = (int) ($payload['user_id'] ?? 0);
        $parent = (string) ($target['parent_commit'] ?? '');
        $name = (string) ($target['title'] ?? '') !== '' ? (string) $target['title'] : 'that change';

        if (!in_array((string) $target['status'], ['applied', 'reverted', 'revert_conflict'], true) || $parent === '') {
            throw new UserFacingException('Only a change that was published can be a restore point.');
        }

        // This change and every one published after it, by anyone. A change approved later than
        // this one counts as later even if it was asked for earlier.
        $later = $this->db->select(
            "SELECT c.id, c.title, c.status, v.user_id FROM changes c
             JOIN conversations v ON v.id = c.conversation_id
             WHERE c.status IN ('applied', 'reverted', 'revert_conflict') AND c.commit_hash IS NOT NULL
               AND (c.id >= ? OR c.decided_at > ?)
             ORDER BY c.id",
            [(int) $target['id'], (int) ($target['decided_at'] ?? 0)]
        );

        $own = [];
        $others = [];
        $undoes = [];

        foreach ($later as $row) {
            $mine = (int) $row['user_id'] === $userId;

            foreach ($this->db->select('SELECT path FROM change_files WHERE change_id = ?', [(int) $row['id']]) as $file) {
                if ($mine) {
                    $own[(string) $file['path']] = true;
                } else {
                    $others[(string) $file['path']] = true;
                }
            }

            if ($mine && (int) $row['id'] !== (int) $target['id'] && (string) $row['status'] === 'applied') {
                $undoes[] = (string) ($row['title'] ?? 'Change');
            }
        }

        $dirty = $this->git->dirtyPaths();
        $skipped = [];
        $restore = [];

        foreach (array_keys($own) as $path) {
            $clean = Stage::cleanRelative((string) $path);

            if ($clean === null) {
                continue;
            }

            if (isset($others[$path]) || array_key_exists($clean, $dirty)) {
                $skipped[] = $clean;
            } else {
                $restore[] = $clean;
            }
        }

        if ($restore === []) {
            throw new UserFacingException($skipped === []
                ? 'There is nothing to restore.'
                : 'Every file in that change was changed since by someone else or outside Webgentic, so nothing can be restored safely.');
        }

        $this->db->execute(
            'INSERT INTO changes (conversation_id, summary, plan, title, status, created_at)
             VALUES (?, \'\', ?, ?, \'proposed\', ?)',
            [
                (int) $target['conversation_id'],
                'Restore the files as they were before "' . $name . '".',
                self::changeTitle('Restore to before ' . $name, ''),
                $this->clock->now(),
            ]
        );
        $changeId = $this->db->lastInsertId();
        $stage = $this->stageFor($changeId);
        $stage->create();
        $this->db->execute('UPDATE changes SET stage_dir = ? WHERE id = ?', [$stage->dir(), $changeId]);

        foreach ($restore as $path) {
            $verdict = $stage->add($path);

            if (!$verdict->allowed) {
                $skipped[] = $path;
                continue;
            }

            $before = $this->git->fileAt($parent, $path);

            if ($before === null) {
                $stage->markDeleted($path);
            } else {
                Applier::writeAtomic($stage->stagedPath($path), $before);
            }
        }

        $summary = 'This puts back the files as they were before "' . $name . '"'
            . ($undoes === [] ? '.' : ', so it also takes back: ' . implode('; ', $undoes) . '.')
            . ($skipped === [] ? '' : ' Left as they are, because they were changed since by someone else or outside Webgentic: '
                . implode(', ', $skipped) . '.');
        $result = $this->finaliseProposal($changeId, $summary, $summary);

        if (($result['refused'] ?? null) !== null) {
            throw new UserFacingException($result['refused'] === 'Nothing was changed.'
                ? 'The files already match how they were before that change, so there is nothing to restore.'
                : (string) $result['refused']);
        }

        $this->audit('user:' . $userId, 'change.restore', (string) $changeId, 'to before ' . (int) $target['id'], (string) ($payload['ip'] ?? ''));

        return [
            'change_id' => $changeId,
            'conversation_id' => (int) $target['conversation_id'],
            'undoes' => $undoes,
            'skipped' => $skipped,
        ];
    }
}
