---
name: speed
description: Find why pages are slow for a real visitor on a phone, from a measured load in a browser and from the site's own code, and say what to change first.
metadata:
  title: Speed
  about: Why pages are slow for a visitor on a phone, measured in a real browser, and what to change first.
  icon: speed
  order: 40
  scope: both
  needs: look, measure, site
  pages: 4
  minutes: 4
---

# Speed

The pages were loaded in a real browser: a computer on a good line, and a phone on a slow 4G connection with a slower
processor. That load is one sample from this server. It shows causes well and is no average of real visitors: say so once,
in `unknowns`, and never in every finding.

## What the numbers mean

| Name in the facts | What the visitor feels | Good | Poor |
|---|---|---|---|
| `lcp` | The main picture or heading has appeared | up to 2,500 ms | over 4,000 ms |
| `fcp` | Something has appeared | up to 1,800 ms | over 3,000 ms |
| `cls` | Things jump while loading | up to 0.1 | over 0.25 |
| `tbt` | The page does not answer to a touch | up to 200 ms | over 600 ms |
| `ttfb` | The server has begun to answer | up to 800 ms | over 1,800 ms |

In what the owner reads, use the left meaning, never the short name: "The main photo appears after 6 seconds".

## How to find the cause

Start from the slowest thing a visitor waits for and work back. Do not list everything a tool could complain about.

1. **`lcp_element`**: what is it? If a picture: how heavy (`weight.heaviest`), how much larger than shown (`oversized`), is it
   lazy (it must not be), is it found late (a CSS background, a slider)? If words: which stylesheet or font holds them back?
2. **`ttfb` over 800 ms**: the server is slow to build the page. Look for a page cache in `site.json`, then for queries or remote
   calls in the templates that run on this page.
3. **`blocking` files**: scripts and stylesheets that hold back the first screen. Which plugin or template adds each one, and is it needed on this page?
4. **`tbt`**: which scripts? Third parties (chat, maps, tracking) are often the most of it.
5. **`cls_from`**: pictures with no width and height, fonts that swap, a banner that arrives late.
6. **Weight**: over about 2 MB on a phone is a lot. Which three files make most of it?

Read the template, stylesheet or plugin setting that causes it before you say what the fix is.

## What to report

- Causes, not symptoms: "The home page photo is 1.9 MB and shown at 390 pixels wide", with the wait it causes.
- What the change should give, as a range, only where the numbers support it. Otherwise say what will be better, with no number.
- Do not recommend a caching or optimising plugin as the first answer when one file causes the wait. Do not tell the owner to
  change host unless `ttfb` is poor on every page and the code gives no reason.
- One finding for one cause, even when it shows on several pages. List the pages in `evidence`.
- When every measured number is good, say the pages are fast, give at most three small findings, and stop.

A fix the AI editor can do in the theme (smaller pictures by using the sizes the site already has, `loading`, `width` and
`height`, a stylesheet or script only where needed, a font that swaps): `who` is `ai`. Server, caching, hosting, plugin
settings: `who` is `you`, with steps.
On a WordPress site, making a picture of the media library lighter is `ai` too: a plan in groups does it, with smaller copies beside
the uploaded file, and it can be undone.
