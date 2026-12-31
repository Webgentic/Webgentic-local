    /* In this part: In History: notes on a change, "Restore to before this" and the keyboard. */
    // The note form under a History entry: Save keeps it, an empty note removes it.
    // A new name for a change, in its row: Enter or Save keeps it, Esc or Cancel leaves it.
    // With onNote (the review), the note is a second field of the same form, under the same Save.
    function renameChangeForm(change, opener, titleNode, onNote) {
        var form = el('form', 'rename-form');
        form.noValidate = true;
        var label = el('label', 'field-label', 'Name of this change');
        label.setAttribute('for', 'rename-' + change.id);
        var box = el('input', 'text-input');
        box.type = 'text';
        box.id = 'rename-' + change.id;
        box.maxLength = 120;
        box.autocomplete = 'off';
        box.value = changeTitleOf(change);
        var help = el('p', 'field-note', 'How History and the review name it. The change itself stays as it is.');
        help.id = 'rename-help-' + change.id;
        help.setAttribute('role', 'status');
        box.setAttribute('aria-describedby', help.id);
        var row = el('div', 'card-actions');
        var save = button(onNote ? 'Save' : 'Save name', 'primary');
        save.type = 'submit';
        var note = onNote ? noteField(change) : null;
        var close = function () {
            form.remove();

            if (titleNode) {
                titleNode.hidden = false;
            }

            opener.focus();
        };

        if (titleNode) {
            titleNode.hidden = true;
        }

        row.appendChild(save);
        row.appendChild(button('Cancel', '', close));
        form.appendChild(label);
        form.appendChild(box);
        form.appendChild(help);

        if (note) {
            form.appendChild(note.label);
            form.appendChild(note.box);
            form.appendChild(note.help);
        }

        form.appendChild(row);

        // A failure is said in the form. When the review closed or was drawn again meanwhile, the
        // form is off the page: the chat says it, with the words typed, so they are not lost.
        var tellIfClosed = function (message, words) {
            if (note && !reviewPanel.contains(opener)) {
                addNotice('Not saved', message + (words ? ' You typed: ' + words : ''));
            }
        };

        // The note goes after the name, and only when it was changed. If it fails, the form stays
        // and says that the name was kept: Save then sends the note alone.
        var saveNote = function (named) {
            save.disabled = true;
            api('/api/changes/' + change.id + '/note', { method: 'POST', body: { note: note.box.value } }).then(function (data) {
                change.note = data.note;
                allChanges.forEach(function (c) {
                    if (Number(c.id) === Number(change.id)) {
                        c.note = data.note;
                    }
                });
                renderChanges();
                onNote(data.note);
                close();
                setText(spotStatus, named ? 'Name and note saved' : 'Note saved');
            }).catch(function (error) {
                var failed = (named ? 'The name is saved. The note is not: ' : '') + error.message;
                save.disabled = false;
                note.fail(failed);
                tellIfClosed(failed, note.box.value);
            });
        };

        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (box.value.trim().replace(/\s+/g, ' ') === changeTitleOf(change)) {
                if (note && note.changed()) {
                    saveNote(false);

                    return;
                }

                close();

                return;
            }

            if (box.value.trim() === '') {
                help.className = 'field-note st-err';
                setText(help, 'Type a name for the change.');
                box.setAttribute('aria-invalid', 'true');
                box.focus();

                return;
            }

            save.disabled = true;
            api('/api/changes/' + change.id + '/title', { method: 'POST', body: { title: box.value } }).then(function (data) {
                change.title = data.title;
                allChanges.forEach(function (c) {
                    if (Number(c.id) === Number(change.id)) {
                        c.title = data.title;
                    }
                });

                if (Number(reviewChangeId) === Number(change.id)) {
                    reviewTitleWords = String(data.title);
                    var heading = document.getElementById('review-title');

                    if (heading) {
                        setText(heading, data.title);
                    }
                }

                renderChanges();
                // Read before asking where the form is: a review closed meanwhile still has a note to send.
                var noteToo = note && note.changed();

                // Renamed from the review: the form closes there, the name shows in full, and
                // the focus goes back to More.
                if (reviewPanel.contains(opener)) {
                    if (!noteToo) {
                        form.remove();
                    }

                    var named = document.getElementById('review-title');
                    setTitle();

                    // The header now names it; the heading says it again only if the header cuts it.
                    if (named) {
                        named.classList.toggle('sr-only', headerTitle.textContent.trim() === String(data.title).trim()
                            && headerTitle.scrollHeight <= headerTitle.clientHeight + 1);
                    }

                    if (noteToo) {
                        saveNote(true);

                        return;
                    }

                    opener.focus();
                    setText(spotStatus, 'Renamed: ' + data.title);

                    return;
                }

                if (noteToo) {
                    saveNote(true);

                    return;
                }

                var again = document.getElementById('change-entry-' + change.id);

                if (again && again.querySelector('.history-more-btn')) {
                    again.querySelector('.history-more-btn').focus();
                }

                setText(spotStatus, 'Renamed: ' + data.title);
            }).catch(function (error) {
                save.disabled = false;
                help.className = 'field-note st-err';
                setText(help, error.message);
                box.setAttribute('aria-invalid', 'true');
                box.focus();
                tellIfClosed(error.message, box.value + (note && note.changed() ? ' / ' + note.box.value : ''));
            });
        });
        // Near the limit, how much room is left, so a long name is not cut without a word.
        var helpWords = help.textContent;
        box.addEventListener('input', function () {
            box.removeAttribute('aria-invalid');
            var left = box.maxLength - box.value.length;
            help.className = 'field-note';
            setText(help, left > 20 ? helpWords : (left === 0 ? 'That is as long as a name can be: 120 characters.'
                : left + (left === 1 ? ' character' : ' characters') + ' left.'));
        });
        form.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close();
            }
        });
        window.setTimeout(function () { box.focus(); box.select(); }, 0);

        return form;
    }

    // The note's own field, with its label and its help: in History's form and in the review's.
    function noteField(change) {
        var label = el('label', 'field-label', 'Note on this change');
        label.setAttribute('for', 'note-' + change.id);
        var box = el('textarea', 'text-input note-input');
        box.id = 'note-' + change.id;
        box.rows = 2;
        box.maxLength = 500;
        box.value = change.note || '';
        box.setAttribute('aria-describedby', 'note-help-' + change.id);
        var help = el('p', 'field-note', 'For your records, for example: agreed with Sam by phone.');
        help.id = 'note-help-' + change.id;
        help.setAttribute('role', 'status');
        var was = box.value;

        return {
            label: label,
            box: box,
            help: help,
            changed: function () { return box.value !== was; },
            fail: function (words) {
                help.className = 'field-note st-err';
                setText(help, words);
                box.setAttribute('aria-invalid', 'true');
                box.focus();
            }
        };
    }

    function noteForm(change, opener) {
        var form = el('form', 'note-form');
        form.noValidate = true;
        var field = noteField(change);
        var box = field.box;
        var row = el('div', 'card-actions');
        var save = button('Save note', 'primary');
        save.type = 'submit';
        var cancel = button('Cancel', '', function () {
            form.remove();
            opener.focus();
        });
        row.appendChild(save);
        row.appendChild(cancel);
        form.appendChild(field.label);
        form.appendChild(box);
        form.appendChild(field.help);
        form.appendChild(row);
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            save.disabled = true;
            api('/api/changes/' + change.id + '/note', { method: 'POST', body: { note: box.value } }).then(function (data) {
                allChanges.forEach(function (c) {
                    if (c.id === change.id) {
                        c.note = data.note;
                    }
                });
                renderChanges();
                var again = document.getElementById('change-entry-' + change.id);

                if (again && again.querySelector('.history-more-btn')) {
                    again.querySelector('.history-more-btn').focus();
                }
            }).catch(function (error) {
                save.disabled = false;
                field.fail(error.message);
            });
        });
        box.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.stopPropagation();
                form.remove();
                opener.focus();
            }
        });
        window.setTimeout(function () { box.focus(); }, 0);

        return form;
    }

    // What "Restore to before this" does, in one sentence that is true for this change. It gives no
    // number: the list here can be half a minute old or stop at 200, and the server decides what
    // goes (changeRestore). The draft shows it. A file somebody else changed since is left alone.
    function restoreWords(change) {
        if (Number(change.mine) !== 0) {
            return 'Takes back what this change and any later ones of yours did to files, as a draft to look at first, which shows what else it takes back: files that other people changed here since stay as they are.';
        }

        // Somebody else's change stays, so only later ones of the person's own can go: by the
        // server's rule, and "History shows" because that is all this list can say.
        var later = allChanges.some(function (other) {
            return ['applied', 'reverted', 'revert_conflict'].indexOf(other.status) !== -1 && other.commit_hash
                && Number(other.mine) !== 0 && Number(other.id) !== Number(change.id)
                && (Number(other.id) > Number(change.id) || Number(other.decided_at) > Number(change.decided_at));
        });

        return later
            ? 'Takes back only your own later changes, as a draft to look at first: somebody else asked for this one, so it stays.'
            : 'Somebody else asked for this change, so it stays, and History shows no later change of yours that this can take back.';
    }

    // The arrow on Undo, and what it opens: "Restore to before this", with what it does in words.
    // Undo itself stays one press. In Detailed view only, as Restore was under More.
    function undoWays(change) {
        var box = el('div', 'row-options undo-inside detail-only');
        box.id = 'undo-inside-' + change.id;
        box.hidden = true;
        box.setAttribute('role', 'group');
        box.setAttribute('aria-label', 'More ways to undo ' + changeTitleOf(change));
        var says = el('p', 'field-note restore-says');
        says.id = 'restore-says-' + change.id;
        box.appendChild(says);
        var restoreButton = button('Restore to before this', 'quiet', function () {
            restoreTo(change, restoreButton);
        }, 'restore');
        restoreButton.setAttribute('aria-describedby', says.id);
        box.appendChild(restoreButton);

        function show(open) {
            // Worked out now, not when the list was drawn.
            if (open) {
                setText(says, restoreWords(change));
            }

            box.hidden = !open;
            arrow.setAttribute('aria-expanded', String(open));
            (open ? restoreButton : arrow).focus();
        }

        var arrow = el('button', 'btn-secondary undo-ways detail-only');
        arrow.type = 'button';
        arrow.title = 'More ways to undo';
        arrow.setAttribute('aria-label', 'More ways to undo ' + changeTitleOf(change));
        arrow.setAttribute('aria-expanded', 'false');
        arrow.setAttribute('aria-controls', box.id);
        arrow.appendChild(icon('chev', 'chev'));
        arrow.addEventListener('click', function () { show(box.hidden); });
        box.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                show(false);
            }
        });

        return { button: arrow, box: box };
    }

    /*
     * "Restore to before this": the daemon builds a new change from the history and it waits
     * for review like any other, with its diff, checks and preview. Nothing is published until
     * the person approves it.
     */
    function restoreTo(change, control) {
        control.disabled = true;
        relabel(control, 'Preparing the restore');

        api('/api/changes/' + change.id + '/restore', { method: 'POST', body: {} }).then(function (data) {
            setRail(false);
            loadChanges();
            openConversation(Number(data.conversation_id));

            var said = 'Review it below. Nothing goes live until you publish it.';

            if ((data.undoes || []).length) {
                said = 'This also takes back ' + data.undoes.length + (data.undoes.length === 1 ? ' later change: ' : ' later changes: ')
                    + data.undoes.join('; ') + '. ' + said;
            }

            if ((data.skipped || []).length) {
                said += ' Left as they are, because they changed since: ' + data.skipped.join(', ') + '.';
            }

            window.setTimeout(function () {
                addNotice('A restore is waiting for review', said, '');
            }, 600);
        }).catch(function (error) {
            control.disabled = false;
            relabel(control, 'Restore to before this');
            setRail(false);
            addNotice('That could not be restored', error.message, 'error');
        });
    }

    function setHistoryFilter(name) {
        historyFilter = name;
        historyLimit = HISTORY_PAGE;

        Array.prototype.forEach.call(document.querySelectorAll('[data-history-filter]'), function (other) {
            other.setAttribute('aria-pressed', String(other.getAttribute('data-history-filter') === name));
        });

        renderChanges();
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-history-filter]'), function (chip) {
        chip.addEventListener('click', function () {
            setHistoryFilter(chip.getAttribute('data-history-filter'));
        });
    });

    if (historySearch) {
        historySearch.addEventListener('input', function () {
            historyLimit = HISTORY_PAGE;
            renderChanges();
        });
    }

    // History by keyboard: Up and Down move from one row's title to the next, Home and End to
    // the first and the last.
    document.getElementById('changes').addEventListener('keydown', function (event) {
        if (['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(event.key) === -1 || event.altKey || event.ctrlKey || event.metaKey
            || !event.target.classList || !event.target.classList.contains('title-btn')) {
            return;
        }

        var rows = Array.prototype.filter.call(document.querySelectorAll('#changes .history-entry .title-btn'), function (node) {
            return node.checkVisibility ? node.checkVisibility() : true;
        });
        var at = rows.indexOf(event.target);
        var to = event.key === 'Home' ? 0 : event.key === 'End' ? rows.length - 1 : at + (event.key === 'ArrowDown' ? 1 : -1);

        if (at === -1 || to < 0 || to >= rows.length) {
            return;
        }

        event.preventDefault();
        rows[to].focus();
        rows[to].scrollIntoView({ block: 'nearest' });
    });

    // In either search box: Esc clears the words first (a second Esc goes back), and Enter
    // opens the match when there is one to open.
    [search, historySearch].forEach(function (box) {
        if (!box) {
            return;
        }

        box.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && box.value !== '') {
                event.preventDefault();
                event.stopPropagation();
                box.value = '';
                box.dispatchEvent(new Event('input'));
            } else if (event.key === 'Enter' && box.value.trim() !== '') {
                var hits = box === search
                    ? document.querySelectorAll('#conversations .list-item')
                    : document.querySelectorAll('#changes .history-entry .title-btn');

                if (hits.length && (box === search || hits.length === 1)) {
                    event.preventDefault();
                    hits[0].click();
                }
            }
        });
    });

