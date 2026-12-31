    /* In this part: What the person pointed at on the page, how it looks, and "Rewrite with AI". */
    /* ------------------------------------------------------- drawer controls -- */

    var pointButton = document.getElementById('point-button');
    // Edit on the page: the page itself becomes editable; edits wait there in "Your changes".
    var editButton = document.getElementById('edit-button');
    var editsNote = document.getElementById('edits-note');
    var editingOnPage = false;
    var pageEdits = 0;
    var pageEditBusy = false;
    // The part of the page the current request is about, framed on the page while Claude works.
    var workingOn = null;
    var openFull = document.getElementById('open-full');

    if (openFull) {
        openFull.href = (base || '') + '/';
    }

    function pagePath() {
        try {
            return new URL(pageContext.url).pathname;
        } catch (e) {
            return pageContext.url;
        }
    }

    // The page in a person's words: its title, or "the home page"; Detailed view adds the address.
    function fileNameOf(address) {
        var name = String(address || '').split(/[?#]/)[0].split('/').pop();

        try {
            return decodeURIComponent(name);
        } catch (e) {
            return name;
        }
    }

    // The box above the message box holds what goes with the request: the part of the page
    // pointed at, and the attached files. It shows only when there is one of them.
    function refreshChipsBox() {
        chipsBox.hidden = !pointedAt && !(typeof attachments !== 'undefined' && attachments.length);
    }

    // The small line at the top is for one thing: a draft is open, and nobody else can see it.
    // The chat has no name up there: its place is New chat, once there is something in the chat.
    function renderWhere() {
        if (!headerWhere) {
            return;
        }

        var draft = !view && typeof reviewChangeId !== 'undefined' && !!reviewChangeId && !reviewPanel.hidden;
        headerWhere.textContent = '';
        headerWhere.hidden = !draft;
        headerWhere.removeAttribute('title');
        // Still read out, and still the name of the view, on a chat with no draft open.
        // On the website the W stands there instead, and the draft has its name under its picture.
        headerTitle.classList.toggle('sr-only', !view && (!draft || inDock));
        headerNew.hidden = !!view || draft || !app.querySelector('.msg-user, .msg-assistant');

        if (draft) {
            var state = el('span', 'header-state', 'Private draft');
            state.id = 'header-state';
            headerWhere.appendChild(state);
            headerWhere.title = 'Visitors cannot see this draft until it is published.';
        }
    }

    // A message arrives from many places (typed, rejoined, read again): the chat itself is watched.
    if (headerNew && app) {
        new MutationObserver(renderWhere).observe(app, { childList: true });
    }

    // What is said under a reply (published, undone) comes later than the reply.
    if (inDock) {
        new MutationObserver(showNow).observe(app, { childList: true, subtree: true });
        new MutationObserver(showNow).observe(reviewPanel, { attributes: true, attributeFilter: ['hidden'] });
    }

    function renderContext() {
        renderWhere();

        pointedSlot.textContent = '';
        // The page keeps an outline round it, for as long as it is what the request is about.
        toPage('point-show', { on: !!(pointedAt && pointedAt.selector) });
        // Anything tried on the page for what was pointed at before goes.
        siteHooks.forEach(function (hook) {
            if (hook.onRepoint) {
                hook.onRepoint();
            }
        });

        if (pointedAt) {
            var described = pointedAt.picture ? 'the picture ' + fileNameOf(pointedAt.picture)
                : pointedAt.text
                    ? '“' + firstSentence(pointedAt.text, 80) + '”'
                    : (pointedAt.tag || 'an element');
            var chip = el('div', 'picked-chip pointed');
            var words = el('span', 'picked-words');
            words.appendChild(el('span', 'picked-text', 'Pointing at ' + described));
            // The element in a developer's words: its tag, first classes, and the part of the
            // page it is in. Claude gets the same, with its colours and sizes.
            var detail = (pointedAt.tag || '') + (pointedAt.classes ? '.' + pointedAt.classes.split(' ').slice(0, 2).join('.') : '')
                + (pointedAt.inside ? ' in ' + pointedAt.inside : '');

            if (detail) {
                var detailNode = el('span', 'picked-detail detail-only', detail);
                detailNode.title = pointedAt.styles || '';
                words.appendChild(detailNode);
            }

            chip.appendChild(words);

            if (pointedAt.selector) {
                var selector = pointedAt.selector;
                var copySelector = button('Copy selector', 'quiet', function () {
                    copyText(selector).then(function () {
                        copySelector.classList.remove('copy-failed');
                        copied(copySelector, 'Copied');
                        window.setTimeout(function () { relabel(copySelector, 'Copy selector'); }, 2000);
                    }).catch(function () {
                        copySelector.classList.add('copy-failed');
                        relabel(copySelector, 'Could not copy');
                    });
                }, 'copy');
                copySelector.classList.add('detail-only', 'copy-selector');
                copySelector.title = selector;
                copySelector.setAttribute('aria-label', 'Copy the selector ' + selector);
                chip.appendChild(copySelector);
            }

            // New words for it, written by the AI: offered as an edit on the page, reviewed
            // like any other change. Only for words, not for a picture or an empty box.
            var rewriteAction = null;

            if (pointedAt.words && pointedAt.words.length >= 3 && /[A-Za-zÀ-ɏ]/.test(pointedAt.words) && !pointedAt.picture) {
                var rewriteWords = pointedAt.words;
                rewriteAction = button('Rewrite with AI', '', function () {
                    var open = pointedSlot.querySelector('.rewrite-panel');

                    if (open) {
                        open.querySelector('button').focus();

                        return;
                    }

                    // It sits behind More, which is closed by now: Cancel goes back to More.
                    pointedSlot.appendChild(rewritePanel(rewriteWords, pointedSlot.querySelector('.chip-more') || rewriteAction));
                }, 'ai');
                rewriteAction.setAttribute('aria-label', 'Rewrite “' + firstSentence(rewriteWords, 60) + '” with the AI');
            }

            var remove = el('button', 'chip-remove');
            remove.type = 'button';
            remove.setAttribute('aria-label', 'Remove the part of the page you pointed at');
            remove.title = 'Remove';
            remove.appendChild(icon('close'));
            remove.addEventListener('click', function () {
                pointedAt = null;
                renderContext();
                prompt.focus();
            });
            chip.appendChild(remove);
            var row = el('div', 'point-row');
            row.appendChild(chip);
            pointedSlot.appendChild(row);

            // On the same row, one button: the part round it, or, once that was pressed, back to
            // what was pointed at first. Going out further still is the first line behind More.
            var expandMore = null;
            var sizeButton = function (words, way, picture) {
                return button(words, 'quiet', function () {
                    pickAgain = way;
                    toPage('pick-' + way);
                }, picture);
            };

            if (pointedAt.wider || pointedAt.narrower) {
                var sizes = el('div', 'point-size');
                var expand = pointedAt.wider ? sizeButton('Expand selection', 'wider', 'bigger') : null;
                sizes.appendChild(pointedAt.narrower ? sizeButton('Back to original', 'narrower', 'smaller') : expand);
                expandMore = pointedAt.narrower ? expand : null;
                row.appendChild(sizes);
            }

            // tools.js lists what can be done with it without the AI, in one list.
            siteHooks.forEach(function (hook) {
                if (hook.onPointed) {
                    hook.onPointed(pointedAt, pointedSlot, rewriteAction, expandMore);
                }
            });
        }

        refreshChipsBox();
    }

    /*
     * How what was pointed at looks now, and the selectors for it, as the page worked them out.
     * The page's own word for it: each value is checked here and again by the server.
     */
    function lookData(look) {
        if (!look || typeof look !== 'object') {
            return null;
        }

        var colour = function (value) { return /^#[0-9a-f]{6}$/.test(value) ? value : ''; };
        var list = function (value) { return Object.prototype.toString.call(value) === '[object Array]' ? value : []; };
        var space = function (value) { return Math.max(0, Math.min(400, Math.round(Number(value) || 0))); };
        var scopes = list(look.scopes).slice(0, 3).filter(function (one) {
            return one && ['page', 'site', 'alike'].indexOf(one.kind) !== -1 && typeof one.selector === 'string' && one.selector;
        }).map(function (one) {
            return { kind: one.kind, selector: one.selector.slice(0, 600), count: Math.max(1, Math.min(999, Math.floor(Number(one.count) || 1))) };
        });

        return scopes.length ? {
            scopes: scopes,
            sheets: list(look.sheets).slice(0, 40).filter(function (one) { return typeof one === 'string' && one.charAt(0) === '/'; }),
            color: colour(look.color),
            background: colour(look.background),
            behind: colour(look.behind),
            size: Math.max(0, Math.min(400, Math.round(Number(look.size) || 0))),
            bold: look.bold === true,
            align: ['left', 'center', 'right'].indexOf(look.align) !== -1 ? look.align : '',
            inside: [0, 1, 2, 3].map(function (side) { return space(list(look.inside)[side]); }),
            above: space(look.above),
            below: space(look.below),
            corner: space(look.corner)
        } : null;
    }

    /*
     * "Rewrite with AI": how the words should change (shorter, clearer, friendlier, or in the
     * person's own words), then the AI writes new words and nothing else. Its words come back
     * beside the old ones with "Use these words", which makes an edit on the page: the same
     * review as any change, and nothing is live until it is published.
     */
    var REWRITE_STYLES = [
        ['Shorter', 'Make it shorter, keeping what it says.'],
        ['Clearer', 'Make it clearer and easier to read.'],
        ['Friendlier', 'Make it warmer and friendlier.'],
        ['More formal', 'Make it more formal and professional.'],
        ['Fix spelling', 'Fix the spelling, grammar and punctuation only.']
    ];

    function rewritePanel(words, opener) {
        var panel = el('div', 'rewrite-panel');
        panel.setAttribute('role', 'group');
        panel.setAttribute('aria-label', 'Rewrite with AI');
        panel.appendChild(el('p', 'field-label', 'How should the words change?'));
        var row = el('div', 'rewrite-styles');

        function go(how) {
            panel.remove();
            runRewrite(words, how);
        }

        REWRITE_STYLES.forEach(function (style) {
            var choice = button(style[0], '', function () { go(style[1]); });
            choice.classList.add('rewrite-style');
            row.appendChild(choice);
        });
        panel.appendChild(row);
        var own = el('form', 'rewrite-own');
        own.noValidate = true;
        var label = el('label', 'sr-only', 'Or say how');
        label.setAttribute('for', 'rewrite-how');
        var input = el('input', 'text-input');
        input.id = 'rewrite-how';
        input.placeholder = 'Or say how, in your own words';
        input.maxLength = 300;
        var send = button('Rewrite', 'primary');
        send.type = 'submit';
        own.appendChild(label);
        own.appendChild(input);
        own.appendChild(send);
        own.addEventListener('submit', function (event) {
            event.preventDefault();

            if (input.value.trim().length < 2) {
                input.focus();

                return;
            }

            go(input.value.trim());
        });
        panel.appendChild(own);
        panel.appendChild(button('Cancel', 'quiet', function () {
            panel.remove();
            opener.focus();
        }));
        window.setTimeout(function () { row.querySelector('button').focus(); }, 0);

        return panel;
    }

    // The new words from the AI's answer: between "WORDS:" and "END", or null.
    function rewriteOf(text) {
        var match = /WORDS:\s*\n([\s\S]*?)\n\s*END\b/.exec(String(text || ''));

        if (!match) {
            return null;
        }

        var words = match[1].replace(/^\s*["“]|["”]\s*$/g, '').trim();

        return words ? { words: words, note: String(text).slice(match.index + match[0].length).trim() } : null;
    }

    function runRewrite(words, how) {
        if (!aiSignedIn()) {
            composerNote('The AI is not signed in here, so it cannot write new words.', true);

            return;
        }

        var context = currentContext();
        context.mode = 'rewrite';
        context.words = words;
        resetReview();
        var mine = addMessage('you', 'Rewrite “' + firstSentence(words, 80) + '”: ' + how, []);
        pointedAt = null;
        renderContext();
        var live = addLive('Writing new words.');

        ensureConversation('Rewrite: ' + how).then(function (id) {
            return runTurn({ conversation_id: id, phase: 'plan', prompt: how, context: context }, live, function () {
                usedToday++;
                renderRequestsLeft();
            });
        }).then(function (result) {
            var found = result.status === 'complete' ? rewriteOf(result.text) : null;

            if (!found) {
                live.finish(readable(result.text) || result.reason || 'The AI did not write new words.');
                live.node.appendChild(el('p', 'quiet-outcome', 'Nothing was changed. Try again, or ask in your own words.'));

                return;
            }

            live.finish(found.note || 'Here are the new words. Nothing changes until you use them and publish.');
            live.node.appendChild(rewriteResult(words, found.words, how));
            scrollToEnd();
        }).catch(function (error) {
            live.stopClock();
            live.node.remove();
            mine.remove();
            addNotice('The words were not rewritten', error.message, '', retryCannotHelp(error.message) ? null : function () {
                runRewrite(words, how);
            });
        });
    }

    function rewriteResult(before, after, how) {
        var box = el('div', 'rewrite-result');
        var pair = el('div', 'rewrite-pair');
        var was = el('p', 'rewrite-before');
        was.appendChild(el('span', 'rewrite-tag', 'Now'));
        was.appendChild(document.createTextNode(before));
        var now = el('p', 'rewrite-after');
        now.appendChild(el('span', 'rewrite-tag', 'New'));
        now.appendChild(document.createTextNode(after));
        pair.appendChild(was);
        pair.appendChild(now);
        box.appendChild(pair);
        var status = el('p', 'field-note');
        status.setAttribute('role', 'status');
        var actions = el('div', 'card-actions');
        var use = button('Use these words', 'primary', function () {
            use.disabled = true;
            setText(status, 'Finding where these words are kept…');
            ensureConversation('Rewrite').then(function (id) {
                return api('/api/page-edit', { method: 'POST', body: { conversation_id: id, edits: [{ before: before, after: after }], context: currentContext() } });
            }).then(function (result) {
                var first = (result.results || [])[0] || {};

                if (result.status !== 'made') {
                    use.disabled = false;
                    setText(status, first.message || 'These words could not be placed. Ask the AI to make the change instead.');

                    return;
                }

                actions.hidden = true;
                setText(status, 'Made a change from them' + (first.label || first.path ? ', in ' + (first.label || first.path) : '')
                    + ', without the AI. Nothing is live until you publish it.');

                if (wantsAutoPreview() && !previewing) {
                    pendingPreview = result.change_id;
                }

                openReview(result.change_id, true);
                loadChanges();
            }).catch(function (error) {
                use.disabled = false;
                setText(status, error.message);
            });
        }, 'check');
        actions.appendChild(use);
        actions.appendChild(button('Write them again', '', function () {
            runRewrite(before, how);
        }, 'refresh'));
        var copy = button('Copy', 'quiet', function () {
            copyText(after).then(function () { copied(copy, 'Copied'); }, function () {});
        }, 'copy');
        actions.appendChild(copy);
        box.appendChild(actions);
        box.appendChild(status);

        return box;
    }

    function setPointing(on) {
        waitingForPoint = on;

        if (pointButton) {
            var words = on ? 'Cancel pointing' : 'Point at the page';
            pointButton.setAttribute('aria-pressed', on ? 'true' : 'false');
            pointButton.setAttribute('aria-label', words);
            pointButton.title = words;
        }
    }

    // Esc inside the drawer also stops pointing (the page has its own Cancel).
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && waitingForPoint) {
            event.preventDefault();
            setPointing(false);
            toPage('pick-cancel');
        }
    });

    function setEditing(on) {
        editingOnPage = on;

        if (editButton) {
            editButton.title = on ? 'Stop editing the page' : 'Change words and pictures on the page';
            renderChoices();
        }
    }

