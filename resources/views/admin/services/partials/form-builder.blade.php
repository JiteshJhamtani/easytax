{{-- Shared form builder partial used by both create and edit views --}}

{{-- Hidden input that holds the JSON form schema --}}
<input type="hidden" name="form_schema" id="formSchemaInput">

<div class="card modern-card border-0 shadow-sm mt-4">
    <div class="card-header bg-white pt-4 pb-3 border-bottom-0 d-flex justify-content-between align-items-center">
        <h3 class="card-title font-weight-bold text-dark mb-0">
            <i class="fas fa-wpforms text-primary mr-2"></i> Application Form Builder
        </h3>
        <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold" id="addSectionBtn">
            <i class="fas fa-plus mr-1"></i> Add Section
        </button>
    </div>

    <div class="px-3">
        <label for="form-banner">Banner image link (HTTPS)</label>
        <input type="url" id="form-banner" class="form-control" value="{{ $formConfig['banner_url'] ?? '' }}">
        <label><input type="checkbox" id="hide-banner" @checked($formConfig['hide_banner'] ?? false)> Hide default campaign</label>
    </div>
    <div class="card-body pt-2" id="formBuilderContainer">
        {{-- Sections will be rendered here by JS --}}
    </div>
</div>

{{-- Documents Section --}}
<div class="card modern-card border-0 shadow-sm mt-4">
    <div class="card-header bg-white pt-4 pb-3 border-bottom-0 d-flex justify-content-between align-items-center">
        <h3 class="card-title font-weight-bold text-dark mb-0">
            <i class="fas fa-paperclip text-primary mr-2"></i> Required Documents
        </h3>
        <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold" id="addDocumentBtn">
            <i class="fas fa-plus mr-1"></i> Add Document
        </button>
    </div>

    <div class="card-body pt-2" id="documentsContainer">
        {{-- Document rows will be rendered here by JS --}}
    </div>
</div>

@push('js')
<script src="{{ asset('assets/js/intake-hindi.js') }}?v={{ filemtime(public_path('assets/js/intake-hindi.js')) }}"></script>
<script src="{{ asset('assets/js/form-conditions.js') }}?v={{ filemtime(public_path('assets/js/form-conditions.js')) }}"></script>
<script src="{{ asset('assets/js/form-builder-controls.js') }}?v={{ filemtime(public_path('assets/js/form-builder-controls.js')) }}"></script>
<script>
    const FIELD_TYPES = ['text', 'email', 'number', 'date', 'password', 'textarea', 'select'];

    let formSchema = {
        sections: {},
        documents: []
    };

    // Load existing schema if editing
    @if(isset($formConfig) && $formConfig)
        formSchema = @json($formConfig);
        if (!formSchema.sections) formSchema.sections = {};
        if (!formSchema.documents) formSchema.documents = [];
    @endif

    const existingSections = new Set(Object.keys(formSchema.sections));
    let sectionCounter = Object.keys(formSchema.sections).length;
    let documentCounter = formSchema.documents ? formSchema.documents.length : 0;

    // ─── Render All ───
    function advancedButtons() {
        document.querySelectorAll('.field-row,.doc-row').forEach(row=>{
            const doc = row.classList.contains('doc-row');
            const item = doc ? formSchema.documents[row.dataset.index] : formSchema.sections[row.dataset.section].fields[row.dataset.index];
            const details = document.createElement('details');
            details.className = 'col-12 mt-1';
            details.innerHTML = '<summary>Conditions, language and order</summary>';
            addBuilderConditions(details, item, formSchema.sections);
            const settings = {label_hi:'Hindi label',help:'Help',help_hi:'Hindi help'};
            if(item.name==='itr_year_1') Object.assign(settings,{automatic_years:'Automatic years (1 for yes, 0 for manual)',disabled_years:'Paused FY keys (comma separated)'});
            if(doc) Object.assign(settings,{max_files:'File count limit',max_mb:'MB per file (1–5)',template_url:'Template link (HTTPS)'});
            for (const [key,title] of Object.entries(settings)) {
                const label=document.createElement('label');
                label.className='col-md-4 small';
                label.textContent=title;
                const input=document.createElement('input');
                input.className='form-control form-control-sm';
                input.dataset.setting=key;
                input.value=key==='automatic_years' ? Number(Boolean(item[key])) : item[key] ?? '';
                if (key==='max_mb' || key==='max_files') {
                    input.type='number';
                    input.min=1;
                    input.max=key==='max_mb'?5:12;
                    input.value ||= key==='max_mb'?5:1;
                }
                label.append(input);
                details.append(label);
            }
            for (const direction of [-1,1]) {
                const button=document.createElement('button');
                button.className='btn btn-sm btn-light';
                button.type='button';
                button.textContent=direction<0?'Move up':'Move down';
                button.onclick=()=>{
                    collectCurrentState();
                    const items=doc?formSchema.documents:formSchema.sections[sectionKeyFor(row)].fields;
                    const index=Number(row.dataset.index);
                    if(items[index+direction]) {
                        items.splice(index+direction,0,items.splice(index,1)[0]);
                        renderAll();
                    }
                };
                details.append(button);
            }
            row.querySelector('.row').append(details);
        });
    }
    function settings(row) {
        const data=readBuilderConditions(row);
        for (const input of row.querySelectorAll('[data-setting]')) {
            const key=input.dataset.setting, value=input.value.trim();
            data[key]=value || null;
            if(key==='automatic_years') data[key]=value==='1';
            if(key==='when_values'||key==='disabled_years') data[key]=value.split(',').map(v=>v.trim()).filter(Boolean);
            if(key==='max_files' || key==='max_mb') data[key]=Number(value || input.max);
        }
        return data;
    }
    document.getElementById('preview-schema')?.addEventListener('click',()=>{
        collectCurrentState();
        previewServiceForm(document.getElementById('schema-preview'), formSchema);
    });
    function renderAll() {
        renderSections();
        renderDocuments();
        advancedButtons();
        addRepeatControls(collectCurrentState,renderAll);
        updateHiddenInput();
    }

    // ─── Sections ───
    function renderSections() {
        const container = document.getElementById('formBuilderContainer');
        container.innerHTML = '';

        const sectionKeys = Object.keys(formSchema.sections);

        if (sectionKeys.length === 0) {
            container.innerHTML = '<p class="text-muted mb-0"><i class="fas fa-info-circle mr-1"></i> No sections added yet. Click "Add Section" to start building the form.</p>';
            return;
        }

        sectionKeys.forEach((key, index) => {
            const section = formSchema.sections[key];
            container.innerHTML += buildSectionHtml(escapeHtml(key), section, index);
        });
    }

    function buildSectionHtml(key, section, index) {
        let fieldsHtml = '';

        if (section.fields && section.fields.length > 0) {
            section.fields.forEach((field, fIndex) => {
                fieldsHtml += buildFieldRow(key, field, fIndex);
            });
        }

        return `
            <div class="section-block border rounded p-3 mb-3" data-section-key="${key}">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div class="d-flex align-items-center flex-grow-1">
                        <i class="fas fa-grip-vertical text-muted mr-2" style="cursor: grab;"></i>
                        <input type="text" class="form-control form-control-sm custom-input font-weight-bold section-label-input"
                               value="${escapeHtml(section.label)}"
                               placeholder="Section Label"
                               data-section-key="${key}"
                               style="max-width: 350px;">
                        <input type="text" class="form-control form-control-sm custom-input ml-2 section-key-input text-muted"
                               value="${key}"
                               placeholder="section_key"
                               data-section-key="${key}"
                               style="max-width: 200px; font-family: monospace; font-size: 0.85rem;">
                    </div>
                    <div>
                        <button type="button" class="btn btn-sm btn-outline-success add-field-btn" data-section-key="${key}">
                            <i class="fas fa-plus mr-1"></i> Field
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger remove-section-btn" data-section-key="${key}">
                            <i class="fas fa-trash"></i>
                        </button>
                    </div>
                </div>

                <div class="mb-2 d-flex flex-wrap">
                    <input class="form-control form-control-sm section-hi" style="max-width:300px" placeholder="Hindi section title" value="${escapeHtml(section.label_hi)}">
                    <button type="button" class="btn btn-sm btn-light move-section" data-offset="-1">Move section up</button>
                    <button type="button" class="btn btn-sm btn-light move-section" data-offset="1">Move section down</button>
                </div>
                <div class="fields-container" data-section-key="${key}">
                    ${fieldsHtml || '<p class="text-muted small mb-0 ml-4">No fields in this section.</p>'}
                </div>
            </div>
        `;
    }

    function buildFieldRow(sectionKey, field, fIndex) {
        let typeOptions = FIELD_TYPES.map(t =>
            `<option value="${t}" ${field.type === t ? 'selected' : ''}>${t}</option>`
        ).join('');

        let optionsDisplay = field.type === 'select' ? '' : 'display: none;';
        let optionsValue = field.options ? Object.entries(field.options).map(([k, v]) => `${k}:${v}`).join(', ') : '';

        return `
            <div class="field-row d-flex align-items-start mb-2 p-2 bg-light rounded" data-section="${sectionKey}" data-index="${fIndex}">
                <div class="row flex-grow-1 mx-0">
                    <div class="col-md-3 px-1">
                        <input type="text" class="form-control form-control-sm field-name"
                               value="${escapeHtml(field.name)}" placeholder="field_name"
                               style="font-family: monospace; font-size: 0.85rem;">
                    </div>
                    <div class="col-md-3 px-1">
                        <input type="text" class="form-control form-control-sm field-label"
                               value="${escapeHtml(field.label)}" placeholder="Field Label">
                    </div>
                    <div class="col-md-2 px-1">
                        <select class="form-control form-control-sm field-type">${typeOptions}</select>
                    </div>
                    <div class="col-md-2 px-1">
                        <input type="text" class="form-control form-control-sm field-validation"
                               value="${escapeHtml(field.validation || '')}" placeholder="Validation rules">
                    </div>
                    <div class="col-md-1 px-1 text-center pt-1">
                        <div class="custom-control custom-checkbox">
                            <input type="checkbox" class="custom-control-input field-required" id="req_${sectionKey}_${fIndex}"
                                   ${field.required ? 'checked' : ''}>
                            <label class="custom-control-label" for="req_${sectionKey}_${fIndex}">Req</label>
                        </div>
                    </div>
                    <div class="col-md-1 px-1 text-right">
                        <button type="button" class="btn btn-sm btn-outline-danger remove-field-btn"
                                data-section="${sectionKey}" data-index="${fIndex}">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                    <div class="col-12 px-1 mt-1 field-options-row" style="${optionsDisplay}">
                        <input type="text" class="form-control form-control-sm field-options"
                               value="${escapeHtml(optionsValue)}" placeholder="Options: key1:Label 1, key2:Label 2">
                    </div>
                </div>
            </div>
        `;
    }

    // ─── Documents ───
    function renderDocuments() {
        const container = document.getElementById('documentsContainer');
        container.innerHTML = '';

        if (!formSchema.documents || formSchema.documents.length === 0) {
            container.innerHTML = '<p class="text-muted mb-0"><i class="fas fa-info-circle mr-1"></i> No documents configured. Click "Add Document" to add requirements.</p>';
            return;
        }

        formSchema.documents.forEach((doc, index) => {
            container.innerHTML += buildDocumentRow(doc, index);
        });
    }

    function buildDocumentRow(doc, index) {
        let mimesValue = (doc.mimes || []).join(', ');

        return `
            <div class="doc-row d-flex align-items-center mb-2 p-2 bg-light rounded" data-index="${index}">
                <div class="row flex-grow-1 mx-0">
                    <div class="col-md-3 px-1">
                        <input type="text" class="form-control form-control-sm doc-name"
                               value="${escapeHtml(doc.name)}" placeholder="document_key"
                               style="font-family: monospace; font-size: 0.85rem;">
                    </div>
                    <div class="col-md-4 px-1">
                        <input type="text" class="form-control form-control-sm doc-label"
                               value="${escapeHtml(doc.label)}" placeholder="Document Label">
                    </div>
                    <div class="col-md-2 px-1">
                        <input type="text" class="form-control form-control-sm doc-mimes"
                               value="${escapeHtml(mimesValue)}" placeholder="pdf, jpg, png">
                    </div>
                    <div class="col-md-2 px-1 pt-1">
                        <div class="custom-control custom-checkbox">
                            <input type="checkbox" class="custom-control-input doc-required" id="docReq_${index}"
                                   ${doc.required ? 'checked' : ''}>
                            <label class="custom-control-label" for="docReq_${index}">Required</label>
                        </div>
                    </div>
                    <div class="col-md-1 px-1 text-right">
                        <button type="button" class="btn btn-sm btn-outline-danger remove-doc-btn" data-index="${index}">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                </div>
            </div>
        `;
    }

    // ─── Event Handlers ───
    document.getElementById('addSectionBtn').addEventListener('click', function() {
        collectCurrentState();
        let key;
        do { key = 'section_' + ++sectionCounter; } while (formSchema.sections[key]);
        formSchema.sections[key] = { label: 'New Section', fields: [] };
        renderAll();
    });

    document.getElementById('addDocumentBtn').addEventListener('click', function() {
        collectCurrentState();
        formSchema.documents.push({ name: '', label: '', required: false, mimes: ['pdf', 'jpg', 'png'] });
        renderAll();
    });

    function sectionKeyFor(target) {
        const block = target.closest('.section-block');
        return block.querySelector('.section-key-input').value.trim() || block.dataset.sectionKey;
    }

    document.getElementById('formBuilderContainer').addEventListener('click', event => {
        const button = event.target.closest('.move-section');
        if (!button) return;
        const key = sectionKeyFor(button);
        collectCurrentState();
        const sections = Object.entries(formSchema.sections);
        const index = sections.findIndex(entry => entry[0] === key);
        const destination = index + Number(button.dataset.offset);
        if (!sections[destination]) return;
        sections.splice(destination,0,sections.splice(index,1)[0]);
        formSchema.sections = Object.fromEntries(sections);
        renderAll();
    });

    // Delegate events
    document.addEventListener('click', function(e) {
        // Add field
        if (e.target.closest('.add-field-btn')) {
            let sectionKey = sectionKeyFor(e.target);
            collectCurrentState();
            formSchema.sections[sectionKey].fields.push({
                name: '', label: '', type: 'text', required: false, validation: '', options: {}
            });
            renderAll();
        }

        // Remove field
        if (e.target.closest('.remove-field-btn')) {
            let btn = e.target.closest('.remove-field-btn');
            let sectionKey = sectionKeyFor(btn);
            let index = parseInt(btn.dataset.index);
            collectCurrentState();
            formSchema.sections[sectionKey].fields.splice(index, 1);
            renderAll();
        }

        // Remove section
        if (e.target.closest('.remove-section-btn')) {
            let sectionKey = sectionKeyFor(e.target);
            collectCurrentState();
            delete formSchema.sections[sectionKey];
            renderAll();
        }

        // Remove document
        if (e.target.closest('.remove-doc-btn')) {
            let index = parseInt(e.target.closest('.remove-doc-btn').dataset.index);
            collectCurrentState();
            formSchema.documents.splice(index, 1);
            renderAll();
        }
    });

    // Show/hide options row when type changes
    document.addEventListener('change', function(e) {
        if (e.target.classList.contains('field-type')) {
            let row = e.target.closest('.field-row');
            let optionsRow = row.querySelector('.field-options-row');
            optionsRow.style.display = e.target.value === 'select' ? '' : 'none';
        }
    });

    // ─── Collect State ───
    function collectCurrentState() {
        const sections = Object.create(null);
        document.querySelectorAll('.section-block').forEach(block => {
            let oldKey = block.dataset.sectionKey;
            let newKey = block.querySelector('.section-key-input').value.trim() || oldKey;
            let label = block.querySelector('.section-label-input').value.trim();

            let fields = [];
            block.querySelectorAll('.field-row').forEach(row => {
                let field = {
                    ...formSchema.sections[oldKey]?.fields?.[Number(row.dataset.index)],
                    ...settings(row),
                    name: row.querySelector('.field-name').value.trim(),
                    label: row.querySelector('.field-label').value.trim(),
                    type: row.querySelector('.field-type').value,
                    required: row.querySelector('.field-required').checked,
                    validation: row.querySelector('.field-validation').value.trim(),
                };

                if (field.type === 'select') {
                    const options = row.querySelector('.field-options');
                    if (options.value !== options.defaultValue || !field.options) field.options = parseOptions(options.value);
                } else {
                    delete field.options;
                }

                fields.push(field);
            });

            sections[newKey] = {...formSchema.sections[oldKey],label,fields,label_hi:block.querySelector('.section-hi').value.trim()};
            block.dataset.sectionKey = newKey;
        });
        formSchema.sections = sections;

        // Collect documents
        formSchema.documents = [];
        document.querySelectorAll('.doc-row').forEach(row => {
            formSchema.documents.push({
                ...settings(row),
                name: row.querySelector('.doc-name').value.trim(),
                label: row.querySelector('.doc-label').value.trim(),
                required: row.querySelector('.doc-required').checked,
                mimes: row.querySelector('.doc-mimes').value.split(',').map(s => s.trim()).filter(s => s),
            });
        });

        updateHiddenInput();
    }

    function parseOptions(str) {
        let options = {};

        if (!str) return options;

        str.split(',').forEach(pair => {
            let parts = pair.split(':');
            if (parts.length >= 2) {
                let key = parts[0].trim();
                let val = parts.slice(1).join(':').trim();
                if (key) options[key] = val;
            }
        });

        return options;
    }

    function updateHiddenInput() {
        // Only include label in schema (not the internal 'label' key config uses)
        let schema = {
            ...formSchema,
            banner_url:document.getElementById('form-banner').value.trim(),
            hide_banner:document.getElementById('hide-banner').checked,
            sections: formSchema.sections,
            documents: formSchema.documents || []
        };

        document.getElementById('formSchemaInput').value = JSON.stringify(schema);
    }

    function escapeHtml(str) {
        if (!str) return '';
        let div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML.replaceAll('"', '&quot;');
    }

    // Collect state before form submission
    document.addEventListener('submit', function(e) {
        if (e.target.contains(document.getElementById('formSchemaInput'))) {
            collectCurrentState();
        }
    });

    // Initial render
    renderAll();
</script>
@endpush

@push('css')
<style>
    .section-block {
        border-color: #e2e8f0 !important;
        background: #fefefe;
    }

    .section-block:hover {
        border-color: #cbd5e1 !important;
    }

    .field-row {
        transition: background 0.15s;
    }

    .field-row:hover {
        background-color: #f1f5f9 !important;
    }

    .doc-row:hover {
        background-color: #f1f5f9 !important;
    }
</style>
@endpush
