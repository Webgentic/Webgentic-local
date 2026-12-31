    /* In this part: The text fix: words changed with no AI, and the choice when they are in several places. */
    // The text fix: the server looks for the words; one place makes a change at once. A few
    // places (up to six) are listed so the person picks one, or all, still without Claude.
    function fixText(text, fix) {
        var context = currentContext();
        textFixBusy = true;
        prompt.value = '';
        saveDraft();
        fitPrompt();
        composerNote('');
        resetReview();
        var mine = addMessage('you', text, []);
        var live = addLive('Looking for those words in the site’s files.');
        var conversationId = null;

        function done() {
            textFixBusy = false;
            refreshSend();
        }

        function send(place) {
            var body = { conversation_id: conversationId, find: fix.find, replace: fix.replace, context: context };

            if (place) {
                body.place = place;
            } else if (fix.everywhere) {
                body.place = 'all';
            }

            return api('/api/text-fix', { method: 'POST', body: body });
        }

        function made(result, words) {
            pointedAt = null;
            renderContext();

            if (wantsAutoPreview() && !previewing) {
                pendingPreview = result.change_id;
            }

            openReview(result.change_id, true);
            loadChanges();

            return words;
        }

        function giveBack(heading, message) {
            mine.remove();
            prompt.value = text;
            saveDraft();
            fitPrompt();
            addNotice(heading, message, 'warn');
        }

        ensureConversation(text).then(function (id) {
            conversationId = id;

            return send(null);
        }).then(function (result) {
            done();

            if (result.status === 'made' && (fix.everywhere || result.places_changed > 1 || result.pages_changed)) {
                var pagesWord = result.pages_changed ? ' (' + (result.page_labels || []).slice(0, 3).join(', ')
                    + ((result.page_labels || []).length > 3 ? ' and more' : '') + ')' : '';
                live.finish(made(result, 'Changed ' + (result.places_changed === 1 ? 'the one place' : 'all ' + result.places_changed + ' places')
                    + ' those words appear' + pagesWord + ', without the AI. Nothing is live until you publish it.'));

                return;
            }

            if (result.status === 'made') {
                // Typed with other capitals or quotes: say how the site writes them.
                var writtenAs = result.written_as ? 'The site writes it “' + String(result.written_as).replace(/\s+/g, ' ') + '”. ' : '';
                live.finish(made(result, viewLevel() === 'detailed'
                    ? writtenAs + 'Found those words in one place, ' + result.path + ', so I made this change without the AI. '
                        + 'Nothing is live until you publish it.'
                    : writtenAs + 'Found ' + (plainPlace(result.path) === 'this page' ? 'on ' : 'in ')
                        + (plainPlace(result.path) || String(result.path).split('/').pop()) + '. Not live until you publish.'));

                return;
            }

            live.stopClock();
            live.node.remove();

            if (result.status === 'many' && result.places && result.places.length) {
                choosePlace(result, fix, text, mine, context, {
                    send: send,
                    made: made,
                    giveBack: giveBack,
                });

                return;
            }

            // Too many places to list one by one: offer them all at once, or the AI.
            if (result.status === 'many' && result.everywhere_count > 1) {
                changeAllCard(result, fix, text, mine, context, { send: send, made: made });

                return;
            }

            if (aiSignedIn()) {
                // Many places, or written differently in the code: Claude finds the right one.
                mine.remove();
                prompt.value = text;
                askClaude(text, result.nothing_to_search
                    ? 'There are no template files here for a text fix to search, so the AI was asked.'
                    : (result.message || '') + ' The AI was asked to change the right one.', context);

                return;
            }

            giveBack('Those words were not changed', (result.message || '') + (result.status === 'many'
                ? ' The AI could find the right one, but it is not signed in here.'
                : ' The AI is not signed in here, so it cannot look further.'));
        }).catch(function (error) {
            done();
            live.stopClock();
            live.node.remove();
            giveBack('Those words were not changed', error.message);
        });
    }

    // Words found in a few places: each place as the page reads it (the words around them),
    // with the file and line in Detailed view, and one press to change it. Nothing is made
    // until a place is picked.
    var PLACE_KINDS = {
        title: 'The browser tab title', h1: 'A heading', h2: 'A heading', h3: 'A heading', h4: 'A heading',
        h5: 'A heading', h6: 'A heading', a: 'A link', button: 'A button', li: 'A list item', p: 'A paragraph',
        label: 'A label', th: 'A table heading', td: 'A table cell', figcaption: 'A caption', option: 'A choice in a list',
        translation: 'A translation'
    };

    // The header and footer in plain words, for Simple view: a person knows those parts of the
    // page, and that they show on every page. Any other file keeps its name.
    function plainPlace(path) {
        var name = String(path || '').split('/').pop().toLowerCase();
        // On a plain site the file of the page you are on has the page's own address.
        var here = herePath();
        var hereFile = here ? (/\/$/.test(here) ? here.slice(1) + 'index.php' : here.slice(1)) : '';

        if (hereFile && String(path) === hereFile) {
            return 'this page';
        }

        if (/^header[.-]/.test(name)) {
            return 'the header, on every page';
        }

        if (/^footer[.-]/.test(name)) {
            return 'the footer, on every page';
        }

        if (/^sidebar[.-]/.test(name)) {
            return 'the sidebar';
        }

        return '';
    }

    function choosePlace(result, fix, text, mine, context, how) {
        welcome.hidden = true;
        // The pointer that started this is used up: the card's buttons are the way on.
        pointedAt = null;
        renderContext();
        var card = el('section', 'card fix-places');
        card.setAttribute('aria-labelledby', 'fix-places-title-' + (++choosePlace.count));
        var title = el('h2', 'card-title');
        title.id = 'fix-places-title-' + choosePlace.count;
        title.tabIndex = -1;
        title.appendChild(icon('file'));
        title.appendChild(el('span', null, 'Those words are in ' + result.places.length + ' places. Which one should change?'));
        card.appendChild(title);
        var list = el('ol', 'fix-place-list');
        var buttons = [];
        var status = el('p', 'field-note');
        status.setAttribute('role', 'status');

        function busy(on) {
            buttons.forEach(function (node) { node.disabled = on; });
        }

        function pick(place, row, label) {
            busy(true);
            setText(status, 'Making the change…');
            textFixBusy = true;
            refreshSend();
            how.send(place).then(function (answer) {
                textFixBusy = false;
                refreshSend();

                if (answer.status !== 'made') {
                    busy(false);
                    setText(status, answer.message || 'Those words were not changed.');

                    return;
                }

                list.querySelectorAll('li').forEach(function (item) {
                    item.classList.toggle('picked', place === 'all' ? !item.classList.contains('in-code') : item === row);
                });
                buttons.forEach(function (node) { node.hidden = true; });
                setText(status, how.made(answer, label + ' Made without the AI. Nothing is live until you publish it.'));
            }).catch(function (error) {
                textFixBusy = false;
                refreshSend();
                busy(false);
                setText(status, error.message);
            });
        }

        // The place on the page you are looking at first; the rest in file order.
        result.places = result.places.slice().sort(function (a, b) {
            return (plainPlace(b.path) === 'this page' ? 1 : 0) - (plainPlace(a.path) === 'this page' ? 1 : 0);
        });

        result.places.forEach(function (place, index) {
            var row = el('li', 'fix-place');
            var words = el('p', 'fix-place-words');

            if (place.before) {
                words.appendChild(document.createTextNode(place.before + ' '));
            }

            words.appendChild(el('mark', null, fix.find));

            if (place.after) {
                // No space before a comma or full stop that follows the words.
                words.appendChild(document.createTextNode((/^[,.;:!?)]/.test(place.after) ? '' : ' ') + place.after));
            }

            row.appendChild(words);

            // Inside a tag or code: a link's address or a setting, not words on the page.
            if (place.code) {
                row.classList.add('in-code');
                row.appendChild(el('span', 'fix-place-where st-warn', place.tag === 'translation'
                    ? 'The words a translation is looked up by, not words a visitor reads'
                    : 'In the page’s code (a link or a setting), not words a visitor reads'));
            }

            var file = place.tag === 'content' ? String(place.label || 'a page') : String(place.path).split('/').pop();
            var kind = PLACE_KINDS[place.tag] || '';
            // The tab title lives in the header file but is not in the visible header.
            var plain = plainPlace(place.path);
            var whereWords = place.tag === 'content' ? 'In the ' + file
                : place.tag === 'title' && /^the header/.test(plain) ? kind + ', on every page'
                : plain === 'this page' ? (kind ? kind + ', on this page' : 'On this page')
                : (kind ? kind + ', in ' : 'In ') + (plain || file);
            row.appendChild(el('span', 'fix-place-where simple-only', whereWords));
            row.appendChild(el('span', 'fix-place-where detail-only', place.tag === 'content' ? 'In the ' + file + ' (' + place.path + ')' : place.path + ', line ' + place.line));
            var change = button('Change this one', '', function () {
                pick({ path: place.path, n: place.n }, row, 'Changed place ' + (index + 1) + ' (' + file + ').');
            }, 'spell');
            change.setAttribute('aria-label', 'Change place ' + (index + 1) + ': ' + (place.before ? place.before + ' ' : '') + fix.find
                + (place.after ? ' ' + place.after : '') + ', in ' + file);
            buttons.push(change);
            row.appendChild(change);
            list.appendChild(row);
        });

        card.appendChild(list);
        var actions = el('div', 'card-actions');
        // "All" means every place a visitor reads; a place inside the code is changed only by name.
        var onPage = result.places.filter(function (place) { return !place.code; }).length;

        if (onPage > 1) {
            var allWords = onPage === result.places.length ? 'Change all ' + onPage : 'Change the ' + onPage + ' on the page';
            var all = button(allWords, '', function () {
                pick('all', null, 'Changed ' + onPage + ' places.');
            });
            buttons.push(all);
            actions.appendChild(all);
        }

        if (aiSignedIn()) {
            var ask = button('Let the AI choose', '', function () {
                card.remove();
                mine.remove();
                prompt.value = text;
                askClaude(text, (result.message || '') + ' The AI was asked to change the right one.', context);
            });
            buttons.push(ask);
            actions.appendChild(ask);
        }

        card.appendChild(actions);
        card.appendChild(status);
        app.appendChild(card);
        scrollToEnd();
        // Focus the question, not a button, so no place looks chosen already.
        title.focus({ preventScroll: true });
    }

    choosePlace.count = 0;

    // Words in more places than can be listed: one card that says how many, and changes them
    // all without the AI, or lets the AI decide.
    function changeAllCard(result, fix, text, mine, context, how) {
        welcome.hidden = true;
        pointedAt = null;
        renderContext();
        var card = el('section', 'card fix-places');
        var title = el('h2', 'card-title');
        title.id = 'fix-all-title-' + (++choosePlace.count);
        title.tabIndex = -1;
        card.setAttribute('aria-labelledby', title.id);
        title.appendChild(icon('file'));
        title.appendChild(el('span', null, 'Those words are in ' + result.everywhere_count + ' places a visitor reads. Change them all?'));
        card.appendChild(title);
        card.appendChild(el('p', 'field-note', (fix.replace ? 'Every one becomes “' + fix.replace + '”' : 'Every one is removed') + ', as one change waiting for your review. '
            + 'Places inside the page’s code, such as a link’s address, are left alone.'));
        var status = el('p', 'field-note');
        status.setAttribute('role', 'status');
        var actions = el('div', 'card-actions');
        var all = button('Change all ' + result.everywhere_count, 'primary', function () {
            all.disabled = true;
            setText(status, 'Making the change…');
            how.send('all').then(function (answer) {
                if (answer.status !== 'made') {
                    all.disabled = false;
                    setText(status, answer.message || 'Those words were not changed.');

                    return;
                }

                actions.hidden = true;
                setText(status, how.made(answer, 'Changed ' + answer.places_changed + ' places, without the AI. Nothing is live until you publish it.'));
            }).catch(function (error) {
                all.disabled = false;
                setText(status, error.message);
            });
        }, 'spell');
        actions.appendChild(all);

        if (aiSignedIn()) {
            actions.appendChild(button('Let the AI choose', '', function () {
                card.remove();
                mine.remove();
                prompt.value = text;
                askClaude(text, (result.message || '') + ' The AI was asked to change the right ones.', context);
            }));
        }

        card.appendChild(actions);
        card.appendChild(status);
        app.appendChild(card);
        scrollToEnd();
        title.focus({ preventScroll: true });
    }

