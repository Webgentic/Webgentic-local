<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Support\Logger;

/**
 * The daemon's socket loop.
 *
 * It serves one connection at a time and one short request per connection. A turn (one
 * request to the agent, plan then edit) runs in a separate worker process, so no verb here
 * takes long. A client has ten seconds to send its whole request, and ten to take the reply,
 * before the connection is dropped. One site and one person do not need more concurrency, and a sequential loop is easier to
 * follow.
 *
 * On the Unix transport the socket's permissions are the boundary: mode 0660, owned by the
 * agent user, group `wgl-bridge` (bridge.socket_group), whose only other member is the web
 * user. The daemon sets both after binding and stops if it cannot.
 */
final class Server
{
    private const LINE_MAX = 4 * 1024 * 1024;

    /** @var resource|null */
    private $socket = null;

    private bool $stopping = false;

    public function __construct(
        private Endpoint $endpoint,
        private Handler $handler,
        private Logger $logger,
        private int $seconds = 10
    ) {
    }

    public function listen(): void
    {
        $address = $this->endpoint->address;
        $path = $this->endpoint->socketPath();

        if ($path !== null) {
            $dir = dirname($path);

            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create the socket directory ' . $dir);
            }

            // A socket file left by a killed daemon blocks the bind, so remove it. This is
            // safe only while the systemd unit runs a single daemon. A second daemon would
            // take the socket from the first.
            if (file_exists($path)) {
                @unlink($path);
            }
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_server($address, $errno, $errstr);

        if ($socket === false) {
            throw new RuntimeException('Cannot listen on ' . $address . ': ' . $errstr);
        }

        $this->socket = $socket;

        if ($path !== null) {
            $this->protectSocket($path);
        }

        $this->logger->info('Agent service listening', [
            'address' => $address,
            'transport' => $this->endpoint->transport,
            'production_grade' => $this->endpoint->isProductionGrade(),
        ]);

        if (!$this->endpoint->isProductionGrade()) {
            $this->logger->warn(
                'The bridge is using the TCP development transport. Any local process that can '
                . 'read the bridge secret can reach this daemon. Do not use this on a server.'
            );
        }

        $this->installSignalHandlers();

        $lastHousekeeping = time();
        $lastTick = 0;

        // Clearing the site's cache can take many seconds. Nobody waits for it: a publish is
        // answered first, and this loop starts the command and looks at it between requests.
        $this->handler->answerFirst();

        while (!$this->stopping) {
            // The one-second accept timeout lets the loop check for signals and run
            // housekeeping even when no requests arrive.
            $client = @stream_socket_accept($socket, $this->handler->work() ? 0.1 : 1);

            if ($client !== false) {
                $this->serve($client);
            }

            if (time() - $lastHousekeeping > 300) {
                $this->handler->housekeeping();
                $lastHousekeeping = time();
            }

            // Timed publishes and undos, notifications waiting to go out, and the site watch.
            // Each part catches its own errors, so one failing never stops the others.
            if (time() - $lastTick >= 30) {
                $this->handler->tick();
                $lastTick = time();
            }

            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
        }

        @fclose($socket);

        if ($path !== null) {
            @unlink($path);
        }

        $this->logger->info('Agent service stopped');
    }

    /** @param resource $client */
    private function serve($client): void
    {
        try {
            $line = $this->readLine($client);

            if (trim($line) === '') {
                return;
            }

            $frame = Protocol::decode($line, $this->endpoint->secret);

            if ($frame === null) {
                // A bad HMAC, a malformed frame and an unknown verb get the same answer.
                // Separate answers would show whether the shared secret is right.
                $this->logger->security('Bridge frame refused', ['bytes' => strlen($line)]);
                $this->send($client, Protocol::encodeReply(
                    false,
                    [],
                    $this->endpoint->secret,
                    'The request was refused.'
                ));

                return;
            }

            $reply = $this->handler->handle($frame['verb'], $frame['payload']);

            $this->send($client, Protocol::encodeReply(
                $reply['ok'],
                $reply['data'],
                $this->endpoint->secret,
                $reply['error']
            ));
        } catch (\Throwable $e) {
            // Log the failure and carry on, so one bad request does not stop the daemon.
            $this->logger->error('Bridge connection failed', ['error' => $e->getMessage()]);

            try {
                $this->send($client, Protocol::encodeReply(false, [], $this->endpoint->secret, 'The request failed.'));
            } catch (\Throwable) {
                // Nothing further to do: the client is gone.
            }
        } finally {
            @fclose($client);
        }
    }

    /**
     * One request line, or '' when it did not all arrive in time. A timeout on each read would
     * start again with every byte, and one slow sender would hold the only connection slot.
     *
     * @param resource $client
     */
    private function readLine($client): string
    {
        $deadline = microtime(true) + $this->seconds;
        $line = '';
        stream_set_blocking($client, false);

        while (strlen($line) < self::LINE_MAX) {
            if (!self::ready($client, $deadline, false)) {
                return '';
            }

            $piece = (string) @fread($client, 65536);
            $end = strpos($piece, "\n");

            if ($end !== false) {
                return $line . substr($piece, 0, $end + 1);
            }

            if ($piece === '' && feof($client)) {
                break;
            }

            $line .= $piece;
        }

        return $line;
    }

    /**
     * Send a reply, giving up at a deadline for the same reason as readLine().
     *
     * @param resource $client
     */
    private function send($client, string $bytes): void
    {
        $deadline = microtime(true) + $this->seconds;
        stream_set_blocking($client, false);

        for ($sent = 0; $sent < strlen($bytes) && self::ready($client, $deadline, true); $sent += $wrote) {
            $wrote = @fwrite($client, substr($bytes, $sent, 65536));

            if ($wrote === false) {
                return;
            }
        }
    }

    /**
     * Wait until the socket can be read, or written, but never past the deadline.
     *
     * @param resource $client
     */
    private static function ready($client, float $deadline, bool $toWrite): bool
    {
        while (($left = $deadline - microtime(true)) > 0) {
            $read = $toWrite ? null : [$client];
            $write = $toWrite ? [$client] : null;
            $except = null;

            // false is a signal arriving while it waited: wait again for the time that is left.
            if (@stream_select($read, $write, $except, (int) $left, (int) (fmod($left, 1) * 1000000)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set mode 0660 and the bridge group on the socket, or throw. A socket that anyone can
     * connect to would let any local user act as the web tier.
     */
    private function protectSocket(string $path, string $os = PHP_OS_FAMILY): void
    {
        // Windows has no file modes, and the daemon only runs there for development.
        if (!@chmod($path, 0660) && $os !== 'Windows') {
            throw new RuntimeException('Could not set the mode of the socket ' . $path);
        }

        $group = (string) $this->endpoint->socketGroup;

        if ($group === '' || !function_exists('posix_getgrnam')) {
            return;
        }

        $info = @posix_getgrnam($group);

        if (!is_array($info)) {
            throw new RuntimeException('The bridge group ' . $group . ' does not exist. Run php bin/wgl doctor.');
        }

        if (!@chgrp($path, $group)) {
            throw new RuntimeException('Could not give the socket to group ' . $group . '. Is the agent user a member of it?');
        }
    }

    public function stop(): void
    {
        $this->stopping = true;
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        $stop = function (): void {
            $this->logger->info('Stop requested');
            $this->stopping = true;
        };

        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        // Reload is not supported. A restart does everything a reload would, and the turn
        // transcript stays on disk.
        pcntl_signal(SIGHUP, SIG_IGN);
    }
}
