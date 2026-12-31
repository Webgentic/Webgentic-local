<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * The crawlers that matter to being found, and what each one is for.
 *
 * "search" crawlers decide whether a site can appear in that product's results or be cited in
 * its answers. "user" ones fetch a page because a person asked for it. "training" ones only feed
 * the training of a model, or are a switch for it. Blocking a search crawler takes the site out
 * of that product. Blocking a training crawler is the owner's business decision, and nothing
 * here ever calls it a fault.
 */
final class Crawlers
{
    /** @var list<array{token: string, owner: string, kind: string, note: string}> */
    public const ALL = [
        ['token' => 'Googlebot', 'owner' => 'Google', 'kind' => 'search', 'note' => 'Google Search, AI Overviews and AI Mode'],
        ['token' => 'Bingbot', 'owner' => 'Microsoft', 'kind' => 'search', 'note' => 'Bing and Copilot'],
        ['token' => 'OAI-SearchBot', 'owner' => 'OpenAI', 'kind' => 'search', 'note' => 'ChatGPT search results'],
        ['token' => 'ChatGPT-User', 'owner' => 'OpenAI', 'kind' => 'user', 'note' => 'a ChatGPT user asked for the page'],
        ['token' => 'GPTBot', 'owner' => 'OpenAI', 'kind' => 'training', 'note' => 'model training'],
        ['token' => 'Claude-SearchBot', 'owner' => 'Anthropic', 'kind' => 'search', 'note' => 'Claude search results'],
        ['token' => 'Claude-User', 'owner' => 'Anthropic', 'kind' => 'user', 'note' => 'a Claude user asked for the page'],
        ['token' => 'ClaudeBot', 'owner' => 'Anthropic', 'kind' => 'training', 'note' => 'model training'],
        ['token' => 'PerplexityBot', 'owner' => 'Perplexity', 'kind' => 'search', 'note' => 'Perplexity search results'],
        ['token' => 'Perplexity-User', 'owner' => 'Perplexity', 'kind' => 'user', 'note' => 'a Perplexity user asked for the page'],
        ['token' => 'Google-Extended', 'owner' => 'Google', 'kind' => 'training', 'note' => 'Gemini training and grounding; no crawler of its own, and not used for Search or AI Overviews'],
        ['token' => 'Applebot', 'owner' => 'Apple', 'kind' => 'search', 'note' => 'Siri and Spotlight'],
        ['token' => 'Applebot-Extended', 'owner' => 'Apple', 'kind' => 'training', 'note' => 'Apple model training'],
        ['token' => 'Amazonbot', 'owner' => 'Amazon', 'kind' => 'search', 'note' => 'Alexa answers'],
        ['token' => 'meta-externalagent', 'owner' => 'Meta', 'kind' => 'training', 'note' => 'Meta AI training'],
        ['token' => 'CCBot', 'owner' => 'Common Crawl', 'kind' => 'training', 'note' => 'open crawl used by many model builders'],
        ['token' => 'Bytespider', 'owner' => 'ByteDance', 'kind' => 'training', 'note' => 'model training'],
    ];

    /** The ones a page is fetched as, to see whether the server refuses them by name. */
    public const TRIED = ['Googlebot', 'Bingbot', 'OAI-SearchBot', 'ChatGPT-User', 'Claude-SearchBot', 'PerplexityBot', 'GPTBot', 'ClaudeBot'];

    /** @return list<string> */
    public static function training(): array
    {
        return array_values(array_map(static fn (array $one): string => $one['token'], array_filter(self::ALL, static fn (array $one): bool => $one['kind'] === 'training')));
    }

    /**
     * What a robots.txt says to each crawler about one path.
     *
     * @param array{groups: list<array{agents: list<string>, rules: list<array{allow: bool, path: string}>}>, sitemaps: list<string>} $robots
     * @return list<array{token: string, owner: string, kind: string, note: string, allowed: bool, rule: ?string, group: string}>
     */
    public static function access(array $robots, string $path): array
    {
        return array_map(static fn (array $one): array => $one + Robots::allows($robots, $one['token'], $path), self::ALL);
    }
}
