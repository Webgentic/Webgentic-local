    /* In this part: Restore points and "Go back to this", and loading the list of changes. */
    function renderPoints(focusWhat) {
        var host = pointsHost();

        if (!host) {
            return;
        }

        host.textContent = '';

        // Nothing ever published and no points: the line would offer nothing to go back to.
        if (!allChanges.length && !restorePoints.length) {
            host.hidden = true;

            return;
        }

        host.hidden = false;
        var saveOpener = null;

        if (pointsMode === 'form') {
            var form = el('form', 'restore-point-form');
            var label = el('label', 'field-label', 'Name this moment');
            label.setAttribute('for', 'restore-point-title');
            var input = el('input', 'text-input');
            input.id = 'restore-point-title';
            input.type = 'text';
            input.maxLength = 80;
            input.placeholder = 'For example: before the Christmas sale';
            input.autocomplete = 'off';
            var note = el('p', 'field-note');
            note.setAttribute('role', 'status');
            var row = el('div', 'card-actions');
            var save = el('button', 'btn-primary', 'Save');
            save.type = 'submit';
            var cancel = button('Cancel', 'quiet', function () {
                pointsMode = 'line';
                renderPoints('opener');
            });
            row.appendChild(save);
            row.appendChild(cancel);
            form.appendChild(label);
            form.appendChild(input);
            form.appendChild(row);
            form.appendChild(note);
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                save.disabled = true;
                api('/api/points', { method: 'POST', body: { title: input.value } }).then(function (data) {
                    restorePoints = data.points || [];
                    pointsMax = data.max || 20;
                    pointsMode = 'line';
                    renderPoints('opener');
                }).catch(function (error) {
                    save.disabled = false;
                    setText(note, error.message);
                });
            });
            input.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    pointsMode = 'line';
                    renderPoints('opener');
                }
            });
            host.appendChild(form);

            if (focusWhat !== 'none') {
                input.focus();
            }
        } else {
            saveOpener = button('Save a restore point', 'quiet', function () {
                pointsMode = 'form';
                renderPoints();
            });
            saveOpener.id = 'restore-point-open';
            saveOpener.title = 'Name this moment, so you can go back to it later';

            if (restorePoints.length >= pointsMax) {
                saveOpener.disabled = true;
                saveOpener.title = 'You have ' + pointsMax + ' restore points. Remove one to save another.';
            }

            host.appendChild(saveOpener);
        }

        if (restorePoints.length) {
            var shown = pointsShowAll ? restorePoints : restorePoints.slice(0, 3);
            var list = el('ul', 'restore-point-list');
            shown.forEach(function (point) {
                list.appendChild(restorePointRow(point));
            });
            host.appendChild(list);

            if (restorePoints.length > 3) {
                var more = button(pointsShowAll ? 'Show fewer' : 'Show all ' + restorePoints.length, 'quiet', function () {
                    pointsShowAll = !pointsShowAll;
                    renderPoints('more');
                });
                more.id = 'restore-point-more';
                host.appendChild(more);
            }
        }

        if (focusWhat === 'opener' && saveOpener) {
            saveOpener.focus();
        } else if (focusWhat === 'more' && document.getElementById('restore-point-more')) {
            document.getElementById('restore-point-more').focus();
        }
    }

    function restorePointRow(point) {
        var item = el('li', 'restore-point');
        item.setAttribute('data-point', String(point.id));
        var head = el('div', 'restore-point-head');
        var text = el('div', 'restore-point-text');
        text.appendChild(el('strong', 'restore-point-title', point.title));
        text.appendChild(el('span', 'field-note', when(point.created_at) + ' · '
            + (point.later ? point.later + (point.later === 1 ? ' change' : ' changes') + ' published since' : 'Nothing published since')));
        head.appendChild(text);
        var actions = el('div', 'restore-point-actions');

        if (point.later) {
            var back = button('Go back to this', 'quiet', function () {
                goBackToPoint(point, item, back);
            }, 'undo');
            back.classList.add('restore-point-go');
            actions.appendChild(back);
        }

        var remove = el('button', 'quiet-btn restore-point-remove');
        remove.type = 'button';
        remove.setAttribute('aria-label', 'Remove the restore point ' + point.title);
        remove.title = 'Remove this restore point';
        remove.appendChild(icon('close'));
        remove.addEventListener('click', function () {
            remove.disabled = true;
            api('/api/points/' + point.id, { method: 'DELETE', body: {} }).then(function (data) {
                restorePoints = data.points || [];
                renderPoints('opener');
            }).catch(function (error) {
                remove.disabled = false;
                addNotice('Could not remove it', error.message, 'warn');
            });
        });
        actions.appendChild(remove);
        head.appendChild(actions);
        item.appendChild(head);

        return item;
    }

    // "Go back to this": the dry run says what would be undone, the person agrees in place.
    function goBackToPoint(point, item, opener) {
        var open = item.querySelector('.undo-since');

        if (open) {
            open.querySelector('button').focus();

            return;
        }

        var box = el('div', 'undo-since');
        box.setAttribute('role', 'group');
        box.setAttribute('aria-label', 'Go back to ' + point.title);
        var note = el('p', 'field-note', 'Checking what would be undone.');
        note.setAttribute('role', 'status');
        box.appendChild(note);
        item.appendChild(box);
        var url = '/api/points/' + point.id + '/restore';

        api(url, { method: 'POST', body: { dry_run: true } }).then(function (plan) {
            var planned = plan.planned || [];

            if (!planned.length || plan.stopped_at) {
                setText(note, plan.reason || 'There is nothing to undo.');

                return;
            }

            var titles = planned.map(function (id) {
                var one = allChanges.filter(function (other) { return Number(other.id) === Number(id); })[0];

                return one ? changeTitleOf(one) : 'Change #' + id;
            });
            var count = planned.length;
            setText(note, count === 1 ? 'This undoes one change: ' + titles[0] + '.' : 'This undoes ' + count + ' changes, newest first: ' + titles.join(', ') + '.');
            var row = el('div', 'card-actions');
            var go = button(count === 1 ? 'Undo one change' : 'Undo ' + count + ' changes', 'primary', function () {
                go.disabled = true;
                setText(note, 'Undoing.');
                api(url, { method: 'POST', body: {} }).then(function (result) {
                    var done = (result.undone || []).length;
                    setRail(false);
                    addMessage('agent', 'Went back to "' + point.title + '". Undone: ' + done + (done === 1 ? ' change' : ' changes') + '.'
                        + (result.stopped_at ? ' It stopped at change #' + result.stopped_at + ': ' + String(result.reason || 'it could not be undone').replace(/\.$/, '') + '.' : '')
                        + ' Each one can be published again from History.');

                    if (beside()) {
                        toPage('reload');
                    }

                    loadChanges();
                }).catch(function (error) {
                    go.disabled = false;
                    setText(note, error.message);
                });
            }, 'undo');
            var cancel = button('Cancel', 'quiet', function () {
                box.remove();
                opener.focus();
            });
            row.appendChild(go);
            row.appendChild(cancel);
            box.appendChild(row);
            go.focus();
        }).catch(function (error) {
            setText(note, error.message);
        });
    }

    function loadChanges() {
        watchChanges();

        return api('/api/changes').then(applyChanges);
    }

    function applyChanges(data) {
        allChanges = data.changes || [];
        draftsByChat = data.waiting && typeof data.waiting === 'object' ? data.waiting : null;

        // A draft came, was published or was discarded: the chat list says so too. Not while a
        // conversation is being renamed in it: the next time the list is drawn it is right.
        if (!renaming && draftsMark() !== draftsDrawn) {
            renderConversations();
        }

        // How many changes wait for review, for the launcher on the site's pages. Only the
        // number leaves the frame.
        var waitingNow = allChanges.filter(function (change) { return change.status === 'proposed'; }).length;
        toPage('badge', { waiting: waitingNow });
        // The History tab says how many wait, so they are seen from the conversation list.
        // On the website the row above already says History.
        var historyWord = inDock ? 'Changes' : 'History';
        setText(tabs.history, waitingNow ? historyWord + ' (' + waitingNow + (waitingNow === 1 ? ' draft)' : ' drafts)') : historyWord);

        // The History button at the top carries the same number, from every view.
        if (historyButton) {
            var historyCount = historyButton.querySelector('.tool-count') || historyButton.appendChild(el('span', 'tool-count'));
            historyCount.hidden = !waitingNow;
            setText(historyCount, waitingNow ? String(waitingNow) : '');
            var historyWords = 'History: every change, with Undo' + (waitingNow ? '. ' + waitingNow + (waitingNow === 1 ? ' draft waits' : ' drafts wait') + ' for you' : '');
            historyButton.title = historyWords;
            historyButton.setAttribute('aria-label', historyWords);
        }
        document.getElementById('changes-empty').hidden = allChanges.length > 0;
        renderChanges();
        renderLead();
        renderReviewStep();
        loadPoints();
        siteHooks.forEach(function (hook) {
            if (hook.onChanges) {
                hook.onChanges(allChanges);
            }
        });
    }

