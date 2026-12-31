/*
 * Webgentic Local: Next and Back over the changes of a job, and "2 of 5". Rules only: nothing here
 * draws or asks the server. The drawer and the bar on the page both read them, so there is one
 * count. The list is `changes` of a job (docs/shapes.md); `id` is the step's, which never moves,
 * and `change_id` is its draft of the moment.
 *
 * Runs before app.js. Plain ES5, no build step.
 */
(function () {
    'use strict';

    // wgl:walk:start
    // A number from 1, or 0. An id kept across a reload comes back as text.
    function whole(value) {
        var number = typeof value === 'number' || typeof value === 'string' ? Number(value) : 0;

        return number > 0 && number % 1 === 0 ? number : 0;
    }

    // The rows that are a change. Anything else, or no list at all, is an empty list.
    function rows(changes) {
        return (Array.isArray(changes) ? changes : []).filter(function (one) { return !!one && whole(one.id) > 0; });
    }

    // Where the row with this number is, or -1. `field` is id or change_id.
    function at(list, field, number) {
        var wanted = whole(number);

        for (var index = 0; wanted && index < list.length; index++) {
            if (whole(list[index][field]) === wanted) {
                return index;
            }
        }

        return -1;
    }

    // The change of a step, or null.
    function find(changes, id) {
        var list = rows(changes);

        return list[at(list, 'id', id)] || null;
    }

    // The change a draft belongs to now, or null: a draft that was made again has another number.
    function ofDraft(changes, changeId) {
        var list = rows(changes);

        return list[at(list, 'change_id', changeId)] || null;
    }

    // The nearest one that way that is still to be decided or published, or null at the end.
    function nearest(changes, id, way) {
        var list = rows(changes);
        var from = at(list, 'id', id);

        for (var index = from + way; from !== -1 && index >= 0 && index < list.length; index += way) {
            if (list[index].state === 'waiting' || list[index].state === 'kept') {
                return list[index];
            }
        }

        return null;
    }

    function next(changes, id) {
        return nearest(changes, id, 1);
    }

    function back(changes, id) {
        return nearest(changes, id, -1);
    }

    // { at: 2, of: 5 } over the whole list, so that publishing one does not make it "2 of 4".
    function place(changes, id) {
        var list = rows(changes);
        var index = at(list, 'id', id);

        return index === -1 ? null : { at: index + 1, of: list.length };
    }

    // How many are in each state.
    function counts(changes) {
        var sum = { waiting: 0, kept: 0, dropped: 0, published: 0, undone: 0 };

        rows(changes).forEach(function (one) {
            if (Object.prototype.hasOwnProperty.call(sum, one.state)) {
                sum[one.state]++;
            }
        });

        return sum;
    }
    // wgl:walk:end

    window.WebgenticWalk = { find: find, ofDraft: ofDraft, next: next, back: back, place: place, counts: counts };
}());
