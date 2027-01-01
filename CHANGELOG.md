# Changelog

Newest first. This project follows [Semantic Versioning](https://semver.org/) and the format of
[Keep a Changelog](https://keepachangelog.com/).

A release that fixes a security problem has `[SECURITY]` on its heading line.
`php bin/wgl check-updates` looks for that marker.

## [Unreleased]

### Added

- Ask to move, rename, add or take out an entry of a menu that WordPress keeps as a block menu, and the menu itself is
  drafted, previewed, published and undone, also when it was a list of all your pages. Update the WordPress plugin for this.
- Ask to rename a shop category, and it is drafted, published and undone like any change. Its address stays the same.
  Update the WordPress plugin for this.
- Asked why a WordPress site is slow, a plan can now make heavy library pictures lighter: Publish gives them smaller
  copies, each line says the sizes, the uploaded files stay as they are and Undo puts everything back. A page that
  prints a full picture by its own address is named as still sending it. Moving pictures are left as they are, and
  Undo keeps a smaller copy that a page has used since. Update the WordPress plugin for this.

### Changed

- In a plan, new words that may not be kept are asked for once more, with the reason, before that thing is given up.
- Words a plan writes that only speak of a product's name are not kept.
- A plan may write the telephone number your site already shows. Any other new number is still asked for on its own.
- Search descriptions in a plan say where you work, when your site serves one area, and do not just repeat the first
  sentence of the page. A short link written by a plan gets the page's full address.
- Asked to delete old blog posts, the plan now takes them off the site: they are kept in WordPress as drafts, nothing is
  deleted, and Undo puts them back. The group starts unticked, and Publish asks for one yes first.
- Publishing and undoing a plan is faster: up to 15 things of a draft are saved in one request to your site, each still
  checked on its own. If the site does not answer, what cannot be seen saved is called not confirmed.
- New posts that Publish keeps as drafts are no longer called published: the drawer says they are saved as drafts, that visitors
  cannot see them, and where to find them.
- After Publish, the check of a new page no longer doubts a menu link that is there: it looks at the new page itself and at the
  home page's menus.
- A request with several parts is planned whole. A fact nobody stated, such as your opening hours, is a line in
  square brackets for you to fill in, and it cannot be published until you have.
- A new blog post you ask for is saved as a draft in WordPress when you publish, so visitors do not see it. Ask for it
  to be live if you want it live. A new page still goes live.
- Undo puts a new page or post in WordPress's bin. One that somebody has saved since is kept, and you are told why.
  Publish again brings it back, and never makes a second copy of one you restored yourself.

### Fixed

- The installer says that Claude Code has to be installed for the whole server, and how. Its usual installer puts it in one
  person's folder, and ours then said it was not on the server.
- A plan whose draft was changed in chat to delete a file no longer stops the rest of the plan at Publish.
- The suggestion "See the N things worth fixing" now says the same number as the plan it opens. It left out the pages
  that get their pictures' descriptions, and the suggestion about pictures now says how many pages are included.
- Asked to describe your pictures, the AI is told that the pages showing them get the same words by themselves, so it
  no longer plans those pages a second time and then calls them failed.
- Words a plan writes are told which linked pages do not exist, so they no longer promise what is on them.
- A plan no longer makes an old notice read as a new one by cutting its year. It takes the notice off, or lists it for you.
- The words a plan writes no longer tell the visitor how the AI knows a fact, such as "its name says it is oak".
- While a plan is being published, "still to publish" counts only what that press has left, not drafts made since.
- Installing on a plain server adds PHP's `dom` part, which XML files are checked with, and `wgl doctor` names the
  package to install when a PHP part is missing.
- A draft that moves products to another category shows the category's name, not its number.
- Asking for descriptions of your pictures now puts them on the pages, posts and products that show those pictures with
  none of their own, not only in the media library. The card says how many, and Undo takes both back.
- A website that answers too late on Publish no longer leaves a new page live while the screen says nothing was published.
- Undo goes through when you have already taken the new page off or binned it, and does not take off a page you have since made your home page or posts page.
- A Publish that stops part of the way leaves alone a page you put live yourself, and names the page that stopped it.
- A plan no longer refuses to replace a note in brackets such as "[TBC: pay rate]", when no shortcode of the site reads it.
- A plan can point a menu link or button that goes nowhere ("#") in a theme's files at a page of the site.
- A plan no longer lets a link lose all its words without being asked.
- A plan no longer refuses to reword a heading that has a named anchor in it, as if a link were removed.
- The check of a published change reads your pages for the script or tag you asked to add, and says on how many of the pages read it found it. When it cannot look for the code, or cannot read a page, it says that, and the heading says "Checked live" only when the code was on every page read. With no browser installed it says how the page looks was not looked at, instead of showing the server's error.
- On PHP 8.2 on Linux, Claude Code was reported as broken ("exited with code -1"), so no request could start.
- A PHP that is not there is reported as "not checked", never as a file that does not parse.
- When the same words are in several places, the places are listed in the order of their names on every server.
- A plan that writes many texts no longer gives two things the same words. A text that repeats another is asked for
  once more, and if it still repeats it is left out with the reason. Words you give to be put on many things are kept.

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
