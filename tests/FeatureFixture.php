<?php

declare(strict_types=1);

namespace Webgentic\Local\Tests;

use Webgentic\Local\Bridge\BridgeException;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;

/**
 * A WordPress-shaped fixture site under git, with an owner, an editor and a third person, each
 * with a session, used by the schedule, share, site-tools and hand-edit tests.
 */
final class FeatureFixture
{
    public const CSS = 'wp-content/themes/demo/style.css';

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function make(Harness $h, array $overrides = [], string $cms = 'wordpress'): array
    {
        $made = $h->makeApp($overrides, $cms);
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/' . self::CSS, "h1 { color: navy; }\n");
        $h->writeFile($site . '/wp-content/themes/demo/other.css', "p { margin: 0; }\n");
        $h->writeFile($site . '/wp-includes/version.php', "<?php\n");
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $handler = $app->handler();
        $client = new \Webgentic\Local\Tests\ScreenClient($handler);
        $users = [];

        foreach (['owner' => true, 'editor' => false, 'third' => false] as $name => $isOwner) {
            $id = $app->users()->createLocal($name . '@example.test', 'a long enough password 12', ucfirst($name), $isOwner);
            $session = $app->sessions()->create($id);
            $users[$name] = ['id' => (int) $id, 'auth' => ['token' => $session['token'], 'csrf' => $session['csrf']]];
        }

        $call = static function (string $method, array $arguments) use ($handler) {
            return (new \ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);
        };

        return [
            'app' => $app, 'site' => $site, 'clock' => $made['clock'], 'handler' => $handler, 'client' => $client,
            'owner' => $users['owner'], 'editor' => $users['editor'], 'third' => $users['third'],
            'call' => $call, 'db' => $app->database(),
            'verb' => static fn (string $verb, array $payload): array => $client->call($verb, $payload),
        ];
    }

    /**
     * A change waiting for review, made the way the turn worker makes one.
     *
     * @param array<string, mixed> $f the fixture
     * @param array<string, mixed> $who owner|editor|third entry
     * @param array<string, string> $files path => new content (a null content is not supported here)
     * @return int the change id
     */
    public static function waiting(array $f, array $who, array $files, string $plan = 'Make a change.', string $summary = 'Made a change.'): int
    {
        $conversation = (int) $f['client']->call('conversation.create', $who['auth'] + ['title' => 'work'])['id'];
        $changeId = (int) $f['call']('prepareStage', [$conversation, ['files' => array_keys($files), 'plan' => $plan]]);
        $stageDir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];

        foreach ($files as $path => $content) {
            if (!is_dir(dirname($stageDir . '/' . $path))) {
                @mkdir(dirname($stageDir . '/' . $path), 0700, true);
            }

            file_put_contents($stageDir . '/' . $path, $content);
        }

        $proposal = $f['call']('finaliseProposal', [$changeId, $summary]);

        if (($proposal['refused'] ?? null) !== null) {
            throw new \RuntimeException('Fixture change refused: ' . $proposal['refused']);
        }

        return $changeId;
    }

    /** Run something that throws a plain exception (a direct handler call); '' when it worked. */
    public static function refusalOf(callable $work): string
    {
        try {
            $work();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return '';
    }

    /** Run a verb and return the failure message, or '' when it worked. */
    public static function refusal(callable $work): string
    {
        try {
            $work();
        } catch (BridgeException $e) {
            return $e->getMessage();
        }

        return '';
    }
}
