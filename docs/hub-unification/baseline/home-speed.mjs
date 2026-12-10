/**
 * Phase 4 acceptance (docs/hub-unification/08-ui-unification.md): the home page's first load, hc-hr against the hub.
 *
 * capture.mjs stops at the load event, but both home screens load their cards lazily after it, each card
 * through its own Livewire request, and only once it scrolls into view. So this times what a person waits
 * for: from navigation until no tile on the first screen (1440×900) holds a card that is still loading
 * (data-state="loading", in both apps), plus the requests and bytes that took. Each app gets one warm-up visit, then --runs measured ones; the median is reported.
 *
 *   CAPTURE_PASSWORD=… HUB_PASSWORD=… node home-speed.mjs \
 *       --hr http://127.0.0.1:8020 --hr-email super-admin@hopehr.test \
 *       --hub http://127.0.0.1:8001 --hub-email someone@example.net \
 *       --puppeteer C:/xampp/htdocs/hc-hr-ref/node_modules/puppeteer [--runs 5] [--out home-speed.md]
 */
import { createRequire } from 'node:module';
import fs from 'node:fs';

const args = Object.fromEntries(
    process.argv.slice(2).reduce((pairs, value, index, all) => {
        if (value.startsWith('--')) {
            pairs.push([value.slice(2), all[index + 1]?.startsWith('--') ? 'true' : all[index + 1]]);
        }
        return pairs;
    }, []),
);

const require = createRequire(import.meta.url);
const puppeteer = require(args.puppeteer ?? 'puppeteer');
const runs = Number(args.runs ?? 5);

const apps = [
    { name: 'hc-hr', base: (args.hr ?? 'http://127.0.0.1:8020').replace(/\/$/, ''), path: '/', email: args['hr-email'], password: process.env.CAPTURE_PASSWORD ?? '' },
    { name: 'hub', base: (args.hub ?? 'http://127.0.0.1:8001').replace(/\/$/, ''), path: '/home', email: args['hub-email'], password: process.env.HUB_PASSWORD ?? '' },
];

const median = (values) => {
    const sorted = [...values].sort((a, b) => a - b);
    return sorted[Math.floor(sorted.length / 2)];
};

async function visit(context, app) {
    const page = await context.newPage();
    await page.setViewport({ width: 1440, height: 900 });
    let requests = 0;
    let bytes = 0;
    page.on('response', async (response) => {
        requests += 1;
        const length = Number(response.headers()['content-length'] ?? 0);
        bytes += length > 0 ? length : (await response.buffer().catch(() => Buffer.alloc(0))).length;
    });

    const started = Date.now();
    await page.goto(app.base + app.path, { waitUntil: 'load', timeout: 60000 });
    const loaded = Date.now() - started;
    await page.waitForFunction(
        () => {
            const onScreen = [...document.querySelectorAll('.hc-tile')].filter((tile) => {
                const box = tile.getBoundingClientRect();
                return box.height > 0 && box.top < window.innerHeight;
            });
            return onScreen.length > 0 && onScreen.every((tile) => ! tile.querySelector('[data-state="loading"]'));
        },
        { timeout: 90000, polling: 50 },
    );
    const settled = Date.now() - started;
    const tiles = await page.evaluate(() => [...document.querySelectorAll('.hc-tile')].filter((tile) => {
        const box = tile.getBoundingClientRect();
        return box.height > 0 && box.top < window.innerHeight;
    }).length);
    await page.close();

    return { loaded, settled, requests, kb: Math.round(bytes / 1024), tiles };
}

const browser = await puppeteer.launch({ executablePath: args.chrome ?? 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
const results = {};

for (const app of apps) {
    const context = await browser.createBrowserContext();
    const login = await context.newPage();
    await login.goto(app.base + '/login', { waitUntil: 'networkidle2' });
    await login.type('input[type=email]', app.email);
    await login.type('input[type=password]', app.password);
    await Promise.all([login.waitForNavigation({ waitUntil: 'networkidle2' }), login.click('form:has(input[type=password]) button[type=submit]')]);
    await login.close();

    await visit(context, app);
    const measured = [];
    for (let run = 0; run < runs; run += 1) {
        measured.push(await visit(context, app));
    }
    results[app.name] = {
        loaded: median(measured.map((m) => m.loaded)),
        settled: median(measured.map((m) => m.settled)),
        requests: median(measured.map((m) => m.requests)),
        kb: median(measured.map((m) => m.kb)),
        tiles: measured[0].tiles,
    };
    await context.close();
}

await browser.close();

const lines = [
    '# Home page first load: hc-hr against the hub',
    '',
    `${new Date().toISOString().slice(0, 10)} · hc-hr ${apps[0].base}${apps[0].path} · hub ${apps[1].base}${apps[1].path} · median of ${runs} runs after one warm-up, 1440×900`,
    '',
    '| | hc-hr | hub |',
    '| --- | --- | --- |',
    `| Page loaded (load event) | ${results['hc-hr'].loaded} ms | ${results.hub.loaded} ms |`,
    `| Every card on the first screen loaded | ${results['hc-hr'].settled} ms | ${results.hub.settled} ms |`,
    `| Requests | ${results['hc-hr'].requests} | ${results.hub.requests} |`,
    `| Transferred | ${results['hc-hr'].kb} KB | ${results.hub.kb} KB |`,
    `| Tiles on the first screen | ${results['hc-hr'].tiles} | ${results.hub.tiles} |`,
    '',
];
const report = lines.join('\n');
console.log(report);
if (args.out) {
    fs.writeFileSync(args.out, report);
}
