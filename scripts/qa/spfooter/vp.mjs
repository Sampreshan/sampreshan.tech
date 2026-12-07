import { chromium, webkit } from 'playwright';
for (const [en, w] of [['webkit', 320], ['webkit', 375], ['chromium', 360], ['webkit', 768]]) {
  const b = await ({ chromium, webkit })[en].launch(); const ctx = await b.newContext({ viewport: { width: w, height: 760 }, isMobile: en === 'chromium', hasTouch: true }); const p = await ctx.newPage();
  await p.goto('https://sampreshan.tech/?spfoot=1&qa=' + Date.now(), { waitUntil: 'load' }); await p.waitForTimeout(800);
  for (let i = 0; i < 4; i++) { await p.mouse.wheel(0, 20000); await p.waitForTimeout(500); }
  await p.waitForTimeout(800);
  const r = await p.evaluate(() => { const st = document.querySelector('#scroll-top').getBoundingClientRect(); const cr = [...document.querySelectorAll('.site-footer__credit span, .site-footer__credit a, .site-footer__copy')].flatMap(e => [...e.getClientRects()]); return { st: [Math.round(st.top), Math.round(st.bottom)], vis: getComputedStyle(document.querySelector('#scroll-top')).opacity, text: cr.map(c => [Math.round(c.left), Math.round(c.right), Math.round(c.top), Math.round(c.bottom)]), overlap: cr.some(c => c.right > st.left && c.left < st.right && c.bottom > st.top && c.top < st.bottom) }; });
  console.log(en, w, JSON.stringify(r)); await p.screenshot({ path: `vp-${en}-${w}.png` }); await b.close();
}
