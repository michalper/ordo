/**
 * Ordo Automation — anonymous visitor tracker.
 *
 * Deliberately dependency-free (no RequireJS/jQuery) so it can be dropped into any site,
 * Magento or not, as a plain <script> tag — matching the "works as a small JS snippet that
 * can be dropped into any site" goal from README → Roadmap → Phase 5.
 *
 * MVP scope, documented rather than pretended-complete: this always pushes a "page_view" onto
 * dataLayer on load (when the GTM bridge is on) - not to the server, which never reads it. Firing "product_view" / "category_view" with the right SKU/category id, or
 * "checkout_start" with no key, requires the theme to call window.ordoTrack(eventType, eventKey)
 * on the relevant PDP/PLP/checkout templates — there is no automatic page-type detection here,
 * since that varies by theme. "checkout_start" is what Model\ResourceModel\FunnelReport\Grid\
 * Collection's own funnel report reads for its own middle stage — see docs/adr/0031.
 *
 * Also automatic, same tier as "page_view": captureAcquisitionSource() (docs/adr/0085) reads
 * utm_source/utm_campaign from the current page's own URL query string (the only place they
 * ever appear — Magento doesn't carry query params forward across internal navigation, so this
 * naturally only ever fires once per real ad click/landing) and tracks whichever are present.
 *
 * Same theme-integration-point shape again for on-site search: the search-results template calls
 * window.ordoTrack('search_no_results', queryText) only when it rendered zero results — this
 * module has no automatic hook into Magento's own search-results page (that page's own "number of
 * results" is computed as a side effect of the theme's template rendering, not reliably knowable
 * any other way - see docs/adr/0076), so this one is theme-integration-only like the others above,
 * not automatic like "page_view".
 *
 * Also runs this module's first-ever poll loop (see startPolling below) when the
 * "tracking > popup_enabled" config is on: a campaign's "Show Popup" action has no way to push
 * anything onto an already-open page, so the only way for "the moment a threshold is crossed, a
 * banner appears" to actually happen live is the browser periodically asking the server "is
 * there anything for me?" — built on polling rather than a websocket/SSE connection since this
 * is meant to stay a plain <script> tag with no server-push infrastructure required.
 *
 * When "tracking > gtm_bridge_enabled" is on, every track() call is also mirrored onto
 * window.dataLayer (see pushToDataLayer below) — see docs/adr/0036.
 *
 * When "tracking > exit_intent_enabled" is on, also fires an "exit_intent" tracking event (see
 * startExitIntentDetection below) once per tab session — see docs/adr/0037.
 *
 * When "tracking > cookie_consent" is on, nothing above starts, no visitor cookie is set and no event
 * leaves the page until the visitor accepts cookies — see hasConsent() below and docs/adr/0163.
 *
 * window.ordoRenderSocialProof(sku, containerSelector) is another theme integration point, same
 * shape as window.ordoTrack()/window.ordoSubscribeToPriceWatch(): the PDP template calls it with
 * the product it already knows and a container it has placed in its own markup — see
 * renderSocialProof below and docs/adr/0039.
 *
 * window.ordoRenderLowStock(sku, containerSelector) is the same shape again, for "Only N left in
 * stock" — see renderLowStock below and docs/adr/0042.
 *
 * When "tracking > email_capture_enabled" is on, also shows a newsletter-signup popup after a
 * configurable delay (see startEmailCaptureTimer/renderEmailCapture below and docs/adr/0043) -
 * unlike the three integration points above, this is a standing, store-wide feature wired
 * directly off the script tag's own data attributes, not a function the theme calls.
 *
 * A popup whose poll response carries a "reward_label" (Model\Campaign\Action\ShowPopup's own
 * gamified reward_tiers param — see docs/adr/0063) renders a brief "spin the wheel" suspense
 * animation before revealing that label and, if the winning tier had one, a coupon code the
 * visitor can copy. The winning tier was already picked server-side the moment this popup was
 * queued — there is nothing left to randomize here, this is purely cosmetic suspense leading up
 * to a predetermined result, kept deliberately simple (no canvas/SVG wheel, no CSS keyframes
 * requiring an injected <style> tag) to match this file's existing plain-DOM conventions.
 *
 * A survey prompt's question_type decides how renderSurvey() renders it: null/undefined is the
 * original legacy 0-10 NPS button row, "text" is a single free-text input, and "choice" is a row
 * of buttons, one per survey.choices entry (a generic_survey campaign action — see docs/adr/0061
 * for the backend half of this and docs/adr/0064 for this storefront widget half).
 *
 * window.ordoRenderCrossSell(orderId, containerSelector) is the same theme-integration-point
 * shape again, for the order thank-you page: the server returns ready-to-insert HTML (the same
 * "recommended for you" grid markup a campaign email already uses), set directly as the
 * container's innerHTML — no client-side product rendering of its own — see renderCrossSell
 * below and docs/adr/0082.
 *
 * window.ordoCaptureChannelConsent(channel, consented) is a theme integration point for
 * capturing a logged-in customer's message-delivery-channel consent choice (e.g. an SMS/WhatsApp
 * marketing-consent checkbox at checkout) wherever the theme has a UI moment for it — posts
 * straight to the backend on change, independent of any page's own form submission, since the
 * customer is already identified by their own session. See captureChannelConsent below and
 * docs/adr/0083.
 */
(function () {
    'use strict';

    // Captured synchronously, at the top of this script's own execution — document.currentScript
    // is only reliable for a plain, synchronously-executing <script src> tag like this one; it
    // would already be null by the time an async callback ran.
    var currentScript = document.currentScript;
    // Part of the store's own address: a shop can live in a subfolder, and a store view can have its code
    // in the address. A fixed path answered with "not found" or with the default store view.
    var TRACK_PATH = currentScript?.dataset.trackPath || '/ordo/track/';

    var COOKIE_NAME = 'ordo_visitor_id';
    var COOKIE_DAYS = 365;
    var ENDPOINT = TRACK_PATH + 'event';
    var POLL_ENDPOINT = TRACK_PATH + 'poll';
    // Longest gap between polls while responses stay empty, as a multiple of the configured interval.
    var POLL_MAX_BACKOFF = 8;
    // Where the poll back-off survives a navigation within the same tab (sessionStorage).
    var POLL_STATE_KEY = 'ordo_poll_backoff';
    var POPUP_BANNER_ID = 'ordo-popup-banner';
    var DISMISS_NOTIFICATION_ENDPOINT = TRACK_PATH + 'dismissnotification';
    var NOTIFICATION_LIST_ID = 'ordo-notification-list';
    var SUBMIT_SURVEY_ENDPOINT = TRACK_PATH + 'submitsurveyresponse';
    var SURVEY_PROMPT_ID = 'ordo-survey-prompt';
    var SOCIAL_PROOF_ENDPOINT = TRACK_PATH + 'socialproof';
    var LOW_STOCK_ENDPOINT = TRACK_PATH + 'lowstock';
    var EMAIL_CAPTURE_ENDPOINT = TRACK_PATH + 'emailcapture';
    var CROSS_SELL_ENDPOINT = TRACK_PATH + 'crosssell';
    var CAPTURE_CHANNEL_CONSENT_ENDPOINT = TRACK_PATH + 'capturechannelconsent';
    var EMAIL_CAPTURE_DISMISSED_COOKIE = 'ordo_email_capture_dismissed';
    var EMAIL_CAPTURE_BANNER_ID = 'ordo-email-capture-banner';
    var REWARD_SPIN_DURATION_MS = 1200;
    var REWARD_COPY_FLASH_MS = 1500;
    // Live campaign triggers that fire from ordinary browsing: sent to the server at most once per
    // tab session (per event key), see track().
    var ONCE_PER_SESSION_EVENT_TYPES = new Set(['exit_intent', 'search_no_results']);
    var ONCE_PER_SESSION_KEY_PREFIX = 'ordo_once_';
    var ONCE_PER_SESSION_MAX_KEY_LENGTH = 100;

    // How often to look for the visitor's answer to the cookie question.
    var CONSENT_CHECK_MS = 1000;
    // Events of this page that wait for that answer: [eventType, eventKey].
    var waitingEvents = [];

    function readCookie(name) {
        var match = new RegExp('(?:^|; )' + name + '=([^;]*)').exec(document.cookie);
        return match ? decodeURIComponent(match[1]) : null;
    }

    function writeCookie(name, value, days) {
        var expires = new Date(Date.now() + days * 24 * 60 * 60 * 1000).toUTCString();
        document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + expires + '; path=/; SameSite=Lax';
    }

    /**
     * Whether the visitor allowed tracking. True when the store doesn't ask (no
     * data-consent-cookie). Otherwise the answer is in a cookie of Magento's own notice or another
     * cookie tool: the cookie must exist and contain data-consent-text. Read on every call, so a
     * withdrawn consent counts from the next event. Same check as Model\Track\TrackingConsent.
     */
    function hasConsent() {
        var name = currentScript?.dataset.consentCookie;
        if (name === undefined) {
            return true;
        }

        var prefix = name + '=';
        var cookie = document.cookie.split('; ').find(function (item) {
            return item.startsWith(prefix);
        });
        var value = cookie ? cookie.slice(prefix.length) : '';
        try {
            value = decodeURIComponent(value);
        } catch {
            // Not percent-encoded: use it as it is.
        }

        return name !== '' && value !== '' && value.includes(currentScript.dataset.consentText || '');
    }

    /**
     * Runs start() now, or as soon as the visitor accepts cookies on this page. Cookie tools have no
     * common event for that, so the cookie itself is checked, which costs nothing.
     */
    function whenAllowed(start) {
        if (hasConsent()) {
            start();
            return;
        }

        // Left from before the store asked, or from before the visitor changed their mind.
        if (readCookie(COOKIE_NAME)) {
            writeCookie(COOKIE_NAME, '', -1);
        }
        var timer = setInterval(function () {
            if (hasConsent()) {
                clearInterval(timer);
                start();
            }
        }, CONSENT_CHECK_MS);
    }

    function generateVisitorId() {
        if (window.crypto?.randomUUID) {
            return window.crypto.randomUUID();
        }
        // Fallback for older browsers — not cryptographically strong, doesn't need to be
        // for an anonymous, non-sensitive visitor correlation id.
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = Math.trunc(Math.random() * 16);
            var v = c === 'x' ? r : (r & 0x3) | 0x8;
            return v.toString(16);
        });
    }

    function getVisitorId() {
        var visitorId = readCookie(COOKIE_NAME);
        if (!visitorId) {
            visitorId = generateVisitorId();
            writeCookie(COOKIE_NAME, visitorId, COOKIE_DAYS);
        }
        return visitorId;
    }

    /**
     * exit_intent and search_no_results (same query) reach the server once per tab session: a
     * repeat on the next page or a reload would only queue the same campaign trigger again, and
     * the server-side popup frequency cap would drop it anyway. dataLayer still gets every one.
     */
    function track(eventType, eventKey) {
        if (!hasConsent()) {
            waitingEvents.push([eventType, eventKey]);
            return;
        }

        if (!ONCE_PER_SESSION_EVENT_TYPES.has(eventType) || firstTimeThisSession(eventType, eventKey)) {
            var body = new URLSearchParams({
                visitor_id: getVisitorId(),
                event_type: eventType
            });
            if (eventKey) {
                body.append('event_key', eventKey);
            }

            // fire-and-forget — a tracking call should never block or break the page it's on.
            fetch(ENDPOINT, { method: 'POST', body: body, keepalive: true }).catch(function () {});
        }

        pushToDataLayer(eventType, eventKey);
    }

    /**
     * True the first time this event type + key is seen in this tab's session (and remembers
     * it), false afterwards. Blocked sessionStorage always answers true - the old once-per-page
     * behavior, never silently dropping the event.
     */
    function firstTimeThisSession(eventType, eventKey) {
        var key = ONCE_PER_SESSION_KEY_PREFIX + eventType + ':' +
            String(eventKey || '').slice(0, ONCE_PER_SESSION_MAX_KEY_LENGTH);
        try {
            if (window.sessionStorage.getItem(key) !== null) {
                return false;
            }
            window.sessionStorage.setItem(key, '1');
        } catch {
            // Storage blocked (privacy mode): fall back to sending.
        }
        return true;
    }

    /**
     * See this file's own top docblock. UTM_PARAMS maps the query param name to the event_type
     * track() sends it as — both tag through VisitorAggregator's own IMMEDIATE_EVENT_TYPES path
     * (threshold 1, lowercased), not the repeated-occurrence path every other tracked type uses.
     */
    var UTM_PARAMS = {
        utm_source: 'utm_source',
        utm_campaign: 'utm_campaign'
    };

    function captureAcquisitionSource() {
        var params = new URLSearchParams(window.location.search);

        Object.keys(UTM_PARAMS).forEach(function (param) {
            var value = params.get(param);
            if (value) {
                track(UTM_PARAMS[param], value);
            }
        });
    }

    /**
     * Mirrors every track() call onto window.dataLayer too, gated by its own config toggle
     * (data-gtm-bridge-enabled — see ADR 0036) so a store's existing GTM container can build
     * GA4/Ads audiences from Ordo's own event taxonomy (segmentation tags, campaign triggers)
     * without waiting on this module's own, separately-gated ad-audience sync. Deliberately
     * doesn't load GTM itself — the store's own container script is assumed already on the page,
     * same "this is a bridge, not a GTM installer" scope ADR 0036 documents.
     */
    function pushToDataLayer(eventType, eventKey) {
        if (currentScript?.dataset.gtmBridgeEnabled !== '1') {
            return;
        }

        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({
            event: 'ordo_' + eventType,
            ordoEventKey: eventKey || null
        });
    }

    /**
     * The one close/dismiss "×" button used by every widget this file renders — same glyph and
     * style everywhere, only the accessible label and the click behavior differ per widget.
     */
    function createCloseButton(ariaLabel, onClick) {
        var close = document.createElement('button');
        close.textContent = '×';
        close.setAttribute('aria-label', ariaLabel);
        close.setAttribute(
            'style',
            'position:absolute;top:6px;right:8px;border:none;background:none;font-size:18px;' +
            'line-height:1;cursor:pointer;color:#666;'
        );
        close.onclick = onClick;
        return close;
    }

    /**
     * The single poll loop for popup, notifications and survey — these used to be three separate
     * loops, one per concern, each hitting its own endpoint on its own timer (15/20/25s). Merged
     * into one /ordo/track/poll request (Controller\Track\Poll, see ADR 0024) gated by one
     * data-poll-enabled/data-poll-interval pair instead of three, so an open tab makes one request
     * per tick instead of three.
     *
     * Visibility-aware: a tick in a hidden tab returns early instead of fetching — nobody can see
     * what it would render, and backgrounded tabs shouldn't keep hitting the server. The interval
     * itself is never cleared, so polling resumes by itself on the next tick once the tab is
     * visible again (guarded for ancient browsers with no Page Visibility API, matching this
     * file's defensive style — those just keep polling unconditionally, the pre-existing behavior).
     *
     * Backs off while there is nothing to show: each empty (or failed) response doubles the gap to
     * the next real request, up to POLL_MAX_BACKOFF times the configured interval, and a response
     * that carries something drops straight back to the configured interval. Done by skipping
     * ticks of the one fixed-interval timer rather than rescheduling it, so the configured interval
     * stays the base unit. The back-off and the time of the last empty poll are kept in
     * sessionStorage, so navigating to another page in the same tab keeps the current gap: the
     * new page skips its on-load poll if the gap since the last empty poll hasn't passed yet, and
     * waits out only what is left of it.
     *
     * @param {Number} defaultIntervalSeconds used when data-poll-interval is missing/invalid
     * @param {Function} render called with the whole parsed response body each tick that returns one
     */
    function startPolling(defaultIntervalSeconds, render) {
        if (currentScript?.dataset.pollEnabled !== '1') {
            return;
        }

        var intervalSeconds = Number.parseInt(currentScript.dataset.pollInterval, 10);
        if (!intervalSeconds || intervalSeconds <= 0) {
            intervalSeconds = defaultIntervalSeconds;
        }

        var intervalMs = intervalSeconds * 1000;
        var saved = readPollState();
        var backoff = saved ? Math.min(saved.backoff, POLL_MAX_BACKOFF) : 1;
        var ticksToSkip = 0;
        var skipLoadPoll = false;

        if (saved) {
            var remainingMs = Math.min(saved.at + backoff * intervalMs - Date.now(), backoff * intervalMs);
            if (remainingMs > 0) {
                skipLoadPoll = true;
                ticksToSkip = Math.ceil(remainingMs / intervalMs) - 1;
            }
        }

        function backOff() {
            backoff = Math.min(backoff * 2, POLL_MAX_BACKOFF);
            ticksToSkip = backoff - 1;
            writePollState(backoff);
        }

        function poll() {
            if (ticksToSkip > 0) {
                ticksToSkip--;
                return;
            }
            if (document.hidden !== undefined && document.hidden) {
                return;
            }

            var url = POLL_ENDPOINT + '?visitor_id=' + encodeURIComponent(getVisitorId());

            fetch(url, { credentials: 'same-origin' })
                .then(function (response) {
                    return response.json();
                })
                .then(function (data) {
                    if (data) {
                        // Even an empty response is rendered: it clears notification cards that
                        // were dismissed in another tab or expired server-side.
                        render(data);
                    }
                    if (hasPollContent(data)) {
                        backoff = 1;
                        writePollState(backoff);
                    } else {
                        backOff();
                    }
                })
                .catch(backOff);
        }

        // Poll once shortly after load (not instantly — let the page settle) rather than waiting
        // a full interval for the first check - unless an empty poll on a previous page of this
        // tab was recent enough that the current back-off gap hasn't passed yet.
        if (!skipLoadPoll) {
            setTimeout(poll, 2000);
        }
        setInterval(poll, intervalMs);
    }

    /**
     * The back-off saved by the last empty poll in this tab, or null when there is none (no
     * empty poll yet, the last poll had content, or sessionStorage is unavailable/blocked).
     *
     * @return {{backoff: Number, at: Number}|null}
     */
    function readPollState() {
        try {
            var state = JSON.parse(window.sessionStorage.getItem(POLL_STATE_KEY));
            if (state && state.backoff > 1 && state.at > 0) {
                return state;
            }
        } catch {
            // Storage blocked (privacy mode) or a malformed value: start from the base interval.
        }
        return null;
    }

    function writePollState(backoff) {
        try {
            if (backoff > 1) {
                window.sessionStorage.setItem(POLL_STATE_KEY, JSON.stringify({ backoff: backoff, at: Date.now() }));
            } else {
                window.sessionStorage.removeItem(POLL_STATE_KEY);
            }
        } catch {
            // Storage blocked: back-off then only lasts for this page, the previous behavior.
        }
    }

    /**
     * Whether a poll response has anything to show - the server sends each enabled concern's key
     * with null (popup/survey) or [] (notifications) when there is nothing, and [] when no concern
     * is enabled at all.
     */
    function hasPollContent(data) {
        return !!data && !!(data.popup || data.survey || data.notifications?.length);
    }

    /**
     * Dispatches one merged /ordo/track/poll response to each concern's own render function - a
     * concern's key is only ever present when its own feature is enabled server-side (Controller\
     * Track\Poll), and falsy (missing/null/empty array) means nothing new to show, same per-concern
     * truthy gate each standalone endpoint used to apply itself before this merge.
     */
    function renderPollResponse(data) {
        if (data.popup) {
            renderPopup(data.popup);
        }
        if (data.notifications) {
            renderNotifications(data.notifications);
        }
        if (data.survey) {
            renderSurvey(data.survey);
        }
    }

    /**
     * Minimal, dependency-free banner injection — no template engine, matching the rest of this
     * file. Only one banner shown at a time: if a poll returns a new popup while one is already
     * on screen, the old one is replaced rather than stacking.
     */
    function renderPopup(popup) {
        var existing = document.getElementById(POPUP_BANNER_ID);
        if (existing) {
            existing.remove();
        }

        var banner = document.createElement('div');
        banner.id = POPUP_BANNER_ID;
        banner.setAttribute(
            'style',
            'position:fixed;right:16px;bottom:16px;max-width:320px;background:#fff;' +
            'color:#1a1a1a;border:1px solid #ccc;border-radius:6px;box-shadow:0 2px 12px rgba(0,0,0,.15);' +
            'padding:16px;z-index:2147483000;font-family:sans-serif;font-size:14px;line-height:1.4;'
        );

        var headline = document.createElement('div');
        headline.textContent = popup.headline;
        headline.setAttribute('style', 'font-weight:bold;margin-bottom:6px;padding-right:20px;');
        banner.appendChild(headline);

        if (popup.body) {
            var body = document.createElement('div');
            body.textContent = popup.body;
            body.setAttribute('style', 'margin-bottom:10px;');
            banner.appendChild(body);
        }

        if (popup.reward_label) {
            appendRewardReveal(banner, popup);
        } else if (popup.cta_label && popup.cta_url && /^https?:\/\//i.test(popup.cta_url)) {
            var cta = document.createElement('a');
            cta.textContent = popup.cta_label;
            cta.href = popup.cta_url;
            cta.setAttribute(
                'style',
                'display:inline-block;background:#1a1a1a;color:#fff;text-decoration:none;' +
                'padding:6px 12px;border-radius:4px;'
            );
            banner.appendChild(cta);
        }

        banner.appendChild(createCloseButton('Close', function () {
            banner.remove();
        }));

        document.body.appendChild(banner);
    }

    /**
     * The gamified "spin the wheel"/scratch-card reveal appended to a popup banner whose server
     * response already carries the winning reward_label (and, for a coupon-bearing tier,
     * coupon_code) — see this file's own top-level docblock for why nothing is randomized here.
     * Shows a brief spinning placeholder, then swaps it in place for the won label and, when
     * present, a copyable coupon code box.
     *
     * @param {HTMLElement} banner
     * @param {Object} popup
     */
    function appendRewardReveal(banner, popup) {
        var spinner = document.createElement('div');
        spinner.id = 'ordo-reward-spinner';
        spinner.textContent = '🎡 Spinning…';
        spinner.setAttribute('style', 'text-align:center;font-size:18px;margin:10px 0;');
        banner.appendChild(spinner);

        setTimeout(function () {
            // The banner (and this spinner with it) may already be gone from the live document -
            // the visitor closed it, or a later poll tick replaced it with a different popup
            // entirely (renderPopup() always removes any existing #ordo-popup-banner first) -
            // before this timer fired. Checking isConnected rather than spinner.parentNode: an
            // Element.remove() call only detaches the removed node from ITS OWN parent, not from
            // its own children - spinner.parentNode (the banner) stays set to that same, now
            // orphaned banner element either way, so that check would never actually catch this.
            if (!spinner.isConnected) {
                return;
            }

            spinner.textContent = '🎉 ' + popup.reward_label;
            spinner.setAttribute('style', 'text-align:center;font-weight:bold;font-size:16px;margin:10px 0;');

            if (popup.coupon_code) {
                banner.insertBefore(buildRewardCouponBox(popup.coupon_code), spinner.nextSibling);
            }
        }, REWARD_SPIN_DURATION_MS);
    }

    /**
     * @param {String} couponCode
     * @return {HTMLElement}
     */
    function buildRewardCouponBox(couponCode) {
        var codeBox = document.createElement('div');
        codeBox.setAttribute(
            'style',
            'display:flex;align-items:center;justify-content:space-between;gap:8px;' +
            'background:#f5f5f5;border:1px dashed #999;border-radius:4px;padding:8px 10px;margin-bottom:10px;'
        );

        var code = document.createElement('code');
        code.textContent = couponCode;
        code.setAttribute('style', 'font-weight:bold;letter-spacing:.5px;');
        codeBox.appendChild(code);

        var copy = document.createElement('button');
        copy.type = 'button';
        copy.textContent = 'Copy';
        copy.setAttribute(
            'style',
            'background:#1a1a1a;color:#fff;border:none;padding:4px 10px;border-radius:4px;cursor:pointer;'
        );
        copy.onclick = function () {
            copyRewardCode(couponCode, copy);
        };
        codeBox.appendChild(copy);

        return codeBox;
    }

    /**
     * Best-effort only - a browser with no Clipboard API (or that denies the permission) simply
     * leaves the button unchanged; the code is still right there in the box to select/copy by
     * hand, so there's nothing to fall back to and nothing worth surfacing as an error.
     *
     * @param {String} couponCode
     * @param {HTMLButtonElement} button
     */
    function copyRewardCode(couponCode, button) {
        if (!navigator.clipboard?.writeText) {
            return;
        }

        var originalLabel = button.textContent;
        navigator.clipboard.writeText(couponCode).then(function () {
            button.textContent = 'Copied!';
            setTimeout(function () {
                button.textContent = originalLabel;
            }, REWARD_COPY_FLASH_MS);
        }).catch(function () {});
    }

    function getNotificationList() {
        var list = document.getElementById(NOTIFICATION_LIST_ID);
        if (!list) {
            list = document.createElement('div');
            list.id = NOTIFICATION_LIST_ID;
            list.setAttribute(
                'style',
                'position:fixed;left:16px;bottom:16px;max-width:320px;z-index:2147483000;' +
                'font-family:sans-serif;font-size:14px;line-height:1.4;display:flex;' +
                'flex-direction:column;gap:8px;'
            );
            document.body.appendChild(list);
        }
        return list;
    }

    function dismissNotification(notificationId, el) {
        var body = new URLSearchParams({
            visitor_id: getVisitorId(),
            notification_id: notificationId
        });

        // Remove from screen immediately — don't make the visitor wait on the round-trip just
        // to see their own dismiss take effect. If the request fails, the next poll simply
        // re-adds it (same fail-open-to-"still there" behavior as a missed popup poll).
        if (el.parentNode) {
            el.remove();
        }

        fetch(DISMISS_NOTIFICATION_ENDPOINT, { method: 'POST', body: body, keepalive: true })
            .catch(function () {});
    }

    /**
     * Non-modal, persistent — unlike renderPopup() above, this never replaces an existing
     * banner; it reconciles the on-screen set against the server's current unread list each
     * poll, so a notification dismissed from another tab (or expired server-side) disappears
     * here too, and one dismissed locally never reappears just because the same poll response
     * is still in flight elsewhere.
     */
    function renderNotifications(notifications) {
        var list = getNotificationList();
        var seenIds = {};

        notifications.forEach(function (notification) {
            seenIds[notification.id] = true;

            if (document.getElementById('ordo-notification-' + notification.id)) {
                return;
            }

            var card = document.createElement('div');
            card.id = 'ordo-notification-' + notification.id;
            card.setAttribute(
                'style',
                'position:relative;background:#fff;color:#1a1a1a;border:1px solid #ccc;' +
                'border-radius:6px;box-shadow:0 2px 12px rgba(0,0,0,.15);padding:16px;'
            );

            var headline = document.createElement('div');
            headline.textContent = notification.headline;
            headline.setAttribute('style', 'font-weight:bold;margin-bottom:6px;padding-right:20px;');
            card.appendChild(headline);

            if (notification.body) {
                var body = document.createElement('div');
                body.textContent = notification.body;
                body.setAttribute('style', 'margin-bottom:10px;');
                card.appendChild(body);
            }

            if (notification.cta_label && notification.cta_url && /^https?:\/\//i.test(notification.cta_url)) {
                var cta = document.createElement('a');
                cta.textContent = notification.cta_label;
                cta.href = notification.cta_url;
                cta.setAttribute(
                    'style',
                    'display:inline-block;background:#1a1a1a;color:#fff;text-decoration:none;' +
                    'padding:6px 12px;border-radius:4px;'
                );
                card.appendChild(cta);
            }

            card.appendChild(createCloseButton('Dismiss', function () {
                dismissNotification(notification.id, card);
            }));

            list.appendChild(card);
        });

        Array.prototype.slice.call(list.children).forEach(function (child) {
            var childId = child.id.replace('ordo-notification-', '');
            if (!seenIds[childId]) {
                child.remove();
            }
        });
    }

    /**
     * @param {Number} surveyId
     * @param {Object} params score (legacy nps) or response_text (generic_survey text/choice) -
     *   see Controller\Track\SubmitSurveyResponse's own branching on the prompt's question_type.
     * @param {HTMLElement} el
     */
    function submitSurveyResponse(surveyId, params, el) {
        var body = new URLSearchParams({
            visitor_id: getVisitorId(),
            survey_id: surveyId,
            ...params
        });

        // Same fail-open reasoning as dismissNotification: pull the widget immediately, don't
        // make the visitor wait on the round-trip to see their own click take effect.
        if (el.parentNode) {
            el.remove();
        }

        fetch(SUBMIT_SURVEY_ENDPOINT, { method: 'POST', body: body, keepalive: true }).catch(function () {});
    }

    /**
     * The legacy 0-10 NPS button row - survey.question_type null/undefined. Deliberately
     * minimal, no rating widget dependency, matching the rest of this file.
     *
     * @param {HTMLElement} widget
     * @param {Object} survey
     */
    function appendSurveyScoreButtons(widget, survey) {
        var buttons = document.createElement('div');
        buttons.setAttribute('style', 'display:flex;flex-wrap:wrap;gap:4px;');
        for (var score = 0; score <= 10; score++) {
            (function (score) {
                var button = document.createElement('button');
                button.textContent = String(score);
                button.setAttribute(
                    'style',
                    'min-width:26px;padding:4px 6px;border:1px solid #ccc;border-radius:4px;' +
                    'background:#f5f5f5;cursor:pointer;'
                );
                button.onclick = function () {
                    submitSurveyResponse(survey.id, { score: score }, widget);
                };
                buttons.appendChild(button);
            })(score);
        }
        widget.appendChild(buttons);
    }

    /**
     * A free-text answer (generic_survey question_type "text", see ADR 0061/0064) - a single-line
     * input plus a submit button. No client-side `required` attribute: an empty submit is just a
     * no-op here, not a browser validation popup for a throwaway widget - the real, authoritative
     * non-empty check is Controller\Track\SubmitSurveyResponse's own.
     *
     * @param {HTMLElement} widget
     * @param {Object} survey
     */
    function appendSurveyTextInput(widget, survey) {
        var form = document.createElement('form');

        var input = document.createElement('input');
        input.type = 'text';
        input.setAttribute(
            'style',
            'width:100%;padding:6px;margin-bottom:8px;box-sizing:border-box;border:1px solid #ccc;border-radius:4px;'
        );
        form.appendChild(input);

        var submit = document.createElement('button');
        submit.type = 'submit';
        submit.textContent = 'Send';
        submit.setAttribute(
            'style',
            'background:#1a1a1a;color:#fff;border:none;padding:6px 12px;border-radius:4px;cursor:pointer;'
        );
        form.appendChild(submit);

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var responseText = input.value.trim();
            if (responseText === '') {
                return;
            }
            submitSurveyResponse(survey.id, { response_text: responseText }, widget);
        });

        widget.appendChild(form);
    }

    /**
     * A multiple-choice answer (generic_survey question_type "choice", see ADR 0061/0064) - one
     * button per offered choice, same row-of-buttons shape as the legacy score row.
     * survey.choices already arrives split into an array (Model\Track\TrackerPollReader's own
     * resolveSurvey(), from the comma-separated column it's stored as) - this function has no
     * string-splitting of its own to do.
     *
     * @param {HTMLElement} widget
     * @param {Object} survey
     */
    function appendSurveyChoiceButtons(widget, survey) {
        var buttons = document.createElement('div');
        buttons.setAttribute('style', 'display:flex;flex-wrap:wrap;gap:4px;');
        (survey.choices || []).forEach(function (choice) {
            var button = document.createElement('button');
            button.textContent = choice;
            button.setAttribute(
                'style',
                'padding:4px 10px;border:1px solid #ccc;border-radius:4px;' +
                'background:#f5f5f5;cursor:pointer;'
            );
            button.onclick = function () {
                submitSurveyResponse(survey.id, { response_text: choice }, widget);
            };
            buttons.appendChild(button);
        });
        widget.appendChild(buttons);
    }

    /**
     * Renders the one unclaimed survey prompt - a 0-10 button row for a legacy nps_survey prompt
     * (question_type null/undefined), or a free-text input / choice button row for a
     * generic_survey prompt (question_type "text"/"choice", see ADR 0061/0064). Only one prompt
     * shown at a time (there is realistically only ever one unclaimed survey queued per visitor
     * at once, same as popup).
     */
    function renderSurvey(survey) {
        if (document.getElementById(SURVEY_PROMPT_ID)) {
            return;
        }

        var widget = document.createElement('div');
        widget.id = SURVEY_PROMPT_ID;
        widget.setAttribute(
            'style',
            'position:fixed;right:16px;bottom:16px;max-width:340px;background:#fff;' +
            'color:#1a1a1a;border:1px solid #ccc;border-radius:6px;box-shadow:0 2px 12px rgba(0,0,0,.15);' +
            'padding:16px;z-index:2147483000;font-family:sans-serif;font-size:14px;line-height:1.4;'
        );

        var question = document.createElement('div');
        question.textContent = survey.question;
        question.setAttribute('style', 'font-weight:bold;margin-bottom:10px;padding-right:20px;');
        widget.appendChild(question);

        if (survey.question_type === 'text') {
            appendSurveyTextInput(widget, survey);
        } else if (survey.question_type === 'choice') {
            appendSurveyChoiceButtons(widget, survey);
        } else {
            appendSurveyScoreButtons(widget, survey);
        }

        // Closing without answering just hides it locally — the row stays delivered-unanswered
        // server-side and is swept up later by Cron\PruneSurveyPrompts, same as an ignored popup
        // is never re-shown.
        widget.appendChild(createCloseButton('Close', function () {
            widget.remove();
        }));

        document.body.appendChild(widget);
    }

    function urlBase64ToUint8Array(base64Url) {
        var padding = '='.repeat((4 - (base64Url.length % 4)) % 4);
        var base64 = (base64Url + padding).replaceAll('-', '+').replaceAll('_', '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);
        for (var i = 0; i < rawData.length; i++) {
            outputArray[i] = rawData.codePointAt(i);
        }
        return outputArray;
    }

    function arrayBufferToBase64Url(buffer) {
        var bytes = new Uint8Array(buffer);
        var binary = '';
        for (var i = 0; i < bytes.byteLength; i++) {
            binary += String.fromCodePoint(bytes[i]);
        }
        var base64 = window.btoa(binary).replaceAll('+', '-').replaceAll('/', '_');
        while (base64.endsWith('=')) {
            base64 = base64.slice(0, -1);
        }
        return base64;
    }

    function registerPushSubscription(subscription) {
        var body = new URLSearchParams({
            endpoint: subscription.endpoint,
            p256dh: arrayBufferToBase64Url(subscription.getKey('p256dh')),
            auth: arrayBufferToBase64Url(subscription.getKey('auth'))
        });

        fetch(TRACK_PATH + 'registerpushsubscription', {
            method: 'POST',
            credentials: 'same-origin',
            body: body,
            keepalive: true
        }).catch(function () {});
    }

    /**
     * Only ever subscribes on an explicit, separate user gesture (e.g. a theme's own "Enable
     * notifications" button calling window.ordoSubscribeToPush()) - never auto-prompts on page
     * load. An unsolicited native permission prompt the moment a visitor lands on the page is
     * both a bad first impression and, on Chrome, a well-known way to get a site's own prompt
     * quietly auto-blocked by the browser's own spam heuristics.
     */
    function subscribeToPush() {
        if (currentScript?.dataset.pushEnabled !== '1') {
            return Promise.reject(new Error('Push notifications are disabled.'));
        }
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            return Promise.reject(new Error('Push notifications are not supported in this browser.'));
        }

        var vapidPublicKey = currentScript.dataset.pushVapidPublicKey;

        return navigator.serviceWorker.register(TRACK_PATH + 'pushserviceworker', { scope: '/' })
            .then(function () {
                // pushManager.subscribe() requires an ACTIVE worker, not just a registered one -
                // register()'s own returned registration can still be "installing" at this point
                // (a real, reproducible race, not theoretical - Chrome throws "no active Service
                // Worker" if subscribe() is called too early). navigator.serviceWorker.ready only
                // resolves once a worker actually reaches the active state.
                return navigator.serviceWorker.ready;
            })
            .then(function (registration) {
                return registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(vapidPublicKey)
                });
            })
            .then(function (subscription) {
                registerPushSubscription(subscription);
                return subscription;
            });
    }

    /**
     * Registers a price-drop or back-in-stock watch for a single product - called from a
     * theme's own PDP "Notify me" button. Deliberately fire-and-forget, same shape as
     * registerPushSubscription() above: the caller gets a resolved/rejected promise from the
     * fetch itself, there is no separate polling/confirmation step.
     *
     * `email` is optional and only looked at for a signed-out visitor - it's the only address the
     * backend has to notify a guest directly once the price/stock actually changes, since a guest
     * has no account for a campaign email to go to. A logged-in customer doesn't need it (their
     * account email is used instead), and an anonymous call with no email still registers the
     * watch exactly as before, it just never gets notified.
     */
    function subscribeToPriceWatch(productId, watchType, email) {
        var params = {
            product_id: String(productId),
            watch_type: watchType
        };
        if (email) {
            params.email = email;
        }
        var body = new URLSearchParams(params);

        return fetch(TRACK_PATH + 'registerpricewatch', {
            method: 'POST',
            credentials: 'same-origin',
            body: body,
            keepalive: true
        }).then(function (response) {
            return response.json();
        });
    }

    /**
     * Fires window.ordoTrack('exit_intent') the first time, per page load, the mouse leaves the
     * page entirely via the top edge - the usual "about to click the tab/back/bookmark bar"
     * signal a campaign's Exit Intent trigger (see docs/adr/0037) listens for. A plain mouseout
     * fires constantly as the cursor crosses between child elements; event.relatedTarget is null
     * only when it actually left the document, and clientY near 0 is what distinguishes "leaving
     * upward, toward the browser chrome" from leaving out any other edge (sideways/downward exits
     * are rarely "closing the tab" and would make this fire on ordinary page interaction).
     * Fires at most once per page load, and track() sends it to the server only once per tab
     * session - Model\Campaign\Action\ShowPopup's own popup_frequency_cap_hours caps how often
     * a popup reaches the screen anyway, so repeat exits on later pages only queued work.
     */
    function startExitIntentDetection() {
        if (currentScript?.dataset.exitIntentEnabled !== '1') {
            return;
        }

        var fired = false;

        document.addEventListener('mouseout', function (event) {
            if (fired || event.relatedTarget !== null || event.clientY > 0) {
                return;
            }
            fired = true;
            track('exit_intent');
        });
    }

    /**
     * Fills `containerSelector` with "N people viewed this today" for `sku`, once, on demand -
     * called by the theme's own PDP template, which already knows both. The container starts
     * hidden in the theme's own markup and is only revealed once a real message comes back, so a
     * disabled feature, a below-minimum view count, or a failed request all leave the page
     * exactly as the theme rendered it - never an empty or stale-looking box. The message text
     * itself is server-formatted (Controller\Track\SocialProof, from Helper\Config::
     * getSocialProofMessageTemplate()) - this function has no template/count logic of its own.
     *
     * @param {String} sku
     * @param {String} containerSelector e.g. "#ordo-social-proof"
     */
    function renderSocialProof(sku, containerSelector) {
        if (currentScript?.dataset.socialProofEnabled !== '1') {
            return;
        }

        var container = document.querySelector(containerSelector);
        if (!container || !sku) {
            return;
        }

        fetch(SOCIAL_PROOF_ENDPOINT + '?sku=' + encodeURIComponent(sku), { credentials: 'same-origin' })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                if (data?.message) {
                    container.textContent = data.message;
                    container.style.display = '';
                }
            })
            .catch(function () {});
    }

    function renderLowStock(sku, containerSelector) {
        if (currentScript?.dataset.lowStockEnabled !== '1') {
            return;
        }

        var container = document.querySelector(containerSelector);
        if (!container || !sku) {
            return;
        }

        fetch(LOW_STOCK_ENDPOINT + '?sku=' + encodeURIComponent(sku), { credentials: 'same-origin' })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                if (data?.message) {
                    container.textContent = data.message;
                    container.style.display = '';
                }
            })
            .catch(function () {});
    }

    /**
     * Unlike renderSocialProof/renderLowStock above (a single text message), the server here
     * returns ready-to-insert HTML — the same "recommended for you" grid markup a campaign email
     * already uses (Model\Recommendation\ProductRecommendationRenderer) — set directly via
     * innerHTML, so this file still needs no product-rendering logic of its own.
     */
    function renderCrossSell(orderId, containerSelector) {
        if (currentScript?.dataset.crossSellEnabled !== '1') {
            return;
        }

        var container = document.querySelector(containerSelector);
        if (!container || !orderId) {
            return;
        }

        fetch(CROSS_SELL_ENDPOINT + '?order_id=' + encodeURIComponent(orderId), { credentials: 'same-origin' })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                if (data?.html) {
                    container.innerHTML = data.html;
                    container.style.display = '';
                }
            })
            .catch(function () {});
    }

    /**
     * Posts a logged-in customer's channel consent choice straight to the backend on change -
     * no confirmation/response handling needed here (the theme's own checkbox already reflects
     * the choice the customer just made; the backend either saves it or no-ops for a guest/
     * invalid channel, neither of which this call needs to react to).
     */
    function captureChannelConsent(channel, consented) {
        if (currentScript?.dataset.channelConsentCaptureEnabled !== '1') {
            return;
        }

        if (!channel) {
            return;
        }

        var body = new URLSearchParams({
            channel: channel,
            consented: consented ? '1' : '0'
        });

        fetch(CAPTURE_CHANNEL_CONSENT_ENDPOINT, { method: 'POST', body: body, keepalive: true })
            .catch(function () {});
    }

    /**
     * Shows a small popup after a configurable delay, inviting an anonymous visitor to sign up
     * for the store's newsletter — see ADR 0043. Unlike the other widgets above, this is a
     * standing, store-wide feature (no theme integration call needed) rather than a per-SKU one,
     * so it's wired directly off the script tag's own data attributes rather than exposed as a
     * window.ordoRender*() function.
     *
     * Never shown twice: a 365-day cookie is set the moment a visitor either submits or
     * dismisses it, checked both before starting the timer and again right before rendering (a
     * visitor could submit/dismiss in one tab while this timer is still pending in another).
     */
    function startEmailCaptureTimer() {
        if (currentScript?.dataset.emailCaptureEnabled !== '1') {
            return;
        }
        if (readCookie(EMAIL_CAPTURE_DISMISSED_COOKIE)) {
            return;
        }

        var delaySeconds = Number.parseInt(currentScript.dataset.emailCaptureDelay, 10);
        if (!delaySeconds || delaySeconds < 0) {
            delaySeconds = 8;
        }

        setTimeout(renderEmailCapture, delaySeconds * 1000);
    }

    function dismissEmailCapture(banner) {
        writeCookie(EMAIL_CAPTURE_DISMISSED_COOKIE, '1', 365);
        banner.remove();
    }

    function renderEmailCapture() {
        if (readCookie(EMAIL_CAPTURE_DISMISSED_COOKIE) || document.getElementById(EMAIL_CAPTURE_BANNER_ID)) {
            return;
        }

        var banner = document.createElement('div');
        banner.id = EMAIL_CAPTURE_BANNER_ID;
        banner.setAttribute(
            'style',
            'position:fixed;right:16px;bottom:16px;max-width:320px;background:#fff;' +
            'color:#1a1a1a;border:1px solid #ccc;border-radius:6px;box-shadow:0 2px 12px rgba(0,0,0,.15);' +
            'padding:16px;z-index:2147483000;font-family:sans-serif;font-size:14px;line-height:1.4;'
        );

        var headline = document.createElement('div');
        headline.textContent = currentScript.dataset.emailCaptureHeadline || '';
        headline.setAttribute('style', 'font-weight:bold;margin-bottom:6px;padding-right:20px;');
        banner.appendChild(headline);

        var bodyText = currentScript.dataset.emailCaptureBody;
        if (bodyText) {
            var body = document.createElement('div');
            body.textContent = bodyText;
            body.setAttribute('style', 'margin-bottom:10px;');
            banner.appendChild(body);
        }

        var form = document.createElement('form');

        var input = document.createElement('input');
        input.type = 'email';
        input.required = true;
        input.placeholder = 'you@example.com';
        input.setAttribute(
            'style',
            'width:100%;padding:6px;margin-bottom:8px;box-sizing:border-box;border:1px solid #ccc;border-radius:4px;'
        );
        form.appendChild(input);

        var message = document.createElement('div');
        message.setAttribute('style', 'margin-bottom:8px;font-size:12px;color:#b00020;');
        form.appendChild(message);

        var submit = document.createElement('button');
        submit.type = 'submit';
        submit.textContent = currentScript.dataset.emailCaptureCtaLabel || 'Subscribe';
        submit.setAttribute(
            'style',
            'background:#1a1a1a;color:#fff;border:none;padding:6px 12px;border-radius:4px;cursor:pointer;'
        );
        form.appendChild(submit);

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            message.textContent = '';

            var body = new URLSearchParams({ visitor_id: getVisitorId(), email: input.value });
            fetch(EMAIL_CAPTURE_ENDPOINT, { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (response) {
                    return response.json();
                })
                .then(function (data) {
                    if (data?.ok && data.confirm) {
                        // The store requires confirmation: say so instead of vanishing, or the
                        // visitor never looks for the confirmation email.
                        writeCookie(EMAIL_CAPTURE_DISMISSED_COOKIE, '1', 365);
                        var done = document.createElement('div');
                        done.setAttribute('role', 'status');
                        done.textContent = currentScript.dataset.emailCaptureConfirmText ||
                            'Check your inbox to confirm your subscription.';
                        form.replaceWith(done);
                    } else if (data?.ok) {
                        dismissEmailCapture(banner);
                    } else {
                        message.textContent = 'Please enter a valid email address.';
                    }
                })
                .catch(function () {});
        });

        banner.appendChild(form);
        banner.appendChild(createCloseButton('Close', function () {
            dismissEmailCapture(banner);
        }));

        document.body.appendChild(banner);
    }

    window.ordoTrack = track;
    window.ordoSubscribeToPush = subscribeToPush;
    window.ordoSubscribeToPriceWatch = subscribeToPriceWatch;
    window.ordoRenderSocialProof = renderSocialProof;
    window.ordoRenderLowStock = renderLowStock;
    window.ordoRenderCrossSell = renderCrossSell;
    window.ordoCaptureChannelConsent = captureChannelConsent;
    // page_view goes to dataLayer only: nothing on the server reads page_view rows, so posting
    // one on every pageview was a wasted request and insert. getVisitorId() still runs so a
    // first-time visitor gets the cookie on their first page, as before.
    whenAllowed(function () {
        getVisitorId();
        pushToDataLayer('page_view', null);
        captureAcquisitionSource();
        waitingEvents.splice(0).forEach(function (event) {
            track(event[0], event[1]);
        });
        startPolling(15, renderPollResponse);
        startExitIntentDetection();
        startEmailCaptureTimer();
    });
})();
