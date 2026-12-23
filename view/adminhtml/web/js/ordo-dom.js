/**
 * Builds the elements and line icons of Ordo's own admin controls (the segment condition editor, the
 * menus of choice-menu.js). No text is ever parsed as HTML.
 */
define(['jquery'], function ($) {
    'use strict';

    var SVG = 'http://www.w3.org/2000/svg',
        ICONS = {
            pin: 'M12 21s7-6 7-11a7 7 0 0 0-14 0c0 5 7 11 7 11zM12 12a2 2 0 1 0 0-4 2 2 0 0 0 0 4',
            users: 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7M2.5 20a6.5 6.5 0 0 1 13 0'
                + 'M16 4.5a3.5 3.5 0 0 1 0 6.5M18 14.5a6 6 0 0 1 3.5 5.5',
            tag: 'M3 12V4h8l10 10-8 8zM7.5 8h.01',
            coin: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18M12 7v10M15 9.5c-1-1.5-6-1.5-6 .8'
                + ' 0 2.4 6 1.2 6 3.6 0 2.2-5 2.2-6 .6',
            bag: 'M5 8h14l1 13H4zM8.5 8V6.5a3.5 3.5 0 0 1 7 0V8',
            clock: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18M12 7v5l3.5 2',
            grid: 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
            star: 'M12 3l2.7 5.8 6.3.8-4.6 4.3 1.2 6.3L12 17l-5.6 3.2 1.2-6.3L3 9.6l6.3-.8z',
            medal: 'M12 21a6 6 0 1 0 0-12 6 6 0 0 0 0 12M8.5 10 6 3h12l-2.5 7',
            mail: 'M3 5h18v14H3zM3 6l9 7 9-7',
            chat: 'M4 5h16v11H10l-5 4v-4H4z',
            cursor: 'M5 3l14 8-6 2-3 6z',
            trash: 'M4 7h16M9 7V4h6v3M6 7l1 14h10l1-14'
        };

    /**
     * @param {String} tag
     * @param {?Object} attributes `text` sets the content, on* adds a listener, the rest are attributes
     * @param {?Array} children
     * @return {HTMLElement}
     */
    function el(tag, attributes, children) {
        var node = document.createElement(tag);

        Object.keys(attributes || {}).forEach(function (name) {
            var value = attributes[name];

            if (name === 'text') {
                node.textContent = value;
            } else if (typeof value === 'function') {
                // jQuery, not addEventListener: the product suggestions fill the field with jQuery's
                // trigger(), which native listeners never hear.
                $(node).on(name.slice(2), value);
            } else if (value !== null && value !== false) {
                node.setAttribute(name, value);
            }
        });
        (children || []).forEach(function (child) {
            node.append(child);
        });

        return node;
    }

    function icon(name) {
        var svg = document.createElementNS(SVG, 'svg'),
            path = document.createElementNS(SVG, 'path');

        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        path.setAttribute('d', ICONS[name]);
        svg.append(path);

        return svg;
    }

    return {
        el: el,
        icon: icon
    };
});
