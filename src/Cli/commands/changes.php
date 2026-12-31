<?php

/**
 * `wgl changes`: the record of changes at the terminal.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\App;

/**
 * The latest changes, as History lists them, for a developer on the server: number, state, when
 * (UTC), who asked, how many files, and the title. Read only.
 *
 *   --waiting          only the changes waiting for review (same as --state waiting)
 *   --state <list>     only these states, comma separated: waiting, published, rejected, undone, blocked
 *   --file <path>      only changes that touched that file; a path ending in / means everything under it
 *   --search <words>   only changes whose title, note or request holds those words
 *   --until <when>     asked on or before a day (same words as --since)
 *   --csv              the list as CSV for a spreadsheet
 *   --patch            with a change number: that change as a patch file
 *   --since <when>     asked on or after a day: 2026-12-01, today, yesterday, or 7d (seven days back)
 *   --by <email>       asked by one person (the email address, any case)
 *   --limit N          how many, 1 to 500, default 20
 *   --count            how many in each state instead of the list (honours --since, --by, --waiting)
 *   --json             one JSON value instead of text
 *   --id N, or N       one change in full; "#12", as History writes it, works too
 *
 * An option it does not know stops it with the list of those it does, so a typo never quietly
 * shows every change.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdChanges(array $options, string $configPath): int
{
    if (isset($options['help']) || (($options[0] ?? null) === '-h' && !isset($options[1]))) {
        foreach (changesHelpLines() as $helpLine) {
            line($helpLine);
        }

        return 0;
    }

    $known = ['config', 'instance', 'waiting', 'since', 'by', 'limit', 'count', 'json', 'id', 'state', 'file', 'search', 'until', 'csv', 'patch', 0];
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, $known, true)));

    if ($unknown !== []) {
        $name = $unknown[0];
        fwrite(STDERR, (is_int($name) ? 'One change at a time: ' . (string) $options[$name] . ' is one too many.' : 'wgl changes does not know --' . $name . '.')
            . "\nOptions: --waiting, --state <list>, --file <path>, --search <words>, --since <day|today|yesterday|7d>, --until <day|today|yesterday|7d>, --by <email>, --limit N, --count, --json, --csv, --patch, --id N (or just N), --help.\n");

        return 2;
    }

    $app = App::fromConfigFile($configPath);
    $idText = isset($options['id']) ? ($options['id'] === true ? '' : (string) $options['id']) : (isset($options[0]) ? (string) $options[0] : null);

    if (isset($options['patch']) && $idText === null) {
        fwrite(STDERR, "--patch needs a change number, for example: wgl changes 12 --patch\n");

        return 2;
    }

    if ($idText !== null) {
        if (!preg_match('/^#?([1-9]\d{0,9})$/', trim($idText), $match)) {
            fwrite(STDERR, '"' . $idText . "\" is not a change number. Use the number History shows, for example 12 or #12.\n");

            return 2;
        }

        if (isset($options['patch'])) {
            if (isset($options['json']) || isset($options['csv']) || isset($options['count'])) {
                fwrite(STDERR, "--patch prints a patch file, so it cannot be combined with --json, --csv or --count.\n");

                return 2;
            }

            return showChangePatch($app, (int) $match[1]);
        }

        if (isset($options['csv'])) {
            fwrite(STDERR, "--csv lists several changes, so it cannot be used with one change number.\n");

            return 2;
        }

        return showOneChange($app, (int) $match[1], isset($options['json']));
    }

    $limitText = isset($options['limit']) ? (string) $options['limit'] : '20';

    if (!preg_match('/^\d{1,4}$/D', $limitText) || (int) $limitText < 1 || (int) $limitText > 500) {
        fwrite(STDERR, '--limit takes a number from 1 to 500, not "' . $limitText . "\".\n");

        return 2;
    }

    if (isset($options['csv']) && isset($options['json'])) {
        fwrite(STDERR, "--csv and --json both set the format. Use one of them.\n");

        return 2;
    }

    if (isset($options['csv']) && isset($options['count'])) {
        fwrite(STDERR, "--csv lists changes, so it cannot be used with --count.\n");

        return 2;
    }

    $where = ['c.status <> ?'];
    $params = ['refused'];
    $requestSql = "(SELECT t.prompt FROM turns t WHERE t.conversation_id = c.conversation_id AND t.phase = 'plan' AND t.id <= c.turn_id ORDER BY t.id DESC LIMIT 1)";

    if (isset($options['waiting'])) {
        $where[] = 'c.status = ?';
        $params[] = 'proposed';
    }

    if (isset($options['state'])) {
        $words = ['waiting' => 'proposed', 'published' => 'applied', 'rejected' => 'rejected', 'undone' => 'reverted', 'blocked' => 'revert_conflict'];
        $wanted = [];
        $stateText = $options['state'] === true ? '' : (string) $options['state'];

        foreach (explode(',', $stateText) as $word) {
            $word = strtolower(trim($word));

            if (!isset($words[$word])) {
                fwrite(STDERR, '--state takes one or more of ' . implode(', ', array_keys($words)) . ', separated by commas, not "' . $stateText . "\".\n");

                return 2;
            }

            $wanted[$words[$word]] = true;
        }

        $where[] = 'c.status IN (' . implode(', ', array_fill(0, count($wanted), '?')) . ')';
        array_push($params, ...array_keys($wanted));
    }

    if (isset($options['file'])) {
        $path = $options['file'] === true ? '' : trim(str_replace('\\', '/', (string) $options['file']));
        $folder = str_ends_with($path, '/');

        while (str_starts_with($path, './') || str_starts_with($path, '/')) {
            $path = substr($path, str_starts_with($path, './') ? 2 : 1);
        }

        if ($path === '') {
            fwrite(STDERR, "--file takes a path, for example wp-content/themes/demo/style.css, or a folder ending in /.\n");

            return 2;
        }

        if ($folder) {
            $where[] = "EXISTS (SELECT 1 FROM change_files f2 WHERE f2.change_id = c.id AND f2.path LIKE ? ESCAPE '!')";
            $params[] = changesLikeEscape($path) . '%';
        } else {
            $where[] = 'EXISTS (SELECT 1 FROM change_files f2 WHERE f2.change_id = c.id AND f2.path = ?)';
            $params[] = $path;
        }
    }

    if (isset($options['search'])) {
        $words = $options['search'] === true ? '' : trim((string) $options['search']);

        if ($words === '') {
            fwrite(STDERR, "--search takes some words to look for, for example --search footer.\n");

            return 2;
        }

        $pattern = '%' . changesLikeEscape(strtolower($words)) . '%';
        $where[] = "(LOWER(COALESCE(c.title, '')) LIKE ? ESCAPE '!' OR LOWER(COALESCE(c.note, '')) LIKE ? ESCAPE '!' OR LOWER(COALESCE(" . $requestSql . ", '')) LIKE ? ESCAPE '!')";
        array_push($params, $pattern, $pattern, $pattern);
    }

    if (isset($options['since'])) {
        $since = changesSince((string) $options['since'], time());

        if ($since === null) {
            fwrite(STDERR, '--since takes a day (2026-12-01), today, yesterday, or a number of days back (7d), not "' . (string) $options['since'] . "\".\n");

            return 2;
        }

        $where[] = 'c.created_at >= ?';
        $params[] = $since;
    }

    if (isset($options['until'])) {
        $until = changesSince((string) $options['until'], time());

        if ($until === null) {
            fwrite(STDERR, '--until takes a day (2026-12-01), today, yesterday, or a number of days back (7d), not "' . (string) $options['until'] . "\".\n");

            return 2;
        }

        if (isset($since) && $since > $until) {
            fwrite(STDERR, "--since is after --until, so nothing could match. Put the earlier day in --since.\n");

            return 2;
        }

        $where[] = 'c.created_at < ?';
        $params[] = $until + 86400;
    }

    if (isset($options['by'])) {
        $by = trim((string) $options['by']);

        if ($by === '' || $by === '1') {
            fwrite(STDERR, "--by takes an email address, as `wgl user:list` shows it.\n");

            return 2;
        }

        $where[] = 'LOWER(u.email) = LOWER(?)';
        $params[] = $by;
    }

    $from = ' FROM changes c
           LEFT JOIN conversations v ON v.id = c.conversation_id
           LEFT JOIN users u ON u.id = v.user_id
          WHERE ' . implode(' AND ', $where);
    $states = [
        'proposed' => 'waiting',
        'applied' => 'published',
        'rejected' => 'rejected',
        'reverted' => 'undone',
        'revert_conflict' => 'undo blocked',
    ];

    if (isset($options['count'])) {
        $counts = [];

        foreach ($app->database()->select('SELECT c.status, COUNT(*) AS n' . $from . ' GROUP BY c.status', $params) as $row) {
            $state = $states[(string) $row['status']] ?? (string) $row['status'];
            $counts[$state] = ($counts[$state] ?? 0) + (int) $row['n'];
        }

        // The states in the order a person deals with them; any other after.
        $ordered = [];

        foreach (array_merge(array_values($states), array_keys($counts)) as $state) {
            if (isset($counts[$state]) && !isset($ordered[$state])) {
                $ordered[$state] = $counts[$state];
            }
        }

        if (isset($options['json'])) {
            line((string) json_encode((object) $ordered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return 0;
        }

        if ($ordered === []) {
            line('No changes.');

            return 0;
        }

        foreach ($ordered as $state => $n) {
            line(sprintf('%-12s %d', $state, $n));
        }

        line(sprintf('%-12s %d', 'total', array_sum($ordered)));

        return 0;
    }

    $rows = $app->database()->select(
        'SELECT c.id, c.status, c.title, c.note, c.created_at, c.decided_at, c.commit_hash, u.email, ' . $requestSql . ' AS request,
                (SELECT COUNT(*) FROM change_files f WHERE f.change_id = c.id) AS files' . $from . '
          ORDER BY c.id DESC LIMIT ' . (int) $limitText,
        $params
    );

    if (isset($options['json'])) {
        line((string) json_encode(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'state' => $states[(string) $row['status']] ?? (string) $row['status'],
            'title' => (string) ($row['title'] ?? ''),
            'asked_by' => $row['email'] === null ? null : (string) $row['email'],
            'files' => (int) $row['files'],
            'created_at' => gmdate('c', (int) $row['created_at']),
            'decided_at' => $row['decided_at'] === null ? null : gmdate('c', (int) $row['decided_at']),
            'commit' => $row['commit_hash'] === null ? null : (string) $row['commit_hash'],
            'request' => $row['request'] === null ? null : (string) $row['request'],
            'note' => $row['note'] === null || $row['note'] === '' ? null : (string) $row['note'],
        ], $rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 0;
    }

    if (isset($options['csv'])) {
        $cell = static function (string $value): string {
            if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
                $value = "'" . $value;
            }

            return preg_match('/[",\r\n]/', $value) === 1 ? '"' . str_replace('"', '""', $value) . '"' : $value;
        };
        $out = "id,state,asked_utc,asked_by,files,title\r\n";

        foreach ($rows as $row) {
            $out .= implode(',', array_map($cell, [
                (string) (int) $row['id'],
                $states[(string) $row['status']] ?? (string) $row['status'],
                gmdate('Y-m-d H:i', (int) $row['created_at']),
                (string) ($row['email'] ?? ''),
                (string) (int) $row['files'],
                (string) ($row['title'] ?? ''),
            ])) . "\r\n";
        }

        fwrite(STDOUT, $out);

        return 0;
    }

    if ($rows === []) {
        line(isset($options['waiting']) && count($where) === 2 ? 'Nothing is waiting for review.'
            : (count($where) === 1 ? 'No changes yet.' : 'No changes match.'));

        return 0;
    }

    line(sprintf('%-5s %-12s %-16s %-28s %-5s %s', 'id', 'state', 'asked (UTC)', 'by', 'files', 'title'));

    foreach ($rows as $row) {
        $title = (string) ($row['title'] ?? '');
        line(sprintf(
            '%-5d %-12s %-16s %-28s %-5d %s',
            (int) $row['id'],
            $states[(string) $row['status']] ?? (string) $row['status'],
            gmdate('Y-m-d H:i', (int) $row['created_at']),
            mb_strimwidth((string) ($row['email'] ?? '-'), 0, 28, '…'),
            (int) $row['files'],
            mb_strlen($title) > 70 ? mb_substr($title, 0, 69) . '…' : $title
        ));
    }

    return 0;
}

/** Escapes % _ and the escape character (!) so a typed word is matched as plain text by LIKE ... ESCAPE '!'. */
function changesLikeEscape(string $text): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
}

/** @return list<string> */
function changesHelpLines(): array
{
    return [
        'wgl changes: the latest changes, or one change in full. Read only.',
        '',
        'Usage: php bin/wgl changes [options]    or    php bin/wgl changes <N> [--json|--patch]',
        '',
        '  --waiting          Only the changes waiting for review (same as --state waiting).',
        '  --state <list>     Only these states, separated by commas: waiting, published, rejected, undone, blocked.',
        '  --file <path>      Only changes that touched that file. A path ending in / means everything under it.',
        '  --search <words>   Only changes whose title, note or request holds those words (any case).',
        '  --since <when>     Asked on or after a day: 2026-12-01, today, yesterday, or 7d (seven days back).',
        '  --until <when>     Asked on or before a day. Takes the same words as --since.',
        '  --by <email>       Asked by one person (the email address, any case).',
        '  --limit N          How many to list, 1 to 500. The default is 20.',
        '  --count            How many in each state, instead of the list.',
        '  --json             One JSON value instead of text.',
        '  --csv              The list as CSV for a spreadsheet. Not with --json or --count.',
        '  --id N, or N       One change in full. "#12", as History writes it, works too.',
        '  --patch            With a change number: print that change as a patch file.',
        '  --help, -h         This list.',
    ];
}

/**
 * `wgl changes N --patch`: the change as the patch file the interface offers to download. The
 * same code builds both. A change with nothing to give exits 1 with the interface's own words.
 */
function showChangePatch(App $app, int $id): int
{
    if ($app->database()->selectOne('SELECT id FROM changes WHERE id = ?', [$id]) === null) {
        fwrite(STDERR, 'There is no change ' . $id . ".\n");

        return 1;
    }

    try {
        fwrite(STDOUT, $app->handler()->patchText($id));
    } catch (\Webgentic\Local\Bridge\UserFacingException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    return 0;
}

/**
 * The start of `--since`, as a Unix time in UTC: a day (2026-12-01), today, yesterday, or a number
 * of days back (7d is midnight seven days before today). Null when the words are none of those.
 */
function changesSince(string $words, int $now): ?int
{
    $words = strtolower(trim($words));
    $today = intdiv($now, 86400) * 86400;

    if ($words === 'today') {
        return $today;
    }

    if ($words === 'yesterday') {
        return $today - 86400;
    }

    if (preg_match('/^(\d{1,4})d$/', $words, $match)) {
        return $today - (int) $match[1] * 86400;
    }

    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $words, $match) && checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
        return (int) gmmktime(0, 0, 0, (int) $match[2], (int) $match[3], (int) $match[1]);
    }

    return null;
}

/**
 * One change in full, for `wgl changes --id N`: its title, state, who asked and when, the words
 * it was asked with, its note, each file with what happened to it and how many lines, its commit,
 * and the link that opens it in the interface. Read only.
 */
function showOneChange(App $app, int $id, bool $json): int
{
    $db = $app->database();
    $change = $db->selectOne(
        'SELECT c.id, c.status, c.title, c.note, c.created_at, c.decided_at, c.commit_hash, c.turn_id, c.conversation_id, u.email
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

    $request = $change['turn_id'] === null ? null : $db->selectOne(
        'SELECT prompt FROM turns WHERE conversation_id = ? AND phase = ? AND id <= ? ORDER BY id DESC LIMIT 1',
        [(int) $change['conversation_id'], 'plan', (int) $change['turn_id']]
    );
    $operations = ['add' => 'new', 'modify' => 'changed', 'delete' => 'deleted'];
    $fileRows = $db->select('SELECT path, operation, lines_added, lines_removed FROM change_files WHERE change_id = ? ORDER BY path', [$id]);
    $files = array_map(static fn (array $row): string => (string) $row['path'], $fileRows);
    $fileChanges = array_map(static fn (array $row): array => [
        'path' => (string) $row['path'],
        'operation' => $operations[(string) $row['operation']] ?? (string) $row['operation'],
        'lines_added' => (int) $row['lines_added'],
        'lines_removed' => (int) $row['lines_removed'],
    ], $fileRows);
    $baseUrl = rtrim((string) $app->config()->get('base_url', ''), '/');
    $basePath = trim((string) $app->config()->get('base_path', ''), '/');
    $baseUrl = $basePath === '' || str_ends_with($baseUrl, '/' . $basePath) ? $baseUrl : $baseUrl . '/' . $basePath;
    $states = ['proposed' => 'waiting', 'applied' => 'published', 'rejected' => 'rejected', 'reverted' => 'undone', 'revert_conflict' => 'undo blocked', 'refused' => 'refused'];
    $out = [
        'id' => (int) $change['id'],
        'title' => (string) ($change['title'] ?? ''),
        'state' => $states[(string) $change['status']] ?? (string) $change['status'],
        'asked_by' => $change['email'] === null ? null : (string) $change['email'],
        'created_at' => gmdate('c', (int) $change['created_at']),
        'decided_at' => $change['decided_at'] === null ? null : gmdate('c', (int) $change['decided_at']),
        'request' => $request === null ? null : (string) $request['prompt'],
        'note' => $change['note'] === null || $change['note'] === '' ? null : (string) $change['note'],
        'files' => $files,
        'file_changes' => $fileChanges,
        'commit' => $change['commit_hash'] === null ? null : (string) $change['commit_hash'],
        'link' => preg_match('#^https?://#i', $baseUrl) ? $baseUrl . '/#change=' . (int) $change['id'] : null,
    ];

    if ($json) {
        line((string) json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 0;
    }

    line('Change ' . $out['id'] . ': ' . $out['title']);
    line('State:   ' . $out['state'] . ($out['decided_at'] !== null ? ' (' . gmdate('Y-m-d H:i', (int) $change['decided_at']) . ' UTC)' : ''));
    line('Asked:   ' . gmdate('Y-m-d H:i', (int) $change['created_at']) . ' UTC' . ($out['asked_by'] !== null ? ' by ' . $out['asked_by'] : ''));

    if ($out['request'] !== null) {
        line('Request: ' . preg_replace('/\s+/', ' ', $out['request']));
    }

    if ($out['note'] !== null) {
        line('Note:    ' . $out['note']);
    }

    if ($fileChanges === []) {
        line('Files:   none');
    }

    foreach ($fileChanges as $index => $file) {
        line(($index === 0 ? 'Files:   ' : '         ') . $file['path'] . ' (' . $file['operation']
            . ($file['lines_added'] + $file['lines_removed'] > 0 ? ', +' . $file['lines_added'] . ' -' . $file['lines_removed'] : '') . ')');
    }

    if ($out['commit'] !== null) {
        line('Commit:  ' . $out['commit'] . '  (git show ' . substr($out['commit'], 0, 12) . ' in the website folder)');
    }

    if ($out['link'] !== null) {
        line('Open:    ' . $out['link'] . '  (for the person who asked for it, signed in)');
    }

    return 0;
}
