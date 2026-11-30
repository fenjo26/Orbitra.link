import test from 'node:test';
import assert from 'node:assert/strict';
import { pwaLandingUrl, pwaPreviewUrl } from '../frontend/src/utils/pwaUrl.js';

// The address an operator pastes into an ad campaign for a PWA landing.
//
// A domain bound to a PWA is the app's address: the binding serves the store
// page from "/" (install sheet, root-scoped service worker, organic click),
// and the editor's own hint says so. Until 2026-11-30 the link still carried
// the /lander/<slug>/ path on a bound domain (https://crash.org.ru/lander/x/),
// which read as "the binding did nothing" — the operator picked the domain and
// still got the lander path. Mirrors orbitraPwaPublicUrl() in api.php.
test('a bound domain makes the link the domain root', () => {
    assert.equal(pwaLandingUrl('testtets', 7, 'crash.org.ru'), 'https://crash.org.ru/');
});

test('a domain without a binding falls back to the panel origin and the lander path', () => {
    // No window in this run: the origin part is empty, the path is what matters.
    assert.equal(pwaLandingUrl('testtets', 7, null), '/lander/testtets/');
    assert.equal(pwaLandingUrl('testtets', 7, ''), '/lander/testtets/');
});

test('a missing slug falls back to the numeric id, and nothing at all gives no link', () => {
    assert.equal(pwaLandingUrl('', 7, 'crash.org.ru'), 'https://crash.org.ru/');
    assert.equal(pwaLandingUrl('', 7, null), '/lander/7/');
    assert.equal(pwaLandingUrl('', 0, null), '');
});

test('the slug is URL-encoded in the lander path', () => {
    assert.equal(pwaLandingUrl('my app', 7, null), '/lander/my%20app/');
});

// A binding may keep the domain root free and show the PWA by its own path
// on the domain instead (domains.pwa_root = 0) — the operator's choice in the
// editor, so a site or a campaign can own the root above the PWA.
test('a PWA shown by its own path on a bound domain links to the path on that domain', () => {
    assert.equal(pwaLandingUrl('testtets', 7, 'crash.org.ru', true), 'https://crash.org.ru/lander/testtets/');
    assert.equal(pwaLandingUrl('', 7, 'crash.org.ru', true), 'https://crash.org.ru/lander/7/');
});

test('the path mode without a binding changes nothing: the panel lander path', () => {
    assert.equal(pwaLandingUrl('testtets', 7, null, true), '/lander/testtets/');
});

// The preview is deliberately NOT the public link: it is the panel's own
// lander path, which always works even before a freshly bound domain has SSL.
test('the preview address stays on the lander path with a cache-busting stamp', () => {
    assert.match(pwaPreviewUrl('testtets', 7), /^\/lander\/testtets\/\?_preview=\d+$/);
    assert.match(pwaPreviewUrl('', 7), /^\/lander\/7\/\?_preview=\d+$/);
});
