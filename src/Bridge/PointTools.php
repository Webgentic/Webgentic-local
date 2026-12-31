<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * Restore points: a named moment a person can go back to in one press. Nothing is copied.
 * Going back undoes every change published after the moment, newest first, the same way "Undo
 * back to here" does from a change. Each person's own; part of Handler.
 */
trait PointTools
{
    /** The most points one person keeps. */
    public const POINT_MAX = 20;

    /**
     * A person's points, newest first, each with how many published changes (not undone, not
     * themselves Undos) came after it ("Publish again" is one), so the list can say whether going back would do anything.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function pointList(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $rows = $this->db->select(
            'SELECT id, title, created_at FROM restore_points WHERE user_id = ? ORDER BY created_at DESC, id DESC',
            [$userId]
        );
        $points = [];

        foreach ($rows as $row) {
            $later = 0;

            foreach ($this->db->select("SELECT id FROM changes WHERE status = 'applied' AND decided_at > ?", [(int) $row['created_at']]) as $change) {
                [$on, $wasOn] = $this->onSince((int) $change['id'], (int) $row['created_at'], PHP_INT_MAX);
                $later += $on && !$wasOn ? 1 : 0;
            }

            $points[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'created_at' => (int) $row['created_at'],
                'later' => $later,
            ];
        }

        return ['points' => $points, 'max' => self::POINT_MAX];
    }

    /**
     * Name this moment. An empty name becomes "Restore point".
     *
     * @param array<string, mixed> $payload title
     * @return array<string, mixed>
     */
    private function pointAdd(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $title = self::oneLine($payload['title'] ?? null, 80);
        $title = $title === '' ? 'Restore point' : $title;
        $have = $this->db->selectOne('SELECT COUNT(*) AS n FROM restore_points WHERE user_id = ?', [$userId]);

        if ((int) ($have['n'] ?? 0) >= self::POINT_MAX) {
            throw new UserFacingException('You have ' . self::POINT_MAX . ' restore points, the most that are kept. Remove one to save another.');
        }

        $this->db->execute(
            'INSERT INTO restore_points (user_id, title, created_at) VALUES (?, ?, ?)',
            [$userId, $title, $this->clock->now()]
        );
        $this->audit('user:' . $userId, 'point.added', (string) $this->db->lastInsertId(), $title, (string) ($payload['ip'] ?? ''));

        return $this->pointList($payload);
    }

    /**
     * Forget a point. Only the person's own: the owner is checked in the WHERE clause.
     *
     * @param array<string, mixed> $payload point_id
     * @return array<string, mixed>
     */
    private function pointDelete(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $pointId = (int) ($payload['point_id'] ?? 0);
        $gone = $this->db->execute('DELETE FROM restore_points WHERE id = ? AND user_id = ?', [$pointId, $userId]);

        if ($gone > 0) {
            $this->audit('user:' . $userId, 'point.removed', (string) $pointId, '', (string) ($payload['ip'] ?? ''));
        }

        return $this->pointList($payload);
    }

    /**
     * Go back to a point: undo what was published after it. Same answer as change.undo_since,
     * and it stops in the same places (someone else's change, an Undo of an older change).
     *
     * @param array<string, mixed> $payload point_id, dry_run
     * @return array<string, mixed>
     */
    private function pointRestore(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $pointId = (int) ($payload['point_id'] ?? 0);
        $point = $this->db->selectOne('SELECT id, title, created_at FROM restore_points WHERE id = ? AND user_id = ?', [$pointId, $userId]);

        if ($point === null) {
            throw new UserFacingException('That restore point is not there any more.');
        }

        $at = (int) $point['created_at'];
        // Only changes decided after this second: one in the same second cannot be told apart.
        $result = $this->undoPublishedAfter($at, PHP_INT_MAX, $payload);

        if ($result['planned'] === [] && $result['stopped_at'] === null) {
            $result['reason'] = 'Nothing has been published since then.';
        } elseif (($payload['dry_run'] ?? false) !== true && $result['undone'] !== []) {
            $this->audit('user:' . $userId, 'point.restored', (string) $pointId, count($result['undone']) . ' undone', (string) ($payload['ip'] ?? ''));
        }

        return $result;
    }
}
