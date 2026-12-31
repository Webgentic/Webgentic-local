# cPanel/WHM, with root

Written, not yet run end to end on a cPanel server. cPanel rewrites Apache's configuration
itself, so everything goes in the places cPanel keeps.

- **PHP.** Use an EasyApache 4 PHP of 8.3 or newer (`ea-php83` or later) with `pdo_sqlite`,
  `mbstring` and `zip`. Run the CLI with its full path, for example
  `/opt/cpanel/ea-php83/root/usr/bin/php bin/wgl install`.
- **The website's user** is the cPanel account (`/home/<account>/public_html`). The installer
  suggests it.
- **The interface's address.** Normally `/webgentic` on the website: `setup` makes a folder in
  `public_html` and checks that it answers. cPanel often closes `public_html` to other users; then
  `setup` says so, and `apache-path.conf` goes in the main domain's `userdata` folder, as below.
  For an address of its own, make a subdomain in cPanel (for example `agent.example.com`) and
  let AutoSSL issue its certificate. Then make that subdomain serve Webgentic: put the lines
  from inside `<VirtualHost>` in `/etc/webgentic-local/generated/apache-ui-vhost.conf`
  (DocumentRoot, `<Directory>`, the PHP handler) in
  `/etc/apache2/conf.d/userdata/ssl/2_4/<account>/agent.example.com/webgentic.conf`, and run
  `/scripts/rebuildhttpdconf && systemctl reload httpd`. Files there survive cPanel rebuilds.
- **The PHP-FPM pool.** cPanel's own pools live in `/opt/cpanel/ea-phpXX/root/etc/php-fpm.d/`.
  Copy the generated pool there and restart `ea-phpXX-php-fpm`. Keep its user `wgl-web`: the
  pool must not run as the cPanel account.
- **The Edit with AI button.** On WordPress it comes from the plugin (`setup` copies it). On other
  sites, put `apache-dock-tag.conf`, the include that adds it, in the main domain's `userdata`
  folder.
- **Hardening.** Put `server/apache.conf` in the main domain's `userdata` folder too.

`sudo php bin/wgl setup --dry-run` shows what it can do for you. On cPanel, prefer the
`userdata` folders to the files it would write in `/etc/httpd/conf.d/`. Then `sudo php bin/wgl
doctor` and `sudo php bin/wgl claude:login`, with the same full path to PHP.
