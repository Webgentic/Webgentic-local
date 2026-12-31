<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\DenyList;

/**
 * Changing words without the AI: find them in the files and the pages, and replace them.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait TextFixTools
{
    /** How many files findText() has read, so a text fix can say when there was nothing to read. */
    private int $searchedFiles = 0;

    /** Files findText() found words in, relative path => full path, for textPlaces(). */
    private array $foundFiles = [];

    /** Files a text fix looks in: templates and other text that holds what a page says. */
    private const TEXT_FIX_EXTENSIONS = [
        'php', 'phtml', 'html', 'htm', 'twig', 'tpl', 'inc', 'xml', 'json', 'js', 'mustache', 'hbs', 'liquid', 'md', 'txt',
        // Only a translation's CSV (Magento's i18n folder): any other CSV is data, not words on a page.
        'csv',
    ];

    /** Folders a text fix never looks in: dependencies, caches, built copies and uploads. */
    private const TEXT_FIX_SKIP = ['node_modules', 'vendor', 'cache', 'var', 'generated', 'static', 'uploads', 'files'];

    /**
     * Change some words on the site without asking Claude: when the words appear exactly once in
     * the files Webgentic may change, a waiting change is made that swaps them, for review like
     * any other. Nothing is published. When they appear nowhere, or in more than one place, it
     * says so and changes nothing, so the person can ask Claude instead.
     *
     * Reads `conversation_id`, `find` (the words on the page) and `replace` (the new words).
     * With `certain` (an old copyright year, which has to be the one visitors read) nothing is made:
     * the files cannot say what a visitor reads, so the request goes to the message box.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> status made (with change_id and path), not_found, many (with count and files) or unsure
     */
    private function changeTextFix(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $userId = (int) ($payload['user_id'] ?? 0);
        $clean = static function (mixed $value): string {
            $text = is_string($value) ? $value : '';
            $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

            return trim($text);
        };
        $find = $clean($payload['find'] ?? '');
        $replace = $clean($payload['replace'] ?? '');

        if (mb_strlen($find) < 2) {
            throw new UserFacingException('Say which words to change: at least two characters.');
        }

        if (mb_strlen($find) > self::TEXT_FIX_MAX || mb_strlen($replace) > self::TEXT_FIX_MAX) {
            throw new UserFacingException('A text fix is for up to ' . self::TEXT_FIX_MAX . ' characters. Ask the AI for a longer change.');
        }

        if ($find === $replace) {
            throw new UserFacingException('The new words are the same as the old ones, so there is nothing to change.');
        }

        // The words as typed, then as HTML writes them (Rooms & Suites is "Rooms &amp; Suites"
        // in a template). The first spelling found anywhere is the one used.
        $spellings = [[$find, $replace]];
        $encoded = [htmlspecialchars($find, ENT_NOQUOTES | ENT_HTML5, 'UTF-8'), htmlspecialchars($replace, ENT_NOQUOTES | ENT_HTML5, 'UTF-8')];

        if ($encoded[0] !== $find) {
            $spellings[] = $encoded;
        }

        // In a PHP string in single quotes an apostrophe is written \' ('Guest\'s room'): the new
        // words get the same escaping, so the code still runs.
        if (str_contains($find, "'")) {
            $slashed = static fn (string $text): string => strtr($text, ['\\' => '\\\\', "'" => "\\'"]);
            $spellings[] = [$slashed($find), $slashed($replace), 'escaped'];
        }

        // An old year is changed only where visitors read it, and the files cannot say that.
        if (($payload['certain'] ?? false) === true) {
            return ['status' => 'unsure', 'message' => 'The files alone cannot say which year visitors read.'];
        }

        $hits = [];
        $used = $spellings[0];

        foreach ($spellings as $spelling) {
            $hits = $this->findText($spelling[0]);

            if ($hits !== []) {
                $used = $spelling;
                break;
            }
        }

        // Words a template breaks over two lines ("Walks from" at the end of one line, "the door"
        // on the next) read as one line on the page: found with any run of spaces and line breaks
        // between the words, then changed as the file has them.
        if ($hits === [] && preg_match('/\s/u', $find) === 1) {
            foreach (array_slice($spellings, 0, 2) as $spelling) {
                $pattern = '/' . implode('\s+', array_map(
                    static fn (string $word): string => preg_quote($word, '/'),
                    preg_split('/\s+/u', $spelling[0]) ?: []
                )) . '/u';
                $literal = $this->findLoose($pattern);

                if ($literal !== null) {
                    $hits = $this->findText($literal);
                    $used = [$literal, $spelling[1]];
                    break;
                }
            }
        }

        // Words typed with other capitals, or a straight apostrophe where the site has a curly
        // one ("harbour view's" for "Harbour View’s"): found as the file writes them, and the
        // reply says how they are written there. New words keep the site's curly apostrophe.
        $near = null;

        if ($hits === []) {
            $literal = $this->findNear($find);

            if ($literal !== null && $literal !== $find) {
                $hits = $this->findText($literal);

                if ($hits !== []) {
                    $near = $literal;
                    $used = [$literal, str_contains($literal, '’') ? str_replace("'", '’', $replace) : $replace];
                }
            }
        }

        $total = array_sum($hits);
        $place = $payload['place'] ?? null;
        // "Change all": every place a visitor reads, in the files and in the pages the CMS keeps.
        $everywhere = $place === 'all' || ($payload['everywhere'] ?? false) === true;
        $pickedPage = is_array($place) && is_string($place['path'] ?? null) && self::isContentPath($place['path']);
        // The CMS's own pages (WordPress pages, posts, blocks, templates, menus): searched when the
        // files do not have the words, when every place is wanted, or when a page was picked.
        $pages = ['places' => [], 'items' => [], 'builder' => 0, 'error' => '', 'needle' => '', 'new' => '', 'searched' => false];

        if ($total === 0 || $everywhere || $pickedPage) {
            $pages = $this->contentPlaces($find, $replace);
        }

        $pageCount = count($pages['places']);

        if ($total === 0 && $pageCount === 0 && $pages['builder'] > 0) {
            return [
                'status' => 'not_found',
                'builder' => true,
                'message' => 'Those words are on a page made with a page builder, which keeps its own copy of them. '
                    . 'Change them in the page builder, or ask the AI.',
            ];
        }

        if ($total === 0 && $pageCount === 0 && $pages['error'] !== '') {
            return [
                'status' => 'not_found',
                'message' => 'Those words are not in the site\'s files, and its pages could not be searched: ' . $pages['error'],
            ];
        }

        if ($total === 0 && $pageCount === 0) {
            // No theme or template files at all (a folder on the allow-list that does not exist
            // yet): say that, rather than "not in the files", which sends a person looking.
            if ($this->searchedFiles === 0 && !$pages['searched']) {
                return [
                    'status' => 'not_found',
                    'nothing_to_search' => true,
                    'message' => 'There are no template files here that a text fix can search, so nothing was looked at. '
                        . 'Ask the AI instead, or ask the owner which folders Webgentic may change.',
                ];
            }

            return [
                'status' => 'not_found',
                'message' => $pages['searched']
                    ? 'Those words are not in the files Webgentic can change or in the site\'s pages. They may be '
                        . 'written differently, or kept somewhere else (a plugin\'s settings, a widget).'
                    : 'Those words are not in the files Webgentic can change. They may be content kept in the '
                        . 'CMS (pages and posts are edited there), or written differently in the code.',
            ];
        }

        // Where the person was when they asked, so History can say "Asked on" for a text fix too.
        $context = self::pageContext($payload['context'] ?? null);
        $places = $total > 0 && $total <= ($everywhere ? self::TEXT_FIX_EVERYWHERE : self::TEXT_FIX_PLACES)
            ? $this->textPlaces($hits, $used[0]) : [];
        $chosen = [];
        $chosenPages = [];

        if ($everywhere) {
            if ($total > self::TEXT_FIX_EVERYWHERE) {
                throw new UserFacingException('Those words are in more than ' . self::TEXT_FIX_EVERYWHERE
                    . ' places in the site\'s files, too many to change at once without the AI. Ask the AI instead.');
            }

            // Every place a visitor reads: never one inside a tag (a link's address, a class).
            $chosen = array_values(array_filter($places, static fn (array $one): bool => !$one['code']));
            $chosenPages = $pages['places'];

            if ($chosen === [] && $chosenPages === []) {
                throw new UserFacingException('Those words are only inside the page’s code here. Pick one place, or ask the AI.');
            }
        } elseif ($pickedPage) {
            foreach ($pages['places'] as $candidate) {
                if ($candidate['path'] === $place['path'] && $candidate['n'] === ($place['n'] ?? null)) {
                    $chosenPages = [$candidate];
                }
            }

            if ($chosenPages === []) {
                throw new UserFacingException('Those words are no longer in that place. Try the change again.');
            }
        } elseif ($total + $pageCount > 1) {
            if (is_array($place) && is_string($place['path'] ?? null) && is_int($place['n'] ?? null)) {
                foreach ($places as $candidate) {
                    if ($candidate['path'] === $place['path'] && $candidate['n'] === $place['n']) {
                        $chosen = [$candidate];
                    }
                }

                if ($chosen === [] && $places !== []) {
                    throw new UserFacingException('Those words are no longer in that place. Try the change again.');
                }
            }

            if ($chosen === []) {
                arsort($hits);
                // Too many places to pick from one by one: how many a visitor reads, so the drawer
                // can still offer to change them all at once.
                $readable = $total > 0 && $total <= self::TEXT_FIX_EVERYWHERE
                    ? count(array_filter($this->textPlaces($hits, $used[0]), static fn (array $one): bool => !$one['code']))
                    : 0;
                $listed = $total > 0 ? $places : $pages['places'];

                return [
                    'status' => 'many',
                    'count' => $total + $pageCount,
                    'files' => array_slice(array_map(
                        static fn (string $path, int $count): array => ['path' => $path, 'count' => $count],
                        array_keys($hits),
                        array_values($hits)
                    ), 0, 5),
                    // Up to six places can be chosen from in the drawer, without the AI.
                    'places' => count($listed) <= self::TEXT_FIX_PLACES ? $listed : [],
                    'everywhere_count' => $total > 0 ? $readable : $pageCount,
                    'message' => $total > 0
                        ? 'Those words appear ' . $total . ' times in the site\'s files.'
                        : 'Those words appear ' . $pageCount . ' times in the site\'s pages.',
                    'written_as' => $near === null ? null : self::readableWords($near),
                ];
            }
        } elseif ($total === 1) {
            $chosen = $places !== [] ? $places : [['path' => (string) array_key_first($hits), 'n' => 1, 'line' => 0]];
        } else {
            $chosenPages = $pages['places'];
        }

        $placeCount = count($chosen) + count($chosenPages);
        $total += $pageCount;
        $everywhere = $placeCount > 1;
        // The words as the site writes them, when they were typed differently.
        if ($near !== null) {
            $find = self::readableWords($near);
            $replace = $used[1];
        }

        $paths = array_values(array_unique(array_map(static fn (array $one): string => (string) $one['path'], $chosen)));
        $pageLabels = array_values(array_unique(array_map(static fn (array $one): string => (string) $one['label'], $chosenPages)));
        $path = $paths[0] ?? (string) $chosenPages[0]['path'];
        $where = implode(', ', array_merge($paths, $pageLabels));
        // Curly quotes: changeTitle() trims straight ones from the ends, and both halves fit in 80.
        $title = self::changeTitle(
            'Change “' . self::shortText($find, $everywhere ? 22 : 28) . '” to “' . self::shortText($replace, $everywhere ? 22 : 28) . '”'
                . ($everywhere ? ' (' . $placeCount . ' places)' : ''),
            ''
        );
        $plan = 'Text fix without AI: in ' . $where . ', change "' . $find . '" to "' . $replace . '"'
            . ($everywhere ? ' in ' . $placeCount . ' places.' : '.');

        $this->db->execute(
            'INSERT INTO changes (conversation_id, summary, plan, title, status, created_at, context)
             VALUES (?, \'\', ?, ?, \'proposed\', ?, ?)',
            [(int) $conversation['id'], $plan, $title, $this->clock->now(), $context]
        );
        $changeId = $this->db->lastInsertId();
        $stage = $this->stageFor($changeId);
        $stage->create();
        $this->db->execute('UPDATE changes SET stage_dir = ? WHERE id = ?', [$stage->dir(), $changeId]);

        foreach ($paths as $one) {
            $verdict = $stage->add($one);

            if (!$verdict->allowed) {
                $stage->destroy();
                $this->db->execute(
                    'UPDATE changes SET status = \'refused\', refused_reason = ?, decided_at = ? WHERE id = ?',
                    [$verdict->reason, $this->clock->now(), $changeId]
                );

                throw new UserFacingException('Webgentic may not change the file those words are in.');
            }

            $bytes = $stage->readStaged($one);
            $wanted = array_map(
                static fn (array $item): int => (int) $item['n'],
                array_values(array_filter($chosen, static fn (array $item): bool => $item['path'] === $one))
            );
            $offsets = self::offsetsOf($bytes, $used[0]);

            // Replace from the end, so the earlier offsets stay right.
            rsort($wanted);

            foreach ($wanted as $n) {
                if (!isset($offsets[$n - 1])) {
                    $stage->destroy();
                    $this->db->execute('DELETE FROM changes WHERE id = ?', [$changeId]);

                    throw new UserFacingException('The file changed while it was being read. Try again.');
                }

                // The new words written the way that place needs them: escaped inside a PHP or
                // JSON string, quotes doubled inside a CSV cell, as typed anywhere else.
                $new = ($used[2] ?? '') === 'escaped' ? $used[1] : self::fitReplacement($bytes, $offsets[$n - 1], $one, $used[1]);
                $bytes = substr_replace($bytes, $new, $offsets[$n - 1], strlen($used[0]));
            }

            Applier::writeAtomic($stage->stagedPath($one), $bytes);
        }

        // Page content: each piece as it is now and with the words swapped, published through the
        // CMS's own plugin, which refuses if the piece changed in the meantime.
        $byRef = [];

        foreach ($chosenPages as $one) {
            $byRef[(string) $one['ref']][] = (int) $one['n'];
        }

        foreach ($byRef as $ref => $wanted) {
            $item = $pages['items'][$ref];
            $value = (string) $item['value'];
            $offsets = self::offsetsOf($value, $pages['needle']);
            rsort($wanted);

            foreach ($wanted as $n) {
                $value = substr_replace($value, $pages['new'], $offsets[$n - 1], strlen($pages['needle']));
            }

            $this->db->execute(
                'INSERT INTO change_content
                    (change_id, cms, ref, path, label, url, before_value, after_value, before_sha, after_sha, shown)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'[]\')',
                [
                    $changeId,
                    $this->adapter->id(),
                    $ref,
                    $this->contentPath($ref),
                    self::contentLabel($item),
                    (string) $item['url'],
                    (string) $item['value'],
                    $value,
                    hash('sha256', (string) $item['value']),
                    hash('sha256', $value),
                ]
            );
        }

        if ($chosenPages !== []) {
            $this->db->execute(
                'UPDATE changes SET page_text = ? WHERE id = ?',
                [json_encode([['before' => $find, 'after' => $replace]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]', $changeId]
            );
        }

        if ($everywhere) {
            $summary = 'Changed "' . $find . '" to "' . $replace . '" in ' . ($placeCount === $total ? 'all ' : '')
                . $placeCount . ' places those words appear (' . $where . '). Made without AI.';
        } elseif ($chosenPages !== []) {
            $summary = 'Changed "' . $find . '" to "' . $replace . '" in the ' . $pageLabels[0]
                . ($total > 1 ? ', the one of ' . $total . ' places that was chosen.' : ', the one place those words appear.')
                . ' Made without AI.';
        } elseif ($total > 1) {
            $line = (int) ($chosen[0]['line'] ?? 0);
            $summary = 'Changed "' . $find . '" to "' . $replace . '" in ' . $path . ($line > 0 ? ' (line ' . $line . ')' : '')
                . ', the one of ' . $total . ' places that was chosen. Made without AI.';
        } else {
            $summary = 'Changed "' . $find . '" to "' . $replace . '" in ' . $path . ', the one place those words appear. '
                . 'Made without AI.';
        }

        $result = $this->finaliseProposal($changeId, $summary, $summary);

        if (($result['refused'] ?? null) !== null) {
            $this->db->execute('DELETE FROM change_content WHERE change_id = ?', [$changeId]);

            throw new UserFacingException((string) $result['refused']);
        }

        $this->db->execute('UPDATE conversations SET updated_at = ? WHERE id = ?', [$this->clock->now(), (int) $conversation['id']]);
        $this->audit('user:' . $userId, 'change.text_fix', (string) $changeId, $where, (string) ($payload['ip'] ?? ''));

        // Much longer words can wrap or push the page down: the review says so, beside the checks.
        $caution = self::lengthCaution($find, $replace, $path);

        if ($caution !== null) {
            $stored = json_decode((string) ($this->db->selectOne('SELECT checks FROM changes WHERE id = ?', [$changeId])['checks'] ?? ''), true);
            $stored = is_array($stored) ? $stored : [];
            $stored[] = $caution;
            $this->db->execute(
                'UPDATE changes SET checks = ? WHERE id = ?',
                [json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]', $changeId]
            );
        }

        return [
            'status' => 'made',
            'change_id' => $changeId,
            'conversation_id' => (int) $conversation['id'],
            'path' => $path,
            'places_changed' => $placeCount,
            'pages_changed' => count($chosenPages),
            'page_labels' => $pageLabels,
            'written_as' => $near === null ? null : self::readableWords($near),
        ];
    }

    /**
     * Where some words are in the page content the CMS keeps (WordPress pages, posts, reusable
     * blocks, templates and menus), for a text fix: each place a visitor reads, never one inside
     * a tag or a block's settings. Content made with a page builder is only counted: the builder
     * keeps its own copy, which would win.
     *
     * @return array{places: list<array<string, mixed>>, items: array<string, array<string, mixed>>, builder: int, error: string, needle: string, new: string, searched: bool}
     */
    private function contentPlaces(string $find, string $replace): array
    {
        $none = ['places' => [], 'items' => [], 'builder' => 0, 'error' => '', 'needle' => '', 'new' => '', 'searched' => false];
        $bridge = $this->contentBridge();

        if ($bridge === null) {
            return $none;
        }

        // The plugin searches by one word: the longest in the phrase.
        $search = $find;

        if (preg_match_all('/[\p{L}\p{N}]+/u', $find, $m) > 0) {
            usort($m[0], static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $search = $m[0][0];
        }

        try {
            $found = $bridge->find($search);
        } catch (\RuntimeException $e) {
            return ['error' => $e->getMessage()] + $none;
        }

        // The CMS keeps & < > as entities in a page's markup, so the new words are written so too.
        $new = htmlspecialchars($replace, ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
        $words = static function (string $text): string {
            $text = (string) preg_replace('/<[^>]*>?|^[^<]*>/u', ' ', mb_scrub($text, 'UTF-8'));

            return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        };

        foreach (array_values(array_unique([$find, htmlspecialchars($find, ENT_NOQUOTES | ENT_HTML5, 'UTF-8')])) as $needle) {
            $places = [];
            $items = [];
            $builder = 0;

            foreach ($found as $item) {
                $value = (string) $item['value'];
                $offsets = self::offsetsOf($value, $needle);

                if ($offsets === []) {
                    continue;
                }

                if ((string) $item['builder'] !== '') {
                    $builder += count($offsets);
                    continue;
                }

                foreach ($offsets as $i => $at) {
                    $head = substr($value, 0, $at);
                    $lt = strrpos($head, '<');
                    $gt = strrpos($head, '>');

                    // Inside a tag or a block's settings (<!-- wp:button {...} -->): not words a
                    // visitor reads.
                    if ($lt !== false && ($gt === false || $lt > $gt)) {
                        continue;
                    }

                    $before = $words(substr($value, max(0, $at - 200), min($at, 200)));
                    $after = $words(substr($value, $at + strlen($needle), 200));
                    $places[] = [
                        'path' => $this->contentPath((string) $item['ref']),
                        'ref' => (string) $item['ref'],
                        'n' => $i + 1,
                        'line' => 0,
                        'code' => false,
                        'tag' => 'content',
                        'label' => self::contentLabel($item),
                        'url' => (string) $item['url'],
                        'before' => mb_strlen($before) > 40 ? '…' . ltrim(mb_substr($before, -39)) : $before,
                        'after' => mb_strlen($after) > 40 ? rtrim(mb_substr($after, 0, 39)) . '…' : $after,
                    ];
                    $items[(string) $item['ref']] = $item;

                    if (count($places) >= self::TEXT_FIX_EVERYWHERE) {
                        break 2;
                    }
                }
            }

            if ($places !== [] || $builder > 0) {
                return ['places' => $places, 'items' => $items, 'builder' => $builder, 'error' => '', 'needle' => $needle, 'new' => $new, 'searched' => true];
            }
        }

        return ['searched' => true] + $none;
    }

    /**
     * Words found in a file as a person reads them on the page: one space between words, and no
     * backslash before a quote (a PHP string writes We\'re for We're).
     */
    private static function readableWords(string $words): string
    {
        return str_replace(['\\\'', '\\"'], ["'", '"'], (string) preg_replace('/\s+/u', ' ', $words));
    }

    /**
     * The first place some words appear with other capitals, other spaces or line breaks
     * between them, or curly quotes where straight ones were typed (and the other way round),
     * exactly as the file writes them; or null. Same files as findText().
     */
    private function findNear(string $find): ?string
    {
        $words = preg_split('/\s+/u', $find) ?: [];
        // A quote may be written escaped in a PHP string ('We\'re hiring'): the backslash is optional.
        $single = '\\\\?[\'’‘]';
        $double = '\\\\?["“”]';
        $quotes = ["'" => $single, '’' => $single, '‘' => $single, '"' => $double, '“' => $double, '”' => $double];
        $pattern = '/' . implode('\s+', array_map(
            static fn (string $word): string => strtr(preg_quote($word, '/'), $quotes),
            $words
        )) . '/iu';

        foreach ($this->textFiles(self::TEXT_FIX_EXTENSIONS) as $relative => $full) {
            if (str_ends_with(strtolower((string) $relative), '.csv') && !self::isTranslationFile((string) $relative)) {
                continue;
            }

            $bytes = @file_get_contents($full);

            if (is_string($bytes) && @preg_match($pattern, $bytes, $found) === 1) {
                return $found[0];
            }
        }

        return null;
    }

    /**
     * Where some words appear in the files Webgentic may change: path => how many times. Text
     * files only, up to 1 MB each and 20,000 files, skipping dependency, cache and upload folders.
     *
     * @return array<string, int>
     */
    private function findText(string $needle): array
    {
        $hits = [];

        foreach ($this->textFiles(self::TEXT_FIX_EXTENSIONS) as $relative => $full) {
            if (str_ends_with(strtolower((string) $relative), '.csv') && !self::isTranslationFile((string) $relative)) {
                continue;
            }

            $bytes = @file_get_contents($full);

            $this->searchedFiles++;

            if (is_string($bytes) && str_contains($bytes, $needle)) {
                $hits[$relative] = substr_count($bytes, $needle);
                $this->foundFiles[$relative] = $full;
            }
        }

        return $hits;
    }

    /**
     * The first place some words appear with a line break between them, as the file writes them
     * ("Walks from\n    the door"), or null. Same files as findText().
     */
    private function findLoose(string $pattern): ?string
    {
        foreach ($this->textFiles(self::TEXT_FIX_EXTENSIONS) as $relative => $full) {
            if (str_ends_with(strtolower((string) $relative), '.csv') && !self::isTranslationFile((string) $relative)) {
                continue;
            }

            $bytes = @file_get_contents($full);

            if (is_string($bytes) && preg_match($pattern, $bytes, $found) === 1 && str_contains($found[0], "\n")) {
                return $found[0];
            }
        }

        return null;
    }

    /**
     * New words written the way the place they go needs them: inside a PHP string in single
     * quotes an apostrophe becomes \' (and in double quotes ", $ and \ are escaped), inside a JSON
     * string quotes and backslashes are escaped, inside a quoted CSV cell a quote is doubled.
     * Anywhere else (a template's HTML) the words go in as typed.
     */
    public static function fitReplacement(string $bytes, int $at, string $path, string $replace): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (in_array($extension, ['php', 'phtml', 'inc'], true) && strpbrk($replace, "'\"\\\$") !== false) {
            $offset = 0;

            foreach (@token_get_all($bytes) as $token) {
                $text = is_array($token) ? $token[1] : $token;
                $end = $offset + strlen($text);

                if ($at >= $offset && $at < $end) {
                    if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                        $quote = ltrim($text, 'bB')[0] ?? '';

                        if ($quote === "'") {
                            return strtr($replace, ['\\' => '\\\\', "'" => "\\'"]);
                        }

                        if ($quote === '"') {
                            return addcslashes($replace, '\\"$');
                        }
                    }

                    return $replace;
                }

                $offset = $end;
            }

            return $replace;
        }

        if ($extension === 'json') {
            $encoded = json_encode($replace, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return is_string($encoded) ? substr($encoded, 1, -1) : $replace;
        }

        if ($extension === 'csv') {
            $lineStart = strrpos(substr($bytes, 0, $at), "\n");
            $before = substr($bytes, $lineStart === false ? 0 : $lineStart + 1, $at - ($lineStart === false ? 0 : $lineStart + 1));

            // An odd number of quotes before the words on their line: they sit in a quoted cell.
            return substr_count($before, '"') % 2 === 1 ? str_replace('"', '""', $replace) : $replace;
        }

        return $replace;
    }

    /**
     * A caution for a text fix whose new words are much longer than the old (twice as long and
     * at least 20 characters more), where a heading or a button can wrap or push the page down.
     * Null when the length is close enough not to matter.
     *
     * @return array{path: string, kind: string, status: string, line: null, message: string}|null
     */
    public static function lengthCaution(string $find, string $replace, string $path): ?array
    {
        $before = mb_strlen($find);
        $after = mb_strlen($replace);

        if ($after < 2 * $before || $after - $before < 20) {
            return null;
        }

        return [
            'path' => $path,
            'kind' => 'length',
            'status' => 'caution',
            'line' => null,
            'message' => 'The new words are ' . $after . ' characters, the old ones ' . $before . '. Longer words can wrap '
                . 'onto more lines or push things down: look at the preview, on a phone too, before you publish.',
        ];
    }

    /**
     * A file that holds a translation of the site's words rather than a template: WordPress's
     * languages folder (.l10n.php and .json), a Magento or Drupal i18n or translations folder.
     * Changing the words there changes them in that language only.
     */
    public static function isTranslationFile(string $relative): bool
    {
        $path = '/' . strtolower(str_replace('\\', '/', $relative));

        return str_ends_with($path, '.l10n.php')
            || preg_match('#/(languages|i18n|translations)/[^/]+$#', $path) === 1;
    }

    /**
     * Each place some words appear, in the files findText() found them in, for a person to
     * choose from: the file, which occurrence in it (n, from 1), the line, and the visible words
     * just before and after on that line (tags taken out, so a person reads the page's words).
     *
     * @param array<string, int> $hits
     * @return list<array{path: string, n: int, line: int, code: bool, tag: string, before: string, after: string}>
     */
    private function textPlaces(array $hits, string $needle): array
    {
        $places = [];
        $paths = array_keys($hits);
        sort($paths);

        foreach ($paths as $relative) {
            $full = $this->foundFiles[$relative] ?? null;
            $bytes = $full === null ? false : @file_get_contents($full);

            if (!is_string($bytes)) {
                continue;
            }

            foreach (self::offsetsOf($bytes, $needle) as $i => $at) {
                $start = strrpos(substr($bytes, 0, $at), "\n");
                $start = $start === false ? 0 : $start + 1;
                $end = strpos($bytes, "\n", $at + strlen($needle));
                $end = $end === false ? strlen($bytes) : $end;
                $words = static function (string $text): string {
                    $text = mb_scrub($text, 'UTF-8');
                    $text = (string) preg_replace('/<[^>]*>?|^[^<]*>/u', ' ', $text);
                    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                    return trim((string) preg_replace('/\s+/u', ' ', $text));
                };
                $before = $words(substr($bytes, $start, $at - $start));
                $after = $words(substr($bytes, $at + strlen($needle), $end - $at - strlen($needle)));

                // Inside an HTML tag (a link's address, a class): not words a visitor reads. Text
                // a PHP block prints (after "<?") is not counted as inside a tag.
                $lt = strrpos(substr($bytes, 0, $at), '<');
                $gt = strrpos(substr($bytes, 0, $at), '>');
                $translation = self::isTranslationFile((string) $relative);
                // In a translation file the original words are the key a translation is looked up
                // by ('Skip to content'=>'...', "Skip to content":[...]): changing the key changes
                // nothing a visitor reads, so it counts as code. The value is the words shown.
                $key = $translation && preg_match('/^["\']\s*(?:=>|:)/', substr($bytes, $at + strlen($needle), 8)) === 1;

                // A translation CSV (Magento's i18n: "Add to Cart","Add to Basket"): the first
                // cell on the line is the key, the second the words shown.
                if ($translation && str_ends_with(strtolower((string) $relative), '.csv')) {
                    $key = trim(substr($bytes, $start, $at - $start)) === '"' || $at === $start;
                }

                $places[] = [
                    'path' => (string) $relative,
                    'n' => $i + 1,
                    'line' => substr_count($bytes, "\n", 0, $at) + 1,
                    'code' => $key || ($lt !== false && ($gt === false || $lt > $gt)
                        && preg_match('#[A-Za-z/!]#', $bytes[$lt + 1] ?? '') === 1),
                    'tag' => $translation
                        ? 'translation'
                        : self::enclosingTag(substr($bytes, max(0, $at - 400), min($at, 400))),
                    'before' => mb_strlen($before) > 40 ? '…' . ltrim(mb_substr($before, -39)) : $before,
                    'after' => mb_strlen($after) > 40 ? rtrim(mb_substr($after, 0, 39)) . '…' : $after,
                ];
            }
        }

        return $places;
    }

    /**
     * The HTML element some words sit in, from the text just before them: the last start tag
     * whose element has not been closed again before the words ("title", "h1", "a"), or "".
     */
    private static function enclosingTag(string $before): string
    {
        if (preg_match_all('#<([A-Za-z][A-Za-z0-9]*)\b[^<>]*>#', $before, $tags, PREG_OFFSET_CAPTURE) === 0) {
            return '';
        }

        for ($i = count($tags[0]) - 1; $i >= 0; $i--) {
            $name = strtolower($tags[1][$i][0]);
            $after = substr($before, $tags[0][$i][1] + strlen($tags[0][$i][0]));

            if (stripos($after, '</' . $name) === false) {
                return $name;
            }
        }

        return '';
    }

    /**
     * Where some bytes appear in a text, without overlaps, the way substr_count() counts them.
     *
     * @return list<int>
     */
    private static function offsetsOf(string $bytes, string $needle): array
    {
        $offsets = [];
        $at = 0;

        while ($needle !== '' && ($found = strpos($bytes, $needle, $at)) !== false) {
            $offsets[] = $found;
            $at = $found + strlen($needle);
        }

        return $offsets;
    }

    /**
     * Words cut to at most $max characters, at the end of a whole word ("Six rooms, all with
     * their…", never "their o…"). A single word longer than a third of $max is cut where it falls.
     */
    private static function shortText(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');

        if ($space !== false && $space >= intdiv($max, 3) && !preg_match('/\s/u', mb_substr($text, $max - 1, 1))) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " \t,;:") . '…';
    }

    /**
     * The text files Webgentic may change: path relative to the application root => full path.
     * Up to 1 MB each and 20,000 files, skipping dependency, cache and upload folders.
     *
     * @param list<string> $extensions
     * @return \Generator<string, string>
     */
    private function textFiles(array $extensions): \Generator
    {
        // Resolved the way the deny-list resolves its roots (on Windows that also lowercases), so
        // the paths found below a root start with the same text as the application root.
        $appRoot = rtrim((string) DenyList::resolve($this->config->requireString('site_app_root')), '/');
        $deny = $this->denyList();
        $seen = [];
        $visited = 0;

        foreach ($deny->allowedRoots() as $root) {
            if (!is_dir($root)) {
                continue;
            }

            $directories = new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $file) use ($extensions): bool {
                    $name = $file->getFilename();

                    if ($file->isDir()) {
                        return !$file->isLink() && $name[0] !== '.' && !in_array(strtolower($name), self::TEXT_FIX_SKIP, true);
                    }

                    return $file->isFile() && !$file->isLink()
                        && in_array(strtolower($file->getExtension()), $extensions, true);
                }
            );

            foreach (new \RecursiveIteratorIterator($directories) as $file) {
                /** @var \SplFileInfo $file */
                if (++$visited > 20000) {
                    return;
                }

                $full = str_replace('\\', '/', $file->getPathname());

                if (isset($seen[$full]) || $file->getSize() > 1048576 || !$deny->mayWrite($full)->allowed) {
                    continue;
                }

                $seen[$full] = true;

                if (str_starts_with($full, $appRoot . '/')) {
                    yield substr($full, strlen($appRoot) + 1) => $full;
                }
            }
        }
    }
}
