<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Cms\ContentBridge;

/**
 * A description for a picture in the library changes no page that holds its own, empty one. So a
 * plan that describes pictures takes in every page, post and product that shows one of them with no
 * description, and fills those in with the same words. The code decides it and writes it; the AI
 * is not asked again. Nothing else of such a page changes.
 */
trait PlanPictureTools
{
    /** The line of an item that is filled from its pictures' words, before it is made and after. */
    private const PLAN_FOLLOWS = 'Shows these pictures with no description.';

    private const PLAN_FOLLOWED = 'Its pictures get the same words here.';

    /**
     * Give each part of a plan that describes pictures the content of what shows them. A page is
     * taken once, by the last part that holds one of its pictures, so their words are written first.
     *
     * @param list<array<string, mixed>>                $parts
     * @param array<string, list<array<string, mixed>>> $things
     * @return list<array<string, mixed>>
     */
    private static function planShowing(array $parts, array $things): array
    {
        $part = [];

        foreach ($parts as $at => $one) {
            foreach ($one['refs'] as $ref) {
                if (preg_match('#^attachment/([0-9]+)/alt$#D', $ref, $m) === 1) {
                    $part[(int) $m[1]] = $at;
                }
            }
        }

        $files = array_column($things['pictures'], 'url', 'id');
        $showing = [];

        foreach ($part === [] ? [] : $things['items'] as $item) {
            $last = -1;

            foreach ($item['bare'] ?? [] as $tag) {
                $id = self::planPictureOn((string) $tag['src'], (int) $tag['id'], array_intersect_key($files, $part));
                $last = max($last, $part[$id] ?? -1);
            }

            if ($last >= 0) {
                $showing[$item['ref'] . '/content'] = $last;
            }
        }

        // A part that holds something else as well may mean more for a page it names than its
        // pictures' words, so that page stays the AI's to write.
        $mixed = [];

        foreach ($parts as $at => $one) {
            $mixed[$at] = array_filter($one['refs'], static fn (string $ref): bool => !isset($showing[$ref]) && preg_match('#^attachment/[0-9]+/alt$#D', $ref) !== 1) !== [];
        }

        foreach ($showing as $ref => $last) {
            if ($mixed[$last] && in_array($ref, $parts[$last]['refs'], true)) {
                continue;
            }

            $parts[$last]['refs'] = array_values(array_diff($parts[$last]['refs'], [$ref]));
            $parts[$last]['follows'][] = $ref;
        }

        return $parts;
    }

    /**
     * Which of these pictures an <img> shows, or 0. The number in its class counts when the file
     * is that picture's too (content brought from another site keeps that site's numbers); with no
     * such number, the whole address counts. A size in the file's name is the same picture.
     *
     * @param array<int, string> $files each picture's address
     */
    private static function planPictureOn(string $src, int $class, array $files): int
    {
        $path = static fn (string $url): string => (string) parse_url($url, PHP_URL_PATH);

        if (isset($files[$class]) && self::pictureKey(basename($path($src))) === self::pictureKey(basename($path($files[$class])))) {
            return $class;
        }

        $host = (string) parse_url($src, PHP_URL_HOST);

        foreach ($files as $id => $url) {
            if (($host === '' || $host === parse_url($url, PHP_URL_HOST)) && self::pictureKey($path($src)) === self::pictureKey($path($url))) {
                return $id;
            }
        }

        return 0;
    }

    /**
     * Fill the descriptions on pages from the words this plan's drafts give their pictures.
     *
     * @param array<string, mixed>       $group
     * @param list<array<string, mixed>> $rows
     */
    private function planFollow(int $planId, string $worker, array $group, array $rows): bool
    {
        $words = [];

        foreach (
            $this->db->select(
                "SELECT cc.path, cc.after_value FROM change_content cc JOIN changes c ON c.id = cc.change_id AND c.status IN ('proposed', 'applied')
                 WHERE cc.change_id IN (SELECT i.change_id FROM plan_items i JOIN plan_groups g ON g.id = i.group_id WHERE g.plan_id = ?)
                 ORDER BY cc.change_id",
                [$planId]
            ) as $row
        ) {
            if (preg_match('#:attachment/([0-9]+)/alt$#D', (string) $row['path'], $m) === 1) {
                $words[(int) $m[1]] = (string) $row['after_value'];
            }
        }

        // Before any row is taken up: a site that does not answer fails no page.
        $things = $this->planThings() ?? throw new UserFacingException('The site\'s page content cannot be reached from here.');
        $files = array_intersect_key(array_column($things['pictures'], 'url', 'id'), $words);
        $new = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];

            if ($this->db->execute("UPDATE plan_items SET state = 'making' WHERE id = ? AND state = 'todo'", [$id]) !== 1) {
                continue;
            }

            try {
                $bridge = $this->contentBridge() ?? throw new UserFacingException('The site\'s page content cannot be reached from here.');
                $item = $bridge->read((string) $row['ref']);
            } catch (UserFacingException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                if ($e->getCode() !== ContentBridge::ITEM) {
                    throw new UserFacingException($e->getMessage());
                }

                $this->planFail($id, 'It could not be read: ' . $e->getMessage());

                continue;
            }

            $path = $this->contentPath((string) $row['ref']);
            // As the newest waiting draft of this plan leaves it, as for any other item.
            $below = $this->db->selectOne(
                "SELECT cc.after_value, cc.change_id FROM change_content cc JOIN changes c ON c.id = cc.change_id AND c.status = 'proposed'
                 WHERE cc.path = ? AND cc.change_id IN (SELECT i.change_id FROM plan_items i JOIN plan_groups g ON g.id = i.group_id WHERE g.plan_id = ?)
                 ORDER BY cc.change_id DESC LIMIT 1",
                [$path, $planId]
            );

            if ($below !== null) {
                $item['value'] = (string) $below['after_value'];
                $item['base'] = (int) $below['change_id'];
            }

            $text = (string) $item['value'];

            // From the end, so that the places of the ones before stay where they were read.
            foreach (array_reverse(self::imageTags($path, $text)) as $tag) {
                $picture = trim($tag['alt']) !== '' ? 0 : self::planPictureOn(
                    html_entity_decode($tag['src'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    preg_match('/\bwp-image-([0-9]+)/', $tag['tag'], $m) === 1 ? (int) $m[1] : 0,
                    $files
                );

                if ($picture > 0) {
                    $text = self::swapPicture($text, $tag, null, $words[$picture]);
                }
            }

            if ($item['builder'] !== '') {
                $this->planFail($id, 'It is made with a page builder.');
            } elseif ($text === $item['value']) {
                $this->planFail($id, 'No description was written for the pictures on it.');
            } else {
                $new[$id] = [['follows' => true] + $item, $text];
            }
        }

        if ($new !== []) {
            $this->planDraft($planId, $group, $new, $worker);
        }

        return true;
    }

    /**
     * What a group's card says about the pages its pictures stand on, or ''. Before Publish how
     * many are part of it, and afterwards on how many the words are.
     *
     * @param array<int, string> $drafts what became of each change looked at already
     */
    private function planShownOn(int $groupId, array &$drafts): string
    {
        $all = $live = [];

        foreach ($this->db->select('SELECT * FROM plan_items WHERE group_id = ? AND line IN (?, ?)', [$groupId, self::PLAN_FOLLOWS, self::PLAN_FOLLOWED]) as $item) {
            $type = explode('/', (string) $item['ref'])[0];
            $state = $this->planItemState($item, $drafts);

            // One that failed, was left out or was undone is not one the words go on.
            if (in_array($state, ['todo', 'making', 'review'], true)) {
                $all[$type] = ($all[$type] ?? 0) + 1;
            } elseif ($state === 'live') {
                $live[$type] = ($live[$type] ?? 0) + 1;
            }
        }

        $say = static fn (array $by): string => implode(' and ', array_map(
            static fn (string $type, int $n): string => $n . ' ' . $type . ($n === 1 ? '' : 's'),
            array_keys($by),
            $by
        ));

        return match (true) {
            $live !== [] => 'The descriptions are on ' . $say($live) . ' that show the pictures now.',
            $all !== [] => 'The same descriptions go on ' . $say($all) . ' that show these pictures with none.',
            default => '',
        };
    }
}
