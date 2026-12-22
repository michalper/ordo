/**
 * What the two "queued job" panels (background-job-status.js, segment-audience-size.js) share when
 * talking to their status endpoints: one round of polling, and telling whether a job is still going.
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
         * One round of polling: waits, asks for the status (unless polling was stopped in the
         * meantime), lets the panel handle the answer and, on 'pending', starts the next round.
         *
         * @param {{statusUrl: String, stopped: Boolean, timer: *}} poll gets the timer's id
         * @param {{setTimeout: Function}} timers
         * @param {Number} delayMs
         * @param {Function} handleAnswer (poll, parsed status or null when stopped/failed) => outcome
         * @param {Function} pollAgain (poll) => Promise of the final outcome
         * @return {Promise<String>} the final outcome
         */
        nextPoll: function (poll, timers, delayMs, handleAnswer, pollAgain) {
            return new Promise(function (resolve) {
                poll.timer = timers.setTimeout(resolve, delayMs);
            }).then(function () {
                return poll.stopped ? null : fetch(poll.statusUrl, {credentials: 'same-origin'});
            }).then(function (response) {
                return response?.ok ? response.json() : null;
            }).catch(function () {
                return null;
            }).then(function (data) {
                return handleAnswer(poll, data);
            }).then(function (outcome) {
                return outcome === 'pending' ? pollAgain(poll) : outcome;
            });
        }
    };
});
