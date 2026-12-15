(function () {
    'use strict';

    const config = window.AIWMRAdmin || {};
    const i18n = config.i18n || {};
    const output = document.getElementById('aiwmr-output');
    const adminSurface = output ? output.closest('.aiwmr-admin') : null;
    const typeSelect = document.getElementById('aiwmr-type');
    const modeSelect = document.getElementById('aiwmr-mode');
    const modeLabel = modeSelect ? (modeSelect.closest('label') || document.querySelector('[data-aiwmr-field="mode"]')) : null;
    let runId = 0;
    const inFlight = {};

    const result = document.getElementById('aiwmr-result');

    // The sentence a person reads; the raw response stays under Technical details.
    function explain(value) {
        const image = value.kind === 'image-set';
        if (value.error || value.message) {
            return [value.error || value.message];
        }
        if (value.status === 'rolled_back') {
            return [i18n.restored];
        }
        if (value.in_flight) {
            return [i18n.busy];
        }
        if ('changed' in value) {
            return [value.changed ? i18n.cardCleaned : i18n.nothing, keptNote(image, value, modeSelect && modeSelect.value === 'strip-all')];
        }
        if (image) {
            return [value.suspicious ? i18n.foundImage : i18n.nothing, value.status === 'supported' ? '' : i18n.unread];
        }
        // Ambiguous characters belong to emoji and some languages; they stay, so they are only in Technical details.
        const removable = (value.findings || []).some(function (finding) {
            return finding.confidence !== 'ambiguous';
        });
        return [removable ? i18n.foundText : i18n.nothing];
    }

    function show(value, title) {
        if (!output) {
            return;
        }
        const known = value && typeof value === 'object' ? value : {};
        document.getElementById('aiwmr-result-title').textContent = title || '';
        document.getElementById('aiwmr-result-title').hidden = !title;
        document.getElementById('aiwmr-result-message').textContent = explain(known).filter(Boolean).join(' ');
        output.textContent = JSON.stringify(value, null, 2);
        // A message made by this page has no response behind it.
        document.getElementById('aiwmr-result-details').hidden = Boolean(known.error);
        result.classList.add('is-filled');
        result.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function clearResult() {
        result.classList.remove('is-filled');
        document.getElementById('aiwmr-result-title').textContent = '';
        document.getElementById('aiwmr-result-message').textContent = '';
        document.getElementById('aiwmr-result-details').hidden = true;
    }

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
            // Keep the batch list in step with a clean or rollback made in the cards above it.
            if (runId && !batchRunning) {
                loadReport(runId).catch(function () {});
            }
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

    const batchKind = document.getElementById('aiwmr-batch-kind');
    const batchRunButton = document.getElementById('aiwmr-batch-run');
    const batchStopButton = document.getElementById('aiwmr-batch-stop');
    const batchProgress = document.getElementById('aiwmr-batch-progress');
    const batchStatus = document.getElementById('aiwmr-batch-status');
    const batchResults = document.getElementById('aiwmr-batch-results');
    let batchTotal = 0;
    let batchRunning = false;
    let batchStopRequested = false;

    // Fill %1$d-style placeholders from the localized templates.
    function format(template, values) {
        return String(template || '').replace(/%(\d)\$[sd]/g, function (match, index) {
            return String(values[index - 1]);
        });
    }

    function setBatchRunning(active) {
        batchRunning = active;
        batchRunButton.disabled = active;
        batchKind.disabled = active;
        batchStopButton.disabled = !active;
        if (adminSurface) {
            adminSurface.setAttribute('aria-busy', active ? 'true' : 'false');
        }
    }

    function renderProgress(run) {
        const processed = parseInt(run.processed, 10) || 0;
        const total = Math.max(batchTotal, processed);
        let template = i18n.batchPaused;
        if (batchRunning) {
            template = i18n.batchRunning;
        } else if (run.status === 'complete') {
            template = i18n.batchDone;
        }
        batchProgress.max = total || 1;
        batchProgress.value = run.status === 'complete' ? batchProgress.max : processed;
        batchProgress.hidden = false;
        batchStatus.textContent = format(template, [processed, total, optionText(batchKind, String(run.kind || ''))]);
    }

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

    function keptNote(image, data, everything) {
        return image && parseInt(data.finding_count, 10) ? (everything ? i18n.keptImageAll : i18n.keptImage) : '';
    }

    // One button per row: it cleans the item, then becomes Undo for that clean.
    function rowAction(item, setNote) {
        const button = document.createElement('button');
        let operation = parseInt(item.operation_id, 10) || 0;
        button.type = 'button';
        button.className = 'button';

        function sync() {
            const label = operation ? i18n.rowUndo : i18n.rowClean;
            button.textContent = label;
            button.setAttribute('aria-label', label + ': ' + item.title);
        }

        button.addEventListener('click', function () {
            const key = 'row:' + item.type + ':' + item.id;
            if (!begin(key, [button])) {
                return;
            }
            const undo = operation > 0;
            const call = undo ? request('/rollback', { operation_id: operation }) : request('/clean', { type: item.type, object_id: item.id });
            call.then(function (data) {
                if (data.in_flight) {
                    setNote(i18n.busy);
                    return;
                }
                operation = !undo && data.changed ? parseInt(data.operation_id, 10) || 0 : 0;
                if (undo) {
                    setNote(i18n.restored);
                } else {
                    setNote((data.changed ? i18n.cleaned : i18n.nothing) + ' ' + keptNote(item.type === 'image', data));
                }
                refreshOperations();
                // An earlier result may describe this item as it was before.
                clearResult();
            }).catch(function (error) {
                setNote((error && error.message) || i18n.rowFailed);
            }).then(function () {
                const focused = document.activeElement === document.body;
                end(key, [button]);
                sync();
                // Disabling the button dropped keyboard focus; give it back.
                if (focused) {
                    button.focus({ preventScroll: true });
                }
            });
        });
        sync();
        return button;
    }

    function resultList(items) {
        const list = document.createElement('ul');
        list.className = 'aiwmr-batch-results__list';
        items.forEach(function (item) {
            const entry = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button-link';
            button.textContent = item.title + ' (' + item.id + ')';
            button.addEventListener('click', function () {
                pickItem(item);
            });
            const note = document.createElement('span');
            note.className = 'aiwmr-batch-results__note';
            note.setAttribute('role', 'status');
            function setNote(text) {
                note.textContent = ' — ' + optionText(typeSelect, item.type) + (text ? '. ' + text : '');
            }
            setNote(item.status === 'cleaned' ? i18n.cleaned : '');
            const text = document.createElement('span');
            text.appendChild(button);
            text.appendChild(note);
            entry.appendChild(text);
            entry.appendChild(rowAction(item, setNote));
            list.appendChild(entry);
        });
        return list;
    }

    function renderResults(items) {
        batchResults.textContent = '';
        batchResults.hidden = !items.length;
        if (!items.length) {
            return;
        }
        const heading = document.createElement('p');
        heading.className = 'aiwmr-batch-results__heading';
        heading.textContent = format(i18n.batchFound, [items.length]);
        batchResults.appendChild(heading);
        batchResults.appendChild(resultList(items));
        if (items.length >= 200) {
            const more = document.createElement('p');
            more.className = 'aiwmr-batch-results__note';
            more.textContent = i18n.batchMore || '';
            batchResults.appendChild(more);
        }
    }

    function loadReport(id) {
        return request(picker.url(config.restUrl, '/batch/report', { run_id: id }), null, 'GET').then(function (report) {
            batchTotal = parseInt(report.total, 10) || 0;
            renderProgress(report);
            const items = Array.isArray(report.items) ? report.items : [];
            renderResults(items);
            if (report.status === 'complete') {
                const unread = parseInt(report.errors, 10) || 0;
                batchStatus.textContent += (items.length ? '' : ' ' + i18n.nothing) + (unread ? ' ' + format(i18n.batchUnread, [unread]) : '');
            }
            return report;
        });
    }

    // Newest run of the chosen kind, from this operator's recent runs.
    function latestRun(kind) {
        return request('/batch/recent', null, 'GET').then(function (runs) {
            return (Array.isArray(runs) ? runs : []).find(function (run) {
                return run.kind === kind;
            }) || null;
        });
    }

    function showLatest() {
        batchProgress.hidden = true;
        renderResults([]);
        batchStatus.textContent = '';
        latestRun(batchKind.value).then(function (run) {
            if (!run) {
                batchStatus.textContent = i18n.batchNone || '';
                return null;
            }
            runId = parseInt(run.id, 10) || 0;
            return loadReport(runId);
        }).catch(function (error) {
            batchStatus.textContent = (error && error.message) || i18n.batchFailed || '';
        });
    }

    function finishBatch(failed) {
        setBatchRunning(false);
        loadReport(runId).catch(function () {}).then(function () {
            if (failed) {
                batchStatus.textContent = (failed.message ? failed.message + ' ' : '') + (i18n.batchFailed || '');
            }
        });
    }

    function stepBatch() {
        if (batchStopRequested) {
            finishBatch();
            return;
        }
        request('/batch/step', { run_id: runId, limit: 10 }).then(function (run) {
            renderProgress(run);
            if (run.status === 'complete' || run.status === 'failed') {
                finishBatch();
                return;
            }
            stepBatch();
        }).catch(finishBatch);
    }

    batchRunButton.addEventListener('click', function () {
        if (batchRunning) {
            return;
        }
        const kind = batchKind.value;
        batchStopRequested = false;
        setBatchRunning(true);
        renderResults([]);
        latestRun(kind).then(function (run) {
            // An unfinished run of this kind continues; otherwise a new one starts.
            if (run && run.status !== 'complete' && run.status !== 'failed') {
                return run.id;
            }
            return request('/batch/start', { kind: kind }).then(function (started) {
                return started.run_id;
            });
        }).then(function (id) {
            runId = parseInt(id, 10) || 0;
            return loadReport(runId);
        }).then(stepBatch).catch(finishBatch);
    });

    batchStopButton.addEventListener('click', function () {
        batchStopRequested = true;
        batchStopButton.disabled = true;
        batchStatus.textContent = i18n.batchStopping || '';
    });

    batchKind.addEventListener('change', showLatest);
    showLatest();
}());
