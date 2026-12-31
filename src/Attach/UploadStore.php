<?php

declare(strict_types=1);

namespace Webgentic\Local\Attach;

use Webgentic\Local\Bridge\Protocol;
use Webgentic\Local\Bridge\UserFacingException;
use Webgentic\Local\Support\Clock;
use Webgentic\Local\Support\Json;

/**
 * Files on their way to a message: received in pieces, judged, and kept until a turn uses them.
 *
 * Each person has a folder of their own under `<data_dir>/uploads`, named by a hash of their
 * user id and a secret of this install, so one person's upload ids lead nowhere in another's
 * folder. An upload is a record (`<id>.json`) and a piece file (`<id>.part`) while it arrives.
 * When the last byte lands the file is judged by FilePolicy. What is kept stays in the same
 * folder under generated names, and the record lists it, until a turn picks it up (it moves into
 * the conversation's folder then) or it is discarded or too old.
 *
 * The upload id is 24 hex characters and is checked every time it is used, so it can never
 * name a path.
 *
 * @phpstan-type Result array{
 *     display_name: string,
 *     ext: string,
 *     kind: string,
 *     file: string,
 *     text_file: ?string,
 *     bytes: int,
 *     sha256: string
 * }
 * @phpstan-type Record array{
 *     id: string,
 *     user_id: int,
 *     name: string,
 *     size: int,
 *     type: string,
 *     received: int,
 *     status: string,
 *     created_at: int,
 *     results: list<Result>,
 *     refused: list<array{display_name: string, reason: string}>
 * }
 * @phpstan-type Progress array{
 *     received: int,
 *     complete: bool,
 *     accepted: list<array{name: string, kind: string, bytes: int}>,
 *     rejected: list<array{name: string, reason: string}>
 * }
 */
final class UploadStore
{
    /** Most uploads waiting to be sent, per person. */
    public const MAX_WAITING_FILES = 60;
    /** Most bytes waiting to be sent, per person: 1 GB. */
    public const MAX_WAITING_BYTES = 1073741824;
    /** An upload that has not been sent is removed after two days. */
    public const WAITING_SECONDS = 172800;

    private const ID_PATTERN = '/^[a-f0-9]{24}$/';

    private const OUT_OF_STEP = 'The upload got out of step. Remove the file and attach it again.';
    private const NOT_OPEN = 'This upload is no longer open. Remove the file and attach it again.';

    /**
     * @param string $dataDir The daemon's data directory. Uploads live in `uploads/` below it.
     * @param string $secret  A secret of this install, mixed into each person's folder name.
     *                        With none, the data directory's path is used.
     */
    public function __construct(
        private string $dataDir,
        private string $secret,
        private Clock $clock,
        private FilePolicy $policy
    ) {
        $this->dataDir = rtrim($dataDir, '/\\');
    }

    /** Whether a string can be an upload id. */
    public static function isId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * Start an upload.
     *
     * @param int    $size The whole file's size, in bytes. Pieces may never add up to more.
     * @param string $type The type the browser reports. A hint only.
     * @return array{upload_id: string, piece_bytes: int}
     * @throws UserFacingException when the file is empty or too large, or too many are waiting.
     */
    public function begin(int $userId, string $name, int $size, string $type): array
    {
        if ($size < 1) {
            throw new UserFacingException('That file is empty.');
        }

        if ($size > FilePolicy::MAX_FILE_BYTES) {
            throw new UserFacingException('That file is too large. The limit is 99 MB per file.');
        }

        $dir = $this->ownerDir($userId);
        $count = 0;
        $bytes = 0;

        foreach ($this->records($dir) as $record) {
            if ($record['status'] === 'open' || $record['status'] === 'ready') {
                $count++;
                $bytes += $record['size'];
            }
        }

        if ($count >= self::MAX_WAITING_FILES || $bytes + $size > self::MAX_WAITING_BYTES) {
            throw new UserFacingException('Too many files are waiting to be sent. Send or remove some first.');
        }

        $id = bin2hex(random_bytes(12));
        $record = [
            'id' => $id,
            'user_id' => $userId,
            'name' => FilePolicy::cleanName($name),
            'size' => $size,
            'type' => FilePolicy::cleanType($type),
            'received' => 0,
            'status' => 'open',
            'created_at' => $this->clock->now(),
            'results' => [],
            'refused' => [],
        ];

        $this->writePrivate($dir . '/' . $id . '.part', '');
        $this->saveRecord($dir, $record);

        return ['upload_id' => $id, 'piece_bytes' => Protocol::MAX_PIECE_BYTES];
    }

    /**
     * Add one piece to an upload. The last piece judges the whole file.
     *
     * @param int    $offset Where this piece starts. It must equal the bytes received so far.
     * @param string $bytes  The piece, raw (the bridge carries it as base64).
     * @return Progress
     * @throws UserFacingException for an unknown or closed upload, a piece out of order, an
     *                             empty or oversized piece, or more bytes than were declared.
     */
    public function piece(int $userId, string $id, int $offset, string $bytes): array
    {
        $record = $this->find($userId, $id);

        if ($record === null || $record['status'] !== 'open') {
            throw new UserFacingException(self::NOT_OPEN);
        }

        $length = strlen($bytes);
        $dir = $this->ownerDir($userId);
        $part = $dir . '/' . $id . '.part';

        clearstatcache(true, $part);

        // The record and the file must agree before anything is added: a piece that was only
        // half written, or a repeated piece, would otherwise leave a gap or a doubled stretch.
        if (
            $offset !== $record['received']
            || !is_file($part)
            || (int) filesize($part) !== $record['received']
        ) {
            throw new UserFacingException(self::OUT_OF_STEP);
        }

        if ($length < 1) {
            throw new UserFacingException('That part of the file was empty.');
        }

        if ($length > Protocol::MAX_PIECE_BYTES) {
            throw new UserFacingException('That part of the file was too big.');
        }

        if ($record['received'] + $length > $record['size']) {
            throw new UserFacingException(self::OUT_OF_STEP);
        }

        $handle = @fopen($part, 'ab');

        if ($handle === false || fwrite($handle, $bytes) !== $length) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new UserFacingException('The server could not store part of the file.');
        }

        fclose($handle);

        // PHP remembers a file's size from the last time it was asked. The size changed just now.
        clearstatcache(true, $part);
        $record['received'] += $length;

        if ($record['received'] < $record['size']) {
            $this->saveRecord($dir, $record);

            return ['received' => $record['received'], 'complete' => false, 'accepted' => [], 'rejected' => []];
        }

        return $this->finish($dir, $record, $part);
    }

    /**
     * Remove an upload that has not been sent, with everything kept from it.
     *
     * @return bool False when there is no such upload for this person. Asking twice is not an
     *              error, so a browser can clean up without knowing what the server did.
     */
    public function discard(int $userId, string $id): bool
    {
        $record = $this->find($userId, $id);

        if ($record === null) {
            return false;
        }

        $this->remove($this->ownerDir($userId), $record, true);

        return true;
    }

    /**
     * One upload of this person, or null.
     *
     * The id is checked against the pattern, and the folder is this person's own, so another
     * person's upload id finds nothing.
     *
     * @return Record|null
     */
    public function find(int $userId, string $id): ?array
    {
        if (!self::isId($id)) {
            return null;
        }

        return $this->load($this->ownerDir($userId) . '/' . $id . '.json');
    }

    /** The folder holding this person's uploads. It is created on first use. */
    public function ownerDir(int $userId): string
    {
        $secret = $this->secret !== '' ? $this->secret : $this->dataDir;
        $owner = substr(hash('sha256', 'wgl-up|' . $userId . '|' . $secret), 0, 32);
        $dir = $this->dataDir . '/uploads/' . $owner;

        if (!is_dir($dir)) {
            $old = umask(0077);

            try {
                if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                    throw new UserFacingException('The server could not prepare the upload.');
                }
            } finally {
                umask($old);
            }
        }

        return $dir;
    }

    /**
     * Forget a record after its files have been moved into a conversation. The files are not
     * touched.
     */
    public function release(int $userId, string $id): void
    {
        if (self::isId($id)) {
            @unlink($this->ownerDir($userId) . '/' . $id . '.json');
        }
    }

    /**
     * Delete uploads that were never sent and are older than two days, and any file in an
     * owner folder that has no record and is just as old.
     *
     * @return int How many uploads were removed.
     */
    public function pruneWaiting(): int
    {
        $root = $this->dataDir . '/uploads';
        $owners = is_dir($root) ? (scandir($root) ?: []) : [];
        $cutoff = $this->clock->now() - self::WAITING_SECONDS;
        $removed = 0;

        foreach ($owners as $owner) {
            $dir = $root . '/' . $owner;

            if ($owner === '.' || $owner === '..' || preg_match('/^[a-f0-9]{32}$/D', $owner) !== 1 || !is_dir($dir)) {
                continue;
            }

            $kept = [];

            foreach ($this->records($dir) as $record) {
                if ($record['created_at'] < $cutoff) {
                    $this->remove($dir, $record, true);
                    $removed++;
                } else {
                    $kept[$record['id']] = true;
                }
            }

            foreach (scandir($dir) ?: [] as $file) {
                if (preg_match('/^([a-f0-9]{24})(?:[.-]|$)/', $file, $match) !== 1 || isset($kept[$match[1]])) {
                    continue;
                }

                $path = $dir . '/' . $file;

                if (is_file($path) && (int) filemtime($path) < $cutoff) {
                    @unlink($path);
                }
            }
        }

        return $removed;
    }

    // ----------------------------------------------------------------------- internals --

    /**
     * The last piece has arrived: judge the file, keep what is allowed and close the upload.
     *
     * @param array<string, mixed> $record
     * @return Progress
     */
    private function finish(string $dir, array $record, string $part): array
    {
        try {
            $judged = $this->policy->judge(
                $part,
                (string) $record['type'],
                (string) $record['name'],
                $dir,
                $record['id'] . '-',
                true
            );
        } catch (\Throwable $e) {
            // Nothing is half kept: whatever the judge wrote is removed and the upload closed,
            // then the failure goes up to be logged.
            $this->remove($dir, $record, true);

            throw $e;
        }

        // The judge moves a file it keeps whole. Anything still here (a zip, or a refusal) goes.
        @unlink($part);

        $results = [];
        $accepted = [];

        foreach ($judged['accepted'] as $file) {
            $results[] = [
                'display_name' => $file['display_name'],
                'ext' => $file['ext'],
                'kind' => $file['kind'],
                'file' => basename($file['path']),
                'text_file' => $file['text_path'] === null ? null : basename($file['text_path']),
                'bytes' => $file['bytes'],
                'sha256' => $file['sha256'],
            ];
            $accepted[] = ['name' => $file['display_name'], 'kind' => $file['kind'], 'bytes' => $file['bytes']];
        }

        $record['status'] = $results === [] ? 'refused' : 'ready';
        $record['results'] = $results;
        $record['refused'] = $judged['refused'];
        $this->saveRecord($dir, $record);

        return [
            'received' => (int) $record['received'],
            'complete' => true,
            'accepted' => $accepted,
            'rejected' => array_map(
                static fn (array $r): array => ['name' => $r['display_name'], 'reason' => $r['reason']],
                $judged['refused']
            ),
        ];
    }

    /**
     * Delete an upload's files and, when $withRecord is set, its record.
     *
     * @param array<string, mixed> $record
     */
    private function remove(string $dir, array $record, bool $withRecord): void
    {
        $id = (string) $record['id'];

        if (!self::isId($id)) {
            return;
        }

        @unlink($dir . '/' . $id . '.part');

        foreach ((array) ($record['results'] ?? []) as $result) {
            foreach (['file', 'text_file'] as $key) {
                $name = is_array($result) ? ($result[$key] ?? null) : null;

                // A stored name is only ever a bare file name made by this class.
                if (is_string($name) && $name === basename($name) && str_starts_with($name, $id . '-')) {
                    @unlink($dir . '/' . $name);
                }
            }
        }

        if ($withRecord) {
            @unlink($dir . '/' . $id . '.json');
        }
    }

    /**
     * Every readable record in a person's folder.
     *
     * @return list<Record>
     */
    private function records(string $dir): array
    {
        $records = [];

        foreach (scandir($dir) ?: [] as $file) {
            if (preg_match('/^[a-f0-9]{24}\.json$/D', $file) !== 1) {
                continue;
            }

            $record = $this->load($dir . '/' . $file);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * @return Record|null
     */
    private function load(string $path): ?array
    {
        $json = is_file($path) ? @file_get_contents($path) : false;

        if (!is_string($json)) {
            return null;
        }

        try {
            $data = Json::decodeObject($json);
        } catch (\JsonException) {
            return null;
        }

        if (!isset($data['id']) || !is_string($data['id']) || !self::isId($data['id'])) {
            return null;
        }

        /** @var list<Result> $results */
        $results = is_array($data['results'] ?? null) ? array_values($data['results']) : [];
        /** @var list<array{display_name: string, reason: string}> $refused */
        $refused = is_array($data['refused'] ?? null) ? array_values($data['refused']) : [];

        return [
            'id' => $data['id'],
            'user_id' => (int) ($data['user_id'] ?? 0),
            'name' => (string) ($data['name'] ?? 'file'),
            'size' => (int) ($data['size'] ?? 0),
            'type' => (string) ($data['type'] ?? 'application/octet-stream'),
            'received' => (int) ($data['received'] ?? 0),
            'status' => (string) ($data['status'] ?? 'open'),
            'created_at' => (int) ($data['created_at'] ?? 0),
            'results' => $results,
            'refused' => $refused,
        ];
    }

    /** @param array<string, mixed> $record */
    private function saveRecord(string $dir, array $record): void
    {
        $this->writePrivate($dir . '/' . $record['id'] . '.json', Json::encode($record));
    }

    /** Write a file that only this user can read, replacing any earlier one in one step. */
    private function writePrivate(string $path, string $content): void
    {
        $old = umask(0077);

        try {
            $temporary = $path . '.tmp';

            if (file_put_contents($temporary, $content) === false || !rename($temporary, $path)) {
                @unlink($temporary);

                throw new UserFacingException('The server could not prepare the upload.');
            }

            @chmod($path, 0600);
        } finally {
            umask($old);
        }
    }
}
