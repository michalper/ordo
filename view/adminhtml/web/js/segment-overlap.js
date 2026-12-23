/**
 * Segment Overlap page (view/adminhtml/templates/segment/overlap.phtml,
 * Controller\Adminhtml\Segment\Overlap) - on "Compare", fetches
 * Controller\Adminhtml\Segment\OverlapCompute with the two picked segment ids and renders the
 * sizes/intersection/unique-remainder counts it returns. Plain fetch(), not $.ajax() - same idiom
 * as segment-audience-size.js/segment-sku-autocomplete.js elsewhere in this module.
 */

/**
 * @param {jQuery} $panel the .ordo-segment-overlap wrapper
 * @param {Function} $t mage/translate
 * @return {Promise}
 */
function compute($panel, $t) {
    const segmentIdA = $panel.find('[data-overlap-segment="a"]').val(),
        segmentIdB = $panel.find('[data-overlap-segment="b"]').val(),
        $result = $panel.find('[data-overlap-result]'),
        $error = $panel.find('[data-overlap-error]'),
        $button = $panel.find('[data-overlap-compute]'),
        url = $panel.data('overlapComputeUrl');

    $error.hide();
    $result.hide();

    if (!segmentIdA || !segmentIdB) {
        $error.text($t('Pick two segments first.')).show();
        return Promise.resolve();
    }

    $button.prop('disabled', true);

    return fetch(
        url + '?segment_id_a=' + encodeURIComponent(segmentIdA) + '&segment_id_b=' + encodeURIComponent(segmentIdB),
        {credentials: 'same-origin'}
    )
        .then(function (response) {
            return response.ok ? response.json() : null;
        })
        .then(function (data) {
            if (!data || data.error) {
                $error.text(data?.error ? data.error : $t('Could not compare the segments. Try again.')).show();
                return;
            }

            $panel.find('[data-overlap-size-a]').text(data.size_a);
            $panel.find('[data-overlap-size-b]').text(data.size_b);
            $panel.find('[data-overlap-intersection]').text(data.intersection);
            $panel.find('[data-overlap-unique-a]').text(data.unique_a);
            $panel.find('[data-overlap-unique-b]').text(data.unique_b);
            $result.show();
        })
        .catch(function () {
            $error.text($t('Could not compare the segments. Try again.')).show();
        })
        .finally(function () {
            $button.prop('disabled', false);
        });
}

define([
    'jquery',
    'mage/translate',
    'domReady!'
], function ($, $t) {
    'use strict';

    $('[data-overlap-compute]').on('click', function () {
        // `void`: compute()'s own chain ends in .catch().finally(), so the promise it hands back
        // can't reject and there's nothing left for a click handler to do with it. Returned only
        // so the tests can await the render it drives.
        void compute($(this).closest('.ordo-segment-overlap'), $t);
    });

    // Exposed for Test/js/segment-overlap.test.js - see segment-sku-autocomplete.js's own return
    // statement for why this is safe (side-effect-only module, nothing else requires() its return
    // value).
    return {
        compute: function ($panel) {
            return compute($panel, $t);
        }
    };
});
