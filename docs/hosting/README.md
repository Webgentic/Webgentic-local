# Where Webgentic Local runs

Webgentic Local needs root on the server that holds your website: it creates Unix users and groups
of its own and runs a small service. That rules out shared and managed hosting, and suits any
server you control.

| Your hosting | Works | Recipe | Tested |
|---|---|---|---|
| Ubuntu 24.04 or Debian 12 with Apache (any VPS) | yes | [ubuntu-debian.md](ubuntu-debian.md) | Ubuntu 24.04, up to Claude's sign-in page; Debian 12 not yet |
| AlmaLinux, Rocky or RHEL 9 with Apache | yes | [almalinux.md](almalinux.md) | AlmaLinux 9.9 with PHP 8.4 |
| cPanel/WHM, with root | yes, by hand | [cpanel-whm.md](cpanel-whm.md) | written, not yet run |
| Plesk, with root | yes, by hand | [plesk.md](plesk.md) | written, not yet run |
| nginx in place of Apache | yes | [INSTALL.md](../../INSTALL.md) and `server/nginx.conf` | the rules are tested; no recipe yet |
| Managed WordPress (WP Engine, Kinsta, Flywheel) or shared hosting without root | no | | |
| Docker or Coolify | not yet | | |

On Ubuntu and Debian, `install.sh` does the whole install in one command: see
[INSTALL.md](../../INSTALL.md). Everywhere else, each recipe ends the same way:

```
sudo php bin/wgl setup
sudo php bin/wgl doctor
sudo php bin/wgl claude:login
```

and then you open your site and press **Edit with AI**.
