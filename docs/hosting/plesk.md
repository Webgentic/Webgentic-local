# Plesk, with root

Written, not yet run end to end on a Plesk server.

- **PHP.** Plesk's PHP 8.3 or newer, with `pdo_sqlite`, `mbstring` and `zip`. Its CLI is at
  `/opt/plesk/php/8.3/bin/php`.
- **The interface's address.** Normally `/webgentic` on the website: `setup` makes a folder in the
  document root and checks that it answers, and prints what to add if it does not. For an address
  of its own, add a subdomain in Plesk (for example `agent.example.com`) with
  a Let's Encrypt certificate. In that subdomain's **Apache & nginx Settings**, put the lines
  from inside `<VirtualHost>` in `/etc/webgentic-local/generated/apache-ui-vhost.conf` under
  *Additional Apache directives for HTTPS*. Turn off nginx proxying for that subdomain, or serve
  it from nginx with `server/nginx.conf` as the starting point.
- **The PHP-FPM pool.** Plesk manages its own pools. Run Webgentic's pool beside them with the
  system PHP-FPM, as `wgl-web`, and point the handler line at its socket.
- **The Edit with AI button.** On WordPress it comes from the plugin. On other sites, add the
  lines of `apache-dock-tag.conf` to the main domain's *Additional Apache directives*.
- **Hardening.** Add the contents of `server/apache.conf` to the main domain's directives.

Then `sudo php bin/wgl doctor` and `sudo php bin/wgl claude:login`.
