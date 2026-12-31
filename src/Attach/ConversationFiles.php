<?php

declare(strict_types=1);

namespace Webgentic\Local\Attach;

use Webgentic\Local\Bridge\UserFacingException;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Support\Clock;

/**
 * The files attached to a conversation: where they live and what the database says about them.
 *
 * Each conversation has a folder of its own under `files_root`, outside the website and outside
 * the data directory, mode 0700. A file in it is named `a<attachment id>.<ext>` after the row
 * that describes it, never after anything the person typed. A Word file also has a text copy,
 * `a<id>.docx.txt`, which is what the agent reads.
 *
 * The agent may read the folder of the conversation it is working in, and nothing else here
 * (see Agent\Sandbox and bin/wgl-guard). It cannot change a file in it. A picture or PDF reaches
 * the website only when the agent asks for it to be copied into the proposed change, which the
 * owner then reads and approves like any other change.
 *
 * @phpstan-import-type Result from UploadStore
 * @phpstan-type Chip array{
 *     id: int,
 *     ref: string,
 *     name: string,
 *     kind: string,
 *     bytes: int,
 *     available: bool
 * }
 */
final class ConversationFiles
{
    /** The largest picture the preview verb returns: 2.5 MiB. */
    public const MAX_PREVIEW_BYTES = 2621440;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private string $root
    ) {
        $this->root = rtrim($root, '/\\');
    }

    /** The folder for one conversation. It may not exist yet. */
    public function dir(int $conversationId): string
    {
        return $this->root . '/c-' . $conversationId;
    }

    /**
     * Move the files of finished uploads into the conversation and record them.
     *
     * Call it inside the transaction that creates the turn. If anything fails, the files that
     * were already moved are put back and the exception goes on, so the person's uploads are
     * still waiting and can be sent again.
     *
     * A zip that held several files has one entry in $uploads and one attachment for each file.
     *
     * @param string $ownerDir Where the uploads' files are now.
     * @param list<array{results: list<Result>}> $uploads
     * @return list<array{id: int, ref: string, name: string, kind: string, bytes: int}>
     */
    public function claim(int $conversationId, int $turnId, int $userId, string $ownerDir, array $uploads): array
    {
        $dir = $this->ensureDir($conversationId);
        $moved = [];
        $created = [];

        try {
            foreach ($uploads as $upload) {
                foreach ($upload['results'] as $result) {
                    $from = rtrim($ownerDir, '/\\') . '/' . $result['file'];
                    $textFrom = $result['text_file'] === null
                        ? null
                        : rtrim($ownerDir, '/\\') . '/' . $result['text_file'];

                    if (!is_file($from) || ($textFrom !== null && !is_file($textFrom))) {
                        throw new UserFacingException(
                            $result['display_name'] . ' is no longer on the server (attach it again)'
                        );
                    }

                    $ref = 'A' . $this->nextNumber($conversationId);

                    $this->db->execute(
                        'INSERT INTO attachments
                            (conversation_id, turn_id, user_id, ref, display_name, stored_name, text_name,
                             ext, kind, bytes, sha256, created_at)
                         VALUES (?, ?, ?, ?, ?, \'\', NULL, ?, ?, ?, ?, ?)',
                        [
                            $conversationId, $turnId, $userId, $ref, $result['display_name'],
                            $result['ext'], $result['kind'], $result['bytes'], $result['sha256'], $this->clock->now(),
                        ]
                    );
                    $id = $this->db->lastInsertId();

                    $stored = 'a' . $id . '.' . $result['ext'];
                    $text = $textFrom === null ? null : $stored . '.txt';

                    foreach ([[$from, $stored], [$textFrom, $text]] as [$source, $name]) {
                        if ($source === null || $name === null) {
                            continue;
                        }

                        if (!@rename($source, $dir . '/' . $name)) {
                            throw new UserFacingException(
                                'The server could not store ' . $result['display_name'] . '.'
                            );
                        }

                        $moved[] = [$source, $dir . '/' . $name];
                    }

                    $this->db->execute(
                        'UPDATE attachments SET stored_name = ?, text_name = ? WHERE id = ?',
                        [$stored, $text, $id]
                    );
                    $created[] = [
                        'id' => $id,
                        'ref' => $ref,
                        'name' => $result['display_name'],
                        'kind' => $result['kind'],
                        'bytes' => $result['bytes'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            foreach (array_reverse($moved) as [$source, $target]) {
                @rename($target, $source);
            }

            throw $e;
        }

        return $created;
    }

    /**
     * The attachments of each turn of a conversation, for showing in its history.
     *
     * Never a path or a stored name: the browser gets an id, the reference the agent uses, the
     * person's own file name, the kind, the size and whether the file is still on disk.
     *
     * @return array<int, list<Chip>> By turn id.
     */
    public function byTurn(int $conversationId): array
    {
        $grouped = [];
        $dir = $this->dir($conversationId);

        foreach (
            $this->db->select(
                'SELECT id, turn_id, ref, display_name, kind, bytes, stored_name, removed_at
             FROM attachments WHERE conversation_id = ? ORDER BY id',
                [$conversationId]
            ) as $row
        ) {
            $grouped[(int) $row['turn_id']][] = [
                'id' => (int) $row['id'],
                'ref' => (string) $row['ref'],
                'name' => (string) $row['display_name'],
                'kind' => (string) $row['kind'],
                'bytes' => (int) $row['bytes'],
                'available' => $row['removed_at'] === null
                    && self::isPlainFile($dir . '/' . (string) $row['stored_name']),
            ];
        }

        return $grouped;
    }

    /**
     * What the agent is told about: the attachments still on disk, with the path of the file it
     * should read. For a Word file that is the text copy.
     *
     * @return list<array{ref: string, name: string, kind: string, path: string}>
     */
    public function listing(int $conversationId): array
    {
        $dir = $this->dir($conversationId);
        $listed = [];

        foreach (
            $this->db->select(
                'SELECT ref, display_name, kind, stored_name, text_name FROM attachments
             WHERE conversation_id = ? AND removed_at IS NULL ORDER BY id',
                [$conversationId]
            ) as $row
        ) {
            $name = $row['text_name'] === null ? (string) $row['stored_name'] : (string) $row['text_name'];

            if ($name === '' || !self::isPlainFile($dir . '/' . $name)) {
                continue;
            }

            $listed[] = [
                'ref' => (string) $row['ref'],
                'name' => (string) $row['display_name'],
                'kind' => (string) $row['kind'],
                'path' => $dir . '/' . $name,
            ];
        }

        return $listed;
    }

    /**
     * One attachment of a conversation by its reference (`A1`), or null.
     *
     * @return array{id: int, kind: string, ext: string, name: string, path: string}|null The path
     *         is of the stored file, which is a regular file or the method returns null. The name is
     *         the one the person's file had.
     */
    public function byRef(int $conversationId, string $ref): ?array
    {
        $row = $this->db->selectOne(
            'SELECT id, kind, ext, display_name, stored_name FROM attachments
             WHERE conversation_id = ? AND ref = ? AND removed_at IS NULL',
            [$conversationId, $ref]
        );

        if ($row === null) {
            return null;
        }

        $path = $this->dir($conversationId) . '/' . (string) $row['stored_name'];

        if (!self::isPlainFile($path)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'ext' => (string) $row['ext'],
            'name' => (string) $row['display_name'],
            'path' => $path,
        ];
    }

    /**
     * A picture for the browser to show. Only the caller's own, only a picture, only a small one.
     *
     * @return array{type: string, data: string} The media type and the picture as base64.
     * @throws UserFacingException with `no longer available`, `too large to show here` or
     *                             `could not be shown`.
     */
    public function preview(int $userId, int $attachmentId): array
    {
        $row = $this->db->selectOne(
            'SELECT a.conversation_id, a.kind, a.stored_name, a.removed_at
             FROM attachments a JOIN conversations c ON c.id = a.conversation_id
             WHERE a.id = ? AND c.user_id = ?',
            [$attachmentId, $userId]
        );

        // Someone else's attachment answers exactly like one that is gone.
        if ($row === null || $row['removed_at'] !== null) {
            throw new UserFacingException('no longer available');
        }

        $path = $this->dir((int) $row['conversation_id']) . '/' . (string) $row['stored_name'];

        if (!self::isPlainFile($path)) {
            throw new UserFacingException('no longer available');
        }

        if ((string) $row['kind'] !== FilePolicy::KIND_IMAGE) {
            throw new UserFacingException('could not be shown');
        }

        if ((int) filesize($path) > self::MAX_PREVIEW_BYTES) {
            throw new UserFacingException('too large to show here');
        }

        $bytes = @file_get_contents($path);
        $type = is_string($bytes) ? FilePolicy::imageType(substr($bytes, 0, 16)) : null;

        // The kind was decided when the file arrived. Check the bytes again before they are
        // sent as a picture, so only one of the four picture types can ever be.
        if (!is_string($bytes) || $type === null) {
            throw new UserFacingException('could not be shown');
        }

        return ['type' => $type, 'data' => base64_encode($bytes)];
    }

    /**
     * Delete the files of attachments older than $keepDays whole days and mark them removed.
     * The rows stay, so the history still shows a chip, as a file that is no longer available.
     *
     * @return int How many attachments were removed.
     */
    public function expire(int $keepDays): int
    {
        $cutoff = $this->clock->now() - max(1, $keepDays) * 86400;
        $removed = 0;
        $conversations = [];

        foreach (
            $this->db->select(
                'SELECT id, conversation_id, stored_name, text_name FROM attachments
             WHERE removed_at IS NULL AND created_at < ?',
                [$cutoff]
            ) as $row
        ) {
            $dir = $this->dir((int) $row['conversation_id']);

            foreach ([(string) $row['stored_name'], (string) ($row['text_name'] ?? '')] as $name) {
                // Names were generated here, so anything with a separator is not ours to delete.
                if ($name !== '' && $name === basename($name)) {
                    @unlink($dir . '/' . $name);
                }
            }

            $this->db->execute(
                'UPDATE attachments SET removed_at = ? WHERE id = ?',
                [$this->clock->now(), (int) $row['id']]
            );
            $conversations[(int) $row['conversation_id']] = true;
            $removed++;
        }

        // An empty folder goes too. rmdir refuses a folder that still has something in it.
        foreach (array_keys($conversations) as $conversationId) {
            @rmdir($this->dir($conversationId));
        }

        return $removed;
    }

    // ----------------------------------------------------------------------- internals --

    /** Create the conversation's folder, mode 0700. */
    private function ensureDir(int $conversationId): string
    {
        $dir = $this->dir($conversationId);

        if (is_dir($dir)) {
            return $dir;
        }

        $old = umask(0077);

        try {
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new UserFacingException(
                    'Attached files cannot be stored on this server yet. The owner can check with: php bin/wgl doctor'
                );
            }
        } finally {
            umask($old);
        }

        return $dir;
    }

    /** The next number for a reference. Numbers of removed files are never used again. */
    private function nextNumber(int $conversationId): int
    {
        $row = $this->db->selectOne(
            'SELECT COALESCE(MAX(CAST(SUBSTR(ref, 2) AS INTEGER)), 0) + 1 AS next
             FROM attachments WHERE conversation_id = ?',
            [$conversationId]
        );

        return (int) ($row['next'] ?? 1);
    }

    /** A regular file, and not a link to one. */
    private static function isPlainFile(string $path): bool
    {
        return is_file($path) && !is_link($path);
    }
}
