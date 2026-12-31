<?php

declare(strict_types=1);

namespace Webgentic\Local\Vcs;

use RuntimeException;

/**
 * Pull requests on the project's host: GitHub, GitHub Enterprise, Gitea or Forgejo, which share
 * one shape of address and answer.
 *
 * Only these requests are made: open a pull request, read it, read the checks of its commit, and
 * at connect find out what the host is. The address is set on the server's command line by the
 * operator, never from the browser. Redirects are not followed.
 */
final class PullHost
{
    public const PASSED = 'passed';
    public const FAILED = 'failed';
    public const RUNNING = 'running';

    private \Closure $transport;

    /** @param ?\Closure $transport (string $method, string $url, ?string $body, list<string> $headers) => array{status: int, body: string} */
    public function __construct(
        private readonly string $api,
        private readonly string $repo,
        private readonly string $token,
        ?\Closure $transport = null,
        private readonly int $timeout = 15
    ) {
        $this->transport = $transport ?? $this->send(...);
    }

    /**
     * A repository's web address, taken apart.
     *
     * @return array{web: string, host: string, repo: string, git: string}
     */
    public static function parse(string $address): array
    {
        $address = (string) preg_replace('#(?:\.git)?/*$#', '', trim($address));
        $parts = parse_url($address);
        $local = in_array($parts['host'] ?? '', ['localhost', '127.0.0.1'], true);

        if (
            !is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
            || !(($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && $local))
            || preg_match('#^/([A-Za-z0-9][\w.-]{0,99})/([A-Za-z0-9_.][\w.-]{0,99})$#D', $parts['path'] ?? '', $m) !== 1
        ) {
            throw new RuntimeException('Give the repository\'s web address, for example https://github.com/acme/website.');
        }

        $host = $parts['scheme'] . '://' . strtolower((string) $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return ['web' => $host . '/' . $m[1] . '/' . $m[2], 'host' => $host, 'repo' => $m[1] . '/' . $m[2], 'git' => $host . '/' . $m[1] . '/' . $m[2] . '.git'];
    }

    /** Where a host answers programs: GitHub's own name, else what Gitea and Forgejo use, else GitHub Enterprise. */
    public static function apiFor(string $host, ?\Closure $transport = null): string
    {
        if ($host === 'https://github.com') {
            return 'https://api.github.com';
        }

        $answer = (new self($host . '/api/v1', '', '', $transport))->call('GET', '/version');

        return isset($answer['body']['version']) ? $host . '/api/v1' : $host . '/api/v3';
    }

    /** The branch the project works on, or a reason the repository cannot be used. */
    public function defaultBranch(): string
    {
        $answer = $this->call('GET', '/repos/' . $this->repo);
        $this->expect($answer, [200], 'look at the repository');

        return is_string($answer['body']['default_branch'] ?? null) ? $answer['body']['default_branch'] : 'main';
    }

    /** @return array{number: int, url: string} The open pull request of a branch, made when there is none. */
    public function open(string $branch, string $base, string $title, string $body): array
    {
        $answer = $this->call('POST', '/repos/' . $this->repo . '/pulls', ['title' => $title, 'head' => $branch, 'base' => $base, 'body' => $body]);

        // Already open: 409 on Gitea, 422 on GitHub.
        if ($answer['status'] === 409 || $answer['status'] === 422) {
            $owner = strstr($this->repo, '/', true);
            $list = $this->call('GET', '/repos/' . $this->repo . '/pulls?state=open&head=' . rawurlencode($owner . ':' . $branch));

            foreach ($list['body'] as $pull) {
                if (is_array($pull) && ($pull['head']['ref'] ?? '') === $branch) {
                    return self::pull($pull);
                }
            }
        }

        $this->expect($answer, [200, 201], 'open the pull request');

        return self::pull($answer['body']);
    }

    /**
     * A pull request as it is now.
     *
     * @return array{state: string, sha: string, checks: list<array{name: string, state: string, url: string}>} state is open, merged or closed
     */
    public function look(int $number): array
    {
        $answer = $this->call('GET', '/repos/' . $this->repo . '/pulls/' . $number);
        $this->expect($answer, [200], 'read the pull request');
        $pull = $answer['body'];
        $sha = is_string($pull['head']['sha'] ?? null) && preg_match('/^[0-9a-f]{40,64}$/D', $pull['head']['sha']) === 1 ? $pull['head']['sha'] : '';

        return [
            'state' => ($pull['merged'] ?? false) === true || is_string($pull['merged_at'] ?? null) ? 'merged' : (($pull['state'] ?? '') === 'closed' ? 'closed' : 'open'),
            'sha' => $sha,
            'checks' => $sha === '' ? [] : $this->checks($sha),
        ];
    }

    /** @return list<array{name: string, state: string, url: string}> The newest result of each check. */
    private function checks(string $sha): array
    {
        $found = [];
        // GitHub Actions and apps answer here; Gitea has no such address and says 404.
        $runs = $this->call('GET', '/repos/' . $this->repo . '/commits/' . $sha . '/check-runs');

        foreach ($runs['status'] === 200 && is_array($runs['body']['check_runs'] ?? null) ? $runs['body']['check_runs'] : [] as $run) {
            $end = (string) ($run['conclusion'] ?? '');
            $found[] = [$run['name'] ?? '', $end === '' ? self::RUNNING : (in_array($end, ['success', 'neutral', 'skipped'], true) ? self::PASSED : self::FAILED), $run['html_url'] ?? ''];
        }

        $statuses = $this->call('GET', '/repos/' . $this->repo . '/commits/' . $sha . '/status');
        $this->expect($statuses, [200], 'read the checks');

        foreach (is_array($statuses['body']['statuses'] ?? null) ? $statuses['body']['statuses'] : [] as $one) {
            $state = (string) ($one['state'] ?? $one['status'] ?? '');
            $found[] = [$one['context'] ?? '', match ($state) {
                'success', 'warning' => self::PASSED,
                'pending', '' => self::RUNNING,
                default => self::FAILED,
            }, $one['target_url'] ?? ''];
        }

        $out = [];

        foreach ($found as [$name, $state, $url]) {
            $name = mb_substr(trim((string) preg_replace('/\p{C}+/u', ' ', is_string($name) ? $name : '')), 0, 120);
            // The host lists the newest first.
            $out[$name] ??= ['name' => $name === '' ? 'A check' : $name, 'state' => $state, 'url' => is_string($url) && preg_match('#^https?://[^\s"\'<>]{1,500}$#D', $url) === 1 ? $url : ''];
        }

        return array_values(array_slice($out, 0, 50));
    }

    /** @param array<mixed> $pull @return array{number: int, url: string} */
    private static function pull(array $pull): array
    {
        $url = $pull['html_url'] ?? '';

        if (!is_int($pull['number'] ?? null) || !is_string($url) || preg_match('#^https?://[^\s"\'<>]{1,500}$#D', $url) !== 1) {
            throw new RuntimeException('The host did not confirm the pull request.');
        }

        return ['number' => $pull['number'], 'url' => $url];
    }

    /** @param array{status: int, body: array<mixed>} $answer @param list<int> $good */
    private function expect(array $answer, array $good, string $what): void
    {
        if (in_array($answer['status'], $good, true)) {
            return;
        }

        $said = is_string($answer['body']['message'] ?? null) ? mb_substr(trim((string) preg_replace('/\p{C}+/u', ' ', $answer['body']['message'])), 0, 200) : '';

        throw new RuntimeException(match ($answer['status']) {
            0 => 'The repository\'s host could not be reached from this server.',
            401, 403 => 'The access token does not have the right to ' . $what . '. It needs to read and write code and pull requests.',
            404 => 'The repository was not found with this access token.',
            default => 'The host would not ' . $what . ' (HTTP ' . $answer['status'] . ($said !== '' ? ': ' . $said : '') . ').',
        });
    }

    /** @param array<string, string>|null $data @return array{status: int, body: array<mixed>} */
    private function call(string $method, string $path, ?array $data = null): array
    {
        $headers = ['Accept: application/json', 'User-Agent: Webgentic-Local', 'Content-Type: application/json'];

        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        $answer = ($this->transport)($method, $this->api . $path, $data === null ? null : (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $headers);
        // A host that repeats what it was sent does not get the token into a message or a log.
        $body = json_decode($this->token === '' ? $answer['body'] : str_replace($this->token, '***', $answer['body']), true);

        return ['status' => $answer['status'], 'body' => is_array($body) ? $body : []];
    }

    /** @param list<string> $headers @return array{status: int, body: string} */
    private function send(string $method, string $url, ?string $body, array $headers): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => (string) $body,
            'timeout' => $this->timeout, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $answer = @file_get_contents($url, false, $context, 0, 2_000_000);
        $status = 0;

        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $status, 'body' => is_string($answer) ? $answer : ''];
    }
}
