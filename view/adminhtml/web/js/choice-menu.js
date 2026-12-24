/**
 * A menu to choose one thing from: choices in groups under short headings, each with an icon, in two
 * columns so that all of them are visible at once, and a search box when there are many. Used wherever
 * Ordo's admin offers a kind of condition or action to add.
 */
define(['Ordo_Automation/js/ordo-dom'], function (dom) {
    'use strict';

    // Up to this many choices are found faster by looking than by typing.
    var MAX_WITHOUT_SEARCH = 8,
        // One icon for a condition, action or trigger wherever it is shown.
        ICON_BY_TYPE = {
            tag: 'tag', visitor_tag: 'tag', event_occurred: 'cursor', country_in: 'pin',
            customer_group_is: 'users', in_segment: 'users', not_in_segment: 'users',
            on_segment_list: 'users',
            order_placed_by: 'users',
            order_total_gte: 'coin', cart_subtotal_gte: 'coin', refund_total_gte: 'coin',
            monetary_total_at_least: 'coin', monetary_percentile_at_least: 'coin', clv_at_least: 'coin',
            order_frequency_at_least: 'bag', order_frequency_percentile_at_least: 'bag', purchased_sku: 'bag',
            recency_days_at_most: 'clock', recency_percentile_at_least: 'clock',
            reorder_cycle_at_risk: 'clock', churn_risk_at_least: 'clock', purchased_category: 'grid',
            score_at_least: 'star', loyalty_tier_at_least: 'medal', message_engaged: 'mail',
            nps_score_at_least: 'chat', nps_score_at_most: 'chat', survey_response_equals: 'chat',
            group: 'grid',

            add_tag: 'tag', remove_tag: 'tag', add_points: 'star', add_loyalty_points: 'medal',
            assign_lead_routing_rule: 'users', change_customer_group: 'users',
            send_email: 'mail', send_sms: 'chat', send_rcs: 'chat',
            send_whatsapp: 'chat', send_push: 'chat', popup: 'cursor', notify: 'cursor', nps_survey: 'chat',
            generic_survey: 'chat',
            generate_coupon: 'coin', add_product_recommendations: 'bag', add_dynamic_content: 'grid',
            split: 'users', send_webhook: 'pin', send_ga4_event: 'pin', send_meta_conversion_event: 'pin',

            order_placed: 'bag', order_shipped: 'bag', order_canceled: 'bag', order_refunded: 'coin',
            review_request_due: 'chat', cart_abandoned: 'bag', checkout_abandoned: 'bag',
            browse_abandoned: 'cursor', wishlist_abandoned: 'star', customer_registered: 'users',
            customer_anniversary: 'medal', customer_inactive: 'clock', tag_added: 'tag',
            score_threshold_crossed: 'star', referral_signed_up: 'users', referral_converted: 'users',
            price_drop: 'coin', back_in_stock: 'grid', search_no_results: 'cursor',
            loyalty_points_expiring: 'medal', coupon_expiring: 'clock', scheduled_at: 'clock',
            recurring_schedule: 'clock', segment_blast: 'users', segment_joined: 'users', segment_left: 'users', visitor_tag_added: 'tag',
            exit_intent: 'cursor', webhook_received: 'pin'
        },
        el = dom.el;

    /**
     * @param {String} type
     * @return {SVGElement} a star for a type of another module
     */
    function icon(type) {
        return dom.icon(ICON_BY_TYPE[type] || 'star');
    }

    /**
     * @param {HTMLElement} parent the menu is added here, so that the page's own styles apply
     * @param {Object} options
     * @param {String} options.title names the menu; its heading when there is no search box
     * @param {String} options.search
     * @param {String} options.close
     * @param {String} options.nothingFound
     * @param {Array<{label: String, items: Array<{value: String, label: String,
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
            }, [icon(item.value), el('span', {text: item.label})]);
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
        icon: icon,
        open: open
    };
});
