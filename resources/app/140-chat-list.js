    /* In this part: The list of conversations: search, rename, pin and archive. */
    /* ------------------------------------------------------ requests, history -- */

    var titles = {};
    // The page each conversation began on, by conversation id, for History.
    var pages = {};
    var conversationList = [];
    var search = document.getElementById('conversation-search');

    // How many drafts wait in a conversation. The answer that lists the changes says it for
    // every conversation (`waiting`, by conversation), and is read again after every Publish,
    // Discard and Undo: History counts its drafts from that answer and the chat list counts
    // from it too, so the two cannot disagree. The number that came with the chat list is as old
    // as the last time that list was read, so it is used only until the changes are read, or
    // with a server that does not send the counts.
    // drafts-in-chat-rule: start
    function draftsIn(conversation, waiting) {
        if (!waiting || typeof waiting !== 'object') {
            return Number(conversation.waiting || 0);
        }

        return Number(waiting[conversation.id] || 0);
    }
    // drafts-in-chat-rule: end

    // Which conversations hold a draft, as one word: the chat list is drawn again only when
    // this changes, so a list somebody is renaming in or reading is not rebuilt under them.
    var draftsDrawn = '';

    function draftsMark() {
        return conversationList.map(function (c) {
            return c.id + ':' + draftsIn(c, draftsByChat);
        }).join(',');
    }

    // When this browser last saw each conversation's newest reply (the server's time), so the
    // list can mark a reply nobody here has read. The first visit counts everything as seen.
    var seenReplies = {};

    function markSeen() {
        var stored = null;

        try {
            stored = JSON.parse(window.localStorage.getItem('wgl-seen') || 'null');
        } catch (e) {
            stored = null;
        }

        var first = !stored || typeof stored !== 'object';
        var kept = {};

        conversationList.forEach(function (c) {
            var reply = Number(c.last_reply_at || 0);
            // A conversation this browser has not listed before (started on another device)
            // starts as seen; one listed here before counts every reply since.
            var before = first || !Object.prototype.hasOwnProperty.call(stored, c.id) ? reply : Number(stored[c.id] || 0);
            kept[c.id] = c.id === conversationId ? Math.max(before, reply) : before;
        });

        seenReplies = kept;

        try {
            window.localStorage.setItem('wgl-seen', JSON.stringify(kept));
        } catch (e) { /* not kept: every reply counts as seen next time */ }
    }

    function loadConversations() {
        return api('/api/conversations').then(function (data) {
            conversationList = data.conversations || [];
            listLeft = Number(data.carry_on) || 0;
            conversationList.forEach(function (c) {
                titles[c.id] = c.title;
                pages[c.id] = c.page ? { path: c.page, title: c.page_title || '' } : null;
            });
            markSeen();
            renderChanges();
            renderConversations();
            setTitle();
        });
    }

    // Which heading a conversation goes under, by the day it was last used.
    function dayGroup(seconds) {
        if (!seconds) {
            return 'Earlier';
        }

        var now = new Date();
        var today = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
        var at = seconds * 1000;

        if (at >= today) {
            return 'Today';
        }

        if (at >= today - 86400000) {
            return 'Yesterday';
        }

        return at >= today - 6 * 86400000 ? 'Previous 7 days' : 'Earlier';
    }

    var showArchived = document.getElementById('show-archived');
    // The row whose options are open, and the one being renamed.
    var optionsOpen = 0;
    var renaming = 0;

    if (showArchived) {
        showArchived.addEventListener('change', renderConversations);
    }

    // Rename, pin or archive. The list is drawn again from the answer, so it is what the
    // server holds.
    function updateConversation(id, changes) {
        return api('/api/conversations/' + id, { method: 'POST', body: changes }).then(function (data) {
            var saved = data.conversation;

            conversationList = conversationList.map(function (c) { return c.id === saved.id ? Object.assign({}, c, saved) : c; });
            titles[saved.id] = saved.title;
            renderConversations();
            setTitle();

            return saved;
        });
    }

    function conversationOptions(conversation) {
        var box = el('div', 'row-options');
        box.id = 'row-options-' + conversation.id;
        var pinned = Number(conversation.pinned) === 1;
        var archived = !!conversation.archived_at;
        var note = el('p', 'field-note row-note');
        note.setAttribute('role', 'status');

        function act(label, iconName, changes, done) {
            return button(label, 'quiet', function (event) {
                event.currentTarget.disabled = true;
                updateConversation(conversation.id, changes).then(function () {
                    if (done) {
                        done();
                    }
                }).catch(function (error) {
                    setText(note, error.message);
                });
            }, iconName);
        }

        box.appendChild(button('Rename', 'quiet', function () {
            renaming = conversation.id;
            optionsOpen = 0;
            renderConversations();
            var field = document.getElementById('rename-' + conversation.id);

            if (field) {
                field.focus();
                field.select();
            }
        }, 'spell'));
        box.appendChild(act(pinned ? 'Unpin' : 'Pin to the top', 'pin', { pinned: !pinned }));

        // On the site: one press goes to the page the conversation began on, drawer open.
        if (beside() && conversation.page && conversation.page !== herePath()) {
            var go = button('Open its page', 'quiet', function () {
                opening(go);
                wholeChat = true;
                openConversation(conversation.id);
                toPage('open-page', { path: conversation.page });
            }, 'external');
            go.classList.add('open-its-page');
            go.setAttribute('aria-label', 'Open ' + (conversation.page_title || conversation.page) + ', where this conversation began');
            box.appendChild(go);
        }
        box.appendChild(act(archived ? 'Bring back' : 'Archive', archived ? 'restore' : 'archive', { archived: !archived }, function () {
            optionsOpen = 0;
            renderConversations();
        }));
        box.appendChild(note);

        return box;
    }

    function renameForm(conversation) {
        var form = el('form', 'rename-form');
        form.noValidate = true;
        var label = el('label', 'sr-only', 'New name for this conversation');
        label.setAttribute('for', 'rename-' + conversation.id);
        var field = el('input', 'text-input');
        field.id = 'rename-' + conversation.id;
        field.type = 'text';
        field.maxLength = 200;
        field.value = conversation.title || '';
        field.setAttribute('aria-describedby', 'rename-note-' + conversation.id);
        var note = el('p', 'field-note', 'Enter saves, Esc cancels.');
        note.id = 'rename-note-' + conversation.id;
        var row = el('div', 'rename-row');
        var save = button('Save', 'btn-secondary');
        save.type = 'submit';
        row.appendChild(save);
        row.appendChild(button('Cancel', 'quiet', function () {
            renaming = 0;
            renderConversations();
        }));
        form.appendChild(label);
        form.appendChild(field);
        form.appendChild(note);
        form.appendChild(row);
        field.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                renaming = 0;
                renderConversations();
            }
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (!field.value.trim()) {
                field.setAttribute('aria-invalid', 'true');
                note.className = 'field-note st-err';
                setText(note, 'Give the conversation a name.');
                field.focus();

                return;
            }

            save.disabled = true;
            updateConversation(conversation.id, { title: field.value }).then(function () {
                renaming = 0;
                renderConversations();
            }).catch(function (error) {
                save.disabled = false;
                note.className = 'field-note st-err';
                setText(note, error.message);
            });
        });

        return form;
    }

    function renderConversations() {
        var list = document.getElementById('conversations');
        var empty = document.getElementById('conversations-empty');
        var query = search.value.trim().toLowerCase();
        // Archived ones show while searching, or when asked for.
        var wantArchived = !!(showArchived && showArchived.checked);
        var archivedCount = conversationList.filter(function (c) { return !!c.archived_at; }).length;
        var items = conversationList.filter(function (c) {
            if (c.archived_at && !wantArchived && !query) {
                return false;
            }

            // The page it was asked on counts too: "rooms" finds the conversation begun on Rooms.
            return !query || [c.title, c.page, c.page_title].join(' ').toLowerCase().indexOf(query) !== -1;
        });
        // A conversation with a change waiting for review first, then pinned, then by last use,
        // archived at the end: the same order after a change here as after a reload.
        var waitingHere = function (c) { return !c.archived_at && draftsIn(c, draftsByChat) > 0; };
        var rank = function (c) { return c.archived_at ? 3 : waitingHere(c) ? 0 : (Number(c.pinned) === 1 ? 1 : 2); };
        items.sort(function (a, b) {
            return rank(a) - rank(b) || (b.updated_at || b.created_at || 0) - (a.updated_at || a.created_at || 0);
        });
        var group = null;

        if (showArchived) {
            showArchived.closest('label').hidden = archivedCount === 0 && !showArchived.checked;
            setText(showArchived.nextElementSibling, 'Show archived conversations (' + archivedCount + ')');
        }

        draftsDrawn = draftsMark();
        list.textContent = '';
        empty.hidden = items.length > 0;
        setText(empty, conversationList.length ? (query ? 'No conversation matches “' + search.value.trim() + '”. ' : 'Every conversation is archived.') : 'No conversations yet.');

        // Nothing matches the search: one press clears it.
        if (query && !items.length) {
            var clearSearch = button('Clear the search', 'link-btn', function () {
                search.value = '';
                renderConversations();
                search.focus();
            });
            clearSearch.className = 'link-btn clear-search';
            empty.appendChild(clearSearch);
        }

        items.forEach(function (conversation) {
            var stamp = conversation.updated_at || conversation.created_at;
            var name = conversation.archived_at ? 'Archived' : waitingHere(conversation) ? 'With a draft'
                : Number(conversation.pinned) === 1 ? 'Pinned' : dayGroup(stamp);

            if (name !== group) {
                group = name;
                list.appendChild(el('h3', 'group-label', name));
            }

            var wrap = el('div', 'list-row');

            if (renaming === conversation.id) {
                wrap.appendChild(renameForm(conversation));
                list.appendChild(wrap);

                return;
            }

            var row = el('button', 'list-item');
            row.type = 'button';
            row.appendChild(el('span', 'list-item-title', conversation.title || 'Request ' + conversation.id));
            var meta = el('span', 'list-item-meta');
            meta.appendChild(timeNode(stamp, name === 'Today' || name === 'Yesterday' ? shortTime(stamp) : when(stamp)));

            // Under the Pinned heading the word would say it twice.
            if (Number(conversation.pinned) === 1 && !conversation.archived_at && name !== 'Pinned') {
                meta.appendChild(el('span', null, 'Pinned'));
            }

            if (conversation.id === conversationId) {
                meta.appendChild(el('span', 'st-accent', 'Open now'));
            } else if (Number(conversation.last_reply_at || 0) > Number(seenReplies[conversation.id] || 0)) {
                meta.appendChild(el('span', 'st-accent new-reply', 'New reply'));
            }

            // A change in it waits for review. Under its own heading that is said already; an
            // archived one found by a search still says so.
            if (draftsIn(conversation, draftsByChat) > 0 && name !== 'With a draft') {
                meta.appendChild(el('span', 'st-warn waiting-mark', 'Draft'));
            }

            // The page it began on, so "the footer one" is easy to find again: its title in
            // Simple view, its address in Detailed.
            if (conversation.page) {
                var where = el('span', 'list-item-page', 'on ' + (viewLevel() === 'detailed' || !conversation.page_title
                    ? conversation.page : conversation.page_title));
                where.title = conversation.page;
                meta.appendChild(where);
            }

            row.appendChild(meta);
            row.setAttribute('aria-current', String(conversation.id === conversationId));
            row.addEventListener('click', function () {
                setRail(false);
                wholeChat = true;
                openConversation(conversation.id);
            });
            wrap.appendChild(row);

            var more = el('button', 'icon-btn row-more');
            more.type = 'button';
            more.setAttribute('aria-label', 'Options for ' + (conversation.title || 'this conversation'));
            more.setAttribute('aria-expanded', String(optionsOpen === conversation.id));
            more.setAttribute('aria-controls', 'row-options-' + conversation.id);
            more.appendChild(icon('more'));
            more.addEventListener('click', function () {
                optionsOpen = optionsOpen === conversation.id ? 0 : conversation.id;
                renderConversations();
                var again = list.querySelector('[aria-controls="row-options-' + conversation.id + '"]');

                if (again) {
                    again.focus();
                }
            });
            wrap.appendChild(more);
            list.appendChild(wrap);

            if (optionsOpen === conversation.id) {
                list.appendChild(conversationOptions(conversation));
            }
        });
    }

    search.addEventListener('input', renderConversations);

    /*
     * 0.4: a change's timers in History: when it publishes or undoes itself, a trial, a timer
     * that did not run, and a change handed to the owner.
     */
    function timerLines(change) {
        var lines = [];

        if (change.status === 'proposed' && change.publish_at) {
            lines.push(el('span', 'history-meta st-ok timer-line', 'Publishes by itself ' + fullWhen(change.publish_at)));
        }

        if (change.status === 'applied' && change.undo_at) {
            lines.push(el('span', 'history-meta st-warn timer-line', (Number(change.trial) ? 'On trial: undoes itself ' : 'Undoes itself ')
                + fullWhen(change.undo_at) + ' unless you keep it'));
        }

        if (change.schedule_error) {
            lines.push(el('span', 'history-meta st-err timer-line', String(change.schedule_error)));
        }

        if (change.status === 'proposed' && change.handed_to) {
            lines.push(el('span', 'history-meta timer-line', Number(change.mine)
                ? 'Handed to the owner to publish'
                : (change.asked_by || 'Someone') + ' handed this to you to publish'));
        }

        return lines;
    }

