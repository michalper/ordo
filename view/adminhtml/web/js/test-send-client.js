/**
 * What the Template Test Send page (template-test-send.js) and the "Send test" button in the flow
 * editor (campaign-flow-editor.js) share: posting to Controller\Adminhtml\TemplateTestSend\Send
 * and showing its {success, message} answer.
 */
define(['mage/translate'], function ($t) {
    'use strict';

    return {
        /**
         * @param {String} url
         * @param {URLSearchParams} params
         * @param {jQuery} $button switched off while sending
         * @param {jQuery} $result gets the message and the class <resultClass>-success or -error
         * @param {String} resultClass
         * @return {Promise} never rejects
         */
        send: function (url, params, $button, $result, resultClass) {
            function show(success, message) {
                $result.text(message || $t('The test send failed.'))
                    .toggleClass(resultClass + '-success', success)
                    .toggleClass(resultClass + '-error', !success)
                    .show();
            }

            // Without it Magento answers with a redirect to the dashboard, which looks here just
            // like a failed send.
            params.set('form_key', window.FORM_KEY || '');
            $button.prop('disabled', true);
            $result.hide();

            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: params.toString()
            })
                .then(function (response) {
                    return response.ok ? response.json() : null;
                })
                .then(function (data) {
                    show(Boolean(data?.success), data?.message);
                })
                .catch(function () {
                    show(false);
                })
                .finally(function () {
                    $button.prop('disabled', false);
                });
        }
    };
});
