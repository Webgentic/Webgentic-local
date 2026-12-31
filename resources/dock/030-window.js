    /* In this part: The button and the window: what they say, their size, icons and the bar. */
    // What the button says beside its name, and aloud. One thing at a time: the request that
    // runs, then how it ended, then the changes that wait.
    // wgl:button-says:start
    function buttonSays(state, waiting) {
        if (state === 'running') {
            return { words: 'Running', aloud: 'your request is running' };
        }

        if (state === 'ready') {
            return { words: 'Ready', aloud: 'a reply is ready' };
        }

        if (state === 'stopped') {
            return { words: 'Stopped', aloud: 'your request stopped before it was finished' };
        }

        var count = Math.max(0, Math.min(99, parseInt(waiting, 10) || 0));

        return count
            ? { words: count + ' to review', aloud: count + (count === 1 ? ' change waits' : ' changes wait') + ' for review' }
            : { words: '', aloud: '' };
    }
    // wgl:button-says:end

    var LAUNCH_WORDS = { Running: 'Working on it', Ready: 'Reply ready', Stopped: 'Stopped' };

    // True while the drawer says that a request runs in this tab.
    var turnOn = false;
    var turnTimer = null;
    var turnHeard = false;

    function showBadge() {
        var badge = readBadge();
        var says = buttonSays(turnOn ? 'running' : (badge.reply === true ? 'ready' : (badge.stopped === true ? 'stopped' : '')), badge.waiting);
        note.textContent = /^\d+/.test(says.words) ? String(parseInt(says.words, 10)) : '';
        // The ring says that a request runs: no dot beside it.
        note.hidden = says.words === '' || turnOn;
        launchSays.textContent = says.words !== '' && note.textContent === '' ? LAUNCH_WORDS[says.words] : (label || 'Edit with AI');
        launch.classList.toggle('busy', turnOn);
        launch.setAttribute('aria-label', (label || 'Edit with AI') + (says.aloud && ', ' + says.aloud));
    }

    function setBadge(change) {
        var badge = readBadge();

        if (typeof change.waiting === 'number') {
            badge.waiting = Math.max(0, Math.min(99, Math.floor(change.waiting)));
        }

        if (typeof change.reply === 'boolean') {
            badge.reply = change.reply;
        }

        if (typeof change.stopped === 'boolean') {
            badge.stopped = change.stopped;
        }

        write('local', KEY_BADGE, JSON.stringify({ waiting: badge.waiting || 0, reply: badge.reply === true, stopped: badge.stopped === true }));
        showBadge();
    }

    /*
     * The drawer says what became of the request: running, ready, stopped, lost (it cannot be
     * followed from this page: the next page asks again) or none. `kept` is a drawer that has
     * just read an earlier conversation back: news only when this tab was waiting for it.
     */
    function turnSays(state, kept) {
        if (['running', 'ready', 'stopped', 'lost', 'none'].indexOf(state) === -1 || (kept && !turnOn)) {
            return;
        }

        window.clearTimeout(turnTimer);
        turnHeard = true;
        turnOn = state === 'running';

        if (state !== 'lost') {
            write('session', KEY_TURN, turnOn ? '1' : null);
        }

        var ended = state === 'ready' || state === 'stopped';
        // Only worth saying when the drawer is closed: open, the person sees the reply.
        var unseen = ended && !drawerOpen();
        setBadge(ended || turnOn ? { reply: unseen && state === 'ready', stopped: unseen && state === 'stopped' } : {});

        // A draft it made has been told of already (badge). Older drafts that wait are not news.
        if (unseen && state === 'ready' && !kept && !(saying.classList.contains('on') && saying.textContent === DRAFT_READY)) {
            sayBeside('Your reply is ready.');
        }

        if (ended) {
            // In a background tab, the title says so either way.
            noteTitle(buttonSays(state, 0).words);
        }
    }

    // A page loaded while a request runs: the drawer is loaded behind the closed panel, because
    // it is the drawer that follows the request. A drawer that says nothing (the person is
    // signed out) does not leave the button saying Running for ever.
    function followOn() {
        turnOn = true;
        showBadge();
        ensureFrame();
        frame.addEventListener('load', function () {
            if (!turnHeard) {
                turnTimer = window.setTimeout(function () { turnSays('none', true); }, 15000);
            }
        }, { once: true });
    }

    // The bubble over the closed button. Our own words, never the request's or the reply's: the
    // website's page can read them.
    var DRAFT_READY = 'A draft is ready to look at. Nothing is live yet.';
    var saying = document.createElement('button');
    saying.type = 'button';
    saying.className = 'say';
    var sayTimer = null;
    var saysAloud = document.createElement('div');
    saysAloud.setAttribute('role', 'status');
    saysAloud.style.cssText = 'position:fixed;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)';

    function sayBeside(words) {
        window.clearTimeout(sayTimer);
        saying.textContent = words;
        saysAloud.textContent = words;
        saying.classList.toggle('on', words !== '');

        if (words !== '') {
            sayTimer = window.setTimeout(function () { sayBeside(''); }, 20000);
        }
    }

    var panel = document.createElement('div');
    panel.className = 'panel';
    panel.id = 'webgentic-panel';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', 'Webgentic');

    var veil = document.createElement('div');
    veil.className = 'veil';
    var rise = document.createElement('div');
    rise.className = 'rise';

    var box = document.createElement('div');
    box.className = 'box';
    // Round what was pointed at, for as long as the drawer has it.
    var pointBox = document.createElement('div');
    pointBox.className = 'box point';
    var hint = document.createElement('div');
    hint.className = 'hint';
    hint.setAttribute('role', 'status');
    // A finger taps, a mouse clicks.
    var TAP = window.matchMedia && window.matchMedia('(pointer: coarse)').matches ? 'Tap' : 'Click';
    hint.appendChild(document.createTextNode(TAP + ' the part of the page you mean.'));
    var cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.textContent = 'Cancel';
    cancel.addEventListener('click', function () {
        stopPicking(true);
    });
    hint.appendChild(cancel);

    // The preview bar: what the person is looking at, the tools to look at it closely, and the
    // ways out. There is no Publish here on purpose: this bar is part of the website's page,
    // where the site's own scripts could press it. Publish stays inside the frame, on the
    // interface's origin; "Review and publish" here only opens the drawer.
    var SVG_NS = 'http://www.w3.org/2000/svg';
    var ICON_PATHS = {
        eye: ['M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z', 'M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z'],
        close: ['M18 6 6 18', 'M6 6l12 12'],
        computer: ['M4 4h16a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z', 'M8 21h8', 'M12 17v4'],
        tablet: ['M7 2h10a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Z', 'M11 18h2'],
        phone: ['M8 2h8a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Z', 'M11 18h2'],
        next: ['M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Z', 'M8 12l4 4 4-4', 'M12 8v8'],
        review: ['M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z', 'M15 3v18'],
        up: ['M18 15l-6-6-6 6'],
        down: ['M6 9l6 6 6-6'],
        boxOn: ['M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z', 'M8 12l3 3 5-6'],
        boxOff: ['M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z']
    };

    // Icons are drawn here, not loaded, so nothing is fetched from anywhere.
    function svgIcon(name) {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        (ICON_PATHS[name] || []).forEach(function (d) {
            var path = document.createElementNS(SVG_NS, 'path');
            path.setAttribute('d', d);
            svg.appendChild(path);
        });

        return svg;
    }

    // A button with an icon and its words. The words are always shown: an icon alone is a guess.
    function toolButton(words, iconName, className) {
        var made = document.createElement('button');
        made.type = 'button';

        if (className) {
            made.className = className;
        }

        if (iconName) {
            made.appendChild(svgIcon(iconName));
        }

        var label = document.createElement('span');
        label.textContent = words;
        made.appendChild(label);

        return made;
    }

    var bar = document.createElement('div');
    bar.className = 'bar';
    bar.setAttribute('role', 'region');
    bar.setAttribute('aria-label', 'Preview');
    var barHead = document.createElement('div');
    barHead.className = 'head';
    var barText = document.createElement('p');
    barText.setAttribute('role', 'status');
    var barTitle = document.createElement('span');
    barTitle.className = 'title';
    var barState = document.createElement('span');
    barState.className = 'state';
    barText.appendChild(barTitle);
    barText.appendChild(barState);
    // With the drawer closed, the next step is the review, which is in the drawer: this opens it.
    var barReview = toolButton('Review and publish', 'review', 'solid');
    // Stopping the preview changes nothing: the draft still waits in the drawer. It is with the
    // rarer tools, so that the row has one switch (Draft or Live page) and no second way out
    // that could be taken for throwing the draft away.
    var backToLive = toolButton('Stop previewing', 'close', 'quiet');
    backToLive.title = 'Takes the draft off the page. The draft is kept: it waits in the drawer.';
    var moreTools = toolButton('More', null, 'quiet more-tools');
    moreTools.appendChild(svgIcon('up'));
    moreTools.setAttribute('aria-expanded', 'false');
    moreTools.title = 'Phone and tablet sizes, the changed parts, stop previewing';
    // Next and Back over the changes of a job, each on its own page. The drawer has the list: it
    // sends the place ("2 of 5") with each draft, and is asked for the next one. At either end the
    // button stays, can be reached with the keyboard and says that there is no more.
    var walkGroup = document.createElement('div');
    walkGroup.className = 'walk';
    walkGroup.setAttribute('role', 'group');
    walkGroup.setAttribute('aria-label', 'Changes of this job');
    walkGroup.hidden = true;
    var walkBack = toolButton('Back', 'down', 'step-back');
    var walkNext = document.createElement('button');
    walkNext.type = 'button';
    walkNext.className = 'step-next';
    walkNext.appendChild(document.createElement('span')).textContent = 'Next';
    walkNext.appendChild(svgIcon('down'));
    walkBack.setAttribute('aria-label', 'Back');
    walkNext.setAttribute('aria-label', 'Next');
    walkBack.title = 'The change before this one, on its own page';
    walkNext.title = 'The change after this one, on its own page';
    var walkPlace = document.createElement('span');
    walkPlace.className = 'place';
    walkGroup.appendChild(walkBack);
    walkGroup.appendChild(walkPlace);
    walkGroup.appendChild(walkNext);
    barHead.appendChild(barText);
    barHead.appendChild(walkGroup);
    barHead.appendChild(moreTools);
    barHead.appendChild(barReview);

    var barTools = document.createElement('div');
    barTools.className = 'tools';
    barTools.setAttribute('role', 'toolbar');
    barTools.setAttribute('aria-label', 'Preview tools');

    // A named set of choices, the current one lit.
    function choiceGroup(name, className) {
        var made = document.createElement('div');
        made.className = 'group' + (className ? ' ' + className : '');
        made.setAttribute('role', 'group');
        made.setAttribute('aria-label', name);
        var words = document.createElement('span');
        words.className = 'name';
        words.textContent = name;
        words.setAttribute('aria-hidden', 'true');
        made.appendChild(words);
        var choices = document.createElement('div');
        choices.className = 'seg';
        made.appendChild(choices);
        made.choices = choices;

        return made;
    }

    // Draft or live page: the page with the change, or as visitors see it now. It stays as
    // chosen until the other is pressed, rather than having to be held down.
    var versionGroup = choiceGroup('Show', 'version');
    var draftButton = toolButton('Draft', null);
    var peekButton = toolButton('Live page', null);
    draftButton.setAttribute('aria-pressed', 'true');
    peekButton.setAttribute('aria-pressed', 'false');
    draftButton.title = 'The page with the change, before it is published';
    peekButton.title = 'The page as visitors see it now';
    versionGroup.choices.appendChild(draftButton);
    versionGroup.choices.appendChild(peekButton);

    // Screen size: this page in a frame at tablet or phone width (see showDevice).
    var sizeGroup = choiceGroup('Size', 'sizes');
    var sizeButtons = {
        computer: toolButton('Computer', 'computer'),
        tablet: toolButton('Tablet', 'tablet'),
        phone: toolButton('Phone', 'phone')
    };

    Object.keys(sizeButtons).forEach(function (name) {
        sizeButtons[name].setAttribute('aria-pressed', name === 'computer' ? 'true' : 'false');
        sizeGroup.choices.appendChild(sizeButtons[name]);
    });

    // Next change: the page scrolls to each changed part in turn, and it pulses. No count: the
    // page counts places, the drawer counts changes, and one change can show in two places.
    var showChanged = toolButton('Next change', 'next');
    showChanged.title = 'Scroll to the next part of this page that changed';
    // Outlines: the dashed lines round the changed parts, on or off, to see the draft clean.
    var outlineButton = toolButton('Outlines', 'boxOn', 'tick');
    outlineButton.setAttribute('aria-pressed', 'true');
    outlineButton.title = 'Outline the parts of this page that changed';
    var outlinesOn = true;
    var changesGroup = document.createElement('div');
    changesGroup.className = 'group';
    changesGroup.setAttribute('role', 'group');
    changesGroup.setAttribute('aria-label', 'Changes');
    var changesName = document.createElement('span');
    changesName.className = 'name';
    changesName.textContent = 'Changes';
    changesName.setAttribute('aria-hidden', 'true');
    changesGroup.appendChild(changesName);
    changesGroup.appendChild(showChanged);
    changesGroup.appendChild(outlineButton);

