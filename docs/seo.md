# Being found: the SEO check

Can people find this website, in a search engine and in the answers of an AI assistant, and what
is in the way? The SEO check reads the site the way a crawler does and says so, with the proof
beside every fault.

The check needs no AI and it changes nothing on the site. A fix is a request like any other: a plan,
a draft that only you can see, and your Publish. For what can take a page out of search, Publish
waits for a yes to exactly that: see [What needs your yes](#what-needs-your-yes).

## Run it

You can ask in the chat: "write a better title for this page", "why does Google not show us?". A
request about being found is given the rules in [skills/seo](../skills/seo/SKILL.md), and any other
is not. **Menu**, **Improve**, **SEO** has the AI review the site, with these checks' results in front
of it: that one needs the AI.

On the server:

```
php bin/wgl seo audit                    the site: the home page, the pages you check after a
                                         publish, and up to twenty more from the sitemap
php bin/wgl seo audit --main /shop,/prices   the same, with the pages that matter most named here
php bin/wgl seo page /prices             one page
php bin/wgl seo monitor                  the pages of the last report again, and what changed
php bin/wgl seo                          the newest report of the site in short
```

A check every month is `php bin/wgl seo monitor` in cron. `--json` is for a
script. It exits
0 when the site was read, whatever was found, and 2 when it could not be.

The pages that matter most are the home page and the ones under "Pages to check after publishing" in
Settings. A
fault on one of them weighs more than the same fault elsewhere.

## What you get

A folder of its own for each run, under `seo/` in the data folder. No run writes over another:

```
2026-12-29-audit-site/
  report.md          the verdict in one sentence, what to do first, the scorecard, every finding
                     with its evidence, what needs your decision, and what was not measured
  findings.json      the same findings for a program, and for the next check
  evidence/          the report for a program, what the pages said, every check with its result,
                     and robots.txt as it was
```

A finding in `findings.json`:

| Field | What it holds |
|---|---|
| `id` | B1, H1, M1, L1: its number in this report |
| `check` | which check found it. The same one next month is the same finding |
| `gate` | crawl, index, render, relevance, experience, entity, authority or measure |
| `tier` | blocker, high, medium or low |
| `confidence` | confirmed (it was seen), likely (one check is missing) or hypothesis |
| `url`, `urls` | the page that matters most, and every page it was seen on |
| `issue`, `evidence`, `why`, `fix`, `verify` | in plain words |
| `needs_yes` | the fix is on the list below of things only you decide |
| `who` | `draft` when it can be written as a draft, `host` when it is set on the server or in the CMS |
| `status` | open, fixed, waiting, accepted or regressed (it was put right and came back) |

The scorecard is for holding one report against the next. It promises no position and no visits.
An area nobody could look at is left out of the number and named. A page that matters and cannot
be opened or listed holds the whole score at 20, one that is empty in its own HTML at 40, and
made-up addresses that answer as if they existed at 60.

## What it never does

- **Report without evidence.** A finding is made with what was seen, or it is not made: the
  program refuses to build one without.
- **Guess.** What could not be looked at is under "Not measured", never counted as a pass.
  Positions, visits, real visitors' loading times, links from other sites and reviews are always
  there, because reading your site cannot tell them.
- **Invent a fact.** When the structured data states a price, a rating, a phone number or an
  address that the page does not show, the report asks you which is right, under "To confirm".
- **Call your decisions faults.** Keeping AI training crawlers out is yours to decide, and is
  only mentioned.
- **Ask another website anything.** It opens this site's own address and nothing else. A
  redirect that leaves the site is written down and not followed.

## What needs your yes

It will not publish one of these without your yes to exactly that, whoever made the draft and
whatever it was asked for:

- anything in `robots.txt`, or in the file that makes it, beyond one more line that names a sitemap
- letting AI training crawlers in or keeping them out
- adding or taking away a `noindex`, and changing a canonical link
- a redirect, in code or in the rules of your server or host (`.htaccess`, `web.config`, nginx,
  `_redirects`, `netlify.toml`, `vercel.json`), a changed address, or a page that is taken away
- the list of language versions (hreflang)
- new words by the AI on more than five pages or page files in one draft
- a price, a rating, a phone number, an address or another fact in structured data, written by the
  AI, that neither your live site's files nor your own request say. What the draft itself says does
  not count, so a rating the AI wrote on the page and in the data is asked

The draft then has a tick for each, with the exact lines under it: "Yes, change what search engines
may list. Adds: `<meta name="robots" content="noindex">`". Publish stays off until it is ticked, and
so does Publish later: at that time nobody is there to ask. Your yes is to the draft as you saw it.
When it is edited after that, also one that waits for its time, you are asked again. The server
checks all this when it publishes, so no other way in goes past it, and the audit log keeps who said
yes to what. Publishing several drafts at once leaves such a draft out. Undo is not
asked: it puts back what you had. A
pull request says in its text which of these it changes and in which file, because whoever merges it
is not asked by this product.

**A draft that puts `TO CONFIRM:` on your site is not published at all**, and not sent as a pull
request. That is what the AI writes where a fact is needed that your site does not say. Give it the
fact, or have the sentence taken out. One that is on your live page already does not stop a draft
that is about something else.

Everything else it may write in a draft without asking: a title, a description, a heading, alt text,
the size of a picture, a link between your pages, one more sitemap line in `robots.txt`, structured
data whose facts are on your site. You still read it and press Publish. Where a form sends a visitor
after its button is pressed is not a redirect of an address, and is not asked.

How it knows: the draft is held against what is live, line by line, with the conditions a line
stands under, the function a hook names and what a name in the same file is given. What it cannot tell
apart it asks. It does not run your code, so a value that comes from another file or from a setting in
the database can go by it. A fact the AI writes only in plain words, outside
structured data, is not looked for: that is yours to read before you publish. A firewall rule and a
setting in your CMS are not in a draft, so they are not asked here.

## How it reads

It asks for each page as a visitor who is not signed in, by a name that says what it is
(`Webgentic-Local-SEO`), and reads only the HTML the server sends. Most AI crawlers run no scripts,
so that is the page they get. What a script adds later is not seen, and a finding that depends on
it says "likely".

One page is also asked for under the names of eight crawlers, to see whether the server turns one
of them away. That shows a rule about names. A rule about network addresses shows only in the
server's or the CDN's logs.

A site that turns three pages away one after another is left alone: nothing more is asked of it, and
the report says how many pages were not read. The next monthly check is then held against the last
report that was whole, not against that one.

A fact in the structured data counts as shown when it stands anywhere among the page's words, or
behind a call link. That catches a price or a rating the page does not have. It does not prove that
the number on the page means the same thing.

## Where the rules come from

The checks, their weights and the rules for the AI are our own, in [skills/seo](../skills/seo/SKILL.md).
You can use that folder with another AI app too. They follow what the search engines and AI companies
publish. The whole list, with the studies and what is not confirmed, is in
[skills/seo/references/sources.md](../skills/seo/references/sources.md). The main ones:

- Google Search: [AI features and your site](https://developers.google.com/search/docs/fundamentals/ai-optimization-guide),
  [spam policies](https://developers.google.com/search/docs/essentials/spam-policies),
  [helpful content](https://developers.google.com/search/docs/fundamentals/creating-helpful-content),
  [structured data](https://developers.google.com/search/docs/appearance/structured-data/search-gallery),
  [titles](https://developers.google.com/search/docs/appearance/title-link),
  [robots.txt](https://developers.google.com/search/docs/crawling-indexing/robots/intro),
  [JavaScript](https://developers.google.com/search/docs/crawling-indexing/javascript/javascript-seo-basics),
  [its crawlers](https://developers.google.com/search/docs/crawling-indexing/google-common-crawlers)
- robots.txt itself: [RFC 9309](https://www.rfc-editor.org/rfc/rfc9309)
- Loading: [web.dev, Web Vitals](https://web.dev/articles/vitals)
- The AI crawlers: [OpenAI](https://developers.openai.com/api/docs/bots),
  [Anthropic](https://support.claude.com/en/articles/8896518),
  [Perplexity](https://docs.perplexity.ai/guides/bots),
  [Apple](https://support.apple.com/en-us/119829)

Those pages were read in December 2026. Crawler names and search features change: when a source and this program
disagree, the source is right, and an issue or a pull request is welcome.
