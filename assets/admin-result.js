window.AIWMRCreateResult = function (i18n, output, modeSelect) {
    'use strict';

    function keptNote(image, data, everything) {
        return image && parseInt(data.finding_count, 10) ? (everything ? i18n.keptImageAll : i18n.keptImage) : '';
    }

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

    return { show, clearResult, keptNote };
};
