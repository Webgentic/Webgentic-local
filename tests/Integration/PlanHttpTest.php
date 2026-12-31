<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Client;
use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/** The plan over HTTP, as the card in the drawer asks for it. */
return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $f = FeatureFixture::make($h);
        $f['db']->execute('UPDATE install SET claimed_at = 1');
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];
        $plan = $f['call']('planKeep', [$chat, 'My shop', 'What is wrong?', PlanReply::parse("GROUP: Words | They sell.\nEACH: Write.\nITEMS: product/1/content, product/2/content")]);
        $kernel = new Kernel($f['app']->config(), $f['client']);
        $ask = static function (string $method, string $path, array $who, array $body = [], array $query = [], bool $csrf = true) use ($kernel): array {
            $headers = $who === [] ? [] : ['cookie' => 'wgl_session=' . $who['auth']['token']] + ($csrf ? ['x-wgl-csrf' => $who['auth']['csrf']] : []);
            $answer = $kernel->handle(new Request($method, $path, $query, $headers + ['content-type' => 'application/json'], '', $body, '203.0.113.9'));

            return [$answer->status, json_decode($answer->body, true) ?? [], $answer->body];
        };

        return [$f, $chat, $plan, $ask];
    };

    $h->run('PLAN HTTP: A PLAN IS READ BY ITS OWNER, AND THE CONVERSATION SAYS WHICH IS ITS NEWEST', function (Harness $h) use ($setUp): void {
        [$f, $chat, $plan, $ask] = $setUp($h);
        [$status, $body, $raw] = $ask('GET', '/api/plans/' . $plan['id'], $f['owner']);
        $h->assertSame(200, $status, $raw);
        $h->assertSame([$plan['id'], 'My shop'], [$body['id'], $body['title']]);
        [, $shown] = $ask('GET', '/api/conversations/' . $chat, $f['owner']);
        $h->assertSame($plan['id'], $shown['plan_id']);
        $other = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'new'])['id'];
        $h->assertSame(0, $ask('GET', '/api/conversations/' . $other, $f['owner'])[1]['plan_id']);
    });

    $h->run('PLAN HTTP: A STRANGER, ANOTHER PERSON, NO CSRF AND AN ACT THAT IS NOT ONE ARE ALL REFUSED', function (Harness $h) use ($setUp): void {
        [$f, , $plan, $ask] = $setUp($h);
        $path = '/api/plans/' . $plan['id'];
        $h->assertSame(401, $ask('GET', $path, [])[0]);
        $h->assertSame(401, $ask('POST', $path, [], ['do' => 'run'])[0]);
        [$status, , $raw] = $ask('GET', $path, $f['editor']);
        $h->assertTrue($status >= 400, $raw);
        $h->assertContains('was not found', $raw);
        [$status, , $raw] = $ask('POST', $path, $f['editor'], ['do' => 'publish', 'sure' => true]);
        $h->assertTrue($status >= 400, $raw);
        $h->assertContains('was not found', $raw);
        $h->assertSame(403, $ask('POST', $path, $f['owner'], ['do' => 'run'], [], false)[0]);

        foreach ([['do' => 'drop'], ['do' => 'publish', 'group_id' => 'all'], ['do' => 'undo', 'group_id' => -1], ['do' => 'publish', 'after' => '3'], ['do' => 'publish', 'group_id' => null], ['do' => 'undo', 'after' => null]] as $body) {
            $h->assertSame(400, $ask('POST', $path, $f['owner'], $body)[0], (string) json_encode($body));
        }
    });

    $h->run('PLAN HTTP: PUBLISH AND UNDO ASK FOR A FEW DRAFTS A CALL, SO NO REQUEST OUTLIVES THE WEB SERVER', function (Harness $h) use ($setUp): void {
        [$f, , $plan] = $setUp($h);
        $seen = new ArrayObject();
        $client = new class ($f['client'], $seen) implements Client {
            public function __construct(private Client $real, private ArrayObject $seen)
            {
            }

            public function call(string $verb, array $payload = []): array
            {
                $this->seen[$verb] = $payload;

                return str_starts_with($verb, 'plan.') ? [] : $this->real->call($verb, $payload);
            }

            public function isReachable(): bool
            {
                return true;
            }
        };
        $kernel = new Kernel($f['app']->config(), $client);
        $headers = ['cookie' => 'wgl_session=' . $f['owner']['auth']['token'], 'x-wgl-csrf' => $f['owner']['auth']['csrf'], 'content-type' => 'application/json'];

        foreach (['publish', 'undo'] as $do) {
            $kernel->handle(new Request('POST', '/api/plans/' . $plan['id'], [], $headers, '', ['do' => $do, 'most' => 500], '203.0.113.9'));
            $h->assertSame(3, $seen['plan.' . $do]['most'] ?? null, $do);
        }

        // What the card showed goes on with a press; a yes to a draft does not come this way.
        $kernel->handle(new Request('POST', '/api/plans/' . $plan['id'], [], $headers, '', ['do' => 'publish', 'print' => [7 => 'abc'], 'yes' => [7 => ['ask-facts']]], '203.0.113.9'));
        $h->assertSame([[7 => 'abc'], false], [$seen['plan.publish']['print'] ?? null, isset($seen['plan.publish']['yes'])]);
    });

    $h->run('PLAN HTTP: RUN TAKES THE TICKS AND WHAT WAS LEFT OUT; STOP STOPS', function (Harness $h) use ($setUp): void {
        [$f, , $plan, $ask] = $setUp($h);
        $f['handler']->planLauncher = static fn (int $id): bool => true;
        $path = '/api/plans/' . $plan['id'];
        $group = $plan['groups'][0];
        [$status, $body, $raw] = $ask('POST', $path, $f['owner'], ['do' => 'run', 'groups' => [$group['id']], 'leave_out' => [$group['items'][1]['id'], 'x']]);
        $h->assertSame(200, $status, $raw);
        $h->assertSame('running', $body['state']);
        $h->assertSame(['left_out', 'todo'], [
            $f['db']->selectOne('SELECT state FROM plan_items WHERE id = ?', [$group['items'][1]['id']])['state'],
            $f['db']->selectOne('SELECT state FROM plan_items WHERE id = ?', [$group['items'][0]['id']])['state'],
        ]);
        $h->assertSame('stopped', $ask('POST', $path, $f['owner'], ['do' => 'stop'])[1]['state']);
    });
};
