<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Agent\RecordedAnswers;
use Webgentic\Local\Agent\StreamLog;
use Webgentic\Local\Agent\TurnRunner;

/**
 * Conversations and saved requests: list, open, rename, export, and the page each was asked
 * on.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait ConversationTools
{
    // --------------------------------------------------------- conversations --

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function conversationList(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $rows = $this->db->select(
            "SELECT c.id, c.title, c.created_at, c.updated_at, c.pinned, c.archived_at,
                    (SELECT MAX(t.ended_at) FROM turns t WHERE t.conversation_id = c.id AND t.status = 'complete') AS last_reply_at,
                    (SELECT COUNT(*) FROM changes w WHERE w.conversation_id = c.id AND w.status = 'proposed') AS waiting,
                    COALESCE(
                        (SELECT t.context FROM turns t WHERE t.conversation_id = c.id AND t.context IS NOT NULL
                            ORDER BY t.id LIMIT 1),
                        (SELECT g.context FROM changes g WHERE g.conversation_id = c.id AND g.context IS NOT NULL
                            ORDER BY g.id LIMIT 1)
                    ) AS context
             FROM conversations c
             WHERE c.user_id = ? ORDER BY c.pinned DESC, c.updated_at DESC LIMIT 200",
            [$userId]
        );

        // The page each conversation began on, as a path only, so the list can say "on /about/".
        foreach ($rows as $i => $row) {
            $json = is_string($row['context']) ? $row['context'] : null;
            $rows[$i]['page'] = self::contextPage($json);
            $rows[$i]['page_title'] = $rows[$i]['page'] === null ? null : self::contextTitle($json);
            unset($rows[$i]['context']);
        }

        return ['conversations' => $rows, 'carry_on' => $this->planWaiting($userId) ?: $this->listToCarryOn($userId) ?: $this->planLeft($userId)];
    }

    /**
     * The chat of this person's newest plan that is being made or has drafts waiting, or 0. A
     * browser opened afresh goes back there, to the progress and to Publish.
     */
    private function planWaiting(int $userId): int
    {
        return (int) ($this->db->selectOne(
            "SELECT p.conversation_id FROM plans p JOIN conversations c ON c.id = p.conversation_id
             WHERE c.user_id = ? AND c.archived_at IS NULL AND (p.state = 'running' OR EXISTS (
                 SELECT 1 FROM plan_groups g JOIN plan_items i ON i.group_id = g.id JOIN changes w ON w.id = i.change_id
                 WHERE g.plan_id = p.id AND w.status = 'proposed'))
             ORDER BY p.id DESC LIMIT 1",
            [$userId]
        )['conversation_id'] ?? 0);
    }

    /** The title of the page a request was made on, as the browser read it, or null. */
    public static function contextTitle(?string $json): ?string
    {
        $context = $json === null ? null : json_decode($json, true);
        $title = is_array($context) && is_string($context['title'] ?? null) ? trim($context['title']) : '';

        return $title === '' ? null : mb_substr($title, 0, 80);
    }

    /**
     * The page a change was asked on, for a receipt or the CSV log: "Rooms (/rooms/)", the path
     * alone when the page had no title, or '' when it is not known.
     */
    public static function pageWords(?string $json): string
    {
        $path = self::contextPage($json);

        if ($path === null) {
            return '';
        }

        $title = self::contextTitle($json);

        return $title === null ? $path : $title . ' (' . $path . ')';
    }

    /**
     * The page a change was asked on, as {path, title}, or null when it is not known.
     *
     * @param array<string, mixed> $change a changes row
     * @return array{path: string, title: ?string}|null
     */
    private function changePage(array $change): ?array
    {
        $json = $this->changeContext($change);
        $path = self::contextPage($json);

        return $path === null ? null : ['path' => $path, 'title' => self::contextTitle($json)];
    }

    /**
     * The stored context of the page a change was asked on: the change's own (a text fix, an
     * edit on the page, an Undo since it kept one), else its turn's, else that of the change
     * it undid, else the conversation's first.
     *
     * @param array<string, mixed> $change a changes row
     */
    private function changeContext(array $change): ?string
    {
        // An empty stored page counts as none, here as in the SQL above.
        $has = static fn (mixed $stored): bool => is_string($stored) && $stored !== '';
        $at = $change;

        // The change itself, then what it undid, then what that undid. An Undo is asked on no
        // page of its own and may have none stored: the walk goes back to a change that was
        // asked on a page. Twenty steps is far more than one change is undone and published
        // again.
        for ($step = 0; $step < 20 && $at !== null; $step++) {
            if ($has($at['context'] ?? null)) {
                return $at['context'];
            }

            $turn = ($at['turn_id'] ?? null) === null ? null : $this->db->selectOne('SELECT context FROM turns WHERE id = ?', [(int) $at['turn_id']]);

            if ($turn !== null && $has($turn['context'])) {
                return $turn['context'];
            }

            $at = !isset($at['id']) ? null : $this->db->selectOne(
                'SELECT id, context, turn_id FROM changes WHERE reverted_by = ? ORDER BY id LIMIT 1',
                [(int) $at['id']]
            );
        }

        $row = $this->db->selectOne(
            'SELECT context FROM turns WHERE conversation_id = ? AND context IS NOT NULL AND context <> \'\' ORDER BY id LIMIT 1',
            [(int) $change['conversation_id']]
        );

        return $row !== null && $has($row['context']) ? $row['context'] : null;
    }

    /** The path of the page a request was made on, from its stored context, or null. */
    public static function contextPage(?string $json): ?string
    {
        $context = $json === null ? null : json_decode($json, true);
        $url = is_array($context) && is_string($context['url'] ?? null) ? $context['url'] : '';
        $path = $url === '' ? null : parse_url($url, PHP_URL_PATH);

        if (!is_string($path) || !str_starts_with($path, '/')) {
            return null;
        }

        return mb_substr($path, 0, 120);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function conversationCreate(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $title = trim((string) ($payload['title'] ?? ''));
        $now = $this->clock->now();

        $this->db->execute(
            'INSERT INTO conversations (user_id, title, created_at, updated_at) VALUES (?, ?, ?, ?)',
            [$userId, $title === '' ? 'New conversation' : mb_substr($title, 0, 200), $now, $now]
        );

        return ['id' => $this->db->lastInsertId()];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function conversationShow(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $attached = $this->conversationFiles()->byTurn((int) $conversation['id']);

        return [
            'conversation' => [
                'id' => (int) $conversation['id'],
                'title' => (string) $conversation['title'],
                'created_at' => (int) $conversation['created_at'],
            ],
            // Each turn carries the files that were sent with it (never a path or a stored
            // name, only what the browser needs to draw a chip) and the agent's reply, so a
            // reopened conversation reads as it did, plan and all.
            'turns' => array_map(
                fn (array $turn): array => [
                    'id' => (int) $turn['id'],
                    'phase' => (string) $turn['phase'],
                    'prompt' => (string) $turn['prompt'],
                    'status' => (string) $turn['status'],
                    'failure_reason' => $turn['failure_reason'],
                    'started_at' => (int) $turn['started_at'],
                    'ended_at' => $turn['ended_at'] === null ? null : (int) $turn['ended_at'],
                    'attachments' => $attached[(int) $turn['id']] ?? [],
                    'reply' => $this->turnReply((string) $turn['stream_path']),
                    'usage' => self::usageOf($turn['usage'] ?? null),
                    'step_id' => (int) ($turn['step_id'] ?? 0),
                    'recorded' => (int) $turn['recorded'],
                ],
                $this->db->select(
                    'SELECT id, phase, prompt, status, failure_reason, started_at, ended_at, stream_path, usage, step_id, recorded
                     FROM turns WHERE conversation_id = ? ORDER BY id',
                    [(int) $conversation['id']]
                )
            ),
            'changes' => $this->changesWithTurns((int) $conversation['id']),
            'job' => $this->jobOf((int) $conversation['id']),
            // The newest plan in groups, so that it can be drawn again in any browser; 0 for none.
            'plan_id' => (int) ($this->db->selectOne('SELECT MAX(id) AS id FROM plans WHERE conversation_id = ?', [(int) $conversation['id']])['id'] ?? 0),
            // The answer each plan of it was taken from, oldest first, and those before the newest that have a draft waiting or live.
            'plan_turns' => $plans = array_map(intval(...), array_column($this->db->select('SELECT id, turn_id FROM plans WHERE conversation_id = ? ORDER BY id', [(int) $conversation['id']]), 'turn_id', 'id')),
            'plans_open' => array_values(array_filter(array_slice(array_keys($plans), 0, -1), fn (int $id): bool => $this->db->selectOne(
                "SELECT 1 AS yes FROM plan_items i JOIN plan_groups g ON g.id = i.group_id JOIN changes c ON c.id = i.change_id
                 WHERE g.plan_id = ? AND c.status IN ('proposed', 'applied')",
                [$id]
            ) !== null)),
            // The drafts its plans made: they are worked from the plan, so none opens by itself.
            'plan_changes' => array_map(intval(...), array_column($this->db->select(
                'SELECT DISTINCT i.change_id FROM plan_items i JOIN plan_groups g ON g.id = i.group_id JOIN plans p ON p.id = g.plan_id
                 WHERE p.conversation_id = ? AND i.change_id IS NOT NULL',
                [(int) $conversation['id']]
            ), 'change_id')),
        ];
    }

    /**
     * A conversation's changes, newest first, each with the editing step that made it. A change
     * with no turn_id is matched to the first editing step that started at or after the change
     * was created (the change is created just before its step).
     *
     * @return list<array<string, mixed>>
     */
    private function changesWithTurns(int $conversationId): array
    {
        $changes = $this->db->select(
            'SELECT c.id, c.turn_id, c.title, c.summary, c.status, c.commit_hash, c.created_at, c.decided_at, c.plan,
                    (SELECT n.id FROM changes n WHERE n.replaces = c.id ORDER BY n.id LIMIT 1) AS replaced_by
             FROM changes c WHERE c.conversation_id = ? ORDER BY c.id',
            [$conversationId]
        );
        $edits = $this->db->select(
            "SELECT id, started_at FROM turns WHERE conversation_id = ? AND phase = 'edit' ORDER BY id",
            [$conversationId]
        );
        $taken = [];

        foreach ($changes as $change) {
            if ($change['turn_id'] !== null) {
                $taken[(int) $change['turn_id']] = true;
            }
        }

        foreach ($changes as $i => $change) {
            // The plan as the owner agreed to it, not as the AI first wrote it: Try again after a
            // reload must not bring back a part or a file that was left out.
            $plan = (string) $change['plan'];
            $files = [];

            if (preg_match('/^The owner left these files out of the plan; do not change them: (.+)\.$/m', $plan, $left) === 1) {
                // A JSON list, or in older rows the names with a comma between them.
                $list = json_decode($left[1], true);
                $files = is_array($list) ? array_values(array_filter($list, 'is_string')) : explode(', ', $left[1]);
            }

            unset($changes[$i]['plan']);
            $changes[$i]['agreed'] = ['plan' => $plan, 'left_files' => $files];

            if ($change['turn_id'] !== null) {
                continue;
            }

            foreach ($edits as $edit) {
                if (!isset($taken[(int) $edit['id']]) && (int) $edit['started_at'] >= (int) $change['created_at']) {
                    $changes[$i]['turn_id'] = (int) $edit['id'];
                    $taken[(int) $edit['id']] = true;
                    break;
                }
            }
        }

        return array_reverse($changes);
    }

    /**
     * The text the agent wrote in one turn, read back from its transcript. At most the first
     * 2 MiB of the transcript is read and the reply is cut at 20,000 characters: a reopened
     * conversation is for reading, and the full transcript stays on the server.
     */
    private function turnReply(string $streamPath): string
    {
        if ($streamPath === '' || !is_file($streamPath)) {
            return '';
        }

        $reply = '';

        foreach ((new StreamLog($streamPath))->read(0, 2097152)['events'] as $event) {
            if (($event['kind'] ?? null) === 'claude' && is_array($event['event'] ?? null)) {
                $reply = TurnRunner::appendText($reply, TurnRunner::assistantTextFrom($event['event']));
            }
        }

        return mb_substr($reply, 0, 20000);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function savedList(array $payload): array
    {
        return [
            'saved' => array_map(
                static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'body' => (string) $row['body'],
                ],
                $this->db->select(
                    'SELECT id, title, body FROM saved_requests WHERE user_id = ? ORDER BY title COLLATE NOCASE, id',
                    [(int) ($payload['user_id'] ?? 0)]
                )
            ),
            'max' => self::SAVED_MAX,
        ];
    }

    /**
     * Keep a request to send again. The title is the request's first words unless one is given.
     * Each person keeps at most SAVED_MAX; the same words twice are kept once.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function savedSave(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $body = trim(self::cleanNotes((string) ($payload['body'] ?? '')));

        if ($body === '') {
            throw new UserFacingException('Type the request first, then save it.');
        }

        if (mb_strlen($body) > self::SAVED_BODY_MAX) {
            throw new UserFacingException('That request is too long to save: at most ' . self::SAVED_BODY_MAX . ' characters.');
        }

        $existing = $this->db->selectOne('SELECT id FROM saved_requests WHERE user_id = ? AND body = ?', [$userId, $body]);

        if ($existing === null) {
            $count = (int) ($this->db->selectOne('SELECT COUNT(*) AS c FROM saved_requests WHERE user_id = ?', [$userId])['c'] ?? 0);

            if ($count >= self::SAVED_MAX) {
                throw new UserFacingException('You have ' . self::SAVED_MAX . ' saved requests. Delete one to save another.');
            }

            $title = self::changeTitle((string) ($payload['title'] ?? ''), $body);
            $this->db->execute(
                'INSERT INTO saved_requests (user_id, title, body, created_at) VALUES (?, ?, ?, ?)',
                [$userId, mb_substr($title, 0, 80), $body, $this->clock->now()]
            );
        }

        return $this->savedList($payload);
    }

    /**
     * New words for a saved request, kept in its place. The title follows the new words. Only the
     * person who saved it can change it; the same words as another of theirs are refused.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function savedUpdate(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $id = (int) ($payload['saved_id'] ?? 0);
        $body = trim(self::cleanNotes((string) ($payload['body'] ?? '')));

        if ($this->db->selectOne('SELECT id FROM saved_requests WHERE id = ? AND user_id = ?', [$id, $userId]) === null) {
            throw new UserFacingException('That saved request is not there any more.');
        }

        if ($body === '') {
            throw new UserFacingException('Type the request first, then save it.');
        }

        if (mb_strlen($body) > self::SAVED_BODY_MAX) {
            throw new UserFacingException('That request is too long to save: at most ' . self::SAVED_BODY_MAX . ' characters.');
        }

        if ($this->db->selectOne('SELECT id FROM saved_requests WHERE user_id = ? AND body = ? AND id <> ?', [$userId, $body, $id]) !== null) {
            throw new UserFacingException('You have already saved those words.');
        }

        $this->db->execute(
            'UPDATE saved_requests SET title = ?, body = ? WHERE id = ? AND user_id = ?',
            [mb_substr(self::changeTitle('', $body), 0, 80), $body, $id, $userId]
        );

        return $this->savedList($payload);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function savedDelete(array $payload): array
    {
        // The owner check is in the WHERE clause: another person's saved request is untouched.
        $this->db->execute(
            'DELETE FROM saved_requests WHERE id = ? AND user_id = ?',
            [(int) ($payload['saved_id'] ?? 0), (int) ($payload['user_id'] ?? 0)]
        );

        return $this->savedList($payload);
    }

    /**
     * A conversation as Markdown: each request, the reply, and the changes it made with their
     * state and files (relative to the website). No upload contents, no server paths, no
     * tokens: only what the person already sees in the drawer.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function conversationExport(array $payload): array
    {
        $shown = $this->conversationShow($payload);
        $conversation = $shown['conversation'];
        $at = static fn (?int $t): string => $t === null ? '' : gmdate('j M Y H:i', $t) . ' UTC';
        $words = [
            'proposed' => 'Waiting for review', 'applied' => 'Published', 'rejected' => 'Rejected',
            'reverted' => 'Undone', 'revert_conflict' => 'Undo refused', 'refused' => 'Refused',
        ];

        $out = '# ' . str_replace(["\r", "\n"], ' ', (string) $conversation['title']) . "\n\n"
            . 'Exported from Webgentic Local on ' . $at($this->clock->now())
            . '. Started ' . $at((int) $conversation['created_at']) . ".\n";

        foreach ($shown['turns'] as $turn) {
            $out .= "\n## " . ($turn['phase'] === 'edit' ? 'Editing step' : 'Request') . ', ' . $at($turn['started_at']) . "\n\n";

            if ($turn['phase'] !== 'edit') {
                $out .= '> ' . str_replace("\n", "\n> ", trim((string) $turn['prompt'])) . "\n\n";
            }

            foreach ($turn['attachments'] as $file) {
                $out .= '- Attached: ' . (string) ($file['name'] ?? 'a file') . "\n";
            }

            $reply = trim((string) $turn['reply']);
            $out .= ($reply !== '' ? $reply . ($turn['recorded'] === 1 ? "\n\n" . RecordedAnswers::MARK . '.' : '') : '_No reply: ' . ($turn['failure_reason'] ?? $turn['status']) . '_') . "\n";
        }

        $changes = $shown['changes'];

        if ($changes !== []) {
            $out .= "\n## Changes\n";

            foreach (array_reverse($changes) as $change) {
                $files = $this->db->select('SELECT path, operation FROM change_files WHERE change_id = ? ORDER BY path', [(int) $change['id']]);
                $out .= "\n### " . (string) ($change['title'] ?? 'Change') . ' (' . ($words[(string) $change['status']] ?? (string) $change['status']) . ")\n\n";

                if (trim((string) ($change['summary'] ?? '')) !== '') {
                    $out .= $this->recordedLine($change['turn_id']) . trim((string) $change['summary']) . "\n\n";
                }

                foreach ($files as $file) {
                    $out .= '- `' . str_replace('`', "'", (string) $file['path']) . '` (' . (string) $file['operation'] . ")\n";
                }
            }
        }

        // Nothing that could be a path on the server: the folders Webgentic keeps its data in
        // are replaced with a word, as everywhere else the browser is told something.
        $words = $this->pathWords();
        $out = str_replace(array_keys($words), array_values($words), $out);

        return [
            'name' => 'webgentic-conversation-' . (int) $conversation['id'] . '.md',
            'markdown' => $out,
        ];
    }

    // ------------------------------------- conversations, usage and checks --

    /**
     * Rename, pin or archive one of the caller's own conversations. Each field is optional;
     * at least one must be given. An archived conversation stays searchable and can be opened
     * and brought back; nothing in it is deleted.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function conversationUpdate(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $id = (int) $conversation['id'];
        $sets = [];
        $args = [];

        if (is_string($payload['title'] ?? null)) {
            $title = self::cleanTitle($payload['title']);

            if ($title === '') {
                throw new UserFacingException('Give the conversation a name.');
            }

            $sets[] = 'title = ?';
            $args[] = $title;
        }

        if (is_bool($payload['pinned'] ?? null)) {
            $sets[] = 'pinned = ?';
            $args[] = $payload['pinned'] ? 1 : 0;
        }

        if (is_bool($payload['archived'] ?? null)) {
            $sets[] = 'archived_at = ?';
            $args[] = $payload['archived'] ? $this->clock->now() : null;
        }

        if ($sets === []) {
            throw new UserFacingException('Nothing to change.');
        }

        $args[] = $id;
        $args[] = (int) ($payload['user_id'] ?? 0);
        $this->db->execute('UPDATE conversations SET ' . implode(', ', $sets) . ' WHERE id = ? AND user_id = ?', $args);

        $row = $this->db->selectOne(
            'SELECT id, title, created_at, updated_at, pinned, archived_at FROM conversations WHERE id = ?',
            [$id]
        );

        return ['conversation' => $row];
    }

    /** A conversation name: one line, no control characters, at most 200 characters. */
    public static function cleanTitle(string $title): string
    {
        $title = (string) preg_replace('/[\p{C}\s]+/u', ' ', $title);

        return mb_substr(trim($title), 0, 200);
    }
}
