<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * A product's category and picture in a draft: a category is stored as numbers and
 * read by a person as names, and such a draft is never handed to the AI to go on from.
 */
trait ShopTools
{
    /** The names the shop gave, as read in this request: null until asked. @var array{names: array<int, string>, all: bool}|null */
    private ?array $shopCategories = null;

    /** What a person reads for a value of a piece of page content: names for a category, else the value itself. */
    private function contentWords(string $ref, string $value): string
    {
        return str_ends_with($ref, '/category') ? $this->categoryWords($value) : $value;
    }

    /**
     * Before and after as a person reads them. Two values that read the same, such as two categories
     * of one name, carry their numbers, so that a change never shows as none.
     *
     * @return array{0: string, 1: string}
     */
    private function wordsPair(string $ref, string $before, string $after): array
    {
        $was = $this->contentWords($ref, $before);
        $is = $this->contentWords($ref, $after);

        return $was === $is && $before !== $after ? ["$was (no. $before)", "$is (no. $after)"] : [$was, $is];
    }

    /**
     * The names of the categories a value holds ("15" or "16,17"), never their numbers. The shop is
     * asked the first time a category is met, which is when its draft is made, and the name is kept,
     * so that it can still be read when the shop cannot be.
     */
    private function categoryWords(string $value): string
    {
        if (preg_match('/^[0-9]{1,19}(?:,[0-9]{1,19})*$/D', $value) !== 1) {
            return $value === '' ? 'no category' : $value;
        }

        $ids = array_map('intval', explode(',', $value));
        $row = $this->db->selectOne("SELECT value FROM settings WHERE name = 'category_names'");
        $kept = json_decode((string) ($row['value'] ?? ''), true);
        $kept = is_array($kept) ? $kept : [];

        if ($this->shopCategories === null && array_diff($ids, array_keys($kept)) !== []) {
            $this->readCategoryNames();
        }

        $words = [];

        foreach ($ids as $id) {
            $words[] = (string) ($this->shopCategories['names'][$id] ?? $kept[$id]
                ?? (($this->shopCategories['all'] ?? false) ? 'a category that is no longer there' : 'a category whose name could not be read'));
        }

        return implode(', ', $words);
    }

    /** Ask the shop for its categories' names, and keep them. */
    private function readCategoryNames(): void
    {
        $this->shopCategories = ['names' => [], 'all' => false];

        try {
            $read = $this->contentBridge()?->categories();
        } catch (\RuntimeException) {
            return;
        }

        if ($read === null) {
            return;
        }

        $this->shopCategories = ['names' => array_column($read['items'], 'name', 'id'), 'all' => !$read['more']];
        $row = $this->db->selectOne("SELECT value FROM settings WHERE name = 'category_names'");
        $kept = json_decode((string) ($row['value'] ?? ''), true);
        // A name read now replaces the one kept before; one the shop no longer has stays readable.
        $names = $this->shopCategories['names'] + (is_array($kept) ? $kept : []);

        $this->db->execute(
            "INSERT INTO settings (name, value, updated_at) VALUES ('category_names', ?, ?)
             ON CONFLICT(name) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at",
            [json_encode((object) $names, JSON_UNESCAPED_UNICODE), $this->clock->now()]
        );
    }

    /**
     * The AI never goes on from a draft that holds a category or a picture: its working copy would
     * hold that value as a file it can write.
     */
    private function refuseChosenByHand(int $changeId): void
    {
        $held = $this->db->selectOne(
            "SELECT ref FROM change_content WHERE change_id = ? AND (ref LIKE 'product/%/category' OR ref LIKE 'product/%/picture') LIMIT 1",
            [$changeId]
        );

        if ($held !== null) {
            throw new UserFacingException((str_ends_with((string) $held['ref'], '/picture') ? 'A product\'s picture' : 'A category')
                . ' was chosen by hand, so the AI cannot change this draft. Discard it and start again.');
        }
    }
}
