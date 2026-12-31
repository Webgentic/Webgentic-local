    /* In this part: The tray of edits not sent yet, kept through a reload. */
    function renderTray() {
        // Above the preview bar while a preview is on (both sit in the same corner).
        var previewing = bar.classList.contains('on');
        tray.classList.toggle('on', edits.length > 0 && !mirror);
        tray.classList.toggle('folded', trayFolded);
        tray.style.bottom = previewing ? (bar.offsetHeight + 28) + 'px' : '';
        // Where the keyboard is in the list: it is drawn again below, and keeps its place.
        var focused = root.activeElement;
        var undoAt = focused ? Array.prototype.indexOf.call(trayList.querySelectorAll('button'), focused) : -1;
        trayList.textContent = '';

        // One edit has its own Undo beside it. An answer to "Press again" goes with the button.
        if (edits.length < 2) {
            window.clearTimeout(discardArmed);
            discardArmed = 0;
        }

        if (!edits.length) {
            // The edits sent were all taken back: Review is on for the next one, as after Discard all.
            if (sentIds.length) {
                sentIds = [];
                editMessage('');
            }

            placeHint();

            if (undoAt !== -1 || focused === discardButton) {
                (editing ? doneButton : launch).focus();
            }

            return;
        }

        var waiting = waitingCount();
        trayHead.textContent = 'Your edits (' + edits.length + ')';
        foldButton.textContent = trayFolded ? 'Show' : 'Hide';
        foldButton.setAttribute('aria-expanded', trayFolded ? 'false' : 'true');
        foldButton.setAttribute('aria-label', trayFolded ? 'Show your edits' : 'Hide your edits');
        trayNote.textContent = waiting
            ? 'Kept in this browser only, until you press Review.'
            : (previewing
                ? 'Not in the change you are reviewing, and not shown during the preview. Publishing includes only the edits that were placed.'
                : 'Not live. These could not be placed: change the words again, ask the AI, or undo them.');

        edits.slice(0, 8).forEach(function (item) {
            var li = document.createElement('li');
            var words = document.createElement('span');
            words.className = 'words';
            var diff = changedWords(item.before, item.after);
            words.appendChild(document.createTextNode('“' + shortWords(diff.before, 60) + '” to “' + shortWords(diff.after, 60) + '”'));

            if (item.message) {
                var why = document.createElement('span');
                why.className = 'why';
                why.textContent = item.message;
                words.appendChild(why);
            }

            var undo = document.createElement('button');
            undo.type = 'button';
            undo.className = 'small';
            undo.textContent = 'Undo';
            undo.setAttribute('aria-label', 'Undo the edit to “' + shortWords(diff.before, 40) + '”');
            undo.addEventListener('click', function () {
                undoEdit(item.id);
            });
            li.appendChild(words);
            li.appendChild(undo);
            trayList.appendChild(li);
        });

        if (edits.length > 8) {
            var more = document.createElement('li');
            more.className = 'muted';
            more.textContent = 'and ' + (edits.length - 8) + ' more';
            trayList.appendChild(more);
        }

        reviewButton.textContent = waiting === 1 ? 'Review 1 edit' : 'Review ' + waiting + ' edits';
        reviewButton.hidden = waiting === 0;
        reviewButton.disabled = sentIds.length > 0;
        // While editing, Done is in the bar that says what to do.
        moreButton.textContent = 'Edit more';
        moreButton.hidden = editing;
        discardButton.textContent = discardArmed ? 'Press again to discard all' : 'Discard all';
        discardButton.hidden = edits.length < 2;
        trayRow.style.display = reviewButton.hidden && moreButton.hidden && discardButton.hidden ? 'none' : '';

        if (undoAt !== -1 || (focused === discardButton && discardButton.hidden)) {
            var undos = trayList.querySelectorAll('button');
            undos[Math.max(0, Math.min(undoAt, undos.length - 1))].focus();
        }

        placeHint();
    }

    reviewButton.addEventListener('click', function () {
        reviewEdits();
    });

    discardButton.addEventListener('click', function () {
        if (!discardArmed) {
            discardArmed = window.setTimeout(function () {
                discardArmed = 0;
                renderTray();
            }, 4000);
            renderTray();

            return;
        }

        window.clearTimeout(discardArmed);
        discardArmed = 0;
        sentIds = [];
        touched.forEach(function (entry) {
            putChildren(entry.node, entry.kept);
        });
        touched = [];
        edits = [];
        editMessage('');
        saveEdits();
    });

    // Whether an edited part is the name or the long description of the product this page is for.
    // Only what is known to be so says it: a header, a menu, a widget, a card of another product and
    // anything else unsure is null, and the words are then looked for as on any page.
    function productPart(node) {
        var classes = ' ' + String(document.body.className).replace(/\s+/g, ' ') + ' ';
        var id = (/ postid-([1-9]\d*) /.exec(classes) || [])[1];

        if (!id || classes.indexOf(' single-product ') === -1 || ours(node) || document.querySelector('form.post-password-form')
            || node.closest('header, footer, nav, aside, form, .widget, .products, .related, .upsells, .up-sells, .cross-sells, .wc-block-grid, '
                + '.wc-block-product-template, .wp-block-woocommerce-product-template, .wp-block-post-template, .wp-block-latest-posts, '
                + '.woocommerce-breadcrumb, .wc-block-breadcrumbs, [role="tab"], [role="tablist"], '
                + '.woocommerce-product-details__short-description, .wp-block-post-excerpt')) {
            return null;
        }

        // The nearest post it stands in has to be this product: the page itself, or its own box.
        for (var box = node; box && !/(?:^|\s)post-\d+(?:\s|$)/.test(String(box.className)); box = box.parentElement) { /* one up */ }

        if (!box || !box.classList.contains('post-' + id) || !box.classList.contains('type-product')) {
            return null;
        }

        if (node.closest('.product_title, h1.wp-block-post-title')) {
            return { product: Number(id), field: 'name' };
        }

        var long = node.closest('.woocommerce-Tabs-panel--description, #tab-description, .wp-block-woocommerce-product-description');

        // A heading that opens the panel is the tab's own name. One further down is the description's.
        var label = long && long.firstElementChild;

        return long && long !== node && !(label.tagName === 'H2' && label.contains(node)) ? { product: Number(id), field: 'description' } : null;
    }

    function reviewEdits() {
        endEdit(true);
        var waiting = edits.filter(function (item) { return item.state === 'waiting'; });

        if (!waiting.length || sentIds.length) {
            return;
        }

        stopEditing();
        sentIds = waiting.map(function (item) { return item.id; });
        sentBatch = Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
        keepSent(sentBatch, sentIds);
        editMessage('Finding where these words are kept…');
        renderTray();
        send('page-edits', {
            batch: sentBatch,
            edits: waiting.map(function (item) {
                var entry = touched.filter(function (e) { return e.id === item.id; })[0];

                return { before: item.before, after: item.after, tag: item.tag, near: item.near, on: entry ? productPart(entry.node) : null };
            })
        });

        if (!panel.classList.contains('open')) {
            setOpen(true);
        }
    }

    // Which edits each sending from this page held, until its answer comes. A page can be loaded
    // again, and send again, before the first answer.
    function keptSent() {
        try {
            var kept = JSON.parse(read('local', editKey() + ':sent') || '{}');

            return kept && typeof kept === 'object' && !Array.isArray(kept) ? kept : {};
        } catch (e) {
            return {};
        }
    }

    function keepSent(batch, ids) {
        var kept = keptSent();
        delete kept[batch];

        if (ids) {
            kept[batch] = ids;
        }

        var names = Object.keys(kept);
        // One whose answer never came goes when five newer ones have.
        names.slice(0, -5).forEach(function (name) { delete kept[name]; });
        write('local', editKey() + ':sent', names.length ? JSON.stringify(kept) : null);
    }

    // The drawer's answer: edits made into the change leave the tray (the preview of the change
    // shows them now); every other edit stays, with the reason.
    function editsResult(data) {
        var results = Object.prototype.toString.call(data.results) === '[object Array]' ? data.results : [];
        var made = 0;

        // The answer to what was sent from here just now, or to what was sent before this page was
        // loaded again: that one is remembered by its number.
        var now = sentIds.length > 0 && data.batch === sentBatch;
        var ids = now ? sentIds : keptSent()[String(data.batch || '')];

        if (!Array.isArray(ids)) {
            return;
        }

        ids.forEach(function (id, index) {
            var result = results.filter(function (r) { return r && r.index === index; })[0];

            if (result && result.status === 'made') {
                made += 1;
                undoEdit(id);

                return;
            }

            edits.forEach(function (item) {
                if (item.id === id) {
                    item.state = result ? String(result.status).slice(0, 20) : 'failed';
                    item.message = result && typeof result.message === 'string'
                        ? result.message.slice(0, 300)
                        : (typeof data.error === 'string' ? data.error.slice(0, 300) : 'This edit was not sent.');
                }
            });
        });

        if (now) {
            sentIds = [];
        }

        keepSent(String(data.batch), null);
        var left = edits.filter(function (item) { return item.state !== 'waiting'; }).length;
        editMessage(!left ? '' : (made
            ? (left === 1 ? 'One edit could not be placed. It says why.' : left + ' edits could not be placed. Each says why.')
            : (left === 1 ? 'This edit could not be placed. It says why.' : 'None of these could be placed. Each says why.')), !made);
        saveEdits();
    }

    // Edits kept from before a reload are put back on the page where their words still are.
    function restoreEdits() {
        edits = loadEdits();
        edits.forEach(function (item) {
            var nodes = [];

            try {
                nodes = item.selector ? document.querySelectorAll(item.selector) : [];
            } catch (e) {
                nodes = [];
            }

            var node = Array.prototype.filter.call(nodes, function (candidate) {
                return !ours(candidate) && textOf(candidate) === item.before;
            })[0];

            if (!node) {
                item.state = item.state === 'waiting' ? 'lost' : item.state;
                item.message = item.message || 'These words are no longer on this page as they were.';

                return;
            }

            touched.push({ node: node, before: item.before, kept: cloneChildren(node), id: item.id });
            node.textContent = item.after;
        });
        renderTray();
    }

