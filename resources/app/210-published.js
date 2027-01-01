    /* In this part: After a publish: what was published, and undoing several together. */
    // wgl:undo-together:start
    /*
     * "Undo all 3" beside "See them in History", under what was published together. The server is
     * asked first: it answers with the same numbers only when its own plan is these changes and no
     * other. The yes sends them again and the server plans again, so what was published in between
     * is never undone unseen. Without that answer nothing is drawn: each has its Undo in History.
     */
    function offerUndoTogether(ids, row) {
        var road = '/api/changes/' + Number(ids[0]) + '/undo-since';
        var all = 'Undo all ' + ids.length;

        function same(list) {
            return Array.isArray(list) && list.length === ids.length && ids.every(function (id) { return list.indexOf(id) !== -1; });
        }

        function titles(list) {
            return list.map(function (id) {
                var one = allChanges.filter(function (other) { return Number(other.id) === id; })[0];

                return one ? changeTitleOf(one) : 'Change #' + id;
            });
        }

        if (ids.length < 2 || row.querySelector('.undo-together-go')) {
            return Promise.resolve();
        }

        return api(road, { method: 'POST', body: { dry_run: true, together: ids } }).then(function (plan) {
            // Asked twice before the first answer: one button.
            if (!same(plan.together) || !same(plan.planned) || plan.stopped_at || row.querySelector('.undo-together-go')) {
                return;
            }

            var opener = button(all, '', function () {
                // One button of this name at a time: the question takes its place.
                opener.hidden = true;
                var box = el('div', 'undo-since undo-together');
                box.setAttribute('role', 'group');
                box.setAttribute('aria-label', all);
                var note = el('p', 'field-note', 'This undoes ' + ids.length + ' changes, newest first:');
                note.setAttribute('role', 'status');
                box.appendChild(note);
                var list = el('ol', 'undo-since-list');
                titles(plan.planned).forEach(function (title) { list.appendChild(el('li', null, title)); });
                box.appendChild(list);
                var foot = el('div', 'card-actions');
                var go = button(all, 'primary', function () {
                    go.disabled = true;
                    cancel.disabled = true;
                    setText(note, 'Undoing…');
                    api(road, { method: 'POST', body: { together: ids } }).then(function (result) {
                        var undone = result.undone || [];
                        var kept = plan.planned.filter(function (id) { return undone.indexOf(id) === -1; });
                        var said = (kept.length ? 'Undone: ' + undone.length + ' of ' + ids.length + ' changes. Not undone: “' + titles(kept).join('”, “') + '”. '
                            + String(result.reason || '').trim() : 'Undone: ' + ids.length + ' changes.')
                            + (undone.length ? ' What was undone can be published again from History.' : '');

                        // Nothing went: the message stays as it is, with the reason.
                        if (!undone.length) {
                            list.remove();
                            foot.remove();
                            setText(note, said);

                            return;
                        }

                        box.remove();
                        opener.remove();
                        var block = el('div', 'confirm-block outcome');
                        justPublished = null;
                        justUndone = said;
                        addMessage('agent', said).appendChild(block);
                        showBack();
                        afterLiveChange(block, result, 'undo');
                        loadChanges();
                        refreshJob();
                    }).catch(function (error) {
                        // Refused, or no answer: what happened is in History, and a second press here would not say.
                        list.remove();
                        foot.remove();
                        setText(note, error.message);
                        loadChanges();
                    });
                }, 'undo');
                var cancel = button('Cancel', 'quiet', function () {
                    box.remove();
                    opener.hidden = false;
                    opener.focus();
                });
                foot.appendChild(go);
                foot.appendChild(cancel);
                box.appendChild(foot);
                row.parentNode.insertBefore(box, row.nextSibling);
                go.focus();
            }, 'undo');
            opener.classList.add('undo-together-go');
            row.appendChild(opener);
        }, function () { return null; });
    }
    // wgl:undo-together:end

    // wgl:published-line:start
    // `drafts` is what the server says of new pages or posts that no visitor can see, or nothing.
    function publishedLine(title, drafts) {
        var line = (drafts ? drafts.head : 'Published') + ': ' + title.replace(/[.\s]+$/, '') + '.';

        return drafts ? line + ' ' + drafts.said + ' ' + drafts.note : line;
    }
    // wgl:published-line:end

    /*
     * After a publish and the reload that shows it: one card for any kind of change (by the AI, a
     * text fix, an edit on the page, a patch), with Undo, the page it is on, and the next waiting
     * change. offerNext: false when a waiting change of this conversation opens by itself.
     */
    function publishedCard(saved, offerNext) {
        var change = allChanges.filter(function (one) { return Number(one.id) === Number(saved.id); })[0];

        if (!change || change.status !== 'applied') {
            return;
        }

        // Several at once, from the list of waiting changes: each has its own Undo in History.
        if (saved.count > 1) {
            var several = addMessage('agent', 'Published ' + Number(saved.count) + ' changes.');
            var severalRow = el('div', 'card-actions published-card');
            severalRow.appendChild(button('See them in History', '', function () {
                setRail(true);
                selectTab('history');
            }, 'clock'));
            tellPublished(change, severalRow);
            several.appendChild(severalRow);
            offerUndoTogether((saved.ids || []).map(Number), severalRow).then(scrollToEnd);
            scrollToEnd();

            return;
        }

        // The conversation's own line for it (with its own Undo) gives way to this card.
        var old = app.querySelector('.outcome[data-change="' + Number(saved.id) + '"]');

        if (old) {
            old.remove();
        }

        var next = offerNext ? nextWaitingButton(saved.id) : null;
        var over = changeOfJob(saved.id) ? jobDecided() : '';
        var line = addMessage('agent', publishedLine(changeTitleOf(change), change.drafts) + (over ? ' ' + over : '')
            + (next ? ' ' + next.getAttribute('data-waiting-words') : ''));
        var row = el('div', 'card-actions published-card');
        var undo = button('Undo', '', function (event) {
            event.currentTarget.disabled = true;
            revert(saved.id, changeTitleOf(change), event.currentTarget);
        }, 'undo');
        undo.setAttribute('aria-label', 'Undo ' + changeTitleOf(change));

        if (next) {
            row.appendChild(next);
        }

        row.appendChild(undo);

        if (beside() && saved.page && saved.page.path && saved.page.path !== herePath()) {
            var see = button('See it on its page', '', function () {
                opening(see);
                toPage('open-page', { path: saved.page.path });
            }, 'external');
            see.title = saved.page.title ? saved.page.title + ' (' + saved.page.path + ')' : saved.page.path;
            row.appendChild(see);
        }

        tellPublished(change, row);
        line.appendChild(row);
        scrollToEnd();

        // Enter opens the next one: no hunting for the button after the page came back.
        if (next) {
            next.focus({ preventScroll: true });
        }
    }

