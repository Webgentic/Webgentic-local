    /* In this part: Undo: asking first what it would do, and saying why it could not. */
    // Undo asks first what it would do: when a file was changed after this change, it says
    // which and why, and writes nothing. The daemon makes the same checks again when it runs.
    function revert(changeId, title, control, again) {
        // With no conversation open the answer is a card alone: the arrow leads back from it.
        if (!conversationId) {
            goneFromFirst('card');
        }

        api('/api/changes/' + changeId + '/undo-check').then(function (check) {
            if (check.can_undo) {
                runRevert(changeId, again);

                return;
            }

            var states = (check.files || []).map(function (file) { return file.state; });
            var name = firstSentence(String(title || '').replace(/^Undo: /, again ? '' : 'Undo: '), 60);
            addNotice((again ? (name ? '“' + name + '” was not' : 'Not') + ' published again.' : 'Undo' + (name ? ' of “' + name + '”' : '') + ' stopped.')
                + ' Nothing was changed.', undoWords(check, true)
                + (states.indexOf('changed') !== -1 || states.indexOf('used') !== -1 ? ' Undo the later change first, or ask the AI for the edit you want.' : '')
                + (states.indexOf('unsaved') !== -1 ? ' Undo works again once that file is back as this change left it.' : ''));
            showBack();

            if (control) {
                control.disabled = false;
            }
        }).catch(function () {
            // An older daemon without the check: Undo makes the same checks itself.
            runRevert(changeId, again);
        });
    }

    // wgl:not-undone:start
    // The heading over an Undo or a "Publish again" that failed. "Nothing was changed" is said
    // only where the server refused it and says so; a half-done one carries a mark, and with no
    // answer, or a fault with a number in the log, nothing is claimed.
    function notUndoneWords(error, again) {
        var data = error.data || {};

        if (data.part_way) {
            return again ? 'Published again only in part.' : 'Undone only in part.';
        }

        if ((data.error === 'refused' || data.error === 'conflict') && !data.reference) {
            return (again ? 'Not published again.' : 'Undo stopped.') + ' Nothing was changed.';
        }

        return (again ? 'Publish again' : 'Undo') + ' did not finish.';
    }
    // wgl:not-undone:end

    // What became of the pictures the Publish had added to the media library.
    // wgl:undone:start
    function takenPictureWords(pictures) {
        var of = pictures || {};

        return (of.gone ? (of.gone === 1 ? ' The picture it added is' : ' The pictures it added are') + ' out of the media library too.' : '')
            + (of.stayed === 1 ? ' A page still uses the added picture, so it stays in the media library.' : of.stayed ? ' Pages still use ' + of.stayed + ' of the added pictures, so they stay in the media library.' : '')
            + (of.held === 1 ? ' The added picture is on what went to the bin, so it stays in the media library.' : of.held ? ' ' + of.held + ' of the added pictures are on what went to the bin, so they stay in the media library.' : '')
            + (of.left ? (of.left === 1 ? ' One added picture' : ' ' + of.left + ' added pictures') + ' could not be taken out of the media library.' : '');
    }

    function runRevert(changeId, again) {
        api('/api/changes/' + changeId + '/revert', { method: 'POST', body: {} })
            .then(function (result) {
                var count = result.restored.length + result.deleted.length;
                var pages = Math.max(0, (Number(result.content) || 0) - (result.made_paths || []).length);
                // Undoing an Undo publishes the change again: say that, not "Undone".
                var said = (again ? 'Published again. ' : 'Undone. ') + (count ? count + (count === 1 ? ' file' : ' files') : '')
                    + (count && pages ? ' and ' : '') + (pages ? (pages === 1 ? (count ? 'the' : 'The') + ' page content' : pages + ' pieces of page content') : '')
                    + (count || pages ? ' put back' + (result.commit && viewLevel() === 'detailed' ? ', saved as ' + String(result.commit).slice(0, 8) : '') + '.' : '')
                    + (result.made_said ? (count || pages ? ' ' : '') + result.made_said : '')
                    + (result.beside ? ' Later changes there\u00a0stay.' : '') + takenPictureWords(result.pictures);
                said += (result.kept || []).map(function (one) { return ' ' + one; }).join('');
                var done = addMessage('agent', said);
                var block = el('div', 'confirm-block outcome');
                justPublished = null;
                justUndone = said;
                done.appendChild(block);
                showBack();
                afterLiveChange(block, result, 'undo');
                loadChanges();
                refreshJob();
            }).catch(function (error) {
                // A conflict is expected: someone edited a file outside Webgentic Local, and
                // the undo stopped rather than overwrite it. The server's message names the
                // files.
                addNotice(notUndoneWords(error, again), error.message);
                showBack();
            });
    }

    // wgl:undone:end

    window.addEventListener('beforeunload', function () {
        if (turnPoll) {
            window.clearTimeout(turnPoll);
        }
    });

