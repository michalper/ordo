'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const MODULE_PATH = 'view/adminhtml/web/js/segment-group-modal.js';

function wait(ms) {
    return new Promise(function (resolve) {
        setTimeout(resolve, ms);
    });
}

QUnit.module('Ordo_Automation/js/segment-group-modal', function () {
    QUnit.test('readTypeOptions() includes "group" (nesting is arbitrarily deep) and preserves each option\'s label text', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select>'
            + '<option value="tag">Has Tag</option>'
            + '<option value="group">Group (nested AND/OR)</option>'
            + '</select></div>'
        );

        assert.deepEqual(api.readTypeOptions(), [
            { value: 'tag', label: 'Has Tag' },
            { value: 'group', label: 'Group (nested AND/OR)' }
        ]);
    });

    QUnit.test('readTypeOptions() keeps each option\'s <optgroup> category', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select>'
            + '<optgroup label="Segments"><option value="in_segment">In Segment</option></optgroup>'
            + '<option value="group">Group (nested AND/OR)</option>'
            + '</select></div>'
        );

        assert.deepEqual(api.readTypeOptions(), [
            { value: 'in_segment', label: 'In Segment', group: 'Segments' },
            { value: 'group', label: 'Group (nested AND/OR)' }
        ]);
    });

    QUnit.test('readTypeOptions() reads categories from Magento_Ui\'s flat header-optgroup markup and trims indentation', function (assert) {
        // What Magento_Ui's optgroup binding really renders: an empty <optgroup> as a header,
        // then indented sibling options whose data-title is "Category/Label".
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select>'
            + '<optgroup label="Segments"></optgroup>'
            + '<option value="in_segment" data-title="Segments/In Segment">      In Segment</option>'
            + '<optgroup label="Customer Profile"></optgroup>'
            + '<option value="country_in" data-title="Customer Profile/Country Is">      Country Is</option>'
            + '<option value="group" data-title="Group (nested AND/OR)">Group (nested AND/OR)</option>'
            + '</select></div>'
        );

        assert.deepEqual(api.readTypeOptions(), [
            { value: 'in_segment', label: 'In Segment', group: 'Segments' },
            { value: 'country_in', label: 'Country Is', group: 'Customer Profile' },
            { value: 'group', label: 'Group (nested AND/OR)' }
        ]);
    });

    QUnit.test('appendTypeOptions() rebuilds one <optgroup> per category and leaves ungrouped options plain', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $select = global.$('<select></select>');

        api.appendTypeOptions($select, [
            { value: 'tag', label: 'Has Tag', group: 'Tags & Behavior' },
            { value: 'in_segment', label: 'In Segment', group: 'Segments' },
            { value: 'visitor_tag', label: 'Visitor Has Tag', group: 'Tags & Behavior' },
            { value: 'group', label: 'Group (nested AND/OR)' }
        ]);

        const groups = $select.children('optgroup');
        assert.strictEqual(groups.length, 2);
        assert.strictEqual(groups.eq(0).attr('label'), 'Tags & Behavior');
        assert.deepEqual(groups.eq(0).find('option').map(function () {
            return this.value;
        }).get(), ['tag', 'visitor_tag']);
        assert.strictEqual(groups.eq(1).attr('label'), 'Segments');
        assert.strictEqual($select.children('option').val(), 'group');
    });

    QUnit.test('renderValueField() renders a labeled text input for a type with a dedicated field', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'score_at_least', { threshold: '999' });

        assert.strictEqual($wrap.find('label').text(), 'Minimum score');
        assert.strictEqual($wrap.find('input').val(), '999');
        assert.strictEqual($wrap.children('input, select').data('valueKey'), 'threshold');
    });

    QUnit.test('renderValueField() falls back to a JSON textarea for a type with no dedicated field', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $wrap = global.$('<div></div>');

        // No real ConditionPool type reaches this branch anymore - every registered type has a
        // dedicated field (text, or select for in_segment/not_in_segment/loyalty_tier_at_least).
        // Exercised here with a made-up type so the defensive fallback path itself stays covered.
        api.renderValueField($wrap, 'some_future_condition_type', { anything: 3 });

        assert.strictEqual($wrap.find('label').text(), 'Advanced (JSON)');
        assert.strictEqual($wrap.find('textarea').val(), '{"anything":3}');
        assert.strictEqual($wrap.children('input, select').length, 0);
    });

    QUnit.test('renderValueField() leaves the JSON textarea blank for an empty params object', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'some_future_condition_type', {});

        assert.strictEqual($wrap.find('textarea').val(), '');
    });

    QUnit.test('renderValueField() shows a fail-closed warning for order_total_gte inside a group', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'order_total_gte', { amount: '50' });

        assert.strictEqual($wrap.find('.ordo-group-event-only-warning').length, 1);
    });

    QUnit.test('renderValueField() shows a fail-closed warning for visitor_tag inside a group', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'visitor_tag', { tag: 'vip' });

        assert.strictEqual($wrap.find('.ordo-group-event-only-warning').length, 1);
    });

    ['cart_subtotal_gte', 'refund_total_gte'].forEach(function (type) {
        QUnit.test('renderValueField() renders an amount field and the fail-closed warning for ' + type, function (assert) {
            const api = loadModule(MODULE_PATH);
            const $wrap = global.$('<div></div>');

            api.renderValueField($wrap, type, { amount: '50' });

            assert.strictEqual($wrap.find('input').val(), '50');
            assert.strictEqual($wrap.children('input, select').data('valueKey'), 'amount');
            assert.strictEqual($wrap.find('.ordo-group-event-only-warning').length, 1);
        });
    });

    QUnit.test('renderValueField() renders an amount field without a warning for clv_at_least', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'clv_at_least', { amount: '2000' });

        assert.strictEqual($wrap.find('input').val(), '2000');
        assert.strictEqual($wrap.children('input, select').data('valueKey'), 'amount');
        assert.strictEqual($wrap.find('.ordo-group-event-only-warning').length, 0);
    });

    QUnit.test('renderValueField() shows no warning for a type that has an effect inside a segment', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'score_at_least', { threshold: '999' });

        assert.strictEqual($wrap.find('.ordo-group-event-only-warning').length, 0);
    });

    QUnit.test('renderValueField() renders a select cloning options from the outer form\'s dedicated select', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="segment_id"><select>'
            + '<option value="1">VIP customers</option>'
            + '<option value="2">Churn risk</option>'
            + '</select></div>'
        );
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'in_segment', { segment_id: '2' });

        assert.strictEqual($wrap.find('label').text(), 'Segment');
        assert.strictEqual($wrap.find('select option').length, 2);
        assert.strictEqual($wrap.find('select').val(), '2');
        assert.strictEqual($wrap.children('input, select').data('valueKey'), 'segment_id');
    });

    QUnit.test('renderValueField() leaves a select at its default option when no value is saved yet', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="segment_id"><select>'
            + '<option value="1">VIP customers</option>'
            + '</select></div>'
        );
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'in_segment', {});

        assert.strictEqual($wrap.find('select').val(), null, 'no option matches an empty saved value');
    });

    QUnit.test('appendInlineRow() + readRows() round-trips a dedicated-field condition', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'score_at_least', label: 'Score At Least' }],
            { type: 'score_at_least', params: { threshold: '42' } },
            function () {}
        );

        assert.deepEqual(api.readRows($rows), [{ type: 'score_at_least', params: { threshold: '42' } }]);
    });

    QUnit.test('appendInlineRow() + readRows() round-trips a select-type condition', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="segment_id"><select>'
            + '<option value="7">Big Spenders</option>'
            + '</select></div>'
        );
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'in_segment', label: 'In Segment' }],
            { type: 'in_segment', params: { segment_id: '7' } },
            function () {}
        );

        assert.deepEqual(api.readRows($rows), [{ type: 'in_segment', params: { segment_id: '7' } }]);
    });

    const OUTER_SELECTS = '<div data-index="event_type"><select>'
        + '<option value="cart_add">Added to Cart</option><option value="wishlist_add">Added to Wishlist</option></select></div>'
        + '<div data-index="campaign_id"><select>'
        + '<option value="">-- Please Select --</option><option value="7">Welcome</option></select></div>'
        + '<div data-index="engagement_type"><select>'
        + '<option value="opened">Opened</option><option value="clicked">Clicked</option></select></div>';

    [
        ['nps_score_at_most', { threshold: '6' }, ['Maximum score (0-10)']],
        ['survey_response_equals', { question: 'Size?', response_text: 'M' }, ['Question', 'Expected answer']],
        [
            'event_occurred',
            { event_type: 'wishlist_add', event_key: 'MUG', within_days: '14' },
            ['Event', 'SKU (optional)', 'Within days']
        ],
        [
            'message_engaged',
            { campaign_id: '7', engagement_type: 'clicked', engagement_within_days: '30' },
            ['Campaign', 'Opened or clicked', 'Within days']
        ]
    ].forEach(function ([type, params, labels]) {
        QUnit.test('a saved ' + type + ' condition has its own fields and is read back unchanged', function (assert) {
            const api = loadModule(MODULE_PATH, OUTER_SELECTS);
            const $rows = global.$('<div></div>');

            api.appendInlineRow($rows, [{ value: type, label: type }], { type: type, params: params }, function () {});

            assert.strictEqual($rows.find('textarea').length, 0);
            assert.deepEqual($rows.find('label').map(function () { return this.textContent; }).get(), labels);
            assert.deepEqual(api.readRows($rows), [{ type: type, params: params }]);
        });
    });

    QUnit.test('fields left blank are not saved', function (assert) {
        const api = loadModule(MODULE_PATH, OUTER_SELECTS);
        const $rows = global.$('<div></div>');

        api.appendInlineRow($rows, [{ value: 'event_occurred', label: 'Event' }], { type: 'event_occurred' }, function () {});
        assert.deepEqual(api.readRows($rows), [{ type: 'event_occurred', params: {} }]);

        $rows.find('select.ordo-group-value-select').val('wishlist_add');
        assert.deepEqual(api.readRows($rows), [{ type: 'event_occurred', params: { event_type: 'wishlist_add' } }]);
    });

    QUnit.test('readRows() splits a comma-separated "tag" value into a tags array', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'tag', label: 'Has Tag' }],
            { type: 'tag', params: { tags: 'vip, loyal ,  ' } },
            function () {}
        );

        assert.deepEqual(api.readRows($rows), [{ type: 'tag', params: { tags: ['vip', 'loyal'] } }]);
    });

    QUnit.test('readRows() drops a "tag" value that is only commas/whitespace instead of writing an empty array', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'tag', label: 'Has Tag' }],
            { type: 'tag', params: { tags: ' , , ' } },
            function () {}
        );

        assert.deepEqual(api.readRows($rows), [{ type: 'tag', params: {} }]);
    });

    QUnit.test('appendInlineRow() tolerates a condition with no params key at all', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        api.appendInlineRow($rows, [{ value: 'tag', label: 'Has Tag' }], { type: 'tag' }, function () {});

        assert.strictEqual($rows.find('input').val(), '');
    });

    QUnit.test('readRows() treats a select-type value with no options at all as an empty string, not null', function (assert) {
        const api = loadModule(MODULE_PATH); // no data-index="segment_id" markup - readSelectOptions() finds nothing
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'in_segment', label: 'In Segment' }],
            { type: 'in_segment', params: {} },
            function () {}
        );

        assert.deepEqual(api.readRows($rows), [{ type: 'in_segment', params: {} }]);
    });

    QUnit.test('readRows() drops an empty dedicated value instead of writing an empty-string param', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'tag', label: 'Has Tag' }],
            { type: 'tag', params: { tag: 'vip' } },
            function () {}
        );
        $rows.find('input').val('');

        assert.deepEqual(api.readRows($rows), [{ type: 'tag', params: {} }]);
    });

    QUnit.test('readRows() tolerates invalid JSON in the fallback textarea instead of throwing', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'some_future_condition_type', label: 'Some Future Condition Type' }],
            { type: 'some_future_condition_type', params: {} },
            function () {}
        );
        $rows.find('textarea').val('{not valid json');

        assert.deepEqual(api.readRows($rows), [{ type: 'some_future_condition_type', params: {} }]);
    });

    QUnit.test('readRows() visibly marks invalid JSON instead of failing silently', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        // in_segment now renders a <select> (see the "select cloning" test above) - this exercises
        // the still-real JSON-fallback path via a type with no dedicated field at all.
        api.appendInlineRow(
            $rows,
            [{ value: 'some_future_condition_type', label: 'Some Future Condition Type' }],
            { type: 'some_future_condition_type', params: {} },
            function () {}
        );
        $rows.find('textarea').val('{not valid json');
        api.readRows($rows);

        assert.strictEqual($rows.find('textarea').hasClass('ordo-group-json-invalid'), true);
        assert.strictEqual($rows.find('.ordo-group-json-error-message').length, 1);
    });

    QUnit.test('readRows() marks a blank fallback textarea as valid', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'some_future_condition_type', label: 'Some Future Condition Type' }],
            { type: 'some_future_condition_type', params: {} },
            function () {}
        );

        assert.deepEqual(api.readRows($rows), [{ type: 'some_future_condition_type', params: {} }]);
        assert.strictEqual($rows.find('textarea').hasClass('ordo-group-json-invalid'), false);
    });

    QUnit.test('readRows() clears the invalid marker once the JSON is fixed', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'some_future_condition_type', label: 'Some Future Condition Type' }],
            { type: 'some_future_condition_type', params: {} },
            function () {}
        );
        $rows.find('textarea').val('{not valid json');
        api.readRows($rows);
        $rows.find('textarea').val('{"anything": 3}');
        api.readRows($rows);

        assert.strictEqual($rows.find('textarea').hasClass('ordo-group-json-invalid'), false);
        assert.strictEqual($rows.find('.ordo-group-json-error-message').length, 0);
    });

    QUnit.test('appendInlineRow()\'s delete button removes the row and calls sync', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');
        let syncCalls = 0;

        api.appendInlineRow(
            $rows,
            [{ value: 'tag', label: 'Has Tag' }],
            { type: 'tag', params: { tag: 'vip' } },
            function () { syncCalls++; }
        );
        assert.strictEqual($rows.find('.ordo-group-row').length, 1);

        $rows.find('.ordo-group-row-delete').trigger('click');

        assert.strictEqual($rows.find('.ordo-group-row').length, 0, 'the row is removed from the DOM');
        assert.strictEqual(syncCalls, 1, 'sync is called exactly once');
    });

    QUnit.test('appendInlineRow() calls sync and re-renders the value field when the type changes', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $rows = global.$('<div></div>');
        let syncCalls = 0;

        api.appendInlineRow(
            $rows,
            [
                { value: 'tag', label: 'Has Tag' },
                { value: 'score_at_least', label: 'Score At Least' }
            ],
            { type: 'tag', params: { tag: 'vip' } },
            function () { syncCalls++; }
        );

        $rows.find('select').val('score_at_least').trigger('change');

        assert.strictEqual($rows.find('.ordo-group-value label').text(), 'Minimum score');
        assert.strictEqual(syncCalls, 1);
    });

    QUnit.test('buildInlinePanel() starts empty when the saved JSON parses to something other than an array', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $groupCell = global.$('<td></td>');
        const $jsonField = global.$('<textarea>{"not":"an array"}</textarea>');

        api.buildInlinePanel($groupCell, $jsonField);

        assert.strictEqual($groupCell.find('.ordo-group-row').length, 0);
    });

    QUnit.test('buildInlinePanel() treats an empty saved value as an empty condition list, not corrupted JSON', function (assert) {
        const api = loadModule(MODULE_PATH);
        const $groupCell = global.$('<td></td>');
        const $jsonField = global.$('<textarea></textarea>');

        api.buildInlinePanel($groupCell, $jsonField);

        assert.strictEqual($groupCell.find('.ordo-group-row').length, 0);
        assert.strictEqual($groupCell.find('.ordo-group-json-error-message').length, 0);
    });

    QUnit.test('buildInlinePanel()\'s "+ Add Condition" button appends a row and writes it back to the hidden field', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select><option value="tag">Has Tag</option></select></div>'
        );
        const $groupCell = global.$('<td></td>');
        const $jsonField = global.$('<textarea>[]</textarea>');
        let changeEvents = 0;

        $jsonField.on('change', function () { changeEvents++; });

        api.buildInlinePanel($groupCell, $jsonField);
        $groupCell.find('.ordo-group-inline-add').trigger('click');

        assert.strictEqual($groupCell.find('.ordo-group-row').length, 1);
        assert.deepEqual(JSON.parse($jsonField.val()), [{ type: 'tag', params: {} }]);
        assert.strictEqual(changeEvents, 1);
    });

    QUnit.test('refreshGroupRows() skips a row with no group_logic cell instead of throwing', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<table data-index="conditions"><tbody><tr class="data-row">'
            + '<td><div data-index="type"><select>'
            + '<option value="group" selected>Group (nested AND/OR)</option>'
            + '</select></div></td>'
            + '<td><textarea name="conditions[0][group_conditions_json]">[]</textarea></td>'
            + '</tr></tbody></table>'
        );

        api.refreshGroupRows();

        assert.strictEqual(global.$('.ordo-group-inline').length, 0);
    });

    QUnit.test('a change on any select inside conditions schedules a re-scan via refreshGroupRows after a tick delay', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select><option value="tag">Has Tag</option></select></div>'
        );
        const originalSetTimeout = global.setTimeout;
        let capturedDelay = null;
        let capturedCallback = null;

        // Same setTimeout-stubbing technique as segment-sku-autocomplete.test.js's focusout test -
        // asserts the *contract* (a tick-delayed re-scan is scheduled, via refreshGroupRows itself
        // - see this module's own comment on the delegate for why the delay exists) without
        // depending on real elapsed time.
        global.setTimeout = function (callback, delay) {
            capturedDelay = delay;
            capturedCallback = callback;
            return 0;
        };

        try {
            global.$('[data-index="conditions"] select').trigger('change');

            assert.strictEqual(capturedDelay, 50);
            assert.strictEqual(capturedCallback, api.refreshGroupRows);
        } finally {
            global.setTimeout = originalSetTimeout;
        }
    });

    QUnit.test('clicking an add/delete row button schedules a re-scan via refreshGroupRows after a tick delay', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><button data-action="add_new_row">Add</button></div>'
        );
        const originalSetTimeout = global.setTimeout;
        let capturedDelay = null;
        let capturedCallback = null;

        global.setTimeout = function (callback, delay) {
            capturedDelay = delay;
            capturedCallback = callback;
            return 0;
        };

        try {
            global.$('[data-index="conditions"] button[data-action="add_new_row"]').trigger('click');

            assert.strictEqual(capturedDelay, 150);
            assert.strictEqual(capturedCallback, api.refreshGroupRows);
        } finally {
            global.setTimeout = originalSetTimeout;
        }
    });

    QUnit.test('refreshGroupRows() builds an inline panel for a "group" row and is idempotent', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<table data-index="conditions"><tbody><tr class="data-row">'
            + '<td><div data-index="type"><select>'
            + '<option value="tag">Has Tag</option>'
            + '<option value="group" selected>Group (nested AND/OR)</option>'
            + '</select></div></td>'
            + '<td><div data-index="group_logic"></div></td>'
            + '<td><textarea name="conditions[0][group_conditions_json]">'
            + '[{"type":"tag","params":{"tag":"vip"}}]</textarea></td>'
            + '</tr></tbody></table>'
        );

        api.refreshGroupRows();

        const $panels = global.$('.ordo-group-inline');

        assert.strictEqual($panels.length, 1, 'builds exactly one inline panel');
        assert.strictEqual($panels.find('.ordo-group-row').length, 1, 'renders the one existing condition inline');

        api.refreshGroupRows();

        assert.strictEqual(global.$('.ordo-group-inline').length, 1, 'does not duplicate the panel on a second scan');
    });

    QUnit.test('a DOM mutation inside the conditions tbody triggers a re-scan via the MutationObserver, with no click/change event at all', async function (assert) {
        // Covers the dynamicRows-initial-render race this file's own docblock (lines 32-49)
        // describes: a row appearing in the DOM well after domReady!, with no user-driven
        // change/click event ever firing - only the MutationObserver on the tbody catches it.
        loadModule(MODULE_PATH, '<table data-index="conditions"><tbody></tbody></table>');

        const $tbody = global.$('[data-index="conditions"] tbody');

        assert.strictEqual($tbody.find('.ordo-group-inline').length, 0, 'nothing to scan yet at load time');

        $tbody.append(
            '<tr class="data-row">'
            + '<td><div data-index="type"><select>'
            + '<option value="group" selected>Group (nested AND/OR)</option>'
            + '</select></div></td>'
            + '<td><div data-index="group_logic"></div></td>'
            + '<td><textarea name="conditions[0][group_conditions_json]">[]</textarea></td>'
            + '</tr>'
        );

        await wait(10);

        assert.strictEqual($tbody.find('.ordo-group-inline').length, 1, 'observer-triggered scan built the panel');
    });

    QUnit.test('appendInlineRow() renders a nested group panel for a "group" condition, recursively', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select>'
            + '<option value="tag">Has Tag</option>'
            + '<option value="group">Group (nested AND/OR)</option>'
            + '</select></div>'
        );
        const $rows = global.$('<div></div>');

        api.appendInlineRow(
            $rows,
            [{ value: 'group', label: 'Group (nested AND/OR)' }],
            {
                type: 'group',
                group_logic: 'any',
                group_conditions_json: JSON.stringify([{ type: 'tag', params: { tags: ['vip'] } }])
            },
            function () {}
        );

        const $panel = $rows.find('.ordo-group-nested-panel');

        assert.strictEqual($panel.length, 1, 'renders exactly one nested panel');
        assert.strictEqual($panel.find('.ordo-group-nested-logic').val(), 'any');
        assert.strictEqual($panel.find('.ordo-group-rows').children('.ordo-group-row').length, 1, 'renders the one saved nested condition');
    });

    QUnit.test('readRows() round-trips a single level of nested group', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select>'
            + '<option value="score_at_least">Score At Least</option>'
            + '<option value="group">Group (nested AND/OR)</option>'
            + '</select></div>'
        );
        const $rows = global.$('<div></div>');
        const nested = JSON.stringify([{ type: 'score_at_least', params: { threshold: '10' } }]);

        api.appendInlineRow(
            $rows,
            [{ value: 'group', label: 'Group (nested AND/OR)' }],
            { type: 'group', group_logic: 'any', group_conditions_json: nested },
            function () {}
        );

        assert.deepEqual(api.readRows($rows), [{ type: 'group', group_logic: 'any', group_conditions_json: nested }]);
    });

    QUnit.test('readRows() round-trips a group nested two levels deep - nesting is arbitrarily deep', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select>'
            + '<option value="score_at_least">Score At Least</option>'
            + '<option value="group">Group (nested AND/OR)</option>'
            + '</select></div>'
        );
        const $rows = global.$('<div></div>');
        const innermost = JSON.stringify([{ type: 'score_at_least', params: { threshold: '5' } }]);
        const middle = JSON.stringify([{ type: 'group', group_logic: 'all', group_conditions_json: innermost }]);

        api.appendInlineRow(
            $rows,
            [{ value: 'group', label: 'Group (nested AND/OR)' }],
            { type: 'group', group_logic: 'any', group_conditions_json: middle },
            function () {}
        );

        assert.deepEqual(api.readRows($rows), [{ type: 'group', group_logic: 'any', group_conditions_json: middle }]);
    });

    QUnit.test('a nested group panel\'s own "+ Add Condition" button adds a row and calls the threaded sync', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select><option value="tag">Has Tag</option>'
            + '<option value="group">Group (nested AND/OR)</option></select></div>'
        );
        const $rows = global.$('<div></div>');
        let syncCalls = 0;

        api.appendInlineRow(
            $rows,
            [{ value: 'group', label: 'Group (nested AND/OR)' }],
            { type: 'group', group_logic: 'all', group_conditions_json: '[]' },
            function () { syncCalls++; }
        );

        $rows.find('.ordo-group-nested-panel .ordo-group-inline-add').trigger('click');

        assert.strictEqual($rows.find('.ordo-group-nested-panel .ordo-group-row').length, 1);
        assert.strictEqual(syncCalls, 1, 'the OUTERMOST sync is called, not a disconnected no-op');
    });

    QUnit.test('changing a nested group\'s own "Group matches" selector calls the threaded sync', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select><option value="group">Group (nested AND/OR)</option></select></div>'
        );
        const $rows = global.$('<div></div>');
        let syncCalls = 0;

        api.appendInlineRow(
            $rows,
            [{ value: 'group', label: 'Group (nested AND/OR)' }],
            { type: 'group', group_logic: 'all', group_conditions_json: '[]' },
            function () { syncCalls++; }
        );

        $rows.find('.ordo-group-nested-logic').val('any').trigger('change');

        assert.strictEqual(syncCalls, 1);
        assert.deepEqual(api.readRows($rows), [{ type: 'group', group_logic: 'any', group_conditions_json: '[]' }]);
    });

    QUnit.test('buildGroupPanel() defaults sync to a no-op when none is given', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select><option value="tag">Has Tag</option></select></div>'
        );
        const $container = global.$('<div></div>');

        api.buildGroupPanel($container, {});
        $container.find('.ordo-group-inline-add').trigger('click');

        assert.strictEqual($container.find('.ordo-group-row').length, 1, 'does not throw with no sync supplied');
    });

    QUnit.test('renderValueField() renders a nested group panel for type "group", seeded from group_logic/group_conditions_json', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<div data-index="conditions"><select><option value="tag">Has Tag</option></select></div>'
        );
        const $wrap = global.$('<div></div>');

        api.renderValueField($wrap, 'group', {
            group_logic: 'any',
            group_conditions_json: JSON.stringify([{ type: 'tag', params: { tags: ['vip'] } }])
        }, function () {});

        assert.strictEqual($wrap.find('.ordo-group-nested-logic').val(), 'any');
        assert.strictEqual($wrap.find('.ordo-group-row').length, 1);
    });

    QUnit.test('refreshGroupRows() rebuilds a panel that was built empty before the saved group JSON was available', function (assert) {
        // The initial-render race AdminCreateSegmentWithNestedGroupConditionTest caught in CI
        // (run 37191250499): a MutationObserver-driven scan sees the row's type already set to
        // "group" while the group_conditions_json textarea's value hasn't been rendered yet, so
        // the panel is built with zero rows - a later scan with the real value must tear the
        // empty shell down and rebuild, not skip via the already-built guard.
        const api = loadModule(
            MODULE_PATH,
            '<table data-index="conditions"><tbody><tr class="data-row">'
            + '<td><div data-index="type"><select>'
            + '<option value="tag">Has Tag</option>'
            + '<option value="group" selected>Group (nested AND/OR)</option>'
            + '</select></div></td>'
            + '<td><div data-index="group_logic"></div></td>'
            + '<td><textarea name="conditions[0][group_conditions_json]"></textarea></td>'
            + '</tr></tbody></table>'
        );

        api.refreshGroupRows();
        assert.strictEqual(global.$('.ordo-group-inline').length, 1, 'panel built from the not-yet-bound (empty) textarea');
        assert.strictEqual(global.$('.ordo-group-row').length, 0, 'with zero rows');

        global.$('textarea[name*="[group_conditions_json]"]').val('[{"type":"tag","params":{"tag":"vip"}}]');
        api.refreshGroupRows();

        assert.strictEqual(global.$('.ordo-group-inline').length, 1, 'still exactly one panel after the rebuild');
        assert.strictEqual(global.$('.ordo-group-row').length, 1, 'rebuilt panel renders the saved condition');
    });

    QUnit.test('refreshGroupRows() leaves a legitimately empty group panel alone on a re-scan', function (assert) {
        // '[]' in the textarea with zero rows is the consistent state a user who deleted a
        // group's last row ends in - not the stale too-early build above, so no rebuild.
        const api = loadModule(
            MODULE_PATH,
            '<table data-index="conditions"><tbody><tr class="data-row">'
            + '<td><div data-index="type"><select>'
            + '<option value="group" selected>Group (nested AND/OR)</option>'
            + '</select></div></td>'
            + '<td><div data-index="group_logic"></div></td>'
            + '<td><textarea name="conditions[0][group_conditions_json]">[]</textarea></td>'
            + '</tr></tbody></table>'
        );

        api.refreshGroupRows();
        global.$('.ordo-group-inline').attr('data-test-original', '1');

        api.refreshGroupRows();

        assert.strictEqual(global.$('.ordo-group-inline').length, 1, 'still exactly one panel');
        assert.strictEqual(global.$('.ordo-group-inline').attr('data-test-original'), '1', 'the original panel element survived, not a rebuild');
    });

    QUnit.test('refreshGroupRows() keeps the corrupted-JSON notice instead of rebuilding over it on a re-scan', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<table data-index="conditions"><tbody><tr class="data-row">'
            + '<td><div data-index="type"><select>'
            + '<option value="group" selected>Group (nested AND/OR)</option>'
            + '</select></div></td>'
            + '<td><div data-index="group_logic"></div></td>'
            + '<td><textarea name="conditions[0][group_conditions_json]">{not valid json</textarea></td>'
            + '</tr></tbody></table>'
        );

        api.refreshGroupRows();
        assert.strictEqual(global.$('.ordo-group-json-error-message').length, 1);

        api.refreshGroupRows();

        assert.strictEqual(global.$('.ordo-group-inline').length, 1, 'still exactly one panel');
        assert.strictEqual(global.$('.ordo-group-json-error-message').length, 1, 'corruption notice preserved, not wiped by a rebuild');
    });

    QUnit.test('refreshGroupRows() removes the inline panel once the row is no longer type "group"', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<table data-index="conditions"><tbody><tr class="data-row">'
            + '<td><div data-index="type"><select>'
            + '<option value="tag" selected>Has Tag</option>'
            + '<option value="group">Group (nested AND/OR)</option>'
            + '</select></div></td>'
            + '<td><div data-index="group_logic"></div></td>'
            + '<td><textarea name="conditions[0][group_conditions_json]">[]</textarea></td>'
            + '</tr></tbody></table>'
        );

        global.$('[data-index="type"] select').val('group');
        api.refreshGroupRows();
        assert.strictEqual(global.$('.ordo-group-inline').length, 1);

        global.$('[data-index="type"] select').val('tag');
        api.refreshGroupRows();
        assert.strictEqual(global.$('.ordo-group-inline').length, 0, 'panel removed once the row is no longer a group');
    });

    QUnit.test('refreshGroupRows() shows a visible message and starts empty when the saved group JSON is corrupted', function (assert) {
        const api = loadModule(
            MODULE_PATH,
            '<table data-index="conditions"><tbody><tr class="data-row">'
            + '<td><div data-index="type"><select>'
            + '<option value="group" selected>Group (nested AND/OR)</option>'
            + '</select></div></td>'
            + '<td><div data-index="group_logic"></div></td>'
            + '<td><textarea name="conditions[0][group_conditions_json]">{not valid json</textarea></td>'
            + '</tr></tbody></table>'
        );

        api.refreshGroupRows();

        assert.strictEqual(global.$('.ordo-group-row').length, 0, 'starts with no rows rather than throwing');
        assert.strictEqual(global.$('.ordo-group-json-error-message').length, 1, 'shows a visible corruption notice');
    });
});
