/*
 * Webgentic Local: the second look. When the AI has made a draft, and again when it is live, a
 * second reader that did not write it looks at the page and at the code: was it delivered, does it
 * look right, is it safe. This file shows that as one line on the draft and on what was published.
 * The line opens to the pictures before and after and to what was found. On a draft, the part of
 * the page that changes is shown over the line: before and after in one picture, with a line to drag.
 *
 * Plain ES5, no build step. Every word goes in with textContent (through el).
 */
(function () {
    'use strict';

    var W = window.WebgenticLocal;

    if (!W) {
        return;
    }

    var el = W.el;
    var WAIT = 2500;
    var PARTS = [
        ['delivered', { yes: 'It does what you asked', partly: 'Part of what you asked is missing', no: 'It does not do what you asked', unsure: 'Not sure it does what you asked' }],
        ['looks', { ok: 'It looks right on a computer and a phone', problem: 'Something looks wrong', unsure: 'How it looks could not be checked' }],
        ['safe', { ok: 'The security check found nothing', problem: 'The security check found something', unsure: 'The security check could not be sure' }]
    ];
    var GOOD = { yes: true, ok: true };

    function atWork(proof) {
        return proof.state === 'waiting' || proof.state === 'running';
    }

    // The one line, and which mark goes before it.
    function lineOf(proof, live) {
        var result = proof.result;

        if (proof.state === 'waiting') {
            return { mark: 'spinner', words: 'The check of the work starts in a moment' };
        }

        if (proof.state === 'running') {
            return { mark: 'spinner', words: proof.step === 'look' ? 'Checking the work: taking pictures' : 'Checking the work: a second AI is reading it' };
        }

        if (proof.state !== 'done' || !result) {
            return { mark: 'alert', tone: 'look', words: 'The second look did not finish' };
        }

        if (proof.stale) {
            return { mark: 'alert', tone: 'look', words: 'The draft changed after it was checked' };
        }

        if (result.verdict === 'good') {
            return { mark: 'check', tone: 'good', words: live ? 'Checked live: delivered, looks right, safe' : 'Second look: delivered, looks right, safe' };
        }

        // Added code that was not found on every page read is never headed "Checked live".
        var checked = !live ? 'Second look' : result.code && !result.everywhere ? 'Looked at live' : 'Checked live';

        // Found on every page read, and nothing else is open but what no picture could show.
        if (result.verdict === 'unsure' && result.everywhere && result.unseen && result.delivered === 'yes' && result.safe === 'ok') {
            return { mark: 'check', tone: 'good', words: 'Checked live: delivered, safe' };
        }

        if (result.verdict === 'unsure') {
            return { mark: 'alert', tone: 'look', words: checked + ': one part could not be checked' };
        }

        var n = result.points.length;

        return { mark: 'alert', tone: 'look', words: checked + ': ' + (n > 1 ? n + ' things to look at' : 'one thing to look at') };
    }

    function pictures(changeId, proof) {
        var shown = proof.result.pictures;
        var box = el('div', 'proof-pictures');

        if (!shown.after.length && !shown.before.length) {
            return null;
        }

        [['before', 'Before'], ['after', 'After']].forEach(function (pair) {
            if (!shown[pair[0]].length) {
                return;
            }

            var side = el('figure');
            side.appendChild(el('figcaption', null, pair[1]));
            var row = el('div', 'proof-shots');
            shown[pair[0]].forEach(function (picture) {
                var address = W.base + '/api/changes/' + changeId + '/proof/' + proof.id + '/picture?name=';
                var words = pair[1] + ', on a ' + (picture.view === 'phone' ? 'phone' : 'computer');
                var press = el('button', 'im-photo ' + picture.view);
                var image = document.createElement('img');
                press.type = 'button';
                press.setAttribute('aria-label', words + '. Show it larger');
                image.src = address + encodeURIComponent(picture.name);
                image.alt = '';
                image.loading = 'lazy';
                press.appendChild(image);
                press.addEventListener('click', function () { W.showPicture(address + encodeURIComponent(picture.full || picture.name), words); });
                row.appendChild(press);
            });
            side.appendChild(row);
            box.appendChild(side);
        });

        return box;
    }

    function detail(changeId, proof, live, again) {
        var box = el('div', 'proof-detail');
        var result = proof.result;

        if (proof.state !== 'done' || !result) {
            box.appendChild(el('p', null, proof.error || 'It stopped before it was done.'));
        } else {
            if (result.line) {
                box.appendChild(el('p', 'proof-said', result.line));
            }

            var list = el('ul', 'proof-parts');
            PARTS.forEach(function (part) {
                var said = result[part[0]];

                // The line under the pictures says what was not looked at: once is enough.
                if (part[0] === 'looks' && said === 'unsure' && result.why) {
                    return;
                }

                var item = el('li', GOOD[said] ? 'good' : 'look');
                item.appendChild(W.icon(GOOD[said] ? 'check' : 'alert'));
                item.appendChild(el('span', null, part[1][said]));
                list.appendChild(item);
            });
            box.appendChild(list);
            result.points.forEach(function (point) {
                var one = el('div', 'proof-point ' + point.severity);
                one.appendChild(el('p', null, point.text));

                if (point.where) {
                    one.appendChild(el('p', 'proof-where', point.where));
                }

                // What the button below asks for, in the words it uses.
                if (point.fix && point.fix !== point.text) {
                    one.appendChild(el('p', 'proof-where', 'To put it right: ' + point.fix));
                }

                box.appendChild(one);
            });

            var shots = pictures(changeId, proof);

            if (shots) {
                box.appendChild(shots);
            }

            if (result.why) {
                box.appendChild(el('p', 'proof-where', result.why));
            }

            var more = result.seen.concat(result.security ? [result.security] : []);

            if (more.length) {
                var fold = el('details', 'proof-more');
                fold.appendChild(el('summary', null, 'What it looked at'));
                var seen = el('ul');
                more.forEach(function (words) { seen.appendChild(el('li', null, words)); });
                fold.appendChild(seen);
                box.appendChild(fold);
            }
        }

        var row = el('div', 'card-actions');

        if (result && result.points.length && !proof.stale && proof.can_ask) {
            row.appendChild(W.button(result.points.length > 1 ? 'Fix these' : 'Fix it', '', function () {
                W.revise((live ? 'You checked what was just published. Please put this right:\n' : 'You checked this draft. Please put this right in it:\n')
                    + result.points.map(function (point) { return '- ' + (point.fix || point.text); }).join('\n'));
            }));
        }

        if (proof.can_ask) {
            var press = W.button('Check again', 'quiet', function () {
                press.disabled = true;
                press.setAttribute('aria-busy', 'true');
                again();
            });
            row.appendChild(press);
        }

        if (row.childNodes.length) {
            box.appendChild(row);
        }

        return box;
    }

    /* --------------------------------------------- before and after, in one picture -- */

    // wgl:changed-part:start
    /*
     * The part of the page that changed, as shares of the picture's width: { x, y, w } and its height
     * is w * 9 / 16. From two small copies of the whole page, wide pixels across, as RGBA bytes.
     * Null when nothing a person can see is different.
     */
    function changedPart(one, two, wide) {
        var both = Math.floor(Math.min(one.length, two.length) / 4 / wide);
        var rows = Math.floor(Math.max(one.length, two.length) / 4 / wide);
        var most = Math.floor(wide * 9 / 16);
        var top = -1;
        var last = -1;
        var left = wide;
        var right = -1;

        for (var y = 0; y < rows && (top < 0 || y < top + most); y++) {
            for (var x = 0; x < wide; x++) {
                var at = (y * wide + x) * 4;

                // A page that grew or shrank at its foot changed there. A row or two is rounding.
                if (y >= both ? rows - both > 2 : Math.abs(one[at] - two[at]) + Math.abs(one[at + 1] - two[at + 1]) + Math.abs(one[at + 2] - two[at + 2]) > 60) {
                    top = top < 0 ? y : top;
                    last = y;
                    left = Math.min(left, x);
                    right = Math.max(right, x);
                }
            }
        }

        if (top < 0) {
            return null;
        }

        // Never closer than half the page, with room before it: words often begin alike in both, and
        // what they begin with belongs in the picture.
        var room = wide * 0.2;
        var w = Math.min(wide, Math.max(wide / 2, (right - left + 1) + room * 1.3, (last - top + 1) * 1.3 * 16 / 9));
        var h = w * 9 / 16;
        var from = Math.max(0, Math.min(wide - w, left - Math.max(room, (w - (right - left + 1)) / 2)));
        var down = Math.max(0, Math.min(rows - h, (top + last + 1) / 2 - h / 2));

        return { x: from / wide, y: down / wide, w: w / wide, left: Math.max(0, (left - from) / w) };
    }
    // wgl:changed-part:end

    function picture(address) {
        return new Promise(function (resolve, reject) {
            var image = new Image();
            image.onload = function () { resolve(image); };
            image.onerror = reject;
            image.alt = '';
            image.src = address;
        });
    }

    function pixels(image, wide) {
        var canvas = document.createElement('canvas');
        canvas.width = wide;
        canvas.height = Math.max(1, Math.round(image.naturalHeight * wide / image.naturalWidth));
        var on = canvas.getContext('2d', { willReadFrequently: true });
        on.drawImage(image, 0, 0, canvas.width, canvas.height);

        return on.getImageData(0, 0, canvas.width, canvas.height).data;
    }

    // Fills `box` with the two pictures and the line between them. `fit` places a picture in it,
    // `words` are the captions, and the line comes to rest at `rest` hundredths from the left.
    function slider(box, both, words, fit, rest) {
        both.forEach(function (image, i) {
            var side = el('div', 'compare-side ' + (i ? 'after' : 'before'));
            fit(image);
            side.appendChild(image);
            box.appendChild(side);
        });
        var line = el('span', 'compare-line');
        var grip = el('span', 'compare-grip');
        grip.appendChild(W.icon('swap'));
        line.appendChild(grip);
        box.appendChild(line);
        var range = document.createElement('input');
        range.type = 'range';
        range.min = '0';
        range.max = '100';
        range.setAttribute('aria-label', 'Before and after: how much of the old page is shown');
        box.appendChild(range);

        function put(at) {
            range.value = String(at);
            range.setAttribute('aria-valuetext', at < 1 ? 'Only the draft' : at > 99 ? 'Only the page as it is now' : Math.round(at) + '% the page as it is now');
            box.style.setProperty('--at', at + '%');
            words[0].classList.toggle('off', at < 26);
            words[1].classList.toggle('off', at > 78);
        }

        range.addEventListener('input', function () {
            box.classList.add('held');
            put(Number(range.value));
        });

        // The old page first, then the line is drawn aside to just before the part that changed.
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            put(rest);

            return range;
        }

        put(100);
        window.setTimeout(function () {
            if (!box.classList.contains('held')) {
                put(rest);
            }
        }, 700);

        return range;
    }

    /*
     * The same two pictures, large: the whole width of the page, scrolled to the part that changed.
     * On the website the window goes to the middle of the page for it (dock.js). The buttons under
     * it are those of the draft: pressing one there is pressing it here.
     */
    var closeLarge = null;

    function showLarge(both, part, opener) {
        if (closeLarge) {
            return;
        }

        var root = document.documentElement;
        var box = el('div', 'compare-large');
        var stage = el('div', 'large-stage');
        var fig = el('div', 'compare large');
        var words = el('div', 'large-words');
        var bar = el('div', 'large-bar');
        var said = el('div', 'large-said');
        var name = document.getElementById('review-title');
        var tall = Math.max(both[0].naturalHeight / both[0].naturalWidth, both[1].naturalHeight / both[1].naturalWidth);
        // A phone is too narrow for the whole width of a computer's page: it gets the part that changed.
        var narrow = window.innerWidth <= 700 && window.screen.width <= 700;
        var wide = narrow ? part.w : 1;
        var moved = false;
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-label', 'Before and after, large');
        words.setAttribute('aria-hidden', 'true');
        words.appendChild(el('span', '', 'Before'));
        words.appendChild(el('span', '', 'After'));
        fig.style.aspectRatio = wide + ' / ' + tall;
        // It can be scrolled with the keyboard too.
        stage.tabIndex = 0;
        stage.setAttribute('role', 'region');
        stage.setAttribute('aria-label', 'The page, before and after');
        stage.appendChild(fig);
        said.appendChild(el('strong', null, name ? name.textContent : 'Your draft'));
        said.appendChild(el('span', null, 'Visitors cannot see this draft.'));
        bar.appendChild(said);

        function place() {
            // To the middle of what changed, until the person scrolls.
            if (!moved) {
                stage.scrollTop = (part.y + part.w * 9 / 32) / wide * stage.clientWidth - stage.clientHeight / 2;
            }
        }

        var follows = window.ResizeObserver ? new ResizeObserver(place) : null;

        function away(event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close();
            } else if (event.key === 'Tab') {
                // What is behind it cannot be seen, so Tab stays here.
                var stops = Array.prototype.filter.call(box.querySelectorAll('.large-stage, button, input'), function (one) { return !one.disabled; });
                var at = stops.indexOf(document.activeElement);

                if (event.shiftKey ? at <= 0 : at < 0 || at === stops.length - 1) {
                    event.preventDefault();
                    stops[event.shiftKey ? stops.length - 1 : 0].focus();
                }
            } else {
                // The keys of the review (J, K, W) are for what is behind. What scrolls still scrolls.
                moved = moved || document.activeElement === stage;
                event.stopPropagation();
            }
        }

        function close(told) {
            if (!closeLarge) {
                return;
            }

            closeLarge = null;
            root.classList.remove('is-large');
            document.removeEventListener('keydown', away, true);
            changes.disconnect();

            if (follows) {
                follows.disconnect();
            }

            box.remove();

            if (told !== true) {
                W.toPage('large', { on: false });
            }

            if (opener.isConnected) {
                opener.focus({ preventScroll: true });
            }
        }

        bar.appendChild(W.button('Smaller', 'quiet', function () { close(); }));
        var pairs = Array.prototype.filter.call(document.querySelectorAll('#review .review-decide > button'), function (real) {
            return !real.hidden;
        }).map(function (real) {
            var copy = W.button(real.textContent, real.classList.contains('btn-primary') ? 'primary' : '', function () {
                close();

                // Another draft may have come in its place: only the button that is there is pressed.
                if (real.isConnected && !real.hidden && !real.disabled) {
                    real.click();
                }
            });
            bar.appendChild(copy);

            return { real: real, copy: copy };
        });

        // The review behind it can change: a tick is asked for, a check ends, another draft opens.
        function keepUp() {
            if (!pairs.every(function (pair) { return pair.real.isConnected && !pair.real.hidden; }) || !opener.isConnected) {
                close();

                return;
            }

            pairs.forEach(function (pair) {
                pair.copy.disabled = pair.real.disabled;
                pair.copy.title = pair.real.disabled ? 'Look at the draft first: something there needs your answer.' : '';
            });
        }

        var changes = new MutationObserver(keepUp);
        box.appendChild(stage);
        box.appendChild(words);
        box.appendChild(bar);
        document.body.appendChild(box);
        closeLarge = close;
        root.classList.add('is-large');
        keepUp();
        changes.observe(document.getElementById('review'), { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled', 'hidden'] });
        ['wheel', 'touchmove', 'pointerdown'].forEach(function (type) {
            stage.addEventListener(type, function () { moved = true; }, { passive: true });
        });
        document.addEventListener('keydown', away, true);
        var range = slider(fig, both.map(function (image) {
            var copy = new Image();
            copy.alt = '';
            copy.src = image.src;

            return copy;
        }), words.childNodes, function (image) {
            image.style.width = 100 / wide + '%';
            image.style.left = -100 * (narrow ? part.x : 0) / wide + '%';
            image.style.top = '0';
        }, narrow ? 7 : Math.max(4, Math.min(60, Math.round((part.x + part.left * part.w) * 100) - 3)));

        if (follows) {
            follows.observe(stage);
        }

        place();
        W.toPage('large', { on: true });
        range.focus({ preventScroll: true });
    }

    // The page behind was pressed, or the window was closed.
    W.onPage('large-closed', function () {
        if (closeLarge) {
            closeLarge(true);
        }
    });

    // Both pictures are of a computer's page, taken a moment apart. Fills `box`, answers false when
    // nothing a person can see is different, and fails when a picture cannot be fetched.
    function drawCompare(box, changeId, proofId) {
        var address = W.base + '/api/changes/' + changeId + '/proof/' + proofId + '/picture?name=';

        return Promise.all(['before', 'after'].map(function (side) { return picture(address + side + '-desktop-full.jpg'); })).then(function (both) {
            // Wide enough for one changed word in a paragraph to show.
            var part = both[0].naturalWidth === both[1].naturalWidth ? changedPart(pixels(both[0], 360), pixels(both[1], 360), 360) : null;

            if (!part) {
                return false;
            }

            box.className = 'compare';
            box.textContent = '';
            box.previousSibling.classList.remove('waiting');
            slider(box, both, box.previousSibling.childNodes, function (image) {
                image.style.width = 100 / part.w + '%';
                image.style.left = -100 * part.x / part.w + '%';
                image.style.top = -100 * part.y / (part.w * 9 / 16) + '%';
            }, Math.max(7, Math.min(40, Math.round(part.left * 100) - 4)));
            var larger = el('button', 'see-large');
            larger.type = 'button';
            larger.appendChild(W.icon('expand'));
            larger.appendChild(el('span', null, 'See it large'));
            larger.addEventListener('click', function () { showLarge(both, part, larger); });
            box.appendChild(larger);

            return true;
        });
    }

    // One line in `slot`, for a draft or for what is live, that follows the check while it runs.
    function follow(changeId, kind, slot, seen) {
        var fold = el('details', 'checked-fold proof-fold');
        var opened = false;
        var timer = 0;
        var missed = 0;
        var shown = null;
        var shownOf = 0;
        // The state of the check when its pictures were last asked for; 'drawn' once there is an answer.
        var tried = '';
        var waitingFig = null;
        fold.hidden = true;
        slot.appendChild(fold);

        // The pictures are there before the reading is done. One that cannot be shown leaves no gap,
        // and is asked for once more when the reading is done.
        function compare(proof) {
            var taking = proof.state === 'running' && proof.step === 'look';
            var none = !seen || kind !== 'draft' || proof.state === 'waiting' || proof.stale || (proof.state !== 'running' && proof.state !== 'done');

            // Pictures of an earlier draft never stand over a newer one.
            if (shown && (none || shownOf !== proof.id)) {
                shown.remove();
                shown = null;
            }

            if (none) {
                shownOf = 0;

                return;
            }

            if (shownOf !== proof.id) {
                shownOf = proof.id;
                tried = '';
                // The picture is the first thing in the draft: what it says comes under it.
                shown = el('div', 'compare-fig');
                var words = el('div', 'compare-words waiting');
                words.setAttribute('aria-hidden', 'true');
                words.appendChild(el('span', '', 'Before'));
                words.appendChild(el('span', '', 'After'));
                shown.appendChild(words);
                shown.appendChild(el('div', 'compare waiting', 'Taking pictures of your draft'));
                seen.appendChild(shown);
            }

            if (taking || tried === 'drawn' || tried === proof.state) {
                return;
            }

            tried = proof.state;
            var fig = shown || waitingFig;
            waitingFig = fig;
            drawCompare(fig.lastChild, changeId, proof.id).then(function (drawn) {
                if (shownOf !== proof.id || waitingFig !== fig) {
                    return;
                }

                tried = 'drawn';

                if (!drawn) {
                    fig.remove();
                    shown = null;
                } else if (!shown) {
                    seen.appendChild(fig);
                    shown = fig;
                }
            }, function () {
                if (shown === fig && tried !== 'drawn') {
                    fig.remove();
                    shown = null;
                }
            });
        }

        fold.addEventListener('toggle', function () { opened = fold.open; });

        function draw(proof) {
            var live = kind === 'live';
            var said = lineOf(proof, live);
            var running = atWork(proof);
            var head = el('summary', 'checked-head ' + (said.tone || ''));
            head.appendChild(said.mark === 'spinner' ? el('span', 'spinner') : W.icon(said.mark));
            head.appendChild(el('span', 'checked-words', said.words));
            fold.textContent = '';
            fold.className = 'checked-fold proof-fold' + (running ? ' running' : '');
            fold.appendChild(head);
            fold.appendChild(running ? el('p', 'proof-detail', live ? 'You can carry on: this line changes when it is done.' : 'You can publish now or wait for this.')
                : detail(changeId, proof, live, function () { ask('POST'); }));
            // What needs an eye is open; what is fine is one line.
            fold.open = opened || (!running && !!proof.result && proof.result.verdict === 'problem');
            fold.hidden = false;
        }

        // Looks again in a moment, for as long as the line is on the screen. One timer at a time.
        function later(wait) {
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                if (slot.isConnected) {
                    ask();
                }
            }, wait);
        }

        function ask(method) {
            window.clearTimeout(timer);
            W.api('/api/changes/' + changeId + '/proof', method ? { method: method, body: {} } : undefined).then(function (data) {
                var proof = data[kind];

                if (!slot.isConnected || !proof) {
                    return;
                }

                missed = 0;
                draw(proof);
                compare(proof);

                if (atWork(proof)) {
                    later(WAIT);
                }
            }, function (error) {
                if (!slot.isConnected) {
                    return;
                }

                // The person pressed "Check again" and is owed an answer. A look that failed by itself
                // is tried again, less and less often, and the draft stands without it.
                if (method) {
                    var said = fold.querySelector('.im-wrong') || fold.appendChild(el('p', 'im-wrong'));
                    said.setAttribute('role', 'alert');
                    W.setText(said, error.message);
                    Array.prototype.forEach.call(fold.querySelectorAll('button[aria-busy]'), function (one) {
                        one.disabled = false;
                        one.removeAttribute('aria-busy');
                    });
                } else if (++missed <= 8 && !fold.hidden) {
                    later(WAIT * Math.pow(2, Math.min(missed, 5)));
                } else if (!fold.hidden) {
                    draw({ state: 'failed', step: '', error: 'The answer could not be fetched: ' + error.message, result: null, can_ask: true });
                }
            });
        }

        ask();
    }

    W.register({
        onReview: function (r) {
            follow(r.id, r.change && r.change.status === 'applied' ? 'live' : 'draft', r.slot, r.seen);
        },
        onPublished: function (change, row) {
            if (!change || !change.id || !row) {
                return;
            }

            var slot = el('div', 'proof-live');
            (row.querySelector('.msg-body') || row).appendChild(slot);
            follow(change.id, 'live', slot);
        }
    });

    /* --------------------------------------------- what needs the person, in History -- */

    var pane = document.getElementById('pane-history');
    var glance = document.getElementById('history-glance');

    if (!pane || !glance) {
        return;
    }

    var needs = el('div', 'needs-you');
    needs.hidden = true;
    pane.insertBefore(needs, glance);

    // Drafts that wait are listed in History already; this is what is not.
    function drawNeeds(items) {
        items = items.filter(function (item) { return item.kind !== 'waiting' && item.kind !== 'trial' && item.kind !== 'undo_later'; });
        needs.textContent = '';
        needs.hidden = !items.length;

        if (!items.length) {
            return;
        }

        needs.appendChild(el('p', 'group-label', 'Needs you'));
        items.forEach(function (item) {
            var row = el(item.change_id ? 'button' : 'div', 'needs-row');
            row.appendChild(el('b', null, item.title));
            row.appendChild(el('span', null, item.text));

            if (item.change_id) {
                row.type = 'button';
                row.addEventListener('click', function () { W.openChange(item.change_id); });
            }

            needs.appendChild(row);
        });
    }

    function readNeeds() {
        W.api('/api/site/attention').then(function (data) { drawNeeds(data.items || []); }, function () { /* History shows without it */ });
    }

    W.register({ onChanges: readNeeds });
}());
