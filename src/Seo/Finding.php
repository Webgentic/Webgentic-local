<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * One thing wrong, with the proof of it.
 *
 * A finding cannot be made without evidence, so whoever reads the report can check it.
 */
final class Finding
{
    /** In the order they are put right: a later one is worth nothing while an earlier one fails. */
    public const GATES = ['crawl', 'index', 'render', 'relevance', 'experience', 'entity', 'authority', 'measure'];
    public const TIERS = ['blocker', 'high', 'medium', 'low'];
    public const CONFIDENCE = ['confirmed', 'likely', 'hypothesis'];
    public const STATUS = ['open', 'fixed', 'waiting', 'accepted', 'regressed'];

    /**
     * @param string $check which check found it; the same one next month is the same finding
     * @param list<string> $urls every page it was seen on, the first the one that matters most
     * @param bool $needsYes the fix is on the list of things only the person in charge decides
     * @param string $who draft: Webgentic can write it as a draft. host: it is set on the server or in the CMS
     */
    public function __construct(
        public readonly string $check,
        public readonly string $gate,
        public readonly string $tier,
        public readonly string $confidence,
        public readonly array $urls,
        public readonly string $issue,
        public readonly string $evidence,
        public readonly string $why,
        public readonly string $fix,
        public readonly string $verify,
        public readonly bool $needsYes,
        public readonly string $who = 'draft',
        public readonly string $status = 'open',
        public readonly string $id = ''
    ) {
        if (trim($evidence) === '') {
            throw new \InvalidArgumentException('A finding needs its evidence: ' . $issue);
        }

        if ($urls === [] || trim($issue) === '' || trim($fix) === '' || trim($verify) === '') {
            throw new \InvalidArgumentException('A finding needs a page, an issue, a fix and a way to check it: ' . $check);
        }

        foreach ([[$gate, self::GATES], [$tier, self::TIERS], [$confidence, self::CONFIDENCE], [$status, self::STATUS], [$who, ['draft', 'host']]] as [$value, $known]) {
            if (!in_array($value, $known, true)) {
                throw new \InvalidArgumentException('"' . $value . '" is not one of: ' . implode(', ', $known));
            }
        }
    }

    /** The same finding with another number or state. */
    public function with(?string $id = null, ?string $status = null): self
    {
        return new self(
            $this->check,
            $this->gate,
            $this->tier,
            $this->confidence,
            $this->urls,
            $this->issue,
            $this->evidence,
            $this->why,
            $this->fix,
            $this->verify,
            $this->needsYes,
            $this->who,
            $status ?? $this->status,
            $id ?? $this->id
        );
    }

    /** @return array<string, mixed> one entry of findings.json */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'check' => $this->check, 'gate' => $this->gate, 'tier' => $this->tier, 'confidence' => $this->confidence,
            'url' => $this->urls[0], 'urls' => $this->urls, 'issue' => $this->issue, 'evidence' => $this->evidence, 'why' => $this->why,
            'fix' => $this->fix, 'verify' => $this->verify, 'needs_yes' => $this->needsYes, 'who' => $this->who, 'status' => $this->status,
        ];
    }

    /** @param array<string, mixed> $one an entry read back from a findings.json */
    public static function fromArray(array $one): self
    {
        $text = static fn (string $key): string => is_string($one[$key] ?? null) ? $one[$key] : '';
        $urls = array_values(array_filter((array) ($one['urls'] ?? [$text('url')]), 'is_string'));

        return new self(
            $text('check'),
            $text('gate'),
            $text('tier'),
            $text('confidence'),
            $urls,
            $text('issue'),
            $text('evidence'),
            $text('why'),
            $text('fix'),
            $text('verify'),
            ($one['needs_yes'] ?? false) === true,
            $text('who') ?: 'draft',
            $text('status') ?: 'open',
            $text('id')
        );
    }

    /** Worst first, and among equals the earlier gate. */
    public static function order(self $a, self $b): int
    {
        return [array_search($a->tier, self::TIERS, true), array_search($a->gate, self::GATES, true)]
            <=> [array_search($b->tier, self::TIERS, true), array_search($b->gate, self::GATES, true)];
    }
}
