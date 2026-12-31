    /* In this part: The message box: sending, growing, and recalling recent requests. */
    /* ------------------------------------------------------------------ turns -- */

    composer.addEventListener('submit', function (event) {
        event.preventDefault();

        var text = prompt.value.trim();

        if (!text || textFixBusy || (!claudeReady && !checksAnswer && !textFixOf(text)) || (sendButton.disabled && !textFixOf(text))) {
            if (!text) {
                prompt.focus();
            }

            return;
        }

        var totals = uploadTotals();

        if (totals.bad) {
            afterUploadChange();

            return;
        }

        if (totals.busy || totals.making) {
            armedSend = submitRequest;
            afterUploadChange();

            return;
        }

        submitRequest();
    });

    // The message box grows with what is typed, up to a limit, then scrolls.
    function fitPrompt() {
        prompt.style.height = 'auto';
        prompt.style.height = Math.min(prompt.scrollHeight + 2, Math.round(window.innerHeight * 0.4)) + 'px';
        refreshSend();
    }

    prompt.addEventListener('input', fitPrompt);
    window.addEventListener('resize', fitPrompt);

    // Enter sends, Shift and Enter makes a new line.
    // A saved request may hold [parts] to fill in ("Change the price of [room] to [price]"). The
    // first part is chosen, to type over; Tab chooses the next one, and once none is left after
    // the cursor Tab leaves the box as usual. True when the box holds a part.
    var PART = /\[[^\[\]\n]{1,60}\]/g;

    function selectPartFrom(from) {
        PART.lastIndex = 0;
        var match;

        while ((match = PART.exec(prompt.value)) !== null) {
            if (match.index >= from) {
                prompt.setSelectionRange(match.index, match.index + match[0].length);

                return true;
            }
        }

        return false;
    }

    var partsTip = false;

    function fillInParts() {
        if (!selectPartFrom(0)) {
            return false;
        }

        composerNote('Type over the words in [brackets]. Tab goes to the next one.');
        partsTip = true;

        return true;
    }

    prompt.addEventListener('input', function () {
        PART.lastIndex = 0;

        if (partsTip && !PART.test(prompt.value)) {
            partsTip = false;
            composerNote('');
        }

        PART.lastIndex = 0;
    });

    prompt.addEventListener('keydown', function (event) {
        if (event.key === 'Tab' && !event.shiftKey && !event.ctrlKey && !event.metaKey && !event.altKey
            && selectPartFrom(prompt.selectionStart === prompt.selectionEnd ? prompt.selectionEnd : prompt.selectionStart + 1)) {
            event.preventDefault();
        }
    });

    prompt.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            composer.requestSubmit();
        }
    });

    /*
     * "Change this text" writes `Change the text “old” to “new”. Change only this text.` When
     * a request is exactly that, the server first looks for the old words in the site's files:
     * found in one place, it makes the change itself, with no Claude and nothing to wait for.
     */
    var TEXT_FIX = /^Change the text “([\s\S]{2,300})” to “([\s\S]{0,300})”\. Change only this text\.$/;
    var textFixBusy = false;

    // 'Change "old" to "new" everywhere', as typed: every place a
    // visitor reads, in the site's files and its pages, changed at once without the AI.
    var TEXT_FIX_ALL = /^(?:Change|Replace)\s+["“]([^"“”]{2,300})["”]\s+(?:to|with)\s+["“]([^"“”]{0,300})["”]\s+everywhere(?:\s+on\s+the\s+site)?\.?$/i;
    var TEXT_FIX_REMOVE = /^Remove\s+["“]([^"“”]{2,300})["”]\s+everywhere(?:\s+on\s+the\s+site)?\.?$/i;

    function textFixOf(text) {
        text = String(text || '');
        var match = TEXT_FIX.exec(text);

        if (match && match[1] !== match[2] && match[1].indexOf('”') === -1) {
            return { find: match[1], replace: match[2] };
        }

        match = TEXT_FIX_ALL.exec(text);

        if (match && match[1] !== match[2]) {
            return { find: match[1], replace: match[2], everywhere: true };
        }

        match = TEXT_FIX_REMOVE.exec(text);

        return match ? { find: match[1], replace: '', everywhere: true } : null;
    }

    // A refusal that trying again cannot change: the day's limit, publishing paused, or a demo with no answer.
    function retryCannotHelp(message) {
        return /the most the owner allows|paused by the owner|no request was sent today|^This demo has no AI signed in/i.test(String(message || ''));
    }

    // Requests left today, for a person with a daily limit: shown once three or fewer are left.
    // -1 until the settings were read.
    var dailyLimit = -1;
    var usedToday = 0;

    function noRequestsLeft() {
        return dailyLimit > 0 && !isOwner && usedToday >= dailyLimit;
    }
    var limitLine = document.getElementById('requests-left');

    function renderRequestsLeft() {
        if (!limitLine) {
            return;
        }

        var left = dailyLimit > 0 && !isOwner ? Math.max(0, dailyLimit - usedToday) : -1;
        limitLine.hidden = left < 0 || left > 3;

        refreshSend();

        if (!limitLine.hidden) {
            limitLine.textContent = left === 0
                ? 'No requests left today. A text fix (“Change this text”) still works: it does not use the AI.'
                : left + (left === 1 ? ' request' : ' requests') + ' left today.';
        }
    }

    // The last ten requests sent from this browser, newest first.
    function recentRequests() {
        var list = [];

        try {
            list = JSON.parse(pref('recent-requests') || '[]');
        } catch (e) {
            list = [];
        }

        list = Array.isArray(list) ? list.filter(function (item) { return typeof item === 'string' && item !== ''; }) : [];

        // A request sent before the list existed.
        if (!list.length && pref('last-request')) {
            list = [pref('last-request')];
        }

        return list.slice(0, 10);
    }

    function rememberRequest(text) {
        var list = recentRequests().filter(function (item) { return item !== text; });
        list.unshift(text);
        setPref('recent-requests', JSON.stringify(list.slice(0, 10)));
        setPref('last-request', text);
    }

    // ↑ in an empty message box brings back the last request; ↑ again the one before, ↓ goes
    // back towards the newest and then to an empty box. Only while the box holds what was
    // brought back, so ↑ in words being written still moves the cursor.
    var recallAt = -1;
    var recallNoteShown = false;

    // Typing in the box makes the words the person's own: the note about the earlier request goes.
    prompt.addEventListener('input', function () {
        recallAt = -1;

        if (recallNoteShown) {
            recallNoteShown = false;
            composerNote('');
        }
    });

    prompt.addEventListener('keydown', function (event) {
        if ((event.key !== 'ArrowUp' && event.key !== 'ArrowDown') || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }

        var list = recentRequests();
        var recalled = recallAt >= 0 && list[recallAt] === prompt.value && prompt.value.indexOf('\n') === -1;

        if (!(prompt.value === '' && event.key === 'ArrowUp') && !recalled) {
            recallAt = -1;

            return;
        }

        var to = recallAt + (event.key === 'ArrowUp' ? 1 : -1);

        if (to >= list.length) {
            event.preventDefault();

            return;
        }

        event.preventDefault();
        recallAt = to;
        prompt.value = to < 0 ? '' : list[to];
        fitPrompt();
        saveDraft();
        prompt.setSelectionRange(prompt.value.length, prompt.value.length);

        if (to < 0) {
            composerNote('');
        } else {
            recallNoteShown = true;
            composerNote((to === 0 ? 'Your last request.' : 'An earlier request (' + (to + 1) + ' of ' + list.length + ').')
                + ' Change it or press Enter to send it again.' + (list.length > 1 ? ' ↑ and ↓ for others.' : ''));
        }
    });

    function submitRequest() {
        var text = prompt.value.trim();

        if (!text) {
            return;
        }

        rememberRequest(text.slice(0, 4000));
        recallAt = -1;
        var fix = textFixOf(text);
        var withFiles = attachments.some(function (a) { return a.state === 'ready'; });

        if (fix && !withFiles) {
            fixText(text, fix);

            return;
        }

        // A change waits for review here: the message changes it, unless the person chose to
        // start a new request instead. Files go with a new request.
        if (draftTakesMessage() && !withFiles) {
            var target = reviseTarget;
            prompt.value = '';
            saveDraft();
            fitPrompt();
            composerNote('');
            correctDraft(target, text);

            return;
        }

        askClaude(text);
    }

