const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
const crypto=require('node:crypto');
const env=process.env, url=env.APP_URL, dir=env.JOURNEY_DIR+'/client';
assert.match(url,/^http:\/\/127\.0\.0\.1:\d+$/);
const digest=data=>crypto.createHash('sha256').update(data).digest('hex');
const chunkBytes=env.JOURNEY_LOW_LIMITS ? 131072 : 1048576;
const errors=[];
const results=[];
const gateway='window.Razorpay=class {constructor(options){this.o=options} on(event,callback){this[event]=callback} open(){const button=document.createElement("button");button.id="simulated-payment";button.style.cssText="position:fixed;top:20px;left:10px;z-index:999999;background:white;padding:20px";button.textContent=this.o.order_id+" "+this.o.amount;button.onclick=()=>this.o.handler({razorpay_payment_id:"pay_"+this.o.order_id,razorpay_order_id:this.o.order_id,razorpay_signature:"journey-test"});document.body.append(button);const cancel=button.cloneNode();cancel.id="dismiss-payment";cancel.style.top="85px";cancel.textContent="Cancel";cancel.onclick=()=>this.o.modal.ondismiss();document.body.append(cancel)}}';
async function session(browser,role,start){
    const context=await browser.newContext({viewport:{width:1440,height:950},serviceWorkers:'block'});
    await context.route('**/*',route=>{
        const path=new URL(route.request().url());
        if(path.origin===url) return route.continue({headers:{...route.request().headers(),'x-journey':env.JOURNEY_TOKEN}});
        if(path.hostname==='cdn.datatables.net'){
            const local=dir+'/'+path.pathname.split('/').pop();
            if(fs.existsSync(local))return route.fulfill({path:local});
        }
        if(path.hostname==='checkout.razorpay.com')return route.fulfill({contentType:'application/javascript',body:gateway});
        return route.abort();
    });
    const page=await context.newPage();
    page.setDefaultTimeout(5500);
    if(env.JOURNEY_PACE)page.on('response',res=>{
        if(res.url().startsWith(url)&& (res.request().method()==='POST'||res.url().includes('/lookup/'))) console.error(res.status(),new URL(res.url()).pathname,res.headers()['x-ratelimit-remaining']||'',res.headers()['retry-after']||'');
    });
    page.on('pageerror',error=>{console.error(role,'JS',error.message);errors.push(error.message);});
    page.on('response',res=>{if(res.url().startsWith(url)&&res.status()>=400) console.error(role,res.status(),new URL(res.url()).pathname);});
    page.on('dialog',dialog=>dialog.accept());
    await page.goto(url+start);
    await page.fill('#email',role+'.'+env.JOURNEY_RUN+'@example.test');
    await page.fill('#password',env.JOURNEY_SECRET);
    await Promise.all([page.waitForURL(u=>u.pathname!=='/login'),page.click('#submitBtn')]);
    console.error('Signed in',role,new URL(page.url()).pathname);
    return page;
}
async function main(){
    const browser=await chromium.launch({executablePath:env.AGENT_BROWSER_PATH});
    try{
        const page=await session(browser,'agent','/services');
        await checkTools(page);
        if (env.JOURNEY_CATALOGUE) {
            await runCatalogue(browser, page);
            process.stdout.write(JSON.stringify(results));
            return;
        }
        const admin=await session(browser,'admin','/admin/applications');
        const team=await session(browser,'team','/team/dashboard');
        await admin.goto(url+'/admin/settings/system-health');
        const uploadCheck=admin.locator('.health-row').filter({hasText:'Document uploads'});
        assert.match(await uploadCheck.innerText(),env.JOURNEY_LOW_LIMITS ?
            /File 128K .*POST 192K .*1 file per request.*128\.0 KiB/ : /File 20M .*POST 8M .*20 files per request.*1,024\.0 KiB/);
        assert.equal(await admin.locator('.health-row .Failed').count(),0);
        await runCases(browser,page,admin,team);
        process.stdout.write(JSON.stringify(results));
    }finally{await browser.close();}
}
main().catch(error=>{console.error(error.stack);process.exitCode=1;});


const cases=[
    ['itr','itr-filing',1140,{salary_amount:'860000',has_business:'yes',has_salary:'yes',turnover:'more_than_20l',business_amount:'2840000',other_income_amount:'25000',business_name:'Kesar Looms',has_capital_gains:'yes',income_over_250k:'yes',type_user:'user',bank_account_type:'savings'}],
    ['gstreg','gst-registration',700,{type_of_property:'leased',constitution_of_business:'proprietorship'}],
    ['return','gst-return-filing',7566,{gst_type:'regular',annual_turnover_range:'upto_35',frequency_of_return:'quarterly',quarter:'q1',financial_year:'2025-26'}],
    ['annual','gst-annual-package',5000,{frequency_of_return:'quarterly',starting_quarter:'q2',financial_year:'2025-2026',monthly_bill_count:'15'}],
    ['company','private-limited-company-registration',14999,{number_of_directors:'8',number_of_shareholders:'8'}],
    ['llp','llp-registration',9999,{number_of_partners:'3',office_ownership:'own'}],
    ['opc','opc-registration',9999,{office_ownership:'consent'}],
    ['firm','partnership-firm-registration',1500,{number_of_partners:'2'}],
    ['nonprofit','section-8-company',14999,{number_of_directors:'3',office_ownership:'own'}],
    ['ngo','ngo-trust-registration',16999,{registration_type:'trust',number_of_directors:'2'}],
    ['fpo','fpo-registration',23499,{membership_mode:'grouped',total_members:'36'}],
    ['msme','msme-udyam-registration',250,{organisation_type:'proprietorship',major_activity:'manufacturing'}],
    ['mark','trademark-registration',6500,{entity_type:'msme',trademark_type:'device_mark',current_usage_status:'already_in_use',date_of_first_use:'2022-05-06'}],
    ['sound','trademark-registration',6500,{entity_type:'llp',trademark_type:'sound_mark',current_usage_status:'proposed'}],
    ['members','fpo-registration',23499,{membership_mode:'individual',number_of_members:'3'}],
    ['nil','gst-return-filing',299,{gst_type:'regular',annual_turnover_range:'nil',frequency_of_return:'monthly',month:'april',financial_year:'2025-26'}],
    ['composition','gst-return-filing',713,{gst_type:'composition',annual_turnover_range:'with_turnover',frequency_of_return:'annual_gstr4',financial_year:'2025-26'}],
];
const names=['Nisha Saini','Kunal Mehra','Diya Patel','Anil Verma','Samir Vyas','Meena Kala','Kiran Yadav','Jatin Soni','Ravi Rao','Pooja Bhat','Neha Mistry','Karan Sharma','Vani Jalan','Asha Jain','Kishan Roy','Anju Jha','Rina Arora'];
function values(tag,changes){
    const number=cases.findIndex(c=>c[0]===tag);
    const name=names[number], [first,last]=name.split(' ');
    const pan='ZZZP'+last[0]+(1001+number)+'X';
    const address=(41+number)+', Sample Lane, Malviya Nagar, Jaipur, Rajasthan 302017';
    const v={
        first_name:first,last_name:last,applicant_name:name,contact_person:name,father_name:'Dev '+last,
        date_of_birth:tag==='itr'?'14081990':'1990-08-14',pan_number:pan,gst_number:'08'+pan+'1ZA',aadhaar_number:'00000000'+(1001+number),
        mobile:String(9000001100+number),email:first.toLowerCase()+'.qa@example.test',address,city:'Jaipur',state:'Rajasthan',district:'Jaipur',pin_code:'302017',
        ifsc_code:'SBIN0001234',bank_account_number:'0000112200'+(1001+number),residential_address:address,business_address:address,
        legal_name_of_business:name,trade_name:'Kesar Looms',firm_name:'Kesar Looms',enterprise_name:'Kesar Looms',
        business_commencement_date:'2021-07-12',nature_of_business_activity:'Cotton textile weaving',nature_of_business:'Textile manufacturing',
        agent_notes:'UAT sample only. Check the client name on all documents.',remarks:'Test data only. Confirm the filing period.',
        proposed_company_name:'Aravali '+tag.toUpperCase()+' Foundation',main_object:'Manufacturing and distribution of handwoven textiles',
        company_object:'Vocational training for rural artisans',authorized_capital:'1000000',paidup_capital:'500000',registered_office_address:address,
        resident_director:'yes',resident_partner:'yes',director_din_available:'no',partner_dpin_available:'no',office_ownership:'rented',
        shareholding_pattern:tag==='company'?'Eight shareholders at 12.5% each':'40%, 30%, 30%',number_of_shareholders:'3',
        principal_place_of_business:address,profit_sharing_ratio:'60:40',primary_activity:'Collective marketing of millet',
        proposed_name:'Aravali Millet Producers',fpo_type:'producer_company',average_land_holding:'3',member_category:'small',
        investment_amount:'455000',annual_turnover:'2870000',number_of_employees:'9',nic_code:'13121',registered_address:address,nationality:'Indian',
        trademark_name:'Kesar Weave QA',trademark_class:'24',...changes
    };
    for(const role of ['partner','member','director','nominee']){
        for(let n=0;n<=8;n++){
            const k=n?role+'_'+n:role;
            const i=(number+Math.max(0,n-1)+(role==='nominee'?1:0))%names.length;
            v[k+'_name']=names[i];v[k+'_mobile']=String(9000001100+i);v[k+'_email']='client'+i+'@example.test';
        }
    }
    return v;
}
async function input(page,key,value){
    const el=page.locator('.agent-form [name="'+key+'"]');
    if(!await el.count() || !await el.first().isVisible() || !await el.first().isEnabled())return false;
    const type=await el.first().evaluate(input=>input.type);
    if(type==='radio')await page.check('.agent-form [name="'+key+'"][value="'+value+'"]');
    else if(type==='select-one')await el.selectOption(value.toLowerCase());
    else await el.fill(value);
    return true;
}
async function sample(doc,key,accept,v,large=false){
    const file={name:key+'.pdf',mimeType:'application/pdf'};
    if(key==='sound_recording'){
        const bytes=Buffer.alloc(16044);
        bytes.write('RIFF');bytes.writeUInt32LE(16036,4);bytes.write('WAVEfmt ',8);bytes.writeUInt32LE(16,16);
        bytes.writeUInt16LE(1,20);bytes.writeUInt16LE(1,22);bytes.writeUInt32LE(8000,24);bytes.writeUInt32LE(16000,28);
        bytes.writeUInt16LE(2,32);bytes.writeUInt16LE(16,34);bytes.write('data',36);bytes.writeUInt32LE(16000,40);
        for(let i=0;i<8000;i++)bytes.writeInt16LE(Math.round(12000*Math.sin(2*Math.PI*(i<4000?440:660)*i/8000)),44+i*2);
        return {name:key+'.wav',mimeType:'audio/wav',buffer:bytes};
    }
    if(accept.includes('.xlsx') && ['return_doc_1','bill_doc_1','profit_loss_statement'].includes(key))
        return {name:key+'.xlsx',mimeType:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',buffer:fs.readFileSync(dir+'/invoices.xlsx')};
    if(key==='broker_statement' && accept.includes('.csv'))return {name:'Broker trades.csv',mimeType:'text/csv',buffer:Buffer.from('Trade Date,Symbol,Sale,Cost\n2025-08-15,SAMPLE,41000,37000\n')};
    if(!accept.includes('.pdf') || key.includes('photo')){
        const png=key.includes('logo')||!accept.includes('.jpg');
        return {name:key+(png?'.png':'.jpg'),mimeType:png?'image/png':'image/jpeg',buffer:fs.readFileSync(dir+(png?'/sample.png':'/sample.jpg'))};
    }
    const position=key.match(/_(\d)$/)?.[1]||1;
    const subject=key.includes('nominee')?v.nominee_name:v['director_'+position+'_name']||v.applicant_name;
    await doc.setContent('<main style="font:18px sans-serif;padding:54px"><h2 style="color:#b33">SAMPLE ONLY · INVALID FOR FILING</h2><h1>'+key.replaceAll('_',' ')+'</h1><p>'+subject+' · '+v.email+'</p><p>'+v.address+'</p><p>Test reference '+v.pan_number+'</p><p>FY 2025–26 · Jaipur</p><hr><p>Fictional data prepared exclusively for workflow testing.</p></main>');
    file.buffer=await doc.pdf({format:'A4'});
    if (large || ['bank_statement','lease_agreement','revised_lease'].includes(key)) {
        const end=file.buffer.lastIndexOf('startxref');
        assert(end>0);
        const padding=Buffer.from(('%'+'SAMPLE '.repeat(100)+'\n').repeat(key==='bank_statement'?3900:env.JOURNEY_LOW_LIMITS?550:1800));
        file.buffer=Buffer.concat([file.buffer.subarray(0,end),padding,file.buffer.subarray(end)]);
    }
    return file;
}

async function runCases(browser,page,admin,team){
    const doc=await browser.newPage();
    const failures=[];
    let partRequests=0;
    page.on('request', request=>{
        const path=new URL(request.url()).pathname;
        if(path.endsWith('/draft/part')) partRequests++;
    });
    for(const [tag,slug,due,changes] of cases){
        if(env.JOURNEY_CASES!=='all'&&!env.JOURNEY_CASES.split(',').includes(tag))continue;
        let stage='catalog';
        console.error(tag,'starting');
        try{
            const v=values(tag,changes);
            const expected={};
            const hashes={};
            await page.setViewportSize({width:['gstreg','mark','firm','nil'].includes(tag)?390:1440,height:910});
            await page.goto(url+'/services?q='+slug);
            await page.locator('.service-tile a[href$="/services/'+slug+'"]').click();
            await page.waitForSelector('.agent-form');
            const before=partRequests;
            assert.equal(await page.getAttribute('.agent-form','data-chunk'),String(chunkBytes));
            if(tag==='gstreg'){
                await page.route('**/draft/part', async route=>route.abort('connectionreset'),{times:1});
            } else if(tag==='firm'){
                await page.route('**/draft/part', async route=>route.fulfill({status:413}),{times:1});
            } else if(tag==='msme'){
                let blocked, attempts=0;
                const interrupt=async route=>{
                    const field=route.request().postDataBuffer().toString('latin1').match(/name="field"\r\n\r\n([^\r]+)/)[1];
                    blocked ??= field;
                    if(field!==blocked || attempts>=3)return route.fallback();
                    attempts++;
                    return route.abort('connectionreset');
                };
                await page.route('**/draft/part',interrupt);
            }
            await page.waitForFunction(()=>document.querySelector('#mobile-payable')?.textContent);
            stage='complete form';
            if(tag==='itr'){
                await page.click('.agent-form .intake-submit>button');
                assert(!await page.locator('dialog').isVisible());
                await page.click('#intake-language');
                await page.click('#intake-language');
            }
            const keys=await page.locator('.agent-form [name]:not([type=hidden]):not([type=file])').evaluateAll(all=>[...new Set(all.map(el=>el.name))]);
            let pauses=0;
            for(const key of keys){
                if(!Object.hasOwn(v,key))continue;
                stage='fill '+key;
                if(await input(page,key,v[key])){
                    if(tag==="itr" && pauses<13){
                        await page.waitForResponse(res=>res.url().endsWith('/draft')&&res.status()===204);
                        pauses++;
                    }
                    expected[key]=key==='date_of_birth'?'1990-08-14':key==='state'&&tag==='itr'?'rajasthan':String(v[key]);
                }
            }
            if(tag==='itr'){
                await page.locator('[data-field=pin_code] .lookup-status').filter({hasText:'Jaipur, Rajasthan'}).waitFor();
                await page.locator('[data-field=ifsc_code] .lookup-status').filter({hasText:'Test Bank (Jaipur)'}).waitFor();
                stage='add second bank';
                await page.click('.add-bank');
                for(const [key,value] of Object.entries({bank_account_number_2:'000123400567',ifsc_code_2:'HDFC0000123',bank_account_type_2:'current',primary_bank:'2'})){
                    assert(await input(page,key,value));
                    expected[key]=value;
                }
                await page.locator('[data-field=ifsc_code_2] .lookup-status').filter({hasText:'Test Bank (Jaipur)'}).waitFor();
                expected.itr_year_1='2025-26';
            }
            if(tag==='gstreg'){
                await input(page,'type_of_property','rented');
                assert(await page.locator('[name="documents[rent_agreement]"]').isEnabled());
                await input(page,'type_of_property','leased');
                assert(await page.locator('[name="documents[rent_agreement]"]').isDisabled());
            }
            if(tag==='return')await page.click('.add-file');
            if(tag==='annual'){
                for(let i=1;i<30;i++)await page.click('.add-file');
            }
            let largeProof=false;
            stage='attach documents';
            const files=page.locator('.agent-form input[type=file]:visible:enabled');
            for(const file of await files.all()){
                const key=(await file.getAttribute('name')).match(/\[([^\]]+)\]/)[1];
                if(tag==='nil')continue;
                if(!await file.evaluate(el=>el.required) && !key.startsWith('bill_doc_') && !['form_16','profit_loss_statement','broker_statement','pan','bank_statement','other_documents','bill_doc_1','bill_doc_2','return_doc_2'].includes(key))continue;
                stage='attach '+key;
                const sampleFile=await sample(doc,key,await file.getAttribute('accept'),v,!largeProof);
                if(sampleFile.buffer.length>chunkBytes)largeProof=true;
                hashes[key]=digest(sampleFile.buffer);
                if(tag==='gstreg' && key==='lease_agreement'){
                    await file.setInputFiles({name:'wrong.txt',mimeType:'text/plain',buffer:Buffer.from('test')});
                    assert(await file.evaluate(el=>!el.checkValidity()));
                    await file.setInputFiles({...sampleFile,buffer:Buffer.concat([sampleFile.buffer,Buffer.alloc(5*1024*1024)])});
                    assert(await file.evaluate(el=>!el.checkValidity()));
                }
                await file.setInputFiles(sampleFile);
                assert(await file.evaluate(el=>el.checkValidity()));
                if(key==='other_documents' && tag==='itr'){
                    const extra=await sample(doc,'donation_receipt','.pdf',v);
                    await file.setInputFiles([sampleFile,extra]);
                    hashes.extra=digest(extra.buffer);
                }
            }
            if(tag==='annual')assert.equal(Object.keys(hashes).filter(key=>key.startsWith('bill_doc_')).length,30);
            if(tag!=='nil')assert(largeProof,'At least one proof should require multiple chunks');
            if(tag==='itr'){
                stage='save and resume';
                await page.waitForResponse(res=>res.url().endsWith('/draft')&&res.status()===204,{timeout:9000});
                await page.waitForFunction(n=>[...document.querySelectorAll('.upload-status')].filter(el=>el.textContent.includes('Uploaded')).length===n,Object.keys(hashes).length-1,{timeout:30000});
                assert(partRequests-before>Object.keys(hashes).length);
                assert.equal(await page.locator('[data-upload-progress] progress').evaluate(bar=>bar.value),100);
                await page.reload();
                await page.selectOption('.intake-resume select',{index:1});
                await page.click('.intake-resume button');
                await page.waitForSelector('.agent-form');
                assert.equal(await page.inputValue('[name=pan_number]'),v.pan_number);
                assert.equal(await page.inputValue('[name=bank_account_number_2]'),expected.bank_account_number_2);
                assert.equal(await page.locator('[type=hidden][data-retained]:enabled').count(),Object.keys(hashes).length-1);
                await page.check('[name=applicant_authorization]');
            }
            if(tag==='msme'){
                stage='retry upload';
                const retry=page.locator('.retry-upload:visible');
                await retry.waitFor({timeout:10000});
                assert.equal(await page.getAttribute('[data-upload-progress]','data-state'),'error');
                await page.click('.agent-form .intake-submit>button');
                assert(!await page.locator('dialog').isVisible());
                await page.unroute('**/draft/part');
                await retry.click();
            }
            if(tag==='gstreg') await page.check('[data-gst-consent] input[value=yes]');
            stage='validate checkout';
            const invalid=await page.locator('.agent-form :invalid').evaluateAll(all=>all.map(el=>el.name+' '+el.validationMessage));
            assert.deepEqual(invalid,[]);
            assert.equal(Number(await page.textContent('#calc-deduct')),due);
            const submit=page.locator('.agent-form .intake-submit>button');
            assert.equal(await submit.textContent(),'Submit & Pay ₹'+due.toFixed(2));
            assert.equal(await page.locator('.agent-review').count(),0);
            const overall=page.locator('[data-upload-progress]');
            const totalFiles=Object.keys(hashes).length;
            if(totalFiles){
                await page.waitForSelector('[data-upload-progress][data-state=complete]',{timeout:30000});
                assert(partRequests>before);
                assert.equal(await overall.getAttribute('data-state'),'complete');
                assert.equal(await overall.locator('progress').evaluate(bar=>bar.value),100);
                assert((await overall.innerText()).includes(totalFiles+'/'+totalFiles));
            } else assert(await overall.isHidden());
            assert(await page.locator('.agent-form').evaluate(form=>![...new FormData(form).values()].some(v=>v instanceof File)));
            stage='submit and pay';
            await submit.click();
            const payment=page.locator('#simulated-payment');
            await payment.waitFor();
            const [,order,amount]=(await payment.textContent()).match(/order_sim_(\d+) (\d+)/);
            assert.equal(Number(amount),due*100);
            if(tag==='nil'){
                stage='cancel checkout';
                await page.click('#dismiss-payment');
                await page.waitForURL('**/payment/result**');
                stage='retry payment';
                await page.goto(url+'/agent/applications/'+order);
                await page.locator('form[action$="/retry-payment"] button').click();
                await payment.waitFor();
                assert.equal(await payment.textContent(),'order_sim_'+order+'_retry '+amount);
            }
            stage='pay';
            const confirmed=page.waitForResponse(res=>res.url().endsWith('/payment/success'));
            await payment.click();
            const receipt=await confirmed;
            assert.equal(receipt.status(),302);
            await page.waitForURL('**/payment/result**');
            console.error(tag,'paid',amount,'paise',Object.keys(hashes).length,'documents',order);
            stage='assign';
            const tab=['itr-filing','gst-registration','gst-return-filing'].includes(slug)?slug:'other';
            await admin.goto(url+'/admin/applications?type='+tab);
            const assign=admin.locator('select.assign-team-select[data-app-id="'+order+'"]');
            await assign.waitFor();
            const assigned=admin.waitForResponse(r=>r.url().includes('/applications/'+order+'/assign'));
            await assign.selectOption(env.JOURNEY_OPERATOR);
            assert.equal((await assigned).status(),200);
            stage='open reviewer case';
            await team.goto(url+'/team/dashboard');
            await team.locator('a[href$="/applications/'+order+'"]').first().click();
            const panel=team.locator('details').filter({hasText:'Summary PDF'});
            if(!await panel.locator('a[href$="/zip"]').isVisible())await panel.locator('summary').click();
            if(tag==='gstreg'){
                stage='reviewer requests replacement';
                const reason='Please replace the cropped last page.';
                const lease=panel.locator('div.border-top').filter({hasText:/Lease agreement/i});
                await lease.locator('input[name=reason]').fill(reason);
                await Promise.all([team.waitForEvent('load'),lease.locator('button[value=request]').click()]);
                stage='replace file';
                await page.goto(url+'/agent/applications/'+order);
                await page.getByText(reason).first().waitFor();
                const replacement=await sample(doc,'revised_lease','.pdf',v);
                await page.locator('details input[name=replacement]').setInputFiles(replacement);
                await Promise.all([page.waitForEvent('load'),page.locator('details button[value=replace]').click()]);
                hashes.lease_agreement=digest(replacement.buffer);
                await team.reload();
                if(!await panel.locator('a[href$="/zip"]').isVisible())await panel.locator('summary').click();
                await panel.getByText(/Replaced by #/).waitFor();
            }
            if(tag==='itr'){
                stage='verify proof';
                await Promise.all([team.waitForEvent('load'),panel.locator('button[value=verify]').first().click()]);
                if(!await panel.locator('a[href$="/zip"]').isVisible())await panel.locator('summary').click();
                await panel.getByText('Verified',{exact:true}).waitFor();
            }
            stage='reviewer download';
            const downloading=team.waitForEvent('download');
            await panel.locator('a[href$="/zip"]').click();
            const download=await downloading;
            await download.saveAs(dir+'/'+order+'.zip');
            stage='complete';
            for(const status of ['IN_PROGRESS','COMPLETED']){
                await Promise.all([team.waitForEvent('load'),team.click('button[name=status][value='+status+']')]);
            }
            await page.goto(url+'/agent/applications/'+order);
            assert.match(await page.locator('body').innerText(),/completed/i);
            if(['itr','gstreg','return','annual','msme'].includes(tag)){
                stage='returning customer';
                await page.goto(url+'/services/'+slug);
                const reuse=page.locator('[data-client-url]');
                const dialogs=[];
                page.on('dialog',record);
                function record(dialog){dialogs.push(dialog.message());}
                const checkMatch=async (key,value,matched)=>{
                    const result=page.waitForResponse(res=>res.request().method()==='POST'
                        && res.url().endsWith('/client-match'));
                    await input(page,key,value);
                    assert.deepEqual(await (await result).json(),{matched});
                };
                await input(page,'pan_number',v.pan_number);
                if(['return','annual'].includes(tag)){
                    await input(page,'mobile',v.mobile);
                    assert(await reuse.isHidden());
                    await checkMatch('gst_number',v.gst_number.slice(0,-1)+'9',false);
                    assert(await reuse.isHidden());
                    await checkMatch('gst_number',v.gst_number,true);
                }else{
                    await checkMatch('mobile','9000001234',false);
                    assert(await reuse.isHidden());
                    await checkMatch('mobile',v.mobile,true);
                }
                await reuse.waitFor({state:'visible'});
                assert.equal(await page.inputValue('[name=email]'),'');
                await reuse.click();
                await page.waitForFunction(email=>document.querySelector('[name=email]').value===email,v.email);
                assert.deepEqual(dialogs,[]);
                if(tag==='itr'){
                    assert.equal(await page.inputValue('[name=first_name]'),v.first_name);
                    assert.equal(await page.inputValue('[name=bank_account_number_2]'),expected.bank_account_number_2);
                    assert(await page.isChecked('[name=primary_bank][value="2"]'));
                    await page.waitForSelector('#identity-proofs input[data-key=pan]');
                    assert.equal(await page.locator('#identity-proofs input:checked').count(),0);
                    await page.check('#identity-proofs input[data-key=pan]');
                    assert(await page.locator('[name=reuse_consent]').evaluate(el=>el.required&&!el.checked));
                }
                await input(page,'mobile','9000001234');
                assert(await reuse.isHidden());
                assert.equal(await page.locator('#identity-proofs input').count(),0);
                await input(page,'email','manual@example.test');
                await input(page,'mobile',v.mobile);
                await reuse.click();
                await page.waitForFunction(email=>document.querySelector('[name=email]').value===email,v.email);
                assert.equal(dialogs.length,1);
                page.off('dialog',record);
            }
            console.error(tag,'COMPLETED',partRequests-before,'upload requests');
            results.push({id:Number(order),slug,paise:due*100,expected,hashes:Object.values(hashes)});
        }catch(error){
            failures.push(tag+' '+stage);
            const current=stage==='assign'?admin:['complete','reviewer download','open reviewer case'].includes(stage)?team:page;
            console.error(await current.locator('.upload-status:not(:empty)').allTextContents().catch(()=>[]));
            console.error(tag,stage,current.url(),error.message.slice(0,400),await current.locator('.alert-danger,.error').allTextContents().catch(()=>[]));
            await current.screenshot({path:dir+'/'+tag+'.png'}).catch(()=>{});
        }
    }
    assert.deepEqual(failures,[]);
    assert.deepEqual(errors,[]);
}

async function checkTools(page) {
    await page.goto(url+'/services?type=tool');
    for (const tool of ['balance-sheet','project-report']) {
        const link=page.locator('.service-tile a[href$="/services/'+tool+'"]');
        const result=await page.request.get(await link.getAttribute('href'), {
            maxRedirects: 0, headers: {'x-journey':env.JOURNEY_TOKEN}
        });
        assert.equal(result.status(),302);
        const target=new URL(result.headers().location);
        assert.equal(target.origin,'https://easytax.live');
        assert.equal(target.searchParams.get('tool'),tool);
        assert.equal(target.searchParams.get('price'),'500');
        assert.equal(target.searchParams.get('agent_email'),'agent.'+env.JOURNEY_RUN+'@example.test');
        assert.match(target.searchParams.get('sig'),/^[a-f0-9]{64}$/);
        console.error('handoff',tool);
    }
}

async function runCatalogue(browser,first) {
    const doc=await browser.newPage();
    const forms=cases.slice(0,13).map(([tag,slug,due,changes])=>({slug,tag,due,fields:values(tag,changes),review:false}));
    for(const [key,{review,answers}] of Object.entries(JSON.parse(env.JOURNEY_FORMS))) {
        const special={
            'copyright-filing':{category:'ordinary'}, 'design-protection':{applicant:'eligible',class_count:1},
            'food-licence':{food_category:'service'},'shop-act':{shop_timing:'regular',employee_count:5},
            'sole-proprietorship':{shop_scope:'none'}, 'huf-setup':{has_pan:'no',pan_mode:'deed'},
            'roc-compliance':{entity:'single',capital:100000},'xbrl-filing':{status:'current',capital:100000}
        };
        forms.push({slug:'catalog-'+key,tag:key,review,fields:{
            applicant_name:'Sample Textile Works',contact_person:'Nisha Saini',email:'qa@example.test',
            contact_phone:'+919900000000',tan:'ABCD12345E',pan_number:'ABCDE1234F',gstin:'08ABCDE1234F1Z5',
            ifsc_code:'SBIN0001234',account_number:'0012345678',address:'41 Sample Road Jaipur',
            deduction_total:100,challan_total:100,...answers,...special[key]
        }});
    }
    const failures=[];
    let page=first;
    for(const [index,{slug,tag,due,review,fields}] of forms.entries()) {
        if(index && index%12===0) page=await session(browser,'agent'+(1+index/12),'/services');
        if(env.JOURNEY_CASES!=='all'&&!env.JOURNEY_CASES.split(',').includes(tag))continue;
        let stage='open';
        try {
            await page.setViewportSize({width:index%2?390:1440,height:910});
            await page.goto(url+'/services/'+slug);
            const form=page.locator('.agent-form');
            await form.waitFor();
            if (slug.startsWith('catalog-')) {
                stage='reject malformed input before upload';
                const accepted=[];
                for (const [name,bad] of Object.entries({branch_count:'-1',contact_phone:'invalid',account_number:'abc',pan_number:'bad',ifsc_code:'bad',tan:'bad',gstin:'bad'})) {
                    const field=form.locator('[name="'+name+'"]');
                    if(!await field.count() || !await field.isVisible())continue;
                    await field.fill(bad);
                    if(await field.evaluate(el=>el.checkValidity()))accepted.push(name);
                    await field.fill('');
                }
                assert.deepEqual(accepted,[]);
            }
            const keys=await form.locator('[name]:not([type=hidden]):not([type=file])').evaluateAll(all=>[...new Set(all.map(el=>el.name))]);
            for(const key of keys) {
                stage='fill '+key;
                if(Object.hasOwn(fields,key)) {
                    await input(page,key,String(fields[key]));
                } else if(slug.startsWith('catalog-')) {
                    const el=form.locator('[name="'+key+'"]').first();
                    if(!await el.isVisible() || !await el.isEnabled())continue;
                    const type=await el.evaluate(e=>e.type);
                    if(type==='radio')await el.check();
                    else if(type==='select-one')await el.selectOption({index:1});
                    else if(type==='number')await el.fill(review?'2000000':'2');
                    else if(type==='date')await el.fill('2026-01-10');
                    else if(['text','textarea'].includes(type))await el.fill('Sample');
                }
            }
            if(tag==='itr')await page.check('[name=applicant_authorization]');
            if(tag==='gstreg')await page.check('[data-gst-consent] input[value=yes]');
            let files=0;
            for(const file of await form.locator('input[type=file]:visible:enabled').all()){
                const key=(await file.getAttribute('name')).match(/\[([^\]]+)\]/)[1];
                if(!slug.startsWith('catalog-') && !await file.evaluate(el=>el.required) && !['form_16','bill_doc_1','return_doc_1','pan','bank_statement'].includes(key))continue;
                stage='attach '+key;
                await file.setInputFiles(await sample(doc,key,await file.getAttribute('accept'),fields));
                files++;
            }
            stage='validation';
            assert.deepEqual(await form.locator(':invalid').evaluateAll(all=>all.map(el=>el.name+' '+el.validationMessage)),[]);
            if(files)await page.waitForSelector('[data-upload-progress][data-state=complete]',{timeout:20000});
            if (['catalog-iec-application','catalog-ngo-audit'].includes(slug)) {
                stage='resume with documents';
                const savedDraft=page.waitForResponse(res=>res.url().endsWith('/draft')&&res.status()===204);
                await form.locator('[name=contact_person]').fill('Draft Client');
                await savedDraft;
                await page.reload();
                await page.selectOption('.intake-resume select',{index:1});
                await Promise.all([page.waitForNavigation(),page.click('.intake-resume button')]);
                assert.equal(await form.locator('[name=contact_person]').inputValue(),'Draft Client');
                assert.equal(await form.locator('[type=hidden][data-retained]:enabled').count(),files);
            }
            stage='checkout';
            const submit=form.locator('.intake-submit>button');
            await form.locator('.intake-submit>button:enabled').waitFor();
            const paise=review?0:Math.round(Number(await page.textContent('#mobile-payable'))*100);
            if(due)assert.equal(paise,due*100);
            if(!review)assert(paise>0);
            const saved=await form.evaluate(el=>{
                const data=new FormData(el);
                return Object.fromEntries(['applicant_name','contact_person','contact_phone','pan_number','firm_name','first_name','mobile','account_number','gstin','tan','email'].filter(k=>data.get(k)).map(k=>[k,data.get(k)]));
            });
            stage='apply';
            await submit.click();
            if(review)await page.waitForURL('**/agent/specialist-reviews');
            else {
                const payment=page.locator('#simulated-payment');
                await payment.waitFor();
                assert.equal(Number((await payment.textContent()).split(' ')[1]),paise);
                stage='simulate payment';
                await payment.click();
                await page.waitForURL('**/payment/result**');
            }
            console.error('submitted',slug,paise,files);
            results.push({slug,paise,files,review,values:saved});
        } catch(error) {
            const warning=await page.locator('.alert-danger, .text-danger:visible, [role=alert], .invalid-feedback:visible').allTextContents().catch(()=>[]);
            const message=[slug,stage,error.message.slice(0,260),warning.join(' ').slice(0,240)].join(' ');
            console.error('FAILED',message);
            failures.push(message);
        }
    }
    assert.deepEqual(failures,[]);
    assert.deepEqual(errors,[]);
}
