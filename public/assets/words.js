/*
 * Webgentic Local: the new words of a draft over several pages, read on the draft card in one
 * place, word for word, and the line that says a list is decided. Rules only: nothing here draws
 * or asks the server. The words come from the draft's own lines, never from the AI's list of what
 * it did: that one is a summary, and a long quote in it is cut short.
 *
 * Runs before app.js. Plain ES5, no build step.
 */
(function () {
    'use strict';

    // wgl:words:start
    // The start and the end of a tag, and the attributes in one that are read by a person. An
    // attribute stands after a space or a quote: not data-title, and not a variable called $title.
    var READ_ALOUD = /[?=-]>|<[a-z]|>|(?:^|[\s"'])(?:content|alt|title|placeholder|aria-label)\s{0,9}=\s{0,9}(?:"([^"<>]{0,4000})"|'([^'<>]{0,4000})')/gi;
    // What stands before a value that is not words: $bodyClass = '...'.
    var NOT_WORDS = /(?:class|style|font|sql|query|path|url|regex|pattern)\w*['"\]]?\s{0,9}(?:=>?|\()\s{0,9}$/i;
    // One or two words that are code: else: or have_posts().
    var SHORT_CODE = /[\w$]\(|^(?:if|else|elseif|for|foreach|while|switch|case|default|try|do)\b.*:$|^(?:endif|endwhile|endfor|endforeach|endswitch)\b/;
    // And a short line that is a value of code: 'v9', or apiKey: 'abc' or KEY=abc. It can be a password.
    var SHORT_VALUE = /^["'`]|["'`][,;)\]]+$|^[\w$.-]+\s{0,9}(?::\s{0,9}["'`]|=)/;
    var NAMED_VALUE = /^["']?[\w$.-]+["']?\s{0,9}(?::\s{0,9}["'`]|=)/;
    // Letters and digits of any script, and those of the scripts that put no space between words.
    var LETTER = /[0-9A-Za-z\u00aa\u00b5\u00ba\u00c0-\u00d6\u00d8-\u00f6\u00f8-\u1fff\u2c00-\u2dff\u3040-\u30ff\u3105-\ud7ff\uf900-\ufdff\ufe70-\ufefc\uff10-\uffdc]/;
    var UNSPACED = /[\u0e00-\u0eff\u1000-\u109f\u1780-\u17ff\u3040-\u30ff\u3400-\u9fff\uf900-\ufaff]/g;
    // Tags that stand inside a sentence. Any other ends it.
    var INSIDE = /^(?:a|abbr|b|bdi|bdo|br|cite|code|data|dfn|em|font|i|img|ins|kbd|mark|q|s|small|span|strong|sub|sup|time|u|var|wbr)$/i;
    var ENDS = { '<!--': '-->', '{{--': '--}}', '{#': '#}', '/*': '*/' };
    var ACCENTS = { acute: '\u0301', grave: '\u0300', circ: '\u0302', uml: '\u0308', tilde: '\u0303', cedil: '\u0327', ring: '\u030a', caron: '\u030c' };
    var NAMED = { amp: '&', lt: '<', gt: '>', quot: '"', apos: '\'', nbsp: ' ', rsquo: '\u2019', lsquo: '\u2018', rdquo: '\u201d', ldquo: '\u201c',
        pound: '\u00a3', euro: '\u20ac', copy: '\u00a9', reg: '\u00ae', trade: '\u2122', ndash: '\u2013', mdash: '\u2014', hellip: '\u2026' };

    // The text with its comments blank, line breaks kept. One pass: an end that is not there is
    // looked for once, and such a comment is left to the rules for a line.
    function uncommented(text) {
        var starts = /<!--|\{\{--|\{#|\/\*/g;
        var never = {};
        var kept = '';
        var from = 0;
        var match;

        while ((match = starts.exec(text))) {
            var mark = match[0];

            // image/* opens no comment, nor does '<!--' in a string of code.
            if (!never[mark] && (match.index === 0 || /[\s;{}(),>]/.test(text.charAt(match.index - 1)))) {
                var end = text.indexOf(ENDS[mark], match.index + mark.length);

                if (end === -1) {
                    never[mark] = true;
                } else {
                    end += ENDS[mark].length;
                    kept += text.slice(from, match.index) + text.slice(match.index, end).replace(/[^\n]+/g, ' ');
                    from = end;
                    starts.lastIndex = end;
                }
            }
        }

        return kept + text.slice(from);
    }

    // The texts between quotes in code, with what stands before each. Comments are passed over. One
    // pass: a quote that never closes is looked for once.
    function quoted(code) {
        var found = [];
        var open = {};

        for (var at = 0; at < code.length; at++) {
            var mark = code.charAt(at);

            if (mark === '/' && (code.charAt(at + 1) === '/' || code.charAt(at + 1) === '*')) {
                at = code.indexOf('\n', at) === -1 ? code.length : code.indexOf('\n', at);
            } else if ((mark === '\'' || mark === '"') && !open[mark]) {
                var end = at + 1;

                while (end < code.length && code.charAt(end) !== mark) {
                    end += code.charAt(end) === '\\' ? 2 : 1;
                }

                if (end >= code.length) {
                    open[mark] = true;
                } else {
                    found.push({ before: code.slice(Math.max(0, at - 80), at), text: code.slice(at + 1, end), single: mark === '\'' });
                    at = end;
                }
            }
        }

        return found;
    }

    // Entities as the letters they stand for.
    function letters(text) {
        return String(text).replace(/&(#x[0-9a-f]{1,6}|#\d{1,7}|[a-z]{2,8});/gi, function (all, name) {
            if (name.charAt(0) === '#') {
                var code = name.charAt(1).toLowerCase() === 'x' ? parseInt(name.slice(2), 16) : parseInt(name.slice(1), 10);

                return code > 0 && code < 0x110000 ? String.fromCodePoint(code) : all;
            }

            // By its exact name: &Eacute; is not &eacute;, and one not known stays as it is.
            var accent = /^([a-z])(acute|grave|circ|uml|tilde|cedil|ring|caron)$/i.exec(name);

            return Object.prototype.hasOwnProperty.call(NAMED, name) ? NAMED[name]
                : accent && ACCENTS[accent[2]] ? (accent[1] + ACCENTS[accent[2]]).normalize('NFC') : all;
        });
    }

    // As a person reads it: a line break is a space.
    function plain(text) {
        return letters(text).replace(/\s+/g, ' ').trim();
    }

    // Three words or more, and no code in it. A price in dollars is not code.
    function isText(text) {
        return text.split(' ').filter(function (word) { return LETTER.test(word); }).length + (text.match(UNSPACED) || []).length > 2
            && !/<\?|\?>|\$[A-Za-z_{(]|=>|->|::/.test(text);
    }

    // The texts in some lines of a file that follow each other. `seen` gives the words a visitor
    // reads on a line, and nothing for a line of code: visibleWords() of the drawer. `short` keeps
    // one or two words too: a button, a price, a phone number.
    function textsOf(lines, diff, seen, short) {
        var found = [];
        var code = [];
        // The sentence being read, which can go on over lines; whether it is a heading, and
        // whether it is surely on the page (in a tag, or three words on one line).
        var said = [];
        var heading = false;
        var sure = false;
        var inTag = false;

        function add(text) {
            var words = plain(text);

            if (isText(words)) {
                found.push(words);
            }
        }

        function endSentence() {
            var words = plain(said.join(' '));

            // A heading is kept however short. Two words in no tag can be a line of code.
            if (words && (heading || short && (sure || !SHORT_CODE.test(words) && !SHORT_VALUE.test(words)) ? LETTER.test(words) : sure && isText(words))) {
                found.push(words);
            }

            said = [];
            heading = false;
            sure = false;
        }

        function readAttributes(line) {
            var match;
            READ_ALOUD.lastIndex = 0;

            while ((match = READ_ALOUD.exec(line))) {
                var value = match[1] === undefined ? match[2] : match[1];

                if (value === undefined) {
                    inTag = match[0].charAt(0) === '<' || (match[0] !== '>' && inTag);
                } else if ((inTag || match.index === 0 || !line.slice(0, match.index).trim()) && !/\\$/.test(value)) {
                    // A line can start inside a tag that opens above the change.
                    inTag = true;
                    add(value);
                }
            }
        }

        function readCode() {
            // The tags go first, so that a list of classes in one is not taken for words.
            var block = code.join('\n').replace(/<\/?[a-z][^<>]{0,4000}>/gi, ' ');
            code = [];
            quoted(block).forEach(function (one) {
                if (!NOT_WORDS.test(one.before)) {
                    add(one.text.replace(/\\([\s\S])/g, function (all, letter) {
                        return letter === '\\' || letter === '\'' || letter === '"' || letter === '$' ? letter
                            : !one.single && /[ntr]/.test(letter) ? ' ' : all;
                    }));
                }
            });
        }

        uncommented(lines.join('\n')).split('\n').forEach(function (line) {
            if (/^\s*(?:\/\/|\/?\*|#)/.test(line)) {
                return;
            }

            // An entity ends in a mark that code ends in too.
            var words = seen(line.replace(/&(?!lt|gt|#)[a-z]{2,8};/gi, letters), diff);
            var tags = (line.match(/<\/?[a-z][\w-]*/gi) || []).map(function (tag) { return tag.replace(/^<\/?/, ''); });

            // apiKey: 'abc' is code, also beside a line of words: only a text between its quotes is read.
            if (short && !tags.length && NAMED_VALUE.test(plain(words))) {
                words = '';
            }

            var bare = line.replace(/<\/?[a-z][^<>]*>/gi, ' ').trim() === '';

            function ends(tag) {
                return !!tag && !INSIDE.test(tag);
            }

            if (!words && !bare || ends(tags[0]) && /^\s*</.test(line) || bare && tags.some(ends) || !line.trim()) {
                endSentence();
            }

            readAttributes(line);

            if (words) {
                readCode();
                said.push(words);
            } else if (!bare) {
                code.push(line);
            }

            heading = heading || /<(?:h[1-6]|title)\b/i.test(line);
            sure = sure || tags.length > 0 || isText(plain(words));

            if (words && ends(tags[tags.length - 1]) && />\s*$/.test(line)) {
                endSentence();
            }
        });
        endSentence();
        readCode();

        return found;
    }

    // A form is placed as code. A person reads which form comes there, never the code. '' for
    // any other line.
    function formWords(line) {
        if (!/^\s*\[(contact-form-7|wpforms|gravityform|ninja_form|fluentform|wgl_contact_form)\b[^\]]*\]\s*$/.test(line)) {
            return '';
        }

        var title = /\btitle="([^"]*)"/.exec(line);

        return 'A contact form comes here' + (title && title[1] && title[1] !== 'false' ? ' (' + title[1] + ')' : '');
    }

    function formBox(line) {
        var said = formWords(line);

        // The title is shown as written: a "<" in it is words, not a tag of this line.
        return said ? '<p>' + said.replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</p>' : line;
    }

    // The lines a diff adds, or takes out, in groups that follow each other.
    function groups(unified, sign) {
        var all = [];
        var open = null;

        String(unified || '').split('\n').forEach(function (line) {
            if (line.charAt(0) !== sign || line.indexOf(sign + sign + sign) === 0) {
                open = line.charAt(0) === (sign === '+' ? '-' : '+') ? open : null;

                return;
            }

            if (!open) {
                open = [];
                all.push(open);
            }

            open.push(formBox(line.slice(1).replace(/\r$/, '')));
        });

        return all;
    }

    // The words on one side of a draft ('+' or '-') that are not on its other side too.
    function wordsOf(diffs, seen, side, short) {
        return (Array.isArray(diffs) ? diffs : []).filter(function (diff) {
            return !!diff && !diff.is_binary && (!!diff.label || /\.(html?|php|phtml|twig|md|txt)$/i.test(String(diff.path || '')));
        }).map(function (diff) {
            var gone = {};
            var said = {};
            var words = [];

            function each(sign, run) {
                groups(diff.unified, sign).forEach(function (lines) { textsOf(lines, diff, seen, short).forEach(run); });
            }

            each(side === '+' ? '-' : '+', function (text) { gone[' ' + text] = (gone[' ' + text] || 0) + 1; });
            each(side, function (text) {
                if (gone[' ' + text]) {
                    gone[' ' + text] -= 1;
                } else if (!said[' ' + text]) {
                    said[' ' + text] = true;
                    words.push(text);
                }
            });

            return { diff: diff, words: words };
        }).filter(function (one) { return one.words.length > 0; });
    }

    /*
     * The words a draft adds, under the page or file each is in: [{ diff, words: ['...'] }].
     * What the draft also takes out of the same file was moved, and is not new: once for each time
     * it was taken out. On another page the same words are new.
     */
    function newWords(diffs, seen) {
        return wordsOf(diffs, seen, '+');
    }

    // The words a draft takes away, read the same way.
    function oldWords(diffs, seen) {
        return wordsOf(diffs, seen, '-');
    }

    /*
     * "Was" and "Now" for each page or file whose words change, to paste into an email. Nothing
     * for a draft that changes no words.
     */
    function wasAndNow(diffs, seen) {
        var old = wordsOf(diffs, seen, '-', true);
        var fresh = wordsOf(diffs, seen, '+', true);

        function said(list, diff) {
            return list.filter(function (one) { return one.diff === diff; }).map(function (one) { return one.words.join('\n'); })[0] || '';
        }

        return (Array.isArray(diffs) ? diffs : []).map(function (diff) {
            var was = said(old, diff);
            var now = said(fresh, diff);

            return was || now ? [diff.label || diff.path, was ? 'Was: ' + was : '', now ? 'Now: ' + now : ''].filter(Boolean).join('\n') : '';
        }).filter(Boolean).join('\n\n');
    }

    // Every change of a list is decided: how each went. Nothing while one still waits.
    function decided(counts) {
        var sum = counts || {};
        var all = (sum.published || 0) + (sum.dropped || 0) + (sum.undone || 0);

        if (all < 2 || sum.waiting || sum.kept) {
            return '';
        }

        return (all === 2 ? 'Both' : 'All ' + all) + ' are decided: ' + [[sum.published, 'published'], [sum.dropped, 'discarded'], [sum.undone, 'undone']]
            .filter(function (one) { return one[0] > 0; }).map(function (one) { return one[0] + ' ' + one[1]; }).join(', ') + '.';
    }
    // wgl:words:end

    window.WebgenticWords = { formWords: formWords, newWords: newWords, oldWords: oldWords, wasAndNow: wasAndNow, decided: decided };
}());
