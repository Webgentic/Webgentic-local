<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\AgentClient;
use Webgentic\Local\Tests\Harness;

/**
 * Publish and Undo save to the website one thing at a time, about a second each on a small server.
 */

return static function (Harness $h): void {
    $h->run('bridge wait: a call that writes to the website is waited for longer than a question', function (Harness $h): void {
        foreach (['change.approve', 'change.revert', 'plan.publish', 'plan.undo'] as $verb) {
            $h->assertSame(180, AgentClient::waitFor($verb, 15), $verb);
            $h->assertSame(600, AgentClient::waitFor($verb, 600), 'A longer wait that was set stays: ' . $verb);
        }

        $h->assertSame(15, AgentClient::waitFor('plan.show', 15));
    });
};
