# Structured data and entity signals

Updated: 2026-12-29. Sources in `sources.md`. Gate 6 of the skill.

Structured data tells a search engine what a page is, in a form it need not guess at. It can make a page eligible for a richer result. It does not by itself raise rankings, and Google says no special schema is needed for AI answers.

## Rules

- **MUST** use JSON-LD in the server's HTML.
- **MUST** only mark up what is visible on the page, with the same values.
- **MUST NOT** invent a value. No rating, review count, price, hour or address unless it is on the page and true. Unknown values are left out or listed as `TO CONFIRM`.
- **MUST** check Google's search gallery before promising a rich result. "Valid schema.org" and "eligible in Google" are different things.
- **MUST** validate: the Rich Results Test for eligibility, the Schema Markup Validator for syntax, then Search Console's enhancement reports after release.
- **MUST NOT** mark up reviews of the business that the business itself collected and shows, to get stars. Google has not shown self-serving review stars for organisations and local businesses since 2019.
- **SHOULD** connect entities with `@id` so the organisation, site, page and author refer to each other.
- **AVOID** removing harmless existing markup just because it no longer earns a rich result. Leave it unless it is wrong.

## What Google supports now

Rich results exist for: Article, Breadcrumb, Carousel, Course list, Dataset (Dataset Search only), Discussion forum, Education Q&A, Employer aggregate rating, Event, Image metadata, Job posting, Local business, Math solver, Movie, Organization, Product (including merchant listings), Profile page, Q&A, Recipe, Review snippet, Software app, Speakable, Subscription and paywalled content, Vacation rental, Video.

**Retired, do not promise results from these:**

| Type | Status |
|---|---|
| FAQ | Rich results stopped on 7 May 2026. `FAQPage` markup is harmless and earns nothing in Google |
| HowTo | Retired in 2023 |
| Sitelinks search box | Retired November 2024 |
| Course info, estimated salary, learning video, special announcement, vehicle listing | Removed 9 September 2025 |
| Practice problems | Removed January 2026 |

Check the gallery again before relying on this list; it changes.

## What to use, by page

| Page | Types | Key properties |
|---|---|---|
| Every site, once (homepage) | `Organization` (or the `LocalBusiness` subtype), `WebSite` | `name`, `url`, `logo`, `sameAs` (real profiles), `contactPoint`; legal name and company number where relevant |
| Any deep page | `BreadcrumbList` | Matches the visible breadcrumb |
| A business with premises or a service area | Most specific `LocalBusiness` subtype | See `local.md` |
| Product | `Product` with `Offer` | `name`, `image`, `description`, `sku` or `gtin`, `brand`, `price`, `priceCurrency`, `availability`; shipping and returns for shops; `aggregateRating` only from genuine customer reviews shown on the page |
| Article, guide, news | `Article` or `BlogPosting` | `headline`, `image`, `datePublished`, `dateModified`, `author` as a `Person` with a profile URL |
| Author or team page | `ProfilePage` with `Person` | `name`, `jobTitle`, `sameAs`, `knowsAbout` |
| Event | `Event` | `name`, `startDate`, `location`, `offers` |
| Job | `JobPosting` | Remove the markup when the job closes |
| Video | `VideoObject` | `name`, `description`, `thumbnailUrl`, `uploadDate`, `duration` |
| Software | `SoftwareApplication` | `applicationCategory`, `offers`, `operatingSystem` |
| Service page | `Service` linked to the provider | No rich result; it clarifies the offer. Optional |

## A base to adapt

```json
{
  "@context": "https://schema.org",
  "@graph": [
    {
      "@type": "Organization",
      "@id": "https://example.com/#org",
      "name": "TO CONFIRM",
      "url": "https://example.com/",
      "logo": "https://example.com/logo.png",
      "sameAs": ["TO CONFIRM: real profile URLs only"]
    },
    {
      "@type": "WebSite",
      "@id": "https://example.com/#site",
      "url": "https://example.com/",
      "name": "TO CONFIRM",
      "publisher": { "@id": "https://example.com/#org" }
    }
  ]
}
```

Replace every `TO CONFIRM` from the business's own records before release. Never ship the placeholder.

## Entity consistency

Assistants and search engines build one picture of a business from many places. Make the picture agree.

- One name, one description, one category, one address and one phone number, used the same way on the site, the Business Profile, social profiles, directories and Companies House.
- An about page that says who runs the business, where, since when, with real people and contact details.
- `sameAs` lists only profiles the business owns.
- Authors have a page each, and the same name everywhere they write.

## Common faults

- Markup added by JavaScript after load (invisible to crawlers that do not run it).
- Two plugins both writing `Organization` or `Product` data with different values.
- Prices or stock in the markup that differ from the page.
- `aggregateRating` with no reviews on the page.
- A JSON syntax error, which makes the whole block ignored.
- Dates without a time zone; relative image URLs.
