<?php

declare(strict_types=1);

namespace Webgentic\Local;

use Webgentic\Local\Auth\Claim;
use Webgentic\Local\Auth\CmsHandshake;
use Webgentic\Local\Auth\LoginThrottle;
use Webgentic\Local\Auth\PasswordHasher;
use Webgentic\Local\Auth\SessionStore;
use Webgentic\Local\Auth\UserStore;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Cms\Registry;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Support\Clock;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Support\Logger;
use Webgentic\Local\Support\SystemClock;
use Webgentic\Local\Vcs\Git;

/**
 * Wiring for the agent side: the daemon, the CLI and the test harness all build from here.
 *
 * This is a plain factory, not a container, and the only place that knows how the pieces fit.
 * Everything it builds takes its dependencies through the constructor, so tests can pass a
 * frozen clock and an in-memory database and run the real Handler.
 *
 * The web tier does not use this class. It builds a Kernel and an AgentClient and nothing else
 * (tests/Arch/ArchitectureTest.php checks this).
 */
final class App
{
    /** The release this code belongs to, as in CHANGELOG.md. */
    public const VERSION = '0.4.0';

    private ?Database $db = null;
    private ?AdapterInterface $adapter = null;
    private ?Logger $logger = null;
    private ?Git $git = null;

    /**
     * Where this install's configuration was loaded from.
     *
     * The Handler passes the path on to the processes it starts for a turn, which load the
     * configuration themselves.
     */
    private string $configPath = '';

    public function __construct(
        private Config $config,
        private Clock $clock = new SystemClock()
    ) {
    }

    public static function fromConfigFile(string $path, ?Clock $clock = null): self
    {
        $app = new self(Config::fromFile($path), $clock ?? new SystemClock());
        $app->configPath = $path;

        return $app;
    }

    public function configPath(): string
    {
        return $this->configPath;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function database(): Database
    {
        if ($this->db === null) {
            // `database_path` is an undocumented override for the tests, which use ':memory:'
            // so that no test leaves a file behind or sees another test's rows. An install
            // never sets it.
            $override = (string) $this->config->get('database_path', '');
            $dataDir = rtrim((string) $this->config->get('data_dir', ''), '/\\');
            $file = $override !== '' ? $override : $dataDir . '/webgentic.sqlite';
            $this->db = Database::open($file);
            Migrations::run($this->db);
            $this->ensureInstallRow();
        }

        return $this->db;
    }

    public function logger(): Logger
    {
        if ($this->logger === null) {
            $this->logger = new Logger(
                (string) $this->config->get('log.path', sys_get_temp_dir() . '/webgentic-local.log'),
                $this->clock
            );
        }

        return $this->logger;
    }

    /**
     * The CMS adapter.
     *
     * Resolved once, from the configured id if there is one and by detection otherwise. Every
     * consumer reads this one answer, so the repository, the CMS lookup and the write
     * allow-list cannot disagree about where the application root is.
     */
    public function adapter(): AdapterInterface
    {
        if ($this->adapter === null) {
            $registry = new Registry();
            $configured = (string) $this->config->get('cms', '');

            $docRoot = (string) $this->config->get('site_doc_root', '');

            $this->adapter = $configured !== ''
                ? $registry->byId($configured)
                : $registry->detect($docRoot);

            // An adapter chosen by id has not looked at the site yet. Asking for the
            // application root lets it read the site's layout (the Drupal web root name, for
            // example) before anything asks it for content paths or cache commands.
            if ($docRoot !== '') {
                $this->adapter->appRoot($docRoot);
            }
        }

        return $this->adapter;
    }

    /** The application root, from the adapter. Not the document root. */
    public function appRoot(): string
    {
        $configured = (string) $this->config->get('site_app_root', '');

        if ($configured !== '') {
            return rtrim($configured, '/\\');
        }

        return $this->adapter()->appRoot((string) $this->config->get('site_doc_root', ''));
    }

    public function git(): Git
    {
        if ($this->git === null) {
            $this->git = new Git($this->appRoot(), null, (string) $this->config->get('agent_user', 'wgl-agent'));
        }

        return $this->git;
    }

    public function users(): UserStore
    {
        return new UserStore(
            $this->database(),
            new PasswordHasher(),
            $this->clock,
            $this->config->getBool('auth.cms_auto_create_users', false)
        );
    }

    public function sessions(): SessionStore
    {
        return new SessionStore(
            $this->database(),
            $this->clock,
            $this->pepper(),
            $this->config->getInt('auth.session_idle_seconds', 43200),
            $this->config->getInt('auth.session_absolute_seconds', 604800)
        );
    }

    public function throttle(): LoginThrottle
    {
        return new LoginThrottle(
            $this->database(),
            $this->clock,
            $this->config->getInt('auth.lockout_threshold', 5),
            $this->config->getInt('auth.lockout_window_seconds', 900),
            $this->config->getInt('auth.lockout_max_seconds', 3600)
        );
    }

    public function claim(): Claim
    {
        return new Claim($this->database(), $this->clock, $this->pepper());
    }

    public function cms(): CmsHandshake
    {
        return new CmsHandshake(
            $this->database(),
            $this->clock,
            (string) $this->config->get('auth.cms_shared_secret', ''),
            $this->config->getInt('auth.ticket_ttl_seconds', 120)
        );
    }

    public function handler(): Handler
    {
        // site_app_root is written into the config here, once, so that the Handler, the
        // deny-list, the staging copy and the Git root all use the same value.
        $config = $this->config
            ->with('site_app_root', $this->appRoot())
            ->with('config_path', $this->configPath);

        return new Handler(
            $config,
            $this->database(),
            $this->clock,
            $this->logger(),
            $this->adapter(),
            $this->users(),
            $this->sessions(),
            $this->throttle(),
            $this->claim(),
            $this->cms(),
            $this->git()
        );
    }

    /**
     * The pepper for the claim-code hash and the session-token hash.
     *
     * Both values are random 32-byte secrets already. The pepper means a copy of the database
     * (a backup, a stolen snapshot) cannot be used to test a guessed session token without
     * the config file, which is stored elsewhere with different permissions.
     */
    private function pepper(): string
    {
        $pepper = (string) $this->config->get('auth.pepper', '');

        if ($pepper === '') {
            // Fail rather than use a default. A default pepper would be a known constant, and
            // the install would look no different from a correct one.
            throw new \RuntimeException(
                'auth.pepper is empty. Run: php bin/wgl install'
            );
        }

        return $pepper;
    }

    private function ensureInstallRow(): void
    {
        $db = $this->db;

        if ($db === null) {
            return;
        }

        $row = $db->selectOne('SELECT id FROM install WHERE id = 1');

        if ($row !== null) {
            return;
        }

        $db->execute(
            'INSERT INTO install (id, cms, doc_root, app_root, created_at) VALUES (1, ?, ?, ?, ?)',
            [
                $this->adapter()->id(),
                (string) $this->config->get('site_doc_root', ''),
                $this->appRoot(),
                $this->clock->now(),
            ]
        );
    }
}
