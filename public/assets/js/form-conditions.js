/*
 * Conditional field visibility for Vale forms.
 *
 * A field wrapper carrying `data-vl-conditions` is shown only while its rules
 * match the current answers. Hidden wrappers are also disabled, so the browser
 * neither validates nor submits them — a required conditional field must not
 * block a submission while it is hidden.
 *
 * Loaded by the standalone form page and by the [form] shortcode. The helper is
 * idempotent: the second and later copies re-scan the document instead of
 * binding a second set of listeners.
 */
(function () {
    'use strict';

    if (window.__vlFormConditionsLoaded) {
        if (typeof window.__vlFormConditionsScan === 'function') {
            window.__vlFormConditionsScan();
        }
        return;
    }
    window.__vlFormConditionsLoaded = true;

    function hasValue(value) {
        if (Array.isArray(value)) {
            return value.length > 0;
        }

        return String(value === null || value === undefined ? '' : value).trim() !== '';
    }

    function equals(value, expected) {
        if (Array.isArray(value)) {
            return false;
        }

        return String(value === null || value === undefined ? '' : value).trim() === expected;
    }

    function contains(value, expected) {
        var values = Array.isArray(value) ? value : [value];

        for (var i = 0; i < values.length; i++) {
            var item = values[i] === null || values[i] === undefined ? '' : values[i];
            if (String(item).trim() === expected) {
                return true;
            }
        }

        return false;
    }

    // One pass over the form per refresh; every rule then reads from this map.
    function collectValues(form) {
        var nodes = form.querySelectorAll('input, select, textarea');
        var collected = { single: Object.create(null), multi: Object.create(null) };

        for (var i = 0; i < nodes.length; i++) {
            var node = nodes[i];
            var name = node.getAttribute('name') || '';

            if (node.type === 'checkbox') {
                collected.single[name] = node.checked ? (node.value || '1') : '';
                if (node.checked) {
                    (collected.multi[name] = collected.multi[name] || []).push(node.value);
                }
            } else if (node.type === 'radio') {
                if (node.checked) {
                    collected.single[name] = node.value;
                }
            } else {
                collected.single[name] = node.value;
            }
        }

        return collected;
    }

    function readValue(values, name) {
        var single = 'fields[' + name + ']';
        var value = values.single[single];

        return values.multi[single + '[]'] || (value === undefined ? '' : value);
    }

    function matches(values, rule) {
        var value = readValue(values, rule.field || '');
        var expected = rule.value || '';

        switch (rule.operator) {
            case 'checked':
                return hasValue(value);
            case 'unchecked':
                return !hasValue(value);
            case 'is_empty':
                return !hasValue(value);
            case 'is_not_empty':
                return hasValue(value);
            case 'contains':
                return contains(value, expected);
            case 'not_contains':
                return !contains(value, expected);
            case 'not_equals':
                return !equals(value, expected);
            default:
                return equals(value, expected);
        }
    }

    function apply(wrapper, values) {
        var conditions = conditionsFor(wrapper);
        var visible = true;

        if (conditions && conditions.rules.length > 0) {
            var results = conditions.rules.map(function (rule) {
                return matches(values, rule);
            });

            visible = conditions.logic === 'any'
                ? results.indexOf(true) !== -1
                : results.indexOf(false) === -1;
        }

        wrapper.style.display = visible ? '' : 'none';

        var nodes = wrapper.querySelectorAll('input, select, textarea');
        for (var i = 0; i < nodes.length; i++) {
            nodes[i].disabled = !visible;
        }
    }

    function conditionsFor(wrapper) {
        if (wrapper.__vlConditions === undefined) {
            var parsed = null;

            try {
                parsed = JSON.parse(wrapper.getAttribute('data-vl-conditions') || 'null');
            } catch (error) {
                parsed = null;
            }

            wrapper.__vlConditions = parsed && Array.isArray(parsed.rules) ? parsed : null;
        }

        return wrapper.__vlConditions;
    }

    function refresh(form) {
        var wrappers = form.querySelectorAll('[data-vl-conditions]');
        var values = collectValues(form);

        for (var i = 0; i < wrappers.length; i++) {
            apply(wrappers[i], values);
        }
    }

    function setup(form) {
        if (form.__vlConditionsReady) {
            refresh(form);
            return;
        }

        form.__vlConditionsReady = true;
        form.addEventListener('change', function () {
            refresh(form);
        });
        refresh(form);
    }

    function scan() {
        var forms = document.querySelectorAll('form');

        for (var i = 0; i < forms.length; i++) {
            if (forms[i].querySelector('[data-vl-conditions]')) {
                setup(forms[i]);
            }
        }
    }

    window.__vlFormConditionsScan = scan;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scan);
    } else {
        scan();
    }
})();
