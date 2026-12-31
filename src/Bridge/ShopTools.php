<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * Guards waiting drafts that hold a product's category or picture: such a draft
 * is never handed to the AI to go on from.
 */
trait ShopTools
{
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
