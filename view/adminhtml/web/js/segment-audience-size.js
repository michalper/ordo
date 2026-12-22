/**
 * "Estimated Audience Size" panel (audiencesize.phtml). Counting a segment can take minutes on a
 * big store, so nothing is counted in the browser's request: "Refresh" POSTs to
 * Controller\Adminhtml\Segment\AudienceSize, which only queues a recount (or, when the segment was
 * counted moments ago or is already being counted, answers with what is stored) and returns at
 * once. While a recount is queued/running this panel polls Controller\Adminhtml\Segment\
 * AudienceSizeStatus - one primary-key read per poll - every 3 s, then 5 s, then 10 s, and stops
 * once the stored count is newer than the one it started from, when the page is left, or after
 * POLL_TIMEOUT_MS (then it says to check back later). Plain fetch(), not $.ajax() - same idiom as
 * segment-sku-autocomplete.js/free-gift-offer-form.js elsewhere in this module.
 *
 * Also tracks whether the page has any unsaved edit since load: the count is always resolved from
 * the segment's *saved* conditions, so an admin who edits a condition then clicks Refresh without
 * saving first would otherwise see a number that still reflects the old, saved definition. Any
 * input/change anywhere on the page outside this panel (and outside the unrelated bulk-actions
 * panel) marks the page dirty and shows a warning next to the count; it only ever needs to turn
 * on, never back off, within one edit session (saving reloads the page).
 */
define([
    'jquery',
    'Ordo_Automation/js/job-status-client',
    'domReady!'
], function ($, jobStatusClient) {
    'use strict';

    // 3 polls at 3 s, 3 at 5 s, then every 10 s.
    var POLL_DELAYS_MS = [3000, 3000, 3000, 5000, 5000, 5000, 10000],
        POLL_TIMEOUT_MS = 600000,
        MSG_RECALCULATING = 'Recalculating...',
        MSG_FAILED = 'Could not calculate audience size.',
        MSG_STILL_RUNNING = 'Still recalculating - check back later.',
        MSG_NOT_CALCULATED = 'Not calculated yet',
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
        },
        isDirty = false,
        activePoll = null;

    /**
     * @param {Number} attempt 0-based poll number
     * @return {Number}
     */
    function pollDelay(attempt) {
        return POLL_DELAYS_MS[Math.min(attempt, POLL_DELAYS_MS.length - 1)];
    }

    /**
     * Shows a stored, idle status: the count and when it was computed.
     *
     * @param {jQuery} $panel
     * @param {{size: ?Number, computed_at: ?String}} data
     */
    function renderStored($panel, data) {
        var $value = $panel.find('[data-audience-size-value]');

        $panel.data('audienceSizeComputedAt', data.computed_at || '');

        if (typeof data.size !== 'number') {
            $value.text(MSG_NOT_CALCULATED);

            return;
        }

        $value.text(data.size + ' customer(s)' + (data.computed_at ? ' (as of ' + data.computed_at + ' UTC)' : ''));
    }

    /**
     * @param {jQuery} $panel
     * @param {String} text
     */
    function finish($panel, text) {
        if (text !== null) {
            $panel.find('[data-audience-size-value]').text(text);
        }

        $panel.find('[data-audience-size-refresh]').prop('disabled', false);
        activePoll = null;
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

        if (data && jobStatusClient.isPending(data.status)) {
            poll.attempt++;

            return 'pending';
        }

        if (data?.computed_at && data.computed_at !== poll.baseline) {
            renderStored(poll.$panel, data);
            finish(poll.$panel, null);

            return 'done';
        }

        // Idle again without a newer count: the recount failed (or the segment is gone).
        finish(poll.$panel, MSG_FAILED);

        return 'failed';
    }

    /**
     * @param {Object} poll {$panel, statusUrl, baseline, startedAt, attempt, timer, stopped}
     * @return {Promise<String>} how polling ended: done/failed/timeout/stopped
     */
    function pollOnce(poll) {
        if (timers.now() - poll.startedAt >= POLL_TIMEOUT_MS) {
            finish(poll.$panel, MSG_STILL_RUNNING);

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

    /**
     * Shows "Recalculating..." and polls until the stored count is newer than the one shown now.
     *
     * @param {jQuery} $panel
     * @return {Promise<String>}
     */
    function startPolling($panel) {
        stopPolling();

        $panel.find('[data-audience-size-value]').text(MSG_RECALCULATING);
        $panel.find('[data-audience-size-refresh]').prop('disabled', true);

        activePoll = {
            $panel: $panel,
            statusUrl: $panel.data('audienceSizeStatusUrl')
                + '?segment_id=' + encodeURIComponent($panel.data('segmentId')),
            baseline: $panel.data('audienceSizeComputedAt') || '',
            startedAt: timers.now(),
            attempt: 0,
            timer: null,
            stopped: false
        };

        return pollOnce(activePoll);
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
     * @param {jQuery} $panel the .ordo-audience-size-panel wrapper
     * @return {Promise}
     */
    function refresh($panel) {
        var $button = $panel.find('[data-audience-size-refresh]');

        $button.prop('disabled', true);

        // POST with the admin form key: queuing a recount changes the segment's state, and
        // Magento's admin CSRF check silently 302s a POST without form_key to the dashboard - see
        // template-test-send.js's identical comment.
        return fetch($panel.data('audienceSizeUrl'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: new URLSearchParams({
                segment_id: String($panel.data('segmentId')),
                form_key: window.FORM_KEY || ''
            }).toString()
        })
            .then(function (response) {
                return response.ok ? response.json() : null;
            })
            .catch(function () {
                return null;
            })
            .then(function (data) {
                if (data && jobStatusClient.isPending(data.status)) {
                    return 'pending';
                }

                if (data?.status === 'idle') {
                    renderStored($panel, data);
                    finish($panel, null);

                    return 'done';
                }

                finish($panel, MSG_FAILED);

                return 'failed';
            })
            .then(function (outcome) {
                return outcome === 'pending' ? startPolling($panel) : outcome;
            });
    }

    /**
     * @param {jQuery} $panel the .ordo-audience-size-panel wrapper
     */
    function markDirty($panel) {
        if (isDirty) {
            return;
        }

        isDirty = true;
        $panel.find('[data-audience-size-unsaved-warning]').show();
    }

    /**
     * Page load: show what is stored, and keep polling if a recount is already queued/running.
     *
     * @param {jQuery} $panel
     * @return {?Promise<String>}
     */
    function init($panel) {
        var size = $panel.data('audienceSizeSize');

        if (!$panel.length) {
            return null;
        }

        renderStored($panel, {
            size: typeof size === 'number' ? size : null,
            computed_at: $panel.data('audienceSizeComputedAt') || null
        });

        return jobStatusClient.isPending($panel.data('audienceSizeStatus')) ? startPolling($panel) : null;
    }

    $('[data-audience-size-refresh]').on('click', function () {
        // `void`: refresh() never rejects (every failure is caught and shown); returned only so
        // the tests can await the render it drives.
        void refresh($(this).closest('.ordo-audience-size-panel'));
    });

    $(document).on('input change', function (e) {
        var $target = $(e.target);

        if ($target.closest('.ordo-audience-size-panel, .ordo-bulk-actions-panel').length) {
            return;
        }

        markDirty($('.ordo-audience-size-panel'));
    });

    $(window).on('pagehide beforeunload', stopPolling);

    void init($('.ordo-audience-size-panel'));

    // Exposed for Test/js/segment-audience-size.test.js - see segment-group-modal.js's own return
    // statement for why this is safe (side-effect-only module, nothing else requires() its return
    // value).
    return {
        refresh: refresh,
        markDirty: markDirty,
        init: init,
        startPolling: startPolling,
        stopPolling: stopPolling,
        pollDelay: pollDelay,
        timers: timers,
        POLL_TIMEOUT_MS: POLL_TIMEOUT_MS
    };
});
