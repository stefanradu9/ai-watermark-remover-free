(function () {
    'use strict';

    // Searchable picker: the visible text box lists matches by name, the chosen ID goes into a hidden input.
    function attach(options) {
        const input = options.input;
        const hidden = options.hidden;
        if (!input || !hidden) {
            return null;
        }
        const list = document.createElement('ul');
        list.id = input.id + '-list';
        list.className = 'aiwmr-picker__list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        input.insertAdjacentElement('afterend', list);
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', list.id);
        input.setAttribute('autocomplete', 'off');

        let items = [];
        let active = -1;
        let timer = 0;
        let sequence = 0;

        function close() {
            list.hidden = true;
            active = -1;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        }

        function choose(index) {
            const item = items[index];
            if (!item) {
                return;
            }
            hidden.value = String(item.id);
            input.value = item.label;
            close();
            hidden.dispatchEvent(new Event('change', { bubbles: true }));
        }

        function render() {
            list.textContent = '';
            if (!items.length) {
                const empty = document.createElement('li');
                empty.className = 'aiwmr-picker__empty';
                empty.textContent = options.emptyText || 'No matches.';
                list.appendChild(empty);
            }
            items.forEach(function (item, index) {
                const option = document.createElement('li');
                option.id = list.id + '-' + index;
                option.className = 'aiwmr-picker__option';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', index === active ? 'true' : 'false');
                option.textContent = item.label;
                // Keep focus in the text box so the click is not lost to blur.
                option.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                });
                option.addEventListener('click', function () {
                    choose(index);
                });
                list.appendChild(option);
            });
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            if (active >= 0) {
                input.setAttribute('aria-activedescendant', list.id + '-' + active);
                const current = document.getElementById(list.id + '-' + active);
                if (current && current.scrollIntoView) {
                    current.scrollIntoView({ block: 'nearest' });
                }
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        }

        // With a choice already made, the box holds its label: list everything instead of searching for it.
        function load() {
            const mine = ++sequence;
            Promise.resolve(options.source(hidden.value ? '' : input.value.trim())).then(function (result) {
                if (mine !== sequence || document.activeElement !== input) {
                    return;
                }
                items = Array.isArray(result) ? result : [];
                active = items.length ? 0 : -1;
                render();
            }).catch(function () {
                if (mine === sequence && document.activeElement === input) {
                    items = [];
                    render();
                }
            });
        }

        input.addEventListener('input', function () {
            hidden.value = '';
            window.clearTimeout(timer);
            timer = window.setTimeout(load, 250);
        });
        input.addEventListener('focus', function () {
            if (input.select) {
                input.select();
            }
            load();
        });
        input.addEventListener('blur', close);
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) {
                    load();
                    return;
                }
                if (items.length) {
                    active = (active + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
                    render();
                }
            } else if (event.key === 'Enter') {
                if (!list.hidden && active >= 0) {
                    event.preventDefault();
                    choose(active);
                }
            } else if (event.key === 'Escape') {
                close();
            }
        });

        return {
            reset: function () {
                hidden.value = '';
                input.value = '';
                items = [];
                close();
            },
            set: function (id, label) {
                hidden.value = String(id);
                input.value = label;
            }
        };
    }

    // Join query parameters onto a REST base that may already carry ?rest_route=.
    function url(base, path, params) {
        const query = Object.keys(params || {}).map(function (key) {
            return encodeURIComponent(key) + '=' + encodeURIComponent(params[key]);
        }).join('&');
        const full = base + path;
        return query ? full + (full.indexOf('?') === -1 ? '?' : '&') + query : full;
    }

    window.AIWMRPicker = { attach: attach, url: url };
}());
