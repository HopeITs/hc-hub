/**
 * Phase 2 acceptance (docs/hub-unification/08-ui-unification.md): the hub's /_ui sheet must match hc-hr's.
 *
 * The two sheets show the same components in the same sections, but with different words and data, so a
 * pixel diff would only measure the text. This compares what the identity is made of instead: for each
 * pair of matching elements (hc-hr selector, hub selector) it reads the computed size, edges, colours and
 * type in both apps, in light and in dark, and lists every property that differs.
 *
 *   CAPTURE_PASSWORD=… HUB_PASSWORD=… node compare-ui.mjs \
 *       --hr http://127.0.0.1:8020 --hr-email super-admin@hopehr.test \
 *       --hub http://127.0.0.1:8001 --hub-email someone@example.net \
 *       --puppeteer C:/xampp/htdocs/hc-hr-ref/node_modules/puppeteer [--chrome <path>] [--out compare-ui.md]
 *
 * Before reading, each page opens its sheet's confirmation dialog, so the dialog pairs read an open dialog.
 * The hub's sheet only takes hc-hr's look while UI_SWITCH_FOUNDATION is on. Exit code 1 when any pair
 * differs. Colours are read back through a 1px canvas, so oklab, color-mix() and rgb() compare alike;
 * a channel may be off by 4 and a length by 1px.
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

const require = createRequire(import.meta.url);
const puppeteer = require(args.puppeteer ?? 'puppeteer');
const chrome = args.chrome ?? 'C:/Program Files/Google/Chrome/Application/chrome.exe';

const apps = {
    hr: {
        base: (args.hr ?? 'http://127.0.0.1:8020').replace(/\/$/, ''), email: args['hr-email'], password: process.env.CAPTURE_PASSWORD ?? '',
        openDialog: () => [...document.querySelectorAll('button')].find((button) => button.getAttribute('x-on:click') === '$confirm()')?.click(),
    },
    hub: {
        base: (args.hub ?? 'http://127.0.0.1:8001').replace(/\/$/, ''), email: args['hub-email'], password: process.env.HUB_PASSWORD ?? '',
        openDialog: () => document.querySelector('[data-ui-open=confirm]')?.click(),
    },
};

const box = ['height', 'border-top-width', 'border-top-style', 'border-top-color', 'border-top-left-radius', 'background-color', 'color', 'font-size', 'font-weight'];
const type = ['color', 'font-size', 'font-weight'];
const frame = ['border-top-width', 'border-top-style', 'border-top-color', 'border-top-left-radius', 'background-color', 'box-shadow'];

const hrButtons = (row) => `section[aria-labelledby=ui-buttons] .flex-col > div:nth-child(${row})`;
const hubButtons = (row) => `[data-ui-section=buttons] .flex-col > div:nth-child(${row})`;

/** [label, hc-hr selector, hub selector, properties] */
const pairs = [
    ['sheet section', 'section[aria-labelledby=ui-status]', '[data-ui-section=status]', frame],
    ['chip: in progress / active', '[data-testid=ui-tones] [data-tone=work]', '[data-testid=ui-tones] [data-tone=active]', box],
    ['chip: done / good', '[data-testid=ui-tones] [data-tone=done]', '[data-testid=ui-tones] [data-tone=good]', box],
    ['chip: needs you / warn', '[data-testid=ui-tones] [data-tone=attn]', '[data-testid=ui-tones] [data-tone=warn]', box],
    ['chip: stopped / neutral', '[data-testid=ui-tones] [data-tone=stop]', '[data-testid=ui-tones] [data-tone=neutral]', box],
    ['tag: late / critical', '.hc-tag--late', '[data-ui-section=tags] .ui-tag[data-tone=critical]', box],
    ['tag: soft / good', '.hc-tag--soft', '[data-ui-section=tags] .ui-tag[data-tone=good]', box],
    ['button sm: quiet / neutral', `${hrButtons(1)} .hc-btn--quiet`, `${hubButtons(1)} [data-tone=neutral]`, box],
    ['button md: quiet / neutral', `${hrButtons(2)} .hc-btn--quiet`, `${hubButtons(2)} [data-tone=neutral]`, box],
    ['button lg: quiet / neutral', `${hrButtons(3)} .hc-btn--quiet`, `${hubButtons(3)} [data-tone=neutral]`, box],
    ['button md: outline / action', `${hrButtons(2)} .hc-btn--outline`, `${hubButtons(2)} [data-tone=action]`, box],
    ['button: primary', `${hrButtons(4)} .hc-btn--primary:not([disabled])`, `${hubButtons(2)} [data-tone=primary]`, box],
    ['button: primary disabled', `${hrButtons(4)} .hc-btn--primary[disabled]:not([aria-busy])`, `${hubButtons(4)} [data-tone=primary][disabled]`, box],
    ['field label', 'label[for=ui-text]', '[data-ui-section=forms] .form-label', type],
    ['field', '#ui-text', '[data-ui-section=forms] .form-box', box.filter((property) => !['font-weight'].includes(property))],
    ['field: invalid', '#ui-invalid', '[data-ui-section=forms] .form-box[data-invalid]', ['border-top-width', 'border-top-color']],
    ['field: error line', '.hc-err', '[data-ui-section=forms] .form-error', type],
    ['field: disabled', '#ui-disabled', '[data-ui-section=forms] .form-box:has(input:disabled)', ['background-color', 'color']],
    ['choice: chosen', 'section[aria-labelledby=ui-forms] :is(.hc-choice[aria-checked=true], input:checked + .hc-choice, .hc-choice:has(input:checked))', '[data-ui-section=forms] .form-segment[aria-checked=true]', ['border-top-color', 'background-color', 'box-shadow']],
    ['table head', 'section[aria-labelledby=ui-table] th', '[data-ui-section=table] thead', ['background-color']],
    ['table head text', 'section[aria-labelledby=ui-table] th span', '[data-ui-section=table] th', type],
    ['table cell text', 'section[aria-labelledby=ui-table] td div', '[data-ui-section=table] td', ['color', 'font-size']],
    ['card', 'section[aria-labelledby=ui-card-title] > div', '[data-ui-section=card] [data-panel]', frame],
    ['card title', 'section[aria-labelledby=ui-card-title] > div h2', '[data-ui-section=card] [data-panel-title]', type],
    ['empty state', 'section[aria-labelledby=ui-empty] [data-state=empty]', '[data-ui-section=empty] > [data-ui-empty]', frame.filter((property) => property !== 'box-shadow')],
    ['dialog', '[data-testid=confirm-dialog]', 'dialog.modal-shell-confirm[open]', [...frame, 'max-width']],
    ['dialog title', '#confirm-dialog-title', 'dialog.modal-shell-confirm[open] .modal-shell-title', type],
    ['dialog message', '#confirm-dialog-message', 'dialog.modal-shell-confirm[open] .modal-shell-description', type],
    ['dialog icon', '[data-testid=confirm-dialog] > div > span', 'dialog.modal-shell-confirm[open] .confirm-mark', ['width', 'height', 'border-top-left-radius', 'background-color', 'color']],
    ['dialog cancel', '[data-testid=confirm-dialog] .mt-6 > button:first-child', 'dialog.modal-shell-confirm[open] .modal-shell-actions > [data-flux-button]', box],
    ['dialog action', '[data-testid=confirm-dialog-accept]', 'dialog.modal-shell-confirm[open] [data-confirm-action]', box],
    ['empty state title', 'section[aria-labelledby=ui-empty] [data-state=empty] h2', '[data-ui-empty-heading]', type],
];

async function signIn(context, app) {
    const page = await context.newPage();
    await page.goto(app.base + '/login', { waitUntil: 'networkidle2' });
    await page.type('input[type=email]', app.email);
    await page.type('input[type=password]', app.password);
    await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle2' }), page.click('form:has(input[type=password]) button[type=submit]')]);
    if (page.url().includes('/login')) {
        throw new Error(`Sign-in failed at ${app.base}`);
    }
    await page.close();
}

async function read(context, app, theme, selectors) {
    const page = await context.newPage();
    await page.setViewport({ width: 1440, height: 2600 });
    await page.evaluateOnNewDocument((value) => {
        try { localStorage.setItem('hopehr-theme', value); localStorage.setItem('flux.appearance', value); } catch (e) {}
    }, theme);
    await page.goto(app.base + '/_ui', { waitUntil: 'networkidle2', timeout: 45000 }).catch(() => {});
    await new Promise((resolve) => setTimeout(resolve, 1500));
    await page.evaluate(app.openDialog);
    await new Promise((resolve) => setTimeout(resolve, 700));
    const values = await page.evaluate((wanted) => {
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 1;
        const paint = canvas.getContext('2d', { willReadFrequently: true });
        const rgba = (value) => {
            paint.clearRect(0, 0, 1, 1);
            paint.fillStyle = '#000';
            paint.fillStyle = value;
            paint.fillRect(0, 0, 1, 1);
            const [r, g, b, a] = paint.getImageData(0, 0, 1, 1).data;
            return a === 0 ? 'transparent' : `rgba(${r}, ${g}, ${b}, ${(a / 255).toFixed(2)})`;
        };
        return wanted.map(([selector, properties]) => {
            const element = document.querySelector(selector);
            if (!element) {
                return null;
            }
            const style = getComputedStyle(element);
            return Object.fromEntries(properties.map((property) => {
                const value = style.getPropertyValue(property);
                return [property, property.endsWith('color') ? rgba(value) : value];
            }));
        });
    }, selectors);
    const dark = await page.evaluate(() => document.documentElement.classList.contains('dark') || document.documentElement.dataset.theme === 'dark');
    await page.close();
    return { values, dark };
}

function same(property, a, b) {
    if (a === b) {
        return true;
    }
    // Tailwind stacks empty ring layers in front of a shadow; they draw nothing.
    const bare = (value) => value.replace(/rgba\(0, 0, 0, 0\) 0px 0px 0px 0px(, )?/g, '').trim();
    if (property === 'box-shadow' && bare(a) === bare(b)) {
        return true;
    }
    const numbers = (value) => (value.match(/-?\d+(\.\d+)?/g) ?? []).map(Number);
    if (property.endsWith('color') || property === 'box-shadow') {
        const [x, y] = [numbers(a), numbers(b)];
        return x.length === y.length && x.every((value, index) => Math.abs(value - y[index]) <= (index % 4 === 3 ? 0.05 : 4));
    }
    if (/px$/.test(a) && /px$/.test(b)) {
        return Math.abs(parseFloat(a) - parseFloat(b)) <= 1;
    }
    return false;
}

const browser = await puppeteer.launch({ executablePath: chrome, headless: true });
const contexts = { hr: await browser.createBrowserContext(), hub: await browser.createBrowserContext() };
await signIn(contexts.hr, apps.hr);
await signIn(contexts.hub, apps.hub);

const lines = ['# /_ui: hc-hr against the hub', '', `${new Date().toISOString().slice(0, 10)} · hc-hr ${apps.hr.base} · hub ${apps.hub.base}`, ''];
let differences = 0;

for (const theme of ['light', 'dark']) {
    const hr = await read(contexts.hr, apps.hr, theme, pairs.map(([, selector, , properties]) => [selector, properties]));
    const hub = await read(contexts.hub, apps.hub, theme, pairs.map(([, , selector, properties]) => [selector, properties]));
    lines.push(`## ${theme}`, '', `hc-hr dark: ${hr.dark} · hub dark: ${hub.dark}`, '', '| Component | Property | hc-hr | hub |', '| --- | --- | --- | --- |');
    let matched = 0;
    pairs.forEach(([label, , , properties], index) => {
        const [a, b] = [hr.values[index], hub.values[index]];
        if (!a || !b) {
            differences++;
            lines.push(`| ${label} | (element) | ${a ? 'found' : 'missing'} | ${b ? 'found' : 'missing'} |`);
            return;
        }
        const off = properties.filter((property) => !same(property, a[property], b[property]));
        differences += off.length;
        matched += off.length === 0 ? 1 : 0;
        off.forEach((property) => lines.push(`| ${label} | ${property} | \`${a[property]}\` | \`${b[property]}\` |`));
    });
    lines.push('', `${matched} of ${pairs.length} components match in ${theme}.`, '');
}

await browser.close();
const report = lines.join('\n');
if (args.out) {
    fs.writeFileSync(path.resolve(args.out), report + '\n');
}
console.log(report);
process.exit(differences === 0 ? 0 : 1);
