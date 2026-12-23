'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const item = (value) => ({ value, label: 'Label ' + value, keywords: value === 'd' ? 'Other words' : undefined });

function open(items) {
    const menu = loadModule('view/adminhtml/web/js/choice-menu.js', '<div id="page"></div>');
    const page = document.getElementById('page');
    const chosen = [];

    menu.open(page, {
        title: 'Choose', search: 'Find', close: 'Close', nothingFound: 'Nothing',
        groups: [{ label: 'First', items }, { label: 'Empty', items: [] }],
        onChoose: (value) => chosen.push(value)
    });

    return { page, chosen, find: (selector) => page.querySelector(selector) };
}

QUnit.module('choice-menu');

QUnit.test('a short menu shows its title instead of a search box', (assert) => {
    const { page, chosen, find } = open(Array.from('abcdefgh', item));

    assert.equal(find('.ordo-menu-head strong').textContent, 'Choose');
    assert.notOk(find('input'));
    assert.deepEqual([...page.querySelectorAll('h3')].map((node) => node.textContent), ['First'], 'no empty groups');

    find('[data-ordo-choice="b"]').click();
    assert.deepEqual(chosen, ['b']);
    assert.notOk(find('.ordo-menu'));
});

QUnit.test('a long menu can be searched, also by the name of a group', (assert) => {
    const { page, find } = open(Array.from('abcdefghi', item));
    const search = find('input');
    const count = (term) => {
        search.value = term;
        global.$(search).trigger('input');

        return page.querySelectorAll('[data-ordo-choice]').length;
    };

    assert.equal(document.activeElement, search);
    assert.equal(count(' LABEL C '), 1);
    assert.equal(count('other'), 1);
    assert.equal(count('first'), 9);
    assert.equal(count('undefined'), 0, 'missing keywords are not searched as text');
    assert.equal(find('.ordo-menu-list p').textContent, 'Nothing');
});
