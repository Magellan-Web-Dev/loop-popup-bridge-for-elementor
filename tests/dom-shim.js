'use strict';

/**
 * The smallest DOM the frontend bundle will run against.
 *
 * Not a DOM implementation and not trying to be: the bundle is one IIFE with no
 * exports, so the only honest way to test the click path is to run the real file
 * and drive it through the surface a browser gives it. Everything here exists
 * because some line of loop-popup-bridge.js calls it — nothing is speculative.
 *
 * What it deliberately does NOT model: the popup's own content. Popups never
 * become "ready", so the fill pass never runs. That is the point of these tests —
 * they are about what the selection event carries at click time, which is
 * supposed to be settled before any popup exists.
 */

class FakeElement {
    constructor(attrs = {}, tag = 'div') {
        this.tagName = tag.toUpperCase();
        this.attributes = Object.assign({}, attrs);
        this.children = [];
        this.parent = null;
    }

    getAttribute(name) {
        return Object.prototype.hasOwnProperty.call(this.attributes, name)
            ? this.attributes[name]
            : null;
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    hasAttribute(name) {
        return Object.prototype.hasOwnProperty.call(this.attributes, name);
    }

    /** Supports only the selector forms the bundle actually uses on a trigger. */
    matches(selector) {
        return selector.split(',').some((part) => {
            part = part.trim();

            var attr = part.match(/^\[([a-z0-9-]+)="([^"]*)"\]$/i);
            if (attr) { return this.getAttribute(attr[1]) === attr[2]; }

            var bare = part.match(/^\[([a-z0-9-]+)\]$/i);
            if (bare) { return this.hasAttribute(bare[1]); }

            return false;
        });
    }

    closest(selector) {
        var node = this;
        while (node) {
            if (node.matches && node.matches(selector)) { return node; }
            node = node.parent;
        }
        return null;
    }

    descendants() {
        var out = [];
        this.children.forEach((child) => {
            out.push(child);
            out = out.concat(child.descendants());
        });
        return out;
    }

    querySelectorAll(selector) {
        return this.descendants().filter((el) => el.matches(selector));
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }

    appendChild(child) {
        child.parent = this;
        this.children.push(child);
        return child;
    }
}

function createEnvironment() {
    var listeners = {};
    var root = new FakeElement({}, 'body');

    var document = {
        readyState: 'complete',
        body: root,
        documentElement: root,

        addEventListener(type, handler) {
            (listeners[type] = listeners[type] || []).push(handler);
        },
        removeEventListener(type, handler) {
            listeners[type] = (listeners[type] || []).filter((h) => h !== handler);
        },
        dispatchEvent(event) {
            (listeners[event.type] || []).slice().forEach((handler) => handler(event));
            return true;
        },

        querySelectorAll: (selector) => root.querySelectorAll(selector),
        querySelector: (selector) => root.querySelector(selector),
        getElementById: () => null,
        createElement: (tag) => new FakeElement({}, tag),
    };

    var window = {
        document: document,
        addEventListener() {},
        removeEventListener() {},
        setTimeout: setTimeout,
        clearTimeout: clearTimeout,
        // Absent on purpose: jQuery, elementorFrontend, elementorProFrontend,
        // MutationObserver. Each is optional in the bundle, and leaving them out
        // keeps a test from depending on Elementor being modelled correctly.
    };

    window.window = window;

    return { window: window, document: document, root: root, listeners: listeners };
}

/** Builds a trigger element and attaches it to the document body. */
function addTrigger(env, postId, popupId) {
    return env.root.appendChild(new FakeElement({
        'data-lpb-trigger':  '1',
        'data-lpb-post-id':  String(postId),
        'data-lpb-popup-id': String(popupId),
    }));
}

module.exports = { FakeElement, createEnvironment, addTrigger };
