// Share two transfer slots across the page, including correction forms.
const documentQueue = [];
let activeDocuments = 0;
function withUploadSlot(work) {
    return new Promise((resolve, reject) => {
        const start = () => {
            activeDocuments++;
            Promise.resolve().then(work).then(resolve, reject).finally(() => {
                activeDocuments--;
                documentQueue.shift()?.();
            });
        };
        if (activeDocuments < 2) start();
        else documentQueue.push(start);
    });
}

// Each slot publishes one revision. A multi-file slot changes only after every file verifies.
function initDocumentUploads(form, hindi = () => false) {
    const jobs = new Map();
    const correction = form.dataset.replacement;
    let chunkSize = Number(form.dataset.chunk);
    const overall = form.querySelector('[data-upload-progress]');
    const bar = form.querySelector('[data-upload-progress] progress, [data-replacement-progress]');
    let waiting = false;
    const message = (en, hi) => hindi() ? hi : en;
    const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

    async function send(body) {
        for (let attempt = 0; ; attempt++) {
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 45000);
            try {
                const response = await fetch(form.dataset.upload, {
                    method: 'POST', body, signal: controller.signal,
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': form.elements._token.value }
                });
                if (response.ok) return await response.json();
                if (response.status === 413) return { smaller: true };
                if (response.status < 500 && response.status !== 408) {
                    const error = new Error();
                    error.status = response.status;
                    throw error;
                }
            } catch (error) {
                if (error.status) throw error;
            } finally {
                clearTimeout(timeout);
            }
            if (attempt >= 2) throw new Error();
            await sleep(500 * 2 ** attempt);
        }
    }

    function payload(job) {
        const body = new FormData();
        body.append('draft_id', form.elements.draft_id.value);
        body.append('field', job.field);
        body.append('action', job.files.length ? 'upload' : 'remove');
        if (correction) body.append('correction', '1');
        return body;
    }

    async function digest(bytes) {
        const hash = await crypto.subtle.digest('SHA-256', bytes);
        return Array.from(new Uint8Array(hash), byte => byte.toString(16).padStart(2, '0')).join('');
    }

    function updateProgress() {
        if (!bar) return;
        let bytes = 0, confirmed = 0, count = 0, saved = 0;
        let failed = false, pending = false;
        for (const retained of form.querySelectorAll('input[type=hidden][data-retained]:enabled')) {
            saved += Number(retained.dataset.fileCount || 1);
        }
        count = saved;
        for (const [input, job] of jobs) {
            if (input.disabled) continue;
            count += job.files.length;
            saved += job.revision ? job.files.length
                : job.files.filter((file, index) => file.size > 0 && job.offsets[index] === file.size).length;
            failed ||= job.failed;
            pending ||= job.pending;
            bytes += job.total;
            confirmed += job.revision ? job.total : job.offsets.reduce((sum, n) => sum + n, 0);
        }
        (overall || bar).hidden = !count && !failed;
        if (!count && !failed) {
            bar.value = 0;
            return;
        }
        const percent = pending || failed ? Math.min(99, Math.floor(100 * confirmed / (bytes || 1))) : 100;
        bar.value = percent;
        if (!overall) return;
        overall.dataset.state = failed ? 'error' : pending ? 'pending' : 'complete';
        const label = failed ? message('Upload failed. Check the marked files.', 'अपलोड विफल। चिह्नित फ़ाइलें जाँचें।')
            : pending ? message('Uploading documents', 'दस्तावेज़ अपलोड हो रहे हैं')
            : message('Documents uploaded', 'दस्तावेज़ अपलोड हो गए');
        const status = overall.querySelector('span');
        const summary = label + ' · ' + saved + '/' + count;
        if (status.textContent !== summary) status.textContent = summary;
        overall.querySelector('strong').textContent = percent + '%';
        bar.setAttribute('aria-label', message('Overall document upload', 'कुल दस्तावेज़ अपलोड'));
    }

    async function transferFile(job, index, current) {
        const file = job.files[index];
        let offset = 0;
        while (offset < file.size && current()) {
            const body = payload(job);
            const metadata = { transfer: job.transfer, index, count: job.files.length,
                filename: file.name, size: file.size, sha256: job.hashes[index], offset };
            for (const [key, value] of Object.entries(metadata)) body.append(key, value);
            const partSize = chunkSize;
            body.append('chunk', file.slice(offset, offset + partSize), 'part.bin');
            const result = await send(body);
            if (!current()) return;
            if (result.smaller && partSize > 8192) {
                chunkSize = Math.min(chunkSize, Math.floor(partSize / 2));
                continue;
            }
            if (result.revision) {
                job.revision = result.revision;
                return;
            }
            if (!(result.offset > offset && result.offset <= file.size)) throw new Error();
            offset = result.offset;
            job.offsets[index] = offset;
            const completed = job.offsets.reduce((sum, n) => sum + n, 0);
            job.status.textContent = message('Uploading', 'अपलोड हो रहा है') + ' ' + Math.min(99, Math.floor(100 * completed / job.total)) + '%';
            updateProgress();
        }
    }

    async function upload(input, job) {
        const current = () => jobs.get(input) === job && !job.error && !job.revision;
        if (!current()) return;
        if (!job.files.length) {
            return withUploadSlot(async () => {
                if (current() && !(await send(payload(job))).removed) throw new Error();
            });
        }
        if (!(chunkSize >= 1024) || !window.crypto?.subtle) throw new Error();
        // The same ordered selection resumes at its saved offsets after a retry.
        if (!job.transfer) {
            job.hashes = await withUploadSlot(async () => {
                const hashes = [];
                for (const file of job.files) {
                    if (!current()) break;
                    hashes.push(await digest(await file.arrayBuffer()));
                }
                return hashes;
            });
            if (!current()) return;
            const selection = job.files.map((file, i) => [file.name, file.size, job.hashes[i]]);
            job.transfer = await digest(new TextEncoder().encode(JSON.stringify(selection)));
        }
        // Drain both workers before a retry or replacement can write to this field.
        await Promise.all(job.files.map((_, index) => withUploadSlot(async () => {
            try {
                await transferFile(job, index, current);
            } catch (error) {
                job.error ??= error;
            }
        })));
        if (!job.revision) throw job.error || new Error();
    }

    function schedule(input, job) {
        job.failed = false;
        job.error = null;
        job.pending = true;
        job.retry.hidden = true;
        job.status.textContent = message('Uploading…', 'अपलोड हो रहा है…');
        updateProgress();
        job.done = job.done.then(() => upload(input, job)).then(() => {
            if (jobs.get(input) !== job) return;
            job.status.textContent = job.files.length ? message('✓ Uploaded', '✓ अपलोड हुआ') : '';
        }).catch(error => {
            if (jobs.get(input) !== job) return;
            job.failed = true;
            job.status.textContent = error.status === 422
                ? message('Invalid file. Choose another file.', 'फ़ाइल मान्य नहीं है। दूसरी फ़ाइल चुनें।')
                : message('Upload failed. Retry or select the file again.', 'अपलोड विफल। फिर प्रयास करें या फ़ाइल दोबारा चुनें।');
            job.retry.hidden = error.status === 422;
        }).finally(() => {
            job.pending = false;
            updateProgress();
        });
    }

    document.getElementById('intake-language')?.addEventListener('change', updateProgress);
    // Conditional fields and resumed drafts can change without a file selection.
    const observer = new MutationObserver(updateProgress);
    observer.observe(form, { subtree: true, attributes: true, attributeFilter: ['disabled'] });
    queueMicrotask(updateProgress);

    form.addEventListener('change', event => {
        const input = event.target;
        if (input.type !== 'file') return;
        const field = correction || input.name.match(/^documents\[([^\]]+)\]/)?.[1];
        if (!field) return;
        const group = input.closest('.form-group') || form;
        const files = [...input.files];
        const job = { field, files, done: jobs.get(input)?.done || Promise.resolve(),
            total: files.reduce((sum, file) => sum + file.size, 0), offsets: files.map(() => 0),
            status: group.querySelector('.upload-status'),
            retry: group.querySelector('.retry-upload') };
        jobs.set(input, job);
        job.retry.onclick = () => schedule(input, job);
        queueMicrotask(() => {
            if (jobs.get(input) !== job) return;
            if (correction) input.setCustomValidity('');
            const limit = Number(input.dataset.maxFile || 5242880);
            if (job.files.some(file => !file.size || file.size > limit)) {
                input.setCustomValidity(message('Select a nonempty file up to '+limit/1048576+' MB.', limit/1048576+' MB तक की खाली न हो ऐसी फ़ाइल चुनें।'));
            }
            if (job.files.length && !input.validity.valid) {
                job.failed = true;
                job.status.textContent = input.validationMessage;
                job.retry.hidden = true;
                updateProgress();
                return;
            }
            schedule(input, job);
        });
    });

    // Re-run native validation and the original submit action once pending transfers finish.
    form.addEventListener('submit', event => {
        if ([...jobs.values()].some(job => job.pending)) {
            event.preventDefault();
            if (waiting) return;
            waiting = true;
            const button = event.submitter;
            Promise.all([...jobs.values()].map(job => job.done)).then(() => {
                waiting = false;
                form.requestSubmit(button || undefined);
            });
            return;
        }
        for (const [input, job] of jobs) {
            if (input.disabled) continue;
            if (job.failed || (input.files.length && !job.revision)) {
                event.preventDefault();
                job.status.scrollIntoView({block:'center'});
                return;
            }
        }
    });

    form.addEventListener('formdata', event => {
        for (const input of form.querySelectorAll('input[type=file]')) {
            event.formData.delete(input.name);
            const job = jobs.get(input);
            if (job?.revision && !input.disabled && input.files.length) {
                event.formData.set(correction ? 'replacement_revision' : 'retained[' + job.field + ']', job.revision);
            }
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('form[data-replacement]').forEach(form => initDocumentUploads(form));
});
