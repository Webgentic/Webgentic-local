# Launches, redesigns and migrations

Updated: 2026-12-29. Mode `launch`. This is where most search traffic is lost, and it is avoidable.

A migration is any change to URLs, domain, platform, templates or site structure. Treat a redesign as a migration even when the URLs are meant to stay the same: check that they did.

## Before: build the inventory

1. **List every URL that matters**, from all of: the XML sitemap, a crawl, Search Console's top pages for 16 months, analytics landing pages, pages with links from other sites, and paid campaign landing pages. Save as `url-inventory.csv` with clicks, links and type.
2. **Save a baseline** for the money pages and one page per template: title, h1, canonical, meta robots, structured data types, word count, internal links in, status. The checker's `--json` output is the baseline. Also export Search Console performance and index coverage.
3. **Map every old URL to one new URL** in `redirect-map.csv` (`old,new,reason`).
   - Like for like. The old page goes to the page that now does its job.
   - No match: the nearest parent category. Truly gone: let it 404 or 410.
   - Never send everything to the homepage. Google treats that as a soft 404.
   - One hop. Update old redirects to point at the new final URLs.
4. **Keep what worked.** Titles, headings, copy and internal links on pages that rank carry over unless there is a reason to change them. Change design and content in separate releases where you can, so a drop has one cause.

## Staging checks

Staging must be closed to search engines (password is best; `noindex` otherwise). Run the checker on staging and note that the `noindex` there is intended.

- Every template passes the fourteen MUSTs.
- Content, links and structured data are in the raw HTML.
- Canonicals point at the live domain's URLs, not staging's.
- Internal links are relative or use the live domain; none point at staging.
- The redirect map is loaded and tested against staging: each old URL gives one 301 or 308 to the mapped URL, which answers 200.
- A made-up URL answers 404.
- The new sitemap lists only the new canonical URLs.
- Analytics, Search Console verification, consent banner and conversion tracking are in place.
- hreflang, if used, is reciprocal on the new URLs.

## Launch day

In this order:

1. Release.
2. **Remove the staging block:** no `noindex`, no `Disallow: /`, no password on live. This is the most common fatal mistake. Check the header and the meta tag.
3. Test the redirect map against live: sample the top 100 URLs by clicks and every URL with outside links.
4. Run the checker on the money pages.
5. Submit the new sitemap in Search Console and Bing Webmaster Tools. For a domain change, use the Change of Address tool and keep the old domain's redirects for at least a year, in practice for good.
6. Fix internal links that go through a redirect.
7. Check the firewall and CDN are not refusing crawlers on the new stack.

## After

| When | Check |
|---|---|
| Day 1 | Server logs or CDN analytics: crawlers getting 200 and 301, not 404 or 5xx. Money pages still indexed |
| Week 1 | Search Console: page indexing errors, redirect errors, "not found" list. Fix and add missing redirects |
| Weeks 2 to 4 | Clicks and impressions for the money pages against the baseline. Some movement is normal; a steady fall on mapped pages means something is wrong |
| Month 3 | Old URLs mostly gone from the index; new ones in. Ask the most valuable linking sites to update their links |

Compare the after state with the baseline by page, not by site total. Report which pages moved and why.

## Rollback

Decide before launch what triggers a rollback (for example: money pages returning errors, a `noindex` that cannot be removed quickly, a redirect loop) and how it is done. Keep the old site deployable for two weeks.

## Faults seen most often

- Staging `noindex` or robots block left on live.
- Redirects missing for old URLs that had links or traffic.
- Redirect chains through old rules.
- Canonicals pointing at staging or at the old domain.
- Content that was server-rendered now loaded by JavaScript.
- Titles and headings rewritten by the new theme's defaults.
- Internal links lost when navigation was simplified.
- Images moved with no redirects, losing image search traffic.
- Tracking missing, so the effect cannot be measured.
