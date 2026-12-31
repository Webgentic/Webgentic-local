<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * Facts only the owner of a business can know (a price, a rating, a phone number, hours), where a
 * file states them for machines: in structured data, or in the code that makes it. And whether a text
 * says the same, so that one the AI made up can be told from one it copied.
 *
 * A number is a common thing: "5" is in every file. So a price, a rating or a count is said only
 * where the words beside it say that it is one.
 */
final class Facts
{
    /** What each is, by its name in structured data. */
    private const KEYS = [
        'price' => 'money', 'lowPrice' => 'money', 'highPrice' => 'money', 'priceRange' => 'money',
        'ratingValue' => 'rating', 'reviewCount' => 'count', 'ratingCount' => 'count',
        'telephone' => 'phone', 'email' => 'email',
        'openingHours' => 'code', 'opens' => 'code', 'closes' => 'code', 'postalCode' => 'code', 'vatID' => 'code',
        'foundingDate' => 'year', 'numberOfEmployees' => 'people',
        'reviewBody' => 'words', 'streetAddress' => 'words', 'addressLocality' => 'words', 'award' => 'words', 'legalName' => 'words',
    ];

    /** What a value has to have to be such a fact. The label of a form field has not. */
    private const HAS = ['money' => '/\d|^[£$€¥]+$/u', 'phone' => '/(?:\d\D{0,3}){5}/', 'email' => '/@/', 'words' => '/\pL{2}/u'];

    /** The words a number of each kind stands beside. N is the number. */
    private const BESIDE = [
        'money' => '(?:[£$€¥₹]|\b(?:GBP|USD|EUR|AUD|CAD|from|prices?|priced|costs?|only|just|pay)\b)[^\d]{0,15}N|N\s*(?:[£$€¥₹]|(?:GBP|USD|EUR|AUD|CAD|pounds?|euros?|dollars?|pence)\b)',
        'rating' => 'N\s*(?:\/|out of)\s*(?:5|10)\b|N[\s-]*(?:stars?\b|★)|\b(?:rated|ratings?)\b[^\d]{0,25}N|★[^\d]{0,10}N',
        'count' => 'N\+?\s+(?:[\w-]+\s+){0,2}(?:reviews?|ratings?|votes?|testimonials?)\b|\b(?:reviews?|ratings?|votes?)\b[^\d]{0,10}N',
        'people' => 'N\+?\s+(?:[\w-]+\s+){0,2}(?:people|staff|employees|engineers|members|strong|experts)\b|\bteam of\b[^\d]{0,5}N',
        'year' => '\b(?:since|founded|established|est|started|opened|began|from)\b[^\d]{0,25}N',
    ];

    /** The names code gives such a number. The best rating there can be is not theirs, and a rating is not how many there are. */
    private const NAMED = [
        'money' => '(?:price|cost|amount)s?_?(?:from|to|min|max|low|high|range|value|gbp|eur|usd)?',
        'rating' => '(?<!best)(?<!worst)(?<!best[_-])(?<!worst[_-])rating_?(?:value|score)?',
        'count' => '(?:reviews?|ratings?|votes?)_?(?:count|total|number)|(?:count|number|total|num)_?(?:of_?)?(?:reviews|ratings|votes)|(?<![a-z])(?:reviews|votes)',
        'people' => 'employees|staff|team_?size', 'year' => '(?:founded|founding|established|since)_?(?:in|date|year)?',
    ];

    /** More than this is no page about one business: they are not looked for one by one. */
    public const MOST = 60;

    /**
     * What a file states now and did not before. Both in UTF-8.
     *
     * @return list<array{string, string}> name and value
     */
    public static function added(string $before, string $after): array
    {
        return self::unsaid($before, array_values(array_diff_key(self::in($after), self::in($before))));
    }

    /**
     * Those that a text does not say.
     *
     * @param list<array{string, string}> $facts
     * @return list<array{string, string}>
     */
    public static function unsaid(string $text, array $facts): array
    {
        $shown = null;

        return count($facts) > self::MOST ? $facts : array_values(array_filter($facts, static function (array $one) use ($text, &$shown): bool {
            return !self::said($text, $one[0], $one[1], $shown);
        }));
    }

    /** @return array<string, array{string, string}> */
    private static function in(string $text): array
    {
        $keys = implode('|', array_keys(self::KEYS));
        $string = '"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\'';
        $out = [];
        $add = static function (string $key, string $value) use (&$out): void {
            $value = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

            // A value that code fills in is read from somewhere: nobody made it up here.
            if (preg_match(self::HAS[self::KEYS[$key]] ?? '/\d/', $value) === 1 && preg_match('/<\?|\{\{|\{%|\$\{|\$[a-z_]/i', $value) !== 1) {
                $out[$key . "\0" . $value] = [$key, $value];
            }
        };

        // "price": 49, 'telephone' => '0113', openingHours: ["Mo-Fr"].
        preg_match_all('/(?:["\'](' . $keys . ')["\']\s*(?::|=>)\s*|\b(' . $keys . ')\s*:\s*(?=["\'\[\d-]))(' . $string . '|-?\d[\d.,]*|\[[^\[\]]*+\])/s', $text, $found, PREG_SET_ORDER);

        foreach ($found as [, $quoted, $bare, $value]) {
            preg_match_all('/' . $string . '|-?\d[\d.,]*/s', $value[0] === '[' ? $value : '', $some);

            foreach ($value[0] === '[' ? $some[0] : [$value] as $one) {
                $add($quoted . $bare, $one[0] === '"' || $one[0] === "'" ? stripslashes(substr($one, 1, -1)) : rtrim($one, '.,'));
            }
        }

        // The same in the tags of the page: itemprop="price" content="49", or the words after it.
        preg_match_all('/<[^<>]*\b(?i:itemprop)\s*=\s*["\']?(' . $keys . ')\b[^<>]*>([^<]*)/', $text, $found, PREG_SET_ORDER);

        foreach ($found as [$tag, $key, $words]) {
            $add($key, preg_match('/\scontent\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $m) === 1 ? $m[1] . ($m[2] ?? '') : $words);
        }

        return $out;
    }

    /**
     * Whether a text says a fact, in the ways a page or its code writes it.
     *
     * @param ?string $shown the words of that text, kept here for the next fact
     */
    public static function said(string $text, string $key, string $value, ?string &$shown = null): bool
    {
        $kind = self::KEYS[$key] ?? 'words';

        if ($kind === 'phone') {
            $digits = (string) preg_replace('/\D/', '', $value);

            // +44 113 and 0113 are the same number: its last nine figures say so.
            return strlen($digits) > 8 ? str_contains((string) preg_replace('/(?<=\d)[\s().-]+(?=[\d(])|[()]/', '', $text), substr($digits, -9)) : str_contains($text, $value);
        }

        if (!isset(self::BESIDE[$kind]) || preg_match_all('/\d+(?:[.,]\d+)*/', $value, $m) < 1) {
            return preg_match('/(?<![\pL\d])(?:' . preg_quote($value, '/') . '|' . preg_quote(htmlspecialchars($value, ENT_QUOTES, 'UTF-8'), '/') . ')(?![\pL\d]|[.,]\d)/iu', $text) === 1;
        }

        // A tag whose itemprop says it is something else is left out, whatever its class is called.
        $code = stripos($text, 'itemprop') === false ? $text : (string) preg_replace('/<(?=[^<>]*\bitemprop\s*=\s*["\']?(?:bestRating|worstRating|' . implode('|', array_keys(array_diff(self::KEYS, [$kind]))) . ')\b)[^<>]*+>/i', '<i>', $text);

        // Of a range each end, of a date the year.
        foreach ($kind === 'year' ? [substr($m[0][0], 0, 4)] : $m[0] as $number) {
            // Its first figures are not even there: nothing more to look at in this file.
            if (!str_contains($text, substr($number, 0, strcspn($number, '.,') > 3 ? 1 : strcspn($number, '.,')))) {
                return false;
            }

            $written = '(?<![\d.,])' . self::written($number) . '(?!\d|[.,]\d)';

            if (
                preg_match('/(?:' . self::NAMED[$kind] . ')(?![\w-])["\']?(?:\s*(?::|=>|=)\s*|\s+content\s*=\s*|[^<>]{0,60}>\s*)["\']?[£$€]?' . $written . '/iu', $code) !== 1
                && preg_match('/' . str_replace('N', $written, self::BESIDE[$kind]) . '/iu', $shown ??= Words::shown($text)) !== 1
            ) {
                return false;
            }
        }

        return true;
    }

    /** A number in the ways it is written: 1299.00 is also 1,299 and 1 299, and 1.299,50 is 1299.50. */
    private static function written(string $number): string
    {
        // The last mark is the one of the pence, where there are two kinds or it has no three figures after it.
        [$comma, $dot] = [(int) strrpos($number, ','), (int) strrpos($number, '.')];
        $plain = match (true) {
            $dot > $comma, preg_match('/^\d{1,3}(?:,\d{3})+$/', $number) === 1 => str_replace(',', '', $number),
            default => str_replace(',', '.', str_replace('.', '', $number)),
        };
        [$whole, $part] = explode('.', $plain) + ['', ''];
        $part = rtrim($part, '0');

        return implode('[,. ]?', array_map('trim', str_split(str_pad($whole, (int) ceil(strlen($whole) / 3) * 3, ' ', STR_PAD_LEFT), 3))) . ($part === '' ? '(?:[.,]0+)?' : '[.,]' . $part . '0*');
    }
}
