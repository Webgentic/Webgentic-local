<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Plan\CheckGroups;
use Webgentic\Local\Plan\Checks;

/**
 * What the checks in code give without the AI: the three suggestions a new drawer opens with,
 * and a plan in groups made on the spot, for a press of one of them and for any request on a
 * site with no AI connected.
 *
 * Part of Handler.
 */
trait OfferTools
{
    /** Seconds the counted suggestions are kept, unless something is published sooner. */
    private const OFFERS_KEPT = 600;

    /** Whether no AI is there to take a request: a demo's recorded answers count as one. */
    private function offerNoAi(): bool
    {
        return $this->improveReader === null && !$this->playsRecordings() && !$this->claudeCheck()['ok'];
    }

    /**
     * Three suggestions about this site: the whole of what the checks found, with its size, and
     * its two most important groups. None when the checks find nothing or there is no content.
     *
     * @return array{offers: list<array{words: string, only: string}>}
     */
    private function offerList(): array
    {
        $last = (string) ($this->db->selectOne('SELECT MAX(decided_at) AS at FROM changes')['at'] ?? '');
        $kept = json_decode($this->setting('start_offers'), true);

        if (is_array($kept) && ($kept['last'] ?? null) === $last && $this->clock->now() - (int) ($kept['at'] ?? 0) < self::OFFERS_KEPT) {
            return ['offers' => $kept['offers']];
        }

        $things = $this->planThings();
        $groups = $things === null ? [] : $this->offerGroups(Checks::run($things));
        $size = $groups === [] || $things === null ? 0 : array_sum(self::offerCount($groups, $things));
        $offers = [];

        if ($size > 0 && $things !== null) {
            $offers[] = ['words' => $size === 1 ? 'See the 1 thing worth fixing' : 'See the ' . $size . ' things worth fixing', 'only' => ''];

            // The most important group, and the largest of the others: not two of one kind in a row.
            $rest = array_slice($groups, 1, null, true);
            $sizes = array_map(static fn (array $group): int => array_sum(self::offerCount([$group], $things)), $groups);
            uksort($rest, static fn (string $a, string $b): int => $sizes[$b] <=> $sizes[$a]);

            foreach (array_slice($groups, 0, 1, true) + array_slice($rest, 0, 1, true) as $check => $group) {
                [$own, $showing] = self::offerCount([$group], $things);
                // Pages that show the pictures are part of the plan, so the words say both numbers.
                $words = $showing === 0 ? $group['press'] : 'Describe ' . $own . ($own === 1 ? ' picture' : ' pictures')
                    . ', on ' . $showing . ($showing === 1 ? ' page' : ' pages') . ' too';
                $offers[] = ['words' => $words, 'only' => $check];
            }
        }

        // A list that could not be read is asked for again, not remembered as nothing.
        if ($things !== null) {
            $this->putSetting('start_offers', (string) json_encode(['at' => $this->clock->now(), 'last' => $last, 'offers' => $offers]));
        }

        return ['offers' => $offers];
    }

    /**
     * How many things a plan of these groups holds, by the plan's own code: those the groups name,
     * and the pages added because they show the pictures.
     *
     * @param array<array-key, array<string, mixed>> $groups some of offerGroups()
     * @param array<string, mixed>                   $things
     * @return array{int, int}
     */
    private static function offerCount(array $groups, array $things): array
    {
        $parts = self::planShowing(self::planSplit(array_values($groups), [])['parts'], $things);
        $sum = static fn (string $key): int => array_sum(array_map(static fn (array $part): int => count($part[$key] ?? []), $parts));

        return [$sum('refs'), $sum('follows')];
    }

    /**
     * The groups as a plan will hold them: only references a plan may change.
     *
     * @param array<string, array{what: string, refs: list<string>, mine: bool}> $checks
     * @return array<string, array<string, mixed>>
     */
    private function offerGroups(array $checks): array
    {
        foreach ($checks as $check => $found) {
            $checks[$check]['refs'] = array_values(array_filter($found['refs'], self::planAllows(...)));
        }

        return CheckGroups::mine($checks);
    }

    /**
     * Make a plan from the checks: for a pressed suggestion ("offer"), or for a request on a site
     * with no AI. With an AI there, a typed request is the AI's and nothing is made here.
     *
     * @param array<string, mixed> $payload conversation_id, request, offer, only
     * @return array{plan_id: int, words: string} words is '' with no plan when nothing is to be done here
     */
    private function offerPlan(array $payload): array
    {
        $conversationId = (int) $this->ownedConversation($payload)['id'];
        $request = self::oneLine($payload['request'] ?? null, 2000);
        $offered = ($payload['offer'] ?? false) === true;
        $noAi = $this->offerNoAi();

        if ($request === '' || (!$offered && !$noAi)) {
            return ['plan_id' => 0, 'words' => ''];
        }

        $things = $this->planThings();

        if ($things === null) {
            return ['plan_id' => 0, 'words' => ''];
        }

        $checks = Checks::run($things);
        $groups = $this->offerGroups($checks);
        $only = (string) ($payload['only'] ?? '');

        if ($only !== '') {
            $groups = array_intersect_key($groups, [$only => true]);
        }

        if ($groups === []) {
            $theirs = $only !== '' ? [] : array_column(CheckGroups::theirs($checks), 'what');

            return ['plan_id' => 0, 'words' => ($noAi ? 'The AI is not connected, so your request was not carried out. ' : '')
                . 'The checks in code found nothing to mend.' . ($theirs === [] ? '' : ' For you to do: ' . implode('. ', $theirs) . '.')];
        }

        $plan = $this->planKeep(
            $conversationId,
            $only !== '' ? reset($groups)['name'] : 'What the checks found',
            $request,
            array_values($groups),
            $only !== '' ? [] : CheckGroups::theirs($checks)
        );
        $note = $noAi && !$offered
            ? 'You asked: "' . $request . '". The AI is not connected, so this comes from the checks in code alone. Your words are kept here.'
            : 'This comes from the checks in code. Ask in words for what only reading finds, such as spelling or facts that are out of date.';
        $this->db->execute('UPDATE plans SET why = ? WHERE id = ?', [$note, $plan['id']]);

        return ['plan_id' => (int) $plan['id'], 'words' => ''];
    }
}
