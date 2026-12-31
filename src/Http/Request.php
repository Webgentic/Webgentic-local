<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

/**
 * One HTTP request, as a value.
 *
 * Built from the superglobals once, at the entry point. Everything after that takes a Request,
 * so the HTTP layer can be tested without a web server. tests/Security/RouteMatrixTest.php
 * drives requests through the kernel this way.
 */
final class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers Lower-cased keys.
     * @param array<string, mixed>  $json    Decoded JSON body, empty when there is none.
     * @param array<string, array{error: int, size: int, tmp_name: string}> $files Files uploaded
     *        with this request, by form field. tmp_name is a file PHP received in this request,
     *        or an empty string when there is none to read (see fromGlobals()).
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $headers = [],
        public readonly string $body = '',
        public readonly array $json = [],
        public readonly string $ip = '',
        public readonly bool $secure = false,
        public readonly array $files = []
    ) {
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $uploaded The $_FILES array.
     */
    public static function fromGlobals(array $server, string $body, string $basePath, array $uploaded = []): self
    {
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';

        // The UI can be mounted under a base path. Strip it here so that route patterns do not
        // need to know where the UI is mounted.
        $basePath = rtrim($basePath, '/');

        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }

        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }

        $queryString = parse_url($uri, PHP_URL_QUERY);
        $query = [];

        if (is_string($queryString)) {
            parse_str($queryString, $parsed);
            foreach ($parsed as $key => $value) {
                $query[(string) $key] = is_string($value) ? $value : '';
            }
        }

        $headers = [];

        foreach ($server as $key => $value) {
            $key = (string) $key;

            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }

        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $from => $to) {
            if (isset($server[$from])) {
                $headers[$to] = (string) $server[$from];
            }
        }

        $json = [];
        $contentType = $headers['content-type'] ?? '';

        if ($body !== '' && str_contains($contentType, 'application/json')) {
            $decoded = json_decode($body, true);

            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                $json = $decoded;
            }
        } elseif ($body !== '' && str_contains($contentType, 'application/x-www-form-urlencoded')) {
            parse_str($body, $form);
            /** @var array<string, mixed> $form */
            $json = $form;
        }

        // Use REMOTE_ADDR only. A client can set X-Forwarded-For, which would let it dodge
        // the login lockout or lock out someone else. Behind a proxy, configure the proxy to
        // set REMOTE_ADDR, as the shipped server configs do.
        $ip = (string) ($server['REMOTE_ADDR'] ?? '');

        $secure = ($server['HTTPS'] ?? '') !== ''
            && strtolower((string) $server['HTTPS']) !== 'off';

        return new self($method, $path, $query, $headers, $body, $json, $ip, $secure, self::uploadedFiles($uploaded));
    }

    /**
     * The uploaded files that can be trusted: those PHP itself received in this request.
     *
     * A file only has a usable path when is_uploaded_file() agrees. That function is true only
     * for a temporary file PHP made while reading this request, so a path put into $_FILES by
     * anything else, or one a request merely names, is dropped and the file counts as missing.
     *
     * @param array<string, mixed> $uploaded
     * @return array<string, array{error: int, size: int, tmp_name: string}>
     */
    private static function uploadedFiles(array $uploaded): array
    {
        $files = [];

        foreach ($uploaded as $field => $file) {
            // A field sent as an array (name="piece[]") is not something this application uses.
            if (!is_array($file) || is_array($file['tmp_name'] ?? null)) {
                continue;
            }

            $tmp = (string) ($file['tmp_name'] ?? '');
            $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            $real = $error === UPLOAD_ERR_OK && $tmp !== '' && is_uploaded_file($tmp);

            $files[(string) $field] = [
                'error' => $real || $error !== UPLOAD_ERR_OK ? $error : UPLOAD_ERR_NO_FILE,
                'size' => (int) ($file['size'] ?? 0),
                'tmp_name' => $real ? $tmp : '',
            ];
        }

        return $files;
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /** A cookie by name, from the Cookie header. */
    public function cookie(string $name): string
    {
        $header = $this->header('cookie');

        if ($header === '') {
            return '';
        }

        foreach (explode(';', $header) as $pair) {
            $parts = explode('=', trim($pair), 2);

            if (count($parts) === 2 && $parts[0] === $name) {
                $value = urldecode($parts[1]);

                // Bytes that are not text cannot be one of ours, and cannot be sent to the service.
                return preg_match('//u', $value) === 1 ? $value : '';
            }
        }

        return '';
    }

    public function input(string $key, string $default = ''): string
    {
        $value = $this->json[$key] ?? $this->query[$key] ?? $default;

        return is_scalar($value) ? (string) $value : $default;
    }

    public function intInput(string $key, int $default = 0): int
    {
        $value = $this->json[$key] ?? $this->query[$key] ?? $default;

        return is_numeric($value) ? (int) $value : $default;
    }

    public function isWrite(): bool
    {
        return in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }
}
