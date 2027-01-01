    /* In this part: Side by side with the page. After a publish or an undo: the site's cache, the page reloaded, and
       words typed but not sent kept safe. */
    /* -------------------------------------------------------------- side by side -- */

    var sideBySide = document.getElementById('side-by-side');

    if (sideBySide) {
        sideBySide.addEventListener('change', function () {
            toPage('layout', { side: sideBySide.checked });
        });
    }

    // WordPress keeps pictures a page can use again.
    var hasLibrary = false;

    // The picture chosen on the page, until the form that sends it has it.
    var chosenPicture = null;

    // What is sent with a request: the page and what was pointed at, if anything.
    function currentContext() {
        // How Claude should write: plain English for Simple view, a developer's words for Detailed.
        if (!pageContext && !pointedAt) {
            return { detail: viewLevel() };
        }

        return {
            detail: viewLevel(),
            url: pageContext ? pageContext.url : '',
            title: pageContext ? pageContext.title : '',
            kind: pageContext ? pageContext.kind || '' : '',
            body_classes: pageContext ? pageContext.bodyClasses || '' : '',
            element: pointedAt
        };
    }

    // After a publish or an undo: reload the website's page so the change shows, or offer to.
    // `block` is the line under the reply; its buttons all look the same.
    /*
     * After a publish or an undo, the page the drawer is open on is fetched again by the page
     * itself (same origin, the person's own session) and only the answer comes back: whether it
     * loaded, its status code, and which error page it showed. Outside the drawer there is no
     * page to ask, so the check is skipped.
     */
    var pageCheckWaiting = null;

    function checkPage() {
        if (!beside()) {
            return Promise.resolve(null);
        }

        return new Promise(function (resolve) {
            var timer = window.setTimeout(function () {
                pageCheckWaiting = null;
                resolve(null);
            }, 15000);

            pageCheckWaiting = function (result) {
                window.clearTimeout(timer);
                resolve(result);
            };
            // The owner's extra pages go with it: paths on this site, checked by the page itself.
            toPage('check-page', { paths: checkPaths.slice(0, 5) });
        });
    }

    // A publish is answered before the site's cache is cleared: what those commands did, once
    // the last of them has finished. A minute at most; a slow shop goes on without the page, and
    // is told that it is not known yet, never that it went well.
    function cacheDone(commands) {
        var waited = (commands || []).filter(function (c) { return c.waiting; });

        if (!waited.length) {
            return Promise.resolve(commands || []);
        }

        var until = Date.now() + 60000;

        return new Promise(function (resolve) {
            function end(state) {
                resolve(waited.map(function (c) {
                    var failed = state && (state.failed || []).indexOf(c.command) !== -1;

                    return { command: c.command, ran: true, exit: failed ? 1 : 0, unknown: !failed && (!state || state.busy) };
                }));
            }

            function look() {
                api('/api/site/cache').then(function (state) {
                    if (!state.busy || Date.now() > until) {
                        end(state);

                        return;
                    }

                    window.setTimeout(look, 400);
                }, function () { end(null); });
            }

            look();
        });
    }

    // What the platform's cache commands did, in a sentence, or '' when there were none.
    function cacheWords(commands) {
        commands = commands || [];

        if (!commands.length) {
            return '';
        }

        var failed = commands.filter(function (c) { return c.ran && c.exit !== 0; });
        var notRun = commands.filter(function (c) { return !c.ran; });

        if (failed.length) {
            return 'Clearing the site cache did not work, so the page may show the old version for a while. Settings has a Clear the site cache button.';
        }

        if (notRun.length) {
            return 'The site cache could not be cleared from here. If the page looks old, run this on the server: ' + notRun[0].command;
        }

        if (commands.some(function (c) { return c.unknown; })) {
            return 'The site cache is still being cleared, so the page may show the old version for a few more minutes.';
        }

        return 'The site cache was cleared.';
    }

    /*
     * The end of a publish or an undo: say what happened to the cache, check that the page still
     * loads, and only then reload it. A page that now shows an error is not reloaded: the Undo
     * button is the way back, and the person sees why.
     */
    // `stays`, when given, is called if the page does not load again after all.
    function afterLiveChange(block, result, kind, stays) {
        // Only drafts were made: no page reads differently, so there is nothing to load again.
        if (kind === 'publish' && result.drafts && result.drafts.only) {
            if (stays) {
                stays();
            }

            return;
        }

        // One line, which says what is happening now. It is live already, and Undo is there.
        var checking = el('p', 'reassure live-line', 'Clearing the site cache, so everyone sees it.');
        checking.setAttribute('role', 'status');
        block.appendChild(checking);

        cacheDone(result.platform_commands).then(function (commands) {
            var words = cacheWords(commands);

            // Only a cache that could not be cleared is news: the person has something to do.
            if (words && words !== 'The site cache was cleared.') {
                block.insertBefore(el('p', 'reassure cache-line', words), checking);
            }

            setText(checking, checkPaths.length ? 'Checking that this page and ' + checkPaths.length
                + (checkPaths.length === 1 ? ' other page' : ' other pages') + ' still load.' : 'Checking that this page still loads.');

            return checkPage();
        }).then(function (answer) {
            if (answer && !answer.ok) {
                checking.remove();
                var warn = el('div', 'check-line failed page-broken');
                warn.setAttribute('role', 'alert');
                warn.appendChild(icon('alert'));
                var body = el('div', 'check-body');
                body.appendChild(el('span', 'st-err', (answer.page ? 'The page ' + answer.page : 'This page') + ' now shows an error'
                    + (answer.status >= 400 ? ' (' + answer.status + ')' : '') + '.'));
                body.appendChild(el('span', 'check-text', kind === 'publish'
                    ? 'Undo puts the files back as they were. ' + (answer.problem ? 'The page says: ' + answer.problem + '.' : '')
                    : 'It was put back as it was before the change; the error may come from something else. '
                        + (answer.problem ? 'The page says: ' + answer.problem + '.' : '')));
                warn.appendChild(body);
                block.insertBefore(warn, block.firstChild);

                var undo = block.querySelector('.card-actions button');

                if (undo && kind === 'publish') {
                    undo.className = 'btn-primary';
                    undo.focus();
                }

                var actions = block.querySelector('.card-actions') || block.appendChild(el('div', 'card-actions'));
                actions.appendChild(button('Reload the page', '', function () { toPage('reload'); }, 'refresh'));

                if (stays) {
                    stays();
                }

                return;
            }

            if (answer && answer.ok) {
                checking.classList.add('page-ok');
                setText(checking, answer.checked > 1
                    ? 'This page and ' + (answer.checked - 1) + (answer.checked === 2 ? ' other page' : ' other pages') + ' still load.'
                    : 'This page still loads.');
            } else {
                checking.remove();
            }

            showOnPage(block, stays);
        });
    }

    // The change published last in this drawer: { id, title, page }.
    var justPublished = null;
    // What the last Undo in this drawer did, in words.
    var justUndone = '';

    // Back after Undo reloaded the page: what it did.
    function sayUndone() {
        var words = recall('undone');
        remember('undone', null);

        if (words) {
            addMessage('agent', words);
            showBack();
            scrollToEnd();
        }
    }

    function showOnPage(block, stays) {
        var actions = block.querySelector('.card-actions');

        if (!actions) {
            actions = el('div', 'card-actions');
            block.appendChild(actions);
        }

        if (!beside()) {
            if (siteUrl) {
                var view = el('a', 'btn-secondary');
                view.appendChild(icon('external'));
                view.appendChild(el('span', null, 'View the site'));
                view.href = siteUrl;
                view.target = '_blank';
                view.rel = 'noopener';
                actions.appendChild(view);
            }

            return;
        }

        reloadOrOffer(block, function () {
            // The full page has its own reload button, over the website.
            if (inDock) {
                actions.appendChild(button('Reload the page', '', function () { toPage('reload'); }, 'refresh'));
            }

            if (stays) {
                stays();
            }
        });
    }

    // wgl:reload:start
    // The fields somebody has been in are kept in fieldsSeen (set beside api). A search box is left
    // out: nothing is lost with it.
    var WORD_FIELDS = 'textarea, input:not([type="checkbox"]):not([type="radio"]):not([type="search"]):not([type="file"])';

    function fieldSeen(field) {
        return fieldsSeen.filter(function (one) { return one.field === field; })[0];
    }

    document.addEventListener('focusin', function (event) {
        var field = event.target;
        var one = fieldSeen(field);

        if (one && !one.typed) {
            one.was = field.value;
        } else if (!one && field.matches && field.matches(WORD_FIELDS)) {
            fieldsSeen = fieldsSeen.filter(function (kept) { return kept.field.isConnected; });
            fieldsSeen.push({ field: field, was: field.value, typed: false });
        }
    });

    document.addEventListener('input', function (event) {
        var one = fieldSeen(event.target);

        if (one) {
            one.typed = true;
        }
    });

    // Whether these words were sent: a text of the request is them. The same letters inside another
    // sentence or a number are not the field. The message box needs no more: halfWritten() counts
    // what it holds now.
    function sentHolds(sent, words) {
        if (sent && typeof sent === 'object') {
            return Object.keys(sent).some(function (key) { return sentHolds(sent[key], words); });
        }

        return typeof sent === 'string' && sent.trim() === words;
    }

    // Every request of the drawer passes here (api): words the server took are not half written,
    // and the page does not reload under a Publish or an Undo.
    function followed(path, options, answer) {
        if (options.method === 'POST' && /\/(?:approve|revert|undo-since|restore)$/.test(path)) {
            var answered = function () { changesOut--; };
            changesOut++;
            answer.then(answered, answered);
        }

        return answer.then(function (data) {
            fieldsSeen.forEach(function (one) {
                if (options.body !== undefined && one.typed && sentHolds(options.body, one.field.value.trim())) {
                    one.was = one.field.value;
                    one.typed = false;
                }
            });

            return data;
        });
    }

    // Words typed and not sent or saved yet: the message box, "Add a job", the field being filled
    // in, and any field of a form that was typed in and left.
    function halfWritten() {
        var job = document.querySelector('#todo-body textarea');
        var field = document.activeElement;
        var typed = field && field.matches('textarea, input:not([type="checkbox"]):not([type="radio"])') ? field.value : '';

        var left = fieldsSeen.some(function (one) {
            return one.typed && one.field.isConnected && one.field.value !== one.was && one.field.value.trim() !== '';
        });

        return [prompt.value, job ? job.value : '', typed, left ? 'a form' : ''].join('');
    }

    function reloadsNow() {
        return changesOut === 0 && pageReloadsItself({
            inDock: inDock,
            words: halfWritten(),
            reviewing: !reviewPanel.hidden,
            running: !!turnRunning,
            editing: editingOnPage,
            files: attachments.length > 0
        });
    }

    // What to do when the page answers that it did not reload: set as the drawer asks for it.
    var onHeldBack = null;

    // A form on the website's own page was filled in: only the person decides to lose that.
    function reloadHeldBack() {
        if (onHeldBack) {
            onHeldBack();
            onHeldBack = null;
        }
    }

    function reloadOrOffer(block, offer) {
        // On the full page only the website is loaded again, and this message stays where it is.
        if (!inDock) {
            offer();

            if (!editingOnPage && changesOut === 0) {
                onHeldBack = function () {
                    composerNote('You have typed in a form on the page, so it was not reloaded. Reload it with the button above it.');
                };
                toPage('reload', { auto: true });
            }

            return;
        }

        if (!reloadsNow()) {
            offer();

            return;
        }

        var said = block.querySelector('.live-line') || block.appendChild(el('p', 'reassure live-line', ''));
        var before = said.textContent;
        setText(said, (before + ' Reloading it to show the change.').trim());

        window.setTimeout(function () {
            // Asked again: a report may have been opened, or a word typed, since the line was read.
            if (!reloadsNow()) {
                setText(said, before);
                offer();

                return;
            }

            // The reload closes this message: what was published, with its Undo, comes back after it.
            if (justPublished) {
                remember('published', JSON.stringify(justPublished));
            }

            if (justUndone) {
                remember('undone', justUndone);
            }

            onHeldBack = function () {
                remember('published', null);
                remember('undone', null);
                setText(said, (before + ' You have typed in a form on this page, so it was not reloaded.').trim());
                offer();
            };
            toPage('reload', { auto: true });
        }, 1200);
    }
    // wgl:reload:end

