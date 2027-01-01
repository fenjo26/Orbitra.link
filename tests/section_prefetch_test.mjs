// Menu hover prefetch: loads after a pause on one item, never while passing over.
// Usage: node tests/section_prefetch_test.mjs
import assert from 'node:assert/strict';
import { PREFETCH_DELAY_MS, connectionAllowsPrefetch, createSectionPrefetcher } from '../frontend/src/utils/sectionPrefetch.js';

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const calls = [];
let fail = false;
let connection;
const loader = (name) => async () => { calls.push(name); if (fail) throw new Error('gone'); };
const loaders = { a: [loader('a')], b: [loader('b')], c: [loader('frame'), loader('c')] };
const prefetch = createSectionPrefetcher((tab) => loaders[tab] || [], () => connection);
const hover = async (tab, ms) => { const h = prefetch.handlers(tab); h.onMouseEnter(); await wait(ms); h.onMouseLeave(); };

for (const tab of ['a', 'b', 'c', 'a', 'b']) await hover(tab, 20);
await wait(PREFETCH_DELAY_MS + 50);
assert.deepEqual(calls, [], 'sweeping across the menu loads nothing');

await hover('a', PREFETCH_DELAY_MS + 50);
await hover('a', PREFETCH_DELAY_MS + 50);
assert.deepEqual(calls, ['a'], 'a pause loads that section, once');

await hover('c', PREFETCH_DELAY_MS + 50);
assert.deepEqual(calls, ['a', 'frame', 'c'], 'an admin section loads with its frame');

connection = { saveData: true, effectiveType: '4g' };
await hover('b', PREFETCH_DELAY_MS + 50);
assert.equal(calls.length, 3, 'Save-Data: nothing');
connection = undefined;

fail = true;
await hover('b', PREFETCH_DELAY_MS + 50);
assert.equal(prefetch.isRunning(), false, 'a failed prefetch is finished');
fail = false;
await hover('b', PREFETCH_DELAY_MS + 50);
assert.equal(calls.filter((c) => c === 'b').length, 2, 'and may be tried again');
await hover('dashboard', PREFETCH_DELAY_MS + 50);

assert.equal(connectionAllowsPrefetch({ effectiveType: '4g' }), true);
assert.equal(connectionAllowsPrefetch({ effectiveType: '3g' }), false);
assert.equal(connectionAllowsPrefetch({ effectiveType: 'slow-2g' }), false);
assert.equal(connectionAllowsPrefetch(undefined), true);
console.log('section prefetch: ok');
