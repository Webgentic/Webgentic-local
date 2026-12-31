    /* In this part: The files of a change: grouping, contents, patches copied and brought in. */
    /*
     * One file of a change: a row with its name, what happened to it and how many lines, and
     * under it, once opened, the lines that changed. One line number per line (the new file's,
     * or the old one's for a removed line), a + or - as well as the colour, and the hunk
     * headers ("@@ -5,3 +5,3 @@") said in words.
     */
    // Split a line into words, runs of spaces and single punctuation marks, so "#2563eb" or
    // "color: red;" change only in the part that changed.
    function wordParts(text) {
        return String(text).match(/[A-Za-z0-9_\u00C0-\uFFFF]+|\s+|[^A-Za-z0-9_\s\u00C0-\uFFFF]/g) || [];
    }

    /*
     * Mark the words that differ between a removed line and the added line that replaced it:
     * the same words at the start and the end are left plain, the middle is marked. Text only:
     * the parts are text nodes and <mark> elements, never markup from the file.
     */
    function firstWord(text) {
        return (String(text).match(/[A-Za-z0-9_]+/) || [''])[0];
    }

    function markWords(before, after) {
        var a = wordParts(before.text);
        var b = wordParts(after.text);

        if (a.length > 400 || b.length > 400 || before.text === after.text) {
            return;
        }

        var start = 0;

        while (start < a.length && start < b.length && a[start] === b[start]) {
            start++;
        }

        var endA = a.length;
        var endB = b.length;

        while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) {
            endA--;
            endB--;
        }

        // Nothing in common but spaces and punctuation: these are different lines, and marking
        // all of each says nothing more.
        if (!a.slice(0, start).concat(a.slice(endA)).some(function (part) { return /[A-Za-z0-9]/.test(part); })) {
            return;
        }

        [[before.node, a, endA], [after.node, b, endB]].forEach(function (side) {
            var node = side[0];
            var parts = side[1];
            var end = side[2];
            node.textContent = '';
            node.appendChild(document.createTextNode(parts.slice(0, start).join('')));

            if (end > start) {
                node.appendChild(el('mark', 'diff-word', parts.slice(start, end).join('')));
            }

            node.appendChild(document.createTextNode(parts.slice(end).join('')));
        });
    }

    // Which shelf of the contents bar a file goes on, by its kind.
    function fileGroup(path) {
        var name = path.split('/').pop().toLowerCase();
        var ext = name.indexOf('.') === -1 ? '' : name.split('.').pop();

        if (/^(css|scss|sass|less)$/.test(ext)) {
            return 'Styles';
        }

        if (/^(js|mjs)$/.test(ext)) {
            return 'Scripts';
        }

        if (/^(png|jpe?g|gif|svg|webp|avif|ico|bmp)$/.test(ext)) {
            return 'Pictures';
        }

        if (/^(json|xml|ya?ml|ini|htaccess|neon|lock)$/.test(ext) || name === '.htaccess') {
            return 'Settings';
        }

        if (/^(php|phtml|twig|html?|tpl|inc|theme|module)$/.test(ext)) {
            return 'Templates and code';
        }

        return 'Other files';
    }

    /*
     * In a change of several files: every file grouped by kind, a jump to each, and a "Viewed"
     * tick that folds the file away and counts what is left to read.
     */
    /*
     * Old and new side by side, for Detailed view. The rows of each file are moved, not copied,
     * into two columns: removed lines on the left, added lines on the right, an unchanged line on
     * both sides (the left one a copy with its old number). Moving keeps the line-number buttons,
     * the notes and the word marks working, and moving them back restores the one column.
     */
    function splitBar(list) {
        var row = el('label', 'split-toggle detail-only');
        var box = el('input');
        box.type = 'checkbox';
        box.id = 'split-view';
        box.checked = pref('split') === '1';
        row.appendChild(box);
        row.appendChild(el('span', null, 'Old and new side by side'));

        var tip = el('span', 'split-tip', 'Narrow here: drag the edge of Webgentic to make it wider.');
        tip.hidden = true;
        row.appendChild(tip);

        function apply() {
            var on = box.checked && viewLevel() === 'detailed';
            list.classList.toggle('split', on);
            tip.hidden = !on || !inDock || list.clientWidth === 0 || list.clientWidth >= 560;
            Array.prototype.forEach.call(list.querySelectorAll('.diff-code'), function (body) {
                if (on) {
                    splitCode(body);
                } else {
                    unsplitCode(body);
                }
            });
        }

        box.addEventListener('change', function () {
            setPref('split', box.checked ? '1' : null);
            apply();
        });
        onViewChange = apply;
        apply();

        return row;
    }

    function splitCode(body) {
        if (body.querySelector(':scope > .diff-split')) {
            return;
        }

        var kids = Array.prototype.slice.call(body.children);

        if (!kids.some(function (node) { return node.classList.contains('diff-line'); })) {
            return;
        }

        // Each line with what follows it (a note, a note form) until the next line.
        var groups = [];
        kids.forEach(function (node) {
            if (node.classList.contains('diff-line') || !groups.length) {
                groups.push({ row: node, extras: [] });
            } else {
                groups[groups.length - 1].extras.push(node);
            }
        });

        var grid = el('div', 'diff-split');
        var dels = [];
        var adds = [];

        function cell(group) {
            var box = el('div', 'split-cell');

            if (!group) {
                box.classList.add('empty');

                return box;
            }

            box.appendChild(group.row);
            group.extras.forEach(function (node) { box.appendChild(node); });

            return box;
        }

        function flush() {
            for (var i = 0; i < Math.max(dels.length, adds.length); i += 1) {
                var pair = el('div', 'split-row');
                pair.appendChild(cell(dels[i]));
                pair.appendChild(cell(adds[i]));
                grid.appendChild(pair);
            }

            dels = [];
            adds = [];
        }

        groups.forEach(function (group) {
            var kind = group.row.classList;

            if (kind.contains('del')) {
                if (adds.length) {
                    flush();
                }

                dels.push(group);
            } else if (kind.contains('add')) {
                adds.push(group);
            } else {
                flush();
                var line = el('div', 'split-row');

                if (kind.contains('hunk') || !kind.contains('diff-line')) {
                    line.classList.add('full');
                    line.appendChild(group.row);
                    group.extras.forEach(function (node) { line.appendChild(node); });
                } else {
                    var copy = group.row.cloneNode(true);
                    copy.classList.add('split-copy');
                    copy.setAttribute('aria-hidden', 'true');
                    var number = copy.querySelector('.diff-ln');

                    if (number && group.row.dataset.old) {
                        number.textContent = group.row.dataset.old;
                    }

                    var left = el('div', 'split-cell');
                    left.appendChild(copy);
                    line.appendChild(left);
                    line.appendChild(cell(group));
                }

                grid.appendChild(line);
            }
        });
        flush();
        body.appendChild(grid);
    }

    function unsplitCode(body) {
        var grid = body.querySelector(':scope > .diff-split');

        if (!grid) {
            return;
        }

        var dels = [];
        var adds = [];

        function put(nodes) {
            Array.prototype.slice.call(nodes).forEach(function (node) { body.insertBefore(node, grid); });
        }

        function flush() {
            put(dels);
            put(adds);
            dels = [];
            adds = [];
        }

        Array.prototype.forEach.call(grid.children, function (line) {
            if (line.classList.contains('full')) {
                flush();
                put(line.childNodes);

                return;
            }

            var left = line.children[0];
            var right = line.children[1];

            if (left.firstElementChild && left.firstElementChild.classList.contains('split-copy')) {
                flush();
                put(right.childNodes);

                return;
            }

            Array.prototype.push.apply(dels, Array.prototype.slice.call(left.childNodes));
            Array.prototype.push.apply(adds, Array.prototype.slice.call(right.childNodes));
        });
        flush();
        grid.remove();
    }

    // The change as a patch, on the clipboard, for a developer to paste into a terminal or a
    // ticket. The same text as "Download as a patch".
    function copyPatchButton(changeId) {
        var copy = button('Copy as a patch', 'quiet', function () {
            copy.disabled = true;
            fetch(base + '/api/changes/' + changeId + '/patch', { credentials: 'same-origin' })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('not read');
                    }

                    return response.text();
                })
                .then(copyText)
                .then(function () {
                    copied(copy, 'Patch copied');
                }, function () {
                    relabel(copy, 'Not copied: use Download');
                })
                .then(function () {
                    window.setTimeout(function () {
                        relabel(copy, 'Copy as a patch');
                        copy.disabled = false;
                    }, 2500);
                });
        }, 'copy');
        copy.classList.add('copy-patch');

        return copy;
    }

    // The explanation on the start screen is for the first visit: once something has been
    // published, the person knows how it works, and what is offered below moves up.
    function renderLead() {
        var lead = welcome ? welcome.querySelector('.empty-lead') : null;

        if (lead) {
            lead.hidden = allChanges.some(function (change) { return change.status === 'applied' || change.status === 'reverted'; });
        }
    }

    var changeLogLink = document.getElementById('change-log-link');
    var changeLogJson = document.getElementById('change-log-json');

    if (changeLogLink) {
        changeLogLink.href = base + '/api/change-log';
    }

    // Last month's report: what changed, who asked, who published, as a page to print.
    var reportLink = document.getElementById('report-link');

    if (reportLink) {
        var lastMonth = new Date();
        lastMonth.setDate(1);
        lastMonth.setMonth(lastMonth.getMonth() - 1);
        reportLink.href = base + '/api/report?month=' + lastMonth.getFullYear() + '-' + ('0' + (lastMonth.getMonth() + 1)).slice(-2);
    }

    /*
     * Bring a change: a .patch or .diff file from a developer or another tool becomes a change
     * waiting for review, the same as one the AI made. No AI is used, and nothing is live until
     * it is published.
     */
    var patchOpen = document.getElementById('patch-open');
    var patchFile = document.getElementById('patch-file');

    if (patchOpen && patchFile) {
        patchOpen.addEventListener('click', function () {
            patchFile.value = '';
            patchFile.click();
        });
        patchFile.addEventListener('change', function () {
            var file = patchFile.files && patchFile.files[0];

            if (!file) {
                return;
            }

            if (file.size > 900 * 1024) {
                addNotice('That patch is too big', 'A patch file can be up to 900 KB here. Split it into smaller ones.', 'warn');

                return;
            }

            var reader = new FileReader();
            patchOpen.disabled = true;
            reader.onload = function () {
                var text = String(reader.result || '');
                ensureConversation('Patch: ' + file.name).then(function (id) {
                    return api('/api/patch', { method: 'POST', body: { conversation_id: id, patch: text, name: file.name, context: currentContext() } });
                }).then(function (result) {
                    patchOpen.disabled = false;
                    setRail(false);
                    addMessage('agent', 'Made a change from ' + file.name + ': ' + (result.files || []).length
                        + ((result.files || []).length === 1 ? ' file' : ' files') + ', without the AI. Nothing is live until you publish it.');
                    openReview(result.change_id, true);
                    loadChanges();
                }).catch(function (error) {
                    patchOpen.disabled = false;
                    addNotice('The patch was not used', error.message, 'warn');
                });
            };
            reader.onerror = function () {
                patchOpen.disabled = false;
                addNotice('That file could not be read', 'Choose the patch file again.', 'warn');
            };
            reader.readAsText(file);
        });
    }

    function contentsBar(diffs, nodes) {
        var box = el('nav', 'review-contents');
        box.setAttribute('aria-label', 'Files in this change, by kind');
        var head = el('div', 'contents-head');
        head.appendChild(el('span', 'field-label', 'In this change'));
        var count = el('span', 'st-muted contents-count');
        count.setAttribute('aria-live', 'polite');
        head.appendChild(count);
        var allSeen = button('Mark all viewed', 'link-btn', function () {
            ticks.forEach(function (tick, index) {
                if (!tick.checked) {
                    tick.checked = true;
                    tick.closest('.contents-row').classList.add('viewed');
                    nodes[tick.getAttribute('data-index')].open = false;
                }
            });
            refresh();
        });
        allSeen.className = 'link-btn contents-all';
        head.appendChild(allSeen);
        var copyPaths = button('Copy paths', 'link-btn', function () {
            copyText(diffs.filter(function (diff) { return !diff.label; }).map(function (diff) { return diff.path; }).join('\n')).then(function () {
                copied(copyPaths, 'Paths copied');
            }, function () {
                relabel(copyPaths, 'Not copied');
            });
        });
        copyPaths.className = 'link-btn contents-copy';
        copyPaths.title = 'Copy the path of every file in this change, one a line';
        head.appendChild(copyPaths);
        box.appendChild(head);
        var ticks = [];

        function refresh() {
            var seen = ticks.filter(function (tick) { return tick.checked; }).length;
            setText(count, seen === ticks.length ? 'All ' + ticks.length + ' viewed' : seen + ' of ' + ticks.length + ' viewed');
            allSeen.hidden = seen === ticks.length;
        }

        ['Templates and code', 'Styles', 'Scripts', 'Pictures', 'Settings', 'Other files'].forEach(function (group) {
            var members = [];

            diffs.forEach(function (diff, index) {
                if (fileGroup(diff.path) === group) {
                    members.push(index);
                }
            });

            if (!members.length) {
                return;
            }

            box.appendChild(el('p', 'contents-group', group + ' (' + members.length + ')'));
            var list = el('ul', 'contents-list');

            members.forEach(function (index) {
                var diff = diffs[index];
                var node = nodes[index];
                var item = el('li', 'contents-row');
                var jump = el('button', 'contents-jump');
                jump.type = 'button';
                jump.title = 'Open ' + diffWords(diff);
                jump.appendChild(el('span', 'contents-name', diff.label ? 'Page content: ' + diff.label : diff.path));
                // The same words as the file's own header below: "new file", "edited", and the
                // lines added and removed.
                jump.appendChild(el('span', 'contents-stats st-muted', operationWord(diff.operation)
                    + (diff.is_binary ? '' : ', +' + diff.lines_added + ' -' + diff.lines_removed)));
                jump.addEventListener('click', function () {
                    node.open = true;
                    scroller.scrollTop += node.getBoundingClientRect().top - scroller.getBoundingClientRect().top - 16;
                    node.querySelector('summary').focus({ preventScroll: true });
                });
                item.appendChild(jump);
                var label = el('label', 'contents-viewed');
                var tick = el('input');
                tick.type = 'checkbox';
                tick.setAttribute('data-index', String(index));
                tick.setAttribute('aria-label', 'Viewed ' + diff.path);
                label.appendChild(tick);
                label.appendChild(el('span', null, 'Viewed'));
                tick.addEventListener('change', function () {
                    item.classList.toggle('viewed', tick.checked);

                    // Viewed folds the file away; unticking leaves it as it is.
                    if (tick.checked) {
                        node.open = false;
                    }

                    refresh();
                });
                item.appendChild(label);
                ticks.push(tick);
                list.appendChild(item);
            });

            box.appendChild(list);
        });

        refresh();

        return box;
    }

