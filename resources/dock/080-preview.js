    /* In this part: Preview: a waiting change shown on this page, and the bar that says so. */
    /* ------------------------------------------------------------------- preview -- */

    var previewStyles = [];
    var replacedText = [];
    var changedClasses = [];
    // Whole elements swapped for the preview: the live one, kept aside, and the new one shown.
    var swappedBlocks = [];
    var marked = [];
    var markIndex = -1;

    function readPreview() {
        var raw = read('session', KEY_PREVIEW);

        if (!raw) {
            return null;
        }

        try {
            var state = JSON.parse(raw);

            return state && typeof state.change === 'number' && state.expires * 1000 > Date.now() ? state : null;
        } catch (e) {
            return null;
        }
    }

    function setCookie(token, seconds) {
        document.cookie = COOKIE + '=' + token + '; path=/; max-age=' + seconds + '; SameSite=Lax'
            + (window.location.protocol === 'https:' ? '; Secure' : '');
    }

    function clearCookie() {
        document.cookie = COOKIE + '=; path=/; max-age=0; SameSite=Lax'
            + (window.location.protocol === 'https:' ? '; Secure' : '');
    }

    // The change id the site rendered this page from, or 0.
    function renderedChange() {
        var meta = document.querySelector('meta[name="webgentic-preview"]');

        return meta ? parseInt(meta.getAttribute('content') || '0', 10) || 0 : 0;
    }

    function sendPreviewState() {
        var state = readPreview();
        var ask = read('session', KEY_PREVIEW_ASK);

        send('preview-state', {
            change: state ? state.change : 0,
            unseen: !!state && state.unseen === true,
            rendered: state ? renderedChange() === state.change : false,
            ask: ask ? parseInt(ask, 10) || 0 : 0
        });
        write('session', KEY_PREVIEW_ASK, null);
    }

    // Only plain data of the expected shapes is kept: strings, capped, in lists, capped.
    function cleanList(list, max, pick) {
        var out = [];

        if (Object.prototype.toString.call(list) !== '[object Array]') {
            return out;
        }

        for (var i = 0; i < list.length && out.length < max; i++) {
            var item = pick(list[i]);

            if (item) {
                out.push(item);
            }
        }

        return out;
    }

    function text(value, max) {
        return typeof value === 'string' ? value.slice(0, max) : '';
    }

    // A wording pair, and, when the element's class changed too, its tag and its old and new
    // class (names only: letters, digits, dashes, underscores and spaces).
    function cleanPair(pair) {
        if (!pair || typeof pair.before !== 'string' || typeof pair.after !== 'string') {
            return null;
        }

        var clean = { before: pair.before.slice(0, 400), after: pair.after.slice(0, 400) };
        var names = /^[A-Za-z0-9_ -]{0,200}$/;

        if (typeof pair.tag === 'string' && /^[a-z][a-z0-9-]{0,30}$/.test(pair.tag)
            && typeof pair['class'] === 'string' && names.test(pair['class'])
            && typeof pair.was === 'string' && names.test(pair.was)) {
            clean.tag = pair.tag;
            clean.was = pair.was;
            clean.cls = pair['class'];
        }

        // The kind of element the old words sit in, when the changed file settles it.
        if (typeof pair['in'] === 'string' && /^[a-z][a-z0-9-]{0,30}$/.test(pair['in'])) {
            clean['in'] = pair['in'];
        }

        return clean;
    }

    // A pair that names its element changes those words in that kind of element only: the
    // heading that reads "Rooms", not the menu link that reads the same and is not in the draft.
    function sitsIn(node, pair) {
        return !pair['in'] || (!!node.parentNode && node.parentNode.nodeName.toLowerCase() === pair['in']);
    }

    // walk-bar-rule: start
    // Where the draft on the page stands in its job, from the drawer's message: whole numbers with
    // the place inside the list, or no place at all. A draft of no job has none.
    function cleanPlace(data) {
        var good = function (value) { return typeof value === 'number' && value % 1 === 0 && value > 0 && value < 1000; };

        return data && good(data.at) && good(data.of) && data.at <= data.of
            ? { at: data.at, of: data.of, next: data.next === true, back: data.back === true } : null;
    }

    // The page a draft is about, as a path on this site, or "" for the page the person is on: no
    // other host, no //host, no javascript:.
    function ownPath(value, origin) {
        if (typeof value !== 'string' || value.charAt(0) !== '/' || value.length > 2000) {
            return '';
        }

        try {
            var url = new URL(value, origin);

            return url.origin === origin && url.pathname.slice(0, 2) !== '//' ? url.pathname + url.search : '';
        } catch (e) {
            return '';
        }
    }
    // walk-bar-rule: end

    // The step that was pressed and not answered yet: 'next', 'back' or ''.
    var stepWanted = '';
    var stepTimer = null;
    var frameReady = false;
    // A press that leaves a form filled in on this page is asked for twice. What was asked: the way
    // and what the form held then, until it is used or the try ends. A form that changed is asked again.
    var stepAsked = '';
    // The way of the press that waits for its answer, or ''.
    var stepWay = '';
    var KEY_STEP = 'webgentic-preview-step';

    function walkDraw(place) {
        walkGroup.hidden = !place || place.of < 2;

        if (place) {
            walkPlace.textContent = place.at + ' of ' + place.of;
            walkPlace.setAttribute('aria-label', 'Change ' + place.at + ' of ' + place.of);
            walkBack.setAttribute('aria-disabled', String(!place.back));
            walkNext.setAttribute('aria-disabled', String(!place.next));
        }
    }

    function barSays(words) {
        barState.textContent = words;
        fitBarRoom();
    }

    function askStep() {
        var state = readPreview();
        var to = stepWanted;
        stepWanted = '';

        if (state) {
            send('preview-step', { to: to, change: state.change });
        }
    }

    function stepOver() {
        window.clearTimeout(stepTimer);
        stepTimer = null;
        stepWanted = '';
        stepAsked = '';
        stepWay = '';
        walkGroup.removeAttribute('aria-busy');
    }

    // Whether a page load that way would take words of a form on this page that nobody asked about
    // yet. Asks, and the same press again goes.
    function askForForm(to) {
        var left = pageFieldsChanged() ? to + JSON.stringify(pageFields.map(function (one) {
            return one.typed && one.field.isConnected && one.field.type !== 'password' ? fieldHolds(one.field) : '';
        })) : '';

        if (left === '' || left === stepAsked) {
            return false;
        }

        stepOver();
        stepAsked = left;
        barSays('You have typed in a form on this page. Press ' + (to === 'next' ? 'Next' : 'Back') + ' again to leave it without your words.');

        return true;
    }

    // The drawer has no draft that way, or could not open it. The place it sends is the newest.
    function walkSays(data) {
        // The answer to a press before the one that is under way.
        if (stepTimer !== null && data.to && data.to !== stepWay) {
            return;
        }

        var place = cleanPlace(data);
        var state = readPreview();
        // The drawer asks about something of its own: what was asked about the page still holds.
        var asked = data.again === true ? stepAsked : '';
        stepOver();
        stepAsked = asked;
        write('session', KEY_STEP, null);

        if (place && state) {
            state.place = place;
            write('session', KEY_PREVIEW, JSON.stringify(state));
            walkDraw(place);
        }

        barSays(text(data.words, 160) || previewWords);
    }

    function step(to, event) {
        var state = readPreview();

        if (!state || stepTimer !== null) {
            return;
        }

        // At the end of the list as this page knows it: said at once, and the drawer looks again,
        // because another draft may have been finished since. Until there is one, there is nothing
        // to ask about a form.
        if (state.place && !state.place[to]) {
            barSays(to === 'next' ? 'This is the last one.' : 'This is the first one.');

            if (stepWay === to) {
                return;
            }
        } else if (askForForm(to)) {
            return;
        } else {
            walkGroup.setAttribute('aria-busy', 'true');
            barSays(to === 'next' ? 'Opening the next one.' : 'Opening the one before.');
            stepTimer = window.setTimeout(function () {
                walkSays({ words: 'It did not open. Open the drawer and try from there.' });
            }, 20000);
        }

        stepWanted = to;
        stepWay = to;
        // Pressed with the keyboard: the same button has the focus on the page that opens.
        write('session', KEY_STEP, event.detail === 0 ? to : null);

        // With the drawer shut there may be no frame yet: it is asked once it says it is ready.
        ensureFrame();

        if (frameReady) {
            askStep();
        }
    }

    walkBack.addEventListener('click', function (event) { step('back', event); });
    walkNext.addEventListener('click', function (event) { step('next', event); });

    // Back in the browser can bring a page back as it was left, with a press still waiting for its
    // answer and the draft of then in the bar. It shows the draft of now, as a fresh load does.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted || mirror || !bar.classList.contains('on')) {
            return;
        }

        var state = readPreview();
        stepOver();

        if (state) {
            undoInPage();
            applyPreview(state, false);
        } else {
            endPreview(false);
        }
    });

    function startPreview(data) {
        var change = typeof data.change === 'number' ? data.change : parseInt(data.change, 10);

        if (!change || change < 1) {
            return;
        }

        var state = {
            change: change,
            title: text(data.title, 120),
            expires: typeof data.expires === 'number' ? data.expires : Math.floor(Date.now() / 1000) + 1800,
            server: data.server === true && /^[0-9a-f]{64}$/.test(String(data.token || '')),
            css: cleanList(data.css, 30, function (item) {
                return item && typeof item.path === 'string' && typeof item.css === 'string' && item.css.length < 2000000
                    ? { path: item.path.slice(0, 400), css: item.css, url: typeof item.url === 'string' ? item.url.slice(0, 500) : '' } : null;
            }),
            text: cleanList(data.text, 100, cleanPair),
            fallback: cleanList(data.server_text, 100, cleanPair),
            blocks: cleanList(data.blocks, 40, function (item) {
                return item && typeof item.before === 'string' && typeof item.after === 'string'
                    && item.before.length <= 100000 && item.after.length <= 100000 && item.before.charAt(0) === '<'
                    ? { before: item.before, after: item.after } : null;
            }),
            highlight: cleanList(data.highlight, 50, function (value) {
                return typeof value === 'string' && value.length > 1 ? value.slice(0, 400) : null;
            }),
            place: cleanPlace(data),
            unseen: data.unseen === true,
            failed: data.failed === true,
            // Asked for where the drawer steps aside (a phone): the page goes to the change, once.
            go: data.away === true && window.innerWidth <= 700
        };

        // The page this draft is about, when that is another one than this; and whether the page
        // is loaded for it: to go there, for the site to render the draft, or to take off another
        // draft that the site rendered.
        var path = ownPath(data.path, window.location.origin);
        var goes = path !== '' && path !== window.location.pathname + window.location.search;
        var loads = state.server || goes || (renderedChange() !== 0 && renderedChange() !== change);

        // Next or Back in the bar: a form filled in since the press is asked about like one before it.
        if (loads && stepWay && askForForm(stepWay)) {
            write('session', KEY_STEP, null);

            return;
        }

        // Any other draft that loads the page waits while somebody types on the page with the
        // drawer closed.
        if (loads && stepTimer === null && !drawerOpen() && typingOnPage()) {
            heldPreview = data;

            return;
        }

        // A preview replaces any other one.
        undoInPage();
        write('session', KEY_PREVIEW, JSON.stringify(state));

        if (state.server) {
            setCookie(String(data.token), Math.max(60, state.expires - Math.floor(Date.now() / 1000)));
        } else {
            clearCookie();
        }

        // One page load for one press: straight to the page of the draft, which shows it there.
        if (goes) {
            goToPage(path);

            return;
        }

        if (loads) {
            write('session', KEY_OPEN, panel.classList.contains('open') ? '1' : null);
            window.location.reload();

            return;
        }

        stepOver();
        applyPreview(state, true);
    }

    // Room under the page for Webgentic's own bars at the foot of the window (the preview bar,
    // the line that says how to edit, the list of edits), so the end of a page (its footer) can
    // be scrolled into view above them instead of staying under them, where on a phone the last
    // line of a page cannot be pressed to change it. An empty block after the page's own content,
    // there only while such a bar is shown.
    var barRoom = null;
    var roomGiven = 0;

    // How tall that block must be: from the top of the highest bar at the foot down to the end
    // of the window, and 16 px of air. `bars` are the bars that are on, each the top and bottom
    // of its box in the window; `tall` is the window's height. A bar that ends in the upper half
    // of the window (the editing line at the top of a small screen) covers nothing at the foot.
    // `kept` is the room already given since the first bar came: it does not shrink while one
    // is on, so the page does not jump under a finger when a bar moves. 0 means no block.
    // foot-room-rule: start
    function footRoom(bars, tall, kept) {
        var need = 0;

        bars.forEach(function (box) {
            if (box && box.bottom > box.top && box.bottom > tall / 2 && box.top < tall) {
                need = Math.max(need, Math.ceil(tall - Math.max(box.top, 0)) + 16);
            }
        });

        return Math.max(need, kept > 0 ? kept : 0);
    }
    // foot-room-rule: end

    function fitBarRoom() {
        var boxes = [];

        // The edit bars are made further down this file: until then there is only the preview bar.
        [bar, typeof editHint === 'undefined' ? null : editHint, typeof tray === 'undefined' ? null : tray].forEach(function (part) {
            if (part && part.classList.contains('on')) {
                var at = part.getBoundingClientRect();

                if (at.height > 0) {
                    boxes.push({ top: at.top, bottom: at.bottom });
                }
            }
        });

        var roomWas = roomGiven;
        // Somebody who scrolled to the end of the page keeps it in view when a bar comes over
        // it: the page moves up by the room it was given. The page moves for nobody else: not
        // anywhere above its end, and not on a page that fits the window, where nothing was
        // scrolled and the top would leave the screen (the room is there to scroll by hand).
        var atEnd = !!document.body && window.pageYOffset > 0
            && window.innerHeight + window.pageYOffset >= document.documentElement.scrollHeight - 2;

        roomGiven = boxes.length && document.body ? footRoom(boxes, window.innerHeight, roomGiven) : 0;

        if (!roomGiven) {
            if (barRoom && barRoom.parentNode) {
                barRoom.parentNode.removeChild(barRoom);
            }

            return;
        }

        if (!barRoom) {
            barRoom = document.createElement('div');
            barRoom.id = 'webgentic-bar-room';
            barRoom.setAttribute('aria-hidden', 'true');
            barRoom.style.cssText = 'display:block;width:1px;margin:0;padding:0;border:0;pointer-events:none;clear:both';
        }

        barRoom.style.height = roomGiven + 'px';

        if (barRoom.parentNode !== document.body) {
            document.body.appendChild(barRoom);
        }

        if (atEnd && roomGiven > roomWas) {
            window.scrollTo(window.pageXOffset, document.documentElement.scrollHeight);
        }
    }

    window.addEventListener('resize', fitBarRoom);

