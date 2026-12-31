<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Seo\AskFirst;
use Webgentic\Local\Vcs\PullHost;
use Webgentic\Local\Vcs\RemoteRepo;

/**
 * A waiting change as a pull request in the project's own repository, for a team whose site is
 * deployed from one: the change becomes a branch and a pull request, the project's own checks
 * run on it, and their results show beside the review and on the command line.
 *
 * The repository is connected on the server with `wgl pr:connect`, by the operator. Its access
 * token stays in a file only the agent user can read: the web tier never sees it and no verb
 * returns it. A press in the drawer starts `wgl pr` in a process of its own, so a slow host
 * never holds up the service, and the drawer asks how far it is.
 *
 * Nothing here touches the website. Merging stays with the team, on its host.
 *
 * Part of Handler.
 */
trait PullTools
{
    /** After this long a process that said nothing has died. */
    private static int $pullPatience = 300;

    private ?\Closure $pullTransport = null;

    /** For tests: answers in place of the repository's host. See PullHost. */
    public function usePullTransport(?\Closure $transport): void
    {
        $this->pullTransport = $transport;
    }

    /**
     * The drawer's three requests: open (or update) the pull request, ask the host how it is
     * doing, or read what is known.
     *
     * @param array<string, mixed> $payload change_id, do: open|check|look
     * @return array<string, mixed>
     */
    private function changePull(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];
        $do = (string) ($payload['do'] ?? '');

        if ($do === 'open' || $do === 'check') {
            if ($this->pullRepo() === null) {
                throw new UserFacingException('No repository is connected. On the server: wgl pr:connect <the repository\'s address>.');
            }

            if ($do === 'open' && $change['status'] !== 'proposed') {
                throw new UserFacingException('That change has already been ' . $change['status'] . '.');
            }

            $row = $this->pullRow($changeId);

            // A second press while the first is at work changes nothing.
            if ($row === null || (int) $row['busy_since'] < $this->clock->now() - self::$pullPatience) {
                if ($do === 'check' && ($row === null || (int) $row['number'] === 0)) {
                    throw new UserFacingException('This change has no pull request yet.');
                }

                $this->pullStarts($changeId);
                $user = $this->users->findById((int) ($payload['user_id'] ?? 0));

                if ($do === 'open') {
                    $this->audit($user === null ? 'unknown' : (string) $user['email'], 'change.pull', (string) $changeId, $this->pullRepo()['web'], (string) ($payload['ip'] ?? ''));
                }

                $this->startPullWorker($changeId, $do);
            }
        }

        return ['pull_request' => $this->pullState($changeId)];
    }

    private function startPullWorker(int $changeId, string $do): void
    {
        $argv = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl', 'pr', (string) $changeId, '--config', (string) $this->config->get('config_path', ''), '--worker', $do];
        $cwd = dirname(__DIR__, 2);

        if (!(DIRECTORY_SEPARATOR === '\\' ? self::launchDetachedWindows($argv, $cwd) : self::launchDetachedPosix($argv, $cwd))) {
            $this->pullEnds($changeId, 'The pull request could not be started. The server log has the detail.');
        }
    }

    /**
     * Open or update a change's pull request, or ask the host about it, and keep the answer.
     * Called by `wgl pr`, on the command line or in the process the drawer started.
     *
     * @return array<string, mixed> pullState()
     */
    public function runPull(int $changeId, string $do): array
    {
        $change = $this->db->selectOne('SELECT * FROM changes WHERE id = ?', [$changeId]);

        if ($change === null) {
            throw new UserFacingException('There is no change #' . $changeId . '.');
        }

        $repo = $this->pullRepo();

        if ($repo === null) {
            throw new UserFacingException('No repository is connected. Connect one with: wgl pr:connect <the repository\'s address>');
        }

        if ($do === 'open' && $change['status'] !== 'proposed') {
            throw new UserFacingException('Change #' . $changeId . ' has already been ' . $change['status'] . '.');
        }

        $this->pullStarts($changeId);

        try {
            if ($do === 'open') {
                $this->makePull($change, $repo);
            }

            $this->lookAtPull($changeId);
            $this->pullEnds($changeId, '');
        } catch (RuntimeException $e) {
            $this->logger->info('A pull request was not done', ['change' => $changeId, 'do' => $do, 'error' => $e->getMessage()]);
            $this->pullEnds($changeId, $e->getMessage());

            throw new UserFacingException($e->getMessage());
        } catch (\Throwable $e) {
            $this->pullEnds($changeId, 'Something went wrong. The server log has the detail.');

            throw $e;
        }

        return (array) $this->pullState($changeId);
    }

    /** @param array<string, mixed> $change @param array<string, mixed> $repo */
    private function makePull(array $change, array $repo): void
    {
        $changeId = (int) $change['id'];
        // Its files hold the earlier draft's words too, so it is no more ready than that one.
        $this->refuseAboveWaiting($changeId);
        $stage = $this->stageFor($changeId);
        $diffs = $this->diffsFor($changeId, $stage);
        $files = self::fileDiffs($diffs);

        if ($files === []) {
            throw new UserFacingException('This change is only words in the site\'s pages. They live in the website\'s database, not in the repository, so there is nothing to put in a pull request.');
        }

        // What leaves for another machine is scanned like what goes live.
        if ($this->secretScanner()->scanDiffs($diffs) !== []) {
            throw new UserFacingException('This change contains something that looks like a credential, so it was not sent.');
        }

        $failures = SyntaxCheck::failures($this->codeChecks($stage, $files));

        if ($failures !== []) {
            throw new UserFacingException('This change does not pass its checks here yet, so it was not sent. ' . implode(' ', array_slice($failures, 0, 3)));
        }

        // Merged there, it goes live: a draft that waits for a fact is not sent either.
        $stops = $this->seoStops($changeId, $files, $stage);
        $unfinished = SyntaxCheck::failures($stops);

        if ($unfinished !== []) {
            throw new UserFacingException('The draft is not finished, so it was not sent. ' . implode(' ', array_slice($unfinished, 0, 3)));
        }

        $row = $this->pullRow($changeId);
        $branch = (string) ($row['branch'] ?? '');
        $title = trim((string) ($change['title'] ?? '')) !== '' ? trim((string) $change['title']) : 'Change ' . $changeId;

        if ($branch === '') {
            $words = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
            $branch = rtrim(RemoteRepo::BRANCHES . $changeId . '-' . substr($words, 0, 40), '-');
        }

        $remote = $this->remoteRepo($repo);
        $base = $remote->fetch((string) $repo['base']) ?? throw new UserFacingException('The repository has no branch called ' . $repo['base'] . '.');
        $now = $this->pullFiles($remote, $base, $stage, $files, $repo);

        if ($now === []) {
            throw new UserFacingException('The repository already has this change.');
        }

        // Pressed again after the change was edited: the same branch gets one more commit, and
        // a file no longer in the change goes back to how the repository has it.
        $head = $branch === (string) ($row['branch'] ?? '') ? $remote->fetch($branch) : null;

        if ($head !== null && $head !== (string) ($row['pushed'] ?? '')) {
            throw new UserFacingException('Somebody else added to this change\'s branch in the repository, so it was left as it is. Carry on there, or reject this change here.');
        }

        $commit = [];

        foreach (json_decode((string) ($row['paths'] ?? '[]'), true) ?: [] as $path) {
            $commit[(string) $path] = $remote->file($base, (string) $path);
        }

        // Not array_merge(): a file called 123 is a number to PHP, and would be numbered anew.
        $commit = array_replace($commit, $now);

        if ($head !== null) {
            $commit = array_filter($commit, static fn (?array $file, string $path): bool => $remote->file($head, $path) !== $file, ARRAY_FILTER_USE_BOTH);
        }

        $asker = $this->db->selectOne('SELECT u.display_name, u.email FROM conversations v JOIN users u ON u.id = v.user_id WHERE v.id = ?', [(int) $change['conversation_id']]) ?? [];
        $summary = trim((string) $change['summary']);
        $recorded = $this->recordedLine($change['turn_id'] ?? null);
        // Whoever merges it there is asked nothing by this product, so they are told: what it is about, and
        // none of the site's own words, which may be from a page that is not in the repository.
        $asks = AskFirst::outside($stops);

        if ($head === null || $commit !== []) {
            $name = trim((string) ($asker['display_name'] ?? '')) !== '' ? (string) $asker['display_name'] : 'Webgentic Local';
            $head = $remote->commitOn($head ?? $base, $branch, $commit, rtrim($title . "\n\n" . $recorded . ($summary !== '' && $summary !== $title ? wordwrap($summary, 72) : '')), $name, 'webgentic-local@localhost');
            $remote->push($branch);
        }

        // Kept before the host is asked anything: whatever comes next, earlier checks were for
        // an earlier version, and another try carries on from this commit.
        $this->db->execute(
            'UPDATE change_pulls SET branch = ?, paths = ?, pushed = ?, sha = \'\', checks = \'[]\', checked_at = 0 WHERE change_id = ?',
            [$branch, json_encode(array_map('strval', array_keys($now)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $head, $changeId]
        );

        $left = count($diffs) - count($files);
        $link = $this->interfaceUrl() === '' ? '' : $this->interfaceUrl() . '/#change=' . $changeId;
        $pull = $this->pullHost($repo)->open(
            $branch,
            (string) $repo['base'],
            $title,
            $recorded . ($summary !== '' ? $summary . "\n\n" : '')
            . ($asks === [] ? '' : 'Think twice about: ' . implode(' ', $asks) . "\n\n")
            . ($left > 0 ? 'The change also edits ' . $left . ' part' . ($left === 1 ? '' : 's') . ' of the site\'s pages. Those live in the website\'s database and are not in this pull request.' . "\n\n" : '')
            . 'Made in Webgentic Local as change ' . $changeId . ($link !== '' ? ': ' . $link : '.')
        );
        $this->db->execute(
            'UPDATE change_pulls SET number = ?, url = ?, fingerprint = ?, state = \'open\' WHERE change_id = ?',
            [$pull['number'], $pull['url'], (string) $change['diff_fingerprint'], $changeId]
        );
    }

    /**
     * Each file of a change as the repository is to have it. The repository may have moved on
     * from what the live site has: then the change is put into the repository's version, and
     * when both changed the same lines nothing is sent.
     *
     * @param list<FileDiff>       $diffs
     * @param array<string, mixed> $repo
     * @return array<string, array{mode: string, bytes: string}|null>
     */
    private function pullFiles(RemoteRepo $remote, string $base, \Webgentic\Local\Change\Stage $stage, array $diffs, array $repo): array
    {
        $out = [];
        $unlike = [];

        foreach ($diffs as $diff) {
            $path = self::inRepo($diff->path, $repo);

            if ($path === null) {
                throw new UserFacingException($diff->path . ' is outside the part of the site that the repository holds (' . $repo['site_folder'] . '), so there is no pull request.');
            }

            if (self::startsWork($path)) {
                throw new UserFacingException($diff->path . ' decides what the repository runs by itself, so it is not sent from here.');
            }

            $theirs = $remote->file($base, $path);
            $before = $diff->operation === FileDiff::ADD ? null : $stage->readLive($diff->path);
            $after = $diff->operation === FileDiff::DELETE ? null : $stage->readStaged($diff->path);

            // A repository that keeps plain line endings and a site that does not, or the other way round.
            if ($theirs !== null && !str_contains($theirs['bytes'], "\r\n") && $before !== null && str_contains($before, "\r\n") && !$diff->isBinary) {
                $before = str_replace("\r\n", "\n", $before);
                $after = $after === null ? null : str_replace("\r\n", "\n", $after);
            } elseif ($theirs !== null && str_contains($theirs['bytes'], "\r\n") && $before !== null && !str_contains($before, "\r\n") && !$diff->isBinary) {
                $before = str_replace("\n", "\r\n", $before);
                $after = $after === null ? null : (string) preg_replace('/(?<!\r)\n/', "\r\n", $after);
            }

            if (($theirs['bytes'] ?? null) === $after) {
                continue;
            }

            if (($theirs['bytes'] ?? null) !== $before) {
                $after = $theirs === null || $before === null || $after === null ? null : $remote->combine($theirs['bytes'], $before, $after);

                if ($after === null) {
                    $unlike[] = $diff->path;

                    continue;
                }
            }

            $out[$path] = $after === null ? null : ['mode' => $theirs['mode'] ?? '100644', 'bytes' => $after];
        }

        if ($unlike !== []) {
            throw new UserFacingException('The repository has a different version of ' . implode(', ', array_slice($unlike, 0, 5))
                . ' than the live site, and it does not go together with this change. Nothing was sent. Bring the two in line first.');
        }

        return $out;
    }

    /** Whether a file says what the repository's host runs by itself: it could read the project's secrets there. */
    private static function startsWork(string $path): bool
    {
        return preg_match('#^(?:\.(?:github|gitea|forgejo|circleci|woodpecker)/|\.(?:gitlab-ci|travis|drone|woodpecker)\.ya?ml$|(?:azure-pipelines|bitbucket-pipelines)\.ya?ml$|Jenkinsfile$)#i', $path) === 1;
    }

    /** Where a file of the site is in the repository, or null when the repository does not hold it. */
    private static function inRepo(string $path, array $repo): ?string
    {
        $site = trim((string) ($repo['site_folder'] ?? ''), '/');

        if ($site !== '') {
            if (!str_starts_with($path, $site . '/')) {
                return null;
            }

            $path = substr($path, strlen($site) + 1);
        }

        $folder = trim((string) ($repo['repo_folder'] ?? ''), '/');

        return $folder === '' ? $path : $folder . '/' . $path;
    }

    private function lookAtPull(int $changeId): void
    {
        $row = $this->pullRow($changeId);

        if ($row === null || (int) $row['number'] === 0) {
            throw new UserFacingException('Change #' . $changeId . ' has no pull request yet.');
        }

        $pull = $this->pullHost((array) $this->pullRepo())->look((int) $row['number']);
        // Checks of any other commit say nothing about this change.
        $checks = $pull['sha'] !== '' && $pull['sha'] === (string) $row['pushed'] ? $pull['checks'] : [];
        $this->db->execute(
            'UPDATE change_pulls SET state = ?, sha = ?, checks = ?, checked_at = ? WHERE change_id = ?',
            [$pull['state'], $pull['sha'], json_encode($checks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $this->clock->now(), $changeId]
        );
    }

    private function pullEnds(int $changeId, string $error): void
    {
        $this->db->execute('UPDATE change_pulls SET busy_since = 0, error = ? WHERE change_id = ?', [$error, $changeId]);
    }

    /** Say that work on it has begun. What was kept about another repository goes: it says nothing about this one. */
    private function pullStarts(int $changeId): void
    {
        $repo = (string) ($this->pullRepo()['git'] ?? '');
        $this->db->execute('DELETE FROM change_pulls WHERE change_id = ? AND repo <> ?', [$changeId, $repo]);
        $this->db->execute(
            'INSERT INTO change_pulls (change_id, repo, busy_since, error) VALUES (?, ?, ?, \'\')
             ON CONFLICT(change_id) DO UPDATE SET busy_since = excluded.busy_since, error = \'\'',
            [$changeId, $repo, $this->clock->now()]
        );
    }

    /** @return array<string, mixed>|null What is known in the repository that is connected now. */
    private function pullRow(int $changeId): ?array
    {
        return $this->db->selectOne('SELECT * FROM change_pulls WHERE change_id = ? AND repo = ?', [$changeId, (string) ($this->pullRepo()['git'] ?? '')]);
    }

    /**
     * What the drawer and the command line show. Null when no repository is connected.
     *
     * @return array<string, mixed>|null
     */
    public function pullState(int $changeId): ?array
    {
        $repo = $this->pullRepo();

        if ($repo === null) {
            return null;
        }

        $row = $this->pullRow($changeId) ?? [];
        $checks = json_decode((string) ($row['checks'] ?? '[]'), true) ?: [];
        $change = $this->db->selectOne('SELECT diff_fingerprint, status FROM changes WHERE id = ?', [$changeId]);
        $busy = (int) ($row['busy_since'] ?? 0);

        return [
            'repo' => (string) $repo['repo'],
            'busy' => $busy > 0 && $busy >= $this->clock->now() - self::$pullPatience,
            'error' => (string) ($row['error'] ?? '') !== '' ? (string) $row['error']
                : ($busy > 0 && $busy < $this->clock->now() - self::$pullPatience ? 'It did not finish. Try again.' : ''),
            'number' => (int) ($row['number'] ?? 0),
            'url' => (string) ($row['url'] ?? ''),
            'branch' => (string) ($row['branch'] ?? ''),
            'state' => (string) ($row['state'] ?? ''),
            'checks' => $checks,
            'result' => self::pullResult($checks),
            'checked_at' => (int) ($row['checked_at'] ?? 0),
            // The change was edited after the pull request was made.
            'behind' => (int) ($row['number'] ?? 0) > 0 && ($change['status'] ?? '') === 'proposed' && (string) ($row['fingerprint'] ?? '') !== (string) ($change['diff_fingerprint'] ?? ''),
            // The branch is at a commit Webgentic did not send.
            'moved' => (string) ($row['sha'] ?? '') !== '' && $row['sha'] !== $row['pushed'],
            'needed' => ($repo['require_checks'] ?? false) === true,
        ];
    }

    /** @param list<array{state: string}> $checks @return string none, failed, running or passed */
    private static function pullResult(array $checks): string
    {
        $states = array_column($checks, 'state');

        return match (true) {
            $states === [] => 'none',
            in_array(PullHost::FAILED, $states, true) => PullHost::FAILED,
            in_array(PullHost::RUNNING, $states, true) => PullHost::RUNNING,
            default => PullHost::PASSED,
        };
    }

    /**
     * For a team that connected with --require-checks: Publish waits for the pull request's
     * checks, on exactly this version of the change.
     */
    private function refuseWithoutChecks(int $changeId): void
    {
        $pull = $this->pullState($changeId);

        if ($pull === null || !$pull['needed']) {
            return;
        }

        // Words in the site's pages are in no repository, so there is nothing to check there.
        if (self::fileDiffs($this->diffsFor($changeId, $this->stageFor($changeId))) === []) {
            return;
        }

        $why = match (true) {
            $pull['number'] === 0 => 'open its pull request first',
            $pull['behind'] => 'it was edited after its pull request was made, so update the pull request first',
            $pull['moved'] => 'somebody else added to its pull request, so those checks are not of this change',
            $pull['result'] === PullHost::FAILED => 'a check on its pull request failed',
            $pull['result'] !== PullHost::PASSED => 'the checks on its pull request have not finished',
            default => '',
        };

        if ($why !== '') {
            throw new UserFacingException('Not published: this site only publishes a change when the repository\'s checks pass, and ' . $why . '.');
        }
    }

    // -------------------------------------------------------------- connect --

    private function pullTokenFile(): string
    {
        return rtrim($this->config->requireString('data_dir'), '/\\') . '/pull-token';
    }

    /** @return array<string, mixed>|null web, api, git, repo, base, repo_folder, site_folder, require_checks */
    public function pullRepo(): ?array
    {
        $repo = json_decode($this->setting('pull_repo'), true);

        return is_array($repo) && isset($repo['web'], $repo['api'], $repo['git'], $repo['repo'], $repo['base']) ? $repo : null;
    }

    /**
     * The token, only for the repository it was given for: the file names it, so neither a process
     * that still has the last connection nor a half made one can send it anywhere else. Without a
     * repository it is only for looking for it in what a change holds.
     */
    private function pullToken(?array $repo = null): string
    {
        $kept = json_decode((string) @file_get_contents($this->pullTokenFile()), true);

        return is_array($kept) && ($repo === null || [$kept['git'] ?? null, $kept['api'] ?? null] === [$repo['git'], $repo['api']]) ? (string) ($kept['token'] ?? '') : '';
    }

    /** @param array<string, mixed> $repo */
    private function remoteRepo(array $repo, ?string $token = null): RemoteRepo
    {
        return new RemoteRepo((string) $repo['git'], $token ?? $this->pullToken($repo));
    }

    /** @param array<string, mixed> $repo */
    private function pullHost(array $repo, ?string $token = null): PullHost
    {
        return new PullHost((string) $repo['api'], (string) $repo['repo'], $token ?? $this->pullToken($repo), $this->pullTransport);
    }

    /**
     * Connect the project's repository. Only from the command line.
     *
     * @param array<string, string> $options base, api, repo-folder, site-folder, require-checks
     * @return array<string, mixed> the connection, with how many of the site's files are in the repository
     */
    public function connectRepo(string $address, string $token, array $options): array
    {
        if ($token === '' || preg_match('/[\s\p{C}]/u', $token) === 1) {
            throw new UserFacingException('An access token is one line without spaces.');
        }

        try {
            $repo = PullHost::parse($address);

            if (isset($options['api']) && preg_match('#^(?:https://[^/@\s]+|http://(?:localhost|127\.0\.0\.1)(?::\d+)?)(?:/[^@\s]*)?$#Di', $options['api']) !== 1) {
                throw new UserFacingException('The address for --api starts with https://. The access token goes to it.');
            }

            $repo['api'] = isset($options['api']) ? rtrim($options['api'], '/') : PullHost::apiFor($repo['host'], $this->pullTransport);
            $repo['base'] = $options['base'] ?? $this->pullHost($repo, $token)->defaultBranch();

            return $this->keepRepo($repo, $token, $options);
        } catch (UserFacingException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new UserFacingException($e->getMessage());
        }
    }

    /**
     * Read the repository once, find the part of the site it holds, and keep the connection.
     *
     * @param array<string, mixed>  $repo
     * @param array<string, string> $options
     * @return array<string, mixed>
     */
    private function keepRepo(array $repo, string $token, array $options): array
    {
        $remote = $this->remoteRepo($repo, $token);
        $commit = $remote->fetch((string) $repo['base']) ?? throw new UserFacingException('The repository has no branch called ' . $repo['base'] . '.');
        $files = $remote->files($commit);
        $root = rtrim($this->config->requireString('site_app_root'), '/\\');
        $best = ['matches' => 0, 'repo_folder' => '', 'site_folder' => ''];

        foreach ($this->pullFolders($files, $root, $options) as [$repoFolder, $siteFolder]) {
            $matches = 0;

            foreach ($files as $file) {
                if ($repoFolder === '' || str_starts_with($file, $repoFolder . '/')) {
                    $matches += is_file($root . '/' . ($siteFolder === '' ? '' : $siteFolder . '/') . ($repoFolder === '' ? $file : substr($file, strlen($repoFolder) + 1))) ? 1 : 0;
                }
            }

            if ($matches > $best['matches']) {
                $best = ['matches' => $matches, 'repo_folder' => $repoFolder, 'site_folder' => $siteFolder];
            }
        }

        if ($best['matches'] === 0) {
            throw new UserFacingException('None of the ' . count($files) . ' files on ' . $repo['base'] . ' is on this site. Say which folders match, for example: --repo-folder web --site-folder wp-content/themes/acme');
        }

        $repo = array_merge($repo, $best, ['files' => count($files), 'require_checks' => ($options['require-checks'] ?? '') === '1']);
        $file = $this->pullTokenFile();
        $new = $file . '.' . bin2hex(random_bytes(6));
        $old = umask(0077);

        try {
            if (@file_put_contents($new, json_encode(['git' => $repo['git'], 'api' => $repo['api'], 'token' => $token], JSON_UNESCAPED_SLASHES) . "\n") === false || !@chmod($new, 0600) || !@rename($new, $file)) {
                @unlink($new);

                throw new UserFacingException('The access token could not be kept in the data directory.');
            }
        } finally {
            umask($old);
        }

        $this->putSetting('pull_repo', (string) json_encode($repo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->audit('cli', 'pull.connected', (string) $repo['web'], '', 'cli');

        return $repo;
    }

    /**
     * The pairs of folders to try: what the operator said, or the usual ways a repository holds
     * a site (all of it, a folder of it, one theme or plugin).
     *
     * @param list<string>          $files
     * @param array<string, string> $options
     * @return list<array{string, string}>
     */
    private function pullFolders(array $files, string $root, array $options): array
    {
        $clean = static fn (string $folder): string => trim(str_replace('\\', '/', $folder), '/');

        if (isset($options['repo-folder']) || isset($options['site-folder'])) {
            return [[$clean($options['repo-folder'] ?? ''), $clean($options['site-folder'] ?? '')]];
        }

        $folders = [''];

        foreach ($files as $file) {
            if (str_contains($file, '/')) {
                $folders[strstr($file, '/', true)] = strstr($file, '/', true);
            }
        }

        $pairs = array_map(static fn (string $folder): array => [$folder, ''], array_values(array_slice($folders, 0, 40)));

        foreach ($this->adapter->contentPaths() as $path) {
            foreach ([$path, ...array_map(static fn (string $dir): string => $path . '/' . basename($dir), glob($root . '/' . $clean($path) . '/*', GLOB_ONLYDIR) ?: [])] as $folder) {
                $pairs[] = ['', $clean($folder)];
            }
        }

        return array_slice($pairs, 0, 200);
    }

    /** Forget the repository and delete its token. Pull requests already made stay on the host. */
    public function disconnectRepo(): bool
    {
        $had = $this->pullRepo() !== null;
        @unlink($this->pullTokenFile());
        $this->putSetting('pull_repo', '');

        if ($had) {
            $this->audit('cli', 'pull.disconnected', '', '', 'cli');
        }

        return $had;
    }
}
