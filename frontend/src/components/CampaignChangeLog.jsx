import { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { AlertTriangle, ChevronDown, ChevronUp, Download, Pencil, Plus, Table2, Trash2, X, Zap } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { currencySymbol } from '../utils/currency';
import {
    CHANGE_CATEGORIES, CHANGE_ENTITIES, categoryLabel, deleteChange, entityLabel, impactCsv, saveChange, useChangeColor,
} from '../utils/campaignChanges';
import StatusColorDot from './common/StatusColorDot';
import { formatDateTime } from '../utils/timeFormat';

// Change log (issue #27): what the operator did to a campaign, an offer, a
// landing or a traffic source and when, with the numbers before and after
// each change. The campaign editor carries it as a tab; offers, landings and
// sources open it in a dialog (ChangeLogModal); the report opens the impact
// table across everything (ImpactTableModal, entityType 'all').

const entityQs = (type, id) => `entity_type=${encodeURIComponent(type)}&entity_id=${encodeURIComponent(id)}`;

// 1, 3, 7 days for paid traffic; 14 and 30 for organic / SEO, where a change
// takes weeks to show.
const WINDOWS = [24, 72, 168, 336, 720];

// One-click presets: the category, and a title to start from.
const PRESETS = [
    { category: 'bid', key: 'presetBid', fallback: 'CPC changed' },
    { category: 'creative', key: 'presetCreative', fallback: 'Creative added' },
    { category: 'landing', key: 'presetLanding', fallback: 'Landing changed' },
    { category: 'budget', key: 'presetBudget', fallback: 'Budget changed' },
    { category: 'external', key: 'presetExternal', fallback: 'Changed in the ad account' },
];

const fmtPct = (v) => (v === null || v === undefined ? '—' : `${v > 0 ? '+' : ''}${Number(v).toFixed(1)}%`);
const fmtPp = (v) => (v === null || v === undefined ? '—' : `${v > 0 ? '+' : ''}${Number(v).toFixed(1)} pp`);

export const ChangeEntryForm = ({ entityType = 'campaign', entityId, streams = [], initial = null, onSaved, onCancel, compact = false }) => {
    const { t } = useLanguage();
    const colorOf = useChangeColor();
    const [form, setForm] = useState(() => ({
        category: initial?.category && initial.category !== 'auto' ? initial.category : 'other',
        title: initial?.title || '',
        note: initial?.note || '',
        // Empty = now (server clock): no clock or timezone to get wrong.
        changed_at: initial?.local_time ? initial.local_time.slice(0, 16).replace(' ', 'T') : '',
        stream_id: initial?.stream_id || '',
    }));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const applyPreset = (p) => setForm((f) => ({
        ...f,
        category: p.category,
        title: f.title || t(`campaignChanges.${p.key}`, p.fallback),
    }));

    const submit = async (e) => {
        e?.preventDefault?.();
        if (!form.title.trim()) {
            setError(t('campaignChanges.titleRequired', 'Describe the change'));
            return;
        }
        setBusy(true);
        setError('');
        try {
            const res = await saveChange({
                entity_type: entityType,
                entity_id: entityId,
                id: initial?.id && initial.kind !== 'auto' ? initial.id : undefined,
                category: form.category,
                title: form.title.trim(),
                note: form.note,
                changed_at: form.changed_at ? form.changed_at.replace('T', ' ') : '',
                stream_id: form.stream_id ? Number(form.stream_id) : null,
            });
            if (res.data?.status === 'success') {
                onSaved?.(res.data.data);
            } else {
                const code = res.data?.code || res.data?.message;
                setError(code === 'future_time'
                    ? t('campaignChanges.futureTime', 'The time cannot be in the future')
                    : (code || t('common.error', 'Error')));
            }
        } catch (err) {
            setError(err?.message || t('common.networkError', 'Network error'));
        } finally {
            setBusy(false);
        }
    };

    // Streams narrow a campaign entry only.
    const savedStreams = entityType === 'campaign' ? streams.filter((s) => /^\d+$/.test(String(s.id))) : [];

    return (
        <form onSubmit={submit} className="space-y-2.5">
            {!initial && (
                <div className="flex flex-wrap gap-1.5">
                    {PRESETS.map((p) => (
                        <button
                            key={p.key}
                            type="button"
                            onClick={() => applyPreset(p)}
                            className="px-2 py-1 rounded-full text-[11px] font-medium border transition"
                            style={{
                                borderColor: form.category === p.category ? colorOf({ category: p.category }) : 'var(--color-border)',
                                color: 'var(--color-text-secondary)',
                                backgroundColor: form.category === p.category ? 'var(--color-bg-soft)' : 'transparent',
                            }}
                        >
                            <span className="inline-block w-1.5 h-1.5 rounded-full mr-1 align-middle" style={{ backgroundColor: colorOf({ category: p.category }) }} />
                            {t(`campaignChanges.${p.key}`, p.fallback)}
                        </button>
                    ))}
                </div>
            )}
            <div className={compact ? 'grid grid-cols-1 gap-2' : 'grid grid-cols-1 sm:grid-cols-2 gap-2'}>
                <label className="block">
                    <span className="text-[11px] font-medium text-[var(--color-text-muted)]">{t('campaignChanges.category', 'Category')}</span>
                    <select className="form-input text-sm" value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value })}>
                        {CHANGE_CATEGORIES.map((c) => <option key={c} value={c}>{categoryLabel(t, c)}</option>)}
                    </select>
                </label>
                <label className="block">
                    <span className="text-[11px] font-medium text-[var(--color-text-muted)]">{t('campaignChanges.when', 'When')}</span>
                    <input
                        type="datetime-local"
                        className="form-input text-sm"
                        value={form.changed_at}
                        onChange={(e) => setForm({ ...form, changed_at: e.target.value })}
                        title={t('campaignChanges.whenHint', 'Empty = now. In your profile timezone.')}
                    />
                </label>
            </div>
            <label className="block">
                <span className="text-[11px] font-medium text-[var(--color-text-muted)]">{t('campaignChanges.titleLabel', 'What changed')}</span>
                <input
                    className="form-input text-sm"
                    value={form.title}
                    maxLength={200}
                    autoFocus={!initial}
                    placeholder={t('campaignChanges.titlePlaceholder', 'CPC 0.12 → 0.15')}
                    onChange={(e) => setForm({ ...form, title: e.target.value })}
                />
            </label>
            <label className="block">
                <span className="text-[11px] font-medium text-[var(--color-text-muted)]">{t('campaignChanges.note', 'Why (optional)')}</span>
                <textarea
                    className="form-input text-sm resize-y"
                    rows={2}
                    value={form.note}
                    onChange={(e) => setForm({ ...form, note: e.target.value })}
                />
            </label>
            {savedStreams.length > 0 && (
                <label className="block">
                    <span className="text-[11px] font-medium text-[var(--color-text-muted)]">{t('campaignChanges.stream', 'Stream (optional)')}</span>
                    <select className="form-input text-sm" value={form.stream_id} onChange={(e) => setForm({ ...form, stream_id: e.target.value })}>
                        <option value="">{t('campaignChanges.wholeCampaign', 'Whole campaign')}</option>
                        {savedStreams.map((s) => <option key={s.id} value={s.id}>{s.name || `#${s.id}`}</option>)}
                    </select>
                </label>
            )}
            {error && <p className="text-xs" style={{ color: 'var(--color-danger)' }}>{error}</p>}
            <div className="flex gap-2 justify-end">
                {onCancel && (
                    <button type="button" className="btn btn-secondary text-xs py-1.5 px-3" onClick={onCancel}>
                        {t('common.cancel', 'Cancel')}
                    </button>
                )}
                <button type="submit" disabled={busy} className="btn btn-primary text-xs py-1.5 px-3">
                    {busy ? '…' : t('common.save', 'Save')}
                </button>
            </div>
        </form>
    );
};

/** Before / after numbers for one change. */
export const ImpactPanel = ({ impact }) => {
    const { t } = useLanguage();
    if (!impact) return null;
    const cur = currencySymbol();
    const b = impact.before;
    const a = impact.after;
    const money = (v) => (v === null || v === undefined ? '—' : `${v < 0 ? '-' : ''}${cur}${Math.abs(v).toFixed(2)}`);
    const rows = [
        { k: 'clicks', label: t('metrics.clicks', 'Clicks'), b: b.clicks, a: a.clicks, d: fmtPct(impact.delta.clicks), perHour: true },
        { k: 'conversions', label: t('metrics.conversions', 'Conversions'), b: b.conversions, a: a.conversions, d: fmtPct(impact.delta.conversions), perHour: true },
        { k: 'cr', label: 'CR', b: `${b.cr.toFixed(2)}%`, a: `${a.cr.toFixed(2)}%`, d: fmtPct(impact.delta.cr), good: impact.delta.cr },
        { k: 'approve', label: t('campaignChanges.approve', 'Approve'), b: b.approve === null ? '—' : `${b.approve.toFixed(1)}%`, a: a.approve === null ? '—' : `${a.approve.toFixed(1)}%`, d: fmtPct(impact.delta.approve), good: impact.delta.approve },
        { k: 'epc', label: 'EPC', b: money(b.epc), a: money(a.epc), d: fmtPct(impact.delta.epc), good: impact.delta.epc },
        { k: 'cpc', label: 'CPC', b: money(b.cpc), a: money(a.cpc), d: fmtPct(impact.delta.cpc), good: impact.delta.cpc === null ? null : -impact.delta.cpc },
        { k: 'roi', label: 'ROI', b: b.roi === null ? '—' : `${b.roi.toFixed(1)}%`, a: a.roi === null ? '—' : `${a.roi.toFixed(1)}%`, d: fmtPp(impact.delta.roi), good: impact.delta.roi },
        { k: 'profit', label: t('metrics.profit', 'Profit'), b: money(b.profit), a: money(a.profit), d: fmtPct(impact.delta.profit), good: impact.delta.profit, perHour: true },
    ].filter((r) => r.b !== undefined);
    const tone = (g) => (g === null || g === undefined || Math.abs(g) < 0.05 ? 'var(--color-text-secondary)' : g > 0 ? 'var(--color-success)' : 'var(--color-danger)');
    const hours = (h) => (h >= 48 ? `${Math.round(h / 24)}${t('campaignChanges.daysShort', 'd')}` : `${Math.round(h)}${t('campaignChanges.hoursShort', 'h')}`);
    return (
        <div className="mt-2 rounded-lg p-2.5" style={{ backgroundColor: 'var(--color-bg-soft)' }}>
            {/* A grid, not a <table>: the panel's global table styles
                (uppercase headers, row padding) would blow this up. */}
            <div className="grid text-[11px] gap-x-2 gap-y-0.5 items-baseline" style={{ gridTemplateColumns: 'minmax(0,1fr) auto auto auto', fontVariantNumeric: 'tabular-nums' }}>
                <span />
                <span className="text-right text-[10px] text-[var(--color-text-muted)] whitespace-nowrap">{t('campaignChanges.before', 'Before')} · {hours(b.hours)}{b.clipped ? '*' : ''}</span>
                <span className="text-right text-[10px] text-[var(--color-text-muted)] whitespace-nowrap">{t('campaignChanges.after', 'After')} · {hours(a.hours)}{a.clipped ? '*' : ''}</span>
                <span className="text-right text-[10px] text-[var(--color-text-muted)]">Δ</span>
                {rows.map((r) => (
                    <div key={r.k} className="contents">
                        <span className="truncate text-[var(--color-text-secondary)]">{r.label}</span>
                        <span className="text-right whitespace-nowrap">{r.b}</span>
                        <span className="text-right whitespace-nowrap">{r.a}</span>
                        <span
                            className="text-right font-semibold whitespace-nowrap"
                            style={{ color: tone(r.good ?? null) }}
                            title={r.perHour ? t('campaignChanges.perHourHint', 'Volumes are compared per hour, so windows of different length compare fairly.') : undefined}
                        >
                            {r.d}{r.perHour ? '/h' : ''}
                        </span>
                    </div>
                ))}
            </div>
            <div className="mt-1.5 space-y-0.5 text-[10px] leading-snug text-[var(--color-text-muted)]">
                {impact.settling && (
                    <p className="flex items-start gap-1" style={{ color: 'var(--color-warning, #d97706)' }}>
                        <AlertTriangle size={11} className="mt-px shrink-0" />
                        {impact.after_closed
                            ? t('campaignChanges.settling', 'Postbacks for the "after" clicks are still arriving — approves and revenue will grow.')
                            : t('campaignChanges.open', 'The "after" window is not over yet; numbers are partial.')}
                    </p>
                )}
                {impact.no_data && (
                    <p>{t('campaignChanges.noDataHint', 'No clicks on either side of the change in this window.')}</p>
                )}
                {impact.low_sample && (
                    <p>{t('campaignChanges.lowSample', 'Small sample (under 100 clicks or 5 conversions in a window): the deltas may be noise.')}</p>
                )}
                {(b.clipped || a.clipped) && (
                    <p>* {t('campaignChanges.clipped', 'Window cut at the neighbouring change so two changes do not blend.')}</p>
                )}
                <p>{t('campaignChanges.byClickDate', 'Counted by click time: a conversion belongs to the window of its click.')}</p>
            </div>
        </div>
    );
};

export const ImpactTableModal = ({ entityType = 'campaign', entityId = 0, title = '', windowHours, setWindowHours, onClose }) => {
    const { t } = useLanguage();
    const colorOf = useChangeColor();
    const [rows, setRows] = useState(null);
    const [sort, setSort] = useState({ key: 'time', dir: 'desc' });
    const overview = entityType === 'all';
    // Overview: which kinds of objects to list.
    const [typeFilter, setTypeFilter] = useState('all');
    useEffect(() => {
        let cancelled = false;
        setRows(null);
        const who = overview
            ? `entity_type=all${typeFilter !== 'all' ? `&types=${typeFilter}` : ''}`
            : entityQs(entityType, entityId);
        axios.get(`/api.php?action=campaign_change_impact&${who}&window=${windowHours}`)
            .then((res) => { if (!cancelled) setRows(res.data?.status === 'success' ? res.data.data.rows : []); })
            .catch(() => { if (!cancelled) setRows([]); });
        return () => { cancelled = true; };
    }, [overview, entityType, entityId, typeFilter, windowHours]);
    useEffect(() => {
        const onKey = (e) => { if (e.key === 'Escape') onClose(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    const sorted = useMemo(() => {
        if (!rows) return [];
        const val = (r) => {
            if (sort.key === 'time') return r.change.changed_at;
            const v = sort.key === 'roi' ? r.impact.delta.roi : r.impact.delta[sort.key];
            return v === null || v === undefined ? -Infinity : v;
        };
        return [...rows].sort((x, y) => {
            const a = val(x); const b = val(y);
            const c = a < b ? -1 : a > b ? 1 : 0;
            return sort.dir === 'asc' ? c : -c;
        });
    }, [rows, sort]);

    const exportCsv = () => {
        const blob = new Blob([impactCsv(sorted, t)], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `change-log-${overview ? 'all' : `${entityType}-${entityId}`}-${windowHours}h.csv`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    };

    const th = (key, label) => (
        <th
            style={{ textAlign: 'right' }}
            className="px-2 py-2 text-right font-semibold cursor-pointer select-none whitespace-nowrap"
            onClick={() => setSort((s) => ({ key, dir: s.key === key && s.dir === 'desc' ? 'asc' : 'desc' }))}
        >
            {label}{sort.key === key ? (sort.dir === 'desc' ? ' ↓' : ' ↑') : ''}
        </th>
    );
    // Deltas of a row that is still settling or rests on a handful of
    // events are dimmed: +470% on 30 clicks must not read like a result.
    const cell = (v, pp = false, weak = false) => {
        const color = v === null || v === undefined || Math.abs(v) < 0.05 ? 'var(--color-text-secondary)' : v > 0 ? 'var(--color-success)' : 'var(--color-danger)';
        return <td className="px-2 py-1.5 text-right font-semibold whitespace-nowrap" style={{ color, opacity: weak ? 0.45 : 1 }}>{pp ? fmtPp(v) : fmtPct(v)}</td>;
    };

    return (
        // Above the report sheet (z 2000), which opens it too.
        <div className="fixed inset-0 z-[2100] bg-black/50 flex items-center justify-center p-4" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}>
            <div className="card w-full max-w-[min(1400px,96vw)] max-h-[85vh] flex flex-col p-0" role="dialog" aria-modal="true">
                <div className="flex items-center gap-3 px-5 py-3 border-b border-[var(--color-border)] flex-wrap">
                    <h3 className="font-semibold text-base flex-1 min-w-0 truncate">
                        {t('campaignChanges.impactTitle', 'Impact of changes')}{title ? ` — ${title}` : ''}
                    </h3>
                    {overview && (
                        <div className="inline-flex rounded-lg border border-[var(--color-border)] overflow-hidden text-[11px]">
                            {['all', ...CHANGE_ENTITIES].map((ty) => (
                                <button
                                    key={ty}
                                    type="button"
                                    onClick={() => setTypeFilter(ty)}
                                    className="px-2 py-1"
                                    style={{
                                        backgroundColor: typeFilter === ty ? 'var(--color-primary)' : 'transparent',
                                        color: typeFilter === ty ? 'var(--color-text-inverse, #fff)' : 'var(--color-text-secondary)',
                                    }}
                                >
                                    {ty === 'all' ? t('campaignChanges.filterAll', 'All') : entityLabel(t, ty)}
                                </button>
                            ))}
                        </div>
                    )}
                    <WindowSwitch value={windowHours} onChange={setWindowHours} />
                    <button type="button" className="btn btn-secondary text-xs py-1.5 px-3 flex items-center gap-1.5" onClick={exportCsv} disabled={!rows?.length}>
                        <Download size={13} /> CSV
                    </button>
                    <button type="button" onClick={onClose} className="p-1.5 rounded-lg hover:bg-black/5" aria-label={t('common.close', 'Close')}><X size={16} /></button>
                </div>
                <div className="overflow-auto">
                    {rows === null ? (
                        <p className="p-6 text-sm text-[var(--color-text-muted)]">{t('common.loading', 'Loading…')}</p>
                    ) : rows.length === 0 ? (
                        <p className="p-6 text-sm text-[var(--color-text-muted)]">{t('campaignChanges.empty', 'No changes recorded yet.')}</p>
                    ) : (
                        <table className="compact-table w-full text-xs" style={{ fontVariantNumeric: 'tabular-nums' }}>
                            <thead className="sticky top-0 bg-[var(--color-bg-card)] text-[var(--color-text-muted)]">
                                <tr>
                                    <th className="px-2 py-2 text-left font-semibold cursor-pointer whitespace-nowrap" onClick={() => setSort((s) => ({ key: 'time', dir: s.key === 'time' && s.dir === 'desc' ? 'asc' : 'desc' }))}>
                                        {t('campaignChanges.when', 'When')}{sort.key === 'time' ? (sort.dir === 'desc' ? ' ↓' : ' ↑') : ''}
                                    </th>
                                    {overview && <th className="px-2 py-2 text-left font-semibold whitespace-nowrap">{t('campaignChanges.object', 'Object')}</th>}
                                    <th className="px-2 py-2 text-left font-semibold">{t('campaignChanges.titleLabel', 'What changed')}</th>
                                    <th className="px-2 py-2 text-right font-semibold whitespace-nowrap" style={{ textAlign: 'right' }}>{t('metrics.clicks', 'Clicks')}</th>
                                    {th('cr', 'Δ CR')}
                                    {th('approve', `Δ ${t('campaignChanges.approve', 'Approve')}`)}
                                    {th('epc', 'Δ EPC')}
                                    {th('roi', 'Δ ROI')}
                                    {th('profit', `Δ ${t('metrics.profit', 'Profit')}/h`)}
                                    <th className="px-2 py-2 text-left font-semibold whitespace-nowrap">{t('campaignChanges.reliability', 'Reliability')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {sorted.map(({ change: c, impact: i }) => (
                                    <tr key={`${c.entity_type}-${c.id}`} className="border-t border-[var(--color-border)]">
                                        <td className="px-2 py-1.5 whitespace-nowrap text-[var(--color-text-secondary)]">{formatDateTime(c.local_time.slice(0, 16))}</td>
                                        {overview && (
                                            <td className="px-2 py-1.5 max-w-[200px]">
                                                <span className="block text-[10px] text-[var(--color-text-muted)]">{entityLabel(t, c.entity_type)}</span>
                                                <span className="block truncate" title={c.entity_name || ''}>{c.entity_name || `#${c.entity_id}`}</span>
                                            </td>
                                        )}
                                        <td className="px-2 py-1.5 max-w-[260px]">
                                            <span className="flex items-center gap-1.5 min-w-0" title={c.note || c.title}>
                                                <span className="w-2 h-2 rounded-full shrink-0" style={{ backgroundColor: colorOf(c) }} />
                                                <span className="truncate">{c.title}</span>
                                            </span>
                                        </td>
                                        <td className="px-2 py-1.5 text-right text-[var(--color-text-secondary)] whitespace-nowrap">{i.before.clicks} → {i.after.clicks}</td>
                                        {cell(i.delta.cr, false, i.low_sample || i.settling)}
                                        {cell(i.delta.approve, false, i.low_sample || i.settling)}
                                        {cell(i.delta.epc, false, i.low_sample || i.settling)}
                                        {cell(i.delta.roi, true, i.low_sample || i.settling)}
                                        {cell(i.delta.profit, false, i.low_sample || i.settling)}
                                        {/* Spelled out, not a bare icon: why a row is dimmed. */}
                                        <td className="px-2 py-1.5 whitespace-nowrap text-[10px] leading-tight">
                                            {i.settling && (
                                                <span className="flex items-center gap-1" style={{ color: 'var(--color-warning, #d97706)' }} title={t('campaignChanges.settling', 'Postbacks for the "after" clicks are still arriving — approves and revenue will grow.')}>
                                                    <AlertTriangle size={11} /> {t('campaignChanges.settlingShort', 'Postbacks are still arriving')}
                                                </span>
                                            )}
                                            {i.low_sample && (
                                                <span className="block text-[var(--color-text-muted)]" title={t('campaignChanges.lowSample', 'Small sample (under 100 clicks or 5 conversions in a window): the deltas may be noise.')}>
                                                    {t('campaignChanges.lowSampleShort', 'Small sample')}
                                                </span>
                                            )}
                                            {i.no_data && <span className="text-[var(--color-text-muted)]">{t('campaignChanges.noData', 'No traffic')}</span>}
                                            {!i.settling && !i.low_sample && !i.no_data && <span style={{ color: 'var(--color-success)' }}>✓</span>}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>
                <p className="px-5 py-2.5 text-[10px] text-[var(--color-text-muted)] border-t border-[var(--color-border)]">
                    {t('campaignChanges.byClickDate', 'Counted by click time: a conversion belongs to the window of its click.')}
                    {' '}{t('campaignChanges.perHourHint', 'Volumes are compared per hour, so windows of different length compare fairly.')}
                </p>
            </div>
        </div>
    );
};

const WindowSwitch = ({ value, onChange }) => {
    const { t } = useLanguage();
    return (
        <div className="inline-flex rounded-lg border border-[var(--color-border)] overflow-hidden text-[11px]">
            {WINDOWS.map((h) => (
                <button
                    key={h}
                    type="button"
                    onClick={() => onChange(h)}
                    className="px-2 py-1"
                    style={{
                        backgroundColor: value === h ? 'var(--color-primary)' : 'transparent',
                        color: value === h ? 'var(--color-text-inverse, #fff)' : 'var(--color-text-secondary)',
                    }}
                    title={t('campaignChanges.windowHint', 'Before/after window')}
                >
                    {h / 24}{t('campaignChanges.daysShort', 'd')}
                </button>
            ))}
        </div>
    );
};

/** "Record a change" straight from the campaign list (row menu). */
export const ChangeRecordModal = ({ entityType = 'campaign', entityId, name = '', onClose, onSaved }) => {
    const { t } = useLanguage();
    useEffect(() => {
        const onKey = (e) => { if (e.key === 'Escape') onClose(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    return (
        <div className="fixed inset-0 z-[1500] bg-black/50 flex items-center justify-center p-4" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}>
            <div className="card w-full max-w-lg p-5" role="dialog" aria-modal="true">
                <div className="flex items-start gap-3 mb-3">
                    <div className="min-w-0 flex-1">
                        <h3 className="font-semibold text-base">{t('campaignChanges.add', 'Record a change')}</h3>
                        <p className="text-xs truncate text-[var(--color-text-muted)]" title={name}>{entityLabel(t, entityType)}: {name || `#${entityId}`}</p>
                    </div>
                    <button type="button" onClick={onClose} className="p-1.5 rounded-lg hover:bg-black/5" aria-label={t('common.close', 'Close')}><X size={16} /></button>
                </div>
                <ChangeEntryForm entityType={entityType} entityId={entityId} onCancel={onClose} onSaved={(row) => { onSaved?.(row); onClose(); }} />
            </div>
        </div>
    );
};

const WINDOW_KEY = 'orbitra_change_window';

const CampaignChangeLog = ({ entityType = 'campaign', entityId, entityName = '', streams = [], refreshKey = 0, topSlot = null }) => {
    const isCampaign = entityType === 'campaign';
    const { t } = useLanguage();
    const colorOf = useChangeColor();
    const [legendOpen, setLegendOpen] = useState(false);
    const [items, setItems] = useState(null);
    const [timezone, setTimezone] = useState('');
    const [showAuto, setShowAuto] = useState(true);
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState(null);
    const [open, setOpen] = useState(null); // change id with the impact panel open
    const [impacts, setImpacts] = useState({});
    const [windowHours, setWindowHoursState] = useState(() => {
        const v = Number(localStorage.getItem(WINDOW_KEY));
        return WINDOWS.includes(v) ? v : 72;
    });
    const [tableOpen, setTableOpen] = useState(false);
    const setWindowHours = (h) => {
        setWindowHoursState(h);
        setImpacts({});
        try { localStorage.setItem(WINDOW_KEY, String(h)); } catch { /* storage unavailable */ }
    };

    const load = useCallback(() => {
        axios.get(`/api.php?action=campaign_changes&${entityQs(entityType, entityId)}&limit=500`)
            .then((res) => {
                if (res.data?.status === 'success') {
                    setItems(res.data.data.items || []);
                    setTimezone(res.data.data.timezone || '');
                } else setItems([]);
            })
            .catch(() => setItems([]));
    }, [entityType, entityId]);
    useEffect(() => { load(); }, [load, refreshKey]);

    const loadImpact = useCallback((id) => {
        axios.get(`/api.php?action=campaign_change_impact&${entityQs(entityType, entityId)}&id=${id}&window=${windowHours}`)
            .then((res) => {
                const row = res.data?.data?.rows?.[0];
                setImpacts((m) => ({ ...m, [id]: row ? row.impact : false }));
            })
            .catch(() => setImpacts((m) => ({ ...m, [id]: false })));
    }, [entityType, entityId, windowHours]);

    useEffect(() => {
        if (open !== null && impacts[open] === undefined) loadImpact(open);
    }, [open, impacts, loadImpact]);

    const remove = async (item) => {
        if (!window.confirm(t('campaignChanges.deleteConfirm', 'Delete this entry?'))) return;
        await deleteChange(entityType, entityId, item.id).catch(() => null);
        load();
    };

    const visible = useMemo(() => {
        const list = (items || []).filter((i) => showAuto || i.kind !== 'auto');
        return [...list].reverse(); // newest first
    }, [items, showAuto]);
    const manualCount = (items || []).filter((i) => i.kind !== 'auto').length;

    const autoLabel = (i) => {
        if (i.source === 'rule') return t('campaignChanges.srcRule', 'Rule');
        if (i.source === 'rotation') return t('campaignChanges.srcRotation', 'Rotation');
        return t('campaignChanges.srcAction', 'Action');
    };

    return (
        <div className="space-y-3">
            {topSlot}
            <div className="flex items-center gap-2 flex-wrap">
                <button type="button" className="btn btn-primary text-xs py-1.5 px-3 flex items-center gap-1.5" onClick={() => { setEditing(null); setAdding(true); }}>
                    <Plus size={13} /> {t('campaignChanges.add', 'Record a change')}
                </button>
                <button
                    type="button"
                    className="btn btn-secondary text-xs py-1.5 px-3 flex items-center gap-1.5"
                    onClick={() => setTableOpen(true)}
                    disabled={!manualCount}
                    title={t('campaignChanges.impactTitle', 'Impact of changes')}
                >
                    <Table2 size={13} /> {t('campaignChanges.impactShort', 'Impact')}
                </button>
            </div>

            <p className="text-[11px] leading-snug text-[var(--color-text-muted)]">
                {t('campaignChanges.intro', 'Write down what you change — bids, creatives, landings, budgets in the ad account. Each entry shows on the charts, with the numbers before and after it.')}
                {timezone ? ` (${timezone})` : ''}
            </p>

            {/* View settings in one row, on the left: marker colours (the
                legend doubles as the palette) and the tracker-actions toggle.
                The toggle used to sit at the end of the button row and, once
                that row wrapped, floated alone at the right edge. */}
            <div>
                <div className="flex items-center gap-x-4 gap-y-1.5 flex-wrap">
                    <button type="button" className="text-[11px] font-medium flex items-center gap-0.5 text-[var(--color-text-secondary)]" onClick={() => setLegendOpen(!legendOpen)}>
                        {legendOpen ? <ChevronUp size={12} /> : <ChevronDown size={12} />}
                        {t('campaignChanges.colors', 'Marker colours')}
                    </button>
                    {isCampaign && (
                        <label
                            className="flex items-center gap-1.5 text-[11px] font-medium leading-none text-[var(--color-text-secondary)] cursor-pointer select-none"
                            title={t('campaignChanges.showAutoHint', 'What the tracker did by itself: rules that acted, the rotation optimiser, the campaign or a stream switched on/off. Read from its own logs.')}
                        >
                            <input type="checkbox" className="!w-3.5 !h-3.5 shrink-0 m-0" checked={showAuto} onChange={(e) => setShowAuto(e.target.checked)} />
                            {t('campaignChanges.showAuto', 'Tracker actions')}
                        </label>
                    )}
                </div>
                {legendOpen && (
                    <div className="mt-1.5 flex flex-wrap gap-x-3 gap-y-1.5">
                        {[...CHANGE_CATEGORIES, 'auto'].map((c) => (
                            <span key={c} className="inline-flex items-center gap-1.5 text-[11px] text-[var(--color-text-secondary)]">
                                <StatusColorDot status={`cat:${c}`} label={categoryLabel(t, c)} />
                                {categoryLabel(t, c)}
                            </span>
                        ))}
                    </div>
                )}
            </div>

            {adding && (
                <div className="rounded-xl border p-3" style={{ borderColor: 'var(--color-border)', backgroundColor: 'var(--color-bg-card)' }}>
                    <ChangeEntryForm
                        entityType={entityType}
                        entityId={entityId}
                        streams={streams}
                        compact
                        onCancel={() => setAdding(false)}
                        onSaved={() => { setAdding(false); load(); }}
                    />
                </div>
            )}

            {items === null ? (
                <p className="text-xs text-[var(--color-text-muted)]">{t('common.loading', 'Loading…')}</p>
            ) : visible.length === 0 ? (
                <p className="text-xs text-[var(--color-text-muted)]">{t('campaignChanges.empty', 'No changes recorded yet.')}</p>
            ) : (
                <ul className="space-y-1.5">
                    {visible.map((i) => {
                        const isAuto = i.kind === 'auto';
                        const isOpen = open === i.id;
                        if (editing === i.id) {
                            return (
                                <li key={i.id} className="rounded-xl border p-3" style={{ borderColor: 'var(--color-border)' }}>
                                    <ChangeEntryForm entityType={entityType} entityId={entityId} streams={streams} initial={i} compact
                                        onCancel={() => setEditing(null)}
                                        onSaved={() => { setEditing(null); setImpacts({}); load(); }} />
                                </li>
                            );
                        }
                        return (
                            <li
                                key={i.id}
                                className="rounded-xl border px-3 py-2"
                                style={{ borderColor: 'var(--color-border)', opacity: isAuto ? 0.8 : 1, backgroundColor: isAuto ? 'transparent' : 'var(--color-bg-card)' }}
                            >
                                <div className="flex items-start gap-2">
                                    <span className="mt-1.5 w-2 h-2 rounded-full shrink-0" style={{ backgroundColor: colorOf(i) }} />
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center gap-1.5 flex-wrap text-[10px] text-[var(--color-text-muted)]">
                                            <span style={{ fontVariantNumeric: 'tabular-nums' }}>{formatDateTime(i.local_time.slice(0, 16))}</span>
                                            <span>·</span>
                                            <span>{isAuto ? <><Zap size={10} className="inline -mt-0.5" /> {autoLabel(i)}</> : categoryLabel(t, i.category)}</span>
                                            {i.source === 'editor' && <span>· {t('campaignChanges.srcEditor', 'from the editor')}</span>}
                                            {i.author && <span>· {i.author}</span>}
                                            {i.stream_id && <span>· {(streams.find((s) => String(s.id) === String(i.stream_id))?.name) || `#${i.stream_id}`}</span>}
                                        </div>
                                        <div className="text-xs font-medium break-words" style={{ color: 'var(--color-text-primary)' }}>{i.title}</div>
                                        {i.note && <div className="text-[11px] whitespace-pre-line break-words text-[var(--color-text-secondary)]">{i.note}</div>}
                                    </div>
                                    {!isAuto && (
                                        <div className="flex items-center gap-0.5 shrink-0">
                                            <button type="button" className="p-1 rounded hover:bg-black/5" title={t('common.edit', 'Edit')} onClick={() => setEditing(i.id)}><Pencil size={12} /></button>
                                            <button type="button" className="p-1 rounded hover:bg-black/5" title={t('common.delete', 'Delete')} onClick={() => remove(i)} style={{ color: 'var(--color-danger)' }}><Trash2 size={12} /></button>
                                        </div>
                                    )}
                                </div>
                                {!isAuto && (
                                    <div className="mt-1 flex items-center gap-2">
                                        <button
                                            type="button"
                                            className="text-[11px] font-medium flex items-center gap-0.5"
                                            style={{ color: 'var(--color-primary)' }}
                                            onClick={() => setOpen(isOpen ? null : i.id)}
                                        >
                                            {isOpen ? <ChevronUp size={12} /> : <ChevronDown size={12} />}
                                            {t('campaignChanges.beforeAfter', 'Before / after')}
                                        </button>
                                        {isOpen && <WindowSwitch value={windowHours} onChange={setWindowHours} />}
                                    </div>
                                )}
                                {isOpen && (impacts[i.id] === undefined
                                    ? <p className="text-[11px] mt-1 text-[var(--color-text-muted)]">{t('common.loading', 'Loading…')}</p>
                                    : impacts[i.id] === false
                                        ? <p className="text-[11px] mt-1" style={{ color: 'var(--color-danger)' }}>{t('common.error', 'Error')}</p>
                                        : <ImpactPanel impact={impacts[i.id]} />)}
                            </li>
                        );
                    })}
                </ul>
            )}

            {tableOpen && (
                <ImpactTableModal
                    entityType={entityType}
                    entityId={entityId}
                    title={entityName}
                    windowHours={windowHours}
                    setWindowHours={setWindowHours}
                    onClose={() => setTableOpen(false)}
                />
            )}
        </div>
    );
};

/** The whole log of an offer, a landing or a source, in a dialog. */
export const ChangeLogModal = ({ entityType, entityId, name = '', onClose }) => {
    const { t } = useLanguage();
    useEffect(() => {
        const onKey = (e) => { if (e.key === 'Escape') onClose(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    return (
        <div className="fixed inset-0 z-[1400] bg-black/50 flex items-center justify-center p-4" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}>
            <div className="card w-full max-w-2xl max-h-[88vh] flex flex-col p-0" role="dialog" aria-modal="true">
                <div className="flex items-start gap-3 px-5 py-3 border-b border-[var(--color-border)]">
                    <div className="min-w-0 flex-1">
                        <h3 className="font-semibold text-base">{t('campaignChanges.tab', 'Change log')}</h3>
                        <p className="text-xs truncate text-[var(--color-text-muted)]" title={name}>{entityLabel(t, entityType)}: {name || `#${entityId}`}</p>
                    </div>
                    <button type="button" onClick={onClose} className="p-1.5 rounded-lg hover:bg-black/5" aria-label={t('common.close', 'Close')}><X size={16} /></button>
                </div>
                <div className="overflow-auto p-5">
                    <CampaignChangeLog entityType={entityType} entityId={entityId} entityName={name} />
                </div>
            </div>
        </div>
    );
};

export default CampaignChangeLog;
