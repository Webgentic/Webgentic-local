    /* In this part: Attachments: uploads, their progress, and a message for the draft already open. */
    /* --------------------------------------------------------------- uploads -- */

    // Files upload the moment they are attached, in pieces, so a large file never sits in
    // one request and the message itself carries only upload ids. The server decides what a
    // file is; these checks only save a round trip for the obvious cases.
    var MAX_FILES = 10;
    var MAX_BYTES = 103809024;
    var THUMB_BYTES = 20 * 1024 * 1024;
    var PARALLEL = 2;
    var RETRY_WAIT = [1000, 4000, 9000, 16000];
    var attachments = [];
    var attachSeq = 0;
    var armedSend = null;
    var chips = document.getElementById('chips');
    var composer = document.getElementById('ask-form');

    /*
     * While a change waits for review in this conversation, the message box changes it: one
     * place to talk. A line above the box says so, with one press to start a new request
     * instead (and back).
     */
    var reviseTarget = null;
    var reviseDetached = false;
    // The press on "Change the draft": which draft, and on which product's page. Or null.
    var reviseChosen = null;
    var reviseChip = el('div', 'revise-chip');
    reviseChip.id = 'revise-chip';
    reviseChip.hidden = true;
    reviseChip.setAttribute('role', 'status');
    reviseChip.appendChild(icon('ai'));
    var reviseChipText = el('span', 'revise-chip-text');
    reviseChip.appendChild(reviseChipText);
    var reviseChipToggle = el('button', 'link-btn revise-chip-toggle');
    reviseChipToggle.type = 'button';
    reviseChip.appendChild(reviseChipToggle);
    var composerBox = document.getElementById('composer-box');
    composerBox.insertBefore(reviseChip, composerBox.firstChild);

    // wgl:other-product:start
    // The number of the one product a draft changes, from the draft's own refs, or '': a file, a page
    // or a second product in it gives ''.
    function productOfDraft(files) {
        var ids = (files || []).map(function (path) {
            var ref = /^[a-z0-9]+:product\/([1-9]\d*)\/[a-z_]+$/.exec(String(path));

            return ref ? ref[1] : '';
        });

        return ids.length && ids.every(function (id) { return id === ids[0]; }) ? ids[0] : '';
    }

    // Whether a message changes the draft that is open. On the page of another product it starts a new
    // request, unless the person pressed "Change the draft" for this one (`chosen`).
    function messageChangesDraft(target, detached, chosen, inView) {
        if (!target || detached) {
            return false;
        }

        var product = productOfDraft(target.files);

        return !product || !inView || product === inView || chosen === target.changeId;
    }

    // The number of the open draft when "Change the draft" was pressed for it on this product's page, or 0.
    function chosenHere(choice, target, inView) {
        return choice && target && choice.draft === target.changeId && choice.on === inView ? target.changeId : 0;
    }

    // What is left of the press when a draft is opened, or closed (no target). It ends with its draft. Once a
    // message was sent to that draft (`after`), it goes to the version that replaces it and to no other: a draft
    // of the same product, made after every draft known at the send.
    function choiceOnOpen(choice, target) {
        if (!choice || !target) {
            return choice && choice.after ? choice : null;
        }

        if (choice.after) {
            return Number(target.changeId) > choice.after && productOfDraft(target.files) === choice.product
                ? { draft: target.changeId, on: choice.on } : null;
        }

        return choice.draft === target.changeId ? choice : null;
    }
    // wgl:other-product:end

    function draftTakesMessage() {
        var inView = productInView();

        return messageChangesDraft(reviseTarget, reviseDetached, chosenHere(reviseChosen, reviseTarget, inView), inView);
    }

    // A message for the open draft. The press that sent it there stays for the version it makes.
    function correctDraft(target, ask) {
        var sent = chosenHere(reviseChosen, target, productInView()) ? {
            on: reviseChosen.on,
            product: productOfDraft(target.files),
            after: allChanges.reduce(function (newest, change) { return Math.max(newest, Number(change.id) || 0); }, Number(target.changeId))
        } : null;

        sendRevision(target, ask);
        reviseChosen = sent;
    }

    function renderReviseChip() {
        if (!reviseChip) {
            return;
        }

        var takes = draftTakesMessage();
        reviseChip.hidden = !reviseTarget;

        if (!takes) {
            prompt.placeholder = 'Describe a change to your site';
        }

        if (!reviseTarget) {
            return;
        }

        // The header and the review already name the change: the hint says what the message does.
        if (!takes) {
            setText(reviseChipText, questionWaits() ? 'A message answers the question.' : 'A message starts a new request.');
            setText(reviseChipToggle, 'Change the draft');
            reviseChipToggle.title = 'Back to changing the draft that waits';
        } else {
            setText(reviseChipText, 'A message changes this draft.');
            setText(reviseChipToggle, 'Ask for something new');
            reviseChipToggle.title = 'Start a new request. This draft stays, waiting for you.';

            // A step waits for its answer: the press leads to that.
            if (questionWaits()) {
                setText(reviseChipToggle, 'Answer the question');
                reviseChipToggle.title = 'Answer the step that asked. This draft stays, waiting for you.';
            }
            prompt.placeholder = 'What should be different?';
        }
    }

    function setReviseTarget(target) {
        reviseTarget = target;
        reviseDetached = false;
        reviseChosen = choiceOnOpen(reviseChosen, target);
        renderReviseChip();
    }

    reviseChipToggle.addEventListener('click', function () {
        reviseDetached = draftTakesMessage();
        reviseChosen = reviseDetached || !reviseTarget ? null : { draft: reviseTarget.changeId, on: productInView() };
        renderReviseChip();
        prompt.focus();
    });
    var fileInput = document.getElementById('file-input');
    var composerNoteNode = document.getElementById('composer-note');

    function sizeText(bytes) {
        if (bytes >= 1048576) {
            return (bytes / 1048576).toFixed(bytes >= 10485760 ? 0 : 1) + ' MB';
        }

        return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function composerNote(text, bad, actionLabel, onAction) {
        // The note makes the message box taller, and the conversation above it shorter by as
        // much. When the end of the conversation was in view it stays in view, so the last
        // thing said ("Discarded. Your site was never changed.") does not slip under the box.
        var atEnd = scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 4;

        composerNoteNode.textContent = '';
        composerNoteNode.hidden = !text;
        composerNoteNode.classList.toggle('bad', !!bad);

        if (!text) {
            return;
        }

        composerNoteNode.appendChild(el('span', null, text));

        if (actionLabel) {
            composerNoteNode.appendChild(button(actionLabel, 'quiet', onAction));
        }

        if (atEnd) {
            scrollToEnd();
        }
    }

    function addFiles(list) {
        Array.prototype.slice.call(list || []).forEach(function (file) {
            if (attachments.length >= MAX_FILES) {
                composerNote('You can attach up to ' + MAX_FILES + ' files to one message.', true);

                return;
            }

            if (file.size === 0) {
                composerNote((file.name || 'That file') + ' is empty.', true);

                return;
            }

            if (file.size > MAX_BYTES) {
                composerNote((file.name || 'That file') + ' is too large (' + sizeText(file.size)
                    + '). The limit is 99 MB per file.', true);

                return;
            }

            var item = {
                key: ++attachSeq,
                file: file,
                name: file.name || 'pasted-image.png',
                size: file.size,
                state: 'queued',
                sent: 0,
                uploadId: null,
                pieceBytes: 0,
                xhr: null,
                tries: 0,
                restarted: false,
                error: '',
                accepted: [],
                rejected: [],
                thumb: null,
                nodes: null
            };

            attachments.push(item);

            if (/^image\/(png|jpeg|gif|webp)$/.test(file.type) && file.size <= THUMB_BYTES) {
                // A data URL, not a blob URL: the page's CSP allows data: images only.
                var reader = new FileReader();
                reader.onload = function () {
                    item.thumb = String(reader.result || '');
                    renderAttachments();
                };
                reader.readAsDataURL(file);
            }
        });

        renderAttachments();
        pumpUploads();
    }

    function pumpUploads() {
        var active = attachments.filter(function (a) { return a.state === 'uploading'; }).length;

        attachments.forEach(function (item) {
            if (active < PARALLEL && item.state === 'queued') {
                active++;
                startUpload(item);
            }
        });

        afterUploadChange();
    }

    function startUpload(item) {
        item.state = 'uploading';
        item.error = '';
        item.sent = 0;
        renderAttachments();

        api('/api/uploads', {
            method: 'POST',
            body: { name: item.name, size: item.size, type: item.file.type || '' }
        }).then(function (begun) {
            if (item.state !== 'uploading') {
                return;
            }

            item.uploadId = begun.upload_id;
            item.pieceBytes = begun.piece_bytes || 1048576;
            sendPiece(item, 0);
        }).catch(function (error) {
            failUpload(item, error.message || 'The upload could not start.');
        });
    }

    function sendPiece(item, offset) {
        var xhr = new XMLHttpRequest();
        var form = new FormData();
        form.append('piece', item.file.slice(offset, offset + item.pieceBytes), 'piece');
        item.xhr = xhr;

        xhr.open('POST', base + '/api/uploads/' + encodeURIComponent(item.uploadId) + '/piece?offset=' + offset);
        xhr.setRequestHeader('X-WGL-CSRF', csrf);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.onprogress = function (event) {
            item.sent = Math.min(item.size, offset + (event.loaded || 0));
            renderProgress(item);
        };
        xhr.onerror = function () {
            retryPiece(item, offset, 'Network error while uploading.');
        };
        xhr.onload = function () {
            item.xhr = null;
            var data = {};

            try {
                data = JSON.parse(xhr.responseText || '{}');
            } catch (e) {
                data = {};
            }

            if (xhr.status === 0 || xhr.status >= 500) {
                retryPiece(item, offset, data.message || ('The upload stopped (HTTP ' + xhr.status + ').'));

                return;
            }

            if (xhr.status < 200 || xhr.status >= 300) {
                // A piece that arrived but whose reply was lost cannot be sent twice: the server
                // answers "out of step". Start that file again once before giving up.
                if (item.tries > 0 && !item.restarted && /out of step/i.test(data.message || '')) {
                    item.restarted = true;
                    discardOnServer(item);
                    item.state = 'queued';
                    pumpUploads();

                    return;
                }

                failUpload(item, data.message || 'The server refused the file.');

                return;
            }

            item.tries = 0;
            item.sent = typeof data.received === 'number' ? data.received : item.sent;

            if (!data.complete) {
                sendPiece(item, item.sent);

                return;
            }

            item.accepted = data.accepted || [];
            item.rejected = data.rejected || [];

            if (item.accepted.length) {
                item.state = 'ready';
            } else {
                item.state = 'refused';
                item.error = (item.rejected[0] && item.rejected[0].reason) || 'This file cannot be used.';
            }

            renderAttachments();
            pumpUploads();
        };
        xhr.send(form);
    }

    function retryPiece(item, offset, message) {
        item.xhr = null;

        if (item.tries >= RETRY_WAIT.length || item.state !== 'uploading') {
            failUpload(item, message);

            return;
        }

        var wait = RETRY_WAIT[item.tries++];
        window.setTimeout(function () {
            if (item.state === 'uploading') {
                sendPiece(item, offset);
            }
        }, wait);
    }

    function failUpload(item, message) {
        if (item.state === 'removed') {
            return;
        }

        item.state = 'failed';
        item.error = message;
        renderAttachments();
        pumpUploads();
    }

    function discardOnServer(item) {
        if (item.uploadId) {
            var id = item.uploadId;
            item.uploadId = null;
            api('/api/uploads/' + encodeURIComponent(id), { method: 'DELETE', body: {} })
                .catch(function () { /* the server clears unsent uploads after two days */ });
        }
    }

    function removeAttachment(item) {
        if (item.xhr) {
            item.xhr.abort();
        }

        item.state = 'removed';
        attachments = attachments.filter(function (a) { return a !== item; });
        discardOnServer(item);
        renderAttachments();
        pumpUploads();
        prompt.focus();
    }

    function retryAttachment(item) {
        discardOnServer(item);

        if (item.words) {
            askForImage(item);

            return;
        }

        item.tries = 0;
        item.restarted = false;
        item.state = 'queued';
        pumpUploads();
    }

    function chipState(item) {
        switch (item.state) {
            case 'making': return ['Being made, about a minute', ''];
            case 'queued': return ['Waiting to upload', ''];
            case 'uploading': return ['Uploading, ' + Math.floor((item.sent / item.size) * 100) + '%', ''];
            case 'ready':
                if (item.accepted.length > 1 || item.rejected.length) {
                    return ['Uploaded, ' + item.accepted.length + ' file' + (item.accepted.length === 1 ? '' : 's')
                        + (item.rejected.length ? ', ' + item.rejected.length + ' left out' : ''), 'ok'];
                }

                return [(item.words ? 'Made, ' : 'Uploaded, ') + sizeText(item.size), 'ok'];
            case 'refused': return ['Cannot use this file: ' + item.error, 'err'];
            default: return [item.words ? item.error : 'Upload failed: ' + item.error, 'err'];
        }
    }

    // One full-width row per file: a picture or the file's type, the name with room to read it,
    // what is happening to it, and its upload bar under the words, clear of the buttons.
    function renderAttachments() {
        chips.textContent = '';

        attachments.forEach(function (item) {
            var bad = item.state === 'failed' || item.state === 'refused';
            var chip = el('li', 'attach-chip' + (bad ? ' failed' : ''));
            var thumb = el('span', 'attach-thumb');
            thumb.setAttribute('aria-hidden', 'true');

            if (item.thumb) {
                var img = document.createElement('img');
                img.src = item.thumb;
                img.alt = '';
                thumb.appendChild(img);
            } else if (item.words) {
                thumb.appendChild(icon('image'));
            } else {
                var dot = item.name.lastIndexOf('.');
                setText(thumb, dot > 0 ? item.name.slice(dot + 1, dot + 5).toUpperCase() : 'FILE');
            }

            chip.appendChild(thumb);

            var info = el('span', 'attach-info');
            var name = el('span', 'attach-name', item.name);
            name.title = item.name;
            info.appendChild(name);

            var words = chipState(item);
            var state = el('span', 'attach-sub' + (words[1] ? ' ' + words[1] : ''), words[0]);

            if (item.rejected.length && item.state === 'ready') {
                state.title = item.rejected.map(function (r) { return r.name + ': ' + r.reason; }).join('\n');
            }

            info.appendChild(state);

            var bar = null;
            var fill = null;

            if (item.state === 'uploading' || item.state === 'queued') {
                var percent = Math.floor((item.sent / item.size) * 100);
                bar = el('span', 'chip-progress');
                bar.setAttribute('role', 'progressbar');
                bar.setAttribute('aria-label', 'Upload of ' + item.name);
                bar.setAttribute('aria-valuemin', '0');
                bar.setAttribute('aria-valuemax', '100');
                bar.setAttribute('aria-valuenow', String(percent));
                fill = el('span', 'chip-progress-fill');
                fill.style.width = percent + '%';
                bar.appendChild(fill);
                info.appendChild(bar);
            }

            chip.appendChild(info);

            if (item.state === 'failed') {
                // The same words would be refused again. Only an image lost from sight is asked after once more.
                var reword = !!item.words && !item.made;
                var retry = el('button', 'chip-retry', reword ? 'Change words' : 'Retry');
                retry.type = 'button';
                retry.setAttribute('aria-label', (reword ? 'Change the words for ' : 'Retry ') + item.name);
                retry.addEventListener('click', function () { (reword ? rewordImage : retryAttachment)(item); });
                chip.appendChild(retry);
            }

            var remove = el('button', 'chip-remove');
            remove.type = 'button';
            remove.setAttribute('aria-label', 'Remove ' + item.name);
            remove.title = 'Remove';
            remove.appendChild(icon('close'));
            remove.addEventListener('click', function () { removeAttachment(item); });
            chip.appendChild(remove);

            item.nodes = { state: state, bar: bar, fill: fill };
            chips.appendChild(chip);
        });

        refreshChipsBox();
    }

    // Progress changes often, so only the words and the bar of one chip are updated.
    function renderProgress(item) {
        if (!item.nodes || !item.nodes.bar) {
            return;
        }

        var percent = Math.floor((item.sent / item.size) * 100);
        item.nodes.fill.style.width = percent + '%';
        item.nodes.bar.setAttribute('aria-valuenow', String(percent));
        setText(item.nodes.state, 'Uploading, ' + percent + '%');
        afterUploadChange();
    }

    function uploadTotals() {
        var busy = attachments.filter(function (a) { return a.state === 'queued' || a.state === 'uploading'; });
        var size = 0;
        var sent = 0;

        busy.forEach(function (a) {
            size += a.size;
            sent += a.sent;
        });

        return {
            busy: busy.length,
            making: attachments.filter(function (a) { return a.state === 'making'; }).length,
            bad: attachments.filter(function (a) { return a.state === 'failed' || a.state === 'refused'; }).length,
            percent: size ? Math.floor((sent / size) * 100) : 100
        };
    }

    // Called after every change of upload state: sends a message that was waiting for its
    // files once the last one is in, or says why it is held back.
    function afterUploadChange() {
        var totals = uploadTotals();

        if (totals.bad) {
            armedSend = null;
            composerNote(totals.bad === 1
                ? 'Not sent yet: one attachment is marked in red. Put it right or remove it, then send.'
                : 'Not sent yet: ' + totals.bad + ' attachments are marked in red. Put them right or remove them, then send.', true);

            return;
        }

        if (totals.busy) {
            if (armedSend) {
                composerNote('Sends when ' + (totals.busy === 1 ? 'the upload finishes' : 'all ' + totals.busy + ' uploads finish')
                    + ': ' + totals.percent + '%', false, 'Do not send yet', function () {
                    armedSend = null;
                    afterUploadChange();
                });
            } else {
                composerNote('Uploading ' + totals.busy + (totals.busy === 1 ? ' file' : ' files') + ': ' + totals.percent + '%');
            }

            return;
        }

        // An image that is still being made: nothing to say until somebody presses Send.
        if (totals.making && armedSend) {
            composerNote('Sends when the image is ready', false, 'Do not send yet', function () {
                armedSend = null;
                afterUploadChange();
            });

            return;
        }

        composerNote('');

        if (armedSend) {
            var send = armedSend;
            armedSend = null;
            send();
        }
    }

    document.getElementById('attach-button').addEventListener('click', function () {
        fileInput.click();
    });

