<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * A number to hold one report against the next. It promises nothing about positions or visits,
 * and an area nobody could look at is left out of it and said to be.
 */
final class Scorecard
{
    /** @var array<string, array{string, int}> area => [name, weight] */
    public const AREAS = [
        'crawl' => ['Crawl and index', 20],
        'render' => ['Rendering and experience', 15],
        'content' => ['Content and on-page', 25],
        'links' => ['Internal links and structure', 10],
        'entity' => ['Entity and structured data', 10],
        'authority' => ['Authority and local presence', 10],
        'ai' => ['AI search readiness', 10],
    ];

    /**
     * @param list<array<string, mixed>> $results
     * @param list<Finding> $findings
     * @return array{total: ?int, band: string, cap: string, areas: list<array{area: string, name: string, score: ?int, why: string}>, left_out: list<string>}
     */
    public static function of(array $results, array $findings): array
    {
        $areas = [];
        $sum = 0;
        $weights = 0;
        $out = [];

        foreach (self::AREAS as $area => [$name, $weight]) {
            $mine = array_filter($results, static fn (array $r): bool => Checks::words($r['check'])['area'] === $area && in_array($r['status'], [Checks::PASS, Checks::FAIL], true));
            $passed = count(array_filter($mine, static fn (array $r): bool => $r['status'] === Checks::PASS));

            if ($mine === []) {
                $areas[] = ['area' => $area, 'name' => $name, 'score' => null, 'why' => 'Not measured'];
                $out[] = $name;

                continue;
            }

            $here = array_values(array_filter($findings, static fn (Finding $f): bool => Checks::words($f->check)['area'] === $area));
            $blocked = $here !== [] && $here[0]->tier === 'blocker';
            $score = $blocked ? 0 : (int) round(100 * $passed / count($mine));
            $areas[] = ['area' => $area, 'name' => $name, 'score' => $score, 'why' => ($blocked ? 'A blocker makes this zero: ' : $passed . ' of ' . count($mine) . ' checks passed' . ($here !== [] ? '. First: ' : ''))
                . ($here !== [] ? lcfirst($here[0]->issue) . ' (' . $here[0]->id . ')' : '')];
            $sum += $score * $weight;
            $weights += $weight;
        }

        [$total, $cap] = self::capped($weights === 0 ? null : (int) round($sum / $weights), $findings);

        return ['total' => $total, 'band' => match (true) {
            $total === null => 'not measured',
            $total >= 85 => 'strong',
            $total >= 70 => 'sound',
            $total >= 50 => 'held back',
            default => 'blocked',
        }, 'cap' => $cap, 'areas' => $areas, 'left_out' => $out];
    }

    /**
     * @param list<Finding> $findings
     * @return array{?int, string}
     */
    private static function capped(?int $total, array $findings): array
    {
        $caps = [
            [20, 'a main page cannot be opened or listed', static fn (Finding $f): bool => $f->tier === 'blocker' && in_array($f->gate, ['crawl', 'index'], true)],
            [40, 'a main page is empty in its own HTML', static fn (Finding $f): bool => $f->tier === 'blocker' && $f->gate === 'render'],
            [60, 'addresses that do not exist answer as if they did', static fn (Finding $f): bool => $f->check === 'missing'],
        ];

        foreach ($caps as [$most, $why, $holds]) {
            if ($total !== null && $total > $most && array_filter($findings, $holds) !== []) {
                return [$most, 'Held at ' . $most . ' because ' . $why . '.'];
            }
        }

        return [$total, ''];
    }
}
