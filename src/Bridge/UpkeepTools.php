<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\Preview;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Support\PhpVersion;

/**
 * Health, diagnostics, the site's own commands, and the daemon's work between requests.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait UpkeepTools
{
    /** Whether the site's commands run after the answer, between requests. */
    private bool $answerFirst = false;

    private bool $commandsDone = false;

    // ---------------------------------------------------------------- health --

    /** @return array<string, mixed> */
    private function health(): array
    {
        return [
            'ok' => true,
            'at' => $this->clock->iso(),
            'cms' => $this->adapter->id(),
            'claimed' => $this->claim->isClaimed(),
            'running_turns' => (int) ($this->db->selectOne(
                "SELECT COUNT(*) AS c FROM turns WHERE status IN ('queued', 'running')"
            )['c'] ?? 0),
            'schema' => \Webgentic\Local\Storage\Migrations::version($this->db),
        ];
    }

    /**
     * Clear the site's own cache now, with the commands a publish runs, leaving out Magento's
     * slow static deploy. The commands come from the adapter as argv arrays and run as the site's
     * user through the sudo rule the installer wrote; nothing typed in the browser reaches them.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function siteClearCache(array $payload): array
    {
        $commands = self::cacheCommands($this->adapter, $this->config->requireString('site_app_root'));
        $report = $this->runSiteCommands($commands);
        $ok = count(array_filter($report, static fn (array $r): bool => $r['ran'] && $r['exit'] === 0));
        $this->audit(
            'user:' . (int) ($payload['user_id'] ?? 0),
            'site.clear_cache',
            'site',
            count($report) . ' commands, ' . (in_array(true, array_column($report, 'waiting'), true) ? 'started' : $ok . ' succeeded'),
            (string) ($payload['ip'] ?? '')
        );

        return ['commands' => $report, 'cms' => $this->adapter->label()];
    }

    /**
     * The cache commands for an adapter: what a publish runs, without the static deploy.
     *
     * @return list<list<string>>
     */
    public static function cacheCommands(AdapterInterface $adapter, string $appRoot): array
    {
        $commands = [];

        foreach (Installer::siteCommands($adapter, $appRoot) as $argv) {
            if (!in_array('setup:static-content:deploy', $argv, true)) {
                $commands[] = $argv;
            }
        }

        return $commands;
    }

    /**
     * May Claude read or change a path? The same deny-list the agent and the stage use, asked
     * for one path inside the site, so a developer can see why a file is out of reach.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sitePathCheck(array $payload): array
    {
        $raw = trim(str_replace('\\', '/', (string) ($payload['path'] ?? '')));
        $relative = mb_strlen($raw) > 500 ? null : Stage::cleanRelative(ltrim($raw, '/'));

        if ($relative === null) {
            throw new UserFacingException('Type a path inside the website, such as wp-content/themes/my-theme/style.css.');
        }

        $appRoot = $this->config->requireString('site_app_root');
        $full = $appRoot . '/' . $relative;
        $deny = $this->denyList();
        $read = $deny->mayRead($full);
        $write = $deny->mayWrite($full);
        $reason = !$read->allowed ? $read->reason : (!$write->allowed ? $write->reason : '');
        $reason = str_replace([$appRoot . '/', $appRoot], ['', 'the site folder'], (string) $reason);

        return [
            'path' => $relative,
            'exists' => file_exists($full),
            'read' => $read->allowed,
            'write' => $read->allowed && $write->allowed,
            'reason' => $reason,
        ];
    }

    /**
     * Run the CMS adapter's after-apply commands, such as cache flushes; see SiteCommands. The
     * service answers first and runs them between requests; anything else waits for them.
     *
     * @param list<list<string>> $commands
     * @return list<array{command: string, ran: bool, exit: ?int, waiting?: bool}>
     */
    private function runSiteCommands(array $commands): array
    {
        return $this->answerFirst ? $this->siteCommands()->queue($commands) : $this->siteCommands()->run($commands);
    }

    private function siteCommands(): SiteCommands
    {
        return $this->siteCommands ??= new SiteCommands(
            $this->db,
            $this->logger,
            (string) $this->config->get('site_user', ''),
            $this->config->requireString('site_app_root')
        );
    }

    /**
     * For the service: answer a publish at once and leave the site's commands to work().
     *
     * @param SiteCommands|null $commands for tests
     */
    public function answerFirst(?SiteCommands $commands = null): void
    {
        $this->answerFirst = true;
        $this->siteCommands = $commands ?? $this->siteCommands;
    }

    /** What is left to do between requests. Never waits; true while there is some. */
    public function work(): bool
    {
        try {
            $busy = $this->siteCommands()->step();

            // The last of them is done, or the service has just started: what waited for them may go.
            if (!$busy && !$this->commandsDone) {
                $this->pumpProofs();
            }

            $this->commandsDone = !$busy;

            return $busy;
        } catch (\Throwable $e) {
            $this->logger->error('Running the site commands failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Delete expired sessions, login throttle records and CMS sign-in states, uploads that were
     * never sent, and attached files past their keeping time. Runs on a timer.
     */
    public function housekeeping(): void
    {
        // The timer calls this outside any request, so a failure here must not stop the daemon.
        try {
            $this->sessions->prune();
            $this->throttle->prune();
            $this->cms->pruneStates();
        } catch (\Throwable $e) {
            $this->logger->error('Clearing old sessions failed', ['error' => $e->getMessage()]);
        }

        try {
            $this->uploads()->pruneWaiting();
            $this->conversationFiles()->expire($this->config->getInt('attachments.keep_days', 30));
        } catch (\Throwable $e) {
            $this->logger->error('Clearing old attachments failed', ['error' => $e->getMessage()]);
        }

        try {
            (new Preview($this->previewRoot(), $this->stageFor(0), $this->adapter))->prune($this->clock->now());
        } catch (\Throwable $e) {
            $this->logger->error('Clearing old previews failed', ['error' => $e->getMessage()]);
        }

        try {
            $kept = array_map('strval', array_column($this->db->select("SELECT kept FROM change_media WHERE kept <> ''"), 'kept'));
            $this->keptPictures()->prune($kept, $this->clock->now());
        } catch (\Throwable $e) {
            $this->logger->error('Clearing old pictures failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Health checks the owner can read in the browser: the parts of `bin/wgl doctor` that the
     * daemon can answer about itself. Each says what was found and, if it is not right, what
     * to do. No server path, user name or secret is in any line.
     *
     * @return list<array{name: string, state: string, detail: string, fix: string}>
     */
    private function healthChecks(): array
    {
        $checks = [];
        $add = static function (string $name, string $state, string $detail, string $fix = '') use (&$checks): void {
            $checks[] = ['name' => $name, 'state' => $state, 'detail' => $detail, 'fix' => $fix];
        };

        $missing = array_values(array_filter(['pdo_sqlite', 'mbstring', 'json'], static fn (string $e): bool => !extension_loaded($e)));
        $add(
            'PHP',
            $missing !== [] ? 'fail' : (PhpVersion::warning() === null ? 'ok' : 'warn'),
            'PHP ' . PHP_VERSION . ($missing === [] ? '.' : ', missing ' . implode(', ', $missing) . '.'),
            $missing !== [] ? 'Install the missing PHP extensions and restart the service.' : (string) PhpVersion::warning()
        );

        $schema = \Webgentic\Local\Storage\Migrations::version($this->db);
        $latest = max(array_keys(\Webgentic\Local\Storage\Migrations::all()));
        $add(
            'Database',
            $schema >= $latest ? 'ok' : 'fail',
            'Version ' . $schema . ' of ' . $latest . '.',
            $schema >= $latest ? '' : 'Run php bin/wgl upgrade on the server.'
        );

        $claude = $this->claudeCheck();
        $add(
            'Claude Code',
            ($claude['binary'] ?? null) === null ? 'fail' : 'ok',
            ($claude['binary'] ?? null) === null
                ? 'Not found on the server.'
                : 'Installed' . ((string) ($claude['version'] ?? '') !== '' ? ', version ' . (string) $claude['version'] : '') . '.',
            ($claude['binary'] ?? null) === null ? 'Install Claude Code on the server, then run php bin/wgl doctor.' : ''
        );
        $add(
            'AI sign-in',
            !empty($claude['signed_in']) ? 'ok' : 'warn',
            !empty($claude['signed_in']) ? 'Signed in.' : 'Not signed in, so requests cannot run.',
            !empty($claude['signed_in']) ? '' : 'Open Settings from the Menu and sign in there: the AI connection comes first.'
        );

        $appRoot = $this->config->requireString('site_app_root');
        $paths = $this->adapter->contentPaths();
        $present = array_values(array_filter(
            $paths,
            static fn (string $p): bool => file_exists($appRoot . '/' . trim($p, '/'))
        ));
        $add(
            'Website folders',
            is_readable($appRoot) && ($paths === [] || $present !== []) ? 'ok' : 'fail',
            $this->adapter->label() . ': ' . count($present) . ' of ' . count($paths) . ' editable folders found.',
            $present === [] && $paths !== [] ? 'Check site_app_root in config.php, then run php bin/wgl doctor.' : ''
        );

        try {
            // Only the editable folders are committed: everything else on the site would read as new.
            // Those that are gone are asked about too: a deleted folder is an edit.
            $dirty = count($this->git->dirtyPaths(array_map(static fn (string $p): string => trim($p, '/'), $paths)));
            $add(
                'Change history',
                $dirty === 0 ? 'ok' : 'warn',
                $dirty === 0
                    ? 'Every file matches the last recorded version.'
                    : $dirty . ' ' . ($dirty === 1 ? 'file was' : 'files were') . ' edited outside Webgentic since the last change.',
                $dirty === 0 ? '' : 'Nothing to do: Undo and Restore leave those files alone, so the edits are never overwritten.'
            );
        } catch (\Throwable) {
            $add('Change history', 'fail', 'The history could not be read.', 'Run php bin/wgl doctor on the server.');
        }

        $free = @disk_free_space($this->stageRoot());
        $writable = is_dir($this->stageRoot()) && is_writable($this->stageRoot());
        $low = $free !== false && $free <= 200 * 1048576;
        $add(
            'Working copies',
            $writable && !$low ? 'ok' : ($writable ? 'warn' : 'fail'),
            ($writable ? 'Writable' : 'Not writable') . ($free === false ? '.' : ', ' . number_format($free / 1073741824, 1) . ' GB free.'),
            $writable ? ($low ? 'Free some disk space on the server.' : '') : 'Run php bin/wgl doctor on the server.'
        );

        $commands = $this->adapter->afterApply([]);
        $siteUser = (string) $this->config->get('site_user', '');

        if ($commands === []) {
            $add('Cache commands', 'ok', 'This kind of site has no cache command.');
        } elseif ($siteUser === '' || DIRECTORY_SEPARATOR === '\\') {
            $add(
                'Cache commands',
                'warn',
                'Not set up, so the cache is not cleared after a publish.',
                'Set site_user in config.php and add the sudo rule the installer prints.'
            );
        } else {
            $status = (string) @file_get_contents('/proc/self/status');
            $blocked = preg_match('/^NoNewPrivs:\s*1/m', $status) === 1;
            $add(
                'Cache commands',
                $blocked ? 'fail' : 'ok',
                $blocked ? 'The service may not use sudo, so the cache is never cleared.' : 'Run as the website user after each publish.',
                $blocked ? 'Re-run the installer, or add NoNewPrivileges=no as in the upgrade notes.' : ''
            );
        }

        $running = (int) ($this->db->selectOne("SELECT COUNT(*) AS c FROM turns WHERE status IN ('queued', 'running')")['c'] ?? 0);
        $add('Requests running', 'ok', $running === 0 ? 'None right now.' : $running . ' right now.');

        return $checks;
    }

    /** @return array<string, mixed> */
    private function siteHealth(): array
    {
        return ['checks' => $this->healthChecks()];
    }

    /**
     * A support file the owner can download and send to whoever helps them. It is built from a
     * fixed list of facts (versions, counts, check results, how settings are set), never by
     * collecting data and then removing secrets: there is no prompt, reply, file content,
     * email address, path, token or setting value in it except the model's name.
     *
     * @return array<string, mixed>
     */
    private function siteDiagnostics(): array
    {
        $count = fn (string $sql): int => (int) ($this->db->selectOne($sql)['c'] ?? 0);
        $byStatus = function (string $table): array {
            $out = [];

            foreach ($this->db->select('SELECT status, COUNT(*) AS c FROM ' . $table . ' GROUP BY status ORDER BY status') as $row) {
                $out[(string) $row['status']] = (int) $row['c'];
            }

            return $out;
        };

        // Why requests failed, as counts. The reasons are sentences this code writes; they are
        // matched against that list, and anything else is counted as "other".
        $known = [
            'The claude command could not be started' => 'claude could not be started',
            'passed its' => 'took too long',
            'reached its limit' => 'subscription limit',
            'resume_failed' => 'conversation could not be resumed',
            'claude exited with code' => 'claude stopped with an error',
            'Stopped' => 'stopped by the person',
        ];
        $failures = [];

        foreach (
            $this->db->select(
                "SELECT failure_reason FROM turns WHERE status IN ('failed', 'interrupted', 'limit_reached')
             AND failure_reason IS NOT NULL ORDER BY id DESC LIMIT 200"
            ) as $row
        ) {
            $kind = 'other';

            foreach ($known as $needle => $label) {
                if (str_contains((string) $row['failure_reason'], $needle)) {
                    $kind = $label;
                    break;
                }
            }

            $failures[$kind] = ($failures[$kind] ?? 0) + 1;
        }

        $model = $this->setting('model');

        $report = [
            'generated_at' => gmdate('c', $this->clock->now()),
            'webgentic_local' => \Webgentic\Local\App::VERSION,
            'php' => PHP_VERSION,
            'os' => PHP_OS_FAMILY,
            'site_kind' => $this->adapter->id(),
            'schema' => \Webgentic\Local\Storage\Migrations::version($this->db),
            'checks' => array_map(
                static fn (array $c): array => ['name' => $c['name'], 'state' => $c['state'], 'detail' => $c['detail']],
                $this->healthChecks()
            ),
            'counts' => [
                'people' => $count('SELECT COUNT(*) AS c FROM users'),
                'conversations' => $count('SELECT COUNT(*) AS c FROM conversations'),
                'requests' => $byStatus('turns'),
                'changes' => $byStatus('changes'),
            ],
            'recent_failures' => $failures,
            'settings' => [
                'model' => array_key_exists($model, self::MODELS) ? ($model === '' ? 'default' : $model) : 'unknown',
                'notes_for_claude' => $this->setting('notes') !== '' ? 'set' : 'not set',
                'site_user' => (string) $this->config->get('site_user', '') !== '' ? 'set' : 'not set',
                'extra_drawer_origins' => count((array) $this->config->get('dock.extra_origins', [])),
                'attachment_keep_days' => $this->config->getInt('attachments.keep_days', 30),
            ],
        ];

        return [
            'name' => 'webgentic-diagnostics-' . gmdate('Ymd-His', $this->clock->now()) . '.json',
            'report' => $report,
        ];
    }
}
