    /* In this part: A large job made in steps: the list, Stop, and what became of each step. */
    /* ------------------------------------------------ a large job in steps -- */

    // The conversation's list of steps, as the server has it; the step a plan was asked for and
    // not made yet (a question back from the AI keeps it); a change to be fixed once.
    var job = null;
    var jobNode = null;
    var stepAsked = 0;
    // The step whose question holds the list: while it is stepAsked too, no step starts by itself.
    var stepHolds = 0;
    // The words a step asked with, and that step.
    var stepQuestion = '';
    var stepQuestionOf = 0;
    // The request at work, or the last one, was a step of the list and not the person's own words.
    var stepAlone = false;
    var fixOnce = 0;
    var STEP_STATES = { todo: 'To do', making: 'Being made', review: 'Draft, waiting for you', live: 'Published', undone: 'Undone',
        rejected: 'Discarded', skipped: 'Left out' };
    // The mark before those words, on every list renderJob() draws.
    WebgenticPlan.marks(app, icon);
    // The plan that waits for Start on this screen, or null.
    var waitingPlan = null;

    /*
     * A plan that waits is kept for this tab, with its ticks, so a reload or a closed drawer does
     * not lose it. A plan the AI made is also in the conversation; one made in code is only here.
     */
    function planKey() {
        return 'plan-' + (conversationId || 'new');
    }

    function keptPlan() {
        try {
            return JSON.parse(recall(planKey()) || 'null');
        } catch (e) {
            return null;
        }
    }

    /*
     * A list of steps, before the person agrees to it: `open` offers the tick boxes and Start.
     * `started` is the list the server keeps from it, if there is one: what was left out shows.
     */
    function stepsCard(request, parsed, open, started) {
        var kept = open ? keptPlan() : null;
        // One plan in groups, as the AI wrote it: a step of a group needs no other step, so the
        // person can agree to some groups and not to others. A plain list is a chain, as before.
        var groups = WebgenticPlan.groupsOf(parsed.groups, parsed.groupOf, parsed.steps.length);
        var given = !groups.length ? parsed.steps : parsed.steps.map(function (text, index) {
            return { title: text, group: parsed.groupOf[index], after: 0 };
        });
        var plan = {
            title: parsed.title,
            plan: parsed.plan,
            groups: groups,
            steps: WebgenticPlan.withTicks(WebgenticPlan.toSteps(given), kept ? kept.steps : (started ? started.steps : []))
        };

        function keep() {
            remember(planKey(), JSON.stringify({ title: plan.title, plan: plan.plan, steps: plan.steps }));
        }

        var card = WebgenticPlan.card({ el: el, button: button, setText: setText, richText: richText }, plan, {
            open: open,
            ready: claudeReady ? true : (claudeLine.title ? false : null),
            note: (groups.length ? 'This makes drafts. Nothing goes on your site until you publish, and each change has its own Undo.'
                : 'You review and publish each step, and each has its own Undo.') + ' To change the list, say what should be different.',
            onChange: keep,
            onStart: function (steps, fail) {
                if (turnRunning) {
                    fail('Another request is running. Wait for it, or press Stop first.');

                    return;
                }

                var key = planKey();
                var chat = 0;
                var made = false;
                ensureConversation(request).then(function (id) {
                    chat = id;

                    // Every step is sent, with the positions left out: the list on the server then
                    // has the same words as this one, and is not offered a second time.
                    // known_job: the unfinished list shown here, so that one started in another tab is not stopped unseen.
                    var needs = WebgenticPlan.needs(steps);

                    return api('/api/jobs', { method: 'POST', body: { conversation_id: id, title: plan.title, request: request,
                        known_job: job && !job.stopped ? job.id : 0,
                        steps: steps.map(function (step) { return step.title; }), left_out: WebgenticPlan.leftOut(steps),
                        pages: needs.pages, after: needs.after } });
                }).then(function (data) {
                    made = true;
                    remember(key, null);
                    // Another conversation was opened meanwhile: the list waits in its own.
                    if (conversationId !== chat) {
                        return;
                    }

                    remember(planKey(), null);
                    waitingPlan = null;
                    card.settle();
                    renderJob(data.job);
                    startStep(data.job.next);
                    jobNode.querySelector('summary').focus({ preventScroll: true });
                }).catch(function (error) {
                    // The list is on the server: it is read again from there, and not started twice.
                    if (made) {
                        refreshJob();

                        return;
                    }

                    // An answer without words, or none at all, is not explained by the browser's own.
                    var told = false;
                    // With no conversation, Start itself was never sent: then it is certain.
                    var unsent = !chat;
                    var say = function () {
                        if (!told) {
                            told = true;
                            fail(error.data && error.data.message ? error.message
                                : (error.status === 401 ? 'You are signed out. Nothing was started. Reload the page and sign in: the plan is kept.'
                                    // No answer is not a refusal: the server may have started the list
                                    // and only its answer was lost, so these words claim neither.
                                    : (unsent ? 'The server did not answer as it should. Nothing was started. Press Start to try again.'
                                        : 'The server did not answer, so it is not certain that the plan started. If no list shows here, press Start to try again.')));
                        }
                    };

                    // The conversation may have its number by now: the plan goes with it.
                    if (chat && conversationId === chat) {
                        remember(key, null);
                        keep();
                        // A list started in another tab is shown before Start is offered again. The
                        // plan does not wait for that longer than 5 seconds.
                        refreshJob(true).then(say, say);
                        window.setTimeout(say, 5000);

                        return;
                    }

                    say();
                });
            }
        });

        if (open) {
            waitingPlan = card;
            keep();
        }

        welcome.hidden = true;
        app.appendChild(card.node);

        return card;
    }

    // True for a turn that made a step of a list that was stopped: the list says so and has
    // Carry on, so there is nothing more to say and nothing to try again.
    function stoppedStep(step) {
        return Boolean(step && job && job.stopped);
    }

    // True for a step that is not made any more: its list was stopped, or it was left out.
    function stepIsOff(list, id) {
        return Boolean(id && list) && (list.stopped || list.steps.some(function (step) { return step.id === id && step.state === 'skipped'; }));
    }

    // The draft that is open on the screen, or 0: a review that was closed leaves its number behind.
    function readingDraft() {
        return reviewPanel.hidden ? 0 : Number(reviewChangeId) || 0;
    }

    // The step whose question waited has its answer, or came to nothing.
    function forgetStep(step) {
        stepAsked = stepAsked === step ? 0 : stepAsked;
        renderReviseChip();
    }

    // True for a reply with a question in it; the question mark in an address is not one.
    function asksSomething(words) {
        return /[?\uFF1F\u061F](?![\w=&%\/#-])/.test(String(words || ''));
    }

    // True for a question whether the AI itself is to leave the page or the step out: "Should the
    // menu skip this page?" is about the site. "It" can be a phone number or a title: it counts
    // only when the question goes on to the next page or step.
    function asksToLeaveOut(words) {
        var onward = ' and (?:go|move|carry) on';
        var next = ' to (?:step \\d|the (?:(?!of\\b|rest\\b)[\\w\'&-]+ ){1,4}(?:page|step)\\b)';
        var own = '\\b(?:(?:shall|should|can|could|may|if|rather) (?:we|I)|you (?:want|like|prefer)(?: me| us)? to)(?:\\b.{0,200}? or)? ';
        var whole = new RegExp(own + '(?:skip (?:this|that|the) (?:page|step)|leave (?:this|that|the) (?:page|step) (?:out|alone|as (?:it )?is))(?=\\W*$|,? or\\b| for now\\b|,?' + onward + '\\b)', 'i');
        var meant = new RegExp(own + '(?:skip (?:it|this|that)|leave (?:it|this|that) (?:out|alone|as (?:it )?is))' + onward + next, 'i');

        return (String(words || '').match(/[^.!?\n]*\?/g) || []).some(function (question) {
            return whole.test(question) || meant.test(question);
        });
    }

    // The step that asked to be left out, while the server still has it without a draft; or 0.
    function stepToLeave() {
        return questionWaits() && stepQuestionOf === stepAsked && asksToLeaveOut(stepQuestion) ? stepAsked : 0;
    }

    // One press answers that question: the step is left out, and the list goes on.
    function leaveOutAndGoOn(id, press) {
        press.disabled = true;

        return updateJob({ 'do': 'skip', step_id: id }, press).then(function (now) {
            if (now) {
                stepAsked = stepAsked === id ? 0 : stepAsked;
                carryOn();
            }
        });
    }

    // True while a step waits for the person's answer.
    function questionWaits() {
        return stepAsked > 0 && stepHolds === stepAsked && isToDo(job, stepAsked);
    }

    // The same, and the list says which step asked and where the answer goes.
    function heldByQuestion() {
        if (!questionWaits()) {
            return false;
        }

        if (jobNode && !jobNode.querySelector('.job-asks')) {
            var at = job.steps.map(function (step) { return step.id; }).indexOf(stepAsked) + 1;
            jobNode.insertBefore(el('p', 'quiet-outcome job-asks', 'Step ' + at + ' asked a question. Type your answer in the message box.'), jobNode.querySelector('.card-actions'));
        }

        return true;
    }

    // True for a step that has no draft yet and may still get one.
    function isToDo(list, id) {
        return Boolean(list) && !list.stopped && list.steps.some(function (step) { return step.id === id && step.state === 'todo'; });
    }

    function isMaking(list) {
        return Boolean(list) && !list.stopped && list.steps.some(function (step) { return step.state === 'making'; });
    }

    // The request Stop was pressed for, until it was reached; no step starts meanwhile. -1: none.
    var stopAsked = -1;

    // The turn has a moment between the press that starts it and its number: wait for that. Only
    // the request that ran when Stop was pressed: one sent since is another, and goes on.
    function stopTurn(tries, asked) {
        if (asked !== requestNumber) {
            stopAsked = -1;
            stopButton.disabled = false;

            return;
        }

        if (currentStop) {
            stopAsked = -1;
            currentStop();
        } else if (turnRunning && tries > 0) {
            stopButton.disabled = true;
            window.setTimeout(function () { stopTurn(tries - 1, asked); }, 250);
        } else {
            stopAsked = -1;
            stopButton.disabled = false;
        }
    }

    /*
     * The round Stop has one meaning: what is being made stops, and nothing starts after it. While
     * a step of a list is being made the list stops first, so the next step cannot start in
     * between. An ordinary request in a conversation that has a list leaves the list alone.
     */
    function stopWork() {
        var asked = requestNumber;
        stopAsked = asked;
        var list = currentStop && currentStop.list;

        // The step at work is of a list in another chat: that list stops, or it would start the
        // step again when its chat is opened.
        if (list && (!job || job.id !== list)) {
            stopButton.disabled = true;
            api('/api/jobs/' + list, { method: 'POST', body: { 'do': 'stop' } }).catch(function () {
                // It could not be stopped: what runs now is stopped all the same.
            }).then(function () { stopTurn(40, asked); });

            return;
        }

        if (!job || job.stopped) {
            stopTurn(40, asked);

            return;
        }

        stopButton.disabled = true;
        (isMaking(job) ? Promise.resolve(job) : refreshJob()).then(function (now) {
            if (!isMaking(now)) {
                return null;
            }

            stepAsked = 0;

            return updateJob({ 'do': 'stop' }, stopButton);
        }).catch(function () {
            // The list could not be read or stopped: what runs now is stopped all the same.
        }).then(function () { stopTurn(40, asked); });
    }

    // Change the list on the server; the press works again, with the reason, when that failed.
    function updateJob(body, press) {
        var id = conversationId;
        // A pressed button is turned off while it is asked, and loses the focus by that.
        var held = Boolean(jobNode) && jobNode.contains(press);

        return api('/api/jobs/' + job.id, { method: 'POST', body: body }).then(function (data) {
            // Another conversation was opened in the meantime: its list stays as it is.
            if (conversationId !== id) {
                return null;
            }

            renderJob(data.job);

            if (held && document.activeElement === document.body) {
                jobNode.querySelector('summary').focus({ preventScroll: true });
            }

            return data.job;
        }, function (error) {
            press.disabled = false;
            addNotice('The list was not changed', error.message);

            return null;
        });
    }

    function sameSteps(data, steps) {
        var plain = function (words) { return String(words).replace(/\s+/g, ' ').trim().slice(0, 100); };

        return Boolean(data) && data.steps.map(function (step) { return plain(step.title); }).join('|') === steps.map(plain).join('|');
    }

    // The chat whose list was stopped, or left, with steps still to make: the server says which.
    var listLeft = 0;
    // The list this browser was brought back to: nothing of it starts before the person says so.
    var heldList = 0;
    // Its step that was planned while nobody was there, and the press that makes that plan; else null.
    var heldPlan = null;

    /*
     * A browser that remembers no chat opens on the list that was stopped, or was at work when its
     * browser was closed. Not over something begun meanwhile, nor after New was pressed in this tab.
     */
    function backToList() {
        if (listLeft && !conversationId && !turnRunning && !waitingPlan && !welcome.hidden && !prompt.value && !recall('new-chat')) {
            openConversation(listLeft, true);
        }
    }

    // Go on with the list from where it was left: only the steps with no draft are made. With no
    // AI to make them the list stays as it is, and says so.
    function carryOnFrom(press, tries) {
        var left = tries === undefined ? 30 : tries;

        // Whether the AI can work is still being read: the press waits for that, and is not lost.
        if (!claudeLine.title && left > 0) {
            press.disabled = true;
            window.setTimeout(function () {
                if (jobNode && jobNode.contains(press)) {
                    press.disabled = false;
                    carryOnFrom(press, left - 1);
                }
            }, 300);

            return;
        }

        var why = claudeLine.title && !claudeReady ? 'The AI is not signed in, so no step can be made now.'
            : noRequestsLeft() ? 'You have no requests left today, so no step can be made now.' : '';

        if (why) {
            var line = jobNode.querySelector('.job-cannot') || el('p', 'quiet-outcome job-cannot');
            line.setAttribute('role', 'status');
            jobNode.insertBefore(line, press.parentNode);
            line.textContent = why + (job.steps.some(function (step) { return step.state === 'review'; }) ? ' You can still publish the drafts that are ready.' : '');

            return;
        }

        press.disabled = true;

        if (!job.stopped) {
            if (heldPlan) {
                var planned = heldPlan.go;
                heldList = 0;
                heldPlan = null;
                remember('held-chat', null);
                planned.click();
            } else {
                startStep(job.next);
            }

            return;
        }

        updateJob({ 'do': 'go' }, press).then(function (now) { if (now && now.next) { startStep(now.next); } });
    }

    // The list with what became of each step, kept as the last thing above the review.
    function renderJob(data) {
        job = data || null;
        // A step left out, made or discarded meanwhile has no plan to go on with.
        heldPlan = heldPlan && isToDo(job, heldPlan.step) ? heldPlan : null;
        // Drawn again under the person's finger: the focus stays on the list.
        var held = Boolean(jobNode) && jobNode.contains(document.activeElement);

        if (jobNode) {
            jobNode.remove();
            jobNode = null;
        }

        if (!job) {
            return;
        }

        var making = job.steps.some(function (step) { return step.state === 'making'; });
        var drafts = job.steps.filter(function (step) { return step.state === 'review'; });
        // Nothing left to make: there is nothing to stop, and nothing to carry on with.
        var left = job.steps.some(function (step) { return step.state === 'todo'; });
        jobNode = el('section', 'card job-card');
        jobNode.setAttribute('aria-label', 'Steps: ' + job.title);
        jobNode.setAttribute('data-job', String(job.id));
        var fold = el('details');
        // One line while a draft is open under it, or the only one is about to be; else the list,
        // which is where the drafts are looked at one by one.
        var reading = readingDraft();
        fold.open = making ? !reading : drafts.length !== 1 && !drafts.some(function (step) { return step.change_id === reading; });
        var head = el('summary');
        head.appendChild(el('span', 'job-title', job.title));
        head.appendChild(el('span', 'st-muted', WebgenticPlan.heading(heldPlan ? Object.assign({}, job, { next: heldPlan.step }) : job)));
        fold.appendChild(head);
        var list = el('ol', 'job-steps');
        job.steps.forEach(function (step, index) {
            var item = el('li', 'job-step is-' + step.state);
            item.setAttribute('data-step', step.id + ' ' + step.state);
            item.appendChild(el('span', 'job-words', step.title));
            var line = el('span', 'job-state');
            line.appendChild(el('span', step.state === 'live' ? 'st-ok' : step.state === 'review' ? 'st-warn' : 'st-muted', job.stopped && step.state === 'making' ? 'Stopping' : STEP_STATES[step.state] || ''));

            function act(words, run) {
                var press = button(words, 'quiet', function () { press.disabled = true; run(press); });
                press.setAttribute('aria-label', words + ': ' + step.title);
                line.appendChild(press);
            }

            if (step.state === 'live' && step.change_id) {
                act('Undo', function (press) { revert(step.change_id, step.title, press); });
            } else if (step.state === 'review' && step.change_id) {
                act('Review', function () { reviewDraftOf(step); });
            } else if ((step.state === 'rejected' || step.state === 'undone') && !job.stopped && !making && !WebgenticPlan.heldByDraft(job.steps, index + 1)) {
                act('Make it again', function () { startStep(step.id); });
            } else if (step.state === 'todo' && !job.stopped) {
                act('Leave out', function (press) { stepAsked = stepAsked === step.id ? 0 : stepAsked; updateJob({ 'do': 'skip', step_id: step.id }, press); });
            }

            item.appendChild(line);
            list.appendChild(item);
        });
        fold.appendChild(list);
        jobNode.appendChild(fold);
        var row = el('div', 'card-actions');
        // Outside the fold: nothing more is made until the person decides on that draft.
        var waits = WebgenticPlan.waiting(job);

        if (waits) {
            var holder = job.steps[waits.at - 1];
            jobNode.appendChild(el('p', 'card-desc', waits.words));
            var look = button('Review step ' + waits.at, '', function () {
                // It is open already: its card keeps the notes and the ticks.
                if (readingDraft() === holder.change_id) {
                    reviewPanel.scrollIntoView({ block: 'start' });
                } else {
                    reviewDraftOf(holder);
                }
            });
            look.setAttribute('aria-label', 'Review step ' + waits.at + ': ' + holder.title);
            row.appendChild(look);
        }

        // While a step is being made the round Stop in the message box is the one Stop, and Carry
        // on waits until that step has come to rest.
        if (job.stopped && left && !making) {
            row.appendChild(button(WebgenticPlan.carryWords(job), 'primary', function (event) { carryOnFrom(event.currentTarget); }));
        } else if (!job.stopped && left && !making) {
            var leaves = stepAsked ? stepToLeave() : 0;

            if (leaves) {
                var more = job.steps.some(function (step) { return step.state === 'todo' && step.id !== leaves; });
                row.appendChild(button(more ? 'Leave it out and carry on' : 'Leave it out', 'primary', function (event) { leaveOutAndGoOn(leaves, event.currentTarget); }));
                row.appendChild(button('Make it anyway', '', function () { startStep(leaves); }));
            } else if (job.next && heldList === job.id) {
                row.appendChild(button(WebgenticPlan.carryWords(heldPlan ? Object.assign({}, job, { next: heldPlan.step }) : job), 'primary', function (event) { carryOnFrom(event.currentTarget); }));
            } else if (job.next) {
                row.appendChild(button('Make step ' + (1 + job.steps.map(function (step) { return step.id; }).indexOf(job.next)), 'primary', function () { startStep(job.next); }));
            }

            row.appendChild(button('Stop', waits ? 'quiet' : '', function (event) {
                event.currentTarget.disabled = true;
                updateJob({ 'do': 'stop' }, event.currentTarget).then(function (now) { stepAsked = now ? 0 : stepAsked; });
            }));
        }

        if (row.childNodes.length) {
            jobNode.appendChild(row);
        }

        app.appendChild(jobNode);
        heldByQuestion();
        // The line above the message box says whether a message is an answer.
        renderReviseChip();

        if (held) {
            head.focus({ preventScroll: true });
        }
    }

    // anyway: ask the server even when no list is shown here.
    function refreshJob(anyway) {
        var id = conversationId;

        return !job && !anyway ? Promise.resolve(null) : api('/api/conversations/' + id).then(function (data) {
            if (conversationId === id) {
                renderJob(data.job);
            }

            return data.job;
        }).catch(function () { return null; });
    }

    // The draft of one step, opened from the list. Its step is remembered, not its draft, which
    // may become another one: a preview loads the page again, and this one is opened again then.
    function reviewDraftOf(step) {
        remember('walk-at', step.id);
        openWaitingChange({ id: step.change_id, conversation_id: conversationId });
    }

    /*
     * A step has come to rest: the next one that may start by itself starts, while the drafts
     * wait. The list is read from the server, never from the copy here, because Stop, or another
     * tab, may have changed it. Otherwise `rest` is called with the list, or null when it could
     * not be read. A draft the person is reading stays open.
     */
    function carryOn(rest) {
        var id = conversationId;
        var asked = requestNumber;

        return refreshJob().then(function (now) {
            if (conversationId !== id || requestNumber !== asked || turnRunning) {
                return;
            }

            // The open draft is not drawn again, but its "1 of 4" counts the draft that was made now.
            renderReviewStep();

            if (!heldByQuestion() && now && now.ready && now.next && stopAsked !== requestNumber) {
                startStep(now.next);

                return;
            }

            // Another tab began the next step first: look again until that one has come to rest.
            if (isMaking(now)) {
                window.setTimeout(function () {
                    if (conversationId === id && requestNumber === asked && !turnRunning) {
                        carryOn(rest);
                    }
                }, 3000);

                return;
            }

            if (rest) {
                rest(now);
            }
        });
    }

    // Plan one step and make it: it was agreed to with the list, and still waits for review.
    function startStep(id) {
        var index = job ? job.steps.map(function (step) { return step.id; }).indexOf(id) : -1;

        if (index === -1) {
            return;
        }

        // Stop was pressed and is still on its way: the list keeps the step, with its button.
        if (stopAsked === requestNumber) {
            renderJob(job);

            return;
        }

        var words = 'Step ' + (index + 1) + ': ' + job.steps[index].title;
        heldList = 0;
        heldPlan = null;
        remember('held-chat', null);
        job.steps[index].state = 'making';
        job.next = 0;
        renderJob(job);
        askClaude(words, '', null, id);
        window.setTimeout(refreshJob, 1500);
    }

    // A published, rejected or undone change, as a line under the step that made it.
    function changeOutcome(change) {
        var block = el('div', 'confirm-block outcome');
        block.setAttribute('data-change', String(Number(change.id) || 0));

        function say(tone, words, rest) {
            var line = el('p');
            line.appendChild(el('span', 'st-' + tone, words));

            if (rest) {
                line.appendChild(el('span', null, ' ' + rest));
            }

            block.appendChild(line);
        }

        switch (change.status) {
            case 'applied':
                // Only what Publish did: the owner may have put a draft live by hand since.
                say('ok', (change.drafts ? change.drafts.head : 'Published') + '.', when(change.decided_at) + '.');
                var actions = el('div', 'card-actions');
                actions.appendChild(button('Undo', '', function (event) {
                    var control = event.currentTarget;
                    control.disabled = true;
                    revert(change.id, change.title || '', control);
                }, 'undo'));
                block.appendChild(actions);
                break;
            case 'reverted':
                say('muted', 'Published, then undone.');
                break;
            case 'rejected':
                if (change.replaced_by) {
                    say('muted', 'Replaced by a new version.', 'This one was never published.');
                } else {
                    say('muted', 'Discarded.', 'Your site was never changed.');
                }
                break;
            case 'refused':
                say('err', 'Not offered for review.', 'Nothing was changed.');
                break;
            case 'revert_conflict':
                say('warn', 'Published.', 'An undo was stopped by a later edit.');
                break;
            default:
                say('muted', 'Ready to review below.');
        }

        return block;
    }

    /*
     * The server said yes: the Publish button says Done, with a tick, where it was pressed. It is a
     * picture of the button, laid over its place, so the published line and its Undo wait for
     * nothing. It takes a second press on that spot, so that press cannot publish the next draft.
     */
    function sayDone(pressed) {
        var at = pressed.getBoundingClientRect();

        if (!at.width) {
            return;
        }

        var done = el('span', 'btn-primary publish-done');
        done.setAttribute('aria-hidden', 'true');
        done.appendChild(icon('check'));
        done.appendChild(el('span', null, 'Done'));
        done.style.left = at.left + 'px';
        // From below: the window on the website draws in from its top while this is there.
        done.style.bottom = window.innerHeight - at.bottom + 'px';
        done.style.width = at.width + 'px';
        done.style.height = at.height + 'px';
        document.body.appendChild(done);
        // As long as its wait and its fade in app.css. A timer, so it also goes when nothing moves.
        window.setTimeout(function () { done.remove(); }, 500);
    }

    // A published line that stays on the screen: the job whose Fix made the draft can
    // put its way back in the line's row.
    function tellPublished(change, row) {
        siteHooks.forEach(function (hook) {
            if (change && hook.onPublished) {
                hook.onPublished(change, row);
            }
        });
    }

