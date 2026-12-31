<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Attach\ConversationFiles;
use Webgentic\Local\Attach\FilePolicy;
use Webgentic\Local\Picture\Maker;

/**
 * Making a picture from words, with the operator's own OpenAI or Google key.
 *
 * Off until root runs `wgl images:connect`. The key is in a mode-600 file of the service's user, like the
 * key for pull requests: no route sets it and no answer holds it. A press starts `wgl image` in a process of
 * its own, because a picture takes up to a minute, and the window asks how far it is.
 *
 * The picture becomes an upload of the person who asked, checked by the same rules as a file from their
 * computer. From there it is an attached file: it reaches the website only in a draft somebody publishes.
 *
 * Part of Handler.
 */
trait ImageTools
{
    /** After this long a process that said nothing has died. */
    private static int $imagePatience = 240;

    /** Pictures in a day for the whole install, unless the operator said another number. Each one costs money. */
    private const IMAGES_A_DAY = 50;

    private ?\Closure $imageTransport = null;

    /** For tests: answers in place of the service. See Maker. */
    public function useImageTransport(?\Closure $transport): void
    {
        $this->imageTransport = $transport;
    }

    private function imageKeyFile(): string
    {
        return rtrim($this->config->requireString('data_dir'), '/\\') . '/image-key';
    }

    /** @return array{service: string, key: string, model: string, a_day: int}|null */
    private function imageKey(): ?array
    {
        $kept = json_decode((string) @file_get_contents($this->imageKeyFile()), true);

        if (!is_array($kept) || !isset(Maker::SERVICES[$kept['service'] ?? '']) || !is_string($kept['key'] ?? null) || !is_string($kept['model'] ?? null)) {
            return null;
        }

        return ['service' => (string) $kept['service'], 'key' => $kept['key'], 'model' => $kept['model'], 'a_day' => (int) ($kept['a_day'] ?? self::IMAGES_A_DAY)];
    }

    /**
     * What is connected, without the key.
     *
     * @return array{name: string, model: string, a_day: int}|null
     */
    public function imageService(): ?array
    {
        $kept = $this->imageKey();

        return $kept === null ? null : ['name' => Maker::SERVICES[$kept['service']]['name'], 'model' => $kept['model'], 'a_day' => $kept['a_day']];
    }

    /**
     * Keep a key, after asking the service whether it is one. Only from the command line.
     *
     * @return array{name: string, model: string, a_day: int}
     */
    public function connectImages(string $service, string $key, string $model, int $aDay): array
    {
        if (!isset(Maker::SERVICES[$service])) {
            throw new UserFacingException('Name the service: wgl images:connect openai, or wgl images:connect google.');
        }

        if ($key === '' || strlen($key) > 500 || preg_match('/[^\x21-\x7e]/', $key) === 1) {
            throw new UserFacingException('An API key is one line without spaces.');
        }

        $model = $model !== '' ? $model : Maker::SERVICES[$service]['model'];

        if (!Maker::isModel($model)) {
            throw new UserFacingException('That is not the name of a model.');
        }

        if ($aDay < 1 || $aDay > 1000) {
            throw new UserFacingException('--a-day is a number from 1 to 1000.');
        }

        $why = (new Maker($service, $key, $model, $this->imageTransport, 20))->refusesKey();

        if ($why !== null) {
            throw new UserFacingException($why . ' Nothing was changed.');
        }

        $file = $this->imageKeyFile();
        $new = $file . '.' . bin2hex(random_bytes(6));
        $old = umask(0077);

        try {
            if (@file_put_contents($new, json_encode(['service' => $service, 'key' => $key, 'model' => $model, 'a_day' => $aDay], JSON_UNESCAPED_SLASHES) . "\n") === false || !@chmod($new, 0600) || !@rename($new, $file)) {
                @unlink($new);

                throw new UserFacingException('The key could not be kept in the data directory.');
            }
        } finally {
            umask($old);
        }

        $this->audit('cli', 'images.connected', $service, $model, 'cli');

        return $this->imageService() ?? throw new UserFacingException('The key could not be read back from the data directory.');
    }

    public function disconnectImages(): bool
    {
        $had = is_file($this->imageKeyFile());

        if ($had && !@unlink($this->imageKeyFile())) {
            throw new UserFacingException('The key could not be deleted from the data directory.');
        }

        if ($had) {
            $this->audit('cli', 'images.disconnected', '', '', 'cli');
        }

        return $had;
    }

    /**
     * Start one picture for the person who asks.
     *
     * @param array<string, mixed> $payload words, shape: wide|square|tall
     * @return array<string, mixed>
     */
    private function imageMake(array $payload): array
    {
        $kept = $this->imageKey();

        if ($kept === null) {
            throw new UserFacingException('Image generation is not connected. On the server: wgl images:connect openai (or google).');
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        $words = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', is_string($payload['words'] ?? null) ? $payload['words'] : ''));
        $shape = (string) ($payload['shape'] ?? '');

        if ($words === '' || mb_strlen($words) > Maker::MAX_WORDS) {
            throw new UserFacingException('Describe the image in 1 to ' . Maker::MAX_WORDS . ' characters.');
        }

        if (!isset(Maker::SHAPES[$shape])) {
            throw new UserFacingException('Choose wide, square or tall.');
        }

        $now = $this->clock->now();
        $this->db->execute('DELETE FROM images WHERE created_at < ?', [$now - 30 * 86400]);
        // One statement, so two presses at once cannot both pass the limit or both be at work.
        $made = $this->db->execute(
            "INSERT INTO images (user_id, service, words, shape, state, created_at)
             SELECT ?, ?, ?, ?, 'making', ?
             WHERE (SELECT COUNT(*) FROM images WHERE created_at > ?) < CAST(? AS INTEGER)
               AND NOT EXISTS (SELECT 1 FROM images WHERE user_id = ? AND state = 'making' AND created_at > ?)",
            [$userId, $kept['service'], $words, $shape, $now, $now - 86400, $kept['a_day'], $userId, $now - self::$imagePatience]
        );

        if ($made !== 1) {
            $today = (int) ($this->db->selectOne('SELECT COUNT(*) AS c FROM images WHERE created_at > ?', [$now - 86400])['c'] ?? 0);

            throw new UserFacingException($today >= $kept['a_day']
                ? 'The limit of ' . $kept['a_day'] . ' images in 24 hours is reached. The owner can raise it on the server.'
                : 'One image is being made for you already. Wait for it, then ask for the next.');
        }

        $id = $this->db->lastInsertId();
        $user = $this->users->findById($userId);
        $this->audit($user === null ? 'unknown' : (string) $user['email'], 'image.make', (string) $id, Maker::SERVICES[$kept['service']]['name'], (string) ($payload['ip'] ?? ''));

        if (!$this->launchWgl(['image', '--worker', (string) $id])) {
            $this->imageEnds($id, 'failed', 'It could not be started. The server log has the detail.');
        }

        return $this->imageState($userId, $id);
    }

    /**
     * How far a picture of this person is.
     *
     * @param array<string, mixed> $payload image_id
     * @return array<string, mixed>
     */
    private function imageLook(array $payload): array
    {
        return $this->imageState((int) ($payload['user_id'] ?? 0), (int) ($payload['image_id'] ?? 0));
    }

    /** @return array<string, mixed> */
    private function imageState(int $userId, int $id): array
    {
        $row = $this->db->selectOne('SELECT * FROM images WHERE id = ? AND user_id = ?', [$id, $userId]);

        if ($row === null) {
            throw new UserFacingException('There is no such image.');
        }

        if ($row['state'] === 'making' && (int) $row['created_at'] < $this->clock->now() - self::$imagePatience) {
            $this->imageEnds($id, 'failed', 'It took too long and was stopped. Try again.');
            $row = $this->db->selectOne('SELECT * FROM images WHERE id = ?', [$id]) ?? $row;
        }

        $state = ['id' => $id, 'state' => (string) $row['state'], 'error' => (string) $row['error'], 'upload' => null];

        if ($row['state'] !== 'ready') {
            return $state;
        }

        $record = $this->uploads()->find($userId, (string) $row['upload_id']);
        $file = $record['results'][0] ?? null;

        // Sent with a message, or cleared away after two days.
        if ($record === null || $file === null) {
            return ['state' => 'gone'] + $state;
        }

        $path = $this->uploads()->ownerDir($userId) . '/' . basename((string) $file['file']);
        $bytes = $file['bytes'] <= ConversationFiles::MAX_PREVIEW_BYTES ? @file_get_contents($path) : false;
        $type = is_string($bytes) ? FilePolicy::imageType(substr($bytes, 0, 16)) : null;

        return ['upload' => [
            'id' => (string) $record['id'], 'name' => (string) $file['display_name'], 'bytes' => (int) $file['bytes'],
            'picture' => $type === null ? null : 'data:' . $type . ';base64,' . base64_encode((string) $bytes),
        ]] + $state;
    }

    /** Make the picture. Called by `wgl image --worker`, in the process imageMake() started. */
    public function runImage(int $id): void
    {
        // Taken in one statement, so a picture is asked and paid for once.
        if ($this->db->execute("UPDATE images SET taken = 1 WHERE id = ? AND state = 'making' AND taken = 0", [$id]) !== 1) {
            return;
        }

        $row = (array) $this->db->selectOne('SELECT * FROM images WHERE id = ?', [$id]);
        $kept = $this->imageKey();
        $uploadId = '';

        try {
            if ($kept === null) {
                throw new RuntimeException('Image generation was switched off meanwhile.');
            }

            // The person was told which service gets the words.
            if ($kept['service'] !== $row['service']) {
                throw new RuntimeException('Images are made by another service now. Reload the page and ask again.');
            }

            $bytes = (new Maker($kept['service'], $kept['key'], $kept['model'], $this->imageTransport))->make((string) $row['words'], (string) $row['shape']);
            $uploadId = $this->keepImage((int) $row['user_id'], (string) $row['words'], $bytes);

            // Too late: the person was told it had failed, so nothing leads to this file any more.
            if (!$this->imageEnds($id, 'ready', '', $uploadId)) {
                $this->uploads()->discard((int) $row['user_id'], $uploadId);
            }
        } catch (\PDOException $e) {
            $this->logger->error('An image failed', ['image' => $id, 'error' => $e->getMessage()]);
            $this->imageEnds($id, 'failed', 'Something went wrong. The server log has the detail.');
        } catch (RuntimeException $e) {
            $this->logger->info('An image was not made', ['image' => $id, 'error' => $e->getMessage()]);
            $this->imageEnds($id, 'failed', $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('An image failed', ['image' => $id, 'error' => $e->getMessage()]);
            $this->imageEnds($id, 'failed', 'Something went wrong. The server log has the detail.');
        }
    }

    /** The bytes as a finished upload of this person, judged like any file somebody attaches. */
    private function keepImage(int $userId, string $words, string $bytes): string
    {
        $type = FilePolicy::imageType(substr($bytes, 0, 16));

        // Not only its first bytes: it has a width and a height too.
        if ($type === null || @getimagesizefromstring($bytes) === false) {
            throw new RuntimeException('What came back is not an image, so it was not kept.');
        }

        $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(mb_substr($words, 0, 48))), '-');
        $store = $this->uploads();
        $id = $store->begin($userId, ($name === '' ? 'image' : $name) . '.' . ($type === 'image/jpeg' ? 'jpg' : substr($type, 6)), strlen($bytes), $type)['upload_id'];

        try {
            $last = ['accepted' => []];

            for ($at = 0; $at < strlen($bytes); $at += Protocol::MAX_PIECE_BYTES) {
                $last = $store->piece($userId, $id, $at, substr($bytes, $at, Protocol::MAX_PIECE_BYTES));
            }

            if (count($last['accepted']) !== 1) {
                throw new RuntimeException('The image did not pass the check for attached files, so it was not kept.');
            }
        } catch (\Throwable $e) {
            $store->discard($userId, $id);

            throw $e;
        }

        return $id;
    }

    /** Only one that is still being made can end, so a late answer never changes what the person was told. */
    private function imageEnds(int $id, string $state, string $error, string $uploadId = ''): bool
    {
        return $this->db->execute(
            "UPDATE images SET state = ?, error = ?, upload_id = ?, ended_at = ? WHERE id = ? AND state = 'making'",
            [$state, $error, $uploadId, $this->clock->now(), $id]
        ) === 1;
    }
}
