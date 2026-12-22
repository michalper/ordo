'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const MODULE_PATH = 'view/adminhtml/web/js/job-status-client.js';

const instantTimers = {
    setTimeout: function (fn) {
        fn();

        return 1;
    }
};

// Hands the parsed status straight back, so a test can look at what the panel was given.
function answerOf(poll, data) {
    return data;
}

function neverAgain() {
    throw new Error('must not poll again');
}

QUnit.module('Ordo_Automation/js/job-status-client', function () {
    QUnit.test('isPending() is true only while the job is queued or running', function (assert) {
        const api = loadModule(MODULE_PATH, '');

        assert.deepEqual(
            ['queued', 'running', 'idle', '', undefined].map(api.isPending),
            [true, true, false, false, false]
        );
    });

    QUnit.test('nextPoll() waits, then requests the url with the admin session', function (assert) {
        const api = loadModule(MODULE_PATH, '');
        const poll = {statusUrl: '/admin/status?segment_id=5', stopped: false, timer: null};
        const calls = [];
        let fire = null;
        let delay = null;
        global.fetch = function (url, init) {
            calls.push([url, init]);

            return Promise.resolve({ok: true, json: function () { return Promise.resolve({status: 'idle'}); }});
        };

        const answer = api.nextPoll(poll, {setTimeout: function (fn, ms) {
            fire = fn;
            delay = ms;

            return 42;
        }}, 5000, answerOf, neverAgain);

        assert.strictEqual(delay, 5000);
        assert.strictEqual(poll.timer, 42, 'the timer can be cancelled');
        assert.strictEqual(calls.length, 0, 'nothing is requested before the delay is over');
        fire();

        return answer.then(function (data) {
            assert.deepEqual(data, {status: 'idle'});
            assert.deepEqual(calls, [['/admin/status?segment_id=5', {credentials: 'same-origin'}]]);
        });
    });

    QUnit.test('nextPoll() requests nothing once polling was stopped', function (assert) {
        const api = loadModule(MODULE_PATH, '');
        let requests = 0;
        global.fetch = function () {
            requests++;
        };

        return api.nextPoll({statusUrl: '/admin/status', stopped: true}, instantTimers, 0, answerOf, neverAgain).then(function (data) {
            assert.strictEqual(data, null);
            assert.strictEqual(requests, 0);
        });
    });

    QUnit.test('nextPoll() hands over null for a non-OK response, a network error and a broken body', function (assert) {
        const api = loadModule(MODULE_PATH, '');
        const failures = [
            function () { return Promise.resolve({ok: false}); },
            function () { return Promise.reject(new Error('network')); },
            function () { return Promise.resolve({ok: true, json: function () { return Promise.reject(new Error('html')); }}); }
        ];
        global.fetch = function () {
            return failures.shift()();
        };

        return Promise.all([1, 2, 3].map(function () {
            return api.nextPoll({statusUrl: '/admin/status', stopped: false}, instantTimers, 0, answerOf, neverAgain);
        })).then(function (results) {
            assert.deepEqual(results, [null, null, null]);
        });
    });

    QUnit.test('nextPoll() starts the next round only on a pending outcome and ends with its result', function (assert) {
        const api = loadModule(MODULE_PATH, '');
        const poll = {statusUrl: '/admin/status', stopped: false};
        const handled = [];
        const again = [];
        global.fetch = function () {
            return Promise.resolve({ok: true, json: function () { return Promise.resolve({status: 'running'}); }});
        };

        return api.nextPoll(poll, instantTimers, 0, function (handledPoll, data) {
            handled.push([handledPoll, data]);

            return 'pending';
        }, function (nextPoll) {
            again.push(nextPoll);

            return Promise.resolve('done');
        }).then(function (outcome) {
            assert.strictEqual(outcome, 'done');
            assert.deepEqual(handled, [[poll, {status: 'running'}]]);
            assert.strictEqual(again.length, 1);
            assert.strictEqual(again[0], poll);
        });
    });
});
