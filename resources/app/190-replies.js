    /* In this part: Replies: copy, the line underneath, and the reply while it is being written. */
    // Copy text to the clipboard: the Clipboard API where the page may use it, else a
    // selected text box and the copy command (older browsers, or a frame without permission).
    function copyText(text) {
        function fallback() {
            var box = el('textarea');
            box.value = text;
            box.setAttribute('readonly', '');
            box.style.position = 'fixed';
            box.style.opacity = '0';
            document.body.appendChild(box);
            box.select();
            var done = false;

            try {
                done = document.execCommand('copy');
            } catch (e) {
                done = false;
            }

            box.remove();

            if (!done) {
                showCopyBox(text);
            }

            return done ? Promise.resolve() : Promise.reject(new Error('copy refused'));
        }

        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(fallback);
        }

        return fallback();
    }

    /*
     * The line under a finished reply: Copy (the reply as Claude wrote it, Markdown and all)
     * and how long the step took. Either part may be missing.
     */
    // A token count in a few characters: 950, 12k, 1.2M.
    function tokenWords(count) {
        count = Number(count) || 0;

        if (count >= 1000000) {
            return (Math.round(count / 100000) / 10) + 'M';
        }

        return count >= 1000 ? Math.round(count / 1000) + 'k' : String(count);
    }

    // What a request used, from the CLI's own count: tokens and steps on the line, the detail
    // (and the CLI's estimate at API prices, which a subscription does not charge) on hover.
    function usageNode(usage) {
        if (!usage || typeof usage !== 'object' || !(Number(usage.input) + Number(usage.output) > 0)) {
            return null;
        }

        var total = Number(usage.input || 0) + Number(usage.output || 0);
        var words = tokenWords(total) + ' tokens';
        var detail = 'Read ' + Number(usage.input || 0).toLocaleString() + ' tokens ('
            + Number(usage.cached || 0).toLocaleString() + ' from the cache), wrote '
            + Number(usage.output || 0).toLocaleString() + '.';

        if (typeof usage.cost === 'number') {
            detail += ' Estimated at ' + (usage.cost < 0.01 ? 'under $0.01' : '$' + usage.cost.toFixed(2))
                + ' at API prices; a subscription is not charged per request.';
        }

        // Tokens mean something to a developer; Simple view shows the time only.
        var node = el('span', 'elapsed usage detail-only', words);
        node.title = detail;
        node.setAttribute('aria-label', words + '. ' + detail);

        return node;
    }

    // `recorded`: 1 for an answer the demo played back, which no AI wrote now. It says so in both views.
    function replyFoot(text, seconds, verb, usage, recorded) {
        var foot = el('div', 'reply-foot');

        if (recorded) {
            foot.appendChild(el('span', 'st-muted recorded-answer', RECORDED_ANSWER));
        }

        if (text && String(text).trim()) {
            var copy = button('Copy', 'quiet', function () {
                copyText(String(text)).then(function () {
                    copied(copy);
                }, function () {
                    relabel(copy, 'Could not copy');
                });
                window.setTimeout(function () { relabel(copy, 'Copy'); }, 2000);
            }, 'copy');
            foot.appendChild(copy);
        }

        // How long it took and what it used are for Detailed view; Copy is for both.
        if (typeof seconds === 'number' && seconds >= 1 && isFinite(seconds)) {
            foot.appendChild(el('span', 'elapsed detail-only', (verb || 'Took') + ' ' + duration(seconds)));
        }

        var used = usageNode(usage);

        if (used) {
            used.classList.add('detail-only');
            foot.appendChild(used);
        }

        return foot.childNodes.length ? foot : null;
    }

    // Seconds a stored turn took, from its start and end times, or null.
    function turnSeconds(turn) {
        return turn && turn.ended_at && turn.started_at ? turn.ended_at - turn.started_at : null;
    }

    /*
     * The agent's reply while it is being written: the text as it arrives, a folded list of
     * what it is doing ("Reading header.php") under one "Activity" line, and a status line with
     * a spinner. Stop is the round button in the message box. The text is hidden from screen
     * readers until it is finished, so they read the finished reply once instead of every few
     * words; the status line is what they hear.
     */
    // `startedAt` (milliseconds) is when the step began, for a step rejoined after a reload;
    // otherwise now.
    function addLive(status, startedAt) {
        welcome.hidden = true;
        var began = startedAt || Date.now();
        var node = el('article', 'msg-assistant live');
        node.appendChild(el('h3', 'sr-only', 'Webgentic is working'));

        var activity = el('details', 'activity-details');
        var summary = el('summary');
        var summaryText = el('span', null, 'Activity');
        summary.appendChild(icon('activity'));
        summary.appendChild(summaryText);
        summary.appendChild(icon('chev', 'chev'));
        var steps = el('ol', 'activity-list');
        activity.appendChild(summary);
        activity.appendChild(steps);
        activity.hidden = true;

        var body = el('div', 'live-text');
        body.setAttribute('aria-hidden', 'true');

        var foot = el('div', 'working-line');
        var spinner = el('span', 'spinner');
        spinner.setAttribute('aria-hidden', 'true');
        var line = el('span', null, status);
        line.setAttribute('role', 'status');
        foot.appendChild(spinner);
        foot.appendChild(line);
        // How long this has been running, every second. Not announced: the status line is.
        var clock = el('span', 'elapsed');
        clock.setAttribute('aria-hidden', 'true');
        foot.appendChild(clock);

        function tickClock() {
            setText(clock, duration((Date.now() - began) / 1000));
        }

        tickClock();
        var clockTimer = window.setInterval(tickClock, 1000);

        node.appendChild(activity);
        node.appendChild(body);
        node.appendChild(foot);
        app.appendChild(node);
        scrollToEnd();

        // The mark of a recorded answer, under its words from the first of them, where the
        // finished reply has it.
        var playedBack = false;
        var mark = null;

        function markWords() {
            if (playedBack && !mark && body.textContent.trim()) {
                mark = el('div', 'reply-foot');
                mark.appendChild(el('span', 'st-muted recorded-answer', RECORDED_ANSWER));
                node.insertBefore(mark, foot);
            }
        }

        var count = 0;
        var last = '';
        var planned = [];
        var touched = {};
        var progress = el('span', 'file-progress');
        progress.hidden = true;
        foot.insertBefore(progress, clock);

        return {
            node: node,
            line: line,
            activity: activity,
            // The files the plan names, so the line can say how many have been changed so far.
            expect: function (files) {
                planned = (files || []).map(function (path) { return String(path).replace(/\\/g, '/'); });

                if (planned.length > 1) {
                    setText(progress, '0 of ' + planned.length + ' files');
                    progress.hidden = false;
                }
            },
            wrote: function (target) {
                target = String(target || '').replace(/\\/g, '/');
                planned.forEach(function (path) {
                    if (target === path || target.slice(-(path.length + 1)) === '/' + path) {
                        touched[path] = true;
                    }
                });

                if (planned.length > 1) {
                    setText(progress, Object.keys(touched).length + ' of ' + planned.length + ' files');
                }
            },
            step: function (words) {
                if (!words || words === last) {
                    return;
                }

                last = words;
                count += 1;
                steps.appendChild(el('li', null, words));
                setText(summaryText, 'Activity, ' + count + (count === 1 ? ' step' : ' steps'));
                activity.hidden = false;
                setText(line, words);
            },
            // The server said who answers: 1 for an answer the demo plays back. Said once, it stays.
            played: function (recorded) {
                playedBack = playedBack || recorded === 1;
                markWords();
            },
            text: function (value) {
                var follow = nearEnd();
                paragraphs(body, readable(value));
                markWords();

                if (follow) {
                    scrollToEnd();
                }
            },
            seconds: function () {
                return (Date.now() - began) / 1000;
            },
            stopClock: function () {
                window.clearInterval(clockTimer);
            },
            // How long a step like this usually takes on this site, from the server.
            usually: function (seconds) {
                var s = Number(seconds) || 0;

                if (s <= 0) {
                    return;
                }

                var words = s < 60 ? Math.max(5, Math.round(s / 5) * 5) + ' s' : Math.max(1, Math.round(s / 60)) + ' min';
                var usual = el('span', 'usual-time', 'usually about ' + words);
                usual.title = 'How long this kind of step took here lately (the middle of the last few)';
                foot.insertBefore(usual, clock.nextSibling);
            },
            // The finished reply: the status line goes, the text becomes ordinary text, with
            // Copy and the time it took under it.
            finish: function (text) {
                window.clearInterval(clockTimer);
                foot.remove();

                if (mark) {
                    mark.remove();
                }

                body.removeAttribute('aria-hidden');
                body.className = 'live-text done';
                paragraphs(body, text);
                node.firstChild.textContent = 'Webgentic replied';
                var meta = replyFoot(text, (Date.now() - began) / 1000, null, this && this.usage, playedBack || (this && this.recorded));

                if (meta) {
                    node.appendChild(meta);
                }

                return node;
            }
        };
    }

    /*
     * The AI's reply above a draft that lists its changes says the same thing in prose. In
     * Simple view it folds to one line, "The AI's reply", which opens it in place: what the AI
     * added (something it left alone, something to check) is one press away. Only the reply that
     * made the draft on screen folds. A short reply, a question, the reply of another draft and a
     * line with buttons of its own stay as they are.
     */
    function tuckReply(listed) {
        var last = app.lastElementChild;

        // (A reply still being written has its words in .live-text without .done.)
        if (!listed || !last || !last.classList.contains('msg-assistant') || last.querySelector('.live-text:not(.done)')
            || !reviewChangeId || Number(last.getAttribute('data-reply-change')) !== Number(reviewChangeId)
            || last.classList.contains('reply-tucked') || last.querySelector('.card, .card-actions, .confirm-block:not(.outcome), .notice')) {
            return;
        }

        // Read back from the server, the reply carries a line of ours ("Ready to review below."):
        // it is not counted, and once the reply is folded Simple view does without it.
        var outcome = last.querySelector(':scope > .outcome');
        var ours = outcome ? outcome.textContent : '';

        if (last.textContent.replace(ours, '').replace(/\s+/g, ' ').trim().length < 160) {
            return;
        }

        if (outcome) {
            outcome.classList.add('detail-only');
        }

        foldReply(last);
    }

    // The fold itself: the reply becomes the one line "The AI's reply", closed. A reply that
    // is folded already (and may have been opened) is closed again.
    function foldReply(reply) {
        var open = reply.querySelector(':scope > .reply-open');

        if (!open) {
            open = el('button', 'quiet-btn reply-open simple-only');
            open.type = 'button';
            open.appendChild(icon('chev', 'chev'));
            open.appendChild(el('span', null, reply.querySelector('.recorded-answer') ? RECORDED_ANSWER : 'The AI’s reply'));
            open.addEventListener('click', function () {
                var shown = reply.classList.toggle('reply-shown');
                open.setAttribute('aria-expanded', String(shown));
            });

            // Under the reply's heading for a screen reader, above everything it folds.
            var head = reply.querySelector(':scope > h3');
            reply.insertBefore(open, head ? head.nextSibling : reply.firstChild);
        }

        open.setAttribute('aria-expanded', 'false');
        reply.classList.remove('reply-shown');
        reply.classList.add('reply-tucked');
    }

    /*
     * A reply tells of its draft as if it were made ("The buttons are now green"). Once the
     * draft is discarded that is no longer true, so the reply folds to its one line, whatever
     * its length, and the line that says "Discarded." is what is read. `reply` is the reply
     * when the caller has it; otherwise it is found by the draft it made.
     */
    function foldDiscardedReply(changeId, reply) {
        var id = Number(changeId);

        // Only a draft with a number of its own is looked for: never "the reply of no draft".
        reply = reply || (id > 0 ? app.querySelector('.msg-assistant[data-reply-change="' + id + '"]') : null);

        if (reply) {
            foldReply(reply);
        }
    }

    function resetWorkspace() {
        app.textContent = '';
        job = null;
        jobNode = null;
        waitingPlan = null;
        stepAsked = 0;
        stepQuestion = '';
        stepQuestionOf = 0;
        fixOnce = 0;
        reviewPanel.hidden = true;
        reviewPanel.classList.remove('just-arrived');
        reviewPanel.textContent = '';
        setReviewWaiting(false);
        setReviseTarget(null);
        setTitle();
    }

