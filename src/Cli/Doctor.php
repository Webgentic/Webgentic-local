<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Agent\TurnRunner;
use Webgentic\Local\App;
use Webgentic\Local\Browser\Browser;
use Webgentic\Local\Browser\Installation;
use Webgentic\Local\Bridge\AgentClient;
use Webgentic\Local\Bridge\Endpoint;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\SecretScanner;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Support\PhpVersion;

/**
 * Checks every assumption the product makes about the server it is on.
 *
 * Some mistakes raise no error: a repository that versions the wrong folder, a deny rule written
 * in a form that matches nothing, a sign-in token readable by a process that should not have it,
 * a web server serving `.git`. Each can be checked, so each is checked here.
 *
 * Each finding carries a severity and a remedy, so the reader knows what to do about it.
 */
final class Doctor
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    /**
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    public static function run(string $configPath): array
    {
        $findings = [];

        // --- Configuration exists and is not web-readable -------------------------------
        if (!is_file($configPath)) {
            return [[
                'severity' => self::FAIL,
                'check' => 'config.present',
                'detail' => 'No configuration file at ' . $configPath . '.',
                'remedy' => 'Run: php bin/wgl install',
            ]];
        }

        try {
            $app = App::fromConfigFile($configPath);
            $config = $app->config();
        } catch (\Throwable $e) {
            return [[
                'severity' => self::FAIL,
                'check' => 'config.valid',
                'detail' => $e->getMessage(),
                'remedy' => 'Fix the configuration file, or run: php bin/wgl install',
            ]];
        }

        // Some checks run a command as the service's user, the web user or the website's own user,
        // and one writes test files into the website. Root's record of the install says whom and
        // where, because the service's user can write config.php.
        $recorded = true;

        if (self::isRoot()) {
            $configDir = dirname($configPath);
            $record = InstallRecord::read($configDir);
            $recorded = $record !== null;
            $names = Installer::names(RootFacts::instance($configDir, $record));
            $config = new Config(array_replace(
                $config->all(),
                ['agent_user' => $names['agent'], 'web_user' => $names['web']],
                $record === null ? [] : array_intersect_key(RootFacts::apply($config->all(), $configDir, $record), ['site_user' => 0, 'site_doc_root' => 0])
            ));
        }

        $findings[] = self::checkConfigOutsideDocRoot($configPath, $config);
        $findings[] = self::checkConfigMode($configPath);

        // --- PHP ------------------------------------------------------------------------
        $findings[] = PhpVersion::warning() === null
            ? self::ok('php.version', 'PHP ' . PHP_VERSION . '.')
            : self::warn(
                'php.version',
                'PHP ' . PHP_VERSION . '. ' . PhpVersion::warning(),
                'Install PHP 8.3 or newer beside it and run the installer again with that one. Your website can stay on its own PHP.'
            );

        // Beside each part, the packages that carry it on Debian and on RHEL: they are seldom named after it.
        $packages = [
            'pdo_sqlite' => ['sqlite3', 'php-pdo'],
            'json' => ['common', 'php-common'],
            'mbstring' => ['mbstring', 'php-mbstring'],
            'dom' => ['xml', 'php-xml'],
        ];

        foreach ($packages as $extension => [$debian, $rhel]) {
            $findings[] = extension_loaded($extension)
                ? self::ok('php.ext.' . $extension, 'Present.')
                : self::fail(
                    'php.ext.' . $extension,
                    'The ' . $extension . ' extension is missing.',
                    'Install it. Ubuntu and Debian: apt install php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-' . $debian
                        . '. AlmaLinux and RHEL: dnf install ' . $rhel . '. Then restart PHP-FPM.'
                );
        }

        // Word files and zips are opened with it. Without it, pictures, PDFs and text still work.
        $findings[] = extension_loaded('zip')
            ? self::ok('php.ext.zip', 'Present, so Word files and zips can be attached.')
            : self::warn(
                'php.ext.zip',
                'The zip extension is missing, so Word files and zips cannot be attached.',
                'Install it: it is in your distribution\'s php package or a php-zip package.'
            );

        $findings[] = in_array('argon2id', password_algos(), true)
            ? self::ok('php.argon2id', 'argon2id is available for password hashing.')
            : self::warn(
                'php.argon2id',
                'argon2id is not available, so passwords use bcrypt at cost 12.',
                'Acceptable. To get argon2id, install the sodium extension or a PHP built with libargon2.'
            );

        // --- The application root, which is the one everything else reads ----------------
        $appRoot = $app->appRoot();
        $docRoot = (string) $config->get('site_doc_root', '');

        $findings[] = is_dir($appRoot)
            ? self::ok(
                'site.app_root',
                $app->adapter()->label() . ' at ' . $appRoot
                . ($appRoot === $docRoot ? '' : ' (document root is ' . $docRoot . ')')
            )
            : self::fail(
                'site.app_root',
                'The application root ' . $appRoot . ' is not a directory.',
                'Check site_doc_root in the configuration. On Magento the document root is '
                . 'pub/ and the application root is its parent.'
            );

        // A repository whose biggest directories are generated output is not versioning
        // anything a person edits, and it reports success either way.
        $findings[] = self::checkRepositoryScope($app);

        $findings[] = self::checkContentPathsExist($app, $appRoot);
        $findings[] = self::checkFilesRoot($config);

        if ($app->adapter()->id() === 'plainphp') {
            $findings[] = self::checkCredentialFiles($appRoot);
        }
        $dataDir = rtrim((string) $config->get('data_dir', ''), '/\\');
        $claudeDir = (string) $config->get('agent.claude_config_dir', '');
        $own = [
            $dataDir,
            rtrim((string) $config->get('preview_root', ''), '/\\') ?: $dataDir . '-preview',
            $claudeDir !== '' ? $claudeDir : (string) $config->get('agent.claude_home', '') . '/.claude',
            dirname($configPath),
            dirname(__DIR__, 2),
        ];
        $findings[] = self::checkGuardFolders(
            $appRoot,
            rtrim((string) $config->get('stage_root', ''), '/\\') ?: $dataDir . '-stage',
            self::filesRoot($config),
            $own,
            DenyList::forInstall($app->adapter(), $appRoot, $own)->allowedRoots()
        );
        array_push($findings, ...self::checkPreview($config));

        // --- The Claude credential, the most sensitive thing here ----------------------------
        $findings = array_merge($findings, self::checkCredential($config));

        // --- The bridge -----------------------------------------------------------------
        $findings = array_merge($findings, self::checkBridge($config));

        // --- Users, files and what the web server serves -------------------------------
        $findings = array_merge($findings, self::checkUserSplit($configPath, $config));
        $findings = array_merge($findings, self::checkHttp($config, $recorded));
        array_push($findings, ...self::checkDataLocation($config));
        array_push($findings, ...self::checkCodeOwner(
            self::codeParts(dirname(__DIR__, 2)),
            null,
            DIRECTORY_SEPARATOR === '/',
            dirname($configPath),
            basename($configPath)
        ));

        // --- Telemetry ------------------------------------------------------------------
        $findings[] = $config->getBool('updates.check_enabled', false)
            ? self::warn(
                'updates.check',
                'Update checking is on, so this install makes one outbound request to '
                . (string) $config->get('updates.feed_url', '(unset)') . '.',
                'It sends no identifier. Set updates.check_enabled to false to make this '
                . 'install entirely offline.'
            )
            : self::ok('updates.check', 'Update checks are off. Notifications are sent only if you gave bin/wgl notify an address.');

        // --- The secret scanner knows what the credential looks like ---------------------
        $findings[] = self::checkSecretScanner($config);
        $findings[] = self::checkBrowser($config);

        return $findings;
    }

    /**
     * A plain PHP site's files that hold a password or a key, which the AI is not let read.
     *
     * @return array{severity: string, check: string, detail: string, remedy: string}
     */
    public static function checkCredentialFiles(string $appRoot): array
    {
        $found = SecretScanner::credentialFiles($appRoot);
        $many = count($found['files']);
        $detail = $many === 0
            ? 'No file of the website was found to hold a password or a key.'
            : 'The AI may not read ' . $many . ($many === 1 ? ' file that holds' : ' files that hold') . ' a password or a key: '
                . implode(', ', array_slice($found['files'], 0, 20)) . ($many > 20 ? ', and ' . ($many - 20) . ' more' : '') . '.';

        return $found['complete']
            ? self::ok('site.passwords', $detail)
            : self::warn('site.passwords', $detail . ' Some files or folders, such as vendor, cache and tmp, were not looked at.', 'Keep passwords in a small settings file near the top of the website.');
    }

    /** @return array{severity: string, check: string, detail: string, remedy: string} */
    private static function checkConfigOutsideDocRoot(string $configPath, Config $config): array
    {
        $docRoot = realpath((string) $config->get('site_doc_root', ''));
        $resolved = realpath($configPath);

        if ($docRoot === false || $resolved === false) {
            return self::warn(
                'config.location',
                'Could not resolve the configuration path or the document root.',
                'Check both paths exist.'
            );
        }

        $docRoot = str_replace('\\', '/', $docRoot);
        $resolved = str_replace('\\', '/', $resolved);

        if (str_starts_with($resolved, rtrim($docRoot, '/') . '/')) {
            return self::fail(
                'config.location',
                'The configuration file is INSIDE the document root at ' . $resolved . '.',
                'Move it outside, for example to /etc/webgentic-local/config.php, and set '
                . 'WGL_CONFIG. It carries three secrets and a web server misconfiguration '
                . 'would serve it.'
            );
        }

        return self::ok('config.location', 'Outside the document root.');
    }

    /** @return array{severity: string, check: string, detail: string, remedy: string} */
    private static function checkConfigMode(string $configPath): array
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return self::warn(
                'config.mode',
                'File modes are not checked on Windows.',
                'Windows is a development platform for this product; see INSTALL.md.'
            );
        }

        $perms = @fileperms($configPath);

        if (!is_int($perms)) {
            return self::warn('config.mode', 'Could not read the file mode.', 'Check the path.');
        }

        $mode = $perms & 0777;

        if (($mode & 0o077) !== 0) {
            return self::fail(
                'config.mode',
                'The configuration file is readable by more than its owner (mode ' . decoct($mode) . ').',
                'chmod 0600 ' . $configPath . ' and chown wgl-agent ' . $configPath . '. It holds the '
                . 'pepper and the CMS secret; the web tier reads web.php instead.'
            );
        }

        return self::ok('config.mode', 'Mode ' . decoct($mode) . '.');
    }

    /**
     * Is the repository versioning the files a person edits, or generated output?
     *
     * It counts what `git ls-files | cut -d/ -f1-2 | sort | uniq -c | sort -rn` would: a
     * repository whose top two entries are `static/` and `media/catalog` is not versioning
     * anything a person edits.
     *
     * @return array{severity: string, check: string, detail: string, remedy: string}
     */
    private static function checkRepositoryScope(App $app): array
    {
        $git = $app->git();

        if (($problem = $git->problem()) !== null) {
            return self::fail('git.repository', $problem, 'Run the command above, then this check again.');
        }

        if (!$git->isRepository()) {
            return self::fail(
                'git.repository',
                'There is no git repository at ' . $git->root() . '.',
                'Run: php bin/wgl install, which initialises one and writes a baseline commit.'
            );
        }

        if (!$git->hasCommits()) {
            return self::fail(
                'git.baseline',
                'The repository has no commits, so the oldest reachable revision does not '
                . 'describe the site and an undo would restore nothing.',
                'Run: php bin/wgl repo:baseline'
            );
        }

        $result = $git->tryRun(['ls-files', '-z']);

        if ($result['code'] !== 0) {
            return self::warn('git.scope', 'Could not list tracked files.', 'Check the repository.');
        }

        $files = array_values(array_filter(explode("\0", $result['stdout'])));
        $total = count($files);

        if ($total === 0) {
            return self::warn(
                'git.scope',
                'The repository tracks no files.',
                'Run: php bin/wgl repo:baseline'
            );
        }

        $ignored = $app->adapter()->ignorePaths();
        $generated = 0;

        foreach ($files as $file) {
            foreach ($ignored as $prefix) {
                if (str_starts_with($file, trim($prefix, '/') . '/') || $file === trim($prefix, '/')) {
                    $generated++;
                    break;
                }
            }
        }

        $share = $generated / $total;

        if ($share > 0.5) {
            return self::fail(
                'git.scope',
                sprintf(
                    'Of %d tracked files, %d (%d%%) are in directories this adapter lists as '
                    . 'generated output. The change history is mostly build artefacts.',
                    $total,
                    $generated,
                    (int) round($share * 100)
                ),
                'Run: php bin/wgl repo:untrack, which removes them from the index without '
                . 'touching the working tree. An ignore rule alone does not untrack what is '
                . 'already tracked.'
            );
        }

        return self::ok(
            'git.scope',
            sprintf('%d tracked files, %d of them generated output.', $total, $generated)
        );
    }

    /**
     * The folders the AI may write to that are not there. WordPress makes its languages and
     * mu-plugins folders only when something needs them, so neither is missed.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public static function missingFolders(string $appRoot, array $paths): array
    {
        return array_values(array_filter(
            $paths,
            static fn (string $path): bool => !in_array($path, ['wp-content/languages', 'wp-content/mu-plugins'], true)
                && !is_dir($path === '.' ? $appRoot : $appRoot . '/' . trim($path, '/'))
        ));
    }

    /** @return array{severity: string, check: string, detail: string, remedy: string} */
    private static function checkContentPathsExist(App $app, string $appRoot): array
    {
        $missing = self::missingFolders($appRoot, $app->adapter()->contentPaths());

        if ($missing === []) {
            return self::ok(
                'site.content_paths',
                'The agent may write to: ' . implode(', ', $app->adapter()->contentPaths())
            );
        }

        return self::warn(
            'site.content_paths',
            'These allow-listed directories do not exist: ' . implode(', ', $missing) . '.',
            'Harmless if your site does not use them. If it does, check the CMS detection: '
            . 'the adapter in use is ' . $app->adapter()->id() . '.'
        );
    }

    /**
     * The preview folder (0.3): there, not a link, outside the website, and, on WordPress, one the
     * site's PHP may open. The PHP-FPM pool of the site's user is read for open_basedir, because
     * a pool that limits PHP to the site's own folder makes the server-side preview silently fall
     * back to stylesheets and wording.
     *
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    private static function checkPreview(Config $config): array
    {
        if ($config->get('preview.enabled', true) === false) {
            return [self::ok('preview.folder', 'Previews are switched off (preview.enabled).')];
        }

        $configured = rtrim((string) $config->get('preview_root', ''), '/\\');
        $root = $configured !== '' ? $configured : rtrim((string) $config->get('data_dir', ''), '/\\') . '-preview';

        foreach (['site_doc_root', 'site_app_root'] as $key) {
            $site = DenyList::normalise((string) $config->get($key, ''));

            if ($site !== '' && (DenyList::normalise($root) === $site || str_starts_with(DenyList::normalise($root), rtrim($site, '/') . '/'))) {
                return [self::fail('preview.folder', 'The preview folder ' . $root . ' is inside the website.', 'Set preview_root to a folder beside the data directory.')];
            }
        }

        if (is_link($root) || !is_dir($root)) {
            return [self::warn(
                'preview.folder',
                'The preview folder ' . $root . (is_link($root) ? ' is a link.' : ' does not exist.'),
                'Run: sudo php bin/wgl upgrade. Until then "Preview on the page" shows stylesheets and wording only.'
            )];
        }

        $findings = [self::ok('preview.folder', 'Preview copies are made in ' . $root . '.')];

        if ((string) $config->get('cms', '') !== 'wordpress' || DIRECTORY_SEPARATOR !== '/') {
            return $findings;
        }

        $siteUser = (string) $config->get('site_user', '');
        $pools = array_merge(
            glob('/etc/php-fpm.d/*.conf') ?: [],
            glob('/etc/php/*/fpm/pool.d/*.conf') ?: [],
            glob('/etc/opt/remi/*/php-fpm.d/*.conf') ?: [],
            glob('/opt/cpanel/ea-php*/root/etc/php-fpm.d/*.conf') ?: []
        );

        foreach ($pools as $pool) {
            $text = (string) @file_get_contents($pool);

            if ($siteUser === '' || preg_match('/^\s*user\s*=\s*' . preg_quote($siteUser, '/') . '\s*$/m', $text) !== 1) {
                continue;
            }

            if (preg_match('/^\s*php_admin_value\[open_basedir\]\s*=\s*(.+)$/m', $text, $match) !== 1) {
                continue;
            }

            $allowed = false;

            foreach (explode(':', trim($match[1])) as $entry) {
                $entry = rtrim(trim($entry), '/');

                if ($entry !== '' && (rtrim($root, '/') === $entry || str_starts_with(rtrim($root, '/') . '/', $entry . '/'))) {
                    $allowed = true;
                }
            }

            $findings[] = $allowed
                ? self::ok('preview.open_basedir', 'The site\'s PHP pool (' . basename($pool) . ') may read the preview folder.')
                : self::warn(
                    'preview.open_basedir',
                    'The site\'s PHP pool ' . $pool . ' sets open_basedir without the preview folder, so WordPress cannot render a preview of template changes.',
                    'Add :' . $root . '/ to php_admin_value[open_basedir] in ' . $pool . ' and reload PHP-FPM.'
                );
        }

        return $findings;
    }

    /**
     * The self-test every turn starts with, run on the folders this install gives the AI.
     *
     * @param list<string> $ownPaths     Folders the AI must never read, the data directory first.
     * @param list<string> $contentRoots
     * @return array{severity: string, check: string, detail: string, remedy: string}
     */
    public static function checkGuardFolders(string $appRoot, string $stageRoot, string $filesRoot, array $ownPaths, array $contentRoots): array
    {
        $patterns = DenyList::patterns();
        $temp = sys_get_temp_dir() . '/wgl-doctor-' . bin2hex(random_bytes(8));

        foreach ([Sandbox::PHASE_PLAN, Sandbox::PHASE_EDIT] as $phase) {
            $stage = $phase === Sandbox::PHASE_EDIT ? $stageRoot . '/1' : null;
            $sandbox = new Sandbox($phase, $appRoot, $stage, $ownPaths, $contentRoots, $patterns['no_read'], $patterns['no_write'], $filesRoot . '/c-1');
            $files = $sandbox->writeFiles($temp . '-' . $phase);

            try {
                foreach ($sandbox->guardSelfTest() as $case) {
                    $problem = TurnRunner::checkGuard($sandbox->hookCommand($files['rules']), [$case], sys_get_temp_dir());

                    if ($problem === null) {
                        continue;
                    }

                    $file = (string) ($case['payload']['tool_input']['file_path'] ?? '');
                    $folder = $file !== '' ? dirname($file) : (string) $case['payload']['cwd'];

                    return self::fail(
                        'guard.folders',
                        $case['expect'] === 0
                            ? 'The safety check refuses ' . $folder . ', a folder the AI has to read, so its requests cannot start.'
                            : 'The safety check did not refuse ' . $folder . ', a folder the AI must never read.',
                        'Keep stage_root and files_root outside data_dir and the other folders of this install, then run '
                        . 'php bin/wgl doctor again. If they already are, update Webgentic Local. The check itself said: ' . $problem
                    );
                }
            } finally {
                Sandbox::removeFiles($files['dir']);
            }
        }

        return self::ok('guard.folders', 'The safety check allows the AI its own working folders and refuses the data directory.');
    }

    /** The folder attached files are kept in: the configured one, else the data directory's path with -files added. */
    private static function filesRoot(Config $config): string
    {
        $configured = rtrim((string) $config->get('files_root', ''), '/\\');

        return $configured !== '' ? $configured : rtrim((string) $config->get('data_dir', ''), '/\\') . '-files';
    }

    /**
     * Where attached files are kept: it must exist, and it must not be somewhere a web server
     * could serve it from, or somewhere the agent may not read.
     *
     * @return array{severity: string, check: string, detail: string, remedy: string}
     */
    private static function checkFilesRoot(Config $config): array
    {
        $root = DenyList::normalise(self::filesRoot($config));
        $places = [
            'site_doc_root' => 'the website',
            'site_app_root' => 'the website',
            'data_dir' => 'the data directory',
        ];

        foreach ($places as $key => $words) {
            $other = DenyList::normalise((string) $config->get($key, ''));

            if ($other === '' || ($root !== $other && !str_starts_with($root, rtrim($other, '/') . '/'))) {
                continue;
            }

            return self::warn(
                'files.root',
                'The folder for attached files, ' . $root . ', is inside ' . $words . '.',
                $key === 'data_dir'
                    ? 'Move it out: a turn may not read the data directory, so it could not read the files '
                        . 'it was sent. Set files_root to a folder beside it.'
                    : 'Move it outside the document root, or a web server could serve what people attach. '
                        . 'Set files_root to a folder beside the data directory.'
            );
        }

        return is_dir($root)
            ? self::ok('files.root', 'Attached files are kept in ' . $root . ', outside the website.')
            : self::warn(
                'files.root',
                'The folder for attached files, ' . $root . ', does not exist.',
                'Create it for the agent user (mkdir -m 0700, then chown) and add it to ReadWritePaths in '
                . 'the service file. php bin/wgl install does both.'
            );
    }

    /**
     * Who can reach the Claude credential. The web user must not be able to.
     *
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    private static function checkCredential(Config $config): array
    {
        $home = (string) $config->get('agent.claude_home', '');
        $findings = [];

        if ($home === '' || !is_dir($home)) {
            return [self::fail(
                'claude.home',
                'The credential directory ' . $home . ' does not exist.',
                'Run: php bin/wgl install, then sign in as the agent user: '
                . 'sudo -u wgl-agent HOME=' . $home . ' claude /login'
            )];
        }

        if (DIRECTORY_SEPARATOR === '/') {
            $perms = @fileperms($home);
            $mode = is_int($perms) ? ($perms & 0777) : 0;

            $findings[] = ($mode & 0o077) === 0
                ? self::ok('claude.home.mode', 'Mode ' . decoct($mode) . ', readable only by its owner.')
                : self::fail(
                    'claude.home.mode',
                    'The credential directory is mode ' . decoct($mode) . ', so other users can read it.',
                    'chmod 0700 ' . $home . '. This is the directory holding the token that '
                    . 'pays for your model calls.'
                );

            // The uid split: a web user that is also the agent user could read the token from
            // /proc/<pid>/environ. Separate users need no hidepid and no container.
            $owner = @fileowner($home);
            $findings[] = is_int($owner)
                ? self::ok('claude.home.owner', 'Owned by uid ' . $owner . '.')
                : self::warn('claude.home.owner', 'Could not read the owner.', 'Check the path.');
        }

        $tokenFile = (string) $config->get('agent.token_file', '');
        $tokenFile = $tokenFile !== '' ? $tokenFile : rtrim((string) $config->get('data_dir', ''), '/') . '/claude-token/token.json';
        $signedIn = ClaudeCheck::signedIn($home, $tokenFile);

        $instance = (string) $config->get('instance', '');
        $signIn = 'sudo php ' . self::word(dirname(__DIR__, 2) . '/bin/wgl') . ' claude:login' . ($instance === '' ? '' : ' --instance ' . self::word($instance));
        $findings[] = $signedIn
            ? self::ok('claude.signed_in', 'A Claude credential is present (' . (is_file($tokenFile) ? 'browser sign-in' : 'server login') . ').')
            : self::warn(
                'claude.signed_in',
                'Claude Code is not signed in for the agent.',
                'Until you sign in, the AI cannot answer any request. Settings in the Menu shows how, or on the '
                . "server run:\n" . $signIn
            );

        if (is_file($tokenFile) && DIRECTORY_SEPARATOR === '/') {
            $tokenMode = (int) @fileperms($tokenFile) & 0777;
            $findings[] = ($tokenMode & 0o077) === 0
                ? self::ok('claude.token.mode', 'The browser sign-in token is mode ' . decoct($tokenMode) . '.')
                : self::fail('claude.token.mode', 'The token file is mode ' . decoct($tokenMode) . '.', 'chmod 0600 ' . $tokenFile);
        }

        $binary = (string) $config->get('agent.claude_binary', 'claude');
        $findings[] = self::checkBinary($binary, (string) $config->get('agent_user', 'wgl-agent'), $home);

        return $findings;
    }

    /** Where Unix will not say who we are, we are taken to be root. */
    private static function isRoot(): bool
    {
        return DIRECTORY_SEPARATOR === '/' && (!function_exists('posix_geteuid') || posix_geteuid() === 0);
    }

    /**
     * The claude program: found, answering, new enough. Run as root (`sudo wgl doctor`), it is
     * started only when nobody but root can change it, and then as the agent user.
     *
     * @param string $binary     The configured value, absolute or a bare command name.
     * @param string $agentUser  Who it runs as when the doctor is root.
     * @param string $claudeHome The agent's HOME for the CLI.
     * @param array{root?: bool, trusted?: \Closure, account?: \Closure, version?: \Closure, restricted?: \Closure} $system For tests.
     * @return array{severity: string, check: string, detail: string, remedy: string}
     */
    public static function checkBinary(string $binary, string $agentUser, string $claudeHome, array $system = []): array
    {
        $resolved = ClaudeCheck::resolve($binary, getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');

        if ($resolved === null) {
            return self::fail('claude.binary', ClaudeCheck::MESSAGE_MISSING, 'Install Claude Code, then set agent.claude_binary to its absolute path.');
        }

        $as = [];

        if ($system['root'] ?? self::isRoot()) {
            $why = ClaudeCheck::notForRoot($resolved, $system['trusted'] ?? null);

            if ($why !== null) {
                return self::fail(
                    'claude.binary',
                    $why . ' Its version was not checked.',
                    'Install Claude Code for the whole server, not in one user\'s folder, or make the file and the '
                    . 'folders above it root\'s (chown root:root, chmod go-w).'
                );
            }

            try {
                $as = ClaudeCheck::asAgent($agentUser, $claudeHome, $system['account'] ?? null);
            } catch (\RuntimeException $e) {
                return self::fail(
                    'claude.binary',
                    $e->getMessage() . ' Its version was not checked.',
                    'Set agent_user in config.php to the service\'s own user, or run: sudo php bin/wgl install'
                );
            }
        }

        $version = ($system['version'] ?? ClaudeCheck::version(...))($resolved, 20, $as);

        if (!$version['ok']) {
            return self::fail('claude.binary', $resolved . ' ' . $version['detail'] . '.', 'Check the Claude Code installation.');
        }

        if (!($system['restricted'] ?? ClaudeCheck::supportsRestricted(...))($resolved, $as)) {
            return self::fail(
                'claude.binary',
                'Claude Code ' . $version['version'] . ' has no --restricted mode, which every turn uses to run without a shell.',
                'Update Claude Code for the agent user.'
            );
        }

        return self::ok('claude.binary', 'Claude Code ' . $version['version'] . ' at ' . $resolved . ', with --restricted.');
    }

    /**
     * The user split, checked from each side: who owns what, and what each user can read.
     *
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    private static function checkUserSplit(string $configPath, Config $config): array
    {
        $findings = [];
        $webPath = dirname($configPath) . '/web.php';

        if (!is_file($webPath)) {
            return [self::fail('web.config', 'There is no ' . $webPath . ' for the web tier.', 'Run: sudo php bin/wgl install --force')];
        }

        try {
            $web = Config::fromFile($webPath);
            $leaks = array_filter(
                ['auth.pepper', 'auth.cms_shared_secret'],
                static fn (string $key): bool => (string) $web->get($key, '') !== ''
            );
            $findings[] = $leaks === []
                ? self::ok('web.config', 'web.php carries no secret beyond the bridge key.')
                : self::fail('web.config', 'web.php contains ' . implode(' and ', $leaks) . '.', 'Remove them: only the agent service needs them.');
        } catch (\Throwable $e) {
            $findings[] = self::fail('web.config', $e->getMessage(), 'Run: sudo php bin/wgl install --force');
        }

        if (DIRECTORY_SEPARATOR !== '/' || !function_exists('posix_getpwuid')) {
            return $findings;
        }

        $name = static function (string $path): string {
            $info = @posix_getpwuid((int) @fileowner($path));

            return is_array($info) ? (string) $info['name'] : '?';
        };
        $group = static function (string $path): string {
            $info = @posix_getgrgid((int) @filegroup($path));

            return is_array($info) ? (string) $info['name'] : '?';
        };
        $agent = (string) $config->get('agent_user', 'wgl-agent');
        $webUser = (string) $config->get('web_user', 'wgl-web');

        $findings[] = $name($configPath) === $agent
            ? self::ok('config.owner', 'config.php is owned by ' . $agent . '.')
            : self::fail('config.owner', 'config.php is owned by ' . $name($configPath) . '.', 'chown ' . $agent . ' ' . $configPath);
        $findings[] = $group($webPath) === $webUser && ((int) @fileperms($webPath) & 0o007) === 0
            ? self::ok('web.config.owner', 'web.php is readable by ' . $webUser . ' and nobody else but root.')
            : self::fail('web.config.owner', 'web.php has group ' . $group($webPath) . '.', 'chgrp ' . $webUser . ' ' . $webPath . ' && chmod 0640 ' . $webPath);

        $filesRoot = self::filesRoot($config);

        foreach ([(string) $config->get('data_dir', ''), (string) $config->get('stage_root', ''), $filesRoot] as $dir) {
            // A missing folder for attached files is a warning of its own (checkFilesRoot), not
            // a wrong owner: an install made before attachments existed does not have one yet.
            if ($dir === '' || ($dir === $filesRoot && !is_dir($dir))) {
                continue;
            }

            $mode = (int) @fileperms($dir) & 0777;
            $findings[] = $name($dir) === $agent && ($mode & 0o077) === 0
                ? self::ok('data.' . basename($dir), $dir . ' is ' . $agent . ', mode ' . decoct($mode) . '.')
                : self::fail('data.' . basename($dir), $dir . ' is ' . $name($dir) . ', mode ' . decoct($mode) . '.', 'chown -R ' . $agent . ' ' . $dir . ' && chmod 0700 ' . $dir);
        }

        $webInfo = @posix_getpwnam($webUser);
        $agentInfo = @posix_getpwnam($agent);

        if (!is_array($webInfo) || !is_array($agentInfo)) {
            $findings[] = self::fail('users', 'The ' . $agent . ' or ' . $webUser . ' user does not exist.', 'Run: sudo php bin/wgl install');

            return $findings;
        }

        $findings[] = $webInfo['uid'] !== $agentInfo['uid']
            ? self::ok('users.split', $webUser . ' and ' . $agent . ' are different users.')
            : self::fail('users.split', $webUser . ' and ' . $agent . ' are the same user.', 'They must be separate users: that is what keeps the token away from the web tier.');

        $secrets = self::secrets($configPath, $config);
        array_push($findings, ...self::checkWebCannotRead($webUser, $secrets, self::isRoot(), self::runAs(...)));

        return $findings;
    }

    /** @return list<string> Everything the web user must not be able to read, where the settings say it is. */
    public static function secrets(string $configPath, Config $config): array
    {
        $data = rtrim((string) $config->get('data_dir', ''), '/');
        $home = rtrim((string) $config->get('agent.claude_home', ''), '/');
        $database = (string) $config->get('database_path', '');
        $secrets = [
            $configPath,
            $database !== '' && $database !== ':memory:' ? $database : $data . '/webgentic.sqlite',
            (string) $config->get('agent.token_file', '') ?: $data . '/claude-token/token.json',
            $data . '/pull-token',
            $data . '/image-key',
            $home,
            rtrim((string) $config->get('agent.claude_config_dir', ''), '/'),
        ];

        foreach (self::claudeFolders($config) as $folder) {
            $secrets[] = $folder . '/.credentials.json';
        }

        return array_values(array_unique(array_filter($secrets)));
    }

    /** @return list<string> Where a sign-in can be: under the agent's HOME, and in the folder the settings name. */
    private static function claudeFolders(Config $config): array
    {
        return array_values(array_unique(array_filter([
            rtrim((string) $config->get('agent.claude_home', ''), '/') . '/.claude',
            rtrim((string) $config->get('agent.claude_config_dir', ''), '/'),
        ])));
    }

    /**
     * Read access as the web user, tried by the operating system rather than inferred. `runuser`
     * ends with 1 when the caller is not root, the same answer as "cannot read", so without root
     * and a command that does run as that user nothing is claimed.
     *
     * @param list<string> $secrets Files and folders; those that are not there are passed over.
     * @param \Closure(string, list<string>): int $runAs The exit status of a command run as a user.
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    public static function checkWebCannotRead(string $webUser, array $secrets, bool $root, \Closure $runAs): array
    {
        if (!$root || $runAs($webUser, ['true']) !== 0) {
            return [self::warn(
                'users.web_cannot_read',
                'Not checked: ' . ($root ? 'no command could be run as ' . $webUser : 'only root can try to read a file as ' . $webUser) . '.',
                'Run: sudo php bin/wgl doctor'
            )];
        }

        $findings = [];

        foreach (array_filter($secrets, 'file_exists') as $secret) {
            $findings[] = match ($runAs($webUser, ['test', '-r', $secret])) {
                1 => self::ok('users.web_cannot_read', $webUser . ' cannot read ' . basename($secret) . '.'),
                0 => self::fail('users.web_cannot_read', $webUser . ' can read ' . $secret . '.', 'Fix its owner and mode: it belongs to the agent user, mode 0600 for a file and 0700 for a folder.'),
                default => self::warn('users.web_cannot_read', 'Not checked: could not try ' . $secret . ' as ' . $webUser . '.', 'Run: sudo php bin/wgl doctor'),
            };
        }

        return $findings;
    }

    /**
     * Is each private folder and file outside the website, wherever the settings have moved since
     * the install?
     *
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    public static function checkDataLocation(Config $config): array
    {
        $data = rtrim((string) $config->get('data_dir', ''), '/\\');
        $at = static fn (string $key, string $else = ''): string => rtrim((string) $config->get($key, ''), '/\\') ?: $else;
        $paths = [
            'data_dir' => $data,
            'stage_root' => $at('stage_root', $data . '-stage'),
            'files_root' => self::filesRoot($config),
            'preview_root' => $config->get('preview.enabled', true) === false ? '' : $at('preview_root', $data . '-preview'),
            'agent.claude_home' => $at('agent.claude_home'),
            'agent.claude_config_dir' => $at('agent.claude_config_dir'),
            'agent.token_file' => $at('agent.token_file', $data . '/claude-token/token.json'),
            'log.path' => $at('log.path'),
            'database_path' => $at('database_path') === ':memory:' ? '' : $at('database_path'),
        ];
        $sites = [];

        foreach (['site_doc_root', 'site_app_root'] as $key) {
            if ($at($key) !== '') {
                $sites[] = rtrim(self::resolved($at($key)), '/') . '/';
            }
        }

        $findings = [];

        foreach ($paths as $key => $path) {
            $real = $path === '' ? '' : self::resolved($path);

            foreach ($real === '' ? [] : $sites as $site) {
                if (str_starts_with($real . '/', $site)) {
                    $findings[] = self::fail(
                        'data.location',
                        $key . ' is inside your website, at ' . $real . '. Your web server could hand it out.',
                        'Move it outside the website, for example under /var/lib/webgentic-local, and change ' . $key . ' in config.php.'
                    );

                    break;
                }
            }
        }

        return $findings !== [] ? $findings : [self::ok('data.location', 'The data, working copies, token and log are outside the website.')];
    }

    /** A path with its links followed, as far as it exists. */
    private static function resolved(string $path): string
    {
        $rest = '';

        while (($real = @realpath($path)) === false && dirname($path) !== $path) {
            $rest = '/' . basename($path) . $rest;
            $path = dirname($path);
        }

        return DenyList::normalise(($real === false ? $path : $real) . $rest);
    }

    /** @return list<string> What root and the service load from the code, in folders and as single files. */
    public static function codeParts(string $repo): array
    {
        return array_map(
            static fn (string $part): string => $repo . '/' . $part,
            ['bin', 'src', 'public', 'server', 'cms', 'skills', 'browser', 'vendor', 'install.sh']
        );
    }

    /**
     * Why root must not install or upgrade from this code, with the one command that puts it
     * right; null when only root can change it.
     *
     * @param ?\Closure(string): bool $trusted For tests.
     */
    public static function codeRefusal(string $repo, ?\Closure $trusted = null): ?string
    {
        $trusted ??= Installation::rootOnly(...);

        foreach (self::checkCodeOwner(self::codeParts($repo), $trusted, true) as $finding) {
            if ($finding['severity'] !== self::FAIL) {
                continue;
            }

            $fix = static fn (string $at): string => 'sudo chown -R root:root ' . $at . ' && sudo chmod -R go-w ' . $at;

            // A folder above that is not root's cannot be mended from here: the code has to move.
            return $finding['detail'] . ' Nothing was changed. Run this, then try again: ' . ($trusted(dirname($repo))
                ? $fix($repo)
                : 'sudo cp -a ' . $repo . ' /opt/webgentic-local && ' . $fix('/opt/webgentic-local') . ', and run it from there');
        }

        return null;
    }

    /**
     * Root runs this code, and the agent user runs it beside the Claude token, so only root may
     * change it: every file in the code's folders, the settings folder and what is in it.
     *
     * @param list<string> $folders Folders, and single files.
     * @param ?\Closure(string): bool $trusted For tests.
     * @param ?string $settings The settings folder.
     * @param string $config The settings file in it: the agent user's, and root reads it as that user.
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    public static function checkCodeOwner(array $folders, ?\Closure $trusted = null, bool $unix = DIRECTORY_SEPARATOR === '/', ?string $settings = null, string $config = 'config.php'): array
    {
        if (!$unix) {
            return [self::warn('code.owner', 'Who owns the code was not checked: this needs Linux.', 'Windows is a development platform for this product; see INSTALL.md.')];
        }

        $trusted ??= Installation::rootOnly(...);
        $findings = [];
        $open = static fn (string $path, string $command): array => self::fail(
            'code.owner',
            $path . ' can be changed by someone other than root, and root runs it.',
            'Run: ' . $command . '. The folders above it must be root\'s too.'
        );
        $walk = static fn (string $folder): \RecursiveIteratorIterator => new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        $unread = static fn (string $folder): array => self::warn('code.owner', 'Not checked: part of ' . $folder . ' could not be read.', 'Run: sudo php bin/wgl doctor');

        foreach (array_filter($folders, 'file_exists') as $folder) {
            $bad = $trusted($folder) ? null : $folder;

            try {
                foreach ($bad === null && is_dir($folder) ? $walk($folder) : [] as $entry) {
                    if (!$trusted($entry->getPathname())) {
                        $bad = $entry->getPathname();

                        break;
                    }
                }
            } catch (\UnexpectedValueException) {
                $findings[] = $unread($folder);
            }

            if ($bad !== null) {
                $findings[] = $open($bad, 'sudo chown -R root:root ' . $folder . ' && sudo chmod -R go-w ' . $folder);
            }
        }

        if ($settings !== null && !$trusted($settings)) {
            $findings[] = $open($settings, 'sudo chown root:root ' . $settings . ' && sudo chmod go-w ' . $settings);
        }

        // What is loaded from there: PHP files, the list uninstall follows, and what the web server
        // includes. Not the whole tree, because a config.php may sit in a folder as big as /etc.
        $loaded = $settings === null ? [] : array_merge(
            glob($settings . '/*.php') ?: [],
            [$settings . '/install.json', $settings . '/generated'],
            glob($settings . '/generated/*') ?: []
        );

        foreach (array_filter($loaded, 'file_exists') as $path) {
            if ($path !== $settings . '/' . $config && !$trusted($path)) {
                // The group stays: it is how the web user and the site's user read their files.
                $findings[] = $open($path, 'sudo chown root ' . $path . ' && sudo chmod go-w ' . $path);
            }
        }

        return $findings !== [] ? $findings : [self::ok('code.owner', 'Only root can change the code and the settings folder.')];
    }

    /**
     * Request what the website and the interface really serve.
     *
     * @param bool $recorded False when root has no record of the install, so cannot tell whose the website is.
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    private static function checkHttp(Config $config, bool $recorded): array
    {
        $siteUrl = rtrim((string) $config->get('site_url', ''), '/');
        $baseUrl = rtrim((string) $config->get('base_url', ''), '/');
        $fetch = self::fetch(...);
        $findings = self::checkHttps($config, $fetch);

        if ($siteUrl === '') {
            $findings[] = self::warn('http.site', 'site_url is not set, so what the website serves was not checked.', 'Set site_url in the configuration.');

            return $findings;
        }

        array_push($findings, ...self::checkOutside($config, $fetch, $recorded ? self::siteWriter($config) : null));

        if ($baseUrl !== '') {
            $status = self::status($baseUrl . '/');
            $findings[] = $status === 200
                ? self::ok('http.ui', 'The interface answers at ' . $baseUrl . '/.')
                : self::warn('http.ui', $baseUrl . '/ answered ' . ($status ?? 'nothing') . '.', 'Check the interface\'s server block and the wgl-web PHP-FPM pool.');

            $findings[] = parse_url($baseUrl, PHP_URL_HOST) !== parse_url($siteUrl, PHP_URL_HOST)
                ? self::ok('http.ui_origin', 'The interface has an address of its own.')
                : self::ok('http.ui_origin', 'The interface is on the website\'s own address, at ' . (parse_url($baseUrl, PHP_URL_PATH) ?: '/')
                    . '. It is as safe as the website\'s own admin: a harmful script in a page of the website could act in either.');

            if ($config->get('dock.enabled', true) !== false) {
                $findings = array_merge($findings, self::checkDock($siteUrl, $baseUrl));
            }
        }

        return $findings;
    }

    /**
     * A password sent over http can be read on the way. Each address that others can reach has to
     * be https, and its http twin has to send visitors on.
     *
     * @param \Closure(string): array{0: ?int, 1: string, 2: string} $fetch Status, body, Location.
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    public static function checkHttps(Config $config, \Closure $fetch): array
    {
        $findings = [];
        $seen = [];

        foreach (['site_url', 'base_url'] as $key) {
            $url = rtrim((string) $config->get($key, ''), '/');
            $parts = parse_url($url);
            $host = strtolower((string) ($parts['host'] ?? ''));
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $origin = $scheme . '://' . $host . ':' . ($parts['port'] ?? '');

            if ($host === '' || isset($seen[$origin])) {
                continue;
            }

            $seen[$origin] = true;

            if (self::isLocal($host)) {
                $findings[] = self::ok('http.https', $url . ' is a local address, so https is not asked for.');

                continue;
            }

            if ($scheme !== 'https') {
                $findings[] = self::fail(
                    'http.https',
                    'Your password and sign-in travel unprotected at ' . $url . '.',
                    'Set up https on your web server, then change ' . $key . ' in config.php.'
                );

                continue;
            }

            $plain = 'http://' . $host . '/';
            $at = $plain;
            $secure = false;

            for ($hops = 0; $hops < 4 && $at !== null; $hops++) {
                [$status, , $to] = $fetch($at);
                $moved = in_array($status, [301, 302, 303, 307, 308], true);
                $there = parse_url($to);
                // To https on this website or its www twin: anywhere else is not our visitors' protection.
                $secure = $moved && is_array($there) && !str_contains($to, '\\') && !isset($there['user'])
                    && strtolower($there['scheme'] ?? '') === 'https' && self::bare($there['host'] ?? '') === self::bare($host);
                $at = $moved && !$secure ? self::sameSite($at, $to) : null;
            }

            $findings[] = $secure
                ? self::ok('http.https', $url . ' uses https, and ' . $plain . ' sends visitors to it.')
                : self::warn(
                    'http.https',
                    ($status === null ? 'Not checked: nothing answered on ' . $plain . ' from this server.' : $plain . ' does not send visitors to https on your own website (it answered ' . $status . ').'),
                    'In the port 80 site of your web server, redirect to https. Apache: Redirect permanent / https://' . $host . '/ (nginx: return 301 https://$host$request_uri;)'
                );
        }

        return $findings;
    }

    private static function isLocal(string $host): bool
    {
        return !str_contains($host, '.') && !str_starts_with($host, '[')
            || $host === '[::1]'
            || preg_match('/\.(localhost|local|test|internal)$|^(127|10)(\.\d+){3}$|^192\.168(\.\d+){2}$|^172\.(1[6-9]|2\d|3[01])(\.\d+){2}$/', $host) === 1;
    }

    /**
     * What a stranger gets from our own addresses: no cookie, the files that must never be
     * readable. A refusal counts only after a harmless file has been read back from the same
     * website, because no answer, a wrong certificate or a redirect elsewhere look like one.
     *
     * @param \Closure(string): array{0: ?int, 1: string, 2: string} $fetch Status (null for no answer), body, Location.
     * @param SiteFiles|null $files Writes the test files as the website's user, and removes them. Null: none are made.
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    public static function checkOutside(Config $config, \Closure $fetch, ?SiteFiles $files): array
    {
        $siteUrl = rtrim((string) $config->get('site_url', ''), '/');
        $baseUrl = rtrim((string) $config->get('base_url', ''), '/');
        $docRoot = rtrim((string) $config->get('site_doc_root', ''), '/');
        $from = ' Asked from this server.';
        $findings = [];
        $unsure = [];
        $refused = 0;
        $blind = '';
        $token = 'wgl-doctor-' . bin2hex(random_bytes(6));
        // Not in the name: a "not found" page that repeats the address must not pass for the file.
        $words = 'wgl-words-' . bin2hex(random_bytes(6));
        $folder = $docRoot . '/' . $token . '-list';
        $written = [];
        $put = static function (string $file, string $content) use ($files, &$written): bool {
            if ($files === null || !$files->write($file, $content)) {
                return false;
            }

            $written[] = $file;

            return true;
        };
        // With the interface as a folder in the website, no virtual host was edited: what the
        // website served before it still serves. Its history and secrets are another matter.
        $inSite = WebFolder::inSite($config);
        $folderWay = $inSite !== '' && is_file($inSite . '/.htaccess');
        // An answer that is not a web page, so it can be a file as it is.
        $text = static fn (string $body): bool => preg_match('/<(!doctype|html)\b/i', $body) !== 1;
        // A hardened umask would make files the web server cannot read: a 403 that proves nothing.
        $umask = umask(0022);

        try {
            $control = $siteUrl . '/' . $token . '.txt';

            if ($docRoot === '' || !is_dir($docRoot) || !$put($docRoot . '/' . $token . '.txt', $words)) {
                $blind = $files === null
                    ? 'this install has no record of whose the website is'
                    : 'a test file could not be made in the website';
            } else {
                [$status, $body] = self::followed($fetch, $control);

                if ($status !== 200 || trim($body) !== $words) {
                    $blind = 'a harmless test file at ' . $control . ' could not be read back (it ' . self::answered($status) . ')';
                }
            }

            // What each body holds when the file really is served. The fixed addresses are asked even
            // when no test file could be read back: only what a refusal means depends on that.
            $has = static fn (string $pattern): \Closure => static fn (string $body): bool => preg_match($pattern, $body) === 1;
            $log = $has('/^\[\d{2}-[A-Z][a-z]{2}-\d{4} \d{2}:|PHP (Fatal error|Parse error|Warning|Notice|Deprecated|Stack trace)/m');
            $wanted = [
                '/.git/HEAD' => $has('/^(ref: |[0-9a-f]{40})/'),
                '/.git/config' => $has('/^\[core\]/m'),
                '/.env' => static fn (string $body): bool => $text($body) && preg_match('/^\s*(export\s+)?[A-Z][A-Z0-9_]*\s*=/m', $body) === 1,
                '/composer.json' => $has('/"require/'),
                '/wp-config.php.bak' => $has('/<\?php|DB_PASSWORD/'),
                '/debug.log' => $log,
                '/wp-content/debug.log' => $log,
                '/error_log' => $log,
            ];

            if ($blind === '') {
                foreach (['.sql', '.md', '.php.bak-20260101'] as $ending) {
                    if ($put($docRoot . '/' . $token . $ending, $words)) {
                        $wanted['/' . $token . $ending] = $has('/' . $words . '/');
                    } else {
                        $unsure[] = 'no test file ending ' . $ending . ' could be made';
                    }
                }

                if (DIRECTORY_SEPARATOR === '\\') {
                    @mkdir($folder);
                }

                if ($put($folder . '/' . $token . '.inside', $words)) {
                    $wanted['/' . $token . '-list/'] = $has('/' . $token . '\.inside/');
                } else {
                    $unsure[] = 'no test folder could be made';
                }
            }

            $open = [];

            foreach ($wanted as $path => $served) {
                [$status, $body] = self::followed($fetch, $siteUrl . $path);

                // A private file in the answer is a failure under any status. Under another status
                // than 200, an error page may hold the same words as a settings file; our own words
                // are in no page but the file.
                if ($served($body) && ($status === 200 || str_contains($path, $token) || $text($body))) {
                    $theirs = $folderWay && ($path === '/composer.json' || str_starts_with($path, '/' . $token));
                    $open[$theirs ? self::WARN : self::FAIL][$path] = $siteUrl . $path;
                } elseif ($blind === '' && ($status === 403 || $status === 404)) {
                    $refused++;
                } else {
                    $unsure[] = $siteUrl . $path . ' ' . self::answered($status);
                }
            }
        } finally {
            umask($umask);

            // Without a shell, on Windows, nobody else is at work in the website: take them away here.
            foreach ($written as $file) {
                if ($files !== null && !$files->remove($file) && DIRECTORY_SEPARATOR === '\\') {
                    @unlink($file);
                }
            }

            if ($files !== null && is_dir($folder) && !$files->removeEmptyFolder($folder) && DIRECTORY_SEPARATOR === '\\') {
                @rmdir($folder);
            }

            clearstatcache();
            $left = array_values(array_filter(array_merge($written, [$folder]), 'file_exists'));
        }

        foreach ($open as $severity => $addresses) {
            array_push($findings, ...self::openAddresses($addresses, $severity));
        }

        if ($left !== []) {
            $findings[] = self::warn(
                'outside.answers',
                'Test files could not be removed from your website: ' . implode(', ', $left) . '.',
                'Delete them by hand.'
            );
        }

        if ($baseUrl !== '') {
            [$front, $page] = self::followed($fetch, $baseUrl . '/');
            [$status, $body] = self::followed($fetch, $baseUrl . '/api/me');

            // The route answers in JSON. A sign-in page in front of it answers 200 too.
            if (str_starts_with(ltrim($body), '{') && ($status === 200 || preg_match('/"email"\s*:/', $body) === 1)) {
                $findings[] = self::fail('outside.answers', 'Anyone can read ' . $baseUrl . '/api/me without signing in.' . $from, 'Send that address to the interface itself, with nothing in front that keeps or changes its answers, then run the doctor again.');
            } elseif ($status === 401 || ($status === 404 && str_contains($page, 'id="claim-form"'))) {
                // Until the install is claimed there is no account: the interface shows the form
                // that makes one, and this address is not there.
                $refused++;
            } else {
                $unsure[] = $baseUrl . '/api/me ' . self::answered($status) . ', not 401';
            }

            [$status, $body] = self::followed($fetch, $baseUrl . '/web.php');

            if (preg_match('/<\?php|\'bridge\'/', $body) === 1 && ($status === 200 || $text($body))) {
                $findings[] = self::fail('outside.answers', 'Anyone can read ' . $baseUrl . '/web.php.' . $from, 'Serve only the public folder of Webgentic Local at that address, then run the doctor again.');
            } elseif (($status === 403 || $status === 404) && $front === 200) {
                $refused++;
            } else {
                $unsure[] = $baseUrl . '/web.php ' . self::answered($status);
            }
        }

        if ($blind !== '') {
            $findings[] = self::warn(
                'outside.answers',
                'I could not test what a stranger sees: ' . $blind . '. Treat this as not checked.' . $from,
                $files === null
                    ? 'Run: sudo php bin/wgl upgrade, then run the doctor again.'
                    : 'Check site_url and site_doc_root in config.php, then run: sudo php bin/wgl doctor'
            );
        } elseif ($unsure !== []) {
            $findings[] = self::warn(
                'outside.answers',
                'Not checked: ' . implode('; ', array_slice($unsure, 0, 4)) . (count($unsure) > 4 ? '; and ' . (count($unsure) - 4) . ' more' : '') . '.' . $from,
                'Open these on your phone, off wifi. You should be refused.'
            );
        }

        return $findings !== [] ? $findings : [self::ok(
            'outside.answers',
            $refused . ' addresses that must stay private were refused or are not there.' . $from . ' Also open ' . $siteUrl . '/.git/HEAD on your phone, off wifi.'
        )];
    }

    /**
     * One message for the files anyone can read, however many, with each line that closes them
     * once. A folder that lists its files is put right in another way, so it has its own.
     *
     * @param array<string, string> $addresses The path asked for, and the whole address.
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    private static function openAddresses(array $addresses, string $severity): array
    {
        $repo = dirname(__DIR__, 2);
        $files = $lines = $nginx = $findings = [];

        foreach ($addresses as $path => $url) {
            if (str_ends_with($path, '-list/')) {
                $findings[] = [
                    'severity' => $severity,
                    'check' => 'outside.answers',
                    'detail' => 'Anyone can see the list of files in a folder of your website, for example ' . $url . '. Asked from this server.',
                    'remedy' => "Add this line to the <Directory> of your website, reload the web server and run the doctor again:\n"
                        . "Options -Indexes\n(nginx: autoindex off;)",
                ];
                continue;
            }

            $files[] = $url;

            if (str_contains($path, '.php.bak-')) {
                $lines['backup'] = 'RedirectMatch 404 "\.php[._~-][^/]*$"';
                $nginx['backup'] = '(nginx: location ~* \.php[._~-] { return 404; })';
            } else {
                $lines['rules'] = 'IncludeOptional ' . $repo . '/server/apache.conf';
                $nginx['rules'] = '(nginx: copy the "deny all" blocks from ' . $repo . '/server/nginx.conf)';
            }
        }

        if ($files !== []) {
            $last = array_pop($files);
            $findings[] = [
                'severity' => $severity,
                'check' => 'outside.answers',
                'detail' => 'Anyone can read ' . ($files === [] ? '' : implode(', ', $files) . ' and ') . $last . '. Asked from this server.',
                'remedy' => 'Add ' . (count($lines) === 1 ? 'this line' : 'these lines') . " to your website's <VirtualHost>, reload the web server and run the doctor again:\n"
                    . implode("\n", $lines) . "\n" . implode("\n", $nginx),
            ];
        }

        return $findings;
    }

    /** The website's own user writes the test files: root writing there could be led elsewhere by a link. */
    private static function siteWriter(Config $config): SiteFiles
    {
        $user = (string) $config->get('site_user', '');
        $owner = @fileowner((string) $config->get('site_doc_root', ''));

        if ($user === '' && is_int($owner) && function_exists('posix_getpwuid')) {
            $user = (string) (posix_getpwuid($owner)['name'] ?? '');
        }

        return new SiteFiles($user);
    }

    /**
     * The answer at an address, after at most three redirects on the same host or its www twin.
     *
     * @param \Closure(string): array{0: ?int, 1: string, 2: string} $fetch
     * @return array{0: ?int, 1: string}
     */
    private static function followed(\Closure $fetch, string $url): array
    {
        for ($hops = 0;; $hops++) {
            [$status, $body, $to] = $fetch($url);
            $next = $hops < 3 && in_array($status, [301, 302, 303, 307, 308], true) ? self::sameSite($url, $to) : null;

            if ($next === null) {
                return [$status, $body];
            }

            $url = $next;
        }
    }

    /** Where a redirect leads, when that is the same host or its www twin; else null. */
    private static function sameSite(string $from, string $to): ?string
    {
        $a = parse_url($from);

        if (str_starts_with($to, '/') && !str_starts_with($to, '//')) {
            return ($a['scheme'] ?? '') . '://' . ($a['host'] ?? '') . (isset($a['port']) ? ':' . $a['port'] : '') . $to;
        }

        $b = parse_url($to);

        return in_array(strtolower((string) ($b['scheme'] ?? '')), ['http', 'https'], true)
            && self::bare($b['host'] ?? '') === self::bare($a['host'] ?? '')
            && ($a['port'] ?? null) === ($b['port'] ?? null) ? $to : null;
    }

    /** A host without its "www.", so that the two names of one website compare equal. */
    private static function bare(string $host): string
    {
        return (string) preg_replace('/^www\./', '', strtolower($host));
    }

    private static function answered(?int $status): string
    {
        return $status === null ? 'did not answer' : 'answered ' . $status;
    }

    /**
     * The drawer on the website's pages: is dock.js served, and does the interface's served
     * policy let the website frame it? A web server that sets its own Content-Security-Policy
     * or X-Frame-Options for the interface replaces the application's and the drawer stays blank.
     *
     * @return list<array{severity: string, check: string, detail: string, remedy: string}>
     */
    private static function checkDock(string $siteUrl, string $baseUrl): array
    {
        $parts = parse_url($siteUrl);
        $origin = is_array($parts) && isset($parts['scheme'], $parts['host'])
            ? strtolower($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''))
            : '';
        $findings = [];

        [$status, $headers] = self::headers($baseUrl . '/assets/dock.js');
        $findings[] = $status === 200 && str_contains($headers['content-type'] ?? '', 'javascript')
            ? self::ok('http.dock_js', 'The drawer script is served at ' . $baseUrl . '/assets/dock.js.')
            : self::warn('http.dock_js', $baseUrl . '/assets/dock.js answered ' . ($status ?? 'nothing') . '.', 'The interface\'s server block must serve public/assets/.');

        [, $headers] = self::headers($baseUrl . '/');
        $csp = strtolower($headers['content-security-policy'] ?? '');
        $sameHost = parse_url($baseUrl, PHP_URL_HOST) === parse_url($siteUrl, PHP_URL_HOST);
        $allowed = preg_match('/frame-ancestors([^;]*)/', $csp, $m) === 1
            && ($origin !== '' && str_contains($m[1], $origin) || $sameHost && str_contains($m[1], "'self'"));
        $findings[] = $allowed && ($headers['x-frame-options'] ?? '') !== 'DENY'
            ? self::ok('http.dock_frame', 'The website may show the interface in its drawer, and no other site may.')
            : self::warn(
                'http.dock_frame',
                'The interface\'s served policy does not let ' . ($origin ?: 'the website') . ' frame it, so the drawer on the site stays blank.',
                'Remove X-Frame-Options and Content-Security-Policy from the interface\'s server block: the application sets them.'
            );

        return $findings;
    }

    /** @return array{0: ?int, 1: array<string, string>} Status and lower-cased header names. */
    private static function headers(string $url): array
    {
        $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0]]);
        @file_get_contents($url, false, $context, 0, 1024);
        $raw = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $status = null;
        $headers = [];

        foreach ($raw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m) === 1) {
                $status = (int) $m[1];
            } elseif (str_contains((string) $line, ':')) {
                [$name, $value] = explode(':', (string) $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        return [$status, $headers];
    }

    /**
     * One request with no cookie.
     *
     * @return array{0: ?int, 1: string, 2: string} Status (null for no answer), the start of the body, where a redirect points.
     */
    private static function fetch(string $url): array
    {
        $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0]]);
        $body = (string) @file_get_contents($url, false, $context, 0, 4096);
        $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $status = null;
        $to = '';

        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $m) === 1) {
                $status = (int) $m[1];
            } elseif (preg_match('#^location:\s*(\S+)#i', (string) $header, $m) === 1) {
                $to = $m[1];
            }
        }

        return [$status, $body, $to];
    }

    private static function status(string $url): ?int
    {
        $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0]]);
        // The doctor's only outbound requests, and only to the two addresses in the
        // configuration: the owner's own website and this interface.
        @file_get_contents($url, false, $context, 0, 1024);
        $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);

        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /** @param list<string> $argv */
    private static function runAs(string $user, array $argv): int
    {
        $null = ['file', '/dev/null', 'w'];
        $process = @proc_open(array_merge(['runuser', '-u', $user, '--'], $argv), [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null], $pipes);

        return is_resource($process) ? proc_close($process) : -1;
    }

    /** @return list<array{severity: string, check: string, detail: string, remedy: string}> */
    private static function checkBridge(Config $config): array
    {
        try {
            $endpoint = Endpoint::fromConfig($config);
        } catch (\Throwable $e) {
            return [self::fail('bridge.config', $e->getMessage(), 'Fix bridge.* in the configuration.')];
        }

        $findings = [];

        $findings[] = $endpoint->isProductionGrade()
            ? self::ok('bridge.transport', 'Unix socket at ' . $endpoint->socketPath() . '.')
            : self::fail(
                'bridge.transport',
                'The bridge is on the TCP development transport. Any local process that can '
                . 'read the bridge secret can reach the daemon.',
                'On a server, set bridge.transport to "unix" and bridge.allow_tcp to false. '
                . 'The TCP transport exists so the product can be developed on Windows, where '
                . 'PHP has no unix:// stream transport.'
            );

        $path = $endpoint->socketPath();

        if ($path !== null && DIRECTORY_SEPARATOR === '/' && file_exists($path)) {
            $perms = @fileperms($path);
            $mode = is_int($perms) ? ($perms & 0777) : 0;

            $findings[] = ($mode & 0o007) === 0
                ? self::ok('bridge.socket.mode', 'Mode ' . decoct($mode) . '.')
                : self::fail(
                    'bridge.socket.mode',
                    'The socket is mode ' . decoct($mode) . ', reachable by any local user.',
                    'It should be 0660, owned by the agent user, group-owned by a group '
                    . 'containing only the web user.'
                );
        }

        $client = new AgentClient($endpoint);

        $findings[] = $client->isReachable()
            ? self::ok('bridge.reachable', 'The agent service answered.')
            : self::warn(
                'bridge.reachable',
                'The agent service did not answer on ' . $endpoint->address . '.',
                'Start it: systemctl start wgl-agentd. Until it is running the UI returns 503.'
            );

        return $findings;
    }

    /** @return array{severity: string, check: string, detail: string, remedy: string} */
    private static function checkSecretScanner(Config $config): array
    {
        $scanner = new SecretScanner();

        foreach (self::claudeFolders($config) as $folder) {
            $scanner->addCredentialFile($folder . '/.credentials.json');
        }

        // A self-test: the scanner is given a made-up token, so one that catches nothing is
        // noticed.
        $caught = $scanner->scanText('CLAUDE_CODE_OAUTH_TOKEN=sk-ant-oat01-' . str_repeat('a', 40));

        if ($caught === []) {
            return self::fail(
                'diff.secret_scanner',
                'The diff secret scanner did not recognise a Claude token shape in its self-test.',
                'This is a code defect, not a configuration one. Report it: see SECURITY.md.'
            );
        }

        return self::ok(
            'diff.secret_scanner',
            count(SecretScanner::ruleNames()) . ' rules, self-test passed.'
        );
    }

    /** @return array{severity: string, check: string, detail: string, remedy: string} */
    /** The browser is optional, so what is wrong with it is a warning and never a failure. */
    private static function checkBrowser(Config $config): array
    {
        $state = (new Browser($config))->state();

        return $state['ready']
            ? self::ok('browser', $state['version'] . ', for screenshots and measurements.')
            : self::warn('browser', 'Screenshots and measurements are off. ' . $state['why'], self::todo($state['command']));
    }

    /** What to do about it. Only something a terminal would run is introduced as a command. */
    public static function todo(string $what): string
    {
        return preg_match('/^(sudo|php) /', $what) === 1
            ? 'Run: ' . $what
            : ucfirst(str_replace(', then ', ", then run:\n", $what));
    }

    private static function ok(string $check, string $detail): array
    {
        return ['severity' => self::OK, 'check' => $check, 'detail' => $detail, 'remedy' => ''];
    }

    /** @return array{severity: string, check: string, detail: string, remedy: string} */
    private static function warn(string $check, string $detail, string $remedy): array
    {
        return ['severity' => self::WARN, 'check' => $check, 'detail' => $detail, 'remedy' => $remedy];
    }

    /** @return array{severity: string, check: string, detail: string, remedy: string} */
    private static function fail(string $check, string $detail, string $remedy): array
    {
        return ['severity' => self::FAIL, 'check' => $check, 'detail' => $detail, 'remedy' => $remedy];
    }

    /** One word of a command to copy: quoted when a shell would read more into it. */
    private static function word(string $text): string
    {
        return preg_match('#^[\w./:-]+$#D', $text) === 1 ? $text : "'" . str_replace("'", "'\\''", $text) . "'";
    }
}
