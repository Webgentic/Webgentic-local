    /* In this part: What a visitor to the page has typed into its forms, so that no reload loses it. */
    // A draft that needs the page loaded again, held while somebody types on the page with the
    // drawer closed: it is shown when they open the drawer.
    var heldPreview = null;

    function typingOnPage() {
        var at = document.activeElement;

        return !!at && (at.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(at.tagName));
    }

    // wgl:fields:start
    // The fields of the website's own page that the person was in since it loaded: what each held
    // when they first came to it (`was`), and whether it was typed in or changed. What a field
    // holds is compared with that and nothing else: the page's own scripts fill fields, and may
    // write the typed words into defaultValue as well (React does).
    // The drawer is only told that there are some, never which ones or what they hold.
    var pageFields = [];

    function pageField(event) {
        var path = event.composedPath ? event.composedPath() : [event.target];
        var field = path[0];

        if (!event.isTrusted || !field || path.indexOf(host) !== -1) {
            return null;
        }

        // Nothing is lost with a search box, and what a password box holds is never kept.
        if (/^(INPUT|TEXTAREA|SELECT)$/.test(field.nodeName)) {
            return /^(search|password)$/.test(field.type) ? null : field;
        }

        // A rich-text box of the page: the whole box, whatever part of it was typed in. Words of
        // the page edited with our own Edit are not a form.
        if (field.isContentEditable) {
            while (field.parentElement && field.parentElement.isContentEditable) {
                field = field.parentElement;
            }

            return active && active.node === field ? null : field;
        }

        return null;
    }

    function fieldKept(field) {
        return pageFields.filter(function (one) { return one.field === field; })[0];
    }

    // What a field holds, as one text: its words, whether it is ticked, or the lines chosen in it.
    function fieldHolds(field) {
        if (field.nodeName === 'SELECT') {
            return Array.prototype.map.call(field.options, function (option, at) { return option.selected ? at : ''; })
                .filter(String).join(',');
        }

        if (/^(checkbox|radio)$/.test(field.type)) {
            return String(field.checked);
        }

        if (/^(INPUT|TEXTAREA)$/.test(field.nodeName)) {
            return field.value;
        }

        if (typeof field.innerHTML !== 'string') {
            return field.textContent;
        }

        // A rich-text box holds more than its words: a picture pasted in, bold, a link's address.
        // Its markup is what is compared, so none of those is lost to a reload either. A box
        // with no letter in it, and nothing but bare line breaks and bare empty paragraphs, is
        // an empty one however that is written: a browser leaves a <br> in a box that was
        // emptied. A paragraph that was given a style or a class is not bare.
        return /[^ \t\n\r\f]/.test(field.textContent) || Array.prototype.some.call(field.querySelectorAll('*'), function (part) {
            return !/^(BR|DIV|P)$/i.test(part.nodeName) || part.attributes.length > 0;
        }) ? field.innerHTML : '';
    }

    // What a field held before a change nobody saw it come to: a browser may give a tick box no
    // focus, and a change of one turns it over. For the others, what the page was written with.
    function heldBefore(field) {
        if (field.nodeName === 'SELECT') {
            var set = Array.prototype.map.call(field.options, function (option, at) { return option.defaultSelected ? at : ''; })
                .filter(String).join(',');

            return set === '' && field.type !== 'select-multiple' ? '0' : set;
        }

        return /^(checkbox|radio)$/.test(field.type) ? String(!field.checked) : field.defaultValue || '';
    }

    // Radio buttons of one name are one answer: choosing one changes another, so what each of
    // them held is read together.
    function answerOf(field) {
        return field.type === 'radio' && field.name && field.form
            ? Array.prototype.filter.call(field.form.elements, function (other) {
                return other.type === 'radio' && other.name === field.name;
            }) : [field];
    }

    function cameTo(field, entered) {
        answerOf(field).forEach(function (each) {
            if (!fieldKept(each)) {
                pageFields.push({ field: each, was: fieldHolds(each), typed: false, entered: entered });
            }
        });
    }

    document.addEventListener('focusin', function (event) {
        var field = pageField(event);
        var one = field && fieldKept(field);

        if (one && !one.typed && field.type !== 'radio') {
            one.was = fieldHolds(field);
            one.entered = true;
        } else if (field && !one) {
            cameTo(field, true);
        }
    }, true);

    document.addEventListener('input', function (event) {
        var field = pageField(event);
        var one = field && fieldKept(field);

        if (one) {
            one.typed = true;
        } else if (field) {
            // Heard before the page's own scripts: defaultValue is still the one from before.
            pageFields.push({ field: field, was: heldBefore(field), typed: true, entered: false });
        }
    }, true);

    // A form that was emptied has nothing left to lose. Heard after the page had its say.
    document.addEventListener('reset', function (event) {
        if (!event.defaultPrevented) {
            pageFields.forEach(function (one) {
                one.typed = one.typed && one.field.form !== event.target;
            });
        }
    });

    // The field somebody was in already as this script came.
    (function () {
        var field = pageField({ isTrusted: true, target: document.activeElement });

        if (field) {
            cameTo(field, false);
        }
    }());

    // A name the browser put in by itself, in a form nobody has been in.
    function browserFilled(one) {
        var own = false;

        try {
            own = !!one.field.matches && one.field.matches(':autofill');
        } catch (e) {
            own = false;
        }

        return own && !(one.entered || pageFields.some(function (other) {
            return other.entered && !!one.field.form && other.field.form === one.field.form;
        }));
    }

    // A form taken off the page has nothing left to lose.
    function pageFieldsChanged() {
        return pageFields.some(function (one) {
            return one.typed && one.field.isConnected && one.field.type !== 'password' && !browserFilled(one)
                && fieldHolds(one.field) !== one.was;
        });
    }
    // wgl:fields:end

    function setOpen(open) {
        if (framed) {
            // "Open the drawer" on the full page brings the chat to the front.
            if (open) {
                send('frame-chat');
            }

            return;
        }

        if (open) {
            ensureFrame();
            setBadge({ reply: false, stopped: false });
        }

        // Closed, the drawer may still follow a request: it takes no focus from the page.
        panel.inert = !open;

        sayBeside('');

        if (!open) {
            endReport();
            setLarge(false);
            // A look being tried is not on the site: it does not stay when the drawer goes.
            lookEnd();
        }

        if (!open) {
            phoneHigh = 0;
        }

        draw();
        panel.classList.toggle('open', open);
        launch.hidden = open;
        launch.setAttribute('aria-expanded', open ? 'true' : 'false');
        write('session', KEY_OPEN, open ? '1' : null);
        applyLayout();
        fitBar();

        if (pointOn) {
            placePoint();
        }

        if (!open) {
            stopPicking(false);
            launch.focus();
        } else if (heldPreview) {
            var held = heldPreview;
            heldPreview = null;
            startPreview(held);
        }
    }

    launch.addEventListener('click', function () {
        if (!launchMoved) {
            setOpen(true);
        }
    });
    saying.addEventListener('click', function () {
        setOpen(true);
    });

    // A link anywhere on the page to #webgentic opens the drawer (the WordPress admin bar has one).
    document.addEventListener('click', function (event) {
        var link = !unanswered() && event.target && event.target.closest ? event.target.closest('a[href$="#webgentic"]') : null;

        if (link && link.hostname === window.location.hostname) {
            event.preventDefault();
            setOpen(!panel.classList.contains('open'));
        }
    });

