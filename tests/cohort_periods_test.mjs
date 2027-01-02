// Cohort matrix: calendar columns, their totals, month under an age cell.
// Usage: node tests/cohort_periods_test.mjs
import assert from 'node:assert/strict';
import { calendarColumns, calendarTotals, labelToPeriod, periodToLabel, shiftLabel } from '../frontend/src/utils/cohortPeriods.js';

assert.equal(labelToPeriod('2026-10', 'month'), 2026 * 12 + 10, 'same number as the server');
assert.equal(labelToPeriod('2026-Q4', 'quarter'), 2026 * 4 + 4, 'same number as the server');
for (const l of ['2026-01', '2026-11', '2026-12', '2027-01']) assert.equal(periodToLabel(labelToPeriod(l, 'month'), 'month'), l);
for (const l of ['2026-Q1', '2026-Q4']) assert.equal(periodToLabel(labelToPeriod(l, 'quarter'), 'quarter'), l);
assert.equal(shiftLabel('2026-10', 3, 'month'), '2027-01', 'over the new year');
assert.equal(shiftLabel('2026-Q4', 1, 'quarter'), '2027-Q1');
assert.equal(shiftLabel('broken', 1, 'month'), '');

const row = (cohort_label, period_index, o) => ({ cohort_label, period_index, clicks: 0, conversions: 0, converting_clicks: 0, revenue: 0, real_revenue: 0, cost: 0, profit: 0, campaigns_active: 1, ...o });
const rows = [
    row('2026-10', 0, { revenue: 217.96, profit: 217.96 }),
    row('2026-10', 2, { clicks: 100, conversions: 9, converting_clicks: 3, revenue: 500, cost: 100, profit: 400, real_revenue: 200 }),
    row('2026-12', 0, { clicks: 100, conversions: 1, converting_clicks: 1, revenue: 100, cost: 300, profit: -200 }),
];
assert.deepEqual(calendarColumns(rows, 'month'), ['2026-10', '2026-11', '2026-12'], 'a month without data keeps its column');
assert.deepEqual(calendarColumns([row('2024-01', 30, {})], 'month'), ['2026-07'], 'an old cohort does not add empty years in front');
assert.deepEqual(calendarColumns([], 'month'), []);
const dec = calendarTotals(rows, 'month')['2026-12'];
assert.equal(dec.revenue, 600);
assert.equal(dec.roi, 50, 'ROI from the sums, not the average of 400% and -67%');
assert.equal(dec.real_roi, -50);
assert.equal(dec.cr, 2, 'clicks that converted, not events');
assert.equal(dec.campaigns_active, 2);
assert.equal(calendarTotals(rows, 'month')['2026-11'], undefined);
console.log('OK: cohort periods');
