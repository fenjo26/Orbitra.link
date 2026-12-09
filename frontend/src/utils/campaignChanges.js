// Campaign change log (issue #27): shared pieces for the editor tab, the
// quick "record a change" dialog and the chart markers.
//
// Markers are placed by the chart's own period keys ('Y-m-d H:00:00',
// 'Y-m-d', 'Y-m' / 'Y-m-01'), compared with each change's local time that the
// API computes in the same timezone the chart was asked for — so a change at
// 23:40 lands on its own day, not the next one in UTC.

import { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { CHANGE_CATEGORY_COLORS, useStatusColorResolver } from './conversionTypesStore.js';

export const CHANGE_CATEGORIES = ['bid', 'creative', 'landing', 'offer', 'stream', 'budget', 'geo', 'targeting', 'external', 'other'];

// Default marker colours; a user's own pick (the legend in the change log)
// wins through useChangeColor / the 'cat:<category>' personal colours.
export const CATEGORY_COLORS = CHANGE_CATEGORY_COLORS;

// Fallback labels; the UI asks t('campaignChanges.cat_<id>') first.
export const CATEGORY_FALLBACK = {
    bid: 'Bid / CPC',
    creative: 'Creative',
    landing: 'Landing',
    offer: 'Offer',
    stream: 'Stream',
    budget: 'Budget',
    geo: 'GEO',
    targeting: 'Targeting',
    external: 'In the ad account',
    other: 'Other',
    auto: 'Automatic',
};

export const categoryLabel = (t, id) => t(`campaignChanges.cat_${id}`, CATEGORY_FALLBACK[id] || id);

export const changeColorKey = (item) => `cat:${item?.kind === 'auto' ? 'auto' : (CATEGORY_COLORS[item?.category] ? item.category : 'other')}`;

/** Default colour of an entry (no personal override). */
export const changeColor = (item) => CATEGORY_COLORS[changeColorKey(item).slice(4)];

/** (item) => colour with the user's own category colours applied. */
export const useChangeColor = () => {
    const resolve = useStatusColorResolver();
    return (item) => resolve(changeColorKey(item)).color;
};

// --- placing on the chart ---------------------------------------------------

/**
 * Index of the chart bucket a change falls into, or -1 when it is outside
 * the chart. `keys` are the chart's period keys in order.
 */
// Monthly keys come as 'Y-m' (Analytics) or 'Y-m-01' (the dashboard's
// this-year chart) — the latter looks exactly like a day.
const isMonthly = (keys, granularity) => {
    if (granularity === 'month') return true;
    if (granularity) return false;
    const ks = keys.map(String);
    if (ks.every((k) => /^\d{4}-\d{2}$/.test(k))) return true;
    return ks.length >= 2 && ks.every((k) => /^\d{4}-\d{2}-01$/.test(k));
};

export const bucketIndex = (keys, localTime, granularity = null) => {
    if (!Array.isArray(keys) || !keys.length || !localTime) return -1;
    const k0 = String(keys[0]);
    let len;
    if (/^\d{4}-\d{2}-\d{2} \d{2}/.test(k0)) len = 13; // hourly: 'Y-m-d H'
    else if (/^\d{4}-\d{2}(-\d{2})?$/.test(k0)) len = isMonthly(keys, granularity) ? 7 : 10;
    else return -1; // day-of-week and other shapes: no time axis
    const want = String(localTime).slice(0, len);
    for (let i = 0; i < keys.length; i++) {
        if (String(keys[i]).slice(0, len) === want) return i;
    }
    return -1;
};

const dateOf = (key) => {
    const m = /^(\d{4})-(\d{2})(?:-(\d{2}))?/.exec(String(key || ''));
    if (!m) return null;
    return `${m[1]}-${m[2]}-${m[3] || '01'}`;
};

/** Local Y-m-d bounds covering the chart's keys. */
export const keysRange = (keys, granularity = null) => {
    if (!Array.isArray(keys) || !keys.length) return null;
    const from = dateOf(keys[0]);
    const lastKey = String(keys[keys.length - 1]);
    let to = dateOf(lastKey);
    if (!from || !to) return null;
    if (/^\d{4}-\d{2}(-\d{2})?$/.test(lastKey) && isMonthly(keys, granularity)) {
        // A monthly bucket runs to the month's last day.
        const [y, m] = to.split('-').map(Number);
        to = new Date(Date.UTC(y, m, 0)).toISOString().slice(0, 10);
    }
    return { from, to };
};

const SHOW_KEY = 'orbitra_chart_changes';

/** The "Changes" toggle on charts, remembered per browser. */
export const useShowChangeMarkers = () => {
    const [show, setShow] = useState(() => {
        try { return localStorage.getItem(SHOW_KEY) !== '0'; } catch { return true; }
    });
    const update = (v) => {
        setShow(v);
        try { localStorage.setItem(SHOW_KEY, v ? '1' : '0'); } catch { /* storage unavailable */ }
    };
    return [show, update];
};

/**
 * Fetch the timeline for a chart and turn it into markers.
 * query: { campaignIds?: number[], timezone?: string }
 */
// includeAuto: tracker actions (rules, rotation, toggles) — on for a
// one-campaign chart; on a chart of many campaigns they would bury the
// manual entries under grey lines, so the caller passes false there.
export const useChangeMarkers = (keys, { campaignIds = null, offerIds = null, landingIds = null, sourceIds = null, timezone = '', enabled = true, granularity = null, includeAuto = true } = {}) => {
    const range = useMemo(() => keysRange(keys, granularity), [keys, granularity]);
    // Each list narrows the chart's markers to those objects (a chart
    // filtered by offers shows those offers' changes); none = everything.
    const idsKey = [['campaign', campaignIds], ['offer', offerIds], ['landing', landingIds], ['source', sourceIds]]
        .filter(([, ids]) => Array.isArray(ids) && ids.length)
        .map(([type, ids]) => `${type}_ids=${ids.join(',')}`)
        .join('&');
    const [items, setItems] = useState([]);
    const colorOf = useChangeColor();
    const colorSig = [...CHANGE_CATEGORIES, 'auto'].map((c) => colorOf({ category: c, kind: c === 'auto' ? 'auto' : 'manual' })).join(',');
    useEffect(() => {
        // Disabled or no time axis: the memo below already yields no markers.
        if (!enabled || !range) return undefined;
        let cancelled = false;
        const p = new URLSearchParams({ action: 'campaign_changes', entity_type: 'all', date_from: range.from, date_to: range.to, limit: '1000' });
        if (idsKey) idsKey.split('&').forEach((kv) => { const [k, v] = kv.split('='); p.append(k, v); });
        if (timezone) p.append('timezone', timezone);
        if (!includeAuto) p.append('auto', '0');
        axios.get(`/api.php?${p.toString()}`)
            .then((res) => {
                if (!cancelled) setItems(res?.data?.status === 'success' ? (res.data.data?.items || []) : []);
            })
            .catch(() => { if (!cancelled) setItems([]); });
        return () => { cancelled = true; };
    }, [enabled, range, idsKey, timezone, includeAuto]);

    return useMemo(() => {
        if (!enabled) return [];
        const byIndex = new Map();
        items.forEach((it) => {
            const idx = bucketIndex(keys, it.local_time, granularity);
            if (idx < 0) return;
            if (!byIndex.has(idx)) byIndex.set(idx, []);
            byIndex.get(idx).push(it);
        });
        return [...byIndex.entries()].map(([index, list]) => {
            const manual = list.filter((i) => i.kind !== 'auto');
            const cats = new Set(manual.map((i) => i.category));
            return {
                index,
                items: list.map((i) => ({ ...i, color: colorOf(i) })),
                // One category in the bucket: its colour. Several (two
                // campaigns changed different things that day): the theme's
                // text colour and a count — never one entry's colour
                // standing for all. Tracker actions only: grey, dotted.
                color: cats.size === 1 ? colorOf(manual[0]) : manual.length ? null : colorOf(list[0]),
                mixed: cats.size > 1,
                auto: manual.length === 0,
            };
        });
    // colorOf is a new function every render; the memo keys on the colours
    // it resolves to instead (colorSig), so a palette pick redraws the markers.
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [items, keys, enabled, granularity, colorSig]);
};

// --- Chart.js plugin --------------------------------------------------------

const truncate = (s, n) => (s.length > n ? s.slice(0, n - 1) + '…' : s);

/**
 * Vertical lines at the change buckets, a flag at the top of each, and a
 * tooltip drawn on hover over the flag. Options (plugins.changeMarkers):
 *   { markers: [{index, items, color, auto}], formatItem: (item) => string }
 */
export const changeMarkersPlugin = {
    id: 'changeMarkers',
    afterDatasetsDraw(chart, _args, opts) {
        const markers = opts?.markers || [];
        if (!markers.length) return;
        const x = chart.scales.x;
        const area = chart.chartArea;
        if (!x || !area) return;
        const ctx = chart.ctx;
        ctx.save();
        chart.$changeFlags = [];
        // A mixed bucket wears the theme's text colour (white on dark, near
        // black on light): unlike the primary colour, it never passes for one
        // of the categories. Its count is printed in the card colour.
        let mixedColor = '#e5e7eb';
        let cardColor = '#111827';
        try {
            const cs = getComputedStyle(document.documentElement);
            mixedColor = cs.getPropertyValue('--color-text-primary').trim() || mixedColor;
            cardColor = cs.getPropertyValue('--color-bg-card').trim() || cardColor;
        } catch { /* no DOM */ }
        markers.forEach((m0) => {
            const m = m0.color ? m0 : { ...m0, color: mixedColor };
            const px = x.getPixelForValue(m.index);
            if (!Number.isFinite(px) || px < area.left - 1 || px > area.right + 1) return;
            ctx.beginPath();
            ctx.setLineDash(m.auto ? [2, 3] : [5, 4]);
            ctx.lineWidth = m.auto ? 1 : 1.5;
            ctx.strokeStyle = m.color;
            ctx.globalAlpha = m.auto ? 0.6 : 0.85;
            ctx.moveTo(px, area.top + 8);
            ctx.lineTo(px, area.bottom);
            ctx.stroke();
            ctx.setLineDash([]);
            ctx.globalAlpha = 1;
            // Flag: a dot with the count when several changes share a bucket.
            const r = m.items.length > 1 ? 7 : 5;
            ctx.beginPath();
            ctx.fillStyle = m.color;
            ctx.arc(px, area.top + 4, r, 0, Math.PI * 2);
            ctx.fill();
            if (m.items.length > 1) {
                ctx.fillStyle = m0.color ? '#fff' : cardColor;
                ctx.font = 'bold 9px system-ui, sans-serif';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(String(Math.min(m.items.length, 99)), px, area.top + 4.5);
            }
            chart.$changeFlags.push({ x: px, y: area.top + 4, r: Math.max(r, 8), m: m0 });
        });

        const hover = chart.$changeHover;
        if (hover) {
            const fmt = opts.formatItem || ((it) => it.title);
            const shown = hover.m.items.slice(0, 8);
            const lines = shown.map((it) => truncate(fmt(it), 72));
            if (hover.m.items.length > 8) lines.push(`+${hover.m.items.length - 8}`);
            ctx.font = '11px system-ui, sans-serif';
            const w = Math.min(420, Math.max(...lines.map((l) => ctx.measureText(l).width)) + 26);
            const h = lines.length * 15 + 10;
            let bx = hover.x + 10;
            if (bx + w > chart.width - 4) bx = hover.x - 10 - w;
            const by = hover.y + 10;
            ctx.fillStyle = 'rgba(17, 24, 39, 0.92)';
            ctx.beginPath();
            if (ctx.roundRect) ctx.roundRect(bx, by, w, h, 6);
            else ctx.rect(bx, by, w, h);
            ctx.fill();
            ctx.fillStyle = '#f9fafb';
            ctx.textAlign = 'left';
            ctx.textBaseline = 'top';
            lines.forEach((l, i) => {
                // Each line wears its own category colour: in a mixed bucket
                // the dot says which change is which.
                if (shown[i]?.color) {
                    ctx.fillStyle = shown[i].color;
                    ctx.beginPath();
                    ctx.arc(bx + 10, by + 12 + i * 15, 3.5, 0, Math.PI * 2);
                    ctx.fill();
                }
                ctx.fillStyle = '#f9fafb';
                ctx.fillText(l, bx + 18, by + 6 + i * 15);
            });
        }
        ctx.restore();
    },
    // beforeEvent, not afterEvent: over a flag the event stops here, so the
    // metric tooltip of the same column never opens on top of the change's.
    beforeEvent(chart, args, opts) {
        const e = args.event;
        if (!['mousemove', 'mouseout', 'click'].includes(e.type)) return undefined;
        const flags = chart.$changeFlags || [];
        const hit = e.type === 'mouseout' ? null
            : flags.find((f) => Math.abs(e.x - f.x) <= f.r && Math.abs(e.y - f.y) <= f.r + 2) || null;
        if ((chart.$changeHover?.m || null) !== (hit?.m || null)) {
            chart.$changeHover = hit;
            if (chart.canvas) chart.canvas.style.cursor = hit ? 'pointer' : '';
            if (hit && chart.tooltip?.setActiveElements) chart.tooltip.setActiveElements([], { x: 0, y: 0 });
            chart.draw();
        }
        if (!hit) return undefined;
        if (e.type === 'click' && typeof opts?.onClick === 'function') opts.onClick(hit.m);
        return false;
    },
};

// --- what an editor save changed --------------------------------------------

const num = (v) => (v === null || v === undefined || v === '' ? null : Number(v));

const streamItems = (st, key) => {
    const list = st?.schema_custom?.[key];
    if (!Array.isArray(list)) return new Map();
    return new Map(list.map((x) => [String(x.id), num(x.weight)]));
};

/**
 * The material differences between two saves of the campaign form, as
 * proposed change-log entries [{category, title, stream_id}]. Pure; names come
 * from the lookups. Cosmetic edits (names, notes, filters text) are ignored.
 */
export const diffCampaignForm = (before, after, { offerName = (id) => `#${id}`, landingName = (id) => `#${id}`, t = (k, f) => f } = {}) => {
    if (!before || !after) return [];
    const out = [];
    if (String(before.cost_model || '') !== String(after.cost_model || '') || num(before.cost_value) !== num(after.cost_value)) {
        const was = `${before.cost_model || ''} ${num(before.cost_value) ?? ''}`.trim();
        const now = `${after.cost_model || ''} ${num(after.cost_value) ?? ''}`.trim();
        out.push({ category: 'bid', title: `${t('campaignChanges.diffCost', 'Cost')}: ${was} → ${now}`, payload: { field: 'cost', old: was, new: now } });
    }
    if (String(before.state || '') !== String(after.state || '') && after.state) {
        out.push({ category: 'other', title: `${t('campaignChanges.diffState', 'State')}: ${before.state || '—'} → ${after.state}`, payload: { field: 'state', old: before.state, new: after.state } });
    }
    const bStreams = new Map((before.streams || []).map((s) => [String(s.id), s]));
    const aStreams = new Map((after.streams || []).map((s) => [String(s.id), s]));
    (after.streams || []).forEach((s) => {
        const id = String(s.id);
        const prev = bStreams.get(id);
        const streamId = /^\d+$/.test(id) ? Number(id) : null;
        const sName = s.name || `#${id}`;
        if (!prev) {
            out.push({ category: 'stream', title: `${t('campaignChanges.diffStreamAdded', 'Stream added')}: ${sName}`, stream_id: null });
            return;
        }
        if (Boolean(Number(prev.is_active ?? 1)) !== Boolean(Number(s.is_active ?? 1))) {
            out.push({
                category: 'stream', stream_id: streamId,
                title: `${sName}: ${Number(s.is_active ?? 1) ? t('campaignChanges.diffOn', 'on') : t('campaignChanges.diffOff', 'off')}`,
            });
        }
        if (num(prev.weight) !== num(s.weight) && prev.weight !== undefined && s.weight !== undefined) {
            out.push({ category: 'stream', stream_id: streamId, title: `${sName}: ${t('campaignChanges.diffWeight', 'weight')} ${num(prev.weight) ?? '—'} → ${num(s.weight) ?? '—'}` });
        }
        [['offers', 'offer', offerName], ['landings', 'landing', landingName]].forEach(([key, cat, nameOf]) => {
            const was = streamItems(prev, key);
            const now = streamItems(s, key);
            const parts = [];
            now.forEach((w, oid) => {
                if (!was.has(oid)) parts.push(`+${nameOf(oid)}`);
                else if (was.get(oid) !== w) parts.push(`${nameOf(oid)} ${was.get(oid) ?? '—'}→${w ?? '—'}%`);
            });
            was.forEach((_w, oid) => { if (!now.has(oid)) parts.push(`−${nameOf(oid)}`); });
            if (parts.length) out.push({ category: cat, stream_id: streamId, title: `${sName}: ${parts.join(', ')}` });
        });
        if (String(prev.schema_type || '') !== String(s.schema_type || '') || String(prev.action_payload || '') !== String(s.action_payload || '')) {
            if (!out.some((o) => o.stream_id === streamId && (o.category === 'offer' || o.category === 'landing'))) {
                out.push({ category: 'stream', stream_id: streamId, title: `${sName}: ${t('campaignChanges.diffSchema', 'destination changed')}` });
            }
        }
    });
    bStreams.forEach((s, id) => {
        if (!aStreams.has(id)) out.push({ category: 'stream', title: `${t('campaignChanges.diffStreamRemoved', 'Stream removed')}: ${s.name || `#${id}`}` });
    });
    return out.map((o) => ({ ...o, title: o.title.length > 200 ? o.title.slice(0, 199) + '…' : o.title }));
};

// --- API --------------------------------------------------------------------

export const saveChange = (payload) => axios.post('/api.php?action=campaign_change_save', payload);
export const deleteChange = (entityType, entityId, id) => axios.post('/api.php?action=campaign_change_delete', { entity_type: entityType, entity_id: entityId, id });

export const CHANGE_ENTITIES = ['campaign', 'offer', 'landing', 'source'];
const ENTITY_FALLBACK = { campaign: 'Campaign', offer: 'Offer', landing: 'Landing', source: 'Traffic source', all: 'All' };
export const entityLabel = (t, type) => t(`campaignChanges.entity_${type}`, ENTITY_FALLBACK[type] || type);

/** "Offer «X»: title" for a chart tooltip; campaigns keep just their name. */
export const formatChangeLine = (t, it) => {
    const name = it.entity_name || (it.entity_id ? `#${it.entity_id}` : '');
    const who = !name ? '' : (it.entity_type && it.entity_type !== 'campaign' ? `${entityLabel(t, it.entity_type)} ${name}: ` : `${name}: `);
    return `${String(it.local_time || '').slice(5, 16)} · ${who}${it.title}`;
};

/** A click on a chart flag: a campaign opens its editor on the log; any other object opens its log. */
export const openChangeFromChart = (m) => {
    const it = m.items.find((x) => x.kind !== 'auto') || m.items[0];
    if (!it) return;
    if ((it.entity_type || 'campaign') === 'campaign') {
        window.dispatchEvent(new CustomEvent('orbitra:open-campaign', { detail: { id: it.entity_id || it.campaign_id, tab: 'changes' } }));
    } else {
        window.dispatchEvent(new CustomEvent('orbitra:open-change-log', { detail: { entityType: it.entity_type, entityId: it.entity_id, name: it.entity_name } }));
    }
};

/** CSV of the impact table (UTF-8 BOM so Excel reads Cyrillic). */
export const impactCsv = (rows, t) => {
    const esc = (v) => {
        const s = v === null || v === undefined ? '' : String(v);
        return /[",\n;]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
    };
    const head = ['time', 'category', 'title', 'note', 'author', 'window_hours',
        'clicks_before', 'clicks_after', 'conv_before', 'conv_after', 'cr_before', 'cr_after', 'cr_delta_pct',
        'approve_before', 'approve_after', 'epc_before', 'epc_after', 'epc_delta_pct', 'roi_before', 'roi_after', 'roi_delta_pp',
        'profit_before', 'profit_after', 'settling', 'low_sample'];
    const lines = [head.join(',')];
    rows.forEach(({ change: c, impact: i }) => {
        lines.push([
            c.local_time, categoryLabel(t, c.category), c.title, c.note, c.author, i.window_hours,
            i.before.clicks, i.after.clicks, i.before.conversions, i.after.conversions, i.before.cr, i.after.cr, i.delta.cr,
            i.before.approve, i.after.approve, i.before.epc, i.after.epc, i.delta.epc, i.before.roi, i.after.roi, i.delta.roi,
            i.before.profit, i.after.profit, i.settling ? 1 : 0, i.low_sample ? 1 : 0,
        ].map(esc).join(','));
    });
    return '\uFEFF' + lines.join('\n');
};
