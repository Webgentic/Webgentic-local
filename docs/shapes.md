# The shapes the parts share

This page is for people changing the code. When a request is large, the AI lists steps: the list is a
**job**, and each step makes its own draft. A step of a job, a change of a job and a check of a draft
each cross from the server to the window on the website (the code calls it the drawer). This page says
what each one holds, so the part that makes it and the part that shows it agree.

- Examples, all made up: `tests/fixtures/shapes/step.json`, `change.json`,
  `check.json`.
- The rules as a test: `php tests/run.php ShapesTest`.
- Every field in a table is required, and there are no others. To add one, change this page, the
  examples and the test in the same commit.
- A field with nothing to say is still there: `""`, `0`, or `null` where the table says so.

## A step of a plan

One part of a large job. Each step becomes one change, with its own review and Undo.

| Field | Type | Who writes it | Who reads it |
|---|---|---|---|
| `id` | whole number, 0 before Start | `jobOf()` in `JobTools.php` | the window, to start a step or leave it out |
| `title` | words, one line, 300 characters at most | the AI or a job in code, kept by `jobStart()` | the card, and the AI when it makes the step |
| `state` | one of the seven below | `stepNow()`; the window before Start | the card |
| `change_id` | whole number, 0 for no draft | `jobOf()` | Undo and the review |
| `after` | whole number, 0 for none | the AI's list or a job in code, kept by `jobStart()`; `refuseSharedFile()` | `nextStep()` and `stepOfTurn()` in `JobTools.php`: see below |

`title` is what the step will do. `change_id` is its draft, and stays its change once published.
`after` is the place of the step that has to be on the site, or left out, before this one is made.
The AI's own list is a chain: `after` is the step before. A job written in code may say 0, for steps
that do not build on one another.

**`next` and `ready` obey `after`**, and so does the server when a step is asked for. A step waits
while the step it needs, or one that step needs, is still to do, being made or a draft. A step with
`after` 0 waits for none, so a list can have several drafts waiting at once. A chain still has one
at a time.

- `next` is the first step that can be made now, also while other drafts wait.
- `ready` says whether it may start by itself, and the window then starts it, unless a question about
  a step waits for an answer. It is false when a step it needs was discarded or undone, when it was
  tried already and made no draft, after the AI failed, and after the day's limit. It needs a press then.
- The server sets `after` as well. A step whose plan names a file or a page of another draft of the
  list that waits is refused, and needs that draft from then on. There is room for one link: where
  the step would lose the one it needed before, it keeps that one, and only a press starts it again.

| `state` | The words on the card | `change_id` |
|---|---|---|
| `todo` | To do | 0, or an attempt that came to nothing |
| `making` | Being made | 0, or the attempt before |
| `review` | Draft, waiting for you | the draft |
| `live` | Published | the change |
| `undone` | Undone | the change |
| `rejected` | Discarded | the change |
| `skipped` | Left out | 0, or the attempt before |

- "Left out" is the state `skipped`, before Start and after it.
- Before Start a step has this shape too, with `id` 0, `change_id` 0, and `todo` (ticked) or
  `skipped` (not ticked).
- `left_out` on `POST /api/jobs`, a list of positions counted from 1. `steps` is still a
  list of words, with every step in it. The server drops a blank step, so never send one: it would
  move the positions after it.
- `pages` and `after` on `POST /api/jobs`, two lists beside `steps` and in the same order.
  `pages` holds the page each step is about: words that start with one `/`, with no backslash, no
  `//` anywhere, no line break and no `/./` or `/../`. Anything else is kept as `""`.
  `after` holds positions counted from 1, 0 for none and `null` for the step before. One that is not
  before its own step is refused. Without `after` the whole list is a chain.
- `known_job` on `POST /api/jobs`, the `id` of the list the person is shown, or 0 when they
  are shown none or it is stopped. Start stops that list and puts the new one in its place. When the
  conversation has any other list that is not stopped, Start is refused, also when every step of that
  list is done: it may have been started in another tab. Without `known_job` it is read as 0. Start is
  refused as well while a request is running in the conversation. A refused Start keeps no list and
  stops none.
- Stopped is a fact about the list, not a step: `stopped` stands beside `steps`, `next` and `ready`.
- `from` is the position, from 1, of the step "Carry on" makes first in a stopped list. It is found by
  the rule of `next`, so a step that has a draft, is published, discarded, undone or left out is never
  it. It is 0 in a list that is not stopped, and when a draft has to be decided on first.
- `carry_on` on `GET /api/conversations` is the conversation this person used last, when its list was
  stopped, or left by a closed browser, with steps still to make; else 0. A browser that remembers no
  conversation opens it. Nothing starts there before "Carry on" is pressed.

**A plan may be in groups.** The AI writes a line before the steps of each group, in its `STEPS:`
list: `GROUP: <name> | <why it matters>`, the group that matters most first. `parsePlan()` gives
`groups` (a list of `{ name, why }`, 80 and 200 characters at most) and `groupOf` (the group of each
step, from 1; 0 for none) beside `steps`. `groupsOf()` in `plan.js` says whether the list is in
groups: two or more, every step in one, each group with a step, the steps of a group together.
Anything else is a plain list. Before Start a step of such a plan carries `group`, the place of its
group from 1, and `after` 0: it needs no other step, so its draft is made while others wait. A group
that is not ticked is its steps in `left_out`. The server keeps no group: `POST /api/jobs` is as it
was, and after Start the card reads the groups from the AI's reply again. The rules of a step still
hold: a list of more than 10 steps is refused whole, with the reason, and a step whose plan names a
file or a page of a waiting draft is refused and needs that draft from then on.

**A plan may ask one thing before Start.** The plan given to `showPlan()` can carry `ask` (optional):
`{ label, before, after }`. It is one box above Start, marked optional. Its words go into each step's
request between `before` and `after`, 1,000 characters at most, and an empty box leaves the request
as it was. The card draws it, and nothing in the product passes one at present.

`ask.like` (optional): `{ label, choices: [{ id, name }] }`. One choice under the box. The chosen
number goes on the page of each step, as `&like=12`.

## A change of a job

One step of a job that has a draft, or had one. It is the same thing on the plan, on the draft card,
in Next and Back, at Publish and at Undo.

| Field | Type | Who writes it | Who reads it |
|---|---|---|---|
| `id` | whole number from 1: the step's own `id` | `jobOf()` in `JobTools.php` | everyone; the only thing to remember across a reload |
| `job` | whole number from 1: the list's `id` | `jobOf()` | `POST /api/jobs/<job>` |
| `step` | whole number from 1: the step's place in the plan | `jobOf()`, from `job_steps.position` | the card, the bar |
| `page` | words, starts with `/`, or `""` | `jobStart()`, sent with Start | Next and Back across pages |
| `change_id` | whole number from 1: the draft of the moment | `jobOf()` | Publish, Discard, Undo, the preview |
| `state` | one of the five below | `jobOf()` | the card, the bar, the list |

| `state` | When | The step's state | The words |
|---|---|---|---|
| `waiting` | a draft nobody has decided on | `review` | Draft, waiting for you |
| `kept` | a draft the owner ticked to publish. **Not published** | `review` | Kept, not published yet |
| `dropped` | discarded | `rejected` | Discarded |
| `published` | on the site | `live` | Published |
| `undone` | taken back | `undone` | Undone |

- **Remember `id`, never `change_id`.** The draft becomes another one with "Ask for a change", "Make
  it again" and "Publish again". The step stays. Look `change_id` up last, when a request is sent.
- The list is `changes`, beside `steps`, in the order of the plan. A decided change stays in it, so
  "2 of 5" does not become "2 of 4" when one is published.
- A step that is `todo`, `making` or `skipped` is not a change: it is in `steps` and not in
  `changes`. So `step` can miss a number, and a change that was discarded or undone goes away while
  its step is being made again. During "Ask for a change" the old draft stays until the new one is ready.
- `kept` is a mark and nothing else: `do: 'keep'` and `do: 'unkeep'` with `step_id` on
  `POST /api/jobs/<job>`, refused unless the step is in `review`. `keep` also sends `change_id`, the
  draft the person is looking at, and is refused when the step's draft is another one: a tab may still
  show the one before. `unkeep` needs no `change_id`. The mark goes back to `waiting` when the draft is
  another one or was edited by hand: somebody kept the words they read.
- `page` is `""` for a step that is for the whole site, and for every step the AI wrote. It is not
  guessed.
- Only the newest list of a conversation is sent. A draft of an older list, or one made outside a
  job, is not a change of a job.

## A check

One check of one file of a draft. The rows are kept in `changes.checks` and reach the window in order.

| Field | Type | Who writes it | Who reads it |
|---|---|---|---|
| `path` | words: the file, or `""` for the whole draft | the check | the card, the receipt |
| `kind` | words, from the list below | the check | the card, to choose its words |
| `status` | `passed`, `failed`, `skipped` or `caution` | the check | the card, the receipt, Publish |
| `line` | whole number from 1, or `null`; always `null` for `passed` and `skipped` | the check | the card, the receipt |
| `message` | words, never empty | the check | the card, the receipt |

- `kind` is the check's name. `status` says whether it ran, and `message` says what it found.
- **Did it run?** `passed`: it ran and found nothing. `failed`: it ran, and Publish is refused.
  `caution`: it ran and has a hint. `skipped`: **it did not run.** One exception: a caution of kind
  `unread` means the security rules did not read that script. Never count either as passed.
- No row means nobody knows. A draft from before a check existed has no row for it. Say nothing.
- Only a caution may have an empty `path`. Any other row names its file, one row for each file.
- A check writes `passed` for a file only when it has nothing else to say about that file.
- New rows go at the end of the list: the first rows are read as the ones that matter.
- A deleted file gets no `secrets` row: there is no new text to read.
- `security` is `passed` only when the rules know nothing against the whole file. An old fault the
  draft leaves alone means no `passed` row for that file.

| `kind` | The check |
|---|---|
| `php`, `json`, `xml`, `css`, `js`, `twig` | the file can be read without errors |
| `security`, `unsure`, `unread` | the security rules: found, cannot tell, did not read |
| `secrets` | the scan for passwords and keys, one `passed` row for each file whose changed lines it read |
| `code`, `debug`, `size`, `impact`, `asset`, `media`, `update`, `a11y`, `length` | hints, always `caution` |
| `ask-robots`, `ask-training`, `ask-noindex`, `ask-canonical`, `ask-language`, `ask-redirect`, `ask-address`, `ask-many`, `ask-facts` | always `caution`: Publish is refused until the person says yes to that kind by name (`yes` in the request) and to this very draft (`print`, as `change.show` gave it) |
| `unfinished` | always `failed`: the draft puts a `TO CONFIRM:` on the site |

The `ask-` rows and `unfinished` are worked out from the draft each time it is shown or published
(`src/Seo/AskFirst.php`). The ones kept with the draft are a record of when it was made.

The rules and the scan report only what they find, so `src/Change/CheckRecord.php` writes the
`passed` rows: `security` for each file the rules read and had nothing to say about, `secrets` for
each file whose changed lines the scan read. The scan never writes `failed`: a draft with a secret in
it is refused before it has any rows. A picture has no text, so it gets no `secrets` row.

A step's page may end in `#product-<number>`: that step is for this one product. `changes[].page` is given without it.

## A plan the server keeps

This is not the list of steps of a job above. The server keeps this one, and makes its drafts itself.

`plan.show` (and `take`, `run`, `stop`) give a plan the server keeps and makes itself
(`src/Bridge/PlanTools.php`). `plan.js` draws it as a card. The AI names the groups, never each item
(`src/Plan/PlanReply.php`); `ALL: <check>` takes what a check in code found (`src/Plan/Checks.php`).
The window reads and works it at `GET` and `POST /api/plans/{id}`, and `bin/wgl-plan` makes the drafts
with every browser shut.

| Field | What it is |
|---|---|
| `id`, `title` | the plan |
| `you[]` | `what`, `where`: what only the owner can do |
| `state` | `ready`, `running`, `stopped` or `done` |
| `note` | why it stopped, or what was refused, else empty |
| `total`, `counts` | items in all, and how many in each state |
| `groups[]` | `id`, `name`, `why`, `off` (why it comes unticked), `ticked`, `stopped`, `state`, `total`, `ready`, `live`, `failed`, `counts`, `items[]` (the first 5; all of them when `group_id` is given) |
| `items[]` | `id`, `ref` (`product/12/content`), `label`, `line`, `state`, `why`, `change_id` (0 until made) |

An item is `todo`, `making`, `failed` or `left_out`; once made it is what its change is:
`review`, `live`, `undone` or `rejected`. `plan.publish` gives `published`, `held`
(`change_id`, `why`), `more`, `next` and `plan`; `plan.undo` gives `undone`, `held`, `more`,
`next` and `plan`. Both try `most` drafts in a call (10 unless said; 3 from the window), held ones included.
While `more` is over 0, call again with `after` set to `next`.
