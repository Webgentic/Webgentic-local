    /* In this part: More ways to decide: publish later, share a link, change a file by hand. */
    /* ------------------------------------------------ more ways to decide (0.4) -- */

    // "Try it live": publish now, and it undoes itself after a while unless it is kept.
    var TRIALS = [[900, '15 minutes'], [3600, 'an hour'], [86400, 'a day']];

    /*
     * The other answer to "when?" in Publish later: live now, for a while. Its own button says so and
     * presses Publish with that length. The length counts for that press alone, so Publish on the
     * card always means to stay. It is off whenever Publish is.
     */
    function trialPicker(approve) {
        var row = el('div', 'trial-row');
        var label = el('label', 'field-label', 'Try it live first');
        label.setAttribute('for', 'trial-choice');
        var select = el('select', 'text-input trial-select');
        select.id = 'trial-choice';
        select.setAttribute('aria-describedby', 'trial-help');
        var pressed = 0;

        TRIALS.forEach(function (choice) {
            var option = el('option', null, 'For ' + choice[1]);
            option.value = String(choice[0]);
            option.selected = choice[0] === 3600;
            select.appendChild(option);
        });

        var go = button('Publish for an hour', '', function () {
            pressed = Number(select.value) || 0;
            approve.click();
            pressed = 0;
        }, 'restore');
        var follow = function () { go.disabled = approve.disabled; };
        select.addEventListener('change', function () {
            relabel(go, 'Publish for ' + TRIALS.filter(function (choice) { return String(choice[0]) === select.value; })[0][1]);
        });
        new MutationObserver(follow).observe(approve, { attributes: true, attributeFilter: ['disabled'] });
        follow();

        var note = el('p', 'field-note', 'This button puts it live now, and it undoes itself at the end unless you press Keep it. History shows the time left. The main Publish button puts it live to stay.');
        note.id = 'trial-help';
        var press = el('div', 'card-actions');
        press.appendChild(go);
        row.appendChild(label);
        row.appendChild(select);
        row.appendChild(press);
        row.appendChild(note);

        return { row: row, seconds: function () { return pressed; } };
    }

    // A value for <input type="datetime-local"> in the person's own time zone.
    function localInputValue(seconds) {
        var d = new Date(seconds * 1000);

        function two(n) {
            return (n < 10 ? '0' : '') + n;
        }

        return d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate()) + 'T' + two(d.getHours()) + ':' + two(d.getMinutes());
    }

    // Tomorrow at nine in the morning: the time most people mean by "later".
    function tomorrowMorning() {
        var d = new Date();
        d.setDate(d.getDate() + 1);
        d.setHours(9, 0, 0, 0);

        return Math.floor(d.getTime() / 1000);
    }

    // Lines above the review that say how this change is waiting: its timer failed, someone
    // handed it to you, or you handed it over.
    function reviewNotices(change) {
        var nodes = [];

        if (change.schedule_error) {
            nodes.push(el('p', 'review-alert', String(change.schedule_error)));
        }

        if (change.mine === false && change.asked_by) {
            nodes.push(el('p', 'review-handed', change.asked_by + ' handed this change to you to publish.'));
        } else if (change.handed_to && change.handed_name) {
            nodes.push(el('p', 'review-handed', 'Handed to ' + change.handed_name + ' to publish' + (change.handed_at ? ', ' + when(change.handed_at) : '') + '.'));
        }

        return nodes;
    }

    /*
     * Under Publish and Reject: publish it at a set time; send a link to someone without an
     * account for a yes; hand it to the owner. Folded until opened, so the main choice stays
     * the one in front.
     *
     * how: { files(), confirmLarge(), yes(), canPublish, trial, reload() }
     */
    function reviewMore(changeId, change, data, how) {
        var box = el('details', 'review-more');
        var waitingAnswers = 0;
        var allAnswers = 0;
        var summary = el('summary', 'review-more-summary');
        box.appendChild(summary);

        // The part More was asked for; with none asked for, the ones with something to say (a time
        // set, an answer, a hand-over).
        var asked = '';

        box.showPart = function (name) {
            asked = name;
            sum();
            box.open = true;
            var part = box.querySelector('[data-part="' + name + '"]');

            if (part) {
                part.scrollIntoView({ block: 'nearest' });
                var first = part.querySelector('input:not([readonly]), select, button');

                if (first) {
                    first.focus({ preventScroll: true });
                }
            }
        };

        function showsPart(name) {
            return asked === name || (name === 'later' && !!change.publish_at) || (name === 'share' && allAnswers > 0)
                || (name === 'hand' && !!change.handed_to);
        }

        function sum() {
            var parts = [];

            Array.prototype.forEach.call(box.querySelectorAll('[data-part]'), function (part) {
                part.hidden = !showsPart(part.getAttribute('data-part'));
            });

            if (how.canPublish && showsPart('later')) {
                parts.push(change.publish_at ? 'Publishes ' + when(change.publish_at) : 'Publish later');
            }

            if (data.can_share && showsPart('share')) {
                parts.push(waitingAnswers ? 'Answers (' + waitingAnswers + ' new)'
                    : allAnswers ? 'Ask for a yes (' + (allAnswers === 1 ? '1 answer' : allAnswers + ' answers') + ')' : 'Ask someone for a yes');
            }

            if (data.can_hand_over && change.mine !== false && showsPart('hand')) {
                parts.push(change.handed_to ? 'Handed to the owner' : 'Hand to the owner');
            }

            setText(summary, parts.join(', '));
            box.hidden = parts.length === 0;
            // The box is called what its one part is called: saying it twice says nothing.
            Array.prototype.forEach.call(box.querySelectorAll('.more-heading'), function (heading) {
                heading.hidden = parts.length === 1 && heading.textContent === parts[0];
            });
        }

        // 1. Publish later.
        if (how.canPublish) {
            var later = el('section', 'more-part');
            later.setAttribute('data-part', 'later');
            later.appendChild(el('h3', 'more-heading', 'Publish later'));
            var laterNote = el('p', 'field-note');
            laterNote.setAttribute('role', 'status');
            var laterLabel = el('label', 'field-label', 'Day and time');
            laterLabel.setAttribute('for', 'publish-at-' + changeId);
            var laterInput = el('input', 'text-input when-input');
            laterInput.type = 'datetime-local';
            laterInput.id = 'publish-at-' + changeId;
            laterInput.value = localInputValue(change.publish_at || tomorrowMorning());
            var laterRow = el('div', 'card-actions');
            var setLater = button('Publish then', '', function () {
                var at = Math.floor(new Date(laterInput.value).getTime() / 1000);

                if (!at) {
                    setText(laterNote, 'Choose a day and a time.');

                    return;
                }

                if (how.files() === null) {
                    setText(laterNote, 'Choose a file to publish first.');

                    return;
                }

                setLater.disabled = true;
                var body = { what: 'publish', at: at, files: how.files(), confirm_large: how.confirmLarge(), yes: how.yes(), print: change.print };
                api('/api/changes/' + changeId + '/schedule', { method: 'POST', body: body }).then(function (result) {
                    change.publish_at = result.publish_at;
                    change.schedule_error = null;
                    showLater();
                    loadChanges();
                }).catch(function (error) {
                    setText(laterNote, error.message);

                    if ((error.data || {}).another_draft) {
                        addNotice('No time was set', error.message);
                        openReview(changeId);
                    }
                }).then(function () {
                    setLater.disabled = false;
                    setLater.focus();
                });
            }, 'clock');
            var stopLater = button('Cancel the timer', 'quiet', function () {
                stopLater.disabled = true;
                api('/api/changes/' + changeId + '/schedule', { method: 'POST', body: { what: 'publish', at: null } }).then(function () {
                    change.publish_at = null;
                    showLater();
                    loadChanges();
                }).catch(function (error) {
                    setText(laterNote, error.message);
                }).then(function () {
                    stopLater.disabled = false;
                    (stopLater.hidden ? setLater : stopLater).focus();
                });
            });

            function showLater() {
                stopLater.hidden = !change.publish_at;
                relabel(setLater, change.publish_at ? 'Change the time' : 'Publish then');
                setText(laterNote, change.publish_at
                    ? 'Publishes by itself on ' + fullWhen(change.publish_at) + ', with the same checks as pressing Publish. You can still publish or discard it now.'
                    : 'It goes live by itself at that time, with the same checks as pressing Publish. Nothing changes until then.');
                sum();
            }

            laterRow.appendChild(setLater);
            laterRow.appendChild(stopLater);
            later.appendChild(laterLabel);
            later.appendChild(laterInput);
            later.appendChild(laterRow);
            later.appendChild(laterNote);

            if (how.trial) {
                later.appendChild(how.trial);
            }

            box.appendChild(later);
            showLater();
        }

        // 2. Ask someone for a yes: a link for a person without an account.
        if (data.can_share) {
            var share = el('section', 'more-part');
            share.setAttribute('data-part', 'share');
            share.appendChild(el('h3', 'more-heading', 'Ask someone for a yes'));
            share.appendChild(el('p', 'field-note', 'A link that shows this change in plain words, without code or file names, to someone '
                + 'without an account, such as a client. They can say Looks good or Needs changes. Nothing they do changes the site.'));
            var daysLabel = el('label', 'field-label', 'The link works for');
            daysLabel.setAttribute('for', 'share-days-' + changeId);
            var days = el('select', 'text-input share-days');
            days.id = 'share-days-' + changeId;
            [[3, '3 days'], [7, 'a week'], [14, 'two weeks'], [30, 'a month']].forEach(function (choice) {
                var option = el('option', null, choice[1]);
                option.value = String(choice[0]);
                option.selected = choice[0] === 14;
                days.appendChild(option);
            });
            var shareNote = el('p', 'field-note');
            shareNote.setAttribute('role', 'status');
            var fresh = el('div', 'share-fresh');
            fresh.hidden = true;
            var links = el('ul', 'share-links');
            var answers = el('ul', 'share-answers');
            var make = button('Make a link', '', function () {
                make.disabled = true;
                api('/api/changes/' + changeId + '/shares', { method: 'POST', body: { days: Number(days.value) } }).then(function (result) {
                    fresh.textContent = '';
                    fresh.hidden = false;
                    var urlBox = el('input', 'text-input share-url');
                    urlBox.readOnly = true;
                    urlBox.value = result.url;
                    urlBox.setAttribute('aria-label', 'The link');
                    fresh.appendChild(urlBox);
                    var copy = button('Copy the link', 'primary', function () {
                        copyText(result.url).then(function () {
                            copied(copy, 'Copied');
                        }, function () {
                            urlBox.select();
                        });
                    }, 'copy');
                    fresh.appendChild(copy);
                    fresh.appendChild(el('p', 'field-note', 'This is the only time the link is shown: it is not kept, only a fingerprint of it. '
                        + 'Make another one if it is lost.'));
                    showShares(result);
                    urlBox.select();
                }).catch(function (error) {
                    setText(shareNote, error.message);
                }).then(function () {
                    make.disabled = false;
                });
            }, 'link');

            function showShares(result) {
                links.textContent = '';
                answers.textContent = '';
                waitingAnswers = 0;
                allAnswers = (result.answers || []).length;

                (result.links || []).forEach(function (link) {
                    var row = el('li', 'share-link' + (link.open ? '' : ' stopped'));
                    row.appendChild(el('span', null, (link.open ? 'Link made ' + when(link.created_at) + ', works until ' + fullWhen(link.expires_at)
                        : 'Stopped link from ' + when(link.created_at)) + '. ' + (link.views === 1 ? 'Opened once.' : link.views ? 'Opened ' + link.views + ' times.' : 'Not opened yet.')));

                    if (link.open) {
                        row.appendChild(button('Stop this link', 'quiet', function (event) {
                            event.currentTarget.disabled = true;
                            api('/api/changes/' + changeId + '/shares/' + link.id + '/stop', { method: 'POST', body: {} })
                                .then(showShares).catch(function (error) { setText(shareNote, error.message); });
                        }));
                    }

                    links.appendChild(row);
                });

                (result.answers || []).forEach(function (answer) {
                    if (answer.new) {
                        waitingAnswers++;
                    }

                    var row = el('li', 'share-answer ' + (answer.verdict === 'yes' ? 'yes' : 'no'));
                    row.appendChild(el('strong', null, (answer.name || 'Someone') + (answer.verdict === 'yes' ? ': Looks good' : ': Needs changes')));
                    row.appendChild(el('span', 'st-muted', ' ' + when(answer.at)));

                    if (answer.comment) {
                        row.appendChild(el('p', 'share-comment', answer.comment));
                    }

                    answers.appendChild(row);
                });

                answers.hidden = !answers.childNodes.length;
                sum();

                if (waitingAnswers) {
                    box.open = true;
                }
            }

            var shareRow = el('div', 'card-actions');
            shareRow.appendChild(make);
            share.appendChild(daysLabel);
            share.appendChild(days);
            share.appendChild(shareRow);
            share.appendChild(fresh);
            share.appendChild(shareNote);
            share.appendChild(answers);
            share.appendChild(links);
            box.appendChild(share);
            api('/api/changes/' + changeId + '/shares').then(showShares).catch(function () {});
        }

        // 3. Hand it to the owner, who publishes it (for a person who is not the owner).
        if (data.can_hand_over && change.mine !== false) {
            var hand = el('section', 'more-part');
            hand.setAttribute('data-part', 'hand');
            hand.appendChild(el('h3', 'more-heading', 'Hand to the owner'));
            var handNote = el('p', 'field-note');
            handNote.setAttribute('role', 'status');
            var handButton = button('Hand to the owner', '', function () {
                handButton.disabled = true;
                api('/api/changes/' + changeId + '/hand-over', { method: 'POST', body: { back: !!change.handed_to } }).then(function (result) {
                    change.handed_to = result.handed_to;
                    change.handed_at = result.handed_at;
                    change.handed_name = result.owner || change.handed_name;
                    showHand();
                    loadChanges();
                }).catch(function (error) {
                    setText(handNote, error.message);
                }).then(function () {
                    handButton.disabled = false;
                });
            }, 'redo');

            function showHand() {
                relabel(handButton, change.handed_to ? 'Take it back' : 'Hand to the owner');
                setText(handNote, change.handed_to
                    ? 'The owner sees it in their list and can publish or discard it. You can still change it or take it back.'
                    : 'The owner sees it waiting for them and decides. Use this when you may not publish, or want a second pair of eyes.');
                sum();
            }

            var handRow = el('div', 'card-actions');
            handRow.appendChild(handButton);
            hand.appendChild(handNote);
            hand.appendChild(handRow);
            box.appendChild(hand);
            showHand();
        }

        sum();

        return box;
    }

    /*
     * Detailed view: change a file of a waiting change by hand, in the drawer. The file is
     * fetched as it will read once published, edited in a plain text box, and saved back into
     * the change, which is checked again (secrets, syntax) before it can be published.
     */
    function editFileForm(changeId, diff, opener) {
        var form = el('form', 'edit-file-form');
        form.noValidate = true;
        var id = 'edit-file-' + changeId + '-' + Math.random().toString(36).slice(2, 8);
        var label = el('label', 'field-label', 'Edit ' + diff.path);
        label.setAttribute('for', id);
        var area = el('textarea', 'text-input code-input edit-file-input');
        area.id = id;
        area.spellcheck = false;
        area.rows = 18;
        area.value = 'Loading…';
        area.disabled = true;
        var note = el('p', 'field-note', 'Your edit replaces the file in this change. The checks run again before it can be published.');
        note.setAttribute('role', 'status');
        var save = button('Save into this change', 'primary');
        save.type = 'submit';
        save.disabled = true;
        var cancel = button('Cancel', 'quiet', function () {
            form.remove();
            opener.focus();
        });
        var row = el('div', 'card-actions');
        row.appendChild(save);
        row.appendChild(cancel);
        form.appendChild(label);
        form.appendChild(area);
        form.appendChild(row);
        form.appendChild(note);

        fetch(base + '/api/changes/' + changeId + '/file?path=' + encodeURIComponent(diff.path), { credentials: 'same-origin' })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('The file could not be read.');
                }

                return response.text();
            }).then(function (text) {
                area.value = text;
                area.disabled = false;
                save.disabled = false;
                area.focus();
            }).catch(function (error) {
                area.value = '';
                setText(note, error.message);
            });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            save.disabled = true;
            setText(note, 'Saving and checking…');
            api('/api/changes/' + changeId + '/edit-file', { method: 'POST', body: { path: diff.path, content: area.value } }).then(function (result) {
                if (!result.changed) {
                    setText(note, 'Nothing was different, so nothing changed.');
                    save.disabled = false;

                    return;
                }

                openReview(changeId);
                loadChanges();
            }).catch(function (error) {
                save.disabled = false;
                setText(note, error.message);
            });
        });

        return form;
    }

    // The card of a draft that has just been made moves in (.just-arrived). Drawn again during the
    // movement it goes on; the class goes at its end, or a view that closes would start it again.
    // `arrived` is 'next' or 'back' for a card a person went to: it comes from that side.
    function markArrival(changeId, arrived, status) {
        if (arrived && status === 'proposed') {
            reviewPanel.classList.remove('from-next', 'from-back');
            reviewPanel.classList.add('just-arrived');

            if (arrived === 'next' || arrived === 'back') {
                reviewPanel.classList.add('from-' + arrived);
            }
        } else if (Number(changeId) !== Number(reviewChangeId) || status !== 'proposed') {
            reviewPanel.classList.remove('just-arrived', 'from-next', 'from-back');
        }
    }

    ['animationend', 'animationcancel'].forEach(function (name) {
        reviewPanel.addEventListener(name, function (event) {
            if (event.target === reviewPanel) {
                reviewPanel.classList.remove('just-arrived', 'from-next', 'from-back');
            }
        });
    });

