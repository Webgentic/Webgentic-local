    /* In this part: Usage, the owner's notes for the AI, and example requests. */
    /*
     * Usage added up: tokens for the last day, 7 days and 30 days, from the CLI's own numbers.
     * The owner also sees everyone's. A plain table, so a screen reader reads it row by row.
     */
    function loadUsage() {
        var box = document.getElementById('usage-box');

        if (!box) {
            return;
        }

        api('/api/usage').then(function (data) {
            box.textContent = '';
            var spans = [['day', 'Last 24 hours'], ['week', 'Last 7 days'], ['month', 'Last 30 days']];
            var table = el('table', 'usage-table');
            var head = el('tr');
            ['', 'Requests', 'Tokens', 'Of those, cached'].forEach(function (name, index) {
                // The token columns are for Detailed view; Simple counts requests.
                var cell = el('th', (index ? 'num' : '') + (index >= 2 ? ' detail-only' : ''), name);
                cell.scope = 'col';
                head.appendChild(cell);
            });
            var thead = el('thead');
            thead.appendChild(head);
            table.appendChild(thead);
            var tbody = el('tbody');

            spans.forEach(function (span) {
                var mine = data.mine[span[0]];
                var row = el('tr');
                var name = el('th', null, span[1]);
                name.scope = 'row';
                row.appendChild(name);
                row.appendChild(el('td', 'num', String(mine.requests)));
                var tokens = el('td', 'num detail-only', tokenWords(mine.tokens));

                if (mine.priced) {
                    tokens.title = 'About $' + mine.cost.toFixed(2) + ' at API prices. On a subscription you pay the plan, not this.';
                }

                row.appendChild(tokens);
                row.appendChild(el('td', 'num detail-only', tokenWords(mine.cached)));
                tbody.appendChild(row);
            });

            table.appendChild(tbody);
            box.appendChild(table);

            if (!data.mine.month.requests) {
                box.appendChild(el('p', 'field-note', 'No requests in the last 30 days.'));
            }

            // The owner also sees the whole install.
            if (data.everyone) {
                var all = data.everyone.month;
                var everyone = el('p', 'field-note', 'Everyone using Webgentic on this site, last 30 days: '
                    + all.requests + (all.requests === 1 ? ' request' : ' requests'));
                everyone.appendChild(el('span', 'detail-only', ', ' + tokenWords(all.tokens) + ' tokens'));
                everyone.appendChild(document.createTextNode('.'));
                box.appendChild(everyone);
            }
        }).catch(function (error) {
            setText(box, error.message);
        });
    }

    if (notesBox) {
        notesBox.addEventListener('input', function () {
            countNotes();
            setText(settingsSaved, '');
        });
        // The owner's settings save by themselves: a choice at once, words when the box is left.
        // One save at a time; a change made meanwhile is saved straight after.
        var saving = false;
        var saveAgain = false;

        var saveSettings = function () {
            if (!isOwner) {
                return;
            }

            if (notesBox.value.length > notesMax) {
                setText(settingsSaved, 'Not saved: the notes are too long.');

                return;
            }

            if (saving) {
                saveAgain = true;

                return;
            }

            saving = true;
            setText(settingsSaved, 'Saving.');
            var carried = {};
            Object.keys(unsavedFields).forEach(function (id) { carried[id] = unsavedFields[id]; });
            api('/api/settings', {
                method: 'POST',
                body: {
                    model: modelSelect.value,
                    notes: notesBox.value,
                    check_paths: pathsBox ? pathsBox.value : '',
                    publish_paused: pausedBox ? pausedBox.checked : false,
                    pause_reason: reasonBox ? reasonBox.value : '',
                    daily_limit: limitBox ? (limitBox.value.trim() || '0') : '0',
                    default_view: defaultViewSelect ? defaultViewSelect.value : 'simple'
                }
            }).then(function (data) {
                Object.keys(carried).forEach(function (id) {
                    if (unsavedFields[id] === carried[id]) {
                        delete unsavedFields[id];
                    }
                });

                // A field changed while this save was on its way is saved next: putting this
                // reply's older values back into the fields would save them again instead.
                if (!saveAgain) {
                    showSettings(data);
                }

                setText(settingsSaved, 'Saved. Used from your next request.');
            }).catch(function (error) {
                setText(settingsSaved, 'Not saved: ' + error.message);
            }).then(function () {
                saving = false;

                if (saveAgain) {
                    saveAgain = false;
                    saveSettings();
                }
            });
        };

        [modelSelect, notesBox, pathsBox, pausedBox, reasonBox, limitBox, defaultViewSelect].forEach(function (field) {
            if (field) {
                var touched = function () {
                    unsavedFields[field.id] = (unsavedFields[field.id] || 0) + 1;
                };

                field.addEventListener('input', touched);
                field.addEventListener('change', function () {
                    touched();
                    saveSettings();
                });
            }
        });

        // The page the drawer is open on, added to the pages to check in one press.
        if (addThisPage && pathsBox) {
            addThisPage.addEventListener('click', function () {
                var path = '';

                try {
                    path = new URL(pageContext && pageContext.url ? pageContext.url : '').pathname;
                } catch (e) {
                    path = '';
                }

                var lines = pathsBox.value.split(/\r?\n/).map(function (line) { return line.trim(); })
                    .filter(function (line) { return line !== ''; });

                if (!path) {
                    setText(settingsSaved, 'Open Webgentic on one of your pages first.');
                } else if (lines.indexOf(path) !== -1) {
                    setText(settingsSaved, path + ' is already in the list.');
                } else if (lines.length >= 5) {
                    setText(settingsSaved, 'The list is full: 5 pages at most. Take one out first.');
                } else {
                    lines.push(path);
                    pathsBox.value = lines.join('\n');
                    unsavedFields[pathsBox.id] = (unsavedFields[pathsBox.id] || 0) + 1;
                    saveSettings();
                }
            });
        }
    }

    /*
     * Requests to start from, for the kind of site this is. When the drawer is open on one of
     * the site's pages, the first one is about that page. A tap fills the message box and does
     * not send, so the person can change the words first.
     */
    // What the start screen offers is improve.js's to draw: what is most worth doing, and the checks.
    function renderExamples() {
        siteHooks.forEach(function (hook) {
            if (hook.onExamples) {
                hook.onExamples(document.getElementById('examples'));
            }
        });
    }

    renderExamples();

    // Not while a step is made by itself and a draft is open: the person is reading that.
    function scrollToEnd() {
        if (stepAlone && readingDraft()) {
            return;
        }

        scroller.scrollTop = scroller.scrollHeight;
    }

    // One main action per screen: while a plan or a change waits for the owner, its button is
    // the primary action and Send steps down to grey.
    function setReviewWaiting(waiting) {
        reviewWaiting = waiting;
        sendButton.classList.toggle('waiting', waiting);
    }

