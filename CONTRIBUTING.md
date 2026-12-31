# Contributing

## Run the tests

```bash
php tests/run.php
```

The suite runs on PHP 8.3 or newer (and still on 8.2) with `pdo_sqlite`, `mbstring`, `dom` and `zip`. It needs no
network, no Claude account, no Claude Code and no Composer install. A few tests run the browser's code with Node.js
and are skipped where it is not installed. If it does not pass on a fresh clone, please report that first.

`.github/workflows/tests.yml` runs the same checks on every push and pull request, on PHP 8.3, 8.4
and 8.5, and on 8.2 for a server that has not moved yet: the tests, `php resources/join.php --check`, `composer lint` and `composer analyse`.

## The two large scripts

`public/assets/app.js` and `dock.js` are made from the parts in `resources/app/` and
`resources/dock/`. Edit a part, never the joined file, then run:

```bash
php resources/join.php
```

Commit the part and the joined file together: people who install it have no build step. A test
fails when the two differ.

## Coding standards

- PHP 8.3 is what we ask for. The code still has to run on 8.2, so use nothing newer. `declare(strict_types=1)` in every file. An architecture test checks this.
- PSR-12 formatting and PSR-4 autoloading.
- Typed properties, typed parameters and declared return types everywhere.

```bash
composer install     # only needed for the linter and the analyser
composer lint        # phpcs, PSR-12
composer lint:fix    # phpcbf
composer analyse     # phpstan, level 8
```

The configuration is in `phpcs.xml.dist` and `phpstan.neon.dist`.

Build shell commands from argument arrays, never from concatenated strings. The one exception is
`launchDetachedWindows()` in `src/Bridge/TurnTools.php`, which has to build a single command line
for `cmd /c`. Its docblock explains why.

### Comments

Comments explain why, not what. Say why the obvious alternative does not work. Keep them short
and written for a reader who has never met the authors. Do not refer to people, tickets or
documents that are not in this repository, and do not record the history of a bug: the commit
message is the place for that.

```php
// Plain git commands that rewrite the working tree would discard edits made over SSH or SFTP.
// Undo writes back only the files in the change instead.
```

Add a docblock where a parameter name is not self-evident, for example
`@param array<string, mixed>`. Skip it where it only repeats the name.

### Commits

Use conventional commits: `fix:`, `feat:`, `docs:`, `test:`, `refactor:`, `chore:`. A security
fix is `fix(security):` and gets a `[SECURITY]` marker on its `CHANGELOG.md` heading, because
`php bin/wgl check-updates` looks for that marker.

## Dependencies

Webgentic Local uses no Composer packages at runtime and we want to keep it that way. The optional browser is the one
exception outside PHP: it uses Node.js and the npm package `playwright-core`. Composer provides
autoloading, and a fallback autoloader ships so a clone runs without it.

Before you add a dependency, answer these in the pull request:

1. What does it do, and why is it better than writing that part here?
2. What does it pull in, and what is each package?
3. What happens to every install if it is abandoned or compromised?

### Why there is no PHPUnit

Anyone should be able to clone this repository and run the whole suite before trusting it with a
website. A suite that needs `composer install` first does not meet that. `tests/Harness.php` is
a small runner that can run tests, make assertions, build a temporary site and start a real
`App` on an in-memory database. It has no mocking library. The route-matrix test drives the real
router, kernel, handler and SQLite schema, with only the socket absent. Switching to PHPUnit
later would be a mechanical change.

## Where things are

```
bin/wgl                  the command line: reads the words and calls one command
bin/wgl-agentd           the daemon (the service): holds the Claude token and the database
bin/wgl-turn             the worker that runs one turn (one request to the AI), started by the daemon
bin/wgl-plan             the worker that makes the drafts of a plan, started by the daemon
bin/wgl-guard            the hook the Claude CLI runs before every file tool call
bin/wgl-claude-login     the older sign-in from the browser, off unless config.php turns it on
public/index.php         the only web entry point
public/assets/           what the browser gets: app.js (the window), dock.js (on the site's page),
                         the other scripts, the styles and the font. The names served are listed
                         in src/Http/Assets.php
resources/               the parts app.js and dock.js are joined from
src/Cli/commands/        the commands of bin/wgl, one file for each subject
src/Cli/                 what they use: the installer, the doctor, the web server files
src/Agent/               the Claude CLI: how it is called, the sandbox, the sign-in, turns
src/Attach/              attached files: judging a file, the upload store, a conversation's files
src/Auth/                claim, users, sessions, throttle, the CMS handshake
src/Bridge/              the socket, the protocol and every verb the web tier may call. Handler.php
                         is one class made of the *Tools.php files, one for each subject
src/Browser/             the optional headless browser that looks at pages (browser/look.mjs)
src/Change/              stage, differ, checks, secret scanner, applier, reverter, deny-list
src/Cms/                 the adapter interface, the adapters, the signed content bridge
src/Http/                kernel, router, request, response, CSRF, headers, the views
src/Mcp/                 the MCP server for AI apps
src/Notify/              the webhook sender
src/Picture/             image generation: asking OpenAI or Google
src/Plan/                the plan the server keeps: what the checks find, and reading the AI's reply
src/Seo/                 the SEO check, and AskFirst.php: what no draft may do without a yes
src/Site/                what is known about the site
src/Skill/               the skills Improve runs, the facts they are given and their reports
skills/                  those skills, as folders with a SKILL.md
src/Storage/             the database and the migrations
src/Support/             configuration, logging, clock, random values
src/Vcs/                 git, the guard that keeps it away from the working tree, pull requests
cms/                     the WordPress plugin
server/                  the Apache, nginx and PHP-FPM files the installer writes from
demo/                    the sample website for php bin/wgl demo
```

### Rules the tests enforce

Each of these has an architecture test, because each would otherwise break by someone adding one
line later.

1. **No git command that rewrites the working tree.** `src/Vcs/TreeGuard.php` holds the list.
   The tests search the source for every verb on it.
2. **The web tier holds no sign-in and no database**, only the key it talks to the service with. Code under `src/Http/` must not use the storage classes,
   the session store, the password hasher or the in-process bridge. It reaches them through the
   socket.
3. **No outbound requests but eight, named.** `curl_*`, sockets to another host, an `http` stream
   context and `file_get_contents('http...')` appear only in:
   `src/Cli/commands/requests.php` (`check-updates`), `src/Cli/Doctor.php` (the site's own
   addresses), `src/Cms/ContentBridge.php` (the website's own host), `src/Notify/Webhook.php`,
   `src/Bridge/SiteTools.php` (site watch), `src/Vcs/PullHost.php` (the repository you connect),
   `src/Seo/SiteReader.php` (this website's own pages) and `src/Picture/Maker.php` (OpenAI or Google, for an image). None sends an identifier of the
   install; notifications, site watch, pull requests and image generation are off until someone turns them on. A
   new one needs a reason in docs/threat-model.md and a line in the test.
4. **No `session_start()`.** The interface uses its own cookie, `wgl_session`.
5. **No shell strings.** `exec`, `system`, `passthru`, `popen` and `shell_exec` are not used. The
   one exception is `shell_exec` for `stty` in `bin/wgl`, with nothing from outside in it.
6. **No secrets and no private host names** anywhere in the repository.

### Changing the sandbox, the deny-list or the guard

- The tool lists are in `src/Agent/Sandbox.php`. `tests/Security/SandboxTest.php` asserts them
  exactly, so adding a tool means changing a test as well.
- If you change the shape of `Sandbox::rules()`, raise `Sandbox::VERSION`. It is recorded in the
  rules file the guard reads.
- The deny-list is `src/Change/DenyList.php`. The guard, the staging step and the apply step
  all use it, so do not copy its patterns anywhere else.
- Changes to the hook command (`Sandbox::hookCommand()`) need a test that runs the real guard.

### Adding a CMS adapter

Implement `src/Cms/AdapterInterface.php` and add the class to `src/Cms/Registry.php` above
`PlainPhp`, which matches every site and must stay last. Read the
docblock of `appRoot()` first. The document root is not always where people edit: on Magento 2
it is `pub/`, while code and themes live in `app/code` and `app/design`. Drupal's `web/` and a
WordPress subdirectory install have the same problem.

## Pull requests

- One change per pull request.
- Add tests for anything that could regress, and a test that fails before your fix.
- `php tests/run.php`, `composer lint` and `composer analyse` must all pass.
- Add a `CHANGELOG.md` entry under `[Unreleased]` at the top (make the heading if it is not there), written for a user rather than a reviewer.
- Say what you did not do, and why.

### Security issues

Do not open a public pull request for a vulnerability. See [SECURITY.md](SECURITY.md).

## Never in this repository

Never commit a secret, even in a commit you revert later. That means no API key, no token, no
customer name and no real hostname, in code, fixtures or tests. A published history cannot be
unpublished. `tests/Arch/ArchitectureTest.php` searches for common shapes of secrets, which
catches accidents but not deliberate acts.
