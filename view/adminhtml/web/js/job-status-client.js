/**
 * What the two "queued job" panels (background-job-status.js, segment-audience-size.js) share when
 * talking to their status endpoints: asking for the status and telling whether to keep polling.
 */
define([], function () {
    'use strict';

    return {
        /**
         * @param {String} status
         * @return {Boolean}
         */
        isPending: function (status) {
            return status === 'queued' || status === 'running';
        },

        /**
         * @param {String} url
         * @return {Promise<?Object>} the parsed status, or null on any failure
         */
        fetchStatus: function (url) {
            return fetch(url, {credentials: 'same-origin'})
                .then(function (response) {
                    return response.ok ? response.json() : null;
                })
                .catch(function () {
                    return null;
                });
        }
    };
});
