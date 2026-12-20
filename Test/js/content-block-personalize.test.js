'use strict';

const QUnit = require('qunit');
const path = require('path');
const { createDomEnv } = require('./support/dom-env');

const ABSOLUTE_PATH = path.join(__dirname, '..', '..', 'view/frontend/web/js/content-block-personalize.js');

/**
 * Plain IIFE like tracker.js: a fresh jsdom page with the given placeholders and cookie, a
 * recording fetch stub, then the script required for its load-time side effect.
 *
 * @param {Object} options
 * @param {String} [options.body] placeholder markup
 * @param {String} [options.cookie] raw cookie set before load
 * @param {Object|Function} [options.response] JSON the endpoint answers with
 * @param {String} [options.readyState] pretends the document is still loading
 */
function load(options) {
    const { dom } = createDomEnv(options.body || '');
    dom.reconfigure({ url: 'https://shop.test/page' });
    const document = dom.window.document;
    if (options.cookie) {
        document.cookie = options.cookie;
    }
    if (options.readyState) {
        Object.defineProperty(document, 'readyState', { value: options.readyState, configurable: true });
    }

    const fetchCalls = [];
    global.fetch = function (url, init) {
        fetchCalls.push({ url: url, init: init });
        if (options.reject) {
            return Promise.reject(new Error('offline'));
        }
        return Promise.resolve({
            json: function () {
                return Promise.resolve(options.response);
            }
        });
    };

    delete require.cache[require.resolve(ABSOLUTE_PATH)];
    require(ABSOLUTE_PATH);

    return { dom: dom, document: document, fetchCalls: fetchCalls };
}

function flush() {
    return new Promise(function (resolve) {
        setImmediate(resolve);
    });
}

const PLACEHOLDER = '<div data-ordo-personalized-block="recs" data-ordo-personalized-url="https://shop.test/ordo/track/contentblock/">guest</div>';

QUnit.module('Ordo_Automation/js/content-block-personalize', function () {
    QUnit.test('a guest (no flag cookie) makes no request and keeps the cached variant', async function (assert) {
        const env = load({ body: PLACEHOLDER });
        await flush();

        assert.strictEqual(env.fetchCalls.length, 0);
        assert.strictEqual(env.document.querySelector('[data-ordo-personalized-block]').innerHTML, 'guest');
    });

    QUnit.test('a flagged visitor gets their variant swapped into every placeholder of the block, one request per block', async function (assert) {
        const env = load({
            body: PLACEHOLDER + PLACEHOLDER
                + '<div data-ordo-personalized-block="other" data-ordo-personalized-url="https://shop.test/x/?a=1">o</div>',
            cookie: 'ordo_logged_in=1',
            response: { logged_in: true, html: '<p>For you</p>' }
        });
        await flush();

        assert.deepEqual(env.fetchCalls.map(function (c) { return c.url; }), [
            'https://shop.test/ordo/track/contentblock/?identifier=recs',
            'https://shop.test/x/?a=1&identifier=other'
        ]);
        assert.deepEqual(env.fetchCalls[0].init, { credentials: 'same-origin' });
        env.document.querySelectorAll('[data-ordo-personalized-block="recs"]').forEach(function (node) {
            assert.strictEqual(node.innerHTML, '<p>For you</p>');
        });
    });

    QUnit.test('the identifier is URL-encoded', async function (assert) {
        const env = load({
            body: '<div data-ordo-personalized-block="a b&amp;c" data-ordo-personalized-url="/cb/">g</div>',
            cookie: 'ordo_logged_in=1',
            response: { logged_in: true, html: null }
        });
        await flush();

        assert.strictEqual(env.fetchCalls[0].url, '/cb/?identifier=a%20b%26c');
    });

    QUnit.test('html=null keeps the cached variant', async function (assert) {
        const env = load({ body: PLACEHOLDER, cookie: 'ordo_logged_in=1', response: { logged_in: true, html: null } });
        await flush();

        assert.strictEqual(env.document.querySelector('[data-ordo-personalized-block]').innerHTML, 'guest');
    });

    QUnit.test('logged_in=false deletes the stale flag and keeps the cached variant', async function (assert) {
        const env = load({ body: PLACEHOLDER, cookie: 'ordo_logged_in=1', response: { logged_in: false, html: null } });
        await flush();

        assert.false(/ordo_logged_in=1/.test(env.document.cookie));
        assert.strictEqual(env.document.querySelector('[data-ordo-personalized-block]').innerHTML, 'guest');
    });

    QUnit.test('a failed request or a placeholder without a URL changes nothing', async function (assert) {
        const env = load({
            body: PLACEHOLDER + '<div data-ordo-personalized-block="nourl">n</div>',
            cookie: 'ordo_logged_in=1',
            reject: true
        });
        await flush();

        assert.strictEqual(env.fetchCalls.length, 1);
        assert.strictEqual(env.document.querySelector('[data-ordo-personalized-block]').innerHTML, 'guest');
    });

    QUnit.test('a flag cookie with another value, or a similarly named cookie, does not count', async function (assert) {
        const other = load({ body: PLACEHOLDER, cookie: 'ordo_logged_in=0' });
        const prefixed = load({ body: PLACEHOLDER, cookie: 'xordo_logged_in=1' });
        await flush();

        assert.strictEqual(other.fetchCalls.length + prefixed.fetchCalls.length, 0);
    });

    QUnit.test('runs on DOMContentLoaded while the document is still loading, and only once per page', async function (assert) {
        const env = load({
            body: PLACEHOLDER,
            cookie: 'ordo_logged_in=1',
            response: { logged_in: true, html: 'x' },
            readyState: 'loading'
        });
        assert.strictEqual(env.fetchCalls.length, 0, 'waits for the DOM');

        // A second copy of the script tag on the same page (two placeholders) must not run again.
        delete require.cache[require.resolve(ABSOLUTE_PATH)];
        require(ABSOLUTE_PATH);

        env.document.dispatchEvent(new env.dom.window.Event('DOMContentLoaded'));
        await flush();

        assert.strictEqual(env.fetchCalls.length, 1, 'one run, from the DOMContentLoaded listener');
    });
});
