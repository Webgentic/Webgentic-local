<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * The in-process bridge, for the test suite and for `bin/wgl` self-checks.
 *
 * Do not give this to the web tier. It would put the SQLite database, the password hashes,
 * the audit log and the path to the Claude credential in the process that serves HTTP
 * requests, and the separate Unix users exist to prevent that (see SECURITY.md). The web tier
 * uses AgentClient only. tests/Arch/ArchitectureTest.php checks that public/index.php does
 * not mention this class.
 *
 * Tests use it instead of a mock so that the route tests run the real router, kernel,
 * handler, session store and SQLite schema. Only the socket is missing.
 */
final class DirectClient implements Client
{
    public function __construct(private Handler $handler)
    {
    }

    public function call(string $verb, array $payload = []): array
    {
        if (!Protocol::isVerb($verb)) {
            throw new BridgeException('Unknown bridge verb: ' . $verb);
        }

        // Nothing is encoded here, so the frame checks in Protocol (the verb list, the HMAC
        // and the newline rule) run only on the socket path.
        $reply = $this->handler->handle($verb, $payload);

        if (!$reply['ok']) {
            throw new BridgeException(
                $reply['error'] !== '' ? $reply['error'] : 'The request failed.',
                '',
                true,
                $reply['data']
            );
        }

        return $reply['data'];
    }

    public function isReachable(): bool
    {
        return true;
    }
}
