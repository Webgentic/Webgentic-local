    /* In this part: The one window on the website: how tall it is, what it shows now, the ring while it works. */
    /* -------------------------------------------------------------- one window -- */

    // wgl:window:start
    /*
     * On the website the interface is one window that is as tall as what it shows. It is measured
     * here, and dock.js brings the window to that height. While a request runs the window draws in
     * to what was asked and one line that says what is being done, with Stop. Neither happens in a
     * window that stands at a side or that somebody gave a height, or on the full page.
     */
    var root = document.documentElement;
    // Its height is fixed, whatever is in it.
    var steady = false;
    // How tall the window opens: the first screen and the lists are never shorter.
    var leastTall = 0;
    // The tallest the window can be, as dock.js last said. Up to there nothing scrolls.
    var mostTall = 0;
    var saidTall = 0;
    var measuredWidth = 0;
    var measureFrame = 0;
    var measureTimer = 0;
    // The one line of a request that runs, and whether the person opened the whole chat meanwhile.
    var strip = null;
    var sizeWatch = null;
    var publishing = false;
    var chatOpened = false;
    // The chat as it was read before what is asked now: shown when the person asks for it.
    var wholeChat = false;
    var earlier = null;

    function drawnIn() {
        return inDock && !steady && turnRunning && !chatOpened && !view;
    }

    // What a box takes with its padding when nothing in it is cut or stretched.
    function heightOfContent(box) {
        var style = window.getComputedStyle(box);
        var parts = Array.prototype.filter.call(box.children, function (child) { return child.offsetHeight > 0; });

        return parseFloat(style.paddingTop) + parseFloat(style.paddingBottom) + (parts.length
            ? parts[parts.length - 1].offsetTop + parts[parts.length - 1].offsetHeight - parts[0].offsetTop : 0);
    }

    function contentTall() {
        var gate = document.querySelector('.gate');

        if (gate) {
            return heightOfContent(gate);
        }

        var head = document.querySelector('.drawer-header').offsetHeight;
        var tall = drawnIn() ? heightOfContent(scroller) + strip.offsetHeight : head + (view ? heightOfContent(views[view]) : heightOfContent(scroller) + document.getElementById('ask-form').offsetHeight);

        // What opens over the rest needs its room too.
        if (!accountMenu.hidden) {
            tall = Math.max(tall, accountMenu.offsetTop + accountMenu.offsetHeight + 12);
        }

        if (savedMenu && !savedMenu.hidden) {
            tall = Math.max(tall, head + savedMenu.offsetHeight + document.getElementById('ask-form').offsetHeight + 16);
        }

        if (imageMenu && !imageMenu.hidden) {
            tall = Math.max(tall, head + imageMenu.offsetHeight + document.getElementById('ask-form').offsetHeight + 16);
        }

        if (!windowMenu.hidden) {
            tall = Math.max(tall, windowMenu.offsetTop + windowMenu.offsetHeight + 12);
        }

        // The first screen and the lists open tall. What came of a request is as tall as it needs, so that the page is seen.
        if (view || !welcome.hidden) {
            tall = Math.max(tall, leastTall / zoomed());
        }

        return document.querySelector('dialog[open]') ? Math.max(tall, 620) : tall;
    }

    // Settings, Larger text, zooms the whole page.
    function zoomed() {
        return parseFloat(window.getComputedStyle(root).zoom) || 1;
    }

    /*
     * The page moves the window by the widest part of its head with nothing to press in it (while a
     * request runs, by the words of its one line). The page cannot see in here, so it is told where.
     */
    var saidGrab = '';

    function sayGrab() {
        var gate = document.querySelector('.gate');
        var head = gate || (drawnIn() ? strip : document.querySelector('.drawer-header'));
        var box = head.getBoundingClientRect();
        // A sign-in screen has no head: its first lines, beside Close.
        var bottom = gate ? Math.min(box.bottom, box.top + 56) : box.bottom;
        // Browsers differ on whether a zoomed page is measured with its zoom.
        var scale = zoomed() === 1 ? 1 : window.innerWidth / root.getBoundingClientRect().width;
        var taken = [];
        Array.prototype.forEach.call(head.querySelectorAll('button, a[href], input'), function (node) {
            var one = node.getBoundingClientRect();

            if (one.width && one.top < bottom) {
                taken.push([one.left, one.right]);
            }
        });
        taken.sort(function (a, b) { return a[0] - b[0]; });
        taken.push([box.right, box.right]);
        var from = box.left;
        var best = [0, 0];
        taken.forEach(function (one) {
            if (one[0] - from > best[1] - best[0]) {
                best = [from, one[0]];
            }

            from = Math.max(from, one[1]);
        });
        // A box over the head (Find anything, a question) has buttons of its own there.
        Array.prototype.forEach.call(document.querySelectorAll('dialog[open]'), function (sheet) {
            if (sheet.getBoundingClientRect().top < bottom) {
                best = [0, 0];
            }
        });

        var grab = { left: best[0] * scale, top: box.top * scale, width: (best[1] - best[0]) * scale, height: (bottom - box.top) * scale };
        var says = JSON.stringify(grab);

        if (says !== saidGrab) {
            saidGrab = says;
            toPage('grab', grab);
        }
    }

    function measureNow() {
        measureFrame = 0;

        // The large before and after has a size of its own, and leaving it is a change of width.
        if (root.classList.contains('is-large')) {
            measuredWidth = 0;

            return;
        }

        var tall = Math.ceil(contentTall() * zoomed());
        root.classList.toggle('all-shown', !steady && mostTall > 0 && tall <= mostTall);

        if (tall !== saidTall) {
            saidTall = tall;
            toPage('size', { height: tall });
        }

        sayGrab();
    }

    function measure() {
        // A window that is changing its width (a report closes) lays everything out again at each
        // step: only where it comes to rest counts.
        if (window.innerWidth !== measuredWidth) {
            measuredWidth = window.innerWidth;
            window.cancelAnimationFrame(measureFrame);
            measureFrame = 0;
            window.clearTimeout(measureTimer);
            measureTimer = window.setTimeout(measure, saidTall ? 140 : 0);

            return;
        }

        if (!measureFrame) {
            measureFrame = window.requestAnimationFrame(measureNow);
        }
    }

    function watchSize() {
        if (!inDock || !window.ResizeObserver) {
            return;
        }

        sizeWatch = new ResizeObserver(measure);
        Array.prototype.forEach.call(document.querySelectorAll('.gate > *, .drawer-header, #scroll > *, #ask-form, .view > .view-inner, #account-menu, #window-menu, #saved-menu, #image-menu'), function (node) {
            sizeWatch.observe(node);
        });
        // A dialog is put at the end of the page, and taken away again.
        new MutationObserver(measure).observe(document.body, { childList: true });

        // A button that comes or goes in the head changes where the window is held.
        if (document.querySelector('.drawer-header')) {
            new MutationObserver(measure).observe(document.querySelector('.drawer-header'), { subtree: true, childList: true, attributes: true, attributeFilter: ['hidden', 'class'] });
        }

        window.addEventListener('resize', measure);
        measure();
    }

    // Asked for once: the W, what is being done and for how long, the way to the whole chat, and Stop.
    function makeStrip() {
        var tile = document.querySelector('.header-brand .w-tile').cloneNode(true);
        var words = el('div', 'work-words');
        var line = el('div', 'work-line');
        var time = el('div', 'work-time');
        var more = el('button', 'icon-btn work-more');
        var away = el('button', 'icon-btn work-away');
        var stop = el('button', 'round-action work-stop');
        strip = el('div', 'work-strip');
        strip.hidden = true;
        // The focus goes here when the message box goes, and never to Stop: Enter pressed twice would stop it.
        strip.tabIndex = -1;
        strip.setAttribute('role', 'group');
        strip.setAttribute('aria-label', 'Your request is running');
        line.setAttribute('role', 'status');
        time.setAttribute('aria-hidden', 'true');
        words.appendChild(line);
        words.appendChild(time);
        more.type = 'button';
        more.title = 'Show the whole chat';
        more.setAttribute('aria-label', 'Show the whole chat');
        more.appendChild(icon('chev'));
        more.addEventListener('click', function () {
            chatOpened = true;
            wholeChat = true;
            showNow();
            showWork();
            scrollToEnd();
        });
        // Put away, it goes on: the button on the page says so, and says when it is done.
        away.type = 'button';
        away.title = 'Close Webgentic. It goes on working.';
        away.setAttribute('aria-label', away.title);
        away.appendChild(icon('close'));
        away.addEventListener('click', function () { toPage('close'); });
        stop.type = 'button';
        stop.title = 'Stop';
        stop.setAttribute('aria-label', 'Stop');
        stop.appendChild(el('span', 'round-action-inner'));
        stop.firstChild.appendChild(stopButton.querySelector('svg').cloneNode(true));
        stop.addEventListener('click', function () { stopButton.click(); });
        [tile, words, more, away, stop].forEach(function (node) { strip.appendChild(node); });
        scroller.parentNode.insertBefore(strip, scroller.nextSibling);

        if (sizeWatch) {
            sizeWatch.observe(strip);
            new ResizeObserver(fitStep).observe(words);
        }

        // The line of the reply being written is the one that knows: this one says the same.
        new MutationObserver(function () {
            if (!strip.hidden) {
                sayWork();
            }
        }).observe(app, { childList: true, subtree: true, characterData: true });
    }

    // A long step takes the line of the time as well, and the window stays as it is.
    function fitStep() {
        var step = strip.querySelector('.work-line').lastChild;

        if (step && !strip.hidden) {
            strip.classList.remove('two-lines');
            strip.classList.toggle('two-lines', step.scrollHeight > 30);
        }
    }

    function sayWork() {
        var lines = app.querySelectorAll('.live .working-line');
        var from = lines[lines.length - 1];
        var words = from ? from.querySelector('[role="status"]').textContent : 'Starting';
        var line = strip.querySelector('.work-line');

        // A new step rolls in, in place of the one before it.
        if (!line.lastChild || line.lastChild.textContent !== words) {
            line.textContent = '';
            line.appendChild(el('strong', null, words));
            fitStep();
        }

        setText(strip.querySelector('.work-time'), from ? Array.prototype.filter.call(from.children, function (part) {
            return !part.hidden && /^(elapsed|usual-time|file-progress)$/.test(part.className) && part.textContent !== '';
        }).map(function (part) { return part.textContent; }).join(', ') : '');
        strip.querySelector('.work-stop').disabled = stopButton.disabled;
    }

    /*
     * The window shows what is being done now: the last thing asked and what came of it, and once
     * that is published only what was published, with Undo. What came before is one press away. A
     * chat opened from History, and one with a list of steps, is shown whole.
     */
    function showNow() {
        var parts = Array.prototype.slice.call(app.children);
        var last = parts[parts.length - 1];
        var asked = parts.map(function (part) { return part.classList.contains('msg-user'); }).lastIndexOf(true);
        var short = inDock && !steady && !wholeChat && !job;
        var receipt = short && reviewPanel.hidden && !!last && !!last.querySelector(':scope > .outcome .card-actions, :scope > .published-card');
        var held = false;

        parts.forEach(function (part, i) {
            var away = short && (i < asked || (receipt && i > asked && part !== last));
            part.classList.toggle('before-now', away);
            held = held || away;
        });

        if (held && !earlier) {
            earlier = button('Show the whole chat', 'quiet', function () {
                wholeChat = true;
                showNow();
                scroller.scrollTop = 0;
                headerTitle.focus({ preventScroll: true });
            });
            earlier.classList.add('show-earlier');
            app.parentNode.insertBefore(earlier, app);

            if (sizeWatch) {
                sizeWatch.observe(earlier);
            }
        }

        if (earlier) {
            earlier.hidden = !held;
        }
    }

    // The colours go round the window while a request runs and while a draft is being published.
    function glow() {
        toPage('glow', { on: !!turnRunning || publishing });
    }

    // Draws in or opens up, after anything that decides which.
    function showWork() {
        if (!inDock || !scroller) {
            return;
        }

        if (!strip) {
            makeStrip();
        }

        var on = drawnIn();

        if (on === !strip.hidden) {
            return;
        }

        var at = document.activeElement;
        // Whatever had the focus goes when it draws in. A page somebody is typing on keeps its own.
        var held = document.hasFocus() && (on || strip.contains(at));
        strip.hidden = !on;
        root.classList.toggle('is-working', on);

        if (on) {
            sayWork();
        }

        if (held) {
            // On a phone the message box would bring the keyboard up over the draft that just came.
            if (on) {
                strip.focus({ preventScroll: true });
            } else if (view || window.matchMedia('(pointer: coarse)').matches) {
                headerTitle.focus({ preventScroll: true });
            } else {
                prompt.focus({ preventScroll: true });
            }
        }

        measure();
    }
    // wgl:window:end

    function store() {
        try {
            return window.sessionStorage;
        } catch (e) {
            return null;
        }
    }

    function remember(key, value) {
        var s = store();

        try {
            if (s && (value === null || value === undefined)) {
                s.removeItem('wgl-' + key);
            } else if (s) {
                s.setItem('wgl-' + key, String(value));
            }
        } catch (e) { /* storage refused: nothing is remembered across a reload */ }
    }

    function recall(key) {
        var s = store();

        try {
            return s ? s.getItem('wgl-' + key) : null;
        } catch (e) {
            return null;
        }
    }

    // Until the drawer says otherwise, the window is its own size.
    window.setTimeout(watchSize, 0);

    (function () {
        var closers = [document.getElementById('dock-close'), document.getElementById('gate-close')];

        closers.forEach(function (node) {
            if (node) {
                node.addEventListener('click', function () {
                    toPage('close');
                });
            }
        });

        // The site's own sign-in cannot open inside the frame (the site refuses to be framed),
        // so in the drawer it opens in a new tab, and the drawer reloads when the person comes
        // back to it.
        var cms = document.getElementById('cms-signin');

        if (cms && inDock) {
            cms.target = '_blank';
            cms.rel = 'noopener';
            cms.addEventListener('click', function () {
                window.addEventListener('focus', function () {
                    window.location.reload();
                }, { once: true });
            });
        }

        if (document.getElementById('shell') || document.getElementById('login-form') || document.getElementById('claim-form')) {
            toPage('ready');
        }
    }());

    // What every request passes through (followed) reads these two, and the claim and sign-in
    // screens send requests too: they are set here, before the script stops on a screen with no
    // drawer. The fields of the drawer somebody has been in: { field, was, typed }. `was` is what
    // the field held when they came to it, or when its words were last saved.
    var fieldsSeen = [];
    // How many requests that change the live site (Publish, Undo) have not been answered yet.
    var changesOut = 0;

    function api(path, options) {
        options = options || {};

        // On a busy server a person can be quicker than the first answer, which brings the token
        // every change needs. What they sent waits for it.
        if (options.body !== undefined && csrf === '' && signedIn) {
            return followed(path, options, signedIn.then(function () { return fetchJson(path, options); }));
        }

        return followed(path, options, fetchJson(path, options));
    }

    function fetchJson(path, options) {
        var headers = { 'Accept': 'application/json' };

        if (options.body !== undefined) {
            headers['Content-Type'] = 'application/json';
            headers['X-WGL-CSRF'] = csrf;
        }

        return fetch(base + path, {
            method: options.method || 'GET',
            headers: headers,
            body: options.body === undefined ? undefined : JSON.stringify(options.body),
            credentials: 'same-origin'
        }).then(function (response) {
            if (response.status === 204) {
                return {};
            }

            return response.json().catch(function () {
                return {};
            }).then(function (data) {
                if (!response.ok) {
                    var error = new Error(data.message || data.error || ('HTTP ' + response.status));
                    error.status = response.status;
                    error.data = data;
                    throw error;
                }

                return data;
            });
        });
    }

