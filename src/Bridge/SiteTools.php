<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Seo\SiteReader;
use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\UnifiedDiff;
use Webgentic\Local\Change\UnsafeStageException;
use Webgentic\Local\Site\Profile;

/**
 * The site as a whole, beyond one change: what needs a person, and changes that did not come
 * from the AI.
 *
 *  - Needs attention: one list of what is waiting for this person.
 *  - Site watch: the home page and the owner's check pages, fetched every five minutes.
 *  - The site map for the AI (Site\Profile) and house words, both sent with every request.
 *  - A waiting change edited by hand, and a patch file made into a waiting change.
 *
 * Part of Handler.
 */
trait SiteTools
{
    /** The largest file a person can edit by hand in a review. */
    public const HAND_EDIT_MAX = 1_000_000;

    /** How long a site map stays fresh before the next request rebuilds it. */
    public const PROFILE_TTL = 3600;

    /** House words: lines of "avoid -> use instead", or a word to avoid on its own. */
    public const HOUSE_WORDS_MAX = 2000;

    /** How often the site watch fetches the pages, at most. */
    public const WATCH_EVERY = 300;

    /** For tests: how the site watch fetches a page. (url) => {status, body}. */
    private ?\Closure $watchTransport = null;

    /** @param \Closure(string): array{status: int, body: string}|null $transport */
    public function useWatchTransport(?\Closure $transport): void
    {
        $this->watchTransport = $transport;
    }

    private function isOwner(int $userId): bool
    {
        $row = $this->db->selectOne('SELECT is_owner FROM users WHERE id = ?', [$userId]);

        return (bool) ($row['is_owner'] ?? false);
    }

    // -------------------------------------------------------------- attention --

    /**
     * Everything waiting for this person, most urgent first: a timed step that failed, answers
     * from a share link, changes handed to them, the site not loading, changes waiting, timed
     * steps coming up, then the owner's view of errors and edits made outside Webgentic.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function siteAttention(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $owner = $this->isOwner($userId);
        $items = [];
        $mine = 'SELECT c.* FROM changes c JOIN conversations v ON v.id = c.conversation_id WHERE (v.user_id = ? OR c.handed_to = ?)';

        foreach ($this->db->select($mine . ' AND c.schedule_error IS NOT NULL AND c.status IN (\'proposed\', \'applied\') ORDER BY c.id DESC LIMIT 5', [$userId, $userId]) as $row) {
            $items[] = ['kind' => 'schedule_failed', 'change_id' => (int) $row['id'], 'title' => $this->titleOf((int) $row['id']), 'text' => (string) $row['schedule_error']];
        }

        foreach (
            $this->db->select(
                'SELECT a.change_id, a.verdict, a.name, a.comment, a.at FROM share_answers a
             JOIN changes c ON c.id = a.change_id JOIN conversations v ON v.id = c.conversation_id
             WHERE v.user_id = ? AND a.seen_at IS NULL ORDER BY a.id DESC LIMIT 5',
                [$userId]
            ) as $row
        ) {
            $items[] = [
                'kind' => 'share_answer',
                'change_id' => (int) $row['change_id'],
                'title' => $this->titleOf((int) $row['change_id']),
                'text' => ($row['name'] !== '' ? $row['name'] : 'Someone') . ' said "' . ($row['verdict'] === 'yes' ? 'Looks good' : 'Needs changes') . '"'
                    . ($row['comment'] !== '' ? ': ' . mb_substr((string) $row['comment'], 0, 200) : '.'),
                'verdict' => (string) $row['verdict'],
                'at' => (int) $row['at'],
            ];
        }

        foreach (
            $this->db->select(
                'SELECT c.id, c.handed_at, u.display_name, u.email FROM changes c JOIN conversations v ON v.id = c.conversation_id
             LEFT JOIN users u ON u.id = v.user_id
             WHERE c.handed_to = ? AND c.status = \'proposed\' ORDER BY c.handed_at DESC LIMIT 10',
                [$userId]
            ) as $row
        ) {
            $items[] = [
                'kind' => 'handed',
                'change_id' => (int) $row['id'],
                'title' => $this->titleOf((int) $row['id']),
                'text' => ((string) ($row['display_name'] ?: $row['email'])) . ' asked you to publish this.',
                'at' => (int) $row['handed_at'],
            ];
        }

        $watch = $owner ? $this->watchState() : null;

        if ($watch !== null && ($watch['failing'] ?? []) !== []) {
            $first = $watch['failing'][0];
            $suspect = $watch['suspect'] ?? null;
            $items[] = [
                'kind' => 'watch',
                'change_id' => is_array($suspect) ? (int) $suspect['id'] : null,
                'title' => ($first['path'] === '' ? 'The home page' : $first['path']) . ' does not load',
                'text' => 'Since ' . gmdate('H:i', (int) $first['since']) . ' UTC: ' . $first['problem'] . '.'
                    . (is_array($suspect) ? ' Change #' . (int) $suspect['id'] . ' "' . $suspect['title'] . '" was published just before.' : ''),
            ];
        }

        $waiting = $this->db->select($mine . ' AND c.status = \'proposed\' AND c.handed_to IS NULL ORDER BY c.id DESC LIMIT 10', [$userId, $userId]);

        foreach ($waiting as $row) {
            $items[] = [
                'kind' => 'waiting',
                'change_id' => (int) $row['id'],
                'title' => $this->titleOf((int) $row['id']),
                'text' => $row['publish_at'] !== null ? 'Publishes at ' . gmdate('j M H:i', (int) $row['publish_at']) . ' UTC.' : 'Waiting for your review.',
                'at' => (int) $row['created_at'],
            ];
        }

        foreach ($this->db->select($mine . ' AND c.status = \'applied\' AND c.undo_at IS NOT NULL ORDER BY c.undo_at LIMIT 10', [$userId, $userId]) as $row) {
            $items[] = [
                'kind' => (int) $row['trial'] === 1 ? 'trial' : 'undo_later',
                'change_id' => (int) $row['id'],
                'title' => $this->titleOf((int) $row['id']),
                'text' => ((int) $row['trial'] === 1 ? 'Live on trial: it undoes itself at ' : 'Undoes itself at ') . gmdate('j M H:i', (int) $row['undo_at']) . ' UTC.',
                'at' => (int) $row['undo_at'],
            ];
        }

        return [
            'items' => $items,
            'owner' => $owner,
            'counts' => ['waiting' => count($waiting)],
        ];
    }

    // ----------------------------------------------------------------- errors --

    private function appRootPath(): string
    {
        return rtrim($this->config->requireString('site_app_root'), '/\\');
    }

    // ------------------------------------------------------------------ watch --

    /** @return array<string, mixed>|null */
    private function watchState(): ?array
    {
        if ($this->setting('watch') !== '1') {
            return null;
        }

        $state = json_decode($this->setting('watch_state'), true);

        return is_array($state) ? $state : ['failing' => [], 'checked_at' => null];
    }

    private const WATCH_ERROR_PAGES = [
        'There has been a critical error on this website' => 'WordPress critical error',
        'The website encountered an unexpected error' => 'Drupal unexpected error',
        'There has been an error processing your request' => 'Magento error page',
        'Fatal error</b>:' => 'PHP fatal error',
        'PHP Fatal error' => 'PHP fatal error',
        'Parse error</b>:' => 'PHP parse error',
    ];

    /**
     * Fetch the home page and the owner's check pages, at most every five minutes, when the
     * owner turned the watch on. A page fails on a 5xx, an error page or no answer; a 401 or
     * 404 is the site answering. When a page starts failing, the change published most
     * recently before that (within two hours) is named, and a message goes out.
     *
     * @return array<string, mixed>|null The new state, or null when it did not run.
     */
    public function runWatch(bool $force = false): ?array
    {
        $state = $this->watchState();

        if ($state === null) {
            return null;
        }

        $now = $this->clock->now();

        if (!$force && isset($state['checked_at']) && $now - (int) $state['checked_at'] < self::WATCH_EVERY - 5) {
            return null;
        }

        $site = rtrim((string) $this->config->get('site_url', ''), '/');

        if (preg_match('#^https?://#i', $site) !== 1) {
            return null;
        }

        $paths = array_merge([''], self::storedCheckPaths($this->setting('check_paths')));
        $before = [];

        foreach ($state['failing'] ?? [] as $old) {
            $before[(string) $old['path']] = $old;
        }

        $failing = [];

        foreach ($paths as $path) {
            $result = $this->watchFetch($site . ($path === '' ? '/' : $path));
            $problem = '';

            if ($result['status'] === 0) {
                $problem = 'the page did not answer';
            } elseif ($result['status'] >= 500) {
                $problem = 'the server answered ' . $result['status'];
            } else {
                foreach (self::WATCH_ERROR_PAGES as $needle => $words) {
                    if (str_contains($result['body'], $needle)) {
                        $problem = 'it shows a ' . $words;
                        break;
                    }
                }
            }

            if ($problem !== '') {
                $failing[] = ['path' => $path, 'problem' => $problem, 'status' => $result['status'], 'since' => (int) ($before[$path]['since'] ?? $now)];
            }
        }

        $suspect = $state['suspect'] ?? null;
        $newlyFailing = array_values(array_filter($failing, static fn (array $f): bool => !isset($before[$f['path']])));

        if ($failing === []) {
            $suspect = null;
        } elseif ($newlyFailing !== [] && ($state['failing'] ?? []) === []) {
            $row = $this->db->selectOne(
                "SELECT id, title, summary FROM changes WHERE status = 'applied' AND decided_at >= ? AND decided_at <= ?
                 AND id NOT IN (SELECT reverted_by FROM changes WHERE reverted_by IS NOT NULL) ORDER BY decided_at DESC, id DESC LIMIT 1",
                [$now - 7200, $now]
            );
            $suspect = $row === null ? null : ['id' => (int) $row['id'], 'title' => $this->titleOf((int) $row['id'])];
        }

        $new = ['checked_at' => $now, 'failing' => $failing, 'suspect' => $suspect, 'pages' => count($paths)];
        $this->putSetting('watch_state', (string) json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        if ($newlyFailing !== [] && ($state['failing'] ?? []) === []) {
            $first = $newlyFailing[0];
            $this->notify(
                'watch.failing',
                ($first['path'] === '' ? 'The home page' : $first['path']) . ' does not load: ' . $first['problem'] . '.'
                    . (is_array($suspect) ? ' Change #' . $suspect['id'] . ' "' . $suspect['title'] . '" was published just before. Undo it from the drawer if it is the cause.' : ''),
                is_array($suspect) ? ['change_id' => $suspect['id']] : []
            );
        } elseif ($failing === [] && ($state['failing'] ?? []) !== []) {
            $this->notify('watch.recovered', 'The site loads again: every page the watch checks answered.', []);
        }

        return $new;
    }

    /** @return array{status: int, body: string} */
    private function watchFetch(string $url, bool $follow = true): array
    {
        if ($this->watchTransport !== null) {
            return ($this->watchTransport)($url);
        }

        // Redirects are followed by hand, so one that leads to another website is not.
        if ($follow) {
            $page = (new SiteReader((string) $this->config->get('site_url', '')))->get($url, 'Webgentic-Local-Watch');

            return ['status' => $page['status'], 'body' => $page['body']];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 10,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => "User-Agent: Webgentic-Local-Watch\r\nCache-Control: no-cache\r\n",
            ],
        ]);
        $body = @file_get_contents($url, false, $context, 0, 2_000_000);
        $status = 0;

        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $body === false ? 0 : $status, 'body' => $body === false ? '' : $body];
    }

    private function putSetting(string $name, string $value, int $userId = 0): void
    {
        $this->db->execute(
            'INSERT INTO settings (name, value, updated_at, updated_by) VALUES (?, ?, ?, ?)
             ON CONFLICT(name) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at, updated_by = excluded.updated_by',
            [$name, $value, $this->clock->now(), $userId > 0 ? $userId : null]
        );
    }

    /**
     * The daemon's short timer: timed publishes and undos, notifications and the site watch.
     * Each part is kept apart, so one failing never stops the others.
     */
    public function tick(): void
    {
        foreach (['runSchedules', 'sendOutbox', 'runWatch', 'improveTimer', 'planTimer'] as $part) {
            try {
                $this->{$part}();
            } catch (\Throwable $e) {
                $this->logger->error('A timer step failed', ['step' => $part, 'error' => $e->getMessage()]);
            }
        }
    }

    // ------------------------------------------------------- map and house words --

    /**
     * The site map for the AI, from the cache when it is under an hour old.
     *
     * The CMS is asked which theme the site uses each time the map is made, so the map is of that
     * theme and not of whichever theme folder changed last. A cached map with no `themes` is made
     * again, and one made while the CMS did not answer is kept five minutes only.
     *
     * @return array{text: string, files: int, built_at: int}
     */
    private function siteMap(bool $refresh = false): array
    {
        $cached = json_decode($this->setting('site_map_cache'), true);
        $now = $this->clock->now();

        // A map made while the CMS did not say which theme is in use is a guess: it is kept five minutes, not an hour.
        $keep = is_array($cached) && ($cached['themes'] ?? null) === null && $this->contentBridge() !== null ? 300 : self::PROFILE_TTL;

        if (!$refresh && is_array($cached) && array_key_exists('themes', $cached) && $now - (int) ($cached['built_at'] ?? 0) < $keep) {
            return ['text' => (string) $cached['text'], 'files' => (int) $cached['files'], 'built_at' => (int) $cached['built_at']];
        }

        $themes = $this->contentBridge()?->themesInUse();
        $built = Profile::build($this->adapter, $this->appRootPath(), $this->denyList(), 6000, $themes ?? []);
        $map = ['text' => $built['text'], 'files' => $built['files'], 'built_at' => $now];
        $this->putSetting('site_map_cache', (string) json_encode($map + ['themes' => $themes], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $map;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function siteProfile(array $payload): array
    {
        return $this->siteMap(($payload['refresh'] ?? false) === true) + ['enabled' => $this->setting('site_map') !== 'off'];
    }

    /** The map as a block of the planning instructions, unless the owner turned it off. */
    private function siteMapBlock(): string
    {
        if ($this->setting('site_map') === 'off') {
            return '';
        }

        try {
            $text = trim($this->siteMap()['text']);
        } catch (\Throwable $e) {
            $this->logger->warn('The site map could not be built', ['error' => $e->getMessage()]);

            return '';
        }

        return $text === '' ? '' : "A map of the site's files, made by Webgentic to save you searching (it may be an hour old; "
            . "read a file before relying on it):\n" . $text . "\n\n";
    }

    /**
     * House words as rules: each line "avoid -> use", "avoid => use" or "avoid" alone. Blank
     * lines and lines starting with # are skipped.
     *
     * @return list<array{avoid: string, use: string}>
     */
    public static function houseWordRules(string $text): array
    {
        $rules = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = preg_split('/\s*(?:->|=>|→)\s*/u', $line, 2) ?: [$line];
            $avoid = trim($parts[0], " \t\"'“”");
            $use = trim($parts[1] ?? '', " \t\"'“”");

            if ($avoid !== '' && mb_strlen($avoid) <= 60 && mb_strlen($use) <= 60) {
                $rules[] = ['avoid' => $avoid, 'use' => $use];
            }

            if (count($rules) >= 100) {
                break;
            }
        }

        return $rules;
    }

    /** House words as a block of every request's instructions. */
    private function houseWordsBlock(): string
    {
        $rules = self::houseWordRules($this->setting('house_words'));

        if ($rules === []) {
            return '';
        }

        $lines = array_map(
            static fn (array $r): string => '- "' . $r['avoid'] . '"' . ($r['use'] !== '' ? ': write "' . $r['use'] . '" instead' : ': do not use it'),
            $rules
        );

        return "The site owner's house words, for any words you write on the site:\n" . implode("\n", $lines) . "\n\n";
    }

    // -------------------------------------------------------- a change by hand --

    /**
     * Write a person's own version of one file in a waiting change. The checks run again, the
     * fingerprint is taken again, and what they wrote is what Approve publishes.
     *
     * @param array<string, mixed> $payload change_id, path, content
     * @return array<string, mixed>
     */
    private function changeEditFile(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $path = (string) ($payload['path'] ?? '');
        $content = $payload['content'] ?? null;

        if ($change['status'] !== 'proposed') {
            throw new UserFacingException('Only a change waiting for review can be edited.');
        }

        $this->refuseWhileRevised($changeId);
        // The fingerprint is taken again below, against the site as it is now.
        $this->refuseOutOfDate($changeId, $change);

        if (!is_string($content)) {
            throw new UserFacingException('Send the file\'s new text.');
        }

        if (strlen($content) > self::HAND_EDIT_MAX) {
            throw new UserFacingException('That file is too long to edit here. Download the patch and edit it in your editor.');
        }

        $row = $this->db->selectOne('SELECT operation FROM change_files WHERE change_id = ? AND path = ?', [$changeId, $path]);

        if ($row === null || self::isContentPath($path)) {
            throw new UserFacingException('That file is not part of this change.');
        }

        if ((string) $row['operation'] === FileDiff::DELETE) {
            throw new UserFacingException('This change deletes that file, so there is nothing to edit.');
        }

        $stage = $this->stageFor($changeId);

        if (!$this->denyList()->mayWrite($this->appRootPath() . '/' . $path)->allowed) {
            throw new UserFacingException('Webgentic may not change that file.');
        }

        // A browser sends line breaks as \n. A file that used \r\n keeps them.
        $old = $stage->readStaged($path);

        if (str_contains($old, "\r\n") && !str_contains($content, "\r\n")) {
            $content = str_replace("\n", "\r\n", $content);
        }

        if ($content === $old) {
            return ['changed' => false] + $this->changeShow($payload);
        }

        Applier::writeAtomic($stage->stagedPath($path), $content);
        $refused = $this->refreshProposal($changeId, ' Then edited by hand: ' . $path . '.');

        if ($refused !== null) {
            Applier::writeAtomic($stage->stagedPath($path), $old);
            $this->refreshProposal($changeId, '');

            throw new UserFacingException($refused);
        }

        $this->audit('user:' . (int) ($payload['user_id'] ?? 0), 'change.edited_by_hand', (string) $changeId, $path, (string) ($payload['ip'] ?? ''));

        return ['changed' => true] + $this->changeShow($payload);
    }

    /**
     * Take a waiting change's diff, checks and fingerprint again after its staging copy was
     * changed by something other than the agent. Returns a reason when the new version must not
     * be shown (a secret in it), else null.
     */
    private function refreshProposal(int $changeId, string $addToSummary): ?string
    {
        $stage = $this->stageFor($changeId);

        try {
            $diffs = $this->diffsFor($changeId, $stage);
        } catch (UnsafeStageException) {
            return 'The working copy holds something that is not an ordinary file.';
        }

        if ($diffs === []) {
            return 'That would leave nothing to change. Discard the change instead.';
        }

        if ($this->secretScanner()->scanDiffs($diffs) !== []) {
            return 'That version contains something that looks like a credential, so it was not kept.';
        }

        $checks = array_merge($this->draftChecks($stage, $diffs), $this->seoStops($changeId, $diffs, $stage));
        $before = $this->printOf($changeId);

        $this->db->transaction(function () use ($changeId, $diffs, $checks, $addToSummary): void {
            $row = $this->db->selectOne('SELECT summary FROM changes WHERE id = ?', [$changeId]);
            $summary = (string) ($row['summary'] ?? '');

            if ($addToSummary !== '' && !str_contains($summary, trim($addToSummary))) {
                $summary = rtrim($summary) . $addToSummary;
            }

            $this->db->execute(
                'UPDATE changes SET summary = ?, items = NULL, diff_fingerprint = ?, checks = ? WHERE id = ?',
                [$summary, Differ::fingerprint($diffs), json_encode($checks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]', $changeId]
            );
            // A mark to publish it later was given to the old version, so it is taken off.
            $this->db->execute('UPDATE job_steps SET kept = 0 WHERE change_id = ?', [$changeId]);

            foreach ($this->db->select('SELECT path FROM change_files WHERE change_id = ?', [$changeId]) as $file) {
                if (!self::isContentPath((string) $file['path'])) {
                    $this->db->execute('DELETE FROM change_files WHERE change_id = ? AND path = ?', [$changeId, (string) $file['path']]);
                }
            }

            foreach (self::fileDiffs($diffs) as $diff) {
                $this->db->execute(
                    'INSERT INTO change_files (change_id, path, operation, before_sha, after_sha, lines_added, lines_removed)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$changeId, $diff->path, $diff->operation, $diff->beforeSha, $diff->afterSha, $diff->linesAdded, $diff->linesRemoved]
                );
            }
        });

        $this->takeOffTimerIfChanged($changeId, $before);

        return null;
    }

    /**
     * A refusal's reason with the server's own paths taken out: the allowed-folders list is
     * dropped and the site's folder is written as "the site". The reason goes to the browser.
     */
    private static function plainReason(string $reason, string $root): string
    {
        $reason = (string) preg_replace('/\.? Allowed: .*$/s', '', $reason);

        foreach ([$root, str_replace('\\', '/', $root)] as $form) {
            if ($form !== '') {
                $reason = str_ireplace(rtrim($form, '/\\') . '/', 'the site/', $reason);
            }
        }

        return $reason;
    }

    /**
     * A developer's patch file as a waiting change: checked against the allow-list file by
     * file, applied to the staging copy, then reviewed, previewed, published and undone like a
     * change from the AI. Nothing reaches the site until someone approves it.
     *
     * @param array<string, mixed> $payload conversation_id, patch, name
     * @return array<string, mixed>
     */
    private function changeFromPatch(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $patch = $payload['patch'] ?? null;

        if (!is_string($patch) || trim($patch) === '') {
            throw new UserFacingException('Choose a patch file (.patch or .diff).');
        }

        try {
            $files = UnifiedDiff::parse($patch);
        } catch (\InvalidArgumentException $e) {
            throw new UserFacingException($e->getMessage());
        }

        $name = trim((string) preg_replace('/\.(patch|diff)$/i', '', basename((string) ($payload['name'] ?? ''))));
        $paths = array_column($files, 'path');
        $title = self::changeTitle($name !== '' ? str_replace(['-', '_'], ' ', $name) : 'Patch: ' . implode(', ', array_slice($paths, 0, 2)), '');
        $plan = 'A patch file, without AI: ' . count($files) . (count($files) === 1 ? ' file' : ' files') . ' (' . implode(', ', array_slice($paths, 0, 5)) . (count($paths) > 5 ? ', and more' : '') . ').';

        $this->db->execute(
            'INSERT INTO changes (conversation_id, summary, plan, title, status, created_at, context)
             VALUES (?, \'\', ?, ?, \'proposed\', ?, ?)',
            [(int) $conversation['id'], $plan, $title, $this->clock->now(), self::pageContext($payload['context'] ?? null)]
        );
        $changeId = $this->db->lastInsertId();
        $stage = $this->stageFor($changeId);
        $stage->create();
        $this->db->execute('UPDATE changes SET stage_dir = ? WHERE id = ?', [$stage->dir(), $changeId]);

        $fail = function (string $why) use ($stage, $changeId): never {
            $stage->destroy();
            $this->db->execute('DELETE FROM changes WHERE id = ?', [$changeId]);

            throw new UserFacingException($why);
        };

        foreach ($files as $file) {
            $path = (string) $file['path'];
            $verdict = $stage->add($path);

            if (!$verdict->allowed) {
                $fail($path . ': Webgentic may not change this file. ' . self::plainReason($verdict->reason, $this->appRootPath()));
            }

            $live = $stage->readLive($path);

            if ($file['operation'] === 'add' && $live !== null) {
                $fail($path . ' already exists on the site, but the patch creates it.');
            }

            if ($file['operation'] !== 'add' && $live === null) {
                $fail($path . ' is not on the site, but the patch changes it.');
            }

            try {
                $new = UnifiedDiff::apply($live, $file);
            } catch (\RuntimeException $e) {
                $fail($e->getMessage());
            }

            if ($new === null) {
                $stage->markDeleted($path);
                continue;
            }

            Applier::writeAtomic($stage->stagedPath($path), $new);
        }

        $summary = 'Made from a patch file, without AI: ' . implode(', ', array_slice($paths, 0, 8)) . (count($paths) > 8 ? ', and ' . (count($paths) - 8) . ' more' : '') . '.';
        $result = $this->finaliseProposal($changeId, $summary, $summary);

        if (($result['refused'] ?? null) !== null) {
            throw new UserFacingException((string) $result['refused']);
        }

        $this->db->execute('UPDATE conversations SET updated_at = ? WHERE id = ?', [$this->clock->now(), (int) $conversation['id']]);
        $this->audit('user:' . (int) ($payload['user_id'] ?? 0), 'change.from_patch', (string) $changeId, count($files) . ' files', (string) ($payload['ip'] ?? ''));

        return ['change_id' => $changeId, 'conversation_id' => (int) $conversation['id'], 'files' => $paths, 'title' => $title];
    }

    /**
     * For `wgl propose`: a patch file from the command line becomes a change waiting in the
     * owner's History (or that of the person named). It is never published from here: Publish
     * exists only inside the interface.
     *
     * @return array{change_id: int, files: list<string>, title: string, link: string, for: string}
     */
    public function proposePatch(string $email, string $name, string $patch): array
    {
        $user = $email === ''
            ? $this->db->selectOne('SELECT id, email FROM users WHERE is_owner = 1 ORDER BY id LIMIT 1')
            : $this->db->selectOne('SELECT id, email FROM users WHERE LOWER(email) = LOWER(?)', [$email]);

        if ($user === null) {
            throw new UserFacingException($email === '' ? 'Nobody owns this install yet, so there is nobody to review it.' : 'Nobody signs in as ' . $email . '.');
        }

        $conversation = $this->conversationCreate(['user_id' => (int) $user['id'], 'title' => 'From the command line: ' . ($name !== '' ? $name : 'a patch')]);

        try {
            $made = $this->changeFromPatch([
                'conversation_id' => (int) $conversation['id'], 'user_id' => (int) $user['id'], 'name' => $name, 'patch' => $patch, 'ip' => 'cli',
            ]);
        } finally {
            // Nothing came of it: no empty conversation is left behind.
            $this->db->execute(
                'DELETE FROM conversations WHERE id = ? AND NOT EXISTS (SELECT 1 FROM changes WHERE conversation_id = ?)',
                [(int) $conversation['id'], (int) $conversation['id']]
            );
        }

        return [
            'change_id' => (int) $made['change_id'],
            'files' => array_values($made['files']),
            'title' => (string) $made['title'],
            'link' => $this->interfaceUrl() === '' ? '' : $this->interfaceUrl() . '/#change=' . (int) $made['change_id'],
            'for' => (string) $user['email'],
        ];
    }

    /**
     * For `wgl status`: the state of this install in one read, for a person or a monitor. No
     * server path, address or secret is in it.
     *
     * @return array<string, mixed>
     */
    public function statusReport(): array
    {
        $count = fn (string $where): int => (int) ($this->db->selectOne('SELECT COUNT(*) AS c FROM changes WHERE ' . $where)['c'] ?? 0);
        $last = $this->db->selectOne("SELECT id, decided_at FROM changes WHERE status = 'applied' AND decided_at IS NOT NULL ORDER BY decided_at DESC, id DESC LIMIT 1");
        $problems = [];
        $notes = [];

        if (!$this->claim->isClaimed()) {
            $problems[] = 'Nobody has claimed this install yet.';
        }

        foreach ($this->healthChecks() as $check) {
            if ($check['state'] !== 'ok') {
                $line = $check['name'] . ': ' . $check['detail'] . ($check['fix'] !== '' ? ' ' . $check['fix'] : '');
                // Signed out of the AI stops every request: a monitor should hear of it.
                if ($check['state'] === 'fail' || $check['name'] === 'AI sign-in') {
                    $problems[] = $line;
                } else {
                    $notes[] = $line;
                }
            }
        }

        $watch = $this->watchState();

        foreach (($watch['failing'] ?? []) as $page) {
            $problems[] = ($page['path'] === '' ? 'The home page' : $page['path']) . ' does not load: ' . $page['problem'] . '.';
        }

        $late = $count("schedule_error IS NOT NULL AND status IN ('proposed', 'applied')");

        if ($late > 0) {
            $problems[] = $late === 1 ? 'A change set to publish or undo by itself could not.' : $late . ' changes set to publish or undo by themselves could not.';
        }

        $paused = $this->setting('publish_paused') === '1';

        if ($paused) {
            $reason = $this->setting('pause_reason');
            $notes[] = 'Publishing is paused' . ($reason === '' ? '.' : ': ' . $reason . '.');
        }

        return [
            'ok' => $problems === [],
            'version' => \Webgentic\Local\App::VERSION,
            'site' => $this->siteName(),
            'waiting' => $count("status = 'proposed'"),
            'scheduled' => $count("status = 'proposed' AND publish_at IS NOT NULL"),
            'on_trial' => $count("status = 'applied' AND undo_at IS NOT NULL"),
            'publishing_paused' => $paused,
            'requests_running' => (int) ($this->db->selectOne("SELECT COUNT(*) AS c FROM turns WHERE status IN ('queued', 'running')")['c'] ?? 0),
            'last_published' => $last === null ? null : [
                'id' => (int) $last['id'], 'title' => $this->titleOf((int) $last['id']), 'at' => gmdate('Y-m-d\TH:i:s\Z', (int) $last['decided_at']),
            ],
            'problems' => $problems,
            'notes' => $notes,
        ];
    }
}
