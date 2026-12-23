/**
 * Editable Drawflow (https://github.com/jerosoler/Drawflow) canvas for the campaign edit page.
 * Nodes carry a type <select> plus labeled inputs for whatever fields that type actually has
 * (typesConfig.fields, built server-side in Block\Adminhtml\Campaign\Edit\Flow::getFieldsConfig()
 * — the same mapping ordo_campaign_form.xml's switcherConfig encodes) — no raw JSON textarea for
 * a mapped type, since someone who doesn't know what JSON is should never have to see one just
 * to fill in a tag or an amount. "Apply flow to form" reads the whole graph back out and hands
 * it to the SAME provider component the native dynamicRows form already submits through — this
 * module never talks to ordo/campaign/save itself, it only fills in provider.data.conditions/
 * actions before calling the provider's own, unmodified save().
 *
 * Also covers the rest of ROADMAP.md's "Flow canvas UX" gap: in-memory undo/redo (Ctrl/Cmd+Z,
 * Ctrl/Cmd+Shift+Z or +Y, or the toolbar buttons - see the history/pushHistory()/undo()/redo()
 * block below), per-node duplication (the ⧉ button next to delete - see duplicateNode()), and an
 * inline "Send test" button on send_email/send_sms/send_whatsapp action nodes that posts to the
 * same Controller\Adminhtml\TemplateTestSend\Send.php endpoint the standalone Template Test Send
 * page already uses (see sendInlineTest()).
 */
/**
 * Union all of one node's outgoing connections into the shared connectivity groups -
 * buildConnectivityGroups()'s own per-node work, pulled out to a top-level function (rather than
 * nested two forEach()s deep inside buildConnectivityGroups' own forEach) purely to keep the
 * function-nesting depth within Sonar's 5-level limit; no behavior change.
 *
 * @param {String} id
 * @param {Object} node
 * @param {function(String, String): void} union
 */
function unionNodeOutputConnections(id, node, union) {
    Object.keys(node.outputs || {}).forEach(function (outputKey) {
        node.outputs[outputKey].connections.forEach(function (connection) {
            union(id, connection.node);
        });
    });
}

/**
 * Every node id whose connectivity group root differs from the primary (first trigger's) root -
 * validateFlow()'s own disconnected-chain check, pulled out to a top-level function for the same
 * nesting-depth reason as unionNodeOutputConnections() above.
 *
 * @param {Object} exported
 * @param {{find: function(String): String}} groups
 * @param {String} primaryRoot
 * @return {String[]}
 */
function findDisconnectedNodeIds(exported, groups, primaryRoot) {
    return Object.keys(exported).filter(function (id) {
        return groups.find(id) !== primaryRoot;
    });
}

/**
 * Normalizes one raw variant entry (from a split action's own `params.variants`, or a freshly
 * added blank one) into the shape the variant editor widget always works with - pulled out to a
 * top-level pure function (no jQuery/DOM) so it's independently testable, same reasoning as
 * unionNodeOutputConnections()/findDisconnectedNodeIds() above.
 *
 * @param {Object} raw
 * @return {{key: String, weight: Number, actions: Array<{type: String, params: Object}>}}
 */
function cloneSplitVariant(raw) {
    var source = raw && typeof raw === 'object' ? raw : {};

    return {
        key: typeof source.key === 'string' ? source.key : '',
        weight: typeof source.weight === 'number' ? source.weight : 0,
        actions: Array.isArray(source.actions) ? source.actions.map(cloneSplitVariantAction) : []
    };
}

/**
 * @param {Object} raw
 * @return {{type: String, params: Object}}
 */
function cloneSplitVariantAction(raw) {
    var source = raw && typeof raw === 'object' ? raw : {};

    return {
        type: typeof source.type === 'string' ? source.type : '',
        params: source.params && typeof source.params === 'object' ? source.params : {}
    };
}

/**
 * <option> markup for a variant's own nested action-type <select> - every real action type
 * except 'split' itself (a split inside a split isn't supported - CampaignDispatcher::runSplit()
 * builds its variant actions as synthetic, non-persisted rows with no entity_id of their own, so
 * there's nothing a nested split could key its own variant assignment off).
 *
 * @param {Array<String>} actionTypes
 * @param {Object<String, String>} actionLabels
 * @param {String} selectedType
 * @param {function(String): String} escapeHtmlFn
 * @return {String}
 */
function buildSplitVariantActionTypeOptionsHtml(actionTypes, actionLabels, selectedType, escapeHtmlFn) {
    return (actionTypes || [])
        .filter(function (type) {
            return type !== 'split';
        })
        .map(function (type) {
            var selectedAttr = type === selectedType ? ' selected="selected"' : '';
            return '<option value="' + type + '"' + selectedAttr + '>' +
                escapeHtmlFn(actionLabels[type] || type) + '</option>';
        })
        .join('');
}

/**
 * Whether one palette item (its visible label text and its data-flow-type) matches a search
 * query - case-insensitive substring match against either, since a merchant might type either
 * the human label ("Order total at least") or remember the raw type ("order_total_gte"). A
 * blank/whitespace-only query matches everything (the "no filter active" state).
 *
 * @param {String} label
 * @param {String} type
 * @param {String} query
 * @return {Boolean}
 */
function paletteItemMatchesQuery(label, type, query) {
    var trimmed = (query || '').trim().toLowerCase();

    if (trimmed === '') {
        return true;
    }

    return (label || '').toLowerCase().includes(trimmed)
        || (type || '').toLowerCase().includes(trimmed);
}

/**
 * The action types an inline "Send test" button on a Flow canvas action node can test-send
 * through - the same three channels Controller\Adminhtml\TemplateTestSend\Send.php supports
 * (push excluded there too - see that controller's own docblock: there's no "address" a push
 * notification could test-send to). Maps a node's own action type to the `channel` param that
 * controller expects.
 *
 * @param {String} actionType
 * @return {String|null}
 */
function testSendChannelForActionType(actionType) {
    var channels = { send_email: 'email', send_sms: 'sms', send_whatsapp: 'whatsapp' };

    return channels[actionType] || null;
}

/**
 * Builds the POST body for one inline test-send, from a node's own current field values -
 * mirrors exactly what Controller\Adminhtml\TemplateTestSend\Send.php reads per channel
 * (see its sendTestEmail()/sendTestSms()/sendTestWhatsApp()). Pulled out as a pure function (no
 * DOM/fetch) so the channel-to-payload-shape mapping is independently testable, same reasoning
 * as paletteItemMatchesQuery() above.
 *
 * @param {String} channel 'email' | 'sms' | 'whatsapp'
 * @param {String} to
 * @param {Object<String, String>} fieldValues node's own data-field values, e.g. {message: '...'}
 *   or {template_id: '...', params: '...'}
 * @return {Object<String, String>}
 */
function buildTestSendPayload(channel, to, fieldValues) {
    var payload = { channel: channel, to: to };

    if (channel === 'whatsapp') {
        payload.template_id = fieldValues.template_id || '';
        payload.params = fieldValues.params || '';
    } else {
        payload.message = fieldValues.message || '';
    }

    return payload;
}

/**
 * Applies one buildChain() node's `fields` onto its own data-field inputs - pulled out of
 * buildChain()'s per-node forEach() (itself inside window.ordoFlowTestHook's own function, inside
 * the build() IIFE) purely to keep that callback's nesting depth within the linter's limit, same
 * reasoning as unionNodeOutputConnections()/findDisconnectedNodeIds() above; no behavior change.
 *
 * @param {jQuery} $node
 * @param {Object<String, String>} fields
 */
function applyBuildChainNodeFields($node, fields) {
    Object.keys(fields || {}).forEach(function (fieldName) {
        $node.find('[data-field="' + fieldName + '"]').val(fields[fieldName]).trigger('change');
    });
}

/**
 * Fans every pending trigger id into nodeId (output_1 -> input_1 on each) - pulled out of
 * buildChain()'s per-node forEach() for the same nesting-depth reason as
 * applyBuildChainNodeFields() above; no behavior change.
 *
 * @param {Object} editor Drawflow instance
 * @param {Array<String>} pendingTriggerIds
 * @param {String} nodeId
 */
function connectPendingTriggers(editor, pendingTriggerIds, nodeId) {
    pendingTriggerIds.forEach(function (triggerId) {
        editor.addConnection(triggerId, nodeId, 'output_1', 'input_1');
    });
}

/**
 * Toggles a single palette item's visibility per the search query and reports whether it
 * matched - pulled out of the palette-search group $.each() for the same nesting-depth reason
 * as connectPendingTriggers() above; no behavior change.
 *
 * @param {jQuery} $item
 * @param {String} query
 * @return {Boolean} true if this item matches (and was shown)
 */
function applyPaletteItemSearch($item, query) {
    var matches = paletteItemMatchesQuery($item.text(), $item.attr('data-flow-type'), query);

    $item.toggle(matches);

    return matches;
}

/**
 * Filters one palette group's items by the search query and shows/hides the group itself based
 * on whether any item still matches - pulled out of the palette-search input handler for the
 * same nesting-depth reason as connectPendingTriggers() above; no behavior change.
 *
 * $ is passed in explicitly (not read from the enclosing scope) because this function, like
 * every other top-level helper in this file, sits OUTSIDE the define(['jquery'], ...) module
 * closure below - it has no jQuery binding of its own. Confirmed via a real browser: typing in
 * the palette search box threw "TypeError: $ is not a function" from inside the .each()
 * callback below every single time, since nothing here ever falls back to a global $.
 *
 * @param {jQuery} $ the jQuery instance from the caller's own module scope
 * @param {jQuery} $group
 * @param {String} query
 * @param {Boolean} hasQuery
 */
function applyPaletteGroupSearch($, $group, query, hasQuery) {
    var groupHasMatch = false;

    $group.find('.ordo-flow-palette-item').each(function () {
        groupHasMatch = applyPaletteItemSearch($(this), query) || groupHasMatch;
    });

    if (hasQuery) {
        $group.prop('open', groupHasMatch).toggle(groupHasMatch);
    } else {
        $group.show();
    }
}

/**
 * $('<div>').text(raw).html() (this function's own previous implementation, and still the
 * pattern several call sites below used inline instead of calling this) only escapes
 * `<`/`>`/`&` - exactly what's needed for plain element CONTENT, but NOT `"`, which every
 * caller embedding the result into a double-quoted HTML attribute (most of them) also needs.
 * That gap stayed invisible as long as every escaped value was ordinary text unlikely to
 * contain a literal `"` - until the tag_multiselect field type (below) started escaping
 * JSON.stringify() output for a `value="..."` attribute, which always contains one: the
 * unescaped `"` right after the opening `[` closed the attribute early, truncating the
 * browser's parsed value to just `[` (caught by AdminCreateCampaignWithConditionsAndActionsTest
 * on reload - a `"`-free tag like "vip" doesn't need the embedded quote to reproduce this;
 * JSON.stringify's own surrounding quotes around the array are enough on their own).
 *
 * @param {String} raw
 * @return {String}
 */
function escapeHtml(raw) {
    return String(raw)
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll('\'', '&#39;');
}

/**
 * Server-side cap per list in a condition group (Model\Condition\GroupRowNormalizer::
 * MAX_CONDITIONS_PER_LIST) - the group editor disables "+ Add condition" at this count instead
 * of letting the admin add rows the save would silently drop.
 */
var MAX_GROUP_CONDITIONS = 10;

/**
 * Normalizes a saved condition group's params ({logic, conditions}, a nested group item's own
 * params being the same shape) into a fresh in-memory model the group editor can mutate freely -
 * malformed items are dropped, same as GroupWalker does at evaluation time.
 *
 * @param {*} raw
 * @return {{logic: String, conditions: Array<{type: String, params: Object}>}}
 */
function cloneGroupParams(raw) {
    var conditions = Array.isArray(raw?.conditions) ? raw.conditions : [];

    return {
        logic: raw?.logic === 'any' ? 'any' : 'all',
        conditions: conditions.filter(function (item) {
            return Boolean(item) && typeof item.type === 'string' && item.type !== '';
        }).map(cloneGroupItem)
    };
}

/**
 * @param {{type: String, params: *}} item
 * @return {{type: String, params: Object}}
 */
function cloneGroupItem(item) {
    var params = item.params;

    if (item.type === 'group') {
        return { type: 'group', params: cloneGroupParams(params) };
    }

    return {
        type: item.type,
        params: params && typeof params === 'object' && !Array.isArray(params) ? structuredClone(params) : {}
    };
}

/**
 * The in-memory group items as the row shape Model\Condition\GroupRowNormalizer reads - the same
 * shape the segment form posts, so both save paths share one normalizer: a nested group becomes
 * {type: 'group', group_logic, group_conditions_json}.
 *
 * @param {Array<{type: String, params: Object}>} items
 * @return {Array<Object>}
 */
function groupItemsToPosted(items) {
    return items.map(function (item) {
        if (item.type === 'group') {
            return {
                type: 'group',
                group_logic: item.params.logic,
                group_conditions_json: JSON.stringify(groupItemsToPosted(item.params.conditions))
            };
        }

        return { type: item.type, params: item.params };
    });
}

/**
 * The inverse of groupItemsToPosted(): turns a posted group_conditions_json list back into the
 * in-memory {type, params} items renderConditionGroupEditor() pre-fills from.
 *
 * @param {Array<Object>} items
 * @return {Array<{type: String, params: Object}>}
 */
function postedGroupItemsToParams(items) {
    return (Array.isArray(items) ? items : []).map(function (item) {
        if (item?.type === 'group') {
            return { type: 'group', params: postedGroupToParams(item.group_logic, item.group_conditions_json) };
        }

        return { type: item?.type, params: item?.params };
    });
}

/**
 * @param {String} logic
 * @param {String} conditionsJson
 * @return {{logic: String, conditions: Array}}
 */
function postedGroupToParams(logic, conditionsJson) {
    var items;

    try {
        items = JSON.parse(conditionsJson || '[]');
    } catch (e) {
        items = [];
    }

    return { logic: logic === 'any' ? 'any' : 'all', conditions: postedGroupItemsToParams(items) };
}

/**
 * A node's current field values (each `[data-field]` value, as collectNodeFields() reads them
 * for Apply) turned back into the params shape renderFields() pre-fills a node from - so an
 * undo/redo snapshot can carry what the admin typed, not just the node's page-load params.
 * Returns null when the values can't be turned back into params (an invalid JSON textarea):
 * the caller then keeps the node's previous params rather than guessing.
 *
 * @param {Boolean} isGroup the node is a condition 'group'
 * @param {Array<{name: String, type: String}>} descriptors the type's field descriptors
 * @param {Object<String, String>} values
 * @return {Object|null}
 */
function nodeFieldValuesToParams(isGroup, descriptors, values) {
    var params = {};

    if (isGroup) {
        return postedGroupToParams(values.group_logic, values.group_conditions_json);
    }

    if (Object.hasOwn(values, 'params_json')) {
        try {
            params = JSON.parse(values.params_json || '{}');
        } catch (e) {
            return null;
        }
        return params && typeof params === 'object' && !Array.isArray(params) ? params : null;
    }

    descriptors.forEach(function (field) {
        var value = values[field.name];

        if (field.type === 'tag_multiselect' || field.type === 'variant_list') {
            try {
                value = JSON.parse(value || '[]');
            } catch (e) {
                value = [];
            }
        }
        params[field.name] = value ?? '';
    });

    return params;
}

/**
 * Node ids in wiring order: a node comes after every node wired into it (a topological order of
 * Drawflow's exported graph), ties broken by canvas DOM order. Actions are saved, and run, in
 * this order - DOM order alone is creation order, so an action added later but wired earlier in
 * the chain used to be saved (and run, and reloaded) after the ones wired after it. Nodes on a
 * cycle, which validateFlow() doesn't stop, keep their DOM order after the rest.
 *
 * @param {Object} exportedData Drawflow's export().drawflow.<module>.data
 * @param {Array<String>} domOrderIds
 * @return {Array<String>}
 */
function orderNodeIdsByWiring(exportedData, domOrderIds) {
    var indegree = {},
        ordered = [],
        ready;

    domOrderIds.forEach(function (id) {
        indegree[id] = 0;
    });
    domOrderIds.forEach(function (id) {
        forEachOutgoingNodeId(exportedData[id], function (targetId) {
            // A connection to a node that isn't on the canvas (see validateFlow()'s same guard)
            // is ignored.
            if (indegree[targetId] !== undefined) {
                indegree[targetId] += 1;
            }
        });
    });

    ready = domOrderIds.filter(function (id) {
        return indegree[id] === 0;
    });
    while (ready.length) {
        var id = ready.shift();

        ordered.push(id);
        forEachOutgoingNodeId(exportedData[id], function (targetId) {
            indegree[targetId] -= 1;
            if (indegree[targetId] === 0) {
                ready.push(targetId);
                ready.sort(function (a, b) {
                    return domOrderIds.indexOf(a) - domOrderIds.indexOf(b);
                });
            }
        });
    }

    return ordered.concat(domOrderIds.filter(function (id) {
        return !ordered.includes(id);
    }));
}

/**
 * @param {Element} element An element inside a Drawflow node
 * @return {String}
 */
function nodeIdOf(element) {
    return element.closest('.drawflow-node').id.replace(/^node-/, '');
}

/**
 * @param {Object} node One node of Drawflow's exported data
 * @param {function(String)} callback
 */
function forEachOutgoingNodeId(node, callback) {
    Object.keys(node.outputs).forEach(function (key) {
        node.outputs[key].connections.forEach(function (connection) {
            callback(String(connection.node));
        });
    });
}

/**
 * Whether a posted group_conditions_json value has an empty list anywhere in its tree. An empty
 * group never matches (GroupWalker's emptyGroupValue() is false for dispatch), so saving one
 * would silently stop the campaign from ever firing - validateFlow() blocks it instead.
 *
 * @param {String} json
 * @return {Boolean}
 */
function postedGroupHasEmptyList(json) {
    var items;

    try {
        items = JSON.parse(json || '[]');
    } catch (e) {
        return true;
    }
    if (!Array.isArray(items) || !items.length) {
        return true;
    }

    return items.some(function (item) {
        return item?.type === 'group' && postedGroupHasEmptyList(item.group_conditions_json);
    });
}

/**
 * <option> markup for a field descriptor carrying an "options" map, with a leading empty
 * placeholder option. Shared by renderFields() (top-level nodes) and the condition group editor.
 *
 * @param {Object} field
 * @param {*} value
 * @param {String} placeholder already translated
 * @return {String}
 */
function buildFieldSelectOptionsHtml(field, value, placeholder) {
    var html = '<option value="">' + escapeHtml(placeholder) + '</option>';

    Object.keys(field.options).forEach(function (optionValue) {
        var selectedAttr = String(value) === String(optionValue) ? ' selected="selected"' : '';

        html += '<option value="' + escapeHtml(optionValue) + '"' + selectedAttr + '>' +
            escapeHtml(field.options[optionValue]) + '</option>';
    });

    return html;
}

/**
 * Hoisted alongside escapeHtml() above, not declared inside the define() factory below - it
 * closes over nothing from that scope (just window.BASE_URL/fetch/encodeURIComponent), so
 * nesting it inside the factory bought nothing but depth.
 *
 * @param {String} term
 * @return {Promise<Array<String>>}
 */
function searchTags(term) {
    var searchUrl = (window.BASE_URL || '') + 'tag/search';

    return fetch(searchUrl + '?term=' + encodeURIComponent(term), {credentials: 'same-origin'})
        .then(function (response) {
            return response.ok ? response.json() : {items: []};
        })
        .then(function (data) {
            return (data?.items || []).map(function (item) {
                return item.tag;
            });
        })
        .catch(function () {
            return [];
        });
}

/**
 * @param {Object} typesConfig
 * @param {String} selected
 * @return {String}
 */
function buildGroupTypeOptionsHtml(typesConfig, selected) {
    var labels = typesConfig.labels?.condition || {};

    return (typesConfig.conditions || []).map(function (type) {
        var selectedAttr = type === selected ? ' selected="selected"' : '';

        return '<option value="' + escapeHtml(type) + '"' + selectedAttr + '>' +
            escapeHtml(labels[type] || type) + '</option>';
    }).join('');
}

/**
 * Ids of the canvas's condition-group nodes that hold no conditions - an empty group never
 * matches at dispatch, so validateFlow() refuses to apply a flow containing one.
 *
 * @param {jQuery} $ jQuery (passed in: this helper sits outside the AMD factory)
 * @param {HTMLElement} container the Drawflow canvas
 * @return {String[]} Drawflow node ids, without the "node-" prefix
 */
function findEmptyConditionGroupNodeIds($, container) {
    var ids = [];

    $(container).find('[data-kind="condition"]').each(function () {
        var $node = $(this);

        if ($node.find('.ordo-flow-type-select').val() === 'group' &&
            postedGroupHasEmptyList($node.find('[data-field="group_conditions_json"]').val())) {
            ids.push($node.closest('.drawflow-node').attr('id').replace(/^node-/, ''));
        }
    });

    return ids;
}

/**
 * Ids of the nodes with a start date the server can't read (Model\Campaign\TriggerStartDate). An
 * empty date is fine here.
 *
 * @param {jQuery} $ jQuery (passed in: this helper sits outside the AMD factory)
 * @param {HTMLElement} container the Drawflow canvas
 * @return {String[]} Drawflow node ids, without the "node-" prefix
 */
function findBadStartDateNodeIds($, container) {
    var ids = [];

    $(container).find('[data-field="scheduled_at"]').each(function () {
        var typed = $(this).val().trim(),
            readable = /^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}(?::\d{2})?))?$/.exec(typed),
            date = readable && new Date(readable[1] + 'T' + (readable[2] || '00:00') + 'Z');

        // The last check catches days that don't exist: February 30 becomes March 2.
        if (typed && (!date || isNaN(date) || date.toISOString().slice(0, 10) !== readable[1])) {
            ids.push($(this).closest('.drawflow-node').attr('id').replace(/^node-/, ''));
        }
    });

    return ids;
}

define([
    'jquery',
    'uiRegistry',
    'drawflow',
    'Ordo_Automation/js/tag-chip-editor',
    'Ordo_Automation/js/choice-select',
    'mage/translate',
    'domReady!'
], function ($, registry, Drawflow, tagChipEditor, choiceSelect) {
    'use strict';

    var $t = $.mage.__,
        MENU_TITLES = {
            trigger: $t('Choose a trigger'),
            condition: $t('Choose a condition'),
            action: $t('Choose an action')
        };

    /**
     * @param {jQuery} $select a type select already in its place
     * @param {String} kind
     * @param {Object} typesConfig
     */
    function offerMenu($select, kind, typesConfig) {
        choiceSelect($select, {
            title: MENU_TITLES[kind],
            search: $t('Search'),
            close: $t('Close'),
            nothingFound: $t('Nothing found.'),
            groups: typesConfig.menus?.[kind] || []
        });
    }

    /**
     * One variant's own action row inside the variant editor widget - a type <select> (every
     * real action type except 'split') plus a JSON textarea for that action's params.
     * Deliberately the "advanced JSON" shape (not the full per-type dedicated-field rendering
     * renderFields() itself gives top-level condition/action nodes) - reusing that here would
     * mean these nested inputs also carry `data-field` attributes, which collectNodeFields()'s
     * `$node.find('[data-field]')` (a DEEP descendant search) would then incorrectly fold into
     * the SPLIT action's own row alongside its real fields. Keeping nested-action state out of
     * `[data-field]` entirely and only ever serializing it into the split's own single hidden
     * `data-field="variants"` input (see renderVariantEditor() below) avoids that collision by
     * construction.
     *
     * Module-level (a sibling of initCampaignFlowEditor, not nested inside it) rather than a
     * closure over a live `typesConfig` - takes it as an explicit parameter instead, same
     * reasoning as buildSplitVariantActionTypeOptionsHtml() above: independently testable
     * without needing a real Drawflow instance (initCampaignFlowEditor()'s own body constructs
     * one for real, which Test/js/support's stub Drawflow can't stand in for).
     *
     * @param {Object} action {type, params}
     * @param {Object} typesConfig
     * @param {function(): void} onChange
     * @param {function(): void} onRemove
     * @return {jQuery}
     */
    function renderVariantActionRow(action, typesConfig, onChange, onRemove) {
        var $typeSelect = $('<select class="ordo-flow-variant-action-type"></select>')
                .html(buildSplitVariantActionTypeOptionsHtml(
                    typesConfig.actions,
                    typesConfig.labels.action || {},
                    action.type,
                    escapeHtml
                ))
                .on('change', function () {
                    action.type = $(this).val();
                    onChange();
                }),
            $paramsTextarea = $('<textarea class="ordo-flow-variant-action-params" placeholder="' +
                escapeHtml($t('Params (JSON)')) + '"></textarea>')
                .val(Object.keys(action.params).length ? JSON.stringify(action.params) : '')
                .on('input', function () {
                    var raw = $(this).val().trim();
                    try {
                        // Only a successfully-parsed object replaces the in-memory params -
                        // invalid/mid-edit JSON is left as whatever it last validly was, rather
                        // than corrupting the model collectRows()/save() reads from.
                        action.params = raw ? JSON.parse(raw) : {};
                    } catch (e) {
                        return;
                    }
                    onChange();
                }),
            $removeButton = $('<button type="button" class="ordo-flow-variant-action-remove" title="' +
                escapeHtml($t('Remove action')) + '" aria-label="' + escapeHtml($t('Remove action')) + '">&times;</button>')
                .on('click', onRemove),
            $row = $('<div class="ordo-flow-variant-action-row"></div>')
                .append($typeSelect, $paramsTextarea, $removeButton);

        offerMenu($typeSelect, 'action', typesConfig);

        return $row;
    }

    /**
     * One variant block: key/weight inputs, its own action list, and "add action"/"remove
     * variant" controls. Module-level for the same reason as renderVariantActionRow() above.
     *
     * @param {Object} variant {key, weight, actions}
     * @param {Object} typesConfig
     * @param {function(): void} onChange re-serializes the whole editor's hidden input
     * @param {function(): void} onRemove re-renders the whole editor after this variant is
     *   spliced out of the parent `variants` array
     * @return {jQuery}
     */
    function renderVariantBlock(variant, typesConfig, onChange, onRemove) {
        var $keyInput = $('<input type="text" class="ordo-flow-variant-key" placeholder="' +
                escapeHtml($t('Variant key, e.g. a')) + '">')
                .val(variant.key)
                .on('input', function () {
                    variant.key = $(this).val();
                    onChange();
                }),
            $weightInput = $('<input type="number" min="0" class="ordo-flow-variant-weight" placeholder="' +
                escapeHtml($t('Weight')) + '">')
                .val(variant.weight)
                .on('input', function () {
                    variant.weight = Number($(this).val()) || 0;
                    onChange();
                }),
            $removeVariantButton = $(
                '<button type="button" class="ordo-flow-variant-remove">' + escapeHtml($t('Remove variant')) + '</button>'
            ).on('click', onRemove),
            $actionsList = $('<div class="ordo-flow-variant-actions"></div>'),
            $addActionButton = $(
                '<button type="button" class="ordo-flow-variant-action-add">' + escapeHtml($t('+ Add action')) + '</button>'
            );

        function renderActions() {
            $actionsList.empty();
            variant.actions.forEach(function (action, actionIndex) {
                $actionsList.append(renderVariantActionRow(action, typesConfig, onChange, function () {
                    variant.actions.splice(actionIndex, 1);
                    onChange();
                    renderActions();
                }));
            });
        }

        renderActions();
        $addActionButton.on('click', function () {
            variant.actions.push({ type: (typesConfig.actions || []).find(function (t) {
                return t !== 'split';
            }) || '', params: {} });
            onChange();
            renderActions();
        });

        return $('<div class="ordo-flow-variant-block"></div>').append(
            $('<div class="ordo-flow-variant-head"></div>').append(
                '<label>' + escapeHtml($t('Key')) + '</label>', $keyInput,
                '<label>' + escapeHtml($t('Weight')) + '</label>', $weightInput,
                $removeVariantButton
            ),
            $actionsList,
            $addActionButton
        );
    }

    /**
     * One labeled dedicated field of a leaf condition inside a condition group - the same field
     * descriptors renderFields() uses for a top-level node (typesConfig.fields.condition), but its
     * inputs deliberately carry NO data-field attribute: collectNodeFields() reads every
     * [data-field] inside the node, so nested values travel only through the group's own two
     * hidden inputs (same reasoning as the split variant editor above).
     *
     * @param {Object} field descriptor {name, label, type?, options?, notice?}
     * @param {{type: String, params: Object}} item mutated in place
     * @param {function(): void} onChange
     * @return {jQuery}
     */
    function renderGroupLeafField(field, item, onChange) {
        var $field = $('<div class="ordo-flow-group-field"></div>'),
            value = item.params[field.name],
            $input,
            $hidden;

        $('<label class="ordo-flow-field-label"></label>').text(field.label).appendTo($field);

        if (field.type === 'tag_multiselect') {
            $hidden = $('<input type="hidden">').val(JSON.stringify(Array.isArray(value) ? value : []));
            $hidden.on('change', function () {
                try {
                    item.params[field.name] = JSON.parse($hidden.val() || '[]');
                } catch (e) {
                    item.params[field.name] = [];
                }
                onChange();
            });
            $field.append($('<div class="ordo-flow-tag-editor"></div>'), $hidden);
            tagChipEditor.mount($field.find('.ordo-flow-tag-editor'), Array.isArray(value) ? value : [], $hidden, searchTags);

            return $field;
        }

        if (field.options && Object.keys(field.options).length) {
            $input = $('<select class="ordo-flow-group-input"></select>')
                .html(buildFieldSelectOptionsHtml(field, value ?? '', $t('-- Please Select --')));
        } else {
            $input = $('<input type="text" class="ordo-flow-group-input">').val(value ?? '');
        }
        $input.attr('data-group-field', field.name).on('change input', function () {
            var newValue = String($(this).val()).trim();

            // Same rule as ParamFieldsNormalizer::normalizeRowParams(): a blank field is
            // simply absent from params, not stored as an empty string.
            if (newValue === '') {
                delete item.params[field.name];
            } else {
                item.params[field.name] = newValue;
            }
            onChange();
        });
        $field.append($input);

        if (field.notice) {
            $('<span class="ordo-flow-field-notice"></span>').text(field.notice).appendTo($field);
        }

        return $field;
    }

    /**
     * A leaf condition's value area inside a group: its dedicated fields, or - for a type with
     * none - a params JSON textarea, the same fallback a top-level node gets.
     *
     * @param {jQuery} $wrap
     * @param {{type: String, params: Object}} item
     * @param {Object} typesConfig
     * @param {function(): void} onChange
     */
    function renderGroupLeafFields($wrap, item, typesConfig, onChange) {
        var descriptors = typesConfig.fields?.condition?.[item.type] || [];

        if (!descriptors.length) {
            $('<textarea class="ordo-flow-group-params"></textarea>')
                .attr('placeholder', $t('Params (JSON)'))
                .val(Object.keys(item.params).length ? JSON.stringify(item.params) : '')
                .on('input', function () {
                    var raw = $(this).val().trim();

                    try {
                        // Only valid JSON replaces the params - mid-edit text keeps the last
                        // valid value, same as the split variant editor's own params textarea.
                        item.params = raw ? JSON.parse(raw) : {};
                    } catch (e) {
                        return;
                    }
                    onChange();
                })
                .appendTo($wrap);

            return;
        }

        descriptors.forEach(function (field) {
            $wrap.append(renderGroupLeafField(field, item, onChange));
        });
    }

    /**
     * One condition row inside a group: type select, remove button, and its value area - for a
     * nested 'group' row, a further group panel (nesting is arbitrarily deep, see
     * docs/adr/0095-arbitrarily-deep-condition-groups.md).
     *
     * @param {{type: String, params: Object}} item
     * @param {Object} typesConfig
     * @param {function(): void} onChange
     * @param {function(): void} onRemove
     * @return {jQuery}
     */
    function renderGroupRow(item, typesConfig, onChange, onRemove) {
        var $value = $('<div class="ordo-flow-group-value"></div>'),
            $type = $('<select class="ordo-flow-group-type"></select>')
                .html(buildGroupTypeOptionsHtml(typesConfig, item.type)),
            $remove = $('<button type="button" class="ordo-flow-group-row-remove">&times;</button>')
                .attr({ title: $t('Remove condition'), 'aria-label': $t('Remove condition') })
                .on('click', onRemove),
            $head = $('<div class="ordo-flow-group-row-head"></div>').append($type, $remove);

        function renderValue() {
            $value.empty();
            if (item.type === 'group') {
                $value.append(renderGroupPanel(item.params, typesConfig, onChange));
            } else {
                renderGroupLeafFields($value, item, typesConfig, onChange);
            }
        }

        $type.on('change', function () {
            item.type = $(this).val();
            item.params = item.type === 'group' ? { logic: 'all', conditions: [] } : {};
            renderValue();
            onChange();
        });
        renderValue();

        offerMenu($type, 'condition', typesConfig);

        return $('<div class="ordo-flow-group-row"></div>').append($head, $value);
    }

    /**
     * One group's own "Group matches" AND/OR select, its rows, and "+ Add condition". The group
     * object is mutated in place; onChange re-serializes the whole tree (see
     * renderConditionGroupEditor()).
     *
     * @param {{logic: String, conditions: Array}} group
     * @param {Object} typesConfig
     * @param {function(): void} onChange
     * @return {jQuery}
     */
    function renderGroupPanel(group, typesConfig, onChange) {
        var $rows = $('<div class="ordo-flow-group-rows"></div>'),
            $logic = $('<select class="ordo-flow-group-logic"></select>')
                .append(
                    $('<option value="all"></option>').text($t('All conditions (AND)')),
                    $('<option value="any"></option>').text($t('Any condition (OR)'))
                )
                .val(group.logic)
                .on('change', function () {
                    group.logic = $(this).val() === 'any' ? 'any' : 'all';
                    onChange();
                }),
            $add = $('<button type="button" class="ordo-flow-group-add"></button>').text($t('+ Add condition'));

        function renderRows() {
            $rows.empty();
            group.conditions.forEach(function (item, index) {
                $rows.append(renderGroupRow(item, typesConfig, onChange, function () {
                    group.conditions.splice(index, 1);
                    renderRows();
                    onChange();
                }));
            });
            $add.prop('disabled', group.conditions.length >= MAX_GROUP_CONDITIONS);
        }

        $add.on('click', function () {
            var firstLeafType = (typesConfig.conditions || []).find(function (type) {
                return type !== 'group';
            }) || '';

            group.conditions.push({ type: firstLeafType, params: {} });
            renderRows();
            onChange();
        });
        renderRows();

        return $('<div class="ordo-flow-group-panel"></div>').append(
            $('<label class="ordo-flow-field-label"></label>').text($t('Group matches')),
            $logic,
            $rows,
            $add
        );
    }

    /**
     * The whole body of a 'group' condition node: an in-memory {logic, conditions} model as the
     * single source of truth, serialized on every change into the node's only two [data-field]
     * inputs - group_logic and group_conditions_json, the row shape
     * Model\Campaign\CampaignSaveProcessor hands to Model\Condition\GroupRowNormalizer. Exposed on
     * the exported function for Test/js/campaign-flow-editor.test.js, same as
     * renderVariantEditor() below.
     *
     * Known limitation, same as the split variant editor: undo/redo and node duplication restore
     * the group from what was last saved, not from unsaved edits inside it.
     *
     * @param {jQuery} $container
     * @param {*} initialParams a saved group's params ({logic, conditions}) or {} for a new node
     * @param {Object} typesConfig
     * @return {{logic: String, conditions: Array}} the live model
     */
    function renderConditionGroupEditor($container, initialParams, typesConfig) {
        var group = cloneGroupParams(initialParams),
            $logicHidden = $('<input type="hidden" class="ordo-flow-field-input" data-field="group_logic">'),
            $conditionsHidden = $('<input type="hidden" class="ordo-flow-field-input" data-field="group_conditions_json">');

        function sync() {
            $logicHidden.val(group.logic);
            // The change event feeds the canvas's own debounced undo-history listener, which
            // watches .ordo-flow-field-input - nested inputs above deliberately don't carry it.
            $conditionsHidden.val(JSON.stringify(groupItemsToPosted(group.conditions))).trigger('change');
        }

        $container.empty().append(renderGroupPanel(group, typesConfig, sync), $logicHidden, $conditionsHidden);
        sync();

        return group;
    }

    /**
     * The whole widget for a `variant_list`-type field (currently only the `split` action's own
     * `variants` field) - keeps an in-memory `variants` array as the single source of truth,
     * re-rendered on every structural change (add/remove variant or action), and serializes into
     * one hidden `data-field="<fieldName>"` input on every change so collectRows() picks it up
     * exactly like any other field, no different handling needed there. Module-level for the
     * same reason as renderVariantActionRow()/renderVariantBlock() above - exposed on the
     * exported function (see the bottom of this file) so Test/js/campaign-flow-editor.test.js
     * can drive the whole interactive widget against a real jsdom container without needing a
     * working Drawflow instance.
     *
     * @param {jQuery} $container
     * @param {String} fieldName
     * @param {Array} initialVariants
     * @param {Object} typesConfig
     */
    function renderVariantEditor($container, fieldName, initialVariants, typesConfig) {
        var variants = (Array.isArray(initialVariants) ? initialVariants : []).map(cloneSplitVariant),
            $hidden = $('<input type="hidden" class="ordo-flow-field-input" data-field="' + fieldName + '">'),
            $items = $('<div class="ordo-flow-variant-items"></div>'),
            $addVariantButton = $(
                '<button type="button" class="ordo-flow-variant-add">' + escapeHtml($t('+ Add variant')) + '</button>'
            );

        function sync() {
            $hidden.val(JSON.stringify(variants));
        }

        function renderAll() {
            $items.empty();
            variants.forEach(function (variant, variantIndex) {
                $items.append(renderVariantBlock(variant, typesConfig, sync, function () {
                    variants.splice(variantIndex, 1);
                    sync();
                    renderAll();
                }));
            });
            sync();
        }

        $addVariantButton.on('click', function () {
            variants.push({ key: '', weight: 0, actions: [] });
            renderAll();
        });

        $container.empty().append($hidden, $items, $addVariantButton);
        renderAll();
    }

    /**
     * @param {HTMLElement} container
     * @param {Object} flowData
     * @param {String} formProviderName
     * @param {Object} typesConfig
     */
    var initCampaignFlowEditor = function initCampaignFlowEditor(container, flowData, formProviderName, typesConfig) {
        (function build() {
            var editor = new Drawflow(container);

            editor.reroute = true;
            // Drawflow's default curvature (0.5) offsets each connection's bezier control
            // points by a fixed proportion of the horizontal distance between nodes -  at
            // normal spacing this looks fine, but when two nodes are placed close together
            // (a small campaign with little room to spread out) the same proportion still
            // pushes the control points out just as far, producing a large looping S-curve
            // instead of a clean short line. Reported directly as looking bad in that case.
            // A smaller curvature keeps the same gentle curve at normal spacing while staying
            // tight at short distances.
            editor.curvature = 0.26;
            editor.reroute_curvature = 0.26;
            editor.reroute_curvature_start_end = 0.26;
            editor.editor_mode = 'edit';
            editor.start();

            // Drawflow's connection paths have no direction indicator of their own — one shared
            // <marker> covers every connection via CSS `marker-end: url(#ordo-flow-arrowhead)`
            // (see flow.css), so this only needs to exist once in the document, not per edge.
            (function injectArrowheadMarker() {
                var svgNs = 'http://www.w3.org/2000/svg',
                    svg = document.createElementNS(svgNs, 'svg'),
                    marker = document.createElementNS(svgNs, 'marker'),
                    path = document.createElementNS(svgNs, 'path');

                svg.setAttribute('width', '0');
                svg.setAttribute('height', '0');
                svg.style.position = 'absolute';

                marker.setAttribute('id', 'ordo-flow-arrowhead');
                marker.setAttribute('viewBox', '0 0 10 10');
                marker.setAttribute('refX', '8');
                marker.setAttribute('refY', '5');
                // Absolute pixel size, not a multiple of the path's own stroke-width (the
                // default markerUnits) - Drawflow's connection paths don't set a consistent
                // stroke-width, so the marker was rendering at wildly different, tiny sizes
                // depending on the connection, which looked like a detached, misplaced arrow
                // rather than one cleanly capping the line.
                //
                // Reported directly: at the original 10x10 size in flow.css's own grey
                // (#8493a0), the arrowhead was essentially invisible against the 3px-wide,
                // brighter magenta connection line (.ordo-flow-canvas .connection .main-path) -
                // readable at 100% browser zoom if you looked closely, but gone entirely once
                // shrunk into a screenshot. 16x16 and the same magenta as the line it caps reads
                // clearly at both sizes.
                marker.setAttribute('markerUnits', 'userSpaceOnUse');
                marker.setAttribute('markerWidth', '16');
                marker.setAttribute('markerHeight', '16');
                marker.setAttribute('orient', 'auto');

                path.setAttribute('d', 'M0,0 L10,5 L0,10 z');
                path.setAttribute('fill', '#a5a9b8');

                marker.appendChild(path);
                svg.innerHTML = '<defs></defs>';
                svg.querySelector('defs').appendChild(marker);
                container.appendChild(svg);
            }());

            /**
             * In-memory undo/redo history for this page load - a stack of full editor.export()
             * snapshots plus a pointer, closing the other half of the ROADMAP.md "Flow canvas
             * UX" gap (node duplication is the other half - see duplicateNode() below). Not
             * persisted anywhere and unrelated to the campaign's own saved state; it only tracks
             * in-canvas edits until the page is reloaded, same as a text editor's own undo stack.
             */
            var history = [],
                historyIndex = -1,
                HISTORY_LIMIT = 50,
                historyDebounceTimer = null;

            function updateHistoryButtons() {
                var $wrapper = $(container).closest('.ordo-flow-wrapper');

                $wrapper.find('[data-flow-action="undo"]').prop('disabled', historyIndex <= 0);
                $wrapper.find('[data-flow-action="redo"]').prop('disabled', historyIndex >= history.length - 1);
            }

            /**
             * Pushes the current graph state as a new history entry, discarding any "future"
             * entries past the current pointer (the same rule every text editor's undo stack
             * follows: making a new edit after undoing forecloses the redo branch that was
             * undone away from). A no-op change (snapshot identical to the last one pushed)
             * is skipped so e.g. clicking into a field and back out without changing it doesn't
             * burn an undo step.
             */
            function pushHistory() {
                var snapshot;

                captureNodeStates();
                snapshot = JSON.stringify(editor.export());

                if (historyIndex >= 0 && history[historyIndex] === snapshot) {
                    return;
                }

                history = history.slice(0, historyIndex + 1);
                history.push(snapshot);
                if (history.length > HISTORY_LIMIT) {
                    history.shift();
                }
                historyIndex = history.length - 1;
                updateHistoryButtons();
            }

            /**
             * Debounces rapid successive changes (typing into a field) into a single history
             * entry per pause, rather than one per keystroke - Drawflow's own structural events
             * (node added/removed/moved, connection made/broken) are comparatively rare and are
             * pushed immediately instead (see the editor.on(...) wiring below).
             */
            function scheduleHistoryPush() {
                clearTimeout(historyDebounceTimer);
                historyDebounceTimer = setTimeout(pushHistory, 400);
            }

            /**
             * Drawflow's export keeps each node's original HTML string and fills in only `df-*`
             * inputs, which this editor doesn't use - so on its own a snapshot never holds what
             * the admin typed, and undo/redo re-rendered every node from its page-load params.
             * Each node's current type, params and delay are stored in its own Drawflow `data`
             * (which export/import do carry) for bindNode() to restore from.
             */
            function captureNodeStates() {
                var nodes = editor.drawflow.drawflow[editor.module].data;

                $(container).find('.drawflow-node').each(function () {
                    var node = nodes[this.id.replace(/^node-/, '')],
                        $inner = $(this).find('[data-kind]').first(),
                        kind = $inner.attr('data-kind'),
                        type = $inner.find('.ordo-flow-type-select').first().val(),
                        values = {},
                        params;

                    collectFieldValues(
                        $inner.children('[data-field]').add($inner.children('.ordo-flow-fields').find('[data-field]')),
                        values
                    );
                    params = nodeFieldValuesToParams(
                        kind === 'condition' && type === 'group',
                        fieldsFor(kind, type),
                        values
                    );

                    node.data = {
                        ordoState: {
                            type: type,
                            params: params ?? node.data?.ordoState?.params ?? readInitialParams($inner),
                            delay: values.delay_minutes
                        }
                    };
                });
            }

            function restoreHistorySnapshot(snapshot) {
                editor.import(JSON.parse(snapshot));
                $(container).find('[data-kind]').each(function () {
                    bindNode($(this), $(this).attr('data-kind'));
                });
                updateHistoryButtons();
            }

            function undo() {
                if (historyIndex <= 0) {
                    return;
                }
                historyIndex--;
                restoreHistorySnapshot(history[historyIndex]);
            }

            function redo() {
                if (historyIndex >= history.length - 1) {
                    return;
                }
                historyIndex++;
                restoreHistorySnapshot(history[historyIndex]);
            }

            /**
             * @param {String} kind 'condition' | 'action'
             * @param {String} type
             * @return {Array} field descriptors: [{name, label}]
             */
            function fieldsFor(kind, type) {
                return typesConfig.fields[kind]?.[type] || [];
            }

            /**
             * Builds the <option> markup for a select-type field descriptor — split out of
             * renderFields() purely to keep that function's own callback nesting within the
             * linter's max-nesting-depth limit.
             *
             * @param {Object} field
             * @param {String} value
             * @return {String}
             */
            function buildSelectOptionsHtml(field, value) {
                // Reported directly against a real screenshot: a field whose options come from
                // a live query (e.g. CampaignOptions) legitimately returns none yet on a fresh
                // install - with no placeholder, a 0-option <select> renders as an unlabeled,
                // unusably tiny empty box, indistinguishable from broken.
                return buildFieldSelectOptionsHtml(field, value, $t('-- Please Select --'));
            }

            /**
             * Renders labeled inputs for the node's current type into its `.ordo-flow-fields`
             * container, pre-filled from `params` where a value exists. A type with no mapped
             * fields (a custom condition/action a store added, not one of the six this module
             * knows about) falls back to a single raw JSON field — that's the exception, not
             * the default.
             *
             * @param {jQuery} $node
             * @param {String} kind
             * @param {String} type
             * @param {Object} params
             */
            function renderFields($node, kind, type, params) {
                var $fields = $node.find('.ordo-flow-fields'),
                    descriptors = fieldsFor(kind, type),
                    html = '';

                $fields.empty();

                // 'group' is a reserved pseudo-type with no field descriptors of its own - its
                // whole body is the nested condition group editor.
                if (kind === 'condition' && type === 'group') {
                    renderConditionGroupEditor($fields, params, typesConfig);
                    return;
                }

                if (descriptors.length) {
                    descriptors.forEach(function (field) {
                        var value = params?.[field.name] || '';

                        html += '<label class="ordo-flow-field-label">' + field.label + '</label>';

                        // A 'variant_list'-typed field (currently only split's own "variants")
                        // needs live DOM/event wiring a plain HTML string can't carry - rendered
                        // as an empty placeholder here and actually built by renderVariantEditor()
                        // in a post-processing pass right after $fields.html(html) below, same
                        // two-step reasoning applies as for every other field: build the string
                        // first, then find-and-enhance the pieces that need real behavior.
                        if (field.type === 'variant_list') {
                            html += '<div class="ordo-flow-variant-editor" data-variant-editor="' +
                                field.name + '"></div>';
                            if (field.notice) {
                                html += '<span class="ordo-flow-field-notice">' +
                                    escapeHtml(field.notice) + '</span>';
                            }
                            return;
                        }

                        // Same placeholder-now/enhance-after-$fields.html() shape as variant_list
                        // just above - a chip editor needs live DOM/event wiring a plain HTML
                        // string can't carry either. The hidden input is the field's own real
                        // `[data-field]` value holder (see tag-chip-editor.js's own docblock);
                        // the visible chip/input UI tag-chip-editor.js builds around it carries
                        // no data-field of its own.
                        if (field.type === 'tag_multiselect') {
                            html += '<div class="ordo-flow-tag-editor" data-tag-editor="' + field.name + '"></div>' +
                                '<input type="hidden" class="ordo-flow-field-input" data-field="' + field.name +
                                '" value="' + escapeHtml(JSON.stringify(params?.[field.name] || [])) + '">';
                            if (field.notice) {
                                html += '<span class="ordo-flow-field-notice">' +
                                    escapeHtml(field.notice) + '</span>';
                            }
                            return;
                        }

                        // A field descriptor carrying a non-empty "options" map (e.g. the
                        // add_dynamic_content action's content_block_id, built server-side in
                        // Flow::getContentBlockOptions()) renders as a <select> instead of a
                        // free-text <input> — every other action type has no "options" key at
                        // all, so this branch never fires for them and their existing <input>
                        // behavior is unchanged.
                        if (field.options && Object.keys(field.options).length) {
                            html += '<select class="ordo-flow-field-input" data-field="' + field.name + '">' +
                                buildSelectOptionsHtml(field, value) +
                                '</select>';
                        } else {
                            html += '<input type="text" class="ordo-flow-field-input" data-field="' + field.name + '" value="' +
                                escapeHtml(value) + '">';
                        }

                        // A field descriptor carrying a "notice" string (e.g. send_sms's TCPA/
                        // opt-out reminder) renders as a small hint under the input — every other
                        // action type's field descriptors have no "notice" key today, so this is
                        // purely additive, not a behavior change for them.
                        if (field.notice) {
                            html += '<span class="ordo-flow-field-notice">' + escapeHtml(field.notice) + '</span>';
                        }
                    });
                } else if (kind !== 'trigger') {
                    // Every trigger type except scheduled_at/recurring_schedule has no params of
                    // its own — the type select's value IS the whole payload — so unlike
                    // condition/action, an unmapped trigger type gets nothing here rather than a
                    // JSON fallback textarea nobody would ever need to fill in.
                    html += '<label class="ordo-flow-field-label">' +
                        escapeHtml($t('Params (JSON) — advanced, no dedicated fields for this type')) + '</label>' +
                        '<textarea class="ordo-flow-params-textarea" data-field="params_json">' +
                        escapeHtml(Object.keys(params ?? {}).length ? JSON.stringify(params) : '') +
                        '</textarea>';
                }

                $fields.html(html);

                // Second pass: enhance every 'variant_list' placeholder just inserted above with
                // its real, interactive widget - can't happen inline in the descriptors.forEach()
                // above since $fields.html(html) (the innerHTML replace right above this comment)
                // would otherwise immediately discard whatever DOM/handlers a widget attached
                // mid-loop.
                if (descriptors.length) {
                    descriptors.forEach(function (field) {
                        if (field.type === 'variant_list') {
                            renderVariantEditor(
                                $fields.find('[data-variant-editor="' + field.name + '"]'),
                                field.name,
                                params?.[field.name],
                                typesConfig
                            );
                        } else if (field.type === 'tag_multiselect') {
                            tagChipEditor.mount(
                                $fields.find('[data-tag-editor="' + field.name + '"]'),
                                params?.[field.name] || [],
                                $fields.find('input[data-field="' + field.name + '"]'),
                                searchTags
                            );
                        }
                    });
                }
            }

            /**
             * Shows/hides a node's own "Send test" button per its current type -
             * testSendChannelForActionType() decides which action types are testable at all
             * (only send_email/send_sms/send_whatsapp); every other kind/type just hides it.
             *
             * @param {jQuery} $node
             * @param {String} type
             */
            function updateTestSendButtonVisibility($node, type) {
                $node.find('.ordo-flow-test-send').toggle(testSendChannelForActionType(type) !== null);
            }

            /**
             * @param {jQuery} $node
             * @return {Object}
             */
            function readInitialParams($node) {
                try {
                    return JSON.parse($node.attr('data-params') || '{}');
                } catch (e) {
                    return {};
                }
            }

            /**
             * Drawflow draws the lines of a node again only when it is dragged, but its dots also move
             * whenever its fields change its height, the first time right after the page has loaded.
             *
             * @param {HTMLElement} node
             */
            function keepLinesAttached(node) {
                new window.ResizeObserver(function () {
                    if (node.isConnected) {
                        editor.updateConnectionNodes(node.id);
                    }
                }).observe(node);
            }

            /**
             * @param {jQuery} $node
             * @param {String} kind
             */
            function bindNode($node, kind) {
                var nodeId = $node.closest('.drawflow-node').attr('id').replace(/^node-/, ''),
                    state = editor.drawflow.drawflow[editor.module].data[nodeId]?.data?.ordoState,
                    $typeSelect = $node.find('.ordo-flow-type-select'),
                    initialParams = readInitialParams($node),
                    initialType;

                // Restored by undo/redo - see captureNodeStates().
                if (state) {
                    if (state.type && $typeSelect.find('option').filter(function () {
                        return this.value === state.type;
                    }).length) {
                        $typeSelect.val(state.type);
                    }
                    initialParams = state.params;
                    if (state.delay !== undefined) {
                        $node.find('[data-field="delay_minutes"]').val(state.delay);
                    }
                }
                initialType = $typeSelect.val();

                renderFields($node, kind, initialType, initialParams);
                updateTestSendButtonVisibility($node, initialType);

                $node.find('.ordo-flow-type-select').on('change', function () {
                    renderFields($node, kind, $(this).val(), {});
                    updateTestSendButtonVisibility($node, $(this).val());
                });
                offerMenu($typeSelect, kind, typesConfig);
                keepLinesAttached($node.closest('.drawflow-node')[0]);
            }

            if (flowData?.drawflow) {
                editor.import(flowData);
            }

            $(container).find('[data-kind]').each(function () {
                var $node = $(this);

                bindNode($node, $node.attr('data-kind'));
            });

            // Structural edits push a history entry right away; field edits are debounced (see
            // scheduleHistoryPush()'s own docblock) since Drawflow's own events only cover
            // structure (nodes/connections), never a plain <input>/<select> value change.
            editor.on('nodeCreated', scheduleHistoryPush);
            editor.on('nodeRemoved', scheduleHistoryPush);
            editor.on('nodeMoved', scheduleHistoryPush);
            editor.on('connectionCreated', scheduleHistoryPush);
            editor.on('connectionRemoved', scheduleHistoryPush);
            $(container).on(
                'change input',
                '.ordo-flow-field-input, .ordo-flow-type-select, .ordo-flow-params-textarea',
                scheduleHistoryPush
            );

            // Baseline entry so the very first undo has something to go back to, and so
            // updateHistoryButtons() starts both buttons correctly disabled (nothing to undo/redo
            // yet) rather than leaving them enabled with an empty history array.
            pushHistory();

            var KIND_LABELS = { trigger: $t('Trigger'), condition: $t('Condition'), action: $t('Action') },
                KIND_TYPE_LISTS = { trigger: 'triggers', condition: 'conditions', action: 'actions' };

            /**
             * @param {String} kind 'trigger' | 'condition' | 'action'
             * @param {String} label
             * @param {Array} typeOptions
             * @param {String} [presetType] pre-select this type (dropped from the palette
             *   already carrying a specific type, e.g. "order_total_gte") instead of defaulting
             *   to whatever option happens to sort first
             * @return {String}
             */
            function buildNodeHtml(kind, label, typeOptions, presetType) {
                var typeLabels = typesConfig.labels[kind] || {},
                    optionsHtml = typeOptions.map(function (type) {
                        var selectedAttr = type === presetType ? ' selected="selected"' : '';
                        return '<option value="' + type + '"' + selectedAttr + '>' +
                            escapeHtml(typeLabels[type] || type) + '</option>';
                    }).join(''),
                    // delay_minutes only applies to action nodes, and only ever starts at 0 for
                    // a freshly-dropped node — matches the markup Flow::editableNodeHtml() (PHP)
                    // renders for an existing action loaded from the database, so collectRows()
                    // below can read data-field="delay_minutes" the same way regardless of
                    // whether the node came from the server or the palette.
                    delayHtml = kind === 'action'
                        ? '<label class="ordo-flow-field-label">' + escapeHtml($t('Delay (minutes)')) + '</label>' +
                            '<input type="text" class="ordo-flow-field-input" data-field="delay_minutes" value="0">'
                        : '',
                    // Only action nodes can ever be test-sent (testSendChannelForActionType()
                    // decides per-type whether this particular action is one of the three
                    // testable channels) - rendered unconditionally here and shown/hidden per the
                    // node's current type by updateTestSendButtonVisibility(), same two-step
                    // pattern renderFields() itself uses for per-type markup.
                    testSendHtml = kind === 'action'
                        ? '<button type="button" class="ordo-flow-test-send" title="' +
                            escapeHtml($t('Send a test message using this node’s current fields')) +
                            '">' + escapeHtml($t('Send test')) + '</button>'
                        : '';

                // `data-kind` (not a class) is what collectRows() below matches on — Drawflow
                // already puts the 'ordo-flow-condition'/'ordo-flow-action'/'ordo-flow-trigger'
                // class on the OUTER .drawflow-node wrapper it builds around this HTML (see
                // addNode() below), so repeating that class on this inner div would make every
                // node match twice. Every kind (triggers included, for scheduled_at/
                // recurring_schedule's own fields) gets a `.ordo-flow-fields` container —
                // renderFields() just leaves it empty for a trigger type with no params.
                return '<div class="ordo-flow-node" data-kind="' + kind + '" data-params="{}">' +
                    '<div class="ordo-flow-node-head"><span>' + label + '</span>' +
                    testSendHtml +
                    '<button type="button" class="ordo-flow-duplicate" title="' + escapeHtml($t('Duplicate')) +
                        '" aria-label="' + escapeHtml($t('Duplicate')) + '">&#10697;</button>' +
                    '<button type="button" class="ordo-flow-delete" title="' + escapeHtml($t('Remove')) +
                        '" aria-label="' + escapeHtml($t('Remove')) + '">&times;</button></div>' +
                    '<select class="ordo-flow-type-select">' + optionsHtml + '</select>' +
                    delayHtml +
                    '<div class="ordo-flow-fields"></div>' +
                    '</div>';
            }

            /**
             * @param {String} kind
             * @param {String} [presetType] pre-select a specific type on the new node instead
             *   of leaving it at whatever sorts first — used when the node was dropped from a
             *   specific palette chip (e.g. dragging "order_total_gte" onto the canvas should
             *   produce a condition node already set to that type, not a generic blank one)
             * @param {Number} posX canvas-relative position
             * @param {Number} posY
             */
            function addNode(kind, presetType, posX, posY) {
                var label = KIND_LABELS[kind],
                    typeOptions = typesConfig[KIND_TYPE_LISTS[kind]],
                    html = buildNodeHtml(kind, label, typeOptions, presetType),
                    nodeId,
                    inputCount = kind === 'trigger' ? 0 : 1;

                nodeId = editor.addNode(
                    'ordo-flow-' + kind,
                    inputCount,
                    1,
                    posX,
                    posY,
                    'ordo-flow-' + kind,
                    {},
                    html
                );

                bindNode($(container).find('#node-' + nodeId).find('[data-kind]'), kind);

                return nodeId;
            }

            /**
             * Duplicates one node: reads its current kind/type plus every one of its own
             * data-field values (whatever the merchant has typed so far, not just what was last
             * saved), then adds a brand-new node of the same kind/type slightly offset from the
             * original and applies those same field values onto it - the same
             * applyBuildChainNodeFields() helper window.ordoFlowTestHook.buildChain() already
             * uses to seed a fresh node's fields. Deliberately does not copy the original's
             * connections - a duplicate starts unwired, same as any node dragged fresh from the
             * palette, since guessing which of the original's wires the merchant wants repeated
             * would be as likely to surprise as to help.
             *
             * Known limitation: a `variant_list`-typed field (currently only split's own
             * "variants") owns its own hidden input and never re-reads external programmatic
             * changes to it (see renderVariantEditor()'s own docblock) - duplicating a split
             * action carries over every field except its variants, which start empty on the copy.
             *
             * @param {String} nodeElId the DOM id, e.g. "node-3"
             */
            function duplicateNode(nodeElId) {
                var $original = $(container).find('#' + nodeElId),
                    $originalInner = $original.find('[data-kind]'),
                    kind = $originalInner.attr('data-kind'),
                    type = $originalInner.find('.ordo-flow-type-select').val(),
                    bareId = nodeElId.replace(/^node-/, ''),
                    exportedNode = editor.export().drawflow.Home.data[bareId],
                    posX = (exportedNode ? exportedNode.pos_x : 0) + 40,
                    posY = (exportedNode ? exportedNode.pos_y : 0) + 40,
                    fields = {},
                    newNodeId;

                if (!kind || !type) {
                    return;
                }

                $originalInner.find('[data-field]').each(function () {
                    fields[$(this).attr('data-field')] = $(this).val();
                });

                newNodeId = addNode(kind, type, posX, posY);
                applyBuildChainNodeFields($(container).find('#node-' + newNodeId), fields);
            }

            /**
             * Posts one inline test-send to Controller\Adminhtml\TemplateTestSend\Send.php (the
             * same endpoint/contract the standalone Template Test Send page already uses - see
             * template-test-send.js's own submit()) and renders the {success, message} result
             * just under the node that triggered it. Plain fetch(), same idiom as
             * template-test-send.js/segment-overlap.js elsewhere in this module.
             *
             * @param {jQuery} $button
             * @param {Object<String, String>} payload
             */
            function sendInlineTest($button, payload) {
                var testSendUrl = $(container).closest('.ordo-flow-wrapper').attr('data-flow-test-send-url'),
                    $node = $button.closest('.ordo-flow-node'),
                    $result = $node.find('.ordo-flow-test-send-result');

                if (!$result.length) {
                    $result = $('<div class="ordo-flow-test-send-result"></div>')
                        .insertAfter($node.find('.ordo-flow-node-head'));
                }

                $button.prop('disabled', true);
                $result.hide();

                fetch(testSendUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams(payload).toString()
                })
                    .then(function (response) {
                        return response.ok ? response.json() : null;
                    })
                    .then(function (data) {
                        var success = Boolean(data?.success),
                            message = data?.message ? data.message : $t('The test send failed.');

                        $result.text(message)
                            .toggleClass('ordo-flow-test-send-result-success', success)
                            .toggleClass('ordo-flow-test-send-result-error', !success)
                            .show();
                    })
                    .catch(function () {
                        $result.text($t('The test send failed.'))
                            .removeClass('ordo-flow-test-send-result-success')
                            .addClass('ordo-flow-test-send-result-error')
                            .show();
                    })
                    .finally(function () {
                        $button.prop('disabled', false);
                    });
            }

            /**
             * Converts a viewport drop point (event.clientX/Y) into Drawflow's internal canvas
             * coordinate space — Drawflow pans/zooms `editor.precanvas` independently of the
             * page, so a raw clientX/Y would place the new node wherever the canvas happened to
             * be scrolled/zoomed to, not under the cursor. Same formula Drawflow's own
             * drag-from-menu demo uses: undo the canvas's current zoom and offset.
             *
             * @param {Number} clientX
             * @param {Number} clientY
             * @return {{x: Number, y: Number}}
             */
            function toCanvasPosition(clientX, clientY) {
                var rect = editor.precanvas.getBoundingClientRect();

                return {
                    x: (clientX - rect.x) / editor.zoom,
                    y: (clientY - rect.y) / editor.zoom
                };
            }

            /**
             * Ready-made starting points for the most common repeatable automation scenarios,
             * so building one of these doesn't mean dragging/wiring every node by hand each
             * time (reported directly: "przygotowal gotowa baze szablonow alogrytmow w ktore
             * klikniesz i nie musisz ich sam ukladc"). Each is just a trigger -> (optional
             * condition) -> action chain using types every install of this module already has
             * (Model\Campaign\TypeLabels' own ACTION_LABELS/CONDITION_LABELS) - loading one only
             * saves the layout/wiring step, the merchant still fills in the actual field values
             * (email content, tag name, coupon rule, etc.) same as any hand-built node.
             *
             * @type {Object<String, {label: String, nodes: Array<{kind: String, type: String}>}>}
             */
            var FLOW_TEMPLATES = {
                abandoned_cart: {
                    label: $t('Abandoned Cart Recovery'),
                    nodes: [
                        { kind: 'trigger', type: 'cart_abandoned' },
                        { kind: 'action', type: 'send_email' }
                    ]
                },
                welcome_new_customer: {
                    label: $t('Welcome New Customer'),
                    nodes: [
                        { kind: 'trigger', type: 'customer_registered' },
                        { kind: 'action', type: 'send_email' }
                    ]
                },
                post_purchase_coupon: {
                    label: $t('Post-Purchase Thank You + Coupon'),
                    nodes: [
                        { kind: 'trigger', type: 'order_placed' },
                        { kind: 'action', type: 'send_email' },
                        { kind: 'action', type: 'generate_coupon' }
                    ]
                },
                order_canceled_recovery: {
                    label: $t('Canceled Order Recovery'),
                    nodes: [
                        { kind: 'trigger', type: 'order_canceled' },
                        { kind: 'action', type: 'generate_coupon' },
                        { kind: 'action', type: 'send_email' }
                    ]
                },
                tagged_customer_followup: {
                    label: $t('Follow Up on Tagged Customers'),
                    nodes: [
                        { kind: 'trigger', type: 'tag_added' },
                        { kind: 'condition', type: 'tag' },
                        { kind: 'action', type: 'send_email' }
                    ]
                },
                order_shipped_notification: {
                    label: $t('Order Shipped Notification'),
                    nodes: [
                        { kind: 'trigger', type: 'order_shipped' },
                        { kind: 'action', type: 'send_email' }
                    ]
                },
                order_refunded_followup: {
                    label: $t('Post-Refund Follow-Up'),
                    nodes: [
                        { kind: 'trigger', type: 'order_refunded' },
                        { kind: 'action', type: 'send_email' }
                    ]
                }
            };

            /**
             * Finds where the next template's chain should start so it lands clear of every
             * node already on the canvas, instead of guessing a random spot that can overlap
             * existing nodes — reported directly, and reproducible: loading a second template
             * (or loading one after already building something by hand) stacked its nodes
             * right on top of what was already there.
             *
             * @return {Number}
             */
            function getNextTemplateStartX() {
                var maxRight = 0;

                $(container).find('.drawflow-node').each(function () {
                    var left = Number.parseFloat(this.style.left) || 0,
                        width = this.offsetWidth || 220;

                    maxRight = Math.max(maxRight, left + width);
                });

                return maxRight > 0 ? maxRight + 60 : 60;
            }

            /**
             * Rescales/pans the canvas so every node currently on it fits inside the visible
             * viewport - reported directly: clicking "Load a Template" (or building far enough
             * to the right by hand) could place nodes past the edge of the visible canvas with
             * no way to reach them, since getNextTemplateStartX() only ever grows rightward and
             * nothing ever brought the view back to what it just added. Only ever zooms OUT to
             * fit (never in past 1x just because the content happens to be small), same
             * reasoning as a "zoom to fit" button in any diagramming tool.
             */
            function fitCanvasToView() {
                var $nodes = $(container).find('.drawflow-node'),
                    padding = 40,
                    containerWidth = container.clientWidth || 900,
                    containerHeight = container.clientHeight || 460,
                    minX = Infinity,
                    minY = Infinity,
                    maxX = -Infinity,
                    maxY = -Infinity,
                    contentWidth,
                    contentHeight,
                    scale;

                if (!$nodes.length) {
                    return;
                }

                $nodes.each(function () {
                    var left = Number.parseFloat(this.style.left) || 0,
                        top = Number.parseFloat(this.style.top) || 0,
                        width = this.offsetWidth || 220,
                        height = this.offsetHeight || 120;

                    minX = Math.min(minX, left);
                    minY = Math.min(minY, top);
                    maxX = Math.max(maxX, left + width);
                    maxY = Math.max(maxY, top + height);
                });

                contentWidth = Math.max(maxX - minX, 1);
                contentHeight = Math.max(maxY - minY, 1);

                scale = Math.min(
                    1,
                    (containerWidth - padding * 2) / contentWidth,
                    (containerHeight - padding * 2) / contentHeight
                );
                scale = Math.max(scale, editor.zoom_min || 0.2);

                editor.zoom = scale;
                editor.zoom_last_value = scale;
                editor.canvas_x = padding - minX * scale;
                editor.canvas_y = padding - minY * scale;
                editor.precanvas.style.transform =
                    'translate(' + editor.canvas_x + 'px, ' + editor.canvas_y + 'px) scale(' + editor.zoom + ')';
            }

            /**
             * Adds one template's whole node chain to the canvas and wires it trigger ->
             * condition(s) -> action(s) in the order given, left to right, starting clear of
             * every existing node (see getNextTemplateStartX()) rather than at a random spot
             * that could overlap them. Does not touch or clear whatever is already on the
             * canvas - loading a template on top of existing work just adds its nodes
             * alongside, same as dragging each one in by hand would.
             *
             * A campaign's triggers/conditions/actions are one shared, flat list underneath
             * (Flow.php's own docblock: every trigger fans out to the SAME downstream chain -
             * "alternative starting points for one scenario, not separate scenarios"), not a
             * set of independent parallel flows. Loading a second template creates a second,
             * disconnected trigger -> action chain that LOOKS like its own separate scenario on
             * the canvas but isn't one once saved - every trigger that reaches this module's
             * campaign dispatcher would run every action reachable from any trigger, not just
             * the pair that were drawn side by side.
             *
             * This used to warn with a native confirm() before adding a second, disconnected
             * chain — reported directly as unreliable ("wyskakuje popup na mikrosekunde i
             * znika"), and the user's own suggested fix was simpler and more robust anyway: let
             * it be added, just don't let a flow shaped like that be saved. validateFlow()'s own
             * "triggers must share one chain" check (see checkTriggersShareOneChain()) now
             * catches this at Apply-time instead, the same way it already catches every other
             * incomplete-flow problem — one consistent validation path instead of a second,
             * separate warning mechanism.
             *
             * @param {String} templateKey
             */
            function applyTemplate(templateKey) {
                var template = FLOW_TEMPLATES[templateKey],
                    startX = getNextTemplateStartX(),
                    startY = 80,
                    previousNodeId = null;

                if (!template) {
                    return;
                }

                template.nodes.forEach(function (nodeSpec, index) {
                    var nodeId = addNode(nodeSpec.kind, nodeSpec.type, startX + index * 260, startY);

                    if (previousNodeId !== null) {
                        editor.addConnection(previousNodeId, nodeId, 'output_1', 'input_1');
                    }

                    previousNodeId = nodeId;
                });

                fitCanvasToView();
            }

            $(document).on('click', '[data-flow-template]', function () {
                applyTemplate($(this).attr('data-flow-template'));
                $(this).closest('details.ordo-flow-templates').removeAttr('open');
            });

            $(container).closest('.ordo-flow-wrapper').on('click', '[data-flow-action="fit"]', function () {
                fitCanvasToView();
            });

            // Fullscreen API is unavailable in jsdom (this module's own test environment) and on
            // some older browsers - guarded so the button is a silent no-op there instead of
            // throwing, rather than gating the whole toolbar behind a feature check.
            $(container).closest('.ordo-flow-wrapper').on('click', '[data-flow-action="fullscreen"]', function () {
                var wrapperEl = $(this).closest('.ordo-flow-wrapper').get(0);

                // Both calls return a promise that rejects when the browser refuses the request
                // (element not allowed to go fullscreen, no user gesture it recognizes) - caught
                // and dropped for the same reason the typeof guards exist: the button is a
                // nice-to-have, never worth an unhandled rejection in the console.
                if (document.fullscreenElement) {
                    if (typeof document.exitFullscreen === 'function') {
                        document.exitFullscreen().catch(function () {});
                    }
                } else if (wrapperEl && typeof wrapperEl.requestFullscreen === 'function') {
                    wrapperEl.requestFullscreen().catch(function () {});
                }
            });

            // The canvas has far more visible room in full screen (or loses it, leaving), and a
            // merchant would otherwise have to reach for "Fit to View" themselves every time.
            $(document).on('fullscreenchange', function () {
                var $wrapper = $(container).closest('.ordo-flow-wrapper'),
                    isFullscreen = document.fullscreenElement === $wrapper.get(0);

                // aria-label alongside title - an icon-only button's visible glyph content wins
                // accessible-name computation over title alone, so title by itself is never
                // announced to a screen reader (see the same fix on the other icon-only buttons
                // in this file: .ordo-flow-duplicate/.ordo-flow-delete/.ordo-flow-variant-action-remove).
                $wrapper.find('[data-flow-action="fullscreen"]')
                    .text(isFullscreen ? '⤡' : '⛶')
                    .attr('title', isFullscreen ? $t('Exit Full Screen') : $t('Full Screen'))
                    .attr('aria-label', isFullscreen ? $t('Exit Full Screen') : $t('Full Screen'));

                fitCanvasToView();
            });

            /**
             * TEST-SUPPORT ONLY — not used by any real merchant-facing feature.
             *
             * MFTF's plain click/dragAndDrop actions can't reliably drive Drawflow's palette,
             * since dragging a chip onto the canvas depends on native HTML5 dragstart/drop
             * DataTransfer events (see the "Palette drag-and-drop" handlers above) that a
             * synthesized Selenium drag does not reproduce faithfully in every browser. Rather
             * than fight that, this exposes the same node-building/wiring/apply primitives the
             * palette itself calls (addNode(), editor.addConnection(), the Apply button's own
             * click handler) directly to the page's global scope, so a test can build a flow
             * graph with one <executeJS> call and then drive the exact same, unmodified Apply
             * button a real merchant would click — nothing about the save path is bypassed or
             * duplicated, only the mouse-drag step is replaced with a direct function call.
             *
             * window.ordoFlowTestHook.buildChain(nodeSpecs) adds each node in nodeSpecs in
             * order, left to right, and returns the array of created Drawflow node ids.
             *   nodeSpecs: Array<{kind: 'trigger'|'condition'|'action', type: String,
             *              fields?: Object<String, String>}>
             *   `fields` (optional) is applied as data-field="<key>" -> value on the node's own
             *   inputs right after creation — the same inputs collectRows() reads from when
             *   Apply is clicked, so this is exactly what a merchant typing into those same
             *   boxes by hand would produce, not a separate/parallel data path.
             *
             * Wiring: node[i] -> node[i+1] (output_1 -> input_1), same as applyTemplate() above,
             * EXCEPT a trigger node is never the connection's target - addNode() gives trigger
             * nodes zero inputs (they're entry points, nothing feeds into one), so connecting
             * into "trigger2's input_1" doesn't just no-op, it corrupts the graph and made
             * validateFlow() throw a raw JS TypeError on a real CI run instead of the friendly
             * "needs at least one Action" message a merchant would see for the same shape.
             * Consecutive trigger specs (multiple triggers, no condition/action between them)
             * are instead all queued and fanned in together to the next non-trigger node, once
             * one is added - matching validateFlow()'s own checkTriggersShareOneChain() rule
             * that every trigger is a valid, independent entry point into the SAME shared chain,
             * not a series feeding into each other.
             */
            window.ordoFlowTestHook = {
                buildChain: function (nodeSpecs) {
                    var startX = getNextTemplateStartX(),
                        startY = 80,
                        previousNodeId = null,
                        pendingTriggerIds = [],
                        nodeIds = [];

                    (nodeSpecs || []).forEach(function (nodeSpec, index) {
                        var nodeId = addNode(nodeSpec.kind, nodeSpec.type, startX + index * 260, startY),
                            $node = $(container).find('#node-' + nodeId);

                        applyBuildChainNodeFields($node, nodeSpec.fields);

                        if (nodeSpec.kind === 'trigger') {
                            pendingTriggerIds.push(nodeId);
                        } else {
                            if (pendingTriggerIds.length) {
                                connectPendingTriggers(editor, pendingTriggerIds, nodeId);
                                pendingTriggerIds = [];
                            } else if (previousNodeId !== null) {
                                editor.addConnection(previousNodeId, nodeId, 'output_1', 'input_1');
                            }

                            previousNodeId = nodeId;
                        }

                        nodeIds.push(nodeId);
                    });

                    return nodeIds;
                }
            };

            // Drawflow renders node HTML as-is; delete buttons are wired via event delegation
            // since nodes are added/removed dynamically after the container's own listeners are
            // bound once at init.
            $(container).on('click', '.ordo-flow-delete', function () {
                var nodeEl = $(this).closest('[id^="node-"]'),
                    nodeId = nodeEl.attr('id');

                if (nodeId) {
                    editor.removeNodeId(nodeId);
                }
            });

            $(container).on('click', '.ordo-flow-duplicate', function () {
                var nodeEl = $(this).closest('[id^="node-"]'),
                    nodeId = nodeEl.attr('id');

                if (nodeId) {
                    duplicateNode(nodeId);
                }
            });

            $(container).on('click', '.ordo-flow-test-send', function () {
                var $button = $(this),
                    $node = $button.closest('[data-kind]'),
                    type = $node.find('.ordo-flow-type-select').val(),
                    channel = testSendChannelForActionType(type),
                    to,
                    fieldValues = {};

                if (!channel) {
                    return;
                }

                // window.prompt() is deliberately the whole "who to send it to" UI here - this
                // is a one-off, admin-initiated test send with no persisted state of its own
                // (unlike the standalone Template Test Send page's own <input>), so a full modal
                // for one text field would be more chrome than the task warrants.
                to = window.prompt(channel === 'whatsapp' || channel === 'sms'
                    ? $t('Send a test message to (E.164 phone number, e.g. +15551234567):')
                    : $t('Send a test email to:'));

                if (!to) {
                    return;
                }

                $node.find('[data-field]').each(function () {
                    fieldValues[$(this).attr('data-field')] = $(this).val();
                });

                sendInlineTest($button, buildTestSendPayload(channel, to, fieldValues));
            });

            // Palette search: filters items by label/type substring match and auto-opens/hides
            // each <details> group based on whether it has a hit, so typing narrows the whole
            // palette down instead of only filtering within a group the merchant already had
            // open. Clearing the query (empty string) shows every item/group again.
            $(document).on('input', '.ordo-flow-palette-search', function () {
                var query = $(this).val(),
                    hasQuery = query.trim() !== '',
                    $groups = $(this).closest('.ordo-flow-palette').find('.ordo-flow-palette-group');

                $groups.each(function () {
                    applyPaletteGroupSearch($, $(this), query, hasQuery);
                });
            });

            // Palette drag-and-drop: each chip in the sidebar (flow.phtml) carries the exact
            // kind/type to create, set as the drag payload on dragstart. The canvas itself must
            // preventDefault() on dragover for a drop to be allowed to fire at all (native HTML5
            // drag-and-drop behavior, not a Drawflow API). Dropping instantiates a node with
            // that type pre-selected, positioned under the cursor via toCanvasPosition().
            $(document).on('dragstart', '.ordo-flow-palette-item', function (event) {
                var $item = $(this);

                event.originalEvent.dataTransfer.setData('text/plain', JSON.stringify({
                    kind: $item.attr('data-flow-kind'),
                    type: $item.attr('data-flow-type')
                }));
                event.originalEvent.dataTransfer.effectAllowed = 'copy';
            });

            $(container).on('dragover', function (event) {
                event.preventDefault();
                event.originalEvent.dataTransfer.dropEffect = 'copy';
            });

            $(container).on('drop', function (event) {
                var raw = event.originalEvent.dataTransfer.getData('text/plain'),
                    payload,
                    pos;

                event.preventDefault();

                try {
                    payload = JSON.parse(raw);
                } catch (e) {
                    return;
                }

                if (!payload?.kind) {
                    return;
                }

                pos = toCanvasPosition(event.originalEvent.clientX, event.originalEvent.clientY);
                addNode(payload.kind, payload.type, pos.x, pos.y);
            });

            /**
             * Reads every condition/action node currently on the canvas, in DOM order (Drawflow
             * assigns each new node the next integer id, so DOM order === creation/chain order —
             * this module does not attempt to infer a different order from the connections
             * themselves, since the backend model is a simple AND-conditions/sequential-actions
             * chain, not a general graph). Each row carries its dedicated fields directly
             * (tag/amount/rule_id/prefix/template/message) plus params_json as the fallback —
             * exactly the shape Controller\Adminhtml\Campaign\Save::normalizeRowParams() already
             * merges, same as a row posted by the native dynamicRows form.
             *
             * @param {String} kind
             * @return {Array}
             */
            /**
             * @param {jQuery} $field
             * @param {Object} row
             */
            function collectFieldValue($field, row) {
                row[$field.attr('data-field')] = $field.val();
            }

            /**
             * @param {jQuery} $fields
             * @param {Object} row
             */
            function collectFieldValues($fields, row) {
                $fields.each(function () {
                    collectFieldValue($(this), row);
                });
            }

            /**
             * @param {jQuery} $node
             * @param {Object} row
             */
            function collectNodeFields($node, row) {
                collectFieldValues($node.find('[data-field]'), row);
            }

            function collectRows(kind) {
                var rows = [],
                    $nodes = $(container).find('[data-kind="' + kind + '"]'),
                    domOrderIds = $(container).find('.drawflow-node').map(function () {
                        return this.id.replace(/^node-/, '');
                    }).get(),
                    rank = orderNodeIdsByWiring(editor.export().drawflow.Home.data, domOrderIds);

                $nodes = $($nodes.get().sort(function (a, b) {
                    return rank.indexOf(nodeIdOf(a)) - rank.indexOf(nodeIdOf(b));
                }));

                $nodes.each(function () {
                    var $node = $(this),
                        type = $node.find('.ordo-flow-type-select').val(),
                        row;

                    if (!type) {
                        return;
                    }

                    // A trigger row's own type key is `trigger_event`, not `type` (matching
                    // Api\Data\CampaignTriggerInterface, unlike condition/action rows) — its
                    // scheduled_at/cron_expression fields (when present) still collect the same
                    // way via collectNodeFields() below.
                    if (kind === 'trigger') {
                        row = { trigger_event: type };
                        collectNodeFields($node, row);
                        rows.push(row);
                        return;
                    }

                    row = { type: type };

                    collectNodeFields($node, row);

                    rows.push(row);
                });

                return rows;
            }

            /**
             * A flow is only valid to save if it's an actually complete scenario, not just a
             * bag of nodes that happen to sit on the canvas:
             *  - at least one Trigger exists (nothing would ever start the scenario otherwise)
             *  - at least one Action exists (a flow with none does nothing when it fires)
             *  - every condition/action is reachable from SOME trigger (nothing floating,
             *    disconnected from every starting point) — a campaign can have several triggers
             *    (see CampaignTriggerInterface), each one is a valid entry point into the same
             *    chain, not a separate scenario
             *  - every condition leads somewhere (an output that connects to nothing is a dead
             *    end — the scenario never actually reaches an action through it)
             * Actions are allowed to be dead ends (they're the end of the scenario by design),
             * conditions are not.
             *
             * @return {{errors: Array<String>, badNodeIds: Array}}
             */
            /**
             * @param {Object} connection
             * @param {Object} reachable
             * @param {Array} queue
             */
            function markConnectionReachable(connection, reachable, queue) {
                if (!reachable[connection.node]) {
                    reachable[connection.node] = true;
                    queue.push(connection.node);
                }
            }

            /**
             * @param {String} outputKey
             * @param {Object} currentNode
             * @param {Object} reachable
             * @param {Array} queue
             */
            function expandReachableOutput(outputKey, currentNode, reachable, queue) {
                currentNode.outputs[outputKey].connections.forEach(function (connection) {
                    markConnectionReachable(connection, reachable, queue);
                });
            }

            /**
             * @param {Object} node
             * @return {Number}
             */
            function countNodeOutputs(node) {
                return Object.keys(node.outputs).reduce(function (count, key) {
                    return count + node.outputs[key].connections.length;
                }, 0);
            }

            /**
             * Union-find over every node's undirected connections, so validateFlow() can tell
             * whether all triggers ultimately land in one connected component (alternative
             * starting points for the SAME sequence, the only shape the underlying data model
             * — one shared flat triggers/conditions/actions list per campaign — actually
             * supports) or split into two-or-more totally separate islands that only LOOK like
             * independent scenarios on the canvas.
             *
             * @param {Object} exportedData
             * @return {{find: function(String): String}}
             */
            function buildConnectivityGroups(exportedData) {
                var parent = {};

                function find(id) {
                    if (parent[id] === undefined) {
                        parent[id] = id;
                    }
                    while (parent[id] !== id) {
                        parent[id] = parent[parent[id]];
                        id = parent[id];
                    }
                    return id;
                }

                function union(a, b) {
                    var rootA = find(a),
                        rootB = find(b);

                    if (rootA !== rootB) {
                        parent[rootA] = rootB;
                    }
                }

                Object.keys(exportedData).forEach(function (id) {
                    unionNodeOutputConnections(id, exportedData[id], union);
                });

                return { find: find };
            }

            function validateFlow() {
                var exported = editor.export().drawflow.Home.data,
                    triggerIds = [],
                    reachable = {},
                    queue,
                    errors = [],
                    badNodeIds = [],
                    hasAction = false;

                Object.keys(exported).forEach(function (id) {
                    if (exported[id].name === 'ordo-flow-trigger') {
                        triggerIds.push(id);
                    }
                    if (exported[id].name === 'ordo-flow-action') {
                        hasAction = true;
                    }
                });

                if (!triggerIds.length) {
                    errors.push($t('The flow needs at least one Trigger — right now nothing would ever start it.'));
                }

                if (!hasAction) {
                    errors.push($t('The flow needs at least one Action — right now it wouldn\'t do anything.'));
                }

                var emptyGroupIds = findEmptyConditionGroupNodeIds($, container);

                if (emptyGroupIds.length) {
                    errors.push($t(
                        'A condition group (highlighted) has no conditions in it. An empty group ' +
                        'never matches, so the campaign would never run - add a condition or remove the group.'
                    ));
                    badNodeIds = badNodeIds.concat(emptyGroupIds);
                }

                var badStartDateIds = findBadStartDateNodeIds($, container);

                if (badStartDateIds.length) {
                    errors.push($t('The start date must look like this: 2026-11-28 09:00:00.'));
                    badNodeIds = badNodeIds.concat(badStartDateIds);
                }

                if (!triggerIds.length) {
                    return { errors: errors, badNodeIds: badNodeIds };
                }

                // Every trigger must ultimately connect into the SAME chain — a campaign's
                // triggers/conditions/actions are one shared, flat list underneath, not a set of
                // independent parallel flows (multiple triggers are alternative starting points
                // for one scenario, not separate scenarios; see this file's own docs above and
                // Block\Adminhtml\Campaign\Edit\Flow.php). Two or more triggers that never join
                // up would each still individually pass the "reaches an Action" check below, so
                // this needs its own, separate connectivity check.
                (function checkTriggersShareOneChain() {
                    var groups = buildConnectivityGroups(exported),
                        primaryRoot = groups.find(triggerIds[0]),
                        disconnectedIds = findDisconnectedNodeIds(exported, groups, primaryRoot);

                    if (disconnectedIds.length) {
                        errors.push($t(
                            'This flow has more than one Trigger chain that never connect to each ' +
                            'other (highlighted). A campaign\'s triggers must all lead into the ' +
                            'same shared sequence of conditions/actions — connect them together, ' +
                            'or build the other one as a separate campaign.'
                        ));
                        badNodeIds = badNodeIds.concat(disconnectedIds);
                    }
                }());

                queue = triggerIds.slice();
                triggerIds.forEach(function (id) {
                    reachable[id] = true;
                });

                while (queue.length) {
                    var currentId = queue.shift(),
                        currentNode = exported[currentId];

                    if (!currentNode) {
                        continue;
                    }

                    Object.keys(currentNode.outputs).forEach(function (outputKey) {
                        expandReachableOutput(outputKey, currentNode, reachable, queue);
                    });
                }

                var badNodeCountBeforeReachabilityCheck = badNodeIds.length;

                Object.keys(exported).forEach(function (id) {
                    var node = exported[id],
                        outputCount;

                    if (node.name === 'ordo-flow-trigger') {
                        return;
                    }

                    if (!reachable[id]) {
                        badNodeIds.push(id);
                        return;
                    }

                    if (node.name === 'ordo-flow-condition') {
                        outputCount = countNodeOutputs(node);

                        if (outputCount === 0) {
                            badNodeIds.push(id);
                        }
                    }
                });

                // Only add this generic message for issues THIS check found — the
                // triggers-share-one-chain check above already reported its own, more specific
                // message for the ids it added, avoiding two overlapping error lines for what a
                // merchant would see as one problem (e.g. loading a second, disconnected template).
                if (badNodeIds.length > badNodeCountBeforeReachabilityCheck) {
                    errors.push($t(
                        'Every node must be connected from a Trigger all the way through to an ' +
                        'Action — the highlighted node(s) are either disconnected or a condition ' +
                        'that doesn\'t lead anywhere.'
                    ));
                }

                return { errors: errors, badNodeIds: badNodeIds };
            }

            /**
             * @param {jQuery} $wrapper
             * @param {Array<String>} messages
             */
            function showFlowErrors($wrapper, messages) {
                var $notice = $wrapper.find('.ordo-flow-error');

                if (!$notice.length) {
                    $notice = $('<div class="ordo-flow-error"></div>').insertAfter($wrapper.find('.ordo-flow-toolbar'));
                }

                $notice.html(messages.map(function (message) {
                    return '<div>' + message + '</div>';
                }).join('')).show();
            }

            function clearFlowError($wrapper) {
                $wrapper.find('.ordo-flow-error').hide();
            }

            $(container).closest('.ordo-flow-wrapper').on('click', '[data-flow-action="undo"]', function () {
                undo();
            });

            $(container).closest('.ordo-flow-wrapper').on('click', '[data-flow-action="redo"]', function () {
                redo();
            });

            // Ctrl/Cmd+Z (undo) and Ctrl/Cmd+Shift+Z or Ctrl/Cmd+Y (redo) - scoped to keydowns
            // that originate inside this Flow canvas wrapper (not document-wide), so this never
            // hijacks a merchant's browser-native undo while editing an unrelated text field
            // elsewhere on the same admin page.
            $(document).on('keydown', function (event) {
                if (!$(event.target).closest('.ordo-flow-wrapper').is($(container).closest('.ordo-flow-wrapper'))) {
                    return;
                }

                // Inside a node's own text field, Ctrl/Cmd+Z is the browser's own text undo (fix a
                // typo) - not a whole-canvas step back.
                if ($(event.target).is('input, textarea, select, [contenteditable="true"]')) {
                    return;
                }

                var isCtrlOrCmd = event.ctrlKey || event.metaKey;
                if (!isCtrlOrCmd) {
                    return;
                }

                if (event.key === 'z' && !event.shiftKey) {
                    event.preventDefault();
                    undo();
                } else if ((event.key === 'z' && event.shiftKey) || event.key === 'y') {
                    event.preventDefault();
                    redo();
                }
            });

            $(container).closest('.ordo-flow-wrapper').on('click', '[data-flow-action="apply"]', function () {
                var $button = $(this),
                    $wrapper = $button.closest('.ordo-flow-wrapper'),
                    validation;

                // A field like the campaign's own Name input only pushes its typed value into
                // the form provider's data on blur/change - a merchant who types a name and
                // clicks straight into this canvas's Apply button (never blurring that field)
                // would otherwise have provider.save() below persist whatever stale/empty value
                // the provider already held, silently dropping what was just typed.
                if (document.activeElement && typeof document.activeElement.blur === 'function') {
                    document.activeElement.blur();
                }

                validation = validateFlow();

                $(container).find('.drawflow-node').removeClass('ordo-flow-node-error');

                if (validation.errors.length) {
                    validation.badNodeIds.forEach(function (id) {
                        $(container).find('#node-' + id).addClass('ordo-flow-node-error');
                    });

                    showFlowErrors($wrapper, validation.errors);

                    return;
                }

                clearFlowError($wrapper);

                registry.get(formProviderName, function (provider) {
                    provider.set('data.triggers', {
                        triggers: collectRows('trigger')
                    });
                    provider.set('data.conditions', {
                        conditions: collectRows('condition')
                    });
                    provider.set('data.actions', {
                        actions: collectRows('action')
                    });

                    $button.text($t('Saving…'));
                    provider.save();
                });
            });
        }());
    };

    // Exposed for Test/js/campaign-flow-editor.test.js - see segment-sku-autocomplete.js's own return
    // statement for why this is safe (attaching to the exported function, not changing its own
    // call signature/behavior at all - real callers that only ever do
    // `initCampaignFlowEditor(container, ...)` are unaffected).
    initCampaignFlowEditor.unionNodeOutputConnections = unionNodeOutputConnections;
    initCampaignFlowEditor.findDisconnectedNodeIds = findDisconnectedNodeIds;
    initCampaignFlowEditor.cloneSplitVariant = cloneSplitVariant;
    initCampaignFlowEditor.buildSplitVariantActionTypeOptionsHtml = buildSplitVariantActionTypeOptionsHtml;
    initCampaignFlowEditor.renderVariantEditor = renderVariantEditor;
    initCampaignFlowEditor.renderConditionGroupEditor = renderConditionGroupEditor;
    initCampaignFlowEditor.cloneGroupParams = cloneGroupParams;
    initCampaignFlowEditor.groupItemsToPosted = groupItemsToPosted;
    initCampaignFlowEditor.postedGroupItemsToParams = postedGroupItemsToParams;
    initCampaignFlowEditor.nodeFieldValuesToParams = nodeFieldValuesToParams;
    initCampaignFlowEditor.postedGroupHasEmptyList = postedGroupHasEmptyList;
    initCampaignFlowEditor.orderNodeIdsByWiring = orderNodeIdsByWiring;
    initCampaignFlowEditor.buildFieldSelectOptionsHtml = buildFieldSelectOptionsHtml;
    initCampaignFlowEditor.paletteItemMatchesQuery = paletteItemMatchesQuery;
    initCampaignFlowEditor.applyPaletteItemSearch = applyPaletteItemSearch;
    initCampaignFlowEditor.applyPaletteGroupSearch = applyPaletteGroupSearch;
    initCampaignFlowEditor.testSendChannelForActionType = testSendChannelForActionType;
    initCampaignFlowEditor.buildTestSendPayload = buildTestSendPayload;

    return initCampaignFlowEditor;
});
