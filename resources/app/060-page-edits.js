    /* In this part: Words edited on the page itself: sent, placed in the files, and the messages from the page. */
    // "2 edits on the page, not sent yet." with Review, while edits wait on the page.
    function renderEditsNote() {
        if (!editsNote) {
            return;
        }

        editsNote.textContent = '';
        editsNote.hidden = pageEdits === 0 || pageEditBusy;

        if (editsNote.hidden) {
            return;
        }

        editsNote.appendChild(el('span', 'edits-words', pageEdits === 1
            ? '1 edit on the page.'
            : pageEdits + ' edits on the page.'));
        var review = button('Review', 'quiet', function () {
            toPage('edits-review');
        });
        review.setAttribute('aria-label', pageEdits === 1 ? 'Review the edit made on the page' : 'Review the ' + pageEdits + ' edits made on the page');
        editsNote.appendChild(review);
    }

    if (editButton) {
        editButton.addEventListener('click', function () {
            if (waitingForPoint) {
                setPointing(false);
                toPage('pick-cancel');
            }

            if (view !== null) {
                showView(null);
            }

            toPage(editingOnPage ? 'edit-stop' : 'edit', { library: hasLibrary });

        });
    }

    // History at the top and Edit under the message box each show when they are on.
    var historyButton = document.getElementById('choice-history');

    function renderChoices() {
        if (historyButton) {
            historyButton.setAttribute('aria-pressed', String(view === 'list'));
        }

        if (editButton) {
            editButton.setAttribute('aria-pressed', String(view === null && editingOnPage));
        }
    }

    if (historyButton) {
        historyButton.addEventListener('click', function () {
            // Pressed again, it goes back to the chat: the same button opens and closes it.
            if (view === 'list') {
                showView(null);

                return;
            }

            if (editingOnPage) {
                toPage('edit-stop');
            }

            showView('list');
            selectTab('history');
            this.focus();
        });
    }

    // Only plain words of a size the server accepts, at most 30 edits.
    function cleanPageEdits(list) {
        if (Object.prototype.toString.call(list) !== '[object Array]') {
            return [];
        }

        return list.slice(0, 30).filter(function (item) {
            return item && typeof item.before === 'string' && typeof item.after === 'string'
                && item.before.length <= 2000 && item.after.length <= 2000;
        }).map(function (item) {
            var edit = { before: item.before, after: item.after };

            if (item.near && typeof item.near.before === 'string' && typeof item.near.after === 'string') {
                edit.near = { before: item.near.before.slice(-400), after: item.near.after.slice(0, 400) };
            }

            // The page says it is this product's own name or description. The server checks it.
            if (item.on && Number(item.on.product) > 0 && (item.on.field === 'name' || item.on.field === 'description')) {
                edit.on = { product: Number(item.on.product), field: item.on.field };
            }

            return edit;
        });
    }

    // The same words in several places that read alike: one question, then the edits are sent
    // again with the answer. `answer` gets a place's key, "all", or null for "Not now".
    function askWhichPlaces(edit, result, answer) {
        // The question is the next step, so the line that offers Review steps aside for it.
        editsNote.hidden = true;
        var places = (Object.prototype.toString.call(result.places) === '[object Array]' ? result.places : []).slice(0, 12);
        var node = el('section', 'card');
        var title = el('h2', 'card-title', '“' + editWords(edit.before, 40) + '” is in ' + places.length + ' places');
        title.tabIndex = -1;
        node.appendChild(title);
        node.appendChild(el('p', 'card-desc', 'They read the same, so say which to change to “' + editWords(edit.after, 60) + '”.'));
        var actions = el('div', 'card-actions stacked');

        function choice(label, tone, value) {
            actions.appendChild(button(label, tone, function () {
                node.remove();
                answer(value);
            }));
        }

        // The page being looked at first, and a few at a time. It is the likely answer and the
        // smaller change, so where it is known it is the main button.
        var named = places.slice().sort(function (a, b) { return Number(b.here === true) - Number(a.here === true); });
        var here = places.filter(function (place) { return place.here === true; }).length === 1 ? named.shift() : null;
        var several = places.length === 2 ? 'Change both' : 'Change all ' + places.length;

        // "visit.php" means little to most owners: "Visit (visit.php)" says which page it is.
        function name(place) {
            var label = String(place.label);
            var file = /^([a-z][\w-]*)\.(?:php|html?)(?:, line \d+)?$/i.exec(label);
            var words = file ? file[1].replace(/[-_]+/g, ' ') : '';
            var shown = file ? (words === 'index' ? 'Home page' : words.charAt(0).toUpperCase() + words.slice(1)) + ' (' + label + ')' : label;
            choice('Only ' + (place.here === true ? 'this page (' + label + ')' : shown), place === here ? 'primary' : '', String(place.key));
        }

        if (here) {
            name(here);
        }

        choice(several, here ? '' : 'primary', 'all');
        var first = here ? 3 : 4;
        named.slice(0, first).forEach(name);

        if (named.length > first) {
            var rest = button('Show the other ' + (named.length - first), 'quiet', function () {
                var last = actions.lastChild;
                rest.remove();
                named.slice(first).forEach(name);
                actions.appendChild(last);
                actions.children[5].focus();
            });
            actions.appendChild(rest);
        }

        choice('Not now', 'quiet', null);
        node.appendChild(actions);
        welcome.hidden = true;
        app.appendChild(node);
        scrollToEnd();
        title.focus({ preventScroll: true });
    }

    function editWords(text, max) {
        var words = String(text).replace(/\s+/g, ' ').trim();

        return words.length > max ? words.slice(0, max - 1) + '…' : words;
    }

    // Words written differently in the code, or in several places: Claude can find them. The
    // request is put in the message box, not sent.
    function offerToClaude(results, edits) {
        var forClaude = results.filter(function (r) { return r.status === 'many' || r.status === 'not_found'; });

        if (!aiSignedIn() || !forClaude.length) {
            return;
        }

        prompt.value = forClaude.map(function (r) {
            var edit = edits[r.index] || edits[0];

            return 'Change the text “' + editWords(edit.before, 300) + '” to “' + editWords(edit.after, 300) + '”.';
        }).join('\n') + '\nChange only this text.';
        fitPrompt();
        saveDraft();
        composerNote('Or send this to the AI: it can find words that are written differently in the code.');
    }

    // Review on the page: the edits go to the server, which finds where each is kept and makes
    // one waiting change from those it can place. The page is told which; the rest stay there.
    // `sent` is the page they were made on and the name the page gave to this sending.
    function sendPageEdits(list, sent) {
        placePageEdits(cleanPageEdits(list), sent);
    }

    function heldEdits() {
        try {
            var held = JSON.parse(recall('edits-held') || 'null');

            return held && typeof held === 'object' ? held : {};
        } catch (e) {
            return {};
        }
    }

    // What became of them goes to the page they were made on. While the frame shows another it is
    // kept for that page, in the tab's store, so that a reload of this one does not lose it.
    function answerEdits(sent, data) {
        data.batch = sent.batch;

        if (liveFrame && sent.from !== '' && liveNow !== sent.from) {
            var held = heldEdits();
            held[sent.from] = data;
            remember('edits-held', JSON.stringify(held));

            return;
        }

        toPage('page-edits-result', data);
    }

    function placePageEdits(edits, sent) {
        if (!edits.length || pageEditBusy) {
            answerEdits(sent, { results: [], error: pageEditBusy ? 'Edits are already being sent.' : 'There were no edits to send.' });

            return;
        }

        pageEditBusy = true;
        renderEditsNote();
        resetReview();
        showView(null);
        var said = edits.map(function (edit) {
            return '“' + editWords(edit.before, 70) + '” to “' + editWords(edit.after, 70) + '”';
        });
        var text = edits.length === 1
            ? 'Edited on the page: ' + said[0] + '.'
            : 'Edited ' + edits.length + ' parts of the page:\n' + said.map(function (line) { return '- ' + line; }).join('\n');
        var mine = addMessage('you', text, []);
        var live = addLive('Finding where these words are kept.');

        ensureConversation('Edits on the page').then(function (id) {
            return api('/api/page-edit', { method: 'POST', body: { conversation_id: id, edits: edits, context: currentContext() } });
        }).then(function (result) {
            pageEditBusy = false;
            var results = Object.prototype.toString.call(result.results) === '[object Array]' ? result.results : [];
            var open = result.status === 'choose' ? results.filter(function (r) { return r.status === 'choose' && edits[r.index]; })[0] : null;

            if (open) {
                live.stopClock();
                live.node.remove();
                mine.remove();
                toPage('page-edits-asked', {});
                askWhichPlaces(edits[open.index], open, function (place) {
                    if (place !== null) {
                        edits[open.index].place = place;
                        placePageEdits(edits, sent);

                        return;
                    }

                    answerEdits(sent, { results: edits.map(function (edit, index) {
                        return { index: index, status: 'many', message: index === open.index ? 'These words are in several places. Review it again to choose.' : 'Not reviewed yet.' };
                    }) });
                });

                return;
            }

            answerEdits(sent, { results: results.map(function (r) {
                return { index: Number(r.index), status: String(r.status || ''), message: String(r.message || '') };
            }) });
            var made = results.filter(function (r) { return r.status === 'made'; });
            var left = results.length - made.length;

            if (result.status === 'made') {
                var places = made.map(function (r) { return r.label && r.label !== r.path ? r.label : (viewLevel() === 'simple' ? plainFileName(r.path).replace(/^The /, 'the ') : r.path); }).filter(function (place, index, all) {
                    return all.indexOf(place) === index;
                });
                if (left || viewLevel() === 'detailed') {
                    live.finish((made.length === 1 ? 'Found this edit' : 'Found these ' + made.length + ' edits') + ' in '
                        + places.join(', ') + ', so I made one change without the AI. Nothing is live until you publish it.'
                        + (left ? ' ' + (left === 1 ? 'One edit' : left + ' edits') + ' could not be placed; '
                            + (left === 1 ? 'it stays' : 'they stay') + ' on the page with the reason.' : ''));
                } else {
                    // Every edit is in the draft below, as was and now: nothing to add in words.
                    live.stopClock();
                    live.node.remove();
                    mine.remove();
                }

                if (wantsAutoPreview() && !previewing) {
                    pendingPreview = result.change_id;
                }

                openReview(result.change_id, true);
                loadChanges();
                offerToClaude(results, edits);

                return;
            }

            live.stopClock();
            live.node.remove();
            var reasons = results.map(function (r) { return r.message; }).filter(function (why, index, all) {
                return why && all.indexOf(why) === index;
            });
            addNotice(edits.length === 1 ? 'That edit could not be placed' : 'These edits could not be placed',
                (reasons.length ? reasons.join(' ') + ' ' : '') + 'They stay on the page under “Your changes”, each with the reason.', 'warn');
            mine.remove();

            offerToClaude(results, edits);
        }).catch(function (error) {
            pageEditBusy = false;
            renderEditsNote();
            answerEdits(sent, { results: [], error: error.message });
            live.stopClock();
            live.node.remove();
            mine.remove();
            addNotice('The edits were not sent', error.message, 'warn');
        });
    }

    if (pointButton) {
        pointButton.addEventListener('click', function () {
            if (waitingForPoint) {
                setPointing(false);
                toPage('pick-cancel');

                return;
            }

            setPointing(true);
            toPage('pick');
        });
    }

    // Set while the page is asked for the part round what was pointed at, or inside it.
    var pickAgain = '';

    // Words pressed twice on the page, when nothing is in the way: a page that says so by itself
    // must not be able to close a review or throw away what is being typed. It opens a form and
    // no more; only the person can send it.
    function wordsPressed(data) {
        return data.twice === true && reviewPanel.hidden && !pointedSlot.querySelector('.rewrite-panel');
    }

    // What was pointed at, as the page describes it: every value checked and cut to size.
    function pickedData(data) {
        var part = partData(data.part);
        var rows = null;

        if (data.rows && typeof data.rows === 'object' && Array.isArray(data.rows.rows)) {
            rows = {
                kind: ['table', 'list'].indexOf(data.rows.kind) !== -1 ? data.rows.kind : 'part',
                part: partData(data.rows.part),
                rows: data.rows.rows.slice(0, 40).map(function (row) { return piecesData(row, 120); }).filter(function (row) { return row.length; })
            };
        }

        return {
            selector: String(data.selector || '').slice(0, 300),
            tag: String(data.tag || '').slice(0, 40),
            text: String(data.text || '').slice(0, 160),
            // All of its words, for "Rewrite with AI" (a paragraph can be longer than 160).
            words: String(data.words || data.text || '').slice(0, 2000),
            // Where it sits and how it looks now, so Claude can find the right rule.
            classes: String(data.classes || '').slice(0, 200),
            inside: String(data.inside || '').slice(0, 100),
            styles: String(data.styles || '').slice(0, 300),
            look: lookData(data.look),
            // A link's address and words, a picture's address and description, as the page has them.
            link: typeof data.link === 'string' ? data.link.slice(0, 2000) : '',
            linkWords: String(data.linkWords || '').slice(0, 300),
            picture: typeof data.picture === 'string' ? data.picture.slice(0, 2000) : '',
            alt: typeof data.alt === 'string' ? data.alt.slice(0, 300) : null,
            // The thing itself, and the card, line or row it is in, for tools.js.
            self: partData(data.self),
            part: part,
            partLook: part ? lookData(data.partLook) : null,
            rows: rows && rows.rows.length ? rows : null,
            wider: data.wider === true,
            narrower: data.narrower === true
        };
    }

    function piecesData(list, most) {
        return (Array.isArray(list) ? list.slice(0, most) : []).filter(function (one) {
            return one && typeof one.words === 'string';
        }).map(function (one) {
            return {
                kind: String(one.kind || 'Text').slice(0, 30), words: one.words.slice(0, 2000),
                at: typeof one.at === 'number' ? one.at : -1
            };
        });
    }

    function besideData(list) {
        return (Array.isArray(list) ? list : []).slice(0, 30).map(function (one) { return String(one).slice(0, 120); });
    }

    function partData(part) {
        function count(value, most) {
            return Math.max(0, Math.min(most, Math.floor(Number(value) || 0)));
        }

        if (!part || typeof part !== 'object' || typeof part.tag !== 'string' || typeof part.key !== 'string') {
            return null;
        }

        return {
            tag: part.tag.slice(0, 40),
            key: part.key.slice(0, 12000),
            words: String(part.words || '').slice(0, 600),
            pictures: (Array.isArray(part.pictures) ? part.pictures : []).slice(0, 20).map(function (one) { return String(one).slice(0, 2000); }),
            seen: Math.max(1, count(part.seen, 1000)),
            depth: count(part.depth, 50),
            texts: piecesData(part.texts, 61),
            links: (Array.isArray(part.links) ? part.links : []).slice(0, 21).filter(Boolean).map(function (one) {
                return { to: String(one.to || '').slice(0, 1000), words: String(one.words || '').slice(0, 120) };
            }),
            before: count(part.before, 500),
            after: count(part.after, 500),
            earlier: besideData(part.earlier),
            later: besideData(part.later),
            across: part.across === true
        };
    }

    onPageMessage = function (data) {
        // An answer one of the other scripts waits for goes to it.
        if (pageListeners[data.type]) {
            pageListeners[data.type].forEach(function (handler) { handler(data); });

            return;
        }

        if (data.type === 'page') {
            pageContext = {
                url: String(data.url || '').slice(0, 500),
                title: String(data.title || '').slice(0, 200),
                // What kind of page the site says it is ("a product page"), from its classes.
                kind: String(data.kind || '').slice(0, 80),
                // The language the page is written in, for Dictate.
                lang: String(data.lang || '').slice(0, 35),
                bodyClasses: String(data.bodyClasses || '').slice(0, 300)
            };
            renderContext();
            renderExamples();
            // The line over the message box depends on whose page this is.
            renderReviseChip();

            if (inDock && openFull) {
                openFull.href = (base || '') + '/?page=' + encodeURIComponent(pageContext.url.replace(/^[a-z]+:\/\/[^\/]*/i, '').split('#')[0]);
            } else if (liveFrame) {
                livePage(pageContext.url);
            }
            siteHooks.forEach(function (hook) {
                if (hook.onPage) {
                    hook.onPage(herePath());
                }
            });
        } else if (data.type === 'picked' && (waitingForPoint || pickAgain || wordsPressed(data))) {
            // Only an answer to a pick this frame asked for, or words the person pressed twice.
            // It is the website's own text: shown to the person and sent as a hint, never as
            // part of their words.
            var again = pickAgain;
            pickAgain = '';

            if (waitingForPoint) {
                setPointing(false);
            }

            pointedAt = pickedData(data);

            if (data.twice === true) {
                pointedAt.fix = 'words';
                showView(null);
            }

            renderContext();

            if (again) {
                // The focus stays on the button beside the chip.
                (pointedSlot.querySelector('.point-size button') || prompt).focus();
            } else if (data.twice !== true) {
                prompt.focus();
            }
        } else if (data.type === 'picture-chosen' && data.thing && data.file instanceof File) {
            // A picture on the page and the one to put in its place: made at once, then reviewed.
            // A file that is no picture is refused by the server, in words, where it was asked for.
            pointedAt = pickedData(data.thing);

            if (pointedAt.picture) {
                pointedAt.fix = 'swap';
                chosenPicture = data.file;
            }

            showView(null);
            renderContext();
        } else if (data.type === 'picture-library' && data.thing) {
            // "Use one already on the site", after pressing a picture in Edit.
            pointedAt = pickedData(data.thing);

            if (pointedAt.picture) {
                pointedAt.fix = 'library';
            }

            showView(null);
            renderContext();
        } else if (data.type === 'pick-cancelled') {
            setPointing(false);
        } else if (data.type === 'editing') {
            setEditing(data.on === true);
        } else if (data.type === 'edits-count') {
            pageEdits = Math.max(0, Math.min(30, Math.floor(Number(data.count) || 0)));
            renderEditsNote();
        } else if (data.type === 'page-edits') {
            sendPageEdits(data.edits, { from: liveNow, batch: String(data.batch || '').slice(0, 40) });
        } else if (data.type === 'page-check' && pageCheckWaiting) {
            var answer = pageCheckWaiting;
            pageCheckWaiting = null;
            answer({
                ok: data.ok === true,
                status: Number(data.status) || 0,
                problem: String(data.problem || '').slice(0, 120),
                page: typeof data.page === 'string' ? data.page.slice(0, 200) : '',
                checked: Number(data.checked) || 1
            });
        } else if (data.type === 'layout-state') {
            if (sideBySide) {
                sideBySide.checked = data.side === true;
                sideBySide.closest('label').hidden = data.fits !== true;
            }

            steady = data.steady === true;
            mostTall = Number(data.most) || 0;
            leastTall = Math.min(mostTall, Number(data.least) || 0);
            // Room for what can be checked under the first suggestions, or for no more than two of those.
            root.classList.toggle('roomy', (steady ? Number(data.high) || 0 : leastTall) >= 560);
            root.classList.toggle('tight', data.small === true || (steady && Number(data.high) < 500));
            root.classList.toggle('steady', steady);
            showPlace(String(data.at || ''), data.moves === true);
            showNow();
            showWork();
            measure();
        } else if (data.type === 'held') {
            // The window was taken hold of on the page's side: a press outside whatever menu is open.
            document.body.click();
        } else if (data.type === 'preview-state') {
            previewing = typeof data.change === 'number' ? data.change : 0;
            renderPreviewControls();

            // The page reloaded with a preview on (the site renders it): come back to the review
            // of that change, with the way back to the live page.
            if (previewing && reviewChangeId !== previewing) {
                resumeReview(previewing);
            }

            // "Preview on the site", from the full page, opened this page to show a change.
            if (typeof data.ask === 'number' && data.ask > 0) {
                showRequestedPreview(data.ask);
            }
        } else if (data.type === 'preview-step') {
            stepPreview(Number(data.change) || 0, data.to === 'back' ? 'back' : 'next');
        } else if (data.type === 'preview-ended') {
            previewing = 0;
            renderPreviewControls();
        } else if (data.type === 'reload-held') {
            reloadHeldBack();
        }
    };

