# Technical checks: crawl, index, render, experience

Updated: 2026-12-29. Sources in `sources.md`. Gates 1, 2, 3 and 5 of the skill.

## Gate 1: Crawl

| Check | Pass | How to check | Usual fix |
|---|---|---|---|
| robots.txt answers | 200 with rules, or 404 (everything crawlable). A 5xx can stop crawling of the whole site | Fetch `/robots.txt` | Serve a plain text file |
| robots.txt is default-allow | `User-agent: *` allows the site and disallows only private paths that exist | Read it | Remove blanket `Disallow: /`; never disallow CSS, JavaScript or image paths the pages need |
| Search and assistant crawlers allowed | Googlebot, Bingbot, OAI-SearchBot, Claude-SearchBot, PerplexityBot and the user-fetch agents are not blocked | Checker's crawler table | Ask first (skill section 7) |
| Firewall and CDN | The same crawlers get 200, not 403, 429 or a challenge page | Checker's user-agent test, then server or CDN logs. The user-agent test cannot see IP rules | Adjust the bot rule; verify real crawlers by their published IP ranges |
| Status codes | Live pages 200; moved pages one 301 or 308 hop; removed pages 404 or 410; maintenance 503 | Checker's chain | Point redirects at the final URL |
| Unknown URLs | A made-up URL answers 404 | Checker's 404 test | Fix the catch-all route; a 200 here is a soft 404 on every typo |
| One host, one scheme | http, https, www and non-www all end at one version in one hop | Fetch all four | One redirect rule at the edge |
| XML sitemap | Lists only canonical, indexable, 200 URLs; `lastmod` is the real last change; named in robots.txt; under 50,000 URLs or 50 MB per file | Fetch it, sample 20 URLs | Generate it from the same source as the pages. Google ignores `priority` and `changefreq` |
| Depth | Money pages are one click from the homepage; everything important within three | Crawl or read the navigation | Link from navigation, hubs and body copy |
| Crawl traps | Filters, sorts, internal search and calendars do not create endless URLs | Sample parameter URLs | `noindex` first; disallow only after they have left the index |

**robots.txt and noindex do different jobs.** robots.txt stops crawling. `noindex` stops indexing, and only works if the page can be crawled. Using both on one URL leaves it indexed with no description.

## Gate 2: Index

| Check | Pass | Notes |
|---|---|---|
| No stray noindex | Neither the meta robots tag nor the `X-Robots-Tag` header says `noindex` on a page that should rank | Check both. Staging settings carried to live are the usual cause |
| Canonical | Exactly one, absolute, self-referencing on the preferred URL | A canonical is a hint. Back it with matching internal links, sitemap entries and redirects |
| Duplicates | Parameter, trailing-slash, case and print versions resolve to one URL | Redirect or canonicalise; keep internal links pointing at the preferred URL |
| Actually indexed | URL Inspection in Search Console, or a `site:` search as a rough check | "Crawled, currently not indexed" on many pages points to quality, not a technical fault |
| Pagination | Each page has its own self-canonical and is linked with real links | `rel=prev/next` is not used by Google |
| International | Each language version lists every version including itself, plus `x-default`; return links are reciprocal | One-way hreflang is ignored. Do not auto-redirect by IP: crawlers mostly come from one country |
| Thin or empty templates | Category, tag, location and search pages with nothing on them are `noindex` or removed | A pattern of thin pages lowers trust in the whole template |

## Gate 3: Render

Google renders JavaScript, but later than it fetches, and it may not render a page that did not answer 200. The crawlers studied for OpenAI, Anthropic and Perplexity did not run JavaScript at all. So the raw HTML is the safe contract.

- **MUST** have in the initial HTML: the main copy, the h1 and headings, navigation and body links as `<a href>`, prices and other key facts, the title, meta robots, canonical and structured data.
- Check: the checker's "Content in the raw HTML" line and its word count, against what a browser shows. Search the raw HTML for a sentence from the middle of the page.
- Signs of trouble: an empty `<div id="root">` or `<div id="app">`; headings and prices that appear only after scripts run; menus that are click handlers, not links; content behind a "load more" with no linked URL; tabs whose panels are fetched on click.
- Fix: server-side rendering or static generation for public pages; real links for navigation and pagination; hide and show with CSS, not by removing elements.
- The mobile version is the one Google indexes. Content, links, structured data and meta tags must be the same on mobile as on desktop.

## Gate 5: Experience

**Core Web Vitals.** Good is: Largest Contentful Paint within 2.5 seconds, Interaction to Next Paint under 200 milliseconds, Cumulative Layout Shift under 0.1, each at the 75th percentile of real visits. Google recommends good scores and treats them as one signal among many; relevance still wins.

- Use field data (Search Console's Core Web Vitals report, the Chrome UX Report, PageSpeed Insights' field section). Lab tools such as Lighthouse diagnose; they do not prove a pass. Interaction to Next Paint cannot be measured by a crawl.
- No field data means **Not measured**. Say so; do not quote a lab score as the result.

| Metric | Common causes | Fixes |
|---|---|---|
| Largest Contentful Paint | Slow server, render-blocking CSS or scripts, a large or lazy-loaded main image, web fonts | Cache the HTML; preload the main image and do not lazy-load it; modern formats and correct sizes; inline critical CSS; defer scripts |
| Interaction to Next Paint | Heavy JavaScript, long tasks, large third-party tags | Remove or delay third-party scripts; split long tasks; hydrate less |
| Cumulative Layout Shift | Images and embeds without sizes, late banners, font swaps | Width and height on media; reserve space for banners and ads; `font-display` with matched fallback metrics |

**Mobile and layout**
- A viewport meta tag; no sideways scrolling at 360 pixels; text readable without zooming; tap targets about 44 pixels with space between.
- The first screen shows what the page is and what to do. A hero that fills the screen with no text or link fails.
- No overlay that covers the content on arrival (cookie banners must leave the page usable; no full-screen sign-up prompts).
- Facts as text. An attribute shown only as an icon, or a price shown only in an image, is invisible to crawlers.

**Security and trust basics**
- HTTPS everywhere with a valid certificate and no mixed content.
- No malware, deceptive downloads or redirect tricks. Changing the browser's back button behaviour is a named spam practice.

## Images and video

- Descriptive file names and alt text that says what the image shows; `alt=""` for decoration.
- Width and height set; responsive `srcset`; AVIF or WebP with a fallback.
- Important images are `<img>` elements, not CSS backgrounds.
- Video: a page per important video, a transcript on the page, and `VideoObject` data with a thumbnail and upload date.

## Site moves and URL changes

See `launch-and-migration.md`. Never change URLs without a redirect map.
