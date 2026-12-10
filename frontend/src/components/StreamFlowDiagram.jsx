import React, { useMemo, useState } from 'react';

// Flow diagram of a campaign's routing, drawn from the streams as configured
// and the traffic of the selected period (campaign_stream_stats&flow=1):
// campaign → streams (in their order) → landings → offers / actions.
// A ribbon's width is its share of the campaign's traffic; a configured route
// that carried nothing in the period is a thin dashed line. With "offer after
// the click", landing → offer ribbons are real transitions, so the gap
// between a landing's way in and its ways out is its click-through.

const TYPE_COLOR = { intercepting: '#f97316', regular: '#3b82f6', fallback: '#94a3b8', other: '#a1a1aa' };
const NODE_W = 214;
const NODE_H = 46;
const GAP = 14;
const MAX_RIBBON = NODE_H - 10;
const VIEW_W = 1000;
const PAD = 16;

const ACTION_LABEL = {
    not_found: ['logs.dirNotFound', '404 Not Found'],
    forbidden: ['logs.dirForbidden', '403 Forbidden'],
    server_error: ['logs.dirServerError', '500 Server Error'],
    unavailable: ['logs.dirUnavailable', '503 Unavailable'],
    show_text: ['logs.dirShowText', 'Text shown'],
    show_html: ['logs.dirShowHtml', 'HTML shown'],
    do_nothing: ['logs.dirDoNothing', 'Empty response'],
    to_campaign: ['logs.dirToCampaign', 'To campaign #{id}'],
};

const clip = (text, n = 26) => {
    const s = String(text ?? '');
    return s.length > n ? s.slice(0, n - 1) + '…' : s;
};

/** Where a stream's hits go when they reach neither a landing nor an offer. */
function terminalOf(stream, t) {
    const sc = stream.schema_custom || {};
    if (stream.schema_type === 'action') {
        const raw = String(stream.action_payload || '');
        const [type, payload = ''] = raw.includes(':') ? [raw.slice(0, raw.indexOf(':')), raw.slice(raw.indexOf(':') + 1)] : [raw, ''];
        const [key, fallback] = ACTION_LABEL[type] || ACTION_LABEL[raw ? 'show_html' : 'do_nothing'];
        return { key: `x:${type || 'do_nothing'}:${type === 'to_campaign' ? payload : ''}`, label: t(key, fallback, { id: payload }).replace('{id}', payload) };
    }
    if (stream.schema_type === 'redirect' && (sc.redirect_mode === 'direct_url' || sc.direct_url)) {
        return { key: 'x:direct', label: t('editor.flowDirectUrl') };
    }
    if (stream.schema_type === 'cloak') {
        return { key: 'x:safe', label: t('editor.flowSafePage') };
    }
    return { key: 'x:none', label: t('editor.flowNoOffer') };
}

function buildModel({ streams, stats, offers, landings, campaignName, t }) {
    const nodes = new Map();
    const edges = new Map();
    const offerName = (id) => offers.find(o => String(o.id) === String(id))?.name || `#${id}`;
    const landingName = (id) => landings.find(l => String(l.id) === String(id))?.name || `#${id}`;
    const addNode = (key, col, extra) => {
        if (!nodes.has(key)) nodes.set(key, { key, col, visitors: 0, conversions: 0, order: nodes.size, ...extra });
        return nodes.get(key);
    };
    const addEdge = (from, to, visitors = 0, conversions = 0, color = null) => {
        const k = `${from}|${to}`;
        const e = edges.get(k) || { from, to, visitors: 0, conversions: 0, configured: false, color };
        e.visitors += visitors;
        e.conversions += conversions;
        if (visitors === 0) e.configured = true;
        if (color && !e.color) e.color = color;
        edges.set(k, e);
    };

    const total = Number(stats?.total || 0);
    addNode('c', 0, { label: campaignName || '—', kind: 'campaign', visitors: total });

    const streamKeyById = new Map();
    streams.forEach((s, idx) => {
        const key = `s:${s.id ?? idx}`;
        const st = stats?.streams?.[s.id] || null;
        const type = TYPE_COLOR[s.type] ? s.type : 'regular';
        addNode(key, 1, {
            label: s.name || `#${idx + 1}`, kind: 'stream', idx, type, active: Number(s.is_active ?? 1) === 1,
            visitors: st?.visitors || 0, conversions: st?.conversions || 0, bots: st?.bots || 0,
        });
        streamKeyById.set(String(s.id), key);
        addEdge('c', key, st?.visitors || 0, st?.conversions || 0, TYPE_COLOR[type]);

        // Configured routes (drawn even without traffic).
        const sc = s.schema_custom || {};
        const color = TYPE_COLOR[type];
        const offerIds = (sc.offers || []).map(o => o?.id ?? o).filter(Boolean);
        if (offerIds.length === 0 && Number(s.offer_id) > 0) offerIds.push(s.offer_id);
        const landingIds = (sc.landings || []).map(l => l?.id ?? l).filter(Boolean);
        if (s.schema_type === 'landing_offer' || (s.schema_type === 'cloak' && landingIds.length > 0)) {
            landingIds.forEach(lid => {
                addNode(`l:${lid}`, 2, { label: landingName(lid), kind: 'landing' });
                addEdge(key, `l:${lid}`, 0, 0, color);
                offerIds.forEach(oid => {
                    addNode(`o:${oid}`, 3, { label: offerName(oid), kind: 'offer' });
                    addEdge(`l:${lid}`, `o:${oid}`, 0, 0, null);
                });
            });
        }
        if ((s.schema_type === 'redirect' && !(sc.redirect_mode === 'direct_url' || sc.direct_url))
            || (s.schema_type === 'landing_offer' && landingIds.length === 0)
            || (s.schema_type === 'cloak' && landingIds.length === 0)) {
            offerIds.forEach(oid => {
                addNode(`o:${oid}`, 3, { label: offerName(oid), kind: 'offer' });
                addEdge(key, `o:${oid}`, 0, 0, color);
            });
        }
        if (['action', 'cloak'].includes(s.schema_type) || (s.schema_type === 'redirect' && (sc.redirect_mode === 'direct_url' || sc.direct_url))) {
            const term = terminalOf(s, t);
            addNode(term.key, 3, { label: term.label, kind: 'terminal' });
            addEdge(key, term.key, 0, 0, color);
        }
    });
    if (stats?.other?.visitors > 0) {
        addNode('s:other', 1, { label: t('editor.flowDeletedStreams'), kind: 'stream', type: 'other', active: true, visitors: stats.other.visitors, conversions: stats.other.conversions || 0 });
        addEdge('c', 's:other', stats.other.visitors, stats.other.conversions || 0, TYPE_COLOR.other);
    }

    // Observed traffic, edge by edge.
    const streamById = new Map(streams.map(s => [String(s.id), s]));
    (stats?.flow || []).forEach(f => {
        const sKey = streamKeyById.get(String(f.stream_id)) || 's:other';
        if (!nodes.has(sKey)) {
            addNode('s:other', 1, { label: t('editor.flowDeletedStreams'), kind: 'stream', type: 'other', active: true });
        }
        const color = TYPE_COLOR[nodes.get(sKey)?.type] || TYPE_COLOR.regular;
        const v = Number(f.visitors || 0);
        const c = Number(f.conversions || 0);
        if (f.landing_id > 0) {
            const lKey = `l:${f.landing_id}`;
            addNode(lKey, 2, { label: landingName(f.landing_id), kind: 'landing' });
            addEdge(sKey, lKey, v, c, color);
            if (f.offer_id > 0) {
                addNode(`o:${f.offer_id}`, 3, { label: offerName(f.offer_id), kind: 'offer' });
                addEdge(lKey, `o:${f.offer_id}`, v, c, null);
            }
        } else if (f.offer_id > 0) {
            addNode(`o:${f.offer_id}`, 3, { label: offerName(f.offer_id), kind: 'offer' });
            addEdge(sKey, `o:${f.offer_id}`, v, c, color);
        } else {
            const stream = streamById.get(String(f.stream_id));
            const term = stream ? terminalOf(stream, t) : { key: 'x:none', label: t('editor.flowNoOffer') };
            addNode(term.key, 3, { label: term.label, kind: 'terminal' });
            addEdge(sKey, term.key, v, c, color);
        }
    });

    // Landing / offer / terminal totals come from what flows into them.
    nodes.forEach(n => {
        if (n.kind === 'landing' || n.kind === 'offer' || n.kind === 'terminal') {
            n.visitors = 0;
            n.conversions = 0;
        }
    });
    edges.forEach(e => {
        const to = nodes.get(e.to);
        if (to && to.kind !== 'stream' && to.kind !== 'campaign') {
            to.visitors += e.visitors;
            to.conversions += e.conversions;
        }
    });
    nodes.forEach(n => {
        if (n.kind === 'landing') {
            n.out = 0;
            edges.forEach(e => { if (e.from === n.key) n.out += e.visitors; });
        }
    });
    return { nodes, edges: [...edges.values()], total };
}

function layout(model) {
    const hasLandings = [...model.nodes.values()].some(n => n.col === 2);
    const colOf = (n) => (!hasLandings && n.col === 3 ? 2 : n.col);
    const colCount = hasLandings ? 4 : 3;
    const columns = Array.from({ length: colCount }, () => []);
    model.nodes.forEach(n => columns[colOf(n)].push(n));
    const tallest = Math.max(...columns.map(c => c.length));
    const height = PAD * 2 + tallest * NODE_H + (tallest - 1) * GAP;
    const xStep = (VIEW_W - PAD * 2 - NODE_W) / (colCount - 1);
    const place = (col, i) => {
        const colH = col.length * NODE_H + (col.length - 1) * GAP;
        const y0 = (height - colH) / 2;
        col.forEach((n, j) => {
            n.x = PAD + i * xStep;
            n.y = y0 + j * (NODE_H + GAP);
        });
    };
    // Column by column, left to right: campaign and streams keep their order;
    // every later node sits at the traffic-weighted height of what feeds it
    // (configured-only routes weigh little), so ribbons cross as little as
    // possible and a long stream → offer ribbon is not drawn under a landing.
    place(columns[0], 0);
    place(columns[1], 1);
    for (let i = 2; i < colCount; i++) {
        const center = new Map();
        columns[i].forEach(n => {
            let sum = 0;
            let weight = 0;
            model.edges.forEach(e => {
                const src = model.nodes.get(e.from);
                if (e.to !== n.key || !src || colOf(src) >= i) return;
                const w = e.visitors > 0 ? e.visitors : 0.01;
                sum += (src.y + NODE_H / 2) * w;
                weight += w;
            });
            center.set(n.key, weight > 0 ? sum / weight : Number.MAX_SAFE_INTEGER);
        });
        columns[i].sort((a, b) => (center.get(a.key) - center.get(b.key)) || (b.visitors - a.visitors) || (a.order - b.order));
        place(columns[i], i);
    }
    return { height };
}

export default function StreamFlowDiagram({ streams, stats, offers = [], landings = [], campaignName, onOpenStream, t }) {
    const [hover, setHover] = useState(null);
    const model = useMemo(
        () => buildModel({ streams, stats, offers, landings, campaignName, t }),
        [streams, stats, offers, landings, campaignName, t]
    );
    const { height } = useMemo(() => layout(model), [model]);
    const fmt = (n) => Number(n || 0).toLocaleString();
    const pct = (n) => (model.total > 0 ? Math.round((n * 1000) / model.total) / 10 : 0);
    const width = (v) => (model.total > 0 && v > 0 ? Math.max(1.5, (MAX_RIBBON * v) / model.total) : 0);

    // Stack ribbons at both ends, ordered by the other end's height, so they
    // leave and enter a node side by side instead of piling up in its middle.
    const ribbons = useMemo(() => {
        const out = new Map();
        const inn = new Map();
        const live = model.edges.filter(e => e.visitors > 0 && model.nodes.has(e.from) && model.nodes.has(e.to));
        live.forEach(e => {
            if (!out.has(e.from)) out.set(e.from, []);
            if (!inn.has(e.to)) inn.set(e.to, []);
            out.get(e.from).push(e);
            inn.get(e.to).push(e);
        });
        const offsets = new Map();
        const stack = (list, endKey, side) => {
            list.sort((a, b) => model.nodes.get(a[endKey]).y - model.nodes.get(b[endKey]).y);
            const sum = list.reduce((acc, e) => acc + width(e.visitors), 0);
            let y = -sum / 2;
            list.forEach(e => {
                const w = width(e.visitors);
                offsets.set(`${side}:${e.from}|${e.to}`, y + w / 2);
                y += w;
            });
        };
        out.forEach(list => stack(list, 'to', 'out'));
        inn.forEach(list => stack(list, 'from', 'in'));
        return model.edges
            .filter(e => model.nodes.has(e.from) && model.nodes.has(e.to))
            .map(e => {
                const a = model.nodes.get(e.from);
                const b = model.nodes.get(e.to);
                const live = e.visitors > 0;
                const y1 = a.y + NODE_H / 2 + (live ? offsets.get(`out:${e.from}|${e.to}`) || 0 : 0);
                const y2 = b.y + NODE_H / 2 + (live ? offsets.get(`in:${e.from}|${e.to}`) || 0 : 0);
                const x1 = a.x + NODE_W;
                const x2 = b.x;
                const mid = (x1 + x2) / 2;
                return { ...e, live, d: `M${x1},${y1} C${mid},${y1} ${mid},${y2} ${x2},${y2}`, w: live ? width(e.visitors) : 1 };
            })
            // Thin ones on top so a big ribbon never hides them.
            .sort((p, q) => q.w - p.w);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [model, height]);

    const nodeSub = (n) => {
        const parts = [t('editor.flowVisits', { n: fmt(n.visitors) })];
        if (model.total > 0 && n.kind !== 'campaign') parts.push(`${pct(n.visitors)}%`);
        if (n.kind === 'landing' && n.visitors > 0) parts.push(t('editor.flowCtr', { pct: Math.round((n.out * 1000) / n.visitors) / 10 }));
        if (n.conversions > 0) parts.push(t('editor.flowConv', { n: fmt(n.conversions) }));
        return parts.join(' · ');
    };
    const edgeTitle = (e) => {
        const a = model.nodes.get(e.from);
        const b = model.nodes.get(e.to);
        return `${a.label} → ${b.label}\n${e.live ? `${t('editor.flowVisits', { n: fmt(e.visitors) })} (${pct(e.visitors)}%)${e.conversions ? ' · ' + t('editor.flowConv', { n: fmt(e.conversions) }) : ''}` : t('editor.flowLegendConfigured')}`;
    };
    const dim = (key) => hover && hover !== key && !model.edges.some(e => (e.from === hover && e.to === key) || (e.to === hover && e.from === key));

    return (
        <div className="space-y-2">
            {model.total === 0 && (
                <div className="text-xs px-3 py-2 rounded-xl" style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-muted)', border: '1px dashed var(--color-border)' }}>
                    {t('editor.flowNoTraffic')}
                </div>
            )}
            <div className="rounded-2xl overflow-x-auto" style={{ border: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-card)' }}>
                <svg viewBox={`0 0 ${VIEW_W} ${height}`} width="100%" style={{ minWidth: 720, display: 'block' }} role="img" aria-label={t('editor.viewFlow')}>
                    {ribbons.map(r => (
                        <path
                            key={`${r.from}|${r.to}`}
                            d={r.d}
                            fill="none"
                            stroke={r.color || 'var(--color-primary)'}
                            strokeOpacity={r.live ? (hover && (r.from === hover || r.to === hover) ? 0.65 : hover ? 0.12 : 0.38) : 0.5}
                            strokeWidth={r.w}
                            strokeDasharray={r.live ? undefined : '4 4'}
                        >
                            <title>{edgeTitle(r)}</title>
                        </path>
                    ))}
                    {[...model.nodes.values()].map(n => {
                        const accent = n.kind === 'stream' ? TYPE_COLOR[n.type] : n.kind === 'campaign' ? 'var(--color-primary)' : n.kind === 'terminal' ? 'var(--color-text-muted)' : n.kind === 'landing' ? '#8b5cf6' : '#10b981';
                        const clickable = n.kind === 'stream' && n.idx !== undefined && onOpenStream;
                        return (
                            <g
                                key={n.key}
                                transform={`translate(${n.x},${n.y})`}
                                opacity={(n.kind === 'stream' && !n.active) || dim(n.key) ? 0.45 : 1}
                                onMouseEnter={() => setHover(n.key)}
                                onMouseLeave={() => setHover(null)}
                                onClick={clickable ? () => onOpenStream(n.idx) : undefined}
                                style={{ cursor: clickable ? 'pointer' : 'default' }}
                            >
                                <title>{`${n.label}\n${nodeSub(n)}`}</title>
                                <rect width={NODE_W} height={NODE_H} rx={10} fill="var(--color-bg-card)" stroke="var(--color-border)" />
                                <rect width={4} height={NODE_H - 12} x={0} y={6} rx={2} fill={accent} />
                                <text x={12} y={19} fontSize={12.5} fontWeight={600} fill="var(--color-text-primary)">
                                    {clip(n.label)}{n.kind === 'stream' && !n.active ? ` (${t('editor.flowOff')})` : ''}
                                </text>
                                <text x={12} y={35} fontSize={11} fill="var(--color-text-muted)">{clip(nodeSub(n), 40)}</text>
                            </g>
                        );
                    })}
                </svg>
            </div>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs" style={{ color: 'var(--color-text-muted)' }}>
                {[['intercepting', 'editor.streamIntercepting'], ['regular', 'editor.streamRegular'], ['fallback', 'editor.streamFallback']].map(([type, key]) => (
                    <span key={type} className="flex items-center gap-1.5">
                        <span style={{ width: 10, height: 10, borderRadius: 3, backgroundColor: TYPE_COLOR[type], display: 'inline-block' }} />
                        {t(key)}
                    </span>
                ))}
                <span>{t('editor.flowLegendWidth')}</span>
                <span className="flex items-center gap-1.5">
                    <svg width="22" height="6" aria-hidden="true"><line x1="0" y1="3" x2="22" y2="3" stroke="currentColor" strokeWidth="1.5" strokeDasharray="4 3" /></svg>
                    {t('editor.flowLegendConfigured')}
                </span>
                {onOpenStream && <span>{t('editor.flowOpenStream')}</span>}
            </div>
        </div>
    );
}
