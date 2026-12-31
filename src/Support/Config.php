<?php

declare(strict_types=1);

namespace Webgentic\Local\Support;

use RuntimeException;

/**
 * The install's configuration, loaded from one PHP file that returns an array.
 *
 * The file lives outside the document root (default `/etc/webgentic-local/config.php`, mode
 * 0600, readable by the agent user only). `bin/wgl doctor` fails if it finds the file inside a
 * document root, because it holds the pepper and the CMS shared secret. The web tier reads a
 * separate, smaller file (`web.php`) built from webSubset().
 *
 * There is no environment-variable or .env support, and the file includes nothing else.
 */
final class Config
{
    /** @var array<string, mixed> */
    private array $values;

    /**
     * @param array<string, mixed> $values Already-merged configuration values.
     */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    /**
     * Load configuration from a PHP file that returns an array.
     *
     * @param string $path Absolute path to the config file.
     * @throws RuntimeException if the file is missing or does not return an array.
     */
    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException(
                'Configuration file not found at ' . $path . '. Run: php bin/wgl install'
            );
        }

        return new self(array_replace_recursive(self::defaults(), self::values($path)));
    }

    /**
     * What a settings file returns, without the defaults.
     *
     * The file is PHP, so reading it runs it. config.php belongs to the agent's user, so that the
     * service can be told apart from everybody else on the server; root must not run what that user
     * could have written there. For root the file's owner reads it, away from root's terminal and
     * for 20 seconds at most, and root takes the values only.
     *
     * @return array<string, mixed>
     * @throws RuntimeException if the file cannot be read or does not return an array.
     */
    public static function values(string $path): array
    {
        // PHP without its posix part: Linux shows this process as a folder of the user it runs as.
        $me = function_exists('posix_geteuid') ? posix_geteuid() : (DIRECTORY_SEPARATOR === '/' ? @fileowner('/proc/self') : 1);
        $owner = fileowner($path);

        if ($me === false || $owner === false) {
            throw new RuntimeException('Who owns ' . $path . ' could not be read, so it was not run.');
        }

        if ($me !== 0 || $owner === 0) {
            /** @psalm-suppress UnresolvableInclude */
            $values = require $path;
        } else {
            $name = function_exists('posix_getpwuid') ? (string) (posix_getpwuid($owner)['name'] ?? '') : '';
            $values = $name === '' ? null : self::readBy($name, $path);
        }

        if (!is_array($values)) {
            throw new RuntimeException('Configuration file ' . $path . ' must return an array.');
        }

        return $values;
    }

    /** @return list<string> Prints what the file returns, as JSON. */
    public static function readCommand(string $user, string $path): array
    {
        return [
            'setsid', '-w', 'timeout', '-k', '5', '20', 'runuser', '-u', $user, '--', PHP_BINARY, '-r',
            'echo json_encode(require $argv[1], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);', '--', $path,
        ];
    }

    private static function readBy(string $user, string $path): mixed
    {
        $said = self::said(self::readCommand($user, $path));

        return $said === null ? null : json_decode($said, true);
    }

    /**
     * What a command prints, or null when it fails.
     *
     * @param list<string> $command
     */
    public static function said(array $command): ?string
    {
        // Into a file with no name, not a pipe: something the file starts and leaves running could
        // hold a pipe open, and root would wait for it.
        $out = tmpfile();

        if ($out === false) {
            return null;
        }

        $process = @proc_open(
            $command,
            [0 => ['null'], 1 => $out, 2 => ['null']],
            $pipes,
            '/',
            ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C.UTF-8']
        );

        if (!is_resource($process)) {
            return null;
        }

        $ended = proc_close($process);
        // The other process moved the place in the file that both share, and PHP does not know it did:
        // only a rewind goes back to the start.
        rewind($out);
        $said = (string) stream_get_contents($out, 1048576);
        fclose($out);

        return $ended === 0 ? $said : null;
    }

    /**
     * Every key the product reads, with the value used when the config file omits it.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            // Set by the installer: the instance name and the Unix users and group it made.
            'instance' => '',
            'agent_user' => 'wgl-agent',
            'web_user' => 'wgl-web',
            'content_group' => 'wgl-content',
            // Absolute path to the website's document root (what the web server serves).
            'site_doc_root' => '',
            // Absolute path to the application root. Differs from the doc root on Magento
            // (pub/), Drupal (web/), Symfony and Laravel (public/). The adapter decides.
            'site_app_root' => '',
            // Adapter id: 'wordpress', 'magento2' or 'plainphp'. Empty means auto-detect.
            'cms' => '',
            // The website's own Unix user. When set, and the agent service has the sudo rule
            // the installer writes, cache commands after an approved change run as this user.
            // When empty they are shown to the owner to run.
            'site_user' => '',
            // The website's own address, for the doctor's checks of what it serves.
            'site_url' => '',
            // Where the interface is mounted. Used for the session cookie path and redirects.
            'base_path' => '/webgentic',
            'base_url' => '',
            // Set by "wgl address": the address of its own the interface had. Its interface page sends
            // a person on to base_url.
            'old_base_url' => '',
            // The daemon's state: database, transcripts, logs. Never inside the document root.
            'data_dir' => '/var/lib/webgentic-local',
            // Where the staging copies for editing turns live. Empty means "<data_dir>-stage".
            // It is outside data_dir so a turn can be denied the whole data directory.
            'stage_root' => '',
            // Where files attached to a conversation are kept, one folder per conversation.
            // Empty means "<data_dir>-files". It is outside data_dir, so a turn can be denied
            // the whole data directory and still be allowed to read its own conversation's
            // files, and it must be outside the document root: the doctor warns if it is not.
            'files_root' => '',
            'attachments' => [
                // Whole days an attached file is kept after it is sent. Then the file is deleted
                // and the conversation's history shows it as no longer available. A file that
                // was copied into the website by an approved change stays there.
                'keep_days' => 30,
            ],
            'bridge' => [
                // 'unix' in production. 'tcp' is development-only and the doctor reports it.
                'transport' => 'unix',
                'socket' => '/run/webgentic-local/agentd.sock',
                'tcp_host' => '127.0.0.1',
                'tcp_port' => 8787,
                // Required to even start the TCP transport. See INSTALL.md.
                'allow_tcp' => false,
                // 32 random bytes, hex. Authenticates every frame on the TCP transport and
                // is a second check on the Unix one.
                'secret' => '',
                'timeout_seconds' => 15,
                // The group that owns the socket. Its only other member is the web user.
                'socket_group' => 'wgl-bridge',
            ],
            'agent' => [
                // Absolute path, found and checked by the installer.
                'claude_binary' => 'claude',
                // A Claude model name, or empty for the CLI's own default.
                'model' => '',
                // Offer "Sign in to Claude" in the browser. Off: Anthropic's terms keep Claude
                // sign-in inside its own program, so it is `wgl claude:login` on the server.
                'browser_sign_in' => false,
                // Where a browser sign-in keeps its token. Empty means
                // "<data_dir>/claude-token/token.json". Mode 0600, agent user only.
                'token_file' => '',
                // HOME for the Claude CLI. Mode 0700, owned by the agent user, never readable
                // by the web user. See docs/threat-model.md, T2.
                'claude_home' => '/var/lib/webgentic-local/claude-home',
                // The CLI's own credential directory. It is a blocked root for every tool call.
                // claude_home is not blocked as a whole, because on cPanel-style hosting the
                // agent user's home can contain the website (/home/user/public_html).
                'claude_config_dir' => '',
                'turn_timeout_seconds' => 3600,
            ],

            'auth' => [
                'cookie_name' => 'wgl_session',
                'session_idle_seconds' => 43200,
                'session_absolute_seconds' => 604800,
                'ticket_ttl_seconds' => 120,
                'lockout_threshold' => 5,
                'lockout_window_seconds' => 900,
                'lockout_max_seconds' => 3600,
                // Signs CMS sign-in tickets. Shared only with the CMS plugin, through a file
                // outside the document root.
                'cms_shared_secret' => '',
                // Let any CMS administrator sign in without being approved first.
                'cms_auto_create_users' => false,
                // Peppers the claim-code hash and the session hash.
                'pepper' => '',
            ],
            // Where preview copies of a waiting change are made, for the site to render before
            // approval. Empty means "<data_dir>-preview". The agent user owns it and the content
            // group may read it (mode 2750), because the site's PHP reads the copies. If the
            // site's PHP sets open_basedir, add this folder to it. See Change/Preview.php.
            'preview_root' => '',
            'preview' => [
                // Offer "Preview on the page" in the review. Off removes the button and the verb.
                'enabled' => true,
            ],
            'checks' => [
                // The PHP that checks PHP files before Approve (php -l). Empty means the PHP this
                // service runs on. Point it at the site's own PHP if that is another version.
                'php_binary' => '',
            ],
            'dock' => [
                // Show Webgentic as a drawer on the website's own pages. The website's address
                // (site_url, and its www. twin) may then frame the interface; no other site can.
                // The drawer is only drawn for people who opened it: see public/assets/dock.js.
                'enabled' => true,
                // More addresses that may frame the interface, for a site served on two
                // hostnames. Full origins only, for example 'https://shop.example.com'.
                'extra_origins' => [],
            ],
            'content' => [
                // "Edit on the page" can change words in the CMS's own page content (WordPress,
                // through the Webgentic plugin). The service then calls the website's own address,
                // signed with auth.cms_shared_secret, and only when a person edits words on a
                // page, or approves or undoes such a change. Empty: the CMS's own address
                // (WordPress: <site_url>/wp-admin/admin-post.php). 'off' turns it off. Any other
                // value must be an address on the website's own host.
                'endpoint' => '',
            ],
            'browser' => [
                // The Node program that runs the browser (screenshots and measurements). Empty:
                // /usr/bin/node or /usr/local/bin/node. See `php bin/wgl browser:install`.
                'node' => '',
                // Let Chrome start without its own sandbox, where the system refuses it one. A fault in
                // Chrome could then reach what the website's user can. docs/threat-model.md, T17, says how
                // to allow it instead.
                'without_sandbox' => false,
            ],
            'improve' => [
                // Learn about the business by itself: once when the AI is first connected, and again after a
                // good many published changes. It is one long reading on the owner's Claude plan.
                'discovery' => true,
            ],
            'proof' => [
                // A second AI looks at every change the first one made, with pictures of the page.
                'enabled' => true,
            ],
            'updates' => [
                // Asks feed_url whether there is a newer release. Off by default. (The Claude
                // CLI makes its own requests to Anthropic.)
                'check_enabled' => false,
                'feed_url' => '',
            ],
            'log' => [
                'path' => '/var/lib/webgentic-local/logs/webgentic.log',
            ],
        ];
    }

    /**
     * The keys the web tier needs, and no others. `bin/wgl install` writes them to a second
     * file (web.php) that the web user can read. The full configuration, with the pepper and
     * the CMS secret, is readable by the agent user only.
     */
    public const WEB_KEYS = [
        'base_path',
        'base_url',
        'old_base_url',
        'site_url',
        'cms',
        'dock.enabled',
        'dock.extra_origins',
        'bridge.transport',
        'bridge.socket',
        'bridge.tcp_host',
        'bridge.tcp_port',
        'bridge.allow_tcp',
        'bridge.secret',
        'bridge.timeout_seconds',
        'auth.cookie_name',
    ];

    /** @return array<string, mixed> The web tier's subset, as a nested array. */
    public function webSubset(): array
    {
        $subset = [];

        foreach (self::WEB_KEYS as $key) {
            // A key the config does not set is left out, so the web tier's own defaults apply
            // rather than a null that would replace them.
            if ($this->get($key) === null) {
                continue;
            }

            $parts = explode('.', $key);
            $node = &$subset;

            foreach (array_slice($parts, 0, -1) as $part) {
                $node[$part] ??= [];
                $node = &$node[$part];
            }

            $node[$parts[count($parts) - 1]] = $this->get($key);
            unset($node);
        }

        return $subset;
    }

    /**
     * Read a value by dotted path.
     *
     * @param string $key     Dotted path, e.g. 'bridge.socket'.
     * @param mixed  $default Returned when the key is absent.
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->values;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return $default;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * Read a value that must be a non-empty string.
     *
     * @throws RuntimeException when the key is absent or empty. The message names the key.
     */
    public function requireString(string $key): string
    {
        $value = $this->get($key);

        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Configuration key "' . $key . '" must be a non-empty string.');
        }

        return $value;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);

        return is_bool($value) ? $value : $default;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->get($key, $default);

        return is_int($value) ? $value : $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * A copy with one dotted key overridden. Used by the installer and by tests. The running
     * application does not change its configuration.
     */
    public function with(string $key, mixed $value): self
    {
        $values = $this->values;
        $segments = explode('.', $key);
        $node = &$values;

        foreach ($segments as $i => $segment) {
            if ($i === count($segments) - 1) {
                $node[$segment] = $value;
                break;
            }
            if (!isset($node[$segment]) || !is_array($node[$segment])) {
                $node[$segment] = [];
            }
            $node = &$node[$segment];
        }
        unset($node);

        return new self($values);
    }
}
