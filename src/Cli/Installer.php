<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

use RuntimeException;
use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Cms\Registry;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Support\Random;

/**
 * The pieces `bin/wgl install` writes, kept as plain functions so each can be tested.
 *
 * Files the installer writes itself (on Linux, run as root):
 *   /etc/webgentic-local/config.php   everything, mode 0600, agent user only
 *   /etc/webgentic-local/web.php      the web tier's subset, mode 0640, group = web user
 *   /etc/webgentic-local/cms-secret.php  WordPress only: the ticket secret, group = site user
 *   the data directory and the staging directory, mode 0700, agent user
 *   /etc/systemd/system/wgl-agentd.service
 *
 * Files it writes for the owner to review and install, because they change services the
 * website shares (in /etc/webgentic-local/generated/):
 *   php-fpm-wgl-web.conf, apache-ui-vhost.conf, sudoers-webgentic-local
 */
final class Installer
{
    public const AGENT_USER = 'wgl-agent';
    public const WEB_USER = 'wgl-web';
    public const BRIDGE_GROUP = 'wgl-bridge';
    public const CONTENT_GROUP = 'wgl-content';

    /**
     * The names one install uses. With no instance name these are the defaults above; with
     * one (for example "shop"), every user, group, path and service carries it, so several
     * installs, one per site, can share a server without sharing anything else.
     *
     * @return array{instance: string, agent: string, web: string, bridge: string, content: string, unit: string, config_dir: string, data_dir: string, runtime: string, fpm_pool: string}
     */
    public static function names(string $instance = ''): array
    {
        $instance = strtolower(trim($instance));

        if ($instance !== '' && preg_match('/^[a-z][a-z0-9]{0,15}$/D', $instance) !== 1) {
            throw new RuntimeException('An instance name is 1 to 16 lower-case letters and digits, starting with a letter.');
        }

        $tag = $instance === '' ? '' : '-' . $instance;

        return [
            'instance' => $instance,
            'agent' => 'wgl' . $tag . '-agent',
            'web' => 'wgl' . $tag . '-web',
            'bridge' => 'wgl' . $tag . '-bridge',
            'content' => 'wgl' . $tag . '-content',
            'unit' => 'wgl-agentd' . $tag,
            'config_dir' => '/etc/webgentic-local' . $tag,
            'data_dir' => '/var/lib/webgentic-local' . $tag,
            'runtime' => 'webgentic-local' . $tag,
            'fpm_pool' => 'wgl' . $tag . '-web',
        ];
    }

    /**
     * The configuration for a new install.
     *
     * @param array<string, mixed> $answers doc_root, cms, data_dir, base_path, base_url,
     *                                      transport, socket, tcp_port, allow_tcp,
     *                                      claude_binary, site_user
     * @return array{config: array<string, mixed>, adapter: AdapterInterface}
     */
    public static function buildConfig(array $answers): array
    {
        $docRoot = rtrim((string) ($answers['doc_root'] ?? ''), '/\\');

        if ($docRoot === '' || !is_dir($docRoot)) {
            throw new RuntimeException('The document root ' . $docRoot . ' is not a directory.');
        }

        $names = self::names((string) ($answers['instance'] ?? ''));
        $registry = new Registry();
        $cmsId = (string) ($answers['cms'] ?? '');
        $adapter = $cmsId !== '' ? $registry->byId($cmsId) : $registry->detect($docRoot);
        $appRoot = $adapter->appRoot($docRoot);
        $dataDir = rtrim((string) ($answers['data_dir'] ?? $names['data_dir']), '/\\');
        // On the website's own address, at /webgentic, unless an address of its own is asked for ('').
        $basePath = trim((string) ($answers['base_path'] ?? '/webgentic'), '/');
        $basePath = $basePath === '' ? '' : '/' . $basePath;

        $siteUser = (string) ($answers['site_user'] ?? '');

        // Cache commands run as this user through sudo, so it must be the site's own,
        // unprivileged user: never root, never one of this install's own users.
        if (
            $siteUser !== '' && ($siteUser === 'root' || in_array($siteUser, [$names['agent'], $names['web']], true)
            || (function_exists('posix_getpwnam') && is_array($info = @posix_getpwnam($siteUser)) && (int) $info['uid'] === 0))
        ) {
            throw new RuntimeException('The site user must be the website\'s own unprivileged user, not ' . $siteUser . '.');
        }

        if (self::isInside($dataDir, $docRoot) || self::isInside($dataDir, $appRoot)) {
            throw new RuntimeException('The data directory must be outside the website: ' . $dataDir);
        }

        // Attached files are kept here. A file the web server could serve from this folder
        // would be one a stranger could ask for, so it must not be inside the website either.
        $filesRoot = rtrim((string) ($answers['files_root'] ?? $dataDir . '-files'), '/\\');

        if (self::isInside($filesRoot, $docRoot) || self::isInside($filesRoot, $appRoot)) {
            throw new RuntimeException('The folder for attached files must be outside the website: ' . $filesRoot);
        }

        $config = [
            'instance' => $names['instance'],
            'agent_user' => $names['agent'],
            'web_user' => $names['web'],
            'content_group' => $names['content'],
            'site_doc_root' => $docRoot,
            'site_app_root' => $appRoot,
            'site_url' => rtrim((string) ($answers['site_url'] ?? ''), '/'),
            'cms' => $adapter->id(),
            'site_user' => (string) ($answers['site_user'] ?? ''),
            'base_path' => $basePath,
            'base_url' => rtrim((string) ($answers['base_url'] ?? ''), '/'),
            'data_dir' => $dataDir,
            'stage_root' => $dataDir . '-stage',
            'files_root' => $filesRoot,
            'preview_root' => $dataDir . '-preview',
            'attachments' => ['keep_days' => 30],
            'bridge' => [
                'transport' => (string) ($answers['transport'] ?? 'unix'),
                'socket' => (string) ($answers['socket'] ?? '/run/' . $names['runtime'] . '/agentd.sock'),
                'socket_group' => $names['bridge'],
                'tcp_host' => '127.0.0.1',
                'tcp_port' => (int) ($answers['tcp_port'] ?? 8787),
                'allow_tcp' => (bool) ($answers['allow_tcp'] ?? false),
                'secret' => Random::hex(32),
                'timeout_seconds' => 30,
            ],
            'agent' => [
                'claude_binary' => (string) ($answers['claude_binary'] ?? 'claude'),
                'claude_home' => $dataDir . '/claude-home',
                'token_file' => $dataDir . '/claude-token/token.json',
                'model' => '',
                'browser_sign_in' => false,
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
                'cms_shared_secret' => Random::hex(32),
                'cms_auto_create_users' => false,
                'pepper' => Random::hex(32),
            ],
            'updates' => [
                'check_enabled' => false,
                'feed_url' => '',
            ],
            'log' => [
                'path' => $dataDir . '/logs/webgentic.log',
            ],
        ];

        return ['config' => $config, 'adapter' => $adapter];
    }

    /**
     * Find claude for the agent user: the answer if it is a path, else PATH plus the places
     * the official installer and npm put it.
     */
    public static function resolveClaude(string $answer, string $agentHome = ''): ?string
    {
        $dirs = [getenv('PATH') ?: '', '/usr/local/bin', '/usr/bin', '/opt/homebrew/bin'];

        if ($agentHome !== '') {
            $dirs[] = $agentHome . '/.local/bin';
        }

        return ClaudeCheck::resolve($answer === '' ? 'claude' : $answer, implode(PATH_SEPARATOR, $dirs));
    }

    /** @param array<string, mixed> $config */
    public static function render(array $config): string
    {
        $exported = var_export($config, true);

        return "<?php\n\ndeclare(strict_types=1);\n\n// Webgentic Local configuration. Readable by the agent user only.\n\nreturn {$exported};\n";
    }

    /** @param array<string, mixed> $config */
    public static function renderWeb(array $config): string
    {
        $exported = var_export((new Config($config))->webSubset(), true);

        return "<?php\n\ndeclare(strict_types=1);\n\n// Webgentic Local: what the web interface needs, and no other secret.\n\nreturn {$exported};\n";
    }

    /**
     * The file the WordPress plugin reads: the ticket secret and where to send the signed-in
     * administrator. Outside the document root.
     *
     * @param string $ownGit The .git folder the installer started, so WordPress does not take the
     *                       site for a developer's working copy. Empty when the owner had one.
     */
    public static function renderCmsSecret(string $secret, string $returnUrl, string $previewRoot = '', string $ownGit = ''): string
    {
        $fields = ['secret' => $secret, 'return_url' => $returnUrl];

        // Where the plugin finds preview copies. Absent means no preview on the page.
        if ($previewRoot !== '') {
            $fields['preview_root'] = $previewRoot;
        }

        if ($ownGit !== '') {
            $fields['own_git'] = $ownGit;
        }

        $values = var_export($fields, true);

        return "<?php\n\n// Webgentic Local: signs WordPress sign-in tickets. Keep outside the document root.\n\nreturn " . $values . ";\n";
    }

    /**
     * Create the data directory, its sub-directories, the staging directory and the folder for
     * attached files, mode 0700.
     *
     * @return list<string> The directories created.
     */
    public static function createDataDirs(string $dataDir, string $stageRoot = '', string $filesRoot = ''): array
    {
        $created = [];
        $dirs = [];

        foreach (['', '/streams', '/agent', '/logs', '/uploads', '/claude-home', '/claude-token', '/claude-login'] as $sub) {
            $dirs[] = $dataDir . $sub;
        }

        $dirs[] = $stageRoot !== '' ? $stageRoot : $dataDir . '-stage';
        $dirs[] = $filesRoot !== '' ? $filesRoot : $dataDir . '-files';

        foreach ($dirs as $path) {
            if (!is_dir($path)) {
                if (!@mkdir($path, 0700, true) && !is_dir($path)) {
                    throw new RuntimeException('Cannot create ' . $path);
                }

                $created[] = $path;
            }

            @chmod($path, 0700);
        }

        return $created;
    }

    /**
     * The systemd unit for the agent service.
     *
     * @param array<string, mixed> $config
     */
    public static function systemdUnit(array $config, string $repoRoot, string $configPath): string
    {
        $c = new Config($config);
        $php = PHP_BINARY;
        self::oneLine(
            $repoRoot,
            $configPath,
            $c->get('agent_user', ''),
            $c->get('content_group', ''),
            $c->get('bridge.socket_group', ''),
            $c->get('bridge.socket', ''),
            $c->get('data_dir', ''),
            $c->get('stage_root', ''),
            $c->get('files_root', ''),
            $c->get('preview_root', ''),
            $c->get('site_app_root', '')
        );
        $writable = implode(' ', array_unique(array_filter([
            (string) $c->get('data_dir'),
            (string) $c->get('stage_root'),
            (string) $c->get('files_root'),
            (string) $c->get('preview_root'),
            (string) $c->get('site_app_root'),
        ])));
        $sudo = (string) $c->get('site_user', '') !== '';
        $agent = (string) $c->get('agent_user', self::AGENT_USER);
        $groups = (string) $c->get('bridge.socket_group', self::BRIDGE_GROUP) . ' ' . (string) $c->get('content_group', self::CONTENT_GROUP);
        $runtime = basename(dirname((string) $c->get('bridge.socket', '/run/webgentic-local/agentd.sock')));
        // sudo needs to gain privileges, so NoNewPrivileges is off only when the owner chose to
        // run cache commands as the site's user. systemd turns NoNewPrivileges back on for a
        // non-root service that sets ProtectKernelTunables, ProtectKernelModules,
        // RestrictRealtime or LockPersonality, so those four are left out in that case: with them
        // sudo refuses every cache command ("no new privileges flag is set"), silently.
        $noNewPrivileges = $sudo ? 'no' : 'yes';
        $implying = implode("\n", $sudo
            ? [
                '# ProtectKernelTunables, ProtectKernelModules, RestrictRealtime and LockPersonality are',
                '# left out: each would switch NoNewPrivileges back on, and sudo would refuse to run.',
            ]
            : ['ProtectKernelTunables=yes', 'ProtectKernelModules=yes', 'RestrictRealtime=yes', 'LockPersonality=yes']);

        return <<<UNIT
        [Unit]
        Description=Webgentic Local agent service
        Documentation=file://{$repoRoot}/INSTALL.md
        After=network.target

        [Service]
        Type=simple
        User={$agent}
        Group={$agent}
        SupplementaryGroups={$groups}
        WorkingDirectory={$repoRoot}
        Environment=WGL_CONFIG={$configPath}
        ExecStart={$php} {$repoRoot}/bin/wgl-agentd --config {$configPath}

        # The socket directory. The socket itself is mode 0660, group {$c->get('bridge.socket_group')}.
        RuntimeDirectory={$runtime}
        RuntimeDirectoryMode=0755

        # Restarting the service does not stop a running turn; the turn keeps writing its
        # transcript and the restarted service reads it.
        KillMode=process
        KillSignal=SIGTERM
        TimeoutStopSec=30
        Restart=on-failure
        RestartSec=5

        # The service writes its own data, the staging copies and the website, nothing else.
        NoNewPrivileges={$noNewPrivileges}
        PrivateTmp=yes
        ProtectSystem=strict
        ProtectHome=read-only
        ProtectControlGroups=yes
        {$implying}
        ReadWritePaths={$writable}

        [Install]
        WantedBy=multi-user.target

        UNIT;
    }

    /**
     * Keep a dated copy of a file before it is replaced, in $dir, readable by root only.
     *
     * Never beside the original: wp-config.php sits in the folder the web server serves, and a
     * name that no longer ends in .php is sent to anyone who asks, database password and all.
     */
    public static function backup(string $path, string $dir): ?string
    {
        if (!is_file($path)) {
            return null;
        }

        $content = @file_get_contents($path);

        if ($content === false) {
            throw new RuntimeException('Cannot keep a copy of ' . $path . ', so it was not changed.');
        }

        return self::keep(basename($path) . '.bak-wgl-' . date('Ymd-His'), $content, $dir);
    }

    /**
     * One of the server's own files, with all that is needed to put it back as it was. Throws when it
     * cannot be read in full: a failing disk must not make a full file look like an empty one.
     *
     * @return array{content: string, mode: int, uid: int, gid: int}
     */
    public static function serverFile(string $path): array
    {
        $file = @fopen($path, 'rb');
        $stat = $file === false ? false : fstat($file);
        $content = $file === false ? false : @stream_get_contents($file);

        if ($file !== false) {
            fclose($file);
        }

        // PHP says nothing when a read fails half way, so what came is measured.
        if ($stat === false || $content === false || strlen($content) !== $stat['size']) {
            throw new RuntimeException('could not read ' . $path . ' in full, so it was left as it is');
        }

        return ['content' => $content, 'mode' => $stat['mode'] & 07777, 'uid' => $stat['uid'], 'gid' => $stat['gid']];
    }

    /** Write a kept copy in $dir, readable by root only, never over one that is there already. */
    public static function keep(string $name, string $content, string $dir): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }

        @chmod($dir, 0700);
        $target = $dir . '/' . $name;

        for ($i = 2; file_exists($target) || is_link($target); $i++) {
            $target = $dir . '/' . $name . '-' . $i;
        }

        $old = umask(0077);

        try {
            if (file_put_contents($target, $content) !== strlen($content)) {
                throw new RuntimeException('Cannot keep a copy in ' . $dir . ', so nothing was changed.');
            }
        } finally {
            umask($old);
        }

        return $target;
    }


    /** Where PHP-FPM keeps its sockets: the folder exists already on each family of Linux. */
    public static function fpmSocket(string $pool, bool $debian): string
    {
        return ($debian ? '/run/php/' : '/run/php-fpm/') . $pool . '.sock';
    }

    public static function apacheLogDir(bool $debian): string
    {
        return $debian ? '/var/log/apache2' : '/var/log/httpd';
    }

    /**
     * Put a server configuration file in place and keep it only if $check accepts it.
     *
     * A refused file left behind does nothing at once and stops the service at its next
     * restart, taking the website with it. So on failure the earlier file comes back, or the
     * new one is removed.
     *
     * @param callable(): void $check Throws when the server refuses its configuration.
     */
    public static function installChecked(string $source, string $target, callable $check): void
    {
        $before = is_file($target) ? (string) file_get_contents($target) : null;

        try {
            if (!@copy($source, $target)) {
                throw new RuntimeException('Cannot write ' . $target);
            }

            @chmod($target, 0644);
            $check();
        } catch (\Throwable $e) {
            if ($before === null) {
                @unlink($target);
            } else {
                file_put_contents($target, $before);
            }

            throw $e;
        }
    }

    /**
     * Put right a pool file an earlier version wrote: # comments, which PHP-FPM refuses, and a
     * socket folder Debian and Ubuntu do not have.
     */
    public static function repairPool(string $pool, bool $debian): string
    {
        $pool = (string) preg_replace('/^#/m', ';', $pool);

        return $debian ? str_replace('/run/php-fpm/', '/run/php/', $pool) : $pool;
    }

    /** The same for an Apache file: each family of Linux has its own socket and log folders. */
    public static function repairApache(string $conf, bool $debianSocket, bool $debianLogs): string
    {
        $conf = $debianSocket ? str_replace('/run/php-fpm/', '/run/php/', $conf) : $conf;

        return $debianLogs ? str_replace(self::apacheLogDir(false) . '/', self::apacheLogDir(true) . '/', $conf) : $conf;
    }

    /** The PHP-FPM pool for the web interface, from server/php-fpm-wgl-web.conf. */
    public static function fpmPool(string $repoRoot, string $httpUser, string $fpmSocket, string $socketDir, string $webUser = self::WEB_USER, string $webConfig = '/etc/webgentic-local/web.php'): string
    {
        return self::fill((string) file_get_contents($repoRoot . '/server/php-fpm-wgl-web.conf'), [
            'pool' => $webUser,
            'web_config' => $webConfig,
            'web_user' => $webUser,
            'http_user' => $httpUser,
            'fpm_socket' => $fpmSocket,
            'repo' => $repoRoot,
            'socket_dir' => $socketDir,
        ]);
    }

    /**
     * The include for the website's own virtual host when the interface lives at a path on the
     * site's address (base_path mode), from server/apache-path.conf.
     *
     * @param string $path The path, for example /webgentic. Letters, digits, - and _ only.
     */
    public static function apachePath(string $repoRoot, string $path, string $fpmSocket): string
    {
        $path = '/' . trim($path, '/');

        if (preg_match('#^/[A-Za-z0-9_-]{1,40}$#D', $path) !== 1) {
            throw new \InvalidArgumentException('The interface path must be one word, for example /webgentic.');
        }

        return self::fill((string) file_get_contents($repoRoot . '/server/apache-path.conf'), [
            'path' => $path,
            'repo' => $repoRoot,
            'fpm_socket' => $fpmSocket,
        ]);
    }

    /**
     * The same for nginx, from server/nginx-path.conf, with the rules that keep private files
     * private taken from server/nginx.conf: in nginx they only count before the site's own.
     */
    public static function nginxPath(string $repoRoot, string $path, string $fpmSocket): string
    {
        $path = '/' . trim($path, '/');

        if (preg_match('#^/[A-Za-z0-9_-]{1,40}$#D', $path) !== 1) {
            throw new \InvalidArgumentException('The interface path must be one word, for example /webgentic.');
        }

        $conf = (string) file_get_contents($repoRoot . '/server/nginx.conf');
        $from = strpos($conf, '# --- Never serve version control');
        $to = strpos($conf, '# --- The UI');

        if ($from === false || $to === false || $to < $from) {
            throw new \RuntimeException('server/nginx.conf is not the one that came with this version.');
        }

        return self::fill((string) file_get_contents($repoRoot . '/server/nginx-path.conf'), [
            'path' => $path,
            'repo' => $repoRoot,
            'fpm_socket' => $fpmSocket,
            'deny' => rtrim(substr($conf, $from, $to - $from)) . "\n",
        ]);
    }

    /**
     * The web server include that adds the drawer's script tag to a site with no plugin for it.
     *
     * @param string $server  'apache' or 'nginx'.
     * @param string $baseUrl The interface's full address, https://agent.example.com[/path].
     * @param string $siteUrl The website's address. When the interface's is another one, the pages
     *                        are told to let it use the microphone (Dictate in the drawer).
     */
    public static function dockTag(string $repoRoot, string $server, string $baseUrl, string $siteUrl = ''): string
    {
        $baseUrl = rtrim($baseUrl, '/');

        // The address goes inside a quoted directive: refuse anything that could close it.
        if (preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9_-]+)*$#D', $baseUrl) !== 1) {
            throw new \InvalidArgumentException('The interface address must be a plain http(s) address, for example https://agent.example.com.');
        }

        $file = $server === 'nginx' ? 'nginx-dock-tag.conf' : 'apache-dock-tag.conf';

        $origin = static function (string $url): string {
            $parts = parse_url($url);
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';

            return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . $port);
        };
        $microphone = '';

        if ($siteUrl !== '' && $origin($siteUrl) !== $origin($baseUrl)) {
            // "append": the website's own policy stays, and the later microphone entry wins.
            $policy = 'microphone=(self \\"' . $origin($baseUrl) . '\\")';
            $microphone = $server === 'nginx'
                ? "\n# The interface has an address of its own. For Dictate in the drawer your pages have to allow it.\n"
                    . "# Not switched on by itself: an add_header here hides any add_header set in your http { } block.\n"
                    . "# add_header Permissions-Policy 'microphone=(self \"" . $origin($baseUrl) . "\")';\n"
                : "\n# The interface has an address of its own: let the drawer on these pages use the microphone.\n"
                    . "<IfModule mod_headers.c>\n    <Location \"/\">\n        Header append Permissions-Policy \"" . $policy . "\"\n    </Location>\n</IfModule>\n";
        }

        return self::fill((string) file_get_contents($repoRoot . '/server/' . $file), ['base_url' => $baseUrl]) . $microphone;
    }

    /**
     * wp-config.php with the define that tells the WordPress plugin where its secret file is,
     * added just above WordPress's "stop editing" line (or above the wp-settings.php require).
     * Returns the contents unchanged when the define is already there, and null when neither
     * anchor is found: then the person adds the line themselves.
     */
    public static function wpConfigWithDefine(string $contents, string $secretFile): ?string
    {
        if (str_contains($contents, 'WEBGENTIC_LOCAL_SECRET_FILE')) {
            return $contents;
        }

        $line = "define('WEBGENTIC_LOCAL_SECRET_FILE', " . var_export($secretFile, true) . "); // Webgentic Local sign-in\n";

        foreach (['#^/\* That\'s all, stop editing!.*$#m', '#^\s*require_once\s*\(?\s*ABSPATH\s*\.\s*[\'"]wp-settings\.php[\'"]#m'] as $anchor) {
            if (preg_match($anchor, $contents, $m, PREG_OFFSET_CAPTURE) === 1) {
                $at = (int) $m[0][1];

                return substr($contents, 0, $at) . $line . "\n" . substr($contents, $at);
            }
        }

        return null;
    }

    /**
     * One install or uninstall at a time on a server: each undoes its own steps when it fails, and
     * would undo the other's. Held for as long as the handle is, so a stopped run frees it.
     *
     * @return resource|null null while another run holds it
     */
    public static function oneAtATime(string $file = '/run/webgentic-local-setup.lock')
    {
        $handle = @fopen($file, 'ce');

        if ($handle === false) {
            throw new RuntimeException('Cannot open ' . $file . ', which keeps two installs apart.');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * wp-config.php without that line. Taking out what wpConfigWithDefine() put in gives the file
     * back byte for byte. Only a whole line that is that one statement goes: anything somebody
     * wrote round it stays, for a person to look at.
     */
    public static function wpConfigWithoutDefine(string $contents): string
    {
        return (string) preg_replace(
            '/^[ \t]*define\(\s*([\'"])WEBGENTIC_LOCAL_SECRET_FILE\1\s*,\s*([\'"])[^\'"\r\n]*\2\s*\)\s*;[ \t]*(\/\/ Webgentic Local sign-in)?[ \t]*(?:\r?\n(?(3)(?:\r?\n)?)|$)/m',
            '',
            $contents
        );
    }

    /** The Apache virtual host for the interface on its own hostname. */
    public static function apacheUiVhost(string $repoRoot, string $uiHost, string $fpmSocket, string $logDir): string
    {
        return self::fill((string) file_get_contents($repoRoot . '/server/apache-ui-vhost.conf'), [
            'ui_host' => $uiHost,
            'repo' => $repoRoot,
            'acme_dir' => $repoRoot . '/public',
            'cert_dir' => '/etc/letsencrypt/live/' . $uiHost,
            'fpm_socket' => $fpmSocket,
            'log_dir' => $logDir,
        ]);
    }

    /**
     * A sudoers file that lets the agent service run the adapter's cache commands as the
     * website's own user, with exactly these arguments and nothing else. Empty when there is
     * nothing to run or no site user.
     *
     * @param list<list<string>> $commands Absolute argv lists.
     */
    public static function sudoers(string $siteUser, array $commands, string $agentUser = self::AGENT_USER): string
    {
        if ($siteUser === '' || $commands === []) {
            return '';
        }

        $lines = [
            '# Webgentic Local: what the service may run as the website\'s user: cache commands after an',
            '# approved change, and the browser that looks at pages.',
            '# Install with: visudo -cf <this file> && install -m 0440 <this file> /etc/sudoers.d/webgentic-local',
        ];

        foreach ($commands as $argv) {
            self::oneLine($siteUser, $agentUser, ...$argv);
            $escaped = array_map(static fn (string $word): string => addcslashes($word, ' ,:=\\'), $argv);
            $lines[] = $agentUser . ' ALL=(' . $siteUser . ') NOPASSWD: ' . implode(' ', $escaped);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * The one line that lets the agent service start the browser as the website's own user: node
     * and the script, by their whole paths, with no other argument. Null when it may not be
     * written: not an ordinary user, or a path that sudoers would read as a pattern or a comment.
     */
    public static function browserSudoLine(string $siteUser, string $node, string $script, string $agentUser = self::AGENT_USER): ?string
    {
        if (
            preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $siteUser) !== 1 || $siteUser === 'root'
            || $siteUser === $agentUser || self::serviceUser($siteUser)
        ) {
            return null;
        }

        foreach ([$node, $script] as $path) {
            if (preg_match('/[*?\[\]!#"\x00-\x1F]/', $path) === 1 || preg_match('~^(/|[A-Za-z]:/)~', $path) !== 1) {
                return null;
            }
        }

        $lines = explode("\n", trim(self::sudoers($siteUser, [[$node, $script]], $agentUser)));

        return $lines[count($lines) - 1];
    }

    /** One of the users any instance makes for itself. Whatever a configuration says, never the website's. */
    public static function serviceUser(string $user): bool
    {
        return preg_match('/^wgl(-[a-z][a-z0-9]{0,15})?-(agent|web)$/D', $user) === 1;
    }

    /** A sudoers file with that line in it once. An earlier one, for another node or folder, goes. */
    public static function withSudoLine(string $rules, string $line): string
    {
        $kept = array_filter(
            explode("\n", rtrim($rules, "\n")),
            static fn (string $one): bool => preg_match('~^[a-z0-9_-]+ ALL=\([^)]*\) NOPASSWD: .*/browser/look\.mjs$~D', $one) !== 1
        );
        $head = trim(implode('', $kept)) === ''
            ? "# Webgentic Local: the browser that looks at pages, run as the website's user.\n"
            : implode("\n", $kept) . "\n";

        return $head . $line . "\n";
    }

    /**
     * Every command the adapter may ask for after an apply, with argv[0] made absolute.
     *
     * @return list<list<string>>
     */
    public static function siteCommands(AdapterInterface $adapter, string $appRoot): array
    {
        $samples = [
            ['wp-content/themes/x/style.css'],
            ['app/design/frontend/x/y/web/css/source/_extend.less'],
            ['web/themes/custom/x/x.info.yml'],
            ['index.php'],
        ];
        $all = [];

        foreach ($samples as $paths) {
            foreach ($adapter->afterApply($paths) as $argv) {
                $argv = array_values(array_map('strval', $argv));
                $argv[0] = self::absoluteCommand($argv[0], $appRoot);

                if ($argv[0] !== '') {
                    $all[implode("\0", $argv)] = $argv;
                }
            }
        }

        return array_values($all);
    }

    /** Make a command absolute: a relative path is taken from the app root, a bare name from PATH. */
    public static function absoluteCommand(string $command, string $appRoot): string
    {
        if (str_starts_with($command, '/')) {
            return $command;
        }

        if (str_contains($command, '/')) {
            return rtrim($appRoot, '/') . '/' . $command;
        }

        $resolved = ClaudeCheck::resolve($command, implode(PATH_SEPARATOR, [getenv('PATH') ?: '', '/usr/local/bin', '/usr/bin', '/bin']));

        return $resolved ?? '';
    }

    /** The addition to the service file that lets the service write the preview folder. */
    public static function previewDropIn(string $folder): string
    {
        self::oneLine($folder);

        return "# Webgentic Local 0.3: the service writes preview copies here.\n[Service]\nReadWritePaths=" . $folder . "\n";
    }

    /** A line break in a value would add a line of its own to a file that root has a server read. */
    private static function oneLine(mixed ...$values): void
    {
        foreach ($values as $value) {
            if (preg_match('/[\x00-\x1F\x7F]/', (string) $value) === 1) {
                throw new RuntimeException('A value for a server file holds a control character, so nothing was written.');
            }
        }
    }

    /** @param array<string, string> $values */
    private static function fill(string $template, array $values): string
    {
        foreach ($values as $key => $value) {
            // 'deny' is a block of rules taken from the shipped nginx file, lines and all.
            if ($key !== 'deny') {
                self::oneLine($value);
            }

            $template = str_replace('{{' . $key . '}}', $value, $template);
        }

        return $template;
    }

    private static function isInside(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/') . '/';
        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';

        return $root !== '/' && str_starts_with($path, $root);
    }
}
