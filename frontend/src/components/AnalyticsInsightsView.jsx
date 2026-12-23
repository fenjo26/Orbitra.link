import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
    Ban, CalendarClock, Clock3, Download, Filter as FunnelIcon, Flame, Lightbulb, PiggyBank, Rocket, Scale, Timer, TrendingUp, AlertTriangle, CheckCircle2, HelpCircle, Eye, Sprout, ArrowUp, ArrowDown, Minus, CircleDashed,
} from 'lucide-react';
import {
    Chart as ChartJS, CategoryScale, LinearScale, PointElement, LineElement, LineController, Tooltip, Filler,
} from 'chart.js';
import { Line } from 'react-chartjs-2';
import DateRangePicker from './DateRangePicker';
import AnalyticsEntityFilters from './common/AnalyticsEntityFilters';
import FieldSelect from './common/FieldSelect';
import ParamFilter from './common/ParamFilter';
import { useUrlParams } from '../utils/urlParams';
import { canAccessTab } from '../utils/permissions';
import { useLanguage } from '../contexts/LanguageContext';
import { useTimezone } from '../utils/useTimezone';
import { getPresetDates } from '../utils/dateRange';
import { getDimensionLabel } from '../utils/reportMetrics';
import { localizedCountryName } from '../utils/countryNames';
import { currencyDecimals, currencySymbol } from '../utils/currency';

ChartJS.register(CategoryScale, LinearScale, PointElement, LineElement, LineController, Tooltip, Filler);

const LOCALE_TAGS = {
    ru: 'ru-RU', en: 'en-US', uk: 'uk-UA', es: 'es-ES',
    zh: 'zh-CN', fr: 'fr-FR', de: 'de-DE', ko: 'ko-KR', vi: 'vi-VN',
};
const REPORTS = [
    ['summary', Lightbulb], ['organic', Sprout], ['advice', Scale], ['heatmap', Clock3], ['funnel', FunnelIcon], ['fatigue', Flame],
    ['significance', CheckCircle2], ['delay', Timer], ['payback', PiggyBank], ['forecast', TrendingUp],
];
// Reports about spend make no sense without it, and the page report is about
// traffic nobody pays for: each kind of traffic shows its own set.
const HIDDEN = { free: ['advice', 'fatigue', 'payback'], paid: ['organic'] };
const PAID_METRICS = new Set(['cost', 'profit', 'roi']);
const TRAFFIC_KEY = 'orbitra_insights_traffic';
const AD_DIMENSIONS = ['creative', 'param_ad_name', 'param_adset_name', 'param_campaign_name', 'param_utm_content', 'param_utm_campaign'];
const DIMENSIONS = {
    advice: ['campaign_id', 'offer_id', 'landing_id', 'source_id', 'stream_id', 'country', 'device_type', 'os', 'browser', ...AD_DIMENSIONS, 'sub_id_1', 'sub_id_2', 'sub_id_3', 'param_utm_placement'],
    significance: ['offer_id', 'landing_id', 'stream_id', 'campaign_id', 'source_id', 'country', 'device_type', 'os', ...AD_DIMENSIONS, 'sub_id_1', 'sub_id_2', 'sub_id_3'],
    fatigue: AD_DIMENSIONS,
    organic: ['entry_page', 'referrer_domain', 'param_utm_source', 'param_utm_campaign', 'campaign_id', 'landing_id', 'country', 'device_type', 'sub_id_1'],
};
// Verdict → icon and status colour. The word always stands next to the colour.
const VERDICTS = {
    stop: [Ban, 'var(--color-danger)'], scale: [Rocket, 'var(--color-success)'], wait: [HelpCircle, 'var(--color-text-muted)'],
    leader: [CheckCircle2, 'var(--color-success)'], worse: [Ban, 'var(--color-danger)'], unclear: [HelpCircle, 'var(--color-warning)'],
    tired: [Flame, 'var(--color-danger)'], watch: [Eye, 'var(--color-warning)'], ok: [CheckCircle2, 'var(--color-success)'],
    little_data: [HelpCircle, 'var(--color-text-muted)'],
    grew: [ArrowUp, 'var(--color-success)'], new: [ArrowUp, 'var(--color-success)'], fell: [ArrowDown, 'var(--color-danger)'], steady: [Minus, 'var(--color-text-muted)'],
};
const VIEW_KEY = 'orbitra_insights_report';
const API_URL = '/api.php';
const HEAT_METRICS = ['conversions', 'clicks', 'cr', 'profit', 'roi', 'cost', 'revenue'];
const MONEY = new Set(['cost', 'revenue', 'profit']);
const NUM = { textAlign: 'right', fontVariantNumeric: 'tabular-nums' };

const saveCsv = (name, header, rows) => {
    const cell = (v) => {
        let s = v === null || v === undefined ? '' : String(v);
        // A name that starts like a formula must stay text in Excel.
        if (typeof v === 'string' && /^[=+\-@\t\r]/.test(s)) s = `'${s}`;
        return /[";\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
    };
    const csv = [header, ...rows].map((r) => r.map(cell).join(';')).join('\n');
    const link = document.createElement('a');
    link.href = URL.createObjectURL(new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8;' }));
    link.download = name;
    link.click();
    URL.revokeObjectURL(link.href);
};

const Verdict = ({ code, t }) => {
    const [Icon, color] = VERDICTS[code] || VERDICTS.little_data;
    return (
        <span className="inline-flex items-center gap-1.5 whitespace-nowrap font-medium">
            <Icon className="w-4 h-4 flex-shrink-0" style={{ color }} />{t(`insights.verdict_${code}`)}
        </span>
    );
};

const Note = ({ children, tone = 'info' }) => (
    <div
        className="flex items-start gap-2 text-sm rounded-xl px-4 py-3"
        style={{ background: 'var(--color-bg-soft)', color: 'var(--color-text-primary)', border: '1px solid var(--color-border)' }}
    >
        {tone === 'warn'
            ? <AlertTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" style={{ color: 'var(--color-warning)' }} />
            : <Lightbulb className="w-4 h-4 mt-0.5 flex-shrink-0" style={{ color: 'var(--color-primary)' }} />}
        <div>{children}</div>
    </div>
);

// What to do about each missing thing: where the button leads.
const NEED_TARGETS = {
    clicks: ['campaigns'], site: ['campaigns'], tag: ['campaigns'], one_visit: ['campaigns'], variants: ['campaigns'], recent: ['campaigns'], history: [], dimension: [],
    conversions: ['postback'], paid: ['postback'], cost: ['admin_integrations', 'campaigns'], ad_id: ['campaigns'],
};
const TARGET_LABELS = { campaigns: 'app.campaigns', postback: 'app.postback', admin_integrations: 'adminMenu.integrations' };
const SHARE_NEEDS = new Set(['cost', 'ad_id', 'dimension', 'site', 'tag']);

const SetupCard = ({ needs, user, t, onWiden }) => (
    <div className="page-card space-y-4">
        <div>
            <h3 className="page-title" style={{ fontSize: 15 }}>{t(needs.blocked ? 'insights.setupBlocked' : 'insights.setupPartial')}</h3>
            <p className="text-sm mt-1" style={{ color: 'var(--color-text-secondary)' }}>{t(needs.blocked ? 'insights.setupBlockedText' : 'insights.setupPartialText')}</p>
        </div>
        {needs.items.map((n) => {
            const targets = NEED_TARGETS[n.key].filter((tab) => canAccessTab(user, tab));
            // More days help only where there is too little, not where there is nothing to count.
            const widen = onWiden && ['clicks', 'conversions'].includes(n.key);
            return (
                <div key={n.key} className="flex items-start gap-3">
                    <CircleDashed className="w-5 h-5 mt-0.5 flex-shrink-0" style={{ color: n.state === 'missing' ? 'var(--color-danger)' : 'var(--color-warning)' }} />
                    <div className="space-y-1.5 min-w-0">
                        <div className="text-sm font-medium">
                            {t(`insights.need_${n.key}`)}
                            <span className="font-normal" style={{ color: 'var(--color-text-muted)' }}> · {n.key === 'one_visit' ? t('insights.haveMoves', { have: n.have }) : SHARE_NEEDS.has(n.key)
                                ? t('insights.haveShare', { have: n.have }) : t('insights.haveCount', { have: n.have, need: n.need })}</span>
                        </div>
                        <p className="text-sm" style={{ color: 'var(--color-text-secondary)' }}>{t(`insights.how_${n.key}`, { label: t('replay.sessionContinueLabel') })}</p>
                        {(targets.length > 0 || widen) && (
                            <div className="flex flex-wrap gap-2">
                                {widen && <button type="button" className="btn btn-secondary btn-sm" onClick={onWiden}>{t('insights.widen')}</button>}
                                {targets.map((tab) => (
                                    <button key={tab} type="button" className="btn btn-secondary btn-sm" onClick={() => window.dispatchEvent(new CustomEvent('orbitra:navigate', { detail: { tab } }))}>
                                        {t('insights.openPage')}: {t(TARGET_LABELS[tab])}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            );
        })}
    </div>
);

const Card = ({ title, children, onOpen, openLabel }) => (
    <div className="page-card space-y-3">
        <div className="flex items-center justify-between gap-2">
            <h3 className="page-title" style={{ fontSize: 15 }}>{title}</h3>
            {onOpen && <button type="button" className="btn btn-secondary btn-sm" onClick={onOpen}>{openLabel}</button>}
        </div>
        <div className="text-sm space-y-2" style={{ color: 'var(--color-text-secondary)' }}>{children}</div>
    </div>
);

const Bar = ({ share, color = 'var(--color-primary)' }) => (
    <div style={{ height: 14, borderRadius: 4, background: 'var(--color-bg-soft)', overflow: 'hidden' }}>
        <div style={{ width: `${Math.max(0, Math.min(100, share || 0))}%`, height: '100%', borderRadius: '0 4px 4px 0', background: color }} />
    </div>
);

const AnalyticsInsightsView = ({ user, onOpenTrend }) => {
    const { t, language } = useLanguage();
    const locale = LOCALE_TAGS[language] || 'en-US';
    const [timezone, setTimezone] = useTimezone();
    // 'free' | 'paid' as chosen; until then guessed once from the first answer.
    const [chosenTraffic, setChosenTraffic] = useState(() => {
        const saved = localStorage.getItem(TRAFFIC_KEY);
        return saved === 'free' || saved === 'paid' ? saved : null;
    });
    const [guessedTraffic, setGuessedTraffic] = useState(null);
    const traffic = chosenTraffic || guessedTraffic || 'paid';
    const free = traffic === 'free';
    const [pickedReport, setReport] = useState(() => {
        const saved = localStorage.getItem(VIEW_KEY);
        return REPORTS.some(([id]) => id === saved) ? saved : 'summary';
    });
    const report = HIDDEN[traffic].includes(pickedReport) ? 'summary' : pickedReport;
    const [range, setRange] = useState(() => ({ ...getPresetDates('last30Days'), preset: 'last30Days' }));
    const [campaignIds, setCampaignIds] = useState([]);
    const [offerIds, setOfferIds] = useState([]);
    const [landingIds, setLandingIds] = useState([]);
    const [paramFilters, setParamFilters] = useState([]);
    const urlParams = useUrlParams();
    const [dims, setDims] = useState({ advice: 'campaign_id', significance: 'offer_id', fatigue: 'creative', organic: '' });
    const [goal, setGoal] = useState('conversion');
    const [horizon, setHorizon] = useState(14);
    const [pickedHeatMetric, setHeatMetric] = useState('conversions');
    const [fcMetric, setFcMetric] = useState(null);
    const [state, setState] = useState({ key: null, data: null, seam: null, error: '' });

    const openReport = (id) => {
        setReport(id);
        try { localStorage.setItem(VIEW_KEY, id); } catch { /* storage unavailable */ }
    };

    const chooseTraffic = (kind) => {
        setChosenTraffic(kind);
        try { localStorage.setItem(TRAFFIC_KEY, kind); } catch { /* storage unavailable */ }
    };

    // A grouping or metric picked for paid ads may be hidden for free traffic.
    const dimOptions = (DIMENSIONS[report] || []).filter((d) => !(free && AD_DIMENSIONS.includes(d) && report !== 'organic'));
    const hiddenForFree = free && report !== 'organic' && AD_DIMENSIONS.includes(dims[report]);
    const activeDim = hiddenForFree ? dimOptions[0] : dims[report];
    const heatMetric = free && PAID_METRICS.has(pickedHeatMetric) ? 'conversions' : pickedHeatMetric;

    const query = useMemo(() => {
        const filters = [];
        for (const [field, ids] of [['campaign_id', campaignIds], ['offer_id', offerIds], ['landing_id', landingIds]]) {
            if (ids.length) filters.push({ field, operator: 'in', value: ids.join(',') });
        }
        filters.push(...paramFilters);
        const q = new URLSearchParams({
            action: 'analytics_insights', report, filters: JSON.stringify(filters),
        });
        // The forecast always reads the last weeks, whatever period is picked.
        if (report !== 'forecast') {
            q.set('date_from', range.from);
            q.set('date_to', range.to);
        }
        if (timezone) q.set('timezone', timezone);
        if (DIMENSIONS[report] && dims[report]) q.set('dimension', activeDim);
        if (chosenTraffic) q.set('traffic', chosenTraffic);
        if (report === 'significance') q.set('goal', goal);
        if (report === 'forecast') q.set('horizon', String(horizon));
        return q.toString();
    }, [report, range.from, range.to, campaignIds, offerIds, landingIds, paramFilters, timezone, dims, activeDim, goal, horizon, chosenTraffic]);

    useEffect(() => {
        const ctrl = new AbortController();
        fetch(`${API_URL}?${query}`, { signal: ctrl.signal })
            .then((r) => r.json())
            .then((j) => {
                if (j.status !== 'success') {
                    setState({ key: query, data: null, seam: null, error: j.message || t('insights.loadError') });
                    return;
                }
                setState({ key: query, data: j.data.data, needs: j.data.needs, seam: j.stats_seam, error: '' });
                // Guess only from an answer that saw traffic.
                // The overview says itself which kind it was built for.
                if (j.data.data?.traffic) {
                    setGuessedTraffic(j.data.data.traffic);
                } else if (j.data.needs && j.data.needs.no_spend !== null && !j.data.needs.items.some((n) => n.key === 'clicks') && report !== 'forecast') {
                    setGuessedTraffic((was) => was || (j.data.needs.no_spend ? 'free' : 'paid'));
                }
            })
            .catch((e) => { if (e.name !== 'AbortError') setState({ key: query, data: null, seam: null, error: t('insights.loadError') }); });
        return () => ctrl.abort();
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query]);
    // The answer belongs to the question on screen, never to the previous one.
    const loading = state.key !== query;
    const data = loading ? null : state.data;

    const num = useCallback((v, digits = 0) => (v === null || v === undefined ? '—' : Number(v).toLocaleString(locale, { maximumFractionDigits: digits })), [locale]);
    const money = useCallback((v) => (v === null || v === undefined ? '—'
        : `${v < 0 ? '−' : ''}${currencySymbol()}${Math.abs(v).toLocaleString(locale, { minimumFractionDigits: currencyDecimals(), maximumFractionDigits: currencyDecimals() })}`), [locale]);
    const pct = useCallback((v, digits = 2) => (v === null || v === undefined ? '—' : `${num(v, digits)}%`), [num]);
    const byMetric = useCallback((m, v) => (MONEY.has(m) ? money(v) : m === 'cr' || m === 'roi' ? pct(v) : num(v)), [money, pct, num]);
    const metricLabel = (m) => t(`metrics.${m}`);
    // Spend and ad ids are not something free traffic lacks.
    const needs = !loading && state.needs
        ? { ...state.needs, items: state.needs.items.filter((n) => !(free && ['cost', 'ad_id'].includes(n.key))) } : null;
    const widen = () => {
        const from = new Date(`${range.to}T00:00:00Z`);
        from.setUTCDate(from.getUTCDate() - 89);
        setRange({ from: from.toISOString().slice(0, 10), to: range.to, preset: 'custom' });
    };
    const rangeDays = Math.round((new Date(range.to) - new Date(range.from)) / 86400000) + 1;
    const duration = (minutes) => {
        if (minutes === null || minutes === undefined) return '—';
        const [v, unit] = minutes < 60 ? [minutes, 'minute'] : minutes < 2880 ? [minutes / 60, 'hour'] : [minutes / 1440, 'day'];
        return new Intl.NumberFormat(locale, { style: 'unit', unit, unitDisplay: 'long', maximumFractionDigits: v < 10 && unit !== 'minute' ? 1 : 0 }).format(v);
    };
    const day = (iso) => new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`));
    // 2023-01-01 was a Sunday, so weekday 0 lands on it.
    const weekday = (w) => new Intl.DateTimeFormat(locale, { weekday: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2023, 0, 1 + w)));
    const hours = (list) => list.map((h) => `${String(h.hour).padStart(2, '0')}:00`).join(', ');
    const rowName = (r, dim) => (dim === 'country' ? localizedCountryName(r.id, language, r.name) : r.name);
    const profitColor = (v) => (v > 0 ? 'var(--color-success)' : v < 0 ? 'var(--color-danger)' : undefined);
    const csvButton = (onClick) => (
        <button type="button" className="btn btn-secondary btn-sm" onClick={onClick}><Download className="w-4 h-4" />{t('trends.exportCsv')}</button>
    );
    const fileName = `insights_${report}_${range.from}_${range.to}.csv`;

    const table = (header, rows) => (
        <div className="page-card" style={{ padding: 0 }}>
            <div className="overflow-x-auto">
                <table className="page-table">
                    <thead><tr>{header.map((h, i) => <th key={i} style={{ textAlign: h.num ? 'right' : 'left' }}>{h.label}</th>)}</tr></thead>
                    <tbody>{rows}</tbody>
                </table>
            </div>
        </div>
    );

    const renderSummary = () => {
        const { advice, hours: h, funnel, fatigue, delay, forecast, totals } = data;
        const open = t('insights.details');
        return (
            <>
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    {(free ? ['clicks', 'conversions', 'cr', 'revenue'] : ['cost', 'revenue', 'profit', 'roi']).map((m) => [m, m === 'profit' && !totals.cost ? null : totals[m]]).map(([m, v]) => (
                        <div key={m} className="page-card">
                            <div className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{metricLabel(m)}</div>
                            <div className="text-xl font-semibold" style={{ color: m === 'profit' ? profitColor(v) : 'var(--color-text-primary)' }}>{byMetric(m, v)}</div>
                        </div>
                    ))}
                </div>
                <div className="grid lg:grid-cols-2 gap-4">
                    {free && data.organic && (
                        <Card title={t('insights.tab_organic')} onOpen={() => openReport('organic')} openLabel={open}>
                            <p>{organicText(data.organic)}</p>
                            {[...data.organic.grew.slice(0, 3), ...data.organic.fell.slice(0, 3)].map((r) => (
                                <div key={r.id} className="flex items-center justify-between gap-3">
                                    <span className="truncate" style={{ color: 'var(--color-text-primary)' }} title={r.name}>{shortUrl(rowName(r, data.organic.dimension))}</span>
                                    <span className="flex items-center gap-3"><Verdict code={r.verdict} t={t} /><b>{num(r.prev_clicks)} → {num(r.clicks)}</b></span>
                                </div>
                            ))}
                        </Card>
                    )}
                    {free && data.organic && (
                        <Card title={t('insights.channelsTitle')} onOpen={() => openReport('organic')} openLabel={open}>{channelRows(data.organic.channels)}</Card>
                    )}
                    {!free && <Card title={t('insights.tab_advice')} onOpen={() => openReport('advice')} openLabel={open}>
                        {!advice.has_cost ? <p>{t('insights.noCost')}</p> : (
                            <>
                                {advice.stop.length === 0 && advice.scale.length === 0 && <p>{t('insights.adviceNone')}</p>}
                                {[...advice.stop, ...advice.scale].map((r) => (
                                    <div key={r.id} className="flex items-center justify-between gap-3">
                                        <span className="truncate" style={{ color: 'var(--color-text-primary)' }}>{r.name}</span>
                                        <span className="flex items-center gap-3"><Verdict code={r.verdict} t={t} /><b style={{ color: profitColor(r.profit) }}>{money(r.profit)}</b></span>
                                    </div>
                                ))}
                            </>
                        )}
                    </Card>}
                    <Card title={t('insights.tab_heatmap')} onOpen={() => openReport('heatmap')} openLabel={open}>{hoursText(h.best, h.worst)}</Card>
                    <Card title={t('insights.tab_funnel')} onOpen={() => openReport('funnel')} openLabel={open}><p>{funnelText(funnel)}</p></Card>
                    {!free && <Card title={t('insights.tab_fatigue')} onOpen={() => openReport('fatigue')} openLabel={open}>
                        {fatigue.tired.length ? fatigue.tired.map((r) => <div key={r.id} className="flex justify-between gap-3"><span className="truncate" style={{ color: 'var(--color-text-primary)' }}>{r.name}</span><Verdict code="tired" t={t} /></div>)
                            : <p>{t(fatigue.counts.ok + fatigue.counts.watch > 0 ? 'insights.fatigueNone' : 'insights.littleData')}</p>}
                    </Card>}
                    <Card title={t('insights.tab_delay')} onOpen={() => openReport('delay')} openLabel={open}><p>{delayText(delay)}</p></Card>
                    <Card title={t('insights.tab_forecast')} onOpen={() => openReport('forecast')} openLabel={open}><p>{forecastText(forecast)}</p></Card>
                </div>
            </>
        );
    };

    const shortUrl = (v) => String(v).replace(/^https?:\/\/(www\.)?/, '');
    const organicText = (o) => (o.totals.verdict === 'little_data' ? t('insights.littleData')
        : t(`insights.organic_${o.totals.verdict === 'new' ? 'grew' : o.totals.verdict}`, { now: num(o.totals.clicks), was: num(o.totals.prev_clicks) }));
    const channelRows = (channels) => channels.filter((c) => c.clicks + c.prev_clicks > 0).map((c) => (
        <div key={c.key} className="grid items-center gap-3" style={{ gridTemplateColumns: 'minmax(110px, 190px) 1fr minmax(90px, auto)' }}>
            <span style={{ color: 'var(--color-text-primary)' }}>{t(`insights.channel_${c.key}`)}</span>
            <Bar share={c.share} />
            <span style={NUM}><b>{num(c.clicks)}</b> · {pct(c.share, 1)}</span>
        </div>
    ));

    const hoursText = (best, worst) => (best.length || worst.length ? (
        <>
            {best.length > 0 && <p>{t('insights.bestHours', { hours: hours(best) })}</p>}
            {worst.length > 0 && <p>{t('insights.worstHours', { hours: hours(worst) })}</p>}
        </>
    ) : <p>{t('insights.hoursEven')}</p>);
    const funnelText = (f) => {
        if (f.steps[0].count === 0) return t('insights.noData');
        if (!f.worst_drop) return t('insights.funnelSteady');
        const step = t(`insights.step_${f.worst_drop.key}`);
        return t('insights.funnelWorse', { step, pct: num(f.worst_drop.drop_pct, 1) });
    };
    const delayText = (d) => (d.conversions === 0 ? t('insights.noData')
        : t('insights.delayText', { half: duration(d.minutes.p50), most: duration(d.minutes.p90) }));
    const forecastMetric = (totals) => {
        const wanted = fcMetric && !(free && PAID_METRICS.has(fcMetric)) ? fcMetric : free ? (totals.revenue > 0 ? 'revenue' : 'clicks') : 'profit';
        return totals[wanted] === null ? 'clicks' : wanted;
    };
    const forecastText = (f) => {
        // Without spend "profit" would just be the income under a better name.
        if (!f.enough_data || (!free && f.totals.cost !== 0)) return paidForecastText(f);
        const m = f.totals.revenue > 0 ? 'revenue' : 'clicks';
        const value = byMetric(m, f.totals[m]);
        const low = byMetric(m, f.totals[`low_${m}`]);
        const high = byMetric(m, f.totals[`high_${m}`]);
        return t('insights.forecastFree', { metric: metricLabel(m), days: f.horizon, value, low, high });
    };
    const paidForecastText = (f) => (f.enough_data
        ? t('insights.forecastText', { days: f.horizon, value: money(f.totals.profit), low: money(f.totals.low_profit), high: money(f.totals.high_profit) })
        : t(f.reason === 'no_recent_traffic' ? 'insights.how_recent' : 'insights.how_history'));

    const dimName = (d) => ({ creative: t('insights.dimCreative'), entry_page: t('insights.dimPage'), param_utm_source: t('insights.dimTag') }[d] || getDimensionLabel(d, t));
    const dimSelect = DIMENSIONS[report] && (
        <div style={{ width: 260 }}>
            <FieldSelect
                value={activeDim || data?.dimension || 'entry_page'}
                onChange={(d) => setDims({ ...dims, [report]: d })}
                fields={dimOptions.map((d) => ({ value: d, label: dimName(d) }))}
                params={urlParams}
                asParam
            />
        </div>
    );

    const renderOrganic = () => (
        <>
            <Note>{organicText(data)}</Note>
            <div className="page-card space-y-3 text-sm">
                <h3 className="page-title" style={{ fontSize: 15 }}>{t('insights.channelsTitle')}</h3>
                {channelRows(data.channels)}
            </div>
            <div className="flex justify-end">{csvButton(() => saveCsv(fileName,
                ['name', 'verdict', 'clicks', 'prev_clicks', 'change_pct', 'conversions', 'cr', 'revenue', 'epc'],
                data.rows.map((r) => [rowName(r, data.dimension), r.verdict, r.clicks, r.prev_clicks, r.change_pct, r.conversions, r.cr, r.revenue, r.epc])))}</div>
            {table([
                { label: dimName(data.dimension) }, { label: t('insights.verdict') }, { label: t('insights.visits'), num: 1 }, { label: t('insights.was'), num: 1 }, { label: t('insights.changeCol'), num: 1 },
                { label: metricLabel('conversions'), num: 1 }, { label: 'CR', num: 1 }, { label: metricLabel('revenue'), num: 1 },
            ], data.rows.map((r) => (
                <tr key={r.id}>
                    <td style={{ fontWeight: 500, maxWidth: 420, overflowWrap: 'anywhere' }}>{shortUrl(rowName(r, data.dimension))}</td><td><Verdict code={r.verdict} t={t} /></td>
                    <td style={NUM}>{num(r.clicks)}</td><td style={{ ...NUM, color: 'var(--color-text-muted)' }}>{num(r.prev_clicks)}</td>
                    <td style={NUM}>{r.change_pct === null ? '—' : `${r.change_pct > 0 ? '+' : ''}${pct(r.change_pct, 1)}`}</td>
                    <td style={NUM}>{num(r.conversions)}</td><td style={NUM}>{pct(r.cr)}</td><td style={NUM}>{money(r.revenue)}</td>
                </tr>
            )))}
            <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('insights.comparedWith', { from: day(data.prev_from), to: day(data.prev_to) })}</p>
        </>
    );

    const renderAdvice = () => {
        const late = data.conversions_arrive_minutes >= 1440;
        return (
            <>
                <Note>{t('insights.adviceText', { stop: data.counts.stop, scale: data.counts.scale, wait: data.counts.wait, loss: money(data.wasted_cost) })}</Note>
                {late && <Note tone="warn">{t('insights.lateWarning', { time: duration(data.conversions_arrive_minutes) })}</Note>}
                <div className="flex justify-end">{csvButton(() => saveCsv(fileName,
                    ['name', 'verdict', 'clicks', 'paid_conversions', 'break_even_conversions', 'cost', 'revenue', 'profit', 'roi'],
                    data.rows.map((r) => [rowName(r, data.dimension), r.verdict, r.clicks, r.paid_conversions, r.break_even_conversions, r.cost, r.revenue, r.profit, r.roi])))}</div>
                {table([
                    { label: dimName(data.dimension) }, { label: t('insights.verdict') }, { label: t('insights.why') },
                    { label: metricLabel('clicks'), num: 1 }, { label: t('insights.paid'), num: 1 }, { label: t('insights.breakEven'), num: 1 },
                    { label: metricLabel('cost'), num: 1 }, { label: metricLabel('revenue'), num: 1 }, { label: metricLabel('profit'), num: 1 }, { label: 'ROI', num: 1 },
                ], data.rows.map((r) => (
                    <tr key={r.id}>
                        <td style={{ fontWeight: 500 }}>{rowName(r, data.dimension)}</td>
                        <td><Verdict code={r.verdict} t={t} /></td>
                        <td style={{ color: 'var(--color-text-secondary)', minWidth: 200 }}>{t(`insights.reason_${r.reason}`)}</td>
                        <td style={NUM}>{num(r.clicks)}</td><td style={NUM}>{num(r.paid_conversions)}</td><td style={NUM}>{num(r.break_even_conversions, 1)}</td>
                        <td style={NUM}>{money(r.cost)}</td><td style={NUM}>{money(r.revenue)}</td>
                        <td style={{ ...NUM, color: profitColor(r.profit) }}>{money(r.profit)}</td><td style={NUM}>{pct(r.roi)}</td>
                    </tr>
                )))}
            </>
        );
    };

    const renderHeatmap = () => {
        const cells = {};
        data.cells.forEach((c) => { cells[`${c.weekday}-${c.hour}`] = c; });
        // Amounts are per one such weekday, so a range with five Mondays and
        // four Sundays does not make Monday look stronger.
        const value = (c) => {
            if (!c || c[heatMetric] === null) return null;
            return heatMetric === 'cr' || heatMetric === 'roi' ? c[heatMetric] : c[heatMetric] / c.times;
        };
        const max = Math.max(0.0001, ...data.cells.map((c) => Math.abs(value(c) ?? 0)));
        const diverging = heatMetric === 'profit' || heatMetric === 'roi';
        const paint = (v) => {
            if (v === null || v === 0) return 'var(--color-bg-soft)';
            const hue = diverging ? (v > 0 ? 'var(--color-success)' : 'var(--color-danger)') : 'var(--color-primary)';
            return `color-mix(in srgb, ${hue} ${Math.round(10 + 75 * Math.min(1, Math.abs(v) / max))}%, var(--color-bg-soft))`;
        };
        const show = (v) => (v === null ? '—' : MONEY.has(heatMetric) ? money(v) : heatMetric === 'cr' || heatMetric === 'roi' ? pct(v) : num(v, 1));
        const order = [1, 2, 3, 4, 5, 6, 0];
        const visible = HEAT_METRICS.filter((m) => !(free && PAID_METRICS.has(m))).filter((m) => m === heatMetric || data.cells.some((c) => c[m] !== null));
        return (
            <>
                <Note>{hoursText(data.best_hours, data.worst_hours)}</Note>
                <div className="page-card space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <select className="form-select" style={{ width: 'auto', padding: '7px 36px 7px 12px' }} aria-label={t('insights.metric')} value={heatMetric} onChange={(e) => setHeatMetric(e.target.value)}>
                            {visible.map((m) => <option key={m} value={m}>{metricLabel(m)}</option>)}
                        </select>
                        {csvButton(() => saveCsv(fileName, ['weekday', 'hour', 'clicks', 'conversions', 'cr', 'cost', 'revenue', 'profit', 'roi'],
                            data.cells.map((c) => [weekday(c.weekday), c.hour, c.clicks, c.conversions, c.cr, c.cost, c.revenue, c.profit, c.roi])))}
                    </div>
                    <div className="overflow-x-auto">
                        <div style={{ minWidth: 760, display: 'grid', gridTemplateColumns: '44px repeat(24, minmax(0, 1fr))', gap: 2 }}>
                            <span />
                            {Array.from({ length: 24 }, (_, h) => <span key={h} className="text-xs text-center" style={{ color: 'var(--color-text-muted)' }}>{h}</span>)}
                            {order.map((w) => (
                                <React.Fragment key={w}>
                                    <span className="text-xs self-center" style={{ color: 'var(--color-text-secondary)' }}>{weekday(w)}</span>
                                    {Array.from({ length: 24 }, (_, h) => {
                                        const c = cells[`${w}-${h}`];
                                        const v = value(c);
                                        const label = `${weekday(w)} ${String(h).padStart(2, '0')}:00 · ${metricLabel(heatMetric)}: ${show(v)} · ${metricLabel('clicks')}: ${num(c?.clicks || 0)} · ${metricLabel('conversions')}: ${num(c?.conversions || 0)}`;
                                        return <div key={h} role="img" aria-label={label} title={label} style={{ height: 30, borderRadius: 4, background: paint(v) }} />;
                                    })}
                                </React.Fragment>
                            ))}
                        </div>
                    </div>
                    <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('insights.heatHint')}</p>
                </div>
            </>
        );
    };

    const renderFunnel = () => {
        const arrow = { worse: '↓', better: '↑', same: '≈' };
        return (
            <>
                <Note>{funnelText(data)}</Note>
                <div className="page-card space-y-4">
                    {data.steps.map((s) => (
                        <div key={s.key} className="space-y-1.5">
                            <div className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                                <span className="font-medium">{t(`insights.step_${s.key}`)}</span>
                                <span style={{ fontVariantNumeric: 'tabular-nums' }}>
                                    <b>{num(s.count)}</b> <span style={{ color: 'var(--color-text-muted)' }}>· {pct(s.of_all)}</span>
                                </span>
                            </div>
                            <Bar share={s.of_all} />
                            {s.rate !== null && (
                                <div className="text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                    {t('insights.fromPrevStep', { rate: pct(s.rate), before: pct(s.prev_rate) })}
                                    {s.change && <span style={{ color: s.change === 'worse' ? 'var(--color-danger)' : s.change === 'better' ? 'var(--color-success)' : undefined }}> {arrow[s.change]} {t(`insights.change_${s.change}`)}</span>}
                                </div>
                            )}
                        </div>
                    ))}
                    {data.landing.views > 0 && (
                        <p className="text-sm" style={{ color: 'var(--color-text-secondary)' }}>
                            {t('insights.landingText', { views: num(data.landing.views), rate: pct(data.landing.rate), before: pct(data.landing.prev_rate) })}
                        </p>
                    )}
                    <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('insights.comparedWith', { from: day(data.prev_from), to: day(data.prev_to) })}</p>
                </div>
            </>
        );
    };

    const renderFatigue = () => {
        const change = (now, was) => (
            <td style={NUM}>{pct(now)} <span style={{ color: 'var(--color-text-muted)' }}>← {pct(was)}</span></td>
        );
        return (
            <>
                <Note>{t('insights.fatigueText', { tired: data.counts.tired, watch: data.counts.watch, ok: data.counts.ok })}</Note>
                <div className="flex justify-end">{csvButton(() => saveCsv(fileName,
                    ['id', 'name', 'verdict', 'clicks', 'prev_clicks', 'ctr', 'prev_ctr', 'cr', 'prev_cr', 'roi', 'prev_roi', 'cost', 'revenue'],
                    data.rows.map((r) => [r.id, r.name, r.verdict, r.clicks, r.prev_clicks, r.ctr, r.prev_ctr, r.cr, r.prev_cr, r.roi, r.prev_roi, r.cost, r.revenue])))}</div>
                {table([
                    { label: dimName(data.dimension) }, { label: t('insights.verdict') }, { label: metricLabel('clicks'), num: 1 },
                    { label: 'CTR', num: 1 }, { label: 'CR', num: 1 }, { label: 'ROI', num: 1 }, { label: metricLabel('cost'), num: 1 },
                ], data.rows.map((r) => (
                    <tr key={r.id}>
                        <td style={{ fontWeight: 500 }}>{r.name}</td><td><Verdict code={r.verdict} t={t} /></td><td style={NUM}>{num(r.clicks)}</td>
                        {change(r.ctr, r.prev_ctr)}{change(r.cr, r.prev_cr)}{change(r.roi, r.prev_roi)}<td style={NUM}>{money(r.cost)}</td>
                    </tr>
                )))}
                <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('insights.fatigueHint')} {t('insights.comparedWith', { from: day(data.prev_from), to: day(data.prev_to) })}</p>
            </>
        );
    };

    const renderSignificance = () => {
        const max = Math.max(0.01, ...data.rows.map((r) => r.cr_high));
        const leader = data.rows.find((r) => r.verdict === 'leader');
        const text = {
            winner: () => t('insights.sigWinner', { name: rowName(leader, data.dimension) }),
            unclear: () => (data.more_clicks_needed > 0 ? t('insights.sigUnclear', { clicks: num(data.more_clicks_needed) }) : t('insights.sigUnclearPlain')),
            little_data: () => t('insights.littleData'),
            one_variant: () => t('insights.sigOne'),
        }[data.verdict]();
        return (
            <>
                <Note>{text}{data.epc_leader && <> {t('insights.sigEpc', { name: data.epc_leader })}</>}</Note>
                <div className="flex justify-end">{csvButton(() => saveCsv(fileName,
                    ['name', 'verdict', 'clicks', 'conversions', 'cr', 'cr_low', 'cr_high', 'confidence', 'epc'],
                    data.rows.map((r) => [rowName(r, data.dimension), r.verdict, r.clicks, r.conversions, r.cr, r.cr_low, r.cr_high, r.confidence, r.epc])))}</div>
                {table([
                    { label: dimName(data.dimension) }, { label: t('insights.verdict') }, { label: metricLabel('clicks'), num: 1 }, { label: metricLabel('conversions'), num: 1 },
                    { label: 'CR', num: 1 }, { label: t('insights.crRange') }, { label: t('insights.confidence'), num: 1 }, { label: 'EPC', num: 1 },
                ], data.rows.map((r) => (
                    <tr key={r.id}>
                        <td style={{ fontWeight: 500 }}>{rowName(r, data.dimension)}</td><td><Verdict code={r.verdict} t={t} /></td>
                        <td style={NUM}>{num(r.clicks)}</td><td style={NUM}>{num(r.conversions)}</td><td style={NUM}>{pct(r.cr)}</td>
                        <td style={{ minWidth: 200 }} title={`${pct(r.cr_low)} – ${pct(r.cr_high)}`}>
                            <div style={{ position: 'relative', height: 14 }}>
                                <div style={{ position: 'absolute', top: 6, height: 2, left: `${(r.cr_low / max) * 100}%`, width: `${((r.cr_high - r.cr_low) / max) * 100}%`, background: 'var(--color-text-muted)' }} />
                                <div style={{ position: 'absolute', top: 2, width: 10, height: 10, borderRadius: 5, left: `calc(${(r.cr / max) * 100}% - 5px)`, background: 'var(--color-primary)' }} />
                            </div>
                            <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{pct(r.cr_low)} – {pct(r.cr_high)}</span>
                        </td>
                        <td style={NUM}>{pct(r.confidence, 1)}</td><td style={NUM}>{r.epc === null ? '—' : `${currencySymbol()}${num(r.epc, 4)}`}</td>
                    </tr>
                )))}
                <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('insights.sigHint')}</p>
            </>
        );
    };

    const renderDelay = () => (
        <>
            <Note>{delayText(data)}</Note>
            {data.conversions > 0 && (
                <div className="page-card space-y-3">
                    {data.buckets.map((b) => (
                        <div key={b.key} className="grid items-center gap-3 text-sm" style={{ gridTemplateColumns: 'minmax(90px, 150px) 1fr minmax(110px, auto)' }}>
                            <span>{t(`insights.bucket_${b.key}`)}</span>
                            <Bar share={b.share} />
                            <span style={NUM}><b>{num(b.count)}</b> · {pct(b.share, 1)}</span>
                        </div>
                    ))}
                    <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('insights.delayHint')}</p>
                </div>
            )}
        </>
    );

    const renderPayback = () => {
        const last = [...data.points].reverse().find((p) => p.returned_pct !== null);
        const cell = (p) => (
            <td key={p.day} style={{ ...NUM, background: p.returned_pct === null ? undefined : `color-mix(in srgb, ${p.returned_pct >= 100 ? 'var(--color-success)' : 'var(--color-primary)'} ${Math.round(Math.min(35, p.returned_pct / 5))}%, transparent)` }}>
                {p.returned_pct === null ? '—' : `${pct(p.returned_pct, 1)}${p.complete ? '' : '*'}`}
            </td>
        );
        const head = (d) => `D${d}`;
        return (
            <>
                <Note>{data.payback_day !== null ? t('insights.paybackYes', { day: data.payback_day })
                    : last ? t('insights.paybackNo', { day: last.day, pct: num(last.returned_pct, 1) }) : t('insights.littleData')}</Note>
                <div className="flex justify-end">{csvButton(() => saveCsv(fileName,
                    ['start', 'clicks', 'cost', ...data.points.map((p) => `${head(p.day)}_pct`)],
                    data.cohorts.map((c) => [c.start, c.clicks, c.cost, ...c.points.map((p) => p.returned_pct)])))}</div>
                {table([
                    { label: t(data.cohort_unit === 'week' ? 'insights.clickWeek' : 'insights.clickDay') }, { label: metricLabel('clicks'), num: 1 }, { label: metricLabel('cost'), num: 1 },
                    ...data.points.map((p) => ({ label: head(p.day), num: 1 })),
                ], [
                    <tr key="all"><td style={{ fontWeight: 700 }}>{t('trends.total')}</td>
                        <td style={NUM}>{num(data.cohorts.reduce((a, c) => a + c.clicks, 0))}</td><td style={NUM}>{money(data.cohorts.reduce((a, c) => a + c.cost, 0))}</td>{data.points.map(cell)}</tr>,
                    ...data.cohorts.map((c) => (
                        <tr key={c.start}><td>{day(c.start)}</td><td style={NUM}>{num(c.clicks)}</td><td style={NUM}>{money(c.cost)}</td>{c.points.map(cell)}</tr>
                    )),
                ])}
                <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('insights.paybackHint')}</p>
            </>
        );
    };

    const renderForecast = () => {
        const metric = forecastMetric(data.totals);
        const css = getComputedStyle(document.documentElement);
        const primary = css.getPropertyValue('--color-primary').trim() || '#f05a3c';
        const muted = css.getPropertyValue('--color-text-muted').trim() || '#888';
        const grid = css.getPropertyValue('--color-border').trim() || '#ddd';
        const H = data.history.length;
        const pad = Array(Math.max(0, H - 1)).fill(null);
        const lastReal = data.history[H - 1][metric];
        const future = (key) => [...pad, lastReal, ...data.days.map((d) => d[key])];
        const line = { borderWidth: 2, pointRadius: 0, pointHoverRadius: 5, tension: 0.2 };
        const chart = {
            labels: [...data.history, ...data.days].map((d) => day(d.date)),
            datasets: [
                { ...line, label: t('insights.fact'), data: data.history.map((d) => d[metric]), borderColor: primary, backgroundColor: primary },
                { ...line, label: t('insights.forecastLine'), data: future(metric), borderColor: primary, backgroundColor: primary, borderDash: [6, 4] },
                { ...line, label: t('insights.lowLine'), data: future(`low_${metric}`), borderWidth: 0, borderColor: muted, backgroundColor: muted, fill: false },
                { ...line, label: t('insights.highLine'), data: future(`high_${metric}`), borderWidth: 0, borderColor: muted, backgroundColor: `color-mix(in srgb, ${primary} 15%, transparent)`, fill: '-1' },
            ],
        };
        const options = {
            responsive: true, maintainAspectRatio: false, animation: false, interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    filter: (item) => item.raw !== null && (item.datasetIndex === 0 || item.dataIndex >= H),
                    callbacks: { label: (item) => `${item.dataset.label}: ${byMetric(metric, item.raw)}` },
                },
            },
            scales: {
                x: { grid: { display: false }, ticks: { color: muted, maxRotation: 0, autoSkipPadding: 16 } },
                y: { grid: { color: grid }, border: { display: false }, ticks: { color: muted, callback: (v) => num(v) } },
            },
        };
        const lowKey = `low_${metric}`;
        const highKey = `high_${metric}`;
        const box = (title, s) => (
            <div className="page-card">
                <div className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{title}</div>
                <div className="text-xl font-semibold">≈ {byMetric(metric, s[metric])}</div>
                <div className="text-xs" style={{ color: 'var(--color-text-secondary)' }}>{t('insights.rangeText', { low: byMetric(metric, s[lowKey]), high: byMetric(metric, s[highKey]) })}</div>
            </div>
        );
        const shown = ['profit', 'revenue', 'cost', 'conversions', 'clicks'].filter((m) => data.totals[m] !== null && !(free && PAID_METRICS.has(m)));
        return (
            <>
                <Note tone="warn">
                    {t('insights.forecastWarning')} {t(`insights.reliability_${data.reliability}`)}
                    {data.typical_error_pct !== null && <> {t('insights.forecastError', { pct: num(data.typical_error_pct) })}</>}
                </Note>
                <div className="grid sm:grid-cols-2 gap-3">
                    {box(t('insights.nextDays', { days: data.horizon }), data.totals)}
                    {box(t('insights.wholeMonth', { date: day(data.month.until) }), data.month)}
                </div>
                <div className="page-card space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <select className="form-select" style={{ width: 'auto', padding: '7px 36px 7px 12px' }} aria-label={t('insights.metric')} value={metric} onChange={(e) => setFcMetric(e.target.value)}>
                            {shown.map((m) => <option key={m} value={m}>{metricLabel(m)}</option>)}
                        </select>
                        {csvButton(() => saveCsv(fileName, ['date', ...shown.flatMap((m) => [m, `low_${m}`, `high_${m}`])],
                            data.days.map((d) => [d.date, ...shown.flatMap((m) => [d[m], d[`low_${m}`], d[`high_${m}`]])])))}
                    </div>
                    <div style={{ height: 300 }}><Line data={chart} options={options} /></div>
                    <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('insights.forecastLegend')}</p>
                </div>
            </>
        );
    };

    const setup = needs?.items.length > 0 && <SetupCard needs={needs} user={user} t={t} onWiden={rangeDays < 90 && report !== 'forecast' ? widen : null} />;
    const render = {
        summary: renderSummary, organic: renderOrganic, advice: renderAdvice, heatmap: renderHeatmap, funnel: renderFunnel, fatigue: renderFatigue,
        significance: renderSignificance, delay: renderDelay, payback: renderPayback, forecast: renderForecast,
    }[report];

    return (
        <div className="space-y-4">
            <div className="page-card flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div className="text-sm font-medium">{t('insights.trafficQuestion')}</div>
                    <div className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t(free ? 'insights.trafficFreeText' : 'insights.trafficPaidText')}</div>
                </div>
                <div className="flex gap-1.5">
                    {['free', 'paid'].map((kind) => (
                        <button key={kind} type="button" aria-pressed={traffic === kind} onClick={() => chooseTraffic(kind)} className={`btn btn-sm ${traffic === kind ? 'btn-primary' : 'btn-secondary'}`}>
                            {t(`insights.traffic_${kind}`)}
                        </button>
                    ))}
                </div>
            </div>
            <div className="flex flex-wrap gap-1.5" role="tablist">
                {REPORTS.filter(([id]) => !HIDDEN[traffic].includes(id)).map(([id, Icon]) => (
                    <button key={id} type="button" role="tab" aria-selected={report === id} onClick={() => openReport(id)} className={`btn btn-sm ${report === id ? 'btn-primary' : 'btn-secondary'}`}>
                        {React.createElement(Icon, { className: 'w-4 h-4' })}{t(`insights.tab_${id}`)}
                    </button>
                ))}
            </div>
            <div className="page-card space-y-3">
                <p className="text-sm" style={{ color: 'var(--color-text-secondary)' }}>{t(`insights.about_${report}`)}
                    {report === 'forecast' && onOpenTrend && <> <button type="button" className="underline" style={{ color: 'var(--color-primary)' }} onClick={onOpenTrend}>{t('insights.openTrend')}</button></>}
                </p>
                <div className="flex flex-wrap items-center gap-3">
                    {report !== 'forecast' ? (
                        <DateRangePicker
                            dateFrom={range.from} dateTo={range.to} initialPreset={range.preset}
                            onChange={(from, to, preset) => setRange({ from, to, preset: preset || 'custom' })}
                            selectedTimezone={timezone} onTimezoneChange={setTimezone}
                        />
                    ) : (
                        <label className="flex items-center gap-2 text-sm"><CalendarClock className="w-4 h-4" />
                            <select className="form-select" style={{ width: 'auto', padding: '7px 36px 7px 12px' }} value={horizon} onChange={(e) => setHorizon(Number(e.target.value))}>
                                {[7, 14, 30].map((d) => <option key={d} value={d}>{t('insights.nextDays', { days: d })}</option>)}
                            </select>
                        </label>
                    )}
                    <AnalyticsEntityFilters
                        campaignIds={campaignIds} onCampaignChange={setCampaignIds} offerIds={offerIds} onOfferChange={setOfferIds}
                        landingIds={landingIds} onLandingChange={setLandingIds}
                    />
                    <ParamFilter value={paramFilters} onChange={setParamFilters} />
                    {dimSelect}
                    {report === 'significance' && (
                        <select className="form-select" style={{ width: 'auto', padding: '7px 36px 7px 12px' }} aria-label={t('insights.goal')} value={goal} onChange={(e) => setGoal(e.target.value)}>
                            <option value="conversion">{t('insights.goalConversion')}</option>
                            <option value="sale">{t('insights.goalSale')}</option>
                        </select>
                    )}
                </div>
            </div>
            {!loading && state.seam && <Note tone="warn">{t('dashboard.seamAvailableFrom', { date: state.seam.raw_available_from.split(' ')[0] })}</Note>}
            {loading ? (
                <div className="flex justify-center items-center h-64"><div className="animate-spin rounded-full h-10 w-10 border-b-2" style={{ borderColor: 'var(--color-primary)' }} /></div>
            ) : state.error ? <div className="alert alert-error text-sm">{state.error}</div>
                : data?.finance_hidden ? <Note tone="warn">{t('insights.financeHidden')}</Note>
                    : (
                        <>
                            {(needs?.blocked || report === 'summary') && setup}
                            {!needs?.blocked && render()}
                            {!needs?.blocked && report !== 'summary' && setup}
                        </>
                    )}
        </div>
    );
};

export default AnalyticsInsightsView;
