    /* In this part: Tablet and phone sizes, outlines round changed parts, and the large before and after. */
    // The preview and the drawer come back on the next page, as after a reload.
    function goToPage(path) {
        write('session', KEY_OPEN, panel.classList.contains('open') ? '1' : null);
        window.location.assign(path);
    }

    barReview.addEventListener('click', function () {
        setOpen(true);
    });

    barHead.insertBefore(versionGroup, barText);
    barTools.appendChild(sizeGroup);
    barTools.appendChild(changesGroup);
    barTools.appendChild(backToLive);
    barTools.id = 'webgentic-bar-tools';
    barTools.hidden = true;
    moreTools.setAttribute('aria-controls', 'webgentic-bar-tools');
    moreTools.addEventListener('click', function () {
        barTools.hidden = !barTools.hidden;
        moreTools.setAttribute('aria-expanded', String(!barTools.hidden));

        if (!barTools.hidden) {
            var firstTool = Array.prototype.filter.call(barTools.querySelectorAll('button'), function (one) {
                return !one.closest('[hidden]');
            })[0];

            if (firstTool) {
                firstTool.focus();
            }
        }

        if (typeof fitBarRoom === 'function') {
            fitBarRoom();
        }
    });
    bar.appendChild(barHead);
    bar.appendChild(barTools);

    // The bar stays clear of an open window that reaches down to it, on the side it does not stand
    // at, and offers the review only while the window is shut.
    function fitBar() {
        var open = panel.classList.contains('open');
        var here = room();
        var at = shape();
        var free = here.wide;

        if (open && onPhone()) {
            free = 0;
        } else if (open && at.y + at.high > here.high - 120) {
            free = place.side === 'left' ? here.wide - at.x - at.wide : at.x;
        }

        bar.style.maxWidth = Math.max(280, Math.min(1000, free - 32)) + 'px';
        barReview.hidden = open;
    }

    window.addEventListener('resize', fitBar);

    /*
     * Phone and tablet: this same page, at that width, in a frame on top of the page. The page
     * in the frame loads this script, which sees it is the copy (see the top of this file) and
     * shows the same preview, from the same tab's storage and the same preview cookie.
     */
    var SIZES = { phone: [390, 844, 'Phone'], tablet: [820, 1180, 'Tablet'] };
    var device = document.createElement('div');
    device.className = 'device';
    device.setAttribute('role', 'dialog');
    device.setAttribute('aria-label', 'This page at phone and tablet sizes');
    var deviceTools = document.createElement('div');
    deviceTools.className = 'tools';
    var deviceSize = document.createElement('span');
    deviceSize.className = 'size';
    var deviceScreen = document.createElement('div');
    deviceScreen.className = 'screen';
    var deviceFrame = null;
    var deviceButtons = {};
    var lastFocus = null;

    // The same three sizes as on the bar: Computer closes this and goes back to the page itself.
    var deviceChoices = document.createElement('div');
    deviceChoices.className = 'seg';
    deviceChoices.setAttribute('role', 'group');
    deviceChoices.setAttribute('aria-label', 'Size');
    var deviceComputer = toolButton('Computer', 'computer');
    deviceComputer.setAttribute('aria-pressed', 'false');
    deviceComputer.addEventListener('click', function () {
        closeDevice();
    });
    deviceChoices.appendChild(deviceComputer);

    ['tablet', 'phone'].forEach(function (name) {
        var choice = toolButton(SIZES[name][2], name);
        choice.setAttribute('aria-pressed', 'false');
        choice.addEventListener('click', function () {
            showDevice(name);
        });
        deviceButtons[name] = choice;
        deviceChoices.appendChild(choice);
    });

    deviceTools.appendChild(deviceChoices);
    var deviceClose = toolButton('Close', 'close');
    deviceClose.addEventListener('click', function () {
        closeDevice();
    });
    deviceTools.appendChild(deviceSize);
    deviceTools.appendChild(deviceClose);
    device.appendChild(deviceTools);
    device.appendChild(deviceScreen);

    function fitDevice(name) {
        var size = SIZES[name];
        var room = Math.max(320, window.innerHeight - 100);
        var height = Math.min(size[1], room);
        var width = Math.min(size[0], window.innerWidth - 24);
        deviceScreen.style.width = (width + 20) + 'px';
        deviceScreen.style.height = (height + 20) + 'px';
        deviceScreen.style.flex = '0 0 auto';
        deviceSize.textContent = width + ' by ' + height + ' pixels';
    }

    function showDevice(name) {
        if (!device.classList.contains('on')) {
            lastFocus = document.activeElement;
        }

        Object.keys(deviceButtons).forEach(function (other) {
            deviceButtons[other].setAttribute('aria-pressed', other === name ? 'true' : 'false');
        });
        Object.keys(sizeButtons).forEach(function (other) {
            sizeButtons[other].setAttribute('aria-pressed', other === name ? 'true' : 'false');
        });

        if (!deviceFrame) {
            deviceFrame = document.createElement('iframe');
            deviceFrame.name = 'webgentic-device';
            deviceFrame.title = 'This page at a smaller size';
            deviceFrame.addEventListener('load', function () {
                var shown = false;

                try {
                    shown = !!deviceFrame.contentWindow.document && deviceFrame.contentWindow.location.href !== 'about:blank';
                } catch (e) {
                    shown = false;
                }

                if (!shown) {
                    var blocked = document.createElement('p');
                    blocked.className = 'blocked';
                    blocked.textContent = 'This site does not let its pages open in a frame, so the sizes cannot be shown here. '
                        + 'Narrow the browser window, or use your browser\'s device view, to see it at phone width.';
                    deviceScreen.textContent = '';
                    deviceScreen.appendChild(blocked);
                    deviceFrame = null;
                }
            });
            deviceFrame.src = window.location.href.split('#')[0];
            deviceScreen.textContent = '';
            deviceScreen.appendChild(deviceFrame);
        }

        fitDevice(name);
        device.classList.add('on');
        deviceButtons[name].focus();
    }

    function closeDevice() {
        device.classList.remove('on');
        deviceScreen.textContent = '';
        deviceFrame = null;
        Object.keys(sizeButtons).forEach(function (other) {
            sizeButtons[other].setAttribute('aria-pressed', other === 'computer' ? 'true' : 'false');
        });

        if (lastFocus && lastFocus.focus) {
            lastFocus.focus();
        }
    }

    sizeButtons.computer.addEventListener('click', function () {
        if (device.classList.contains('on')) {
            closeDevice();
        }
    });
    sizeButtons.tablet.addEventListener('click', function () {
        showDevice('tablet');
    });
    sizeButtons.phone.addEventListener('click', function () {
        showDevice('phone');
    });

    // Outlines round the parts of the page the preview changed, drawn over the page.
    var marks = document.createElement('div');

    root.appendChild(rise);
    root.appendChild(launch);
    root.appendChild(saying);
    root.appendChild(saysAloud);
    root.appendChild(veil);
    root.appendChild(zone);
    root.appendChild(panel);
    root.appendChild(box);
    root.appendChild(pointBox);
    root.appendChild(hint);
    root.appendChild(bar);
    root.appendChild(marks);
    root.appendChild(device);

    var frame = null;

    function frameUrl() {
        return base + '/?dock=1';
    }

    // On the full page the interface is beside the website and there is nothing to open: what
    // waits for the drawer to be open goes ahead.
    function drawerOpen() {
        return framed ? welcomed : panel.classList.contains('open');
    }

    // A frame that nobody has answered (a preview, an embed, a stranger's page) behaves as if
    // this file were not there: no key or link of the page is taken from it.
    function unanswered() {
        return framed && !welcomed;
    }

    function ensureFrame() {
        if (framed || frame) {
            return;
        }

        frame = document.createElement('iframe');
        frame.title = 'Webgentic';
        frame.src = frameUrl();
        // To copy a command for the owner, and to dictate a request; nothing else.
        frame.setAttribute('allow', 'clipboard-write; microphone');
        frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        panel.appendChild(frame);
    }

    // The wide report goes: the drawer closed, or the person needs to see the page behind it.
    // The drawer is told, so it does not go on showing a report in its usual width.
    function endReport() {
        if (panel.classList.contains('wide')) {
            panel.classList.remove('wide');
            send('report-closed');
        }
    }

    // The large before and after, and back to the corner. `told`: the interface asked for it itself.
    function setLarge(on, told) {
        // Asked for as the window was being closed: a page under a veil with nothing on it would be stuck.
        if (on && !panel.classList.contains('open')) {
            send('large-closed');

            return;
        }

        if (panel.classList.contains('large') === on) {
            return;
        }

        panel.classList.toggle('large', on);
        veil.classList.toggle('on', on);

        if (!on && !told) {
            send('large-closed');
        }
    }

    veil.addEventListener('click', function () {
        setLarge(false);
    });

