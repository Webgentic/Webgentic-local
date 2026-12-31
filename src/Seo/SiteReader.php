<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * Fetches pages of the owner's own website, the way a visitor who is not signed in would.
 *
 * It only ever asks the site this install belongs to: an address on any other host is refused
 * here, and a redirect that leaves the site is written down and not followed. Plain GET, no
 * cookies, no credentials, at most MAX_BYTES of an answer.
 */
final class SiteReader
{
    /** Says what it is. Only the test for refused crawlers sends another name (see Crawlers::TRIED). */
    public const AGENT = 'Mozilla/5.0 (compatible; Webgentic-Local-SEO)';

    private const HOPS = 10;

    /** Seconds for the whole of one answer. */
    private const PATIENCE = 20;

    private \Closure $transport;
    private string $site;

    /**
     * @param string $siteUrl the website's address
     * @param ?\Closure $transport (string $url, string $agent) => array{status: int, headers: list<string>, body: string, ms: int, error?: string}
     */
    public function __construct(string $siteUrl, ?\Closure $transport = null)
    {
        $this->site = PageFacts::site($siteUrl);

        if ($this->site === '') {
            throw new \InvalidArgumentException('The website\'s own address is not set, so it cannot be read. On the server: wgl setup.');
        }

        $this->transport = $transport ?? self::send(...);
    }

    public function owns(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass']) && PageFacts::site($url) === $this->site;
    }

    /**
     * One address, its redirects followed by hand so each step can be told. An address of another
     * site is refused here, before anything is asked, on the first step and on every later one.
     *
     * @return array{
     *     url: string, final: string, chain: list<array{url: string, status: int}>, status: int, error: string,
     *     left: bool, robots: list<string>, type: string, body: string, ms: int
     * } left: a redirect led to another website, and the answer there was not asked for
     */
    public function get(string $url, string $agent = self::AGENT): array
    {
        $out = ['url' => $url, 'final' => $url, 'chain' => [], 'status' => 0, 'error' => '', 'left' => false, 'robots' => [], 'type' => '', 'body' => '', 'ms' => 0];
        $been = [];

        for ($i = 0; $i < self::HOPS; $i++) {
            if (!$this->owns($out['final'])) {
                $out['left'] = true;

                return $out;
            }

            if (isset($been[$out['final']])) {
                return ['error' => 'the redirects go round in a circle', 'status' => 0] + $out;
            }

            $been[$out['final']] = true;
            $answer = ($this->transport)(self::plain($out['final']), $agent);
            $headers = self::headers($answer['headers']);
            $out = [
                'status' => $answer['status'], 'error' => $answer['status'] === 0 ? ($answer['error'] ?? '') ?: 'no answer' : '',
                'robots' => $headers['x-robots-tag'] ?? [], 'type' => $headers['content-type'][0] ?? '',
                'body' => $answer['body'], 'ms' => $answer['ms'],
            ] + $out;
            $out['chain'][] = ['url' => $out['final'], 'status' => $answer['status']];
            $to = $answer['status'] >= 300 && $answer['status'] < 400 && isset($headers['location'][0]) ? PageFacts::resolve($headers['location'][0], $out['final']) : null;

            if ($to === null) {
                return $out;
            }

            $out['final'] = explode('#', $to, 2)[0];
        }

        return ['error' => 'more than ' . self::HOPS . ' redirects', 'status' => 0] + $out;
    }

    /**
     * @param list<string> $lines
     * @return array<string, list<string>>
     */
    private static function headers(array $lines): array
    {
        $headers = [];

        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);

            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))][] = trim((string) preg_replace_callback('/[\x80-\xFF]/', static fn (array $m): string => rawurlencode($m[0]), (string) preg_replace('/[\x00-\x1F\x7F]/', '', $parts[1])));
            }
        }

        return $headers;
    }

    /** An address as it goes on the wire: nothing in it can end the line it is sent on. */
    private static function plain(string $url): string
    {
        return (string) preg_replace_callback('/[^\x21-\x7E]/', static fn (array $m): string => rawurlencode($m[0]), $url);
    }

    /**
     * One plain GET, its redirects not followed. $seconds is how long one wait may last, $patience
     * the whole of the answer: the site's facts are read with shorter ones than a page check.
     *
     * @return array{status: int, headers: list<string>, body: string, ms: int, error?: string}
     */
    public static function send(string $url, string $agent, int $seconds = 10, int $patience = self::PATIENCE): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $seconds,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => 'User-Agent: ' . $agent . "\r\nAccept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8\r\nCache-Control: no-cache\r\n",
            ],
        ]);
        $began = hrtime(true);
        $why = '';
        // One refused connection raises several warnings, and only the first says what was wrong.
        set_error_handler(static function (int $level, string $message) use (&$why): bool {
            $why .= $message . ' ';

            return true;
        });

        try {
            $stream = fopen($url, 'rb', false, $context);
        } finally {
            restore_error_handler();
        }

        if ($stream === false) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'ms' => 0, 'error' => self::why($why)];
        }

        $lines = array_values(array_filter((array) (stream_get_meta_data($stream)['wrapper_data'] ?? []), 'is_string'));
        $body = '';
        $stopped = false;

        // Never read past what is looked at. A page that drips or stops half way is no page: what it
        // left out would read as missing.
        while (!feof($stream) && strlen($body) < PageFacts::MAX_BYTES && !$stopped) {
            $piece = fread($stream, min(65536, PageFacts::MAX_BYTES - strlen($body)));
            $stopped = $piece === false || ($piece === '' && stream_get_meta_data($stream)['timed_out']) || (hrtime(true) - $began) / 1e9 > $patience;
            $body .= (string) $piece;
        }

        $said = (int) (self::headers($lines)['content-length'][0] ?? 0);
        $whole = strlen($body) >= min($said, PageFacts::MAX_BYTES) && (feof($stream) || strlen($body) >= PageFacts::MAX_BYTES);
        fclose($stream);

        if (!$whole) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'ms' => 0, 'error' => 'the answer stopped half way'];
        }

        $status = 0;

        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $status, 'headers' => $lines, 'body' => $body, 'ms' => (int) round((hrtime(true) - $began) / 1e6)];
    }

    /**
     * The day the site's certificate runs out, as Unix time, or null when it cannot be read. Only
     * the handshake is made and nothing is sent. The certificate is not checked here: one that has
     * run out must still be readable, and whether it is accepted shows in the request for the page.
     */
    public static function certificateUntil(string $host, int $port, int $seconds): ?int
    {
        if (!function_exists('openssl_x509_parse')) {
            return null;
        }

        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => trim($host, '[]')]]);
        set_error_handler(static fn (): bool => true);

        try {
            $stream = stream_socket_client('ssl://' . $host . ':' . $port, $errno, $error, $seconds, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }

        if ($stream === false) {
            return null;
        }

        $certificate = stream_context_get_params($context)['options']['ssl']['peer_certificate'] ?? null;
        fclose($stream);
        $read = $certificate === null ? false : openssl_x509_parse($certificate);

        return is_array($read) && is_int($read['validTo_time_t'] ?? null) ? $read['validTo_time_t'] : null;
    }

    /** PHP's own warnings about a connection that failed, in words for the report. */
    public static function why(string $warnings): string
    {
        return match (true) {
            str_contains($warnings, 'getaddrinfo') => 'the name of the site was not found',
            str_contains($warnings, 'SSL') || str_contains($warnings, 'certificate') || str_contains($warnings, 'crypto') => 'no secure connection could be made, so look at the certificate',
            str_contains($warnings, 'refused') => 'the connection was refused',
            default => 'no answer',
        };
    }
}
