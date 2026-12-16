window.AIWMRInitBatch = function (context) {
    'use strict';

    const {
        config, i18n, adminSurface, typeSelect, picker, request, begin, end,
        optionText, pickItem, keptNote, refreshOperations, clearResult
    } = context;
    let runId = 0;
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

    return function refreshBatch() {
        if (runId && !batchRunning) {
            loadReport(runId).catch(function () {});
        }
    };
};
