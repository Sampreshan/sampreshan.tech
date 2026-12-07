// Usage: node shot.mjs <outdir> <widths> [cssfile] [footerhtml]
import { chromium, webkit } from 'playwright';
import fs from 'fs';
const [outdir, ws, engs = 'chromium', css, html] = process.argv.slice(2);
fs.mkdirSync(outdir, { recursive: true });
for (const en of engs.split(',')) {
  const b = await ({ chromium, webkit })[en].launch();
  for (const w of ws.split(',').map(Number)) {
    const ctx = await b.newContext({ viewport: { width: w, height: 900 }, isMobile: en === 'chromium' && w < 1024, hasTouch: w < 1024 });
    const p = await ctx.newPage();
    if (html) await p.route(u => u.href.split('?')[0] === 'https://sampreshan.tech/', async r => {
      const res = await r.fetch(); let h = await res.text();
      h = h.replace(/<footer class="site-footer"[\s\S]*?<\/footer>/, fs.readFileSync(html, 'utf8'));
      r.fulfill({ response: res, body: h });
    });
    await p.goto('https://sampreshan.tech/?qa=' + Date.now(), { waitUntil: 'load', timeout: 90000 });
    if (css) await p.addStyleTag({ content: fs.readFileSync(css, 'utf8') });
    await p.waitForTimeout(1200);
    const ft = p.locator('footer.site-footer');
    await ft.scrollIntoViewIfNeeded(); await p.waitForTimeout(800);
    await ft.screenshot({ path: `${outdir}/${en}-${w}.png` });
    const m = await p.evaluate(() => {
      const de = document.documentElement, ft = document.querySelector('footer.site-footer'), fr = ft.getBoundingClientRect(), iss = [];
      ft.querySelectorAll('*').forEach(el => { const r = el.getBoundingClientRect(); if (r.width && getComputedStyle(el).position !== 'absolute' && (r.right > fr.right + 1 || r.left < fr.left - 1)) iss.push('out:' + el.tagName + '.' + (el.className.baseVal ?? el.className)); });
      ft.querySelectorAll('a,p,h4,span,button,input').forEach(el => { if (el.clientWidth && el.scrollWidth > el.clientWidth + 1) iss.push('clip:' + el.tagName + ':' + el.textContent.trim().slice(0, 20)); });
      ft.querySelectorAll('a,button').forEach(el => { const r = el.getBoundingClientRect(); if (r.width && el.closest('.site-footer__social') && (r.width < 40 || r.height < 40)) iss.push('tap:' + el.getAttribute('aria-label')); });
      return { sideScroll: de.scrollWidth > de.clientWidth, h: Math.round(fr.height), iss: [...new Set(iss)].slice(0, 12) };
    });
    console.log(en, w, JSON.stringify(m));
    await ctx.close();
  }
  await b.close();
}
