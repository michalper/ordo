'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

function mount() {
    const choiceSelect = loadModule(
        'view/adminhtml/web/js/choice-select.js',
        '<select><option value="add_tag">Add a tag</option><option value="send_sms">SMS</option></select>'
    );
    const $select = global.$('select');
    let changes = 0;

    $select.on('change', () => { changes++; });
    choiceSelect($select, {
        title: 'Choose',
        close: 'Close',
        groups: [
            { label: 'Tags', items: [{ value: 'add_tag', label: 'Add a tag' }] },
            { label: 'Messages', items: [{ value: 'send_sms', label: 'SMS' }, { value: 'split', label: 'Test' }] }
        ]
    });

    return {
        $select,
        button: document.querySelector('.ordo-choice-button'),
        choose: (value) => {
            document.querySelector('.ordo-choice-button').click();
            document.querySelector(`[data-ordo-choice="${value}"]`).click();
        },
        changes: () => changes
    };
}

QUnit.module('choice-select');

QUnit.test('a button with the current choice takes the place of the select', (assert) => {
    const { $select, button } = mount();

    assert.true($select.prop('hidden'));
    assert.equal(button.textContent, 'Add a tag');
    assert.equal(button.title, 'Choose');
    assert.ok(button.querySelector('svg'));

    button.click();
    assert.deepEqual(
        [...document.querySelectorAll('[data-ordo-choice]')].map((node) => node.dataset.ordoChoice),
        ['add_tag', 'send_sms'],
        'only what the select has'
    );
});

QUnit.test('choosing changes the select once; the same choice changes nothing', (assert) => {
    const { $select, button, choose, changes } = mount();

    choose('add_tag');
    assert.equal(changes(), 0);

    choose('send_sms');
    assert.equal($select.val(), 'send_sms');
    assert.equal(button.textContent, 'SMS');
    assert.equal(changes(), 1);
    assert.equal(document.activeElement, button);

    $select.val('add_tag').trigger('change');
    assert.equal(button.textContent, 'Add a tag', 'follows a change made by other code');
});
