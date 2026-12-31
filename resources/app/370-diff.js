    /* In this part: The diff itself: lines, words only, and slips found in the new words. */
    /*
     * "Open in your editor" (Detailed): a link the person sets once in Settings, with {path} and
     * {line} in it, kept in this browser. The server never says where the site's files are, so
     * the person's own link does; only an editor's kind of link is ever used.
     */
    var EDITORS = ['vscode', 'vscode-insiders', 'vscodium', 'cursor', 'windsurf', 'phpstorm', 'webstorm', 'idea', 'jetbrains', 'subl', 'txmt', 'zed', 'nova', 'mvim'];

    function editorAddress(template, path, line) {
        template = String(template || '').trim();
        var kind = /^([a-z][a-z0-9+.-]*):\/\//i.exec(template);

        if (!kind || EDITORS.indexOf(kind[1].toLowerCase()) === -1 || template.indexOf('{path}') === -1) {
            return '';
        }

        var where = String(path).split('/').map(encodeURIComponent).join('/');

        return template.replace(/\{path\}/g, function () { return where; }).replace(/\{line\}/g, String(line || 1));
    }

    function editorLink(diff) {
        // The first line this change adds or takes away, as the file reads now.
        var hunk = /^@@ -(\d+)(?:,\d+)? \+\d+(?:,\d+)? @@[^\n]*\n((?: [^\n]*\n)*)/m.exec(String(diff.unified || ''));
        var line = hunk ? Math.max(1, Number(hunk[1]) + (hunk[2].match(/\n/g) || []).length) : 1;
        var address = editorAddress(pref('editor-link'), diff.path, line);

        if (!address) {
            return null;
        }

        var link = el('a', 'quiet-btn editor-link');
        link.href = address;
        link.appendChild(icon('external'));
        link.appendChild(el('span', null, 'Open in your editor'));
        link.title = 'The live file, at line ' + line;

        return link;
    }

    var editorBox = document.getElementById('editor-template');

    if (editorBox) {
        editorBox.value = pref('editor-link') || '';
        editorBox.addEventListener('change', function () {
            var typed = editorBox.value.trim();
            var good = typed === '' || editorAddress(typed, 'x', 1) !== '';
            editorBox.setAttribute('aria-invalid', String(!good));

            if (good) {
                setPref('editor-link', typed || null);
            }

            setText(document.getElementById('editor-result'), !good ? 'That is not a link to an editor. Start with your editor (vscode, cursor, phpstorm and so on) and keep {path} in it.'
                : typed ? 'Saved. A file in a review now has “Open in your editor”.' : 'Turned off.');
        });
    }

    function renderDiff(diff, open, onNote) {
        var details = el('details', 'diff-file');
        details.open = !!open;

        if (!diff.label) {
            details.setAttribute('data-path', diff.path);
        }

        var summary = el('summary');
        var left = el('span', 'diff-file-left');
        left.appendChild(icon('chev', 'chev'));
        left.appendChild(diffName(diff));
        summary.appendChild(left);

        var stats = el('span', 'diff-stats');
        stats.appendChild(el('span', 'diff-op', operationWord(diff.operation)));
        summary.appendChild(stats);
        details.appendChild(summary);

        // For a developer: the file's path, to paste into an editor or a terminal.
        var copyPath = button('Copy path', 'quiet', function (event) {
            // It sits in the file's row: copying must not also fold or open the file.
            event.preventDefault();
            event.stopPropagation();
            copyText(diff.path).then(function () {
                copied(copyPath);
            }, function () {
                relabel(copyPath, 'Not copied');
            });
            window.setTimeout(function () { relabel(copyPath, 'Copy path'); }, 2000);
        }, 'copy');
        copyPath.classList.add('copy-path', 'detail-only');
        copyPath.hidden = !!diff.label;
        copyPath.setAttribute('aria-label', 'Copy the path ' + diff.path);

        var body = el('div', 'diff-code');

        if (diff.is_binary) {
            var note = String(diff.unified || 'A picture or other binary file. It is not shown as text.')
                .replace(/\((\d+) bytes\)/, function (all, bytes) { return '(' + sizeText(Number(bytes)) + ')'; });
            body.appendChild(el('p', 'binary', note));
            details.appendChild(body);

            return details;
        }

        // In the review it sits with the other tools for the file.
        if (onNote) {
            details.copyPath = copyPath;
        } else {
            stats.appendChild(copyPath);
        }

        stats.appendChild(el('span', 'st-ok detail-only', '+' + diff.lines_added));
        stats.appendChild(el('span', (diff.lines_removed ? 'st-err' : 'st-muted') + ' detail-only', '-' + diff.lines_removed));

        var oldLine = 0;
        var newLine = 0;
        var started = false;
        // Removed lines waiting for the added lines that follow them, to mark the changed words.
        var removed = [];
        var addedIndex = 0;
        var spaceOnlyPairs = 0;
        var hunkCount = 0;
        var wordRows = 0;

        String(diff.unified || '').split('\n').forEach(function (line) {
            if (!line) {
                return;
            }

            var hunk = /^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/.exec(line);

            if (hunk) {
                started = true;
                oldLine = Number(hunk[1]);
                newLine = Number(hunk[2]);
                var hunkRow = el('div', 'diff-line hunk');
                hunkRow.appendChild(el('span', 'detail-only', 'From line ' + newLine));
                // Simple view: line numbers mean little to most people. A file changed in several
                // places says which part this is; a file changed in one place needs no heading.
                hunkCount += 1;
                hunkRow.appendChild(el('span', 'simple-only hunk-simple', 'Part ' + hunkCount));
                body.appendChild(hunkRow);

                return;
            }

            // The "--- a/file" and "+++ b/file" lines before the first hunk say nothing new.
            if (!started) {
                return;
            }

            var sign = line.charAt(0);
            var row = el('div', 'diff-line');
            var number = '';

            if (sign === '\\') {
                // "\ No newline at end of file"
                body.appendChild(el('div', 'diff-line hunk', line.slice(1).trim()));

                return;
            }

            if (sign === '+') {
                row.className = 'diff-line add';
                number = String(newLine++);
            } else if (sign === '-') {
                row.className = 'diff-line del';
                number = String(oldLine++);
            } else {
                row.dataset.old = String(oldLine++);
                number = String(newLine++);
            }

            if (sign !== '-') {
                row.dataset.newLine = number;
            }

            var textNode = el('span', 'diff-text', line.slice(1));

            if (onNote && (sign === '+' || sign === '-')) {
                // A changed line's number is a button: press it to leave a note for Claude.
                var numberButton = el('button', 'diff-ln note-btn', number);
                numberButton.type = 'button';
                numberButton.setAttribute('aria-label', 'Leave a note on line ' + number + (sign === '-' ? ', a removed line' : ''));
                numberButton.title = 'Leave a note on this line';
                (function (where) {
                    numberButton.addEventListener('click', function () {
                        onNote(where);
                    });
                }({ path: diff.path, line: Number(number), sign: sign, text: line.slice(1), row: row, button: numberButton }));
                row.appendChild(numberButton);
            } else {
                row.appendChild(el('span', 'diff-ln', number));
            }
            row.appendChild(el('span', 'diff-sign', sign === '+' || sign === '-' ? sign : ' '));
            row.appendChild(textNode);

            // "Show only the words": what a visitor reads on this line, as it was and as it will be.
            var seen = sign === '+' || sign === '-' ? visibleWords(line.slice(1), diff) : '';

            if (seen) {
                row.classList.add('has-words');
                row.setAttribute('data-words', seen);
                var said = el('span', 'diff-words');
                said.appendChild(el('span', 'words-tag', sign === '+' ? 'Now: ' : 'Was: '));
                var wordsText = el('span', 'words-text');
                wordsText.appendChild(document.createTextNode(seen));
                said.appendChild(wordsText);
                row.appendChild(said);
                wordRows += 1;
            }

            body.appendChild(row);

            // A run of removed lines followed by added lines: the first removed line pairs with
            // the first added line, and so on, and only the words that differ are marked.
            if (sign === '-') {
                if (addedIndex) {
                    removed = [];
                    addedIndex = 0;
                }

                removed.push({ node: textNode, text: line.slice(1) });
            } else if (sign === '+' && removed.length) {
                // The removed line that starts with the same word ("font-size" with "font-size"),
                // else the one in the same place in the run.
                var lead = firstWord(line.slice(1));
                var match = null;

                removed.forEach(function (candidate) {
                    if (!match && !candidate.used && firstWord(candidate.text) === lead) {
                        match = candidate;
                    }
                });

                if (!match && removed[addedIndex] && !removed[addedIndex].used) {
                    match = removed[addedIndex];
                }

                if (match) {
                    match.used = true;
                    markWords(match, { node: textNode, text: line.slice(1) });

                    // Only the code around the words changed (a class, a tag): no words to show.
                    var pairRow = match.node.parentNode;

                    if (seen && pairRow.getAttribute('data-words') === seen) {
                        row.classList.remove('has-words');
                        pairRow.classList.remove('has-words');
                        wordRows -= 2;
                    } else if (seen && pairRow.getAttribute('data-words')) {
                        // The words this line replaces, for the review's word check.
                        row.setAttribute('data-was', pairRow.getAttribute('data-words'));
                        // Both read as words: mark the ones that differ, as in the code.
                        markWords({ node: pairRow.querySelector('.words-text'), text: pairRow.getAttribute('data-words') },
                            { node: row.querySelector('.words-text'), text: seen });
                    }

                    // Only the spacing differs: both lines can be hidden in Detailed view.
                    if (match.text !== line.slice(1) && match.text.replace(/\s+/g, '') === line.slice(1).replace(/\s+/g, '')) {
                        row.classList.add('space-only');
                        match.node.parentNode.classList.add('space-only');
                        spaceOnlyPairs += 1;
                    }
                }

                addedIndex += 1;
            } else {
                removed = [];
                addedIndex = 0;
            }
        });

        details.setAttribute('data-space-only', String(spaceOnlyPairs));
        details.setAttribute('data-words', String(Math.max(0, wordRows)));
        Array.prototype.forEach.call(body.querySelectorAll('.hunk-simple'), function (label) {
            if (hunkCount < 2) {
                label.parentNode.classList.add('one-part');
            } else {
                label.appendChild(document.createTextNode(' of ' + hunkCount));
            }
        });
        markFarContext(body);
        body.appendChild(el('p', 'words-none', 'No words a visitor reads change in this file, only code or styles. Preview on the page shows what it does.'));
        details.appendChild(body);

        return details;
    }

    // The new words of a draft over two pages or more, in one fold on its card, each under its page
    // (words.js). Null for a draft of one page: its words are read in the change itself.
    function newWordsFold(diffs) {
        var found = window.WebgenticWords.newWords(diffs, visibleWords);

        if (found.length < 2) {
            return null;
        }

        // A page's title, words, search title and search description are all on that one page.
        var pages = found.map(function (one) {
            return String(one.diff.path).replace(/^([a-z0-9]+:[a-z_]+\/\d+)\/[a-z_]+$/, '$1');
        }).filter(function (path, at, list) { return list.indexOf(path) === at; }).length;
        var fold = el('details', 'new-words');
        var head = el('summary');
        head.appendChild(icon('chev', 'chev'));
        head.appendChild(el('span', null, 'The new words, on ' + pages + (pages === 1 ? ' page' : ' pages')));
        fold.appendChild(head);

        // A header or a footer is seen on many pages, so with one of them this is a count of files.
        if (found.some(function (one) { return /(?:^|\/)(?:includes?|inc|partials?|parts|template-parts|templates|layouts?|components|snippets)\/|(?:^|\/)(?:header|footer|nav|menu|sidebar|head)(?:[-.][^\/]*)?$/i.test(one.diff.path); })) {
            head.lastChild.textContent = 'The new words, in ' + found.length + ' files, some shared by pages';
        }

        var note = el('div', 'new-words-page');
        note.appendChild(el('p', 'new-words-name', 'Some words can be missing here: the change below has every word.'));
        fold.appendChild(note);
        found.forEach(function (one) {
            var part = el('div', 'new-words-page');
            var name = el('p', 'new-words-name');
            name.appendChild(diffName(one.diff));
            part.appendChild(name);
            one.words.forEach(function (text) { part.appendChild(el('p', 'new-words-text', text)); });
            fold.appendChild(part);
        });

        return fold;
    }

    // The words a visitor reads on one line of a page or a template: tags, template code,
    // comments and entities taken out. Empty for styles, scripts and lines that are only code.
    function visibleWords(text, diff) {
        if (!diff.label && !/\.(html?|php|phtml|twig|md|txt)$/i.test(String(diff.path || ''))) {
            return '';
        }

        // A form's line is code, and a person reads which form comes there.
        var form = window.WebgenticWords.formWords(String(text));

        if (form) {
            return form;
        }

        var named = {
            amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', copy: '\u00a9', reg: '\u00ae', trade: '\u2122',
            mdash: '\u2014', ndash: '\u2013', hellip: '\u2026', rsquo: '\u2019', lsquo: '\u2018', rdquo: '\u201d',
            ldquo: '\u201c', pound: '\u00a3', euro: '\u20ac'
        };
        var words = String(text)
            .replace(/<\?(?:php|=)?[\s\S]*?(?:\?>|$)/g, ' ')
            .replace(/\{\{[\s\S]*?(?:\}\}|$)|\{%[\s\S]*?(?:%\}|$)|\{#[\s\S]*?(?:#\}|$)/g, ' ')
            .replace(/<!--[\s\S]*?(?:-->|$)/g, ' ')
            .replace(/<\/?[A-Za-z][^>]*(?:>|$)/g, ' ')
            .replace(/^[^<]*?\b[\w-]+="[^"]*"\s*\/?>/, ' ');

        // What is left is a line of code (PHP, an attribute list), not words on the page.
        // A price in dollars is not code, nor is a semicolon inside a sentence or before a closing tag.
        var bare = words.replace(/&(?:#\w{1,8}|[a-z]\w{1,31});/gi, 'x');
        var closed = /;\s*<\/(?!script|style)[a-z][\w-]*>\s*$/i.test(text);

        if (/[{}]|\$(?:[A-Za-z_(]|\s*$)|=\s*["'(]|=>|->|::|^\s*(?:\/\/|\/\*|\*|#)|^\s*['"][^'"]*['"]\s*[,)]/.test(bare)
            || (bare.indexOf(';') !== -1 && ((!closed && /;\s*$/.test(bare)) || /;[^\s]|;\s+(?:\?>|\/[/*])|=|\w\(|^\s*[a-z-]+\s*:\s|^\s*(?:return|break|continue|case|var|let|const|echo|end(?:if|for|foreach|while|switch))\b/.test(bare)))) {
            return '';
        }

        words = words.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, function (all, name) {
            if (name.charAt(0) === '#') {
                var code = name.charAt(1).toLowerCase() === 'x' ? parseInt(name.slice(2), 16) : parseInt(name.slice(1), 10);

                return code > 0 && code < 0x110000 ? String.fromCodePoint(code) : all;
            }

            return Object.prototype.hasOwnProperty.call(named, name) ? named[name] : all;
        }).replace(/\s+/g, ' ').trim();

        // Letters of any script, not marks alone.
        return /[0-9A-Za-z\u00aa\u00b5\u00ba\u00c0-\u00d6\u00d8-\u00f6\u00f8-\u1fff\u2c00-\u2dff\u3040-\u30ff\u3105-\ud7ff\uf900-\ufdff\ufe70-\ufefc\uff10-\uffdc]/.test(words) ? words : '';
    }

    // Simple view: read a review as words only, or with every line. Both kept in this browser.
    /*
     * In "Show only the words", a long paragraph shows the sentences that changed; the others
     * fold to "…", one press away ("Show the whole paragraph"). The words are moved into sentence
     * spans, not rewritten: the marked words and the text stay as they were.
     */
    function foldSentences(list) {
        // A file folds when one of its marked lines is long; then all its marked lines fold, so a
        // "Was:" and its "Now:" read the same way.
        var files = list.querySelectorAll('.diff-file').length ? list.querySelectorAll('.diff-file') : [list];
        var marked = [];

        Array.prototype.forEach.call(files, function (file) {
            var texts = Array.prototype.filter.call(file.querySelectorAll('.diff-line.has-words .words-text'), function (text) {
                return !!text.querySelector('.diff-word');
            });

            if (texts.some(function (text) { return text.textContent.length >= 120; })) {
                marked = marked.concat(texts);
            }
        });

        marked.forEach(function (text) {

            var sentences = [[]];

            Array.prototype.slice.call(text.childNodes).forEach(function (node) {
                if (node.nodeType !== 3) {
                    sentences[sentences.length - 1].push(node);

                    return;
                }

                var parts = node.textContent.split(/([.!?]\s+)/);

                for (var i = 0; i < parts.length; i += 2) {
                    var piece = parts[i] + (parts[i + 1] || '');

                    if (piece) {
                        sentences[sentences.length - 1].push(document.createTextNode(piece));
                    }

                    if (parts[i + 1] !== undefined) {
                        sentences.push([]);
                    }
                }
            });

            sentences = sentences.filter(function (nodes) { return nodes.length > 0; });
            var changed = sentences.map(function (nodes) {
                return nodes.some(function (node) { return node.nodeType === 1; });
            });

            if (sentences.length < 2 || changed.every(Boolean) || !changed.some(Boolean)) {
                return;
            }

            text.textContent = '';
            sentences.forEach(function (nodes, index) {
                if (!changed[index] && (index === 0 || changed[index - 1])) {
                    text.appendChild(el('span', 'folded-gap', index === 0 ? '… ' : ' … '));
                }

                var wrap = el('span', changed[index] ? 'sentence' : 'sentence far-sentence');
                nodes.forEach(function (node) { wrap.appendChild(node); });
                text.appendChild(wrap);
            });
            // One button, under the new words: it opens the whole paragraph, as it was and as it
            // will be, for every folded line of the file.
            if (text.closest('.diff-line.add')) {
                var whole = button('Show the whole paragraph', 'quiet', function () {
                    var file = text.closest('.diff-file') || list;
                    Array.prototype.forEach.call(file.querySelectorAll('.words-text'), function (node) { node.classList.add('all-sentences'); });
                    Array.prototype.forEach.call(file.querySelectorAll('.whole-paragraph'), function (node) { node.remove(); });
                });
                whole.classList.add('whole-paragraph');
                text.parentNode.appendChild(whole);
            }
        });
    }

    function simpleCodeBar(list, textFix) {
        foldSentences(list);
        var bar = el('div', 'simple-code-bar simple-only');
        var changedRows = Array.prototype.filter.call(list.querySelectorAll('.diff-line.add, .diff-line.del'), function (row) {
            return !row.classList.contains('split-copy') && !row.classList.contains('space-only');
        });
        // Every changed line has words a visitor reads, so reading the words hides nothing.
        var onlyWords = changedRows.length > 0 && changedRows.every(function (row) { return row.classList.contains('has-words'); });
        var modes = [];

        if (list.querySelector('.has-words')) {
            modes.push(['words', 'Words', 'words-only-btn', 'Only the words a visitor reads, as they were and as they will be']);
        }

        modes.push(['lines', 'Code', 'changed-lines-btn', 'The lines that change, as they are in the files']);

        if (list.querySelector('.far-context')) {
            modes.push(['all', 'Every line', 'all-lines-btn', 'The unchanged lines around each change too']);
        }

        var group = el('div', 'seg-tabs cols-' + modes.length);
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', 'Read this change as');
        var modeButtons = {};

        function readAs(mode, keep) {
            list.classList.toggle('words-only', mode === 'words');
            list.classList.toggle('all-lines', mode === 'all');
            modes.forEach(function (one) {
                modeButtons[one[0]].setAttribute('aria-pressed', String(one[0] === mode));
            });

            // The words are short: every file opens, so nothing is hidden behind a fold.
            if (mode === 'words') {
                Array.prototype.forEach.call(list.querySelectorAll('details.diff-file'), function (file) {
                    file.open = true;
                });
            }

            if (keep) {
                setPref('words-only', mode === 'words' ? '1' : '0');
                setPref('all-lines', mode === 'all' ? '1' : '0');
            }
        }

        modes.forEach(function (one) {
            var node = el('button', 'seg-tab ' + one[2], one[1]);
            node.type = 'button';
            node.title = one[3];
            node.addEventListener('click', function () { readAs(one[0], true); });
            modeButtons[one[0]] = node;
            group.appendChild(node);
        });

        // A change that is all words opens as words, unless this browser chose otherwise before.
        var openAs = modeButtons.all && pref('all-lines') === '1' ? 'all'
            : modeButtons.words && (pref('words-only') === '1' || (pref('words-only') === null && (textFix || onlyWords))) ? 'words' : 'lines';
        readAs(openAs, false);
        bar.appendChild(group);
        // Read as words, the switch is not needed to decide: "See the code" in More brings it.
        bar.classList.toggle('tucked', openAs === 'words');
        bar.reveal = function () {
            bar.classList.remove('tucked');
            readAs('lines', false);
        };

        // Every "Now:" line of the change, as plain text: to proofread, or to send to someone.
        var copyWords = button('Copy the new words', 'quiet', function () {
            var lines = [];

            Array.prototype.forEach.call(list.querySelectorAll('.diff-line.add.has-words'), function (row) {
                var words = row.getAttribute('data-words') || '';

                if (!row.classList.contains('split-copy') && words && lines[lines.length - 1] !== words) {
                    lines.push(words);
                }
            });
            copyText(lines.join('\n')).then(function () {
                copied(copyWords, lines.length === 1 ? 'The new words are copied' : lines.length + ' lines copied');
            }, function () {
                relabel(copyWords, 'Not copied');
            });
        }, 'copy');
        copyWords.classList.add('copy-new-words', 'detail-only');
        copyWords.title = 'Copy the words a visitor will read once this is published, one line each';
        copyWords.hidden = !list.querySelector('.diff-line.add.has-words');
        var copyHome = document.getElementById('review-copy-list');
        (copyHome || bar).appendChild(copyWords);

        // The words as they were and as they will be. On a draft they are in "Copy a summary".
        var copyBoth = button('Copy before and after', 'quiet', function () {
            var take = function (sign) {
                var lines = [];

                Array.prototype.forEach.call(list.querySelectorAll('.diff-line.' + sign + '.has-words'), function (row) {
                    var words = row.getAttribute('data-words') || '';

                    if (!row.classList.contains('split-copy') && words && lines[lines.length - 1] !== words) {
                        lines.push(words);
                    }
                });

                return lines.join('\n');
            };
            copyText('Before:\n' + take('del') + '\n\nAfter:\n' + take('add')).then(function () {
                copied(copyBoth, 'Before and after are copied');
            }, function () {
                relabel(copyBoth, 'Not copied');
            });
        }, 'copy');
        copyBoth.classList.add('copy-before-after');
        copyBoth.title = 'Copy the old words and the new words, to send to someone';
        copyBoth.hidden = !list.querySelector('.diff-line.add.has-words') || !list.querySelector('.diff-line.del.has-words');

        if (!copyHome) {
            bar.appendChild(copyBoth);
        }

        // Offered only where there is a choice.
        group.hidden = modes.length < 2;
        bar.hidden = group.hidden && (!!copyHome || (copyWords.hidden && copyBoth.hidden));

        return bar;
    }

    /*
     * Under a review's files, in both views: slips in the words the change adds (the same word
     * twice, a quote or bracket opened and not closed, a space before a comma or full stop), and
     * the links and pictures it adds, as plain addresses. Only what the change adds: a slip the
     * page had already is not this change's. A hint, never a block. Null when there is nothing.
     */
    function reviewHints(list) {
        var rowsOf = function (sign) {
            return Array.prototype.filter.call(list.querySelectorAll('.diff-line.' + sign), function (row) {
                return !row.classList.contains('split-copy');
            });
        };
        var wordsOf = function (rows) {
            return rows.map(function (row) { return row.getAttribute('data-words') || ''; }).filter(Boolean).join('\n');
        };
        var addRows = rowsOf('add');
        var added = wordsOf(addRows);
        var removed = wordsOf(rowsOf('del'));
        // Each slip keeps the first new line it is on, so pressing it shows that line.
        var slips = [];
        var slipAt = function (text, test) {
            var row = null;

            addRows.forEach(function (candidate) {
                if (!row && test(candidate.getAttribute('data-words') || '')) {
                    row = candidate;
                }
            });
            slips.push({ text: text, row: row });
        };
        var twice = /(^|[^A-Za-zÀ-ɏ'’-])([A-Za-zÀ-ɏ]+)\s+\2(?![A-Za-zÀ-ɏ'’-])/gi;
        var found = {};
        var match;

        while ((match = twice.exec(added)) !== null) {
            var pair = (match[2] + ' ' + match[2]).toLowerCase();

            if (!found[pair] && removed.toLowerCase().indexOf(pair) === -1) {
                found[pair] = true;
                slipAt('“' + match[2] + ' ' + match[2] + '”: the same word twice', (function (words) {
                    return function (text) { return text.toLowerCase().indexOf(words) !== -1; };
                }(pair)));
            }

            twice.lastIndex = match.index + match[0].length - match[2].length;
        }

        var count = function (text, mark) { return text.split(mark).length - 1; };
        [['“', '”'], ['(', ')'], ['[', ']']].forEach(function (marks) {
            var now = count(added, marks[0]) - count(added, marks[1]);

            if (now !== 0 && now !== count(removed, marks[0]) - count(removed, marks[1])) {
                // One mark named, so the line cannot break between two marks.
                var name = marks[0] === '“' ? 'a quote' : 'a bracket';
                var mark = now > 0 ? marks[0] : marks[1];
                slipAt(now > 0 ? name + ' opened with ' + marks[0] + ' and not closed' : name + ' closed with ' + marks[1] + ' that was never opened', function (text) {
                    return count(text, marks[0]) !== count(text, marks[1]) && text.indexOf(mark) !== -1;
                });
            }
        });

        if (count(added, '"') % 2 === 1 && count(removed, '"') % 2 === 0) {
            slipAt('a " quote mark with no partner', function (text) { return count(text, '"') % 2 === 1; });
        }

        // Slips that count: each found more often in the new words than in the old.
        [
            [/[A-Za-zÀ-ɏ0-9]\s+[,.](?=\s|$)/g, 'a space before a comma or full stop'],
            // ",," or ". ." typed twice; "..." is meant, so a third full stop is left alone.
            [/(^|[^.])(,\s*,|\.\s*\.)(?![.])/g, 'a comma or full stop typed twice'],
            // A sentence that starts with a small letter: "morning. the", not "e.g. the" or "etc. and".
            [/(^|[^A-Za-zÀ-ɏ.])(?!(?:etc|incl|approx|vs|min|max|nos|ref|tel|est|dept)\.)[A-Za-zÀ-ɏ]{3,}[.!?]\s+[a-zß-ÿ]/g, 'a sentence that starts with a small letter'],
        ].forEach(function (rule) {
            var hits = function (text) { return (text.match(rule[0]) || []).length; };

            if (hits(added) > hits(removed)) {
                slipAt(rule[1], function (text) { return hits(text) > 0; });
            }
        });

        // The owner's house words: a word they never use, newly in the change.
        ((lastSettings && lastSettings.house_rules) || []).slice(0, 100).forEach(function (rule) {
            var avoid = String(rule.avoid || '');

            if (avoid.length < 2) {
                return;
            }

            var pattern = new RegExp('(^|[^A-Za-zÀ-ɏ0-9])' + avoid.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(?![A-Za-zÀ-ɏ0-9])', 'gi');
            var hits = function (text) { return (text.match(pattern) || []).length; };

            if (hits(added) > hits(removed)) {
                slipAt('“' + avoid + '”: your house words ' + (rule.use ? 'say “' + rule.use + '”' : 'leave it out'), function (text) {
                    pattern.lastIndex = 0;

                    return hits(text) > 0;
                });
            }
        });

        // A line that ended a sentence, and now does not: "every morning." became "every morning".
        var lostStop = addRows.filter(function (row) {
            var was = row.getAttribute('data-was') || '';
            var now = row.getAttribute('data-words') || '';

            return /[.!?][”"’)]?$/.test(was) && /[A-Za-zÀ-ɏ0-9]$/.test(now);
        });

        if (lostStop.length) {
            slips.push({ text: 'a full stop missing at the end', row: lostStop[0] });
        }

        // The addresses a change adds: href and src values new in its added lines.
        var targets = function (rows) {
            var out = { href: [], src: [] };
            var attribute = /\b(href|src)\s*=\s*["']([^"'<>\s]{1,300})["']/gi;

            rows.forEach(function (row) {
                var text = (row.querySelector('.diff-text') || row).textContent;
                var hit;

                while ((hit = attribute.exec(text)) !== null) {
                    var key = hit[1].toLowerCase();

                    if (out[key].indexOf(hit[2]) === -1 && !/^(#|javascript:|data:|\{|<\?)/i.test(hit[2])) {
                        out[key].push(hit[2]);
                    }
                }
            });

            return out;
        };
        var before = targets(rowsOf('del'));
        var after = targets(rowsOf('add'));
        var newLinks = after.href.filter(function (href) { return before.href.indexOf(href) === -1; });
        var newPictures = after.src.filter(function (src) { return before.src.indexOf(src) === -1 && /\.(png|jpe?g|gif|webp|svg|avif)(\?|$)/i.test(src); });

        if (!slips.length && !newLinks.length && !newPictures.length) {
            return null;
        }

        var box = el('div', 'review-hints');

        if (slips.length) {
            var check = el('div', 'word-check');
            check.setAttribute('role', 'note');
            check.appendChild(el('p', 'word-check-head', 'Check the new words:'));
            var slipList = el('ul', 'word-check-list');
            slips.forEach(function (slip) {
                var item = el('li');

                // Pressing a slip shows the line it is on, marked as J and K mark a change.
                if (slip.row) {
                    var show = button(slip.text, 'link-btn slip-go', function () {
                        var file = slip.row.closest('details');

                        if (file && !file.open) {
                            file.open = true;
                        }

                        Array.prototype.forEach.call(reviewPanel.querySelectorAll('.spot-now'), function (node) {
                            node.classList.remove('spot-now');
                        });
                        slip.row.classList.add('spot-now');
                        slip.row.scrollIntoView({ block: 'center' });
                        // The hint just pressed stays marked, so it is clear which line is shown.
                        Array.prototype.forEach.call(slipList.querySelectorAll('.slip-go'), function (other) {
                            other.removeAttribute('aria-current');
                        });
                        show.setAttribute('aria-current', 'true');
                        setText(spotStatus, 'Showing the line with ' + slip.text);
                    });
                    show.className = 'link-btn slip-go';
                    show.title = 'Show the line it is on';
                    item.appendChild(show);
                } else {
                    item.appendChild(document.createTextNode(slip.text));
                }

                slipList.appendChild(item);
            });
            check.appendChild(slipList);
            check.appendChild(el('p', 'field-note', slips.some(function (slip) { return slip.row; })
                ? 'Press one to see its line. Only a hint: if it is meant, publish it as it is.'
                : 'Only a hint. If it is meant, publish it as it is.'));
            box.appendChild(check);
        }

        // A link on this site reads as its address on the site; a picture as its file name (the
        // whole path on hover).
        var siteHost = '';

        try {
            siteHost = siteUrl ? new URL(siteUrl).host : '';
        } catch (e) {
            siteHost = '';
        }

        var ownSite = newLinks.every(function (href) {
            try {
                return !siteHost || new URL(href, siteUrl || 'http://x.invalid/').host === siteHost || /^\//.test(href);
            } catch (e) {
                return false;
            }
        });

        [[newLinks, ownSite ? 'Adds a link to a page on your site' : 'Adds a link to', ownSite ? 'Adds links to pages on your site' : 'Adds links to'], [newPictures, 'Adds a picture', 'Adds pictures']].forEach(function (group) {
            if (!group[0].length) {
                return;
            }

            var line = el('p', 'new-targets');
            line.appendChild(el('span', 'new-targets-label', (group[0].length === 1 ? group[1] : group[2]) + ': '));
            group[0].slice(0, 5).forEach(function (address, index) {
                if (index) {
                    line.appendChild(document.createTextNode(', '));
                }

                // A new link opens in a new tab, to check where it goes; a picture's address is shown.
                var opens = null;

                try {
                    opens = group[0] === newLinks && siteUrl ? new URL(address, siteUrl) : null;
                } catch (e) {
                    opens = null;
                }

                if (opens && /^https?:$/.test(opens.protocol)) {
                    var link = el('a', 'new-target', address);
                    link.href = opens.href;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    link.title = 'Open ' + opens.href + ' in a new tab, to check where it goes';
                    line.appendChild(link);
                } else {
                    var shown = el('code', 'new-target', group[0] === newPictures ? address.split('?')[0].split('/').pop() : address);
                    shown.title = address;
                    line.appendChild(shown);
                }
            });

            if (group[0].length > 5) {
                line.appendChild(document.createTextNode(' and ' + (group[0].length - 5) + ' more'));
            }

            box.appendChild(line);
        });

        return box;
    }

    // Simple view shows one unchanged line before and after each change, not three: the rest is
    // code a person does not need to read. Detailed shows them all.
    function markFarContext(body) {
        var rows = Array.prototype.slice.call(body.children);
        var isChange = function (row) { return row.classList.contains('add') || row.classList.contains('del'); };
        var isHunk = function (row) { return row.classList.contains('hunk'); };
        var since = rows.map(function () { return Infinity; });
        var until = rows.map(function () { return Infinity; });
        var last = Infinity;

        rows.forEach(function (row, index) {
            last = isHunk(row) ? Infinity : isChange(row) ? 0 : last + 1;
            since[index] = last;
        });

        last = Infinity;

        for (var index = rows.length - 1; index >= 0; index--) {
            last = isHunk(rows[index]) ? Infinity : isChange(rows[index]) ? 0 : last + 1;
            until[index] = last;
        }

        rows.forEach(function (row, index) {
            if (!isHunk(row) && !isChange(row) && row.classList.contains('diff-line') && since[index] > 1 && until[index] > 1) {
                row.classList.add('far-context');
            }
        });
    }

