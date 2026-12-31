# Security

## Reporting a problem

Email **info@webgentic.ai** with the word **Security** in the subject, as
[webgentic.ai/security](https://webgentic.ai/security) says. Where the site that hosts this repository
offers private vulnerability reports, you can use that instead. Please do not open a public issue.

Send:

- the version, and how it is installed (operating system, web server, CMS);
- the steps to reproduce it, or a small proof;
- what somebody could gain, and which account or access they would need first.

Leave real passwords, keys and other people's data out. Test only on an install of your own.

You will get a reply within three working days. If you plan to publish, tell us first and we will agree a
date; the default is 90 days from your report. There is no bounty. We credit you in `CHANGELOG.md` unless
you ask us not to.

## Supported versions

Before 1.0, only the latest tag gets fixes. A release that fixes a security problem is marked `[SECURITY]`
in `CHANGELOG.md`, and `php bin/wgl check-updates` looks for that mark.

## The model in short

Webgentic Local lets an AI change a live website. It holds a sign-in that pays for model calls.

**Three users.** The interface runs as `wgl-web`, which holds no Claude sign-in and no database. A daemon
runs as `wgl-agent`, which holds both and is what runs `claude`. Your website runs as its own user and can
read neither.

**Plan, then edit.** Claude plans with tools that can only read and search, then edits a copy of the files
kept outside the website. It has no shell, no web access, no sub-agents and no MCP server.

**The guard.** A hook checks the exact path of every tool call against rules written for that turn. Before
each turn the daemon tests that the hook still refuses what it should.

**Drafts and Publish.** A turn produces a draft. You read it and press Publish, or set a time. Publish
checks it again: allowed paths, secrets, syntax, code that opens a hole, and that neither the draft nor the
live files changed since.

**Undo.** It takes back the files of one published change, keeps edits made since, and stops rather than
guess. A page or product changed through your CMS goes back too.
What a published piece of code did to the database does not.

## What it does not protect you from

- **What you publish.** The checks are a floor. They do not judge your change or find every hole.
- **Your own accounts.** Every account can publish, code included. Give one only to somebody you would give
  the website's files.
- **What the AI reads.** It goes to Anthropic. Keep passwords and keys out of ordinary files. On
  WordPress, Drupal and Magento only file names mark a file as secret.
- **Text that misleads the AI.** Words on your website can try to give it orders. The tools limit what
  follows to reading allowed files and drafting a change, which you should read.
- **Scripts on your website.** With the interface on the website's own address, they can do what you can
  while you are signed in. On its own address they can still put a draft in front of you. They cannot press
  Publish, but a hostile page could try to trick you into a click.
- **Somebody who already writes your website's files.** On Apache they can reach the web tier, and they can
  put a false sign-in page at any address whose files they control.
- **The contact form it can add to a WordPress page.** The limit on messages is for each address. A sender who fakes
  a proxy header gets past that one, up to the limit for the whole site.
- **The browser that photographs pages.** Behind NAT it does not know the server's public address, so it
  does not refuse it.
- **A compromised root account or server**, other software on it, your CMS and its plugins, and flaws at
  Anthropic or in the Claude CLI.
- **Development set-ups.** The TCP bridge, Windows and macOS are not supported on a server.

## Signing in to Claude

It happens on the server, with `wgl claude:login`. A sign-in from the browser exists, is
off by default, and only the server's configuration turns it on.

## The full threat model

[docs/threat-model.md](docs/threat-model.md) takes each threat in turn, with its protections, limits and
tests. The numbers (T1 to T19) are the ones code comments use. Start with
[the Claude sign-in](docs/threat-model.md#t2-the-claude-sign-in),
[what the checks miss](docs/threat-model.md#t11a-a-change-that-opens-a-hole),
[the window on your website](docs/threat-model.md#t9-scripts-on-the-websites-pages-and-pages-that-frame-the-interface)
and [what is not covered](docs/threat-model.md#not-covered).

`php tests/run.php` runs the tests offline, with no Claude subscription.
