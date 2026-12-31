<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use RuntimeException;

/**
 * A file on the site is not what the change was built against.
 *
 * Letting the change win would overwrite someone's edit. Letting the edit win would leave the
 * change half done while reporting success. So the change stops, names the files and leaves the
 * choice to the owner.
 *
 * The message is written for the person reading it in the interface, not for a log.
 */
final class ConflictException extends RuntimeException
{
    /**
     * @param list<string> $paths  The overlapping paths.
     * @param bool         $applying True when the stop is on approving a change, false on an undo.
     */
    public function __construct(public readonly array $paths, bool $applying = false)
    {
        $list = implode(', ', $paths);
        $files = count($paths) === 1 ? 'a file has' : 'files have';

        if ($applying) {
            parent::__construct(
                'This change was stopped because ' . $files . ' been edited on the site since '
                . 'you reviewed it: ' . $list . '. Nothing has been altered. Discard it and ask '
                . 'again, so that the new draft starts from your site as it is now.'
            );

            return;
        }

        parent::__construct(
            'This undo was stopped because ' . $files
            . ' been edited outside Webgentic since the change was made: ' . $list . '. '
            . 'Nothing has been altered. Either commit or set aside those edits and try again, '
            . 'or undo by hand so you decide which version wins.'
        );
    }
}
