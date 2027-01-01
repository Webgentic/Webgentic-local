<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

/**
 * What may be written into a WordPress page that a person did not type themselves.
 *
 * The AI may change a page's words, pictures, links and layout. It may not add anything that
 * runs. Everything new is held to a list of what is allowed: the tags and attributes of ordinary
 * page content, WordPress's own blocks for them, and web addresses. A tag, block or shortcode
 * that was in the page already may stay exactly as it was.
 */
final class PageMarkup
{
    public const TAGS = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'a', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'sup', 'sub', 'mark',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'figure', 'figcaption', 'img', 'picture', 'source', 'div', 'span', 'blockquote',
        'cite', 'q', 'br', 'hr', 'table', 'caption', 'colgroup', 'col', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
        'section', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'details', 'summary', 'code', 'pre', 'del', 'ins',
        'abbr', 'address', 'time', 'video', 'audio', 'track',
    ];

    public const ATTRIBUTES = [
        'class', 'id', 'href', 'src', 'srcset', 'sizes', 'alt', 'title', 'width', 'height', 'style', 'rel', 'target',
        'colspan', 'rowspan', 'scope', 'start', 'reversed', 'type', 'value', 'loading', 'decoding', 'datetime', 'lang',
        'dir', 'role', 'controls', 'poster', 'preload', 'loop', 'muted', 'autoplay', 'playsinline', 'cite', 'open',
        'download', 'hreflang', 'span', 'kind', 'srclang', 'label', 'data-align', 'data-id', 'data-type',
        'data-object-fit', 'data-object-position',
    ];

    /** Attributes that hold an address. */
    private const ADDRESSES = ['href', 'src', 'srcset', 'poster', 'cite'];

    /** WordPress's own blocks for page content. Not "html" or "shortcode", which hold code. */
    public const BLOCKS = [
        'paragraph', 'heading', 'list', 'list-item', 'image', 'gallery', 'media-text', 'cover', 'columns', 'column',
        'group', 'buttons', 'button', 'quote', 'pullquote', 'table', 'separator', 'spacer', 'details', 'embed', 'video',
        'audio', 'file', 'verse', 'preformatted', 'code', 'more', 'nextpage', 'latest-posts', 'social-links', 'social-link',
        // A menu's entries: links, and the list WordPress makes of the site's own pages.
        'navigation-link', 'navigation-submenu', 'home-link', 'page-list',
    ];

    /** A line a draft leaves for the owner to fill in, in plain letters. Publish refuses a new one. */
    private const BLANK = '/^\[your [A-Za-z0-9 ,-]{1,60}\]$/D';

    /**
     * Why this may not be written, in a sentence for a person, or null when it may.
     *
     * @param string       $before The page as it is ('' for a new page). What it holds already may stay.
     * @param list<string> $forms  Blocks of forms the site offered (ContentBridge::forms()). Each may be
     *                             placed once, exactly as offered, on a page that does not hold it yet.
     * @param bool         $blanks A draft may hold lines to fill in, such as "[your address]".
     */
    public static function problem(string $before, string $after, array $forms = [], bool $blanks = false): ?string
    {
        if (preg_match('//u', $after) !== 1 || strpos($after, "\0") !== false) {
            return 'the text is not readable';
        }

        $pieces = self::pieces($after);
        $kept = self::pieces($before);

        // Too much for one look is not the same as nothing found.
        if ($pieces === null || $kept === null) {
            return 'the page is too long or too tangled to check';
        }

        foreach ($forms as $form) {
            $pieces = self::withoutForm($pieces, $before, $after, $form);
        }

        $had = array_count_values($kept);

        foreach ($pieces as $piece) {
            // Exactly as the page had it, no more often than it had it.
            if (($had[$piece] ?? 0) > 0) {
                $had[$piece]--;
                continue;
            }

            // It reads as a shortcode, and is only words until the owner fills it in.
            if ($blanks && preg_match(self::BLANK, $piece) === 1) {
                continue;
            }

            $problem = self::pieceProblem($piece);

            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * The pieces without one offered form. It is taken out of what was read, never out of the text:
     * inside a tag, a comment or a script the page reads as other pieces, and none is taken.
     *
     * @param list<string> $pieces
     * @return list<string>
     */
    private static function withoutForm(array $pieces, string $before, string $after, string $form): array
    {
        $wanted = self::pieces($form);

        // Its opening marker, the code itself and its closing marker.
        if ($wanted === null || count($wanted) !== 3 || str_contains($before, $wanted[1]) || !str_contains($after, $form)) {
            return $pieces;
        }

        foreach ($pieces as $at => $piece) {
            if (array_slice($pieces, $at, 3) === $wanted) {
                array_splice($pieces, $at, 3);
                break;
            }
        }

        return $pieces;
    }

    /**
     * Everything in the markup that is not plain words: tags, comments and shortcodes. A "<"
     * that starts none of them properly is returned as it is, up to the next ">".
     *
     * @return list<string>|null null when it could not be read to the end
     */
    private static function pieces(string $markup): ?array
    {
        $attribute = '(?:\s+[A-Za-z][\w:.-]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'))?)';
        $done = preg_match_all(
            // Code goes with its contents: a script the page had may stay, not become another one.
            // So does a shortcode, with the brackets around it that show it as words ("[[like this]]").
            '~<(script|style|iframe|object|svg|math|noscript|template|textarea|xmp)\b(?:.*?</\1\s*>|.*)'
            . '|\[*\[(?!\d+\])([\w-]+)(?![\w-])[^\]]*\](?:.*?\[/\2\])?\]*|\[/[\w-]+[^\]]*\]'
            . '|<!--.*?-->|</[A-Za-z][A-Za-z0-9-]*\s*>|<[A-Za-z][A-Za-z0-9-]*' . $attribute . '*\s*/?>|<(?=[A-Za-z/!?%])[^>]*>?~si',
            $markup,
            $found
        );

        // WordPress takes markers and shortcodes out before a browser reads the page, so a "<" in
        // front of one is not plain words: it joins with what follows into a tag. Each is kept
        // with the words it would join, so that one the page had cannot be given other words.
        $joins = preg_match_all('~<(?=((?:\[|<[A-Za-z/!?%])[^>]{0,500}+>?[^<\[]{0,500}+))~', $markup, $lone);

        if ($done === false || $joins === false) {
            return null;
        }

        return array_merge($found[0], array_map(static fn (string $rest): string => '<' . $rest, $lone[1]));
    }

    private static function pieceProblem(string $piece): ?string
    {
        if ($piece[0] === '[') {
            return 'it adds or changes a shortcode, ' . self::shown($piece);
        }

        if (str_starts_with($piece, '<!--')) {
            return self::commentProblem($piece);
        }

        if (preg_match('~^</([A-Za-z][A-Za-z0-9-]*)\s*>$~D', $piece, $m) === 1) {
            return in_array(strtolower($m[1]), self::TAGS, true) ? null : 'it adds code, ' . self::shown($piece);
        }

        if (
            preg_match('~^<([A-Za-z][A-Za-z0-9-]*)((?:\s+[A-Za-z][\w:.-]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'))?)*)\s*/?>$~sD', $piece, $m) !== 1
            || !in_array(strtolower($m[1]), self::TAGS, true)
        ) {
            return 'it adds code, ' . self::shown($piece);
        }

        preg_match_all('~([A-Za-z][\w:.-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'))?~s', $m[2], $attributes, PREG_SET_ORDER);

        foreach ($attributes as $attribute) {
            $name = strtolower($attribute[1]);
            $raw = ($attribute[2] ?? '') . ($attribute[3] ?? '');
            $value = self::decoded($raw);

            // WordPress runs a shortcode inside an attribute too.
            if (preg_match('~\[/?[\w-]~', $raw . $value) === 1) {
                return 'it adds or changes a shortcode, ' . self::shown($raw);
            }

            // WordPress takes block markers out, turns <!--more--> into a tag and curls the quotes
            // after a ">", none of it minding where an attribute's quotes are. Its own editor
            // writes these two as &lt; and &gt;.
            if (strpbrk($raw, '<>') !== false) {
                return 'it puts "<" or ">" inside an attribute instead of &lt; or &gt;, ' . self::shown($raw);
            }

            if (!in_array($name, self::ATTRIBUTES, true) && preg_match('/^aria-[a-z]+$/D', $name) !== 1) {
                return 'it adds code, ' . self::shown($attribute[1]) . ' on a tag';
            }

            if (in_array($name, self::ADDRESSES, true)) {
                foreach ($name === 'srcset' ? explode(',', $value) : [$value] as $address) {
                    if (!self::plainAddress($address)) {
                        return 'it adds an address that is not a web address, ' . self::shown($address);
                    }
                }
            }

            if ($name === 'style' && !self::plainStyle($value)) {
                return 'it adds a style that is not plain, ' . self::shown($value);
            }
        }

        return null;
    }

    /** An attribute as a browser reads it: "&#106avascript" and "&#1;" are characters too. */
    public static function decoded(string $value): string
    {
        $value = (string) preg_replace_callback('/&#(?:x([0-9a-f]+)|([0-9]+));?/i', static function (array $m): string {
            $code = $m[1] !== '' ? hexdec($m[1]) : (float) $m[2];

            return $code < 0x110000 ? (string) mb_chr((int) $code, 'UTF-8') : '';
        }, $value);

        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Only WordPress's block markers, for the blocks above, whose settings hold no script. */
    private static function commentProblem(string $piece): ?string
    {
        if (in_array($piece, ['<!--more-->', '<!--nextpage-->'], true)) {
            return null;
        }

        if (preg_match('~^<!--\s+(/?)wp:([a-z][a-z0-9-]*(?:/[a-z][a-z0-9-]*)?)(\s+\{.*\})?\s+/?-->$~sD', $piece, $m) !== 1) {
            return 'it adds a hidden note, ' . self::shown($piece);
        }

        $name = str_starts_with($m[2], 'core/') ? substr($m[2], 5) : $m[2];

        if (!in_array($name, self::BLOCKS, true)) {
            return 'it adds a block Webgentic does not write, ' . $m[2];
        }

        if (($m[3] ?? '') === '') {
            return null;
        }

        if ($m[1] === '/') {
            return 'it adds a hidden note, ' . self::shown($piece);
        }

        // WordPress writes these as \u003c, \u003e and \u002d\u002d; a browser ends a comment at "--!>".
        if (preg_match('/[<>]|--/', $m[3]) === 1) {
            return 'a block has a setting that is not plain, ' . self::shown($m[3]);
        }

        $settings = json_decode(trim($m[3]), true);

        if (!is_array($settings)) {
            return 'the settings of a block cannot be read';
        }

        $problem = null;
        array_walk_recursive($settings, static function (mixed $value, int|string $key) use (&$problem): void {
            if (!is_string($value)) {
                return;
            }

            $address = in_array(strtolower((string) $key), ['url', 'href', 'src', 'link', 'linkdestination', 'medialink', 'poster'], true)
                && !in_array($value, ['none', 'media', 'attachment', 'custom'], true);

            if (
                ($address && !self::plainAddress($value)) || preg_match('~<|\[/?[\w-]~', $value) === 1
                || preg_match('/(?:javascript|vbscript|data)\s*:/i', $value) === 1
            ) {
                $problem = 'a block has a setting that is not plain, ' . self::shown($value);
            }
        });

        // A block bound to a value elsewhere shows something the review does not.
        return $problem ?? (isset($settings['metadata']['bindings']) ? 'a block is bound to something outside the page' : null);
    }

    /** http, https, mailto, tel, or an address on this site. */
    private static function plainAddress(string $value): bool
    {
        $value = (string) preg_replace('/[\x00-\x20\x7f\x{a0}\x{200b}-\x{200f}\x{2028}-\x{202e}]+/u', '', $value);

        return preg_match('~^[^/?#]*:~', $value) !== 1 || preg_match('~^(?:https?://|mailto:|tel:)~i', $value) === 1;
    }

    private static function plainStyle(string $value): bool
    {
        if (preg_match('~expression|javascript|behavior|-moz-binding|@import|[\\\\<>{}]|/\*~i', $value) === 1) {
            return false;
        }

        preg_match_all('~url\(\s*["\']?([^"\')]*)~i', $value, $m);

        foreach ($m[1] as $address) {
            if (!self::plainAddress($address)) {
                return false;
            }
        }

        return true;
    }

    private static function shown(string $piece): string
    {
        $piece = trim((string) preg_replace('/\s+/u', ' ', $piece));

        return '"' . (mb_strlen($piece) > 60 ? mb_substr($piece, 0, 59) . '…' : $piece) . '"';
    }
}
