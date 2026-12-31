# One job at a time: how the interface is designed

Read this before changing anything a person sees. These are the rules the window on the website,
the bar on the page and Settings are built to, and the test a new control has to pass. Change this
file in the same commit as the code it allows, and say why in the commit message.

## The window

On the website, Webgentic is one window. The code calls it the drawer or the dock. Closed, it is one
button, **Edit with AI**, which says whether a request is running, ready or stopped, or how many
drafts wait. The same interface also opens as a full page of its own.

**People choose where it stands.** It opens in the bottom right corner, most of the screen tall. It is
dragged by the line at its top or the free part of its head, and pulled bigger or smaller at any edge
or corner. A button in its head has the four places people ask for:

| Place | What it is |
|---|---|
| Left, Right | At that side, as tall as the screen. On a wide screen the page moves over, unless **Keep the page beside Webgentic** is off in Settings |
| Corner | Where and as big as it opened the first time. A double press on the line at the top does the same |
| Small | The least it needs, in the corner |

Dragged to the left or right edge of the screen it goes to that side, and a blue outline shows it before the
pointer lets go. It keeps its place on every page and is always whole on the screen. With the keyboard, the
arrow keys move it from its head and Shift with an arrow key changes its size.

**How tall it is.** Until somebody gives it a height it is as tall as what it shows, and while a request runs it
draws in to one line saying what is being done, with Stop. At a side, or once somebody gave it a height, that
height stays, and what is in it scrolls. A report makes it wide, over the page, and the large before and after
stands in the middle of the page; it goes back to its place after either. On a phone it takes the width of
the screen, and only its height can be pulled.

## The measure

A change to the interface is simpler only if a person has fewer decisions to make, fewer words to
read before acting, fewer presses to the result or less to remember, counted together, and with no
new way to make a mistake. Nothing a person could do before may lose its way in. An emptier screen
is not the measure, and a tidier place that costs a job one more press is not simpler.

## The moments

The window is in one moment at a time. Each has one job, and the screen is built round that job.

| Moment | The job | The one main thing on screen |
|---|---|---|
| Ask | Say what should change | The message box, above it at most three things worth doing next |
| Wait | Know it is working, be able to stop | One line of progress, and Stop |
| Decide | See the draft, then publish or discard it | The draft card: what changed, two buttons |
| Done | Know it is published, be able to take it back | One line, and Undo |
| Change by hand | Type on the page, or point at a part of it | The page itself; the window steps back |
| Look back | Find an earlier change, undo or reopen it | History |
| Stuck | Know what went wrong and the one way on | The reason, and one button |
| Set up | Change how Webgentic works (rare) | Settings, a short list of named parts |
| Follow a plan | Watch a big job go step by step, be able to stop | The steps, what the list waits for, and Stop |
| Read a report | See what was found, start a fix | The findings, each with one button |

## Three fixed places

1. **Top: where am I.** History at the left, the W or the name of the open view in the middle, where
   the window stands, Menu and Close at the right.
2. **Middle: the one thing.** In Decide, a single card: a picture of before and after, what changed
   in words, what was checked, then Discard and Publish side by side, and More.
3. **Bottom: what next.** The message box, always in the same place, with its tools. A tool is there only when it
   can be used: **Image** where a key is connected, **Dictate** where the browser can listen, **Saved** once something is saved.

Things do not move between moments, so nobody looks for them twice.

## The rules

1. **One job per moment.** What does not serve this moment's job leaves the surface. Rule 4 says
   where it goes.
2. **The page is the preview.** The website is behind the window or beside it, never pushed or covered
   more than the person or the moment needs. Do not say in a sentence what the page or a small picture shows. Say in words
   only what they cannot: that a draft is private, that part of it shows only once published, or
   the same new words on several pages.
3. **Say each thing once.** The plan, the reply and the draft card do not list the same changes
   three times. The exception is a fact that stops a mistake: it is said where the decision is.
4. **Every function keeps a named way in.** On the surface: what this moment needs every time. One
   press away, in a menu with words: what is needed sometimes. In Settings: what is set once. An
   icon stands alone only for Close, Back, Send and where the window stands. Find anything (Ctrl K) reaches all of it. An
   entry with nothing behind it is not shown.
5. **One name for one thing.** Draft (made, not public), Published, Undone, Discarded. Publish and
   Discard are the two decisions. The same words in the header, the card, History and the page bar.
6. **Say once what was checked; be loud only when a check fails.** The draft card carries one line
   of six words at most ("Checked: safe, fast, readable") that opens for detail. A check is named
   only when it ran, and "safe" only when the security rules read the whole file and know nothing
   against it. A failure takes the line's place and says what to do. What could not be read is said
   as that, never as "nothing there".
7. **Words must earn their place.** A sentence stays if it changes what the person does next or
   stops a mistake. A first-time explanation steps aside once the person has done the thing. A
   button says what it will do: "Do 2 of 3 groups", "Carry on from step 5".
8. **Safety stays.** Nothing goes live without Publish. Undo follows every publish. Discard is the
   only control that throws a draft away, and it says so. Closing the window or stopping a preview
   keeps the draft. What can take a page out of search needs its own tick before Publish.
9. **Automate only what cannot go wrong.** The system decides when the intent is plain and the
   result can be undone. It never guesses whether a message changes the draft or starts something
   new: the line above the message box says which, with one press to switch.
10. **Nothing is taken from the person.** A Fix never replaces words typed in the message box. The
    next draft does not open over typing. The page moves only when asked, and asks before a filled
    form or an attached file would be lost. Focus never lands on Stop.

## Plans and reports

- **A plan is read before it starts.** Steps, or groups of them, each have a tick. A step needs
  another only when it builds on it or shares its file; the others are made while drafts wait.
- **A list says what it waits for**, with a button to review that draft.
- **A report reads from the top**: one sentence to know, then how many things and how urgent, then
  what to do, most serious first (Do first, Worth doing, When you can). A finding is a title a
  visitor would say, what it costs, a few figures and one button. Evidence is in a fold.
- **A fix is offered for what can be done.** Where Webgentic cannot do it, the finding says where
  the owner can. Where it lacks a fact only the owner has, it asks for it first.
- **A check at work never holds the person there.** It shows one line of what it is doing.

## The test for every element

Ask in this order and stop at the first yes.

1. Is it needed for this moment's job, every time? **Keep** it on the surface.
2. Can the system decide it safely (rule 9)? **Automate** it and remove the control.
3. Can the page or a small picture show it? **Transform** the words into that.
4. Is it needed sometimes? **Tuck** it into More, the Menu or Settings, under a name a person would
   look for, two presses away at most.
5. None of these: **Cut** it, and say so in the changelog.

## Simple and Detailed

Simple is the default and follows every rule above. Detailed is for a developer: it adds file names,
the code, what was checked and the copy tools to the same layout, and changes nothing else.

## Proving a change

- Count, before and after, for the journeys that matter (ask and publish, edit by hand and publish,
  undo): presses, controls on screen at the decision, and words on screen at the decision.
- Walk the list of every function, pressing its way in. `tests/Integration/SimpleInterfaceTest.php`
  holds the structure: the header, the Menu, the tools of the message box, the parts of Settings,
  every id a script looks up, and the words that must not come back.
- Look at it on a phone and with the keyboard alone.
- The scripts are edited in `resources/`, then joined with `php resources/join.php`.

## How it looks

- **Paper and rules.** Warm paper, a strong headline, straight hairlines between things. No coloured
  edges, no badges, no tinted icon tiles, no box inside a box. White surfaces are for what you type
  in, what you press and what opens over the paper.
- **One solid button on a screen**: the thing this moment is for. Everything else is words.
- **One typeface, Inter**, in few sizes. It is served by the product itself; nothing is fetched
  from another website.
- **Movement says where a thing came from**, lasts half a second or less (the comparison and the
  light over a page just published take one second, once), holds nothing up, and stops for people
  who ask for less motion. The ring of light is only for the AI at work and for a publish.
- **A chat is bubbles.** What the person asked is at the right in deep blue, what came back is at
  the left on white, and a draft is a picture in a bubble. Nothing inside a bubble has its own box.
- **No word alone on the last line** of a heading: `text-wrap: balance`.
