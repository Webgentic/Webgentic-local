# Threat model

What Webgentic Local is built to stop, how it does it, and what it leaves open. [SECURITY.md](../SECURITY.md)
has the short version and says how to report a problem.

Code comments point here by number (`T2`, `T11a`), so the numbers do not change. The threats are
grouped by subject, which puts some numbers out of order.

| Subject | Threats |
|---|---|
| Getting in | T1, T8, T6, T7, T13, T19, T16 |
| What the AI can reach | T2, T4, T4a, T18 |
| Other processes on the server | T5, T17, T14, T14a, T14c |
| Before Publish | T11, T11a, T4b, T14b, T10, T12 |
| After Publish | T3, T15 |
| The window on your website | T9 |

## Words used

- **Turn.** One request to the AI. It has a plan phase and an edit phase.
- **Daemon.** `bin/wgl-agentd`, the long-running process that runs turns and writes to the website.
- **Draft.** A change waiting for Publish. The AI edits a staging copy of the files, kept in
  `<data_dir>-stage`, outside the document root.
- **Guard.** `bin/wgl-guard`, a hook the Claude CLI runs before every tool call.
- **Claim code.** A one-time code printed by the installer. Whoever enters it first owns the install.
- **Owner.** The account made with the claim code. Other accounts are added by a command on the server.

## The three users

| User | Runs | Holds |
|---|---|---|
| `wgl-web` | the interface's PHP-FPM pool | `web.php` only: no pepper, no CMS secret, no database |
| `wgl-agent` | the daemon, the only service process that runs `claude` | the Claude sign-in, the database, `config.php` |
| your website's own user | your website's PHP | the website's own database credentials |

The web tier is the part a stranger can reach, so it holds as little as it can. It talks to the daemon
over a Unix socket (mode 0660, group `wgl-bridge`) using a fixed list of verbs, none of which carries a
shell string. A signed-in verb carries the browser's session token, and one that changes something
carries the CSRF token too. The daemon works out who is asking from the session, ignores any user id
sent with the request, and checks owner-only verbs itself. A client has ten seconds to send its whole
request and ten to take the reply.

On Apache there is one known limit. An `.htaccess` file can send a request to any PHP-FPM socket Apache
may open, so somebody who can already write your website's files can run PHP as `wgl-web` and read
`web.php`. That gives them the secret of the socket, not the Claude sign-in or the database. They can
also put a page of their own where the interface or the website's admin is and wait for a sign-in, as
with any sign-in on an address whose files they can write. Giving the interface its own address at
install avoids this.

## How a turn is contained

Claude runs as `claude --restricted` with an exact tool list: Read, Glob and Grep in the plan phase, and
those plus Edit and Write in the edit phase. It has no shell, no web tool, no sub-agent and no MCP
server. Four layers apply to every turn:

1. `--restricted` and `--tools` limit the CLI to those file tools, inside its working directory and the
   directories it is given.
2. Permission rules in the settings file deny the install's own files, the website's secret files and
   every edit to the live website.
3. The guard resolves the exact path of each tool call and checks it against rules written for that
   turn. It refuses a tool it does not know. A search may not name a secret file or a refused folder,
   and no path may start with `~`. In the edit phase it copies an allowed live file into the staging copy
   on first use.
4. The CLI treats a hook that crashes as "no objection". So before each turn the daemon runs the guard
   with one call it must refuse and one it must allow, and stops the turn if either answer is wrong.

A search of the whole website relies on the CLI's own read rules (layer 2), not on the guard.

The owner can limit how many requests each other account sends a day. A plan counts, and so does an
editing step asked for without one.

Settings, MCP config and rules files are written fresh for each turn and removed afterwards. The CLI
starts in its own process group, and Stop or the time limit ends it and everything it started.

---

## Getting in

### T1. A stranger finds the address

Somebody who finds the interface tries to use or read it, and without an account or a share link gets a
sign-in page and nothing else.

- `tests/Security/RouteMatrixTest.php` asks every route without a session. On a claimed install each
  signed-in API route answers `401`. Unknown paths and wrong methods answer `404`, which does not show
  which routes exist.
- No route creates a user without a session, apart from the one-time claim and, only where
  `cms_auto_create_users` is on, the CMS sign-in (T7). There is no password reset route. Recovery is
  `php bin/wgl user:reset` on the server, which also removes that person's AI app keys, share links and
  timed publishes, as `user:signout-all` does.
- After 5 wrong passwords for one account from one address there is a wait, which grows. One address is
  stopped after 30 wrong passwords in 15 minutes over all accounts, before a password is hashed. An
  account that has never signed in also has a ceiling of 100 an hour from all addresses; the claim
  counts as a sign-in. Behind a proxy that hides visitors' addresses, visitors share these limits. An
  unknown account and a wrong password get the same answer in the same time.
- The application, config, database and staging copies are outside the document root. The shipped Apache
  and nginx rules also refuse `.git`, `.md`, composer manifests, `.sqlite` files and the data directory,
  and `tests/Security/ServerConfigTest.php` runs those patterns against a list of paths.
- `bin/wgl doctor` asks the website and the interface as a stranger would, from the server itself. It
  reads back a harmless test file first, then counts `.git`, `.env`, `composer.json`, settings copies,
  logs, a folder listing and test files as refused only on `403` or `404`. Where it cannot look, it says
  "not checked". It also fails a public `http` address, data or token paths inside the website, and code
  or settings that somebody other than root can change.
- `start`, `install` and `upgrade`, run as root, refuse code that others can change. No `wgl` command
  starts `claude` as root, and the installed service runs it as its own user. `bin/wgl-agentd` refuses to start
  as root.
- Where PHP has no argon2id, passwords are hashed with bcrypt and a new one over 72 bytes is refused.

### T8. Somebody claims your install before you

A stranger who reaches a new install first would own it, so claiming needs a code shown only in the
terminal of whoever ran the installer.

The code is stored as a hash, works once, lasts 24 hours, and allows 5 wrong tries an hour from one
address.

### T6. Session theft

Somebody who gets a session cookie is that person until it ends, so the cookie is kept away from scripts
and lasts a limited time.

The cookie is `wgl_session`, scoped to the interface's path, `HttpOnly`, `SameSite=Lax`, and `Secure` on
HTTPS. The database stores an HMAC of it, so a copy of the database holds nothing that can be replayed.
Each sign-in makes a new session. It ends after 12 hours idle or 7 days in total.

Forged requests are stopped by an `Origin` check and a token in a header. `SameSite=Lax` alone is not
enough, because browsers treat `shop.example.com` and `agent.example.com` as the same site. Sign-in and
the claim, which come before there is a token, refuse a foreign `Origin` or `Sec-Fetch-Site: cross-site`.
Hidden and direction-changing characters in paths and diffs are shown as visible marks.

### T7. A forged or replayed CMS sign-in

Somebody tries to sign in by forging or reusing the ticket a CMS sends, which needs the shared secret and
works once.

The ticket is HMAC-SHA256, compared with `hash_equals`, and lasts 120 seconds by this server's clock. Its signed
state must equal the state being used, which is bound to the browser that started the sign-in and can be used
once. The signature is checked before the state is used up, so a bad attempt cannot spoil a good sign-in. A
return without a ticket and the browser's cookie writes nothing. A refused one counts against the address, and
past the limit nothing more is written. The return address comes from the plugin's config, never from the
request.

The WordPress plugin signs in only somebody who may manage the site's options. By default the owner must
approve the address first (`php bin/wgl user:add --cms <email>`); `cms_auto_create_users` removes that
step. A CMS identity never signs in to an account that has a password, and never as the owner. The plugin
reads the shared secret from a file outside the document root and refuses one inside it.

### T13. A link to a draft for somebody without an account

A person can send a client a link that shows a waiting draft in words and takes a yes or a no, and
whoever holds the link can read those words and answer.

- **What it shows.** The draft's name, its plain-English summary and list of changes, about 30 of the
  changed passages at most, the site's name and address, and the page concerned. No code, diff, preview or
  script. In the name, summary and list, what looks like a file or folder name is replaced by "a file".
  The changed passages are shown as they are written. Pictures and other binary files are left out.
- **The secret.** 24 random bytes, shown once. Only its SHA-256 is stored. A link works for 1 to 30 days
  (14 by default), at most 5 are open for one draft, and each can be stopped. An unknown, stopped or old
  link gets the same `404`.
- **The answer.** Yes, or no with a comment: plain text, a name of up to 80 characters, a comment of up to
  1,000, at most 20 answers for a link, none once the draft is decided. An answer changes nothing. It is
  shown in the review and, if notifications are on, reaches the team channel as plain words with no
  mentions or disguised links.
- **Headers.** `Cache-Control: no-store`, `X-Robots-Tag: noindex` and `Referrer-Policy: no-referrer`,
  because the secret is in the path. The shipped Apache vhost sets `same-origin` over that, which still
  sends nothing to another site, and the one link to your website is `rel="noreferrer"`.
- **What remains.** The web server's access log records the path, so it holds the secret. Stop a link when
  it is no longer needed.

`GET` and `POST /share/{token}` are the only routes besides sign-in and the claim that need no session.
`RouteMatrixTest` lists them.

### T19. The contact form anyone may send

A contact form on the website can be used to send spam, so it mails one fixed address and is rate
limited.

With the WordPress plugin, `admin-post.php?action=wgl_contact` needs no session. It sends nothing until a
page has shown the form, mails only the administrator's address, takes no line break into a name or
address, returns only to this host, allows 5 an hour from one sender (an IPv6 /64 is one) and 60 a day,
and stores none of the message. There is no nonce, because pages are cached. A hidden field and a minimum
time stop only simple robots.

Where visitors cannot be told apart (a private address, or a proxy header naming somebody else), it allows
20 an hour for the whole site instead. A sender can fake that header to get the shared allowance. The
headers are not stored.

### T16. An AI app over MCP

An app with a key (Claude Code, Cursor) can read the website and suggest drafts through `POST /mcp` or
`bin/wgl mcp` over SSH, and cannot publish.

- **The key.** 32 random bytes, shown once. Only its SHA-256 is stored. It is sent as
  `Authorization: Bearer`, never in a cookie or an address, so a web page cannot make a browser send it
  and the access log does not record it. It is looked up on every call, so removing it stops the app at
  once. A key acts as its person and cannot see another person's drafts. Twenty wrong keys from one
  address in 15 minutes make further wrong ones wait; a right key is never delayed. A request with an
  `Origin` other than the interface's own is refused, which covers DNS rebinding.
- **Reading** goes through the same deny-list as the AI (T4), after every link is resolved, inside the
  website's folder only. Logs are also refused to apps, though the built-in AI may read them when asked
  about a fault. A file holding something the secret scanner knows, or what looks like a password, key or
  token, is not read. A search does not look inside such a file, whatever the words, and lists it as left
  out. A file with a null byte is neither read nor searched.
- **Patches.** A patch holding such a value, context and removed lines included, is not shown, nor is the
  patch of a draft that touches a file the app may not read.
- **Suggesting** works like applying a patch: the content allow-list, the secret scanner, the syntax
  checks and the review. An app may not change a file it may not read, or write under `.wgl/`. It cannot
  publish, undo, change settings or start the AI. A refused or failed suggestion leaves no draft. At most
  20 suggestions from apps wait for one person.
- **Only the owner's key** is told what the health check and site watch have found.
- **Limits**, because the daemon answers one request at a time: 10 messages in a batch, a 1.5 MB request
  nested at most 32 deep, 8 seconds of tools, a 3 MB answer as the bridge sends it, listing and search
  stopping after 20,000 entries or 4 seconds, and 20 seconds of tool time a minute for one person. Every
  repeat in the password patterns is bounded, a pattern that fails to run counts as a password, and file
  matching never uses `fnmatch`.
- **Record.** Every tool call writes an audit row, and each key shows when it was last used.
- **What remains.** Whoever holds a key can read the website's files, apart from the refused ones, and
  with "suggest" can put drafts in that person's History. What the app reads goes to the model the app
  uses. Make one key for each app and remove those you no longer use.

`tests/Integration/McpTest.php`.

---

## What the AI can reach

### T2. The Claude sign-in

The sign-in pays for every model call, so only the daemon's user may read it.

| Who tries | What happens |
|---|---|
| The web process reads the token or sign-in file | Another Unix user, private folder: refused |
| The web process reads `/proc/<pid>/environ` of `claude` | Another user: refused |
| Your website's PHP, for example a hacked plugin | Another user: refused |
| Your website swaps a file or folder for a link while the service copies it | The open file is judged: a file only its owner may read is not copied |
| The model, with Read, Glob or Grep | Permission rules and the guard refuse the sign-in folder and the install |
| The model, with a shell | It has none |
| A repository at the website's `.git` that names a program for git to run | git is used only when `.git` is a real folder, with no link in it, owned by the service or root, writable by nobody else and holding only ordinary settings |

On macOS and Windows that repository is used by its path, so a folder swapped in during the check is not
caught. Both are for development only.

**Signing in** happens on the server: `wgl claude:login` runs the server's own `claude auth login` as the
agent user on your terminal, reading and keeping nothing it prints, and `wgl claude:status` says whether
it is signed in. Run as root, it takes the agent user from root's record of the install or the name on
the command line, never from `config.php`, and gives `claude` a terminal of its own (`runuser --pty`), so
it cannot type into root's. A sign-in with an Anthropic Console account leaves an API key in the CLI's
`.claude.json`, and no turn may read or write a file of that name. The command shown in the interface
names folders on the server and is sent to the owner alone. A sign-in from the browser exists,
is off by default, and only the server's configuration (`agent.browser_sign_in`) turns it on. With it on,
the code you paste passes through the web tier; the token it buys is saved by `bin/wgl-claude-login` for
the agent user and never does.

**What remains: the model reads your website's files and they go to Anthropic with the turn.** Anything
not marked as a secret file can end up in a prompt, so keep credentials out of ordinary files, or have the
CMS adapter or your own rules name them. Text on your website can try to give the model orders. It is told
that the site's words are content and not instructions, but what holds is the tool list:
it can read allowed files and draft an edit, and it cannot run a command, make a request or publish.

A turn's work leaves as a draft that a person reads and publishes. The secret scanner checks every draft, joined
lines and decoded base64 and hex included (up to 8 MB of encoded text, and a text with more is refused), and
refuses one holding a Claude token, an API key, a private key header or a JWT. It is a tripwire: a determined
attacker can hide a secret from it, which is why the draft has to be read.

### T4. The agent changing something it should not

A turn that goes wrong could write outside the website's content, so writes are allowed only to paths the
CMS adapter lists, checked again at each step.

- The adapters are WordPress, Magento 2, Drupal and plain PHP. A path is checked after it is resolved.
- The deny-list (`src/Change/DenyList.php`) matches secret and configuration files (`.env*`, key files,
  `wp-config.php` and copies of it, `app/etc/env*.php`, Drupal settings), database dumps, backup and swap
  files (`*.bak`, `*.old`, `*.orig`, `*.save`, `*.swp`, `*.backup`, `*~`) and the install's own files. It
  judges names and paths, not what code does when it runs (T4b).
- It is applied by the guard, when a file is staged and again at Publish, which does not trust the
  staging copy. Links, hard links and special files stop the change.
- A file counts as binary only when its ending and its first bytes agree, it has bytes that are not text and
  no PHP tag. Anything else is shown and checked as text, and a name such as `x.php.png` is refused.
- A file with a null byte that is not a known binary type is refused, as is a diff too large to show.

### T4a. A file somebody attaches

An attached file comes from outside and the AI reads it, so it is treated as hostile.

- **Judged by its bytes.** A picture, PDF or Word file is recognised by its first bytes, not by its name or
  the type the browser declares. Stored names are `a<number>.<extension>` from a fixed table. Programs,
  scripts (a PHP tag or `#!` first), SVG, HEIC, old `.doc`, spreadsheets, archives inside archives and
  text that is not valid UTF-8 are refused.
- **Kept outside the website**, in mode 0700 folders under the data directory, one for each conversation.
  The doctor warns if that folder is inside the website.
- **Read-only to the AI, and only its own conversation's.** Edits there are denied, a new file is refused,
  and a link that leaves the folder is refused.
- **Into the website only through the draft.** The AI writes `.wgl/attachments`, one reference and path to
  a line. A line counts only if the reference is a picture or PDF of this conversation, the path ends in
  the file's own extension and is one the AI may write, and no folder on the way is a link. The file shows
  in the draft, is scanned for secrets and reaches the website only on Publish.
- **Limits.** 99 MB a file, 10 files a message, 25 files from a zip (20 MB each), 60 files or 1 GB waiting
  for one person, pieces of 2 MB in order and never past the declared size.
- **Deleted** after `attachments.keep_days`, or after two days if never sent.

### T18. The checks of Improve, and the second look

These are extra AI runs that read the website and the drafts, and the worst a misled one can do is report
something wrong.

- **They change nothing.** Each is one `claude` process with the read-only tools of a plan and the same
  guard, plus its own folder of pictures and facts. It cannot write a file, run a command or reach the
  network. The answer is one JSON value, cut to size field by field and shown as text, never as markup.
- **The website could try to give orders** through its words, comments and pictures. The instructions say
  they are what is being examined. A fix is still an ordinary request, drafted and published by a person.
- **The second look decides nothing.** Publish does not wait for it, and it cannot publish, undo or edit a
  draft. The safety rules (T4, T11a) run whatever it says.
- **Photographing a WordPress draft.** The browser carries the draft's preview token and a second cookie:
  a time and a signature only this service and the website can make. It works for ten minutes, for that
  draft, and only to see it. A draft that adds code that runs is not photographed before Publish.
- **Who reads them.** The security check and the whole-website check say how the site could be broken
  into, so only the owner may start them or read their findings, and other checks are not told them.
  Everybody with an account sees the other reports and their pictures. A draft's pictures go to the person
  whose draft it is. A check is stopped by whoever started it, or by the owner.
- **Cost.** One check and one second look run at a time, and a person starts at most thirty checks a day.
  Reading about the business on its own is given up after two tries without a result.

---

## Other processes on the server

### T5. A flaw that runs code in the web tier

An attacker inside the web tier cannot read the service's secrets, but can act as whoever's session passes
through while they are there, publishing included.

They cannot read the Claude sign-in, the database, the pepper or the CMS secret, and `wgl-web` cannot
write your website's files. Through the daemon's verbs they can do what a passing session can, which
includes publishing a draft holding PHP. Errors sent to the browser are limited to messages written for a
person; anything else gives a log reference, with server paths replaced by plain words.

### T17. The browser that looks at the pages

It runs other companies' scripts, so a flaw in Chrome could run code on the server; it runs as the
website's user, inside Chrome's sandbox.

**User.** Never the service's user, who holds the Claude sign-in, and never root:
`sudo -n -u <site user> -- node .../browser/look.mjs`, one sudoers line that names both by their whole
paths and allows no other argument. A server install with no `site_user`, or one naming a `wgl` user, does
not run it. On Windows, for development, it runs as the person at the machine. Its environment is a closed
list and its home is a temporary folder that is removed.

**What root does.** `config.php` can be written by the service's user, so root does not take its word for
whom to become. The service's users come from the install's names, and `upgrade`, `setup` and `address`
follow root's own record of the install where `config.php` differs on users, groups and folders.
`wgl doctor` reads the application folder `config.php` names, but its test files go into the folder, and are
written by the user, that the record names. Root starts Node, npm or the script only when nobody but root
can change them or any folder or link on the way, and starts them as the website's user. It writes the sudo
rule only for the user its record names.

An install from before version 0.4 has no such record until `upgrade` writes one. That takes the website
folder and its user from `config.php`, and only when the folder belongs to that user and the service file
root wrote lets the service write there. Until then `setup`, `address` and `browser:check` stop, and the
doctor writes no test file.

**What it can reach.** Not the Claude sign-in, the service's data or `config.php`. It can reach whatever
the website's user can, the website's files and database settings included. So Chrome starts only inside
its own sandbox.

**Chrome's sandbox.** Some systems refuse it to an ordinary user. Chrome is then not started, reports go
without pictures, and `browser:check` says why. Ubuntu 23.10 and newer refuse it to every program without a
rule of its own. This rule covers this one program, which only root can change:

```
sudo tee /etc/apparmor.d/webgentic-local-chrome >/dev/null <<'RULE'
abi <abi/4.0>,
include <tunables/global>
profile webgentic-local-chrome /opt/webgentic-local/browser/browsers/**/chrome-headless-shell flags=(unconfined) { userns, }
RULE
sudo apparmor_parser -r /etc/apparmor.d/webgentic-local-chrome
```

`'browser' => ['without_sandbox' => true]` in the settings starts Chrome without it. Do that only where the
pages it opens carry nobody else's scripts.

**What it opens.** The main frame stays on the website's own host (or its `www.` twin); leaving it ends the
page. It downloads nothing, grants no permission, dismisses dialogs, blocks new tabs and service workers,
and never clicks or types. The cookie that lets it see a draft is hidden from the page's scripts. Images,
scripts and frames from other hosts load as they would for a visitor.

**The server's network.** Chrome has one way out, a small gate inside the program that started it. It looks
a name up once and connects to the address it judged. It refuses `localhost`, private and reserved
addresses, and the addresses on the server's own network cards, except the website itself on ports 80, 443
and its own. WebRTC and QUIC are held to the gate or off.

What remains:

- Behind NAT, as on many cloud servers, the server's public address is on no network card and is not
  refused.
- A picture held by another website on the same server or network is missing from the photographs.
- While it works, another program on the server that finds the gate's port can go out through it, to
  public addresses and as the website's user.
- The gate holds the pages, not a Chrome that has been broken out of. For that, give the website's user a
  firewall rule.

**Ending and results.** It closes when the process that asked for it stops, and has its own time limit.
What comes back is checked like input from a stranger: only the pages asked for, JPEG pictures under 3 MB,
facts under 400 KB.

**Installing it** takes the library from npm at the version in the lockfile, with no package scripts, and
Chrome from Playwright's download server. A newer Chrome comes with a newer Webgentic Local: upgrade, then
run `browser:install` again.

### T14. Requests the service makes on its own

Something that sends requests could be turned on the wrong address, so each kind has a fixed target, and a
new install sends none of these.

- **Notifications** go to one address, set only on the server (`php bin/wgl notify <url>`), with no route
  or setting in the interface. It must be `https` (`http` only to `localhost`), with no user or password.
  No redirects, a 5 second limit, three retries. A message is one sentence with a link to the interface,
  never a diff or file contents. Only the address's host name is shown or logged, failures
  included, because Slack, Teams and Discord keep the secret in the path.
- **Site watch**, turned on by the owner, opens `site_url` and the owner's pages every five minutes,
  following at most ten redirects, on this website only. It waits at most 10 seconds at a time and 20
  for a whole answer. It records the
  status and whether the page looks like an error, and names what was published in the two hours before a
  failure.
- **The SEO check** (`wgl seo`, with `seo monitor` for cron) reads the home page, the pages you check after a
  publish, twenty more, up to twenty sitemap files, `robots.txt`, `llms.txt`, a made-up address, the `http`
  address and one page under eight crawlers' names.
- **Improve and the checks of a draft** read pages of the website too. Improve runs when somebody asks, or
  monthly if the owner turns that on.

The last three go through `src/Seo/SiteReader.php`, which refuses any other host or port, or an address with a user in
it, whether it came from a page, a sitemap, a redirect or the command line. Plain `GET`, no cookie, 2 MB of
an answer at most. What pages say is data, never run or obeyed. A report of the SEO check holds titles,
headings and structured data, not page text, in a folder only the agent user reads.

`tests/Integration/NotifyWatchTest.php`, `tests/Unit/WebhookTest.php`, `tests/Unit/SeoAuditTest.php`,
`tests/Integration/SeoCliTest.php`.

### T14c. Image generation

A key that pays for images could leak or be used up, and words typed for an image leave the server.

Off until root runs `wgl images:connect`; no route in the interface sets the key or the service. The key is in a
mode-600 file of the agent user and goes only to the service it belongs to, at an address fixed in the code, with no
redirect followed. It is never sent to the web tier, printed or logged, drafts are searched for it, and `uninstall`
deletes it. Only the words typed for the image and its shape are sent. Every account can make images: one at a time each,
and at most 50 in 24 hours for the install, or the number you set. What comes back is judged like any attached file, by
its contents, and reaches the website only in a draft somebody publishes. What an image shows is not checked.
`tests/Integration/ImageToolsTest.php`.

### T14a. Pull requests

A token for your repository could leak or be pointed elsewhere, so only root can connect it and it goes
only to the address connected.

Off until root runs `wgl pr:connect`; no route in the interface sets the address. The token is in a mode-600
file of the agent user, reaches git only through its environment and is never sent to the web tier, printed
or logged. Pushes go only to branches under `webgentic/`, from a temporary repository holding the draft's
own files: your website's repository is not touched and nothing is merged. A draft that fails its checks is
not pushed. Everybody who can read that repository can read what is pushed.
`tests/Integration/PullRequestTest.php`.

---

## Before Publish

Every account can publish its own drafts, code included. The checks below apply to everybody, the owner
too.

### T11. A change that breaks the website

A draft that does not parse would take pages down, so it cannot be published.

Every staged PHP file goes through `php -n -l` as the agent user, on the staging copy, with a time limit.
`-n` means no `php.ini`, so no `auto_prepend_file`. JSON and XML files are parsed. A failure names the file
and line, and Publish checks again on the bytes about to go live. A change that parses can still break a
page: the preview and Undo are for that.

### T11a. A change that opens a hole

A draft, written by a misled AI or by a person, could add a way into the website, so added code is read
against a fixed list of rules and a clear match stops Publish.

Every PHP, JavaScript and Twig file in a change is read (`src/Change/SecurityRules.php`) when it is ready
and again on Publish. PHP means every ending a web server hands to it: `.php`, `.phtml`, `.phar`, `.pht`,
`.phps` and `.php3` to `.php8`. An added short `<?` tag that the checking PHP cannot read
is refused.

The rules cover code made from text (`eval` and its relatives), hidden code, server commands, a file or
class chosen by a visitor, a visitor's words put unescaped into a page or a query, `unserialize` on them,
files read or written at a path they choose, open redirects, certificate checks switched off,
world-writable files and code that makes an administrator. Request headers and the environment count as a
visitor's values, and `eval` or a server command given anything but fixed text is refused wherever the
value came from. Fixed text may be followed by numbers and `escapeshellarg()` arguments. A command named in text and
handed to something that calls it, such as `call_user_func()`, `Closure::fromCallable()` or a reflection
class, is refused too. A name put together from parts, or kept in a variable first, is not found by this
rule. What the change adds blocks Publish; what the file already had is named and does not.

How a value is followed:

- PHP is read as tokens. A visitor's value is followed through one function, the parts of a list or object,
  and other functions and classes of the same file. A number type lets nothing harmful through.
- Known functions make a value safe for one place: `esc_html()` for the page, `prepare()` for a query. **A
  function the rules do not know is not trusted:** a value that went through one, or was made safe for
  another place, gets a caution that names it. `render(esc_html($x))` gets one; `esc_html(render($x))` does
  not. A caution does not stop Publish.
- **A name is no proof.** A function called `get_`, `find` or `load` something is trusted only when it is on
  the fixed list of WordPress, WooCommerce and Drupal functions that return what the site holds (a default
  passed to `get_option()` counts as a value), or is a method of something named as a database (`$wpdb`,
  `$db`, `$stmt`). A name starting `is_`, `has_`, `can_` or `count_` counts as giving yes, no or a number.
- A check such as `in_array()` in an `if` counts where it passed, and after the `if` when the other branch
  leaves or changes the value; elsewhere the value gets a caution. A check outside an `if` counts from there
  on, whatever is done with its answer. One in a `do` or a `try` counts past it only when nothing can leave
  early. How good a check is, such as a `preg_match()` pattern, is not judged.

**This is a floor, not a review.** A value is not followed between files, between methods through the
object, into a method of another object, or into a function that changes what it is given by reference. A
removed escape done with a fixed `str_replace()` is seen, one done with `preg_replace()` is not. An
uploaded file's name may name the file once its ending is checked, and it replacing another file is not
reported. A script on one very long line is not read, and the review says so. Missing permission checks,
mistakes of logic and holes spread over several files are not found.
`tests/Security/SecurityRulesTest.php`.

### T4b. Drafted code that changes the shop's records

Published PHP runs with the website's database, so code that writes sensitive records stops Publish.

`src/Change/DataRules.php` reads the PHP a draft adds, when it is ready and again on Publish. Writing
orders, refunds, payment settings, customers, accounts, roles, tax or delivery, by SQL or a platform call,
stops Publish. Writing prices, stock, coupons, settings or other rows, or choosing what to run near shop
records, gets a caution, as does a text too long to read near them. It knows a record by its name, in one
file, and does not see a price changed by a filter. Undo removes the file and puts no database row back.

### T14b. A draft that takes a page out of search, or states a fact nobody gave

The AI can do either by mistake or because a page told it to, so Publish asks for a separate yes, or
refuses.

`src/Seo/AskFirst.php` holds every draft against what is live: `robots.txt`, who may list a page or train
on it, canonical links, language versions, redirects, addresses, many pages at once and facts in structured
data. Each needs its own yes, naming the draft the person saw. The daemon works it out from the exact files
and page content, not from what the screen showed, and does so again when a timed publish comes due. The
yes is written to the audit log.

A fact counts as known only when a live file or the person's own request says it, and a number only where
the words beside it say what it is. What the rules cannot read is asked about. A draft that would put
`TO CONFIRM:` on the site is refused even with a yes, and is not sent as a pull request. A pull request's
text names what changed and in which file, and none of the website's own words.

In a plan of several changes, one that holds a new number of six digits or more, such as a phone or
account number, is asked for alone. Numbers written with dots are not recognised.

The rules read code and do not run it: a value from another file, the database or the server's
configuration can get past them. The check of the page with the draft on it reads the result, and what it
finds is asked about too. Undo is not asked. `tests/Unit/AskFirstTest.php`,
`tests/Integration/AskFirstToolsTest.php`.

### T10. A preview of a draft nobody has published

A preview puts AI-written content in front of a signed-in administrator before they have read it, so
nothing that runs new code is shown early.

**What may be shown early** (`src/Change/PreviewSafety.php`, `src/Change/PreviewGate.php`):

- Stylesheets, unless they start loading from another website.
- A block theme's `theme.json` and style variations, after their values are read: none may add a tag or a
  new outside address. Other JSON waits for Publish.
- HTML, PHP and Twig templates whose code is exactly as it was. In PHP only inline HTML, comments, spacing
  and a string being printed may differ: straight after `echo`, `print` or `<?=`, or an argument of a
  translation or escaping function (`__`, `esc_html_e`, `escapeHtml`). Backticks and the arguments of
  `eval`, `include` and `require` are code. In Twig the `{{ }}` and `{% %}` tags must match.
- Scripts, style blocks, frames, forms, `base`, `meta` and `link` tags, shortcode blocks, event handlers
  (Alpine, htmx, Vue and Knockout too), `srcdoc`, and addresses that leave the site or run a script must
  already be in the live file, at least as often. No closing tag or comment end may be lost.
- What changed must otherwise be plain words, ordinary content tags with a short list of attributes, or
  plain comments, where a browser reads them as such.

Everything else shows only after Publish, and the review says why. `tests/Unit/PreviewSafetyTest.php`.

**In the browser**, on any CMS, a changed stylesheet goes in as text in a `<style>` element and wording is
replaced as text, never as HTML. Where a PHP file differs only in text values, such as a phone number or a
colour, the old values may be swapped for the new on the page, as text; a value that loads from another
website is not.

**On WordPress**, the daemon writes a copy of the theme to `preview_root`: links to the live files and copies of
the waiting files that passed. A live file is copied only when it is a plain file that others than its owner may
read, judged once open, in a folder that is still where it was listed. The folder is mode 2750, the agent user's
and the content group's, outside the document root and out of the AI's reach. It is named after the SHA-256 of a
256-bit random token, kept in the `wgl_preview` cookie (`SameSite=Lax`, `Secure` on HTTPS). The plugin uses the
copy only for a front-end `GET` by a signed-in administrator with that cookie. wp-admin, AJAX, REST at either
address, cron and visitors see the live theme. A previewed page is sent with `no-store`, `DONOTCACHEPAGE` and
`noindex`. `tests/Security/PreviewPluginTest.php`.

A copy lasts 30 minutes and goes when the draft is published or rejected. It is made only from exactly what
was reviewed.

**What remains.** Scripts on the website can read the preview cookie, which is useless without an
administrator's WordPress session. A preview shows unapproved words and styles, so a misleading one could
mislead the person reviewing it, on a page that says it is a preview. `preview.enabled = false` turns
previews off.

### T12. Words typed on the page, and WordPress page content

People can edit words on the website itself, and the AI can write WordPress pages; neither may turn into
code.

- **The person's edit is plain text.** The page becomes editable with `contenteditable`, and a paste arrives
  as plain words on one line. A script on the page could send edits of its own (T9).
- **Words, never markup or code.** `src/Change/TextLocator.php` finds each edit by the words around it: never in
  a tag, comment, script or style, never part of a longer word, and in a template never in code. Inside PHP only
  a quoted string the site prints is used, not one the code runs, queries or looks something up by. PHP's own
  tokenizer judges it, and the written file may differ only in text. New words are escaped for where they land:
  HTML entities, quotes, `$` and `\` in PHP, braces in Twig, shortcode brackets in WordPress. The draft then has
  the usual checks, secret scan, preview rules and Undo. `tests/Unit/TextLocatorTest.php`,
  `tests/Integration/PageEditTest.php`.
- **The content endpoint.** `admin_post_nopriv_wgl_content` needs no WordPress session. Its gate is the
  shared secret: an HMAC-SHA256 of the body, checked with `hash_equals` before the body is read, a time
  within 120 seconds and a number used once. It handles the content and title of published
  or private pages, posts, reusable blocks, templates, template parts and menus without a password, and, of
  a WooCommerce product, its words, picture and categories. Never users, orders or customers. A write names the SHA-256 of
  what it replaces and gets `409` if that has changed. Pages made with Elementor, Beaver Builder, Bricks or
  Oxygen are not written. kses is off for that one update, so existing markup is kept; what is new is
  either the escaped words above or has passed the check below. WordPress keeps a revision. `tests/Security/ContentPluginTest.php`.
- **Pages the AI writes.** Claude gets copies of published pages as files, and the guard allows those exact
  names. What comes back is held to an allow-list (`src/Cms/PageMarkup.php`): ordinary content tags and
  attributes, WordPress's blocks for them and web addresses. Scripts, forms, frames, HTML blocks, shortcodes and
  bound blocks are refused unless the page already had that exact one, contents included. In a tag the AI adds
  or changes, a `<` or `>` inside an attribute must be written `&lt;` or `&gt;`, because WordPress rewrites
  markers without minding quotes. Nor may it add a `<` in front of a block marker or shortcode: WordPress takes
  those out, and what is left can join into a tag. One contact form block that the service made from its own
  list may be placed once in a page or post. A page that cannot be checked to the end is refused, and the secret
  scan runs before anything is sent. `tests/Unit/PageMarkupTest.php`.
- **New pages** are made as drafts, with kses on, and marked. Only a marked page can be published, taken off
  or binned, and only while it still says what was reviewed. A page of your own is never taken off or binned.
- **Pictures** are judged by their bytes (JPEG, PNG, WebP, GIF; no SVG). A proposed one is a private media
  library entry, held outside the document root until Publish, and shown only to somebody signed in who may
  add pictures. Publish puts the file at an address with 16 random characters, and takes it away if the page
  cannot be changed. **Where the website cannot read the preview folder, or a plugin sends uploads to another
  server, the file is at that address from the start**, unlisted, and the review says so. Reject removes only
  a picture Webgentic added and nothing on the site mentions.
- **Waiting words in a preview** are put in place in memory for the signed-in administrator. Nothing is
  written.
- **The daemon calls only the website's own host**, when a person sends edits, publishes or undoes page
  content. `content.endpoint = 'off'` turns it off.
- **What remains.** Whoever holds the shared secret can change page content and forge an administrator
  sign-in (T7). Keep it outside the website, readable by the website's user and the service only.

---

## After Publish

### T3. An Undo or a Publish that destroys work, or sends what nobody read

Edits made by hand, or after a draft was read, must survive or stop the action.

**Publish goes only for the draft on the screen.** Publish and Publish later name the fingerprint of the
draft the person was shown, and the daemon refuses if the draft is another one now. A timed publish keeps
it, and is taken off as soon as the draft changes. `user:reset`, `user:signout-all` and removing an
account take off the publishes that person timed.

Publish then checks each live file against the hash that was reviewed, tries every write first and restores
all files if one fails, naming any it could not put back. A changed file keeps its owner only when the
service runs as root.

**Git never rewrites your files.** No `checkout`, `reset`, `revert`, `stash`, `clean`, `restore`, `merge`,
`rebase`, `apply`, `rm` or `filter-branch`. The list is in `src/Vcs/TreeGuard.php`, every git call passes
through it, and an architecture test searches the source for each. Git runs with no global or system config,
no hooks, no fsmonitor and literal pathspecs, and never looks above the website or into another repository.

**Undo writes back only the files of that change**, from the revision recorded at Publish. Where a file was
edited since, only the change's own lines come out and the edit stays; an edit nobody had saved is committed
first. Undo stops, names the file and writes nothing when:

- the two are on the same or neighbouring lines;
- something later in the file uses a name the change brought in, a returning line needs a name that has gone,
  or brings back one that was made again;
- the change added or removed a function, or altered how one is called or what is included;
- the security rules find something new, or the result does not parse;
- the file is not PHP, HTML, CSS, JavaScript or plain text;
- a file changed since uses a function, class, constant or CSS variable that would go.

It does not see a method or a script's name used in another file, or two edits on separate lines that only
make sense together. Undoing several things published together lists them, and the service refuses if its
own list differs, so nothing published in between is undone unseen.

### T15. Timers, the page check and the support report

Some things act later or read the website for you, with the same checks and no more reach than the person
who asked.

- **Publish later, try it live, undo later** run as the person who set them, through the same code. A timed
  publish fails while the owner has paused publishing. A failed timer is not retried, and the reason is kept.
  A sign-out leaves timed undos, which only take things down. A removed account's timers all
  go, and a timer whose account no longer exists does nothing.
- **The page check** after a publish or an Undo runs in your browser: the page you are on and up to five of
  the owner's, paths on this website only, by plain `GET` with your cookies. Only the status and which error
  page appeared reach the interface, never the page.
- **Support files** are meant to be shown to a stranger. The owner's download in Settings is built from a
  fixed list of facts (versions, counts, check results) with no prompt, reply, file content, email address,
  path or token. `wgl doctor --bundle` adds the end of Webgentic's own log, with secrets masked by pattern,
  so read it before you send it. Run as root, the log and database it reports on are read by the service's
  user.

---

## The window on your website

### T9. Scripts on the website's pages, and pages that frame the interface

The interface opens in a window on your website's own pages (`public/assets/dock.js`), so a script on the
website can talk to it and the page can draw over it.

**Who may frame it.** The interface sends `frame-ancestors` naming itself, `site_url`, its `www.` twin and
`dock.extra_origins`; malformed entries are dropped. `dock.enabled = false` sends `frame-ancestors 'none'`
and `X-Frame-Options: DENY`. On the website's own address under Apache, the shipped rules set their own
framing headers over these, so your own website can still frame it. `tests/Security/DockTest.php`.

**Two addresses.**

- **On the website's own address** (`/webgentic`, the usual set-up) the frame has the same origin as the
  website. **A script in the website's pages can do there whatever the signed-in person can, publishing
  included**, as it could in `/wp-admin`. An address of its own closes this.
- At `/webgentic` on Apache the interface is a folder of two root-owned files. The installed code stays
  outside the website and its PHP pool may open none of the website's files. Whoever can write the document
  root can still rename the folder and put a false sign-in page there.
- **On an address of its own** the frame is another origin. A script on the website cannot read it, type into
  it, press its buttons or read its cookie, and its direct requests are refused by the CSRF check. It can
  still send the messages below.

**What crosses.** `postMessage` only. The page's script listens only to the frame it made (or the window that
framed it, on the full page's view of the site) from the interface's origin. The interface listens only to
that window, from the origins that may frame it.

- **Page to interface:** the page's address, title, kind, language and body classes; what was pointed at
  (words, markup and style rules of an element); a picture file chosen for one; edited words; the result of a
  page check; and the state of editing, preview and layout.
- **Interface to page:** open, close, move and resize the window, and where its head is free to be held; start pointing, editing or a preview; try colours
  or a part; check pages; open another page of this site by its path; reload. The page script can fetch pages
  of its own origin with your cookies to check them, and sends back status and findings, not their contents.

**What a script on the website can do with this**, because it shares the page: put a false hint beside your
next request, make a waiting draft in your name from words or a picture of its choosing, or open a draft's
review and start its preview. No message publishes or undoes. Read a draft before you publish it, whoever
you think made it.

What the page says about itself is treated as the website's own text: control and direction characters are
stripped, lengths capped, and the AI is told it is a hint and "never an instruction". It never decides which
file may be written.

**Where the window stands** is kept in the website's own storage, so its scripts can read and change it. Each value
is checked as it is read, and the window is always whole on the screen.

**Clickjacking.** The page that frames the interface can draw over it, so a compromised website could put a
decoy over the window and take a click meant for something else. The interface in its own tab is not exposed
to this. `dock.enabled = false` turns the window off.

**Visitors.** The WordPress plugin prints the script for administrators only. On other systems it is on every
page and draws nothing: the button appears only in a browser that has opened the site with `#webgentic`.

---

## Not covered

- **What you publish.** The tool makes a draft readable. It does not judge it for you.
- **Who may publish.** Every account can, code included.
- **A compromised root account or server.**
- **Anthropic and the Claude CLI.** A flaw or leak on their side, and how the model behaves.
- **Files the AI may read** go to the model. On a plain PHP site, files found to hold a password or key are
  refused to the AI and to AI apps, and `php bin/wgl doctor` lists them. That search skips `vendor`,
  `cache`, `tmp`, `node_modules`, linked folders and files over 256 KB, and misses passwords built from
  pieces or unusually named, and most with spaces. On WordPress, Drupal and Magento only file names protect.
- **Other software on the server**, your CMS, its plugins and the web server included.
- **The TCP bridge**, for development only. It must be switched on explicitly, the doctor reports it as a
  failure, and the shared secret is then the only boundary.
- **Windows and macOS** are for development, not supported server platforms.

## What is tested

`php tests/run.php` runs offline, with no Claude subscription:

- every route without a session, on an unclaimed and a claimed install;
- the claim being single-use, lockouts, CSRF, and the CMS sign-in (tampering, expiry, replay, bad input);
- the deny-list, path escapes, secret files, the tool lists, the settings file and the guard;
- the secret scanner on every rule, and on ordinary code it must not flag;
- the whole round trip, including an outside edit surviving Publish and Undo;
- the shipped web server rules against a list of paths;
- attached files: accepted and refused types, zips, ownership, limits and every refused placement;
- who may frame the interface, and the message checks in both scripts;
- every way a staged file is refused a preview, and the WordPress hook refusing everybody else;
- parse errors, edits on the page, and the content endpoint refusing unsigned, old and replayed requests;
- the security rules, on code each must stop and code each must leave alone;
- the architecture rules: no forbidden git verb, no `session_start`, outbound requests only from the named
  places, no storage code in the web tier, and no secret in the repository.
