<?php

declare(strict_types=1);

namespace Webgentic\Local\Auth;

use RuntimeException;
use Webgentic\Local\Cms\Identity;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Support\Clock;

/**
 * User accounts.
 *
 * There is no sign-up page. Accounts come from the command line (`bin/wgl user:add`) or the
 * one-time claim, and tests/Security/RouteMatrixTest.php fails if the route table gains a
 * route for it.
 *
 * A CMS identity can sign in to an address the owner approved beforehand (inviteCms()). It
 * creates its own row only when $autoCreateCmsUsers is on, and then only after WordPress has
 * checked `current_user_can('manage_options')`. A CMS sign-in never makes an owner and never
 * takes over a local account.
 */
final class UserStore
{
    public function __construct(
        private Database $db,
        private PasswordHasher $hasher,
        private Clock $clock,
        // Off by default: a CMS ticket then only signs in an address approved with inviteCms().
        // When on, any administrator of the site may create their own account.
        private bool $autoCreateCmsUsers = false
    ) {
    }

    /**
     * Create a local account. CLI only.
     *
     * @param bool $isOwner The first account, created by the claim.
     * @throws RuntimeException on a duplicate address or a rejected password.
     */
    public function createLocal(
        string $email,
        string $password,
        string $displayName = '',
        bool $isOwner = false
    ): int {
        $email = self::normaliseEmail($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('That is not a valid email address: ' . $email);
        }

        $rejection = PasswordHasher::reject($password);

        if ($rejection !== null) {
            throw new RuntimeException($rejection);
        }

        if ($this->findByEmail($email) !== null) {
            throw new RuntimeException('An account already exists for ' . $email . '.');
        }

        $this->db->execute(
            'INSERT INTO users (email, display_name, password_hash, source, is_owner, created_at)
             VALUES (?, ?, ?, \'local\', ?, ?)',
            [
                $email,
                $displayName !== '' ? $displayName : $email,
                $this->hasher->hash($password),
                $isOwner ? 1 : 0,
                $this->clock->now(),
            ]
        );

        return $this->db->lastInsertId();
    }

    /**
     * Approve an address for CMS sign-in. CLI only.
     *
     * Creates a row with source `cms` and no CMS user id; the first sign-in binds the id, and
     * every later sign-in must present the same one.
     *
     * @throws RuntimeException on an invalid address or when any account already has it.
     */
    public function inviteCms(string $email, string $displayName = ''): int
    {
        $email = self::normaliseEmail($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('That is not a valid email address: ' . $email);
        }

        if ($this->findByEmail($email) !== null) {
            throw new RuntimeException('An account already exists for ' . $email . '.');
        }

        $this->db->execute(
            "INSERT INTO users (email, display_name, password_hash, source, cms_user_id, is_owner, created_at)
             VALUES (?, ?, NULL, 'cms', NULL, 0, ?)",
            [$email, $displayName !== '' ? $displayName : $email, $this->clock->now()]
        );

        return $this->db->lastInsertId();
    }

    /**
     * The user id for a CMS-asserted identity, or null when it may not sign in.
     *
     * Refused in three cases. The address belongs to a local account: a WordPress administrator
     * must not be able to take over a local login by using the same email address. The row is
     * already bound to a different CMS user id. The address was never approved and
     * auto-creation is off.
     */
    public function resolveCmsUser(Identity $identity): ?int
    {
        $email = self::normaliseEmail($identity->email);
        $existing = $this->findByEmail($email);

        if ($existing === null) {
            if (!$this->autoCreateCmsUsers) {
                return null;
            }

            $this->db->execute(
                "INSERT INTO users (email, display_name, password_hash, source, cms_user_id, is_owner, created_at)
                 VALUES (?, ?, NULL, 'cms', ?, 0, ?)",
                [
                    $email,
                    $identity->displayName !== '' ? $identity->displayName : $email,
                    $identity->cmsUserId,
                    $this->clock->now(),
                ]
            );

            return $this->db->lastInsertId();
        }

        if ($existing['source'] !== 'cms') {
            return null;
        }

        $bound = $existing['cms_user_id'];

        if (is_string($bound) && $bound !== '') {
            if (!hash_equals($bound, $identity->cmsUserId)) {
                return null;
            }
        } else {
            // Compare-and-set: of two simultaneous first sign-ins only one binds the id.
            $affected = $this->db->execute(
                "UPDATE users SET cms_user_id = ? WHERE id = ? AND (cms_user_id IS NULL OR cms_user_id = '')",
                [$identity->cmsUserId, (int) $existing['id']]
            );

            if ($affected !== 1) {
                return null;
            }
        }

        $this->db->execute(
            'UPDATE users SET display_name = ?, last_login_at = ? WHERE id = ?',
            [
                $identity->displayName !== '' ? $identity->displayName : $email,
                $this->clock->now(),
                (int) $existing['id'],
            ]
        );

        return (int) $existing['id'];
    }

    /**
     * Same as resolveCmsUser() for callers that want an exception.
     *
     * @throws RuntimeException when this identity may not sign in.
     */
    public function upsertFromCms(Identity $identity): int
    {
        $id = $this->resolveCmsUser($identity);

        if ($id === null) {
            throw new RuntimeException('This address is not approved for sign-in through the website.');
        }

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        return $this->db->selectOne(
            'SELECT * FROM users WHERE email = ?',
            [self::normaliseEmail($email)]
        );
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        return $this->db->selectOne('SELECT * FROM users WHERE id = ?', [$id]);
    }

    /**
     * Verify a password, in constant-ish time whether or not the account exists.
     *
     * Returns the user row on success and null on every failure, with no distinction between
     * "no such account" and "wrong password" visible to the caller. The caller must not add one
     * back in its error message.
     *
     * @return array<string, mixed>|null
     */
    public function verifyPassword(string $email, string $password): ?array
    {
        $user = $this->findByEmail($email);

        if ($user === null || !is_string($user['password_hash']) || $user['password_hash'] === '') {
            // Spend the same work as a real verify. A CMS-only account reaches this branch
            // too, which is correct: it has no local password, so a password login must fail,
            // and it must fail at the same speed as an address that does not exist.
            $this->hasher->verifyDummy($password);

            return null;
        }

        if (!$this->hasher->verify($password, (string) $user['password_hash'])) {
            return null;
        }

        if ($this->hasher->needsRehash((string) $user['password_hash'])) {
            $this->db->execute(
                'UPDATE users SET password_hash = ? WHERE id = ?',
                [$this->hasher->hash($password), (int) $user['id']]
            );
        }

        $this->db->execute(
            'UPDATE users SET last_login_at = ? WHERE id = ?',
            [$this->clock->now(), (int) $user['id']]
        );

        return $user;
    }

    /** For the claim, which signs its owner in without a password check. */
    public function markSignedIn(int $id): void
    {
        $this->db->execute('UPDATE users SET last_login_at = ? WHERE id = ?', [$this->clock->now(), $id]);
    }

    /** Reset a password. CLI only; there is no HTTP route that reaches this. */
    public function setPassword(string $email, string $password): void
    {
        $rejection = PasswordHasher::reject($password);

        if ($rejection !== null) {
            throw new RuntimeException($rejection);
        }

        $user = $this->findByEmail($email);

        if ($user === null) {
            throw new RuntimeException('No account for ' . $email . '.');
        }

        $this->db->execute(
            'UPDATE users SET password_hash = ?, source = \'local\' WHERE id = ?',
            [$this->hasher->hash($password), (int) $user['id']]
        );
    }

    /**
     * End what works without a sign-in: the keys for AI apps and the share links a person made.
     * A password reset or a sign-out that left those working would not be one.
     *
     * @param int|null $userId Null for every account, and links whose maker has been removed.
     * @return string What was ended, for the person at the command line.
     */
    public function endKeysAndLinks(?int $userId, bool $removing = false): string
    {
        $who = $userId === null ? [] : [$userId];
        $keys = $this->db->execute('DELETE FROM mcp_keys' . ($userId === null ? '' : ' WHERE user_id = ?'), $who);
        $links = $this->db->execute(
            'UPDATE shares SET revoked_at = ? WHERE revoked_at IS NULL AND expires_at > ?'
                . ($userId === null ? '' : ' AND created_by = ?'),
            array_merge([$this->clock->now(), $this->clock->now()], $who)
        );

        return $keys . ' AI app key(s) removed and ' . $links . ' share link(s) stopped. ' . $this->endTimers($userId, $removing);
    }

    /**
     * Take off what a person lined up to happen later, so that nothing of theirs still goes live
     * after a reset or a sign-out. Timed undos only take things down, so they stay while the
     * account does. A removed account can do nothing, so its undos come off too.
     */
    private function endTimers(?int $userId, bool $removing): string
    {
        $who = $userId === null ? [] : [$userId];
        $set = $userId === null ? '' : ' AND scheduled_by = ?';
        $publishes = $this->db->execute(
            'UPDATE changes SET publish_at = NULL, scheduled_by = NULL, schedule_error = ? WHERE status = \'proposed\' AND publish_at IS NOT NULL' . $set,
            array_merge(['The timed publish was taken off when the account that set it was reset, signed out or removed.'], $who)
        );
        // One the timer has in hand has no time on it now. Without a name it is not given it back.
        $this->db->execute('UPDATE changes SET scheduled_by = NULL WHERE status = \'proposed\' AND publish_at IS NULL' . $set, $who);
        $said = $publishes . ' timed publish(es) taken off.';

        if ($removing) {
            $gone = 'The timed undo was taken off when the account that set it was removed. This stays published.';
            $undos = $this->db->execute(
                'UPDATE changes SET undo_at = NULL, trial = 0, schedule_error = ? WHERE status = \'applied\' AND undo_at IS NOT NULL' . $set,
                array_merge([$gone], $who)
            );

            return $said . ' ' . $undos . ' timed undo(s) taken off, so those changes stay published.';
        }

        $row = $this->db->selectOne('SELECT COUNT(*) AS c FROM changes WHERE status = \'applied\' AND undo_at IS NOT NULL' . $set, $who);

        return $said . ' ' . (int) ($row['c'] ?? 0) . ' timed undo(s) still set.';
    }

    public function count(): int
    {
        $row = $this->db->selectOne('SELECT COUNT(*) AS c FROM users');

        return (int) ($row['c'] ?? 0);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->select(
            'SELECT id, email, display_name, source, is_owner, created_at, last_login_at
             FROM users ORDER BY id'
        );
    }

    /** Whether this address is the only account in charge of the install. */
    public function isLastOwner(string $email): bool
    {
        $owners = $this->db->select('SELECT email FROM users WHERE is_owner = 1');

        return count($owners) === 1 && $owners[0]['email'] === self::normaliseEmail($email);
    }

    /**
     * Make an account the one owner. CLI only: the claim happens once, so this is how a lost
     * owner is got back. Never an account that signs in through the website, because code on the
     * website can sign such a sign-in.
     *
     * @return list<string> Who stopped being the owner.
     * @throws RuntimeException when there is no such account, or it has no password of its own.
     */
    public function makeOwner(string $email): array
    {
        return $this->write(fn (): array => $this->nameOwner($email));
    }

    /** @return list<string> */
    private function nameOwner(string $email): array
    {
        $user = $this->findByEmail($email);

        if ($user === null) {
            throw new RuntimeException('No account for ' . $email . '.');
        }

        if ($user['source'] !== 'local') {
            throw new RuntimeException(
                $user['email'] . ' signs in through the website. Give it a password first: '
                . 'php bin/wgl user:reset ' . $user['email']
            );
        }

        $before = array_column(
            $this->db->select('SELECT email FROM users WHERE is_owner = 1 AND id <> ?', [(int) $user['id']]),
            'email'
        );
        $this->db->execute('UPDATE users SET is_owner = CASE WHEN id = ? THEN 1 ELSE 0 END', [(int) $user['id']]);

        return array_map('strval', $before);
    }

    /**
     * Delete an account and end its AI app keys and share links with it. The only owner is kept
     * unless the caller insists, and nothing of theirs is ended then.
     *
     * @return string|false|null What was ended; false when it was kept as the only owner; null when there is no such account.
     */
    public function remove(string $email, bool $evenTheLastOwner): string|false|null
    {
        return $this->write(function () use ($email, $evenTheLastOwner): string|false|null {
            $user = $this->findByEmail($email);

            if ($user === null) {
                return null;
            }

            if (!$evenTheLastOwner && $this->isLastOwner($email)) {
                return false;
            }

            // Before the row goes: a link forgets who made it.
            $ended = $this->endKeysAndLinks((int) $user['id'], true);
            $this->delete($email);

            return $ended;
        });
    }

    /**
     * One write transaction for work that looks at the accounts and then changes them. A write
     * comes first: SQLite then holds its one write lock, so what is read cannot change before it
     * is used.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function write(callable $work): mixed
    {
        return $this->db->transaction(function () use ($work): mixed {
            $this->db->execute('UPDATE users SET is_owner = is_owner WHERE 0');

            return $work();
        });
    }

    /** The row alone. A person's account is removed with remove(). */
    public function delete(string $email): bool
    {
        return $this->db->execute(
            'DELETE FROM users WHERE email = ?',
            [self::normaliseEmail($email)]
        ) > 0;
    }

    public static function normaliseEmail(string $email): string
    {
        return strtolower(trim($email));
    }
}
