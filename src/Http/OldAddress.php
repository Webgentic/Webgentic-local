<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

/**
 * An install moved from an address of its own to /webgentic on the website. The old address goes
 * on answering (an AI app's MCP address, share links), and only its interface page sends a person
 * on. Where it sends them comes from the settings, never from the request.
 */
final class OldAddress
{
    /**
     * @param string $uri The request's REQUEST_URI.
     * @param string $basePath, $baseUrl, $oldUrl The settings base_path, base_url and old_base_url.
     * @return ?string Where to send the browser, or null to answer the request here.
     */
    public static function redirect(string $method, string $uri, string $basePath, string $baseUrl, string $oldUrl): ?string
    {
        if ($oldUrl === '' || $baseUrl === '' || !in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            return null;
        }

        [$path, $query] = explode('?', $uri, 2) + [1 => ''];
        $old = rtrim((string) parse_url($oldUrl, PHP_URL_PATH), '/');

        // At the new address every path starts with base_path, so these can only be the old one.
        if (!in_array($path, [$old . '/', $old === '' ? '/' : $old, $old . '/index.php'], true) || rtrim($path, '/') === rtrim($basePath, '/') && $basePath !== '') {
            return null;
        }

        $plain = preg_match('/^[A-Za-z0-9._~%&=+-]{1,500}$/D', $query) === 1;

        return rtrim($baseUrl, '/') . '/' . ($plain ? '?' . $query : '');
    }

    /** The path to take off a request before it is routed: base_path, or the old address's own. */
    public static function basePath(string $uri, string $basePath, string $oldUrl): string
    {
        $path = (string) strtok($uri, '?');
        $basePath = rtrim($basePath, '/');

        if ($oldUrl === '' || $basePath === '' || $path === $basePath || str_starts_with($path, $basePath . '/')) {
            return $basePath;
        }

        return rtrim((string) parse_url($oldUrl, PHP_URL_PATH), '/');
    }
}
