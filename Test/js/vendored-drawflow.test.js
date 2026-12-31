'use strict';

const fs = require('fs');
const path = require('path');
const QUnit = require('qunit');

/**
 * The copy of Drawflow in view/adminhtml/web/lib/ carries no version of its own. package.json pins the
 * release it comes from, so this test says which one it is and Dependabot notices a new one. When it
 * fails after a version bump, copy the two files from node_modules/drawflow/dist/ and check the Flow
 * editor by hand.
 */
QUnit.module('Vendored Drawflow', function () {
    ['drawflow.min.js', 'drawflow.min.css'].forEach(function (file) {
        QUnit.test(file + ' is the unmodified file of the release pinned in package.json', function (assert) {
            const root = path.join(__dirname, '..', '..');
            const vendored = fs.readFileSync(path.join(root, 'view/adminhtml/web/lib/drawflow', file));
            const released = fs.readFileSync(path.join(root, 'node_modules/drawflow/dist', file));

            assert.true(vendored.equals(released));
        });
    });
});
