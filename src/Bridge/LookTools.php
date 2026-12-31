<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\DenyList;

/**
 * More changes a person makes without the AI:
 *
 *  - how one part of the page looks (its colours, size, weight, alignment), or hiding it,
 *  - one of the site's colours, everywhere it is used,
 *  - a phone number or an email address, everywhere it is written.
 *
 * Each becomes a change waiting for review, like those in HandTools. Every value that reaches a
 * file is one of a few plain shapes (a colour, a number, a phone number, an email address, a
 * selector of names), so nothing a page or a person sends can be read as code.
 *
 * Part of Handler, with HandTools.
 */
trait LookTools
{
    /** The most stylesheets one colour is changed in, and the most places. */
    public const COLOUR_FILES_MAX = 40;

    public const COLOUR_PLACES_MAX = 1000;

    /** The most places a phone number or an email address is changed in at once. */
    public const DETAIL_PLACES_MAX = 200;

    /** The smallest and the biggest words, in pixels. */
    private const LOOK_SIZE = [8, 160];

    /** The most space inside, above or below a part, and the roundest corners, in pixels. */
    private const LOOK_SPACE = 400;

    // --------------------------------------------------------- how it looks --

    /**
     * Change how one part of the page looks, or hide it: a rule at the end of the stylesheet
     * the page already uses.
     *
     * @param array<string, mixed> $payload conversation_id, selector (as the page worked it out),
     *        sheets (the page's stylesheet addresses, in order), styles {color, background, size,
     *        weight, align, inside, above, below, corner, font}, was {color, background, size,
     *        inside, above, below, corner}, hide ('', 'phone' or 'all'), words
     *        (what is in it), context
     * @return array<string, mixed>
     */
    private function changeLook(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $selector = self::plainSelector($payload['selector'] ?? null);
        $words = self::oneLine($payload['words'] ?? null, 300);
        $name = $words === '' ? 'this part of the page' : '“' . self::shortText($words, 36) . '”';
        $hide = is_string($payload['hide'] ?? null) ? $payload['hide'] : '';
        $hide = in_array($hide, ['phone', 'all'], true) ? $hide : '';
        [$rules, $says, $show] = self::lookRules($payload['styles'] ?? null, $payload['was'] ?? null);
        $font = is_array($payload['styles'] ?? null) ? self::fontNormal($payload['styles']['font'] ?? null) : null;

        // One of the fonts on offer: those every computer has, and the site's own.
        if ($font !== null) {
            $fonts = array_column($this->siteFonts()['choices'], 'name', 'value');

            if (!isset($fonts[$font])) {
                throw new UserFacingException('Choose one of the fonts on offer.');
            }

            $rules[] = 'font-family: ' . $font;
            $says[] = 'in ' . $fonts[$font];
        }

        if ($hide !== '') {
            $rules = ['display: none'];
            $says = [$hide === 'phone' ? 'hidden on phones' : 'hidden'];
            $show = null;
        }

        if ($rules === []) {
            throw new UserFacingException('Choose what should be different first.');
        }

        $sheet = $this->pageStylesheet($payload['sheets'] ?? null);

        if ($sheet === null) {
            return [
                'status' => 'not_found',
                'message' => 'This site makes its stylesheets from other files, so Webgentic cannot change how things look by itself here.',
            ];
        }

        [$path, $bytes] = $sheet;
        $eol = str_contains($bytes, "\r\n") ? "\r\n" : "\n";
        $css = $selector . " {\n    " . implode(" !important;\n    ", $rules) . " !important;\n}\n";

        if ($hide === 'phone') {
            $css = "@media (max-width: 767px) {\n" . (string) preg_replace('/^(?=.)/m', '    ', $css) . "}\n";
        }

        // Only letters, digits and spaces: nothing that could end the comment it is written in.
        $label = trim((string) preg_replace(['/[^\p{L}\p{N} ]+/u', '/ {2,}/'], ' ', self::shortText($words, 40)));
        $css = '/* Webgentic: ' . ($label === '' ? 'one part of the page' : $label) . " */\n" . $css;
        $now = $bytes . ($bytes === '' || str_ends_with($bytes, "\n") ? '' : $eol) . $eol . str_replace("\n", $eol, $css);
        $what = ucfirst($name) . ' is ' . ($hide === '' ? 'now ' : '') . self::listed($says);

        return $this->proposeByHand(
            $conversation,
            $payload,
            [$path => ['live' => $bytes, 'now' => $now]],
            [],
            null,
            self::changeTitle($hide !== '' ? 'Hide ' . $name . ($hide === 'phone' ? ' on phones' : '') : 'Look of ' . $name, ''),
            $what,
            'change.look',
            [['text' => $what . '.', 'code' => false] + ($show === null ? [] : ['show' => $show])]
        );
    }

    /**
     * The CSS for the choices a person made, what each is in words, and a colour to show beside
     * them.
     *
     * @return array{0: list<string>, 1: list<string>, 2: array{kind: string, from: string, to: string}|null}
     */
    private static function lookRules(mixed $styles, mixed $was): array
    {
        $styles = is_array($styles) ? $styles : [];
        $was = is_array($was) ? $was : [];
        $rules = [];
        $says = [];
        $show = null;

        foreach (['color' => 'color', 'background' => 'background-color'] as $key => $property) {
            $hex = self::hex($styles[$key] ?? null);

            if ($hex === null) {
                continue;
            }

            $rules[] = $property . ': ' . $hex;
            $says[] = $key === 'color' ? self::colourWord($hex) : 'on a ' . self::colourWord($hex) . ' background';
            $show ??= ['kind' => 'colour', 'from' => self::hex($was[$key] ?? null) ?? '', 'to' => $hex];

            // A gradient or a picture would cover a plain colour behind the words.
            if ($key === 'background') {
                $rules[] = 'background-image: none';
            }
        }

        $size = $styles['size'] ?? null;

        if (is_int($size) && $size >= self::LOOK_SIZE[0] && $size <= self::LOOK_SIZE[1]) {
            $old = is_int($was['size'] ?? null) ? $was['size'] : 0;
            $rules[] = 'font-size: ' . $size . 'px';
            $says[] = ($old > 0 ? ($size > $old ? 'bigger at ' : 'smaller at ') : '') . $size . ' pixels';
        }

        if (in_array($styles['weight'] ?? null, ['bold', 'normal'], true)) {
            $rules[] = 'font-weight: ' . ($styles['weight'] === 'bold' ? '700' : '400');
            $says[] = $styles['weight'] === 'bold' ? 'bold' : 'not bold';
        }

        if (in_array($styles['align'] ?? null, ['left', 'center', 'right'], true)) {
            $rules[] = 'text-align: ' . $styles['align'];
            $says[] = $styles['align'] === 'center' ? 'in the middle' : 'on the ' . $styles['align'];
        }

        $pixels = static fn (mixed $value): bool => is_int($value) && $value >= 0 && $value <= self::LOOK_SPACE;
        $inside = $styles['inside'] ?? null;

        // Four sides, as the page has them: top, right, bottom, left.
        if (is_array($inside) && array_keys($inside) === [0, 1, 2, 3] && array_filter($inside, $pixels) === $inside) {
            $old = is_array($was['inside'] ?? null) && is_int($was['inside'][0] ?? null) ? $was['inside'][0] : null;
            $rules[] = 'padding: ' . implode('px ', $inside) . 'px';
            $says[] = 'with ' . self::moreOrLess($old, $inside[0]) . ' space inside';
        }

        foreach (['above' => 'margin-top', 'below' => 'margin-bottom'] as $key => $property) {
            if ($pixels($styles[$key] ?? null)) {
                $rules[] = $property . ': ' . $styles[$key] . 'px';
                $says[] = 'with ' . self::moreOrLess($was[$key] ?? null, $styles[$key]) . ' space ' . $key . ' (' . $styles[$key] . ' pixels)';
            }
        }

        if ($pixels($styles['corner'] ?? null)) {
            $rules[] = 'border-radius: ' . $styles['corner'] . 'px';
            $says[] = 'with ' . ($styles['corner'] === 0 ? 'square' : 'rounded') . ' corners';
        }

        return [$rules, $says, $show];
    }

    private static function moreOrLess(mixed $was, int $now): string
    {
        return $now === 0 ? 'no' : (is_int($was) && $now < $was ? 'less' : 'more');
    }

    /**
     * A selector made of element, id and class names and places in a row, and nothing else. One
     * for the whole page is refused: a rule on it would change or hide everything.
     */
    private static function plainSelector(mixed $value): string
    {
        $selector = is_string($value) ? trim($value) : '';
        $part = '(?=[a-z#.])(?:[a-z][a-z0-9-]{0,40})?(?:#[A-Za-z][\w-]{0,80})?(?:\.[A-Za-z][\w-]{0,60}){0,3}(?::nth-of-type\([1-9]\d{0,2}\))?';

        if ($selector === '' || strlen($selector) > 600 || preg_match('/^' . $part . '(?:(?: > | )' . $part . '){0,14}$/D', $selector) !== 1) {
            throw new UserFacingException('Point at a part of the page first.');
        }

        if (preg_match('/(?:^|[ >])(?:html|body|main|head)(?:[.#:][^ ]*)?$/', $selector) === 1) {
            throw new UserFacingException('That is the whole page. Point at a smaller part of it.');
        }

        // "form" alone is every form on the site. An id or a class of the site's own has to say which.
        if (strpbrk($selector, '#.') === false) {
            throw new UserFacingException('Nothing in this site\'s code tells this part from others like it, so a rule could change them all. Ask the AI instead.');
        }

        return $selector;
    }

    /**
     * The stylesheet of this page to add a rule to: the last one Webgentic may change, so the
     * rule comes after the site's own. Null when there is none, or none it can add to safely.
     *
     * @return array{0: string, 1: string}|null path, bytes
     */
    private function pageStylesheet(mixed $sheets): ?array
    {
        $host = static fn (string $url): string => (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        $site = $host((string) $this->config->get('site_url', ''));
        // A site in a folder (example.com/shop) has that folder in every address.
        $base = rtrim((string) parse_url((string) $this->config->get('site_url', ''), PHP_URL_PATH), '/');
        $root = rtrim($this->config->requireString('site_doc_root'), '/\\');
        $wanted = [];

        foreach (array_slice(is_array($sheets) ? array_values($sheets) : [], 0, 40) as $sheet) {
            if (!is_string($sheet) || strlen($sheet) > 2000) {
                continue;
            }

            $from = $host($sheet);
            $address = rawurldecode((string) parse_url($sheet, PHP_URL_PATH));

            if (($from !== '' && $from !== $site) || preg_match('#^/[^\x00-\x1f]*\.css$#iD', $address) !== 1) {
                continue;
            }

            $resolved = DenyList::resolve($root . $address);

            if ($base !== '' && str_starts_with($address, $base . '/') && ($resolved === null || !is_file($resolved))) {
                $resolved = DenyList::resolve($root . substr($address, strlen($base)));
            }

            if ($resolved !== null) {
                $wanted[$resolved] = count($wanted);
            }
        }

        $best = null;

        foreach ($wanted === [] ? [] : $this->styleFiles() as $path => $full) {
            $order = $wanted[(string) DenyList::resolve($full)] ?? null;
            $bytes = $order === null ? null : @file_get_contents($full);

            // One that ends inside a rule or a comment would swallow a rule added to it.
            if (!is_string($bytes) || !self::scanCss($bytes)['whole']) {
                continue;
            }

            if ($best === null || $order > $best[2]) {
                $best = [(string) $path, $bytes, $order];
            }
        }

        return $best === null ? null : [$best[0], $best[1]];
    }

    /**
     * The site's own stylesheets: not a minified copy, nor one for the CMS's own screens.
     *
     * @return \Generator<string, string> path => full path
     */
    private function styleFiles(): \Generator
    {
        foreach ($this->textFiles(['css']) as $path => $full) {
            if (
                preg_match('#\.min\.css$|(?:^|/)(?:admin|editor|login|print|email)[\w.-]*\.css$#i', (string) $path) !== 1
                && $this->denyList()->mayWrite($full)->allowed
            ) {
                yield $path => $full;
            }
        }
    }

    // ----------------------------------------------------- the site's colours --

    /**
     * The colours the site's stylesheets use, the most used first.
     *
     * @return array<string, mixed>
     */
    private function siteColours(): array
    {
        $counts = [];
        $files = [];
        $named = [];
        $uses = [];
        $read = 0;

        foreach ($this->styleFiles() as $path => $full) {
            $bytes = @file_get_contents($full);

            if (!is_string($bytes) || ++$read > self::COLOUR_FILES_MAX) {
                continue;
            }

            // How often each name is used (var(--brand)), over all the stylesheets.
            if (preg_match_all('/var\(\s*(--[\w-]+)/', $bytes, $m) > 0) {
                foreach ($m[1] as $name) {
                    $uses[$name] = ($uses[$name] ?? 0) + 1;
                }
            }

            foreach (self::scanCss($bytes)['colours'] as [$at, , $hex]) {
                $counts[$hex] = ($counts[$hex] ?? 0) + 1;
                $files[$hex][$path] = true;

                // Given a name (--brand: #1d4ed8): used wherever the name is.
                if (preg_match('/(--[\w-]+)\s*:\s*$/D', substr($bytes, max(0, $at - 80), min($at, 80)), $m) === 1) {
                    $named[$m[1]][$hex] = true;
                }
            }
        }

        foreach ($named as $name => $hexes) {
            foreach (array_keys($hexes) as $hex) {
                $counts[$hex] += max(0, ($uses[$name] ?? 0) - 1);
            }
        }

        uksort($counts, static fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);
        $out = [];

        foreach (array_slice($counts, 0, 18, true) as $hex => $count) {
            $out[] = ['hex' => $hex, 'name' => self::colourWord($hex), 'count' => $count, 'files' => count($files[$hex])];
        }

        return ['colours' => $out, 'total' => count($counts)];
    }

    /**
     * Where a stylesheet writes a colour as a hex number, and whether the file is whole (every
     * bracket, comment and string in it is closed). A "#abc" in a selector or an address is a
     * name, not a colour, and does not count.
     *
     * @return array{colours: list<array{0: int, 1: int, 2: string}>, whole: bool}
     */
    public static function scanCss(string $css): array
    {
        $found = [];
        $pending = [];
        $value = false;
        $depth = 0;
        $closed = 0;
        $end = strlen($css);
        $at = 0;

        while (($at += strcspn($css, "/\"'\\{};:(#", $at)) < $end) {
            $char = $css[$at];

            if ($char === '/' && ($css[$at + 1] ?? '') === '*') {
                $close = strpos($css, '*/', $at + 2);

                if ($close === false) {
                    return ['colours' => $found, 'whole' => false];
                }

                $closed = strspn($css, " \t\r\n\f", $closed, $at - $closed) === $at - $closed ? $close + 2 : $closed;
                $at = $close + 2;
                continue;
            }

            if ($char === '"' || $char === "'") {
                if (preg_match('/\G(?:[^\\\\\r\n' . $char . ']++|\\\\(?:\r\n|.))*+' . $char . '/s', $css, $m, 0, $at + 1) !== 1) {
                    return ['colours' => $found, 'whole' => false];
                }

                $at += strlen($m[0]) + 1;
                continue;
            }

            if ($char === '\\') {
                $at += 2;
                continue;
            }

            if (
                $char === '(' && $at >= 3 && strtolower(substr($css, $at - 3, 3)) === 'url'
                && preg_match('/\G\s*["\']/', $css, $m, 0, $at + 1) !== 1
            ) {
                $close = strpos($css, ')', $at);

                if ($close === false) {
                    return ['colours' => $found, 'whole' => false];
                }

                $at = $close + 1;
                continue;
            }

            if ($char === ':') {
                $value = true;
            } elseif ($char === '{' || $char === '}' || $char === ';') {
                // What came before a { was a selector; before a ; or a } it was a value.
                if ($char !== '{') {
                    array_push($found, ...$pending);
                }

                $pending = [];
                $value = false;
                $closed = $at + 1;
                $depth += $char === '{' ? 1 : ($char === '}' ? -1 : 0);

                if ($depth < 0) {
                    return ['colours' => $found, 'whole' => false];
                }
            } elseif (
                $char === '#' && $value && $depth > 0
                && preg_match('/\G#([0-9a-f]{6}|[0-9a-f]{3})(?![\w-])/i', $css, $m, 0, $at) === 1
            ) {
                $pending[] = [$at, strlen($m[0]), (string) self::hex($m[0])];
            }

            $at++;
        }

        return ['colours' => $found, 'whole' => $depth === 0 && trim(substr($css, $closed)) === ''];
    }

    /** "#1D4" and "#1d4ed8" as "#11dd44" and "#1d4ed8"; null for anything else. */
    private static function hex(mixed $value): ?string
    {
        $hex = is_string($value) ? strtolower(trim($value)) : '';

        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/D', $hex, $m) === 1) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }

        return preg_match('/^#[0-9a-f]{6}$/D', $hex) === 1 ? $hex : null;
    }

    /** What most people would call a colour: "dark blue", "pale grey", "white". */
    public static function colourWord(string $hex): string
    {
        [$r, $g, $b] = array_map('hexdec', str_split(substr($hex, 1), 2));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $light = ($max + $min) / 510;
        $spread = $max - $min;

        if ($spread < 24) {
            return match (true) {
                $light > 0.96 => 'white',
                $light > 0.8 => 'pale grey',
                $light > 0.45 => 'grey',
                $light > 0.12 => 'dark grey',
                default => 'black',
            };
        }

        $hue = 60 * match ($max) {
            $r => fmod(($g - $b) / $spread + 6, 6),
            $g => ($b - $r) / $spread + 2,
            default => ($r - $g) / $spread + 4,
        };
        $name = match (true) {
            $hue < 16 => 'red',
            $hue < 45 => $light < 0.42 ? 'brown' : 'orange',
            $hue < 68 => 'yellow',
            $hue < 165 => 'green',
            $hue < 198 => 'turquoise',
            $hue < 255 => 'blue',
            $hue < 290 => 'purple',
            $hue < 345 => 'pink',
            default => 'red',
        };

        return ($light > 0.78 ? 'pale ' : ($light < 0.3 ? 'dark ' : '')) . $name;
    }

    /** @param list<string> $words */
    private static function listed(array $words): string
    {
        $last = (string) array_pop($words);

        return $words === [] ? $last : implode(', ', $words) . ' and ' . $last;
    }
}
