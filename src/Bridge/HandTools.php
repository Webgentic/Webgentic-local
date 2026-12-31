<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Attach\FilePolicy;
use Webgentic\Local\Change\Applier;

/**
 * Changes a person makes without the AI, by pointing at something on the page:
 *
 *  - where a link goes,
 *  - a picture (a new one, its description, or both).
 *
 * Each becomes a change waiting for review, with the same allow-list, checks, Publish and Undo
 * as any other. Nothing here writes to the site. When the place cannot be found for certain the
 * answer says so (status "many" with the places, or "not_found" with the reason) and no change
 * is made, so the person can choose or ask the AI.
 *
 * Part of Handler; it uses the handler's database, clock, allow-list and staging methods.
 *
 * @phpstan-import-type Record from \Webgentic\Local\Attach\UploadStore
 */
trait HandTools
{
    /** The most places one link or picture is changed in at once. */
    public const HAND_PLACES_MAX = 30;

    /** Files with markup a visitor sees. */
    private const MARKUP = ['php', 'phtml', 'html', 'htm', 'twig', 'tpl', 'inc', 'mustache', 'hbs', 'liquid'];

    // ------------------------------------------------------------------ a link --

    /**
     * Change where a link goes.
     *
     * @param array<string, mixed> $payload conversation_id, href (as the page has it), words (the
     *        link's own), to (the new address), place (null, 'all' or {path, n}), context
     * @return array<string, mixed>
     */
    private function changeLink(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $old = self::oneLine($payload['href'] ?? null, 2000);
        $words = self::oneLine($payload['words'] ?? null, 300);
        $to = self::address($payload['to'] ?? null);

        if ($old === '') {
            throw new UserFacingException('Point at a link on the page first.');
        }

        if ($to === html_entity_decode($old, ENT_QUOTES | ENT_HTML5, 'UTF-8')) {
            throw new UserFacingException('The link goes there already, so there is nothing to change.');
        }

        $forms = $this->addressForms($old);
        [$hits, $sure] = $this->linkHits($forms, $words);
        $picked = self::pickHits($hits, $payload['place'] ?? null);

        if ($sure && count($picked) > 1 && ($payload['place'] ?? null) !== 'all') {
            return ['status' => 'many', 'count' => count($picked), 'places' => self::placesOf($picked)];
        }

        $encoded = self::markupAddress($to);
        $label = $words !== '' ? '“' . self::shortText($words, 30) . '”' : 'A link';
        $title = self::changeTitle('Link ' . ($words !== '' ? $label . ' ' : '') . 'to ' . self::shortText($to, 36), '');
        $what = ($words !== '' ? 'The link ' . $label : 'A link') . ' goes to ' . $to . ' instead of ' . $old;

        if ($picked !== [] && ($sure || ($payload['place'] ?? null) !== null)) {
            return $this->proposeByHand(
                $conversation,
                $payload,
                self::replaceHits($picked, static fn (array $hit): string => $encoded),
                [],
                null,
                $title,
                $what,
                'change.link'
            );
        }

        // The pages the CMS keeps (WordPress): only when the link is in exactly one place there.
        $content = $this->linkInContent($forms, $words, $encoded);

        if ($content !== null && $content !== []) {
            return $this->proposeByHand($conversation, $payload, [], $content, null, $title, $what, 'change.link');
        }

        // Links to that address, but none with the words pointed at: the person says if it is one.
        if ($picked !== []) {
            return ['status' => 'many', 'count' => count($picked), 'places' => self::placesOf($picked)];
        }

        return [
            'status' => 'not_found',
            'message' => $content === []
                ? 'This link is in more than one of the site\'s pages, or on one made with a page builder, so Webgentic cannot tell which to change.'
                : 'This link is not written in the files Webgentic can change. It may come from a menu or a setting in the CMS.',
        ];
    }

    /**
     * Where links to an address are written in the site's own markup, and whether they are surely
     * the one pointed at. When some hold the same words, only those count; a link with no words
     * of its own (a picture, or words the template works out) may be it; any other is a guess.
     *
     * @param list<string> $forms
     * @return array{0: list<array{path: string, bytes: string, offset: int, length: int, line: int, words: string}>, 1: bool}
     */
    private function linkHits(array $forms, string $words): array
    {
        $hits = [];

        foreach ($this->markupWith($forms) as $path => $bytes) {
            foreach (self::linksTo($bytes, $forms, (string) $path) as $link) {
                $hits[] = [
                    'path' => $path,
                    'bytes' => $bytes,
                    'offset' => $link['offset'],
                    'length' => $link['length'],
                    'line' => substr_count($bytes, "\n", 0, $link['offset']) + 1,
                    'words' => $link['words'],
                ];
            }
        }

        if ($words === '') {
            return [$hits, true];
        }

        foreach ([mb_strtolower($words), ''] as $wanted) {
            $same = array_values(array_filter($hits, static fn (array $hit): bool => mb_strtolower($hit['words']) === $wanted));

            if ($same !== []) {
                return [$same, true];
            }
        }

        return [$hits, $hits === []];
    }

    /**
     * The same link in the CMS's own pages, as a new value for the one item that holds it. Null
     * when none does (or this site has no content bridge); an empty list when more than one does.
     *
     * @param list<string> $forms
     * @return array<string, array<string, mixed>>|null
     */
    private function linkInContent(array $forms, string $words, string $encoded): ?array
    {
        $bridge = $this->contentBridge();

        if ($bridge === null) {
            return null;
        }

        $search = '';

        foreach ([$words, implode(' ', $forms)] as $text) {
            if (preg_match_all('/[\p{L}\p{N}]{3,}/u', $text, $m) > 0) {
                usort($m[0], static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
                $search = $m[0][0];
                break;
            }
        }

        if ($search === '') {
            return null;
        }

        try {
            $items = $bridge->find($search);
        } catch (\RuntimeException) {
            return null;
        }

        $found = [];
        $built = false;

        foreach ($items as $item) {
            $value = (string) $item['value'];

            foreach (self::linksTo($value, $forms) as $link) {
                if ((string) $item['builder'] !== '') {
                    $built = true;
                    continue;
                }

                if ($words !== '' && mb_strtolower($link['words']) !== mb_strtolower($words)) {
                    continue;
                }

                $found[] = [$item, $link['offset'], $link['length']];
            }
        }

        if ($found === []) {
            return $built ? [] : null;
        }

        if (count($found) > 1) {
            return [];
        }

        [$item, $at, $length] = $found[0];

        return [(string) $item['ref'] => ['now' => substr_replace((string) $item['value'], $encoded, $at, $length)] + $item];
    }

    // --------------------------------------------------------------- a picture --

    /**
     * Replace a picture, change its description, or both.
     *
     * The new picture is an upload that was already checked (its bytes say it is a picture). It
     * goes beside the old one under a new name, so a browser that kept the old one shows the new
     * one at once, and Undo brings the old one back.
     *
     * @param array<string, mixed> $payload conversation_id, src (as the page has it), upload_id
     *        ('' to keep the picture), alt (null to keep it), place, context
     * @return array<string, mixed>
     */
    private function changePicture(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $userId = (int) ($payload['user_id'] ?? 0);
        $src = self::oneLine($payload['src'] ?? null, 2000);
        $uploadId = (string) ($payload['upload_id'] ?? '');
        $alt = is_string($payload['alt'] ?? null) ? self::oneLine($payload['alt'], 300) : null;
        $old = rawurldecode(basename((string) parse_url($src, PHP_URL_PATH)));

        if ($old === '' || preg_match('/\.(jpe?g|png|gif|webp|avif|svg)$/i', $old) !== 1) {
            throw new UserFacingException('Point at a picture on the page first.');
        }

        if ($uploadId === '' && $alt === null && (int) ($payload['media_id'] ?? 0) < 1) {
            throw new UserFacingException('Choose a new picture, or write its description.');
        }

        $upload = $uploadId === '' ? null : $this->uploadedPicture($userId, $uploadId);
        $hits = $this->pictureHits($old, $src);

        // Not in a template: in the CMS's own pages, where its picture is in the media library.
        if ($hits === [] && ($result = $this->changeContentPicture($payload, $conversation, $old, $upload, $alt)) !== null) {
            if ($upload !== null && $result['status'] === 'made') {
                $this->uploads()->discard($userId, $uploadId);
            }

            return $result;
        }

        if ((int) ($payload['media_id'] ?? 0) > 0) {
            return ['status' => 'not_found', 'message' => 'This picture is not in the words of a page or post, so one from the media library cannot take its place here. Choose a file instead.'];
        }

        $picked = self::pickHits($hits, $payload['place'] ?? null);

        if (count($picked) > 1 && ($payload['place'] ?? null) !== 'all') {
            return ['status' => 'many', 'count' => count($picked), 'places' => self::placesOf($picked)];
        }

        $sizes = array_filter($picked, static fn (array $hit): bool => $hit['sizes']);

        if ($picked === [] || ($upload !== null && $sizes !== [])) {
            return [
                'status' => 'not_found',
                'message' => $sizes !== []
                    ? 'The site makes this picture in several sizes by itself, so it cannot be replaced here.'
                    : 'This picture is not written in the files Webgentic can change. It may be kept in the CMS, in its media library.',
            ];
        }

        $place = null;
        $newName = null;

        if ($upload !== null) {
            $folder = $this->pictureFolder($src, $picked);
            $newName = self::pictureName($upload['name'], $upload['ext'], $upload['sha']);
            $path = ($folder === null || $folder === '' ? '' : $folder . '/') . $newName;

            if ($folder === null || !$this->denyList()->mayWrite($this->appRootPath() . '/' . $path)->allowed) {
                return [
                    'status' => 'not_found',
                    'message' => 'The folder this picture is in is not one Webgentic may add files to.',
                ];
            }

            $place = ['path' => $path, 'source' => $upload['file']];
        }

        $size = $upload !== null ? @getimagesize($upload['file']) : false;
        $size = is_array($size) ? [(int) $size[0], (int) $size[1]] : null;
        $files = self::replaceHits(
            $picked,
            static fn (array $hit): string => self::pictureTag($hit, $newName, $alt, $size)
        );
        $result = $this->proposeByHand(
            $conversation,
            $payload,
            $files,
            [],
            $place,
            self::changeTitle(($upload !== null ? 'New picture for ' : 'Describe the picture ') . $old, ''),
            ($upload !== null ? 'The picture ' . $old . ' becomes ' . $newName : 'A description for the picture ' . $old)
                . ($upload !== null && $alt !== null && $alt !== '' ? ', with a description' : ''),
            'change.picture'
        );

        if ($upload !== null) {
            $this->uploads()->discard($userId, $uploadId);
        }

        return $result;
    }

    /**
     * One finished upload that is a picture.
     *
     * @return array{file: string, name: string, ext: string, sha: string}
     */
    private function uploadedPicture(int $userId, string $uploadId): array
    {
        $record = $this->finishedUploads($userId, [$uploadId])[0] ?? null;
        $result = $record['results'][0] ?? null;

        if ($record === null || $result === null || count($record['results']) !== 1 || $result['kind'] !== FilePolicy::KIND_IMAGE) {
            throw new UserFacingException('Choose a picture: a JPEG, PNG, WebP or GIF file.');
        }

        $file = $this->uploads()->ownerDir($userId) . '/' . basename((string) $result['file']);

        return [
            'file' => $file,
            'name' => (string) $record['name'],
            'ext' => (string) $result['ext'],
            'sha' => (string) @hash_file('sha256', $file),
        ];
    }

    /**
     * Where a picture's file name is written inside an <img> in the site's own markup.
     *
     * @return list<array{path: string, bytes: string, offset: int, length: int, line: int, words: string, tag: string, name: string, sizes: bool}>
     */
    private function pictureHits(string $name, string $src): array
    {
        $hits = [];
        $forms = array_values(array_unique([$name, rawurlencode($name), str_replace(' ', '%20', $name)]));

        foreach ($this->markupWith($forms) as $path => $bytes) {
            $picture = 0;

            foreach (PlainMarkup::tags($bytes, (string) $path) as $tag) {
                if ($tag['name'] === 'picture') {
                    $close = stripos($bytes, '</picture', $tag['offset']);
                    $picture = $close === false ? strlen($bytes) : $close;
                }

                $written = $tag['attributes']['src'] ?? null;

                // Template code in the tag may print the description or the sizes itself.
                if ($tag['name'] !== 'img' || $tag['mixed'] || $written === null || $written['quote'] === '') {
                    continue;
                }

                // The whole file name, and all that comes after it, written out.
                $value = substr($bytes, $written['from'], $written['to'] - $written['from']);
                $query = (int) strpos($value . '?', '?', (int) strrpos($value, '>'));
                $file = (string) preg_replace('#^.*[/>}]#s', '', substr($value, 0, $query));
                $start = $query - strlen($file);

                if (
                    !in_array($file, $forms, true)
                    || !PlainMarkup::isPlain($bytes, $written['from'] + $start, strlen($value) - $start, (string) $path)
                    || !$this->sameFolder((string) $path, substr($value, 0, $start), $src)
                ) {
                    continue;
                }

                $srcset = $tag['attributes']['srcset'] ?? null;
                $alt = $tag['attributes']['alt'] ?? null;
                $words = $alt === null ? '' : substr($bytes, $alt['from'], $alt['to'] - $alt['from']);
                $hits[] = [
                    'path' => $path,
                    'bytes' => $bytes,
                    'offset' => $tag['offset'],
                    'length' => $tag['length'],
                    'line' => substr_count($bytes, "\n", 0, $tag['offset']) + 1,
                    'words' => str_contains($words, '<') ? '' : html_entity_decode($words, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'attributes' => $tag['attributes'],
                    'name' => [$written['from'] + $start, strlen($value) - $start],
                    // In a <picture>, or with sizes the template works out: not a plain picture.
                    'sizes' => $tag['offset'] < $picture
                        || ($srcset !== null && !PlainMarkup::isPlain($bytes, $srcset['from'], $srcset['to'] - $srcset['from'], (string) $path)),
                ];
            }
        }

        return $hits;
    }

    /**
     * Whether the folder written before a picture's name fits the address on the page: two
     * pictures in two folders may share a name. What a template prints before it is not read.
     */
    private function sameFolder(string $file, string $written, string $src): bool
    {
        $site = strtolower((string) parse_url((string) $this->config->get('site_url', ''), PHP_URL_HOST));
        $path = rawurldecode((string) parse_url($src, PHP_URL_PATH));
        $whole = $path !== '' && $path[0] === '/';
        $dir = '/' . ltrim((string) preg_replace('#^(?:\.{1,2}/)+#', '', substr($path, 0, (int) strrpos('/' . $path, '/'))), '/');
        $fixed = (string) preg_replace('#^.*[>}]#s', '', $written);

        // The template prints the start of it: its own theme's folder, so not another theme's or plugin's.
        if ($fixed !== $written) {
            $extension = '#/((?:themes|plugins|modules)/(?:custom/|contrib/)?[^/]+)/#';

            return str_ends_with($dir, '/' . ltrim($fixed, '/'))
                && (preg_match($extension, $dir, $a) !== 1 || preg_match($extension, '/' . $file, $b) !== 1 || $a[1] === $b[1]);
        }

        $host = preg_match('#^(?:https?:)?//([^/]+)#i', $written, $m) === 1 ? strtolower($m[1]) : $site;
        $theirs = strtolower((string) parse_url($src, PHP_URL_HOST));

        if ($host !== ($theirs === '' ? $site : $theirs)) {
            return false;
        }

        $written = rawurldecode((string) preg_replace('#^(?:https?:)?//[^/]+#i', '', $written));

        if ($whole && str_starts_with($written, '/')) {
            return $written === $dir;
        }

        $written = '/' . ltrim((string) preg_replace('#^(?:\.{1,2}/)+#', '', $written), '/');

        return str_ends_with($dir, $written) || (!$whole && str_ends_with($written, $dir));
    }

    /**
     * The folder the picture is in, relative to the application root, or null when that cannot
     * be told: the address the page uses, under the site's document root.
     *
     * @param list<array<string, mixed>> $hits
     */
    private function pictureFolder(string $src, array $hits): ?string
    {
        $root = @realpath($this->appRootPath());
        $host = (string) parse_url($src, PHP_URL_HOST);
        $site = (string) parse_url((string) $this->config->get('site_url', ''), PHP_URL_HOST);
        $path = rawurldecode((string) parse_url($src, PHP_URL_PATH));

        if ($root === false || $path === '' || ($host !== '' && strcasecmp($host, $site) !== 0)) {
            return null;
        }

        $root = str_replace('\\', '/', $root);
        $candidates = [];

        if ($path[0] === '/') {
            $candidates[] = rtrim($this->config->requireString('site_doc_root'), '/\\') . $path;
        } else {
            // A relative address: beside the file that names it, or in the document root.
            foreach ($hits as $hit) {
                $candidates[] = $this->appRootPath() . '/' . dirname((string) $hit['path']) . '/' . $path;
            }

            $candidates[] = rtrim($this->config->requireString('site_doc_root'), '/\\') . '/' . $path;
        }

        foreach ($candidates as $candidate) {
            $real = @realpath($candidate);

            if ($real === false || !is_file($real)) {
                continue;
            }

            $real = str_replace('\\', '/', $real);

            if (str_starts_with($real, $root . '/')) {
                $folder = dirname(substr($real, strlen($root) + 1));

                return $folder === '.' ? '' : $folder;
            }
        }

        return null;
    }

    /** A file name for the new picture: the person's own in safe letters, then part of its hash. */
    private static function pictureName(string $name, string $ext, string $sha): string
    {
        $base = (string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $name);
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($base)), '-');

        return trim(substr($base, 0, 60) . '-' . substr($sha, 0, 8), '-') . '.' . $ext;
    }

    /**
     * An <img> tag with a new file name, a new description, or both. Sizes written for the old
     * picture go (its srcset), and a written height follows the new picture's shape.
     *
     * @param array<string, mixed> $hit from pictureHits()
     * @param array{0: int, 1: int}|null $size
     */
    private static function pictureTag(array $hit, ?string $newName, ?string $alt, ?array $size): string
    {
        $bytes = $hit['bytes'];
        $has = $hit['attributes'];
        $edits = [];

        if ($newName !== null) {
            $edits[] = [$hit['name'][0], $hit['name'][1], $newName];

            foreach (['srcset', 'sizes'] as $name) {
                if (isset($has[$name])) {
                    $start = strlen(rtrim(substr($bytes, 0, $has[$name]['at'])));
                    $edits[] = [$start, $has[$name]['end'] - $start, ''];
                }
            }

            $value = static fn (string $name): string => isset($has[$name])
                ? substr($bytes, $has[$name]['from'], $has[$name]['to'] - $has[$name]['from'])
                : '';

            if ($size !== null && $size[0] > 0 && ctype_digit($value('width')) && ctype_digit($value('height'))) {
                $height = max(1, (int) round((int) $value('width') * $size[1] / $size[0]));
                $edits[] = [$has['height']['from'], strlen($value('height')), (string) $height];
            }
        }

        if ($alt !== null) {
            // In the quotes the tag already uses, which are the ones that fit where it is.
            $attribute = 'alt=' . $has['src']['quote'] . self::markupWords($alt) . $has['src']['quote'];
            $edits[] = isset($has['alt'])
                ? [$has['alt']['at'], $has['alt']['end'] - $has['alt']['at'], $attribute]
                : [$hit['offset'] + strlen('<img'), 0, ' ' . $attribute];
        }

        // From the end backwards, so each place is still where it was.
        usort($edits, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

        foreach ($edits as [$at, $length, $new]) {
            $bytes = substr_replace($bytes, $new, $at, $length);
        }

        return substr($bytes, $hit['offset'], $hit['length'] + strlen($bytes) - strlen($hit['bytes']));
    }

    // ------------------------------------------------------------------- shared --

    /**
     * A waiting change from new contents for some files, or for some of the CMS's pages, and at
     * most one uploaded picture.
     *
     * @param array<string, mixed> $conversation
     * @param array<string, mixed> $payload
     * @param array<string, array{live: string, now: string}> $files
     * @param array<string, array<string, mixed>> $content ref => item with "now"
     * @param array{path: string, source: string}|null $picture
     * @param list<array<string, mixed>>|null $items what it does in plain words, for the review
     * @return array<string, mixed>
     */
    private function proposeByHand(
        array $conversation,
        array $payload,
        array $files,
        array $content,
        ?array $picture,
        string $title,
        string $what,
        string $verb,
        ?array $items = null
    ): array {
        $places = array_merge(
            array_keys($files),
            array_map(static fn (array $item): string => self::contentLabel($item), array_values($content))
        );
        $plan = 'Edits made on the page, without AI: ' . $what . ', in ' . implode(', ', array_slice($places, 0, 5))
            . (count($places) > 5 ? ' and ' . (count($places) - 5) . ' more' : '') . '.';
        $this->db->execute(
            'INSERT INTO changes (conversation_id, summary, plan, title, status, created_at, context)
             VALUES (?, \'\', ?, ?, \'proposed\', ?, ?)',
            [(int) $conversation['id'], $plan, $title, $this->clock->now(), self::pageContext($payload['context'] ?? null)]
        );
        $changeId = $this->db->lastInsertId();
        $stage = $this->stageFor($changeId);
        $stage->create();
        $this->db->execute('UPDATE changes SET stage_dir = ? WHERE id = ?', [$stage->dir(), $changeId]);

        $refused = null;

        foreach ($files as $path => $file) {
            $verdict = $stage->add((string) $path);

            if (!$verdict->allowed) {
                $refused = 'Webgentic may not change ' . $path . '.';
                break;
            }

            if ($stage->readStaged((string) $path) !== $file['live']) {
                $refused = 'A file changed while it was being read. Try again.';
                break;
            }

            Applier::writeAtomic($stage->stagedPath((string) $path), $file['now']);
        }

        if ($refused === null && $picture !== null && !($verdict = $stage->place($picture['path'], $picture['source']))->allowed) {
            $refused = 'The picture could not be added: ' . $verdict->reason;
        }

        if ($refused === null) {
            foreach ($content as $ref => $item) {
                $this->insertContent($changeId, (string) $ref, $item);
            }

            $summary = $what . '. Made without AI.';
            $proposal = $this->finaliseProposal($changeId, $summary, $summary);
            $refused = ($proposal['refused'] ?? null) === null ? null : (string) $proposal['refused'];
        }

        if ($refused !== null) {
            $stage->destroy();
            $this->db->execute('DELETE FROM change_content WHERE change_id = ?', [$changeId]);
            $this->db->execute('DELETE FROM changes WHERE id = ?', [$changeId]);

            throw new UserFacingException($refused);
        }

        // The review shows this sentence first and folds the code away.
        $this->db->execute('UPDATE changes SET items = ? WHERE id = ?', [
            json_encode($items ?? [['text' => $what . '.', 'code' => false]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null,
            $changeId,
        ]);
        $this->db->execute('UPDATE conversations SET updated_at = ? WHERE id = ?', [$this->clock->now(), (int) $conversation['id']]);
        $this->audit(
            'user:' . (int) ($payload['user_id'] ?? 0),
            $verb,
            (string) $changeId,
            implode(', ', array_slice($places, 0, 8)),
            (string) ($payload['ip'] ?? '')
        );

        return [
            'status' => 'made',
            'change_id' => $changeId,
            'conversation_id' => (int) $conversation['id'],
            'title' => $title,
            'places' => $places,
        ];
    }

    /**
     * The site's markup files that hold any of these words.
     *
     * @param list<string> $forms
     * @return array<string, string> path => bytes
     */
    private function markupWith(array $forms): array
    {
        $found = [];
        $total = 0;

        foreach ($this->textFiles(self::MARKUP) as $path => $full) {
            $bytes = @file_get_contents($full);

            if (!is_string($bytes)) {
                continue;
            }

            foreach ($forms as $form) {
                if ($form !== '' && str_contains($bytes, $form)) {
                    $found[$path] = $bytes;
                    $total += strlen($bytes);
                    break;
                }
            }

            if ($total > 32 * 1048576) {
                break;
            }
        }

        return $found;
    }

    /**
     * How an address on the page may be written in a file: as it is, with & as an entity, and,
     * on the site's own host, without the host.
     *
     * @return list<string>
     */
    private function addressForms(string $address): array
    {
        $forms = [$address];
        $host = (string) parse_url($address, PHP_URL_HOST);
        $site = (string) parse_url((string) $this->config->get('site_url', ''), PHP_URL_HOST);

        if ($host !== '' && strcasecmp($host, $site) === 0) {
            $forms[] = (string) preg_replace('#^https?://[^/]+#i', '', $address);
        }

        $out = [];

        foreach ($forms as $form) {
            $out[] = $form;
            $out[] = str_replace('&', '&amp;', str_replace('&amp;', '&', $form));
            $out[] = self::markupAddress(str_replace('&amp;', '&', $form));
        }

        return array_values(array_unique(array_filter($out, static fn (string $f): bool => $f !== '')));
    }

    /**
     * The links to an address that are the file's own markup: where the address is, and the
     * words of the link.
     *
     * @param list<string> $forms
     * @return list<array{offset: int, length: int, words: string}>
     */
    private static function linksTo(string $bytes, array $forms, string $path = ''): array
    {
        $found = [];

        foreach (PlainMarkup::tags($bytes, $path) as $tag) {
            $href = $tag['attributes']['href'] ?? null;

            if (!in_array($tag['name'], ['a', 'area'], true) || $href === null || $href['quote'] === '') {
                continue;
            }

            $address = substr($bytes, $href['from'], $href['to'] - $href['from']);

            if (in_array($address, $forms, true) && PlainMarkup::isPlain($bytes, $href['from'], strlen($address), $path)) {
                $found[] = [
                    'offset' => $href['from'],
                    'length' => strlen($address),
                    'words' => self::linkWords($bytes, $tag['offset'] + $tag['length']),
                ];
            }
        }

        return $found;
    }

    /** The words of a link, from where its opening tag ends. */
    private static function linkWords(string $bytes, int $start): string
    {
        $end = stripos($bytes, '</a', $start);

        if ($end === false || $end - $start > 4000) {
            return '';
        }

        $inside = (string) preg_replace('/<\?.*?\?>|\{\{.*?\}\}|\{%.*?%\}/s', ' ', substr($bytes, $start, $end - $start));

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(mb_scrub($inside, 'UTF-8')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * The hits a person chose: all of them, or the one they picked by file and number.
     *
     * @param list<array<string, mixed>> $hits
     * @return list<array<string, mixed>>
     */
    private static function pickHits(array $hits, mixed $place): array
    {
        if (count($hits) > self::HAND_PLACES_MAX) {
            throw new UserFacingException('That is in more than ' . self::HAND_PLACES_MAX . ' places, too many to change at once without the AI.');
        }

        if (is_array($place)) {
            $hit = $hits[(int) ($place['n'] ?? 0) - 1] ?? null;

            if ($hit === null || $hit['path'] !== ($place['path'] ?? null)) {
                throw new UserFacingException('That place has changed since. Try again.');
            }

            return [$hit];
        }

        return $hits;
    }

    /**
     * @param list<array<string, mixed>> $hits
     * @return list<array{n: int, path: string, line: int, words: string}>
     */
    private static function placesOf(array $hits): array
    {
        $out = [];

        foreach ($hits as $i => $hit) {
            $out[] = [
                'n' => $i + 1,
                'path' => (string) $hit['path'],
                'line' => (int) $hit['line'],
                'words' => self::shortText((string) $hit['words'], 60),
            ];
        }

        return $out;
    }

    /**
     * Each file with its hits replaced, last first so the earlier offsets stay right.
     *
     * @param list<array<string, mixed>> $hits
     * @param callable(array<string, mixed>): string $new
     * @return array<string, array{live: string, now: string}>
     */
    private static function replaceHits(array $hits, callable $new): array
    {
        usort($hits, static fn (array $a, array $b): int => [$a['path'], $b['offset']] <=> [$b['path'], $a['offset']]);
        $files = [];

        foreach ($hits as $hit) {
            $path = (string) $hit['path'];
            $files[$path] ??= ['live' => (string) $hit['bytes'], 'now' => (string) $hit['bytes']];
            $files[$path]['now'] = substr_replace($files[$path]['now'], $new($hit), (int) $hit['offset'], (int) $hit['length']);
        }

        return $files;
    }

    private static function oneLine(mixed $value, int $max): string
    {
        $text = is_string($value) ? mb_scrub($value, 'UTF-8') : '';

        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text)), 0, $max);
    }

    /**
     * Words as markup that no template language reads as code: < & and quotes as entities, and
     * the characters PHP strings, Twig, Liquid, Handlebars, Blade and printf() start code with.
     */
    private static function markupWords(string $words): string
    {
        return strtr(
            htmlspecialchars($words, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ['{' => '&#123;', '}' => '&#125;', '@' => '&#64;', '$' => '&#36;', '\\' => '&#92;', '%' => '&#37;', '`' => '&#96;', '[' => '&#91;', ']' => '&#93;']
        );
    }

    /** An address as an attribute's value, with what starts a shortcode or a Blade directive as entities. */
    private static function markupAddress(string $address): string
    {
        return (string) preg_replace(
            '/(?<![\w])@/',
            '&#64;',
            strtr(htmlspecialchars($address, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ['[' => '&#91;', ']' => '&#93;'])
        );
    }

    /**
     * An address a link may go to: this site, another site, an email or a phone number. A web
     * address typed without https:// gets it, an email address mailto:, a phone number tel:.
     */
    private static function address(mixed $value): string
    {
        $to = is_string($value) ? trim($value) : '';

        if ($to === '') {
            throw new UserFacingException('Say where the link should go.');
        }

        if (preg_match('/^[^\s@\/:?#]+@[^\s@\/:?#]+\.[a-z]{2,}$/iD', $to) === 1) {
            $to = 'mailto:' . $to;
        } elseif (preg_match('/^\+?[0-9][0-9 ()-]{6,18}$/D', $to) === 1) {
            $to = 'tel:' . preg_replace('/[^0-9+]/', '', $to);
        } elseif (
            preg_match('/^((?:[a-z0-9-]+\.)+[a-z]{2,})(?:[\/?#].*)?$/i', $to, $m) === 1
            && preg_match('/\.(?:php|html?|aspx?|jsp|pdf|jpe?g|png|docx?|xlsx?|zip)$/i', $m[1]) !== 1
        ) {
            $to = 'https://' . $to;
        }

        if (strlen($to) > 1000 || preg_match('/[\x00-\x20\x7F"\'<>`\\\\{}$^|]/', $to) === 1) {
            throw new UserFacingException('That address has a space or a character an address cannot have.');
        }

        if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $to, $m) === 1 && !in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel'], true)) {
            throw new UserFacingException('A link can go to a page, a web address, an email address or a phone number.');
        }

        if (preg_match('#^(?:https?://[^/?\#:][^/?\#]*|mailto:[^@]+@[^@]+|tel:\+?[0-9]+$|/(?!/)|\#|\?|[a-z0-9._~%-]+(?:[/?\#]|$))#iu', $to) !== 1) {
            throw new UserFacingException('That does not look like an address. Use one like /contact or https://example.com.');
        }

        return $to;
    }
}
