<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Agent\ClaudeLogin;
use Webgentic\Local\Agent\ServerSignIn;
use Webgentic\Local\Agent\TurnRunner;

/**
 * Settings, the people on the install and their limits, and the connection to the AI.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait SettingsTools
{
    // -------------------------------------------------------------- settings --

    /**
     * The install's settings as the drawer shows them: the model and the owner's notes for
     * Claude. Everyone signed in can read them (the notes shape every request they make);
     * only the owner can change them.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function settingsShow(array $payload): array
    {
        $user = $this->db->selectOne('SELECT is_owner FROM users WHERE id = ?', [(int) ($payload['user_id'] ?? 0)]);
        $owner = (bool) ($user['is_owner'] ?? false);
        $models = [];

        foreach (self::MODELS as $name => $label) {
            $models[] = ['name' => $name, 'label' => $label];
        }

        return [
            'model' => $this->setting('model'),
            'models' => $models,
            'notes' => $this->setting('notes'),
            'notes_max' => self::NOTES_MAX,
            'can_edit' => $owner,
            'other_sessions' => $this->otherSessions($payload),
            'check_paths' => self::storedCheckPaths($this->setting('check_paths')),
            'check_paths_max' => self::CHECK_PATHS_MAX,
            'publish_paused' => $this->setting('publish_paused') === '1',
            'pause_reason' => $this->setting('pause_reason'),
            'daily_limit' => $this->dailyLimit(),
            'used_today' => $this->requestsToday((int) ($payload['user_id'] ?? 0)),
            'default_view' => $this->setting('default_view') === 'detailed' ? 'detailed' : 'simple',
            'house_words' => $this->setting('house_words'),
            'house_rules' => self::houseWordRules($this->setting('house_words')),
            'house_words_max' => self::HOUSE_WORDS_MAX,
            'watch' => $this->setting('watch') === '1',
            // What the watch found names a change, maybe somebody else's: the owner's, like site.watch.
            'watch_state' => $owner ? $this->watchState() : null,
            'site_map' => $this->setting('site_map') !== 'off',
            'proof' => $this->setting('proof') !== 'off',
            // Only where messages go, never the address itself: a webhook address is a secret.
            // Only the owner sees Notifications in Settings, so nobody else is told.
            'notify_to' => !$owner || $this->notifyUrl() === '' ? '' : (string) (parse_url($this->notifyUrl(), PHP_URL_HOST) ?? ''),
            'base_url' => $this->interfaceUrl(),
        ];
    }

    /**
     * Everyone who can use this install, for the owner: requests sent and changes published in
     * the last seven days, and when each last asked for something. Names and addresses only; no
     * request text.
     *
     * @return array{people: list<array<string, mixed>>, daily_limit: int}
     */
    private function peopleList(): array
    {
        $since = $this->clock->now() - 7 * 86400;
        $rows = $this->db->select(
            "SELECT u.id, u.email, u.display_name, u.source, u.is_owner,
                    (SELECT COUNT(*) FROM turns t JOIN conversations c ON c.id = t.conversation_id
                        WHERE c.user_id = u.id AND t.phase = 'plan' AND t.started_at >= ?) AS requests_week,
                    (SELECT COUNT(*) FROM changes g JOIN conversations c ON c.id = g.conversation_id
                        WHERE c.user_id = u.id AND g.status IN ('applied', 'reverted') AND g.decided_at >= ?) AS published_week,
                    (SELECT MAX(t.started_at) FROM turns t JOIN conversations c ON c.id = t.conversation_id
                        WHERE c.user_id = u.id AND t.phase = 'plan') AS last_request_at,
                    (SELECT COUNT(*) FROM changes g JOIN conversations c ON c.id = g.conversation_id
                        WHERE c.user_id = u.id AND g.status = 'proposed') AS waiting
             FROM users u
             ORDER BY u.is_owner DESC, last_request_at DESC, u.id",
            [$since, $since]
        );

        return [
            'people' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'display_name' => (string) $row['display_name'],
                'source' => (string) $row['source'],
                'is_owner' => (bool) $row['is_owner'],
                'requests_week' => (int) $row['requests_week'],
                'published_week' => (int) $row['published_week'],
                'last_request_at' => $row['last_request_at'] === null ? null : (int) $row['last_request_at'],
                'waiting' => (int) $row['waiting'],
            ], $rows),
            'daily_limit' => $this->dailyLimit(),
        ];
    }

    /** Requests (plans) a person may start in a day; 0 means no limit. The owner is never limited. */
    private function dailyLimit(): int
    {
        return max(0, min(self::DAILY_LIMIT_MAX, (int) $this->setting('daily_limit')));
    }

    /**
     * Whether a finished plan of this conversation still waits for its editing step. A step that
     * failed or was stopped used none, so Try again is free.
     */
    private function planWaitsForEdit(int $conversationId): bool
    {
        $row = $this->db->selectOne(
            "SELECT SUM(phase = 'plan' AND status = 'complete') AS plans,
                    SUM(phase = 'edit' AND status IN ('queued', 'running', 'complete')) AS edits
             FROM turns WHERE conversation_id = ?",
            [$conversationId]
        );

        return (int) ($row['plans'] ?? 0) > (int) ($row['edits'] ?? 0);
    }

    /** New requests this person started since midnight on the server's clock. */    private function requestsToday(int $userId): int
    {
        $now = $this->clock->now();
        $midnight = (int) strtotime('today', $now);
        // An editing step belongs to a plan. One asked for without a plan is a request of its
        // own, so in each conversation the larger of the two numbers is what was asked.
        $row = $this->db->selectOne(
            "SELECT SUM(MAX(plans, edits)) AS n FROM (
                 SELECT SUM(t.phase = 'plan') AS plans,
                        SUM(t.phase = 'edit' AND t.recorded = 0 AND t.status IN ('queued', 'running', 'complete')) AS edits
                 FROM turns t JOIN conversations c ON c.id = t.conversation_id
                 WHERE c.user_id = ? AND t.started_at >= ? GROUP BY t.conversation_id
             )",
            [$userId, $midnight]
        );

        $plans = $this->db->selectOne('SELECT value FROM settings WHERE name = ?', [$this->planCountName($userId)]);

        return (int) ($row['n'] ?? 0) + (int) ($plans['value'] ?? 0);
    }

    /**
     * Save the owner's settings. A model outside MODELS is refused rather than ignored, so a
     * typing mistake in a script is not silently "the default". Notes lose control characters
     * other than new lines and tabs, and are capped.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function settingsSave(array $payload): array
    {
        // A field the drawer does not send keeps its stored value, so a part of the drawer that
        // saves one setting cannot reset the others.
        $model = isset($payload['model']) && is_string($payload['model']) ? trim($payload['model']) : $this->setting('model');

        if (!array_key_exists($model, self::MODELS)) {
            throw new UserFacingException('Choose one of the models offered.');
        }

        $notes = isset($payload['notes']) && is_string($payload['notes']) ? self::cleanNotes($payload['notes']) : $this->setting('notes');

        if (mb_strlen($notes) > self::NOTES_MAX) {
            throw new UserFacingException('The notes are too long: at most ' . self::NOTES_MAX . ' characters.');
        }

        // A drawer that does not send the page list leaves the stored one as it is.
        $paths = isset($payload['check_paths']) && is_string($payload['check_paths'])
            ? implode("\n", self::cleanCheckPaths($payload['check_paths']))
            : $this->setting('check_paths');
        // The same for the publishing pause and the daily limit.
        $paused = isset($payload['publish_paused']) && is_bool($payload['publish_paused'])
            ? ($payload['publish_paused'] ? '1' : '')
            : $this->setting('publish_paused');
        $reason = isset($payload['pause_reason']) && is_string($payload['pause_reason'])
            ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', self::cleanNotes($payload['pause_reason']))), 0, self::PAUSE_REASON_MAX)
            : $this->setting('pause_reason');
        $limit = $this->setting('daily_limit');

        if (isset($payload['daily_limit'])) {
            $wanted = $payload['daily_limit'];

            if (!is_int($wanted) && !(is_string($wanted) && preg_match('/^\d{1,4}$/D', trim($wanted)) === 1)) {
                throw new UserFacingException('The daily limit is a whole number: 0 for no limit.');
            }

            $wanted = (int) $wanted;

            if ($wanted > self::DAILY_LIMIT_MAX) {
                throw new UserFacingException('The daily limit can be at most ' . self::DAILY_LIMIT_MAX . ' requests. Use 0 for no limit.');
            }

            $limit = (string) $wanted;
        }

        // The view a person sees until they choose their own: Simple, or Detailed for a team of
        // developers. When it is not sent, the stored one is kept.
        $defaultView = $this->setting('default_view');

        if (isset($payload['default_view'])) {
            if (!in_array($payload['default_view'], ['simple', 'detailed'], true)) {
                throw new UserFacingException('Choose Simple or Detailed as the view people start with.');
            }

            $defaultView = $payload['default_view'] === 'detailed' ? 'detailed' : '';
        }

        // House words, the site watch and the map for the AI. Any that is not sent keeps its
        // stored value.
        $houseWords = $this->setting('house_words');

        if (isset($payload['house_words']) && is_string($payload['house_words'])) {
            $houseWords = self::cleanNotes($payload['house_words']);

            if (mb_strlen($houseWords) > self::HOUSE_WORDS_MAX) {
                throw new UserFacingException('House words can be at most ' . self::HOUSE_WORDS_MAX . ' characters.');
            }
        }

        $watch = isset($payload['watch']) && is_bool($payload['watch']) ? ($payload['watch'] ? '1' : '') : $this->setting('watch');
        $siteMap = isset($payload['site_map']) && is_bool($payload['site_map']) ? ($payload['site_map'] ? '' : 'off') : $this->setting('site_map');

        $userId = (int) ($payload['user_id'] ?? 0);
        $now = $this->clock->now();
        $values = [
            'model' => $model,
            'notes' => $notes,
            'check_paths' => $paths,
            'publish_paused' => $paused,
            'pause_reason' => $reason,
            'daily_limit' => $limit,
            'default_view' => $defaultView,
            'house_words' => $houseWords,
            'watch' => $watch,
            'site_map' => $siteMap,
            'proof' => isset($payload['proof']) && is_bool($payload['proof']) ? ($payload['proof'] ? '' : 'off') : $this->setting('proof'),
        ];

        $this->db->transaction(function () use ($values, $userId, $now): void {
            foreach ($values as $name => $value) {
                $this->db->execute(
                    'INSERT INTO settings (name, value, updated_at, updated_by) VALUES (?, ?, ?, ?)
                     ON CONFLICT(name) DO UPDATE SET value = excluded.value,
                         updated_at = excluded.updated_at, updated_by = excluded.updated_by',
                    [$name, $value, $now, $userId]
                );
            }
        });

        $this->audit(
            'user:' . $userId,
            'settings.save',
            'settings',
            'model=' . ($model === '' ? 'default' : $model) . ', notes=' . mb_strlen($notes) . ' characters'
                . ', publishing ' . ($paused === '1' ? 'paused' : 'on') . ', daily limit ' . ($limit === '' ? '0' : $limit),
            (string) ($payload['ip'] ?? '')
        );

        return $this->settingsShow($payload);
    }

    /** Notes as plain text: new lines kept (one style), other control characters removed. */
    public static function cleanNotes(string $notes): string
    {
        $notes = str_replace(["\r\n", "\r"], "\n", $notes);
        $notes = (string) preg_replace('/[^\P{C}\n\t]/u', '', $notes);

        return trim($notes);
    }

    /**
     * Check that the CLI is installed and signed in. Called before every turn. The version
     * check is cached for five minutes so the daemon does not start the CLI on every request.
     *
     * @return array{ok: bool, binary: ?string, version: string, signed_in: bool, message: string}
     */
    private function claudeCheck(): array
    {
        static $cache = null;
        static $at = 0;
        static $for = '';

        $tokenFile = $this->tokenFile();
        $home = $this->config->requireString('agent.claude_home');
        // The cache belongs to one binary and one home: a second install in the same process
        // (the test suite) must not read another's answer.
        $key = $this->config->requireString('agent.claude_binary') . '|' . $home;

        if ($cache !== null && $for === $key && time() - $at < 300 && $cache['binary'] !== null) {
            $cache['signed_in'] = ClaudeCheck::signedIn($home, $tokenFile);
            $cache['ok'] = $cache['signed_in'];
            $cache['message'] = $cache['ok'] ? '' : ClaudeCheck::MESSAGE_SIGNED_OUT;

            return $cache;
        }

        $cache = ClaudeCheck::run(
            $this->config->requireString('agent.claude_binary'),
            getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            $home,
            $tokenFile
        );
        $at = time();
        $for = $key;

        return $cache;
    }

    /** @return array<string, mixed> */
    private function claudeStatus(array $payload): array
    {
        $status = $this->withRecordings($this->claudeLogin()->status());
        // With content to read, a request can be answered with the checks' plan while no AI is connected.
        $status['checks'] = $this->contentBridge() !== null;

        // Only the owner can sign in, so only the owner is told that a sign-in is waiting, or
        // given the command, which names folders on the server.
        if (!$this->isOwner((int) ($payload['user_id'] ?? 0))) {
            return array_replace($status, ['pending' => false, 'url' => null, 'code_sent' => false, 'last_error' => null]);
        }

        return $this->withSignInCommand($status);
    }

    /**
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    private function withSignInCommand(array $status): array
    {
        return $status + ['command' => ServerSignIn::command($this->installNamed(), dirname(__DIR__, 2))];
    }

    private function claudeLogin(): ClaudeLogin
    {
        $dataDir = rtrim($this->config->requireString('data_dir'), '/\\');
        $appDir = dirname(__DIR__, 2);

        return new ClaudeLogin(
            $dataDir . '/claude-login',
            $this->tokenFile(),
            $this->config->requireString('agent.claude_home'),
            $this->config->requireString('agent.claude_binary'),
            static fn (array $argv): bool => DIRECTORY_SEPARATOR === '\\'
                ? self::launchDetachedWindows($argv, $appDir)
                : self::launchDetachedPosix(TurnRunner::inOwnProcessGroup($argv), $appDir),
            [PHP_BINARY, $appDir . '/bin/wgl-claude-login'],
            $this->config->getBool('agent.browser_sign_in')
        );
    }

    /**
     * The extra pages to check after a publish, as stored: one path per line.
     *
     * @return list<string>
     */
    public static function storedCheckPaths(string $stored): array
    {
        return array_values(array_filter(explode("\n", $stored), static fn (string $p): bool => $p !== ''));
    }

    /**
     * Check the owner's list of pages: each a path on this site ("/", "/shop/"), never an
     * address on another site, at most CHECK_PATHS_MAX. A bad line is refused by its number.
     *
     * @return list<string>
     */
    public static function cleanCheckPaths(string $raw): array
    {
        $paths = [];
        $number = 0;

        foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $line) {
            $number++;
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (
                strlen($line) > 200 || $line[0] !== '/' || str_starts_with($line, '//')
                || preg_match('/[\s\\\\\p{C}#]/u', $line) === 1
            ) {
                throw new UserFacingException('Line ' . $number . ' of the pages to check is not a path on this site. Write it like /shop/ or /contact.');
            }

            if (!in_array($line, $paths, true)) {
                $paths[] = $line;
            }
        }

        if (count($paths) > self::CHECK_PATHS_MAX) {
            throw new UserFacingException('List at most ' . self::CHECK_PATHS_MAX . ' pages to check.');
        }

        return $paths;
    }
}
