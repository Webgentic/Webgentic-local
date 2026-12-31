<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * What kind of file a path is.
 *
 * Content sniffing alone lets a file hide from review: if one NUL byte made a file "binary", it
 * would be left out of the diff. A name alone does the same: PHP or a copied password list
 * saved as logo.png would never be shown. So a file is binary only when its extension says so
 * and its bytes agree.
 */
final class FileKind
{
    private const BINARY = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp', 'tif', 'tiff',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'pdf',
        'zip', 'gz', 'tgz', 'bz2', 'xz', 'tar', '7z', 'rar',
        'mp3', 'wav', 'ogg', 'flac', 'm4a', 'aac',
        'mp4', 'webm', 'mov', 'avi', 'mkv', 'm4v',
    ];

    /** The endings a web server hands to PHP. Every check that reads PHP goes by this one list. */
    public const PHP_ENDINGS = ['php', 'phtml', 'phar', 'pht', 'phps', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8'];

    private const EXECUTABLE = [
        ...self::PHP_ENDINGS, 'inc', 'module', 'theme', 'install', 'profile', 'engine', 'htaccess', 'ini', 'js', 'mjs', 'html', 'htm', 'twig', 'xml', 'svg', 'sh',
    ];

    private const PICTURES = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp'];

    /** How the bytes of each binary ending begin, as a pattern. */
    private const STARTS = [
        'png' => '\x89PNG', 'jpg' => '\xFF\xD8\xFF', 'jpeg' => '\xFF\xD8\xFF', 'gif' => 'GIF8', 'webp' => 'RIFF.{4}WEBP',
        'avif' => '.{4}ftyp(?:avi[fs]|mif1|msf1|miaf)', 'ico' => '\x00\x00[\x01\x02]\x00', 'bmp' => 'BM', 'tif' => '(?:II\*\x00|MM\x00\*)', 'tiff' => '(?:II\*\x00|MM\x00\*)',
        'woff' => 'wOFF', 'woff2' => 'wOF2', 'ttf' => '(?:\x00\x01\x00\x00|true|ttcf)', 'otf' => '(?:OTTO|\x00\x01\x00\x00)', 'eot' => '.{34}LP',
        'pdf' => '%PDF-', 'zip' => 'PK(?:\x03\x04|\x05\x06)', 'gz' => '\x1F\x8B', 'tgz' => '\x1F\x8B', 'bz2' => 'BZh', 'xz' => '\xFD7zXZ',
        'tar' => '.{257}ustar', '7z' => '7z\xBC\xAF', 'rar' => 'Rar!', 'mp3' => '(?:ID3|\xFF[\xE2-\xFB])', 'wav' => 'RIFF.{4}WAVE', 'ogg' => 'OggS',
        'flac' => 'fLaC', 'm4a' => '.{4}ftyp', 'aac' => '(?:\xFF[\xF1\xF9]|ADIF)', 'mp4' => '.{4}ftyp', 'webm' => '\x1A\x45\xDF\xA3',
        'mov' => '.{4}(?:ftyp|moov|mdat|wide|free)', 'avi' => 'RIFF.{4}AVI ', 'mkv' => '\x1A\x45\xDF\xA3', 'm4v' => '.{4}ftyp',
    ];

    public static function extension(string $path): string
    {
        $name = strtolower(basename(str_replace('\\', '/', $path)));
        $dot = strrpos($name, '.');

        return $dot === false ? '' : substr($name, $dot + 1);
    }

    /**
     * @param string|null $bytes The file's content, when the answer decides what a person is
     *                           shown. Without it only the name is asked.
     */
    public static function isBinary(string $path, ?string $bytes = null): bool
    {
        $extension = self::extension($path);

        if (!in_array($extension, self::BINARY, true)) {
            return false;
        }

        if ($bytes === null) {
            return true;
        }

        // A picture is often saved under another picture's ending, and browsers still show it.
        $starts = in_array($extension, self::PICTURES, true)
            ? '(?:' . implode('|', array_intersect_key(self::STARTS, array_flip(self::PICTURES))) . ')'
            : self::STARTS[$extension];

        // Plain text, and a picture with PHP inside, are both for a person to read.
        return preg_match('~^' . $starts . '~s', $bytes) === 1
            && (str_contains($bytes, "\0") || !mb_check_encoding($bytes, 'UTF-8'))
            && !self::holdsPhp($bytes);
    }

    /**
     * "<?=" always runs, as "<?php" does. A big picture can hold those three bytes by chance, but
     * what follows them then has bytes no PHP can be made of, and such a file cannot run.
     */
    private static function holdsPhp(string $bytes): bool
    {
        if (stripos($bytes, '<?php') !== false) {
            return true;
        }

        $at = strpos($bytes, '<?=');

        if ($at === false) {
            return false;
        }

        // The tokenizer warns about odd escapes in what is only a picture.
        foreach (@\PhpToken::tokenize(substr($bytes, $at, 4096)) as $token) {
            if ($token->id === T_BAD_CHARACTER) {
                return false;
            }
        }

        return true;
    }

    /** Code or server configuration: a file that can run, or change how the server runs. */
    public static function isExecutable(string $path): bool
    {
        return in_array(self::extension($path), self::EXECUTABLE, true);
    }

    /**
     * Replace control characters (other than tab and line breaks) with their visible symbols,
     * so a NUL or an escape sequence in a text file shows up in the diff instead of vanishing.
     */
    public static function makeVisible(string $text): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',
            static fn (array $m): string => $m[0] === "\x7f"
                ? "\xE2\x90\xA1"
                : "\xE2\x90" . chr(0x80 + ord($m[0])),
            $text
        );
    }
}
