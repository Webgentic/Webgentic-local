<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

use Webgentic\Local\Support\Config;

/**
 * The interface's HTML page.
 *
 * One page, no template engine, no build step. The signed-in page is a header of icon buttons,
 * then one view at a time: the chat (the conversation, the review of a proposed change and the
 * message box), the list of conversations and changes, Settings, or the Claude connection. The
 * JavaScript is static files from this origin, so the CSP can forbid inline script, and
 * they fill the page in with text only.
 *
 * Everything interpolated below goes through e(), including the base path, which comes from
 * a config file that a person edits.
 */
final class View
{
    /** @param array<string, mixed> $state */
    public static function page(Config $config, array $state): string
    {
        $base = rtrim((string) $config->get('base_path', ''), '/');
        $claimed = (bool) ($state['claimed'] ?? false);
        $signedIn = (bool) ($state['signed_in'] ?? false);
        $cmsRoute = (bool) ($state['cms_route'] ?? false);
        $cmsLabel = (string) ($state['cms_label'] ?? '');
        // For the drawer on the website's own pages: who may talk to the frame, and where the
        // site is. Both come from the config, never from the request.
        $siteOrigins = implode(' ', array_values(array_filter(
            (array) ($state['site_origins'] ?? []),
            static fn (mixed $origin): bool => is_string($origin) && $origin !== "'self'"
        )));
        $siteUrl = (string) $config->get('site_url', '');

        $body = match (true) {
            !$claimed => self::gate(self::claimPanel()),
            !$signedIn => self::gate(self::signInPanel($cmsRoute, $cmsLabel, $base)),
            // Only the owner's page holds the command that adds a person, and only when the name of
            // this install is known: without it the person would be added to another one.
            default => self::appPanel(
                ($state['owner'] ?? false) === true && is_string($state['instance'] ?? null)
                ? self::addPerson($cmsRoute, $cmsLabel, $state['instance'], is_string($state['config'] ?? null) ? $state['config'] : '', ($state['sudo'] ?? true) !== false) : '',
                ($state['owner'] ?? false) === true && $cmsRoute && $cmsLabel === 'WordPress' && $config->get('dock.enabled', true) !== false
                    ? self::openOnSite($siteUrl) : '',
                $config->get('dock.enabled', true) !== false && self::webAddress($siteUrl) ? self::liveSite($siteUrl, $cmsRoute ? $cmsLabel : '') : '',
                is_string($state['images'] ?? null) ? $state['images'] : ''
            ),
        };

        return '<!doctype html>'
            . '<html lang="en-GB"><head>'
            . '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
            . '<meta name="referrer" content="strict-origin-when-cross-origin">'
            . '<meta name="color-scheme" content="light dark">'
            . '<title>Webgentic Local</title>'
            . implode('', array_map(
                static fn (string $name): string => '<link rel="stylesheet" href="' . self::e($base) . '/assets/' . $name . '">',
                Assets::STYLES
            ))
            . '<link rel="preload" as="font" type="font/woff2" crossorigin href="' . self::e($base) . '/assets/' . Assets::FONTS[0] . '">'
            . '</head><body data-base="' . self::e($base) . '" data-site-origins="' . self::e($siteOrigins)
            . '" data-site-url="' . self::e($siteUrl) . '">'
            . $body
            . implode('', array_map(
                static fn (string $name): string => '<script src="' . self::e($base) . '/assets/' . $name . '" defer></script>',
                $signedIn && $claimed ? Assets::SCRIPTS : Assets::GATE_SCRIPTS
            ))
            . '</body></html>';
    }

    /** The claim and sign-in pages: the mark, then one panel in the middle of the page. */
    private static function gate(string $panel): string
    {
        return '<div class="gate">'
            . self::closeButton('gate-close')
            . '<p class="gate-mark">' . self::mark() . '<span>Webgentic Local</span></p>'
            . '<main id="app" class="gate-main">' . $panel . '</main>'
            . '</div>';
    }

    private static function claimPanel(): string
    {
        return '<section class="panel" aria-labelledby="claim-title">'
            . '<h1 class="view-heading" id="claim-title">Make your account</h1>'
            . '<p class="lead" id="claim-lead">The installer printed a link and a code on the terminal. '
            . 'Enter the code with the account you want to use.</p>'
            . '<form id="claim-form" class="form" autocomplete="off" novalidate>'
            . self::field('claim-code', 'Code from the installer', '<input id="claim-code" class="text-input" name="code" '
                . 'required autocomplete="off" spellcheck="false" inputmode="text">')
            . self::field('claim-email', 'Your email address', '<input id="claim-email" class="text-input" name="email" '
                . 'type="email" required autocomplete="username">')
            . self::field('claim-password', 'A password, at least 12 characters', '<input id="claim-password" '
                . 'class="text-input" name="password" type="password" required minlength="12" autocomplete="new-password">')
            . '<p class="form-error" id="claim-error" role="alert" hidden></p>'
            . '<button class="btn-primary btn-full" type="submit">Make my account</button>'
            . '</form>'
            . '<p class="hint">Lost the code? On the server, run '
            . '<code>sudo php bin/wgl claim:new</code> for a fresh link.</p>'
            . '</section>';
    }

    private static function signInPanel(bool $cmsRoute, string $cmsLabel, string $base): string
    {
        $cms = '';
        // With the site's own sign-in on offer, that is the one primary action and the local
        // form's button steps down to secondary.
        $localButton = 'btn-primary btn-full';

        if ($cmsRoute) {
            $cms = '<a class="btn-primary btn-full" id="cms-signin" href="' . self::e($base) . '/auth/cms/start">'
                . 'Sign in with ' . self::e($cmsLabel) . '</a>'
                . '<p class="hint">Uses your ' . self::e($cmsLabel)
                . ' administrator session. No new password.</p>'
                . '<p class="divider"><span>Or use a local account</span></p>';
            $localButton = 'btn-secondary btn-full';
        }

        return '<section class="panel" aria-labelledby="login-title">'
            . '<h1 class="view-heading" id="login-title">Sign in</h1>'
            . $cms
            . '<form id="login-form" class="form" novalidate>'
            . self::field('login-email', 'Email address', '<input id="login-email" class="text-input" name="email" '
                . 'type="email" required autocomplete="username">')
            . self::field('login-password', 'Password', '<input id="login-password" class="text-input" name="password" '
                . 'type="password" required autocomplete="current-password">')
            . '<p class="form-error" id="login-error" role="alert" hidden></p>'
            . '<button class="' . $localButton . '" type="submit">Sign in</button>'
            . '</form>'
            . '<p class="hint">There is no password reset by email, on purpose. On the server, '
            . 'run <code>php bin/wgl user:reset you@example.com</code>.</p>'
            . '</section>';
    }

    /** A visible label above its field, tied to it by id. */
    private static function field(string $id, string $label, string $input): string
    {
        return '<div class="field"><label for="' . self::e($id) . '">' . self::e($label) . '</label>'
            . $input . '</div>';
    }

    /**
     * The signed-in page: a header of icon buttons, then one of four views in the same space.
     * The chat (the conversation, the review of a change and the message box) is the default;
     * the list of conversations and changes, Settings and the Claude connection replace it
     * while open, with a Back button in the header. The account menu drops down from the
     * header. app.js fills everything in with text.
     */
    private static function appPanel(string $addPerson, string $openOnSite, string $liveSite, string $images): string
    {
        return '<div class="app" id="shell">'
            . self::header($liveSite !== '')
            . '<main class="workspace" id="app">'
            . self::listView()
            . self::settingsView($addPerson)
            . self::shortcuts()
            . self::improveView()
            . '<div class="chat-view" id="chat-view">'
            . '<div class="drawer-body" id="scroll">'
            . '<section class="welcome" id="welcome" aria-labelledby="welcome-title">'
            . '<div class="welcome-say">'
            . '<h1 class="empty-title" id="welcome-title">What shall we improve?</h1>'
            . '<p class="empty-lead">Ask for any change below in plain English, or start with one of these. '
            . 'Nothing goes live until you press Publish.</p>'
            . '</div>'
            . $openOnSite
            . '<div id="examples" class="start"></div>'
            . '</section>'
            . '<div id="transcript" class="transcript" aria-live="polite"></div>'
            . '<section id="review" class="card review" hidden aria-labelledby="review-title"></section>'
            . '</div>'
            . self::composer($images)
            . '</div>'
            . '</main>'
            . $liveSite
            . '</div>';
    }

    /**
     * The way from this page to the drawer on a WordPress site, for the owner who has made the
     * account and not opened the drawer yet (app.js shows it only then). WordPress prints the
     * Edit with AI button only for an administrator who is signed in to it, so the button goes through
     * WordPress's own sign-in. WordPress shows that form to somebody already signed in too, and this
     * page cannot know, so they have a link of their own. Every address is made from site_url in the
     * config, never from the request, and #webgentic opens the drawer (dock.js). Nothing is offered where site_url is not a plain web address.
     */
    private static function openOnSite(string $siteUrl): string
    {
        if (!self::webAddress($siteUrl)) {
            return '';
        }

        $site = rtrim($siteUrl, '/');

        return '<div class="welcome-site" id="welcome-site" hidden>'
            . '<a class="btn-primary btn-full" href="' . self::e($site . '/wp-login.php?redirect_to=' . rawurlencode($site . '/#webgentic')) . '">'
            . 'Sign in to WordPress and open your site</a>'
            . '<p class="field-note">The Edit with AI button is on your site while you are signed in to WordPress as an administrator. '
            . 'Already signed in there? <a href="' . self::e($site . '/#webgentic') . '">Open your site</a>.</p>'
            . '</div>';
    }

    /** A plain web address from the config, safe to make links from. */
    private static function webAddress(string $url): bool
    {
        return preg_match('~^https?://[a-z0-9.\[\]:-]+(?:/[^\s?#\\\\]*)?$~iD', $url) === 1;
    }

    /**
     * The website beside the chat, on the full page: a bar over it, and the site itself in a
     * frame. app.js gives the frame its address and shows the part; in the drawer it stays
     * hidden, because the website is already there. The sign-in link is for the case where
     * the site cannot be shown.
     */
    private static function liveSite(string $siteUrl, string $cmsLabel): string
    {
        $site = rtrim($siteUrl, '/');
        $signIn = $cmsLabel === 'WordPress'
            ? '<a class="btn-primary" id="live-signin" target="_blank" rel="noopener" hidden href="'
                . self::e($site . '/wp-login.php?redirect_to=' . rawurlencode($site . '/')) . '">Sign in to WordPress</a>'
            : '';

        return '<section class="live-site" id="live-site" aria-label="Your website" data-cms="' . self::e($cmsLabel) . '" hidden>'
            . '<div class="live-bar">'
            . '<span class="live-path" id="live-path"></span>'
            . self::iconButton('live-reload', 'refresh', 'Reload the page')
            . '<div class="live-seg live-size" role="group" aria-label="Size of the page">'
            . '<button type="button" data-live-size="desktop" aria-pressed="true">Desktop</button>'
            . '<button type="button" data-live-size="phone" aria-pressed="false">Phone</button>'
            . '</div>'
            . '<span class="live-shown" id="live-shown">Live site</span>'
            . '<div class="live-seg" id="live-which" role="group" aria-label="What is shown" hidden>'
            . '<button type="button" data-live-show="live" aria-pressed="true">Live site</button>'
            . '<button type="button" data-live-show="draft" aria-pressed="false">Your draft</button>'
            . '</div>'
            . '<a class="live-open" id="live-open" target="_blank" rel="noopener" title="Open in a new tab">'
            . self::icon('external') . '<span>Open in a new tab</span></a>'
            . '</div>'
            . '<div class="live-stage" id="live-stage">'
            . '<p class="live-note" id="live-note" role="status">Opening your website.</p>'
            . '<div class="live-blocked" id="live-blocked" hidden><p id="live-why" role="status"></p>'
            . $signIn
            . '<a class="btn-secondary" id="live-newtab" target="_blank" rel="noopener" hidden>Open your website</a></div>'
            . '<iframe id="live-frame" title="Your website" referrerpolicy="strict-origin-when-cross-origin"></iframe>'
            . '</div>'
            . '</section>';
    }

    /**
     * The top: the name of an open view, or of a draft with one word for its state;
     * on a chat, New chat once it holds a message (app.js hides the chat's own name, which is
     * read out and not shown). In the window on the website app.js puts the W, or the name of an
     * open view, in the middle, and History at the left of it. Then where the window stands, the Menu and
     * Close. The account and the rarer views are in the Menu; Edit is a tool of the message box.
     */
    private static function header(bool $withSite = false): string
    {
        return '<header class="drawer-header">'
            . '<div class="header-left">'
            // On the full page only: the way back to the website, at the page shown beside.
            . ($withSite ? '<a class="back-to-site" id="back-to-site" hidden>' . self::icon('back') . '<span>Back to the website</span></a>' : '')
            . self::iconButton('nav-back', 'back', 'Back to the chat', ' hidden')
            . '<span class="header-brand">' . self::mark() . '<span class="header-brand-name">Webgentic</span></span>'
            . '<div class="header-identity">'
            . '<span class="header-where" id="header-where" hidden></span>'
            . '<span class="header-title sr-only" id="header-title">New chat</span>'
            . '</div>'
            . self::toolButton('header-new', 'plus', 'New chat', 'New chat', ' hidden', 'header-tool')
            . '</div>'
            . '<div class="header-right">'
            . ($withSite ? '<button type="button" class="see-site" id="see-site" aria-pressed="false" hidden>See the site</button>' : '')
            . self::toolButton('choice-history', 'clock', 'History', 'History: every change, with Undo', ' aria-pressed="false"', 'header-tool')
            . self::iconButton('window-button', 'window', 'Move the window', ' hidden aria-controls="window-menu" aria-expanded="false"', 'dock-only')
            . self::toolButton('account-button', 'dots', 'Menu', 'Menu', ' aria-controls="account-menu" aria-expanded="false"', 'header-tool')
            . self::closeButton('dock-close')
            . '</div>'
            . self::windowMenu()
            . '<div class="menu-popover" id="account-menu" hidden>'
            . '<div class="menu-section">'
            . '<button type="button" class="menu-row" id="menu-new">'
            . '<span class="menu-row-left">' . self::icon('plus') . '<span>New chat</span></span></button>'
            . '<button type="button" class="menu-row" id="menu-improve">'
            . '<span class="menu-row-left">' . self::icon('activity') . '<span>Improve</span></span>'
            . '<span class="menu-count" id="menu-todo-count" hidden></span></button>'
            . '</div>'
            . '<div class="menu-section">'
            . '<button type="button" class="menu-row" id="menu-settings">'
            . '<span class="menu-row-left">' . self::icon('settings') . '<span>Settings</span></span>'
            . '<span class="claude-line" id="claude-line" aria-live="polite">Checking the AI</span></button>'
            . '<button type="button" class="menu-row" id="menu-find">'
            . '<span class="menu-row-left">' . self::icon('search') . '<span>Find anything</span></span>'
            . '<span class="claude-line">Ctrl K</span></button>'
            . '<a class="menu-row dock-only" id="open-full" target="_blank" rel="noopener">'
            . '<span class="menu-row-left">' . self::icon('external') . '<span>Open the full page</span></span></a>'
            . '<a class="menu-row detail-only" id="export-conversation" hidden download>'
            . '<span class="menu-row-left">' . self::icon('download') . '<span>Download this conversation</span></span></a>'
            . '</div>'
            . '<div class="menu-section">'
            . '<form id="logout-form"><button class="menu-row" type="submit">'
            . '<span class="menu-row-left">' . self::icon('logout') . '<span>Sign out</span></span>'
            . '<span class="claude-line menu-email" id="account-user"></span></button></form>'
            . '<p class="menu-sub detail-only" id="site-kind"></p>'
            . '</div>'
            . '</div>'
            . '</header>';
    }

    /** Where the window on the website stands: four places, each drawn as it will be, and the two things a hand can do. */
    private static function windowMenu(): string
    {
        $places = '';

        foreach (['left' => 'Left', 'right' => 'Right', 'corner' => 'Corner', 'small' => 'Small'] as $place => $words) {
            $places .= '<button type="button" class="place" data-place="' . $place . '" aria-pressed="false">'
                . self::icon('place-' . $place) . '<span>' . $words . '</span></button>';
        }

        return '<div class="menu-popover" id="window-menu" role="group" aria-label="Where the window stands" hidden>'
            . '<div class="places">' . $places . '</div>'
            . '<p class="field-note">Or drag it by the top. Pull an edge to change its size.</p>'
            . '</div>';
    }

    private static function listView(): string
    {
        return '<nav class="view" id="rail" aria-label="Conversations and history" hidden>'
            . '<div class="view-inner">'
            . '<div class="seg-tabs" role="tablist" aria-label="Show">'
            . '<button type="button" role="tab" class="seg-tab" id="tab-requests" aria-selected="true" '
            . 'aria-controls="pane-requests">Chats</button>'
            . '<button type="button" role="tab" class="seg-tab" id="tab-history" aria-selected="false" '
            . 'aria-controls="pane-history">History</button>'
            . '</div>'
            . '<div id="pane-requests" class="pane" role="tabpanel" aria-labelledby="tab-requests">'
            . '<button type="button" class="btn-primary btn-full" id="list-new">' . self::icon('plus')
            . '<span>New conversation</span></button>'
            . '<label class="sr-only" for="conversation-search">Search conversations</label>'
            . '<input type="search" class="text-input" id="conversation-search" placeholder="Search conversations" '
            . 'autocomplete="off">'
            . '<label class="inline-check"><input type="checkbox" id="show-archived"> '
            . '<span>Show archived conversations</span></label>'
            . '<div id="conversations" class="conv-groups"></div>'
            . '<p class="empty" id="conversations-empty" hidden>No conversations yet.</p>'
            . '</div>'
            . '<div id="pane-history" class="pane" role="tabpanel" aria-labelledby="tab-history" hidden>'
            . '<label class="sr-only" for="history-search">Search history</label>'
            . '<input type="search" class="text-input" id="history-search" placeholder="Search: words, a file, #12, today" '
            . 'autocomplete="off">'
            . '<div class="filter-row" role="group" aria-label="Show">'
            . self::filterButton('all', 'All', true)
            . self::filterButton('proposed', 'Drafts')
            . self::filterButton('applied', 'Published')
            . self::filterButton('reverted', 'Undone')
            . self::filterButton('rejected', 'Discarded')
            . self::filterButton('here', 'This page')
            . '</div>'
            . '<div class="change-log-row detail-only">'
            . '<a class="quiet-btn change-log-link" id="change-log-link" download>Download every change (CSV)</a>'
            . '<a class="quiet-btn change-log-json" id="change-log-json" download '
            . 'title="The same list for a script: one object per change">Download as JSON</a>'
            . '<a class="quiet-btn report-link" id="report-link" target="_blank" rel="noopener" '
            . 'title="What changed in a month, as a page to print or send">Last month&rsquo;s report</a>'
            . '<button type="button" class="quiet-btn patch-open" id="patch-open" '
            . 'title="A .patch or .diff file from a developer or another tool, reviewed like any change">'
            . 'Bring a change (patch file)</button>'
            . '<input type="file" id="patch-file" accept=".patch,.diff,text/x-diff,text/x-patch,text/plain" hidden>'
            . '</div>'
            . '<div class="history-glance" id="history-glance" hidden></div>'
            . '<ul id="changes" class="history-list"></ul>'
            . '<p class="empty" id="changes-none" hidden>No changes match. Try another word or show All.</p>'
            . '<p class="empty" id="changes-empty" hidden>Nothing published yet. Published changes '
            . 'appear here with an Undo button.</p>'
            . '</div>'
            . '</div>'
            . '</nav>';
    }

    /**
     * Improve: what the AI finds when it looks at the website (improve.js), and under it the person's
     * own to do list and saved requests (tools.js), which go while a report is open.
     */
    private static function improveView(): string
    {
        return '<section class="view" id="improve-view" aria-labelledby="improve-title" hidden>'
            . '<div class="view-inner">'
            . '<h2 class="sr-only" id="improve-title">Improve</h2>'
            . '<div id="improve-body" class="site-body"></div>'
            . '<section class="own-jobs" id="own-jobs" aria-labelledby="own-jobs-title">'
            . '<h3 class="site-group" id="own-jobs-title">To do</h3>'
            . '<div id="todo-body" class="own-jobs-body"></div>'
            . '<h3 class="site-group" id="own-saved-title">Saved requests</h3>'
            . '<div id="own-saved" class="own-jobs-body own-saved" role="group" aria-labelledby="own-saved-title"></div>'
            . '</section>'
            . '</div>'
            . '</section>';
    }

    /**
     * Settings, More: keys for an AI app (Claude Code, Cursor) to work with the site over MCP.
     * Hidden until the list loads, and left hidden when the owner switched MCP off.
     */
    private static function mcpSection(): string
    {
        return '<div class="settings-part" id="mcp-section" hidden>'
                . '<h4 class="field-label" id="mcp-heading" tabindex="-1">Connect an AI app</h4>'
                . '<p class="field-note">Let an AI app on your computer, such as an AI code editor, read this site and suggest '
                . 'changes. What it suggests waits here for review, like any change. Nothing is published from the app.</p>'
                . '<ul class="mcp-keys" id="mcp-keys" aria-labelledby="mcp-heading" hidden></ul>'
                . '<label class="field-label" for="mcp-name">Name of the app or computer</label>'
                . '<input type="text" class="text-input" id="mcp-name" maxlength="60" autocomplete="off" '
                . 'placeholder="AI app on my laptop" aria-describedby="mcp-result">'
                . '<p class="field-label" id="mcp-can-label">What it can do</p>'
                . '<div class="seg-tabs cols-2" role="group" aria-labelledby="mcp-can-label" aria-describedby="mcp-can-help">'
                . '<button type="button" class="seg-tab" data-mcp-can="read" aria-pressed="true">Look only</button>'
                . '<button type="button" class="seg-tab" data-mcp-can="propose" aria-pressed="false">Look and suggest changes</button>'
                . '</div>'
                . '<p class="field-note" id="mcp-can-help">Look only: it reads the files and the changes. Suggest: what it '
                . 'writes becomes a change for you to review and publish.</p>'
                . '<div class="settings-save-row">'
                . '<button type="button" class="btn-secondary" id="mcp-make">Make a key</button>'
                . '<p class="field-note" id="mcp-result" role="status"></p>'
                . '</div>'
                . '<div class="mcp-new" id="mcp-new" hidden>'
                . '<label class="field-label" for="mcp-key">The key, shown once</label>'
                . '<div class="inline-form">'
                . '<input type="text" class="text-input" id="mcp-key" readonly spellcheck="false">'
                . '<button type="button" class="btn-secondary" id="mcp-copy-key">Copy</button>'
                . '</div>'
                . '<label class="field-label" for="mcp-command">For an AI app that runs in a terminal: the command that connects it</label>'
                . '<div class="inline-form">'
                . '<textarea class="text-input mcp-command" id="mcp-command" rows="3" readonly spellcheck="false"></textarea>'
                . '<button type="button" class="btn-secondary" id="mcp-copy-command">Copy</button>'
                . '</div>'
                . '<p class="field-note" id="mcp-other">Other apps: the address is <code id="mcp-endpoint"></code>, with the '
                . 'header Authorization: Bearer and the key. Keep the key like a password.</p>'
                . '</div>'
                . '</div>';
    }

    /**
     * Settings: the two choices people change most stay open at the top (how much to show, and
     * how it looks). Everything else is a named fold, closed until wanted, so the view opens as
     * a short list rather than a long page. Find anything (Ctrl K) opens the right fold.
     */
    private static function settingsView(string $addPerson): string
    {
        return '<section class="view" id="settings-view" aria-labelledby="settings-title" hidden>'
            . '<div class="view-inner">'
            . '<h2 class="sr-only" id="settings-title">Settings</h2>'
            . self::aiConnection()
            . '<div class="flat-section" id="how-you-work">'
            . '<h3 class="section-heading" id="view-label">How much to show</h3>'
            . '<div class="seg-tabs cols-2" role="group" aria-labelledby="view-label" aria-describedby="view-help">'
            . '<button type="button" class="seg-tab" data-view-choice="simple" aria-pressed="true">Simple</button>'
            . '<button type="button" class="seg-tab" data-view-choice="detailed" aria-pressed="false">Detailed</button>'
            . '</div>'
            . '<p class="field-note" id="view-help">Detailed adds file names, the code and developer tools. Kept in this browser.</p>'
            // Find anything knows the two parts under it by their own names, and by that of the fold they were in.
            . '<h3 class="section-heading" id="theme-label" data-find="how changes are shown and made keep the page beside webgentic, not under it show the tips again">Appearance</h3>'
            . '<div class="seg-tabs cols-3" role="group" aria-labelledby="theme-label">'
            . '<button type="button" class="seg-tab" data-theme-choice="system" aria-pressed="true">System</button>'
            . '<button type="button" class="seg-tab" data-theme-choice="light" aria-pressed="false">Light</button>'
            . '<button type="button" class="seg-tab" data-theme-choice="dark" aria-pressed="false">Dark</button>'
            . '</div>'
            . '<p class="field-label" id="text-size-label">Text size</p>'
            . '<div class="seg-tabs cols-2" role="group" aria-labelledby="text-size-label">'
            . '<button type="button" class="seg-tab" data-text-choice="normal" aria-pressed="true">Normal</button>'
            . '<button type="button" class="seg-tab" data-text-choice="large" aria-pressed="false">Larger</button>'
            . '</div>'
            . self::switchRow('side-by-side', 'Keep the page beside Webgentic, not under it', 'On a wide screen the page moves over when Webgentic stands at the left or the right.', 'dock-only')
            . '<div class="settings-save-row">'
            . '<button type="button" class="btn-secondary" id="tips-again">Show the tips again</button>'
            . '<p class="field-note" id="tips-again-result" role="status">Tips step aside once you have seen them a few times.</p>'
            . '</div>'
            . '</div>'
            . self::fold('agent-settings', 'The AI, publishing and limits', ''
                // Each person's own, so it stands above the line about the owner.
                . self::switchRow('straight-on', 'Make the changes straight away', 'A clear change always is. This does the same for one that needs new code. You still review before anything goes live.')
                . '<p class="field-note" id="settings-owner-note" hidden>Only the owner of this install can change these.</p>'
                . '<ul class="settings-summary" id="settings-summary" hidden></ul>'
                // First, so they are on screen when the fold opens. Everyone sees them.
                . '<div id="settings-house"></div>'
                . '<div class="owner-fields" id="owner-fields" data-owner>'
                . '<label class="field-label" for="setting-model">Model</label>'
                . '<select class="text-input" id="setting-model" aria-describedby="model-help"></select>'
                . '<p class="field-note" id="model-help">Sonnet answers faster. Opus takes longer and is better at '
                . 'harder template work. Used from your next request.</p>'
                . '<div id="settings-map"></div>'
                . '<label class="field-label" for="setting-notes">Notes for the AI <span class="optional">(optional)</span></label>'
                . '<textarea class="text-input notes-input" id="setting-notes" rows="5" '
                . 'aria-describedby="notes-help notes-count"></textarea>'
                . '<p class="field-note" id="notes-help">Sent with every request. For example: work in the child '
                . 'theme, use British spelling, never change the checkout.</p>'
                . '<p class="field-note" id="notes-count"></p>'
                . '</div>'
                . '<div class="owner-fields" id="owner-fields-more" data-owner>'
                . '<label class="field-label" for="setting-check-paths">Pages to check after publishing '
                . '<span class="optional">(optional)</span></label>'
                . '<textarea class="text-input paths-input" id="setting-check-paths" rows="3" spellcheck="false" '
                . 'placeholder="/&#10;/shop/" aria-describedby="check-paths-help"></textarea>'
                . '<p class="field-note" id="check-paths-help">One path per line, up to 5. After a publish or an undo, '
                . 'Webgentic loads these pages as well as the one you are on, and says if one shows an error.</p>'
                . '<button type="button" class="quiet-btn dock-only add-page-btn" id="add-this-page">Add the page you are on</button>'
                . self::switchRow('publish-paused', 'Pause publishing', 'Nobody can publish while this is on, for example during a sale. Changes wait for review, and Undo still works.')
                . '<label class="field-label" for="setting-pause-reason">Reason people see <span class="optional">(optional)</span></label>'
                . '<input type="text" class="text-input" id="setting-pause-reason" maxlength="200" autocomplete="off" '
                . 'aria-describedby="pause-reason-help">'
                . '<p class="field-note" id="pause-reason-help">For example: the winter sale is on until Monday.</p>'
                . '<label class="field-label" for="setting-daily-limit">Requests a day for each person</label>'
                . '<input type="text" class="text-input short-input" id="setting-daily-limit" inputmode="numeric" '
                . 'autocomplete="off" aria-describedby="daily-limit-help">'
                . '<p class="field-note" id="daily-limit-help">0 for no limit. Not for you, the owner. Each request uses '
                . 'your AI subscription.</p>'
                . '<label class="field-label" for="setting-default-view">View people start with</label>'
                . '<select class="text-input short-input" id="setting-default-view" aria-describedby="default-view-help">'
                . '<option value="simple">Simple</option><option value="detailed">Detailed</option></select>'
                . '<p class="field-note" id="default-view-help">Detailed shows file names and the code, for a team of developers. '
                . 'Each person can still switch for themselves.</p>'
                . '<p class="field-note settings-saved" id="settings-saved" role="status">Changes here save by themselves.</p>'
                . '</div>', '', '', '', 'how changes are shown and made make the changes straight away')
            . self::fold('fold-editor', 'Your editor', ''
                . '<label class="field-label" for="editor-template">Link that opens a file in your editor</label>'
                . '<input type="text" class="text-input" id="editor-template" spellcheck="false" autocapitalize="off" autocomplete="off" '
                . 'placeholder="vscode://file/home/me/site/{path}:{line}" aria-describedby="editor-help">'
                . '<p class="field-note" id="editor-help">Put your own copy of the site before {path}. A file in a review then has a link '
                . 'that opens it there. Kept in this browser.</p>'
                . '<p class="field-note" id="editor-result" role="status"></p>', 'detail-only')
            . self::fold('site-tools', 'Site tools', ''
                . '<p class="field-note">Publishing and Undo clear the cache by themselves. Use this if the site still '
                . 'shows something old.</p>'
                . '<div class="settings-save-row">'
                . '<button type="button" class="btn-secondary" id="clear-cache">Clear the site cache</button>'
                . '<p class="field-note" id="clear-cache-result" role="status"></p>'
                . '</div>'
                . '<div id="settings-watch"></div>'
                . '<div id="settings-notify"></div>'
                . '<label class="field-label" for="path-check-input">Can the AI use this file?</label>'
                . '<div class="inline-form">'
                . '<input type="text" class="text-input" id="path-check-input" autocomplete="off" spellcheck="false" '
                . 'placeholder="wp-content/themes/my-theme/style.css" aria-describedby="path-check-help path-check-result">'
                . '<button type="button" class="btn-secondary" id="path-check">Check</button>'
                . '</div>'
                . '<p class="field-note" id="path-check-help">A path inside the website folder. The same rules the AI works under.</p>'
                . '<p class="field-note" id="path-check-result" role="status"></p>'
                . '<label class="field-label" id="health-label">Health checks</label>'
                . '<div class="settings-save-row">'
                . '<button type="button" class="btn-secondary" id="health-run" aria-describedby="health-label">Run the checks</button>'
                . '<a class="btn-secondary" id="diagnostics-link" download>Download a support file</a>'
                . '</div>'
                . '<p class="field-note" id="diagnostics-help">The support file holds versions, counts and the check results. '
                . 'No requests, replies, site files, addresses, paths or keys.</p>'
                . '<ul class="health-list" id="health-list" aria-labelledby="health-label" hidden></ul>'
                . '<p class="field-note" id="health-result" role="status"></p>', '', ' data-owner hidden')
            . self::fold('usage-section', 'Usage and reports', ''
                // First: below People, whose list grows, it would open off the screen.
                . '<div id="settings-report"></div>'
                . '<div class="settings-part" id="people-section" data-owner hidden>'
                . '<h4 class="field-label">People</h4>'
                . '<p class="field-note">Everyone who can use Webgentic here: requests sent and changes published in the '
                . 'last 7 days.</p>'
                . '<div id="people-box" class="usage-box" role="status">Loading.</div>'
                . '</div>'
                . '<h4 class="field-label">Usage</h4>'
                . '<p class="field-note" id="usage-note">Tokens the AI used for requests sent from here. '
                . 'Your subscription sets the limits.</p>'
                . '<div id="usage-box" class="usage-box" role="status">Loading.</div>')
            . self::fold('sign-ins', 'Sign-ins and AI apps', ''
                . '<h4 class="field-label">Your sign-ins</h4>'
                . '<p class="field-note" id="sessions-note">Checking.</p>'
                . '<div class="settings-save-row">'
                . '<button type="button" class="btn-secondary" id="end-sessions" hidden>Sign out other browsers</button>'
                . '<p class="field-note" id="end-sessions-result" role="status"></p>'
                . '</div>'
                // Where a person looks for it. Above the AI apps, whose list of keys grows.
                . ($addPerson === '' ? '' : '<div class="settings-part" data-owner>' . $addPerson . '</div>')
                . self::mcpSection())
            . '</div>'
            . '</section>';
    }

    /**
     * How a person is added, for the owner. No web page creates an account, so this is the command
     * to run on the server and never a form. It stands under Sign-ins and AI apps. data-find holds
     * the other words Find anything answers with it. $instance is the name of this install, '' where
     * the server has the one. $config is its config file where the name does not lead to it (a demo,
     * an install made with --config): the command then names the file, as one word for a shell,
     * and $sudo says whether it needs sudo: a demo, which runs as the person, does not.
     */
    private static function addPerson(bool $cmsRoute, string $cmsLabel, string $instance, string $config = '', bool $sudo = true): string
    {
        $word = preg_match('#^[A-Za-z0-9_./:@%+=-]+$#D', $config) === 1 ? $config : "'" . str_replace("'", "'\\''", $config) . "'";
        $named = $config !== '' ? '--config ' . self::e($word) . ' '
            : ($instance === '' ? '' : '--instance ' . self::e($instance) . ' ');
        // The command is one line that scrolls in its own box, never broken, and Copy (app.js) takes the
        // whole of it as it is written here. $about is the line above it, which says who it is for.
        $command = static fn (string $option, string $about): string => '<div class="inline-form code-row"><code class="site-code site-code-line">'
            . ($sudo || $config === '' ? 'sudo ' : '') . 'php bin/wgl user:add ' . $named . $option . 'them@example.com</code>'
            . '<button type="button" class="btn-secondary" data-copy-code aria-describedby="' . $about . '">Copy</button></div>';
        $words = '<p class="field-note" id="people-add-may">This person can publish changes, code included. '
            . 'Give an account only to someone you would give the site\'s files.</p>'
            . '<p class="field-note" id="people-add-how">A new person is added on the server: no web page can add one. '
            . 'In the Webgentic Local folder there, run ';

        return '<div id="people-add">'
            . '<h4 class="field-label" data-find="new person user invite second account another colleague team member staff people">Add a person</h4>'
            . ($cmsRoute
                ? $words . 'one of these with their email address.</p>'
                    . '<p class="field-note" id="people-add-cms">For a ' . self::e($cmsLabel) . ' administrator of this site, who then signs in with '
                    . self::e($cmsLabel) . ':</p>' . $command('--cms ', 'people-add-cms')
                    . '<p class="field-note" id="people-add-else">For anyone else. It asks for a password for them:</p>' . $command('', 'people-add-else')
                : $words . 'this with their email address. It asks for a password for them:</p>' . $command('', 'people-add-how'))
            . '<p class="field-note" id="people-add-phone">With only a phone: the command is run once, on the server, by whoever looks after it, '
            . 'and Copy puts it on the clipboard to send to them.</p>'
            . '</div>';
    }

    /**
     * One named part of Settings, closed until its name is pressed. The name keeps the class
     * Find anything reads, so a search for it opens the fold. $find is other words it is known by.
     */
    private static function fold(string $id, string $name, string $body, string $class = '', string $attributes = '', string $headingId = '', string $find = ''): string
    {
        return '<details class="flat-section settings-fold' . ($class !== '' ? ' ' . self::e($class) : '') . '" id="' . self::e($id) . '"' . $attributes . '>'
            . '<summary class="settings-fold-head"><span class="section-heading"'
            . ($headingId !== '' ? ' id="' . self::e($headingId) . '" tabindex="-1"' : '')
            . ($find !== '' ? ' data-find="' . self::e($find) . '"' : '') . '>' . self::e($name) . '</span></summary>'
            . '<div class="settings-fold-body">' . $body . '</div>'
            . '</details>';
    }

    private static function filterButton(string $state, string $label, bool $pressed = false): string
    {
        return '<button type="button" class="filter-chip" data-history-filter="' . self::e($state) . '" '
            . 'aria-pressed="' . ($pressed ? 'true' : 'false') . '">' . self::e($label) . '</button>';
    }

    /** A setting as one row: the words and the switch are one label, so the whole row is the target. */
    private static function switchRow(string $id, string $label, string $sub, string $class = ''): string
    {
        return '<label class="switch-row' . ($class !== '' ? ' ' . self::e($class) : '') . '" for="' . self::e($id) . '">'
            . '<span class="switch-text"><span>' . self::e($label) . '</span>'
            . '<span class="switch-sub">' . self::e($sub) . '</span></span>'
            . '<input type="checkbox" class="toggle" id="' . self::e($id) . '" checked>'
            . '</label>';
    }

    /**
     * Every keyboard shortcut, once. Nothing here is drawn: tools.js copies it into the list that the
     * link at the foot of Find anything opens, and the key ? (it was a part of Settings).
     */
    private static function shortcuts(): string
    {
        return '<template id="shortcuts-list">'
            . '<h3 class="shortcut-group">Anywhere</h3>'
            . '<dl class="shortcut-list">'
            . '<div><dt><kbd>Ctrl</kbd> + <kbd>K</kbd></dt><dd>Find anything: an action, a change, a chat, a setting (<kbd>Cmd</kbd> on a Mac)</dd></div>'
            . '<div><dt><kbd>?</kbd></dt><dd>Show this list</dd></div>'
            . '<div><dt><kbd>Alt</kbd> + <kbd>W</kbd></dt><dd>Open or close Webgentic on your site</dd></div>'
            . '<div><dt><kbd>/</kbd></dt><dd>Go to the message box, or to the search box of an open list</dd></div>'
            . '<div><dt><kbd>H</kbd></dt><dd>Open History</dd></div>'
            . '<div><dt><kbd>N</kbd></dt><dd>Start a new request</dd></div>'
            . '<div><dt><kbd>W</kbd></dt><dd>Review the first change waiting</dd></div>'
            . '<div><dt><kbd>S</kbd></dt><dd>Your saved requests</dd></div>'
            . '<div class="dock-only"><dt><kbd>P</kbd> <kbd>E</kbd></dt><dd>Point at the page; edit words on the page</dd></div>'
            . '<div><dt><kbd>Esc</kbd></dt><dd>Clear a search; back, or close Webgentic</dd></div>'
            . '</dl>'
            . '<h3 class="shortcut-group">In a review</h3>'
            . '<dl class="shortcut-list">'
            . '<div><dt><kbd>J</kbd> <kbd>K</kbd></dt><dd>The next or the previous changed spot</dd></div>'
            . '<div><dt><kbd>]</kbd> <kbd>[</kbd></dt><dd>The next or the previous waiting change</dd></div>'
            . '<div><dt><kbd>R</kbd></dt><dd>Rename the change</dd></div>'
            . '<div><dt><kbd>C</kbd></dt><dd>Copy: a summary, a link, the words and more</dd></div>'
            . '</dl>'
            . '<h3 class="shortcut-group">In History</h3>'
            . '<dl class="shortcut-list">'
            . '<div><dt><kbd>↑</kbd> <kbd>↓</kbd></dt><dd>The row above or below. <kbd>Home</kbd> and <kbd>End</kbd>: the first and the last</dd></div>'
            . '<div><dt><kbd>Enter</kbd></dt><dd>In the search box: open the first match</dd></div>'
            . '</dl>'
            . '<h3 class="shortcut-group">In the message box</h3>'
            . '<dl class="shortcut-list">'
            . '<div><dt><kbd>Enter</kbd></dt><dd>Send; <kbd>Shift</kbd> + <kbd>Enter</kbd> for a new line</dd></div>'
            . '<div><dt><kbd>↑</kbd></dt><dd>When it is empty: your last request; again for the ones before, <kbd>↓</kbd> to come back</dd></div>'
            . '</dl></template>';
    }

    /**
     * The AI connection: the first part of Settings, open and in no fold, so that connecting the AI
     * and signing out of it take as many presses as when it was a row of the Menu. app.js fills it.
     */
    private static function aiConnection(): string
    {
        return '<div class="flat-section" id="claude" aria-live="polite">'
            . '<h3 class="section-heading" id="claude-title">AI connection</h3>'
            . '<p class="status-row" id="claude-state"></p>'
            . '<p class="card-desc" id="claude-status">Checking the AI sign-in.</p>'
            . '<div id="claude-actions" class="claude-actions"></div>'
            . '</div>';
    }

    /** @param string $images The service that makes images here, or '' when none is connected. */
    private static function composer(string $images): string
    {
        return '<form id="ask-form" class="composer-dock">'
            . '<div class="claude-notice" id="claude-notice" role="status" hidden></div>'
            . '<p class="requests-left" id="requests-left" role="status" hidden></p>'
            . '<p class="edits-note dock-only" id="edits-note" role="status" hidden></p>'
            . '<div class="composer-box" id="composer-box">'
            . '<div class="composer-chips" id="composer-chips" hidden>'
            . '<div id="pointed-slot"></div>'
            . '<ul class="attach-list" id="chips" aria-label="Attached files"></ul>'
            . '</div>'
            . '<p class="upload-note" id="composer-note" role="status" hidden></p>'
            . '<div class="menu-popover saved-menu" id="saved-menu" hidden>'
            . '<p class="saved-head">Saved requests</p>'
            . '<ul class="saved-list" id="saved-list"></ul>'
            . '<p class="field-note" id="saved-empty">None yet. Type a request you send often, then save it here.</p>'
            . '<button type="button" class="menu-row" id="saved-add">'
            . '<span class="menu-row-left">' . self::icon('plus') . '<span>Save what is in the box</span></span></button>'
            . '<p class="field-note" id="saved-result" role="status"></p>'
            . '<button type="button" class="menu-row" id="todo-keep">'
            . '<span class="menu-row-left">' . self::icon('check') . '<span>Keep it on the to do list</span></span></button>'
            . '</div>'
            . ($images === '' ? '' : self::imageMenu($images))
            . '<label class="sr-only" for="prompt">Message</label>'
            . '<textarea id="prompt" class="composer-input" name="prompt" rows="1" '
            . 'placeholder="Describe a change to your site"></textarea>'
            . '<div class="composer-bar">'
            . '<div class="composer-tools">'
            . '<input type="file" id="file-input" multiple hidden '
            . 'accept="image/png,image/jpeg,image/gif,image/webp,.pdf,.docx,.txt,.csv,.md,.json,.xml,.html,.css,.js,.eml,.zip">'
            . self::toolButton('attach-button', 'paperclip', 'Attach', 'Attach files')
            . self::toolButton('point-button', 'target', 'Point', 'Point at the page', ' aria-pressed="false"', 'dock-only')
            . self::toolButton('edit-button', 'pencil', 'Edit', 'Edit words and pictures on the page yourself', ' aria-pressed="false"', 'dock-only')
            . ($images === '' ? '' : self::toolButton('image-button', 'image', 'Image', 'Make an image from words', ' aria-controls="image-menu" aria-expanded="false"'))
            // Shown by app.js where the browser has speech recognition; dictate.js does the rest.
            . self::toolButton('dictate-button', 'mic', 'Dictate', 'Dictate your request', ' aria-pressed="false" hidden')
            // Shown once the person has saved a request; Improve saves the first.
            . self::toolButton('saved-button', 'bookmark', 'Saved', 'Saved requests', ' aria-controls="saved-menu" aria-expanded="false" hidden')
            . '</div>'
            . '<button type="submit" class="round-action" id="send-button" aria-label="Send" title="Send">'
            . '<span class="round-action-inner">' . self::icon('send') . '</span></button>'
            . '<button type="button" class="round-action mode-stop" id="stop-button" aria-label="Stop" title="Stop" hidden>'
            . '<span class="round-action-inner">' . self::icon('stop') . '</span></button>'
            . '</div>'
            . '</div>'
            . '</form>';
    }

    /** The words for an image, and its shape. The words are the whole of what leaves the server, so it says so. */
    private static function imageMenu(string $service): string
    {
        $shapes = '';

        foreach (['wide' => 'Wide', 'square' => 'Square', 'tall' => 'Tall'] as $value => $word) {
            $shapes .= '<label class="image-shape"><input type="radio" name="image-shape" value="' . $value . '"'
                . ($value === 'wide' ? ' checked' : '') . '><span>' . $word . '</span></label>';
        }

        return '<div class="menu-popover saved-menu image-menu" id="image-menu" role="group" aria-labelledby="image-title" hidden>'
            . '<p class="saved-head" id="image-title">Make an image</p>'
            . '<label class="sr-only" for="image-words">What should be in the image?</label>'
            . '<textarea id="image-words" class="image-words" rows="3" maxlength="' . \Webgentic\Local\Picture\Maker::MAX_WORDS . '" '
            . 'placeholder="A small harbour at sunrise, seen from a window"></textarea>'
            . '<fieldset class="image-shapes"><legend class="sr-only">Shape</legend>' . $shapes . '</fieldset>'
            . '<button type="button" class="btn-primary" id="image-make">Make the image</button>'
            . '<p class="field-note">Only these words go to ' . self::e($service) . '. Each image is charged to the owner&rsquo;s account there.</p>'
            . '<p class="field-note bad" id="image-result" role="status"></p>'
            . '</div>';
    }

    /**
     * The drawer's close button. Shown only when the page is inside the drawer on the website's
     * own pages (app.js marks the page), where it asks the drawer to close.
     */
    private static function closeButton(string $id): string
    {
        return self::iconButton($id, 'close', 'Close Webgentic', '', 'dock-only');
    }

    /** An icon-only button: its name is the aria-label, and the same words show as a tooltip. */
    /**
     * A composer tool: its icon and a short word beside it, so nobody has to guess what the
     * icon does. The full words are the button's accessible name and tooltip.
     */
    private static function toolButton(string $id, string $icon, string $word, string $label, string $attributes = '', string $class = ''): string
    {
        return '<button type="button" class="icon-btn tool-btn' . ($class !== '' ? ' ' . self::e($class) : '') . '" '
            . 'id="' . self::e($id) . '" aria-label="' . self::e($label) . '" title="' . self::e($label) . '"' . $attributes . '>'
            . self::icon($icon) . '<span class="tool-word" aria-hidden="true">' . self::e($word) . '</span></button>';
    }

    private static function iconButton(string $id, string $icon, string $label, string $attributes = '', string $class = ''): string
    {
        return '<button type="button" class="icon-btn' . ($class !== '' ? ' ' . self::e($class) : '') . '" '
            . 'id="' . self::e($id) . '" aria-label="' . self::e($label) . '" title="' . self::e($label) . '"' . $attributes . '>'
            . self::icon($icon) . '</button>';
    }

    /**
     * A line icon, drawn inline so nothing is fetched. app.js has the same shapes (ICONS) for
     * the parts it builds.
     */
    private static function icon(string $name, string $class = ''): string
    {
        return '<svg class="ico' . ($class !== '' ? ' ' . self::e($class) : '') . '" viewBox="0 0 24 24" '
            . 'aria-hidden="true" focusable="false">' . (self::ICONS[$name] ?? '') . '</svg>';
    }

    /** The colours of the W, once on a page: every drawing of it names them by this id. */
    private const MARK = '<path fill="url(#wgl-w)" stroke="none" d="M94.2 132.9h46.3v19.3L98 174.2l-2.6-30.4zM225.4 132.9l5.9 90.1 37.4-90.1h44.4l-66.3 144.3h-47l-6.5-86.3-37.3 85.6-47.1-.5-7.8-87.7 40.8-28.3 2.5 64.4 40.4-91.5z"/>';
    private const MARK_COLOURS = '<linearGradient id="wgl-w" x1="0" y1=".1" x2="1" y2=".75"><stop offset="0" stop-color="#D9C7CF"/><stop offset=".16" stop-color="#A9CCE6"/><stop offset=".32" stop-color="#D3E6E8"/><stop offset=".48" stop-color="#B9EBDD"/><stop offset=".6" stop-color="#6FCBDD"/><stop offset=".74" stop-color="#8377DA"/><stop offset=".86" stop-color="#E19ABB"/><stop offset="1" stop-color="#F5CDA0"/></linearGradient>';

    /** The W in the middle of its dark tile, as on the button that opens the drawer (dock.js) and in the site's favicon. */
    private static function mark(): string
    {
        return '<span class="w-tile" aria-hidden="true"><svg viewBox="21.15 22.55 365 365" focusable="false"><defs>' . self::MARK_COLOURS
            . '</defs>' . self::MARK . '</svg></span>';
    }

    private const ICONS = [
        'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
        'back' => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'sidebar' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/>',
        // The browser's window, with Webgentic where it would stand.
        'window' => '<rect x="3" y="4" width="18" height="16" rx="2.5"/><rect x="12.5" y="10.5" width="5.5" height="6.5" rx="1" fill="currentColor" stroke="none"/>',
        'place-left' => '<rect x="2" y="4" width="20" height="16" rx="2.5"/><rect x="4.5" y="6.5" width="6" height="11" rx="1" fill="currentColor" stroke="none"/>',
        'place-right' => '<rect x="2" y="4" width="20" height="16" rx="2.5"/><rect x="13.5" y="6.5" width="6" height="11" rx="1" fill="currentColor" stroke="none"/>',
        'place-corner' => '<rect x="2" y="4" width="20" height="16" rx="2.5"/><rect x="13.5" y="9" width="6" height="8.5" rx="1" fill="currentColor" stroke="none"/>',
        'place-small' => '<rect x="2" y="4" width="20" height="16" rx="2.5"/><rect x="15" y="13" width="4.5" height="4.5" rx="1" fill="currentColor" stroke="none"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'check' => '<path d="M5 12l5 5 9-10"/>',
        'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M5 20a7 7 0 0 1 14 0"/>',
        'close' => '<path d="M18 6L6 18M6 6l12 12"/>',
        'plug' => '<path d="M9 2v5M15 2v5"/><path d="M6 7h12v4a6 6 0 0 1-12 0z"/><path d="M12 17v5"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 '
            . '2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 '
            . '19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0'
            . '-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06'
            . '.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 '
            . '0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 1 1 0 '
            . '4h-.09c-.66 0-1.25.4-1.51 1z"/>',
        'external' => '<path d="M14 3h7v7"/><path d="M10 14L21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/>',
        'paperclip' => '<path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19'
            . 'a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
        'target' => '<circle cx="12" cy="12" r="7"/><path d="M12 2v4M12 18v4M2 12h4M18 12h4"/>',
        'send' => '<path d="M12 19V5"/><path d="M5 12l7-7 7 7"/>',
        'stop' => '<rect x="7" y="7" width="10" height="10" rx="2" fill="currentColor" stroke="none"/>',
        'bookmark' => '<path d="M6 3h12v18l-6-4-6 4z"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="M21 16l-5-5-9 9"/>',
        'mic' => '<rect x="9" y="2.5" width="6" height="11.5" rx="3"/><path d="M5 11a7 7 0 0 0 14 0"/><path d="M12 18v3.5"/>',
        'pencil' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'download' => '<path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M5 21h14"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'refresh' => '<path d="M20 11a8 8 0 1 0-2.3 5.7"/><path d="M20 4v7h-7"/>',
        'dots' => '<circle cx="5" cy="12" r="1.4" fill="currentColor"/><circle cx="12" cy="12" r="1.4" fill="currentColor"/><circle cx="19" cy="12" r="1.4" fill="currentColor"/>',
    ];

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
