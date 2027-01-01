<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Agent\RecordedAnswers;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\UnsafeStageException;

/**
 * Changes as lists, records and files: History, its export, notes, names, titles and
 * patches.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait ChangeListTools
{
    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function changeList(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $rows = $this->db->select(
            'SELECT c.id, c.title, c.summary, c.status, c.commit_hash, c.created_at, c.decided_at,
                        c.refused_reason, c.conversation_id, c.note,
                        c.publish_at, c.undo_at, c.trial, c.schedule_error, c.handed_to, c.handed_at,
                        CASE WHEN v.user_id = ? THEN 1 ELSE 0 END AS mine,
                        (SELECT COALESCE(NULLIF(a.display_name, \'\'), a.email) FROM users a WHERE a.id = v.user_id) AS asked_by,
                        CASE WHEN c.plan LIKE \'Text fix without Claude%\' OR c.plan LIKE \'Text fix without AI%\' THEN \'text_fix\'
                            WHEN c.plan LIKE \'Edits made on the page%\' THEN \'page_edit\'
                            WHEN c.plan LIKE \'A patch file%\' THEN \'patch\' ELSE \'\' END AS by_hand,
                        ' . self::RECORDED_SQL . ' AS recorded,
                        (SELECT COUNT(*) FROM change_files f WHERE f.change_id = c.id) AS file_count,
                        (SELECT COUNT(*) FROM change_content p WHERE p.change_id = c.id) AS content_count,
                        (SELECT n.id FROM changes n WHERE n.replaces = c.id ORDER BY n.id LIMIT 1) AS replaced_by,
                        (SELECT o.id FROM changes o WHERE o.reverted_by = c.id ORDER BY o.id LIMIT 1) AS undo_of,
                        CASE WHEN v.user_id = ? THEN ' . self::CHANGE_CONTEXT_SQL . '
                            ELSE COALESCE(' . self::CHANGE_OWN_CONTEXT_SQL . ') END AS context,
                        (SELECT t.prompt FROM turns t WHERE t.conversation_id = c.conversation_id AND t.phase = \'plan\'
                            AND c.turn_id IS NOT NULL AND t.id <= c.turn_id ORDER BY t.id DESC LIMIT 1) AS request
                 FROM changes c
                 JOIN conversations v ON v.id = c.conversation_id
                 WHERE v.user_id = ? OR c.handed_to = ?
                 ORDER BY c.id DESC LIMIT 200',
            [$userId, $userId, $userId, $userId]
        );

        // The page each change was made on, as a path and a title only, so History can say
        // "on Rooms" for a change made on Rooms in a conversation that began on another page.
        foreach ($rows as $i => $row) {
            $json = is_string($row['context']) ? $row['context'] : null;
            $rows[$i]['page'] = self::contextPage($json);
            $rows[$i]['page_title'] = $rows[$i]['page'] === null ? null : self::contextTitle($json);
            unset($rows[$i]['context']);
        }

        // How many drafts wait in each of the reader's conversations, counted over all of them and
        // not over the 200 listed: the chat list reads it here, so it is as fresh as History.
        $waiting = [];

        foreach (
            $this->db->select(
                'SELECT c.conversation_id, COUNT(*) AS n FROM changes c JOIN conversations v ON v.id = c.conversation_id
             WHERE v.user_id = ? AND c.status = \'proposed\' GROUP BY c.conversation_id',
                [$userId]
            ) as $row
        ) {
            $waiting[(int) $row['conversation_id']] = (int) $row['n'];
        }

        $kept = array_flip(array_column($this->db->select("SELECT DISTINCT change_id FROM change_content WHERE made = 'keep'"), 'change_id'));

        foreach ($rows as $i => $row) {
            $rows[$i]['drafts'] = $row['status'] === 'applied' && isset($kept[(int) $row['id']]) ? $this->draftsSaid((int) $row['id']) : null;
        }

        return ['changes' => $this->withFiles($rows), 'waiting' => (object) $waiting];
    }

    /**
     * The files of each listed change, so History can name them and its search can find a file.
     * An Undo keeps no files of its own: it counts and names the files of the change it undid.
     *
     * @param list<array<string, mixed>> $rows rows with id, undo_of, file_count and content_count
     * @return list<array<string, mixed>>
     */
    private function withFiles(array $rows): array
    {
        $source = [];

        foreach ($rows as $row) {
            $own = (int) $row['file_count'] > 0 || $row['undo_of'] === null;
            $source[(int) $row['id']] = $own ? (int) $row['id'] : (int) $row['undo_of'];
        }

        if ($source === []) {
            return $rows;
        }

        $undone = array_filter(array_map(static fn (array $row): int => (int) $row['undo_of'], $rows));
        $ids = array_values(array_unique(array_merge(array_keys($source), array_values($source), array_values($undone))));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $files = [];
        $content = [];

        foreach ($this->db->select('SELECT change_id, path FROM change_files WHERE change_id IN (' . $marks . ') ORDER BY path', $ids) as $file) {
            $files[(int) $file['change_id']][] = (string) $file['path'];
        }

        foreach ($this->db->select('SELECT change_id, path FROM change_content WHERE change_id IN (' . $marks . ')', $ids) as $page) {
            $content[(int) $page['change_id']][] = (string) $page['path'];
        }

        foreach ($rows as $i => $row) {
            $from = $source[(int) $row['id']];
            $paths = $files[$from] ?? [];
            $rows[$i]['files'] = array_slice($paths, 0, 20);

            if ($from !== (int) $row['id']) {
                $rows[$i]['file_count'] = count($paths);
                $rows[$i]['content_count'] = count($content[$from] ?? []);
            }

            // The same answer change.revert gives, read the same way: what the change recorded
            // itself, or else what the change it undid recorded.
            $rows[$i]['nothing_kept'] = !self::keptWhole(
                $files[(int) $row['id']] ?? $files[(int) $row['undo_of']] ?? [],
                $content[(int) $row['id']] ?? $content[(int) $row['undo_of']] ?? []
            );
        }

        return $rows;
    }

    /**
     * Every change the caller asked for, as a CSV file: when, what, what became of it, how big
     * it was and the commit. For an agency's records or a spreadsheet. A cell that a spreadsheet
     * would read as a formula (it starts with =, +, -, @ or a tab) gets a leading apostrophe.
     *
     * With format "json" the same rows come as a list of objects instead ("changes"), for a
     * script or a ticket system.
     *
     * @param array<string, mixed> $payload ids, format ('json' or CSV)
     * @return array{name: string, csv?: string, changes?: list<array<string, mixed>>, count: int}
     */
    private function changeLog(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $rows = $this->db->select(
            'SELECT c.id, c.title, c.status, c.commit_hash, c.created_at, c.decided_at, c.note, c.plan,
                    ' . self::RECORDED_SQL . ' AS recorded,
                    (SELECT o.id FROM changes o WHERE o.reverted_by = c.id ORDER BY o.id LIMIT 1) AS undo_of,
                    (SELECT n.id FROM changes n WHERE n.replaces = c.id ORDER BY n.id LIMIT 1) AS replaced_by,
                    (SELECT COUNT(*) FROM change_files f WHERE f.change_id = COALESCE(
                        (SELECT o.id FROM changes o WHERE o.reverted_by = c.id
                            AND NOT EXISTS (SELECT 1 FROM change_files x WHERE x.change_id = c.id) LIMIT 1), c.id)) AS file_count,
                    (SELECT COUNT(*) FROM change_content p WHERE p.change_id = c.id) AS content_count,
                    ' . self::CHANGE_CONTEXT_SQL . ' AS context,
                    (SELECT COALESCE(SUM(f.lines_added), 0) FROM change_files f WHERE f.change_id = c.id) AS added,
                    (SELECT COALESCE(SUM(f.lines_removed), 0) FROM change_files f WHERE f.change_id = c.id) AS removed,
                    (SELECT t.prompt FROM turns t WHERE t.conversation_id = c.conversation_id AND t.phase = \'plan\'
                        AND c.turn_id IS NOT NULL AND t.id <= c.turn_id ORDER BY t.id DESC LIMIT 1) AS request
             FROM changes c
             JOIN conversations v ON v.id = c.conversation_id
             WHERE v.user_id = ?
             ORDER BY c.id DESC LIMIT 5000',
            [$userId]
        );

        // Only the changes History shows (a filter or a search): their numbers, comma-separated.
        // Numbers that are not the caller's own changes are not in $rows, so they add nothing.
        $only = array_filter(array_map('intval', explode(',', (string) ($payload['ids'] ?? ''))), static fn (int $id): bool => $id > 0);

        if ($only !== []) {
            $only = array_flip(array_slice($only, 0, 500));
            $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($only[(int) $row['id']])));
        }

        $words = [
            'proposed' => 'Waiting for review', 'applied' => 'Published', 'rejected' => 'Rejected',
            'reverted' => 'Published, then undone', 'revert_conflict' => 'Undo refused', 'refused' => 'Not made',
        ];
        $at = static fn (mixed $t): string => $t === null ? '' : gmdate('Y-m-d H:i', (int) $t);

        $lines = [self::csvLine(['Change', 'Asked (UTC)', 'Decided (UTC)', 'Title', 'State', 'Files', 'Lines added', 'Lines removed', 'Commit', 'Request', 'Note', 'Asked on', 'Made with'])];
        $records = [];
        $json = ($payload['format'] ?? '') === 'json';

        foreach ($rows as $row) {
            $state = $row['replaced_by'] !== null && $row['status'] === 'rejected'
                ? 'Replaced by a new version'
                : ($words[(string) $row['status']] ?? (string) $row['status']);

            // The same facts for a script: typed values, times in ISO 8601 (UTC), the state as
            // the code names it beside the words, and null where nothing is known.
            if ($json) {
                $iso = static fn (mixed $t): ?string => $t === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $t);
                $records[] = [
                    'id' => (int) $row['id'],
                    'title' => (string) ($row['title'] ?? ''),
                    'status' => (string) $row['status'],
                    'state' => $state,
                    'asked_at' => $iso($row['created_at']),
                    'decided_at' => $iso($row['decided_at']),
                    'files' => (int) $row['file_count'],
                    'lines_added' => (int) $row['added'],
                    'lines_removed' => (int) $row['removed'],
                    'commit' => $row['commit_hash'] !== null && $row['commit_hash'] !== '' ? (string) $row['commit_hash'] : null,
                    'request' => $row['request'] !== null ? (string) $row['request'] : null,
                    'note' => $row['note'] !== null && $row['note'] !== '' ? (string) $row['note'] : null,
                    'asked_on' => self::pageWords(is_string($row['context']) ? $row['context'] : null),
                    'made_with' => self::madeWith((string) ($row['plan'] ?? ''), $row['undo_of'] !== null, (int) $row['recorded'] === 1),
                    'undo_of' => $row['undo_of'] !== null ? (int) $row['undo_of'] : null,
                    'replaced_by' => $row['replaced_by'] !== null ? (int) $row['replaced_by'] : null,
                ];

                continue;
            }

            $lines[] = self::csvLine([
                (string) $row['id'],
                $at($row['created_at']),
                $at($row['decided_at']),
                (string) ($row['title'] ?? ''),
                $state,
                (string) $row['file_count'],
                (string) $row['added'],
                (string) $row['removed'],
                (string) ($row['commit_hash'] ?? ''),
                (string) ($row['request'] ?? ''),
                (string) ($row['note'] ?? ''),
                self::pageWords(is_string($row['context']) ? $row['context'] : null),
                self::madeWith((string) ($row['plan'] ?? ''), $row['undo_of'] !== null, (int) $row['recorded'] === 1),
            ]);
        }

        if ($json) {
            return [
                'name' => 'webgentic-changes-' . gmdate('Ymd', $this->clock->now()) . '.json',
                'changes' => $records,
                'count' => count($records),
            ];
        }

        return [
            'name' => 'webgentic-changes-' . gmdate('Ymd', $this->clock->now()) . '.csv',
            // A byte order mark, so a spreadsheet opens the file as UTF-8.
            'csv' => "\u{FEFF}" . implode("\r\n", $lines) . "\r\n",
            'count' => count($rows),
        ];
    }

    /**
     * Whether a turn, or the change it made, is a recorded answer of the demo. Whatever shows a
     * reply or a change's summary asks this, or RECORDED_SQL for many at once, and says so.
     */
    private function isRecorded(mixed $turnId): bool
    {
        return $turnId !== null && (int) ($this->db->selectOne('SELECT recorded FROM turns WHERE id = ?', [(int) $turnId])['recorded'] ?? 0) === 1;
    }

    /** The line that goes above a recorded change's summary in plain text, or nothing. */
    private function recordedLine(mixed $turnId): string
    {
        return $this->isRecorded($turnId) ? RecordedAnswers::MARK . ".\n\n" : '';
    }

    /**
     * How a change was made, in words for the CSV log and the receipt: an AI request, a text fix
     * or an edit on the page (neither used an AI request), a recorded answer of the demo, or an
     * Undo. Empty when unknown.
     */
    public static function madeWith(string $plan, bool $isUndo, bool $recorded = false): string
    {
        if ($isUndo) {
            return 'Undo of an earlier change';
        }

        if (str_starts_with($plan, 'Text fix without Claude') || str_starts_with($plan, 'Text fix without AI')) {
            return 'Text fix, no AI request used';
        }

        if (str_starts_with($plan, 'Edits made on the page')) {
            return 'Edited on the page, no AI request used';
        }

        if ($recorded) {
            return 'A recorded answer, no AI request used';
        }

        return trim($plan) === '' ? '' : 'An AI request';
    }

    /**
     * One CSV line (RFC 4180): every cell quoted, quotes doubled, line breaks kept inside the
     * quotes. A cell a spreadsheet would run as a formula starts with an apostrophe instead.
     *
     * @param list<string> $cells
     */
    public static function csvLine(array $cells): string
    {
        return implode(',', array_map(static function (string $cell): string {
            $cell = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $cell);

            if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $cell = "'" . $cell;
            }

            return '"' . str_replace('"', '""', $cell) . '"';
        }, $cells));
    }

    /**
     * Keep a note on one of the caller's changes, for the record: one line or a few, plain
     * text, at most CHANGE_NOTE_MAX characters. An empty note removes it.
     *
     * @param array<string, mixed> $payload
     * @return array{id: int, note: string}
     */
    private function changeNote(array $payload): array
    {
        $change = $this->ownedChange($payload);

        if (!isset($payload['note']) || !is_string($payload['note'])) {
            throw new UserFacingException('Write the note, or leave it empty to remove it.');
        }

        $note = self::cleanNotes($payload['note']);

        if (mb_strlen($note) > self::CHANGE_NOTE_MAX) {
            throw new UserFacingException('The note is too long: at most ' . self::CHANGE_NOTE_MAX . ' characters.');
        }

        $this->db->execute('UPDATE changes SET note = ? WHERE id = ?', [$note === '' ? null : $note, (int) $change['id']]);
        $this->audit(
            'user:' . (int) ($payload['user_id'] ?? 0),
            'change.note',
            (string) $change['id'],
            $note === '' ? 'removed' : mb_strlen($note) . ' characters',
            ''
        );

        return ['id' => (int) $change['id'], 'note' => $note];
    }

    /**
     * A new name for a change, as History and the welcome screen show it. Only the person whose
     * change it is (the same rights as a note); the files and the request are untouched.
     * An empty name is refused, so a change always has a title to find it by.
     *
     * @param array<string, mixed> $payload change_id, title
     * @return array<string, mixed> id and the title as saved
     */
    private function changeRename(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $title = trim((string) preg_replace('/\s+/u', ' ', self::cleanNotes((string) ($payload['title'] ?? ''))));

        if ($title === '') {
            throw new UserFacingException('Type a name for the change.');
        }

        if (mb_strlen($title) > self::CHANGE_TITLE_MAX) {
            throw new UserFacingException('That name is too long: at most ' . self::CHANGE_TITLE_MAX . ' characters.');
        }

        $this->db->execute('UPDATE changes SET title = ? WHERE id = ?', [$title, (int) $change['id']]);
        $this->audit('user:' . (int) ($payload['user_id'] ?? 0), 'change.renamed', (string) $change['id'], mb_strlen($title) . ' characters', '');

        return ['id' => (int) $change['id'], 'title' => $title];
    }

    /**
     * One change as a patch file a developer can read or apply with `git apply`: the diff
     * waiting for review, or, once published, the commit that published it.
     *
     * @param array<string, mixed> $payload
     * @return array{name: string, patch: string}
     */
    private function changePatch(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $only = (string) ($payload['path'] ?? '');

        return ['name' => self::patchName($changeId, $only), 'patch' => $this->patchText($changeId, $only)];
    }

    /**
     * The patch text for one change, with no ownership check (the caller has made it, or is the
     * server's own command line). One file only when $only names one of the change's files.
     * Throws UserFacingException with a plain message when there is nothing to give.
     */
    public function patchText(int $changeId, string $only = ''): string
    {
        $change = $this->db->selectOne('SELECT * FROM changes WHERE id = ?', [$changeId]);

        if ($change === null) {
            throw new UserFacingException('No such change.');
        }

        $patch = '';

        if ($only !== '') {
            $paths = array_map(static fn (array $file): string => (string) $file['path'], $this->db->select('SELECT path FROM change_files WHERE change_id = ?', [$changeId]));

            if (!in_array($only, $paths, true)) {
                throw new UserFacingException('That file is not part of this change.');
            }
        }

        if ($change['status'] === 'proposed') {
            $skipped = [];

            try {
                foreach ((new Differ())->compare($this->stageFor($changeId)) as $diff) {
                    $section = $diff->toArray();

                    if ($only === '' || (string) ($section['path'] ?? '') === $only) {
                        $patch .= self::patchSection($section, $skipped);
                    }
                }

                foreach ($only === '' ? $this->contentOf($changeId) : [] as $item) {
                    $skipped[] = $item['label'] . ' (page content)';
                }

                if ($skipped !== [] && $patch !== '') {
                    $patch = '# Not included (binary or too long to apply): ' . implode(', ', $skipped) . "\n" . $patch;
                }
            } catch (UnsafeStageException) {
                throw new UserFacingException('This change cannot be downloaded: its working copy holds something that is not an ordinary file.');
            }
        } elseif (
            in_array($change['status'], ['applied', 'reverted'], true)
            && preg_match('/^[0-9a-f]{40}$/D', (string) $change['commit_hash']) === 1
        ) {
            $patch = $this->git->run(array_merge([
                'show', '--no-color', '--no-ext-diff', '--format=', (string) $change['commit_hash'],
            ], $only !== '' ? ['--', $only] : []))['stdout'];
        }

        if (trim($patch) === '') {
            throw new UserFacingException($only !== ''
                ? 'This file cannot be given as a patch: it is a picture or other binary file, or too long.'
                : 'This change has no file changes to download.');
        }

        return $patch;
    }

    private static function patchName(int $changeId, string $only): string
    {
        $suffix = '';

        if ($only !== '') {
            $suffix = '-' . substr((string) preg_replace('/[^A-Za-z0-9._-]/', '_', basename(str_replace('\\', '/', $only))), 0, 80);
        }

        return 'webgentic-change-' . $changeId . $suffix . '.patch';
    }

    /** Largest file change.file sends back (bytes). */
    private const FILE_DOWNLOAD_LIMIT = 5 * 1024 * 1024;

    /**
     * One file of a change as it reads after the change, for a developer to download whole. A
     * waiting change reads its working copy; a published or undone one reads its commit. The
     * path must be one of the change's own files, so nothing else on the site can be fetched,
     * and a file the change deletes has nothing to send.
     *
     * @param array<string, mixed> $payload change_id, path, version ('before' for the file as it
     *                                      read before the change; anything else: after)
     * @return array{name: string, content: string} content is base64
     */
    private function changeFile(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $path = (string) ($payload['path'] ?? '');
        $row = null;

        foreach ($this->db->select('SELECT path, operation FROM change_files WHERE change_id = ?', [$changeId]) as $file) {
            if ((string) $file['path'] === $path) {
                $row = $file;
                break;
            }
        }

        if ($row === null) {
            throw new UserFacingException('That file is not part of this change.');
        }

        // "before": the file as it read before the change (a developer compares the two in an
        // editor). A file the change adds had no earlier version; one it deletes has no later.
        $before = ($payload['version'] ?? '') === 'before';

        if ($before && (string) $row['operation'] === 'add') {
            throw new UserFacingException('This change adds that file, so there is no earlier version to download.');
        }

        if (!$before && (string) $row['operation'] === 'delete') {
            throw new UserFacingException('This change deletes that file, so there is nothing to download.');
        }

        $bytes = null;

        try {
            if ($change['status'] === 'proposed') {
                $bytes = $before ? $this->stageFor($changeId)->readLive($path) : $this->stageFor($changeId)->readStaged($path);
            } elseif (
                in_array($change['status'], ['applied', 'reverted'], true)
                && preg_match('/^[0-9a-f]{40}$/D', (string) $change['commit_hash']) === 1
            ) {
                $commit = $before ? $this->git->parentOf((string) $change['commit_hash']) : (string) $change['commit_hash'];
                $bytes = $commit !== null && preg_match('/^[0-9a-f]{40}$/D', $commit) === 1 ? $this->git->fileAt($commit, $path) : null;
            }
        } catch (UnsafeStageException) {
            throw new UserFacingException('This file cannot be downloaded: the working copy holds something that is not an ordinary file.');
        } catch (RuntimeException) {
            $bytes = null;
        }

        if ($bytes === null) {
            throw new UserFacingException('This file cannot be downloaded now. A rejected or replaced change keeps no copy.');
        }

        if (strlen($bytes) > self::FILE_DOWNLOAD_LIMIT) {
            throw new UserFacingException('This file is over 5 MB, too large to download here. Download the patch instead.');
        }

        $name = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', basename(str_replace('\\', '/', $path)));
        $name = ltrim($name, '.');
        $name = $name === '' ? 'file' : substr($name, 0, 110);

        // The earlier version is named apart, so both can sit in one folder: footer.before.php.
        if ($before) {
            $dot = strrpos($name, '.');
            $name = $dot === false || $dot === 0 ? $name . '.before' : substr($name, 0, $dot) . '.before' . substr($name, $dot);
        }

        return ['name' => $name, 'content' => base64_encode($bytes)];
    }

    /**
     * One file of a waiting change in git's patch format. The Differ's text holds the hunks
     * only, so the file headers are added here. A binary or cut-short diff cannot be applied,
     * so it is named in $skipped instead of written.
     *
     * @param array<string, mixed> $diff FileDiff::toArray()
     * @param list<string> $skipped
     */
    public static function patchSection(array $diff, array &$skipped): string
    {
        $path = (string) ($diff['path'] ?? '');

        if (!empty($diff['is_binary']) || !empty($diff['truncated'])) {
            $skipped[] = $path;

            return '';
        }

        $hunks = rtrim((string) ($diff['unified'] ?? ''), "\n");

        if ($hunks === '') {
            return '';
        }

        $operation = (string) ($diff['operation'] ?? 'modify');
        $head = 'diff --git a/' . $path . ' b/' . $path . "\n";

        if ($operation === 'add') {
            $head .= "new file mode 100644\n--- /dev/null\n+++ b/" . $path . "\n";
        } elseif ($operation === 'delete') {
            $head .= "deleted file mode 100644\n--- a/" . $path . "\n+++ /dev/null\n";
        } else {
            $head .= '--- a/' . $path . "\n+++ b/" . $path . "\n";
        }

        return $head . $hunks . "\n";
    }

    /**
     * A short name for a change: the title the agent wrote with its plan, or else the start of
     * the owner's request. Plain text on one line, at most 80 characters.
     */
    public static function changeTitle(string $title, string $request): string
    {
        $clean = static function (string $text): string {
            $text = (string) preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $text);
            $text = trim((string) preg_replace('/\s+/u', ' ', $text), " \t.\"'`*#");

            return $text;
        };

        $title = $clean($title);

        if ($title === '') {
            $title = $clean($request);
            $sentence = preg_split('/(?<=[.!?])\s/u', $title, 2);
            $title = is_array($sentence) && $sentence !== [] ? $clean($sentence[0]) : $title;
        }

        if (mb_strlen($title) > 80) {
            $cut = mb_substr($title, 0, 79);
            $space = mb_strrpos($cut, ' ');
            $title = ($space !== false && $space > 40 ? mb_substr($cut, 0, $space) : $cut) . "\u{2026}";
        }

        return $title === '' ? 'Change' : mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1);
    }

    /**
     * What a change did, in the agent's words, for History and the commit message: the first
     * paragraph of its last message (its report), not of its first ("Let me check whether the
     * class is used anywhere else"). With no last message, the first paragraph of the reply.
     */
    public static function changeSummary(string $reply, string $lastMessage): string
    {
        return self::firstParagraph(trim($lastMessage) !== '' ? $lastMessage : $reply);
    }

    /**
     * The old and the new colour a hand-made change shows beside its words, if it has them.
     *
     * @return array{show?: array{kind: string, from: string, to: string}}
     */
    private static function storedShow(mixed $show): array
    {
        $to = is_array($show) && ($show['kind'] ?? '') === 'colour' ? self::hex($show['to'] ?? null) : null;

        return $to === null ? [] : ['show' => ['kind' => 'colour', 'from' => self::hex($show['from'] ?? null) ?? '', 'to' => $to]];
    }

    /**
     * A change's stored CHANGES list, read back safely: only {text, code} pairs survive, and
     * the colours of a hand-made change.
     *
     * @return list<array{text: string, code: bool, show?: array{kind: string, from: string, to: string}}>
     */
    public static function storedItems(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : null;

        if (!is_array($list)) {
            return [];
        }

        $items = [];

        foreach ($list as $item) {
            if (is_array($item) && is_string($item['text'] ?? null) && $item['text'] !== '') {
                $items[] = ['text' => mb_substr($item['text'], 0, 240), 'code' => ($item['code'] ?? false) === true]
                    + self::storedShow($item['show'] ?? null);
            }
        }

        return array_slice($items, 0, 40);
    }

    /**
     * The agent's CHANGES list: one plain line per thing a visitor will notice, in order. A
     * line ending in "[code]" needs new code to work, which no preview can show, so it is kept
     * as `code: true`. At most 40 lines of 240 characters; markdown emphasis and backticks are
     * dropped, because the list is read as plain words.
     *
     * @return list<array{text: string, code: bool}>
     */
    public static function changeItems(string $text): array
    {
        $items = [];
        $inList = false;

        foreach (preg_split('/\R/u', $text) ?: [] as $raw) {
            $line = trim($raw);

            if (preg_match('/^[#*\s]*CHANGES\**\s*:?\**\s*$/iD', $line) === 1) {
                $inList = true;
                $items = [];
                continue;
            }

            if (!$inList) {
                continue;
            }

            if ($line === '') {
                // A blank line between items is allowed; prose after the list ends it.
                continue;
            }

            if (preg_match('/^(?:[-*\x{2022}]|\d{1,2}[.)])\s+(.+)$/u', $line, $m) !== 1) {
                if ($items !== []) {
                    break;
                }

                continue;
            }

            $words = trim((string) preg_replace(['/`+/', '/\*\*|__/'], ['', ''], $m[1]));
            $code = preg_match('/\s*\[code\]\s*$/i', $words) === 1;
            $words = trim((string) preg_replace('/\s*\[code\]\s*$/i', '', $words));
            $words = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $words);

            if ($words === '') {
                continue;
            }

            $items[] = ['text' => mb_substr($words, 0, 240), 'code' => $code];

            if (count($items) >= 40) {
                break;
            }
        }

        return $items;
    }

    /**
     * The first paragraph of the agent's reply, at most 500 characters. A longer one is cut at
     * a word and ends with an ellipsis, so it never stops mid-word as if that were all.
     */
    public static function firstParagraph(string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            return '';
        }

        $parts = preg_split('/\n\s*\n/', $text, 2);
        $first = is_array($parts) && $parts !== [] ? trim($parts[0]) : $text;
        $first = preg_replace('/\s+/', ' ', $first) ?? $first;

        if (mb_strlen($first) <= 500) {
            return $first;
        }

        $cut = mb_substr($first, 0, 499);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > 300 ? mb_substr($cut, 0, $space) : $cut, " ,;:") . "\u{2026}";
    }
}
