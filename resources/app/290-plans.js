    /* In this part: The plan: its card, reading it from the reply, and small plans made at once. */
    /*
     * The plan, as a card: what will change, the files, and one button. `open` decides whether
     * the button is offered (a plan from earlier in the conversation is shown without it), and
     * `activity` is the list of what the agent read, moved over from the live reply.
     */
    function planCard(request, parsed, open, activity, seconds, usage, recorded) {
        var card = el('section', 'card plan');
        // A plan from earlier in the conversation: its draft, if it waits, is the card below.
        card.classList.toggle('plan-past', !open);
        card.appendChild(el('h2', 'card-title', parsed.title || 'Proposed change'));

        var planText = el('div', 'card-desc plan-text');
        richText(planText, String(parsed.plan || '').trim());
        card.appendChild(planText);

        // What will change, one line each, in plain words. While the plan is open and has more
        // than one part, each line has a tick box: untick a part to leave it out.
        var items = parsed.items || [];
        var choosable = open && items.length > 1;
        var itemBoxes = [];
        var itemNote = null;
        var cardNumber = ++planCards;

        function keptItems() {
            return items.filter(function (item, index) { return !itemBoxes[index] || itemBoxes[index].checked; });
        }

        var itemList = null;

        if (items.length) {
            card.appendChild(el('p', 'items-head', items.length === 1 ? 'What will change' : items.length + ' changes'));
            itemList = el(choosable ? 'ul' : 'ol', 'change-items' + (choosable ? ' choosable' : ''));

            items.forEach(function (item, index) {
                var row = el('li', 'change-item');

                if (choosable) {
                    var choice = el('label', 'item-choice');
                    var tick = el('input');
                    tick.type = 'checkbox';
                    tick.checked = true;
                    tick.id = 'plan-' + cardNumber + '-item-' + index;
                    choice.appendChild(tick);
                    choice.appendChild(itemWords(item));
                    row.appendChild(choice);
                    itemBoxes[index] = tick;
                    tick.addEventListener('change', function () {
                        var kept = keptItems().length;
                        var gone = items.length - kept;
                        row.classList.toggle('left-out', !tick.checked);

                        if (go) {
                            go.disabled = kept === 0;
                        }

                        itemNote.className = 'field-note' + (kept === 0 ? ' st-err' : '');
                        setText(itemNote, kept === 0 ? 'Keep at least one to make a change.'
                            : gone === 0 ? 'Untick anything you do not want.'
                                : gone + ' left out. The AI will not make ' + (gone === 1 ? 'that one.' : 'those.'));
                    });
                } else {
                    row.appendChild(itemWords(item));

                    if (!keptPart(parsed.agreed, item)) {
                        row.classList.add('left-out');
                        row.appendChild(el('span', 'sr-only', ' (left out)'));
                    }
                }

                itemList.appendChild(row);
            });

            card.appendChild(itemList);

            if (choosable) {
                itemNote = el('p', 'field-note', 'Untick anything you do not want.');
                itemNote.setAttribute('role', 'status');
                card.appendChild(itemNote);
            }
        }

        // With a list in plain words, the files are for a developer: Detailed view only.
        var fileBox = el('div', items.length ? 'plan-files detail-only' : 'plan-files');
        var files = el('ul', 'file-chips');
        files.setAttribute('aria-label', 'Files to change');
        // While the plan is open, a file can be left out: press it, and press again to keep it.
        // No inherited names: a file called "constructor" is not left out before anyone presses it.
        var leftOut = Object.create(null);
        var keepNote = null;
        var go = null;
        var fileRows = [];

        /*
         * The choice is made: from here the parts and the files are plain lists, as they are when
         * the conversation is read again. A tick box or a file button that can no longer be
         * pressed is not shown, and neither is the line that invited a press. What was left out
         * stays, struck through (and said in words to a screen reader), with the line that counts it.
         */
        function settle() {
            if (choosable && itemList && itemList.parentNode) {
                var plain = el('ol', 'change-items');

                items.forEach(function (item, index) {
                    var row = el('li', 'change-item');
                    row.appendChild(itemWords(item));

                    if (itemBoxes[index] && !itemBoxes[index].checked) {
                        row.classList.add('left-out');
                        row.appendChild(el('span', 'sr-only', ' (left out)'));
                    }

                    plain.appendChild(row);
                });

                itemList.parentNode.replaceChild(plain, itemList);
                itemList = plain;

                if (itemNote && keptItems().length === items.length && itemNote.parentNode) {
                    itemNote.parentNode.removeChild(itemNote);
                }
            }

            fileRows.forEach(function (one) {
                one.row.textContent = '';
                var name = el('span', leftOut[one.file] ? 'file-left-out' : null);
                name.appendChild(pathNode(one.file));

                if (leftOut[one.file]) {
                    name.appendChild(el('span', 'sr-only', ' (left out)'));
                }

                one.row.appendChild(name);
            });

            if (keepNote && keepNote.parentNode && !parsed.files.some(function (path) { return leftOut[path]; })) {
                keepNote.parentNode.removeChild(keepNote);
            }
        }

        parsed.files.forEach(function (file) {
            var item = el('li');

            if (open && parsed.files.length > 1) {
                var toggle = el('button', 'file-toggle');
                toggle.type = 'button';
                toggle.setAttribute('aria-pressed', 'true');
                toggle.title = 'Press to leave this file out';
                toggle.appendChild(pathNode(file));
                var state = el('span', 'file-toggle-state', 'Leave out');
                toggle.appendChild(state);
                toggle.addEventListener('click', function () {
                    leftOut[file] = !leftOut[file];
                    toggle.setAttribute('aria-pressed', String(!leftOut[file]));
                    toggle.classList.toggle('left-out', !!leftOut[file]);
                    toggle.title = leftOut[file] ? 'Left out. Press to put this file back in the plan' : 'Press to leave this file out';
                    setText(state, leftOut[file] ? 'Put back' : 'Leave out');
                    var kept = parsed.files.filter(function (path) { return !leftOut[path]; }).length;
                    var gone = parsed.files.length - kept;

                    if (go) {
                        go.disabled = kept === 0;
                    }

                    if (keepNote) {
                        keepNote.className = 'field-note' + (kept === 0 ? ' st-err' : '');
                        setText(keepNote, kept === 0 ? 'Keep at least one file to make a change.'
                            : gone === 0 ? 'Press a file to leave it out.'
                                : gone + (gone === 1 ? ' file' : ' files') + ' left out. The AI will not change ' + (gone === 1 ? 'it.' : 'them.'));
                    }
                });
                item.appendChild(toggle);
                fileRows.push({ row: item, file: file });
            } else {
                item.appendChild(pathNode(file));
            }

            files.appendChild(item);
        });

        if (items.length) {
            fileBox.appendChild(el('p', 'items-head', parsed.files.length === 1 ? 'The file' : parsed.files.length + ' files'));
        }

        fileBox.appendChild(files);
        card.appendChild(fileBox);

        if (open && parsed.files.length > 1) {
            keepNote = el('p', 'field-note', 'Press a file to leave it out.');
            keepNote.setAttribute('role', 'status');
            fileBox.appendChild(keepNote);
        }

        if (activity) {
            activity.open = false;
            card.appendChild(activity);
        }

        // The one button and the line under it; later, what became of the plan.
        var footer = el('div', 'plan-foot');

        if (open) {
            var actions = el('div', 'card-actions');
            go = button('Make these changes', 'primary', function () {
                var dropped = parsed.files.filter(function (path) { return leftOut[path]; });
                var chosen = parsed;

                if (dropped.length) {
                    chosen = Object.assign({}, parsed, {
                        files: parsed.files.filter(function (path) { return !leftOut[path]; }),
                        plan: parsed.plan + '\n\n' + leftOutLine(dropped)
                    });
                }

                // The list goes with the plan; any unticked part is named, so it is left out.
                if (items.length) {
                    var kept = keptItems();
                    var droppedItems = items.filter(function (item) { return kept.indexOf(item) === -1; });
                    chosen = Object.assign({}, chosen, {
                        plan: chosen.plan + '\n\nCHANGES:\n' + kept.map(function (item) {
                            return '- ' + item.text + (item.code ? ' [code]' : '');
                        }).join('\n') + (droppedItems.length
                            ? '\n\nThe owner unticked these parts of the plan; do not make them: '
                                + droppedItems.map(function (item) { return item.text; }).join('; ') + '.'
                            : '')
                    });
                }

                settle();
                footer.textContent = '';
                runEdit(request, chosen, footer);
            });
            actions.appendChild(go);
            footer.appendChild(actions);
            footer.appendChild(el('p', 'reassure', 'Nothing goes live until you publish it.'));
            // A step may be planned while the draft of another is read: each keeps its own card.
            // An ordinary draft gets its card when it is made (finishEdit).
            if (parsed.step) {
                stepFooters[parsed.step] = footer;
            }

            setReviewWaiting(true);
        }

        card.appendChild(footer);
        var meta = replyFoot(parsed.plan, typeof seconds === 'number' ? seconds : null, 'Planned in', usage, recorded);

        if (meta) {
            card.appendChild(meta);
        }

        welcome.hidden = true;
        app.appendChild(card);

        return { card: card, go: open ? go : null };
    }

    /*
     * Is this plan small enough to make without asking first? Decided by its shape, never by
     * the AI: one page or style file, no more than three things a visitor will notice, and
     * nothing marked as code. A PHP file, a script or a server file always waits for a yes.
     */
    function smallPlan(parsed) {
        var items = parsed.items || [];

        return parsed.files.length === 1 && /^(?:[^*?]+\.(css|html?|twig|md|txt)|[a-z0-9]+:(?:page|post|product)\/\d+(?:\/(?:content|title|search_title|search_description))?)$/i.test(parsed.files[0].trim())
            && items.length >= 1 && items.length <= 3 && !items.some(function (item) { return item.code; });
    }

    var SMALL_NOTE = '\n\n(Made without asking first, planned for one file: ';

    // The file a change made without asking first was planned for, from its stored plan, or ''.
    function smallPlanFile(plan) {
        var at = String(plan || '').lastIndexOf(SMALL_NOTE.trim());
        var end = at === -1 ? -1 : String(plan).indexOf('.)', at);

        return end === -1 ? '' : String(plan).slice(at + SMALL_NOTE.trim().length, end).trim();
    }

    // The most lines a change made without asking may add or remove before the review says so.
    var SMALL_LINES = 15;

    // What went further than the small plan it was made from: '' when it did not.
    function beyondSmall(file, diffs) {
        var most = 0;
        diffs.forEach(function (diff) {
            var rows = String(diff.unified || '').split('\n');
            most = Math.max(most, rows.filter(function (row) { return /^\+(?!\+\+ )/.test(row); }).length,
                rows.filter(function (row) { return /^-(?!-- )/.test(row); }).length);
        });

        return diffs.length > 1 || (diffs[0] && diffs[0].path !== file) ? 'It touches more than the one file it was planned for.'
            : (most > SMALL_LINES ? 'It changes ' + most + ' lines, more than a small change usually does.' : '');
    }

    /* The plan phase replies with prose plus a FILES block. It is parsed here, not on the
       server, so the stored reply is exactly what the agent wrote. */
    function handlePlan(request, result, live, step) {
        live.usage = result.usage || null;
        live.recorded = result.recorded;

        if (stoppedStep(step)) {
            live.stopClock();
            live.node.remove();
            refreshJob();

            return;
        }

        if (result.status !== 'complete') {
            // The server's reason is written for a person to read (a usage limit, a missing
            // CLI, an interrupt), so show it as it is, after whatever the agent had written.
            if (readable(result.text)) {
                live.finish(readable(result.text));
            } else {
                live.stopClock();
                live.node.remove();
            }

            if (wasStopped(result.status, result.reason)) {
                app.appendChild(el('p', 'st-muted', STOPPED_LINE));
                forgetStep(step);
                refreshJob();

                return;
            }

            addNotice('That did not finish', result.reason || 'The agent stopped before it had a plan.', '', function () {
                if (step) {
                    startStep(step);
                } else {
                    askAgain(request);
                }
            });
            // Its button comes back, and the next message is not taken for this step. A step
            // that asked a question keeps it: an answer that failed is no answer, the same as
            // after the chat is opened again.
            if (!step || stepHolds !== step) {
                forgetStep(step);
            }

            // Left out, made or stopped elsewhere meanwhile: that step takes no answer any more.
            // Unless another request was sent before the list came: it may be the answer again.
            var asked = requestNumber;
            refreshJob().then(function (now) {
                if (step && requestNumber === asked && now && !isToDo(now, step)) {
                    forgetStep(step);
                }
            });

            return;
        }

        var parsed = parsePlan(result.text || '');
        parsed.step = step || 0;

        if (result.plan_id) {
            live.stopClock();
            live.activity.open = false;
            live.finish(readable(parsed.plan || result.text));
            showPlan(result.plan_id, live.node);

            return;
        }

        if (!parsed.step && parsed.steps.length > 1) {
            live.stopClock();
            live.activity.open = false;
            live.finish('');
            stepsCard(request, parsed, true);
            scrollToEnd();

            return;
        }

        if (!parsed.files.length) {
            var drawn = answerLines(result.text);
            live.finish(parsed.plan || readable(result.text) || (drawn.told.length || drawn.offers.length ? '' : result.text));
            answerExtras(live.node, result.text);
            // An answer or a question from Claude: nothing went wrong, so no warning box, one
            // quiet line under the reply.
            var asks = Boolean(step) && asksSomething(parsed.plan || result.text);
            live.node.appendChild(el('p', 'quiet-outcome', asks ? 'Nothing was changed. The list waits for your answer: type it in the message box.' : 'Nothing was changed. Reply, or ask for a change.'));

            // A question holds the list until it has its answer. A step that asked nothing does not
            // take that answer.
            if (asks) {
                stepHolds = step;
                stepQuestion = parsed.plan || result.text;
                stepQuestionOf = step;
            } else if (stepHolds === step) {
                stepHolds = 0;
                stepQuestion = '';
                stepQuestionOf = 0;
            }

            if (asks || !questionWaits()) {
                stepAsked = step || stepAsked;
            }

            // The next message is the answer, not a change to the draft that is open. Words typed
            // for that draft already stay its own: the button on the line leads to the answer.
            // With a file they would not go to the draft (submitRequest), so the line says the answer.
            if (asks) {
                var forDraft = draftTakesMessage() && String(prompt.value || '').trim() && !attachments.some(function (a) { return a.state === 'ready'; });
                reviseDetached = reviseDetached || !forDraft;
                renderReviseChip();
            }

            // The list is drawn again below the question, with a line more.
            carryOn(function () {
                if (asks) {
                    scrollToEnd();
                }
            });
            scrollToEnd();

            return;
        }

        // A clear change: no card. One line of progress takes its place and the draft is made.
        if (!parsed.step && clearPlan(parsed)) {
            live.stopClock();
            live.activity.open = false;
            live.finish(parsed.plan);
            var words = parsed.plan + '\n\nCHANGES:\n' + parsed.items.map(function (item) { return '- ' + item.text; }).join('\n');

            // A small one says so in the plan the server stores, so the review knows after a reload.
            if (!wantsStraightOn() && smallPlan(parsed)) {
                words += SMALL_NOTE + parsed.files[0].trim() + '.)';
            }

            runEdit(request, Object.assign({}, parsed, { plan: words }), null);
            scrollToEnd();

            return;
        }

        // What the agent read stays where it is everywhere else, folded above the card; the
        // card holds only the plan.
        var plan = planCard(request, parsed, true, null, live.seconds(), result.usage, result.recorded);
        live.stopClock();

        // "Make the changes straight away" in Settings: the plan stays on screen, the press is
        // made. Publish is always the person's own.
        // A step of a list was agreed to with the list.
        if (plan.go && (parsed.step || (wantsStraightOn() && !parsed.confirm))) {
            plan.go.click();
        }

        if (live.activity.hidden) {
            live.node.parentNode.replaceChild(plan.card, live.node);
        } else {
            live.activity.open = false;
            live.finish('');
            // The time is on the card, under the plan; not twice.
            var extra = live.node.querySelector('.reply-foot');

            if (extra) {
                extra.remove();
            }

            live.node.parentNode.insertBefore(plan.card, live.node.nextSibling);
        }

        scrollToEnd();

        if (plan.go) {
            plan.go.focus();
        }
    }

    // Send the same words again, in the same conversation (files sent the first time are
    // already in the conversation's folder, where the agent can read them).
    function askAgain(request) {
        prompt.value = request;
        fitPrompt();
        submitRequest();
    }

    // One line of the agent's CHANGES list as {text, code}, or null for a line that is not one.
    function changeItem(line) {
        var match = /^(?:[-*•]|\d{1,2}[.)])\s+(.+)$/.exec(String(line || '').trim());

        if (!match) {
            return null;
        }

        var words = match[1].replace(/`+/g, '').replace(/\*\*|__/g, '').trim();
        var code = /\s*\[code\]\s*$/i.test(words);
        words = words.replace(/\s*\[code\]\s*$/i, '').trim();

        return words ? { text: words.slice(0, 240), code: code } : null;
    }

    function parsePlan(text) {
        var lines = text.split('\n');
        var files = [];
        var plan = [];
        var items = [];
        var steps = [];
        // The groups of the steps, in the AI's order, and the group of each step, from 1 (0: none).
        var groups = [];
        var groupOf = [];
        var inSteps = false;
        var inFiles = false;
        var inChanges = false;
        var title = '';
        var confirm = false;

        lines.forEach(function (raw) {
            var line = raw.trim();

            // Drawn under the answer by answerExtras, never read as words.
            if (/^\**(?:OFFER\**\s*:|CHANGE\**\s*:[^|\n]*\|)/.test(line)) {
                return;
            }

            // CONFIRM: why this one waits for a yes. Read, never shown.
            if (/^\**CONFIRM\**\s*:/i.test(line)) {
                confirm = true;

                return;
            }

            // STEPS: a large request as a list, each step planned and made on its own.
            if (/^(?:\*\*)?STEPS(?:\*\*)?\s*:?(?:\*\*)?\s*$/i.test(line) && !inFiles) {
                inSteps = true;
                inChanges = false;

                return;
            }

            if (inSteps) {
                // "GROUP: name | why it matters" before the steps of a group: one plan, in groups.
                var group = WebgenticPlan.groupLine(line);

                if (group) {
                    // A group with no step in it was never one.
                    if (groups.length && groupOf.indexOf(groups.length) === -1) {
                        groups.pop();
                    }

                    groups.push(group);

                    return;
                }

                var step = changeItem(line);

                if (step) {
                    steps.push(step.text);
                    groupOf.push(groups.length);
                } else if (line) {
                    inSteps = false;
                }

                if (step || !line) {
                    return;
                }
            }

            // CHANGES: one line per thing a visitor will notice, shown as the plan's list.
            if (/^(?:\*\*)?CHANGES(?:\*\*)?\s*:?(?:\*\*)?\s*$/i.test(line) && !inFiles) {
                inChanges = true;

                return;
            }

            if (inChanges) {
                var item = changeItem(line);

                if (item) {
                    if (items.length < 40) {
                        items.push(item);
                    }

                    return;
                }

                if (!line) {
                    return;
                }

                inChanges = false;
            }

            // TITLE: a short name for the change, shown as the card's heading and in History.
            var named = /^\**TITLE\**\s*:\s*(.+)$/i.exec(line);

            if (named && !title && !inFiles) {
                title = named[1].replace(/^["'*`]+|["'*`.]+$/g, '').trim().slice(0, 80);

                return;
            }

            if (/^FILES\s*:?\s*$/i.test(line) || /^FILES\s*:/i.test(line)) {
                inFiles = true;
                var inline = line.replace(/^FILES\s*:?/i, '').trim();

                if (inline) {
                    files.push(inline);
                }

                return;
            }

            if (inFiles) {
                if (!line) {
                    return;
                }

                // A path, possibly bulleted or in backticks. A line with a space in it is
                // prose and ends the block.
                var candidate = line.replace(/^[-*\s]+/, '').replace(/^`|`$/g, '').trim();

                if (!candidate || /\s/.test(candidate)) {
                    inFiles = false;

                    return;
                }

                files.push(candidate);

                return;
            }

            plan.push(raw.replace(/^PLAN\s*:?\s*/i, ''));
        });

        if (groups.length && groupOf.indexOf(groups.length) === -1) {
            groups.pop();
        }

        return { plan: plan.join('\n').trim(), files: files, title: title, items: items, steps: files.length ? [] : steps,
            groups: files.length ? [] : groups, groupOf: files.length ? [] : groupOf, confirm: confirm, grouped: isServerPlan(text) };
    }

    /*
     * One change that is clear is made at once, with no card to agree to. It waits when it needs
     * new code, when the AI marked it (it takes something off the site, or the request left
     * something open), or when the plan asks a question. A plan in groups has a card of its own.
     */
    function clearPlan(parsed) {
        return parsed.files.length > 0 && parsed.items.length > 0 && !parsed.steps.length && !parsed.confirm && !parsed.grouped
            && !asksSomething(parsed.plan) && !parsed.items.some(function (item) { return item.code; });
    }

    /*
     * One change in plain words. A part that needs new code to work says it shows once
     * published: the preview never runs new code, so it cannot show it before then.
     */
    function itemWords(item) {
        var words = el('span', 'item-text', wholeNames(item.text));

        if (item.show && /^#[0-9a-f]{6}$/.test(item.show.to)) {
            var swatches = el('span', 'item-swatches');
            swatches.setAttribute('aria-hidden', 'true');
            [item.show.from, item.show.to].forEach(function (colour) {
                if (/^#[0-9a-f]{6}$/.test(colour)) {
                    var swatch = el('span', 'item-swatch');
                    swatch.style.background = colour;
                    swatch.title = colour;
                    swatches.appendChild(swatch);
                }
            });
            words.appendChild(swatches);
        }

        if (item.code) {
            words.appendChild(document.createTextNode(' '));
            var later = el('span', 'item-later', 'Shows once published');
            later.title = 'This part needs new code to work, so the preview cannot show it. You see it on your site once you publish; Undo takes it off again.';
            words.appendChild(later);
        }

        return words;
    }

    /*
     * The lines a draft adds to files that run, as text and never as markup, with where they go: for
     * new code that no preview can run, so that nothing is published unseen. The whole of it is under
     * "The code".
     */
    function addedCode(diffs, checks) {
        var box = el('div', 'added-code');
        var room = 12;
        var more = 0;
        var found = false;

        diffs.forEach(function (diff) {
            if (diff.label || diff.is_binary || diff.operation === 'delete' || !/\.(php|phtml|js|mjs|html?|twig|liquid)$/i.test(diff.path)) {
                return;
            }

            var lines = [];
            var started = false;

            String(diff.unified || '').split('\n').forEach(function (line) {
                started = started || line.indexOf('@@') === 0;

                if (started && line.charAt(0) === '+' && line.slice(1).trim() !== '') {
                    lines.push(line.slice(1).replace(/\r$/, ''));
                }
            });

            if (!lines.length) {
                return;
            }

            found = true;
            var shown = lines.slice(0, room);
            room -= shown.length;
            more += lines.length - shown.length;

            // Each file is named, also when its lines no longer fit: where it goes is the point.
            var everywhere = checks.some(function (check) { return check.kind === 'impact' && check.path === diff.path; });
            box.appendChild(el('p', 'added-code-where', (everywhere ? 'Every page, in ' : 'In ') + diff.path.split('/').pop()));

            if (shown.length) {
                box.appendChild(el('pre', 'added-code-lines', shown.join('\n')));
            }
        });

        if (!found) {
            return null;
        }

        var whole = el('div', 'added-code-box');
        whole.appendChild(el('h3', 'items-head', 'What will be added'));
        whole.appendChild(box);

        if (more) {
            whole.appendChild(el('p', 'field-note', more + (more === 1 ? ' more line is' : ' more lines are') + ' under “The code” below.'));
        }

        return whole;
    }

