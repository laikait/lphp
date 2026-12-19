// Run from the repository root. Update baselines explicitly and review the PNGs before committing.
import { chromium, webkit, devices } from '../editor/node_modules/playwright/index.mjs';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { studioFixture } from './browser-fixture.mjs';
import assert from 'node:assert/strict';

const update = process.argv.includes('--update');
const mobile = process.argv.includes('--iphone');
const folder = 'tools/studio/screenshots';
const failures = [];
async function snapshot(page, name) {
    // Playwright injects this into shadow roots too. The preview sets an inline
    // system-ui shorthand, so it cannot inherit the document's capture font.
    const png = await page.screenshot({
        animations: 'disabled',
        caret: 'hide',
        style: ':root,body,button,select,input,textarea,[style*="system-ui"] {font-family:Arial,sans-serif!important}',
    });
    const path = folder + '/' + name + '.png';
    if (
        update ||
        (process.argv.includes('--update-config') && name.includes('-Config-manager-')) ||
        (process.argv.includes('--update-templates') && name.includes('-Templates-'))
    ) {
        mkdirSync(folder, { recursive: true });
        writeFileSync(path, png);
        return;
    }
    const expected = readFileSync(path);
    if (expected.equals(png)) return;
    // Decode in Chromium, so the check needs no additional image library.
    const difference = await page.evaluate(
        async (images) => {
            const [before, after] = await Promise.all(
                images.map(async (encoded) => {
                    const image = new Image();
                    image.src = 'data:image/png;base64,' + encoded;
                    await image.decode();
                    const canvas = document.createElement('canvas');
                    canvas.width = image.width;
                    canvas.height = image.height;
                    const context = canvas.getContext('2d');
                    context.drawImage(image, 0, 0);
                    return context.getImageData(0, 0, image.width, image.height);
                })
            );
            if (before.width !== after.width || before.height !== after.height) return 1;
            let changes = 0;
            for (let i = 0; i < before.data.length; i += 4) {
                if (
                    Math.abs(before.data[i] - after.data[i]) +
                        Math.abs(before.data[i + 1] - after.data[i + 1]) +
                        Math.abs(before.data[i + 2] - after.data[i + 2]) >
                    100
                )
                    changes++;
            }
            return changes / (before.width * before.height);
        },
        [expected, png].map((image) => image.toString('base64'))
    );
    if (difference > 0.012) {
        const output = process.env.STUDIO_DIFF_DIR || 'tools/studio/node_modules/.visual-diffs';
        mkdirSync(output, { recursive: true });
        writeFileSync(output + '/' + name + '.png', png);
        failures.push(name + ' changed ' + (100 * difference).toFixed(2) + '% · ' + output);
    }
}

async function audit(page) {
    await page.keyboard.press('Tab');
    assert(await page.locator('.skipLink').evaluate((el) => document.activeElement === el));
    await page.keyboard.press('Enter');
    assert(await page.locator('#title').evaluate((el) => document.activeElement === el));
    await page.keyboard.press('Control+k');
    await page.locator('#find').fill('Templates');
    await page.keyboard.press('ArrowDown');
    assert(
        await page
            .locator('#results button')
            .first()
            .evaluate((el) => document.activeElement === el)
    );
    await page.keyboard.press('ArrowUp');
    assert(await page.locator('#find').evaluate((el) => document.activeElement === el));
    await page.keyboard.press('Escape');
    const names = await page
        .locator('#tools [data-tool]')
        .evaluateAll((items) => items.map((el) => el.dataset.tool));
    for (const mode of ['light', 'dark']) {
        await page.evaluate((mode) => theme(mode), mode);
        for (const name of [...names, 'New module']) {
            await page.setViewportSize({ width: 1400, height: 900 });
            await page.evaluate((name) => (name === 'New module' ? build(true) : tool(name)), name);
            if (name === 'New module') {
                await page.selectOption('#preset', 'Catalog template');
                await page.click('#wizardToggle');
                await page.click('#wizardNext');
            }
            const violations = await page.evaluate(async () =>
                (
                    await axe.run(document, {
                        runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] },
                    })
                ).violations.map((v) => [v.id, v.nodes.slice(0, 3).map((n) => [n.target, n.failureSummary])])
            );
            if (violations.length) failures.push([mode, name, violations]);
            if (!['Dashboard', 'Config manager', 'Templates', 'New module'].includes(name)) continue;
            if (name === 'Templates')
                await page.locator('.viewCanvas').getByText('Invoice INV-204', { exact: true }).waitFor();
            for (const width of [1400, 390]) {
                await page.setViewportSize({ width, height: 900 });
                await page.mouse.move(0, 0);
                await page.evaluate(async () => {
                    window.scrollTo(0, 0);
                    await document.fonts.ready;
                    await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
                });
                await snapshot(page, mode + '-' + name.replaceAll(' ', '-') + '-' + width);
            }
        }
        console.log(mode, names.length + 1, 'Studio pages checked');
    }
    const metrics = await page.evaluate(() => {
        const host = node('article');
        panel.replaceChildren(host);
        panel.hidden = false;
        $('builder').hidden = true;
        const data = Array.from({ length: 10000 }, (_, i) => ({ Item: i, Name: 'Record ' + i }));
        const start = performance.now();
        grid(host, data);
        const initial = performance.now() - start;
        const firstPage = host.querySelectorAll('tbody tr').length;
        const filter = host.querySelector('input');
        filter.value = 'Record 9999';
        filter.oninput();
        return {
            initial,
            firstPage,
            rows: host.querySelectorAll('tbody tr').length,
            result: host.querySelector('tbody').textContent,
        };
    });
    assert.equal(metrics.firstPage, 25);
    assert.equal(metrics.rows, 1);
    assert.match(metrics.result, /Record 9999/);
    console.log('10,000 rows, first page in ' + metrics.initial.toFixed(1) + ' ms');
}

async function recovery(page, root) {
    const folder = root + '/modules/Recovery';
    mkdirSync(folder);
    const path = folder + '/module.php';
    const disk = '<?php return static function ($module) {};';
    writeFileSync(path, disk);
    await page.reload();
    await page.waitForSelector('.cards');
    await page.evaluate(async () => {
        await openModule('Recovery', 'module.php');
        code.value += '\n// unsaved edit';
    });
    const changed = disk + '\n// external change';
    writeFileSync(path, changed);
    await page.reload();
    await page.waitForSelector('.cards');
    await page.evaluate(() => openModule('Recovery', 'module.php'));
    await page.locator('#reviewTitle').filter({ hasText: 'compare browser draft' }).waitFor();
    await page.click('#cancel');
    assert.equal(await page.evaluate(() => code.value), changed);
    await page.reload();
    await page.waitForSelector('.cards');
    await page.evaluate(() => openModule('Recovery', 'module.php'));
    await page.getByText('Load draft into editor', { exact: true }).click();
    assert.match(await page.evaluate(() => code.value), /unsaved edit/);
    assert.equal(await page.locator('#save').isEnabled(), true);
    assert.equal(readFileSync(path, 'utf8'), changed);
    await page.evaluate(async () => {
        sessionStorage.setItem(sourceKey('Recovery', 'module.php'), '{broken');
        tabs.clear();
        $('editor').hidden = true;
        await openModule('Recovery', 'module.php');
    });
    assert.equal(await page.evaluate(() => code.value), changed);
    await page.locator('#status').filter({ hasText: 'Unable to read' }).waitFor();
    console.log('External writes, cancelled restores and malformed source drafts checked');
}

async function iphone(page) {
    await page.tap('#sidebarToggle');
    assert(await page.locator('aside').isHidden());
    await page.tap('#sidebarToggle');
    await page.tap('#new');
    await page.tap('#wizardToggle');
    await page.fill('#module', 'Billing/Invoice');
    await page.tap('#wizardNext');
    await page.tap('#wizardNext');
    await page.locator('#planBody').getByText('modules/Billing/Invoice').waitFor();
    await page.tap('[data-tool="Templates"]');
    await page.locator('.designerReady').waitFor();
    await page.getByRole('button', { name: 'Preview mobile', exact: true }).tap();
    assert.equal(await page.locator('.artboard .viewCanvas').getAttribute('data-device'), 'Mobile');
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
    console.log('WebKit iPhone touch checks passed');
}
const fixture = await studioFixture();
let browser;
try {
    browser = await (mobile ? webkit : chromium).launch();
    const page = await browser.newPage(
        mobile ? devices['iPhone 13'] : { viewport: { width: 1400, height: 900 }, reducedMotion: 'reduce' }
    );
    page.setDefaultTimeout(12000);
    page.on('pageerror', (error) => failures.push(error.message));
    if (!mobile) await page.addInitScript({ path: 'tools/editor/node_modules/axe-core/axe.min.js' });
    await page.goto(fixture.url);
    await page.waitForSelector('.cards');
    if (mobile) await iphone(page);
    else {
        await audit(page);
        await recovery(page, fixture.root);
    }
    if (failures.length) console.error(JSON.stringify(failures, null, 2));
    assert.equal(failures.length, 0);
} finally {
    await browser?.close();
    fixture.close();
}
