/*
 * Webgentic Local: the parts of Settings that are drawn here. House words, the map the AI reads,
 * the site watch, the monthly report and notifications.
 *
 * Plain ES5, no build step. Every word that came from the server or the page goes in with
 * textContent (through el), never as markup. Nothing here reaches the AI.
 */
(function () {
    'use strict';

    var W = window.WebgenticLocal;

    if (!W || !document.getElementById('settings-view')) {
        return;
    }

    var el = W.el;
    var btn = W.button;

    // ------------------------------------------------------------- helpers --

    // Words from the server, made safe to quote: one line, straight single quotes inside, capped.
    function clean(value, max) {
        var text = String(value === undefined || value === null ? '' : value).replace(/\s+/g, ' ').replace(/"/g, "'").trim();
        max = max || 120;

        return text.length > max ? text.slice(0, max - 1) : text;
    }

    function plural(count, one, many) {
        return count + ' ' + (count === 1 ? one : many);
    }

    function note(text, className) {
        return el('p', 'field-note site-note' + (className ? ' ' + className : ''), text);
    }

    function clear(node) {
        node.textContent = '';

        return node;
    }

    function failed(box, error) {
        clear(box);
        box.appendChild(note(error && error.message ? error.message : 'That did not work. Try again.', 'site-problem'));
    }

    // A part of one fold of Settings, under a name of the class Find anything reads. `find` is the
    // other words it is known by. The fold is what opens and closes it.
    function section(id, title, find) {
        var place = document.getElementById('settings-' + id);
        var root = el('section', 'settings-part');
        var name = el('h4', 'field-label', title);
        var body = el('div', 'site-section-body');

        root.id = 'site-' + id;
        name.id = 'site-' + id + '-title';
        body.id = 'site-' + id + '-body';

        if (find) {
            name.setAttribute('data-find', find);
        }

        root.appendChild(name);
        root.appendChild(body);

        if (place) {
            place.appendChild(root);
        }

        return { root: root, body: body };
    }

    // Settings shows these two to the owner only.
    var ownerParts = [];

    function ownerSection(id, title, find) {
        var part = section(id, title, find);
        ownerParts.push(part);

        return part;
    }

    function applyOwner() {
        ownerParts.forEach(function (part) { part.root.hidden = !W.isOwner(); });
    }

    // ----------------------------------------------------------- site watch --

    var watchBox;
    var watchSwitch;
    var watchCheck;
    var watchPages;

    function buildWatch() {
        var s = ownerSection('watch', 'Site watch', 'watch my site pages stops loading down');
        var row = el('label', 'switch-row');
        var text = el('span', 'switch-text');

        watchSwitch = el('input', 'toggle');
        watchSwitch.type = 'checkbox';
        watchSwitch.id = 'site-watch-switch';
        row.setAttribute('for', 'site-watch-switch');
        text.appendChild(el('span', null, 'Watch my site'));
        text.appendChild(el('span', 'switch-sub', 'Opens your pages every few minutes and tells you when one stops loading.'));
        row.appendChild(text);
        row.appendChild(watchSwitch);

        watchSwitch.addEventListener('change', function () {
            var on = watchSwitch.checked;
            watchSwitch.disabled = true;

            W.api('/api/settings', { method: 'POST', body: { watch: on } }).then(function () {
                return W.reloadSettings();
            }).then(renderWatch).catch(function (error) {
                watchSwitch.checked = !on;
                failed(watchBox, error);
            }).then(function () { watchSwitch.disabled = false; });
        });

        watchBox = el('div', 'site-result');
        watchBox.setAttribute('aria-live', 'polite');
        watchPages = note('');
        watchCheck = btn('Check now', '', function () {
            watchCheck.disabled = true;
            clear(watchBox).appendChild(el('p', 'site-working', 'Checking your pages.'));

            W.api('/api/site/watch', { method: 'POST', body: {} }).then(function () {
                return W.reloadSettings();
            }).then(function () {
                renderWatch();
            }).catch(function (error) {
                failed(watchBox, error);
            }).then(function () { watchCheck.disabled = !(W.settings() || {}).watch; });
        }, 'refresh');

        s.body.appendChild(row);
        s.body.appendChild(watchBox);
        s.body.appendChild(watchPages);
        s.body.appendChild(watchCheck);
    }

    function renderWatch() {
        var settings = W.settings();

        if (!settings || !watchBox) {
            return;
        }

        var on = !!settings.watch;
        var state = settings.watch_state;
        var paths = settings.check_paths || [];
        var box = clear(watchBox);

        watchSwitch.checked = on;
        watchCheck.disabled = !on;
        W.setText(watchPages, 'Pages it checks: the home page' + (paths.length ? ', ' + paths.join(', ') : '') + '.');

        if (!on) {
            box.appendChild(note('The watch is off.'));

            return;
        }

        if (!state || !state.checked_at) {
            box.appendChild(note('Not checked yet. It runs by itself, or press Check now.'));

            return;
        }

        var failing = state.failing || [];

        if (!failing.length) {
            box.appendChild(el('p', 'site-summary site-ok', 'Your site is up.'));
            box.appendChild(note('Last checked ' + W.when(state.checked_at) + '.'));

            return;
        }

        failing.forEach(function (f) {
            box.appendChild(el('p', 'site-summary site-bad',
                (f.path === '' || f.path === '/' ? 'The home page' : f.path) + ' is failing since ' + W.when(f.since) + ': ' + f.problem + '.'));
        });

        if (state.suspect && state.suspect.id) {
            var line = el('div', 'site-row');
            line.appendChild(el('span', 'site-note-inline', 'Change #' + state.suspect.id + ' (' + clean(state.suspect.title, 80) + ') was published just before.'));
            line.appendChild(btn('Open', '', function () { W.openChange(state.suspect.id); }));
            box.appendChild(line);
        }

        box.appendChild(note('Last checked ' + W.when(state.checked_at) + '.'));
    }

    // -------------------------------------------------------- house words --

    var houseText;
    var houseCount;
    var houseSave;
    var houseSaved;
    var houseHow;

    var houseFilled = '';

    function buildHouse() {
        var s = section('house', 'House words');
        var label = el('label', 'site-label', 'Words to avoid, and what to say instead');

        houseText = el('textarea', 'text-input site-textarea');
        houseText.id = 'site-house-words';
        houseText.rows = 4;
        houseText.placeholder = 'click here -> select\nutilise -> use\nsynergy';
        houseText.setAttribute('spellcheck', 'false');
        label.setAttribute('for', 'site-house-words');
        houseCount = note('');
        houseSaved = note('');
        houseSaved.setAttribute('aria-live', 'polite');
        houseSave = btn('Save house words', 'primary', saveHouse);

        s.body.appendChild(note('Words your brand never uses, and what to say instead. The AI is told them for everything it writes, and the page checks look for them.'));
        s.body.appendChild(label);
        s.body.appendChild(houseText);
        houseHow = note('One per line. Write the word, then ->, then what to say instead. Leave out the second part to ban a word.');
        s.body.appendChild(houseHow);
        s.body.appendChild(houseCount);
        s.body.appendChild(houseSave);
        s.body.appendChild(houseSaved);
    }

    function renderHouse() {
        var settings = W.settings();

        if (!settings || !houseText) {
            return;
        }

        var owner = W.isOwner();
        var max = Number(settings.house_words_max) || 0;

        // Words typed and not saved yet stay: the settings beside them save by themselves, and
        // each of those saves reads the settings again.
        if (document.activeElement !== houseText && houseText.value === houseFilled) {
            houseText.value = settings.house_words || '';
            houseFilled = houseText.value;
        }

        if (max) {
            houseText.maxLength = max;
        }

        houseText.readOnly = !owner;
        houseSave.hidden = !owner;
        houseHow.hidden = !owner;
        var rules = (settings.house_rules || []).length;
        W.setText(houseCount, rules === 0 ? 'No rules saved yet.' : plural(rules, 'rule', 'rules') + ' understood.');

        if (!owner) {
            houseSaved.hidden = true;
        }
    }

    function saveHouse() {
        houseSave.disabled = true;
        W.setText(houseSaved, 'Saving.');

        W.api('/api/settings', { method: 'POST', body: { house_words: houseText.value } }).then(function () {
            return W.reloadSettings();
        }).then(function () {
            houseText.value = (W.settings() || {}).house_words || houseText.value;
            houseFilled = houseText.value;
            renderHouse();
            W.setText(houseSaved, 'Saved.');
        }).catch(function (error) {
            W.setText(houseSaved, error.message || 'That did not save. Try again.');
        }).then(function () { houseSave.disabled = false; });
    }

    // -------------------------------------------------------- the second look --

    var proofSwitch;

    function buildProof() {
        var s = ownerSection('proof', 'A second look at every change', 'check evidence screenshot before after review security');
        var row = el('label', 'switch-row');
        var text = el('span', 'switch-text');
        var said = el('p', 'field-note');

        proofSwitch = el('input', 'toggle');
        proofSwitch.type = 'checkbox';
        proofSwitch.id = 'site-proof-switch';
        row.setAttribute('for', 'site-proof-switch');
        text.appendChild(el('span', null, 'Have a second AI check the work'));
        text.appendChild(el('span', 'switch-sub', 'It photographs the page before and after, reads the code for security, and says so on the draft and once it is live. It uses a little more of your AI plan.'));
        row.appendChild(text);
        row.appendChild(proofSwitch);
        proofSwitch.addEventListener('change', function () {
            var on = proofSwitch.checked;
            proofSwitch.disabled = true;
            W.setText(said, '');
            W.api('/api/settings', { method: 'POST', body: { proof: on } }).then(W.reloadSettings).catch(function (error) {
                proofSwitch.checked = !on;
                W.setText(said, error.message || 'That did not save. Try again.');
            }).then(function () { proofSwitch.disabled = false; });
        });
        s.body.appendChild(row);
        s.body.appendChild(said);
    }

    // -------------------------------------------------------- the site map --

    var mapSwitch;
    var mapBox;
    var mapShow;
    var mapBuild;

    function buildMap() {
        var s = ownerSection('map', 'The map the AI reads');
        var row = el('label', 'switch-row');
        var text = el('span', 'switch-text');

        mapSwitch = el('input', 'toggle');
        mapSwitch.type = 'checkbox';
        mapSwitch.id = 'site-map-switch';
        row.setAttribute('for', 'site-map-switch');
        text.appendChild(el('span', null, 'Give the AI a map of my files'));
        text.appendChild(el('span', 'switch-sub', 'A short list of your site\'s files, so the AI spends less time searching.'));
        row.appendChild(text);
        row.appendChild(mapSwitch);

        mapSwitch.addEventListener('change', function () {
            var on = mapSwitch.checked;
            mapSwitch.disabled = true;

            W.api('/api/settings', { method: 'POST', body: { site_map: on } }).then(function () {
                return W.reloadSettings();
            }).then(renderMapSwitch).catch(function (error) {
                mapSwitch.checked = !on;
                failed(mapBox, error);
            }).then(function () { mapSwitch.disabled = false; });
        });

        mapBox = el('div', 'site-result');
        mapBox.setAttribute('aria-live', 'polite');
        var actions = el('div', 'site-row');
        mapShow = btn('Show the map', '', function () { loadMap(false); }, 'eye');
        mapBuild = btn('Build it again', '', function () { loadMap(true); }, 'refresh');
        actions.appendChild(mapShow);
        actions.appendChild(mapBuild);

        s.body.appendChild(row);
        s.body.appendChild(actions);
        s.body.appendChild(mapBox);
    }

    function renderMapSwitch() {
        var settings = W.settings();

        if (settings && proofSwitch) {
            proofSwitch.checked = settings.proof !== false;
        }

        if (settings && mapSwitch) {
            mapSwitch.checked = settings.site_map !== false;
        }
    }

    function loadMap(rebuild) {
        var button = rebuild ? mapBuild : mapShow;
        button.disabled = true;
        clear(mapBox).appendChild(el('p', 'site-working', rebuild ? 'Building the map.' : 'Reading the map.'));

        W.api('/api/site/map', rebuild ? { method: 'POST', body: {} } : undefined).then(function (data) {
            var box = clear(mapBox);
            box.appendChild(note(plural(Number(data.files) || 0, 'file', 'files') + ' listed'
                + (data.built_at ? ', built ' + W.when(data.built_at) : '') + '.'));
            var pre = el('pre', 'site-map-text', String(data.text || ''));
            pre.tabIndex = 0;
            pre.setAttribute('aria-label', 'The map of your site\'s files');
            box.appendChild(pre);
        }).catch(function (error) {
            failed(mapBox, error);
        }).then(function () { button.disabled = false; });
    }

    // ---------------------------------------------------- the monthly report --

    function lastMonth() {
        var now = new Date();
        var year = now.getFullYear();
        var month = now.getMonth();

        if (month === 0) {
            year -= 1;
            month = 12;
        }

        return year + '-' + (month < 10 ? '0' : '') + month;
    }

    function buildReport() {
        var s = section('report', 'Monthly report');
        var row = el('div', 'site-row');
        var label = el('label', 'site-label', 'Month');
        var input = el('input', 'text-input site-month');
        var link = el('a', 'btn-secondary site-link-btn');

        input.type = 'month';
        input.id = 'site-report-month';
        input.value = lastMonth();
        label.setAttribute('for', 'site-report-month');
        link.target = '_blank';
        link.rel = 'noopener';
        link.appendChild(W.icon('external'));
        link.appendChild(el('span', null, 'Open the report'));

        function setLink() {
            var value = /^\d{4}-\d{2}$/.test(input.value) ? input.value : lastMonth();
            link.href = W.base + '/api/report?month=' + encodeURIComponent(value);
        }

        input.addEventListener('change', setLink);
        setLink();
        row.appendChild(label);
        row.appendChild(input);
        row.appendChild(link);

        s.body.appendChild(note('Every change that month, in plain words, to print or send to a client.'));
        s.body.appendChild(row);
    }

    // ---------------------------------------------------------- notifications --

    var notifyBody;

    function buildNotify() {
        var s = ownerSection('notify', 'Notifications');
        notifyBody = s.body;
    }

    function renderNotify() {
        var settings = W.settings();

        if (!settings || !notifyBody) {
            return;
        }

        clear(notifyBody);

        if (settings.notify_to) {
            notifyBody.appendChild(note('Messages go to ' + settings.notify_to + ' when a change waits for review, goes live or is undone, and when the site watch sees a problem.'));

            return;
        }

        notifyBody.appendChild(note('Off. To get these in Slack, Teams or Discord, run this on the server:'));
        var code = el('code', 'site-code', 'php bin/wgl notify <webhook address>');
        notifyBody.appendChild(code);
    }
    // ------------------------------------------------------------- lifecycle --

    function renderFromSettings() {
        applyOwner();
        renderWatch();
        renderHouse();
        renderMapSwitch();
        renderNotify();
    }

    // In the order they stand in their folds.
    buildHouse();
    buildProof();
    buildMap();
    buildReport();
    buildWatch();
    buildNotify();
    applyOwner();

    // The folds stand low in a long list, so what one holds would open below the screen. Opened by
    // hand, a fold comes to the top. Find anything opens them as well, and goes to its own part.
    Array.prototype.forEach.call(document.querySelectorAll('#settings-view .settings-fold > summary'), function (head) {
        head.addEventListener('click', function () {
            var fold = head.parentNode;

            if (fold.open) {
                return;
            }

            fold.addEventListener('toggle', function () {
                if (fold.open) {
                    var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                    fold.scrollIntoView({ behavior: calm ? 'auto' : 'smooth', block: 'start' });
                }
            }, { once: true });
        });
    });

    // People is read when its fold opens, but only once the settings have said that this is the
    // owner. A fold opened before they arrived is told again when they do.
    function peopleIfWaiting() {
        var fold = document.getElementById('usage-section');
        var people = document.getElementById('people-section');

        if (!fold || !people || !fold.open || !people.hidden) {
            return;
        }

        // The settings are heard here a moment before the drawer shows People.
        window.setTimeout(function () {
            if (fold.open && !people.hidden) {
                fold.dispatchEvent(new Event('toggle'));
            }
        }, 0);
    }

    W.register({
        // Settings reads them again each time it opens, and that fills the parts shown in it.
        onSettings: function () {
            renderFromSettings();
            peopleIfWaiting();
        }
    });
}());
