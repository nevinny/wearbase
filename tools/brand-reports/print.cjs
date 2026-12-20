const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

(async () => {
  const browser = await chromium.launch(process.env.WB_CHROME ? { channel: 'chrome' } : {});
  try {
    const page = await browser.newPage({ javaScriptEnabled: false });
    await page.route('**/*', route => route.abort());
    await page.emulateMedia({ media: 'print' });
    for (const slug of JSON.parse(fs.readFileSync(0, 'utf8'))) {
      if (!/^[a-z0-9][a-z0-9_-]*$/.test(slug)) throw Error('Invalid slug');
      const base = path.join(process.argv[2], slug);
      await page.setContent(fs.readFileSync(base + '.html', 'utf8'));
      const overflow = await page.locator('main').evaluate(el =>
        el.scrollHeight > el.clientHeight || el.scrollWidth > el.clientWidth);
      if (overflow) throw Error('Проверьте вёрстку ' + slug);
      await page.pdf({ path: base + '.pdf', preferCSSPageSize: true, printBackground: true });
    }
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
