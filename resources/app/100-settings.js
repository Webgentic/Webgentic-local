    /* In this part: Settings: how much to show, pages to check, sessions and the cache. */
    // wgl:decides:start
    // Two choices nobody has to make: the drawer decides them, and Settings does not ask.

    // After Publish or Undo the page reloads, so the change shows. Never under someone who has gone
    // on to something else (an attached file, words half
    // written): then "Reload the page" is offered.
    function pageReloadsItself(state) {
        return state.inDock && !state.words.trim() && !state.reviewing && !state.running && !state.editing
            && !state.files;
    }
    // wgl:decides:end

    // A way to press less, kept in this browser: "Make these changes" presses itself (off unless
    // turned on).
    var straightOn = document.getElementById('straight-on');

    // A draft shows itself on the website's page when it is ready. Only the person sees it, one
    // press takes it off again, and nothing is live before Publish.
    function wantsAutoPreview() {
        return beside();
    }

    function wantsStraightOn() {
        return pref('straight-on') === '1';
    }

    if (straightOn) {
        straightOn.checked = wantsStraightOn();
        straightOn.addEventListener('change', function () {
            setPref('straight-on', straightOn.checked ? '1' : null);
        });
    }

    /*
     * Settings: the model and the notes for Claude, kept by the daemon for the whole install.
     * Everyone signed in sees them; only the owner can change them (the daemon checks too).
     */
    var modelSelect = document.getElementById('setting-model');
    var notesBox = document.getElementById('setting-notes');
    var notesCount = document.getElementById('notes-count');
    var pausedBox = document.getElementById('publish-paused');
    var reasonBox = document.getElementById('setting-pause-reason');
    var limitBox = document.getElementById('setting-daily-limit');
    var defaultViewSelect = document.getElementById('setting-default-view');
    var ownerFields = document.getElementById('owner-fields');
    var settingsSummary = document.getElementById('settings-summary');
    var addThisPage = document.getElementById('add-this-page');
    // Whether the owner has paused publishing, and why, as the daemon last said.
    var publishPaused = false;
    var pathsBox = document.getElementById('setting-check-paths');
    // The owner's extra pages to load after a publish or an undo, besides the open one.
    var checkPaths = [];
    var settingsSaved = document.getElementById('settings-saved');
    var notesMax = 4000;

    function countNotes() {
        if (!notesBox || !notesCount) {
            return;
        }

        var used = notesBox.value.length;
        setText(notesCount, used.toLocaleString('en-GB') + ' of ' + notesMax.toLocaleString('en-GB') + ' characters'
            + (used > notesMax ? '. Too long: shorten the notes to save them.' : ''));
        notesCount.className = 'field-note' + (used > notesMax ? ' st-err' : '');
    }

    // What the owner chose, for everyone else: a short list rather than fields they cannot change.
    function renderSettingsSummary(data) {
        settingsSummary.textContent = '';
        var chosen = (data.models || []).filter(function (model) { return model.name === (data.model || ''); })[0];

        function item(label, words) {
            var row = el('li', 'summary-item');
            row.appendChild(el('span', 'summary-label', label));
            row.appendChild(el('span', 'summary-value', words));
            settingsSummary.appendChild(row);
        }

        item('Model', chosen ? chosen.label : 'The default');
        item('Notes for the AI', data.notes ? data.notes : 'None');
        item('Pages checked after publishing', (data.check_paths || []).length
            ? data.check_paths.join(', ') : 'Only the page you are on');
        item('Publishing', data.publish_paused ? 'Paused' + (data.pause_reason ? ': ' + data.pause_reason : '') : 'On');

        if (Number(data.daily_limit) > 0) {
            item('Your requests today', Number(data.used_today || 0) + ' of ' + Number(data.daily_limit));
        }
    }

    // Settings fields the person changed that the server has not yet confirmed saved: id => how
    // many changes. A settings reply (a load, or an earlier save) never writes over one of them.
    var unsavedFields = {};

    function mayFill(field) {
        return !!field && document.activeElement !== field && !unsavedFields[field.id];
    }

    function showSettings(data) {
        lastSettings = data;
        // settings-more.js draws its parts from them, so it hears each time they are read.
        siteHooks.forEach(function (hook) {
            if (hook.onSettings) {
                hook.onSettings(data);
            }
        });

        if (!modelSelect || !notesBox) {
            return;
        }

        notesMax = Number(data.notes_max || 4000);
        modelSelect.textContent = '';

        (data.models || []).forEach(function (model) {
            var option = el('option', null, model.label);
            option.value = model.name;
            modelSelect.appendChild(option);
        });

        if (mayFill(modelSelect)) {
            modelSelect.value = data.model || '';
        }

        // A box someone is typing in is not replaced by a reload of the settings.
        if (mayFill(notesBox)) {
            notesBox.value = data.notes || '';
        }

        checkPaths = data.check_paths || [];
        dailyLimit = Number(data.daily_limit || 0);

        // The owner's choice of view for people who have not picked their own.
        if (data.default_view) {
            var teamView = data.default_view === 'detailed' ? 'detailed' : null;

            if (pref('team-view') !== teamView) {
                setPref('team-view', teamView);
                applyViewLevel();
            }

            if (mayFill(defaultViewSelect)) {
                defaultViewSelect.value = data.default_view === 'detailed' ? 'detailed' : 'simple';
            }
        }
        usedToday = Number(data.used_today || 0);
        renderRequestsLeft();
        publishPaused = !!data.publish_paused;

        if (pausedBox) {
            if (mayFill(pausedBox)) {
                pausedBox.checked = publishPaused;
            }
        }

        if (mayFill(reasonBox)) {
            reasonBox.value = data.pause_reason || '';
        }

        if (mayFill(limitBox)) {
            limitBox.value = String(data.daily_limit || 0);
        }

        // A list the owner is typing in is not replaced by a reload of the settings.
        if (mayFill(pathsBox)) {
            pathsBox.value = checkPaths.join('\n');
            pathsBox.readOnly = !data.can_edit;
        }

        var editable = !!data.can_edit;
        modelSelect.disabled = !editable;
        notesBox.readOnly = !editable;
        document.getElementById('settings-owner-note').hidden = editable;

        if (ownerFields && settingsSummary) {
            ownerFields.hidden = !editable;
            document.getElementById('owner-fields-more').hidden = !editable;
            settingsSummary.hidden = editable;

            if (!editable) {
                renderSettingsSummary(data);
            }
        }

        var people = document.getElementById('people-section');

        if (people) {
            people.hidden = !editable;
        }
        var tools = document.getElementById('site-tools');

        if (tools) {
            tools.hidden = !editable;
        }

        var others = Number(data.other_sessions || 0);
        var sessionsNote = document.getElementById('sessions-note');
        var endSessions = document.getElementById('end-sessions');

        if (sessionsNote && endSessions) {
            setText(sessionsNote, others
                ? 'You are also signed in on ' + others + (others === 1 ? ' other browser or device.' : ' other browsers or devices.')
                : 'You are signed in only here.');
            endSessions.hidden = others === 0;
        }

        var diagnostics = document.getElementById('diagnostics-link');

        if (diagnostics) {
            diagnostics.href = base + '/api/site/diagnostics';
        }

        countNotes();
    }

    var endSessionsButton = document.getElementById('end-sessions');

    if (endSessionsButton) {
        endSessionsButton.addEventListener('click', function () {
            var result = document.getElementById('end-sessions-result');
            endSessionsButton.disabled = true;
            setText(result, 'Signing out the other browsers.');
            api('/api/sessions/others', { method: 'POST', body: {} }).then(function (data) {
                endSessionsButton.disabled = false;
                endSessionsButton.hidden = true;
                setText(document.getElementById('sessions-note'), 'You are signed in only here.');
                setText(result, 'Signed out ' + data.ended + (data.ended === 1 ? ' other browser.' : ' other browsers.') + ' This one stays signed in.');
            }).catch(function (error) {
                endSessionsButton.disabled = false;
                setText(result, error.message);
            });
        });
    }

    var healthButton = document.getElementById('health-run');

    if (healthButton) {
        healthButton.addEventListener('click', function () {
            var list = document.getElementById('health-list');
            var result = document.getElementById('health-result');
            healthButton.disabled = true;
            setText(result, 'Running the checks.');
            api('/api/site/health').then(function (data) {
                healthButton.disabled = false;
                list.textContent = '';
                var problems = 0;
                var words = { ok: 'Passed', warn: 'Worth a look', fail: 'Needs fixing' };

                (data.checks || []).forEach(function (check) {
                    var item = el('li', 'health-item');
                    var head = el('div', 'health-head');
                    head.appendChild(el('span', 'health-name', check.name));
                    head.appendChild(el('span', 'health-state ' + (check.state === 'ok' ? 'passed' : check.state === 'warn' ? 'caution' : 'failed'),
                        words[check.state] || check.state));
                    item.appendChild(head);
                    item.appendChild(el('p', 'health-detail', check.detail));

                    if (check.fix) {
                        item.appendChild(el('p', 'health-fix', check.fix));
                    }

                    if (check.state !== 'ok') {
                        problems += 1;
                    }

                    list.appendChild(item);
                });

                list.hidden = false;
                setText(result, problems
                    ? problems + (problems === 1 ? ' check needs a look.' : ' checks need a look.')
                    : 'Every check passed.');
            }).catch(function (error) {
                healthButton.disabled = false;
                setText(result, error.message);
            });
        });
    }

    var clearCacheButton = document.getElementById('clear-cache');
    var pathCheckButton = document.getElementById('path-check');
    var pathCheckInput = document.getElementById('path-check-input');
    var pathCheckResult = document.getElementById('path-check-result');

    if (clearCacheButton) {
        clearCacheButton.addEventListener('click', function () {
            var result = document.getElementById('clear-cache-result');
            clearCacheButton.disabled = true;
            setText(result, 'Clearing the cache.');
            api('/api/site/cache', { method: 'POST', body: {} }).then(function (data) {
                if (!(data.commands || []).length) {
                    clearCacheButton.disabled = false;
                    setText(result, 'Webgentic Local has no cache command for this ' + (data.cms || 'site') + '. If it uses a cache plugin, clear it there.');

                    return null;
                }

                return cacheDone(data.commands).then(function (commands) {
                    clearCacheButton.disabled = false;
                    setText(result, cacheWords(commands));
                });
            }).catch(function (error) {
                clearCacheButton.disabled = false;
                setText(result, error.message);
            });
        });
    }

    function runPathCheck() {
        var path = pathCheckInput.value.trim();
        pathCheckResult.className = 'field-note';

        if (!path) {
            setText(pathCheckResult, 'Type a path first, such as wp-content/themes/my-theme/style.css.');
            pathCheckInput.focus();

            return;
        }

        pathCheckButton.disabled = true;
        setText(pathCheckResult, 'Checking.');
        api('/api/site/path-check', { method: 'POST', body: { path: path } }).then(function (data) {
            pathCheckButton.disabled = false;
            var words = data.write
                ? 'Yes: the AI can read and change ' + data.path + '.'
                : data.read
                    ? 'The AI can read ' + data.path + ' but not change it. ' + data.reason
                    : 'No: the AI cannot use ' + data.path + '. ' + data.reason;

            if (!data.exists) {
                words += ' (There is no file there yet.)';
            }

            pathCheckResult.className = 'field-note ' + (data.write ? 'path-yes' : 'path-no');
            setText(pathCheckResult, words);
        }).catch(function (error) {
            pathCheckButton.disabled = false;
            setText(pathCheckResult, error.message);
        });
    }

    if (pathCheckButton) {
        pathCheckButton.addEventListener('click', runPathCheck);
        pathCheckInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                runPathCheck();
            }
        });
        pathCheckInput.addEventListener('input', function () { setText(pathCheckResult, ''); });
    }

    /*
     * Saved requests: words a person sends often, kept on the server for them alone. Choosing
     * one fills the message box and does not send, so the words can be changed first.
     */
    var savedButton = document.getElementById('saved-button');
    var savedMenu = document.getElementById('saved-menu');

    function setSavedMenu(open) {
        if (!savedMenu) {
            return;
        }

        savedMenu.hidden = !open;
        savedButton.setAttribute('aria-expanded', String(open));

        if (open) {
            setText(document.getElementById('saved-result'), '');
            // The save button says what it would keep.
            var words = prompt.value.trim();
            var addWords = document.querySelector('#saved-add .menu-row-left span:last-child');

            if (addWords) {
                setText(addWords, words ? 'Save “' + firstSentence(words, 40) + '”' : 'Save what is in the box');
            }

            api('/api/saved').then(renderSaved).catch(function (error) {
                setText(document.getElementById('saved-result'), error.message);
            });
        }
    }

