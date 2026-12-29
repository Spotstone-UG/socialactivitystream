/** Real Chromium browser regression test for a locally hosted disposable HumHub. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');

if(process.env.HUMHUB_TEST_DISPOSABLE !== '1') throw Error('Disposable localhost installation required');
const base = new URL(process.env.HUMHUB_TEST_BASE || 'http://127.0.0.1:33317/index.php');
assert.equal(base.protocol, 'http:');
assert.equal(base.hostname, '127.0.0.1');
const f = JSON.parse(fs.readFileSync(process.env.HUMHUB_TEST_HTTP_FIXTURE));
assert.ok(f.older?.length >= 25 && f.nextUsername && f.nextPassword, 'Browser fixture required');
const route = (r) => {const u = new URL(base); u.searchParams.set('r',r); return u.toString();};
const check = (v,m) => {assert.ok(v,m); console.log('PASS:',m);};
const idSel = (id) => '[data-stream-entry="1"][data-content-key="'+id+'"]';
const allSel = '.layout-content-container [data-stream-entry="1"][data-content-key]';
(async() => {
    const browser = await chromium.launch({headless:true, ...(process.env.HUMHUB_TEST_CHROMIUM ? {executablePath:process.env.HUMHUB_TEST_CHROMIUM}: {})});
    const errors=[];
    try {
        async function account(username, password) {
            const ctx=await browser.newContext({viewport:{width:1280,height:840},locale:'de-DE'});
            await ctx.route('**/*', r => {
                const u=new URL(r.request().url());
                return u.origin===base.origin ? r.continue() : r.abort();
            });
            const p=await ctx.newPage();
            p.on('pageerror', err => errors.push(String(err)));
            await p.goto(route('user/auth/login'),{waitUntil:'domcontentloaded'});
            await p.locator('#account-login-form input[name="Login[username]"]').fill(username);
            const initialPassword=p.locator('#account-login-form input[type=password]');
            if(await initialPassword.count()) {
                await initialPassword.fill(password);
                await Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),p.locator('#account-login-form button[type=submit],#account-login-form input[type=submit]').first().click()]);
            } else {
                await Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),p.locator('#account-login-form button[type=submit],#account-login-form input[type=submit]').first().click()]);
                const pw=p.locator('form:has(input[type=password]) input[type=password]').first();
                await pw.fill(password);
                await Promise.all([p.waitForNavigation({waitUntil:'domcontentloaded'}),p.locator('form:has(input[type=password]) button[type=submit],form:has(input[type=password]) input[type=submit]').first().click()]);
            }
            await p.waitForURL(/dashboard/);
            return {ctx,p};
        }
        const {p}=await account(f.username,f.password);
        const item=p.locator(idSel(f.post));
        await item.waitFor({state:'visible',timeout:30000});
        check(await item.locator('.social-activity-reason').isVisible(),'Network reason visibly rendered in the actual browser');
        check((await item.locator('.social-activity-reason').innerText()).includes(f.actor),'Actual actor named');
        check((await item.innerText()).includes('Original post'),'Original content remains visible');
        check(await p.locator(idSel(f.private)).count()===0,'Private original is not in the DOM');
        const initial=await p.locator(allSel).count();
        // 1.18 also has a separate sidebar activity stream; target the actual dashboard stream.
        const sentinel=p.locator('.layout-content-container .stream-end').first();
        await sentinel.evaluate(el => el.scrollIntoView({block:'center'}));
        await p.waitForFunction(({sel,n})=>document.querySelectorAll(sel).length>n,{sel:allSel,n:initial},{timeout:20000});
        const keys=await p.locator(allSel).evaluateAll(els=>els.map(e=>e.getAttribute('data-content-key')));
        check(keys.length>initial,'Actual infinite-scroll loaded an additional page');
        check(new Set(keys).size===keys.length,'No duplicate original IDs in loaded DOM');
        check(keys.includes(String(f.post)) && keys.includes(String(f.native)),'Social and native entries coexist in one stream');

        const second=await account(f.nextUsername,f.nextPassword);
        await second.p.locator(idSel(f.native)).waitFor({state:'visible',timeout:30000});
        check(await second.p.locator(idSel(f.post)).count()===0,'Viewing another post did not propagate it');
        await item.locator('.likeAnchor.like').click();
        await item.locator('.likeAnchor.unlike').waitFor({state:'visible',timeout:20000});
        check(await item.locator('.likeAnchor.unlike').isVisible(),'Like action works on original widget');
        await second.p.reload({waitUntil:'domcontentloaded'});
        await second.p.locator(idSel(f.post)).waitFor({state:'visible',timeout:30000});
        check(await second.p.locator(idSel(f.post)+' .social-activity-reason').isVisible(),'Real like propagates to follower browser');
        await item.locator('.likeAnchor.unlike').click();
        await item.locator('.likeAnchor.like').waitFor({state:'visible',timeout:20000});
        check(await item.locator('.likeAnchor.like').isVisible(),'Unlike action works on original widget');
        await second.p.reload({waitUntil:'domcontentloaded'});
        await second.p.locator(idSel(f.native)).waitFor({state:'visible',timeout:30000});
        check(await second.p.locator(idSel(f.post)).count()===0,'Unlike removes additional visibility on next dashboard load');
        await item.locator('[data-action-click="comment.toggleComment"]').first().click();
        const editor=item.locator('.comment_create [contenteditable=true]').first();
        await editor.waitFor({state:'visible',timeout:20000});
        await editor.fill('Synthetic browser comment');
        await item.locator('.comment_create .btn-comment-submit').first().click();
        await item.getByText('Synthetic browser comment',{exact:true}).waitFor({state:'visible',timeout:20000});
        check(await item.getByText('Synthetic browser comment',{exact:true}).isVisible(),'Native comment form saves and displays on original');
        await second.p.reload({waitUntil:'domcontentloaded'});
        await second.p.locator(idSel(f.post)).waitFor({state:'visible',timeout:30000});
        check(await second.p.locator(idSel(f.post)+' .social-activity-reason').isVisible(),'Real comment propagates to follower browser');
        check(errors.length===0,'No uncaught JavaScript errors during dashboard interaction');
        if(process.env.HUMHUB_TEST_SCREENSHOT) await p.screenshot({path:process.env.HUMHUB_TEST_SCREENSHOT});
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
