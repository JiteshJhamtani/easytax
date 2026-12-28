const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

async function checkCatalogue() {
    const pages = JSON.parse(fs.readFileSync(0, 'utf8'));
    const root = path.resolve('public');
    const browser = await chromium.launch({executablePath: process.env.AGENT_BROWSER_PATH});
    try {
        const page = await browser.newPage({viewport: {width: 1440, height: 960}});
        page.setDefaultTimeout(4000);
        const errors = [];
        let navigations = 0;
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.pathname === '/services') {
                if (request.isNavigationRequest()) {
                    navigations++;
                    return route.fulfill({contentType: 'text/html', body: pages.index});
                }
                assert.equal(request.headers()['x-service-results'], '1');
                const query = decodeURIComponent(url.search.slice(1));
                if (query === 'q=offline') return route.abort();
                if (query === 'q=slow') {
                    await new Promise(resolve => setTimeout(resolve, 550));
                    return route.fulfill({contentType: 'text/html', body: pages['']});
                }
                if (!(query in pages)) {
                    errors.push('Unexpected query ' + query);
                    return route.abort();
                }
                return route.fulfill({contentType: 'text/html', body: pages[query]});
            }
            const file = path.resolve(root, '.' + url.pathname);
            if (file.startsWith(root + path.sep) && /\.(js|css|woff2?|png|svg)$/.test(file) && fs.existsSync(file)) {
                return route.fulfill({path:file});
            }
            return route.abort();
        });
        await page.goto(pages.url);
        const input = page.locator('#service-search input[name=q]');
        const results = page.locator('#service-results');
        const waitForQuery = query => page.waitForURL(url => decodeURIComponent(url.search.slice(1)) === query);
        const snapshot = async name => {
            if (process.env.JOURNEY_DIR) await page.screenshot({path:path.join(process.env.JOURNEY_DIR, name + '.png')});
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
        };
        await page.evaluate(() => document.fonts.ready);
        await snapshot('services-desktop');
        assert.equal(await page.locator('#service-search button, #service-search a').count(), 0);
        await page.locator('.catalogue-shortcuts summary').click();
        await page.locator('.catalogue-menu').waitFor();
        await page.keyboard.press('/');
        assert.ok(await page.locator('.catalogue-menu').isHidden());
        assert.ok(await input.evaluate(el => el === document.activeElement));
        await input.fill('slow');
        await page.waitForRequest('**/services?q=slow');
        await input.fill('food');
        await waitForQuery('q=food');
        await page.waitForTimeout(450);
        assert.match(await results.innerText(), /Register a food business/);
        assert.ok(await input.evaluate(el => el === document.activeElement));
        await page.locator('.catalogue-categories label').filter({hasText: 'GST'}).click();
        await results.getByText('No matching services').waitFor();
        await input.fill('');
        await waitForQuery('category=gst');
        await page.locator('.catalogue-categories label').filter({hasText: 'All'}).click();
        await waitForQuery('');
        await page.selectOption('[name=type]', 'quote');
        await waitForQuery('type=quote');
        assert.ok(await page.locator('[name=fee]').isDisabled());
        await results.locator('a[rel=next]').click();
        await waitForQuery('type=quote&page=2');
        assert.equal(await results.locator('article').count(), 4);
        await page.goBack();
        await results.getByText('Request a quote').nth(11).waitFor();
        await page.selectOption('[name=type]', '');
        await waitForQuery('');
        await page.selectOption('[name=fee]', 'mid');
        await waitForQuery('fee=mid');
        await page.selectOption('[name=sort]', 'lowest');
        await waitForQuery('fee=mid&sort=lowest');
        await page.selectOption('[name=sort]', '');
        await waitForQuery('fee=mid');
        await page.selectOption('[name=fee]', '');
        await waitForQuery('');
        await page.setViewportSize({width:375,height:820});
        await page.waitForFunction(() => document.getElementById('main').getBoundingClientRect().left === 0);
        await snapshot('services-mobile');
        await input.fill('offline');
        await page.locator('#service-error').waitFor();
        await input.fill('दुकान');
        await waitForQuery('q=दुकान');
        assert.ok(await page.locator('#service-error').isHidden());
        assert.equal(await results.locator('a[href$="/catalog-shop-act"]').count(), 1);
        await input.press('Escape');
        await waitForQuery('');
        assert.equal(navigations, 1);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
}
checkCatalogue().catch(error => {console.error(error); process.exitCode = 1;});
