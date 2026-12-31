# Content, on-page, links and AI search

Updated: 2026-12-29. Sources in `sources.md`. Gates 4 and 7 of the skill.

## 1. Match the search before writing

- Look at what ranks now for the main query. If the first page is guides, a sales page will struggle; if it is shops, a guide will. Build the page type that the search is answered by.
- One page per topic. Two pages aiming at the same search compete with each other; merge them and redirect the weaker one (ask first).
- Aim each money page at one main search and a handful of close variants. Do not make a page per variant.
- Fastest wins are usually pages already in positions 8 to 20: improve those before writing new ones. This needs Search Console data; without it, say so.

## 2. The page, top to bottom

| Part | Rule |
|---|---|
| URL | Short, lower case, words separated by hyphens, describes the page. Do not change a working URL to tidy it |
| Title | Unique on the site. Main subject first, then what sets it apart (place, price, year, number). About 50 to 60 characters so it is not cut off. Brand at the end. Google may rewrite it; a title that matches the page is rewritten less |
| Meta description | One or two sentences that say what the visitor gets. It is a hint for the snippet, not a ranking factor. About 120 to 160 characters |
| h1 | One. Says what the page is. Agrees with the title |
| First paragraph | The answer, the offer or the definition, in the first 40 to 60 words. No scene-setting |
| Headings | Describe the section. Use the questions people ask, in their words, where the section answers one. Sentence case. No skipped levels |
| Body | Covers what a buyer needs to decide: what it is, who it is for, what it costs, how it works, how it compares, what can go wrong, what to do next |
| Tables and lists | Prices, plans, specifications, comparisons and steps as real tables and lists with text values |
| Questions | Three to five real objections answered briefly on the page, visible to everyone. Markup for them is optional and earns no rich result in Google since May 2026 |
| Proof | Named customers, numbers, photos of real work, accreditations, dates |
| Next step | One clear action |

There is no minimum word count. The page is long enough when it answers the search better than the pages that rank.

## 3. Write facts, not filler

Search engines and assistants quote facts. They cannot quote "seamless, innovative solutions".

- **Mechanism over feeling.** Replace an adjective with the thing that makes it true: a number, a method, a place, a time, a price.
- **The competitor test.** If a sentence could appear unchanged on a rival's site, rewrite or delete it.
- **First-hand content.** What the business has seen, measured, built or decided: its own prices, data, photos, case studies, process and opinions. This is what Google calls non-commodity content and what general models cannot produce.
- **Name the source or drop the claim.** No "experts say" or "studies show" without the study.
- **Never invent.** A number you cannot find becomes `TO CONFIRM`.
- **One number, everywhere.** If the page says 1,200 customers, the footer, the structured data and every other page say 1,200. Keep such facts in one place in the code or content system and read them from there.
- **Dates are real.** Show a last-updated date when the content really changed. Never bump a date to look fresh.
- **People behind it.** Author name, role and why they are qualified on advice content; an about page; contact details; policies. This is how experience, expertise, authoritativeness and trust show up on a page. It is not one setting or one score.

**Signs of machine-made filler to remove:** openings that restate the title; "in today's fast-paced world"; lists of three adjectives; a conclusion that repeats the introduction; headings like "Overview" and "Conclusion"; every paragraph the same length; vague hedging; claims with no number.

## 4. Internal links

- Money pages are linked from the main navigation or the homepage, and from the body of related pages, not only from the footer.
- Anchor text says what the target is. Vary it naturally; do not use the same keyword anchor from every page to different targets.
- Link from the pages that get visits to the pages that make money.
- No orphans: every indexable page has at least one link in. Count body links separately from navigation and footer links.
- Hubs: a page per topic that links to its detail pages, each of which links back.
- Breadcrumbs on deep sites, as links, with matching `BreadcrumbList` data.
- Fix links to redirected or removed pages at the source.

## 5. Links and mentions from elsewhere

- What counts: links from pages on relevant sites that real people read, earned because there is something worth linking to (data, tools, guides, news, partnerships, local involvement).
- Worth doing: supplier, partner, trade body and customer pages; local press and community sites; digital PR with real data; reclaiming mentions that do not link; fixing links to pages that now 404.
- Not worth doing, and against Google's policies: paid links without `rel="sponsored"`, link swaps at scale, private networks, mass directory blasts, keyword-anchored widget links.
- A high authority score from a tool with almost no ranking keywords usually means bought or junk links. Do not chase the score.
- All outreach and anything paid is on the ask-first list.

## 6. AI search: what is true

**What Google says.** To appear in AI Overviews or AI Mode a page must be indexed and eligible for a snippet. Nothing else is required. Google's guide says plainly that no `llms.txt`, special markup, special schema, Markdown version or chunking is needed, that rewriting content "for AI" is unnecessary, that making a page for every variant of a question breaks the scaled content abuse policy, and that chasing inauthentic brand mentions does not help. Its positive advice: first-hand, non-commodity content; accurate, current facts; good images and video; semantic HTML and accessibility.

**Other assistants.** ChatGPT, Claude, Perplexity and Copilot each fetch pages with their own crawlers and draw on a search index. Three kinds of crawler exist, and they must not be confused:

| Kind | Examples | If blocked |
|---|---|---|
| Search | Googlebot, Bingbot, OAI-SearchBot, Claude-SearchBot, PerplexityBot | The site cannot appear or be cited in that product's answers |
| User fetch | ChatGPT-User, Claude-User, Perplexity-User | The assistant cannot open the page when a person asks about it |
| Training | GPTBot, ClaudeBot, CCBot, and the control tokens Google-Extended and Applebot-Extended | No effect on search or answers. The owner's choice |

Default for a business that wants to be found: allow search and user-fetch crawlers; leave training crawlers as the owner decides; make sure the firewall is not refusing them. `Google-Extended` does not control AI Overviews; Search Console has its own setting for that.

**What has evidence**

| Practice | Evidence | Strength |
|---|---|---|
| Being indexed and ranking in ordinary search | Google's own statement; a large share of AI Overview citations come from the first page of results, though the share moves from study to study | Strong |
| Content in the raw HTML | Crawler studies found the OpenAI and Anthropic crawlers do not run JavaScript | Strong, low risk |
| Statistics, quotations and cited sources in the text; fluent writing | The GEO paper (Princeton and others, 2024) measured gains of roughly 30 to 40 percent in visibility; keyword stuffing made things worse. Tested on older systems | Moderate |
| Real updates to content | Cited pages tend to be newer than ordinary results | Moderate |
| Being mentioned on sites assistants draw on (YouTube, Reddit, Wikipedia, LinkedIn, trade and review sites) | Brand mentions correlate with AI visibility. Correlation only, and the mix changes month to month | Moderate, earn it honestly |
| A complete Google Business Profile and Merchant Center feed | Google says these feed local and shopping answers | Strong for local and retail |
| Answer first, clear headings, self-contained sections, consistent naming | Good writing that makes a passage easy to lift. No controlled proof it is a lever by itself | Sensible |
| `llms.txt` | Google ignores it; a study of 137,000 sites found 97 percent of files were never requested | None. Harmless if accurate; never sell it |

**What to do on a page**
1. Pass gates 1 to 3 for the search and user-fetch crawlers.
2. State the key facts as plain text near the top: what it is, who it is for, price, place, how it compares.
3. Make each section stand alone: it names its subject and does not depend on "as mentioned above".
4. In comparisons, give each option the same block: name, verdict, best for, trade-offs, price.
5. Add the business's own numbers, dated, and cite outside figures with a link.
6. Describe the business the same way everywhere: same name, same description, same category, on the site, profiles and directories.
7. Keep facts current and consistent across pages.

**What to do off the page (plan, ask first)**
- List where the business is and is not present among the sites assistants cite for its category.
- Earn real mentions: answer questions where customers ask them, publish useful video, keep profiles complete, get listed by trade bodies and partners.
- Never seed fake posts, reviews or mentions.

## 7. Programmatic and location pages

Pages built from a template and data are fine when each one has data a visitor wants and cannot get from its siblings.

- Each page needs unique substance: its own listings, prices, stock, photos, reviews, staff or facts. Swapping the town name in the same text is a doorway page.
- A page with fewer than three real items is `noindex` and out of the sitemap.
- Titles carry the action people search for ("for hire", "for sale", "near").
- Counts shown on the page are computed from the data, never typed.
- Launch in small batches and watch indexing before adding more.

## 8. Refreshing old content

1. Check its current searches and position (Search Console).
2. Compare with what ranks now: what do those pages cover that this one does not?
3. Update facts, prices, screenshots and steps; cut what is no longer true.
4. Rewrite the opening to answer first; fix headings; add a table where facts are compared.
5. Keep the URL. Change the date only because the content changed.
6. Add links to it from newer related pages.

Small wording tweaks with no change of substance do nothing. If a page already passes, say so and leave it.
