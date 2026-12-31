    /* In this part: History's small helpers: a change's state and page, the summary above the list, marked search words. */
    function changeState(change) {
        if (change.status === 'rejected' && change.replaced_by) {
            return ['Replaced by a new version', 'muted'];
        }

        switch (change.status) {
            // An Undo that is live put the site back; a Redo published the change again.
            case 'applied': return [!change.undo_of || /^Publish again: /.test(changeTitleOf(change)) ? 'Published' : 'Site put back', 'ok'];
            // An Undo that was itself undone: say what reversed it ("Undo: X, Undone" read as a
            // double negative).
            case 'reverted': return [change.undo_of ? 'Reversed by Publish again' : 'Undone', 'muted'];
            case 'rejected': return ['Discarded', 'muted'];
            case 'refused': return ['Not made', 'err'];
            case 'proposed': return ['Draft', 'warn'];
            default: return [change.status, 'muted'];
        }
    }

    // The button on a published row, in plain words: Undo takes the change off the site; on a
    // live Undo it is "Publish again", which puts the change back. [words, icon, label for a
    // screen reader].
    function undoButtonWords(change) {
        var title = changeTitleOf(change);

        if (change.undo_of && /^Undo: /.test(title)) {
            var again = title.replace(/^Undo: /, '');

            return ['Publish again', 'redo', 'Publish ' + again + ' again', true];
        }

        return ['Undo', 'undo', 'Undo ' + title.replace(/^Publish again: /, ''), false];
    }

    // The page a change was made on, as {path, title}: its own, which the list of changes
    // carries (a change made on Rooms in a conversation that began on the home page is a change
    // to Rooms). A list from an older server has none: then the page its conversation began on.
    // history-page-rule: start
    function pageOfChange(change) {
        if (change && typeof change.page === 'string' && change.page !== '') {
            return { path: change.page, title: change.page_title || '' };
        }

        return (change && pages[change.conversation_id]) || null;
    }
    // history-page-rule: end

    // Which filter chip a change is counted under. A reversed Undo is under none but All: it
    // reads "Reversed by Publish again", so counting it as Undone would not add up. An Undo
    // that is live ("Site put back") is under none but All either: it is not a change that is
    // on the site, and the change it undid is the one counted as Undone. So "Published 2"
    // means two changes are live and "Undone 1" that one was taken off. A Publish again is a
    // change that is live. The test for it is the one changeState() words the row by.
    // history-chip-rule: start
    function historyChipOf(change) {
        if (change.undo_of && (change.status === 'reverted'
            || (change.status === 'applied' && !/^Publish again: /.test(changeTitleOf(change))))) {
            return 'reversed';
        }

        return change.status;
    }
    // history-chip-rule: end

    var allChanges = [];
    // The drafts waiting in each conversation, as the last list of changes said, or null until
    // it is read.
    var draftsByChat = null;
    var historyFilter = 'all';
    var HISTORY_PAGE = 30;
    var historyLimit = HISTORY_PAGE;
    var historySearch = document.getElementById('history-search');

    // A Publish or an Undo reloads the page: History comes back with the same search and filter
    // for as long as the tab is open.
    if (historySearch && recall('history-search')) {
        historySearch.value = recall('history-search');
    }

    if (/^[a-z]+$/.test(recall('history-filter') || '') && document.querySelector('[data-history-filter="' + recall('history-filter') + '"]')) {
        historyFilter = recall('history-filter');
        Array.prototype.forEach.call(document.querySelectorAll('[data-history-filter]'), function (chip) {
            chip.setAttribute('aria-pressed', String(chip.getAttribute('data-history-filter') === historyFilter));
        });
    }

    // The row a review or a change was opened from: History puts the focus back on it.
    var historyReturn = null;

    if (document.getElementById('changes')) {
        document.getElementById('changes').addEventListener('click', function (event) {
            var entry = event.target.closest ? event.target.closest('.history-entry') : null;

            if (entry && entry.id) {
                historyReturn = entry.id;
            }
        }, true);
    }

    // Above the list: what happened today, and every waiting change in one copy, to send on.
    function renderHistoryGlance() {
        var glance = document.getElementById('history-glance');

        if (!glance) {
            return;
        }

        glance.textContent = '';
        var isToday = function (stamp) { return !!stamp && dayGroup(stamp) === 'Today'; };
        var live = ['applied', 'reverted', 'revert_conflict'];
        var byId = {};
        var published = 0;
        var rejected = 0;
        var undone = 0;

        allChanges.forEach(function (change) {
            byId[change.id] = change;
        });

        allChanges.forEach(function (change) {
            if (live.indexOf(change.status) === -1 && change.status !== 'rejected') {
                return;
            }

            if (change.status === 'rejected') {
                rejected += !change.replaced_by && isToday(change.decided_at) ? 1 : 0;
            } else if (!isToday(change.decided_at)) {
                return;
            } else if (change.undo_of && !(byId[change.undo_of] && byId[change.undo_of].undo_of)) {
                undone += 1;
            } else {
                // A change, or "Publish again" after an Undo: both put something live.
                published += 1;
            }
        });

        var parts = [];

        if (published) {
            parts.push(published + ' published');
        }

        if (rejected) {
            parts.push(rejected + ' discarded');
        }

        if (undone) {
            parts.push(undone + ' undone');
        }

        var waiting = waitingOrder();
        glance.hidden = !parts.length && !waiting.length;

        if (parts.length) {
            glance.appendChild(el('p', 'history-today detail-only', 'Today: ' + parts.join(', ') + '.'));
        }

        if (waiting.length) {
            var label = waiting.length === 1 ? 'Copy the waiting change' : 'Copy the ' + waiting.length + ' waiting changes';
            var text = 'Drafts waiting:\n' + waiting.map(function (change, index) {
                return (index + 1) + '. ' + changeTitleOf(change) + '\n   ' + changeLink(change.id);
            }).join('\n');
            var copyWaiting = button(label, 'quiet', function () {
                copyText(text).then(function () {
                    copied(copyWaiting, 'List copied');
                }, function () {
                    relabel(copyWaiting, 'Not copied');
                });
                window.setTimeout(function () { relabel(copyWaiting, label); }, 2000);
            }, 'copy');
            if (waiting.length > 1) {
                var together = button('Review all ' + waiting.length + ' together', '', showWaitingTogether, 'check');
                together.id = 'review-together';
                glance.appendChild(together);
            }

            copyWaiting.id = 'copy-waiting';
            copyWaiting.classList.add('detail-only');
            copyWaiting.title = 'Each waiting change with a link that opens it, wherever you are signed in';
            glance.appendChild(copyWaiting);
        }
    }

    // A History title with the searched words marked: text nodes and <mark>, never markup.
    function markedTitle(tag, className, text, words) {
        var node = el(tag, className);
        var lower = String(text).toLowerCase();
        var from = 0;
        var at = words ? lower.indexOf(words) : -1;

        while (at !== -1) {
            node.appendChild(document.createTextNode(text.slice(from, at)));
            node.appendChild(el('mark', 'search-hit', text.slice(at, at + words.length)));
            from = at + words.length;
            at = lower.indexOf(words, from);
        }

        node.appendChild(document.createTextNode(text.slice(from)));

        return node;
    }

    /*
     * Restore points, at the top of History: a named moment to go back to. Nothing is copied;
     * going back undoes what was published after it (newest first), as "Undo back to here"
     * does, and asks the same way: a dry run first, then a plain sentence to agree to.
     */
    var restorePoints = [];
    var pointsMax = 20;
    var pointsShowAll = false;
    var pointsBox = null;
    var pointsMode = 'line';

    function pointsHost() {
        if (!pointsBox) {
            var anchor = document.getElementById('history-glance');

            if (!anchor || !anchor.parentNode) {
                return null;
            }

            pointsBox = el('div', 'restore-points');
            pointsBox.id = 'restore-points';
            // Under the list: History opens on the changes themselves, and restore points
            // (used now and then) follow them.
            anchor.parentNode.appendChild(pointsBox);
        }

        return pointsBox;
    }

    function loadPoints() {
        return api('/api/points').then(function (data) {
            restorePoints = data.points || [];
            pointsMax = data.max || 20;
            renderPoints();
        }).catch(function () {});
    }

