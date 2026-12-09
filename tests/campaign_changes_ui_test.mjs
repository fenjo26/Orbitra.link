import test from 'node:test';
import assert from 'node:assert/strict';
import { bucketIndex, keysRange, diffCampaignForm, impactCsv } from '../frontend/src/utils/campaignChanges.js';

// Change log (issue #27), the pure half of the UI: where a change lands on a
// chart, what range the chart asks for, and what an editor save offers to
// record.

test('a change lands on its own bucket for hourly, daily and monthly charts', () => {
    const hours = ['2026-12-09 00:00:00', '2026-12-09 01:00:00', '2026-12-09 13:00:00'];
    assert.equal(bucketIndex(hours, '2026-12-09 13:13:00'), 2);
    assert.equal(bucketIndex(hours, '2026-12-09 02:59:00'), -1);
    const days = ['2026-12-03', '2026-12-04', '2026-12-05'];
    assert.equal(bucketIndex(days, '2026-12-04 23:40:00'), 1); // local time, not the next UTC day
    assert.equal(bucketIndex(days, '2026-12-06 00:10:00'), -1);
    assert.equal(bucketIndex(['2026-11', '2026-12'], '2026-12-31 10:00:00'), 1);
    // The dashboard's this-year chart keys months as 'Y-m-01'.
    assert.equal(bucketIndex(['2026-11-01', '2026-12-01'], '2026-11-15 10:00:00'), 0);
    assert.equal(bucketIndex(['2026-12-01'], '2026-12-15 10:00:00', 'month'), 0);
    assert.equal(bucketIndex(['2026-12-01'], '2026-12-15 10:00:00', 'day'), -1);
});

test('day-of-week charts have no time axis', () => {
    assert.equal(bucketIndex(['0', '1', '2'], '2026-12-09 10:00:00'), -1);
});

test('the requested range covers the chart', () => {
    assert.deepEqual(keysRange(['2026-12-09 00:00:00', '2026-12-09 23:00:00']), { from: '2026-12-09', to: '2026-12-09' });
    assert.deepEqual(keysRange(['2026-12-03', '2026-12-09']), { from: '2026-12-03', to: '2026-12-09' });
    assert.deepEqual(keysRange(['2026-01', '2026-02']), { from: '2026-01-01', to: '2026-02-28' });
    assert.deepEqual(keysRange(['2026-01-01', '2026-12-01']), { from: '2026-01-01', to: '2026-12-31' });
    assert.equal(keysRange([]), null);
});

const base = {
    id: 7, cost_model: 'CPC', cost_value: 0.12, state: 'active', name: 'C',
    streams: [
        { id: 11, name: 'Main', type: 'regular', is_active: 1, weight: 50, schema_type: 'redirect', action_payload: '',
            schema_custom: { offers: [{ id: 1, weight: 100 }], landings: [] } },
        { id: 12, name: 'Test', type: 'regular', is_active: 1, weight: 50, schema_type: 'redirect', action_payload: '',
            schema_custom: { offers: [{ id: 2, weight: 100 }], landings: [] } },
    ],
};
const clone = (o) => JSON.parse(JSON.stringify(o));
const names = { offerName: (id) => ({ 1: 'Gel', 2: 'Caps', 3: 'Drops' }[id] || `#${id}`) };

test('a save that changed nothing material proposes nothing', () => {
    const after = clone(base);
    after.name = 'Renamed';
    after.notes = 'x';
    assert.deepEqual(diffCampaignForm(base, after, names), []);
});

test('cost, weights, offers and streams are proposed with readable titles', () => {
    const after = clone(base);
    after.cost_value = 0.15;
    after.streams[0].weight = 70;
    after.streams[1].weight = 30;
    after.streams[0].schema_custom.offers = [{ id: 1, weight: 50 }, { id: 3, weight: 50 }];
    after.streams[1].is_active = 0;
    after.streams.push({ id: 'temp_1', name: 'New', type: 'regular', is_active: 1, schema_custom: { offers: [], landings: [] } });
    const d = diffCampaignForm(base, after, names);
    const titles = d.map((x) => x.title);
    assert.ok(titles.includes('Cost: CPC 0.12 → CPC 0.15'), titles.join(' | '));
    assert.ok(titles.includes('Main: weight 50 → 70'));
    assert.ok(titles.includes('Main: Gel 100→50%, +Drops'));
    assert.ok(titles.includes('Test: off'));
    assert.ok(titles.includes('Stream added: New'));
    assert.equal(d.find((x) => x.title.startsWith('Cost')).category, 'bid');
    assert.equal(d.find((x) => x.title.startsWith('Main: Gel')).category, 'offer');
    assert.equal(d.find((x) => x.title.startsWith('Main: Gel')).stream_id, 11);
});

test('a removed stream is proposed', () => {
    const after = clone(base);
    after.streams = after.streams.slice(0, 1);
    assert.deepEqual(diffCampaignForm(base, after, names).map((x) => x.title), ['Stream removed: Test']);
});

test('the impact CSV opens with a BOM and escapes text', () => {
    const csv = impactCsv([{
        change: { local_time: '2026-12-09 10:00:00', category: 'bid', title: 'CPC, "raised"', note: null, author: 'a' },
        impact: { window_hours: 72, before: { clicks: 1, conversions: 0, cr: 0, approve: null, epc: 0, roi: null, profit: 0 },
            after: { clicks: 2, conversions: 1, cr: 50, approve: 100, epc: 1, roi: 10, profit: 1 },
            delta: { cr: null, epc: null, roi: null }, settling: true, low_sample: true },
    }], (k, f) => f);
    assert.equal(csv.charCodeAt(0), 0xfeff);
    assert.ok(csv.includes('"CPC, ""raised"""'));
});

test('a chart line names the object; campaigns keep just their name', async () => {
    const { formatChangeLine } = await import('../frontend/src/utils/campaignChanges.js');
    const t = (k, f) => f;
    assert.equal(formatChangeLine(t, { local_time: '2026-12-09 13:13:00', entity_type: 'campaign', entity_name: 'UA gel', title: 'CPC up' }), '12-09 13:13 · UA gel: CPC up');
    assert.equal(formatChangeLine(t, { local_time: '2026-12-09 13:13:00', entity_type: 'offer', entity_name: 'Gel COD', title: 'Payout 20' }), '12-09 13:13 · Offer Gel COD: Payout 20');
    assert.equal(formatChangeLine(t, { local_time: '2026-12-09 13:13:00', entity_type: 'source', entity_id: 4, title: 'x' }), '12-09 13:13 · Traffic source #4: x');
});
