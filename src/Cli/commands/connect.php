<?php

/**
 * Outside tools: the project's own repository (`pr`), the service that makes images (`images`) and AI apps over
 * MCP (`mcp`).
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\App;

/**
 * `wgl pr <N>`: a waiting change as a pull request in the project's own repository. With --status
 * only what the host says about it now; with --wait until its checks have finished.
 *
 * Exits 0 when the checks passed (or there are none), 1 when one failed or it could not be done,
 * 3 while they still run.
 *
 * @param array<string, string|bool> $options
 */
function cmdPull(array $options, string $configPath): int
{
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'status', 'wait', 'json', 'worker', 0], true)));
    $id = (int) ltrim((string) ($options[0] ?? ''), '#');

    if ($unknown !== [] || $id <= 0) {
        fwrite(STDERR, "Usage: wgl pr <change number> [--status] [--wait [minutes]] [--json]\n");

        return 2;
    }

    $handler = App::fromConfigFile($configPath)->handler();
    $do = ($options['worker'] ?? '') === 'check' || isset($options['status']) ? 'check' : 'open';

    try {
        $pull = $handler->runPull($id, $do);
        $minutes = is_string($options['wait'] ?? null) ? max(1, min(120, (int) $options['wait'])) : 15;
        $began = time();

        // A host lists a check some seconds after the branch arrives, so for the first minute
        // "none" is not an answer yet.
        while (
            isset($options['wait']) && $pull['state'] === 'open' && time() < $began + 60 * $minutes
            && ($pull['result'] === 'running' || ($pull['result'] === 'none' && time() < $began + 60))
        ) {
            sleep(5);
            $pull = $handler->runPull($id, 'check');
        }
    } catch (\Webgentic\Local\Bridge\UserFacingException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    if (isset($options['json'])) {
        line((string) json_encode(['change' => $id] + $pull, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    } else {
        line('Change #' . $id . ' is pull request #' . $pull['number'] . ' in ' . $pull['repo'] . ' (' . $pull['state'] . '): ' . $pull['url']);
        line('Branch: ' . $pull['branch']);

        foreach ($pull['checks'] as $check) {
            line('  ' . str_pad($check['state'], 8) . $check['name'] . ($check['url'] !== '' ? '  ' . $check['url'] : ''));
        }

        line(match ($pull['result']) {
            'failed' => 'A check failed. Nothing on the website has changed.',
            'running' => 'The checks are still running. Ask again with: wgl pr ' . $id . ' --status',
            'passed' => 'Every check passed. The change still waits for Publish or for the merge.',
            default => 'The repository ran no checks on it so far.',
        });
    }

    return ['failed' => 1, 'running' => 3][$pull['result']] ?? 0;
}

/** `wgl pr:connect <address>`: which repository changes go to as pull requests. */
function cmdPullConnect(array $options, string $configPath): int
{
    $known = ['base', 'api', 'repo-folder', 'site-folder'];
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, array_merge(['config', 'instance', 'require-checks', 0], $known), true)));
    $address = $options[0] ?? null;

    if ($unknown !== [] || in_array(true, array_intersect_key($options, array_flip($known)), true)) {
        fwrite(STDERR, "Usage: wgl pr:connect <repository address> [--base <branch>] [--repo-folder <folder>] [--site-folder <folder>] [--require-checks] [--api <address>]\n");

        return 2;
    }

    $handler = App::fromConfigFile($configPath)->handler();

    if (!is_string($address) || $address === '') {
        $repo = $handler->pullRepo();
        line($repo === null ? 'No repository is connected. Connect one with: wgl pr:connect <the repository\'s address>' : pullRepoWords($repo));

        return $repo === null ? 1 : 0;
    }

    // Asked for, never an option: a token in a command stays in the shell's history.
    $token = trim(promptSecret('Access token for the repository (it needs to read and write code and pull requests)'));

    try {
        $repo = $handler->connectRepo($address, $token, array_filter(
            array_intersect_key($options, array_flip($known)),
            'is_string'
        ) + (isset($options['require-checks']) ? ['require-checks' => '1'] : []));
    } catch (\Webgentic\Local\Bridge\UserFacingException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    line(pullRepoWords($repo));
    line('Open a waiting change and press "Open a pull request", or: wgl pr <change number>');

    return 0;
}

/** @param array<string, mixed> $repo */
function pullRepoWords(array $repo): string
{
    return 'Connected to ' . $repo['web'] . ', branch ' . $repo['base'] . ".\n"
        . '  ' . $repo['matches'] . ' of its ' . $repo['files'] . ' files are on this site: '
        . ($repo['repo_folder'] !== '' ? 'folder ' . $repo['repo_folder'] : 'the whole repository') . ' is '
        . ($repo['site_folder'] !== '' ? $repo['site_folder'] : 'the site\'s main folder') . '.'
        . ($repo['require_checks'] ? "\n  Publish waits until the checks on the pull request have passed." : '');
}

function cmdPullOff(array $options, string $configPath): int
{
    line(App::fromConfigFile($configPath)->handler()->disconnectRepo()
        ? 'The repository is disconnected and its token deleted. Pull requests already made stay where they are.'
        : 'No repository was connected.');

    return 0;
}

/**
 * `wgl images:connect openai|google`: image generation, with the operator's own key.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdImagesConnect(array $options, string $configPath): int
{
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'model', 'a-day', 0], true)));
    $service = $options[0] ?? null;
    $aDay = $options['a-day'] ?? '50';

    if ($unknown !== [] || ($options['model'] ?? '') === true || !is_string($aDay) || !ctype_digit($aDay)) {
        fwrite(STDERR, "Usage: wgl images:connect openai|google [--model <name>] [--a-day <number>]\n");

        return 2;
    }

    $handler = App::fromConfigFile($configPath)->handler();

    if (!is_string($service)) {
        $has = $handler->imageService();
        line($has === null ? 'Image generation is not connected. Connect it with: wgl images:connect openai (or google)' : imageWords($has));

        return $has === null ? 1 : 0;
    }

    if (!isset(\Webgentic\Local\Picture\Maker::SERVICES[$service])) {
        fwrite(STDERR, "Name the service: wgl images:connect openai, or wgl images:connect google.\n");

        return 2;
    }

    // Asked for, never an option: a key in a command stays in the shell's history.
    $key = trim(promptSecret('API key from ' . \Webgentic\Local\Picture\Maker::SERVICES[$service]['name']));

    try {
        line(imageWords($handler->connectImages($service, $key, (string) ($options['model'] ?? ''), (int) $aDay)));
    } catch (\Webgentic\Local\Bridge\UserFacingException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    line('Reload Webgentic: the button "Image" is under the message box. Each image is charged to this key\'s account.');

    return 0;
}

/** @param array{name: string, model: string, a_day: int} $has */
function imageWords(array $has): string
{
    return 'Image generation is connected: ' . $has['name'] . ', model ' . $has['model'] . ', at most ' . $has['a_day'] . ' images in 24 hours.';
}

function cmdImagesOff(string $configPath): int
{
    line(App::fromConfigFile($configPath)->handler()->disconnectImages()
        ? 'Image generation is off and its key deleted. Images already made stay where they are.'
        : 'Image generation was not connected.');

    return 0;
}

/**
 * `wgl image --worker <id>`: one image, started by the service.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdImage(array $options, string $configPath): int
{
    if (!is_string($options['worker'] ?? null)) {
        fwrite(STDERR, "The service runs this by itself for each image somebody asks for.\n");

        return 2;
    }

    App::fromConfigFile($configPath)->handler()->runImage((int) $options['worker']);

    return 0;
}

/**
 * `wgl mcp`: the MCP server on standard input and output, one JSON-RPC message per line, for
 * an AI app that starts it as a command (over SSH, or on this server). The same tools and the
 * same checks as POST /mcp; the key is checked again for every message, so a removed key stops
 * at once.
 *
 * @param array<string, string|bool> $options
 */
function cmdMcp(array $options, string $configPath): int
{
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'key-file'], true)));
    $key = trim((string) getenv('WGL_MCP_KEY'));

    if (is_string($options['key-file'] ?? null)) {
        $read = is_readable((string) $options['key-file']) ? file_get_contents((string) $options['key-file']) : false;
        $key = is_string($read) ? trim(strtok($read, "\n") ?: '') : '';
    }

    if ($unknown !== [] || ($options['key-file'] ?? '') === true || $key === '') {
        fwrite(STDERR, "Usage: WGL_MCP_KEY=<key> wgl mcp   or   wgl mcp --key-file <file>\n"
            . "Make a key in Webgentic (Settings, Sign-ins and AI apps, \"Connect an AI app\") or with: wgl mcp:key add --name <name>\n");

        return 2;
    }

    $app = App::fromConfigFile($configPath);

    if ($app->config()->get('mcp.enabled', true) === false) {
        fwrite(STDERR, "wgl mcp: the MCP server is turned off in config.php ('mcp' => ['enabled' => false]).\n");

        return 1;
    }

    $handler = $app->handler();

    while (($line = fgets(STDIN)) !== false) {
        $line = trim($line);

        if ($line === '') {
            continue;
        }

        $message = json_decode($line, true);

        try {
            $reply = is_array($message)
                ? $handler->mcpAnswer($key, $message, 'stdio')['body']
                : \Webgentic\Local\Mcp\Server::error(null, \Webgentic\Local\Mcp\Server::PARSE_ERROR, 'Not JSON.');
        } catch (Throwable $e) {
            fwrite(STDERR, 'wgl mcp: ' . $e->getMessage() . "\n");
            $reply = \Webgentic\Local\Mcp\Server::error(null, \Webgentic\Local\Mcp\Server::INTERNAL_ERROR, 'Webgentic could not answer. The server log has the detail.');
        }

        if ($reply !== null) {
            fwrite(STDOUT, json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            fflush(STDOUT);
        }
    }

    return 0;
}

/**
 * `wgl mcp:key add|list|remove`: keys for AI apps, without the browser.
 *
 * @param array<int|string, string|bool> $options
 */
function cmdMcpKey(array $options, string $configPath): int
{
    $usage = "Usage: wgl mcp:key add --name <app or computer> [--can read|propose] [--user <email>]\n"
        . "       wgl mcp:key list\n"
        . "       wgl mcp:key remove <number>\n";
    $action = $options[0] ?? '';
    $allowed = ['add' => ['name', 'can', 'user'], 'list' => [], 'remove' => [1]][$action] ?? null;
    $unknown = $allowed === null ? ['action'] : array_values(array_filter(
        array_keys($options),
        static fn (string|int $name): bool => !in_array($name, array_merge(['config', 'instance', 0], $allowed), true)
    ));

    if ($unknown !== [] || in_array(true, array_intersect_key($options, array_flip(['name', 'can', 'user'])), true)) {
        fwrite(STDERR, $usage);

        return 2;
    }

    $handler = App::fromConfigFile($configPath)->handler();

    if ($action === 'list') {
        $rows = $handler->mcpKeyRows();

        if ($rows === []) {
            line('No keys yet. Make one with: wgl mcp:key add --name <app or computer>');

            return 0;
        }

        foreach ($rows as $row) {
            line(sprintf(
                '%-4s %-28s %-30s %-24s %s',
                '#' . $row['id'],
                (string) $row['email'],
                (string) $row['name'] . ' (...' . $row['hint'] . ')',
                $row['can'] === 'propose' ? 'look and suggest changes' : 'look only',
                $row['last_used_at'] === null ? 'never used' : 'used ' . gmdate('Y-m-d H:i', (int) $row['last_used_at']) . ' UTC'
            ));
        }

        return 0;
    }

    if ($action === 'remove') {
        $id = (int) ltrim((string) ($options[1] ?? ''), '#');

        if ($id <= 0) {
            fwrite(STDERR, $usage);

            return 2;
        }

        if (!$handler->mcpKeyDelete($id)) {
            fwrite(STDERR, "There is no key #{$id}.\n");

            return 1;
        }

        line("Key #{$id} is removed. An app using it can no longer connect.");

        return 0;
    }

    $can = (string) ($options['can'] ?? 'read');

    if (!in_array($can, ['read', 'propose'], true)) {
        fwrite(STDERR, $usage);

        return 2;
    }

    try {
        $made = $handler->mcpKeyCreateFor((string) ($options['user'] ?? ''), (string) ($options['name'] ?? ''), $can);
    } catch (\Webgentic\Local\Bridge\UserFacingException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    line('Key #' . $made['id'] . ' for ' . $made['for'] . ', "' . $made['name'] . '", can ' . ($can === 'propose' ? 'look and suggest changes' : 'only look') . '.');
    line('');
    line('  ' . $made['key']);
    line('');
    line('It is shown once. Keep it like a password.');

    if ($made['endpoint'] !== '') {
        line('Claude Code: claude mcp add --transport http webgentic ' . $made['endpoint'] . ' --header "Authorization: Bearer <the key>"');
    }

    return 0;
}
