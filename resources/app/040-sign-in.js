    /* In this part: Claiming a new install, signing in, and starting the interface. */
    /* ----------------------------------------------------------------- claim -- */

    var claimForm = document.getElementById('claim-form');

    if (claimForm) {
        // The link from the installer carries the code after a #, which no server is ever sent.
        // It leaves the address bar at once, so it is not in the history or a screenshot either.
        var claimCode = /^#claim=([A-Za-z0-9-]{16,80})$/.exec(window.location.hash);

        if (claimCode) {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
            claimForm.elements.code.value = claimCode[1];
            claimForm.elements.code.closest('.field').hidden = true;
            claimForm.parentNode.querySelector('.hint').hidden = true;
            document.getElementById('claim-lead').textContent = 'Choose the email address and password you will sign in with.';
            claimForm.elements.email.focus();
        }

        claimForm.addEventListener('submit', function (event) {
            event.preventDefault();
            show('claim-error', '');

            var data = new FormData(claimForm);

            api('/auth/claim', {
                method: 'POST',
                body: {
                    code: data.get('code'),
                    email: data.get('email'),
                    password: data.get('password')
                }
            }).then(function () {
                window.location.reload();
            }).catch(function (error) {
                show('claim-error', 'Could not make your account. ' + error.message);
                // A link that has run out needs a new code, so the box for one comes back.
                claimForm.elements.code.closest('.field').hidden = false;
                claimForm.parentNode.querySelector('.hint').hidden = false;
            });
        });
    }

    /* --------------------------------------------------------------- sign in -- */

    var loginForm = document.getElementById('login-form');

    if (loginForm) {
        loginForm.addEventListener('submit', function (event) {
            event.preventDefault();
            show('login-error', '');

            var data = new FormData(loginForm);

            api('/auth/login', {
                method: 'POST',
                body: { email: data.get('email'), password: data.get('password') }
            }).then(function () {
                window.location.reload();
            }).catch(function (error) {
                // One message for every failure. The server does not say which addresses
                // exist, and this code should not either. The email stays; the password goes.
                loginForm.elements.password.value = '';
                show('login-error', error.status === 429 || error.status === 403
                    ? 'Could not sign in. ' + error.message
                    : 'Could not sign in. That email address and password do not match an account here.');
            });
        });
    }

    var logoutForm = document.getElementById('logout-form');

    if (logoutForm) {
        logoutForm.addEventListener('submit', function (event) {
            event.preventDefault();
            api('/auth/logout', { method: 'POST', body: {} }).then(function () {
                window.location.reload();
            });
        });
    }

    /* ------------------------------------------------------------------- app -- */

    var app = document.getElementById('transcript');

    if (!app) {
        return;
    }

    var reviewPanel = document.getElementById('review');
    var welcome = document.getElementById('welcome');
    var scroller = document.getElementById('scroll');
    var prompt = document.getElementById('prompt');
    var sendButton = document.getElementById('send-button');
    var stopButton = document.getElementById('stop-button');
    var headerTitle = document.getElementById('header-title');
    var headerWhere = document.getElementById('header-where');
    var headerNew = document.getElementById('header-new');

    // On the website the W, or the name of what is open, stands in the middle, and History and New
    // chat are at the left of it. Moved, not only drawn there: Tab goes in the order that is seen.
    if (inDock) {
        (function () {
            var left = document.querySelector('.header-left');
            var middle = el('div', 'header-middle');
            middle.appendChild(left.querySelector('.header-brand'));
            middle.appendChild(left.querySelector('.header-identity'));
            left.insertBefore(document.getElementById('choice-history'), headerNew);
            left.parentNode.insertBefore(middle, left.nextSibling);
            headerTitle.tabIndex = -1;
        }());
    }

    var chipsBox = document.getElementById('composer-chips');
    var pointedSlot = document.getElementById('pointed-slot');

    signedIn = api('/api/me');
    signedIn.then(function (me) {
        csrf = me.csrf || '';
        isOwner = !!(me.user && me.user.is_owner);
        setText(document.getElementById('account-user'), (me.user && me.user.email) || '');
        hasLibrary = /^wordpress/i.test(me.cms || '');
        setText(document.getElementById('site-kind'), !me.cms ? '' : (/site$/i.test(me.cms) ? me.cms : me.cms + ' site'));
        var listed = loadConversations();
        var changesLoaded = listed.then(loadChanges, loadChanges);
        loadClaude();

        // Back on the conversation the person was in, for example after the drawer reloaded
        // the page to show a published change. A link to one change (#change=12) goes there
        // instead.
        var saved = parseInt(recall('conversation') || '', 10);
        var linked = /^#change=(\d+)$/.exec(window.location.hash || '');

        if (linked) {
            changesLoaded.then(function () {
                openLinkedChange(Number(linked[1]));
            });
            restoreDraft();
        } else if (saved > 0) {
            openConversation(saved, Number(recall('held-chat')) === saved);
        } else {
            restoreDraft();
            sayTurn('none', true);
            listed.then(backToList);
        }

        renderExamples();
        loadSettings();
    }).catch(function () {
        window.location.reload();
    });

