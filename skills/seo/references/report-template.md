# Report template

Updated: 2026-12-29. Copy the structure; write it in plain words for a business owner. Answer first, short sentences, no jargon without a five-word explanation.

```markdown
# SEO and AI search: <site> (<date>, <mode>)

**Verdict:** <one sentence. What is holding the site back, or that nothing is.>

## Do these first
1. <action> - <what it unblocks, in business terms> - <who> - <needs a yes? yes/no>
2. ...
3. ...

## Scorecard
Overall: <n>/100 (<band>). <Cap applied, if any. Areas not measured.>

| Area | Score | What decided it |
|---|---|---|
| Crawl and index | | |
| Rendering and experience | | |
| Content and on-page | | |
| Internal links and structure | | |
| Entity and structured data | | |
| Authority and local presence | | |
| AI search readiness | | |

## What was checked
Pages: <money pages and templates>. Data used: <sources>. Sample: <n URLs>.

## Findings

### Blockers
#### B1. <issue in plain words>
- **Evidence:** <URL, what it returned, or file and line>
- **Why it matters:** <one sentence>
- **Fix:** <smallest change, where>
- **Confidence:** Confirmed | Likely | Hypothesis
- **Verify:** <the check that will show it is fixed>
- **Status:** fixed in this run | needs a yes | planned

### High
...
### Medium
...
### Low (tidy-up, after everything above)
- <one line each>

## Changed in this run
| Change | Where | Before | After | Re-checked |
|---|---|---|---|---|

## Needs a decision
- <the change, the evidence, the risk of doing it and of not doing it>

## To confirm (facts we would not guess)
- <fact needed, where it will be used>

## Unknowns
- <what could not be measured and what is needed to measure it>

## Next check
<date and what will be compared with this baseline>
```

## findings.json

```json
[
  {
    "id": "B1",
    "gate": "index",
    "tier": "blocker",
    "confidence": "confirmed",
    "url": "https://example.com/services/",
    "issue": "The services page tells search engines not to index it",
    "evidence": "meta robots: noindex, follow (fetched 2026-12-29)",
    "why": "The main sales page cannot appear in search or in AI answers",
    "fix": "Remove noindex in the page's SEO settings",
    "verify": "The checker finds no noindex; URL Inspection shows indexing allowed",
    "needs_yes": true,
    "status": "open"
  }
]
```

`gate` is one of crawl, index, render, relevance, experience, entity, authority, measure. `tier` is blocker, high, medium or low. `status` is open, fixed, waiting, accepted or regressed.

## Rules for the writing

- Lead with the verdict and the three actions. The score comes after.
- Each finding's "why it matters" is about customers and enquiries, not about search engines.
- No finding without evidence. No number without its source and date.
- Say what was not checked.
- Never promise a position, a traffic figure or a date.
