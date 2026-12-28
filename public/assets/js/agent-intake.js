function initAgentIntake(form) {
    const page = form.closest('.intake');
    const language = document.getElementById('intake-language');
    const hindi = () => language.value === 'hi';
    const fields = form.elements;
    const consent = form.querySelector('[data-gst-consent]');
    if (consent) {
        const phone = fields.namedItem(consent.dataset.gstConsent);
        const showRecipient = () => {
            const digits = (phone?.value || '').replace(/\D/g, '');
            consent.querySelector('[data-gst-number]').textContent = digits.length >= 10
                ? (hindi() ? ' •••• ' + digits.slice(-4) + ' पर' : ' to •••• ' + digits.slice(-4)) : '';
        };
        phone?.addEventListener('input', () => {
            consent.querySelectorAll('input').forEach(choice => choice.checked = false);
            showRecipient();
        });
        language.addEventListener('change', showRecipient);
        showRecipient();
    }
    initDocumentUploads(form, hindi);
    const submit = form.querySelector('.intake-submit button');
    const background = new Set();
    let historyTimer, submitting = false;
    // Let session-backed lookups finish before the checkout redirect uses its one-request order data.
    function track(task) {
        background.add(task);
        return task.finally(() => background.delete(task));
    }
    initDraftSaving(form, hindi, track);
    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        if (submitting || submit.disabled) {
            event.preventDefault();
            return;
        }
        clearTimeout(historyTimer);
        submitting = true;
        submit.disabled = true;
        if (!background.size) return;
        event.preventDefault();
        Promise.allSettled([...background]).then(() => {
            submitting = false;
            submit.disabled = false;
            form.requestSubmit(submit);
        });
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) {
            submitting = false;
            submit.disabled = false;
        }
    });
    for(const retained of form.querySelectorAll('[data-retained][type=hidden]')) {
        const input=fields.namedItem('documents['+retained.dataset.retained+']') || fields.namedItem('documents['+retained.dataset.retained+'][]');
        if(!input) continue;
        const group=input.closest('.form-group');
        input.dataset.retained='1';
        retained.disabled=false;
        group.querySelector('.upload-box span').textContent=retained.dataset.files;
        group.querySelector('.clear-upload').hidden=false;
        input.dataset.originalRequired=String(input.required);
        input.required=false;
        input.addEventListener('change',()=>{
            if (!input.dataset.retained) return;
            retained.remove();
            delete input.dataset.retained;
            input.required=!input.disabled && input.dataset.originalRequired==='true';
        });
    }
    const syncRetained=()=>{
        for(const retained of form.querySelectorAll('[data-retained][type=hidden]')){
            const key='documents['+retained.dataset.retained+']';
            const input=fields.namedItem(key)||fields.namedItem(key+'[]');
            retained.disabled=!input || input.disabled || input.closest('.form-group').hidden;
            if(input) input.required=false;
        }
    };
    form.addEventListener('change',()=>queueMicrotask(syncRetained));
    form.addEventListener('input',()=>queueMicrotask(syncRetained));
    queueMicrotask(syncRetained);
    page.querySelectorAll('[data-suggestions]').forEach(list => {
        const input = fields.namedItem(list.dataset.suggestions);
        if (input instanceof HTMLInputElement) input.setAttribute('list', list.id);
    });
    const bankRows = Array.from(form.querySelectorAll('.bank-row'));
    const addBank = form.querySelector('.add-bank');

    function updateBanks() {
        for (const row of bankRows) {
            row.querySelectorAll('input, select').forEach(input => {
                input.disabled = row.hidden;
                input.required = !row.hidden;
            });
        }
        if (addBank) addBank.hidden = !bankRows.some(row => row.hidden);
    }

    addBank?.addEventListener('click', () => {
        const row = bankRows.find(item => item.hidden);
        if (!row) return;
        row.hidden = false;
        updateBanks();
        row.querySelector('input').focus();
    });
    for (const row of bankRows) {
        row.querySelector('[data-remove-bank]')?.addEventListener('click', () => {
            if (row.querySelector(':checked[type=radio]')) bankRows[0].querySelector('[name=primary_bank]').checked = true;
            row.querySelectorAll('input:not([type=radio]),select').forEach(field => field.value = '');
            row.querySelector('.lookup-status')?.replaceChildren();
            row.hidden = true;
            updateBanks();
            form.dispatchEvent(new Event('change'));
        });
    }

    const search=page.querySelector('#client-filter');
    search?.addEventListener('input',()=>{
        for(const row of search.nextElementSibling.children) row.hidden=!row.textContent.toLowerCase().includes(search.value.trim().toLowerCase());
    });
    const proofPanel=form.querySelector('#identity-proofs');
    function clearProofs(){
        for(const box of proofPanel.querySelectorAll('input[data-key]')){
            const input=fields.namedItem('documents['+box.dataset.key+']');
            if(input) input.required=input.dataset.wasRequired==='true';
        }
        proofPanel.replaceChildren();
        proofPanel.hidden=true;
    }
    const reuse = form.querySelector('[data-client-url]');
    if (reuse && fields.pan_number && fields.mobile) {
        const itr = page.dataset.service === 'itr-filing';
        const needsGst = ['gst-return-filing', 'gst-annual-package'].includes(page.dataset.service);
        const panel = reuse.parentElement;
        const status = reuse.nextElementSibling;
        const identity = () => ({
            pan_number: fields.pan_number.value.trim().toUpperCase(),
            mobile: fields.mobile.value.trim(),
            ...(needsGst && {gst_number: fields.gst_number?.value.trim().toUpperCase()})
        });
        let request, lastIdentity;
        const lookup = async (values, matchOnly, signal) => {
            const response = await fetch(matchOnly ? form.dataset.match : reuse.dataset.clientUrl, {
                method: 'POST', signal, cache: 'no-store',
                headers: {'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN':fields._token.value},
                body: JSON.stringify(values)
            });
            if (!response.ok) throw new Error();
            return response.json();
        };
        const refresh = () => {
            const values = identity();
            const key = JSON.stringify(values);
            if (key === lastIdentity) return;
            lastIdentity = key;
            clearTimeout(historyTimer);
            request?.abort();
            clearProofs();
            panel.hidden = true;
            reuse.hidden = false;
            reuse.disabled = false;
            status.textContent = '';
            if (!/^[A-Z]{5}[0-9]{4}[A-Z]$/.test(values.pan_number) || !/^\d{10}$/.test(values.mobile)
                || (needsGst && !/^[0-9A-Z]{15}$/.test(values.gst_number || ''))) return;
            historyTimer = setTimeout(async () => {
                const controller = request = new AbortController();
                try {
                    const {matched} = await track(lookup(values, true, controller.signal));
                    if (!controller.signal.aborted && key === JSON.stringify(identity())) panel.hidden = !matched;
                } catch {
                    // Manual entry stays available if the optional history check fails.
                }
            }, 350);
        };
        for (const input of [fields.pan_number, fields.mobile, needsGst && fields.gst_number]) {
            if (!input) continue;
            input.addEventListener('input', refresh);
            input.addEventListener('change', refresh);
        }
        refresh();
        reuse.addEventListener('click', async () => {
            const values = identity();
            if (panel.hidden || lastIdentity !== JSON.stringify(values)) return;
            const controller = request = new AbortController();
            reuse.disabled = true;
            status.textContent = '';
            try {
                const {client, verified} = await track(lookup(values, false, controller.signal));
                if (controller.signal.aborted || lastIdentity !== JSON.stringify(identity())) return;
                if (!Object.keys(client).length) {
                    panel.hidden = true;
                    return;
                }

                const changes = [];
                for (const [key, raw] of Object.entries(client)) {
                    const input = fields.namedItem(key);
                    if (!input || key === 'primary_bank' || input.closest?.('.bank-row') || input.disabled) continue;
                    let value = String(raw);
                    if (itr && key === 'date_of_birth') value = value.replace(/^(\d{4})-(\d{2})-(\d{2})$/, '$3-$2-$1');
                    if (input.options && ![...input.options].some(option => option.value === value)) continue;
                    if (input.value !== value) changes.push([input, value]);
                }
                // Restore accounts as a group so an old IFSC cannot be paired with a new account number.
                const restoreBanks = itr && Boolean(client.bank_account_number);
                let primaryChanged = false;
                if (restoreBanks) {
                    for (const row of bankRows) {
                        for (const input of row.querySelectorAll('input, select')) {
                            if (input.name === 'primary_bank') {
                                if (input.checked && input.value !== String(client.primary_bank || 1)
                                    && row.querySelector('[name^=bank_account_number]').value) primaryChanged = true;
                                continue;
                            }
                            const value = String(client[input.name] ?? '');
                            if (input.value !== value) changes.push([input, value]);
                        }
                    }
                }
                if (primaryChanged || changes.some(([input]) => input.value.trim())) {
                    const question = hindi() ? 'पहले से भरी जानकारी को पिछले आवेदन की जानकारी से बदलें?'
                        : 'Replace existing details with the matching client’s saved details?';
                    if (!confirm(question)) return;
                }
                for (const [input, value] of changes) {
                    input.value = value;
                    delete input.dataset.lookup;
                }
                if (restoreBanks) {
                    for (const row of bankRows) {
                        const primary = row.querySelector('[name=primary_bank]');
                        primary.checked = primary.value === String(client.primary_bank || 1);
                        row.hidden = row !== bankRows[0] && !row.querySelector('[name^=bank_account_number]').value;
                    }
                    updateBanks();
                }
                for (const [input] of changes) {
                    input.dispatchEvent(new Event('input', {bubbles:true}));
                }
                clearProofs();
                if(verified){
                    for(const [key,id] of Object.entries(verified)){
                        const input=fields.namedItem('documents['+key+']');
                        if(!input || input.dataset.retained || input.files.length) continue;
                        const label=document.createElement('label');
                        label.className='intake-choice';
                        const box=document.createElement('input');
                        box.type='checkbox';
                        box.name='reuse['+key+']';
                        box.value=id;
                        box.dataset.key=key;
                        input.dataset.wasRequired=String(input.required);
                        box.onchange=()=>{
                            input.required=!box.checked && input.dataset.wasRequired==='true';
                            fields.reuse_consent.required=!!proofPanel.querySelector('[data-key]:checked');
                        };
                        input.addEventListener('change',()=>{if(box.isConnected){box.checked=false;box.onchange();}});
                        const proof = input.dataset.englishLabel || input.getAttribute('aria-label') || key.replaceAll('_',' ');
                        label.append(box, ' ', intakeText('Reuse verified ' + proof, hindi()));
                        proofPanel.append(label);
                    }
                    if(proofPanel.children.length){
                        const label=document.createElement('label');
                        label.className='intake-choice';
                        label.innerHTML='<input type="checkbox" name="reuse_consent" value="1"> ';
                        label.append(intakeText('I have permission to reuse these identity documents.', hindi()));
                        proofPanel.append(label);
                        proofPanel.hidden=false;
                    }
                }
                reuse.hidden = true;
                status.replaceChildren(intakeText('Check the autofilled details before submitting.', hindi()));
                form.dispatchEvent(new Event('change'));
            } catch {
                if (!controller.signal.aborted) {
                    status.replaceChildren(intakeText('Try again or enter details manually.', hindi()));
                }
            } finally {
                if (!controller.signal.aborted) reuse.disabled = false;
            }
        });
    }

    const year = fields.itr_year_1;
    function displayPeriod() {
        if (!year) return;
        const firstYear = parseInt(year.value, 10);
        const period = document.getElementById('income-period');
        if (firstYear) {
            period.textContent = hindi()
                ? 'आय की अवधि 1 अप्रैल ' + firstYear + ' से 31 मार्च ' + (firstYear + 1)
                : 'Income period from 1 April ' + firstYear + ' to 31 March ' + (firstYear + 1);
        } else {
            period.textContent = hindi() ? 'आय की अवधि देखने के लिए वित्तीय वर्ष चुनें।' : 'Select a financial year to see its income period.';
        }
    }
    function updateYear() {
        if (!year) return;
        const modes = [...form.querySelectorAll('[name=year_mode]')];
        modes[1].disabled = year.options[1].hasAttribute('data-paused');
        modes[0].disabled = ![...year.options].slice(2).some(option=>!option.hasAttribute('data-paused'));
        if(modes[1].disabled) fields.year_mode.value='back';
        if(modes[0].disabled) fields.year_mode.value='current';
        const current = fields.year_mode.value === 'current';
        year.closest('.form-group').hidden = current;
        year.options[1].disabled = !current;
        year.options[1].hidden = !current;
        if (current) year.selectedIndex = 1;
        else if (year.selectedIndex === 1) year.value = '';
        if(year.selectedOptions[0]?.disabled) year.value='';
        displayPeriod();
    }
    form.querySelectorAll('[name=year_mode]').forEach(input => input.addEventListener('change', updateYear));
    year?.addEventListener('change', displayPeriod);

    const schema = JSON.parse(form.dataset.schema);
    for (const group of form.querySelectorAll('[data-field]')) {
        const rule = schema[group.dataset.field];
        if (!rule) continue;
        if (rule.template_url) {
            const link = document.createElement('a');
            link.href = rule.template_url;
            link.textContent = 'Download template';
            link.target = '_blank';
            link.rel = 'noopener';
            group.append(link);
        }
        if (rule.help || rule.help_hi) {
            const help = document.createElement('small');
            group.append(help);
            const update = () => help.textContent = hindi() && rule.help_hi ? rule.help_hi : rule.help || '';
            language.addEventListener('change',update);
            update();
        }
        if (rule.label_hi) {
            const label = group.querySelector('label')?.firstChild;
            if(label) label.parentElement.dataset.customLanguage='1';
            if (label?.nodeType === Node.TEXT_NODE) {
                const english=label.textContent;
                const file = group.querySelector('input[type=file]');
                language.addEventListener('change', () => {
                    label.textContent = hindi() ? rule.label_hi : english;
                    if (file) file.setAttribute('aria-label', label.textContent.trim());
                });
            }
        }
        if (rule.width) group.dataset.width = rule.width;
        const sources = new Set([rule.when_field, ...[...(rule.conditions || []), ...(rule.required_when || [])].map(rule => rule.field)].filter(Boolean));
        if (!sources.size) continue;
        const toggle = () => {
            const {visible, required} = evaluateFormItem(rule, key => fields.namedItem(key)?.value);
            group.dataset.schemaHidden = String(!visible);
            const inactive = !visible || group.dataset.countHidden === 'true';
            group.hidden = inactive;
            let star = group.querySelector('label .required');
            if (!star && required) {
                star = document.createElement('span');
                star.className = 'required';
                star.textContent = ' *';
                group.querySelector('label')?.append(star);
            }
            if (star) star.hidden = !required;
            group.querySelectorAll('input,select,textarea').forEach(input=>{
                input.disabled = inactive;
                input.dataset.originalRequired = String(required);
                input.required = !inactive && required && !input.dataset.retained;
                if (!visible && input.type==='file' && input.files.length) {
                    input.value='';
                    input.dispatchEvent(new Event('change',{bubbles:true}));
                }
            });
        };
        for(const name of ['input','change']) form.addEventListener(name,e=>{if(sources.has(e.target.name)) toggle()});
        toggle();
    }
    for(const input of form.querySelectorAll('input[type=file]')) {
        const box = input.closest('.upload-box');
        box.addEventListener('dragover',e=>e.preventDefault());
        box.addEventListener('drop',e=>{
            e.preventDefault();
            if(input.disabled || !e.dataTransfer.files.length) return;
            input.files=e.dataTransfer.files;
            input.dispatchEvent(new Event('change',{bubbles:true}));
        });
    }
    const repeating = Array.from(form.querySelectorAll('input[name^="documents[bill_doc_"],input[name^="documents[return_doc_"]'));
    if (repeating.length > 1) {
        repeating.slice(1).forEach(input => input.closest('.form-group').hidden = !input.required && !input.dataset.retained);
        const more = document.createElement('button');
        more.type = 'button';
        more.className = 'intake-button add-file';
        more.textContent = 'Add More +';
        repeating[0].closest('.form-section').append(more);
        more.addEventListener('click', () => {
            const next = repeating.find(input => input.closest('.form-group').hidden);
            if (next) next.closest('.form-group').hidden = false;
            more.hidden = !repeating.some(input => input.closest('.form-group').hidden);
        });
    }
    form.addEventListener('change', event => {
        const input = event.target;
        if (input.type !== 'file') return;
        const group = input.closest('.form-group');
        group.querySelector('.upload-box span').replaceChildren([...input.files].map(file=>file.name).join(', ') || intakeText('Choose file', hindi()));
        group.querySelector('.clear-upload').hidden = !input.files.length;
        const limit = Number(input.dataset.maxFile || form.dataset.maxFile);
        const warning = hindi() ? 'फ़ाइल का अधिकतम आकार ' : 'Maximum file size is ';
        const files = [...input.files];
        const accept = input.accept.split(',');
        const max = Number(input.dataset.limit);
        const problem = files.length > max ? (hindi()?'अधिकतम फ़ाइलें ':'Maximum files ') + max
            : files.some(file=>file.size > limit) ? warning + limit / 1048576 + ' MB.'
            : input.accept && files.some(file=>!accept.some(ext=>file.name.toLowerCase().endsWith(ext))) ? (hindi()?'मान्य फ़ाइलें ':'Allowed formats ') + input.accept : '';
        input.setCustomValidity(problem);
        const all=[...form.querySelectorAll('input[type=file]:enabled')].flatMap(el=>[...el.files]);
        const duplicate=files.some(file=>all.filter(other=>other.name===file.name && other.size===file.size).length>1);
        group.querySelector('.file-warning').textContent=problem || (duplicate ? (hindi()?'फ़ाइल दोबारा चुनी गई':'Possible duplicate file') : '');
        const preview=group.querySelector('.file-preview');
        if(preview.href) URL.revokeObjectURL(preview.href);
        preview.hidden=!!problem || !['image/jpeg','image/png','application/pdf'].includes(files[0]?.type);
        if(!preview.hidden) preview.href=URL.createObjectURL(files[0]);
        form.querySelector('[data-upload-error]').hidden = true;
        if (!input.validity.valid && input.files.length) input.reportValidity();
    });
    form.addEventListener('click', event => {
        if (!event.target.matches('.clear-upload')) return;
        const input = event.target.closest('.form-group').querySelector('input');
        input.value = '';
        input.dispatchEvent(new Event('change', { bubbles: true }));
    });

    for (const input of form.querySelectorAll('[name=pin_code], input[name^=ifsc_code]')) {
        const isPin = input.name === 'pin_code';
        const status = input.closest('.form-group').querySelector('.lookup-status');
        if (!status) continue;
        let request;
        const codeValue = () => input.value.trim().toUpperCase();
        const lookup = async () => {
            request?.abort();
            const code = codeValue();
            status.textContent = '';
            if (isPin) {
                for (const field of [fields.city, fields.state]) {
                    if (field?.dataset.lookup && field.value === field.dataset.lookup) field.value = '';
                    if (field) delete field.dataset.lookup;
                }
            }
            if (!(isPin ? /^[1-9][0-9]{5}$/ : /^[A-Z]{4}0[A-Z0-9]{6}$/).test(code)) return;
            if (!isPin) input.value = code;
            const controller = request = new AbortController();
            const current = () => !controller.signal.aborted && !input.disabled && codeValue() === code;
            status.textContent = hindi() ? 'जाँच जारी है…' : 'Looking up…';
            try {
                const url = (isPin ? form.dataset.pin : form.dataset.ifsc).replace('CODE', code);
                const response = await fetch(url, {headers: {Accept:'application/json'}, signal:controller.signal, cache:'no-store'});
                if (!response.ok) throw new Error();
                const result = await response.json();
                if (!current()) return;
                if (!result.found) throw new Error();
                if (isPin) {
                    const state = fields.state?.options ? result.state_slug : result.state;
                    for (const [field, value] of [[fields.city, result.city], [fields.state, state]]) {
                        if (field && !field.value && value) {
                            field.value = value;
                            field.dataset.lookup = field.value;
                            field.dispatchEvent(new Event('change', {bubbles:true}));
                        }
                    }
                    status.textContent = [result.city, result.state].filter(Boolean).join(', ');
                } else status.textContent = result.display;
            } catch {
                if (!current()) return;
                status.textContent = hindi() ? 'कृपया विवरण स्वयं जाँचें। ' : 'Check details manually or ';
                const retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'intake-button';
                retry.textContent = hindi() ? 'दोबारा जाँचें' : 'Retry lookup';
                retry.onclick = runLookup;
                status.append(retry);
            }
        };
        const runLookup = () => track(lookup());
        input.addEventListener('input', runLookup);
        if (!input.disabled && input.value) runLookup();
    }

    if (page.dataset.service === 'itr-filing') {
        const dob = fields.date_of_birth;
        if (dob && dob.type === 'text') {
            dob.value = dob.value.replace(/^(\d{4})-(\d{2})-(\d{2})$/, '$3-$2-$1');
            dob.addEventListener('input', () => {
                const digits = dob.value.replace(/\D/g, '').slice(0,8);
                dob.value = [digits.slice(0,2), digits.slice(2,4), digits.slice(4)].filter(Boolean).join('-');
            });
        }
    }

    updateBanks();
    if (year) fields.year_mode.value = year.selectedIndex === 1 || !year.value && form.dataset.old !== '1' ? 'current' : 'back';
    updateYear();
    language.addEventListener('click', () => {
        language.value = hindi() ? 'en' : 'hi';
        language.dispatchEvent(new Event('change'));
    });
    language.addEventListener('change', () => {
        language.lang = hindi() ? 'en' : 'hi';
        language.querySelector('span').textContent = hindi() ? 'English' : 'हिन्दी';
        translateIntake(page, hindi());
        displayPeriod();
        try { localStorage.setItem('intake-language', language.value); } catch {}
    });
    try { if (localStorage.getItem('intake-language') === 'hi') language.value = 'hi'; } catch {}
    if (hindi()) language.dispatchEvent(new Event('change'));
    form.querySelector('.error')?.scrollIntoView({block: 'center'});
}

function intakeText(english, hindi) {
    const node = document.createTextNode(hindi ? hindiLabel(english) : english);
    node.english = english;
    return node;
}

function translateIntake(page, hindi) {
    page.lang = hindi ? 'hi' : 'en';
    for(const heading of page.querySelectorAll('[data-heading-hi]')) {
        heading.dataset.english ??= heading.textContent;
        heading.textContent = hindi ? heading.dataset.headingHi : heading.dataset.english;
    }
    const walker = document.createTreeWalker(page, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const node = walker.currentNode;
        if (node.parentElement.closest('script,style,#intake-language,.lookup-status,[data-rate-status],#charge-label,.gm-card__label,.gm-track-area,.gm-chips,.gm-hint,#applied-promo-name,textarea,[data-custom-language],#client-filter + ul')) continue;
        if (node.parentElement.matches('.upload-box span')) {
            const input=node.parentElement.nextElementSibling;
            if(input.files.length || input.dataset.retained) continue;
        }
        const original = node.english ?? node.textContent;
        const key = original.trim().replace(/\s+/g, ' ');
        const translated = hindiLabel(key);
        if (translated === key) continue;
        node.english = original;
        node.textContent = hindi ? original.replace(original.trim(), translated) : original;
    }
    for (const input of page.querySelectorAll('[aria-label]')) {
        if (input.closest('.form-group')?.querySelector('label[data-custom-language]')) continue;
        input.dataset.englishLabel ??= input.getAttribute('aria-label');
        input.setAttribute('aria-label', hindi ? hindiLabel(input.dataset.englishLabel) : input.dataset.englishLabel);
    }
    for (const input of page.querySelectorAll('[placeholder]')) {
        input.dataset.english ??= input.placeholder;
        const original = input.dataset.english;
        input.placeholder = hindi ? hindiLabel(original.split('\n')[0]) : original;
    }
}

function initDraftSaving(form, hindi, track) {
    const status = form.querySelector('.intake-save-status');
    let timer, saving, pending;
    const save = async () => {
        if (saving) {
            pending = true;
            return;
        }
        const values = {};
        for (const field of form.elements) {
            if (!field.name || field.disabled || ['password', 'hidden', 'file'].includes(field.type)
                || field.closest('[data-gst-consent]') || /password|authorization/.test(field.name)
                || (['radio', 'checkbox'].includes(field.type) && !field.checked)) continue;
            values[field.name] = field.value;
        }
        saving = true;
        try {
            const response = await fetch(form.dataset.save, {
                method:'POST', headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':form.elements._token.value},
                body: JSON.stringify({draft_id:form.elements.draft_id.value,values})
            });
            if(response.status!==204) throw new Error();
            status.replaceChildren(intakeText('Details saved for 7 days. Check each file’s upload status. Passwords are excluded.', hindi()));
        } catch {
            status.replaceChildren(intakeText('Unable to save draft. Keep this page open.', hindi()));
        } finally {
            saving = false;
            if (pending) {
                pending = false;
                schedule();
            }
        }
    };
    function schedule() {
        clearTimeout(timer);
        timer = setTimeout(() => track(save()), 1400);
    }
    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);
    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        clearTimeout(timer);
        pending = false;
    });
}

function initServiceQuote(form, panel) {
    const names = JSON.parse(panel.dataset.fields);
    const submit = form.querySelector('.intake-submit button');
    const status = panel.querySelector('[data-rate-status]');
    const retry = panel.querySelector('[data-rate-retry]');
    const hidden = (name, value = '') => {
        const field = document.createElement('input');
        field.type = 'hidden';
        field.name = name;
        field.value = value;
        form.append(field);
        return field;
    };
    const key = hidden('rate_key');
    const payable = hidden('rate_payable');
    const fee = hidden('rate_fee');
    const commission = hidden('rate_commission');
    const version = hidden('rate_version', panel.dataset.version);
    const language = document.getElementById('intake-language');
    const charge = document.getElementById('charge-label');
    const includedFees = document.getElementById('included-fees');
    const review = form.querySelector('[data-review-action]');
    function changeAction(needsReview) {
        review.hidden = !needsReview;
        for (const part of submit.querySelectorAll('[data-pay-action]')) part.hidden = needsReview;
    }
    let message, currentQuote;
    function renderStatus() {
        const label = text => language.value === 'hi' ? hindiLabel(text) : text;
        charge.textContent = currentQuote?.government ? label(currentQuote.charge_label) : '';
        status.textContent = currentQuote
            ? [label(currentQuote.reason), label('Pay once') + ' ₹' + (currentQuote.payable / 100).toFixed(2)].join(' · ')
            : label(message);
    }
    function setStatus(text, quote = null) {
        message = text;
        currentQuote = quote;
        renderStatus();
    }
    language.addEventListener('change', renderStatus);
    const display = quote => {
        payable.value = quote?.payable ?? '';
        includedFees.hidden = !quote?.government && !quote?.portal_tax;
        if (includedFees.hidden) includedFees.querySelector('details').open = false;
        document.getElementById('government-row').hidden = !quote?.government;
        document.getElementById('portal-tax-row').hidden = !quote?.portal_tax;
        for (const [id, field] of Object.entries({
            'calc-professional': 'fee', 'calc-government': 'government', 'calc-portal-tax': 'portal_tax',
            'calc-total': 'total', 'calc-comm': 'commission', 'calc-deduct': 'payable', 'mobile-payable': 'payable',
        })) {
            document.getElementById(id).textContent = quote ? (quote[field] / 100).toFixed(2) : '—';
        }
    };
    const read = () => Object.fromEntries(names
        .filter(name => !form.elements.namedItem(name)?.disabled)
        .map(name => [name, form.elements.namedItem(name)?.value || '']));
    let timer, pending, confirmed;
    function update() {
        clearTimeout(timer);
        pending?.abort();
        key.value = '';
        commission.value = fee.value = '';
        changeAction(false);
        submit.disabled = true;
        retry.hidden = true;
        display(null);
        const answers = read();
        if (Object.values(answers).includes('')) {
            setStatus('Waiting for the remaining scope answers.');
            return;
        }
        setStatus('Checking fee…');
        const request = new AbortController();
        pending = request;
        timer = setTimeout(async () => {
            try {
                const response = await fetch(panel.dataset.url, {
                    method: 'POST', signal: request.signal,
                    headers: {
                        'Content-Type': 'application/json', Accept: 'application/json',
                        'X-CSRF-TOKEN': form.elements._token.value,
                    },
                    body: JSON.stringify({version: version.value, answers}),
                });
                const data = await response.json();
                if (request.signal.aborted) return;
                if (response.status === 422) {
                    if (data.review_available === true) {
                        confirmed = JSON.stringify(answers);
                        key.value = '__specialist_request';
                        changeAction(true);
                        submit.disabled = false;
                    }
                    setStatus(data.message);
                    return;
                }
                if (!response.ok || !data.key || String(data.version) !== version.value
                    || !['payable','total','fee','commission','government','portal_tax'].every(k => Number.isSafeInteger(data[k]))
                    || data.total !== data.fee + data.government + data.portal_tax || data.payable !== data.total - data.commission) throw new Error();
                confirmed = JSON.stringify(answers);
                key.value = data.key;
                fee.value = data.fee;
                commission.value = data.commission;
                display(data);
                setStatus('', data);
                submit.disabled = false;
            } catch {
                if (request.signal.aborted) return;
                setStatus('Unable to confirm the fee. Check your connection and retry.');
                retry.hidden = false;
            }
        }, 200);
    }
    for (const event of ['change', 'input']) {
        form.addEventListener(event, e => {
            if (names.includes(e.target.name) && (!key.value || JSON.stringify(read()) !== confirmed)) update();
        });
    }
    form.addEventListener('submit', event => {
        if (!key.value || JSON.stringify(read()) !== confirmed) {
            event.preventDefault();
            update();
        }
    }, true);
    window.addEventListener('pageshow', event => { if (event.persisted) update(); });
    retry.addEventListener('click', update);
    update();
}
