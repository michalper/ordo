/**
 * Swaps the logged-in customer's own variant into personalized content blocks on a
 * full-page-cached page (see Block\Frontend\ContentBlock\Render). Dependency-free, like
 * tracker.js. Loaded once per placeholder with `defer`; runs once per page.
 *
 * Guests make no request: the fetch only happens when the ordo_logged_in cookie
 * (Model\ContentBlock\PersonalizationCookie) is set. If the server says the visitor is not
 * logged in after all (expired session), the stale cookie is deleted and the cached guest
 * variant stays.
 */
(function () {
    'use strict';

    var COOKIE_NAME = 'ordo_logged_in';
    var BLOCK_ATTR = 'data-ordo-personalized-block';
    var URL_ATTR = 'data-ordo-personalized-url';

    if (window.ordoPersonalizedContentBlocksStarted) {
        return;
    }
    window.ordoPersonalizedContentBlocksStarted = true;

    function isFlaggedLoggedIn() {
        return new RegExp('(?:^|; )' + COOKIE_NAME + '=1(?:;|$)').test(document.cookie);
    }

    function forgetLoggedIn() {
        document.cookie = COOKIE_NAME + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
    }

    function fill(identifier, url, placeholders) {
        var separator = url.indexOf('?') === -1 ? '?' : '&';

        return fetch(url + separator + 'identifier=' + encodeURIComponent(identifier), { credentials: 'same-origin' })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                if (data?.logged_in === false) {
                    forgetLoggedIn();
                    return;
                }
                if (typeof data?.html === 'string') {
                    placeholders.forEach(function (placeholder) {
                        placeholder.innerHTML = data.html;
                    });
                }
            })
            .catch(function () {
                // Keep the cached guest variant.
            });
    }

    function run() {
        if (!isFlaggedLoggedIn()) {
            return;
        }

        var byIdentifier = {};
        Array.prototype.forEach.call(document.querySelectorAll('[' + BLOCK_ATTR + ']'), function (placeholder) {
            var identifier = placeholder.getAttribute(BLOCK_ATTR);
            if (!Object.prototype.hasOwnProperty.call(byIdentifier, identifier)) {
                byIdentifier[identifier] = { url: placeholder.getAttribute(URL_ATTR), placeholders: [] };
            }
            byIdentifier[identifier].placeholders.push(placeholder);
        });

        Object.keys(byIdentifier).forEach(function (identifier) {
            var entry = byIdentifier[identifier];
            if (entry.url) {
                fill(identifier, entry.url, entry.placeholders);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run, { once: true });
    } else {
        run();
    }
})();
