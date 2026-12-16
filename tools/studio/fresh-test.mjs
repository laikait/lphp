import { chromium } from '../editor/node_modules/playwright/index.mjs';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtempSync, rmSync, existsSync, cpSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import assert from 'node:assert/strict';
const cwd = mkdtempSync(join(tmpdir(), 'studio-fresh-'));
const local = (bin, args) => execFileSync(bin, args, { cwd, timeout: 90000 });
let browser, server;
try {
    execFileSync('git', ['archive', 'HEAD', '-o', cwd + '/source.tar']);
    local('tar', ['xf', 'source.tar']);
    assert(!existsSync(cwd + '/tools/studio/Studio.php'));
    assert(!existsSync(cwd + '/config/database.php'));
    cpSync('vendor', cwd + '/vendor', { recursive: true });
    local('composer', ['dump-autoload', '--no-scripts', '--quiet']);
    execFileSync('php', ['tools/studio/release-check.php', cwd + '/studio.zip']);
    local('unzip', ['-q', 'studio.zip']);
    server = spawn(
        'php',
        ['laika', 'studio:serve', '--port=' + String(20000 + Math.floor(Math.random() * 20000))],
        { cwd, detached: true, env: { ...process.env, APP_ENV: 'testing' } }
    );
    let text = '';
    for await (const part of server.stdout) {
        text += part;
        if (text.includes('#')) break;
    }
    const url = text.match(/http:\/\/\S+/)?.[0];
    assert(url, 'Fresh project failed to start');
    browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
    page.setDefaultTimeout(9000);
    await page.goto(url);
    await page.locator('.cards').waitFor();
    const toolbar = await page.locator('.top > *').evaluateAll(items => items.map(item => {
        const { top, bottom } = item.getBoundingClientRect();
        return [top, bottom];
    }));
    for (const bounds of toolbar.slice(1)) assert.deepEqual(bounds, toolbar[0]);
    await page.getByText('First project walkthrough').click();
    if (process.env.STUDIO_CAPTURE) await page.screenshot({ path: process.env.STUDIO_CAPTURE });
    await page.locator('#experience').selectOption('Beginner');
    await page.locator('[data-tool="Visual builder"]').click();
    await page.getByLabel('Start with').selectOption('Orders');
    await page.getByText('Next', { exact: true }).first().click();
    if (process.env.STUDIO_CAPTURE) await page.screenshot({path:process.env.STUDIO_CAPTURE+'.wizard.png'});
    await page.getByText('Try create', { exact: true }).click();
    await page.getByText('Preview only', { exact: false }).first().waitFor();
    await page.keyboard.press('F2');
    assert(await page.locator('aside').isHidden());
    await page.keyboard.press('Escape');
    await page.getByText('Back', { exact: true }).click();
    await page.getByLabel('Screen title').fill('Demo Orders');
    await page.getByText('Undo', { exact: true }).click();
    assert.equal(await page.getByLabel('Screen title').inputValue(), 'Orders');
    await page.getByText('Redo', { exact: true }).click();
    assert.equal(await page.getByLabel('Screen title').inputValue(), 'Demo Orders');
    await page.getByText('Project field library', { exact: true }).click();
    await page.getByText('Save selected field', { exact: true }).click();
    await page.getByLabel('Reusable field').locator('option').first().waitFor({ state: 'attached' });
    await page.getByText('Insert saved field', { exact: true }).click();
    await page.getByText('2 · Fields and preview', { exact: true }).click();
    await page.evaluate(() => flushBuilderDraft());
    await page.getByLabel('Data key', { exact: true }).fill('id');
    await page.keyboard.press('Control+s');
    await page.locator('[aria-invalid=true]').waitFor();
    await page.locator('[data-tool="Templates"]').click();
    await page.getByLabel('View name', { exact: true }).waitFor();
    await page.locator('#panel').getByText('Project symbols and styles', { exact: true }).waitFor();
    await page.keyboard.press('Control+Alt+z');
    await page.locator('#status').filter({ hasText: 'Undid an edit' }).waitFor();
    assert.equal(await page.getByLabel('Screen title').inputValue(), 'Demo Orders');
    await page.keyboard.press('Control+Alt+y');
    await page.getByText('2 · Fields and preview', { exact: true }).click();
    await page.keyboard.press('Control+s');
    await page.locator('[aria-invalid=true]').waitFor();
    await page.keyboard.press('Control+k');
    await page.locator('#find').waitFor();
    await page.keyboard.press('Escape');
    console.log('Fresh framework archive and Studio ZIP passed');
} finally {
    await browser?.close();
    if (server?.pid && server.exitCode === null) process.kill(-server.pid, 'SIGTERM');
    rmSync(cwd, { recursive: true, force: true });
}
