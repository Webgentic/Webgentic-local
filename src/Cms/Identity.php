<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

/**
 * An identity a CMS has asserted about the person making the request.
 *
 * The CMS's own capability check has already passed by the time one of these exists. It
 * carries only what we store. There is no role or permission field: the CMS never says
 * who owns this install.
 */
final class Identity
{
    public function __construct(
        public readonly string $cmsUserId,
        public readonly string $email,
        public readonly string $displayName,
        // The sign-in state from inside the signed ticket. Empty when the adapter has none.
        public readonly string $state = ''
    ) {
    }
}
