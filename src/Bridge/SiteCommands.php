<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Support\Logger;

/**
 * The commands a site needs after its files change, such as clearing its cache.
 *
 * They run as the website's own Unix user, never as the daemon's: they run the site's PHP, and
 * the daemon's user holds the Claude credential. They run only if the owner set site_user and
 * gave the daemon a sudo rule for it (the installer writes one). Otherwise they are returned for
 * the owner to run, and the interface shows them.
 *
 * run() waits for them. queue() writes them down and answers at once: the service calls step()
 * between requests, so nobody waits for a slow cache. The list is kept in the database, and a
 * command leaves it when it has finished, so one that a restart cut short runs again.
 */
final class SiteCommands
{
    private const SETTING = 'site_commands';

    /** @var resource|null The command that is running. */
    private $process = null;
    /** @var list<resource> Commands that took too long and could not be stopped yet. */
    private array $left = [];
    private int $deadline = 0;

    /** @var array{waiting: list<list<string>>, failed: list<string>}|null */
    private ?array $list = null;

    /**
     * @param \Closure(list<string>): list<string>|null $as For tests: how a command is started, in place of sudo.
     * @param int $seconds How long one may take.
     */
    public function __construct(
        private Database $db,
        private Logger $logger,
        private string $siteUser,
        private string $appRoot,
        private ?\Closure $as = null,
        private int $seconds = 300
    ) {
    }

    /**
     * Run them now and wait.
     *
     * @param list<list<string>> $commands
     * @return list<array{command: string, ran: bool, exit: ?int}>
     */
    public function run(array $commands): array
    {
        $report = [];

        foreach ($this->resolved($commands) as $argv) {
            $exit = null;

            if ($this->canRun() && $this->start($argv)) {
                while (($exit = $this->ended()) === false) {
                    usleep(200000);
                }
            }

            $report[] = ['command' => self::line($argv), 'ran' => $this->canRun(), 'exit' => $exit];
        }

        return $report;
    }

    /**
     * Write them down for step(). One that already waits is not written twice; one that is
     * running is, because files may have changed since it started. How one went before is no
     * news any more once it is asked for again.
     *
     * @param list<list<string>> $commands
     * @return list<array{command: string, ran: bool, exit: ?int, waiting: bool}>
     */
    public function queue(array $commands): array
    {
        $report = [];
        $list = $this->list();

        // Nothing is waiting or running, so earlier failures are forgotten.
        if ($list['waiting'] === []) {
            $list['failed'] = [];
        }

        foreach ($this->resolved($commands) as $argv) {
            if ($this->canRun() && !in_array($argv, array_slice($list['waiting'], $this->process === null ? 0 : 1), true)) {
                $list['waiting'][] = $argv;
            }

            $list['failed'] = array_values(array_diff($list['failed'], [self::line($argv)]));
            $report[] = ['command' => self::line($argv), 'ran' => false, 'exit' => null, 'waiting' => $this->canRun()];
        }

        $this->keep($list);

        return $report;
    }

    /** Look at the command that runs, or start the next one. Never waits. True while there is work. */
    public function step(): bool
    {
        $list = $this->list();
        // One that was given up is let go of once it has ended.
        $this->left = array_values(array_filter($this->left, static fn ($one): bool => proc_get_status($one)['running']));

        if ($list['waiting'] === []) {
            return false;
        }

        if ($this->process === null) {
            if ($this->canRun() && $this->start($list['waiting'][0])) {
                return true;
            }

            $exit = null;
        } else {
            $exit = $this->ended();

            if ($exit === false) {
                return true;
            }
        }

        $argv = array_shift($list['waiting']);
        $list['failed'] = array_values(array_diff($list['failed'], [self::line($argv)]));

        if ($exit !== 0) {
            $list['failed'][] = self::line($argv);
            $this->logger->warn('A site command failed', ['command' => self::line($argv), 'exit' => $exit]);
        }

        $this->keep($list);

        return $list['waiting'] !== [];
    }

    /** @return array{busy: bool, failed: list<string>} */
    public function state(): array
    {
        $list = $this->list();

        return ['busy' => $list['waiting'] !== [], 'failed' => $list['failed']];
    }

    private function canRun(): bool
    {
        return $this->as !== null
            || (DIRECTORY_SEPARATOR !== '\\' && preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $this->siteUser) === 1);
    }

    /**
     * The sudo rule names absolute paths, so each command is resolved to one.
     *
     * @param list<list<string>> $commands
     * @return list<list<string>>
     */
    private function resolved(array $commands): array
    {
        return array_map(function (array $argv): array {
            $argv = array_values(array_map('strval', $argv));
            // One that is not on this server keeps its name, so that it can be read out.
            $argv[0] = Installer::absoluteCommand($argv[0], $this->appRoot) ?: $argv[0];

            return $argv;
        }, $commands);
    }

    /** @param list<string> $argv */
    private static function line(array $argv): string
    {
        // As a person would type it: in quotes only where it needs them.
        return implode(' ', array_map(static fn (string $one): string => preg_match('~^[\w./:=@,+-]+$~D', $one) === 1 ? $one : escapeshellarg($one), $argv));
    }

    /** @param list<string> $argv */
    private function start(array $argv): bool
    {
        $windows = DIRECTORY_SEPARATOR === '\\';
        $null = $windows ? 'NUL' : '/dev/null';
        $process = @proc_open(
            $this->as === null ? ['sudo', '-n', '-u', $this->siteUser, '--', ...$argv] : ($this->as)($argv),
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $this->appRoot,
            $windows ? null : ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C.UTF-8']
        );

        if (!is_resource($process)) {
            return false;
        }

        $this->process = $process;
        $this->deadline = time() + $this->seconds;

        return true;
    }

    /** False while it runs; then how it ended, null when it took too long and was stopped. */
    private function ended(): int|false|null
    {
        $status = proc_get_status($this->process);

        if ($status['running'] && time() <= $this->deadline) {
            return false;
        }

        if ($status['running']) {
            // It runs as another user, whom this one may not be allowed to stop, and closing it
            // would wait for it: so it is asked to stop and left to itself.
            @proc_terminate($this->process, 9);
            $this->left[] = $this->process;
        } else {
            proc_close($this->process);
        }

        $this->process = null;

        return $status['running'] ? null : (int) $status['exitcode'];
    }

    /** @return array{waiting: list<list<string>>, failed: list<string>} */
    private function list(): array
    {
        if ($this->list === null) {
            $row = $this->db->selectOne('SELECT value FROM settings WHERE name = ?', [self::SETTING]);
            $kept = json_decode((string) ($row['value'] ?? ''), true);
            $this->list = ['waiting' => [], 'failed' => []];

            foreach (is_array($kept['waiting'] ?? null) ? $kept['waiting'] : [] as $argv) {
                if (is_array($argv) && $argv !== [] && array_filter($argv, 'is_string') === $argv) {
                    $this->list['waiting'][] = array_values($argv);
                }
            }

            $this->list['failed'] = array_values(array_filter(is_array($kept['failed'] ?? null) ? $kept['failed'] : [], 'is_string'));
        }

        return $this->list;
    }

    /** @param array{waiting: list<list<string>>, failed: list<string>} $list */
    private function keep(array $list): void
    {
        if ($list === $this->list) {
            return;
        }

        $this->db->execute(
            'INSERT INTO settings (name, value, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(name) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            [self::SETTING, (string) json_encode($list, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), time()]
        );
        // Not before it is written down: what is done here is what a restart would do.
        $this->list = $list;
    }
}
