<?php

declare(strict_types=1);

namespace Webgentic\Local\Notify;

/**
 * Sends a short message to Slack, Teams, Discord or any address that accepts JSON.
 *
 * The address is set on the server only, never by a person in the browser, and messages are sent
 * from a queue by a timer, so a slow address cannot slow anyone down. Redirects are never
 * followed: a good address answers directly, and a redirect could point the request somewhere
 * inside the network.
 */
final class Webhook
{
    private const MAX_URL = 500;
    private const MAX_TEXT = 1500;

    private const EVENTS = [
        'change.waiting' => 'A change is waiting for review',
        'change.published' => 'A change was published',
        'change.undone' => 'A change was undone',
        'schedule.failed' => 'A scheduled publish or undo did not run',
        'share.answered' => 'Someone answered a shared change',
        'watch.failing' => 'A page on the site stopped loading',
        'watch.recovered' => 'The site loads again',
        'test' => 'A test message',
    ];

    private \Closure $transport;

    /**
     * @param ?\Closure $transport (string $url, string $jsonBody, array $headers) => array{status: int, error: string}
     */
    public function __construct(?\Closure $transport = null, private readonly int $timeout = 5)
    {
        $this->transport = $transport ?? $this->defaultTransport(...);
    }

    /** A plain-English reason the address is refused, or null when it is fine. */
    public static function validUrl(string $url): ?string
    {
        if ($url === '' || strlen($url) > self::MAX_URL) {
            return 'The address must be between 1 and ' . self::MAX_URL . ' characters long.';
        }

        if (preg_match('/[\s\x00-\x1f\x7f]/', $url) === 1) {
            return 'The address must not contain spaces or hidden characters.';
        }

        $parts = parse_url($url);

        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return 'The address is not a web address.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The address must not contain a user name or password.';
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if ($scheme === 'https') {
            return null;
        }

        // Plain http is allowed only for a test on this machine, where nothing crosses a network.
        if ($scheme === 'http' && ($host === 'localhost' || $host === '127.0.0.1')) {
            return null;
        }

        return 'The address must start with https://.';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function payload(string $event, string $text, array $data, string $siteName): array
    {
        $message = '[' . $siteName . '] ' . $text;

        if (mb_strlen($message) > self::MAX_TEXT) {
            $message = mb_substr($message, 0, self::MAX_TEXT - 3) . '...';
        }

        // Slack and Teams read "text", Discord reads "content". Sending both means one body fits all.
        return [
            'text' => $message,
            'content' => $message,
            // Discord pings nobody, whatever the text says.
            'allowed_mentions' => ['parse' => []],
            'event' => $event,
            'site' => $siteName,
            'data' => $data,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: int, error: string}
     */
    public function send(string $url, array $payload): array
    {
        $reason = self::validUrl($url);

        if ($reason !== null) {
            return ['ok' => false, 'status' => 0, 'error' => $reason];
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'error' => 'The message could not be turned into JSON.'];
        }

        $result = ($this->transport)($url, $body, [
            'Content-Type: application/json',
            'User-Agent: Webgentic-Local',
        ]);

        $status = $result['status'];

        return [
            'ok' => $status >= 200 && $status <= 299,
            'status' => $status,
            'error' => $result['error'],
        ];
    }

    /**
     * Where messages go, in words that are safe to show or log: the host name only. Slack, Teams
     * and Discord addresses carry the secret in their path, so the path is never repeated.
     */
    public static function where(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : 'the address you set';
    }

    public static function describe(string $event): string
    {
        return self::EVENTS[$event] ?? $event;
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, error: string}
     */
    private function defaultTransport(string $url, string $jsonBody, array $headers): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $jsonBody,
            'timeout' => $this->timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);

        $result = @file_get_contents($url, false, $context);
        // PHP fills this local variable by name when the request above runs.
        $lines = $http_response_header ?? [];

        if ($result === false && $lines === []) {
            // PHP's own warning quotes the whole address, and the path of it is the secret.
            return ['status' => 0, 'error' => 'The address did not answer.'];
        }

        $status = 0;

        if (isset($lines[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $lines[0], $m) === 1) {
            $status = (int) $m[1];
        }

        return ['status' => $status, 'error' => $status === 0 ? 'The address sent no valid answer.' : ''];
    }
}
