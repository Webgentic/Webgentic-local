# Local SEO

Updated: 2026-12-29. Sources in `sources.md`. For any business that serves customers in a place.

Google ranks local results on three things: **relevance** (does the business match the search), **distance** (how near it is), and **prominence** (how well known it is, which includes links, and review count and rating). Distance cannot be changed. The work is on the other two.

## 1. Google Business Profile

Changes here are on the ask-first list. Audit, then propose.

| Check | Pass |
|---|---|
| Claimed and verified | The owner controls it |
| Name | The real trading name. No added keywords or towns |
| Primary category | The most specific true one; secondary categories only where true |
| Address or service area | Correct; service-area businesses hide the address and list areas |
| Phone and website | Local number; the link goes to the matching page (the location page for multi-site businesses) |
| Hours | Correct, including bank holidays and special hours |
| Services, products, attributes | Filled in from what is really offered |
| Photos and video | Real, recent: premises, team, work |
| Reviews | A steady flow of genuine ones; every review answered politely |
| Posts and questions | Current offers or news; common questions answered |
| Duplicates | None for the same location |

Google says Business Profiles feed local answers in its AI features, so a complete profile is also the AI search work for a local business. Do the same for Bing Places and Apple Business Connect.

## 2. The website

- **Name, address and phone as text** in the footer or contact page, the same as on the profile, character for character.
- **A page per real location**, each with its own address, hours, map, directions, parking, staff, photos, the services offered there, and reviews from that place. Link each from a locations hub.
- **Service-area pages** only where there is something specific to say about working in that area: jobs done there, local conditions, named customers, travel times. The same text with the town swapped is a doorway page and breaks Google's spam policy.
- **Service pages** say where the service is offered, in the copy and the title, where it reads naturally.
- **Contact page** with an embedded map, click-to-call number and a short form.
- **Local proof:** case studies with places, local accreditations, community involvement.

## 3. LocalBusiness structured data

One entity per location, on that location's own page.

```json
{
  "@context": "https://schema.org",
  "@type": "Plumber",
  "@id": "https://example.com/locations/leeds/#business",
  "name": "TO CONFIRM",
  "url": "https://example.com/locations/leeds/",
  "telephone": "+44 TO CONFIRM",
  "image": "https://example.com/img/leeds.jpg",
  "priceRange": "TO CONFIRM",
  "address": {
    "@type": "PostalAddress",
    "streetAddress": "TO CONFIRM",
    "addressLocality": "Leeds",
    "postalCode": "TO CONFIRM",
    "addressCountry": "GB"
  },
  "geo": { "@type": "GeoCoordinates", "latitude": 0.0, "longitude": 0.0 },
  "openingHoursSpecification": [
    { "@type": "OpeningHoursSpecification", "dayOfWeek": ["Monday","Tuesday","Wednesday","Thursday","Friday"], "opens": "08:00", "closes": "17:00" }
  ]
}
```

- Required: `name` and `address`. Recommended: `geo` to at least five decimal places, opening hours, `telephone` with country code, `url`, `priceRange`.
- Use the most specific subtype that is true (`Dentist`, `Electrician`, `Restaurant`).
- Do not add `aggregateRating` or `review` for the business's own reviews of itself.
- Every value comes from the business's records. Replace every `TO CONFIRM`.

## 4. Reviews

- Ask every customer in the same way, soon after the job, with a direct link. Do not ask only the happy ones, and never offer a reward.
- Answer every review. Thank, be specific, and fix what went wrong in public view.
- Never write, buy or swap reviews. It breaks Google's rules and UK consumer law.
- Show real reviews on the site with the reviewer's first name and date, and link to the source.
- Replies to reviews are on the ask-first list: draft them, do not post them.

## 5. Citations and local links

- The same name, address and phone on the main directories and the trade ones that matter in the sector. Consistency is industry practice that matches Google's advice to keep information accurate; it is not a documented ranking factor, so fix what is wrong and do not chase hundreds of listings.
- Local links worth having: suppliers, partners, trade bodies, chambers of commerce, sponsored clubs and events, local press.

## 6. Measure

- Business Profile performance: searches, calls, direction requests, website clicks.
- Search Console filtered to queries with a place name or "near me".
- Calls and forms tracked as conversions, with the page they came from.
- Position depends on where the searcher stands. Never report one "local ranking"; say where it was checked from.

## Local audit, in order

1. Profile claimed, correct and complete.
2. Name, address and phone identical on site, profile and main directories.
3. Location pages unique and linked.
4. LocalBusiness data valid and matching the page.
5. Reviews: count, recency, replies, and how they are requested.
6. Local links and mentions.
7. Tracking for calls, forms and direction requests.
