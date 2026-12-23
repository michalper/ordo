/**
 * "How many customers" line at the top of the segment form (audiencesize.phtml).
 *
 * Counting can take minutes on a big store, so the browser never waits for it: "Count customers"
 * POSTs a request that only queues the count and then this module polls a status endpoint, one
 * primary-key read per poll. What is counted depends on the form:
 *  - saved and untouched: the segment itself (AudienceSize/AudienceSizeStatus). The result is stored
 *    with the list of its customers, which "Show customers" opens;
 *  - new, or with changed conditions or websites: what is on the screen (CountPreview/
 *    CountPreviewStatus). Nothing is saved, so there is a number but no list.
 */
define([
    'jquery',
    'Ordo_Automation/js/job-status-client',
    'domReady!'
], function ($, jobStatusClient) {
    'use strict';

    // 3 polls at 1 s (most counts are quick), 3 at 3 s, 3 at 5 s, then every 10 s.
    var POLL_DELAYS_MS = [1000, 1000, 1000, 3000, 3000, 3000, 5000, 5000, 5000, 10000],
        POLL_TIMEOUT_MS = 600000,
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
        readDefinition = null,
        isChanged = false,
        activePoll = null;

    /**
     * @param {Number} attempt 0-based poll number
     * @return {Number}
     */
    function pollDelay(attempt) {
        return POLL_DELAYS_MS[Math.min(attempt, POLL_DELAYS_MS.length - 1)];
    }

    /**
     * @param {jQuery} $panel
     * @param {{value: ?String, hint: String, hasList: Boolean, isBusy: Boolean}} view a null value
     *  keeps the one on the page
     */
    function render($panel, view) {
        if (view.value !== null) {
            $panel.find('[data-audience-size-value]').text(view.value);
        }
        $panel.find('[data-audience-size-hint]').text(view.hint);
        $panel.find('[data-audience-size-refresh]').prop('disabled', Boolean(view.isBusy));
        $panel.find('[data-audience-size-customers]').prop('hidden', !view.hasList);
    }

    /**
     * @param {jQuery} $panel
     * @param {Number} size
     * @return {String}
     */
    function sizeText($panel, size) {
        return texts($panel).size.replace('%1', size.toLocaleString());
    }

    function texts($panel) {
        return $panel.data('audienceSizeTexts');
    }

    /**
     * @param {String} computedAt UTC, 'YYYY-MM-DD HH:MM:SS'
     * @return {String} in the time zone and format of the browser
     */
    function localTime(computedAt) {
        return new Date(computedAt.replace(' ', 'T') + 'Z')
            .toLocaleString([], {dateStyle: 'medium', timeStyle: 'short'});
    }

    /**
     * The stored count of the saved segment.
     *
     * @param {jQuery} $panel
     * @param {{size: ?Number, computed_at: ?String}} data
     */
    function renderStored($panel, data) {
        var isCounted = typeof data.size === 'number' && Boolean(data.computed_at);

        $panel.data('audienceSizeComputedAt', data.computed_at || '');
        render($panel, {
            value: isCounted ? sizeText($panel, data.size) : texts($panel).notCounted,
            hint: isCounted ? texts($panel).countedAt.replace('%1', localTime(data.computed_at)) : '',
            hasList: isCounted
        });
    }

    function renderFailed($panel) {
        render($panel, {value: texts($panel).failed, hint: ''});
    }

    /**
     * @param {Object} poll see startPolling()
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

        activePoll = null;
        if (data && poll.isFinished(data)) {
            poll.renderResult(data);

            return 'done';
        }

        renderFailed(poll.$panel);

        return 'failed';
    }

    /**
     * @param {Object} poll
     * @return {Promise<String>} how polling ended: done/failed/timeout/stopped
     */
    function pollOnce(poll) {
        if (timers.now() - poll.startedAt >= POLL_TIMEOUT_MS) {
            activePoll = null;
            render(poll.$panel, {value: texts(poll.$panel).stillCounting, hint: ''});

            return Promise.resolve('timeout');
        }

        return jobStatusClient.nextPoll(poll, timers, pollDelay(poll.attempt), handleAnswer, pollOnce);
    }

    /**
     * @param {jQuery} $panel
     * @param {{statusUrl: String, isFinished: Function, renderResult: Function}} count
     * @return {Promise<String>}
     */
    function startPolling($panel, count) {
        stopPolling();
        render($panel, {value: texts($panel).counting, hint: '', isBusy: true});
        activePoll = $.extend({
            $panel: $panel,
            startedAt: timers.now(),
            attempt: 0,
            timer: null,
            stopped: false
        }, count);

        return pollOnce(activePoll);
    }

    function stopPolling() {
        if (activePoll === null) {
            return;
        }

        activePoll.stopped = true;
        if (activePoll.timer !== null) {
            timers.clearTimeout(activePoll.timer);
        }
        activePoll = null;
    }

    /**
     * Waits until the saved segment's stored count is newer than the one shown now.
     */
    function pollStored($panel) {
        var baseline = $panel.data('audienceSizeComputedAt') || '';

        return startPolling($panel, {
            statusUrl: $panel.data('audienceSizeStatusUrl')
                + '?segment_id=' + encodeURIComponent($panel.data('segmentId')),
            isFinished: function (data) {
                // Idle again without a newer count: it failed, or the segment is gone.
                return Boolean(data.computed_at) && data.computed_at !== baseline;
            },
            renderResult: function (data) {
                renderStored($panel, data);
            }
        });
    }

    function pollPreview($panel, token) {
        return startPolling($panel, {
            statusUrl: $panel.data('previewStatusUrl') + '?token=' + encodeURIComponent(token),
            isFinished: function (data) {
                return data.status === 'done';
            },
            renderResult: function (data) {
                render($panel, {value: sizeText($panel, data.size), hint: texts($panel).previewHint});
            }
        });
    }

    /**
     * @param {String} url
     * @param {Object} params
     * @return {Promise<?Object>} null when it failed
     */
    function post(url, params) {
        // Without the form key Magento answers a POST with a redirect to the dashboard.
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: new URLSearchParams($.extend({form_key: window.FORM_KEY || ''}, params)).toString()
        }).then(function (response) {
            return response.ok ? response.json() : null;
        }).catch(function () {
            return null;
        });
    }

    /**
     * @param {jQuery} $panel the .ordo-audience-size-panel wrapper
     * @return {Promise<String>}
     */
    function count($panel) {
        var segmentId = Number($panel.data('segmentId')),
            isPreview = (isChanged || !segmentId) && readDefinition !== null,
            request = {segment_id: String(segmentId)};

        stopPolling();
        render($panel, {value: texts($panel).counting, hint: '', isBusy: true});
        // The answer to the request itself can be outdated too, if the form is edited meanwhile.
        activePoll = {stopped: false, timer: null};

        if (isPreview) {
            request.definition = JSON.stringify(readDefinition());
        }

        return (function (pending) {
            return post($panel.data(isPreview ? 'previewUrl' : 'audienceSizeUrl'), request).then(function (data) {
                if (pending.stopped) {
                    return 'stopped';
                }
                if (data && jobStatusClient.isPending(data.status)) {
                    return isPreview ? pollPreview($panel, data.token) : pollStored($panel);
                }
                activePoll = null;
                if (data?.status === 'idle') {
                    renderStored($panel, data);

                    return 'done';
                }
                renderFailed($panel);

                return 'failed';
            });
        })(activePoll);
    }

    /**
     * The conditions or websites changed: the number on the page is no longer about them.
     *
     * @param {jQuery} $panel
     */
    function markChanged($panel) {
        var wasCounting = activePoll !== null;

        isChanged = true;
        stopPolling();
        render($panel, {value: wasCounting ? texts($panel).notCounted : null, hint: texts($panel).changedHint});
    }

    /**
     * Page load: show what is stored, and keep polling if a count is already queued/running - it is
     * right after the segment was saved.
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

        return jobStatusClient.isPending($panel.data('audienceSizeStatus')) ? pollStored($panel) : null;
    }

    $('[data-audience-size-refresh]').on('click', function () {
        // `void`: count() never rejects (every failure is caught and shown).
        void count($(this).closest('.ordo-audience-size-panel'));
    });

    $(document).on('change', '[name="website_ids"]', function (event) {
        // Magento's form fires change events of its own while it fills in the saved values.
        if (event.originalEvent?.isTrusted) {
            markChanged($('.ordo-audience-size-panel'));
        }
    });

    $(window).on('pagehide beforeunload', stopPolling);

    void init($('.ordo-audience-size-panel'));

    return {
        count: count,
        markChanged: markChanged,
        init: init,
        stopPolling: stopPolling,
        pollDelay: pollDelay,
        timers: timers,
        POLL_TIMEOUT_MS: POLL_TIMEOUT_MS,

        /**
         * @param {Function} reader returns {conditions, condition_logic, website_ids} as they are on
         *  the form now (segment-condition-field.js)
         */
        setDefinitionReader: function (reader) {
            readDefinition = reader;
        }
    };
});
