#!/bin/sh
# Install Webgentic Local on a website, from its address:
#
#   sudo sh install.sh https://www.example.com             asks once, then installs
#   sudo sh install.sh https://www.example.com --dry-run   shows the plan, changes nothing
#
# It checks what the server has, asks before it adds a missing package with apt, and hands over
# to `wgl start`. Nothing is fetched from anywhere but the server's own apt sources.
set -eu

here=$(cd -- "$(dirname -- "$0")" && pwd -P)
site=
dry=
yes=

for word in "$@"; do
    case "$word" in
        https://*) site=$word ;;
        --dry-run) dry=1 ;;
        --yes) yes=1 ;;
    esac
done

if [ -z "$site" ]; then
    echo "Say which website, by its https address:"
    echo "  sudo sh install.sh https://www.example.com"
    exit 1
fi

if [ "$(id -u)" != 0 ]; then
    echo "Run this as root on the website's server: sudo sh install.sh $site"
    exit 1
fi

# Whoever can change these files, or a folder they are in, can change what runs as root here.
unsafe=$(find "$here" \( ! -user root -o ! -type l -perm /022 \) -print -quit)
above=$here
while [ -z "$unsafe" ] && [ "$above" != / ]; do
    above=$(dirname -- "$above")
    unsafe=$(find "$above" -maxdepth 0 \( ! -user root -o -perm /022 \) -print)
done

if [ -n "$unsafe" ]; then
    echo "$unsafe can be changed by a user other than root."
    echo "This runs as root, so nothing was changed."
    echo "Keep Webgentic Local in /opt, then run this and try again:"
    echo "  sudo chown -R root:root /opt/webgentic-local && sudo chmod -R go-w,a+rX /opt/webgentic-local"
    exit 1
fi

old() {
    echo "Webgentic Local needs PHP 8.3 or newer on the command line."
    echo "This server has $1. Nothing was changed."
    echo "Your website can stay on its own PHP: add a newer one beside it."
    exit 1
}

# It runs on 8.2, so a server that is about to move is not turned away.
ageing() {
    echo "Note: $1. Webgentic Local runs on it, but asks for 8.3 or newer:"
    echo "php.net stopped mending security faults in 8.2 on 31 December 2026."
}

# The website's own PHP is often the usual one here, with a newer one beside it: take the newest that will do.
php=php
if ! php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' 2>/dev/null; then
    for beside in 8.9 8.8 8.7 8.6 8.5 8.4 8.3; do
        if [ -x "/usr/bin/php$beside" ]; then
            php=/usr/bin/php$beside
            echo "The usual PHP here is an older one, so this uses $php."
            echo "Where these pages say: sudo php ... wgl, type: sudo $php ... wgl"
            break
        fi
    done
fi

need=
version=$("$php" -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null || true)

if [ -n "$version" ]; then
    "$php" -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' || old "PHP $version"
    [ "$version" != 8.2 ] || ageing "this server has PHP 8.2"
elif command -v apt-cache >/dev/null 2>&1; then
    # What apt would give, before asking it to.
    offer=$(apt-cache policy php-cli 2>/dev/null | sed -n 's/.*Candidate: \([0-9]*:\)\{0,1\}\([0-9]*\.[0-9]*\).*/\2/p')
    case "$offer" in
        ''|5.*|7.*|8.0|8.1) old "no PHP, and apt offers ${offer:-none}" ;;
        8.2) ageing "apt offers PHP 8.2 here" ;;
    esac
else
    old "no PHP"
fi

if command -v apt-get >/dev/null 2>&1; then
    [ -n "$version" ] || need="php-cli"
    "$php" -m 2>/dev/null | grep -qi '^pdo_sqlite$' || need="$need php${version}-sqlite3"
    "$php" -m 2>/dev/null | grep -qi '^mbstring$' || need="$need php${version}-mbstring"
    # A plain server often has no dom: XML files in a draft are checked with it.
    "$php" -m 2>/dev/null | grep -qi '^dom$' || need="$need php${version}-xml"
    # The interface needs a PHP-FPM as new as that too. An older one here belongs to the website, and
    # a removed one leaves its folder in /etc/php behind, so look for the program.
    fpm=$(find /usr/sbin -maxdepth 1 -name 'php-fpm[89].*' ! -name 'php-fpm8.[01]' 2>/dev/null || true)
    [ -n "$fpm" ] || need="$need php${version}-fpm"
    command -v git >/dev/null 2>&1 || need="$need git"
    command -v visudo >/dev/null 2>&1 || need="$need sudo"
fi

if [ -n "$need" ]; then
    echo "Before the plan, this server needs:$(echo " $need" | tr -s ' ')"
    if [ -n "$dry" ]; then
        echo "Without them the rest of the plan cannot be worked out. --dry-run: nothing was changed."
        exit 0
    fi
    if [ -z "$yes" ]; then
        printf 'Add them with apt-get now? The website is not changed yet. Type yes: '
        read -r answer
        [ "$answer" = yes ] || [ "$answer" = y ] || { echo "Nothing was changed."; exit 1; }
    fi
    echo "Adding them now. This takes a few minutes."
    export DEBIAN_FRONTEND=noninteractive
    apt-get -qq update || echo "apt-get update had a problem; carrying on with what it knows."
    # A new server is often busy with its own updates, so wait for apt's lock and do not give up.
    # shellcheck disable=SC2086
    apt-get -o DPkg::Lock::Timeout=600 -qqy install $need >/dev/null || { echo "apt-get could not add them. The website was not changed."; exit 1; }
fi

exec "$php" "$here/bin/wgl" start "$@"
