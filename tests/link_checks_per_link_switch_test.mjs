// tests/link_checks_per_link_switch_test.mjs
//
// Issue #23, second report: "there's no checkbox to enable or disable the
// check in the link monitoring". The global switch was on the Integrations
// card all along; what was missing was a visible way to deal with ONE link.
// The only switch was a gear at the far end of a wide table, and a link
// switched off through it left the list for good (the server kept it out),
// so it could never be switched back on.
//
// The engine side (list filter, summary count, the reset on switching back
// on) is covered by tests/link_checks_test.php and link_checks_http_test.php.
// Here it is the wiring of the panel and the words it needs in every
// interface language.
//
// Run: node --test tests/link_checks_per_link_switch_test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';

const src = new URL('../frontend/src/', import.meta.url);
const read = (path) => readFileSync(new URL(path, src), 'utf8');
const panel = read('components/linkchecks/LinkChecksPanel.jsx');
const details = read('components/linkchecks/LinkCheckDetails.jsx');
const card = read('components/linkchecks/LinkChecksSettings.jsx');

const NEW_KEYS = ['colCheck', 'linkOff', 'statusOff', 'checkToggleTitle', 'linkSwitchedOn', 'linkSwitchedOff', 'scopeHint', 'allGoodManage', 'showAllLinks', 'offIntro', 'offIntroUser'];

test('the list asks for the switched-off links too, so they can be switched back on', () => {
    const at = panel.indexOf("axios.get(API_URL, { params: { action: 'link_checks_list'");
    assert.ok(at >= 0, 'the list request is gone');
    const request = panel.slice(at, panel.indexOf('}),', at));
    // Any status: checked and switched-off links. The "Switched off" chip: those alone.
    assert.match(request, /status: status === 'off' \? '' : status/);
    assert.match(request, /enabled: status === 'off' \? '0' : 'all'/);
});

test('the "Switched off" chip is counted from the summary', () => {
    assert.match(panel, /\{ value: 'off', label: t\('linkChecks\.statusOff'\), n: summary\?\.disabled \|\| 0 \}/);
});

test('the checkbox is the first thing of a row, and admins only', () => {
    assert.match(panel, /\.\.\.\(isAdmin \? \[\['check', t\('linkChecks\.colCheck'\)\]\] : \[\]\),/);
    const row = panel.slice(panel.indexOf('{rows.map((row) => {'), panel.indexOf('</tr>', panel.indexOf('{rows.map((row) => {')));
    assert.ok(row.length > 0, 'the row is gone');
    const firstCell = row.slice(row.indexOf('<tr'), row.indexOf('whitespace-nowrap text-xs'));
    assert.match(firstCell, /\{isAdmin && \([\s\S]*<input\s+type="checkbox"\s+checked=\{row\.is_enabled\}/);
    // The checkbox cell does not open the row's card.
    assert.match(firstCell, /onClick=\{\(e\) => e\.stopPropagation\(\)\}/);
    assert.match(firstCell, /title=\{summary\?\.enabled === false \? t\('linkChecks\.featureOff'\) : t\('linkChecks\.checkToggleTitle'\)\}/);
    assert.match(firstCell, /onChange=\{\(e\) => toggleLink\(row, e\.target\.checked\)\}/);
});

test('one click saves that one link through save_link_check and says so', () => {
    assert.match(panel, /const toggleLink = async \(row, on\) => \{[\s\S]*?axios\.post\(API_URL, \{ id: row\.id, is_enabled: on \}, \{ params: \{ action: 'save_link_check' \} \}\)/);
    assert.match(panel, /t\(on \? 'linkChecks\.linkSwitchedOn' : 'linkChecks\.linkSwitchedOff', \{ name: row\.label \}\)/);
});

test('a switched-off link stays in view as "not checked", never as a verdict', () => {
    assert.match(panel, /const off = !row\.is_enabled;/);
    assert.match(panel, /\{off \? \([\s\S]*?t\('linkChecks\.linkOff'\)[\s\S]*?\) : \([\s\S]*?<StatusPill status=\{row\.status\} \/>/);
    assert.match(panel, /\{off \? '' : reasonText\(t, row\.error_code, row\)\}/);
    assert.match(panel, /\{off \? '' : agoText\(t, row\.next_check_at_ts\)\}/);
    // Nothing to book for a link that is not checked.
    assert.match(panel, /\{isAdmin && !off && \([\s\S]*?onClick=\{\(\) => checkNow\(\[row\.id\]\)\}/);
    // The chip's view explains itself, to an administrator and to everyone else.
    assert.match(panel, /t\(isAdmin \? 'linkChecks\.offIntro' : 'linkChecks\.offIntroUser'\)/);
});

test('"Nothing needs attention" tells an administrator where single links are dealt with', () => {
    assert.match(panel, /\{allGood && isAdmin && \([\s\S]*?t\('linkChecks\.allGoodManage'\)[\s\S]*?onClick=\{\(\) => setStatus\(''\)\}[\s\S]*?t\('linkChecks\.showAllLinks'\)/);
});

test("a switched-off link's card opens, says so and keeps the settings button", () => {
    assert.match(details, /action: 'link_checks_list', id: checkId, status: '', enabled: 'all'/);
    assert.match(details, /\{off \? \([\s\S]*?t\('linkChecks\.linkOff'\)[\s\S]*?\) : \([\s\S]*?<StatusPill status=\{row\.status\} \/>/);
    assert.match(details, /\{canCheck && !off && \(/);
    assert.match(details, /\{onEdit && \([\s\S]*?t\('linkChecks\.settings'\)/);
});

test('the Integrations card says where a single link is switched off', () => {
    assert.match(card, /t\('linkChecks\.scopeHint'\)/);
});

test('every word of the per-link switch exists in every interface language', async () => {
    const dir = new URL('locales/', src);
    const files = readdirSync(dir).filter((f) => f.endsWith('.js')).sort();
    assert.ok(files.includes('en.js'), 'frontend/src/locales/en.js not found');

    const englishKeys = Object.keys((await import(new URL('en.js', dir).href)).default.linkChecks).sort();
    for (const key of NEW_KEYS) assert.ok(englishKeys.includes(key), `en.js lacks linkChecks.${key}`);

    for (const file of files) {
        const dict = (await import(new URL(file, dir).href)).default;
        for (const key of NEW_KEYS) {
            assert.equal(typeof dict.linkChecks?.[key], 'string', `${file}: linkChecks.${key}`);
            assert.ok(dict.linkChecks[key].trim().length > 0, `${file}: linkChecks.${key} is empty`);
        }
        // The notices name the link.
        for (const key of ['linkSwitchedOn', 'linkSwitchedOff']) {
            assert.ok(dict.linkChecks[key].includes('{name}'), `${file}: linkChecks.${key} lost its {name}`);
        }
        if (file !== 'en.js') assert.deepEqual(Object.keys(dict.linkChecks).sort(), englishKeys, `${file}: linkChecks keys differ from en.js`);
    }
});
