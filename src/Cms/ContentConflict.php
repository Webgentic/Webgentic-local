<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

use RuntimeException;

/** The page content on the website is no longer what a change was made from. */
final class ContentConflict extends RuntimeException
{
}
