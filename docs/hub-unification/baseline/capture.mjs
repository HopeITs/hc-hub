/**
 * Reference screenshots and page timings for the UI unification (phase 1).
 *
 * Signs in once per language (each in its own browser context, so the locale
 * stored in one session never redirects the other), then visits every page in
 * the page list under every state:
 *   desktop 1440x900: theme light|dark x sidebar open|closed
 *   mobile   390x844: theme light
 * and writes one PNG per page and state, plus timings-<langs>.json (TTFB,
 * DOMContentLoaded, load, request count, transferred bytes) and errors-<langs>.json.
 *
 * Usage (from any folder):
 *   node capture.mjs --base http://127.0.0.1:8020 --pages hc-hr-pages.json \
 *        --out ../../../storage/app/ui-baseline/hc-hr --email super-admin@hopehr.test \
 *        --puppeteer C:/xampp/htdocs/hc-hr-ref/node_modules/puppeteer \
 *        [--only employees.index,leaves.index] [--langs en,ar] [--runs 3] [--role super-admin] [--states light-open] [--tall 2600] [--chrome path/to/chrome.exe]
 *        [--network 'Slow 4G'] [--cold] [--no-sw] [--no-shots]
 * --network: one of puppeteer's PredefinedNetworkConditions (Slow 3G, Fast 3G, Slow 4G, Fast 4G), for the phase 9
 * slow-network measure. --cold: browser cache off, so every visit is a first visit. --no-sw: bypass the app's
 * service worker (hc-hr's keeps /build/assets in its own cache, which --cold alone does not clear). --no-shots: timings only.
 * The password is read from the CAPTURE_PASSWORD environment variable.
 *
 * Locale: English has no URL prefix, Arabic is /ar/... (hc-hr, hideDefaultLocaleInURL).
 * Theme: localStorage "hopehr-theme" (hc-hr) and "flux.appearance" (hub). Sidebar: window.hcSidebarOpen before load.
 */
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';

const args = Object.fromEntries(
    process.argv.slice(2).reduce((pairs, value, index, all) => {
        if (value.startsWith('--')) {
            pairs.push([value.slice(2), all[index + 1]?.startsWith('--') ? 'true' : all[index + 1]]);
        }
        return pairs;
    }, []),
);

const base = (args.base ?? 'http://127.0.0.1:8020').replace(/\/$/, '');
const out = path.resolve(args.out ?? 'out');
const pages = JSON.parse(fs.readFileSync(path.resolve(args.pages), 'utf8'))
    .filter((page) => !args.only || args.only.split(',').includes(page.name));
const langs = (args.langs ?? 'en,ar').split(',');
const runs = Number(args.runs ?? 1);
const password = process.env.CAPTURE_PASSWORD ?? '';
const require = createRequire(import.meta.url);
const puppeteer = require(args.puppeteer ?? 'puppeteer');

const allStates = [
    { key: 'light-open', width: 1440, height: 900, theme: 'light', sidebar: true },
    { key: 'light-closed', width: 1440, height: 900, theme: 'light', sidebar: false },
    { key: 'dark-open', width: 1440, height: 900, theme: 'dark', sidebar: true },
    { key: 'dark-closed', width: 1440, height: 900, theme: 'dark', sidebar: false },
    { key: 'mobile', width: 390, height: 844, theme: 'light', sidebar: false, mobile: true },
];
const states = allStates.filter((state) => !args.states || args.states.split(',').includes(state.key));

const urlFor = (lang, pagePath) => base + (lang === 'en' ? '' : '/' + lang) + (pagePath === '/' ? (lang === 'en' ? '/' : '') : pagePath);
const slug = (name) => name.replace(/[^a-z0-9.-]+/gi, '_');

async function signIn(context, lang) {
    const page = await context.newPage();
    await page.goto(urlFor(lang, '/login'), { waitUntil: 'networkidle2' });
    await page.type('input[type=email]', args.email);
    await page.type('input[type=password]', password);
    await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.click('form:has(input[type=password]) button[type=submit]')]);
    if (page.url().includes('/login')) {
        throw new Error(`Sign-in failed for ${lang}`);
    }
    if (args.role) {
        // Sign-in activates the account's default role; switch to the one asked for.
        await page.evaluate(async (role) => {
            const switcher = window.Livewire.all().find((component) => component.name === 'auth.role-switcher');
            await switcher.$wire.switchTo(role);
        }, args.role).catch(() => {});
        await new Promise((resolve) => setTimeout(resolve, 2500));
    }
    await page.close();
}

async function settle(page) {
    await page.evaluate(() => document.fonts?.ready);
    await page.evaluate(() => new Promise((resolve) => setTimeout(resolve, 600)));
}

async function measure(page) {
    return page.evaluate(() => {
        const [nav] = performance.getEntriesByType('navigation');
        const resources = performance.getEntriesByType('resource');
        return {
            ttfb: Math.round(nav.responseStart - nav.requestStart),
            dcl: Math.round(nav.domContentLoadedEventEnd),
            load: Math.round(nav.loadEventEnd),
            requests: resources.length + 1,
            kb: Math.round((nav.transferSize + resources.reduce((sum, entry) => sum + (entry.transferSize || 0), 0)) / 1024),
        };
    });
}

const browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox'], executablePath: args.chrome ?? 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const timings = [];
const errors = [];

for (const lang of langs) {
    for (const state of states) {
        // A fresh sign-in per state: the active role can drift back to the
        // account's default during a long run, which turns pages into 403s.
        const context = await browser.createBrowserContext();
        await signIn(context, lang);
        const page = await context.newPage();
        // --tall: a page that scrolls inside its layout (the hub) only shows in full with a tall window.
        await page.setViewport({ width: state.width, height: args.tall && !state.mobile ? Number(args.tall) : state.height, isMobile: !!state.mobile, hasTouch: !!state.mobile });
        await page.evaluateOnNewDocument((theme, sidebarOpen) => {
            try { localStorage.setItem('hopehr-theme', theme); localStorage.setItem('flux.appearance', theme); } catch (e) {}
            window.hcSidebarOpen = sidebarOpen;
        }, state.theme, state.sidebar);
        if (args.network) {
            await page.emulateNetworkConditions(puppeteer.PredefinedNetworkConditions[args.network]);
        }
        if (args.cold) {
            await page.setCacheEnabled(false);
        }
        if (args['no-sw']) {
            await page.setBypassServiceWorker(true);
        }
        page.on('pageerror', (error) => errors.push({ lang, state: state.key, url: page.url(), error: String(error.message).slice(0, 300) }));

        for (const entry of pages) {
            const url = urlFor(lang, entry.path);
            try {
                const response = await page.goto(url, { waitUntil: 'networkidle2', timeout: args.network ? 120000 : 45000 });
                const status = response?.status();
                await settle(page);
                const dir = path.join(out, lang, state.key);
                fs.mkdirSync(dir, { recursive: true });
                if (!args['no-shots']) {
                    await page.screenshot({ path: path.join(dir, slug(entry.name) + '.png'), fullPage: true });
                }

                if (state.key === 'light-open') {
                    const samples = [await measure(page)];
                    for (let run = 1; run < runs; run++) {
                        await page.goto(url, { waitUntil: 'networkidle2', timeout: args.network ? 120000 : 45000 });
                        samples.push(await measure(page));
                    }
                    const median = (field) => samples.map((sample) => sample[field]).sort((a, b) => a - b)[Math.floor(samples.length / 2)];
                    timings.push({ lang, page: entry.name, path: entry.path, status, finalUrl: page.url(), ttfb: median('ttfb'), dcl: median('dcl'), load: median('load'), requests: median('requests'), kb: median('kb') });
                }
                if (status >= 400 || page.url().includes('/login')) {
                    errors.push({ lang, state: state.key, url, status, finalUrl: page.url() });
                }
            } catch (error) {
                errors.push({ lang, state: state.key, url, error: String(error.message).slice(0, 300) });
            }
            process.stdout.write('.');
        }
        await context.close();
        console.log(` ${lang} ${state.key} done`);
    }
}

await browser.close();
fs.mkdirSync(out, { recursive: true });
fs.writeFileSync(path.join(out, `timings-${langs.join('-')}.json`), JSON.stringify(timings, null, 1));
fs.writeFileSync(path.join(out, `errors-${langs.join('-')}.json`), JSON.stringify(errors, null, 1));
console.log(`${timings.length} timings, ${errors.length} errors -> ${out}`);
