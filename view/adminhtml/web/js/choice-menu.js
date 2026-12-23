/**
 * A menu to choose one thing from: choices in groups under short headings, each with an icon, in two
 * columns so that all of them are visible at once, and a search box when there are many. Used wherever
 * Ordo's admin offers a kind of condition or action to add.
 */
define(['Ordo_Automation/js/ordo-dom'], function (dom) {
    'use strict';

    // Up to this many choices are found faster by looking than by typing.
    var MAX_WITHOUT_SEARCH = 8,
        el = dom.el;

    /**
     * @param {HTMLElement} parent the menu is added here, so that the page's own styles apply
     * @param {Object} options
     * @param {String} options.title names the menu; its heading when there is no search box
     * @param {String} options.search
     * @param {String} options.close
     * @param {String} options.nothingFound
     * @param {Array<{label: String, items: Array<{value: String, label: String, icon: ?String,
     *     keywords: ?String}>}>} options.groups `keywords`: other words a choice is found by
     * @param {Function} options.onChoose gets the chosen value
     */
    function open(parent, options) {
        var count = options.groups.reduce(function (sum, group) {
                return sum + group.items.length;
            }, 0),
            results = el('div', {class: 'ordo-menu-list'}),
            search = el('input', {
                type: 'search',
                class: 'admin__control-text ordo-menu-search',
                placeholder: options.search,
                'aria-label': options.search,
                oninput: show
            }),
            menu = el('dialog', {
                class: 'ordo-menu',
                'aria-label': options.title,
                onclose: close,
                onclick: function (event) {
                    // Only a click on the backdrop targets the dialog itself.
                    if (event.target === menu) {
                        close();
                    }
                }
            }, [
                el('div', {class: 'ordo-menu-head'}, [
                    count > MAX_WITHOUT_SEARCH ? search : el('strong', {text: options.title}),
                    el('button', {type: 'button', class: 'ordo-menu-close', text: options.close, onclick: close})
                ]),
                results
            ]);

        function close() {
            menu.remove();
        }

        function isFound(group, item) {
            return [group.label, item.label, item.keywords].join(' ').toLowerCase()
                .includes(search.value.trim().toLowerCase());
        }

        function drawItem(item) {
            return el('button', {
                type: 'button',
                'data-ordo-choice': item.value,
                onclick: function () {
                    close();
                    options.onChoose(item.value);
                }
            }, [dom.icon(item.icon || 'star'), el('span', {text: item.label})]);
        }

        function show() {
            var groups = options.groups.map(function (group) {
                return {
                    label: group.label,
                    items: group.items.filter(isFound.bind(null, group))
                };
            }).filter(function (group) {
                return group.items.length > 0;
            });

            results.replaceChildren.apply(results, groups.length ? groups.map(function (group) {
                return el('section', {}, [el('h3', {text: group.label})].concat(group.items.map(drawItem)));
            }) : [el('p', {text: options.nothingFound})]);
        }

        show();
        parent.append(menu);
        if (menu.showModal) {
            menu.showModal();
        } else {
            menu.setAttribute('open', 'open');
        }
        if (count > MAX_WITHOUT_SEARCH) {
            search.focus();
        }
    }

    return {
        open: open
    };
});
