<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use RuntimeException;

/**
 * Something in the staging directory is not a plain file the agent wrote.
 *
 * A link, a hard link or a device is refused and the whole change stops. Skipping it quietly
 * would show the person a diff that is not the whole proposal.
 */
final class UnsafeStageException extends RuntimeException
{
}
