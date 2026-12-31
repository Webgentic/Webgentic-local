<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * The to do list: jobs a person means to ask for later. Each person's own; nothing here starts
 * the AI or changes the site. Part of Handler.
 */
trait TodoTools
{
    /** The most jobs one person keeps, and the longest one. */
    public const TODO_MAX = 100;
    public const TODO_BODY_MAX = 2000;

    /** A finished job is shown for this long, then left out. */
    private const TODO_KEEP_DONE = 30 * 86400;

    /**
     * Jobs to do in the order they were added, then the finished ones, newest first.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function todoList(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $rows = $this->db->select(
            'SELECT id, body, page, spot, spot_words, created_at, done_at FROM todos
             WHERE user_id = ? AND (done_at IS NULL OR done_at > ?)
             ORDER BY done_at IS NOT NULL, CASE WHEN done_at IS NULL THEN id ELSE -done_at END, id',
            [$userId, $this->clock->now() - self::TODO_KEEP_DONE]
        );

        return [
            'todos' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'body' => (string) $row['body'],
                'page' => (string) ($row['page'] ?? ''),
                'spot' => (string) ($row['spot'] ?? ''),
                'spot_words' => (string) ($row['spot_words'] ?? ''),
                'created_at' => (int) $row['created_at'],
                'done' => $row['done_at'] !== null,
            ], $rows),
            'max' => self::TODO_MAX,
        ];
    }

    /**
     * Keep some jobs. One already on the list, not done, is not kept twice.
     *
     * @param array<string, mixed> $payload jobs (list of words), page (where it was thought of),
     *        spot and spot_words (the part of the page it is about: its selector, and how its words start)
     * @return array<string, mixed>
     */
    private function todoAdd(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $page = self::oneLine($payload['page'] ?? null, 300);
        $spot = self::oneLine($payload['spot'] ?? null, 700);
        $jobs = [];

        // Only what a selector is made of.
        if (!str_starts_with($page, '/') || preg_match('/^[\w\s.#>:()\-]{1,700}$/D', $spot) !== 1) {
            $spot = '';
        }

        foreach (is_array($payload['jobs'] ?? null) ? $payload['jobs'] : [] as $job) {
            $body = self::todoWords($job);

            if ($body !== '') {
                $jobs[] = $body;
            }
        }

        if ($jobs === []) {
            throw new UserFacingException('Write the job first.');
        }

        $open = array_map('strval', array_column(
            $this->db->select('SELECT body FROM todos WHERE user_id = ? AND done_at IS NULL', [$userId]),
            'body'
        ));
        $new = array_values(array_diff(array_unique($jobs), $open));

        if (count($open) + count($new) > self::TODO_MAX) {
            throw new UserFacingException('A to do list holds ' . self::TODO_MAX . ' jobs. Finish or remove some first.');
        }

        foreach ($new as $body) {
            $this->db->execute(
                'INSERT INTO todos (user_id, body, page, spot, spot_words, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $userId,
                    $body,
                    str_starts_with($page, '/') ? $page : null,
                    $spot === '' ? null : $spot,
                    $spot === '' ? null : self::oneLine($payload['spot_words'] ?? null, 160),
                    $this->clock->now(),
                ]
            );
        }

        return $this->todoList($payload) + ['added' => count($new)];
    }

    /**
     * Tick a job off, put it back, or change its words.
     *
     * @param array<string, mixed> $payload todo_id, done (bool|null), body (string|null)
     * @return array<string, mixed>
     */
    private function todoUpdate(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $id = (int) ($payload['todo_id'] ?? 0);

        if ($this->db->selectOne('SELECT id FROM todos WHERE id = ? AND user_id = ?', [$id, $userId]) === null) {
            throw new UserFacingException('That job is not on your list any more.');
        }

        if (is_bool($payload['done'] ?? null)) {
            $this->db->execute(
                'UPDATE todos SET done_at = ? WHERE id = ? AND user_id = ?',
                [$payload['done'] ? $this->clock->now() : null, $id, $userId]
            );
        }

        if (is_string($payload['body'] ?? null)) {
            $body = self::todoWords($payload['body']);

            if ($body === '') {
                throw new UserFacingException('Write the job first.');
            }

            $this->db->execute('UPDATE todos SET body = ? WHERE id = ? AND user_id = ?', [$body, $id, $userId]);
        }

        return $this->todoList($payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function todoDelete(array $payload): array
    {
        // The owner check is in the WHERE clause: another person's job is untouched.
        $this->db->execute(
            'DELETE FROM todos WHERE id = ? AND user_id = ?',
            [(int) ($payload['todo_id'] ?? 0), (int) ($payload['user_id'] ?? 0)]
        );

        return $this->todoList($payload);
    }

    /** What a person wrote, with nothing in it that cannot be seen. */
    private static function todoWords(mixed $value): string
    {
        $words = is_string($value) ? mb_scrub($value, 'UTF-8') : '';
        $words = (string) preg_replace('/[^\P{C}\n]+/u', ' ', str_replace("\r", '', $words));

        return mb_substr(trim($words), 0, self::TODO_BODY_MAX);
    }
}
