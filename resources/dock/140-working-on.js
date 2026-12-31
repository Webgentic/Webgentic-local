    /* In this part: Following the work: marking on the page what is being changed. */
    /* ------------------------------------------------------------- working on -- */

    /*
     * While the AI works, the part of the page it is working on is framed, and the page scrolls
     * to it. Two sources:
     *   - the part the person pointed at, framed from the start of the request;
     *   - each edit as it is made: the drawer works out from the edit where on the page it lands
     *     (the words it replaces, a class or an id round it, a stylesheet rule's selector) and
     *     sends that here as a "spot".
     * Nothing is guessed: an edit that cannot be found on this page moves nothing. Each place is
     * shown for at least WORK_DWELL, so a quick run of edits is still seen one by one, and a long
     * queue keeps only the newest. When the person scrolls the page themselves, it is not
     * scrolled for them again for a while: they are in charge of where they look.
     */
    var WORK_DWELL = 2600;
    var WORK_HANDS_OFF = 6000;
    var work = document.createElement('div');
    work.className = 'work';
    var workBadge = document.createElement('span');
    workBadge.textContent = 'Webgentic is working on this';
    work.appendChild(workBadge);
    var workNodes = [];
    var workQueue = [];
    var workTimer = null;
    var workWatching = false;
    var handsOnAt = 0;
    var workEnding = false;

    function noteHandsOn() {
        handsOnAt = Date.now();
    }

    function noteKeyScroll(event) {
        var target = event.target;
        var typing = target && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.nodeName || ''));

        if (!typing && /^(PageUp|PageDown|ArrowUp|ArrowDown|Home|End| )$/.test(event.key)) {
            noteHandsOn();
        }
    }

    function watchWork(on) {
        if (on === workWatching) {
            return;
        }

        workWatching = on;
        var how = on ? 'addEventListener' : 'removeEventListener';
        window[how]('scroll', placeWork, true);
        window[how]('resize', placeWork);
        window[how]('wheel', noteHandsOn, { passive: true });
        window[how]('touchmove', noteHandsOn, { passive: true });
        window[how]('keydown', noteKeyScroll, true);
    }

    function shownOnPage(node) {
        if (!node || !document.contains(node) || ours(node)) {
            return false;
        }

        // The answer inside a closed question still has a size in some browsers (its content is
        // skipped, not removed): checkVisibility says whether it is really drawn.
        if (typeof node.checkVisibility === 'function' && !node.checkVisibility({ visibilityProperty: true })) {
            return false;
        }

        var rect = node.getBoundingClientRect();

        return rect.width > 0 && rect.height > 0 && window.getComputedStyle(node).visibility !== 'hidden';
    }

    function areaOf(nodes) {
        var area = null;

        nodes.forEach(function (node) {
            if (!shownOnPage(node)) {
                return;
            }

            var rect = node.getBoundingClientRect();
            area = area ? {
                left: Math.min(area.left, rect.left),
                top: Math.min(area.top, rect.top),
                right: Math.max(area.right, rect.right),
                bottom: Math.max(area.bottom, rect.bottom)
            } : { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom };
        });

        return area;
    }

    function placeWork() {
        var area = areaOf(workNodes);

        if (!area) {
            work.classList.remove('on');

            return;
        }

        work.classList.add('on');
        work.style.left = Math.max(0, area.left - 6) + 'px';
        work.style.top = Math.max(0, area.top - 6) + 'px';
        work.style.width = (area.right - area.left + 12) + 'px';
        work.style.height = (area.bottom - area.top + 12) + 'px';
        work.classList.toggle('below', area.top < 40);
    }

    // Plain lower-case words, with curly quotes and no-break spaces made plain, for matching.
    function plainWords(value) {
        return squash(String(value).replace(/[‘’]/g, '\'').replace(/[“”]/g, '"').replace(/ /g, ' ')).toLowerCase();
    }

    // The element whose own text holds these words: the text node that has them, then its
    // element, one level up while that element is a tiny inline piece of a larger line.
    function elementWithWords(words, part) {
        var want = plainWords(words);

        if (want.length < 6) {
            return null;
        }

        var nodes = textNodes();

        for (var i = 0; i < nodes.length; i++) {
            if ((part && !part.contains(nodes[i])) || plainWords(nodes[i].nodeValue).indexOf(want) === -1) {
                continue;
            }

            var element = nodes[i].parentNode;

            // Up a level while the part is hidden (an answer inside a closed question shows as
            // its question) or a tiny inline piece, at most four levels and never the whole page.
            for (var up = 0; up < 4 && element && element.parentNode && element.parentNode !== document.body
                && (!shownOnPage(element) || element.getBoundingClientRect().width < 60); up++) {
                element = element.parentNode;
            }

            if (shownOnPage(element)) {
                return element;
            }
        }

        return null;
    }

    // Where a selector lands: one element, or a row of siblings that fits on the screen (three
    // cards in a row are one place), preferring what is already in view.
    function placeOfSelector(selector) {
        var list = [];

        try {
            list = Array.prototype.filter.call(document.querySelectorAll(selector), shownOnPage);
        } catch (e) {
            return [];
        }

        if (!list.length || list.length > 60) {
            return [];
        }

        var inView = list.filter(function (node) {
            var rect = node.getBoundingClientRect();

            return rect.bottom > 0 && rect.top < window.innerHeight;
        });
        var first = inView[0] || list[0];
        var row = list.filter(function (node) { return node.parentNode === first.parentNode; }).slice(0, 8);
        var area = areaOf(row);

        if (row.length > 1 && area && area.bottom - area.top <= window.innerHeight * 0.8) {
            return row;
        }

        return [first];
    }

    function placeOfSpot(spot) {
        var found = [];
        // A product's words: in its description, where the theme has that part.
        var part = spot.selectors[0] === '#tab-description' && document.getElementById('tab-description');

        spot.words.some(function (words) {
            var element = elementWithWords(words, part);

            found = element ? [element] : [];

            return element;
        });

        function bySelector(selector) {
            found = placeOfSelector(selector);

            return found.length > 0;
        }

        if (!found.length && !spot.selectors.some(bySelector)) {
            spot.vars.some(function (name) { return selectorsUsingVar(name).some(bySelector); });
        }

        // A place as big as the page says nothing about where the work is.
        var area = areaOf(found);

        if (area && area.bottom - area.top > window.innerHeight * 2.5) {
            return [];
        }

        return found;
    }

    function bringIntoView(nodes) {
        // Somebody reading with the drawer closed is left where they are.
        if (!drawerOpen()) {
            return;
        }

        var area = areaOf(nodes);

        if (!area || Date.now() - handsOnAt < WORK_HANDS_OFF) {
            return;
        }

        var height = area.bottom - area.top;
        var margin = 80;

        if (area.top >= margin && area.bottom <= window.innerHeight - margin) {
            return;
        }

        // Centred when it fits; otherwise its top a little below the top of the window.
        var by = height < window.innerHeight - 2 * margin
            ? area.top + height / 2 - window.innerHeight / 2
            : area.top - margin;
        var smooth = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        window.scrollBy({ top: by, left: 0, behavior: smooth ? 'smooth' : 'auto' });
    }

    function showSpot(spot) {
        var nodes = placeOfSpot(spot);

        if (!nodes.length) {
            return false;
        }

        workNodes = nodes;
        workBadge.textContent = workEnding ? done(spot.label) : (spot.label || 'The AI is changing this');
        work.classList.remove('moved');
        void work.offsetWidth;
        work.classList.add('moved');
        bringIntoView(nodes);
        placeWork();

        return true;
    }

    function nextSpot() {
        workTimer = null;

        while (workQueue.length) {
            if (showSpot(workQueue.shift())) {
                // After the step has ended, the places still waiting are shown more briefly.
                workTimer = window.setTimeout(nextSpot, workEnding ? WORK_DWELL * 0.6 : WORK_DWELL);

                return;
            }
        }

        if (workEnding) {
            clearWork();
        }
    }

    // The selectors of this page's own stylesheet rules that use a variable (--brand), from the
    // stylesheets the browser has loaded from this site. Another site's sheet cannot be read.
    function selectorsUsingVar(name) {
        var found = [];
        var use = 'var(' + name;

        function walk(rules) {
            Array.prototype.forEach.call(rules || [], function (rule) {
                if (found.length >= 4) {
                    return;
                }

                if (rule.cssRules && !rule.selectorText) {
                    walk(rule.cssRules);
                } else if (rule.selectorText && rule.style && rule.style.cssText.indexOf(use) !== -1) {
                    rule.selectorText.split(',').forEach(function (one) {
                        var plain = one.replace(/::?(hover|focus|focus-visible|focus-within|active|visited|before|after|placeholder)\b/gi, '').trim();

                        if (plain && found.indexOf(plain) === -1 && !/^(html|body|:root|\*)$/i.test(plain) && found.length < 4) {
                            found.push(plain);
                        }
                    });
                }
            });
        }

        Array.prototype.forEach.call(document.styleSheets, function (sheet) {
            var rules = null;

            try {
                rules = sheet.cssRules;
            } catch (e) {
                rules = null;
            }

            walk(rules);
        });

        return found;
    }

    function cleanSpot(spot) {
        if (!spot || typeof spot !== 'object') {
            return null;
        }

        var strings = function (list, most, longest) {
            return (Array.isArray(list) ? list : []).filter(function (value) {
                return typeof value === 'string' && value.length > 0 && value.length <= longest;
            }).slice(0, most);
        };
        var clean = {
            words: strings(spot.words, 3, 300),
            selectors: strings(spot.selectors, 4, 200),
            vars: strings(spot.vars, 4, 64).filter(function (name) { return /^--[A-Za-z0-9_-]+$/.test(name); }),
            label: typeof spot.label === 'string' ? squash(spot.label).slice(0, 60) : ''
        };

        return clean.words.length || clean.selectors.length || clean.vars.length ? clean : null;
    }

    function startWork(data) {
        watchWork(true);
        workEnding = false;

        var selector = typeof data.selector === 'string' ? data.selector.slice(0, 300) : '';

        if (selector) {
            // The part the person pointed at.
            var words = typeof data.text === 'string' ? squash(data.text).slice(0, 60) : '';
            var nodes = [];

            try {
                nodes = document.querySelectorAll(selector);
            } catch (e) {
                nodes = [];
            }

            var list = Array.prototype.filter.call(nodes, function (node) { return !ours(node); });
            var pointed = list.filter(function (node) {
                return words && textOf(node).indexOf(words) === 0;
            })[0] || list[0] || null;

            if (pointed) {
                workNodes = [pointed];
                workBadge.textContent = 'Webgentic is working on this';
                bringIntoView(workNodes);
                placeWork();
            }
        }

        if (Array.isArray(data.spots)) {
            data.spots.slice(0, 6).forEach(function (spot) {
                var clean = cleanSpot(spot);

                if (clean) {
                    workQueue.push(clean);
                }
            });

            while (workQueue.length > 3) {
                workQueue.shift();
            }

            if (!workTimer) {
                nextSpot();
            }
        }
    }

    // The step has ended: it has happened.
    function done(label) {
        return String(label || 'Changed').replace(/^(Chang|Add)ing /, '$1ed ');
    }

    // Places still waiting are shown first, briefly. After Stop the frame goes at once.
    function endWork(stopped) {
        var words = done(workBadge.textContent);

        if (stopped || !workNodes.length || (!workTimer && words === workBadge.textContent)) {
            clearWork();
        } else if (!workEnding) {
            workEnding = true;
            workBadge.textContent = words;
            window.clearTimeout(workTimer);
            workTimer = window.setTimeout(nextSpot, WORK_DWELL * 0.6);
        }
    }

    function clearWork() {
        workEnding = false;
        workNodes = [];
        workQueue = [];

        window.clearTimeout(workTimer);
        workTimer = null;
        work.classList.remove('on');
        watchWork(false);
    }

    root.appendChild(editBox);
    root.appendChild(editHint);
    root.appendChild(tray);
    root.appendChild(work);

