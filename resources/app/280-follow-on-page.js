    /* In this part: Where on the website an edit lands, so the page can follow the work. */
    /*
     * A page of the CMS in the person's words, when the file is one of the copies the server made
     * (PageTools::pagesForTurn() says where they are and whose they are), else ''. Decided by the
     * whole folder and the server's own list, never by the name or by how a path ends: a theme may
     * hold a page-5.html too, or a .wgl/pages of its own. In the edit step the copies are in the
     * working copy, which is also where a short path starts.
     */
    var WORKING_PAGE = /^(?:new-(page|post)-[^\/]+\.html|((page|post|product)-[1-9]\d*)(\.html|-title\.txt|-search-title\.txt|-search-description\.txt))$/;
    var PAGE_PARTS = { '-title.txt': 'the title of ', '-search-title.txt': 'the search title of ', '-search-description.txt': 'the search description of ' };

    function pageCopyWords(path, copies) {
        var dir = copies && typeof copies.dir === 'string' ? copies.dir.replace(/\\/g, '/').replace(/\/+$/, '') : '';
        // A short path may be written with ./ in front: it names the same file.
        var file = String(path).replace(/\\/g, '/').replace(/^(?:\.\/)+/, '');
        var name = file.split('/').pop();
        var names = copies && copies.names || {};
        var work = copies && copies.work || {};
        var placed = typeof work.dir === 'string' && work.dir !== '' && Array.isArray(work.files) && work.files.indexOf(name) !== -1
            && (file === work.dir + '/' + name || file === '.wgl/pages/' + name);
        var working = placed ? WORKING_PAGE.exec(name) : null;

        if (working && working[1]) {
            return 'the new ' + working[1];
        }

        if (working) {
            name = working[2] + '.html';
        } else if (!dir || file !== dir + '/' + name || !Object.prototype.hasOwnProperty.call(names, name)) {
            return '';
        }

        var kind = { page: 'page', post: 'post', product: 'product' }[name.split('-')[0]] || 'page';
        var title = Object.prototype.hasOwnProperty.call(names, name) ? String(names[name] || '').trim() : '';
        var part = working ? PAGE_PARTS[working[4]] || '' : '';
        var which = copies && copies.here === name ? 'this ' : 'a ';

        return title ? part + 'the ' + kind + ' “' + title + '”' : part ? part + which + kind : which + kind + '’s words';
    }

    function toolWords(block, copies) {
        var input = block.input || {};
        var target = input.file_path || input.path || input.pattern || '';
        var short = String(target).split(/[\\/]/).pop();

        switch (block.name) {
            case 'Read': return 'Reading ' + (pageCopyWords(target, copies) || short || 'a file') + '.';
            // Plain words are worth showing; a search pattern ("cta|Check\s+avail") is not.
            case 'Grep': return 'Searching the site'
                + (/^[\w '’,.&!?-]{2,40}$/.test(String(input.pattern || '')) ? ' for “' + String(input.pattern) + '”.' : '.');
            case 'Glob': return 'Looking through the files.';
            case 'Edit': return 'Editing ' + (pageCopyWords(target, copies) || short || 'a file') + ' in the working copy.';
            case 'Write': return 'Writing ' + (pageCopyWords(target, copies) || short || 'a file') + ' in the working copy.';
            default: return 'Working.';
        }
    }

    /*
     * Where on the page an edit lands, so the page can follow the work as it happens (dock.js
     * frames that part and scrolls to it). Worked out from the edit itself, never guessed:
     *   - a stylesheet: the selector of the rule being changed (from the edit, else from the
     *     file as the agent read it);
     *   - a template: the words the edit replaces (they are on the live page now), else an id or
     *     a class on the element round the edit.
     * `texts` holds each file as the agent last read it, kept up to date with its edits.
     * Returns at most two spots for one edit; an edit that names no place gives none.
     */
    var STYLE_FILE = /\.(css|scss|sass|less)$/i;
    // The copy of a product's words (PageTools::PAGES_DIR). A site's own product-1.html is a page like any other.
    var PRODUCT_FILE = /(?:^|\/)\.wgl\/pages\/product-([1-9]\d*)\.html$/;
    // The description's own part of a product's page, in WooCommerce: the page looks for its words there first.
    var PRODUCT_PART = ['#tab-description'];
    var MARKUP_FILE = /\.(php|phtml|html?|twig|tpl|liquid|hbs|njk|mustache)$/i;
    var WIDE_CLASSES = /^(container|container-fluid|row|col|cols?-\w+|column|columns|wrap|wrapper|inner|content|clearfix|grid|flex|section|site|page|main)$/;
    var ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: '\'', nbsp: ' ', rsquo: '’', lsquo: '‘', rdquo: '”', ldquo: '“',
        ndash: '–', mdash: '—', hellip: '…', copy: '©', pound: '£', euro: '€' };

    function decodeEntities(value) {
        return String(value).replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, function (all, name) {
            if (name.charAt(0) === '#') {
                var code = name.charAt(1).toLowerCase() === 'x' ? parseInt(name.slice(2), 16) : parseInt(name.slice(1), 10);

                return code > 31 && code < 0x110000 ? String.fromCodePoint(code) : ' ';
            }

            return Object.prototype.hasOwnProperty.call(ENTITIES, name.toLowerCase()) ? ENTITIES[name.toLowerCase()] : all;
        });
    }

    function validSelector(selector) {
        try {
            document.createDocumentFragment().querySelector(selector);

            return true;
        } catch (e) {
            return false;
        }
    }

    // One stylesheet selector list, made something the page can look up: no states (:hover)
    // or pseudo-elements (::before), nothing that names the whole page, nothing Sass-only.
    function cleanSelectors(text) {
        return String(text).replace(/\/\*[\s\S]*?\*\//g, ' ').split(',').map(function (one) {
            return one.replace(/::?(hover|focus|focus-visible|focus-within|active|visited|link|target|before|after|first-letter|first-line|placeholder|selection|marker|backdrop)\b(\([^)]*\))?/gi, '')
                .replace(/\s+/g, ' ').trim();
        }).filter(function (one) {
            return one && one.length <= 200 && one.charAt(0) !== '@' && !/[&{}]|#\{|^(html|body|:root|\*)(\s|$)/i.test(one)
                && !/^(html|body)$/i.test(one) && validSelector(one);
        });
    }

    // The selectors of the rules whose opening brace is in this piece of a stylesheet.
    function selectorsOpenedIn(text) {
        var found = [];
        var stripped = String(text).replace(/\/\*[\s\S]*?\*\//g, ' ');
        var rule = /([^{};]+)\{/g;
        var match;

        while ((match = rule.exec(stripped)) && found.length < 6) {
            found = found.concat(cleanSelectors(match[1]));
        }

        return found;
    }

    // The selector of the rule that holds position `at` in a whole stylesheet.
    function selectorAround(whole, at) {
        var depth = 0;

        for (var i = at - 1; i >= 0; i -= 1) {
            var c = whole.charAt(i);

            if (c === '}') {
                depth += 1;
            } else if (c === '{') {
                if (depth === 0) {
                    var start = Math.max(whole.lastIndexOf('}', i - 1), whole.lastIndexOf(';', i - 1), whole.lastIndexOf('{', i - 1)) + 1;

                    return cleanSelectors(whole.slice(start, i));
                }

                depth -= 1;
            }
        }

        return [];
    }

    // The selectors of the rules that use a stylesheet variable, in the order they appear.
    function selectorsUsing(whole, name) {
        var found = [];
        var use = new RegExp('var\\(\\s*' + name.replace(/[-]/g, '\\-') + '\\s*[,)]', 'g');
        var match;

        while ((match = use.exec(whole)) && found.length < 4) {
            selectorAround(whole, match.index).forEach(function (selector) {
                if (found.indexOf(selector) === -1 && found.length < 4) {
                    found.push(selector);
                }
            });
        }

        return found;
    }

    // The words a piece of template shows, one run per piece of text between tags, longest
    // first. Code (PHP, Twig, comments, scripts, styles) shows nothing by itself here.
    function wordsShown(markup) {
        var text = String(markup)
            // An edit can start or end in the middle of a tag: that piece is not words.
            .replace(/^[^<]*?>/, function (cut) { return /[="]/.test(cut) ? '' : cut; })
            .replace(/<[^>]*$/, '')
            .replace(/<\?(php|=)?[\s\S]*?(\?>|$)/gi, '<>')
            .replace(/\{\{[\s\S]*?\}\}|\{%[\s\S]*?%\}|\{#[\s\S]*?#\}/g, '<>')
            .replace(/<!--[\s\S]*?(-->|$)/g, '<>')
            .replace(/\[(?:contact-form-7|wpforms|gravityform|ninja_form|fluentform|wgl_contact_form)\b[^\]]*\]/g, '<>A contact form comes here<>')
            .replace(/<(script|style)\b[\s\S]*?(<\/\1>|$)/gi, '<>');
        var runs = text.split(/<[^>]*>|<|>/).map(function (run) {
            return decodeEntities(run).replace(/\s+/g, ' ').trim();
        }).filter(function (run) {
            return run.length >= 8 && /[a-z]{2,}/i.test(run) && run.indexOf(' ') !== -1;
        });

        // Words written inside PHP as plain strings: a list of rooms, a button's words.
        String(markup).replace(/(['"])((?:(?!\1)[^\\$<{\n]){8,200})\1/g, function (all, quote, words) {
            // Words a visitor could read, not settings: nothing that looks like a password, a key,
            // an address or a mail server.
            if (/[a-z]{2,}\s+[a-z]{2,}/i.test(words) && !/^[\w.-]+\.(php|css|js|png|jpg|svg)$/i.test(words)
                && !/[=;()@]|pass|secret|token|key|smtp|dsn|host/i.test(words)) {
                runs.push(decodeEntities(words).trim());
            }

            return all;
        });

        return runs.sort(function (a, b) { return b.length - a.length; }).slice(0, 3).map(function (run) {
            return run.slice(0, 200);
        });
    }

    // An id, or a class that names this part (not a layout helper), on each opening tag.
    function tagSelectors(tags) {
        var found = [];

        tags.forEach(function (tag) {
            var id = /\sid=["']([A-Za-z][\w-]*)["']/.exec(tag);
            var cls = /\sclass=["']([^"'<>{}]*)["']/.exec(tag);

            if (id) {
                found.push('#' + id[1]);
            }

            if (cls) {
                cls[1].split(/\s+/).some(function (name) {
                    if (/^[A-Za-z_][\w-]*$/.test(name) && !WIDE_CLASSES.test(name)) {
                        found.push('.' + name);

                        return true;
                    }

                    return false;
                });
            }
        });

        return found.filter(validSelector);
    }

    // The opening tags in a piece of template, in order.
    function openingTags(markup) {
        return String(markup).match(/<[a-z][\w-]*\b[^<>]*>/gi) || [];
    }

    // The opening tags still open at position `at` of a whole template, innermost first.
    function tagsAround(whole, at) {
        var before = whole.slice(Math.max(0, at - 30000), at).replace(/<\?(php|=)?[\s\S]*?\?>/gi, '');
        var tag = /<(\/?)([a-z][\w-]*)\b[^<>]*?(\/?)>/gi;
        var open = [];
        var match;

        while ((match = tag.exec(before))) {
            var name = match[2].toLowerCase();

            if (match[1]) {
                for (var i = open.length - 1; i >= 0; i -= 1) {
                    if (open[i].name === name) {
                        open.length = i;
                        break;
                    }
                }
            } else if (!match[3] && !/^(br|img|input|meta|link|hr|source|wbr|area|col|embed|track|param)$/.test(name)) {
                open.push({ name: name, tag: match[0] });
            }
        }

        return open.reverse().slice(0, 4).map(function (item) { return item.tag; });
    }

    function spotOfPiece(path, before, after, whole, at) {
        var selectors = [];

        if (STYLE_FILE.test(path)) {
            selectors = selectorsOpenedIn(before);

            if (!selectors.length && whole && at !== -1) {
                selectors = selectorAround(whole, at);
            }

            if (!selectors.length) {
                selectors = selectorsOpenedIn(after);
            }

            // A colour or size kept in a variable (--brand: green) changes every rule that uses
            // it: the place is those rules.
            if (!selectors.length && whole) {
                (before.match(/--[\w-]+(?=\s*:)/g) || []).forEach(function (name) {
                    selectors = selectors.concat(selectorsUsing(whole, name));
                });
            }

            // With the file not read, the variable's name is enough: the page knows its own
            // stylesheets and finds the rules that use it.
            var names = selectors.length ? [] : (before.match(/--[\w-]{1,60}(?=\s*:)/g) || []).slice(0, 4);

            return selectors.length || names.length
                ? { selectors: selectors.slice(0, 4), words: [], vars: names, label: 'Changing how this looks' } : null;
        }

        if (!MARKUP_FILE.test(path)) {
            return null;
        }

        var words = wordsShown(before);
        selectors = tagSelectors(openingTags(before));

        if (whole && at !== -1) {
            selectors = selectors.concat(tagSelectors(tagsAround(whole, at)));
        }

        if (!words.length && !selectors.length) {
            return null;
        }

        var newWords = wordsShown(after).join(' ');
        var label = openingTags(after).length > openingTags(before).length ? 'Adding to this part'
            : words.length && words.join(' ') !== newWords ? 'Changing the words here' : 'Changing this part';

        return { words: words, selectors: selectors.slice(0, 4), label: label };
    }

    // The number of the product whose own page is in view, from the page's own classes, or ''. The page sends the
    // first 300 characters of them: the last class of a list that long may be cut short, so it is not read.
    function productInView() {
        var classes = String(pageContext && pageContext.bodyClasses || '');
        var whole = ' ' + (classes.length < 300 ? classes : classes.replace(/\S*$/, '')) + ' ';
        var id = / postid-([1-9]\d*) /.exec(whole);

        return id && whole.indexOf(' single-product ') !== -1 ? id[1] : '';
    }

    function spotsOfEdit(block, texts) {
        var input = block.input || {};
        var path = String(input.file_path || '').replace(/\\/g, '/');
        var pieces = block.name === 'Edit' ? [{ before: input.old_string, after: input.new_string, all: input.replace_all }]
            : block.name === 'MultiEdit' && Array.isArray(input.edits) ? input.edits.map(function (one) {
                return { before: one.old_string, after: one.new_string, all: one.replace_all };
            }) : [];
        var spots = [];

        if (!path) {
            return spots;
        }

        // A product's words are only on its own page. Another page can hold the same words (two shirts with one
        // description), and nothing there is being changed. Its words place it; a class in them never does.
        var product = PRODUCT_FILE.exec(path);
        var here = !product || product[1] === productInView();

        if (block.name === 'Write') {
            var old = texts[path] || '';
            texts[path] = String(input.content || '').replace(/\r\n/g, '\n');

            // A product's description is short, so the AI often writes the whole file again: the place is the
            // old words that the new ones leave out. Any other file written whole names no place.
            if (product && here) {
                var kept = decodeEntities(texts[path].replace(/<[^>]*>/g, ' ')).replace(/\s+/g, ' ');
                var gone = wordsShown(old).filter(function (run) { return kept.indexOf(run) === -1; });

                if (gone.length) {
                    spots.push({ words: gone, selectors: PRODUCT_PART, label: 'Changing the words here' });
                }
            }

            return spots;
        }

        pieces.forEach(function (piece) {
            // Line ends as the agent writes them; the file as read is kept the same way.
            var before = String(piece.before || '').replace(/\r\n/g, '\n');
            var after = String(piece.after || '').replace(/\r\n/g, '\n');
            var whole = texts[path] || '';
            var at = before && whole ? whole.indexOf(before) : -1;
            var spot = here ? spotOfPiece(path, before, after, whole, at) : null;

            if (spot && product) {
                spot.selectors = PRODUCT_PART;
            }

            if (spot && (!product || spot.words.length) && spots.length < 2) {
                spots.push(spot);
            }

            // Keep the file as it is now, so the next edit to it is placed against the new text.
            if (at !== -1) {
                texts[path] = piece.all ? whole.split(before).join(after) : whole.slice(0, at) + after + whole.slice(at + before.length);
            }
        });

        return spots;
    }

    // A file the agent read, without the line numbers the reader adds to each line.
    // `known` is what was read of the file before: a read of part of a file (some lines) is
    // put in its place among them, so two part reads make one file.
    function readText(content, known) {
        var text = typeof content === 'string' ? content : (Array.isArray(content) ? content.map(function (part) {
            return part && part.type === 'text' ? String(part.text || '') : '';
        }).join('') : '');
        var lines = typeof known === 'string' && known !== '' ? known.split('\n') : [];
        var found = 0;

        text.split('\n').forEach(function (line) {
            var numbered = /^\s*(\d+)(→|\t)/.exec(line);

            if (numbered) {
                var at = parseInt(numbered[1], 10) - 1;

                while (lines.length < at) {
                    lines.push('');
                }

                lines[at] = line.slice(numbered[0].length).replace(/\r$/, '');
                found += 1;
            }
        });

        return found ? lines.join('\n') : '';
    }

    function ensureConversation(text) {
        if (conversationId) {
            return Promise.resolve(conversationId);
        }

        // The request is the title; a long one is cut at a word, with an ellipsis.
        var title = text.replace(/\s+/g, ' ').trim();

        if (title.length > 80) {
            var cut = title.lastIndexOf(' ', 78);
            title = title.slice(0, cut > 40 ? cut : 79).replace(/[\s,;:'"“‘(]+$/, '') + '…';
        }

        return api('/api/conversations', {
            method: 'POST',
            body: { title: title }
        }).then(function (data) {
            conversationId = data.id;
            remember('conversation', conversationId);
            loadConversations();

            return conversationId;
        });
    }

