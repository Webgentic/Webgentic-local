# Measurement and monitoring

Updated: 2026-12-29. Sources in `sources.md`. Gate 8 and mode `monitor`.

No number without a source. If a tool is not connected, the answer is "not measured", and the first recommendation is to connect it.

## What to read, and what each can tell you

| Source | Tells you | Limits |
|---|---|---|
| Google Search Console, Performance | Clicks, impressions, click rate and average position by query, page, country and device, 16 months | Sampled for rare queries; position is an average |
| Search Console, generative AI report | Clicks, impressions and click rate for AI Overviews and AI Mode together | Not split between the two; excludes the Gemini app |
| Search Console, Page indexing and URL Inspection | What is indexed, why not, the canonical Google chose, the rendered HTML | Per property |
| Search Console, Core Web Vitals, Enhancements | Field performance by URL group; structured data errors | Needs enough visits |
| Bing Webmaster Tools, including AI Performance | Bing clicks; citations in Copilot and Bing answers, cited pages, the questions behind them | Citations, not clicks; does not cover ChatGPT |
| Analytics | Visits and conversions by landing page and source | Consent choices hide part of the traffic in the UK and EU; many assistant visits arrive as Direct |
| Server or CDN logs | Which crawlers fetch which URLs, how often, with what status | Needs access; verify crawlers by IP, since user agents are faked |
| Business Profile | Local searches, calls, directions | Local only |
| Rank or keyword tools | Positions, estimated volumes, links | Estimates. Name the tool beside every figure |

**Assistant traffic in analytics.** Use the built-in AI assistant channel where it exists, or a custom channel above Referral matching sources such as chatgpt.com, perplexity.ai, claude.ai, gemini.google.com and copilot.microsoft.com. Report it as a floor, not the total.

**Tracking AI answers.** Answers vary from run to run. Keep a fixed list of 10 to 30 questions real customers ask, run each several times per assistant on a schedule, and record whether the business is mentioned and whether it is cited. Report a rate with the sample size ("cited in 3 of 5 runs"), and trends over months. Never report a single answer as a position.

## The baseline

Save at the start of any engagement and after every release:

- Checker `--json` output for the money pages and one page per template.
- Search Console exports: performance by page and query for the last 3 months and the same 3 months a year before; page indexing; Core Web Vitals.
- The list of money-page positions, with the tool and date.
- The findings file.

## Monitor mode

Each run:

1. Rerun the checker on the baseline pages and compare field by field: status, redirect chain, canonical, meta robots, title, h1, structured data types, words in the raw HTML, crawler access, sitemap.
2. Flag any change. A new `noindex`, a changed canonical, a lost title, content that moved out of the raw HTML, or a newly blocked crawler is a Blocker until explained.
3. Read Search Console: new indexing errors, pages losing clicks against the same period last year, queries falling out of the top ten.
4. Check open findings: fixed, still open, or regressed.
5. Report only what changed, what it means and what to do. Update the baseline.

Run it after every deploy that touches templates, routing, the content system or the firewall, and monthly otherwise.

## Judging whether a change worked

- Record the date and the pages changed.
- Wait for a recrawl (days for a busy page, weeks for a quiet one) and at least 28 days of data before judging.
- Compare the changed pages with the same period before and with the same weeks last year, and with pages left alone.
- Seasonality, Google updates and other releases move numbers too. Say what else changed. Do not claim a result the data cannot support.

## What to report to a client

Plain words, in this order: what we did, what changed in clicks and enquiries on the pages that matter, what we learned, what is next. One chart of clicks for the money pages. No tool scores without an explanation of what they mean for the business.
