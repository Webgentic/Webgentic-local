<?php

declare(strict_types=1);

namespace Webgentic\Local\Auth;

use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Cms\Identity;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Support\Clock;
use Webgentic\Local\Support\Random;

/**
 * Sign-in with a CMS admin session, so the developer needs no second password.
 *
 * The site already has an admin account with its own protection and reset path. Borrowing it
 * means this product adds no new credential to hash, reset or leak. The owner must approve an
 * address first (`php bin/wgl user:add --cms <email>`, see UserStore::inviteCms()); a CMS
 * administrator who has not been approved cannot sign in.
 *
 * Our web tier does not load WordPress, because that would give it the database credentials
 * in wp-config.php. Instead WordPress states who the user is from inside itself (the mu-plugin
 * in cms/wordpress-mu-plugin/) and we verify a signed ticket.
 *
 * We create the state, store it and accept it once. Without that, a ticket replayed from
 * browser history or a server log would sign someone in.
 */
final class CmsHandshake
{
    public function __construct(
        private Database $db,
        private Clock $clock,
        private string $sharedSecret,
        private int $ticketTtl = 120
    ) {
    }

    /** Is the CMS route available on this install? */
    public function isAvailable(AdapterInterface $adapter): bool
    {
        return $this->sharedSecret !== '' && $adapter->identityUrl('probe', 'https://example.invalid') !== null;
    }

    /**
     * Begin a sign-in: create a state and return where to send the browser.
     *
     * The state is also bound to the browser that asked for it. $binding is a second random
     * value that the caller must give to that browser in an HttpOnly cookie and pass back to
     * complete(). Without it, an attacker could start a sign-in, get an administrator to open
     * the link, and then finish the sign-in themselves.
     *
     * The state row stores only HMAC(state, binding), so the table holds neither value. A wrong
     * binding matches no row, so it cannot use up someone else's pending sign-in.
     *
     * @param string|null $binding Set to the cookie value on success.
     * @return string|null The URL, or null when this platform has no admin session to borrow.
     */
    public function start(AdapterInterface $adapter, string $siteUrl, ?string &$binding = null): ?string
    {
        if ($this->sharedSecret === '') {
            return null;
        }

        $state = Random::token(32);
        $newBinding = Random::token(32);

        $url = $adapter->identityUrl($state, $siteUrl);

        if ($url === null) {
            return null;
        }

        $this->db->execute(
            'INSERT INTO cms_states (state, created_at) VALUES (?, ?)',
            [$this->stateKey($state, $newBinding), $this->clock->now()]
        );

        $binding = $newBinding;

        return $url;
    }

    /**
     * Finish a sign-in: verify the ticket and consume the state.
     *
     * The signature is checked first, so an unsigned request cannot consume someone's pending
     * state and stop them finishing their own sign-in.
     *
     * The state comes from the signed payload. The state in the query string must equal it but
     * is never used alone, because the query is not signed. Trusting it would let a captured
     * ticket be replayed with a fresh state.
     *
     * @param array<string, string> $query
     * @param string $binding The cookie value start() returned to this browser.
     * @return Identity|null Null for every failure, without saying which check failed.
     */
    public function complete(AdapterInterface $adapter, array $query, string $binding = ''): ?Identity
    {
        if ($this->sharedSecret === '' || $binding === '') {
            return null;
        }

        $identity = $adapter->verifyTicket(
            $query,
            $this->sharedSecret,
            $this->clock->now(),
            $this->ticketTtl
        );

        if ($identity === null) {
            return null;
        }

        $signedState = $identity->state;
        $queryState = $query['state'] ?? '';

        if (
            $signedState === ''
            || !is_string($queryState)
            || !hash_equals($signedState, $queryState)
            || !$this->consumeState($signedState, $binding)
        ) {
            return null;
        }

        return $identity;
    }

    /**
     * Consume a state, atomically.
     *
     * The UPDATE's WHERE clause includes "not yet consumed", so two simultaneous callbacks
     * cannot both succeed: SQLite serialises the writes and the second changes no rows. A read
     * followed by a write would let both through.
     */
    private function consumeState(string $state, string $binding): bool
    {
        $affected = $this->db->execute(
            'UPDATE cms_states SET consumed_at = ?
             WHERE state = ? AND consumed_at IS NULL AND created_at >= ?',
            [$this->clock->now(), $this->stateKey($state, $binding), $this->clock->now() - $this->ticketTtl]
        );

        return $affected === 1;
    }

    private function stateKey(string $state, string $binding): string
    {
        return hash_hmac('sha256', $state, $binding);
    }

    /** Housekeeping: discard states nobody came back for. */
    public function pruneStates(): int
    {
        return $this->db->execute(
            'DELETE FROM cms_states WHERE created_at < ?',
            [$this->clock->now() - ($this->ticketTtl * 10)]
        );
    }
}
