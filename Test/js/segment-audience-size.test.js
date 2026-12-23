'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const MODULE_PATH = 'view/adminhtml/web/js/segment-audience-size.js';

const TEXTS = {
    size: 'Matching: %1', notCounted: 'not counted', counting: 'counting', failed: 'failed',
    stillCounting: 'still counting', countedAt: 'counted %1', changedHint: 'changed', previewHint: 'unsaved'
};

/**
 * @param {Object} [attrs] extra/overriding data-* attributes for the panel
 */
function panelHtml(attrs) {
    const all = Object.assign({
        'data-segment-id': '7',
        'data-preview-url': '/admin/ordo/segment/countPreview',
        'data-preview-status-url': '/admin/ordo/segment/countPreviewStatus',
        'data-audience-size-texts': JSON.stringify(TEXTS).replaceAll('"', '&quot;'),
        'data-audience-size-url': '/admin/ordo/segment/audienceSize',
        'data-audience-size-status-url': '/admin/ordo/segment/audienceSizeStatus',
        'data-audience-size-status': 'idle',
        'data-audience-size-size': '4',
        'data-audience-size-computed-at': '2026-01-01 10:00:00'
    }, attrs || {});
    const attrHtml = Object.keys(all).map(function (name) {
        return name + '="' + all[name] + '"';
    }).join(' ');

    return '<div class="ordo-audience-size-panel" ' + attrHtml + '>'
        + '<strong data-audience-size-value="1"></strong>'
        + '<button type="button" data-audience-size-refresh="1">Count</button>'
        + '<a href="/list" data-audience-size-customers="1" hidden>Show</a>'
        + '<span data-audience-size-hint="1"></span>'
        + '</div>';
}

function jsonResponse(data) {
    return Promise.resolve({ok: true, json: function () { return Promise.resolve(data); }});
}

/**
 * Stubs fetch: POSTs answer `postResponse`, GETs (status polls) answer the next entry of
 * `pollResponses` (a function entry is called, so it can reject). Records every call.
 */
function stubFetch(postResponse, pollResponses) {
    const calls = [];

    global.fetch = function (url, init) {
        calls.push({url: url, init: init});

        if (init && init.method === 'POST') {
            return typeof postResponse === 'function' ? postResponse() : jsonResponse(postResponse);
        }

        const next = pollResponses.shift();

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

function valueText() {
    return global.$('[data-audience-size-value]').text();
}

function hintText() {
    return global.$('[data-audience-size-hint]').text();
}

function listOffered() {
    return !global.$('[data-audience-size-customers]').prop('hidden');
}

function panel() {
    return global.$('.ordo-audience-size-panel');
}

function countedAt(utc) {
    return 'counted ' + new Date(utc).toLocaleString([], {dateStyle: 'medium', timeStyle: 'short'});
}

function buttonDisabled() {
    return global.$('[data-audience-size-refresh]').prop('disabled');
}

QUnit.module('Ordo_Automation/js/segment-audience-size', function () {
    QUnit.test('page load shows the stored count and when it was computed', function (assert) {
        loadModule(MODULE_PATH, panelHtml());

        assert.strictEqual(valueText(), 'Matching: 4');
        assert.strictEqual(hintText(), countedAt('2026-01-01T10:00:00Z'));
        assert.true(listOffered());
    });

    QUnit.test('page load shows "not counted" for a never computed segment', function (assert) {
        loadModule(MODULE_PATH, panelHtml({
            'data-audience-size-size': '',
            'data-audience-size-computed-at': ''
        }));

        assert.strictEqual(valueText(), 'not counted');
    });

    QUnit.test('a count of conditions that were changed since is not shown', function (assert) {
        loadModule(MODULE_PATH, panelHtml({'data-audience-size-computed-at': ''}));

        assert.strictEqual(valueText(), 'not counted');
        assert.false(listOffered());
    });

    QUnit.test('init() does nothing without a panel on the page', function (assert) {
        const api = loadModule(MODULE_PATH, '');

        assert.strictEqual(api.init(global.$('.ordo-audience-size-panel')), null);
    });

    QUnit.test('page load keeps polling when a recount is already in progress', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({'data-audience-size-status': 'queued'}));
        instantTimers(api);
        stubFetch(null, [{status: 'idle', size: 9, computed_at: '2026-01-01 12:00:00'}]);

        assert.strictEqual(valueText(), 'counting');

        return api.init(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(valueText(), 'Matching: 9');
        });
    });

    QUnit.test('the real browser timers schedule the first poll and can be cancelled', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({'data-audience-size-status': 'running'}));
        const calls = stubFetch(null, []);

        // Page load scheduled a real timer; stopping clears it before it fires.
        api.stopPolling();

        assert.strictEqual(calls.length, 0);
        assert.strictEqual(valueText(), 'counting');
    });

    QUnit.test('pollDelay() backs off 1 s -> 3 s -> 5 s -> 10 s', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());

        assert.deepEqual(
            [0, 1, 2, 3, 5, 6, 8, 9, 50].map(api.pollDelay),
            [1000, 1000, 1000, 3000, 3000, 5000, 5000, 10000, 10000]
        );
        assert.strictEqual(api.POLL_TIMEOUT_MS, 600000);
    });

    QUnit.test('count() POSTs the segment id and the admin form key', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const calls = stubFetch({status: 'idle', size: 4, computed_at: '2026-01-01 10:00:00'}, []);
        global.window.FORM_KEY = 'abc123';

        return api.count(global.$('.ordo-audience-size-panel')).then(function () {
            assert.strictEqual(calls.length, 1);
            assert.strictEqual(calls[0].url, '/admin/ordo/segment/audienceSize');
            assert.strictEqual(calls[0].init.method, 'POST');
            assert.strictEqual(calls[0].init.credentials, 'same-origin');
            assert.strictEqual(calls[0].init.headers['Content-Type'], 'application/x-www-form-urlencoded');
            assert.strictEqual(calls[0].init.body, 'form_key=abc123&segment_id=7');
            delete global.window.FORM_KEY;
        });
    });

    QUnit.test('count() sends an empty form key when the page has none', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const calls = stubFetch({status: 'idle', size: 4, computed_at: null}, []);
        delete global.window.FORM_KEY;

        return api.count(global.$('.ordo-audience-size-panel')).then(function () {
            assert.strictEqual(calls[0].init.body, 'form_key=&segment_id=7');
        });
    });

    QUnit.test('count() shows the stored count straight away when nothing was queued (fresh)', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const calls = stubFetch({status: 'idle', size: 6, computed_at: '2026-01-01 11:58:00'}, []);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(calls.length, 1, 'no status polling');
            assert.strictEqual(valueText(), 'Matching: 6');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('count() polls the status endpoint with backoff until a newer count is stored', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const clock = instantTimers(api);
        let textWhilePolling = null;
        let disabledWhilePolling = null;
        const calls = stubFetch({status: 'queued'}, [
            {status: 'queued', size: 4, computed_at: '2026-01-01 10:00:00'},
            {status: 'running', size: 4, computed_at: '2026-01-01 10:00:00'},
            {status: 'running', size: 4, computed_at: '2026-01-01 10:00:00'},
            function () {
                textWhilePolling = valueText();
                disabledWhilePolling = buttonDisabled();

                return jsonResponse({status: 'running', size: 4, computed_at: '2026-01-01 10:00:00'});
            },
            {status: 'idle', size: 11, computed_at: '2026-01-01 12:00:00'}
        ]);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(textWhilePolling, 'counting');
            assert.true(disabledWhilePolling);
            assert.deepEqual(clock.delays, [1000, 1000, 1000, 3000, 3000]);
            assert.strictEqual(calls[1].url, '/admin/ordo/segment/audienceSizeStatus?segment_id=7');
            assert.strictEqual(calls[1].init.credentials, 'same-origin');
            assert.strictEqual(calls[1].init.method, undefined, 'status polls are GETs');
            assert.strictEqual(valueText(), 'Matching: 11');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('polling reports a failure when the status goes idle without a newer count', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        instantTimers(api);
        stubFetch({status: 'queued'}, [{status: 'idle', size: 4, computed_at: '2026-01-01 10:00:00'}]);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'failed');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('polling reports a failure when idle with no count at all', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({'data-audience-size-computed-at': ''}));
        instantTimers(api);
        stubFetch({status: 'queued'}, [{status: 'idle', size: null, computed_at: null}]);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
        });
    });

    QUnit.test('the first count of a never computed segment ends polling', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({
            'data-audience-size-size': '',
            'data-audience-size-computed-at': ''
        }));
        instantTimers(api);
        stubFetch({status: 'queued'}, [{status: 'idle', size: 2, computed_at: '2026-01-01 12:00:00'}]);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(valueText(), 'Matching: 2');
        });
    });

    QUnit.test('polling reports a failure on a non-ok or failed status request', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        instantTimers(api);
        stubFetch({status: 'queued'}, [function () {
            return Promise.resolve({ok: false});
        }]);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');

            stubFetch({status: 'queued'}, [function () {
                return Promise.reject(new Error('network down'));
            }]);

            return api.count(global.$('.ordo-audience-size-panel'));
        }).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'failed');
        });
    });

    QUnit.test('a status request failing after a pending answer ends polling and re-enables Refresh', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const clock = instantTimers(api);
        const calls = stubFetch({status: 'queued'}, [
            {status: 'running', size: 4, computed_at: '2026-01-01 10:00:00'},
            function () { return Promise.reject(new Error('network down')); }
        ]);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(calls.length, 3, 'the POST and two polls, nothing after the failure');
            assert.deepEqual(clock.delays, [1000, 1000]);
            assert.strictEqual(valueText(), 'failed');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('polling gives up after 10 minutes and says to check back later', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const clock = instantTimers(api);
        const running = [];
        for (let i = 0; i < 200; i++) {
            running.push({status: 'running', size: 4, computed_at: '2026-01-01 10:00:00'});
        }
        stubFetch({status: 'queued'}, running);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            const total = clock.delays.reduce(function (sum, ms) { return sum + ms; }, 0);

            assert.strictEqual(outcome, 'timeout');
            // Checked before each wait, so it stops at the first check past 10 minutes.
            assert.true(total >= 600000 && total < 610000, 'stops once 10 minutes of waiting are used up');
            assert.strictEqual(valueText(), 'still counting');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('leaving the page stops polling', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const pending = [];
        api.timers.setTimeout = function (fn) {
            pending.push(fn);

            return 42;
        };
        const cleared = [];
        api.timers.clearTimeout = function (id) {
            cleared.push(id);
        };
        const calls = stubFetch({status: 'queued'}, [{status: 'idle', size: 1, computed_at: '2026-01-01 12:00:00'}]);

        let finished = null;
        api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            finished = outcome;
        });

        return new Promise(function (resolve) {
            setTimeout(resolve, 0);
        }).then(function () {
            global.$(global.window).trigger('pagehide');
            assert.deepEqual(cleared, [42]);

            // The already-scheduled timer firing late must not fetch or render anything.
            pending[0]();

            return new Promise(function (resolve) {
                setTimeout(resolve, 0);
            });
        }).then(function () {
            assert.strictEqual(calls.length, 1, 'no status request after leaving');
            assert.strictEqual(valueText(), 'counting');
            assert.strictEqual(finished, 'stopped', 'a stopped poll never renders a result');
            // Stopping twice is harmless.
            api.stopPolling();
        });
    });

    QUnit.test('stopping while a status request is in flight ignores its answer', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        instantTimers(api);
        let resolvePoll = null;
        stubFetch({status: 'queued'}, [function () {
            return new Promise(function (resolve) {
                resolvePoll = resolve;
            });
        }]);

        const outcomePromise = api.count(global.$('.ordo-audience-size-panel'));

        return new Promise(function (resolve) {
            setTimeout(resolve, 0);
        }).then(function () {
            api.stopPolling();
            resolvePoll({ok: true, json: function () { return Promise.resolve({status: 'idle', size: 3, computed_at: 'x'}); }});

            return outcomePromise;
        }).then(function (outcome) {
            assert.strictEqual(outcome, 'stopped');
            assert.strictEqual(valueText(), 'counting');
        });
    });

    QUnit.test('count() shows an error on a non-ok response (e.g. deleted segment)', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        stubFetch(function () {
            return Promise.resolve({ok: false});
        }, []);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'failed');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('count() shows an error on a network failure instead of throwing', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        stubFetch(function () {
            return Promise.reject(new Error('network down'));
        }, []);

        return api.count(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'failed');
        });
    });

    QUnit.test('clicking the button counts', function (assert) {
        loadModule(MODULE_PATH, panelHtml());
        stubFetch({status: 'idle', size: 2, computed_at: '2026-01-01 12:00:00'}, []);

        global.$('[data-audience-size-refresh]').trigger('click');

        return new Promise(function (resolve) {
            setTimeout(resolve, 0);
        }).then(function () {
            assert.strictEqual(valueText(), 'Matching: 2');
        });
    });

    QUnit.test('changed conditions are counted as they are on the page and offer no list', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const definition = {conditions: [{type: 'tag'}], condition_logic: 'any', website_ids: ['1']};
        instantTimers(api);
        api.setDefinitionReader(function () { return definition; });
        api.markChanged(panel());

        assert.strictEqual(valueText(), 'Matching: 4', 'the last number stays');
        assert.strictEqual(hintText(), 'changed');
        assert.false(listOffered());

        const calls = stubFetch({status: 'queued', token: 'a b'}, [
            {status: 'running', size: null},
            {status: 'done', size: 0}
        ]);

        return api.count(panel()).then(function (outcome) {
            const body = new URLSearchParams(calls[0].init.body);

            assert.strictEqual(outcome, 'done');
            assert.strictEqual(calls[0].url, '/admin/ordo/segment/countPreview');
            assert.strictEqual(body.get('segment_id'), '7');
            assert.deepEqual(JSON.parse(body.get('definition')), definition);
            assert.strictEqual(calls[1].url, '/admin/ordo/segment/countPreviewStatus?token=a%20b');
            assert.strictEqual(valueText(), 'Matching: 0');
            assert.strictEqual(hintText(), 'unsaved');
            assert.false(listOffered());
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('a new segment is counted from the page straight away', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({
            'data-segment-id': '0', 'data-audience-size-size': '', 'data-audience-size-computed-at': ''
        }));
        instantTimers(api);
        api.setDefinitionReader(function () { return {conditions: []}; });
        const calls = stubFetch({status: 'queued', token: 't'}, [{status: 'failed', size: null}]);

        return api.count(panel()).then(function (outcome) {
            assert.strictEqual(calls[0].url, '/admin/ordo/segment/countPreview');
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'failed');
        });
    });

    QUnit.test('a change while counting drops the answer', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        let answer = null;
        stubFetch(function () {
            return new Promise(function (resolve) { answer = resolve; });
        }, []);
        const counting = api.count(panel());

        api.markChanged(panel());
        assert.strictEqual(valueText(), 'not counted');
        assert.false(buttonDisabled());
        answer({ok: true, json: function () { return Promise.resolve({status: 'idle', size: 9, computed_at: 'x'}); }});

        return counting.then(function (outcome) {
            assert.strictEqual(outcome, 'stopped');
            assert.strictEqual(valueText(), 'not counted');
        });
    });

    QUnit.test('only a website the admin picked marks the count as outdated', function (assert) {
        loadModule(MODULE_PATH, panelHtml() + '<select name="website_ids"></select><input name="name">');
        const typed = function () { return global.$.Event('change', {originalEvent: {isTrusted: true}}); };

        global.$('[name="website_ids"]').trigger('change');
        global.$('[name="name"]').trigger(typed());
        assert.notStrictEqual(hintText(), 'changed', 'a script filling the form in, or another field');

        global.$('[name="website_ids"]').trigger(typed());
        assert.strictEqual(hintText(), 'changed');
    });
});
