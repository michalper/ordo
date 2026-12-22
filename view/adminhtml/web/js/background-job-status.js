/**
 * Status line next to a queued store-wide admin job's "run now" button
 * (templates/background_job/status.phtml). The button only queues the job; while it is queued or
 * running this polls the job's status endpoint - one primary-key read per poll - every 3 s, then
 * 5 s, then 10 s, and stops when the job is idle again, when the page is left, or after
 * POLL_TIMEOUT_MS (then it says to check back later). Same backoff and timer idiom as
 * segment-audience-size.js.
 */

/**
 * @param {jQuery} $panel
 * @param {String} text
 */
function setBackgroundJobText($panel, text) {
    $panel.find('[data-background-job-text]').text(text);
}

define([
    'jquery',
    'Ordo_Automation/js/job-status-client',
    'domReady!'
], function ($, jobStatusClient) {
    'use strict';

    // 3 polls at 3 s, 3 at 5 s, then every 10 s.
    const POLL_DELAYS_MS = [3000, 3000, 3000, 5000, 5000, 5000, 10000],
        POLL_TIMEOUT_MS = 600000,
        MSG_QUEUED = 'Queued - it runs in the background, you can leave this page.',
        MSG_RUNNING = 'Running in the background...',
        MSG_STILL_RUNNING = 'Still running - check back later.',
        MSG_NEVER_RUN = 'Not run from this page yet.',
        MSG_STATUS_UNKNOWN = 'Could not load the status - reload the page to check.',
        // Swappable by the tests, so polling can be driven without real waiting.
        timers = {
            setTimeout: function (fn, ms) {
                return window.setTimeout(fn, ms);
            },
            clearTimeout: function (id) {
                window.clearTimeout(id);
            },
            now: function () {
                return Date.now();
            }
        };
    let activePoll = null;

    /**
     * @param {Number} attempt 0-based poll number
     * @return {Number}
     */
    function pollDelay(attempt) {
        return POLL_DELAYS_MS[Math.min(attempt, POLL_DELAYS_MS.length - 1)];
    }

    /**
     * @param {{status: String, finished_at: ?String, result: ?String}} data
     * @return {String}
     */
    function statusText(data) {
        if (data.status === 'queued') {
            return MSG_QUEUED;
        }

        if (data.status === 'running') {
            return MSG_RUNNING;
        }

        if (!data.finished_at) {
            return MSG_NEVER_RUN;
        }

        return 'Last run from this page: ' + data.finished_at + ' UTC' + (data.result ? ' - ' + data.result : '');
    }

    /**
     * @param {Object} poll see pollOnce()
     * @param {?Object} data the status endpoint's answer, null when it failed
     * @return {String} done/failed/stopped, or 'pending' to poll again
     */
    function handleAnswer(poll, data) {
        if (poll.stopped) {
            return 'stopped';
        }

        if (!data) {
            setBackgroundJobText(poll.$panel, MSG_STATUS_UNKNOWN);
            activePoll = null;

            return 'failed';
        }

        setBackgroundJobText(poll.$panel, statusText(data));

        if (jobStatusClient.isPending(data.status)) {
            poll.attempt++;

            return 'pending';
        }

        activePoll = null;

        return 'done';
    }

    /**
     * @param {Object} poll {$panel, statusUrl, startedAt, attempt, timer, stopped}
     * @return {Promise<String>} how polling ended: done/failed/timeout/stopped
     */
    function pollOnce(poll) {
        if (timers.now() - poll.startedAt >= POLL_TIMEOUT_MS) {
            setBackgroundJobText(poll.$panel, MSG_STILL_RUNNING);
            activePoll = null;

            return Promise.resolve('timeout');
        }

        return new Promise(function (resolve) {
            poll.timer = timers.setTimeout(resolve, pollDelay(poll.attempt));
        }).then(function () {
            return poll.stopped ? null : jobStatusClient.fetchStatus(poll.statusUrl);
        }).then(function (data) {
            return handleAnswer(poll, data);
        }).then(function (outcome) {
            return outcome === 'pending' ? pollOnce(poll) : outcome;
        });
    }

    function stopPolling() {
        if (activePoll === null) {
            return;
        }

        activePoll.stopped = true;
        timers.clearTimeout(activePoll.timer);
        activePoll = null;
    }

    /**
     * @param {jQuery} $panel
     * @return {Promise<String>}
     */
    function startPolling($panel) {
        stopPolling();

        activePoll = {
            $panel: $panel,
            statusUrl: $panel.data('backgroundJobStatusUrl'),
            startedAt: timers.now(),
            attempt: 0,
            timer: null,
            stopped: false
        };

        return pollOnce(activePoll);
    }

    /**
     * Page load: show the rendered status, and poll while the job is queued/running.
     *
     * @param {jQuery} $panel
     * @return {?Promise<String>}
     */
    function init($panel) {
        if (!$panel.length) {
            return null;
        }

        const data = {
            status: String($panel.data('backgroundJobStatus') || ''),
            finished_at: $panel.data('backgroundJobFinishedAt') || null,
            result: $panel.data('backgroundJobResult') || null
        };
        setBackgroundJobText($panel, statusText(data));

        return jobStatusClient.isPending(data.status) ? startPolling($panel) : null;
    }

    $(window).on('pagehide beforeunload', stopPolling);

    void init($('.ordo-background-job'));

    // Exposed for Test/js/background-job-status.test.js (side-effect-only module, nothing else
    // requires() its return value).
    return {
        init: init,
        startPolling: startPolling,
        stopPolling: stopPolling,
        pollDelay: pollDelay,
        timers: timers,
        POLL_TIMEOUT_MS: POLL_TIMEOUT_MS
    };
});
