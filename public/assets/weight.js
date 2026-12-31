/*
 * Webgentic Local: how much heavier or lighter a draft makes the site's files. checks.js loads
 * this when a draft is first shown and puts the answer in its fold.
 *
 * It counts the bytes of the draft's own files, from the server's copy of each before and after.
 * What a page, a template or a stylesheet loads is not read, so nothing is said of it. Nor of
 * time, nor of the rest of the page. Plain ES5, no build step.
 */
(function () {
    'use strict';

    // weight-rule: start
    // What has to be measured for a draft, or null when it holds nothing with a weight:
    // `files` are its pictures, fonts, styles and scripts, `asks` the versions of them to read.
    function weightPlan(diffs) {
        // Each file is downloaded whole, and the server answers one request at a time.
        var MOST = 10;
        var KIND = /\.(?:jpe?g|jfif|png|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|css|m?js)$/i;
        var held = diffs.filter(function (diff) { return KIND.test(diff.path); });
        var asks = [];

        if (!held.length) {
            return null;
        }

        if (held.length <= MOST) {
            held.forEach(function (diff) {
                ['before', 'after'].forEach(function (version) {
                    if (diff.operation !== (version === 'before' ? 'add' : 'delete')) {
                        asks.push({ path: diff.path, version: version });
                    }
                });
            });
        }

        return { files: held.map(function (diff) { return diff.path; }), asks: asks, many: held.length > MOST };
    }

    // The answer, from the sizes in the order they were asked for: { bytes, files }, or
    // { missing, why } when any one of them is not known. There is no sum of the rest.
    function weightSum(plan, sizes) {
        var missing = plan.asks.filter(function (ask, at) { return typeof sizes[at] !== 'number'; })
            .map(function (ask) { return ask.path; })
            .filter(function (path, at, all) { return all.indexOf(path) === at; });

        if (plan.many || missing.length) {
            return { missing: plan.many ? plan.files : missing, why: plan.many ? 'too many files to measure here.' : 'the server did not give its size.' };
        }

        return {
            files: plan.files,
            bytes: plan.asks.reduce(function (sum, ask, at) { return sum + (ask.version === 'after' ? sizes[at] : -sizes[at]); }, 0)
        };
    }
    // weight-rule: end

    // Measure a draft and hand the answer to `then`. The files are read one after another, so
    // that a press is never behind more than one of them, and no further once `wanted` says no.
    function measure(address, diffs, wanted, then) {
        var plan = weightPlan(diffs);
        var sizes = [];

        function next() {
            var ask = plan.asks[sizes.length];

            if (!wanted()) {
                return;
            }

            if (!ask) {
                then(weightSum(plan, sizes));

                return;
            }

            window.fetch(address + '?version=' + ask.version + '&path=' + encodeURIComponent(ask.path), { credentials: 'same-origin', redirect: 'error' }).then(function (answer) {
                // The whole file or nothing: not a part of it, and not a page that came instead.
                return answer.status === 200 && /^application\/octet-stream\b/i.test(answer.headers.get('Content-Type') || '') ? answer.blob() : null;
            }).then(function (blob) { return blob ? blob.size : null; }, function () { return null; }).then(function (size) {
                sizes.push(size);
                next();
            });
        }

        if (plan) {
            next();
        }
    }

    window.WebgenticWeight = Object.freeze({ measure: measure });
}());
