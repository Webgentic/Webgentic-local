<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

/** How a line is laid out on a terminal, so that no word is cut in two at its edge. */
final class Console
{
    /**
     * A line a person or a program copies whole: a command, a line for a server's settings, an
     * address, or a line of JSON.
     */
    private const WHOLE = '#^\s*(\+ |sudo |php |curl |claude |IncludeOptional |RedirectMatch |location |https?://|["{}]|\[["{]|\[$)|[{};]$#';

    /** Where a command or a settings line starts inside a sentence. It is not broken from there on. */
    private const COMMAND = '#(?<=\s)(sudo |php \S*wgl |claude mcp |IncludeOptional |RedirectMatch )#';

    /**
     * Wraps at spaces. The lines that follow keep the indent of the first one, or take $hang
     * spaces, which is for a line that starts with a label.
     */
    public static function wrap(string $text, int $width, ?int $hang = null): string
    {
        $lines = explode("\n", $text);
        $first = strspn($lines[0], ' ');
        $out = [];

        foreach ($lines as $number => $line) {
            $lead = strspn($line, ' ');
            $rest = substr($line, $lead);

            if ($number > 0 && $lead === 0 && $rest !== '') {
                $lead = $hang ?? $first;
            }

            $margin = str_repeat(' ', $lead);

            if (mb_strlen($margin . $rest) <= $width || preg_match(self::WHOLE, $rest) === 1) {
                $out[] = $margin . $rest;
                continue;
            }

            $tail = '';

            if (preg_match(self::COMMAND, $rest, $found, PREG_OFFSET_CAPTURE) === 1) {
                $tail = substr($rest, $found[0][1]);
                $rest = substr($rest, 0, $found[0][1]);
            }

            preg_match_all('/\S+\s*/', $rest, $words);
            $pieces = $tail === '' ? $words[0] : [...$words[0], $tail];
            // On a narrow terminal a deep indent would leave no room for the words.
            $under = $hang ?? $lead;
            $next = str_repeat(' ', $under > intdiv($width, 2) ? 4 : $under);
            $current = $margin;
            $empty = true;

            foreach ($pieces as $piece) {
                if (!$empty && mb_strlen($current . rtrim($piece)) > $width) {
                    $out[] = rtrim($current);
                    $current = $next;
                }

                $current .= $piece;
                $empty = false;
            }

            $out[] = rtrim($current);
        }

        return implode("\n", $out);
    }
}
