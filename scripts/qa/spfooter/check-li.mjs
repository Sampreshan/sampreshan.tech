// node check.mjs <outdir> <pages,> <widths,> <engine> [css] [footer.html]   (no css/html = test live as-is)
import { chromium, webkit } from 'playwright'; import fs from 'fs';
const [outdir, pages, ws, en, css, html] = process.argv.slice(2);
fs.mkdirSync(outdir, { recursive: true });
const foot = html ? fs.readFileSync(html, 'utf8') : null, cssTxt = css ? fs.readFileSync(css, 'utf8') : null;
const b = await ({ chromium, webkit })[en].launch(); let pass = 0, fail = 0;
for (const path of pages.split(',')) for (const w of ws.split(',').map(Number)) {
  const ctx = await b.newContext({ viewport: { width: w, height: 900 }, isMobile: en === 'chromium' && w < 1024, hasTouch: w < 1024 || w === 1180 });
  const p = await ctx.newPage();
  if (foot) await p.route(u => u.href.split("?")[0] === "https://sampreshan.tech" + path.split("?")[0], async r => {
    const res = await r.fetch(); const h = (await res.text()).replace(/<footer class="(site-footer|footer-bottom bb-footer)[^"]*"[\s\S]*?<\/footer>/, () => foot);
    r.fulfill({ response: res, body: h });
  });
  let m;
  try {
    await p.goto('https://sampreshan.tech' + path + (path.includes('?') ? '&' : '?') + 'qa=' + Date.now(), { waitUntil: 'load', timeout: 90000 });
    if (cssTxt) await p.addStyleTag({ content: cssTxt });
    await p.waitForTimeout(1000);
    for (let i = 0; i < 3; i++) { await p.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight)); await p.waitForTimeout(500); }
    m = await p.evaluate(() => {
      const de = document.documentElement, ft = document.querySelector('footer.site-footer'); if (!ft) return { nofooter: true };
      const fr = ft.getBoundingClientRect(), iss = [];
      if (!ft.classList.contains('site-footer--v2')) iss.push('old-footer');
      ft.querySelectorAll('*').forEach(el => { const r = el.getBoundingClientRect(); if (r.width && getComputedStyle(el).position !== 'absolute' && (r.right > fr.right + 1 || r.left < fr.left - 1)) iss.push('out:' + el.tagName + '.' + (el.className.baseVal ?? el.className)); });
      ft.querySelectorAll('a,p,h4,span,button,input,li').forEach(el => { if (el.clientWidth && el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflow !== 'visible') iss.push('clip:' + el.textContent.trim().slice(0, 20)); });
      ft.querySelectorAll('.site-footer__col-title, .site-footer__list a, .site-footer__title, .site-footer__newsletter-btn').forEach(el => { const lh = parseFloat(getComputedStyle(el).lineHeight) || 20; if (el.getBoundingClientRect().height > lh * 1.9 + 16) iss.push('wrap:' + el.textContent.trim().slice(0, 20)); });
      // Devanagari / Roman words must not split mid-word
      ft.querySelectorAll('.sp-tagline span').forEach(sp => { const t = sp.firstChild; if (!t) return; const rg = document.createRange(); let lastTop = null; let idx = 0;
        for (const word of t.textContent.split(' ')) { if (word) { rg.setStart(t, idx); rg.setEnd(t, idx + word.length); const rs = [...rg.getClientRects()].map(r => Math.round(r.top)); if (new Set(rs).size > 1) iss.push('split:' + word); } idx += word.length + 1; } });
      ft.querySelectorAll('.site-footer__social-link').forEach(a => { const r = a.getBoundingClientRect(); if (r.width < 44 || r.height < 44) iss.push('tap:' + a.getAttribute('aria-label')); if (a.textContent.trim()) iss.push('btn-text:' + a.getAttribute('aria-label')); if (!a.getAttribute('aria-label') || !a.getAttribute('title')) iss.push('no-label'); });
      ft.querySelectorAll('img').forEach(i => { if (!i.complete || !i.naturalWidth) iss.push('img-broken:' + i.src.split('/').pop()); });
      const st = document.querySelector('#scroll-top'); if (st && +getComputedStyle(st).opacity > 0.05 && getComputedStyle(st).visibility !== 'hidden') { const br = st.getBoundingClientRect();
        ft.querySelectorAll('.site-footer__bottom p, .site-footer__bottom a, .site-footer__bottom span').forEach(el => [...el.getClientRects()].forEach(r => { if (r.width && r.right > br.left && r.left < br.right && r.bottom > br.top && r.top < br.bottom) iss.push('under-scrolltop:' + el.textContent.trim().slice(0, 18)); })); }
      const nav = [...document.querySelectorAll('.mobile-tab-nav, .sp-mobile-tab-nav')].find(n => getComputedStyle(n).display !== 'none' && n.offsetHeight); if (nav) { const nr = nav.getBoundingClientRect(); const last = ft.querySelector('.site-footer__credit').getBoundingClientRect(); if (last.bottom > nr.top + 1) iss.push('under-tabnav'); }
      const sa = ft.querySelector('.sp-tagline__sa'); const fs = sa ? getComputedStyle(sa).fontSize : '-';
      const cols = getComputedStyle(ft.querySelector('.site-footer__grid')).gridTemplateColumns.split(' ').length;
      return { side: de.scrollWidth > de.clientWidth, cols, fs, iss: [...new Set(iss)] };
    });
  } catch (e) { m = { err: e.message.slice(0, 80) }; }
  const ok = m && !m.err && !m.nofooter && !m.side && !m.iss.length;
  ok ? pass++ : fail++;
  if (!ok || w === 320 || w === 768 || w === 1366) await p.locator('footer.site-footer').screenshot({ path: `${outdir}/${en}${path.replace(/\//g, '_')}${w}.png` }).catch(() => {});
  console.log((ok ? 'PASS' : 'FAIL'), en, path, w, JSON.stringify(m));
  await ctx.close();
}
console.log(`TOTAL ${en} pass=${pass} fail=${fail}`);
await b.close();
