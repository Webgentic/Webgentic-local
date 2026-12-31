    /* In this part: Where the window stands and how big it is: dragged, made bigger or smaller, put at a side. */
    /* --------------------------------------------------------- where it stands -- */

    // wgl:place:start
    /*
     * The window stands in a corner, at one side over the full height, or where somebody dragged
     * it. It is as tall as what is in it until somebody gives it a height. A phone has one place
     * for it, and only the height is theirs.
     *
     * The place is kept in this site's own storage, so every page opens it there. Any script of the
     * site can write to that storage: each value read from it is checked, and whatever it says, the
     * window is whole on the screen.
     */
    var KEY_PLACE = 'webgentic-dock-place';
    var MIN_WIDTH = 360;
    var MAX_WIDTH = 900;
    var SMALL_WIDTH = 372;
    var SMALL_HIGH = 500;
    var MIN_HIGH = 300;
    // A pointer this near to the left or right edge of the browser's window puts it at that side.
    var NEAR = 28;
    // A window let go this near to a corner at the foot of the page is in that corner.
    var NEAR_CORNER = 48;

    function within(value, least, most, other) {
        value = typeof value === 'number' ? Math.round(value) : NaN;

        return isFinite(value) ? Math.max(least, Math.min(most, value)) : other;
    }

    // `x` and `y` are how far a window that was dragged is from the side and the end it is nearest
    // to, so that it keeps its place there when the browser's window changes. `high` 0 is as tall
    // as what is in it.
    function readPlace(text) {
        var kept = null;

        try {
            kept = JSON.parse(text || '{}');
        } catch (e) { /* not ours, or cut short: the corner */ }

        kept = kept && typeof kept === 'object' ? kept : {};

        return {
            at: kept.at === 'side' || kept.at === 'free' ? kept.at : 'corner',
            side: kept.side === 'left' ? 'left' : 'right',
            end: kept.end === 'top' ? 'top' : 'bottom',
            x: within(kept.x, GAP, 9999, GAP),
            y: within(kept.y, GAP, 9999, GAP),
            wide: within(kept.wide, MIN_WIDTH, MAX_WIDTH, kept.small === true ? SMALL_WIDTH : WIDTH),
            high: within(kept.high, 0, 9999, 0),
            small: kept.small === true
        };
    }

    // At a side the page keeps 320 pixels of its own, the least a website is made for.
    function mostWide(where, roomWide) {
        return Math.max(MIN_WIDTH, roomWide - 2 * GAP - (where.at === 'side' ? 320 : 0));
    }

    // The box of the window for a place, in a browser window of this size. Always whole in it.
    function boxFor(where, tallNow, roomWide, roomHigh) {
        var full = roomHigh - 2 * GAP;
        var beside = where.at === 'side';
        var wide = Math.min(where.wide, mostWide(where, roomWide));
        var high = beside ? full : Math.min(full, where.high && !where.small ? Math.max(MIN_HIGH, where.high) : Math.min(where.small ? SMALL_HIGH : MOST_TALL, tallNow));
        var x = where.at === 'free' ? where.x : GAP;
        var y = where.at === 'free' ? where.y : GAP;

        return {
            x: Math.max(GAP, Math.min(roomWide - GAP - wide, where.side === 'left' ? x : roomWide - x - wide)),
            y: Math.max(GAP, Math.min(roomHigh - GAP - high, where.end === 'top' && !beside ? y : roomHigh - y - high)),
            wide: wide,
            high: high
        };
    }
    // wgl:place:end

    var place = readPlace(read('local', KEY_PLACE));
    // Given on a phone, for as long as the window is open.
    var phoneHigh = 0;

    function onPhone() {
        return window.innerWidth <= 700;
    }

    // The room there is, without the page's own scroll bar: what `fixed` is measured in.
    function room() {
        return { wide: veil.offsetWidth || window.innerWidth, high: veil.offsetHeight || window.innerHeight };
    }

    // The interface says how tall what it shows is, and the window springs to that. No less than a
    // line and its buttons.
    var LEAST_TALL = 76;
    var MOST_TALL = 820;
    var tall = 0;

    // The tallest it makes itself here.
    function mostTall() {
        return Math.min(place.small && !onPhone() ? SMALL_HIGH : MOST_TALL, window.innerHeight - (onPhone() ? 28 : 2 * GAP));
    }

    // How tall it opens, and stays while a screen of its own is shown: most of the browser's window.
    function openTall() {
        return onPhone() || place.small ? 0 : Math.min(mostTall(), Math.max(600, Math.round(window.innerHeight * .8)));
    }

    // Its height does not follow what is in it.
    function steady() {
        return onPhone() ? phoneHigh > 0 : place.at === 'side' || (place.high > 0 && !place.small);
    }

    function shape() {
        var here = room();

        return boxFor(place, tall || openTall() || 480, here.wide, here.high);
    }

    function draw() {
        var phone = onPhone();
        var here = room();
        var at = shape();
        var style = panel.style;
        // The button, its bubble and the bars on the page go by this.
        host.setAttribute('data-side', place.side);
        panel.classList.toggle('side', !phone && place.at === 'side');
        panel.classList.toggle('free', !phone && place.at === 'free');
        mover.setAttribute('aria-label', phone ? 'Height of the window. The up and down arrow keys change it, Enter puts it back.'
            : 'Move the window. Arrow keys move it, Shift and an arrow key change its size, Enter puts it back in the corner.');
        // On a phone the styles place it: only the height is set here.
        style.width = phone ? '' : at.wide + 'px';
        style.setProperty('--tall', (phone ? phoneHigh || tall || 480 : at.high) + 'px');
        style.setProperty('--most', steady() ? '9999px' : MOST_TALL + 'px');
        style.setProperty('--right', here.wide - at.x - at.wide + 'px');
        style.setProperty('--bottom', here.high - at.y - at.high + 'px');
        // A report opens to the right of a window at the left, and to the left of any other.
        style.setProperty('--report-right', (place.side === 'left' && window.innerWidth >= 1180 ? here.wide - GAP - Math.min(1180, window.innerWidth - 120) : GAP) + 'px');
        // Where it steps to while somebody points at the page.
        style.setProperty('--away', (place.side === 'left' ? -at.x - at.wide - GAP : here.wide - at.x + GAP) + 'px');
    }

    function setTall(px) {
        px = Math.round(Number(px));

        if (!isFinite(px) || px < LEAST_TALL || px > 20000 || px === tall) {
            return;
        }

        tall = px;
        draw();
        write('session', KEY_TALL, String(tall));
    }

    // After every change of place: the window, the page beside it, the bar, and the interface.
    function placed(keep) {
        draw();
        applyLayout();
        pushPage();
        fitBar();
        sendLayout();

        if (keep) {
            write('local', KEY_PLACE, JSON.stringify(place));
            window.setTimeout(placeMarks, 60);
        }
    }

    // At a side, as wide as it is now. A small window becomes as wide as it opens.
    function atSide(side) {
        return { at: 'side', side: side, end: 'bottom', x: GAP, y: GAP, wide: place.small ? Math.max(WIDTH, place.wide) : place.wide, high: 0, small: false };
    }

    // One of the four places that have a button.
    function setPlace(to) {
        if (['left', 'right', 'corner', 'small'].indexOf(to) === -1) {
            return;
        }

        place = to === 'left' || to === 'right' ? atSide(to) : {
            at: 'corner', side: 'right', end: 'bottom', x: GAP, y: GAP, wide: to === 'small' ? SMALL_WIDTH : WIDTH, high: 0, small: to === 'small'
        };
        placed(true);
    }

    // As it was before anybody moved it. On a phone only the height can be changed, and the place it has on a wider screen is kept.
    function putBack() {
        if (onPhone()) {
            phoneHigh = 0;
            placed(false);
        } else {
            setPlace('corner');
        }
    }

    // Puts the window's box where it was dragged to, measured from the side and end it has now.
    function standAt(x, y, wide, high) {
        var here = room();
        place.at = 'free';
        place.x = Math.round(place.side === 'left' ? x : here.wide - x - wide);
        place.y = Math.round(place.end === 'top' ? y : here.high - y - high);
    }

    // From here on it is measured from the side and the end it is nearest to. A window that was
    // moved close to a corner at the foot of the page is put in it; one that changed its size is not.
    function nearest(wasMoved) {
        var here = room();
        var at = shape();
        place.side = at.x + at.wide / 2 < here.wide / 2 ? 'left' : 'right';
        place.end = at.y < here.high - at.y - at.high ? 'top' : 'bottom';

        if (wasMoved && at.high + at.y >= here.high - NEAR_CORNER && (at.x <= NEAR_CORNER || at.x + at.wide >= here.wide - NEAR_CORNER)) {
            place.at = 'corner';
            place.end = 'bottom';
        } else {
            standAt(at.x, at.y, at.wide, at.high);
        }
    }

    // It is dragged by the free part of its head. The head is in the frame, on another origin,
    // which says where nothing in it can be pressed ('grab').
    var mover = document.createElement('div');
    mover.className = 'mover';
    mover.hidden = true;
    mover.tabIndex = 0;
    mover.title = 'Drag to move. Double-click to put it back in the corner.';
    mover.setAttribute('role', 'button');
    panel.appendChild(mover);

    function setGrab(data) {
        var at = ['left', 'top', 'width', 'height'].map(function (name) { return within(data[name], 0, 9999, 0); });
        mover.hidden = at[2] < 24 || at[3] < 16;
        mover.style.cssText = 'left:' + at[0] + 'px;top:' + at[1] + 'px;width:' + at[2] + 'px;height:' + at[3] + 'px';
    }

    // What shows that it can be moved: a short line at the top, which takes hold of it too.
    var grip = document.createElement('div');
    grip.className = 'grip';
    grip.setAttribute('aria-hidden', 'true');
    panel.appendChild(grip);

    // Where it would go when it is let go at the side.
    var zone = document.createElement('div');
    zone.className = 'zone';

    /*
     * Follows a pointer from the press to where it is let go. `start` answers what to do on the
     * way: { move(dx, dy, event), done(event) }, or nothing when there is nothing to drag.
     */
    var held = false;

    function follow(node, start) {
        node.addEventListener('pointerdown', function (event) {
            // One pointer at a time: a second finger changes nothing.
            var hand = event.button === 0 && !held ? start(event) : null;

            if (!hand) {
                return;
            }

            var moved = false;

            function onMove(now) {
                // The button was let go outside the browser's window, and no pointerup came.
                if (now.buttons === 0) {
                    onEnd(now);

                    return;
                }

                var dx = now.clientX - event.clientX;
                var dy = now.clientY - event.clientY;

                // Up to 5 pixels is a press and not a drag.
                if (now.pointerId === event.pointerId && (moved || Math.abs(dx) + Math.abs(dy) > 5)) {
                    moved = true;
                    hand.move(dx, dy, now);
                }
            }

            function onEnd(now) {
                if (now.pointerId !== event.pointerId) {
                    return;
                }

                ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(function (name) { node.removeEventListener(name, onEnd); });
                node.removeEventListener('pointermove', onMove);
                held = false;

                if (node.hasPointerCapture(event.pointerId)) {
                    node.releasePointerCapture(event.pointerId);
                }

                if (moved) {
                    hand.done(now);
                } else {
                    // The browser's window may have changed its size in the meantime.
                    placed(false);
                }
            }

            event.preventDefault();
            node.setPointerCapture(event.pointerId);
            held = true;
            // The frame hears nothing of a press here: an open menu closes, as for any press outside it.
            send('held');
            node.addEventListener('pointermove', onMove);
            ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(function (name) { node.addEventListener(name, onEnd); });
        });
    }

    function holding(on, how) {
        panel.classList.toggle('sizing', on);
        panel.classList.toggle('moving', on && how === 'move');
    }

    function moveWindow(event) {
        var from = shape();
        // The same spot of the head stays under the pointer when the window changes its width on leaving a side.
        var part = (event.clientX - from.x) / from.wide;
        var phoneFrom = onPhone() ? panel.offsetHeight : 0;
        var wasAt = place.at;
        // The side it goes to when it is let go here.
        var snap = '';

        return {
            move: function (dx, dy, now) {
                holding(true, 'move');

                if (phoneFrom) {
                    setPhoneHigh(phoneFrom - dy);

                    return;
                }

                if (wasAt !== 'free') {
                    wasAt = 'free';
                    place.at = 'free';
                    placed(false);
                }

                var at = shape();
                standAt(Math.max(GAP, now.clientX - part * at.wide), Math.max(GAP, from.y + dy), at.wide, at.high);
                draw();
                var here = room();
                snap = now.clientX <= NEAR ? 'left' : now.clientX >= here.wide - NEAR ? 'right' : '';
                zone.className = 'zone' + (snap && ' on ' + snap);
                zone.style.width = boxFor(atSide(snap), 0, here.wide, here.high).wide + 'px';
            },
            done: function (now) {
                holding(false);
                zone.className = 'zone';

                if (phoneFrom) {
                    placed(false);
                } else if (snap && now.type !== 'pointercancel') {
                    setPlace(snap);
                } else {
                    nearest(true);
                    placed(true);
                }
            }
        };
    }

    [mover, grip].forEach(function (node) {
        follow(node, moveWindow);
        node.addEventListener('dblclick', putBack);
    });
    mover.addEventListener('keydown', function (event) {
        var way = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[event.key];

        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            putBack();
        } else if (way && (way[1] || !onPhone())) {
            event.preventDefault();
            var at = shape();

            if (onPhone()) {
                setPhoneHigh(panel.offsetHeight - 24 * way[1]);
            } else if (event.shiftKey) {
                sizeTo(at.wide + 24 * way[0], way[1] ? at.high - 24 * way[1] : 0);
            } else {
                standAt(at.x + 24 * way[0], at.y + 24 * way[1], at.wide, at.high);
                // Measured again from where it is, so that a press past the edge of the screen counts for nothing.
                nearest(false);
            }

            placed(!onPhone());
        }
    });

    function setPhoneHigh(high) {
        phoneHigh = Math.max(MIN_HIGH, Math.min(window.innerHeight - 28, high));
        draw();
    }

    // A size somebody gave it. `high` 0 leaves the height as it is, and at a side it is always the full height.
    function sizeTo(wide, high) {
        place.wide = Math.max(MIN_WIDTH, Math.min(MAX_WIDTH, Math.round(wide)));

        if (high && place.at !== 'side') {
            place.high = Math.max(MIN_HIGH, Math.min(room().high - 2 * GAP, Math.round(high)));
            place.small = false;
        }
    }

    // The edges, by the points of the compass. The one across from it stays where it is.
    ['n', 'e', 's', 'w', 'ne', 'se', 'sw', 'nw'].forEach(function (way) {
        var edge = document.createElement('div');
        edge.className = 'edge ' + way;
        edge.setAttribute('aria-hidden', 'true');
        panel.appendChild(edge);
        follow(edge, function () {
            var from = shape();
            var fromLeft = /w/.test(way);
            var fromTop = /n/.test(way);
            var changesWide = /[ew]/.test(way);
            var changesHigh = /[ns]/.test(way);
            // Pulled at the edges that face the page, a window in the corner stays in the corner.
            var stays = place.at !== 'free' && !/s/.test(way) && (!changesWide || fromLeft === (place.side === 'right'));

            return {
                move: function (dx, dy) {
                    holding(true);
                    edge.classList.add('held');
                    var most = Math.min(MAX_WIDTH, mostWide(place, room().wide), fromLeft ? from.x + from.wide - GAP : room().wide - GAP - from.x);
                    var wide = changesWide ? Math.max(MIN_WIDTH, Math.min(most, from.wide + (fromLeft ? -dx : dx))) : from.wide;
                    var mostHigh = fromTop ? from.y + from.high - GAP : room().high - GAP - from.y;
                    var high = changesHigh ? Math.max(MIN_HIGH, Math.min(mostHigh, from.high + (fromTop ? -dy : dy))) : 0;
                    sizeTo(wide, high);

                    if (!stays && place.at !== 'side') {
                        var now = high || shape().high;
                        standAt(fromLeft ? from.x + from.wide - wide : from.x, fromTop ? from.y + from.high - now : from.y, wide, now);
                    }

                    draw();
                    pushPage();
                    fitBar();
                },
                done: function () {
                    holding(false);
                    edge.classList.remove('held');

                    if (place.at === 'free') {
                        nearest(false);
                    }

                    placed(true);
                }
            };
        });
    });

    // The closed button is dragged to the other side, and the window opens there.
    var launchMoved = false;

    follow(launch, function () {
        return {
            move: function (dx, dy) {
                launchMoved = true;
                launch.style.transform = 'translate(' + dx + 'px,' + dy + 'px)';
            },
            done: function (now) {
                launch.style.transform = '';
                var side = now.clientX < room().wide / 2 ? 'left' : 'right';

                if (side !== place.side && now.type !== 'pointercancel') {
                    place.side = side;
                    place.at = place.at === 'side' ? 'side' : 'corner';
                    place.end = 'bottom';
                    placed(true);
                } else {
                    placed(false);
                }

                // The press that ends a drag opens nothing.
                window.setTimeout(function () { launchMoved = false; }, 0);
            }
        };
    });

    setTall(read('session', KEY_TALL) || 0);

