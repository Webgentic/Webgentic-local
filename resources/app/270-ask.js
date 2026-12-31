    /* In this part: Asking the AI and following the turn as it runs. */
    // ownStep: a step of the list, which was agreed to with the list. It may start by itself, so it
    // takes nothing the person is preparing: the words in the box, the files, the place pointed at,
    // and the draft that is open, with its notes and ticks.
    function askClaude(text, note, keptContext, ownStep) {
        requestNumber++;
        stepAlone = Boolean(ownStep);
        var files = ownStep ? [] : attachments.filter(function (a) { return a.state === 'ready'; });
        var ids = files.map(function (a) { return a.uploadId; });
        var shown = files.map(function (a) { return { name: a.name, thumb: a.thumb, kind: a.thumb ? 'image' : '' }; });
        var context = keptContext || currentContext();

        if (ownStep) {
            context.element = null;
        }

        workingOn = context.element && context.element.selector
            ? { selector: context.element.selector, text: context.element.text || '' }
            : null;

        if (!ownStep) {
            prompt.value = '';
            saveDraft();
            fitPrompt();
            composerNote('');
        }

        // Nor does the answer to a step's question take the open draft.
        if (!(ownStep || questionWaits()) || !readingDraft()) {
            resetReview();
        }

        var mine = addMessage('you', text, shown);

        if (note) {
            metaRow(mine).appendChild(el('span', 'meta-tag text-only handed-over', note));
        }

        if (context && context.element && context.element.text) {
            metaRow(mine).appendChild(el('span', 'meta-tag text-only', 'Pointing at “' + firstSentence(context.element.text, 80) + '”'));
        }

        // The pointer belongs to this request; the next one starts without it.
        requestContext = context;

        if (!ownStep) {
            pointedAt = null;
            renderContext();
        }

        var live = addLive('Working out what to change.');
        var step = ownStep || stepAsked;

        var chat = 0;

        ensureConversation(text).then(function (id) {
            chat = id;

            return runTurn({ conversation_id: id, phase: 'plan', prompt: text, attachments: ids, context: context, step_id: step }, live, function () {
                usedToday++;
                renderRequestsLeft();
            });
        }).then(function (result) {
            if (!ownStep) {
                attachments = [];
                renderAttachments();
            }

            handlePlan(text, result, live, step);
        }).catch(function (error) {
            // With no AI connected the checks in code answer with a plan, under the same words.
            if (ownStep || step || ids.length || !chat) {
                throw error;
            }

            return fromChecks({ conversation_id: chat, request: text }, live).then(function (made) {
                if (!made) {
                    throw error;
                }
            }, function () {
                throw error;
            });
        }).catch(function (error) {
            // An answer the person typed stays with the step that asked, while that step can take it.
            if (ownStep || !isToDo(job, step)) {
                forgetStep(step);
            }

            refreshJob().then(function (now) {
                if (now && !isToDo(now, step)) {
                    forgetStep(step);
                }
            });
            live.stopClock();
            live.node.remove();

            // Stopped before the step had begun.
            if (ownStep && stoppedStep(step)) {
                mine.remove();

                return;
            }

            // Another tab began this list's step first: this one follows it. An answer the person
            // typed goes back in the box instead, below.
            if (ownStep && /is running|already working|being made|waiting for review/.test(String(error.message || ''))) {
                if (!readingDraft()) {
                    openConversation(conversationId);

                    return;
                }

                // Opening the chat again would close the draft being read, with its notes and ticks.
                mine.remove();
                refreshJob().then(function (now) {
                    var state = now ? (now.steps.filter(function (one) { return one.id === step; })[0] || {}).state : '';
                    // "Make it again" of a step that was discarded or undone, and it still is: it was
                    // refused, whatever else is being made there.
                    var again = Boolean(now) && !now.stopped && (state === 'rejected' || state === 'undone');

                    if (now && !again && (isMaking(now) || !isToDo(now, step))) {
                        carryOn();

                        return;
                    }

                    // An ordinary request runs there: the step is still to do, and asking again at
                    // once would only be refused again.
                    addNotice('That did not start', error.message, '', function () { startStep(ownStep); });

                    // Another step is being made there: the list here follows it all the same.
                    if (again && isMaking(now)) {
                        carryOn();
                    }
                });

                return;
            }

            // The request did not start, so the text and the files stay where they were.
            mine.remove();

            if (!ownStep) {
                prompt.value = text;
                saveDraft();
                fitPrompt();
            }

            // Trying again cannot help with the day's limit or a pause, so no Try again then. The
            // limit was reached elsewhere (another tab, another device): the count here catches up.
            if (/the most the owner allows/.test(String(error.message || '')) && dailyLimit > 0) {
                usedToday = Math.max(usedToday, dailyLimit);
                renderRequestsLeft();
            }

            addNotice(ownStep ? 'That did not start' : 'Your request was not sent', error.message, '', retryCannotHelp(error.message) ? null : function () {
                if (ownStep) {
                    startStep(ownStep);
                } else {
                    composer.requestSubmit();
                }
            });
        });
    }

    // A plan the server makes from the checks in code, with no AI. False when it makes none:
    // an AI is there to take the request, or there is no content to read.
    function fromChecks(ask, live) {
        return api('/api/offers', { method: 'POST', body: ask }).then(function (made) {
            if (!made.plan_id && !made.words) {
                return false;
            }

            if (conversationId === ask.conversation_id) {
                live.stopClock();
                live.finish(made.words);

                if (made.plan_id) {
                    showPlan(made.plan_id, live.node);
                }

                loadConversations();
            }

            return true;
        });
    }

    var offerPressed = false;

    // A suggestion of the opening screen, pressed once: its plan is there at once.
    function pressOffer(offer) {
        if (turnRunning || offerPressed) {
            return;
        }

        offerPressed = true;
        resetReview();
        var mine = addMessage('you', offer.words, []);
        var live = addLive('Looking at what the checks found.');
        var gone = function () {
            live.stopClock();
            live.node.remove();
        };

        ensureConversation(offer.words).then(function (id) {
            return fromChecks({ conversation_id: id, request: offer.words, offer: true, only: offer.only }, live);
        }).then(function (made) {
            if (!made) {
                gone();
                mine.remove();
                addNotice('That did not work', 'The pages of this site could not be read. Try again in a moment.', '', null);
            }
        }).catch(function (error) {
            gone();
            addNotice('That did not work', error.message, '', null);
        }).then(function () {
            offerPressed = false;
        });
    }

    // What became of a draft, on the card of the plan it was made from: a step's own card, an
    // ordinary draft's own card, and no card for a draft that has none. Said once.
    function planOutcome(text, tone, changeId) {
        var step = job ? job.steps.filter(function (one) { return one.change_id === Number(changeId); })[0] : null;
        var footer = step ? stepFooters[step.id] : draftFooters[Number(changeId)];

        if (footer) {
            footer.textContent = '';
            footer.appendChild(el('p', 'st-' + tone, text));
        }

        delete draftFooters[Number(changeId)];
    }

    function resetReview() {
        spotAt = -1;
        reviewPanel.hidden = true;
        reviewPanel.classList.remove('just-arrived');
        reviewPanel.textContent = '';
        setReviewWaiting(false);
        setReviseTarget(null);
        setTitle();
    }

    /*
     * Start a turn and follow its transcript until it ends.
     *
     * POST /api/turns returns a turn id at once and the turn runs in its own process on the
     * server, so a long turn does not need a long HTTP request. The transcript is read by
     * byte offset every 0.7 seconds, one request at a time, and the reply is shown as it is
     * written: `delta` events carry the words of the text being written now, and each complete
     * message from the agent replaces them with the finished text and names the tools it used.
     */
    function runTurn(body, live, onStarted) {
        var list = body.step_id && job ? job.id : 0;
        setRunning(true);

        return api('/api/turns', { method: 'POST', body: body }).then(function (started) {
            if (onStarted) {
                onStarted(started);
            }

            if (live && live.played) {
                live.played(started.recorded);
            }

            if (live && live.usually && started.typical_seconds) {
                live.usually(started.typical_seconds);
            }

            return followTurn(started.turn_id, started.change_id || null, live, list);
        }, function (error) {
            setRunning(false);
            // Not at once: a page being left cuts its requests off too, and that is no end.
            sayTurn('stopped', false, 1000);
            throw error;
        });
    }

    /*
     * Follow a turn that is already running, from the start of its transcript: the one this
     * page started, or one started before a reload or in another tab (the turn runs on the
     * server whatever the browser does, so the page only has to read it again). `list` is the
     * list of steps it works for, so that Stop reaches it from any chat; 0 for an ordinary request.
     */
    function followTurn(turnId, changeId, live, list) {
        var mine = ++follower;
        setRunning(true);

        // The chat was drawn again, or another one opened: what comes next is decided there.
        function gone() {
            return mine !== follower || Boolean(live && live.node && !live.node.isConnected);
        }

        return Promise.resolve().then(function () {
            var offset = 0;
            var text = '';
            var partial = '';
            var planId = 0;

            function joined(a, b) {
                return a && b && !/\n$/.test(a) ? a + '\n\n' + b : a + b;
            }

            // The round button in the message box is Stop while this turn runs.
            currentStop = function () {
                stopButton.disabled = true;

                if (live) {
                    setText(live.line, 'Stopping.');
                }

                // In its first moment a turn has no process to stop yet, and the server says so: ask
                // again until it has stopped, or has ended by itself.
                var stop = currentStop;
                api('/api/turns/' + turnId + '/interrupt', { method: 'POST', body: {} }).then(function (answer) {
                    if (answer && answer.interrupted === false) {
                        window.setTimeout(function () { if (stop && currentStop === stop) { stop(); } }, 500);
                    }
                }).catch(function () {});
            };
            currentStop.list = list || 0;

            // The page follows the work: each file the agent reads, and where each edit lands.
            var readOf = {};
            var texts = {};
            // The page copies the server made for this turn: { dir, here, names, work: { dir, files } }.
            var copies = null;

            return new Promise(function (resolve, reject) {
                function tick() {
                    if (mine !== follower) {
                        return;
                    }

                    api('/api/turns/' + turnId + '/events?offset=' + offset)
                        .then(function (poll) {
                            if (mine !== follower) {
                                return;
                            }

                            offset = poll.offset || offset;
                            var spots = [];

                            (poll.events || []).forEach(function (event) {
                                // Every event as it came, and the way to say a step in the progress
                                // line (null when no reply is being drawn).
                                siteHooks.forEach(function (hook) {
                                    if (hook.onTurnEvent) {
                                        hook.onTurnEvent(event, { turnId: turnId, changeId: changeId, step: live ? live.step : null });
                                    }
                                });

                                if (event.kind === 'delta') {
                                    partial += event.text || '';

                                    return;
                                }

                                if (event.kind === 'plan') {
                                    planId = Number(event.plan_id) || 0;

                                    return;
                                }

                                if (event.kind === 'pages') {
                                    copies = event;

                                    return;
                                }

                                if (event.kind !== 'claude') {
                                    return;
                                }

                                var inner = event.event || {};

                                if (inner.type === 'assistant' && inner.message) {
                                    var content = inner.message.content || [];
                                    var written = '';

                                    content.forEach(function (block) {
                                        if (block.type === 'text') {
                                            written += block.text || '';
                                        } else if (block.type === 'tool_use' && live) {
                                            live.step(toolWords(block, copies));

                                            if ((block.name === 'Edit' || block.name === 'Write') && live.wrote) {
                                                live.wrote((block.input || {}).file_path);
                                            }

                                            if (live.follow && block.name === 'Read' && block.id) {
                                                readOf[block.id] = {
                                                    path: String((block.input || {}).file_path || '').replace(/\\/g, '/'),
                                                    part: !!((block.input || {}).offset || (block.input || {}).limit)
                                                };
                                            }

                                            if (live.follow && /^(Edit|MultiEdit|Write)$/.test(block.name)) {
                                                spots = spots.concat(spotsOfEdit(block, texts));
                                            }
                                        }
                                    });

                                    if (written) {
                                        text = joined(text, written);
                                        partial = '';
                                    }
                                }

                                // A file the agent read, kept to place its later edits.
                                if (inner.type === 'user' && inner.message && Array.isArray(inner.message.content) && live && live.follow) {
                                    inner.message.content.forEach(function (block) {
                                        var read = block && block.type === 'tool_result' && !block.is_error ? readOf[block.tool_use_id] : null;
                                        var got = read ? readText(block.content, read.part ? texts[read.path] : '') : '';

                                        if (got) {
                                            texts[read.path] = got;
                                        }
                                    });
                                }
                            });

                            if (spots.length && turnRunning) {
                                toPage('working', { spots: spots.slice(-3) });
                            }

                            if (live) {
                                // Before its words: a turn followed after a reload was not started here.
                                if (live.played) {
                                    live.played(poll.recorded);
                                }

                                live.text(joined(text, partial));
                            }

                            if (poll.status === 'queued' || poll.status === 'running') {
                                turnPoll = window.setTimeout(tick, 700);

                                return;
                            }

                            turnPoll = null;

                            // Stopped or failed: the page takes its mark away at once, and never says "Changed".
                            if (poll.status !== 'complete') {
                                toPage('working-end', { stopped: true });
                            }

                            setRunning(false);
                            // The page shows "Ready" or "Stopped" on the launcher if the drawer is closed.
                            sayTurn(poll.status === 'complete' ? 'ready' : 'stopped');

                            if (gone()) {
                                loadChanges();

                                return;
                            }

                            resolve({
                                status: poll.status,
                                reason: poll.reason,
                                usage: poll.usage || null,
                                recorded: poll.recorded === 1 ? 1 : 0,
                                text: text,
                                turn_id: turnId,
                                change_id: changeId,
                                plan_id: planId
                            });
                        })
                        .catch(function (error) {
                            if (mine !== follower) {
                                return;
                            }

                            turnPoll = null;
                            setRunning(false);
                            // One poll that failed says nothing about the request: it may still run.
                            sayTurn('lost', false, 1000);

                            if (!gone()) {
                                reject(error);
                            }
                        });
                }

                turnPoll = window.setTimeout(tick, 400);
            });
        });
    }

