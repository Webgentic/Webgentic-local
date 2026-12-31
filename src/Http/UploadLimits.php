<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

/**
 * How big a piece of an uploaded file may be, given what this PHP will accept in one request.
 *
 * The daemon allows pieces of up to 2 MiB. A web server's PHP often allows less (the stock
 * `upload_max_filesize` is 2M and `post_max_size` is 8M), and a request over either limit
 * arrives with no file at all and no useful error. So the web tier tells the browser the size
 * to use, which is the daemon's size or what PHP will take, whichever is smaller.
 */
final class UploadLimits
{
    /** Never ask for less than 256 KiB: smaller pieces make a large file take far too many requests. */
    private const FLOOR = 262144;

    /** What a request carries besides the file: the other form fields and the multipart framing. */
    private const HEADROOM = 65536;

    /**
     * A size from a php.ini value such as `4M`, `512K`, `1G` or a plain number of bytes.
     *
     * Zero and negative values mean "no limit" in PHP and come back as the largest integer.
     */
    public static function iniBytes(string|false $value): int
    {
        $value = $value === false ? '' : strtolower(trim($value));

        if ($value === '' || preg_match('/^(-?\d+)\s*([kmg]?)b?$/', $value, $match) !== 1) {
            return PHP_INT_MAX;
        }

        $number = (int) $match[1];

        if ($number <= 0) {
            return PHP_INT_MAX;
        }

        $shift = ['' => 0, 'k' => 10, 'm' => 20, 'g' => 30][$match[2]];

        return $number << $shift;
    }

    /**
     * The piece size to give the browser.
     *
     * @param int $daemonBytes The size the daemon offered.
     * @param int $uploadMax   PHP's `upload_max_filesize`, in bytes.
     * @param int $postMax     PHP's `post_max_size`, in bytes.
     */
    public static function pieceBytes(int $daemonBytes, int $uploadMax, int $postMax): int
    {
        return max(self::FLOOR, min($daemonBytes, $uploadMax - self::HEADROOM, $postMax - self::HEADROOM));
    }

    /** The piece size for this PHP, from its own settings. */
    public static function forThisPhp(int $daemonBytes): int
    {
        return self::pieceBytes(
            $daemonBytes,
            self::iniBytes(ini_get('upload_max_filesize')),
            self::iniBytes(ini_get('post_max_size'))
        );
    }
}
