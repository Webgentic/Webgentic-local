<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Change\TextLocator;
use Webgentic\Local\Cms\ContentBridge;

/**
 * A shop's product as the page a person is looking at: its name and its description.
 */
trait ProductTools
{
    /** Where one block of a description ends and the next begins: a block's tag, a line break tag, a blank line. */
    private const PRODUCT_BLOCKS = '~</?(?:address|article|aside|blockquote|dd|div|dl|dt|figcaption|figure|h[1-6]|hr|li|ol|p|pre|section|table|tbody|td|tfoot|th|thead|tr|ul)\b[^<>]*>|<br\s*/?>|\R\h*\R~iu';

    /**
     * The product a step of a list is for, as [address, number], or null. A step's list writes
     * both in the step's page, "/product/belt/#product-58": the part after # is the mark WooCommerce
     * itself puts on the product in that page.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function stepProduct(string $page): ?array
    {
        return preg_match('~^(/[^#]*)#product-([1-9]\d{0,17})$~D', $page, $m) === 1 ? [$m[1], (int) $m[2]] : null;
    }

    /** The address of a step's page, to open and to compare: without the mark of its product. */
    private static function stepAddress(string $page): string
    {
        return self::stepProduct($page)[0] ?? $page;
    }

    /**
     * Where a request was asked, for a step that is for one product: on that product's own page,
     * whatever page the owner is on while the list is made. The website is asked for the product,
     * and its address has to be the step's: a number that is another product's gives nothing.
     */
    private function contextOfStep(?int $stepId, ?string $context): ?string
    {
        $row = $stepId === null ? null : $this->db->selectOne('SELECT page FROM job_steps WHERE id = ?', [$stepId]);
        $product = self::stepProduct((string) ($row['page'] ?? ''));

        if ($product === null) {
            return $context;
        }

        [$address, $id] = $product;

        try {
            $item = $this->contentBridge()?->read('product/' . $id . '/content');
        } catch (RuntimeException) {
            $item = null;
        }

        if ($item === null || self::pathAndQuery($item['url']) !== self::pathAndQuery($address)) {
            throw new UserFacingException('The product of this step was not found at ' . $address . '. Nothing was asked. Check the shop again to make a new list.');
        }

        $was = json_decode((string) $context, true);

        // Nothing of the page the owner is on: not what they pointed at there, nor its words.
        return self::pageContext([
            'url' => $item['url'], 'title' => $item['title'], 'kind' => 'a product page', 'body_classes' => 'single-product postid-' . $id,
            'detail' => is_array($was) ? ($was['detail'] ?? '') : '',
        ]);
    }

    private static function pathAndQuery(string $url): string
    {
        return rtrim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/') . '?' . rawurldecode((string) parse_url($url, PHP_URL_QUERY));
    }

    /**
     * Refuse a step that is for one product when its plan, or a correction of its draft, names
     * anything but the name and the description of that product. So no such step can reach a price
     * or the stock: not of its own product, not of another one, and not by a file of the theme.
     *
     * A step and a draft named together have to belong together, and the limit is that of every step
     * the request is for: the one it names, and the ones its draft was made for.
     *
     * @param int $stepId the step to make, 0 for none
     * @param int $reviseOf the draft to correct, 0 for none
     * @param list<string> $files
     * @param list<string> $refs
     * @param list<string> $new
     */
    private function refuseBeyondProduct(int $stepId, int $reviseOf, array $files, array $refs, array $new): void
    {
        $steps = $this->stepsOfDraft($reviseOf);

        if ($stepId > 0 && $reviseOf > 0 && !in_array($stepId, $steps, true)) {
            throw new UserFacingException('The draft to correct is not a draft of this step. Nothing was changed.');
        }

        foreach (array_unique([$stepId, ...$steps]) as $id) {
            $row = $this->db->selectOne('SELECT page FROM job_steps WHERE id = ?', [$id]);
            $product = self::stepProduct((string) ($row['page'] ?? ''));

            if (
                $product !== null && ($files !== [] || $new !== []
                || array_diff($refs, ['product/' . $product[1] . '/title', 'product/' . $product[1] . '/content']) !== [])
            ) {
                throw new UserFacingException('This step may change the name and the description of its own product, and nothing else. Nothing was changed.');
            }
        }
    }

    /**
     * The steps a draft was made for, read back through every draft it corrects. A step points at
     * its newest draft only, and stays behind when that one was discarded while its correction was
     * being made; the request that made a draft names its step for good.
     *
     * @return list<int>
     */
    private function stepsOfDraft(int $changeId): array
    {
        $steps = [];

        while ($changeId > 0) {
            $rows = $this->db->select(
                'SELECT id FROM job_steps WHERE change_id = ?
                 UNION SELECT t.step_id FROM changes c JOIN turns t ON t.id = c.turn_id WHERE c.id = ? AND t.step_id IS NOT NULL',
                [$changeId, $changeId]
            );
            $steps = [...$steps, ...array_map(intval(...), array_column($rows, 'id'))];
            $older = (int) ($this->db->selectOne('SELECT replaces FROM changes WHERE id = ?', [$changeId])['replaces'] ?? 0);

            // A draft corrects an older one, so the way back always ends.
            $changeId = $older < $changeId ? $older : 0;
        }

        return array_values(array_unique($steps));
    }

    /**
     * An edit on a product's own page, made in that product's name or description. A product is
     * never found by a search for words: the page has to say which of the two was edited, and it is
     * believed only about the product it is the page of. Such an edit is never looked for in the
     * site's files: a short name such as "Cap" is in WooCommerce's own files too.
     *
     * Null when the page is not that product's, or when the words are not the whole name or one whole
     * block of the description. A sentence when they are and the edit cannot be made.
     *
     * @param array{prefix: list<array{t: string, s: bool}>, old: list<array{t: string, s: bool}>, new: list<array{t: string, s: bool}>, suffix: list<array{t: string, s: bool}>} $split
     * @param string $before The whole text of the element that was edited.
     * @param mixed $on What the page says was edited: {product: 58, field: "name" or "description"}.
     * @param array<string, array<string, mixed>> $content What the edits before this one made of the page content.
     * @param array<string, array<string, mixed>> $read The fields read so far, kept for the next edit.
     * @return array{0: array<string, mixed>, 1: string}|string|null The field and its new value, or why not, or null.
     */
    private function placeInProduct(array $split, string $before, mixed $on, mixed $context, ?ContentBridge $bridge, array $content, array &$read): array|string|null
    {
        $classes = is_array($context) && is_string($context['body_classes'] ?? null) ? $context['body_classes'] : '';
        $field = is_array($on) ? (['name' => 'title', 'description' => 'content'][is_string($on['field'] ?? null) ? $on['field'] : ''] ?? null) : null;

        if (
            $bridge === null || $field === null || preg_match('/(?:^|\s)single-product(?:\s|$)/', $classes) !== 1
            || preg_match('/(?:^|\s)postid-([1-9]\d{0,17})(?:\s|$)/', $classes, $m) !== 1 || ($on['product'] ?? null) !== (int) $m[1]
        ) {
            return null;
        }

        $ref = 'product/' . $m[1] . '/' . $field;

        try {
            $item = $read[$ref] ??= $bridge->read($ref);
        } catch (RuntimeException) {
            return null;
        }

        $value = (string) ($content[$ref]['now'] ?? $item['value']);
        $was = self::productBlocks($value, $field);
        $words = self::productWords(htmlspecialchars($before, ENT_QUOTES | ENT_HTML5));

        // The name is the whole of what was edited. So is one block of the description: words that
        // are only part of a sentence in it may as well be another's.
        if ($was === null || $item['builder'] !== '' || $words === '' || !in_array($words, array_merge(...$was), true)) {
            return null;
        }

        $places = TextLocator::candidates($split, [$ref => $value]);
        $twice = array_filter($was, static fn (array $blocks): bool => count(array_keys($blocks, $words, true)) > 1) !== [];

        if ($twice || count($places) !== 1) {
            return $places === [] && !$twice ? null : 'These words are in this product\'s ' . ($field === 'title' ? 'name' : 'description')
                . ' more than once, so Webgentic cannot tell which one this is.';
        }

        // A name is plain text, kept as it is typed. A description is HTML.
        $new = TextLocator::text($split['new']);
        $now = substr_replace($value, $field === 'title' ? $new : TextLocator::encode($new, 'html', 'markup', 'wordpress'), $places[0][1], $places[0][2]);

        // What a browser or WordPress would read as code stays in a name as it was, or goes: never other code.
        if ($field === 'title' && !self::nameCodeKept($value, $now)) {
            return 'A product\'s name is plain words: it cannot hold a tag or a square bracket.';
        }

        // The very block that was edited has to read as it was typed, and every other block as it
        // did: the changed words may stand in another sentence too.
        $then = self::productBlocks($now, $field) ?? [];
        $typed = self::productWords(htmlspecialchars(TextLocator::text([...$split['prefix'], ...$split['new'], ...$split['suffix']]), ENT_QUOTES | ENT_HTML5));

        foreach ($was as $view => $blocks) {
            $at = array_search($words, $blocks, true);

            if ($at !== false && ($then[$view] ?? null) === array_replace($blocks, [$at => $typed])) {
                return [$item, $now];
            }
        }

        return null;
    }

    /**
     * Whether the code in a name is as it was, or gone. Square brackets alone are read one by one:
     * the words between two of them are plain words, and one may go while another stays. Not so
     * where there is a tag, a closing "[/" or a doubled bracket: a tag's quoted value may hold a
     * ">", "[/" makes the words before it its own, and "[[" stops a shortcode running. There the
     * whole run from the first to the last is compared. "<[" is a tag as soon as a shortcode prints
     * a letter there: it counts as one, and a name never gains one.
     */
    private static function nameCodeKept(string $was, string $now): bool
    {
        if (substr_count($now, '<[') > substr_count($was, '<[')) {
            return false;
        }

        $code = self::nameCode($now);

        if ($code === '' || $code === self::nameCode($was)) {
            return true;
        }

        $parts = [];

        foreach ([$was, $now] as $name) {
            if (preg_match('~<[a-z/!?\[]|\[/|\[\[|\]\]~i', $name) !== 0 || preg_match_all('~\[[^\]]*\]?~', $name, $m) === false) {
                return false;
            }

            $parts[] = $m[0];
        }

        // Each bracket of the new name is one of the old name's, in the old order.
        $at = 0;

        foreach ($parts[1] as $part) {
            $found = array_search($part, array_slice($parts[0], $at), true);

            if ($found === false) {
                return false;
            }

            $at += $found + 1;
        }

        return true;
    }

    /**
     * What a name holds from its first tag or square bracket to where the last one ends, or to its
     * end when that one is open. All of a name that could not be read: never "none".
     */
    private static function nameCode(string $name): string
    {
        $open = '(?:<[a-z/!?]|\[)';
        $read = preg_match('~' . $open . '(?:.*' . $open . '[^>\]]*$|.*[>\]]|.*)~isD', $name, $m);

        return $read === 1 ? $m[0] : ($read === false ? $name : '');
    }

    /** HTML as the words a browser shows, to compare: no tags, and the quotes, dashes and three dots WordPress prints made alike. */
    private static function productWords(string $text): string
    {
        return trim((string) preg_replace(
            ['/[\x{2018}\x{2019}]/u', '/[\x{201C}\x{201D}]/u', '/[\x{2013}\x{2014}]|-{2,3}/u', '/\x{2026}/u', '/\s+/u'],
            ["'", '"', '-', '...', ' '],
            html_entity_decode(strip_tags((string) preg_replace('~<(?![a-z/!?])~i', '&lt;', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ));
    }

    /**
     * The words of each block, read in two ways: a line break ends a block, or it does not. A name
     * is one block.
     *
     * @return list<list<string>>|null Null when they could not be read.
     */
    private static function productBlocks(string $value, string $field): ?array
    {
        if ($field === 'title') {
            return [[self::productWords($value)]];
        }

        $blocks = preg_split(self::PRODUCT_BLOCKS, $value);
        $whole = preg_replace('~<br\s*/?>~iu', ' ', $value);
        $lines = $whole === null ? false : preg_split(self::PRODUCT_BLOCKS, $whole);

        return $blocks === false || $lines === false ? null
            : [array_map(self::productWords(...), $blocks), array_map(self::productWords(...), $lines)];
    }
}
