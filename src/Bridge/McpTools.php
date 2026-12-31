<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Agent\RecordedAnswers;
use Webgentic\Local\Auth\LoginThrottle;
use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Mcp\Server;

/**
 * An AI app over MCP: Claude Code, Cursor or another client the developer already uses, working
 * with this site through Webgentic instead of around it. Part of Handler.
 *
 * A key belongs to one person and can do one of two things:
 *
 *   read     look only: the site's files (the same deny-list the AI works under, and nothing
 *            that looks like a password or key), the changes and their patches
 *   propose  also suggest a change. It becomes a change waiting for review in that person's
 *            History, checked like a patch file. Nothing is published from the app: Publish
 *            exists only inside the interface.
 *
 * Only a hash of each key is kept. The daemon checks the key on every call, so a removed key
 * stops working at once, even in the middle of a session. See docs/threat-model.md, T16, and docs/mcp.md.
 */
trait McpTools
{
    /** The most keys one person keeps, and the longest name. */
    public const MCP_KEYS_MAX = 20;
    public const MCP_NAME_MAX = 60;

    /** Wrong keys one address may send in 15 minutes before it is made to wait. */
    private const MCP_WRONG_KEYS = 20;

    /** The most paths list_files names, and the most entries any walk looks at. */
    private const MCP_LIST_MAX = 500;
    private const MCP_WALK_MAX = 20000;

    /** Seconds a walk may take: the daemon answers one request at a time. */
    private const MCP_WALK_SECONDS = 4;

    /** read_file: the most text in one answer, and the biggest file it reads at all. */
    private const MCP_READ_MAX = 262144;
    private const MCP_FILE_MAX = 2097152;

    /** search_files: the most lines it answers with, and the longest line it shows. */
    private const MCP_SEARCH_MAX = 100;
    private const MCP_LINE_MAX = 300;

    /** propose_change: the most files, edits and bytes in one suggestion. */
    private const MCP_PROPOSE_FILES = 20;
    private const MCP_PROPOSE_EDITS = 50;
    private const MCP_PROPOSE_BYTES = 1048576;

    /** The longest patch show_change returns. */
    private const MCP_PATCH_MAX = 200000;

    /** Seconds one request may spend on tools, a batch included. */
    private const MCP_REQUEST_SECONDS = 8;

    /**
     * The largest answer, measured as the bridge sends it: inside the bridge's own JSON, where an
     * emoji becomes 12 bytes of \u escapes. The frame holds 4 MiB.
     */
    private const MCP_REPLY_MAX = 3145728;

    /** Seconds of tool time one person's AI apps may take in a minute: the daemon is shared. */
    private const MCP_PERSON_SECONDS = 20;

    /** Tool time each person's AI apps have used this minute: user id => [from, seconds]. */
    private array $mcpSpent = [];

    /** Suggestions from AI apps that may wait for one person at once. */
    private const MCP_WAITING_MAX = 20;

    /** The most stars in a match pattern. */
    private const MCP_STARS_MAX = 10;

    /** When this request must stop calling tools (microtime). */
    private float $mcpUntil = 0.0;

    /** Folders a listing or a search skips unless it is asked to look inside one. */
    private const MCP_SKIP = ['node_modules', 'vendor', 'cache', 'var', 'generated', 'static', 'uploads', 'files', 'pub'];

    /** Files search_files reads: templates, styles, scripts and text. */
    private const MCP_TEXT = [
        'php', 'phtml', 'html', 'htm', 'twig', 'tpl', 'inc', 'xml', 'json', 'js', 'mjs', 'ts', 'jsx', 'tsx', 'vue',
        'css', 'scss', 'sass', 'less', 'md', 'txt', 'yml', 'yaml', 'liquid', 'mustache', 'hbs', 'svg', 'module', 'theme',
    ];

    // ---------------------------------------------------------------- keys --

    /**
     * A person's keys. The owner also sees everyone else's, to remove one.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function mcpKeys(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $owner = (bool) ($this->db->selectOne('SELECT is_owner FROM users WHERE id = ?', [$userId])['is_owner'] ?? false);
        // The owner's list has no filter; anyone else's is their own. (A bound flag compared with
        // a number in SQL is text against an integer, and never equal.)
        $rows = $this->db->select(
            'SELECT k.id, k.name, k.hint, k.can, k.created_at, k.last_used_at, k.user_id,
                    COALESCE(NULLIF(u.display_name, \'\'), u.email) AS who
             FROM mcp_keys k JOIN users u ON u.id = k.user_id'
            . ($owner ? '' : ' WHERE k.user_id = ' . $userId) . '
             ORDER BY k.user_id = ' . $userId . ' DESC, k.id DESC'
        );

        return [
            'keys' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'hint' => (string) $row['hint'],
                'can' => (string) $row['can'],
                'created_at' => (int) $row['created_at'],
                'last_used_at' => $row['last_used_at'] === null ? null : (int) $row['last_used_at'],
                'who' => (string) $row['who'],
                'mine' => (int) $row['user_id'] === $userId,
            ], $rows),
            'endpoint' => $this->mcpEndpoint(),
            'enabled' => $this->config->get('mcp.enabled', true) !== false,
        ];
    }

    /**
     * Make a key for the person asking. The key is in this answer and nowhere else, ever.
     *
     * @param array<string, mixed> $payload name, can ('read' or 'propose')
     * @return array<string, mixed>
     */
    private function mcpKeyAdd(array $payload): array
    {
        $made = $this->mcpKeyCreate(
            (int) ($payload['user_id'] ?? 0),
            (string) ($payload['name'] ?? ''),
            (string) ($payload['can'] ?? 'read')
        );
        $this->audit('user:' . (int) ($payload['user_id'] ?? 0), 'mcp.key_add', (string) $made['id'], $made['name'] . ', ' . $made['can'], (string) ($payload['ip'] ?? ''));

        return $made + ['endpoint' => $this->mcpEndpoint()];
    }

    /**
     * Remove a key: your own, or anyone's if you own the install. It stops working at once.
     *
     * @param array<string, mixed> $payload key_id
     * @return array<string, mixed>
     */
    private function mcpKeyRemove(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $owner = (bool) ($this->db->selectOne('SELECT is_owner FROM users WHERE id = ?', [$userId])['is_owner'] ?? false);
        $key = $this->db->selectOne('SELECT id, user_id, name FROM mcp_keys WHERE id = ?', [(int) ($payload['key_id'] ?? 0)]);

        if ($key === null || ((int) $key['user_id'] !== $userId && !$owner)) {
            throw new UserFacingException('No such key.');
        }

        $this->db->execute('DELETE FROM mcp_keys WHERE id = ?', [(int) $key['id']]);
        $this->audit('user:' . $userId, 'mcp.key_remove', (string) $key['id'], (string) $key['name'], (string) ($payload['ip'] ?? ''));

        return ['removed' => (int) $key['id']];
    }

    /**
     * For `wgl mcp:key add`: a key for the person named, or for the owner.
     *
     * @return array{id: int, key: string, name: string, can: string, for: string, endpoint: string}
     */
    public function mcpKeyCreateFor(string $email, string $name, string $can): array
    {
        $user = $email === ''
            ? $this->db->selectOne('SELECT id, email FROM users WHERE is_owner = 1 ORDER BY id LIMIT 1')
            : $this->db->selectOne('SELECT id, email FROM users WHERE LOWER(email) = LOWER(?)', [$email]);

        if ($user === null) {
            throw new UserFacingException($email === '' ? 'Nobody owns this install yet. Claim it first.' : 'Nobody signs in as ' . $email . '.');
        }

        $made = $this->mcpKeyCreate((int) $user['id'], $name, $can);
        $this->audit('cli', 'mcp.key_add', (string) $made['id'], $made['name'] . ', ' . $made['can'], 'cli');

        return $made + ['for' => (string) $user['email'], 'endpoint' => $this->mcpEndpoint()];
    }

    /**
     * For `wgl mcp:key list`: every key, with no key in it.
     *
     * @return list<array<string, mixed>>
     */
    public function mcpKeyRows(): array
    {
        return $this->db->select(
            'SELECT k.id, k.name, k.hint, k.can, k.created_at, k.last_used_at, u.email
             FROM mcp_keys k JOIN users u ON u.id = k.user_id ORDER BY k.id'
        );
    }

    /** For `wgl mcp:key remove`: true when there was such a key. */
    public function mcpKeyDelete(int $id): bool
    {
        $gone = $this->db->execute('DELETE FROM mcp_keys WHERE id = ?', [$id]) > 0;

        if ($gone) {
            $this->audit('cli', 'mcp.key_remove', (string) $id, '', 'cli');
        }

        return $gone;
    }

    /** @return array{id: int, key: string, name: string, can: string, hint: string} */
    private function mcpKeyCreate(int $userId, string $name, string $can): array
    {
        $name = self::oneLine($name, self::MCP_NAME_MAX);

        if ($name === '') {
            throw new UserFacingException('Name the key after the app or computer that will use it, such as "Claude Code on my laptop".');
        }

        if (!in_array($can, ['read', 'propose'], true)) {
            throw new UserFacingException('A key can look only (read), or look and suggest changes (propose).');
        }

        $count = (int) ($this->db->selectOne('SELECT COUNT(*) AS c FROM mcp_keys WHERE user_id = ?', [$userId])['c'] ?? 0);

        if ($count >= self::MCP_KEYS_MAX) {
            throw new UserFacingException('You have ' . self::MCP_KEYS_MAX . ' keys, the most one person keeps. Remove one you no longer use first.');
        }

        // 32 random bytes: nothing about it can be guessed, and only its hash is kept.
        $key = 'wgl_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $hint = substr($key, -4);
        $this->db->execute(
            'INSERT INTO mcp_keys (user_id, name, key_hash, hint, can, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$userId, $name, hash('sha256', $key), $hint, $can, $this->clock->now()]
        );

        return ['id' => $this->db->lastInsertId(), 'key' => $key, 'name' => $name, 'can' => $can, 'hint' => $hint];
    }

    /** The address an AI app connects to, or '' when base_url is not set. */
    private function mcpEndpoint(): string
    {
        return $this->interfaceUrl() === '' ? '' : $this->interfaceUrl() . '/mcp';
    }

    // ---------------------------------------------------------------- calls --

    /**
     * One request from the web tier: the key from the Authorization header and the decoded body.
     *
     * @param array<string, mixed> $payload key, message, ip
     * @return array<string, mixed>
     */
    private function mcpCall(array $payload): array
    {
        $answer = $this->mcpAnswer((string) ($payload['key'] ?? ''), $payload['message'] ?? null, (string) ($payload['ip'] ?? ''));

        // Encoded here, in the daemon. The bridge decodes JSON into PHP arrays, which turns an
        // empty object (a tool with no arguments, the answer to ping) into an empty list, and
        // Claude Code then refuses the whole tool list. The web tier sends this text unchanged.
        $json = $answer['body'] === null
            ? null
            : json_encode($answer['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if (is_string($json) && strlen((string) json_encode($json, JSON_UNESCAPED_SLASHES)) > self::MCP_REPLY_MAX) {
            $json = json_encode(Server::error(self::mcpMessageId($payload['message'] ?? null), Server::INTERNAL_ERROR, 'The answer is too big to send. Ask for less at once: fewer calls in one request, or fewer lines.'));
        }

        unset($answer['body']);

        return $answer + ['json' => is_string($json) ? $json : null];
    }

    /**
     * Answer one MCP message (or a batch) for the holder of a key. Used by the HTTP route
     * through the bridge, and by `wgl mcp` on the server (ip 'stdio').
     *
     * @return array{status: int, body: array<mixed>|null, retry_after?: int}
     */
    public function mcpAnswer(string $key, mixed $message, string $ip): array
    {
        if ($this->config->get('mcp.enabled', true) === false) {
            return ['status' => 404, 'body' => null];
        }

        $stdio = $ip === 'stdio';
        // The key is looked up first: a right key is never made to wait, even from an address
        // that sent wrong ones (one office, or every visitor behind one reverse proxy). A key has
        // 256 random bits, so the wait is only there to stop someone hammering the lookup.
        $row = preg_match('/^wgl_[A-Za-z0-9_-]{43}$/D', $key) === 1
            ? $this->db->selectOne(
                'SELECT k.id, k.user_id, k.name, k.can, u.email, u.is_owner
                 FROM mcp_keys k JOIN users u ON u.id = k.user_id WHERE k.key_hash = ?',
                [hash('sha256', $key)]
            )
            : null;

        if ($row === null) {
            $throttle = new LoginThrottle($this->db, $this->clock, self::MCP_WRONG_KEYS, 900, 3600);
            $wait = $stdio ? 0 : $throttle->retryAfter('', $ip);

            if ($wait > 0) {
                return [
                    'status' => 429,
                    'body' => Server::error(null, -32000, 'Too many wrong keys from this address. Try again in ' . max(1, (int) ceil($wait / 60)) . ' minutes.'),
                    'retry_after' => $wait,
                ];
            }

            if (!$stdio) {
                $throttle->recordFailure('', $ip);
            }

            $this->logger->security('MCP call refused: unknown key', ['ip' => $ip]);

            return [
                'status' => 401,
                'body' => Server::error(self::mcpMessageId($message), -32001, 'This key is not known here, or it was removed. '
                    . 'Make a key in Webgentic: Settings, Sign-ins and AI apps, "Connect an AI app".'),
            ];
        }

        $this->db->execute('UPDATE mcp_keys SET last_used_at = ? WHERE id = ?', [$this->clock->now(), (int) $row['id']]);
        // One person's apps cannot keep the daemon busy for everyone else: the 8 seconds above are
        // per request, and a right key is never throttled, so requests back to back are counted.
        $person = (int) $row['user_id'];
        $now = microtime(true);
        $spent = $this->mcpSpent[$person] ?? ['from' => $now, 'seconds' => 0.0];

        if ($now - $spent['from'] >= 60) {
            $spent = ['from' => $now, 'seconds' => 0.0];
        }

        if ($spent['seconds'] >= self::MCP_PERSON_SECONDS) {
            $wait = max(1, (int) ceil($spent['from'] + 60 - $now));

            return [
                'status' => 429,
                'body' => Server::error(self::mcpMessageId($message), -32000, 'The AI apps of ' . $row['email'] . ' have used their share of Webgentic\'s time for this minute. Try again in ' . $wait . ' seconds.'),
                'retry_after' => $wait,
            ];
        }

        $this->mcpUntil = $now + self::MCP_REQUEST_SECONDS;
        $tools = array_values(array_filter(self::mcpToolList(), static fn (array $tool): bool => $tool['can'] === 'read' || $row['can'] === 'propose'));
        $server = new Server(
            array_map(static function (array $tool): array {
                unset($tool['can']);

                return $tool;
            }, $tools),
            fn (string $name, array $arguments): string => $this->mcpTool($row, $name, $arguments, $ip),
            \Webgentic\Local\App::VERSION,
            $this->mcpInstructions((string) $row['can']),
            function (string $tool, \Throwable $e) use ($row): void {
                $this->logger->error('MCP tool failed', ['tool' => $tool, 'key' => (int) $row['id'], 'error' => $e->getMessage()]);
            }
        );
        $reply = $server->handle($message);
        $spent['seconds'] += microtime(true) - $now;
        $this->mcpSpent[$person] = $spent;

        return ['status' => $reply === null ? 202 : 200, 'body' => $reply];
    }

    /** The id of a single request, so even a refusal can be matched to what was asked. */
    private static function mcpMessageId(mixed $message): string|int|null
    {
        $id = is_array($message) ? ($message['id'] ?? null) : null;

        return is_string($id) || is_int($id) ? $id : null;
    }

    private function mcpInstructions(string $can): string
    {
        return 'Webgentic Local on ' . $this->siteName() . '. Call site_overview first: it has the owner\'s notes '
            . 'for AI, which you must follow, and a map of the site. You can read the site\'s files, except passwords, '
            . 'keys and Webgentic\'s own files. '
            . ($can === 'propose'
                ? 'To change the site, call propose_change: the change waits in Webgentic until a person reviews and '
                    . 'publishes it. You cannot publish, and nothing reaches the live site until they do.'
                : 'This key can only look. To suggest changes, the owner makes a key that can suggest changes.');
    }

    /**
     * What an AI app can do here. `can` is the permission a key needs; tools/list leaves out
     * what the key cannot use, and mcpTool() checks again.
     *
     * @return list<array<string, mixed>>
     */
    public static function mcpToolList(): array
    {
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];
        $none = new \stdClass();

        return [
            [
                'name' => 'site_overview',
                'title' => 'About this website',
                'description' => 'Start here. The website, what Webgentic sees (changes waiting for review, problems), '
                    . 'the owner\'s notes for AI (follow them), house words, where changes are allowed, and a map of the '
                    . 'site\'s files.',
                'inputSchema' => ['type' => 'object', 'properties' => $none],
                'annotations' => $read,
                'can' => 'read',
            ],
            [
                'name' => 'list_files',
                'title' => 'List files',
                'description' => 'Files in a folder of the website, with their sizes. Folders of dependencies, caches '
                    . 'and uploads are skipped unless you name one. At most 500 paths.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'folder' => ['type' => 'string', 'description' => 'A folder inside the website, such as wp-content/themes/my-theme. Empty for the whole site.'],
                        'match' => ['type' => 'string', 'description' => 'Only paths that match this pattern, such as *.php or */templates/*.'],
                    ],
                ],
                'annotations' => $read,
                'can' => 'read',
            ],
            [
                'name' => 'read_file',
                'title' => 'Read a file',
                'description' => 'One file of the website as it is live now, with line numbers. Long files come in parts: '
                    . 'use from_line to read on. Passwords, keys and Webgentic\'s own files are refused.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'A path inside the website, such as wp-content/themes/my-theme/header.php.'],
                        'from_line' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The first line to read (1 by default).'],
                        'lines' => ['type' => 'integer', 'minimum' => 1, 'description' => 'How many lines to read (as many as fit by default).'],
                    ],
                    'required' => ['path'],
                ],
                'annotations' => $read,
                'can' => 'read',
            ],
            [
                'name' => 'search_files',
                'title' => 'Search the files',
                'description' => 'Find words in the website\'s templates, styles, scripts and text files, ignoring case. '
                    . 'Answers with the path, line number and line of each match, at most 100.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'text' => ['type' => 'string', 'description' => 'The words to find, exactly as written (case does not matter).'],
                        'folder' => ['type' => 'string', 'description' => 'Only look in this folder.'],
                        'match' => ['type' => 'string', 'description' => 'Only files whose path matches this pattern, such as *.php.'],
                    ],
                    'required' => ['text'],
                ],
                'annotations' => $read,
                'can' => 'read',
            ],
            [
                'name' => 'list_changes',
                'title' => 'List changes',
                'description' => 'Changes in Webgentic, newest first: waiting for review, published, undone or not made.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'state' => ['type' => 'string', 'enum' => ['all', 'waiting', 'published', 'undone', 'not_made'], 'description' => 'Only changes in this state (all by default).'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'How many (20 by default).'],
                    ],
                ],
                'annotations' => $read,
                'can' => 'read',
            ],
            [
                'name' => 'show_change',
                'title' => 'Show a change',
                'description' => 'One change: what was asked, its state, who and when, its files and its patch.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['number' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The change number, as list_changes shows it.']],
                    'required' => ['number'],
                ],
                'annotations' => $read,
                'can' => 'read',
            ],
            [
                'name' => 'propose_change',
                'title' => 'Suggest a change',
                'description' => 'Suggest a change to the website. It is checked (allowed folders, no secrets, PHP and JSON '
                    . 'syntax) and waits in Webgentic until a person reviews and publishes it; nothing reaches the live site '
                    . 'before that. Use edits to replace text in a file (old_text must appear exactly once; read the file '
                    . 'first), and files to send a new file or a whole new version. Files are applied first, then edits.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'A short name for the change, as a person would say it, such as "Bigger phone number in the header".'],
                        'why' => ['type' => 'string', 'description' => 'What the change does and why, in plain words for the person reviewing it.'],
                        'edits' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'path' => ['type' => 'string'],
                                    'old_text' => ['type' => 'string', 'description' => 'Text in the file now, exactly, appearing once.'],
                                    'new_text' => ['type' => 'string', 'description' => 'What it becomes.'],
                                ],
                                'required' => ['path', 'old_text', 'new_text'],
                            ],
                        ],
                        'files' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'path' => ['type' => 'string'],
                                    'content' => ['type' => 'string', 'description' => 'The whole file as it should read.'],
                                ],
                                'required' => ['path', 'content'],
                            ],
                        ],
                    ],
                    'required' => ['title'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
                'can' => 'propose',
            ],
        ];
    }

    /**
     * Run one tool for the holder of a key.
     *
     * @param array<string, mixed> $key the key's row, with its person
     * @param array<string, mixed> $args
     */
    private function mcpTool(array $key, string $name, array $args, string $ip): string
    {
        $tool = array_values(array_filter(self::mcpToolList(), static fn (array $tool): bool => $tool['name'] === $name))[0] ?? null;

        if ($tool === null || ($tool['can'] === 'propose' && $key['can'] !== 'propose')) {
            throw new UserFacingException('This key can only look. The owner can make a key that can suggest changes.');
        }

        if ($this->mcpUntil > 0 && microtime(true) > $this->mcpUntil) {
            throw new UserFacingException('This request has run for too long. Send the rest as separate requests.');
        }

        $subject = match ($name) {
            'read_file' => self::oneLine($args['path'] ?? '', 300),
            'search_files' => self::oneLine($args['text'] ?? '', 100),
            'show_change' => (string) (int) ($args['number'] ?? 0),
            default => '',
        };
        $this->audit('mcp-key:' . (int) $key['id'], 'mcp.' . $name, $subject, (string) $key['name'], $ip);
        $userId = (int) $key['user_id'];

        return match ($name) {
            'site_overview' => $this->mcpOverview($key),
            'list_files' => $this->mcpListFiles($args),
            'read_file' => $this->mcpReadFile($args),
            'search_files' => $this->mcpSearch($args),
            'list_changes' => $this->mcpListChanges($userId, $args),
            'show_change' => $this->mcpShowChange($userId, $args),
            'propose_change' => $this->mcpPropose($key, $args, $ip),
        };
    }

    // ---------------------------------------------------------------- tools --

    /** @param array<string, mixed> $key */
    private function mcpOverview(array $key): string
    {
        $state = $this->statusReport();
        $userId = (int) $key['user_id'];
        // Only this person's changes, as list_changes shows them: the site-wide report also
        // counts and names everyone else's.
        $mine = 'FROM changes c JOIN conversations v ON v.id = c.conversation_id WHERE (v.user_id = ? OR c.handed_to = ?)';
        $waiting = (int) ($this->db->selectOne('SELECT COUNT(*) AS n ' . $mine . ' AND c.status = \'proposed\'', [$userId, $userId])['n'] ?? 0);
        $last = $this->db->selectOne('SELECT c.id, c.decided_at ' . $mine . ' AND c.status = \'applied\' ORDER BY c.decided_at DESC, c.id DESC LIMIT 1', [$userId, $userId]);
        $lines = ['Website: ' . $state['site'] . ' (' . $this->adapter->label() . ').'];
        $lines[] = 'Webgentic Local ' . $state['version'] . '. You are connected as ' . $key['email'] . ' with the key "' . $key['name'] . '", which can '
            . ($key['can'] === 'propose' ? 'look and suggest changes.' : 'only look.');
        $lines[] = 'Waiting for review: ' . $waiting . '. Last published: '
            . ($last === null ? 'nothing yet.' : '#' . (int) $last['id'] . ' "' . $this->titleOf((int) $last['id']) . '", ' . gmdate('Y-m-d H:i', (int) $last['decided_at']) . ' UTC.') . ' (Your own changes only.)';

        // The health checks and the site watch are the owner's alone, as they are in the browser.
        $owner = (int) ($key['is_owner'] ?? 0) === 1;

        foreach ($owner ? $state['problems'] : [] as $problem) {
            // The site-wide count of timed publishes that failed is everyone's: this person's below.
            if (preg_match('/set to publish or undo by (itself|themselves) could not\.$/', $problem) === 1) {
                continue;
            }

            $lines[] = 'Problem: ' . $problem;
        }

        $late = (int) ($this->db->selectOne('SELECT COUNT(*) AS n ' . $mine . ' AND c.schedule_error IS NOT NULL AND c.status IN (\'proposed\', \'applied\')', [$userId, $userId])['n'] ?? 0);

        if ($late > 0) {
            $lines[] = 'Problem: ' . ($late === 1 ? 'One of your changes set to publish or undo by itself could not.' : $late . ' of your changes set to publish or undo by themselves could not.');
        }

        foreach ($state['notes'] as $note) {
            // A pause stops everyone's publishing, so everyone is told of it.
            if ($owner || str_starts_with($note, 'Publishing is paused')) {
                $lines[] = 'Note: ' . $note;
            }
        }

        $lines[] = '';
        $lines[] = 'How changes work here:';
        $lines[] = '- Read the files with list_files, read_file and search_files. Passwords, keys and Webgentic\'s own files are refused.';
        $lines[] = $key['can'] === 'propose'
            ? '- To change something, call propose_change. It waits in Webgentic until a person reviews and publishes it. You cannot publish.'
            : '- This key can only look. The owner can make a key that can suggest changes.';
        $paths = array_map(
            static fn (string $p): string => in_array(trim($p, '/'), ['', '.'], true) ? 'the whole site folder' : trim($p, '/') . '/',
            $this->adapter->contentPaths(),
        );
        $lines[] = '- Changes are allowed in: ' . implode(', ', array_unique($paths)) . ' (paths are relative to the site folder).';

        $notes = trim($this->setting('notes'));

        if ($notes !== '') {
            $lines[] = '';
            $lines[] = 'The owner\'s notes for AI (follow them):';
            $lines[] = $notes;
        }

        $rules = self::houseWordRules($this->setting('house_words'));

        if ($rules !== []) {
            $lines[] = '';
            $lines[] = 'House words (write the second, never the first):';

            foreach ($rules as $rule) {
                $lines[] = '- ' . $rule['avoid'] . ($rule['use'] !== '' ? ' -> ' . $rule['use'] : ' (do not use)');
            }
        }

        if ($this->setting('site_map') !== 'off') {
            try {
                $map = trim($this->siteMap()['text']);
            } catch (\Throwable $e) {
                $map = '';
            }

            if ($map !== '') {
                $lines[] = '';
                $lines[] = 'A map of the site\'s files, made by Webgentic (it may be an hour old; read a file before relying on it):';
                $lines[] = $map;
            }
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $args */
    private function mcpListFiles(array $args): string
    {
        $folder = $this->mcpFolder($args['folder'] ?? '');
        $match = self::mcpPattern($args['match'] ?? '');
        $found = [];
        $walk = $this->mcpWalk($folder, function (string $relative, string $full) use ($match, &$found): bool {
            if ($match === '' || self::mcpGlob($match, $relative) || self::mcpGlob($match, basename($relative))) {
                $found[] = mb_scrub($relative, 'UTF-8') . '  (' . self::mcpSize((int) @filesize($full)) . ')';
            }

            return count($found) < self::MCP_LIST_MAX;
        });

        if ($found === []) {
            return 'No files' . ($match !== '' ? ' matching ' . $match : '') . ' in ' . ($folder === '' ? 'the website' : $folder) . '.'
                . ($walk['skipped'] !== [] ? ' Skipped: ' . implode(', ', $walk['skipped']) . ' (name one as the folder to look inside).' : '');
        }

        $more = count($found) >= self::MCP_LIST_MAX || $walk['stopped'];

        return implode("\n", $found)
            . ($more ? "\n(There are more. Narrow it with folder or match.)" : '')
            . ($walk['skipped'] !== [] ? "\nSkipped folders: " . implode(', ', array_slice($walk['skipped'], 0, 20)) . (count($walk['skipped']) > 20 ? ', and more' : '') . ' (name one as the folder to look inside).' : '');
    }

    /** @param array<string, mixed> $args */
    private function mcpReadFile(array $args): string
    {
        $relative = $this->mcpPath($args['path'] ?? null);
        $full = $this->mcpReadable($relative);
        $size = (int) @filesize($full);

        if ($size > self::MCP_FILE_MAX) {
            throw new UserFacingException($relative . ' is ' . self::mcpSize($size) . ', too big to read here (2 MB at most).');
        }

        $text = (string) @file_get_contents($full);

        // Anywhere in the file: UTF-16 text has a null byte in every other place, and the checks
        // below would read past a password written that way.
        if (str_contains($text, "\0")) {
            throw new UserFacingException($relative . ' is not a text file.');
        }

        // An older file in Latin-1 or Windows-1252: what is not UTF-8 shows as "?".
        $text = mb_scrub($text, 'UTF-8');

        $secrets = $this->secretScanner()->scanText($text);

        if ($secrets !== []) {
            throw new UserFacingException($relative . ' holds something that looks like a password or key (' . implode(', ', array_unique($secrets)) . '), so Webgentic does not hand it out.');
        }

        if (self::mcpPasswordLike($text, self::mcpLoose($relative))) {
            throw new UserFacingException($relative . ' sets what looks like a password or key, so Webgentic does not hand it out.');
        }

        $all = $text === '' ? [] : preg_split('/\r\n|\n|\r/', $text);
        $all = is_array($all) ? $all : [];

        if ($all !== [] && end($all) === '') {
            array_pop($all);
        }

        $total = count($all);
        $from = max(1, (int) ($args['from_line'] ?? 1));
        $want = isset($args['lines']) ? max(1, (int) $args['lines']) : PHP_INT_MAX;

        if ($total === 0) {
            return $relative . ' is empty.';
        }

        if ($from > $total) {
            throw new UserFacingException($relative . ' has ' . $total . ' lines.');
        }

        $out = [];
        $bytes = 0;
        $last = $from - 1;

        for ($n = $from; $n <= $total && $n - $from < $want; $n++) {
            $line = $n . "\t" . $all[$n - 1];
            $bytes += strlen($line) + 1;

            if ($bytes > self::MCP_READ_MAX && $out !== []) {
                break;
            }

            $out[] = $line;
            $last = $n;
        }

        $head = $relative . ', lines ' . $from . ' to ' . $last . ' of ' . $total
            . ($last < $total ? ' (read on with from_line ' . ($last + 1) . ')' : '') . ':';

        return $head . "\n" . implode("\n", $out);
    }

    /** @param array<string, mixed> $args */
    private function mcpSearch(array $args): string
    {
        $needle = is_string($args['text'] ?? null) ? mb_scrub((string) $args['text'], 'UTF-8') : '';

        if (trim($needle) === '' || mb_strlen($needle) > 300 || str_contains($needle, "\n")) {
            throw new UserFacingException('Give the words to find: one line, up to 300 characters.');
        }

        $folder = $this->mcpFolder($args['folder'] ?? '');
        $match = self::mcpPattern($args['match'] ?? '');
        $scanner = $this->secretScanner();
        $hits = [];
        $files = 0;
        $held = [];
        $walk = $this->mcpWalk($folder, function (string $relative, string $full) use ($needle, $match, $scanner, &$hits, &$files, &$held): bool {
            $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

            if (!in_array($extension, self::MCP_TEXT, true) || ($match !== '' && !self::mcpGlob($match, $relative) && !self::mcpGlob($match, basename($relative)))) {
                return true;
            }

            if ((int) @filesize($full) > 1048576) {
                return true;
            }

            $text = (string) @file_get_contents($full);

            // A file with null bytes (UTF-16, or not text) is not searched: see read_file.
            if (str_contains($text, "\0")) {
                return true;
            }

            $text = mb_scrub($text, 'UTF-8');

            // Judged before the words are looked for: an answer that differed when they were in
            // such a file would give a password away a letter at a time. The whole file is
            // judged, as a key over several lines has lines that look like nothing on their own.
            if ($scanner->scanText($text) !== [] || self::mcpPasswordLike($text, self::mcpLoose($relative))) {
                $held[] = mb_scrub($relative, 'UTF-8');

                return true;
            }

            $files++;

            if (mb_stripos($text, $needle, 0, 'UTF-8') === false) {
                return true;
            }

            foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $index => $line) {
                if (mb_stripos($line, $needle, 0, 'UTF-8') === false) {
                    continue;
                }

                $shown = trim($line);
                $shown = mb_strlen($shown) > self::MCP_LINE_MAX ? mb_substr($shown, 0, self::MCP_LINE_MAX) . ' [cut]' : $shown;
                        $hits[] = mb_scrub($relative, 'UTF-8') . ':' . ($index + 1) . ': ' . $shown;

                if (count($hits) >= self::MCP_SEARCH_MAX) {
                    return false;
                }
            }

            return true;
        });

        $note = $held === [] ? '' : "\n(Not searched, as they hold what looks like a password or key: " . implode(', ', array_slice($held, 0, 10))
            . (count($held) > 10 ? ' and ' . (count($held) - 10) . ' more' : '') . '.)';

        if ($hits === []) {
            return 'No match for "' . $needle . '" in ' . $files . ' text files' . ($folder !== '' ? ' in ' . $folder : '') . '.'
                . ($walk['stopped'] ? ' The search stopped early: narrow it with folder or match.' : '')
                . ($walk['skipped'] !== [] ? ' Skipped: ' . implode(', ', array_slice($walk['skipped'], 0, 10)) . '.' : '')
                . $note;
        }

        return implode("\n", $hits)
            . (count($hits) >= self::MCP_SEARCH_MAX || $walk['stopped'] ? "\n(There may be more. Narrow it with folder or match.)" : '')
            . $note;
    }

    /**
     * @param array<string, mixed> $args
     */
    private function mcpListChanges(int $userId, array $args): string
    {
        $states = ['waiting' => ['proposed'], 'published' => ['applied'], 'undone' => ['reverted'], 'not_made' => ['refused', 'rejected', 'revert_conflict']];
        $state = is_string($args['state'] ?? null) ? $args['state'] : 'all';
        $limit = min(100, max(1, (int) ($args['limit'] ?? 20)));
        $where = '';
        $params = [$userId, $userId];

        if (isset($states[$state])) {
            $where = ' AND c.status IN (' . implode(', ', array_fill(0, count($states[$state]), '?')) . ')';
            $params = array_merge($params, $states[$state]);
        }

        $rows = $this->db->select(
            'SELECT c.id, c.title, c.status, c.created_at, c.decided_at,
                    (SELECT COUNT(*) FROM change_files f WHERE f.change_id = c.id) AS files,
                    (SELECT COALESCE(NULLIF(a.display_name, \'\'), a.email) FROM users a WHERE a.id = v.user_id) AS asked_by
             FROM changes c JOIN conversations v ON v.id = c.conversation_id
             WHERE (v.user_id = ? OR c.handed_to = ?)' . $where . '
             ORDER BY c.id DESC LIMIT ' . $limit,
            $params
        );

        if ($rows === []) {
            return 'No changes' . ($state !== 'all' ? ' in that state' : '') . ' yet.';
        }

        return implode("\n", array_map(fn (array $row): string => '#' . (int) $row['id'] . '  ' . self::mcpState((string) $row['status'])
            . '  ' . gmdate('Y-m-d H:i', (int) $row['created_at']) . ' UTC  ' . $this->titleOf((int) $row['id'])
            . '  (' . (int) $row['files'] . ((int) $row['files'] === 1 ? ' file' : ' files') . ', asked by ' . $row['asked_by'] . ')', $rows));
    }

    /** @param array<string, mixed> $args */
    private function mcpShowChange(int $userId, array $args): string
    {
        $change = $this->ownedChange(['change_id' => (int) ($args['number'] ?? 0), 'user_id' => $userId]);
        $id = (int) $change['id'];
        $files = $this->db->select('SELECT path, operation, lines_added, lines_removed FROM change_files WHERE change_id = ? ORDER BY path', [$id]);
        $request = $this->db->selectOne(
            'SELECT t.prompt FROM turns t WHERE t.conversation_id = ? AND t.phase = \'plan\' AND ? IS NOT NULL AND t.id <= ? ORDER BY t.id DESC LIMIT 1',
            [(int) $change['conversation_id'], $change['turn_id'], (int) ($change['turn_id'] ?? 0)]
        );
        $lines = [
            'Change #' . $id . ': ' . $this->titleOf($id),
            'State: ' . self::mcpState((string) $change['status']) . '. Made ' . gmdate('Y-m-d H:i', (int) $change['created_at']) . ' UTC'
                . ($change['decided_at'] !== null ? ', decided ' . gmdate('Y-m-d H:i', (int) $change['decided_at']) . ' UTC' : '') . '.',
        ];

        if ($request !== null && trim((string) $request['prompt']) !== '') {
            $lines[] = 'Asked: ' . trim((string) $request['prompt']);
        }

        if (trim((string) $change['summary']) !== '') {
            $lines[] = 'What it does: ' . trim((string) $change['summary']);
        }

        if ($this->isRecorded($change['turn_id'] ?? null)) {
            $lines[] = RecordedAnswers::MARK . '.';
        }

        if (trim((string) ($change['note'] ?? '')) !== '') {
            $lines[] = 'Note: ' . trim((string) $change['note']);
        }

        if (($change['refused_reason'] ?? null) !== null && $change['status'] === 'refused') {
            $lines[] = 'Why it was not made: ' . $change['refused_reason'];
        }

        if ($this->interfaceUrl() !== '') {
            $lines[] = 'Review it in Webgentic: ' . $this->interfaceUrl() . '/#change=' . $id;
        }

        foreach ($files as $file) {
            $lines[] = 'File: ' . $file['path'] . ' (' . $file['operation'] . ', +' . (int) $file['lines_added'] . ' -' . (int) $file['lines_removed'] . ')';
        }

        try {
            $patch = $this->patchText($id);
        } catch (UserFacingException $e) {
            $patch = '';
        }

        $private = array_filter($files, fn (array $file): bool => !$this->denyList()->mayReadOverMcp($this->appRootPath() . '/' . $file['path'])->allowed);

        if ($patch !== '' && $private !== []) {
            // The patch holds the lines around each edit and every line a change removes.
            $lines[] = '';
            $lines[] = 'The patch is not shown here: it touches a file an AI app may not read (' . implode(', ', array_column($private, 'path')) . '). Review it in Webgentic.';
            $patch = '';
        }

        if ($patch !== '' && ($this->secretScanner()->scanText($patch) !== [] || self::mcpPatchPasswordLike($patch))) {
            // The lines around a change are copied from the file, and the scanner that checks a
            // change looks only at the lines it adds.
            $lines[] = '';
            $lines[] = 'The patch is not shown here: it holds what looks like a password or key. Review it in Webgentic.';
            $patch = '';
        }

        if ($patch !== '') {
            $lines[] = '';
            $lines[] = strlen($patch) > self::MCP_PATCH_MAX ? mb_strcut($patch, 0, self::MCP_PATCH_MAX, 'UTF-8') . "\n[The patch is longer; the rest is left out.]" : $patch;
        }

        return implode("\n", $lines);
    }

    /**
     * A suggestion from an AI app, as a change waiting for review: like a patch file (see
     * changeFromPatch), from edits and whole files instead of a diff.
     *
     * @param array<string, mixed> $key
     * @param array<string, mixed> $args
     */
    private function mcpPropose(array $key, array $args, string $ip): string
    {
        $title = self::oneLine($args['title'] ?? null, self::CHANGE_TITLE_MAX);
        $why = is_string($args['why'] ?? null) ? trim(mb_substr(mb_scrub((string) $args['why'], 'UTF-8'), 0, 2000)) : '';
        $edits = $args['edits'] ?? [];
        $files = $args['files'] ?? [];

        if ($title === '') {
            throw new UserFacingException('Give the change a short title, as a person would say it.');
        }

        if (!is_array($edits) || !is_array($files) || ($edits !== [] && !array_is_list($edits)) || ($files !== [] && !array_is_list($files))) {
            throw new UserFacingException('edits and files are lists.');
        }

        if ($edits === [] && $files === []) {
            throw new UserFacingException('Send at least one edit or file.');
        }

        if (count($edits) > self::MCP_PROPOSE_EDITS || count($files) > self::MCP_PROPOSE_FILES) {
            throw new UserFacingException('One suggestion holds at most ' . self::MCP_PROPOSE_EDITS . ' edits and ' . self::MCP_PROPOSE_FILES . ' files. Split it into smaller changes.');
        }

        $bytes = 0;

        foreach ([...$edits, ...$files] as $item) {
            if (!is_array($item) || !is_string($item['path'] ?? null)) {
                throw new UserFacingException('Each edit and file needs a path.');
            }

            foreach (['old_text', 'new_text', 'content'] as $field) {
                if (array_key_exists($field, $item) && !is_string($item[$field])) {
                    throw new UserFacingException($field . ' must be text.');
                }

                $bytes += strlen((string) ($item[$field] ?? ''));
            }
        }

        if ($bytes > self::MCP_PROPOSE_BYTES) {
            throw new UserFacingException('The suggestion is more than 1 MB. Split it into smaller changes.');
        }

        $userId = (int) $key['user_id'];
        $waiting = (int) ($this->db->selectOne(
            'SELECT COUNT(*) AS n FROM changes c JOIN conversations v ON v.id = c.conversation_id
             WHERE v.user_id = ? AND c.status = \'proposed\' AND c.plan LIKE \'Suggested by an AI app over MCP%\'',
            [$userId]
        )['n'] ?? 0);

        if ($waiting >= self::MCP_WAITING_MAX) {
            throw new UserFacingException('There are already ' . self::MCP_WAITING_MAX . ' suggestions from AI apps waiting for ' . $key['email']
                . ' to review. Ask them to review those first.');
        }

        $changeId = 0;
        $contents = [];
        $conversation = $this->conversationCreate(['user_id' => $userId, 'title' => 'From ' . $key['name'] . ': ' . $title]);
        $conversationId = (int) $conversation['id'];

        try {
            $this->db->execute(
                'INSERT INTO changes (conversation_id, summary, plan, title, status, created_at)
                 VALUES (?, \'\', ?, ?, \'proposed\', ?)',
                [$conversationId, 'Suggested by an AI app over MCP (key "' . $key['name'] . '").', $title, $this->clock->now()]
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

            /** @var array<string, string|null> $contents path => the file as it will read (null: not on the site) */
            $contents = [];
            $touch = function (string $raw) use (&$contents, $stage, $fail): string {
                $relative = mb_strlen($raw) > 500 ? null : Stage::cleanRelative(ltrim(str_replace('\\', '/', trim($raw)), '/'));

                if ($relative === null) {
                    $fail('"' . mb_substr($raw, 0, 100) . '" is not a path inside the website.');
                }

                // .wgl/ is Webgentic's own folder in a stage: .wgl/deletions names files to
                // delete, and a deletion's patch holds the whole file.
                if (preg_match('#(^|/)\.wgl(/|$)#i', $relative) === 1) {
                    $fail($relative . ': Webgentic may not change this file.');
                }

                if (!array_key_exists($relative, $contents)) {
                    $verdict = $stage->add($relative);

                    if (!$verdict->allowed) {
                        $fail($relative . ': Webgentic may not change this file. ' . self::plainReason((string) $verdict->reason, $this->appRootPath()));
                    }

                    $contents[$relative] = $stage->readLive($relative);

                    // Before anything is compared with it: an answer that depends on a file's text
                    // ("old_text was not found", or a later edit failing) would let an app read a
                    // file one guess at a time.
                    if ($contents[$relative] !== null && !$this->mcpMayHandOut($relative, (string) $contents[$relative])) {
                        $fail($relative . ': an AI app may not change a file it may not read. It holds what looks like a password or key, '
                            . 'or Webgentic keeps it private. Change it in Webgentic instead.');
                    }
                }

                return $relative;
            };

            foreach ($files as $file) {
                $contents[$touch((string) $file['path'])] = (string) ($file['content'] ?? '');
            }

            foreach ($edits as $edit) {
                $relative = $touch((string) $edit['path']);
                $now = $contents[$relative];
                $old = (string) ($edit['old_text'] ?? '');
                $new = (string) ($edit['new_text'] ?? '');

                if ($now === null) {
                    $fail($relative . ' is not on the site. To make a new file, send it in files.');
                }

                if ($old === '') {
                    $fail('old_text is empty for ' . $relative . '. Copy the text to replace from the file.');
                }

                $found = substr_count($now, $old);

                // A file with Windows line endings, and text sent with plain ones.
                if ($found === 0 && str_contains($now, "\r\n") && !str_contains($old, "\r")) {
                    $old = str_replace("\n", "\r\n", $old);
                    $new = str_replace("\r\n", "\n", $new);
                    $new = str_replace("\n", "\r\n", $new);
                    $found = substr_count($now, $old);
                }

                if ($found === 0) {
                    $fail('old_text was not found in ' . $relative . '. Read the file again: it may have changed.');
                }

                if ($found > 1) {
                    $fail('old_text appears ' . $found . ' times in ' . $relative . '. Include more of the text around it so it appears once.');
                }

                $at = (int) strpos($now, $old);
                $contents[$relative] = substr($now, 0, $at) . $new . substr($now, $at + strlen($old));
            }

            foreach ($contents as $relative => $content) {
                if ($content !== null) {
                    Applier::writeAtomic($stage->stagedPath($relative), $content);
                }
            }

            $summary = 'Suggested by "' . $key['name'] . '", an AI app connected over MCP' . ($why !== '' ? ': ' . $why : '.');
            $result = $this->finaliseProposal($changeId, $summary, $summary);

            if (($result['refused'] ?? null) !== null) {
                // The app reads the reason and can try again; the refusal itself is in the security
                // log and the audit table, so no "Not made" row is kept in anyone's History.
                $this->db->execute('DELETE FROM changes WHERE id = ?', [$changeId]);

                throw new UserFacingException((string) $result['refused']);
            }

            $this->db->execute('UPDATE conversations SET updated_at = ? WHERE id = ?', [$this->clock->now(), $conversationId]);
            $this->audit('mcp-key:' . (int) $key['id'], 'change.from_mcp', (string) $changeId, count($contents) . ' files', $ip);
        } catch (\Throwable $e) {
            // Whatever went wrong, no half-made change waits in anyone's History.
            if ($changeId > 0) {
                try {
                    $this->stageFor($changeId)->destroy();
                } catch (\Throwable $ignored) {
                }

                $this->db->execute('DELETE FROM changes WHERE id = ? AND status = \'proposed\'', [$changeId]);
            }

            throw $e;
        } finally {
            // Nothing came of it: no empty conversation is left behind.
            $this->db->execute(
                'DELETE FROM conversations WHERE id = ? AND NOT EXISTS (SELECT 1 FROM changes WHERE conversation_id = ?)',
                [$conversationId, $conversationId]
            );
        }

        $paths = array_keys($contents);

        return 'Change #' . $changeId . ' "' . $title . '" is waiting for ' . $key['email'] . ' to review in Webgentic. Nothing is on the live site '
            . 'until a person publishes it there.' . "\n"
            . 'Files: ' . implode(', ', $paths)
            . ($this->interfaceUrl() !== '' ? "\nReview it: " . $this->interfaceUrl() . '/#change=' . $changeId : '')
            . "\nCall show_change to read the patch. To change it again, suggest a new change.";
    }

    // -------------------------------------------------------------- helpers --

    /** A path inside the website, cleaned, or a refusal. */
    private function mcpPath(mixed $raw): string
    {
        $raw = is_string($raw) ? trim(str_replace('\\', '/', $raw)) : '';
        $relative = $raw === '' || mb_strlen($raw) > 500 ? null : Stage::cleanRelative(ltrim($raw, '/'));

        if ($relative === null) {
            throw new UserFacingException('Give a path inside the website, such as wp-content/themes/my-theme/style.css.');
        }

        return $relative;
    }

    /** A folder inside the website ('' for all of it), which must exist. */
    private function mcpFolder(mixed $raw): string
    {
        $raw = is_string($raw) ? trim(str_replace('\\', '/', $raw), " \t/") : '';

        if ($raw === '' || $raw === '.') {
            return '';
        }

        $relative = $this->mcpPath($raw);
        $full = $this->appRootPath() . '/' . $relative;
        $resolved = realpath($full);
        $root = realpath($this->appRootPath());

        if ($resolved === false || $root === false || !is_dir($resolved) || !self::mcpInside($resolved, $root)) {
            throw new UserFacingException('There is no folder ' . $relative . ' in the website.');
        }

        if (!$this->denyList()->mayReadOverMcp($full)->allowed) {
            throw new UserFacingException($relative . ' is out of reach: Webgentic keeps it private.');
        }

        return $relative;
    }

    /** The full path of a file the AI may read, after every link in it is resolved. */
    private function mcpReadable(string $relative): string
    {
        $full = $this->appRootPath() . '/' . $relative;
        $resolved = realpath($full);
        $root = realpath($this->appRootPath());

        if ($resolved === false || $root === false || !is_file($resolved)) {
            throw new UserFacingException('There is no file ' . $relative . ' in the website.');
        }

        $verdict = $this->denyList()->mayReadOverMcp($full);

        if (!self::mcpInside($resolved, $root) || !$verdict->allowed) {
            throw new UserFacingException($relative . ' is out of reach: it holds passwords or keys, or it is part of Webgentic itself.');
        }

        return $resolved;
    }

    private static function mcpInside(string $path, string $root): bool
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $root), '/');

        return $path === $root || str_starts_with($path, $root . '/');
    }

    /**
     * Visit the files under a folder that the AI may read, in name order, without following
     * links out of the site. $visit returns false to stop.
     *
     * @param \Closure(string, string): bool $visit relative path, full path
     * @return array{stopped: bool, skipped: list<string>}
     */
    private function mcpWalk(string $folder, \Closure $visit): array
    {
        $root = realpath($this->appRootPath());

        if ($root === false) {
            return ['stopped' => false, 'skipped' => []];
        }

        $deny = $this->denyList();
        $started = microtime(true);
        $seen = 0;
        $skipped = [];
        $queue = [$folder];

        while ($queue !== []) {
            $current = array_shift($queue);
            $dir = $root . ($current === '' ? '' : '/' . $current);
            $names = @scandir($dir);

            if ($names === false) {
                continue;
            }

            $subfolders = [];

            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }

                if (++$seen > self::MCP_WALK_MAX || microtime(true) - $started > self::MCP_WALK_SECONDS || ($this->mcpUntil > 0 && microtime(true) > $this->mcpUntil)) {
                    return ['stopped' => true, 'skipped' => $skipped];
                }

                $relative = $current === '' ? $name : $current . '/' . $name;
                $full = $dir . '/' . $name;

                // A link is followed nowhere: what it points at may be outside the site.
                if (is_link($full)) {
                    continue;
                }

                if (is_dir($full)) {
                    if (in_array(strtolower($name), self::MCP_SKIP, true) || str_starts_with($name, '.')) {
                        $skipped[] = $relative;
                    } elseif ($deny->mayReadOverMcp($full)->allowed) {
                        $subfolders[] = $relative;
                    }

                    continue;
                }

                if (!is_file($full) || !$deny->mayReadOverMcp($full)->allowed) {
                    continue;
                }

                if (!$visit($relative, $full)) {
                    return ['stopped' => false, 'skipped' => $skipped];
                }
            }

            array_unshift($queue, ...$subfolders);
        }

        return ['stopped' => false, 'skipped' => $skipped];
    }

    /** A match pattern: one line, at most 200 characters and a few stars. */
    private static function mcpPattern(mixed $raw): string
    {
        $pattern = self::oneLine($raw ?? '', 200);

        if (substr_count($pattern, '*') > self::MCP_STARS_MAX) {
            throw new UserFacingException('A match pattern holds at most ' . self::MCP_STARS_MAX . ' stars (*).');
        }

        return $pattern;
    }

    /**
     * A file-name pattern: * is any run of characters, ? is one character, anything else is
     * itself ([...] classes are not supported). Case matters, as on the server. At worst the
     * pattern's length times the name's, unlike fnmatch, whose time grows with every star: one
     * pattern of stars could hold the daemon for minutes.
     */
    private static function mcpGlob(string $pattern, string $subject): bool
    {
        $p = 0;
        $s = 0;
        $star = -1;
        $mark = 0;
        $pn = strlen($pattern);
        $sn = strlen($subject);

        while ($s < $sn) {
            if ($p < $pn && ($pattern[$p] === '?' || $pattern[$p] === $subject[$s])) {
                $p++;
                $s++;
            } elseif ($p < $pn && $pattern[$p] === '*') {
                $star = $p++;
                $mark = $s;
            } elseif ($star >= 0) {
                $p = $star + 1;
                $s = ++$mark;
            } else {
                return false;
            }
        }

        while ($p < $pn && $pattern[$p] === '*') {
            $p++;
        }

        return $p === $pn;
    }

    /**
     * Text that sets a password, key or token to a value: a config file, a copy of one, or a
     * theme file with a database login in it. The secret scanner knows the shapes of keys; this
     * knows the shape of an assignment. For what an AI app may read, a false alarm is cheap.
     *
     * Every repeat is bounded, so a long line cannot hold the daemon, and a pattern that fails to
     * run (a backtrack limit on a host without the JIT) counts as a password, never as clean.
     * $loose also catches an unquoted value (`password: x`, `password = x`): for config files
     * and patches only, because in code that shape is everywhere.
     */
    private static function mcpPasswordLike(string $text, bool $loose = false): bool
    {
        $word = '(?:password|passwd|pwd|pass|secret|api_?key|apikey|token|auth_?key|private_?key|salt'
            . '|(?:encryption|crypt|signing|hmac)_?key|\\$pw\\b)';
        $patterns = [
            // define('DB_PASSWORD', '...')
            '/define\s*\(\s*[\'"][A-Z0-9_]{0,64}(?:PASSWORD|PASS|SECRET|KEY|SALT|TOKEN)[A-Z0-9_]{0,64}[\'"]\s*,\s*[\'"][^\'"]{4,512}[\'"]/i',
            // $db_pass = '...', 'password' => '...', "token": "...", $settings['hash_salt'] = '...',
            // $passwordDb = '...', 'secret_key' => '...', a passphrase with spaces
            '/' . $word . '[A-Za-z0-9_]{0,32}[\'"]?\]?\s*(?:=>|=|:)\s*[\'"][^\'"\n]{4,512}[\'"]/i',
            // mysqli_connect('host', 'user', 'password'), new PDO($dsn, 'user', 'password')
            '/(?:\bmysqli?_connect|\bmysql_connect|\bnew\s+\\\\?(?:PDO|mysqli|wpdb)|\bftp_login|\bssh2_auth_password|\bldap_bind)\s*\('
                . '[^;]{0,300}?[\'"][^\'"\n]{1,128}[\'"]\s*,\s*[\'"][^\'"\n]{1,128}[\'"]/i',
            // $mailer->setPassword('...')
            '/->set(?:Password|Secret|ApiKey|Token|Passphrase)\s*\(\s*[\'"][^\'"\n]{1,256}[\'"]/i',
            // Server=db;Password=...; and pgsql:host=x;password=...
            '/[;\'"]\s*(?:password|passwd|pwd)\s*=\s*[^;\'"\s]{3,}/i',
            // <add key="DbPassword" value="...">
            '/\bkey\s*=\s*"[^"]{0,64}(?:pass|secret|token)[^"]{0,64}"\s+value\s*=\s*"[^"]{1,512}"/i',
            // DB_PASSWORD=... and APP_KEY=... in an environment file
            '/^[ \t]*(?:export[ \t]+)?[A-Z0-9_]{0,64}(?:PASSWORD|PASSWD|PASS|SECRET|TOKEN|SALT|KEY)[A-Z0-9_]{0,64}[ \t]*=[ \t]*\S{4,}/m',
            // <password>...</password>, with or without CDATA
            '/<' . $word . '>\s*(?:<!\[CDATA\[)?[^<\]\s]{4,}/i',
            // mysql://user:password@host
            '/[a-z][a-z0-9+.-]{1,20}:\/\/[^\s\/:@\'"]{0,128}:[^\s\/@\'"]{3,128}@/i',
        ];

        if ($loose) {
            // password: x (YAML), password = x (ini, my.cnf)
            $patterns[] = '/^[ \t]*[A-Za-z0-9_.-]{0,64}' . $word . '[A-Za-z0-9_.-]{0,64}[ \t]*[:=][ \t]*[^\s\'"]{4,}/im';
        }

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) !== 0) {
                return true;
            }
        }

        return false;
    }

    /** A patch, judged as the lines it holds: a "-" or "+" in front must not hide a password line. */
    private static function mcpPatchPasswordLike(string $patch): bool
    {
        $plain = preg_replace('/^[-+ ]/m', '', $patch);

        return !is_string($plain) || self::mcpPasswordLike($plain, true);
    }

    /** A config-style file, where an unquoted `password: x` is a password: see mcpPasswordLike. */
    private static function mcpLoose(string $relative): bool
    {
        $name = strtolower(basename($relative));
        $extension = pathinfo($name, PATHINFO_EXTENSION);

        return str_starts_with($name, '.')
            || in_array($extension, ['yml', 'yaml', 'ini', 'cnf', 'conf', 'cfg', 'env', 'txt', 'properties', 'toml', 'neon'], true);
    }

    /** Whether read_file would hand this file out: the same checks, for a file an app wants to change. */
    private function mcpMayHandOut(string $relative, string $text): bool
    {
        if (
            !$this->denyList()->mayReadOverMcp($this->appRootPath() . '/' . $relative)->allowed
            || strlen($text) > self::MCP_FILE_MAX || str_contains($text, "\0")
        ) {
            return false;
        }

        $text = mb_scrub($text, 'UTF-8');

        return $this->secretScanner()->scanText($text) === [] && !self::mcpPasswordLike($text, self::mcpLoose($relative));
    }

    private static function mcpSize(int $bytes): string
    {
        return $bytes < 1024 ? $bytes . ' B' : ($bytes < 1048576 ? round($bytes / 1024, 1) . ' KB' : round($bytes / 1048576, 1) . ' MB');
    }

    private static function mcpState(string $status): string
    {
        return [
            'proposed' => 'Waiting for review', 'applied' => 'Published', 'rejected' => 'Turned down',
            'reverted' => 'Published, then undone', 'revert_conflict' => 'Undo refused', 'refused' => 'Not made',
        ][$status] ?? $status;
    }
}
