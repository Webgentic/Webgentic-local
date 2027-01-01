    /* In this part: The conversation as drawn: requests, notices and the agent's words. */
    /* ------------------------------------------------------------ transcript -- */

    function fileGlyph(name) {
        var dot = String(name).lastIndexOf('.');

        return el('span', 'glyph', dot > 0 ? String(name).slice(dot + 1, dot + 5).toUpperCase() : 'FILE');
    }

    // Files sent with a message, as small tags under the words. Pictures are drawn from the
    // signed-in preview route; a file that has expired or cannot be shown says so in words.
    function sentFiles(files, into) {
        files.forEach(function (file) {
            var tag = el('span', 'meta-tag');

            if (file.thumb) {
                var local = document.createElement('img');
                local.src = file.thumb;
                local.alt = '';
                tag.appendChild(local);
            } else if (file.kind === 'image' && file.id && file.available !== false) {
                var img = document.createElement('img');
                img.alt = '';
                img.src = base + '/api/attachments/' + encodeURIComponent(file.id) + '/preview';
                img.addEventListener('error', function () {
                    img.replaceWith(fileGlyph(file.name));
                });
                tag.appendChild(img);
            } else {
                tag.appendChild(fileGlyph(file.name));
            }

            var label = el('span', 'meta-name', (file.ref ? file.ref + ' ' : '') + file.name);
            label.title = file.name;
            tag.appendChild(label);

            if (file.available === false) {
                tag.appendChild(el('span', null, 'no longer available'));
            }

            into.appendChild(tag);
        });
    }

    // A line under the person's words: what they pointed at, a file they sent.
    function metaRow(node) {
        var row = node.querySelector('.msg-user-meta');

        if (!row) {
            row = el('div', 'msg-user-meta');
            node.appendChild(row);
        }

        return row;
    }

    function addMessage(kind, text, files) {
        welcome.hidden = true;
        var node = el('article', kind === 'you' ? 'msg-user' : 'msg-assistant');
        node.appendChild(el('h3', 'sr-only', kind === 'you' ? 'You asked' : 'Webgentic replied'));

        if (kind === 'you') {
            String(text || '').split(/\n\s*\n/).forEach(function (paragraph) {
                if (paragraph.trim()) {
                    node.appendChild(el('p', null, paragraph.trim()));
                }
            });
        } else {
            var words = richText(el('div'), text);

            while (words.firstChild) {
                node.appendChild(words.firstChild);
            }
        }

        if (files && files.length) {
            sentFiles(files, metaRow(node));
        }

        app.appendChild(node);
        scrollToEnd();

        return node;
    }

    // Something went wrong or needs the person: a card, the only thing in the conversation
    // besides a plan and a review that gets one.
    // `retry`, when given, is a function that tries the same thing again; the card then has a
    // Try again button, which works once and only while nothing else is running.
    function addNotice(heading, text, tone, retry) {
        welcome.hidden = true;
        var node = el('section', 'card error' + (tone === 'warn' ? ' warning' : ''));
        node.setAttribute('role', 'alert');
        var title = el('h2', 'card-title');
        title.appendChild(icon('alert'));
        title.appendChild(el('span', null, heading));
        node.appendChild(title);
        node.appendChild(el('p', 'card-desc', text));

        if (typeof retry === 'function') {
            var actions = el('div', 'card-actions');
            var note = el('span', 'field-note');
            note.setAttribute('role', 'status');
            var again = button('Try again', '', function () {
                if (turnRunning || !claudeReady) {
                    setText(note, turnRunning ? 'Wait for the current request to finish.' : 'The AI is not signed in.');

                    return;
                }

                // Used once: the button gives way to a line saying where the new try is.
                node.removeAttribute('role');
                actions.textContent = '';
                actions.appendChild(el('p', 'field-note', 'Tried again below.'));
                retry();
            }, 'refresh');
            actions.appendChild(again);
            actions.appendChild(note);
            node.appendChild(actions);
        }

        app.appendChild(node);
        scrollToEnd();

        return node;
    }

    // Is the person reading the end of the conversation? Then new text keeps it in view;
    // if they scrolled up to read something, it is left where they put it.
    function nearEnd() {
        return scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 120;
    }

    // What the agent wrote, without the FILES list the plan step ends with: that list is shown
    // as the plan card's file list, not as prose.
    function readable(text) {
        var words = String(text || '');

        // The first letters of an answer that opens with its title, still arriving.
        if (/^\s*(?:\*\*)?T(?:I(?:T(?:L(?:E(?:\*\*)?)?)?)?)?$/.test(words)) {
            return '';
        }

        // A plan in groups is drawn as its card: the lines it is made from are never words to read.
        // Only then, or from a title on, which the card shows: an ordinary answer may well have a
        // line that begins "ITEMS:" or "YOU:".
        if (isServerPlan(words) || /^\s*(?:\*\*)?TITLE(?:\*\*)?[ \t]*:/.test(words) || /^[ \t]*(?:\*\*)?TITLE(?:\*\*)?[ \t]*:.*\n\s*(?:\*\*)?(?:PLAN|GROUP)(?:\*\*)?[ \t]*:/m.test(words)) {
            words = words.replace(/^[ \t]*(?:\*\*)?TITLE(?:\*\*)?[ \t]*:.*$/gm, '')
                .replace(/^[ \t]*(?:\*\*)?(?:GROUP|TICKED|EACH|ALL|ITEMS|YOU|PLACE)(?:\*\*)?[ \t]*:.*$/gm, '')
                // A last line that is so far only the start of one of those names.
                .replace(/\n[ \t]*(?:\*\*)?([A-Z]{1,8})(?:\*\*)?[ \t]*$/, function (line, start) {
                    return ['PLAN', 'GROUP', 'TICKED', 'EACH', 'ALL', 'ITEMS', 'YOU', 'PLACE', 'TITLE', 'OFFER', 'CHANGE', 'CHANGES', 'FILES', 'STEPS', 'CONFIRM']
                        .some(function (name) { return name.indexOf(start) === 0; }) ? '' : line;
                });
        }

        // A CHANGE line with no "|" in it is words, and stays.
        words = words.replace(/^[ \t]*(?:\*\*)?(?:(?:CONFIRM|OFFER)(?:\*\*)?[ \t]*:|CHANGE(?:\*\*)?[ \t]*:[^|\n]*\|).*$/gm, '').replace(/\n{3,}/g, '\n\n');
        var cut = words.search(/^\s*(?:\*\*)?(?:FILES|CHANGES)(?:\*\*)?\s*:/im);

        return (cut === -1 ? words : words.slice(0, cut))
            .trim()
            .replace(/^PLAN\s*:?\s*/i, '')
            .trim();
    }

    // The lines of an answer that are drawn and not read: each change told ("CHANGE: 12 | words")
    // and each next step ("OFFER: words"), three at most.
    function answerLines(reply) {
        var told = [];
        var offers = [];

        String(reply || '').split('\n').forEach(function (line) {
            var found = /^[ \t]*(?:\*\*)?(CHANGE|OFFER)(?:\*\*)?[ \t]*:(?:\*\*)?[ \t]*(.*?)[ \t\r]*$/.exec(line);
            var change = found && found[1] === 'CHANGE' ? /^#?(\d+)[ \t]*\|[ \t]*(.+)$/.exec(found[2]) : null;

            if (change) {
                told.push({ id: Number(change[1]), words: change[2].slice(0, 300) });
            } else if (found && found[1] === 'OFFER' && found[2] && offers.length < 3) {
                offers.push(found[2].slice(0, 160));
            }
        });

        return { told: told, offers: offers };
    }

    // Under an answer: each change told with its Undo, as History has it now, and each next step
    // as a button that asks for it.
    function answerExtras(node, reply) {
        var lines = answerLines(reply);

        if (lines.told.length) {
            var rows = el('div');
            node.appendChild(rows);

            api('/api/changes').then(function (data) {
                lines.told.forEach(function (one) {
                    var change = (data.changes || []).filter(function (row) { return Number(row.id) === one.id; })[0];

                    // A number History does not have was made up: it gets no line.
                    if (!change) {
                        return;
                    }

                    var row = el('div', 'answer-change');
                    var words = el('span', null, one.words);

                    // The AI chose the number, so what the button undoes is named as History has it.
                    if (change.title) {
                        words.appendChild(el('small', null, 'In History: ' + change.title));
                    }

                    row.appendChild(words);

                    if (change.status === 'applied') {
                        var undo = button('Undo', 'quiet', function () { revert(one.id, change.title, undo); });
                        undo.setAttribute('aria-label', 'Undo ' + (change.title || one.words));
                        row.appendChild(undo);
                    } else {
                        // No button is never left unsaid.
                        row.appendChild(el('small', null, change.status === 'reverted' ? 'Already undone.'
                            : (change.status === 'revert_conflict' ? 'An undo was stopped by a later edit: open History.' : 'Not published, so there is nothing to undo.')));
                    }

                    rows.appendChild(row);
                });
            }).catch(function () {
                rows.appendChild(el('p', null, 'History could not be read just now. Open History to see these changes.'));
            });
        }

        if (lines.offers.length) {
            var offers = el('div', 'suggestions');
            lines.offers.forEach(function (words) {
                offers.appendChild(button(words, 'quiet', function () {
                    if (!turnRunning) {
                        askAgain(words);
                    }
                }));
            });
            node.appendChild(offers);
        }
    }

    function isServerPlan(text) {
        return /^[ \t]*GROUP[ \t]*:/m.test(String(text || '')) && /^[ \t]*(?:ALL|ITEMS|EACH)[ \t]*:/m.test(String(text || ''));
    }

    // The answer a plan was taken from; null, and so the end, when that is not on the screen.
    function planAnswer(id, turnOf, answers) {
        return answers[(turnOf || {})[id]] || null;
    }

    // The plan the server keeps, drawn under the answer that made it (or at the end).
    function showPlan(id, after) {
        var shown = false;
        var plan = WebgenticPlan.work({
            el: el, button: button, setText: setText, api: api,
            say: function (state) {
                if (!turnRunning) {
                    toPage('turn', { state: state });
                }
            },
            changed: function () { loadChanges(); },
            // Something went live or came down: the website on screen shows it. In the drawer a
            // reload would take a list of what was held with it, so only a clean run reloads.
            published: function (clean) {
                if (!inDock || (clean && reloadsNow())) {
                    toPage('reload', { auto: true });
                }
            },
            canRun: function () { return !(claudeLine.title && !claudeReady); },
            // Only the owner can connect one.
            connect: isOwner ? openSettings : null,
            drawn: function () {
                if (shown) {
                    return;
                }

                shown = true;

                // Not past what was said after it: then the end of the conversation is where to be.
                for (var next = plan.node.nextElementSibling; next; next = next.nextElementSibling) {
                    if (next.classList.contains('msg-user')) {
                        return;
                    }
                }

                plan.node.scrollIntoView({ block: 'start' });
            }
        }, id);
        welcome.hidden = true;
        app.insertBefore(plan.node, after && after.parentNode === app ? after.nextSibling : null);
    }

    // The words of one line or paragraph: a name in backticks is shown as code, **words** in
    // bold. Everything is still text, never markup.
    function inline(parent, text) {
        String(text).split(/(`[^`\n]{1,200}`|\*\*[^*\n]{1,200}\*\*)/).forEach(function (part) {
            var node;

            if (/^`[^`]+`$/.test(part)) {
                node = el('code');
                setText(node, part.slice(1, -1));
            } else if (/^\*\*[^*]+\*\*$/.test(part)) {
                node = el('strong');
                setText(node, part.slice(2, -2));
            } else if (part) {
                node = el('span');
                setText(node, part);
            }

            if (node) {
                parent.appendChild(node);
            }
        });

        return parent;
    }

    // One paragraph of the agent's words.
    function prose(text) {
        return inline(el('p'), text);
    }

    var LIST_ITEM = /^\s*(?:[-*+]|\d{1,3}[.)])\s+/;

    function tableCells(row) {
        return row.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map(function (cell) {
            return cell.trim();
        });
    }

    /*
     * The agent's words with the structure it wrote them in: paragraphs, short headings
     * (# to ####), bulleted and numbered lists, ``` code blocks and | tables |. Anything else
     * is a paragraph. Built with el() and setText(), so a reply can never add markup.
     */
    function richText(node, text) {
        node.textContent = '';

        var lines = String(text || '').replace(/\r\n?/g, '\n').split('\n');
        var para = [];
        var i = 0;

        function flush() {
            var joined = para.join('\n').trim();

            if (joined) {
                node.appendChild(prose(joined));
            }

            para = [];
        }

        while (i < lines.length) {
            var line = lines[i];

            if (/^\s*```/.test(line)) {
                flush();
                var code = [];
                i += 1;

                while (i < lines.length && !/^\s*```\s*$/.test(lines[i])) {
                    code.push(lines[i]);
                    i += 1;
                }

                i += 1;
                var pre = el('pre', 'code-block');
                pre.appendChild(el('code', null, code.join('\n')));
                pre.tabIndex = 0;
                node.appendChild(pre);

                continue;
            }

            var heading = /^\s{0,3}#{1,4}\s+(.+?)\s*#*\s*$/.exec(line);

            if (heading) {
                flush();
                node.appendChild(inline(el('h4', 'reply-heading'), heading[1]));
                i += 1;

                continue;
            }

            if (LIST_ITEM.test(line)) {
                flush();
                var ordered = /^\s*\d/.test(line);
                var list = el(ordered ? 'ol' : 'ul', 'reply-list');
                var first = parseInt(line, 10);

                if (ordered && first > 1) {
                    list.start = first;
                }

                while (i < lines.length && LIST_ITEM.test(lines[i]) && /^\s*\d/.test(lines[i]) === ordered) {
                    var item = inline(el('li'), lines[i].replace(LIST_ITEM, ''));
                    i += 1;

                    // An indented line under an item carries on that item.
                    while (i < lines.length && /^\s{2,}\S/.test(lines[i]) && !LIST_ITEM.test(lines[i])) {
                        item.appendChild(document.createTextNode(' '));
                        inline(item, lines[i].trim());
                        i += 1;
                    }

                    list.appendChild(item);
                }

                node.appendChild(list);

                continue;
            }

            if (/^\s*\|.*\|\s*$/.test(line) && i + 1 < lines.length && /^\s*\|?\s*:?-{2,}/.test(lines[i + 1])) {
                flush();
                var table = el('table', 'reply-table');
                var head = el('thead');
                var headRow = el('tr');

                tableCells(line).forEach(function (cell) {
                    var th = inline(el('th'), cell);
                    th.scope = 'col';
                    headRow.appendChild(th);
                });

                head.appendChild(headRow);
                table.appendChild(head);
                var bodyRows = el('tbody');
                i += 2;

                while (i < lines.length && /^\s*\|.*\|\s*$/.test(lines[i])) {
                    var row = el('tr');

                    tableCells(lines[i]).forEach(function (cell) {
                        row.appendChild(inline(el('td'), cell));
                    });

                    bodyRows.appendChild(row);
                    i += 1;
                }

                table.appendChild(bodyRows);
                // A wide table scrolls sideways in the narrow drawer instead of squeezing.
                var scroll = el('div', 'table-scroll');
                scroll.tabIndex = 0;
                scroll.setAttribute('role', 'region');
                scroll.setAttribute('aria-label', 'Table');
                scroll.appendChild(table);
                node.appendChild(scroll);

                continue;
            }

            if (!line.trim()) {
                flush();
            } else {
                para.push(line);
            }

            i += 1;
        }

        flush();

        return node;
    }

    function paragraphs(node, text) {
        return richText(node, text);
    }

    /* How long a step took, in words: "12 s", "1 min 4 s", "1 h 2 min". */
    function duration(seconds) {
        var s = Math.max(0, Math.round(seconds));

        if (s < 60) {
            return s + ' s';
        }

        if (s < 3600) {
            return Math.floor(s / 60) + ' min' + (s % 60 ? ' ' + (s % 60) + ' s' : '');
        }

        return Math.floor(s / 3600) + ' h ' + Math.floor((s % 3600) / 60) + ' min';
    }

    // The browser would not copy: the words in a box, selected, to copy by hand. Esc or Close.
    function showCopyBox(text) {
        var old = document.getElementById('copy-box');

        if (old) {
            old.remove();
        }

        var panel = el('div', 'copy-box');
        panel.id = 'copy-box';
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', 'Copy by hand');
        panel.appendChild(el('p', null, 'Your browser did not let Webgentic copy. The words are selected: press Ctrl+C, or Cmd+C on a Mac.'));
        var words = el('textarea', 'text-input copy-box-text');
        words.value = text;
        words.rows = Math.min(8, String(text).split('\n').length + 1);
        words.setAttribute('readonly', '');
        words.setAttribute('aria-label', 'The words to copy');
        panel.appendChild(words);
        var opener = document.activeElement;
        var close = button('Close', '', function () {
            panel.remove();

            if (opener && document.body.contains(opener)) {
                opener.focus();
            }
        });
        close.classList.add('copy-box-close');
        panel.appendChild(close);
        panel.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close.click();
            }
        });
        document.body.appendChild(panel);
        words.focus();
        words.select();
    }

