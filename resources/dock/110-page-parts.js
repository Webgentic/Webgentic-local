    /* In this part: One part of the page: naming it, trying a move or a look on it, and its code. */
    /* ------------------------------------------------ one part of the page -- */

    var PART_NEVER = /^(HTML|BODY|HEAD|MAIN|SCRIPT|STYLE|NOSCRIPT|TEMPLATE|OPTION|SELECT)$/;
    var PART_SILENT = 'script,style,noscript,template,textarea,iframe,title';

    /*
     * Words with the spaces out and quotes and dashes as they are typed, to find a part by in
     * the site's files. The server does the same (PartTools::partKey).
     */
    function partKey(words) {
        return String(words).replace(/[\u2018\u2019\u201a\u2032]/g, '\'').replace(/[\u201c\u201d\u201e\u2033]/g, '"').replace(/\u2026/g, '...')
            .replace(/[\s\u200b-\u200d\u00ad]+/g, '').replace(/[-\u2010-\u2015]+/g, '-');
    }

    // The text in an element, piece by piece, as its markup has it.
    function textPieces(node) {
        var out = [];
        var walker = document.createTreeWalker(node, 4, null, false);

        while (walker.nextNode()) {
            var one = walker.currentNode;

            if (partKey(one.nodeValue) && !(one.parentNode.closest && one.parentNode.closest(PART_SILENT))) {
                out.push(one);
            }
        }

        return out;
    }

    function keyOfPart(node) {
        return partKey(textPieces(node).map(function (one) { return one.nodeValue; }).join(''));
    }

    // What a piece of words is, for the label of its box: "Heading", "Link", "Text".
    function pieceKind(node) {
        var at = node.parentElement;

        if (!at) {
            return 'Text';
        }

        return at.closest('h1,h2,h3,h4,h5,h6') ? 'Heading' : at.closest('button') ? 'Button' : at.closest('a') ? 'Link'
            : at.closest('th') ? 'Column heading' : at.closest('td') ? 'Cell' : at.closest('li') ? 'Item' : 'Text';
    }

    // The parts beside one, in order: what it can be moved past.
    function besides(node) {
        return Array.prototype.filter.call(node.parentElement ? node.parentElement.children : [], function (one) {
            return !ours(one) && !/^(SCRIPT|STYLE|TEMPLATE|NOSCRIPT)$/.test(one.tagName);
        });
    }

    function picturesOf(node) {
        return Array.prototype.map.call(node.tagName === 'IMG' ? [node] : node.querySelectorAll('img'), function (img) {
            return img.getAttribute('src') || '';
        }).slice(0, 20);
    }

    // What something is and how its words start, to tell it by. A cut can fall inside an emoji
    // (two code units): the half that is left is taken off.
    function startOf(node) {
        return node.tagName.toLowerCase() + ':' + keyOfPart(node).slice(0, 60).replace(/[\ud800-\udbff]$/, '');
    }

    /*
     * A part as the drawer and the server need it: the tag and words it is found by, how many
     * there are on the page, its pieces of words and its links. Null for one too big to handle.
     */
    function partOf(node) {
        if (!node || !node.parentElement || PART_NEVER.test(node.tagName) || node === document.body) {
            return null;
        }

        var key = keyOfPart(node);
        var pictures = picturesOf(node);

        if ((!key && !pictures.length) || key.length > 12000) {
            return null;
        }

        var tag = node.tagName.toLowerCase();

        // The same words; with none, the same pictures.
        function same(one) {
            return keyOfPart(one) === key && (key !== '' || picturesOf(one).join('\n') === pictures.join('\n'));
        }

        function depthOf(one) {
            var depth = 0;

            for (var up = one.parentElement; up && up !== document.body; up = up.parentElement) {
                if (up.tagName === one.tagName && same(up)) {
                    depth += 1;
                }
            }

            return depth;
        }

        var depth = depthOf(node);
        var seen = Array.prototype.filter.call(document.getElementsByTagName(tag), function (one) {
            return !ours(one) && one.textContent.length >= key.length && same(one) && depthOf(one) === depth;
        }).length;
        var beside = besides(node);
        var at = beside.indexOf(node);
        var mine = node.getBoundingClientRect();
        // Side by side with either neighbour: the last card of a row has its next one below.
        var across = [beside[at - 1], beside[at + 1]].some(function (one) {
            var theirs = one ? one.getBoundingClientRect() : null;

            return !!theirs && Math.abs(mine.top - theirs.top) < Math.min(mine.height, theirs.height) / 2;
        });
        var pieces = textPieces(node);

        return {
            tag: tag,
            key: key,
            words: squash(node.innerText || node.textContent || '').slice(0, 600),
            pictures: pictures,
            seen: Math.max(1, seen),
            depth: depth,
            texts: pieces.slice(0, 61).map(function (one) { return { kind: pieceKind(one), words: squash(one.nodeValue).slice(0, 2000) }; }),
            links: Array.prototype.map.call(node.tagName === 'A' ? [node] : node.querySelectorAll('a[href]'), function (a) {
                return { to: (a.getAttribute('href') || '').slice(0, 1000), words: squash(a.textContent || '').slice(0, 120) };
            }).slice(0, 21),
            before: at,
            after: beside.length - at - 1,
            earlier: beside.slice(Math.max(0, at - 30), at).reverse().map(startOf),
            later: beside.slice(at + 1, at + 31).map(startOf),
            across: across
        };
    }

    /*
     * The thing on a list that something is in: one of two or more alike, side by side (a card,
     * a line of a list, a row of a table, a menu entry). Null when there is none.
     */
    function unitOf(node) {
        function alike(one) {
            var classes = steadyClasses(one);

            return Array.prototype.filter.call(one.parentElement ? one.parentElement.children : [], function (other) {
                return other.tagName === one.tagName && (/^(LI|TR|ARTICLE|A|P)$/.test(one.tagName)
                    ? (steadyClasses(other).length > 0) === (classes.length > 0)
                    : classes.length > 0 && steadyClasses(other)[0] === classes[0]);
            }).length > 1;
        }

        for (var at = node, steps = 0; at && at !== document.body && steps < 8; at = at.parentElement, steps += 1) {
            if (/^(LI|TR|ARTICLE|DIV|SECTION|FIGURE|DL)$/.test(at.tagName) && alike(at)) {
                return at;
            }
        }

        // A link in a menu made of plain links, or a paragraph among paragraphs.
        var leaf = node.closest ? node.closest('a,p') : null;

        return leaf && !ours(leaf) && leaf.parentElement !== document.body && alike(leaf) ? leaf : null;
    }

    /*
     * The words of the table, the list or the box something is in, as rows of boxes to type in:
     * each the words of one paragraph, cell or link. Null when there is only one.
     */
    function rowsOf(node, unit) {
        var table = node.closest ? node.closest('table') : null;
        var list = node.closest ? node.closest('ul,ol') : null;
        var from = table || (list && !list.closest('nav') ? list : null) || unit || node;
        var rows = [];
        var total = 0;

        var whole = partOf(from);
        var pieces = textPieces(from);

        function cells(root) {
            var seen = [];
            var out = [];

            textPieces(root).forEach(function (piece) {
                var target = editTarget(piece);

                if (target && seen.indexOf(target) === -1 && root.contains(target) && textOf(target)) {
                    seen.push(target);
                    // Which piece of words of the whole it is, when it is just one.
                    var own = textPieces(target);
                    out.push({ kind: pieceKind(piece), words: textOf(target).slice(0, 2000), at: own.length === 1 ? pieces.indexOf(own[0]) : -1 });
                }
            });

            return out;
        }

        (table ? Array.prototype.slice.call(table.rows) : [from]).slice(0, 40).forEach(function (row) {
            var found = cells(row);

            if (found.length && total + found.length <= 120) {
                total += found.length;
                rows.push(found);
            }
        });

        return total > 1 ? {
            kind: table ? 'table' : list === from ? 'list' : 'part', rows: rows,
            part: whole && whole.texts.length <= 60 ? whole : null
        } : null;
    }

    // What was pointed at before each "Expand selection", the first one first.
    var narrower = [];

    // The next bigger part round one: the first above it that holds something more.
    function widerOf(node) {
        var key = keyOfPart(node);
        var pictures = node.querySelectorAll('img').length;

        for (var at = node.parentElement; at && !PART_NEVER.test(at.tagName); at = at.parentElement) {
            if (keyOfPart(at) !== key || at.querySelectorAll('img').length !== pictures) {
                return at;
            }
        }

        return null;
    }

    function widen() {
        var next = pointedNode && pointedNode.isConnected ? widerOf(pointedNode) : null;

        if (next) {
            lookEnd();
            narrower.push(pointedNode);
            pointedNode = next;
            send('picked', describe(next));
        }
    }

    // "Back to original": all the way, not one step.
    function narrow() {
        var back = narrower[0];
        narrower = [];

        if (back && back.isConnected) {
            lookEnd();
            pointedNode = back;
            send('picked', describe(back));
        }
    }

    // The outline round what was pointed at.
    var pointOn = false;
    // The drawer has a form open about it: another press must not change what it is about.
    var pointHeld = false;
    var pointWhole = null;

    function placePoint() {
        var node = pointWhole && pointWhole.isConnected ? pointWhole : pointedNode;

        if (!pointOn || !node || !node.isConnected || !drawerOpen()) {
            pointBox.style.display = 'none';

            return;
        }

        var rect = node.getBoundingClientRect();
        pointBox.style.display = rect.width && rect.height ? 'block' : 'none';
        pointBox.style.left = Math.max(0, rect.left - 4) + 'px';
        pointBox.style.top = (rect.top - 4) + 'px';
        pointBox.style.width = (rect.width + 8) + 'px';
        pointBox.style.height = (rect.height + 8) + 'px';
    }

    function showPoint(on, hold) {
        pointOn = on;
        pointHeld = hold;

        if (!on) {
            narrower = [];
            pointWhole = null;
        }

        placePoint();
    }

    window.addEventListener('scroll', placePoint, true);
    window.addEventListener('resize', placePoint);

    /*
     * Trying a move, a removal or a new one on the page, in this browser only. It goes back as
     * it was when the drawer says so (look-end) or closes.
     */
    var partMove = null;
    var partNew = null;

    function partEnd() {
        if (partNew) {
            partNew.remove();
            partNew = null;
        }

        if (partMove && partMove.parent.isConnected) {
            partMove.parent.insertBefore(partMove.node, partMove.next && partMove.next.parentNode === partMove.parent ? partMove.next : null);
        }

        partMove = null;
        pointWhole = null;
        placePoint();
    }

    function partTry(data) {
        lookEnd();

        if (!pointedNode || !pointedNode.isConnected) {
            return;
        }

        var node = data.which === 'part' ? unitOf(pointedNode) || pointedNode : pointedNode;
        pointWhole = node;

        if (data.action === 'move' && typeof data.by === 'number' && data.by) {
            var beside = besides(node);
            var to = beside[beside.indexOf(node) + Math.round(data.by)];

            if (to) {
                partMove = { node: node, parent: node.parentElement, next: node.nextSibling };
                node.parentElement.insertBefore(node, data.by < 0 ? to : to.nextSibling);
            }
        } else if (data.action === 'remove') {
            tried.push({ node: node, style: node.getAttribute('style') });
            node.style.setProperty('display', 'none', 'important');
        } else if (data.action === 'add' && Array.isArray(data.texts)) {
            partNew = node.cloneNode(true);
            partNew.removeAttribute('id');
            Array.prototype.forEach.call(partNew.querySelectorAll('[id]'), function (one) { one.removeAttribute('id'); });
            node.parentElement.insertBefore(partNew, node.nextSibling);
            textPieces(partNew).forEach(function (one, index) {
                if (typeof data.texts[index] === 'string') {
                    one.nodeValue = data.texts[index];
                }
            });
            pointWhole = partNew;
        }

        placePoint();

        // Moved out of sight: follow it.
        var rect = (pointWhole || node).getBoundingClientRect();

        if (data.action !== 'remove' && (rect.bottom < 60 || rect.top > window.innerHeight - 60)) {
            (pointWhole || node).scrollIntoView({ block: 'center' });
            placePoint();
        }
    }

    /*
     * For a developer: the markup of what was pointed at, and the rules of the site's own
     * stylesheets that shape it, read from what the browser has loaded already.
     */
    function partCode() {
        var out = { html: '', selector: '', rules: [] };

        if (!pointedNode || !pointedNode.isConnected) {
            return out;
        }

        out.html = pointedNode.outerHTML.slice(0, 4000);
        out.selector = exactSelector(pointedNode) || selectorFor(pointedNode);

        function walk(rules, file, media) {
            Array.prototype.forEach.call(rules || [], function (rule) {
                if (out.rules.length >= 20) {
                    return;
                }

                if (rule.selectorText) {
                    var hit = false;

                    try {
                        hit = pointedNode.matches(rule.selectorText);
                    } catch (e) { /* a selector only the browser's own styles use */ }

                    if (hit && rule.selectorText !== '*') {
                        out.rules.push({
                            selector: (media ? media + ' ' : '') + rule.selectorText.slice(0, 200),
                            file: file,
                            css: rule.style ? rule.style.cssText.slice(0, 600) : ''
                        });
                    }
                } else if (rule.cssRules && (!rule.media || window.matchMedia(rule.media.mediaText).matches)) {
                    walk(rule.cssRules, file, rule.media ? '@media ' + rule.media.mediaText : media);
                }
            });
        }

        Array.prototype.slice.call(document.styleSheets).reverse().forEach(function (sheet) {
            var file = '';

            try {
                file = sheet.href ? new URL(sheet.href).pathname : 'in the page itself';
                walk(sheet.cssRules, file.slice(0, 300), '');
            } catch (e) { /* another site's stylesheet: the browser will not show it */ }
        });

        return out;
    }

    // A place a job on the to do list is about: brought into view with an outline for a moment.
    function showSpotOf(selector, words) {
        var found = typeof selector === 'string' && /^[\w\s.#>:()\-]{1,700}$/.test(selector) ? findAll(selector) : [];
        var key = typeof words === 'string' ? partKey(words).slice(0, 80) : '';
        var node = found.filter(function (one) { return !key || keyOfPart(one).indexOf(key) === 0; })[0] || found[0];

        if (node) {
            markPlace(node);
        }

        send('spot-result', { found: !!node });
    }

    /*
     * Words pressed twice, with the drawer open: the same as pointing at them and choosing
     * "Change the words". Not in a form field, nor while pointing, editing or previewing.
     */
    document.addEventListener('dblclick', function (event) {
        // A press by a person, not one a script on the page made up.
        if (!event.isTrusted || !drawerOpen() || picking || editing || pointHeld || ours(event.target)
            || (event.target.closest && event.target.closest('input,textarea,select,button,[contenteditable]'))
            || readPreview()) {
            return;
        }

        var node = editTarget(event.target);

        if (!node || node.querySelector('img')) {
            return;
        }

        event.preventDefault();

        if (window.getSelection) {
            window.getSelection().removeAllRanges();
        }

        lookEnd();
        pointedNode = node;
        narrower = [];
        var thing = describe(node);
        thing.twice = true;
        send('picked', thing);
    });

    /*
     * Trying a look on the page, before anything is made: the drawer says what to show, only
     * this browser shows it, and it goes when the drawer says so or closes.
     */
    var pointedNode = null;
    var tried = [];

    function lookEnd() {
        tried.forEach(function (one) {
            if (one.style === null) {
                one.node.removeAttribute('style');
            } else {
                one.node.setAttribute('style', one.style);
            }
        });
        tried = [];
        partEnd();
    }

    function lookTry(data) {
        lookEnd();

        if (!pointedNode || !pointedNode.isConnected) {
            return;
        }

        var styles = data.styles && typeof data.styles === 'object' ? data.styles : {};
        var one = data.which === 'part' ? unitOf(pointedNode) || pointedNode : pointedNode;
        var nodes = data.scope === 'alike' ? findAll(likeIt(one)).slice(0, 200) : [one];
        var set = {};

        if (/^#[0-9a-f]{6}$/.test(styles.color)) {
            set.color = styles.color;
        }

        if (/^#[0-9a-f]{6}$/.test(styles.background)) {
            set['background-color'] = styles.background;
            set['background-image'] = 'none';
        }

        if (typeof styles.size === 'number' && styles.size >= 8 && styles.size <= 160) {
            set['font-size'] = Math.round(styles.size) + 'px';
        }

        if (styles.weight === 'bold' || styles.weight === 'normal') {
            set['font-weight'] = styles.weight === 'bold' ? '700' : '400';
        }

        if (styles.align === 'left' || styles.align === 'center' || styles.align === 'right') {
            set['text-align'] = styles.align;
        }

        var space = function (value) { return typeof value === 'number' && value >= 0 && value <= 400; };

        if (Array.isArray(styles.inside) && styles.inside.length === 4 && styles.inside.every(space)) {
            set.padding = styles.inside.map(function (side) { return Math.round(side) + 'px'; }).join(' ');
        }

        [['above', 'margin-top'], ['below', 'margin-bottom'], ['corner', 'border-radius']].forEach(function (one) {
            if (space(styles[one[0]])) {
                set[one[1]] = Math.round(styles[one[0]]) + 'px';
            }
        });

        if (typeof styles.font === 'string' && /^[A-Za-z0-9 ,"'_-]{2,300}$/.test(styles.font)) {
            set['font-family'] = styles.font;
        }

        if (data.hide === 'all' || (data.hide === 'phone' && window.innerWidth <= 767)) {
            set = { display: 'none' };
        }

        nodes.forEach(function (node) {
            tried.push({ node: node, style: node.getAttribute('style') });

            for (var name in set) {
                if (Object.prototype.hasOwnProperty.call(set, name)) {
                    node.style.setProperty(name, set[name], 'important');
                }
            }
        });
    }

    // The nearest part of the page with a name: an id, or a header, nav, main, aside or footer.
    function landmarkOf(node) {
        var at = node.parentElement;

        while (at && at !== document.body && at !== document.documentElement) {
            if (at.id && !ours(at) && at.id.length <= 60) {
                return '#' + at.id;
            }

            if (/^(header|nav|main|aside|footer)$/i.test(at.tagName)) {
                return at.tagName.toLowerCase();
            }

            at = at.parentElement;
        }

        return '';
    }

    // How the element looks now, in CSS words: colour, background, font, spacing. Computed by
    // the browser from the page's own stylesheets; nothing else is read.
    function lookOf(node) {
        var style = window.getComputedStyle(node);
        var parts = ['color ' + style.color];

        if (style.backgroundColor && style.backgroundColor !== 'rgba(0, 0, 0, 0)' && style.backgroundColor !== 'transparent') {
            parts.push('background ' + style.backgroundColor);
        }

        parts.push('font ' + style.fontSize + ' ' + style.fontWeight + ' ' + String(style.fontFamily || '').split(',')[0].replace(/["']/g, ''));
        parts.push('padding ' + style.padding);
        parts.push('margin ' + style.margin);

        return parts.join('; ').slice(0, 300);
    }

    function onMove(event) {
        var node = event.target;

        if (!node || node.nodeType !== 1 || ours(node)) {
            box.style.display = 'none';
            hovered = null;

            return;
        }

        hovered = node;
        var rect = node.getBoundingClientRect();
        box.style.display = 'block';
        box.style.left = Math.max(0, rect.left - 2) + 'px';
        box.style.top = Math.max(0, rect.top - 2) + 'px';
        box.style.width = (rect.width + 4) + 'px';
        box.style.height = (rect.height + 4) + 'px';
    }

    function onClick(event) {
        if (ours(event.target)) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        var node = hovered || event.target;

        if (node && node.nodeType === 1) {
            lookEnd();
            pointedNode = node;
            narrower = [];
            send('picked', describe(node));
        }

        // The press may have selected some text on the page; it was a point, not a selection.
        if (window.getSelection) {
            window.getSelection().removeAllRanges();
        }

        stopPicking(false);
    }

    function onKey(event) {
        if (event.key === 'Escape') {
            stopPicking(true);
        }
    }

    function swallow(event) {
        if (!ours(event.target)) {
            event.preventDefault();
            event.stopPropagation();
        }
    }

    function startPicking() {
        if (picking) {
            return;
        }

        picking = true;
        panel.classList.add('picking');
        pushPage();
        // At the foot of the page, so it never covers the site's own menu, with room added under
        // the page's last line so that can be scrolled clear of it too.
        hint.classList.add('on', 'low');
        roomBefore = document.body.style.paddingBottom;
        document.body.style.paddingBottom = 'calc(' + window.getComputedStyle(document.body).paddingBottom + ' + 96px)';
        // Focus leaves the drawer, so Esc reaches this page and Cancel is one Tab away.
        cancel.focus();
        document.addEventListener('mousemove', onMove, true);
        document.addEventListener('click', onClick, true);
        // Links and buttons must not act while the person is pointing.
        document.addEventListener('mousedown', swallow, true);
        document.addEventListener('mouseup', swallow, true);
        document.addEventListener('keydown', onKey, true);
    }

    function stopPicking(tellFrame) {
        if (!picking) {
            return;
        }

        picking = false;
        panel.classList.remove('picking');
        pushPage();
        hint.classList.remove('on', 'low');
        document.body.style.paddingBottom = roomBefore;
        box.style.display = 'none';
        hovered = null;
        document.removeEventListener('mousemove', onMove, true);
        document.removeEventListener('click', onClick, true);
        document.removeEventListener('mousedown', swallow, true);
        document.removeEventListener('mouseup', swallow, true);
        document.removeEventListener('keydown', onKey, true);

        if (tellFrame) {
            send('pick-cancelled', {});
        }
    }

