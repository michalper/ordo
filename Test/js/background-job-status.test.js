'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const MODULE_PATH = 'view/adminhtml/web/js/background-job-status.js';

/**
 * @param {Object} [attrs] extra/overriding data-* attributes for the panel
 */
function panelHtml(attrs) {
    const all = Object.assign({
        'data-background-job-status-url': '/admin/ordo/reordercycle/recalculatestatus',
        'data-background-job-status': 'idle',
        'data-background-job-finished-at': '2026-01-01 10:00:00',
        'data-background-job-result': 'Recalculated 4 reorder cycle(s).'
    }, attrs || {});
    const attrHtml = Object.keys(all).map(function (name) {
        return name + '="' + all[name] + '"';
    }).join(' ');

    return '<div class="ordo-background-job" ' + attrHtml + '>'
        + '<a data-background-job-run="1" href="#">Recalculate Now</a>'
        + '<span data-background-job-text="1"></span>'
        + '</div>';
}

function jsonResponse(data) {
    return Promise.resolve({ok: true, json: function () { return Promise.resolve(data); }});
}

/**
 * Each status poll answers the next entry of `responses` (a function entry is called, so it can
 * reject or answer non-OK). Records every call.
 */
function stubFetch(responses) {
    const calls = [];

    global.fetch = function (url, init) {
        calls.push({url: url, init: init});
        const next = responses.shift();

        return typeof next === 'function' ? next() : jsonResponse(next);
    };

    return calls;
}

/**
 * Makes the module's timers fire immediately and records the requested delays; `clock.now` is
 * advanced by each delay, so the 10-minute cut-off can be reached without waiting.
 */
function instantTimers(api) {
    const clock = {now: 1000000, delays: [], cleared: []};

    api.timers.setTimeout = function (fn, ms) {
        clock.delays.push(ms);
        clock.now += ms;
        fn();

        return clock.delays.length;
    };
    api.timers.clearTimeout = function (id) {
        clock.cleared.push(id);
    };
    api.timers.now = function () {
        return clock.now;
    };

    return clock;
}

function statusText() {
    return global.$('[data-background-job-text]').text();
}

function panel() {
    return global.$('.ordo-background-job');
}

QUnit.module('Ordo_Automation/js/background-job-status', function () {
    QUnit.test('page load shows when the job last finished and its result', function (assert) {
        loadModule(MODULE_PATH, panelHtml());

        assert.strictEqual(statusText(), 'Last run from this page: 2026-01-01 10:00:00 UTC - Recalculated 4 reorder cycle(s).');
    });

    QUnit.test('a finished run without a result shows only the time', function (assert) {
        loadModule(MODULE_PATH, panelHtml({'data-background-job-result': ''}));

        assert.strictEqual(statusText(), 'Last run from this page: 2026-01-01 10:00:00 UTC');
    });

    QUnit.test('a job never run from the page says so', function (assert) {
        loadModule(MODULE_PATH, panelHtml({'data-background-job-finished-at': '', 'data-background-job-result': ''}));

        assert.strictEqual(statusText(), 'Not run from this page yet.');
    });

    QUnit.test('a panel without a status attribute is treated as idle', function (assert) {
        loadModule(MODULE_PATH, panelHtml({'data-background-job-status': ''}));

        assert.strictEqual(statusText(), 'Last run from this page: 2026-01-01 10:00:00 UTC - Recalculated 4 reorder cycle(s).');
    });

    QUnit.test('init() does nothing without a panel on the page', function (assert) {
        const api = loadModule(MODULE_PATH, '');

        assert.strictEqual(api.init(panel()), null);
    });

    QUnit.test('init() does not poll an idle job', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const calls = stubFetch([]);

        assert.strictEqual(api.init(panel()), null);
        assert.strictEqual(calls.length, 0);
    });

    QUnit.test('a queued job is polled with backoff until it finishes', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({'data-background-job-status': 'queued'}));
        const clock = instantTimers(api);
        const texts = [];
        const calls = stubFetch([
            function () {
                texts.push(statusText());
                return jsonResponse({status: 'queued', finished_at: null, result: null});
            },
            function () {
                texts.push(statusText());
                return jsonResponse({status: 'running', finished_at: null, result: null});
            },
            function () {
                texts.push(statusText());
                return jsonResponse({status: 'idle', finished_at: '2026-01-01 12:00:00', result: 'Recalculated 9 reorder cycle(s).'});
            }
        ]);

        return api.init(panel()).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.deepEqual(texts, [
                'Queued - it runs in the background, you can leave this page.',
                'Queued - it runs in the background, you can leave this page.',
                'Running in the background...'
            ]);
            assert.strictEqual(statusText(), 'Last run from this page: 2026-01-01 12:00:00 UTC - Recalculated 9 reorder cycle(s).');
            assert.deepEqual(clock.delays, [3000, 3000, 3000]);
            assert.strictEqual(calls[0].url, '/admin/ordo/reordercycle/recalculatestatus');
            assert.strictEqual(calls[0].init.credentials, 'same-origin');
        });
    });

    QUnit.test('pollDelay() backs off 3 s -> 5 s -> 10 s', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());

        assert.deepEqual(
            [0, 1, 2, 3, 4, 5, 6, 7, 50].map(api.pollDelay),
            [3000, 3000, 3000, 5000, 5000, 5000, 10000, 10000, 10000]
        );
        assert.strictEqual(api.POLL_TIMEOUT_MS, 600000);
    });

    QUnit.test('polling stops after ten minutes with a check-back-later note', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const clock = instantTimers(api);
        const running = [];
        for (let i = 0; i < 200; i++) {
            running.push({status: 'running', finished_at: null, result: null});
        }
        const calls = stubFetch(running);

        return api.startPolling(panel()).then(function (outcome) {
            assert.strictEqual(outcome, 'timeout');
            assert.strictEqual(statusText(), 'Still running - check back later.');
            assert.true(clock.now - 1000000 >= 600000);
            assert.true(calls.length < 70);
        });
    });

    QUnit.test('a failed status request stops polling and says to reload', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        instantTimers(api);
        stubFetch([function () { return Promise.reject(new Error('network')); }]);

        return api.startPolling(panel()).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(statusText(), 'Could not load the status - reload the page to check.');
        });
    });

    QUnit.test('a request failing after a pending answer ends polling, and polling can start again', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const clock = instantTimers(api);
        const calls = stubFetch([
            {status: 'running', finished_at: null, result: null},
            function () { return Promise.reject(new Error('network')); },
            {status: 'idle', finished_at: '2026-01-01 12:00:00', result: ''}
        ]);

        return api.startPolling(panel()).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(calls.length, 2, 'no further request after the failure');
            assert.deepEqual(clock.delays, [3000, 3000]);
            assert.strictEqual(statusText(), 'Could not load the status - reload the page to check.');

            return api.startPolling(panel());
        }).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(statusText(), 'Last run from this page: 2026-01-01 12:00:00 UTC');
        });
    });

    QUnit.test('a non-OK status response is treated as a failure too', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        instantTimers(api);
        stubFetch([function () { return Promise.resolve({ok: false}); }]);

        return api.startPolling(panel()).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
        });
    });

    QUnit.test('stopPolling() cancels a scheduled poll before it fires', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({'data-background-job-status': 'running'}));
        const calls = stubFetch([]);

        // Page load scheduled a real 3 s timer; stopping clears it before it fires.
        api.stopPolling();
        api.stopPolling();

        assert.strictEqual(calls.length, 0);
        assert.strictEqual(statusText(), 'Running in the background...');
    });

    QUnit.test('a poll answered after stopPolling() changes nothing', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        let fire = null;
        api.timers.setTimeout = function (fn) {
            fire = fn;
            return 1;
        };
        api.timers.clearTimeout = function () {};
        stubFetch([{status: 'idle', finished_at: '2026-01-01 12:00:00', result: 'x'}]);

        const promise = api.startPolling(panel());
        api.stopPolling();
        fire();

        return promise.then(function (outcome) {
            assert.strictEqual(outcome, 'stopped');
            assert.strictEqual(statusText(), 'Last run from this page: 2026-01-01 10:00:00 UTC - Recalculated 4 reorder cycle(s).');
        });
    });

    QUnit.test('a stop between the timer and the answer also ends as stopped', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        instantTimers(api);
        stubFetch([function () {
            api.stopPolling();
            return jsonResponse({status: 'idle', finished_at: '2026-01-01 12:00:00', result: 'x'});
        }]);

        return api.startPolling(panel()).then(function (outcome) {
            assert.strictEqual(outcome, 'stopped');
        });
    });
});
