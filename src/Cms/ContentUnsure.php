<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

use RuntimeException;

/** The website could not confirm what a write left behind: neither "saved" nor "nothing was changed" is true. */
final class ContentUnsure extends RuntimeException
{
}
