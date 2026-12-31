    /* In this part: The checks before Publish: ticks to give, pull requests, picture descriptions and cautions. */
    /*
     * One tick for each thing this draft may not do without the person's yes. Each row:
     * { kind, box, node, isAbout(files) }, files being the ones they chose, or null for all.
     */
    function yesTicks(checks, into) {
        var asks = checks.filter(function (check) { return check.kind.indexOf('ask-') === 0; });
        var kinds = asks.map(function (check) { return check.kind; }).filter(function (kind, index, all) { return all.indexOf(kind) === index; });

        return kinds.map(function (kind) {
            var its = asks.filter(function (check) { return check.kind === kind; });
            var node = el('div', 'yes-ask');
            var row = el('label', 'large-confirm');
            var box = el('input');
            var about = el('div', 'yes-about');

            box.type = 'checkbox';
            box.id = 'yes-' + kind;
            about.id = 'yes-about-' + kind;
            box.setAttribute('aria-describedby', about.id);
            row.appendChild(box);
            row.appendChild(el('span', null, YES_WORDS[kind] || 'Yes, make this change'));
            its.forEach(function (check) {
                var line = el('p', 'field-note');

                if (check.path) {
                    line.appendChild(el('span', 'detail-only', check.path + ': '));
                }

                line.appendChild(document.createTextNode(check.message));
                about.appendChild(line);
            });
            node.appendChild(row);
            node.appendChild(about);
            into.appendChild(node);

            return {
                kind: kind,
                box: box,
                node: node,
                isAbout: function (files) {
                    return files === null || its.some(function (check) { return !check.path || files.indexOf(check.path) !== -1; });
                }
            };
        });
    }

    /*
     * A draft that is only large has no box to tick: the Publish button says the size, and that
     * press is the yes. One that deletes, or takes most of a file away, keeps its tick, and so
     * does every other question. The daemon asks as before.
     */
    function sizeOnly(checks, files) {
        var sizes = checks.filter(function (check) { return check.kind === 'size'; });
        var many = checks.filter(function (check) { return check.kind === 'ask-many'; })[0];
        var takes = sizes.some(function (check) { return /^(?:Deletes|Removes) /.test(check.message); });

        if (takes || (!sizes.length && !many)) {
            return { words: '', kinds: [] };
        }

        var pages = many ? /New words on (\d+) pages/.exec(many.message) : null;

        // With a header or a footer the server counts files, not pages: the button then counts them too.
        return {
            words: pages ? 'Publish to ' + pages[1] + ' pages' : files > 1 ? 'Publish ' + files + ' files' : 'Publish this large change',
            kinds: many ? ['ask-many'] : []
        };
    }

    /* The checks before Approve: what passed, or which file would break the page and where. */
    /*
     * Find in this change: the lines and file names that hold the words, counted, with Next and
     * Previous. A folded file with a match opens. Open all and Fold all for the whole list.
     */
    function findBar(list) {
        var bar = el('div', 'find-bar');
        var label = el('label', 'sr-only', 'Find in this change');
        label.setAttribute('for', 'find-in-change');
        var input = el('input', 'text-input find-input');
        input.type = 'search';
        input.id = 'find-in-change';
        input.placeholder = 'Find in this change';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.setAttribute('aria-describedby', 'find-count');
        var count = el('span', 'find-count st-muted');
        count.id = 'find-count';
        count.setAttribute('role', 'status');
        var prev = button('Previous', '');
        var next = button('Next', '');
        var allFiles = list.querySelectorAll('details.diff-file');
        var toggle = button(allFiles.length > 1 ? 'Open all files' : 'Open the file', '');
        var hits = [];
        var current = -1;
        var timer = null;

        function clear() {
            Array.prototype.forEach.call(list.querySelectorAll('.find-hit'), function (node) {
                node.classList.remove('find-hit', 'find-current');
            });
        }

        function go(step) {
            if (!hits.length) {
                return;
            }

            if (current >= 0) {
                hits[current].classList.remove('find-current');
            }

            current = (current + step + hits.length) % hits.length;
            var hit = hits[current];
            hit.classList.add('find-current');
            var file = hit.closest('details');

            if (file) {
                file.open = true;
            }

            hit.scrollIntoView({ block: 'center' });
            setText(count, (current + 1) + ' of ' + hits.length);
        }

        function search() {
            var words = input.value.trim().toLowerCase();
            clear();
            hits = [];
            current = -1;

            if (!words) {
                setText(count, '');
                prev.disabled = next.disabled = true;
                prev.hidden = next.hidden = true;

                return;
            }

            Array.prototype.forEach.call(list.querySelectorAll('summary .path, .diff-line:not(.split-copy)'), function (node) {
                if ((node.textContent || '').toLowerCase().indexOf(words) !== -1) {
                    node.classList.add('find-hit');
                    hits.push(node);
                }
            });

            prev.disabled = next.disabled = hits.length < 2;
            prev.hidden = next.hidden = hits.length < 2;

            if (!hits.length) {
                setText(count, 'Not in this change');

                return;
            }

            go(1);
        }

        input.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(search, 150);
        });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                go(event.shiftKey ? -1 : 1);
            }
        });
        prev.addEventListener('click', function () { go(-1); });
        next.addEventListener('click', function () { go(1); });
        prev.disabled = next.disabled = true;
        prev.hidden = next.hidden = true;

        // The button says what it will do next, whichever way a file was opened.
        function allOpen() {
            return Array.prototype.every.call(allFiles, function (file) { return file.open; });
        }

        function syncToggle() {
            var many = allFiles.length > 1;
            relabel(toggle, allOpen() ? (many ? 'Fold all files' : 'Fold the file') : (many ? 'Open all files' : 'Open the file'));
        }

        toggle.addEventListener('click', function () {
            var open = !allOpen();
            Array.prototype.forEach.call(allFiles, function (file) { file.open = open; });
            syncToggle();
        });
        Array.prototype.forEach.call(allFiles, function (file) {
            file.addEventListener('toggle', syncToggle);
        });
        syncToggle();

        bar.appendChild(label);
        bar.appendChild(input);
        bar.appendChild(count);
        bar.appendChild(prev);
        bar.appendChild(next);
        bar.appendChild(toggle);

        return bar;
    }

    /*
     * The change as a pull request in the project's own repository, for a team that deploys from
     * one. The work runs in a process of its own on the server; this asks how far it is, and
     * while checks run it asks the host again. It never merges and never touches the site.
     */
    function pullCard(changeId, pull, broken, changed) {
        var box = el('section', 'pull-card');
        box.setAttribute('aria-label', 'Pull request');
        var told = '';
        var asks = 0;
        var timer = 0;

        function ask(what) {
            return api('/api/changes/' + changeId + '/pull', { method: 'POST', body: { do: what } }).then(function (result) {
                pull = result.pull_request || pull;
                draw();
            });
        }

        function press(what, words) {
            var go = button(words, '', function () {
                go.disabled = true;
                asks = 0;
                ask(what).catch(function (error) {
                    pull = Object.assign({}, pull, { busy: false, error: error.message });
                    draw();
                });
            });

            return go;
        }

        // Every two seconds while the server works, every ten while the host's checks run.
        function later() {
            window.clearTimeout(timer);
            var waiting = pull.busy ? 2000 : pull.number && pull.state === 'open' && !pull.error
                && (pull.result === 'running' || (pull.result === 'none' && asks < 4)) && asks < 90 ? 10000 : 0;

            if (!waiting) {
                return;
            }

            timer = window.setTimeout(function () {
                if (!box.isConnected) {
                    return;
                }

                if (document.hidden) {
                    later();

                    return;
                }

                if (!pull.busy) {
                    asks++;
                }

                ask(pull.busy ? 'look' : 'check').catch(later);
            }, waiting);
        }

        function draw() {
            var held = box.contains(document.activeElement);
            box.textContent = '';
            var failedNames = (pull.checks || []).filter(function (check) { return check.state === 'failed'; })
                .map(function (check) { return check.name; });
            var head = el('p', 'pull-head');
            head.setAttribute('role', 'status');
            var row = el('div', 'card-actions');

            if (pull.busy && !pull.number) {
                head.appendChild(el('span', 'spinner'));
                head.appendChild(document.createTextNode('Opening a pull request in ' + pull.repo + '...'));
            } else if (!pull.number) {
                head.appendChild(document.createTextNode(broken
                    ? 'A pull request in ' + pull.repo + ' can be opened once this change passes its checks here.'
                    : pull.needed ? 'Publish turns on when the checks in ' + pull.repo + ' have passed.'
                    : 'Or send it to ' + pull.repo + ', where your team can review it.'));

                if (!broken) {
                    row.appendChild(press('open', pull.error ? 'Try again' : 'Open a pull request'));
                }
            } else {
                var link = el('a', null, 'Pull request #' + pull.number);
                link.href = pull.url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                head.appendChild(link);
                head.appendChild(document.createTextNode(pull.state === 'merged' ? ' is merged. Your deployment puts it on the site.'
                    : pull.state === 'closed' ? ' was closed without merging.'
                    : pull.behind ? (broken ? ' is older than this change, which does not pass its checks here yet.' : ' is older than this change.')
                    : pull.moved ? ': somebody else added to its branch, so its checks are not of this change.'
                    : pull.result === 'failed' ? ': ' + (failedNames.length === 1 ? 'a check failed.' : failedNames.length + ' checks failed.')
                    : pull.result === 'running' ? ': its checks are running.'
                    : pull.result === 'passed' ? ': every check passed.'
                    : ' is open. No checks have reported yet.'));

                if (pull.checks && pull.checks.length) {
                    var list = el('ul', 'pull-checks');

                    pull.checks.forEach(function (check) {
                        var item = el('li', 'check-line ' + (check.state === 'passed' ? 'passed' : check.state === 'failed' ? 'failed' : ''));
                        item.appendChild(check.state === 'running' ? el('span', 'spinner') : icon(check.state === 'passed' ? 'check' : 'alert'));
                        var name = check.url ? el('a', null, check.name) : el('span', null, check.name);

                        if (check.url) {
                            name.href = check.url;
                            name.target = '_blank';
                            name.rel = 'noopener noreferrer';
                        }

                        var words = el('span', 'pull-check');
                        words.appendChild(name);
                        words.appendChild(document.createTextNode(check.state === 'passed' ? ' passed' : check.state === 'failed' ? ' failed' : ' is running'));
                        item.appendChild(words);
                        list.appendChild(item);
                    });
                    box.appendChild(list);
                }

                if (pull.behind && pull.state === 'open') {
                    if (!broken) {
                        row.appendChild(press('open', 'Update the pull request'));
                    }
                } else if (pull.state === 'open') {
                    row.appendChild(press('check', 'Check again'));
                }

                if (pull.busy) {
                    Array.prototype.forEach.call(row.querySelectorAll('button'), function (one) { one.disabled = true; });
                }
            }

            box.insertBefore(head, box.firstChild);

            if (pull.error) {
                var wrong = el('p', 'st-err pull-error', pull.error);
                wrong.setAttribute('role', pull.error === told ? 'note' : 'alert');
                told = pull.error;
                box.appendChild(wrong);
            }

            if (row.childNodes.length) {
                box.appendChild(row);
            }

            // Drawn again under the person's hands: the button they pressed keeps the focus.
            if (held) {
                var next = box.querySelector('button:not(:disabled)') || box.querySelector('a');

                if (next) {
                    next.focus();
                }
            }

            changed(pull);
            later();
        }

        window.setTimeout(draw, 0);

        return box;
    }

    // A new picture's description, as people who cannot see it will hear it, and the way to change it.
    var PICTURE_KINDS = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', gif: 'image/gif', webp: 'image/webp' };

    // The file of a waiting change that is this new picture, if the change carries it (a site
    // that keeps its pictures in a media library does not).
    function pictureFile(picture, files) {
        var address = String(picture.src || '').split(/[?#]/)[0];
        var name = fileNameOf(address);
        var named = (files || []).filter(function (path) {
            return fileNameOf(path) === name && PICTURE_KINDS[String(path).split('.').pop().toLowerCase()];
        });
        // Two files of one name in different folders: the one the picture's own address ends with.
        var exact = named.filter(function (path) {
            try {
                return ('/' + decodeURIComponent(address)).slice(-(path.length + 1)) === '/' + path;
            } catch (e) {
                return false;
            }
        });

        return exact.length === 1 ? exact[0] : (named.length === 1 ? named[0] : '');
    }

    /*
     * The new picture, small, beside its words. It is read through this service (which asks who
     * is signed in) and shown from memory, because the website keeps it private until Publish
     * and this frame may load pictures only from its own address. A picture that cannot be read
     * leaves the words alone: the page shows it.
     */
    function pictureThumb(changeId, path) {
        var thumb = el('img', 'picture-thumb');
        var limit = 8388608;
        thumb.alt = '';

        function gone() {
            // Without the picture, the list that names it (hidden while every picture shows) comes back.
            var list = reviewPanel.querySelector('.review-items.pictures-shown');

            if (list) {
                list.classList.remove('detail-only', 'pictures-shown');
            }

            thumb.remove();
        }

        window.fetch(base + '/api/changes/' + Number(changeId) + '/file?path=' + encodeURIComponent(path), { credentials: 'same-origin' }).then(function (answer) {
            // Eight megabytes is more than a page should carry: such a picture is seen on the page.
            if (!answer.ok || Number(answer.headers.get('Content-Length') || 0) > limit) {
                throw new Error('not read');
            }

            return answer.blob();
        }).then(function (bytes) {
            if (!bytes.size || bytes.size > limit) {
                throw new Error('too large');
            }

            var reader = new FileReader();
            reader.onload = function () { thumb.src = String(reader.result); };
            reader.onerror = gone;
            reader.readAsDataURL(new Blob([bytes], { type: PICTURE_KINDS[String(path).split('.').pop().toLowerCase()] }));
        }).catch(gone);
        thumb.addEventListener('error', gone);

        return thumb;
    }

    function pictureWords(changeId, picture, several, saved, files) {
        var box = el('div', 'picture-words');

        function line() {
            box.textContent = '';
            var shown = pictureFile(picture, files);

            if (shown) {
                box.appendChild(pictureThumb(changeId, shown));
            }

            var words = el('div', 'picture-text');
            words.appendChild(el('span', 'picture-title', picture.alt ? '“' + picture.alt + '”' : 'New picture'));
            words.appendChild(el('span', 'picture-said', picture.alt
                ? 'The new picture’s description.'
                : 'It has no description yet.'));
            words.appendChild(el('span', 'picture-name detail-only', picture.name));
            var change = button(picture.alt ? 'Change it' : 'Write one', 'quiet', form, 'pencil');
            change.setAttribute('aria-label', picture.alt ? 'Change the description of ' + picture.name : 'Write a description of ' + picture.name);
            words.appendChild(change);
            box.appendChild(words);

            return change;
        }

        function form() {
            box.textContent = '';
            var ask = el('form', 'picture-form');
            var id = 'picture-words-' + Math.random().toString(36).slice(2, 8);
            var label = el('label', null, 'What the picture shows, for people who cannot see it');
            var words = el('input', 'text-input');
            var said = el('p', 'field-note');
            var row = el('div', 'card-actions');
            var save = button('Save', '', function () {});
            label.htmlFor = words.id = id;
            words.type = 'text';
            words.maxLength = 300;
            words.value = picture.alt;
            save.type = 'submit';
            said.setAttribute('role', 'status');
            row.appendChild(save);
            row.appendChild(button('Cancel', 'quiet', function () { line().focus(); }));
            [label, words, row, said].forEach(function (node) { ask.appendChild(node); });
            ask.addEventListener('submit', function (event) {
                event.preventDefault();
                save.disabled = words.readOnly = true;
                api('/api/changes/' + changeId + '/describe', { method: 'POST', body: { path: picture.path, src: picture.src, was: picture.alt, alt: words.value.trim() } }).then(function (data) {
                    picture.alt = data.alt;
                    line().focus();
                    saved(data);
                }, function (error) {
                    save.disabled = words.readOnly = false;
                    setText(said, error.message);
                });
            });
            ask.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    line().focus();
                }
            });
            box.appendChild(ask);
            words.focus();
            words.select();
        }

        line();

        return box;
    }

    function renderChecks(checks, failed, byHand) {
        var box = el('div', 'checks');
        box.id = 'review-checks';

        // The line under the title says what was not checked (checks.js). It stays away from a
        // draft with a failed check, and from one made before that line: then it is said here.
        function renderSkipped() {
            var skipped = !failed.length && checks.some(function (check) { return check.kind === 'secrets' && check.status === 'passed'; }) ? []
                : checks.filter(function (check) { return check.status === 'skipped'; });

            if (skipped.length) {
                box.appendChild(el('p', 'reassure', (skipped.length === 1 ? '1 file was' : skipped.length + ' files were')
                    + ' not checked: ' + skipped[0].message));
            }
        }

        if (failed.length) {
            box.setAttribute('role', 'alert');
            var line = el('div', 'check-line failed');
            line.appendChild(icon('alert'));
            var body = el('div', 'check-body');
            var unsafe = failed.filter(function (check) { return check.kind === 'security' || check.kind === 'shopdata'; });
            // Nothing is broken: a fact is missing, and the draft says which.
            var asking = failed.every(function (check) { return check.kind === 'unfinished'; });

            // Code that opens the site to a visitor says so first, in the rule's own words.
            body.appendChild(el('span', 'st-err', asking ? 'This draft waits for a fact only you know'
                : unsafe.length ? 'This change is not safe to publish'
                : failed.length === 1 ? 'This change would break the page' : 'These changes would break the page'));
            body.appendChild(el('span', 'check-text', asking
                ? failed.map(function (check) { return check.message; }).join(' ')
                : unsafe.length
                ? unsafe[0].message + (unsafe.length > 1 ? ' ' + (unsafe.length - 1) + ' more like it.' : '')
                : byHand
                ? 'The new words break the code here (a quote or an apostrophe inside it, for example), so it cannot be published.'
                : failed.length === 1
                ? 'There is a mistake in the code the AI wrote, so it cannot be published.'
                : 'There are mistakes in ' + failed.length + ' files the AI wrote, so they cannot be published.'));
            var list = el('ul', 'check-files');

            // Where the mistake is, for whoever wants it; the sentence above is the part to read.
            failed.forEach(function (check) {
                var item = el('li');
                item.appendChild(pathNode(check.path));
                item.appendChild(el('span', 'st-muted', (check.line ? ', line ' + check.line : '') + ' (' + check.message + ')'));
                list.appendChild(item);
            });

            // The file list is for whoever fixes it; Simple view keeps the sentence above.
            list.classList.add('detail-only');
            body.appendChild(list);

            // Detailed: the mistakes as path:line message, for an editor or a ticket.
            var errors = failed.map(function (check) {
                return check.path + (check.line ? ':' + check.line : '') + ' ' + check.message;
            }).join('\n');
            var copyErrors = button(failed.length === 1 ? 'Copy the error' : 'Copy the errors', 'quiet', function () {
                copyText(errors).then(function () {
                    copied(copyErrors);
                }, function () {
                    relabel(copyErrors, 'Could not copy');
                });
                window.setTimeout(function () { relabel(copyErrors, failed.length === 1 ? 'Copy the error' : 'Copy the errors'); }, 2000);
            }, 'copy');
            copyErrors.classList.add('detail-only', 'copy-errors');
            body.appendChild(copyErrors);
            line.appendChild(body);
            box.appendChild(line);
            renderSkipped();
            renderCautions(box, checks);

            return box;
        }

        renderSkipped();
        renderCautions(box, checks);

        return box;
    }

    /*
     * Cautions never block Approve: a file a theme or module update would overwrite, and markup
     * that may be hard to use with a screen reader. Each says where, so the owner can decide or
     * ask for a change.
     */
    function renderCautions(box, checks) {
        var cautions = checks.filter(function (check) { return check.status === 'caution'; });

        if (!cautions.length) {
            return;
        }

        // Kind, heading, and for Simple view: 'developer' (only someone who reads code can act
        // on it, so Simple counts these in one line below), or a plain sentence that replaces
        // the list of files.
        var groups = [
            ['size', 'A large change: read all of it before you publish'],
            ['length', 'Longer words: check the page still fits'],
            ['shopdata', 'This change writes to your website\u2019s data by itself'],
            ['security', 'A security problem that was there before this change', 'developer'],
            ['unsure', 'What a visitor sends goes where these checks cannot follow it', 'developer'],
            ['unread', 'A script nobody has read', 'developer'],
            ['code', 'Code worth reading before you publish', 'developer'],
            ['debug', 'Debugging left in the code', 'developer'],
            ['impact', 'Files the whole site depends on', IMPACT_SEEN],
            ['media', 'Pictures worth a look', 'Some pictures are large or need a look. Check them in the preview before you publish.'],
            ['asset', 'Files these lines point at are missing', 'developer'],
            ['update', 'A future update could undo this', 'A theme or plugin update could undo part of this. A developer can move it somewhere an update leaves alone.'],
            ['a11y', 'Worth a look for people using a screen reader', 'Some parts may be hard to use with a screen reader. Ask the AI to fix them, or publish as it is.']
        ];
        var forDeveloper = 0;

        groups.forEach(function (group) {
            var items = cautions.filter(function (check) { return check.kind === group[0]; });

            if (!items.length) {
                return;
            }

            var line = el('div', 'check-line caution caution-' + group[0]);
            line.appendChild(icon('alert'));
            var body = el('div', 'check-body');
            var list = el('ul', 'check-files');

            if (group[2] === 'developer') {
                line.classList.add('detail-only', 'for-developer');
                forDeveloper += items.length;
                body.appendChild(el('span', 'st-warn', group[1]));
            } else if (group[2]) {
                // Simple view: what it means, in one sentence, with no file or line; Detailed: the
                // files and why.
                body.appendChild(el('span', 'st-warn detail-only', group[1]));
                body.appendChild(el('span', 'st-warn simple-only', group[0] === 'impact' ? 'This change affects every page' : group[1]));
                // With no preview to look at (nothing of the draft can be shown), it says
                // where to look once the change is live.
                body.appendChild(el('span', 'check-text simple-only', group[0] === 'impact' && previewing !== reviewChangeId
                    && shownNowhere(lastPlan(), reviewChangeId) ? IMPACT_UNSEEN : group[2]));
                list.classList.add('detail-only');
            } else {
                body.appendChild(el('span', 'st-warn', group[1]));
            }

            items.forEach(function (check) {
                var item = el('li');

                // A caution about the whole change names no file.
                if (check.path) {
                    item.appendChild(pathNode(check.path));
                }

                // A message that already names its line is not given the line twice.
                item.appendChild(el('span', 'check-text', check.path
                    ? (check.line && !/line \d/i.test(check.message) ? ', line ' + check.line : '') + ': ' + check.message
                    : check.message));
                list.appendChild(item);
            });

            body.appendChild(list);
            line.appendChild(body);
            box.appendChild(line);
        });

        // Simple view: notes only a developer can act on are counted in one line, with one
        // press to read them (it switches to Detailed view, where they are listed).
        if (forDeveloper) {
            var dev = el('div', 'check-line caution simple-only dev-notes');
            dev.appendChild(icon('alert'));
            var devBody = el('div', 'check-body');
            devBody.appendChild(el('span', 'check-text', 'The code has ' + forDeveloper + (forDeveloper === 1
                ? ' note for a developer. It does not stop you publishing.'
                : ' notes for a developer. They do not stop you publishing.')));
            var showThem = el('button', 'link-btn show-dev-notes', forDeveloper === 1 ? 'Show it in Detailed view' : 'Show them in Detailed view');
            showThem.type = 'button';
            showThem.addEventListener('click', function () {
                setPref('view', 'detailed');
                applyViewLevel();
                var first = box.querySelector('.for-developer');

                if (first) {
                    first.scrollIntoView({ block: 'nearest' });
                }
            });
            devBody.appendChild(showThem);
            dev.appendChild(devBody);
            box.appendChild(dev);
        }
    }

