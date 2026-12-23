/**
 * Template Test Send page (view/adminhtml/templates/templatetestsend/index.phtml,
 * Controller\Adminhtml\TemplateTestSend\{Index,Send}) - toggles which fields are visible per
 * picked channel (message for email/sms, template+params for whatsapp), then posts to Send.php
 * on submit and renders back whatever {success, message} it returns. Plain fetch(), not
 * $.ajax() - same idiom as segment-overlap.js/segment-audience-size.js elsewhere in this module.
 */
/**
 * @param {jQuery} $panel the .ordo-template-test-send wrapper
 */
function syncVisibleFields($panel) {
    var channel = $panel.find('[data-test-send-channel]').val();

    $panel.find('[data-test-send-field="message"]').toggle(channel === 'email' || channel === 'sms');
    $panel.find('[data-test-send-field="whatsapp"]').toggle(channel === 'whatsapp');
}

/**
 * @param {jQuery} $panel the .ordo-template-test-send wrapper
 * @param {{send: Function}} testSendClient
 * @return {Promise}
 */
function submit($panel, testSendClient) {
    var url = $panel.data('testSendUrl'),
        channel = $panel.find('[data-test-send-channel]').val(),
        $result = $panel.find('[data-test-send-result]'),
        $button = $panel.find('[data-test-send-submit]'),
        params = new URLSearchParams({
            channel: channel,
            to: $panel.find('[data-test-send-to]').val() || '',
            message: $panel.find('[data-test-send-message]').val() || '',
            template_id: $panel.find('[data-test-send-template]').val() || '',
            params: $panel.find('[data-test-send-params]').val() || '',
            // Send.php is a real HttpPostActionInterface controller, so Magento's own admin CSRF
            // check (form_key) rejects this POST without it - not with an error this fetch() can
            // see either: it silently 302s to the dashboard instead, which response.ok/.json()
            // can't tell apart from a real failure. window.FORM_KEY is the same global every
            // real admin form page already renders it into.
            form_key: window.FORM_KEY || ''
        });

    return testSendClient.send(url, params, $button, $result, 'ordo-template-test-send-result');
}

define([
    'jquery',
    'Ordo_Automation/js/test-send-client',
    'domReady!'
], function ($, testSendClient) {
    'use strict';

    $('[data-test-send-channel]').on('change', function () {
        syncVisibleFields($(this).closest('.ordo-template-test-send'));
    });

    $('[data-test-send-submit]').on('click', function () {
        // `void`: submit()'s own chain ends in .catch().finally(), so the promise it hands back
        // can't reject and there's nothing left for a click handler to do with it. Returned only
        // so the tests can await the render it drives.
        void submit($(this).closest('.ordo-template-test-send'), testSendClient);
    });

    $('.ordo-template-test-send').each(function () {
        syncVisibleFields($(this));
    });

    // Exposed for Test/js/template-test-send.test.js - see segment-sku-autocomplete.js's own return
    // statement for why this is safe (side-effect-only module, nothing else requires() its return
    // value).
    return {
        syncVisibleFields: syncVisibleFields,
        submit: function ($panel) {
            return submit($panel, testSendClient);
        }
    };
});
