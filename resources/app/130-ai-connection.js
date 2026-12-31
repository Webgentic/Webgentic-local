    /* In this part: The connection to Claude: whether it is ready, signing in, and when Send is off. */
    /* ---------------------------------------------------------------- claude -- */

    // The AI connection, the first part of Settings: shows whether Claude is signed in, and gives the
    // owner the command that signs it in on the server. Where the configuration turns the sign-in
    // from the browser on, the browser sees only the claude.com link and sends back the code that
    // page shows; the token stays on the server.
    var claudeLine = document.getElementById('claude-line');
    var claudeTitle = document.getElementById('claude-title');
    var claudeState = document.getElementById('claude-state');
    var claudeStatus = document.getElementById('claude-status');
    var claudeActions = document.getElementById('claude-actions');
    var claudeNotice = document.getElementById('claude-notice');
    var claudePoll = null;
    // The link the code box was drawn for. While it is unchanged the box is left alone, so a
    // poll never wipes a code the person is pasting.
    var claudeFormFor = null;
    // The same for the command to sign in with, so "Copied" and the keyboard's place stay.
    var claudeCommandFor = null;
    var claudeAsks = 0;

    // On the Menu's row Settings the status is the short form, with the full words as its tooltip.
    // It names the AI: "Not connected" alone, beside Settings, would not say what is not.
    var CLAUDE_SHORT = {
        'Not signed in. This demo plays recorded answers.': 'AI: recorded answers',
        'AI not signed in': 'AI not connected',
        'Signing in to the AI': 'AI signing in'
    };

    // Whether an AI is there to ask for anything. Recorded answers cover a few requests of the demo
    // only, so the ways that hand other work to the AI ask this, and give the way by hand.
    function aiSignedIn() {
        return claudeReady && !playsRecordings;
    }

    // With content to read, a request with no AI is answered with what the checks in code found.
    var checksAnswer = false;

    function setClaudeLine(text, tone, ready, recorded) {
        claudeReady = ready;
        playsRecordings = recorded === true;

        if (waitingPlan) {
            waitingPlan.ready(ready);
        }

        setText(claudeLine, CLAUDE_SHORT[text] || text);
        claudeLine.title = text;
        claudeLine.className = 'claude-line ' + tone;
        refreshSend();
        claudeNotice.textContent = '';
        claudeNotice.hidden = ready;

        if (!ready) {
            var line = el('div', 'check-line caution');
            line.appendChild(icon('alert'));
            line.appendChild(el('span', 'check-text', (text === 'Signing in to the AI' ? 'The AI is signing in. ' : 'The AI is not signed in. ')
                + (isOwner ? 'The agent cannot work until it is.' : 'Ask the person who set up Webgentic here to sign it in.')));
            claudeNotice.appendChild(line);

            if (isOwner) {
                // The way out, where the problem is said.
                claudeNotice.appendChild(button(text === 'Signing in to the AI' ? 'Finish signing in' : 'Connect the AI', '', openSettings));
            }
        }


        // A request may wait for this answer (improve.js).
        siteHooks.forEach(function (hook) {
            if (hook.onAi) {
                hook.onAi();
            }
        });
    }

    // Send is off while Claude is not ready and while the box is empty; while a turn runs it
    // becomes Stop. The server would refuse a second request in the same conversation, so the
    // button does not offer one.
    var turnRunning = false;
    var currentStop = null;
    // Counts the requests of this page. A plan and the edit made from it are one request.
    var requestNumber = 0;

    function refreshSend() {
        sendButton.hidden = turnRunning;
        stopButton.hidden = !turnRunning;
        // A text fix needs no Claude, so it can be sent while Claude is not signed in.
        var isFix = textFixOf(prompt.value.trim()) !== null;
        var fixOnly = !claudeReady && (isFix || checksAnswer);
        var noneLeft = dailyLimit > 0 && !isOwner && usedToday >= dailyLimit && !isFix;
        sendButton.disabled = (!claudeReady && !fixOnly) || prompt.value.trim() === '' || textFixBusy || noneLeft;
        var words = noneLeft ? 'Send (no requests left today)' : (claudeReady || fixOnly ? 'Send' : 'Send (the AI is not signed in)');
        sendButton.setAttribute('aria-label', words);
        sendButton.title = words;
    }

    function setRunning(on) {
        var focused = document.activeElement === (on ? sendButton : stopButton);
        chatOpened = chatOpened && turnRunning && on;
        wholeChat = wholeChat && (turnRunning || !on);
        turnRunning = on;
        glow();

        if (on) {
            toPage('turn', { state: 'running' });
        }

        if (on && workingOn) {
            toPage('working', workingOn);
        } else if (!on) {
            toPage('working-end');
        }

        if (!on) {
            currentStop = null;
            stopButton.disabled = false;
        }

        refreshSend();

        // The button under the person's finger changed: keep the focus on its replacement.
        if (focused) {
            (on ? stopButton : prompt).focus();
        }

        showWork();
    }

    /*
     * What the button on the page says while the drawer is closed (dock.js, turnSays). Said a
     * moment later, and only if nothing has started since: a small plan goes straight on to its
     * edit, and that is still one request. `kept`: read back from the server, not just ended.
     */
    function sayTurn(state, kept, wait) {
        window.setTimeout(function () {
            if (!turnRunning) {
                toPage('turn', { state: state, kept: kept === true });
            }
        }, wait || 0);
    }

    stopButton.addEventListener('click', stopWork);

    function claudeHead(title, tone, state, detail) {
        setText(claudeTitle, title);
        claudeState.textContent = '';

        if (state) {
            claudeState.appendChild(el('span', 'st-' + tone, state + '.'));
        }

        if (detail) {
            claudeState.appendChild(el('span', 'st-muted', detail));
        }
    }

    function renderClaude(state) {
        // Only the status says it: a sign-in or sign-out keeps what was last heard.
        checksAnswer = typeof state.checks === 'boolean' ? state.checks : checksAnswer;

        if (state.pending && state.url && !state.code_sent && claudeFormFor === state.url) {
            pollClaude();

            return;
        }

        if (!state.signed_in && !state.pending && claudeCommandFor !== null && claudeCommandFor === state.command) {
            awaitSignIn();

            return;
        }

        claudeActions.textContent = '';
        claudeFormFor = null;
        claudeCommandFor = null;

        if (state.signed_in && !state.pending) {
            var how = state.method === 'browser' ? 'Signed in from this page' : 'Signed in on the server';
            var until = state.expires_at ? ', until ' + new Date(state.expires_at * 1000).toLocaleDateString() : '';
            claudeHead('The AI is connected', 'ok', 'Ready', how + until + '.');
            claudeStatus.textContent = 'Every request on this site uses this Claude subscription.';
            setClaudeLine('AI connected', 'ok', true);

            if (isOwner && state.method === 'browser') {
                var signOut = button('Sign out of Claude', '', function () {
                    api('/api/claude/logout', { method: 'POST', body: {} }).then(renderClaude);
                }, 'logout');
                // Settings opens with the keyboard on its first button, and never on this one.
                signOut.setAttribute('data-not-first', '');
                claudeActions.appendChild(signOut);
            }

            return;
        }

        if (state.pending) {
            setClaudeLine('Signing in to the AI', 'warn', false);
            claudeHead('Connect the AI', 'accent', 'Signing in', 'Uses your own Claude subscription.');

            if (!state.url) {
                claudeStatus.textContent = 'Starting the sign-in. This takes a few seconds.';
            } else if (state.code_sent) {
                claudeStatus.textContent = 'Checking the code.';
            } else {
                claudeStatus.textContent = 'Three steps, about a minute:';
                var steps = el('ol', 'steps');
                steps.appendChild(el('li', null, 'Open the Claude sign-in page and sign in with your Claude account.'));
                steps.appendChild(el('li', null, 'Copy the code it shows.'));
                steps.appendChild(el('li', null, 'Paste it below and press Finish sign-in.'));
                claudeActions.appendChild(steps);

                var link = el('a', 'btn-secondary btn-full');
                link.appendChild(icon('external'));
                link.appendChild(el('span', null, 'Open the Claude sign-in page'));
                link.href = state.url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                claudeActions.appendChild(link);

                var form = document.createElement('form');
                var field = el('div', 'field');
                var label = el('label', null, 'Code from the Claude sign-in page');
                var input = document.createElement('input');
                input.type = 'text';
                input.id = 'claude-code';
                input.className = 'text-input';
                input.autocomplete = 'off';
                input.spellcheck = false;
                label.htmlFor = 'claude-code';
                field.appendChild(label);
                field.appendChild(input);
                form.appendChild(field);
                var finish = el('button', 'btn-primary btn-full', 'Finish sign-in');
                finish.type = 'submit';
                form.appendChild(finish);
                form.addEventListener('submit', function (event) {
                    event.preventDefault();

                    if (input.value.trim() === '') {
                        input.focus();

                        return;
                    }

                    claudeFormFor = null;
                    api('/api/claude/login/finish', { method: 'POST', body: { code: input.value.trim() } })
                        .then(renderClaude)
                        .catch(function (error) { claudeStatus.textContent = error.message; });
                });
                claudeActions.appendChild(form);
                claudeFormFor = state.url;
            }

            claudeActions.appendChild(button('Cancel the sign-in', 'quiet', function () {
                api('/api/claude/login/cancel', { method: 'POST', body: {} }).then(renderClaude);
            }));

            pollClaude();

            return;
        }

        // `wgl demo --recorded` with nobody signed in: requests can be sent, and the server answers
        // what its recordings cover and says what it can do to anything else.
        if (state.recorded === 1) {
            setClaudeLine('Not signed in. This demo plays recorded answers.', 'warn', true, true);
            claudeHead('The AI is not signed in', 'warn', 'Not signed in', 'This demo plays recorded answers.');
            claudeStatus.textContent = state.last_error
                || 'They cover a few requests only.' + (isOwner ? ' Sign in to ask for anything else.' : '');
        } else {
            setClaudeLine('AI not signed in', 'warn', false);
            claudeHead(isOwner ? 'Connect the AI to start editing' : 'The AI is not signed in', 'warn', 'Not signed in',
                'Uses your own Claude subscription.');
            claudeStatus.textContent = state.last_error
                ? state.last_error
                : 'The AI is not signed in, so it cannot work yet.';
        }

        if (!isOwner) {
            claudeStatus.textContent += ' Ask the person who set up Webgentic here to sign it in.';

            return;
        }

        if (!state.browser_sign_in) {
            if (!state.command) {
                claudeStatus.textContent += ' On the server, sign in with: php bin/wgl claude:login';

                return;
            }

            claudeStatus.textContent = (state.recorded === 1 ? 'To ask for anything else, run' : 'Run')
                + ' this on your server to sign in. This page notices when it is done.';
            var row = el('div', 'inline-form code-row');
            row.appendChild(el('code', 'site-code site-code-whole', state.command));
            var copy = el('button', 'btn-secondary', 'Copy');
            copy.type = 'button';
            copy.addEventListener('click', function () {
                copyText(state.command).then(function () { copied(copy); }, function () {});
            });
            row.appendChild(copy);
            claudeActions.appendChild(row);
            claudeCommandFor = state.command;
            claudeAsks = 0;
            awaitSignIn();

            return;
        }

        claudeActions.appendChild(button('Sign in to Claude', 'primary wide', function () {
            claudeStatus.textContent = 'Starting the sign-in.';
            api('/api/claude/login', { method: 'POST', body: {} })
                .then(renderClaude)
                .catch(function (error) { claudeStatus.textContent = error.message; });
        }));
    }

    function pollClaude(wait) {
        if (claudePoll !== null) {
            return;
        }

        claudePoll = window.setTimeout(function () {
            claudePoll = null;

            // A page nobody is looking at does not keep asking, so it does not keep them signed in.
            if (claudeCommandFor !== null && document.hidden) {
                pollClaude(wait);

                return;
            }

            claudeAsks++;
            loadClaude();
        }, wait || 2000);
    }

    // The command is run somewhere else, so the page asks until it sees the sign-in: for half an
    // hour, because each question also keeps the person's session alive.
    function awaitSignIn() {
        if (claudeAsks < 360) {
            pollClaude(5000);
        } else {
            claudeStatus.textContent = 'Run this on your server to sign in, then reload this page.';
        }
    }

    function loadClaude() {
        api('/api/claude').then(renderClaude).catch(function () {
            var waiting = claudeCommandFor !== null;
            claudeCommandFor = null;
            claudeStatus.textContent = 'The AI sign-in state could not be read.';
            setClaudeLine('AI status unknown', 'err', false);

            if (waiting) {
                pollClaude(5000);
            }
        });
    }

