(() => {
    const panel = document.getElementById('preview-fields');
    const schema = JSON.parse(document.getElementById('preview-schema').textContent);
    const scope = schema.sections.scope?.fields ?? [];
    const amount = document.getElementById('preview-fee');
    const reason = document.getElementById('preview-reason');
    const locationBeforePreview = window.scrollY;
    const language = previewServiceForm(panel, schema);
    window.scrollTo(0, locationBeforePreview);

    const unit = amount.previousElementSibling;
    const unitText = unit.textContent;
    let feeText = amount.textContent.trim();
    let reasonText = reason.textContent;
    function renderEstimate() {
        const hi = language.value === 'hi';
        amount.parentElement.lang = language.value;
        unit.textContent = hi ? hindiLabel(unitText) : unitText;
        amount.textContent = hi ? hindiLabel(feeText).replace(/^From (₹.+)$/, '$1 से शुरू').replace(/^Provisional /, 'अनुमानित ') : feeText;
        reason.textContent = hi ? reasonText.split(' · ').map(hindiLabel).join(' · ') : reasonText;
    }
    function showEstimate(fee, description = '') {
        feeText = fee;
        reasonText = description;
        renderEstimate();
    }
    language.addEventListener('change', renderEstimate);

    document.getElementById('preview-switch').addEventListener('change', event => {
        window.location.assign(event.target.value);
    });

    let timer;
    let pending;
    const update = event => {
        const changed = event.target.closest('[data-preview]')?.dataset.preview;
        if (!scope.some(field => field.name === changed)) return;
        clearTimeout(timer);
        pending?.abort();
        const answers = {};
        for (const field of scope) {
            const control = panel.querySelector('[data-preview="' + field.name + '"] input, [data-preview="' + field.name + '"] select');
            if (control.disabled) continue;
            answers[field.name] = control.value;
        }
        showEstimate('Updating…');
        const request = new AbortController();
        pending = request;
        timer = setTimeout(async () => {
            try {
                const response = await fetch(panel.dataset.estimate, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({answers}),
                    signal: request.signal,
                });
                const result = await response.json();
                if (request.signal.aborted) return;
                if (!response.ok) {
                    showEstimate('Estimate unavailable', response.status === 422 ? result.message : 'Refresh the preview and retry.');
                    return;
                }
                const prefix = {from: 'From ', provisional: 'Provisional ', estimate: ''};
                showEstimate(result.fee === null ? 'Review required' :
                    prefix[result.status] + '₹' + result.fee.toLocaleString('en-IN'), result.reason);
            } catch {
                if (request.signal.aborted) return;
                showEstimate('Estimate unavailable', 'Check your connection and edit the answer to retry.');
            }
        }, 180);
    };
    panel.addEventListener('input', update);
    panel.addEventListener('change', update);
})();
