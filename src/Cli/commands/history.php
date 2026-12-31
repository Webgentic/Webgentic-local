<?php

/**
 * The site's history: `repo:baseline`, `repo:untrack`, `status`, `undo` and `blame`.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\App;
use Webgentic\Local\Cli\Blame;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\WebFolder;

// ------------------------------------------------------------------------------ repo --

function cmdRepoBaseline(string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $result = $app->git()->initialise(
        ignoredPaths($app),
        'Webgentic Local',
        'webgentic-local@localhost',
        $app->adapter()->contentPaths()
    );

    line($result['baseline'] === null
        ? 'The repository already has commits; nothing to do.'
        : 'Baseline commit ' . substr($result['baseline'], 0, 12) . ' written.');

    return 0;
}

/** @return list<string> what the history never holds: generated output, and the interface's folder in the website */
function ignoredPaths(App $app): array
{
    return array_merge($app->adapter()->ignorePaths(), WebFolder::ignored($app->config()));
}

function cmdRepoUntrack(string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $git = $app->git();

    $git->writeIgnore(ignoredPaths($app));

    // An ignore rule does NOT untrack what is already in the index: thousands of generated files
    // can stay tracked after their folder is added to .gitignore.
    // Untracking is a separate operation, and it touches the index only, never the tree.
    $removed = $git->untrack($app->adapter()->ignorePaths());

    line($removed === 0
        ? 'Nothing generated is tracked. The change history is content only.'
        : $removed . ' generated file(s) removed from the index. Your working tree was not touched.');

    if ($removed > 0) {
        line('Commit the removal when you are ready:');
        line('  git -C ' . $git->root() . ' commit -m "Untrack generated output"');
    }

    return 0;
}

/**
 * `wgl status`: this install at a glance, and the exit code a monitor reads.
 *
 * @param array<string, string|bool> $options
 */
function cmdStatus(array $options, string $configPath): int
{
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'json'], true)));

    if ($unknown !== []) {
        fwrite(STDERR, "Usage: wgl status [--json]\n");

        return 2;
    }

    $state = App::fromConfigFile($configPath)->handler()->statusReport();

    if (isset($options['json'])) {
        line((string) json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return $state['ok'] ? 0 : 1;
    }

    $last = $state['last_published'];
    line('Webgentic Local ' . $state['version'] . ($state['site'] !== '' ? ' on ' . $state['site'] : ''));
    line('Waiting for review:  ' . $state['waiting'] . ($state['scheduled'] > 0 ? ' (' . $state['scheduled'] . ' set to publish by itself)' : ''));

    if ($state['on_trial'] > 0) {
        line('On trial:            ' . $state['on_trial'] . ' set to undo by itself');
    }

    line('Last published:      ' . ($last === null ? 'nothing yet' : '#' . $last['id'] . ' ' . $last['title'] . ', ' . str_replace(['T', 'Z'], [' ', ' UTC'], $last['at'])));

    foreach ($state['notes'] as $note) {
        line('Note:    ' . $note);
    }

    foreach ($state['problems'] as $problem) {
        line('Problem: ' . $problem);
    }

    line($state['ok'] ? 'Nothing needs attention.' : (count($state['problems']) === 1 ? 'One thing needs attention.' : count($state['problems']) . ' things need attention.'));

    return $state['ok'] ? 0 : 1;
}

/**
 * `wgl undo <N>` / `wgl undo --last`: the emergency Undo from the server's own shell.
 *
 * It goes through the verb the Undo button calls (change.revert), as the person who asked for
 * the change, so the file check, the audit entry, the cache clearing and the notice all happen.
 * It cannot publish: an Undo of an Undo is refused here.
 *
 * @param array<string, string|bool> $options
 */
function cmdUndo(array $options, string $configPath): int
{
    $usage = "Usage: wgl undo <change number> [--yes]   or   wgl undo --last [--yes]\n";
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'last', 'yes', 0], true)));
    $last = ($options['last'] ?? null) === true;
    $yes = isset($options['yes']);
    $given = $options[0] ?? null;

    // "--yes 12": the parser hands the next word to the flag, so a number there is the change.
    if (is_string($options['yes'] ?? null) && preg_match('/^#?\d+$/D', $options['yes']) === 1 && $given === null) {
        $given = $options['yes'];
    } elseif (is_string($options['yes'] ?? null)) {
        $unknown[] = 'yes';
    }

    if (is_string($options['last'] ?? null)) {
        $unknown[] = 'last';
    }

    if ($unknown !== [] || ($last === ($given !== null)) || ($given !== null && preg_match('/^#?([1-9]\d{0,9})$/', (string) $given, $match) !== 1)) {
        fwrite(STDERR, $usage);

        return 2;
    }

    $app = App::fromConfigFile($configPath);
    $db = $app->database();

    if ($last) {
        // The last to go live, not the last to be asked for; "Publish again" counts.
        $id = 0;

        foreach ($db->select("SELECT id FROM changes WHERE status = 'applied' ORDER BY COALESCE(decided_at, created_at) DESC, id DESC") as $row) {
            if (count(\Webgentic\Local\Bridge\Handler::undoChain($db, (int) $row['id'])) % 2 === 1) {
                $id = (int) $row['id'];
                break;
            }
        }

        if ($id === 0) {
            fwrite(STDERR, "There is no published change to undo.\n");

            return 1;
        }
    } else {
        $id = (int) $match[1];
    }

    $change = $db->selectOne(
        'SELECT c.id, c.status, c.title, c.summary, c.created_at, c.decided_at, v.user_id, u.display_name, u.email
           FROM changes c
           LEFT JOIN conversations v ON v.id = c.conversation_id
           LEFT JOIN users u ON u.id = v.user_id
          WHERE c.id = ?',
        [$id]
    );

    if ($change === null) {
        fwrite(STDERR, 'There is no change ' . $id . ".\n");

        return 1;
    }

    if ($change['status'] === 'reverted') {
        fwrite(STDERR, 'Change ' . $id . " has already been undone.\n");

        return 1;
    }

    if ($change['status'] !== 'applied') {
        fwrite(STDERR, 'Change ' . $id . " was never published, so there is nothing to undo.\n");

        return 1;
    }

    if (count(\Webgentic\Local\Bridge\Handler::undoChain($db, $id)) % 2 === 0) {
        fwrite(STDERR, 'Change ' . $id . " is itself an Undo, and this command does not publish anything.\n");

        return 1;
    }

    if ($change['user_id'] === null || $change['email'] === null) {
        fwrite(STDERR, 'The person who asked for change ' . $id . " no longer has an account, so it cannot be undone from here.\n");

        return 1;
    }

    $files = array_map(
        static fn (array $row): string => (string) $row['path'],
        $db->select('SELECT path FROM change_files WHERE change_id = ? ORDER BY path', [$id])
    );
    $who = trim((string) $change['display_name']) !== '' ? $change['display_name'] . ' (' . $change['email'] . ')' : (string) $change['email'];

    line('Change ' . $id . ': ' . \Webgentic\Local\Bridge\Handler::changeTitle((string) $change['title'], (string) $change['summary']));
    line('Asked by:  ' . $who);
    line('Published: ' . gmdate('Y-m-d H:i', (int) ($change['decided_at'] ?? $change['created_at'])) . ' UTC');
    line('Files:     ' . ($files === [] ? 'none recorded' : implode(', ', $files)));

    if (!$yes) {
        fwrite(STDOUT, 'Undo it? [y/N] ');
        $answer = strtolower(trim((string) fgets(STDIN)));

        if ($answer !== 'y' && $answer !== 'yes') {
            line('Nothing was changed.');

            return 1;
        }
    }

    // The verb wants a signed-in caller, so a session is made for this one call, for the person
    // who asked for the change, and removed straight after.
    $session = $app->sessions()->create((int) $change['user_id'], 'wgl undo');

    try {
        $reply = $app->handler()->handle('change.revert', [
            'token' => $session['token'], 'csrf' => $session['csrf'], 'change_id' => $id, 'ip' => 'command line',
        ]);
    } finally {
        $app->sessions()->destroy($session['token']);
    }

    if (!$reply['ok']) {
        if (($reply['data']['conflict'] ?? false) === true) {
            fwrite(STDERR, "Not undone: these files were edited on the site since the change, and putting it back would lose that:\n");

            foreach ((array) ($reply['data']['paths'] ?? []) as $path) {
                fwrite(STDERR, '  ' . $path . "\n");
            }

            fwrite(STDERR, "Nothing was changed.\n");

            return 1;
        }

        fwrite(STDERR, ($reply['error'] !== '' ? $reply['error'] : 'The undo failed.') . "\n");

        return 1;
    }

    $undo = $db->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$id]);
    line('Change ' . $id . ' is undone' . ($undo !== null && $undo['reverted_by'] !== null ? ' (recorded as change ' . $undo['reverted_by'] . ')' : '') . '.');

    foreach (array_merge((array) ($reply['data']['restored'] ?? []), (array) ($reply['data']['deleted'] ?? [])) as $path) {
        line('  ' . $path);
    }

    // What the site needs after its files change (its cache cleared): say when it did not run.
    $left = array_filter(
        (array) ($reply['data']['platform_commands'] ?? []),
        static fn (mixed $one): bool => is_array($one) && (($one['ran'] ?? false) !== true || ($one['exit'] ?? null) !== 0)
    );

    if ($left !== []) {
        line('The site cache was not cleared. If a page looks old, run:');

        foreach ($left as $one) {
            line('  ' . (string) ($one['command'] ?? ''));
        }
    }

    return 0;
}

/**
 * `wgl blame <path>[:line]`: which change wrote each line of a file.
 *
 * @param array<string, string|bool> $options
 */
function cmdBlame(array $options, string $configPath): int
{
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'json', 0], true)));
    $target = $options[0] ?? null;
    $json = isset($options['json']);

    // "--json file": the parser gives the word after a flag to the flag.
    if (is_string($options['json'] ?? null) && $target === null) {
        $target = $options['json'];
    } elseif (is_string($options['json'] ?? null)) {
        $unknown[] = 'json';
    }

    if ($unknown !== [] || !is_string($target) || $target === '') {
        fwrite(STDERR, "Usage: wgl blame <path>[:line] [--json]\n");

        return 2;
    }

    $app = App::fromConfigFile($configPath);
    $config = $app->config();
    $baseUrl = rtrim((string) $config->get('base_url', ''), '/');
    $basePath = trim((string) $config->get('base_path', ''), '/');
    $baseUrl = preg_match('#^https?://#i', $baseUrl) !== 1 ? '' : ($basePath === '' || str_ends_with($baseUrl, '/' . $basePath) ? $baseUrl : $baseUrl . '/' . $basePath);
    $root = $config->requireString('site_app_root');
    $blame = new Blame(
        $app->database(),
        \Webgentic\Local\Change\DenyList::forInstall($app->adapter(), $root, [$config->requireString('data_dir')]),
        $root,
        $baseUrl,
        (string) $config->get('agent_user', Installer::AGENT_USER)
    );
    [$path, $number] = Blame::splitTarget($target);

    try {
        $result = $number === null ? $blame->runs($path) : $blame->lineDetail($path, $number);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    if ($json) {
        line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return 0;
    }

    foreach ($number === null ? Blame::formatRuns($result) : Blame::formatDetail($result) as $row) {
        line($row);
    }

    return 0;
}
