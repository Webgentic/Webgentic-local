    /* In this part: Saved requests, the people who may use this install, connected AI apps and shortcuts. */
    function renderSaved(data) {
        var list = document.getElementById('saved-list');
        var saved = data.saved || [];
        list.textContent = '';
        document.getElementById('saved-empty').hidden = saved.length > 0;
        // The Saved tool shows once there is something saved; until then it is in Improve.
        savedButton.hidden = saved.length === 0;

        saved.forEach(function (entry) {
            var item = el('li', 'saved-item');
            var use = button(entry.title, 'saved-use', function () {
                prompt.value = entry.body;
                setSavedMenu(false);
                fitPrompt();
                refreshSend();
                prompt.focus();
                fillInParts();
            });
            use.className = 'saved-use';
            use.title = entry.body.slice(0, 300);
            item.appendChild(use);
            // Send it as it is, in one press (choosing the name fills the box to change it first).
            var sendNow = button('Send', 'quiet', function () {
                prompt.value = entry.body;
                setSavedMenu(false);
                fitPrompt();
                refreshSend();
                prompt.focus();

                // A request with [parts] to fill in is not sent with the brackets: it waits in the
                // box, its first part chosen to type over.
                if (fillInParts()) {
                    return;
                }

                if (composer.requestSubmit) {
                    composer.requestSubmit();
                } else {
                    composer.dispatchEvent(new Event('submit', { cancelable: true }));
                }
            });
            sendNow.classList.add('saved-send');
            sendNow.setAttribute('aria-label', 'Send “' + entry.title + '” now');
            item.appendChild(sendNow);
            // New words for it, in its place: Enter or Save keeps them, Esc or Cancel leaves it.
            var edit = button('', 'icon-btn saved-edit', function () {
                var form = el('form', 'saved-edit-form');
                form.noValidate = true;
                var box = el('textarea', 'text-input saved-edit-input');
                box.rows = 3;
                box.value = entry.body;
                box.setAttribute('aria-label', 'The words of “' + entry.title + '”');
                form.appendChild(box);
                var problem = el('p', 'field-note bad');
                problem.hidden = true;
                form.appendChild(problem);
                var row = el('div', 'saved-edit-actions');
                var keep = button('Save', 'primary');
                keep.type = 'submit';
                row.appendChild(keep);
                var leave = button('Cancel', '', function () {
                    form.remove();
                    item.classList.remove('editing');
                    edit.focus();
                });
                row.appendChild(leave);
                form.appendChild(row);
                form.addEventListener('submit', function (event) {
                    event.preventDefault();

                    // The same words: nothing to save, the box just closes.
                    if (box.value.trim() === String(entry.body).trim()) {
                        leave.click();

                        return;
                    }

                    // No words: said here, at once, and the old words are one Esc away.
                    if (box.value.trim() === '') {
                        problem.hidden = false;
                        setText(problem, 'Type the words of the request, or press Cancel to keep them as they were.');
                        box.setAttribute('aria-invalid', 'true');
                        box.focus();

                        return;
                    }

                    keep.disabled = true;
                    api('/api/saved/' + entry.id, { method: 'POST', body: { body: box.value } }).then(function (next) {
                        renderSaved(next);
                        setText(document.getElementById('saved-result'), 'Saved the new words.');
                        var again = document.querySelector('#saved-list .saved-use');
                        savedButton.focus();

                        if (again) {
                            again.focus();
                        }
                    }).catch(function (error) {
                        keep.disabled = false;
                        problem.hidden = false;
                        setText(problem, error.message);
                        box.focus();
                    });
                });
                // The box grows with the words, so a long request is read without scrolling it.
                var fit = function () {
                    box.style.height = 'auto';
                    box.style.height = Math.min(box.scrollHeight + 2, 200) + 'px';
                };
                box.addEventListener('input', function () {
                    box.removeAttribute('aria-invalid');
                    problem.hidden = true;
                    fit();
                });
                box.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                        event.preventDefault();
                        form.requestSubmit();
                    } else if (event.key === 'Escape') {
                        event.preventDefault();
                        event.stopPropagation();
                        leave.click();
                    }
                });
                item.classList.add('editing');
                item.appendChild(form);
                fit();
                box.focus();
                box.setSelectionRange(box.value.length, box.value.length);
            }, 'pencil');
            edit.className = 'icon-btn saved-edit';
            edit.setAttribute('aria-label', 'Edit “' + entry.title + '”');
            edit.title = 'Edit';
            item.appendChild(edit);
            var remove = button('', 'icon-btn saved-delete', function () {
                api('/api/saved/' + entry.id, { method: 'DELETE', body: {} }).then(function (next) {
                    renderSaved(next);
                    var result = document.getElementById('saved-result');
                    setText(result, 'Deleted “' + entry.title + '”. ');
                    // A slip of the finger is put right in one press.
                    var undoDelete = button('Undo', 'link-btn', function () {
                        undoDelete.disabled = true;
                        api('/api/saved', { method: 'POST', body: { body: entry.body } }).then(function (back) {
                            renderSaved(back);
                            setText(result, 'Put back “' + entry.title + '”.');
                            savedButton.focus();
                        }).catch(function (error) {
                            setText(result, error.message);
                        });
                    });
                    undoDelete.className = 'link-btn saved-undo';
                    result.appendChild(undoDelete);
                    undoDelete.focus();
                }).catch(function (error) {
                    setText(document.getElementById('saved-result'), error.message);
                });
            }, 'trash');
            remove.className = 'icon-btn saved-delete';
            remove.setAttribute('aria-label', 'Delete “' + entry.title + '”');
            remove.title = 'Delete';
            item.appendChild(remove);
            list.appendChild(item);
        });

        // The words in the box are saved already: say so, rather than offer to save them again.
        var typed = prompt.value.trim();
        var addButton = document.getElementById('saved-add');
        var addWords = document.querySelector('#saved-add .menu-row-left span:last-child');
        var already = !!typed && saved.some(function (entry) { return entry.body === typed; });

        if (addButton) {
            addButton.disabled = already;
        }

        if (addWords && typed) {
            setText(addWords, already ? '“' + firstSentence(typed, 40) + '” is saved already' : 'Save “' + firstSentence(typed, 40) + '”');
        }
    }

    if (savedButton && savedMenu) {
        savedButton.addEventListener('click', function () {
            setSavedMenu(savedMenu.hidden);
        });
        signedIn.then(function () {
            return api('/api/saved');
        }).then(function (data) {
            savedButton.hidden = !(data.saved || []).length;
        }).catch(function () {});

        document.getElementById('saved-add').addEventListener('click', function () {
            var words = prompt.value.trim();
            var result = document.getElementById('saved-result');

            if (!words) {
                setText(result, 'Type the request in the message box first, then save it here.');

                return;
            }

            api('/api/saved', { method: 'POST', body: { body: words } }).then(function (data) {
                renderSaved(data);
                setText(result, 'Saved. Choose it to fill the message box, or press Send.');
            }).catch(function (error) {
                setText(result, error.message);
            });
        });

        document.addEventListener('click', function (event) {
            // A button that removed itself (Cancel in an edit) was inside the list: not a click outside.
            if (!savedMenu.hidden && event.target.isConnected && !savedMenu.contains(event.target) && !savedButton.contains(event.target)) {
                setSavedMenu(false);
            }
        });

        savedMenu.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                setSavedMenu(false);
                savedButton.focus();
            }
        });
    }

    /*
     * People, for the owner (Settings, Sign-ins and AI apps): everyone who can use Webgentic here, with their
     * requests and published changes in the last 7 days. Loaded when the fold opens.
     */

    function loadPeople() {
        var box = document.getElementById('people-box');

        if (!box || !isOwner) {
            return;
        }

        api('/api/people').then(function (data) {
            box.textContent = '';
            var table = el('table', 'usage-table people-table');
            var head = el('thead');
            var headRow = el('tr');
            ['Person', 'Requests', 'Published', 'Drafts'].forEach(function (words, index) {
                var cell = el('th', index >= 1 ? 'num' : null, words);
                cell.scope = 'col';
                headRow.appendChild(cell);
            });
            head.appendChild(headRow);
            table.appendChild(head);
            var body = el('tbody');

            (data.people || []).forEach(function (person) {
                var row = el('tr');
                var who = el('th');
                who.scope = 'row';
                who.appendChild(el('span', 'person-name', person.display_name || person.email));

                if (person.display_name && person.display_name !== person.email) {
                    who.appendChild(el('span', 'person-mail', person.email));
                }

                if (person.is_owner) {
                    who.appendChild(el('span', 'person-mail', 'Owner'));
                } else if (person.source === 'cms') {
                    who.appendChild(el('span', 'person-mail', 'Signs in through the site'));
                }

                who.appendChild(el('span', 'person-mail', person.last_request_at
                    ? 'Last request ' + when(person.last_request_at).replace(/^Today, /, 'today at ')
                    : 'No requests yet'));
                row.appendChild(who);
                row.appendChild(el('td', 'num', String(person.requests_week)));
                row.appendChild(el('td', 'num', String(person.published_week)));
                row.appendChild(el('td', 'num' + (person.waiting ? ' st-accent' : ''), String(person.waiting || 0)));
                body.appendChild(row);
            });

            table.appendChild(body);
            box.appendChild(table);
            box.appendChild(el('p', 'field-note', Number(data.daily_limit) > 0
                ? 'Each person can send ' + data.daily_limit + (Number(data.daily_limit) === 1 ? ' request' : ' requests') + ' a day. You have no limit.'
                : 'No daily limit is set. You can set one under “The AI, publishing and limits”.'));
        }).catch(function (error) {
            setText(box, error.message);
        });
    }

    // Copy, beside each command that adds a person: the whole command as the server wrote it.
    Array.prototype.forEach.call(document.querySelectorAll('[data-copy-code]'), function (press) {
        press.addEventListener('click', function () {
            copyText(press.parentNode.querySelector('code').textContent).then(function () {
                copied(press);
            }, function () {});
        });
    });

    /*
     * Connect an AI app (Settings, More): keys for Claude Code, Cursor and other MCP clients.
     * A key is shown once, with the command that connects Claude Code; the list names each key
     * by its name and last four characters, never the key.
     */
    var mcpSection = document.getElementById('mcp-section');
    var mcpCan = 'read';
    var mcpEndpoint = '';

    function mcpAddress() {
        return mcpEndpoint || (window.location.origin + base + '/mcp');
    }

    function loadMcpKeys() {
        if (!mcpSection) {
            return;
        }

        api('/api/mcp-keys').then(function (data) {
            mcpEndpoint = data.endpoint || '';
            mcpSection.hidden = data.enabled === false;
            var list = document.getElementById('mcp-keys');
            list.textContent = '';
            list.hidden = !(data.keys || []).length;

            (data.keys || []).forEach(function (key) {
                var row = el('li', 'mcp-key-row');
                var words = el('div', 'mcp-key-words');
                words.appendChild(el('span', 'person-name', key.name + ' (…' + key.hint + ')'));
                words.appendChild(el('span', 'person-mail', (key.can === 'propose' ? 'Looks and suggests changes' : 'Looks only')
                    + (key.mine ? '' : ', ' + key.who)
                    + ', ' + (key.last_used_at ? 'last used ' + when(key.last_used_at).replace(/^Today, /, 'today at ') : 'not used yet')));
                row.appendChild(words);
                var remove = el('button', 'quiet-btn', 'Remove');
                remove.type = 'button';
                remove.setAttribute('aria-label', 'Remove the key ' + key.name);
                remove.addEventListener('click', function () {
                    remove.disabled = true;
                    api('/api/mcp-keys/' + key.id, { method: 'DELETE', body: {} }).then(function () {
                        setText(document.getElementById('mcp-result'), 'Removed "' + key.name + '". An app using it can no longer connect.');
                        loadMcpKeys();
                    }).catch(function (error) {
                        remove.disabled = false;
                        setText(document.getElementById('mcp-result'), 'Not removed: ' + error.message);
                    });
                });
                row.appendChild(remove);
                list.appendChild(row);
            });
        }).catch(function () {
            mcpSection.hidden = true;
        });
    }

    if (mcpSection) {
        Array.prototype.forEach.call(mcpSection.querySelectorAll('[data-mcp-can]'), function (button) {
            button.addEventListener('click', function () {
                mcpCan = button.getAttribute('data-mcp-can');
                Array.prototype.forEach.call(mcpSection.querySelectorAll('[data-mcp-can]'), function (other) {
                    other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
                });
            });
        });

        document.getElementById('mcp-make').addEventListener('click', function () {
            var nameBox = document.getElementById('mcp-name');
            var result = document.getElementById('mcp-result');
            var name = nameBox.value.trim();

            if (!name) {
                setText(result, 'Name the app or computer first, such as AI app on my laptop.');
                nameBox.focus();

                return;
            }

            var make = document.getElementById('mcp-make');
            make.disabled = true;
            setText(result, 'Making the key.');
            api('/api/mcp-keys', { method: 'POST', body: { name: name, can: mcpCan } }).then(function (made) {
                mcpEndpoint = made.endpoint || mcpEndpoint;
                document.getElementById('mcp-key').value = made.key;
                document.getElementById('mcp-command').value = 'claude mcp add --transport http webgentic ' + mcpAddress()
                    + ' --header "Authorization: Bearer ' + made.key + '"';
                setText(document.getElementById('mcp-endpoint'), mcpAddress());
                document.getElementById('mcp-new').hidden = false;
                nameBox.value = '';
                setText(result, 'Key made for "' + made.name + '". Copy it now: it is not shown again.');
                document.getElementById('mcp-copy-command').focus();
                loadMcpKeys();
            }).catch(function (error) {
                setText(result, 'Not made: ' + error.message);
            }).then(function () {
                make.disabled = false;
            });
        });

        [['mcp-copy-key', 'mcp-key', 'The key'], ['mcp-copy-command', 'mcp-command', 'The command']].forEach(function (pair) {
            document.getElementById(pair[0]).addEventListener('click', function () {
                copyText(document.getElementById(pair[1]).value).then(function () {
                    setText(document.getElementById('mcp-result'), pair[2] + ' is copied.');
                }).catch(function () {});
            });
        });
    }

    // The list is a sheet over whatever is open (tools.js), so closing it goes back to that.
    function showShortcuts() {
        // Reached from the Menu with the keyboard, the Menu would stay open under the list.
        if (!accountMenu.hidden) {
            setMenu(false);
            accountButton.focus();
        }

        siteHooks.forEach(function (hook) {
            if (hook.onKeys) {
                hook.onKeys();
            }
        });
    }

    // The short explanations that step aside after a few visits (History's intro, the preview's
    // caption) come back.
    var tipsAgain = document.getElementById('tips-again');

    if (tipsAgain) {
        tipsAgain.addEventListener('click', function () {
            setPref('history-visits', null);
            setPref('previews', null);
            setText(document.getElementById('tips-again-result'), 'Done. The tips show again where they apply.');
        });
    }

    // Each part of Settings is a fold, closed until its name is pressed. People and the keys
    // of AI apps are read when their fold opens.
    [['usage-section', function () { if (!document.getElementById('people-section').hidden) { loadPeople(); } }], ['sign-ins', function () { loadMcpKeys(); }]].forEach(function (pair) {
        var fold = document.getElementById(pair[0]);

        if (fold) {
            fold.addEventListener('toggle', function () {
                if (fold.open) {
                    pair[1]();
                }
            });
        }
    });

    function loadSettings() {
        if (!modelSelect) {
            return;
        }

        api('/api/settings').then(showSettings).catch(function () {
            setText(settingsSaved, 'The settings could not be read. Reload to try again.');
        });
        loadUsage();
        // "Connect an AI app" shows once its list is read (and stays away where the owner switched it off).
        loadMcpKeys();
    }

