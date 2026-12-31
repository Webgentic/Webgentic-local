<?php

declare(strict_types=1);

namespace Webgentic\Local\Tests;

/**
 * An assertion failed, as distinct from the code under test throwing.
 *
 * The harness reports the two differently. F means the code did something other than the test
 * expected. E means the code or the test threw an exception.
 */
final class AssertionFailed extends \RuntimeException
{
}
