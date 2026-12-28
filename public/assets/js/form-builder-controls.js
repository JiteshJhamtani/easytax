function builderSelect(choices, value, label) {
    const select = document.createElement('select');
    select.className = 'form-control form-control-sm';
    select.setAttribute('aria-label',label);
    for(const [key, text] of Object.entries(choices)) select.add(new Option(text,key));
    select.value = value;
    return select;
}

function addBuilderConditions(details, item, sections) {
    const width = builderSelect({auto:'Automatic width',half:'Half row',full:'Full row'}, item.width || 'auto', 'Field width');
    width.classList.add('builder-width','mt-2');
    details.append(width);
    const choices = {'':'Choose a source field'};
    for (const {fields} of Object.values(sections)) {
        for(const field of fields) {
            if(field.name && field.name !== item.name && field.type !== 'password') choices[field.name] = field.label+' ('+field.name+')';
        }
    }
    for (const [key,mode,title] of [['conditions','match','Show when'],['required_when','required_match','Require when optional']]) {
        const section = document.createElement('fieldset');
        section.className = 'border rounded my-2 p-2';
        section.dataset.conditions = key;
        const heading = document.createElement('strong');
        heading.textContent = title;
        const match = builderSelect({all:'All conditions (AND)',any:'Any condition (OR)'}, item[mode] || 'all', title);
        const rows = document.createElement('div');
        const add = document.createElement('button');
        add.type = 'button';
        add.className = 'btn btn-sm btn-light mt-1';
        add.textContent = '+ Add condition';
        const append = (field='',values=[]) => {
            const row = document.createElement('div');
            row.className = 'd-flex mt-2';
            row.dataset.condition = '';
            const source = builderSelect({...choices, ...(field && !choices[field] ? {[field]:field} : {})},field,'Source field');
            const input = document.createElement('input');
            input.className = 'form-control form-control-sm mx-2';
            input.placeholder = 'Value keys, comma separated. Blank means filled';
            input.value = (values || []).join(', ');
            const remove = document.createElement('button');
            remove.className = 'btn btn-sm btn-outline-danger';
            remove.type = 'button';
            remove.textContent = 'Remove';
            remove.onclick = () => row.remove();
            row.append(source,input,remove);
            rows.append(row);
        };
        if (key === 'conditions' && item.when_field) append(item.when_field,item.when_values);
        for (const condition of item[key] || []) append(condition.field,condition.values);
        add.onclick = () => append();
        section.append(heading,match,rows,add);
        details.append(section);
    }
}

function readBuilderConditions(row) {
    const data = {width:row.querySelector('.builder-width').value};
    for (const group of row.querySelectorAll('[data-conditions]')) {
        const key = group.dataset.conditions;
        const rules = [...group.querySelectorAll('[data-condition]')].map(rule=>({
            field:rule.querySelector('select').value,
            values:rule.querySelector('input').value.split(',').map(value=>value.trim()).filter(Boolean),
        }));
        if (key === 'conditions') {
            const primary = rules.shift();
            data.when_field = primary?.field ?? null;
            data.when_values = primary?.values ?? [];
        }
        data[key] = rules;
        data[key === 'conditions' ? 'match' : 'required_match'] = group.querySelector('select').value;
    }
    return data;
}

function previewServiceForm(panel,schema) {
    panel.hidden = false;
    const heading = document.createElement('h3');
    const titleText = 'Interactive field preview';
    const note = document.createElement('p');
    const noteText = 'Try visibility and required rules here. Files stay on this device. Service-specific checks run in the agent form.';
    const language = builderSelect({en:'English',hi:'हिन्दी'},'en','Preview language');
    panel.replaceChildren(heading,note,language);
    const inputs = new Map();
    const bindings = [];
    const headings = [];
    for (const section of [...Object.values(schema.sections),{label:'Documents',fields:schema.documents}]) {
        const title = document.createElement('h4');
        title.className = 'mt-3 p-2 rounded';
        title.style.background = '#edf7f4';
        headings.push({title,section});
        const grid = document.createElement('div');
        grid.className = 'row';
        panel.append(title,grid);
        for (const field of section.fields) {
            const group = document.createElement('label');
            group.className = 'mb-3 '+({full:'col-12',half:'col-md-6'}[field.width] || (field.mimes?'col-lg-4 col-md-6':'col-lg-3 col-md-6'));
            group.dataset.preview = field.name;
            const caption = document.createElement('span');
            const help = document.createElement('small');
            let input;
            if(field.type === 'select') {
                input = builderSelect({'':'Select', ...field.options},'',field.label);
                for(const option of input.options) option.disabled = Boolean(field.disabled_years?.includes(option.value));
            } else {
                input = document.createElement(field.type === 'textarea' ? 'textarea':'input');
                if(field.type !== 'textarea') input.type = field.mimes ? 'file' : field.type;
                input.placeholder = field.placeholder || '';
                input.className = 'form-control';
                if(field.mimes){
                    input.accept = field.mimes.map(type=>'.'+type).join(',');
                    input.multiple = field.max_files > 1;
                }
            }
            if(!field.mimes) inputs.set(field.name,input);
            group.append(caption,input,help);
            grid.append(group);
            bindings.push({field,group,input,caption,help});
        }
    }
    const update = () => {
        const hi = language.value === 'hi';
        panel.lang = language.value;
        heading.textContent = hi ? hindiLabel(titleText) : titleText;
        note.textContent = hi ? hindiLabel(noteText) : noteText;
        language.setAttribute('aria-label', hi ? 'पूर्वावलोकन की भाषा' : 'Preview language');
        for(const {title,section} of headings) title.textContent = hi ? section.label_hi || hindiLabel(section.label) : section.label;
        for (const {field,group,input,caption,help} of bindings) {
            const {visible,required} = evaluateFormItem(field,key=>inputs.get(key)?.value);
            for (const option of input.options || []) {
                option.dataset.english ??= option.textContent;
                option.textContent = hi ? hindiLabel(option.dataset.english) : option.dataset.english;
            }
            group.hidden = input.disabled = !visible;
            input.required = visible && required;
            const label = hi ? field.label_hi || hindiLabel(field.label) : field.label;
            caption.textContent = label+(required?' *':'');
            if (input.options) input.setAttribute('aria-label', label);
            if (field.placeholder) input.placeholder = hi ? hindiLabel(field.placeholder) : field.placeholder;
            help.textContent = (hi ? field.help_hi || hindiLabel(field.help || '') : field.help || '')+(field.mimes?' '+field.max_files+' × '+field.max_mb+' MB · '+field.mimes.join(', '):'');
        }
        for(const {title} of headings) title.hidden = !title.nextElementSibling.querySelector('label:not([hidden])');
    };
    panel.onchange = panel.oninput = update;
    update();
    panel.scrollIntoView({block:'start'});
    return language;
}

function addRepeatControls(collect, render) {
    for (const block of document.querySelectorAll('.section-block')) {
        if (existingSections.has(block.dataset.sectionKey)) continue;
        const controls = document.createElement('details');
        controls.innerHTML = '<summary>Create a repeatable group</summary>'+
            '<p>Fill in the fields first. This adds a count selector and separately editable copies of this new section.</p>'+
            '<label>Maximum entries <input type="number" min="2" max="8" value="2"></label> '+
            '<button type="button" class="btn btn-sm btn-outline-success">Generate group</button><p role="status"></p>';
        controls.querySelector('button').onclick = () => {
            const max = controls.querySelector('input').valueAsNumber;
            const key = sectionKeyFor(block);
            const error = message => controls.querySelector('[role=status]').textContent = message;
            if(!Number.isInteger(max) || max<2 || max>8 || !/^[a-z][a-z0-9_]{0,59}$/.test(key)) {
                return error('Choose 2–8 entries and a lowercase section key.');
            }
            collect();
            const source = formSchema.sections[key];
            if(!source.fields.length || source.fields.some(field=>!field.label || !/^[a-z][a-z0-9_]{0,74}$/.test(field.name) || field.when_field || field.conditions.length || field.required_when.length)) {
                return error('Start with named fields without conditions. You can edit each copy afterwards.');
            }
            const count = key+'_count';
            const options = {};
            const groups = {};
            const keys = new Set(Object.values(formSchema.sections).flatMap(section=>section.fields.map(field=>field.name)));
            if (keys.has(count)) return error('The count key is already used.');
            for(let i=1;i<=max;i++) {
                options[i] = String(i);
                const groupKey = key+'_'+i;
                if(Object.hasOwn(formSchema.sections,groupKey) || source.fields.some(field=>keys.has(field.name+'_'+i))) {
                    return error('Choose unique field and section keys.');
                }
                groups[groupKey] = {
                    label:source.label+' '+i,
                    label_hi:source.label_hi ? source.label_hi+' '+i : '',
                    fields:source.fields.map(field=>({...field,name:field.name+'_'+i,when_field:count,
                        when_values:Array.from({length:max-i+1},(_,j)=>String(i+j))})),
                };
            }
            formSchema.sections[key] = {...source,fields:[{
                name:count,label:'Number of entries',label_hi:'प्रविष्टियों की संख्या',type:'select',required:true,options,
            }]};
            Object.assign(formSchema.sections,groups);
            existingSections.add(key);
            Object.keys(groups).forEach(groupKey=>existingSections.add(groupKey));
            render();
        };
        block.append(controls);
    }
}
