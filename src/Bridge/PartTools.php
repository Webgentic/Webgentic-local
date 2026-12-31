<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * One part of a page, pointed at by a person, without the AI:
 *
 *  - another like it (a card, a line of a list, a row of a table, a menu entry),
 *  - moving it before or after the parts beside it,
 *  - taking it out,
 *  - new words in it, several at once (a table, a list, a card).
 *
 * The part is found in the site's own files by its tag and its words. It is only touched when
 * its start and end are both written out there (PlainMarkup::elements) and the page does not
 * show more of it than the files hold, which would mean that code repeats it. Anything else is
 * left to the AI. Each becomes a change waiting for review. Part of Handler, with HandTools.
 */
trait PartTools
{
    /** The marks round a notice block that some sites hold in their page files. */
    private const NOTICE_START = '<!-- Webgentic notice -->';
    private const NOTICE_END = '<!-- /Webgentic notice -->';

    /** The biggest part, in bytes of markup. */
    private const PART_BYTES_MAX = 60000;

    /** The furthest a part moves at once. */
    private const PART_MOVE_MAX = 30;

    /** Never added, moved or taken out: the page itself. */
    private const PART_NEVER = ['html', 'body', 'head', 'main', 'title', 'meta', 'link', 'script', 'style', 'base', 'noscript', 'template'];

    /**
     * @param array<string, mixed> $payload conversation_id, tag, key, words, pictures, seen, depth
     *        (as the page worked them out), action ('add', 'move', 'remove' or 'words'), by (places to
     *        move, negative for earlier), texts and links (for 'add' and 'words': every piece of
     *        words and every link, in order, null for words that stay; none for a plain copy),
     *        earlier and later (what the page shows beside it, nearest first), place, context
     * @return array<string, mixed>
     */
    private function changePart(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $part = self::partAsked($payload);
        $action = (string) ($payload['action'] ?? '');
        $by = (int) ($payload['by'] ?? 0);

        if (!in_array($action, ['add', 'move', 'remove', 'words'], true)) {
            throw new UserFacingException('Choose what to do with it first.');
        }

        if ($action === 'move' && ($by === 0 || abs($by) > self::PART_MOVE_MAX)) {
            throw new UserFacingException('Choose where it should go first.');
        }

        if ($action === 'words') {
            $payload['links'] = [];
        }

        $place = $payload['place'] ?? null;
        $hits = $this->partHits($part);
        $picked = self::pickHits($hits, $place);

        if ($picked === []) {
            return $this->partInContent($conversation, $payload, $part, $action, $by);
        }

        if ($part['seen'] > count($hits)) {
            return self::partByCode();
        }

        if (count($picked) > 1 && $place !== 'all') {
            return ['status' => 'many', 'count' => count($picked), 'places' => self::placesOf($picked)];
        }

        $edits = [];
        // Called after its first words: a card by its heading.
        $first = self::partTexts((string) PlainMarkup::mask($picked[0]['bytes'], (string) $picked[0]['path']), $picked[0]['bytes'], $picked[0]['element']);
        $part['words'] = self::oneLine($first[0][2] ?? $part['words'], 600);

        foreach ($picked as $hit) {
            $edit = self::partEdit($hit['bytes'], (string) $hit['path'], $hit['element'], $hit['all'], $action, $by, $payload);

            if (is_string($edit)) {
                return ['status' => 'not_found', 'message' => $edit];
            }

            foreach ($edits as $other) {
                if ($other['path'] === $hit['path'] && $edit[0] < $other['offset'] + $other['length'] && $other['offset'] < $edit[0] + $edit[1]) {
                    return ['status' => 'not_found', 'message' => 'Two of these are side by side, so they cannot both change at once. Choose one.'];
                }
            }

            $payload['pairs'] = self::partPairs($hit['bytes'], (string) $hit['path'], $hit['element'], $payload);
            $edits[] = ['path' => $hit['path'], 'bytes' => $hit['bytes'], 'offset' => $edit[0], 'length' => $edit[1], 'new' => $edit[2]];
        }

        [$title, $what] = self::partWords($part['words'], $action, $by, $payload);

        return $this->proposeByHand(
            $conversation,
            $payload,
            self::replaceHits($edits, static fn (array $hit): string => $hit['new']),
            [],
            null,
            $title,
            $what,
            'change.part'
        );
    }

    /**
     * Where a part is written, for a developer. Changes nothing.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function partFind(array $payload): array
    {
        return ['places' => array_slice(self::placesOf($this->partHits(self::partAsked($payload))), 0, 20)];
    }

    /**
     * What was pointed at, checked.
     *
     * @param array<string, mixed> $payload
     * @return array{tag: string, key: string, words: string, pictures: list<string>, seen: int, depth: int}
     */
    private static function partAsked(array $payload): array
    {
        $tag = strtolower((string) ($payload['tag'] ?? ''));
        $key = self::partKey(is_string($payload['key'] ?? null) ? mb_scrub($payload['key'], 'UTF-8') : '');
        $pictures = [];

        foreach (is_array($payload['pictures'] ?? null) ? array_slice($payload['pictures'], 0, 20) : [] as $picture) {
            if (is_string($picture)) {
                $pictures[] = self::pictureFile($picture);
            }
        }

        if (preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $tag) !== 1 || ($key === '' && $pictures === [])) {
            throw new UserFacingException('Point at a part of the page first.');
        }

        if (in_array($tag, self::PART_NEVER, true)) {
            throw new UserFacingException('That is the whole page. Point at a smaller part of it.');
        }

        return [
            'tag' => $tag,
            'key' => $key,
            'words' => self::oneLine($payload['words'] ?? null, 600),
            'pictures' => $pictures,
            'seen' => max(1, (int) ($payload['seen'] ?? 1)),
            'depth' => max(0, (int) ($payload['depth'] ?? 0)),
        ];
    }

    /** @return array{status: string, message: string} */
    private static function partByCode(): array
    {
        return [
            'status' => 'not_found',
            'message' => 'The site makes this part by itself, from a list or a setting, so it is not written out in a file Webgentic can change.',
        ];
    }

    /**
     * Where a part is written in the site's own markup.
     *
     * @param array{tag: string, key: string, words: string, pictures: list<string>, seen: int, depth: int} $part
     * @return list<array{path: string, bytes: string, offset: int, length: int, line: int, words: string, element: array<string, mixed>, all: list<array<string, mixed>>}>
     */
    private function partHits(array $part): array
    {
        $word = self::partWord($part);
        $hits = [];

        foreach ($word === '' ? [] : $this->markupWith([$word]) as $path => $bytes) {
            foreach (self::partIn($bytes, (string) $path, $part) as [$element, $all]) {
                $hits[] = [
                    'path' => (string) $path,
                    'bytes' => $bytes,
                    'offset' => $element['start'],
                    'length' => $element['end'] - $element['start'],
                    'line' => substr_count($bytes, "\n", 0, $element['start']) + 1,
                    'words' => self::shortText($part['words'], 40),
                    'element' => $element,
                    'all' => $all,
                ];
            }
        }

        return $hits;
    }

    /**
     * The parts in some markup with this tag and these words.
     *
     * @param array{tag: string, key: string, words: string, pictures: list<string>, seen: int, depth: int} $part
     * @return list<array{0: array<string, mixed>, 1: list<array<string, mixed>>}> each with all the elements there
     */
    private static function partIn(string $bytes, string $path, array $part): array
    {
        $all = PlainMarkup::elements($bytes, $path);
        $mask = $all === [] ? null : PlainMarkup::mask($bytes, $path);
        $found = [];

        foreach ($mask === null ? [] : $all as $element) {
            $size = $element['end'] - $element['start'];

            if ($element['name'] !== $part['tag'] || $size < strlen($part['key']) || $size > self::PART_BYTES_MAX) {
                continue;
            }

            $texts = self::partTexts($mask, $bytes, $element);

            if ($texts === null || self::partKey(implode('', array_column($texts, 2))) !== $part['key']) {
                continue;
            }

            if ($part['key'] === '' && self::partPictures($bytes, $path, $element) !== $part['pictures']) {
                continue;
            }

            // One inside another with the same words (a box in a box): counted from the outside.
            $depth = count(array_filter($found, static fn (array $one): bool => $one['start'] < $element['start'] && $one['end'] >= $element['end']));
            $found[] = $element + ['depth' => $depth];
        }

        $found = array_values(array_filter($found, static fn (array $one): bool => $one['depth'] === $part['depth']));

        return array_map(static fn (array $one): array => [$one, $all], $found);
    }

    /**
     * Every piece of words in an element, in order: where each is, how long, and the words. Null
     * when template code prints some of them.
     *
     * @param array<string, mixed> $element
     * @return list<array{0: int, 1: int, 2: string}>|null
     */
    private static function partTexts(string $mask, string $bytes, array $element): ?array
    {
        $inside = substr($mask, (int) $element['open'], max(0, (int) $element['close'] - (int) $element['open']));
        $pieces = preg_split(
            '#<!--.*?-->|<(script|style|textarea|noscript|template|title|iframe)\b.*?</\1\s*>|</?[a-z](?:[^"\'>]|"[^"]*"|\'[^\']*\')*>#is',
            $inside,
            -1,
            PREG_SPLIT_OFFSET_CAPTURE
        );

        if ($pieces === false) {
            return null;
        }

        $texts = [];

        foreach ($pieces as [$text, $at]) {
            if (str_contains($text, "\0")) {
                return null;
            }

            $before = strlen($text) - strlen((string) preg_replace('/^(?:\s|&nbsp;|\xc2\xa0)+/', '', $text));
            $text = (string) preg_replace('/(?:\s|&nbsp;|\xc2\xa0)+$/D', '', substr($text, $before));

            if ($text === '') {
                continue;
            }

            $from = (int) $element['open'] + $at + $before;
            $words = html_entity_decode(mb_scrub(substr($bytes, $from, strlen($text)), 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (self::partKey($words) !== '') {
                $texts[] = [$from, strlen($text), $words];
            }
        }

        return $texts;
    }

    /**
     * Words with the spaces out, and quotes and dashes as they are typed: WordPress shows curly
     * ones where the page was written with straight ones. dock.js does the same (partKey).
     */
    private static function partKey(string $words): string
    {
        $words = strtr($words, [
            '‘' => "'", '’' => "'", '‚' => "'", '′' => "'", '“' => '"', '”' => '"', '„' => '"', '″' => '"', '…' => '...',
        ]);

        return (string) preg_replace(
            ['/[\s\x{00A0}\x{FEFF}\x{200B}-\x{200D}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{00AD}]+/u', '/[-\x{2010}-\x{2015}]+/u'],
            ['', '-'],
            $words
        );
    }

    /**
     * A word to look for in the files: the longest plain one, so no entity can hide it.
     *
     * @param array{words: string, pictures: list<string>} $part
     */
    private static function partWord(array $part): string
    {
        if (preg_match_all('/(?<![\p{L}\p{N}])[A-Za-z0-9]{2,}(?![\p{L}\p{N}])/u', $part['words'], $m) > 0) {
            usort($m[0], static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

            return $m[0][0];
        }

        // No plain one: a page in Greek, Arabic or Japanese.
        if (preg_match_all('/[\p{L}\p{N}]{2,}/u', $part['words'], $m) > 0) {
            usort($m[0], static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

            return $m[0][0];
        }

        return $part['pictures'][0] ?? '';
    }

    /** The file name of a picture, from its address. */
    private static function pictureFile(string $address): string
    {
        return rawurldecode((string) preg_replace('#^.*[/>}\x00]#s', '', (string) preg_replace('/[?\#].*$/s', '', $address)));
    }

    /**
     * @param array<string, mixed> $element
     * @return list<string>
     */
    private static function partPictures(string $bytes, string $path, array $element): array
    {
        $names = [];

        foreach (PlainMarkup::tags($bytes, $path) as $tag) {
            $src = $tag['attributes']['src'] ?? null;

            if ($tag['name'] === 'img' && $src !== null && $tag['offset'] >= $element['start'] && $tag['offset'] < $element['end']) {
                $names[] = self::pictureFile(substr($bytes, $src['from'], $src['to'] - $src['from']));
            }
        }

        return $names;
    }

    /**
     * One part changed: [offset, length, new bytes], or the reason it cannot be.
     *
     * @param array<string, mixed> $element
     * @param list<array<string, mixed>> $all
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: int, 2: string}|string
     */
    private static function partEdit(string $bytes, string $path, array $element, array $all, string $action, int $by, array $payload): array|string
    {
        $range = self::partRange($bytes, $element);

        if ($range === null) {
            return 'This part is one half of a block, so moving it could break the page.';
        }

        // A notice is one block of its own, with its own marks: it is not moved as a part.
        if (
            strrpos(substr($bytes, 0, $range[0]), self::NOTICE_START) > (int) strrpos(substr($bytes, 0, $range[0]), self::NOTICE_END)
            && str_contains(substr($bytes, 0, $range[0]), self::NOTICE_START)
        ) {
            return 'This is the notice. Ask for it to be changed or taken off in a request.';
        }

        $beside = [];
        $others = [];
        $at = 0;

        foreach ($all as $one) {
            // The page leaves these out too when it says what is beside it (dock.js, besides).
            if ($one['parent'] !== $element['parent'] || in_array($one['name'], ['script', 'style', 'template', 'noscript'], true)) {
                continue;
            }

            $other = self::partRange($bytes, $one);

            if ($other === null) {
                return 'The parts beside this one are not written in a way Webgentic can follow.';
            }

            if ($one['start'] === $element['start']) {
                $at = count($beside);
            }

            // "Shown if", "shown else": the page's own code reads them as a pair.
            if ($action !== 'words' && preg_match('/\sv-else/', substr($bytes, $one['start'], $one['open'] - $one['start'])) === 1) {
                return 'The page\'s own code decides which of these parts shows, so changing them by hand could go wrong.';
            }

            $beside[] = $other;
            $others[] = $one;
        }

        if ($action === 'move') {
            return self::partPassed($bytes, $path, $others, $at, $by, $payload)
                ?? self::partMoved($bytes, $beside, $at, $by);
        }

        if ($action === 'remove') {
            return self::partLine($bytes, $range) + [2 => ''];
        }

        if ($action === 'add' && self::partTied($bytes, $path, $element)) {
            return 'Pieces of this part are tied to each other by name (a tab, a menu that opens, a form), so a copy would open the first one.';
        }

        $new = self::partCopy($bytes, $path, $element, $range, $payload, $action === 'words');

        if ($new === null) {
            return 'This part has changed since you pointed at it. Point at it again.';
        }

        if ($action === 'words') {
            return $new === substr($bytes, $range[0], $range[1] - $range[0])
                ? 'These words are in the files like that already.'
                : [$range[0], $range[1] - $range[0], $new];
        }

        return [$range[1], 0, self::partGap($bytes, $beside, $at) . $new];
    }

    /**
     * Whether something in a part points at something else in it by its id, which a copy cannot
     * have: a label and its field, a tab and its panel.
     *
     * @param array<string, mixed> $element
     */
    private static function partTied(string $bytes, string $path, array $element): bool
    {
        $ids = [];
        $named = [];

        foreach (PlainMarkup::tags($bytes, $path) as $tag) {
            if ($tag['offset'] < $element['start'] || $tag['offset'] >= $element['end']) {
                continue;
            }

            foreach ($tag['attributes'] as $name => $one) {
                $value = substr($bytes, (int) $one['from'], max(0, (int) $one['to'] - (int) $one['from']));

                if ($name === 'id') {
                    $ids[] = $value;
                } elseif (preg_match('/^(?:for|list|headers|form|href|xlink:href|aria-(?:controls|labelledby|describedby|owns)|data-(?:bs-)?(?:target|parent))$/D', (string) $name) === 1) {
                    foreach (preg_split('/\s+/', $value) ?: [] as $word) {
                        $named[] = ltrim($word, '#');
                    }
                }
            }
        }

        return array_intersect(array_filter($ids), $named) !== [];
    }

    /**
     * The words that change in a part: what each was, and what it becomes.
     *
     * @param array<string, mixed> $element
     * @param array<string, mixed> $payload
     * @return list<array{0: string, 1: string}>
     */
    private static function partPairs(string $bytes, string $path, array $element, array $payload): array
    {
        $texts = is_array($payload['texts'] ?? null) ? array_values($payload['texts']) : [];
        $pairs = [];

        foreach (self::partTexts((string) PlainMarkup::mask($bytes, $path), $bytes, $element) ?? [] as $i => $piece) {
            $was = self::oneLine($piece[2], 2000);
            $now = isset($texts[$i]) ? self::oneLine($texts[$i], 2000) : $was;

            if ($was !== $now) {
                $pairs[] = [$was, $now];
            }
        }

        return $pairs;
    }

    /**
     * An element with the comments WordPress keeps its block in, when it has them. Null when it
     * has one of the two.
     *
     * @param array<string, mixed> $element
     * @return array{0: int, 1: int}|null start, end
     */
    private static function partRange(string $bytes, array $element): ?array
    {
        $start = (int) $element['start'];
        $end = (int) $element['end'];
        $opens = preg_match('#<!--\s+wp:([a-z0-9/-]+)\s+(?:\{(?:(?!-->).)*\}\s+)?-->\s*$#sD', substr($bytes, max(0, $start - 4000), min($start, 4000)), $a) === 1;
        $closes = preg_match('#^\s*<!--\s+/wp:([a-z0-9/-]+)\s+-->#', substr($bytes, $end, 400), $b) === 1;

        if (!$opens && !$closes) {
            return [$start, $end];
        }

        return $opens && $closes && $a[1] === $b[1] ? [$start - strlen($a[0]), $end + strlen($b[0])] : null;
    }

    /**
     * Why a part cannot go past the ones it would pass: code decides what is in one of them, so
     * "after it" may be inside one half of an "if"; or they are not the ones the page shows
     * there. Null when it can.
     *
     * @param list<array<string, mixed>> $others the elements side by side, in order
     * @param array<string, mixed> $payload
     */
    private static function partPassed(string $bytes, string $path, array $others, int $at, int $by, array $payload): ?string
    {
        $shown = $payload[$by < 0 ? 'earlier' : 'later'] ?? null;
        $mask = (string) PlainMarkup::mask($bytes, $path);

        for ($n = 1; $n <= abs($by); $n++) {
            $one = $others[$at + ($by < 0 ? -$n : $n)] ?? null;

            if ($one === null) {
                return null;
            }

            $texts = self::partTexts($mask, $bytes, $one);

            if ($texts === null) {
                return 'The site works out the part beside this one by itself, so moving past it could go wrong.';
            }

            if (is_array($shown)) {
                $mine = $one['name'] . ':' . self::partKey(implode('', array_column($texts, 2)));
                $theirs = (string) ($shown[$n - 1] ?? '');

                if ($mine !== $theirs && (mb_strlen($theirs) < 50 || !str_starts_with($mine, $theirs))) {
                    return 'The page shows something else beside this part than the file does, so it cannot be moved there.';
                }
            }
        }

        return null;
    }

    /**
     * @param list<array{0: int, 1: int}> $beside the parts side by side, in order
     * @return array{0: int, 1: int, 2: string}|string
     */
    private static function partMoved(string $bytes, array $beside, int $at, int $by): array|string
    {
        $to = $at + $by;

        if (!isset($beside[$to])) {
            return $by < 0 ? 'It is the first one there already, or near it.' : 'It is the last one there already, or near it.';
        }

        $first = min($at, $to);
        $last = max($at, $to);
        $order = range($first, $last);
        $gaps = [];

        for ($i = $first; $i < $last; $i++) {
            $gap = substr($bytes, $beside[$i][1], $beside[$i + 1][0] - $beside[$i][1]);

            if (trim($gap) !== '') {
                return 'There is something else between this part and the next, so it cannot be moved past it.';
            }

            $gaps[] = $gap;
        }

        $order = array_values(array_diff($order, [$at]));
        array_splice($order, $by < 0 ? 0 : count($order), 0, [$at]);
        $new = '';

        foreach ($order as $i => $which) {
            $new .= substr($bytes, $beside[$which][0], $beside[$which][1] - $beside[$which][0]) . ($gaps[$i] ?? '');
        }

        return [$beside[$first][0], $beside[$last][1] - $beside[$first][0], $new];
    }

    /**
     * A part and, when it is alone on its lines, the lines.
     *
     * @param array{0: int, 1: int} $range
     * @return array{0: int, 1: int} offset, length
     */
    private static function partLine(string $bytes, array $range): array
    {
        [$start, $end] = $range;
        $from = $start;

        while ($from > 0 && ($bytes[$from - 1] === ' ' || $bytes[$from - 1] === "\t")) {
            $from--;
        }

        if (($from === 0 || $bytes[$from - 1] === "\n") && preg_match('/\G[ \t]*\r?\n/', $bytes, $m, 0, $end) === 1) {
            return [$from, $end + strlen($m[0]) - $from];
        }

        // In a line of words: one of the two spaces round it goes too.
        if ($start > 0 && $bytes[$start - 1] === ' ' && ($bytes[$end] ?? '') === ' ') {
            $end++;
        }

        return [$start, $end - $start];
    }

    /**
     * What goes between a part and a new one after it: what is between it and the part beside it.
     *
     * @param list<array{0: int, 1: int}> $beside
     */
    private static function partGap(string $bytes, array $beside, int $at): string
    {
        foreach ([[$at, $at + 1], [$at - 1, $at]] as [$one, $next]) {
            if (isset($beside[$one], $beside[$next])) {
                $gap = substr($bytes, $beside[$one][1], $beside[$next][0] - $beside[$one][1]);

                if (trim($gap) === '') {
                    return $gap;
                }
            }
        }

        $before = substr($bytes, 0, $beside[$at][0]);

        return preg_match('/(?:^|(\r?\n))([ \t]*)$/D', $before, $m) === 1 ? (($m[1] ?? '') !== '' ? $m[1] : "\n") . $m[2] : '';
    }

    /**
     * The same part with other words and links, and (unless it is to be kept) no id of its own.
     * Null when it does not have as many as were sent.
     *
     * @param array<string, mixed> $element
     * @param array{0: int, 1: int} $range
     * @param array<string, mixed> $payload
     */
    private static function partCopy(string $bytes, string $path, array $element, array $range, array $payload, bool $keep = false): ?string
    {
        $edits = [];
        $links = is_array($payload['links'] ?? null) ? array_values($payload['links']) : [];
        $texts = is_array($payload['texts'] ?? null) ? array_values($payload['texts']) : [];
        $written = [];

        foreach (PlainMarkup::tags($bytes, $path) as $tag) {
            if ($tag['offset'] < $element['start'] || $tag['offset'] >= $element['end']) {
                continue;
            }

            // A name for one part only: the copy must not have it too.
            $id = $tag['attributes']['id'] ?? null;

            if ($id !== null && !$keep) {
                // With the space before it.
                $from = $id['at'];

                while (ctype_space($bytes[$from - 1])) {
                    $from--;
                }

                // With none after it (id="a"class="b"), that one stays.
                $edits[] = [$from, $id['end'] - $from, preg_match('#[\s/>]#', $bytes[$id['end']] ?? '>') === 1 ? '' : ' '];
            }

            $href = $tag['attributes']['href'] ?? null;

            if ($tag['name'] === 'a' && $href !== null && $href['quote'] !== '') {
                $written[] = [$href['from'], $href['to'] - $href['from']];
            }
        }

        if ($links !== []) {
            if (count($links) !== count($written)) {
                return null;
            }

            foreach ($written as $i => [$from, $length]) {
                $now = substr($bytes, $from, $length);

                if (trim((string) $links[$i]) === '' || (string) $links[$i] === html_entity_decode($now, ENT_QUOTES | ENT_HTML5, 'UTF-8')) {
                    continue;
                }

                if (!PlainMarkup::isPlain($bytes, $from, $length, $path)) {
                    return null;
                }

                $edits[] = [$from, $length, self::markupAddress(self::address($links[$i]))];
            }
        }

        if ($texts !== []) {
            $pieces = self::partTexts((string) PlainMarkup::mask($bytes, $path), $bytes, $element);

            if ($pieces === null || count($pieces) !== count($texts)) {
                return null;
            }

            foreach ($pieces as $i => [$from, $length, $now]) {
                // One nobody typed over stays byte for byte.
                if (!is_string($texts[$i])) {
                    continue;
                }

                $words = self::oneLine($texts[$i], 2000);

                if ($words !== self::oneLine($now, 2000)) {
                    $edits[] = [$from, $length, self::markupWords($words)];
                }
            }
        }

        $new = substr($bytes, $range[0], $range[1] - $range[0]);
        usort($edits, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        foreach ($edits as [$from, $length, $words]) {
            $new = substr_replace($new, $words, $from - $range[0], $length);
        }

        return $new;
    }

    /**
     * The same for a part of a page the CMS keeps (WordPress): only when it is in one place there.
     *
     * @param array<string, mixed> $conversation
     * @param array<string, mixed> $payload
     * @param array{tag: string, key: string, words: string, pictures: list<string>, seen: int, depth: int} $part
     * @return array<string, mixed>
     */
    private function partInContent(array $conversation, array $payload, array $part, string $action, int $by): array
    {
        $none = [
            'status' => 'not_found',
            'message' => 'This part is not written out in the files Webgentic can change. The site may make it from a list, a menu or a setting.',
        ];
        $bridge = $this->contentBridge();
        $word = self::partWord($part);

        if ($bridge === null || mb_strlen($word) < 3) {
            return $none;
        }

        try {
            $items = $bridge->find($word);
        } catch (\RuntimeException) {
            return $none;
        }

        $found = [];
        $built = false;

        foreach ($items as $item) {
            foreach (self::partIn((string) $item['value'], '', $part) as [$element, $all]) {
                if ((string) $item['builder'] !== '') {
                    $built = true;
                    continue;
                }

                $found[] = [$item, $element, $all];
            }
        }

        if (count($found) !== 1 || $part['seen'] > 1) {
            return $found === [] && !$built ? $none : [
                'status' => 'not_found',
                'message' => 'This part is in more than one of the site\'s pages, or on one made with a page builder, so Webgentic cannot tell which to change.',
            ];
        }

        [$item, $element, $all] = $found[0];
        $value = (string) $item['value'];
        $edit = self::partEdit($value, '', $element, $all, $action, $by, $payload);

        if (is_string($edit)) {
            return ['status' => 'not_found', 'message' => $edit];
        }

        $payload['pairs'] = self::partPairs($value, '', $element, $payload);
        [$title, $what] = self::partWords($part['words'], $action, $by, $payload);

        return $this->proposeByHand(
            $conversation,
            $payload,
            [],
            [(string) $item['ref'] => ['now' => substr_replace($value, $edit[2], $edit[0], $edit[1])] + $item],
            null,
            $title,
            $what,
            'change.part'
        );
    }

    /**
     * What a change to a part is called, and what it does in plain words.
     *
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}
     */
    private static function partWords(string $words, string $action, int $by, array $payload): array
    {
        $name = $words === '' ? 'this part of the page' : '“' . self::shortText($words, 40) . '”';

        if ($action === 'remove') {
            return [self::changeTitle('Take out ' . $name, ''), ucfirst($name) . ' is taken off the page'];
        }

        if ($action === 'move') {
            $places = abs($by) === 1 ? 'one place' : abs($by) . ' places';

            return [self::changeTitle('Move ' . $name, ''), ucfirst($name) . ' moves ' . $places . ($by < 0 ? ' earlier' : ' later') . ' on the page'];
        }

        if ($action === 'words') {
            $pairs = $payload['pairs'] === [] ? [[$words, $words]] : $payload['pairs'];
            $said = array_map(static fn (array $two): string => '“' . self::shortText($two[0], 60) . '” becomes “' . self::shortText($two[1], 60) . '”', array_slice($pairs, 0, 10));
            $more = count($pairs) - 1;

            return [
                self::changeTitle($more < 1
                    ? 'Change “' . self::shortText($pairs[0][0], 30) . '” to “' . self::shortText($pairs[0][1], 30) . '”'
                    : 'Change “' . self::shortText($pairs[0][0], 30) . '” and ' . $more . ' more', ''),
                implode('. ', $said) . (count($pairs) > 10 ? '. And ' . (count($pairs) - 10) . ' more' : ''),
            ];
        }

        $texts = is_array($payload['texts'] ?? null) ? array_values(array_filter(array_map(
            static fn (mixed $one): string => self::oneLine($one, 300),
            $payload['texts']
        ), static fn (string $one): bool => $one !== '')) : [];
        $new = $texts === [] ? 'A copy' : '“' . self::shortText($texts[0], 40) . '”';

        return [self::changeTitle($texts === [] ? 'Copy of ' . $name : 'Add ' . $new, ''), $new . ' is added after ' . $name];
    }
}
