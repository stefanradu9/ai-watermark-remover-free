(function () {
    'use strict';

    const config = window.AIWMRAdmin || {};
    const i18n = config.i18n || {};
    const output = document.getElementById('aiwmr-output');
    const adminSurface = output ? output.closest('.aiwmr-admin') : null;
    const typeSelect = document.getElementById('aiwmr-type');
    const modeSelect = document.getElementById('aiwmr-mode');
    const modeLabel = modeSelect ? (modeSelect.closest('label') || document.querySelector('[data-aiwmr-field="mode"]')) : null;
    const inFlight = {};

    const { show, clearResult, keptNote } = window.AIWMRCreateResult(i18n, output, modeSelect);

    function request(path, body, method) {
        const options = { method: method || 'POST', headers: { 'X-WP-Nonce': config.nonce } };
        if (body) {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(body);
        }
        // Full URLs come from AIWMRPicker.url, which keeps ?rest_route= bases working.
        return fetch(path.indexOf('http') === 0 ? path : config.restUrl + path, options).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok) {
                    throw data;
                }
                return data;
            });
        });
    }

    function begin(key, buttons) {
        if (inFlight[key]) {
            return false;
        }
        inFlight[key] = true;
        buttons.forEach(function (button) {
            button.disabled = true;
            button.setAttribute('aria-disabled', 'true');
            button.classList.add('aiwmr-busy');
        });
        updateOutputBusy();
        return true;
    }

    function end(key, buttons) {
        inFlight[key] = false;
        buttons.forEach(function (button) {
            button.disabled = false;
            button.removeAttribute('aria-disabled');
            button.classList.remove('aiwmr-busy');
        });
        updateOutputBusy();
    }

    function updateOutputBusy() {
        const busy = Object.keys(inFlight).some(function (key) {
            return inFlight[key];
        });
        if (output) {
            output.setAttribute('aria-busy', busy ? 'true' : 'false');
        }
        if (adminSurface) {
            adminSurface.setAttribute('aria-busy', busy ? 'true' : 'false');
        }
    }

    function send(key, button, path, body, title, onDone) {
        if (!begin(key, [button])) {
            return;
        }
        request(path, body).then(function (data) {
            if (onDone) {
                onDone(data, title);
            } else {
                show(data, title);
            }
        }).catch(function (error) {
            show(error, title);
        }).then(function () {
            end(key, [button]);
        });
    }

    function objectId() {
        return parseInt(document.getElementById('aiwmr-object-id').value, 10) || 0;
    }

    function objectTitle() {
        return document.getElementById('aiwmr-object-search').value;
    }

    function operationId() {
        return parseInt(document.getElementById('aiwmr-operation-id').value, 10) || 0;
    }

    function optionText(select, value) {
        const option = select ? Array.prototype.find.call(select.options, function (item) {
            return item.value === value;
        }) : null;
        return option ? option.textContent : value;
    }

    const picker = window.AIWMRPicker;
    const objectPicker = picker ? picker.attach({
        input: document.getElementById('aiwmr-object-search'),
        hidden: document.getElementById('aiwmr-object-id'),
        emptyText: i18n.noMatches,
        source: function (search) {
            return request(picker.url(config.restUrl, '/lookup/objects', { type: typeSelect.value, search: search }), null, 'GET').then(function (rows) {
                return rows.map(function (row) {
                    return { id: row.id, label: row.title + ' (' + row.id + ')' };
                });
            });
        }
    }) : null;

    // Operations are few (newest 50 that can still be rolled back), so they are filtered here.
    let operations = null;
    function operationLabel(row) {
        return '#' + row.id + ' — ' + optionText(typeSelect, row.object_type) + ': ' + row.title + ' (' + row.object_id + ') — ' + optionText(modeSelect, row.mode) + ' — ' + row.date + (row.by ? ' — ' + row.by : '');
    }
    const operationPicker = picker ? picker.attach({
        input: document.getElementById('aiwmr-operation-search'),
        hidden: document.getElementById('aiwmr-operation-id'),
        emptyText: i18n.noOperations,
        source: function (search) {
            const load = operations ? Promise.resolve(operations) : request('/lookup/operations', null, 'GET').then(function (rows) {
                operations = rows.map(function (row) {
                    return { id: row.id, label: operationLabel(row) };
                });
                return operations;
            });
            return load.then(function (rows) {
                const needle = search.toLowerCase();
                return rows.filter(function (row) {
                    return row.label.toLowerCase().indexOf(needle) !== -1;
                });
            });
        }
    }) : null;

    function refreshOperations(data, title) {
        operations = null;
        if (operationPicker) {
            operationPicker.reset();
        }
        if (data) {
            show(data, title);
            refreshBatch();
        }
    }

    function syncModeVisibility() {
        const modeRow = document.querySelector('.aiwmr-form-row--mode');
        if (modeLabel && typeSelect) {
            modeLabel.hidden = typeSelect.value !== 'image';
        }
        if (modeRow && typeSelect) {
            modeRow.hidden = typeSelect.value !== 'image';
        }
    }

    if (!typeSelect) {
        return;
    }

    typeSelect.addEventListener('change', function () {
        syncModeVisibility();
        if (objectPicker) {
            objectPicker.reset();
        }
    });
    syncModeVisibility();

    const scanButton = document.getElementById('aiwmr-scan');
    scanButton.addEventListener('click', function () {
        if (!objectId()) {
            show({ error: i18n.chooseObject || 'Choose a post, page, or image first.' });
            return;
        }
        send('scan:' + typeSelect.value + ':' + objectId(), scanButton, '/scan', { type: typeSelect.value, object_id: objectId() }, objectTitle());
    });

    const cleanButton = document.getElementById('aiwmr-clean');
    cleanButton.addEventListener('click', function () {
        if (!objectId()) {
            show({ error: i18n.chooseObject || 'Choose a post, page, or image first.' });
            return;
        }
        const body = { type: typeSelect.value, object_id: objectId() };
        if (typeSelect.value === 'image') {
            body.mode = modeSelect ? modeSelect.value : 'ai-only';
        }
        send('clean:' + typeSelect.value + ':' + body.object_id, cleanButton, '/clean', body, objectTitle(), refreshOperations);
    });

    const rollbackButton = document.getElementById('aiwmr-rollback');
    rollbackButton.addEventListener('click', function () {
        if (!operationId()) {
            show({ error: i18n.chooseOperation || 'Choose an operation to roll back first.' });
            return;
        }
        send('rollback:' + operationId(), rollbackButton, '/rollback', { operation_id: operationId() }, '', refreshOperations);
    });

    function pickItem(item) {
        if (Array.prototype.some.call(typeSelect.options, function (option) { return option.value === item.type; })) {
            typeSelect.value = item.type;
            syncModeVisibility();
        }
        if (objectPicker) {
            objectPicker.set(item.id, item.title + ' (' + item.id + ')');
        }
        scanButton.click();
    }

    const refreshBatch = window.AIWMRInitBatch({
        config, i18n, adminSurface, typeSelect, picker, request, begin, end,
        optionText, pickItem, keptNote, refreshOperations, clearResult
    });
}());
