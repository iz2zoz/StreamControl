// Optional real-browser test: node tests/navigation_ui_test.js
// Requires Playwright and a Chromium executable (CHROMIUM_PATH or /usr/bin/chromium).
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require('playwright');
const root = path.join(__dirname, '../webapp/public');
const badge = '<span class="nav-alert-count" data-alert-count title="2 allarmi attivi"><span data-alert-number aria-hidden="true">2</span><span class="nav-sr-only" data-alert-description>2 allarmi attivi</span></span>';
const group = (id, label, items, current=false) => '<details class="nav-group'+(current?' is-current':'')+'" data-nav-group="'+id+'"><summary><span>'+label+'</span>'+(id==='monitoraggio'?badge:'')+'</summary><div class="nav-dropdown">'+items.map(([text,href,active])=>'<a href="'+href+'"'+(active?' aria-current="page"':'')+'>'+text+'</a>').join('')+'</div></details>';
function fixture() {
    const actual = spawnSync('php',[path.join(__dirname,'navigation_test.php'),'--fixture','admin','palinsesto.php'], {encoding:'utf8'});
    if (actual.status===0) return actual.stdout;
    if (!actual.error || actual.error.code!=='ENOENT') throw new Error('PHP navigation fixture failed: '+actual.stderr);
    // The local environment may lack PHP; matching production markup is used
    // only for layout and interaction. PHP authorization is covered separately.
    return '<button class="nav-mobile-toggle" type="button" aria-controls="primary-navigation" aria-expanded="false" aria-label="Apri menu" data-nav-toggle><span class="nav-menu-icon" aria-hidden="true"><span></span><span></span><span></span></span>'+badge+'</button><nav id="primary-navigation" class="primary-nav" aria-label="Navigazione principale" data-primary-nav><a class="nav-top-link" href="index.php">Regie</a>'+
        group('programmazione','Programmazione',[['Palinsesto','palinsesto.php',true],['YouTube','youtube.php']],true)+
        group('live','Controllo live',[['Multiview','multiview.php'],['Regia live','switcher.php']])+
        group('monitoraggio','Monitoraggio',[['Allarmi','alerts.php'],['Storico','reports.php']])+
        group('setup','Setup',[['Setup sistema','system_setup.php'],['Aggiornamenti','updates.php'],['Backup','backup.php'],['Registro','index.php?view=audit'],['Utenti','users.php']])+
        '</nav><details class="nav-group nav-account" data-nav-group="account"><summary aria-label="Menu account" title="Menu account"><span class="nav-user-icon" aria-hidden="true"></span></summary><div class="nav-dropdown"><a href="account.php">Il mio account</a><form method="post" action="index.php" class="nav-logout"><input type="hidden" name="csrf" value="test"><input type="hidden" name="action" value="logout"><button type="submit">Esci</button></form></div></details>';
}
const fragment=fixture();
const html='<!doctype html><html lang="it"><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/style.css"><link rel="stylesheet" href="/assets/theme.css"><link rel="stylesheet" href="/assets/navigation.css"><body class="page-app"><header class="topbar app-topbar"><a href="index.php" class="brand"><span class="brandmark"><span></span></span>Stream<span>Control</span></a>'+fragment+'</header><main class="shell"><div class="heading"><div><h1>Palinsesto</h1><p>Programmazione OBS / YouTube</p></div></div><section class="panel">Dirette programmate</section></main><script src="/assets/navigation.js" defer></script></body></html>';
let openCount=2, statusReads=0;
const server=http.createServer((req,res)=>{
    const url=new URL(req.url,'http://localhost');
    if(url.pathname==='/navigation_status.php'){
        statusReads++; res.setHeader('content-type','application/json');return res.end(JSON.stringify({open:openCount}));
    }
    const asset=path.join(root,url.pathname);
    if(url.pathname.startsWith('/assets/') && fs.existsSync(asset)){
        res.setHeader('content-type',url.pathname.endsWith('.css')?'text/css':'text/javascript');return res.end(fs.readFileSync(asset));
    }
    res.setHeader('content-type','text/html');res.end(html);
});
const wait=async (promise, message)=>assert.ok(await promise,message);
(async()=>{
    await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH||'/usr/bin/chromium',headless:true,args:['--no-sandbox']});
    const url='http://127.0.0.1:'+server.address().port+'/palinsesto.php';
    const page=await browser.newPage({viewport:{width:1440,height:850}});
    const errors=[];page.on('pageerror',e=>errors.push(String(e)));
    const toggle=page.locator('[data-nav-toggle]');
    const nav=page.locator('[data-primary-nav]');
    const setup=page.locator('[data-nav-group="setup"]');
    const account=page.locator('[data-nav-group="account"]');
    const live=page.locator('[data-nav-group="live"]');
    const program=page.locator('[data-nav-group="programmazione"]');
    async function fit(){
        const width=page.viewportSize().width;
        const boxes=await page.locator('.app-topbar, .app-topbar .brand, .app-topbar summary:visible, .app-topbar .nav-dropdown:visible, .app-topbar .nav-top-link:visible, [data-nav-toggle]:visible').evaluateAll(els=>els.map(e=>{const r=e.getBoundingClientRect();return [e.innerText,r.left,r.right];}));
        for(const [label,l,r] of boxes)assert.ok(l>=-1&&r<=width+1,'overflow at '+width+': '+label+' '+l+' '+r);
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'horizontal page overflow at '+width);
    }
    try{
        await page.clock.install();
        await page.goto(url);await page.locator('.nav-enhanced').waitFor();
        await wait(nav.isVisible(),'desktop nav visible');
        assert.equal(await toggle.isVisible(),false);
        for(const w of [1101,1280,1440,1857]){
            await page.setViewportSize({width:w,height:850});await fit();
            await setup.locator('summary').click();await wait(setup.locator('a[href="backup.php"]').isVisible(),'setup dropdown visible');await fit();
            await live.locator('summary').click();assert.equal(await setup.getAttribute('open'),null);await fit();
            await page.keyboard.press('Escape');assert.equal(await live.getAttribute('open'),null);
            assert.equal(await live.locator('summary').evaluate(e=>e===document.activeElement),true);
        }
        await account.locator('summary').click();await wait(account.getByText('Il mio account').isVisible(),'account available');await fit();
        await page.locator('main').click();assert.equal(await account.getAttribute('open'),null);
        for(const w of [1024,768,390,320]){
            await page.setViewportSize({width:w,height:750});await fit();
            await wait(toggle.isVisible(),'hamburger shown');assert.equal(await nav.isVisible(),false);
            await toggle.click();await wait(nav.isVisible(),'mobile menu expands');
            assert.notEqual(await program.getAttribute('open'),null,'current section auto-opens');await fit();
            await setup.locator('summary').click();assert.equal(await program.getAttribute('open'),null);await fit();
            await page.keyboard.press('Escape');assert.equal(await setup.getAttribute('open'),null);
            await page.keyboard.press('Escape');assert.equal(await nav.isVisible(),false);
            assert.equal(await toggle.evaluate(e=>e===document.activeElement),true);
            await account.locator('summary').click();await wait(account.getByText('Esci',{exact:true}).isVisible(),'logout accessible on mobile');await fit();
            await toggle.click();assert.equal(await account.getAttribute('open'),null);
            await page.locator('main').click();assert.equal(await nav.isVisible(),false);
        }
        // Accelerate polling using the native Playwright clock; confirm no
        // navigation or reload during the refresh.
        openCount=0;await page.clock.fastForward(31000);
        await page.waitForFunction(()=>[...document.querySelectorAll('[data-alert-count]')].every(e=>e.hidden));
        openCount=124;await page.clock.fastForward(31000);
        await page.waitForFunction(()=>[...document.querySelectorAll('[data-alert-number]')].every(e=>e.textContent==='99+'));
        assert.equal(page.url(),url);assert.ok(statusReads>=2);
        assert.deepEqual(errors,[]);
        // Native no-JS fallback: navigation stays visible and touch/keyboard
        // disclosures remain accessible.
        const fallback=await browser.newContext({javaScriptEnabled:false,viewport:{width:320,height:750}});
        const plain=await fallback.newPage();await plain.goto(url);
        await wait(plain.locator('[data-primary-nav]').isVisible(),'no-JS nav fallback');
        await plain.locator('[data-nav-group="setup"] summary').click();
        await wait(plain.getByText('Backup',{exact:true}).isVisible(),'native menu works without JS');
        await fallback.close();
        console.log('PASS: responsive desktop/tablet/mobile, dropdown bounds, keyboard and account, auto-close, badge refresh and no-JS fallback');
    }finally{await browser.close();server.close();}
})().catch(err=>{console.error(err); server.close(); process.exitCode=1;});
