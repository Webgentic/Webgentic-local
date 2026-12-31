    /* In this part: Small helpers: hidden characters made visible, file names, icons, buttons and dates. */
    // BEGIN visibleText
    // Characters that change how text looks without changing what it is: bidirectional
    // controls (a file name that displays "gpj.exe" as "exe.jpg"), zero-width characters
    // (two paths that look the same and are not) and other control characters. Tab and
    // newline are ordinary layout and are left alone.
    var HIDDEN_CHARS = /[\u0000-\u0008\u000B-\u001F\u007F-\u009F\u200B-\u200F\u2028\u2029\u202A-\u202E\u2060\u2066-\u2069\uFEFF]/;
    var HIDDEN_CHARS_G = new RegExp(HIDDEN_CHARS.source, 'g');

    function visibleText(value) {
        return String(value).replace(HIDDEN_CHARS_G, function (character) {
            return '\u2039U+' + ('0000' + character.charCodeAt(0).toString(16).toUpperCase()).slice(-4) + '\u203A';
        });
    }
    // END visibleText

    // Put text in a node as text, with each hidden character shown as a visible token. The
    // tokens get their own span so they stand out from the words around them.
    function setText(node, value) {
        var text = String(value);
        node.textContent = '';

        if (!HIDDEN_CHARS.test(text)) {
            node.textContent = text;

            return node;
        }

        var last = 0;
        text.replace(HIDDEN_CHARS_G, function (character, index) {
            if (index > last) {
                node.appendChild(document.createTextNode(text.slice(last, index)));
            }

            node.appendChild(el('span', 'ctl', visibleText(character)));
            last = index + 1;

            return character;
        });

        if (last < text.length) {
            node.appendChild(document.createTextNode(text.slice(last)));
        }

        return node;
    }

    // A file path: always left to right, and isolated so that right-to-left characters in a
    // path cannot reorder the words around it.
    function pathNode(path) {
        var node = document.createElement('bdi');
        node.setAttribute('dir', 'ltr');
        node.className = 'path';

        return setText(node, path);
    }

    // A file by its path, or page content (an edit made on the page) by its name. Simple view
    // says what the file is in plain words ("The footer (footer.php)", "Styles (style.css)")
    // and leaves the folders out; Detailed shows the path, to find it in an editor.
    function diffName(diff) {
        if (diff && diff.label) {
            return el('span', 'path content-name', 'Page content: ' + diff.label);
        }

        var both = el('span', 'file-name');
        var path = pathNode(diff.path);
        path.classList.add('detail-only');
        both.appendChild(path);
        var plain = el('span', 'plain-name simple-only', plainFileName(diff.path));
        plain.title = diff.path;
        both.appendChild(plain);

        return both;
    }

    // A file's name for a person who does not read code: the part of the page when it is known,
    // else what kind of file it is, then the file's own name without its folders.
    function plainFileName(path) {
        var name = String(path || '').split('/').pop();
        var place = plainPlace(path).replace(/, on every page$/, '');
        var kind = place ? place.charAt(0).toUpperCase() + place.slice(1)
            : /\.(css|scss|less)$/i.test(name) ? 'Styles'
            : /\.(js|mjs)$/i.test(name) ? 'A script'
            : /\.(png|jpe?g|gif|webp|svg|avif|ico)$/i.test(name) ? 'A picture'
            : '';

        return kind ? kind + ' (' + name + ')' : name;
    }

    function diffWords(diff) {
        return diff && diff.label ? 'page content ' + diff.label : diff.path;
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (text !== undefined && text !== null) {
            setText(node, text);
        }

        return node;
    }

    /*
     * Line icons, the same shapes as in src/Http/View.php. Drawn as SVG elements one by one,
     * so no markup string ever reaches the page.
     */
    var SVG_NS = 'http://www.w3.org/2000/svg';
    var ICONS = {
        window: [['rect', { x: '3', y: '4', width: '18', height: '16', rx: '2.5' }], ['rect', { x: '12.5', y: '10.5', width: '5.5', height: '6.5', rx: '1', fill: 'currentColor', stroke: 'none' }]],
        activity: [['polyline', { points: '22 12 18 12 15 21 9 3 6 12 2 12' }]],
        alert: [['circle', { cx: '12', cy: '12', r: '9' }], ['path', { d: 'M12 8v4' }], ['circle', { cx: '12', cy: '16', r: '0.8', fill: 'currentColor' }]],
        check: [['path', { d: 'M5 13l4 4L19 7' }]],
        // The AI: a four-point spark and a small one, on every button that sends work to it.
        ai: [['path', { d: 'M11 3l1.9 5.6L18.5 10.5l-5.6 1.9L11 18l-1.9-5.6L3.5 10.5l5.6-1.9z' }], ['path', { d: 'M18.5 14.5l.8 2.2 2.2.8-2.2.8-.8 2.2-.8-2.2-2.2-.8 2.2-.8z' }]],
        chev: [['path', { d: 'M9 18l6-6-6-6' }]],
        close: [['path', { d: 'M18 6L6 18M6 6l12 12' }]],
        minus: [['path', { d: 'M5 12h14' }]],
        ring: [['circle', { cx: '12', cy: '12', r: '8' }]],
        clock: [['circle', { cx: '12', cy: '12', r: '9' }], ['path', { d: 'M12 7v5l3 2' }]],
        eye: [['path', { d: 'M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6z' }], ['circle', { cx: '12', cy: '12', r: '2.5' }]],
        external: [['path', { d: 'M14 3h7v7' }], ['path', { d: 'M10 14L21 3' }], ['path', { d: 'M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6' }]],
        file: [['path', { d: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z' }], ['path', { d: 'M14 2v6h6' }]],
        heading: [['path', { d: 'M5 5v14M19 5v14M5 12h14' }]],
        plus: [['path', { d: 'M12 5v14M5 12h14' }]],
        bigger: [['path', { d: 'M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5' }]],
        smaller: [['path', { d: 'M9 4v5H4M20 9h-5V4M15 20v-5h5M4 15h5v5' }]],
        target: [['circle', { cx: '12', cy: '12', r: '7' }], ['path', { d: 'M12 2v4M12 18v4M2 12h4M18 12h4' }]],
        expand: [['path', { d: 'M9 4H4v5M20 15v5h-5M4 4l6 6M20 20l-6-6' }]],
        swap: [['path', { d: 'M8 4v16M4 8l4-4 4 4' }], ['path', { d: 'M16 20V4M12 16l4 4 4-4' }]],
        refresh: [['path', { d: 'M21 12a9 9 0 1 1-2.64-6.36' }], ['path', { d: 'M21 3v6h-6' }]],
        spell: [['path', { d: 'M12 20h9' }], ['path', { d: 'M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z' }]],
        // A note on a change: a sheet with lines, so it is not mistaken for "Edit" on the page.
        note: [['path', { d: 'M6 3h9l4 4v14H6z' }], ['path', { d: 'M15 3v4h4' }], ['path', { d: 'M9 12h7M9 16h5' }]],
        link: [['path', { d: 'M10 14a4.5 4.5 0 0 0 6.4 0l3.2-3.2a4.5 4.5 0 0 0-6.4-6.4l-1.1 1.1' }], ['path', { d: 'M14 10a4.5 4.5 0 0 0-6.4 0l-3.2 3.2a4.5 4.5 0 0 0 6.4 6.4l1.1-1.1' }]],
        bookmark: [['path', { d: 'M6 3h12v18l-6-4-6 4z' }]],
        keyboard: [['rect', { x: '2', y: '6', width: '20', height: '12', rx: '2' }], ['path', { d: 'M6 10h.01M10 10h.01M14 10h.01M18 10h.01M7 14h10' }]],
        undo: [['path', { d: 'M9 14L4 9l5-5' }], ['path', { d: 'M4 9h10.5a5.5 5.5 0 0 1 0 11H11' }]],
        redo: [['path', { d: 'M15 14l5-5-5-5' }], ['path', { d: 'M20 9H9.5a5.5 5.5 0 0 0 0 11H13' }]],
        copy: [['rect', { x: '9', y: '9', width: '12', height: '12', rx: '2' }], ['path', { d: 'M5 15H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v1' }]],
        download: [['path', { d: 'M12 3v12' }], ['path', { d: 'M7 10l5 5 5-5' }], ['path', { d: 'M5 21h14' }]],
        palette: [['circle', { cx: '12', cy: '12', r: '9' }], ['circle', { cx: '8', cy: '10', r: '1.2', fill: 'currentColor' }], ['circle', { cx: '12', cy: '7.5', r: '1.2', fill: 'currentColor' }], ['circle', { cx: '16', cy: '10', r: '1.2', fill: 'currentColor' }]],
        paperclip: [['path', { d: 'M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48' }]],
        settings: [['circle', { cx: '12', cy: '12', r: '3' }], ['path', { d: 'M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 1 1 0 4h-.09c-.66 0-1.25.4-1.51 1z' }]],
        phone: [['rect', { x: '7', y: '2', width: '10', height: '20', rx: '2' }], ['path', { d: 'M11 18h2' }]],
        pencil: [['path', { d: 'M4 20h4L19 9l-4-4L4 16v4z' }], ['path', { d: 'M13.5 6.5l4 4' }]],
        trash: [['path', { d: 'M4 7h16' }], ['path', { d: 'M10 11v6M14 11v6' }], ['path', { d: 'M6 7l1 13h10l1-13' }], ['path', { d: 'M9 7V4h6v3' }]],
        restore: [['path', { d: 'M3 12a9 9 0 1 0 3-6.7' }], ['path', { d: 'M3 4v5h5' }], ['path', { d: 'M12 8v4l3 2' }]],
        more: [['circle', { cx: '5', cy: '12', r: '1.4', fill: 'currentColor' }], ['circle', { cx: '12', cy: '12', r: '1.4', fill: 'currentColor' }], ['circle', { cx: '19', cy: '12', r: '1.4', fill: 'currentColor' }]],
        image: [['rect', { x: '3', y: '4', width: '18', height: '16', rx: '2' }], ['circle', { cx: '8.5', cy: '9.5', r: '1.5' }], ['path', { d: 'M21 16l-5-5-9 9' }]],
        search: [['circle', { cx: '11', cy: '11', r: '7' }], ['path', { d: 'M20 20l-4-4' }]],
        pin: [['path', { d: 'M9 4h6l-1 6 4 4H6l4-4z' }], ['path', { d: 'M12 14v7' }]],
        archive: [['rect', { x: '3', y: '4', width: '18', height: '5', rx: '1' }], ['path', { d: 'M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9' }], ['path', { d: 'M10 13h4' }]]
    };

    function icon(name, className) {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('class', 'ico' + (className ? ' ' + className : ''));
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');

        (ICONS[name] || []).forEach(function (shape) {
            var node = document.createElementNS(SVG_NS, shape[0]);

            Object.keys(shape[1]).forEach(function (key) {
                node.setAttribute(key, shape[1][key]);
            });

            svg.appendChild(node);
        });

        return svg;
    }

    // One button system: 'primary' is the one main action, 'quiet' has no edge, anything else
    // is secondary. 'wide' fills the row. An icon, if given, goes before the words.
    function button(label, className, onClick, iconName) {
        var kinds = String(className || '').split(/\s+/);
        var kind = kinds.indexOf('primary') !== -1 ? 'btn-primary'
            : (kinds.indexOf('quiet') !== -1 ? 'quiet-btn' : 'btn-secondary');
        var node = el('button', kind + (kinds.indexOf('wide') !== -1 ? ' btn-full' : ''));
        node.type = 'button';

        if (iconName) {
            node.appendChild(icon(iconName));
        }

        node.appendChild(el('span', null, label));

        if (onClick) {
            node.addEventListener('click', onClick);
        }

        return node;
    }

    // A copy that worked: the button says so, with a tick, for two seconds, then reads as a button
    // again (a "Copied" left behind reads as a button that does nothing).
    function copied(node, label) {
        if (!node.classList.contains('just-copied')) {
            var before = node.querySelector('svg.ico');
            var words = node.querySelector('span');
            var was = (words || node).textContent;
            var tick = icon('check');
            node.classList.add('just-copied');

            if (before) {
                before.replaceWith(tick);
            } else if (!words) {
                // A plain link-style button: give it a tick and words of its own for the moment.
                node.textContent = '';
                node.appendChild(tick);
                node.appendChild(document.createElement('span'));
            }

            window.setTimeout(function () {
                if (before) {
                    tick.replaceWith(before);
                    relabel(node, was);
                } else if (!words) {
                    node.textContent = was;
                } else {
                    tick.remove();
                    relabel(node, was);
                }
                node.classList.remove('just-copied');
            }, 2000);

            if (!before && words) {
                node.insertBefore(tick, words);
            }
        }

        relabel(node, label || 'Copied');
    }

    // A button's words, changed without losing its icon.
    function relabel(node, label) {
        var words = node.querySelector('span');
        setText(words || node, label);
    }

    function show(id, message) {
        var node = document.getElementById(id);

        if (!node) {
            return;
        }

        setText(node, message || '');
        node.hidden = !message;
    }

    function when(seconds) {
        if (!seconds) {
            return '';
        }

        var date = new Date(seconds * 1000);
        var today = new Date();
        var time = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

        return date.toDateString() === today.toDateString()
            ? 'Today, ' + time
            : date.toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' }) + ', ' + time;
    }

    // The whole date and time ("Wednesday 2 December 2026, 18:45"), for a time's tooltip.
    function fullWhen(seconds) {
        return new Date(seconds * 1000).toLocaleString([], { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    // A time to show, with the whole date on hover and for a screen reader's "time" element.
    function timeNode(seconds, words) {
        var node = el('time', 'when', words);
        node.dateTime = new Date(seconds * 1000).toISOString();
        node.title = fullWhen(seconds);

        return node;
    }

    // The time alone ("15:32"), for a row under a Today or Yesterday heading.
    function shortTime(seconds) {
        return new Date(seconds * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    function firstSentence(text, limit) {
        var clean = String(text || '').replace(/\s+/g, ' ').trim();
        var cut = clean.search(/[.!?](\s|$)/);
        var sentence = cut > 0 ? clean.slice(0, cut + 1) : clean;

        if (sentence.length <= limit) {
            return sentence;
        }

        // Cut at a word, not inside one.
        var cutAt = sentence.lastIndexOf(' ', limit - 1);

        return sentence.slice(0, cutAt > limit / 2 ? cutAt : limit - 1).replace(/[\s,;:]+$/, '') + '\u2026';
    }

