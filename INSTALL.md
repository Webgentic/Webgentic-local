# Installing Webgentic Local

The quick way, for Ubuntu or Debian with Apache or nginx. You need root, a website on https and
[Claude Code](https://code.claude.com/docs/en/setup) installed. Take a backup first.

```
sudo git clone https://github.com/webgentic/webgentic-local.git /opt/webgentic-local
sudo sh /opt/webgentic-local/install.sh https://www.example.com   # shows its plan, then asks
sudo php /opt/webgentic-local/bin/wgl claude:login                # signs in to Claude
```

Open the link the installer prints to make your account. Webgentic is at `https://www.example.com/webgentic`.

## What the quick way does

It uses your website's own address, so you need no new name and no new certificate. The price of that: a
hostile script on your website could act as you while you are signed in
([SECURITY.md](SECURITY.md#what-it-does-not-protect-you-from)). An address of its own closes most of that,
by [the longer way](#the-longer-way). It finds the
site in the web server's own list, shows what it will do, down to the lines it may add to your
virtual host, and asks once (and once more before that when the server lacks a PHP part it needs).
`--dry-run` shows the same plan and changes nothing. The account link works once, for a day;
`sudo php bin/wgl claim:new` prints another.

It asks every site on the server for its front page before and after. If a step fails, or a site
answers worse, everything is taken out again. Sites on ports other than 80 and 443 are not checked,
and the plan says so. On Apache it also adds the rules in `server/apache.conf` where your site's
history could otherwise be downloaded.

There is no `wgl` command on your path. Where these pages say `wgl uninstall`, run
`sudo php bin/wgl uninstall` in the program's folder.

It refuses what it does not know, and says why: a hosting panel (cPanel, Plesk and others), a
virtual host built from a macro, an nginx site whose folder is a variable, a site without https.
For those, for AlmaLinux and RHEL, and to give the interface an address of its own, follow
[the longer way](#the-longer-way). [docs/hosting](docs/hosting/README.md) has a page for each kind
of hosting.

**To look first, on your own computer:** `php bin/wgl demo` starts a small sample website with
Webgentic on it. It needs PHP 8.3 and git, listens on this computer only, and stops with Ctrl+C.

**To take it out again:**

```
sudo php /opt/webgentic-local/bin/wgl uninstall
```

The website and everything you published stay. The files go back to their owner with the groups and
permissions they had. Lines you added to the web server's files by hand are named first, for you to
take out; nothing is removed while the web server still needs it. The history and settings move to
`/var/backups/`, where only root can read them; `--delete-data` deletes them instead. The Claude
sign-in is always deleted. Apache modules the install switched on stay on, because something else
may use them by now.

# The longer way

Allow about fifteen minutes, most of it for reading the files it writes for you, which you should.

## Before you start

You need:

- root on the server (the installer creates users and sets file ownership)
- PHP 8.3 or newer on the command line and in PHP-FPM, with `pdo_sqlite`, `json`, `mbstring`,
  `posix` and `dom` (`php -m` lists them; on Ubuntu and Debian `dom` is in the `php8.3-xml` package). It starts on 8.2 with a warning. Your website may be on
  [an older PHP](#your-website-is-on-an-older-php)
- git, Apache with `mod_proxy_fcgi` (or nginx), and certbot or another way to get a certificate
- [Claude Code](https://code.claude.com/docs/en/setup) installed on the server for
  every user, [with apt or dnf](https://code.claude.com/docs/en/setup#install-with-linux-package-managers) (its usual
  installer puts it in one person's folder, where the service cannot use it), and a Claude subscription or an Anthropic API key to sign it in with. Version 2.1.278 or newer: every
  request runs in its `--restricted` mode, and the installer refuses a `claude` without it
- nothing for the address: Webgentic lives at `/webgentic` on your website. Only if you would
  rather give it an address of its own, for example `agent.example.com`, do you need a DNS name
  and a certificate ([docs/threat-model.md](docs/threat-model.md), T9, says what that adds). Make it a subdomain of
  your website's domain, so the window on your pages can keep you signed in

Then, in this order:

1. **Take a backup or a snapshot of the server.** The installer is careful, but it changes
   file ownership on your site's content folders.
2. If you can, try it on a staging copy of the site first.

## Your website is on an older PHP

Webgentic Local has a PHP of its own, so your website does not have to move first. The WordPress plugin, the one part
that runs inside your website, works from PHP 7.4. Installed and checked on Ubuntu 24.04 with a WordPress site on
PHP 7.4 and Webgentic on 8.3.

1. Put PHP 8.3 or newer beside the one you have. On Ubuntu, if `php -v` is older:

   ```
   sudo add-apt-repository ppa:ondrej/php
   sudo apt install php8.3-cli php8.3-fpm php8.3-sqlite3 php8.3-mbstring php8.3-xml
   ```

   Your website keeps its PHP, because its PHP-FPM pool or web server names the version. The `php` command may move to
   the new one; if your cron jobs need the old one, put it back: `sudo update-alternatives --set php /usr/bin/php7.4`.
2. Install as usual. `install.sh` finds the newer PHP by itself. If `php` is still the old one, name the new one in the
   commands on these pages: `sudo php8.3 /opt/webgentic-local/bin/wgl doctor`.
3. Name the website's PHP in `config.php`, so every draft is checked by the version that will run it:

   ```php
   'checks' => ['php_binary' => '/usr/bin/php7.4'],
   ```

   Without this a draft is checked by Webgentic's PHP, which accepts code your older website can't run.

On PHP 8.1 or older Webgentic Local says which version it needs and stops. On 8.2 it runs and `wgl doctor` warns:
php.net stopped fixing security problems in 8.2 on 31 December 2026.

## 1. Get the code

```
sudo git clone https://github.com/webgentic/webgentic-local.git /opt/webgentic-local
sudo chmod -R a+rX /opt/webgentic-local
```

No Composer step is needed: the code uses no packages at runtime and ships an autoloader.

## 2. Run the installer

```
cd /opt/webgentic-local
sudo php bin/wgl install
```

It asks for the website's document root, confirms the CMS it detected (WordPress, Magento 2,
Drupal or plain PHP), the website's address, where Webgentic should be (`/webgentic` on the
website, the normal choice, or an address of its own), where to keep its data
(default `/var/lib/webgentic-local`), the website's own Unix user and the web server's user.
Every answer can be given as an option instead; `php bin/wgl help` lists them.

Before it changes anything it shows what it will do and asks you to confirm. It then:

- checks Claude Code is installed, finds its full path and checks it supports `--restricted`
- creates the users `wgl-agent` and `wgl-web` and the groups `wgl-bridge` and `wgl-content`,
  and adds the website's user to `wgl-content`
- writes `/etc/webgentic-local/config.php` (mode 0600, `wgl-agent` only) and a separate
  `/etc/webgentic-local/web.php` for the interface (mode 0640, group `wgl-web`), which holds no
  secret except the key for talking to the service
- for WordPress, writes `/etc/webgentic-local/cms-secret.php`, readable by the website's user,
  for the sign-in plugin
- creates the data directory, the staging directory (`<data dir>-stage`) and the folder for
  attached files (`<data dir>-files`), mode 0700
- gives the CMS's content folders (for WordPress: themes, plugins, mu-plugins, languages) to the
  `wgl-content` group, so the service can write what you approve
- starts a git repository at the site's application root, owned by `wgl-agent`, and commits the
  content folders as a baseline. Ignore rules go in `.git/info/exclude`; nothing is written into
  the website
- installs and starts the `wgl-agentd` service
- prints a one-time **claim code**

It does not touch your web server or PHP-FPM. It writes those files into
`/etc/webgentic-local/generated/` for you to read and install in the next step.

**Several sites on one server:** run the installer once per site with `--instance <name>`, for
example `--instance shop`. Each instance gets its own users (`wgl-shop-agent`, `wgl-shop-web`),
`/etc/webgentic-local-shop/`, `/var/lib/webgentic-local-shop/`, socket, PHP-FPM pool and service
(`wgl-agentd-shop`). Add `--instance shop` to every later `bin/wgl` command for that site.

## 3. Put the generated files in place

```
sudo php bin/wgl setup --dry-run   # the plan, nothing changed
sudo php bin/wgl setup             # the same plan, then it asks before doing it
```

`setup` installs the PHP-FPM pool, puts Webgentic at its address, and installs the WordPress
plugin with its `wp-config.php` line and the sudo rule.

At `/webgentic` on Apache it makes one folder, `webgentic`, in your website's document root, with
two files: `.htaccess`, and an `index.php` that only holds the place. No virtual host is edited and
Apache is not reloaded. Webgentic runs from its own folder, in its own pool, never as your
website's user. The files belong to root, the AI can neither read nor change them, and they are not
in the site's history. `setup` first checks that your web server reads `.htaccess` files, and
afterwards that Webgentic answers. If either fails it prints two lines for your website's
`<VirtualHost>` instead. A file or folder of that name that is not Webgentic's stops it, and
nothing is changed.

For an address of its own it installs a virtual host for that name, once its certificate exists.
It keeps a dated copy of every file it replaces, leaves alone a virtual host that already serves the
interface's hostname, and never edits your website's own virtual host: where a line belongs
there, it prints the line. On nginx it prints what to add. The rest of this section is the same
work by hand.

### By hand

Read each file before you copy it. The paths below are for AlmaLinux, RHEL and Rocky; the
installer prints the right ones for your system.

**PHP-FPM pool for the interface.** It runs as `wgl-web`, a user with no Claude sign-in and no database.

```
cp /etc/webgentic-local/generated/php-fpm-wgl-web.conf /etc/php-fpm.d/wgl-web.conf
php-fpm -t && systemctl reload php-fpm
```

On Debian and Ubuntu the directory is `/etc/php/<version>/fpm/pool.d/` and the service is
`php<version>-fpm`.

**Only for an address of its own: a certificate and a virtual host.** Get the certificate first,
for example with an HTTP-only virtual host and `certbot certonly --webroot -w
/opt/webgentic-local/public -d agent.example.com`, then:

```
cp /etc/webgentic-local/generated/apache-ui-vhost.conf /etc/httpd/conf.d/webgentic-local-ui.conf
apachectl configtest && systemctl reload httpd
```

On Debian and Ubuntu use `/etc/apache2/sites-available/` and `a2ensite`, and enable
`proxy_fcgi`. For nginx, start from `server/nginx.conf`.

**The hardening rules for your website.** Add `server/apache.conf` (or `server/nginx.conf`) to the
website's own server block, for example with `IncludeOptional /opt/webgentic-local/server/apache.conf`
inside its `<VirtualHost>`. They refuse `.git`, Markdown files, Composer and npm manifests, logs
and similar files. The doctor checks that they work.

**Optional: cache commands after an approved change.** After a change goes live the CMS may need
its cache cleared (`wp cache flush`, `drush cr`, `bin/magento cache:flush`). These commands run
the website's own PHP, so Webgentic Local never runs them as its own user. If you install the
generated sudo rule they run as the website's user, with exactly those arguments; otherwise the
interface shows you the command to run.

```
visudo -cf /etc/webgentic-local/generated/sudoers-webgentic-local
install -m 0440 /etc/webgentic-local/generated/sudoers-webgentic-local /etc/sudoers.d/webgentic-local
```

### Moving to /webgentic

An install that has an address of its own can move to your website's address:

```
sudo php bin/wgl address /webgentic          # shows the plan, then asks
sudo php bin/wgl address --back              # puts it as it was
```

It makes the folder, changes the settings and the address WordPress sends a signed-in
administrator to, and restarts the service. Everyone signs in again, once. The old address keeps
answering: its page sends people on, and an AI app connected to its `/mcp` address goes on working.

## 4. The window on your website

On your website's own pages Webgentic is an **Edit with AI** button. It opens a window at the
bottom right. It needs no change to your site's code. File and setting names call this the dock.

**WordPress.** The plugin below adds it for administrators, with a **Webgentic** item in the
admin bar. Visitors are never sent the script. To turn it off on one site, add
`define('WEBGENTIC_LOCAL_DOCK', false);` to `wp-config.php`.

**Drupal, Magento and plain PHP.** One include in the website's own server block adds the
script tag to every HTML page:

```
IncludeOptional /etc/webgentic-local/generated/apache-dock-tag.conf     # Apache, needs mod_substitute
include /etc/webgentic-local/generated/nginx-dock-tag.conf;             # nginx, needs the sub module
```

Then open any page of your site with `#webgentic` at the end of the address. The button stays
in that browser until you open a page with `#webgentic-off`. Visitors get the script but it
draws nothing and sends nothing. You can also put the same `<script>` tag in your theme by hand.

**The microphone.** **Speak** works in the window at `/webgentic` as it is. With an address of its
own, the generated `apache-dock-tag.conf` also tells your pages to allow it for that address
(nginx: the line is in the file, commented out, with the reason).

**Magento.** Its Content Security Policy is report-only on the storefront by default, so the
window works and the browser notes the frame in its console. If you set the storefront to
restrict mode, add the interface's address to `frame-src` and `script-src` in a
`csp_whitelist.xml`.

**How it stays safe.** The interface lets only your website's address (and its `www.` twin)
show it in a frame. If your site is also served on another hostname, list it in
`dock.extra_origins` in `config.php` and run `sudo php bin/wgl upgrade`. If your interface's
virtual host sets `X-Frame-Options` or a `Content-Security-Policy` itself, remove those two
lines: the application sets them, and yours would replace them and leave the window blank.
`bin/wgl doctor` checks both. To switch the button and window off everywhere, set `dock.enabled`
to `false`. [docs/threat-model.md](docs/threat-model.md), T9, has the threat model.

**Preview.** In the review, **Preview** shows a waiting change on your
site, to you only. On every site the window swaps changed stylesheets and wording in your
browser. On WordPress the plugin also renders the waiting theme files (templates, parts,
patterns, `theme.json`) from a private copy in the preview folder, `<data_dir>-preview` by
default. The site's own PHP reads that folder through the `wgl-content` group, so:

- **If your site's PHP-FPM pool sets `open_basedir`**, add the preview folder to it, for example
  `php_admin_value[open_basedir] = /home/site/:/var/lib/webgentic-local-preview/:/tmp/`, then
  reload PHP-FPM. Without it the preview still shows stylesheets and wording, and the bar on the
  page says the template changes could not be shown.
- **With SELinux enforcing**, give the folder the same context as your site's files
  (`semanage fcontext -a -t httpd_sys_content_t "/var/lib/webgentic-local-preview(/.*)?"` then
  `restorecon -R /var/lib/webgentic-local-preview`).

Nothing that would run new code is shown early; [docs/threat-model.md](docs/threat-model.md), T10, has the rules.
Set `preview.enabled` to `false` to remove the button.

## 5. WordPress only: sign in with your WordPress admin account

This is optional; a local account with a password works on every CMS. `bin/wgl setup` does the
first two steps below.

```
cp /opt/webgentic-local/cms/wordpress-mu-plugin/webgentic-local-bridge.php <site>/wp-content/mu-plugins/
```

Add to `wp-config.php`:

```
define('WEBGENTIC_LOCAL_SECRET_FILE', '/etc/webgentic-local/cms-secret.php');
```

If PHP-FPM restricts the site with `open_basedir`, add that file to it. The same plugin lets
**Edit** change WordPress page content: the service calls
`<site>/wp-admin/admin-post.php?action=wgl_content` with requests signed by that secret. If
`wp-admin` is behind an HTTP password or an address filter, allow that address from the server
itself, or set `content.endpoint` to `off` in `config.php`. Then approve each
WordPress administrator who may sign in this way. Nobody else can, even with a valid WordPress
login:

```
sudo php bin/wgl user:add --cms admin@example.com
```

## 6. Claim the install

Open the interface's address and enter the claim code with your email address and a password.
That creates the owner account. The claim code works once; `sudo php bin/wgl claim:new` issues a
new one while the install is unclaimed.

There is no sign-up page. Further accounts are created on the server:

```
sudo php bin/wgl user:add someone@example.com
```

## 7. Sign in to Claude

Signing in happens on the server, with Claude Code's own command:

```
sudo php bin/wgl claude:login
```

Add `--instance <name>` for a named install. It starts the server's `claude auth login` as
`wgl-agent`, on your terminal: open the link it shows, sign in with your Claude account and give it
the code. For an Anthropic API key, add `--console` and sign in with your Anthropic Console
account. `sudo php bin/wgl claude:status` says whether it worked.

A Claude subscription is for one person's own use. For a team, or for a client's website, use an API key:
[Anthropic's rules](https://code.claude.com/docs/en/legal-and-compliance) say which is for what.

The interface shows the same command. Open **Menu** (top right) and choose **Settings**: it begins
with the AI connection. Until the agent is signed in, a notice above the message box says so, with
a **Connect the AI** button. The owner sees the command there with **Copy**, and the page notices
when the sign-in is done.

## 8. Check everything

```
sudo php bin/wgl doctor
```

It checks, among other things: the users are separate and the web user cannot read the
configuration, the database or the tokens; `web.php` holds no secret but the service's key; the socket's mode and group;
Claude Code's version, `--restricted` support and sign-in (run as root, it starts `claude` only
when nobody but root can change it, and then as the agent user); only root can change the code and
the settings folder; the data, token and log are outside the website; the addresses use https; and
the git repository's scope. It also asks your addresses as a stranger would, from this server: a
harmless test file must come back first, then `.git`, `.env`, `composer.json`, settings copies,
logs, a folder listing and test files ending `.sql`, `.md` and `.php.bak-20260101` must be refused
(403 or 404), `web.php` must not be readable and a signed-in route must answer 401. Where it cannot
look, it says "not checked". The test files are removed afterwards. It exits 1 if anything fails.

For a bug report, `php bin/wgl doctor --bundle [file]` writes the checks, versions, table row
counts and the end of the log to a text file (mode 0600, never overwrites; `-` prints it). Secrets,
paths, host names, email addresses and IP addresses are removed. Read it through before you send
it.

## The browser, for screenshots and measurements (optional)

Webgentic can look at your pages with a headless Chrome of its own (Playwright): pictures of them
on a desktop and on a phone, how long they take to load, and proof that a published change shows.
Everything else works without it.

It needs Node.js 20 or newer with npm, and about 320 MB of disk (the Playwright library, 14 MB,
and Chrome's headless shell, about 120 MB to download). `install.sh` and `wgl setup` install it;
`--no-browser` leaves it out. To do it by itself:

```
sudo php /opt/webgentic-local/bin/wgl browser:install
sudo php /opt/webgentic-local/bin/wgl browser:check
```

`browser:check` looks at your home page and says whether that worked. The browser runs as the
website's own user, so the install needs `site_user`, and `browser:install` adds one line to
`/etc/sudoers.d/webgentic-local` that lets the service start it and nothing else.

Node.js:

- AlmaLinux, RHEL, Rocky 9: `sudo dnf module reset nodejs && sudo dnf module enable nodejs:22 && sudo dnf install nodejs npm`
- Debian, Ubuntu: the distribution's Node.js may be too old (Ubuntu 24.04 has 18). Use Node.js 22
  from nodesource.com.
- Node somewhere else than `/usr/bin/node`: set `'browser' => ['node' => '/path/to/node']` in
  `config.php`, then run `browser:install` again. Root has to own it.

`browser:install` runs as root, so it stops if anybody but root can change Node, npm, the
program's `browser` folder or a folder above them. It names the one to put right.

If Chrome cannot start for want of a system library, `browser:check` names it and prints the
`dnf` or `apt` line.

Its visits reach your analytics like any visitor's. It calls itself `HeadlessChrome`, so you can
leave them out.

To take it out:

```
sudo rm -rf /opt/webgentic-local/browser/node_modules /opt/webgentic-local/browser/browsers
```

Then delete the line ending `browser/look.mjs` from `/etc/sudoers.d/webgentic-local` (with
`visudo -f`) and from `/etc/webgentic-local/generated/sudoers-webgentic-local`. `wgl uninstall`
removes the sudo rule itself; the downloaded files go when you delete the program's folder. Several
installs on one server share the download, and each needs `browser:install --instance <name>` for
its own sudo line.

## Upgrading

```
cd /opt/webgentic-local && sudo git fetch --tags && sudo git checkout <tag>
sudo php bin/wgl upgrade      # add --instance <name> for a named install
```

`upgrade` writes `web.php` again from `config.php` (new settings reach the interface), applies
database migrations as the agent user, refreshes the WordPress plugin if your site has a copy,
makes the preview folder if it is missing (and lets the service write it), and restarts the
service. Then run `sudo php bin/wgl doctor`. Read [CHANGELOG.md](CHANGELOG.md) first: a release
can ask for a change to your web server's settings or your PHP-FPM pool. Nothing updates itself.
Releases that fix a security problem are marked `[SECURITY]` there.

## Pull requests

If the website's code is also in a repository, a change can go there as a pull request, so your own
checks run on it before you publish. GitHub, GitHub Enterprise, Gitea and Forgejo; not GitLab yet.

```
sudo php bin/wgl pr:connect https://github.com/you/website.git --require-checks
```

It asks for an access token and keeps it in a file only the service can read. Use one for this
repository only, with permission to write contents and pull requests and to read checks. Webgentic
pushes only to branches whose names start with `webgentic/`, never to your main branch, and never
merges. `--base` names another main branch, `--repo-folder` and `--site-folder` say which folder is
which when they differ, and `--require-checks` makes Publish wait until the checks have passed.
`wgl pr:off` disconnects it and deletes the token.

## Image generation

A person can describe an image under the message box and have it made. It is off until you connect a key of your own,
from OpenAI or Google:

```
sudo php bin/wgl images:connect openai      # or: google
```

It asks for the key, checks the key and the model with a request that costs nothing, and keeps it in a file only the service can read.
After a reload the button **Image** is under the message box.

- **What it costs.** The service charges your account for each image. `--a-day 20` sets the most images in 24 hours for
  everybody together; without it the limit is 50. Set a limit in your account there too.
- **What is sent.** The words typed for the image and its shape, and nothing else: not your website, not the chat.
- **Where it goes.** The image becomes an attached file, checked like any other. It reaches your website only in a draft
  that somebody publishes.
- **Which model.** `--model <name>` picks another one from the same service.

`wgl images:connect` with nothing after it shows what is connected, and `wgl images:off` deletes the key.

## Attached files

People can attach up to 10 files of up to 99 MB to a message: pictures, PDF, Word (.docx), plain
text, and zips of those. They are uploaded in pieces of at most 2 MiB, judged by their contents
and kept outside the website, one folder for each conversation. Claude can read the files of the
conversation it is working in and cannot change them. To put an attached picture or PDF into the
website it asks for a copy in the change you review, and it is applied only when you approve.

| Setting | Default | |
|---|---|---|
| `files_root` | `<data_dir>-files` | Where attached files are kept. Keep it outside the document root and outside `data_dir`: the doctor warns about both. |
| `attachments.keep_days` | `30` | Whole days a sent file is kept, then deleted. The history shows it as no longer available. A file copied into the website by an approved change stays there. An upload that is never sent is deleted after two days. |

What the server needs:

- PHP's `zip` extension, for Word files and zips. Without it, pictures, PDF and text still work.
- The PHP-FPM pool the installer writes sets `upload_max_filesize = 4M`, `post_max_size = 6M` and
  `max_file_uploads = 1`. If you use your own pool, give it at least that: the interface tells
  the browser to use pieces that fit whatever PHP allows, down to 256 KiB.
- nginx refuses request bodies over 1 MB unless told otherwise. `server/nginx.conf` sets
  `client_max_body_size 6m;` for the interface.

## Removing it by hand

`sudo php bin/wgl uninstall` (see [What the quick way does](#what-the-quick-way-does)) is the way
to take Webgentic out. If it cannot run:

```
sudo systemctl disable --now wgl-agentd
sudo rm /etc/systemd/system/wgl-agentd.service /etc/php-fpm.d/wgl-web.conf /etc/sudoers.d/webgentic-local
sudo rm <the interface's virtual host>        # if it has an address of its own
sudo rm -r <your website>/webgentic             # if it is at /webgentic
sudo rm -r /etc/webgentic-local /var/lib/webgentic-local /var/lib/webgentic-local-stage \
    /var/lib/webgentic-local-files /var/lib/webgentic-local-preview
```

Then reload the web server and PHP-FPM, and take out any line you added to your website's virtual
host. The git repository at the site's root (`.git`) holds the history of every change; keep it or
remove it. Restore the content folders' original group if you want to: the installer printed
which folders it changed.

## Notes by distribution

| | AlmaLinux, RHEL, Rocky | Debian, Ubuntu |
|---|---|---|
| Web server user | `apache` (or `nginx`) | `www-data` |
| PHP-FPM pools | `/etc/php-fpm.d/` | `/etc/php/<version>/fpm/pool.d/` |
| PHP-FPM sockets | `/run/php-fpm/` | `/run/php/` |
| Apache config | `/etc/httpd/conf.d/` | `/etc/apache2/sites-available/` + `a2ensite` |

**SELinux.** Enforcing mode has not been tested. In that mode Apache needs
`httpd_can_network_connect` for the PHP-FPM socket if it is outside the usual directories, and
the data directories need suitable file contexts.

## Developing on Windows or macOS

PHP on Windows has no Unix sockets, so the service and the interface talk over TCP on
127.0.0.1 with a shared key. `bin/wgl install` picks this when it is not run as root on Linux.
It is for development only: the doctor reports it, and it must never be used on a server.
Sign in to Claude with `php bin/wgl claude:login --config <your config.php>`.
