/**
 * The segment form's condition editor: every condition reads as a sentence with its values inside,
 * joined by "and"/"or", with nested groups to any depth.
 *
 * It works on a plain tree - {logic, items: [{type, params} | {type: 'group', logic, items}]} -
 * and knows nothing about the form around it (segment-condition-field.js does that part). A param
 * this editor has no field for stays in `params` untouched, so opening and saving a segment never
 * loses a setting. See docs/adr/0154-segment-conditions-as-sentences.md.
 */
define(['jquery'], function ($) {
    'use strict';

    var SVG = 'http://www.w3.org/2000/svg',
        HISTORY_LIMIT = 50,
        ICONS = {
            pin: 'M12 21s7-6 7-11a7 7 0 0 0-14 0c0 5 7 11 7 11zM12 12a2 2 0 1 0 0-4 2 2 0 0 0 0 4',
            users: 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7M2.5 20a6.5 6.5 0 0 1 13 0'
                + 'M16 4.5a3.5 3.5 0 0 1 0 6.5M18 14.5a6 6 0 0 1 3.5 5.5',
            tag: 'M3 12V4h8l10 10-8 8zM7.5 8h.01',
            coin: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18M12 7v10M15 9.5c-1-1.5-6-1.5-6 .8'
                + ' 0 2.4 6 1.2 6 3.6 0 2.2-5 2.2-6 .6',
            bag: 'M5 8h14l1 13H4zM8.5 8V6.5a3.5 3.5 0 0 1 7 0V8',
            clock: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18M12 7v5l3.5 2',
            grid: 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
            star: 'M12 3l2.7 5.8 6.3.8-4.6 4.3 1.2 6.3L12 17l-5.6 3.2 1.2-6.3L3 9.6l6.3-.8z',
            medal: 'M12 21a6 6 0 1 0 0-12 6 6 0 0 0 0 12M8.5 10 6 3h12l-2.5 7',
            mail: 'M3 5h18v14H3zM3 6l9 7 9-7',
            chat: 'M4 5h16v11H10l-5 4v-4H4z',
            cursor: 'M5 3l14 8-6 2-3 6z',
            trash: 'M4 7h16M9 7V4h6v3M6 7l1 14h10l1-14'
        },
        ICON_BY_TYPE = {
            tag: 'tag', visitor_tag: 'tag', event_occurred: 'cursor', country_in: 'pin',
            customer_group_is: 'users', in_segment: 'users', not_in_segment: 'users',
            order_total_gte: 'coin', cart_subtotal_gte: 'coin', refund_total_gte: 'coin',
            monetary_total_at_least: 'coin', monetary_percentile_at_least: 'coin', clv_at_least: 'coin',
            order_frequency_at_least: 'bag', order_frequency_percentile_at_least: 'bag', purchased_sku: 'bag',
            recency_days_at_most: 'clock', recency_percentile_at_least: 'clock',
            reorder_cycle_at_risk: 'clock', churn_risk_at_least: 'clock', purchased_category: 'grid',
            score_at_least: 'star', loyalty_tier_at_least: 'medal', message_engaged: 'mail',
            nps_score_at_least: 'chat', nps_score_at_most: 'chat', survey_response_equals: 'chat'
        };

    /**
     * @param {*} value JSON text or an already decoded value
     * @param {*} fallback returned when it is broken or of another kind (list/object)
     * @return {*}
     */
    function decode(value, fallback) {
        var decoded = value;

        if (typeof value === 'string') {
            try {
                decoded = JSON.parse(value);
            } catch (e) {
                console.warn('Ordo: could not read a saved condition', e);
                return fallback;
            }
        }

        return decoded && typeof decoded === 'object' && Array.isArray(decoded) === Array.isArray(fallback)
            ? decoded
            : fallback;
    }

    function toLogic(value) {
        return value === 'any' ? 'any' : 'all';
    }

    /**
     * @param {Object} row a top-level row ({type, params_json}) or a group's own ({type, params})
     * @return {Object}
     */
    function rowToNode(row) {
        if (row.type === 'group') {
            return {
                type: 'group',
                logic: toLogic(row.group_logic),
                items: decode(row.group_conditions_json || '[]', []).map(rowToNode)
            };
        }

        return {type: row.type, params: decode(row.params || row.params_json || '{}', {})};
    }

    /**
     * @param {?Array} rows the form's saved condition rows
     * @param {?String} logic
     * @return {Object} the tree
     */
    function fromRows(rows, logic) {
        return {logic: toLogic(logic), items: Object.values(rows || []).map(rowToNode)};
    }

    function nodeToRow(node, isTopLevel) {
        if (node.type === 'group') {
            return {
                type: 'group',
                group_logic: node.logic,
                group_conditions_json: JSON.stringify(node.items.map(function (item) {
                    return nodeToRow(item, false);
                }))
            };
        }

        return isTopLevel
            ? {type: node.type, params_json: JSON.stringify(node.params)}
            : {type: node.type, params: node.params};
    }

    function toRows(tree) {
        return tree.items.map(function (node) {
            return nodeToRow(node, true);
        });
    }

    function opposite(logic) {
        return logic === 'any' ? 'all' : 'any';
    }

    /**
     * @param {Object[]} items
     * @param {String} logic
     * @return {Object} the items as one node: a single item stays as it is. A group made here is
     *  marked `auto` (not saved): it only exists to hold a different word, so it may go away again.
     */
    function asNode(items, logic) {
        return items.length === 1 ? items[0] : {type: 'group', logic: logic, auto: true, items: items};
    }

    /**
     * @param {Object} node
     * @param {String} logic
     * @return {Object[]} the items of an `auto` group joined by `logic`; anything else as it is
     */
    function unwrap(node, logic) {
        return node.auto && node.logic === logic && node.items.length ? node.items : [node];
    }

    /**
     * Switches the one "and"/"or" in front of items[index] and nothing else: every other word stays,
     * no condition and no group the admin made goes away, and a second click brings back what was
     * there. A list is joined by one word, so in a longer list the two neighbours move into a group of
     * their own: "A and B and C" becomes "A and [B or C]". Switching it back takes that group apart.
     *
     * @param {Object} list
     * @param {Number} index
     * @param {?Object} parent the list this group is in, null for the top one
     * @param {Number} max conditions one list may hold; more would be dropped on save
     * @return {Boolean} false when a list would get too long - then nothing changes
     */
    function switchWord(list, index, parent, max) {
        var other = opposite(list.logic),
            before = list.items.slice(0, index),
            after = list.items.slice(index),
            target = list,
            joined = [],
            items;

        if (list.auto && parent.logic === other) {
            // The parent already joins its items with the wanted word: split the group in two there.
            target = parent;
            items = parent.items.flatMap(function (node) {
                return node === list ? [asNode(before, list.logic), asNode(after, list.logic)] : [node];
            });
        } else if (list.items.length === 2) {
            list.logic = other;

            return true;
        } else {
            joined = unwrap(before[before.length - 1], other).concat(unwrap(after[0], other));
            items = before.slice(0, -1).concat(asNode(joined, other), after.slice(1));
        }

        if (items.length > max || joined.length > max) {
            return false;
        }
        target.items = items;

        return true;
    }

    /**
     * @param {*} value a list, or the comma-separated text countries are saved as
     * @return {String[]}
     */
    function toList(value) {
        var list = Array.isArray(value) ? value : String(value || '').split(',');

        return list.map(function (item) {
            return String(item).trim();
        }).filter(Boolean);
    }

    /**
     * @param {String} tag
     * @param {?Object} attributes `text` sets the content, on* adds a listener, the rest are attributes
     * @param {?Array} children
     * @return {HTMLElement}
     */
    function el(tag, attributes, children) {
        var node = document.createElement(tag);

        Object.keys(attributes || {}).forEach(function (name) {
            var value = attributes[name];

            if (name === 'text') {
                node.textContent = value;
            } else if (typeof value === 'function') {
                // jQuery, not addEventListener: the product suggestions fill the field with jQuery's
                // trigger(), which native listeners never hear.
                $(node).on(name.slice(2), value);
            } else if (value !== null && value !== false) {
                node.setAttribute(name, value);
            }
        });
        (children || []).forEach(function (child) {
            node.append(child);
        });

        return node;
    }

    function icon(name) {
        var svg = document.createElementNS(SVG, 'svg'),
            path = document.createElementNS(SVG, 'path');

        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        path.setAttribute('d', ICONS[name]);
        svg.append(path);

        return svg;
    }

    /**
     * @param {String} term
     * @return {Promise<String[]>} known tags starting with the term; empty when the search fails
     */
    function searchTags(term) {
        return fetch((window.BASE_URL || '') + 'tag/search?term=' + encodeURIComponent(term), {
            credentials: 'same-origin'
        }).then(function (response) {
            return response.ok ? response.json() : {items: []};
        }).then(function (data) {
            return (data.items || []).map(function (item) {
                return item.tag;
            });
        }).catch(function () {
            return [];
        });
    }

    /**
     * @param {HTMLElement} container
     * @param {Object} config Model\Segment\ConditionFormConfig::get()
     * @param {Object} tree
     * @param {Function} onChange called with the tree after every change
     */
    function mount(container, config, tree, onChange) {
        var texts = config.texts,
            history = [],
            saved = JSON.stringify(tree),
            datalists = 0,
            added = null,
            isTooLong = false,
            typesByKey = {};

        config.types.forEach(function (type) {
            typesByKey[type.type] = type;
        });

        function commit() {
            var now = JSON.stringify(tree),
                undo = container.querySelector('[data-ordo-undo]');

            if (now === saved) {
                return;
            }
            history = history.concat(saved).slice(-HISTORY_LIMIT);
            saved = now;
            if (undo) {
                undo.hidden = false;
            }
            onChange(tree);
        }

        function change(edit) {
            edit();
            commit();
            draw();
        }

        function undo() {
            saved = history.pop();
            tree = JSON.parse(saved);
            draw();
            onChange(tree);
        }

        function setParam(node, name, value) {
            if (value === '' || value.length === 0) {
                delete node.params[name];
            } else {
                node.params[name] = value;
            }
        }

        function isMissing(node, type) {
            return type.fields.some(function (field) {
                // match_mode has a default, so it is never missing.
                return !field.optional && field.name !== 'match_mode'
                    && toList(node.params[field.name]).length === 0;
            });
        }

        /**
         * Redraws one condition only: a redraw of everything while the admin leaves a field by
         * clicking a button would take that button away before the click lands.
         */
        function redrawRow(row, node, name, remove) {
            var fresh = drawRow(node, name, remove);

            row.replaceWith(fresh);

            return fresh;
        }

        function drawChips(row, node, field, name, remove, labels) {
            var values = toList(node.params[field.name]),
                all = node.params.match_mode === 'all',
                isReplaced = false,
                parts = [];

            function update(next) {
                // Taking a focused field off the page makes the browser report its change once more.
                if (isReplaced) {
                    return;
                }
                isReplaced = true;
                setParam(node, field.name, field.kind === 'tags' ? next : next.join(','));
                commit();
                redrawRow(row, node, name, remove);
            }

            values.forEach(function (value, index) {
                if (index > 0) {
                    parts.push(el('span', {class: 'ordo-cb-muted', text: all ? texts.and : texts.or}));
                }
                parts.push(el('span', {class: 'ordo-cb-chip', 'data-ordo-value': value}, [
                    labels[value] || value,
                    el('button', {
                        type: 'button',
                        'aria-label': texts.remove + ' ' + (labels[value] || value),
                        text: '×',
                        onclick: function () {
                            update(values.filter(function (other) {
                                return other !== value;
                            }));
                        }
                    })
                ]));
            });

            return {parts: parts, values: values, add: function (value) {
                if (value !== '' && !values.includes(value)) {
                    update(values.concat(value));
                }
            }};
        }

        function drawTags(row, node, field, name, remove) {
            var chips = drawChips(row, node, field, name, remove, {}),
                listId = 'ordo-cb-tags-' + ++datalists,
                list = el('datalist', {id: listId}),
                timer = null,
                input = el('input', {
                    type: 'text',
                    class: 'admin__control-text ordo-cb-add',
                    name: name + '[' + field.name + ']',
                    list: listId,
                    autocomplete: 'off',
                    placeholder: '+ ' + texts.add,
                    'aria-label': field.label,
                    onchange: function () {
                        chips.add(input.value.trim());
                    },
                    onkeydown: function (event) {
                        var next;

                        if (event.key !== 'Enter' && event.key !== ',') {
                            return;
                        }
                        event.preventDefault();
                        chips.add(input.value.trim());
                        // The row was redrawn: keep typing in its new input.
                        next = document.getElementsByName(name + '[' + field.name + ']')[0];
                        if (next) {
                            next.value = '';
                            next.focus();
                        }
                    },
                    oninput: function (event) {
                        clearTimeout(timer);
                        // Picked from the suggestions, not typed: add it right away.
                        if (event.originalEvent?.inputType === 'insertReplacementText') {
                            chips.add(input.value.trim());
                            return;
                        }
                        timer = setTimeout(function () {
                            void searchTags(input.value.trim()).then(function (tags) {
                                list.replaceChildren.apply(list, tags.map(function (tag) {
                                    return el('option', {value: tag});
                                }));
                            });
                        }, 200);
                    }
                });

            return chips.parts.concat(input, list, drawMatchMode(row, node, name, remove, chips.values.length));
        }

        /**
         * "Any of these tags"/"all of these tags" - one setting for the whole condition, so it is
         * one select and not a switch between every two tags.
         */
        function drawMatchMode(row, node, name, remove, tagCount) {
            var field = typesByKey[node.type].fields.find(function (other) {
                return other.name === 'match_mode';
            });

            if (!field || tagCount < 2) {
                return [];
            }

            return [el('select', {
                class: 'admin__control-select',
                name: name + '[match_mode]',
                'aria-label': field.label,
                onchange: function (event) {
                    node.params.match_mode = event.target.value;
                    commit();
                    redrawRow(row, node, name, remove);
                }
            }, field.options.map(function (option) {
                return el('option', {
                    value: option.value,
                    text: option.label,
                    selected: option.value === (node.params.match_mode || 'any') ? 'selected' : null
                });
            }))];
        }

        function drawList(row, node, field, name, remove) {
            var labels = {},
                chips;

            field.options.forEach(function (option) {
                labels[option.value] = option.label;
            });
            chips = drawChips(row, node, field, name, remove, labels);

            return chips.parts.concat(el('select', {
                class: 'admin__control-select ordo-cb-add',
                name: name + '[' + field.name + ']',
                'aria-label': field.label,
                onchange: function (event) {
                    chips.add(event.target.value);
                }
            }, [el('option', {value: '', text: '+ ' + texts.add})].concat(
                field.options.filter(function (option) {
                    return option.value !== '' && !chips.values.includes(option.value);
                }).map(function (option) {
                    return el('option', {value: option.value, text: option.label});
                })
            )));
        }

        function drawSelect(row, node, field, name) {
            var current = String(node.params[field.name] ?? ''),
                options = field.options.filter(function (option) {
                    return option.value !== '';
                });

            // A deleted segment/campaign/category: show its number instead of quietly choosing another.
            if (current !== '' && !options.some(function (option) {
                return option.value === current;
            })) {
                options = options.concat({value: current, label: '#' + current});
            }

            return [el('select', {
                class: 'admin__control-select',
                name: name + '[' + field.name + ']',
                'aria-label': field.label,
                onchange: function (event) {
                    setParam(node, field.name, event.target.value);
                    commit();
                    drawHint(row, node);
                }
            }, [{value: '', label: texts.choose}].concat(options).map(function (option) {
                return el('option', {
                    value: option.value,
                    text: option.label,
                    selected: option.value === current ? 'selected' : null
                });
            }))];
        }

        function drawInput(row, node, field, name) {
            var input = el('input', {
                type: field.kind === 'number' ? 'number' : 'text',
                step: field.kind === 'number' ? 'any' : null,
                min: field.kind === 'number' ? '0' : null,
                class: 'admin__control-text ordo-cb-' + field.kind,
                name: name + '[' + field.name + ']',
                placeholder: field.optional ? texts.anyProduct : null,
                autocomplete: 'off',
                'aria-label': field.label,
                value: node.params[field.name] ?? '',
                oninput: function () {
                    setParam(node, field.name, input.value.trim());
                    onChange(tree);
                    drawHint(row, node);
                },
                // One undo step per edited field, not per keystroke.
                onchange: commit
            });

            return [el('span', {class: 'ordo-cb-input'}, [input])];
        }

        function drawHint(row, node) {
            var type = typesByKey[node.type],
                old = row.querySelector('.ordo-cb-hint'),
                text = '';

            if (old) {
                old.remove();
            }
            if (type?.campaignOnly) {
                text = texts.campaignOnly;
            } else if (type && isMissing(node, type)) {
                text = texts.missing;
            }
            if (text) {
                row.querySelector('.ordo-cb-sentence').append(el('p', {class: 'ordo-cb-hint', text: text}));
            }
        }

        function drawField(row, node, field, name, remove) {
            var draw = {tags: drawTags, list: drawList, select: drawSelect}[field.kind] || drawInput;

            return draw(row, node, field, name, remove);
        }

        /**
         * @return {Array} the sentence's words and fields, in the sentence's own order
         */
        function drawSentence(row, node, type, name, remove) {
            // match_mode is the "or"/"and" between the tags, not a field of its own.
            var fields = type.fields.filter(function (field) {
                    return field.name !== 'match_mode';
                }),
                sentence = type.sentence || type.label + ' ' + fields.map(function (field, index) {
                    return '%' + (index + 1);
                }).join(' ');

            return sentence.split(/%(\d)/).reduce(function (parts, text, index) {
                if (index % 2 === 1) {
                    return fields[text - 1]
                        ? parts.concat(drawField(row, node, fields[text - 1], name, remove))
                        : parts;
                }

                return text.trim() === '' ? parts : parts.concat(el('span', {text: text.trim()}));
            }, []);
        }

        function removeButton(label, remove) {
            return el('button', {
                type: 'button', class: 'ordo-cb-remove', 'aria-label': label, title: label, onclick: remove
            }, [icon('trash')]);
        }

        function drawRow(node, name, remove) {
            var type = typesByKey[node.type],
                row = el('div', {class: 'ordo-cb-row' + (node === added ? ' is-new' : ''), 'data-ordo-condition': node.type}),
                sentence = el('div', {class: 'ordo-cb-sentence'});

            row.append(icon(ICON_BY_TYPE[node.type] || 'star'), sentence, removeButton(texts.removeCondition, remove));
            // A type whose extension was switched off: show its name, keep its data.
            sentence.append.apply(sentence, type
                ? drawSentence(row, node, type, name, remove)
                : [el('span', {text: node.type})]);
            drawHint(row, node);

            return row;
        }

        function drawGroup(node, name, remove, parent) {
            return el('div', {class: 'ordo-cb-group', 'data-ordo-condition': 'group', 'data-ordo-logic': node.logic}, [
                el('div', {class: 'ordo-cb-group-head'}, [
                    el('strong', {text: node.logic === 'any' ? texts.groupAny : texts.groupAll}),
                    removeButton(texts.removeGroup, remove)
                ])
            ].concat(drawItems(node, name + '[items]', parent), drawAddButtons(node, false)));
        }

        function drawItems(list, name, parent) {
            if (list.items.length === 0) {
                return [el('p', {class: 'ordo-cb-muted', text: list === tree ? texts.empty : texts.emptyGroup})];
            }

            return list.items.reduce(function (parts, node, index) {
                var itemName = name + '[' + index + ']',
                    draw = node.type === 'group' ? drawGroup : drawRow;

                if (index > 0) {
                    parts.push(el('button', {
                        type: 'button',
                        class: 'ordo-cb-logic ordo-cb-logic-' + list.logic,
                        title: texts.switchLogic,
                        text: list.logic === 'any' ? texts.or : texts.and,
                        onclick: function () {
                            change(function () {
                                if (!switchWord(list, index, parent, config.maxConditions)) {
                                    isTooLong = true;
                                }
                            });
                        }
                    }));
                }

                return parts.concat(draw(node, itemName, function () {
                    change(function () {
                        list.items = list.items.filter(function (other) {
                            return other !== node;
                        });
                    });
                }, list));
            }, []);
        }

        function drawAddButtons(list, isTopLevel) {
            var full = list.items.length >= config.maxConditions,
                buttonClass = isTopLevel ? 'ordo-cb-button' : 'ordo-cb-link';

            return el('div', {class: 'ordo-cb-actions'}, [
                el('button', {
                    type: 'button',
                    class: buttonClass,
                    disabled: full ? 'disabled' : null,
                    'data-ordo-add-condition': isTopLevel ? 'top' : 'group',
                    text: isTopLevel ? '+ ' + texts.addCondition : '+ ' + texts.addToGroup,
                    onclick: function () {
                        openPicker(list);
                    }
                }),
                el('button', {
                    type: 'button',
                    class: buttonClass,
                    disabled: full ? 'disabled' : null,
                    'data-ordo-add-group': isTopLevel ? 'top' : 'group',
                    text: '+ ' + texts.addGroup,
                    onclick: function () {
                        change(function () {
                            list.items.push({
                                type: 'group', logic: opposite(list.logic), items: []
                            });
                        });
                    }
                })
            ].concat(
                full || (isTopLevel && isTooLong) ? el('span', {class: 'ordo-cb-muted', text: texts.limit}) : [],
                isTopLevel ? el('button', {
                    type: 'button',
                    class: 'ordo-cb-link',
                    'data-ordo-undo': '1',
                    hidden: history.length ? null : 'hidden',
                    text: texts.undo,
                    onclick: undo
                }) : []
            ));
        }

        function addCondition(list, type) {
            var field;

            added = {type: type, params: {}};
            change(function () {
                list.items.push(added);
            });
            field = container.querySelector('.ordo-cb-row.is-new input, .ordo-cb-row.is-new select');
            added = null;
            if (field) {
                field.focus();
            }
        }

        function openPicker(list) {
            var results = el('div', {class: 'ordo-cb-picker-list'}),
                search = el('input', {
                    type: 'search',
                    class: 'admin__control-text ordo-cb-search',
                    placeholder: texts.search,
                    'aria-label': texts.search,
                    oninput: show
                }),
                picker = el('dialog', {
                    class: 'ordo-cb-picker',
                    'aria-label': texts.addCondition,
                    onclose: function () {
                        picker.remove();
                    },
                    onclick: function (event) {
                        // Only a click on the backdrop targets the dialog itself.
                        if (event.target === picker) {
                            close();
                        }
                    }
                }, [
                    el('div', {class: 'ordo-cb-picker-head'}, [
                        search,
                        el('button', {type: 'button', class: 'ordo-cb-link', text: texts.close, onclick: close})
                    ]),
                    results
                ]);

            function close() {
                picker.remove();
            }

            function show() {
                var term = search.value.trim().toLowerCase(),
                    groups = config.menu.map(function (group) {
                        return {
                            label: group.label,
                            items: group.items.filter(function (item) {
                                return [group.label, item.label, typesByKey[item.type].label, typesByKey[item.type].sentence]
                                    .join(' ').toLowerCase().includes(term);
                            })
                        };
                    }).filter(function (group) {
                        return group.items.length > 0;
                    });

                results.replaceChildren.apply(results, groups.length ? groups.map(function (group) {
                    return el('section', {}, [el('h3', {text: group.label})].concat(group.items.map(function (item) {
                        return el('button', {
                            type: 'button',
                            'data-ordo-condition-type': item.type,
                            onclick: function () {
                                close();
                                addCondition(list, item.type);
                            }
                        }, [icon(ICON_BY_TYPE[item.type] || 'star'), el('span', {text: item.label})]);
                    })));
                }) : [el('p', {class: 'ordo-cb-muted', text: texts.nothingFound})]);
            }

            show();
            container.append(picker);
            if (picker.showModal) {
                picker.showModal();
            } else {
                picker.setAttribute('open', 'open');
            }
            search.focus();
        }

        function draw() {
            container.replaceChildren.apply(
                container,
                drawItems(tree, 'conditions[conditions]', null).concat(drawAddButtons(tree, true))
            );
            isTooLong = false;
        }

        draw();
    }

    return {
        fromRows: fromRows,
        toRows: toRows,
        switchWord: switchWord,
        mount: mount
    };
});
