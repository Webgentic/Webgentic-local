<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Writes the brackets that PHP reads but the file does not show. In
 * `if ($a) if ($b) $x = 1; else $x = 2;` the else is the inner if's, so where $a does not hold
 * nothing is set, and in `foreach ($a as $b) $x = 1;` nothing is where $a is empty. The longer
 * `if ($a): ... else: ... endif;` is written with brackets too.
 * SecurityRules reads one branch after another and needs to see that.
 */
final class Branches
{
    /** What can stand under an if or a loop and has branches of its own. */
    private const OWN = [T_IF, T_FOREACH, T_FOR, T_WHILE, T_DO, T_SWITCH, T_TRY];

    /** What can be written with a colon, and what then ends it. */
    private const NAMED = [T_IF, T_ELSEIF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH];

    private const SHUT = [T_ENDIF, T_ENDFOREACH, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH];

    /** @var array<int, int> where each open bracket shuts */
    private array $shuts = [];

    /** @var array<int, int> where each statement that was asked about ends */
    private array $ends = [];

    /** @param list<\PhpToken> $all without spaces, comments and HTML */
    private function __construct(private readonly array $all)
    {
        $open = [];

        foreach ($all as $at => $token) {
            if ($token->is(['(', '[', '{', T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $open[] = $at;
            } elseif ($token->is([')', ']', '}']) && $open !== []) {
                $this->shuts[array_pop($open)] = $at;
            }
        }
    }

    /**
     * @param list<\PhpToken> $all
     * @return list<\PhpToken>
     */
    public static function written(array $all): array
    {
        $all = self::bracketed($all);
        $file = null;
        $opens = $shuts = [];

        foreach ($all as $at => $token) {
            if (!$token->is([T_IF, T_ELSEIF, T_ELSE, T_FOREACH, T_FOR, T_WHILE])) {
                continue;
            }

            $file ??= new self($all);
            $under = $token->is(T_ELSE) ? $at + 1 : $file->past($at + 1);

            // `else if` is the next branch of the same if. What stands under a loop may never run.
            if (
                ($file->is($under, self::OWN) && !($token->is(T_ELSE) && $file->is($under, T_IF)))
                || ($token->is([T_FOREACH, T_FOR, T_WHILE]) && isset($all[$under]) && !$file->is($under, ['{', ';', T_CLOSE_TAG]))
            ) {
                $end = $file->end($under);
                $opens[$under] = true;
                $shuts[$end] = ($shuts[$end] ?? 0) + 1;
            }
        }

        if ($opens === []) {
            return $all;
        }

        $written = [];

        for ($at = 0, $count = count($all); $at <= $count; $at++) {
            $line = $all[min($at, $count - 1)]->line;

            for ($i = $shuts[$at] ?? 0; $i > 0; $i--) {
                $written[] = new \PhpToken(ord('}'), '}', $line);
            }

            if (isset($opens[$at])) {
                $written[] = new \PhpToken(ord('{'), '{', $line);
            }

            if ($at < $count) {
                $written[] = $all[$at];
            }
        }

        return $written;
    }

    /**
     * `if ($a): ... elseif ($b): ... else: ... endif;` as `if ($a) { ... } elseif ($b) { ... } else { ... }`.
     *
     * @param list<\PhpToken> $all
     * @return list<\PhpToken>
     */
    private static function bracketed(array $all): array
    {
        if (array_filter($all, static fn (\PhpToken $t): bool => $t->is(self::SHUT)) === []) {
            return $all;
        }

        $file = new self($all);
        $colons = $out = [];

        foreach ($all as $at => $token) {
            if (isset($colons[$at])) {
                $out[] = new \PhpToken(ord('{'), '{', $token->line);
                continue;
            }

            if ($token->is(self::SHUT) || ($token->is(';') && $at > 0 && $all[$at - 1]->is(self::SHUT))) {
                if (!$token->is(';')) {
                    $out[] = new \PhpToken(ord('}'), '}', $token->line);
                }

                continue;
            }

            $colon = $token->is(T_ELSE) ? $at + 1 : ($token->is(self::NAMED) ? $file->past($at + 1) : -1);

            if ($file->is($colon, ':')) {
                $colons[$colon] = true;

                if ($token->is([T_ELSE, T_ELSEIF])) {
                    $out[] = new \PhpToken(ord('}'), '}', $token->line);
                }
            }

            $out[] = $token;
        }

        return $out;
    }

    /** @param int|string|list<int|string> $kind */
    private function is(int $at, int|string|array $kind): bool
    {
        return ($this->all[$at] ?? null)?->is($kind) === true;
    }

    /** Past the bracket that opens at $at. */
    private function past(int $at): int
    {
        return ($this->shuts[$at] ?? count($this->all) - 1) + 1;
    }

    /** Past the statement that starts at $at. */
    private function end(int $at): int
    {
        return $this->ends[$at] ??= min(count($this->all), match (true) {
            $this->is($at, '{') => $this->past($at),
            $this->is($at, [T_IF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH]) => $this->branches($at),
            // `do ... while ($a);`
            $this->is($at, T_DO) => $this->past($this->end($at + 1) + 1) + 1,
            $this->is($at, T_TRY) => $this->tries($at),
            default => $this->simple($at),
        });
    }

    private function branches(int $at): int
    {
        $end = $this->end($this->past($at + 1));

        while ($this->is($at, T_IF) && $this->is($end, [T_ELSEIF, T_ELSE])) {
            $last = $this->is($end, T_ELSE);
            $end = $this->end($last ? $end + 1 : $this->past($end + 1));

            if ($last) {
                break;
            }
        }

        return $end;
    }

    private function tries(int $at): int
    {
        $end = $this->past($at + 1);

        while ($this->is($end, [T_CATCH, T_FINALLY])) {
            $end = $this->past($this->is($end, T_CATCH) ? $this->past($end + 1) : $end + 1);
        }

        return $end;
    }

    private function simple(int $at): int
    {
        for ($count = count($this->all); $at < $count; $at++) {
            if ($this->is($at, [';', T_CLOSE_TAG])) {
                return $at + 1;
            }

            if ($this->is($at, '}')) {
                return $at;
            }

            $at = $this->shuts[$at] ?? $at;
        }

        return $at;
    }
}
