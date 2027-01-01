<h1 align="center">Webgentic Local</h1>

<p align="center">
  <b>Change your website by saying what you want.</b><br>
  A self-hosted AI editor for WordPress, Drupal, Magento 2 and plain PHP sites, built on Claude Code.
</p>

<p align="center">
  <a href="LICENSE"><img alt="Licence: MIT" src="https://img.shields.io/badge/licence-MIT-0f3d4f"></a>
  <img alt="Status: early release" src="https://img.shields.io/badge/status-early%20release-b45309">
  <img alt="PHP 8.3 or newer" src="https://img.shields.io/badge/PHP-8.3%2B-0f3d4f">
  <img alt="No Composer packages" src="https://img.shields.io/badge/Composer%20packages-0-0f3d4f">
  <img alt="No telemetry" src="https://img.shields.io/badge/telemetry-none-0f3d4f">
</p>

<p align="center">
  <a href="#-try-it-on-your-computer">Demo</a> ·
  <a href="#-install-it">Install</a> ·
  <a href="docs/guide.md">Guide</a> ·
  <a href="#-how-your-site-stays-safe">Security</a> ·
  <a href="#-status-and-support">Status</a> ·
  <a href="#-roadmap">Roadmap</a> ·
  <a href="#-open-source-or-hosted">Open source or hosted</a> ·
  <a href="CONTRIBUTING.md">Contribute</a>
</p>

Webgentic Local puts an **Edit with AI** button on your own website. Your visitors don't see it. Type
"make the opening hours clearer" or point at the part you mean. Claude reads your site and makes a private draft.
You look at it on your real page, then press Publish. If you change your mind, press Undo.

> [!WARNING]
> **This is an early, experimental release.** It changes live websites and comes with no guarantee. Try it on a copy
> of your site first, keep a backup, and read [Status and support](#-status-and-support).

<p align="center">
  <a href="docs/media/overview.mp4"><img alt="Asking for a change on a website, comparing before and after, publishing it, and moving the window" src="docs/media/overview.webp" width="820"></a><br>
  <a href="docs/media/overview.mp4"><b>▶ Watch what it does</b></a> (75 seconds, with sound)
</p>

## 🚀 Try it on your computer

You need git and PHP 8.3 or newer, with `pdo_sqlite` and `mbstring` (on Ubuntu 24.04 or newer: `sudo apt install git php-cli php-sqlite3 php-mbstring`). No Claude account is needed for this:

```bash
git clone https://github.com/webgentic/webgentic-local.git
php webgentic-local/bin/wgl demo --recorded
```

It starts a small sample website that only your computer can open, and plays recorded answers. To ask for changes of
your own, install [Claude Code](https://code.claude.com/docs/en/setup) and start a new demo without `--recorded`:
`php webgentic-local/bin/wgl demo ~/my-demo`.

## ✨ What you get

- 📝 **Private drafts.** A change is a draft first, and your visitors see nothing until you publish it.
- 🔍 **Before and after.** Compare the two with a line you drag across the page, or read the code.
- 🎯 **Point, type or speak.** Click the part you mean, edit words on the page yourself with no AI, or use dictation
  instead of typing.
- 🎨 **Image generation.** Describe a picture and have it made with your own OpenAI or Google key. Off until you
  [connect one](INSTALL.md#image-generation).
- 🩺 **Site checks.** Ask for a look at SEO, speed, security, conversion or design. Each finding has a **Fix this**
  button that makes a draft.
- 📋 **Plans for big jobs.** Ask for something big and choose from a list. Each part is a draft you can publish or
  throw away.
- 👀 **A second look.** Unless you turn it off, another AI checks each AI draft: does it do what you asked, does it look
  right, is it safe?
- ⏪ **History and Undo.** Every change has a plain-English name, a date and an Undo.
- 🔌 **For developers.** Connect Claude Code, Cursor or VS Code [over MCP](docs/mcp.md), or turn a draft into a pull
  request.

## 🧩 What it can change

| | By asking the AI | By hand on the page, no AI |
|---|---|---|
| **WordPress** | Pages, posts and theme files; titles and descriptions for search; a WooCommerce product's words, category and picture | Words on pages, posts, blocks and menus; pictures; a product's words |
| **Drupal** | Your own themes and modules | Words that live in those files |
| **Magento&nbsp;2** | Your own themes and modules | Words that live in those files |
| **Plain PHP** | The site's files | Words and pictures in those files |

The AI has no way to edit orders, customers, payments, tax, delivery or user accounts. A draft is also searched for code
that would change them, and stopped at Publish when some is found.

**Where it stops today:**

- **Preview.** Words and styles show on your page before you publish. A change to how a template works shows only after
  Publish, and the draft says so. WordPress shows the most; Drupal and Magento show words and stylesheets.
- **Undo.** It puts back what a change edited. A page or post that a change created goes to WordPress's bin, unless
  somebody has saved it since. An uploaded picture stays.

## 📦 Install it

**What it needs:**

| | |
|---|---|
| **Server** | Root on Ubuntu or Debian, git, Apache or nginx with PHP-FPM, and a site on https. Shared hosting won't do |
| **PHP** | 8.3 or newer, with `pdo_sqlite`, `mbstring`, `posix` and `dom` (on Ubuntu and Debian the installer adds what is missing). **Your website can stay on an older PHP**: [Webgentic runs beside it](INSTALL.md#your-website-is-on-an-older-php) |
| **Claude Code** | On the server, for every user: [install it with apt or dnf](https://code.claude.com/docs/en/setup#install-with-linux-package-managers). With a Claude subscription for your own use, or an Anthropic API key for a team or a client's website |
| **Composer packages** | None. No `composer install` and no `vendor` folder |
| **Optional browser** | For before and after pictures and some checks: Node.js 20 or newer, one npm package (`playwright-core`) and Chromium. The installer offers it |
| **Optional images** | Your own OpenAI or Google API key |

Look at the plan first, then install:

```bash
sudo git clone https://github.com/webgentic/webgentic-local.git /opt/webgentic-local
sudo sh /opt/webgentic-local/install.sh https://www.example.com --dry-run
sudo sh /opt/webgentic-local/install.sh https://www.example.com
sudo php /opt/webgentic-local/bin/wgl claude:login
```

<p align="center">
  <a href="docs/media/install.mp4"><img alt="A terminal: clone, install, sign in to Claude, and the check of the server" src="docs/media/install.webp" width="820"></a><br>
  <a href="docs/media/install.mp4"><b>▶ Watch the installation</b></a> (1 minute, with sound)
</p>

The installer asks before it changes anything, and takes its changes out again if a step fails.

When it finishes it prints a link: open it to make your own account. Webgentic is then at
`https://www.example.com/webgentic`, and on your website as the **Edit with AI** button (on WordPress for
administrators; [other sites need one line](INSTALL.md#4-the-window-on-your-website)). After that:

```bash
sudo php /opt/webgentic-local/bin/wgl doctor                       # check the server
sudo php /opt/webgentic-local/bin/wgl user:add someone@example.com   # let somebody in
```

Everybody you let in can publish, code included.

To take it out again, run `sudo php /opt/webgentic-local/bin/wgl uninstall`. Your website, and what you published, stay.

There are [recipes](docs/hosting/README.md) for AlmaLinux, cPanel and Plesk, and [INSTALL.md](INSTALL.md) has every
step by hand.

## 🔒 How your site stays safe

- **The AI has no shell and no web access.** It can read your site and edit a copy of it.
- **It works on a copy.** Drafts are made outside your website, and only Publish moves them there. Today a guard on every
  file the AI touches holds it to that. A system user of its own, with no way to write to the site, comes
  [next](ROADMAP.md).
- **Your Claude sign-in stays out of reach.** Three Unix users keep it away from the web server and from your
  website's own code.
- **The AI can't open `wp-config.php`, `.env` and files like them.** It can still read a password kept in an ordinary
  file, so don't put one there. Every draft is searched for keys before you can publish it.
- **Common security mistakes are stopped at Publish**, such as a form value that goes straight into a query.
- **No telemetry, and no account with us.** What the AI reads goes to Anthropic. The update check, notifications and image
  generation are off until you turn them on.

**What to know before you install:**

- The installer puts the interface on your website's own address, where a hostile script on your site can act as you while
  you are signed in. [An address of its own](INSTALL.md) closes most of that.
- Nobody outside has reviewed the parts that run as root yet. That is on the [roadmap](ROADMAP.md).
- The checks can miss things. Read what you publish.

[SECURITY.md](SECURITY.md) says how to report a problem, and the [threat model](docs/threat-model.md) covers each risk,
including what is not covered.

## 🧪 Status and support

**Early release.** Version 0.4 is the first public one. It is experimental: expect rough edges, and changes between
versions until 1.0. Read the [changelog](CHANGELOG.md) before you upgrade.

**No guarantee.** It is provided "as is", without warranty of any kind, under the [MIT licence](LICENSE), and we are not
liable for what it does to a website. AI makes mistakes, and a draft can be wrong and still look right. Try it on a copy
first. What you publish, your backups and what your AI accounts cost are up to you.

**Maintained.** We are the agency behind Webgentic. We maintain this project and keep adding to it. We read every open
issue and work through them in rounds, security first.

**No promise on requests.** We can't say how many we will take on, which ones, or when. A clear report from a real site
helps most, and pull requests are welcome.

🐛 [Report a bug](https://github.com/webgentic/webgentic-local/issues/new?template=bug.yml) ·
💡 [Ask for a feature](https://github.com/webgentic/webgentic-local/issues/new?template=feature.yml) ·
💬 [Ask a question](https://github.com/webgentic/webgentic-local/issues) ·
🔐 [Report a security problem in private](SECURITY.md)

## 🧭 Roadmap

[ROADMAP.md](ROADMAP.md) has the full list. In short:

- [ ] **Next:** the WordPress site title, menus, categories and redirects by asking
- [ ] **Next:** WooCommerce prices, sale prices and stock by asking
- [ ] **Next:** Undo of everything a publish added
- [ ] **Next:** your WordPress administrator account as the owner, with no second account
- [ ] **Next:** the AI as a system user of its own
- [ ] **Later:** page content on Drupal and Magento, WordPress plugins, Docker, signed releases

Missing something? [Open an issue](https://github.com/webgentic/webgentic-local/issues) and say what you were trying to do.

## 🆚 Open source or hosted

[Webgentic](https://webgentic.ai) is also a hosted service, made by the same people. They are two products with
separate code, and neither is a trial of the other.

| | **Webgentic Local** (this repository) | **Webgentic** (hosted) |
|---|---|---|
| Runs on | Your server, one install for each site | Our servers, with a small connector on your site |
| Price | Free, MIT licence. You pay for your own AI account | [Paid plans](https://webgentic.ai/pricing), by invitation during the preview |
| AI | Claude, with your subscription or API key | Included: Anthropic, OpenAI and Google |
| Private preview before a change goes live | ✅ Always a draft first | 🧪 Live preview is experimental and off by default. Changes go live straight away |
| WordPress pages, posts and theme files | ✅ | ✅ |
| WordPress menus and custom fields by asking | ❌ Next | ✅ |
| Divi layouts | ❌ | ✅ |
| WooCommerce product words, category and picture | ✅ | ❌ |
| Drupal theme and module files | ✅ | ✅ |
| Magento 2 | Theme and module files | CMS pages and blocks, category text, design settings |
| Shopify | ❌ | ✅ Set up with us |
| Image generation | ✅ With your own key | ✅ Included |
| Dictation | ✅ Where your browser supports it | ✅ |
| Site checks with a fix | ✅ | ❌ |
| MCP and pull requests | ✅ | ❌ |
| Google Search Console | ❌ | ✅ |
| Updates done for you | ❌ You run `wgl upgrade` | ✅ |
| Help | Issues, with no promise of a time | Email support from our developers |
| Where your site's text goes | Your server, and Anthropic when the AI reads it | Our servers in Germany, and the AI providers |

## 🤝 Contribute

```bash
php tests/run.php
```

About 1,700 tests run offline, with no Composer packages and no Claude subscription. There is no build step and no
framework. [CONTRIBUTING.md](CONTRIBUTING.md) has the standards and a map of the code, and [docs/](docs/README.md)
lists the other pages.

## 📄 Licence

[MIT](LICENSE). The Webgentic name and logo are not part of it: see [TRADEMARKS.md](TRADEMARKS.md).
Webgentic Local runs Claude Code, which is made by Anthropic. It isn't made or endorsed by Anthropic.
