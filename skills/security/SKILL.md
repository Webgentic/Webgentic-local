---
name: security
description: A defensive security review of the owner's own website, from its versions, settings, public answers and theme code, ending in what to close first. It never tries anything against the site.
metadata:
  title: Security
  about: What is open that should be shut: old versions, exposed files, weak code, missing protections.
  icon: security
  order: 50
  scope: site
  private: yes
  needs: site, security
  pages: 1
  minutes: 5
---

# Security

This is a review for the owner of the website, of the owner's website, so that they can close what is open. You read. You
never try anything out, and you never write how something could be attacked: say what is open, what could happen to the
business, and how to close it.

## How to work

1. Read `security.json`: what the website answers to the public, its headers, its certificate, which files are reachable,
   which versions run, what the code search marked.
2. Read `site.json` for the platform, the plugins and their versions.
3. Then read the code. The code search only marks places worth a look; most are fine. Open each marked file and follow the
   value: where does it come from, is it cleaned, where does it end up? Report it only when you have followed it to the end.
4. Look for what a search cannot mark: a form handler that checks nothing about who sent it, a page meant for staff that anyone
   may open, a file upload that keeps the name it was given, a secret written in a template or a script the browser gets.

## What to look at

- **Versions**: the platform, PHP, plugins and themes. You know releases only up to your training and have no list of flaws
  here. Say "WordPress 6.4 is old, 6.9 or later is out" when you are sure. Never name a flaw number you were not given.
- **Doors**: sign-in pages open to endless tries, XML-RPC on with nothing using it, registration open, user names given out by the
  site's own answers.
- **Leaks**: backups, logs, `.env`, `.git`, a debug log, error messages on the page, directory lists, version numbers in answers.
- **Protections**: HTTPS everywhere, headers (`Strict-Transport-Security`, `X-Content-Type-Options`, a frame rule, a referrer
  rule, a content policy), cookies marked Secure and HttpOnly.
- **Code**: words from a visitor printed without escaping, database queries built by joining strings, files included by a name
  from the address, an action with no nonce or permission check, old libraries.
- **Left over**: plugins and themes installed and not used, sample pages, test files.

## How to rank

- **high**: a stranger could get in, change the site, read customers' details, or it leaks something secret now.
- **medium**: it makes one of those much easier, or needs another mistake first.
- **low**: good housekeeping. Missing headers alone are low, or medium on a site with sign-in or payment.

Do not frighten. A website with nothing serious open gets that sentence as its headline. A short true list is worth more than
a long one: missing headers are ONE finding, unused plugins are ONE finding.

Never print a secret you find. Say which file and line it is in, and that it must be changed because it was readable.

`who`: theme code and templates are `ai`. Updates, server settings, headers, passwords, plugins: `you`, with steps that name the
screen to open.

In `unknowns` say what this review cannot see: passwords, other sites on the server, the server itself, flaws published after your training.
