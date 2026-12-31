/*
 * Webgentic Local: things done in fewer presses. Changing words, a link, a picture or how
 * something looks by pointing at it, reviewing several waiting changes together, the to do
 * list, and Find (Ctrl+K).
 *
 * Plain ES5, no build step. Every word that came from the server or the page goes in with
 * textContent (through el), never as markup. A link or a picture becomes a change waiting for
 * review, like any other; only the Publish button in the list of waiting changes publishes, and
 * only the ones the person ticked.
 */
(function () {
    'use strict';

    var W = window.WebgenticLocal;

    if (!W) {
        return;
    }

    var el = W.el;
    var btn = W.button;
    var nextId = 0;

    function fileOf(address) {
        var name = String(address || '').split(/[?#]/)[0].split('/').pop();

        try {
            return decodeURIComponent(name);
        } catch (e) {
            return name;
        }
    }

    function short(text, max) {
        text = String(text || '').replace(/\s+/g, ' ').trim();

        return text.length > max ? text.slice(0, max - 1).replace(/\s+\S*$/, '') + '…' : text;
    }

    // A labelled field. Returns { row, input }.
    function field(words, tag, type) {
        var id = 'hand-' + (++nextId);
        var row = el('div', 'hand-field');
        var label = el('label', 'field-label', words);
        var input = el(tag || 'input', 'text-input');
        label.setAttribute('for', id);
        input.id = id;

        if (type) {
            input.type = type;
        }

        row.appendChild(label);
        row.appendChild(input);

        return { row: row, input: input };
    }

    /* ------------------------------------------------- a link, a picture -- */

    /*
     * A small form under what was pointed at. ask(place) makes the change and answers with what
     * the server said; forAI is the request to use when it cannot be done without the AI.
     */
    function handForm(title, opener, fields, ask, forAI, how) {
        how = how || {};
        var form = el('form', 'rewrite-panel hand-panel');
        form.noValidate = true;
        form.setAttribute('aria-label', title);
        fields.forEach(function (one) { form.appendChild(one); });
        var status = el('p', 'field-note hand-status');
        status.setAttribute('role', 'status');
        var row = el('div', 'card-actions');
        var go = btn(how.go || 'Make the change', 'primary');
        go.type = 'submit';
        // Where pressing one of the things shown is the answer.
        go.hidden = how.noGo === true;

        function close() {
            form.remove();
            hold(false);

            if (how.closed) {
                how.closed();
            }

            opener.focus();
        }

        // While it is open, words pressed twice on the page do not start another.
        function hold(on) {
            var at = W.pointed();

            if (at && at.selector) {
                W.toPage('point-show', { on: true, hold: on });
            }
        }

        hold(true);
        var cancel = btn('Cancel', 'quiet', close);
        row.appendChild(go);
        row.appendChild(cancel);
        form.appendChild(row);
        form.appendChild(status);

        function run(place) {
            go.disabled = true;
            W.setText(status, 'Finding where it is kept…');
            ask(place, function (words) { W.setText(status, words); }).then(function (result) {
                go.disabled = false;

                if (!result) {
                    return;
                }

                if (result.status === 'made') {
                    W.unpoint();
                    W.openMade(result.change_id);

                    return;
                }

                status.textContent = '';

                if (result.status === 'many') {
                    status.appendChild(el('span', null, result.count === 1 ? 'Is this the one?' : 'It is in ' + result.count + ' places. Which one?'));
                    var list = el('div', 'hand-places');
                    result.places.forEach(function (one) {
                        var pick = btn(one.path.split('/').pop() + ', line ' + one.line + (one.words ? ': “' + short(one.words, 40) + '”' : ''), 'quiet', function () {
                            run({ path: one.path, n: one.n });
                        });
                        pick.title = one.path;
                        list.appendChild(pick);
                    });

                    if (result.count > 1) {
                        list.appendChild(btn(result.count === 2 ? 'Change both' : 'Change all ' + result.count, 'quiet', function () { run('all'); }));
                    }

                    status.appendChild(list);

                    return;
                }

                status.appendChild(el('span', null, result.message || 'That could not be done here.'));

                if (how.instead) {
                    var other = btn(how.instead.words, '', function () { run(how.instead.place); });
                    other.classList.add('hand-ai');
                    status.appendChild(other);
                }

                if (!forAI) {
                    return;
                }

                var ai = btn('Ask the AI to do it', '', function () {
                    W.unpoint();
                    W.prefill(forAI());
                }, 'ai');
                ai.classList.add('hand-ai');
                status.appendChild(ai);
                status.scrollIntoView({ block: 'nearest' });
            }).catch(function (error) {
                go.disabled = false;
                W.setText(status, error.message);
            });
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            run(null);
        });
        // What was said about the last try is not about what is typed now.
        form.addEventListener('input', function () {
            if (!go.disabled) {
                W.setText(status, '');
            }
        });
        form.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close();
            }
        });

        return form;
    }

    function linkForm(thing, opener) {
        var name = thing.linkWords ? '“' + short(thing.linkWords, 40) + '”' : 'this link';
        var to = field('Where should ' + name + ' go?');
        to.input.value = thing.link;
        to.input.spellcheck = false;
        to.input.autocapitalize = 'off';
        to.input.setAttribute('inputmode', 'url');
        var help = el('p', 'field-note', 'A page of this site such as /contact, a web address, an email address or a phone number.');
        help.id = to.input.id + '-help';
        to.input.setAttribute('aria-describedby', help.id);

        var form = handForm('Change where the link goes', opener, [to.row, help], function (place) {
            return W.ensureConversation('Link ' + name).then(function (id) {
                return W.api('/api/link', { method: 'POST', body: {
                    conversation_id: id, href: thing.link, words: thing.linkWords, to: to.input.value, place: place, context: W.context()
                } });
            });
        }, function () {
            return 'Change the link ' + name + ' (it goes to ' + thing.link + ' now) so it goes to ' + to.input.value.trim() + '. Change only this link.';
        });
        window.setTimeout(function () { to.input.focus(); to.input.select(); }, 0);

        return form;
    }

    // One file to the server in pieces, the way the message box sends attachments. Resolves with
    // the upload's id.
    function upload(file, say) {
        return W.api('/api/uploads', { method: 'POST', body: { name: file.name, size: file.size, type: file.type || '' } }).then(function (begun) {
            var size = begun.piece_bytes || 1048576;

            function piece(offset) {
                if (offset >= file.size) {
                    return Promise.resolve(begun.upload_id);
                }

                say('Sending the picture, ' + Math.round(offset / file.size * 100) + '%');
                var data = new FormData();
                data.append('piece', file.slice(offset, offset + size), 'piece');

                return fetch(W.base + '/api/uploads/' + encodeURIComponent(begun.upload_id) + '/piece?offset=' + offset, {
                    method: 'POST', credentials: 'same-origin', headers: { 'X-WGL-CSRF': W.csrf(), Accept: 'application/json' }, body: data
                }).then(function (response) {
                    return response.json().catch(function () { return {}; }).then(function (answer) {
                        if (!response.ok) {
                            throw new Error(answer.message || 'The picture could not be sent. Try again.');
                        }

                        if (answer.status === 'refused' || (answer.refused && answer.refused.length)) {
                            throw new Error((answer.refused && answer.refused[0] && answer.refused[0].reason) || 'That file could not be used. Choose a JPEG, PNG, WebP or GIF picture.');
                        }

                        return piece(offset + size);
                    });
                });
            }

            return piece(0);
        });
    }

    function megabytes(bytes) {
        return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    /*
     * A photo straight from a phone, at a size for a web page: at most 2,000 pixels wide.
     * Resolves with the file to send, which is the one chosen when that is small already.
     */
    var PHOTO_WIDE = 2000;

    function webSize(file) {
        if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size < 400 * 1024 || file.size > 40 * 1048576) {
            return Promise.resolve(file);
        }

        return new Promise(function (resolve) {
            var reader = new FileReader();
            var img = new Image();
            reader.onerror = img.onerror = function () { resolve(file); };
            reader.onload = function () { img.src = reader.result; };
            img.onload = function () {
                var width = Math.min(PHOTO_WIDE, img.naturalWidth);
                var canvas = document.createElement('canvas');
                var kind = file.type === 'image/jpeg' ? 'image/jpeg' : 'image/webp';
                canvas.width = width;
                canvas.height = Math.max(1, Math.round(img.naturalHeight * width / img.naturalWidth));

                try {
                    canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                    canvas.toBlob(function (blob) {
                        resolve(blob && blob.type === kind && blob.size < file.size * 0.9
                            ? new File([blob], file.name.replace(/\.[^.]*$/, '') + (kind === 'image/jpeg' ? '.jpg' : '.webp'), { type: kind }) : file);
                    }, kind, 0.85);
                } catch (e) {
                    resolve(file);
                }
            };
            reader.readAsDataURL(file);
        });
    }

    /*
     * The shelf of pictures the website has already. say(words) tells how it goes; choose(one) is
     * called with the picture pressed. Returns { nodes, find, start }: what to show, its search box, and what fills it.
     */
    function pictureShelf(say, choose) {
        var find = field('Find by name', 'input', 'search');
        find.input.maxLength = 100;
        var shelf = el('div', 'picture-shelf');
        shelf.setAttribute('role', 'group');
        shelf.setAttribute('aria-label', 'Pictures on your site');
        var more = btn('Show more', 'quiet', function () { load(next, true); });
        more.hidden = true;
        var asked = 0;
        // Where the media library goes on: some of what it has cannot be used and is not shown.
        var next = 0;

        // onward: Show more was pressed, so the focus goes on to the new ones.
        function load(from, onward) {
            var mine = ++asked;
            say(from ? 'Looking for more…' : 'Looking at the pictures on your site…');
            W.api('/api/pictures?from=' + from + '&word=' + encodeURIComponent(find.input.value.trim())).then(function (data) {
                if (mine !== asked) {
                    return;
                }

                if (!from) {
                    shelf.textContent = '';
                }

                var had = shelf.children.length;
                next = data.next;

                data.items.forEach(function (one) {
                    var node = el('button', 'picture-choice');
                    node.type = 'button';
                    node.title = one.name;
                    node.setAttribute('aria-label', 'Use ' + (one.alt ? one.alt + ', ' : '') + one.name);

                    if (one.small) {
                        var small = el('img');
                        small.src = one.small;
                        small.alt = '';
                        node.appendChild(small);
                    }

                    node.appendChild(el('span', null, one.name));
                    node.addEventListener('click', function () {
                        choose(one);
                    });
                    shelf.appendChild(node);
                });
                more.hidden = !data.more;

                // None of these can be used: on to the next ones.
                if (data.more && shelf.children.length === had) {
                    load(next, onward);

                    return;
                }

                say(shelf.children.length ? '' : (find.input.value.trim() ? 'No picture has that in its name.' : 'There are no pictures in the media library yet.'));

                // From the last one before them, on to the new ones.
                if (onward && shelf.children[had]) {
                    shelf.children[had].focus();
                }
            }, function (error) {
                if (mine === asked) {
                    say(error.message);
                }
            });
        }

        var wait = 0;
        find.input.addEventListener('input', function () {
            window.clearTimeout(wait);
            wait = window.setTimeout(function () { load(0); }, 300);
        });

        return { nodes: [find.row, shelf, more], find: find.input, start: function () { load(0); } };
    }

    // The pictures the website has already: press one, and it is the change.
    function libraryForm(thing, opener) {
        var name = fileOf(thing.picture);
        var chosen = 0;
        var shelf = pictureShelf(function (words) {
            W.setText(form.querySelector('.hand-status'), words);
        }, function (one) {
            chosen = one.id;
            form.requestSubmit();
        });

        var form = handForm('Use a picture already on the site', opener, shelf.nodes, function (place, say) {
            if (!chosen) {
                say('Press the picture to use.');
                shelf.find.focus();

                return Promise.resolve(null);
            }

            say('Making the change…');

            return W.ensureConversation('Picture ' + name).then(function (id) {
                return W.api('/api/picture', { method: 'POST', body: {
                    conversation_id: id, src: thing.picture, media_id: chosen, alt: null, place: place, context: W.context()
                } });
            });
        }, null, { noGo: true });

        shelf.start();
        window.setTimeout(function () { shelf.find.focus(); }, 0);

        return form;
    }

    function pictureForm(thing, opener) {
        var name = fileOf(thing.picture);
        var file = field('New picture. Choose one, or drop or paste it here.', 'input', 'file');
        file.input.accept = 'image/jpeg,image/png,image/webp,image/gif';
        var shown = el('img', 'hand-preview');
        shown.alt = '';
        shown.hidden = true;
        var lightened = el('p', 'field-note picture-note');
        lightened.setAttribute('role', 'status');
        lightened.hidden = true;
        // The picture as it will be sent, once it is a size for the web.
        var ready = null;
        file.input.addEventListener('change', function () {
            var chosen = file.input.files && file.input.files[0];
            shown.hidden = true;
            lightened.hidden = true;
            ready = null;

            if (!chosen) {
                return;
            }

            ready = webSize(chosen);
            ready.then(function (small) {
                if (!(file.input.files && file.input.files[0] === chosen)) {
                    return;
                }

                if (small !== chosen) {
                    W.setText(lightened, 'Made lighter for the web: ' + megabytes(chosen.size) + ' is now ' + megabytes(small.size) + '.');
                    lightened.hidden = false;
                }

                if (small.size < 8 * 1048576) {
                    var reader = new FileReader();
                    reader.onload = function () {
                        shown.src = reader.result;
                        shown.hidden = false;
                    };
                    reader.readAsDataURL(small);
                }
            });
        });
        var alt = field('Its description, for people who cannot see it');
        alt.input.value = thing.alt || '';
        alt.input.maxLength = 300;
        alt.input.placeholder = 'For example: the front of the house in spring';
        var sent = null;

        var form = handForm('Replace the picture', opener, [file.row, shown, lightened, alt.row], function (place, say) {
            var chosen = file.input.files && file.input.files[0];
            var words = alt.input.value.trim();
            var newWords = words !== (thing.alt || '') ? words : null;

            if (!chosen && newWords === null) {
                say('Choose a new picture, or write its description.');
                (thing.fix ? alt : file).input.focus();

                return Promise.resolve(null);
            }

            // Asked again for one of several places: the picture is on the server already.
            var up = !chosen ? Promise.resolve('')
                : sent && sent.file === chosen ? Promise.resolve(sent.id)
                    : (ready || Promise.resolve(chosen)).then(function (small) { return upload(small, say); })
                        .then(function (id) { sent = { file: chosen, id: id }; return id; });

            return up.then(function (uploadId) {
                say('Finding where it is kept…');

                return W.ensureConversation('Picture ' + name).then(function (id) {
                    return W.api('/api/picture', { method: 'POST', body: {
                        conversation_id: id, src: thing.picture, upload_id: uploadId, alt: newWords, place: place, context: W.context()
                    } });
                });
            });
        }, function () {
            var words = alt.input.value.trim();

            return file.input.files && file.input.files.length
                ? 'Replace the picture ' + name + ' with the one I have attached.' + (words ? ' Describe it as “' + words + '”.' : '')
                : 'Give the picture ' + name + ' the description “' + words + '”.';
        });

        // Dropped or pasted: the same as choosing it.
        function take(data) {
            var one = Array.prototype.filter.call((data && data.files) || [], function (item) { return /^image\/(jpeg|png|webp|gif)$/.test(item.type); })[0];

            if (!one) {
                return false;
            }

            var box = new DataTransfer();
            box.items.add(one);
            file.input.files = box.files;
            file.input.dispatchEvent(new Event('change'));

            return true;
        }

        form.addEventListener('paste', function (event) {
            if (take(event.clipboardData)) {
                event.preventDefault();
            }
        });
        form.addEventListener('dragover', function (event) {
            if (Array.prototype.indexOf.call(event.dataTransfer.types || [], 'Files') !== -1) {
                event.preventDefault();
                event.stopPropagation();
                form.classList.add('drop-here');
            }
        });
        ['dragleave', 'drop'].forEach(function (type) {
            form.addEventListener(type, function (event) {
                form.classList.remove('drop-here');

                if (type === 'drop' && Array.prototype.indexOf.call(event.dataTransfer.types || [], 'Files') !== -1) {
                    event.preventDefault();
                    event.stopPropagation();

                    if (!take(event.dataTransfer)) {
                        W.setText(form.querySelector('.hand-status'), 'Drop a JPEG, PNG, WebP or GIF picture.');
                    }
                }
            });
        });
        window.setTimeout(function () { (thing.fix ? alt : file).input.focus(); }, 0);

        return form;
    }

    // New words for what was pointed at. The server finds where they are kept, as it does for
    // words edited on the page.
    function wordsForm(thing, opener) {
        var now = thing.words;
        var words = field('New words', 'textarea');
        words.input.value = now;
        words.input.rows = Math.min(6, Math.max(2, Math.ceil(now.length / 44)));
        words.input.maxLength = 2000;
        words.input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                form.requestSubmit();
            }
        });

        // A card, a list or a table: all of its words in one form.
        var fields = [words.row];

        if (thing.rows) {
            var all = btn('Change all the words in this ' + (thing.rows.kind === 'part' ? 'box' : thing.rows.kind), 'quiet', function () {
                form.parentNode.replaceChild(rowsForm(thing, opener), form);
            });
            all.classList.add('hand-all');
            fields.push(all);
        }

        var form = handForm('Change the words', opener, fields, function (place, say) {
            var after = words.input.value.replace(/\s+/g, ' ').trim();

            if (after === now || after === '') {
                say(after === '' ? 'Type the new words. To take it off the page, use “Move or take out”.' : 'Change the words first.');
                words.input.focus();

                return Promise.resolve(null);
            }

            return W.ensureConversation('New words').then(function (id) {
                return W.api('/api/page-edit', { method: 'POST', body: { conversation_id: id, edits: [{ before: now, after: after }], context: W.context() } });
            }).then(function (result) {
                var first = (result.results || [])[0] || {};

                return result.status === 'made' ? result
                    : { status: 'not_found', message: first.message || 'These words could not be found in the site’s own files.' };
            });
        }, function () {
            return 'Change the text “' + now + '” to “' + words.input.value.replace(/\s+/g, ' ').trim() + '”. Change only this text.';
        });
        window.setTimeout(function () { words.input.focus(); words.input.select(); }, 0);

        return form;
    }

    // All the words of a card, a list or a table in one form; only the ones changed are sent.
    var ROWS_AT_ONCE = 30;
    // The page sends no more of one piece of words than this.
    var LONGEST = 2000;

    function rowsForm(thing, opener) {
        var kind = thing.rows.kind;
        var boxes = [];
        var fields = [];
        var counts = {};
        // The table's own headings, for the names of the columns.
        var heads = kind === 'table' && thing.rows.rows[0].every(function (piece) { return piece.kind === 'Column heading'; }) ? thing.rows.rows[0] : [];

        thing.rows.rows.forEach(function (row, r) {
            var group = el(kind === 'table' ? 'fieldset' : 'div', 'hand-row');

            if (kind === 'table') {
                group.appendChild(el('legend', 'field-label', 'Row ' + (r + 1)));
            }

            row.forEach(function (piece, c) {
                // Too long for a box here, and cut short already: it stays as it is.
                if (piece.words.length >= LONGEST) {
                    return;
                }

                counts[piece.kind] = (counts[piece.kind] || 0) + 1;
                var one = field(kind === 'table' ? (r && heads[c] ? short(heads[c].words, 30) : 'Column ' + (c + 1)) : piece.kind + ' ' + counts[piece.kind], piece.words.length > 50 ? 'textarea' : 'input');
                one.input.value = piece.words;
                one.input.maxLength = LONGEST - 1;

                if (kind === 'table') {
                    one.input.setAttribute('aria-label', 'Row ' + (r + 1) + ', column ' + (c + 1));
                }

                if (one.input.tagName === 'TEXTAREA') {
                    one.input.rows = Math.min(5, Math.ceil(piece.words.length / 44));
                }

                group.appendChild(one.row);
                boxes.push({ input: one.input, words: piece.words, at: piece.at });
            });
            fields.push(group);
        });

        function edits() {
            return boxes.map(function (box) {
                return { before: box.words, after: box.input.value.replace(/\s+/g, ' ').trim(), input: box.input, at: box.at };
            }).filter(function (one) { return one.after !== one.before; });
        }

        var form = handForm('Change the words', opener, fields, function (place, say) {
            var changed = edits();
            var empty = changed.filter(function (one) { return one.after === ''; })[0];

            if (!changed.length || empty || changed.length > ROWS_AT_ONCE) {
                say(empty ? 'This one is empty. To take it off the page, use “Move or take out”.'
                    : changed.length ? 'At most ' + ROWS_AT_ONCE + ' at once.' : 'Change the words first.');
                if (empty || boxes[0]) {
                    (empty || boxes[0]).input.focus();
                }

                return Promise.resolve(null);
            }

            // Looked for by their own words, each on its own.
            function oneByOne() {
                return W.ensureConversation('New words').then(function (id) {
                    return W.api('/api/page-edit', { method: 'POST', body: {
                        conversation_id: id, context: W.context(),
                        edits: changed.map(function (one) { return { before: one.before, after: one.after }; })
                    } });
                }).then(function (result) {
                    var missed = (result.results || []).filter(function (one) { return one.status !== 'made'; });

                    if (result.status !== 'made') {
                        return { status: 'not_found', message: (missed[0] || {}).message || 'These words could not be found in the site’s own files.' };
                    }

                    if (missed.length) {
                        W.note((missed.length === 1 ? 'One of them was' : missed.length + ' of them were') + ' not found in the files, and stay' + (missed.length === 1 ? 's' : '') + ' as before.');
                    }

                    return result;
                });
            }

            var whole = thing.rows.part;

            if (!whole || !changed.every(function (one) { return one.at >= 0 && one.at < whole.texts.length; })) {
                return oneByOne();
            }

            // In the table, list or box itself: "£85" may be in many places, but this table is one.
            // The rest are null: they stay exactly as they are written.
            var texts = whole.texts.map(function () { return null; });
            changed.forEach(function (one) { texts[one.at] = one.after; });

            return sendPart({ part: whole }, 'New words', { action: 'words', texts: texts, place: place }).then(function (result) {
                return result.status === 'not_found' ? oneByOne() : result;
            });
        }, function () {
            return 'On this page, change ' + edits().map(function (one) { return '“' + short(one.before, 200) + '” to “' + one.after + '”'; }).join(', ') + '. Change nothing else.';
        });
        form.classList.add('rows-form');
        window.setTimeout(function () { (boxes[0] || { input: form.querySelector('button') }).input.focus(); }, 0);

        return form;
    }

    /* ---------------------------------------- one part of the page -- */

    // The card, line or row something is in, and the thing itself: { which, part, look, name }.
    function partsOf(thing) {
        var out = [];

        if (thing.part) {
            out.push({ which: 'part', part: thing.part, look: thing.partLook,
                name: { tr: 'The whole row', li: 'The whole line', a: 'The whole link' }[thing.part.tag] || 'The whole box' });
        }

        if (thing.self) {
            out.push({ which: 'self', part: thing.self, look: thing.look, name: thing.part ? 'Only what I pointed at' : '' });
        }

        // Too big to be found in the files: it can still be hidden.
        if (!out.length && thing.look) {
            out.push({ which: 'self', part: { none: true, texts: [], words: thing.text, before: 0, after: 0 }, look: thing.look, name: '' });
        }

        return out;
    }

    // Which of them it is about: only asked when there are two.
    function whichField(words, choices, changed) {
        if (choices.length < 2) {
            return { row: null, get: function () { return choices[0]; } };
        }

        var one = field(words, 'select');
        choices.forEach(function (choice, index) {
            var option = el('option', null, choice.name);
            option.value = String(index);
            one.input.appendChild(option);
        });
        one.input.addEventListener('change', changed);

        return { row: one.row, get: function () { return choices[Number(one.input.value)] || choices[0]; } };
    }

    function sendPart(choice, name, body) {
        var part = choice.part;
        ['tag', 'key', 'words', 'pictures', 'seen', 'depth', 'earlier', 'later'].forEach(function (key) { body[key] = part[key]; });
        body.context = W.context();

        return W.ensureConversation(name).then(function (id) {
            body.conversation_id = id;

            return W.api('/api/part', { method: 'POST', body: body });
        });
    }

    function nameOf(part) {
        var words = part.texts.length ? part.texts[0].words : part.words;

        return words ? '“' + short(words, 40) + '”' : 'this part of the page';
    }

    // Try a move, a new one or a removal on the page itself, in this browser only.
    function tryPart(choice, body) {
        trying = true;
        body.which = choice.which;
        W.toPage('part-try', body);
    }

    /*
     * Add another like this: its words and links in boxes, to type over. The new one is on the
     * page as it is typed. A part with very many words is copied as it is.
     */
    var ADD_BOXES = 20;

    function addForm(thing, opener) {
        var which = whichField('Add another', partsOf(thing), draw);
        var body = el('div', 'part-fields');
        var boxes = [];
        var links = [];

        function values(list) {
            return list.map(function (one) { return one.input.value.replace(/\s+/g, ' ').trim(); });
        }

        function show() {
            tryPart(which.get(), { action: 'add', texts: values(boxes) });
        }

        function draw() {
            var part = which.get().part;
            var counts = {};
            var total = {};
            body.textContent = '';
            boxes = [];
            links = [];

            if (part.texts.length > ADD_BOXES || !part.texts.length || part.texts.some(function (one) { return one.words.length >= LONGEST; })) {
                body.appendChild(el('p', 'field-note', part.texts.length
                    ? 'A copy goes right after it. Press its words twice afterwards to change them.'
                    : 'A copy goes right after it.'));
                show();

                return;
            }

            part.texts.forEach(function (one) { total[one.kind] = (total[one.kind] || 0) + 1; });
            part.texts.forEach(function (piece) {
                counts[piece.kind] = (counts[piece.kind] || 0) + 1;
                var one = field(piece.kind + (total[piece.kind] > 1 ? ' ' + counts[piece.kind] : ''), piece.words.length > 50 ? 'textarea' : 'input');
                one.input.value = piece.words;
                one.input.maxLength = LONGEST - 1;

                if (one.input.tagName === 'TEXTAREA') {
                    one.input.rows = Math.min(4, Math.ceil(piece.words.length / 44));
                }

                one.input.addEventListener('focus', function () { one.input.select(); });
                one.input.addEventListener('input', show);
                body.appendChild(one.row);
                boxes.push({ input: one.input, words: piece.words });
            });

            part.links.slice(0, 6).forEach(function (link) {
                var one = field('Where ' + (link.words ? '“' + short(link.words, 30) + '”' : 'it') + ' goes');
                one.input.value = link.to;
                one.input.spellcheck = false;
                one.input.autocapitalize = 'off';
                body.appendChild(one.row);
                links.push({ input: one.input, words: link.to });
            });
            show();
        }

        var form = handForm('Add another like this', opener, [which.row, body].filter(Boolean), function (place, say) {
            var texts = values(boxes);
            var to = values(links);
            var same = texts.every(function (words, index) { return words === boxes[index].words; })
                && to.every(function (words, index) { return words === links[index].words; });
            var blank = boxes.filter(function (one) { return one.input.value.trim() === ''; })[0];

            if ((boxes.length && same) || blank) {
                say(blank ? 'Give every box some words.' : 'Type the new one’s own words first.');
                (blank || boxes[0]).input.focus();

                return Promise.resolve(null);
            }

            return sendPart(which.get(), 'Another like ' + nameOf(which.get().part), {
                // One left as it was is null: it is copied exactly as it is written.
                action: 'add', place: place, texts: texts.map(function (words, index) { return words === boxes[index].words ? null : words; }),
                // Only when one was changed: the rest are copied as they are.
                links: to.some(function (words, index) { return words !== links[index].words; })
                    ? to.concat(which.get().part.links.slice(links.length).map(function (link) { return link.to; })) : []
            });
        }, function () {
            return 'After ' + nameOf(which.get().part) + ', add another like it' + (boxes.length ? ': ' + values(boxes).map(function (words) { return '“' + words + '”'; }).join(', ') : '')
                + '. Change nothing else.';
        }, { closed: stopTrying, go: 'Add it' });
        draw();
        window.setTimeout(function () { (boxes[0] || { input: form.querySelector('button') }).input.focus(); }, 0);

        return form;
    }

    // Move it, take it out, or hide it on phones: one form, shown on the page as it is chosen.
    function moveForm(thing, opener) {
        var which = whichField('What', partsOf(thing), draw);
        var where = el('fieldset', 'hide-where');
        var group = 'move-' + (++nextId);
        var body = el('div', 'part-fields');
        var by = 0;
        var mode = '';
        var scope = null;
        where.appendChild(el('legend', 'field-label', 'What should happen?'));
        var radios = [['move', 'Move it'], ['remove', 'Take it off the page'], ['phone', 'Hide it on phones']].map(function (one) {
            var label = el('label', 'hide-choice');
            var radio = el('input');
            radio.type = 'radio';
            radio.name = group;
            radio.value = one[0];
            radio.addEventListener('change', function () { mode = one[0]; drawBody(); });
            label.appendChild(radio);
            label.appendChild(el('span', null, one[1]));
            where.appendChild(label);

            return { radio: radio, label: label, value: one[0] };
        });

        // What can be done with the one chosen: a part alone cannot be moved.
        function draw() {
            var choice = which.get();
            var can = { move: choice.part.before + choice.part.after > 0, remove: true, phone: !!choice.look };
            by = 0;

            radios.forEach(function (one) { one.label.hidden = !can[one.value]; });
            mode = can[mode] ? mode : can.move ? 'move' : 'remove';
            radios.forEach(function (one) { one.radio.checked = one.value === mode; });
            drawBody();
        }

        function drawBody() {
            var choice = which.get();
            body.textContent = '';

            if (mode === 'move') {
                var steps = el('div', 'look-size');
                steps.setAttribute('role', 'group');
                steps.setAttribute('aria-label', 'Where it goes');
                var names = choice.part.across ? ['Left', 'Right'] : ['Up', 'Down'];
                var now = el('span', 'look-size-now');
                now.setAttribute('role', 'status');
                var buttons = names.map(function (word, index) {
                    var sign = index ? 1 : -1;

                    return btn(word, '', function () {
                        by = Math.max(-choice.part.before, Math.min(choice.part.after, by + sign));
                        moved();
                    });
                });

                function moved() {
                    buttons[0].disabled = by <= -choice.part.before;
                    buttons[1].disabled = by >= choice.part.after;
                    W.setText(now, by === 0 ? 'Where it is now' : names[by < 0 ? 0 : 1] + ' ' + Math.abs(by) + (Math.abs(by) === 1 ? ' place' : ' places'));
                    show();
                }

                buttons.forEach(function (one) { steps.appendChild(one); });
                steps.appendChild(now);
                body.appendChild(steps);
                moved();

                return;
            }

            if (mode === 'phone') {
                scope = scopeField(choice.look, show);
                body.appendChild(scope.row);
            }

            show();
        }

        function show() {
            var choice = which.get();

            if (mode === 'phone') {
                tryLook({ hide: 'phone', scope: scope.get().kind, which: choice.which });
            } else {
                tryPart(choice, { action: mode, by: by });
            }
        }

        function hide(how) {
            var choice = which.get();

            return sendLook({ look: choice.look, text: choice.part.words.slice(0, 160) }, how === 'phone' ? scope.get() : choice.look.scopes[0], 'Hide ' + nameOf(choice.part), { hide: how });
        }

        var how = { closed: stopTrying };
        var form = handForm('Move or take out', opener, [which.row, where, body].filter(Boolean), function (place, say) {
            var choice = which.get();

            // Its place in the files cannot be found: a rule that hides it does the same.
            how.instead = mode === 'remove' && choice.look ? { words: 'Hide it instead', place: 'hide' } : null;

            if (mode === 'phone' || place === 'hide' || choice.part.none) {
                how.instead = null;

                return hide(mode === 'phone' ? 'phone' : 'all');
            }

            if (mode === 'move' && by === 0) {
                say('Choose which way it goes first.');
                body.querySelector('button:not([disabled])').focus();

                return Promise.resolve(null);
            }

            return sendPart(choice, (mode === 'move' ? 'Move ' : 'Take out ') + nameOf(choice.part), { action: mode, by: by, place: place });
        }, function () {
            var part = which.get().part;

            return mode === 'phone' ? 'Hide ' + nameOf(part) + ' on phones. Change only this.'
                : mode === 'remove' ? 'Take ' + nameOf(part) + ' off the page. Change only this.'
                    : 'Move ' + nameOf(part) + ' ' + Math.abs(by) + (Math.abs(by) === 1 ? ' place ' : ' places ') + (by < 0 ? 'earlier' : 'later') + ' on the page. Change only this.';
        }, how);
        draw();
        window.setTimeout(function () { (which.row ? which.row.querySelector('select') : where.querySelector('input:checked')).focus(); }, 0);

        return form;
    }

    // A job for later about what was pointed at: "Show" in the list brings it back into view.
    function todoForm(thing, opener) {
        var one = field('What needs doing here?', 'textarea');
        one.input.rows = 2;
        one.input.maxLength = 2000;
        one.input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                form.requestSubmit();
            }
        });
        var form = handForm('Add to my to do list', opener, [one.row], function (place, say) {
            var job = one.input.value.trim();

            if (!job) {
                say('Write the job first.');
                one.input.focus();

                return Promise.resolve(null);
            }

            say('Keeping it…');

            return addTodos([job], { selector: thing.selector, words: thing.text }).then(function () {
                W.unpoint();
                W.note('It is on your to do list.', false, 'Open the list', function () {
                    W.note('');
                    openTodos();
                });

                return null;
            });
        }, function () { return one.input.value.trim(); }, { go: 'Add it' });
        window.setTimeout(function () { one.input.focus(); }, 0);

        return form;
    }

    // For a developer: the markup, the styles that shape it, and where it is written.
    var codeWaiting = null;

    W.onPage('part-code-result', function (data) {
        if (codeWaiting) {
            codeWaiting(data);
            codeWaiting = null;
        }
    });

    function codePanel(thing, opener) {
        var panel = el('div', 'rewrite-panel hand-panel code-panel');
        panel.setAttribute('role', 'group');
        panel.setAttribute('aria-label', 'Its code');
        var body = el('div', 'code-parts');
        var row = el('div', 'card-actions');
        var close = btn('Close', '', function () {
            panel.remove();
            opener.focus();
        });
        row.appendChild(close);
        panel.appendChild(body);
        panel.appendChild(row);
        panel.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close.click();
            }
        });
        body.appendChild(el('p', 'field-note', 'Reading it…'));

        function part(title, text) {
            var box = el('div', 'code-part');
            var head = el('div', 'code-head');
            head.appendChild(el('h4', 'field-label', title));

            if (text) {
                var copy = btn('Copy', 'quiet', function () {
                    W.copy(text).then(function () { W.relabel(copy, 'Copied'); }, function () { W.relabel(copy, 'Could not copy'); });
                    window.setTimeout(function () { W.relabel(copy, 'Copy'); }, 2000);
                }, 'copy');
                copy.setAttribute('aria-label', 'Copy: ' + title);
                head.appendChild(copy);
            }

            box.appendChild(head);

            if (text) {
                var code = el('pre', 'code-text', text);
                code.tabIndex = 0;
                code.setAttribute('aria-label', title);
                box.appendChild(code);
            }

            body.appendChild(box);

            return box;
        }

        codeWaiting = function (data) {
            body.textContent = '';
            // In a file first: that is what a developer came for.
            var files = part('In the files', '');
            var said = el('p', 'field-note', 'Looking…');
            files.appendChild(said);
            var rules = (Array.isArray(data.rules) ? data.rules : []).slice(0, 20).map(function (rule) {
                return '/* ' + String(rule.file || '').slice(0, 300) + ' */\n' + String(rule.selector || '').slice(0, 300) + ' {\n    '
                    + String(rule.css || '').slice(0, 600).replace(/;\s*/g, ';\n    ').trim() + '\n}';
            }).join('\n\n');
            part('Selector', String(data.selector || '').slice(0, 700));
            part('HTML', String(data.html || '').slice(0, 4000));

            if (rules) {
                part('CSS', rules);
            } else {
                part('CSS', '').appendChild(el('p', 'field-note', 'No rule of the site’s own stylesheets names it.'));
            }

            var self = thing.self || thing.part;

            if (!self) {
                W.setText(said, 'Point at something smaller to see where it is written.');

                return;
            }

            W.api('/api/part/find', { method: 'POST', body: {
                tag: self.tag, key: self.key, words: self.words, pictures: self.pictures, seen: self.seen, depth: self.depth
            } }).then(function (found) {
                var list = el('ul', 'code-places');
                (found.places || []).forEach(function (one) {
                    var item = el('li');
                    var words = one.path + ':' + one.line;
                    var address = W.editorFor(one.path, one.line);

                    if (address) {
                        var link = el('a', 'editor-link', words);
                        link.href = address;
                        link.title = 'Open in your editor';
                        item.appendChild(link);
                    } else {
                        item.appendChild(el('code', null, words));
                    }

                    list.appendChild(item);
                });

                if (list.childNodes.length) {
                    files.replaceChild(list, said);
                } else {
                    W.setText(said, 'Not written out in one piece in a file. The site may make it from code, a menu or the CMS.');
                }
            }).catch(function (error) { W.setText(said, error.message); });
        };
        W.toPage('part-code', {});
        window.setTimeout(function () { close.focus(); }, 0);

        return panel;
    }

    /* -------------------------------------------------- how it looks -- */

    var trying = false;

    // Show a look on the page, in this browser only; nothing is made or kept.
    function tryLook(look) {
        trying = true;
        W.toPage('look-try', look);
    }

    function stopTrying() {
        if (trying) {
            trying = false;
            W.toPage('look-end', {});
        }
    }

    // Which parts of the site the change is for: only asked when there is a choice.
    function scopeField(look, changed) {
        var kinds = look.scopes;

        function words(one) {
            return one.kind === 'page' ? 'Only this one, on this page'
                : one.kind === 'site' ? 'This one, on every page that has it'
                    : 'All ' + one.count + ' like it, on every page';
        }

        if (kinds.length < 2) {
            return { row: el('p', 'field-note', kinds[0].kind === 'page' ? 'Changes this one, on this page.' : 'If another page has the same part, it changes there too.'),
                get: function () { return kinds[0]; } };
        }

        var one = field('Where', 'select');
        kinds.forEach(function (kind, index) {
            var option = el('option', null, words(kind));
            option.value = String(index);
            one.input.appendChild(option);
        });
        one.input.addEventListener('change', changed);

        return { row: one.row, get: function () { return kinds[Number(one.input.value)] || kinds[0]; } };
    }

    function brightness(hex) {
        return [1, 3, 5].map(function (at) {
            var part = parseInt(hex.slice(at, at + 2), 16) / 255;

            return part <= 0.03928 ? part / 12.92 : Math.pow((part + 0.055) / 1.055, 2.4);
        }).reduce(function (sum, part, index) { return sum + part * [0.2126, 0.7152, 0.0722][index]; }, 0);
    }

    function contrast(one, other) {
        var a = brightness(one);
        var b = brightness(other);

        return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    }

    function sendLook(thing, scope, name, body) {
        var look = thing.look;
        body.selector = scope.selector;
        body.sheets = look.sheets;
        body.words = thing.text;
        body.was = { color: look.color, background: look.background, size: look.size, inside: look.inside, above: look.above, below: look.below, corner: look.corner };
        body.context = W.context();

        return W.ensureConversation(short(name, 80)).then(function (id) {
            body.conversation_id = id;

            return W.api('/api/look', { method: 'POST', body: body });
        });
    }

    function lookForm(thing, opener) {
        var look = thing.look;
        var chosen = {};
        var name = thing.text ? '“' + short(thing.text, 40) + '”' : 'this part of the page';

        function colour(words, now) {
            var one = field(words, 'input', 'color');
            one.input.value = now || '#000000';

            return one;
        }

        var front = colour('Text colour', look.color);
        var back = colour('Background colour', look.background || look.behind || '#ffffff');
        var pair = el('div', 'look-pair');
        pair.appendChild(front.row);
        pair.appendChild(back.row);

        // The site's own colours first in the browser's colour picker.
        W.api('/api/colours').then(function (data) {
            var listId = 'look-colours-' + (++nextId);
            var list = el('datalist');
            list.id = listId;
            (data.colours || []).slice(0, 12).forEach(function (one) {
                var option = el('option');
                option.value = one.hex;
                list.appendChild(option);
            });

            if (list.childNodes.length && pair.isConnected) {
                pair.appendChild(list);
                front.input.setAttribute('list', listId);
                back.input.setAttribute('list', listId);
            }
        }, function () {});

        var size = el('div', 'look-size');
        size.setAttribute('role', 'group');
        size.setAttribute('aria-label', 'Size of the words');
        var sizeNow = el('span', 'look-size-now', look.size + ' pixels');
        sizeNow.setAttribute('role', 'status');

        function step(words, sign) {
            size.appendChild(btn(words, '', function () {
                var from = chosen.size || look.size;
                chosen.size = Math.min(160, Math.max(8, from + sign * Math.max(1, Math.round(from * 0.1))));
                W.setText(sizeNow, chosen.size + ' pixels');
                show();
            }));
        }

        step('Smaller', -1);
        step('Bigger', 1);
        size.appendChild(sizeNow);

        var more = el('div', 'look-size');
        more.setAttribute('role', 'group');
        more.setAttribute('aria-label', 'Style of the words');

        function choice(words, pressed, run) {
            var node = btn(words, '', function () {
                run(node);
                show();
            });
            node.classList.add('look-choice');
            node.setAttribute('aria-pressed', String(pressed));
            more.appendChild(node);

            return node;
        }

        choice('Bold', look.bold, function (node) {
            var on = node.getAttribute('aria-pressed') !== 'true';
            node.setAttribute('aria-pressed', String(on));
            chosen.weight = on ? 'bold' : 'normal';
        });
        var sides = [['Left', 'left'], ['Middle', 'center'], ['Right', 'right']].map(function (side) {
            return choice(side[0], look.align === side[1], function (node) {
                sides.forEach(function (one) { one.setAttribute('aria-pressed', String(one === node)); });
                chosen.align = side[1];
            });
        });

        // Space, corners and the font of this one part: folded, so the form stays short.
        var room = el('details', 'look-more');
        room.appendChild(el('summary', null, 'Space, corners and font'));

        function spaceRow(words, key) {
            var line = el('div', 'look-size look-space');
            line.setAttribute('role', 'group');
            line.setAttribute('aria-label', words);
            line.appendChild(el('span', 'field-label', words));
            var now = el('span', 'look-size-now');
            now.setAttribute('role', 'status');

            function at() {
                var value = chosen[key] === undefined ? look[key] : chosen[key];

                return key === 'inside' ? value[0] : value;
            }

            function tell() { W.setText(now, at() + ' pixels'); }

            function move(sign) {
                var from = at();
                var by = sign * (from + (sign < 0 ? -1 : 0) < 16 ? 4 : 8);
                var fit = function (value) { return Math.max(0, Math.min(400, value + by)); };
                chosen[key] = key === 'inside' ? (chosen.inside || look.inside).map(fit) : fit(from);
                tell();
                show();
            }

            [['Less', -1], ['More', 1]].forEach(function (one) {
                var node = btn(one[0], '', function () { move(one[1]); });
                node.setAttribute('aria-label', one[0] + ' ' + words.toLowerCase());
                line.appendChild(node);
            });
            line.appendChild(now);
            tell();
            room.appendChild(line);
        }

        spaceRow('Space inside', 'inside');
        spaceRow('Space above', 'above');
        spaceRow('Space below', 'below');
        spaceRow('Round all corners', 'corner');
        var font = field('Font', 'select');
        font.input.appendChild(el('option', null, 'As it is'));
        font.input.firstChild.value = '';
        room.appendChild(font.row);
        room.addEventListener('toggle', function () {
            if (!room.open || room.asked) {
                return;
            }

            room.asked = true;

            W.api('/api/fonts').then(function (data) {
                (data.choices || []).forEach(function (one) {
                    var option = el('option', null, one.name);
                    option.value = one.value;
                    font.input.appendChild(option);
                });
            }, function () { font.row.hidden = true; });
        });
        font.input.addEventListener('change', function () {
            if (font.input.value) {
                chosen.font = font.input.value;
            } else {
                delete chosen.font;
            }

            show();
        });

        var hard = el('p', 'look-hard st-warn');
        hard.setAttribute('role', 'status');
        hard.hidden = true;
        var scope = scopeField(look, function () { show(); });

        function show() {
            var words = chosen.color || look.color;
            var behind = chosen.background || look.behind;
            var big = (chosen.size || look.size) >= 24;
            var ratio = words && behind ? contrast(words, behind) : 21;
            hard.hidden = !(chosen.color || chosen.background) || ratio >= (big ? 3 : 4.5);
            W.setText(hard, hard.hidden ? '' : 'These colours are hard to read together. Pick a darker or a lighter one.');
            tryLook({ styles: chosen, scope: scope.get().kind });
        }

        front.input.addEventListener('input', function () { chosen.color = front.input.value; show(); });
        back.input.addEventListener('input', function () { chosen.background = back.input.value; show(); });

        var form = handForm('Change how it looks', opener, [pair, size, more, room, hard, scope.row], function (place, say) {
            if (!Object.keys(chosen).length) {
                say('Choose what should be different first.');
                front.input.focus();

                return Promise.resolve(null);
            }

            return sendLook(thing, scope.get(), 'Look of ' + name, { styles: chosen });
        }, function () {
            return 'Change how ' + name + ' looks: ' + [chosen.color ? 'the words ' + chosen.color : '', chosen.background ? 'the background ' + chosen.background : '',
                chosen.size ? chosen.size + ' pixels big' : '', chosen.weight || '', chosen.align ? 'aligned ' + chosen.align : '',
                chosen.inside ? chosen.inside.join('px ') + 'px of space inside' : '', chosen.above === undefined ? '' : chosen.above + ' pixels of space above',
                chosen.below === undefined ? '' : chosen.below + ' pixels of space below', chosen.corner === undefined ? '' : 'corners of ' + chosen.corner + ' pixels',
                chosen.font ? 'the font ' + chosen.font : ''].filter(Boolean).join(', ') + '. Change only this.';
        }, { closed: stopTrying });
        window.setTimeout(function () { front.input.focus(); }, 0);

        return form;
    }

    // What can be done with what was pointed at: one short list, the rest behind More. The rest
    // of the box steps aside while one of them is open.
    // On the surface: what is done most with this kind of thing (its words, its look, its picture,
    // where its link goes). Adding, moving, taking out and the rest are one press away.
    function offer(thing, slot, rewrite, expand) {
        var list = el('div', 'point-actions');
        list.setAttribute('role', 'group');
        list.setAttribute('aria-label', 'What to do with it');
        slot.appendChild(list);
        var more = [];

        // Expanded once already: further out is here, and Back to original is beside the chip.
        if (expand) {
            expand.className = 'chip-action';
            more.push(expand);
        }

        function action(words, icon, make, later) {
            var node = btn(words, '', function () {
                // Its own button is out of sight once the list is closed: Cancel goes to More.
                slot.appendChild(make(thing, later ? open : node));
            }, icon);
            node.className = 'chip-action';

            if (later) {
                more.push(node);
            } else {
                list.appendChild(node);
            }

            if (later && later !== true && later.classes) {
                node.classList.add(later.classes);
            }

            return node;
        }

        // A card or a table is many separate pieces of words: one box for each. A heading or a
        // paragraph is one.
        function inOnePiece() {
            return !thing.rows || thing.rows.rows.some(function (row) {
                return row.some(function (piece) { return piece.words === thing.words; });
            });
        }

        var words = thing.words && thing.words.length >= 2 && !thing.picture && (thing.words.length <= 1000 || thing.rows);

        if (words) {
            var change = action('Change the words', 'spell', function (one, opener) {
                return inOnePiece() && thing.words.length <= 1000 ? wordsForm(one, opener) : rowsForm(one, opener);
            });

            if (thing.fix === 'words') {
                change.click();
            }
        }

        if (thing.picture) {
            var replace = action('Replace this picture', 'image', pictureForm);

            if (W.hasLibrary()) {
                var library = action('Use one already on the site', 'image', libraryForm);

                if (thing.fix === 'library') {
                    thing.fix = '';
                    library.click();
                }
            }

            // The new picture is chosen already. Its description can be put right in the review.
            if (thing.fix === 'swap') {
                var chosen = W.chosenPicture();
                replace.click();

                if (chosen) {
                    var box = new DataTransfer();
                    var input = slot.querySelector('.hand-panel input[type=file]');
                    box.items.add(chosen);
                    input.files = box.files;
                    input.dispatchEvent(new Event('change'));
                    slot.querySelector('.hand-panel').requestSubmit();
                }
            }
        }

        if (thing.link && !/^\s*(javascript:|data:)/i.test(thing.link)) {
            action('Change where it goes', 'link', linkForm);
        }

        if (thing.look && !thing.picture) {
            action('Change how it looks', 'palette', lookForm);
        }

        if (thing.part || (thing.self && thing.self.before + thing.self.after > 0)) {
            // Needed now and then: with the rest, behind More.
            action('Add another like this', 'plus', addForm, true);
        }

        if (thing.part || thing.self || thing.look) {
            action('Move or take out', 'swap', moveForm, true);
        }

        if (rewrite) {
            rewrite.className = 'chip-action';
            more.push(rewrite);
        }

        if (thing.selector) {
            action('Add to my to do list', 'check', todoForm, true);
            action('See its code', 'file', codePanel, { classes: 'detail-only' });
        }

        if (more.length) {
            var open = moreList(list, more);
        }
    }

    // More: one list of the rest, in the drawer's own menu. It opens over the chat, since the
    // message box sits at the foot of the drawer. Escape closes it, the arrows move in it.
    function moreList(list, more) {
        var menu = el('div', 'menu-popover point-menu');
        menu.id = 'point-menu';
        menu.setAttribute('role', 'group');
        menu.setAttribute('aria-label', 'More to do with it');
        menu.hidden = true;
        more.forEach(function (node) {
            node.classList.remove('chip-action');
            node.classList.add('menu-row');
            menu.appendChild(node);
        });

        var open = btn('More', 'quiet', function () { show(menu.hidden); }, 'chev');
        open.classList.add('chip-more');
        open.setAttribute('aria-expanded', 'false');
        open.setAttribute('aria-controls', menu.id);
        list.appendChild(open);
        list.appendChild(menu);

        function rows() {
            return more.filter(function (node) { return node.getClientRects().length > 0; });
        }

        // The buttons beside More are outside too: one of them may open a form in the list's place.
        function outside(event) {
            if (!menu.contains(event.target) && !open.contains(event.target)) {
                show(false);
            }
        }

        function show(on) {
            menu.hidden = !on;
            // A list with no line in sight does not open.
            on = on && rows().length > 0;
            menu.hidden = !on;
            open.setAttribute('aria-expanded', String(on));
            document[on ? 'addEventListener' : 'removeEventListener']('click', outside);

            if (on) {
                // Over More itself, and never past the edge of the drawer.
                menu.style.bottom = (list.clientHeight - open.offsetTop + 4) + 'px';
                menu.style.left = Math.max(0, Math.min(open.offsetLeft, list.clientWidth - menu.offsetWidth)) + 'px';
                rows()[0].focus();
            }
        }

        // What was chosen has started: the list steps aside, and Cancel comes back to More.
        menu.addEventListener('click', function (event) {
            if (event.target.closest('.menu-row')) {
                show(false);
            }
        });
        list.addEventListener('keydown', function (event) {
            if (menu.hidden) {
                return;
            }

            var all = rows();
            var at = all.indexOf(document.activeElement);
            var to = { ArrowDown: at + 1, ArrowUp: at < 0 ? all.length - 1 : at - 1, Home: 0, End: all.length - 1 }[event.key];

            if (event.key === 'Escape') {
                // The list and nothing else: the drawer and the pointing listen on the document.
                event.preventDefault();
                event.stopPropagation();
                show(false);
                open.focus();
            } else if (to !== undefined && all.length) {
                event.preventDefault();
                all[(to + all.length) % all.length].focus();
            }
        });
        list.addEventListener('focusout', function (event) {
            if (!menu.hidden && event.relatedTarget) {
                outside({ target: event.relatedTarget });
            }
        });

        return open;
    }

    /* ------------------------------------------------------------ dialogs -- */

    // A box over the drawer. Esc and a press outside close it, and the focus goes back.
    function dialog(title, className) {
        var box = el('dialog', 'sheet ' + className);
        var back = document.activeElement;
        box.setAttribute('aria-label', title);

        function close() {
            if (box.open) {
                box.close();
            }

            box.remove();

            if (back && back.isConnected && back !== document.body) {
                back.focus();
            }
        }

        box.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                // The drawer closes on Esc too: this one is only for the box.
                event.preventDefault();
                event.stopPropagation();
                close();
            }
        });
        box.addEventListener('cancel', function (event) {
            event.preventDefault();
            close();
        });
        box.addEventListener('click', function (event) {
            if (event.target === box) {
                close();
            }
        });
        document.body.appendChild(box);
        box.showModal();

        return { box: box, close: close };
    }

    /* ----------------------------------------- several changes together -- */

    function openTogether() {
        var waiting = W.waiting();

        if (!waiting.length) {
            W.note('Nothing is waiting for review.');

            return;
        }

        if (document.querySelector('.sheet')) {
            return;
        }

        var sheet = dialog('Waiting changes', 'together');
        var head = el('div', 'sheet-head');
        head.appendChild(el('h2', 'sheet-title', waiting.length === 1 ? 'One change is waiting' : waiting.length + ' changes are waiting'));
        head.appendChild(btn('Close', 'quiet', sheet.close));
        sheet.box.appendChild(head);

        var allRow = el('label', 'together-all');
        var allBox = el('input');
        allBox.type = 'checkbox';
        allRow.appendChild(allBox);
        allRow.appendChild(el('span', null, 'Tick all'));
        sheet.box.appendChild(allRow);

        var list = el('ul', 'together-list');
        sheet.box.appendChild(list);
        var status = el('p', 'field-note together-status');
        status.setAttribute('role', 'status');
        sheet.box.appendChild(status);
        var foot = el('div', 'card-actions together-foot');
        var publish = btn('Publish', 'primary', function () { decide('publish'); });
        var reject = btn('Discard', '', function () { decide('reject'); });
        reject.title = 'Throws the ticked drafts away. Your site stays as it is.';
        foot.appendChild(publish);
        foot.appendChild(reject);
        sheet.box.appendChild(foot);
        var busy = false;
        var rows = waiting.map(function (change) {
            var item = el('li', 'together-row');
            var label = el('label', 'together-label');
            var tick = el('input');
            tick.type = 'checkbox';
            var words = el('span', 'together-words');
            words.appendChild(el('span', 'together-title', W.changeTitle(change)));
            var sub = el('span', 'together-sub', 'Reading it…');
            words.appendChild(sub);
            label.appendChild(tick);
            label.appendChild(words);
            item.appendChild(label);
            var look = btn('Review', 'quiet', function () {
                sheet.close();
                W.openWaiting(change);
            });
            look.setAttribute('aria-label', 'Review ' + W.changeTitle(change));
            item.appendChild(look);
            list.appendChild(item);
            var row = { change: change, tick: tick, sub: sub, item: item, files: change.files || [], canPublish: false, read: false };

            tick.addEventListener('change', count);

            // Read again when Publish is refused because the draft moved on: the row then shows the newer one.
            row.readAgain = function (note) { W.api('/api/changes/' + change.id).then(function (data) {
                var one = data.change || {};
                var checks = one.checks || [];
                var failed = checks.some(function (check) { return check.status === 'failed'; });
                var large = checks.some(function (check) { return check.kind === 'size'; });
                var asks = checks.some(function (check) { return check.kind.indexOf('ask-') === 0; });
                var items = (one.items || []).map(function (line) { return line.text; });
                row.read = true;
                // Which draft this row describes: Publish from the list names it.
                row.print = one.print;
                row.canPublish = !failed && !large && !asks && !data.publish_paused;
                var says = items.length ? short(items.join('. ').replace(/\.\. /g, '. '), 180) : short(String(one.summary || '').replace(/`/g, ''), 180);
                // The title again says nothing: how much it changes does.
                sub.textContent = (one.recorded === 1 ? W.recordedAnswer + '. ' : '') + (says && says.replace(/\.$/, '') !== W.changeTitle(change) ? says
                    : (row.files.length === 1 ? '1 file' : row.files.length + ' files'));

                if (!row.canPublish) {
                    sub.appendChild(el('span', 'together-why st-warn', failed ? ' A check failed: open it to publish.'
                        : asks ? ' It needs your yes: open it to publish.'
                        : large ? ' A large change: open it to read it first.' : ' Publishing is paused.'));
                }

                if (note) {
                    // Ticked again only by someone who has seen what it says now.
                    tick.checked = false;
                    sub.appendChild(el('span', 'together-why st-warn', note));
                }

                count();
            }).catch(function (error) {
                sub.textContent = error.message;
            }); };
            row.readAgain();

            return row;
        });

        function ticked() {
            return rows.filter(function (row) { return row.tick.checked && !row.tick.disabled; });
        }

        // Two ticked changes to one file: the second would be refused, so say so now.
        function clash(picked) {
            var seen = {};
            var found = null;

            picked.forEach(function (row) {
                row.files.forEach(function (path) {
                    if (seen[path] && !found) {
                        found = [seen[path], row];
                    }

                    seen[path] = seen[path] || row;
                });
            });

            return found;
        }

        function count() {
            var picked = ticked();
            var two = clash(picked);
            var blocked = picked.filter(function (row) { return !row.canPublish; });
            W.relabel(publish, picked.length > 1 ? 'Publish ' + picked.length + ' drafts' : 'Publish');
            W.relabel(reject, picked.length > 1 ? 'Discard ' + picked.length + ' drafts' : 'Discard');
            publish.disabled = busy || !picked.length || !!two || blocked.length > 0;
            reject.disabled = busy || !picked.length;
            allBox.checked = rows.length > 0 && picked.length === rows.length;

            if (!busy) {
                W.setText(status, two ? '“' + W.changeTitle(two[0].change) + '” and “' + W.changeTitle(two[1].change)
                    + '” change the same file, so publish one of them at a time.'
                    : blocked.length ? '“' + W.changeTitle(blocked[0].change) + '” cannot be published from this list. Untick it, or open it.'
                        : picked.length ? '' : 'Tick the ones to publish or discard.');
            }
        }

        allBox.addEventListener('change', function () {
            rows.forEach(function (row) { row.tick.checked = allBox.checked; });
            count();
        });

        function decide(how) {
            var picked = ticked();
            var done = [];
            var last = null;
            busy = true;
            rows.forEach(function (row) { row.tick.disabled = true; });
            publish.disabled = true;
            reject.disabled = true;
            allBox.disabled = true;

            function one(index) {
                if (index >= picked.length) {
                    return Promise.resolve();
                }

                var row = picked[index];
                W.setText(status, (how === 'publish' ? 'Publishing ' : 'Discarding ') + (index + 1) + ' of ' + picked.length + '…');

                return W.api('/api/changes/' + row.change.id + (how === 'publish' ? '/approve' : '/reject'), { method: 'POST', body: how === 'publish' ? { print: row.print } : {} }).then(function (result) {
                    last = result;
                    done.push(row);
                    row.item.classList.add('done');

                    return one(index + 1);
                }, function (error) {
                    if ((error.data || {}).another_draft) {
                        row.readAgain(' It changed since this list opened: this is how it reads now.');
                    }

                    throw error;
                });
            }

            one(0).then(function () { return null; }, function (error) { return error; }).then(function (error) {
                busy = false;

                // The change open in the review behind this list may be one of them.
                if (done.some(function (row) { return Number(row.change.id) === Number(W.reviewing()); })) {
                    W.closeReview();
                }

                W.loadChanges();
                // The drafts of a job are rows of its own list too: that list is read again with History.
                W.refreshJob();

                if (error) {
                    rows = rows.filter(function (row) {
                        if (done.indexOf(row) !== -1) {
                            row.item.remove();

                            return false;
                        }

                        row.tick.disabled = false;

                        return true;
                    });
                    allBox.disabled = false;
                    count();
                    W.setText(status, (done.length ? done.length + (how === 'publish' ? ' published. ' : ' discarded. ') : '')
                        + '“' + W.changeTitle(picked[done.length].change) + '” was not: ' + error.message);

                    if (how === 'publish' && done.length) {
                        tell(done, last, how);
                    }

                    return;
                }

                sheet.close();
                tell(done, last, how);
            });
        }

        // The chat says what was done, and the page reloads to show it.
        function tell(done, last, how) {
            var names = done.map(function (row) { return '“' + W.changeTitle(row.change) + '”'; }).join(', ');
            var line = W.say('agent', how === 'publish'
                ? (done.length === 1 ? 'Published ' + names + '.' : 'Published ' + done.length + ' changes: ' + names + '. Each one has its own Undo in History.')
                : (done.length === 1 ? 'Discarded ' + names + '.' : 'Discarded ' + done.length + ' changes: ' + names + '.') + ' Your site was not changed.');

            if (how === 'publish') {
                W.previewEnd();
                var block = el('div', 'confirm-block outcome');
                var row = el('div', 'card-actions');
                row.appendChild(btn('See them in History', '', function () { W.history(''); }, 'clock'));
                block.appendChild(row);
                line.appendChild(block);
                var ids = done.map(function (row) { return Number(row.change.id); });
                var offer = function () { W.undoTogether(ids, row); };
                W.published({ id: ids[ids.length - 1], count: ids.length, ids: ids });
                // In the drawer the page loads again and this message comes back with the offer: here only when it does not.
                W.afterLive(block, last, 'publish', offer);

                if (!W.beside()) {
                    offer();
                }
            }
        }

        count();
        allBox.focus();
    }

    /* --------------------------------------------------------- to do list -- */

    var todos = [];
    var todoLine = null;

    // How many jobs wait, on the start screen and in the menu, and the list itself in Improve.
    function showTodos(data) {
        todos = (data && data.todos) || [];
        var open = todos.filter(function (job) { return !job.done; }).length;
        var count = document.getElementById('menu-todo-count');

        if (count) {
            count.hidden = !open;
            W.setText(count, open ? String(open) : '');
            count.setAttribute('aria-label', open === 1 ? '1 job to do' : open + ' jobs to do');
        }

        var before = document.getElementById('examples');

        if (!todoLine && before) {
            todoLine = el('div', 'welcome-row todo-line');
            before.parentNode.insertBefore(todoLine, before);
        }

        if (todoLine) {
            todoLine.textContent = '';
            todoLine.hidden = !open;

            if (open) {
                // The line is the button, like the others on the start screen.
                var see = el('button', 'welcome-words welcome-open');
                see.type = 'button';
                see.appendChild(el('span', 'welcome-text', open === 1 ? '1 job on your to do list' : open + ' jobs on your to do list'));
                see.appendChild(W.icon('chev'));
                see.addEventListener('click', openTodos);
                todoLine.appendChild(see);
            }
        }

        renderTodos();
    }

    function loadTodos() {
        return W.api('/api/todo').then(function (data) { showTodos(data); return data; });
    }

    // spot: the part of the page it is about, when it was pointed at: { selector, words }.
    function addTodos(jobs, spot) {
        return W.api('/api/todo', { method: 'POST', body: {
            jobs: jobs, page: W.pagePath(), spot: spot ? spot.selector : '', spot_words: spot ? spot.words : ''
        } }).then(function (data) { showTodos(data); return data; });
    }

    // The to do list, in Improve under "To do". Drawn once; renderTodos() fills it in.
    var todoPlace = document.getElementById('todo-body');
    var todoList = el('ul', 'todo-list');
    var todoOne = field('Add a job', 'textarea');
    var todoStatus = el('p', 'field-note todo-status', '');
    // What the list shows now: an answer that changes nothing leaves it, and the focus in it, alone.
    var todosDrawn = null;

    function sayTodo(words) {
        W.setText(todoStatus, words);
    }

    function saveTodo(path, body, then) {
        W.api(path, body).then(function (data) {
            showTodos(data);
            sayTodo('');
            then();
        }).catch(function (error) {
            // Nothing was saved, so the list goes back to what it was: a tick that did not take comes off.
            todosDrawn = null;
            renderTodos();
            sayTodo(error.message);
        });
    }

    function focusTodo(id) {
        (todoList.querySelector(id ? '[data-job="' + id + '"] input' : 'input') || todoOne.input).focus();
    }

    function renderTodos() {
        var drawn = JSON.stringify([W.pagePath(), todos]);

        if (drawn === todosDrawn) {
            return;
        }

        // Somebody in the list stays where they were: a job may have come from another tab.
        var inside = todoList.contains(document.activeElement) ? document.activeElement.closest('[data-job]') : null;

        todosDrawn = drawn;
        todoList.textContent = '';
        todoList.hidden = !todos.length;
        todoOne.row.querySelector('label').textContent = todos.length ? 'Add a job' : 'Add a job. Nothing starts by itself.';
        todos.forEach(function (job) {
            var item = el('li', 'todo-row' + (job.done ? ' done' : ''));
            item.setAttribute('data-job', String(job.id));
            var label = el('label', 'todo-label');
            var tick = el('input');
            tick.type = 'checkbox';
            tick.checked = job.done;
            tick.addEventListener('change', function () {
                saveTodo('/api/todo/' + job.id, { method: 'POST', body: { done: tick.checked } }, function () { focusTodo(job.id); });
            });
            var words = el('span', 'todo-words');
            words.appendChild(el('span', 'todo-body', job.body));

            if (job.page && job.page !== W.pagePath()) {
                words.appendChild(el('span', 'todo-page st-muted', 'On ' + job.page));
            }

            label.appendChild(tick);
            label.appendChild(words);
            item.appendChild(label);

            if (!job.done && job.spot && W.hasPage) {
                item.classList.add('has-spot');
                var where = btn('Show', 'quiet', function () {
                    W.showView(null);
                    showSpot(job);
                }, 'eye');
                where.setAttribute('aria-label', 'Show where: ' + short(job.body, 60));
                where.title = 'Show the part of the page it is about';
                item.appendChild(where);
            }

            if (!job.done) {
                var start = btn('Start', '', function () {
                    W.prefill(job.body);
                    W.note('Read it through, then press Send.');
                });
                start.setAttribute('aria-label', 'Start: ' + short(job.body, 60));
                start.title = 'Put it in the message box';
                item.appendChild(start);
            }

            var drop = btn('', 'quiet', function () {
                saveTodo('/api/todo/' + job.id, { method: 'DELETE', body: {} }, function () { todoOne.input.focus(); });
            }, 'close');
            drop.setAttribute('aria-label', 'Remove: ' + short(job.body, 60));
            drop.title = 'Remove';
            drop.classList.add('todo-drop');
            item.appendChild(drop);
            todoList.appendChild(item);
        });

        if (inside) {
            focusTodo(inside.getAttribute('data-job'));
        }
    }

    function buildTodos() {
        var form = el('form', 'todo-add');
        var add = btn('Add', '');
        form.noValidate = true;
        todoOne.input.rows = 1;
        todoOne.input.maxLength = 2000;
        todoOne.input.placeholder = 'For example: a new photo';
        add.type = 'submit';
        todoStatus.setAttribute('role', 'status');
        form.appendChild(todoOne.row);
        form.appendChild(add);
        todoPlace.appendChild(todoList);
        todoPlace.appendChild(form);
        todoPlace.appendChild(todoStatus);

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var jobs = jobsIn(todoOne.input.value);
            jobs = jobs.length ? jobs : [todoOne.input.value.trim()];

            if (!jobs[0]) {
                todoOne.input.focus();

                return;
            }

            addTodos(jobs).then(function () {
                todoOne.input.value = '';
                sayTodo('');
                todoOne.input.focus();
            }).catch(function (error) { sayTodo(error.message); });
        });
        todoOne.input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                form.requestSubmit();
            }
        });
        renderTodos();
    }

    if (todoPlace) {
        buildTodos();
    }

    // Improve, at the list. (Opening Improve reads the list again.)
    function openTodos() {
        W.showView('improve');
        document.getElementById('own-jobs').scrollIntoView({ block: 'nearest' });
        focusTodo(0);
    }

    // Take the person to the part of a page a job is about; when the page has to be opened
    // first, once it is open.
    function showSpot(job) {
        if (job.page === W.pagePath()) {
            W.toPage('spot-show', { selector: job.spot, words: job.spot_words });

            return;
        }

        W.remember('spot', JSON.stringify({ page: job.page, selector: job.spot, words: job.spot_words }));
        W.toPage('open-page', { path: job.page });
    }

    function pageIsOpen(path) {
        var spot = null;

        try {
            spot = JSON.parse(W.recall('spot') || 'null');
        } catch (e) { /* not one of ours */ }

        if (spot && spot.page === path) {
            W.remember('spot', null);
            window.setTimeout(function () { W.toPage('spot-show', { selector: spot.selector, words: spot.words }); }, 500);
        }
    }

    W.onPage('spot-result', function (data) {
        if (data.found !== true) {
            W.note('That part is not on the page any more.');
        }
    });

    // The jobs in a pasted list: three or more lines that start with a bullet or a number. A
    // line with neither carries on the job above it.
    function jobsIn(text) {
        var jobs = [];
        String(text || '').split(/\r?\n/).forEach(function (line) {
            var job = /^\s*(?:[-*•–]|\d{1,2}[.)]|\[[ x]?\])\s+(.*\S)\s*$/.exec(line);

            if (job) {
                jobs.push(job[1].replace(/^\[[ x]?\]\s+/, ''));
            } else if (line.trim() && jobs.length) {
                jobs[jobs.length - 1] += ' ' + line.trim();
            }
        });

        return jobs.length >= 3 ? jobs.slice(0, 60) : [];
    }

    function keepJobs(jobs, box) {
        addTodos(jobs).then(function () {
            box.value = '';
            box.dispatchEvent(new Event('input'));
            W.note('');
            openTodos();
        }).catch(function (error) { W.note(error.message, true); });
    }

    var messageBox = document.getElementById('prompt');

    if (messageBox) {
        messageBox.addEventListener('paste', function () {
            window.setTimeout(function () {
                var jobs = jobsIn(messageBox.value);

                if (jobs.length) {
                    W.note('A list of ' + jobs.length + ' jobs. Send it as it is, or keep it for later.', false, 'Keep as a to do list', function () { keepJobs(jobs, messageBox); });
                }
            }, 0);
        });
        // "/" in an empty box finds anything, for whoever prefers the keyboard.
        messageBox.addEventListener('keydown', function (event) {
            if (event.key === '/' && messageBox.value === '' && !event.ctrlKey && !event.metaKey && !event.altKey && !event.isComposing) {
                event.preventDefault();
                openFind();
            }
        });
    }

    // "Saved", under the message box: what is in the box can be kept for later instead.
    var todoKeep = document.getElementById('todo-keep');

    if (todoKeep && messageBox) {
        todoKeep.addEventListener('click', function () {
            var words = messageBox.value.trim();
            document.getElementById('saved-button').click();

            if (!words) {
                openTodos();

                return;
            }

            var jobs = jobsIn(words);
            keepJobs(jobs.length ? jobs : [words], messageBox);
        });
    }

    /* ------------------------------------------------------------ improve -- */

    // The saved requests are one list. Under the message box it is in the box "Saved" opens; while
    // Improve is on the screen it is here, with the same buttons, and it goes back when that closes.
    var improveView = document.getElementById('improve-view');
    var savedPlace = document.getElementById('own-saved');
    var savedHome = document.getElementById('todo-keep');
    var savedParts = ['saved-list', 'saved-empty', 'saved-add', 'saved-result'].map(function (id) { return document.getElementById(id); });

    function moveSaved(here) {
        savedParts.forEach(function (part) {
            if (here) {
                savedPlace.appendChild(part);
            } else {
                savedHome.parentNode.insertBefore(part, savedHome);
            }
        });
    }

    function showSaved() {
        var typed = document.getElementById('prompt').value.trim();
        var result = document.getElementById('saved-result');

        moveSaved(true);
        W.setText(result, '');

        if (!typed) {
            W.setText(document.querySelector('#saved-add .menu-row-left span:last-child'), 'Save what is in the box');
        }

        W.readSaved().catch(function (error) { W.setText(result, error.message); });
    }

    function openImprove() {
        W.showView('improve');
    }

    if (improveView && savedPlace && savedHome) {
        // Choosing one fills the message box, or sends it: the box is on the screen first.
        savedPlace.addEventListener('click', function (event) {
            if (event.target.closest('.saved-use, .saved-send')) {
                W.showView(null);
            }
        }, true);

        // Each time the view comes on the screen, whoever opened it: a job may have been added
        // in another tab.
        new MutationObserver(function () {
            if (improveView.hidden) {
                moveSaved(false);

                return;
            }

            loadTodos().then(function () { sayTodo(''); }, function (error) { sayTodo(error.message); });
            showSaved();
        }).observe(improveView, { attributes: true, attributeFilter: ['hidden'] });

        document.getElementById('menu-improve').addEventListener('click', openImprove);
    }

    // After the first paint: the start screen is not held up for it.
    window.setTimeout(function () { loadTodos().catch(function () {}); }, 400);

    /* --------------------------------------------------------------- find -- */

    // Press something that is already on the page, by its id.
    function press(id) {
        return function () {
            var node = document.getElementById(id);

            if (node) {
                W.showView(null);
                node.click();
            }
        };
    }

    function findItems() {
        var waiting = W.waiting();
        var detailed = W.viewLevel() === 'detailed';
        var items = [];

        function add(words, icon, run, also) {
            items.push({ words: words, icon: icon, run: run, also: String(also || '').toLowerCase(), kind: 'do' });
        }

        if (waiting.length) {
            add(waiting.length === 1 ? 'Review the waiting change' : 'Review ' + waiting.length + ' waiting changes', 'eye', function () {
                if (waiting.length === 1) {
                    W.openWaiting(waiting[0]);
                } else {
                    openTogether();
                }
            }, 'publish approve reject');
        }

        if (W.hasPage) {
            add('Point at something on the page', 'target', press('point-button'), 'select pick element link picture image colour size hide remove look move add another card row copy');
            add('Edit words and pictures on the page', 'pencil', press('edit-button'), 'text type change image photo replace');
        }

        if (!document.getElementById('window-button').hidden) {
            // After this press is over, or it would close the menu it opened.
            add('Move the window', 'window', function () { window.setTimeout(press('window-button'), 0); }, 'left right side corner small bigger drag resize size dock snap');
        }

        add('Start a new request', 'plus', press('menu-new'), 'chat conversation');
        add('See what changed, and undo it', 'undo', function () { W.history(''); }, 'history undo revert published');
        add('Improve', 'activity', openImprove, 'to do list saved requests');
        add('To do list', 'check', openTodos, 'jobs tasks later todo');
        add('Saved requests', 'bookmark', function () { openImprove(); document.getElementById('own-saved-title').scrollIntoView({ block: 'nearest' }); }, 'templates repeat');
        add('Attach a file', 'paperclip', press('attach-button'), 'upload document image');

        if (document.getElementById('image-button')) {
            // After this press is over, or it would close the menu it opened.
            add('Make an image from words', 'image', function () { window.setTimeout(press('image-button'), 0); }, 'picture photo generate generation draw ai');
        }

        add(detailed ? 'Switch to Simple view' : 'Switch to Detailed view', detailed ? 'eye' : 'file', function () {
            W.setViewLevel(detailed ? 'simple' : 'detailed');
        }, 'code developer advanced mode');
        add('AI connection', 'ai', press('menu-settings'), 'connect sign in account login');
        add('Settings', 'settings', press('menu-settings'), 'options preferences theme dark light text size notes');

        // Found by its name. With nothing typed, the link at the foot of the box is the way to it.
        items.push({ words: 'Keyboard shortcuts', icon: 'keyboard', run: W.shortcuts, also: 'keys help settings', kind: 'typed' });

        Array.prototype.forEach.call(document.querySelectorAll('#settings-view .section-heading, #settings-view .field-label'), function (heading) {
            var words = heading.textContent.trim();

            // What only the owner sees is not offered to anyone else: it would open nothing. The AI
            // connection is in the list already, under the name it always has.
            if (words && heading.id !== 'claude-title' && (W.isOwner() || !heading.closest('[data-owner]'))) {
                items.push({ words: words, sub: 'Settings', icon: 'settings', kind: 'more', also: 'settings ' + (heading.getAttribute('data-find') || ''), run: function () {
                    press('menu-settings')();
                    window.setTimeout(function () {
                        var fold = heading.closest('details');

                        if (fold) {
                            fold.open = true;
                        }

                        heading.scrollIntoView({ block: 'center' });
                    }, 60);
                } });
            }
        });

        W.changes().slice(0, 200).forEach(function (change) {
            items.push({
                words: W.changeTitle(change), sub: change.status === 'proposed' ? 'Waiting change' : 'Change #' + change.id, icon: 'clock', kind: 'more',
                also: ('#' + change.id + ' ' + (change.files || []).join(' ') + ' ' + (change.request || '')).toLowerCase(),
                run: function () { W.openChange(change.id); }
            });
        });

        W.chats().forEach(function (chat) {
            items.push({ words: chat.title || 'Untitled chat', sub: 'Chat', icon: 'note', kind: 'more', also: '', run: function () { W.openChat(chat.id); } });
        });

        return items;
    }

    // Every keyboard shortcut: the link at the foot of Find anything, its name typed there, or "?".
    function openKeys() {
        var keys = document.getElementById('shortcuts-list');

        if (!keys || document.querySelector('.sheet')) {
            return;
        }

        var sheet = dialog('Keyboard shortcuts', 'keys');
        var head = el('div', 'sheet-head');
        var title = el('h2', 'sheet-title', 'Keyboard shortcuts');
        title.id = 'shortcuts-heading';
        head.appendChild(title);
        head.appendChild(btn('Close', 'quiet', sheet.close));
        sheet.box.appendChild(head);
        var body = el('div', 'keys-body');
        body.tabIndex = 0;
        body.setAttribute('role', 'region');
        body.setAttribute('aria-labelledby', 'shortcuts-heading');
        body.appendChild(keys.content.cloneNode(true));
        sheet.box.appendChild(body);

        // A key from the list works while the list is open: the list closes, and the key does what
        // it says. "?" again only closes it. Closing puts the keyboard back where it was, which can be
        // the message box: the key is stopped here, or its letter would be typed there.
        sheet.box.addEventListener('keydown', function (event) {
            var chord = event.ctrlKey || event.metaKey;
            // Read from the list as it is shown: a key it does not name leaves it open.
            var names = Array.prototype.filter.call(body.querySelectorAll('kbd'), function (key) {
                return key.getClientRects().length > 0;
            }).map(function (key) {
                return key.textContent.toLowerCase();
            });

            if (event.altKey || !(chord ? event.key.toLowerCase() === 'k' : names.indexOf(event.key) !== -1)) {
                return;
            }

            event.preventDefault();

            if (event.key === '?') {
                event.stopPropagation();
            }

            sheet.close();
        });
    }

    function openFind() {
        if (document.querySelector('.sheet')) {
            return;
        }

        var sheet = dialog('Find anything', 'find');
        var items = findItems();
        var label = el('label', 'sr-only', 'Find anything');
        var input = el('input', 'text-input find-input');
        input.id = 'find-input';
        input.type = 'text';
        input.placeholder = 'What do you want to do?';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-expanded', 'true');
        input.setAttribute('aria-controls', 'find-list');
        label.setAttribute('for', 'find-input');
        var list = el('ul', 'find-list');
        list.id = 'find-list';
        list.setAttribute('role', 'listbox');
        var top = el('div', 'find-top');
        sheet.box.appendChild(label);
        top.appendChild(input);
        top.appendChild(btn('Close', 'quiet', sheet.close));
        sheet.box.appendChild(top);
        sheet.box.appendChild(list);

        // On a touch screen too: a tablet can have a keyboard.
        var foot = el('div', 'find-foot');
        foot.appendChild(btn('Keyboard shortcuts', 'quiet', function () {
            sheet.close();
            W.shortcuts();
        }));
        sheet.box.appendChild(foot);

        var shown = [];
        var at = 0;

        function go(item) {
            sheet.close();
            item.run();
        }

        function mark() {
            Array.prototype.forEach.call(list.children, function (node, index) {
                var on = index === at;
                node.setAttribute('aria-selected', String(on));

                if (on) {
                    input.setAttribute('aria-activedescendant', node.id);
                    node.scrollIntoView({ block: 'nearest' });
                }
            });
        }

        function render() {
            var typed = input.value.trim();
            var words = typed.toLowerCase().split(/\s+/).filter(Boolean);
            list.textContent = '';
            at = 0;

            if (!words.length) {
                shown = items.filter(function (item) { return item.kind === 'do'; });
            } else {
                shown = items.map(function (item) {
                    var name = item.words.toLowerCase();
                    var all = name + ' ' + item.also + ' ' + (item.sub || '').toLowerCase();

                    if (!words.every(function (word) { return all.indexOf(word) !== -1; })) {
                        return null;
                    }

                    var inName = words.every(function (word) { return name.indexOf(word) !== -1; });

                    return { item: item, score: (name.indexOf(typed.toLowerCase()) === 0 ? 2 : 0) + (inName ? 2 : 0) + (item.kind === 'do' ? 5 : 0) };
                }).filter(Boolean).sort(function (a, b) { return b.score - a.score; }).slice(0, 9).map(function (one) { return one.item; });

                // Whatever was typed can be the request itself.
                shown.push({ words: 'Ask the AI: “' + short(typed, 60) + '”', icon: 'ai', run: function () { W.prefill(typed); } });
            }

            shown.forEach(function (item, index) {
                var node = el('li', 'find-item');
                node.id = 'find-item-' + index;
                node.setAttribute('role', 'option');
                node.appendChild(W.icon(item.icon));
                node.appendChild(el('span', 'find-words', item.words));

                if (item.sub) {
                    node.appendChild(el('span', 'find-sub', item.sub));
                }

                node.addEventListener('click', function () { go(item); });
                node.addEventListener('mousemove', function () {
                    if (at !== index) {
                        at = index;
                        mark();
                    }
                });
                list.appendChild(node);
            });
            mark();
        }

        input.addEventListener('input', render);
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                at = (at + (event.key === 'ArrowDown' ? 1 : -1) + shown.length) % shown.length;
                mark();
            } else if (event.key === 'Enter' && shown[at]) {
                event.preventDefault();
                go(shown[at]);
            }
        });
        render();
        input.focus();
    }

    document.addEventListener('keydown', function (event) {
        if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            openFind();
        }
    });

    var findRow = document.getElementById('menu-find');

    if (findRow) {
        findRow.addEventListener('click', openFind);
    }

    // A page that is already known is told to pageIsOpen by register itself.
    W.register({ onPointed: offer, onRepoint: stopTrying, onTogether: openTogether, onPage: pageIsOpen, onKeys: openKeys });
}());
