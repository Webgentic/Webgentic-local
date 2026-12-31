/*
 * Dictate: say a request instead of typing it, with the browser's own speech recognition.
 *
 * app.js shows the button only where the browser has it, loads this file at the first press, and
 * presses the button again once it is here, if that press is still wanted.
 * No sound and no words are sent anywhere by this code: the browser turns speech into text by
 * itself (Chrome through Google, which is said once, before the first start), and the text is
 * put in the message box. Nothing is ever sent from here: the person presses Send.
 */
(function () {
    'use strict';

    var app = window.WebgenticLocal;
    var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    var press = document.getElementById('dictate-button');
    var form = document.getElementById('ask-form');
    var box = document.getElementById('prompt');

    if (!app || !Recognition || !press || !form || !box) {
        return;
    }

    var TOLD = 'wgl-pref-dictate-told';
    var AGAIN = ', then press Dictate again.';
    // What the browser answers, in words that say how to mend it.
    var REFUSED = {
        'not-allowed': 'Your browser blocked the microphone for this site. Allow it from the padlock in the address bar' + AGAIN,
        'service-not-allowed': 'Your browser has its speech service switched off. On an iPhone or iPad, turn on Dictation in Settings, General, Keyboard' + AGAIN,
        'audio-capture': 'No microphone was found. Connect one or switch it on' + AGAIN,
        'no-speech': 'Nothing was heard. Check that the microphone is not muted' + AGAIN,
        'network': 'Your browser could not reach its speech service. Check the connection' + AGAIN + ' Some browsers have no such service: Chrome does.',
        'language-not-supported': 'Your browser cannot turn speech in this language into words. Type your request instead.'
    };
    var FAILED = 'Your browser stopped listening. Press Dictate to try again.';

    var word = press.querySelector('.tool-word');
    var idle = { word: word.textContent, label: press.getAttribute('aria-label') };
    var line = app.el('div', 'dictate-line');
    // The recognition that may still write in the box, or null. One at a time.
    var live = null;
    var asking = false;
    var told = false;
    // Something was heard since the press: silence after it is an end, not a fault.
    var heardAny = false;
    // What the box held when this file last wrote in it or saw the person type. Anything else
    // means another part changed the box (another conversation, a saved request): app.js does
    // that without an input event. Two empty boxes look the same, so the draft's name counts too.
    var last = '';
    var draft = '';
    var writing = false;

    line.id = 'dictate-line';
    line.setAttribute('role', 'status');
    line.hidden = true;
    form.appendChild(line);

    function say(text, bad, buttons) {
        line.textContent = '';
        line.hidden = !text;
        line.classList.toggle('bad', !!bad);

        if (text) {
            line.appendChild(app.el('span', null, text));
            (buttons || []).forEach(function (node) { line.appendChild(node); });
        }
    }

    function show(listening) {
        press.setAttribute('aria-pressed', String(listening));
        press.setAttribute('aria-label', listening ? 'Stop dictating' : idle.label);
        press.title = listening ? 'Stop dictating' : idle.label;
        word.textContent = listening ? 'Stop' : idle.word;
    }

    // The website's language where the drawer knows it, else the browser's. "en" alone is
    // widened to the browser's own English ("en-GB"), which is how the person speaks it.
    function language() {
        var own = navigator.languages && navigator.languages.length ? [].slice.call(navigator.languages) : [navigator.language || 'en'];
        var page = String((app.pageLang && app.pageLang()) || '').trim();

        if (!/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/i.test(page)) {
            return own[0];
        }

        return own.filter(function (one) { return one.toLowerCase().indexOf(page.toLowerCase() + '-') === 0; })[0] || page;
    }

    // Everything this recognition has heard, in place of what it wrote before: joined to the
    // words round it with a space where the language uses one. Nothing typed is replaced.
    function put(session, heard) {
        var gap = /^(ja|zh|th|lo|km|my)\b/i.test(session.lang) ? '' : ' ';
        var before = box.value.slice(0, session.start);
        var after = box.value.slice(session.start + session.written.length);
        var words = heard.map(function (one) { return one.trim(); }).filter(Boolean).join(gap);
        var tail = '';

        if (words) {
            words = (before && !/[\s(\[]$/.test(before) ? gap : '') + words;
            tail = after && !/^[\s.,;:!?)\]]/.test(after) ? gap : '';
        }

        box.value = before + words + tail + after;
        session.written = words + tail;
        last = box.value;
        box.setSelectionRange(session.start + words.length, session.start + words.length);

        // As if typed: the box grows, Send wakes up and the draft is kept.
        writing = true;
        box.dispatchEvent(new Event('input', { bubbles: true }));
        writing = false;

        if (!after) {
            box.scrollTop = box.scrollHeight;
        }
    }

    function draftName() {
        return app.draftKey ? app.draftKey() : '';
    }

    // The box as it is now is the person's own: dictation belongs to it.
    function keepBox() {
        last = box.value;
        draft = draftName();
    }

    function boxChanged() {
        return box.value !== last || draftName() !== draft;
    }

    // The end of listening. Nothing more is written, whatever the browser still answers.
    function finish(text, bad) {
        var session = live;
        live = null;
        show(false);
        say(text || '', bad);
        watcher.disconnect();

        if (session && !session.ended) {
            try { session.rec.abort(); } catch (e) { /* it had ended by itself */ }
        }
    }

    function refuse(code) {
        if (code === 'not-allowed' && window.isSecureContext === false) {
            finish('Your browser blocked the microphone, because this address is not secure. Open the site on its https address' + AGAIN, true);
        } else if (code === 'no-speech' && heardAny) {
            finish('Stopped, because nothing more was heard. Press Dictate to go on.');
        } else {
            finish(Object.prototype.hasOwnProperty.call(REFUSED, code) ? REFUSED[code] : FAILED, true);
        }
    }

    // One recognition, from the cursor on. A browser ends one after a pause: the next begins
    // where the cursor is then, until the person stops it or nothing is heard.
    function begin() {
        var rec = new Recognition();
        var session = { rec: rec, lang: language(), start: box.selectionEnd, written: '', heard: false, over: false, stopping: false, ended: false };

        live = session;
        keepBox();
        rec.lang = session.lang;
        rec.interimResults = true;
        // Chrome on Android repeats itself when it is asked to go on after a pause.
        rec.continuous = !/Android/i.test(navigator.userAgent);

        rec.onstart = function () {
            if (session === live && !session.stopping && !heardAny) {
                say('Listening. Speak your request.');
            }
        };
        rec.onresult = function (event) {
            if (session !== live || session.over || session.stopping) {
                return;
            }

            if (boxChanged()) {
                finish('');

                return;
            }

            session.heard = heardAny = true;
            put(session, [].map.call(event.results, function (result) { return result[0].transcript; }));
        };
        rec.onerror = function (event) {
            if (session === live && !session.over && !session.stopping) {
                refuse(event.error);
            }
        };
        rec.onend = function () {
            session.ended = true;

            if (session !== live) {
                return;
            }

            // The person's stop comes first: nothing starts after it that they did not press.
            if (session.stopping) {
                live = null;
            } else if (boxChanged()) {
                finish('');
            } else if (session.over || session.heard) {
                begin();
            } else {
                refuse('no-speech');
            }
        };

        try {
            rec.start();
        } catch (e) {
            session.ended = true;
            finish(FAILED, true);
        }
    }

    // A browser that never says it has ended is taken at its word after two seconds.
    function endSoon(session) {
        window.setTimeout(function () {
            if (session === live && !session.ended) {
                try { session.rec.abort(); } catch (e) { /* it had ended by itself */ }

                if (!session.ended) {
                    session.rec.onend();
                }
            }
        }, 2000);
    }

    function start() {
        asking = false;
        heardAny = false;
        show(true);
        say('Allow the microphone if your browser asks.');
        watcher.observe(press);

        if (live) {
            // Pressed again before the browser has ended the last one: the words stay, and it goes on.
            live.over = true;
            live.stopping = false;
            keepBox();
            endSoon(live);
        } else {
            begin();
        }
    }

    // The person's own stop: the words in the box stay as they are, and nothing more is written.
    function stop() {
        live.stopping = true;
        show(false);
        say('');
        watcher.disconnect();
        endSoon(live);

        try { live.rec.abort(); } catch (e) { live = null; }
    }

    function listening() {
        return !!live && !live.stopping;
    }

    // The first sentence goes, and the focus stays where it is.
    function unask() {
        asking = false;
        say('');
        watcher.disconnect();
    }

    function notNow() {
        unask();
        press.focus();
    }

    // Shown, and with no list or window over it.
    function lineInSight() {
        var at = line.getBoundingClientRect();
        var top = at.width && at.height ? document.elementFromPoint(at.left + at.width / 2, at.top + at.height / 2) : null;

        return !!top && line.contains(top);
    }

    // Once on a browser: where the sound goes, before it goes there.
    function ask() {
        var yes = app.button('Start', 'primary', function () {
            told = true;
            try { window.localStorage.setItem(TOLD, '1'); } catch (e) { /* asked again after a reload */ }
            press.focus();
            start();
        });

        asking = true;
        say('Your browser turns your speech into words. In Chrome the sound is sent to Google for that. Webgentic keeps none of it.',
            false, [yes, app.button('Not now', 'quiet', notNow)]);
        yes.focus();
        watcher.observe(press);
    }

    function wasTold() {
        try {
            return told || window.localStorage.getItem(TOLD) === '1';
        } catch (e) {
            return told;
        }
    }

    // A page can switch the microphone off for itself and for what it shows in a frame. The
    // browser then refuses without asking, and the padlock does not help.
    function switchedOff() {
        var policy = document.permissionsPolicy || document.featurePolicy;

        return !!policy && typeof policy.allowsFeature === 'function' && !policy.allowsFeature('microphone');
    }

    function pressed() {
        if (listening()) {
            stop();
        } else if (switchedOff()) {
            if (app.inDock) {
                // The website's own header decides what its frames may do, so the words say what to
                // put there. Webgentic on another hostname has to be named in it.
                var here = window.location.origin;
                var siteAt = '';
                try { siteAt = new URL(document.body.getAttribute('data-site-url')).origin; } catch (e) { /* named in full */ }
                var allow = siteAt === here ? 'microphone=(self)' : 'microphone=(self "' + here + '")';
                say('Your website switches the microphone off: add ' + allow + ' to the Permissions-Policy header your website sends, then reload the page.', true);
            } else {
                say('The server settings for Webgentic switch the microphone off. Ask your developer to put microphone=(self) in its Permissions-Policy header' + AGAIN, true);
            }
        } else if (wasTold()) {
            start();
        } else {
            ask();
        }
    }

    // Never a microphone left on out of sight: the drawer closed, another view, another tab.
    function outOfSight() {
        if (listening()) {
            finish('Stopped listening when this was out of sight. Press Dictate to go on.');
        }
    }

    var watcher = new IntersectionObserver(function (entries) {
        if (!entries[entries.length - 1].isIntersecting) {
            if (asking) {
                unask();
            }

            outOfSight();
        }
    });

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            outOfSight();
        }
    });

    // Before a key changes the box: if another part had changed it by then, the key is typed in
    // a text this dictation does not belong to.
    box.addEventListener('beforeinput', function () {
        if (live && !live.stopping && boxChanged()) {
            finish('');
        }
    });

    // The person types while it listens: what was heard is theirs now, and listening goes on
    // from their cursor. Words put in the box by another part of the page end it.
    box.addEventListener('input', function (event) {
        if (writing || !live) {
            return;
        }

        if (!event.isTrusted) {
            finish('');
        } else if (live.stopping) {
            finish(line.textContent);
        } else if (live.written && !live.over) {
            keepBox();
            live.over = true;
            endSoon(live);
            live.rec.abort();
        } else {
            keepBox();
            live.start = box.selectionEnd;
        }
    });

    // app.js has read the box by now: what is heard after Send belongs to no message.
    form.addEventListener('submit', function () {
        if (live) {
            finish('');
        }
    });

    // Before the Esc that closes the drawer.
    window.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape' || (!asking && !listening())) {
            return;
        }

        if (asking && !lineInSight()) {
            unask();

            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        if (asking) {
            notNow();
        } else {
            stop();
        }
    }, true);

    press.addEventListener('click', pressed);
}());
