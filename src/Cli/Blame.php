<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

use RuntimeException;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Vcs\Git;

/**
 * `wgl blame <path>[:line]`: which change wrote each line of a file.
 *
 * A developer who finds a strange line wants the reason, not a commit hash. Every change the
 * product publishes is one commit in the site's own repository, and the changes table keeps
 * that commit with the request, the person and the date. So this runs `git blame --porcelain`
 * and maps each commit back to the change that made it. A commit that is not any change's is
 * either the baseline taken at install ("before Webgentic") or somebody's own commit
 * ("outside Webgentic"); a line git has no commit for was edited on the server by hand.
 *
 * It is read-only and never prints a line of the file: the answer is about origins, so a file
 * the deny list protects (wp-config.php and the like) is refused up front, before git is asked
 * anything.
 *
 * git runs through Vcs\Git, like every other call on the site's repository.
 */
final class Blame
{
    private const NO_COMMIT = '0000000000000000000000000000000000000000';

    public function __construct(
        private Database $db,
        private DenyList $denyList,
        private string $siteRoot,
        private string $interfaceUrl = '',
        private string $agentUser = 'wgl-agent'
    ) {
    }

    /**
     * Split "path:12" into the path and the line. A Windows drive letter ("C:/site/x") is not
     * mistaken for a line, because only a trailing colon and digits count.
     *
     * @return array{0: string, 1: ?int}
     */
    public static function splitTarget(string $target): array
    {
        if (preg_match('/^(.+):(\d{1,9})$/', $target, $m) === 1 && !preg_match('/^[A-Za-z]$/', $m[1])) {
            return [$m[1], (int) $m[2]];
        }

        return [$target, null];
    }

    /**
     * One entry per run of consecutive lines with the same origin.
     *
     * @return list<array<string, mixed>> from, to, kind (change|before|outside|edited), and for
     *         a change its id, title, who and when; for an outside commit its date.
     * @throws RuntimeException with a plain sentence when the path may not be blamed.
     */
    public function runs(string $path): array
    {
        $relative = $this->relativePath($path);
        $lines = $this->blameLines($relative);
        $changes = $this->changesFor(array_values(array_unique(array_column($lines, 'commit'))));
        $runs = [];

        foreach ($lines as $number => $line) {
            $origin = $this->originOf($line, $changes);
            $key = $origin['kind'] . ':' . (string) ($origin['id'] ?? '');
            $last = count($runs) - 1;

            if ($last >= 0 && $runs[$last]['key'] === $key && $runs[$last]['to'] === $number - 1) {
                $runs[$last]['to'] = $number;
                continue;
            }

            $runs[] = ['key' => $key, 'from' => $number, 'to' => $number] + $origin;
        }

        return array_map(static function (array $run): array {
            unset($run['key']);

            return $run;
        }, $runs);
    }

    /**
     * The one line asked about, with everything known about the change behind it.
     *
     * @return array<string, mixed>
     */
    public function lineDetail(string $path, int $line): array
    {
        $relative = $this->relativePath($path);
        $lines = $this->blameLines($relative);

        if ($line < 1 || !isset($lines[$line])) {
            throw new RuntimeException($relative . ' has ' . count($lines) . ' lines, so there is no line ' . $line . '.');
        }

        $origin = $this->originOf($lines[$line], $this->changesFor([$lines[$line]['commit']]));
        $origin = ['path' => $relative, 'line' => $line] + $origin;

        if ($origin['kind'] === 'change') {
            $id = (int) $origin['id'];
            $row = $this->db->selectOne(
                'SELECT c.turn_id, c.conversation_id, c.commit_hash FROM changes c WHERE c.id = ?',
                [$id]
            );
            $request = $row === null || $row['turn_id'] === null ? null : $this->db->selectOne(
                'SELECT prompt FROM turns WHERE conversation_id = ? AND phase = ? AND id <= ? ORDER BY id DESC LIMIT 1',
                [(int) $row['conversation_id'], 'plan', (int) $row['turn_id']]
            );
            $origin['request'] = $request === null ? null : trim((string) preg_replace('/\s+/', ' ', (string) $request['prompt']));
            $origin['files'] = array_map(
                static fn (array $f): string => (string) $f['path'],
                $this->db->select('SELECT path FROM change_files WHERE change_id = ? ORDER BY path', [$id])
            );
            $origin['commit'] = $row === null ? null : (string) $row['commit_hash'];
            $origin['link'] = $this->interfaceUrl === '' ? null : $this->interfaceUrl . '/#change=' . $id;
        }

        return $origin;
    }

    /**
     * @param list<array<string, mixed>> $runs
     * @return list<string>
     */
    public static function formatRuns(array $runs): array
    {
        $out = [];

        foreach ($runs as $run) {
            $range = $run['from'] === $run['to'] ? (string) $run['from'] : $run['from'] . '-' . $run['to'];
            $out[] = $range . '  ' . self::summary($run);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $d from lineDetail()
     * @return list<string>
     */
    public static function formatDetail(array $d): array
    {
        $out = [$d['path'] . ' line ' . $d['line']];

        if ($d['kind'] !== 'change') {
            return array_merge($out, [self::summary($d)]);
        }

        $out[] = 'Change #' . $d['id'] . ': ' . $d['title'];

        if ($d['request'] !== null && $d['request'] !== '') {
            $out[] = 'Asked:     ' . $d['request'];
        }

        $out[] = 'By:        ' . ($d['who'] !== '' ? $d['who'] : 'unknown');
        $out[] = 'Published: ' . $d['when'];
        $out[] = 'Files:     ' . ($d['files'] === [] ? 'none recorded' : implode(', ', $d['files']));

        if ($d['link'] !== null) {
            $out[] = 'Open:      ' . $d['link'] . '  (for the person who asked for it, signed in)';
        }

        return $out;
    }

    /** @param array<string, mixed> $origin */
    private static function summary(array $origin): string
    {
        return match ($origin['kind']) {
            'change' => '#' . $origin['id'] . ' ' . $origin['title'] . ($origin['who'] !== '' ? ', ' . $origin['who'] : '') . ', ' . $origin['when'],
            'before' => 'before Webgentic',
            'outside' => 'outside Webgentic, ' . $origin['when'],
            default => 'edited on the server, not through Webgentic',
        };
    }

    /**
     * The path as git wants it: relative to the site, forward slashes, and proven to be a real
     * file inside the site that the deny list lets anyone read.
     */
    private function relativePath(string $path): string
    {
        $root = realpath($this->siteRoot);

        if ($root === false) {
            throw new RuntimeException('The site folder cannot be found.');
        }

        $root = rtrim(str_replace('\\', '/', $root), '/');
        $given = str_replace('\\', '/', $path);
        $absolute = preg_match('#^(/|[A-Za-z]:/)#', $given) === 1 ? $given : $root . '/' . $given;
        $real = realpath($absolute);

        // realpath settles "..", and symlinks that lead out of the site, in one step.
        if ($real === false || !is_file($real)) {
            throw new RuntimeException($path . ' is not a file in the site.');
        }

        $real = str_replace('\\', '/', $real);
        $inside = DIRECTORY_SEPARATOR === '\\'
            ? strncasecmp($real, $root . '/', strlen($root) + 1) === 0
            : str_starts_with($real, $root . '/');

        if (!$inside) {
            throw new RuntimeException($path . ' is outside the site, so it cannot be looked up.');
        }

        $verdict = $this->denyList->mayRead($real);

        if (!$verdict->allowed) {
            throw new RuntimeException($path . ' is a protected file, so it is not looked up here.');
        }

        return substr($real, strlen($root) + 1);
    }

    /**
     * @return array<int, array{commit: string, time: int, summary: string}> keyed by final line number
     */
    private function blameLines(string $relative): array
    {
        $result = $this->git(['blame', '--porcelain', '--no-textconv', '--', $relative]);

        if ($result['code'] !== 0) {
            $words = trim($result['stderr']);

            throw new RuntimeException(
                preg_match('/no such path|did not match|not a git repository/i', $words) === 1
                    ? $relative . ' is not tracked in the site\'s repository, so no change wrote it.'
                    : 'git could not read the history of ' . $relative . '.'
            );
        }

        $known = [];
        $lines = [];
        $current = null;

        foreach (explode("\n", $result['stdout']) as $row) {
            if ($row !== '' && $row[0] === "\t") {
                $current = null;
                continue;
            }

            if ($current === null && preg_match('/^([0-9a-f]{40}) \d+ (\d+)(?: \d+)?$/', $row, $m) === 1) {
                $sha = $m[1];
                $known[$sha] ??= ['time' => 0, 'summary' => ''];
                $lines[(int) $m[2]] = $sha;
                $current = $sha;
                continue;
            }

            if ($current !== null && str_starts_with($row, 'committer-time ')) {
                $known[$current]['time'] = (int) substr($row, 15);
            } elseif ($current !== null && str_starts_with($row, 'summary ')) {
                $known[$current]['summary'] = substr($row, 8);
            }
        }

        $out = [];

        foreach ($lines as $number => $sha) {
            $out[$number] = ['commit' => $sha, 'time' => $known[$sha]['time'], 'summary' => $known[$sha]['summary']];
        }

        ksort($out);

        return $out;
    }

    /**
     * @param list<string> $commits
     * @return array<string, array<string, mixed>> commit => change
     */
    private function changesFor(array $commits): array
    {
        $commits = array_values(array_filter($commits, static fn (string $c): bool => $c !== self::NO_COMMIT));

        if ($commits === []) {
            return [];
        }

        $rows = $this->db->select(
            'SELECT c.id, c.title, c.summary, c.commit_hash, c.created_at, c.decided_at, u.display_name, u.email
               FROM changes c
               LEFT JOIN conversations v ON v.id = c.conversation_id
               LEFT JOIN users u ON u.id = v.user_id
              WHERE c.commit_hash IN (' . implode(',', array_fill(0, count($commits), '?')) . ')
              ORDER BY c.id',
            $commits
        );
        $out = [];

        foreach ($rows as $row) {
            $out[(string) $row['commit_hash']] ??= $row;
        }

        return $out;
    }

    /**
     * @param array{commit: string, time: int, summary: string} $line
     * @param array<string, array<string, mixed>> $changes
     * @return array<string, mixed>
     */
    private function originOf(array $line, array $changes): array
    {
        if ($line['commit'] === self::NO_COMMIT) {
            return ['kind' => 'edited'];
        }

        $change = $changes[$line['commit']] ?? null;

        if ($change !== null) {
            $name = trim((string) ($change['display_name'] ?? ''));

            return [
                'kind' => 'change',
                'id' => (int) $change['id'],
                'title' => Handler::changeTitle((string) ($change['title'] ?? ''), (string) $change['summary']),
                'who' => $name !== '' ? $name : (string) ($change['email'] ?? ''),
                'when' => gmdate('j M Y', (int) ($change['decided_at'] ?? $change['created_at'])),
            ];
        }

        // The baseline commit is the site as it was before the product was installed.
        if (str_starts_with($line['summary'], 'Baseline:')) {
            return ['kind' => 'before'];
        }

        return ['kind' => 'outside', 'when' => gmdate('j M Y', $line['time'])];
    }

    /**
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function git(array $argv): array
    {
        // Through Vcs\Git, so the repository is checked first: blame runs the content filters
        // a repository names.
        return (new Git((string) realpath($this->siteRoot), null, $this->agentUser))->tryRun($argv);
    }
}
