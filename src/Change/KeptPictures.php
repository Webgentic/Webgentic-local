<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Pictures that wait for Publish, kept outside the website: `<preview_root>/pictures/<token>`.
 *
 * The site's PHP can read them, as it can read a preview, and shows one only to a signed-in editor.
 * The web server cannot send them to anybody. Publish copies the picture to its place in the
 * media library before the page that shows it changes.
 */
final class KeptPictures
{
    /** One that no change speaks of is left this long: a change may be on its way. */
    private const LEFT_SECONDS = 86400;

    public function __construct(private readonly string $previewRoot)
    {
    }

    /** Keep a picture, and give the token that names it; '' when there is no safe place for it. */
    public function keep(string $bytes): string
    {
        if ($bytes === '' || Preview::rootProblem($this->previewRoot) !== '') {
            return '';
        }

        try {
            Preview::makeDir($this->previewRoot . '/pictures');
        } catch (\RuntimeException) {
            return '';
        }

        $token = bin2hex(random_bytes(16));
        $file = $this->file($token);
        // Made with this name only here, so a link put in its place is not written through.
        $handle = @fopen($file, 'xb');

        if ($handle === false) {
            return '';
        }

        $whole = fwrite($handle, $bytes) === strlen($bytes);
        $whole = fclose($handle) && $whole;
        @chmod($file, 0640);

        if (!$whole) {
            @unlink($file);

            return '';
        }

        return $token;
    }

    public function drop(string $token): void
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $token) === 1) {
            @unlink($this->file($token));
        }
    }

    /**
     * Take away the ones no change speaks of any more.
     *
     * @param list<string> $spokenOf tokens
     */
    public function prune(array $spokenOf, int $now): void
    {
        foreach (@scandir($this->previewRoot . '/pictures') ?: [] as $name) {
            if (
                preg_match('/^[0-9a-f]{32}$/D', $name) === 1 && !in_array($name, $spokenOf, true)
                && (int) @filemtime($this->file($name)) < $now - self::LEFT_SECONDS
            ) {
                $this->drop($name);
            }
        }
    }

    private function file(string $token): string
    {
        return $this->previewRoot . '/pictures/' . $token;
    }
}
