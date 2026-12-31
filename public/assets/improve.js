/*
 * Webgentic Local: Improve. The AI looks at the website and says what to do, and each thing it finds
 * can be asked for in one press. This file draws the offers on the start screen, the list of checks,
 * a check while it runs, and its report.
 *
 * Plain ES5, no build step. Every word of a report was written by the AI about the site's own pages:
 * it goes in with textContent (through el), never as markup. A press on Fix sends a request like
 * one that was typed: it is planned, drafted and reviewed, and goes live only with Publish.
 */
(function () {
    'use strict';

    var W = window.WebgenticLocal;
    var view = document.getElementById('improve-view');
    var body = document.getElementById('improve-body');

    if (!W || !view || !body) {
        return;
    }

    var el = W.el;
    var btn = W.button;
    var SVG_NS = 'http://www.w3.org/2000/svg';
    var own = document.getElementById('own-jobs');
    var startBox = document.getElementById('examples');
    // What GET /api/improve said last, and the run on the screen (0: the list).
    var known = null;
    var openRun = 0;
    var openKey = '';
    var wide = false;
    var timer = 0;
    var aim = 'site';

    var SEVERITY = { high: 'Do first', medium: 'Worth doing', low: 'When you can' };
    var EFFORT = { small: 'Small change', medium: 'Medium change', large: 'Big change' };
    var STATE = {
        asked: 'The AI is working on it', draft: 'A draft is waiting for you', published: 'Fixed and published', later: 'Put aside', done: 'You marked this as done'
    };

    // The arrow at the end of a row that opens something.
    function arrow() {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('class', 'ico im-arrow');
        svg.setAttribute('aria-hidden', 'true');
        var path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', 'M4 12h15M13 6l6 6-6 6');
        svg.appendChild(path);

        return svg;
    }

    function plural(n, one, many) {
        return n + ' ' + (n === 1 ? one : many);
    }

    function post(path, data) {
        return W.api(path, { method: 'POST', body: data || {} });
    }

    // "/rooms/garden-suite/" as a person would say it: "Garden suite".
    function pageWords(path) {
        var whole = decode(String(path || '')).split('#')[0];
        var last = whole.split('?')[0].split('/').filter(Boolean).pop() || '';

        // A site that names its pages by number: the number is all there is to say.
        if (last === '' && whole.indexOf('?') !== -1) {
            return whole;
        }

        var words = last.replace(/\.[a-z]{2,5}$/i, '').replace(/[-_+]+/g, ' ').trim();

        return words ? words.charAt(0).toUpperCase() + words.slice(1) : 'Home page';
    }

    // In the middle of a sentence.
    function pageNamed(path) {
        var words = pageWords(path);

        return words === 'Home page' ? 'the home page' : words;
    }

    function decode(path) {
        try {
            return decodeURIComponent(path);
        } catch (e) {
            return path;
        }
    }

    // One row a person presses: what it is, a line about it, and an arrow.
    function rowButton(title, sub, press) {
        var row = el('button', 'im-row');
        row.type = 'button';
        var words = el('span', 'im-row-words');
        words.appendChild(el('span', 'im-row-title', title));

        if (sub) {
            words.appendChild(el('span', 'im-row-sub', sub));
        }

        row.appendChild(words);
        row.appendChild(arrow());
        row.addEventListener('click', press);

        return row;
    }

    // How much it matters, in words, before the line under the title.
    function sayLevel(row, severity) {
        var sub = row.querySelector('.im-row-sub') || row.querySelector('.im-row-words').appendChild(el('span', 'im-row-sub'));
        row.classList.add(severity);
        sub.insertBefore(el('b', null, SEVERITY[severity] + '. '), sub.firstChild);
    }

    /* --------------------------------------------------------------- reading -- */

    function load() {
        return W.api('/api/improve').then(function (data) {
            known = data;
            drawStart();
            loadOffers();

            if (!view.hidden && !openRun) {
                drawHome();
            }

            follow();

            return data;
        });
    }

    // While something runs, it is asked how far it is: often on its own screen, now and then elsewhere.
    function follow() {
        window.clearTimeout(timer);

        if (known && known.running.length && !openRun) {
            timer = window.setTimeout(function () { load().catch(follow); }, 4000);
        }
    }

    function tellWrong(where, error) {
        where.textContent = '';
        where.appendChild(el('p', 'im-wrong', error.message || 'Something went wrong.'));
    }

    /* -------------------------------------------------------------- starting -- */

    var starting = false;

    function start(skill, page, pressed) {
        if (starting) {
            return;
        }

        starting = true;

        if (pressed) {
            pressed.setAttribute('aria-busy', 'true');
        }

        post('/api/improve', { skill: skill, page: page || '' }).then(function (data) {
            starting = false;
            show(data);
        }, function (error) {
            starting = false;

            if (pressed) {
                pressed.removeAttribute('aria-busy');
                var said = pressed.parentNode.querySelector('.im-wrong') || pressed.parentNode.insertBefore(el('p', 'im-wrong'), pressed.nextSibling);
                said.setAttribute('role', 'alert');
                W.setText(said, error.message);
            }
        });
    }

    /* ---------------------------------------------------------- start screen -- */

    // What the checks in code suggest on a site nothing was looked at yet. Asked after the screen
    // is drawn, so it never holds the drawer up.
    var offered = [];

    function untouched() {
        return !known.running.length && !known.next.length && !known.skills.some(function (one) { return one.last || one.pages_done.length; });
    }

    function loadOffers() {
        if (!startBox || !untouched()) {
            return;
        }

        W.api('/api/offers').then(function (data) {
            var had = offered.length;
            offered = data.offers || [];

            // Drawn again too when what was suggested has all been done.
            if (offered.length || had) {
                drawStart();
            }
        }, function () {
            // The screen stays as it is.
        });
    }

    // The person asked to see what can be checked, on the first screen of the window.
    var checksShown = false;
    var checksRoom = false;

    // Three things worth doing, then what can be looked at. Nothing about the past: that is History.
    function drawStart() {
        if (!startBox) {
            return;
        }

        startBox.textContent = '';

        if (!known) {
            return;
        }

        // Three suggestions about this site, and nothing beside them.
        if (offered.length && untouched()) {
            startBox.appendChild(el('h2', 'im-group', 'Worth doing next'));
            var about = el('div', 'im-list');
            offered.slice(0, 3).forEach(function (offer) {
                about.appendChild(rowButton(offer.words, '', function () { W.pressOffer(offer); }));
            });
            startBox.appendChild(about);

            return;
        }

        if (!known.ai) {
            return;
        }

        known.running.slice(0, 1).forEach(function (run) { startBox.appendChild(runStrip(run)); });
        var fresh = [];
        known.skills.forEach(function (one) {
            [one.last].concat(one.pages_done).forEach(function (done) {
                if (done && !done.seen) {
                    fresh.push({ title: one.title, done: done });
                }
            });
        });
        fresh.sort(function (a, b) { return b.done.id - a.done.id; });
        fresh.slice(0, 1).forEach(function (one) {
            var row = rowButton(one.title + ': the report is ready', one.done.headline, function () { openReport(one.done.id); });
            row.classList.add('fresh');
            startBox.appendChild(row);
        });

        var offers = known.next.slice(0, 3).map(function (one) {
            var row = rowButton(one.title, one.page ? pageWords(one.page) : one.skill_title, function () { openReport(one.run_id, one.key); });
            sayLevel(row, one.severity);

            return row;
        });

        if (!offers.length) {
            offers = (known.profile.ideas || []).slice(0, 3).map(function (idea) {
                return rowButton(idea.title, '', function () { W.prefill(idea.request); });
            });
        }

        if (offers.length) {
            startBox.appendChild(el('h2', 'im-group', 'Worth doing next'));
            var list = el('div', 'im-list');
            offers.forEach(function (row) { list.appendChild(row); });
            startBox.appendChild(list);
        }

        // In a small window on the website the checks are one press away while something is worth
        // doing, and it grows for them. A window with the room shows them at once.
        checksRoom = document.documentElement.classList.contains('roomy');

        if (offers.length && !checksShown && !checksRoom && document.documentElement.classList.contains('in-dock')) {
            var show = el('button', 'im-tile im-show', 'What the AI can check');
            show.type = 'button';
            show.setAttribute('aria-expanded', 'false');
            show.addEventListener('click', function () {
                checksShown = true;
                drawStart();
                var first = startBox.querySelector('.im-grid button');

                if (first) {
                    first.focus();
                }
            });
            startBox.appendChild(show);

            return;
        }

        startBox.appendChild(el('h2', 'im-group', 'What the AI can check'));
        var grid = el('div', 'im-grid');
        var here = W.pageAddress();

        // What was found last time opens its report; what was never looked at starts.
        var offer = function (words, skill, page) {
            var last = lastOf(skill, page);
            var busy = known.running.filter(function (run) { return run.skill === skill.id && run.page === page; })[0];
            var one = el('button', 'im-tile');
            one.type = 'button';
            one.title = skill.about + (last ? ' Last looked at ' + W.when(last.at).toLowerCase() + '.' : '');
            one.appendChild(el('span', 'im-tile-name', words));
            var state = busy ? 'At work' : !last ? '' : last.open ? last.open + ' to do' : 'All done';
            one.appendChild(state ? el('span', 'im-tile-state', state) : arrow());
            one.addEventListener('click', function () {
                if (busy || last) {
                    openReport((busy || last).id);
                } else {
                    start(skill.id, page, one);
                }
            });
            grid.appendChild(one);
        };

        [['page', 'This page', here], ['seo', 'This page on Google', here], ['whole', 'Whole site', ''], ['seo', 'SEO', ''], ['speed', 'Speed', ''],
            ['conversion', 'Conversion', ''], ['security', 'Security', ''], ['usability', 'Design', '']].forEach(function (row, i) {
            var skill = skillOf(row[0]);

            if (skill && (i > 1 || here !== '')) {
                offer(row[1], skill, row[2]);
            }
        });
        startBox.appendChild(grid);
        var all = btn('All checks and reports', 'quiet', function () { W.showView('improve'); });
        all.classList.add('im-all');
        all.appendChild(W.icon('chev'));
        startBox.appendChild(all);
    }

    // The newest report of a check: of the whole website, or of one page.
    function lastOf(skill, page) {
        return page === '' ? skill.last : skill.pages_done.filter(function (one) { return one.page === page; })[0] || null;
    }

    function skillOf(id) {
        return known ? known.skills.filter(function (one) { return one.id === id; })[0] : null;
    }

    function runStrip(run) {
        var strip = rowButton(run.title + (run.state === 'waiting' ? ' is next' : ' is at work'), run.line || 'Starting', function () { openReport(run.id); });
        strip.classList.add('running');

        return strip;
    }

    /* ----------------------------------------------------------- the list -- */

    function drawHome() {
        openRun = 0;
        setWide(false);
        W.nameImprove('');
        own.hidden = false;
        body.textContent = '';
        body.className = 'im-body';

        if (!known) {
            body.appendChild(el('p', 'im-quiet', 'Reading what is known about your website'));

            return;
        }

        if (!known.ai) {
            var none = el('div', 'im-known');
            none.appendChild(el('p', 'im-known-what', 'The AI is not connected yet. Once it is, it looks at your website here and tells you what to improve.'));
            var connect = btn('Connect the AI', 'primary', function () { W.showView('settings'); });
            none.appendChild(connect);
            body.appendChild(none);

            return;
        }

        known.running.forEach(function (run) { body.appendChild(runStrip(run)); });
        body.appendChild(knownPanel());

        if (!known.browser.ready) {
            var gap = el('p', 'im-note', 'No pictures or measurements can be taken yet: the browser that comes with Webgentic is not set up on this server. ');

            if (known.browser.command) {
                gap.appendChild(el('span', null, 'Run there: '));
                gap.appendChild(el('code', null, known.browser.command));
            }

            body.appendChild(gap);
        }

        if (known.next.length) {
            body.appendChild(el('h3', 'im-group', 'Worth doing next'));
            var next = el('div', 'im-list');
            known.next.forEach(function (one) {
                var row = rowButton(one.title, one.why, function () { openReport(one.run_id, one.key); });
                sayLevel(row, one.severity);
                next.appendChild(row);
            });
            body.appendChild(next);
        }

        var head = el('div', 'im-group-row');
        head.appendChild(el('h3', 'im-group', 'Checks'));
        var here = W.pageAddress();

        if (here !== '') {
            var seg = el('div', 'im-seg');
            seg.setAttribute('role', 'group');
            seg.setAttribute('aria-label', 'What to look at');
            [['site', 'Whole site'], ['page', 'This page']].forEach(function (pair) {
                var one = el('button', null, pair[1]);
                one.type = 'button';
                one.setAttribute('aria-pressed', aim === pair[0] ? 'true' : 'false');
                one.addEventListener('click', function () {
                    aim = pair[0];
                    drawHome();
                });
                seg.appendChild(one);
            });
            head.appendChild(seg);
        } else {
            aim = 'site';
        }

        body.appendChild(head);
        var list = el('div', 'im-checks');
        known.skills.forEach(function (skill) {
            if (skill.id !== 'discovery' && (skill.scope === 'both' || skill.scope === aim)) {
                list.appendChild(checkRow(skill, aim === 'page' ? here : ''));
            }
        });
        body.appendChild(list);
    }

    function checkRow(skill, page) {
        var row = el('div', 'im-check');
        var words = el('div', 'im-row-words');
        words.appendChild(el('span', 'im-row-title', skill.title));
        var last = lastOf(skill, page);
        words.appendChild(el('span', 'im-row-sub', last ? last.headline : skill.about));

        if (last) {
            var foot = el('span', 'im-check-foot');
            foot.appendChild(el('span', 'im-state ' + last.verdict, last.open ? plural(last.open, 'thing to do', 'things to do') : 'Nothing left to do'));
            foot.appendChild(el('span', null, W.when(last.at) + (skill.monthly ? ', every month' : '')));
            words.appendChild(foot);
        } else if (skill.failed) {
            words.appendChild(el('span', 'im-check-foot im-wrong', skill.failed.error));
        }

        row.appendChild(words);
        var buttons = el('div', 'im-check-buttons');

        if (last) {
            buttons.appendChild(named(btn('Open', '', function () { openReport(last.id); }), 'Open the ' + skill.title + ' report'));
        }

        var busy = known.running.some(function (run) { return run.skill === skill.id && run.page === page; });
        var go = btn(busy ? 'At work' : last ? 'Run again' : 'Start', last ? 'quiet' : '', function () { start(skill.id, page, go); });
        go.disabled = busy;
        buttons.appendChild(named(go, (last ? 'Run again: ' : 'Start: ') + skill.title));
        row.appendChild(buttons);

        return row;
    }

    function named(button, words) {
        button.setAttribute('aria-label', words);

        return button;
    }

    // What every chat starts from.
    function knownPanel() {
        var panel = el('section', 'im-known');
        var profile = known.profile;
        panel.appendChild(el('h3', null, profile.at ? 'What Webgentic knows about ' + (profile.name || 'your business') : 'Let Webgentic get to know your business'));
        var busy = known.running.filter(function (run) { return run.skill === 'discovery'; })[0];

        if (profile.at) {
            panel.appendChild(el('p', 'im-known-what', profile.what));
            panel.appendChild(el('p', 'im-known-when', 'Every chat starts from this. Read from your website ' + W.when(profile.at).toLowerCase()
                + (profile.changed ? ', with ' + plural(profile.changed, 'change', 'changes') + ' published since.' : '.')));
        } else {
            panel.appendChild(el('p', 'im-known-what', busy ? 'It is reading your website now: what you do, who for, how you speak and what the website should achieve.'
                : 'It reads your website and writes down what you do, who for, how you speak and what the website should achieve. Every chat then starts from that.'));
        }

        var row = el('div', 'card-actions');

        if (profile.at) {
            row.appendChild(btn('Read it', '', function () { openReport(profile.run_id); }));
        }

        if (busy) {
            row.appendChild(btn('See how far it is', profile.at ? 'quiet' : '', function () { openReport(busy.id); }));
        } else {
            var go = btn(profile.at ? 'Refresh' : 'Start', profile.at ? 'quiet' : 'primary', function () { start('discovery', '', go); });
            row.appendChild(go);
        }

        panel.appendChild(row);

        return panel;
    }

    /* ------------------------------------------------------------- one run -- */

    function openReport(id, key) {
        openRun = id;
        openKey = key || '';
        W.showView('improve');
        own.hidden = true;
        body.textContent = '';
        body.appendChild(el('p', 'im-quiet', 'Opening'));
        read(id);
    }

    function read(id) {
        window.clearTimeout(timer);
        W.api('/api/improve/' + id).then(function (data) {
            if (openRun === id) {
                show(data);
            }
        }, function (error) {
            if (openRun === id) {
                tellWrong(body, error);
            }
        });
    }

    function show(data) {
        var run = data.run;
        var first = openRun !== run.id || !body.querySelector('[data-run="' + run.id + '"]');
        openRun = run.id;

        if (W.viewNow() !== 'improve') {
            W.showView('improve');
        }

        own.hidden = true;
        W.nameImprove(run.title);

        if (run.state === 'waiting' || run.state === 'running') {
            drawRun(run, first);
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                if (openRun === run.id && !view.hidden) {
                    read(run.id);
                }
            }, 1500);

            return;
        }

        if (run.state === 'done') {
            drawReport(data);
        } else {
            drawStopped(run);
        }

        load().catch(function () { /* the list is read again when it is opened */ });
    }

    function clock(seconds) {
        seconds = Math.max(0, Math.round(seconds));

        return seconds < 60 ? seconds + ' s' : Math.floor(seconds / 60) + ' min ' + (seconds % 60 ? (seconds % 60) + ' s' : '');
    }

    var STEPS = [['look', 'Pictures'], ['facts', 'Tests'], ['think', 'Thinking'], ['write', 'Writing']];

    // The pages as they are photographed, and one line that says what is happening now.
    function drawRun(run, first) {
        if (first) {
            setWide(false);
            body.textContent = '';
            body.className = 'im-body im-run';
            var box = el('div');
            box.setAttribute('data-run', String(run.id));
            var title = el('h3', 'im-run-title', run.page ? 'Looking at ' + pageNamed(run.page) : 'Looking at your website');
            title.tabIndex = -1;
            box.appendChild(title);
            box.appendChild(el('p', 'im-run-line')).setAttribute('aria-live', 'polite');
            var steps = el('ol', 'im-steps');
            STEPS.forEach(function (step) { steps.appendChild(el('li', null, step[1])).setAttribute('data-step', step[0]); });
            box.appendChild(steps);
            box.appendChild(el('div', 'im-sheet'));
            box.appendChild(el('p', 'im-quiet im-time'));
            var stop = btn('Stop', 'quiet', function () {
                stop.disabled = true;
                post('/api/improve/' + run.id + '/stop').then(function () { read(run.id); }, function () { stop.disabled = false; });
            });
            box.appendChild(stop);
            body.appendChild(box);
            title.focus({ preventScroll: true });
        }

        W.setText(body.querySelector('.im-run-line'), run.state === 'waiting' ? 'Waiting for the check before it' : run.line || 'Starting');
        var at = STEPS.map(function (step) { return step[0]; }).indexOf(run.step);
        Array.prototype.forEach.call(body.querySelectorAll('.im-steps li'), function (item, i) {
            item.className = i < at ? 'done' : i === at ? 'now' : '';

            if (i === at) {
                item.setAttribute('aria-current', 'step');
            } else {
                item.removeAttribute('aria-current');
            }
        });
        var sheet = body.querySelector('.im-sheet');
        run.pictures.slice(sheet.childNodes.length).forEach(function (picture) {
            var one = el('figure', 'im-shot ' + picture.view);
            one.appendChild(photo(run.id, picture.name, picture.page + (picture.view === 'phone' ? ' on a phone' : ' on a computer')));
            one.appendChild(el('figcaption', null, picture.view === 'phone' ? 'On a phone' : picture.page.charAt(0).toUpperCase() + picture.page.slice(1)));
            sheet.appendChild(one);
        });
        var gone = run.started_at ? run.now - run.started_at : 0;
        W.setText(body.querySelector('.im-time'), (gone ? clock(gone) + '. ' : '') + 'It usually takes about ' + Math.max(1, Math.round(run.expect / 60)) + ' min. You can close this or carry on working: the report waits for you here.');
    }

    function drawStopped(run) {
        body.textContent = '';
        body.className = 'im-body';
        var box = el('div', 'im-run');
        box.setAttribute('data-run', String(run.id));
        box.appendChild(el('h3', 'im-run-title', run.state === 'stopped' ? 'Stopped' : 'It did not finish'));
        box.appendChild(el('p', null, run.state === 'stopped' ? 'Nothing was changed.' : run.error));
        var again = btn('Start it again', 'primary', function () { start(run.skill, run.page, again); });
        box.appendChild(again);
        body.appendChild(box);
    }

    function photo(run, name, words) {
        var picture = document.createElement('img');
        picture.src = W.base + '/api/improve/' + run + '/picture?name=' + encodeURIComponent(name);
        picture.alt = words;
        picture.loading = 'lazy';
        picture.decoding = 'async';

        return picture;
    }

    // A picture that opens at its full size.
    function bigger(run, name, words, full) {
        var one = el('button', 'im-photo');
        one.type = 'button';
        one.setAttribute('aria-label', words + '. Show it larger');
        one.appendChild(photo(run, name, ''));
        one.addEventListener('click', function () { W.showPicture(W.base + '/api/improve/' + run + '/picture?name=' + encodeURIComponent(full || name), words); });

        return one;
    }

    /* ---------------------------------------------------------- the report -- */

    function setWide(on) {
        if (on === wide) {
            return;
        }

        wide = on;

        if (W.inDock) {
            W.toPage(on ? 'report-wide' : 'report-narrow');
        } else {
            document.getElementById('shell').classList.toggle('reading', on);
        }
    }

    // A part of the report: its name on the left, where there is room, and what it says on the right.
    function section(title, inside, className) {
        var part = el('section', 'im-part' + (className ? ' ' + className : ''));
        part.appendChild(el('h3', 'im-group', title));
        var box = el('div', 'im-part-inside');
        [].concat(inside).forEach(function (one) { box.appendChild(one); });
        part.appendChild(box);

        return part;
    }

    function isOpen(one) {
        return one.state === 'open' || one.state === 'asked' || one.state === 'draft';
    }

    var ticked = {};

    function drawReport(data) {
        var run = data.run;
        var report = data.report;
        var skill = skillOf(run.skill);
        var scrolled = body.querySelector('[data-run="' + run.id + '"].im-report') ? view.scrollTop : 0;
        ticked = {};
        setWide(true);
        body.textContent = '';
        body.className = 'im-body';
        var paper = el('article', 'im-report');
        paper.setAttribute('data-run', String(run.id));

        var head = el('header', 'im-head');
        var title = el('h2', 'im-headline', report.headline);
        title.tabIndex = -1;
        head.appendChild(title);
        head.appendChild(el('p', 'im-summary', report.summary));
        var open = report.findings.filter(isOpen);
        var rest = report.findings.filter(function (one) { return !isOpen(one); });
        var groups = ['high', 'medium', 'low'].map(function (level) {
            return { level: level, all: open.filter(function (one) { return one.severity === level; }) };
        }).filter(function (group) { return group.all.length; });

        if (open.length > 1) {
            head.appendChild(jumps(groups, paper));
        }

        head.appendChild(el('p', 'im-quiet im-told', run.title + ' report' + (run.page ? ' of ' + pageNamed(run.page) : '') + ', ' + W.fullWhen(run.ended_at) + '. ' + lookedAt(report)));
        paper.appendChild(head);
        var seen = strip(run, report);

        if (seen) {
            paper.appendChild(seen);
        }

        // Asked about one page, how it looks there is the answer. For the whole website it comes after what to do.
        var google = report.google_now && (run.skill === 'seo' || (report.google && report.google.title)) ? googlePart(run, report) : null;

        if (google && run.page) {
            paper.appendChild(google);
        }

        if (data.profile) {
            paper.appendChild(profilePart(data.profile));

            if (report.ideas.length) {
                paper.appendChild(ideasPart(report.ideas));
            }
        }

        if (report.measures && report.measures.length && run.skill === 'speed') {
            paper.appendChild(measuresPart(report.measures));
        }

        groups.forEach(function (group) {
            var part = section(SEVERITY[group.level], group.all.map(function (one) { return findingCard(run, report, one); }), 'im-findings ' + group.level);
            part.setAttribute('data-level', group.level);
            paper.appendChild(part);
        });

        if (google && !run.page) {
            paper.appendChild(google);
        }

        if (report.fixed.length) {
            var gone = el('ul', 'im-ticks');
            report.fixed.forEach(function (one) { gone.appendChild(tick(one.title)); });
            paper.appendChild(section('No longer found since ' + W.when(report.before_at).toLowerCase(), gone));
        }

        if (rest.length) {
            paper.appendChild(section('Dealt with', rest.map(function (one) { return findingCard(run, report, one); }), 'im-findings'));
        }

        if (report.good.length) {
            var ticks = el('ul', 'im-ticks');
            report.good.forEach(function (words) { ticks.appendChild(tick(words)); });
            paper.appendChild(section('Working well', ticks));
        }

        if (report.measures && report.measures.length && run.skill !== 'speed') {
            paper.appendChild(fold('Measured in a browser', measuresPart(report.measures, true)));
        }

        if (report.pages.length) {
            paper.appendChild(fold('The pages on a computer and on a phone', pagesPart(run, report)));
        }

        if (report.unknowns.length) {
            var not = el('ul', 'im-plain');
            report.unknowns.forEach(function (words) { not.appendChild(el('li', null, words)); });
            paper.appendChild(fold('What this check cannot tell', not));
        }

        paper.appendChild(foot(data, skill));
        body.appendChild(paper);
        body.appendChild(bar(run, report));
        view.scrollTop = scrolled;

        var wanted = openKey ? paper.querySelector('[data-finding="' + openKey + '"]') : null;
        openKey = '';

        if (wanted) {
            wanted.scrollIntoView({ block: 'center' });
            wanted.querySelector('.im-finding-title').focus({ preventScroll: true });
            wanted.classList.add('wanted');
        } else if (!scrolled) {
            title.focus({ preventScroll: true });
        }
    }

    // How much there is of each, and the way to it.
    function jumps(groups, paper) {
        var line = el('p', 'im-jumps');
        groups.forEach(function (group) {
            var one = el('button', 'im-jump ' + group.level);
            one.type = 'button';
            one.appendChild(el('b', null, String(group.all.length)));
            one.appendChild(document.createTextNode(' ' + (group.level === 'high' ? 'to do first' : SEVERITY[group.level].toLowerCase())));
            one.addEventListener('click', function () {
                var part = paper.querySelector('[data-level="' + group.level + '"]');
                part.scrollIntoView({ block: 'start' });
                part.querySelector('.im-finding-title').focus({ preventScroll: true });
            });
            line.appendChild(one);
        });

        return line;
    }

    // The website's own pages, as they were seen.
    function strip(run, report) {
        var shown = report.pages.filter(function (page) { return page.ok && page.picture && (run.page || page.view !== 'phone'); }).slice(0, 6);

        if (!shown.length) {
            return null;
        }

        var row = el('div', 'im-strip' + (run.page ? ' one' : ''));
        shown.forEach(function (page) {
            var phone = page.view === 'phone';
            var one = el('figure', 'im-seen' + (phone ? ' phone' : ''));
            var words = run.page ? (phone ? 'On a phone' : 'On a computer') : pageWords(page.path);
            one.appendChild(bigger(run.id, page.picture, pageWords(page.path) + (phone ? ' on a phone' : ' on a computer'), page.full));
            one.appendChild(el('figcaption', null, words));
            row.appendChild(one);
        });

        return row;
    }

    function lookedAt(report) {
        var paths = {};
        report.pages.forEach(function (page) { paths[page.path] = true; });
        var n = Object.keys(paths).length;
        var words = n ? 'Looked at ' + plural(n, 'page', 'pages') + ' on a computer and a phone.' : 'No pictures could be taken this time.';

        if (report.checks && report.checks.score !== null) {
            words += ' The basics of search: ' + report.checks.score + ' out of 100.';
        }

        return words;
    }

    function tick(words) {
        var item = el('li');
        item.appendChild(W.icon('check'));
        item.appendChild(el('span', null, words));

        return item;
    }

    function fold(title, inside) {
        var one = el('details', 'im-fold');
        one.appendChild(el('summary', null, title));
        one.appendChild(inside);

        return one;
    }

    function findingCard(run, report, one) {
        var settled = !isOpen(one);
        var card = el('div', 'im-finding' + (settled ? ' settled' : ''));
        card.setAttribute('data-finding', one.key);
        var title = el('h4', 'im-finding-title', one.title);
        title.tabIndex = -1;
        card.appendChild(title);
        var about = el('p', 'im-about');

        if (settled) {
            about.appendChild(el('span', 'im-settled', STATE[one.state] || one.state));
        } else if (one.since === 'new') {
            about.appendChild(el('span', 'im-since', 'New'));
        }

        if (one.page || one.area) {
            var where = el('span', null, one.page ? pageWords(one.page) : one.area.charAt(0).toUpperCase() + one.area.slice(1));
            where.title = one.page || '';
            about.appendChild(where);
        }

        about.appendChild(el('span', null, one.who === 'you' ? 'For you to do' : EFFORT[one.effort]));
        card.appendChild(about);

        if (settled) {
            var back = el('div', 'card-actions');

            if (one.change_id) {
                back.appendChild(btn('See the change', 'quiet', function () { W.openChange(one.change_id); }));
            }

            if (one.state === 'later' || one.state === 'done') {
                back.appendChild(btn('Put it back', 'quiet', function () { mark(run, [one.key], 'open').then(function () { read(run.id); }); }));
            }

            card.appendChild(back);

            return card;
        }

        card.appendChild(el('p', 'im-why', one.why));

        if (one.facts.length) {
            var facts = el('dl', 'im-facts');
            one.facts.forEach(function (fact) {
                var pair = el('div');
                pair.appendChild(el('dt', null, fact.label.charAt(0).toUpperCase() + fact.label.slice(1)));
                pair.appendChild(el('dd', 'im-found', fact.value));

                if (fact.target) {
                    pair.appendChild(el('dd', 'im-good', 'Good: ' + fact.target.replace(/^good(?: is)?:?\s+/i, '').replace(/\s+is good$/i, '')));
                }

                facts.appendChild(pair);
            });
            card.appendChild(facts);
        }

        var inside = el('div', 'im-more');

        if (one.picture) {
            var shot = report.pages.filter(function (page) { return page.picture === one.picture || page.full === one.picture; })[0];
            inside.appendChild(bigger(run.id, one.picture, 'The page it was seen on', shot ? shot.full : ''));
        }

        var more = el('div', 'im-more-words');
        more.appendChild(el('h5', null, one.who === 'you' ? 'What to do' : 'What the AI would change'));
        more.appendChild(el('p', null, one.fix));

        if (one.steps.length) {
            var steps = el('ol');
            one.steps.forEach(function (step) { steps.appendChild(el('li', null, step)); });
            more.appendChild(steps);
        }

        if (one.evidence) {
            more.appendChild(el('h5', null, 'Where it was seen'));
            more.appendChild(el('p', 'im-evidence', one.evidence));
        }

        more.appendChild(el('p', 'im-quiet', { measured: 'Measured in a browser.', seen: 'Seen on the page or in the files.', judged: 'This one is the AI’s judgement.' }[one.sure]));
        inside.appendChild(more);
        var evidence = fold(one.who === 'you' ? 'How to do it' : 'See the evidence and the fix', inside);
        card.appendChild(evidence);

        var row = el('div', 'card-actions');

        if (one.state === 'draft') {
            row.appendChild(btn('See the draft', 'primary', function () { W.openChange(one.change_id); }));
        } else if (one.state === 'asked') {
            row.appendChild(el('span', 'im-quiet', 'The AI is working on this. Its chat is in History.'));
        } else if (one.who === 'ai') {
            row.appendChild(named(btn('Fix this', one.severity === 'high' ? 'primary' : '', function () { fix(run, [one]); }), 'Fix this: ' + one.title));
        } else {
            row.appendChild(named(btn('Mark as done', '', function () { mark(run, [one.key], 'done').then(function () { read(run.id); }); }), 'Mark as done: ' + one.title));
        }

        row.appendChild(named(btn('Not now', 'quiet', function () { mark(run, [one.key], 'later').then(function () { read(run.id); }); }), 'Not now: ' + one.title));

        if (one.state === 'open' && one.who === 'ai') {
            row.appendChild(chooser(one));
        }

        card.appendChild(row);

        return card;
    }

    // Several findings can go in one request.
    function chooser(one) {
        var label = el('label', 'im-choose');
        var box = el('input', 'im-tick');
        box.type = 'checkbox';
        box.setAttribute('aria-label', 'Choose: ' + one.title);
        box.addEventListener('change', function () {
            ticked[one.key] = box.checked;
            drawBar();
        });
        label.appendChild(box);
        label.appendChild(el('span', null, 'Choose'));

        return label;
    }

    function mark(run, keys, state, conversation) {
        return post('/api/improve/' + run.id + '/mark', { findings: keys, state: state, conversation_id: conversation || 0 });
    }

    // Asked for in a chat of its own, so it is known which draft came of it.
    function fix(run, findings) {
        var words = findings.length === 1 ? findings[0].request
            : 'Please do these ' + findings.length + ' things:\n' + findings.map(function (one, i) { return (i + 1) + '. ' + one.request; }).join('\n');

        var order = {
            run: run.id, keys: findings.map(function (one) { return one.key; }), words: words,
            title: findings.length === 1 ? findings[0].title : run.title + ': ' + plural(findings.length, 'fix', 'fixes')
        };
        // On the page it is about, so that the draft is seen where it shows.
        var there = findings[0].page || '';

        setWide(false);
        W.showView(null);

        if (there !== '' && W.pageAddress() !== '' && there !== W.pageAddress() && findings.every(function (one) { return one.page === there; })) {
            W.remember('improve-ask', JSON.stringify({ at: Date.now(), order: order }));
            W.note('Opening ' + pageNamed(there) + ' first.');
            W.toPage('open-page', { path: there });
            // A page that will not open keeps nobody from asking.
            window.setTimeout(askWaiting, 9000);

            return;
        }

        send(order);
    }

    function send(order) {
        W.ask(order.words, order.title).then(function (id) {
            return mark({ id: order.run }, order.keys, 'asked', id);
        }).then(load).catch(function (error) { W.note(error.message, true); });
    }

    // The request that was waiting for its page. The page's own reload brings a new copy of this script: it takes it.
    function askWaiting() {
        var kept = null;

        try {
            kept = JSON.parse(W.recall('improve-ask') || 'null');
        } catch (e) { /* not ours */ }

        W.remember('improve-ask', null);

        if (kept && Date.now() - kept.at < 60000) {
            send(kept.order);
        }
    }

    var drawBar = function () {};

    // Several at once: the bar comes when something is ticked, and says what it will send.
    function bar(run, report) {
        var strip = el('div', 'im-bar');
        strip.hidden = true;
        drawBar = function () {
            var chosen = report.findings.filter(function (one) { return ticked[one.key]; });
            var long = chosen.reduce(function (sum, one) { return sum + one.request.length + 5; }, 40) > 3900;
            strip.textContent = '';
            strip.hidden = chosen.length === 0;

            if (!chosen.length) {
                return;
            }

            strip.appendChild(el('span', null, long ? 'That is more than one request holds. Take one off.' : 'One plan, and you review each part.'));
            var go = btn(chosen.length === 1 ? 'Fix this one' : 'Fix these ' + chosen.length, 'primary', function () { fix(run, chosen); });
            go.disabled = long;
            strip.appendChild(go);
        };

        return strip;
    }

    // As a search result: the words the page has now, and the ones suggested.
    function googlePart(run, report) {
        var now = report.google_now || { url: '', title: '', description: '' };
        var inside = [];
        var row = el('div', 'im-google-row');
        var card = function (label, title, description, className) {
            var box = el('div', 'im-result ' + className);
            box.appendChild(el('p', 'im-result-label', label));
            var paper = el('div', 'im-result-card');
            var where = String(now.url || '').replace(/^https?:\/\//, '').replace(/\/$/, '').split('/');
            var site = el('p', 'im-result-site');
            site.appendChild(el('span', 'im-result-dot', (where[0] || 'W').replace(/^www\./, '').charAt(0).toUpperCase()));
            site.appendChild(el('span', null, where.map(decode).join(' › ')));
            paper.appendChild(site);
            paper.appendChild(el('p', 'im-result-title' + (title ? '' : ' none'), title ? cut(title, 60) : 'No title'));
            paper.appendChild(el('p', 'im-result-text' + (description ? '' : ' none'), description ? cut(description, 155) : 'No description: Google picks words from the page itself.'));
            box.appendChild(paper);

            return box;
        };
        row.appendChild(card('Now', now.title, now.description, 'now'));

        if (report.google && report.google.title && (report.google.title !== now.title || report.google.description !== now.description)) {
            row.appendChild(card('Suggested', report.google.title, report.google.description, 'better'));
            inside.push(row);
            var use = btn('Use the suggested words', '', function () {
                fix(run, [{ key: 'google-words', title: 'Search title and description', request: 'For the ' + (run.page && run.page !== '/' ? 'page ' + run.page : 'home page') + ', set the search title to "' + report.google.title + '" and the search description to "' + report.google.description + '". Change nothing else.' }]);
            });
            var actions = el('div', 'card-actions');
            actions.appendChild(use);
            inside.push(actions);
        } else {
            inside.push(row);
        }

        inside.push(el('p', 'im-quiet', 'Google may show other words than these when it thinks they fit a search better.'));

        return section((run.page ? 'This page' : 'Your home page') + ' on Google', inside);
    }

    function cut(text, max) {
        return text.length > max ? text.slice(0, max).replace(/\s+\S*$/, '') + ' ...' : text;
    }

    var WORDS = { fair: 'Could be better', poor: 'Too much' };

    function measuresPart(measures, bare) {
        var part = el('div');
        var phones = measures.filter(function (one) { return one.view === 'phone'; });
        var draw = function (one) {
            var box = el('div', 'im-load');
            var head = el('p', 'im-load-head');
            head.appendChild(el('b', null, pageWords(one.page)));
            head.appendChild(el('span', null, (one.view === 'phone' ? 'On a phone with a slow connection' : 'On a computer') + (one.weight ? ', ' + one.weight : '')));
            box.appendChild(head);
            var list = el('ul');
            one.rows.forEach(function (row) {
                var item = el('li', row.state);
                item.appendChild(el('span', 'im-load-name', row.name));
                item.appendChild(el('b', null, row.value));
                item.appendChild(el('span', 'im-load-state', row.state === 'good' ? 'Good' : WORDS[row.state] + ', aim for ' + row.target + ' or less'));
                list.appendChild(item);
            });
            box.appendChild(list);

            return box;
        };
        var first = (phones.length ? phones : measures).slice(0, bare ? 20 : 1);
        first.forEach(function (one) { part.appendChild(draw(one)); });
        var others = measures.filter(function (one) { return first.indexOf(one) === -1; });

        if (others.length && !bare) {
            var more = el('div');
            others.forEach(function (one) { more.appendChild(draw(one)); });
            part.appendChild(fold('The other pages, and on a computer', more));
        }

        return bare ? part : section('Measured in a browser', part);
    }

    function pagesPart(run, report) {
        var sheet = el('div', 'im-sheet');
        report.pages.forEach(function (page) {
            var one = el('figure', 'im-shot ' + page.view);

            if (page.picture) {
                one.appendChild(bigger(run.id, page.picture, pageWords(page.path) + (page.view === 'phone' ? ' on a phone' : ' on a computer'), page.full));
            }

            one.appendChild(el('figcaption', null, !page.ok ? 'Did not open: ' + page.path : page.view === 'phone' ? 'On a phone' : pageWords(page.path)));
            sheet.appendChild(one);
        });

        return sheet;
    }

    // What every chat is told, part by part, and the owner's way to put a part right.
    function profilePart(profile) {
        var part = el('div');
        part.appendChild(el('p', 'im-quiet', 'Every new chat reads this first. Is something wrong? Put it in your own words, and yours is used from then on.'));
        var list = el('dl');
        profile.fields.forEach(function (field) { list.appendChild(profileField(field)); });
        part.appendChild(list);

        if (profile.changed.length) {
            var since = el('ul', 'im-plain');
            profile.changed.forEach(function (words) { since.appendChild(el('li', null, words)); });
            part.appendChild(fold('Published since, and told to every chat too (' + profile.changed.length + ')', since));
        }

        if (W.isOwner()) {
            var label = el('label', 'im-auto');
            var box = el('input');
            box.type = 'checkbox';
            box.checked = profile.auto;
            box.addEventListener('change', function () { post('/api/improve/profile', { auto: box.checked }).catch(function () { box.checked = !box.checked; }); });
            label.appendChild(box);
            label.appendChild(el('span', null, 'Read the website again by itself after a good many changes'));
            part.appendChild(label);
        }

        return section('What Webgentic knows', part, 'im-profile');
    }

    function profileField(field) {
        var box = el('div', 'im-field');
        var name = el('dt', null, field.label);

        if (field.own) {
            name.appendChild(el('span', 'im-since', 'Your words'));
        }

        box.appendChild(name);
        var text = el('dd');
        var lines = field.text.split('\n').filter(Boolean);

        if (lines.length > 1 && lines.every(function (line) { return /^- /.test(line); })) {
            var list = el('ul', 'im-plain');
            lines.forEach(function (line) { list.appendChild(el('li', null, line.slice(2))); });
            text.appendChild(list);
        } else {
            lines.forEach(function (line) { text.appendChild(el('p', null, line)); });
        }

        box.appendChild(text);

        if (!W.isOwner() || field.id === 'ask') {
            return box;
        }

        var change = named(btn('Change', 'quiet', function () {
            var form = el('form', 'im-edit');
            var area = el('textarea', 'text-input');
            area.value = field.text;
            area.rows = Math.min(10, Math.max(3, lines.length + 1));
            area.maxLength = 1500;
            area.setAttribute('aria-label', field.label);
            var said = el('p', 'im-wrong');
            var row = el('div', 'card-actions');
            var save = btn('Save', 'primary');
            save.type = 'submit';
            row.appendChild(save);

            if (field.own) {
                row.appendChild(btn('Use what was read', 'quiet', function () { send(''); }));
            }

            row.appendChild(btn('Cancel', 'quiet', function () { form.replaceWith(text); change.hidden = false; change.focus(); }));

            function send(words) {
                save.disabled = true;
                post('/api/improve/profile', { field: field.id, text: words }).then(function (profile) {
                    var now = profile.fields.filter(function (one) { return one.id === field.id; })[0];

                    if (now) {
                        box.replaceWith(profileField(now));
                    } else {
                        box.remove();
                    }
                }, function (error) {
                    save.disabled = false;
                    W.setText(said, error.message);
                });
            }

            form.addEventListener('submit', function (event) {
                event.preventDefault();
                send(area.value.trim());
            });
            form.appendChild(area);
            form.appendChild(said);
            form.appendChild(row);
            text.replaceWith(form);
            change.hidden = true;
            area.focus();
        }), 'Change: ' + field.label);
        box.appendChild(el('dd', 'im-field-do')).appendChild(change);

        return box;
    }

    function ideasPart(ideas) {
        var list = el('div', 'im-list');
        ideas.forEach(function (idea) {
            list.appendChild(rowButton(idea.title, idea.request, function () {
                setWide(false);
                W.prefill(idea.request);
            }));
        });
        return section('Ideas to start with', list);
    }

    function foot(data, skill) {
        var run = data.run;
        var part = el('footer', 'im-foot');
        var row = el('div', 'card-actions');
        var again = btn('Run it again', '', function () { start(run.skill, run.page, again); }, 'refresh');
        row.appendChild(again);
        row.appendChild(btn('Print or save as PDF', 'quiet', function () {
            var shut = Array.prototype.filter.call(body.querySelectorAll('details'), function (one) { return !one.open; });
            shut.forEach(function (one) { one.open = true; });
            window.addEventListener('afterprint', function () {
                shut.forEach(function (one) { one.open = false; });
            }, { once: true });
            window.print();
        }));
        part.appendChild(row);

        if (skill && skill.scope !== 'page' && run.scope === 'site' && run.skill !== 'discovery' && W.isOwner()) {
            var label = el('label', 'im-auto');
            var box = el('input');
            var wrong = el('p', 'im-wrong');
            wrong.setAttribute('role', 'alert');
            box.type = 'checkbox';
            box.checked = skill.monthly > 0;
            box.addEventListener('change', function () {
                var on = box.checked;
                box.disabled = true;
                W.setText(wrong, '');
                post('/api/improve/monthly', { skill: run.skill, on: on }).then(function (data) {
                    box.disabled = false;
                    skill.monthly = data.next;
                }, function (error) {
                    box.disabled = false;
                    box.checked = !on;
                    W.setText(wrong, 'Not saved. ' + error.message);
                });
            });
            label.appendChild(box);
            label.appendChild(el('span', null, 'Do this every month, and hold it against this one'));
            part.appendChild(label);
            part.appendChild(wrong);
        }

        if (data.past && data.past.length) {
            var past = el('p', 'im-quiet im-past');
            past.appendChild(el('span', null, 'Earlier reports: '));
            data.past.forEach(function (one) {
                var link = btn(W.when(one.at), 'quiet', function () { openReport(one.id); });
                past.appendChild(link);
            });
            part.appendChild(past);
        }

        return part;
    }

    /* ------------------------------------------------------- coming and going -- */

    W.register({
        onExamples: function () { drawStart(); },
        onPage: function () {
            drawStart();

            if (W.aiReady()) {
                askWaiting();
            }
        },
        onAi: function () {
            if (known && known.ai !== W.aiReady()) {
                load().catch(function () {});
            }

            if (W.pageAddress() !== '' && W.aiReady()) {
                askWaiting();
            }
        },
        // It was given more room, or less.
        onWindow: function () {
            if (checksRoom !== document.documentElement.classList.contains('roomy')) {
                drawStart();
            }
        },
        onBack: function (name) {
            if (name !== 'improve' || !openRun) {
                return false;
            }

            openRun = 0;
            drawHome();
            load().catch(function () {});
            view.scrollTop = 0;

            return true;
        }
    });

    // Each time the view comes on the screen, whoever opened it, and when it goes.
    new MutationObserver(function () {
        if (view.hidden) {
            setWide(false);
            openRun = 0;
            W.nameImprove('');
            follow();

            return;
        }

        if (!openRun) {
            drawHome();
            load().catch(function (error) { tellWrong(body, error); });
        }
    }).observe(view, { attributes: true, attributeFilter: ['hidden'] });

    // The page behind the wide drawer was wanted: the report stays, in the usual width.
    W.onPage('report-closed', function () { wide = false; });

    load().catch(function () { /* signed out, or the service is away: the message box still works */ });
}());
