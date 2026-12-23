/**
 * "Bulk actions on current members" on the segment form (bulkactions.phtml): choose an action from the
 * menu, fill in its value, confirm. The controller only queues it.
 */
define([
    'jquery',
    'Ordo_Automation/js/ordo-dom',
    'Ordo_Automation/js/choice-menu',
    'Magento_Ui/js/modal/confirm',
    'domReady!'
], function ($, dom, choiceMenu, confirm) {
    'use strict';

    var ICON_BY_ACTION = {
        add_tag: 'tag', remove_tag: 'tag', add_points: 'star', add_loyalty_points: 'medal',
        assign_lead_routing_rule: 'users'
    };

    /**
     * @param {jQuery} $panel
     */
    function init($panel) {
        var config = $panel.data('bulkActions'),
            form = $panel.find('form')[0],
            $name = $panel.find('[data-bulk-action-name]'),
            labels = {};

        config.menu.forEach(function (group) {
            group.items.forEach(function (item) {
                item.icon = ICON_BY_ACTION[item.value];
                labels[item.value] = item.label;
            });
        });

        function choose(action) {
            form.elements.action_type.value = action;
            $name.prop('hidden', false).empty().append(dom.icon(ICON_BY_ACTION[action]), labels[action]);
            $panel.find('[data-bulk-action-field]').each(function () {
                var isUsed = $(this).data('bulkActionField').split(' ').includes(action);

                $(this).prop({hidden: !isUsed, disabled: !isUsed});
            });
            $panel.find('[type="submit"]').prop('hidden', false);
            $panel.find('[data-bulk-action-choose]').text(config.texts.chooseAnother);
            $panel.find('[data-bulk-action-field]:enabled').trigger('focus');
        }

        $panel.find('[data-bulk-action-choose]').on('click', function () {
            choiceMenu.open($panel[0], $.extend({groups: config.menu, onChoose: choose}, config.texts));
        });

        $(form).on('submit', function (event) {
            var value = $panel.find('[data-bulk-action-field]:enabled').val();

            event.preventDefault();
            confirm({
                // The widget takes HTML, and the value is whatever was typed.
                title: $('<i>').text(labels[form.elements.action_type.value] + (value ? ': ' + value : '')).html(),
                content: config.texts.confirm,
                actions: {
                    confirm: function () {
                        // The native method, so this handler doesn't run again.
                        form.submit();
                    }
                }
            });
        });
    }

    $('.ordo-bulk-actions-panel').each(function () {
        init($(this));
    });
});
