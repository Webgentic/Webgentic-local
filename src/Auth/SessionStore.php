<?php

declare(strict_types=1);

namespace Webgentic\Local\Auth;

use Webgentic\Local\Storage\Database;
use Webgentic\Local\Support\Clock;
use Webgentic\Local\Support\Random;

/**
 * Sessions, using our own cookie and our own store.
 *
 * `session_start()` is not used anywhere, and tests/Arch/ArchitectureTest.php searches the
 * source for it. There are two reasons:
 *
 *   1. PHP's default cookie name is PHPSESSID, which the site's own application may also use.
 *      Our cookie is `wgl_session`, and its path is limited to the interface's mount point, so
 *      the site's own pages never see it.
 *   2. PHP stores session files wherever session.save_path points, which on shared hosting is
 *      often a world-readable /tmp. Our sessions live in the database that only the daemon
 *      can read.
 *
 * Only the SHA-256 of the cookie value is stored, so reading the table does not give a usable
 * session. Every sign-in makes a new id, so one planted before sign-in is worth nothing after it.
 */
final class SessionStore
{
    public function __construct(
        private Database $db,
        private Clock $clock,
        private string $pepper,
        private int $idleSeconds = 43200,
        private int $absoluteSeconds = 604800
    ) {
    }

    /**
     * Start a session for a user.
     *
     * @return array{token: string, csrf: string, expires_at: int} The token is returned once,
     *         to be set as a cookie; it is not recoverable from the database afterwards.
     */
    public function create(int $userId, string $userAgent = ''): array
    {
        $token = Random::token(32);
        $csrf = Random::token(32);
        $now = $this->clock->now();

        $this->db->execute(
            'INSERT INTO sessions
                (token_hash, user_id, csrf_token, created_at, last_seen_at, expires_at, user_agent_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $this->hash($token),
                $userId,
                $csrf,
                $now,
                $now,
                $now + $this->absoluteSeconds,
                $userAgent === '' ? '' : hash('sha256', $userAgent),
            ]
        );

        return ['token' => $token, 'csrf' => $csrf, 'expires_at' => $now + $this->absoluteSeconds];
    }

    /**
     * Look up a session by cookie value, applying both expiries.
     *
     * The idle expiry is checked when the session is read, not by a cleanup job, so a session
     * unused for 12 hours stops working at once.
     *
     * @return array{session: array<string, mixed>, user: array<string, mixed>}|null
     */
    public function resolve(string $token): ?array
    {
        if (trim($token) === '') {
            return null;
        }

        $row = $this->db->selectOne(
            'SELECT * FROM sessions WHERE token_hash = ?',
            [$this->hash($token)]
        );

        if ($row === null) {
            return null;
        }

        $now = $this->clock->now();

        if ((int) $row['expires_at'] <= $now) {
            $this->destroyById((int) $row['id']);

            return null;
        }

        if ((int) $row['last_seen_at'] + $this->idleSeconds <= $now) {
            $this->destroyById((int) $row['id']);

            return null;
        }

        $user = $this->db->selectOne('SELECT * FROM users WHERE id = ?', [(int) $row['user_id']]);

        if ($user === null) {
            // The account was deleted while the session was live. Destroying the session here
            // means `bin/wgl user:delete` is effective immediately rather than at the next
            // absolute expiry.
            $this->destroyById((int) $row['id']);

            return null;
        }

        $this->db->execute('UPDATE sessions SET last_seen_at = ? WHERE id = ?', [$now, (int) $row['id']]);
        $row['last_seen_at'] = $now;

        return ['session' => $row, 'user' => $user];
    }

    public function destroy(string $token): void
    {
        if (trim($token) === '') {
            return;
        }

        $this->db->execute('DELETE FROM sessions WHERE token_hash = ?', [$this->hash($token)]);
    }

    public function destroyById(int $id): void
    {
        $this->db->execute('DELETE FROM sessions WHERE id = ?', [$id]);
    }

    /** Every session for a user. Used by `bin/wgl user:signout-all`. */
    public function destroyForUser(int $userId): int
    {
        return $this->db->execute('DELETE FROM sessions WHERE user_id = ?', [$userId]);
    }

    /** Remove expired rows. Called by the daemon's housekeeping, not on the request path. */
    public function prune(): int
    {
        // Compare each column with a plain value. The bound values reach SQLite as text, and
        // SQLite treats any number as smaller than any text, so a sum on the column's side
        // (`last_seen_at + ? <= ?`) would be true for every row and delete live sessions.
        return $this->db->execute(
            'DELETE FROM sessions WHERE expires_at <= ? OR last_seen_at <= ?',
            [$this->clock->now(), $this->clock->now() - $this->idleSeconds]
        );
    }

    /**
     * The Set-Cookie header value.
     *
     * `Path` is scoped to the UI's mount point on purpose: a cookie at `/` is sent with every
     * request to the site, including the pages the agent is editing and any third-party script
     * on them.
     */
    public function cookieHeader(
        string $name,
        string $token,
        string $basePath,
        bool $secure,
        int $expiresAt
    ): string {
        $path = $basePath === '' ? '/' : rtrim($basePath, '/') . '/';

        $parts = [
            $name . '=' . $token,
            'Path=' . $path,
            'HttpOnly',
            'SameSite=Lax',
            'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', $expiresAt),
        ];

        // The caller decides $secure, from the scheme of the configured base_url and never from
        // a request header that a client or proxy could set. It is off only for local trials on
        // plain http://127.0.0.1, where the browser would otherwise drop the cookie.
        // `bin/wgl doctor` reports plain HTTP as a finding.
        if ($secure) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    /** The header that clears the cookie. */
    public function clearCookieHeader(string $name, string $basePath, bool $secure): string
    {
        $path = $basePath === '' ? '/' : rtrim($basePath, '/') . '/';
        $parts = [$name . '=', 'Path=' . $path, 'HttpOnly', 'SameSite=Lax', 'Max-Age=0'];

        if ($secure) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    private function hash(string $token): string
    {
        return hash_hmac('sha256', $token, $this->pepper);
    }
}
