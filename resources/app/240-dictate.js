    /* In this part: Dictate, and pasting a screenshot. */
    // Dictate, only where the browser has speech recognition. All of it is in dictate.js, loaded
    // at the first press. That press waits for the file, and is answered only if the person can
    // still see what it does: not after Send, Esc, another tab, another view or another draft.
    var dictateButton = document.getElementById('dictate-button');
    var dictatePress = null;
    var dictateLoading = false;

    function dropDictatePress() {
        dictatePress = null;
    }

    function loadDictate() {
        dictatePress = { draft: draftKey(), text: prompt.value };

        if (dictateLoading) {
            return;
        }

        var part = document.createElement('script');
        var watcher = new IntersectionObserver(function (entries) {
            if (!entries[entries.length - 1].isIntersecting) {
                dropDictatePress();
            }
        });

        dictateLoading = true;
        watcher.observe(dictateButton);
        part.src = base + '/assets/dictate.js';
        part.onload = function () {
            var loaded = Date.now();

            // From here dictate.js answers the button, and a press of the person's own counts alone.
            dictateButton.removeEventListener('click', loadDictate);
            dictateButton.addEventListener('click', dropDictatePress);
            watcher.disconnect();

            // Looked at once more as it is now. A closed drawer may answer only when it is opened.
            new IntersectionObserver(function (entries, once) {
                var press = dictatePress;
                once.disconnect();
                dropDictatePress();

                if (press && entries[entries.length - 1].isIntersecting && !document.hidden && Date.now() - loaded < 1000
                    && press.draft === draftKey() && press.text === prompt.value) {
                    dictateButton.click();
                }
            }).observe(dictateButton);
        };
        part.onerror = function () {
            part.remove();
            watcher.disconnect();
            dictateLoading = false;

            if (dictatePress) {
                dropDictatePress();
                composerNote('Dictate could not be loaded. Check the connection, then press it again.', true);
            }
        };
        document.head.appendChild(part);
    }

    if (dictateButton && (window.SpeechRecognition || window.webkitSpeechRecognition)) {
        dictateButton.hidden = false;
        dictateButton.addEventListener('click', loadDictate);
        composer.addEventListener('submit', dropDictatePress);
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) {
                dropDictatePress();
            }
        });
        window.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                dropDictatePress();
            }
        }, true);
    }

    fileInput.addEventListener('change', function () {
        addFiles(fileInput.files);
        fileInput.value = '';
    });

    composer.addEventListener('dragover', function (event) {
        if (event.dataTransfer && Array.prototype.indexOf.call(event.dataTransfer.types || [], 'Files') !== -1) {
            event.preventDefault();
            composer.classList.add('dragging');
        }
    });
    composer.addEventListener('dragleave', function () { composer.classList.remove('dragging'); });
    composer.addEventListener('drop', function (event) {
        composer.classList.remove('dragging');

        if (event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files.length) {
            event.preventDefault();
            addFiles(event.dataTransfer.files);
        }
    });

    // Pasting a screenshot attaches it. Pasted text is left to the text box.
    prompt.addEventListener('paste', function (event) {
        var items = (event.clipboardData && event.clipboardData.files) || [];
        var images = Array.prototype.filter.call(items, function (file) { return /^image\//.test(file.type); });

        if (images.length) {
            event.preventDefault();
            addFiles(images);
        }
    });

