<?php

declare(strict_types=1);

namespace Webgentic\Local\Tests;

/**
 * A small website made of an array, for the SEO tests: no network, and every fault put in by
 * hand. Pages are path => HTML, or path => [status, HTML, list of header lines].
 */
final class SeoSite
{
    public const HOME = 'https://acme.test';

    /** @var array<string, string|array{int, string, list<string>}> */
    public array $pages;

    /** @var list<string> every address asked for, with the crawler's name when it was one */
    public array $asked = [];

    /** @var array<string, int> crawler name => status it is given */
    public array $refuses = [];

    /** @param array<string, string|array{int, string, list<string>}> $pages */
    public function __construct(array $pages = [])
    {
        $this->pages = $pages + [
            '/' => self::page('Plumber in Leeds | Acme Heating', 'Plumber in Leeds', ''),
            '/boilers/' => self::page('Boiler repair in Leeds | Acme Heating', 'Boiler repair in Leeds', '/boilers/'),
            '/contact/' => self::page('Contact Acme Heating in Leeds', 'Contact us', '/contact/'),
            '/robots.txt' => [200, "User-agent: *\nDisallow: /wp-admin/\n\nSitemap: " . self::HOME . "/sitemap.xml\n", ['Content-Type: text/plain']],
            '/sitemap.xml' => self::sitemap(['/', '/boilers/', '/contact/']),
        ];
    }

    /** A page with nothing wrong with it. */
    public static function page(string $title, string $h1, string $path, string $more = '', string $head = ''): string
    {
        return '<!doctype html><html lang="en-GB"><head><title>' . $title . '</title>'
            . '<meta name="description" content="' . $h1 . ': what we do, what it costs and how to reach us, from the people at Acme Heating.">'
            . '<meta name="viewport" content="width=device-width"><link rel="canonical" href="' . self::HOME . ($path ?: '/') . '">'
            . '<meta property="og:title" content="' . $h1 . '"><meta property="og:image" content="/a.jpg">'
            . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Plumber","name":"Acme"}</script>' . $head
            . '</head><body><nav><a href="/">Home</a> <a href="/boilers/">Boilers</a> <a href="/contact/">Contact</a></nav><main><h1>' . $h1 . '</h1><p>'
            . str_repeat('We mend boilers in Leeds the same day. ', 20) . '</p>' . $more . '</main></body></html>';
    }

    /** @param list<string> $paths @return array{int, string, list<string>} */
    public static function sitemap(array $paths): array
    {
        return [200, '<?xml version="1.0"?><urlset>' . implode('', array_map(static fn (string $p): string => '<url><loc>' . self::HOME . $p . '</loc></url>', $paths)) . '</urlset>', ['Content-Type: application/xml']];
    }

    public function transport(): \Closure
    {
        return function (string $url, string $agent): array {
            $bot = preg_match('#compatible; (.+)/1\.0\)#', $agent, $m) === 1 ? $m[1] : '';
            $this->asked[] = $url . ($bot !== '' ? ' as ' . $bot : '');

            if (!str_starts_with($url, self::HOME)) {
                return ['status' => 301, 'headers' => ['Location: ' . self::HOME . '/'], 'body' => '', 'ms' => 5];
            }

            $path = substr($url, strlen(self::HOME)) ?: '/';
            $page = $this->pages[$path] ?? [404, '<h1>Not found</h1>', []];
            $page = is_string($page) ? [200, $page, []] : $page;

            if ($bot !== '' && isset($this->refuses[$bot])) {
                $page = [$this->refuses[$bot], 'No', []];
            }

            return ['status' => $page[0], 'headers' => array_merge(['HTTP/1.1 ' . $page[0] . ' X', 'Content-Type: text/html; charset=UTF-8'], $page[2] === [] ? [] : $page[2]), 'body' => $page[1], 'ms' => 120];
        };
    }
}
