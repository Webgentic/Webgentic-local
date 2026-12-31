    /* In this part: Pointing at something on the page, and reading how it looks. */
    /* ------------------------------------------------------------------- picking -- */

    var picking = false;
    var hovered = null;
    var roomBefore = '';

    function ours(node) {
        return node === host || (node && host.contains && host.contains(node));
    }

    function cssEscape(value) {
        return window.CSS && window.CSS.escape ? window.CSS.escape(value) : String(value).replace(/[^a-zA-Z0-9_-]/g, '\\$&');
    }

    // A short selector a developer can read, and the agent can search the theme for. It is a
    // hint, not an address the agent must hit, so it stops at four levels.
    function selectorFor(node) {
        var parts = [];
        var current = node;

        while (current && current.nodeType === 1 && current !== document.body && parts.length < 4) {
            var part = current.tagName.toLowerCase();

            if (current.id && /^[A-Za-z][\w-]{0,60}$/.test(current.id)) {
                parts.unshift(part + '#' + cssEscape(current.id));
                break;
            }

            var classes = Array.prototype.filter.call(current.classList || [], function (name) {
                return /^[A-Za-z][\w-]{0,40}$/.test(name);
            }).slice(0, 2);

            if (classes.length) {
                part += '.' + classes.map(cssEscape).join('.');
            }

            parts.unshift(part);
            current = current.parentElement;
        }

        return parts.join(' > ');
    }

    function describe(node) {
        var text = (node.innerText || node.textContent || '').replace(/\s+/g, ' ').trim();

        if (!text && node.getAttribute) {
            text = node.getAttribute('alt') || node.getAttribute('aria-label') || node.getAttribute('title') || '';
        }

        var unit = unitOf(node);
        var whole = unit && unit !== node ? unit : null;

        // The link it is in, and the picture it is or holds, as the page's own markup has them.
        var link = node.closest ? node.closest('a[href]') : null;
        var pictures = node.querySelectorAll ? node.querySelectorAll('img') : [];
        var picture = node.tagName === 'IMG' ? node : (pictures.length === 1 && !squash(node.textContent || '') ? pictures[0] : null);

        return {
            link: link ? link.getAttribute('href').slice(0, 2000) : '',
            linkWords: link ? squash(link.innerText || link.textContent || '').slice(0, 300) : '',
            picture: picture ? (picture.getAttribute('src') || '').slice(0, 2000) : '',
            alt: picture && picture.hasAttribute('alt') ? squash(picture.getAttribute('alt')).slice(0, 300) : null,
            selector: selectorFor(node).slice(0, 300),
            tag: node.tagName.toLowerCase(),
            text: text.slice(0, 160),
            // All of its words (a paragraph), for "Rewrite with AI" in the drawer.
            words: text.slice(0, 2000),
            classes: Array.prototype.slice.call(node.classList || []).slice(0, 6).join(' ').slice(0, 200),
            inside: landmarkOf(node),
            styles: lookOf(node),
            look: looksNow(node),
            partLook: whole ? looksNow(whole) : null,
            self: partOf(node),
            part: whole ? partOf(whole) : null,
            rows: rowsOf(node, unit),
            wider: !!widerOf(node),
            narrower: narrower.length > 0
        };
    }

    /* ------------------------------------------------------- how it looks -- */

    // A colour as #rrggbb, or '' for one that is see-through or written another way.
    function hexOf(colour) {
        var parts = /^rgba?\(\s*(\d+)[,\s]+(\d+)[,\s]+(\d+)(?:\s*[,\/]\s*([\d.]+)(%?))?\s*\)$/.exec(String(colour || ''));

        if (!parts || (parts[4] !== undefined && Number(parts[4]) / (parts[5] ? 100 : 1) < 0.5)) {
            return '';
        }

        return '#' + [1, 2, 3].map(function (at) { return ('0' + Math.min(255, Number(parts[at])).toString(16)).slice(-2); }).join('');
    }

    // What a selector finds on this page, leaving the drawer out.
    function findAll(selector) {
        try {
            return Array.prototype.filter.call(document.querySelectorAll(selector), function (node) { return !ours(node); });
        } catch (e) {
            return [];
        }
    }

    // The classes that are there every time, not the ones a script adds for a moment.
    function steadyClasses(node) {
        return Array.prototype.filter.call(node.classList || [], function (name) {
            return /^[A-Za-z][\w-]{0,60}$/.test(name)
                && !/^(active|current|open|opened|show|shown|visible|hover|focus|selected|loaded|lazy.*|animated|wow|fade.*|is-.*|has-.*|js-.*|aos-.*|swiper-slide-.*|slick-.*|wgl-.*)$/i.test(name);
        });
    }

    // A selector for this one element and nothing else on the page, or ''. It keeps climbing
    // until an id or a class says which: a bare "form" is one form here and another on the next
    // page. When nothing on the way has a name, the first that fits, for this page only.
    function exactSelector(node) {
        var parts = [];
        var current = node;
        var bare = '';

        while (current && current.nodeType === 1 && current !== document.body && current !== document.documentElement && parts.length < 14) {
            var part = current.tagName.toLowerCase();

            if (!/^[a-z][a-z0-9-]{0,40}$/.test(part)) {
                return bare;
            }

            if (current.id && /^[A-Za-z][\w-]{0,60}$/.test(current.id)) {
                part += '#' + current.id;
            } else {
                part += steadyClasses(current).slice(0, 2).map(function (name) { return '.' + name; }).join('');
                var alike = current.parentElement ? Array.prototype.filter.call(current.parentElement.children, function (one) {
                    return one.tagName === current.tagName;
                }) : [];

                // A CMS's admin bar is there for the owner and not for a visitor, so a place counted
                // past one would be the wrong place for everyone else.
                var past = alike.slice(0, alike.indexOf(current)).some(function (one) {
                    return ours(one) || /^(wpadminbar|toolbar-administration|admin-toolbar|toolbar-bar)$/.test(one.id);
                });

                if (alike.length > 1 && !past) {
                    part += ':nth-of-type(' + (alike.indexOf(current) + 1) + ')';
                }
            }

            parts.unshift(part);
            var selector = parts.join(' > ');
            var found = findAll(selector);

            if (selector.length > 400) {
                return bare;
            }

            if (found.length === 1 && found[0] === node) {
                if (/[#.]/.test(selector)) {
                    return selector;
                }

                bare = bare || selector;
            }

            current = current.parentElement;
        }

        return bare;
    }

    // The class on <body> that only this page has, as each CMS writes it, or ''.
    function pageClass() {
        var names = Array.prototype.slice.call(document.body.classList || []);
        var kinds = [/^page-id-\d+$/, /^postid-\d+$/, /^page-node-\d+$/, /^product-[A-Za-z][\w-]+$/, /^category-[A-Za-z][\w-]+$/,
            /^cms-(?!page-view$|index-index$)[A-Za-z][\w-]+$/, /^cms-index-index$/, /^path-frontpage$/, /^home$/];

        for (var at = 0; at < kinds.length; at++) {
            for (var index = 0; index < names.length; index++) {
                if (kinds[at].test(names[index]) && names[index].length <= 60) {
                    return names[index];
                }
            }
        }

        return '';
    }

    function likeIt(node) {
        var classes = steadyClasses(node).slice(0, 3);

        return classes.length ? node.tagName.toLowerCase() + '.' + classes.join('.') : '';
    }

    /*
     * How an element looks now and the selectors a rule for it could use: this one on this page,
     * this one wherever it is, and everything with the same classes. Computed by the browser
     * from the page as it is; nothing else is read.
     */
    function looksNow(node) {
        var exact = exactSelector(node);
        var scopes = [];
        var shared = node.closest && node.closest('header, footer, nav');
        var page = pageClass();
        var alike = likeIt(node);
        var count = alike ? findAll(alike).length : 0;

        if (exact && page && !shared) {
            scopes.push({ kind: 'page', selector: 'body.' + page + ' ' + exact, count: 1 });
        }

        if (/[#.]/.test(exact)) {
            scopes.push({ kind: 'site', selector: exact, count: 1 });
        }

        if (count > 1) {
            scopes.push({ kind: 'alike', selector: alike, count: count });
        }

        var style = window.getComputedStyle(node);
        var pixels = function (value) { return Math.max(0, Math.min(400, Math.round(parseFloat(value) || 0))); };
        var behind = '';

        for (var at = node; at && at.nodeType === 1; at = at.parentElement) {
            var one = window.getComputedStyle(at);

            if (one.backgroundImage && one.backgroundImage !== 'none') {
                break;
            }

            behind = hexOf(one.backgroundColor);

            if (behind) {
                break;
            }

            // Nothing behind it at all: the browser's own white page.
            behind = at === document.documentElement ? '#ffffff' : '';
        }

        return {
            scopes: scopes,
            sheets: Array.prototype.map.call(document.querySelectorAll('link[rel~="stylesheet"][href]'), function (link) {
                var url = null;

                try {
                    url = new URL(link.href, window.location.href);
                } catch (e) {
                    return '';
                }

                return url.origin === window.location.origin && link.media !== 'print' ? url.pathname : '';
            }).filter(Boolean).slice(0, 40),
            color: hexOf(style.color),
            background: hexOf(style.backgroundColor),
            behind: behind,
            size: Math.round(parseFloat(style.fontSize) || 0),
            bold: Number(style.fontWeight) >= 600,
            align: { start: 'left', left: 'left', center: 'center', right: 'right', end: 'right' }[style.textAlign] || '',
            inside: ['Top', 'Right', 'Bottom', 'Left'].map(function (side) { return pixels(style['padding' + side]); }),
            above: pixels(style.marginTop),
            below: pixels(style.marginBottom),
            // "50%" is a share of the part's width, not a number of pixels.
            corner: /%$/.test(style.borderTopLeftRadius) ? Math.min(400, Math.round(node.offsetWidth * parseFloat(style.borderTopLeftRadius) / 100)) : pixels(style.borderTopLeftRadius)
        };
    }

