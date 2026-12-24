const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

async function checkFormHeader(page, slug) {
    await page.locator('.main').evaluate(async main => {
        main.getBoundingClientRect();
        await Promise.allSettled(main.getAnimations().map(animation => animation.finished));
    });
    const language = page.getByRole('button', {name:'हिन्दी', exact:true});
    const fees = page.locator('.intake-title a[href="#fee-summary"]');
    const [toggle, link] = await Promise.all([language.boundingBox(), fees.boundingBox()]);
    assert(toggle && link && toggle.y === link.y && toggle.x + toggle.width <= link.x);
    assert(link.x + link.width <= page.viewportSize().width);
    assert.equal(await page.locator('select#intake-language').count(), 0);
    if (slug !== 'itr-filing') return;

    assert.equal(await page.locator('.intake-banner').count(), 0);
    const tracker = page.locator('#gm-root');
    assert(await tracker.isVisible());
    assert.equal(await page.locator('details #gm-root').count(), 0);
    const count = await tracker.locator('.gm-card__count').boundingBox();
    const panel = await tracker.boundingBox();
    assert(count.x + count.width <= panel.x + panel.width);
    assert.equal(await tracker.locator('.gm-dot-icon').count(), 10);
    assert.equal(await tracker.locator('.gm-dot-icon i.fa-gift').count(), 1);
    const sizes = await tracker.evaluate(root => {
        const icon = root.querySelector('.gm-dot-icon');
        const img = icon.querySelector('img');
        const height = root.offsetHeight;
        const size = {icon:icon.offsetWidth, image:img.offsetWidth};
        const original = icon.style.cssText;
        icon.style.cssText = 'width:36px;height:36px';
        img.style.cssText = 'width:20px;height:20px';
        const oldHeight = root.offsetHeight;
        icon.style.cssText = original;
        img.style.cssText = '';
        return {...size, height, oldHeight};
    });
    assert(sizes.icon > 36 && sizes.image > 20 && sizes.height === sizes.oldHeight);

    for (const [index, goal] of [[0,10], [2,25], [5,85], [9,200]]) {
        const dot = tracker.locator('.gm-dot-icon').nth(index);
        await dot.hover();
        const tip = page.locator('.gm-tooltip:visible');
        await tip.waitFor();
        assert.equal(await tip.locator('.gm-tooltip__name').textContent(), 'Gift '+goal);
        await page.waitForFunction(() => {
            const tip = [...document.querySelectorAll('.gm-tooltip')].find(el => getComputedStyle(el).visibility === 'visible' && el.offsetWidth);
            if (!tip) return false;
            const {left, right, top, bottom} = tip.getBoundingClientRect();
            return left >= 0 && right <= innerWidth && top >= 0 && bottom <= innerHeight
                && [top + 16, bottom - 16].every(y => tip.contains(document.elementFromPoint((left+right)/2, y)));
        });
        assert.equal((await tracker.boundingBox()).height, panel.height);
        await tip.hover();
        assert(await tip.isVisible());
        await page.keyboard.press('Escape');
        await tip.waitFor({state:'hidden'});
    }
    await tracker.evaluate(root => root.scrollLeft = 0);
}

async function checkClientLookup(page) {
    const headers={'Access-Control-Allow-Origin':'https://fixture.test','Access-Control-Allow-Headers':'Content-Type, X-CSRF-TOKEN'};
    const respond=json=>route=>route.fulfill({headers,json});
    let attempts=0;
    await page.route('**/lookup/pincode/302017',route=>respond(++attempts===1 ? {found:false} :
        {found:true,city:'Jaipur',state:'Rajasthan',state_slug:'rajasthan'})(route));
    await page.fill('[name=pin_code]','302017');
    await page.getByRole('button',{name:'Retry lookup'}).click();
    await page.waitForFunction(()=>document.querySelector('[name=state]').value==='rajasthan');
    assert.equal(await page.inputValue('[name=city]'),'Jaipur');
    await page.fill('[name=city]','Manual city');
    await page.fill('[name=pin_code]','30201');
    assert.equal(await page.inputValue('[name=state]'),'');
    assert.equal(await page.inputValue('[name=city]'),'Manual city');

    await page.route('**/lookup/ifsc/SBIN0001234',respond({found:true,display:'Test Bank (Jaipur)'}));
    await page.fill('[name=ifsc_code]','sbin0001234');
    await page.locator('[data-field=ifsc_code] .lookup-status').filter({hasText:'Test Bank (Jaipur)'}).waitFor();
    assert.equal(await page.inputValue('[name=ifsc_code]'),'SBIN0001234');

    await page.route('**/client-match',respond({matched:true}));
    await page.route('**/returning-client',respond({client:{first_name:'Nisha',last_name:'Saini'}}));
    const autofill=page.locator('[data-client-url]');
    await page.fill('[name=first_name]','Manual');
    await page.fill('[name=pan_number]','ZZZPS1001X');
    assert(await autofill.isHidden());
    await page.fill('[name=mobile]','9000001100');
    const prompted=page.waitForEvent('dialog').then(dialog=>dialog.dismiss());
    await autofill.click();
    await prompted;
    assert.equal(await page.inputValue('[name=first_name]'),'Manual');
    assert.equal(await page.inputValue('[name=last_name]'),'');
    await page.fill('[name=first_name]','Nisha');
    await autofill.click();
    await page.waitForFunction(()=>document.querySelector('[name=last_name]').value==='Saini');

    await page.route('**/agent/validate-coupon',respond({valid:true,code:'TEST',bonus:10}));
    const before=Number(await page.textContent('#calc-deduct'));
    await page.fill('#promo-code-input','TEST');
    await page.click('#apply-promo-btn');
    await page.waitForFunction(value=>Number(document.querySelector('#calc-deduct').textContent)===value,before-10);
    assert.equal(await page.textContent('.intake-submit button'),'Submit & Pay ₹'+(before-10).toFixed(2));
    assert(await page.locator('.intake-submit button').isEnabled());
}

async function checkParallelUploads(page) {
    // Hold responses so a fast local machine cannot make sequential uploads appear concurrent.
    const pending=[];
    const hold=route=>{
        if(route.request().method()!=='POST')return route.fallback();
        const data=route.request().postDataBuffer().toString('latin1');
        pending.push({route,index:Number(data.match(/name="index"\r\n\r\n(\d+)/)?.[1])});
    };
    const waitForCount=async n=>{
        for(let i=0;i<100 && pending.length<n;i++)await new Promise(resolve=>setTimeout(resolve,20));
        assert.equal(pending.length,n);
    };
    const respond=(index,json)=>{
        const position=pending.findIndex(item=>item.index===index);
        assert(position>=0);
        return pending.splice(position,1)[0].route.fulfill({json,headers:{
            'Access-Control-Allow-Origin':'https://fixture.test','Access-Control-Allow-Headers':'X-CSRF-TOKEN'
        }});
    };
    await page.route('**/draft/part',hold);
    const input=page.locator('[name="documents[other_documents][]"]');
    const makeFile=(name,size)=>({name:name+'.pdf',mimeType:'application/pdf',buffer:Buffer.alloc(size)});
    const overall=page.locator('[data-upload-progress]');
    const progress=overall.locator('progress');
    await input.setInputFiles([makeFile('first',100),makeFile('second',200),makeFile('third',500)]);
    await waitForCount(2);
    assert.deepEqual(pending.map(item=>item.index).sort(),[0,1]);
    assert.equal(await progress.evaluate(bar=>bar.value),0);
    await respond(1,{offset:200});
    await waitForCount(2);
    assert.equal(await progress.evaluate(bar=>bar.value),25);
    assert.match(await overall.innerText(),/1\/3/);
    await page.click('#intake-language');
    assert.match(await overall.innerText(),/अपलोड/);
    assert(await overall.evaluate(el=>el.getBoundingClientRect().right<=innerWidth+1));
    await page.click('#intake-language');
    await respond(2,{offset:500});
    await page.waitForFunction(()=>document.querySelector('[data-upload-progress] progress').value===87);
    assert.match(await overall.innerText(),/2\/3/);
    await respond(0,{revision:'a'.repeat(32)});
    await page.waitForSelector('[data-upload-progress][data-state=complete]');
    assert.equal(await progress.evaluate(bar=>bar.value),100);
    assert.match(await overall.innerText(),/3\/3/);

    await input.setInputFiles(makeFile('old',123));
    await waitForCount(1);
    await input.setInputFiles(makeFile('replacement',456));
    await respond(0,{revision:'b'.repeat(32)});
    await waitForCount(1);
    assert.equal(await progress.evaluate(bar=>bar.value),0);
    await respond(0,{revision:'c'.repeat(32)});
    await page.waitForSelector('[data-upload-progress][data-state=complete]');
    assert.equal(await input.evaluate(el=>new FormData(el.form).get('retained[other_documents]')),'c'.repeat(32));
    await page.unroute('**/draft/part',hold);
    await page.route('**/draft/part',route=>route.fulfill({json:{removed:true},headers:{
        'Access-Control-Allow-Origin':'https://fixture.test','Access-Control-Allow-Headers':'X-CSRF-TOKEN'
    }}));
    await input.setInputFiles([]);
    await overall.waitFor({state:'hidden'});
}

(async () => {
    let input='';
    process.stdin.setEncoding('utf8');
    for await(const chunk of process.stdin) input+=chunk;
    const fixtures=JSON.parse(input);
    const browser=await chromium.launch({executablePath:process.env.AGENT_BROWSER_PATH});
    const schemas={};

    const root=path.resolve('public');
    try {
        for (const [slug, pages] of Object.entries(fixtures)) {
            console.error(slug);
            const page=await browser.newPage();
            page.setDefaultTimeout(3000);
            const errors=[];
            page.on('pageerror',error=>errors.push(error.message));
            await page.route('**/*',route=>{
                const url=new URL(route.request().url());
                const local=path.resolve(root,'.'+url.pathname);
                if(url.pathname.endsWith('/draft/part')) {
                    return route.fulfill({json:{revision:'x'.repeat(32)},headers:{'Access-Control-Allow-Origin':'https://fixture.test','Access-Control-Allow-Headers':'X-CSRF-TOKEN'}});
                }
                if(url.hostname==='fixture.test') return route.fulfill({contentType:'text/html',body:pages[url.pathname.slice(1)]});
                if(local.startsWith(root+path.sep)&&/\.(js|css|woff2?|png|svg)$/.test(local)&&fs.existsSync(local))return route.fulfill({path:local});
                return route.abort();
            });
            try{
                if(pages.health){
                    await page.goto('https://fixture.test/health');
                    assert.equal(await page.locator('.health-row').count(),11);
                    for(const width of [1440,390]){
                        await page.setViewportSize({width,height:900});
                        await page.waitForFunction(()=>[...document.querySelectorAll('.health-row')].every(row=>row.scrollWidth<=row.clientWidth+1 && row.getBoundingClientRect().right<=innerWidth+1),null,{timeout:2500});
                    }
                }
                await page.goto('https://fixture.test/agent');
                await page.waitForFunction(()=>document.querySelector('#mobile-payable')?.textContent);
                if (pages.orderPaise !== undefined) {
                    await page.check('[name=has_salary][value=yes]');
                    await page.check('[name=has_business][value=no]');
                    await page.check('[name=has_capital_gains][value='+(pages.gains ? 'yes' : 'no')+']');
                    if (pages.promo) {
                        await page.route('**/agent/validate-coupon', route => route.fulfill({json:{valid:true, code:'TIERBONUS', bonus:10}}));
                        await page.fill('#promo-code-input','TIERBONUS');
                        await page.click('#apply-promo-btn');
                        await page.waitForSelector('#hidden-coupon-input', {state:'attached'});
                    }
                    const expected = (pages.orderPaise / 100).toFixed(2);
                    assert.equal(await page.textContent('#calc-deduct'), expected);
                    assert.equal(await page.textContent('.intake-submit button'), 'Submit & Pay ₹'+expected);
                    assert.deepEqual(errors, []);
                    continue;
                }
                for(const width of [1440,390]){
                    await page.setViewportSize({width,height:900});
                    await checkFormHeader(page, slug);
                    const overflow=await page.evaluate(()=>{
                        const outer=document.querySelector('.intake').getBoundingClientRect();
                        return [...document.querySelectorAll('.agent-form .form-group input:not([type=hidden]),.agent-form select,.agent-form textarea')].filter(el=>el.getBoundingClientRect().width && el.getBoundingClientRect().right>outer.right+2).map(el=>el.name);
                    });
                    assert.deepEqual(overflow,[]);
                    const unmarked=await page.locator('.agent-form input:is([type=radio],[type=checkbox]):not(:checked)').evaluateAll(inputs=>
                        inputs.filter(input=>{
                            const style=getComputedStyle(input);
                            return style.borderTopStyle!=='solid' || parseFloat(style.borderTopWidth)<1 || style.borderTopColor!=='rgb(100, 116, 139)';
                        }).map(input=>input.name));
                    assert.deepEqual(unmarked,[],slug+' choice borders at '+width+JSON.stringify(unmarked.slice(0,3)));
                }
                if(await page.locator('[name=agent_notes]').count()) await page.fill('[name=agent_notes]', 'Other');
                const snapshot = () => page.evaluate(()=>[...document.querySelectorAll('.agent-form input,.agent-form option,.agent-form textarea')].map(el=>[el.name,el.value,el.checked,el.selected]));
                const original = await snapshot();
                await page.click('#intake-language');
                assert.deepEqual(await snapshot(),original);
                assert.equal(await page.locator('.intake').getAttribute('lang'),'hi');
                assert(await page.getByRole('button',{name:'English',exact:true}).isVisible());
                assert.equal(await page.evaluate(()=>localStorage.getItem('intake-language')),'hi');
                const untranslated = await page.evaluate(()=>{
                    const walker=document.createTreeWalker(document.querySelector('.intake'),NodeFilter.SHOW_TEXT);
                    const items=[];
                    while(walker.nextNode()){
                        const node=walker.currentNode;
                        if(node.parentElement.closest('script,style,#intake-language,.gm-card__label,.gm-track-area,.gm-chips,.gm-hint')) continue;
                        const key=node.textContent.trim().replace(/\s+/g,' ');
                        if(/[a-z]{2,}/.test(key) && !/[\u0900-\u097F]/.test(key)) items.push(key);
                    }
                    return [...items,...[...document.querySelectorAll('.intake [placeholder]')].map(el=>el.placeholder).filter(s=>/[a-z]{2,}/.test(s))];
                });
                assert.deepEqual([...new Set(untranslated.filter(text=>text!=='name@example.com'))],[]);
                await page.click('#intake-language');
                assert.equal(await page.locator('.intake').getAttribute('lang'),'en');
                assert.deepEqual(await snapshot(),original);
                if(slug==='itr-filing'){
                    for(const width of [1440,390]){
                        await page.setViewportSize({width,height:900});
                        const radio=page.locator('.income-threshold input[type=radio]').nth(1);
                        const checkbox=page.locator('[name=call_agent_only]');
                        await radio.check();
                        await radio.press('Tab');
                        assert(await checkbox.evaluate(el=>el.matches(':focus-visible') && getComputedStyle(el).outlineStyle==='solid'));
                        await checkbox.press('Space');
                        assert(await checkbox.isChecked() && await radio.isChecked());
                        await checkbox.uncheck();
                    }
                    await page.check('input[name=has_salary][value=yes]');
                    await page.check('input[name=has_capital_gains][value=yes]');
                    const sample = page.locator('[name="documents[sample_proof]"]');
                    assert(await sample.evaluate(el=>el.required && !el.disabled && el.dataset.maxFile==='2097152'));
                    assert.equal(await page.textContent('#calc-total'),'3540.00');
                    assert.equal(await page.textContent('#calc-comm'),'2400.00');
                    await page.check('input[name=has_capital_gains][value=no]');
                    assert(await sample.evaluate(el=>!el.required && !el.disabled));
                    assert(await page.locator('[data-field="documents[form_16]"]').isVisible());
                    await page.check('input[name=has_salary][value=no]');
                    assert(await page.locator('[data-field="documents[form_16]"]').isHidden());
                    await page.click('.add-bank');
                    assert(await page.locator('[name=ifsc_code_2]').isVisible());
                }
                if(slug==='gst-return-filing'){
                    await page.selectOption('[name=annual_turnover_range]','upto_35');
                    await page.selectOption('[name=frequency_of_return]','quarterly');
                    assert.equal(await page.textContent('#calc-total'),'9450.00');
                    assert.equal(await page.textContent('#calc-comm'),'1884.00');
                    assert.equal(await page.textContent('#calc-deduct'),'7566.00');
                    await page.check('[name=gst_type][value=composition]');
                    await page.selectOption('[name=annual_turnover_range]','with_turnover');
                    await page.selectOption('[name=frequency_of_return]','annual_gstr4');
                    assert.equal(await page.textContent('#calc-total'),'890.00');
                }
                if(slug==='gst-annual-package'){
                    await page.setInputFiles('[name="documents[bill_doc_1]"]',{name:'a.pdf',mimeType:'application/pdf',buffer:Buffer.from('%PDF-1.4')});
                    await page.locator('.upload-status').filter({hasText:'Uploaded'}).first().waitFor();
                    assert.equal(await page.inputValue('[name=monthly_bill_count]'),'1');
                    await page.fill('[name=monthly_bill_count]','14');
                    assert.equal(await page.textContent('#calc-total'),'3000.00');
                    await page.fill('[name=monthly_bill_count]','15');
                    assert.equal(await page.textContent('#calc-total'),'6000.00');
                }
                if(slug==='gst-registration'){
                    await page.selectOption('[name=type_of_property]','leased');
                    assert(await page.locator('[name="documents[lease_agreement]"]').isEnabled());
                    assert(await page.locator('[name="documents[rent_agreement]"]').isDisabled());
                }
                if(slug==='fpo-registration'){
                    await page.check('input[name=membership_mode][value=grouped]');
                    assert(await page.locator('[name=total_members]').isEnabled());
                    assert(await page.locator('[name=member_1_name]').isDisabled());
                }
                for(const key of ['number_of_directors','number_of_partners']){
                    if(await page.locator('select[name='+key+']').count()){
                        await page.selectOption('select[name='+key+']','8');
                        assert(await page.locator('[name="documents[pan_card_8]"]').isEnabled());
                        await page.selectOption('select[name='+key+']','2');
                        assert(await page.locator('[name="documents[pan_card_8]"]').isDisabled());
                    }
                }
                assert.equal(await page.locator('.agent-review').count(),0);
                const submit=page.locator('.intake-submit button');
                assert(await submit.isEnabled());
                assert.equal(await submit.textContent(),'Submit & Pay ₹'+await page.textContent('#calc-deduct'));
                if(slug==='itr-filing'){
                    await checkParallelUploads(page);
                    await checkClientLookup(page);
                }
                assert.deepEqual(errors,[]);
                await page.goto('https://fixture.test/builder');
                await page.click('#preview-schema');
                assert(await page.locator('#schema-preview input').count()>0);
                if(slug==='itr-filing'){
                    const sample = page.locator('[data-preview=sample_proof]');
                    assert(await sample.isHidden());
                    await page.selectOption('[data-preview=has_salary] select','yes');
                    assert(await sample.isVisible());
                    await page.selectOption('[data-preview=has_capital_gains] select','yes');
                    assert(await sample.locator('input').evaluate(el=>el.required && el.form===null));
                    await page.selectOption('[aria-label="Preview language"]','hi');
                    assert((await sample.innerText()).includes('नमूना प्रमाण'));
                }
                schemas[slug]=await page.locator('#formSchemaInput').inputValue();
                assert(JSON.parse(schemas[slug]).documents.length);
                if(slug==='itr-filing'){
                    await page.click('#addSectionBtn');
                    const extra = page.locator('.section-block').last();
                    await extra.locator('.section-key-input').fill('dependants');
                    await extra.locator('.section-label-input').fill('Dependant');
                    await extra.locator('.add-field-btn').click();
                    await extra.locator('.field-name').fill('dependant_name');
                    await extra.locator('.field-label').fill('Dependant name');
                    await extra.getByText('Create a repeatable group').click();
                    await extra.getByText('Generate group').click();
                    await page.click('#preview-schema');
                    await page.selectOption('[data-preview=dependants_count] select','2');
                    assert(await page.locator('[data-preview=dependant_name_2]').isVisible());
                    await page.selectOption('[data-preview=dependants_count] select','1');
                    assert(await page.locator('[data-preview=dependant_name_2]').isHidden());
                    schemas[slug]=await page.locator('#formSchemaInput').inputValue();
                }
                assert.deepEqual(errors,[]);
            }catch(error){
                throw Error(slug+' '+page.url()+' '+errors.join(',')+' '+error.stack);
            } finally{
                await page.close();
            }
        }
        process.stdout.write(JSON.stringify(schemas));
    }finally{
        await browser.close();
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
