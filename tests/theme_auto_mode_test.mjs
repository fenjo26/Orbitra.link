// Run: node --test tests/theme_auto_mode_test.mjs
//
// Auto light/dark (frontend/src/utils/themeMode.js): by default the chosen
// palette's light or dark half follows the OS; light/dark pin it; the navbar
// sun/moon is a manual pick that ends auto mode; a custom theme has no
// halves and is never touched.
import test from 'node:test';
import assert from 'node:assert/strict';
import {
    MODE_KEY,
    PREF_KEY,
    RETURN_KEY,
    getModePref,
    setModePref,
    syncModeWithPref,
    toggleNightMode,
    twinFor,
} from '../frontend/src/utils/themeMode.js';

const memoryStorage = (init = {}) => {
    const data = new Map(Object.entries(init));
    return {
        getItem: (k) => (data.has(k) ? data.get(k) : null),
        setItem: (k, v) => data.set(k, String(v)),
        removeItem: (k) => data.delete(k),
    };
};

test('auto is the default, unknown values read as auto', () => {
    assert.equal(getModePref(memoryStorage()), 'auto');
    assert.equal(getModePref(memoryStorage({ [PREF_KEY]: 'garbage' })), 'auto');
    assert.equal(getModePref(memoryStorage({ [PREF_KEY]: 'dark' })), 'dark');
});

test('twinFor picks the half of the pair', () => {
    assert.equal(twinFor('cobalt', true), 'cobalt-dark');
    assert.equal(twinFor('cobalt-dark', false), 'cobalt');
    assert.equal(twinFor('terminal', false), 'terminal-light');
    assert.equal(twinFor('light', true), 'dark');
    assert.equal(twinFor('dark', true), 'dark');
    assert.equal(twinFor('custom', true), 'custom');
});

test('auto follows the system, keeping the palette', () => {
    const s = memoryStorage({ [MODE_KEY]: 'cobalt' });
    assert.equal(syncModeWithPref(s, true), true);
    assert.equal(s.getItem(MODE_KEY), 'cobalt-dark');
    assert.equal(syncModeWithPref(s, true), false, 'no change when already matching');
    assert.equal(syncModeWithPref(s, false), true);
    assert.equal(s.getItem(MODE_KEY), 'cobalt');
});

test('a fresh install with a dark system gets the dark default', () => {
    const s = memoryStorage();
    syncModeWithPref(s, true);
    assert.equal(s.getItem(MODE_KEY), 'dark');
});

test('manual light/dark pins the half whatever the system says', () => {
    const s = memoryStorage({ [MODE_KEY]: 'indigo' });
    setModePref('dark', s, false);
    assert.equal(s.getItem(MODE_KEY), 'indigo-dark');
    assert.equal(syncModeWithPref(s, false), false, 'system light does not undo manual dark');
    assert.equal(s.getItem(MODE_KEY), 'indigo-dark');
    setModePref('auto', s, false);
    assert.equal(s.getItem(MODE_KEY), 'indigo');
});

test('custom theme is never switched', () => {
    const s = memoryStorage({ [MODE_KEY]: 'custom' });
    assert.equal(syncModeWithPref(s, true), false);
    assert.equal(s.getItem(MODE_KEY), 'custom');
});

test('the navbar toggle ends auto mode', () => {
    const s = memoryStorage({ [MODE_KEY]: 'canary-dark' });
    assert.equal(toggleNightMode(s), 'canary');
    assert.equal(s.getItem(PREF_KEY), 'light');
    // The next system change no longer undoes the click.
    assert.equal(syncModeWithPref(s, true), false);
    assert.equal(s.getItem(MODE_KEY), 'canary');
});

test('toggle from custom keeps its return path under a manual pref', () => {
    const s = memoryStorage({ [MODE_KEY]: 'custom', orbitra_custom_colors: JSON.stringify({ '--color-bg-main': '#ffffff' }) });
    assert.equal(toggleNightMode(s), 'dark');
    assert.equal(s.getItem(PREF_KEY), 'dark');
    assert.equal(s.getItem(RETURN_KEY), 'custom');
    syncModeWithPref(s, false);
    assert.equal(s.getItem(MODE_KEY), 'dark', 'manual dark holds');
    assert.equal(toggleNightMode(s), 'custom');
});
