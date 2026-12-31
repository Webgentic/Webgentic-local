/* In this part: The start: the file's own account of itself, who sees the button, and what is kept between pages. */
/*
 * Webgentic Local, the drawer on the website's own pages.
 *
 * This small file is the only thing Webgentic adds to the website. It draws "Edit with AI"
 * and, when it is pressed, a window holding the interface in a frame (called the drawer in this
 * code). The window can be moved, sized and put at a side; it opens at the bottom right.
 * Everything that matters (sign-in, the conversation, the diff, Approve) runs inside that frame,
 * which is served from the interface's own address. On its own hostname, the frame is another
 * origin, so nothing on the website, including a script injected into it, can read it or press
 * its buttons. The interface lets only the website's own address frame it (frame-ancestors).
 *
 * Who sees it:
 *   - The WordPress plugin adds this file with data-show="always" for administrators only.
 *   - Anywhere else (a theme template, a footer include) the button is drawn only in a browser
 *     that turned it on, by opening any page of the site with #webgentic at the end of the
 *     address. #webgentic-off turns it off again. Visitors never see it.
 *
 * What it does on the page, at the frame's request: tells the frame which page is open (address
 * and title), lets the person click an element to point at it, and reloads the page after a
 * change is published so it shows. What it reads of the page goes to that frame alone, such as
 * the element pointed at, never the whole page.
 *
 * Preview (0.3): before approval the frame can ask for a waiting change to be shown here. This
 * file swaps changed stylesheets in, replaces changed wording, and, where the site can render a
 * private copy of the theme (WordPress), keeps the copy's token in the wgl_preview cookie and
 * reloads. A bar says the page is a preview that only this person sees, with a way back.
 *
 * Side by side (0.3): on wide screens a window put at the left or the right pushes the page over
 * instead of covering it, unless the person turned that off.
 *
 * On the full page: the interface can show the website in a frame beside the chat. In such a
 * frame this file draws no button and no drawer. It says hello to the interface's origin alone,
 * and only if the parent window answers from that origin does it take that window as the one
 * it talks to. The referrer is never taken as proof.
 *
 * Messages are accepted only from the frame it created (or, in that case, the parent that
 * answered), and only from the interface's origin.
 */
(function () {
    'use strict';

    // Inside a frame there is never a button or a drawer. Two frames are answered. The phone and
    // tablet copy of this same page that the drawer opens: a frame named webgentic-device whose
    // parent is this page's own origin running this script, which shows the preview and nothing
    // else. And the full page of the interface (`framed`), once it has answered the handshake.
    var mirror = false;
    var framed = false;
    var welcomed = false;

    if (window.top !== window.self) {
        try {
            mirror = window.name === 'webgentic-device' && window.parent.__webgenticDock === true
                && window.parent.location.origin === window.location.origin;
        } catch (e) {
            mirror = false;
        }

        framed = !mirror;
    }

    if (window.__webgenticDock) {
        return;
    }

    window.__webgenticDock = true;

    var script = document.currentScript;

    if (!script) {
        return;
    }

    // data-base wins over the script's own address: a page optimiser may serve a copy of this
    // file from a CDN, and the interface is not there.
    var base = (script.getAttribute('data-base') || script.src.replace(/\/assets\/dock\.js(\?.*)?$/, '')).replace(/\/+$/, '');
    var baseUrl;

    try {
        baseUrl = new URL(base, window.location.href);
    } catch (e) {
        return;
    }

    if (baseUrl.protocol !== 'https:' && baseUrl.protocol !== 'http:') {
        return;
    }

    var ORIGIN = baseUrl.origin;
    var KEY_ON = 'webgentic-dock';
    var KEY_OPEN = 'webgentic-dock-open';
    // '0' when the page is to stay under a window that stands at a side. Any other answer moves it over.
    var KEY_SIDE = 'webgentic-dock-beside';
    // The window's height as it was last, so that the next page opens it at that height.
    var KEY_TALL = 'webgentic-dock-tall';
    var KEY_PREVIEW = 'webgentic-preview';
    var KEY_PREVIEW_ASK = 'webgentic-preview-ask';
    // The launcher's note: how many changes wait, and whether a reply came in while the drawer
    // was closed. Numbers only, for every page.
    var KEY_BADGE = 'webgentic-badge';
    // A request runs in this tab: kept from page to page, never a word of it.
    var KEY_TURN = 'webgentic-turn';
    var COOKIE = 'wgl_preview';
    // Below this width the drawer covers the page: pushing it aside would leave too little.
    var SIDE_MIN_WIDTH = 1180;
    var always = script.getAttribute('data-show') === 'always';
    var label = (script.getAttribute('data-label') || '').slice(0, 40);

    function store(kind) {
        try {
            return kind === 'session' ? window.sessionStorage : window.localStorage;
        } catch (e) {
            return null;
        }
    }

    function read(kind, key) {
        var s = store(kind);

        try {
            return s ? s.getItem(key) : null;
        } catch (e) {
            return null;
        }
    }

    function write(kind, key, value) {
        // Whether the drawer is open is the tab's own answer: the page in the frame shares the
        // tab's store and leaves it alone.
        if (framed && key === KEY_OPEN) {
            return;
        }

        var s = store(kind);

        try {
            if (s && value === null) {
                s.removeItem(key);
            } else if (s) {
                s.setItem(key, value);
            }
        } catch (e) { /* private mode: the drawer still works for this page */ }
    }

    function dropHash() {
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
        }
    }

    var asked = /^#webgentic-preview-(\d{1,10})$/.exec(window.location.hash);

    if (framed) {
        asked = null;
    } else if (window.location.hash === '#webgentic') {
        write('local', KEY_ON, '1');
        write('session', KEY_OPEN, '1');
        dropHash();
    } else if (asked) {
        // From "Preview on the site" on the full page: open the drawer on that change's preview.
        write('local', KEY_ON, '1');
        write('session', KEY_OPEN, '1');
        write('session', KEY_PREVIEW_ASK, asked[1]);
        dropHash();
    } else if (window.location.hash === '#webgentic-off') {
        write('local', KEY_ON, null);
        write('session', KEY_OPEN, null);
        dropHash();
    }

    if (!always && !mirror && !framed && read('local', KEY_ON) !== '1') {
        return;
    }

