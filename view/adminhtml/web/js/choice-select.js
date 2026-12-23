/**
 * Lets a long <select> be chosen from Ordo's grouped menu: a button with the icon and name of the
 * current choice takes its place. The select stays in the page, hidden, and keeps the value, so code
 * that reads it, sets it or listens for its changes works as before.
 */
define(['jquery', 'Ordo_Automation/js/ordo-dom', 'Ordo_Automation/js/choice-menu'], function ($, dom, choiceMenu) {
    'use strict';

    /**
     * @param {jQuery} $select
     * @param {Object} options see choiceMenu.open(); choices the select doesn't have are left out
     */
    return function ($select, options) {
        var groups = options.groups.map(function (group) {
                return {
                    label: group.label,
                    items: group.items.filter(function (item) {
                        return $select.find('option').is(function () {
                            return this.value === item.value;
                        });
                    })
                };
            }),
            button = dom.el('button', {
                type: 'button',
                class: 'ordo-choice-button',
                title: options.title,
                onclick: function () {
                    choiceMenu.open(document.body, $.extend({}, options, {
                        groups: groups,
                        onChoose: function (value) {
                            if (value !== $select.val()) {
                                $select.val(value).trigger('change');
                            }
                            button.focus();
                        }
                    }));
                }
            });

        function show() {
            button.replaceChildren(
                choiceMenu.icon($select.val()),
                dom.el('span', {text: $select.find('option:selected').text()})
            );
        }

        $select.prop('hidden', true).after(button).on('change', show);
        show();
    };
});
