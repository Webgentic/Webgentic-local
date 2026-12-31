<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Throwable;
use Webgentic\Local\Change\LeftChangedException;

/**
 * An error whose message was written for the person using the browser.
 *
 * The daemon sends only these messages to the web tier. For any other exception it logs the
 * details and shows the browser a reference number, because an arbitrary message can contain
 * a server path or a database detail.
 */
final class UserFacingException extends RuntimeException
{
    /** The code of a refusal that passes by itself, so a timer keeps its time and tries again. */
    public const TRY_LATER = 1;

    /** The code of a failure that left part of the change on the site: never "Nothing was changed". */
    public const PART_WAY = 2;

    /** The code of a press on a draft that is no longer the one on the screen: it is read again. */
    public const ANOTHER_DRAFT = 3;

    /**
     * Wrap another error's message for the browser, with the server's own directories
     * replaced by plain words.
     *
     * @param array<string, string> $roots Absolute directory => the words to show instead.
     */
    public static function from(Throwable $e, array $roots): self
    {
        $message = $e->getMessage();

        foreach ($roots as $root => $words) {
            if ($root === '') {
                continue;
            }

            foreach ([$root, str_replace('\\', '/', $root), str_replace('/', '\\', $root)] as $form) {
                $message = str_replace(rtrim($form, '/\\') . '/', $words . '/', $message);
                $message = str_replace(rtrim($form, '/\\') . '\\', $words . '/', $message);
                $message = str_replace(rtrim($form, '/\\'), $words, $message);
            }
        }

        return new self($message, $e instanceof LeftChangedException ? self::PART_WAY : 0, $e);
    }
}
