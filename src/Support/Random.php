<?php

declare(strict_types=1);

namespace Webgentic\Local\Support;

/**
 * Every random value comes from here, so there is one place to review.
 *
 * `random_bytes` throws if it cannot get good randomness. That is intended: a failed request
 * is better than a session id or claim code from a weak source.
 */
final class Random
{
    /**
     * A URL-safe token with no padding. Used for session ids, CSRF tokens and sign-in state
     * values.
     *
     * @param int $bytes Entropy in bytes. Values below 16 are raised to 16.
     */
    public static function token(int $bytes = 32): string
    {
        return self::base64Url(random_bytes(max(16, $bytes)));
    }

    /**
     * The claim code: the one-time code the first owner types to claim a new install.
     *
     * The alphabet is Crockford's without I, L, O and U, so 1/I/l and 0/O cannot be confused
     * and no words appear by accident. The result is 52 characters in groups of four.
     */
    public static function claimCode(int $bytes = 32, ?\Closure $random = null): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        // Five bits a character, each from a byte of its own: 52 characters carry 260 bits.
        $raw = ($random ?? random_bytes(...))(max(52, $bytes));
        $out = '';

        for ($i = 0; $i < 52; $i++) {
            $out .= $alphabet[ord($raw[$i]) & 0x1F];
        }

        // Grouped for legibility when read off a terminal.
        return implode('-', str_split($out, 4));
    }

    /**
     * Strip the grouping a claim code is printed with, so "abcd-EFGH" and "ABCDEFGH" compare
     * equal. Case is folded because the alphabet is upper case only.
     */
    public static function normaliseClaimCode(string $code): string
    {
        return strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $code) ?? '');
    }

    /** Hex, for values that end up in a config file a human may read. */
    public static function hex(int $bytes = 32): string
    {
        return bin2hex(random_bytes(max(16, $bytes)));
    }

    public static function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string
    {
        $padded = strtr($encoded, '-_', '+/');
        $remainder = strlen($padded) % 4;

        if ($remainder !== 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        return $decoded === false ? '' : $decoded;
    }
}
