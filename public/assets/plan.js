/* Webgentic Local: a plan shown before it starts. Runs before app.js, so it takes the helpers it needs (el, button, setText, richText) as arguments. */
(function () {
    'use strict';

    // wgl:plan-rules:start
    // The most steps the server keeps in one list (JobTools::JOB_STEPS_MAX).
    var MOST = 10;

    /*
     * Steps before Start, in the shape docs/shapes.md gives them, from the AI's lines or from a
     * plan made in code. A blank one is dropped here, before positions are counted; the server
     * counts them in the list as it was sent. `page` and `after` are there only when the plan gave
     * them: without `after` a step needs the one before it. `bare` (true, or not there) is from a
     * plan made in code: what the step is about has no words yet. It is shown and never sent.
     * `group` is the place, from 1, of the group the step is in, when the plan is in groups.
     */
    function toSteps(given) {
        var places = [0];
        var steps = [];

        (Array.isArray(given) ? given : []).forEach(function (one, index) {
            var whole = one && typeof one === 'object' ? one : { title: one };
            var title = typeof whole.title === 'string' ? whole.title.replace(/\s+/g, ' ').trim().slice(0, 300) : '';
            var after = typeof whole.after === 'number' && places[whole.after] !== undefined ? places[whole.after] : null;

            // What needed a blank step needs what that one needed.
            if (title === '') {
                places[index + 1] = after === null ? steps.length : after;

                return;
            }

            var step = { id: 0, title: title, state: whole.state === 'skipped' ? 'skipped' : 'todo', change_id: 0 };

            if (typeof whole.page === 'string' && whole.page !== '') {
                step.page = whole.page;
            }

            if (after !== null) {
                step.after = after;
            }

            if (whole.bare === true) {
                step.bare = true;
            }

            if (typeof whole.group === 'number' && whole.group > 0) {
                step.group = whole.group;
            }

            steps.push(step);
            places[index + 1] = steps.length;
        });

        return steps;
    }

    // What Start sends beside the words: nothing for a plain list, which is a chain.
    function needs(steps) {
        var has = function (name) { return steps.some(function (step) { return step[name] !== undefined; }); };
        var sent = {};

        if (has('page')) {
            sent.pages = steps.map(function (step) { return step.page || ''; });
        }

        if (has('after')) {
            sent.after = steps.map(function (step) { return step.after === undefined ? null : step.after; });
        }

        return sent;
    }

    // The positions, from 1, a step of a started list builds on: the one it needs, the one that needs.
    function before(steps, position) {
        var found = [];
        var at = steps[position - 1] ? steps[position - 1].after : 0;

        while (at > 0 && at !== position && found.indexOf(at) === -1 && steps[at - 1]) {
            found.push(at);
            at = steps[at - 1].after;
        }

        return found;
    }

    // True when a draft waits that this step builds on, or that builds on this step.
    function heldByDraft(steps, position) {
        return steps.some(function (step, index) {
            return step.state === 'review' && index + 1 !== position
                && (before(steps, position).indexOf(index + 1) !== -1 || before(steps, index + 1).indexOf(position) !== -1);
        });
    }

    /*
     * The draft a list waits for: { at, words }, or null while something is made, or is about to be.
     * `at` is its position, from 1; the words name the steps that can be made once it is published.
     */
    function waiting(list) {
        var state = function (at) { return list.steps[at - 1].state; };

        if (list.stopped || (list.ready && list.next) || list.steps.some(function (step) { return step.state === 'making'; })) {
            return null;
        }

        var held = list.steps.map(function (step, index) {
            var open = before(list.steps, index + 1).filter(function (at) { return ['todo', 'making', 'review'].indexOf(state(at)) !== -1; });

            return step.state === 'todo' && open.length === 1 && state(open[0]) === 'review' ? open[0] : 0;
        });
        var at = held.filter(Boolean)[0];

        if (!at) {
            return null;
        }

        var after = held.map(function (one, index) { return one === at ? index + 1 : 0; }).filter(Boolean);
        var last = after.pop();

        return { at: at, words: 'Waiting for you: ' + (after.length ? 'steps ' + after.join(', ') + ' and ' + last + ' are' : 'step\u00a0' + last + ' is')
            + ' made once you publish\u00a0step\u00a0' + at + '.' };
    }

    // The words beside the name of a started list, counted from what became of each step. One that
    // was left out is not counted: the card and the bar on the page count the same changes.
    function heading(list) {
        var count = function (states) { return list.steps.filter(function (step) { return states.indexOf(step.state) !== -1; }).length; };
        var all = list.steps.length;
        var kept = all - count(['skipped']);
        var live = count(['live']);
        var ready = count(['review']);
        var making = list.steps.map(function (step) { return step.state; }).indexOf('making') + 1;
        var next = list.steps.map(function (step) { return step.id; }).indexOf(list.next) + 1;

        if (kept === 0) {
            return 'Every step was left out';
        }

        if (live === kept) {
            return live === 1 ? 'The one step is on your site' : 'All ' + live + ' steps are on your site';
        }

        if (ready) {
            return (list.stopped ? 'Stopped. ' : making ? 'Making step ' + making + '. ' : '') + ready + ' of ' + kept + ' ready'
                + (live ? ', ' + live + ' on your site' : '');
        }

        if (list.stopped || !count(['todo', 'making'])) {
            return (list.stopped ? 'Stopped. ' : '') + live + ' of ' + kept + (kept === 1 ? ' step is' : ' steps are') + ' on your site';
        }

        // The number is the step's own in the list, so it has no "of 4" beside it when one was left out.
        if (kept !== all && (making || next)) {
            return making ? 'Making step ' + making : 'Step ' + next + ' is next';
        }

        return making || next ? 'Step ' + (making || next) + ' of ' + all : kept + (kept === 1 ? ' step' : ' steps');
    }

    // The button that goes on with a list at rest: it names the step the server makes first, by
    // its number in the list, or no step when a draft has to be decided on before the next.
    function carryWords(list) {
        var at = list.stopped ? Number(list.from) || 0 : list.steps.map(function (step) { return step.id; }).indexOf(list.next) + 1;

        return 'Carry on' + (at > 0 ? ' from step\u00a0' + at : '');
    }

    // The positions, from 1, of the steps the person left out: `left_out` on POST /api/jobs.
    function leftOut(steps) {
        return steps.map(function (step, index) { return step.state === 'skipped' ? index + 1 : 0; }).filter(Boolean);
    }

    // The line under the list, in the words the parts of one change use. `grouped`: the plan is in groups.
    function line(steps, grouped) {
        var gone = leftOut(steps).length;

        return gone === steps.length ? (grouped ? 'Tick at least one group to start.' : 'Keep at least one to start.')
            : gone === 0 ? (grouped ? 'Untick a group you do not want, or open one to choose inside it.' : 'Untick anything you do not want.')
                // Beside "2 of 3 groups" a bare number would be read as groups: it counts changes.
                : gone + (!grouped ? '' : gone === 1 ? ' change' : ' changes') + ' left out. The AI will not make ' + (gone === 1 ? 'that one.' : 'those.');
    }

    // The most characters of a group's name, and of the one line that says why it matters.
    var GROUP_NAME = 80;
    var GROUP_WHY = 200;

    /*
     * A line of the AI's list that names a group: "GROUP: Mend the broken links | Two pages lead
     * nowhere". It is { name, why }, the reason '' when there is none, or null for any other line.
     */
    function groupLine(line) {
        var found = /^(?:[-*•#]{1,6}\s*)?(?:\*\*)?GROUP(?:\s+\d{1,2})?\s*(?:\*\*)?\s*:(.+)$/i.exec(String(line || '').trim());

        if (!found) {
            return null;
        }

        var words = found[1].replace(/`+/g, '').replace(/\*\*|__/g, '');
        var bar = words.indexOf('|');
        var tidy = function (part) { return part.replace(/\s+/g, ' ').trim(); };
        var name = tidy(bar === -1 ? words : words.slice(0, bar)).slice(0, GROUP_NAME);

        return name ? { name: name, why: bar === -1 ? '' : tidy(words.slice(bar + 1)).slice(0, GROUP_WHY) } : null;
    }

    /*
     * The groups of a list, or [] when it is a plain list. `places` holds the group of each step,
     * from 1. A list is in groups when there are two or more, every step is in one, each group has
     * a step, and the steps of a group stand together. One group alone is the plan itself.
     */
    function groupsOf(groups, places, count) {
        var list = Array.isArray(groups) ? groups : [];
        var at = Array.isArray(places) ? places : [];
        var last = 0;
        var ok = list.length >= 2 && count > 0 && at.length === count;

        at.forEach(function (place) {
            ok = ok && typeof place === 'number' && (place === last || place === last + 1) && place >= 1;
            last = place;
        });

        return ok && last === list.length ? list.map(function (group) {
            return { name: String(group && group.name || ''), why: String(group && group.why || '') };
        }) : [];
    }

    // How many of these states are ticked: a step before Start is `todo`, or `skipped` when it is not.
    function ticked(states) {
        return states.filter(function (state) { return state !== 'skipped'; }).length;
    }

    // "5 changes", with a space that does not break: the number is never alone at the end of a line.
    function changes(count) {
        // The count comes as a number, or as number() writes it.
        return count + '\u00a0' + (String(count) === '1' ? 'change' : 'changes');
    }

    /*
     * What the main button of a plan in groups will do, in its own words. `groups` holds the states
     * of the steps of each group. It names what is ticked and nothing else, so the press is all of
     * the plan or the parts of it that were chosen.
     */
    function doWords(groups) {
        var all = groups.length;
        var some = groups.filter(function (states) { return ticked(states) > 0; }).length;
        var chosen = groups.reduce(function (sum, states) { return sum + ticked(states); }, 0);
        var whole = groups.reduce(function (sum, states) { return sum + states.length; }, 0);

        if (chosen === 0) {
            return 'Do 0 of ' + all + '\u00a0groups';
        }

        if (some === all) {
            return 'Do all ' + all + '\u00a0groups' + (chosen === whole ? '' : ': ' + chosen + ' of ' + changes(whole));
        }

        return 'Do ' + some + ' of ' + all + '\u00a0groups: ' + changes(chosen);
    }

    // What a group says of itself, under its name: "3 changes", or "2 of 3 changes" once one is unticked.
    function countWords(states) {
        return ticked(states) === states.length ? changes(states.length) : ticked(states) + ' of ' + changes(states.length);
    }

    // The tick of a group: 'all' of its steps, 'some' or 'none'.
    function tickOf(states) {
        return ticked(states) === states.length ? 'all' : ticked(states) === 0 ? 'none' : 'some';
    }

    // The line over the groups: the size of the whole plan, and its order.
    function headWords(steps, groups) {
        return changes(steps) + ' in ' + groups + ' groups, most important\u00a0first';
    }

    // Steps with the ticks another copy of the same list had; as they were when it is not the same.
    function withTicks(steps, other) {
        var ticks = toSteps(other);
        var same = ticks.length === steps.length && steps.every(function (step, index) {
            return step.title === ticks[index].title;
        });

        return !same ? steps : steps.map(function (step, index) {
            var ticked = { id: 0, title: step.title, state: ticks[index].state, change_id: 0 };

            ['page', 'after', 'bare', 'group'].forEach(function (name) {
                if (step[name] !== undefined) {
                    ticked[name] = step[name];
                }
            });

            return ticked;
        });
    }

    // The most characters the box over Start takes, and the bytes of a request the server keeps
    // (JobTools::jobStart). It cuts a longer one and says nothing, so the box refuses it first.
    var WORDS_MOST = 1000;
    var REQUEST_BYTES = 8000;

    // What a plan asks before Start is { label, before, after }: the last two stand round the
    // person's words in the request every step is made with. With none it is the request as it was.
    function withWords(request, ask, words) {
        var said = String(words || '').replace(/\s+/g, ' ').trim();

        return ask && said ? request + ask.before + said + ask.after : request;
    }

    // Why the words cannot be sent, or ''. No character takes more than 3 bytes, so a number of
    // characters is a limit a person can count.
    function tooLong(request, ask, words) {
        var room = REQUEST_BYTES - new TextEncoder().encode(request + ask.before + ask.after).length;
        var most = Math.max(0, Math.min(WORDS_MOST, Math.floor(room / 3)));
        var long = String(words || '').trim().length;

        return long <= most ? '' : 'That is ' + long.toLocaleString('en-GB') + ' characters. It can be ' + most.toLocaleString('en-GB') + ' at most.';
    }

    // The ids of the steps that came to rest between two copies of one started list. A list seen
    // for the first time, or after another one, has none; nor has a step that is being made.
    function settled(was, now) {
        if (!was || !now || was.id !== now.id) {
            return [];
        }

        return now.steps.filter(function (step) {
            var old = was.steps.filter(function (one) { return one.id === step.id; })[0];

            return Boolean(old) && old.state !== step.state && step.state !== 'making';
        }).map(function (step) { return step.id; });
    }
    // wgl:plan-rules:end

    // The mark before the words of a step's state. Only one that is ready or published has a tick.
    var MARKS = { todo: 'ring', making: 'ring', review: 'check', live: 'check', undone: 'undo', rejected: 'close', skipped: 'minus' };
    // As long as the movement of .just-settled in app.css.
    var SETTLE_MS = 200;

    /*
     * Puts the marks on a started list each time it is drawn in `home`, before it is painted. The
     * row of a step that was seen to come to rest moves, once, and no other. A list drawn again at
     * once, as when the next step starts, goes on with that movement and does not repeat it.
     */
    function marks(home, icon) {
        var seen = null;

        function mark(row, step, since) {
            var state = row.querySelector('.job-state');
            var sign = icon(MARKS[step.state] || 'ring', 'job-mark ' + (step.state === 'making' ? 'st-accent' : state.firstChild.className));

            if (step.state !== 'making' && since < SETTLE_MS) {
                sign.classList.add('just-settled');
                sign.style.animationDelay = -since + 'ms';
                // Or it would move again when the list is folded and opened, or comes back on screen.
                window.setTimeout(function () { sign.classList.remove('just-settled'); }, SETTLE_MS - since + 50);
            }

            state.insertBefore(sign, state.firstChild);
        }

        function draw(list) {
            var rows = Array.prototype.slice.call(list.querySelectorAll('.job-step'));
            var now = { id: list.getAttribute('data-job'), at: {}, steps: rows.map(function (row) {
                var words = row.getAttribute('data-step').split(' ');

                return { id: words[0], state: words[1] };
            }) };

            if (seen && seen.id === now.id) {
                now.at = seen.at;
            }

            settled(seen, now).forEach(function (id) { now.at[id] = Date.now(); });
            seen = now;
            rows.forEach(function (row, index) {
                var step = now.steps[index];
                mark(row, step, Date.now() - (now.at[step.id] || 0));
            });
        }

        new MutationObserver(function (records) {
            records.forEach(function (record) {
                Array.prototype.forEach.call(record.addedNodes, function (node) {
                    if (node.nodeType === 1 && node.classList.contains('job-card')) {
                        draw(node);
                    }
                });
            });

            // The chat was closed: its list is drawn for the first time when it is opened again.
            if (!home.querySelector('.job-card')) {
                seen = null;
            }
        }).observe(home, { childList: true });
    }

    var cards = 0;

    // Under a step with no words to start from, while the box that takes a fact is on the card. It
    // stays when something is typed there: the box is one for all the steps, and nothing here can
    // tell which of them a fact is about.
    var BARE = 'No words to start from. Tell us one fact below, or the draft will be short.';

    /*
     * The card. plan: { title, plan, steps }. options:
     *   open     offer Start and the tick boxes; without it the plan is only read
     *   ready    true when the AI can work, false when it cannot, null while that is not known
     *   note     one line under Start
     *   onChange called with the steps after each tick
     *   onStart  called with the steps and with fail(words), which offers Start again
     *   ask      one optional question in a box above Start: { label, words, tooLong(words), onChange(words) }
     *            and, with `like` in it ({ label, choices: [{ id, name }] }), one choice under the box:
     *            the product the steps are written like. It is kept in the page of each step.
     */
    function card(tools, plan, options) {
        var el = tools.el;
        var steps = plan.steps;
        var number = ++cards;
        var starting = false;
        var ready = options.ready;
        var node = el('section', 'card plan plan-steps');
        var title = el('h2', 'card-title', plan.title || 'In steps');
        title.tabIndex = -1;
        node.appendChild(title);

        if (plan.plan) {
            var words = el('div', 'card-desc plan-text');
            tools.richText(words, plan.plan);
            node.appendChild(words);
        }

        // The groups of the plan that have a step, each with its steps. The plan is drawn in groups
        // when there are two or more and every step is in one: else it is the list it always was.
        var groups = (Array.isArray(plan.groups) ? plan.groups : []).map(function (group, index) {
            return { name: group.name, why: group.why, steps: steps.filter(function (step) { return step.group === index + 1; }) };
        }).filter(function (group) { return group.steps.length > 0; });
        var grouped = groups.length > 1 && groups.reduce(function (sum, group) { return sum + group.steps.length; }, 0) === steps.length;
        var statesOf = function (group) { return group.steps.map(function (step) { return step.state; }); };

        if (grouped) {
            node.classList.add('plan-groups');
        }

        node.appendChild(el('p', 'items-head', grouped ? headWords(steps.length, groups.length) : steps.length + ' steps, one at a time'));
        var list = null;
        var count = null;
        var foot = null;
        var go = null;
        var note = null;
        var box = null;
        var boxNote = null;
        var choice = null;
        // Each puts the tick and the count of one group right, after any tick.
        var groupTicks = [];
        var tickAll = null;
        var tickNone = null;

        // One step as it is read, with nothing to press.
        function plainRow(step) {
            var row = el('li', 'change-item');
            row.appendChild(el('span', 'item-text', step.title));

            if (step.state === 'skipped') {
                row.classList.add('left-out');
                row.appendChild(el('span', 'sr-only', ' (left out)'));
            }

            return row;
        }

        // The steps as they are read, with nothing to press: under the name of their group, with
        // the numbers they have in the whole list, when the plan is in groups.
        function plainList() {
            var plain = el(grouped ? 'div' : 'ol', grouped ? 'plan-group-list' : 'change-items');

            if (!grouped) {
                steps.forEach(function (step) { plain.appendChild(plainRow(step)); });

                return plain;
            }

            groups.forEach(function (group) {
                var part = el('section', 'plan-group' + (tickOf(statesOf(group)) === 'none' ? ' left-out' : ''));
                var name = el('p', 'group-name', group.name);

                if (tickOf(statesOf(group)) === 'none') {
                    name.appendChild(el('span', 'sr-only', ' (left out)'));
                }

                var items = el('ol', 'change-items');
                items.start = steps.indexOf(group.steps[0]) + 1;
                group.steps.forEach(function (step) { items.appendChild(plainRow(step)); });
                part.appendChild(name);

                // Why the group was in the plan stays beside what was agreed to, and what was not.
                if (group.why) {
                    part.appendChild(el('p', 'group-why', group.why));
                }

                part.appendChild(items);
                plain.appendChild(part);
            });

            return plain;
        }

        function refresh() {
            var none = leftOut(steps).length === steps.length;
            count.className = 'field-note' + (none ? ' st-err' : '');
            tools.setText(count, line(steps, grouped));
            go.hidden = ready !== true;
            go.disabled = starting || none || askTooLong();

            if (grouped) {
                tools.setText(go.lastChild, doWords(groups.map(statesOf)));
                groupTicks.forEach(function (put) { put(); });
                tickAll.disabled = starting || leftOut(steps).length === 0;
                tickNone.disabled = starting || none;
            }

            if (!starting) {
                tools.setText(note, ready === false ? 'Connect the AI to start this plan. You can read it and leave steps out now.' : options.note);
            }
        }

        // Says under the box that its words are too long, and is true while they are.
        function askTooLong() {
            var why = box ? options.ask.tooLong(box.value) : '';

            if (box) {
                tools.setText(boxNote, why);
                box.setAttribute('aria-invalid', String(why !== ''));
            }

            return why !== '';
        }

        function askBox() {
            var field = el('div', 'field');
            var label = el('label', '', options.ask.label);
            box = el('textarea', 'text-input');
            box.id = 'steps-' + number + '-ask';
            box.rows = 2;
            box.value = options.ask.words || '';
            label.htmlFor = box.id;
            boxNote = el('p', 'field-note st-err');
            boxNote.id = box.id + '-note';
            boxNote.setAttribute('role', 'status');
            box.setAttribute('aria-describedby', boxNote.id);
            box.addEventListener('input', function () {
                refresh();
                options.ask.onChange(box.value);
            });
            [label, box, boxNote].forEach(function (part) { field.appendChild(part); });

            return field;
        }

        // The choice is a mark on the page of every step, so it is kept and sent with the steps:
        // "/product/belt/#product-58&like=12".
        function likeChoice(like) {
            var MARK = /&like=(\d+)$/;
            var field = el('div', 'field');
            var label = el('label', '', like.label);
            choice = el('select', 'text-input');
            choice.id = 'steps-' + number + '-like';
            label.htmlFor = choice.id;
            [{ id: '', name: 'No example' }].concat(like.choices).forEach(function (one) {
                var option = el('option', '', one.name);
                option.value = one.id;
                choice.appendChild(option);
            });
            var was = steps.map(function (step) { return MARK.exec(step.page || ''); }).filter(Boolean)[0];
            choice.value = was ? was[1] : '';

            // A product that is no longer among the choices is no example.
            if (choice.selectedIndex === -1) {
                choice.value = '';
            }

            function mark() {
                steps.forEach(function (step) {
                    if (step.page) {
                        step.page = step.page.replace(MARK, '') + (choice.value ? '&like=' + choice.value : '');
                    }
                });
            }

            mark();
            choice.addEventListener('change', function () {
                mark();
                options.onChange(steps);
            });
            field.appendChild(label);
            field.appendChild(choice);

            return field;
        }

        // One step with its tick box. `put(on)` ticks or unticks it from its group, and says nothing.
        function tickRow(step, index) {
            var row = el('li', 'change-item' + (step.state === 'skipped' ? ' left-out' : ''));
            var choice = el('label', 'item-choice');
            var tick = el('input');
            tick.type = 'checkbox';
            tick.checked = step.state !== 'skipped';
            tick.id = 'steps-' + number + '-' + index;
            choice.appendChild(tick);
            choice.appendChild(el('span', 'step-number', (index + 1) + '.'));
            choice.appendChild(el('span', 'item-text', step.title));
            row.appendChild(choice);
            var lacks = null;

            // A step that is left out gets no draft, short or not: the words go, and the tick
            // no longer points at them, for a screen reader reads hidden words it is pointed at.
            function sayLacks() {
                if (lacks) {
                    lacks.hidden = !tick.checked;
                    tick[tick.checked ? 'setAttribute' : 'removeAttribute']('aria-describedby', lacks.id);
                }
            }

            if (step.bare && options.ask) {
                lacks = el('p', 'field-note step-lacks', BARE);
                lacks.id = tick.id + '-lacks';
                row.appendChild(lacks);
                sayLacks();
            }

            function put(on) {
                tick.checked = on;
                step.state = on ? 'todo' : 'skipped';
                row.classList.toggle('left-out', !on);
                sayLacks();
            }

            tick.addEventListener('change', function () {
                put(tick.checked);
                refresh();
                options.onChange(steps);
            });

            return { row: row, put: put };
        }

        /*
         * The plan in groups: one tick for each group, with its name and why it matters. A group
         * opens to show its steps, and one can be unticked there: nobody has to open a group.
         */
        function groupList() {
            var home = el('div', 'plan-group-list');
            var rows = [];

            groups.forEach(function (group, at) {
                var part = el('section', 'plan-group');
                var choice = el('label', 'item-choice group-choice');
                var tick = el('input');
                tick.type = 'checkbox';
                tick.id = 'steps-' + number + '-group-' + at;
                var words = el('span', 'group-words');
                words.appendChild(el('span', 'group-name', group.name));

                if (group.why) {
                    words.appendChild(el('span', 'group-why', group.why));
                }

                choice.appendChild(tick);
                choice.appendChild(words);
                part.appendChild(choice);
                var fold = el('details', 'group-items');
                var size = el('summary', 'group-count');
                var items = el('ol', 'change-items choosable');
                var mine = group.steps.map(function (step) {
                    var made = tickRow(step, steps.indexOf(step));
                    items.appendChild(made.row);

                    return made;
                });
                rows = rows.concat(mine);
                fold.appendChild(size);
                fold.appendChild(items);
                part.appendChild(fold);
                home.appendChild(part);
                tick.addEventListener('change', function () {
                    mine.forEach(function (one) { one.put(tick.checked); });
                    refresh();
                    options.onChange(steps);
                });
                groupTicks.push(function () {
                    var now = tickOf(statesOf(group));
                    tick.checked = now === 'all';
                    tick.indeterminate = now === 'some';
                    part.classList.toggle('left-out', now === 'none');
                    tools.setText(size, countWords(statesOf(group)));
                    // Two groups of two changes are told apart by a screen reader: the count has its group's name.
                    size.setAttribute('aria-label', group.name + ': ' + countWords(statesOf(group)).replace(/\u00a0/g, ' '));
                });
            });

            // "Tick all" and "Tick none" stand beside the main button: two presses choose two groups of nine.
            var all = function (on) {
                return function () {
                    rows.forEach(function (one) { one.put(on); });
                    refresh();
                    options.onChange(steps);
                };
            };
            tickAll = tools.button('Tick all', '', all(true));
            tickNone = tools.button('Tick none', '', all(false));

            return home;
        }

        if (options.open) {
            if (grouped) {
                list = groupList();
            } else {
                list = el('ol', 'change-items choosable');
                steps.forEach(function (step, index) { list.appendChild(tickRow(step, index).row); });
            }

            node.appendChild(list);
            count = el('p', 'field-note');
            count.setAttribute('role', 'status');
            node.appendChild(count);
            foot = el('div', 'plan-foot');

            if (options.ask) {
                foot.appendChild(askBox());
            }

            if (options.ask && options.ask.like) {
                foot.appendChild(likeChoice(options.ask.like));
            }

            var row = el('div', 'card-actions');
            go = tools.button('Start', 'primary', function () {
                starting = true;
                hold(true);
                refresh();
                options.onStart(steps, function (why) {
                    starting = false;
                    hold(false);
                    refresh();
                    tools.setText(note, why);
                    go.focus();
                });
            });
            row.appendChild(go);

            if (grouped) {
                // The two stay together: on a narrow card they go under the main button as a pair.
                var both = el('span', 'tick-both');
                both.appendChild(tickAll);
                both.appendChild(tickNone);
                row.appendChild(both);
            }

            foot.appendChild(row);
            note = el('p', 'reassure');
            note.setAttribute('role', 'status');
            foot.appendChild(note);
            node.appendChild(foot);
            refresh();
        } else {
            list = plainList();
            node.appendChild(list);
        }

        // What was sent is what is on screen: no tick and no word changes while Start is on its way.
        function hold(on) {
            Array.prototype.forEach.call(list.querySelectorAll('input'), function (tick) { tick.disabled = on; });

            if (box) {
                box.disabled = on;
            }

            if (choice) {
                choice.disabled = on;
            }
        }

        return {
            node: node,
            focus: function () { title.focus({ preventScroll: true }); },
            // As if Start was pressed, when it can be.
            start: function () {
                if (go && !go.hidden) {
                    go.click();
                }
            },
            // The AI was connected, or was signed out, while the plan waits.
            ready: function (now) {
                ready = now;

                if (go) {
                    refresh();
                }
            },
            // It started: a list to read, without the boxes and the button that can no longer be pressed.
            settle: function () {
                var plain = plainList();
                list.parentNode.replaceChild(plain, list);
                list = plain;
                foot.remove();

                if (box && box.value.trim()) {
                    node.appendChild(el('p', 'field-note', 'You added: ' + box.value.trim()));
                }

                if (choice && choice.value) {
                    node.appendChild(el('p', 'field-note', 'Written like: ' + choice.options[choice.selectedIndex].textContent));
                }

                if (!leftOut(steps).length) {
                    count.remove();
                }

                go = null;
            }
        };
    }

    /* ------------------------------------------- one plan in groups, made by the server -- */

    var SHOWN = 7;
    var EVERY = 3000;

    function number(n) {
        return String(Math.round(Number(n) || 0)).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    function counted(n, word) {
        return number(n) + '\u00a0' + word + (Number(n) === 1 ? '' : 's');
    }

    // How many of a group are in each state, and how many drafts were made of it.
    function tally(group) {
        var c = group.counts || {};
        var of = function (name) { return Number(c[name]) || 0; };

        return { todo: of('todo') + of('making'), failed: of('failed'), out: of('left_out'),
            made: of('review') + of('live') + of('undone') + of('rejected'), ready: of('review'), live: of('live'), undone: of('undone'),
            rejected: of('rejected'), total: Number(group.total) || 0 };
    }

    // Every thing of a plan or a group in one of these, under the words the card uses for them.
    var SUM_WORDS = [['ready', 'ready to publish'], ['live', 'live'], ['undone', 'undone'], ['rejected', 'discarded'],
        ['failed', 'failed'], ['not_made', 'not made'], ['left_out', 'left out']];

    function sumWords(sum) {
        return SUM_WORDS.filter(function (one) { return Number(sum[one[0]]); })
            .map(function (one) { return number(sum[one[0]]) + ' ' + one[1]; }).join(', ');
    }

    // What "Do the rest" will not start, and why, or '' when it starts everything that is not made.
    function notRest(sum) {
        var out = Number(sum.left_out) || 0;
        var failed = Number(sum.failed) || 0;
        var words = [out ? 'the ' + number(out) + ' left out' : '', failed ? 'the ' + number(failed) + ' that failed' : ''].filter(Boolean);

        return words.length ? 'Do the rest does not start ' + words.join(' or ') + ': each group says why.' : '';
    }

    // Publishing is asked for a few drafts at a time by this page, so it stops when the page is left.
    function publishingWords(live, ready) {
        return 'Publishing: ' + counted(live, 'thing') + ' live so far, ' + number(ready) + ' still to publish.'
            + ' Keep this page open: leaving it stops here, and the rest stay drafts.';
    }

    // What a group says of itself once the plan has started. Only a draft that exists is "made".
    function progressWords(group, running) {
        var t = tally(group);
        var sum = group.sum || {};
        var notMade = Number(sum.not_made) || 0;
        var leftOut = Number(sum.left_out) || 0;

        if (group.state === 'out') {
            if (notMade && leftOut) {
                return number(notMade) + ' not made, ' + number(leftOut) + ' left out';
            }

            return (notMade ? 'Not made: ' : 'Left out: ') + counted(t.total, 'thing');
        }

        if (group.state === 'live' && t.live === t.total) {
            return number(t.live) + ' of ' + number(t.total) + ' live';
        }

        var words = [number(t.made) + ' of ' + number(t.total) + ' made'];
        [[t.live, 'live'], [t.undone, 'undone'], [t.rejected, 'discarded'], [t.failed, 'failed'],
            [running && !group.stopped ? 0 : notMade, 'not made'], [leftOut, 'left out']].forEach(function (one) {
            if (one[0]) {
                words.push(number(one[0]) + ' ' + one[1]);
            }
        });

        if (group.stopped && t.todo) {
            words.push('stopped');
        }

        return words.join(', ');
    }

    // What a group says of its failures, to be read without opening it: how many, and the reason most share.
    function failWords(failed, because) {
        if (!failed) {
            return '';
        }

        var why = String(because && because.why || '').replace(/^Not kept:\s*/, '').replace(/[.\s]+$/, '')
            .replace(/^[A-Z](?=[a-z ])/, function (first) { return first.toLowerCase(); });
        var words = number(failed) + ' could not be made';

        if (!why) {
            return words + '.';
        }

        return words + (because.n >= failed ? ': ' : '. For ' + number(because.n) + ' of them: ') + why + '.';
    }

    // The groups that are folded away, each with its count, so that the card's sums can be done.
    function moreWords(groups) {
        var sum = groups.reduce(function (all, g) { return all + g.total; }, 0);

        return counted(groups.length, 'more group') + ' with ' + counted(sum, 'thing') + ': ' + groups.map(function (g) {
            return g.name + ' (' + (g.said || number(g.total) + (g.ticked ? '' : ', not ticked')) + ')';
        }).join(', ') + '.';
    }

    // What to offer once something of a plan is live: its first three groups not started, in the
    // plan's own order. One that says why it is unticked is only ever chosen on purpose.
    function planNext(groups) {
        return groups.filter(function (group) { return group.state === 'out' && !group.off; }).slice(0, 3);
    }

    // The main button before the press. `groups` holds {ticked, total, out} of each.
    function planDoWords(groups) {
        var on = groups.filter(function (g) { return g.ticked && g.total > g.out; });
        var chosen = on.reduce(function (sum, g) { return sum + g.total - g.out; }, 0);
        var all = number(groups.length) + '\u00a0' + (groups.length === 1 ? 'group' : 'groups');

        if (on.length === groups.length) {
            var short = on.some(function (g) { return g.out > 0; });

            return (groups.length === 1 ? 'Do this group' : 'Do all ' + all) + (short ? ': ' + changes(number(chosen)) : '');
        }

        return 'Do ' + on.length + ' of ' + all + (chosen ? ': ' + changes(number(chosen)) : '');
    }

    var ITEM_WORDS = { making: 'Being made', review: 'Draft', live: 'Published', undone: 'Undone', rejected: 'Discarded', failed: 'Failed',
        left_out: 'Left out' };

    /*
     * Draws the plan of this number, whatever it is about, and keeps it true: it asks for it every
     * few seconds while the server works, and every press is one call. `tools` holds el, button,
     * setText, api, say(state), changed() and canRun().
     */
    function work(tools, id) {
        var el = tools.el;
        var road = '/api/plans/' + id;
        var node = el('section', 'card plan plan-steps plan-work');
        var title = el('h2', 'card-title', 'Reading the plan');
        var head = el('p', 'items-head');
        var note = el('p', 'field-note');
        var list = el('div', 'plan-group-list');
        var more = el('div', 'plan-more');
        var you = el('div', 'plan-you');
        var foot = el('div', 'plan-foot');
        var status = el('p', 'card-desc');
        var actions = el('div', 'card-actions stacked');
        var under = el('p', 'reassure');
        var said = el('p', 'field-note');
        var held = el('ul', 'plan-held');
        var following = el('div', 'suggestions');
        var offered = '';
        var data = null;
        var parts = {};
        var full = {};
        var unticked = {};
        var ticks = {};
        var allGroups = false;
        var busy = '';
        var toGo = 0;
        // The group to undo once the publish call in hand has come back, or null.
        var undoAfter = null;
        var timer = null;
        var was = '';
        var asked = 0;

        node.setAttribute('data-plan', String(id));
        title.tabIndex = -1;
        status.setAttribute('role', 'status');
        said.setAttribute('role', 'status');
        foot.appendChild(status);
        foot.appendChild(actions);
        foot.appendChild(under);
        foot.appendChild(said);
        foot.appendChild(held);
        var yesBox = el('div', 'plan-yes');
        foot.appendChild(yesBox);
        foot.appendChild(following);
        [title, head, note, foot, list, more, you].forEach(function (part) { node.appendChild(part); });

        var main = tools.button('', 'primary', function () { press(main); });
        var stop = tools.button('Stop', '', function () { act({ do: 'stop', group_id: 0 }); });
        var rest = tools.button('Do the rest', '', function () { act({ do: 'run' }); });
        var connect = tools.button('Connect the AI to fix these', 'primary', function () { tools.connect(); });
        connect.hidden = true;
        // Pressed while publishing: no further publish call is made, and what is live then comes off.
        var undo = tools.button('Undo the whole plan', '', function () {
            if (busy !== 'publish') {
                repeat('undo', 0);

                return;
            }

            undoAfter = 0;
            draw();
        });
        var tickAll = tools.button('Tick all', '', function () { tickEvery(true); });
        var tickNone = tools.button('Tick none', '', function () { tickEvery(false); });
        var both = el('span', 'tick-both');
        both.appendChild(tickAll);
        both.appendChild(tickNone);
        [main, connect, stop, rest, undo, both].forEach(function (part) { actions.appendChild(part); });

        function before() {
            return data.state === 'ready';
        }

        function isTicked(group) {
            return ticks[group.id] === undefined ? Boolean(group.ticked) : ticks[group.id];
        }

        function outOf(group) {
            return Object.keys(unticked[group.id] || {}).length;
        }

        // A group that says why it is unticked is never ticked by "Tick all".
        function tickEvery(on) {
            data.groups.forEach(function (group) {
                if (!on || !group.off) {
                    ticks[group.id] = on;

                    if (on) {
                        delete unticked[group.id];
                    }

                    // Its rows are drawn again, so that each box shows what will be made.
                    if (parts[group.id]) {
                        parts[group.id].drawn = '';
                    }
                }
            });
            draw();
        }

        function press(button) {
            if (button.getAttribute('data-does') === 'run') {
                var leave = [];
                // Only of the groups that are run: another may be done later, all of it.
                data.groups.filter(isTicked).forEach(function (group) {
                    leave = leave.concat(Object.keys(unticked[group.id] || {}).map(Number));
                });
                act({ do: 'run', groups: data.groups.filter(function (g) { return isTicked(g) && g.total > outOf(g); }).map(function (g) { return g.id; }), leave_out: leave });
            } else if (button.getAttribute('data-does') === 'rest') {
                act({ do: 'run' });
            } else {
                repeat('publish', 0);
            }
        }

        // A call that broke off may have done part of its work, so the plan is read again.
        function failed(error) {
            busy = '';
            tools.setText(said, error.status === 401 ? 'You are signed out. Reload the page and sign in: the plan is kept.'
                : (error.status && error.status < 500 ? error.message : 'The server did not finish. What is done is shown here: press again for the rest.'));
            draw();
            read();
        }

        function act(body) {
            busy = body.do;
            tools.setText(said, '');
            draw();
            tools.api(road, { method: 'POST', body: body }).then(function (answer) {
                busy = '';
                take(answer);
            }).catch(failed);
        }

        // Publish and Undo go a few drafts to a call, until none is left to try. Posts that a
        // Publish would take off the site are said first, and wait for one yes.
        function repeat(what, group, off) {
            var takes = data.groups.reduce(function (sum, g) { return sum + (group === 0 || g.id === group ? g.takes || 0 : 0); }, 0);
            yesBox.textContent = '';

            if (what === 'publish' && takes > 0 && !off) {
                yesBox.appendChild(el('p', 'reassure', 'This takes ' + counted(takes, 'post') + ' off your site. A link to one of them will show “not found”. Undo puts them back.'));
                var yes = tools.button('Yes, publish', 'primary', function () { repeat(what, group, true); });
                var answers = el('div', 'card-actions');
                answers.appendChild(yes);
                answers.appendChild(tools.button('Not now', '', function () {
                    yesBox.textContent = '';
                }));
                yesBox.appendChild(answers);
                yes.focus();

                return;
            }

            var why = {};
            var after = 0;
            // What this press has left to publish: a draft made after it is not part of it.
            toGo = data.groups.reduce(function (sum, g) { return sum + (group === 0 || g.id === group ? tally(g).ready : 0); }, 0);
            // What the card shows as this is pressed, and the same for every call of the press.
            var print = data.print;
            busy = what;
            held.textContent = '';
            tools.setText(said, '');
            draw();

            function reasons() {
                Object.keys(why).forEach(function (reason) {
                    held.appendChild(el('li', null, counted(why[reason], 'draft') + (what === 'publish' ? ' not published: ' : ' not undone: ') + reason));
                });
            }

            (function next() {
                var body = { do: what, group_id: group, after: after };

                if (what === 'publish') {
                    body.sure = true;
                    body.off = off === true;
                    body.print = print;
                }

                tools.api(road, { method: 'POST', body: body }).then(function (answer) {
                    (answer.held || []).forEach(function (one) { why[one.why] = (why[one.why] || 0) + 1; });
                    toGo = answer.left;
                    take(answer.plan);

                    if (what === 'publish' && undoAfter !== null) {
                        undoNow();

                        return;
                    }

                    if (answer.more > 0 && answer.next !== after) {
                        after = answer.next;
                        next();

                        return;
                    }

                    busy = '';
                    reasons();
                    tools.changed();
                    draw();
                    title.focus({ preventScroll: true });
                    tools.published(!held.firstChild);
                }).catch(function (error) {
                    // What earlier calls held back is still said.
                    reasons();
                    tools.changed();

                    if (what === 'publish' && undoAfter !== null) {
                        undoNow();

                        return;
                    }

                    failed(error);
                });
            }());
        }

        function undoNow() {
            var group = undoAfter;
            undoAfter = null;
            busy = '';
            repeat('undo', group);
        }

        function itemRow(group, item) {
            var row = el('li', 'change-item');

            if (before()) {
                var choice = el('label', 'item-choice');
                var tick = el('input');
                tick.type = 'checkbox';
                // In an unticked group nothing will be made, and no box says otherwise.
                tick.checked = isTicked(group) && !(unticked[group.id] || {})[item.id];
                tick.disabled = !isTicked(group);
                tick.addEventListener('change', function () {
                    var mine = unticked[group.id] = unticked[group.id] || {};

                    if (tick.checked) {
                        delete mine[item.id];
                    } else {
                        mine[item.id] = true;
                    }

                    draw();
                });
                choice.appendChild(tick);
                choice.appendChild(el('span', 'item-text', item.label || item.ref));
                row.appendChild(choice);

                return row;
            }

            row.appendChild(el('span', 'item-text', item.label || item.ref));
            var state = ITEM_WORDS[item.state] || 'Waiting';
            row.appendChild(el('span', 'field-note item-state', state + (item.why ? ': ' + item.why : '')));

            if (item.line) {
                row.appendChild(el('span', 'field-note item-line', item.line));
            }

            return row;
        }

        // All of a group's items, asked for again only when what became of them has changed.
        function readAll(group) {
            var part = parts[group.id];
            var print = JSON.stringify(group.counts || {});
            part.print = print;
            tools.api(road + '?group=' + group.id).then(function (answer) {
                // An older answer that comes in late is not the latest.
                if (part.print !== print) {
                    return;
                }

                full[group.id] = answer.group.items;
                part.drawn = '';
                draw();
            }).catch(function (error) {
                part.print = '';
                tools.setText(said, error.message);
            });
        }

        function groupPart(group) {
            var part = parts[group.id] = { drawn: '', print: '' };
            var box = part.node = el('section', 'plan-group');
            var choice = el('label', 'item-choice group-choice');
            var tick = part.tick = el('input');
            var words = el('span', 'group-words');
            tick.type = 'checkbox';
            words.appendChild(el('span', 'group-name', group.name));
            words.appendChild(el('span', 'group-why', group.why || ''));
            part.off = el('span', 'group-off', group.off || '');
            words.appendChild(part.off);
            choice.appendChild(tick);
            choice.appendChild(words);
            tick.addEventListener('change', function () {
                ticks[group.id] = tick.checked;
                part.drawn = '';

                if (tick.checked) {
                    delete unticked[group.id];
                }

                draw();
            });
            var fold = part.fold = el('details', 'group-items');
            part.count = el('summary', 'group-count');
            part.items = el('ol', 'change-items');
            part.all = tools.button('', 'quiet', function () { readAll(part.group); });
            part.all.classList.add('show-all');
            fold.appendChild(part.count);
            fold.appendChild(part.items);
            fold.appendChild(part.all);
            // What was not made and why, seen without opening anything.
            part.because = el('p', 'field-note');
            part.bad = el('ul', 'plan-held');
            part.badPrint = '';
            var row = part.row = el('div', 'card-actions');
            part.publish = tools.button('', '', function () { repeat('publish', group.id); });
            part.stop = tools.button('Stop this group', '', function () { act({ do: 'stop', group_id: group.id }); });
            part.undo = tools.button('', '', function () { repeat('undo', group.id); });
            part.go = tools.button('Do this group', '', function () {
                act({ do: 'run', groups: data.groups.filter(function (g) { return g.id === group.id || g.state !== 'out'; }).map(function (g) { return g.id; }) });
            });
            [part.publish, part.stop, part.undo, part.go].forEach(function (b) { row.appendChild(b); });
            [choice, fold, part.because, part.bad, row].forEach(function (b) { box.appendChild(b); });
            list.appendChild(box);

            return part;
        }

        function readBad(group, print) {
            var part = parts[group.id];
            part.badPrint = print;
            tools.api(road + '?group=' + group.id).then(function (answer) {
                // A later state of the group has been drawn since.
                if (part.badPrint !== print) {
                    return;
                }

                var bad = answer.group.items.filter(function (item) { return item.state === 'failed' || (item.state === 'left_out' && group.state !== 'out'); });
                part.bad.textContent = '';
                bad.slice(0, SHOWN).forEach(function (item) {
                    part.bad.appendChild(el('li', null, (item.label || item.ref) + ': ' + (item.why || ITEM_WORDS[item.state])));
                });

                if (bad.length > SHOWN) {
                    part.bad.appendChild(el('li', null, 'And ' + number(bad.length - SHOWN) + ' more, under Show all.'));
                }
            }).catch(function () {
                part.badPrint = '';
            });
        }

        function drawGroup(group, at, severalReady) {
            var part = parts[group.id] || groupPart(group);
            var t = tally(group);
            var waiting = before();
            part.group = group;
            // A group with failures is never folded away with the others.
            part.node.hidden = !allGroups && at >= SHOWN && !t.failed;
            part.node.setAttribute('data-group', String(group.id));
            part.node.setAttribute('data-state', group.state);
            part.node.setAttribute('data-total', String(t.total));
            part.node.setAttribute('data-ready', String(t.ready));
            part.tick.hidden = !waiting;
            part.tick.disabled = !waiting || busy !== '';
            var out = outOf(group);
            part.tick.checked = isTicked(group) && !out;
            part.tick.indeterminate = isTicked(group) && out > 0 && out < t.total;
            // A group that "Do the rest" will not start goes on saying why.
            part.off.hidden = !group.off || !(waiting || group.state === 'out');
            tools.setText(part.count, !waiting ? progressWords(group, data.state === 'running')
                : (out ? number(t.total - out) + ' of ' + counted(t.total, 'thing') : counted(t.total, 'thing')));
            part.count.setAttribute('aria-label', group.name + ': ' + part.count.textContent.replace(/\u00a0/g, ' '));

            // The first drafts of the group being made are shown without a press, once.
            if (group.state === 'making' && t.ready > 0 && !part.opened) {
                part.opened = part.fold.open = true;
            }

            if (full[group.id] && part.print !== JSON.stringify(group.counts || {})) {
                readAll(group);
            }

            tools.setText(part.because, waiting ? '' : failWords(t.failed, group.because));
            part.because.hidden = !part.because.textContent;
            var badPrint = waiting || group.state === 'out' || !(t.failed || t.out) ? '' : t.failed + ':' + t.out;

            if (!badPrint) {
                part.badPrint = '';
                part.bad.textContent = '';
            } else if (badPrint !== part.badPrint) {
                readBad(group, badPrint);
            }

            var items = full[group.id] || group.items || [];
            var print = JSON.stringify([waiting, items]);

            if (print !== part.drawn) {
                part.drawn = print;
                part.items.textContent = '';
                items.forEach(function (item) { part.items.appendChild(itemRow(group, item)); });
            }

            part.all.hidden = items.length >= t.total;
            tools.setText(part.all, 'Show all ' + number(t.total));
            var idle = busy === '';
            part.publish.hidden = waiting || !t.ready || !severalReady;
            tools.setText(part.publish, t.ready === 1 ? 'Publish this one' : 'Publish these ' + number(t.ready));
            part.stop.hidden = !(data.state === 'running' && !group.stopped && t.todo && group.state !== 'out');
            part.undo.hidden = !t.live;
            tools.setText(part.undo, t.live === 1 ? 'Undo this one' : 'Undo these ' + number(t.live));
            part.go.hidden = !(group.state === 'out' && data.state !== 'running' && data.ai !== false && tools.canRun());
            [part.publish, part.stop, part.undo, part.go].forEach(function (b) { b.disabled = !idle; });
            part.row.hidden = [part.publish, part.stop, part.undo, part.go].every(function (b) { return b.hidden; });
        }

        // After a publish: the next most useful things of this plan, one press each.
        function drawNext(live) {
            var groups = live && data.state !== 'running' && data.ai !== false && tools.canRun() ? planNext(data.groups) : [];
            var print = JSON.stringify(groups.map(function (group) { return [group.id, group.name]; }));
            following.hidden = !groups.length;

            if (print !== offered) {
                offered = print;
                following.textContent = '';
                groups.forEach(function (group) {
                    following.appendChild(tools.button('Next: ' + group.name, 'quiet', function () {
                        act({ do: 'run', groups: data.groups.filter(function (g) { return g.id === group.id || g.state !== 'out'; }).map(function (g) { return g.id; }) });
                    }));
                });
            }

            Array.prototype.forEach.call(following.children, function (b) { b.disabled = busy !== ''; });
        }

        function draw() {
            if (!data) {
                return;
            }

            var waiting = before();
            var running = data.state === 'running';
            var groups = data.groups;
            // The server says when no AI is there, whatever the sign-in line has heard.
            var canRun = data.ai !== false && tools.canRun();
            var severalReady = groups.filter(function (g) { return tally(g).ready > 0; }).length > 1;
            var sum = function (name) { return groups.reduce(function (all, g) { return all + tally(g)[name]; }, 0); };
            var ready = sum('ready');
            var live = sum('live');
            var left = groups.filter(function (g) { return g.state !== 'out'; }).reduce(function (all, g) { return all + tally(g).todo; }, 0);
            node.setAttribute('data-state', data.state);
            tools.setText(title, data.title);
            var lost = running || waiting ? 0 : sum('failed');
            tools.setText(head, counted(data.total, 'thing') + ' in ' + counted(groups.length, 'group')
                + (lost ? '. ' + number(lost) + ' could not be made: each group says why. Ask for those in words, a few at a time.' : ''));
            tools.setText(note, data.note || '');
            note.hidden = !data.note;
            groups.forEach(function (group, at) { drawGroup(group, at, severalReady); });

            var hidden = allGroups ? [] : groups.slice(SHOWN).filter(function (g) { return !tally(g).failed; });
            more.hidden = !hidden.length;

            if (hidden.length) {
                more.textContent = '';
                more.appendChild(el('p', 'field-note', moreWords(hidden.map(function (g) {
                    var on = isTicked(g) && g.total > outOf(g);

                    return { name: g.name, total: tally(g).total, ticked: on,
                        said: !waiting ? progressWords(g, data.state === 'running') : (on && outOf(g) ? number(g.total - outOf(g)) + ' of ' + number(g.total) : '') };
                }))));
                more.appendChild(tools.button('Show them', '', function () {
                    allGroups = true;
                    draw();
                }));
            }

            var yours = data.you || [];
            you.hidden = !yours.length;

            if (yours.length && !you.firstChild) {
                you.appendChild(el('h3', 'plan-you-title', 'For you to do'));
                var ul = el('ul');
                yours.forEach(function (one) { ul.appendChild(el('li', null, one.what + (one.where ? ': ' + one.where : ''))); });
                you.appendChild(ul);
            }

            var does = '';
            var label = '';
            // What the server says is not made, the same number the line above the button gives.
            var after = Number(data.rest) || 0;

            if (waiting) {
                var mine = groups.map(function (g) { return { ticked: isTicked(g), total: tally(g).total, out: outOf(g) }; });
                does = canRun ? 'run' : '';
                label = planDoWords(mine);
                main.disabled = busy !== '' || !mine.some(function (g) { return g.ticked && g.total > g.out; });
            } else {
                main.disabled = busy !== '';

                if (ready) {
                    does = 'publish';
                    label = 'Publish everything ready (' + number(ready) + ')';
                } else if (!running && after && canRun) {
                    does = 'rest';
                    label = 'Do the rest: ' + number(after) + ' not made';
                }
            }

            // Undo stays live while this runs, so the main button is what says that it runs.
            if (busy === 'publish') {
                does = 'publish';
                label = 'Publishing';
                main.disabled = true;
            }

            main.hidden = does === '';
            main.setAttribute('data-does', does);
            tools.setText(main, label);
            stop.hidden = !running;
            rest.hidden = !(!waiting && !running && after && ready && canRun);
            tools.setText(rest, 'Do the rest: ' + number(after) + ' not made');
            undo.hidden = !live && busy !== 'publish';
            drawNext(live);
            both.hidden = !waiting || groups.length < 2 || !canRun;
            connect.hidden = canRun || !(waiting || (!running && after)) || !tools.connect;
            [stop, rest, tickAll, tickNone].forEach(function (b) { b.disabled = busy !== ''; });
            undo.disabled = busy !== '' && !(busy === 'publish' && undoAfter === null);

            // Of what was asked for: an unticked group is not part of it.
            var made = sum('made');
            var all = made + left + sum('failed');
            var words = '';
            // The server's sum, so that the numbers add up to the head's.
            var tallied = sumWords(data.sum || {});

            if (busy === 'publish') {
                words = publishingWords(live, toGo) + (undoAfter === null ? '' : ' Undo starts after this step.');
            } else if (busy === 'undo') {
                words = 'Undoing: ' + counted(live, 'thing') + ' still live, ' + number(sum('undone')) + ' undone, ' + number(ready) + ' still drafts.';
            } else if (running) {
                words = number(made) + ' of ' + counted(all, 'draft') + ' made' + (sum('failed') ? ', ' + number(sum('failed')) + ' failed' : '')
                    + '. This carries on if you close the browser.';
            } else if (data.state === 'stopped') {
                words = 'Stopped. ' + (tallied || 'Nothing was made.') + (tallied ? '.' : '');
            } else if (data.state === 'done') {
                words = tallied || 'Nothing was made.';
            }

            if (!busy && !waiting && !running && after && canRun) {
                words += (words ? ' ' : '') + notRest(data.sum || {});
            }

            words = words.trim();
            status.hidden = !words;

            // Said again only when it changed, so a screen reader is not told the same every time.
            if (status.textContent !== words) {
                tools.setText(status, words);
            }

            under.hidden = does !== 'run' && !(ready && !live);
            tools.setText(under, waiting ? 'This makes drafts. Nothing is live until you publish.'
                : (running ? 'Nothing is live yet. Stop keeps the drafts that are made.' : 'Nothing is live yet.'));

            if (waiting && !canRun) {
                under.hidden = false;
                tools.setText(under, tools.connect ? 'Nothing has been changed.' : 'Connect the AI to fix these.');
            }
        }

        // The button on the page says running while the server works, then ready or stopped.
        function tell() {
            if (data.state === 'running') {
                tools.say('running');
            } else if (was === 'running') {
                tools.say(data.state === 'stopped' ? 'stopped' : 'ready');
                tools.changed();
            }

            was = data.state;
        }

        function take(plan) {
            data = plan;
            asked++;
            tell();
            draw();
            tools.drawn();
            window.clearTimeout(timer);

            if (data.state === 'running') {
                timer = window.setTimeout(read, EVERY);
            }
        }

        function read() {
            var mine = asked;

            // Another conversation is on screen: this card is gone, and so are its questions.
            if (data && !node.isConnected) {
                return;
            }

            tools.api(road).then(function (plan) {
                // An answer that a press has overtaken is out of date.
                if (mine === asked && node.isConnected) {
                    take(plan);
                }
            }).catch(function (error) {
                if (error.status === 401 || error.status === 404 || !data) {
                    tools.setText(said, error.message);

                    if (!data) {
                        tools.setText(title, 'The plan could not be read');
                    }

                    return;
                }

                window.clearTimeout(timer);
                timer = window.setTimeout(read, EVERY * 2);
            });
        }

        read();

        return { node: node, read: read, draw: draw };
    }

    window.WebgenticPlan = { MOST: MOST, toSteps: toSteps, leftOut: leftOut, withTicks: withTicks, withWords: withWords, tooLong: tooLong, needs: needs, heldByDraft: heldByDraft, heading: heading, waiting: waiting, carryWords: carryWords, settled: settled, groupLine: groupLine, groupsOf: groupsOf, marks: marks, card: card, work: work, planDoWords: planDoWords, failWords: failWords, moreWords: moreWords, progressWords: progressWords, publishingWords: publishingWords };
}());
