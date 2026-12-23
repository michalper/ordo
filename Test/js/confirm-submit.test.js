'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

QUnit.module('confirm-submit');

QUnit.test('the form is sent only after it was confirmed', (assert) => {
    const confirmSubmit = loadModule(
        'view/adminhtml/web/js/confirm-submit.js',
        '<form><button type="submit">Erase</button></form>'
    );
    const form = document.querySelector('form');
    let sent = 0;

    form.submit = () => { sent++; };
    global.lastConfirm = null;
    confirmSubmit({ content: 'Sure?' }, form);

    form.querySelector('button').click();
    assert.equal(global.lastConfirm.content, 'Sure?');
    assert.equal(sent, 0, 'nothing is sent while the question is open');

    global.lastConfirm.actions.confirm();
    assert.equal(sent, 1);
});
