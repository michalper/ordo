'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const CONFIG = {
    menu: [
        { label: 'Tags', items: [{ value: 'add_tag', label: 'Add a tag' }, { value: 'remove_tag', label: 'Remove a tag' }] },
        { label: 'Other', items: [
            { value: 'add_points', label: 'Add points' }, { value: 'change_customer_group', label: 'Change group' },
            { value: 'assign_lead_routing_rule', label: 'Assign' }
        ] }
    ],
    texts: { title: 'Choose', chooseAnother: 'Another', close: 'Close', confirm: 'Sure?' }
};

function mount() {
    loadModule(
        'view/adminhtml/web/js/segment-bulk-actions.js',
        `<details class="ordo-bulk-actions-panel" data-bulk-actions='${JSON.stringify(CONFIG)}'><form>
            <input type="hidden" name="action_type" value="">
            <strong data-bulk-action-name hidden></strong>
            <input type="text" name="tag" disabled hidden data-bulk-action-field="add_tag remove_tag">
            <input type="number" name="points" disabled hidden data-bulk-action-field="add_points">
            <select name="group_id" disabled hidden data-bulk-action-field="change_customer_group">
                <option value="">Group</option><option value="2">Wholesale</option>
            </select>
            <button type="submit" hidden>Run</button>
            <button type="button" data-bulk-action-choose>Choose an action</button>
        </form></details>`
    );
    const form = document.querySelector('form');
    const find = (selector) => form.closest('details').querySelector(selector);

    form.submitted = 0;
    form.submit = () => { form.submitted++; };
    global.lastConfirm = null;

    return {
        form,
        find,
        choose: (action) => {
            find('[data-bulk-action-choose]').click();
            find(`[data-ordo-choice="${action}"]`).click();
        },
        sent: () => [...form.elements].filter((node) => node.name && !node.disabled).map((node) => node.name)
    };
}

QUnit.module('segment-bulk-actions');

QUnit.test('shows and sends only the field of the chosen action', (assert) => {
    const page = mount();

    assert.true(page.find('[type="submit"]').hidden, 'nothing to run yet');
    page.choose('remove_tag');

    assert.equal(page.form.elements.action_type.value, 'remove_tag');
    assert.equal(page.find('[data-bulk-action-name]').textContent, 'Remove a tag');
    assert.ok(page.find('[data-bulk-action-name] svg'));
    assert.false(page.find('[type="submit"]').hidden);
    assert.false(page.find('[name="tag"]').hidden);
    assert.deepEqual(page.sent(), ['action_type', 'tag']);
    assert.equal(document.activeElement, page.find('[name="tag"]'));
    assert.equal(page.find('[data-bulk-action-choose]').textContent, 'Another');

    page.choose('add_points');
    assert.equal(page.find('[data-bulk-action-name]').textContent, 'Add points');
    assert.true(page.find('[name="tag"]').hidden);
    assert.deepEqual(page.sent(), ['action_type', 'points']);

    page.choose('assign_lead_routing_rule');
    assert.deepEqual(page.sent(), ['action_type']);
});

QUnit.test('runs only after it was confirmed', (assert) => {
    const page = mount();

    page.choose('add_tag');
    page.find('[name="tag"]').value = '<b>vip</b>';
    global.$(page.form).trigger('submit');

    assert.equal(page.form.submitted, 0);
    assert.equal(global.lastConfirm.title, 'Add a tag: &lt;b&gt;vip&lt;/b&gt;');
    assert.equal(global.lastConfirm.content, 'Sure?');
    global.lastConfirm.actions.confirm();
    assert.equal(page.form.submitted, 1);

    page.choose('change_customer_group');
    page.find('[name="group_id"]').value = '2';
    global.$(page.form).trigger('submit');
    assert.equal(global.lastConfirm.title, 'Change group: Wholesale', 'the name, not the id');

    page.choose('assign_lead_routing_rule');
    global.$(page.form).trigger('submit');
    assert.equal(global.lastConfirm.title, 'Assign');
});
