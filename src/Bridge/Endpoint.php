<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Support\Config;

/**
 * Where the socket is, and which transport to use.
 *
 * There are two transports. PHP on Windows has no `unix://` stream transport (checked on
 * 8.2.36 and 8.4.28), so development there uses TCP.
 *
 * Production uses a `unix://` socket with mode 0660, owned by group `wgl-bridge`. File
 * permissions are the boundary, and the HMAC on each frame is a second check.
 *
 * Development uses `tcp://127.0.0.1`. The HMAC is the only check, so any local user who can
 * read the secret file can reach the daemon. For that reason the TCP transport refuses to
 * start unless `bridge.allow_tcp` is true, `bin/wgl doctor` reports it, and INSTALL.md says
 * not to use it on a server.
 */
final class Endpoint
{
    public const TRANSPORT_UNIX = 'unix';
    public const TRANSPORT_TCP = 'tcp';

    public function __construct(
        public readonly string $transport,
        public readonly string $address,
        public readonly string $secret,
        public readonly int $timeoutSeconds = 15,
        public readonly string $socketGroup = ''
    ) {
    }

    /** @throws RuntimeException when the configuration asks for something unsafe or absent. */
    public static function fromConfig(Config $config): self
    {
        $transport = (string) $config->get('bridge.transport', self::TRANSPORT_UNIX);
        $secret = (string) $config->get('bridge.secret', '');
        $timeout = $config->getInt('bridge.timeout_seconds', 15);

        if ($secret === '') {
            throw new RuntimeException(
                'bridge.secret is empty. Run: php bin/wgl install (or bin/wgl rotate-bridge-secret).'
            );
        }

        if ($transport === self::TRANSPORT_TCP) {
            if (!$config->getBool('bridge.allow_tcp', false)) {
                throw new RuntimeException(
                    'The TCP bridge transport is for development only and bridge.allow_tcp is '
                    . 'false. On a server use the unix transport; see INSTALL.md.'
                );
            }

            $host = (string) $config->get('bridge.tcp_host', '127.0.0.1');

            if ($host !== '127.0.0.1' && $host !== '::1' && $host !== 'localhost') {
                throw new RuntimeException(
                    'bridge.tcp_host must be a loopback address. Binding the bridge to '
                    . $host . ' would expose the daemon to the network.'
                );
            }

            return new self(
                self::TRANSPORT_TCP,
                'tcp://' . $host . ':' . $config->getInt('bridge.tcp_port', 8787),
                $secret,
                $timeout
            );
        }

        if (!in_array('unix', stream_get_transports(), true)) {
            throw new RuntimeException(
                'This PHP build has no unix:// stream transport, so the bridge cannot use a '
                . 'Unix socket. On Windows, set bridge.transport to "tcp" and '
                . 'bridge.allow_tcp to true, and understand that this is a development setup.'
            );
        }

        return new self(
            self::TRANSPORT_UNIX,
            'unix://' . $config->requireString('bridge.socket'),
            $secret,
            $timeout,
            (string) $config->get('bridge.socket_group', 'wgl-bridge')
        );
    }

    /** True for the Unix socket, where file permissions are the boundary as well as the HMAC. */
    public function isProductionGrade(): bool
    {
        return $this->transport === self::TRANSPORT_UNIX;
    }

    public function socketPath(): ?string
    {
        return $this->transport === self::TRANSPORT_UNIX
            ? substr($this->address, strlen('unix://'))
            : null;
    }
}
