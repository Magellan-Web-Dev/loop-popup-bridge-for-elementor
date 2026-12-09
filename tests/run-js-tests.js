'use strict';

/**
 * Regression suite for the frontend's side of the complete payload.
 *
 * Run: node tests/run-js-tests.js
 *
 * These run the real assets/js/loop-popup-bridge.js inside a minimal DOM (see
 * dom-shim.js) and drive it with clicks. What is asserted is the thing the
 * refactor is for: what `lpb:item-selected` carries, and when.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { createEnvironment, addTrigger } = require('./dom-shim');

const BUNDLE = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'loop-popup-bridge.js'), 'utf8');

const BASE_FIELDS = [
    'title', 'excerpt', 'content', 'permalink', 'featured_image',
    'featured_image_alt', 'post_type', 'date', 'modified', 'categories',
];

/** A payload shaped exactly as PostPayload::build() returns one. */
function completePayload(postId, overrides = {}) {
    const data = {
        id: postId,
        title: 'Retirement Planning Workshop',
        excerpt: 'An evening session.',
        content: '<p>Full body copy.</p>',
        permalink: 'https://example.test/?p=' + postId,
        featured_image: '',
        featured_image_alt: '',
        post_type: 'events',
        date: '2026-03-14',
        modified: '2026-03-15',
        categories: [],
        custom_meta: {
            event_date: '2026-03-14',
            external_registration_url_link: 'https://tickets.example.test/evt/' + postId,
            is_virtual: false,
            seats_remaining: 0,
        },
        meta_keys_loaded: ['event_date', 'external_registration_url_link', 'is_virtual', 'seats_remaining'],
        fields_loaded: BASE_FIELDS.slice(),
    };

    return Object.assign(data, overrides);
}

/**
 * Boots the bundle against a fresh DOM.
 *
 * @param {Object} options.posts        Inline payloads, as PHP would have printed.
 * @param {Function} options.fetchImpl  Stands in for window.fetch.
 */
function boot(options = {}) {
    const env = createEnvironment();
    const posts = options.posts || {};
    const postMetaKeys = {};

    Object.keys(posts).forEach((id) => {
        postMetaKeys[id] = {};
        (posts[id].meta_keys_loaded || []).forEach((key) => { postMetaKeys[id][key] = true; });
    });

    env.window.LoopPopupBridge = {
        activePostId: null,
        activePopupId: null,
        posts: posts,
        postMetaKeys: postMetaKeys,
        popupMetaKeys: options.popupMetaKeys || {},
        baseFields: BASE_FIELDS.slice(),
        restUrl: 'https://example.test/wp-json/loop-popup-bridge/v1/post/',
        nonce: 'test-nonce',
    };

    const requests = [];

    env.window.fetch = function (url) {
        requests.push(url);

        if (!options.fetchImpl) {
            return Promise.reject(new Error('unexpected fetch: ' + url));
        }

        return options.fetchImpl(url);
    };

    const events = [];
    env.document.addEventListener('lpb:item-selected', (event) => events.push(event));

    const sandbox = {
        window: env.window,
        document: env.document,
        fetch: env.window.fetch,
        setTimeout,
        clearTimeout,
        Promise,
        Object,
        Array,
        JSON,
        String,
        Number,
        Math,
        parseInt,
        Error,
        // Two frames, collapsed to a macrotask: the bundle defers the click body
        // by two requestAnimationFrame hops and nothing here paints.
        requestAnimationFrame: (cb) => setTimeout(cb, 0),
        CustomEvent: class CustomEvent {
            constructor(type, init) {
                this.type = type;
                this.detail = (init || {}).detail;
                this.bubbles = !!(init || {}).bubbles;
            }
        },
        console: { warn() {}, error() {}, log() {} },
    };

    sandbox.globalThis = sandbox;
    vm.createContext(sandbox);
    vm.runInContext(BUNDLE, sandbox);

    return { env, events, requests, LPB: env.window.LoopPopupBridge };
}

/** Clicks a trigger and waits long enough for the bundle's deferred work to run. */
function click(ctx, element) {
    ctx.env.document.dispatchEvent({
        type: 'click',
        target: element,
        preventDefault() {},
        stopImmediatePropagation() {},
    });

    return new Promise((resolve) => setTimeout(resolve, 60));
}

// ── Harness ───────────────────────────────────────────────────────────────────

let passed = 0;
const failed = [];

async function test(name, body) {
    try {
        await body();
        passed++;
        console.log(`  \x1b[32m✓\x1b[0m ${name}`);
    } catch (err) {
        failed.push([name, err.message]);
        console.log(`  \x1b[31m✗\x1b[0m ${name}\n      ${err.message}`);
    }
}

function assertSame(expected, actual, message) {
    const a = JSON.stringify(expected);
    const b = JSON.stringify(actual);

    if (a !== b) {
        throw new Error(`${message}\n      expected: ${a}\n      actual:   ${b}`);
    }
}

function assertTrue(value, message) {
    if (value !== true) {
        throw new Error(`${message} — got ${JSON.stringify(value)}`);
    }
}

// ── Tests ─────────────────────────────────────────────────────────────────────

(async function () {
    console.log('\nPreloaded trigger\n');

    await test('the compatibility listener reads the URL with no hidden widget and no fetch', async () => {
        const ctx = boot({ posts: { 14223: completePayload(14223) } });
        const trigger = addTrigger(ctx.env, 14223, 2417);

        // Verbatim shape of the listener in the field.
        let opened = '';
        ctx.env.document.addEventListener('lpb:item-selected', (e) => {
            opened = e.detail.post.custom_meta.external_registration_url_link || '';
        });

        await click(ctx, trigger);

        assertSame('https://tickets.example.test/evt/14223', opened, 'the listener must receive the URL');
        assertSame([], ctx.requests, 'and must not have cost a network request');
    });

    await test('the event fires once, with the documented detail shape', async () => {
        const ctx = boot({ posts: { 14223: completePayload(14223) } });

        await click(ctx, addTrigger(ctx.env, 14223, 2417));

        assertSame(1, ctx.events.length, 'exactly one event per click');
        assertSame(
            ['postId', 'popupId', 'post'],
            Object.keys(ctx.events[0].detail),
            'detail keys are unchanged'
        );
        assertSame(14223, ctx.events[0].detail.postId, 'postId');
        assertSame(2417, ctx.events[0].detail.popupId, 'popupId');
        assertTrue(ctx.events[0].bubbles, 'still bubbles');
    });

    await test('value types survive the trip to the listener', async () => {
        const ctx = boot({ posts: { 14223: completePayload(14223) } });

        await click(ctx, addTrigger(ctx.env, 14223, 2417));

        const meta = ctx.events[0].detail.post.custom_meta;

        assertSame(false, meta.is_virtual, 'false stays false, not ""');
        assertSame(0, meta.seats_remaining, 'zero stays zero');
    });

    await test('a popup binding nothing still gets the full custom_meta', async () => {
        const ctx = boot({
            posts: { 14223: completePayload(14223) },
            popupMetaKeys: { 2417: [] },
        });

        await click(ctx, addTrigger(ctx.env, 14223, 2417));

        assertTrue(
            'external_registration_url_link' in ctx.events[0].detail.post.custom_meta,
            'bindings no longer decide what a listener can read'
        );
    });

    console.log('\nAJAX-inserted trigger\n');

    await test('a trigger with no preloaded payload fetches before announcing', async () => {
        const ctx = boot({
            posts: {},
            fetchImpl: () => Promise.resolve({
                ok: true,
                json: () => Promise.resolve(completePayload(14224)),
            }),
        });

        await click(ctx, addTrigger(ctx.env, 14224, 2417));

        assertSame(1, ctx.events.length, 'one event');
        assertSame(
            'https://tickets.example.test/evt/14224',
            ctx.events[0].detail.post.custom_meta.external_registration_url_link,
            'carrying the fetched ACF value'
        );
        assertTrue(ctx.requests.length > 0, 'and it did take a request to get there');
    });

    await test('a failed fetch announces nothing rather than announcing a hole', async () => {
        const ctx = boot({
            posts: {},
            fetchImpl: () => Promise.resolve({ ok: false, status: 500 }),
        });

        await click(ctx, addTrigger(ctx.env, 14224, 2417));

        assertSame(0, ctx.events.length, 'no event with no data behind it');
    });

    console.log('\nTrimmed inline payload (lpb_preload_fields)\n');

    await test('an entry missing a base field is refetched before the event fires', async () => {
        const trimmed = completePayload(14223);
        delete trimmed.content;
        trimmed.fields_loaded = BASE_FIELDS.filter((f) => f !== 'content');

        const ctx = boot({
            posts: { 14223: trimmed },
            fetchImpl: () => Promise.resolve({
                ok: true,
                json: () => Promise.resolve(completePayload(14223)),
            }),
        });

        await click(ctx, addTrigger(ctx.env, 14223, 2417));

        assertSame(1, ctx.events.length, 'one event');
        assertSame(
            '<p>Full body copy.</p>',
            ctx.events[0].detail.post.content,
            'the listener must get the field the page trimmed, not undefined'
        );
        assertTrue(ctx.requests.length > 0, 'which costs the one request trimming is meant to cost');
    });

    await test('a pre-fields_loaded payload is judged on presence, not refetched forever', async () => {
        // What a full-page cache written by an older build would serve.
        const legacy = completePayload(14223);
        delete legacy.fields_loaded;

        const ctx = boot({ posts: { 14223: legacy } });

        await click(ctx, addTrigger(ctx.env, 14223, 2417));

        assertSame(1, ctx.events.length, 'still announces');
        assertSame([], ctx.requests, 'and still without a request, since every field is present');
    });

    console.log('\nCache merging\n');

    await test('a narrow response cannot shrink a wider cached entry', async () => {
        const ctx = boot({
            posts: {},
            fetchImpl: (url) => Promise.resolve({
                ok: true,
                json: () => Promise.resolve(
                    url.indexOf('14225') !== -1
                        ? completePayload(14225)
                        // Second response: no custom_meta at all, and short a base field.
                        : Object.assign(completePayload(14225), {
                            custom_meta: {},
                            meta_keys_loaded: [],
                            content: undefined,
                            fields_loaded: ['title'],
                        })
                ),
            }),
        });

        const trigger = addTrigger(ctx.env, 14225, 2417);

        await click(ctx, trigger);
        const first = JSON.parse(JSON.stringify(ctx.LPB.posts[14225].custom_meta));

        await click(ctx, trigger);

        assertSame(first, ctx.LPB.posts[14225].custom_meta, 'custom_meta must not shrink');
        assertTrue(
            ctx.LPB.posts[14225].fields_loaded.indexOf('content') !== -1,
            'nor may fields_loaded forget a field the cache still holds'
        );
    });

    console.log('');

    if (failed.length) {
        console.log(`\x1b[31m${failed.length} failed\x1b[0m, ${passed} passed\n`);
        failed.forEach(([name, message]) => console.log(`  • ${name}\n    ${message}\n`));
        process.exit(1);
    }

    console.log(`\x1b[32mAll ${passed} tests passed.\x1b[0m\n`);
})();
