# Ubuntu 24.04 or Debian 12, with Apache (Hetzner, DigitalOcean, any VPS)

Followed from start to finish on a clean Ubuntu 24.04 server with WordPress, up to Claude's own
sign-in page. Debian 12 has not been tried: if a step differs on yours, please open an issue.

It assumes your website already runs on this server under Apache with PHP-FPM. After steps 1 and
2, `install.sh` can do steps 3 and 4 in one command (see [INSTALL.md](../../INSTALL.md)). This
page is the long way.

## 1. Packages

Ubuntu 24.04 ships PHP 8.3 and Debian 13 ships 8.4: use that number in the names below. Debian 12 ships 8.2, which runs
with a warning.

```
sudo apt update
sudo apt install -y git php8.3-cli php8.3-fpm php8.3-sqlite3 php8.3-mbstring php8.3-zip certbot
sudo a2enmod proxy_fcgi headers ssl substitute
sudo systemctl reload apache2
```

## 2. Claude Code

From Anthropic's own package repository. It needs no Node.js, and `apt upgrade` keeps it current:

```
sudo install -d -m 0755 /etc/apt/keyrings
sudo curl -fsSL https://downloads.claude.ai/keys/claude-code.asc -o /etc/apt/keyrings/claude-code.asc
echo 'deb [signed-by=/etc/apt/keyrings/claude-code.asc] https://downloads.claude.ai/claude-code/apt/stable stable main' | sudo tee /etc/apt/sources.list.d/claude-code.list
sudo apt update && sudo apt install -y claude-code
claude --version                        # 2.1.278 or newer
```

## 3. Webgentic Local

```
sudo git clone <repository-url> /opt/webgentic-local
sudo chmod -R a+rX /opt/webgentic-local
cd /opt/webgentic-local
sudo php bin/wgl install
```

The web server's user on Debian and Ubuntu is `www-data`; the installer suggests it.

Take the normal choice and Webgentic is at `/webgentic` on your website. Only for an address of
its own, point a DNS name at the server and get a certificate:

```
sudo certbot certonly --standalone -d agent.example.com
```

## 4. Put everything in place

```
sudo php bin/wgl setup
sudo php bin/wgl doctor
```

At `/webgentic`, `setup` makes the folder `webgentic` in the website and edits no virtual host.
With an address of its own it writes a vhost to `/etc/apache2/sites-available/` and enables it
with `a2ensite`. Add any line it prints to your website's own vhost (`server/apache.conf`, for
hardening, is worth adding in both cases), then
`sudo apache2ctl configtest && sudo systemctl reload apache2`.

## 5. Sign in

Open the interface, enter the claim code, then on the server:

```
sudo php bin/wgl claude:login
```
