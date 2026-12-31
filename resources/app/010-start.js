/* In this part: The start: the file's own account of itself, the state every part shares, and how this page
   talks to the drawer on the website. */
/*
 * The whole front end: plain JavaScript in one file, with no build step and no dependency.
 *
 * It only talks to its own origin, so the CSP can be `default-src 'self'` with no inline
 * script. Every write carries the CSRF token from /api/me in a header. See src/Http/Csrf.php
 * for why SameSite alone is not enough.
 *
 * Nothing here builds HTML from a string. Every file name, diff line and word from the agent
 * reaches the page as text, through el() and setText().
 */

(function () {
    'use strict';

    var base = document.body.getAttribute('data-base') || '';
    var csrf = '';
    var signedIn = null;
    var conversationId = null;
    var turnPoll = null;
    // Counts the followers of turns: only the newest one asks and acts.
    var follower = 0;
    var isOwner = false;
    var claudeReady = false;
    // Requests can be sent because the demo plays recorded answers, with nobody signed in.
    var playsRecordings = false;
    // On a reply and a draft that `wgl demo --recorded` played back.
    var RECORDED_ANSWER = 'Recorded answer';
    var reviewWaiting = false;
    // The footer of the plan card a draft was made from, by the draft, so its line can say what
    // happened next. A newer version of the draft keeps the card.
    var draftFooters = {};
    // The same for the steps of a list, by the step: several of their drafts wait at once.
    var stepFooters = {};

    /* ------------------------------------------------------------------ drawer -- */

    // Inside the drawer on the website's own pages (public/assets/dock.js) this page runs in a
    // frame. The drawer tells it which page is open and what the person pointed at; it asks
    // the drawer to close, to let the person point, and to reload the page after a publish.
    var inDock = window.self !== window.top;
    // Who may talk to this frame: the website's own origins, from the config (frame-ancestors).
    var siteOrigins = (document.body.getAttribute('data-site-origins') || '').split(' ')
        .filter(Boolean).concat([window.location.origin]);
    var siteUrl = document.body.getAttribute('data-site-url') || '';
    var pageContext = null;
    var pointedAt = null;
    var waitingForPoint = false;
    // The context sent with a request, kept so the editing step gets the same hint.
    var requestContext = null;

    if (inDock) {
        document.documentElement.classList.add('in-dock');
    }

    // Two things the drawer gave at once, now apart. `inDock`: this page is in the drawer (how it
    // looks, and that it is loaded again when the website is). `beside()`: there is a page of the
    // website to talk to, either under the drawer or in the frame beside the full page.
    var liveSite = inDock ? null : document.getElementById('live-site');
    var liveFrame = liveSite ? document.getElementById('live-frame') : null;
    // The origin the framed page said hello from; '' while no page there answers.
    var livePeer = '';

    function beside() {
        return inDock || livePeer !== '';
    }

    // Appearance: the system's, unless Settings chose Light or Dark (kept in this browser).
    function storedTheme() {
        try {
            return window.localStorage.getItem('wgl-theme') || 'system';
        } catch (e) {
            return 'system';
        }
    }

    function applyTheme(choice) {
        if (choice === 'light' || choice === 'dark') {
            document.documentElement.setAttribute('data-theme', choice);
        } else {
            document.documentElement.removeAttribute('data-theme');
        }
    }

    applyTheme(storedTheme());

    function toPage(type, data) {
        if (liveFrame) {
            // What can only be seen on the website brings the website to the front on a small screen.
            if (type === 'pick' || type === 'edit' || type === 'open-page' || type === 'audit-mark' || type === 'spot-show'
                || (type === 'preview' && data && data.away === true)) {
                showSite(true);
            }
        }

        if (!beside()) {
            if (liveFrame && (type === 'pick' || type === 'edit' || type === 'audit-page' || type === 'audit-site')) {
                composerNote('Your website is not showing here yet, so this cannot be done.');
            }

            return;
        }

        var message = { webgentic: 1, type: type };

        // Data goes with a preview (what to show on the page and, where the site renders a copy,
        // the token for it) and with the work in progress (the place on the page: words the live
        // page already shows, a selector from the site's own files, and a label of ours). Nothing
        // else the interface knows is sent: not the request, not the reply, not new words.
        if (data) {
            Object.keys(data).forEach(function (key) {
                message[key] = data[key];
            });
        }

        // The full page knows which origin answered, and speaks to that one alone.
        if (!inDock) {
            liveFrame.contentWindow.postMessage(message, livePeer);

            return;
        }

        // Sent to each origin allowed to frame this page; the browser delivers it only to the
        // one that does.
        siteOrigins.forEach(function (origin) {
            try {
                window.parent.postMessage(message, origin);
            } catch (e) { /* an origin string the browser will not accept */ }
        });
    }

    var onPageMessage = null;
    // Page messages the other scripts listen for: a list for each type, called in the order they
    // came.
    var pageListeners = Object.create(null);
    var PAGE_LISTENABLE = ['part-code-result', 'spot-result', 'report-closed', 'large-closed'];
    // What the other scripts may send to the page; dock.js drops one it does not know.
    var PAGE_SENDABLE = ['open-page', 'edit', 'look-try', 'look-end', 'point-show', 'part-try', 'part-code', 'spot-show',
        'report-wide', 'report-narrow', 'large'];
    // The other scripts' hooks ({ onChanges, onPage, onSettings, onAi, onReview, onTurnEvent, onPublished }), and the settings as last read, for them to use.
    var siteHooks = [];
    var lastSettings = null;

    window.addEventListener('message', function (event) {
        // The one window that may speak: the page round the drawer, or the frame beside the full
        // page. Each message is checked for its window and for its origin.
        var from = inDock ? window.parent : (liveFrame && liveFrame.contentWindow);

        if (!from || event.source !== from || siteOrigins.indexOf(event.origin) === -1) {
            return;
        }

        var data = event.data;

        if (!data || data.webgentic !== 1 || typeof data.type !== 'string') {
            return;
        }

        if (!inDock && data.type === 'frame-hello') {
            liveConnect(event.origin);

            return;
        }

        if (!inDock && event.origin !== livePeer) {
            return;
        }

        if (!inDock && data.type === 'frame-chat') {
            showSite(false);

            return;
        }

        if (onPageMessage) {
            onPageMessage(data);
        }

        if (liveFrame) {
            // The page answered about something picked or typed there: back to the chat for it.
            if (data.type === 'picked' || data.type === 'picture-chosen' || data.type === 'picture-library'
                || data.type === 'page-edits' || data.type === 'pick-cancelled') {
                showSite(false);
            }

            liveShown();
        }
    });

