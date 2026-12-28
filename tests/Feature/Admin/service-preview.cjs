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
                if (answers.existing === 'yes') return route.fulfill({status:422, json:{message:'Specialist required'}});
                const fee = answers.request === 'export' ? 599900 : 99900;
                return route.fulfill({json:{version: Number(version), key:answers.request, reason:'Test', fee, commission:5000, payable:fee-5000}});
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
        if (pages['catalog-iec-application']) {
            for (const [slug, html] of Object.entries(pages)) {
                const url = html.match(/id="rate-info" data-url="([^"]+)\/quote"/)[1];
                await page.goto(url);
                await page.locator('input[name=rate_key]').waitFor({state:'attached'});
                const button = page.locator('.intake-submit button');
                assert(await button.isDisabled(), slug);
                if (slug === 'catalog-iec-application') {
                    await page.fill('[name=applicant_name]', 'Sample client');
                    await page.locator('label[for=existing_no]').click();
                    await page.locator('label[for=request_export]').click();
                    await page.locator('#mobile-payable').getByText('5949.00').waitFor();
                    assert(await button.isEnabled());
                    assert(await page.locator('[name=gstin]').isVisible());
                    await page.locator('label[for=request_application]').click();
                    assert(await button.isDisabled());
                    await page.locator('#mobile-payable').getByText('949.00').waitFor();
                    assert(await page.locator('[name=gstin]').isDisabled());
                    await page.locator('label[for=existing_yes]').click();
                    await page.getByText('Specialist required').waitFor();
                    assert(await button.isDisabled());
                    assert(requests.every(answers => Object.keys(answers).sort().join(',') === 'existing,request'));
                }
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
        assert.equal(await page.locator('.rate-editor fieldset').count(), 3);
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
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
}

checkPreview().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
