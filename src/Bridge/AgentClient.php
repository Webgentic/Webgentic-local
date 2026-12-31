<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;

/**
 * The web tier's side of the socket. Every read or change of state goes through this class.
 *
 * It opens one connection per call, not a pool. PHP-FPM starts a fresh process per request
 * anyway, a local socket connect is cheap, and a pooled connection would have to survive a
 * worker being recycled.
 */
final class AgentClient implements Client
{
    /** How the message begins when nothing answers. What follows it is for the owner only. */
    public const NOT_RUNNING = 'The Webgentic Local agent service is not running.';

    public function __construct(private Endpoint $endpoint)
    {
    }

    /** Verbs that write to the website item by item before they answer, so they can take long. */
    private const WRITES_SITE = ['change.approve', 'change.revert', 'plan.publish', 'plan.undo'];

    /**
     * The seconds a reply to this verb is waited for. A call that writes to the website gets three
     * minutes, or what is set when that is more.
     */
    public static function waitFor(string $verb, int $set): int
    {
        return in_array($verb, self::WRITES_SITE, true) ? max(180, $set) : $set;
    }

    /**
     * Send one request to the daemon and return the data from its reply.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws BridgeException when the daemon is unreachable or the call failed.
     */
    public function call(string $verb, array $payload = []): array
    {
        if (!Protocol::isVerb($verb)) {
            throw new RuntimeException('Unknown bridge verb: ' . $verb);
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $this->endpoint->address,
            $errno,
            $errstr,
            $this->endpoint->timeoutSeconds,
            STREAM_CLIENT_CONNECT
        );

        if ($socket === false) {
            throw new BridgeException(
                self::NOT_RUNNING . ' Start it with: systemctl start wgl-agentd',
                $errstr
            );
        }

        try {
            $wait = self::waitFor($verb, $this->endpoint->timeoutSeconds);
            stream_set_timeout($socket, $wait);

            // PHP's own limit for a web request would end it first.
            if ($wait > $this->endpoint->timeoutSeconds && PHP_SAPI !== 'cli') {
                set_time_limit($wait + 30);
            }

            $frame = Protocol::encode($verb, $payload, $this->endpoint->secret);

            if (@fwrite($socket, $frame) !== strlen($frame)) {
                throw new BridgeException('Could not send the request to the agent service.', '');
            }

            $line = @fgets($socket, Protocol::REPLY_MAX);

            $meta = stream_get_meta_data($socket);

            if ($meta['timed_out']) {
                throw new BridgeException(
                    'The agent service did not answer within '
                    . $wait . ' seconds.',
                    'timeout'
                );
            }

            if (!is_string($line) || $line === '') {
                throw new BridgeException('The agent service closed the connection.', '');
            }

            $reply = Protocol::decodeReply($line, $this->endpoint->secret);

            if ($reply === null) {
                // A bad signature and a malformed reply give the same message. Separate
                // messages would show whether the shared secret is right.
                throw new BridgeException('The agent service sent a reply that failed its check.', '');
            }

            if (!$reply['ok']) {
                throw new BridgeException($reply['error'] !== '' ? $reply['error'] : 'The request failed.', '', true, $reply['data']);
            }

            return $reply['data'];
        } finally {
            @fclose($socket);
        }
    }

    public function isReachable(): bool
    {
        try {
            $this->call('health');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
