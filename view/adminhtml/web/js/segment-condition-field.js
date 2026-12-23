/**
 * Puts the condition editor (segment-condition-builder.js) into the segment form: reads the saved
 * conditions from the form's data source and writes every change back to it, in the row shape
 * Model\Segment\SegmentSaveProcessor has always received. The form then posts them like any field.
 */
define([
    'jquery',
    'uiElement',
    'Ordo_Automation/js/segment-condition-builder',
    'Ordo_Automation/js/segment-audience-size',
    'Ordo_Automation/js/segment-sku-autocomplete'
], function ($, Element, builder, audienceSize) {
    'use strict';

    return Element.extend({
        defaults: {
            template: 'Ordo_Automation/segment/condition-builder'
        },

        /**
         * @param {HTMLElement} container
         */
        mountBuilder: function (container) {
            var source = this.source,
                config = JSON.parse(document.getElementById('ordo-segment-condition-config').textContent),
                tree = builder.fromRows(
                    source.get('data.conditions.conditions'),
                    source.get('data.condition_logic')
                );

            function write(changed) {
                source.set('data.condition_logic', changed.logic);
                source.set('data.conditions', {conditions: builder.toRows(changed)});
            }

            write(tree);
            audienceSize.setDefinitionReader(function () {
                return {
                    conditions: source.get('data.conditions.conditions'),
                    condition_logic: source.get('data.condition_logic'),
                    website_ids: source.get('data.website_ids') || []
                };
            });
            builder.mount(container, config, tree, function (changed) {
                write(changed);
                audienceSize.markChanged($('.ordo-audience-size-panel'));
            });
        }
    });
});
