    /* In this part: What the other scripts may use (window.WebgenticLocal), and the last lines. */
    // wgl:late-hook:start
    /*
     * A listener that starts after the page has said where the drawer is, or after the settings
     * were read, is told both at once. The website's page answers a drawer that loads again (it
     * does when the account is made inside it) before another script has run, and that script then
     * never learned which page it was on. `path` is null while the page has not spoken.
     */
    function tellLate(hook, path, settings) {
        if (path !== null && typeof hook.onPage === 'function') {
            hook.onPage(path);
        }

        if (settings && typeof hook.onSettings === 'function') {
            hook.onSettings(settings);
        }
    }
    // wgl:late-hook:end

    /*
     * What the other scripts may use: the same request helper and building blocks, and a way to
     * put words in the message box. Nothing here sends a request of its own or reaches the AI
     * without the person pressing Send.
     */
    window.WebgenticLocal = Object.freeze({
        base: base,
        inDock: inDock,
        // A page can be beside this one (the drawer, or the full page's frame), and whether one is now.
        hasPage: inDock || !!liveFrame,
        beside: beside,
        api: api,
        el: el,
        button: button,
        icon: icon,
        when: when,
        fullWhen: fullWhen,
        setText: setText,
        isOwner: function () { return isOwner; },
        // Whether a request can be sent to the AI now (it is signed in on this site).
        aiReady: aiSignedIn,
        // Whether that has been read yet, whatever the answer was.
        aiKnown: function () { return Boolean(claudeLine.title); },
        viewLevel: viewLevel,
        pagePath: function () { return beside() && pageContext ? pagePath() : ''; },
        // The same with its query, where a website names its pages by it (/?page_id=12), and without
        // what advertising adds. improvePage() on the server says the same.
        pageAddress: function () {
            if (!beside() || !pageContext) {
                return '';
            }

            var query = String(pageContext.url).split('#')[0].split('?').slice(1).join('?').split('&').filter(function (one) {
                return one !== '' && !/^(?:utm|fbclid|gclid|msclkid|_ga|mc_|wgl)/i.test(one);
            }).join('&');

            return pagePath() + (query ? '?' + query : '');
        },
        // Which draft the box holds, for Dictate: each conversation has its own.
        draftKey: draftKey,
        // "en-GB", as the website's page says it; empty where the page is not known.
        pageLang: function () { return (pageContext && pageContext.lang) || ''; },
        showView: showView,
        nameImprove: function (words) {
            improveWords = String(words || '');
            setTitle();
        },
        // A request in a chat of its own, sent now when the AI is there: a finding's Fix. The answer is
        // the chat's number. What the person was typing stays with the chat it was typed in.
        ask: function (text, title) {
            saveDraft();
            newConversation();

            return ensureConversation(String(title || text)).then(function (id) {
                // Another chat was opened while this one was being made: the words wait in their own.
                if (conversationId !== id) {
                    remember('draft-' + id, String(text).slice(0, 4000));

                    return id;
                }

                prompt.value = String(text).slice(0, 4000);
                prompt.dispatchEvent(new Event('input'));

                if (aiSignedIn() && !turnRunning && !sendButton.disabled) {
                    composer.requestSubmit();
                }

                return id;
            });
        },
        // Put the open draft right: the words go to the AI as an answer to that draft would.
        // Under what the person was already typing, when there is something: then they press Send.
        revise: function (text) {
            showView(null);
            var typed = prompt.value.trim();
            prompt.value = ((typed ? typed + '\n\n' : '') + String(text)).slice(0, 4000);
            prompt.dispatchEvent(new Event('input'));

            if (!typed && aiSignedIn() && !turnRunning && !sendButton.disabled) {
                composer.requestSubmit();
            } else {
                prompt.focus();
            }
        },
        viewNow: function () { return view; },
        openChange: function (changeId) {
            loadChanges().then(function () { openLinkedChange(Number(changeId)); });
        },
        newConversation: newConversation,
        pressOffer: pressOffer,
        // Words in the message box, ready to send. The person reads them and presses Send.
        prefill: function (text) {
            showView(null);
            prompt.value = String(text || '').slice(0, 4000);
            prompt.dispatchEvent(new Event('input'));
            prompt.focus();
        },
        toPage: function (type, data) {
            if (PAGE_SENDABLE.indexOf(type) !== -1) {
                toPage(type, data);
            }
        },
        onPage: function (type, handler) {
            if (PAGE_LISTENABLE.indexOf(type) !== -1 && typeof handler === 'function') {
                pageListeners[type] = (pageListeners[type] || []).concat(handler);
            }
        },
        // The other scripts register their listeners once; app.js calls them, and tells a
        // late one what is already known.
        register: function (hook) {
            if (hook && typeof hook === 'object') {
                siteHooks.push(hook);
                tellLate(hook, beside() && pageContext ? herePath() : null, lastSettings);
            }
        },
        settings: function () { return lastSettings; },
        reloadSettings: function () { return api('/api/settings').then(function (data) { showSettings(data); return data; }); },
        // For tools.js: changes made without the AI, the list of waiting changes, and Find.
        ensureConversation: ensureConversation,
        context: currentContext,
        pointed: function () { return pointedAt; },
        unpoint: function () { pointedAt = null; renderContext(); },
        hasLibrary: function () { return hasLibrary; },
        chosenPicture: function () {
            var file = chosenPicture;
            chosenPicture = null;

            return file;
        },
        note: composerNote,
        // A picture over everything, at its full size. Esc and a press outside close it.
        showPicture: function (address, words) {
            var box = el('dialog', 'big-picture');
            var head = el('div', 'big-picture-head');
            var image = document.createElement('img');
            var back = document.activeElement;
            box.setAttribute('aria-label', words);
            head.appendChild(el('span', null, words));
            head.appendChild(button('Close', 'quiet', function () { box.close(); }));
            image.src = address;
            image.alt = words;
            box.appendChild(head);
            box.appendChild(image);
            box.addEventListener('keydown', function (event) { event.stopPropagation(); });
            box.addEventListener('click', function (event) {
                if (event.target === box) {
                    box.close();
                }
            });
            box.addEventListener('close', function () {
                box.remove();

                if (back && back.isConnected) {
                    back.focus();
                }
            });
            document.body.appendChild(box);
            box.showModal();
        },
        copy: copyText,
        // "Open in your editor", when one is set in Settings: the address of a line of a file.
        editorFor: function (path, line) { return editorAddress(pref('editor-link'), path, line); },
        // Kept for this tab only, across the page reloading.
        remember: remember,
        recall: recall,
        csrf: function () { return csrf; },
        openMade: function (changeId) {
            if (wantsAutoPreview() && !previewing) {
                pendingPreview = Number(changeId);
            }

            showView(null);

            return openReview(Number(changeId), true).then(function () { return loadChanges(); });
        },
        changes: function () { return allChanges; },
        waiting: waitingOrder,
        changeTitle: changeTitleOf,
        recordedAnswer: RECORDED_ANSWER,
        loadChanges: loadChanges,
        refreshJob: function () { return refreshJob(); },
        openWaiting: function (change) { setRail(false); showView(null); openWaitingChange(change); },
        together: showWaitingTogether,
        chats: function () { return Object.keys(titles).map(function (id) { return { id: Number(id), title: titles[id] }; }); },
        openChat: function (id) { showView(null); setRail(false); wholeChat = true; openConversation(Number(id)); },
        setViewLevel: function (level) {
            setPref('view', level === 'detailed' ? 'detailed' : 'simple');
            applyViewLevel();
        },
        history: function (words) {
            showView(null);
            setRail(true);
            selectTab('history');
            historySearch.hidden = false;
            historySearch.value = String(words || '');
            setHistoryFilter('all');
        },
        shortcuts: showShortcuts,
        relabel: relabel,
        reviewing: function () { return reviewPanel.hidden ? 0 : reviewChangeId; },
        closeReview: resetReview,
        say: addMessage,
        afterLive: afterLiveChange,
        undoTogether: offerUndoTogether,
        previewEnd: function () { endPreviewQuietly(true); },
        published: function (what) { justPublished = what; justUndone = ''; },
        // The person's saved requests, read again and drawn in #saved-list, wherever that is.
        readSaved: function () { return api('/api/saved').then(renderSaved); }
    });

    if (liveFrame) {
        liveStart();
    }
}());
