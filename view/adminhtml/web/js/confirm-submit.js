/**
 * Asks before a form is sent. On the form:
 * data-mage-init='{"Ordo_Automation/js/confirm-submit": {"content": "Sure?"}}'
 */
define(['Magento_Ui/js/modal/confirm'], function (confirm) {
    'use strict';

    /**
     * @param {{content: String}} config content is HTML
     * @param {HTMLFormElement} form
     */
    return function (config, form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            confirm({
                content: config.content,
                actions: {
                    confirm: function () {
                        // The native method, so this handler doesn't run again.
                        form.submit();
                    }
                }
            });
        });
    };
});
