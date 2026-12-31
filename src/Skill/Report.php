<?php

declare(strict_types=1);

namespace Webgentic\Local\Skill;

/**
 * What the AI answered, made into a report the interface can trust the shape of.
 *
 * The AI writes the words and the judgement. This class decides what is kept: every field has a
 * type and a length, a picture must be one that was really taken, and a number that is said to be
 * measured must be in what was measured. A report is data from here on, never markup.
 */
final class Report
{
    public const FINDINGS_MAX = 14;

    private const SEVERITY = ['high', 'medium', 'low'];
    private const EFFORT = ['small', 'medium', 'large'];

    /** The parts of "what the business is", in the order they are shown and told to the AI. */
    public const PROFILE = [
        'name' => 'Name',
        'what' => 'What it does',
        'offers' => 'What it offers',
        'audience' => 'Who it is for',
        'different' => 'What sets it apart',
        'goals' => 'What the website should achieve',
        'voice' => 'How it speaks',
        'look' => 'How it looks',
        'pages' => 'The pages that matter',
        'careful' => 'Be careful with',
        'ask' => 'Questions for you',
    ];

    /** Google's published limits for a page load, and what each means to a visitor. [name, good, poor, unit] */
    private const LOAD = [
        'lcp' => ['Main content appears', 2500, 4000, 'ms'],
        'fcp' => ['First thing appears', 1800, 3000, 'ms'],
        'tbt' => ['Busy, does not react', 200, 600, 'ms'],
        'cls' => ['Things jump', 0.1, 0.25, ''],
        'ttfb' => ['Server answers', 800, 1800, 'ms'],
    ];

    /**
     * The JSON object in an answer, or null. The AI is asked for nothing else; a sentence before
     * it or a code fence around it does no harm.
     *
     * @return ?array<string, mixed>
     */
    public static function find(string $text): ?array
    {
        $from = strpos($text, '{');
        $to = strrpos($text, '}');

        if ($from === false || $to === false || $to < $from) {
            return null;
        }

        $data = json_decode(substr($text, $from, $to - $from + 1), true, 24);

        return is_array($data) && !array_is_list($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $raw what the AI answered
     * @param list<string> $pictures the names of the pictures that were taken
     * @param list<array{float, string}> $numbers every number in the evidence, see numbers()
     * @return array<string, mixed>
     */
    public static function clean(array $raw, array $pictures, array $numbers): array
    {
        $findings = [];
        $used = [];

        foreach (self::rows($raw['findings'] ?? null) as $one) {
            $title = self::words($one['title'] ?? '', 140);

            if ($title === '' || count($findings) >= self::FINDINGS_MAX) {
                continue;
            }

            $key = self::key(is_string($one['key'] ?? null) && trim($one['key']) !== '' ? $one['key'] : $title);

            for ($n = 2, $base = $key; isset($used[$key]); $n++) {
                $key = $base . '-' . $n;
            }

            $used[$key] = true;
            $facts = [];
            $known = true;

            foreach (array_slice(self::rows($one['facts'] ?? null), 0, 3) as $fact) {
                $value = self::words($fact['value'] ?? '', 60);

                if ($value !== '') {
                    $seen = self::isIn($value, $numbers);
                    $known = $known && $seen;
                    $facts[] = ['label' => self::words($fact['label'] ?? '', 90), 'value' => $value, 'target' => self::words($fact['target'] ?? '', 80), 'measured' => $seen];
                }
            }

            $who = ($one['who'] ?? '') === 'you' ? 'you' : 'ai';
            $fix = self::words($one['fix'] ?? '', 700);
            $request = self::words($one['request'] ?? '', 900, false, true);
            $picture = is_string($one['picture'] ?? null) ? basename($one['picture']) : '';
            $findings[] = [
                'key' => $key,
                'title' => $title,
                'why' => self::words($one['why'] ?? '', 320),
                'severity' => self::severity($one['severity'] ?? ''),
                'effort' => self::oneOf($one['effort'] ?? '', self::EFFORT, 'medium'),
                'area' => self::words($one['area'] ?? '', 30),
                'page' => self::path($one['page'] ?? ''),
                'facts' => $facts,
                'evidence' => self::words($one['evidence'] ?? '', 700, false, true),
                'picture' => in_array($picture, $pictures, true) ? $picture : '',
                'fix' => $fix,
                'who' => $who,
                'request' => $who === 'ai' ? ($request !== '' ? $request : $fix) : '',
                'steps' => $who === 'you' ? self::list($one['steps'] ?? null, 6, 300) : [],
                // Said to be measured, but not in what was measured: then it is a judgement.
                'sure' => $facts !== [] && $known ? 'measured' : self::oneOf($one['sure'] ?? '', ['seen', 'judged'], 'judged'),
            ];
        }

        // The AI's own order is kept inside each level: it was asked to put the first thing first.
        $place = array_flip(self::SEVERITY);
        usort($findings, static fn (array $a, array $b): int => $place[$a['severity']] <=> $place[$b['severity']]);

        $google = is_array($raw['google'] ?? null) ? $raw['google'] : [];
        $profile = [];

        foreach (is_array($raw['profile'] ?? null) ? array_intersect_key($raw['profile'], self::PROFILE) : [] as $field => $value) {
            $text = is_array($value)
                ? implode("\n", array_map(static fn (string $line): string => '- ' . $line, self::list($value, 12, 300)))
                : self::words($value, 1200, true);

            if ($text !== '') {
                $profile[$field] = $text;
            }
        }

        return [
            'headline' => self::words($raw['headline'] ?? '', 160),
            'summary' => self::words($raw['summary'] ?? '', 600),
            'good' => self::list($raw['good'] ?? null, 5, 200),
            'findings' => $findings,
            'fixed' => array_values(array_unique(array_map(self::key(...), self::list($raw['fixed'] ?? null, 30, 80)))),
            'unknowns' => self::list($raw['unknowns'] ?? null, 5, 240),
            'google' => ['title' => self::words($google['title'] ?? '', 120, false, true), 'description' => self::words($google['description'] ?? '', 300, false, true)],
            'profile' => array_replace(array_intersect_key(array_fill_keys(array_keys(self::PROFILE), ''), $profile), $profile),
            'ideas' => array_slice(array_values(array_filter(array_map(static fn (array $idea): array => [
                'title' => self::words($idea['title'] ?? '', 90), 'request' => self::words($idea['request'] ?? '', 700, false, true),
            ], self::rows($raw['ideas'] ?? null)), static fn (array $idea): bool => $idea['title'] !== '' && $idea['request'] !== '')), 0, 8),
        ];
    }

    /**
     * Whether an answer is a report at all: what it is missing, in words for the AI, or ''.
     *
     * @param array<string, mixed> $report as clean() gives it
     */
    public static function missing(array $report, bool $discovery): string
    {
        return match (true) {
            $report['headline'] === '' => 'it has no "headline"',
            $discovery && count($report['profile']) < 5 => 'its "profile" is not filled in',
            !$discovery && $report['findings'] === [] && $report['good'] === [] => 'it has neither "findings" nor "good"',
            default => '',
        };
    }

    /**
     * Hold a report against the one before it: which findings are new, which are still there, and
     * which the AI looked for and says are gone.
     *
     * @param array<string, mixed> $report
     * @param list<array{key: string, title: string}> $before the findings of the last report
     * @return array<string, mixed>
     */
    public static function compare(array $report, array $before): array
    {
        $titles = array_column($before, 'title', 'key');

        foreach ($report['findings'] as $i => $finding) {
            $report['findings'][$i]['since'] = $before === [] ? '' : (isset($titles[$finding['key']]) ? 'still' : 'new');
        }

        $now = array_column($report['findings'], 'key');
        $report['fixed'] = array_values(array_map(
            static fn (string $key): array => ['key' => $key, 'title' => $titles[$key]],
            array_filter($report['fixed'], static fn (string $key): bool => isset($titles[$key]) && !in_array($key, $now, true))
        ));

        return $report;
    }

    /**
     * The measured loads as a table a person can read, against Google's published limits.
     *
     * @param list<array<string, mixed>> $looks the pages as the browser saw them
     * @return list<array{page: string, view: string, rows: list<array{name: string, value: string, target: string, state: string}>, weight: string}>
     */
    public static function measures(array $looks): array
    {
        $out = [];

        foreach ($looks as $look) {
            $load = is_array($look['facts']['load'] ?? null) ? $look['facts']['load'] : [];
            $rows = [];

            foreach (self::LOAD as $name => [$label, $good, $poor, $unit]) {
                $value = $load[$name] ?? null;

                if (!is_int($value) && !is_float($value)) {
                    continue;
                }

                $rows[] = [
                    'name' => $label,
                    // Rounded away from a pass it did not make: never "2.5 s, good is up to 2.5 s" said of a miss.
                    'value' => $value > $good && self::amount((float) $value, $unit) === self::amount((float) $good, $unit)
                        ? self::amount((float) $value, $unit, 2) : self::amount((float) $value, $unit),
                    'target' => self::amount((float) $good, $unit),
                    'state' => $value <= $good ? 'good' : ($value <= $poor ? 'fair' : 'poor'),
                ];
            }

            if ($rows !== []) {
                $bytes = (float) ($look['facts']['weight']['bytes'] ?? 0);
                $out[] = [
                    'page' => self::path($look['url'] ?? ''),
                    'view' => (string) ($look['view'] ?? ''),
                    'rows' => $rows,
                    'weight' => $bytes <= 0 ? '' : ($bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : number_format($bytes / 1024) . ' KB'),
                ];
            }
        }

        return $out;
    }

    private static function amount(float $value, string $unit, int $places = 1): string
    {
        // More places are asked for when rounding would hide a miss: then it is rounded up.
        if ($unit !== 'ms') {
            return (string) ($places > 1 ? ceil(round($value * 1000, 6)) / 1000 : round($value, 2));
        }

        return $value >= 1000
            ? rtrim(rtrim(number_format($places > 1 ? ceil($value / 10) / 100 : $value / 1000, $places, '.', ''), '0'), '.') . ' s'
            : ($places > 1 ? ceil($value) : round($value)) . ' ms';
    }

    /**
     * Every number in what was gathered, with what it is: a time in milliseconds, a size in bytes,
     * a per cent, one read out of words with no unit known here, or just a number. In words the unit
     * beside a number says which: "It took 3 s" is a time, and never the proof of "3 MB". What words say
     * of a time or a size is kept apart from a measured one: it is not the proof of "3000 links" either.
     *
     * @return list<array{float, string}>
     */
    public static function numbers(mixed $evidence): array
    {
        $out = [];
        $read = static function (mixed $value, string $kind) use (&$read, &$out): void {
            if (is_array($value)) {
                foreach ($value as $key => $one) {
                    $read($one, match (true) {
                        is_int($key) => $kind,
                        preg_match('/^(ttfb|fcp|lcp|tbt|ms|dom_ready|loaded)$|_ms$/', $key) === 1 => 'time',
                        preg_match('/^(bytes|by_type)$|_bytes$/', $key) === 1 => 'size',
                        // The parts of a weight have names of their own: script, image, font.
                        default => $kind === 'size' ? 'size' : '',
                    });
                }
            } elseif (is_int($value) || is_float($value)) {
                $out[$value . ' ' . $kind] = [(float) $value, $kind];
            } elseif (is_string($value) && strlen($value) < 4000 && preg_match_all('/(\d{1,3}(?:,\d{3})++(?:\.\d++)?|\d++,\d{1,2}(?![\d,.])|\d++(?:\.\d++)?)' . self::UNIT . '/i', $value, $m, PREG_SET_ORDER) > 0) {
                foreach (array_slice($m, 0, 200) as $one) {
                    [$times, $kind] = match (self::unit($one[2] ?? '')) {
                        'ms' => [1, 'said time'],
                        's' => [1000, 'said time'],
                        'kb' => [1024, 'said size'],
                        'mb' => [1048576, 'said size'],
                        'gb' => [1073741824, 'said size'],
                        '%' => [1, '%'],
                        default => [1, 'words'],
                    };
                    $number = self::number($one[1]) * $times;
                    $out[$number . ' ' . $kind] = [$number, $kind];
                }
            }
        };
        $read($evidence, '');

        return array_values($out);
    }

    /** 1,240 is a thousand; 1,24 is written so in half of Europe and is read as it stands. */
    private static function number(string $written): float
    {
        return (float) str_replace(',', '.', (string) preg_replace('/,(?=\d{3}(?:\D|$))/', '', $written));
    }

    /** A unit that may stand after a number, for a pattern with /i. */
    private const UNIT = '(?:\s*(ms|milliseconds?|s|sec|seconds?|kb|mb|gb|%|per cent|percent)(?![a-z]))?';

    /** One name for each way of writing a unit; '' for none. */
    private static function unit(string $written): string
    {
        return match (strtolower($written)) {
            'ms', 'millisecond', 'milliseconds' => 'ms',
            's', 'sec', 'second', 'seconds' => 's',
            '%', 'per cent', 'percent' => '%',
            default => strtolower($written),
        };
    }

    /**
     * Whether each number in a claim is in the evidence, as it stands or in the unit the claim gives
     * it: 6012 ms as 6.0 s, 1992294 bytes as 1.9 MB. A claim with no number in it is not a measured
     * one. This shows that a number was not made up, and no more.
     *
     * @param list<array{float, string}> $numbers see numbers()
     */
    public static function isIn(string $claim, array $numbers): bool
    {
        // The number is taken whole (++), so that "1440px" is 1440 with no unit known here, never 144.
        if (preg_match_all('/(\d++(?:[.,]\d++)*+)' . self::UNIT . '/i', $claim, $m, PREG_SET_ORDER) < 1) {
            return false;
        }

        foreach ($m as $one) {
            $said = $one[1];
            // By what each number may be divided, for each thing it can be.
            $by = match (self::unit($one[2] ?? '')) {
                'ms' => ['time' => [1], 'said time' => [1]],
                's' => ['time' => [1000], 'said time' => [1000]],
                'kb' => ['size' => [1000, 1024], 'said size' => [1000, 1024]],
                'mb' => ['size' => [1000000, 1048576], 'said size' => [1000000, 1048576]],
                'gb' => ['size' => [1000000000, 1073741824], 'said size' => [1000000000, 1073741824]],
                '%' => ['%' => [1], '' => [1, 0.01]],
                default => ['words' => [1], '' => [1], 'size' => [1]],
            };
            // 1,240 is a thousand; 1,24 is written so in half of Europe and is read as it stands.
            $said = (string) preg_replace('/,(?=\d{3}(?:\D|$))/', '', $said);
            $said = str_replace(',', '.', $said);
            $places = strlen(ltrim((string) strrchr($said, '.'), '.'));
            $value = (float) $said;
            $found = false;

            foreach ($numbers as [$number, $kind]) {
                foreach ($by[$kind] ?? [] as $one) {
                    if (abs(round($number / $one, $places) - $value) < 0.000001) {
                        $found = true;
                        break 2;
                    }
                }
            }

            if (!$found) {
                return false;
            }
        }

        return true;
    }

    /**
     * Words the AI wrote, as plain text: one line unless $lines, no Markdown bold, and no long
     * dashes or runs of dots. $exact keeps the dashes and dots: a request or a proof quotes the
     * website, and "Boilers - Acme" with another dash is a heading that is not on it.
     */
    public static function words(mixed $value, int $max, bool $lines = false, bool $exact = false): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        $text = mb_scrub((string) $value, 'UTF-8');
        $text = (string) preg_replace($lines ? '/[^\P{C}\n]+/u' : '/\p{C}+/u', ' ', str_replace("\r\n", "\n", $text));
        $text = (string) preg_replace('/\*\*(.+?)\*\*/u', '$1', $text);

        if (!$exact) {
            $text = (string) preg_replace(
                ['/^[^\S\n]*[\x{2013}\x{2014}]\s*/mu', '/(?<=\d)[^\S\n]*\x{2013}[^\S\n]*(?=\d)/u', '/[^\S\n]*[\x{2013}\x{2014}][^\S\n]*/u', '/\x{2026}/u', '/\.{3,}(?=\s|$)/', '/\s*\.{3,}/'],
                ['- ', ' to ', ', ', '...', '.', ' '],
                $text
            );
        }

        $text = trim((string) preg_replace('/[^\S\n]+/u', ' ', $text));

        if (mb_strlen($text) <= $max) {
            return $text;
        }

        // Cut where a word ends, so that no half word is shown.
        $cut = mb_substr($text, 0, $max);

        return rtrim((string) preg_replace('/\s+\S*$/u', '', $cut), ' ,;:');
    }

    /** The whole sentences that fit; of a first one that does not, the whole words. */
    public static function sentences(string $text, int $max): string
    {
        $cut = self::words($text, $max);

        return mb_strlen(trim($text)) <= $max || preg_match('/^.{20,}[.!?](?=\s)/us', $cut . ' ', $m) !== 1 ? $cut : $m[0];
    }

    /** @return list<string> */
    private static function list(mixed $value, int $most, int $max): array
    {
        $out = [];

        foreach (is_array($value) ? $value : (is_string($value) && $value !== '' ? [$value] : []) as $one) {
            $text = (string) preg_replace('/^(?:[-*]|\d+[.)])\s+/', '', self::words($one, $max));

            if ($text !== '' && count($out) < $most) {
                $out[] = $text;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /** @param list<string> $allowed */
    private static function oneOf(mixed $value, array $allowed, string $else): string
    {
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($value, $allowed, true) ? $value : $else;
    }

    /** How serious, whatever word the AI had for it. */
    public static function severity(mixed $value): string
    {
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($value, ['critical', 'severe', 'urgent', 'serious', 'blocker'], true) ? 'high' : self::oneOf($value, self::SEVERITY, 'medium');
    }

    private static function key(string $text): string
    {
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');

        return $key === '' ? 'finding' : rtrim(substr($key, 0, 60), '-');
    }

    /** The path of a page of this site, or '' for the whole site. */
    private static function path(mixed $value): string
    {
        $parts = is_string($value) ? (parse_url(trim($value)) ?: []) : [];
        // Some sites name their pages in the query: /?page_id=12.
        $path = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        // Two slashes, or one that a browser reads as a slash, lead to another website.
        return preg_match('~^/(?![/\\\\])[^\s<>"\\\\\p{C}]*$~u', $path) === 1 ? mb_substr($path, 0, 200) : '';
    }
}
