    /* In this part: Preview: a waiting change shown on the website before it is published. */
    /* ------------------------------------------------------------- preview -- */

    // What the every-page caution says in Simple view. A draft that cannot be shown before
    // Publish has no preview to look at: its caution says where to look once it is live.
    var IMPACT_SEEN = 'A mistake here shows on every page, so look at the preview on more than one page before you publish.';
    var IMPACT_UNSEEN = 'A mistake here shows on every page, so look at more than one page once you publish.';

    // Whether a preview's answer (`plan`: the draft's number and its files) says that nothing
    // of this draft can be shown before Publish. Only then does the card stop offering "Show it
    // on the page": an answer for another draft, one with no files or one that is not known
    // says nothing.
    // review-unseen-rule: start
    function shownNowhere(plan, changeId) {
        return !!plan && Number(plan.change_id) === Number(changeId) && Number(changeId) > 0
            && Array.isArray(plan.files) && plan.files.length > 0
            && plan.files.every(function (file) { return !!file && file.shown === 'no'; });
    }
    // review-unseen-rule: end

    // The last answer a preview gave in this tab, whichever draft it was for.
    function lastPlan() {
        try {
            return JSON.parse(recall('preview-plan') || 'null');
        } catch (e) {
            return null;
        }
    }

    function storedPlan() {
        try {
            var plan = JSON.parse(recall('preview-plan') || 'null');

            return plan && plan.change_id === previewing ? plan : null;
        } catch (e) {
            return null;
        }
    }

    // The Preview button sits in the bar that decides; while the preview is on, a line above
    // the list says what the page shows.
    var previewSlot = null;
    // The draft whose preview was asked for and could not be made.
    var previewFailed = 0;

    // Whether the card needs the line that opens the draft's page. "Show it on the page" goes to
    // the page of a job's draft by itself, so the line is there only without that button, or once
    // it was pressed and could not do it. A draft of its own is shown on the page that is open.
    // page-line-rule: start
    function pageLineNeeded(ofJob, offered, failed) {
        return !ofJob || !offered || failed;
    }
    // page-line-rule: end

    function fitPageLine() {
        var slot = document.querySelector('#review .review-page-slot');

        if (slot) {
            slot.hidden = !slot.firstChild || !pageLineNeeded(slot.classList.contains('of-job'),
                !!previewSlot && !!previewSlot.querySelector('.show-on-page'), previewFailed === Number(reviewChangeId));
        }
    }

    // `leaving`: the page is about to load for this draft, so the card does not gain a line for
    // that moment. Should it stay after all, the line comes.
    function renderPreviewControls(planToShow, leaving) {
        drawPreviewControls(planToShow);
        liveShown();

        if (leaving) {
            window.setTimeout(fitPageLine, 3000);
        } else {
            fitPageLine();
        }
    }

    function drawPreviewControls(planToShow) {
        if (!previewBox || !reviewChangeId) {
            return;
        }

        previewBox.textContent = '';
        previewSlot.textContent = '';
        // A preview that answered "nothing of this can be shown" is remembered for this draft:
        // the card keeps saying so and does not offer the button that would ask again. The bar on
        // the page may still name it, as one of a job's changes.
        var known = planToShow ? { change_id: reviewChangeId, files: planToShow.files } : lastPlan();
        var unseen = shownNowhere(known, reviewChangeId);
        var active = previewing === reviewChangeId && !unseen;
        var shownPlan = planToShow || (active ? storedPlan() : null) || (unseen ? known : null);
        var inPart = !!shownPlan && shownPlan.files.some(function (file) { return file.shown === 'no' || file.shown === 'partly'; });
        var impactWords = document.querySelector('#review .caution-impact .check-text.simple-only');

        if (impactWords) {
            setText(impactWords, unseen ? IMPACT_UNSEEN : IMPACT_SEEN);
        }

        reviewNewPages.forEach(function (page) { previewSlot.appendChild(newPageButton(page)); });

        if (reviewOnlyNew) {
            return;
        }

        if (beside()) {
            // While the page shows the draft, its own bar says so and has the way to stop: nothing
            // is added here. What the page cannot show before Publish is said below, once.
            if (!active && !unseen) {
                var see = button('Show it on the page', '', function (event) {
                    event.currentTarget.disabled = true;
                    startPreview(reviewChangeId, null, true);
                }, 'eye');
                see.title = 'See the draft on your site first. Visitors do not see it.';
                see.classList.add('show-on-page');
                previewSlot.appendChild(see);
            }
        } else if (siteUrl) {
            var link = el('a', 'btn-secondary', 'Preview');
            link.href = siteUrl.replace(/\/+$/, '') + '/#webgentic-preview-' + reviewChangeId;
            link.target = '_blank';
            link.rel = 'noopener';
            link.title = 'Opens your site in a new tab with this change, shown to you only';
            previewSlot.appendChild(link);
        }

        var plan = shownPlan;

        // The list of what shows and what waits for Approve is only worth reading when some file
        // is not shown, or shown only in part. When everything shows, the line above says so.
        if (plan && plan.files.some(function (file) { return file.shown === 'no' || file.shown === 'partly'; })) {
            previewBox.appendChild(coverage(plan));
        }
    }

    // Whether the change under review has parts the AI marked as needing new code, and how
    // many parts its list has.
    var reviewHasCode = false;
    var reviewItems = 0;
    // New pages in the change under review, each a draft the CMS shows to an administrator, and
    // whether the change is nothing else.
    var reviewNewPages = [];
    var reviewOnlyNew = false;

    // "See the new page": the draft, in the site's own theme, before it is published.
    function newPageButton(page) {
        var words = reviewNewPages.length === 1 ? 'See the new page' : 'See ' + page.label.replace(/ (page|post), new( \(.*\))?$/, '');

        if (!beside()) {
            var link = el('a', 'btn-secondary', words);
            link.href = page.url;
            link.target = '_blank';
            link.rel = 'noopener';
            link.title = 'Opens the draft in a new tab. Only an administrator of the site can see it.';

            return link;
        }

        var see = button(words, '', function () {
            var at = new URL(page.url);

            // On it already: its own address, or the draft's.
            if (pageContext && String(pageContext.url || '').split('#')[0] === page.url) {
                setText(previewBox, 'You are looking at it now. Only you can see it until you publish.');

                return;
            }

            opening(see);
            toPage('open-page', { path: at.pathname + at.search });
        }, 'eye');
        see.title = 'The draft, in your site’s own design. Only you see it.';

        return see;
    }

    // What the preview shows on the page, and what only shows after Approve, with why.
    function coverage(plan) {
        var outer = el('div', 'coverage');
        var box = el('div', 'coverage detail-only');
        var shown = plan.files.filter(function (file) { return file.shown !== 'no'; });
        var later = plan.files.filter(function (file) { return file.shown === 'no'; });

        // Simple view: one sentence, no file names.
        outer.appendChild(el('p', 'reassure simple-only coverage-simple', !shown.length
            ? 'This change cannot be shown before you publish' + (reviewHasCode || !later.some(function (file) { return file.label; }) ? ': it needs new code to run' : '')
                + '. You see it on your site once you publish, and Undo takes it off again.'
            : later.length
                ? (reviewHasCode
                    ? 'Parts marked “Shows once published” need new code, so you see them only after you publish.'
                    : later.every(function (file) { return !!PICTURE_KINDS[String(file.path || '').split('.').pop().toLowerCase()]; })
                        ? 'The new picture shows on the page once you publish.'
                        : 'Some parts can only be seen after you publish.')
                : 'Most of it is on the page now. Some layout changes show only once published.'));
        outer.appendChild(box);

        if (shown.length) {
            box.appendChild(el('p', 'coverage-head', 'On the page now'));
            var list = el('ul', 'coverage-list');

            shown.forEach(function (file) {
                var item = el('li');
                item.appendChild(diffName(file));

                // Shown in part (the text, not the layout; or a value inside PHP code): say how.
                if (file.shown === 'partly' && file.reason) {
                    item.appendChild(el('span', 'st-muted', ' ' + file.reason));
                }

                list.appendChild(item);
            });

            box.appendChild(list);
        }

        if (later.length) {
            box.appendChild(el('p', 'coverage-head', shown.length ? 'Only once published' : 'Nothing here can be shown before you publish'));
            var rest = el('ul', 'coverage-list');

            later.forEach(function (file) {
                var item = el('li');
                item.appendChild(diffName(file));
                item.appendChild(el('span', 'st-muted', ' ' + file.reason));
                rest.appendChild(item);
            });

            box.appendChild(rest);
        }

        return outer;
    }

    // What the bar on the page needs to say "2 of 5" and to go to the next one, or null for a
    // draft that is no change of the job. The list is the newest one this tab has.
    function walkOf(changes, changeId) {
        var walk = window.WebgenticWalk;
        var here = walk.ofDraft(changes, changeId);
        var place = here ? walk.place(changes, here.id) : null;

        return place ? {
            id: here.id, path: String(here.page || ''), at: place.at, of: place.of,
            next: walk.next(changes, here.id) !== null, back: walk.back(changes, here.id) !== null
        } : null;
    }

    // The same, asking the server once more when the list on this screen does not have the draft
    // yet: it was made a moment ago.
    function placeOf(changeId, changes) {
        var found = walkOf(changes || (job ? job.changes : []), changeId);

        return found || changes || !job ? Promise.resolve(found)
            : refreshJob().then(function (fresh) { return fresh ? walkOf(fresh.changes, changeId) : null; });
    }

    // The drafts that waited here when the person last pressed something, or null while nothing was
    // pressed since the page loaded.
    var draftsAtPress = null;
    // The one draft a press asked for, until it is shown: the page goes to that one, and any other
    // opened by itself. `pressing` is on while the drawer answers a press.
    var draftAsked = 0;
    var pressing = false;

    // What a press opens is known once the drawer has answered it. Discard asks for the draft that
    // takes the place of the one thrown away.
    function notePress(event) {
        var before = pendingPreview;
        var discard = event && event.target && event.target.closest && event.target.closest('.review-discard');
        var here = discard && job ? window.WebgenticWalk.ofDraft(job.changes, reviewChangeId) : null;
        var next = here ? window.WebgenticWalk.next(job.changes, here.id) || window.WebgenticWalk.back(job.changes, here.id) : null;
        // The draft this page was opened for is asked for too, whatever is pressed while it opens.
        draftAsked = next ? Number(next.change_id) : draftsAtPress || requestNumber > 0 ? draftAsked : Number(pendingPreview);
        pressing = true;
        setTimeout(function () {
            pressing = false;
            draftAsked = pendingPreview && pendingPreview !== before ? Number(pendingPreview) : draftAsked;
        }, 0);
        draftsAtPress = [reviewChangeId].concat(allChanges.filter(function (change) {
            return change.status === 'proposed';
        }).map(function (change) { return Number(change.id); }), (job && job.changes ? job.changes : []).filter(function (row) {
            return row.state === 'waiting' || row.state === 'kept';
        }).map(function (row) { return Number(row.change_id); }));
    }

    ['click', 'keydown'].forEach(function (type) {
        document.addEventListener(type, function (event) {
            if (event.isTrusted) {
                notePress(event);
            }
        }, true);
    });

    // With nothing pressed, the page was opened to show a draft, or a request was followed here.
    function openedByItself(changeId) {
        return Number(changeId) !== draftAsked && (draftsAtPress !== null || requestNumber > 0);
    }

    // Whether a draft's page is another one than the page the drawer is open on.
    function onAnotherPage(path) {
        try {
            var here = new URL(pageContext.url);
            var there = new URL(path || here.href, here);

            return there.origin + there.pathname + there.search !== here.origin + here.pathname + here.search;
        } catch (e) {
            return !!path;
        }
    }

    // What a page load would take from the drawer: { words, key }, or null. The words say it, the
    // key is what is there now. The words in the message box are not counted: they come back. A
    // field emptied on purpose is, and so is a file or an edit unticked (all of them start ticked),
    // and so are the notes on lines of the draft.
    function lostWithPage() {
        var typed = fieldsSeen.filter(function (one) {
            return one.field !== prompt && one.typed && one.field.isConnected && one.field.value !== one.was;
        }).map(function (one) { return one.field.value; });
        var left = document.querySelector('#choose-files:not([hidden]) input:not(:checked), .item-choice input:enabled:not(:checked)');
        var ticks = left ? Array.prototype.map.call(document.querySelectorAll('#choose-files input, .item-choice input'), function (box) {
            return box.checked;
        }) : [];
        var noted = Array.prototype.map.call(reviewPanel.querySelectorAll('.diff-note-text'), function (one) { return one.textContent; });

        return attachments.length || typed.length || noted.length || left ? {
            words: attachments.length ? 'A file is attached in the drawer.'
                : typed.length ? 'You have typed in a form in the drawer.'
                : noted.length ? 'You have written notes in the drawer.' : 'You have unticked something in the drawer.',
            key: JSON.stringify([attachments.map(function (item) { return item.key || item.id || item.name; }), typed, ticks, noted])
        } : null;
    }

    // What the bar has asked about because of that: the draft it goes to and what would be lost.
    // The second press goes, unless either is another one by then.
    var stepWarned = '';

    // Next or Back was pressed in the bar on the page: the next change of the job that way, on its
    // own page. The list is read again first, so a draft decided elsewhere is not opened.
    function stepPreview(from, to) {
        var changes = [];
        var conversation = 0;
        var here = null;
        // `again`: the words ask for the same press once more.
        var say = function (words, again) {
            toPage('preview-walk', Object.assign({ words: words, to: to, again: again === true }, (here && walkOf(changes, here.change_id)) || {}));
        };

        api('/api/changes/' + from).then(function (data) {
            conversation = Number(data.change.conversation_id) || 0;

            return api('/api/conversations/' + conversation);
        }).then(function (data) {
            changes = data.job ? data.job.changes || [] : [];
            // A draft that was made again has another number: its step is still the one it was.
            here = window.WebgenticWalk.ofDraft(changes, from) || window.WebgenticWalk.find(changes, recall('walk-at'));

            if (!here) {
                say('This draft is no longer in the list. Open the drawer and choose one there.');

                return null;
            }

            var there = window.WebgenticWalk[to](changes, here.id);

            if (!there) {
                say(to === 'next' ? 'This is the last one.' : 'This is the first one.');

                return null;
            }

            var lost = lostWithPage();
            var warned = lost ? there.change_id + lost.key : '';

            if (lost && stepWarned !== warned) {
                stepWarned = warned;
                say(lost.words + ' Press ' + (to === 'next' ? 'Next' : 'Back') + ' again to go on without it.', true);

                return null;
            }

            stepWarned = '';

            // The card first: when the page of the draft is another one, the drawer loads again there.
            pendingPreview = 0;

            if (conversation === conversationId) {
                openReview(there.change_id);
            } else {
                remember('walk-at', there.id);
                openWaitingChange({ id: there.change_id, conversation_id: conversation });
                pendingPreview = 0;
            }

            return api('/api/changes/' + there.change_id).then(function (data) {
                draftAsked = Number(there.change_id);

                // One that failed a check is not shown on the page: the bar goes to it and says so.
                if ((data.change.checks || []).some(function (check) { return check.status === 'failed'; })) {
                    return showPreview(there.change_id, { title: data.change.title, files: [], failed: true }, walkOf(changes, there.change_id));
                }

                return startPreview(there.change_id, changes);
            }).then(function (shown) {
                if (!shown) {
                    say('It did not open. Open the drawer and try from there.');
                }
            });
        }).catch(function () {
            say('It did not open. Open the drawer and try from there.');
        });
    }

    // `changes`: the job's list when it was read a moment ago. `away`: the person asked to see the
    // page, so on a phone the drawer leaves it free. Answers whether the page was told.
    function startPreview(changeId, changes, away) {
        setPref('previews', Number(pref('previews') || 0) + 1);
        previewFailed = 0;

        // "Show it on the page": pressed for this draft.
        if (pressing && draftsAtPress.indexOf(Number(changeId)) !== -1) {
            draftAsked = Number(changeId);
        }

        return api('/api/changes/' + changeId + '/preview', { method: 'POST', body: {} }).then(function (plan) {
            return placeOf(changeId, changes).then(function (place) { return showPreview(changeId, plan, place, away); });
        }).catch(function (error) {
            previewFailed = Number(changeId);
            renderPreviewControls();
            addNotice('No preview', error.message);

            return false;
        });
    }

    function showPreview(changeId, plan, place, away) {
        var something = plan.files.some(function (file) { return file.shown !== 'no'; });
        remember('preview-plan', JSON.stringify({ change_id: changeId, files: plan.files }));

        // The page is changed for a press only. A draft of another page that opened by itself waits
        // on its card, which offers to show it.
        if (place && openedByItself(changeId) && onAnotherPage(place.path)) {
            renderPreviewControls();

            return false;
        }

        // Asked for once, shown once.
        draftAsked = Number(changeId) === draftAsked ? 0 : draftAsked;

        if (!something && !place) {
            // Nothing to show early: say what shows after Approve, and why. Not on the card
            // of another draft, opened while this answer was on its way.
            if (changeId === reviewChangeId) {
                renderPreviewControls({ files: plan.files });
            }

            return false;
        }

        previewing = changeId;
        renderPreviewControls(null, !!place && onAnotherPage(place.path));
        var message = {
            change: changeId,
            title: plan.title || '',
            token: plan.token || '',
            server: something && plan.server === true,
            expires: plan.expires,
            css: plan.css || [],
            text: plan.text || [],
            server_text: plan.server_text || [],
            blocks: plan.blocks || [],
            highlight: plan.highlight || [],
            away: away === true && something
        };

        // A change of a job goes to its own page and says where it stands. One that cannot be
        // shown early is counted all the same, and the bar says so.
        if (place) {
            remember('walk-at', place.id);
            Object.assign(message, { path: place.path, at: place.at, of: place.of, next: place.next, back: place.back,
                unseen: !something, failed: plan.failed === true });
        }

        // The page shows this draft now, whatever was said before.
        sayPageLeft(false);
        toPage('preview', message);

        return true;
    }

    // After a publish the page is about to reload with the change live: the preview is over,
    // without a second reload of its own.
    function endPreviewQuietly(published) {
        if (previewing) {
            toPage('preview-end', { quiet: true, published: published === true });
            previewing = 0;
            remember('preview-plan', null);
            liveShown();
        }
    }

    // Open the review of a change that is being previewed, in its own conversation.
    function resumeReview(changeId) {
        api('/api/changes/' + changeId).then(function (data) {
            if (!data.change || data.change.status !== 'proposed') {
                // Approved or rejected elsewhere: the preview is over.
                toPage('preview-end', { quiet: true });
                previewing = 0;
                remember('preview-plan', null);

                return;
            }

            if (data.change.conversation_id && data.change.conversation_id !== conversationId) {
                openConversation(data.change.conversation_id);
            } else if (reviewChangeId !== changeId) {
                openReview(changeId);
            }
        }).catch(function () { /* the preview bar on the page still offers the way back */ });
    }

    // "Preview on the site" on the full page opened the site with the drawer on this change.
    function showRequestedPreview(changeId) {
        api('/api/changes/' + changeId).then(function (data) {
            if (!data.change || data.change.status !== 'proposed') {
                addNotice('No preview', 'That change is no longer waiting for review.');

                return;
            }

            pendingPreview = changeId;

            if (data.change.conversation_id && data.change.conversation_id !== conversationId) {
                openConversation(data.change.conversation_id);
            } else {
                openReview(changeId);
            }
        }).catch(function (error) {
            addNotice('No preview', error.message);
        });
    }

    function operationWord(operation) {
        switch (operation) {
            case 'add': return 'new file';
            case 'delete': return 'deleted';
            default: return 'edited';
        }
    }

