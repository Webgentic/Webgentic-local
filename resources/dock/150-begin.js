    /* In this part: Starting up, and the last lines. */
    /* --------------------------------------------------------------------- start -- */

    function start() {
        // Beside the body, not in it: a filter or a transform on the body would carry the window off with the page.
        document.documentElement.appendChild(host);

        if (mirror) {
            // The copy: no button and no drawer, only the preview the page beside it shows.
            launch.hidden = true;
            panel.hidden = true;
            var shown = readPreview();

            if (shown) {
                applyPreview(shown, false);
            }

            return;
        }

        if (framed) {
            // Nothing is drawn until the interface answers: the frame may be somebody else's, and
            // the hello is delivered to the interface's origin alone.
            host.remove();
            window.parent.postMessage({ webgentic: 1, type: 'frame-hello' }, ORIGIN);

            return;
        }

        panel.inert = true;
        draw();
        showBadge();
        restoreEdits();

        if (read('session', KEY_OPEN) === '1') {
            setOpen(true);
        }

        if (read('session', KEY_TURN) === '1') {
            followOn();
        }

        restorePreview();
    }

    // The full page answered: the tools on the page come, and no button or drawer with them.
    function welcome() {
        welcomed = true;
        launch.hidden = true;
        panel.style.display = 'none';
        saying.remove();
        document.documentElement.appendChild(host);
        restoreEdits();
        restorePreview();
        greet();
    }

    // A preview carries on from page to page until the person ends it or it expires.
    function restorePreview() {
        var state = readPreview();

        if (state) {
            applyPreview(state, false);
        } else if (read('session', KEY_PREVIEW) !== null || document.cookie.indexOf(COOKIE + '=') !== -1) {
            write('session', KEY_PREVIEW, null);
            clearCookie();
        }
    }

    if (document.body) {
        start();
    } else {
        document.addEventListener('DOMContentLoaded', start);
    }
}());
