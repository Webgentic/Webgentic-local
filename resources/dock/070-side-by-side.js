    /* In this part: Showing a place on the page, and the window beside the page. */
    /* ---- show a place ---- */

    function markPlace(el) {
        // The place is brought to the middle of the screen, or as near to it as the page's ends allow.
        // Where the window would lie over it there, the window is closed, so that the place is seen.
        var at = el.getBoundingClientRect();
        var over = panel.getBoundingClientRect();
        var below = Math.max(0, (document.scrollingElement || document.documentElement).scrollHeight - window.innerHeight - window.pageYOffset);
        var by = Math.max(-window.pageYOffset, Math.min(below, at.top + at.height / 2 - window.innerHeight / 2));

        if (panel.classList.contains('open') && at.right > over.left && at.left < over.right && at.bottom - by > over.top && at.top - by < over.bottom) {
            setOpen(false);
        }

        if (!document.getElementById('webgentic-spot-style')) {
            var look = document.createElement('style');
            look.id = 'webgentic-spot-style';
            look.textContent = '.webgentic-spot-mark{outline:4px solid #e11d48 !important;outline-offset:4px !important}';
            (document.head || document.documentElement).appendChild(look);
        }

        if (markedEl) {
            markedEl.classList.remove('webgentic-spot-mark');
        }

        window.clearTimeout(markTimer);
        var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        el.scrollIntoView({ behavior: calm ? 'auto' : 'smooth', block: 'center' });
        el.classList.add('webgentic-spot-mark');
        markedEl = el;
        markTimer = window.setTimeout(function () {
            el.classList.remove('webgentic-spot-mark');

            if (markedEl === el) {
                markedEl = null;
            }
        }, 4000);
    }

    // Alt+W opens or closes the drawer from anywhere on the page (the drawer has the same key).
    document.addEventListener('keydown', function (event) {
        if (mirror) {
            return;
        }

        if (event.key === 'Escape' && device.classList.contains('on')) {
            event.preventDefault();
            closeDevice();

            return;
        }

        if (!unanswered() && event.altKey && !event.ctrlKey && !event.metaKey && event.code === 'KeyW') {
            event.preventDefault();
            setOpen(!panel.classList.contains('open'));
        }
    });

    /* -------------------------------------------------------------- side by side -- */

    var pushed = [];
    // The side the page makes room at now: '', 'left' or 'right'.
    var layoutSide = '';

    function sideWanted() {
        return read('local', KEY_SIDE) !== '0';
    }

    function sideFits() {
        return window.innerWidth >= SIDE_MIN_WIDTH;
    }

    // What the interface has to know of its window: whether the page moves over, the tallest it
    // can be, how tall it opens, whether its height is fixed and at what, and which place it has.
    function sendLayout() {
        send('layout-state', {
            side: sideWanted(),
            fits: sideFits(),
            most: mostTall(),
            least: openTall(),
            steady: steady(),
            high: onPhone() ? phoneHigh : shape().high,
            small: !onPhone() && place.small,
            at: onPhone() ? '' : place.at === 'side' ? place.side : place.at === 'corner' && place.small ? 'small' : place.at,
            moves: !onPhone()
        });
    }

    // How much of the window the drawer takes: none while somebody points at the page or edits it.
    function drawerRoom() {
        // The drawer, the air to one side of it and as much to the other.
        return panel.classList.contains('picking') ? 0 : shape().wide + 2 * GAP;
    }

    function pushPage() {
        if (!layoutSide) {
            return;
        }

        var room = drawerRoom() + 'px';
        var values = { 'max-width': 'calc(100% - ' + room + ')', 'overflow-x': 'hidden' };

        pushed.forEach(function (saved) {
            saved.node.style.setProperty(saved.prop, values[saved.prop] || room, 'important');
        });
    }

    // Changes an inline style of the page, and remembers what it was.
    function push(node, prop) {
        pushed.push({ node: node, prop: prop, value: node.style.getPropertyValue(prop), priority: node.style.getPropertyPriority(prop) });
    }

    // By how much the page is wider than the browser's window.
    function sticksOut() {
        var root = document.scrollingElement || document.documentElement;

        return root.scrollWidth - root.clientWidth;
    }

    // Whether something narrower than the browser's window sticks out of it: a page with a fixed
    // width, which has to scroll to its end. What is in a thing as wide as the window does not
    // count, nor what its own box cuts off or scrolls. The body is the page itself: its width and
    // its scroll bar are the page's.
    function widthOfItsOwn(node) {
        return Array.prototype.some.call(node.children, function (one) {
            var rect = one.getBoundingClientRect();
            var style = window.getComputedStyle(one);
            var page = one === document.body;

            if (ours(one) || style.position === 'fixed' || style.visibility === 'hidden' || (!page && rect.width >= window.innerWidth - 20)) {
                return false;
            }

            return (rect.width > 0 && rect.right > document.documentElement.clientWidth + 1) || ((style.overflowX === 'visible' || (page && style.overflowX === 'auto')) && widthOfItsOwn(one));
        });
    }

    // Whose overflow the browser uses for the page: the body's, unless the root has its own.
    function whatScrolls() {
        var html = document.documentElement;

        return window.getComputedStyle(html).overflowX === 'visible' && window.getComputedStyle(document.body).overflowX !== 'visible' ? document.body : html;
    }

    // Push the page over by the drawer's width. Elements fixed across the full width of the
    // window (an admin bar, a sticky header) are narrowed to match; everything else follows the
    // page. Every inline style changed here is put back when the drawer closes or goes elsewhere.
    function applyLayout() {
        var side = panel.classList.contains('open') && !onPhone() && place.at === 'side' && sideWanted() && sideFits() ? place.side : '';

        if (side === layoutSide) {
            return;
        }

        while (pushed.length) {
            var saved = pushed.pop();

            if (saved.value) {
                saved.node.style.setProperty(saved.prop, saved.value, saved.priority);
            } else {
                saved.node.style.removeProperty(saved.prop);
            }
        }

        layoutSide = side;

        if (side) {
            var across = Array.prototype.filter.call(document.querySelectorAll('body > *, body > * > *, body > * > * > *'), function (node) {
                if (ours(node) || node.nodeType !== 1 || window.getComputedStyle(node).position !== 'fixed') {
                    return false;
                }

                var rect = node.getBoundingClientRect();

                return rect.width >= window.innerWidth * 0.6 && (side === 'left' ? rect.left <= 2 : rect.right >= window.innerWidth - 20);
            });
            var html = document.documentElement;
            var before = sticksOut();

            push(html, 'margin-' + side);
            across.forEach(function (node) {
                push(node, 'max-width');
                push(node, 'margin-' + side);
            });
            pushPage();

            // What is as wide as the browser's window (a skip link, a picture from edge to edge)
            // sticks out now. A page that did not scroll sideways does not start to for that.
            if (before <= 0 && sticksOut() > 0 && !widthOfItsOwn(html)) {
                var scroller = whatScrolls();

                if (/^(visible|auto)$/.test(window.getComputedStyle(scroller).overflowX)) {
                    push(scroller, 'overflow-x');
                    pushPage();
                }
            }
        }

        // Outlines are placed by page position, which just moved.
        window.setTimeout(placeMarks, 220);
    }

    var resizeTimer = null;

    window.addEventListener('resize', function () {
        // Somebody is dragging it: where it is let go is worked out for the new size.
        if (held) {
            return;
        }

        // The window keeps its place as the browser's window changes, without springing after it.
        holding(true);
        draw();
        window.clearTimeout(resizeTimer);
        resizeTimer = window.setTimeout(function () {
            if (!held) {
                holding(false);
            }

            placed(false);
            placeMarks();
        }, 150);
    });

