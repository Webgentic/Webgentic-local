<?php

declare(strict_types=1);

namespace Webgentic\Local\Plan;

/**
 * The plan as the AI writes it: the groups, never a line for each item.
 *
 *     GROUP: Write the missing product descriptions | A product with no words is not found.
 *     TICKED: no | It states facts about the products.      (only for a group not recommended)
 *     EACH: Write two sentences about the product from its name.
 *     ALL: no_short_description                              (every thing a check in code found)
 *     ITEMS: product/12/content, product/14/content         (or a list the AI read itself)
 *
 * A group with neither ALL nor ITEMS is not one of these: the older list of steps has GROUP lines
 * too.
 */
final class PlanReply
{
    /** How the AI is told to answer, for a turn that may write such a plan. */
    public const ASK = "A request about many things at once, or one that asks what is wrong, why the site is slow and to put it right, or to fix what you can, is answered with one "
        . "plan in groups, the most important first, and no CHANGES, FILES or STEPS:\n"
        . "TITLE: <at most eight words>\n"
        . "PLAN: <one or two sentences for the owner, and what you found that is in no group>\n"
        . "GROUP: <what it does, as the owner would say it> | <one line on why it matters>\n"
        . "EACH: <what to do with one thing, in one line>\n"
        . "ALL: <the name of a check: everything it found. One name to a group>\n"
        . "ITEMS: <what you found by reading, as references, comma separated>\n"
        . "TICKED: no | <reason>   (only for a group you do not recommend)\n"
        . "TICKED: no, removes | <reason>   (only for a group whose whole work is taking a link or button off)\n"
        . "YOU: <what only the owner can do> | <where it is done>\n"
        . "PLACE: <the names of the town or area the business serves, as the site writes them, comma separated> | <references of the pages and "
        . "products that sell or offer something there>   (once, only when you write search descriptions and the site serves one area; never for a shop that sends anywhere)\n"
        . "Each group has ALL or ITEMS. The references a plan may name, and no others: page/5/content, page/5/title, page/5/search_title, "
        . "page/5/search_description (and the same for post/, product/, node/, article/), product/5/excerpt, product/5/category, "
        . "product_cat/3/name (a category of the shop, to rename it), attachment/44/alt, attachment/44/weight (WordPress only: the server itself makes a library picture lighter, with smaller copies; you write no words for it), post/5/status (takes a published post off the site: it is kept as a draft, nothing is deleted and no words "
        . "are written for it), and file/<path from the site root> for a theme file, or for any page of a site that keeps its pages in files. "
        . "For file/ references EACH says exactly what to put right in which file. A request for one change gets no groups: answer it as usual.\n\n";

    /** How the reason of a group that may take a link or a button off begins, as the owner reads it. */
    public const REMOVES = 'Takes something off:';

    /**
     * @return list<array{name: string, why: string, ticked: bool, off: string, each: string, check: string, refs: list<string>}>
     */
    public static function parse(string $reply): array
    {
        $groups = [];
        $at = -1;

        foreach (explode("\n", $reply) as $line) {
            if (preg_match('/^\s*(GROUP|TICKED|EACH|ALL|ITEMS)\s*:\s*(.*?)\s*$/D', $line, $found) !== 1) {
                continue;
            }

            [, $key, $value] = $found;

            if ($key === 'GROUP') {
                [$name, $why] = array_pad(array_map(trim(...), explode('|', $value, 2)), 2, '');
                $groups[++$at] = ['name' => self::cut($name, 120), 'why' => self::cut($why, 200), 'ticked' => true, 'off' => '', 'each' => '', 'check' => '', 'refs' => []];
            } elseif ($at < 0) {
                continue;
            } elseif ($key === 'TICKED') {
                [$yes, $off] = array_pad(array_map(trim(...), explode('|', $value, 2)), 2, '');
                // Only a yes ticks: these are the groups that remove things or state facts.
                $groups[$at]['ticked'] = preg_match('/^yes\b/i', $yes) === 1;
                $reason = $off !== '' ? $off : (string) preg_replace('/^(yes|no)\b[\s.,:;-]*/i', '', $yes);
                // Only the word on the line says a group takes something off, never its reason.
                // Until none is left: taking one out can join two halves into another.
                do {
                    $reason = str_ireplace(self::REMOVES, '', $reason, $taken);
                } while ($taken > 0);
                $removes = preg_match('/^no\b[\s,;:-]*removes\b/i', $yes) === 1;
                $groups[$at]['off'] = self::cut(($removes ? self::REMOVES . ' ' : '') . $reason, 200);
            } elseif ($key === 'EACH') {
                $groups[$at]['each'] = self::cut($value, 4000);
            } elseif ($key === 'ALL') {
                $groups[$at]['check'] = preg_match('/^[a-z0-9_]{1,40}$/D', $value) === 1 ? $value : '';
            } else {
                array_push($groups[$at]['refs'], ...array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn (string $r): bool => $r !== '')));
            }
        }

        return array_values(array_filter($groups, static fn (array $g): bool => $g['name'] !== '' && ($g['check'] !== '' || $g['refs'] !== [])));
    }

    /**
     * Where the business works and what offers something there: "PLACE: Larkfield | page/2, page/5".
     *
     * @return array{words: list<string>, refs: list<string>}
     */
    public static function place(string $reply): array
    {
        if (preg_match('/^[ \t]*PLACE[ \t]*:([^|\n]*)\|([^\n]*)$/m', $reply, $found) !== 1) {
            return ['words' => [], 'refs' => []];
        }

        $words = array_filter(array_map(trim(...), explode(',', $found[1])), static fn (string $w): bool => preg_match('/^[^<>]{3,60}$/Du', $w) === 1);
        preg_match_all('#\b(?:product|page|post|node|article)/[1-9][0-9]{0,18}#', $found[2], $refs);

        return ['words' => array_slice(array_values($words), 0, 4), 'refs' => array_slice($refs[0], 0, 100)];
    }

    /**
     * What only the owner can do: "YOU: Sort the full mailbox | At your email provider".
     *
     * @return list<array{what: string, where: string}>
     */
    public static function forYou(string $reply): array
    {
        preg_match_all('/^\s*YOU\s*:\s*(.+?)\s*$/m', $reply, $found);
        $list = [];

        foreach (array_slice($found[1], 0, 12) as $line) {
            [$what, $where] = array_pad(array_map(trim(...), explode('|', $line, 2)), 2, '');
            $what === '' || $list[] = ['what' => self::cut($what, 200), 'where' => self::cut($where, 200)];
        }

        return $list;
    }

    private static function cut(string $words, int $bytes): string
    {
        return trim(mb_strcut(mb_scrub($words, 'UTF-8'), 0, $bytes, 'UTF-8'));
    }
}
