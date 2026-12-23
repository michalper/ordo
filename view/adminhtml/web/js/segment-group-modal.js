/**
 * "Group (nested AND/OR)" condition editor for the Segment form's conditions list.
 *
 * A nested dynamicRows-inside-dynamicRows was tried first (a group's own conditions as a second
 * dynamicRows field nested inside the outer conditions row) and does not work: no core Magento
 * module anywhere nests one dynamicRows inside another's own record, and confirmed directly here
 * too - its "Add Condition to Group" button fired with no console error but never added a row.
 * Rather than keep guessing at Magento_Ui internals, a group's own conditions are rendered with a
 * small hand-rolled row list instead, written into a single hidden group_conditions_json field (a
 * plain JSON array of {type, params}) that Model\Condition\GroupRowNormalizer::toParamsJson()
 * reads directly - no dynamicRows involved on the group's own list at all.
 *
 * This list renders INLINE, directly under the group's own "Group matches" selector, always
 * visible - not behind a "Manage group conditions" button opening a modal, which an earlier
 * version of this file used. Reported directly against that version: hiding a group's conditions
 * behind a popup means the admin can't see the segment's whole rule tree at a glance ("Tag AND
 * (Score OR Big Spender)") without clicking into a separate window for every group. The inline
 * list is simply a visually-nested version of the exact same row markup the modal used to build,
 * still writing to the same hidden field on every change - no "Done"/"Cancel" step, since there's
 * no modal to confirm or discard.
 *
 * Each row is Type + one generic "value" field (labeled per-type, e.g. "Minimum score" for
 * score_at_least) - the same one-value-per-type shape every dedicated field on the outer form
 * already has, just not switched via a declarative switcherConfig here since there is no
 * declarative row to switch fields on. in_segment/not_in_segment (segment_id) and
 * loyalty_tier_at_least (tier) render as <select> elements too, cloning their option list
 * straight from the outer form's own (hidden) segment_id/tier <select> - see readSelectOptions()
 * - rather than a free-text input a marketer would have to know a raw segment ID or tier string
 * to fill in correctly. No condition type left needing a raw "Advanced (JSON)" fallback here
 * anymore (nps_score_at_least reuses the plain "threshold" text field, same as score_at_least).
 */
/**
 * During the initial async dynamicRows render, a MutationObserver-driven scan can catch a
 * 'group' row at the moment its Type <select> already reads "group" but the row's hidden
 * group_conditions_json textarea hasn't been rendered into the DOM yet (each field in a
 * record is its own asynchronously-rendered UI component) - buildInlinePanel() then builds a
 * panel with zero rows from the effective '[]', and the already-built guard in
 * refreshGroupRows() would keep that empty shell forever (CI run 37191250499: panel visible,
 * 0 rows, 2 saved conditions). A panel showing zero rows while the now-present textarea holds
 * one or more saved conditions can only mean that too-early build: every user-driven path
 * keeps rows and JSON in step via sync(), and deleting a group's last row writes '[]', so a
 * legitimately emptied group never matches here. A parse failure doesn't count as stale
 * either - the corrupted-JSON notice buildInlinePanel() already rendered must stay, not be
 * wiped by a rebuild.
 *
 * @param {jQuery} $panel an existing .ordo-group-inline panel
 * @param {jQuery} $jsonField the row's hidden group_conditions_json textarea
 * @return {Boolean}
 */
function isStaleEmptyPanel($panel, $jsonField) {
    var saved;

    if ($panel.find('.ordo-group-row').length) {
        return false;
    }

    try {
        saved = JSON.parse($jsonField.val() || '[]');
    } catch (e) {
        return false;
    }

    return Array.isArray(saved) && saved.length > 0;
}

/**
 * The main dropdown's category for one option, so the nested panel can group its own type
 * dropdown the same way. Magento_Ui's optgroup binding does not nest options inside the
 * <optgroup>: it renders an EMPTY <optgroup label="Segments"> as a header, followed by
 * indented sibling <option>s whose data-title is "Segments/In Segment". A real nested
 * <optgroup> parent is handled too.
 *
 * @param {jQuery} $option
 * @return {String} the category label, or '' for an ungrouped option
 */
function optionCategory($option) {
    var $parent = $option.parent('optgroup'),
        $header = $option.prevAll('optgroup').first(),
        title = $option.attr('data-title') || '',
        headerLabel;

    if ($parent.length) {
        return $parent.attr('label');
    }
    headerLabel = $header.attr('label');
    if (headerLabel && title.indexOf(headerLabel + '/') === 0) {
        return headerLabel;
    }

    return '';
}


define([
    'jquery',
    'domReady!'
], function ($) {
    'use strict';

    // type -> {key, label} for the one dedicated value every other condition type has - mirrors
    // Model\Segment\SegmentSaveProcessor::DEDICATED_PARAM_FIELDS / ordo_segment_form.xml's own
    // switcherConfig exactly, just expressed as a JS lookup instead of 6 separate declarative
    // fields (a group's own list isn't a declarative dynamicRows at all, see file docblock).
    /**
     * SegmentMemberResolver::resolveCondition() returns [] (matches nobody) for these -
     * they're per-event-context conditions with no meaning for a standing set-of-customers query,
     * correct only inside a Campaign's own trigger conditions. Correct but silent otherwise - see
     * the warning renderValueField() appends below for why a nested "group" row needs the same
     * notice ordo_segment_form.xml's own switcherConfig already surfaces for a top-level row.
     */
    var EVENT_ONLY_TYPES = new Set(['order_total_gte', 'cart_subtotal_gte', 'refund_total_gte', 'visitor_tag']);

    // 'tags' is list-valued (comma-separated in this modal's own simpler single-input editor,
    // unlike the top-level condition row's full chip-autocomplete widget - see
    // tag-chip-editor.js) - readRows()/renderValueField() special-case this one key to split/join
    // instead of treating it as a plain string. match_mode isn't exposed here at all: this
    // modal's nested rows always default to "any" (Model\Campaign\Condition\HasTag/VisitorHasTag
    // read match_mode's own absence as "any"), matching the common case rather than adding a
    // second value field to a UI that was deliberately kept to one field per row.
    var LIST_VALUE_KEYS = new Set(['tags']);

    // One field, or a list of them for a type that needs more than one value.
    var VALUE_FIELDS_BY_TYPE = {
        tag: {key: 'tags', label: 'Tags (comma-separated)'},
        order_total_gte: {key: 'amount', label: 'Amount'},
        cart_subtotal_gte: {key: 'amount', label: 'Amount'},
        refund_total_gte: {key: 'amount', label: 'Amount'},
        visitor_tag: {key: 'tags', label: 'Tags (comma-separated)'},
        score_at_least: {key: 'threshold', label: 'Minimum score'},
        recency_days_at_most: {key: 'days', label: 'Recency (days since last order, at most)'},
        order_frequency_at_least: {key: 'count', label: 'Order count, at least'},
        monetary_total_at_least: {key: 'amount', label: 'Minimum order total'},
        recency_percentile_at_least: {key: 'percentile', label: 'Percentile, at least (0-100)'},
        order_frequency_percentile_at_least: {key: 'percentile', label: 'Percentile, at least (0-100)'},
        monetary_percentile_at_least: {key: 'percentile', label: 'Percentile, at least (0-100)'},
        clv_at_least: {key: 'amount', label: 'Minimum projected lifetime value'},
        purchased_sku: {key: 'sku', label: 'SKU'},
        purchased_category: {key: 'category_id', label: 'Category ID'},
        in_segment: {key: 'segment_id', label: 'Segment', select: true, optionsSelector: '[data-index="segment_id"] select'},
        not_in_segment: {key: 'segment_id', label: 'Segment', select: true, optionsSelector: '[data-index="segment_id"] select'},
        loyalty_tier_at_least: {key: 'tier', label: 'Minimum tier', select: true, optionsSelector: '[data-index="tier"] select'},
        nps_score_at_least: {key: 'threshold', label: 'Minimum score (0-10)'},
        nps_score_at_most: {key: 'threshold', label: 'Maximum score (0-10)'},
        survey_response_equals: [
            {key: 'question', label: 'Question'},
            {key: 'response_text', label: 'Expected answer'}
        ],
        event_occurred: [
            {key: 'event_type', label: 'Event', select: true, optionsSelector: '[data-index="event_type"] select'},
            {key: 'event_key', label: 'SKU (optional)'},
            {key: 'within_days', label: 'Within days'}
        ],
        message_engaged: [
            {key: 'campaign_id', label: 'Campaign', select: true, optionsSelector: '[data-index="campaign_id"] select'},
            {
                key: 'engagement_type',
                label: 'Opened or clicked',
                select: true,
                optionsSelector: '[data-index="engagement_type"] select'
            },
            {key: 'engagement_within_days', label: 'Within days'}
        ],
        reorder_cycle_at_risk: {key: 'ratio_at_least', label: 'Drift ratio, at least (1.0 = exactly on schedule)'},
        churn_risk_at_least: {key: 'churn_risk_ratio_at_least', label: 'Churn risk ratio, at least (1.0 = exactly on their own cadence)'},
        country_in: {key: 'countries', label: 'Countries (comma-separated ISO codes)'},
        customer_group_is: {key: 'group_id', label: 'Customer group', select: true, optionsSelector: '[data-index="group_id"] select'}
    };

    /**
     * Clones a rendered <select>'s own options (the outer form's segment_id/tier field, populated
     * server-side via Config\Source\SegmentOptions/LoyaltyTier) into a fresh <select> for this
     * row - same "read from the already-rendered DOM instead of duplicating the option list a
     * second time in JS" reasoning as readTypeOptions() above.
     *
     * @param {String} selector
     * @return {Array} [{value, label}]
     */
    function readSelectOptions(selector) {
        var options = [];

        $(selector).first().find('option').each(function () {
            options.push({value: $(this).val(), label: $(this).text()});
        });

        return options;
    }

    /**
     * The outer conditions list's own Type <select> already has every ConditionTypeWithGroup
     * option, correctly translated - cloned here (including "group" itself now, so a nested row
     * can open its own further-nested group - see buildGroupPanel() and readRows()'s 'group'
     * branch for the recursive render/read side) instead of hard-coding type/label pairs a second
     * time in JS where they could drift out of sync.
     *
     * @return {Array} [{value, label}]
     */
    function readTypeOptions() {
        var $anySelect = $('[data-index="conditions"] select').first(),
            options = [];

        $anySelect.find('option').each(function () {
            var value = $(this).val(),
                option = {value: value, label: $(this).text().trim()},
                group = optionCategory($(this));

            if (value) {
                if (group) {
                    option.group = group;
                }
                options.push(option);
            }
        });

        return options;
    }

    /**
     * Renders a nested "group" row's own AND/OR selector + rows panel inside $container (that
     * row's own .ordo-group-value) - the recursive counterpart to buildInlinePanel() for the
     * outermost, real-dynamicRows-backed group. There is no hidden textarea to write into at this
     * depth (a nested group row isn't backed by any Magento_Ui field at all), so every row/logic
     * change here calls the passed-down `sync` directly instead - always the SAME function the
     * outermost buildInlinePanel() built, threaded unchanged through every level of recursion, so
     * a change at any depth ends up recomputing and writing the one real group_conditions_json
     * textarea. readRows()'s own 'group' branch is the read-side counterpart that walks this same
     * markup back into {group_logic, group_conditions_json} - the shapes must stay in sync, same
     * as Model\Condition\GroupRowNormalizer::buildGroupConditions() /
     * Model\Segment\DataProvider::loadGroupRow() on the PHP side.
     *
     * @param {jQuery} $container the row's own .ordo-group-value wrapper
     * @param {Object} existingCondition {group_logic, group_conditions_json}, or {} for a
     *     freshly-switched-to-group row with nothing saved yet
     * @param {Function} [sync] always the outermost buildInlinePanel()'s own sync; defaults to a
     *     no-op only so a direct renderValueField()/buildGroupPanel() unit test can exercise this
     *     without providing one
     */
    function buildGroupPanel($container, existingCondition, sync) {
        var logic = (existingCondition.group_logic || 'all') === 'any' ? 'any' : 'all',
            existing,
            typeOptions = readTypeOptions(),
            $panel = $('<div class="ordo-group-nested-panel"></div>'),
            $logicRow = $('<div class="ordo-group-nested-logic-row"></div>'),
            $logicSelect = $(
                '<select class="admin__control-select ordo-group-nested-logic">'
                + '<option value="all">Match ALL</option>'
                + '<option value="any">Match ANY</option>'
                + '</select>'
            ),
            $rows = $('<div class="ordo-group-rows"></div>'),
            $addButton = $('<button type="button" class="ordo-group-inline-add">+ Add Condition</button>');

        sync = sync || function () {};

        try {
            existing = JSON.parse(existingCondition.group_conditions_json || '[]');
        } catch (e) {
            existing = [];
        }
        if (!Array.isArray(existing)) {
            existing = [];
        }

        $logicSelect.val(logic).on('change', function (e) {
            // Without this, a change here bubbles up into an ANCESTOR row's own $valueWrap
            // (see the identical reasoning on appendInlineRow()'s own bindings below) - every
            // ancestor level up to the outermost real $jsonField is bound to the exact same
            // `sync`, so letting the event keep bubbling calls it once per level instead of
            // once total (caught by a real CI run: 2 calls expected 1, for just one level of
            // nesting - deeper nesting would multiply further).
            e.stopPropagation();
            sync();
        });
        $('<label></label>').text('Group matches').appendTo($logicRow);
        $logicRow.append($logicSelect);

        existing.forEach(function (nestedCondition) {
            appendInlineRow($rows, typeOptions, nestedCondition, sync);
        });

        $addButton.on('click', function () {
            appendInlineRow($rows, typeOptions, {type: typeOptions[0].value, params: {}}, sync);
            sync();
        });

        $panel.append($logicRow).append($rows).append($addButton);
        $container.append($panel);
    }

    /**
     * @param {Object} field one entry of VALUE_FIELDS_BY_TYPE
     * @param {*} existing the saved value, if any
     * @return {jQuery}
     */
    function buildValueInput(field, existing) {
        var $select;

        if (!field.select) {
            return $('<input type="text" class="admin__control-text ordo-group-value-input">').val(
                LIST_VALUE_KEYS.has(field.key) && Array.isArray(existing) ? existing.join(', ') : (existing || '')
            );
        }

        $select = $('<select class="admin__control-select ordo-group-value-select"></select>');
        readSelectOptions(field.optionsSelector).forEach(function (opt) {
            $('<option></option>').attr('value', opt.value).text(opt.label).appendTo($select);
        });

        return $select.val(String(existing || ''));
    }

    /**
     * @param {jQuery} $valueWrap
     * @param {String} type
     * @param {Object} existingParams a leaf condition's flat params object, OR - for type
     *     'group' only - the whole {group_logic, group_conditions_json} condition, since a
     *     group's own data doesn't live under a "params" key at all (see buildGroupPanel())
     * @param {Function} [sync] only read for type 'group' (threaded into buildGroupPanel())
     */
    function renderValueField($valueWrap, type, existingParams, sync) {
        var fields = [].concat(VALUE_FIELDS_BY_TYPE[type] || []);

        $valueWrap.empty();

        if (type === 'group') {
            buildGroupPanel($valueWrap, existingParams || {}, sync);
            return;
        }

        fields.forEach(function (field) {
            $('<label></label>').text(field.label).appendTo($valueWrap);
            buildValueInput(field, existingParams[field.key]).data('valueKey', field.key).appendTo($valueWrap);
        });

        if (!fields.length) {
            $('<label></label>').text('Advanced (JSON)').appendTo($valueWrap);
            $('<textarea class="admin__control-textarea ordo-group-json"></textarea>')
                .val(Object.keys(existingParams).length ? JSON.stringify(existingParams) : '')
                .appendTo($valueWrap);
        }

        if (EVENT_ONLY_TYPES.has(type)) {
            $('<p class="ordo-group-event-only-warning"></p>')
                .text(
                    'This condition only has an effect inside a Campaign\'s trigger conditions - used '
                    + 'inside a Segment, it never matches any customer.'
                )
                .appendTo($valueWrap);
        }
    }

    /**
     * Toggles a visible error state on a "Advanced (JSON)" textarea - the group-condition editor
     * used to silently fall back to an empty {} on malformed JSON with no feedback at all, so a
     * non-technical marketer had no way to know their condition now quietly matches nothing.
     * Marks the field invalid (red border + inline message) rather than blocking save entirely -
     * the fallback-to-{} behavior itself is unchanged (still the safe failure direction), this
     * only makes it visible instead of silent.
     *
     * @param {jQuery} $textarea
     * @param {Boolean} isValid
     * @param {String} [reason] the underlying JSON.parse() error message, appended to the
     *     visible notice so an admin who does know JSON gets an actual clue, not just "invalid" -
     *     always passed by the one real caller (a caught JSON.parse() error's own .message is
     *     never empty), but left optional here since isValid=true never needs one.
     */
    function markJsonValidity($textarea, isValid, reason) {
        var $wrap = $textarea.closest('.ordo-group-value'),
            $message = $wrap.find('.ordo-group-json-error-message');

        $textarea.toggleClass('ordo-group-json-invalid', !isValid);

        if (isValid) {
            $message.remove();
            return;
        }

        if (!$message.length) {
            $message = $('<div class="ordo-group-json-error-message"></div>').insertAfter($textarea);
        }
        $message.text('Invalid JSON - this condition will match nothing until fixed. (' + reason + ')');
    }

    /**
     * Fills a nested row's type <select>: options read from inside an <optgroup> go back into an
     * <optgroup> of the same label (one per label, in first-seen order); ungrouped ones go in as
     * plain <option>s.
     *
     * @param {jQuery} $select
     * @param {Array} typeOptions as returned by readTypeOptions()
     */
    function appendTypeOptions($select, typeOptions) {
        var groups = {};

        typeOptions.forEach(function (opt) {
            var $option = $('<option></option>').attr('value', opt.value).text(opt.label);

            if (!opt.group) {
                $select.append($option);
                return;
            }
            if (!groups[opt.group]) {
                groups[opt.group] = $('<optgroup></optgroup>').attr('label', opt.group).appendTo($select);
            }
            groups[opt.group].append($option);
        });
    }

    /**
     * @param {jQuery} $rows
     * @param {Array} typeOptions
     * @param {Object} condition {type, params}
     * @param {Function} sync call after any change to this row (add/edit/delete)
     */
    function appendInlineRow($rows, typeOptions, condition, sync) {
        var $row = $('<div class="ordo-group-row"></div>'),
            $typeSelect = $('<select class="admin__control-select ordo-group-type-select"></select>'),
            $valueWrap = $('<div class="ordo-group-value"></div>'),
            $delete = $('<button type="button" class="ordo-group-row-delete" title="Remove">✕</button>');

        appendTypeOptions($typeSelect, typeOptions);
        $typeSelect.val(condition.type);

        $delete.on('click', function () {
            $row.remove();
            sync();
        });

        $typeSelect.on('change', function (e) {
            // stopPropagation() for the same reason buildGroupPanel()'s own logic-select
            // handler needs it: this row's $typeSelect is a sibling of $valueWrap, not inside
            // it, but a CHANGE on it still bubbles up through $rows/$panel into an ANCESTOR
            // row's own $valueWrap once this row is itself nested inside a group - every level
            // up to the outermost real $jsonField binds the same `sync`, so an un-stopped event
            // calls it once per level instead of once total.
            e.stopPropagation();
            renderValueField($valueWrap, $typeSelect.val(), {}, sync);
            sync();
        });

        $valueWrap.on('change input', function (e) {
            e.stopPropagation();
            sync();
        });

        $row.append($typeSelect).append($valueWrap).append($delete);
        $rows.append($row);

        renderValueField(
            $valueWrap,
            condition.type,
            condition.type === 'group' ? condition : (condition.params || {}),
            sync
        );
    }

    /**
     * Recurses on a 'group' row's own nested rows panel (see buildGroupPanel()) so an arbitrarily
     * deep tree round-trips correctly, not just its top level. `.children()`, not `.find()`, is
     * used throughout precisely so that scoping stays to each row's own immediate markup instead
     * of also matching a nested group's own rows/type-select/value-wrap several levels down -
     * every row/select/wrap here is always a direct child of its own container by construction
     * (appendInlineRow()/buildGroupPanel() only ever .append() them there), so this is exact, not
     * an approximation.
     *
     * @param {jQuery} $rows
     * @return {Array} [{type, params}] or [{type: 'group', group_logic, group_conditions_json}]
     */
    function readRows($rows) {
        var conditions = [];

        $rows.children('.ordo-group-row').each(function () {
            var $row = $(this),
                type = $row.children('.ordo-group-type-select').val(),
                $valueWrap = $row.children('.ordo-group-value');

            conditions.push(type === 'group'
                ? readNestedGroup($valueWrap)
                : {type: type, params: readRowParams($valueWrap)});
        });

        return conditions;
    }

    /**
     * @param {jQuery} $valueWrap a 'group' row's own .ordo-group-value wrapper
     * @return {Object} {type: 'group', group_logic, group_conditions_json}
     */
    function readNestedGroup($valueWrap) {
        var $panel = $valueWrap.children('.ordo-group-nested-panel'),
            $logicSelect = $panel.children('.ordo-group-nested-logic-row').children('.ordo-group-nested-logic');

        return {
            type: 'group',
            group_logic: $logicSelect.val() === 'any' ? 'any' : 'all',
            group_conditions_json: JSON.stringify(readRows($panel.children('.ordo-group-rows')))
        };
    }

    /**
     * @param {jQuery} $valueWrap a non-group row's own .ordo-group-value wrapper
     * @return {Object} the row's params - from its value fields, or its JSON textarea fallback
     */
    function readRowParams($valueWrap) {
        var params = {},
            $inputs = $valueWrap.children('input, select');

        if (!$inputs.length) {
            return readJsonTextareaParams($valueWrap);
        }
        $inputs.each(function () {
            Object.assign(params, readValueFieldParams($(this)));
        });

        return params;
    }

    /**
     * @param {jQuery} $input
     * @return {Object}
     */
    function readValueFieldParams($input) {
        var params = {},
            valueKey = $input.data('valueKey'),
            // String(...).trim() instead of jQuery's own $.trim() - removed in jQuery 4
            // (deprecated since 3.5) in favor of the native method; String(...) keeps the
            // same null/undefined-safe behavior $.trim() had for a possibly-empty .val().
            value = String($input.val() ?? '').trim(),
            tags;

        if (value === '') {
            return params;
        }
        if (!LIST_VALUE_KEYS.has(valueKey)) {
            params[valueKey] = value;
            return params;
        }
        tags = value.split(',').map(function (t) { return t.trim(); }).filter(Boolean);
        if (tags.length) {
            params[valueKey] = tags;
        }

        return params;
    }

    /**
     * @param {jQuery} $valueWrap
     * @return {Object}
     */
    function readJsonTextareaParams($valueWrap) {
        var $textarea = $valueWrap.find('textarea'),
            raw = String($textarea.val()).trim();

        if (raw === '') {
            markJsonValidity($textarea, true);
            return {};
        }
        try {
            var params = JSON.parse(raw);

            markJsonValidity($textarea, true);
            return params;
        } catch (e) {
            // Still falls back to {} (a malformed group condition matching nothing is
            // the safe failure direction, same as an empty group) - but now visibly,
            // surfacing e.message in the notice instead of the admin silently getting
            // a condition that quietly matches nothing with no indication why.
            markJsonValidity($textarea, false, e.message);
            return {};
        }
    }

    /**
     * Builds the always-visible inline panel for one 'group' row's own conditions and appends it
     * to $groupCell, wiring every row to serialize straight back into $jsonField on any change -
     * there's no separate "Done" step to remember to click, since there's no modal to confirm.
     *
     * @param {jQuery} $groupCell the group_logic field's own (visible) <td> for this row
     * @param {jQuery} $jsonField the hidden group_conditions_json textarea for this row
     */
    function buildInlinePanel($groupCell, $jsonField) {
        var typeOptions = readTypeOptions(),
            existing = [],
            $panel = $('<div class="ordo-group-inline"></div>'),
            $rows = $('<div class="ordo-group-rows"></div>'),
            $addButton = $('<button type="button" class="ordo-group-inline-add">+ Add Condition</button>'),
            sync;

        try {
            existing = JSON.parse($jsonField.val() || '[]');
        } catch (e) {
            // Any parse failure is treated the same way (start from an empty condition list,
            // shown visibly below rather than silently) - e.message surfaced for debugging.
            existing = [];
            $('<div class="ordo-group-json-error-message"></div>')
                .text('This group\'s saved conditions were corrupted and could not be loaded - starting empty. ('
                    + e.message + ')')
                .appendTo($panel);
        }
        if (!Array.isArray(existing)) {
            existing = [];
        }

        sync = function () {
            var conditions = readRows($rows);

            $jsonField.val(JSON.stringify(conditions)).trigger('change').trigger('input');
        };

        existing.forEach(function (condition) {
            appendInlineRow($rows, typeOptions, condition, sync);
        });

        $addButton.on('click', function () {
            appendInlineRow($rows, typeOptions, {type: typeOptions[0].value, params: {}}, sync);
            sync();
        });

        $panel.append($rows).append($addButton);
        $groupCell.append($panel);
    }

    /**
     * Finds every condition row currently set to type "group" and, if it doesn't already have its
     * inline panel built, builds one next to the hidden group_conditions_json field. Re-run on
     * every change to the outer Type select and after every dynamicRows add/delete, since rows
     * (and their type) can change at any time. A panel that was built before its saved JSON was
     * available (see isStaleEmptyPanel) is torn down and rebuilt - which also re-captures the
     * real textarea in sync()'s closure, where the too-early build may have closed over an empty
     * jQuery set that silently dropped every subsequent edit.
     */
    function refreshGroupRows() {
        $('[data-index="conditions"] tr.data-row').each(function () {
            var $row = $(this),
                type = $row.find('[data-index="type"] select').val(),
                $jsonField = $row.find('textarea[name*="[group_conditions_json]"]'),
                // Magento's own knockout binding sets `visible: elem.visible()` on the <td>
                // itself, not just the field div inside it - since group_conditions_json's own
                // visible is permanently false (see ordo_segment_form.xml), its <td> is always
                // display:none too, which would hide anything appended inside it, panel included.
                // group_logic's own <td> stays visible for a 'group' row, so the panel is
                // injected there instead - a sibling field's cell, not this field's own
                // (invisible) one.
                $groupCell = $row.find('[data-index="group_logic"]').closest('td');

            if (!$groupCell.length) {
                return;
            }

            if (type !== 'group') {
                $groupCell.find('.ordo-group-inline').remove();
                return;
            }

            var $existingPanel = $groupCell.find('.ordo-group-inline');

            if ($existingPanel.length) {
                if (!isStaleEmptyPanel($existingPanel, $jsonField)) {
                    return;
                }
                $existingPanel.remove();
            }

            buildInlinePanel($groupCell, $jsonField);
        });
    }

    $(document).on('change', '[data-index="conditions"] select', function () {
        // A change on any Type select (including one that just switched a row to/from "group")
        // - re-scan on a tick delay so knockout's own visible-binding toggle for
        // group_conditions_json (see ordo_segment_form.xml's switcherConfig) has already applied
        // before this looks for it. The delegate is scoped to `[data-index="conditions"] select`,
        // which only matches Magento-rendered selects carrying that ancestor - the plain
        // <select> elements this file injects into its own inline rows live inside the same
        // subtree but never trigger a spurious extra rescan beyond the harmless no-op one below,
        // since refreshGroupRows() only rebuilds a panel that isn't built yet.
        setTimeout(refreshGroupRows, 50);
    });

    $(document).on('click', '[data-index="conditions"] button[data-action="add_new_row"], [data-index="conditions"] button.action-delete', function () {
        setTimeout(refreshGroupRows, 150);
    });

    /**
     * On a fresh page load, knockout's own dynamicRows component renders the outer conditions
     * rows (and restores each row's saved "group" type) asynchronously, well after domReady! -
     * a single refreshGroupRows() call right here can easily run before any <tr class="data-row">
     * exists yet, silently building zero inline panels for rows that DO have saved group
     * conditions (a real, hard-to-reproduce-locally race - it depends purely on how long
     * dynamicRows takes to render on a given page load, no user interaction ever fires the
     * change/click delegates above to retry). A MutationObserver on the conditions grid's own
     * body catches that initial render (and any later one, e.g. after a store-view/section
     * reload) the same way the two delegates above catch user-driven changes, without polling.
     */
    var $conditionsBody = $('[data-index="conditions"] tbody');

    if ($conditionsBody.length && typeof MutationObserver !== 'undefined') {
        new MutationObserver(function () {
            refreshGroupRows();
        }).observe($conditionsBody.get(0), {childList: true, subtree: true});
    }

    refreshGroupRows();

    // Exposed purely so Test/js/segment-group-modal.test.js can exercise this module's actual
    // logic directly (readTypeOptions/renderValueField/readRows are the parts with real branching
    // - type-with-a-dedicated-field vs the 3 JSON-fallback types, non-empty vs blank values) rather
    // than only indirectly through full DOM/jQuery event simulation. No other module requires()
    // this one for its return value - require(['Ordo_Automation/js/segment-group-modal']) in
    // require_group_modal_js.phtml only ever runs it for its side effects (the $(document).on(...)
    // delegates and the initial refreshGroupRows() call above, both already wired by this point) -
    // so adding a return object here changes nothing about how the module behaves in the browser.
    return {
        readTypeOptions: readTypeOptions,
        optionCategory: optionCategory,
        appendTypeOptions: appendTypeOptions,
        renderValueField: renderValueField,
        appendInlineRow: appendInlineRow,
        readRows: readRows,
        buildInlinePanel: buildInlinePanel,
        buildGroupPanel: buildGroupPanel,
        refreshGroupRows: refreshGroupRows
    };
});
