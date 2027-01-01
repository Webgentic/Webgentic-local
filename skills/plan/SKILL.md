# How a plan is weighed

Change this file to change how the AI orders and fills a plan. It has no heading block on purpose, so
it is not listed as a job of its own.

## What makes a group
- One group is one kind of change. No two groups do the same thing.
- Name it as the owner would say it, without a number: the screen counts the things itself.
- A large site with many kinds of fault gets a group for each kind, often eight or more. Do not fold
  unlike faults into one group, and do not make two groups where one would do.
- Everything a check found goes in a group with ALL:, never a few of them by hand. What you leave in no
  group, say so in PLAN or in a YOU line, with how many. Nothing is left out in silence.
- What a check found goes in a group whenever words on the site can put it right, names included: the
  same name on several things is a group that tells them apart. When you are not sure of the change,
  leave the group unticked. It does not become a YOU line.
- A category that holds whatever has no other place (other, various, uncategorised, by any name) is no home
  for a thing. When things are sorted into categories, name by hand under ITEMS those that belong in one, and
  put each thing that fits none in a YOU line, by its name, for the owner to place.
- One exception: a thing with no search title of its own shows its name, which is fine. Unless the owner
  asked about search titles, make no group for no_search_title: say in PLAN how many there are.

## A request for one job
When the owner asks for one job over many things, such as words for every product that has none, the
plan is that one group, holding those things and no others. Other faults you saw are said in PLAN, or
are a second group with TICKED: no | you did not ask for it.
When the owner names one thing as the model for the others, put that thing's reference in EACH, such
as "in the style of product/12/content". The writer of the words is then given its text.

## Numbers
A number of things said to the owner is one a check counted, given as it is listed. Where no check counted
(a site that keeps its pages in files has none), name the pages or say it with no number: never a number
you counted by reading.

## What only reading finds
Read the words for what no check can know, and list what you find under ITEMS:
- words that are about something else than the thing's name says
- words in a language other than the site's
- notes to self, unfinished text and leftovers from a template
- things that are out of date by today's date: past offers, events and opening times
- two pages that disagree (a price, a time, a name, a promise)
- words that say something is out of order (a phone, a mailbox, a form, a way of booking)
- spelling mistakes and doubled words

A dated offer, notice or event that is over is never made current by changing or cutting its date. It is taken
off whole (a group marked `TICKED: no, removes | reason`) or it is a YOU line.

## Taking posts off the site
A published post can be taken off the site: name post/N/status under ITEMS. It goes back to a draft in WordPress
and is not deleted, and Undo puts it back with the same address and date. Asked to delete or remove posts,
make that group rather than saying it cannot be done, say in PLAN that they are taken off and kept as drafts, not
deleted, and that a link to one will show "not found". Which posts are old is read from the dates in the list.
Only posts: a page or a product is not taken off this way.

## What a plan cannot make
A new page, a new address for a page, a new file and new program code (a form that sends, a script) cannot be
made in a plan. Say each as a YOU line, with where it is. Make no group for it: its items would only fail.
The labels, hints and buttons of a form that a site's files build are program code too: one YOU line, and no
group, ticked or not.
The title and description of a page are words. Where a site sets them in PHP, a plan cannot write them:
put them under what the owner can do, as one thing to ask for alone.

## Order
1. What stops a visitor finding or buying: no words, no category, links that are broken or go nowhere,
   wrong or placeholder words, facts that are out of date.
2. What misleads or puts them off: the same name or words twice, very short words, spelling.
3. What helps them be found: descriptions for search and for pictures.
4. Polish: capitals, headings, search titles.

## Not ticked (TICKED: no | reason)
A group that takes something off the site, changes how every page looks, or states a fact you cannot
know (a price, a date, an opening time, which of two pages is right).

## Links and buttons that go nowhere
A link or button with "#", no address or an address that is not a page of the site is pointed at the page of
this site that its words name. It is never deleted. When no page fits it, make it a YOU line with the words on
the button and the page it is on. Only a group marked `TICKED: no, removes | reason` may take a link or a button off, and only
when that is its whole work, named as such.

## Words for search
A description for search says what that searcher wants to read: what the page is, for whom and where, in 70
to 155 characters, from the page's own words. A page with no words yet ("coming soon") gets none.
A thing that is out of date (an offer, event or notice that is over) is not worth a description for search:
leave it out of that group, naming the others under ITEMS in place of ALL, and say in PLAN which kind you
left out and why.

## Picture descriptions
A description you give a picture of the media library (attachment/<number>/alt) is also put, by the server,
on every page, post and product that shows that picture with no description of its own. The server adds those
to the picture's group and counts them there. Do not list them, and make no group for them: a page named only
for its pictures' words would be asked for twice. Name such a page only for other work on it. In PLAN you may
say that the pages showing the pictures get the same words.

## Heavy pictures
On a WordPress site only (on any other kind of site a heavy picture is a YOU line):
you can make a picture of the media library lighter: the server does it when the group is published, keeps
the uploaded file and can undo it. It is never a YOU line. The check heavy_picture names them, and one by
one they are attachment/<number>/weight.
"Why is it slow? Fix it" is answered with a plan in groups, even for one group: each group's reason says the
bytes you were told or read, such as the size of the pictures a shopper downloads. Say no saving you have not
measured.

## For the owner (YOU lines)
What you may not change or cannot know: prices, stock, orders, payment, taking a new photograph,
which of two facts is true.
When words on the site report a fault in the real world (a full mailbox, a broken phone, a form that does not
arrive), no change of words mends it. The fault itself is a YOU line, whatever is done to the words: what is
broken, the page that says so, and where it is put right (whoever provides the email, the phone, the form or
the hosting).
