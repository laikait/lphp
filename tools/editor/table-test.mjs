import { chromium } from 'playwright';
import assert from 'node:assert/strict';

const base=process.env.TABLE_TEST_URL || 'http://127.0.0.1:18936/tables';
const browser=await chromium.launch();
try {
    const page=await browser.newPage({viewport:{width:1300,height:900}});
    page.setDefaultTimeout(5000);
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    page.on('response',r=>{if (r.status()>=400) errors.push([r.status(),r.url()]);});
    const visit=async name=>{
        await page.goto(base+'/'+name);
        await page.waitForSelector('[data-grid][data-density]');
    };
    const first=selector=>page.locator(selector).first();
    const click=selector=>first(selector).click();
    const apply=async()=> {
        await click('dialog footer button:last-child');
        await page.locator('dialog').waitFor({state:'detached'});
        await page.locator('[data-grid][aria-busy]').waitFor({state:'detached'});
    };
    await page.emulateMedia({colorScheme:'dark'});
    await visit('layout');
    assert.equal(await first('[data-grid]').evaluate(el=>getComputedStyle(el).backgroundColor),'rgb(255, 255, 255)');
    const controls=await page.locator('.laika-tools :is(.laika-query input,.laika-tool,.laika-density select)').evaluateAll(items=>
        items.map(el=>[el.getBoundingClientRect().top,el.getBoundingClientRect().height]));
    assert.equal(controls.length,7);
    for (const [top,height] of controls) {
        assert.ok(Math.abs(top-controls[0][0])<1 && Math.abs(height-controls[0][1])<1,JSON.stringify(controls));
    }
    await visit('filters');
    await click('[data-laika-search] [aria-label="Choose date"]');
    const calendar=first('[data-laika-search] .lt-panel');
    await calendar.locator('select[aria-label=Year]').selectOption('2024');
    await calendar.locator('select[aria-label=Month]').selectOption({index:1});
    assert.equal(await calendar.locator('select[aria-label=Year]').inputValue(),'2024');
    await calendar.locator('.lt-grid button:not(.lt-adjacent)').first().click();
    await page.waitForSelector('[data-current*="2024-02-01"]');
    await visit('filters');
    await click('[title*="Filters"]');
    await click('dialog [aria-label="Choose date"]');
    await page.waitForSelector('dialog .lt-panel:not([hidden])');
    await click('dialog [aria-label="Choose date"]');
    await click('dialog button:has-text("Condition")');
    await page.selectOption('dialog [aria-label=Column]','price');
    await page.selectOption('dialog [aria-label=Operator]','gt');
    await page.fill('dialog [aria-label=Value]','100');
    await click('dialog summary');
    await page.fill('dialog [type=search]','Drinks');
    await click('dialog [type=checkbox]');
    await apply();
    assert.deepEqual([...new Set(await page.locator('td[data-col=category]').allTextContents())],['Drinks']);
    await click('[title*="Views"]');
    await page.fill('dialog input','Drinks');
    await apply();
    await visit('filters');
    await click('[title*="Views"]');
    await click('dialog button:has-text("Drinks")');
    await page.waitForSelector('[data-current*="facets"]');
    await visit('sorting');
    await page.fill('[data-page-jump] input[name=page]','3');
    await click('[data-page-jump] button');
    await page.waitForSelector('tr[data-key="21"]');
    await click('[title*="Sort"]');
    await click('dialog button:has-text("Sort")');
    await page.selectOption('dialog [aria-label=Column]','price');
    await page.selectOption('dialog [aria-label=Direction]','desc');
    await apply();
    assert.match(await first('td[data-col=price]').innerText(),/492/);
    await visit('editing');
    await click('td[data-col=price] summary');
    await first('input[name=price]').fill('777');
    await click('td[data-col=price] button[type=submit]');
    await page.waitForSelector('td:has-text("777.00")');
    await click('[data-laika-form=undo] button');
    await page.waitForSelector('td:has-text("67.00")');
    await click('td[data-col=featured] input[type=checkbox]');
    await page.waitForSelector('td[data-col=featured] input[type=checkbox]');
    assert.equal(await first('td[data-col=featured] input[type=checkbox]').isChecked(),false);
    await visit('relations');
    assert.equal(await page.locator('tr[data-key]:visible').count(),2);
    const top=selector=>first(selector).evaluate(el=>el.getBoundingClientRect().top);
    assert.ok(Math.abs(await top('.laika-twist')-await top('[data-row-detail] summary'))<6,'Expand and Details share a line');
    assert.match(await first('td[data-col=family]').evaluate(el=>getComputedStyle(el,'::after').content),/—/);
    await click('[title=Expand]');
    assert.equal(await page.locator('tr[data-key]:visible').count(),7);
    assert.equal(await page.locator('td[data-col=family]').nth(1).innerText(),'Tea 1');
    const edges=await page.locator('tr[data-key]:visible td.laika-tree').evaluateAll(cells=>cells.map(el=>{
        const range=document.createRange();
        range.selectNodeContents(el.querySelector('.laika-value'));
        return [range.getBoundingClientRect().left,el.querySelector('summary').getBoundingClientRect().right].map(Math.round).join();
    }));
    assert.equal(new Set(edges).size,1,'Parent and child values and Details line up: '+edges);
    assert.equal(await page.locator('.laika-child:visible').count(),5);
    const offsets=await page.locator('tr[data-key]:visible').evaluateAll(rows=>rows.map(row=>{
        const range=document.createRange();
        const middle=el=>{ range.selectNodeContents(el); const box=range.getBoundingClientRect(); return (box.top+box.bottom)/2; };
        return Math.abs(middle(row.querySelector('.laika-value'))-middle(row.querySelector('[data-col=name]')));
    }));
    assert.ok(Math.max(...offsets)<3,'Each row shares one text line: '+offsets);
    await click('[data-row-detail] summary');
    assert.ok(Math.abs(await top('.laika-twist')-await top('[data-row-detail] summary'))<6,'Open Details stays on the line');
    await visit('actions');
    await click('[title=Actions]');
    await click('.laika-actions:popover-open button:has-text("Archive")');
    await page.waitForSelector('dialog');
    await click('dialog button:has-text("Cancel")');
    await click('[name=all_matching]');
    await page.selectOption('select[name=status]','Archived');
    await click('[data-laika-bulk] button[type=submit]');
    await click('dialog footer button:last-child');
    await page.waitForSelector('[data-laika-form=undo]');
    assert.equal(await page.locator('.is-archived').count(),10);
    await visit('reports');
    await click('td input[type=checkbox]');
    const [download]=await Promise.all([page.waitForEvent('download'),click('a:has-text("CSV")')]);
    const {readFile}=await import('node:fs/promises');
    assert.equal((await readFile(await download.path(),'utf8')).trim().split('\n').length,2);
    await visit('columns');
    await page.waitForFunction(()=>document.querySelector('[data-visual=qrCode] img')?.naturalWidth>0);
    await visit('large');
    await page.evaluate(()=>{
        window.loadedChunks=[];
        document.addEventListener('laika:page', e=>window.loadedChunks.push(e.detail));
    });
    await page.locator('.laika-scroll').evaluate(el=>el.scrollTop=el.scrollHeight);
    await page.waitForSelector('[data-key="51"]');
    assert.ok(await page.locator('tr[data-key]').count()<50);
    for (const [i,reverse] of [false,false,false,true,true].entries()) {
        await page.locator('.laika-scroll').evaluate((el,up)=>el.scrollTop=up?0:el.scrollHeight,reverse);
        await page.waitForFunction(n=>window.loadedChunks.length>=n,i+2);
    }
    const chunks=await page.evaluate(()=>window.loadedChunks);
    assert.deepEqual(chunks.map(x=>x.retainedPages),[2,3,3,3,3,3]);
    assert.equal(chunks.at(-1).reverse,true);
    await visit('layout');
    const name=first('th[data-col=name]');
    const grip=await name.locator('.laika-grip').boundingBox();
    const before=(await name.boundingBox()).width;
    await page.mouse.move(grip.x+2,grip.y+2);
    await page.mouse.down();
    await page.mouse.move(grip.x+90,grip.y+2,{steps:6});
    await page.mouse.up();
    assert.ok((await name.boundingBox()).width>before);
    await click('[title=Fullscreen]');
    await page.waitForSelector('[data-expanded]');
    await page.keyboard.press('Escape');
    // Mount a second real table and verify that AJAX only replaces its own section.
    await page.evaluate(async url=>{
        const { mountTable }=await import(document.querySelector('script[src*="laika.bundle.js"]').src);
        const html=await (await fetch(url)).text();
        const second=new DOMParser().parseFromString(html,'text/html').querySelector('[data-grid]');
        document.querySelector('[data-grid]').after(second);
        mountTable(second);
    },base+'/basic');
    await page.fill('[data-laika-table=demo_basic] input[name=search]','Pencil');
    await page.waitForSelector('[data-laika-table=demo_basic] mark');
    assert.equal(await page.locator('[data-laika-table=demo_layout] tr[data-key]').count(),10);
    assert.equal(await page.locator('[data-laika-table=demo_layout] input[name=search]').inputValue(),'');
    await page.setViewportSize({width:390,height:850});
    assert.equal(await first('td[data-col=name]').evaluate(el=>getComputedStyle(el).display),'flex');
    assert.deepEqual(errors,[]);
    console.log('Table gallery browser checks passed.');
} finally {
    await browser.close();
}
