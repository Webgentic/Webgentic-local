<?php

declare(strict_types=1);

/**
 * Plugin Name: Webgentic Local, identity bridge
 * Description: Webgentic Local on your WordPress site: sign in with your WordPress admin account,
 *              the drawer on your pages, a private preview of a change before you approve it, and
 *              page content for "Edit on the page".
 * Version:     0.7.0
 * Requires PHP: 7.4
 *
 * ---------------------------------------------------------------------------------------
 * INSTALL: copy this file to wp-content/mu-plugins/ (create the directory if it does not
 * exist). The plugin reads its shared secret from a PHP file outside the website's files, one
 * the web server cannot serve and other sites on the machine cannot read, for example
 * /etc/webgentic-local/cms-secret.php:
 *
 *     <?php return ['secret' => '<auth.cms_shared_secret from the Webgentic config>',
 *                   'return_url' => 'https://your-site/webgentic-local/auth/cms/callback'];
 *
 * Make it readable by the user PHP runs as and nobody else (chmod 0640). `php bin/wgl install`
 * writes this file for you. To keep it somewhere else, add this line to wp-config.php:
 *
 *     define('WEBGENTIC_LOCAL_SECRET_FILE', '/path/to/cms-secret.php');
 *
 * The plugin signs nothing if the file is missing, unreadable, or inside the WordPress
 * directory. A secret under the document root can be downloaded through a backup, a server
 * misconfiguration or a directory listing, and with it anyone could forge an administrator
 * sign-in.
 *
 * A WordPress administrator can only sign in after the owner approves their address with
 * `php bin/wgl user:add --cms <email>`.
 *
 * ---------------------------------------------------------------------------------------
 * HOW THE SIGN-IN WORKS
 *
 * Webgentic does not load wp-load.php to call wp_get_current_user(), because that would give
 * its web tier the database credentials in wp-config.php. Instead this plugin states who the
 * user is, from inside WordPress where the capability check lives, and Webgentic verifies a
 * signed ticket.
 *
 * Four rules in the code below:
 *
 *   1. current_user_can('manage_options') is the check. WordPress uses the same capability to
 *      decide who may edit theme files, which is the authority being passed on. A second
 *      definition of "administrator" would be a second thing to get wrong.
 *   2. The return URL comes from the secret file, never from the query string, so the request
 *      cannot choose where the ticket is sent.
 *   3. The state is passed through unchecked. Webgentic created it and accepts it once, so
 *      this side does not need to store it.
 *   4. The ticket expires after 120 seconds and is signed, not encrypted. It holds no secret,
 *      only a short-lived statement of who the user is.
 *
 * This file is plain procedural PHP, works on PHP 7.4 and uses no dependencies, because it
 * runs inside someone else's WordPress on whatever PHP that site has.
 */

if (!defined('ABSPATH')) {
    exit;
}

const WGL_BRIDGE_TTL = 120;

/**
 * Read the secret file. Returns null when the bridge is not configured, which is the normal
 * case on a site whose owner signs in with a local Webgentic account.
 *
 * @return array{secret: string, return_url: string, preview_root: string, own_git: string}|null
 */
function wgl_bridge_config(): ?array
{
    static $config = false;

    if ($config !== false) {
        /** @var array{secret: string, return_url: string, preview_root: string, own_git: string}|null $config */
        return $config;
    }

    $config = null;
    $path = defined('WEBGENTIC_LOCAL_SECRET_FILE') && is_string(WEBGENTIC_LOCAL_SECRET_FILE)
        ? WEBGENTIC_LOCAL_SECRET_FILE
        : '/etc/webgentic-local/cms-secret.php';

    if ($path === '' || !is_file($path) || !is_readable($path) || wgl_bridge_inside_site($path)) {
        return null;
    }

    /** @psalm-suppress UnresolvableInclude */
    $values = require $path;

    if (!is_array($values)) {
        return null;
    }

    $secret = isset($values['secret']) && is_string($values['secret']) ? $values['secret'] : '';
    $returnUrl = isset($values['return_url']) && is_string($values['return_url'])
        ? $values['return_url']
        : '';

    // A short secret is a configuration mistake. Refuse it rather than sign tickets with
    // something guessable.
    if (strlen($secret) < 32 || $returnUrl === '') {
        return null;
    }

    // The return URL comes only from this root-owned file, never from a request. It may be on
    // its own hostname (the recommended set-up), but it must use https unless it is this
    // site's own host, so a signed statement about an administrator never travels in clear.
    $siteHost = wp_parse_url(home_url(), PHP_URL_HOST);
    $returnHost = wp_parse_url($returnUrl, PHP_URL_HOST);
    $returnScheme = wp_parse_url($returnUrl, PHP_URL_SCHEME);

    if (!is_string($returnHost) || $returnHost === '') {
        return null;
    }

    $sameHost = is_string($siteHost) && strcasecmp($siteHost, $returnHost) === 0;

    if (!$sameHost && $returnScheme !== 'https') {
        return null;
    }

    // Where Webgentic makes preview copies of a waiting change (0.3). Optional: without it there
    // is no preview on the page, only what the drawer can show in the browser.
    $previewRoot = isset($values['preview_root']) && is_string($values['preview_root']) ? $values['preview_root'] : '';

    // The .git folder Webgentic's installer started, when it started one.
    $ownGit = isset($values['own_git']) && is_string($values['own_git']) ? $values['own_git'] : '';

    $config = ['secret' => $secret, 'return_url' => $returnUrl, 'preview_root' => $previewRoot, 'own_git' => $ownGit];

    return $config;
}

/**
 * WordPress stops its automatic updates, security releases included, when it finds a .git
 * folder in or above the site: it takes the site for a developer's working copy. The one
 * Webgentic's installer makes, to record and undo published changes, is not that. So the same
 * walk is done again without that one folder: any other repository, in or above the site or
 * the folder being updated, still stops updates as before.
 *
 * @param mixed $checkout What WordPress found.
 * @param mixed $context  The folder being updated.
 */
function wgl_bridge_keep_updates($checkout, $context = '')
{
    $config = $checkout ? wgl_bridge_config() : null;
    $ours = $config !== null && $config['own_git'] !== '' ? realpath($config['own_git']) : false;

    if ($ours === false) {
        return $checkout;
    }

    foreach (array_unique([rtrim(ABSPATH, '/\\'), rtrim((string) $context, '/\\')]) as $dir) {
        while ($dir !== '') {
            foreach (['.svn', '.git', '.hg', '.bzr'] as $name) {
                if (@file_exists($dir . '/' . $name) && realpath($dir . '/' . $name) !== $ours) {
                    return $checkout;
                }
            }

            $parent = dirname($dir);

            if ($parent === $dir) {
                break;
            }

            $dir = $parent;
        }
    }

    return false;
}

add_filter('automatic_updates_is_vcs_checkout', 'wgl_bridge_keep_updates', 10, 2);

/**
 * Is this path inside the WordPress directory? Compared after resolving symlinks and ".." so
 * neither can be used to smuggle the file under the web root.
 */
function wgl_bridge_inside_site(string $path): bool
{
    $file = realpath($path);
    $site = realpath(ABSPATH);

    if ($file === false || $site === false) {
        // Cannot prove it is outside, so treat it as inside.
        return true;
    }

    $file = rtrim(str_replace('\\', '/', $file), '/') . '/';
    $site = rtrim(str_replace('\\', '/', $site), '/') . '/';

    return strncasecmp($file, $site, strlen($site)) === 0;
}

function wgl_bridge_base64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/**
 * admin-post.php?action=wgl_signin&state=<state>
 *
 * This signs a ticket, so it is registered for logged-in people only. WordPress's own
 * authentication is the gate, so there must be no path that skips it.
 */
function wgl_bridge_signin(): void
{
    $config = wgl_bridge_config();

    if ($config === null) {
        wp_die(
            esc_html__(
                'The Webgentic Local bridge is not configured on this site. Ask whoever '
                . 'installed it to create the secret file described at the top of the plugin.',
                'webgentic-local'
            ),
            '',
            ['response' => 500]
        );
    }

    // The capability check. Do not test a role name: roles can be edited, and manage_options
    // is the specific authority being passed on.
    if (!current_user_can('manage_options')) {
        wp_die(
            esc_html__(
                'Only an administrator can sign in to Webgentic Local.',
                'webgentic-local'
            ),
            '',
            ['response' => 403]
        );
    }

    $user = wp_get_current_user();
    $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash((string) $_GET['state'])) : '';

    // The state is passed through, not validated here: Webgentic created it and accepts it
    // once. Check the length only, so a malformed request fails early.
    if ($state === '' || strlen($state) < 20 || strlen($state) > 200) {
        wp_die(
            esc_html__('That sign-in link is not valid. Start again from Webgentic Local.', 'webgentic-local'),
            '',
            ['response' => 400]
        );
    }

    $claims = [
        'state' => $state,
        'uid' => (string) $user->ID,
        'login' => $user->user_login,
        'email' => $user->user_email,
        'name' => $user->display_name,
        'exp' => time() + WGL_BRIDGE_TTL,
        'iss' => 'wordpress',
    ];

    $payload = wp_json_encode($claims);

    if (!is_string($payload)) {
        wp_die(esc_html__('Could not build the sign-in token.', 'webgentic-local'), '', ['response' => 500]);
    }

    $ticket = wgl_bridge_base64url($payload)
        . '.' . wgl_bridge_base64url(hash_hmac('sha256', $payload, $config['secret'], true));

    // The return URL comes from the secret file. wp_safe_redirect() allows only this host and
    // the one the secret file names.
    $returnHost = (string) wp_parse_url($config['return_url'], PHP_URL_HOST);
    add_filter('allowed_redirect_hosts', static function ($hosts) use ($returnHost) {
        $hosts[] = $returnHost;

        return $hosts;
    });
    wp_safe_redirect(add_query_arg(
        ['ticket' => $ticket, 'state' => $state],
        $config['return_url']
    ));
    exit;
}

add_action('admin_post_wgl_signin', 'wgl_bridge_signin');

/**
 * The same address for a person not signed in to WordPress: to the WordPress login and back.
 * It reads no secret, checks nothing and signs nothing. The return address is built here; only
 * the state comes from the request, and only in the shape Webgentic makes it.
 */
function wgl_bridge_signin_first(): void
{
    $state = isset($_GET['state']) && is_string($_GET['state']) ? wp_unslash($_GET['state']) : '';
    $back = admin_url('admin-post.php?action=wgl_signin');

    if (preg_match('/^[A-Za-z0-9_-]{20,200}\z/', $state) === 1) {
        $back = add_query_arg('state', $state, $back);
    }

    wp_safe_redirect(wp_login_url($back));
    exit;
}

add_action('admin_post_nopriv_wgl_signin', 'wgl_bridge_signin_first');

/**
 * The interface's address, from the return URL in the secret file: everything before
 * /auth/cms/callback. Null when the bridge is not configured.
 */
function wgl_bridge_ui_base(): ?string
{
    $config = wgl_bridge_config();

    if ($config === null) {
        return null;
    }

    $base = preg_replace('#/auth/cms/callback/?$#', '', $config['return_url']);

    if (!is_string($base) || $base === $config['return_url'] || !preg_match('#^https?://#i', $base)) {
        return null;
    }

    return rtrim($base, '/');
}

/**
 * Whether this person gets the Webgentic drawer and the admin bar item: an administrator
 * (the same capability the sign-in checks), on a site where the bridge is configured, unless
 * wp-config.php sets WEBGENTIC_LOCAL_DOCK to false.
 */
function wgl_bridge_dock_allowed(): bool
{
    if (defined('WEBGENTIC_LOCAL_DOCK') && WEBGENTIC_LOCAL_DOCK === false) {
        return false;
    }

    return is_user_logged_in() && current_user_can('manage_options') && wgl_bridge_ui_base() !== null;
}

/**
 * The drawer on the site's own pages: one script tag, for administrators only, at the end of
 * every front-end page. The script draws an "Edit with AI" button and, when it is pressed, the
 * interface in a frame in a window at the bottom right. Visitors never get the tag, and page caches
 * do not store pages for signed-in administrators.
 *
 * The attributes ask page optimisers to leave the tag alone (NitroPack, WP Rocket, LiteSpeed,
 * Cloudflare Rocket Loader). data-base names the interface, so the drawer still finds it if an
 * optimiser serves a copy of the script from its own CDN.
 */
function wgl_bridge_dock(): void
{
    if (is_admin() || !wgl_bridge_dock_allowed()) {
        return;
    }

    $base = (string) wgl_bridge_ui_base();

    printf(
        '<script src="%s" data-base="%s" data-show="always" data-cfasync="false" data-no-optimize="1" '
        . 'data-no-defer="1" data-no-minify="1" nitro-exclude defer></script>' . "\n",
        esc_url($base . '/assets/dock.js'),
        esc_attr($base)
    );
}

add_action('wp_footer', 'wgl_bridge_dock', 99);

/**
 * "Webgentic" in the admin bar. On the site's own pages it opens the drawer (the drawer's
 * script catches links ending in #webgentic); in wp-admin it opens the site's home page with the
 * drawer open. A second item opens the full interface in a tab of its own.
 */
function wgl_bridge_admin_bar(WP_Admin_Bar $bar): void
{
    if (!wgl_bridge_dock_allowed()) {
        return;
    }

    $base = (string) wgl_bridge_ui_base();

    $bar->add_node([
        'id' => 'webgentic-local',
        'title' => esc_html__('Webgentic', 'webgentic-local'),
        'href' => is_admin() ? esc_url(home_url('/#webgentic')) : '#webgentic',
        'meta' => ['title' => esc_attr__('Describe a change to this site', 'webgentic-local')],
    ]);
    $bar->add_node([
        'parent' => 'webgentic-local',
        'id' => 'webgentic-local-full',
        'title' => esc_html__('Open the full page', 'webgentic-local'),
        'href' => esc_url($base . '/'),
        'meta' => ['target' => '_blank', 'rel' => 'noopener'],
    ]);
}

add_action('admin_bar_menu', 'wgl_bridge_admin_bar', 80);

/*
 * ---------------------------------------------------------------------------------------
 * PREVIEW ON THE PAGE (0.3)
 *
 * Before approving a change, the owner can see it on the site. Webgentic makes a private copy
 * of the theme with the waiting files in it, in a folder named after a random token, under the
 * preview_root the secret file names. The drawer keeps the token in the wgl_preview cookie.
 * On a front-end page request with that cookie, from a signed-in administrator, this plugin
 * points WordPress at the copy instead of the live theme folder, for that one request.
 *
 * Rules, in the code below:
 *   1. Administrators only (the manage_options check the sign-in uses), front-end GET requests
 *      only. wp-admin, AJAX, REST, cron and every visitor see the live theme.
 *   2. The folder is found by the token's SHA-256, never by a name from the request, and must
 *      hold a manifest that has not expired. Webgentic deletes the copy on approve or reject.
 *   3. Nothing previewed is cached: no-store headers, DONOTCACHEPAGE, and noindex.
 *   4. The copy holds only files Webgentic judged safe to show before approval (no new PHP
 *      code, no new script); everything else in it is a link to the live file.
 *   5. A waiting change to a page's words (0.5) is shown the same way, to the same person: the
 *      page's title and content are replaced in memory for the one request.
 * ---------------------------------------------------------------------------------------
 */

/** The folder outside the website that Webgentic puts previews in, or '' when there is none this site can use. */
function wgl_bridge_preview_root(): string
{
    $config = wgl_bridge_config();
    $root = $config !== null ? rtrim($config['preview_root'], '/') : '';

    // An absolute path (a drive letter is allowed so the test suite runs on Windows too).
    return $root !== '' && preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $root) === 1 && is_dir($root) && !wgl_bridge_inside_site($root) ? $root : '';
}

/**
 * The preview this request asks for, or null: the copy's folder, its themes folder and its
 * manifest.
 *
 * @return array{folder: string, themes_root: string, change: int, themes: list<string>, pages: list<int>}|null
 */
function wgl_bridge_preview_request(): ?array
{
    $token = isset($_COOKIE['wgl_preview']) && is_string($_COOKIE['wgl_preview']) ? $_COOKIE['wgl_preview'] : '';

    if (preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
        return null;
    }

    $root = wgl_bridge_preview_root();

    if ($root === '') {
        return null;
    }

    $folder = $root . '/' . hash('sha256', $token);
    $manifestFile = $folder . '/manifest.json';

    if (!is_file($manifestFile) || is_link($manifestFile)) {
        return null;
    }

    $manifest = json_decode((string) file_get_contents($manifestFile, false, null, 0, 65536), true);

    if (!is_array($manifest) || (int) ($manifest['expires'] ?? 0) < time() || !is_array($manifest['themes'] ?? null)) {
        return null;
    }

    $themes = array_values(array_filter($manifest['themes'], static function ($name): bool {
        return is_string($name) && preg_match('/^[A-Za-z0-9._-]+$/D', $name) === 1 && $name !== '.' && $name !== '..';
    }));

    return [
        'folder' => $folder,
        'themes_root' => $folder . '/themes',
        'change' => (int) ($manifest['change'] ?? 0),
        'themes' => $themes,
        'pages' => array_values(array_filter((array) ($manifest['pages'] ?? []), 'is_int')),
    ];
}

/**
 * Whether this request is the Webgentic service taking a picture of one draft: a cookie signed with
 * the shared secret, for this draft's token only, that runs out in ten minutes. It lets the request
 * see that draft and nothing else: nobody is signed in by it.
 */
function wgl_bridge_look_allowed(): bool
{
    $config = wgl_bridge_config();
    $look = isset($_COOKIE['wgl_look']) && is_string($_COOKIE['wgl_look']) ? $_COOKIE['wgl_look'] : '';
    $token = isset($_COOKIE['wgl_preview']) && is_string($_COOKIE['wgl_preview']) ? $_COOKIE['wgl_preview'] : '';

    if ($config === null || preg_match('/^(\d{10})\.([0-9a-f]{64})$/D', $look, $m) !== 1) {
        return false;
    }

    $left = (int) $m[1] - time();

    return $left > 0 && $left <= 660 && hash_equals(hash_hmac('sha256', 'look|' . $token . '|' . $m[1], $config['secret']), $m[2]);
}

/**
 * Point WordPress at the preview copy of the theme, for this request only. Runs on setup_theme,
 * which comes after the user is known and before the theme's own code loads.
 */
function wgl_bridge_preview_setup(): void
{
    if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)
        || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || (defined('WP_CLI') && WP_CLI)
        || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET'
        || strpos((string) ($_SERVER['REQUEST_URI'] ?? ''), '/wp-json/') !== false
        // The REST API's other address. It is not known to be one yet when this runs.
        || isset($_GET['rest_route'])
    ) {
        return;
    }

    $preview = wgl_bridge_preview_request();

    if ($preview === null || (!wgl_bridge_look_allowed() && (!is_user_logged_in() || !current_user_can('manage_options')))) {
        return;
    }

    $stylesheet = (string) get_option('stylesheet');
    $template = (string) get_option('template');
    $root = $preview['themes_root'];
    $swapStylesheet = in_array($stylesheet, $preview['themes'], true) && is_file($root . '/' . $stylesheet . '/style.css');
    $swapTemplate = in_array($template, $preview['themes'], true) && is_file($root . '/' . $template . '/style.css');

    $swapTheme = $swapStylesheet || $swapTemplate;

    // The live addresses, taken before the swap: pictures, fonts and stylesheets still load
    // from the live theme. Only what PHP reads comes from the copy.
    $liveStylesheetUri = get_theme_root_uri($stylesheet);
    $liveTemplateUri = get_theme_root_uri($template);

    if ($swapTheme && !register_theme_directory($root)) {
        $swapTheme = $swapStylesheet = $swapTemplate = false;
    }

    if (!$swapTheme && $preview['pages'] === []) {
        return;
    }

    if ($preview['pages'] !== []) {
        wgl_bridge_preview_pages($preview['folder'], $preview['pages']);
    }

    if ($swapStylesheet) {
        add_filter('pre_option_stylesheet_root', static function () use ($root): string {
            return $root;
        });
    }

    if ($swapTemplate) {
        add_filter('pre_option_template_root', static function () use ($root): string {
            return $root;
        });
    }

    $swapTheme && add_filter('theme_root_uri', static function ($uri, $siteUrl = '', $which = '') use ($root, $stylesheet, $template, $swapStylesheet, $swapTemplate, $liveStylesheetUri, $liveTemplateUri) {
        if ($swapStylesheet && $which === $stylesheet) {
            return $liveStylesheetUri;
        }

        if ($swapTemplate && $which === $template) {
            return $liveTemplateUri;
        }

        return $uri === $root ? content_url('themes') : $uri;
    }, 10, 3);

    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }

    if (!headers_sent()) {
        nocache_headers();
        header('Cache-Control: no-store, private, max-age=0');
        header('Vary: Cookie');
        header('X-Robots-Tag: noindex, nofollow');
    }

    $change = $preview['change'];

    // The drawer reads this to know the page it is on was rendered from the copy.
    add_action('wp_head', static function () use ($change): void {
        printf('<meta name="webgentic-preview" content="%d">' . "\n", (int) $change);
        echo '<meta name="robots" content="noindex, nofollow">' . "\n";
    }, 1);
}

add_action('setup_theme', 'wgl_bridge_preview_setup', 1);

/**
 * Show the waiting words of a page, for this request only: the page is read from the database
 * and its title and content replaced in memory. Nothing is written.
 *
 * @param list<int> $pages
 */
function wgl_bridge_preview_pages(string $folder, array $pages): void
{
    $waits = static function ($post) use ($pages): bool {
        return is_object($post) && in_array((int) $post->ID, $pages, true) && in_array($post->post_type, ['page', 'post', 'product'], true);
    };
    $show = static function ($post) use ($folder): void {
        $file = $folder . '/page-' . (int) $post->ID . '.json';
        $fields = is_file($file) && !is_link($file) ? json_decode((string) file_get_contents($file, false, null, 0, 6000000), true) : null;

        foreach (['title' => 'post_title', 'content' => 'post_content'] as $field => $column) {
            if (is_array($fields) && isset($fields[$field]) && is_string($fields[$field])) {
                $post->{$column} = $fields[$field];
            }
        }
    };

    // Copies, and nothing added to the object cache: visitors may be served from it.
    wp_suspend_cache_addition(true);
    wgl_bridge_preview_menus($folder, $pages);
    add_filter('the_posts', static function ($posts) use ($waits, $show) {
        foreach (is_array($posts) ? $posts : [] as $index => $post) {
            if ($waits($post)) {
                $posts[$index] = clone $post;
                $show($posts[$index]);
            }
        }

        return $posts;
    }, 1);

    // With no excerpt of its own (a product's short description) WordPress makes one from the
    // content, and a block theme asks for it by number: that reads the page again, as it is live.
    // The words go into that copy before WordPress makes the excerpt from it, at 10.
    add_filter('get_the_excerpt', static function ($excerpt, $post = null) use ($waits, $show) {
        if ($waits($post)) {
            $show($post);
        }

        return $excerpt;
    }, 1, 2);
}

/**
 * Show a waiting menu in a preview. A navigation block reads its menu by number, past the query
 * filters, so the block is given the waiting entries as its own.
 *
 * @param list<int> $pages
 */
function wgl_bridge_preview_menus(string $folder, array $pages): void
{
    add_filter('render_block_data', static function ($block) use ($folder, $pages) {
        if (!is_array($block) || ($block['blockName'] ?? '') !== 'core/navigation') {
            return $block;
        }

        $id = (int) ($block['attrs']['ref'] ?? 0);

        if ($id === 0 && ($block['innerBlocks'] ?? []) === []) {
            $newest = get_posts(['post_type' => ['wp_navigation'], 'post_status' => ['publish'], 'numberposts' => 1,
                'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => true]);
            $id = isset($newest[0]) ? (int) $newest[0]->ID : 0;
        }

        $file = $folder . '/page-' . $id . '.json';
        $fields = in_array($id, $pages, true) && is_file($file) && !is_link($file)
            ? json_decode((string) file_get_contents($file, false, null, 0, 6000000), true) : null;

        if (!is_array($fields) || !is_string($fields['content'] ?? null)) {
            return $block;
        }

        $inner = parse_blocks($fields['content']);
        unset($block['attrs']['ref']);
        $block['innerBlocks'] = $inner;
        $block['innerContent'] = array_fill(0, count($inner), null);

        return $block;
    });
}

/* ---------------------------------------------------------------------------------------
 * PAGE CONTENT FOR "EDIT ON THE PAGE" (0.4)
 *
 * When a person edits words on a page and those words are in WordPress's own page content,
 * the Webgentic service finds them and, after the person approves the change, writes them back
 * here. It calls this address on the website itself:
 *
 *     POST /wp-admin/admin-post.php?action=wgl_content
 *
 * Every request is signed with the same secret as the sign-in (HMAC-SHA256 of the body, in the
 * X-Webgentic-Signature header), carries its time and a single-use nonce, and is refused
 * otherwise. Only the content and title of pages, posts, reusable blocks, templates, template
 * parts and navigation menus that are published or private (and have no password) can be read
 * or written; a write names the value it replaces (its SHA-256) and is refused if the page
 * changed since. On a shop, a product's name and description too, saved by WooCommerce and refused
 * when the save would change anything else of it. A page made with a page builder that keeps its own copy of the text (Elementor
 * and others) is never written. WordPress keeps a revision of each write, as for any edit.
 *
 * WHAT A PLAN WORKS ON (0.6)
 *
 *   things   every published page, post and product with its words, and the pictures of the media
 *            library, 200 to a request. Never a price, stock, an order or a customer.
 *   A plan may also write a product's short description, its search title and description, and the
 *   description of a picture ("attachment/44/alt").
 *
 * NEW PAGES AND PICTURES (0.5)
 *
 *   create   a new page or post, always as a draft, with WordPress's own content filter on.
 *   status   (write to "page/12/status") that draft to published and back, and nothing else:
 *            only a page Webgentic made, and only while it still holds the reviewed words.
 *   discard  the draft to the bin, when the change that made it is rejected.
 *   remove   on Undo, the draft to the bin while no person has worked on it. Never for good.
 *   pages    the published pages and posts, so the AI can read them. No drafts, no other kinds.
 *   media    a picture (JPEG, PNG, WebP or GIF) into the media library, and out again while no
 *            page uses it. Only a picture Webgentic added can be taken out. Until its change is
 *            published the file itself is kept outside the website and shown to editors only:
 *            media_place puts it at its address, media_hide takes it away from there again.
 *   media_list  the pictures the media library has already, the newest first, to choose one from.
 *   forms    the ids and titles of the site's contact forms, to place one on a page (see FORMS).
 */

const WGL_CONTENT_TYPES = ['page', 'post', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation'];
const WGL_CONTENT_STATUSES = ['publish', 'private'];

/**
 * The only two things of a WooCommerce product Webgentic may write, each with WooCommerce's own
 * setter and its own name for the field. Everything else of a product is refused.
 * Its category and its picture are written separately, by wgl_bridge_category_answer() and
 * wgl_bridge_picture_answer().
 */
const WGL_PRODUCT_FIELDS = ['title' => ['set_name', 'name'], 'content' => ['set_description', 'description'], 'excerpt' => ['set_short_description', 'short_description']];
/** Where WordPress keeps each of the words a write may name. */
const WGL_CONTENT_COLUMNS = ['title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt'];
const WGL_THINGS_A_PAGE = 200;
const WGL_CONTENT_MAX = 3000000;
const WGL_MEDIA_MAX = 8000000;
const WGL_MEDIA_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

/** @return list<string> The kinds of content it may read and write: products only where WooCommerce runs. */
function wgl_bridge_content_types(): array
{
    return function_exists('wc_get_product') ? array_merge(WGL_CONTENT_TYPES, ['product']) : WGL_CONTENT_TYPES;
}

/**
 * Save a product's name or description through WooCommerce, and nothing else of the product.
 *
 * WooCommerce's save() may put other things right on the way (a product with no stock left is set
 * to "out of stock"), and so may a plugin. The last listener before the save reads what is about
 * to change and stops it when that is anything but the one field.
 *
 * @param WP_Post|object $post
 * @return array{0: int, 1: array<string, mixed>}|null Why it was refused, or null when it is saved.
 */
function wgl_bridge_product_write($post, string $field, string $value): ?array
{
    [$setter, $name] = WGL_PRODUCT_FIELDS[$field] ?? ['', ''];
    $product = $setter !== '' && function_exists('wc_get_product') ? wc_get_product((int) $post->ID) : null;

    if (!is_object($product) || (int) $product->get_id() !== (int) $post->ID) {
        return [404, ['ok' => false, 'error' => 'no such page content']];
    }

    // WooCommerce saves name, description and short description together and drops backslashes.
    if (strpos($value . $post->post_title . $post->post_content . $post->post_excerpt, '\\') !== false) {
        return [422, ['ok' => false, 'error' => 'WooCommerce would lose a backslash in this product, so nothing was saved']];
    }

    $why = wgl_bridge_product_refusal($product);

    if ($why !== '') {
        return [422, ['ok' => false, 'error' => $why]];
    }

    $guard = static function ($saving) use ($product, $name): void {
        if ($saving === $product && array_diff(array_keys($product->get_changes()), [$name]) !== []) {
            throw new DomainException('more than the words');
        }
    };
    add_action('woocommerce_before_product_object_save', $guard, PHP_INT_MAX);
    kses_remove_filters();

    try {
        $product->{$setter}($value);
        $saved = (int) $product->save() === (int) $post->ID;
    } catch (Throwable $e) {
        // Another plugin can fail after WooCommerce saved the words. What the shop holds decides.
        clean_post_cache((int) $post->ID);
        $now = get_post((int) $post->ID);
        $saved = $now && (string) $now->{WGL_CONTENT_COLUMNS[$field]} === $value;

        if (!$saved && $e instanceof DomainException) {
            return [422, ['ok' => false, 'error' => 'saving this product would also change its stock or another setting, so nothing was saved']];
        }
    } finally {
        kses_init();
        remove_action('woocommerce_before_product_object_save', $guard, PHP_INT_MAX);
    }

    return $saved ? null : [500, ['ok' => false, 'error' => 'not saved']];
}

/**
 * A product's category: read it, or put the product in what a person chose. Its value is numbers,
 * the lowest first ("12,15").
 *
 * What is answered comes from reading the product back, never from save(): it can fail after it
 * saved, and another plugin can add to it. Nothing is ever written back from here: a category that
 * is neither the old one nor the one asked for may be another person's.
 *
 * @param WP_Post|object       $post
 * @param array<string, mixed> $data
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_category_answer($post, string $op, array $data): array
{
    $id = (int) $post->ID;
    $no = static function (int $status, string $why, array $more = []): array {
        return [$status, ['ok' => false, 'error' => $why] + $more];
    };

    if ($op !== 'read' && $op !== 'write') {
        return $no(400, 'op');
    }

    $was = wgl_bridge_category_now($id);

    if ($was === null) {
        return $no(500, 'WooCommerce could not say which category this product is in, so nothing was changed');
    }

    if ($op === 'read') {
        $choose = array_map(static function (array $one): string {
            return $one['id'] . ': ' . $one['name'];
        }, wgl_bridge_categories()[1]['items'] ?? []);

        return [200, ['ok' => true, 'item' => ['value' => $was, 'choose' => $choose] + wgl_bridge_content_item($post, 'category')]];
    }

    $value = isset($data['value']) && is_string($data['value']) ? $data['value'] : '';

    if (wgl_bridge_builder($post) !== '') {
        return $no(403, 'made with a page builder');
    }

    if (!hash_equals(hash('sha256', $was), isset($data['expect']) && is_string($data['expect']) ? $data['expect'] : '')) {
        return $no(409, 'changed');
    }

    // WooCommerce files a product saved with no category under its default one: "none" could not be put back.
    if ($was === '' || $value === '') {
        return $no(422, 'WooCommerce cannot leave a product in no category at all, so nothing was saved');
    }

    $product = wc_get_product($id);
    $why = is_object($product) && (int) $product->get_id() === $id ? wgl_bridge_product_refusal($product) : 'WooCommerce did not give this product, so nothing was saved';
    $why = $why !== '' ? $why : wgl_bridge_category_refusal($value);

    if ($why !== '') {
        return $no(422, $why);
    }

    $stopped = wgl_bridge_category_save($id, $value);
    $now = wgl_bridge_category_now($id);

    if ($now === $value) {
        return [200, ['ok' => true, 'sha' => hash('sha256', $value)]];
    }

    if ($now === $was) {
        return $stopped ? $no(422, 'saving this product would also change its stock or another setting, so nothing was saved') : $no(500, 'not saved');
    }

    return $no(500, 'WooCommerce did not confirm the category of this product: look at the product', ['unsure' => true]);
}

/**
 * The categories a product is in now, "" for none, or null when that cannot be told. WooCommerce
 * says "none" as well when WordPress could not read them, so both are asked and have to agree.
 */
function wgl_bridge_category_now(int $id): ?string
{
    try {
        clean_object_term_cache($id, 'product');
        $product = wc_get_product($id);
        $answers = [
            is_object($product) && (int) $product->get_id() === $id ? $product->get_category_ids('edit') : null,
            wp_get_object_terms($id, 'product_cat', ['fields' => 'ids']),
        ];
    } catch (Throwable $e) {
        return null;
    }

    foreach ($answers as $i => $ids) {
        if (!is_array($ids)) {
            return null;
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $answers[$i] = implode(',', $ids);
    }

    return $answers[0] === $answers[1] ? $answers[0] : null;
}

/**
 * Have WooCommerce save a product's category and nothing else of it. Whether it did is for a
 * reading to say: this only tells whether the save was stopped because it held more.
 */
function wgl_bridge_category_save(int $id, string $value): bool
{
    $product = null;
    $stopped = false;
    $guard = static function ($saving) use (&$product, &$stopped): void {
        if ($saving === $product && array_diff(array_keys($product->get_changes()), ['category_ids']) !== []) {
            $stopped = true;

            throw new DomainException('more than the category');
        }
    };
    add_action('woocommerce_before_product_object_save', $guard, PHP_INT_MAX);

    try {
        $product = wc_get_product($id);
        $product->set_category_ids(array_map('intval', explode(',', $value)));
        $product->save();
    } catch (Throwable $e) {
        // Another plugin can fail before or after the category is saved. The reading tells.
    } finally {
        remove_action('woocommerce_before_product_object_save', $guard, PHP_INT_MAX);
    }

    clean_post_cache($id);

    return $stopped;
}

/** Why these are not categories the shop has now, or ''. Nothing the service says about them is believed. */
function wgl_bridge_category_refusal(string $value): string
{
    $ids = preg_match('/^[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,99}$/D', $value) === 1 ? array_map('intval', explode(',', $value)) : [];
    $sorted = array_values(array_unique($ids));
    sort($sorted);

    if ($ids === [] || $sorted !== $ids) {
        return 'that is not a category of this shop, so nothing was saved';
    }

    foreach ($ids as $id) {
        $term = get_term($id, 'product_cat');

        if (!is_object($term) || is_wp_error($term) || (int) ($term->term_id ?? 0) !== $id || ($term->taxonomy ?? '') !== 'product_cat') {
            return 'the shop does not have that category any more, so nothing was saved';
        }
    }

    return '';
}

/**
 * The shop's own categories, to choose one from, each with the names above it. `default` is the one
 * WooCommerce files a product under when it has none.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_categories(): array
{
    if (!function_exists('wc_get_product')) {
        return [404, ['ok' => false, 'error' => 'no shop']];
    }

    $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 501, 'orderby' => 'name']);

    if (!is_array($terms)) {
        return [500, ['ok' => false, 'error' => 'the shop\'s categories could not be read']];
    }

    $names = [];

    foreach ($terms as $term) {
        $names[(int) $term->term_id] = [html_entity_decode((string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'), (int) $term->parent];
    }

    $items = [];

    foreach (array_slice(array_keys($names), 0, 500) as $id) {
        $path = [];

        for ($at = $id, $most = 6; $at > 0 && isset($names[$at]) && $most > 0; $at = $names[$at][1], $most--) {
            array_unshift($path, $names[$at][0]);
        }

        $above = implode(', ', array_slice($path, 0, -1));
        $items[] = ['id' => $id, 'name' => end($path) . ($above !== '' ? ' (in ' . $above . ')' : '')];
    }

    return [200, ['ok' => true, 'items' => $items, 'more' => count($terms) > 500, 'default' => (int) get_option('default_product_cat', 0)]];
}

/**
 * A product's main picture: read it, give a product that has none one from the media library, or
 * take it off again. Its value is the picture's number, "" for none. A picture is never swapped for
 * another, and the picture itself stays in the library.
 *
 * As with a category, what is answered comes from reading the product back, never from save(), and
 * nothing is ever written back from here.
 *
 * @param WP_Post|object       $post
 * @param array<string, mixed> $data
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_picture_answer($post, string $op, array $data): array
{
    $id = (int) $post->ID;
    $no = static function (int $status, string $why, array $more = []): array {
        return [$status, ['ok' => false, 'error' => $why] + $more];
    };

    if ($op !== 'read' && $op !== 'write') {
        return $no(400, 'op');
    }

    $was = wgl_bridge_picture_now($id);

    if ($was === null) {
        return $no(500, 'WooCommerce could not say which picture this product has, so nothing was changed');
    }

    if ($op === 'read') {
        return [200, ['ok' => true, 'item' => ['value' => $was] + wgl_bridge_content_item($post, 'picture')]];
    }

    $value = isset($data['value']) && is_string($data['value']) ? $data['value'] : null;

    if (wgl_bridge_builder($post) !== '') {
        return $no(403, 'made with a page builder');
    }

    if (!hash_equals(hash('sha256', $was), isset($data['expect']) && is_string($data['expect']) ? $data['expect'] : '')) {
        return $no(409, 'changed');
    }

    if ($value === null || ($was === '') === ($value === '')) {
        return $no(422, 'a picture is only given to a product that has none, so nothing was saved');
    }

    $product = wc_get_product($id);
    $why = is_object($product) && (int) $product->get_id() === $id ? wgl_bridge_product_refusal($product) : 'WooCommerce did not give this product, so nothing was saved';
    $why = $why !== '' || $value === '' ? $why : wgl_bridge_picture_refusal($value);

    if ($why !== '') {
        return $no(422, $why);
    }

    $stopped = wgl_bridge_picture_save($id, $was, $value);
    $now = wgl_bridge_picture_now($id);

    if ($now === $value) {
        return [200, ['ok' => true, 'sha' => hash('sha256', $value)]];
    }

    if ($stopped === 'changed') {
        return $no(409, 'changed');
    }

    if ($stopped === 'unread') {
        return $no(500, 'WooCommerce could not say which picture this product has, so nothing was changed');
    }

    if ($now === $was) {
        return $stopped === 'more' ? $no(422, 'saving this product would also change its stock or another setting, so nothing was saved') : $no(500, 'not saved');
    }

    return $no(500, 'WooCommerce did not confirm the picture of this product: look at the product', ['unsure' => true]);
}

/**
 * The number of a product's main picture now, "" for none, or null when that cannot be told.
 * WooCommerce and WordPress are both asked and have to agree.
 */
function wgl_bridge_picture_now(int $id): ?string
{
    try {
        clean_post_cache($id);
        $product = wc_get_product($id);

        if (!is_object($product) || (int) $product->get_id() !== $id) {
            return null;
        }

        $answers = [$product->get_image_id('edit'), get_post_meta($id, '_thumbnail_id', true)];
    } catch (Throwable $e) {
        return null;
    }

    $answers = array_map('wgl_bridge_picture_number', $answers);

    return $answers[0] === $answers[1] ? $answers[0] : null;
}

/**
 * A picture's number as it is stored, "" for none, or null for what is no such number.
 *
 * @param mixed $stored
 */
function wgl_bridge_picture_number($stored): ?string
{
    $number = is_int($stored) || is_string($stored) ? (string) $stored : 'x';
    $number = $number === '0' ? '' : $number;

    return preg_match('/^(?:[1-9][0-9]{0,18})?$/D', $number) === 1 ? $number : null;
}

/**
 * Have WooCommerce save a product's main picture and nothing else of it. Whether it did is for a
 * reading to say: this only tells why the save was stopped, or '': it held "more", the picture was
 * "changed" since it was compared, or it was "unread" at the write itself.
 */
function wgl_bridge_picture_save(int $id, string $was, string $value): string
{
    $product = null;
    $stopped = '';
    // WordPress calls this right before the one statement that writes the field, after everything
    // WooCommerce does first. The picture is read from the database again, so one that somebody
    // chose meanwhile stays. Each of the three ends with the product, the field and what is written.
    $door = static function (...$told) use ($id, $was, $value, &$stopped): void {
        [$of, $key, $given] = array_slice($told, -3);

        if ((int) $of !== $id || $key !== '_thumbnail_id' || !is_scalar($given) || (string) $given !== $value) {
            return;
        }

        wp_cache_delete($id, 'post_meta');
        $now = wgl_bridge_picture_number(get_post_meta($id, '_thumbnail_id', true));

        if ($now !== $was && $now !== $value) {
            $stopped = $now === null ? 'unread' : 'changed';

            throw new DomainException('another picture than the one compared');
        }
    };
    $doors = $value === '' ? ['delete_post_meta' => 4] : ['update_post_meta' => 4, 'add_post_meta' => 3];
    $guard = static function ($saving) use (&$product, &$stopped): void {
        if ($saving === $product && array_diff(array_keys($product->get_changes()), ['image_id']) !== []) {
            $stopped = 'more';

            throw new DomainException('more than the picture');
        }
    };
    add_action('woocommerce_before_product_object_save', $guard, PHP_INT_MAX);

    foreach ($doors as $name => $words) {
        add_action($name, $door, PHP_INT_MAX, $words);
    }

    try {
        $product = wc_get_product($id);
        $product->set_image_id($value === '' ? '' : (int) $value);
        $product->save();
    } catch (Throwable $e) {
        // Another plugin can fail before or after the picture is saved. The reading tells.
    } finally {
        remove_action('woocommerce_before_product_object_save', $guard, PHP_INT_MAX);

        foreach ($doors as $name => $words) {
            remove_action($name, $door, PHP_INT_MAX);
        }
    }

    return $stopped;
}

/**
 * Why this is not a picture a product can be given now, or ''. Nothing the service says about it is
 * believed: WordPress calls it an image, visitors may see it (one that a waiting draft holds back is
 * private), and its file is there.
 */
function wgl_bridge_picture_refusal(string $value): string
{
    $id = preg_match('/^[1-9][0-9]{0,18}$/D', $value) === 1 ? (int) $value : 0;

    if ($id < 1 || (string) $id !== $value || !wp_attachment_is_image($id)) {
        return 'that is not a picture in the media library, so nothing was saved';
    }

    if (get_post_status($id) !== 'publish' || (string) get_post_meta($id, '_wgl_kept', true) !== '') {
        return 'that picture is not published yet, so nothing was saved';
    }

    if (!is_file((string) get_attached_file($id))) {
        return 'the file of that picture is not on the website any more, so nothing was saved';
    }

    return '';
}

/**
 * Why WooCommerce cannot save this product's words without changing something else that the
 * guard above cannot see, or ''.
 *
 * @param WC_Product|object $product
 */
function wgl_bridge_product_refusal($product): string
{
    // A kind of product whose extension is switched off is handed over as a simple product, and
    // the save would make it one for good and write its price again. Not being able to tell is a no.
    if (!is_callable(['WC_Product_Factory', 'get_product_type'])
        || WC_Product_Factory::get_product_type((int) $product->get_id()) !== $product->get_type()
    ) {
        return 'the extension that runs this kind of product is not switched on, and saving it could change its price, so nothing was saved';
    }

    // After it saves a product that counts its stock for all its options together, WooCommerce
    // sets the stock status of the options too.
    if (is_a($product, 'WC_Product_Variable') && ($product->get_manage_stock() || $product->get_manage_stock('edit'))) {
        return 'this product counts its stock for all its options together, and saving it could change which options are in stock, so nothing was saved';
    }

    return '';
}

/**
 * The page builder that keeps its own copy of a page's text, or ''.
 *
 * @param WP_Post|object $post
 */
function wgl_bridge_builder($post): string
{
    $id = (int) $post->ID;

    if (get_post_meta($id, '_elementor_edit_mode', true) === 'builder') {
        return 'Elementor';
    }

    if (get_post_meta($id, '_fl_builder_enabled', true)) {
        return 'Beaver Builder';
    }

    if (get_post_meta($id, '_bricks_editor_mode', true) === 'bricks') {
        return 'Bricks';
    }

    if (get_post_meta($id, 'ct_builder_shortcodes', true)) {
        return 'Oxygen';
    }

    if (get_post_meta($id, '_et_pb_use_builder', true) === 'on') {
        return 'Divi';
    }

    return '';
}

/**
 * What WordPress shows at a page's address when it is not the page's own words, and what draws it:
 * 'shows' is 'posts' (and 'by' says what draws it) for the page chosen under Settings > Reading to list the latest
 * posts, ['shows' => '', 'by' => ''] for every other page.
 *
 * WordPress does not print the content of that page: the theme's template for the list of posts
 * draws its address. So words written into it are seen by nobody, and a person who asked for a
 * heading "on this page" gets none. `by` is WordPress's own choice of that template, never a guess:
 * a file of the theme, from the WordPress folder ("wp-content/themes/x/templates/index.html"); the
 * template kept in the database when it was changed in the Site Editor ("wp_template/31/content");
 * or '' when WordPress names neither.
 *
 * Where this stops. A theme's own PHP template can print that page's content itself. Nothing is
 * claimed of a PHP template that reads which page it is (its code names `page_for_posts`, or
 * `get_queried_object`, which is that page at its address; see wgl_bridge_reads_posts_page()): the
 * page is then answered for like any other, as before. A theme or plugin that prints the content in another way, a file the template
 * includes for one, says so with the filter `webgentic_local_posts_page_content_shown`.
 *
 * @param WP_Post|object $post
 * @return array{shows: string, by: string}
 */
function wgl_bridge_shown_instead($post): array
{
    if ($post->post_type !== 'page' || get_option('show_on_front') !== 'page' || (int) get_option('page_for_posts') !== (int) $post->ID) {
        return ['shows' => '', 'by' => ''];
    }

    static $answer = null;

    if ($answer === null) {
        $template = wgl_bridge_posts_template();
        // Read where WordPress found it, which may be outside the WordPress folder: one that cannot be read is not vouched for.
        $source = $template['php'] === '' ? '' : @file_get_contents($template['php'], false, null, 0, 2000000);
        $may = !is_string($source) || wgl_bridge_reads_posts_page($source);
        $shown = (bool) apply_filters('webgentic_local_posts_page_content_shown', $may, $post);
        $answer = $shown ? ['shows' => '', 'by' => ''] : ['shows' => 'posts', 'by' => $template['by']];
    }

    return $answer;
}

/**
 * Whether the code of a PHP template names the page that lists the posts: `page_for_posts`, or
 * `get_queried_object` (and so `get_queried_object_id`, because the ID is enough to print the
 * page's words), in any case of letters, as PHP reads a function's name.
 *
 * PHP's own reading of the file says what is code: a comment, and the HTML outside the PHP, are not.
 * A name inside a string is, because it can be called. Where PHP cannot say (no tokenizer, or a file
 * too long to read that way), the name anywhere in the file counts, so nothing is claimed of it.
 */
function wgl_bridge_reads_posts_page(string $source): bool
{
    $names = static fn (string $text): bool => stripos($text, 'page_for_posts') !== false || stripos($text, 'get_queried_object') !== false;

    if (!$names($source)) {
        return false;
    }

    if (!function_exists('token_get_all') || strlen($source) > 300000) {
        return true;
    }

    try {
        $tokens = @token_get_all($source);
    } catch (Throwable $e) {
        return true;
    }

    foreach ($tokens as $token) {
        if (is_array($token) && !in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true) && $names($token[1])) {
            return true;
        }
    }

    return false;
}

/**
 * The template WordPress draws the list of the latest posts with: `by` as wgl_bridge_shown_instead()
 * says it, or ''; and `php`, the whole path of the theme's PHP file when that is what draws it, or ''.
 * It goes the way WordPress goes (get_home_template(), then locate_block_template()): the PHP file
 * of the theme first, home.php before index.php, and then a block template in its place only when
 * that one is as exact a match or a more exact one.
 *
 * @return array{by: string, php: string}
 */
function wgl_bridge_posts_template(): array
{
    $order = ['home.php', 'index.php'];
    $php = function_exists('locate_template') ? (string) locate_template($order) : '';

    if (function_exists('current_theme_supports') && current_theme_supports('block-templates') && function_exists('resolve_block_template')) {
        $at = $php === '' ? false : array_search(basename($php), $order, true);
        $template = resolve_block_template('home', $at === false ? $order : array_slice($order, 0, $at + 1), $php);

        if (is_object($template)) {
            if ((int) ($template->wp_id ?? 0) > 0) {
                return ['by' => 'wp_template/' . (int) $template->wp_id . '/content', 'php' => ''];
            }

            $slug = (string) ($template->slug ?? '');

            if (($template->source ?? '') !== 'theme' || !preg_match('#^[A-Za-z0-9._-]+$#D', $slug)) {
                return ['by' => '', 'php' => ''];
            }

            // The theme's own file, or the one of the theme it is a child of: WordPress names the theme in use for both.
            // "block-templates" is the folder's older name.
            foreach ([get_stylesheet_directory(), get_template_directory()] as $theme) {
                foreach (['templates', 'block-templates'] as $folder) {
                    $path = wgl_bridge_site_path($theme . '/' . $folder . '/' . $slug . '.html');

                    if ($path !== '') {
                        return ['by' => $path, 'php' => ''];
                    }
                }
            }

            return ['by' => '', 'php' => ''];
        }
    }

    return ['by' => $php !== '' ? wgl_bridge_site_path($php) : '', 'php' => $php];
}

/**
 * The folders of the theme the site uses, from the WordPress folder: the theme itself, then the one
 * it is a child of. WordPress says which, so the service does not have to guess it from the folder
 * that changed last: an update of a bundled theme nobody uses makes that one the newest.
 *
 * Both or none: when either folder cannot be named (it is not inside the site), the answer is [],
 * so that the theme a child is made from is never taken for the theme in use.
 *
 * @return list<string>
 */
function wgl_bridge_themes_in_use(): array
{
    $folders = [];

    foreach (['get_stylesheet_directory', 'get_template_directory'] as $ask) {
        $folder = function_exists($ask) ? wgl_bridge_site_path((string) $ask(), true) : '';

        if ($folder === '') {
            return [];
        }

        $folders[] = $folder;
    }

    return array_values(array_unique($folders));
}

/**
 * What the site's files cannot say, for the security review and the description of the business.
 * It only reads. Never a user name, an email address, a key, or a setting that is not named here:
 * administrators are a number.
 *
 * @return array<string, mixed>
 */
function wgl_bridge_facts(): array
{
    $plain = static function ($words): string {
        $words = trim((string) preg_replace('/\s+/', ' ', strip_tags(html_entity_decode(is_scalar($words) ? (string) $words : '', ENT_QUOTES, 'UTF-8'))));
        $words = (string) preg_replace('/[^\s@<>()",;:]+@[^\s@<>()",;:]+\.[^\s@<>()",;:]+/', '[email address]', $words);

        return function_exists('mb_substr') ? mb_substr($words, 0, 200, 'UTF-8') : substr($words, 0, 200);
    };
    $count = static function (string $type): ?int {
        $counts = function_exists('wp_count_posts') ? wp_count_posts($type) : null;

        return isset($counts->publish) ? (int) $counts->publish : null;
    };

    $active = array_values((array) get_option('active_plugins', []));

    if (function_exists('is_multisite') && is_multisite()) {
        $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    }

    $menus = [];

    if (function_exists('wp_get_nav_menus') && function_exists('wp_get_nav_menu_items')) {
        $places = function_exists('get_nav_menu_locations') ? (array) get_nav_menu_locations() : [];

        foreach (array_slice((array) wp_get_nav_menus(), 0, 10) as $menu) {
            $items = [];

            foreach ((array) wp_get_nav_menu_items($menu->term_id) as $item) {
                if (is_object($item) && (int) ($item->menu_item_parent ?? 0) === 0 && count($items) < 20) {
                    $items[] = $plain($item->title ?? '');
                }
            }

            $place = array_search((int) $menu->term_id, $places);
            $menus[] = ['name' => $plain($menu->name ?? ''), 'location' => is_string($place) ? $place : '', 'items' => $items];
        }
    }

    // A block theme keeps its menus as posts of their own.
    foreach (function_exists('get_posts') ? get_posts(['post_type' => ['wp_navigation'], 'post_status' => ['publish'], 'numberposts' => 3, 'suppress_filters' => true]) : [] as $post) {
        preg_match_all('/<!--\s+wp:navigation-(?:link|submenu)\s+(\{[^\n]{0,2000}?\})\s+\/?-->/', (string) $post->post_content, $found);
        $items = [];

        foreach (array_slice($found[1], 0, 20) as $json) {
            $link = json_decode($json, true);
            $items[] = $plain($link['label'] ?? '');
        }

        // A "page list" shows the published pages by itself, so no label is written in the menu.
        if (strpos((string) $post->post_content, '<!-- wp:page-list') !== false) {
            $pages = get_posts(['post_type' => ['page'], 'post_status' => ['publish'], 'post_parent' => 0, 'has_password' => false,
                'numberposts' => 20, 'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'], 'suppress_filters' => true]);

            foreach ($pages as $page) {
                $items[] = $plain($page->post_title);
            }
        }

        if ($items !== []) {
            $menus[] = ['name' => $plain($post->post_title), 'location' => 'navigation block', 'items' => $items];
        }
    }

    // WordPress's own list of what it is waiting to update, as it last looked.
    $updates = ['checked' => 0, 'core' => [], 'plugins' => [], 'themes' => []];
    $looked = [];

    foreach (['core' => 'update_core', 'plugins' => 'update_plugins', 'themes' => 'update_themes'] as $kind => $name) {
        $kept = function_exists('get_site_transient') ? get_site_transient($name) : false;

        if (!is_object($kept)) {
            continue;
        }

        // WordPress notes the time before it asks. A list is only an answer when one came back.
        if ($kind === 'core' ? !empty($kept->updates) : isset($kept->response) || isset($kept->no_update)) {
            $looked[] = (int) ($kept->last_checked ?? 0);
        }

        if ($kind === 'core') {
            foreach ((array) ($kept->updates ?? []) as $one) {
                $one = (array) $one;
                $version = $plain($one['current'] ?? $one['version'] ?? '');

                if (in_array($one['response'] ?? '', ['upgrade', 'autoupdate'], true) && version_compare($version, (string) ($GLOBALS['wp_version'] ?? ''), '>')
                    && !in_array($version, $updates['core'], true)) {
                    $updates['core'][] = $version;
                }
            }

            continue;
        }

        foreach (array_slice((array) ($kept->response ?? []), 0, 100, true) as $key => $one) {
            $one = (array) $one;
            $updates[$kind][] = [($kind === 'plugins' ? 'file' : 'folder') => (string) $key, 'version' => $plain($one['new_version'] ?? '')];
        }
    }

    // All three lists, or it is not known that nothing waits.
    $updates['checked'] = count($looked) === 3 ? min($looked) : 0;
    $anyone = (bool) get_option('users_can_register');
    $role = (string) get_option('default_role', '');

    // WooCommerce has switches of its own: a visitor makes a customer account though WordPress's box is off.
    if (!$anyone && function_exists('wc_get_product')
        && in_array('yes', [get_option('woocommerce_enable_myaccount_registration'), get_option('woocommerce_enable_signup_and_login_from_checkout')], true)) {
        [$anyone, $role] = [true, 'customer'];
    }

    $locale = function_exists('get_locale') ? (string) get_locale() : '';
    $languages = function_exists('pll_languages_list') ? (array) pll_languages_list(['fields' => 'locale']) : [$locale];

    return [
        'name' => $plain(get_option('blogname', '')),
        'tagline' => $plain(get_option('blogdescription', '')),
        'language' => $locale,
        'languages' => array_values(array_filter($languages)),
        'permalinks' => (string) get_option('permalink_structure', ''),
        'php' => PHP_VERSION,
        'theme' => (string) get_option('stylesheet', ''),
        'parent' => (string) get_option('template', ''),
        'active' => $active,
        'counts' => ['pages' => $count('page'), 'posts' => $count('post'), 'products' => function_exists('wc_get_product') ? $count('product') : null],
        'menus' => $menus,
        'registration' => $anyone,
        'default_role' => $role,
        'comments' => get_option('default_comment_status') === 'open',
        'admins' => count(get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 100])),
        'updates' => $updates,
    ];
}

/**
 * A file of the site (or a folder, with $folder) as its path from the WordPress folder, with "/"
 * between the parts; '' when it is not there or not inside.
 */
function wgl_bridge_site_path(string $file, bool $folder = false): string
{
    $real = realpath($file);
    $site = realpath(ABSPATH);

    if ($real === false || $site === false || !($folder ? is_dir($real) : is_file($real))) {
        return '';
    }

    $real = str_replace('\\', '/', $real);
    $site = rtrim(str_replace('\\', '/', $site), '/') . '/';
    // Capitals count wherever the file system counts them: /srv/SITE is not /srv/site.
    $same = DIRECTORY_SEPARATOR === '\\' ? strncasecmp($real, $site, strlen($site)) : strncmp($real, $site, strlen($site));

    return $same === 0 ? substr($real, strlen($site)) : '';
}

/**
 * A post Webgentic may read or write, by "type/id/field", or null.
 *
 * @return array{0: WP_Post|object, 1: string}|null The post and the field (content, title, status, search_title or search_description).
 */
function wgl_bridge_content_post(string $ref): ?array
{
    if (!preg_match('#^([a-z_]{1,30})/([1-9][0-9]{0,18})/(content|title|excerpt|status|search_title|search_description|category|picture|alt|weight)$#D', $ref, $m)) {
        return null;
    }

    if (in_array($m[3], ['category', 'picture', 'excerpt'], true) && $m[1] !== 'product') {
        return null;
    }

    if (wgl_bridge_search_key($m[3]) !== '' && !in_array($m[1], ['page', 'post', 'product'], true)) {
        return null;
    }

    // A picture's description and its weight are the two things of a media file that may be read or written.
    if ($m[1] === 'attachment' || $m[3] === 'alt' || $m[3] === 'weight') {
        $picture = $m[1] === 'attachment' && in_array($m[3], ['alt', 'weight'], true) ? get_post((int) $m[2]) : null;

        return $picture && wgl_bridge_picture_public($picture) ? [$picture, $m[3]] : null;
    }

    if ($m[1] === 'product' && !function_exists('wc_get_product')) {
        return null;
    }

    $post = get_post((int) $m[2]);

    if (!$post || $post->post_type !== $m[1]) {
        return null;
    }

    if ($m[3] === 'status' ? !wgl_bridge_made($post) && !wgl_bridge_may_take_off($post) : !wgl_bridge_content_allowed($post)) {
        return null;
    }

    return [$post, $m[3]];
}

/**
 * A page or post Webgentic made, still a draft or published: the only kind whose status it may
 * change, or that it may put in the bin.
 *
 * @param WP_Post|object $post
 */
function wgl_bridge_made($post): bool
{
    return in_array($post->post_type, ['page', 'post'], true)
        && in_array($post->post_status, ['draft', 'publish'], true)
        && (string) $post->post_password === ''
        && (string) get_post_meta((int) $post->ID, '_wgl_made', true) !== '';
}

/**
 * A post that may be taken off the site, back to a draft: a published one with no password. A draft only
 * when it was taken off this way, so that it can go back. Never a page, a product or a scheduled,
 * private or pending one.
 *
 * @param WP_Post|object $post
 */
function wgl_bridge_may_take_off($post): bool
{
    return $post->post_type === 'post' && (string) $post->post_password === ''
        && ($post->post_status === 'publish'
            || ($post->post_status === 'draft' && (string) get_post_meta((int) $post->ID, '_wgl_off', true) !== ''));
}

/**
 * Take a published post off the site, or put back one taken off here. Only the status changes: its
 * address, dates and words stay, and it is never deleted or binned. It goes back only while nobody
 * has saved it since, so that a person's unfinished words are never put in front of a visitor.
 *
 * @param WP_Post|object $post
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_take_off($post, string $value, string $expect): array
{
    $id = (int) $post->ID;

    if (!in_array($value, ['draft', 'publish'], true)) {
        return [400, ['ok' => false, 'error' => 'status']];
    }

    // Only a real change: "off" again would note the time of a person's later save as ours.
    if ($value === (string) $post->post_status) {
        return [409, ['ok' => false, 'error' => 'changed']];
    }

    if (!hash_equals(hash('sha256', (string) $post->post_status), $expect)) {
        return [409, ['ok' => false, 'error' => 'changed']];
    }

    $kept = [];

    foreach (['post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt', 'post_name'] as $column) {
        if (isset($post->$column)) {
            $kept[$column] = (string) $post->$column;
        }
    }

    if ($value === 'publish') {
        if ((string) get_post_meta($id, '_wgl_off', true) !== (string) ($post->post_modified ?? '')) {
            return [409, ['ok' => false, 'error' => 'changed']];
        }

        $name = (string) ($post->post_name ?? '');

        if ($name !== '' && function_exists('wp_unique_post_slug')
            && wp_unique_post_slug($name, $id, 'publish', 'post', (int) ($post->post_parent ?? 0)) !== $name) {
            return [422, ['ok' => false, 'error' => 'something else has its address now']];
        }
    } else {
        update_post_meta($id, '_wgl_off', (string) ($post->post_modified ?? ''));
    }

    // WordPress moves the time of every save. This one is not an edit.
    $keep = static function ($data, $asked = []) use ($id, $kept) {
        return (int) ($asked['ID'] ?? 0) === $id ? array_merge($data, $kept) : $data;
    };
    add_filter('wp_insert_post_data', $keep, PHP_INT_MAX, 2);
    kses_remove_filters();
    $result = wp_update_post(['ID' => $id, 'post_status' => $value], true);
    kses_init();
    remove_filter('wp_insert_post_data', $keep, PHP_INT_MAX);

    if (is_wp_error($result) || !$result) {
        return [500, ['ok' => false, 'error' => 'not saved']];
    }

    clean_post_cache($id);
    $after = get_post($id);

    if ((string) $after->post_status === 'publish') {
        delete_post_meta($id, '_wgl_off');
    }

    $item = wgl_bridge_content_item($after, 'status');

    return [200, ['ok' => true, 'sha' => hash('sha256', $item['value']), 'url' => $item['url']]];
}

/**
 * Nobody has saved it since Webgentic did: a person's save moves the time, whatever it changed.
 *
 * @param WP_Post|object $post
 */
function wgl_bridge_untouched($post): bool
{
    $saved = (string) get_post_meta((int) $post->ID, '_wgl_saved', true);

    return $saved !== '' && $saved === (string) ($post->post_modified ?? '');
}

/** @param WP_Post|object $post */
function wgl_bridge_content_allowed($post): bool
{
    return in_array($post->post_type, wgl_bridge_content_types(), true)
        && in_array($post->post_status, WGL_CONTENT_STATUSES, true)
        && (string) $post->post_password === '';
}

/**
 * @param WP_Post|object $post
 * @return array{ref: string, title: string, url: string, value: string, builder: string, shows: string, by: string}
 */
function wgl_bridge_content_item($post, string $field): array
{
    if (wgl_bridge_search_key($field) !== '') {
        return wgl_bridge_search_item($post, $field);
    }

    // A menu has no page of its own: the front page is where it is seen.
    $url = $post->post_type === 'wp_navigation' ? home_url('/') : ($post->post_status === 'draft' ? get_preview_post_link($post) : get_permalink($post));

    return [
        'ref' => $post->post_type . '/' . (int) $post->ID . '/' . $field,
        'title' => wp_strip_all_tags((string) $post->post_title),
        'url' => is_string($url) ? $url : '',
        'value' => (string) $post->{(WGL_CONTENT_COLUMNS + ['status' => 'post_status'])[$field] ?? 'post_content'},
        'builder' => wgl_bridge_builder($post),
    ] + ($post->post_type === 'wp_navigation' && $field === 'content' ? wgl_bridge_menu_listed((string) $post->post_content) : [])
        + wgl_bridge_shown_instead($post);
}

/**
 * The first 60 posts of the site's content, published or private, that hold a word in the title or
 * content. Products are not among them.
 *
 * @return list<int|string>
 */
function wgl_bridge_find_ids(string $word): array
{
    global $wpdb;
    $types = implode(',', array_fill(0, count(WGL_CONTENT_TYPES), '%s'));
    $statuses = implode(',', array_fill(0, count(WGL_CONTENT_STATUSES), '%s'));
    $like = '%' . $wpdb->esc_like($word) . '%';
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($types) AND post_status IN ($statuses)
         AND (post_content LIKE %s OR post_title LIKE %s) ORDER BY ID LIMIT 60",
        array_merge(WGL_CONTENT_TYPES, WGL_CONTENT_STATUSES, [$like, $like])
    ));

    return is_array($ids) ? array_values($ids) : [];
}

/**
 * Take a request's single-use number, once. The database decides, because an option's name is
 * unique: of two copies sent together only one can write it. A transient is read and then
 * written, so both could pass, and an object cache may drop it.
 */
function wgl_bridge_take_nonce(string $nonce): bool
{
    global $wpdb;

    // Numbers this old belong to requests that are refused for their time.
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %s",
        $wpdb->esc_like('wgl_nonce_') . '%',
        (string) time()
    ));

    return $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        'wgl_nonce_' . $nonce,
        (string) (time() + 2 * WGL_BRIDGE_TTL)
    )) === 1;
}

/**
 * Answer one request: [HTTP status, answer]. Separate from the I/O so it can be tested.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_content_answer(string $body, string $signature): array
{
    $config = wgl_bridge_config();

    if ($config === null) {
        return [404, ['ok' => false, 'error' => 'not configured']];
    }

    if (strlen($body) > WGL_MEDIA_MAX) {
        return [413, ['ok' => false, 'error' => 'too large']];
    }

    if (!hash_equals('sha256=' . hash_hmac('sha256', $body, $config['secret']), $signature)) {
        return [403, ['ok' => false, 'error' => 'not signed']];
    }

    $data = json_decode($body, true);

    if (!is_array($data)) {
        return [400, ['ok' => false, 'error' => 'not JSON']];
    }

    $nonce = isset($data['nonce']) && is_string($data['nonce']) ? $data['nonce'] : '';

    if (abs(time() - (int) ($data['ts'] ?? 0)) > WGL_BRIDGE_TTL || !preg_match('/^[0-9a-f]{32}$/D', $nonce)) {
        return [403, ['ok' => false, 'error' => 'expired']];
    }

    // Each signed request works once.
    if (!wgl_bridge_take_nonce($nonce)) {
        return [403, ['ok' => false, 'error' => 'used']];
    }

    $op = isset($data['op']) && is_string($data['op']) ? $data['op'] : '';

    if ($op !== 'media' && strlen($body) > WGL_CONTENT_MAX) {
        return [413, ['ok' => false, 'error' => 'too large']];
    }

    // The shortcodes registered now. Whole only on a visitor's request: see wgl_bridge_codes().
    if ($op === 'codes') {
        global $shortcode_tags;

        return [200, ['ok' => true, 'codes' => array_map('strval', array_keys((array) $shortcode_tags))]];
    }

    if ($op === 'create') {
        return wgl_bridge_create($data);
    }

    if ($op === 'pages') {
        return wgl_bridge_pages();
    }

    if ($op === 'things') {
        return wgl_bridge_things(max(0, (int) ($data['from'] ?? 0)));
    }

    if ($op === 'categories') {
        return wgl_bridge_categories();
    }

    if ($op === 'forms') {
        return wgl_bridge_forms();
    }

    if ($op === 'media') {
        return wgl_bridge_media($data);
    }

    if ($op === 'media_list') {
        return wgl_bridge_media_list(isset($data['word']) && is_string($data['word']) ? substr($data['word'], 0, 100) : '', max(0, (int) ($data['from'] ?? 0)), max(0, (int) ($data['id'] ?? 0)));
    }

    if ($op === 'media_place') {
        return wgl_bridge_media_place((int) ($data['id'] ?? 0), ($data['if_used'] ?? false) === true);
    }

    if ($op === 'media_hide') {
        return wgl_bridge_media_hide((int) ($data['id'] ?? 0), isset($data['keep']) && is_string($data['keep']) ? $data['keep'] : '');
    }

    if ($op === 'media_show') {
        return wgl_bridge_media_show((int) ($data['id'] ?? 0));
    }

    if ($op === 'media_discard') {
        return wgl_bridge_media_discard((int) ($data['id'] ?? 0));
    }

    if ($op === 'site') {
        return [200, ['ok' => true, 'themes' => wgl_bridge_themes_in_use()]];
    }

    if ($op === 'facts') {
        return [200, ['ok' => true, 'facts' => wgl_bridge_facts()]];
    }

    if ($op === 'find') {
        $word = isset($data['word']) && is_string($data['word']) ? $data['word'] : '';

        if (strlen($word) < 3 || strlen($word) > 100) {
            return [400, ['ok' => false, 'error' => 'word']];
        }

        $items = [];
        $bytes = 0;

        // Never a product: one is only read by its own reference.
        foreach (wgl_bridge_find_ids($word) as $id) {
            $post = get_post((int) $id);

            if (!$post || !wgl_bridge_content_allowed($post)) {
                continue;
            }

            // Not the content WordPress shows to nobody: a word on the site is never there.
            $unseen = wgl_bridge_shown_instead($post)['shows'] !== '';

            foreach (['content' => (string) $post->post_content, 'title' => (string) $post->post_title] as $field => $value) {
                if (strpos($value, $word) === false || ($unseen && $field === 'content')) {
                    continue;
                }

                $bytes += strlen($value);

                if ($bytes > 8000000) {
                    break 2;
                }

                $items[] = wgl_bridge_content_item($post, $field);
            }
        }

        return [200, ['ok' => true, 'items' => $items]];
    }

    // Several pieces read in one request, each exactly as a request for it alone would be.
    if ($op === 'reads') {
        $items = [];

        foreach (array_slice(is_array($data['refs'] ?? null) ? $data['refs'] : [], 0, 50) as $ref) {
            [$status, $answer] = is_string($ref) ? wgl_bridge_ref_answer($ref, 'read', []) : [404, []];

            if ($status === 200 && isset($answer['item'])) {
                $items[] = $answer['item'];
            }
        }

        return [200, ['ok' => true, 'items' => $items]];
    }

    // Several pieces written in one request, in order, each exactly as a request for it alone would be,
    // with its own answer. The first that is not saved stops the rest, as one at a time would.
    if ($op === 'writes') {
        $items = [];

        foreach (array_slice(is_array($data['writes'] ?? null) ? $data['writes'] : [], 0, 15) as $one) {
            $one = is_array($one) ? $one : [];
            $ref = is_string($one['ref'] ?? null) ? $one['ref'] : '';
            [$status, $answer] = wgl_bridge_ref_answer($ref, 'write', $one);
            $items[] = ['ref' => $ref, 'status' => $status] + $answer;

            // "ok" with the old words kept is not saved either.
            if ($status !== 200 || (($answer['sha'] ?? '') === ($one['expect'] ?? '') && $answer['sha'] !== hash('sha256', (string) ($one['value'] ?? '')))) {
                break;
            }
        }

        return [200, ['ok' => true, 'items' => $items]];
    }

    return wgl_bridge_ref_answer(isset($data['ref']) && is_string($data['ref']) ? $data['ref'] : '', $op, $data);
}

/**
 * Read or write one piece of page content, named by its reference.
 *
 * @param array<string, mixed> $data
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_ref_answer(string $ref, string $op, array $data): array
{
    // A category is no post: its name is the one thing of it that may be read or written.
    if (preg_match('#^(product_cat|category)/([1-9][0-9]{0,18})/name$#D', $ref, $m)) {
        return wgl_bridge_term_answer($m[1], (int) $m[2], $op, $data);
    }

    $found = wgl_bridge_content_post($ref);

    if ($found === null) {
        // One Webgentic made that is scheduled, private, pending or passworded now is there all the
        // same. "No such content" would have it made a second time.
        if (preg_match('#^(page|post)/([1-9][0-9]{0,18})/status$#D', $ref, $m) && ($post = get_post((int) $m[2])) && $post->post_type === $m[1]
            && $post->post_status !== 'trash' && (string) get_post_meta((int) $post->ID, '_wgl_made', true) !== '') {
            return [409, ['ok' => false, 'error' => 'changed']];
        }

        return [404, ['ok' => false, 'error' => 'no such page content']];
    }

    [$post, $field] = $found;

    if (wgl_bridge_search_key($field) !== '' || $field === 'alt') {
        return wgl_bridge_search_answer($post, $field, $op, $data);
    }

    if ($field === 'weight') {
        return wgl_bridge_weight_answer($post, $op, $data);
    }

    if ($field === 'category') {
        return wgl_bridge_category_answer($post, $op, $data);
    }

    if ($field === 'picture') {
        return wgl_bridge_picture_answer($post, $op, $data);
    }

    if ($op === 'read') {
        return [200, ['ok' => true, 'item' => wgl_bridge_content_item($post, $field)]];
    }

    if ($field === 'status') {
        return wgl_bridge_status($post, $op, $data);
    }

    if ($op !== 'write') {
        return [400, ['ok' => false, 'error' => 'op']];
    }

    $value = isset($data['value']) && is_string($data['value']) ? $data['value'] : null;
    $expect = isset($data['expect']) && is_string($data['expect']) ? $data['expect'] : '';

    if ($value === null || strlen($value) > 2000000) {
        return [400, ['ok' => false, 'error' => 'value']];
    }

    if (wgl_bridge_builder($post) !== '') {
        return [403, ['ok' => false, 'error' => 'made with a page builder']];
    }

    // The content of the page that lists the latest posts is written as any other: the service drafts no
    // change to it (wgl_bridge_shown_instead()), and Undo of an earlier change must still put back what was there.
    $column = WGL_CONTENT_COLUMNS[$field];

    if (!hash_equals(hash('sha256', (string) $post->{$column}), $expect)) {
        return [409, ['ok' => false, 'error' => 'changed']];
    }

    // A product never goes through wp_update_post() here: WooCommerce saves it, or nothing does.
    if ($post->post_type === 'product') {
        $refused = wgl_bridge_product_write($post, $field, $value);

        if ($refused !== null) {
            return $refused;
        }

        clean_post_cache((int) $post->ID);
        $saved = get_post((int) $post->ID);

        return [200, ['ok' => true, 'sha' => hash('sha256', (string) ($saved ? $saved->{$column} : ''))]];
    }

    // Saved as given. With no signed-in user WordPress would otherwise filter the whole page
    // through kses and could strip markup the page already had. The service writes only text
    // it has escaped itself; everything else in the value is what the page held before.
    $untouched = wgl_bridge_untouched($post);
    kses_remove_filters();
    $result = wp_update_post(wp_slash(['ID' => (int) $post->ID, $column => $value]), true);
    kses_init();

    if (is_wp_error($result) || !$result) {
        return [500, ['ok' => false, 'error' => 'not saved']];
    }

    clean_post_cache((int) $post->ID);
    $saved = get_post((int) $post->ID);

    // Our own edit of a page we made is not a person's; one made before it stays seen.
    if ($untouched && $saved) {
        update_post_meta((int) $post->ID, '_wgl_saved', (string) ($saved->post_modified ?? ''));
    }

    return [200, ['ok' => true, 'sha' => hash('sha256', (string) ($saved ? $saved->{$column} : ''))]];
}

/**
 * Read or write a category's name: a shop's or a blog's. Its address, parent and description stay
 * as they are.
 *
 * @param array<string, mixed> $data
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_term_answer(string $taxonomy, int $id, string $op, array $data): array
{
    $shop = $taxonomy === 'product_cat';
    $term = !$shop || function_exists('wc_get_product') ? get_term($id, $taxonomy) : null;

    if (!is_object($term) || is_wp_error($term) || (int) $term->term_id !== $id || $term->taxonomy !== $taxonomy) {
        return [404, ['ok' => false, 'error' => 'no such page content']];
    }

    // WordPress keeps "&" and its like as entities; a person reads and writes the characters.
    $name = static function ($one): string {
        return html_entity_decode((string) $one->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    };

    if ($op === 'read') {
        $url = get_term_link($term);

        return [200, ['ok' => true, 'item' => [
            'ref' => $taxonomy . '/' . $id . '/name', 'title' => $name($term), 'url' => is_string($url) ? $url : '',
            'value' => $name($term), 'builder' => '',
        ]]];
    }

    if ($op !== 'write') {
        return [400, ['ok' => false, 'error' => 'op']];
    }

    if (!hash_equals(hash('sha256', $name($term)), isset($data['expect']) && is_string($data['expect']) ? $data['expect'] : '')) {
        return [409, ['ok' => false, 'error' => 'changed']];
    }

    $value = isset($data['value']) && is_string($data['value']) ? $data['value'] : '';

    // Only a name WordPress keeps as it is given.
    $kept = static function (string $one): bool {
        return $one !== '' && strlen($one) <= 200 && sanitize_text_field($one) === $one;
    };

    if (!$kept($value)) {
        return [422, ['ok' => false, 'item' => true, 'error' => 'that is not a name a category can have']];
    }

    // Undo writes the old name back, so one that could not be written again is left alone.
    if (!$kept($name($term))) {
        return [422, ['ok' => false, 'item' => true, 'error' => 'its name now could not be put back by Undo, so it was left as it is']];
    }

    $beside = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false, 'parent' => (int) $term->parent]);

    if (!is_array($beside)) {
        return [500, ['ok' => false, 'error' => 'the categories could not be read']];
    }

    foreach ($beside as $other) {
        if ((int) $other->term_id !== $id && strcasecmp($name($other), $value) === 0) {
            return [422, ['ok' => false, 'item' => true, 'error' => 'there is a category with that name already']];
        }
    }

    // With no signed-in user WordPress would filter the description it saves again with the name.
    $filtered = remove_filter('pre_term_description', 'wp_filter_kses');
    $result = wp_update_term($id, $taxonomy, ['name' => wp_slash($value), 'slug' => $term->slug]);

    if ($filtered) {
        add_filter('pre_term_description', 'wp_filter_kses');
    }

    if (is_wp_error($result)) {
        return [500, ['ok' => false, 'error' => 'not saved']];
    }

    clean_term_cache($id, $taxonomy);
    $saved = get_term($id, $taxonomy);

    return [200, ['ok' => true, 'sha' => hash('sha256', is_object($saved) && !is_wp_error($saved) ? $name($saved) : '')]];
}

/** Where a page's own search title or description is kept, or '' for any other field. */
function wgl_bridge_search_key(string $field): string
{
    return ['search_title' => '_wgl_search_title', 'search_description' => '_wgl_search_description'][$field] ?? '';
}

/**
 * The search title or description kept with a page: '' when it has none of its own.
 *
 * @param WP_Post|object $post
 * @return array{ref: string, title: string, url: string, value: string, builder: string}
 */
function wgl_bridge_search_item($post, string $field): array
{
    return [
        'ref' => $post->post_type . '/' . (int) $post->ID . '/' . $field,
        'title' => wp_strip_all_tags((string) $post->post_title),
        'url' => (string) get_permalink($post),
        'value' => (string) get_post_meta((int) $post->ID, wgl_bridge_search_key($field), true),
        // A page builder keeps its own copy of a page's words, never of these.
        'builder' => '',
    ];
}

/** The SEO plugin that writes this site's search titles and descriptions already, or ''. */
function wgl_bridge_seo_plugin(): string
{
    $plugins = [
        'WPSEO_VERSION' => 'Yoast SEO', 'RANK_MATH_VERSION' => 'Rank Math', 'AIOSEO_VERSION' => 'All in One SEO',
        'SEOPRESS_VERSION' => 'SEOPress', 'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework', 'SLIM_SEO_VER' => 'Slim SEO',
        'SMARTCRAWL_VERSION' => 'SmartCrawl', 'SQ_VERSION' => 'Squirrly SEO',
    ];

    foreach ($plugins as $constant => $name) {
        if (defined($constant)) {
            return $name;
        }
    }

    return '';
}

/**
 * Read or write a page's or product's own search title or description, or a picture's description:
 * plain text, kept as post meta. An empty one is taken away, and the page has WordPress's own again.
 *
 * @param WP_Post|object       $post
 * @param array<string, mixed> $data
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_search_answer($post, string $field, string $op, array $data): array
{
    $alt = $field === 'alt';
    $plugin = $alt ? '' : wgl_bridge_seo_plugin();

    if ($plugin !== '') {
        return [403, ['ok' => false, 'item' => true, 'error' => $plugin . ' looks after the search titles and descriptions on this site, so change them there']];
    }

    if ($op === 'read') {
        $item = $alt ? wgl_bridge_alt_item($post) : wgl_bridge_search_item($post, $field);
        $why = isset($data['page']) ? wgl_bridge_search_why(is_string($data['page']) ? $data['page'] : '', $field) : '';

        return [200, ['ok' => true, 'item' => $item] + (isset($data['page']) ? ['left' => $why] : [])];
    }

    if ($op !== 'write') {
        return [400, ['ok' => false, 'error' => 'op']];
    }

    $value = isset($data['value']) && is_string($data['value']) ? $data['value'] : null;
    $expect = isset($data['expect']) && is_string($data['expect']) ? $data['expect'] : '';
    $most = $field === 'search_title' ? 200 : 500;
    $line = '/^[^<>\x00-\x1F\x7F]{0,' . $most . '}$/uD';

    // One line of plain text: no tag, no control character, valid UTF-8.
    if ($value === null || preg_match($line, $value) !== 1) {
        return [400, ['ok' => false, 'item' => true, 'error' => 'one line of plain text, at most ' . $most . ' characters']];
    }

    $id = (int) $post->ID;
    $key = $alt ? '_wp_attachment_image_alt' : wgl_bridge_search_key($field);

    $lock = wgl_bridge_search_lock($id);

    if ($lock === null) {
        return [503, ['ok' => false, 'error' => 'another change to this page is being saved, so try again']];
    }

    try {
        // Read after the lock, never from what this request had in memory before it.
        wp_cache_delete($id, 'post_meta');
        $before = (string) get_post_meta($id, $key, true);

        if (!hash_equals(hash('sha256', $before), $expect)) {
            return [409, ['ok' => false, 'error' => 'changed']];
        }

        // What could not be written again could not be put back by Undo, so it is not changed.
        if (preg_match($line, $before) !== 1 || ($before !== '' && trim($before) === '')) {
            return [422, ['ok' => false, 'error' => 'what is there now holds characters that Undo could not put back, so nothing was saved']];
        }

        $value = trim($value) === '' ? '' : $value;
        $put = static function (string $words) use ($id, $key): string {
            if ($words === '') {
                delete_post_meta($id, $key);
            } else {
                update_post_meta($id, $key, wp_slash($words));
            }

            wp_cache_delete($id, 'post_meta');
            clean_post_cache($id);

            return (string) get_post_meta($id, $key, true);
        };

        // Read back: a database that refuses the words (an emoji in an old one) says so nowhere else.
        if ($put($value) !== $value) {
            $put($before);

            return [500, ['ok' => false, 'error' => 'not saved']];
        }

        return [200, ['ok' => true, 'sha' => hash('sha256', $value)]];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * The one lock every write of this page's search title and description takes, or null after two seconds.
 *
 * @return resource|null
 */
function wgl_bridge_search_lock(int $id)
{
    $file = @fopen(rtrim(function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir(), '/\\') . '/wgl-search-' . substr(hash('sha256', ABSPATH . '|' . $id), 0, 32) . '.lock', 'c');

    for ($try = 0; $file !== false && $try < 40; $try++) {
        if (flock($file, LOCK_EX | LOCK_NB)) {
            return $file;
        }

        usleep(50000);
    }

    if ($file !== false) {
        fclose($file);
    }

    return null;
}

/** The page being shown, when it is one that can have a search title of its own; or 0. */
function wgl_bridge_search_page(): int
{
    if (wgl_bridge_seo_plugin() !== '') {
        return 0;
    }

    if (function_exists('is_shop') && is_shop()) {
        // WooCommerce calls a search of its products the shop too, and that page has a title of its own.
        $id = is_search() ? 0 : (int) wc_get_page_id('shop');
    } else {
        $id = is_singular(['page', 'post', 'product']) || is_home() ? (int) get_queried_object_id() : 0;
    }

    $post = $id > 0 ? get_post($id) : null;

    return $post && in_array($post->post_type, ['page', 'post', 'product'], true) && (string) $post->post_password === '' ? $id : 0;
}

/** The kept title and description go into the head as the page leaves, each where there is room for it. */
function wgl_bridge_search_watch(): void
{
    $id = wgl_bridge_search_page();
    $title = $id > 0 ? (string) get_post_meta($id, '_wgl_search_title', true) : '';
    $description = $id > 0 ? (string) get_post_meta($id, '_wgl_search_description', true) : '';

    if ($title !== '' || $description !== '') {
        ob_start(static function (string $html) use ($title, $description): string {
            return wgl_bridge_search_head($html, $title, $description);
        });
    }
}

add_action('template_redirect', 'wgl_bridge_search_watch', PHP_INT_MAX);

/** Whether this WordPress can read a page's head token by token (6.5 and later). */
function wgl_bridge_search_reads(): bool
{
    return class_exists('WP_HTML_Tag_Processor') && method_exists('WP_HTML_Tag_Processor', 'next_token');
}

/**
 * Where the title of a page's head is, and how many descriptions it has, the theme's and ours
 * (ours carries a mark, and the last of those has its place): read by WordPress's own HTML parser, never by a pattern. Only what a
 * browser keeps in the head is known here. Anything else before its end (a template, a drawing,
 * loose words, a tag nobody closed) gives null: not sure.
 *
 * @return array{at: int, length: int, titles: int, theirs: int, ours: int, mark: array{0: int, 1: int}}|null
 */
function wgl_bridge_search_places(string $html): ?array
{
    if (!wgl_bridge_search_reads()) {
        return null;
    }

    try {
        $reader = new class($html) extends WP_HTML_Tag_Processor {
            /** @return array{0: int, 1: int} Where the token being read starts, and its length. */
            public function place(): array
            {
                $this->set_bookmark('wgl');
                $span = $this->bookmarks['wgl'];

                return [(int) $span->start, (int) $span->length];
            }
        };
        $found = ['at' => 0, 'length' => 0, 'titles' => 0, 'theirs' => 0, 'ours' => 0, 'mark' => [0, 0]];
        $html_tags = 0;
        $heads = 0;
        $quiet = -1; // Where the noscript being read began its contents, or -1.

        while ($reader->next_token()) {
            $type = $reader->get_token_type();

            if ($type === '#comment' || $type === '#doctype') {
                continue;
            }

            if ($type === '#text') {
                if (trim($reader->get_modifiable_text(), " \t\r\n\f") !== '') {
                    return null;
                }

                continue;
            }

            if ($type !== '#tag') {
                return null;
            }

            $tag = (string) $reader->get_tag();
            [$at, $length] = $reader->place();

            if ($reader->is_tag_closer()) {
                if ($tag === 'NOSCRIPT' && $quiet >= 0) {
                    // A browser ends it at the first "</noscript", wherever that stands.
                    if (stripos(substr($html, $quiet, $at - $quiet), '</noscript') !== false) {
                        return null;
                    }

                    $quiet = -1;
                    continue;
                }

                // The end of the head: the only way out with an answer.
                return $tag === 'HEAD' && $heads === 1 && $quiet < 0 && preg_match('//u', substr($html, 0, $at)) === 1 ? $found : null;
            }

            if ($tag === 'HTML' && $html_tags === 0 && $heads === 0) {
                $html_tags++;
                continue;
            }

            if ($tag === 'HEAD' && $heads === 0) {
                $heads++;
                continue;
            }

            if ($heads === 0) {
                return null;
            }

            if ($tag === 'META') {
                $name = $reader->get_attribute('name');

                if (is_string($name) && strtolower(trim($name)) === 'description') {
                    if ($reader->get_attribute('data-wgl-search') === null) {
                        $found['theirs']++;
                    } else {
                        $found['ours']++;
                        $found['mark'] = [$at, $length];
                    }
                }

                continue;
            }

            if ($quiet >= 0) {
                // Without scripts a browser ends the head at a picture, so the title has to stand before it.
                if (!in_array($tag, ['LINK', 'STYLE'], true) && !(in_array($tag, ['IMG', 'IFRAME'], true) && $found['titles'] > 0)) {
                    return null;
                }

                continue;
            }

            if ($tag === 'TITLE') {
                $found = ['at' => $at, 'length' => $length, 'titles' => $found['titles'] + 1] + $found;
            } elseif ($tag === 'NOSCRIPT') {
                $quiet = $at + $length;
            } elseif (!in_array($tag, ['LINK', 'BASE', 'SCRIPT', 'STYLE'], true)) {
                return null;
            }
        }
    } catch (Throwable $e) {
        return null;
    }

    return null;
}

/**
 * Why a page as a visitor gets it has no room for a search title or description of its own, or
 * ''. It allows what wgl_bridge_search_head() prints, and nothing else.
 */
function wgl_bridge_search_why(string $html, string $field): string
{
    if (!wgl_bridge_search_reads()) {
        return "this WordPress is older than 6.5, which cannot read the top of a page for certain";
    }

    $places = wgl_bridge_search_places($html);

    if ($places === null) {
        return "the top of this page could not be read for certain";
    }

    if ($places['titles'] !== 1) {
        return $places['titles'] === 0 ? "this site's theme prints no title on this page" : "this site's theme writes its own search title beside the page's";
    }

    if ($field === 'search_description' && $places['theirs'] > 0) {
        return "this site's theme writes its own search description";
    }

    if ($field === 'search_description' && $places['ours'] > 1) {
        return 'this page holds more than one search description already';
    }

    return '';
}

/**
 * The page with this title and description in its head; '' leaves the page's own. Where the theme
 * prints a description that one stays, ours is not printed, and the title still goes in. One that
 * has our mark already (from a stored copy of the head) makes way for ours; more than one stay.
 */
function wgl_bridge_search_head(string $html, string $title, string $description): string
{
    $places = $title === '' && $description === '' ? null : wgl_bridge_search_places($html);

    if ($places === null || $places['titles'] !== 1) {
        return $html;
    }

    $description = $places['theirs'] === 0 && $places['ours'] < 2 ? $description : '';

    $safe = static function (string $words): string {
        return htmlspecialchars($words, ENT_QUOTES, 'UTF-8', true);
    };
    $changes = [[$places['at'], $places['length'], ($title === '' ? substr($html, $places['at'], $places['length']) : '<title>' . $safe($title) . '</title>')
        . ($description === '' ? '' : "\n" . '<meta name="description" content="' . $safe($description) . '" data-wgl-search>')]];

    if ($description !== '' && $places['ours'] === 1) {
        $changes[] = [$places['mark'][0], $places['mark'][1], ''];
    }

    rsort($changes); // From the end, so that no place moves before it is used.

    foreach ($changes as [$at, $length, $words]) {
        $html = substr_replace($html, $words, $at, $length);
    }

    return $html;
}
/**
 * A new page or post, as a draft. The words go through WordPress's own filter for people who
 * may not write scripts, whoever asked for it.
 *
 * @param array<string, mixed> $data type, title, content, author (an administrator's address)
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_create(array $data): array
{
    $type = isset($data['type']) && is_string($data['type']) ? $data['type'] : '';
    $title = isset($data['title']) && is_string($data['title']) ? trim(wp_strip_all_tags($data['title'])) : '';
    $content = isset($data['content']) && is_string($data['content']) ? $data['content'] : null;

    if (!in_array($type, ['page', 'post'], true) || $title === '' || strlen($title) > 400 || $content === null || strlen($content) > 2000000) {
        return [400, ['ok' => false, 'error' => 'page']];
    }

    // A menu that lists the pages by itself goes by their order number: a new page goes last.
    $order = 0;

    if ($type === 'page') {
        $pages = get_posts(['post_type' => ['page'], 'post_status' => ['publish'], 'numberposts' => 1, 'orderby' => 'menu_order', 'order' => 'DESC', 'suppress_filters' => true]);
        $order = 1 + max([0, ...array_map(static fn ($one): int => (int) ($one->menu_order ?? 0), array_values($pages))]);
    }

    kses_init_filters();
    $id = wp_insert_post(wp_slash([
        'menu_order' => $order,
        'post_type' => $type,
        'post_status' => 'draft',
        'post_title' => $title,
        'post_content' => $content,
        'post_author' => wgl_bridge_author(isset($data['author']) && is_string($data['author']) ? $data['author'] : ''),
        'meta_input' => ['_wgl_made' => '1'],
    ]), true);
    kses_init();

    if (is_wp_error($id) || !$id) {
        return [500, ['ok' => false, 'error' => 'not saved']];
    }

    $post = get_post((int) $id);
    // When Webgentic last saved it: a later time means somebody else has.
    update_post_meta((int) $id, '_wgl_saved', (string) $post->post_modified);

    return [200, [
        'ok' => true,
        'item' => wgl_bridge_content_item($post, 'status'),
        'words' => (string) $post->post_title,
        'content' => (string) $post->post_content,
    ]];
}

/** The administrator with this address, or the first one: WordPress shows an author on posts. */
function wgl_bridge_author(string $email): int
{
    $user = $email !== '' ? get_user_by('email', $email) : false;

    if ($user && user_can($user, 'manage_options')) {
        return (int) $user->ID;
    }

    $first = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID']);

    return (int) ($first[0] ?? 0);
}

/**
 * Read, publish, take off or bin a page Webgentic made.
 *
 * @param WP_Post|object       $post
 * @param array<string, mixed> $data
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_status($post, string $op, array $data): array
{
    // A write that names no reviewed words takes a post off, or puts back one taken off.
    if ($op === 'write' && !isset($data['hold']) && wgl_bridge_may_take_off($post)) {
        return wgl_bridge_take_off($post, isset($data['value']) && is_string($data['value']) ? $data['value'] : '',
            isset($data['expect']) && is_string($data['expect']) ? $data['expect'] : '');
    }

    if (!wgl_bridge_made($post)) {
        return [404, ['ok' => false, 'error' => 'no such page content']];
    }

    $hold = isset($data['hold']) && is_array($data['hold']) ? $data['hold'] : [];

    // What was reviewed is what is published: someone may have edited the draft since.
    foreach (['title' => (string) $post->post_title, 'content' => (string) $post->post_content] as $field => $value) {
        if (isset($hold[$field]) && !hash_equals(hash('sha256', $value), (string) $hold[$field])) {
            return [409, ['ok' => false, 'error' => 'changed']];
        }
    }

    if ($op === 'discard') {
        if ($post->post_status !== 'draft' || !isset($hold['title'], $hold['content'])) {
            return [409, ['ok' => false, 'error' => 'not a draft']];
        }

        return wp_trash_post((int) $post->ID) ? [200, ['ok' => true]] : [500, ['ok' => false, 'error' => 'not saved']];
    }

    $untouched = wgl_bridge_untouched($post);

    // Undo of something new: into WordPress's own bin, never deleted, and only while it is a draft
    // with the words, and the time, that Webgentic left it with.
    if ($op === 'remove') {
        // With the bin switched off, binning deletes for good.
        if (defined('EMPTY_TRASH_DAYS') && !EMPTY_TRASH_DAYS) {
            // Not 409: that is read as "a person changed it".
            return [422, ['ok' => false, 'error' => 'no bin']];
        }

        // Made before the time was noted: nothing says whether a person has saved it since.
        if ((string) get_post_meta((int) $post->ID, '_wgl_saved', true) === '') {
            return [422, ['ok' => false, 'error' => 'made before pages could be removed']];
        }

        if ($post->post_status !== 'draft' || !isset($hold['title'], $hold['content']) || !$untouched || (string) ($post->post_excerpt ?? '') !== ''
            || (string) get_post_meta((int) $post->ID, '_edit_last', true) !== '' || (int) ($post->comment_count ?? 0) > 0
            || (function_exists('has_post_thumbnail') && has_post_thumbnail($post))
            // Set as the front, posts or privacy page since: binning it would reset that setting.
            || in_array((int) $post->ID, array_map(static fn (string $name): int => (int) get_option($name, 0), ['page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy']), true)) {
            return [409, ['ok' => false, 'error' => 'changed']];
        }

        kses_remove_filters();
        $binned = wp_trash_post((int) $post->ID);
        kses_init();

        return $binned ? [200, ['ok' => true]] : [500, ['ok' => false, 'error' => 'not saved']];
    }

    $value = isset($data['value']) && is_string($data['value']) ? $data['value'] : '';

    if ($op !== 'write' || !in_array($value, ['draft', 'publish'], true) || ($value === 'publish' && !isset($hold['title'], $hold['content']))) {
        return [400, ['ok' => false, 'error' => 'status']];
    }

    if (!hash_equals(hash('sha256', (string) $post->post_status), isset($data['expect']) && is_string($data['expect']) ? $data['expect'] : '')) {
        return [409, ['ok' => false, 'error' => 'changed']];
    }

    // Made the home page or the posts page by hand since: as a draft, that address would be gone.
    if ($value === 'draft' && (string) $post->post_status === 'publish' && get_option('show_on_front') === 'page'
        && in_array((int) $post->ID, [(int) get_option('page_on_front', 0), (int) get_option('page_for_posts', 0)], true)) {
        return [422, ['ok' => false, 'error' => 'it is the home page or the posts page now: choose another under Settings, Reading, then press Undo again']];
    }

    // Only the status changes: the words are saved again as they are, not filtered.
    kses_remove_filters();
    $result = wp_update_post(['ID' => (int) $post->ID, 'post_status' => $value], true);
    kses_init();

    if (is_wp_error($result) || !$result) {
        return [500, ['ok' => false, 'error' => 'not saved']];
    }

    clean_post_cache((int) $post->ID);
    $after = get_post((int) $post->ID);

    // Our own change of status is not a person's; one made before it stays seen.
    if ($untouched) {
        update_post_meta((int) $post->ID, '_wgl_saved', (string) ($after->post_modified ?? ''));
    }

    $item = wgl_bridge_content_item($after, 'status');

    return [200, ['ok' => true, 'sha' => hash('sha256', $item['value']), 'url' => $item['url']]];
}

/**
 * The menus a block theme keeps as content, the newest first: a navigation block that names none
 * shows that one. A menu that holds a "page list" has no entries of its own, so `listed` says the
 * same menu with each page as a link, as WordPress's own editor writes it when asked to edit one.
 *
 * @return list<array<string, mixed>>
 */
function wgl_bridge_menus(): array
{
    $items = [];

    foreach (get_posts(['post_type' => ['wp_navigation'], 'post_status' => ['publish'], 'has_password' => false,
        'numberposts' => 10, 'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => true]) as $post) {
        if (wgl_bridge_content_allowed($post)) {
            $items[] = wgl_bridge_content_item($post, 'content');
        }
    }

    return $items;
}

/**
 * What a menu is read with when it holds a page list: the same menu with the links written out. Every page the
 * list shows, or nothing: a link left out would take that page out of the menu.
 */
function wgl_bridge_menu_listed(string $content): array
{
    if (preg_match('~<!--\s+wp:page-list\s+/-->~', $content) !== 1) {
        return [];
    }

    // A page with a password is listed like any other, by its title.
    $pages = get_posts(['post_type' => ['page'], 'post_status' => ['publish'],
        'numberposts' => 201, 'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'], 'suppress_filters' => true]);

    if (count($pages) > 200) {
        return [];
    }

    $under = [];

    foreach ($pages as $page) {
        $under[(int) $page->post_parent][] = $page;
    }

    $links = wgl_bridge_page_links($under, 0);
    $listed = (string) preg_replace_callback('~<!--\s+wp:page-list\s+/-->~', static function () use ($links): string {
        return $links;
    }, $content);

    return $links === '' ? [] : ['listed' => $listed];
}

/**
 * The pages under one page as a menu's links, in the order a page list shows them.
 *
 * @param array<int, list<object>> $under the pages by the page they are under
 */
function wgl_bridge_page_links(array $under, int $parent): string
{
    $links = [];

    foreach ($under[$parent] ?? [] as $page) {
        // An address from the site's own root, which holds wherever the site is served.
        $settings = (string) json_encode([
            'label' => wp_strip_all_tags((string) $page->post_title), 'type' => 'page', 'id' => (int) $page->ID,
            'url' => (string) wp_make_link_relative((string) get_permalink($page)), 'kind' => 'post-type',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        $below = wgl_bridge_page_links($under, (int) $page->ID);
        $links[] = $below === '' ? '<!-- wp:navigation-link ' . $settings . ' /-->'
            : '<!-- wp:navigation-submenu ' . $settings . " -->\n" . $below . "\n<!-- /wp:navigation-submenu -->";
    }

    return implode("\n", $links);
}

/**
 * The published pages and posts with their words, the last changed first, and the site's menus.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_pages(): array
{
    $menus = ['menus' => wgl_bridge_menus(), 'classic' => function_exists('wp_get_nav_menus') && wp_get_nav_menus() !== []];
    $posts = get_posts([
        'post_type' => ['page', 'post'], 'post_status' => ['publish'], 'has_password' => false,
        'numberposts' => 81, 'orderby' => 'modified', 'order' => 'DESC', 'suppress_filters' => true,
    ]);
    $items = [];
    $bytes = 0;

    foreach ($posts as $post) {
        $bytes += strlen((string) $post->post_content);

        if (count($items) === 80 || $bytes > 4000000) {
            return [200, ['ok' => true, 'items' => $items, 'more' => true, 'search' => wgl_bridge_seo_plugin() === '' && wgl_bridge_search_reads()] + $menus];
        }

        if (wgl_bridge_content_allowed($post)) {
            $items[] = wgl_bridge_content_item($post, 'content');
        }
    }

    return [200, ['ok' => true, 'items' => $items, 'more' => false, 'search' => wgl_bridge_seo_plugin() === '' && wgl_bridge_search_reads()] + $menus];
}

/**
 * A picture of the media library whose description may be read and written: not one that waits in a
 * draft, and not a file that belongs to anything but a published page, post or product (an upload
 * kept with an order is a customer's).
 *
 * @param WP_Post|object $post
 */
function wgl_bridge_picture_public($post): bool
{
    if ($post->post_type !== 'attachment' || !in_array($post->post_status, ['inherit', 'publish'], true)
        || (string) $post->post_password !== '' || !wp_attachment_is_image((int) $post->ID)) {
        return false;
    }

    // With no owner it is the library's own, as WordPress lists it to anybody. An owner that cannot be found refuses.
    if ((int) $post->post_parent <= 0) {
        return true;
    }

    $parent = get_post((int) $post->post_parent);

    return $parent !== null && (in_array($parent->post_type, ['page', 'post', 'product'], true) && $parent->post_status === 'publish' && (string) $parent->post_password === '');
}

/**
 * @param WP_Post|object $post
 * @return array{ref: string, title: string, url: string, value: string, builder: string}
 */
function wgl_bridge_alt_item($post): array
{
    $url = wp_get_attachment_url((int) $post->ID);

    return [
        'ref' => 'attachment/' . (int) $post->ID . '/alt',
        'title' => wp_strip_all_tags((string) $post->post_title),
        'url' => is_string($url) ? $url : '',
        'value' => (string) get_post_meta((int) $post->ID, '_wp_attachment_image_alt', true),
        'builder' => '',
    ];
}

/**
 * Where a library picture's main file is, when it is one that lighter copies may be made beside:
 * a JPEG, PNG or WebP that is there, inside the uploads folder. Or why not.
 *
 * @return array{0: string, 1: string} the file, and '' or why not
 */
function wgl_bridge_weight_file(int $id): array
{
    $file = (string) get_attached_file($id, true);
    $real = $file === '' ? false : realpath($file);
    $base = realpath((string) (wp_get_upload_dir()['basedir'] ?? ''));

    if ($real === false || !is_file($real)) {
        return ['', 'its file is missing'];
    }

    if ($base === false || strpos(wp_normalize_path($real), rtrim(wp_normalize_path($base), '/') . '/') !== 0) {
        return ['', 'its file is not in the uploads folder'];
    }

    $mime = (string) get_post_mime_type($id);

    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !wp_image_editor_supports(['mime_type' => $mime])) {
        return ['', 'this kind of picture cannot be made smaller here'];
    }

    // An animated WebP or PNG says so before its first frame.
    $head = (string) file_get_contents($real, false, null, 0, 65536);

    if (($mime === 'image/webp' && substr($head, 12, 4) === 'VP8X' && (ord($head[20] ?? "\0") & 2) !== 0)
        || ($mime === 'image/png' && strpos(explode('IDAT', $head, 2)[0], 'acTL') !== false)) {
        return ['', 'it moves, and a smaller copy would stand still'];
    }

    return [$file, ''];
}

/** 'lighter' while the picture uses the copies made here, 'as uploaded' otherwise. */
function wgl_bridge_weight_now(int $id): string
{
    $kept = get_post_meta($id, '_wgl_lighter', true);

    return is_array($kept) && ($kept['done'] ?? false) === true && (string) get_post_meta($id, '_wp_attached_file', true) === $kept['now'] ? 'lighter' : 'as uploaded';
}

/**
 * Make one smaller copy of $from at $to. With $size the picture is cut or fitted to it.
 *
 * @param array{width?: int, height?: int, crop?: bool|array}|null $size
 * @return array{file: string, width: int, height: int, mime-type: string, filesize: int}|null null when none was made
 */
function wgl_bridge_weight_copy(string $from, ?array $size, string $suffix, array &$made, callable $keep): ?array
{
    $editor = wp_get_image_editor($from);

    if (is_wp_error($editor)) {
        return null;
    }

    // A camera's "turn me" note is not kept in a copy, so the copy is turned.
    if (method_exists($editor, 'maybe_exif_rotate')) {
        $editor->maybe_exif_rotate();
    }

    if ($size !== null && is_wp_error($editor->resize((int) ($size['width'] ?? 0) ?: null, (int) ($size['height'] ?? 0) ?: null, $size['crop'] ?? false))) {
        return null;
    }

    $is = $editor->get_size();
    $info = pathinfo($from);
    $stem = $info['dirname'] . '/' . $info['filename'] . ($suffix !== '' ? $suffix : '-' . $is['width'] . 'x' . $is['height']);

    // Never over a file that is there already.
    for ($n = 1, $to = $stem . '.' . $info['extension']; file_exists($to); $n++) {
        $to = $stem . '-' . $n . '.' . $info['extension'];
    }

    // Named before it is written, so that Undo takes it away even after a save that stopped half way.
    $keep(basename($to));
    // The name was checked and listed, so no plugin that prefers another format may change it.
    add_filter('image_editor_output_format', '__return_empty_array', PHP_INT_MAX);
    $saved = $editor->save($to);
    remove_filter('image_editor_output_format', '__return_empty_array', PHP_INT_MAX);

    if (is_wp_error($saved) || !is_file($to) || basename((string) $saved['path']) !== basename($to)) {
        return null;
    }

    clearstatcache(true, $to);

    // A copy that is not lighter than what it copies is not used.
    if (filesize($to) >= 0.9 * filesize($from)) {
        wp_delete_file($to);

        return null;
    }

    $made[] = basename($to);

    return ['file' => basename($to), 'width' => (int) $is['width'], 'height' => (int) $is['height'], 'mime-type' => (string) $saved['mime-type'], 'filesize' => (int) filesize($to)];
}

/** Give one picture lighter copies. The uploaded file stays as it is. Returns '' or why not. */
function wgl_bridge_lighten(int $id): string
{
    // A save that stopped half way is cleared first. A finished record is left over from a picture replaced
    // since: putting that back would undo the replacement, so it is only forgotten.
    $old = get_post_meta($id, '_wgl_lighter', true);

    if (is_array($old) && ($old['done'] ?? false) === true) {
        delete_post_meta($id, '_wgl_lighter');
    } else {
        wgl_bridge_unlighten($id);
    }

    [$file, $why] = wgl_bridge_weight_file($id);

    if ($why !== '') {
        return $why;
    }

    $size = @getimagesize($file);

    if (!$size) {
        return 'its file is not a picture that can be read';
    }

    wp_raise_memory_limit('image');
    $limit = wp_convert_hr_to_bytes((string) ini_get('memory_limit'));

    if ($limit > 0 && $size[0] * $size[1] * 10 > $limit - memory_get_usage()) {
        return 'it is too large to make smaller in the memory this website has';
    }

    require_once ABSPATH . 'wp-admin/includes/image.php';
    $meta = wp_get_attachment_metadata($id, true);
    $kept = [
        'done' => false,
        'file' => (string) get_post_meta($id, '_wp_attached_file', true),
        'meta' => metadata_exists('post', $id, '_wp_attachment_metadata') ? get_post_meta($id, '_wp_attachment_metadata', true) : null,
        'made' => [],
        'now' => '',
    ];
    $keep = static function (string $name) use ($id, &$kept): void {
        $kept['made'][] = $name;
        update_post_meta($id, '_wgl_lighter', wp_slash($kept));
    };
    $made = [];
    $meta = is_array($meta) ? $meta : [];
    $full = basename($file);
    $large = max($size[0], $size[1]) > 2560;
    $main = wgl_bridge_weight_copy($file, $large ? ['width' => 2560, 'height' => 2560] : null, $large ? '-scaled' : '-lighter', $made, $keep);
    $sizes = is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [];
    $done = [];

    foreach (wp_get_registered_image_subsizes() as $name => $wanted) {
        $have = $sizes[$name]['file'] ?? '';

        // It has a smaller copy of its own already.
        if ($have !== '' && $have !== $full && is_file(dirname($file) . '/' . $have)) {
            continue;
        }

        $same = serialize([$wanted['width'], $wanted['height'], $wanted['crop']]);
        $done[$same] = $done[$same] ?? wgl_bridge_weight_copy($file, $wanted, '', $made, $keep);

        if ($done[$same] !== null) {
            $sizes[$name] = $done[$same];
        }
    }

    // What still names the heavy file as a size names the lighter one.
    foreach ($main === null ? [] : $sizes as $name => $one) {
        if (($one['file'] ?? '') === $full) {
            $sizes[$name] = $main;
        }
    }

    if ($made === []) {
        wgl_bridge_unlighten($id);

        return 'no copy of it would be lighter';
    }

    $dir = dirname($kept['file']);
    $now = $main === null ? $kept['file'] : ($dir === '.' ? '' : $dir . '/') . $main['file'];
    $meta = array_merge($meta, [
        'file' => $main === null ? ($meta['file'] ?? $now) : $now,
        'width' => $main['width'] ?? $size[0],
        'height' => $main['height'] ?? $size[1],
        'filesize' => $main['filesize'] ?? (int) filesize($file),
        'sizes' => $sizes,
    ]);

    if ($main !== null && !isset($meta['original_image'])) {
        $meta['original_image'] = $full;
    }

    update_post_meta($id, '_wp_attached_file', wp_slash($now));
    wp_update_attachment_metadata($id, $meta);
    $kept = ['done' => true, 'now' => $now, 'made' => $made] + $kept;
    update_post_meta($id, '_wgl_lighter', wp_slash($kept));
    clean_post_cache($id);

    return '';
}

/**
 * Whether a page, a setting or a builder's data names this file, other than the picture's own record.
 * A copy that is named has been used since, and deleting it would leave a broken picture.
 */
function wgl_bridge_weight_named(string $name): bool
{
    global $wpdb;

    // Builders keep addresses as JSON, and the name alone is the same there.
    $like = '%' . $wpdb->esc_like($name) . '%';

    foreach ([
        "SELECT 1 FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_content LIKE %s LIMIT 1",
        "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key NOT IN ('_wgl_lighter', '_wp_attachment_metadata', '_wp_attached_file') AND meta_value LIKE %s LIMIT 1",
        "SELECT 1 FROM {$wpdb->options} WHERE option_name NOT LIKE '%%transient%%' AND option_value LIKE %s LIMIT 1",
    ] as $query) {
        if ($wpdb->get_var($wpdb->prepare($query, $like)) !== null) {
            return true;
        }
    }

    return false;
}

/**
 * Put a picture back as it was before wgl_bridge_lighten(), and take away only the files that made,
 * and of those only the ones nothing else has come to name.
 */
function wgl_bridge_unlighten(int $id): void
{
    $kept = get_post_meta($id, '_wgl_lighter', true);

    if (!is_array($kept)) {
        return;
    }

    // After a save that stopped half way, another file may have been chosen since: it stays.
    $is = (string) get_post_meta($id, '_wp_attached_file', true);

    if (($kept['done'] ?? false) !== true && $is !== (string) $kept['file'] && !in_array(basename($is), (array) $kept['made'], true)) {
        delete_post_meta($id, '_wgl_lighter');

        return;
    }

    $where = dirname((string) get_attached_file($id, true));
    update_post_meta($id, '_wp_attached_file', wp_slash((string) $kept['file']));

    if ($kept['meta'] === null) {
        delete_post_meta($id, '_wp_attachment_metadata');
    } else {
        update_post_meta($id, '_wp_attachment_metadata', wp_slash($kept['meta']));
    }

    foreach ((array) $kept['made'] as $name) {
        if (is_string($name) && $name !== '' && $name === basename($name) && is_file($where . '/' . $name) && !wgl_bridge_weight_named($name)) {
            wp_delete_file($where . '/' . $name);
        }
    }

    delete_post_meta($id, '_wgl_lighter');
    clean_post_cache($id);
}

/** How many published pages, posts and products print this file by its own address. */
function wgl_bridge_weight_printed(string $name): int
{
    return $name === '' ? 0 : count(get_posts(['post_type' => ['page', 'post', 'product'], 'post_status' => 'publish', 'numberposts' => 100,
        'fields' => 'ids', 'suppress_filters' => true, 's' => $name, 'search_columns' => ['post_content']]));
}

/**
 * Read or write how heavy a picture is: 'as uploaded' or 'lighter'. A request names the picture's
 * number and one of the two words, never a file.
 *
 * @param WP_Post|object       $post
 * @param array<string, mixed> $data
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_weight_answer($post, string $op, array $data): array
{
    $id = (int) $post->ID;

    if ($op === 'read') {
        [$file, $why] = wgl_bridge_weight_file($id);
        $url = (string) wp_get_attachment_url($id);

        if ($why !== '') {
            return [422, ['ok' => false, 'item' => true, 'error' => $why]];
        }

        return [200, ['ok' => true, 'item' => [
            'ref' => 'attachment/' . $id . '/weight',
            'title' => basename($file),
            'url' => $url,
            'value' => wgl_bridge_weight_now($id),
            'builder' => '',
            'bytes' => (int) filesize($file),
            'printed' => wgl_bridge_weight_printed(basename($url)),
        ]]];
    }

    if ($op !== 'write') {
        return [400, ['ok' => false, 'error' => 'op']];
    }

    $value = isset($data['value']) && is_string($data['value']) ? $data['value'] : '';
    $expect = isset($data['expect']) && is_string($data['expect']) ? $data['expect'] : '';

    if (!in_array($value, ['lighter', 'as uploaded'], true)) {
        return [400, ['ok' => false, 'item' => true, 'error' => 'value']];
    }

    $lock = wgl_bridge_search_lock($id);

    if ($lock === null) {
        return [503, ['ok' => false, 'error' => 'another change to this picture is being saved, so try again']];
    }

    try {
        wp_cache_delete($id, 'post_meta');

        if (!hash_equals(hash('sha256', wgl_bridge_weight_now($id)), $expect)) {
            return [409, ['ok' => false, 'error' => 'changed']];
        }

        if ($value === wgl_bridge_weight_now($id)) {
            return [200, ['ok' => true, 'sha' => hash('sha256', $value)]];
        }

        if ($value === 'lighter') {
            $why = wgl_bridge_lighten($id);

            if ($why !== '') {
                return [422, ['ok' => false, 'item' => true, 'error' => $why]];
            }
        } else {
            wgl_bridge_unlighten($id);
        }

        return [200, ['ok' => true, 'sha' => hash('sha256', $value)]];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * A page of what is on the site, for a plan: published pages, posts and products with their words,
 * and beside them the pictures, so that a shop of 300 products is two requests and not four. Only what a visitor can read: never a price, stock, an order or a customer. The
 * cart, checkout, account and shop pages are WooCommerce's to draw, and are left out.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_things(int $from): array
{
    $list = ['numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => true];
    $out = get_option('show_on_front') === 'page' ? [(int) get_option('page_for_posts')] : [];

    foreach (function_exists('wc_get_page_id') ? ['cart', 'checkout', 'myaccount', 'shop'] : [] as $page) {
        $out[] = (int) wc_get_page_id($page);
    }

    $queries = [
        'items' => ['post_type' => function_exists('wc_get_product') ? ['page', 'post', 'product'] : ['page', 'post'], 'post_status' => ['publish'],
            'has_password' => false, 'post__not_in' => array_values(array_filter($out, static function (int $id): bool {
                return $id > 0;
            }))] + $list,
        'pictures' => ['post_type' => ['attachment'], 'post_status' => ['inherit', 'publish'], 'post_mime_type' => 'image', 'has_password' => false] + $list,
    ];
    $found = [];
    $totals = [];
    $next = 0;

    foreach ($queries as $what => $query) {
        $ids = get_posts($query);
        $some = array_slice($ids, $from, WGL_THINGS_A_PAGE);
        $posts = [];

        if ($some !== []) {
            // All of this page at once, so that their metas and categories are read in one go.
            unset($query['fields']);
            $posts = get_posts(['post__in' => $some] + $query);
        }

        $found[$what] = $posts;
        $totals[$what] = count($ids);
        $next = $from + count($some) < count($ids) ? $from + WGL_THINGS_A_PAGE : $next;
    }

    $pictures = [];

    foreach ($found['pictures'] as $post) {
        if (!wgl_bridge_picture_public($post)) {
            continue;
        }

        $item = wgl_bridge_alt_item($post);
        $file = get_attached_file((int) $post->ID);
        $pictures[] = [
            'id' => (int) $post->ID,
            'name' => is_string($file) && $file !== '' ? basename($file) : $item['title'],
            'url' => $item['url'],
            'alt' => $item['value'],
            'bytes' => is_string($file) && is_file($file) ? (int) filesize($file) : 0,
        ];
    }

    return [200, ['ok' => true, 'items' => array_map('wgl_bridge_thing', $found['items']), 'pictures' => $pictures, 'next' => $next,
        'total' => $totals['items'], 'images' => $totals['pictures'], 'others' => $from === 0 ? wgl_bridge_other_addresses($out) : null, 'home' => home_url('/'), 'left_out' => true, 'search' => wgl_bridge_seo_plugin() === '' && wgl_bridge_search_reads()]];
}

/**
 * The addresses this site answers that `things` does not list: other kinds of content, pages behind a password, a
 * shop's own pages. Only their addresses, so that a link to one is never called broken. Null when there are too many.
 *
 * @param list<int> $left the pages left out of the list
 * @return list<string>|null
 */
function wgl_bridge_other_addresses(array $left): ?array
{
    $own = ['page', 'post', 'product'];
    $kinds = array_values(array_diff(get_post_types(['public' => true]), $own, ['attachment']));
    $list = ['post_status' => ['publish'], 'numberposts' => 501, 'fields' => 'ids', 'suppress_filters' => true];
    $ids = array_merge(array_filter($left, static function (int $id): bool {
        return $id > 0;
    }), get_posts(['post_type' => $own, 'has_password' => true] + $list), $kinds === [] ? [] : get_posts(['post_type' => $kinds] + $list));

    if (count($ids) > 500) {
        return null;
    }

    $addresses = array_map('get_permalink', $ids);
    // WordPress sends a page's old address on to its new one.
    $renamed = get_posts(['post_type' => $own, 'meta_key' => '_wp_old_slug'] + $list);

    foreach ($renamed as $id) {
        $now = (string) get_permalink($id);

        foreach ((array) get_post_meta($id, '_wp_old_slug', false) as $slug) {
            $addresses[] = preg_replace('#[^/]+(/?)$#D', rawurlencode((string) $slug) . '$1', $now);
        }
    }

    if (count($renamed) > 500) {
        return null;
    }

    foreach ($kinds as $kind) {
        $addresses[] = get_post_type_archive_link($kind);
    }

    return array_values(array_filter($addresses, 'is_string'));
}

/** Text without its tags, on one line. */
function wgl_bridge_plain(string $html): string
{
    // A space where a tag was, so that the end of one paragraph and the start of the next stay two words.
    $text = html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return trim((string) preg_replace('/[\s\x{00a0}]+/u', ' ', $text));
}

/**
 * One page, post or product as a plan reads it. `uses` are the numbers of the pictures it shows.
 *
 * @param WP_Post|object $post
 * @return array<string, mixed>
 */
function wgl_bridge_thing($post): array
{
    $id = (int) $post->ID;
    $content = (string) $post->post_content;
    $words = wgl_bridge_plain($content);
    $taxonomy = ['product' => 'product_cat', 'post' => 'category'][$post->post_type] ?? '';
    $terms = $taxonomy !== '' ? get_the_terms($id, $taxonomy) : false;
    $default = $taxonomy !== '' ? (int) get_option($taxonomy === 'category' ? 'default_category' : 'default_product_cat') : 0;
    $names = [];
    $real = 0;

    foreach (is_array($terms) ? $terms : [] as $term) {
        $names[] = mb_substr(wgl_bridge_plain((string) $term->name), 0, 200);
        $real += (int) $term->term_id === $default ? 0 : 1;
    }

    // Every run in these is bounded: an unbounded one takes for ever over tags that never close.
    preg_match_all('/<a\s[^<>]{0,1000}?(?<=\s)href\s{0,5}=\s{0,5}(["\'])([^"\'<>]{0,500})\1/i', $content, $links);
    preg_match_all('/<h([1-6])[\s>\/]/i', $content, $headings);
    preg_match_all('/wp-image-([1-9][0-9]{0,17})/', $content, $shown);
    $picture = (int) get_post_meta($id, '_thumbnail_id', true);
    $gallery = $post->post_type === 'product' ? explode(',', (string) get_post_meta($id, '_product_image_gallery', true)) : [];
    $url = get_permalink($post);

    // When a post was published says which are old.
    return ($post->post_type === 'post' ? ['date' => substr((string) ($post->post_date ?? ''), 0, 10)] : []) + [
        'ref' => $post->post_type . '/' . $id,
        'type' => (string) $post->post_type,
        'id' => $id,
        'title' => mb_substr(wgl_bridge_plain((string) $post->post_title), 0, 200),
        'url' => is_string($url) ? $url : '',
        'words' => mb_substr($words, 0, 1200),
        'length' => mb_strlen($words),
        'hash' => md5($words),
        'excerpt' => mb_substr(wgl_bridge_plain((string) $post->post_excerpt), 0, 1200),
        'search_title' => (string) get_post_meta($id, '_wgl_search_title', true),
        'search_description' => (string) get_post_meta($id, '_wgl_search_description', true),
        'categories' => $names,
        'uncategorised' => $taxonomy !== '' && $real === 0,
        'picture' => $picture,
        'builder' => wgl_bridge_builder($post),
        'links' => array_slice(array_values(array_unique(array_map(static function (string $href): string {
            return html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }, $links[2]))), 0, 200),
        'headings' => array_slice(array_map('intval', $headings[1]), 0, 100),
        // Something to see that is not words: a block that draws itself, a picture, a film, a form.
        'shows' => preg_match('~/-->|<(?:img|picture|iframe|video|audio|object|embed|svg|form|table|canvas)\b~i', $content) === 1,
        'uses' => array_values(array_unique(array_filter(array_map('intval', array_merge([$picture], $gallery, $shown[1]))))),
        'bare' => wgl_bridge_bare_pictures($content),
    ];
}

/**
 * The pictures a text shows with no description of their own, as an HTML parser reads it: one in a
 * comment or a script is not one.
 *
 * @return list<array{src: string, id: int}> id is the number the picture's class gives, or 0
 */
function wgl_bridge_bare_pictures(string $content): array
{
    if (stripos($content, '<img') === false || !class_exists('DOMDocument')) {
        return [];
    }

    $page = new DOMDocument();
    $quiet = libxml_use_internal_errors(true);
    $page->loadHTML('<?xml encoding="utf-8"?><div>' . $content . '</div>');
    libxml_clear_errors();
    libxml_use_internal_errors($quiet);
    $bare = [];

    foreach ($page->getElementsByTagName('img') as $img) {
        if (count($bare) < 100 && trim($img->getAttribute('alt')) === '' && $img->getAttribute('src') !== '') {
            $bare[] = ['src' => $img->getAttribute('src'), 'id' => preg_match('/(?:^|\s)wp-image-([1-9][0-9]{0,17})(?:\s|$)/', $img->getAttribute('class'), $m) === 1 ? (int) $m[1] : 0];
        }
    }

    return $bare;
}

/**
 * A picture into the media library. What it is comes from its bytes, never from its name.
 *
 * Nobody has agreed to it yet, so it is private: WordPress lists it to nobody but the site's own
 * editors, and its address has 16 random letters and digits in it. When this site can read the file
 * Webgentic keeps it in (keep), nothing stays at that address: wgl_bridge_media_place() puts it there
 * as the change is published. wgl_bridge_media_show() makes it an ordinary picture after that.
 *
 * @param array<string, mixed> $data name, alt, data (base64), keep
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_media(array $data): array
{
    $bytes = isset($data['data']) && is_string($data['data']) ? base64_decode($data['data'], true) : false;
    $size = is_string($bytes) && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
    $ext = is_array($size) ? (WGL_MEDIA_TYPES[$size['mime'] ?? ''] ?? '') : '';

    if ($ext === '') {
        return [400, ['ok' => false, 'error' => 'not a picture']];
    }

    $name = isset($data['name']) && is_string($data['name']) ? (string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $data['name']) : '';
    $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    $title = $name === '' ? 'picture' : substr($name, 0, 60);
    $name = $title . '-' . strtolower(wp_generate_password(16, false)) . '.' . $ext;
    $alt = isset($data['alt']) && is_string($data['alt']) ? substr(wp_strip_all_tags($data['alt']), 0, 1000) : '';
    $put = wp_upload_bits($name, null, $bytes);

    if (!empty($put['error']) || empty($put['file'])) {
        return [500, ['ok' => false, 'error' => 'the uploads folder could not be written']];
    }

    require_once ABSPATH . 'wp-admin/includes/image.php';
    $id = wp_insert_attachment(wp_slash([
        'post_mime_type' => $size['mime'],
        'post_title' => $title,
        'post_status' => 'private',
        'post_author' => wgl_bridge_author(isset($data['author']) && is_string($data['author']) ? $data['author'] : ''),
        'meta_input' => ['_wgl_made' => '1'],
    ]), $put['file'], 0, true);

    if (is_wp_error($id) || !$id) {
        wp_delete_file($put['file']);

        return [500, ['ok' => false, 'error' => 'not saved']];
    }

    wp_update_attachment_metadata((int) $id, wp_generate_attachment_metadata((int) $id, $put['file']));
    update_post_meta((int) $id, '_wp_attachment_image_alt', wp_slash($alt));

    $keep = isset($data['keep']) && is_string($data['keep']) ? $data['keep'] : '';
    $file = wgl_bridge_kept_file($keep);
    $kept = $file !== '' && hash_file('sha256', $file) === hash('sha256', $bytes) && wgl_bridge_picture_hide((int) $id, $keep);

    if (!$kept) {
        // Not all of it could be taken away: as before then, at an address nobody can guess.
        wgl_bridge_media_place((int) $id, false);
    }

    return [200, ['ok' => true, 'id' => (int) $id, 'url' => (string) wp_get_attachment_url((int) $id), 'width' => (int) $size[0], 'height' => (int) $size[1], 'kept' => $kept]];
}

/** The file outside the website that Webgentic keeps a waiting picture in, or '' when this site cannot read it. */
function wgl_bridge_kept_file(string $keep): string
{
    $root = wgl_bridge_preview_root();
    $file = $root . '/pictures/' . $keep;

    return $root !== '' && preg_match('/^[0-9a-f]{32}$/D', $keep) === 1 && is_file($file) && !is_link($file) && is_readable($file) ? $file : '';
}

/** A picture's file name without its size and ending, as WordPress first saved it: quay-7k2 of quay-7k2-scaled.jpg. */
function wgl_bridge_picture_name(int $id): string
{
    $file = basename((string) (wp_get_original_image_path($id) ?: get_attached_file($id)));

    return (string) preg_replace('/(?:-scaled|-rotated|-e\d{10,})*\.[^.]+$/', '', $file);
}

/**
 * Take a picture's files out of the uploads folder, every size of it: nobody can open its address
 * then. The file Webgentic keeps has all of it. Its name has 16 random letters and digits, so
 * no other picture's name starts with it.
 */
function wgl_bridge_picture_hide(int $id, string $keep): bool
{
    $name = wgl_bridge_picture_name($id);
    $folder = dirname((string) get_attached_file($id));

    if (preg_match('/-[a-z0-9]{16}$/D', $name) !== 1 || wgl_bridge_kept_file($keep) === '') {
        return false;
    }

    $files = @scandir($folder);

    // Noted first: a file that could not be taken away is then still known to be a waiting one.
    update_post_meta($id, '_wgl_kept', $keep);

    // Without the list, or the note, its files stay where they are.
    if ($files === false || (string) get_post_meta($id, '_wgl_kept', true) !== $keep) {
        return false;
    }

    $left = false;

    foreach ($files as $file) {
        if (preg_match('/^' . preg_quote($name, '/') . '[-.]/', $file) === 1 && !@unlink($folder . '/' . $file)) {
            $left = true;
        }
    }

    return !$left;
}

/**
 * Take a picture away from its address again, when the page that was to show it could not be
 * changed after all.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_media_hide(int $id, string $keep): array
{
    $post = $id > 0 ? get_post($id) : null;

    if (!$post || $post->post_type !== 'attachment' || $post->post_status !== 'private' || (string) get_post_meta($id, '_wgl_made', true) === '') {
        return [404, ['ok' => false, 'error' => 'no such picture']];
    }

    return wgl_bridge_picture_hide($id, $keep) ? [200, ['ok' => true]] : [500, ['ok' => false, 'error' => 'not taken away']];
}

/**
 * Put a waiting picture at the address it was given, with the smaller sizes WordPress makes. The
 * page that shows it is written after this. With $ifUsed, only when something speaks of it already.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_media_place(int $id, bool $ifUsed): array
{
    $post = $id > 0 ? get_post($id) : null;

    if (!$post || $post->post_type !== 'attachment' || (string) get_post_meta($id, '_wgl_made', true) === '') {
        return [404, ['ok' => false, 'error' => 'no such picture']];
    }

    $keep = (string) get_post_meta($id, '_wgl_kept', true);

    if ($keep === '') {
        return [200, ['ok' => true, 'placed' => true]];
    }

    if ($ifUsed && !wgl_bridge_picture_used($id)) {
        return [200, ['ok' => true, 'placed' => false]];
    }

    $from = wgl_bridge_kept_file($keep);
    $to = (string) (wp_get_original_image_path($id) ?: get_attached_file($id));
    $url = (string) wp_get_attachment_url($id);

    if ($from === '' || $to === '' || !wp_mkdir_p(dirname($to)) || !@copy($from, $to)) {
        return [500, ['ok' => false, 'error' => 'the uploads folder could not be written']];
    }

    // The permissions wp_upload_bits() gives a new file.
    @chmod($to, ((int) fileperms(dirname($to))) & 0666);
    require_once ABSPATH . 'wp-admin/includes/image.php';
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $to));

    if ((string) wp_get_attachment_url($id) !== $url || !is_file((string) get_attached_file($id))) {
        wgl_bridge_picture_hide($id, $keep);

        return [500, ['ok' => false, 'error' => 'the picture came out with another name']];
    }

    delete_post_meta($id, '_wgl_kept');

    return [200, ['ok' => true, 'placed' => true]];
}

/**
 * The waiting pictures whose files are outside the website.
 *
 * @return array<int, string> number => token
 */
function wgl_bridge_kept_pictures(): array
{
    global $wpdb;
    $kept = [];

    // The newest: what somebody is looking at now.

    foreach ((array) $wpdb->get_results("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wgl_kept' ORDER BY post_id DESC LIMIT 500") as $row) {
        $kept[(int) $row->post_id] = (string) $row->meta_value;
    }

    return $kept;
}

/**
 * Pictures the media library has, 24 at a time, each with a small copy to look at. None that belongs
 * to a page that is not published, and none that waits for Publish.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_media_list(string $word, int $from, int $id = 0): array
{
    // As the media library itself searches: by file name too.
    add_filter('wp_allow_query_attachment_by_filename', '__return_true');
    $posts = get_posts([
        'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => array_keys(WGL_MEDIA_TYPES), 'numberposts' => 25,
        'offset' => $from, 'orderby' => 'ID', 'order' => 'DESC', 's' => $word, 'include' => $id > 0 ? [$id] : [], 'suppress_filters' => false,
    ]);
    $items = [];

    foreach (array_slice($posts, 0, 24) as $post) {
        $url = (string) wp_get_attachment_url((int) $post->ID);
        $file = (string) get_attached_file((int) $post->ID);
        $meta = wp_get_attachment_metadata((int) $post->ID);
        $meta = is_array($meta) ? $meta : [];

        if ($url === '' || get_post_status((int) $post->ID) !== 'publish' || !is_file($file)) {
            continue;
        }

        $small = '';

        foreach ([$meta['sizes']['thumbnail']['file'] ?? '', $meta['sizes']['medium']['file'] ?? '', basename($file)] as $name) {
            $path = dirname($file) . '/' . basename((string) $name);

            if ($name !== '' && is_file($path) && filesize($path) <= 40000 && is_array($size = @getimagesize($path)) && isset(WGL_MEDIA_TYPES[$size['mime'] ?? ''])) {
                $small = 'data:' . $size['mime'] . ';base64,' . base64_encode((string) file_get_contents($path));

                break;
            }
        }

        $items[] = [
            'id' => (int) $post->ID, 'url' => $url, 'name' => basename($file), 'title' => (string) $post->post_title,
            'alt' => (string) get_post_meta((int) $post->ID, '_wp_attachment_image_alt', true),
            'width' => (int) ($meta['width'] ?? 0), 'height' => (int) ($meta['height'] ?? 0), 'small' => $small,
        ];
    }

    return [200, ['ok' => true, 'items' => $items, 'more' => count($posts) > 24, 'next' => $from + min(24, count($posts))]];
}

/** Who may see a picture nobody has agreed to yet: somebody signed in who may add pictures to this site. */
function wgl_bridge_may_see_kept(): bool
{
    return is_user_logged_in() && current_user_can('upload_files');
}

/**
 * Show a waiting picture to an editor: at /?wgl_picture=106, and at the address it will have, which
 * WordPress is asked for while no file is there. Anybody else gets what a missing file gives.
 */
function wgl_bridge_picture_serve(): void
{
    $asked = isset($_GET['wgl_picture']) && is_string($_GET['wgl_picture']) ? $_GET['wgl_picture'] : '';
    $file = basename((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
    $byName = preg_match('/-[a-z0-9]{16}(?:-scaled|-rotated|-\d+x\d+)*\.(?:jpe?g|png|gif|webp)$/D', $file) === 1;

    if (($asked === '' && !$byName) || !in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')), ['GET', 'HEAD'], true)) {
        return;
    }

    $path = '';

    if (wgl_bridge_may_see_kept()) {
        $kept = $asked === '' ? wgl_bridge_kept_pictures() : [];

        if (preg_match('/^[1-9]\d{0,17}$/D', $asked) === 1) {
            $path = wgl_bridge_kept_file((string) get_post_meta((int) $asked, '_wgl_kept', true));
        }

        foreach ($kept as $id => $keep) {
            if (preg_match('/^' . preg_quote(wgl_bridge_picture_name($id), '/') . '[-.]/', $file) === 1) {
                $path = wgl_bridge_kept_file($keep);
            }
        }
    }

    $size = $path === '' ? false : @getimagesize($path);

    if (!is_array($size) || !isset(WGL_MEDIA_TYPES[$size['mime'] ?? ''])) {
        if ($asked !== '') {
            nocache_headers();
            status_header(404);
            exit;
        }

        return;
    }

    while (ob_get_level() > 0 && ob_end_clean()) {
        continue;
    }

    nocache_headers();
    status_header(200);
    header('Cache-Control: no-store, private, max-age=0');
    header('Content-Type: ' . $size['mime']);
    header('Content-Length: ' . (int) filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    readfile($path);
    exit;
}

add_action('init', 'wgl_bridge_picture_serve', 0);

/**
 * In a page an editor looks at before Publish (a preview, a draft), a waiting picture is asked for at
 * the address that shows it to editors. On a page visitors see there is none.
 *
 * @param mixed $html
 * @return mixed
 */
function wgl_bridge_show_kept($html)
{
    if (!is_string($html) || !wgl_bridge_may_see_kept() || preg_match('/-[a-z0-9]{16}[-.]/', $html) !== 1) {
        return $html;
    }

    foreach (array_keys(wgl_bridge_kept_pictures()) as $id) {
        $name = wgl_bridge_picture_name($id);
        $shown = $name === '' ? null : preg_replace('~[^\s"\'<>(),=]*/' . preg_quote($name, '~') . '[-.][^\s"\'<>(),?]*~', esc_url(home_url('/?wgl_picture=' . $id)), $html);
        $html = is_string($shown) ? $shown : $html;
    }

    return $html;
}

add_filter('the_content', 'wgl_bridge_show_kept', PHP_INT_MAX);

/**
 * A picture Webgentic added, once its page is published: listed like any other.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_media_show(int $id): array
{
    $post = $id > 0 ? get_post($id) : null;

    if (!$post || $post->post_type !== 'attachment' || (string) get_post_meta($id, '_wgl_made', true) === '') {
        return [404, ['ok' => false, 'error' => 'no such picture']];
    }

    // One that somebody has put away since stays as they left it.
    if ($post->post_status !== 'private') {
        return [200, ['ok' => true]];
    }

    // One the owner took out of the page again before Publish was never published.
    if (!wgl_bridge_picture_used($id)) {
        return [200, ['ok' => true, 'shown' => false]];
    }

    $saved = wp_update_post(['ID' => $id, 'post_status' => 'inherit'], true);

    return is_wp_error($saved) || !$saved ? [500, ['ok' => false, 'error' => 'not saved']] : [200, ['ok' => true]];
}

/**
 * Take a picture Webgentic added out again, unless something on the site uses it.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_media_discard(int $id): array
{
    $post = $id > 0 ? get_post($id) : null;

    if (!$post || $post->post_type !== 'attachment' || (string) get_post_meta($id, '_wgl_made', true) === '') {
        return [404, ['ok' => false, 'error' => 'no such picture']];
    }

    if (wgl_bridge_picture_used($id, (string) get_post_meta($id, '_wgl_kept', true) !== '')) {
        return [409, ['ok' => false, 'error' => 'in use']];
    }

    return wp_delete_attachment($id, true) ? [200, ['ok' => true]] : [500, ['ok' => false, 'error' => 'not removed']];
}

/**
 * Whether anything on the site may show this picture: by its file name or by its number, in pages,
 * excerpts, fields, categories and settings. The database finds the rows that hold the name or the
 * digits at all; wgl_bridge_names_picture() reads those. When a look fails, yes.
 *
 * @param bool $waiting It was never on the website: a field or a setting that holds its number is then
 *        something else, such as ten posts to a page. One that has its name counts.
 */
function wgl_bridge_picture_used(int $id, bool $waiting = false): bool
{
    global $wpdb;
    $name = wgl_bridge_picture_name($id);

    if ($name === '') {
        return true;
    }

    $places = [
        [$wpdb->posts, 'ID', 'post_content', "ID <> %d AND post_type <> 'revision' AND post_status <> 'trash'", $id],
        [$wpdb->posts, 'ID', 'post_excerpt', "ID <> %d AND post_type <> 'revision' AND post_status <> 'trash'", $id],
        [$wpdb->postmeta, 'meta_id', 'meta_value', 'post_id <> %d', $id],
        [$wpdb->termmeta, 'meta_id', 'meta_value', 'meta_id > %d', 0],
        [$wpdb->options, 'option_id', 'option_value', 'option_name NOT LIKE %s', '%' . $wpdb->esc_like('_transient_') . '%'],
    ];

    foreach ($places as [$table, $key, $column, $where, $value]) {
        $last = 0;

        do {
            $found = $wpdb->query($wpdb->prepare(
                "SELECT $key AS k, $column AS v FROM $table WHERE $where AND $key > %d AND ($column LIKE %s OR $column LIKE %s) ORDER BY $key LIMIT 25",
                [$value, $last, '%' . $id . '%', '%' . $wpdb->esc_like($name) . '%']
            ));

            if ($found === false) {
                return true;
            }

            foreach ($wpdb->last_result as $row) {
                $last = (int) $row->k;

                if ($waiting && $table !== $wpdb->posts ? strpos((string) $row->v, $name) !== false : wgl_bridge_names_picture((string) $row->v, $id, $name)) {
                    return true;
                }
            }
        } while ($found === 25);
    }

    return false;
}

/**
 * Whether a stored text names a picture: its file in any size or type (quay-300x200.jpg of
 * quay.jpg, not quayside.jpg), or its number in the ways WordPress and its plugins write one down
 * (wp-image-106, "4, 106", {"pic": 106}, i:106; and a bare 104,106, not 1060). In doubt, yes.
 *
 * @param string $name the file name without its size and ending
 */
function wgl_bridge_names_picture(string $text, int $id, string $name): bool
{
    // Block attributes, HTML attributes and page builders write quotes as \u0022, &quot; and %22.
    $plain = (string) preg_replace_callback('/\\\\+u00([0-9a-f]{2})/i', static function (array $m): string {
        return chr((int) hexdec($m[1]));
    }, $text);
    $plain = rawurldecode(html_entity_decode($plain, ENT_QUOTES));
    $patterns = [
        '/(?<![a-z0-9_.-])' . preg_quote($name, '/') . '(?:-(?:\d+x\d+|scaled|rotated|e\d{10,}))*(?:@\dx)?\.(?:jpe?g|png|gif|webp|avif)(?![a-z0-9])/i',
        '/(?:wp-image-|wp-att-|attachment_)' . $id . '(?!\d)/',
        '/["\'\[(=,|]\s*' . $id . '\s*(?:["\'\]),;}|&\\\\]|$)/',
        // After a colon a semicolon is CSS (z-index:106;), but for a stored i:106;
        '/:\s*' . $id . '\s*(?:["\'\]),}|&\\\\]|$)|\bi:' . $id . ';/',
        '/=(?:\d+,)*' . $id . '[\s\/>]/',
        '/(?:^|["\'])[\d\s,;|]*(?<!\d)' . $id . '(?!\d)[\d\s,;|]*(?:["\'\\\\]|$)/',
    ];

    foreach ($patterns as $pattern) {
        // A look that fails gives false, not 0.
        if (preg_match($pattern, $text) !== 0 || preg_match($pattern, $plain) !== 0) {
            return true;
        }
    }

    return false;
}

function wgl_bridge_content(): void
{
    $body = (string) file_get_contents('php://input');
    $signature = isset($_SERVER['HTTP_X_WEBGENTIC_SIGNATURE']) ? (string) $_SERVER['HTTP_X_WEBGENTIC_SIGNATURE'] : '';
    [$status, $answer] = wgl_bridge_content_answer($body, $signature);

    nocache_headers();
    status_header($status);
    header('Content-Type: application/json; charset=utf-8');
    echo wp_json_encode($answer);
    exit;
}

add_action('admin_post_nopriv_wgl_content', 'wgl_bridge_content');

/**
 * The same signed request on the front of the site, for the one question that only a visitor's
 * load can answer: a plugin may register a shortcode there and not in the admin. Last of all, so
 * that one added late is in the list too.
 */
function wgl_bridge_codes(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_SERVER['HTTP_X_WEBGENTIC_SIGNATURE'])) {
        return;
    }

    $body = (string) file_get_contents('php://input', false, null, 0, 1000);
    $asked = json_decode($body, true);

    if (!is_array($asked) || ($asked['op'] ?? '') !== 'codes') {
        return;
    }

    [$status, $answer] = wgl_bridge_content_answer($body, (string) ($_SERVER['HTTP_X_WEBGENTIC_SIGNATURE'] ?? ''));
    status_header($status);
    nocache_headers();
    header('Content-Type: application/json');
    echo wp_json_encode($answer);
    exit;
}

add_action('template_redirect', 'wgl_bridge_codes', PHP_INT_MAX);
add_action('admin_post_wgl_content', 'wgl_bridge_content');

/* ---------------------------------------------------------------------------------------
 * FORMS (0.6)
 *
 * The AI may put a contact form on a page: one the site has already (the "forms" operation
 * above lists them), or the plugin's own, [wgl_contact_form]. Its own posts to
 *
 *     POST /wp-admin/admin-post.php?action=wgl_contact
 *
 * which anyone may call, signed in or not. It sends one email to the site's administrator address
 * and to no other, and stores nothing of the message. There is no nonce, as pages are cached.
 *
 * Spam plugins (CleanTalk and others) check any POST that holds an email address before our code
 * runs. When one refuses, it answers with a page of its own and wgl_bridge_contact_send() never
 * runs: no email goes, and no "Thank you" is shown, as only our own redirect leads to it.
 */

const WGL_CONTACT_SECONDS = 3;      // Quicker than this was not typed.
const WGL_CONTACT_AN_HOUR = 5;      // From one address.
const WGL_CONTACT_A_DAY = 60;       // From everyone together.
const WGL_CONTACT_AN_HOUR_SHARED = 20; // From everyone together, where visitors cannot be told apart.
const WGL_CONTACT_LENGTHS = ['name' => 100, 'email' => 200, 'message' => 5000];

/**
 * The forms of the site and the plugin's own, for the service to offer. Ids and titles only.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function wgl_bridge_forms(): array
{
    global $wpdb;

    $forms = [];
    $add = static function (string $kind, $id, $title) use (&$forms): void {
        $forms[] = ['kind' => $kind, 'id' => (int) $id, 'title' => (string) $title];
    };

    // Only those of a plugin that is running: without it the page would show the code itself.
    foreach (['contact-form-7' => ['wpcf7_contact_form', 'WPCF7_VERSION'], 'wpforms' => ['wpforms', 'WPFORMS_VERSION']] as $kind => [$type, $running]) {
        foreach (defined($running) ? get_posts(['post_type' => $type, 'post_status' => 'publish', 'numberposts' => 20, 'orderby' => 'ID', 'order' => 'ASC']) : [] as $post) {
            $add($kind, $post->ID, $post->post_title);
        }
    }

    foreach ([
        'gravityform' => [class_exists('GFForms'), 'gf_form WHERE is_active = 1 AND is_trash = 0'],
        'ninja_form' => [class_exists('Ninja_Forms'), 'nf3_forms'],
        'fluentform' => [defined('FLUENTFORM'), "fluentform_forms WHERE status = 'published'"],
    ] as $kind => [$running, $from]) {
        foreach ($running ? (array) $wpdb->get_results('SELECT id, title FROM ' . $wpdb->prefix . $from . ' ORDER BY id LIMIT 20') : [] as $row) {
            $add($kind, $row->id, $row->title);
        }
    }

    $add('wgl_contact_form', 0, '');

    return [200, ['ok' => true, 'forms' => $forms]];
}

function wgl_bridge_contact_register(): void
{
    add_shortcode('wgl_contact_form', 'wgl_bridge_contact_form');
}

add_action('init', 'wgl_bridge_contact_register');

/** When the form was made, signed, so that a POST made without ever reading the page is not sent. */
function wgl_bridge_contact_stamp(int $time): string
{
    return $time . '.' . wp_hash('wgl-contact|' . $time);
}

/** What [wgl_contact_form] prints: the form, or "Thank you" after it was sent. */
function wgl_bridge_contact_form(): string
{
    if (($_GET['wgl_contact'] ?? '') === 'sent') {
        return '<div class="wgl-contact" id="wgl-contact"><p role="status"><strong>Thank you.</strong> Your message has been sent.</p></div>';
    }

    // The address below sends nothing on a site that never showed the form.
    if (!get_option('wgl_contact_shown')) {
        update_option('wgl_contact_shown', 1);
    }

    return wgl_bridge_contact_html((string) (get_permalink() ?: home_url('/')));
}

/**
 * The form as HTML. It works without script: the browser points out an empty box or a wrong
 * address before anything is sent, and the server says the same at the box when it has to.
 *
 * @param array<string, string> $values What was typed, to keep.
 * @param array<string, string> $errors What is wrong, by box.
 */
function wgl_bridge_contact_html(string $back, array $values = [], array $errors = []): string
{
    static $made = 0;
    $n = ++$made > 1 ? '-' . $made : '';
    $first = array_key_first($errors);
    $box = static function (string $name, string $label) use ($n, $values, $errors, $first): string {
        $id = 'wgl-' . $name . $n;
        $is = ' id="' . $id . '" name="wgl_' . $name . '" maxlength="' . WGL_CONTACT_LENGTHS[$name] . '" required'
            . (isset($errors[$name]) ? ' aria-invalid="true" aria-describedby="' . $id . '-error"' : '')
            . ($first === $name ? ' autofocus' : '');
        $value = $values[$name] ?? '';
        $control = $name === 'message'
            ? '<textarea' . $is . ' rows="6">' . esc_textarea($value) . '</textarea>'
            : '<input type="' . ($name === 'email' ? 'email' : 'text') . '"' . $is . ' autocomplete="' . $name . '" value="' . esc_attr($value) . '">';

        return '<p><label for="' . $id . '">' . $label . '</label><br>' . $control
            . (isset($errors[$name]) ? '<br><strong id="' . $id . '-error">' . esc_html($errors[$name]) . '</strong>' : '') . '</p>';
    };

    // :where() weighs nothing, so a theme that styles its boxes keeps its own look. For one that
    // does not: the boxes stay inside the column, are tall enough to tap and use the page's type.
    return '<div class="wgl-contact" id="wgl-contact' . $n . '">'
        . '<style>:where(.wgl-contact input,.wgl-contact textarea){box-sizing:border-box;width:100%;padding:.5em;font:inherit}</style>'
        . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
        . '<input type="hidden" name="action" value="wgl_contact">'
        . '<input type="hidden" name="wgl_back" value="' . esc_attr($back) . '">'
        . '<input type="hidden" name="wgl_stamp" value="' . esc_attr(wgl_bridge_contact_stamp(time())) . '">'
        . $box('name', 'Your name') . $box('email', 'Your email address') . $box('message', 'Your message')
        // A trap for programs that fill in every box. Nobody sees it or can tab to it.
        . '<p style="position:absolute;left:-10000px" aria-hidden="true"><label for="wgl-leave' . $n . '">Leave this box empty</label>'
        . '<input type="text" id="wgl-leave' . $n . '" name="wgl_leave" tabindex="-1" autocomplete="off"></p>'
        . '<p><button type="submit" class="wp-element-button">Send message</button></p>'
        . '</form></div>';
}

/** The page to go back to: one of this site, or its front page. */
function wgl_bridge_contact_back(string $asked): string
{
    $home = home_url('/');
    $back = (string) wp_validate_redirect((string) preg_replace('/#.*$/s', '', $asked), $home);
    $back = rtrim((string) preg_replace('/(?<=[?&])wgl_contact=[^&]*&?/', '', $back), '?&');

    // This host and no other, whatever another plugin lets a redirect go to. No "@" before the
    // path: a name in front of the host reads like another site.
    return preg_match('~^https?://[^\s\\\\/@?#]+(?:[/?#][^\s\\\\]*)?$~iD', $back) === 1
        && strcasecmp((string) wp_parse_url($back, PHP_URL_HOST), (string) wp_parse_url($home, PHP_URL_HOST)) === 0 ? $back : $home;
}

/**
 * Whom a message is counted against, or '' where every visitor may seem to share one address: a
 * private or loopback REMOTE_ADDR, or a proxy's header naming somebody else that the site has not
 * resolved. Five an hour for everybody would close the form there, so only the whole site is
 * counted then. A sender can write such a header too: it gets them the site's hourly allowance
 * instead of their own five, and the day's total still holds.
 *
 * An IPv6 sender has a whole /64 to send from, so that is what counts as one.
 *
 * @param array<mixed> $server The address and proxy headers of the request, by their server names.
 */
function wgl_bridge_contact_from(array $server): string
{
    $packed = static function (string $address): string {
        $bytes = filter_var($address, FILTER_VALIDATE_IP) !== false ? (string) inet_pton($address) : '';

        // IPv4 written as IPv6 is that IPv4 address.
        return strlen($bytes) === 16 && strncmp($bytes, str_repeat("\0", 10) . "\xff\xff", 12) === 0 ? substr($bytes, 12) : $bytes;
    };
    $from = $packed((string) ($server['REMOTE_ADDR'] ?? ''));

    if ($from === '' || filter_var(inet_ntop($from), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return '';
    }

    // Resolved: the site has made REMOTE_ADDR the address every such header names. One header that
    // names it is not enough: a proxy's own address stands in the list of the proxy behind it.
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP'] as $header) {
        if (($server[$header] ?? '') !== ''
            && !in_array($from, array_map($packed, (array) preg_split('/[\s,;="\[\]]+/', (string) $server[$header])), true)
        ) {
            return '';
        }
    }

    return (string) inet_ntop(strlen($from) === 16 ? substr($from, 0, 8) . str_repeat("\0", 8) : $from);
}

/**
 * Whether one more message may go: so many an hour from one sender ('' for one that cannot be
 * told from the others), so many a day in all. It is counted before it is sent. The address is
 * kept only as a salted hash, for an hour.
 */
function wgl_bridge_contact_counted(string $address): bool
{
    $lock = wgl_bridge_search_lock(0); // No page is number 0: a lock of the form's own.

    if ($lock === null) {
        return false;
    }

    $kept = ($address === ''
        ? ['wgl_contact_hour' => [3600, WGL_CONTACT_AN_HOUR_SHARED]]
        : ['wgl_contact_' . wp_hash('wgl-contact-from|' . $address) => [3600, WGL_CONTACT_AN_HOUR]])
        + ['wgl_contact_all' => [86400, WGL_CONTACT_A_DAY]];
    $lists = [];

    foreach ($kept as $key => [$for, $most]) {
        $times = array_values(array_filter((array) get_transient($key), static fn ($time): bool => is_int($time) && $time > time() - $for));

        if (count($times) >= $most) {
            flock($lock, LOCK_UN);
            fclose($lock);

            return false;
        }

        $lists[$key] = array_merge($times, [time()]);
    }

    foreach ($lists as $key => $times) {
        set_transient($key, $times, $kept[$key][0]);
    }

    flock($lock, LOCK_UN);
    fclose($lock);

    return true;
}

/**
 * One POST of the form. It says where to go ('to'), or what to show again with what was typed.
 *
 * @param array<mixed> $post As PHP hands it over, with WordPress's slashes.
 * @return array{to: string}|array{notice: string, values: array<string, string>, errors: array<string, string>, back: string}
 */
function wgl_bridge_contact_answer(string $method, array $post, string $address): array
{
    if ($method !== 'POST' || !get_option('wgl_contact_shown')) {
        return ['to' => home_url('/')];
    }

    $typed = static function (string $key) use ($post): string {
        $value = isset($post[$key]) && is_string($post[$key]) ? wp_unslash($post[$key]) : '';

        return preg_match('//u', $value) === 1 ? str_replace("\0", '', $value) : '';
    };
    // No line break in a name or an address, so neither can add a line to the email's headers.
    $line = static fn (string $key): string => trim((string) preg_replace('/[\x00-\x1f\x7f\x{85}\x{2028}\x{2029}]+/u', ' ', $typed($key)));
    $back = wgl_bridge_contact_back($typed('wgl_back'));
    $values = ['name' => $line('wgl_name'), 'email' => $line('wgl_email'), 'message' => trim(str_replace(["\r\n", "\r"], "\n", $typed('wgl_message')))];
    $errors = [];

    foreach (['name' => 'Please type your name.', 'email' => 'Please type an email address we can reply to.', 'message' => 'Please type your message.'] as $name => $ask) {
        if ($values[$name] === '') {
            $errors[$name] = $ask;
        } elseif (mb_strlen($values[$name]) > WGL_CONTACT_LENGTHS[$name]) {
            $errors[$name] = 'Please shorten this to ' . number_format(WGL_CONTACT_LENGTHS[$name]) . ' characters or fewer.';
        } elseif ($name === 'email' && !is_email($values[$name])) {
            $errors[$name] = $ask;
        }
    }

    $again = static fn (string $notice): array => ['notice' => $notice, 'values' => $values, 'errors' => $errors, 'back' => $back];

    if ($errors !== []) {
        return $again('Your message has not been sent yet. Please check the boxes below.');
    }

    $sent = ['to' => $back . (strpos($back, '?') === false ? '?' : '&') . 'wgl_contact=sent#wgl-contact'];

    // The trap answers as a sent message does, so a program learns nothing from it.
    if ($typed('wgl_leave') !== '') {
        return $sent;
    }

    $stamp = $typed('wgl_stamp');
    // The time alone: a signature that begins like "3e5" would be read as part of the number.
    $at = (int) explode('.', $stamp)[0];

    // A person can be quick: they are told it did not go, and may press Send again.
    if (!hash_equals(wgl_bridge_contact_stamp($at), $stamp) || time() - $at < WGL_CONTACT_SECONDS) {
        return $again('Your message was not sent. Please wait a few seconds and press Send again.');
    }

    if (!wgl_bridge_contact_counted($address)) {
        return $again('Your message was not sent, as the form is busy or has had too many messages. Please try again later, or contact us another way.');
    }

    $host = (string) preg_replace('/^www\./i', '', (string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $went = wp_mail(
        (string) get_option('admin_email'),
        'A message from the contact form on ' . $host,
        "Name: {$values['name']}\nEmail: {$values['email']}\n\n{$values['message']}\n\nSent with the contact form on {$back}\n",
        ['From: Website contact form <wordpress@' . $host . '>', 'Reply-To: ' . $values['email']]
    );

    return $went ? $sent : $again('Sorry, your message could not be sent. Please try again later, or contact us another way.');
}

/**
 * The form again, on a page with the theme's styles, with what was typed and what to put right.
 * Made in the answer to the POST itself, so that nothing typed is kept anywhere.
 *
 * Not wp_head() and wp_footer(): in admin-post.php WordPress believes it is in the admin, and they
 * print its bar, and warnings, to a stranger. The theme's styles are asked for by name instead.
 *
 * @param array{notice: string, values: array<string, string>, errors: array<string, string>, back: string} $answer
 */
function wgl_bridge_contact_page(array $answer): string
{
    ob_start();
    echo '<!doctype html><html lang="' . esc_attr((string) get_bloginfo('language')) . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>Your message</title>';

    // A child theme's styles lean on its parent's, so the parent's come first.
    foreach (array_unique([get_template_directory_uri() . '/style.css', get_stylesheet_uri()]) as $sheet) {
        echo '<link rel="stylesheet" href="' . esc_url($sheet) . '">';
    }

    // A block theme keeps its colours and type in settings, and its fonts beside them.
    if (function_exists('wp_print_font_faces')) {
        wp_print_font_faces();
    }

    echo '<style>' . (function_exists('wp_get_global_stylesheet') ? wp_get_global_stylesheet() : '') . '</style>'
        . '</head><body><main style="max-width:40rem;margin:2rem auto;padding:0 1rem">'
        . '<p role="alert"><strong>' . esc_html($answer['notice']) . '</strong></p>'
        . wgl_bridge_contact_html($answer['back'], $answer['values'], $answer['errors'])
        . '<p><a href="' . esc_url($answer['back']) . '">Back to the page</a></p></main></body></html>';

    return (string) ob_get_clean();
}

function wgl_bridge_contact_send(): void
{
    // Named one by one, so that what the plugin reads of a request stays a list one can check.
    $from = wgl_bridge_contact_from([
        'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? '',
        'HTTP_X_FORWARDED_FOR' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
        'HTTP_FORWARDED' => $_SERVER['HTTP_FORWARDED'] ?? '',
        'HTTP_X_REAL_IP' => $_SERVER['HTTP_X_REAL_IP'] ?? '',
        'HTTP_CF_CONNECTING_IP' => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        'HTTP_TRUE_CLIENT_IP' => $_SERVER['HTTP_TRUE_CLIENT_IP'] ?? '',
    ]);
    $answer = wgl_bridge_contact_answer((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $_POST, $from);
    nocache_headers();

    if (isset($answer['to'])) {
        wp_safe_redirect($answer['to'], 303);
        exit;
    }

    status_header(200);
    header('Content-Type: text/html; charset=utf-8');
    echo wgl_bridge_contact_page($answer);
    exit;
}

add_action('admin_post_nopriv_wgl_contact', 'wgl_bridge_contact_send');
add_action('admin_post_wgl_contact', 'wgl_bridge_contact_send');
