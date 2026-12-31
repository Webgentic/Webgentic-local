<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * A report as people read it (report.md), as the next run reads it (findings.json), and the
 * evidence both stand on, in a folder of its own that no later run writes over:
 *
 *   <root>/YYYY-MM-DD-audit-home/report.md
 *                                findings.json
 *                                evidence/report.json, pages.json, checks.json, robots.txt
 */
final class Report
{
    /** What no reading of the site itself can tell. Said in every report, never counted as a pass. */
    public const NEVER_MEASURED = [
        'Positions, visits and searches: nothing here is connected to Search Console, Bing or your statistics. Search Console has them, free.',
        'Real visitors\' loading times (Core Web Vitals): the Search Console report has them. The Speed job says what a page weighs.',
        'Links, mentions and reviews on other websites, and your business profile on Google.',
        'What scripts add to a page after it loads: only the HTML the server sends was read.',
        'Whether the words answer what people search for: no check decides that. Read the page as a customer would.',
    ];

    private const TIERS = ['blocker' => 'Blockers', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low (tidy up, after everything above)'];

    /** One sentence, before any number. @param array<string, mixed> $r */
    public static function verdict(array $r): string
    {
        if ($r['read'] === 0) {
            return $r['asked'] === 0 ? 'No page was read, so nothing can be said about the site.' : 'The site could not be read, so nothing else can be said about it: ' . ($r['findings'][0]->evidence ?? 'no answer');
        }

        $alarms = array_values(array_filter($r['changes'], static fn (array $c): bool => $c['alarm']));

        if (($r['draft'] ?? null) !== null) {
            return self::draftVerdict($r, $alarms);
        }

        if ($alarms !== []) {
            return 'Since the last report, ' . Checks::count(count($alarms), 'change') . ' can take a page out of search. First: the ' . $alarms[0]['field'] . ' of ' . Audit::path($alarms[0]['url'])
                . ' went from "' . Checks::cut($alarms[0]['before'], 80) . '" to "' . Checks::cut($alarms[0]['after'], 80) . '". Was it meant?';
        }

        $worst = $r['findings'][0] ?? null;
        $serious = count(array_filter($r['findings'], static fn (Finding $f): bool => $f->tier === 'high'));

        return match (true) {
            $worst === null => 'Nothing was found that holds the pages read back.',
            $worst->tier === 'blocker' => $worst->issue . ' (' . Audit::path($worst->urls[0]) . '). Put that right first: nothing else matters until it is.',
            $worst->tier === 'high' => 'The main pages can be found. ' . Checks::count($serious, 'thing') . ' ' . ($serious === 1 ? 'holds' : 'hold') . ' the site back' . ($serious === 1 ? ': ' : ', first: ') . lcfirst($worst->issue) . ' (' . Audit::path($worst->urls[0]) . ').',
            default => 'Nothing serious holds the pages back. ' . Checks::count(count($r['findings']), 'smaller thing') . ' ' . (count($r['findings']) === 1 ? 'is' : 'are') . ' worth putting right.',
        };
    }

    /** What publishing would do to the page, in one sentence. @param array<string, mixed> $r @param list<array<string, mixed>> $alarms */
    private static function draftVerdict(array $r, array $alarms): string
    {
        // The sentence must not sound clean when part of the draft was not judged.
        $rest = $r['draft']['whole'] ? '' : ' Not all of the draft could be judged: see "Not measured".';

        if ($r['draft']['how'] === 'seen') {
            $worst = $r['findings'][0] ?? null;

            return ucfirst($r['draft']['visitors']) . '. ' . match (true) {
                $worst === null => 'Nothing was found in the page itself that would hold it back once it is published.',
                $worst->tier === 'blocker' => $worst->issue . '. Put that right before the page is published, or nobody will find it.',
                default => Checks::count(count($r['findings']), 'thing') . ' to put right before it is published, first: ' . lcfirst($worst->issue) . '.',
            } . $rest;
        }

        if ($alarms !== []) {
            return 'Published as it is, this draft can take the page out of search: the ' . $alarms[0]['field'] . ' goes from "' . Checks::cut($alarms[0]['before'], 80) . '" to "' . Checks::cut($alarms[0]['after'], 80) . '". Is it meant?' . $rest;
        }

        $new = array_values(array_filter($r['findings'], static fn (Finding $f): bool => in_array($f->check, $r['draft']['new'], true)));
        $old = count($r['findings']) - count($new);

        return ($new === [] ? 'This draft adds nothing that keeps the page from being found' . ($rest === '' ? '.' : ', in what could be judged.')
            : 'This draft adds ' . Checks::count(count($new), 'thing') . ' to put right first: ' . lcfirst($new[0]->issue) . '.')
            . ($old > 0 ? ' ' . Checks::count($old, 'thing') . ' below ' . ($old === 1 ? 'is' : 'are') . ' on the live page already.' : '') . $rest;
    }

    /** @param array<string, mixed> $r a report of Audit */
    public static function markdown(array $r): string
    {
        $day = gmdate('j F Y', $r['at']);
        $what = ['audit' => 'audit', 'page' => 'page check', 'monitor' => 'monthly check'][$r['mode']];
        $line = static fn (string $text): string => str_replace(['\\', '|', '[', ']', '`', '<', '>', "\n", "\r"], ['\\\\', '\\|', '\\[', '\\]', '\\`', '&lt;', '&gt;', ' ', ' '], $text);
        $score = $r['score'];
        $draft = $r['draft'] ?? null;
        $what = $draft === null ? $what : ($draft['change_id'] > 0 ? 'check of draft #' . $draft['change_id'] . ' before Publish' : 'check before it is published');
        $out = ['# SEO and AI search: ' . $line($r['mode'] === 'page' ? $r['target'] : $r['site']) . ' (' . $day . ', ' . $what . ')', '', '**Verdict:** ' . $line($r['verdict']), '', '## Do these first', ''];

        foreach (array_slice($r['findings'], 0, 3) as $i => $f) {
            $out[] = ($i + 1) . '. ' . $line($f->fix) . ' (' . $f->id . ': ' . $line(lcfirst($f->issue)) . '.) ' . self::who($f);
        }

        if ($r['findings'] === []) {
            $out[] = 'Nothing.';
        }

        $out = array_merge($out, ['', '## Scorecard', '', $score['total'] === null ? 'Not measured.' : 'Overall: ' . $score['total'] . '/100 (' . $score['band'] . ').' . ($score['cap'] !== '' ? ' ' . $score['cap'] : '')
            . ($score['left_out'] !== [] ? ' Not measured, and left out of the number: ' . lcfirst(implode(', ', $score['left_out'])) . '.' : ''),
            'It is for holding one report against the next. It promises no position and no visits.', '', '| Area | Score | What decided it |', '|---|---|---|']);

        foreach ($score['areas'] as $area) {
            $out[] = '| ' . $area['name'] . ' | ' . ($area['score'] ?? '-') . ' | ' . $line($area['why']) . ' |';
        }

        $out = array_merge($out, ['', '## What was checked', '', 'Main pages: ' . $line(implode(', ', array_map(Audit::path(...), $r['main']))) . '.',
            Checks::count($r['read'], 'page') . ' read of ' . $r['asked'] . ' asked for' . ($r['listed'] > 0 ? '; the sitemap lists ' . $r['listed'] : '') . '.'
            . ($r['mode'] === 'audit' && $r['listed'] > $r['read'] ? ' That is a sample: the main pages and some from each part of the site.' : ''),
            match ($draft['how'] ?? '') {
                'site' => 'The draft was read as the website shows it to you, signed in, and held against the live page a visitor gets.',
                'words' => 'The live page was read as a visitor gets it, with the new words of the draft put in.',
                'seen' => 'The page was read as you see it, signed in: ' . $draft['visitors'] . '.',
                default => 'Read the way a crawler that runs no scripts reads them, from the website\'s own server, signed in as nobody.',
            }, '', '## Findings']);

        foreach (self::TIERS as $tier => $name) {
            $mine = array_filter($r['findings'], static fn (Finding $f): bool => $f->tier === $tier);

            if ($mine === []) {
                continue;
            }

            array_push($out, '', '### ' . $name);

            foreach ($mine as $f) {
                array_push(
                    $out,
                    '',
                    '#### ' . $f->id . '. ' . $line($f->issue),
                    '',
                    '- **Evidence:** ' . $line($f->evidence),
                    ...(count($f->urls) > 1 ? ['- **Pages:** ' . $line(Checks::some(array_map(Audit::path(...), $f->urls), 30))] : []),
                    ...['- **Why it matters:** ' . $line($f->why), '- **Fix:** ' . $line($f->fix), '- **Confidence:** ' . ucfirst($f->confidence), '- **Verify:** ' . $line($f->verify),
                        '- **Status:** ' . $f->status . ($f->needsYes ? ', needs a yes' : '')]
                );
            }
        }

        if ($r['findings'] === []) {
            array_push($out, '', 'None.');
        }

        if ($r['since'] !== null || in_array($draft['how'] ?? '', ['site', 'words'], true)) {
            array_push($out, '', $r['since'] === null ? '## What the draft changes' : '## Changed since ' . gmdate('j F Y', $r['since']), '');
            array_push($out, ...($r['changes'] === [] ? ['Nothing that was compared.'] : ['| Page | What | Before | ' . ($r['since'] === null ? 'After Publish' : 'Now') . ' | |', '|---|---|---|---|---|',
                ...array_map(static fn (array $c): string => '| ' . $line(Audit::path($c['url'])) . ' | ' . $c['field'] . ' | ' . $line($c['before']) . ' | ' . $line($c['after']) . ' | ' . ($c['alarm'] ? 'Was it meant?' : '') . ' |', $r['changes'])]));
        }

        if ($r['since'] !== null) {
            array_push($out, '', '## Put right since then', '');
            array_push($out, ...($r['gone'] === [] ? ['Nothing.'] : array_map(static fn (Finding $f): string => '- ' . $line($f->issue) . ' (it was ' . $line($f->evidence) . ')', $r['gone'])));
        }

        $asks = array_filter($r['findings'], static fn (Finding $f): bool => $f->needsYes);
        array_push($out, '', '## Needs a decision', '');
        array_push($out, ...($asks === [] ? ['Nothing.'] : array_map(static fn (Finding $f): string => '- ' . $f->id . ': ' . $line($f->fix), array_values($asks))));
        array_push($out, '', '## To confirm (facts nobody should guess)', '');
        array_push($out, ...($r['confirm'] === [] ? ['Nothing.'] : array_map(static fn (string $one): string => '- TO CONFIRM: ' . $line($one), $r['confirm'])));
        array_push($out, '', '## Also seen', '', ...array_map(static fn (string $one): string => '- ' . $line($one), $r['notes']));
        array_push($out, '', '## Not measured', '', ...array_map(static fn (string $one): string => '- ' . $line($one), $r['unknowns']));
        array_push($out, '', '## Next check', '', $draft !== null ? 'After it is published: check the live page.' : 'About ' . gmdate('j F Y', self::monthAfter($r['at'])) . ', against this report, with `wgl seo monitor`.', '');

        return implode("\n", $out);
    }

    /** The same day next month, or the last day of a shorter one: never the month after it. */
    public static function monthAfter(int $at): int
    {
        $day = (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone('UTC'));
        $next = $day->modify('first day of next month');

        return $next->setDate((int) $next->format('Y'), (int) $next->format('n'), min((int) $day->format('j'), (int) $next->format('t')))->getTimestamp();
    }

    public static function who(Finding $f): string
    {
        return ($f->who === 'draft' ? 'Webgentic can write it as a draft.' : 'It is set on the server or in your CMS.') . ($f->needsYes ? ' Needs a yes: yes.' : ' Needs a yes: no.');
    }

    /**
     * Write a report into a folder of its own.
     *
     * @param array<string, mixed> $r
     * @return string the folder
     */
    public static function save(array $r, string $root): string
    {
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new \RuntimeException('The folder for SEO reports could not be made: ' . $root);
        }

        $words = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($r['mode'] === 'page' ? Audit::path($r['target']) : '')), '-');
        $name = gmdate('Y-m-d', $r['at']) . '-' . $r['mode'] . '-' . (substr($words, 0, 40) ?: ($r['mode'] === 'page' ? 'home' : 'site'))
            . (($r['draft']['change_id'] ?? 0) > 0 ? '-draft-' . $r['draft']['change_id'] : '');
        $folder = $root . '/' . $name;

        // mkdir decides, so two runs that end together cannot share a folder.
        for ($i = 2; !@mkdir($folder, 0700); $i++) {
            if ($i > 1000 || !is_dir($folder)) {
                throw new \RuntimeException('The report could not be saved in ' . $root);
            }

            $folder = $root . '/' . $name . '-' . $i;
        }

        mkdir($folder . '/evidence', 0700);
        $json = static fn (mixed $value): string => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
        $list = static fn (array $findings): array => array_map(static fn (Finding $f): array => $f->toArray(), $findings);
        $files = [
            'evidence/pages.json' => $json(['at' => $r['at'], 'mode' => $r['mode'], 'site' => $r['site'], 'whole' => $r['whole'], 'main' => $r['main'], 'planned' => $r['planned'], 'pages' => $r['pages']]),
            'evidence/checks.json' => $json($r['results']),
            'evidence/robots.txt' => $r['robots'],
            'evidence/report.json' => $json([
                'gone' => $list($r['gone']), 'findings' => $list($r['findings']),
            ] + array_diff_key($r, array_flip(['results', 'pages', 'robots', 'past']))),
            'findings.json' => $json($list(array_merge($r['findings'], $r['gone'], $r['past']))),
            // Last: a folder with a report.md in it is a whole one.
            'report.md' => self::markdown($r),
        ];

        foreach ($files as $file => $text) {
            if (@file_put_contents($folder . '/' . $file, $text) !== strlen($text)) {
                throw new \RuntimeException('The report could not be written to ' . $folder . '. Is the disk full?');
            }

            @chmod($folder . '/' . $file, 0600);
        }

        return $folder;
    }

    /**
     * A saved report, as a monitor run holds itself against it. Null when it is not whole.
     *
     * @return ?array{at: int, mode: string, whole: bool, main: list<string>, planned: list<string>, pages: list<array<string, mixed>>, findings: list<array<string, mixed>>}
     */
    public static function load(string $folder): ?array
    {
        $kept = is_file($folder . '/report.md') ? json_decode((string) @file_get_contents($folder . '/evidence/pages.json'), true) : null;
        $findings = json_decode((string) @file_get_contents($folder . '/findings.json'), true);

        if (!is_array($kept) || !is_array($kept['pages'] ?? null) || !is_array($findings)) {
            return null;
        }

        $strings = static fn (string $key): array => array_values(array_filter((array) ($kept[$key] ?? []), 'is_string'));

        return ['at' => (int) ($kept['at'] ?? 0), 'mode' => (string) ($kept['mode'] ?? ''), 'whole' => ($kept['whole'] ?? false) === true, 'main' => $strings('main'), 'planned' => $strings('planned'), 'pages' => array_values(array_filter($kept['pages'], 'is_array')), 'findings' => array_values(array_filter($findings, 'is_array'))];
    }

    /**
     * The newest report of the site (an audit or a monthly check), or ''.
     *
     * @param bool $whole only one that read all it set out to read, for the next to be held against
     */
    public static function latest(string $root, bool $whole = true): string
    {
        $best = '';
        $at = -1;

        foreach (preg_grep('/^\d{4}-\d\d-\d\d-(?:audit|monitor)-/', is_dir($root) ? scandir($root) ?: [] : []) ?: [] as $name) {
            $folder = $root . '/' . $name;
            $kept = self::load($folder);

            if ($kept !== null && $kept['at'] >= $at && ($kept['whole'] || !$whole)) {
                [$best, $at] = [$folder, $kept['at']];
            }
        }

        return $best;
    }
}
