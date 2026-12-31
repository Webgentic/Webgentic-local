<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\MonthReport;
use Webgentic\Local\Change\PreviewSafety;
use Webgentic\Local\Change\UnsafeStageException;
use Webgentic\Local\Notify\Webhook;
use Webgentic\Local\Support\Random;

/**
 * The people around a change who have no say in the code: a client asked to say yes, a team
 * told what happened, and a month's record for the person who pays.
 *
 *  - Share links: a secret address that shows a waiting change, in words, to someone without an
 *    account, and takes back "Looks good" or "Needs changes" with a comment. The link only ever
 *    reads: it shows words and plain lines, never code, and nothing it does reaches the site.
 *  - Notifications: a message to the owner's address (Slack, Teams, Discord, any webhook) when
 *    something happens. The address is set on the server (`wgl notify`), never from a browser,
 *    so a stolen session cannot point the daemon's requests anywhere. Off until it is set.
 *  - The monthly report: what changed in a month, as a page to print or send.
 *
 * Part of Handler.
 */
trait PeopleTools
{
    /** How long a share link works unless the person chooses otherwise. */
    public const SHARE_DAYS = 14;

    /** Links that may be open at once for one change. */
    public const SHARE_OPEN_MAX = 5;

    /** Answers one link takes: enough for a team, too few to fill the database. */
    public const SHARE_ANSWERS_MAX = 20;

    public const SHARE_COMMENT_MAX = 1000;

    /** The owner's notification address: Settings in the database, set by `wgl notify`. */
    private function notifyUrl(): string
    {
        $url = trim($this->setting('notify_url'));

        return $url !== '' ? $url : trim((string) $this->config->get('notify.url', ''));
    }

    /** The site's name in messages and on pages: its host name. */
    private function siteName(): string
    {
        $url = (string) $this->config->get('site_url', '');
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');

        return $host !== '' ? $host : 'the website';
    }

    private function interfaceUrl(): string
    {
        $base = rtrim((string) $this->config->get('base_url', ''), '/');

        if (preg_match('#^https?://#i', $base) !== 1) {
            return '';
        }

        // base_url is the address's origin; an install at /webgentic on the site's own address
        // lives under base_path, so a link without it would open the website, not the interface.
        $path = trim((string) $this->config->get('base_path', ''), '/');

        return $path === '' || str_ends_with($base, '/' . $path) ? $base : $base . '/' . $path;
    }

    /**
     * Queue a message for the owner's address. Nothing is queued when no address is set, so an
     * install without notifications keeps no outbox at all.
     *
     * @param array<string, mixed> $data
     */
    private function notify(string $event, string $text, array $data = []): void
    {
        $url = $this->notifyUrl();

        if ($url === '' || Webhook::validUrl($url) !== null) {
            return;
        }

        if (isset($data['change_id']) && $this->interfaceUrl() !== '') {
            $data['link'] = $this->interfaceUrl() . '/#change=' . (int) $data['change_id'];
            $text .= ' ' . $data['link'];
        }

        $body = json_encode(
            Webhook::payload($event, $text, $data, $this->siteName()),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        try {
            $now = $this->clock->now();
            $this->db->execute(
                'INSERT INTO outbox (event, body, created_at, next_at) VALUES (?, ?, ?, ?)',
                [$event, (string) $body, $now, $now]
            );
        } catch (\Throwable $e) {
            // A message is a courtesy: it never stops the publish or undo it reports.
            $this->logger->warn('A notification could not be queued', ['error' => $e->getMessage()]);
        }
    }

    /**
     * For `wgl notify`: the address messages go to, or '' to stop them. Only the command line
     * calls this; no verb sets it, so nothing reaching the daemon through the web tier can.
     *
     * @return string '' when it was stored, otherwise why it was refused.
     */
    public function setNotifyAddress(string $url): string
    {
        $url = trim($url);

        if ($url !== '') {
            $why = Webhook::validUrl($url);

            if ($why !== null) {
                return $why;
            }
        }

        $this->putSetting('notify_url', $url);

        if ($url === '') {
            $this->db->execute('DELETE FROM outbox WHERE sent_at IS NULL');
        }

        $this->audit('cli', 'settings.notify', '', $url === '' ? 'Notifications stopped.' : 'Notifications go to ' . Webhook::where($url) . '.', 'cli');

        return '';
    }

    /** @return array{url: string, to: string, waiting: int} */
    public function notifyState(): array
    {
        $url = $this->notifyUrl();
        $waiting = (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM outbox WHERE sent_at IS NULL')['n'] ?? 0);

        return ['url' => $url, 'to' => $url === '' ? '' : Webhook::where($url), 'waiting' => $waiting];
    }

    /**
     * For `wgl notify --test`: send one message now, straight away, and say what happened.
     *
     * @return array{ok: bool, status: int, error: string}
     */
    public function testNotify(?Webhook $webhook = null): array
    {
        $url = $this->notifyUrl();

        if ($url === '') {
            return ['ok' => false, 'status' => 0, 'error' => 'No address is set. Set one with: wgl notify <address>'];
        }

        return ($webhook ?? new Webhook())->send($url, Webhook::payload(
            'test',
            'A test message from Webgentic Local on ' . $this->siteName() . '. Notifications work.',
            [],
            $this->siteName()
        ));
    }

    /**
     * For `wgl report`: the month's report with every person's changes, as the owner sees it.
     *
     * @return array{name: string, html: string, count: int}
     */
    public function monthReport(string $month): array
    {
        return $this->changeReport(['month' => $month], true);
    }

    /**
     * Send what is due. A message is tried four times (now, then after 1, 5 and 30 minutes)
     * and then dropped, so a dead address does not fill the queue.
     *
     * @return array{sent: int, failed: int}
     */
    public function sendOutbox(?Webhook $webhook = null): array
    {
        $url = $this->notifyUrl();
        $now = $this->clock->now();
        $sent = 0;
        $failed = 0;

        if ($url === '') {
            return ['sent' => 0, 'failed' => 0];
        }

        $webhook ??= new Webhook();
        $waits = [60, 300, 1800];

        foreach ($this->db->select('SELECT * FROM outbox WHERE sent_at IS NULL AND next_at <= ? ORDER BY id LIMIT 10', [$now]) as $row) {
            $payload = json_decode((string) $row['body'], true);
            $result = $webhook->send($url, is_array($payload) ? $payload : []);
            $attempts = (int) $row['attempts'] + 1;

            if ($result['ok']) {
                $this->db->execute('UPDATE outbox SET sent_at = ?, attempts = ?, last_error = NULL WHERE id = ?', [$now, $attempts, (int) $row['id']]);
                $sent++;
                continue;
            }

            $failed++;
            $error = $result['error'] !== '' ? $result['error'] : 'HTTP ' . $result['status'];

            if ($attempts > count($waits)) {
                $this->db->execute('DELETE FROM outbox WHERE id = ?', [(int) $row['id']]);
                $this->logger->warn('A notification was dropped after four tries', ['event' => $row['event'], 'error' => $error]);
                continue;
            }

            $this->db->execute(
                'UPDATE outbox SET attempts = ?, next_at = ?, last_error = ? WHERE id = ?',
                [$attempts, $now + $waits[$attempts - 1], mb_substr($error, 0, 300), (int) $row['id']]
            );
        }

        $this->db->execute('DELETE FROM outbox WHERE sent_at IS NOT NULL AND sent_at < ?', [$now - 7 * 86400]);

        return ['sent' => $sent, 'failed' => $failed];
    }

    // ------------------------------------------------------------------ share --

    /**
     * Make a link that shows this waiting change to someone without an account.
     *
     * @param array<string, mixed> $payload change_id, days
     * @return array<string, mixed>
     */
    private function shareCreate(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $now = $this->clock->now();

        if ($change['status'] !== 'proposed') {
            throw new UserFacingException('Only a change waiting for review can be shared.');
        }

        if ($this->interfaceUrl() === '') {
            throw new UserFacingException('This install does not know its own address (base_url in the config), so it cannot make a link.');
        }

        $days = (int) ($payload['days'] ?? self::SHARE_DAYS);
        $days = max(1, min(30, $days === 0 ? self::SHARE_DAYS : $days));
        $open = (int) ($this->db->selectOne(
            'SELECT COUNT(*) AS n FROM shares WHERE change_id = ? AND revoked_at IS NULL AND expires_at > ?',
            [$changeId, $now]
        )['n'] ?? 0);

        if ($open >= self::SHARE_OPEN_MAX) {
            throw new UserFacingException('This change already has ' . self::SHARE_OPEN_MAX . ' open links. Stop one first.');
        }

        $token = Random::token(24);
        $this->db->execute(
            'INSERT INTO shares (change_id, token_hash, created_by, created_at, expires_at) VALUES (?, ?, ?, ?, ?)',
            [$changeId, hash('sha256', $token), (int) ($payload['user_id'] ?? 0), $now, $now + $days * 86400]
        );
        $shareId = $this->db->lastInsertId();
        $this->audit('user:' . (int) ($payload['user_id'] ?? 0), 'share.created', (string) $changeId, 'link ' . $shareId . ', ' . $days . ' days', (string) ($payload['ip'] ?? ''));

        // The secret is returned once. Only its hash is kept, so the list cannot show it again.
        return [
            'share_id' => $shareId,
            'url' => $this->interfaceUrl() . '/share/' . $token,
            'expires_at' => $now + $days * 86400,
        ] + $this->shareList($payload);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function shareRevoke(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $shareId = (int) ($payload['share_id'] ?? 0);
        $done = $this->db->execute(
            'UPDATE shares SET revoked_at = ? WHERE id = ? AND change_id = ? AND revoked_at IS NULL',
            [$this->clock->now(), $shareId, (int) $change['id']]
        );

        if ($done === 0) {
            throw new UserFacingException('That link is already stopped.');
        }

        $this->audit('user:' . (int) ($payload['user_id'] ?? 0), 'share.revoked', (string) $change['id'], 'link ' . $shareId, (string) ($payload['ip'] ?? ''));

        return $this->shareList($payload);
    }

    /**
     * A change's links and the answers they brought. Reading them marks the answers seen.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function shareList(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $now = $this->clock->now();

        $links = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'created_at' => (int) $row['created_at'],
            'expires_at' => (int) $row['expires_at'],
            'open' => $row['revoked_at'] === null && (int) $row['expires_at'] > $now,
            'views' => (int) $row['views'],
        ], $this->db->select('SELECT * FROM shares WHERE change_id = ? ORDER BY id DESC', [$changeId]));

        $answers = array_map(static fn (array $row): array => [
            'verdict' => (string) $row['verdict'],
            'name' => (string) $row['name'],
            'comment' => (string) $row['comment'],
            'at' => (int) $row['at'],
            'new' => $row['seen_at'] === null,
        ], $this->db->select('SELECT * FROM share_answers WHERE change_id = ? ORDER BY id DESC', [$changeId]));

        if (($payload['mark_seen'] ?? true) !== false) {
            $this->db->execute('UPDATE share_answers SET seen_at = ? WHERE change_id = ? AND seen_at IS NULL', [$now, $changeId]);
        }

        return ['links' => $links, 'answers' => $answers];
    }

    /**
     * The share row for a link's secret, while it works. Null for an unknown, stopped or old link.
     *
     * @return array<string, mixed>|null
     */
    private function openShare(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,64}$/D', $token) !== 1) {
            return null;
        }

        $row = $this->db->selectOne('SELECT * FROM shares WHERE token_hash = ?', [hash('sha256', $token)]);

        if ($row === null || $row['revoked_at'] !== null || (int) $row['expires_at'] <= $this->clock->now()) {
            return null;
        }

        return $row;
    }

    /**
     * What a share link shows, for a visitor with no account. Words only: the change's name,
     * its plain lines, the words before and after, and where on the site it is. No file names,
     * no code and no person's address.
     *
     * @param array<string, mixed> $payload token, count_view
     * @return array<string, mixed>
     */
    public function shareView(array $payload): array
    {
        $share = $this->openShare((string) ($payload['token'] ?? ''));

        if ($share === null) {
            return ['found' => false, 'site' => $this->siteName()];
        }

        $changeId = (int) $share['change_id'];
        $change = $this->db->selectOne('SELECT * FROM changes WHERE id = ?', [$changeId]);

        if ($change === null) {
            return ['found' => false, 'site' => $this->siteName()];
        }

        if (($payload['count_view'] ?? true) === true) {
            $this->db->execute('UPDATE shares SET views = views + 1 WHERE id = ?', [(int) $share['id']]);
        }

        $words = [];
        $pageText = json_decode((string) ($change['page_text'] ?? ''), true);

        foreach (is_array($pageText) ? $pageText : [] as $pair) {
            if (is_array($pair) && is_string($pair['before'] ?? null) && is_string($pair['after'] ?? null)) {
                $words[] = ['before' => $pair['before'], 'after' => $pair['after']];
            }
        }

        if ($change['status'] === 'proposed') {
            $stage = $this->stageFor($changeId);

            try {
                foreach (self::fileDiffs($this->diffsFor($changeId, $stage)) as $diff) {
                    if ($diff->isBinary || count($words) >= 30) {
                        continue;
                    }

                    try {
                        $before = $diff->operation === 'add' ? null : $stage->readLive($diff->path);
                        $after = $diff->operation === 'delete' ? null : $stage->readStaged($diff->path);
                    } catch (\RuntimeException) {
                        continue;
                    }

                    foreach (PreviewSafety::judge($diff->path, $before, $after)['text'] as $pair) {
                        if (is_array($pair) && is_string($pair['before'] ?? null) && is_string($pair['after'] ?? null)) {
                            $words[] = ['before' => $pair['before'], 'after' => $pair['after']];
                        }
                    }
                }
            } catch (UnsafeStageException) {
                $words = [];
            }
        }

        $page = $this->changePage($change);
        // Whoever holds the link has no account, so is not told what the site's files are called.
        $paths = array_map('strval', array_column($this->db->select('SELECT path FROM change_files WHERE change_id = ?', [$changeId]), 'path'));
        $unnamed = static fn (string $text): string => self::withoutFileNames($text, $paths);
        $pageTitle = $page === null ? '' : trim((string) ($page['title'] ?? ''));

        // With no title the page's address is the link's words, and an address can be a file's name.
        if ($page !== null && $pageTitle === '' && $unnamed((string) $page['path']) !== $page['path']) {
            $pageTitle = 'this page';
        }

        $answers = (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM share_answers WHERE share_id = ?', [(int) $share['id']])['n'] ?? 0);

        return [
            'found' => true,
            'site' => $this->siteName(),
            'site_url' => (string) $this->config->get('site_url', ''),
            'title' => $unnamed($this->titleOf($changeId)),
            'items' => array_map(static fn (array $item): array => ['text' => $unnamed((string) $item['text'])] + $item, self::storedItems($change['items'] ?? null)),
            'summary' => mb_substr($unnamed((string) $change['summary']), 0, 600),
            'recorded' => $this->isRecorded($change['turn_id'] ?? null) ? 1 : 0,
            'words' => array_slice($words, 0, 30),
            'page' => $page === null ? null : ['path' => $page['path'], 'title' => $unnamed($pageTitle)],
            'status' => (string) $change['status'],
            'decided_at' => $change['decided_at'] === null ? null : (int) $change['decided_at'],
            'expires_at' => (int) $share['expires_at'],
            'can_answer' => $change['status'] === 'proposed' && $answers < self::SHARE_ANSWERS_MAX,
        ];
    }

    /**
     * The same words with each file or folder name replaced by "a file": the change's own files,
     * and anything else written like one.
     *
     * @param list<string> $paths the files the change touches
     */
    private static function withoutFileNames(string $text, array $paths): string
    {
        $known = [];

        foreach ($paths as $path) {
            foreach ([$path, basename($path), dirname($path) . '/', dirname($path)] as $name) {
                // A name with no dot or slash is an ordinary word: "license", "header".
                if (strlen($name) > 2 && strpbrk($name, './') !== false) {
                    $known[] = $name;
                }
            }
        }

        usort($known, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $text = str_ireplace($known, 'a file', $text);
        $endings = 'php[0-9]?|phtml|inc|module|theme|install|tpl|twig|liquid|css|scss|sass|less|js|mjs|cjs|jsx|ts|tsx|vue|svelte'
            . '|json|html?|xml|ya?ml|md|txt|ini|env|conf|sql|log|po|svg|jpe?g|png|gif|webp|avif|ico|pdf|woff2?';

        return (string) preg_replace(
            '~(?<![\w.@-])(?>(?:[\w.-]{0,100}/){0,20})(?:[\w.-]{0,100}[\w-]\.(?:' . $endings . ')|\.(?:htaccess|htpasswd|env))(?![\w-])~iu',
            'a file',
            $text
        );
    }

    /**
     * Take an answer from a share link: yes or no, a name and a comment, all plain text.
     *
     * @param array<string, mixed> $payload token, verdict, name, comment
     * @return array<string, mixed>
     */
    public function shareAnswer(array $payload): array
    {
        $share = $this->openShare((string) ($payload['token'] ?? ''));

        if ($share === null) {
            throw new UserFacingException('This link has stopped working.');
        }

        $changeId = (int) $share['change_id'];
        $change = $this->db->selectOne('SELECT status FROM changes WHERE id = ?', [$changeId]);

        if (($change['status'] ?? '') !== 'proposed') {
            throw new UserFacingException('This change has already been decided, so it takes no more answers.');
        }

        $verdict = ($payload['verdict'] ?? '') === 'yes' ? 'yes' : (($payload['verdict'] ?? '') === 'no' ? 'no' : '');

        if ($verdict === '') {
            throw new UserFacingException('Choose "Looks good" or "Needs changes".');
        }

        $clean = static fn (mixed $v, int $max): string => mb_substr(trim((string) preg_replace('/[^\P{C}\n]/u', '', str_replace("\r", '', is_string($v) ? $v : ''))), 0, $max);
        $name = $clean($payload['name'] ?? '', 80);
        $comment = $clean($payload['comment'] ?? '', self::SHARE_COMMENT_MAX);

        if ($verdict === 'no' && $comment === '') {
            throw new UserFacingException('Say what needs changing, so the person can fix it.');
        }

        $count = (int) ($this->db->selectOne('SELECT COUNT(*) AS n FROM share_answers WHERE share_id = ?', [(int) $share['id']])['n'] ?? 0);

        if ($count >= self::SHARE_ANSWERS_MAX) {
            throw new UserFacingException('This link has taken as many answers as it can.');
        }

        $this->db->execute(
            'INSERT INTO share_answers (share_id, change_id, verdict, name, comment, at) VALUES (?, ?, ?, ?, ?, ?)',
            [(int) $share['id'], $changeId, $verdict, $name, $comment, $this->clock->now()]
        );
        $this->audit('share:' . (int) $share['id'], 'share.answered', (string) $changeId, $verdict, (string) ($payload['ip'] ?? ''));
        // A stranger's words go to the team channel as plain words: no mentions, no dressed-up links.
        $plain = static fn (string $v): string => strtr($v, ['<' => "\u{2039}", '>' => "\u{203A}", '@' => "@\u{200B}", '[' => '(', ']' => ')']);
        [$name, $comment] = [$plain($name), $plain($comment)];
        $this->notify(
            'share.answered',
            ($name !== '' ? $name : 'Someone') . ' said "' . ($verdict === 'yes' ? 'Looks good' : 'Needs changes') . '" to change #'
                . $changeId . ' "' . $this->titleOf($changeId) . '"' . ($comment !== '' ? ': ' . mb_substr($comment, 0, 300) : '.'),
            ['change_id' => $changeId, 'verdict' => $verdict]
        );

        return ['answered' => true, 'verdict' => $verdict];
    }

    // ----------------------------------------------------------------- report --

    /**
     * The month's changes as a page to print or send. The owner sees every change on the site;
     * anyone else sees their own.
     *
     * @param array<string, mixed> $payload month (YYYY-MM)
     * @return array<string, mixed>
     */
    private function changeReport(array $payload, bool $everyone = false): array
    {
        $month = (string) ($payload['month'] ?? '');

        try {
            [$from, $to] = MonthReport::monthRange($month);
        } catch (\InvalidArgumentException $e) {
            throw new UserFacingException($e->getMessage());
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        $user = $this->users->findById($userId);
        $owner = $everyone || (bool) ($user['is_owner'] ?? false);

        $rows = $this->db->select(
            'SELECT c.*, ' . self::RECORDED_SQL . ' AS recorded, v.user_id AS asked_by_id, a.email AS asked_email, a.display_name AS asked_name,
                    d.email AS decided_email, d.display_name AS decided_name,
                    (SELECT u.decided_at FROM changes u WHERE u.id = c.reverted_by) AS undone_at
             FROM changes c
             JOIN conversations v ON v.id = c.conversation_id
             LEFT JOIN users a ON a.id = v.user_id
             LEFT JOIN users d ON d.id = c.decided_by
             WHERE COALESCE(c.decided_at, c.created_at) >= CAST(? AS INTEGER) AND COALESCE(c.decided_at, c.created_at) < CAST(? AS INTEGER)'
                . ($owner ? '' : ' AND v.user_id = ' . $userId) . '
               AND c.id NOT IN (SELECT reverted_by FROM changes WHERE reverted_by IS NOT NULL)
             ORDER BY COALESCE(c.decided_at, c.created_at) DESC, c.id DESC',
            [$from, $to]
        );

        $changes = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $page = $this->changePage($row);
            $plan = (string) $row['plan'];
            $changes[] = [
                'id' => $id,
                'title' => $this->titleOf($id),
                'status' => (string) $row['status'],
                'created_at' => (int) $row['created_at'],
                'decided_at' => $row['decided_at'] === null ? null : (int) $row['decided_at'],
                'decided_by' => (string) ($row['decided_name'] ?: ($row['decided_email'] ?? '')),
                'asked_by' => (string) ($row['asked_name'] ?: ($row['asked_email'] ?? '')),
                'note' => (string) ($row['note'] ?? ''),
                'summary' => (string) $row['summary'],
                'page' => $page === null ? '' : $page['path'],
                'files' => array_values(array_filter(
                    array_map('strval', array_column($this->db->select('SELECT path FROM change_files WHERE change_id = ? ORDER BY path', [$id]), 'path')),
                    static fn (string $p): bool => !self::isContentPath($p)
                )),
                'ai' => !str_starts_with($plan, 'Text fix without AI') && !str_starts_with($plan, 'Edits made on the page')
                    && !str_starts_with($plan, 'A patch file') && (int) $row['recorded'] !== 1,
                'recorded' => (int) $row['recorded'],
                'undone_at' => $row['undone_at'] === null ? null : (int) $row['undone_at'],
            ];
        }

        $html = MonthReport::html($this->siteName(), (string) $this->config->get('site_url', ''), $month, $changes, $this->clock->now());

        return ['name' => 'webgentic-report-' . $month . '.html', 'html' => $html, 'count' => count($changes)];
    }
}
