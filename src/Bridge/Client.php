<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * How the web tier reaches the daemon.
 *
 * There are two implementations:
 *
 *   AgentClient  opens a socket to the daemon, which runs as a different Unix user. The web
 *                tier always uses this one.
 *   DirectClient calls the handler in the same process. The test suite and the self-checks
 *                in `bin/wgl` use it, and both already run as the agent user.
 *
 * The web tier must never use DirectClient. It would put the database and the Claude
 * credential in the process that serves HTTP requests.
 * tests/Arch/ArchitectureTest.php checks that the web entry point does not mention it.
 */
interface Client
{
    /**
     * Send one request to the daemon and return the data from its reply.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws BridgeException when the daemon is unreachable or the call failed.
     */
    public function call(string $verb, array $payload = []): array;

    public function isReachable(): bool;
}
