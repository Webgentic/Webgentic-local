    /* In this part: The website shown beside the chat on the full page. */
    /* ----------------------------------------------------- the website beside -- */

    // The full page: the website in a frame beside the chat. dock.js in that page draws no drawer
    // of its own and talks to this one instead. The start screen's way to the site is for when the
    // site cannot be shown here.
    var liveIsBlocked = false;
    // The website's origin as the frame is given it, and whether a page has ever answered.
    var liveOrigin = '';
    var liveEver = false;
    var liveHellos = 0;
    var liveHellosSeen = 0;
    var liveTimer = 0;
    var liveNow = '';

    function renderOnSite() {
        var onSite = document.getElementById('welcome-site');

        if (onSite) {
            onSite.hidden = inDock || !liveFrame || !liveIsBlocked;
        }
    }

    // A button that opens another page says so until the drawer is loaded again. Beside the full
    // page nothing here is loaded again, so it keeps its words.
    function opening(control) {
        if (inDock) {
            relabel(control, 'Opening…');
        }
    }

    function byId(id) {
        return document.getElementById(id);
    }

    function showSite(on) {
        var shell = byId('shell');
        var toggle = byId('see-site');

        if (!liveFrame || !shell) {
            return;
        }

        shell.classList.toggle('show-site', on);
        toggle.textContent = on ? 'Back to the chat' : 'See the site';
        toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
    }

    // A path on the website, or '': it starts with one slash, holds no control character and
    // stays on the website's own origin.
    function sitePath(value) {
        if (typeof value !== 'string' || value.charAt(0) !== '/' || value.charAt(1) === '/' || value.charAt(1) === '\\'
            || /[\u0000-\u001f\u007f]/.test(value) || value.length > 2000) {
            return '';
        }

        try {
            var there = new URL(value, liveOrigin);

            // Never the interface inside itself, where the two share a hostname.
            if (base && there.origin === window.location.origin && (there.pathname + '/').indexOf(base + '/') === 0) {
                return '';
            }

            return there.origin === liveOrigin ? there.pathname + there.search : '';
        } catch (e) {
            return '';
        }
    }

    function liveLinks(path) {
        byId('live-path').textContent = path;
        byId('live-path').title = liveOrigin + path;
        byId('back-to-site').href = liveOrigin + path;
        byId('live-open').href = liveOrigin + path;
        byId('live-newtab').href = liveOrigin + path;
    }

    // The page in the frame said where it is: shown, linked, and remembered over a reload.
    function livePage(url) {
        var path = sitePath(String(url).replace(/^[a-z]+:\/\/[^\/]*/i, '').split('#')[0]);

        if (path === '') {
            return;
        }

        var moved = path !== liveNow;
        liveNow = path;
        liveLinks(path);
        remember('live-page', path);
        giveHeldEdits(path);

        // The drawer is loaded again on every page, so its lists are drawn for the page they are
        // on. Here they are drawn again.
        if (moved) {
            // What was pointed at is on the page that was left.
            if (pointedAt) {
                pointedAt = null;
                chosenPicture = null;
                renderContext();
            }

            renderChanges();
            renderConversations();
        }
    }

    // The page the edits came from is shown again: now it hears what became of them.
    function giveHeldEdits(path) {
        var held = heldEdits();
        var data = Object.prototype.hasOwnProperty.call(held, path) ? held[path] : null;

        if (data) {
            delete held[path];
            remember('edits-held', Object.keys(held).length ? JSON.stringify(held) : null);
            toPage('page-edits-result', data);
        }
    }

    function liveState(blocked) {
        liveIsBlocked = blocked;
        liveSite.classList.toggle('blocked', blocked);
        byId('live-blocked').hidden = !blocked;
        renderOnSite();
    }

    function liveConnect(origin) {
        window.clearTimeout(liveTimer);
        liveHellos += 1;
        liveEver = true;
        livePeer = origin;
        // A new page holds no edit and no pick of the one before.
        setEditing(false);
        setPointing(false);
        liveFrame.contentWindow.postMessage({ webgentic: 1, type: 'frame-welcome' }, origin);
        document.documentElement.classList.add('with-page');
        byId('live-note').hidden = true;
        liveState(false);

        if (turnRunning && workingOn) {
            toPage('working', workingOn);
        }
    }

    function liveGone() {
        livePeer = '';
        pageContext = null;
        document.documentElement.classList.remove('with-page');
        setEditing(false);
        setPointing(false);
        renderContext();
    }

    // Why the site is not here, in one sentence, with the one way on.
    function liveBlocked() {
        var refused = false;

        if (liveOrigin === window.location.origin) {
            try {
                refused = !liveFrame.contentDocument;
            } catch (e) {
                refused = true;
            }
        }

        var signIn = byId('live-signin');
        var useSignIn = !refused && !!signIn;
        byId('live-why').textContent = refused
            ? 'Your website does not let its pages open inside another page, so open it in a new tab.'
            : useSignIn ? 'To see your website here, sign in to WordPress as an administrator.'
                : 'Your website could not be shown here, so open it in a new tab.';

        if (signIn) {
            signIn.hidden = !useSignIn;
        }

        byId('live-newtab').hidden = useSignIn;
        byId('live-note').hidden = true;
        liveState(true);
    }

    function liveLoad(path) {
        window.clearTimeout(liveTimer);
        liveFrame.src = liveOrigin + path;
        // A site that never finishes loading says so too.
        liveTimer = window.setTimeout(function () {
            if (!liveEver) {
                liveBlocked();
            }
        }, 30000);
    }

    // Which of the two is on the page, with the way to switch while a draft is open.
    function liveShown() {
        if (!liveFrame) {
            return;
        }

        var draft = previewing > 0;
        var open = draft || (!reviewPanel.hidden && !!reviewPanel.querySelector('.review-decide'));
        byId('live-which').hidden = !open;
        byId('live-shown').hidden = open;
        Array.prototype.forEach.call(byId('live-which').children, function (one) {
            one.setAttribute('aria-pressed', (one.getAttribute('data-live-show') === 'draft') === draft ? 'true' : 'false');
        });
    }

    // Started once the whole file has run, so that what it calls is there.
    function liveStart() {
        var at;

        try {
            at = new URL(siteUrl);
        } catch (e) {
            return;
        }

        // www. or not: where this page is on one of the site's addresses, that one is framed.
        var configured = (document.body.getAttribute('data-site-origins') || '').split(' ');
        liveOrigin = configured.indexOf(window.location.origin) !== -1 ? window.location.origin : at.origin;

        var query = new URLSearchParams(window.location.search);
        var asked = sitePath(query.get('page') || '');

        if (query.has('page')) {
            query.delete('page');
            var rest = query.toString();
            window.history.replaceState(null, '', window.location.pathname + (rest ? '?' + rest : '') + window.location.hash);
        }

        var path = asked || sitePath(recall('live-page') || '') || sitePath(at.pathname) || '/';
        liveNow = path;
        liveLinks(path);
        document.getElementById('shell').classList.add('has-live');
        liveSite.hidden = false;
        byId('back-to-site').hidden = false;
        byId('see-site').hidden = false;

        byId('see-site').addEventListener('click', function () {
            showView(null);
            showSite(!byId('shell').classList.contains('show-site'));
        });
        byId('live-reload').addEventListener('click', function () {
            if (livePeer) {
                toPage('reload');
            } else {
                liveState(false);
                liveLoad(liveNow);
            }
        });
        Array.prototype.forEach.call(liveSite.querySelectorAll('[data-live-size]'), function (one) {
            one.addEventListener('click', function () {
                var size = one.getAttribute('data-live-size');
                byId('live-stage').classList.toggle('phone', size === 'phone');
                Array.prototype.forEach.call(one.parentNode.children, function (other) {
                    other.setAttribute('aria-pressed', other === one ? 'true' : 'false');
                });
            });
        });
        Array.prototype.forEach.call(byId('live-which').children, function (one) {
            one.addEventListener('click', function () {
                if (one.getAttribute('data-live-show') === 'live') {
                    toPage('preview-end');
                } else if (!previewing && reviewChangeId) {
                    startPreview(reviewChangeId);
                }
            });
        });

        var signIn = byId('live-signin');

        if (signIn) {
            signIn.addEventListener('click', function () {
                window.addEventListener('focus', function () {
                    liveState(false);
                    liveLoad(liveNow);
                }, { once: true });
            });
        }

        // A page with our script says hello before its frame has loaded. One that does not is
        // either not the site as an administrator sees it, or did not open in a frame.
        liveFrame.addEventListener('load', function () {
            if (liveHellos > liveHellosSeen) {
                liveHellosSeen = liveHellos;

                return;
            }

            window.clearTimeout(liveTimer);
            liveTimer = window.setTimeout(function () {
                liveGone();
                byId('live-note').hidden = true;

                if (!liveEver) {
                    liveBlocked();
                }
            }, 2000);
        });

        // The review card opens and closes by itself: the switch in the bar follows it.
        new MutationObserver(liveShown).observe(reviewPanel, { attributes: true, childList: true, attributeFilter: ['hidden'] });
        liveLoad(path);
    }

