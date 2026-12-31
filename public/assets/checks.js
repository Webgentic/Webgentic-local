/*
 * Webgentic Local: one line on the draft card that says what was checked, and opens to the
 * detail. It is made only from the rows the checks left. A check that left no row for a file is
 * never counted as passed, and a draft with no safety check has no line. A failed check has its
 * own alert on the card, so then this line stays away.
 *
 * Plain ES5, no build step. Every word goes in with textContent (through el).
 */
(function () {
    'use strict';

    var W = window.WebgenticLocal;

    // checked-rule: start
    // What the line may say, from the rows of a draft: null for no line, else its words, whether
    // it is good news, and the lines under it ({ words, files, why }). The weakest thing that is
    // true of any file is what is said of the draft.
    // `diffs` is what the draft changes, so that a file no check has a row for is named too.
    // `size` is what weight.js measured, and is not there until it did. It adds the last line and
    // changes nothing else: a size is not a check that passed or failed.
    function checkedRule(checks, diffs, size) {
        // Less than this either way is not worth a line: 10 KB.
        var LEAST = 10240;
        var CODE = ['php', 'js', 'twig', 'css', 'json', 'xml'];
        var RULES = ['security', 'unsure', 'unread'];

        function rows(kinds, status) {
            return checks.filter(function (check) { return kinds.indexOf(check.kind) !== -1 && (!status || check.status === status); });
        }

        function files(list) {
            return list.map(function (check) { return check.path; }).filter(function (path, at, all) { return path && all.indexOf(path) === at; });
        }

        function without(paths, others) {
            return paths.filter(function (path) { return others.indexOf(path) === -1; });
        }

        function sizeWords(bytes) {
            return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.round(bytes / 1024) + ' KB';
        }

        var scanned = files(rows(['secrets'], 'passed'));

        if (!scanned.length || checks.some(function (check) { return check.status === 'failed'; })) {
            return null;
        }

        var read = files(rows(CODE, 'passed'));
        var cleared = files(rows(['security'], 'passed'));
        var skipped = checks.filter(function (check) { return check.status === 'skipped'; });
        var unread = rows(['unread'], 'caution');
        var look = rows(['shopdata', 'security', 'unsure', 'code', 'media'], 'caution');
        // Code the security rules read, with no word from them: an old fault, a script in its HTML, or a line too long.
        var open = without(files(rows(['php', 'js', 'twig'])), files(rows(RULES)));
        // The words, title or state of a page. What may be written there is checked before it is
        // a draft (PageMarkup), but no row says so: it is never what makes a draft "safe".
        var page = scanned.filter(function (path) {
            return /^[a-z0-9]{1,20}:[a-z_]{1,30}\/\d{1,19}\/(?:content|title|status|search_title|search_description|category|picture)$/.test(path);
        });
        // A kind of file no other check reads.
        var only = without(scanned, files(rows(CODE)).concat(files(rows(RULES)), page));
        // What the security rules do not read: a page, and code that was read for errors only.
        var plain = without(files(rows(['css', 'json', 'xml'], 'passed')).concat(page), files(rows(RULES)));
        // What no check covers: a file that goes, a picture. The rest of the draft is what was checked.
        var covered = files(checks.filter(function (check) { return check.status !== 'caution' || check.kind === 'unread'; }));
        var bare = (diffs || []).filter(function (diff) { return covered.indexOf(diff.path) === -1; });
        var missed = files(skipped.concat(unread));
        var count = missed.length + bare.length;
        var lines = [];

        function line(words, paths, why) {
            if (paths.length) {
                lines.push({ words: words, files: paths, why: why || '' });
            }
        }

        function each(words, list) {
            list.forEach(function (check) {
                line(words, [check.path], (check.line && !/line \d/i.test(check.message) ? 'Line ' + check.line + '. ' : '') + check.message);
            });
        }

        each('Not checked for errors', skipped);
        each('Not read by the security rules', unread);
        each('Worth a look', look);
        line('Not cleared by the security rules', open, 'It has an old problem this draft leaves alone, a script in its HTML, a form or an action set in code that the rules cannot follow, or a line too long to read.');
        line('Security rules found nothing', cleared);
        line('No errors in the code', read);
        line('No passwords or keys added', scanned);
        line('The security rules do not read this kind of file', plain);
        line('No other check reads this kind of file', only);
        [['Deleted, which no check covers', true], ['A picture or other file no check reads', false]].forEach(function (one) {
            line(one[0], bare.filter(function (diff) { return (diff.operation === 'delete') === one[1]; }).map(function (diff) { return diff.path; }));
        });

        if (size && size.missing) {
            line('Size not measured', size.missing, size.why);
        } else if (size && Math.abs(size.bytes) >= LEAST) {
            line((size.bytes > 0 ? 'Adds ' : 'Takes away ') + sizeWords(Math.abs(size.bytes)), size.files,
                // Kept together, so that no word of it stands alone on a line.
                size.files.length === 1 ? 'this\u00a0file\u00a0only.' : 'these\u00a0files\u00a0only.');
        }

        return {
            words: missed.length ? 'Not checked: ' + count + (count === 1 ? ' file' : ' files')
                : look.length ? 'Checked: worth a look'
                    : bare.length ? 'Checked: ' + covered.length + ' of ' + (covered.length + bare.length) + ' files'
                        : only.length || plain.length ? 'Checked: no passwords or keys'
                            : open.length ? 'Checked: no errors'
                                // "Safe" needs a row from the security rules for every file.
                                : without(covered, cleared).length ? 'Checked: no passwords or keys' : 'Checked: safe',
            good: !count && !look.length,
            lines: lines
        };
    }
    // checked-rule: end

    if (!W) {
        return;
    }

    var el = W.el;
    var SHOWN = 6;

    // A file by its name, with its folders in Detailed view; page content in plain words.
    function fileNode(path) {
        var part = /^[a-z0-9]+:([a-z_]+)\/\d+\/(content|title|status|search_title|search_description|category|picture)$/.exec(path);
        var box = el('span', 'checked-file');

        if (part && part[1] === 'product') {
            return W.setText(box, 'the product’s ' + ({ title: 'name', category: 'category', picture: 'picture' }[part[2]] || 'description'));
        }

        if (part) {
            return W.setText(box, 'the page’s ' + {
                content: 'words', title: 'title', status: 'state',
                search_title: 'search title', search_description: 'search description'
            }[part[2]]);
        }

        [['simple-only', path.split('/').pop()], ['detail-only', path]].forEach(function (one) {
            var name = el('bdi', one[0], one[1]);
            name.setAttribute('dir', 'ltr');
            box.appendChild(name);
        });

        return box;
    }

    function lineNode(line) {
        var item = el('li');
        item.appendChild(el('span', 'checked-what', line.words + ': '));

        line.files.slice(0, SHOWN).forEach(function (path, at) {
            if (at) {
                item.appendChild(document.createTextNode(', '));
            }

            item.appendChild(fileNode(path));
        });

        if (line.files.length > SHOWN) {
            item.appendChild(document.createTextNode(' and ' + (line.files.length - SHOWN) + ' more'));
        }

        // A message may go on from the file's name ("it looks minified") or be a sentence of its own.
        item.appendChild(document.createTextNode(!line.why ? '.' : (/^[a-z]/.test(line.why) ? ', ' : '. ') + line.why));

        return item;
    }

    // The names in the progress line, as each check starts (Handler::finaliseProposal()).
    var STARTS = { secrets: 'Checking for passwords and keys.', code: 'Checking the code for errors.', security: 'Checking it against the security rules.' };

    // weight.js, fetched when a draft is first shown. If it does not come there is no line.
    var waiting = [];

    function withWeight(run) {
        if (window.WebgenticWeight) {
            // Later, because the card is put on the page after the parts have drawn in it.
            window.setTimeout(function () { run(window.WebgenticWeight); }, 0);

            return;
        }

        waiting.push(run);

        if (waiting.length === 1) {
            var script = document.createElement('script');
            script.src = W.base + '/assets/weight.js';
            script.onload = script.onerror = function () {
                var runs = waiting.splice(0);

                // Something else may have answered in its place: then there is no line either.
                if (window.WebgenticWeight) {
                    runs.forEach(function (one) { one(window.WebgenticWeight); });
                } else {
                    script.remove();
                }
            };
            document.head.appendChild(script);
        }
    }

    W.register({
        onTurnEvent: function (event, turn) {
            if (event.kind === 'check' && turn.step && Object.prototype.hasOwnProperty.call(STARTS, event.check)) {
                turn.step(STARTS[event.check]);
            }
        },
        onReview: function (r) {
            var said = checkedRule(r.checks, r.diffs);

            if (!said) {
                return;
            }

            var fold = el('details', 'checked-fold');
            var head = el('summary', 'checked-head ' + (said.good ? 'good' : 'look'));
            var list = el('ul', 'checked-list');
            head.appendChild(W.icon(said.good ? 'check' : 'alert'));
            head.appendChild(el('span', 'checked-words', said.words));
            said.lines.forEach(function (line) { list.appendChild(lineNode(line)); });
            fold.appendChild(head);
            fold.appendChild(list);
            r.slot.appendChild(fold);

            withWeight(function (weight) {
                weight.measure(W.base + '/api/changes/' + r.id + '/file', r.diffs, function () { return list.isConnected; }, function (size) {
                    checkedRule(r.checks, r.diffs, size).lines.slice(said.lines.length).forEach(function (line) { list.appendChild(lineNode(line)); });
                });
            });
        }
    });
}());
