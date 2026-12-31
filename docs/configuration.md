# Settings in config.php

The installer writes `/etc/webgentic-local/config.php` (`/etc/webgentic-local-<name>/config.php`
for a named install). It is a PHP file that returns an array, readable by the agent user only. What
people change day to day is under **Settings** in Webgentic; this page is for the rest.

After a change, run `sudo php bin/wgl upgrade` (add `--instance <name>`): it writes `web.php` for
the interface again and restarts the service. Then run `sudo php bin/wgl doctor`.

A setting written as `dock.enabled` below is a key inside an array:

```php
'dock' => ['enabled' => false],
```

## The ones you might change

| Setting | Default | What it does |
|---|---|---|
| `dock.enabled` | `true` | The **Edit with AI** button and window on your website's pages. |
| `dock.extra_origins` | `[]` | More addresses of your site that may show the window, as full origins: `https://shop.example.com`. |
| `preview.enabled` | `true` | **Preview**: a waiting change shown on your site, to you only. |
| `preview_root` | `<data_dir>-preview` | Where preview copies are made. Add it to your site's `open_basedir`, if it has one. |
| `content.endpoint` | empty | Where WordPress page words are changed. Empty uses the site's own `wp-admin`; `off` turns it off. |
| `agent.model` | empty | A Claude model name. Empty leaves the choice to Claude Code. |
| `agent.browser_sign_in` | `false` | Lets the owner sign in to Claude from the browser. Read [threat-model.md](threat-model.md), T2, first. |
| `agent.turn_timeout_seconds` | `3600` | The longest one request may run. |
| `attachments.keep_days` | `30` | How long an attached file is kept. |
| `files_root` | `<data_dir>-files` | Where attached files are kept. |
| `checks.php_binary` | empty | The PHP that checks changed PHP files, such as `/usr/bin/php7.4`. Set it when your site runs an older version than Webgentic. |
| `browser.node` | empty | The Node program for the optional browser, when it is not in `/usr/bin` or `/usr/local/bin`. |
| `browser.without_sandbox` | `false` | Lets Chrome start without its own sandbox. Read [threat-model.md](threat-model.md), T17, first. |
| `improve.discovery` | `true` | The AI reads the site once to learn about the business. It uses your Claude plan. |
| `proof.enabled` | `true` | A second reading by the AI of each change it made. |
| `mcp.enabled` | `true` | The server for AI apps, see [mcp.md](mcp.md). |
| `auth.session_idle_seconds` | `43200` | Sign out after this long without use. |
| `auth.session_absolute_seconds` | `604800` | Sign out after this long whatever happens. |
| `updates.check_enabled` | `false` | Lets `wgl check-updates` ask `updates.feed_url` for a newer release. |

## Set by the installer

Change these only if you know why: `instance`, `agent_user`, `web_user`, `content_group`,
`site_doc_root`, `site_app_root`, `cms`, `site_user`, `site_url`, `base_url`, `base_path`,
`data_dir`, `stage_root`, `log.path`, `bridge.*`, `agent.claude_binary`, `agent.claude_home` and
the secrets under `auth`.

Run as root, `upgrade`, `setup` and `address` take users, groups, folders, `site_user` and `cms` from
root's own record of the install (`install.json`, beside `config.php`), not from `config.php`. That
includes `files_root` and `preview_root`, which they expect beside the data folder. A folder of your own
for either has to be made, and given to the agent user, by hand.

The defaults, with the reasons, are in `defaults()` in
[src/Support/Config.php](../src/Support/Config.php).
