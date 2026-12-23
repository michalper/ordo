'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const MODULE_PATH = 'view/adminhtml/web/js/segment-audience-size.js';

/**
 * @param {Object} [attrs] extra/overriding data-* attributes for the panel
 */
function panelHtml(attrs) {
    const all = Object.assign({
        'data-segment-id': '7',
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
        + '<p data-audience-size-unsaved-warning="1" style="display: none">unsaved changes</p>'
        + '<div data-audience-size-value="1">Not calculated yet</div>'
        + '<button type="button" data-audience-size-refresh="1">Refresh</button>'
        + '</div>';
}

function panelHtmlWithConditionFormAndBulkActionsPanel() {
    return panelHtml()
        + '<input type="text" id="segment-condition-field" value="">'
        + '<div class="ordo-bulk-actions-panel"><select id="bulk-action-type"><option>add_tag</option></select></div>';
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

function buttonDisabled() {
    return global.$('[data-audience-size-refresh]').prop('disabled');
}

QUnit.module('Ordo_Automation/js/segment-audience-size', function () {
    QUnit.test('page load shows the stored count and when it was computed', function (assert) {
        loadModule(MODULE_PATH, panelHtml());

        assert.strictEqual(valueText(), '4 customer(s) (as of 2026-01-01 10:00:00 UTC)');
    });

    QUnit.test('page load shows "Not calculated yet" for a never computed segment', function (assert) {
        loadModule(MODULE_PATH, panelHtml({
            'data-audience-size-size': '',
            'data-audience-size-computed-at': ''
        }));

        assert.strictEqual(valueText(), 'Not calculated yet');
    });

    QUnit.test('a count without a timestamp is shown without "as of"', function (assert) {
        loadModule(MODULE_PATH, panelHtml({'data-audience-size-computed-at': ''}));

        assert.strictEqual(valueText(), '4 customer(s)');
    });

    QUnit.test('init() does nothing without a panel on the page', function (assert) {
        const api = loadModule(MODULE_PATH, '');

        assert.strictEqual(api.init(global.$('.ordo-audience-size-panel')), null);
    });

    QUnit.test('page load keeps polling when a recount is already in progress', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({'data-audience-size-status': 'queued'}));
        instantTimers(api);
        stubFetch(null, [{status: 'idle', size: 9, computed_at: '2026-01-01 12:00:00'}]);

        assert.strictEqual(valueText(), 'Recalculating...');

        return api.init(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(valueText(), '9 customer(s) (as of 2026-01-01 12:00:00 UTC)');
        });
    });

    QUnit.test('the real browser timers schedule the first poll and can be cancelled', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({'data-audience-size-status': 'running'}));
        const calls = stubFetch(null, []);

        // Page load scheduled a real 3 s timer; stopping clears it before it fires.
        api.stopPolling();

        assert.strictEqual(calls.length, 0);
        assert.strictEqual(valueText(), 'Recalculating...');
    });

    QUnit.test('pollDelay() backs off 3 s -> 5 s -> 10 s', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());

        assert.deepEqual(
            [0, 1, 2, 3, 4, 5, 6, 7, 50].map(api.pollDelay),
            [3000, 3000, 3000, 5000, 5000, 5000, 10000, 10000, 10000]
        );
        assert.strictEqual(api.POLL_TIMEOUT_MS, 600000);
    });

    QUnit.test('refresh() POSTs the segment id and the admin form key', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const calls = stubFetch({status: 'idle', size: 4, computed_at: '2026-01-01 10:00:00'}, []);
        global.window.FORM_KEY = 'abc123';

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function () {
            assert.strictEqual(calls.length, 1);
            assert.strictEqual(calls[0].url, '/admin/ordo/segment/audienceSize');
            assert.strictEqual(calls[0].init.method, 'POST');
            assert.strictEqual(calls[0].init.credentials, 'same-origin');
            assert.strictEqual(calls[0].init.headers['Content-Type'], 'application/x-www-form-urlencoded');
            assert.strictEqual(calls[0].init.body, 'segment_id=7&form_key=abc123');
            delete global.window.FORM_KEY;
        });
    });

    QUnit.test('refresh() sends an empty form key when the page has none', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const calls = stubFetch({status: 'idle', size: 4, computed_at: null}, []);
        delete global.window.FORM_KEY;

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function () {
            assert.strictEqual(calls[0].init.body, 'segment_id=7&form_key=');
        });
    });

    QUnit.test('refresh() shows the stored count straight away when nothing was queued (fresh)', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const calls = stubFetch({status: 'idle', size: 6, computed_at: '2026-01-01 11:58:00'}, []);

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(calls.length, 1, 'no status polling');
            assert.strictEqual(valueText(), '6 customer(s) (as of 2026-01-01 11:58:00 UTC)');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('refresh() polls the status endpoint with backoff until a newer count is stored', function (assert) {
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

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(textWhilePolling, 'Recalculating...');
            assert.true(disabledWhilePolling);
            assert.deepEqual(clock.delays, [3000, 3000, 3000, 5000, 5000]);
            assert.strictEqual(calls[1].url, '/admin/ordo/segment/audienceSizeStatus?segment_id=7');
            assert.strictEqual(calls[1].init.credentials, 'same-origin');
            assert.strictEqual(calls[1].init.method, undefined, 'status polls are GETs');
            assert.strictEqual(valueText(), '11 customer(s) (as of 2026-01-01 12:00:00 UTC)');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('polling reports a failure when the status goes idle without a newer count', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        instantTimers(api);
        stubFetch({status: 'queued'}, [{status: 'idle', size: 4, computed_at: '2026-01-01 10:00:00'}]);

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'Could not calculate audience size.');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('polling reports a failure when idle with no count at all', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml({'data-audience-size-computed-at': ''}));
        instantTimers(api);
        stubFetch({status: 'queued'}, [{status: 'idle', size: null, computed_at: null}]);

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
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

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.strictEqual(valueText(), '2 customer(s) (as of 2026-01-01 12:00:00 UTC)');
        });
    });

    QUnit.test('polling reports a failure on a non-ok or failed status request', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        instantTimers(api);
        stubFetch({status: 'queued'}, [function () {
            return Promise.resolve({ok: false});
        }]);

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');

            stubFetch({status: 'queued'}, [function () {
                return Promise.reject(new Error('network down'));
            }]);

            return api.refresh(global.$('.ordo-audience-size-panel'));
        }).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'Could not calculate audience size.');
        });
    });

    QUnit.test('a status request failing after a pending answer ends polling and re-enables Refresh', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        const clock = instantTimers(api);
        const calls = stubFetch({status: 'queued'}, [
            {status: 'running', size: 4, computed_at: '2026-01-01 10:00:00'},
            function () { return Promise.reject(new Error('network down')); }
        ]);

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(calls.length, 3, 'the POST and two polls, nothing after the failure');
            assert.deepEqual(clock.delays, [3000, 3000]);
            assert.strictEqual(valueText(), 'Could not calculate audience size.');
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

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            const total = clock.delays.reduce(function (sum, ms) { return sum + ms; }, 0);

            assert.strictEqual(outcome, 'timeout');
            // Checked before each wait, so it stops at the first check past 10 minutes.
            assert.true(total >= 600000 && total < 610000, 'stops once 10 minutes of waiting are used up');
            assert.strictEqual(valueText(), 'Still recalculating - check back later.');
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
        api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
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
            assert.strictEqual(valueText(), 'Recalculating...');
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

        const outcomePromise = api.refresh(global.$('.ordo-audience-size-panel'));

        return new Promise(function (resolve) {
            setTimeout(resolve, 0);
        }).then(function () {
            api.stopPolling();
            resolvePoll({ok: true, json: function () { return Promise.resolve({status: 'idle', size: 3, computed_at: 'x'}); }});

            return outcomePromise;
        }).then(function (outcome) {
            assert.strictEqual(outcome, 'stopped');
            assert.strictEqual(valueText(), 'Recalculating...');
        });
    });

    QUnit.test('refresh() shows an error on a non-ok response (e.g. deleted segment)', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        stubFetch(function () {
            return Promise.resolve({ok: false});
        }, []);

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'Could not calculate audience size.');
            assert.false(buttonDisabled());
        });
    });

    QUnit.test('refresh() shows an error on a network failure instead of throwing', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());
        stubFetch(function () {
            return Promise.reject(new Error('network down'));
        }, []);

        return api.refresh(global.$('.ordo-audience-size-panel')).then(function (outcome) {
            assert.strictEqual(outcome, 'failed');
            assert.strictEqual(valueText(), 'Could not calculate audience size.');
        });
    });

    /**
     * An event as the browser sends it for a real edit; jsdom can only create untrusted ones.
     *
     * @param {String} type
     * @return {jQuery.Event}
     */
    function typed(type) {
        return global.$.Event(type, {originalEvent: {isTrusted: true}});
    }

    QUnit.test('clicking Refresh triggers the request', function (assert) {
        const done = assert.async();

        loadModule(MODULE_PATH, panelHtml());
        stubFetch({status: 'idle', size: 2, computed_at: null}, []);

        global.$('[data-audience-size-refresh]').trigger('click');

        setTimeout(function () {
            assert.strictEqual(valueText(), '2 customer(s)');
            done();
        }, 0);
    });

    QUnit.test('editing a field outside the panel shows the unsaved-changes warning', function (assert) {
        loadModule(MODULE_PATH, panelHtmlWithConditionFormAndBulkActionsPanel());

        assert.strictEqual(global.$('[data-audience-size-unsaved-warning]').css('display'), 'none');

        global.$('#segment-condition-field').val('changed').trigger(typed('input'));

        assert.notStrictEqual(global.$('[data-audience-size-unsaved-warning]').css('display'), 'none');
    });

    QUnit.test('a change event fired by a script while the form loads does not show the warning', function (assert) {
        loadModule(MODULE_PATH, panelHtmlWithConditionFormAndBulkActionsPanel());

        global.$('#segment-condition-field').val('saved').trigger('change');
        global.$('#segment-condition-field')[0].dispatchEvent(new global.window.Event('change', {bubbles: true}));

        assert.strictEqual(global.$('[data-audience-size-unsaved-warning]').css('display'), 'none');
    });

    QUnit.test('editing a field inside the bulk-actions panel does not show the warning', function (assert) {
        loadModule(MODULE_PATH, panelHtmlWithConditionFormAndBulkActionsPanel());

        global.$('#bulk-action-type').trigger(typed('change'));

        assert.strictEqual(global.$('[data-audience-size-unsaved-warning]').css('display'), 'none');
    });

    QUnit.test('markDirty() is idempotent and only needs to be called once to show the warning', function (assert) {
        const api = loadModule(MODULE_PATH, panelHtml());

        api.markDirty(global.$('.ordo-audience-size-panel'));
        api.markDirty(global.$('.ordo-audience-size-panel'));

        assert.notStrictEqual(global.$('[data-audience-size-unsaved-warning]').css('display'), 'none');
    });
});
