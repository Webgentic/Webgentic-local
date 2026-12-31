<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;

/**
 * The daemon is unreachable, or it refused the request.
 *
 * It carries two messages. The constructor's message is for the person using the browser and
 * says what to do, for example which command starts the service. $detail holds the
 * transport-level text. It goes to the log and is never sent to the browser, because a raw
 * stream error can contain server paths.
 */
final class BridgeException extends RuntimeException
{
    /**
     * @param bool                 $refused True when the service answered and said no, as
     *                                      opposed to not answering at all.
     * @param array<string, mixed> $data    What came with the refusal (conflict paths, for
     *                                      example).
     */
    public function __construct(
        string $message,
        public readonly string $detail = '',
        public readonly bool $refused = false,
        public readonly array $data = []
    ) {
        parent::__construct($message);
    }
}
