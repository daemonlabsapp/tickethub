// Takes the website's screenshots from a locally seeded TicketHub, in light and
// dark, through the Chrome DevTools Protocol. No packages needed (Node 22+).
//   node capture.mjs <base url> <out dir> [regex of names to retake]
// Set CHROME to the browser's path if it isn't in the default Windows place.
// See README.md in this folder for how to prepare the database first.
import { spawn } from 'node:child_process';
import { mkdirSync, mkdtempSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const BASE = process.argv[2].replace(/\/$/, '');
const OUT = process.argv[3];
const ONLY = process.argv[4] ? new RegExp(process.argv[4]) : null;
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const PROFILE = mkdtempSync(join(tmpdir(), 'tickethub-shots-'));
const PORT = 9333;
const PASSWORD = 'password'; // the demo seeder's password for every seeded account

const accounts = {
  agent: 'maya.ortiz@tickethub.co',
  req: 'jordan.whitfield@tickethub.co',
};

const palette = `
  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true }));
  await new Promise(r => setTimeout(r, 400));
  const i = document.activeElement;
  if (i && i.tagName === 'INPUT') { i.value = 'vpn'; i.dispatchEvent(new Event('input', { bubbles: true })); }
  await new Promise(r => setTimeout(r, 900));`;

export const shots = [
  { name: 'dashboard', as: 'agent', path: '/app/dashboard' },
  { name: 'queue', as: 'agent', path: '/app/tickets' },
  { name: 'ticket', as: 'agent', path: '/app/tickets/INC-2098' },
  { name: 'problems', as: 'agent', path: '/app/problems' },
  { name: 'changes', as: 'agent', path: '/app/changes' },
  { name: 'assets', as: 'agent', path: '/app/assets' },
  { name: 'kb', as: 'agent', path: '/app/kb' },
  { name: 'reports', as: 'agent', path: '/app/reports' },
  { name: 'palette', as: 'agent', path: '/app/dashboard', js: palette },
  { name: 'admin-sla', as: 'agent', path: '/app/admin/sla' },
  { name: 'admin-rules', as: 'agent', path: '/app/admin/rules' },
  { name: 'admin-branding', as: 'agent', path: '/app/admin/branding' },
  { name: 'portal', as: 'req', path: '/portal' },
  { name: 'portal-catalog', as: 'req', path: '/portal/catalog', js: `
    const b = document.querySelector('button[data-modal^="catalog-"]');
    if (!b) throw new Error('no Request button');
    b.click();
    await new Promise(r => setTimeout(r, 900));` },
  { name: 'portal-ticket', as: 'req', path: '/portal/tickets/INC-2097' },
  { name: 'portal-kb', as: 'req', path: '/portal/kb/1' },
  { name: 'portal-phone', as: 'req', path: '/portal', w: 390, h: 844, scale: 2, mobile: true },
];

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

mkdirSync(OUT, { recursive: true });
const chrome = spawn(CHROME, [
  '--headless=new', `--remote-debugging-port=${PORT}`, `--user-data-dir=${PROFILE}`,
  '--hide-scrollbars', '--no-first-run', '--no-default-browser-check', '--force-color-profile=srgb',
  '--font-render-hinting=none', 'about:blank',
], { stdio: 'ignore' });

let wsUrl;
for (let i = 0; i < 50 && !wsUrl; i++) {
  try { wsUrl = (await (await fetch(`http://127.0.0.1:${PORT}/json/version`)).json()).webSocketDebuggerUrl; } catch { await sleep(200); }
}
const ws = new WebSocket(wsUrl);
await new Promise((r) => ws.addEventListener('open', r, { once: true }));

let seq = 0;
const pending = new Map();
const waiters = [];
ws.addEventListener('message', (ev) => {
  const msg = JSON.parse(ev.data);
  if (msg.id && pending.has(msg.id)) {
    const { resolve, reject } = pending.get(msg.id);
    pending.delete(msg.id);
    msg.error ? reject(new Error(JSON.stringify(msg.error))) : resolve(msg.result);
  } else if (msg.method) {
    for (const w of [...waiters]) if (w.method === msg.method && w.session === msg.sessionId) { waiters.splice(waiters.indexOf(w), 1); w.resolve(msg.params); }
  }
});
const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
  const id = ++seq;
  pending.set(id, { resolve, reject });
  ws.send(JSON.stringify({ id, method, params, sessionId }));
});
const once = (method, session, timeout = 20000) => new Promise((resolve, reject) => {
  const w = { method, session, resolve };
  waiters.push(w);
  setTimeout(() => { const i = waiters.indexOf(w); if (i >= 0) { waiters.splice(i, 1); reject(new Error('timeout ' + method)); } }, timeout);
});

async function page() {
  const { browserContextId } = await send('Target.createBrowserContext');
  const { targetId } = await send('Target.createTarget', { url: 'about:blank', browserContextId });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  await send('Page.enable', {}, sessionId);
  await send('Runtime.enable', {}, sessionId);
  return sessionId;
}
async function go(s, url) {
  const loaded = once('Page.loadEventFired', s);
  await send('Page.navigate', { url }, s);
  await loaded;
}
async function evaluate(s, expression) {
  const r = await send('Runtime.evaluate', { expression: `(async () => { ${expression} })()`, awaitPromise: true, returnByValue: true }, s);
  if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text);
  return r.result.value;
}
async function size(s, shot) {
  await send('Emulation.setDeviceMetricsOverride', {
    width: shot.w || 1440, height: shot.h || 900, deviceScaleFactor: shot.scale || 1, mobile: !!shot.mobile,
  }, s);
  await send('Emulation.setTouchEmulationEnabled', { enabled: !!shot.mobile }, s);
}

const sessions = {};
for (const [who, email] of Object.entries(accounts)) {
  const s = await page();
  await size(s, {});
  await go(s, BASE + '/login');
  const submitted = once('Page.loadEventFired', s);
  await evaluate(s, `
    document.querySelector('#login-email').value = ${JSON.stringify(email)};
    document.querySelector('#login-password').value = ${JSON.stringify(PASSWORD)};
    document.querySelector('#login-email').form.submit();`);
  await submitted;
  const where = await evaluate(s, 'return location.pathname');
  if (where.startsWith('/login')) throw new Error('sign-in failed for ' + who);
  sessions[who] = s;
  console.log('signed in', who, '→', where);
}

for (const theme of ['light', 'dark']) {
  for (const shot of shots) {
    if (ONLY && !ONLY.test(shot.name)) continue;
    const s = sessions[shot.as];
    await size(s, shot);
    await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: theme }] }, s);
    await go(s, BASE + shot.path);
    await evaluate(s, `localStorage.setItem('th-theme', '${theme}')`);
    await go(s, BASE + shot.path);
    await evaluate(s, `await document.fonts.ready; await new Promise(r => setTimeout(r, 1200));`);
    if (shot.js) await evaluate(s, shot.js);
    const status = await evaluate(s, 'return document.title');
    const { data } = await send('Page.captureScreenshot', { format: 'webp', quality: 90 }, s);
    const file = `${shot.name}${theme === 'dark' ? '-dark' : ''}.webp`;
    writeFileSync(join(OUT, file), Buffer.from(data, 'base64'));
    console.log(file, '·', status);
  }
}

ws.close();
chrome.kill();
await sleep(500);
try { rmSync(PROFILE, { recursive: true, force: true }); } catch { // Chrome may still hold a file; the temp folder is cleaned up anyway.
}
