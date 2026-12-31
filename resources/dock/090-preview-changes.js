    /* In this part: Ending a preview, and swapping changed words, parts and classes in and out. */
    // `published`: the whole change has just gone live and the page reloads in a moment, so what
    // the page shows is left as it is (it is the live page now) instead of flashing the old one.
    function endPreview(tellFrame, quiet, published) {
        stepOver();
        var state = readPreview();
        var wasRendered = state && renderedChange() === state.change && !quiet;

        write('session', KEY_PREVIEW, null);
        clearCookie();

        if (published) {
            peekLive(false);
            previewStyles = [];
            replacedText = [];
            changedClasses = [];
            swappedBlocks = [];
            marked = [];
            marks.textContent = '';
        } else {
            undoInPage();
        }
        bar.classList.remove('on');
        fitBarRoom();
        showDrafts();
        renderTray();

        if (tellFrame) {
            send('preview-ended', {});
        }

        if (wasRendered && tellFrame) {
            write('session', KEY_OPEN, panel.classList.contains('open') ? '1' : null);
            window.location.reload();
        }
    }

    backToLive.addEventListener('click', function () {
        endPreview(true);
    });

    function nextMark() {
        if (!marked.length) {
            return;
        }

        // Going to a change shows the outlines again: the pulse is how it is found.
        setOutlines(true);
        markIndex = (markIndex + 1) % marked.length;
        var node = marked[markIndex];
        node.scrollIntoView({ block: 'center', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        window.setTimeout(function () {
            placeMarks(markIndex);
        }, 350);
    }

    showChanged.addEventListener('click', nextMark);

    function setOutlines(on) {
        outlinesOn = on;
        outlineButton.setAttribute('aria-pressed', on ? 'true' : 'false');
        outlineButton.replaceChild(svgIcon(on ? 'boxOn' : 'boxOff'), outlineButton.firstChild);
        marks.classList.toggle('peek', peeking || !on);
    }

    outlineButton.addEventListener('click', function () {
        setOutlines(!outlinesOn);
    });

    function applyPreview(state, fresh) {
        var rendered = renderedChange() === state.change;
        hideDrafts();

        if (state.server && !rendered) {
            // The site did not render the copy (another browser, the cookie refused, a cache,
            // or open_basedir): show what can be shown here instead.
            clearCookie();
        }

        state.css.forEach(swapStylesheet);
        // Whole elements first, then wording, so wording never lands inside a swapped element twice.
        if (!state.server || !rendered) {
            swapBlocks(state.blocks || []);
        }

        replaceText(state.text.concat(state.server && !rendered ? state.fallback : []));
        findMarks(state.highlight);

        var what = state.title || 'a change';
        barTitle.textContent = 'Private draft: ' + what;
        barTitle.title = 'Private draft: ' + what;
        previewWords = state.failed ? 'This one did not pass a check. Open the drawer to see why.'
            : state.unseen ? 'This one shows only once published.' : state.server && !rendered
            ? 'Visitors cannot see it. This page could not show the template changes, only stylesheets and wording.'
            : 'Visitors cannot see it.';
        barState.textContent = previewWords;
        changesGroup.hidden = marked.length === 0;
        // A page the site rendered from the private copy cannot show the live version in place.
        versionGroup.hidden = (state.server && rendered)
            || !(previewStyles.length || replacedText.length || changedClasses.length || swappedBlocks.length);

        if (!mirror) {
            walkDraw(state.place);
            bar.classList.add('on');
            fitBar();
            fitBarRoom();

            var pressed = read('session', KEY_STEP);

            if (pressed) {
                write('session', KEY_STEP, null);
                (pressed === 'back' ? walkBack : walkNext).focus({ preventScroll: true });
            }
        }

        renderTray();

        if (fresh || !drawerOpen()) {
            placeMarks(marked.length ? 0 : -1);
        } else {
            placeMarks();
        }

        if (state.go && !mirror) {
            // Once: a later page of the same preview stays where the person left it.
            state.go = false;
            write('session', KEY_PREVIEW, JSON.stringify(state));
            goToChange(state.change);
        }
    }

    // The first change, brought into view once the drawer has moved away (0.18 s) and the page has
    // its pictures, so it does not slide off again: 2.5 s after the press at the latest.
    function goToChange(change) {
        var go = function () {
            var now = readPreview();

            if (now && now.change === change && markIndex === -1) {
                nextMark();
            }
        };

        if (document.readyState === 'complete') {
            window.setTimeout(go, 200);

            return;
        }

        window.addEventListener('load', function () { window.setTimeout(go, 200); }, { once: true });
        window.setTimeout(go, 2500);
    }

    // The link to the live stylesheet a staged file replaces: the link at the address the
    // daemon worked out from the document root, else one whose address ends in the file's path.
    // With no such link (Drupal and others combine stylesheets into one generated file), the
    // new stylesheet goes after every other one, so its rules win over the old ones.
    function swapStylesheet(item) {
        var path = '/' + item.path.replace(/^\/+/, '');
        var address = typeof item.url === 'string' && item.url.charAt(0) === '/' ? item.url : '';
        var links = document.querySelectorAll('link[rel~="stylesheet"][href]');
        var matched = null;

        Array.prototype.forEach.call(links, function (link) {
            if (matched) {
                return;
            }

            var url;

            try {
                url = new URL(link.href, window.location.href);
            } catch (e) {
                return;
            }

            if (url.origin !== window.location.origin) {
                return;
            }

            var linked = decodeURIComponent(url.pathname);

            if (address && linked === address) {
                matched = { link: link, url: url };

                return;
            }

            // The same path, or one ending in the other (a site in a sub-folder, or a file below
            // the document root). An ending must hold a folder as well as the name, so a
            // theme's style.css never matches the site's /style.css by name alone.
            var shorter = linked.length < path.length ? linked : path;
            var ends = path.slice(-linked.length) === linked || linked.slice(-path.length) === path;

            if (linked === path || (ends && shorter.split('/').length > 2)) {
                matched = { link: link, url: url };
            }
        });

        var baseHref;

        try {
            baseHref = matched ? matched.url.href : new URL(address || path, window.location.origin).href;
        } catch (e) {
            return;
        }

        // A <style> resolves url() against the page, not the stylesheet, so relative addresses
        // are made absolute from where the stylesheet lives.
        var css = item.css.replace(/url\(\s*(['"]?)([^'")]+)\1\s*\)/gi, function (all, quote, ref) {
            if (/^(?:[a-z]+:|\/\/|#)/i.test(ref)) {
                return all;
            }

            try {
                return 'url(' + quote + new URL(ref, baseHref).href + quote + ')';
            } catch (e) {
                return all;
            }
        });

        var style = document.createElement('style');
        style.setAttribute('data-webgentic-preview', item.path);
        style.textContent = css;

        if (!matched) {
            (document.head || document.documentElement).appendChild(style);
            previewStyles.push({ link: null, style: style, media: '' });

            return;
        }

        matched.link.parentNode.insertBefore(style, matched.link.nextSibling);
        previewStyles.push({ link: matched.link, style: style, media: matched.link.media });
        // The live sheet is switched off rather than removed, so ending the preview is instant.
        matched.link.media = 'not all';
    }

    function textNodes() {
        var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
            acceptNode: function (node) {
                var parent = node.parentNode;

                if (!parent || ours(parent) || /^(SCRIPT|STYLE|NOSCRIPT|TEXTAREA)$/.test(parent.nodeName)) {
                    return NodeFilter.FILTER_REJECT;
                }

                return node.nodeValue && node.nodeValue.trim() ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP;
            }
        });
        var list = [];

        while (walker.nextNode() && list.length < 20000) {
            list.push(walker.currentNode);
        }

        return list;
    }

    function squash(value) {
        return String(value).replace(/\s+/g, ' ').trim();
    }

    /*
     * Whole elements swapped in place: a new section, a moved item, a link added round a phone
     * number. The daemon sends each element's markup before and after; it has already refused
     * anything that could run (a script, a frame, a form, a handler). Here the old markup finds
     * its element on the page by tag, class, id and words; the new markup is parsed in a separate
     * inert document (nothing in it loads or runs there), cleaned again, and only then put into
     * the page. An element not on this page is skipped, as wording is.
     */
    var BLOCK_DROP = 'script,iframe,frame,frameset,object,embed,applet,portal,base,meta,link,style,template,noscript';

    function blockElement(markup) {
        var doc = new DOMParser().parseFromString('<template>' + markup + '</template>', 'text/html');
        var holder = doc.querySelector('template');

        return holder && holder.content ? holder.content.firstElementChild : null;
    }

    function ownAddress(value) {
        try {
            // As the browser resolves it: a <base> on the page moves where a relative address goes.
            return new URL(value, document.baseURI).origin === window.location.origin;
        } catch (error) {
            return false;
        }
    }

    function cleanBlock(root) {
        Array.prototype.forEach.call(root.querySelectorAll(BLOCK_DROP), function (node) {
            node.parentNode.removeChild(node);
        });
        // An SVG animation can point a link somewhere, or add a handler, once it is on the page.
        Array.prototype.forEach.call(root.querySelectorAll('*'), function (node) {
            var target = String(node.getAttribute('attributeName') || '').trim().toLowerCase();

            if (/^(animate|animatetransform|animatemotion|set)$/i.test(node.localName) && /^((xlink:)?href$|on)/.test(target)) {
                node.parentNode.removeChild(node);
            }
        });
        [root].concat(Array.prototype.slice.call(root.querySelectorAll('*'))).forEach(function (node) {
            Array.prototype.slice.call(node.attributes).forEach(function (attribute) {
                var name = attribute.name.toLowerCase();
                var value = String(attribute.value).replace(/[\s\u0000-\u001f]+/g, '').toLowerCase();

                // Alpine, Vue, htmx, Knockout and Magento run these once the block is on the page.
                if (name.indexOf('on') === 0 || name === 'srcdoc' || name === 'formaction'
                    || /^(x-|@|:|v-|hx-|data-hx-|data-bind$|data-mage-init$)/.test(name)
                    || (name === 'action' && !ownAddress(attribute.value))
                    || (/^(href|src|action|xlink:href|poster|data)$/.test(name) && /^(javascript|vbscript|data:text\/html)/.test(value))) {
                    node.removeAttribute(attribute.name);
                }
            });
        });

        return root;
    }

    function blockKey(element) {
        return element.tagName.toLowerCase() + '|' + squash(element.getAttribute('class') || '') + '|'
            + (element.id || '') + '|' + squash(element.textContent || '');
    }

    function swapBlocks(blocks) {
        blocks.forEach(function (block) {
            var before = blockElement(block.before);
            var after = blockElement(block.after);

            if (!before || !after || BLOCK_DROP.split(',').indexOf(after.tagName.toLowerCase()) !== -1) {
                return;
            }

            var key = blockKey(before);
            var found = null;

            Array.prototype.some.call(document.body.getElementsByTagName(before.tagName), function (node) {
                if (!ours(node) && blockKey(node) === key) {
                    found = node;

                    return true;
                }

                return false;
            });

            if (!found || !found.parentNode) {
                return;
            }

            var shown = document.importNode(cleanBlock(after), true);
            found.parentNode.replaceChild(shown, found);
            swappedBlocks.push({ live: found, shown: shown });
        });
    }

    // Put the live elements back (`on` false) or the preview's again (`on` true), newest first.
    function showBlocks(on) {
        for (var i = swappedBlocks.length - 1; i >= 0; i -= 1) {
            var pair = swappedBlocks[i];
            var from = on ? pair.live : pair.shown;
            var to = on ? pair.shown : pair.live;

            if (from.parentNode) {
                from.parentNode.replaceChild(to, from);
            }
        }
    }

    // Wording swapped in place: a text node that reads exactly the old wording, or, for longer
    // wording, one that contains it. Every node changed is remembered and put back at the end.
    // A value a template prints inside a <style> (a colour, say) is swapped there as text too:
    // setting a style element's text never creates elements or runs anything.
    function replaceText(pairs) {
        if (!pairs.length) {
            return;
        }

        Array.prototype.forEach.call(document.querySelectorAll('style'), function (style) {
            if (ours(style) || style.hasAttribute('data-webgentic-preview') || !style.firstChild) {
                return;
            }

            var node = style.firstChild;
            var value = node.nodeValue || '';
            var changed = value;

            pairs.forEach(function (pair) {
                if (pair.before.length >= 4 && changed.indexOf(pair.before) !== -1) {
                    changed = changed.split(pair.before).join(pair.after);
                }
            });

            if (changed !== value) {
                replacedText.push({ node: node, value: value });
                node.nodeValue = changed;
            }
        });

        var nodes = textNodes();
        // Wording found exactly somewhere on the page is changed only there: a longer text that
        // merely contains it (an address that starts with the old heading) is left alone.
        var exact = pairs.map(function (pair) {
            return nodes.some(function (node) { return sitsIn(node, pair) && squash(node.nodeValue) === pair.before; });
        });

        nodes.forEach(function (node) {
            var value = squash(node.nodeValue);

            for (var i = 0; i < pairs.length; i++) {
                var pair = pairs[i];
                var whole = value === pair.before;

                if (!sitsIn(node, pair)) {
                    continue;
                }

                if (!whole && (exact[i] || pair.before.length < 12 || value.indexOf(pair.before) === -1)) {
                    continue;
                }

                if (pair.before !== pair.after) {
                    replacedText.push({ node: node, value: node.nodeValue });
                    node.nodeValue = whole
                        ? node.nodeValue.replace(/\S[\s\S]*\S|\S/, pair.after)
                        : squash(node.nodeValue).split(pair.before).join(pair.after);
                }

                if (whole && pair.tag) {
                    changeClass(node.parentNode, pair);
                }

                break;
            }
        });
    }

    // The template changed this element's class: take away the classes it lost and add the
    // ones it gained, leaving any a script on the page added. Put back at the end.
    function changeClass(element, pair) {
        if (!element || element.nodeType !== 1 || element.tagName.toLowerCase() !== pair.tag) {
            return;
        }

        var was = pair.was.split(/\s+/).filter(Boolean);
        var now = pair.cls.split(/\s+/).filter(Boolean);
        changedClasses.push({ element: element, value: element.getAttribute('class') });

        was.forEach(function (name) {
            if (now.indexOf(name) === -1) {
                element.classList.remove(name);
            }
        });
        now.forEach(function (name) {
            element.classList.add(name);
        });
    }

    function findMarks(wording) {
        marked = [];
        markIndex = -1;

        if (!wording.length) {
            return;
        }

        // A site prints quotes and dashes its own way (WordPress curls them): they are the same words.
        var plain = function (value) {
            return squash(value).replace(/[\u2018\u2019\u2032]/g, '\'').replace(/[\u201c\u201d\u2033]/g, '"')
                .replace(/[\u2013\u2014]/g, '-').replace(/\u2026/g, '...');
        };
        var nodes = textNodes();
        wording = wording.map(plain);
        var exact = wording.map(function (words) {
            return nodes.some(function (node) { return plain(node.nodeValue) === words; });
        });

        nodes.forEach(function (node) {
            if (marked.length >= 20) {
                return;
            }

            var value = plain(node.nodeValue);

            for (var i = 0; i < wording.length; i++) {
                if (value === wording[i] || (!exact[i] && wording[i].length >= 12 && value.indexOf(wording[i]) !== -1)) {
                    var element = node.parentNode;

                    if (element && marked.indexOf(element) === -1) {
                        marked.push(element);
                    }

                    break;
                }
            }
        });
    }

    // Draw an outline round each changed part; `flash` makes one of them pulse.
    function placeMarks(flash) {
        marks.textContent = '';

        if (!bar.classList.contains('on')) {
            return;
        }

        marked.forEach(function (node, index) {
            var rect = node.getBoundingClientRect();

            if (!rect.width && !rect.height) {
                return;
            }

            var mark = document.createElement('div');
            mark.className = 'mark' + (index === flash ? ' flash' : '');
            mark.style.left = (rect.left - 8) + 'px';
            mark.style.top = (rect.top - 6) + 'px';
            mark.style.width = (rect.width + 16) + 'px';
            mark.style.height = (rect.height + 12) + 'px';
            marks.appendChild(mark);
        });
    }

    // The outlines are fixed to the window, so they are moved when the page scrolls.
    var scrollQueued = false;

    window.addEventListener('scroll', function () {
        if (!marked.length || scrollQueued) {
            return;
        }

        scrollQueued = true;
        window.requestAnimationFrame(function () {
            scrollQueued = false;
            placeMarks();
        });
    }, { passive: true });

    var peeking = false;
    var peekSaved = [];
    // What the bar says about the preview, put back when the person goes from the live page to
    // the draft again.
    var previewWords = '';

    // Live page on: the preview is taken off the page, in place, until Draft is pressed.
    function peekLive(on) {
        if (on === peeking || (on && versionGroup.hidden)) {
            return;
        }

        peeking = on;
        peekButton.setAttribute('aria-pressed', on ? 'true' : 'false');
        draftButton.setAttribute('aria-pressed', on ? 'false' : 'true');
        bar.classList.toggle('live', on);
        marks.classList.toggle('peek', on || !outlinesOn);

        previewStyles.forEach(function (item) {
            item.style.media = on ? 'not all' : '';

            if (item.link) {
                item.link.media = on ? (item.media || 'all') : 'not all';
            }
        });

        if (on) {
            // What the preview shows now, to put back; then the live page's own values, newest
            // first so a node changed twice ends on its first value.
            peekSaved = replacedText.map(function (saved) { return { node: saved.node, value: saved.node.nodeValue }; })
                .concat(changedClasses.map(function (saved) { return { element: saved.element, value: saved.element.getAttribute('class') }; }));

            for (var i = replacedText.length - 1; i >= 0; i -= 1) {
                replacedText[i].node.nodeValue = replacedText[i].value;
            }

            for (var j = changedClasses.length - 1; j >= 0; j -= 1) {
                setClass(changedClasses[j].element, changedClasses[j].value);
            }

            showBlocks(false);
            barState.textContent = 'Showing the live page, as visitors see it now.';

            return;
        }

        showBlocks(true);
        peekSaved.forEach(function (saved) {
            if (saved.node) {
                saved.node.nodeValue = saved.value;
            } else {
                setClass(saved.element, saved.value);
            }
        });
        peekSaved = [];
        barState.textContent = previewWords;
    }

    function setClass(element, value) {
        if (value === null) {
            element.removeAttribute('class');
        } else {
            element.setAttribute('class', value);
        }
    }

    draftButton.addEventListener('click', function () {
        peekLive(false);
    });
    peekButton.addEventListener('click', function () {
        peekLive(true);
    });

    function undoInPage() {
        peekLive(false);
        while (previewStyles.length) {
            var swapped = previewStyles.pop();

            if (swapped.link) {
                swapped.link.media = swapped.media || '';

                if (!swapped.media) {
                    swapped.link.removeAttribute('media');
                }
            }

            if (swapped.style.parentNode) {
                swapped.style.parentNode.removeChild(swapped.style);
            }
        }

        while (replacedText.length) {
            var saved = replacedText.pop();
            saved.node.nodeValue = saved.value;
        }

        while (changedClasses.length) {
            var before = changedClasses.pop();

            if (before.value === null) {
                before.element.removeAttribute('class');
            } else {
                before.element.setAttribute('class', before.value);
            }
        }

        showBlocks(false);
        swappedBlocks = [];

        marked = [];
        marks.textContent = '';
    }

