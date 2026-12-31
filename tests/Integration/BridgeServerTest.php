<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\AgentClient;
use Webgentic\Local\Bridge\Endpoint;
use Webgentic\Local\Bridge\Server;
use Webgentic\Local\Support\Logger;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/** The daemon's socket loop, which serves one connection at a time. */
return static function (Harness $h): void {
    $daemon = static function (Harness $h): Server {
        $f = F::make($h);
        $endpoint = new Endpoint(Endpoint::TRANSPORT_TCP, 'tcp://127.0.0.1:0', str_repeat('k', 32));

        return new Server($endpoint, $f['handler'], new Logger($h->tempDir() . '/log', $f['clock']), 1);
    };

    $h->run('BRIDGE: a sender is dropped at the deadline, however often it sends another byte', function (Harness $h) use ($daemon): void {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $script = $h->tempDir() . '/trickle.php';
        $h->writeFile($script, '<?php $c = stream_socket_client("tcp://" . $argv[1]); for ($i = 0; $i < 30; $i++) { if (!@fwrite($c, "x")) { break; } usleep(200000); }');
        $child = proc_open([PHP_BINARY, $script, stream_socket_get_name($server, false)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $client = stream_socket_accept($server, 5);
        $started = microtime(true);
        (new ReflectionMethod(Server::class, 'serve'))->invoke($daemon($h), $client);
        $taken = microtime(true) - $started;
        proc_terminate($child);
        proc_close($child);
        $h->assertTrue($taken < 4, 'Held for ' . round($taken, 1) . ' seconds.');
    });

    $h->run('BRIDGE: the web tier reads a reply as long as the largest download', function (Harness $h): void {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = 'tcp://' . stream_socket_get_name($server, false);
        fclose($server);
        $script = $h->tempDir() . '/large.php';
        $h->writeFile($script, '<?php $s = stream_socket_server($argv[1]); echo "up\n"; $c = stream_socket_accept($s, 10); fgets($c);'
            . ' $b = json_encode(["ok" => true, "data" => ["content" => str_repeat("A", 6990508)], "error" => ""]);'
            . ' fwrite($c, hash_hmac("sha256", $b, str_repeat("k", 32)) . " " . $b . "\n");');
        $child = proc_open([PHP_BINARY, $script, $address], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fgets($pipes[1]);

        try {
            $reply = (new AgentClient(new Endpoint(Endpoint::TRANSPORT_TCP, $address, str_repeat('k', 32))))->call('change.file', []);
        } finally {
            proc_terminate($child);
            proc_close($child);
        }

        $h->assertContains('AAAA', substr((string) json_encode($reply), 0, 200));
    });

    $h->run('BRIDGE: a socket whose mode cannot be set stops the daemon, except on Windows', function (Harness $h) use ($daemon): void {
        $protect = new ReflectionMethod(Server::class, 'protectSocket');
        $server = $daemon($h);
        $missing = $h->tempDir() . '/no-socket';
        $refused = '';

        try {
            $protect->invoke($server, $missing, 'Linux');
        } catch (RuntimeException $e) {
            $refused = $e->getMessage();
        }

        $h->assertContains('Could not set the mode', $refused);
        $protect->invoke($server, $missing, 'Windows');
    });
};
