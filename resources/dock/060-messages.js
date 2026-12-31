    /* In this part: Messages to and from the interface, and checking the page after a publish. */
    /* ------------------------------------------------------------------ messages -- */

    // What the drawer asks for that is looked at on the page itself: a wide report steps aside.
    var NEEDS_THE_PAGE = ['preview', 'pick', 'edit', 'look-try', 'spot-show'];

    // The window the interface is in: the drawer's own frame, or the parent that answered.
    function peer() {
        if (framed) {
            return welcomed ? window.parent : null;
        }

        return frame ? frame.contentWindow : null;
    }

    function send(type, data) {
        var to = peer();

        if (to) {
            var message = { webgentic: 1, type: type };

            for (var key in data) {
                if (Object.prototype.hasOwnProperty.call(data, key)) {
                    message[key] = data[key];
                }
            }

            to.postMessage(message, ORIGIN);
        }
    }

    /*
     * What kind of page this is, from the classes WordPress, Drupal and Magento put on <body>.
     * Words for the person ("a product page") and the classes themselves for Claude, as a hint.
     */
    var PAGE_KINDS = [
        [['home', 'path-frontpage', 'cms-index-index'], 'the home page'],
        [['single-product', 'catalog-product-view', 'page-node-type-product'], 'a product page'],
        [['catalog-category-view', 'post-type-archive-product', 'tax-product_cat'], 'a product category page'],
        [['woocommerce-cart', 'checkout-cart-index'], 'the basket page'],
        [['woocommerce-checkout', 'checkout-index-index'], 'the checkout page'],
        [['search-results', 'catalogsearch-result-index', 'path-search'], 'a search results page'],
        [['error404', 'cms-noroute-index'], 'the page-not-found page'],
        [['single-post', 'page-node-type-article'], 'a blog post'],
        [['blog', 'archive', 'category', 'tag', 'path-taxonomy'], 'a list of posts'],
        [['customer-account-index', 'customer-account-login', 'woocommerce-account', 'path-user'], 'an account page'],
        [['page', 'page-node-type-page', 'cms-page-view'], 'a standard page']
    ];

    function pageClasses() {
        var list = String(document.body && document.body.className || '').split(/\s+/)
            .map(function (name) { return name.replace(/[^\w-]/g, ''); })
            .filter(function (name) { return name !== ''; });

        return list.slice(0, 24);
    }

    function pageKind(classes) {
        for (var i = 0; i < PAGE_KINDS.length; i += 1) {
            for (var j = 0; j < PAGE_KINDS[i][0].length; j += 1) {
                if (classes.indexOf(PAGE_KINDS[i][0][j]) !== -1) {
                    return PAGE_KINDS[i][1];
                }
            }
        }

        return '';
    }

    function sendPage() {
        var classes = pageClasses();
        send('page', {
            url: window.location.href,
            title: titleNote && document.title === titleNote.shown ? titleNote.base : (document.title || ''),
            kind: pageKind(classes),
            lang: document.documentElement.lang,
            bodyClasses: classes.join(' ').slice(0, 300)
        });
    }

    /*
     * While this tab is in the background, its title says when a reply is ready or a change
     * waits for review, so the person sees it from another tab. Put back as soon as they look,
     * and only if the site has not changed the title itself in between.
     */
    var titleNote = null;

    function noteTitle(words) {
        if (!document.hidden) {
            return;
        }

        var current = document.title;
        var original = titleNote && current === titleNote.shown ? titleNote.base : current;
        var shown = '(' + words + ') ' + original;
        document.title = shown;
        titleNote = { base: original, shown: shown };
    }

    function clearTitleNote() {
        if (titleNote && document.title === titleNote.shown) {
            document.title = titleNote.base;
        }

        titleNote = null;
    }

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            clearTitleNote();
        }
    });

    // What the interface is told as soon as it can hear: the page, and what is on it.
    function greet() {
        sendPage();
        sendLayout();
        sendPreviewState();
        send('edits-count', { count: edits.length });
        frameReady = true;

        if (stepWanted) {
            askStep();
        }
    }

    window.addEventListener('message', function (event) {
        var data = event.data;

        // The handshake: the parent window, from the interface's origin, and nobody else.
        if (framed && !welcomed) {
            if (event.source === window.parent && event.origin === ORIGIN && data && data.webgentic === 1
                && data.type === 'frame-welcome') {
                welcome();
            }

            return;
        }

        // Only the frame this file made (or the parent that answered), and only from the
        // interface's origin.
        var from = peer();

        if (!from || event.source !== from || event.origin !== ORIGIN) {
            return;
        }

        if (!data || data.webgentic !== 1 || typeof data.type !== 'string') {
            return;
        }

        if (NEEDS_THE_PAGE.indexOf(data.type) !== -1) {
            endReport();
            setLarge(false);
        }

        switch (data.type) {
            case 'ready':
                // A frame that has just loaded runs nothing yet, and shows nothing large.
                panel.classList.remove('busy');
                setLarge(false, true);
                greet();
                break;
            case 'layout':
                write('local', KEY_SIDE, data.side ? '1' : '0');
                applyLayout();
                sendLayout();
                break;
            case 'preview':
                startPreview(data);

                // On a phone the drawer covers the page that was asked for.
                if (data.away === true && window.innerWidth <= 700) {
                    setOpen(false);
                }
                break;
            case 'preview-walk':
                walkSays(data);
                break;
            case 'preview-end':
                // quiet: a publish is about to reload the page anyway.
                endPreview(true, data.quiet === true, data.published === true);

                if (data.published === true) {
                    rise.classList.add('on');
                    rise.addEventListener('animationend', function () { rise.classList.remove('on'); }, { once: true });
                }
                break;
            case 'close':
                setOpen(false);
                break;
            case 'pick':
                startPicking();
                break;
            case 'pick-cancel':
                stopPicking(true);
                break;
            case 'look-try':
                lookTry(data);
                break;
            case 'look-end':
                lookEnd();
                break;
            case 'point-show':
                showPoint(data.on === true, data.hold === true);
                break;
            case 'pick-wider':
                widen();
                break;
            case 'pick-narrower':
                narrow();
                break;
            case 'part-try':
                partTry(data);
                break;
            case 'part-code':
                send('part-code-result', partCode());
                break;
            case 'spot-show':
                showSpotOf(data.selector, data.words);
                break;
            case 'edit':
                startEditing(data.library === true);
                break;
            case 'edit-stop':
                stopEditing();
                break;
            case 'edits-review':
                reviewEdits();
                break;
            case 'page-edits-asked':
                editMessage('Say in the drawer which of these to change.');
                break;

            case 'page-edits-result':
                editsResult(data);
                break;
            case 'working':
                startWork(data);
                break;
            case 'working-end':
                endWork(data.stopped);
                break;
            case 'check-page':
                checkPage(data.paths);
                break;
            // A report beside the drawer needs more room than the drawer has.
            case 'report-wide':
                panel.classList.add('wide');
                break;
            case 'report-narrow':
                panel.classList.remove('wide');
                break;
            // How tall what is shown is: the window goes to that size.
            case 'size':
                setTall(data.height);
                break;
            // One of the places that have a button in the interface.
            case 'place':
                setPlace(data.to);
                break;
            // The part of its head that nothing can be pressed in: the window is dragged by it.
            case 'grab':
                setGrab(data);
                break;
            // A request runs, or a draft is being published.
            case 'glow':
                panel.classList.toggle('busy', data.on === true);
                break;
            case 'large':
                setLarge(data.on === true, true);
                break;
            case 'badge':
                var before = readBadge().waiting || 0;
                setBadge({ waiting: typeof data.waiting === 'number' ? data.waiting : 0 });

                if ((readBadge().waiting || 0) > before) {
                    noteTitle('Ready to review');

                    if (!drawerOpen()) {
                        sayBeside(DRAFT_READY);
                    }
                }
                break;
            case 'turn':
                turnSays(data.state, data.kept === true);
                break;
            case 'open-page':
                // A page of this site, by its path, from History: the drawer opens again there.
                // Anything that is not a plain path on this origin is ignored.
                var target = null;

                try {
                    target = typeof data.path === 'string' && data.path.charAt(0) === '/' && data.path.charAt(1) !== '/'
                        ? new URL(data.path, window.location.origin) : null;
                } catch (e) {
                    target = null;
                }

                if (target && target.origin === window.location.origin) {
                    write('session', KEY_OPEN, '1');
                    endPreview(false);
                    window.location.assign(target.pathname + target.search);
                }
                break;
            case 'reload':
                // Nobody pressed for this one: a form filled in on the page is not thrown away.
                if (data.auto === true && pageFieldsChanged()) {
                    send('reload-held');
                    break;
                }

                // The drawer opens again on the reloaded page, on the same conversation. A
                // preview of the change just published or undone is over.
                write('session', KEY_OPEN, '1');
                endPreview(false);
                window.location.reload();
                break;
        }
    });

    /*
     * After a publish or an undo: fetch this page again, the way the browser would, and tell
     * the drawer whether it still loads. Only the status code and which error page it showed
     * leave this function, never the page's contents.
     */
    var ERROR_PAGES = [
        ['There has been a critical error on this website', 'WordPress critical error'],
        ['The website encountered an unexpected error', 'Drupal unexpected error'],
        ['There has been an error processing your request', 'Magento error page'],
        ['Fatal error</b>:', 'PHP fatal error'],
        ['PHP Fatal error', 'PHP fatal error'],
        ['Parse error</b>:', 'PHP parse error']
    ];

    /*
     * The one door for every request this file makes. Same origin only, a plain GET with no
     * body, the page's own cookies, never from the cache, redirects followed, and a stop after
     * 15 seconds. It hands back the status and, when asked, the text, for the caller to read
     * here: nothing it returns is ever sent to the frame. A redirect that
     * leaves this site is reported with its status and no text.
     */
    var REQUEST_SECONDS = 15;

    function requestPage(url, wantText) {
        var target = null;

        try {
            target = new URL(url, window.location.href);
        } catch (e) {
            target = null;
        }

        if (!target || target.origin !== window.location.origin) {
            return Promise.resolve({ status: 0, page: '', offsite: false });
        }

        return new Promise(function (resolve) {
            // Where the answer came from, after redirects. Null while nothing answered here.
            var led = null;
            var finished = false;
            var controller = window.AbortController ? new window.AbortController() : null;
            var options = { credentials: 'same-origin', cache: 'no-store', redirect: 'follow' };
            var timer = null;

            if (controller) {
                options.signal = controller.signal;
            }

            function finish(status, body, offsite) {
                if (finished) {
                    return;
                }

                finished = true;
                window.clearTimeout(timer);
                resolve({ status: status, page: body || '', offsite: offsite === true, led: led });
            }

            function stop() {
                if (controller) {
                    try {
                        controller.abort();
                    } catch (e) { /* already over */ }
                }
            }

            timer = window.setTimeout(function () {
                finish(0, '', false);
                stop();
            }, REQUEST_SECONDS * 1000);

            window.fetch(target.href, options).then(function (response) {
                var offsite = false;

                try {
                    led = response.url ? new URL(response.url) : null;
                    offsite = !!led && led.origin !== window.location.origin;
                } catch (e) {
                    offsite = false;
                }

                if (!wantText || offsite) {
                    finish(response.status, '', offsite);
                    stop();

                    return null;
                }

                return response.text().then(function (text) {
                    finish(response.status, text.slice(0, 2000000), false);
                });
            }).catch(function () {
                finish(0, '', false);
            });
        });
    }

    // One page: its status and which error page it showed, never its contents.
    function fetchCheck(url) {
        return requestPage(url, true).then(function (result) {
            var problem = '';

            for (var i = 0; i < ERROR_PAGES.length; i += 1) {
                if (result.page.indexOf(ERROR_PAGES[i][0]) !== -1) {
                    problem = ERROR_PAGES[i][1];
                    break;
                }
            }

            if (result.status === 0) {
                return { ok: false, status: 0, problem: 'the page did not answer' };
            }

            return {
                ok: result.status < 500 && problem === '',
                status: result.status,
                problem: problem || (result.status >= 500 ? 'server error' : '')
            };
        });
    }

    // This page, then the owner's extra pages one after another: paths on this site only
    // (a leading slash, never two), at most five. The first that fails is the answer.
    function checkPage(paths) {
        var urls = [window.location.href.split('#')[0]];
        var names = [''];

        (Array.isArray(paths) ? paths : []).slice(0, 5).forEach(function (path) {
            if (typeof path !== 'string' || path.charAt(0) !== '/' || path.charAt(1) === '/' || path.length > 200) {
                return;
            }

            var url;

            try {
                url = new URL(path, window.location.origin);
            } catch (e) {
                return;
            }

            if (url.origin === window.location.origin && urls.indexOf(url.href) === -1) {
                urls.push(url.href);
                names.push(path);
            }
        });

        var index = 0;

        function next() {
            fetchCheck(urls[index]).then(function (result) {
                if (!result.ok || index === urls.length - 1) {
                    result.page = result.ok ? '' : names[index];
                    result.checked = index + 1;
                    send('page-check', result);

                    return;
                }

                index += 1;
                next();
            });
        }

        next();
    }

    var markTimer = null;
    var markedEl = null;

