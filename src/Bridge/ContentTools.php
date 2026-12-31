<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\UnsafeStageException;
use Webgentic\Local\Cms\ContentBridge;
use Webgentic\Local\Cms\ContentConflict;
use Webgentic\Local\Cms\ContentUnsure;

/**
 * The CMS's own content in a change: reading, comparing, publishing and putting it back.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait ContentTools
{
    /** The content bridge, when this site has one and it is turned on. */
    private function contentBridge(): ?ContentBridge
    {
        $endpoint = ContentBridge::endpointFor(
            (string) $this->config->get('content.endpoint', ''),
            $this->adapter->id(),
            (string) $this->config->get('site_url', '')
        );
        $secret = (string) $this->config->get('auth.cms_shared_secret', '');

        if ($endpoint === null || strlen($secret) < 32) {
            return null;
        }

        return $this->contentTransport === null
            ? new ContentBridge($endpoint, $secret)
            : new ContentBridge($endpoint, $secret, $this->contentTransport);
    }

    /** How a change lists a piece of page content beside its files: wordpress:page/12/content. */
    private function contentPath(string $ref): string
    {
        return $this->adapter->id() . ':' . $ref;
    }

    public static function isContentPath(string $path): bool
    {
        return preg_match('#^[a-z0-9]{1,20}:[a-z_]{1,30}/[0-9]{1,19}/(content|title|status|search_title|search_description|category|picture|excerpt|alt)$#D', $path) === 1;
    }

    /** @param array<string, mixed> $item */
    private static function contentLabel(array $item): string
    {
        $kinds = [
            'page' => 'page', 'post' => 'post', 'wp_block' => 'reusable block', 'wp_template' => 'template',
            'wp_template_part' => 'template part', 'wp_navigation' => 'menu', 'product' => 'product', 'attachment' => 'picture',
        ];
        $kind = $kinds[(string) ($item['type'] ?? '')] ?? (string) ($item['type'] ?? 'item');
        $title = trim((string) ($item['title'] ?? ''));

        return ($title !== '' ? '“' . self::shortText($title, 40) . '”' : 'Untitled') . ' ' . $kind
            . (['title' => $kind === 'product' ? ' name' : ' title', 'status' => ', new', 'search_title' => '’s search title', 'search_description' => '’s search description',
                'category' => ' category', 'picture' => ' picture', 'excerpt' => '’s short description', 'alt' => '’s description'][(string) ($item['field'] ?? '')] ?? '');
    }

    /**
     * Page content a waiting or published change holds, as diffs listed beside its files.
     *
     * @return list<FileDiff>
     */
    private function contentDiffs(int $changeId): array
    {
        $diffs = [];
        $differ = new Differ();

        foreach ($this->db->select('SELECT path, before_value, after_value FROM change_content WHERE change_id = ? AND before_sha <> after_sha ORDER BY path', [$changeId]) as $row) {
            $diffs[] = $differ->describeValue((string) $row['path'], (string) $row['before_value'], (string) $row['after_value']);
        }

        return $diffs;
    }

    /**
     * Everything a change would do: its files, as the staging copy holds them now, and its page
     * content. Listed by path.
     *
     * @return list<FileDiff>
     * @throws UnsafeStageException
     */
    private function diffsFor(int $changeId, Stage $stage): array
    {
        $diffs = array_merge((new Differ())->compare($stage), $this->contentDiffs($changeId));
        usort($diffs, static fn (FileDiff $a, FileDiff $b): int => strcmp($a->path, $b->path));

        return $diffs;
    }

    /**
     * Only the diffs of files, for what reads the staging copy (checks, cautions, the preview).
     *
     * @param list<FileDiff> $diffs
     * @return list<FileDiff>
     */
    private static function fileDiffs(array $diffs): array
    {
        return array_values(array_filter($diffs, static fn (FileDiff $d): bool => !self::isContentPath($d->path)));
    }

    /**
     * Write a change's page content to the CMS, each piece only if it is still what the change
     * was made from. All or nothing: a piece that fails puts back the ones already written.
     *
     * @param list<string>|null $paths Only these (the reviewer chose some), or all.
     * @return int How many were written.
     */
    private function publishContent(int $changeId, ?array $paths = null): int
    {
        $rows = $this->contentRowsOf($changeId);

        if ($paths !== null) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => in_array((string) $r['path'], $paths, true)));
        }

        if ($rows === []) {
            return 0;
        }

        $bridge = $this->contentBridge();

        if ($bridge === null) {
            throw new UserFacingException('This change holds page content, and the site\'s page content cannot be reached from here (content.endpoint), so nothing was published.');
        }

        $placed = $this->putPictures($bridge, $changeId, $rows);
        $written = [];

        try {
            foreach ($rows as $row) {
                $this->putContent($bridge, $row, true);
                $written[] = $row;
            }
        } catch (\RuntimeException $e) {
            foreach (array_reverse($written) as $row) {
                try {
                    $this->putContent($bridge, $row, false);
                } catch (\RuntimeException $undo) {
                    $this->logger->error('Page content could not be put back after a failed publish', [
                        'change' => $changeId, 'ref' => (string) $row['ref'], 'error' => $undo->getMessage(),
                    ]);
                }
            }

            $this->hidePictures($bridge, $placed);
            // One thing the website would not take, which a plan can leave out of its draft.
            $this->planRefused = $e->getCode() === ContentBridge::ITEM && !$e instanceof ContentConflict
                ? [(string) $rows[count($written)]['path'], $e->getMessage()] : null;

            if ($e instanceof ContentUnsure) {
                throw new UserFacingException($e->getMessage(), UserFacingException::PART_WAY);
            }

            throw new UserFacingException($e instanceof ContentConflict
                ? ucfirst(self::theLabel((string) $rows[count($written)]['label'])) . ' was changed on the website since this change was made, so nothing was published. Make the edit again.'
                : $e->getMessage() . ' Nothing was published.');
        }

        $this->forgetKept($placed);

        // The pages show them already; this lists them in the media library like any other.
        foreach ($this->db->select('SELECT media_id FROM change_media WHERE change_id = ?', [$changeId]) as $picture) {
            try {
                $bridge->showPicture((int) $picture['media_id']);
            } catch (\RuntimeException $e) {
                $this->logger->info('A published picture is still private in the media library', ['change' => $changeId, 'media' => (int) $picture['media_id'], 'error' => $e->getMessage()]);
            }
        }

        return count($written);
    }

    /**
     * Put a published change's page content back, each piece only if it is still what the change
     * wrote. All or nothing, like publishContent(). With $checkOnly, only read and compare.
     *
     * @param list<string>|null $paths Only these, or all.
     */
    private function revertContent(int $changeId, bool $checkOnly = false, ?array $paths = null): int
    {
        $rows = $this->contentRowsOf($changeId);

        if ($paths !== null) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => in_array((string) $r['path'], $paths, true)));
        }

        if ($rows === []) {
            return 0;
        }

        $bridge = $this->contentBridge();

        if ($bridge === null) {
            throw new UserFacingException('The site\'s page content cannot be reached from here (content.endpoint).');
        }

        if ($checkOnly) {
            foreach ($rows as $row) {
                try {
                    $now = $bridge->read((string) $row['ref']);
                } catch (\RuntimeException $e) {
                    throw new UserFacingException('Undo cannot be checked: ' . $e->getMessage());
                }

                if ($now['sha'] !== (string) $row['after_sha']) {
                    throw new UserFacingException(ucfirst(self::theLabel((string) $row['label'])) . ' was changed on the website after this change, and Undo would overwrite that.');
                }
            }

            return count($rows);
        }

        $written = [];

        try {
            foreach ($rows as $row) {
                $this->putContent($bridge, $row, false);
                $written[] = $row;
            }
        } catch (\RuntimeException $e) {
            $left = [];

            foreach (array_reverse($written) as $row) {
                try {
                    $this->putContent($bridge, $row, true);
                } catch (\RuntimeException $undo) {
                    $left[] = self::theLabel((string) $row['label']);
                    $this->logger->error('Page content could not be put back after an undo stopped', [
                        'change' => $changeId, 'ref' => (string) $row['ref'], 'error' => $undo->getMessage(), 'stopped' => $e->getMessage(),
                    ]);
                }
            }

            if ($left !== []) {
                throw new UserFacingException(
                    'This stopped part of the way. These were changed on the site and could not be set back: ' . implode(', ', $left)
                    . '. Look at them on your site and correct them there.',
                    UserFacingException::PART_WAY
                );
            }

            throw new UserFacingException($e instanceof ContentConflict
                ? ucfirst(self::theLabel((string) $rows[count($written)]['label'])) . ' was changed on the website after this change, and Undo would overwrite that.'
                : $e->getMessage(), $e instanceof ContentUnsure ? UserFacingException::PART_WAY : 0);
        }

        return count($written);
    }

    /** "the “Home” page", for a sentence. */
    private static function theLabel(string $label): string
    {
        return 'the ' . $label;
    }

    /**
     * A change's page content by path: its name for a person, and where it is on the site.
     *
     * @return array<string, array{label: string, url: string, ref: string, made: string}>
     */
    private function contentOf(int $changeId): array
    {
        $out = [];

        foreach ($this->contentRowsOf($changeId) as $row) {
            $out[(string) $row['path']] = ['label' => (string) $row['label'], 'url' => (string) $row['url'], 'ref' => (string) $row['ref'], 'made' => (string) $row['made']];
        }

        ksort($out);

        return $out;
    }

    /**
     * A change's page content, in the order it was written. For an Undo with no copy of its own,
     * this is the content of the change it undid, the other way round, as fileRowsOf() does for
     * files, so "Publish again" works on it too. One step only: an Undo of such an Undo never
     * wrote the page, so nothing is claimed for it.
     *
     * @return list<array<string, mixed>> rows of change_content
     */
    private function contentRowsOf(int $changeId): array
    {
        $select = 'SELECT * FROM change_content WHERE change_id = ? ORDER BY id';
        $rows = $this->db->select($select, [$changeId]);

        if ($rows !== []) {
            return $rows;
        }

        $undone = $this->db->selectOne('SELECT id FROM changes WHERE reverted_by = ? LIMIT 1', [$changeId]);

        if ($undone === null) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'change_id' => $changeId,
            'before_value' => $row['after_value'],
            'after_value' => $row['before_value'],
            'before_sha' => $row['after_sha'],
            'after_sha' => $row['before_sha'],
            'made' => ['publish' => 'draft', 'draft' => 'publish'][(string) $row['made']] ?? '',
        ] + $row, $this->db->select($select, [(int) $undone['id']]));
    }
}
