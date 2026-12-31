<?php

/**
 * `notify`, `report`, `improve`, `proof`, `seo` and `propose`: work on the site beyond one
 * request.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\App;

// -------------------------------------------------------------------------- plumbing --

/**
 * Where the owner's notifications go: a Slack, Teams or Discord incoming-webhook address, or any
 * https address that takes JSON. Set here and nowhere else, so a browser can never point the
 * daemon's requests at another address.
 *
 *   wgl notify                 show the address (host only) and how many messages are waiting
 *   wgl notify <address>       send messages there from now on
 *   wgl notify off             stop sending, and drop anything waiting
 *   wgl notify --test          send one test message now and say what happened
 *
 * @param array<string|int, string|bool> $options
 */
function cmdNotify(array $options, string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $handler = $app->handler();
    $value = $options[0] ?? null;

    if (isset($options['test'])) {
        $result = $handler->testNotify();

        if ($result['ok']) {
            line('Sent. Check the channel for the test message.');

            return 0;
        }

        fwrite(STDERR, 'Not sent: ' . ($result['error'] !== '' ? $result['error'] : 'the address answered ' . $result['status']) . "\n");

        return 1;
    }

    if (is_string($value) && $value !== '') {
        $why = $handler->setNotifyAddress(strtolower($value) === 'off' ? '' : $value);

        if ($why !== '') {
            fwrite(STDERR, $why . "\n");

            return 1;
        }

        line(strtolower($value) === 'off'
            ? 'Notifications stopped.'
            : 'Notifications go to ' . $handler->notifyState()['to'] . '. Send a test with: wgl notify --test');

        return 0;
    }

    $state = $handler->notifyState();

    if ($state['url'] === '') {
        line('Notifications are off. Turn them on with: wgl notify <webhook address>');

        return 0;
    }

    line('Notifications go to ' . $state['to'] . '. Waiting to send: ' . $state['waiting'] . '.');

    return 0;
}

/**
 * The month's report as a web page to print or send: every change published, undone or turned
 * down that month, by everyone.
 *
 *   wgl report                         last month, saved in the current folder
 *   wgl report --month 2026-11         that month
 *   wgl report --out /tmp/report.html  saved there
 *
 * @param array<string|int, string|bool> $options
 */
function cmdReport(array $options, string $configPath): int
{
    $month = is_string($options['month'] ?? null) ? $options['month'] : gmdate('Y-m', strtotime('first day of last month'));

    if (preg_match('/^\d{4}-\d{2}$/D', $month) !== 1) {
        fwrite(STDERR, "--month takes a year and month, like 2026-11.\n");

        return 1;
    }

    $app = App::fromConfigFile($configPath);
    $report = $app->handler()->monthReport($month);
    $out = is_string($options['out'] ?? null) ? $options['out'] : getcwd() . '/' . $report['name'];

    if (file_put_contents($out, $report['html']) === false) {
        fwrite(STDERR, 'Could not write ' . $out . "\n");

        return 1;
    }

    line($report['count'] . ' change' . ($report['count'] === 1 ? '' : 's') . ' in ' . $month . '. Saved to ' . $out);

    return 0;
}

/**
 * `wgl improve [skill] [--page /path] [--json]`: the skills of this install, or one of them run here
 * and now: the AI looks at the site and says what to do. Nothing on the site is changed.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdImprove(array $options, string $configPath): int
{
    $handler = App::fromConfigFile($configPath)->handler();

    // The service started this one, and reads how it goes from the database.
    if (isset($options['worker'])) {
        $handler->runImprove((int) $options['worker']);

        return 0;
    }

    $skill = is_string($options[0] ?? null) ? $options[0] : '';

    try {
        if ($skill === '') {
            foreach ($handler->improveSkills() as $one) {
                line(str_pad($one['id'], 14) . $one['about'] . ($one['last'] === null ? '' : "\n" . str_repeat(' ', 14) . 'Last: ' . gmdate('j M Y', $one['last']['at']) . '. ' . $one['last']['headline']));
            }

            line("\nRun one with: php bin/wgl improve <name> [--page /path]");

            return 0;
        }

        $shown = $handler->improveNow($skill, is_string($options['page'] ?? null) ? $options['page'] : '');
    } catch (\Webgentic\Local\Bridge\UserFacingException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 2;
    }

    if (isset($options['json'])) {
        line((string) json_encode($shown, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return isset($shown['report']) ? 0 : 2;
    }

    if (!isset($shown['report'])) {
        fwrite(STDERR, $shown['run']['error'] . "\n");

        return 2;
    }

    line($shown['report']['headline']);
    line($shown['report']['summary']);

    foreach ($shown['report']['findings'] as $i => $finding) {
        line("\n" . ($i + 1) . '. [' . $finding['severity'] . '] ' . $finding['title']);
        line('   ' . $finding['why']);
        line('   ' . ($finding['who'] === 'ai' ? 'Fix: ' : 'For you: ') . $finding['fix']);
    }

    return 0;
}

/** `wgl proof --worker <id>`: the second look at a change, started by the service. @param array<string|int, string|bool> $options */
function cmdProof(array $options, string $configPath): int
{
    if (!isset($options['worker'])) {
        fwrite(STDERR, "The service runs this by itself for each change the AI makes.\n");

        return 2;
    }

    App::fromConfigFile($configPath)->handler()->runProof((int) $options['worker']);

    return 0;
}

/**
 * `wgl seo [audit|page <address>|monitor]`: can the site be found, and what is in the way? Reads
 * the site's own pages as a visitor would and writes a report. Nothing on the site is changed.
 *
 * Exits 0 when the site was read, whatever was found, and 2 when it could not be.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdSeo(array $options, string $configPath): int
{
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'main', 'json', 0, 1], true)));
    $mode = $options[0] ?? '';
    // `--json page /prices` reads as one option with a value: the value is the next word.
    $json = isset($options['json']);

    if (
        $unknown !== [] || !in_array($mode, ['', 'audit', 'page', 'monitor'], true) || is_string($options['json'] ?? null)
        || (isset($options['main']) && ($mode !== 'audit' || !is_string($options['main']))) || ($mode === 'page') !== isset($options[1])
    ) {
        fwrite(STDERR, "Usage: wgl seo [audit [--main /page,/page] | page <address> | monitor] [--json]\n");

        return 2;
    }

    $handler = App::fromConfigFile($configPath)->handler();

    $shown = $mode !== '' && !$json && stream_isatty(STDERR);

    try {
        $report = $mode === '' ? $handler->lastSeoReport() : $handler->runSeo(
            $mode,
            (string) ($options[1] ?? ''),
            array_values(array_filter(array_map('trim', explode(',', (string) ($options['main'] ?? ''))))),
            $shown ? static function (int $done, int $total): void {
                fwrite(STDERR, "\r" . $done . ' of ' . $total . ' read');
            } : null
        );
    } catch (\Webgentic\Local\Bridge\UserFacingException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 2;
    } finally {
        $shown && fwrite(STDERR, "\r\033[K");
    }

    $exit = $mode !== '' && $report['read'] === 0 ? 2 : 0;

    if ($json) {
        // null when there is no report yet.
        line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return $exit;
    }

    if ($report === null) {
        line('There is no SEO report yet. Make one with: php bin/wgl seo audit');

        return 0;
    }

    line($report['verdict']);

    foreach (array_slice($report['findings'], 0, 3) as $i => $finding) {
        line(($i === 0 ? "\n" : '') . '  ' . ($i + 1) . '. ' . $finding['fix'] . ($finding['needs_yes'] ? ' (your decision)' : ''));
        line('     ' . $finding['evidence']);
    }

    line();
    line(($report['score']['total'] === null ? '' : 'Score ' . $report['score']['total'] . ' of 100, for holding against the next report. ') . count($report['findings']) . ' found on ' . $report['read'] . ' page' . ($report['read'] === 1 ? '' : 's') . ', ' . gmdate('j F Y', $report['at']) . '.');
    line('The whole report: ' . $report['folder'] . '/report.md');

    return $exit;
}

/**
 * `wgl propose <file|->`: a patch file becomes a waiting change. Review and Publish stay in the
 * interface; nothing here can put it on the site.
 *
 * @param array<string, string|bool> $options
 */
function cmdPropose(array $options, string $configPath): int
{
    $unknown = array_values(array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'name', 'user', 0], true)));
    $file = $options[0] ?? null;

    if ($unknown !== [] || !is_string($file) || $file === '' || ($options['name'] ?? '') === true || ($options['user'] ?? '') === true) {
        fwrite(STDERR, "Usage: wgl propose <file.patch|-> [--name <title>] [--user <email>]\n");

        return 2;
    }

    $patch = $file === '-' ? stream_get_contents(STDIN) : (is_file($file) && is_readable($file) ? file_get_contents($file) : false);

    if (!is_string($patch)) {
        fwrite(STDERR, $file . ' could not be read by the account this runs as. Send it on standard input instead: wgl propose - < ' . basename($file) . "\n");

        return 1;
    }

    try {
        $made = App::fromConfigFile($configPath)->handler()->proposePatch(
            (string) ($options['user'] ?? ''),
            (string) ($options['name'] ?? ($file === '-' ? '' : basename($file))),
            $patch
        );
    } catch (\Webgentic\Local\Bridge\UserFacingException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    line('Change #' . $made['change_id'] . ' is waiting for ' . $made['for'] . ' to review: ' . $made['title']);

    foreach ($made['files'] as $path) {
        line('  ' . $path);
    }

    line($made['link'] !== '' ? $made['link'] : 'Open Webgentic to review and publish it.');

    return 0;
}
