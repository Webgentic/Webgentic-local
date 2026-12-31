<?php

declare(strict_types=1);

namespace Webgentic\Local\Tests;

use Webgentic\Local\Bridge\Client;
use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Database;

/**
 * The bridge as a screen uses it. Publish and Publish later name the draft the person is looking
 * at, so a test that names none means the draft as it reads at that moment. A test about an older
 * draft passes its own `print`, and one that says yes to a question passes it too, as a card does.
 */
final class ScreenClient implements Client
{
    private DirectClient $real;

    private Database $db;

    /** Read by name by tests that look inside, as on the bridge this wraps. */
    private Handler $handler;

    public function __construct(Handler $handler)
    {
        $this->handler = $handler;
        $this->real = new DirectClient($handler);
        $this->db = (new \ReflectionProperty(Handler::class, 'db'))->getValue($handler);
    }

    public function call(string $verb, array $payload = []): array
    {
        $publishes = $verb === 'change.approve'
            || ($verb === 'change.schedule' && ($payload['what'] ?? '') !== 'undo' && is_int($payload['at'] ?? null));
        $saidYes = is_array($payload['yes'] ?? null) && $payload['yes'] !== [];

        if ($publishes && !$saidYes && !array_key_exists('print', $payload)) {
            $row = $this->db->selectOne('SELECT diff_fingerprint FROM changes WHERE id = ?', [(int) ($payload['change_id'] ?? 0)]);
            $payload['print'] = (string) ($row['diff_fingerprint'] ?? '');
        }

        return $this->real->call($verb, $payload);
    }

    public function isReachable(): bool
    {
        return true;
    }
}
