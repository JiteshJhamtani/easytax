const {chromium} = require('playwright');
const assert = require('node:assert/strict');

async function deploy() {
    const {APP_URL, AGENT_BROWSER_PATH, JOURNEY_EMAIL, JOURNEY_SECRET} = process.env;
    const browser = await chromium.launch({executablePath: AGENT_BROWSER_PATH});
    const page = await browser.newPage({viewport:{width:390,height:840}});
    page.setDefaultTimeout(6000);
    await page.route('**/*', route => new URL(route.request().url()).origin === APP_URL
        ? route.continue() : route.abort());
    const update = APP_URL + '/update.php';
    try {
        await page.goto(update);
        await page.fill('#email', JOURNEY_EMAIL);
        await page.fill('#password', JOURNEY_SECRET);
        await page.click('#submitBtn');
        await page.waitForURL(update);
        const form = page.getByRole('button', {name:'Run service update'});
        await form.waitFor();
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
        const before = await page.locator('dd').allTextContents();
        assert.equal(before[0], 'et_web_release');
        assert.ok(['0', '3'].includes(before[1]));
        assert.ok(['0', '35'].includes(before[2]));
        const withoutToken = await page.request.post(update, {form:{apply:'services'}});
        assert.equal(withoutToken.status(),419);
        await page.goto(update + '?apply=services');
        assert.deepEqual(await page.locator('dd').allTextContents(),before);
        for (let pass=0; pass<2; pass++) {
            await form.click();
            await page.getByText('Update complete.').waitFor();
            assert.deepEqual(await page.locator('dd').allTextContents(),['et_web_release','0','0','50']);
            await page.goto(update);
        }
        console.log('Verified update and retry from',before);
    } catch (error) {
        console.error(page.url(),(await page.locator('body').innerText()).slice(0,380));
        throw error;
    } finally {
        await browser.close();
    }
}
deploy().catch(error => {console.error(error.message); process.exitCode=1;});
