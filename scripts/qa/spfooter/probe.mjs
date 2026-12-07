import { chromium } from 'playwright'; import fs from 'fs';
const b = await chromium.launch(); const ctx = await b.newContext({ viewport: { width: 360, height: 800 }, isMobile: true, hasTouch: true }); const p = await ctx.newPage();
await p.route(u => u.href.split('?')[0] === 'https://sampreshan.tech/', async r => { const res = await r.fetch(); let h = await res.text(); h = h.replace(/<footer class="site-footer"[\s\S]*?<\/footer>/, fs.readFileSync('footer.html','utf8')); r.fulfill({ response: res, body: h }); });
await p.goto('https://sampreshan.tech/?qa=' + Date.now(), { waitUntil: 'load' });
await p.addStyleTag({ content: fs.readFileSync(process.argv[2], 'utf8') });
console.log(await p.evaluate(() => { const i = document.querySelector('.site-footer__inner'), f = document.querySelector('.site-footer'); const cs = getComputedStyle(i); const fc = getComputedStyle(f); return { innerPad: cs.padding, footPad: fc.padding, footMargin: fc.marginTop, motto: document.querySelector('.site-footer__motto').getBoundingClientRect().top - f.getBoundingClientRect().top }; }));
await b.close();
