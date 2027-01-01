    /* In this part: History: the list of changes, its filters and its search. */
    // Changes also arrive from outside this drawer: an AI app connected over MCP, `wgl propose`
    // on the server, or another tab. While the drawer is on screen and in use, the list is
    // checked every 30 seconds and when the drawer comes back into view, and it is redrawn only
    // when a change came, went or changed state. A drawer left alone for 20 minutes stops
    // asking, so a forgotten tab does not keep the session alive.
    var changesWatched = false;
    var changesChecking = false;
    var lastInput = Date.now();

    function changesSignature(list) {
        return list.map(function (change) { return change.id + ':' + change.status; }).join(',');
    }

    function checkForNewChanges() {
        if (changesChecking || document.visibilityState !== 'visible' || Date.now() - lastInput > 20 * 60 * 1000) {
            return;
        }

        changesChecking = true;
        api('/api/changes').then(function (data) {
            if (changesSignature(data.changes || []) !== changesSignature(allChanges)) {
                applyChanges(data);
            }
        }).catch(function () {}).then(function () {
            changesChecking = false;
        });
    }

    function watchChanges() {
        if (changesWatched) {
            return;
        }

        changesWatched = true;
        ['pointerdown', 'keydown', 'wheel'].forEach(function (type) {
            document.addEventListener(type, function () { lastInput = Date.now(); }, { passive: true, capture: true });
        });
        window.setInterval(checkForNewChanges, 30000);
        document.addEventListener('visibilitychange', checkForNewChanges);
        window.addEventListener('focus', function () {
            lastInput = Date.now();
            checkForNewChanges();
        });
    }

    // Such a link pasted into a tab that already shows this interface changes only the #part:
    // no reload, so it is followed here.
    window.addEventListener('hashchange', function () {
        var linked = /^#change=(\d+)$/.exec(window.location.hash || '');

        if (linked) {
            loadChanges().then(function () {
                openLinkedChange(Number(linked[1]));
            });
        }
    });

    // A link that opens one change: this interface's own address with #change=<id>.
    function changeLink(changeId) {
        return window.location.origin + (base || '') + '/#change=' + Number(changeId);
    }

    // Opened from such a link: a waiting change opens its review; a decided one is found in
    // History. The address loses the #change part, so a reload does not open it again.
    function openLinkedChange(changeId) {
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
        }

        var change = allChanges.filter(function (each) { return Number(each.id) === changeId; })[0];

        if (!change) {
            fromFirst('card');
            showView(null);
            addNotice('That change is not here', 'Change #' + changeId + ' is not in your History. Each person sees the changes they asked for.', 'warn');
            showBack();

            return;
        }

        if (change.status === 'proposed') {
            fromFirst(Number(change.id));
            openWaitingChange(change);

            return;
        }

        historySearch.hidden = false;
        historySearch.value = '#' + changeId;
        setHistoryFilter('all');
        setRail(true);
        selectTab('history');
    }

    // A change as a download: the diff waiting for review, or the commit that published it.
    function patchLink(changeId, label, className) {
        var link = el('a', className || 'btn-secondary');
        link.href = base + '/api/changes/' + changeId + '/patch';
        link.setAttribute('download', 'webgentic-change-' + changeId + '.patch');
        link.appendChild(icon('download'));
        link.appendChild(el('span', null, label || 'Patch'));
        link.title = 'Download this change as a patch file';

        return link;
    }

    // A change's receipt: what was asked, the files with their fingerprints, the checks, who
    // decided and when. Markdown, for the site's records or a client.
    function receiptLink(changeId, label, className) {
        var link = el('a', className || 'btn-secondary');
        link.href = base + '/api/changes/' + changeId + '/receipt';
        link.setAttribute('download', 'webgentic-change-' + changeId + '-receipt.md');
        link.appendChild(icon('download'));
        link.appendChild(el('span', null, label || 'Receipt'));
        link.title = 'Download a receipt for this change: what was asked, each file, the checks, who approved it and when';

        return link;
    }

    // "1 file and the page content changed", from paths where page content is "wordpress:page/12/content"
    // (or "page:<name>" from the Undo check).
    function changedWords(paths) {
        var list = paths || [];
        var pages = list.filter(function (path) { return /^[a-z0-9]+:[a-z_]+\/\d+\/(content|title|status|search_title|search_description|category|picture)$|^page:/.test(String(path)); }).length;
        var files = list.length - pages;

        return (files ? files + (files === 1 ? ' file' : ' files') : '') + (files && pages ? ' and ' : '')
            + (pages ? (pages === 1 ? 'the page content' : pages + ' pieces of page content') : '') + ' changed';
    }

    // What a Publish did: new pages and posts are named as that, the rest as what changed.
    function publishedWords(result) {
        var made = result.made_paths || [];
        var rest = (result.files || []).filter(function (path) { return made.indexOf(path) < 0; });
        var changed = changedWords(rest).replace(/^t/, 'T');

        return result.made_said ? result.made_said.replace(/\.$/, '') + (rest.length ? '. ' + changed : '') : changed;
    }

    // What Undo would do to each file, in words, before anyone presses it.
    var UNDO_WORDS = {
        ready: 'can be put back',
        unsaved: 'was changed on the server outside Webgentic (over FTP or SSH, for example), and Undo would overwrite that edit',
        changed: 'was changed again after this change, so Undo would overwrite that',
        used: 'has something in it that a later change uses',
        refused: 'can no longer be written by Webgentic'
    };

    // inNotice: the words under "Undo stopped", which already say that Undo stopped.
    function undoWords(check, inNotice) {
        var blocked = (check.files || []).filter(function (file) { return file.state !== 'ready'; });

        if (check.can_undo) {
            return 'Undo is ready: it puts back ' + changedWords((check.files || []).map(function (file) {
                return file.label ? 'page:' + file.label : file.path;
            })).replace(/ changed$/, '') + '.' + ((check.files || []).some(function (file) { return file.beside; })
                ? ' Later changes there\u00a0stay.' : '');
        }

        if (!blocked.length) {
            return check.reason || 'This change cannot be undone.';
        }

        return (inNotice ? 'Why: ' : 'Undo would stop: ') + blocked.map(function (file) {
            if (file.why) {
                return file.why;
            }

            return (file.label ? 'the page content ' + file.label : file.path.split('/').pop()) + ' '
                + (file.label && file.state === 'changed' ? 'was changed on the website after this change, so Undo would overwrite that'
                    : (UNDO_WORDS[file.state] || 'is not as this change left it'));
        }).join('; ') + '.';
    }

    // "Waiting 3 days", for a change that has waited a day or more; '' before that.
    function waitedWords(change) {
        var days = Math.floor((Date.now() / 1000 - Number(change.created_at || 0)) / 86400);

        return days >= 1 ? 'Waiting ' + days + (days === 1 ? ' day' : ' days') : '';
    }

    // The path of the page the drawer is open on, as the conversation list stores it.
    function herePath() {
        try {
            return pageContext && pageContext.url ? new URL(pageContext.url).pathname : '';
        } catch (e) {
            return '';
        }
    }

    function changeTitleOf(change) {
        if (!change.title && change.undo_of) {
            // An Undo made before Undos had their own name.
            var undone = allChanges.filter(function (other) { return Number(other.id) === Number(change.undo_of); })[0];

            return 'Undo: ' + (undone ? changeTitleOf(undone) : 'change ' + change.undo_of);
        }

        // "Redo: X" is what older versions named an undone Undo: shown as the button says it.
        return String(change.title || '').replace(/^Redo: /, 'Publish again: ')
            || firstSentence(titles[change.conversation_id] || change.summary, 80) || ('Change ' + change.id);
    }

    // History, filtered by state and by the words in the search box.
    // Words in the History search that name a time: [from, to) in seconds, or null. Days are the
    // browser's own, as the day headings are.
    function historyDateRange(words) {
        var midnight = new Date();
        midnight.setHours(0, 0, 0, 0);
        var today = midnight.getTime() / 1000;
        var ranges = {
            today: [today, Infinity],
            yesterday: [today - 86400, today],
            'this week': [today - 6 * 86400, Infinity],
            'last 7 days': [today - 6 * 86400, Infinity]
        };

        return Object.prototype.hasOwnProperty.call(ranges, words) ? ranges[words] : null;
    }

    // Changes made since the person last looked at History are marked "New". The time of the
    // visit before this one is kept while History stays open, so the marks do not vanish on the
    // first redraw; it moves on when History is opened again.
    var historySeenBefore = null;

    function noteHistoryVisit() {
        if (historySeenBefore === null) {
            historySeenBefore = Number(pref('history-seen') || 0);
            setPref('history-seen', String(Math.floor(Date.now() / 1000)));
        }
    }

    function renderChanges() {
        var list = document.getElementById('changes');
        var words = historySearch ? historySearch.value.trim().toLowerCase() : '';
        list.textContent = '';
        // Not one the drawer typed itself to open a change: History would stay on that one.
        remember('history-search', historySearch && historySearch.value && !/^#\d+$/.test(historySearch.value) ? historySearch.value : null);
        remember('history-filter', historyFilter !== 'all' ? historyFilter : null);
        renderHistoryGlance();

        var here = herePath();
        var onThisPage = function (change) {
            var made = pageOfChange(change);

            return !!here && !!made && made.path === here;
        };
        // "today", "yesterday" and "this week" find changes by when they were made or decided,
        // as the day headings say.
        var since = historyDateRange(words);
        var matchesWords = function (change) {
            if (!words) {
                return true;
            }

            if (since) {
                var at = Number(change.decided_at || change.created_at || 0);

                return at >= since[0] && at < since[1];
            }

            var page = pageOfChange(change);

            // "#12" is change 12, as the Detailed row and the receipt number it.
            if (/^#\d+$/.test(words)) {
                return words === '#' + change.id;
            }

            // The note ("agreed with Sam") and the request that led to it are searched too.
            return (changeTitleOf(change) + ' ' + (change.summary || '') + ' ' + (change.files || []).join(' ')
                + ' ' + (change.note || '') + ' ' + (change.request || '')
                + (page ? ' ' + page.path + ' ' + page.title : '') + ' #' + change.id + ' ' + (change.commit_hash || ''))
                .toLowerCase().indexOf(words) !== -1;
        };
        // The searched words, marked in each title (not for a date, a number or a commit).
        var hitWords = words && !since && !/^#\d+$/.test(words) ? words : '';
        var shown = allChanges.filter(function (change) {
            if (historyFilter === 'here') {
                if (!onThisPage(change)) {
                    return false;
                }
            } else if (historyFilter !== 'all' && historyChipOf(change) !== historyFilter) {
                return false;
            }

            // A version replaced by a newer one is listed under Rejected, not in All: the newer
            // version is the one to look at.
            if (historyFilter === 'all' && change.status === 'rejected' && change.replaced_by && !words) {
                return false;
            }

            return matchesWords(change);
        });

        var noneLine = document.getElementById('changes-none');
        noneLine.hidden = shown.length > 0 || allChanges.length === 0;

        // Nothing matches: one press clears the search and the filter, rather than deleting the
        // words and then pressing All.
        if (!noneLine.hidden) {
            noneLine.textContent = '';
            noneLine.appendChild(document.createTextNode(words ? 'No changes match “' + historySearch.value.trim() + '”. ' : 'No changes here. '));
            var clearAll = button(words && historyFilter !== 'all' ? 'Clear the search and show all' : words ? 'Clear the search' : 'Show all changes', 'link-btn', function () {
                historySearch.value = '';
                setHistoryFilter('all');
                (historySearch.hidden ? document.querySelector('[data-history-filter="all"]') : historySearch).focus();
            });
            clearAll.className = 'link-btn clear-search';
            noneLine.appendChild(clearAll);
        }

        // Detailed view: once a filter or a search narrows the list, the CSV holds just those.
        if (changeLogLink) {
            var narrowed = shown.length > 0 && shown.length < allChanges.length && (!!words || historyFilter !== 'all');
            var idsQuery = narrowed ? 'ids=' + shown.map(function (change) { return change.id; }).join(',') : '';
            changeLogLink.href = base + '/api/change-log' + (idsQuery ? '?' + idsQuery : '');
            setText(changeLogLink, narrowed ? 'Download these ' + shown.length + (shown.length === 1 ? ' change' : ' changes') + ' (CSV)'
                : 'Download every change (CSV)');

            if (changeLogJson) {
                changeLogJson.href = base + '/api/change-log?format=json' + (idsQuery ? '&' + idsQuery : '');
                changeLogJson.setAttribute('aria-label', narrowed ? 'Download these ' + shown.length + ' changes as JSON' : 'Download every change as JSON');
            }
        }

        // Only the states that have changes are offered, each with its count; the search box
        // comes once there are enough changes to search. During a search the counts are of
        // what the search found, so "Waiting 2" means two of these.
        var counts = {};

        allChanges.filter(matchesWords).forEach(function (change) {
            counts[historyChipOf(change)] = (counts[historyChipOf(change)] || 0) + 1;

            if (onThisPage(change)) {
                counts.here = (counts.here || 0) + 1;
            }
        });

        Array.prototype.forEach.call(document.querySelectorAll('[data-history-filter]'), function (chip) {
            var state = chip.getAttribute('data-history-filter');

            if (!chip.getAttribute('data-label')) {
                chip.setAttribute('data-label', chip.textContent);
            }

            var count = counts[state] || 0;
            chip.hidden = state !== 'all' && count === 0 && state !== historyFilter;
            setText(chip, chip.getAttribute('data-label') + (state === 'all' ? '' : ' ' + count));
        });

        // With every change in one state there is nothing to choose between: no chips.
        var chipRow = document.querySelector('#view-history .filter-row') || document.querySelector('.filter-row');

        if (chipRow) {
            var states = Object.keys(counts).filter(function (key) { return key !== 'here' && key !== 'reversed'; });
            chipRow.hidden = historyFilter === 'all' && states.length <= 1 && (!counts.here || counts.here === allChanges.length);
        }

        var dayShown = null;
        // Which rows are on screen: an undone change offers "Publish again" only when its Undo's
        // row (which has the same button) is not listed, so one action has one button.
        var shownIds = {};

        shown.forEach(function (change) {
            shownIds[change.id] = true;
        });

        if (historySearch) {
            historySearch.hidden = allChanges.length < 6 && historySearch.value === '';
        }

        // A long History comes 30 rows at a time: the newest are what a person looks for, and
        // the search finds the rest.
        var more = shown.length - historyLimit;

        shown.slice(0, historyLimit).forEach(function (change) {
            // A heading for each day, as in the conversation list; under Today and Yesterday a
            // row needs only its time.
            var stampAt = change.decided_at || change.created_at;
            var day = dayGroup(stampAt);

            if (day !== dayShown) {
                dayShown = day;
                var dayRow = el('li', 'history-day');
                dayRow.appendChild(el('h3', 'group-label', day));
                list.appendChild(dayRow);
            }

            var item = el('li', 'history-entry');
            item.id = 'change-entry-' + change.id;
            var state = changeState(change);
            // Page content is listed beside the files: count it apart. (Not named "pages": that is
            // the map of where each conversation was asked, read below.)
            var contentPages = Math.min(Number(change.content_count || 0), Number(change.file_count || 0));
            var files = Number(change.file_count || 0) - contentPages;
            var head = el('div', 'history-head');
            head.appendChild(markedTitle('span', 'history-title', changeTitleOf(change), hitWords));
            head.appendChild(el('span', 'history-state st-' + state[1], state[0]));
            item.appendChild(head);
            var meta = el('span', 'history-meta');

            // Made since the last visit to History (by the AI, a text fix or someone's edit).
            if (historySeenBefore && Number(change.created_at || 0) > historySeenBefore) {
                item.classList.add('is-new');
                // Bold in the text colour: blue here would read as a link.
                meta.appendChild(el('span', 'history-new', 'New'));
                meta.appendChild(document.createTextNode(', '));
            }

            meta.appendChild(timeNode(stampAt, day === 'Today' || day === 'Yesterday' ? shortTime(stampAt) : when(stampAt)));
            // Simple view: when, and on which page. How many files and how it was made are for Detailed.
            meta.appendChild(el('span', 'detail-only', (files || contentPages ? ', ' + changedWords(new Array(files).fill('f').concat(new Array(contentPages).fill('page:p'))).replace(/ changed$/, '') : '')));
            // Detailed: the change's number and its commit, for a log or a ticket.
            meta.appendChild(el('span', 'detail-only history-ref', ', #' + change.id
                + (change.commit_hash ? ', ' + String(change.commit_hash).slice(0, 8) : '')));
            item.appendChild(meta);

            // A text fix or an edit on the page used no Claude request: say which, and so.
            if (change.by_hand === 'text_fix' || change.by_hand === 'page_edit') {
                meta.appendChild(el('span', 'by-hand detail-only', change.by_hand === 'text_fix' ? ', a text fix, no AI used' : ', by hand, no AI used'));
            }

            // A change made from the demo's recordings says so in both views, closed and opened, in
            // the words its reply and its draft card use.
            if (change.recorded === 1) {
                item.appendChild(el('span', 'history-meta recorded-answer', RECORDED_ANSWER));
            }

            // Detailed: the files by name (pressing one finds every change to it), for a
            // developer looking for when a file changed. Page content is named above already.
            var fileNames = (change.files || []).filter(function (path) { return !/^[a-z0-9]+:/i.test(path); });

            if (fileNames.length) {
                var fileLine = el('span', 'history-meta history-files detail-only');

                fileNames.slice(0, 3).forEach(function (path, index) {
                    if (index) {
                        fileLine.appendChild(document.createTextNode(', '));
                    }

                    var name = el('button', 'link-btn history-file', path.split('/').pop());
                    name.type = 'button';
                    name.title = path;
                    name.setAttribute('aria-label', 'Show every change to ' + path);
                    name.addEventListener('click', function () {
                        historySearch.hidden = false;
                        historySearch.value = path.split('/').pop();
                        renderChanges();
                        historySearch.focus();
                    });
                    fileLine.appendChild(name);
                });

                if (fileNames.length > 3) {
                    fileLine.appendChild(document.createTextNode(' and ' + (fileNames.length - 3) + ' more'));
                }

                item.appendChild(fileLine);
            }

            // A timer on the change, a trial, a timer that failed, and who it was handed to.
            timerLines(change).forEach(function (line) { item.appendChild(line); });

            // How long a change has waited, once it is a day or more.
            if (change.status === 'proposed' && waitedWords(change)) {
                item.appendChild(el('span', 'history-meta st-warn waited', waitedWords(change)));
            }

            // The page it was asked on: its title in Simple view, its address in Detailed.
            var page = pageOfChange(change);

            if (page) {
                var asked = el('span', 'history-page', ', on ' + (viewLevel() === 'detailed' || !page.title ? page.path : page.title));
                asked.title = 'Asked on ' + page.path;
                meta.appendChild(asked);
            }

            // On the site, and not already on that page: one press goes there, drawer open. It
            // goes last in the entry's buttons.
            var openPageButton = null;

            if (page && beside() && page.path !== herePath()) {
                var go = button('Open that page', 'quiet', function () {
                    opening(go);
                    toPage('open-page', { path: page.path });
                });
                go.className = 'history-note-btn open-page';
                go.setAttribute('aria-label', 'Open the page ' + (page.title || page.path) + ' on your site');
                openPageButton = go;
            }

            if (change.status === 'refused' && change.refused_reason) {
                item.appendChild(el('span', 'history-meta', change.refused_reason));
            }

            // A note kept on the change, for the record.
            var noteLine = null;

            if (change.note) {
                noteLine = el('p', 'history-note');
                noteLine.appendChild(el('span', 'history-note-label', 'Note: '));
                noteLine.appendChild(document.createTextNode(String(change.note)));
                item.appendChild(noteLine);
            }

            // The row's own actions stay in sight (Review; What changed and Undo; "Edit and ask
            // again" for a rejected change); the rest wait behind "More", one press away.
            var actions = el('div', 'card-actions');
            var rowExtras = el('div', 'row-options history-more');
            rowExtras.id = 'history-more-' + change.id;
            rowExtras.hidden = true;
            rowExtras.setAttribute('role', 'group');
            rowExtras.setAttribute('aria-label', 'More for ' + changeTitleOf(change));
            var rowMain = null;
            var undoInside = null;
            var summary = null;
            var stopped = change.status === 'rejected' || change.status === 'refused';

            // A waiting change has one action, Review: the review shows what changed.
            if (change.summary && change.status !== 'proposed') {
                // What the agent said it did, folded away until asked for. A name in
                // backticks shows as code, as in the conversation.
                summary = el('div', 'history-summary');
                paragraphs(summary, change.by_hand ? String(change.summary).replace(/\s*Made without (AI|Claude)\.\s*$/, '') : change.summary);
                summary.id = 'change-summary-' + change.id;
                summary.hidden = true;
                var undoLine = null;
                var summaryWords = stopped ? 'What was proposed' : 'What changed';
                var whatChanged = button(summaryWords, '', function () {
                    summary.hidden = !summary.hidden;
                    whatChanged.setAttribute('aria-expanded', String(!summary.hidden));
                    relabel(whatChanged, summary.hidden ? summaryWords : 'Hide ' + summaryWords.toLowerCase());

                    // A published change also says, before anyone presses Undo, what Undo
                    // would do to each file.
                    if (!summary.hidden && change.status === 'applied' && !undoLine) {
                        undoLine = el('p', 'undo-line st-muted', 'Checking what Undo would do…');
                        undoLine.setAttribute('role', 'status');
                        summary.appendChild(undoLine);
                        api('/api/changes/' + change.id + '/undo-check').then(function (check) {
                            undoLine.className = 'undo-line ' + (check.can_undo ? 'st-ok' : 'st-warn');
                            setText(undoLine, undoWords(check));
                        }).catch(function (error) {
                            setText(undoLine, 'Could not check Undo: ' + error.message);
                        });
                    }
                });
                // Not shown: pressing the row does it.
                rowMain = whatChanged;
            }

            // With nothing recorded there is nothing to put back: no button (the server says so).
            if (change.status === 'applied' && !change.nothing_kept) {
                // Undoing an Undo puts the change back: "Publish again".
                var undoing = undoButtonWords(change);
                var undoButton = button(undoing[0], '', function (event) {
                    var control = event.currentTarget;
                    control.disabled = true;
                    // Back to the chat first: the result (or why the undo stopped) is
                    // said there, and would otherwise land out of sight behind this list.
                    setRail(false);
                    revert(change.id, changeTitleOf(change), control, undoing[3]);
                }, undoing[1]);
                undoButton.setAttribute('aria-label', undoing[2]);
                actions.appendChild(undoButton);

                // The other way back is inside Undo, on the newest change too: Undo can be refused
                // (the file changed since), and Restore makes a draft to look at first.
                if (files && change.commit_hash && !change.undo_of) {
                    undoInside = undoWays(change);
                    actions.appendChild(undoInside.button);
                }

                // On trial, or set to undo later: one press keeps it.
                if (change.undo_at) {
                    var keep = button('Keep it', 'primary', function (event) {
                        event.currentTarget.disabled = true;
                        api('/api/changes/' + change.id + '/schedule', { method: 'POST', body: { what: 'undo', at: null } })
                            .then(function () { loadChanges(); })
                            .catch(function (error) { addNotice('Not kept', error.message, 'warn'); });
                    }, 'check');
                    keep.setAttribute('aria-label', 'Keep ' + changeTitleOf(change) + ' live');
                    actions.insertBefore(keep, actions.firstChild);
                }

                if (!undoing[3]) {
                    rowExtras.appendChild(undoLaterButton(change, item));
                    rowExtras.appendChild(undoSinceButton(change, item));
                }
            }

            // An undone change can go back on the site from its own row: "Publish again" undoes
            // the Undo, as the Undo's row does. Shown when that row is not in the list (the
            // Undone chip, a search), so the person need not look for it.
            if (change.status === 'reverted' && !change.undo_of) {
                var undoRow = allChanges.filter(function (other) {
                    return Number(other.undo_of) === Number(change.id) && other.status === 'applied';
                })[0];

                if (undoRow && !undoRow.nothing_kept && !shownIds[undoRow.id]) {
                    var againWords = undoButtonWords(undoRow);
                    var publishAgain = button('Publish again', '', function (event) {
                        var control = event.currentTarget;
                        control.disabled = true;
                        setRail(false);
                        revert(undoRow.id, changeTitleOf(undoRow), control, true);
                    }, 'redo');
                    publishAgain.setAttribute('aria-label', againWords[2]);
                    publishAgain.classList.add('publish-again');
                    actions.appendChild(publishAgain);
                }
            }

            if (change.status === 'proposed') {
                rowMain = button('Review', 'primary', function () {
                    setRail(false);
                    openWaitingChange(change);
                });
                actions.appendChild(rowMain);
            }

            // The request that led to it, back in the message box of a new conversation. For a
            // rejected change that is the next step, so it is in sight; otherwise under More.
            if (change.request) {
                var again = button('Edit and ask again', stopped ? '' : 'quiet', function () {
                    newConversation();
                    prompt.value = String(change.request);
                    fitPrompt();
                    saveDraft();
                    prompt.focus();
                    composerNote('This is the request from “' + changeTitleOf(change) + '”. Change it if you like, then press Enter.');
                }, 'refresh');
                again.title = 'Put this request in the message box, to change it and ask again';
                (stopped ? actions : rowExtras).appendChild(again);
            }

            if (openPageButton) {
                openPageButton.className = 'quiet-btn open-page';
                openPageButton.insertBefore(icon('external'), openPageButton.firstChild);
                rowExtras.appendChild(openPageButton);
            }

            // A better name for it, kept for everyone who sees it (History, the review, the receipt).
            var renameButton = button('Rename', 'quiet', function () {
                if (item.querySelector('.rename-form')) {
                    item.querySelector('.rename-form input').focus();

                    return;
                }

                var oldTitle = item.querySelector('.history-title');
                item.insertBefore(renameChangeForm(change, renameButton, oldTitle), item.querySelector('.history-meta'));
            }, 'pencil');
            renameButton.classList.add('history-rename');
            renameButton.setAttribute('aria-label', 'Rename ' + changeTitleOf(change));
            rowExtras.appendChild(renameButton);

            var noteButton = button(change.note ? 'Edit note' : 'Add a note', 'quiet', function () {
                if (item.querySelector('.note-form')) {
                    item.querySelector('.note-form textarea').focus();

                    return;
                }

                item.insertBefore(noteForm(change, noteButton), summary);
            }, 'note');
            noteButton.classList.add('history-add-note');
            noteButton.title = 'A note on this change for your records, for example who agreed it. It goes in the receipt and the change log.';
            rowExtras.appendChild(noteButton);

            // A link to this change, for a ticket or a bookmark (changes are each person's own): it opens the
            // review of a waiting change, or finds a decided one in History.
            var linkButton = button('Copy a link', 'quiet', function () {
                copyText(changeLink(change.id)).then(function () {
                    copied(linkButton, 'Link copied');
                }, function () {
                    relabel(linkButton, 'Not copied');
                });
            }, 'link');
            linkButton.classList.add('copy-link');
            linkButton.title = 'A link that opens this change in any browser where you are signed in, for a ticket or a bookmark';
            linkButton.setAttribute('aria-label', 'Copy a link to ' + changeTitleOf(change));
            rowExtras.appendChild(linkButton);

            // The request kept in Saved, to send again later (a seasonal notice, a price list).
            if (change.request && !change.undo_of) {
                var keepButton = button('Save the request', 'quiet', function () {
                    keepButton.disabled = true;
                    api('/api/saved', { method: 'POST', body: { body: String(change.request).slice(0, 4000) } }).then(function (data) {
                        renderSaved(data);
                        relabel(keepButton, 'Kept under Saved');
                    }).catch(function (error) {
                        keepButton.disabled = false;
                        relabel(keepButton, error.message);
                    });
                }, 'bookmark');
                keepButton.classList.add('save-request');
                keepButton.title = 'Keep this request under Saved, beside the message box, to send it again later';
                rowExtras.appendChild(keepButton);
            }

            if (files && !change.undo_of && (change.status === 'proposed' || change.status === 'applied' || change.status === 'reverted')) {
                var patch = patchLink(change.id, 'Download patch', 'quiet-btn');
                patch.classList.add('detail-only');
                rowExtras.appendChild(patch);
                var receipt = receiptLink(change.id, 'Download receipt', 'quiet-btn');
                receipt.classList.add('detail-only');
                rowExtras.appendChild(receipt);
                // The same receipt, to paste into a ticket or an email.
                var copyReceipt = button('Copy receipt', 'quiet', function () {
                    fetch(base + '/api/changes/' + change.id + '/receipt', { credentials: 'same-origin' }).then(function (response) {
                        if (!response.ok) {
                            throw new Error('not ' + response.status);
                        }

                        return response.text();
                    }).then(copyText).then(function () {
                        copied(copyReceipt, 'Receipt copied');
                    }, function () {
                        relabel(copyReceipt, 'Not copied');
                    });
                }, 'copy');
                copyReceipt.classList.add('detail-only', 'copy-receipt');
                rowExtras.appendChild(copyReceipt);
            }

            // For a developer: the git command that shows what this change published.
            if (change.commit_hash && (change.status === 'applied' || change.status === 'reverted')) {
                var gitButton = button('Copy git command', 'quiet', function () {
                    copyText('git show ' + change.commit_hash).then(function () {
                        copied(gitButton, 'Copied: git show ' + String(change.commit_hash).slice(0, 8));
                    }, function () {
                        relabel(gitButton, 'git show ' + change.commit_hash);
                    });
                }, 'copy');
                gitButton.title = 'Copy “git show ' + change.commit_hash + '” to run in the website folder';
                gitButton.classList.add('detail-only');
                rowExtras.appendChild(gitButton);
            }

            // Inside Undo where the row has one (undoWays); here where it has none: an undone change,
            // or one whose Undo has nothing kept to put back. Not on an Undo or a Redo: it would only
            // do what its own button does.
            if (files && change.commit_hash && !change.undo_of && !undoInside && (change.status === 'applied' || change.status === 'reverted')) {
                var restoreButton = button('Restore to before this', 'quiet', function () {
                    restoreTo(change, restoreButton);
                }, 'restore');
                restoreButton.title = 'Makes a new change, for review, that puts these files back as they were before this one, so later changes to them go too. Undo takes away only this change.';
                restoreButton.classList.add('detail-only');
                restoreButton.setAttribute('aria-describedby', 'restore-says-' + change.id);
                rowExtras.appendChild(restoreButton);
                // Said in words beside it, as a touch screen has no hover: how it differs from Undo.
                var restoreSays = el('p', 'field-note detail-only restore-says', 'Also takes back later changes to the same parts of the site. You review it before it goes live. Undo takes back only this change.');
                restoreSays.id = 'restore-says-' + change.id;
                rowExtras.appendChild(restoreSays);
            }

            // A waiting change can be thrown away from here, without opening it: the site has
            // not changed, so nothing needs undoing.
            if (change.status === 'proposed') {
                var dropButton = button('Discard', 'quiet', function () {
                    dropButton.disabled = true;
                    api('/api/changes/' + change.id + '/reject', { method: 'POST', body: {} }).then(function () {
                        if (reviewChangeId === change.id) {
                            resetReview();
                        }

                        if (previewing === change.id) {
                            toPage('preview-end');
                            previewing = 0;
                            remember('preview-plan', null);
                        }

                        loadChanges();
                    }).catch(function (error) {
                        dropButton.disabled = false;
                        rowExtras.appendChild(el('p', 'field-note st-err', error.message));
                    });
                }, 'close');
                dropButton.classList.add('history-reject');
                dropButton.setAttribute('aria-label', 'Discard ' + changeTitleOf(change) + '. Your site stays as it is.');
                dropButton.title = 'Throw this draft away. Your site stays as it is.';
                rowExtras.appendChild(dropButton);
            }

            var moreButton = button('More', 'quiet', function () {
                // One row's More open at a time: opening another closes this one.
                if (rowExtras.hidden) {
                    Array.prototype.forEach.call(document.querySelectorAll('#changes .history-more:not([hidden])'), function (other) {
                        other.hidden = true;
                        var otherButton = document.querySelector('[aria-controls="' + other.id + '"]');

                        if (otherButton) {
                            otherButton.setAttribute('aria-expanded', 'false');
                        }
                    });
                }

                rowExtras.hidden = !rowExtras.hidden;
                moreButton.setAttribute('aria-expanded', String(!rowExtras.hidden));

                if (!rowExtras.hidden) {
                    var first = Array.prototype.filter.call(rowExtras.querySelectorAll('button, a'), function (node) {
                        return node.checkVisibility();
                    })[0];

                    if (first) {
                        first.focus();
                    }
                }
            }, 'more');
            moreButton.classList.add('history-more-btn');
            moreButton.setAttribute('aria-expanded', 'false');
            moreButton.setAttribute('aria-controls', rowExtras.id);
            moreButton.setAttribute('aria-label', 'More for ' + changeTitleOf(change));
            actions.appendChild(moreButton);
            rowExtras.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && !event.target.closest('.note-form')) {
                    event.preventDefault();
                    event.stopPropagation();
                    rowExtras.hidden = true;
                    moreButton.setAttribute('aria-expanded', 'false');
                    moreButton.focus();
                }
            });

            // The title does what the row is for: it opens a waiting change, and shows what a
            // decided one changed. A bigger target than the button beside it.
            if (rowMain) {
                var titleButton = markedTitle('button', 'history-title title-btn', changeTitleOf(change), hitWords);
                titleButton.type = 'button';
                titleButton.title = change.status === 'proposed' ? 'Review this change' : 'Show what changed';
                titleButton.addEventListener('click', function () {
                    rowMain.click();

                    if (summary) {
                        titleButton.setAttribute('aria-expanded', String(!summary.hidden));
                        item.classList.toggle('is-open', !summary.hidden);
                    }
                });

                if (summary) {
                    titleButton.setAttribute('aria-expanded', 'false');
                    titleButton.setAttribute('aria-controls', summary.id);
                    titleButton.insertBefore(icon('chev', 'chev'), titleButton.firstChild);
                }

                head.replaceChild(titleButton, head.firstChild);
                // Anywhere on the row that is not a button of its own, and not words being copied.
                item.classList.add('row-opens');
                item.addEventListener('click', function (event) {
                    if (!event.target.closest('button, a, input, textarea, label, form, .history-summary, .row-options')
                        && !String(window.getSelection() || '')) {
                        titleButton.click();
                    }
                });
            }

            if (summary) {
                item.appendChild(summary);
            }

            item.appendChild(actions);

            if (undoInside) {
                item.appendChild(undoInside.box);
            }

            item.appendChild(rowExtras);

            list.appendChild(item);
        });

        if (more > 0) {
            var moreRow = el('li', 'history-show-more');
            var showMore = button('Show ' + Math.min(more, HISTORY_PAGE) + ' more (' + more + ' not shown)', '', function () {
                var firstNew = historyLimit;
                historyLimit += HISTORY_PAGE;
                renderChanges();
                // Focus the first row that was not there before, so the keyboard carries on.
                var rows = document.querySelectorAll('#changes .history-entry .title-btn');

                if (rows[firstNew]) {
                    rows[firstNew].focus();
                }
            });
            moreRow.appendChild(showMore);
            list.appendChild(moreRow);
        }
    }

