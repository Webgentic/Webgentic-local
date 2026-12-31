    /* In this part: Opening a conversation, joining one still running, and starting a new one. */
    /*
     * A conversation as it happened: each request, the agent's reply (the plan, with its files,
     * or its question), the editing step's summary, and what became of the change. The last
     * plan can still be carried out if nothing was made from it, and a change waiting for
     * review opens its review. held: its list was left in another browser, and waits for Carry on.
     * went: the draft a person went to with Next or Back, { id, way }: its card comes from that side.
     */
    function openConversation(id, held, went) {
        conversationId = id;
        remember('conversation', id);
        remember('held-chat', held ? id : null);
        resetWorkspace();
        welcome.hidden = true;
        setTitle();
        restoreDraft();

        api('/api/conversations/' + id).then(function (data) {
            var turns = data.turns || [];
            var byTurn = {};
            var waiting = null;
            var lastPlan = null;

            var answers = {};
            var ofPlan = data.plan_changes || [];

            (data.changes || []).forEach(function (change) {
                if (change.turn_id) {
                    byTurn[change.turn_id] = change;
                }

                // The newest one, unless another was asked for. A plan's drafts are worked from its card.
                if (change.status === 'proposed' && (ofPlan.indexOf(Number(change.id)) === -1 || Number(change.id) === pendingPreview) && (!waiting || Number(change.id) === pendingPreview || (change.id > waiting.id && Number(waiting.id) !== pendingPreview))) {
                    waiting = change;
                }
            });

            var goOn = null;
            var question = 0;
            stepHolds = 0;
            stepQuestion = '';
            stepQuestionOf = 0;

            turns.forEach(function (turn, index) {
                var next = turns[index + 1];
                var running = turn.status === 'queued' || turn.status === 'running';
                var last = !next;

                // A step still running on the server (started before a reload, or in another
                // tab): follow it from the start of its transcript, as if it had just begun.
                if (running && last && conversationId === id) {
                    if (turn.phase !== 'edit') {
                        addMessage('you', turn.prompt, turn.attachments || []);
                    }

                    rejoin(turn, byTurn[turn.id] || null, lastPlan, turn.step_id && data.job ? data.job.id : 0);

                    return;
                }

                if (turn.phase === 'edit') {
                    var reply = addMessage('agent', readable(turn.reply) || (turn.status === 'complete'
                        ? 'Made the change in a working copy, for review.'
                        : 'The change was started in a working copy.'));
                    var editMeta = replyFoot(readable(turn.reply), turnSeconds(turn), null, turn.usage, turn.recorded);

                    if (editMeta) {
                        reply.appendChild(editMeta);
                    }

                    if (byTurn[turn.id]) {
                        if (Number(byTurn[turn.id].id) > 0) {
                            reply.setAttribute('data-reply-change', String(Number(byTurn[turn.id].id)));
                        }

                        // Stopped by the person: the line below says so, and it is not a refusal.
                        if (byTurn[turn.id].status !== 'refused' || !wasStopped(turn.status, turn.failure_reason)) {
                            reply.appendChild(changeOutcome(byTurn[turn.id]));
                        }

                        if (byTurn[turn.id].status === 'rejected' && !byTurn[turn.id].replaced_by) {
                            foldDiscardedReply(byTurn[turn.id].id, reply);
                        }
                    }
                } else {
                    lastRequest = turn.prompt;
                    addMessage('you', turn.prompt, turn.attachments || []);

                    var parsed = parsePlan(turn.reply || '');
                    parsed.step = Number(turn.step_id) || 0;

                    // The AI asked something about a step that has no draft yet: the answer belongs to it.
                    // One that asked nothing does not take the answer another step still waits for.
                    // An answer that failed is no answer: the question still waits. One the person
                    // stopped lets it go, as Stop does.
                    if (parsed.step && (turn.status === 'complete' || wasStopped(turn.status, turn.failure_reason))) {
                        var noDraft = turn.status === 'complete' && !parsed.files.length && isToDo(data.job, parsed.step);
                        var asks = noDraft && asksSomething(parsed.plan || turn.reply);

                        if (asks || stepHolds === parsed.step) {
                            stepHolds = asks ? parsed.step : 0;
                            stepQuestion = asks ? parsed.plan || turn.reply : '';
                            stepQuestionOf = stepHolds;
                        }

                        question = noDraft && (asks || !question || stepHolds !== question) ? parsed.step
                            : question === parsed.step ? 0 : question;
                    }

                    // What the owner agreed to, when it was made: a part or a file left out stays out.
                    var made = next && next.phase === 'edit' ? byTurn[next.id] : null;
                    parsed.agreed = made && made.agreed && made.agreed.plan ? made.agreed : null;

                    if (turn.status === 'complete' && parsed.steps.length > 1 && !parsed.step) {
                        stepsCard(turn.prompt, parsed, last && !sameSteps(data.job, parsed.steps), sameSteps(data.job, parsed.steps) ? data.job : null);
                    } else if (turn.status === 'complete' && parsed.files.length && !(parsed.grouped && data.plan_id)) {
                        lastPlan = { request: turn.prompt, parsed: agreedPlan(parsed) };
                        // A plan nobody acted on, as the last thing said, can still be acted on.
                        // Not a step of a list that was stopped (Carry on there plans it again), or one left out.
                        // Drafts of other steps may wait meanwhile: they do not hold this one back.
                        // But the draft this step waits for does: the server would refuse it, and the list says why.
                        var heldBack = Boolean(parsed.step && data.job) && WebgenticPlan.heldByDraft(data.job.steps, 1 + data.job.steps.map(function (one) { return one.id; }).indexOf(parsed.step));
                        var open = !next && !heldBack && (parsed.step ? isToDo(data.job, parsed.step) : !waiting) && !stepIsOff(data.job, parsed.step);
                        var planned = planCard(turn.prompt, parsed, open, null, turnSeconds(turn), turn.usage, turn.recorded);
                        // A step planned while nobody was here goes on by itself, as agreed with the list.
                        goOn = open && last && parsed.step && isToDo(data.job, parsed.step) ? planned.go : null;
                    } else if (turn.reply) {
                        var answer = addMessage('agent', readable(turn.reply));
                        answerExtras(answer, turn.reply);
                        var answerMeta = replyFoot(readable(turn.reply), turnSeconds(turn), null, turn.usage, turn.recorded);

                        if (answerMeta) {
                            answer.appendChild(answerMeta);
                        }

                        answers[turn.id] = answer;
                    }
                }

                if (wasStopped(turn.status, turn.failure_reason)) {
                    // A list that was stopped says so itself, and has Carry on.
                    if (!(last && turn.step_id && data.job && data.job.stopped)) {
                        app.appendChild(el('p', 'st-muted', STOPPED_LINE));
                    }
                } else if (turn.failure_reason && !(last && turn.status === 'interrupted' && turn.step_id && data.job && data.job.stopped)) {
                    // The last step failed: it can be tried again from here.
                    var retry = null;

                    if (last && !running) {
                        if (turn.phase === 'edit' && stepIsOff(data.job, Number(turn.step_id) || 0)) {
                            retry = null;
                        } else if (turn.phase === 'edit' && lastPlan) {
                            retry = (function (plan) {
                                return function () { runEdit(plan.request, plan.parsed, null); };
                            }(lastPlan));
                        } else if (turn.phase !== 'edit' && turn.step_id) {
                            // A step is made as that step, or not at all: one left out since is not asked for again.
                            retry = data.job && data.job.steps.some(function (step) { return step.id === Number(turn.step_id) && step.state === 'todo'; })
                                ? (function (step) { return function () { startStep(step); }; }(Number(turn.step_id))) : null;
                        } else if (turn.phase !== 'edit') {
                            retry = (function (words) {
                                return function () { askAgain(words); };
                            }(turn.prompt));
                        }
                    }

                    addNotice('That did not finish', turn.failure_reason, '', retry);
                }
            });

            // An earlier plan with something waiting or live keeps its card.
            (data.plans_open || []).concat(data.plan_id || []).forEach(function (id) {
                showPlan(id, planAnswer(id, data.plan_turns, answers));
            });

            // Back after Publish reloaded the page: what went live, its Undo, the page it is on and
            // the next waiting change, each one press away.
            var saved = null;

            try {
                saved = JSON.parse(recall('published') || 'null');
            } catch (e) {
                saved = null;
            }

            remember('published', null);
            sayUndone();

            // A list goes on where it was: after a publish, a reload, or a drawer that was closed.
            heldList = held && data.job ? data.job.id : 0;
            var end = turns[turns.length - 1];
            heldPlan = heldList && goOn ? { step: Number(end.step_id), go: goOn } : null;
            goOn = heldList ? null : goOn;
            var resting = !end || (end.status !== 'queued' && end.status !== 'running');
            var goes = !heldList && Boolean(data.job && data.job.ready && data.job.next) && resting && !goOn && !(claudeLine.title && !claudeReady) && !noRequestsLeft();
            var asked = requestNumber;

            function goList(tries) {
                // Held by a question; not said while an answer is being worked on.
                if (conversationId === id && !turnRunning && heldByQuestion()) {
                    return;
                }

                if (!goes || conversationId !== id || turnRunning || requestNumber !== asked || !job || !job.ready || !job.next) {
                    return;
                }

                // Whether the AI can work, and how many requests are left, is still being read.
                if ((!claudeLine.title || dailyLimit < 0) && tries > 0) {
                    window.setTimeout(function () { goList(tries - 1); }, 300);
                } else if (!(claudeLine.title && !claudeReady) && !noRequestsLeft()) {
                    startStep(job.next);
                }
            }

            if (saved && saved.id) {
                loadChanges().then(function () {
                    publishedCard(saved, !waiting && !(data.job && data.job.next));
                    goList(30);
                });
            }

            // The draft the person was on, by its step; else the one that waits. Several drafts of
            // a list are looked at from the list, and none is opened over a step being made.
            var drafts = data.job ? data.job.steps.filter(function (step) { return step.state === 'review'; }) : [];
            var pressed = drafts.filter(function (step) { return pendingPreview && step.change_id === pendingPreview; })[0];
            var walked = pressed || drafts.filter(function (step) { return step.id === Number(recall('walk-at')); })[0];

            // Its preview loads the page again: the same one is opened then.
            if (pressed) {
                remember('walk-at', pressed.id);
            }

            var toOpen = walked ? walked.change_id : waiting ? Number(waiting.id) : 0;

            if (!walked && drafts.some(function (step) { return step.change_id === toOpen; }) && (drafts.length > 1 || goes || goOn || question || !resting)) {
                toOpen = 0;
            }

            renderJob(data.job);
            stepAsked = question;

            // The list was drawn before this was known: again, for the button that answers it.
            if (resting && !goOn && /\b(?:skip|leave)\b/i.test(stepQuestion)) {
                renderJob(data.job);
            }

            if (jobNode && toOpen) {
                jobNode.querySelector('details').open = false;
            }

            if (goOn) {
                goOn.click();
            }

            if (went && went.id === toOpen) {
                openReview(went.id, went.way);
            } else if (toOpen) {
                openReview(toOpen, cameNext(toOpen));
            }

            if (!(saved && saved.id)) {
                goList(30);
            }

            // The request ended while no page of the site was open: say how.
            sayTurn(turns.length ? (turns[turns.length - 1].status === 'complete' ? 'ready' : 'stopped') : 'none', true);
            loadConversations();
            scrollToEnd();
        }).catch(function () {
            // The conversation is gone (deleted, or another account's): start fresh.
            sayTurn('none', true);
            remember('conversation', null);
            conversationId = null;
            welcome.hidden = false;
            setTitle();
        });
    }

    /*
     * Follow a step that is still running on the server. The live reply starts from the
     * step's own start time, so the clock reads the same in every tab.
     */
    function rejoin(turn, change, plan, list) {
        requestNumber++;
        var editing = turn.phase === 'edit';
        var live = addLive(editing ? 'Still making the change in a working copy.' : 'Still working out what to change.',
            turn.started_at ? turn.started_at * 1000 : null);
        // The page follows the edits (rejoined, it catches up to the newest place).
        live.follow = editing;

        if (!editing) {
            lastRequest = turn.prompt;
        }

        followTurn(turn.id, change ? change.id : null, live, list).then(function (result) {
            if (editing) {
                finishEdit(plan ? plan.request : lastRequest, plan ? plan.parsed : null, null, result, live);
            } else {
                handlePlan(turn.prompt, result, live, Number(turn.step_id) || 0);
            }
        }).catch(function (error) {
            live.stopClock();
            live.node.remove();
            addNotice('Could not follow the request', error.message + ' It may still be running: reopen the conversation to check.');
        });
    }

    // From the Menu, the N key and the list of conversations.
    function newConversation() {
        conversationId = null;
        remember('conversation', null);
        remember('new-chat', 1);
        remember('plan-new', null);
        goneFromFirst(null);
        resetWorkspace();
        welcome.hidden = false;
        setRail(false);
        renderConversations();
        setTitle();
        restoreDraft();
        prompt.focus();
    }

    /*
     * What the person was typing is kept for this tab, per conversation, so a reload (the
     * drawer reloads the page to show a published change or a preview) does not lose it.
     */
    function draftKey() {
        return 'draft-' + (conversationId || 'new');
    }

    function saveDraft() {
        remember(draftKey(), prompt.value.trim() ? prompt.value : null);
    }

    function restoreDraft() {
        prompt.value = recall(draftKey()) || '';
        fitPrompt();
    }

    prompt.addEventListener('input', saveDraft);

    [document.getElementById('menu-new'), headerNew].forEach(function (way) {
        way.addEventListener('click', function () {
            setMenu(false);
            showView(null);
            newConversation();
        });
    });
    document.getElementById('list-new').addEventListener('click', newConversation);

