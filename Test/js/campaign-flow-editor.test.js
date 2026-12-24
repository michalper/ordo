'use strict';

const QUnit = require('qunit');
const { loadModule } = require('./support/load-module');

const MODULE_PATH = 'view/adminhtml/web/js/campaign-flow-editor.js';

/**
 * unionNodeOutputConnections()/findDisconnectedNodeIds() are pure top-level helpers (no DOM,
 * jQuery, or Drawflow dependency of their own - see the module's own comment on why they were
 * pulled out of buildConnectivityGroups()/validateFlow() in the first place), exposed as
 * properties on the exported initCampaignFlowEditor function purely for this test to reach them.
 */
QUnit.module('Ordo_Automation/js/campaign-flow-editor', function () {
    QUnit.test('unionNodeOutputConnections() unions the source node with every connected target', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const calls = [];
        const union = function (a, b) {
            calls.push([a, b]);
        };
        const node = {
            outputs: {
                output_1: { connections: [{ node: '2' }, { node: '3' }] },
                output_2: { connections: [{ node: '4' }] }
            }
        };

        initCampaignFlowEditor.unionNodeOutputConnections('1', node, union);

        assert.deepEqual(calls, [['1', '2'], ['1', '3'], ['1', '4']]);
    });

    QUnit.test('unionNodeOutputConnections() is a no-op for a node with no outputs', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const calls = [];

        initCampaignFlowEditor.unionNodeOutputConnections('1', {}, function () {
            calls.push(true);
        });

        assert.deepEqual(calls, []);
    });

    QUnit.test('findDisconnectedNodeIds() returns every id whose group root differs from the primary root', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const roots = { 1: 'A', 2: 'A', 3: 'B' };
        const groups = { find: function (id) { return roots[id]; } };

        assert.deepEqual(
            initCampaignFlowEditor.findDisconnectedNodeIds({ 1: {}, 2: {}, 3: {} }, groups, 'A'),
            ['3']
        );
    });

    QUnit.test('findDisconnectedNodeIds() returns an empty array when every node shares the primary root', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const groups = { find: function () { return 'A'; } };

        assert.deepEqual(initCampaignFlowEditor.findDisconnectedNodeIds({ 1: {}, 2: {} }, groups, 'A'), []);
    });

    QUnit.test('paletteItemMatchesQuery() matches on label substring, case-insensitively', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.true(initCampaignFlowEditor.paletteItemMatchesQuery('Order total at least', 'order_total_gte', 'TOTAL'));
        assert.false(initCampaignFlowEditor.paletteItemMatchesQuery('Order total at least', 'order_total_gte', 'zzz'));
    });

    QUnit.test('paletteItemMatchesQuery() matches on the raw type when the label does not', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.true(initCampaignFlowEditor.paletteItemMatchesQuery('Order total at least', 'order_total_gte', 'gte'));
    });

    QUnit.test('paletteItemMatchesQuery() treats a blank or whitespace-only query as matching everything', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.true(initCampaignFlowEditor.paletteItemMatchesQuery('Order total at least', 'order_total_gte', ''));
        assert.true(initCampaignFlowEditor.paletteItemMatchesQuery('Order total at least', 'order_total_gte', '   '));
    });

    QUnit.test('paletteItemMatchesQuery() treats a missing label as an empty string rather than throwing', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.true(initCampaignFlowEditor.paletteItemMatchesQuery(undefined, 'order_total_gte', 'gte'));
    });

    QUnit.test('paletteItemMatchesQuery() treats a missing type as an empty string rather than throwing', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.false(initCampaignFlowEditor.paletteItemMatchesQuery('Order total at least', undefined, 'zzz'));
    });

    QUnit.test('cloneSplitVariant() fills in defaults for a bare/malformed raw entry', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.deepEqual(initCampaignFlowEditor.cloneSplitVariant(null), { key: '', weight: 0, actions: [] });
        assert.deepEqual(initCampaignFlowEditor.cloneSplitVariant({}), { key: '', weight: 0, actions: [] });
    });

    QUnit.test('cloneSplitVariant() preserves a well-formed raw entry including its nested actions', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const raw = { key: 'a', weight: 50, actions: [{ type: 'add_tag', params: { tag: 'vip' } }] };

        assert.deepEqual(initCampaignFlowEditor.cloneSplitVariant(raw), raw);
    });

    QUnit.test('cloneSplitVariant() defaults a malformed nested action to a blank type/empty params', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const raw = { key: 'a', weight: 50, actions: [null, { type: 'add_tag' }] };

        assert.deepEqual(
            initCampaignFlowEditor.cloneSplitVariant(raw),
            { key: 'a', weight: 50, actions: [{ type: '', params: {} }, { type: 'add_tag', params: {} }] }
        );
    });

    QUnit.test('buildSplitVariantActionTypeOptionsHtml() excludes "split" itself and marks the selected type', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const html = initCampaignFlowEditor.buildSplitVariantActionTypeOptionsHtml(
            ['add_tag', 'send_email', 'split'],
            { add_tag: 'Add Tag', send_email: 'Send Email' },
            'send_email',
            function (raw) { return raw; }
        );

        assert.notOk(html.includes('value="split"'));
        assert.ok(html.includes('<option value="add_tag">Add Tag</option>'));
        assert.ok(html.includes('<option value="send_email" selected="selected">Send Email</option>'));
    });

    QUnit.test('buildSplitVariantActionTypeOptionsHtml() falls back to the raw type key when no label is known', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const html = initCampaignFlowEditor.buildSplitVariantActionTypeOptionsHtml(
            ['custom_action'],
            {},
            '',
            function (raw) { return raw; }
        );

        assert.ok(html.includes('<option value="custom_action">custom_action</option>'));
    });

    QUnit.test('buildSplitVariantActionTypeOptionsHtml() treats a missing action types list as empty rather than throwing', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const html = initCampaignFlowEditor.buildSplitVariantActionTypeOptionsHtml(
            undefined,
            {},
            '',
            function (raw) { return raw; }
        );

        assert.strictEqual(html, '');
    });

    /**
     * renderVariantEditor() is the interactive widget campaign-flow-editor.js's renderFields()
     * builds for a `split` action's own `variants` field - exposed on the exported function
     * (same pattern as the pure helpers above) so it can be driven directly against a real
     * jsdom container, without needing a working Drawflow instance (Test/js/support's stub
     * Drawflow can't stand in for the real one initCampaignFlowEditor() itself constructs).
     */
    QUnit.module('renderVariantEditor()', function () {
        const TYPES_CONFIG = {
            actions: ['add_tag', 'send_email', 'split'],
            labels: { action: { add_tag: 'Add Tag', send_email: 'Send Email' } }
        };

        QUnit.test('renders one hidden input and no variant blocks for an empty initial list', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', [], TYPES_CONFIG);

            assert.strictEqual($container.find('.ordo-flow-variant-block').length, 0);
            assert.strictEqual($container.find('input[data-field="variants"]').val(), '[]');
        });

        QUnit.test('pre-fills one block per initial variant, with its key/weight and its own actions', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const initial = [
                { key: 'a', weight: 50, actions: [{ type: 'add_tag', params: { tag: 'vip' } }] },
                { key: 'b', weight: 50, actions: [] }
            ];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', initial, TYPES_CONFIG);

            const $blocks = $container.find('.ordo-flow-variant-block');
            assert.strictEqual($blocks.length, 2);
            assert.strictEqual($blocks.eq(0).find('.ordo-flow-variant-key').val(), 'a');
            assert.strictEqual($blocks.eq(0).find('.ordo-flow-variant-weight').val(), '50');
            assert.strictEqual($blocks.eq(0).find('.ordo-flow-variant-action-row').length, 1);
            assert.strictEqual($blocks.eq(0).find('.ordo-flow-variant-action-type').val(), 'add_tag');
            assert.strictEqual($blocks.eq(0).find('.ordo-flow-group-params').val(), '{"tag":"vip"}');
            assert.strictEqual($blocks.eq(1).find('.ordo-flow-variant-action-row').length, 0);
        });

        QUnit.test('"+ Add variant" appends a blank variant block and updates the hidden input', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', [], TYPES_CONFIG);
            $container.find('.ordo-flow-variant-add').trigger('click');

            assert.strictEqual($container.find('.ordo-flow-variant-block').length, 1);
            assert.deepEqual(
                JSON.parse($container.find('input[data-field="variants"]').val()),
                [{ key: '', weight: 0, actions: [] }]
            );
        });

        QUnit.test('editing the key/weight inputs updates the hidden input', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', [{ key: '', weight: 0, actions: [] }], TYPES_CONFIG);
            $container.find('.ordo-flow-variant-key').val('a').trigger('input');
            $container.find('.ordo-flow-variant-weight').val('75').trigger('input');

            assert.deepEqual(
                JSON.parse($container.find('input[data-field="variants"]').val()),
                [{ key: 'a', weight: 75, actions: [] }]
            );
        });

        QUnit.test('"Remove variant" removes that block and re-syncs the hidden input', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const initial = [{ key: 'a', weight: 50, actions: [] }, { key: 'b', weight: 50, actions: [] }];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', initial, TYPES_CONFIG);
            $container.find('.ordo-flow-variant-block').eq(0).find('.ordo-flow-variant-remove').trigger('click');

            assert.strictEqual($container.find('.ordo-flow-variant-block').length, 1);
            assert.strictEqual($container.find('.ordo-flow-variant-key').val(), 'b');
        });

        QUnit.test('"+ Add action" appends a blank action row (defaulting to the first non-split type) to that variant', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', [{ key: 'a', weight: 100, actions: [] }], TYPES_CONFIG);
            $container.find('.ordo-flow-variant-action-add').trigger('click');

            assert.strictEqual($container.find('.ordo-flow-variant-action-row').length, 1);
            assert.strictEqual($container.find('.ordo-flow-variant-action-type').val(), 'add_tag');
            assert.deepEqual(
                JSON.parse($container.find('input[data-field="variants"]').val())[0].actions,
                [{ type: 'add_tag', params: {} }]
            );
        });

        QUnit.test('changing an action\'s type updates the hidden input', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const initial = [{ key: 'a', weight: 100, actions: [{ type: 'add_tag', params: {} }] }];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', initial, TYPES_CONFIG);
            $container.find('.ordo-flow-variant-action-type').val('send_email').trigger('change');

            assert.strictEqual(
                JSON.parse($container.find('input[data-field="variants"]').val())[0].actions[0].type,
                'send_email'
            );
        });

        QUnit.test('an action has its own fields; another type starts with empty ones', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const config = Object.assign({ fields: { action: {
                send_email: [{ name: 'template', label: 'Template' }],
                add_tag: [{ name: 'note', label: 'Note' }]
            } } }, TYPES_CONFIG);
            const saved = () => JSON.parse($container.find('input[data-field="variants"]').val())[0].actions[0];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', [
                { key: 'a', weight: 100, actions: [{ type: 'send_email', params: { template: 'one', extra: 'kept' } }] }
            ], config);

            assert.strictEqual($container.find('textarea').length, 0);
            assert.strictEqual($container.find('[data-group-field="template"]').val(), 'one');
            $container.find('[data-group-field="template"]').val('two').trigger('input');
            assert.deepEqual(saved(), { type: 'send_email', params: { template: 'two', extra: 'kept' } });

            $container.find('.ordo-flow-variant-action-type').val('add_tag').trigger('change');
            assert.deepEqual(saved(), { type: 'add_tag', params: {} });
            assert.strictEqual($container.find('[data-group-field]').length, 1);
            assert.strictEqual($container.find('[data-group-field="note"]').val(), '');
        });

        QUnit.test('editing an action\'s params textarea with valid JSON updates the hidden input', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const initial = [{ key: 'a', weight: 100, actions: [{ type: 'add_tag', params: {} }] }];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', initial, TYPES_CONFIG);
            $container.find('.ordo-flow-group-params').val('{"tag":"vip"}').trigger('input');

            assert.deepEqual(
                JSON.parse($container.find('input[data-field="variants"]').val())[0].actions[0].params,
                { tag: 'vip' }
            );
        });

        QUnit.test('editing an action\'s params textarea with invalid JSON leaves the last-known-good params in place', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const initial = [{ key: 'a', weight: 100, actions: [{ type: 'add_tag', params: { tag: 'vip' } }] }];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', initial, TYPES_CONFIG);
            $container.find('.ordo-flow-group-params').val('{not valid json').trigger('input');

            assert.deepEqual(
                JSON.parse($container.find('input[data-field="variants"]').val())[0].actions[0].params,
                { tag: 'vip' }
            );
        });

        QUnit.test('"Remove action" removes that action row from its variant and re-syncs the hidden input', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const initial = [{
                key: 'a',
                weight: 100,
                actions: [{ type: 'add_tag', params: {} }, { type: 'send_email', params: {} }]
            }];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', initial, TYPES_CONFIG);
            const $removeButton = $container.find('.ordo-flow-variant-action-row').eq(0).find('.ordo-flow-variant-action-remove');

            assert.strictEqual($removeButton.attr('aria-label'), 'Remove action');

            $removeButton.trigger('click');

            assert.strictEqual($container.find('.ordo-flow-variant-action-row').length, 1);
            assert.strictEqual($container.find('.ordo-flow-variant-action-type').val(), 'send_email');
        });

        QUnit.test('renders action type options with raw type names when the config has no action labels at all', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const typesConfigNoLabels = { actions: ['add_tag', 'send_email', 'split'], labels: {} };
            const initial = [{ key: 'a', weight: 100, actions: [{ type: 'add_tag', params: {} }] }];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', initial, typesConfigNoLabels);

            assert.strictEqual($container.find('.ordo-flow-variant-action-type option').first().text(), 'add_tag');
        });

        QUnit.test('clearing an action\'s params textarea resets its params to an empty object', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const initial = [{ key: 'a', weight: 100, actions: [{ type: 'add_tag', params: { tag: 'vip' } }] }];

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', initial, TYPES_CONFIG);
            $container.find('.ordo-flow-group-params').val('').trigger('input');

            assert.deepEqual(
                JSON.parse($container.find('input[data-field="variants"]').val())[0].actions[0].params,
                {}
            );
        });

        QUnit.test('clearing the weight input resets it to 0 instead of NaN', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', [{ key: 'a', weight: 75, actions: [] }], TYPES_CONFIG);
            $container.find('.ordo-flow-variant-weight').val('').trigger('input');

            assert.strictEqual(
                JSON.parse($container.find('input[data-field="variants"]').val())[0].weight,
                0
            );
        });

        QUnit.test('"+ Add action" defaults to a blank type when the config has no non-split action types at all', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            const typesConfigNoActions = { labels: { action: {} } };

            initCampaignFlowEditor.renderVariantEditor($container, 'variants', [{ key: 'a', weight: 100, actions: [] }], typesConfigNoActions);
            $container.find('.ordo-flow-variant-action-add').trigger('click');

            assert.deepEqual(
                JSON.parse($container.find('input[data-field="variants"]').val())[0].actions,
                [{ type: '', params: {} }]
            );
        });
    });
});

/**
 * testSendChannelForActionType()/buildTestSendPayload() back the inline "Send test" button on
 * send_email/send_sms/send_whatsapp action nodes - pure top-level helpers, same testing
 * convention as unionNodeOutputConnections()/paletteItemMatchesQuery() above.
 */
QUnit.module('Ordo_Automation/js/campaign-flow-editor inline test-send', function () {
    QUnit.test('testSendChannelForActionType() maps every testable action type to its channel', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.strictEqual(initCampaignFlowEditor.testSendChannelForActionType('send_email'), 'email');
        assert.strictEqual(initCampaignFlowEditor.testSendChannelForActionType('send_sms'), 'sms');
        assert.strictEqual(initCampaignFlowEditor.testSendChannelForActionType('send_whatsapp'), 'whatsapp');
    });

    QUnit.test('testSendChannelForActionType() returns null for a non-testable/unknown action type', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.strictEqual(initCampaignFlowEditor.testSendChannelForActionType('send_push'), null);
        assert.strictEqual(initCampaignFlowEditor.testSendChannelForActionType('add_tag'), null);
        assert.strictEqual(initCampaignFlowEditor.testSendChannelForActionType(''), null);
    });

    QUnit.test('buildTestSendPayload() builds an email/sms payload from the "message" field', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.deepEqual(
            initCampaignFlowEditor.buildTestSendPayload('email', 'jan@example.com', { message: 'Hello', template: '12' }),
            { channel: 'email', to: 'jan@example.com', message: 'Hello', template: '12' }
        );
        assert.deepEqual(
            initCampaignFlowEditor.buildTestSendPayload('sms', '+15551234567', { message: 'Hi' }),
            { channel: 'sms', to: '+15551234567', message: 'Hi' }
        );
    });

    QUnit.test('buildTestSendPayload() builds a whatsapp payload from template_id/params, not message', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.deepEqual(
            initCampaignFlowEditor.buildTestSendPayload(
                'whatsapp',
                '+15551234567',
                { template_id: '3', params: 'John,ORD-1', message: 'ignored' }
            ),
            { channel: 'whatsapp', to: '+15551234567', template_id: '3', params: 'John,ORD-1' }
        );
    });

    QUnit.test('buildTestSendPayload() defaults missing fields to an empty string', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.deepEqual(
            initCampaignFlowEditor.buildTestSendPayload('email', 'jan@example.com', {}),
            { channel: 'email', to: 'jan@example.com', message: '', template: '' }
        );
        assert.deepEqual(
            initCampaignFlowEditor.buildTestSendPayload('whatsapp', '+15551234567', {}),
            { channel: 'whatsapp', to: '+15551234567', template_id: '', params: '' }
        );
    });
});

/**
 * Regression test: applyPaletteGroupSearch()/applyPaletteItemSearch() sit OUTSIDE the
 * define(['jquery'], ...) module closure (like every other top-level helper in this file), so
 * neither has a jQuery binding of its own - applyPaletteGroupSearch's own `$(this)` call threw
 * "TypeError: $ is not a function" in a real browser every single time a merchant typed into the
 * palette search box, confirmed live. This test's jsdom harness sets a global `$` (see
 * dom-env.js), which is exactly why that bug was invisible to every earlier test here - $ needs
 * to be passed in explicitly now (this test calls the function the same way the real caller
 * does post-fix, not relying on any global).
 */
QUnit.module('Ordo_Automation/js/campaign-flow-editor palette search', function () {
    QUnit.test('applyPaletteGroupSearch() shows only matching items and keeps the group open', function (assert) {
        const initCampaignFlowEditor = loadModule(
            MODULE_PATH,
            '<div class="ordo-flow-palette-group">'
                + '<div class="ordo-flow-palette-item" data-flow-type="send_email">Send Email</div>'
                + '<div class="ordo-flow-palette-item" data-flow-type="add_tag">Add Tag</div>'
                + '</div>'
        );
        const $group = global.$('.ordo-flow-palette-group');

        initCampaignFlowEditor.applyPaletteGroupSearch(global.$, $group, 'email', true);

        assert.notStrictEqual($group.find('[data-flow-type="send_email"]').css('display'), 'none');
        assert.strictEqual($group.find('[data-flow-type="add_tag"]').css('display'), 'none');
        assert.notStrictEqual($group.css('display'), 'none', 'the group itself stays open when it has a match');
    });

    QUnit.test('applyPaletteGroupSearch() hides the whole group when nothing inside it matches', function (assert) {
        const initCampaignFlowEditor = loadModule(
            MODULE_PATH,
            '<div class="ordo-flow-palette-group">'
                + '<div class="ordo-flow-palette-item" data-flow-type="add_tag">Add Tag</div>'
                + '</div>'
        );
        const $group = global.$('.ordo-flow-palette-group');

        initCampaignFlowEditor.applyPaletteGroupSearch(global.$, $group, 'nothing-matches-this', true);

        assert.strictEqual($group.css('display'), 'none');
    });

    QUnit.test('applyPaletteGroupSearch() shows every item again once the query is cleared', function (assert) {
        const initCampaignFlowEditor = loadModule(
            MODULE_PATH,
            '<div class="ordo-flow-palette-group">'
                + '<div class="ordo-flow-palette-item" data-flow-type="add_tag">Add Tag</div>'
                + '</div>'
        );
        const $group = global.$('.ordo-flow-palette-group');

        initCampaignFlowEditor.applyPaletteGroupSearch(global.$, $group, '', false);

        assert.notStrictEqual($group.css('display'), 'none');
        assert.notStrictEqual($group.find('[data-flow-type="add_tag"]').css('display'), 'none');
    });
});

QUnit.module('Ordo_Automation/js/campaign-flow-editor undo snapshot helpers', function () {
    QUnit.test('postedGroupItemsToParams() is the inverse of groupItemsToPosted(), nested groups included', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const items = [
            { type: 'tag', params: { tag: 'vip' } },
            { type: 'group', params: { logic: 'any', conditions: [{ type: 'order_total_gte', params: { amount: '100' } }] } }
        ];

        assert.deepEqual(
            initCampaignFlowEditor.postedGroupItemsToParams(initCampaignFlowEditor.groupItemsToPosted(items)),
            items
        );
    });

    QUnit.test('postedGroupItemsToParams() treats a non-array as no items and broken nested JSON as an empty group', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.deepEqual(initCampaignFlowEditor.postedGroupItemsToParams(null), []);
        assert.deepEqual(
            initCampaignFlowEditor.postedGroupItemsToParams([{ type: 'group', group_logic: 'bogus', group_conditions_json: '{nope' }]),
            [{ type: 'group', params: { logic: 'all', conditions: [] } }]
        );
        assert.deepEqual(
            initCampaignFlowEditor.postedGroupItemsToParams([{ type: 'group', group_logic: 'any' }]),
            [{ type: 'group', params: { logic: 'any', conditions: [] } }],
            'a group with no conditions field at all'
        );
    });

    QUnit.test('nodeFieldValuesToParams() rebuilds a condition group from its hidden logic/conditions fields', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.deepEqual(
            initCampaignFlowEditor.nodeFieldValuesToParams(true, [], {
                group_logic: 'any',
                group_conditions_json: JSON.stringify([{ type: 'tag', params: { tag: 'vip' } }])
            }),
            { logic: 'any', conditions: [{ type: 'tag', params: { tag: 'vip' } }] }
        );
    });

    QUnit.test('nodeFieldValuesToParams() parses the JSON fallback textarea, and returns null when it is not a JSON object', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);

        assert.deepEqual(initCampaignFlowEditor.nodeFieldValuesToParams(false, [], { params_json: '{"a":1}' }), { a: 1 });
        assert.deepEqual(initCampaignFlowEditor.nodeFieldValuesToParams(false, [], { params_json: '' }), {});
        assert.strictEqual(initCampaignFlowEditor.nodeFieldValuesToParams(false, [], { params_json: '{broken' }), null);
        assert.strictEqual(initCampaignFlowEditor.nodeFieldValuesToParams(false, [], { params_json: '[1,2]' }), null);
    });

    QUnit.test('nodeFieldValuesToParams() keeps plain fields as strings and decodes tag/variant list fields', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const descriptors = [
            { name: 'template', label: 'Template' },
            { name: 'tags', label: 'Tags', type: 'tag_multiselect' },
            { name: 'variants', label: 'Variants', type: 'variant_list' },
            { name: 'missing', label: 'Missing' }
        ];

        assert.deepEqual(
            initCampaignFlowEditor.nodeFieldValuesToParams(false, descriptors, {
                template: 'welcome',
                tags: '["vip"]',
                variants: '{broken'
            }),
            { template: 'welcome', tags: ['vip'], variants: [], missing: '' }
        );
        assert.deepEqual(
            initCampaignFlowEditor.nodeFieldValuesToParams(false, descriptors, {}),
            { template: '', tags: [], variants: [], missing: '' },
            'no values at all'
        );
    });
});

QUnit.module('Ordo_Automation/js/campaign-flow-editor orderNodeIdsByWiring()', function () {
    function node(targets) {
        return { outputs: { output_1: { connections: targets.map(function (id) { return { node: id, output: 'input_1' }; }) } } };
    }

    QUnit.test('orders nodes by their wiring, not by the order they were added', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        // 1 = trigger, 2 = added first but wired last, 3 = added last but wired first.
        const data = { 1: node(['3']), 2: node([]), 3: node(['2']) };

        assert.deepEqual(initCampaignFlowEditor.orderNodeIdsByWiring(data, ['1', '2', '3']), ['1', '3', '2']);
    });

    QUnit.test('keeps canvas order between nodes the wiring does not order', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const data = { 1: node(['3', '2']), 2: node([]), 3: node([]) };

        assert.deepEqual(initCampaignFlowEditor.orderNodeIdsByWiring(data, ['1', '2', '3']), ['1', '2', '3']);
    });

    QUnit.test('a node reached by two paths comes after both of them', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        // 4 is wired from both 2 and 3, and 3 only becomes ready after 2.
        const data = { 1: node(['2']), 2: node(['3', '4']), 3: node(['4']), 4: node([]) };

        assert.deepEqual(initCampaignFlowEditor.orderNodeIdsByWiring(data, ['4', '3', '2', '1']), ['1', '2', '3', '4']);
    });

    QUnit.test('ignores a connection to a node that is not on the canvas', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const data = { 1: node(['999', '2']), 2: node([]) };

        assert.deepEqual(initCampaignFlowEditor.orderNodeIdsByWiring(data, ['1', '2']), ['1', '2']);
    });

    QUnit.test('nodes on a cycle keep their canvas order after the rest', function (assert) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH);
        const data = { 1: node([]), 2: node(['3']), 3: node(['2']) };

        assert.deepEqual(initCampaignFlowEditor.orderNodeIdsByWiring(data, ['2', '3', '1']), ['1', '2', '3']);
    });
});

/**
 * Drives initCampaignFlowEditor() itself end to end against the REAL vendored Drawflow library
 * (Test/js/support/amd-shim.js's own 'drawflow' case - not a stub), instead of only ever
 * exercising the pure helpers pulled out of it. window.ordoFlowTestHook.buildChain() is this
 * module's own MFTF test seam (see its docblock) - a real drag-and-drop is impossible to
 * simulate faithfully in jsdom (native HTML5 DataTransfer), so this uses the exact same
 * node-building primitives real drag-and-drop calls, just invoked directly.
 */
QUnit.module('Ordo_Automation/js/campaign-flow-editor initCampaignFlowEditor()', function () {
    const TYPES_CONFIG = {
        triggers: ['order_placed', 'tag_added'],
        conditions: ['tag', 'order_total_gte'],
        actions: ['add_tag', 'send_email', 'split'],
        labels: {
            trigger: { order_placed: 'Order Placed', tag_added: 'Tag Added' },
            condition: { tag: 'Has Tag', order_total_gte: 'Order Total At Least' },
            action: { add_tag: 'Add Tag', send_email: 'Send Email', split: 'Split Test' }
        },
        fields: {
            condition: {
                tag: [{ name: 'tag', label: 'Tag' }],
                order_total_gte: [{ name: 'amount', label: 'Amount' }]
            },
            action: {
                add_tag: [{ name: 'tag', label: 'Tag' }],
                send_email: [{ name: 'template', label: 'Template' }, { name: 'message', label: 'Message' }],
                split: [{ name: 'variants', label: 'Variants', type: 'variant_list' }]
            }
        }
    };

    function wrapperHtml() {
        return '<div class="ordo-flow-wrapper" data-flow-test-send-url="/ordo/templatetestsend/send">'
            + '<div class="ordo-flow-toolbar">'
            + '<button data-flow-action="undo"></button>'
            + '<button data-flow-action="redo"></button>'
            + '<button data-flow-action="fit"></button>'
            + '<button data-flow-action="fullscreen"></button>'
            + '<button data-flow-action="apply">Apply</button>'
            + '</div>'
            + '<div id="canvas"></div>'
            + '</div>';
    }

    function initEditor(typesConfig, flowData) {
        const initCampaignFlowEditor = loadModule(MODULE_PATH, wrapperHtml());
        const container = global.document.getElementById('canvas');

        initCampaignFlowEditor(container, flowData || null, 'ordo_campaign_form.campaign_form_data_source', typesConfig || TYPES_CONFIG);

        return container;
    }

    function stubImmediateTimeout() {
        const original = global.setTimeout;

        global.setTimeout = function (callback) {
            callback();
            return 0;
        };

        return function restore() {
            global.setTimeout = original;
        };
    }

    QUnit.test('smoke test: constructs a real Drawflow instance and builds a chain via the test hook', function (assert) {
        initEditor();

        const nodeIds = global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'order_placed' },
            { kind: 'condition', type: 'tag', fields: { tag: 'vip' } },
            { kind: 'action', type: 'add_tag', fields: { tag: 'thanked' } }
        ]);

        assert.strictEqual(nodeIds.length, 3);
        assert.strictEqual(global.$('.drawflow-node').length, 3);
    });

    QUnit.test('the connection arrowhead marker is sized and colored to actually be visible', function (assert) {
        initEditor();

        // Regression coverage for a directly reported readability bug: the original 10x10 grey
        // (#8493a0) marker was nearly invisible against the 3px-wide magenta connection line
        // (.ordo-flow-canvas .connection .main-path in flow.css) - present, but not something a
        // merchant (or a screenshot) would actually notice.
        const marker = global.document.getElementById('ordo-flow-arrowhead');
        const path = marker.querySelector('path');

        assert.ok(marker, 'the marker is injected into the document');
        assert.strictEqual(marker.getAttribute('markerWidth'), '16');
        assert.strictEqual(marker.getAttribute('markerHeight'), '16');
        assert.strictEqual(path.getAttribute('fill'), '#a5a9b8', 'matches .main-path\'s own stroke color');
    });

    QUnit.test('buildChain() fans multiple consecutive triggers into the same next node', function (assert) {
        initEditor();

        const nodeIds = global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'order_placed' },
            { kind: 'trigger', type: 'tag_added' },
            { kind: 'action', type: 'add_tag', fields: { tag: 'thanked' } }
        ]);

        const exported = JSON.parse(JSON.stringify(global.$('#canvas').data('drawflow') || {}));
        // Both triggers' output_1 must connect to the action node - read back via the DOM's own
        // rendered connections instead (data-drawflow isn't how this library stores its model).
        assert.strictEqual(global.$('.drawflow .connection').length, 2);
        assert.strictEqual(nodeIds.length, 3);
    });

    QUnit.test('buildChain() with no nodeSpecs at all adds nothing instead of throwing', function (assert) {
        initEditor();

        const nodeIds = global.window.ordoFlowTestHook.buildChain();

        assert.deepEqual(nodeIds, []);
        assert.strictEqual(global.$('.drawflow-node').length, 0);
    });

    QUnit.test('a kind with no entry at all in typesConfig.labels renders its type options with raw type names', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        delete typesConfig.labels.condition;
        initEditor(typesConfig);

        global.window.ordoFlowTestHook.buildChain([{ kind: 'condition', type: 'tag' }]);

        assert.strictEqual(global.$('.ordo-flow-type-select option[value="tag"]').text(), 'tag');
    });

    // ------------------------------------------------------------------
    // renderFields(): per-type field rendering branches
    // ------------------------------------------------------------------

    QUnit.test('a mapped type renders one labeled input per field descriptor, pre-filled from its fields', function (assert) {
        initEditor();

        global.window.ordoFlowTestHook.buildChain([
            { kind: 'action', type: 'send_email', fields: { template: 'welcome', message: 'Hi there' } }
        ]);

        const $fields = global.$('.ordo-flow-fields');

        assert.strictEqual($fields.find('input[data-field="template"]').val(), 'welcome');
        assert.strictEqual($fields.find('input[data-field="message"]').val(), 'Hi there');
    });

    QUnit.test('a field descriptor with an "options" map renders a <select> instead of a text input', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.actions.push('add_dynamic_content');
        typesConfig.labels.action.add_dynamic_content = 'Add Dynamic Content';
        typesConfig.fields.action.add_dynamic_content = [
            { name: 'content_block_id', label: 'Content Block', options: { 1: 'Block A', 2: 'Block B' } }
        ];
        initEditor(typesConfig);

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_dynamic_content' }]);

        const $select = global.$('.ordo-flow-fields select[data-field="content_block_id"]');

        assert.strictEqual($select.length, 1);
        // 3, not 2: buildSelectOptionsHtml() always prepends a "-- Please Select --" placeholder
        // (own option, not selected unless the field's own value is blank) ahead of the field's
        // real options, so a 0-option-selected <select> never renders as an unlabeled empty box.
        assert.strictEqual($select.find('option').length, 3);
        assert.strictEqual($select.find('option').eq(0).text(), '-- Please Select --');
        assert.strictEqual($select.find('option').eq(1).text(), 'Block A');
    });

    QUnit.test('a field descriptor with a "notice" renders a hint under the input', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.fields.action.send_email = [
            { name: 'message', label: 'Message', notice: 'Keep it short.' }
        ];
        initEditor(typesConfig);

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email' }]);

        assert.strictEqual(global.$('.ordo-flow-field-notice').text(), 'Keep it short.');
    });

    QUnit.test('a variant_list field renders the variant editor widget with an optional notice', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.fields.action.split = [
            { name: 'variants', label: 'Variants', type: 'variant_list', notice: 'A/B test' }
        ];
        initEditor(typesConfig);

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'split' }]);

        assert.strictEqual(global.$('.ordo-flow-variant-editor').length, 1);
        assert.strictEqual(global.$('[data-variant-editor="variants"] ~ .ordo-flow-field-notice, .ordo-flow-field-notice').text(), 'A/B test');

        // The widget is real (renderVariantEditor(), not a placeholder) - "+ Add variant" works.
        global.$('.ordo-flow-variant-add').trigger('click');
        assert.strictEqual(global.$('.ordo-flow-variant-block').length, 1);
    });

    QUnit.test('a tag_multiselect field renders the tag chip editor widget, wired to search via fetch', async function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.fields.action.add_tag = [
            { name: 'tag', label: 'Tag', type: 'tag_multiselect', notice: 'Pick one or more tags' }
        ];
        initEditor(typesConfig);

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);

        assert.strictEqual(global.$('[data-tag-editor="tag"]').length, 1, 'placeholder rendered in the fields HTML');
        assert.strictEqual(global.$('.ordo-flow-field-notice').text(), 'Pick one or more tags');
        assert.strictEqual(global.$('.ordo-tag-chip-editor').length, 1, 'tagChipEditor.mount() ran on the placeholder');
        assert.strictEqual(global.$('.ordo-tag-chip-input').length, 1);

        // Add one tag via the real widget, same as a user would - also proves the hidden
        // data-field input mount() was wired to is the real one buildChain()/Apply would read.
        global.$('.ordo-tag-chip-input').val('vip').trigger(global.$.Event('keydown', { key: 'Enter' }));
        assert.strictEqual(global.$('input[data-field="tag"]').val(), JSON.stringify(['vip']));

        // Exercises searchTags() end to end too (hoisted module-level helper, not wired to
        // anything except this mount() call's own searchFn argument).
        const calls = stubFetch({ ok: true, json: () => Promise.resolve({ items: [{ tag: 'loyal' }] }) });

        global.$('.ordo-tag-chip-input').val('lo').trigger('input');
        await new Promise(function (resolve) { setTimeout(resolve, 250); });
        await flushPromises();

        assert.strictEqual(calls.length, 1);
        assert.ok(String(calls[0][0]).includes('tag/search?term=lo'), 'searchTags() built the right URL: ' + calls[0][0]);
        assert.strictEqual(global.$('.ordo-tag-chip-suggest-row').text(), 'loyal', 'searchTags() parsed the response into a suggestion');
    });

    QUnit.test('searchTags() resolves to an empty array instead of rejecting when the request fails', async function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.fields.action.add_tag = [{ name: 'tag', label: 'Tag', type: 'tag_multiselect' }];
        initEditor(typesConfig);

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);

        global.fetch = function () {
            return Promise.reject(new Error('network down'));
        };

        global.$('.ordo-tag-chip-input').val('lo').trigger('input');
        await new Promise(function (resolve) { setTimeout(resolve, 250); });
        await flushPromises();

        assert.strictEqual(global.$('.ordo-tag-chip-suggest').length, 0, 'no dropdown, and nothing thrown');
    });

    QUnit.test('an unmapped condition/action type falls back to a raw JSON params textarea', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.actions.push('custom_unmapped_action');
        initEditor(typesConfig);

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'custom_unmapped_action' }]);

        assert.strictEqual(global.$('.ordo-flow-params-textarea').length, 1);
    });

    QUnit.test('an unmapped trigger type gets no fallback textarea at all', function (assert) {
        initEditor(); // tag_added has no entry in TYPES_CONFIG.fields

        global.window.ordoFlowTestHook.buildChain([{ kind: 'trigger', type: 'tag_added' }]);

        assert.strictEqual(global.$('.ordo-flow-params-textarea').length, 0);
    });

    QUnit.test('changing a node\'s type re-renders its fields and toggles the "Send test" button', function (assert) {
        initEditor();

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag', fields: { tag: 'vip' } }]);

        // jQuery's :visible relies on real layout (offsetWidth/Height), which jsdom never
        // provides - .toggle()'s own inline display style is what actually reflects the toggle.
        assert.strictEqual(global.$('.ordo-flow-test-send').css('display'), 'none', 'add_tag is not testable');

        global.$('.ordo-flow-type-select').val('send_email').trigger('change');

        assert.strictEqual(global.$('.ordo-flow-fields input[data-field="template"]').length, 1, 'fields re-rendered for the new type');
        assert.notStrictEqual(global.$('.ordo-flow-test-send').css('display'), 'none', 'send_email is testable');
    });

    // ------------------------------------------------------------------
    // Loading an existing (already-saved) flow: editor.import() + bindNode() for pre-rendered nodes
    // ------------------------------------------------------------------

    function existingConditionFlowData(dataParamsAttr) {
        return {
            drawflow: {
                Home: {
                    data: {
                        1: {
                            id: 1,
                            name: 'ordo-flow-condition',
                            data: {},
                            class: 'ordo-flow-condition',
                            html: '<div class="ordo-flow-node" data-kind="condition" data-params=\'' + dataParamsAttr + '\'>'
                                + '<div class="ordo-flow-node-head"><span>Condition</span>'
                                + '<button type="button" class="ordo-flow-duplicate">&#10697;</button>'
                                + '<button type="button" class="ordo-flow-delete">&times;</button></div>'
                                + '<select class="ordo-flow-type-select">'
                                + '<option value="tag" selected="selected">Has Tag</option>'
                                + '<option value="order_total_gte">Order Total At Least</option>'
                                + '</select>'
                                + '<div class="ordo-flow-fields"></div>'
                                + '</div>',
                            typenode: false,
                            inputs: { input_1: { connections: [] } },
                            outputs: { output_1: { connections: [] } },
                            pos_x: 60,
                            pos_y: 260
                        }
                    }
                }
            }
        };
    }

    /**
     * Generic single-node fixture for scenarios existingConditionFlowData()'s fixed condition/
     * tag/order_total_gte shape can't cover: a custom kind/type select and a data-params attribute
     * that's either entirely absent (`dataParamsAttr === null`) or an arbitrary raw string (not
     * always well-formed JSON) - both are shapes only a saved (or hand-edited) flow can produce,
     * never buildChain()'s own fresh-node path (buildNodeHtml() always writes data-params="{}").
     *
     * @param {String} kind
     * @param {String} selectOptionsHtml
     * @param {String|null} dataParamsAttr
     */
    function existingNodeFlowData(kind, selectOptionsHtml, dataParamsAttr) {
        var dataParamsHtml = dataParamsAttr === null ? '' : ' data-params=\'' + dataParamsAttr + '\'';

        return {
            drawflow: {
                Home: {
                    data: {
                        1: {
                            id: 1,
                            name: 'ordo-flow-' + kind,
                            data: {},
                            class: 'ordo-flow-' + kind,
                            html: '<div class="ordo-flow-node" data-kind="' + kind + '"' + dataParamsHtml + '>'
                                + '<div class="ordo-flow-node-head"><span>Node</span>'
                                + '<button type="button" class="ordo-flow-duplicate">&#10697;</button>'
                                + '<button type="button" class="ordo-flow-delete">&times;</button></div>'
                                + '<select class="ordo-flow-type-select">' + selectOptionsHtml + '</select>'
                                + '<div class="ordo-flow-fields"></div>'
                                + '</div>',
                            typenode: false,
                            inputs: { input_1: { connections: [] } },
                            outputs: { output_1: { connections: [] } },
                            pos_x: 60,
                            pos_y: 260
                        }
                    }
                }
            }
        };
    }

    QUnit.test('a select-type field marks the matching option as selected when a value is pre-filled from a saved flow', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.actions.push('add_dynamic_content');
        typesConfig.labels.action.add_dynamic_content = 'Add Dynamic Content';
        typesConfig.fields.action.add_dynamic_content = [
            { name: 'content_block_id', label: 'Content Block', options: { 1: 'Block A', 2: 'Block B' } }
        ];

        initEditor(typesConfig, existingNodeFlowData(
            'action',
            '<option value="add_dynamic_content" selected="selected">Add Dynamic Content</option>',
            '{&quot;content_block_id&quot;:&quot;2&quot;}'
        ));

        assert.strictEqual(global.$('.ordo-flow-fields select[data-field="content_block_id"]').val(), '2');
    });

    QUnit.test('a node with no saved data-params attribute at all starts with blank fields instead of throwing', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        initEditor(typesConfig, existingNodeFlowData(
            'condition',
            '<option value="tag" selected="selected">Has Tag</option>',
            null
        ));

        assert.strictEqual(global.$('.drawflow-node').length, 1);
        assert.strictEqual(global.$('.ordo-flow-fields input[data-field="tag"]').val(), '');
    });

    QUnit.test('an unmapped type\'s fallback textarea treats a "null" saved params value as empty rather than throwing', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.actions.push('custom_unmapped_action');

        initEditor(typesConfig, existingNodeFlowData(
            'action',
            '<option value="custom_unmapped_action" selected="selected">Custom</option>',
            'null'
        ));

        assert.strictEqual(global.$('.ordo-flow-params-textarea').val(), '');
    });

    QUnit.test('an unmapped type\'s fallback textarea pre-fills real saved params as JSON', function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.actions.push('custom_unmapped_action');

        initEditor(typesConfig, existingNodeFlowData(
            'action',
            '<option value="custom_unmapped_action" selected="selected">Custom</option>',
            '{&quot;foo&quot;:&quot;bar&quot;}'
        ));

        assert.strictEqual(global.$('.ordo-flow-params-textarea').val(), JSON.stringify({ foo: 'bar' }));
    });

    QUnit.test('loading an existing flow imports it and binds fields from each node\'s saved data-params', function (assert) {
        initEditor(TYPES_CONFIG, existingConditionFlowData('{&quot;tag&quot;:&quot;vip&quot;}'));

        assert.strictEqual(global.$('.drawflow-node').length, 1);
        assert.strictEqual(global.$('.ordo-flow-fields input[data-field="tag"]').val(), 'vip');
    });

    QUnit.test('a node with corrupted saved data-params starts with blank fields instead of throwing', function (assert) {
        initEditor(TYPES_CONFIG, existingConditionFlowData('not valid json'));

        assert.strictEqual(global.$('.drawflow-node').length, 1);
        assert.strictEqual(global.$('.ordo-flow-fields input[data-field="tag"]').val(), '');
    });

    // ------------------------------------------------------------------
    // duplicateNode() / delete
    // ------------------------------------------------------------------

    QUnit.test('"Duplicate" copies a node\'s kind/type/current field values into a new, offset node', function (assert) {
        initEditor();

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag', fields: { tag: 'vip' } }]);
        global.$('.ordo-flow-fields input[data-field="tag"]').val('edited-live');

        global.$('.ordo-flow-duplicate').trigger('click');

        assert.strictEqual(global.$('.drawflow-node').length, 2);
        assert.strictEqual(global.$('.ordo-flow-fields input[data-field="tag"]').eq(1).val(), 'edited-live');
    });

    QUnit.test('"Duplicate" keeps the variants of a split, and the copy can be changed on its own', function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'split' }]);
        global.$('.ordo-flow-variant-add').trigger('click');
        global.$('.ordo-flow-variant-key').val('a').trigger('input');

        global.$('.ordo-flow-duplicate').trigger('click');

        assert.strictEqual(global.$('.ordo-flow-variant-key').length, 2);
        assert.strictEqual(global.$('.ordo-flow-variant-key').eq(1).val(), 'a');

        global.$('.ordo-flow-variant-key').eq(1).val('b').trigger('input');
        assert.strictEqual(global.$('.ordo-flow-variant-key').eq(0).val(), 'a');
    });

    QUnit.test('"Duplicate" of a saved action keeps its delay but not its id', function (assert) {
        initEditor(null, {
            drawflow: { Home: { data: { 1: {
                id: 1, name: 'ordo-flow-action', data: {}, class: 'ordo-flow-action', typenode: false,
                inputs: { input_1: { connections: [] } }, outputs: { output_1: { connections: [] } }, pos_x: 0, pos_y: 0,
                html: '<div class="ordo-flow-node" data-kind="action" data-params="{&quot;tag&quot;:&quot;vip&quot;}">'
                    + '<button type="button" class="ordo-flow-duplicate"></button>'
                    + '<select class="ordo-flow-type-select"><option value="add_tag" selected>Add tag</option></select>'
                    + '<input data-field="delay_minutes" value="30"><input type="hidden" data-field="action_id" value="7">'
                    + '<div class="ordo-flow-fields"></div></div>'
            } } } }
        });

        global.$('.ordo-flow-duplicate').trigger('click');

        assert.strictEqual(global.$('.drawflow-node').length, 2);
        assert.strictEqual(global.$('[data-field="tag"]').eq(1).val(), 'vip');
        assert.strictEqual(global.$('[data-field="delay_minutes"]').eq(1).val(), '30');
        assert.strictEqual(global.$('[data-field="action_id"]').length, 1, 'a save must not update one action twice');
    });

    QUnit.test('"Duplicate" is a no-op when the node has no recognizable kind/type', function (assert) {
        initEditor();

        // A node with no [data-kind] inner element at all (malformed/foreign markup) - kind/type
        // both resolve to undefined, hitting duplicateNode()'s own early-return guard.
        global.$('#canvas').append(
            '<div id="node-999" class="drawflow-node"><button type="button" class="ordo-flow-duplicate"></button></div>'
        );

        global.$('#node-999 .ordo-flow-duplicate').trigger('click');

        assert.strictEqual(global.$('.drawflow-node').length, 1);
    });

    QUnit.test('"Remove" deletes the node from the canvas', function (assert) {
        initEditor();

        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
        assert.strictEqual(global.$('.drawflow-node').length, 1);

        global.$('.ordo-flow-delete').trigger('click');

        assert.strictEqual(global.$('.drawflow-node').length, 0);
    });

    QUnit.test('a node\'s icon-only Duplicate/Remove buttons have an aria-label, not just a title', function (assert) {
        initEditor();

        // Regression: title alone loses to a button's own visible glyph content when a screen
        // reader computes its accessible name, so "&#10697;"/"&times;" (not "Duplicate"/"Remove")
        // is what used to get announced. aria-label always wins that computation.
        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);

        assert.strictEqual(global.$('.ordo-flow-duplicate').attr('aria-label'), 'Duplicate');
        assert.strictEqual(global.$('.ordo-flow-delete').attr('aria-label'), 'Remove');
    });

    // ------------------------------------------------------------------
    // Inline "Send test"
    // ------------------------------------------------------------------

    function stubFetch(responseInit) {
        const calls = [];

        global.fetch = function () {
            calls.push(Array.from(arguments));
            return Promise.resolve(responseInit);
        };

        return calls;
    }

    // A REAL setTimeout(0), not stubImmediateTimeout()'s synchronous one - sendInlineTest()'s own
    // fetch().then().then().catch().finally() chain needs actual microtask draining to complete,
    // which only a genuine macrotask boundary guarantees (same technique as
    // Test/js/free-gift-offer-form.test.js's own flushPromises()).
    function flushPromises() {
        return new Promise(function (resolve) {
            setTimeout(resolve, 0);
        });
    }

    QUnit.test('"Send test" does nothing when the action type isn\'t testable', function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
        const calls = stubFetch({ ok: true, json: () => Promise.resolve({ success: true }) });
        global.window.prompt = function () { return 'jan@example.com'; };

        global.$('.ordo-flow-test-send').trigger('click');

        assert.strictEqual(calls.length, 0);
    });

    QUnit.test('"Send test" does nothing when the prompt is cancelled', function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email', fields: { message: 'Hi' } }]);
        const calls = stubFetch({ ok: true, json: () => Promise.resolve({ success: true }) });
        global.window.prompt = function () { return null; };

        global.$('.ordo-flow-test-send').trigger('click');

        assert.strictEqual(calls.length, 0);
    });

    QUnit.test('"Send test" posts the built payload and renders a success message', async function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email', fields: { message: 'Hi' } }]);
        const calls = stubFetch({ ok: true, json: () => Promise.resolve({ success: true, message: 'Sent!' }) });
        global.window.prompt = function () { return 'jan@example.com'; };
        global.window.FORM_KEY = 'test-form-key';

        global.$('.ordo-flow-test-send').trigger('click');
        await flushPromises();

        assert.strictEqual(calls.length, 1);
        assert.strictEqual(calls[0][1].method, 'POST');
        const body = new URLSearchParams(calls[0][1].body);
        assert.strictEqual(body.get('channel'), 'email');
        assert.strictEqual(body.get('to'), 'jan@example.com');
        assert.strictEqual(body.get('form_key'), 'test-form-key', 'Magento refuses the request without it');
        assert.strictEqual(global.$('.ordo-flow-test-send-result').text(), 'Sent!');
        assert.true(global.$('.ordo-flow-test-send-result').hasClass('ordo-flow-test-send-result-success'));
        assert.strictEqual(global.$('.ordo-flow-test-send').prop('disabled'), false);
    });

    QUnit.test('"Send test" renders the server-provided error message on a failed send', async function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email', fields: { message: 'Hi' } }]);
        stubFetch({ ok: true, json: () => Promise.resolve({ success: false, message: 'Bad template' }) });
        global.window.prompt = function () { return 'jan@example.com'; };

        global.$('.ordo-flow-test-send').trigger('click');
        await flushPromises();

        assert.strictEqual(global.$('.ordo-flow-test-send-result').text(), 'Bad template');
        assert.true(global.$('.ordo-flow-test-send-result').hasClass('ordo-flow-test-send-result-error'));
    });

    QUnit.test('"Send test" shows a generic error message on a non-ok response with no body', async function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email', fields: { message: 'Hi' } }]);
        stubFetch({ ok: false });
        global.window.prompt = function () { return 'jan@example.com'; };

        global.$('.ordo-flow-test-send').trigger('click');
        await flushPromises();

        assert.strictEqual(global.$('.ordo-flow-test-send-result').text(), 'The test send failed.');
    });

    QUnit.test('"Send test" shows a generic error message on a network failure instead of throwing', async function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email', fields: { message: 'Hi' } }]);
        global.fetch = function () { return Promise.reject(new Error('network down')); };
        global.window.prompt = function () { return 'jan@example.com'; };

        global.$('.ordo-flow-test-send').trigger('click');
        await flushPromises();

        assert.strictEqual(global.$('.ordo-flow-test-send-result').text(), 'The test send failed.');
        assert.true(global.$('.ordo-flow-test-send-result').hasClass('ordo-flow-test-send-result-error'));
    });

    QUnit.test('"Send test" builds a whatsapp payload from template_id/params, not message', async function (assert) {
        const typesConfig = JSON.parse(JSON.stringify(TYPES_CONFIG));

        typesConfig.actions.push('send_whatsapp');
        typesConfig.labels.action.send_whatsapp = 'Send WhatsApp';
        typesConfig.fields.action.send_whatsapp = [
            { name: 'template_id', label: 'Template' }, { name: 'params', label: 'Params' }
        ];
        initEditor(typesConfig);
        global.window.ordoFlowTestHook.buildChain([
            { kind: 'action', type: 'send_whatsapp', fields: { template_id: '3', params: 'John' } }
        ]);
        const calls = stubFetch({ ok: true, json: () => Promise.resolve({ success: true, message: 'Sent!' }) });
        global.window.prompt = function () { return '+15551234567'; };

        global.$('.ordo-flow-test-send').trigger('click');
        await flushPromises();

        const body = new URLSearchParams(calls[0][1].body);
        assert.strictEqual(body.get('channel'), 'whatsapp');
        assert.strictEqual(body.get('template_id'), '3');
        assert.strictEqual(body.get('params'), 'John');
    });

    // ------------------------------------------------------------------
    // Palette search input (delegated to document)
    // ------------------------------------------------------------------

    QUnit.test('typing in the palette search box filters items and groups exactly like applyPaletteGroupSearch()', function (assert) {
        initEditor();
        global.$('#canvas').closest('.ordo-flow-wrapper').append(
            '<div class="ordo-flow-palette">'
                + '<input type="text" class="ordo-flow-palette-search">'
                + '<div class="ordo-flow-palette-group">'
                + '<div class="ordo-flow-palette-item" data-flow-type="add_tag">Add Tag</div>'
                + '<div class="ordo-flow-palette-item" data-flow-type="send_email">Send Email</div>'
                + '</div>'
                + '</div>'
        );

        global.$('.ordo-flow-palette-search').val('email').trigger('input');

        assert.strictEqual(global.$('[data-flow-type="add_tag"]').css('display'), 'none');
        assert.notStrictEqual(global.$('[data-flow-type="send_email"]').css('display'), 'none');
    });

    // ------------------------------------------------------------------
    // Palette drag-and-drop
    // ------------------------------------------------------------------

    function fakeDataTransfer(initialPayload) {
        var stored = initialPayload || null;

        return {
            setData: function (format, value) { stored = value; },
            getData: function () { return stored; },
            effectAllowed: null,
            dropEffect: null
        };
    }

    QUnit.test('dragstart on a palette chip sets the kind/type as the drag payload', function (assert) {
        initEditor();
        global.$(global.document.body).append(
            '<div class="ordo-flow-palette-item" data-flow-kind="action" data-flow-type="add_tag">Add Tag</div>'
        );
        const dataTransfer = fakeDataTransfer();

        global.$('.ordo-flow-palette-item').trigger(
            global.$.Event('dragstart', { originalEvent: { dataTransfer: dataTransfer } })
        );

        assert.deepEqual(JSON.parse(dataTransfer.getData()), { kind: 'action', type: 'add_tag' });
        assert.strictEqual(dataTransfer.effectAllowed, 'copy');
    });

    QUnit.test('dragover over the canvas allows the drop', function (assert) {
        initEditor();
        const dataTransfer = fakeDataTransfer();
        let prevented = false;

        global.$('#canvas').trigger(global.$.Event('dragover', {
            originalEvent: { dataTransfer: dataTransfer, preventDefault: function () { prevented = true; } },
            preventDefault: function () { prevented = true; }
        }));

        assert.strictEqual(dataTransfer.dropEffect, 'copy');
        assert.true(prevented);
    });

    QUnit.test('dropping a palette payload on the canvas adds a node of that kind/type', function (assert) {
        initEditor();
        const dataTransfer = fakeDataTransfer(JSON.stringify({ kind: 'action', type: 'add_tag' }));

        global.$('#canvas').trigger(global.$.Event('drop', {
            originalEvent: { dataTransfer: dataTransfer, clientX: 100, clientY: 100 },
            preventDefault: function () {}
        }));

        assert.strictEqual(global.$('.drawflow-node').length, 1);
        assert.strictEqual(global.$('.ordo-flow-type-select').val(), 'add_tag');
    });

    QUnit.test('dropping malformed JSON is silently ignored instead of throwing', function (assert) {
        initEditor();
        const dataTransfer = fakeDataTransfer('not valid json');

        global.$('#canvas').trigger(global.$.Event('drop', {
            originalEvent: { dataTransfer: dataTransfer, clientX: 0, clientY: 0 },
            preventDefault: function () {}
        }));

        assert.strictEqual(global.$('.drawflow-node').length, 0);
    });

    QUnit.test('dropping a payload with no kind is silently ignored', function (assert) {
        initEditor();
        const dataTransfer = fakeDataTransfer(JSON.stringify({ foo: 'bar' }));

        global.$('#canvas').trigger(global.$.Event('drop', {
            originalEvent: { dataTransfer: dataTransfer, clientX: 0, clientY: 0 },
            preventDefault: function () {}
        }));

        assert.strictEqual(global.$('.drawflow-node').length, 0);
    });

    // ------------------------------------------------------------------
    // Flow templates
    // ------------------------------------------------------------------

    QUnit.test('clicking a flow template chip builds and wires its whole node chain', function (assert) {
        initEditor();
        global.$(global.document.body).append(
            '<details class="ordo-flow-templates" open><button data-flow-template="abandoned_cart"></button></details>'
        );

        global.$('[data-flow-template="abandoned_cart"]').trigger('click');

        assert.strictEqual(global.$('.drawflow-node').length, 2);
        assert.strictEqual(global.$('.drawflow .connection').length, 1);
        assert.strictEqual(global.$('.ordo-flow-templates').attr('open'), undefined, 'the details element closes itself');
    });

    QUnit.test('getNextTemplateStartX() treats an unparseable left position as 0 instead of NaN', function (assert) {
        initEditor();

        const nodeIds = global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);

        // Real Drawflow always assigns a numeric pos_x, so this can only happen via direct DOM
        // tampering - simulates whatever edge case the `|| 0` fallback was written to defend
        // against (a stylesheet override, a browser quirk, etc.) rather than a realistic click
        // path, same spirit as this file's other hand-crafted-DOM tests.
        global.$('#node-' + nodeIds[0]).css('left', '');

        const secondIds = global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email' }]);

        // jsdom always reports offsetWidth as 0 (no real layout), so getNextTemplateStartX()'s own
        // `this.offsetWidth || 220` fallback is what supplies the node's assumed width here -
        // maxRight becomes 0 (the corrupted left) + 220, so the next node starts at 220 + 60 = 280,
        // not 340 (which is what a real left of 60 would have produced).
        assert.strictEqual(global.$('#node-' + secondIds[0]).css('left'), '280px');
    });

    QUnit.test('an unknown template key is a no-op', function (assert) {
        initEditor();
        global.$(global.document.body).append('<button data-flow-template="does-not-exist"></button>');

        global.$('[data-flow-template="does-not-exist"]').trigger('click');

        assert.strictEqual(global.$('.drawflow-node').length, 0);
    });

    QUnit.test('loading a template re-fits the canvas so the new nodes land in view', function (assert) {
        const container = initEditor();

        // Regression coverage for a directly reported bug: getNextTemplateStartX() only ever
        // grows rightward, so loading a template could place its nodes past whatever was
        // visible with no way back to them. Asserting the canvas's own transform actually
        // changed from Drawflow's untouched default is as far as jsdom (no real layout, every
        // node measures 0x0) can verify this without a real browser - the real-browser behavior
        // (scale/position actually fit the content) is exercised by fitCanvasToView() itself
        // being pure arithmetic over style.left/top, already covered indirectly by every other
        // test in this file that reads style.left back.
        const beforeTransform = global.$(container).find('.drawflow').css('transform');

        global.$(global.document.body).append(
            '<details class="ordo-flow-templates" open><button data-flow-template="abandoned_cart"></button></details>'
        );
        global.$('[data-flow-template="abandoned_cart"]').trigger('click');

        assert.notStrictEqual(
            global.$(container).find('.drawflow').css('transform'),
            beforeTransform,
            'fitCanvasToView() ran (and did not throw) after applyTemplate()'
        );
    });

    // ------------------------------------------------------------------
    // "Fit to View" / "Full Screen" toolbar buttons
    // ------------------------------------------------------------------

    QUnit.test('"Fit to View" is a no-op on an empty canvas instead of throwing', function (assert) {
        initEditor();

        assert.strictEqual(global.$('.drawflow-node').length, 0);

        global.$('[data-flow-action="fit"]').trigger('click');

        assert.strictEqual(global.$('.drawflow-node').length, 0, 'still no nodes - nothing to fit, nothing changed');
    });

    QUnit.test('"Fit to View" rescales the canvas around every node currently on it', function (assert) {
        const container = initEditor();

        global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'order_placed' },
            { kind: 'action', type: 'add_tag', fields: { tag: 'thanked' } }
        ]);

        global.$('[data-flow-action="fit"]').trigger('click');

        assert.ok(
            global.$(container).find('.drawflow').css('transform'),
            'a transform was applied to the canvas'
        );
    });

    QUnit.test('"Full Screen" requests fullscreen on the wrapper when not currently in it', function (assert) {
        const container = initEditor();
        const wrapperEl = global.$(container).closest('.ordo-flow-wrapper').get(0);
        let requestCalls = 0;

        wrapperEl.requestFullscreen = function () {
            requestCalls++;
            return Promise.resolve();
        };

        global.$('[data-flow-action="fullscreen"]').trigger('click');

        assert.strictEqual(requestCalls, 1);
    });

    QUnit.test('"Full Screen" exits fullscreen instead of requesting it again when already in it', function (assert) {
        const container = initEditor();
        const wrapperEl = global.$(container).closest('.ordo-flow-wrapper').get(0);
        let exitCalls = 0;
        let requestCalls = 0;

        global.document.fullscreenElement = wrapperEl;
        global.document.exitFullscreen = function () {
            exitCalls++;
            return Promise.resolve();
        };
        wrapperEl.requestFullscreen = function () {
            requestCalls++;
            return Promise.resolve();
        };

        try {
            global.$('[data-flow-action="fullscreen"]').trigger('click');

            assert.strictEqual(exitCalls, 1);
            assert.strictEqual(requestCalls, 0, 'does not also request fullscreen while already in it');
        } finally {
            delete global.document.fullscreenElement;
            delete global.document.exitFullscreen;
        }
    });

    QUnit.test('a fullscreenchange event toggles the button glyph/labels and re-fits the canvas', function (assert) {
        const container = initEditor();
        const wrapperEl = global.$(container).closest('.ordo-flow-wrapper').get(0);
        const $button = global.$('[data-flow-action="fullscreen"]');

        try {
            global.document.fullscreenElement = wrapperEl;
            global.$(global.document).trigger('fullscreenchange');

            assert.strictEqual($button.text(), '⤡');
            assert.strictEqual($button.attr('aria-label'), 'Exit Full Screen');

            global.document.fullscreenElement = null;
            global.$(global.document).trigger('fullscreenchange');

            assert.strictEqual($button.text(), '⛶');
            assert.strictEqual($button.attr('aria-label'), 'Full Screen');
        } finally {
            delete global.document.fullscreenElement;
        }
    });

    QUnit.test('"Full Screen" does not throw when the Fullscreen API is unavailable (this test environment)', function (assert) {
        initEditor();

        assert.strictEqual(typeof global.document.exitFullscreen, 'undefined');

        global.$('[data-flow-action="fullscreen"]').trigger('click');

        assert.ok(true, 'clicking the button did not throw even without a real Fullscreen API');
    });

    // ------------------------------------------------------------------
    // validateFlow() + the Apply button
    // ------------------------------------------------------------------

    QUnit.test('Apply reports an error and highlights nothing when the canvas is completely empty', function (assert) {
        initEditor();

        global.$('[data-flow-action="apply"]').trigger('click');

        const $error = global.$('.ordo-flow-error');
        assert.notStrictEqual($error.css('display'), 'none');
        assert.true($error.text().includes('at least one Trigger'));
        assert.true($error.text().includes('at least one Action'));
    });

    QUnit.test('Apply reports an error when the flow has a trigger but no action', function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([{ kind: 'trigger', type: 'order_placed' }]);

        global.$('[data-flow-action="apply"]').trigger('click');

        assert.true(global.$('.ordo-flow-error').text().includes('at least one Action'));
    });

    [
        ['28.11.2026 09:00', false],
        ['tomorrow', false],
        ['2026-02-30 09:00:00', false],
        ['2026-11-28 25:00:00', false],
        ['2026-11-28 09:00:00', true],
        ['2026-11-28T09:00', true],
        ['2026-11-28', true],
        ['', true]
    ].forEach(function ([typed, accepted]) {
        QUnit.test('Apply ' + (accepted ? 'accepts' : 'refuses') + ' the start date "' + typed + '"', function (assert) {
            initEditor(Object.assign({}, TYPES_CONFIG, {
                triggers: ['order_placed', 'scheduled_at'],
                fields: Object.assign({}, TYPES_CONFIG.fields, {
                    trigger: { scheduled_at: [{ name: 'scheduled_at', label: 'Date' }] }
                })
            }));
            const nodeIds = global.window.ordoFlowTestHook.buildChain([
                { kind: 'trigger', type: 'scheduled_at', fields: { scheduled_at: typed } },
                { kind: 'action', type: 'add_tag', fields: { tag: 'vip' } }
            ]);

            global.$('[data-flow-action="apply"]').trigger('click');

            assert.strictEqual(global.$('.ordo-flow-error').text().includes('must look like this'), !accepted);
            assert.strictEqual(global.$('#node-' + nodeIds[0]).hasClass('ordo-flow-node-error'), !accepted);
        });
    });

    QUnit.test('Apply highlights a condition node with no outgoing connection as a dead end', function (assert) {
        initEditor();
        const nodeIds = global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'order_placed' },
            { kind: 'condition', type: 'tag', fields: { tag: 'vip' } }
        ]);

        global.$('[data-flow-action="apply"]').trigger('click');

        const $error = global.$('.ordo-flow-error');
        assert.notStrictEqual($error.css('display'), 'none');
        assert.true($error.text().includes('blocks are not connected'));
        assert.true(global.$('#node-' + nodeIds[1]).hasClass('ordo-flow-node-error'));
    });

    QUnit.test('a "group" condition node renders the group editor instead of per-type fields', function (assert) {
        initEditor(Object.assign({}, TYPES_CONFIG, { conditions: ['tag', 'order_total_gte', 'group'] }));
        const nodeIds = global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'order_placed' },
            { kind: 'condition', type: 'group' }
        ]);
        const $node = global.$('#node-' + nodeIds[1]);

        assert.strictEqual($node.find('.ordo-flow-group-panel').length, 1);
        assert.strictEqual($node.find('[data-field="group_logic"]').val(), 'all');
        assert.strictEqual($node.find('[data-field="group_conditions_json"]').val(), '[]');
    });

    QUnit.test('a node that changes its size gets its connection lines redrawn', function (assert) {
        const Drawflow = require('../../view/adminhtml/web/lib/drawflow/drawflow.min.js');
        const original = Drawflow.prototype.updateConnectionNodes;
        const redrawn = [];

        Drawflow.prototype.updateConnectionNodes = function (id) {
            redrawn.push(id);
            return original.apply(this, arguments);
        };
        try {
            initEditor(Object.assign({}, TYPES_CONFIG, { conditions: ['tag', 'order_total_gte', 'group'] }));
            const nodeIds = global.window.ordoFlowTestHook.buildChain([
                { kind: 'trigger', type: 'order_placed' },
                { kind: 'condition', type: 'group' }
            ]);

            redrawn.length = 0;
            const node = document.getElementById('node-' + nodeIds[1]);
            const observer = global.resizeObservers.find((item) => item.element === node);

            observer.resize();
            assert.deepEqual(redrawn, ['node-' + nodeIds[1]]);

            node.remove();
            observer.resize();
            assert.strictEqual(redrawn.length, 1, 'a removed node has no lines to redraw');
        } finally {
            Drawflow.prototype.updateConnectionNodes = original;
        }
    });

    QUnit.test('a saved campaign opens with no block over the one below it', function (assert) {
        const flowData = existingConditionFlowData({});
        const nodes = flowData.drawflow.Home.data;
        const add = (id, x, y) => {
            nodes[id] = Object.assign({}, nodes[1], { id: id, pos_x: x, pos_y: y });
        };

        add(2, 60, 300);
        add(3, 60, 700);
        add(4, 320, 300);

        const initCampaignFlowEditor = loadModule(MODULE_PATH, wrapperHtml());

        // jsdom has no layout, so every element is 0 pixels high.
        Object.defineProperty(global.window.HTMLElement.prototype, 'offsetHeight', { configurable: true, value: 200 });
        initCampaignFlowEditor(
            document.getElementById('canvas'),
            flowData,
            'ordo_campaign_form.campaign_form_data_source',
            TYPES_CONFIG
        );

        assert.deepEqual(
            [1, 2, 3, 4].map((id) => document.getElementById('node-' + id).style.top),
            ['260px', '490px', '720px', '300px']
        );
    });

    QUnit.test('Apply blocks a campaign whose condition group is empty and highlights that node', function (assert) {
        initEditor(Object.assign({}, TYPES_CONFIG, { conditions: ['tag', 'order_total_gte', 'group'] }));
        const nodeIds = global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'order_placed' },
            { kind: 'condition', type: 'group' },
            { kind: 'action', type: 'add_tag', fields: { tag: 'vip' } }
        ]);

        global.$('[data-flow-action="apply"]').trigger('click');

        assert.true(global.$('.ordo-flow-error').text().includes('condition group'));
        assert.true(global.$('#node-' + nodeIds[1]).hasClass('ordo-flow-node-error'));
    });

    QUnit.test('Apply highlights two trigger chains that never connect to each other', function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'order_placed' },
            { kind: 'action', type: 'add_tag' }
        ]);
        global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'tag_added' },
            { kind: 'action', type: 'add_tag' }
        ]);

        global.$('[data-flow-action="apply"]').trigger('click');

        assert.true(global.$('.ordo-flow-error').text().includes('lead to separate chains'));
        assert.strictEqual(global.$('.ordo-flow-node-error').length, 2, 'the whole second, disconnected chain is flagged');
    });

    QUnit.test('Apply flags a totally isolated action node with no trigger and no connections at all', function (assert) {
        initEditor();
        global.window.ordoFlowTestHook.buildChain([
            { kind: 'trigger', type: 'order_placed' },
            { kind: 'action', type: 'add_tag' }
        ]);
        // A second, SEPARATE buildChain() call for a single action with no trigger of its own and
        // no connection to anything - unlike the "two trigger chains" case above (each node there
        // is still reachable from ITS OWN trigger via the BFS, just not from the campaign's
        // primary one), this one is never reachable from ANY trigger at all.
        const loneIds = global.window.ordoFlowTestHook.buildChain([
            { kind: 'action', type: 'send_email', fields: { message: 'orphan' } }
        ]);

        global.$('[data-flow-action="apply"]').trigger('click');

        assert.true(global.$('#node-' + loneIds[0]).hasClass('ordo-flow-node-error'));
    });

    function danglingConnectionFlowData() {
        return {
            drawflow: {
                Home: {
                    data: {
                        1: {
                            id: 1,
                            name: 'ordo-flow-trigger',
                            data: {},
                            class: 'ordo-flow-trigger',
                            html: '<div class="ordo-flow-node" data-kind="trigger" data-params="{}">'
                                + '<div class="ordo-flow-node-head"><span>Trigger</span></div>'
                                + '<select class="ordo-flow-type-select">'
                                + '<option value="order_placed" selected="selected">Order Placed</option>'
                                + '</select>'
                                + '<div class="ordo-flow-fields"></div></div>',
                            typenode: false,
                            inputs: {},
                            // Points at node id '999', which has no entry in `data` at all - the
                            // shape validateFlow()'s own reachability BFS defends against with its
                            // `if (!currentNode) continue;` guard (real Drawflow keeps connections
                            // in sync on removeNodeId() in normal use; this simulates whatever
                            // edge case that guard was written for, e.g. a hand-edited/corrupted
                            // saved flow).
                            outputs: { output_1: { connections: [{ node: '999', output: 'input_1' }] } },
                            pos_x: 60,
                            pos_y: 60
                        }
                    }
                }
            }
        };
    }

    function flowNodeHtml(kind, type, params) {
        return '<div class="ordo-flow-node" data-kind="' + kind + '" data-params=\'' + JSON.stringify(params) + '\'>'
            + '<div class="ordo-flow-node-head"><span>' + kind + '</span></div>'
            + '<select class="ordo-flow-type-select"><option value="' + type + '" selected="selected">' + type + '</option></select>'
            + '<div class="ordo-flow-fields"></div></div>';
    }

    function flowNode(id, kind, type, params, inputs, targets) {
        return {
            id: id,
            name: 'ordo-flow-' + kind,
            data: {},
            class: 'ordo-flow-' + kind,
            html: flowNodeHtml(kind, type, params),
            typenode: false,
            inputs: inputs,
            outputs: { output_1: { connections: targets.map(function (target) { return { node: target, output: 'input_1' }; }) } },
            pos_x: id * 200,
            pos_y: 60
        };
    }

    QUnit.test('Apply saves actions in wiring order, not in the order they were added', function (assert) {
        const providerCalls = [];

        global.__uiRegistryProviders = {
            'ordo_campaign_form.campaign_form_data_source': {
                set: function (path, value) { providerCalls.push([path, value]); },
                save: function () {}
            }
        };

        try {
            // Node 2 (add_tag) was added before node 3 (send_email), but the wiring is
            // trigger -> send_email -> add_tag.
            const input = function (from) { return { input_1: { connections: [{ node: from, input: 'output_1' }] } }; };
            initEditor(TYPES_CONFIG, { drawflow: { Home: { data: {
                1: flowNode(1, 'trigger', 'order_placed', {}, {}, ['3']),
                2: flowNode(2, 'action', 'add_tag', { tag: 'second' }, input('3'), []),
                3: flowNode(3, 'action', 'send_email', { template: 't', message: 'first' }, input('1'), ['2'])
            } } } });

            global.$('[data-flow-action="apply"]').trigger('click');

            const setActions = providerCalls.find(function (call) { return call[0] === 'data.actions'; });
            assert.deepEqual(
                setActions[1].actions.map(function (row) { return row.type; }),
                ['send_email', 'add_tag']
            );
        } finally {
            delete global.__uiRegistryProviders;
        }
    });

    QUnit.test('Apply tolerates a dangling connection to a node id that no longer exists', function (assert) {
        initEditor(TYPES_CONFIG, danglingConnectionFlowData());

        assert.strictEqual(global.$('.drawflow-node').length, 1);

        global.$('[data-flow-action="apply"]').trigger('click');

        // Doesn't throw walking the dangling reference; still correctly reports the flow as
        // incomplete (no action anywhere) rather than crashing on it.
        assert.true(global.$('.ordo-flow-error').text().includes('at least one Action'));
    });

    QUnit.test('a valid flow clears any previous error and saves through the registered form provider', function (assert) {
        const providerCalls = [];

        global.__uiRegistryProviders = {
            'ordo_campaign_form.campaign_form_data_source': {
                set: function (path, value) { providerCalls.push([path, value]); },
                save: function () { providerCalls.push(['save']); }
            }
        };

        try {
            initEditor();
            // First produce a real error, then fix it - proves clearFlowError() actually runs on
            // the successful second Apply, not just that no error was ever shown.
            global.$('[data-flow-action="apply"]').trigger('click');
            assert.notStrictEqual(global.$('.ordo-flow-error').css('display'), 'none');

            global.window.ordoFlowTestHook.buildChain([
                { kind: 'trigger', type: 'order_placed' },
                { kind: 'condition', type: 'tag', fields: { tag: 'vip' } },
                { kind: 'action', type: 'add_tag', fields: { tag: 'thanked' } }
            ]);

            global.$('[data-flow-action="apply"]').trigger('click');

            assert.strictEqual(global.$('.ordo-flow-error').css('display'), 'none');
            assert.strictEqual(global.$('.drawflow-node.ordo-flow-node-error').length, 0);
            assert.strictEqual(global.$('[data-flow-action="apply"]').text(), 'Saving…');

            const setTriggers = providerCalls.find(function (call) { return call[0] === 'data.triggers'; });
            const setConditions = providerCalls.find(function (call) { return call[0] === 'data.conditions'; });
            const setActions = providerCalls.find(function (call) { return call[0] === 'data.actions'; });

            assert.deepEqual(setTriggers[1], { triggers: [{ trigger_event: 'order_placed' }] });
            assert.deepEqual(setConditions[1], { conditions: [{ type: 'tag', tag: 'vip' }] });
            assert.deepEqual(setActions[1], { actions: [{ type: 'add_tag', tag: 'thanked', delay_minutes: '0' }] });
            assert.deepEqual(providerCalls[providerCalls.length - 1], ['save']);
        } finally {
            delete global.__uiRegistryProviders;
        }
    });

    /**
     * The page's own form with the canvas on it. Returns every write and save in order.
     */
    function initEditorInForm() {
        const calls = [];
        const provider = { set: function (path, value) { calls.push([path, value]); } };
        const form = { submit: function () { calls.push(['submit', this === form].concat(Array.from(arguments))); } };

        global.__uiRegistryProviders = {
            'ordo_campaign_form.campaign_form_data_source': provider,
            'ordo_campaign_form.ordo_campaign_form': form
        };
        initEditor();
        global.document.querySelector('.ordo-flow-wrapper').scrollIntoView = function () { calls.push(['scrolled']); };

        return { calls: calls, form: form };
    }

    QUnit.test('the Save buttons of the page also save what is on the canvas', function (assert) {
        const page = initEditorInForm();

        try {
            global.window.ordoFlowTestHook.buildChain([
                { kind: 'trigger', type: 'order_placed' },
                { kind: 'condition', type: 'tag', fields: { tag: 'vip' } },
                { kind: 'action', type: 'add_tag', fields: { tag: 'thanked' } }
            ]);
            page.form.submit({ back: 'edit' });

            assert.deepEqual(page.calls, [
                ['data.triggers', { triggers: [{ trigger_event: 'order_placed' }] }],
                ['data.conditions', { conditions: [{ type: 'tag', tag: 'vip' }] }],
                ['data.actions', { actions: [{ type: 'add_tag', tag: 'thanked', delay_minutes: '0' }] }],
                ['submit', true, { back: 'edit' }]
            ]);
        } finally {
            delete global.__uiRegistryProviders;
        }
    });

    QUnit.test('the Save buttons do not save a flow with a problem and show it', function (assert) {
        const page = initEditorInForm();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'trigger', type: 'order_placed' }]);
            page.form.submit(false);

            assert.deepEqual(page.calls, [['scrolled']]);
            assert.true(global.$('.ordo-flow-error').text().includes('at least one Action'));
        } finally {
            delete global.__uiRegistryProviders;
        }
    });

    QUnit.test('an untouched canvas does not stop a rename, even when its flow is incomplete', function (assert) {
        const page = initEditorInForm();

        try {
            page.form.submit(false);

            assert.deepEqual(page.calls, [['submit', true, false]]);
            assert.strictEqual(global.$('.ordo-flow-error').length, 0);
        } finally {
            delete global.__uiRegistryProviders;
        }
    });

    // ------------------------------------------------------------------
    // Undo / redo (toolbar buttons + keyboard shortcuts)
    // ------------------------------------------------------------------

    QUnit.test('undo/redo buttons start disabled and enable once there is history to move through', function (assert) {
        initEditor();

        assert.strictEqual(global.$('[data-flow-action="undo"]').prop('disabled'), true);
        assert.strictEqual(global.$('[data-flow-action="redo"]').prop('disabled'), true);

        const restore = stubImmediateTimeout();
        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
        } finally {
            restore();
        }

        assert.strictEqual(global.$('[data-flow-action="undo"]').prop('disabled'), false);
        assert.strictEqual(global.$('[data-flow-action="redo"]').prop('disabled'), true);
    });

    QUnit.test('clicking Undo then Redo restores the canvas to each snapshot', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
            assert.strictEqual(global.$('.drawflow-node').length, 1);

            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email' }]);
            assert.strictEqual(global.$('.drawflow-node').length, 2);

            global.$('[data-flow-action="undo"]').trigger('click');
            assert.strictEqual(global.$('.drawflow-node').length, 1, 'back to one node after undo');

            global.$('[data-flow-action="redo"]').trigger('click');
            assert.strictEqual(global.$('.drawflow-node').length, 2, 'back to two nodes after redo');
        } finally {
            restore();
        }
    });

    QUnit.test('undo/redo keeps what was typed into node fields, delay and type included', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email', fields: { template: 'welcome' } }]);
            global.$('.drawflow-node [data-field="template"]').val('typed later').trigger('change');
            global.$('.drawflow-node [data-field="delay_minutes"]').val('45').trigger('change');

            global.window.ordoFlowTestHook.buildChain([{ kind: 'condition', type: 'tag' }]);
            global.$('.drawflow-node').last().find('.ordo-flow-type-select').val('order_total_gte').trigger('change');
            global.$('.drawflow-node').last().find('[data-field="amount"]').val('250').trigger('change');

            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
            assert.strictEqual(global.$('.drawflow-node').length, 3);

            global.$('[data-flow-action="undo"]').trigger('click');

            assert.strictEqual(global.$('.drawflow-node').length, 2, 'the last node is undone');
            assert.strictEqual(global.$('.drawflow-node [data-field="template"]').val(), 'typed later');
            assert.strictEqual(global.$('.drawflow-node [data-field="delay_minutes"]').val(), '45');
            assert.strictEqual(global.$('.drawflow-node').last().find('.ordo-flow-type-select').val(), 'order_total_gte');
            assert.strictEqual(global.$('.drawflow-node').last().find('[data-field="amount"]').val(), '250');

            global.$('[data-flow-action="redo"]').trigger('click');
            assert.strictEqual(global.$('.drawflow-node').length, 3);
            assert.strictEqual(global.$('.drawflow-node [data-field="template"]').val(), 'typed later', 'redo keeps it too');
        } finally {
            restore();
        }
    });

    QUnit.test('undo keeps the last valid JSON of a fallback textarea when it was left broken', function (assert) {
        initEditor(Object.assign({}, TYPES_CONFIG, { conditions: TYPES_CONFIG.conditions.concat(['custom']) }));
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'condition', type: 'custom' }]);
            global.$('.drawflow-node [data-field="params_json"]').val('{"a":1}').trigger('change');
            global.$('.drawflow-node [data-field="params_json"]').val('{broken').trigger('change');
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);

            global.$('[data-flow-action="undo"]').trigger('click');

            assert.strictEqual(global.$('.drawflow-node [data-field="params_json"]').val(), '{"a":1}');
        } finally {
            restore();
        }
    });

    QUnit.test('a fallback textarea left broken before its node was ever snapshotted falls back to its page-load params', function (assert) {
        const done = assert.async();

        initEditor(Object.assign({}, TYPES_CONFIG, { conditions: TYPES_CONFIG.conditions.concat(['custom']) }));
        // Real (debounced) timers here: the node's first snapshot runs only after the broken
        // JSON is already in its textarea.
        global.window.ordoFlowTestHook.buildChain([{ kind: 'condition', type: 'custom', fields: { params_json: '{broken' } }]);

        setTimeout(function () {
            const restore = stubImmediateTimeout();

            try {
                global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
                global.$('[data-flow-action="undo"]').trigger('click');

                assert.strictEqual(global.$('.drawflow-node').length, 1);
                assert.strictEqual(global.$('.drawflow-node [data-field="params_json"]').val(), '');
            } finally {
                restore();
                done();
            }
        }, 450);
    });

    QUnit.test('undo steps back through field edits, not only structural changes', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email', fields: { template: 'first' } }]);
            global.$('.drawflow-node [data-field="template"]').val('second').trigger('change');

            global.$('[data-flow-action="undo"]').trigger('click');

            assert.strictEqual(global.$('.drawflow-node').length, 1);
            assert.strictEqual(global.$('.drawflow-node [data-field="template"]').val(), 'first');
        } finally {
            restore();
        }
    });

    QUnit.test('Ctrl+Z typed inside a node field is left to the browser, not a canvas undo', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email' }]);

            const event = global.$.Event('keydown', {
                ctrlKey: true, key: 'z', target: global.$('.drawflow-node [data-field="template"]')[0]
            });
            global.$(global.document).trigger(event);

            assert.strictEqual(global.$('.drawflow-node').length, 2, 'nothing undone');
            assert.false(event.isDefaultPrevented(), 'the browser keeps its own text undo');
        } finally {
            restore();
        }
    });

    QUnit.test('Ctrl+Z / Ctrl+Shift+Z inside the flow wrapper undo/redo the same as the toolbar buttons', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email' }]);

            global.$(global.document).trigger(global.$.Event('keydown', {
                ctrlKey: true, key: 'z', target: global.$('#canvas')[0]
            }));
            assert.strictEqual(global.$('.drawflow-node').length, 1, 'Ctrl+Z undoes');

            global.$(global.document).trigger(global.$.Event('keydown', {
                ctrlKey: true, shiftKey: true, key: 'z', target: global.$('#canvas')[0]
            }));
            assert.strictEqual(global.$('.drawflow-node').length, 2, 'Ctrl+Shift+Z redoes');
        } finally {
            restore();
        }
    });

    QUnit.test('Ctrl+Y redoes the same as Ctrl+Shift+Z', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email' }]);

            global.$(global.document).trigger(global.$.Event('keydown', {
                ctrlKey: true, key: 'z', target: global.$('#canvas')[0]
            }));
            assert.strictEqual(global.$('.drawflow-node').length, 1);

            global.$(global.document).trigger(global.$.Event('keydown', {
                ctrlKey: true, key: 'y', target: global.$('#canvas')[0]
            }));
            assert.strictEqual(global.$('.drawflow-node').length, 2, 'Ctrl+Y redoes');
        } finally {
            restore();
        }
    });

    QUnit.test('Ctrl+Z outside the flow wrapper is ignored', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email' }]);

            global.$(global.document.body).append('<input id="unrelated-field">');
            global.$(global.document).trigger(global.$.Event('keydown', {
                ctrlKey: true, key: 'z', target: global.$('#unrelated-field')[0]
            }));

            assert.strictEqual(global.$('.drawflow-node').length, 2, 'nothing was undone');
        } finally {
            restore();
        }
    });

    QUnit.test('a plain "z" keypress with no modifier key is ignored', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'send_email' }]);

            global.$(global.document).trigger(global.$.Event('keydown', {
                key: 'z', target: global.$('#canvas')[0]
            }));

            assert.strictEqual(global.$('.drawflow-node').length, 2);
        } finally {
            restore();
        }
    });

    QUnit.test('clicking Undo with nothing in history yet is a no-op', function (assert) {
        initEditor();

        // The button starts real-DOM `disabled`, and jQuery's trigger('click') on a form control
        // dispatches via the native click() method - same as a real browser, jsdom refuses to fire
        // it at all while disabled, so the delegated handler (and undo()'s own historyIndex guard)
        // would never run. Force-enabling first is what lets this test actually exercise the
        // guard itself, rather than only ever proving the disabled attribute prevents a click.
        global.$('[data-flow-action="undo"]').prop('disabled', false).trigger('click');

        assert.strictEqual(global.$('.drawflow-node').length, 0);
    });

    QUnit.test('clicking Redo already at the newest snapshot is a no-op', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);

            // See the Undo test above for why this needs a force-enable first.
            global.$('[data-flow-action="redo"]').prop('disabled', false).trigger('click');

            assert.strictEqual(global.$('.drawflow-node').length, 1);
        } finally {
            restore();
        }
    });

    QUnit.test('history is capped at 50 entries, so undoing past the limit stops at the oldest surviving snapshot', function (assert) {
        initEditor();
        const restore = stubImmediateTimeout();

        try {
            // 56 total pushes get made (the initial empty-canvas snapshot, plus one per node add
            // below): with a 50-entry cap, the oldest 6 (the empty canvas plus the first 5 node
            // adds) get trimmed off, so the earliest state still reachable via undo is 6 nodes.
            for (let i = 0; i < 55; i++) {
                global.window.ordoFlowTestHook.buildChain([{ kind: 'action', type: 'add_tag' }]);
            }
            assert.strictEqual(global.$('.drawflow-node').length, 55, 'sanity check: all 55 nodes were added');

            for (let i = 0; i < 49; i++) {
                global.$('[data-flow-action="undo"]').trigger('click');
            }

            assert.strictEqual(
                global.$('.drawflow-node').length,
                6,
                'undo stops at the oldest surviving (trimmed) snapshot instead of the true first state'
            );
        } finally {
            restore();
        }
    });

    // ------------------------------------------------------------------
    // collectRows()
    // ------------------------------------------------------------------

    QUnit.test('Apply skips a row whose type select has no value instead of collecting a typeless row', function (assert) {
        const providerCalls = [];

        global.__uiRegistryProviders = {
            'ordo_campaign_form.campaign_form_data_source': {
                set: function (path, value) { providerCalls.push([path, value]); },
                save: function () {}
            }
        };

        try {
            initEditor();
            global.window.ordoFlowTestHook.buildChain([
                { kind: 'trigger', type: 'order_placed' },
                { kind: 'action', type: 'add_tag', fields: { tag: 'vip' } },
                { kind: 'action', type: 'send_email', fields: { message: 'Hi' } }
            ]);
            // Simulates a select left blank (e.g. every <option> removed server-side for a type
            // that no longer exists) - collectRows() must skip it rather than collect a
            // meaningless {type: ''} row.
            global.$('.ordo-flow-type-select').eq(1).val('');

            global.$('[data-flow-action="apply"]').trigger('click');

            const setActions = providerCalls.find(function (call) { return call[0] === 'data.actions'; });
            assert.strictEqual(setActions[1].actions.length, 1);
            assert.strictEqual(setActions[1].actions[0].type, 'send_email');
        } finally {
            delete global.__uiRegistryProviders;
        }
    });
    /**
     * The condition group node's body (a 'group' condition) - same "drive the real widget in
     * jsdom" approach as renderVariantEditor() above.
     */
    QUnit.module('renderConditionGroupEditor()', function () {
        const TYPES_CONFIG = {
            conditions: ['tag', 'order_total_gte', 'customer_group_is', 'custom_one', 'group'],
            labels: { condition: { tag: 'Has Tag', order_total_gte: 'Order Total ≥', group: 'Group (nested AND/OR)' } },
            fields: {
                condition: {
                    tag: [{ name: 'tags', label: 'Tags', type: 'tag_multiselect' }],
                    order_total_gte: [{ name: 'amount', label: 'Minimum order total' }],
                    customer_group_is: [{ name: 'group_id', label: 'Customer group', options: { 1: 'General', 2: 'Wholesale' }, notice: 'Pick one group' }]
                }
            }
        };

        function posted($container) {
            return {
                logic: $container.find('input[data-field="group_logic"]').val(),
                conditions: JSON.parse($container.find('input[data-field="group_conditions_json"]').val())
            };
        }

        QUnit.test('a new group starts as an empty AND list with exactly two [data-field] inputs', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderConditionGroupEditor($container, {}, TYPES_CONFIG);

            assert.deepEqual(posted($container), { logic: 'all', conditions: [] });
            assert.deepEqual($container.find('[data-field]').map(function () {
                return global.$(this).attr('data-field');
            }).get(), ['group_logic', 'group_conditions_json']);
        });

        QUnit.test('a saved nested group pre-fills dedicated fields and re-posts in the segment row shape', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderConditionGroupEditor($container, {
                logic: 'any',
                conditions: [
                    { type: 'order_total_gte', params: { amount: '100' } },
                    { type: 'group', params: { logic: 'all', conditions: [{ type: 'customer_group_is', params: { group_id: '2' } }] } }
                ]
            }, TYPES_CONFIG);

            assert.strictEqual($container.find('.ordo-flow-group-logic').first().val(), 'any');
            assert.strictEqual($container.find('[data-group-field="amount"]').val(), '100');
            assert.strictEqual($container.find('[data-group-field="group_id"]').val(), '2');
            assert.strictEqual($container.find('.ordo-flow-field-notice').text(), 'Pick one group');
            assert.strictEqual($container.find('.ordo-flow-group-panel').length, 2, 'one nested panel inside the outer one');
            assert.deepEqual(posted($container), {
                logic: 'any',
                conditions: [
                    { type: 'order_total_gte', params: { amount: '100' } },
                    {
                        type: 'group',
                        group_logic: 'all',
                        group_conditions_json: JSON.stringify([{ type: 'customer_group_is', params: { group_id: '2' } }])
                    }
                ]
            });
        });

        QUnit.test('adding a row, typing into its field and switching AND/OR all re-serialize', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderConditionGroupEditor($container, {}, TYPES_CONFIG);
            $container.find('.ordo-flow-group-add').trigger('click');
            $container.find('.ordo-flow-group-type').val('order_total_gte').trigger('change');
            $container.find('[data-group-field="amount"]').val(' 250 ').trigger('input');
            $container.find('.ordo-flow-group-logic').val('any').trigger('change');

            assert.deepEqual(posted($container), {
                logic: 'any',
                conditions: [{ type: 'order_total_gte', params: { amount: '250' } }]
            });

            $container.find('[data-group-field="amount"]').val('').trigger('input');
            assert.deepEqual(posted($container).conditions, [{ type: 'order_total_gte', params: {} }], 'blank field is dropped');
        });

        QUnit.test('the first added row defaults to the first non-group type; removing it empties the list', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderConditionGroupEditor($container, {}, TYPES_CONFIG);
            $container.find('.ordo-flow-group-add').trigger('click');
            assert.strictEqual(posted($container).conditions[0].type, 'tag');

            $container.find('.ordo-flow-group-row-remove').trigger('click');
            assert.deepEqual(posted($container).conditions, []);
        });

        QUnit.test('switching a row to "group" opens a nested panel; the add button stops at the cap', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');
            let i;

            initCampaignFlowEditor.renderConditionGroupEditor($container, {}, TYPES_CONFIG);
            $container.find('.ordo-flow-group-add').trigger('click');
            $container.find('.ordo-flow-group-type').val('group').trigger('change');

            assert.strictEqual($container.find('.ordo-flow-group-panel').length, 2);
            assert.deepEqual(posted($container).conditions, [{ type: 'group', group_logic: 'all', group_conditions_json: '[]' }]);

            for (i = 0; i < 9; i++) {
                $container.find('.ordo-flow-group-add').last().trigger('click');
            }
            assert.strictEqual(posted($container).conditions.length, 10);
            assert.true($container.find('.ordo-flow-group-add').last().prop('disabled'));
        });

        QUnit.test('a type with no dedicated fields gets a params JSON textarea that only keeps valid JSON', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderConditionGroupEditor($container, {
                conditions: [{ type: 'custom_one', params: { x: 1 } }]
            }, TYPES_CONFIG);

            const $textarea = $container.find('.ordo-flow-group-params');
            assert.strictEqual($textarea.val(), '{"x":1}');
            $textarea.val('{"x":').trigger('input');
            assert.deepEqual(posted($container).conditions[0].params, { x: 1 }, 'invalid JSON keeps the last value');
            $textarea.val('{"x":2}').trigger('input');
            assert.deepEqual(posted($container).conditions[0].params, { x: 2 });
            $textarea.val('').trigger('input');
            assert.deepEqual(posted($container).conditions[0].params, {});
        });

        QUnit.test('a tag_multiselect field writes the chip editor\'s tag list into the row params', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const $container = global.$('<div></div>');

            initCampaignFlowEditor.renderConditionGroupEditor($container, {
                conditions: [{ type: 'tag', params: { tags: ['vip'] } }]
            }, TYPES_CONFIG);

            const $hidden = $container.find('.ordo-flow-group-field input[type="hidden"]');
            assert.strictEqual($hidden.val(), '["vip"]');
            $hidden.val('["vip","b2b"]').trigger('change');
            assert.deepEqual(posted($container).conditions[0].params, { tags: ['vip', 'b2b'] });
            $hidden.val('not json').trigger('change');
            assert.deepEqual(posted($container).conditions[0].params, { tags: [] });
        });

        QUnit.test('cloneGroupParams() drops malformed items and normalizes logic and params', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);

            assert.deepEqual(initCampaignFlowEditor.cloneGroupParams(null), { logic: 'all', conditions: [] });
            assert.deepEqual(initCampaignFlowEditor.cloneGroupParams({
                logic: 'any',
                conditions: [null, { type: '' }, { type: 'tag', params: ['list'] }, { type: 'group', params: { logic: 'nope' } }]
            }), {
                logic: 'any',
                conditions: [
                    { type: 'tag', params: {} },
                    { type: 'group', params: { logic: 'all', conditions: [] } }
                ]
            });
        });

        QUnit.test('postedGroupHasEmptyList() flags an empty list at any depth, or unreadable JSON', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const check = initCampaignFlowEditor.postedGroupHasEmptyList;

            assert.true(check(''));
            assert.true(check('[]'));
            assert.true(check('{oops'));
            assert.false(check(JSON.stringify([{ type: 'tag', params: {} }])));
            assert.true(check(JSON.stringify([
                { type: 'tag', params: {} },
                { type: 'group', group_logic: 'all', group_conditions_json: '[]' }
            ])));
        });

        QUnit.test('buildFieldSelectOptionsHtml() adds no placeholder to a field with its own empty option', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH, '');

            assert.strictEqual(
                initCampaignFlowEditor.buildFieldSelectOptionsHtml({ options: { '': 'No', 'true': 'Yes' } }, undefined, 'Pick'),
                '<option value="">No</option><option value="true">Yes</option>'
            );
        });

        QUnit.test('buildFieldSelectOptionsHtml() escapes labels and marks the selected value', function (assert) {
            const initCampaignFlowEditor = loadModule(MODULE_PATH);
            const html = initCampaignFlowEditor.buildFieldSelectOptionsHtml(
                { options: { 1: 'General', 2: '<b>Wholesale</b>' } },
                2,
                '-- Pick --'
            );

            assert.true(html.startsWith('<option value="">-- Pick --</option>'));
            assert.true(html.includes('<option value="2" selected="selected">&lt;b&gt;Wholesale&lt;/b&gt;</option>'));
        });
    });
});
