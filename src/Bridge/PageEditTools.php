<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Change\TextLocator;

/**
 * Words edited on the page itself: find where each came from and draft the change.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait PageEditTools
{
    /** More places than this is no question a person can answer. */
    private const PAGE_EDIT_PLACES = 12;

    private const IN_CODE = 'These words are part of the site\'s code here, not text on the page, so typing cannot change them. Ask the AI instead.';

    /** Files an edit on the page is looked for in: templates and text, never scripts or data. */
    private const PAGE_EDIT_EXTENSIONS = ['php', 'phtml', 'html', 'htm', 'twig', 'tpl', 'inc', 'mustache', 'hbs', 'liquid', 'md', 'txt'];

    /**
     * Edits a person made on the page itself ("Edit on the page"), as one waiting change, without
     * Claude. Each edit is the text of one element before and after; its changed words are found
     * by the words around them in the site's template files, and, where the CMS keeps the page's
     * text itself (WordPress), in its page content. Edits found in exactly one place are made;
     * each other edit comes back with the reason, and nothing is written for it.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function changePageEdit(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $userId = (int) ($payload['user_id'] ?? 0);
        $edits = is_array($payload['edits'] ?? null) ? array_values($payload['edits']) : [];

        if ($edits === []) {
            throw new UserFacingException('There are no edits to review.');
        }

        if (count($edits) > self::PAGE_EDIT_MAX) {
            throw new UserFacingException('Review up to ' . self::PAGE_EDIT_MAX . ' edits at a time.');
        }

        $clean = static function (mixed $value): string {
            $text = is_string($value) ? $value : '';

            return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $text));
        };

        /** @var array<string, array{live: string, now: string, edits: list<int>}> $files */
        $files = [];
        /** @var array<string, array<string, mixed>> $content */
        $content = [];
        /** @var array<string, list<array<string, mixed>>> $found */
        $found = [];
        $product = [];
        $bridge = $this->contentBridge();
        $bridgeError = '';
        $results = [];
        $shown = [];

        foreach ($edits as $index => $edit) {
            $edit = is_array($edit) ? $edit : [];
            $before = $clean($edit['before'] ?? '');
            $after = $clean($edit['after'] ?? '');
            $result = ['index' => $index];

            if (mb_strlen($before) > TextLocator::MAX || mb_strlen($after) > TextLocator::MAX) {
                $results[] = $result + ['status' => 'too_long', 'message' => 'This text is too long to change on the page. Ask the AI instead.'];
                continue;
            }

            // A search description for a page that has none: there are no words to find, only a place to keep them.
            if (($edit['field'] ?? null) === 'search_description') {
                $item = $before === '' && $after !== ''
                    ? $this->placeForDescription($after, $payload['context'] ?? null, $bridge)
                    : 'Only a page with no search description can be given one here';

                if (is_string($item) || isset($content[$item['ref']])) {
                    $results[] = $result + ['status' => 'not_found', 'message' => (is_string($item) ? $item : 'This page was given two descriptions') . '.'];
                    continue;
                }

                $ref = (string) $item['ref'];
                $content[$ref] = $item + ['now' => self::oneLine($after, TextLocator::MAX), 'edits' => [$index]];
                $results[] = $result + ['status' => 'made', 'where' => 'content', 'path' => $this->contentPath($ref), 'label' => self::contentLabel($item)];
                continue;
            }

            $split = TextLocator::split($before, $after);

            if ($split === null) {
                $results[] = $result + ($after === ''
                    ? ['status' => 'empty', 'message' => 'Emptying a whole part of the page is a change to ask the AI for.']
                    : ['status' => 'unchanged', 'message' => 'Nothing was changed in this text.']);
                continue;
            }

            // 0. The product being looked at, only when the page says its name or description was edited.
            // Such an edit is made there or nowhere: the same words in a file or a page are not it.
            if (($edit['on'] ?? null) !== null) {
                $own = $this->placeInProduct($split, $before, $edit['on'], $payload['context'] ?? null, $bridge, $content, $product);

                if (!is_array($own)) {
                    $results[] = $result + ($own === null
                        ? ['status' => 'not_found', 'message' => 'Webgentic could not find these words in this product\'s name or description. Ask the AI, or change them where they are kept.']
                        : ['status' => 'many', 'message' => $own]);
                    continue;
                }

                [$item, $now] = $own;
                $ref = (string) $item['ref'];
                $content[$ref] ??= $item + ['now' => $item['value'], 'edits' => []];
                $content[$ref]['now'] = $now;
                $content[$ref]['edits'][] = $index;
                $results[] = $result + ['status' => 'made', 'where' => 'content', 'path' => $this->contentPath($ref), 'label' => self::contentLabel($content[$ref])];
                array_push($shown, ...self::shownPairs($before, $after, $split, false));
                continue;
            }

            $keyword = TextLocator::keyword($split);

            // 1. The site's own files.
            $sources = $this->pageEditSources($keyword, $files);
            $inFiles = TextLocator::candidates($split, $sources);
            $near = is_array($edit['near'] ?? null) ? $edit['near'] : null;
            $inCode = TextLocator::inCodeOnly($split, $sources);
            $put = function (string $path, int $offset, int $length) use (&$files, $sources, $split, $index): bool {
                $bytes = $files[$path]['now'] ?? $sources[$path];
                $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $new = TextLocator::encode(
                    TextLocator::text($split['new']),
                    in_array($extension, ['md', 'txt'], true) ? 'text' : 'html',
                    TextLocator::regionAt($bytes, $offset),
                    $extension
                );
                $changed = substr_replace($bytes, $new, $offset, $length);

                if (SyntaxCheck::kindOf($path) === 'php' && !TextLocator::onlyTextChanged($bytes, $changed)) {
                    return false;
                }

                $files[$path] ??= ['live' => $bytes, 'now' => $bytes, 'edits' => []];
                $files[$path]['now'] = $changed;
                $files[$path]['edits'][] = $index;

                return true;
            };

            if (count($inFiles) === 1) {
                if (!$put(...$inFiles[0])) {
                    $results[] = $result + ['status' => 'not_found', 'message' => self::IN_CODE];
                    continue;
                }

                $results[] = $result + ['status' => 'made', 'where' => 'file', 'path' => $inFiles[0][0]];
                array_push($shown, ...self::shownPairs($before, $after, $split, true));
                continue;
            }

            // Too many places to choose between, or nothing from the page about the words around them.
            if ($inFiles !== [] && ($near === null || count($inFiles) > self::PAGE_EDIT_PLACES)) {
                $results[] = $result + [
                    'status' => 'many',
                    'count' => count($inFiles),
                    'message' => 'These words are in ' . count($inFiles) . ' places in the site\'s files, even with the words around them, so Webgentic cannot tell which one this is.',
                ];
                continue;
            }

            // 2. The CMS's own page content.
            if ($inFiles === [] && ($bridge === null || $keyword === '')) {
                $results[] = $result + ['status' => 'not_found', 'message' => $inCode ? self::IN_CODE : self::notInFilesMessage($bridge !== null)];
                continue;
            }

            if ($bridge === null || $keyword === '') {
                $found[$keyword] = [];
            } elseif (!isset($found[$keyword])) {
                try {
                    $found[$keyword] = $bridge->find($keyword);
                } catch (\RuntimeException $e) {
                    $found[$keyword] = [];
                    $bridgeError = $e->getMessage();
                }
            }

            $plain = [];
            $built = [];

            foreach ($found[$keyword] as $item) {
                $value = isset($content[$item['ref']]) ? (string) $content[$item['ref']]['now'] : $item['value'];

                if ($item['builder'] !== '') {
                    $built[$item['ref']] = $value;
                } else {
                    $plain[$item['ref']] = $value;
                }
            }

            $inContent = TextLocator::candidates($split, $plain);
            $places = [];

            foreach ($inFiles as [$name, $offset, $length]) {
                $places[] = ['file', $name, $offset, $length, $sources[$name]];
            }

            foreach ($inContent as [$name, $offset, $length]) {
                $places[] = ['content', $name, $offset, $length, $plain[$name]];
            }

            $chosen = $places;
            $question = null;

            if (count($places) > 1 && $near !== null && count($places) <= self::PAGE_EDIT_PLACES) {
                $chosen = $this->choosePlaces($places, $near, $payload['context'] ?? null, is_string($edit['place'] ?? null) ? $edit['place'] : '', $found[$keyword], $question);
            }

            if ($question !== null) {
                $results[] = $result + $question;
                continue;
            }

            if (count($chosen) === 1 || ($chosen !== [] && ($edit['place'] ?? '') === 'all' && $near !== null && count($places) <= self::PAGE_EDIT_PLACES)) {
                $first = $chosen[0];

                $kept = [$files, $content];
                $onlyText = true;

                // From the end of each source to its start, so an earlier place keeps its offset.
                foreach (array_reverse($chosen) as [$kind, $name, $offset, $length]) {
                    if ($kind === 'file') {
                        $onlyText = $put($name, $offset, $length) && $onlyText;
                        continue;
                    }

                    $item = array_values(array_filter($found[$keyword], static fn (array $i): bool => $i['ref'] === $name))[0];
                    $content[$name] ??= $item + ['now' => $plain[$name], 'edits' => []];
                    $new = TextLocator::encode(TextLocator::text($split['new']), 'html', 'markup', 'wordpress');
                    $content[$name]['now'] = substr_replace((string) $content[$name]['now'], $new, $offset, $length);
                    $content[$name]['edits'][] = $index;
                }

                // All of the places or none of them.
                if (!$onlyText) {
                    [$files, $content] = $kept;
                    $results[] = $result + ['status' => 'not_found', 'message' => self::IN_CODE];
                    continue;
                }

                $results[] = $result + ($first[0] === 'file'
                    ? ['status' => 'made', 'where' => 'file', 'path' => $first[1], 'label' => count($chosen) > 1 ? count($chosen) . ' places' : $first[1]]
                    : ['status' => 'made', 'where' => 'content', 'path' => $this->contentPath($first[1]), 'label' => count($chosen) > 1 ? count($chosen) . ' places' : self::contentLabel($content[$first[1]])]);
                $onlyFiles = array_filter($chosen, static fn (array $place): bool => $place[0] !== 'file') === [];
                array_push($shown, ...self::shownPairs($before, $after, $split, $onlyFiles));
                continue;
            }

            if ($places !== []) {
                $results[] = $result + [
                    'status' => 'many',
                    'count' => count($places),
                    'message' => 'These words are in ' . count($places) . ' places in the site\'s pages, even with the words around them, so Webgentic cannot tell which one this is.',
                ];
                continue;
            }

            if ($built !== [] && TextLocator::locate($split, $built)['status'] !== 'none') {
                $results[] = $result + [
                    'status' => 'builder',
                    'message' => 'This text is on a page made with a page builder, which keeps its own copy of it. Change it in the page builder.',
                ];
                continue;
            }

            $results[] = $result + [
                'status' => 'not_found',
                'message' => $bridgeError !== '' ? 'The site\'s page content could not be searched: ' . $bridgeError
                    : ($inCode ? self::IN_CODE : self::notInFilesMessage(true)),
            ];
        }

        // One change holds every edit, so it waits until each has a place.
        if (in_array('choose', array_column($results, 'status'), true)) {
            return ['status' => 'choose', 'results' => $results];
        }

        if ($files === [] && $content === []) {
            return ['status' => 'none', 'results' => $results];
        }

        $made = count(array_filter($results, static fn (array $r): bool => $r['status'] === 'made'));
        $first = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'made'))[0];
        $firstEdit = is_array($edits[$first['index']] ?? null) ? $edits[$first['index']] : [];
        $firstSplit = TextLocator::split($clean($firstEdit['before'] ?? ''), $clean($firstEdit['after'] ?? ''));
        // Curly quotes: changeTitle() trims straight ones from the ends.
        $around = static function (array $split, string $side): string {
            $isWord = static fn (array $t): bool => preg_match('/[\p{L}\p{N}]/u', $t['t']) === 1;
            $left = [];
            $right = [];

            for ($i = count($split['prefix']) - 1; $i >= 0 && count($left) < 3; $i--) {
                array_unshift($left, $split['prefix'][$i]);

                if ($isWord($split['prefix'][$i])) {
                    break;
                }
            }

            foreach ($split['suffix'] as $token) {
                if (!$isWord($token) && $right === [] && !$token['s']) {
                    $right[] = $token;
                    continue;
                }

                if (!$isWord($token)) {
                    break;
                }

                $right[] = $token;
                break;
            }

            // A comma or full stop the change starts after is not worth showing.
            while ($left !== [] && !$isWord($left[0])) {
                array_shift($left);
            }

            $tokens = array_merge($left, $split[$side], $right);
            $tokens[0]['s'] = false;

            return TextLocator::text($tokens);
        };
        $title = $made === 1 && $firstSplit !== null
            ? self::changeTitle('Change “' . self::shortText($around($firstSplit, 'old'), 32) . '” to “' . self::shortText($around($firstSplit, 'new'), 32) . '”', '')
            : self::changeTitle($made === 1 ? 'Add a search description' : $made . ' edits made on the page', '');
        $places = array_merge(array_keys($files), array_map(fn (string $ref): string => self::contentLabel($content[$ref]), array_keys($content)));
        $plan = 'Edits made on the page, without AI: ' . $made . ' in ' . implode(', ', $places) . '.';

        $this->db->execute(
            'INSERT INTO changes (conversation_id, summary, plan, title, status, created_at, context)
             VALUES (?, \'\', ?, ?, \'proposed\', ?, ?)',
            [(int) $conversation['id'], $plan, $title, $this->clock->now(), self::pageContext($payload['context'] ?? null)]
        );
        $changeId = $this->db->lastInsertId();
        $stage = $this->stageFor($changeId);
        $stage->create();
        $this->db->execute('UPDATE changes SET stage_dir = ? WHERE id = ?', [$stage->dir(), $changeId]);

        foreach ($files as $path => $file) {
            $verdict = $stage->add($path);
            $staged = $verdict->allowed ? $stage->readStaged($path) : null;

            if ($staged === $file['live']) {
                Applier::writeAtomic($stage->stagedPath($path), $file['now']);
                continue;
            }

            // Refused by the deny-list, or the file changed while it was read: nothing is
            // written for its edits.
            foreach ($results as $i => $r) {
                if (in_array($r['index'], $file['edits'], true)) {
                    $results[$i] = ['index' => $r['index'], 'status' => 'refused', 'message' => $verdict->allowed
                        ? 'The file changed while it was being read. Try again.'
                        : 'Webgentic may not change the file these words are in.'];
                }
            }
        }

        foreach ($content as $ref => $item) {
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
                    (string) $item['now'],
                    hash('sha256', (string) $item['value']),
                    hash('sha256', (string) $item['now']),
                ]
            );
        }

        $this->db->execute(
            'UPDATE changes SET page_text = ? WHERE id = ?',
            [json_encode(array_slice($shown, 0, 100), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]', $changeId]
        );

        $made = count(array_filter($results, static fn (array $r): bool => $r['status'] === 'made'));
        $summary = 'Made ' . ($made === 1 ? 'one edit' : $made . ' edits') . ' from the page, in '
            . implode(', ', $places) . '. Made without AI.';
        $proposal = $this->finaliseProposal($changeId, $summary, $summary);

        if (($proposal['refused'] ?? null) !== null) {
            $this->db->execute('DELETE FROM change_content WHERE change_id = ?', [$changeId]);

            return ['status' => 'none', 'results' => array_map(
                static fn (array $r): array => $r['status'] === 'made'
                    ? ['index' => $r['index'], 'status' => 'refused', 'message' => (string) $proposal['refused']]
                    : $r,
                $results
            )];
        }

        $this->db->execute('UPDATE conversations SET updated_at = ? WHERE id = ?', [$this->clock->now(), (int) $conversation['id']]);
        $this->audit('user:' . $userId, 'change.page_edit', (string) $changeId, $made . ' edits: ' . implode(', ', $places), (string) ($payload['ip'] ?? ''));

        return [
            'status' => 'made',
            'change_id' => $changeId,
            'conversation_id' => (int) $conversation['id'],
            'results' => $results,
        ];
    }

    /**
     * Which of several places an edit is for: the one the page's own words around it point to, or
     * the page the person is on, or the one they chose. When it is still open, $question is what
     * to ask them. Nothing is guessed: a wrong place would look right until somebody read it.
     *
     * @param list<array{0: string, 1: string, 2: int, 3: int, 4: string}> $places Kind, name, offset, length, bytes.
     * @param array<string, mixed> $near
     * @param list<array<string, mixed>> $items The page content searched.
     * @param ?array<string, mixed> $question
     * @param-out ?array<string, mixed> $question
     * @return list<array{0: string, 1: string, 2: int, 3: int, 4: string}>
     */
    private function choosePlaces(array $places, array $near, mixed $context, string $answer, array $items, ?array &$question): array
    {
        $question = null;
        // The nearest words: the end of what comes before, the start of what comes after.
        $side = static fn (string $name): string => is_string($near[$name] ?? null) ? mb_substr($near[$name], $name === 'before' ? -600 : 0, 600) : '';
        $around = array_map(static fn (array $p): array => [substr($p[4], 0, $p[2]), substr($p[4], $p[2] + $p[3])], $places);
        $left = array_map(static fn (int|string $key): array => $places[(int) $key], TextLocator::nearest($around, $side('before'), $side('after')));

        if (count($left) === 1) {
            return $left;
        }

        // The same words in the page being looked at and in a copy of it: it is the one looked at.
        $context = is_array($context) ? $context : [];
        $post = preg_match('/\b(?:page-id|postid)-(\d+)\b/', is_string($context['body_classes'] ?? null) ? $context['body_classes'] : '', $m) === 1 ? (int) $m[1] : 0;
        $byRef = array_column($items, null, 'ref');
        $own = array_values(array_filter($left, static fn (array $p): bool => $p[0] === 'content' && $post > 0
            && (int) ($byRef[$p[1]]['id'] ?? 0) === $post && in_array($byRef[$p[1]]['type'] ?? '', ['page', 'post'], true)));

        if (count($own) === 1) {
            return $own;
        }

        if ($answer === 'all') {
            return $left;
        }

        $names = array_count_values(array_column($left, 1));
        $path = is_string($context['url'] ?? null) ? (string) parse_url($context['url'], PHP_URL_PATH) : '';
        $page = strtolower(ltrim(rawurldecode($path), '/'));
        $files = $page === '' || str_ends_with($page, '/') ? [$page . 'index.php', $page . 'index.html'] : [$page, $page . '.php', $page . '.html'];
        $asked = [];

        foreach ($left as $place) {
            [$kind, $name, $offset, , $bytes] = $place;
            $key = substr(sha1($kind . "\0" . $name . "\0" . $offset), 0, 12);

            if ($answer !== '' && hash_equals($key, $answer)) {
                return [$place];
            }

            $label = $kind === 'content' ? self::contentLabel($byRef[$name]) : $name;
            $asked[] = [
                'key' => $key,
                'label' => $label . ($names[$name] > 1 ? ', line ' . (substr_count($bytes, "\n", 0, $offset) + 1) : ''),
                'here' => $kind === 'file' && $path !== '' && in_array(strtolower($name), $files, true),
            ];
        }

        $question = [
            'status' => 'choose',
            'count' => count($asked),
            'places' => $asked,
            'message' => 'These words are in ' . count($asked) . ' places that read the same. Say which to change.',
        ];

        return [];
    }

    private static function notInFilesMessage(bool $searchedContent): string
    {
        return $searchedContent
            ? 'These words were not found in the site\'s files or its page content. Ask the AI, or change them where they are kept.'
            : 'These words are not in the files Webgentic can change. They may be content kept in the CMS: change them there, or ask the AI.';
    }

    /**
     * The files an edit on the page may be in: templates and text in the allowed folders that
     * hold the keyword, read now, or as already edited in this batch.
     *
     * @param array<string, array{live: string, now: string, edits: list<int>}> $edited
     * @return array<string, string> Path relative to the application root => bytes.
     */
    private function pageEditSources(string $keyword, array $edited): array
    {
        $sources = [];
        $total = 0;

        foreach ($this->textFiles(self::PAGE_EDIT_EXTENSIONS) as $relative => $full) {
            if (isset($edited[$relative])) {
                $sources[$relative] = $edited[$relative]['now'];
                continue;
            }

            $bytes = @file_get_contents($full);

            if (!is_string($bytes) || ($keyword !== '' && !str_contains($bytes, $keyword))) {
                continue;
            }

            $total += strlen($bytes);

            if ($total > 64 * 1048576) {
                break;
            }

            $sources[$relative] = $bytes;
        }

        // A disk hands its files over in an order of its own, which differs from one server to the next. Places
        // are found, counted and asked about in the order of their names.
        ksort($sources, SORT_STRING);

        return $sources;
    }

    /**
     * What the page shows before and after an edit, for the preview to swap in the browser: the
     * whole text when it is short, and the changed words with a few words either side.
     *
     * `$inFiles`: every place this edit was made is a file of the site. Its pairs then say so
     * (`where: file`), and the preview may leave one out when the changed file pairs the same
     * words itself and names their element. An edit kept in the CMS has no such file pair.
     *
     * @param array{prefix: list<array{t: string, s: bool}>, old: list<array{t: string, s: bool}>, new: list<array{t: string, s: bool}>, suffix: list<array{t: string, s: bool}>} $split
     * @return list<array<string, string>>
     */
    private static function shownPairs(string $before, string $after, array $split, bool $inFiles = false): array
    {
        $squash = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', $text));
        $where = $inFiles ? ['where' => 'file'] : [];
        $pairs = [];

        if (mb_strlen($before) <= 400 && mb_strlen($after) <= 400) {
            $pairs[] = ['before' => $squash($before), 'after' => $squash($after)] + $where;
        }

        $left = array_slice($split['prefix'], -4);
        $right = array_slice($split['suffix'], 0, 4);
        $join = static function (array $left, array $mid, array $right): string {
            $tokens = array_merge($left, $mid, $right);

            if ($tokens !== []) {
                $tokens[0]['s'] = false;
            }

            return TextLocator::text($tokens);
        };
        // The shorter pair of an edit made in a file also says which whole text it is a part of:
        // where the file's own pair stands for that whole text, the shorter one leaves with it.
        $whole = $inFiles && $pairs !== [] ? ['whole_before' => $pairs[0]['before'], 'whole_after' => $pairs[0]['after']] : [];
        $pairs[] = ['before' => $join($left, $split['old'], $right), 'after' => $join($left, $split['new'], $right)] + $where + $whole;

        return $pairs;
    }
}
