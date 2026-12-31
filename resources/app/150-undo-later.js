    /* In this part: "Undo later" and "Undo back to here", on a change in History. */
    // "Undo later": a day and time when a published change comes off the site by itself.
    function undoLaterButton(change, item) {
        var opener = button('Undo later', 'quiet', function () {
            var open = item.querySelector('.undo-later-form');

            if (open) {
                open.querySelector('input').focus();

                return;
            }

            var form = el('form', 'undo-later-form');
            form.noValidate = true;
            var id = 'undo-at-' + change.id;
            var label = el('label', 'field-label', 'Take it off the site on');
            label.setAttribute('for', id);
            var input = el('input', 'text-input when-input');
            input.type = 'datetime-local';
            input.id = id;
            input.value = localInputValue(change.undo_at || tomorrowMorning());
            var note = el('p', 'field-note', 'Useful for a sale or an announcement with an end date. It is undone the same way as pressing Undo.');
            note.setAttribute('role', 'status');
            var save = button('Undo then', 'primary');
            save.type = 'submit';
            var cancel = button('Cancel', 'quiet', function () {
                form.remove();
                opener.focus();
            });
            var row = el('div', 'card-actions');
            row.appendChild(save);
            row.appendChild(cancel);
            form.appendChild(label);
            form.appendChild(input);
            form.appendChild(row);
            form.appendChild(note);
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                var at = Math.floor(new Date(input.value).getTime() / 1000);

                if (!at) {
                    setText(note, 'Choose a day and a time.');

                    return;
                }

                save.disabled = true;
                api('/api/changes/' + change.id + '/schedule', { method: 'POST', body: { what: 'undo', at: at } })
                    .then(function () { loadChanges(); })
                    .catch(function (error) {
                        save.disabled = false;
                        setText(note, error.message);
                    });
            });
            item.appendChild(form);
            input.focus();
        }, 'clock');

        return opener;
    }

    /*
     * "Undo back to here": every change published after this one is undone, newest first, then
     * this one. The list is shown first; nothing is undone until the person agrees. It stops
     * at a change someone else made, so it never undoes another person's work unseen.
     */
    function undoSinceButton(change, item) {
        var opener = button('Undo back to here', 'quiet', function () {
            var open = item.querySelector('.undo-since');

            if (open) {
                open.querySelector('button').focus();

                return;
            }

            var box = el('div', 'undo-since');
            box.setAttribute('role', 'group');
            box.setAttribute('aria-label', 'Undo back to ' + changeTitleOf(change));
            var note = el('p', 'field-note', 'Checking what would be undone.');
            note.setAttribute('role', 'status');
            box.appendChild(note);
            item.appendChild(box);

            api('/api/changes/' + change.id + '/undo-since', { method: 'POST', body: { dry_run: true } }).then(function (plan) {
                var planned = plan.planned || [];

                // Someone else's change, or an Undo of an older one, is in the way: say so and
                // offer nothing, since the server would stop there too.
                if (!planned.length || plan.stopped_at) {
                    setText(note, plan.reason || 'There is nothing to undo.');

                    return;
                }

                setText(note, planned.length === 1 ? 'This undoes one change:' : 'This undoes ' + planned.length + ' changes, newest first:');
                var list = el('ol', 'undo-since-list');
                planned.forEach(function (id) {
                    var one = allChanges.filter(function (other) { return Number(other.id) === Number(id); })[0];
                    list.appendChild(el('li', null, (one ? changeTitleOf(one) : 'Change #' + id) + (one && one.decided_at ? ', published ' + when(one.decided_at) : '')));
                });
                box.appendChild(list);
                var row = el('div', 'card-actions');
                var go = button(planned.length === 1 ? 'Undo it' : 'Undo all ' + planned.length, 'primary', function () {
                    go.disabled = true;
                    setText(note, 'Undoing…');
                    api('/api/changes/' + change.id + '/undo-since', { method: 'POST', body: {} }).then(function (result) {
                        var done = (result.undone || []).length;
                        setRail(false);
                        addMessage('agent', 'Undone: ' + done + (done === 1 ? ' change' : ' changes') + '.'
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
        }, 'undo');
        opener.title = 'Undo this change and every change published after it';

        return opener;
    }

