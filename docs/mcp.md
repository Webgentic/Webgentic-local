# Connect an AI app (MCP)

Webgentic Local is an MCP server. Claude Code, Cursor, VS Code or any other app that speaks the
Model Context Protocol can connect to your install and work with your website through Webgentic:
read its files, read its changes, and suggest changes that wait in Webgentic for a person to
review and publish.

The app never publishes. Publish exists only inside the Webgentic interface, so the same review,
checks, preview and Undo apply to a change from your AI app as to any other.

## Make a key

In Webgentic: **Settings**, **Sign-ins and AI apps**, **Connect an AI app**. Name the app or computer, choose what
it can do, and press **Make a key**.

| Choice | What the app can do |
|---|---|
| Look only | Read the site's files, the changes and their patches |
| Look and suggest changes | All of that, and suggest a change, which waits for your review |

The key is shown once. Webgentic keeps only a hash of it. The list shows each key's name, its
last four characters, what it can do and when it was last used. **Remove** stops it at once.

On the server, without the browser:

```sh
php bin/wgl mcp:key add --name "Claude Code on my laptop" --can propose
php bin/wgl mcp:key list
php bin/wgl mcp:key remove 3
```

A key acts as the person who made it: changes it suggests wait in that person's History, and it
sees only that person's changes.

## Connect

The address is your interface's address followed by `/mcp`, for example
`https://agent.example.com/mcp`, or `https://example.com/webgentic/mcp` for an install on the
site's own address. Settings shows the exact command after you make a key.

**Claude Code**

```sh
claude mcp add --transport http webgentic https://agent.example.com/mcp \
  --header "Authorization: Bearer wgl_your_key"
```

**Cursor, VS Code and others** take the same two things: the address, and the header
`Authorization: Bearer <key>`. Put the key in your own settings for the app, not in a project's
`.cursor/mcp.json` or `.vscode/mcp.json`: those files are often committed, and a key in a
repository is a key anyone with the repository can use. In Cursor that is `~/.cursor/mcp.json`:

```json
{
  "mcpServers": {
    "webgentic": {
      "url": "https://agent.example.com/mcp",
      "headers": { "Authorization": "Bearer wgl_your_key" }
    }
  }
}
```

VS Code can ask for the key once and keep it out of the file with an input:

```json
{
  "inputs": [{ "type": "promptString", "id": "wgl-key", "description": "Webgentic key", "password": true }],
  "servers": {
    "webgentic": {
      "type": "http",
      "url": "https://agent.example.com/mcp",
      "headers": { "Authorization": "Bearer ${input:wgl-key}" }
    }
  }
}
```

If a key was ever committed, remove it in Settings and make a new one.

**Over SSH instead of the web.** An app that starts a command can talk to the MCP server on its
standard input and output. The command reads settings that only root and the agent user can use, so
run it as root (it then switches to the agent user itself). The key comes from `WGL_MCP_KEY` or from
a file on the server that the agent user can read:

```sh
ssh -i ~/.ssh/webgentic-mcp root@server
```

Make an SSH key for this alone, and let it start this one command and nothing else. In root's
`~/.ssh/authorized_keys` on the server, on one line:

```
restrict,command="php /opt/webgentic-local/bin/wgl mcp --key-file /etc/webgentic-local/mcp-key" ssh-ed25519 AAAA... webgentic-mcp
```

Never give an app a key that opens a root shell. If you do not allow root to sign in over SSH, connect over the web.

## What the app can use

| Tool | Key | What it does |
|---|---|---|
| `site_overview` | look | The site, what is waiting for review, your notes for the AI, house words (the words the AI should use and avoid), the folders changes may touch, and the site map. Apps are told to call it first. |
| `list_files` | look | Files in a folder, with sizes. Dependencies, caches and uploads are skipped unless named. |
| `read_file` | look | One file, with line numbers, in parts for a long file. |
| `search_files` | look | Words in templates, styles, scripts and text files, with the line of each match. |
| `list_changes` | look | Changes, newest first, by state. |
| `show_change` | look | One change: what was asked, its state, its files and its patch. |
| `propose_change` | suggest | Edits (replace text that appears once) or whole files. Checked and saved as a change waiting for review. |

Your notes for the AI and house words reach the app through `site_overview`, so an app follows the
same rules as Webgentic's own AI ("work in the child theme", "never change the checkout").

## What is checked

Everything Webgentic checks for its own AI, in the same code:

- **Reading.** The deny-list: no `wp-config.php`, `.env`, keys, Webgentic's own files or anything
  outside the site, and no link followed out of it. Copies of those are refused too
  (`wp-config.php.bak`, `old-wp-config.php`, `.env_old`, `app/etc/env_old.php`, anything ending
  `.bak`, `.old`, `.orig`, `.save`, `.swp`, `.backup` or `~`), and so are logs (`*.log`,
  `debug.log.1`, `error_log`), which carry customers' details. Webgentic's own AI may still read
  a log when you ask it about a fault; an app may not.
- **Passwords in files.** A file holding something that looks like a password or key, or that sets one, is
  refused: `$db_pass = '...'`, `define('DB_PASSWORD', '...')`, `DB_PASSWORD=...`, `'password' => '...'`,
  `<password>...`, `mysql://user:password@host`, `Password=...;` in a connection string, `mysqli_connect(...)`
  or `new PDO(...)` with a password written in, and in YAML, ini and similar config files `password: ...`. A
  search does not look inside such a file, whatever the words, and names it as not searched, and a change whose
  patch holds one, or touches a file the app may not read, does not show the patch. Files with null bytes
  (UTF-16, or not text) are not read or searched. About 1% of the files in WordPress, WooCommerce and Elementor
  are refused this way, mostly their own internals; theme files almost never.
- **Patterns.** `list_files` and `search_files` take `*` and `?` (at most 10 stars; no `[...]`
  classes).
- **Suggesting.** Only the folders your CMS allows (for WordPress: themes, plugins, mu-plugins,
  languages), and only files the app may read: a file that holds a password is changed in
  Webgentic, not from the app. The secret scanner, PHP, JSON and XML checks, and the review. A refused suggestion
  leaves nothing behind and tells the app why, so it can try again.
- **The key.** Checked by the daemon on every call, so a removed key stops in the middle of a
  session. Twenty wrong keys from one address in 15 minutes make wrong keys from that address
  wait; a right key is never made to wait. A request with an `Origin` header from another site
  is refused (a web page in a browser cannot use it).
- **Size and time.** A request holds at most 10 messages in a batch and 1.5 MB, and its tools stop
  after 8 seconds, because the daemon answers one request at a time. One person's apps share 20
  seconds of tool time a minute. At most 20 suggestions from AI apps may wait for one person;
  review some and the app can suggest more.
- **The record.** Every call is in the audit table with the key's number, the tool and the path.

## If the app cannot connect

- **Every key is refused with "Send your key as Authorization: Bearer"** on Apache: the header is
  not reaching PHP. The shipped configs have `CGIPassAuth On`; an older vhost needs that line in
  the interface's `<Directory>` block, then a reload.
- **404 on `/mcp`**: the install is not claimed yet, or MCP is switched off (below).
- **"Too many wrong keys"**: wait 15 minutes, then check the key was pasted whole.
- **`wgl mcp` exits at once with "the MCP server is turned off"**: see below.

## Turning it off

Set `'mcp' => ['enabled' => false]` in `config.php` and restart the service. `/mcp` then answers
404 and the section in Settings is hidden.

## Not yet

- Asking Webgentic's own AI from your app (your app uses its own model).
- Publishing or undoing from the app. Undo stays in the interface and in `wgl undo` on the server.
- Sign-in with OAuth, which claude.ai's web connectors need. Apps that accept a header work today.
