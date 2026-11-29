// tests/link_checks_settings_card_test.mjs
//
// The "Link Monitoring" card of Integrations (LinkChecksSettings.jsx) shows
// its form only after GET link_checks_settings succeeds. A failed request
// used to be swallowed: the card kept its header and an endless spinner, with
// no message and no retry (issue #23 — "empty panel"). Now every failure is
// turned into words by loadFailure() and put on screen with a Retry button,
// and the two sentences exist in every interface language.
//
// Run: node --test tests/link_checks_settings_card_test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { loadFailure } from '../frontend/src/components/linkchecks/reason.js';

const src = new URL('../frontend/src/', import.meta.url);
const card = readFileSync(new URL('components/linkchecks/LinkChecksSettings.jsx', src), 'utf8');

test('our own 403 (JSON body) is a refusal, not a failure to retry', () => {
    assert.deepEqual(loadFailure({ status: 403, data: { status: 'error', message: 'Forbidden' } }), { forbidden: true, text: '' });
});

test('a 403 without our JSON body is reported like any other failure', () => {
    // A gateway's block page in front of the tracker.
    assert.deepEqual(loadFailure({ status: 403, data: '<html>Attention Required! | Cloudflare</html>' }), { forbidden: false, text: 'HTTP 403' });
    assert.deepEqual(loadFailure({ status: 403 }), { forbidden: false, text: 'HTTP 403' });
    assert.deepEqual(loadFailure({ status: 403, data: null }), { forbidden: false, text: 'HTTP 403' });
});

test('a server failure shows the server\'s message, else its status', () => {
    const message = 'SQLSTATE[HY000]: General error: 5 database is locked';
    assert.deepEqual(loadFailure({ status: 500, data: { status: 'error', message } }), { forbidden: false, text: message });
    // An HTML error page is a string to axios: nothing to quote, the status will do.
    assert.deepEqual(loadFailure({ status: 500, data: '<b>Fatal error</b>: Allowed memory size…' }), { forbidden: false, text: 'HTTP 500' });
    assert.deepEqual(loadFailure({ status: 524, data: '' }), { forbidden: false, text: 'HTTP 524' });
    assert.deepEqual(loadFailure({ status: 502 }), { forbidden: false, text: 'HTTP 502' });
});

test('no answer at all is still a failure, with nothing to print under the sentence', () => {
    assert.deepEqual(loadFailure(undefined), { forbidden: false, text: '' });
    assert.deepEqual(loadFailure(null), { forbidden: false, text: '' });
    assert.deepEqual(loadFailure({}), { forbidden: false, text: '' });
});

test('a 200 whose body is not a success is a failure too', () => {
    assert.deepEqual(loadFailure({ status: 200, data: { status: 'error', message: 'Something went wrong' } }), { forbidden: false, text: 'Something went wrong' });
    // PHP warnings printed ahead of the JSON leave a string body: "HTTP 200"
    // would only puzzle the user, so the sentence stands alone.
    assert.deepEqual(loadFailure({ status: 200, data: '<br /><b>Warning</b>: Undefined variable $x' }), { forbidden: false, text: '' });
});

test('the server\'s message is used as is, trimmed', () => {
    assert.equal(loadFailure({ status: 500, data: { message: '  database is locked \n' } }).text, 'database is locked');
    assert.equal(loadFailure({ status: 500, data: { message: '   ' } }).text, 'HTTP 500');
});

test('the card reports a failed load instead of spinning forever', () => {
    const start = card.indexOf('const load = useCallback(async (withForm) => {');
    assert.ok(start >= 0, 'load() not found');
    const end = card.indexOf('}, []);', start);
    assert.ok(end > start, 'end of load() not found');
    const load = card.slice(start, end);

    // Both ways a request can fail end in the error state; nothing is swallowed.
    assert.match(load, /if \(res\.data\?\.status !== 'success'\) \{\s*setLoadError\(loadFailure\(res\)\);\s*return;/);
    assert.match(load, /catch \(err\) \{[\s\S]*setLoadError\(loadFailure\(err\.response\)\);/);
    assert.doesNotMatch(load, /catch \{\s*\}/);

    // The spinner means "still loading" and nothing else.
    const waitingAt = card.indexOf('if (!form) {');
    const failedAt = card.indexOf('const forbidden = loadError.forbidden;');
    assert.ok(waitingAt >= 0 && failedAt > waitingAt, 'the waiting/failed branches are gone');
    const waiting = card.slice(waitingAt, failedAt);
    assert.match(waiting, /if \(loadError === null\) \{[\s\S]*animate-spin/);

    // The failure is said in words, with the reason and a way out.
    const formAt = card.indexOf('<div className="space-y-4" style={{ maxWidth: 860 }}>', failedAt);
    assert.ok(formAt > failedAt, 'the form is gone');
    const failed = card.slice(failedAt, formAt);
    assert.match(failed, /role="alert"/);
    assert.match(failed, /t\(forbidden \? 'linkChecks\.settingsAdminOnly' : 'linkChecks\.settingsLoadFailed'\)/);
    assert.match(failed, /\{!forbidden && loadError\.text !== '' && \(/);
    assert.match(failed, /\{!forbidden && \([\s\S]*setLoadError\(null\); load\(true\);[\s\S]*t\('common\.retry'\)/);
    // The list of checks stays one click away in either state.
    assert.match(failed, /openLinkChecks\(\)/);
});

test('both sentences and the Retry button exist in every interface language', async () => {
    const dir = new URL('locales/', src);
    const files = readdirSync(dir).filter((f) => f.endsWith('.js')).sort();
    assert.ok(files.includes('en.js'), 'frontend/src/locales/en.js not found');

    // Same set of link-check strings as the English table.
    const englishKeys = Object.keys((await import(new URL('en.js', dir).href)).default.linkChecks).sort();
    assert.ok(englishKeys.includes('settingsLoadFailed') && englishKeys.includes('settingsAdminOnly'), 'en.js lacks the new sentences');

    for (const file of files) {
        const dict = (await import(new URL(file, dir).href)).default;
        for (const key of ['settingsLoadFailed', 'settingsAdminOnly']) {
            assert.equal(typeof dict.linkChecks?.[key], 'string', `${file}: linkChecks.${key}`);
            assert.ok(dict.linkChecks[key].trim().length > 0, `${file}: linkChecks.${key} is empty`);
        }
        assert.equal(typeof dict.common?.retry, 'string', `${file}: common.retry`);
        if (file !== 'en.js') assert.deepEqual(Object.keys(dict.linkChecks).sort(), englishKeys, `${file}: linkChecks keys differ from en.js`);
    }
});
