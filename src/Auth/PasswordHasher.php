<?php

declare(strict_types=1);

namespace Webgentic\Local\Auth;

/**
 * Password hashing, and the timing-equalising dummy verify.
 *
 * Uses argon2id when PHP was built with it, and bcrypt cost 12 otherwise. `needsRehash` is
 * checked on every successful login, so an install that gains argon2id later upgrades each
 * hash as its owner signs in.
 */
final class PasswordHasher
{
    /**
     * Built on first use from hash(), so it always matches the real hashes. Static so that
     * several instances in one process share it instead of each paying to build it.
     */
    private static ?string $dummyHash = null;

    public function hash(string $password): string
    {
        $algorithm = defined('PASSWORD_ARGON2ID') && self::argon2Available()
            ? PASSWORD_ARGON2ID
            : PASSWORD_BCRYPT;

        $options = $algorithm === PASSWORD_BCRYPT ? ['cost' => 12] : [];
        $hash = password_hash($password, $algorithm, $options);

        // password_hash() returns a string on supported PHP versions. Check anyway, because a
        // failure would otherwise be stored as an empty hash that nothing can match.
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Password hashing failed.');
        }

        return $hash;
    }

    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * Spend the same work as a real verify, and always return false.
     *
     * Called on the unknown-account path so the response time does not reveal whether the
     * account exists.
     */
    public function verifyDummy(string $password): bool
    {
        // The dummy hash uses the same algorithm and options as a real one, so an unknown
        // address takes as long to check as a known one. A fixed bcrypt string would take a
        // different time from an argon2id hash and show which addresses exist. It is built
        // once, on first use, because hashing is slow.
        self::$dummyHash ??= $this->hash(bin2hex(random_bytes(16)));

        password_verify($password, self::$dummyHash);

        return false;
    }

    public function needsRehash(string $hash): bool
    {
        $algorithm = defined('PASSWORD_ARGON2ID') && self::argon2Available()
            ? PASSWORD_ARGON2ID
            : PASSWORD_BCRYPT;

        $options = $algorithm === PASSWORD_BCRYPT ? ['cost' => 12] : [];

        return password_needs_rehash($hash, $algorithm, $options);
    }

    public function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') && self::argon2Available() ? 'argon2id' : 'bcrypt';
    }

    private static function argon2Available(): bool
    {
        return in_array('argon2id', password_algos(), true);
    }

    /**
     * Is this password acceptable?
     *
     * Length only, plus a short list of the passwords everybody tries. Composition rules
     * (one upper, one digit, one symbol) are deliberately absent: they push people towards
     * predictable passwords such as `Password1!`, and they refuse long passphrases.
     *
     * @return string|null An error message for the user, or null when the password is fine.
     */
    public static function reject(string $password, ?string $algorithm = null): ?string
    {
        $length = mb_strlen($password);

        if ($length < 12) {
            return 'Use at least 12 characters. A short sentence works well.';
        }

        if ($length > 1024) {
            return 'That is longer than 1024 characters.';
        }

        // bcrypt reads 72 bytes and drops the rest without a word.
        $bcrypt = $algorithm === null ? !(defined('PASSWORD_ARGON2ID') && self::argon2Available()) : $algorithm === 'bcrypt';

        if ($bcrypt && strlen($password) > 72) {
            return 'That password is too long for this server. Use a shorter one. Accents and other alphabets count for more than one character.';
        }

        $common = [
            'password', 'passw0rd', 'password123', 'letmein', 'welcome', 'qwerty',
            'administrator', 'changeme', '123456789012', 'webgentic',
        ];

        if (in_array(strtolower(trim($password)), $common, true)) {
            return 'That password is one of the first anybody tries. Pick another.';
        }

        return null;
    }
}
