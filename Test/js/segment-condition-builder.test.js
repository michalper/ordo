'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const MODULE = 'view/adminhtml/web/js/segment-condition-builder.js';
const TEXTS = [
    'and', 'or', 'switchLogic', 'addCondition', 'addGroup', 'addToGroup', 'groupAll', 'groupAny',
    'removeCondition', 'removeGroup', 'remove', 'add', 'choose', 'anyProduct', 'missing', 'empty',
    'emptyGroup', 'limit', 'campaignOnly', 'search', 'nothingFound', 'close', 'undo'
].reduce((texts, key) => Object.assign(texts, { [key]: key }), {});

const CONFIG = {
    maxConditions: 4,
    menu: [
        { label: 'Profile', items: [{ type: 'tag', label: 'Tag' }, { type: 'country_in', label: 'Country' }] },
        { label: 'Orders', items: [{ type: 'spent', label: 'Total' }, { type: 'event', label: 'Activity' }] }
    ],
    texts: TEXTS,
    types: [
        {
            type: 'tag', label: 'Has Tag', sentence: 'Has the tag %1', campaignOnly: false,
            fields: [
                { name: 'tags', label: 'Tags', kind: 'tags' },
                {
                    name: 'match_mode', label: 'Match', kind: 'select',
                    options: [{ value: 'any', label: 'ANY' }, { value: 'all', label: 'ALL' }]
                }
            ]
        },
        {
            type: 'country_in', label: 'Country', sentence: 'Lives in %1', campaignOnly: false,
            fields: [{
                name: 'countries', label: 'Countries', kind: 'list',
                options: [{ value: '', label: '' }, { value: 'PL', label: 'Poland' }, { value: 'DE', label: 'Germany' }]
            }]
        },
        {
            type: 'spent', label: 'Spent', sentence: 'Spent %1 in total', campaignOnly: false,
            fields: [{ name: 'amount', label: 'Amount', kind: 'number' }]
        },
        {
            type: 'event', label: 'Event', sentence: '%1 in %3 days, product: %2',
            campaignOnly: false,
            fields: [
                { name: 'event_type', label: 'Event', kind: 'select', options: [{ value: 'cart', label: 'Cart' }] },
                { name: 'event_key', label: 'SKU', kind: 'sku', optional: true },
                { name: 'within_days', label: 'Days', kind: 'number' }
            ]
        },
        {
            type: 'custom', label: 'Custom', sentence: '', campaignOnly: true,
            fields: [{ name: 'note', label: 'Note', kind: 'text' }]
        }
    ]
};

function leaf(type, params) {
    return { type: type, params: params || {} };
}

function group(logic, items) {
    return { type: 'group', logic: logic, items: items };
}

/** "a and [b or c]" for a tree, to compare whole structures at a glance. */
function show(list) {
    return list.items.map((item) => (item.type === 'group' ? '[' + show(item) + ']' : item.type))
        .join(list.logic === 'any' ? ' or ' : ' and ');
}

function mount(tree) {
    const builder = loadModule(MODULE, '<div id="builder"></div>');
    const container = document.getElementById('builder');
    const page = { builder: builder, container: container, changes: [], tree: tree };

    builder.mount(container, CONFIG, tree, (changed) => {
        page.tree = changed;
        page.changes.push(show(changed));
    });
    page.find = (selector) => container.querySelector(selector);
    page.all = (selector) => Array.from(container.querySelectorAll(selector));
    page.field = (name) => page.find('[name="conditions[conditions]' + name + '"]');
    page.type = (input, value, event) => {
        input.value = value;
        global.$(input).trigger(event || 'change');
    };
    page.text = () => page.all('.ordo-cb-sentence > span').map((node) => node.textContent);

    return page;
}

QUnit.module('segment-condition-builder: saved rows');

QUnit.test('reads and writes the saved rows without losing anything', (assert) => {
    const builder = loadModule(MODULE);
    const rows = [
        { type: 'tag', params_json: '{"tags":["vip"],"unknown":"kept"}', tags: '["vip"]' },
        {
            type: 'group', group_logic: 'any',
            group_conditions_json: JSON.stringify([
                leaf('spent', { amount: '5' }),
                { type: 'group', group_logic: 'all', group_conditions_json: '[{"type":"custom","params":{}}]' }
            ])
        }
    ];
    const tree = builder.fromRows(rows, 'any');

    assert.deepEqual(tree, {
        logic: 'any',
        items: [
            leaf('tag', { tags: ['vip'], unknown: 'kept' }),
            group('any', [leaf('spent', { amount: '5' }), group('all', [leaf('custom')])])
        ]
    });
    assert.deepEqual(builder.toRows(tree), [
        { type: 'tag', params_json: '{"tags":["vip"],"unknown":"kept"}' },
        rows[1]
    ]);
});

QUnit.test('a new segment and broken saved values give an empty but working tree', (assert) => {
    const builder = loadModule(MODULE);
    const warn = console.warn;
    let warnings = 0;

    console.warn = () => { warnings++; };
    assert.deepEqual(builder.fromRows(undefined, undefined), { logic: 'all', items: [] });
    assert.deepEqual(builder.fromRows([{ type: 'tag', params_json: '{oops' }], 'all').items, [leaf('tag')]);
    assert.deepEqual(builder.fromRows([{ type: 'tag', params_json: '[]' }], 'all').items, [leaf('tag')]);
    assert.deepEqual(
        builder.fromRows([{ type: 'group', group_conditions_json: '{}' }], 'all').items,
        [group('all', [])]
    );
    console.warn = warn;
    assert.equal(warnings, 1);
});

QUnit.module('segment-condition-builder: one and/or at a time');

QUnit.test('switching one word leaves every other word as it was, and switching it back undoes it', (assert) => {
    const builder = loadModule(MODULE);
    const tree = { logic: 'all', items: ['a', 'b', 'c', 'd'].map((type) => leaf(type)) };
    const steps = [];
    const step = (list, index, parent) => {
        builder.switchWord(list, index, parent, 10);
        steps.push(show(tree));
    };

    step(tree, 2, null);
    step(tree, 2, null);
    step(tree.items[1], 2, tree);
    step(tree.items[1], 1, tree);

    assert.deepEqual(steps, [
        'a and [b or c] and d',
        'a and [b or c or d]',
        'a and [b or c] and d',
        'a and b and c and d'
    ]);
});

QUnit.test('a list of two just changes its word and keeps a group the admin made', (assert) => {
    const builder = loadModule(MODULE);
    const pair = { logic: 'all', items: [leaf('a'), leaf('b')] };
    const mixed = { logic: 'all', items: [leaf('a'), group('any', [leaf('b'), leaf('c')])] };

    builder.switchWord(pair, 1, null, 10);
    builder.switchWord(mixed, 1, null, 10);

    assert.equal(show(pair), 'a or b');
    assert.equal(show(mixed), 'a or [b or c]');
});

QUnit.test('no group the admin made goes away, not even an empty one', (assert) => {
    const builder = loadModule(MODULE);
    const empty = { logic: 'all', items: [leaf('a'), group('any', []), leaf('b')] };
    const own = group('any', [leaf('b'), leaf('c')]);
    const filled = { logic: 'all', items: [leaf('a'), own, leaf('d')] };

    builder.switchWord(empty, 2, null, 10);
    builder.switchWord(filled, 2, null, 10);
    builder.switchWord(own, 1, filled.items[1], 10);

    assert.equal(show(empty), 'a and [[] or b]');
    assert.equal(show(filled), 'a and [[b and c] or d]');
});

QUnit.test('a group inside a list joined by the same word gets a group of its own', (assert) => {
    const builder = loadModule(MODULE);
    const inner = group('all', [leaf('b'), leaf('c'), leaf('d')]);
    const tree = { logic: 'all', items: [leaf('a'), inner] };

    builder.switchWord(inner, 1, tree, 10);

    assert.equal(show(tree), 'a and [[b or c] and d]');
});

QUnit.test('nothing changes when a list would get longer than what can be saved', (assert) => {
    const builder = loadModule(MODULE);
    const auto = (items) => Object.assign(group('any', items), { auto: true });
    const inner = auto([leaf('b'), leaf('c')]);
    const full = { logic: 'all', items: [leaf('a'), inner, leaf('d')] };
    const long = { logic: 'all', items: [leaf('a'), auto([leaf('b'), leaf('c'), leaf('d')]), leaf('e')] };

    assert.false(builder.switchWord(inner, 1, full, 3));
    assert.equal(show(full), 'a and [b or c] and d');
    assert.false(builder.switchWord(long, 2, null, 3));
    assert.equal(show(long), 'a and [b or c or d] and e');
});

QUnit.test('clicking a word on the page switches only that one', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('spent'), leaf('custom'), leaf('tag')] });

    page.all('.ordo-cb-logic')[1].click();

    assert.equal(show(page.tree), 'spent and [custom or tag]');
    assert.deepEqual(page.all('.ordo-cb-logic').map((node) => node.textContent), ['and', 'or']);
    assert.equal(page.find('.ordo-cb-group').dataset.ordoLogic, 'any');
    assert.equal(page.find('.ordo-cb-group-head strong').textContent, 'groupAny');

    page.all('.ordo-cb-logic')[1].click();
    assert.equal(show(page.tree), 'spent and custom and tag');
});

QUnit.test('a switch that does not fit says why', (assert) => {
    const full = group('any', [leaf('tag'), leaf('tag'), leaf('tag'), leaf('tag')]);
    const page = mount({
        logic: 'all',
        items: [leaf('spent'), Object.assign(full, { auto: true }), leaf('custom')]
    });

    assert.notOk(page.find('#builder > .ordo-cb-actions > .ordo-cb-muted'));
    page.all('#builder > .ordo-cb-logic')[1].click();

    assert.equal(show(page.tree), 'spent and [tag or tag or tag or tag] and custom');
    assert.equal(page.find('#builder > .ordo-cb-actions > .ordo-cb-muted').textContent, 'limit');
    assert.deepEqual(page.changes, []);
});

QUnit.module('segment-condition-builder: editing');

QUnit.test('a sentence puts its fields where the text wants them', (assert) => {
    const page = mount({
        logic: 'all',
        items: [leaf('event', { event_type: 'cart', event_key: 'S-1', within_days: 7 }), leaf('custom'), leaf('gone')]
    });
    const names = page.all('.ordo-cb-row:first-child [name]').map((node) => node.name.split('[').pop());

    assert.deepEqual(names, ['event_type]', 'within_days]', 'event_key]']);
    assert.equal(page.field('[0][within_days]').value, '7');
    assert.equal(page.field('[0][event_key]').placeholder, 'anyProduct');
    assert.ok(page.field('[1][note]'), 'a type without a sentence shows its label and fields');
    assert.true(page.text().includes('Custom'));
    assert.true(page.text().includes('gone'), 'a type that no longer exists shows its name');
});

QUnit.test('hints: a missing value, a campaign-only condition, nothing for an optional field', (assert) => {
    const page = mount({
        logic: 'all',
        items: [leaf('spent'), leaf('custom', { note: 'x' }), leaf('event', { event_type: 'cart', within_days: 1 })]
    });
    const hints = () => page.all('.ordo-cb-row').map((row) => row.querySelector('.ordo-cb-hint')?.textContent);

    assert.deepEqual(hints(), ['missing', 'campaignOnly', undefined]);
    page.type(page.field('[0][amount]'), '10', 'input');
    assert.deepEqual(hints(), [undefined, 'campaignOnly', undefined]);
});

QUnit.test('a value set by another script is saved, and clearing it removes it', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('event')] });

    page.type(page.field('[0][event_key]'), ' SKU-1 ', 'input');
    assert.deepEqual(page.tree.items[0].params, { event_key: 'SKU-1' });
    page.type(page.field('[0][event_type]'), 'cart');
    assert.deepEqual(page.tree.items[0].params, { event_key: 'SKU-1', event_type: 'cart' });
    page.type(page.field('[0][event_key]'), '', 'input');
    assert.deepEqual(page.tree.items[0].params, { event_type: 'cart' });
});

QUnit.test('a deleted choice stays visible instead of turning into another one', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('event', { event_type: 99 })] });
    const select = page.field('[0][event_type]');

    assert.equal(select.value, '99');
    assert.equal(select.selectedOptions[0].textContent, '#99');
});

QUnit.test('tags: Enter and comma add one and keep the cursor, a repeated or empty one is ignored', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('tag')] });
    const press = (value, key) => {
        const input = page.field('[0][tags]');

        input.value = value;
        global.$(input).trigger(global.$.Event('keydown', { key: key }));
    };

    press('vip', 'Enter');
    assert.equal(document.activeElement, page.field('[0][tags]'));
    assert.notOk(page.field('[0][match_mode]'), 'one tag needs no any/all choice');
    press('loyal', ',');
    press('vip', 'Enter');
    press(' ', 'Enter');
    press('half', 'a');

    assert.deepEqual(page.tree.items[0].params, { tags: ['vip', 'loyal'] });
    assert.equal(page.field('[0][match_mode]').value, 'any');

    page.type(page.field('[0][match_mode]'), 'all');
    assert.deepEqual(page.tree.items[0].params, { tags: ['vip', 'loyal'], match_mode: 'all' });
    assert.equal(page.find('.ordo-cb-sentence > .ordo-cb-muted').textContent, 'and');

    page.find('[data-ordo-value="vip"] button').click();
    page.find('[data-ordo-value="loyal"] button').click();
    assert.deepEqual(page.tree.items[0].params, { match_mode: 'all' });
});

QUnit.test('leaving the tag field adds the typed tag once', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('tag')] });
    const input = page.field('[0][tags]');

    page.type(input, 'vip');
    page.type(input, 'vip2');

    assert.deepEqual(page.tree.items[0].params.tags, ['vip'], 'a field already off the page adds nothing');
});

QUnit.test('tag suggestions come from the server and a picked one is added right away', async (assert) => {
    const page = mount({ logic: 'all', items: [leaf('tag')] });
    const input = page.field('[0][tags]');
    const realFetch = global.fetch;
    const realTimeout = global.setTimeout;
    const urls = [];
    const suggest = async (response) => {
        global.fetch = (url) => {
            urls.push(url);
            return response();
        };
        page.type(input, 'v p', 'input');
        await new Promise((resolve) => { realTimeout(resolve, 5); });

        return page.all('datalist option').map((option) => option.value);
    };

    global.setTimeout = (fn) => realTimeout(fn, 0);
    assert.deepEqual(
        await suggest(() => Promise.resolve({ ok: true, json: () => ({ items: [{ tag: 'vip' }] }) })),
        ['vip']
    );
    assert.deepEqual(await suggest(() => Promise.resolve({ ok: false })), []);
    assert.deepEqual(await suggest(() => Promise.reject(new Error('offline'))), []);
    global.setTimeout = realTimeout;
    global.fetch = realFetch;
    assert.equal(urls[0], 'tag/search?term=v%20p');

    input.value = 'vip';
    input.dispatchEvent(new window.InputEvent('input', { inputType: 'insertReplacementText' }));
    assert.deepEqual(page.tree.items[0].params.tags, ['vip']);
});

QUnit.test('countries show their names and are saved as the comma-separated codes', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('country_in', { countries: 'PL, XX' })] });

    assert.deepEqual(
        page.all('.ordo-cb-chip').map((chip) => chip.firstChild.textContent),
        ['Poland', 'XX']
    );
    assert.deepEqual(page.all('select option').map((option) => option.value), ['', 'DE']);
    page.type(page.field('[0][countries]'), 'DE');
    assert.deepEqual(page.tree.items[0].params, { countries: 'PL,XX,DE' });
});

QUnit.module('segment-condition-builder: adding, removing, undo');

QUnit.test('the picker searches, adds the chosen type and moves the cursor to its field', (assert) => {
    const page = mount({ logic: 'all', items: [] });

    assert.equal(page.find('p').textContent, 'empty');
    page.find('[data-ordo-add-condition="top"]').click();
    assert.equal(page.all('[data-ordo-condition-type]').length, 4);
    assert.deepEqual(page.all('.ordo-cb-picker h3').map((node) => node.textContent), ['Profile', 'Orders']);

    page.type(page.find('.ordo-cb-picker input'), 'SPEN', 'input');
    assert.deepEqual(page.all('[data-ordo-condition-type]').map((node) => node.dataset.ordoConditionType), ['spent']);
    page.type(page.find('.ordo-cb-picker input'), 'zzz', 'input');
    assert.equal(page.find('.ordo-cb-picker p').textContent, 'nothingFound');
    page.type(page.find('.ordo-cb-picker input'), '', 'input');
    page.find('[data-ordo-condition-type="spent"]').click();

    assert.notOk(page.find('.ordo-cb-picker'));
    assert.equal(show(page.tree), 'spent');
    assert.equal(document.activeElement, page.field('[0][amount]'));
});

QUnit.test('the picker closes by its button, the backdrop and the Escape key, not by a click inside', (assert) => {
    const page = mount({ logic: 'all', items: [] });
    const open = () => {
        page.find('[data-ordo-add-condition="top"]').click();

        return page.find('.ordo-cb-picker');
    };

    open().querySelector('.ordo-cb-link').click();
    assert.notOk(page.find('.ordo-cb-picker'));
    open().querySelector('h3').click();
    assert.ok(page.find('.ordo-cb-picker'));
    page.find('.ordo-cb-picker').click();
    assert.notOk(page.find('.ordo-cb-picker'));
    global.$(open()).trigger('close');
    assert.notOk(page.find('.ordo-cb-picker'));

    window.HTMLDialogElement.prototype.showModal = function () {
        this.shown = true;
    };
    assert.true(open().shown);
});

QUnit.test('groups: add, fill, nest, remove; field names follow the nesting', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('spent', { amount: '1' })] });

    page.find('[data-ordo-add-group="top"]').click();
    assert.equal(page.find('.ordo-cb-group > p').textContent, 'emptyGroup');
    page.find('.ordo-cb-group [data-ordo-add-condition="group"]').click();
    page.find('[data-ordo-condition-type="spent"]').click();
    page.find('.ordo-cb-group [data-ordo-add-group="group"]').click();
    assert.equal(show(page.tree), 'spent and [spent or []]');
    assert.equal(page.tree.items[1].items[1].logic, 'all');
    assert.ok(page.field('[1][items][0][amount]'));

    page.find('.ordo-cb-group .ordo-cb-row .ordo-cb-remove').click();
    assert.equal(show(page.tree), 'spent and [[]]');
    page.find('.ordo-cb-group .ordo-cb-remove').click();
    assert.equal(show(page.tree), 'spent');
});

QUnit.test('a full list offers no more conditions', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('spent'), leaf('spent'), leaf('spent'), leaf('spent')] });

    assert.true(page.find('[data-ordo-add-condition]').disabled);
    assert.true(page.find('[data-ordo-add-group]').disabled);
    assert.equal(page.find('.ordo-cb-actions .ordo-cb-muted').textContent, 'limit');
});

QUnit.test('undo goes back one edit at a time, a typed value counts as one edit', (assert) => {
    const page = mount({ logic: 'all', items: [leaf('spent', { amount: '1' }), leaf('custom')] });
    const undo = () => page.find('[data-ordo-undo]');
    const amount = page.field('[0][amount]');

    assert.true(undo().hidden);
    page.type(amount, '25', 'input');
    page.type(amount, '250', 'input');
    global.$(amount).trigger('change');
    assert.false(undo().hidden);
    page.all('.ordo-cb-remove')[1].click();
    assert.equal(show(page.tree), 'spent');

    undo().click();
    assert.equal(show(page.tree), 'spent and custom');
    assert.equal(page.tree.items[0].params.amount, '250');
    undo().click();
    assert.equal(page.tree.items[0].params.amount, '1');
    assert.equal(page.field('[0][amount]').value, '1');
    assert.true(undo().hidden);
});

QUnit.module('segment-condition-field');

QUnit.test('fills the form data and marks the counted size as outdated only after an edit', (assert) => {
    const data = { 'data.conditions.conditions': [{ type: 'spent', params_json: '{"amount":"5"}' }], 'data.condition_logic': 'any' };
    const component = loadModule(
        'view/adminhtml/web/js/segment-condition-field.js',
        `<div class="ordo-audience-size-panel" data-audience-size-texts='{"changedHint":"changed"}'>`
        + '<span data-audience-size-hint></span></div>'
        + '<script type="application/json" id="ordo-segment-condition-config">' + JSON.stringify(CONFIG) + '</script>'
        + '<div id="builder"></div>'
    );
    const container = document.getElementById('builder');
    const hint = document.querySelector('[data-audience-size-hint]');

    component.source = { get: (key) => data[key], set: (key, value) => { data[key] = value; } };
    component.mountBuilder(container);

    assert.equal(data['data.condition_logic'], 'any');
    assert.deepEqual(data['data.conditions'], { conditions: [{ type: 'spent', params_json: '{"amount":"5"}' }] });
    assert.equal(hint.textContent, '');

    container.querySelector('.ordo-cb-remove').click();
    assert.deepEqual(data['data.conditions'], { conditions: [] });
    assert.equal(hint.textContent, 'changed');
});
