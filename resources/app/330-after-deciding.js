    /* In this part: After a review: asking for changes, Reject, and going on to the next change that waits. */
    /*
     * Ask for a change to a waiting change: the AI works on its working copy, and the new
     * version replaces it when ready. Nothing goes live until the new version is published.
     */
    function sendRevision(target, ask, fixed) {
        if (previewing === target.changeId) {
            toPage('preview-end');
            previewing = 0;
            remember('preview-plan', null);
        }

        resetReview();
        addMessage(fixed ? 'agent' : 'user', fixed ? 'The check before publishing found a mistake, so the AI is fixing it now.' : ask);
        runEdit(ask, {
            reviseOf: target.changeId,
            fixed: fixed === true,
            title: target.title,
            files: target.files,
            plan: (target.plan ? target.plan + '\n\n' : '')
                + 'The working copy already holds this change as you made it. The owner reviewed it and asked for this change to it: '
                + ask
        }, null);
    }

    // Review a waiting change from History or the welcome screen. The preview starts by itself
    // too, as it does for a change that has just been made (Settings, on unless turned off).
    // Changes waiting for review, oldest first: the order they were asked in.
    function waitingOrder() {
        return allChanges.filter(function (change) { return change.status === 'proposed'; })
            .sort(function (a, b) { return Number(a.id) - Number(b.id); });
    }

    // After a decision: one press opens the next change that waits (the one asked after this
    // one, else the first). Null when nothing else waits.
    // The words a change was asked with, from the list of changes.
    function requestOf(changeId) {
        var found = allChanges.filter(function (change) { return Number(change.id) === Number(changeId); })[0];

        return found && found.request ? String(found.request) : '';
    }

    // The change of the open job this draft is, or null: a draft of its own, or of another chat.
    function changeOfJob(changeId) {
        return job && job.changes ? window.WebgenticWalk.ofDraft(job.changes, changeId) : null;
    }

    // Its entry in the list of changes, for its title and its chat.
    function draftOf(changeId) {
        return allChanges.filter(function (change) { return Number(change.id) === Number(changeId); })[0] || { id: Number(changeId) };
    }

    // A draft was decided: the change of the same job to open now, or null when none waits. The
    // next in the list, else the nearest before it, and never round to the first. Its step is kept,
    // so the reload that a publish brings comes back to it: not while a request is being typed,
    // which would be taken for a change to that draft.
    function walkOn(changeId) {
        var here = changeOfJob(changeId);
        var to = here ? window.WebgenticWalk.next(job.changes, here.id) || window.WebgenticWalk.back(job.changes, here.id) : null;

        if (here) {
            remember('walk-at', to && !prompt.value.trim() ? to.id : null);
        }

        remember('moved-to', to ? to.change_id : null);

        return to;
    }

    // The change walkOn() chose, as the list has it after the reads that follow a decision: when
    // its draft is gone or was decided meanwhile, the nearest one that waits. Null when none does.
    function onwardNow(chosen) {
        var row = chosen && job ? window.WebgenticWalk.find(job.changes, chosen.id) : null;

        if (row && !(row.change_id && (row.state === 'waiting' || row.state === 'kept'))) {
            row = window.WebgenticWalk.next(job.changes, row.id) || window.WebgenticWalk.back(job.changes, row.id);
        }

        if (chosen && !prompt.value.trim()) {
            remember('walk-at', row ? row.id : null);
        }

        remember('moved-to', row ? row.change_id : null);

        return row;
    }

    // After a decision and the reads that follow it: nobody has opened another chat or another
    // draft meanwhile. What they opened stays in front of them.
    function stillAt(chat) {
        return conversationId === chat && reviewPanel.hidden;
    }

    // The card a publish leads to opens after the reload that shows what was published: it comes in
    // there as Next brings one, once. Opened after any other reload, a card stands still.
    function cameNext(changeId) {
        var came = Number(recall('came-next')) === Number(changeId);
        remember('came-next', null);

        return came ? 'next' : undefined;
    }

    /*
     * After Publish, the next change of the job opens by itself: here, or after the reload that
     * shows this one. `stays` resolves when that reload is not made after all (a word was typed, a
     * form on the page was filled in, the page shows an error): then the next one is offered.
     */
    function goOnFrom(changeId, block, row, stays) {
        // Kept now, as the page may load again at any moment.
        var onward = walkOn(changeId);
        var chat = conversationId;
        remember('came-next', onward ? onward.change_id : null);
        sayPageLeft(false);

        function offerNext() {
            // It is a press away now, and does not come by itself.
            remember('came-next', null);
            var next = nextWaitingButton(changeId);

            if (next) {
                row.appendChild(next);
            }
        }

        return Promise.all([loadChanges(), refreshJob()]).then(function () {
            if (!stillAt(chat)) {
                return;
            }

            onward = onwardNow(onward);

            if (onward && !reloadsNow()) {
                // A new request is being typed: with a card open, its words would become a change
                // to that draft. The next one is a press away.
                if (prompt.value.trim()) {
                    offerNext();

                    return;
                }

                // What keeps the page from loading again (an attached file) would be lost with its
                // preview too: the card alone, with "Show it on the page" on it.
                remember('came-next', null);

                return openWaitingChange(onward, true, 'next').then(function () { focusStep('.review-next'); });
            }

            if (onward) {
                stays.then(offerNext);

                return;
            }

            var over = jobDecided();

            if (over) {
                block.insertBefore(el('p', 'reassure walk-over', over), row);
            }

            // Another change waits: one press to it. When the drawer reloads the page to show
            // this one, the offer comes back after the reload.
            offerNext();
        }).catch(function () {});
    }

    // Every change of the open job is decided: "All 3 are decided: 2 published, 1 discarded."
    function jobDecided() {
        return !job || job.steps.some(function (step) { return step.state === 'todo' || step.state === 'making'; }) ? ''
            : window.WebgenticWords.decided(window.WebgenticWalk.counts(job.changes));
    }

    function nextWaitingButton(afterId) {
        var waiting = waitingOrder().filter(function (change) { return Number(change.id) !== Number(afterId); });

        if (!waiting.length) {
            return null;
        }

        // In a job, the next of the job; else the one asked after this one.
        var row = changeOfJob(afterId);
        row = row ? window.WebgenticWalk.next(job.changes, row.id) || window.WebgenticWalk.back(job.changes, row.id) : null;
        var next = row ? draftOf(row.change_id) : waiting.filter(function (change) { return Number(change.id) > Number(afterId); })[0] || waiting[0];
        var go = button('Review the next change', 'primary', function () {
            go.disabled = true;
            setRail(false);
            openWaitingChange(next);
        });
        // The arrow after the words: "on to the next", not "open this up".
        go.appendChild(icon('chev'));
        go.classList.add('next-waiting');
        go.setAttribute('aria-label', 'Review the next waiting change: ' + changeTitleOf(next));
        go.setAttribute('data-waiting-words', (waiting.length === 1 ? '1 more change is waiting for review.' : waiting.length + ' more changes are waiting for review.')
            + ' Next: “' + changeTitleOf(next) + '”.');

        return go;
    }

    // In a review, when more than one change waits: where this one is, and one press to the next.
    var reviewStep = null;

    function renderReviewStep() {
        if (!reviewStep || !reviewStep.isConnected) {
            return;
        }

        var held = reviewStep.contains(document.activeElement) ? document.activeElement.className : '';
        reviewStep.textContent = '';
        var walk = reviewWalk(reviewChangeId);
        reviewStep.hidden = !walk || walk.of < 2;

        if (reviewStep.hidden) {
            return;
        }

        var arrow = function (to, className, words, iconClass) {
            var node = el('button', 'step-arrow ' + className);
            node.type = 'button';
            node.appendChild(icon('chev', iconClass));
            node.disabled = !to;

            if (to) {
                node.setAttribute('aria-label', words + ': ' + changeTitleOf(to));
                node.title = words + ': ' + changeTitleOf(to);
                node.addEventListener('click', function () {
                    node.disabled = true;
                    openWaitingChange(to, false, className === 'review-next' ? 'next' : 'back').then(function () { focusStep('.' + className); });
                });
            } else {
                node.setAttribute('aria-label', words + ': none');
            }

            return node;
        };
        // The count opens the list of all of them, to publish or reject several at once.
        var count = el('button', 'review-step-count', walk.at + ' of ' + walk.of);
        count.type = 'button';
        count.title = walk.job ? 'Show every waiting change' : 'Show all ' + walk.of + ' waiting changes';
        count.setAttribute('aria-label', 'Change ' + walk.at + ' of ' + walk.of + (walk.job ? '. Show every waiting change' : ' waiting. Show them all'));
        count.addEventListener('click', showWaitingTogether);
        reviewStep.appendChild(arrow(walk.back, 'review-previous', 'Previous waiting change', 'chev-back'));
        reviewStep.appendChild(count);
        reviewStep.appendChild(arrow(walk.next, 'review-next', 'Next waiting change'));

        // Drawn again under the person's finger: the focus stays where it was.
        if (held) {
            focusStep(/review-previous/.test(held) ? '.review-previous' : /review-next/.test(held) ? '.review-next' : '.review-step-count');
        }
    }

    // What Back and Next go through, and "2 of 5": the changes of the open job, in the order of its
    // plan, with the decided ones counted; for a draft that is not of it, every waiting change.
    function reviewWalk(changeId) {
        var row = changeOfJob(changeId);

        if (row) {
            var place = window.WebgenticWalk.place(job.changes, row.id);
            var back = window.WebgenticWalk.back(job.changes, row.id);
            var next = window.WebgenticWalk.next(job.changes, row.id);

            return { job: true, at: place.at, of: place.of, back: back && draftOf(back.change_id), next: next && draftOf(next.change_id) };
        }

        var waiting = waitingOrder();
        var at = waiting.map(function (change) { return Number(change.id); }).indexOf(Number(changeId));

        return at === -1 ? null : { job: false, at: at + 1, of: waiting.length, back: waiting[at - 1] || null, next: waiting[at + 1] || null };
    }

    // The focus on an arrow of the card, or on the count beside it at either end.
    function focusStep(selector) {
        var node = reviewPanel.querySelector(selector);
        node = node && !node.disabled ? node : reviewPanel.querySelector('.review-step-count');

        if (node) {
            node.focus({ preventScroll: true });
        }
    }

    // Every waiting change in one list (tools.js): tick some, publish or reject them together.
    function showWaitingTogether() {
        siteHooks.forEach(function (hook) {
            if (hook.onTogether) {
                hook.onTogether();
            }
        });
    }

    // Other waiting changes that edit a file this one edits: publishing one means the other has
    // to be asked for again, because it was made from the file as it is now. Empty when none does.
    function overlapNotice(changeId) {
        var box = el('div', 'overlap-notice');
        var mine = allChanges.filter(function (change) { return Number(change.id) === Number(changeId); })[0];
        var files = mine ? mine.files || [] : [];
        box.hidden = true;

        waitingOrder().forEach(function (other) {
            var shared = Number(other.id) === Number(changeId) ? []
                : (other.files || []).filter(function (path) { return files.indexOf(path) !== -1; });

            if (!shared.length || box.childNodes.length >= 3) {
                return;
            }

            box.hidden = false;
            var line = el('p', 'review-handed overlap-line');
            line.appendChild(document.createTextNode('“' + changeTitleOf(other) + '” is waiting too and changes '
                + (shared.length === 1 ? 'the same file' : 'the same files') + '. Publish one, and the other has to be asked for again. '));
            line.appendChild(el('span', 'detail-only', '(' + shared.slice(0, 3).join(', ') + ') '));
            var look = el('button', 'link-btn', 'See the other one');
            look.type = 'button';
            look.addEventListener('click', function () { openWaitingChange(other); });
            line.appendChild(look);
            box.appendChild(line);
        });

        return box;
    }

    // The page still shows another draft than the card, for the sake of an attached file: said under
    // the message box, and taken away once it is no longer so.
    var PAGE_LEFT = 'To keep the attached file, the page was left as it is: it does not show this draft.';

    function sayPageLeft(left) {
        if (left) {
            composerNote(PAGE_LEFT);
        } else if (composerNoteNode.textContent === PAGE_LEFT) {
            composerNote('');
        }
    }

    // How many times a draft was asked for: a look-up of another chat gives way to a later press.
    var openAsked = 0;

    // `change`: an entry of the list of changes, a row of a job's `changes`, or a draft's number.
    // Inside the open job the card alone is drawn again. The answer is always a promise.
    // `still`: the page is not to load again now, so the draft is not shown on it by itself.
    // `way`: 'next' or 'back', the way the person went, for the side the card comes from.
    function openWaitingChange(change, still, way) {
        var asked = change && typeof change === 'object' ? change : { id: change };
        // The draft of a step has another number once it was made again: its number of now. The
        // number of a step is never a draft's: a step without a draft opens nothing.
        var row = 'change_id' in asked ? (job && window.WebgenticWalk.find(job.changes, asked.id)) || asked : null;
        change = asked.conversation_id ? asked : draftOf(row ? row.change_id : asked.id);

        if (!Number(change.id)) {
            return Promise.resolve();
        }

        // A page that shows one draft shows the next. A file attached in the message box is lost
        // when the page loads: then the card opens alone, and the bar on the page still names its own.
        var shows = wantsAutoPreview() && previewing !== Number(change.id);
        pendingPreview = shows && !still && !attachments.length ? Number(change.id) : 0;

        sayPageLeft(shows && previewing && attachments.length);

        var press = ++openAsked;
        var chat = Number(change.conversation_id) || 0;
        var from = conversationId;

        if (!chat || chat === Number(from) || changeOfJob(change.id)) {
            return openReview(Number(change.id), way);
        }

        // The whole conversation, so a reload (a preview reloads the page) comes back to it. It
        // opens the draft of the step kept for it: the step of this one, which only its list says.
        return api('/api/conversations/' + chat).then(function (data) {
            return window.WebgenticWalk.ofDraft(data.job ? data.job.changes : [], change.id);
        }).catch(function () { return null; }).then(function (step) {
            // Something else was opened meanwhile: that stays, and this draft is not kept for later.
            if (conversationId !== from || press !== openAsked) {
                pendingPreview = press === openAsked && pendingPreview === Number(change.id) ? 0 : pendingPreview;

                return;
            }

            if (step) {
                remember('walk-at', step.id);
            }

            openConversation(chat, false, way ? { id: Number(change.id), way: way } : null);
        });
    }

    // The lines a diff adds or takes out, without the file headers.
    function diffLines(unified, sign) {
        return String(unified || '').split('\n').filter(function (line) {
            return line.charAt(0) === sign && line.indexOf(sign + sign + sign) !== 0;
        }).map(function (line) { return line.slice(1); });
    }

    // Items of one list that the other does not have, counting repeats.
    function without(list, other) {
        var left = other.slice();

        return list.filter(function (item) {
            var at = left.indexOf(item);

            if (at === -1) {
                return true;
            }

            left.splice(at, 1);

            return false;
        });
    }

    /*
     * A revised version against the one it replaced: per file, the lines this version adds that
     * the last one did not, and the ones it no longer adds. Folded in Simple view.
     */
    function versionCompare(previous, diffs) {
        var box = el('details', 'version-compare');
        var before = {};
        var now = {};
        var paths = [];

        (previous.files || []).forEach(function (file) {
            before[file.path] = file;
            paths.push(file.path);
        });
        diffs.forEach(function (diff) {
            now[diff.path] = diff;

            if (paths.indexOf(diff.path) === -1) {
                paths.push(diff.path);
            }
        });

        var body = el('div', 'version-body');
        var different = 0;

        paths.forEach(function (path) {
            var old = before[path];
            var fresh = now[path];
            var gained = without(diffLines(fresh && fresh.unified, '+'), diffLines(old && old.unified, '+'));
            var dropped = without(diffLines(old && old.unified, '+'), diffLines(fresh && fresh.unified, '+'));
            var nowTakes = without(diffLines(fresh && fresh.unified, '-'), diffLines(old && old.unified, '-'));
            var noLonger = without(diffLines(old && old.unified, '-'), diffLines(fresh && fresh.unified, '-'));

            if (!gained.length && !dropped.length && !nowTakes.length && !noLonger.length) {
                return;
            }

            different += gained.length + dropped.length + nowTakes.length + noLonger.length;
            var file = el('div', 'version-file');
            file.appendChild(el('p', 'version-path', path + (!old ? ' (new in this version)' : !fresh ? ' (no longer changed)' : '')));

            [['New in this version', gained, 'add'], ['No longer in it', dropped, 'del'],
                ['Now also takes out', nowTakes, 'del'], ['No longer takes out', noLonger, 'add']].forEach(function (part) {
                if (!part[1].length) {
                    return;
                }

                file.appendChild(el('p', 'version-label', part[0]));
                var lines = el('pre', 'version-lines ' + part[2]);
                setText(lines, part[1].slice(0, 40).join('\n') + (part[1].length > 40 ? '\n(and ' + (part[1].length - 40) + ' more lines)' : ''));
                file.appendChild(lines);
            });
            body.appendChild(file);
        });

        var summary = el('summary', 'version-summary', different
            ? 'Different from the version before: ' + different + (different === 1 ? ' line' : ' lines')
            : 'The same as the version before');
        box.appendChild(summary);

        if (different) {
            box.appendChild(body);
        } else {
            box.appendChild(el('p', 'field-note', 'This version would make the same edits as the one it replaced.'));
        }

        box.open = viewLevel() === 'detailed';

        return box;
    }

    function rejectChange(changeId, offerNext) {
        return api('/api/changes/' + changeId + '/reject', { method: 'POST', body: {} })
            .then(function () {
                // Kept before the page is asked to load again.
                var onward = offerNext ? walkOn(changeId) : null;
                var chat = conversationId;

                if (previewing === changeId) {
                    // The page shows a change that will never go live: back to the live page.
                    toPage('preview-end');
                    previewing = 0;
                    remember('preview-plan', null);
                }

                resetReview();

                // The reply's own line for it ("Ready to review below.") is no longer true: it
                // gives way to the line that says it was discarded, as it does to a publish.
                var old = app.querySelector('.outcome[data-change="' + Number(changeId) + '"]');

                if (old) {
                    old.remove();
                }

                // And the reply itself still says the change is made: it folds to one line.
                foldDiscardedReply(changeId);
                planOutcome('Discarded. Nothing was changed.', 'muted', changeId);
                var said = addMessage('agent', 'Discarded. Your site was never changed.');

                return Promise.all([loadChanges(), refreshJob()]).then(function () {
                    if (!stillAt(chat)) {
                        return 'elsewhere';
                    }

                    onward = onwardNow(onward);

                    // In a job the next one opens by itself, with the focus on its arrows: not
                    // while a new request is being typed, which would become a change to it.
                    if (onward && !prompt.value.trim()) {
                        return openWaitingChange(onward, false, 'next').then(function () {
                            focusStep('.review-next');

                            return 'opened';
                        });
                    }

                    var over = offerNext ? jobDecided() : '';

                    if (over) {
                        said.appendChild(el('p', 'reassure walk-over', over));
                    }

                    // Going through several waiting changes: the next is one press away.
                    var next = offerNext ? nextWaitingButton(changeId) : null;

                    if (next) {
                        said.appendChild(el('p', 'reassure', next.getAttribute('data-waiting-words')));
                        var row = el('div', 'card-actions');
                        row.appendChild(next);
                        said.appendChild(row);
                        scrollToEnd();
                    }

                    // The person who types keeps the focus and their words.
                    return onward ? 'elsewhere' : next;
                }).catch(function () { return null; });
            });
    }

    // Reject a change that failed its check and put the error, with the request, in the
    // message box, so the next try knows what went wrong.
    function askToFix(changeId, failed) {
        var first = failed[0];
        var problem = 'The last try did not pass the check before publishing: ' + first.path
            + (first.line ? ', line ' + first.line : '') + ': ' + first.message;

        return rejectChange(changeId).then(function () {
            prompt.value = first.kind === 'unfinished'
                ? (lastRequest ? lastRequest + '\n\n' : '') + 'The last draft waited for a fact: ' + (/"([^"]+)"/.exec(first.message) || ['', ''])[1] + '\nThe fact is: '
                : problem + (lastRequest ? '\n\nPlease try again: ' + lastRequest : '\n\nPlease fix it.');
            fitPrompt();
            prompt.focus();
        });
    }

    // What the tick beside each says: the kinds are the server's (src/Seo/AskFirst.php).
    var YES_WORDS = {
        'ask-robots': 'Yes, change robots.txt',
        'ask-training': 'Yes, change which AI companies may train on the site',
        'ask-noindex': 'Yes, change what search engines may list',
        'ask-canonical': 'Yes, change the canonical address',
        'ask-language': 'Yes, change the language versions',
        'ask-redirect': 'Yes, change where an address leads',
        'ask-address': 'Yes, change or take away an address',
        'ask-many': 'Yes, change all these pages at once',
        'ask-facts': 'Yes, these facts are right'
    };

