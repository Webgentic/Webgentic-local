# Sources

Updated: 2026-12-29. Review this file and the facts that depend on it every 90 days: search features, crawler names and retired rich results change often. When a fact here disagrees with the primary source, the source wins; fix the skill.

## Primary (checked 29 December 2026)

| Topic | Source |
|---|---|
| What Google needs for AI Overviews and AI Mode; what is not needed | https://developers.google.com/search/docs/fundamentals/ai-optimization-guide |
| Spam policies (scaled content, site reputation, expired domains, hidden text, link spam) | https://developers.google.com/search/docs/essentials/spam-policies |
| Helpful, people-first content | https://developers.google.com/search/docs/fundamentals/creating-helpful-content |
| Structured data Google supports | https://developers.google.com/search/docs/appearance/structured-data/search-gallery |
| Documentation changes and retirements | https://developers.google.com/search/updates |
| Core Web Vitals | https://developers.google.com/search/docs/appearance/core-web-vitals and https://web.dev/articles/vitals |
| JavaScript and search | https://developers.google.com/search/docs/crawling-indexing/javascript/javascript-seo-basics |
| robots.txt | https://developers.google.com/search/docs/crawling-indexing/robots/intro |
| Google's crawlers and Google-Extended | https://developers.google.com/search/docs/crawling-indexing/google-common-crawlers |
| Mobile-first indexing | https://developers.google.com/search/docs/crawling-indexing/mobile/mobile-sites-mobile-first-indexing |
| Titles, snippets, links, images | https://developers.google.com/search/docs/appearance/title-link , /snippet , https://developers.google.com/search/docs/crawling-indexing/links-crawlable , https://developers.google.com/search/docs/appearance/google-images |
| Local ranking and Business Profile | https://support.google.com/business/answer/7091 |
| LocalBusiness structured data | https://developers.google.com/search/docs/appearance/structured-data/local-business |
| Self-serving review stars | https://developers.google.com/search/blog/2019/09/making-review-rich-results-more-helpful |
| Search Console generative AI reports and controls | https://support.google.com/webmasters/answer/16984139 and https://support.google.com/webmasters/answer/16908024 |
| OpenAI crawlers | https://developers.openai.com/api/docs/bots |
| Anthropic crawlers | https://support.claude.com/en/articles/8896518 |
| Perplexity crawlers | https://docs.perplexity.ai/guides/bots |
| Apple crawlers | https://support.apple.com/en-us/119829 |
| Bing AI Performance | https://blogs.bing.com/search/June-2026/New-AI-Visibility-Insights-in-Bing-Webmaster-Tools-Intents-Topics-Citation-Share-Compare |

## Studies (secondary; figures move)

| Finding | Source | Caution |
|---|---|---|
| Statistics, quotations and cited sources raised visibility in generated answers by roughly 30 to 40 percent; keyword stuffing lowered it | GEO: Generative Engine Optimization, https://arxiv.org/abs/2311.09735 | Tested on older systems and a small live sample |
| 97 percent of llms.txt files received no requests | https://ahrefs.com/blog/llmstxt-study/ | One vendor's data |
| Share of AI Overview citations from the top ten results | https://ahrefs.com/blog/ai-overview-citations-top-10/ | Fell between studies; disputed |
| Brand mentions and AI visibility | https://ahrefs.com/blog/ai-brand-visibility-correlations | Correlation only |
| Freshness of cited pages | https://ahrefs.com/blog/do-ai-assistants-prefer-to-cite-fresh-content/ | AI Overviews were the exception |
| AI crawlers and JavaScript | https://vercel.com/blog/the-rise-of-the-ai-crawler | December 2024 |
| Most-cited domains | https://www.semrush.com/blog/most-cited-domains-ai/ | Changes monthly |

## Not confirmed

- That ChatGPT search relies on Bing's index. OpenAI has not said so. Allow Bingbot anyway: it feeds Bing and Copilot.
- Page-level opt-outs from Google's AI features. Reported as coming; use the Search Console setting meanwhile.
- Any precise weight for any ranking factor. Nobody outside the search engines has them.

## Skills reviewed when writing this one

Reviewed for structure and ideas on 29 December 2026; no text was copied. Illyism/seo-skills (MIT), AgriciDaniel/claude-seo (MIT), coreyhaines31/marketingskills (MIT), Bhanunamikaze/Agentic-SEO-Skill (MIT), seo-skills/seo-audit-skill (MIT), squirrelscan/skills, seranking/seo-skills (MIT), aaron-he-zhu/seo-geo-claude-skills (Apache-2.0), addyosmani/web-quality-skills (MIT).

What we took: gate order with blockers first; evidence and confidence labels; "not measured" never a pass; score caps; an intent check before touching noindex or robots; no invented facts in structured data; a baseline and drift check; dated output folders; the three kinds of AI crawler.

What we left out: vendor tools and paid services; minimum word counts; unsourced statistics; `llms.txt` as a lever; 80-item scoring grids; anything that publishes or spends without a yes.
