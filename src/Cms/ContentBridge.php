<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

use RuntimeException;

/**
 * The CMS's own page content, for "Edit on the page": find the pages that hold some words, read
 * one, and write one back with a check that nobody changed it in between.
 *
 * The CMS answers through its Webgentic plugin (cms/wordpress-mu-plugin), at an address on the
 * website itself. Every request is signed with the secret the plugin already shares with this
 * service for sign-in (auth.cms_shared_secret), carries the time and a single-use nonce, and is
 * refused by the plugin otherwise. This is the only request the service makes to the website,
 * and it is made only for a person's own request: words or a picture they change, a page they
 * make, a question to the AI about the site's pages, or such a change published or undone.
 *
 * The plugin decides what may be written: the content and title of pages, posts, reusable
 * blocks, template parts and navigation menus; a product's words, category and picture; search
 * titles and descriptions; a picture's description; a new page or post, as a draft; a picture in the
 * media library. Never anything else, and never a page built with a page builder that keeps its
 * own copy of the text.
 *
 * Each item says what its address shows when that is not its own words (`shows`: 'posts' for the
 * page WordPress lists the latest posts on) and what draws it (`by`): see item().
 */
final class ContentBridge
{
    /** A find returns at most this much page content in all. */
    public const MAX_FIND_BYTES = 8_000_000;

    /** The largest picture sent to the media library: with its wrapping, under PHP's usual limit for a request. */
    public const MAX_PICTURE_BYTES = 5_500_000;

    /** The code of a failure where the plugin's own word on what it did never arrived. */
    private const LOST = 1;

    /** The code of a refusal that is about the one thing asked for: the others can still be read. */
    public const ITEM = 2;

    /** The form plugins whose forms may be placed, by the shortcode each writes: its form and its name. */
    public const FORMS = [
        'contact-form-7' => ['[contact-form-7 id="%d" title="%s"]', 'Contact Form 7'],
        'wpforms' => ['[wpforms id="%d"]', 'WPForms'],
        'gravityform' => ['[gravityform id="%d" title="false" description="false"]', 'Gravity Forms'],
        'ninja_form' => ['[ninja_form id="%d"]', 'Ninja Forms'],
        'fluentform' => ['[fluentform id="%d"]', 'Fluent Forms'],
        'wgl_contact_form' => ['[wgl_contact_form]', 'the simple contact form'],
    ];

    /** More than the website ever has reason to send in one answer. */
    public const MAX_ANSWER_BYTES = 32_000_000;

    /** The largest value written back. */
    public const MAX_VALUE_BYTES = 2_000_000;

    /** The most things things() gives, and the most pictures. */
    public const MAX_THINGS = 5000;

    /** The most answers asked for, 200 rows of each list in one: a website cannot keep us asking. */
    private const MAX_ANSWERS = 100;

    /** @var \Closure(string, string, array<string, string>): array{status: int, body: string} */
    private \Closure $transport;

    /** @var array<string, list<string>|null> the site's shortcodes, by the address asked */
    private array $codes = [];

    /** Seconds to wait for one request that may not wait as long as the others, or null. */
    private ?int $wait = null;

    /**
     * @param string        $endpoint  The plugin's address on the website.
     * @param string        $secret    auth.cms_shared_secret.
     * @param \Closure|null $transport For tests: (url, body, headers) => [status, body].
     */
    public function __construct(
        private readonly string $endpoint,
        private readonly string $secret,
        ?\Closure $transport = null,
        private readonly int $timeout = 15
    ) {
        if (strlen($secret) < 32) {
            throw new RuntimeException('Page content cannot be reached: the CMS secret is not set.');
        }

        $this->transport = $transport ?? \Closure::fromCallable([$this, 'post']);
    }

    /**
     * The endpoint for a site, or null when the site has none. `content.endpoint` in the config
     * wins ('off' turns it off); otherwise the adapter's (WordPress: wp-admin/admin-post.php).
     * Only an address on the website's own host is accepted.
     */
    public static function endpointFor(string $configured, string $cms, string $siteUrl): ?string
    {
        if ($configured === 'off') {
            return null;
        }

        $site = rtrim($siteUrl, '/');
        $endpoint = $configured !== ''
            ? $configured
            : ($cms === 'wordpress' && $site !== '' ? $site . '/wp-admin/admin-post.php?action=wgl_content' : '');

        if ($endpoint === '' || preg_match('#^https?://#i', $endpoint) !== 1) {
            return null;
        }

        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        $siteHost = strtolower((string) parse_url($site, PHP_URL_HOST));

        // The website's own host (or its www. twin), never anywhere else.
        if ($host === '' || ($host !== $siteHost && 'www.' . $host !== $siteHost && $host !== 'www.' . $siteHost)) {
            return null;
        }

        return $endpoint;
    }

    /**
     * Page content that holds a word: each field as its own item. Never a product: the words, link
     * or picture a person points at may be a footer's, a menu's or a widget's, and a product that
     * happens to hold the same ones is not where they are. A product is only read by its own reference.
     *
     * @return list<array{ref: string, type: string, id: int, field: string, title: string, url: string, value: string, sha: string, builder: string, shows: string, by: string}>
     */
    public function find(string $word): array
    {
        $answer = $this->call('find', ['word' => $word]);
        $items = [];
        $bytes = 0;

        foreach (is_array($answer['items'] ?? null) ? $answer['items'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }

            $clean = self::item($item);

            if ($clean === null || $clean['type'] === 'product') {
                continue;
            }

            $bytes += strlen($clean['value']);

            if ($bytes > self::MAX_FIND_BYTES) {
                break;
            }

            $items[] = $clean;
        }

        return $items;
    }

    /**
     * One field as it is now.
     *
     * @return array{ref: string, type: string, id: int, field: string, title: string, url: string, value: string, sha: string, builder: string, shows: string, by: string}
     */
    public function read(string $ref): array
    {
        $answer = $this->call('read', ['ref' => $ref]);
        $item = is_array($answer['item'] ?? null) ? self::item($answer['item']) : null;

        if ($item === null || $item['ref'] !== $ref) {
            throw new RuntimeException('The website did not return that page content.');
        }

        return $item;
    }

    /**
     * Why a page's search title or description cannot be changed here, or ''. The website reads
     * the page as a visitor gets it, $page, and answers for the head its theme printed.
     */
    public function searchLeft(string $ref, string $page): string
    {
        // A page in another encoding cannot be sent, nor have UTF-8 words put into it.
        if (!mb_check_encoding($page, 'UTF-8')) {
            return 'this page is not in UTF-8';
        }

        $left = $this->call('read', ['ref' => $ref, 'page' => mb_strcut($page, 0, self::MAX_VALUE_BYTES >> 2, 'UTF-8')])['left'] ?? null;

        // An older plugin does not know the question, so nothing was checked.
        return is_string($left) ? mb_substr($left, 0, 200) : 'the website\'s own plugin is older than this and could not check it';
    }

    /**
     * Several pieces in one request, keyed by reference, so that a website is loaded once for them.
     * One that is not in the answer, or every one from a plugin that cannot do this, is left to
     * read(), which also says why it cannot be read.
     *
     * @param list<string> $refs
     * @return array<string, array<string, mixed>>
     */
    public function readMany(array $refs): array
    {
        $found = [];

        foreach (count($refs) < 2 ? [] : array_chunk($refs, 50) as $some) {
            try {
                $answer = $this->call('reads', ['refs' => $some]);
            } catch (RuntimeException) {
                break;
            }

            foreach (is_array($answer['items'] ?? null) ? $answer['items'] : [] as $one) {
                $item = is_array($one) ? self::item($one) : null;

                if ($item !== null && in_array($item['ref'], $some, true)) {
                    $found[$item['ref']] = $item;
                }
            }
        }

        return $found;
    }

    /**
     * The shortcodes registered where the page is shown, or null when the site did not say. Asked
     * as a visitor would load that page: a plugin may register one for visitors only, or on one
     * page only. The answer is kept for each address, and so is a failure to get one.
     *
     * @param string $page the address of the page being changed; '' for the front of the site
     * @return list<string>|null
     */
    public function shortcodes(string $page = ''): ?array
    {
        $front = str_replace('wp-admin/admin-post.php?action=wgl_content', '?wgl_codes=1', $this->endpoint);

        if ($front === $this->endpoint) {
            return null;
        }

        if ($page !== '') {
            // The signed question goes to this website only.
            if (!str_starts_with($page, explode('?', $front)[0])) {
                return null;
            }

            $page = explode('#', $page)[0];
            $front = $page . (str_contains($page, '?') ? '&' : '?') . 'wgl_codes=1';
        }

        if (!array_key_exists($front, $this->codes)) {
            try {
                $given = $this->call('codes', [], $front)['codes'] ?? null;
            } catch (RuntimeException) {
                $given = null;
            }

            // A list with anything but names in it was not read, and is not "no shortcodes".
            $this->codes[$front] = is_array($given) && array_is_list($given)
                && array_filter($given, static fn (mixed $code): bool => !is_string($code) || $code === '') === [] ? $given : null;
        }

        return $this->codes[$front];
    }

    /**
     * Write a field, only if it still is what the change was made from.
     *
     * @return string The new value's SHA-256, as the CMS stored it.
     * @throws ContentConflict when the page changed since, or the CMS refused the write.
     */
    public function write(string $ref, string $expectSha, string $value): string
    {
        if (strlen($value) > self::MAX_VALUE_BYTES) {
            throw new RuntimeException('That page content is too long to write.');
        }

        $chosen = self::chosen($ref);
        $wait = $this->wait;

        // Copies of a large photograph take far longer to make than words take to save.
        if (str_ends_with($ref, '/weight')) {
            $this->wait = max($this->timeout, 90);
        }

        try {
            $answer = $this->call('write', ['ref' => $ref, 'expect' => $expectSha, 'value' => $value]);
        } catch (RuntimeException $e) {
            if ($chosen && $e->getCode() === self::LOST) {
                $this->wait = $wait;

                return $this->chosenAfterLostAnswer($ref, $expectSha, $value);
            }

            throw $e;
        } finally {
            $this->wait = $wait;
        }

        return $this->judgedSha($ref, $expectSha, $value, is_string($answer['sha'] ?? null) ? $answer['sha'] : '');
    }

    /**
     * Where a doubtful answer is settled by one more reading: what a person chose for a product by hand, and the
     * words only a plan or a person's own box writes.
     */
    private static function chosen(string $ref): bool
    {
        return preg_match('#^(?:product/[1-9][0-9]{0,18}/(?:category|picture|excerpt|search_title|search_description)|attachment/[1-9][0-9]{0,18}/(?:alt|weight)|(?:product_cat|category)/[1-9][0-9]{0,18}/name)$#D', $ref) === 1;
    }

    /** What the website answered for one save, one at a time or among several. */
    private function judgedSha(string $ref, string $expectSha, string $value, string $sha): string
    {
        if (self::chosen($ref) && $sha !== hash('sha256', $value)) {
            return $this->chosenAfterLostAnswer($ref, $expectSha, $value);
        }

        return self::savedSha($sha, $expectSha, $value);
    }

    /**
     * Several fields written in as few loads of the website as they fit into, each judged as write() judges one. They are
     * saved in the order given, and the first that is not saved stops the rest. A load that gives no whole answer is
     * settled by one reading of its things, never by writing again.
     *
     * @param list<array{ref: string, expect: string, value: string}> $writes
     * @return array{saved: list<int>, failed: array{0: int, 1: RuntimeException}|null}|null which were saved and which
     *                stopped it, by place in $writes; null when the website cannot do this, and nothing was written
     */
    public function writeMany(array $writes): ?array
    {
        $loads = [];
        $bytes = 0;

        foreach ($writes as $place => $write) {
            $size = strlen($write['value']);

            if ($size > self::MAX_VALUE_BYTES) {
                return null;
            }

            if ($loads === [] || count($loads[count($loads) - 1]) >= 15 || $bytes + $size > 1_000_000) {
                $loads[] = [];
                $bytes = 0;
            }

            $loads[count($loads) - 1][$place] = $write;
            $bytes += $size;
        }

        $saved = [];

        foreach ($loads as $load) {
            $wait = $this->wait;
            // A load that saves several things is given longer than one save: a slow site would never confirm it.
            $this->wait = $this->timeout + 3 * count($load);

            try {
                $answer = $this->call('writes', ['writes' => array_values($load)]);
            } catch (RuntimeException $e) {
                // A whole refusal means the website wrote none of this load: an older plugin, or too much at once.
                if ($saved === [] && !$e instanceof ContentUnsure && $e->getCode() !== self::LOST) {
                    return null;
                }

                $answer = [];
            } finally {
                $this->wait = $wait;
            }

            $items = is_array($answer['items'] ?? null) ? array_values($answer['items']) : [];
            $unknown = [];
            $stopped = null;
            $at = 0;

            foreach ($load as $place => $write) {
                $item = is_array($items[$at] ?? null) && ($items[$at]['ref'] ?? null) === $write['ref'] ? $items[$at] : null;
                $at++;

                if ($item === null) {
                    $unknown[$place] = $write;

                    continue;
                }

                try {
                    self::accept((int) ($item['status'] ?? 0), ['ok' => ($item['status'] ?? 0) === 200] + $item);
                    $this->judgedSha($write['ref'], $write['expect'], $write['value'], is_string($item['sha'] ?? null) ? $item['sha'] : '');
                    $saved[] = $place;
                } catch (RuntimeException $e) {
                    // The website may have gone on to save later ones: they are still looked at.
                    $stopped ??= [$place, $e];
                }
            }

            if ($stopped !== null) {
                return ['saved' => $saved, 'failed' => $stopped];
            }

            if ($unknown !== []) {
                $read = $this->readAfterLostAnswer($unknown, $saved);

                if ($read['failed'] !== null) {
                    return $read;
                }

                // Every one of them is there, so the next load is still to be sent.
                $saved = $read['saved'];
            }
        }

        return ['saved' => $saved, 'failed' => null];
    }

    /**
     * Writes with no answer: the website is read once. Only a thing that shows the new words is saved. One that does
     * not may be saved yet, so it is "not confirmed" and never "not saved".
     *
     * @param non-empty-array<int, array{ref: string, expect: string, value: string}> $unknown
     * @param list<int> $saved
     * @return array{saved: list<int>, failed: array{0: int, 1: RuntimeException}|null}
     */
    private function readAfterLostAnswer(array $unknown, array $saved): array
    {
        $now = $this->readMany(array_values(array_column($unknown, 'ref')));
        $first = null;
        // A website that does not answer one reading is not asked again: each wait would be a long one.
        $silent = false;

        foreach ($unknown as $place => $write) {
            try {
                $sha = isset($now[$write['ref']]) ? $now[$write['ref']]['sha'] : ($silent ? '' : $this->read($write['ref'])['sha']);
            } catch (RuntimeException $e) {
                $silent = $e->getCode() === self::LOST;
                $sha = '';
            }

            if ($sha === hash('sha256', $write['value'])) {
                $saved[] = $place;
            } else {
                $first ??= $place;
            }
        }

        return ['saved' => $saved, 'failed' => $first === null ? null : [$first, new ContentUnsure(
            'The website did not confirm that this was saved. Look at your site before you try again.'
        )]];
    }

    /** The website's word that a field is saved, or why not. */
    private static function savedSha(string $sha, string $expectSha, string $value): string
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1) {
            throw new RuntimeException('The website did not confirm the page content was saved.');
        }

        // "ok" with the old words still there: WooCommerce does not say when another plugin refused.
        if ($sha === $expectSha && $sha !== hash('sha256', $value)) {
            throw new RuntimeException('The website kept the old words: this was not saved.', self::ITEM);
        }

        return $sha;
    }

    /**
     * A product's category or picture was sent and no usable answer came back: it may be saved or not. The
     * shop is read once more, nothing is written again, and only what that reading shows is said.
     *
     * @return string The new value's SHA-256, when the shop shows it.
     * @throws ContentUnsure when it shows anything else, or cannot be read.
     */
    private function chosenAfterLostAnswer(string $ref, string $expectSha, string $value): string
    {
        try {
            $now = $this->read($ref)['sha'];
        } catch (RuntimeException $e) {
            $now = '';
        }

        if ($now === hash('sha256', $value)) {
            return $now;
        }

        // Making a picture's copies can take a while, and it may finish yet.
        if (str_ends_with($ref, '/weight')) {
            throw new ContentUnsure('The website did not confirm that the picture was changed. Wait a minute and look at the page before you try again.');
        }

        // Still the old one: the website may be saving yet, so this is not "nothing happened".
        if (preg_match('#/(?:excerpt|search_title|search_description|alt|name)$#D', $ref) === 1) {
            throw new ContentUnsure('The website did not confirm that the words were saved. Look at the page before you try again.');
        }

        $picture = str_ends_with($ref, '/picture');
        $field = $picture ? 'picture' : 'category';

        throw new ContentUnsure($now === $expectSha
            ? 'The website did not confirm the ' . $field . ' of this product. Read again straight after, the product '
                . ($picture ? 'was still as it was' : 'was still in the category it was in') . '. Look at the product before you try again.'
            : 'WooCommerce did not confirm the ' . $field . ' of this product: look at the product.');
    }

    /**
     * Everything a plan works on: published pages, posts and products with their words, and the
     * pictures, asked for 200 of each at a time. No price, stock, order or customer is in it. `more` is how
     * many things were left out; `search` says the site can keep search titles and descriptions of
     * its own (no SEO plugin writes them).
     *
     * @return array{items: list<array<string, mixed>>, pictures: list<array<string, mixed>>, more: int, search: bool}
     */
    public function things(): array
    {
        $text = static fn (mixed $value, int $most): string => is_string($value) && mb_check_encoding($value, 'UTF-8') ? mb_substr($value, 0, $most) : '';
        $address = static fn (mixed $value): string => is_string($value) && preg_match('#^https?://#i', $value) === 1 ? mb_substr($value, 0, 500) : '';
        $texts = static fn (mixed $list, int $most): array => array_map(static fn (mixed $one): string => $text($one, 500), array_slice(is_array($list) ? array_values($list) : [], 0, $most));
        $items = $used = $pictures = [];
        $from = $total = $images = 0;
        $others = null;
        $home = '';
        $leftOut = false;
        $answers = 0;

        do {
            $answer = $this->call('things', ['from' => $from]);
            $rows = static fn (string $key): array => array_values(array_filter(
                is_array($answer[$key] ?? null) ? $answer[$key] : [],
                static fn (mixed $row): bool => is_array($row) && is_int($row['id'] ?? null) && $row['id'] > 0
            ));

            // Addresses the site answers that are no thing a plan changes, told once. Null when they are not all told.
            $home = $home !== '' ? $home : $address($answer['home'] ?? '');
            $leftOut = $leftOut || ($answer['left_out'] ?? false) === true;
            $others ??= is_array($answer['others'] ?? null) ? array_values(array_filter(array_map($address, $answer['others']))) : null;

            foreach ($rows('items') as $row) {
                $type = $row['type'] ?? '';

                if (!in_array($type, ['page', 'post', 'product'], true) || count($items) >= self::MAX_THINGS) {
                    continue;
                }

                $ref = $type . '/' . $row['id'];

                foreach (is_array($row['uses'] ?? null) ? $row['uses'] : [] as $picture) {
                    if (is_int($picture) && count($used[$picture] ?? []) < 5) {
                        $used[$picture][] = $ref;
                    }
                }

                // Its pictures with no description of their own: each address, and the number its class gives.
                $bare = [];

                foreach (array_slice(is_array($row['bare'] ?? null) ? $row['bare'] : [], 0, 100) as $tag) {
                    if (is_array($tag) && $text($tag['src'] ?? '', 500) !== '') {
                        $bare[] = ['src' => $text($tag['src'], 500), 'id' => max(0, (int) ($tag['id'] ?? 0))];
                    }
                }

                // Only a post comes with the day it was published.
                $date = $text($row['date'] ?? '', 10);
                $items[] = ($bare === [] ? [] : ['bare' => $bare]) + ($date !== '' ? ['date' => $date] : []) + [
                    'ref' => $ref, 'type' => $type, 'id' => $row['id'], 'title' => $text($row['title'] ?? '', 200), 'url' => $address($row['url'] ?? ''),
                    'words' => $text($row['words'] ?? '', 1200), 'length' => max(0, (int) ($row['length'] ?? 0)), 'hash' => $text($row['hash'] ?? '', 32), 'excerpt' => $text($row['excerpt'] ?? '', 1200),
                    'search_title' => $text($row['search_title'] ?? '', 500), 'search_description' => $text($row['search_description'] ?? '', 500),
                    'categories' => $texts($row['categories'] ?? [], 100), 'uncategorised' => ($row['uncategorised'] ?? false) === true,
                    'picture' => max(0, (int) ($row['picture'] ?? 0)), 'builder' => $text($row['builder'] ?? '', 40),
                    'links' => $texts($row['links'] ?? [], 200),
                    'headings' => array_map('intval', array_slice(is_array($row['headings'] ?? null) ? array_values($row['headings']) : [], 0, 100)),
                    'shows' => ($row['shows'] ?? false) === true,
                ];
            }

            foreach ($rows('pictures') as $row) {
                if (count($pictures) < self::MAX_THINGS) {
                    $pictures[] = ['ref' => 'attachment/' . $row['id'], 'id' => $row['id'], 'name' => $text($row['name'] ?? '', 200), 'url' => $address($row['url'] ?? ''),
                        'alt' => $text($row['alt'] ?? '', 500), 'bytes' => max(0, (int) ($row['bytes'] ?? 0)), 'used' => []];
                }
            }

            $total = max(0, (int) ($answer['total'] ?? 0));
            $images = max(0, (int) ($answer['images'] ?? 0));
            $next = is_int($answer['next'] ?? null) ? $answer['next'] : 0;
            // An answer may bring nothing (200 files that are no pictures of ours) with more behind it, so the
            // website's own count decides: go on while a list has room and rows still to come.
            $further = $next > $from;
            $more = $further && ++$answers < self::MAX_ANSWERS
                && ((count($items) < self::MAX_THINGS && $next < $total) || (count($pictures) < self::MAX_THINGS && $next < $images));
            $from = $next;
        } while ($more);

        $unread = count($pictures) >= self::MAX_THINGS ? max(0, $images - count($pictures)) : ($further ? max(0, $images - $from) : 0);

        // Only now: a picture may be shown by a page that came in a later answer.
        foreach ($pictures as &$picture) {
            $picture['used'] = $used[$picture['id']] ?? [];
        }

        unset($picture);

        return ['items' => $items, 'pictures' => $pictures, 'others' => $others, 'home' => $home, 'left_out' => $leftOut,
            'more' => max(0, $total - count($items)) + $unread, 'search' => ($answer['search'] ?? false) === true];
    }

    /**
     * A new page or post, as a draft only an administrator can see.
     *
     * @return array{ref: string, title: string, url: string, words: string, content: string}
     *         ref is the draft's status ("page/12/status"); words and content are its title and
     *         content as the CMS stored them.
     */
    public function create(string $type, string $title, string $content, string $author): array
    {
        $answer = $this->call('create', ['type' => $type, 'title' => $title, 'content' => $content, 'author' => $author]);
        $item = is_array($answer['item'] ?? null) ? self::item($answer['item']) : null;

        if (
            $item === null || $item['field'] !== 'status' || $item['value'] !== 'draft'
            || !is_string($answer['words'] ?? null) || !is_string($answer['content'] ?? null)
        ) {
            throw new RuntimeException('The website did not confirm the new page.');
        }

        return ['ref' => $item['ref'], 'title' => $item['title'], 'url' => $item['url'], 'words' => $answer['words'], 'content' => $answer['content']];
    }

    /**
     * Publish a page Webgentic made, or take it off the site again. $hold names the title and
     * content that were reviewed (their SHA-256): required to publish.
     *
     * @param array<string, string> $hold
     * @return string The page's address now.
     * @throws ContentConflict when the page is not as it was.
     */
    public function setStatus(string $ref, string $from, string $to, array $hold): string
    {
        $answer = $this->call('write', ['ref' => $ref, 'expect' => hash('sha256', $from), 'value' => $to, 'hold' => $hold]);

        if (($answer['sha'] ?? '') !== hash('sha256', $to)) {
            throw new RuntimeException('The website did not confirm that the page was ' . ($to === 'publish' ? 'published' : 'taken off') . '.');
        }

        return is_string($answer['url'] ?? null) && preg_match('#^https?://#i', $answer['url']) === 1 ? mb_substr($answer['url'], 0, 500) : '';
    }

    /** Whether the website gave no answer that can be read: what was asked may be done, or be done yet. */
    public static function unanswered(RuntimeException $e): bool
    {
        return $e->getCode() === self::LOST;
    }

    /** @param array<string, string> $hold Bin a draft Webgentic made, if nobody edited it since. */
    public function discard(string $ref, array $hold): void
    {
        $this->call('discard', ['ref' => $ref, 'hold' => $hold]);
    }

    /** @param array<string, string> $hold A draft Webgentic made goes to the CMS's bin, if nobody edited it since. */
    public function remove(string $ref, array $hold): void
    {
        $this->call('remove', ['ref' => $ref, 'hold' => $hold]);
    }

    /**
     * The published pages and posts with their words, the last changed first. `search` says that
     * each can keep a search title and description of its own.
     *
     * `menus` are those a block theme keeps as content (an older plugin sends none); one that
     * holds a page list says its entries in `listed`. `classic` says the site has menus of the
     * older kind, which cannot be written here.
     *
     * @return array{items: list<array{ref: string, type: string, id: int, field: string, title: string, url: string, value: string, sha: string, builder: string, shows: string, by: string}>, more: bool, search: bool, menus: list<array<string, mixed>>, classic: bool}
     */
    public function pages(): array
    {
        $answer = $this->call('pages', []);
        $items = array_map(
            static fn (mixed $item): ?array => is_array($item) ? self::item($item) : null,
            is_array($answer['items'] ?? null) ? array_slice(array_values($answer['items']), 0, 100) : []
        );

        $menus = array_map(
            static fn (mixed $item): ?array => is_array($item) ? self::item($item) : null,
            is_array($answer['menus'] ?? null) ? array_slice(array_values($answer['menus']), 0, 10) : []
        );

        return ['items' => array_values(array_filter($items)), 'more' => ($answer['more'] ?? false) === true, 'search' => ($answer['search'] ?? false) === true,
            'menus' => array_values(array_filter($menus)), 'classic' => ($answer['classic'] ?? false) === true];
    }

    /**
     * The folders of the theme the site uses, from the site's folder: the theme, then the one it is
     * a child of. Null when the CMS does not say (a plugin older than the question, a website that
     * does not answer, or a folder it cannot name plainly): which theme is in use is then not known,
     * and is not guessed here.
     *
     * @return list<string>|null
     */
    public function themesInUse(): ?array
    {
        try {
            $themes = $this->call('site', [])['themes'] ?? null;
        } catch (RuntimeException $e) {
            return null;
        }

        if (!is_array($themes) || count($themes) > 2) {
            return null;
        }

        // All of it or none: with the theme left out, the one it is a child of would be taken for the theme in use.
        foreach ($themes as $one) {
            if (!is_string($one) || !self::sitePath($one)) {
                return null;
            }
        }

        return array_values($themes);
    }

    /**
     * What the website's files cannot say: which plugins are on, how many pages, posts and products
     * there are, the menus, the sign-up and comment settings and the updates it is waiting to make.
     * Read only. Null when the website does not say (an older plugin, or no answer).
     *
     * @return array<string, mixed>|null not yet checked: the caller takes each value by its type
     */
    public function facts(): ?array
    {
        // A short wait: the security review this is for must not hang on a slow website.
        $this->wait = min(5, $this->timeout);

        try {
            $facts = $this->call('facts', [])['facts'] ?? null;
        } catch (RuntimeException $e) {
            return null;
        } finally {
            $this->wait = null;
        }

        return is_array($facts) ? $facts : null;
    }

    /**
     * A picture into the CMS's media library: private, until showPicture(). `kept` says that nothing
     * is at its address yet, because the website reads the file $keep names: see KeptPictures.
     *
     * @return array{id: int, url: string, width: int, height: int, kept: bool}
     */
    public function addPicture(string $name, string $bytes, string $alt, string $author, string $keep = ''): array
    {
        if (strlen($bytes) > self::MAX_PICTURE_BYTES) {
            throw new RuntimeException('That picture is too large for the media library: at most 5 MB.');
        }

        $answer = $this->call('media', ['name' => $name, 'alt' => $alt, 'author' => $author, 'keep' => $keep, 'data' => base64_encode($bytes)]);
        $id = $answer['id'] ?? 0;
        $url = $answer['url'] ?? '';

        if (!is_int($id) || $id < 1 || !is_string($url) || preg_match('#^https?://[^\s"\'<>]+$#iD', $url) !== 1 || strlen($url) > 1000) {
            throw new RuntimeException('The website did not confirm that the picture was added.');
        }

        return ['id' => $id, 'url' => $url, 'width' => (int) ($answer['width'] ?? 0), 'height' => (int) ($answer['height'] ?? 0), 'kept' => $keep !== '' && ($answer['kept'] ?? false) === true];
    }

    /**
     * Put a kept picture at its address, just before the page that shows it changes. With $ifUsed,
     * only when something in the CMS speaks of it already, as the draft of a new page does.
     */
    public function placePicture(int $id, bool $ifUsed): bool
    {
        return ($this->call('media_place', ['id' => $id, 'if_used' => $ifUsed])['placed'] ?? false) === true;
    }

    /** Take it away from there again, when that page could not be changed. */
    public function hidePicture(int $id, string $keep): void
    {
        $this->call('media_hide', ['id' => $id, 'keep' => $keep]);
    }

    /**
     * Pictures the media library has already, the newest first; or the one with this number.
     *
     * @return array{items: list<array{id: int, url: string, name: string, alt: string, width: int, height: int, small: string}>, more: bool}
     */
    public function pictures(string $word, int $from, int $id = 0): array
    {
        $answer = $this->call('media_list', ['word' => $word, 'from' => $from, 'id' => $id]);
        $items = [];
        $text = static fn (mixed $value, int $most): string => is_string($value) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, $most) : '';

        foreach (is_array($answer['items'] ?? null) ? array_slice($answer['items'], 0, 24) : [] as $item) {
            $url = is_array($item) && is_string($item['url'] ?? null) ? $item['url'] : '';

            if (!is_int($item['id'] ?? null) || $item['id'] < 1 || preg_match('#^https?://[^\s"\'<>]+$#iD', $url) !== 1 || strlen($url) > 1000) {
                continue;
            }

            $small = is_string($item['small'] ?? null) && preg_match('#^data:image/(?:jpeg|png|webp|gif);base64,[A-Za-z0-9+/=]{1,60000}$#D', $item['small']) === 1 ? $item['small'] : '';
            $items[] = ['id' => $item['id'], 'url' => $url, 'name' => $text($item['name'] ?? '', 200), 'alt' => $text($item['alt'] ?? '', 300),
                'width' => max(0, (int) ($item['width'] ?? 0)), 'height' => max(0, (int) ($item['height'] ?? 0)), 'small' => $small];
        }

        // Where to go on from: past the ones that were looked at, not only the ones that can be used.
        $next = is_int($answer['next'] ?? null) ? $answer['next'] : 0;

        return ['items' => $items, 'more' => ($answer['more'] ?? false) === true && $next > $from, 'next' => $next];
    }

    /**
     * The shop's own categories, to choose one from. `default` is where WooCommerce files a product
     * that has none.
     *
     * @return array{items: list<array{id: int, name: string}>, more: bool, default: int}
     */
    public function categories(): array
    {
        $answer = $this->call('categories', []);
        $items = [];

        foreach (is_array($answer['items'] ?? null) ? array_slice($answer['items'], 0, 500) : [] as $item) {
            $name = is_array($item) && is_string($item['name'] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $item['name'])), 0, 200) : '';

            if ($name !== '' && is_int($item['id'] ?? null) && $item['id'] > 0) {
                $items[] = ['id' => $item['id'], 'name' => $name];
            }
        }

        return ['items' => $items, 'more' => ($answer['more'] ?? false) === true, 'default' => max(0, (int) ($answer['default'] ?? 0))];
    }

    /** A picture whose page is published now: an ordinary one in the media library. */
    public function showPicture(int $id): void
    {
        $this->call('media_show', ['id' => $id]);
    }

    /** Take a picture Webgentic added out of the media library. Refused while a page uses it. */
    public function dropPicture(int $id): void
    {
        $this->call('media_discard', ['id' => $id]);
    }

    /**
     * The forms that may be placed on a page: those the site has, and the plugin's own. Each block
     * is made here from a kind that is known, a number and a title stripped of anything that could
     * end it, so nothing the website sends is written into a page as it came.
     *
     * @return list<array{name: string, block: string}>
     */
    public function forms(): array
    {
        $answer = $this->call('forms', []);
        $forms = [];
        $own = [];

        foreach (is_array($answer['forms'] ?? null) ? $answer['forms'] : [] as $form) {
            $kind = is_array($form) && is_string($form['kind'] ?? null) ? $form['kind'] : '';
            $id = is_array($form) && is_int($form['id'] ?? null) ? $form['id'] : 0;

            if (!isset(self::FORMS[$kind]) || ($id < 1 && $kind !== 'wgl_contact_form')) {
                continue;
            }

            $simple = $kind === 'wgl_contact_form';
            $id = $simple ? 0 : $id;
            $title = is_string($form['title'] ?? null) ? $form['title'] : '';
            $title = trim((string) preg_replace(['/[\x00-\x1f\x7f"\'\[\]<>&\\\\]+|--+/u', '/\s+/u'], ' ', $title));
            $title = mb_substr($title, 0, 80);
            [$code, $by] = self::FORMS[$kind];

            $made = [
                'name' => $simple ? $by : $by . ($title === '' ? ', form ' . $id : ', "' . $title . '"'),
                'block' => "<!-- wp:shortcode -->\n" . sprintf($code, $id, $title) . "\n<!-- /wp:shortcode -->",
            ];

            // Each form once, however often it is listed.
            if ($simple) {
                $own = [$made];
            } else {
                $forms[$kind . ' ' . $id] ??= $made;
            }
        }

        // Thirty of the site's at most, and ours after them: the limit never cuts it off.
        return array_merge(array_slice(array_values($forms), 0, 30), $own);
    }

    /**
     * @param array<string, mixed> $item
     * @return array{ref: string, type: string, id: int, field: string, title: string, url: string, value: string, sha: string, builder: string, shows: string, by: string}|null
     */
    private static function item(array $item): ?array
    {
        $ref = is_string($item['ref'] ?? null) ? $item['ref'] : '';

        if (
            preg_match('#^([a-z_]{1,30})/([1-9][0-9]{0,18})/(content|title|excerpt|status|search_title|search_description|category|picture|alt|weight|name)$#D', $ref, $m) !== 1
            || !is_string($item['value'] ?? null)
            // A name is a category's: everything else that has one calls it a title.
            || ($m[3] === 'name' && !in_array($m[1], ['product_cat', 'category'], true))
        ) {
            return null;
        }

        $url = is_string($item['url'] ?? null) && preg_match('#^https?://#i', $item['url']) === 1 ? $item['url'] : '';
        // An older plugin says neither: every page is then taken to show its own words.
        $shows = ($item['shows'] ?? '') === 'posts' ? 'posts' : '';

        // A value picked from a list comes with the list: "12: Tables".
        $choose = is_array($item['choose'] ?? null) ? array_values(array_filter(array_slice($item['choose'], 0, 500), 'is_string')) : [];

        // A menu's page list, written out as links: what the AI edits in place of the list.
        $listed = $m[1] === 'wp_navigation' && is_string($item['listed'] ?? null) && strlen($item['listed']) <= self::MAX_VALUE_BYTES
            ? ['listed' => $item['listed']] : [];

        $weight = $m[3] === 'weight' ? ['bytes' => max(0, (int) ($item['bytes'] ?? 0)), 'printed' => max(0, (int) ($item['printed'] ?? 0))] : [];

        return $weight + $listed + ($choose === [] ? [] : ['choose' => array_map(static fn (string $one): string => mb_substr($one, 0, 220), $choose)]) + [
            'ref' => $ref,
            'type' => $m[1],
            'id' => (int) $m[2],
            'field' => $m[3],
            'title' => mb_substr(is_string($item['title'] ?? null) ? $item['title'] : '', 0, 200),
            'url' => mb_substr($url, 0, 500),
            'value' => $item['value'],
            'sha' => hash('sha256', $item['value']),
            'builder' => mb_substr(is_string($item['builder'] ?? null) ? $item['builder'] : '', 0, 40),
            'shows' => $shows,
            'by' => $shows !== '' && is_string($item['by'] ?? null) && self::drawnBy($item['by']) ? $item['by'] : '',
        ];
    }

    /**
     * What draws an address, as the plugin may name it: page content by its reference
     * ("wp_template/31/content"), or a file by its path from the site's folder, of plain parts only.
     * It is read by the AI and shown to the owner, so nothing else is passed on.
     */
    private static function drawnBy(string $by): bool
    {
        return preg_match('#^[a-z_]{1,30}/[1-9][0-9]{0,18}/content$#D', $by) === 1 || self::sitePath($by);
    }

    /** A path from the site's folder, of plain parts only: no "..", no part that starts with a dot, nothing but letters, digits, ".", "_" and "-". */
    private static function sitePath(string $path): bool
    {
        return strlen($path) <= 300 && preg_match('#^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D', $path) === 1;
    }

    /**
     * One signed request. The body carries the time and a nonce; the signature covers the body.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function call(string $op, array $data, ?string $at = null): array
    {
        $body = (string) json_encode(
            ['op' => $op, 'ts' => time(), 'nonce' => bin2hex(random_bytes(16))] + $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $headers = [
            'Content-Type' => 'application/json',
            'X-Webgentic-Signature' => 'sha256=' . hash_hmac('sha256', $body, $this->secret),
        ];
        $response = ($this->transport)($at ?? $this->endpoint, $body, $headers);
        $answer = json_decode($response['body'], true);
        $answer = is_array($answer) ? $answer : [];
        self::accept($response['status'], $answer);

        return $answer;
    }

    /**
     * Throw what an answer, to a request or to one thing of it, says went wrong.
     *
     * @param array<string, mixed> $answer
     */
    private static function accept(int $status, array $answer): void
    {
        // The plugin always says ok or why not. "used" is a request sent twice on its way: the first may have worked.
        $refused = ($answer['ok'] ?? null) === false && is_string($answer['error'] ?? null) && $answer['error'] !== 'used';
        $code = $refused ? 0 : self::LOST;

        if ($refused && ($status === 422 || ($answer['item'] ?? false) === true || in_array($answer['error'], ['no such page content', 'made with a page builder', 'not saved'], true))) {
            $code = self::ITEM;
        }

        if ($status === 409) {
            throw new ContentConflict('The page was changed on the website since this change was made.', $code);
        }

        if ($status !== 200 || ($answer['ok'] ?? false) !== true) {
            $why = is_string($answer['error'] ?? null) ? mb_substr($answer['error'], 0, 200) : '';

            if (($answer['unsure'] ?? false) === true) {
                throw new ContentUnsure($why . '.');
            }

            throw new RuntimeException(
                $status === 0
                    ? 'The website did not answer the request for its page content.'
                    : 'The website refused the request for its page content (HTTP ' . $status . ($why !== '' ? ': ' . $why : '') . ').',
                $code
            );
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function post(string $url, string $body, array $headers): array
    {
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => $this->wait ?? $this->timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);
        // One byte more than the limit, so that an answer cut short is never taken for a whole one.
        $answer = @file_get_contents($url, false, $context, 0, self::MAX_ANSWER_BYTES + 1);
        $status = 0;

        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $status, 'body' => is_string($answer) && strlen($answer) <= self::MAX_ANSWER_BYTES ? $answer : ''];
    }
}
