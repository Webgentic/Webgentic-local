    /* In this part: The review of a waiting change. One function, so it is one part. */
    /*
     * The review of a waiting change, as one card at the end of the conversation: its title,
     * "Not live yet", what the checks found, the preview on the page, the files (folded until
     * opened), and at the foot the one main button. A change that fails a check offers "Ask
     * Claude to fix it" as the main button instead, and Approve sits on its own line, switched
     * off, with the reason beside it.
     *
     * `arrived`: this draft was made a moment ago, so its card moves in once; 'next' or 'back' when
     * a person went to it that way. Any other draft that was already waiting is there without a
     * movement.
     */
    function openReview(changeId, arrived) {
        return api('/api/changes/' + changeId).then(function (data) {
            markArrival(changeId, arrived, data.change && data.change.status);
            reviewPanel.textContent = '';
            reviewPanel.hidden = false;
            welcome.hidden = true;
            previewBox = null;
            previewSlot = null;

            // A proposal the server refused (a secret in the diff, or no file it was allowed
            // to change) has no diff to show, so show the reason instead.
            if (data.change && data.change.status !== 'proposed') {
                var title = el('h2', 'card-title', 'This change is not waiting for review');
                title.id = 'review-title';
                reviewPanel.appendChild(title);
                reviewPanel.appendChild(el('p', 'card-desc', data.change.refused_reason || ('This change is ' + changeState(data.change)[0].toLowerCase() + '.')));
                setReviewWaiting(false);
                reviewChangeId = 0;

                // Decided somewhere else while the list here was older: the way on to the next one.
                if (changeOfJob(changeId)) {
                    Promise.all([loadChanges(), refreshJob()]).then(function () {
                        var next = walkOn(changeId) && nextWaitingButton(changeId);

                        if (next && title.isConnected) {
                            var row = el('div', 'card-actions');
                            row.appendChild(next);
                            reviewPanel.appendChild(row);
                        }
                    }).catch(function () { /* the list of steps still leads to them */ });
                }

                return;
            }

            var change = data.change || {};
            var diffs = data.diffs || [];
            var checks = change.checks || [];
            var failed = checks.filter(function (check) { return check.status === 'failed'; });
            // What it does in plain words, one line each: what a person reads first.
            var items = change.items || [];
            // The files of the change that could be a new picture.
            var pictureFiles = diffs.filter(function (diff) { return diff.is_binary && diff.operation !== 'delete'; }).map(function (diff) { return diff.path; });
            reviewHasCode = items.some(function (item) { return item.code; });
            reviewItems = items.length;
            reviewChangeId = changeId;
            reviewNewPages = (data.content || []).filter(function (page) { return page['new'] && /^https?:\/\//.test(page.url); });
            reviewOnlyNew = reviewNewPages.length > 0 && reviewNewPages.length === diffs.length;
            reviewTitleWords = String(change.title || '');
            setTitle();

            var heading = el('h2', 'card-title', change.title || 'Review before it goes live');
            heading.id = 'review-title';
            reviewPanel.appendChild(heading);

            // The header above already says these words in full: say them once. A title the
            // header cuts short stays, so the whole of it can be read here.
            if (headerTitle && change.title && headerTitle.textContent.trim() === String(change.title).trim()
                && headerTitle.scrollWidth <= headerTitle.clientWidth && headerTitle.scrollHeight <= headerTitle.clientHeight + 1) {
                heading.classList.add('sr-only');
            }

            // The header says "Private draft". This line is left for what Detailed view adds
            // (the files, what was checked) and for "2 of 3" when more than one draft waits.
            var status = el('p', 'status-row');
            var fileWords = changedWords(diffs.map(function (diff) {
                return diff.label ? 'page:' + diff.label : diff.path;
            })).replace(/ changed$/, '').replace(/^the page content$/, 'The page content') + '.';

            status.appendChild(el('span', 'st-muted detail-only', fileWords));
            reviewPanel.appendChild(status);

            // A part may draw under that line (checks.js): it fills the slot, and an empty slot
            // is not added. `seen` is for a picture of the draft, above everything that is said of it.
            var reviewSlot = el('div', 'review-slot');
            var seenSlot = el('div', 'review-seen');
            reviewPanel.appendChild(seenSlot);
            siteHooks.forEach(function (hook) {
                if (hook.onReview) {
                    hook.onReview({ id: changeId, change: change, diffs: diffs, checks: checks, failed: failed, slot: reviewSlot, seen: seenSlot });
                }
            });

            if (reviewSlot.childNodes.length) {
                reviewPanel.appendChild(reviewSlot);
            }

            // A suggestion from an AI app connected over MCP: say which one, by the name its key
            // was given, so it is not mistaken for something this person asked for.
            var fromApp = /^Suggested by an AI app over MCP \(key "(.*)"\)\.$/.exec(String(change.plan || ''));

            if (fromApp) {
                reviewPanel.appendChild(el('p', 'review-from st-muted', 'Suggested by ' + fromApp[1] + ', an AI app connected to this site.'));
            }

            // A draft made from the demo's recordings is not passed off as the AI's.
            if (change.recorded === 1) {
                reviewPanel.appendChild(el('p', 'review-from st-muted recorded-answer', RECORDED_ANSWER));
            }

            reviewNotices(change).forEach(function (node) { reviewPanel.appendChild(node); });
            var plannedFile = smallPlanFile(change.plan);
            var beyond = plannedFile ? beyondSmall(plannedFile, diffs) : '';

            if (beyond) {
                var bigger = el('p', 'st-warn', 'Bigger than planned. ' + beyond + ' Look through it before you publish.');
                bigger.id = 'review-bigger';
                reviewPanel.appendChild(bigger);
            }

            // More than one waits: "2 of 3" with an arrow either side, at the end of the status
            // line. Filled again whenever the list of changes is read.
            reviewStep = el('span', 'review-step');
            reviewStep.hidden = true;
            status.appendChild(reviewStep);
            var walkRow = changeOfJob(changeId);
            remember('walk-at', walkRow ? walkRow.id : null);
            renderReviewStep();

            // A draft made a moment ago is not in the list of steps yet: read it again.
            if (job && !walkRow) {
                refreshJob().then(function () {
                    if (reviewChangeId === changeId && changeOfJob(changeId)) {
                        remember('walk-at', changeOfJob(changeId).id);
                        renderReviewStep();
                    }

                    drawPageLine();
                });
            }

            reviewPanel.appendChild(overlapNotice(changeId));

            // Which page the draft is for, when that is another one than this. A draft of a job says
            // its own page: the page the job was asked on is another one for most of them.
            var pageSlot = el('div', 'review-page-slot');
            pageSlot.hidden = true;
            reviewPanel.appendChild(pageSlot);

            function drawPageLine() {
                var row = changeOfJob(changeId);
                var own = row && row.page ? String(row.page) : '';
                var asked = data.page && data.page.path ? data.page : null;
                var path = own || (asked ? asked.path : '');
                pageSlot.textContent = '';
                pageSlot.hidden = true;

                if (!path || reviewOnlyNew || (own ? !onAnotherPage(own) : path === herePath())) {
                    return;
                }

                var ownName = own === '/' ? 'the home page' : own;
                // Two pages can share a title (one header for the whole site): then the address
                // tells them apart.
                var sameTitle = !own && !!asked.title && !!pageContext && pageContext.title === asked.title;
                var line = el('p', 'review-page st-muted');
                line.appendChild(el('span', null, (own ? 'This one is for ' + ownName : 'Asked on ' + (viewLevel() === 'detailed' || !asked.title ? path
                    : asked.title + (sameTitle ? ' (' + path + ')' : '')))
                    + (beside() ? '. To see it there, open that page.' : '.')));

                if (beside()) {
                    var goThere = button('Open that page', '', function () {
                        opening(goThere);
                        toPage('open-page', { path: path });
                    });
                    goThere.classList.add('review-open-page');
                    goThere.setAttribute('aria-label', own ? 'Open ' + ownName + ', which this draft is for'
                        : 'Open ' + (asked.title || path) + ', where this was asked');
                    line.appendChild(goThere);
                }

                pageSlot.appendChild(line);
                pageSlot.classList.toggle('of-job', own !== '' && walkOf(job.changes, changeId) !== null);
                fitPageLine();
            }

            if (!job || walkRow) {
                drawPageLine();
            }

            // A few lines to paste into an email or a chat: what it is, what it does, the old and
            // the new words, the files, what the checks said, and the link to read it. No code.
            // What was checked is the card's own line (checks.js), so it is read when Copy is pressed.
            var summaryWords = function () {
                var line = document.querySelector('#review .checked-words');

                return [
                    (change.title || 'A change to the website') + ' (waiting for review, not live yet)',
                    change.recorded === 1 ? RECORDED_ANSWER + '.' : '',
                    change.summary ? String(change.summary).replace(/`/g, '') : '',
                    items.length ? 'In this change:\n' + items.map(function (item, index) {
                        return (index + 1) + '. ' + item.text + (item.code ? ' (shows once published)' : '');
                    }).join('\n') : '',
                    data.page && data.page.path ? 'Asked on: ' + (data.page.title ? data.page.title + ' (' + data.page.path + ')' : data.page.path) : '',
                    window.WebgenticWords.wasAndNow(diffs, visibleWords),
                    'Files: ' + diffs.map(function (d) { return d.path; }).join(', '),
                    failed.length ? 'Checks: ' + failed.length + ' failed.' : line ? line.textContent + '.' : '',
                    'To read it: ' + changeLink(changeId) + ' (sign in first)'
                ].filter(Boolean).join('\n');
            };
            var copySummary = button('Copy a summary', 'quiet', function () {
                copyText(summaryWords()).then(function () {
                    copied(copySummary, 'Summary copied');
                }, function () {
                    relabel(copySummary, 'Not copied');
                });
                window.setTimeout(function () { relabel(copySummary, 'Copy a summary'); }, 2000);
            }, 'copy');
            copySummary.id = 'copy-summary';
            copySummary.title = 'Copy what this change does, the old and the new words, and a link to it, to send to someone';

            // One Copy button: what to copy is a short list under it (a summary, a link, the
            // words, a ticket, and in Detailed view the patch), not a row of copy buttons spread
            // over the review. A copy closes the list and the button says what was copied.
            var copyWrap = el('div', 'copy-wrap');
            var copyList = el('div', 'copy-list');
            copyList.id = 'review-copy-list';
            copyList.hidden = true;
            copyList.setAttribute('role', 'group');
            copyList.setAttribute('aria-label', 'More for this change');
            var copyToggle = button('More', '', function () {
                setCopyList(copyList.hidden);
            }, 'more');
            copyToggle.classList.add('review-copy');
            copyToggle.setAttribute('aria-expanded', 'false');
            copyToggle.setAttribute('aria-controls', 'review-copy-list');
            copyToggle.setAttribute('aria-keyshortcuts', 'C');
            copyToggle.title = 'Publish later, name and note, copy (C)';
            var closeCopyOutside = function (event) {
                if (!copyWrap.contains(event.target)) {
                    setCopyList(false);
                }
            };
            // Up from the bar or down from it, whichever has more room, and no taller than that room.
            var placeCopyList = function () {
                var box = copyWrap.parentElement;

                while (box && box !== document.body && !/auto|scroll/.test(window.getComputedStyle(box).overflowY)) {
                    box = box.parentElement;
                }

                var edge = (box || document.body).getBoundingClientRect();
                var bar = copyToggle.getBoundingClientRect();
                var above = bar.top - Math.max(edge.top, 0) - 12;
                var below = Math.min(edge.bottom, window.innerHeight) - bar.bottom - 12;
                var down = below > above;
                copyList.classList.toggle('opens-down', down);
                copyList.style.maxHeight = Math.max(140, Math.min(420, down ? below : above)) + 'px';
            };
            var setCopyList = function (open, focusBack) {
                copyList.hidden = !open;
                copyToggle.setAttribute('aria-expanded', String(open));
                document.removeEventListener('click', closeCopyOutside, true);

                if (open) {
                    document.addEventListener('click', closeCopyOutside, true);
                    placeCopyList();
                    var firstItem = Array.prototype.filter.call(copyList.querySelectorAll('button'), function (item) {
                        return !item.hidden && item.checkVisibility();
                    })[0];

                    if (firstItem) {
                        firstItem.focus();
                    }
                } else if (focusBack) {
                    copyToggle.focus();
                }
            };
            copyWrap.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && !copyList.hidden) {
                    event.preventDefault();
                    event.stopPropagation();
                    setCopyList(false, true);
                }
            });
            new MutationObserver(function (records) {
                records.forEach(function (record) {
                    var item = record.target;

                    if (item.parentNode === copyList && item.classList.contains('just-copied') && !copyList.hidden) {
                        var said = item.textContent.trim();
                        window.setTimeout(function () {
                            setCopyList(false, copyList.contains(document.activeElement));
                            copied(copyToggle, said);
                        }, 600);
                    }
                });
            }).observe(copyList, { attributes: true, attributeFilter: ['class'], subtree: true });
            copyList.appendChild(copySummary);
            copyWrap.appendChild(copyToggle);
            copyWrap.appendChild(copyList);
            status.appendChild(copyWrap);
            // For a developer's ticket or pull request: the same facts in Markdown, with the
            // lines each file gains and loses, and the link back to this review.
            var asked = requestOf(changeId);
            var ticketWords = [
                '### ' + (change.title || 'A change to the website').replace(/\s+/g, ' '),
                'Change #' + changeId + ', waiting for review (not live yet).',
                asked ? 'Asked for: ' + asked.replace(/\s+/g, ' ').trim() : '',
                change.recorded === 1 ? RECORDED_ANSWER + '.' : '',
                change.summary ? String(change.summary).trim() : '',
                diffs.length ? 'Files:\n' + diffs.map(function (diff) {
                    return '- `' + (diff.label ? 'page: ' + diff.label : diff.path) + '`'
                        + (diff.is_binary || diff.label ? '' : ' (+' + Number(diff.lines_added || 0) + ' -' + Number(diff.lines_removed || 0) + ')');
                }).join('\n') : '',
                checks.length ? (failed.length ? 'Checks: ' + failed.length + ' failed.' : 'Checks: passed.') : '',
                'Review: ' + changeLink(changeId)
            ].filter(Boolean).join('\n\n');
            var copyTicket = button('Copy for a ticket', 'quiet', function () {
                copyText(ticketWords).then(function () {
                    copied(copyTicket, 'Ticket copied');
                }, function () {
                    relabel(copyTicket, 'Not copied');
                });
                window.setTimeout(function () { relabel(copyTicket, 'Copy for a ticket'); }, 2000);
            }, 'copy');
            // For a developer: Detailed view only.
            copyTicket.classList.add('copy-ticket', 'detail-only');
            copyTicket.title = 'The title, what was asked, the files and the link, in Markdown for a ticket or a pull request';
            copyList.appendChild(copyTicket);

            // The words it was asked with: to ask the same somewhere else, or to send on.
            if (asked) {
                var copyAsked = button('Copy what was asked', 'quiet', function () {
                    copyText(asked).then(function () {
                        copied(copyAsked, 'Request copied');
                    }, function () {
                        relabel(copyAsked, 'Not copied');
                    });
                    window.setTimeout(function () { relabel(copyAsked, 'Copy what was asked'); }, 2000);
                }, 'copy');
                copyAsked.classList.add('copy-asked', 'detail-only');
                copyAsked.title = 'The words this change was asked with';
                copyList.appendChild(copyAsked);
            }
            // A better name for it and a note for the record, here where it is read: one form, one Save. It
            // sits with the other tools for the change, so the bar that decides stays one row.
            var reviewRenameButton = button('Name and note', 'quiet', function () {
                var openRename = reviewPanel.querySelector('.rename-form');

                if (openRename) {
                    openRename.querySelector('input').select();

                    return;
                }

                var renameBox = renameChangeForm(change, copyToggle, null, showReviewNote);
                reviewRenameButton.setAttribute('aria-expanded', 'true');
                // Closed by Save, Cancel or Esc: the button says so again.
                new MutationObserver(function (records, observer) {
                    if (!renameBox.isConnected) {
                        reviewRenameButton.setAttribute('aria-expanded', 'false');
                        observer.disconnect();
                    }
                }).observe(reviewPanel, { childList: true });
                reviewPanel.insertBefore(renameBox, status.nextSibling);
                renameBox.scrollIntoView({ block: 'nearest' });
                var nameInput = renameBox.querySelector('input');
                nameInput.focus();
                nameInput.select();
            }, 'pencil');
            reviewRenameButton.classList.add('review-rename');
            reviewRenameButton.setAttribute('aria-expanded', 'false');
            reviewRenameButton.title = 'A name that is easier to find in History, and a note for your records, for example who agreed it (R)';
            reviewRenameButton.setAttribute('aria-keyshortcuts', 'R');

            // A change that cannot be published: the alert comes first.
            if (checks.length && failed.length) {
                reviewPanel.appendChild(renderChecks(checks, failed, /without (?:Claude|AI)/.test(String(change.plan || ''))));
            }

            // What is in it, in plain words, numbered as "Show what changed" counts on the page.
            if (items.length) {
                var itemsBox = el('div', 'review-items');
                itemsBox.appendChild(el('h3', 'items-head sr-only', 'In this change'));
                var itemList = el('ol', 'change-items');
                // A picture put in place of another is shown as the picture, below: its sentence
                // of file names is for Detailed view.
                var pictureOnly = (data.pictures || []).length === items.length
                    && items.every(function (item) { return /^The picture .+ becomes .+\.$/.test(String(item.text || '')); })
                    && data.pictures.every(function (picture) { return pictureFile(picture, pictureFiles) !== ''; });
                itemsBox.classList.toggle('detail-only', pictureOnly);
                itemsBox.classList.toggle('pictures-shown', pictureOnly);

                items.forEach(function (item) {
                    var row = el('li', 'change-item');
                    row.appendChild(itemWords(item));
                    itemList.appendChild(row);
                });

                itemsBox.appendChild(itemList);
                reviewPanel.appendChild(itemsBox);

                // What changed comes before what was checked, while both fit on one screen.
                if (items.length < 5 && !failed.length && reviewSlot.parentNode) {
                    reviewPanel.appendChild(reviewSlot);
                }
            }

            // New code that no preview runs is shown here, before anyone says yes to it.
            var added = reviewHasCode && change.status === 'proposed' ? addedCode(diffs, checks) : null;

            if (added) {
                reviewPanel.appendChild(added);
            }

            var wordsFold = newWordsFold(diffs);

            if (wordsFold) {
                reviewPanel.appendChild(wordsFold);
            }

            (data.pictures || []).forEach(function (picture, at) {
                reviewPanel.appendChild(pictureWords(changeId, picture, data.pictures.length > 1, function (said) {
                    // The person's own words made this draft, so Publish on this card means it.
                    if (said.print_before === change.print) {
                        change.print = said.print;
                    }

                    // The code and the checks below are of the version before; what is being written there stays.
                    if (!reviewPanel.querySelector('.diff-note, .diff-note-form, .picture-form')) {
                        openReview(changeId).then(function () {
                            var same = reviewPanel.querySelectorAll('.picture-words button')[at];

                            if (same) {
                                same.focus();
                            }
                        });
                    }
                }, pictureFiles));
            });

            if (data.pictures_open) {
                reviewPanel.appendChild(el('p', 'card-desc', 'This website could not keep the new picture private. Anybody who is given its address can open it before you publish.'));
            }

            // A change that cannot be published is not worth previewing.
            if (change.preview && !failed.length) {
                previewBox = el('div', 'preview-box');
                previewSlot = el('span', 'preview-slot');
                reviewPanel.appendChild(previewBox);
                renderPreviewControls();
            }

            if (checks.length && !failed.length) {
                var cautions = renderChecks(checks, failed, false);

                if (cautions.childNodes.length) {
                    reviewPanel.appendChild(cautions);
                }
            }

            // With a list in plain words, the code is folded under one line: open on demand in
            // Simple view, open already in Detailed. Without a list (a text fix, an edit on the
            // page) the diff is the only account of the change, so it stays as it was.
            var codeHost = reviewPanel;
            var codeFold = null;
            var codeBar = null;

            if (items.length && diffs.length) {
                codeFold = el('details', 'code-fold');
                codeFold.id = 'code-fold';
                codeFold.open = viewLevel() === 'detailed';
                var foldHead = el('summary', 'code-fold-head');
                foldHead.appendChild(icon('file'));
                foldHead.appendChild(el('span', null, 'The code (' + (diffs.length === 1 ? '1 file' : diffs.length + ' files') + ')'));
                codeFold.appendChild(foldHead);
                codeHost = el('div', 'code-fold-body');
                codeFold.appendChild(codeHost);
            }

            // Notes the reviewer leaves on lines of the diff. They go to Claude with "Ask for a
            // change to this", each with its file and line.
            var notes = [];
            var renderNotes = function () {};

            function addNote(where) {
                var existing = where.row.nextSibling && where.row.nextSibling.classList
                    && where.row.nextSibling.classList.contains('diff-note-form');

                if (existing) {
                    where.row.nextSibling.querySelector('textarea').focus();

                    return;
                }

                var form = el('form', 'diff-note-form');
                form.noValidate = true;
                var label = el('label', 'field-label', 'Note on line ' + where.line);
                var box = el('textarea', 'text-input');
                box.rows = 2;
                box.id = 'note-' + where.path.replace(/[^\w-]/g, '-') + '-' + where.sign + where.line;
                label.setAttribute('for', box.id);
                box.placeholder = 'For example: use the brand blue here';
                var row = el('div', 'revise-row');
                var save = button('Add note', 'btn-secondary');
                save.type = 'submit';
                var cancelNote = button('Cancel', 'quiet-btn', function () {
                    form.remove();
                    where.button.focus();
                });
                row.appendChild(save);
                row.appendChild(cancelNote);
                form.appendChild(label);
                form.appendChild(box);
                form.appendChild(row);
                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    var text = box.value.trim();

                    if (!text) {
                        box.setAttribute('aria-invalid', 'true');
                        box.focus();

                        return;
                    }

                    var note = { path: where.path, line: where.line, sign: where.sign, text: where.text, note: text };
                    notes.push(note);
                    var shown = el('div', 'diff-note');
                    // One block of words, so the label stays on the note's first line.
                    var noteWords = el('span', 'diff-note-text');
                    noteWords.appendChild(el('span', 'diff-note-label', 'Your note: '));
                    noteWords.appendChild(document.createTextNode(text));
                    shown.appendChild(noteWords);
                    var drop = button('Remove note', 'quiet-btn', function () {
                        var at = notes.indexOf(note);

                        if (at !== -1) {
                            notes.splice(at, 1);
                        }

                        shown.remove();
                        where.row.classList.remove('has-note');
                        renderNotes();
                        where.button.focus();
                    });
                    drop.setAttribute('aria-label', 'Remove the note on line ' + where.line);
                    // Sending is one press from the note: the form that sends them sits at the
                    // foot of the review, out of sight from here.
                    var sendNotes = button('Send the note to the AI', 'btn-secondary', function () {
                        var notesForm = reviewPanel.querySelector('.revise-form');

                        if (notesForm) {
                            notesForm.requestSubmit();
                        }
                    });
                    sendNotes.classList.add('send-notes');
                    sendNotes.title = 'Send your notes on lines to the AI. It makes a new version for you to review; nothing goes live.';
                    shown.appendChild(sendNotes);
                    shown.appendChild(drop);
                    note.shown = shown;
                    form.replaceWith(shown);
                    where.row.classList.add('has-note');
                    renderNotes();
                });
                box.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                        event.preventDefault();
                        form.requestSubmit();
                    } else if (event.key === 'Escape') {
                        event.stopPropagation();
                        form.remove();
                        where.button.focus();
                    }
                });
                where.row.after(form);
                box.focus();
            }

            // A version made through "Ask for a change": what is different from the one before.
            if (data.previous) {
                codeHost.appendChild(versionCompare(data.previous, diffs));
            }

            if (diffs.length) {
                var total = diffs.reduce(function (sum, diff) { return sum + diff.lines_added + diff.lines_removed; }, 0);
                var list = el('div', 'diff-list');
                list.setAttribute('aria-label', 'Files in this change');
                var fileNodes = [];

                diffs.forEach(function (diff) {
                    // Folded by default; one short file opens by itself, and every file in
                    // Detailed view.
                    var node = renderDiff(diff, viewLevel() === 'detailed' || (diffs.length === 1 && total <= 40), addNote);

                    // Detailed: the whole file as it will read once published, and as it read
                    // before, to open in an editor; the file's own patch. Page content has no
                    // file; a deleted file has only its before, an added one only its after.
                    if (!diff.label) {
                        var fileTools = el('div', 'diff-file-tools detail-only');
                        var name = diff.path.split('/').pop();

                        if (diff.operation !== 'delete') {
                            var whole = el('a', 'quiet-btn file-download');
                            whole.href = base + '/api/changes/' + changeId + '/file?path=' + encodeURIComponent(diff.path);
                            whole.setAttribute('download', name);
                            whole.appendChild(icon('download'));
                            whole.appendChild(el('span', null, 'Download the whole file'));
                            whole.title = 'The whole file as it will read once published, to open in an editor';
                            whole.setAttribute('aria-label', 'Download all of ' + diff.path + ' as it will read once published');
                            fileTools.appendChild(whole);
                        }

                        if (diff.operation !== 'add') {
                            var beforeFile = el('a', 'quiet-btn file-download-before');
                            beforeFile.href = base + '/api/changes/' + changeId + '/file?version=before&path=' + encodeURIComponent(diff.path);
                            beforeFile.setAttribute('download', name.replace(/(\.[^.]+)?$/, '.before$1'));
                            beforeFile.appendChild(icon('download'));
                            beforeFile.appendChild(el('span', null, 'Download as it was before'));
                            beforeFile.title = 'The whole file as it read before this change, to compare in an editor';
                            beforeFile.setAttribute('aria-label', 'Download all of ' + diff.path + ' as it read before this change');
                            fileTools.appendChild(beforeFile);
                        }

                        if (!diff.is_binary && diff.operation !== 'delete') {
                            var editOpen = button('Edit this file', 'quiet', function (event) {
                                var opener = event.currentTarget;
                                var open = node.querySelector('.edit-file-form');

                                if (open) {
                                    open.querySelector('textarea').focus();

                                    return;
                                }

                                node.appendChild(editFileForm(changeId, diff, opener));
                            }, 'pencil');
                            editOpen.setAttribute('aria-label', 'Edit ' + diff.path + ' by hand');
                            fileTools.appendChild(editOpen);
                        }

                        if (!diff.is_binary) {
                            var copyPatch = button('Copy this file\'s patch', 'quiet', function (event) {
                                var control = event.currentTarget;
                                fetch(base + '/api/changes/' + changeId + '/patch?path=' + encodeURIComponent(diff.path), { credentials: 'same-origin' })
                                    .then(function (response) {
                                        if (!response.ok) {
                                            throw new Error('not ok');
                                        }

                                        return response.text();
                                    })
                                    .then(copyText)
                                    .then(function () {
                                        copied(control, 'Patch copied');
                                    }, function () {
                                        relabel(control, 'Not copied');
                                    });
                                window.setTimeout(function () { relabel(control, 'Copy this file\'s patch'); }, 2000);
                            }, 'copy');
                            copyPatch.classList.add('copy-file-patch');
                            copyPatch.title = 'This file\'s changes in git\'s patch format, for git apply';
                            copyPatch.setAttribute('aria-label', 'Copy the patch of ' + diff.path);
                            fileTools.appendChild(copyPatch);
                        }

                        // Lines whose only change is spacing (indentation, a trailing space).
                        var spaceOnly = Number(node.getAttribute('data-space-only') || 0);

                        if (spaceOnly) {
                            var hideSpace = button('Hide spacing-only changes (' + spaceOnly + ')', 'quiet', function () {
                                var hidden = node.classList.toggle('hide-space');
                                hideSpace.setAttribute('aria-pressed', String(hidden));
                                setPref('hide-space', hidden ? '1' : '0');
                            });
                            hideSpace.classList.add('hide-space-btn');
                            hideSpace.setAttribute('aria-pressed', 'false');
                            hideSpace.title = 'Hide lines that differ only in spaces or tabs';

                            if (pref('hide-space') === '1') {
                                node.classList.add('hide-space');
                                hideSpace.setAttribute('aria-pressed', 'true');
                            }

                            fileTools.appendChild(hideSpace);
                        }

                        // Inside the open file, above its lines, in one menu: the file's row
                        // keeps room for its name.
                        if (node.copyPath) {
                            fileTools.insertBefore(node.copyPath, fileTools.firstChild);
                        }

                        var fileRow = el('div', 'file-menu-row detail-only');
                        var inEditor = diff.operation === 'delete' ? null : editorLink(diff);

                        if (inEditor) {
                            fileRow.appendChild(inEditor);
                        }

                        if (fileTools.childNodes.length) {
                            var fileMenu = el('details', 'file-menu');
                            var fileMenuOpen = el('summary', 'file-menu-open', 'Tools for this file');
                            fileMenuOpen.setAttribute('aria-label', 'Tools for ' + diff.path);
                            fileMenu.appendChild(fileMenuOpen);
                            fileMenu.appendChild(fileTools);
                            fileRow.appendChild(fileMenu);
                        }

                        if (fileRow.childNodes.length) {
                            node.insertBefore(fileRow, node.querySelector('.diff-code'));
                        }
                    }

                    fileNodes.push(node);
                    list.appendChild(node);
                });

                // A failed check marks its file: it opens, its row says so, and the line with
                // the mistake is outlined, so a person can see which file broke.
                failed.forEach(function (check) {
                    diffs.forEach(function (diff, index) {
                        if (diff.path !== check.path) {
                            return;
                        }

                        var node = fileNodes[index];
                        node.open = true;
                        node.classList.add('has-error');
                        var stats = node.querySelector('.diff-stats');
                        stats.insertBefore(el('span', 'diff-error st-err', 'Check failed' + (check.line ? ', line ' + check.line : '')), stats.firstChild);
                        var bad = check.line ? node.querySelector('.diff-line[data-new-line="' + Number(check.line) + '"]') : null;

                        if (bad) {
                            // The line with the mistake shows in Simple view too.
                            bad.classList.remove('far-context');
                        }

                        if (bad) {
                            bad.classList.add('error-line');
                            bad.title = String(check.message || 'The check found a mistake here');
                        }
                    });
                });

                if (diffs.length > 1) {
                    var contents = contentsBar(diffs, fileNodes);
                    contents.classList.add('detail-only');
                    codeHost.appendChild(contents);
                }

                // Detailed view: find, side by side, copy and download. Simple view keeps the
                // files and the buttons that decide.
                // A one-file change of a few lines is read at a glance: no find box, no fold.
                if (diffs.length > 1 || total > 30) {
                    var finder = findBar(list);
                    finder.classList.add('detail-only');
                    codeHost.appendChild(finder);
                }
                codeHost.appendChild(splitBar(list));
                // A text fix says so in its plan ("Text fix without AI"), which the review has to hand.
                var textFixPlan = /^Text fix without (AI|Claude)/.test(String((data.change || {}).plan || ''));
                codeBar = simpleCodeBar(list, textFixPlan);
                codeHost.appendChild(codeBar);
                var hints = reviewHints(list);

                if (hints) {
                    codeHost.appendChild(hints);
                }

                codeHost.appendChild(list);
                codeHost.appendChild(el('p', 'field-note diff-note-help detail-only', 'To leave a note for the AI on a line, press its line number.'));
                // For a developer: the same diff as a file, to read in an editor or keep.
                var tools = el('div', 'diff-tools detail-only');
                var copyHome = document.getElementById('review-copy-list');
                var patchCopy = copyPatchButton(changeId);
                patchCopy.classList.add('detail-only');
                (copyHome || tools).appendChild(patchCopy);

                // Every file's path at once, one per line, for a commit message or a ticket.
                if (diffs.length > 1) {
                    var allPaths = diffs.map(function (diff) { return diff.path; }).join('\n');
                    var copyPaths = button('Copy the file paths', 'quiet', function () {
                        copyText(allPaths).then(function () {
                            copied(copyPaths, 'Paths copied');
                        }, function () {
                            relabel(copyPaths, 'Could not copy');
                        });
                        window.setTimeout(function () { relabel(copyPaths, 'Copy the file paths'); }, 2000);
                    }, 'copy');
                    copyPaths.classList.add('copy-paths', 'detail-only');
                    (copyHome || tools).appendChild(copyPaths);
                }
                tools.appendChild(patchLink(changeId, 'Download as a patch', 'quiet-btn'));
                tools.appendChild(receiptLink(changeId, 'Download a receipt', 'quiet-btn'));
                codeHost.appendChild(tools);
            }

            // With more than one file, the reviewer may leave some out. The server publishes only
            // the ticked ones and runs the checks on exactly those.
            var choose = null;

            if (diffs.length > 1 && !failed.length) {
                var chooseOpen = button('Publish only some files', 'quiet', function () {
                    chooseOpen.hidden = true;
                    choose.hidden = false;
                    var first = choose.querySelector('input');

                    if (first) {
                        first.focus();
                    }
                });
                chooseOpen.classList.add('choose-open', 'detail-only');
                chooseOpen.setAttribute('aria-expanded', 'false');
                chooseOpen.setAttribute('aria-controls', 'choose-files');
                reviewPanel.appendChild(chooseOpen);
                choose = el('fieldset', 'choose-files');
                choose.id = 'choose-files';
                choose.hidden = true;
                choose.appendChild(el('legend', 'field-label', 'Files to publish'));

                diffs.forEach(function (diff) {
                    var row = el('label', 'choose-row');
                    var box = el('input');
                    box.type = 'checkbox';
                    box.checked = true;
                    box.value = diff.path;
                    row.appendChild(box);
                    row.appendChild(diffName(diff));
                    choose.appendChild(row);
                });

                choose.appendChild(el('p', 'field-note', 'Untick a file to leave its edit out: that file on your site stays as it is. '
                    + 'The checks run again on the files you keep. Keep files together when one needs the other.'));
                reviewPanel.appendChild(choose);
            }

            function chosenFiles() {
                return choose ? Array.prototype.filter.call(choose.querySelectorAll('input'), function (box) { return box.checked; })
                    .map(function (box) { return box.value; }) : [];
            }

            var actions = el('div', 'card-actions review-decide');
            // One draft is one thing to publish, whatever it changes: a number on its button reads as
            // that many drafts. Only a button that publishes several drafts together has one.
            // A draft that is only large says so on its button instead (sizeOnly).
            var bySize = failed.length ? { words: '', kinds: [] } : sizeOnly(checks, diffs.length);
            var publishWords = bySize.words || 'Publish';
            var approve = button(publishWords, failed.length ? '' : 'primary');

            // A change that takes much away: Approve waits for the reviewer to say they read it
            // all. The daemon checks the size too, so this is not only a button rule.
            var large = checks.some(function (check) { return check.kind === 'size'; });
            var largeBox = null;

            if (large && !bySize.words && !failed.length) {
                var largeRow = el('label', 'large-confirm');
                largeBox = el('input');
                largeBox.type = 'checkbox';
                largeBox.id = 'large-confirm';
                largeRow.appendChild(largeBox);
                largeRow.appendChild(el('span', null, 'I have read all of this change'));
                reviewPanel.appendChild(largeRow);
            }

            // What search engines and other people's links hang on, and facts: one tick for each, and
            // what it is about right under it. The daemon asks the same (src/Seo/AskFirst.php).
            var yesRows = failed.length ? [] : yesTicks(checks, reviewPanel);
            var tickNote = null;

            // The one about size needs no box: what it says stays, and the button is its yes.
            yesRows.forEach(function (row) {
                if (bySize.kinds.indexOf(row.kind) !== -1) {
                    row.box.checked = true;
                    row.box.parentNode.hidden = true;
                }
            });

            function openTicks() {
                return (largeBox && !largeBox.checked ? 1 : 0) + yesRows.filter(function (row) { return !row.node.hidden && !row.box.checked; }).length;
            }

            function yesGiven() {
                return yesRows.filter(function (row) { return !row.node.hidden && row.box.checked; }).map(function (row) { return row.kind; });
            }

            var toTick = yesRows.filter(function (row) { return bySize.kinds.indexOf(row.kind) === -1; });

            if (largeBox || toTick.length) {
                approve.disabled = true;
                approve.setAttribute('aria-describedby', 'large-confirm-note');
                tickNote = el('p', 'field-note');
                tickNote.id = 'large-confirm-note';
                reviewPanel.appendChild(tickNote);
                (largeBox ? [largeBox] : []).concat(toTick.map(function (row) { return row.box; })).forEach(function (box) {
                    box.addEventListener('change', syncApprove);
                });
            }

            // The owner has paused publishing: Approve stays off, and the review says why.
            var paused = !!data.publish_paused;

            // A team that publishes only what its repository's checks passed.
            var pullWait = !!(data.pull_request && data.pull_request.needed && (data.pull_request.result !== 'passed' || data.pull_request.behind));

            function syncApprove() {
                var picked = choose ? chosenFiles().length : diffs.length;
                yesRows.forEach(function (row) { row.node.hidden = !row.isAbout(choose ? chosenFiles() : null); });
                approve.disabled = failed.length > 0 || paused || pullWait || picked === 0 || openTicks() > 0;

                if (tickNote) {
                    setText(tickNote, openTicks() === 0 ? (approve.disabled ? '' : 'Ready to publish.') : openTicks() === 1 ? 'Publish turns on when this is ticked.' : 'Publish turns on when these are ticked.');
                }
            }

            if (tickNote) {
                syncApprove();
            }

            if (paused) {
                approve.disabled = true;
                approve.setAttribute('aria-describedby', 'paused-reason');
            }

            if (choose) {
                choose.addEventListener('change', function () {
                    var picked = chosenFiles().length;
                    relabel(approve, picked === diffs.length ? publishWords
                        : picked === 0 ? 'Choose a file to publish' : 'Publish the ticked files');
                    syncApprove();
                });
            }
            var reject = button('Discard draft', '');
            reject.classList.add('review-discard');
            reject.title = 'Throws this draft away. Your site stays as it is.';
            var fix = null;
            var trial = trialPicker(approve);

            if (failed.length) {
                // The server refuses it too; the button says so before anyone presses it.
                approve.disabled = true;
                approve.setAttribute('aria-describedby', 'approve-off-reason');
                fix = button('Ask AI to fix it', 'primary', function () {
                    fix.disabled = true;
                    reject.disabled = true;
                    askToFix(changeId, failed).catch(function (error) {
                        fix.disabled = false;
                        reject.disabled = false;
                        addNotice('Could not ask for a fix', error.message);
                    });
                }, 'ai');

                if (failed.every(function (check) { return check.kind === 'unfinished'; })) {
                    relabel(fix, 'Give the fact');
                }
            }

            // Discard on the left, Publish on the right, the same size, straight under what
            // they decide. Seeing it on the page first has its own line above them.
            if (previewSlot) {
                previewSlot.classList.add('review-see');
                reviewPanel.appendChild(previewSlot);
            }

            // The card came by itself after the last decision, with Publish in the same place: which
            // draft this is now is said right there, so a second press is never a surprise.
            if (Number(recall('moved-to')) === Number(changeId)) {
                var cameLine = el('p', 'review-came', 'This is the next one: ');
                cameLine.id = 'review-came';
                cameLine.appendChild(el('strong', null, changeTitleOf(change).replace(/[.\s]+$/, '')));
                cameLine.appendChild(document.createTextNode('. It is not published yet.'));
                actions.appendChild(cameLine);
                approve.setAttribute('aria-describedby', [approve.getAttribute('aria-describedby'), 'review-came'].filter(Boolean).join(' '));
            } else {
                remember('moved-to', null);
            }

            actions.appendChild(reject);
            actions.appendChild(fix || approve);

            approve.addEventListener('click', function () {
                var said = approve.textContent;
                relabel(approve, 'Publishing');
                publishing = true;
                glow();
                approve.setAttribute('aria-busy', 'true');
                approve.disabled = true;
                reject.disabled = true;
                var picked = chosenFiles();
                var payload = picked.length && picked.length < diffs.length ? { files: picked } : {};

                if ((largeBox && largeBox.checked) || (large && bySize.words)) {
                    payload.confirm_large = true;
                }

                // Publish, and any yes with it, is to the draft on this card and not to what somebody makes of it since.
                payload.print = change.print;

                if (yesGiven().length) {
                    payload.yes = yesGiven();
                }

                if (trial.seconds() > 0) {
                    payload.undo_after = trial.seconds();
                }

                api('/api/changes/' + changeId + '/approve', { method: 'POST', body: payload })
                    .then(function (result) {
                        publishing = false;
                        glow();
                        // All of it went live: the page keeps showing it until it reloads.
                        endPreviewQuietly(!payload.files && !(result.skipped || []).length);
                        sayDone(approve);
                        resetReview();
                        var head = result.drafts ? result.drafts.head : 'Published';
                        planOutcome(head, 'ok', changeId);
                        justPublished = { id: changeId, title: change.title || '', page: data.page || null };
                        justUndone = '';
                        var left = (result.skipped || []).length;
                        var done = addMessage('agent', head + (change.title ? ': ' + change.title : '') + '. '
                            + publishedWords(result) + (result.commit && viewLevel() === 'detailed' ? ', saved as ' + String(result.commit).slice(0, 8) : '') + '.'
                            + (result.drafts ? ' ' + result.drafts.note : '')
                            + (left ? ' ' + left + (left === 1 ? ' edit was' : ' edits were') + ' left out; ' + (left === 1 ? 'that file is' : 'those files are') + ' unchanged.' : '')
                            + (result.trial_until ? ' On trial: it undoes itself at ' + new Date(result.trial_until * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
                                + ' unless you press Keep it in History.' : ''));
                        done.classList.add('just-published');
                        var block = el('div', 'confirm-block outcome');
                        var row = el('div', 'card-actions');
                        row.appendChild(button('Undo', '', function (event) {
                            event.currentTarget.disabled = true;
                            justPublished = null;
                            revert(changeId);
                        }, 'undo'));
                        block.appendChild(row);
                        done.appendChild(block);
                        var stays = new Promise(function (resolve) {
                            afterLiveChange(block, result, 'publish', resolve);
                        });
                        goOnFrom(changeId, block, row, stays);
                        // Not before that: a report opened now would go with the page as it loads again.
                        stays.then(function () { tellPublished(draftOf(changeId), row); });
                    }, function (error) {
                        // Only the server's refusal comes here: what went live is never called "Not published".
                        publishing = false;
                        glow();
                        relabel(approve, said);
                        approve.removeAttribute('aria-busy');
                        approve.disabled = failed.length > 0;
                        syncApprove();
                        reject.disabled = false;
                        var refusal = addNotice((error.data || {}).part_way ? 'Look at this on your site' : 'Not published', error.message);
                        refusal.scrollIntoView({ block: 'nearest' });

                        if ((error.data || {}).another_draft) {
                            openReview(changeId);
                        }
                    });
            });

            reject.addEventListener('click', function () {
                approve.disabled = true;
                reject.disabled = true;

                if (fix) {
                    fix.disabled = true;
                }

                rejectChange(changeId, true).then(function (next) {
                    if (next === 'opened' || next === 'elsewhere') {
                        return;
                    }

                    // The chat says it was rejected; the note says what comes next, and brings the
                    // request back to change it. Going through waiting changes, the next one has
                    // the focus; the request is still one press away.
                    var asked = requestOf(changeId);

                    if (next) {
                        next.focus();
                    } else {
                        prompt.focus();
                    }

                    if (next && !asked) {
                        return;
                    }

                    composerNote(next ? 'To ask for it another way:' : 'Say what you would like instead, or ask for something else.', false, asked ? 'Put my request back' : null, function () {
                        prompt.value = asked;
                        fitPrompt();
                        refreshSend();
                        composerNote('');
                        prompt.focus();
                    });
                }, function (error) {
                    approve.disabled = failed.length > 0;
                    syncApprove();
                    reject.disabled = false;

                    if (fix) {
                        fix.disabled = false;
                    }

                    addNotice('Not discarded', error.message);
                });
            });

            if (paused) {
                var pausedLine = el('p', 'paused-line', 'Publishing is paused by the owner'
                    + (data.pause_reason ? ': ' + data.pause_reason : '') + '. You can still preview it, ask for a change or '
                    + 'discard it. Publish comes back when publishing is on again.');
                pausedLine.id = 'paused-reason';
                reviewPanel.appendChild(pausedLine);
            }

            // A note for the record before deciding, for example who agreed it. It stays on the
            // change: History, the receipt and the change log show it.
            var reviewNoteLine = el('p', 'history-note review-note');

            function showReviewNote(note) {
                reviewNoteLine.textContent = '';
                reviewNoteLine.hidden = !note;

                if (note) {
                    reviewNoteLine.appendChild(el('span', 'history-note-label', 'Note: '));
                    reviewNoteLine.appendChild(document.createTextNode(String(note)));
                }
            }

            showReviewNote(change.note || '');
            reviewPanel.appendChild(reviewNoteLine);

            reviewPanel.appendChild(actions);

            if (data.pull_request && change.status === 'proposed') {
                reviewPanel.appendChild(pullCard(changeId, data.pull_request, failed.length > 0, function (pull) {
                    pullWait = pull.needed && (pull.result !== 'passed' || pull.behind);
                    syncApprove();
                }));
            }

            var moreBox = reviewMore(changeId, change, data, {
                files: function () {
                    var picked = chosenFiles();

                    // None ticked is null: to the server an empty list is all of them.
                    return choose && !picked.length ? null : picked.length < diffs.length ? picked : [];
                },
                confirmLarge: function () { return !!(largeBox && largeBox.checked) || (large && !!bySize.words); },
                yes: yesGiven,
                canPublish: !failed.length,
                trial: paused ? null : trial.row
            });
            reviewPanel.appendChild(moreBox);

            // Publish, Reject and More: everything else about the change is one press away in More.
            var menuTop = el('div', 'menu-group');
            var menuItem = function (words, iconName, className, run) {
                var item = button(words, 'quiet', run, iconName);
                item.classList.add(className);
                menuTop.appendChild(item);
            };

            if (!failed.length && !paused) {
                menuItem('Publish later', 'clock', 'menu-later', function () { moreBox.showPart('later'); });
            }

            if (data.can_share) {
                menuItem('Ask someone for a yes', 'link', 'menu-share', function () { moreBox.showPart('share'); });
            }

            if (data.can_hand_over && change.mine !== false) {
                menuItem('Hand to the owner', 'redo', 'menu-hand', function () { moreBox.showPart('hand'); });
            }

            if (diffs.length) {
                var seeCode = button('See the code', 'quiet', function () {
                    if (codeFold) {
                        codeFold.open = true;
                    }

                    // Read as words until now: the lines themselves, and the switch back to words.
                    if (codeBar) {
                        codeBar.reveal();
                    }

                    (codeFold || codeBar || reviewPanel).scrollIntoView({ block: 'nearest' });
                }, 'file');
                seeCode.classList.add('menu-code', 'simple-only');
                seeCode.title = 'The lines that change, as they are in the files';
                menuTop.insertBefore(seeCode, menuTop.firstChild);
            }

            menuTop.appendChild(reviewRenameButton);
            menuTop.addEventListener('click', function (event) {
                if (event.target.closest('button')) {
                    setCopyList(false);
                }
            });
            copyList.insertBefore(menuTop, copyList.firstChild);
            // Under the two buttons, where the decision is made: who can see the draft. More is beside it.
            var decideFoot = el('div', 'review-foot');
            decideFoot.appendChild(el('span', 'review-private', 'Visitors cannot see this draft.'));
            decideFoot.appendChild(copyWrap);
            actions.appendChild(decideFoot);

            // The drawer keeps a line that is brought into view (J and K, a word hint, Tab) above
            // the decision bar, which stays at the bottom while a long change is read.
            if (decideObserver) {
                decideObserver.disconnect();
                decideObserver = null;
            }

            var scroller = reviewPanel.closest('.drawer-body');

            if (scroller && window.ResizeObserver) {
                decideObserver = new ResizeObserver(function () {
                    scroller.style.setProperty('--decide-h', actions.offsetHeight + 'px');
                });
                decideObserver.observe(actions);
            }

            tuckReply(items.length > 0);

            // One place to talk: while this waits, the message box changes it, and the line above
            // the box says so. Detailed view also keeps the form below, which carries notes on lines.
            if (codeFold) {
                reviewPanel.appendChild(codeFold);
            }

            // Ask for a change to this version without starting again: the AI works on the
            // waiting working copy, and the new version replaces this one when it is ready.
            var revise = el('form', 'revise-form');
            revise.noValidate = true;
            var reviseLabel = el('label', 'field-label', 'Ask for a change to this');
            reviseLabel.setAttribute('for', 'revise-input');
            var reviseBox = el('textarea', 'text-input revise-input');
            reviseBox.id = 'revise-input';
            reviseBox.rows = 2;
            reviseBox.placeholder = failed.length
                ? 'For example: leave the code as it was and only change the words'
                : 'For example: make the button a little darker';
            reviseBox.setAttribute('aria-describedby', 'revise-help');
            var reviseHelp = el('p', 'field-note', 'The AI changes this version; nothing goes live until you publish the new one.');
            reviseHelp.id = 'revise-help';
            var reviseRow = el('div', 'revise-row');
            var reviseSend = button('Send', 'btn-secondary');
            reviseSend.type = 'submit';
            reviseRow.appendChild(reviseSend);
            var notesList = el('ul', 'review-notes');
            notesList.hidden = true;
            notesList.setAttribute('aria-label', 'Your notes on lines');
            revise.appendChild(reviseLabel);
            revise.appendChild(notesList);
            revise.appendChild(reviseBox);
            revise.appendChild(reviseHelp);
            revise.appendChild(reviseRow);

            renderNotes = function () {
                notesList.textContent = '';
                notesList.hidden = notes.length === 0;
                revise.classList.toggle('no-notes', notes.length === 0);
                // Each note's own Send says how many go: "Send the note to the AI", "Send 2 notes to the AI".
                Array.prototype.forEach.call(reviewPanel.querySelectorAll('.send-notes'), function (send) {
                    relabel(send, notes.length === 1 ? 'Send the note to the AI' : 'Send ' + notes.length + ' notes to the AI');
                });

                notes.forEach(function (note) {
                    var item = el('li', 'review-note');
                    var words = el('span', 'review-note-text');
                    words.appendChild(el('span', 'review-note-where', note.path.split('/').pop() + ', line ' + note.line + ': '));
                    words.appendChild(document.createTextNode(note.note));
                    item.appendChild(words);
                    var remove = el('button', 'chip-remove');
                    remove.type = 'button';
                    remove.setAttribute('aria-label', 'Remove the note on line ' + note.line);
                    remove.title = 'Remove';
                    remove.appendChild(icon('close'));
                    remove.addEventListener('click', function () {
                        notes.splice(notes.indexOf(note), 1);

                        if (note.shown) {
                            var row = note.shown.previousSibling;
                            note.shown.remove();

                            if (row && row.classList && !notes.some(function (other) { return other.shown && other.shown.previousSibling === row; })) {
                                row.classList.remove('has-note');
                            }
                        }

                        renderNotes();
                        reviseBox.focus();
                    });
                    item.appendChild(remove);
                    notesList.appendChild(item);
                });

                reviseHelp.className = 'field-note';
                setText(reviseHelp, notes.length
                    ? (notes.length === 1 ? 'Your note goes' : 'Your ' + notes.length + ' notes go') + ' with this. Add more words here if you like, then Send.'
                    : 'The AI changes this version; nothing goes live until you publish the new one.');
            };
            reviseBox.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                    event.preventDefault();
                    revise.requestSubmit();
                }
            });
            reviseBox.addEventListener('input', function () {
                reviseBox.removeAttribute('aria-invalid');
                setText(reviseHelp, 'The AI changes this version; nothing goes live until you publish the new one.');
                reviseHelp.className = 'field-note';
            });
            revise.addEventListener('submit', function (event) {
                event.preventDefault();
                var ask = reviseBox.value.trim();

                if (!ask && !notes.length) {
                    reviseBox.setAttribute('aria-invalid', 'true');
                    reviseHelp.className = 'field-note st-err';
                    setText(reviseHelp, 'Say what to change, or press a line number to leave a note, then press Send.');
                    reviseBox.focus();

                    return;
                }

                if (notes.length) {
                    ask = (ask || 'Please make the changes in these notes.') + '\n\nNotes on lines of the waiting change:\n'
                        + notes.map(function (note) {
                            var code = note.text.trim().slice(0, 120);

                            return '- ' + note.path + ', line ' + note.line + (note.sign === '-' ? ' (a line this change removes)' : '')
                                + (code ? ' (' + code + ')' : '') + ': ' + note.note;
                        }).join('\n');
                }

                sendRevision(target, ask);
            });
            reviewPanel.appendChild(revise);
            // The message box below is the one place to ask, in both views ("Your message changes
            // this draft"). Detailed view shows this form once a line has a note, to send them.
            revise.classList.add('detail-only');
            revise.classList.toggle('no-notes', notes.length === 0);

            var target = {
                changeId: changeId,
                title: change.title || '',
                files: diffs.map(function (diff) { return diff.path; }),
                plan: change.plan || ''
            };

            if (failed.length) {
                var otherAsk = button('Ask for something else', '', function () {
                    setReviseTarget(target);
                    prompt.focus();
                });
                otherAsk.classList.add('simple-only', 'other-ask');
                actions.appendChild(otherAsk);
            }

            setReviseTarget(target);

            // While a step waits for an answer, the next message is that answer.
            if (questionWaits()) {
                reviseDetached = true;
                renderReviseChip();
            }

            if (failed.length) {
                // Simple view: the alert above already says it cannot be published; a greyed-out
                // Approve under the form only adds a button that does nothing.
                var off = el('div', 'approve-off detail-only');
                off.appendChild(approve);
                var reason = el('p', 'reassure detail-only', 'Publish is off until the check passes: publishing this would break the page.');
                reason.id = 'approve-off-reason';
                off.appendChild(reason);
                reviewPanel.appendChild(off);
            }

            setReviewWaiting(true);

            if (failed.length && fixOnce === changeId && target) {
                fixOnce = 0;
                pendingPreview = 0;
                sendRevision(target, 'The check before publishing did not pass. Fix this and keep everything else as it is: '
                    + failed.slice(0, 5).map(function (check) {
                        return check.path + (check.line ? ', line ' + check.line : '') + ': ' + check.message;
                    }).join('; '), true);

                return;
            }

            fixOnce = fixOnce === changeId ? 0 : fixOnce;
            // Scroll the conversation, not the page: scrollIntoView would also move the fixed
            // layout around it and push the message box off the screen. The card stops a little
            // below the header, not flush against it.
            scroller.scrollTop = Math.max(0, reviewPanel.offsetTop - (inDock ? 10 : 24));

            if (pendingPreview === changeId) {
                pendingPreview = 0;

                // Only a change that may be previewed: one that fails a check is not shown.
                if (previewBox) {
                    startPreview(changeId);
                }
            }
        });
    }

