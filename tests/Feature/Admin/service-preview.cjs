const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

async function checkPreview() {
    const pages = JSON.parse(fs.readFileSync(0, 'utf8'));
    const root = path.resolve('public');
    const browser = await chromium.launch({executablePath: process.env.AGENT_BROWSER_PATH});
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(4000);
        const errors = [];
        const requests = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            const key = url.pathname.split('/').pop();
            if (pages[key]) return route.fulfill({contentType: 'text/html', body: pages[key]});
            if (key === 'draft') return route.fulfill({status:204});
            if (key === 'quote') {
                const {answers, version} = request.postDataJSON();
                requests.push(answers);
                if (answers.applicant || answers.shop_scope) {
                    const government = answers.applicant ? (answers.applicant === 'eligible' ? 100000 : 400000) : 0;
                    const fee = answers.applicant ? 699900 : 99900;
                    return route.fulfill({json:{version:Number(version), key:answers.work, reason:'Selected package', fee,
                        commission:5000, government, portal_tax:0, charge_label:government ? 'Filing' : 'No filing charge for this scope', total:fee+government, payable:fee+government-5000}});
                }
                if (answers.existing === 'yes') return route.fulfill({status:422, json:{message:'A specialist must confirm the scope and fee.', review_available:true}});
                const fee = answers.request === 'export' ? 599900 : 99900;
                return route.fulfill({json:{version: Number(version), key:answers.request, reason:answers.request === 'export' ? 'Exporter setup with LUT support' : 'New IEC', fee, commission:5000, government:50000, portal_tax:0, charge_label:'New IEC application', total:fee+50000, payable:fee+45000}});
            }
            if (key === 'estimate') {
                const {answers} = request.postDataJSON();
                requests.push(answers);
                const fee = {application:999, port:2499, export:5999}[answers.request] ?? (Number(answers.payees) > 25 ? 2499 : 999);
                return route.fulfill({json:{fee, status:'estimate', reason:'Sample estimate'}});
            }
            const file = path.resolve(root, '.' + url.pathname);
            if (file.startsWith(root + path.sep) && /\.(js|css|woff2?|png|svg)$/.test(file) && fs.existsSync(file)) {
                return route.fulfill({path:file});
            }
            return route.abort();
        });
        if (pages['catalog-iec-application'] || pages['catalog-ngo-audit']) {
            const specialist = !!pages['catalog-ngo-audit'];
            for (const [slug, html] of Object.entries(pages)) {
                const url = specialist ? html.match(/action="([^"]+)\/apply"/)[1] : html.match(/id="rate-info" data-url="([^"]+)\/quote"/)[1];
                await page.goto(url);
                if (!specialist) await page.locator('input[name=rate_key]').waitFor({state:'attached'});
                const button = page.locator('.intake-submit button');
                assert.equal(await button.isDisabled(), !specialist, slug);
                const toggle = page.locator('#intake-language');
                const original = await page.locator('.intake').textContent();
                await toggle.click();
                assert.equal(await page.locator('.intake').getAttribute('lang'), 'hi', slug);
                const english = await page.locator('.intake').evaluate(form => {
                    const walker = document.createTreeWalker(form, NodeFilter.SHOW_TEXT);
                    const labels = [...form.querySelectorAll('[placeholder]')].map(input => input.placeholder);
                    while (walker.nextNode()) {
                        if (!walker.currentNode.parentElement.closest('script,style,#intake-language,.gm-card__label,.gm-track-area,.gm-chips,.gm-hint')) {
                            labels.push(walker.currentNode.textContent.trim());
                        }
                    }
                    return [...new Set(labels.filter(label => /[a-z]{2,}/.test(label) && !/[\u0900-\u097F]/.test(label) && label !== 'name@example.com'))];
                });
                assert.deepEqual(english, [], slug + ' ' + english.join(', '));
                await toggle.click();
                assert.equal(await page.locator('.intake').textContent(), original, slug);
                if (slug === 'catalog-iec-application') {
                    assert.deepEqual(await page.evaluate(() => [
                        hindiLabel('1–25 payees'), hindiLabel('101 or more payees'),
                        hindiLabel('2 × New IEC application'), hindiLabel('Contact person is required.'),
                    ]), ['1 से 25 तक भुगतान प्राप्तकर्ता', '101 या अधिक भुगतान प्राप्तकर्ता', '2 × नए IEC का आवेदन', 'संपर्क व्यक्ति भरना ज़रूरी है।']);
                    await toggle.click();
                    await page.reload();
                    assert.equal(await page.locator('.intake').getAttribute('lang'), 'hi');
                    assert.match(await page.locator('input[type=file]').first().getAttribute('aria-label'), /[\u0900-\u097F]/);
                    await page.fill('[name=applicant_name]', 'Sample client');
                    await page.locator('label[for=existing_no]').click();
                    await page.locator('label[for=request_export]').click();
                    await page.locator('#mobile-payable').getByText('6449.00').waitFor();
                    const status = page.locator('[data-rate-status]');
                    assert.match(await status.textContent(), /एक बार भुगतान करें ₹6449.00/);
                    assert.equal(await page.locator('#calc-total').textContent(), '6499.00');
                    assert(await page.locator('#calc-government').isHidden());
                    assert(await page.getByText('कुल शुल्क में क्या शामिल है?').isVisible());
                    await page.locator('#included-fees summary').click();
                    assert(await page.locator('#calc-government').isVisible());
                    assert.equal(await page.locator('#calc-government').textContent(), '500.00');
                    assert(await page.locator('#portal-tax-row').isHidden());
                    assert.match(await page.locator('#charge-label').textContent(), /आवेदन/);
                    await toggle.click();
                    assert.equal(await status.textContent(), 'Exporter setup with LUT support · Pay once ₹6449.00');
                    assert.equal(await page.inputValue('[name=applicant_name]'), 'Sample client');
                    assert.equal(await page.inputValue('[name=rate_payable]'), '644900');
                    assert.equal(requests.length, 1);
                    assert(await button.isEnabled());
                    assert(await page.locator('[name=gstin]').isVisible());
                    await page.locator('label[for=request_application]').click();
                    assert(await button.isDisabled());
                    await page.locator('#mobile-payable').getByText('1449.00').waitFor();
                    assert(await page.locator('[name=gstin]').isDisabled());
                    assert(await page.locator('#calc-government').isHidden());
                    assert.equal(await page.locator('#calc-total').textContent(), '1499.00');
                    await page.locator('label[for=existing_yes]').click();
                    await page.getByText('A specialist must confirm the scope and fee.').waitFor();
                    await toggle.click();
                    assert.match(await status.textContent(), /विशेषज्ञ/);
                    assert(await page.locator('#included-fees').isHidden());
                    assert(await button.isEnabled());
                    assert.equal(await page.inputValue('[name=rate_key]'), '__specialist_request');
                    assert(await button.getByText('शुल्क का प्रस्ताव माँगें').isVisible());
                    await toggle.click();
                    assert(await button.getByText('Request a quote').isVisible());
                    await page.locator('label[for=existing_no]').click();
                    await page.locator('#mobile-payable').getByText('1449.00').waitFor();
                    assert(await button.getByText('Submit & Pay').isVisible());
                    assert(requests.filter(answers => answers.request).every(answers => Object.keys(answers).sort().join(',') === 'existing,request'));
                }
                if (slug === 'catalog-design-protection') {
                    await page.locator('label[for=work_response]').click();
                    await page.locator('label[for=applicant_eligible]').click();
                    await page.fill('[name=class_count]', '1');
                    await page.locator('#calc-total').getByText('7999.00').waitFor();
                    const beforeDetails = requests.length;
                    await page.locator('#included-fees summary').click();
                    await page.locator('#calc-government').getByText('1000.00').waitFor();
                    assert.equal(requests.length, beforeDetails);
                    assert.equal(await page.inputValue('[name=rate_payable]'), '794900');
                    await page.locator('label[for=applicant_other]').click();
                    assert(await button.isDisabled());
                    await page.locator('#calc-deduct').getByText('10949.00').waitFor();
                    assert.equal(await page.inputValue('[name=rate_payable]'), '1094900');
                }
                if (slug === 'catalog-sole-proprietorship') {
                    await page.locator('label[for=work_setup]').click();
                    await page.locator('label[for=shop_scope_none]').click();
                    await page.locator('#mobile-payable').getByText('949.00').waitFor();
                    assert.equal(await page.locator('#calc-total').textContent(), '999.00');
                    assert.equal(await page.locator('#calc-comm').textContent(), '50.00');
                    assert(await page.locator('#included-fees').isHidden());
                    assert.doesNotMatch(await page.locator('#fee-summary').innerText(), /Government|portal|filing charges|Professional fee/i);
                    assert.equal(await page.locator('[data-rate-status]').textContent(), 'Selected package · Pay once ₹949.00');
                    assert(await page.locator('[name=employee_count]').isDisabled());
                    await page.locator('label[for=shop_scope_regular]').click();
                    assert(await button.isDisabled());
                    assert(await page.locator('[name=employee_count]').isEnabled());
                }
                if (specialist) assert.equal(requests.length, 0);
                assert.deepEqual(errors, [], slug + ' ' + errors.join(','));
            }
            return;
        }
        const first = pages['iec-application'].match(/data-estimate="([^"]+)\/estimate"/)[1];
        await page.goto(first);
        const field = name => page.locator('[data-preview="' + name + '"]').locator('input,select');
        const fee = text => page.locator('#preview-fee').getByText(text, {exact:true}).waitFor();
        assert.equal(await page.locator('#preview-switch option').count(), 35);
        await page.locator('.rate-editor summary').click();
        assert.equal(await page.locator('.rate-editor fieldset').count(), 4);
        await field('applicant_name').fill('Test applicant');
        await field('bank_proof').setInputFiles({name:'sample.pdf', mimeType:'application/pdf', buffer: Buffer.from('test')});
        await field('existing').selectOption('no');
        await field('request').selectOption('export');
        await fee('₹5,999');
        assert(await field('gstin').isVisible());
        assert(await field('port_details').isVisible());
        await field('request').selectOption('application');
        await fee('₹999');
        assert(await field('gstin').isDisabled());
        assert(await field('port_details').isHidden());
        assert(requests.every(data => Object.keys(data).every(key => ['request','existing'].includes(key))));
        for (const width of [375,768,1024,1440]) {
            await page.setViewportSize({width, height:850});
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Overflow at '+width);
        }
        await page.selectOption('#preview-switch', first.replace('iec-application','tds-statements'));
        await field('payees').fill('26');
        await fee('₹2,499');
        await field('payees').fill('25');
        await fee('₹999');
        await page.selectOption('#preview-switch', first.replace('iec-application','section-8-closure'));
        await fee('Review required');
        for (const slug of Object.keys(pages)) {
            await page.goto(first.replace('iec-application', slug));
            const language = page.locator('#preview-fields > select');
            await language.selectOption('hi');
            const untranslated = await page.locator('#preview-fields h3,#preview-fields h4,#preview-fields p,#preview-fields label > span,#preview-fields label option,.preview-amount > *').evaluateAll(elements =>
                elements.map(el => el.textContent.trim()).filter(text => /[a-z]{2,}/.test(text) && !/[\u0900-\u097F]/.test(text))
            );
            assert.deepEqual(untranslated, [], slug + ' ' + untranslated.join(', '));
            if (slug === 'section-8-closure') {
                await fee('समीक्षा ज़रूरी है');
                await language.selectOption('en');
                await fee('Review required');
            }
        }
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
}

checkPreview().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
