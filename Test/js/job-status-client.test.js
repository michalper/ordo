'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const MODULE_PATH = 'view/adminhtml/web/js/job-status-client.js';

QUnit.module('Ordo_Automation/js/job-status-client', function () {
    QUnit.test('isPending() is true only while the job is queued or running', function (assert) {
        const api = loadModule(MODULE_PATH, '');

        assert.deepEqual(
            ['queued', 'running', 'idle', '', undefined].map(api.isPending),
            [true, true, false, false, false]
        );
    });

    QUnit.test('fetchStatus() requests the url with the admin session and returns the parsed answer', function (assert) {
        const api = loadModule(MODULE_PATH, '');
        const calls = [];
        global.fetch = function (url, init) {
            calls.push([url, init]);

            return Promise.resolve({ok: true, json: function () { return Promise.resolve({status: 'idle'}); }});
        };

        return api.fetchStatus('/admin/status?segment_id=5').then(function (data) {
            assert.deepEqual(data, {status: 'idle'});
            assert.deepEqual(calls, [['/admin/status?segment_id=5', {credentials: 'same-origin'}]]);
        });
    });

    QUnit.test('fetchStatus() answers null for a non-OK response, a network error and a broken body', function (assert) {
        const api = loadModule(MODULE_PATH, '');
        const failures = [
            function () { return Promise.resolve({ok: false}); },
            function () { return Promise.reject(new Error('network')); },
            function () { return Promise.resolve({ok: true, json: function () { return Promise.reject(new Error('html')); }}); }
        ];

        return Promise.all(failures.map(function (answer) {
            global.fetch = answer;

            return api.fetchStatus('/admin/status');
        })).then(function (results) {
            assert.deepEqual(results, [null, null, null]);
        });
    });
});
