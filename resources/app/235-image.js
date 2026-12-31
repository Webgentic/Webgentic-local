    /* In this part: Making an image from words. */
    // The button is on the page only where the server has a key for it. The image is made by the
    // server and becomes an attached file, so sending, removing and retrying are what they are for
    // any other file. The words stay with the item: Retry asks for the same again.
    var imageButton = document.getElementById('image-button');
    var imageMenu = document.getElementById('image-menu');

    function setImageMenu(open) {
        imageMenu.hidden = !open;
        imageButton.setAttribute('aria-expanded', String(open));

        if (open) {
            setText(document.getElementById('image-result'), '');
            document.getElementById('image-words').focus();
        }
    }

    function askForImage(item) {
        item.state = 'making';
        item.error = '';
        renderAttachments();
        afterUploadChange();

        // Lost from sight, not failed: it may be ready, and a new one would be paid for again.
        if (item.made) {
            followImage(item, item.made, 0);

            return;
        }

        api('/api/images', { method: 'POST', body: { words: item.words, shape: item.shape } }).then(function (made) {
            followImage(item, made, 0);
        }).catch(function (error) {
            failUpload(item, error.message);
        });
    }

    // Asked every two seconds. A reply that is lost on the way is asked for again: the image is being
    // made, and paid for, whether or not this page hears of it.
    function followImage(item, made, lost) {
        item.made = made.state === 'making' ? made : null;

        if (item.made) {
            window.setTimeout(function () {
                api('/api/images/' + made.id).then(function (now) {
                    followImage(item, now, 0);
                }).catch(function (error) {
                    if (lost < 5) {
                        followImage(item, made, lost + 1);
                    } else {
                        failUpload(item, error.message);
                    }
                });
            }, 2000);

            return;
        }

        if (made.state !== 'ready' || !made.upload) {
            failUpload(item, made.error || 'It is not there any more.');

            return;
        }

        item.uploadId = made.upload.id;

        // Removed while it was being made.
        if (item.state === 'removed') {
            discardOnServer(item);

            return;
        }

        item.size = item.sent = made.upload.bytes;
        item.thumb = made.upload.picture;
        item.accepted = [{ name: item.name, kind: 'image', bytes: item.size }];
        item.state = 'ready';
        renderAttachments();
        pumpUploads();
    }

    function rewordImage(item) {
        removeAttachment(item);
        document.getElementById('image-words').value = item.words;
        document.querySelector('input[name="image-shape"][value="' + item.shape + '"]').checked = true;
        // After this press is over, or it would close the menu again.
        window.setTimeout(function () { setImageMenu(true); }, 0);
    }

    function makeImage() {
        var box = document.getElementById('image-words');
        var words = box.value.trim();
        var shape = document.querySelector('input[name="image-shape"]:checked');
        var result = document.getElementById('image-result');

        if (!words) {
            setText(result, 'Say what should be in the image.');
            box.focus();

            return;
        }

        if (attachments.length >= MAX_FILES) {
            setText(result, 'You can attach up to ' + MAX_FILES + ' files to one message.');

            return;
        }

        if (attachments.some(function (a) { return a.state === 'making'; })) {
            setText(result, 'One image is being made already. Wait for it first.');

            return;
        }

        var item = {
            key: ++attachSeq, words: words, shape: shape ? shape.value : 'wide', name: firstSentence(words, 60),
            size: 0, sent: 0, state: 'making', uploadId: null, xhr: null, tries: 0, restarted: false,
            error: '', accepted: [], rejected: [], thumb: null, nodes: null
        };
        attachments.push(item);
        box.value = '';
        setImageMenu(false);
        askForImage(item);
        prompt.focus();
    }

    if (imageButton && imageMenu) {
        imageButton.addEventListener('click', function () {
            setImageMenu(imageMenu.hidden);
        });
        document.getElementById('image-make').addEventListener('click', makeImage);
        document.addEventListener('click', function (event) {
            if (!imageMenu.hidden && !imageMenu.contains(event.target) && !imageButton.contains(event.target)) {
                setImageMenu(false);
            }
        });
        imageMenu.addEventListener('keydown', function (event) {
            // The menu stands in the form of the message box: Enter in it must not send the message.
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && event.target.tagName !== 'BUTTON') {
                event.preventDefault();
                makeImage();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                setImageMenu(false);
                imageButton.focus();
            }
        });
    }

