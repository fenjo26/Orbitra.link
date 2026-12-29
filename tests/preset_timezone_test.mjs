import test from 'node:test';
import assert from 'node:assert/strict';
import { presetDatesIn } from '../frontend/src/utils/presetDates.js';

// Presets follow the timezone picked in the panel, not the computer's clock.
const now = new Date('2026-12-29T21:32:00Z');
const at = (preset, tz, week = 1, when = now) => {
    const r = presetDatesIn(preset, tz, week, when);
    return `${r.from}..${r.to}`;
};

test('21:32 UTC on Dec 29 is already Dec 30 in Bangkok', () => {
    assert.equal(at('today', 'Asia/Bangkok'), '2026-12-30..2026-12-30');
    assert.equal(at('today', 'UTC'), '2026-12-29..2026-12-29');
    assert.equal(at('yesterday', 'Asia/Bangkok'), '2026-12-29..2026-12-29');
    assert.equal(at('last7Days', 'Asia/Bangkok'), '2026-12-24..2026-12-30');
    assert.equal(at('last30Days', 'Asia/Bangkok'), '2026-12-01..2026-12-30');
});

test('a timezone behind UTC stays on the previous day', () => {
    assert.equal(at('today', 'America/New_York', 1, new Date('2026-12-30T03:00:00Z')), '2026-12-29..2026-12-29');
});

test('month and week roll over in the timezone', () => {
    const newYear = new Date('2026-12-31T18:00:00Z');
    assert.equal(at('thisMonth', 'Asia/Bangkok', 1, newYear), '2027-01-01..2027-01-01');
    assert.equal(at('previousMonth', 'Asia/Bangkok', 1, newYear), '2026-12-01..2026-12-31');
    assert.equal(at('thisMonth', 'UTC', 1, newYear), '2026-12-01..2026-12-31');
    assert.equal(at('thisWeek', 'Asia/Bangkok', 1), '2026-12-28..2026-12-30');
    assert.equal(at('thisWeek', 'Asia/Bangkok', 0), '2026-12-27..2026-12-30');
});

test('custom has no dates of its own', () => {
    assert.equal(presetDatesIn('custom', 'UTC', 1, now), null);
});
