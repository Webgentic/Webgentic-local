# AlmaLinux, Rocky or RHEL 9, with Apache

It assumes your website already runs on this server under Apache with PHP-FPM. The steps are the
long way in [INSTALL.md](../../INSTALL.md) with the names these systems use.

## 1. Packages

PHP 8.3 or newer with SQLite. AlmaLinux 9 ships 8.0 by default; enable a newer module stream. This moves the whole
server, your website too. A second PHP beside it from Remi's packages is not something `setup` knows yet, so the files
for it are yours to place:

```
sudo dnf module reset php -y && sudo dnf module enable php:8.3 -y
sudo dnf install -y git php-cli php-fpm php-pdo php-mbstring php-zip mod_ssl certbot
```

`mod_substitute` and `mod_headers` come with `httpd` on AlmaLinux and are on by default.

## 2. Claude Code

The agent user must be able to run it, so install it for the whole server. Node.js 18 or newer:

```
sudo dnf install -y nodejs
sudo npm install -g @anthropic-ai/claude-code
claude --version          # 2.1.278 or newer
```

## 3. Webgentic Local

```
sudo git clone <repository-url> /opt/webgentic-local
sudo chmod -R a+rX /opt/webgentic-local
cd /opt/webgentic-local
sudo php bin/wgl install
```

Take the normal choice and Webgentic is at `/webgentic` on your website: nothing more to set up,
go to step 4. Only for an address of its own, point a DNS name (for example
`agent.example.com`) at the server, then get a certificate. `--standalone` needs port 80 free for
a moment; otherwise use `--webroot` with any vhost that answers on that name.

```
sudo certbot certonly --standalone -d agent.example.com
```

## 4. Put everything in place

```
sudo php bin/wgl setup        # shows the plan, then asks
sudo php bin/wgl doctor
```

At `/webgentic`, `setup` makes the folder `webgentic` in the website. It prints any line your
website's own `<VirtualHost>` still needs: for Drupal, Magento or plain PHP, the include that puts
the **Edit with AI** button on your pages. The hardening include (`server/apache.conf`) is worth
adding too. Add them, then `sudo apachectl configtest && sudo systemctl reload httpd`.

## 5. Sign in

Open the interface's address, enter the claim code from step 3, then sign in to Claude on the
server:

```
sudo php bin/wgl claude:login
```

## SELinux

AlmaLinux runs SELinux in enforcing mode by default. Webgentic Local has been tried in permissive
mode only, and has no policy for enforcing mode yet. If you keep enforcing, expect to label the
data folders and allow Apache to reach the PHP-FPM socket.
