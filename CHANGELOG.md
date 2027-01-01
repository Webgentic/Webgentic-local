# Changelog

Newest first. This project follows [Semantic Versioning](https://semver.org/) and the format of
[Keep a Changelog](https://keepachangelog.com/).

A release that fixes a security problem has `[SECURITY]` on its heading line.
`php bin/wgl check-updates` looks for that marker.

## [Unreleased]

### Fixed

- On PHP 8.2 on Linux, Claude Code was reported as broken ("exited with code -1"), so no request could start.
- A PHP that is not there is reported as "not checked", never as a file that does not parse.
- When the same words are in several places, the places are listed in the order of their names on every server.

### For developers

- The tests pass on a computer that has no Claude Code and no Node.js, and for a person whose umask is 002.
- A failed run of the tests on GitHub lists the tests that failed on the page of the run.

## [0.4.0] - 2026-12-31

The first public release.

### Editing

- An **Edit with AI** button on your own website, seen only by the people you let in. Ask in plain English, and get
  a private draft on the page, with before and after and a line you drag.
- Publish, Undo, undo back to a point, publish later, and try it live for a set time.
- Point at a part of the page, or edit words and pictures on the page yourself, with no AI.
- A window you can drag, make bigger or smaller, and put at the left or right with the page beside it.
- Image generation, with your own OpenAI or Google key: `wgl images:connect`. Off until you connect one.
- Dictation, in a browser that has speech recognition.
- WordPress pages, posts and themes; WooCommerce descriptions and categories; Drupal, Magento 2 and plain PHP files.

### Bigger jobs

- One plan in groups for a request about many things. Each part is a draft of its own.
- Checks for SEO, speed, security, conversion and design, each finding with a **Fix this** button.
- A second look at every AI change, by an AI that did not write it.

### For developers

- An MCP server, pull requests, patches in and out, and a command line for all of it.
- PHP 8.3 or newer. It starts on 8.2 with a warning, and your website can stay on an older PHP beside it.
- `install.sh` for Ubuntu and Debian, `wgl doctor`, `wgl upgrade` and `wgl uninstall`.
- `wgl claude:login` signs in to Claude on the server, with Claude Code's own command.

### Security

- Three Unix users, no shell and no web access for the AI, a guard on every file it touches, and checks before
  Publish. [docs/threat-model.md](docs/threat-model.md) has the whole of it.
