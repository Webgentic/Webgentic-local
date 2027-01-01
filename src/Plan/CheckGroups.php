<?php

declare(strict_types=1);

namespace Webgentic\Local\Plan;

/**
 * The groups of a plan made from the checks in code alone, with no AI: one group for each check
 * that found something, most important first, in the order of skills/plan/SKILL.md.
 */
final class CheckGroups
{
    /** name, why it matters, what each draft is to do, and one press's words for this group alone (the name, when it found one). */
    private const GROUPS = [
        'no_words' => ['Write words for what has none', 'A visitor finds an empty page.', 'Write its words from what the site already says about it. State no price, date or other fact the site does not give.', 'Write words for the %d that have none'],
        'no_category' => ['Put products in a category', 'A shopper browsing the shop never comes across them.', 'Choose the category that fits from those the site has.', 'Put %d products in a category'],
        'broken_links' => ['Mend links that lead nowhere', 'A visitor who follows one meets an error page.', 'Point the link at the page of this site that it means. When there is none, keep the words and take the link off.', 'Mend the broken links on %d of my pages'],
        'empty_links' => ['Give empty links a destination', 'A visitor presses and nothing happens.', 'Point the link at the page of this site that it means. When there is none, keep the words and take the link off.', 'Mend the links that go nowhere on %d of my pages'],
        'placeholder_words' => ['Replace placeholder words', 'Unfinished text tells a visitor the site is not looked after.', 'Replace the placeholder words with words about this thing, from what the site already says.', 'Replace the placeholder words in %d places'],
        'same_title' => ['Tell apart things with the same name', 'A visitor cannot tell which one they want.', 'Change the name so that it says what is different about this one.', 'Tell apart the %d that share a name'],
        'same_words' => ['Give things with the same words their own', 'Visitors and search engines take them for one thing.', 'Write words that are about this thing and no other.', 'Give the %d with copied words their own'],
        'thin_words' => ['Fill out very short words', 'A few words do not answer what a visitor came to ask.', 'Say more, from what the site already says. State no new fact.', 'Fill out the %d that say almost nothing'],
        'no_short_description' => ['Write the missing short descriptions', 'It is the first thing a shopper reads beside the price.', 'One or two sentences from the product\'s own words.', 'Write the %d missing short descriptions'],
        'no_search_description' => ['Write the missing descriptions for search', 'It is what people read on a results page before they choose.', 'One sentence of 120 to 160 characters from the page\'s own words.', 'Write the %d missing search descriptions'],
        'heavy_picture' => ['Make heavy pictures lighter', 'Every visitor waits for them, longest on a phone.', 'Smaller copies are made by the server. The uploaded file stays.', 'Make %d heavy pictures lighter'],
        'no_alt' => ['Describe the pictures that have no description', 'A screen reader and a search engine learn nothing from them.', 'Say what the picture shows.', 'Describe the %d pictures that have no description'],
        'capitals_title' => ['Write names normally instead of all in capitals', 'Capitals are slower to read.', 'The same name in ordinary capitals.', 'Take %d names out of capitals'],
        'heading_skips' => ['Put headings in order', 'A screen reader uses headings to find its way.', 'Change heading levels only, so that none is skipped. Keep every word.', 'Put the headings in order on %d pages'],
    ];

    /**
     * @param array<string, array{what: string, refs: list<string>, mine: bool}> $checks Checks::run()
     * @return array<string, array{name: string, why: string, ticked: bool, off: string, each: string, check: string, refs: list<string>, press: string}> by check name
     */
    public static function mine(array $checks): array
    {
        $groups = [];

        foreach (self::GROUPS as $check => [$name, $why, $each, $press]) {
            $refs = $checks[$check]['refs'] ?? [];

            if ($refs !== []) {
                $groups[$check] = ['name' => $name, 'why' => $why, 'ticked' => true, 'off' => '', 'each' => $each, 'check' => '', 'refs' => $refs,
                    'press' => count($refs) === 1 ? $name : sprintf($press, count($refs))];
            }
        }

        return $groups;
    }

    /**
     * What only the owner can put right, one line for each check that found some.
     *
     * @param array<string, array{what: string, refs: list<string>, mine: bool}> $checks
     * @return list<array{what: string, where: string}>
     */
    public static function theirs(array $checks): array
    {
        $lines = [];

        foreach (
            [
            'no_picture' => ['Add a picture to %d product(s) that have none', 'each product\'s own screen'],
            ] as $check => [$what, $where]
        ) {
            $n = count($checks[$check]['refs'] ?? []);

            if ($n > 0) {
                $lines[] = ['what' => sprintf($what, $n), 'where' => $where];
            }
        }

        return $lines;
    }
}
