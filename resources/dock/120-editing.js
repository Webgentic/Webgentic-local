    /* In this part: Editing words and pictures on the page. */
    /* ---------------------------------------------------------------- editing -- */

    /*
     * Edit on the page. The person clicks words on the site, types, and Enter keeps the edit.
     * Edits wait in "Your changes" (kept in this browser, for this page) and change nothing on
     * the website. Review sends them to the drawer, which asks Webgentic to find where each is
     * kept and make one change to review, with the same checks, preview and Undo as any other.
     * The words are edited as plain text: no markup can be typed or pasted into the page.
     */
    var KEY_EDITS = 'webgentic-edits:';
    var EDIT_MAX = 30;
    var EDIT_BLOCKS = /^(P|LI|H[1-6]|BLOCKQUOTE|FIGCAPTION|TD|TH|DD|DT|CAPTION|LEGEND|ADDRESS|SUMMARY)$/;
    var EDIT_LEAVES = /^(A|BUTTON|LABEL|SPAN|SMALL|STRONG|EM|B|I|DIV|CITE|Q|TIME|MARK)$/;
    var EDIT_NEVER = /^(INPUT|TEXTAREA|SELECT|OPTION|SCRIPT|STYLE|NOSCRIPT|IFRAME|VIDEO|AUDIO|CANVAS|SVG|MATH|OBJECT|EMBED|TEMPLATE|HTML|BODY)$/;
    var BLOCK_INSIDE = 'p,div,ul,ol,table,section,article,header,footer,nav,aside,form,h1,h2,h3,h4,h5,h6,blockquote,figure,iframe,video,img';
    var editing = false;
    var active = null;
    var edits = [];
    var touched = [];
    var sentIds = [];
    // The name of the last sending. Its answer can come after this page was loaded again.
    var sentBatch = '';
    var discardArmed = 0;
    var plainOnly = (function () {
        var probe = document.createElement('div');
        probe.setAttribute('contenteditable', 'plaintext-only');

        return probe.contentEditable === 'plaintext-only';
    }());

    var editBox = document.createElement('div');
    editBox.className = 'editbox';
    var editHint = document.createElement('div');
    editHint.className = 'hint edit';
    editHint.setAttribute('role', 'status');
    var editWords = document.createElement('span');
    editHint.appendChild(editWords);
    var keepButton = document.createElement('button');
    keepButton.type = 'button';
    keepButton.className = 'solid';
    keepButton.textContent = 'Keep';
    var putBackButton = document.createElement('button');
    putBackButton.type = 'button';
    putBackButton.textContent = 'Cancel';
    var doneButton = document.createElement('button');
    doneButton.type = 'button';
    doneButton.textContent = 'Done editing';
    // The site's own pictures, for the picture that was pressed: WordPress has them.
    var hasLibrary = false;
    var pressedPicture = null;
    var libraryButton = document.createElement('button');
    libraryButton.type = 'button';
    libraryButton.textContent = 'Use one already on the site';
    libraryButton.hidden = true;
    libraryButton.addEventListener('click', function () {
        var picture = pressedPicture;

        if (!picture || !picture.isConnected) {
            return;
        }

        stopEditing();
        pointedNode = picture;
        narrower = [];
        send('picture-library', { thing: describe(picture) });
    });
    editHint.appendChild(keepButton);
    editHint.appendChild(libraryButton);
    editHint.appendChild(putBackButton);
    editHint.appendChild(doneButton);

    var tray = document.createElement('section');
    tray.className = 'tray';
    tray.setAttribute('aria-label', 'Your changes on this page');
    var trayTop = document.createElement('div');
    trayTop.className = 'top';
    var trayHead = document.createElement('h2');
    var foldButton = document.createElement('button');
    foldButton.type = 'button';
    foldButton.className = 'small';
    foldButton.setAttribute('aria-expanded', 'true');
    var trayBody = document.createElement('div');
    trayBody.className = 'body';
    var trayNote = document.createElement('p');
    trayNote.className = 'muted';
    var trayList = document.createElement('ul');
    var trayStatus = document.createElement('p');
    trayStatus.className = 'status';
    trayStatus.setAttribute('role', 'status');
    var trayRow = document.createElement('div');
    trayRow.className = 'row';
    var reviewButton = document.createElement('button');
    reviewButton.type = 'button';
    reviewButton.className = 'solid';
    var moreButton = document.createElement('button');
    moreButton.type = 'button';
    var discardButton = document.createElement('button');
    discardButton.type = 'button';
    discardButton.textContent = 'Discard all';
    trayRow.appendChild(reviewButton);
    trayRow.appendChild(moreButton);
    trayRow.appendChild(discardButton);
    trayTop.appendChild(trayHead);
    trayTop.appendChild(foldButton);
    tray.appendChild(trayTop);
    trayBody.appendChild(trayNote);
    trayBody.appendChild(trayList);
    trayBody.appendChild(trayStatus);
    trayBody.appendChild(trayRow);
    tray.appendChild(trayBody);
    var trayFolded = false;

    function editKey() {
        return KEY_EDITS + window.location.pathname.slice(0, 300);
    }

    function cleanEdit(item) {
        return item && typeof item.before === 'string' && typeof item.after === 'string' && typeof item.id === 'string'
            ? {
                id: item.id.slice(0, 20),
                before: item.before.slice(0, 2000),
                after: item.after.slice(0, 2000),
                selector: typeof item.selector === 'string' ? item.selector.slice(0, 300) : '',
                tag: typeof item.tag === 'string' ? item.tag.slice(0, 20) : '',
                near: item.near && typeof item.near.before === 'string' && typeof item.near.after === 'string'
                    ? { before: item.near.before.slice(-400), after: item.near.after.slice(0, 400) } : null,
                state: typeof item.state === 'string' ? item.state.slice(0, 20) : 'waiting',
                message: typeof item.message === 'string' ? item.message.slice(0, 300) : ''
            } : null;
    }

    function loadEdits() {
        var list = [];

        try {
            list = JSON.parse(read('local', editKey()) || '[]');
        } catch (e) {
            list = [];
        }

        return cleanList(list, EDIT_MAX, cleanEdit);
    }

    function saveEdits() {
        write('local', editKey(), edits.length ? JSON.stringify(edits) : null);
        renderTray();
        send('edits-count', { count: waitingCount() });
    }

    function waitingCount() {
        return edits.filter(function (item) { return item.state === 'waiting'; }).length;
    }

    function ownText(node) {
        for (var child = node.firstChild; child; child = child.nextSibling) {
            if (child.nodeType === 3 && child.nodeValue && child.nodeValue.trim()) {
                return true;
            }
        }

        return false;
    }

    function textOf(node) {
        var shown = squash(node.innerText || node.textContent || '');
        var kept = squash(node.textContent || '');

        // A stylesheet can print "Book a room" in capitals. The site keeps it as it was written.
        return shown !== kept && shown.toLowerCase() === kept.toLowerCase() ? kept : shown;
    }

    // What the page says either side of a part, so words used in several places can be told apart.
    function wordsAround(node) {
        var filter = {
            acceptNode: function (text) {
                var parent = text.parentNode;

                return !parent || /^(SCRIPT|STYLE|NOSCRIPT|TEMPLATE)$/.test(parent.nodeName) || ours(parent) || !text.nodeValue.trim()
                    ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
            }
        };
        var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, filter);
        var before = '';
        var after = '';
        walker.currentNode = node;

        while (before.length < 500 && walker.previousNode()) {
            before = walker.currentNode.nodeValue + ' ' + before;
        }

        walker.currentNode = node;

        while (after.length < 500 && walker.nextNode()) {
            if (!node.contains(walker.currentNode)) {
                after += ' ' + walker.currentNode.nodeValue;
            }
        }

        return { before: squash(before).slice(-400), after: squash(after).slice(0, 400) };
    }

    // The words a click means: the nearest paragraph, heading, list item or cell, or, where
    // there is none close by, a link, button or short piece of text of its own. Never a form
    // field, a frame, a picture, a part holding other blocks, or the drawer itself.
    function editTarget(node) {
        var leaf = null;
        var at = node && node.nodeType === 3 ? node.parentElement : node;

        for (var depth = 0; at && at.nodeType === 1 && depth < 8; depth += 1) {
            var tag = String(at.tagName).toUpperCase();

            if (ours(at) || (at.isContentEditable && !(active && active.node === at))) {
                return null;
            }

            // A form field or a frame is never edited; reaching the body ends the search with
            // the link or short text found on the way, if any.
            if (EDIT_NEVER.test(tag)) {
                return depth === 0 ? null : leaf;
            }

            var text = textOf(at);

            if (EDIT_BLOCKS.test(tag)) {
                return text && text.length <= 2000 && !at.querySelector(BLOCK_INSIDE) ? at : leaf;
            }

            if (!leaf && EDIT_LEAVES.test(tag) && ownText(at) && text.length <= 400 && !at.querySelector(BLOCK_INSIDE)) {
                leaf = at;
            }

            at = at.parentElement;
        }

        return leaf;
    }

    function cloneChildren(node) {
        var kept = [];

        for (var child = node.firstChild; child; child = child.nextSibling) {
            kept.push(child.cloneNode(true));
        }

        return kept;
    }

    function putChildren(node, kept) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }

        kept.forEach(function (child) {
            node.appendChild(child.cloneNode(true));
        });
    }

    function placeEditBox() {
        if (!active) {
            editBox.style.display = 'none';

            return;
        }

        var rect = active.node.getBoundingClientRect();
        editBox.style.display = 'block';
        editBox.style.left = Math.max(0, rect.left - 4) + 'px';
        editBox.style.top = Math.max(0, rect.top - 4) + 'px';
        editBox.style.width = (rect.width + 8) + 'px';
        editBox.style.height = (rect.height + 8) + 'px';
    }

    function setEditHint() {
        editWords.textContent = active
            ? 'Type the new words. Enter keeps them, Esc puts them back.'
            : TAP + ' any words on the page to change them, or a picture to put another in its place.';
        keepButton.hidden = !active;
        putBackButton.hidden = !active;
        doneButton.hidden = !!active;
        libraryButton.hidden = true;
        placeHint();
    }

    /* At the foot of a small screen; just the button, above the list, once there are edits. */
    function placeHint() {
        var listed = tray.classList.contains('on');
        editHint.classList.toggle('foot', !active);
        editHint.classList.toggle('short', !active && listed);
        editHint.style.bottom = !active && listed && window.innerWidth <= 1100 ? (tray.offsetHeight + 28) + 'px' : '';
        // The page's last line can be scrolled clear of the bars at its foot.
        fitBarRoom();
    }

    function caretAt(x, y) {
        var range = null;

        if (document.caretRangeFromPoint) {
            range = document.caretRangeFromPoint(x, y);
        } else if (document.caretPositionFromPoint) {
            var position = document.caretPositionFromPoint(x, y);

            if (position) {
                range = document.createRange();
                range.setStart(position.offsetNode, position.offset);
            }
        }

        if (range && active && active.node.contains(range.startContainer) && window.getSelection) {
            var selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        }
    }

    function beginEdit(node, x, y) {
        var previous = touched.filter(function (entry) { return entry.node === node; })[0];

        active = {
            node: node,
            // An element edited before keeps its first "before": the page's own words.
            before: previous ? previous.before : textOf(node),
            kept: previous ? previous.kept : cloneChildren(node),
            id: previous ? previous.id : '',
            attributes: ['contenteditable', 'spellcheck', 'style'].map(function (name) {
                return [name, node.getAttribute(name)];
            })
        };
        node.setAttribute('contenteditable', plainOnly ? 'plaintext-only' : 'true');
        node.setAttribute('spellcheck', 'true');
        node.focus({ preventScroll: true });
        caretAt(x, y);
        // The outline of what the pointer is over does not grow with the words.
        box.style.display = 'none';
        setEditHint();
        placeEditBox();
    }

    function restoreAttributes(entry) {
        entry.attributes.forEach(function (pair) {
            if (pair[1] === null) {
                entry.node.removeAttribute(pair[0]);
            } else {
                entry.node.setAttribute(pair[0], pair[1]);
            }
        });
    }

    function newId() {
        return 'e' + Date.now().toString(36) + Math.floor(Math.random() * 1e6).toString(36);
    }

    function endEdit(keep) {
        if (!active) {
            return;
        }

        var entry = active;
        var after = textOf(entry.node);
        active = null;
        restoreAttributes(entry);
        setEditHint();
        placeEditBox();

        if (!keep || after === entry.before || after === '') {
            if (!entry.id || after === entry.before || after === '') {
                // Back to the page's own words (and no longer an edit, if it was one).
                putChildren(entry.node, entry.kept);
                forget(entry.id);
            }

            if (keep && after === '') {
                editMessage('An empty part of the page is a change to ask the AI for. The words are back.', true);
            }

            return;
        }

        if (entry.id) {
            edits.forEach(function (item) {
                if (item.id === entry.id) {
                    item.after = after;
                    item.state = 'waiting';
                    item.message = '';
                }
            });
        } else if (edits.length >= EDIT_MAX) {
            putChildren(entry.node, entry.kept);
            editMessage('Review these ' + EDIT_MAX + ' edits first, then make more.', true);

            return;
        } else {
            entry.id = newId();
            touched.push({ node: entry.node, before: entry.before, kept: entry.kept, id: entry.id });
            edits.push({
                id: entry.id,
                before: entry.before,
                after: after,
                selector: selectorFor(entry.node).slice(0, 300),
                tag: entry.node.tagName.toLowerCase(),
                near: wordsAround(entry.node),
                state: 'waiting',
                message: ''
            });
        }

        editMessage('');
        saveEdits();
    }

    function hideDrafts() {
        touched.forEach(function (entry) {
            putChildren(entry.node, entry.kept);
        });
    }

    function showDrafts() {
        touched.forEach(function (entry) {
            var item = edits.filter(function (e) { return e.id === entry.id; })[0];

            if (item) {
                entry.node.textContent = item.after;
            }
        });
    }

    function forget(id) {
        if (!id) {
            return;
        }

        edits = edits.filter(function (item) { return item.id !== id; });
        touched = touched.filter(function (entry) { return entry.id !== id; });
        saveEdits();
    }

    function undoEdit(id) {
        touched.forEach(function (entry) {
            if (entry.id === id) {
                putChildren(entry.node, entry.kept);
            }
        });
        forget(id);
    }

    // The picture a press means: itself, or the only one in the link or frame that was pressed.
    function pictureTarget(node) {
        var from = node && node.nodeType === 1 && !ours(node) ? node.closest('img,picture,figure,a') : null;
        var pictures = !from ? [] : from.tagName === 'IMG' ? [from] : from.querySelectorAll('img');

        return pictures.length === 1 && /^(?!data:)./i.test(pictures[0].getAttribute('src') || '')
            && (from.tagName === 'IMG' || !squash(from.textContent || '')) ? pictures[0] : null;
    }

    // Choosing the new picture is the whole of the work: the drawer makes the change from it.
    var picker = null;

    function swapPicture(picture) {
        picker = document.createElement('input');
        picker.type = 'file';
        picker.accept = 'image/jpeg,image/png,image/webp,image/gif';
        picker.addEventListener('change', function () {
            var file = picker.files && picker.files[0];

            if (!file || !picture.isConnected) {
                return;
            }

            stopEditing();
            pointedNode = picture;
            narrower = [];
            send('picture-chosen', { thing: describe(picture), file: file });
        });
        picker.click();
    }

    function onEditMove(event) {
        var node = active && active.node.contains(event.target) ? null : editTarget(event.target) || pictureTarget(event.target);

        if (!node) {
            box.style.display = 'none';

            return;
        }

        var rect = node.getBoundingClientRect();
        box.style.display = 'block';
        box.style.left = Math.max(0, rect.left - 2) + 'px';
        box.style.top = Math.max(0, rect.top - 2) + 'px';
        box.style.width = (rect.width + 4) + 'px';
        box.style.height = (rect.height + 4) + 'px';
    }

    function onEditClick(event) {
        if (ours(event.target)) {
            return;
        }

        // A click inside the words being edited moves the caret, as in any text box.
        if (active && active.node.contains(event.target)) {
            return;
        }

        // Links and buttons on the page do not act while the person is editing.
        event.preventDefault();
        event.stopPropagation();
        endEdit(true);

        var node = editTarget(event.target);
        var picture = node ? null : pictureTarget(event.target);

        if (picture) {
            editMessage('Choose the new picture. You see it here before anyone else does.');
            pressedPicture = picture;
            libraryButton.hidden = !hasLibrary;
            swapPicture(picture);

            return;
        }

        if (!node) {
            libraryButton.hidden = true;
            editMessage('Only words and pictures can be changed this way. For anything else, point at the page and ask the AI.', true);

            return;
        }

        editMessage('');
        beginEdit(node, event.clientX, event.clientY);
    }

    function onEditKey(event) {
        if (!active) {
            if (event.key === 'Escape') {
                stopEditing();
            }

            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            endEdit(true);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            endEdit(false);
        }
    }

    // Pasted text arrives as plain words on one line: never markup, never a line break.
    function onEditPaste(event) {
        if (!active || !active.node.contains(event.target)) {
            return;
        }

        event.preventDefault();
        var words = event.clipboardData ? event.clipboardData.getData('text/plain') : '';
        document.execCommand('insertText', false, squash(words).slice(0, 2000));
    }

    function onEditScroll() {
        placeEditBox();
    }

    function startEditing(library) {
        if (editing) {
            return;
        }

        hasLibrary = library === true;

        stopPicking(true);
        editing = true;
        panel.classList.add('picking');
        pushPage();
        editHint.classList.add('on');
        setEditHint();
        editMessage('');
        document.addEventListener('mousemove', onEditMove, true);
        document.addEventListener('click', onEditClick, true);
        document.addEventListener('keydown', onEditKey, true);
        document.addEventListener('paste', onEditPaste, true);
        window.addEventListener('scroll', onEditScroll, true);
        window.addEventListener('resize', onEditScroll);
        renderTray();
        doneButton.focus();
        send('editing', { on: true });
    }

    function stopEditing() {
        if (!editing) {
            return;
        }

        endEdit(true);
        editing = false;
        panel.classList.remove('picking');
        pushPage();
        editHint.classList.remove('on');
        fitBarRoom();
        box.style.display = 'none';
        document.removeEventListener('mousemove', onEditMove, true);
        document.removeEventListener('click', onEditClick, true);
        document.removeEventListener('keydown', onEditKey, true);
        document.removeEventListener('paste', onEditPaste, true);
        window.removeEventListener('scroll', onEditScroll, true);
        window.removeEventListener('resize', onEditScroll);
        renderTray();
        send('editing', { on: false });
    }

    keepButton.addEventListener('click', function () {
        endEdit(true);
    });
    putBackButton.addEventListener('click', function () {
        endEdit(false);
    });
    doneButton.addEventListener('click', function () {
        stopEditing();
    });
    moreButton.addEventListener('click', function () {
        startEditing();
    });

    foldButton.addEventListener('click', function () {
        trayFolded = !trayFolded;
        renderTray();
    });

    function shortWords(text, max) {
        return text.length > max ? text.slice(0, max - 1).replace(/\s+\S*$/, '') + '…' : text;
    }

    // What changed in an edit, in a few words: the part that differs, with a word either side.
    function changedWords(before, after) {
        var a = before.split(' ');
        var b = after.split(' ');
        var start = 0;

        while (start < a.length && start < b.length && a[start] === b[start]) {
            start += 1;
        }

        var end = 0;

        while (end < a.length - start && end < b.length - start && a[a.length - 1 - end] === b[b.length - 1 - end]) {
            end += 1;
        }

        var from = start <= 2 ? 0 : start - 1;

        return {
            before: a.slice(from, Math.min(a.length, a.length - end + 1)).join(' '),
            after: b.slice(from, Math.min(b.length, b.length - end + 1)).join(' ')
        };
    }

    function editMessage(words, bad) {
        trayStatus.textContent = words;
        trayStatus.className = bad ? 'status bad' : 'status';

        if (words && !edits.length) {
            // A note with no edits yet is shown in the editing bar instead.
            editWords.textContent = words;
        }
    }

