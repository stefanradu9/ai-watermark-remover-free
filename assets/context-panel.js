(function (window, document) {
    'use strict';

    const config = window.AIWMRContext || {};
    const i18n = config.i18n || {};

    function request(path, body) {
        return window.fetch(config.restUrl + path, {
            method: 'POST',
            headers: { 'X-WP-Nonce': config.nonce, 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok) {
                    throw data;
                }
                return data;
            });
        });
    }

    // Scan and Clean read the saved post, so edits that are not saved yet would be missed or lost.
    function unsaved() {
        const wp = window.wp || {};
        const editor = wp.data && wp.data.select('core/editor');
        if (editor && editor.getCurrentPostId && editor.getCurrentPostId()) {
            return editor.isEditedPostDirty();
        }
        const autosave = wp.autosave && wp.autosave.server;
        return Boolean(autosave && autosave.postChanged());
    }

    function scanMessage(data) {
        if (data.kind === 'image-set') {
            return (data.suspicious ? i18n.foundImage : i18n.nothing) + (data.status === 'supported' ? '' : ' ' + i18n.unread);
        }
        return (data.findings || []).some(function (finding) {
            return finding.confidence !== 'ambiguous';
        }) ? i18n.foundText : i18n.nothing;
    }

    // Delegated, because the Media window builds its panels after the page has loaded.
    document.addEventListener('click', function (event) {
        const button = event.target.closest ? event.target.closest('.aiwmr-context [data-aiwmr-action]') : null;
        if (!button) {
            return;
        }
        event.preventDefault();
        const panel = button.closest('.aiwmr-context');
        const message = panel.querySelector('[data-aiwmr-role="message"]');
        const cleanButton = panel.querySelector('[data-aiwmr-action="clean"]');
        const buttons = panel.querySelectorAll('[data-aiwmr-action]');
        const type = panel.getAttribute('data-aiwmr-type');
        const image = type === 'image';
        const body = { type: type, object_id: parseInt(panel.getAttribute('data-aiwmr-object-id'), 10) };
        const operation = parseInt(panel.getAttribute('data-aiwmr-operation-id'), 10) || 0;

        if (!image && unsaved()) {
            message.textContent = i18n.saveFirst;
            return;
        }

        function setBusy(busy) {
            buttons.forEach(function (item) {
                item.disabled = busy;
            });
            panel.setAttribute('aria-busy', busy ? 'true' : 'false');
        }

        // The editor still holds the old text; saving it would undo what just happened.
        function changed(text, nextOperation) {
            message.textContent = text;
            panel.setAttribute('data-aiwmr-operation-id', String(nextOperation));
            cleanButton.textContent = nextOperation ? i18n.undo : i18n.clean;
            if (!image) {
                window.location.reload();
            }
            return !image;
        }

        let call;
        if (button !== cleanButton) {
            call = request('/scan', body).then(function (data) {
                message.textContent = scanMessage(data);
            });
        } else if (operation) {
            call = request('/rollback', { operation_id: operation }).then(function () {
                return changed(i18n.restored, 0);
            });
        } else {
            call = request('/clean', body).then(function (data) {
                if (data.in_flight) {
                    message.textContent = i18n.busy;
                    return false;
                }
                if (!data.changed) {
                    message.textContent = i18n.nothing;
                    return false;
                }
                return changed(i18n.cleaned, parseInt(data.operation_id, 10) || 0);
            });
        }

        message.textContent = '';
        setBusy(true);
        call.catch(function (error) {
            message.textContent = (error && error.message) || i18n.failed;
        }).then(function (reloading) {
            // Stay locked until the reload, so nothing can be clicked in between.
            if (!reloading) {
                setBusy(false);
                button.focus({ preventScroll: true });
            }
        });
    });
}(window, document));
