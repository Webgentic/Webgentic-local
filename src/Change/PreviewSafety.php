<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use Webgentic\Local\Cms\PageMarkup;

/**
 * Decides whether a waiting change to one file may be shown on the website before approval.
 *
 * A preview must not run anything nobody has approved. The agent writes the staged files, and a
 * page that a prompt-injected agent can make run code in the owner's signed-in browser, or on
 * the server with the site's database password, is the attack the review exists to stop. So a
 * file is shown early only when showing it cannot run new code:
 *
 *   - a stylesheet, unless it starts loading something from another website;
 *   - JSON (theme.json and style variations), which is data;
 *   - HTML, PHP and Twig templates whose CODE is exactly as it was, so that only the text and
 *     markup between the code differ, and that markup adds no script, frame, form, event handler
 *     or script address, and changes none that was there: each one has to be in the live file,
 *     whole and unchanged, at least as often. An address that leads to another website is held
 *     to the same rule, and nothing that has to be closed is left open. In PHP, a string may
 *     change only where it is printed: straight after echo or print, or as an argument of a
 *     translation or escaping function (`esc_html_e`, `__`, Magento's `escapeHtml`). Comments
 *     and whitespace are ignored.
 *
 * Anything else (a script, PHP logic, a picture) is not shown early and the owner is told why.
 * The check compares the live file with the staged one, so a template that already held a
 * script is not refused for keeping it: only something new or rewritten counts.
 *
 * It also works out the visible text that changed, so a site the drawer cannot ask to render
 * the staged files can still show new wording in place of the old.
 */
final class PreviewSafety
{
    /**
     * Markup that can run script, load a page or send data, with the words used to explain it.
     * Counted in the old and new markup; one more of any of them refuses the preview. What each
     * one says is compared too: see holdings().
     */
    private const RISKY = [
        'a script' => '/<script\b/i',
        'a frame or embedded object' => '/<(?:iframe|frame|frameset|object|embed|applet|portal)\b/i',
        'a form' => '/<form\b/i',
        'a page-level tag (base, meta or link)' => '/<(?:base|meta|link)\b/i',
        'a style block' => '/<style\b/i',
        'an event handler (onclick and the like)' => '/[\s"\'\/]on[a-z]{3,}\s*=/i',
        'a script address' => '/(?:java|vb)script\s*:|data\s*:\s*text\/html/i',
        'a srcdoc attribute' => '/\bsrcdoc\s*=/i',
        'a shortcode block' => '/<!--\s*wp:shortcode\b/i',
    ];

    /** Elements a browser reads as text up to their own closing tag. */
    private const TEXT_ONLY = [
        'script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript',
    ];

    /** Other elements that, left open, take in what follows them. */
    private const HOLDING = ['template', 'form', 'select', 'svg', 'math', 'object'];

    /** Tags that load, send or redirect: each has to be a tag the live file had, whole. */
    private const WHOLE_TAGS = [
        'iframe' => 'a frame or embedded object', 'frame' => 'a frame or embedded object',
        'frameset' => 'a frame or embedded object', 'object' => 'a frame or embedded object',
        'embed' => 'a frame or embedded object', 'applet' => 'a frame or embedded object',
        'portal' => 'a frame or embedded object', 'param' => 'a frame or embedded object',
        'form' => 'a form', 'base' => 'a page-level tag (base, meta or link)',
        'meta' => 'a page-level tag (base, meta or link)', 'link' => 'a page-level tag (base, meta or link)',
    ];

    /** Attributes that hold an address. */
    private const ADDRESSES = [
        'action', 'formaction', 'href', 'xlink:href', 'src', 'srcset', 'poster', 'data', 'background', 'ping',
    ];

    private const AWAY = 'an address that leads to another website or runs a script';

    /** Functions whose string arguments are printed. Lower case. */
    private const PRINTING = ['_e', '_ex', 'esc_html_e', 'esc_attr_e', 'printf'];

    /** Stands for a space written as an escape in a stylesheet, while its addresses are looked for. */
    private const SPACE = "\u{E000}";

    /** Functions that return a printable value, safe to change a string inside. Lower case. */
    private const VALUE = [
        '__', '_x', '_n', '_nx', 'translate', 'esc_html__', 'esc_attr__', 'esc_html_x', 'esc_attr_x',
        'esc_html', 'esc_attr', 'esc_url', 'esc_textarea', 'wp_kses_post', 'sprintf', 'number_format_i18n',
        'escapehtml', 'escapehtmlattr', 'escapeurl', 'htmlspecialchars', 'nl2br', 't',
    ];

    /**
     * Judge one changed file.
     *
     * @param string      $path      Relative to the application root.
     * @param string|null $before    The live file, or null when the change creates it.
     * @param string|null $after     The staged file, or null when the change deletes it.
     * @return array{
     *     path: string,
     *     safe: bool,
     *     reason: string,
     *     css: ?string,
     *     text: list<array{before: string, after: string}>,
     *     structural: bool,
     *     wording: bool,
     *     blocks: list<array{before: string, after: string}>,
     *     marks: list<string>
     * }
     *   safe:       the site may render the new file before approval.
     *   reason:     when not safe, why, in words for the owner.
     *   css:        for a stylesheet, its new content, for the browser to swap in.
     *   text:       visible wording that changed, old and new, for a browser-only preview.
     *   structural: the markup changed in a way wording alone cannot show.
     *   wording:    not safe for the site to run, but only text values changed, so `text` may
     *               still be swapped in the browser.
     *   blocks:     whole elements to swap in the browser, markup before and after, where the
     *               layout changed (a new section, a moved item); see blocks().
     *   marks:      new wording inside those blocks, to point the owner at.
     */
    public static function judge(string $path, ?string $before, ?string $after): array
    {
        $result = ['path' => $path, 'safe' => false, 'reason' => '', 'css' => null, 'text' => [], 'structural' => false, 'wording' => false, 'blocks' => [], 'marks' => []];
        $extension = FileKind::extension($path);

        if ($after === null) {
            // Showing the site without a file runs nothing new.
            $result['safe'] = true;
            $result['structural'] = true;

            return $result;
        }

        if (FileKind::isBinary($path) || str_contains($after, "\0")) {
            $result['reason'] = 'Pictures and other files that are not text show after you approve.';

            return $result;
        }

        $old = $before ?? '';

        switch ($extension) {
            case 'css':
                $added = self::newHosts(self::cssAddresses($old), self::cssAddresses($after));

                if ($added !== []) {
                    $result['reason'] = 'It loads something from another website (' . implode(', ', array_slice($added, 0, 3))
                        . '), so it shows after you approve.';

                    return $result;
                }

                $result['safe'] = true;
                $result['css'] = $after;

                return $result;

            case 'json':
                try {
                    json_decode($after, false, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $result['reason'] = 'It is not valid JSON, so it cannot be shown.';

                    return $result;
                }

                return self::settings($result, $path, $old, $after);

            case 'js':
            case 'mjs':
                $result['reason'] = 'Scripts run in your browser, so a change to one shows after you approve.';

                return $result;

            case 'html':
            case 'htm':
                return self::markup($result, [$old], [$after], [], true);

            case 'twig':
                $oldTwig = self::twig($old);
                $newTwig = self::twig($after);

                if ($oldTwig['code'] !== $newTwig['code']) {
                    $result['reason'] = 'It changes template code ({{ }} or {% %}), which would run before you approve it.';

                    return $result;
                }

                return self::markup($result, $oldTwig['markup'], $newTwig['markup']);
        }

        if (SyntaxCheck::kindOf($path) === 'php') {
            $oldPhp = self::php($old);
            $newPhp = self::php($after);

            if ($oldPhp === null || $newPhp === null) {
                $result['reason'] = 'It changes PHP code, which would run before you approve it.';

                return $result;
            }

            if ($oldPhp['code'] !== $newPhp['code']) {
                $result['reason'] = 'It changes PHP code, which would run before you approve it.';

                // Only text values changed (a phone number, opening hours, a colour in a list):
                // the site still cannot run it early, but the browser can swap the old wording
                // for the new, which runs nothing.
                $oldText = implode("\n", $oldPhp['strings']);
                $newText = implode("\n", $newPhp['strings']);
                // Wording may land in a <style> on the page, so it may not start loading
                // anything from another website either.
                $newHosts = array_diff(
                    array_merge(self::cssHosts($newText), self::sourceHosts($newText)),
                    array_merge(self::cssHosts($oldText), self::sourceHosts($oldText))
                );

                if ($oldPhp['shape'] === $newPhp['shape'] && $newHosts === []) {
                    $diff = self::textChanges(self::runs($oldPhp['strings']), self::runs($newPhp['strings']));

                    if ($diff['pairs'] !== []) {
                        $result['reason'] = 'It changes a value inside PHP code, which runs only after you approve; the new wording is shown in your browser.';
                        $result['text'] = $diff['pairs'];
                        $result['wording'] = true;
                    }
                }

                return $result;
            }

            // WordPress runs the shortcodes of a pattern when a page uses it.
            $runs = preg_match('~(?:^|/)patterns/~', $path) === 1;

            return self::markup($result, $oldPhp['markup'], $newPhp['markup'], $newPhp['meta'], $runs);
        }

        $result['reason'] = ($extension === '' ? 'This kind of file' : 'A .' . $extension . ' file')
            . ' shows after you approve.';

        return $result;
    }

    /**
     * The markup rules shared by every template: nothing risky added, and the wording that
     * changed.
     *
     * @param array{path: string, safe: bool, reason: string, css: ?string, text: list<array{before: string, after: string}>, structural: bool} $result
     * @param list<string> $old Markup pieces of the live file.
     * @param list<string> $new Markup pieces of the staged file.
     * @param list<array{raw: ?string, calls: list<array{0: int, 1: bool, 2: bool}>}> $meta About each new PHP piece.
     * @return array{path: string, safe: bool, reason: string, css: ?string, text: list<array{before: string, after: string}>, structural: bool}
     */
    private static function markup(array $result, array $old, array $new, array $meta = [], bool $html = false): array
    {
        // Printed strings are pieces of their own: the page may get them with nothing between
        // ('<scr' . 'ipt>'), so the pieces are read joined both ways.
        foreach (["\n", ''] as $glue) {
            $reason = self::refusal(implode($glue, $old), implode($glue, $new));

            if ($reason !== null) {
                $result['reason'] = $reason;

                return $result;
            }
        }

        // Nothing known to be dangerous; now, is what changed known to be harmless?
        if (!PreviewGate::allows($old, $new, $meta, $html)) {
            $result['reason'] = 'It changes more than plain words and simple page markup, '
                . 'so it shows after you approve.';

            return $result;
        }

        $result['safe'] = true;
        $judged = self::wordingAndClasses($old, $new);

        if (!$judged['structural']) {
            $result['text'] = $judged['text'];

            return $result;
        }

        // New, moved or removed elements: where a changed piece of markup sits inside an element
        // that is the same before and after (its opening and closing tags unchanged), the whole
        // element is swapped in the browser, so a new section or a reordered list shows too. A
        // piece that cannot be split that way falls back to wording only, as before.
        $blocks = self::blocks($old, $new);
        $restOld = $old;
        $restNew = $new;

        foreach ($blocks['covered'] as $index) {
            $restOld[$index] = '';
            $restNew[$index] = '';
        }

        $rest = self::wordingAndClasses($restOld, $restNew);
        $result['blocks'] = $blocks['blocks'];
        $result['marks'] = $blocks['marks'];
        $result['text'] = $rest['text'];
        $result['structural'] = $rest['structural'];

        return $result;
    }

    /**
     * What some markup holds that can run, load or send, read tag by tag as a browser reads it:
     * comments are not code, a script runs to its own closing tag, the first of two attributes
     * counts, and addresses are decoded first. It reads the markup once, however broken.
     *
     * @return array{things: array<string, int>, open: array<string, int>, styles: string}
     *   things: how often each script, style block, handler, frame, form, page-level tag,
     *           shortcode block and outside address is there, keyed by its words for the owner,
     *           a zero byte, then exactly what it says.
     *   open:   how many of each element, tag or comment are never closed.
     *   styles: style attributes and any value with a bracket, decoded, for cssHosts().
     */
    private static function holdings(string $markup): array
    {
        $markup = str_replace(["\r\n", "\r"], "\n", $markup);
        $lower = strtolower($markup);
        $length = strlen($markup);
        $things = [];
        $open = [];
        $styles = [];
        $add = static function (string $words, string $what) use (&$things, &$open): void {
            // What waits inside <template> does nothing: taking it out is a change.
            $key = $words . "\0" . (($open['template'] ?? 0) > 0 ? "template\0" : '') . $what;
            $things[$key] = ($things[$key] ?? 0) + 1;
        };
        $at = 0;

        while (($at = strpos($markup, '<', $at)) !== false) {
            if (substr($markup, $at, 4) === '<!--') {
                // "<!-->" and "<!--->" are whole; any other comment ends after its own dashes.
                if (preg_match('/\G-?>|--!?>/', $markup, $end, PREG_OFFSET_CAPTURE, $at + 4) !== 1) {
                    $open['comment'] = 1;
                    break;
                }

                $at = $end[0][1] + strlen($end[0][0]);
                continue;
            }

            $next = $markup[$at + 1] ?? '';
            $closing = $next === '/';
            $start = $at + ($closing ? 2 : 1);

            if (!ctype_alpha($markup[$start] ?? '')) {
                // "<!x", "<?x" and "</ x" are read over to the next ">"; any other "<" is text.
                if (!$closing && $next !== '!' && $next !== '?') {
                    $at++;
                    continue;
                }

                $end = strpos($markup, '>', $at + 1);

                if ($end === false) {
                    $open['comment'] = 1;
                    break;
                }

                $at = $end + 1;
                continue;
            }

            $nameLength = strcspn($markup, " \t\n\f/>", $start);
            $tag = substr($lower, $start, $nameLength);
            [$attributes, $end, $closed] = self::attributes($markup, $start + $nameLength);

            if (!$closed) {
                // Its attributes are read all the same, as a file included after this one may
                // close it; and all that follows has to stay as it was.
                $add('a tag that is never closed', substr($markup, $at));
            }

            if ($closing) {
                if (($open[$tag] ?? 0) > 0 && in_array($tag, self::HOLDING, true)) {
                    $open[$tag]--;
                }

                $at = $end;
                continue;
            }

            $source = substr($markup, $at, $end - $at);

            if (isset(self::WHOLE_TAGS[$tag])) {
                $add(self::WHOLE_TAGS[$tag], $source);
            }

            foreach ($attributes as $name => $raw) {
                $name = (string) $name;
                // A stray byte would otherwise decode to nothing. What is compared is what is written.
                $value = PageMarkup::decoded(mb_scrub($raw, 'UTF-8'));

                // Alpine, htmx, Vue and Knockout run these as code, as a browser runs onclick.
                if (preg_match('/^(?:on[a-z]|x-|v-|(?:data-)?hx-|data-bind$|data-mage-init$|@|:)/', $name) === 1) {
                    $add('an event handler (onclick and the like)', $tag . ' ' . $name . '=' . $raw);
                }

                if ($name === 'srcdoc') {
                    $add('a srcdoc attribute', $raw);
                }

                // url() is read as CSS in an SVG's fill, mask and the like too.
                if ($name === 'style' || str_contains($value, '(')) {
                    $styles[] = $value;
                }

                if (in_array($name, self::ADDRESSES, true)) {
                    $many = $name === 'srcset' || $name === 'ping';

                    foreach ($many ? (preg_split('/[\s,]+/', trim($value)) ?: [$value]) : [$value] as $address) {
                        if (self::away($address)) {
                            $add(self::AWAY, $tag . ' ' . $name . '=' . $raw);
                            break;
                        }
                    }
                }
            }

            // An SVG animation can write a link or a handler after the page has loaded.
            if (in_array($tag, ['animate', 'animatetransform', 'animatemotion', 'set'], true)) {
                $target = strtolower(trim(PageMarkup::decoded(mb_scrub($attributes['attributename'] ?? '', 'UTF-8'))));

                if (preg_match('/^(?:(?:xlink:)?href$|on)/', $target) === 1) {
                    $add('an animation that changes a link or a handler', $source);
                }

                foreach (['values', 'to', 'from', 'by'] as $name) {
                    $raw = $attributes[$name] ?? '';

                    foreach (explode(';', PageMarkup::decoded(mb_scrub($raw, 'UTF-8'))) as $address) {
                        if (self::away($address)) {
                            $add(self::AWAY, $name . '=' . $raw);
                            break;
                        }
                    }
                }
            }

            // Only SVG and MathML close themselves; "<template/>" stays open.
            $selfClosed = ($tag === 'svg' || $tag === 'math') && str_ends_with($source, '/>');

            if ($tag === 'plaintext' || in_array($tag, self::HOLDING, true) && !$selfClosed) {
                $open[$tag] = ($open[$tag] ?? 0) + 1;
            }

            if (!in_array($tag, self::TEXT_ONLY, true)) {
                $at = $end;
                continue;
            }

            // The first closing tag of its own name ends it, whatever is in between.
            $close = $end;

            while (
                ($close = strpos($lower, '</' . $tag, $close)) !== false
                && strspn($markup, " \t\n\f/>", $close + strlen($tag) + 2, 1) === 0
            ) {
                $close++;
            }

            $inside = substr($markup, $end, ($close === false ? $length : $close) - $end);
            $after = $length;

            $ended = false;

            if ($close !== false) {
                [, $after, $ended] = self::attributes($markup, $close + strlen($tag) + 2);
            }

            if (!$ended) {
                $open[$tag] = ($open[$tag] ?? 0) + 1;
            }

            // "<!--" then "<script" inside a script keeps a browser from ending it where it
            // seems to end, so all that follows is taken as part of it.
            $note = $tag === 'script' ? strpos($inside, '<!--') : false;

            if ($note !== false && stripos($inside, '<script', $note) !== false) {
                $after = $length;
            }

            $element = substr($markup, $at, $after - $at);

            if ($tag === 'script') {
                $add('a script', $element);
            } elseif ($tag === 'style') {
                $add('a style block', $element);
            } elseif (preg_match('~<[a-z!/?]~i', $inside) === 1) {
                // Inside an SVG, and with scripts off, a browser reads this as markup.
                $add('markup inside the ' . $tag . ' tag', $element);
            }

            $at = $after;
        }

        preg_match_all('/<!--\s*wp:shortcode\b/i', $markup, $blocks, PREG_OFFSET_CAPTURE);
        $done = 0;

        foreach ($blocks[0] as [, $from]) {
            if ($from < $done) {
                continue;
            }

            // Only the closing marker itself ends it, not those words inside the block.
            $found = preg_match('~<!--\s*/wp:shortcode\s*-->~i', $markup, $end, PREG_OFFSET_CAPTURE, $from);
            $done = $found === 1 ? $end[0][1] : $length;
            $add('a shortcode block', substr($markup, $from, $done - $from));
        }

        return ['things' => $things, 'open' => $open, 'styles' => implode(";\n", $styles)];
    }

    /**
     * The attributes of a tag from just after its name, as written; where the tag ends; and
     * whether it ends at all.
     *
     * @return array{0: array<string, string>, 1: int, 2: bool}
     */
    public static function attributes(string $markup, int $at): array
    {
        $length = strlen($markup);
        $found = [];

        while (true) {
            $at += strspn($markup, " \t\n\f/", $at);

            if ($at >= $length) {
                return [$found, $length, false];
            }

            if ($markup[$at] === '>') {
                return [$found, $at + 1, true];
            }

            $size = 1 + strcspn($markup, " \t\n\f/>=", $at + 1);
            $name = strtolower(substr($markup, $at, $size));
            $at += $size;
            $at += strspn($markup, " \t\n\f", $at);
            $value = '';

            if (($markup[$at] ?? '') === '=') {
                $at++;
                $at += strspn($markup, " \t\n\f", $at);
                $quote = $markup[$at] ?? '';

                if ($quote === '"' || $quote === "'") {
                    $end = strpos($markup, $quote, $at + 1);

                    if ($end === false) {
                        $found[$name] ??= substr($markup, $at + 1);

                        return [$found, $length, false];
                    }

                    $value = substr($markup, $at + 1, $end - $at - 1);
                    $at = $end + 1;
                } else {
                    $size = strcspn($markup, " \t\n\f>", $at);
                    $value = substr($markup, $at, $size);
                    $at += $size;
                }
            }

            $found[$name] ??= $value;
        }
    }

    /**
     * Does this address, already decoded, lead to another website or run a script? Read as a
     * browser reads it: tabs and line breaks dropped wherever they are, spaces and control
     * characters cut from the ends, a backslash taken for a slash. Mail, telephone and text
     * message links, and pictures written into the page, do neither.
     */
    private static function away(string $address): bool
    {
        $address = str_replace('\\', '/', trim(str_replace(["\t", "\n", "\r"], '', $address), "\x00..\x20"));

        if (str_starts_with($address, '//')) {
            return true;
        }

        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $address, $scheme) !== 1) {
            return false;
        }

        return preg_match('~^(?:mailto:|tel:|sms:|data:(?:image/(?!svg)|(?:font|audio|video)/))~i', $address) !== 1;
    }

    /** Why this new markup may not be shown before approval, or null when it may. */
    private static function refusal(string $oldMarkup, string $newMarkup): ?string
    {
        // printf() can fill in a tag's name ('<%s>'), which no reading of the pieces can judge.
        // Any placeholder at all: the ways to write one are too many to list.
        $filled = '~<(?:/?[a-z][a-z0-9:-]*|/)?%(?!%)~i';

        if ($oldMarkup !== $newMarkup && preg_match($filled, $newMarkup) === 1) {
            return 'It changes a file that puts tag names together as it runs, so it shows after you approve.';
        }

        foreach (self::RISKY as $words => $pattern) {
            if (preg_match_all($pattern, $newMarkup) > preg_match_all($pattern, $oldMarkup)) {
                return 'It adds ' . $words . ', which could run before you approve it.';
            }
        }

        // Pictures and the like in attributes, and url() in a style attribute or block.
        $was = self::holdings($oldMarkup);
        $now = self::holdings($newMarkup);
        $addedHosts = array_values(array_unique(array_merge(
            array_diff(self::sourceHosts($newMarkup), self::sourceHosts($oldMarkup)),
            self::newHosts(self::cssAddresses($oldMarkup), self::cssAddresses($newMarkup)),
            self::newHosts(self::cssAddresses($was['styles']), self::cssAddresses($now['styles']))
        )));

        if ($addedHosts !== []) {
            $named = implode(', ', array_slice(array_values($addedHosts), 0, 3));

            return 'It loads something from another website (' . $named . '), so it shows after you approve.';
        }

        // The same number of scripts, handlers and the rest is not enough: each has to say what
        // one in the live file said.
        foreach ($now['things'] as $thing => $count) {
            if ($count > ($was['things'][$thing] ?? 0)) {
                $words = (string) strstr((string) $thing, "\0", true);
                return 'It adds or changes ' . $words . ($words === self::AWAY
                    ? ', so it shows after you approve.'
                    : ', which could run before you approve it.');
            }
        }

        foreach ($now['open'] as $name => $count) {
            if ($count > ($was['open'][$name] ?? 0)) {
                return 'A closing tag or the end of a comment is missing, which changes what the rest '
                    . 'of the page means, so it shows after you approve.';
            }
        }

        return null;
    }

    /**
     * Wording and class changes between two lists of markup pieces, and whether anything else
     * changed that wording alone cannot show.
     *
     * @param list<string> $old
     * @param list<string> $new
     * @return array{text: list<array<string, string>>, structural: bool}
     */
    private static function wordingAndClasses(array $old, array $new): array
    {
        $oldMarkup = implode("\n", $old);
        $newMarkup = implode("\n", $new);
        $diff = self::textChanges(self::runs($old), self::runs($new));
        $oldRuns = self::taggedRuns($old);
        $newRuns = self::taggedRuns($new);
        $classes = self::classChanges($oldRuns, $newRuns);

        return [
            'text' => self::withClasses(self::withElement($diff['pairs'], $oldRuns, $newRuns), $classes['changes']),
            // Any other change to the markup (a new element, an attribute other than a class on
            // an element whose text is known) cannot be shown by changing the page in place.
            'structural' => $diff['structural'] || !$classes['complete']
                || self::tags($oldMarkup, false) !== self::tags($newMarkup, false)
                || self::classAttributeChanges($oldMarkup, $newMarkup) !== count($classes['changes']),
        ];
    }

    /** Elements whose content is not markup: their insides are skipped, not parsed. */
    private const RAW_TEXT = ['script', 'style', 'textarea', 'title'];

    /** Elements with no closing tag. */
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /** The most elements one file may swap, and the longest markup one swap may carry. */
    private const MAX_BLOCKS = 40;
    private const MAX_BLOCK_BYTES = 100000;

    /**
     * The elements to swap in the browser for markup pieces that changed in more than wording.
     *
     * Piece by piece (the code is the same before and after, so the pieces line up): the lines
     * that changed are found, and for each run of them the innermost element around it whose
     * opening and closing tags sit on unchanged lines in both versions. That element, whole,
     * before and after, is one swap. A piece where any run has no such element is left out, and
     * its wording is shown the old way instead. Never html, head or body.
     *
     * @param list<string> $old
     * @param list<string> $new
     * @return array{blocks: list<array{before: string, after: string}>, covered: list<int>, marks: list<string>}
     *   covered: the indexes of the pieces the blocks show in full.
     *   marks:   wording that is new inside the blocks, to point the owner at on the page.
     */
    public static function blocks(array $old, array $new): array
    {
        $none = ['blocks' => [], 'covered' => [], 'marks' => []];

        if (count($old) !== count($new)) {
            return $none;
        }

        $blocks = [];
        $covered = [];
        $marks = [];

        foreach ($new as $index => $after) {
            $before = $old[$index] ?? '';

            if ($before === $after) {
                continue;
            }

            $found = self::pieceBlocks($before, $after);

            if ($found === null) {
                continue;
            }

            foreach ($found as $block) {
                $blocks[] = $block;
                array_push($marks, ...self::newWords($block['before'], $block['after']));
            }

            $covered[] = $index;

            if (count($blocks) > self::MAX_BLOCKS) {
                return $none;
            }
        }

        return ['blocks' => $blocks, 'covered' => $covered, 'marks' => array_values(array_unique(array_slice($marks, 0, 50)))];
    }

    /**
     * Wording the new markup has that the old did not: new or changed text, each run once for
     * each time it is new. Used to point the owner at a change on the page.
     *
     * @return list<string>
     */
    public static function newWords(string $before, string $after): array
    {
        $was = array_count_values(self::runs([$before]));
        $new = [];

        foreach (self::runs([$after]) as $words) {
            // A form's code is never on the page: the site draws the form there.
            if (preg_match('~^\[(?:contact-form-7|wpforms|gravityform|ninja_form|fluentform|wgl_contact_form)(?=[\s/\]])[^\]]*\]$~D', trim($words)) === 1) {
                continue;
            }

            if (($was[$words] ?? 0) > 0) {
                $was[$words]--;
                continue;
            }

            $new[] = $words;
        }

        return $new;
    }

    /**
     * The swaps for one piece of markup, or null when some changed lines have no unchanged
     * element around them.
     *
     * @return list<array{before: string, after: string}>|null
     */
    private static function pieceBlocks(string $before, string $after): ?array
    {
        $oldLines = explode("\n", $before);
        $newLines = explode("\n", $after);
        $matched = self::matchLines($oldLines, $newLines);

        if ($matched === null) {
            return null;
        }

        [$map, $hunks] = $matched;

        if ($hunks === []) {
            return [];
        }

        $oldElements = self::elements($before);
        $newElements = self::elements($after);
        $newAt = [];

        foreach ($newElements as $element) {
            $newAt[$element['line'] . ':' . $element['col']] = $element;
        }

        // Where each line starts, to place a one-line element by its offset.
        $oldOffsets = [];
        $offset = 0;

        foreach ($oldLines as $number => $line) {
            $oldOffsets[$number] = $offset;
            $offset += strlen($line) + 1;
        }

        // Each swap as [start, end] in the old markup, then the old and new markup.
        $chosen = [];

        foreach ($hunks as [$oldStart, $oldEnd, $newStart, $newEnd]) {
            // One line that is one whole element, changed into one line that is one whole element
            // of the same kind (a heading, a list item, a paragraph): that element alone.
            if ($oldEnd - $oldStart === 1 && $newEnd - $newStart === 1) {
                $oldOne = self::wholeElement($oldLines[$oldStart]);
                $newOne = self::wholeElement($newLines[$newStart]);

                if (
                    $oldOne !== null && $newOne !== null && $oldOne[0] === $newOne[0]
                    && !in_array($oldOne[0], ['html', 'head', 'body'], true)
                ) {
                    $at = $oldOffsets[$oldStart] + (strlen($oldLines[$oldStart]) - strlen(ltrim($oldLines[$oldStart])));
                    $chosen[$at] = [$at, $at + strlen($oldOne[1]), $oldOne[1], $newOne[1]];
                    continue;
                }
            }

            $best = null;

            foreach ($oldElements as $element) {
                if ($element['openEndLine'] >= $oldStart || $element['closeLine'] < $oldEnd) {
                    continue;
                }

                if (!isset($map[$element['line']], $map[$element['openEndLine']], $map[$element['closeLine']], $map[$element['endLine']])) {
                    continue;
                }

                $twin = $newAt[$map[$element['line']] . ':' . $element['col']] ?? null;

                if (
                    $twin === null || $twin['tag'] !== $element['tag']
                    || $twin['openEndLine'] !== $map[$element['openEndLine']]
                    || $twin['closeLine'] !== $map[$element['closeLine']]
                    || $twin['endLine'] !== $map[$element['endLine']]
                    || $twin['openEndLine'] >= $newStart || $twin['closeLine'] < $newEnd
                ) {
                    continue;
                }

                // The innermost: the one that starts last.
                if ($best === null || $element['start'] > $best[0]['start']) {
                    $best = [$element, $twin];
                }
            }

            if ($best === null || in_array($best[0]['tag'], ['html', 'head', 'body'], true)) {
                return null;
            }

            [$element, $twin] = $best;
            $chosen[$element['start']] = [
                $element['start'],
                $element['end'],
                substr($before, $element['start'], $element['end'] - $element['start']),
                substr($after, $twin['start'], $twin['end'] - $twin['start']),
            ];
        }

        // A swap inside another one goes with it. In page order.
        ksort($chosen);
        $blocks = [];

        foreach ($chosen as $start => [$from, $to, $old, $new]) {
            foreach ($chosen as $otherStart => [$otherFrom, $otherTo]) {
                if ($otherStart !== $start && $otherFrom <= $from && $otherTo >= $to) {
                    continue 2;
                }
            }

            if (strlen($old) > self::MAX_BLOCK_BYTES || strlen($new) > self::MAX_BLOCK_BYTES) {
                return null;
            }

            $blocks[] = ['before' => $old, 'after' => $new];
        }

        return $blocks;
    }

    /**
     * A line that is exactly one element with its closing tag, as [tag, the trimmed line], or
     * null. `<li>A</li>` is; `<li>A</li><li>B</li>` and `<p>Text` are not.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function wholeElement(string $line): ?array
    {
        $trimmed = trim($line);

        if ($trimmed === '' || $trimmed[0] !== '<') {
            return null;
        }

        foreach (self::elements($trimmed) as $element) {
            if ($element['start'] === 0 && $element['end'] === strlen($trimmed)) {
                return [$element['tag'], $trimmed];
            }
        }

        return null;
    }

    /**
     * Which lines of two texts are the same (trailing spaces ignored), and the runs between.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return array{0: array<int, int>, 1: list<array{0: int, 1: int, 2: int, 3: int}>}|null
     *   [old line => new line for every unchanged line, runs as [oldStart, oldEnd, newStart, newEnd]]
     *   with exclusive ends; null when the changed middle is too large to align.
     */
    private static function matchLines(array $a, array $b): ?array
    {
        $a = array_map('rtrim', $a);
        $b = array_map('rtrim', $b);
        $n = count($a);
        $m = count($b);
        $map = [];
        $start = 0;

        while ($start < $n && $start < $m && $a[$start] === $b[$start]) {
            $map[$start] = $start;
            $start++;
        }

        $endA = $n;
        $endB = $m;

        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            $endA--;
            $endB--;
            $map[$endA] = $endB;
        }

        $rows = $endA - $start;
        $cols = $endB - $start;

        if ($rows * $cols > 250000) {
            return null;
        }

        // Longest common subsequence of the middle, row by row.
        $length = array_fill(0, $rows + 1, array_fill(0, $cols + 1, 0));

        for ($i = $rows - 1; $i >= 0; $i--) {
            for ($j = $cols - 1; $j >= 0; $j--) {
                $length[$i][$j] = $a[$start + $i] === $b[$start + $j]
                    ? $length[$i + 1][$j + 1] + 1
                    : max($length[$i + 1][$j], $length[$i][$j + 1]);
            }
        }

        $hunks = [];
        $i = 0;
        $j = 0;
        $runA = null;
        $runB = null;

        while ($i < $rows || $j < $cols) {
            if ($i < $rows && $j < $cols && $a[$start + $i] === $b[$start + $j]) {
                if ($runA !== null) {
                    $hunks[] = [$runA, $start + $i, $runB, $start + $j];
                    $runA = null;
                }

                $map[$start + $i] = $start + $j;
                $i++;
                $j++;
            } else {
                if ($runA === null) {
                    $runA = $start + $i;
                    $runB = $start + $j;
                }

                if ($j < $cols && ($i >= $rows || $length[$i][$j + 1] >= $length[$i + 1][$j])) {
                    $j++;
                } else {
                    $i++;
                }
            }
        }

        if ($runA !== null) {
            $hunks[] = [$runA, $start + $rows, $runB, $start + $cols];
        }

        ksort($map);

        return [$map, $hunks];
    }

    /**
     * The elements in some markup with both an opening and a closing tag, with where each sits:
     * byte offsets (start of the opening tag, end of the closing tag) and line numbers (from 0)
     * of the opening tag's start and end and the closing tag's start and end. `col` is the
     * opening tag's byte offset within its line. A closing tag with no open match is ignored;
     * elements a later closing tag closes implicitly are dropped.
     *
     * @return list<array{tag: string, start: int, end: int, line: int, col: int, openEndLine: int, closeLine: int, endLine: int}>
     */
    private static function elements(string $markup): array
    {
        $lineStarts = [0];
        $offset = 0;

        while (($found = strpos($markup, "\n", $offset)) !== false) {
            $lineStarts[] = $found + 1;
            $offset = $found + 1;
        }

        $lineOf = static function (int $position) use ($lineStarts): int {
            $low = 0;
            $high = count($lineStarts) - 1;

            while ($low < $high) {
                $mid = intdiv($low + $high + 1, 2);

                if ($lineStarts[$mid] <= $position) {
                    $low = $mid;
                } else {
                    $high = $mid - 1;
                }
            }

            return $low;
        };

        $elements = [];
        $stack = [];
        $position = 0;
        $length = strlen($markup);
        $pattern = '/<!--.*?-->|<![^>]*>|<\/([a-zA-Z][a-zA-Z0-9:-]*)\s*>|<([a-zA-Z][a-zA-Z0-9:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/s';

        while ($position < $length && preg_match($pattern, $markup, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
            $at = (int) $m[0][1];
            $end = $at + strlen($m[0][0]);
            $position = $end;

            if (($m[1][0] ?? '') !== '' && (int) $m[1][1] >= 0) {
                $name = strtolower($m[1][0]);

                for ($k = count($stack) - 1; $k >= 0; $k--) {
                    if ($stack[$k]['tag'] === $name) {
                        $open = $stack[$k];
                        array_splice($stack, $k);
                        $elements[] = [
                            'tag' => $name,
                            'start' => $open['start'],
                            'end' => $end,
                            'line' => $lineOf($open['start']),
                            'col' => $open['start'] - $lineStarts[$lineOf($open['start'])],
                            'openEndLine' => $lineOf($open['openEnd'] - 1),
                            'closeLine' => $lineOf($at),
                            'endLine' => $lineOf($end - 1),
                        ];
                        break;
                    }
                }

                continue;
            }

            if (($m[2][0] ?? '') === '' || (int) ($m[2][1] ?? -1) < 0) {
                continue;
            }

            $name = strtolower($m[2][0]);

            if (in_array($name, self::VOID, true) || str_ends_with(rtrim($m[3][0] ?? ''), '/')) {
                continue;
            }

            if (in_array($name, self::RAW_TEXT, true)) {
                // The inside is text, not markup: jump to the closing tag.
                $close = stripos($markup, '</' . $name, $end);

                if ($close === false) {
                    break;
                }

                $closeEnd = strpos($markup, '>', $close);

                if ($closeEnd === false) {
                    break;
                }

                $elements[] = [
                    'tag' => $name,
                    'start' => $at,
                    'end' => $closeEnd + 1,
                    'line' => $lineOf($at),
                    'col' => $at - $lineStarts[$lineOf($at)],
                    'openEndLine' => $lineOf($end - 1),
                    'closeLine' => $lineOf($close),
                    'endLine' => $lineOf($closeEnd),
                ];
                $position = $closeEnd + 1;
                continue;
            }

            $stack[] = ['tag' => $name, 'start' => $at, 'openEnd' => $end];
        }

        return $elements;
    }

    /**
     * A PHP file split into its code and the markup it prints. The code is every token that
     * is not whitespace, a comment, inline HTML, or a string in a printing position; those are
     * replaced by placeholders, so two files have the same code exactly when only their
     * markup, their printed strings, their comments or their spacing differ.
     *
     * @return array{code: string, markup: list<string>, meta: list<array{raw: ?string, calls: array<mixed>}>, shape: string, strings: list<string>}|null Null when PHP cannot tokenise it.
     *   meta, beside markup: the string as written, the printf() call it is in, and whether it
     *   is that call's format.
     */
    public static function php(string $source): ?array
    {
        try {
            $tokens = token_get_all($source);
        } catch (\Throwable) {
            return null;
        }

        // Significant tokens only, each as [id, text]; single characters get id 0.
        $significant = [];

        foreach ($tokens as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $significant[] = [$token[0], $token[1]];
            } else {
                $significant[] = [0, $token];
            }
        }

        $code = [];
        $markup = [];
        // The same file with EVERY string a placeholder, and the strings in order: two files
        // with the same shape differ only in text values, which a browser can swap as wording.
        $shape = [];
        $strings = [];
        $meta = [];
        // For each open bracket, where it is and which argument we are in.
        $calls = [];
        // For each printf(), whether its format is written out.
        $whole = [];
        $inHeredoc = false;
        // One entry per open bracket: the function name before "(", or a marker.
        $stack = [];
        $echo = false;
        // Inside <<<'X' a backslash is only a backslash.
        $asWritten = false;
        // Between backticks is a command for the server, never words.
        $command = false;
        $count = count($significant);

        for ($i = 0; $i < $count; $i++) {
            [$id, $text] = $significant[$i];

            if ($id === T_INLINE_HTML) {
                $code[] = '~html~';
                $shape[] = '~html~';
                $markup[] = $text;
                $meta[] = ['raw' => null, 'calls' => []];
                $strings[] = $text;
                continue;
            }

            if ($id === T_OPEN_TAG_WITH_ECHO || $id === T_ECHO || $id === T_PRINT) {
                $echo = true;
                $code[] = strtolower(trim($text));
                $shape[] = strtolower(trim($text));
                continue;
            }

            if ($id === T_OPEN_TAG || $id === T_CLOSE_TAG) {
                $echo = false;
                $stack = [];
                $calls = [];
                $code[] = $id === T_OPEN_TAG ? '<?php' : '?>';
                $shape[] = $id === T_OPEN_TAG ? '<?php' : '?>';
                continue;
            }

            if ($id === 0 && $text === ';') {
                $echo = false;
            } elseif ($id === 0 && $text === '`') {
                $command = !$command;
            }

            if ($id === 0 && $text === '(') {
                $stack[] = self::callee($significant, $i);
            } elseif ($id === 0 && $text === '[') {
                $stack[] = '#array';
            } elseif ($id === 0 && ($text === ')' || $text === ']')) {
                array_pop($stack);
                array_pop($calls);
            } elseif ($id === 0 && $text === ',' && $calls !== []) {
                $calls[count($calls) - 1][1]++;
            }

            if ($id === 0 && ($text === '(' || $text === '[')) {
                $calls[] = [$i, 0];
            }

            if ($id === T_START_HEREDOC) {
                $asWritten = str_contains($text, "'");
                $inHeredoc = true;
            } elseif ($id === T_END_HEREDOC) {
                $asWritten = false;
                $inHeredoc = false;
            }

            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                $value = $asWritten ? $text : self::unquote($id, $text, $inHeredoc);
                $shape[] = '~s~';
                $strings[] = $value;

                if (!$command && self::printed($significant, $i, $stack, $echo)) {
                    $code[] = '~text~';
                    $markup[] = $value;
                    $around = [];

                    foreach ($stack as $depth => $called) {
                        if ($called === 'printf' || $called === 'sprintf') {
                            $open = $calls[$depth][0];
                            $whole[$open] ??= self::writtenOut($significant, $open);
                            $around[] = [$open, $calls[$depth][1] === 0, $whole[$open]];
                        }
                    }

                    $meta[] = ['raw' => $text, 'calls' => $around];
                    continue;
                }

                $code[] = $text;
                continue;
            }

            $code[] = $text;
            $shape[] = $text;
        }

        return [
            'code' => implode("\x1F", $code),
            'markup' => $markup,
            'meta' => $meta,
            'shape' => implode("\x1F", $shape),
            'strings' => $strings,
        ];
    }

    /**
     * What a "(" belongs to: a function or method name in lower case, '#group' for a plain
     * bracket, or '#dynamic' for a call through a variable or an expression, which is never
     * safe to change a string inside.
     *
     * @param list<array{0: int, 1: string}> $tokens
     */
    private static function callee(array $tokens, int $i): string
    {
        $previous = $tokens[$i - 1] ?? [0, ''];

        if (
            $previous[0] === T_STRING || (defined('T_NAME_QUALIFIED') && $previous[0] === T_NAME_QUALIFIED)
            || (defined('T_NAME_FULLY_QUALIFIED') && $previous[0] === T_NAME_FULLY_QUALIFIED)
        ) {
            $name = strtolower(ltrim($previous[1], '\\'));
            $slash = strrpos($name, '\\');

            return $slash === false ? $name : substr($name, $slash + 1);
        }

        if ($previous[0] === T_VARIABLE || ($previous[0] === 0 && in_array($previous[1], [')', ']', '}'], true))) {
            return '#dynamic';
        }

        // Their brackets hold code or a file to run, however plain the string looks.
        if (in_array($previous[0], [T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
            return '#dynamic';
        }

        return '#group';
    }

    /**
     * Is the string at $i printed and nothing else? Its neighbours must be printing syntax (a
     * concatenation, a bracket, a comma, a ternary), every open bracket must belong to a printing
     * or value function, and the statement must print: an echo, or a printing function on the
     * outside.
     *
     * @param list<array{0: int, 1: string}> $tokens
     * @param list<string>                   $stack
     */
    private static function printed(array $tokens, int $i, array $stack, bool $echo): bool
    {
        $before = $tokens[$i - 1] ?? [0, ''];
        $after = $tokens[$i + 1] ?? [0, ''];

        // Inside a double-quoted string the neighbours are the quote and the variables.
        if ($tokens[$i][0] === T_ENCAPSED_AND_WHITESPACE) {
            return $echo && $stack === [];
        }

        $beforeOk = in_array($before[0], [T_ECHO, T_PRINT, T_OPEN_TAG_WITH_ECHO], true)
            || ($before[0] === 0 && in_array($before[1], ['(', ',', '.', '?', ':'], true))
            || (defined('T_COALESCE') && $before[0] === T_COALESCE);
        $afterOk = $after[0] === T_CLOSE_TAG
            || ($after[0] === 0 && in_array($after[1], [')', ',', '.', ';', '?', ':'], true))
            || (defined('T_COALESCE') && $after[0] === T_COALESCE);

        if (!$beforeOk || !$afterOk) {
            return false;
        }

        foreach ($stack as $entry) {
            if (!in_array($entry, self::PRINTING, true) && !in_array($entry, self::VALUE, true) && $entry !== '#group') {
                return false;
            }
        }

        $outermost = $stack[0] ?? null;

        return $echo || ($outermost !== null && in_array($outermost, self::PRINTING, true));
    }

    /**
     * Is the first argument after this bracket only strings, joined or translated? With a variable
     * in it, nobody can tell where on the page the rest of the call lands.
     *
     * @param list<array{0: int, 1: string}> $tokens
     */
    private static function writtenOut(array $tokens, int $open): bool
    {
        for ($i = $open + 1, $depth = 0; isset($tokens[$i]); $i++) {
            [$id, $text] = $tokens[$i];

            if ($id === 0 && ($text === ')' || $text === ',') && $depth === 0) {
                return true;
            }

            $depth += $id === 0 ? ['(' => 1, ')' => -1][$text] ?? 0 : 0;
            $known = $id === T_CONSTANT_ENCAPSED_STRING || ($id === 0 && in_array($text, ['(', ')', ',', '.'], true))
                || in_array($text, ['__', '_x', 'esc_html__', 'esc_attr__', 'esc_html_x', 'esc_attr_x'], true);

            if (!$known) {
                return false;
            }
        }

        return false;
    }

    private static function unquote(int $id, string $text, bool $heredoc = false): string
    {
        if ($id === T_CONSTANT_ENCAPSED_STRING) {
            $text = ltrim($text, 'bB');

            if (strlen($text) < 2) {
                return $text;
            }

            $quote = $text[0];
            $text = substr($text, 1, -1);

            if ($quote === "'") {
                return str_replace(["\\'", '\\\\'], ["'", '\\'], $text);
            }
        }

        // Only PHP's own escapes; before anything else the backslash stays on the page. \" is
        // one in double quotes and not in a heredoc.
        $pattern = '/\\\\([ntrvef\\\\$]|[0-7]{1,3}|[xX][0-9a-fA-F]{1,2}|u\{[0-9a-fA-F]+\}'
            . ($heredoc ? '' : '|"') . ')/';

        return (string) preg_replace_callback($pattern, static function (array $m): string {
            $plain = [
                'n' => "\n", 't' => "\t", 'r' => "\r", 'v' => "\v", 'e' => "\x1B", 'f' => "\f",
                '\\' => '\\', '$' => '$', '"' => '"',
            ];
            $escape = $m[1];

            if (isset($plain[$escape])) {
                return $plain[$escape];
            }

            if ($escape[0] === 'x' || $escape[0] === 'X') {
                return chr((int) hexdec(substr($escape, 1)));
            }

            if ($escape[0] === 'u') {
                $code = hexdec(substr($escape, 2, -1));

                return $code < 0x110000 ? (string) mb_chr((int) $code, 'UTF-8') : '';
            }

            return chr(octdec($escape) & 255);
        }, $text);
    }

    /**
     * A Twig template split into its tags and the text between them. Comments are dropped.
     *
     * @return array{code: string, markup: list<string>}
     */
    public static function twig(string $source): array
    {
        $source = (string) preg_replace('/\{#.*?#\}/s', '', $source);
        $parts = preg_split('/(\{\{.*?\}\}|\{%.*?%\})/s', $source, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$source];
        $code = [];
        $markup = [];

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                // Spacing inside a tag means nothing to Twig: "{{ title }}" is "{{title}}".
                $tag = (string) preg_replace('/\s+/', ' ', $part);
                $code[] = (string) preg_replace(['/^(\{[{%]-?) /', '/ (-?[}%]\})$/'], ['$1', '$1'], $tag);
            } else {
                $markup[] = $part;
            }
        }

        return ['code' => implode("\x1F", $code), 'markup' => $markup];
    }

    /**
     * The pieces of visible text in some markup: what lies between tags, entities decoded and
     * spaces collapsed, without comments. Pieces with no letter or digit are left out.
     *
     * @param list<string> $markup
     * @return list<string>
     */
    public static function runs(array $markup): array
    {
        $runs = [];

        foreach ($markup as $piece) {
            $piece = (string) preg_replace('/<!--.*?-->/s', ' ', $piece);

            foreach (preg_split('/<[^>]*>/', $piece) ?: [] as $text) {
                $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text = trim((string) preg_replace('/\s+/u', ' ', $text));

                if ($text !== '' && preg_match('/[\p{L}\p{N}]/u', $text) === 1) {
                    $runs[] = mb_substr($text, 0, 400);
                }
            }
        }

        return $runs;
    }

    /** The tag names in some markup, in order, to see whether the structure moved. */
    private static function tags(string $markup, bool $namesOnly = true): string
    {
        if ($namesOnly) {
            preg_match_all('/<\/?([a-zA-Z][a-zA-Z0-9-]*)|<!--\s*(\/?wp:[a-z0-9\/-]+)/', $markup, $matches, PREG_SET_ORDER);

            return implode(' ', array_map(static fn (array $m): string => strtolower(($m[2] ?? '') !== '' ? $m[2] : $m[0]), $matches));
        }

        // Whole tags with their attributes, except class, which classChanges() deals with.
        preg_match_all('/<\/?[a-zA-Z][^>]*>|<!--\s*\/?wp:[^>]*-->/', (string) preg_replace('/<!--(?!\s*\/?wp:).*?-->/s', '', $markup), $matches);

        return implode("\x1F", array_map(
            static fn (string $tag): string => (string) preg_replace(['/\sclass\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '/\s+/'], ['', ' '], $tag),
            $matches[0]
        ));
    }

    /**
     * How many opening tags changed their class, tag by tag; -1 when the tags do not line up.
     * Compared with the class changes classChanges() could place on an element by its text, so a
     * class changed on an element with no text of its own marks the change as structural.
     */
    private static function classAttributeChanges(string $old, string $new): int
    {
        $classes = static function (string $markup): array {
            preg_match_all('/<[a-zA-Z][^>]*>/', (string) preg_replace('/<!--.*?-->/s', '', $markup), $tags);

            return array_map(
                static fn (string $tag): string => preg_match('/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $c) === 1
                    ? trim(($c[1] ?? '') . ($c[2] ?? '') . ($c[3] ?? ''))
                    : "\0",
                $tags[0]
            );
        };

        $before = $classes($old);
        $after = $classes($new);

        if (count($before) !== count($after)) {
            return -1;
        }

        return count(array_filter(array_keys($after), static fn (int $i): bool => $before[$i] !== $after[$i]));
    }

    /**
     * Visible text with the element it sits in: its tag name and class, from the innermost open
     * tag in the same piece of markup.
     *
     * @param list<string> $markup
     * @return list<array{text: string, tag: string, class: ?string}>
     */
    public static function taggedRuns(array $markup): array
    {
        $runs = [];
        $void = ['br', 'img', 'input', 'hr', 'meta', 'link', 'source', 'wbr', 'area', 'col', 'embed', 'track'];

        foreach ($markup as $piece) {
            $piece = (string) preg_replace('/<!--.*?-->/s', ' ', $piece);
            $stack = [];

            foreach (preg_split('/(<[^>]*>)/', $piece, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
                if ($part !== '' && $part[0] === '<') {
                    if (preg_match('#^</\s*([a-zA-Z][a-zA-Z0-9-]*)#', $part, $close) === 1) {
                        array_pop($stack);
                    } elseif (
                        preg_match('#^<([a-zA-Z][a-zA-Z0-9-]*)#', $part, $open) === 1
                        && !in_array(strtolower($open[1]), $void, true) && !str_ends_with(rtrim($part, '> '), '/')
                    ) {
                        $class = preg_match('/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $part, $c) === 1
                            ? trim(($c[1] ?? '') . ($c[2] ?? '') . ($c[3] ?? ''))
                            : null;
                        $stack[] = ['tag' => strtolower($open[1]), 'class' => $class];
                    }

                    continue;
                }

                $text = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text = trim((string) preg_replace('/\s+/u', ' ', $text));

                if ($text !== '' && preg_match('/[\p{L}\p{N}]/u', $text) === 1) {
                    $top = $stack === [] ? ['tag' => '', 'class' => null] : $stack[count($stack) - 1];
                    $runs[] = ['text' => mb_substr($text, 0, 400), 'tag' => $top['tag'], 'class' => $top['class']];
                }
            }
        }

        return $runs;
    }

    /**
     * Class changes on elements whose text is known, so the browser can set them on the element
     * it finds by that text. Only when the two files have the same number of text pieces, so
     * the pieces line up one to one; `complete` is false when a class changed that cannot be
     * placed this way.
     *
     * @param list<array{text: string, tag: string, class: ?string}> $old
     * @param list<array{text: string, tag: string, class: ?string}> $new
     * @return array{changes: list<array{before: string, after: string, tag: string, was: string, class: string}>, complete: bool}
     */
    private static function classChanges(array $old, array $new): array
    {
        $changes = [];
        $changed = 0;

        foreach ($new as $i => $run) {
            $was = $old[$i] ?? null;

            if ($was !== null && $was['class'] !== $run['class']) {
                $changed++;

                $class = (string) $run['class'];

                if (
                    count($old) === count($new) && $was['tag'] === $run['tag'] && $run['tag'] !== ''
                    && preg_match('/^[A-Za-z0-9_ -]{0,200}$/D', $class) === 1
                ) {
                    $changes[] = ['before' => $was['text'], 'after' => $run['text'], 'tag' => $run['tag'], 'was' => (string) $was['class'], 'class' => $class];
                }
            }
        }

        return ['changes' => $changes, 'complete' => count($changes) === $changed && count($old) === count($new)];
    }

    /**
     * Each wording pair with the kind of element its old words sit in (`in`, a tag name), where
     * the two files settle it. The same words are often read in several places on a page (a
     * heading "Rooms" and a menu link "Rooms", which is another file): the browser changes them
     * only in the kind of element named here, so the preview shows what publishing will change.
     *
     * Settled means all of this. The two versions hold the same number of pieces of text, piece
     * for piece in the same kind of element, so only words changed and piece i before is piece i
     * after. Every piece that made exactly this change of words sits in one kind of element.
     * And that element has a plain HTML name: a name with a dash may be a template's own
     * component, which the browser never sees under that name.
     *
     * Anything else gets no `in` and is changed wherever it is read, as before: markup that
     * changed with the words, words with no element of their own in their piece of markup (PHP
     * prints the tag), the same change made in two kinds of element. Two elements of one kind
     * with the same words cannot be told apart.
     *
     * @param list<array{before: string, after: string}>                  $pairs
     * @param list<array{text: string, tag: string, class: ?string}> $old
     * @param list<array{text: string, tag: string, class: ?string}> $new
     * @return list<array<string, string>>
     */
    private static function withElement(array $pairs, array $old, array $new): array
    {
        if (count($old) !== count($new) || array_column($old, 'tag') !== array_column($new, 'tag')) {
            return $pairs;
        }

        foreach ($pairs as $index => $pair) {
            $tags = [];

            foreach ($old as $i => $run) {
                if ($run['text'] === $pair['before'] && $new[$i]['text'] === $pair['after']) {
                    $tags[$run['tag']] = true;
                }
            }

            $tag = count($tags) === 1 ? (string) array_key_first($tags) : '';

            if (preg_match('/^[a-z][a-z0-9]{0,30}$/D', $tag) === 1) {
                $pairs[$index]['in'] = $tag;
            }
        }

        return $pairs;
    }

    /**
     * Wording pairs with class changes merged in: a class change on an element whose wording
     * also changed rides on that pair; one on an element whose wording did not is its own pair.
     *
     * @param list<array{before: string, after: string}>                              $pairs
     * @param list<array{before: string, after: string, tag: string, was: string, class: string}> $classes
     * @return list<array<string, string>>
     */
    private static function withClasses(array $pairs, array $classes): array
    {
        foreach ($classes as $change) {
            $merged = false;

            foreach ($pairs as $index => $pair) {
                if ($pair['before'] === $change['before'] && $pair['after'] === $change['after']) {
                    $pairs[$index] += ['tag' => $change['tag'], 'was' => $change['was'], 'class' => $change['class']];
                    $merged = true;
                    break;
                }
            }

            if (!$merged) {
                $pairs[] = $change;
            }
        }

        return $pairs;
    }

    /**
     * Which pieces of text were replaced by which. Pieces that were only added or only removed
     * cannot be shown by changing words in place, so they mark the change as structural.
     *
     * @param list<string> $old
     * @param list<string> $new
     * @return array{pairs: list<array{before: string, after: string}>, structural: bool}
     */
    public static function textChanges(array $old, array $new): array
    {
        $start = 0;
        $oldEnd = count($old);
        $newEnd = count($new);

        while ($start < $oldEnd && $start < $newEnd && $old[$start] === $new[$start]) {
            $start++;
        }

        while ($oldEnd > $start && $newEnd > $start && $old[$oldEnd - 1] === $new[$newEnd - 1]) {
            $oldEnd--;
            $newEnd--;
        }

        $removed = array_slice($old, $start, $oldEnd - $start);
        $added = array_slice($new, $start, $newEnd - $start);

        if ($removed === [] && $added === []) {
            return ['pairs' => [], 'structural' => false];
        }

        // Small middles get a proper alignment; a large one is a rewrite, shown as structural.
        if (count($removed) * count($added) > 40000) {
            return ['pairs' => [], 'structural' => true];
        }

        $blocks = self::replaceBlocks($removed, $added);
        $pairs = [];
        $structural = false;

        foreach ($blocks as [$from, $to]) {
            if (count($from) !== count($to)) {
                $structural = true;
            }

            foreach (array_map(null, $from, $to) as [$a, $b]) {
                if (is_string($a) && is_string($b) && $a !== $b) {
                    $pairs[] = ['before' => $a, 'after' => $b];
                }
            }
        }

        return ['pairs' => array_slice($pairs, 0, 100), 'structural' => $structural];
    }

    /**
     * The longest common subsequence of two short lists, returned as the runs between matches:
     * a list of [removed pieces, added pieces].
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{0: list<string>, 1: list<string>}>
     */
    private static function replaceBlocks(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $length = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $length[$i][$j] = $a[$i] === $b[$j]
                    ? $length[$i + 1][$j + 1] + 1
                    : max($length[$i + 1][$j], $length[$i][$j + 1]);
            }
        }

        $blocks = [];
        $from = [];
        $to = [];
        $i = 0;
        $j = 0;

        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                if ($from !== [] || $to !== []) {
                    $blocks[] = [$from, $to];
                    $from = [];
                    $to = [];
                }

                $i++;
                $j++;
            } elseif ($j < $m && ($i >= $n || $length[$i][$j + 1] >= $length[$i + 1][$j])) {
                $to[] = $b[$j++];
            } else {
                $from[] = $a[$i++];
            }
        }

        if ($from !== [] || $to !== []) {
            $blocks[] = [$from, $to];
        }

        return $blocks;
    }

    /**
     * The other websites some markup loads a picture, video or other file from on its own,
     * through src, srcset, poster or data attributes. A link (href) loads nothing until it is
     * followed, so it is not counted.
     *
     * @return list<string>
     */
    public static function sourceHosts(string $markup): array
    {
        preg_match_all('/\b(?:src|srcset|poster|data|background)\s*=\s*["\']?\s*((?:https?:)?\/\/[^\/"\'\s>]+)/i', $markup, $found);
        $hosts = [];

        foreach ($found[1] as $address) {
            $hosts[] = strtolower((string) preg_replace('#^(?:https?:)?//#i', '', $address));
        }

        return array_values(array_unique($hosts));
    }

    /**
     * The other websites a stylesheet loads from, through url(), @import or image-set().
     *
     * @return list<string>
     */
    public static function cssHosts(string $css): array
    {
        return self::newHosts([], self::cssAddresses($css));
    }

    private static function host(string $address): string
    {
        $rest = (string) preg_replace('#^(?:[a-z][a-z0-9+.-]*:)?/*#i', '', $address);

        return strtolower(substr($rest, 0, strcspn($rest, '/?#')));
    }

    /**
     * The hosts of addresses that are there more often than they were: the same website with
     * another path is another request, and can carry something with it.
     *
     * @param array<string, int> $was
     * @param array<string, int> $now
     * @return list<string>
     */
    private static function newHosts(array $was, array $now): array
    {
        $hosts = [];

        foreach ($now as $address => $count) {
            if ($count > ($was[$address] ?? 0)) {
                // The first two characters say which reading of the stylesheet found it.
                $hosts[] = self::host(substr((string) $address, 2));
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * A settings file of a block theme: theme.json or one of its style variations. WordPress
     * writes its values into a <style> on the page without escaping them, so they are read before
     * it is shown early. Other JSON is left: nothing says how the site's code prints it.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function settings(array $result, string $path, string $before, string $after): array
    {
        if (preg_match('~(?:^|/)(?:theme\.json|styles/(?:[^/]+/)*[^/]+\.json)$~D', $path) !== 1) {
            $result['reason'] = 'Data and settings files show after you approve.';

            return $result;
        }

        [$oldTags, $oldCss] = self::values(json_decode($before, true));
        [$newTags, $newCss] = self::values(json_decode($after, true));

        if (array_diff_assoc($newTags, $oldTags) !== []) {
            $result['reason'] = 'It adds code to a theme setting, so it shows after you approve.';

            return $result;
        }

        $added = self::newHosts(self::cssAddresses($oldCss), self::cssAddresses($newCss));

        if ($added !== []) {
            $result['reason'] = 'It loads something from another website (' . implode(', ', array_slice($added, 0, 3))
                . '), so it shows after you approve.';

            return $result;
        }

        $result['safe'] = true;
        $result['structural'] = true;

        return $result;
    }

    /**
     * Every name and value of a settings file: those that could open a tag, by where they are,
     * and all of them as one stylesheet, so that the addresses they load can be read from it.
     *
     * @return array{array<string, string>, string}
     */
    private static function values(mixed $settings): array
    {
        $tags = [];
        $css = '';
        $walk = static function (mixed $value, string $at) use (&$walk, &$tags, &$css): void {
            if (is_array($value)) {
                foreach ($value as $key => $inner) {
                    // The address of the file's own description, which nothing loads.
                    if ($at === '' && $key === '$schema') {
                        continue;
                    }

                    $walk((string) $key, $at . "\0" . $key . "\0name");
                    $walk($inner, $at . "\0" . $key);
                }

                return;
            }

            if (!is_string($value)) {
                return;
            }

            if (str_contains($value, '<')) {
                $tags[$at] = $value;
            }

            $css .= $value . ";\n";
            $address = str_replace(["\t", "\r", "\n"], '', $value);

            // A picture or a font may be given as a bare address, which WordPress puts in url().
            if (preg_match('~^[\x00-\x20]*(?:https?:|[/\\\\])|\\\\~i', $address) === 1) {
                $css .= 'url("' . $address . "\");\n";
            }
        };
        $walk($settings, '');

        return [$tags, $css];
    }

    /**
     * Every outside address a stylesheet loads, whole, with how often it is there, for each way
     * of reading it apart: one taken out of a comment is new in the reading without comments. A
     * stylesheet that cannot be read to the end gives an address that is always new.
     *
     * @return array<string, int>
     */
    public static function cssAddresses(string $css): array
    {
        $all = [];
        $unread = ['0 //' . bin2hex(random_bytes(8)) => 1];

        // With its comments and without them: a "/*" in quotes opens no comment, so what looks
        // like one may hide an address that is in use.
        // The third knows a "/*" in quotes from a comment, so one between "url(" and its quote hides nothing.
        $quoted = '~("(?:[^"\\\\\r\n]++|\\\\.)*+"?|\'(?:[^\'\\\\\r\n]++|\\\\.)*+\'?|\\\\.)|/\*.*?(?:\*/|$)~s';

        // Only a comment goes: a space after "\6" would cut a written letter in two.
        $uncommented = preg_replace_callback($quoted, static fn (array $m): string => ($m[1] ?? '') !== '' ? $m[1] : ' ', $css);

        foreach ([$css, preg_replace('#/\*.*?\*/#s', ' ', $css), $uncommented] as $reading => $text) {
            if ($text === null) {
                return $unread;
            }

            // As a browser reads it: "u\72l(" is "url(", and "\2f\2f" is "//".
            $text = preg_replace_callback(
                '/\\\\(?:([0-9a-f]{1,6})[ \t\r\n\f]?|(\r\n|[\r\n\f])|(.))/is',
                static function (array $m): string {
                    if (($m[1] ?? '') === '') {
                        $character = $m[3] ?? '';
                    } else {
                        $code = hexdec($m[1]);
                        $character = $code < 0x110000 ? (string) mb_chr((int) $code, 'UTF-8') : '';
                    }

                    // An escaped quote, bracket or space is part of the address, not the end of it.
                    $kept = ['"' => '%22', "'" => '%27', ')' => '%29', ' ' => self::SPACE];
                    // A tab or a new line inside an address is left out by the browser.
                    $character = $character === "\t" || $character === "\n" || $character === "\r" ? '' : $character;

                    return $kept[$character] ?? $character;
                },
                $text
            );

            if ($text === null) {
                return $unread;
            }

            foreach ([$text, str_replace(["\t", "\r", "\n"], '', $text)] as $read) {
                // Quoted, the address runs to its quote; bare, to a space or bracket. Control
                // characters in front of it are dropped, as a browser drops them. "@import url()"
                // is found by its url().
                // Each is looked for by itself: a quote that never shuts must not hide the next one.
                $pattern = '/url\((?=[\x00-\x20]*(?:"([^"]*)|\'([^\']*)|([^\s\'")\x00-\x20]+)))'
                    . '|@import(?=[\x00-\x20]*(?:"([^"]*)|\'([^\']*)))/i';

                if (preg_match_all($pattern, $read, $found, PREG_SET_ORDER) === false) {
                    return $unread;
                }

                // Only one of the groups holds anything.
                $addresses = array_map(
                    static fn (array $m): string => implode('', array_slice($m, 1)),
                    $found
                );

                // image-set() takes an address in quotes with no url() round it.
                if (stripos($read, 'image-set(') !== false) {
                    if (preg_match_all('/(["\'])(?=((?:(?!\1)[^\r\n])*)\1)/', $read, $quoted) === false) {
                        return $unread;
                    }

                    array_push($addresses, ...$quoted[2]);
                }

                $counts = [];

                foreach ($addresses as $address) {
                    // Spaces in front count for nothing, however they are written.
                    $address = (string) preg_replace('/^(?:[\x00-\x20]|' . self::SPACE . ')+/', '', $address);
                    $address = str_replace(self::SPACE, '%20', $address);

                    // A drawing written into the stylesheet itself runs nothing and asks nobody.
                    if (self::away($address) && preg_match('~^[\x00-\x20]*data:image/~i', $address) !== 1) {
                        $address = str_replace(["\t", "\r", "\n"], '', $address);
                        $address = str_replace('\\', '/', trim($address, "\x00..\x20"));
                        $counts[$address] = ($counts[$address] ?? 0) + 1;
                    }
                }

                foreach ($counts as $address => $count) {
                    $key = $reading . ' ' . $address;
                    $all[$key] = max($all[$key] ?? 0, $count);
                }
            }
        }

        return $all;
    }
}
