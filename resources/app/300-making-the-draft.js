    /* In this part: Making the draft from a plan, and what happens when it ends or is stopped. */
    // Stop is not a failure. A request never publishes, so a stopped one left the site as it was.
    var STOPPED_LINE = 'Stopped. Nothing went live.';

    function wasStopped(status, reason) {
        return status === 'interrupted' && reason === 'Stopped at your request.';
    }

    // wgl:agreed-plan:start
    // The files left out, as a line of the plan. The server reads them back out of it for Try
    // again, so they are a JSON list: a name may hold a comma and a space.
    function leftOutLine(files) {
        return 'The owner left these files out of the plan; do not change them: ' + JSON.stringify(files) + '.';
    }

    // Was this part of the plan kept when the owner agreed to it? The agreed plan lists the kept ones.
    function keptPart(agreed, item) {
        return !agreed || agreed.plan.indexOf('\n\nCHANGES:\n') === -1
            || agreed.plan.split('\n').indexOf('- ' + item.text + (item.code ? ' [code]' : '')) !== -1;
    }

    // The plan to make again: as it was agreed to, without the files that were left out.
    function agreedPlan(parsed) {
        return !parsed.agreed ? parsed : Object.assign({}, parsed, {
            plan: parsed.agreed.plan,
            files: parsed.files.filter(function (path) { return parsed.agreed.left_files.indexOf(path) === -1; })
        });
    }
    // wgl:agreed-plan:end

    var planCards = 0;

    function runEdit(request, parsed, footer) {
        lastRequest = request;
        // The progress line under the card says what is happening; the card waits for the result.
        var live = addLive(parsed.reviseOf ? 'Copying the waiting version into a new working copy.' : 'Copying the files into a working copy.');
        live.expect(parsed.files);
        // The page follows the work: each part of it is framed, and scrolled to, as it is edited.
        live.follow = true;
        var body = {
            conversation_id: conversationId,
            phase: 'edit',
            prompt: request,
            plan: parsed.plan,
            title: parsed.title || '',
            files: parsed.files,
            context: requestContext || { detail: viewLevel() }
        };

        if (parsed.reviseOf) {
            body.revise_of = parsed.reviseOf;
        } else if (parsed.step) {
            body.step_id = parsed.step;
            forgetStep(parsed.step);
        }

        runTurn(body, live).then(function (result) {
            finishEdit(request, parsed, footer, result, live);
        }).catch(function (error) {
            if (stoppedStep(parsed.step)) {
                finishEdit(request, parsed, footer, { status: 'interrupted' }, live);

                return;
            }

            if (footer) {
                footer.textContent = '';
                footer.appendChild(el('p', 'st-err', 'The change did not start.'));
            }

            live.stopClock();
            live.node.remove();
            setReviewWaiting(false);

            function say() {
                var hopeless = retryCannotHelp(error.message);
                addNotice('That did not start', error.message, '', hopeless ? null : function () {
                    runEdit(request, parsed, footer);
                });

                // What the person asked of a draft is not lost with it: the words go back in the box.
                if (hopeless && parsed.reviseOf && !parsed.fixed && !prompt.value) {
                    prompt.value = request;
                    saveDraft();
                    fitPrompt();
                    refreshSend();
                }
            }

            if (!parsed.step) {
                say();

                return;
            }

            refreshJob().then(function (now) {
                var step = now ? now.steps.filter(function (one) { return one.id === parsed.step; })[0] : null;
                var needed = step && step.after ? now.steps[step.after - 1] : null;

                if (step && (step.state === 'making' || step.state === 'review')) {
                    // Another tab makes it: this one follows. A draft being read stays open, with
                    // its notes and ticks.
                    if (!readingDraft()) {
                        openConversation(conversationId);

                        return;
                    }

                    if (footer) {
                        setText(footer, 'This step is made in another tab. See the steps below.');
                    }

                    setReviewWaiting(true);
                    carryOn();
                } else if (step && step.state === 'todo' && needed && needed.state === 'review') {
                    // Held by a draft of the same file: nothing went wrong, and the list goes on.
                    if (footer) {
                        setText(footer, error.message);
                    }

                    carryOn();
                } else {
                    say();
                }
            });
        });
    }

    /*
     * An editing step has ended: open the review, or say why not and offer to try again with
     * the same plan. `footer` is the plan card's footer when this page showed the plan, or null
     * for a step rejoined after a reload.
     */
    function finishEdit(request, parsed, footer, result, live) {
        live.usage = result.usage || null;
        live.recorded = result.recorded;
        if (footer) {
            footer.textContent = '';
        }

        if (result.status !== 'complete') {
            setReviewWaiting(false);
            refreshJob();

            if (stoppedStep(parsed && parsed.step)) {
                live.stopClock();
                live.node.remove();

                if (footer) {
                    footer.appendChild(el('p', 'st-muted', 'Stopped. Nothing was changed.'));
                }

                return;
            }

            if (wasStopped(result.status, result.reason)) {
                live.stopClock();
                live.node.remove();
                (footer || app).appendChild(el('p', 'st-muted', STOPPED_LINE));

                return;
            }

            if (footer) {
                footer.appendChild(el('p', 'st-err', 'The change did not finish.'));
            }

            if (readable(result.text)) {
                live.finish(readable(result.text));
            } else {
                live.stopClock();
                live.node.remove();
            }

            addNotice('That did not finish', result.reason || 'The agent stopped before the change was ready.', '',
                parsed && parsed.files.length ? function () { runEdit(request, parsed, footer); } : null);

            return;
        }

        if (footer) {
            footer.appendChild(el('p', 'st-ok', parsed && parsed.step ? 'Ready to review, in the steps below.' : 'The draft is ready to review below.'));
            var madePlan = footer.closest ? footer.closest('.card.plan') : null;

            if (madePlan) {
                madePlan.classList.add('plan-made');
            }
        }

        // What becomes of this draft is said on the card of its plan: planOutcome().
        var planned = footer || (parsed && draftFooters[Number(parsed.reviseOf)]) || null;

        if (planned && result.change_id && !(parsed && parsed.step)) {
            delete draftFooters[Number(parsed && parsed.reviseOf)];
            draftFooters[Number(result.change_id)] = planned;
        }

        live.finish(readable(result.text) || 'Made the change in a working copy, for review.');

        // A step of a list: the next one is made while this draft waits. One draft is opened, as
        // ever; several are looked at from the list.
        if (parsed && parsed.step && result.change_id) {
            live.node.setAttribute('data-reply-change', String(Number(result.change_id)));
            setReviewWaiting(Boolean(readingDraft()));
            loadChanges();
            carryOn(function (now) {
                // While a question of the AI waits no draft is opened: the next message would change that.
                // Nor over a draft the person is reading: their notes and ticks are on that card.
                if (!stepAsked && !readingDraft() && (!now || now.steps.filter(function (step) { return step.state === 'review'; }).length < 2)) {
                    show();
                } else {
                    scrollToEnd();
                }
            });

            return;
        }

        refreshJob();
        show();
        loadChanges();

        function show() {
            if (!result.change_id) {
                return;
            }

            // The reply knows which draft it made: Discard folds it (foldDiscardedReply).
            if (Number(result.change_id) > 0) {
                live.node.setAttribute('data-reply-change', String(Number(result.change_id)));
            }

            // A change that fails its check is given back to the AI once, before anyone is asked.
            fixOnce = parsed && parsed.fixed ? 0 : result.change_id;
            // The draft shows itself on the page (wantsAutoPreview).
            if (wantsAutoPreview() && !previewing) {
                pendingPreview = result.change_id;
            }

            openReview(result.change_id, true);
        }
    }

    /* ---------------------------------------------------------------- review -- */

    // The change open in the review panel, and the preview of it, if one is on the page.
    var reviewChangeId = 0;
    // The name of the change open in the review, for the header (see setTitle).
    var reviewTitleWords = '';
    var previewing = 0;
    var previewBox = null;
    var pendingPreview = 0;
    // The request that led to the change under review, to ask again with if it fails a check.
    var lastRequest = '';

