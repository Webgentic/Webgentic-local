<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

use Webgentic\Local\Support\Json;

/**
 * One HTTP response, as a value. Returned by every handler, sent once by the entry point.
 *
 * Two rules are built into the named constructors, so a new route does not have to repeat
 * them:
 *
 *   - notFound() is the default refusal, not forbidden(). A 403 would confirm that the route
 *     exists.
 *   - unauthenticated() returns 401 with a fixed body: no path, no email, no hint whether the
 *     account exists. It is a 401 and not a 404 so that a signed-in browser can tell that
 *     its session has expired.
 */
final class Response
{
    /** @param array<string, string|list<string>> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = []
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function json(array $data, int $status = 200, array $headers = []): self
    {
        return new self(
            $status,
            Json::encode($data),
            array_merge(['Content-Type' => 'application/json; charset=utf-8'], $headers)
        );
    }

    /** @param array<string, string|list<string>> $headers */
    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        return new self(
            $status,
            $html,
            array_merge(['Content-Type' => 'text/html; charset=utf-8'], $headers)
        );
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self($status, '', ['Location' => $location]);
    }

    public static function noContent(): self
    {
        return new self(204);
    }

    /** The default refusal. Reveals nothing about what exists. */
    public static function notFound(): self
    {
        return self::json(['error' => 'not_found'], 404);
    }

    /** API only: a signed-in browser needs this to know its session expired. */
    public static function unauthenticated(): self
    {
        return self::json(['error' => 'unauthenticated'], 401);
    }

    public static function badRequest(string $message): self
    {
        return self::json(['error' => 'bad_request', 'message' => $message], 400);
    }

    public static function conflict(string $message, array $extra = []): self
    {
        return self::json(array_merge(['error' => 'conflict', 'message' => $message], $extra), 409);
    }

    public static function tooManyRequests(int $retryAfter, string $message): self
    {
        return self::json(
            ['error' => 'too_many_requests', 'message' => $message, 'retry_after' => $retryAfter],
            429,
            ['Retry-After' => (string) $retryAfter]
        );
    }

    /**
     * An unexpected failure.
     *
     * The body carries a reference id and nothing else. A path, class name or stack trace in
     * a response shows an attacker how the server is laid out. The detail goes to the log
     * under the same id.
     */
    public static function serverError(string $correlationId): self
    {
        return self::json([
            'error' => 'server_error',
            'message' => 'Something went wrong. The server log has the detail.',
            'reference' => $correlationId,
        ], 500);
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $existing = $headers[$name] ?? null;

        if ($existing === null) {
            $headers[$name] = $value;
        } elseif (is_array($existing)) {
            $existing[] = $value;
            $headers[$name] = $existing;
        } else {
            $headers[$name] = [$existing, $value];
        }

        return new self($this->status, $this->body, $headers);
    }

    /** Write the response to the client. The only place this class touches global state. */
    public function send(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $i => $single) {
                header($name . ': ' . $single, $i === 0);
            }
        }

        echo $this->body;
    }
}
