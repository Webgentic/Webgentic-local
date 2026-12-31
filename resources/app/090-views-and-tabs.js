    /* In this part: Which view is showing: the tabs, the menu, Back and the keyboard shortcuts. */
    /* ----------------------------------------------------------------- views -- */

    // One view at a time below the header. The chat is the default; the list of conversations
    // and changes, Settings and the Claude connection take its place while open, and Back in
    // the header returns to the chat, and to the button that opened the view.
    var chatView = document.getElementById('chat-view');
    var views = {
        list: document.getElementById('rail'),
        settings: document.getElementById('settings-view'),
        improve: document.getElementById('improve-view')
    };
    var navBack = document.getElementById('nav-back');
    var accountButton = document.getElementById('account-button');
    var accountMenu = document.getElementById('account-menu');
    var view = null;
    var opener = null;

    // A file's name is one word: it is not broken at its hyphens while it fits on a line.
    function wholeNames(words) {
        return String(words || '').replace(/[\w-]+\.(?:jpe?g|png|webp|gif|svg|avif|php|css|js|html?)\b/gi, function (name) {
            return name.replace(/-/g, '\u2011');
        });
    }

    // The name of what Improve shows, when it is not the list.
    var improveWords = '';

    function setTitle() {
        // While a change is reviewed, the header names that change (its own name, as renamed),
        // not the conversation it came from: the title says what is being decided, and one
        // word beside it says that nobody else can see it yet.
        var reviewed = view === null && reviewChangeId && !reviewPanel.hidden ? reviewTitleWords : '';
        var words = { list: 'History', settings: 'Settings', improve: improveWords || 'Improve' }[view]
            || reviewed
            || (conversationId && titles[conversationId]) || 'New chat';
        setText(headerTitle, wholeNames(words));
        headerTitle.title = words;

        var closer = document.getElementById('dock-close');

        if (closer) {
            var closeWords = reviewed ? 'Close Webgentic. Your draft is kept.' : 'Close Webgentic';
            closer.title = closeWords;
            closer.setAttribute('aria-label', closeWords);
        }

        showBack();
        renderWhere();
    }

    function showView(name) {
        var next = views[name] ? name : null;

        if (next && !view) {
            opener = document.activeElement;
        }

        view = next;
        Object.keys(views).forEach(function (key) {
            views[key].hidden = key !== view;
        });

        if (view && liveFrame) {
            showSite(false);
        }

        // History's "New" marks count from the visit before this one.
        if (view !== 'list') {
            historySeenBefore = null;
        } else if (tabs && tabs.history.getAttribute('aria-selected') === 'true') {
            noteHistoryVisit();
            renderChanges();
        }
        chatView.hidden = view !== null;
        showWork();
        setMenu(false);
        setTitle();
        renderChoices();

        if (view) {
            views[view].scrollTop = 0;
            var first = views[view].querySelector('[aria-selected="true"], button:not([hidden]):not([data-not-first]), input, a[href]');

            if (first) {
                first.focus();
            }

            // Back in History after a review: the row it was opened from, where it was.
            var returnRow = view === 'list' && historyReturn && tabs.history.getAttribute('aria-selected') === 'true'
                ? document.querySelector('#' + historyReturn + ' .title-btn') : null;
            historyReturn = null;

            if (returnRow) {
                returnRow.focus();
                returnRow.scrollIntoView({ block: 'center' });
            }

            return;
        }

        var back = opener && document.body.contains(opener) && opener.offsetParent !== null ? opener : prompt;
        opener = null;
        back.focus();
    }

    function setRail(open) {
        showView(open ? 'list' : null);
    }

    // wgl:from-first:start
    // What a row of the first screen opens stands alone in the chat, so the header's arrow goes
    // back to the rows: 'card' for the answer to a press, or the number of the draft it opened.
    // Kept for the tab, because showing a draft or an Undo on the page loads the drawer again.
    function goneFromFirst(what) {
        remember('from-first', what);
    }

    function backToFirst() {
        var gone = recall('from-first');

        if (!gone || turnRunning) {
            return false;
        }

        return gone === 'card' ? !conversationId && welcome.hidden : Number(gone) === Number(reviewChangeId);
    }

    // Pressed with no conversation open, whatever it opens leads back to the rows.
    function fromFirst(what) {
        if (!conversationId && !welcome.hidden) {
            goneFromFirst(what);
        }
    }

    function showBack() {
        if (navBack) {
            navBack.hidden = view === null && !backToFirst();
        }
    }

    function pressBack() {
        // A report goes back to the list it was opened from.
        if (view && siteHooks.some(function (hook) { return hook.onBack && hook.onBack(view); })) {
            return;
        }

        if (view === null && backToFirst()) {
            newConversation();

            return;
        }

        showView(null);
    }
    // wgl:from-first:end

    navBack.addEventListener('click', pressBack);

    /* The account menu drops down from the header; a click anywhere else or Esc closes it. */
    var exportLink = document.getElementById('export-conversation');

    function setMenu(open) {
        if (exportLink) {
            exportLink.hidden = !conversationId;
            exportLink.href = conversationId ? base + '/api/conversations/' + conversationId + '/export' : '#';
        }

        accountMenu.hidden = !open;
        accountButton.setAttribute('aria-expanded', String(open));
    }

    accountButton.addEventListener('click', function () {
        var open = accountMenu.hidden;
        setMenu(open);

        if (open) {
            var first = accountMenu.querySelector('button, a[href]');

            if (first) {
                first.focus();
            }
        }
    });

    document.addEventListener('click', function (event) {
        if (!accountMenu.hidden && !accountMenu.contains(event.target) && !accountButton.contains(event.target)) {
            setMenu(false);
        }
    });

    /* Where the window stands: four places to press for, in a small menu of its own. Dragging does the rest (dock.js). */
    var windowMenu = document.getElementById('window-menu');
    var windowButton = document.getElementById('window-button');

    function setWindowMenu(open) {
        windowMenu.hidden = !open;
        windowButton.setAttribute('aria-expanded', String(open));
    }

    // Called as the page says where the window is now.
    function showPlace(at, moves) {
        windowButton.hidden = !moves;
        setWindowMenu(moves && !windowMenu.hidden);
        Array.prototype.forEach.call(windowMenu.querySelectorAll('[data-place]'), function (one) {
            one.setAttribute('aria-pressed', String(one.getAttribute('data-place') === at));
        });
        siteHooks.forEach(function (hook) {
            if (hook.onWindow) {
                hook.onWindow();
            }
        });
    }

    windowButton.addEventListener('click', function () {
        setMenu(false);
        setWindowMenu(windowMenu.hidden);

        if (!windowMenu.hidden) {
            (windowMenu.querySelector('[aria-pressed="true"]') || windowMenu.querySelector('[data-place]')).focus();
        }
    });

    windowMenu.addEventListener('click', function (event) {
        var pressed = event.target.closest('[data-place]');

        if (pressed) {
            setWindowMenu(false);
            windowButton.focus();
            toPage('place', { to: pressed.getAttribute('data-place') });
        }
    });

    document.addEventListener('click', function (event) {
        if (!windowMenu.hidden && !windowMenu.contains(event.target) && !windowButton.contains(event.target)) {
            setWindowMenu(false);
        }
    });

    document.getElementById('menu-settings').addEventListener('click', openSettings);

    // The AI connection is the first part of Settings, so this is the way to it as well.
    function openSettings() {
        showView('settings');
        // Read again each time: the number of other sign-ins changes while the drawer is open.
        loadSettings();
    }

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape' || event.defaultPrevented) {
            return;
        }

        if (!accountMenu.hidden) {
            setMenu(false);
            accountButton.focus();
        } else if (!windowMenu.hidden) {
            setWindowMenu(false);
            windowButton.focus();
        } else if (view) {
            showView(null);
        } else if (inDock) {
            // Nothing left to go back from: Esc closes the drawer, as on the page.
            toPage('close');
        }
    });

    // "/" goes to the message box from anywhere but a field; Alt+W closes the drawer (the page
    // listens for the same keys to open it).
    document.addEventListener('keydown', function (event) {
        var target = event.target;
        var typing = target && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName));

        if (event.key === '/' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
            var listSearch = view === 'list' ? (tabs.history.getAttribute('aria-selected') === 'true' ? historySearch : search) : null;

            if (listSearch && !listSearch.hidden) {
                listSearch.focus();

                return;
            }

            showView(null);
            prompt.focus();
        } else if (event.key === '?' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey) {
            // "?" shows the keyboard shortcuts, over whatever is open.
            event.preventDefault();
            showShortcuts();
        } else if ((event.key === 'h' || event.key === 'n') && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey) {
            // One key, as in a mail program: h for History, n for a new request.
            event.preventDefault();

            if (event.key === 'h') {
                showView(null);
                setRail(true);
                selectTab('history');
                var firstRow = document.querySelector('#changes .history-entry .title-btn');
                (firstRow || tabs.history).focus();
            } else {
                showView(null);
                newConversation();
                prompt.focus();
            }
        } else if (event.key === 'w' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey) {
            // w: the first change waiting for review, from anywhere.
            event.preventDefault();
            var firstWaiting = waitingOrder()[0];

            if (firstWaiting) {
                showView(null);
                openWaitingChange(firstWaiting);
            } else {
                composerNote('Nothing is waiting for review.');
            }
        } else if ((event.key === 'j' || event.key === 'k') && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey
            && view === null && !reviewPanel.hidden) {
            // j and k, as in a mail program: the next and the previous changed spot in a review.
            event.preventDefault();
            jumpToSpot(event.key === 'j' ? 1 : -1);
        } else if (event.key === 'r' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey
            && view === null && !reviewPanel.hidden && reviewPanel.querySelector('.review-rename')) {
            // r: rename the change open in the review.
            event.preventDefault();
            reviewPanel.querySelector('.review-rename').click();
        } else if (event.key === 'c' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey
            && view === null && !reviewPanel.hidden && reviewPanel.querySelector('.review-copy')) {
            // c: what to copy from the change open in the review.
            event.preventDefault();
            var copyOpen = reviewPanel.querySelector('.review-copy');

            if (copyOpen.getAttribute('aria-expanded') !== 'true') {
                copyOpen.click();
            }
        } else if ((event.key === '[' || event.key === ']') && !typing && !event.ctrlKey && !event.metaKey && !event.altKey
            && view === null && reviewStep && reviewStep.isConnected && !reviewStep.hidden) {
            // [ and ]: the previous and the next waiting change, as the buttons beside "2 of 3 waiting".
            var stepButton = reviewStep.querySelector(event.key === ']' ? '.review-next' : '.review-previous');

            if (stepButton && !stepButton.disabled) {
                event.preventDefault();
                stepButton.click();
            }
        } else if ((event.key === 'p' || event.key === 'e' || event.key === 's') && !typing && !event.ctrlKey && !event.metaKey && !event.altKey && !event.shiftKey) {
            // p: point at the page; e: edit words on the page; s: the saved requests. The same as
            // the buttons under the message box (Point and Edit text only on the site).
            var tool = document.getElementById({ p: 'point-button', e: 'edit-button', s: 'saved-button' }[event.key]);

            if (tool && !tool.disabled && (event.key === 's' || beside())) {
                event.preventDefault();
                showView(null);
                tool.click();

                if (event.key === 's') {
                    var firstSaved = document.querySelector('#saved-menu:not([hidden]) .saved-use, #saved-menu:not([hidden]) #saved-add');

                    if (firstSaved) {
                        firstSaved.focus();
                    }
                }
            }
        } else if (event.altKey && !event.ctrlKey && !event.metaKey && event.code === 'KeyW' && inDock) {
            event.preventDefault();
            toPage('close');
        }
    });

    // The changed spots of the open review: the first line of each run of added or removed lines
    // that can be seen. A folded file opens to show its spot. The count is read out.
    var spotAt = -1;
    var decideObserver = null;
    var spotStatus = el('p', 'sr-only');
    spotStatus.setAttribute('role', 'status');
    document.body.appendChild(spotStatus);

    function jumpToSpot(step) {
        var rows = Array.prototype.slice.call(reviewPanel.querySelectorAll('.diff-list .diff-line.add, .diff-list .diff-line.del'));
        var spots = rows.filter(function (row) {
            var before = row.previousElementSibling;

            return !row.classList.contains('split-copy')
                && !(before && (before.classList.contains('add') || before.classList.contains('del')));
        });
        var at = spotAt;

        for (var tried = 0; tried < spots.length; tried++) {
            at = (at + step + spots.length) % spots.length;
            var file = spots[at].closest('details');

            if (file && !file.open) {
                file.open = true;
            }

            if (spots[at].checkVisibility()) {
                spotAt = at;
                Array.prototype.forEach.call(reviewPanel.querySelectorAll('.spot-now'), function (node) {
                    node.classList.remove('spot-now');
                });
                spots[at].classList.add('spot-now');
                spots[at].scrollIntoView({ block: 'center' });
                setText(spotStatus, 'Change ' + (at + 1) + ' of ' + spots.length);

                return;
            }
        }
    }

    var tabs = { requests: document.getElementById('tab-requests'), history: document.getElementById('tab-history') };

    function selectTab(name) {
        Object.keys(tabs).forEach(function (key) {
            tabs[key].setAttribute('aria-selected', String(key === name));
            document.getElementById('pane-' + key).hidden = key !== name;
        });

        // The line that starts "Every change, newest first" explains History on the first three visits; after
        // that the person knows it.
        if (name === 'history') {
            var visits = Number(pref('history-visits') || 0) + 1;
            setPref('history-visits', visits);
            var historyLead = document.querySelector('#pane-history .pane-lead');

            if (historyLead) {
                historyLead.hidden = visits > 3;
            }

            noteHistoryVisit();
            renderChanges();
        }
    }

    tabs.requests.addEventListener('click', function () { selectTab('requests'); });
    tabs.history.addEventListener('click', function () { selectTab('history'); });

    /* Appearance, in Settings: System, Light or Dark. */
    var themeChoices = document.querySelectorAll('[data-theme-choice]');

    function markTheme(choice) {
        Array.prototype.forEach.call(themeChoices, function (node) {
            node.setAttribute('aria-pressed', String(node.getAttribute('data-theme-choice') === choice));
        });
    }

    markTheme(storedTheme());

    // Text size, in Appearance: Normal or Larger, kept in this browser.
    var textChoices = document.querySelectorAll('[data-text-choice]');

    function applyTextSize() {
        var large = pref('text') === 'large';
        document.documentElement.classList.toggle('text-large', large);

        Array.prototype.forEach.call(textChoices, function (node) {
            node.setAttribute('aria-pressed', String((node.getAttribute('data-text-choice') === 'large') === large));
        });
    }

    applyTextSize();
    Array.prototype.forEach.call(textChoices, function (node) {
        node.addEventListener('click', function () {
            setPref('text', node.getAttribute('data-text-choice') === 'large' ? 'large' : null);
            applyTextSize();
        });
    });

    Array.prototype.forEach.call(themeChoices, function (node) {
        node.addEventListener('click', function () {
            var choice = node.getAttribute('data-theme-choice');

            try {
                window.localStorage.setItem('wgl-theme', choice);
            } catch (e) { /* not kept: the choice still applies to this page */ }

            applyTheme(choice);
            markTheme(choice);
        });
    });

    /*
     * How much to show, in Settings: Simple (the change on the page and the main buttons) or
     * Detailed (the code open, side by side, search and downloads). Kept in this browser. The
     * developer's tools carry the class detail-only and the stylesheet hides them in Simple
     * view, so the choice applies at once, to an open review too. Claude is told which.
     */
    // Choices about how the drawer works, kept in this browser across visits (sessionStorage,
    // used by remember(), ends with the tab).
    function pref(key) {
        try {
            return window.localStorage.getItem('wgl-pref-' + key);
        } catch (e) {
            return null;
        }
    }

    function setPref(key, value) {
        try {
            if (value === null) {
                window.localStorage.removeItem('wgl-pref-' + key);
            } else {
                window.localStorage.setItem('wgl-pref-' + key, String(value));
            }
        } catch (e) { /* not kept: the choice still applies to this page */ }
    }

    var viewChoices = document.querySelectorAll('[data-view-choice]');

    // The view the owner chose for people who have not picked one (Settings), kept in this
    // browser so the first paint is right before the settings arrive.
    function viewLevel() {
        var chosen = pref('view');

        if (chosen === 'detailed' || chosen === 'simple') {
            return chosen;
        }

        return pref('team-view') === 'detailed' ? 'detailed' : 'simple';
    }

    // Set by an open review's side-by-side switch, which applies only in Detailed view.
    var onViewChange = null;

    function applyViewLevel() {
        var level = viewLevel();
        document.documentElement.classList.toggle('view-detailed', level === 'detailed');

        // "See the code" is open in Detailed view and folded in Simple.
        Array.prototype.forEach.call(document.querySelectorAll('details.code-fold'), function (fold) {
            fold.open = level === 'detailed';
        });

        if (onViewChange) {
            onViewChange();
        }

        Array.prototype.forEach.call(viewChoices, function (node) {
            node.setAttribute('aria-pressed', String(node.getAttribute('data-view-choice') === level));
        });
    }

    applyViewLevel();
    Array.prototype.forEach.call(viewChoices, function (node) {
        node.addEventListener('click', function () {
            setPref('view', node.getAttribute('data-view-choice') === 'detailed' ? 'detailed' : 'simple');
            applyViewLevel();
        });
    });

