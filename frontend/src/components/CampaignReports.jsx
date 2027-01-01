import React, { useState, useEffect, useMemo } from 'react';
import axios from 'axios';
import { X, Download, Filter, BarChart3, Plus, Trash2, SlidersHorizontal, GripVertical, ChevronRight, ChevronLeft, AlertTriangle, GitCompareArrows, NotebookPen } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { currencySymbol, moneyAmount } from '../utils/currency';
import { localizedCountryName, localizedLanguageName } from '../utils/countryNames';
import DateRangePicker from './DateRangePicker';
import { getPresetDates, todayDate, usePresetRollover } from '../utils/dateRange';
import { useTimezone } from '../utils/useTimezone';
import ReportCustomizerModal from './ReportCustomizerModal';
import FieldSelect from './common/FieldSelect';
import { useUrlParams } from '../utils/urlParams';
import { ALL_REPORT_METRICS, PRESETS, REPORT_DIMENSIONS, getDimensionLabel, getDefaultTemplateColumns, getReportMetricTooltip, normalizeReportMetricIds, resolveInitialGroupLayers, persistLastAppliedGroupBy, DEFAULT_REPORT_LAYERS } from '../utils/reportMetrics';
import { ColumnResizeHandle } from './common/ColumnResize';
import { useIsDesktop, useResizableTableColumns } from './common/resizableColumns';
import { SortIcon } from './common/SortableTh';
import { shiftedPeriod, metricDelta } from '../utils/periodCompare';
import { DeltaBadge } from './common/PeriodCompare';
import StatusCount from './common/StatusCount';
import StatusColorDot from './common/StatusColorDot';
import { ImpactTableModal } from './CampaignChangeLog';
import { COLOR_COLUMN_KEYS, isStatusCountMetric } from '../utils/conversionTypesStore';
import { formatDateTime } from '../utils/timeFormat';
import { downloadCsv } from '../utils/csv';

const API_URL = '/api.php';
// The server lowers it to what its memory holds and says so (truncated).
const REPORT_ROW_LIMIT = 100000;
const REPORT_RENDER_STEP = 1000;
const FB_HIERARCHY_LAYERS = ['ad_campaign_id', 'adset_id', 'ad_id'];
const PINS_STORAGE_KEY = 'orbitra_report_pins';
const REPORT_SORT_STORAGE_KEY = 'orbitra_report_sort';
const DEFAULT_REPORT_SORT = { key: null, dir: 'desc' };
const REPORT_LAYER_PRESETS = [
    { id: 'facebook_hierarchy', label: 'Facebook Hierarchy', layers: FB_HIERARCHY_LAYERS },
    { id: 'facebook_names', label: 'Facebook Names (Campaign → AdSet → Ad)', layers: ['param_campaign_name', 'param_adset_name', 'param_ad_name'] },
    { id: 'domains', label: 'Domains (Domain → Campaign)', layers: ['domain', 'campaign_id'] },
    { id: 'referrers', label: 'Referrers (Domain → Page)', layers: ['referrer_domain', 'referrer'] },
    { id: 'geo', label: 'Geo (Country → City)', layers: ['country', 'region', 'city'] },
    { id: 'devices', label: 'Devices', layers: ['device_type', 'os', 'browser'] },
    { id: 'funnel', label: 'Funnel (Stream → Offer)', layers: ['stream_id', 'landing_id', 'offer_id'] },
    { id: 'time', label: 'Time (Day → Hour)', layers: ['day', 'hour'] },
    { id: 'subids', label: 'Sub IDs', layers: ['sub_id_1', 'sub_id_2', 'sub_id_3'] },
    { id: 'google', label: 'Google Ads', layers: ['campaign_id', 'keyword', 'creative_id'] },
];
// One-click groupings above the table — the everyday cuts (Keitaro shows
// them as tabs over its campaign report). Multi-level grouping and presets
// stay in the Columns window.
const QUICK_GROUP_DIMENSIONS = ['source_id', 'stream_id', 'offer_id', 'landing_id', 'country', 'device_type', 'os', 'sub_id_1', 'sub_id_2', 'sub_id_3', 'creative', 'creative_id', 'ad_campaign_id', 'param_campaign_name', 'param_adset_name', 'param_ad_name', 'day'];

const ENTITY_TYPE_BY_DIMENSION = {
    campaign_id: 'tracker_campaign',
    ad_campaign_id: 'ad_campaign',
    adset_id: 'adset',
    ad_id: 'ad'
};

// ad_entity_statuses entries are { status, effective }; an optimistic toggle
// writes a bare string. Both shapes must keep rendering (cached responses,
// in-flight marks).
const entityToggleStatus = (entry) => (typeof entry === 'string' ? entry : (entry && typeof entry === 'object' ? entry.status : undefined));
const entityEffectiveStatus = (entry) => (entry && typeof entry === 'object' && typeof entry.effective === 'string' ? entry.effective : null);

// Country and language layers arrive as codes ("DE", "ru"); show them as
// names in the UI language, the way Keitaro does. The raw code stays the
// grouping key (dimId), so filters and drill-down are unaffected.
const NAMED_CODE_DIMENSIONS = {
    country: localizedCountryName,
    language: localizedLanguageName,
};

const readSavedSort = () => {
    try {
        const v = JSON.parse(localStorage.getItem(REPORT_SORT_STORAGE_KEY) || 'null');
        return v && typeof v.key === 'string' && (v.dir === 'asc' || v.dir === 'desc') ? v : null;
    } catch { return null; }
};

// embedded: rendered as the Reports page of the main menu (a card of its own
// in the page flow) instead of the full-screen sheet the campaign list opens.
const CampaignReports = ({ campaignId, campaignName, onClose, embedded = false }) => {
    const [impactOpen, setImpactOpen] = useState(false);
    const [impactWindow, setImpactWindow] = useState(72);
    const { t, language } = useLanguage();
    const formatDimensionLabel = (dimension) => getDimensionLabel(dimension, t);
    // Buttons of one's own in the quick row: any field or URL parameter.
    const urlParams = useUrlParams(campaignId || 0);
    const [pins, setPins] = useState(() => {
        try {
            const saved = JSON.parse(localStorage.getItem(PINS_STORAGE_KEY) || '[]');
            return Array.isArray(saved) ? saved.filter(d => typeof d === 'string') : [];
        } catch { return []; }
    });
    const [pinning, setPinning] = useState(false);
    const savePins = (next) => {
        setPins(next);
        try { localStorage.setItem(PINS_STORAGE_KEY, JSON.stringify(next)); } catch { /* storage unavailable */ }
    };
    const [loading, setLoading] = useState(true);
    const [rows, setRows] = useState([]);
    const [layerKeys, setLayerKeys] = useState([]);
    // Ad id → preview from the creative library, for the ad and creative rows.
    const thumbByAd = useMemo(() => {
        const at = layerKeys.findIndex((k) => k === 'creative' || k === 'ad_id');
        const map = {};
        if (at >= 0) rows.forEach((r) => { if (r.creative_thumb) map[String(r.dim_ids?.[at])] = r.creative_thumb; });
        return map;
    }, [rows, layerKeys]);

    // Play/pause toggles (campaign_id layer = internal campaign state,
    // ad_id / adset_id / ad_campaign_id = a command to the ad network).
    // The tracker is not the source of truth for network state, so the mark
    // is optimistic: it flips on click and the notice carries the verdict.
    const [entityStatus, setEntityStatus] = useState({});
    const [togglingIds, setTogglingIds] = useState(new Set());
    const [toggleNotice, setToggleNotice] = useState(null);
    // Revenue↔ad linkage for the top banner ("62% of revenue linked to ads"):
    // quiet fetch, shown only when there is revenue and a gap to name.
    const [attributionHealth, setAttributionHealth] = useState(null);
    const [seamNote, setSeamNote] = useState(null);




    const handleToggleEntityStatus = async (dimKey, row) => {
        const entityId = String(row.dimId ?? '').trim();
        if (!/^\d+$/.test(entityId) || togglingIds.has(entityId)) return;

        const entityType = ENTITY_TYPE_BY_DIMENSION[dimKey];
        if (!entityType) return;

        const nextStatus = (entityToggleStatus(entityStatus[entityId]) || 'ACTIVE') === 'ACTIVE' ? 'PAUSED' : 'ACTIVE';
        setTogglingIds(prev => new Set(prev).add(entityId));
        try {
            const res = await axios.post(`${API_URL}?action=ad_entity_toggle_status`, {
                entity_type: entityType,
                entity_id: entityId,
                target_status: nextStatus
            });
            if (res.data.status === 'success') {
                setEntityStatus(prev => ({ ...prev, [entityId]: nextStatus }));
                const target = entityType === 'tracker_campaign' ? 'Orbitra' : 'Ads Manager';
                setToggleNotice({
                    type: 'success',
                    text: `${formatDimensionLabel(dimKey)} ${entityId} → ${nextStatus} in ${target}`
                });
            } else {
                const codeMap = { no_connection: 'automation.noConnection', unsupported_network: 'automation.unsupportedNetwork', invalid_id: 'automation.invalidId' };
                const text = (res.data.code && t(codeMap[res.data.code])) || res.data.message || t('automation.statusUpdateError');
                setToggleNotice({ type: 'error', text });
            }
        } catch {
            setToggleNotice({ type: 'error', text: t('automation.networkError') });
        } finally {
            setTogglingIds(prev => { const s = new Set(prev); s.delete(entityId); return s; });
            setTimeout(() => setToggleNotice(null), 4000);
        }
    };

    // A flat, single-dimension report by default — the multi-level drill-down is
    // an opt-in via the layer builder. Starting layered made every report look
    // like duplicated subtotal rows.
    const [layers, setLayers] = useState(() => resolveInitialGroupLayers(REPORT_LAYER_PRESETS));
    const [filters, setFilters] = useState([]);

    // Date & Timezone Picker. The range survives a reload of an open overlay
    // (sessionStorage); opening from Campaigns clears the key, so every fresh
    // open starts at today. A stored preset is re-derived, not replayed
    // as literal dates — "today" must still mean today tomorrow.
    const savedRange = (() => {
        try { return JSON.parse(sessionStorage.getItem('orbitra_reports_range') || 'null'); } catch { return null; }
    })();
    const todayPreset = (savedRange?.preset && savedRange.preset !== 'custom' && getPresetDates(savedRange.preset))
        || getPresetDates('today');
    const [dateFrom, setDateFrom] = useState(
        savedRange?.preset === 'custom'
            ? (savedRange?.from || todayPreset?.from || todayDate())
            : (todayPreset?.from || todayDate())
    );
    const [dateTo, setDateTo] = useState(
        savedRange?.preset === 'custom'
            ? (savedRange?.to || todayPreset?.to || todayDate())
            : (todayPreset?.to || todayDate())
    );

    const [timezone, setTimezone] = useTimezone();
    usePresetRollover(savedRange?.preset || 'today', dateFrom, dateTo, (from, to) => { setDateFrom(from); setDateTo(to); });

    // The attribution banner reads the period, so it has to run after the
    // dateFrom/dateTo state exists — referenced above it, the deps array hit
    // the temporal dead zone and the whole report crashed on mount.
    useEffect(() => {
        let cancelled = false;
        axios.get(`${API_URL}?action=revenue_attribution_health&date_from=${dateFrom}&date_to=${dateTo}&timezone=${encodeURIComponent(timezone)}`)
            .then(res => {
                if (!cancelled && res.data.status === 'success') setAttributionHealth(res.data.data);
            })
            .catch(() => {});
        return () => { cancelled = true; };
    }, [dateFrom, dateTo, timezone]);

    // Column customizer state
    const [customizerOpen, setCustomizerOpen] = useState(false);

    // Esc leaves the overlay (not while the Columns window is open on top).
    useEffect(() => {
        if (embedded || !onClose) return undefined;
        const onKey = (e) => {
            if (e.key === 'Escape' && !customizerOpen) onClose();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [embedded, onClose, customizerOpen]);
    const [chosenColumns, setChosenColumns] = useState(() => {
        try {
            const saved = localStorage.getItem('orbitra_report_columns');
            if (saved) return normalizeReportMetricIds(JSON.parse(saved));
        } catch { /* unreadable saved value — fall through */ }
        // No per-page selection yet — fall back to the user's default template
        const fromDefaultTemplate = getDefaultTemplateColumns();
        if (fromDefaultTemplate) return fromDefaultTemplate;
        return [...PRESETS.best];
    });

    // Drag-and-drop column state
    const [thDragIdx, setThDragIdx] = useState(null);
    const [thDragOverIdx, setThDragOverIdx] = useState(null);

    // Resizable columns — the report table is desktop-only, but the flag
    // keeps the controller honest below lg anyway.
    const isDesktop = useIsDesktop();
    const columnDefs = useMemo(
        () => [{ id: 'name', width: 300 }, ...chosenColumns.map(id => ({ id, width: 120 }))],
        [chosenColumns]
    );
    const colResize = useResizableTableColumns({ tableId: 'campaign_reports', columns: columnDefs, enabled: isDesktop });

    const handleThDragStart = (e, idx) => {
        // Firefox refuses to start a native drag until the payload is set.
        e.dataTransfer.setData('text/plain', String(idx));
        e.dataTransfer.effectAllowed = 'move';
        setThDragIdx(idx);
    };

    const handleThDragOver = (e, idx) => {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        if (thDragOverIdx !== idx) {
            setThDragOverIdx(idx);
        }
    };

    const handleThDrop = (e, targetIdx) => {
        e.preventDefault();
        if (thDragIdx !== null && thDragIdx !== targetIdx) {
            const copy = [...chosenColumns];
            const item = copy.splice(thDragIdx, 1)[0];
            copy.splice(targetIdx, 0, item);
            setChosenColumns(copy);
            localStorage.setItem('orbitra_report_columns', JSON.stringify(copy));
        }
        setThDragIdx(null);
        setThDragOverIdx(null);
    };

    const handleThDragEnd = () => {
        setThDragIdx(null);
        setThDragOverIdx(null);
    };

    const handleSaveColumns = (cols) => {
        setChosenColumns(cols);
        localStorage.setItem('orbitra_report_columns', JSON.stringify(cols));
    };

    const handleSaveLayers = (newLayers) => {
        const normalized = newLayers.length > 0 ? newLayers : [...DEFAULT_REPORT_LAYERS];
        setLayers(normalized);
        persistLastAppliedGroupBy(normalized);
    };

    const handleSaveFilters = (newFilters) => {
        setFilters(newFilters);
    };

    // Click-to-sort. A null key is the order the report always had (clicks,
    // biggest first); a saved sort on a column the user has since removed
    // falls back to it.
    const [sort, setSort] = useState(() => readSavedSort() || DEFAULT_REPORT_SORT);
    // Memoised on purpose: displayRows depends on it, and the entity-status
    // read depends on displayRows — a fresh object per render would refetch forever.
    const activeSort = useMemo(() => (
        sort.key !== null && (sort.key === 'name' || chosenColumns.includes(sort.key)) ? sort : DEFAULT_REPORT_SORT
    ), [sort, chosenColumns]);
    const requestSort = (key) => {
        const next = activeSort.key === key
            ? { key, dir: activeSort.dir === 'asc' ? 'desc' : 'asc' }
            // The default order already is clicks descending, so a first click
            // on Clicks has to change something: it goes straight to ascending.
            : { key, dir: activeSort.key === null && key === 'clicks' ? 'asc' : (key === 'name' ? 'asc' : 'desc') };
        setSort(next);
        try { localStorage.setItem(REPORT_SORT_STORAGE_KEY, JSON.stringify(next)); } catch { /* storage blocked */ }
    };

    // The report holds every row for the totals and the CSV; the table draws a
    // part of them, or a long grouping would freeze the browser.
    const [truncated, setTruncated] = useState(false);
    const [visibleCount, setVisibleCount] = useState(REPORT_RENDER_STEP);

    const fetchReport = async () => {
        setLoading(true);
        try {
            const params = {
                group_by: layers.join(','),
                limit: REPORT_ROW_LIMIT,
                date_from: dateFrom,
                date_to: dateTo
            };
            if (campaignId) params.campaign_id = campaignId;
            // The picker's timezone decides which day a click belongs to — send it.
            // Read the state, not localStorage: this fetch used to read the key
            // directly while the header rendered React state, so the two could
            // disagree about which period was on screen.
            if (timezone) params.timezone = timezone;
            if (filters.length > 0) {
                params.filters = JSON.stringify(filters);
            }
            const res = await axios.get(`${API_URL}?action=campaign_report`, { params });
            if (res.data.status === 'success') {
                setRows(res.data.data.rows || []);
                setTruncated(Boolean(res.data.data.truncated));
                setVisibleCount(REPORT_RENDER_STEP);
                setLayerKeys(res.data.data.layers || layers);
                setSeamNote(res.data.stats_seam?.raw_available_from || null);
            } else {
                alert(t('campaignReports.loadError') + (res.data.message || ''));
            }
        } catch (e) {
            console.error(e);
            alert(t('campaignReports.networkError'));
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchReport();
    }, [campaignId, layers.join(','), dateFrom, dateTo, JSON.stringify(filters), timezone]);

    // Optional period comparison (Stage 3): mirrors Campaigns.jsx — fetches the
    // comparison period with the exact same layers/filters and renders DeltaBadge
    // under every metric cell and in the sticky Totals row.
    const [compareOn, setCompareOn] = useState(() => {
        try { return localStorage.getItem('orbitra_reports_compare') === '1'; } catch { return false; }
    });
    const [comparePreset, setComparePreset] = useState(() => {
        try { return localStorage.getItem('orbitra_reports_compare_preset') || 'prev'; } catch { return 'prev'; }
    });
    const [compareRows, setCompareRows] = useState(null);
    const compareRange = useMemo(
        () => (compareOn ? shiftedPeriod(dateFrom, dateTo, comparePreset) : null),
        [compareOn, dateFrom, dateTo, comparePreset]
    );
    useEffect(() => {
        try { localStorage.setItem('orbitra_reports_compare', compareOn ? '1' : '0'); } catch { /* ignore */ }
        try { localStorage.setItem('orbitra_reports_compare_preset', comparePreset); } catch { /* ignore */ }
        if (!compareOn || !compareRange) { setCompareRows(null); return; }
        let cancelled = false;
        const params = {
            group_by: layers.join(','),
            limit: REPORT_ROW_LIMIT,
            date_from: compareRange.from,
            date_to: compareRange.to,
        };
        if (campaignId) params.campaign_id = campaignId;
        if (timezone) params.timezone = timezone;
        if (filters.length > 0) params.filters = JSON.stringify(filters);
        axios.get(`${API_URL}?action=campaign_report`, { params })
            .then(res => {
                if (!cancelled && res.data.status === 'success') {
                    setCompareRows(res.data.data?.rows || []);
                }
            })
            .catch(() => { if (!cancelled) setCompareRows(null); });
        return () => { cancelled = true; };
    }, [compareOn, comparePreset, compareRange, campaignId, layers.join(','), JSON.stringify(filters), timezone]);

    // Build the hierarchical tree from flat rows, then flatten into display rows
    const { displayRows, compareIndex } = useMemo(() => {
        const createEmptyAgg = () => ({
            clicks: 0,
            unique_clicks: 0,
            unique_clicks_stream: 0,
            unique_clicks_global: 0,
            visitors: 0,
            bots: 0,
            possible_bots: 0,
            proxies: 0,
            empty_referrers: 0,
            prelander_clicks: 0,
            lp_views: 0,
            lp_measured: 0,
            lp_clicks: 0,
            offer_clicks: 0,
            real_lp_clicks: 0,
            real_offer_clicks: 0,
            pwa_intents: 0,
            pwa_installs: 0,
            real_pwa_installs: 0,
            pwa_opens: 0,
            push_subscribed: 0,
            pwa_screen_views: 0,
            popup_shown: 0,
            popup_clicked: 0,
            popup_closed: 0,
            popup_conversions: 0,
            conversions: 0,
            purchases: 0,
            sales: 0,
            holds: 0,
            leads: 0,
            registrations: 0,
            deposits: 0,
            rejected: 0,
            trash: 0,
            cost: 0,
            fee: 0,
            impressions: 0,
            platform_clicks: 0,
            ad_status: null,
            revenue: 0,
            revenue_confirmed: 0,
            revenue_hold: 0,
            revenue_rejected: 0,
            revenue_trash: 0,
            revenue_registration: 0,
            revenue_deposit: 0,
            profit: 0,
            real_revenue: 0,
            real_profit: 0,
        });

        const addRow = (node, row) => {
            node.clicks += Number(row.clicks) || 0;
            node.unique_clicks += Number(row.unique_clicks) || 0;
            node.unique_clicks_stream += Number(row.unique_clicks_stream ?? row.unique_clicks) || 0;
            node.unique_clicks_global += Number(row.unique_clicks_global ?? row.unique_clicks) || 0;
            node.visitors += Number(row.visitors) || 0;
            node.bots += Number(row.bots) || 0;
            node.possible_bots += Number(row.possible_bots) || 0;
            node.proxies += Number(row.proxies) || 0;
            node.empty_referrers += Number(row.empty_referrers) || 0;
            const lpViews = Number(row.lp_views ?? row.prelander_clicks ?? row.clicks) || 0;
            node.prelander_clicks += lpViews;
            node.lp_views += lpViews;
            node.lp_measured += Number(row.lp_measured) || 0;
            node.lp_clicks += Number(row.lp_clicks ?? row.offer_clicks) || 0;
            node.offer_clicks += Number(row.offer_clicks) || 0;
            node.real_lp_clicks += Number(row.real_lp_clicks) || 0;
            node.real_offer_clicks += Number(row.real_offer_clicks) || 0;
            node.pwa_intents += Number(row.pwa_intents) || 0;
            node.pwa_installs += Number(row.pwa_installs) || 0;
            node.real_pwa_installs += Number(row.real_pwa_installs) || 0;
            node.pwa_opens += Number(row.pwa_opens) || 0;
            node.push_subscribed += Number(row.push_subscribed) || 0;
            node.pwa_screen_views += Number(row.pwa_screen_views) || 0;
            node.popup_shown += Number(row.popup_shown) || 0;
            node.popup_clicked += Number(row.popup_clicked) || 0;
            node.popup_closed += Number(row.popup_closed) || 0;
            node.popup_conversions += Number(row.popup_conversions) || 0;
            node.conversions += Number(row.conversions) || 0;
            const purchases = Number(row.purchases ?? row.sales) || 0;
            node.purchases += purchases;
            node.sales += purchases;
            const holds = Number(row.holds ?? row.leads) || 0;
            node.holds += holds;
            node.leads += holds;
            node.registrations += Number(row.registrations) || 0;
            node.deposits += Number(row.deposits) || 0;
            node.rejected += Number(row.rejected) || 0;
            node.trash += Number(row.trash) || 0;
            node.cost += Number(row.cost) || 0;
            node.fee += Number(row.fee) || 0;
            node.impressions += Number(row.impressions) || 0;
            node.platform_clicks += Number(row.platform_clicks) || 0;
            // First platform status seen on the row's clicks wins (per-entity
            // value; subtotals keep the top-level one).
            if (node.ad_status == null && row.ad_status != null) {
                node.ad_status = row.ad_status;
            }
            node.revenue += Number(row.revenue) || 0;
            node.revenue_confirmed += Number(row.revenue_confirmed) || 0;
            node.revenue_hold += Number(row.revenue_hold) || 0;
            node.revenue_rejected += Number(row.revenue_rejected) || 0;
            node.revenue_trash += Number(row.revenue_trash) || 0;
            node.revenue_registration += Number(row.revenue_registration) || 0;
            node.revenue_deposit += Number(row.revenue_deposit) || 0;
            node.profit += Number(row.profit) || (Number(row.revenue || 0) - Number(row.cost || 0));
            node.real_revenue += Number(row.real_revenue) || 0;
            node.real_profit += Number(row.real_profit) || 0;
        };

        const computeDerived = (node) => {
            // Keitaro: EPC/CPC divide by all clicks (mirrors orbitraComputeDerivedMetrics).
            const lpClickDenominator = node.clicks;
            node.sales = node.purchases;
            node.leads = node.holds;
            // Spend without the agency fee (clicks.cost carries spend WITH it).
            node.cabinet_cost = Math.max(0, node.cost - node.fee);
            // Platform-side: null (dash) unless a cost connection reported
            // counters for this grouping.
            node.cpm = node.impressions > 0 ? (node.cost * 1000) / node.impressions : null;
            node.platform_ctr = node.impressions > 0 ? (node.platform_clicks / node.impressions) * 100 : null;
            node.click_loss = node.platform_clicks > 0 ? (1 - node.visitors / node.platform_clicks) * 100 : null;
            node.uc_rate = node.clicks > 0 ? (node.unique_clicks / node.clicks) * 100 : 0;
            node.uc_rate_stream = node.clicks > 0 ? (node.unique_clicks_stream / node.clicks) * 100 : 0;
            node.uc_rate_global = node.clicks > 0 ? (node.unique_clicks_global / node.clicks) * 100 : 0;
            node.bot_rate = node.clicks > 0 ? (node.bots / node.clicks) * 100 : 0;
            node.lp_ctr = node.lp_views > 0 ? (node.lp_clicks / node.lp_views) * 100 : 0;
            node.real_lp_ctr = node.lp_views > 0 ? (node.real_lp_clicks / node.lp_views) * 100 : 0;
            // Zero installs → null, rendered as a dash (backend honesty rule).
            node.pwa_install_rate = node.clicks > 0 && node.real_pwa_installs > 0
                ? (node.real_pwa_installs / node.clicks) * 100
                : null;
            // Popup CTR: denominator is popup_shown; null (dash) when the
            // popup never rendered for anyone in the group.
            node.popup_ctr = node.popup_shown > 0 ? (node.popup_clicked / node.popup_shown) * 100 : null;
            node.cr = node.clicks > 0 ? (node.conversions / node.clicks) * 100 : 0;
            node.cr_all = node.cr;
            node.ucr = node.unique_clicks > 0 ? (node.conversions / node.unique_clicks) * 100 : 0;
            node.cr_sales = node.clicks > 0 ? (node.purchases / node.clicks) * 100 : 0;
            node.cr_holds = node.clicks > 0 ? (node.holds / node.clicks) * 100 : 0;
            node.cr_leads = node.cr_holds;
            node.cr_registrations = node.clicks > 0 ? (node.registrations / node.clicks) * 100 : 0;
            node.cr_deposits = node.clicks > 0 ? (node.deposits / node.clicks) * 100 : 0;
            node.cr_regs_to_deps = node.registrations > 0 ? (node.deposits / node.registrations) * 100 : 0;
            node.approve_rate = node.conversions > 0 ? (node.purchases / node.conversions) * 100 : 0;
            const nonTrash = node.purchases + node.holds + node.rejected;
            node.approve_rate_excl_trash = nonTrash > 0 ? (node.purchases / nonTrash) * 100 : 0;
            node.profit_confirmed = node.revenue_confirmed - node.cost;
            node.roi = node.cost > 0 ? (node.profit / node.cost) * 100 : 0;
            node.roi_confirmed = node.cost > 0 ? (node.profit_confirmed / node.cost) * 100 : 0;
            // Margin: profit ÷ revenue (ROI's sibling over revenue). Never derived
            // here before, so the column rendered 0.00% on every report row.
            node.profitability = node.revenue > 0 ? (node.profit / node.revenue) * 100 : 0;
            node.real_roi = node.cost > 0 ? (node.real_profit / node.cost) * 100 : 0;
            node.epc = lpClickDenominator > 0 ? node.revenue / lpClickDenominator : 0;
            node.epc_all = node.epc;
            node.epc_confirmed = lpClickDenominator > 0 ? node.revenue_confirmed / lpClickDenominator : 0;
            node.uepc_confirmed = node.unique_clicks > 0 ? node.revenue_confirmed / node.unique_clicks : 0;
            node.epc_hold = lpClickDenominator > 0 ? node.revenue_hold / lpClickDenominator : 0;
            node.uepc_hold = node.unique_clicks > 0 ? node.revenue_hold / node.unique_clicks : 0;
            node.epc_registration = lpClickDenominator > 0 ? node.revenue_registration / lpClickDenominator : 0;
            node.uepc_registration = node.unique_clicks > 0 ? node.revenue_registration / node.unique_clicks : 0;
            // CPV/EPV per visitors (all hits) — mirrors the backend formulas.
            node.epv = node.visitors > 0 ? node.revenue / node.visitors : 0;
            node.uepc = node.unique_clicks > 0 ? node.revenue / node.unique_clicks : 0;
            node.cpc = lpClickDenominator > 0 ? node.cost / lpClickDenominator : 0;
            node.ucpc = node.unique_clicks > 0 ? node.cost / node.unique_clicks : 0;
            node.cpv = node.visitors > 0 ? node.cost / node.visitors : 0;
            node.cpa = node.conversions > 0 ? node.cost / node.conversions : 0;
            node.cps = node.purchases > 0 ? node.cost / node.purchases : 0;
            node.cpl = node.holds > 0 ? node.cost / node.holds : 0;
            node.cpr = node.registrations > 0 ? node.cost / node.registrations : 0;
            node.cpd = node.deposits > 0 ? node.cost / node.deposits : 0;
            node.ecpm = node.clicks > 0 ? ((node.revenue_hold + node.revenue_registration + node.revenue_confirmed + node.revenue_deposit) / node.clicks) * 1000 : 0;
            node.earnings_per_conv = node.conversions > 0 ? node.revenue / node.conversions : 0;
        };

        const root = { ...createEmptyAgg(), children: new Map() };
        rows.forEach(row => {
            let node = root;
            addRow(root, row);
            const dims = row.dims || [];
            const dimIds = row.dim_ids || dims;
            dims.forEach((dimValue, i) => {
                // Group by the RAW id (dim_ids), not the display name — two
                // entities can share a name (bulk copies) and must not merge
                // into one node. `name` stays the display value.
                const rawId = String(dimIds[i] ?? dimValue ?? '');
                const key = rawId !== '' ? rawId : 'none';
                if (!node.children.has(key)) {
                    node.children.set(key, { ...createEmptyAgg(), children: new Map(), dimId: rawId === '' ? 'none' : rawId, dimName: String(dimValue ?? '') });
                }
                node = node.children.get(key);
                addRow(node, row);
            });
        });

        // Siblings are ordered inside their own level, so a sorted child never
        // leaves its parent. Ties fall back to the report's own order (clicks,
        // biggest first) and then to the server's, so equal rows never shuffle.
        const orderChildren = (node, depth) => {
            const entries = [...node.children.entries()];
            // The sort compares derived metrics (ROI, CR, ...): they have to exist first.
            entries.forEach(([, child]) => computeDerived(child));
            if (!activeSort.key) {
                return entries.sort((a, b) => b[1].clicks - a[1].clicks);
            }
            const position = new Map(entries.map(([key], i) => [key, i]));
            const mul = activeSort.dir === 'asc' ? 1 : -1;
            if (activeSort.key === 'name') {
                const toName = NAMED_CODE_DIMENSIONS[(layerKeys.length ? layerKeys : layers)[depth]];
                const nameOf = (child) => (toName && child.dimName ? toName(child.dimName, language) : String(child.dimName ?? ''));
                return entries.sort((a, b) => mul * nameOf(a[1]).localeCompare(nameOf(b[1]), language, { sensitivity: 'base', numeric: true })
                    || position.get(a[0]) - position.get(b[0]));
            }
            return entries.sort((a, b) => {
                const av = a[1][activeSort.key];
                const bv = b[1][activeSort.key];
                // "No LP CTR" is not the lowest LP CTR: empty values go last either way.
                const aEmpty = av === null || av === undefined;
                const bEmpty = bv === null || bv === undefined;
                if (aEmpty || bEmpty) {
                    return aEmpty === bEmpty ? 0 : (aEmpty ? 1 : -1);
                }
                return mul * ((Number(av) || 0) - (Number(bv) || 0))
                    || b[1].clicks - a[1].clicks
                    || position.get(a[0]) - position.get(b[0]);
            });
        };

        const out = [];
        // `path` is the row's place in the tree: its own id under its parents'.
        // It is the React key of the <tr>. With the list index in that role a
        // sort reused one row's DOM for another, and every cell that changed
        // level or subtotal style animated there (cells carry `transition: all`).
        const walk = (node, depth, path) => {
            const children = orderChildren(node, depth);
            const layerKey = (layerKeys.length ? layerKeys : layers)[depth];
            const toName = NAMED_CODE_DIMENSIONS[layerKey];
            out.push({
                keyPath: path,
                name: toName && node.dimName ? toName(node.dimName, language) : node.dimName,
                codeLayer: Boolean(toName),
                depth,
                dimId: node.dimId,
                subtotal: depth < layers.length - 1 || children.length > 0,
                ...node,
                childrenCount: children.length
            });
            children.forEach(([key, child]) => walk(child, depth + 1, `${path}/${key}`));
        };

        orderChildren(root, 0).forEach(([key, child]) => walk(child, 0, key));

        // Build lookup map for the comparison period using the exact same tree
        // aggregation + derived metric formulas so subtotals and totals match 1:1.
        let cmpIdx = null;
        if (compareOn && Array.isArray(compareRows)) {
            const cmpRoot = { ...createEmptyAgg(), children: new Map() };
            compareRows.forEach(row => {
                let node = cmpRoot;
                addRow(cmpRoot, row);
                const dims = row.dims || [];
                const dimIds = row.dim_ids || dims;
                dims.forEach((dimValue, i) => {
                    const rawId = String(dimIds[i] ?? dimValue ?? '');
                    const key = rawId !== '' ? rawId : 'none';
                    if (!node.children.has(key)) {
                        node.children.set(key, { ...createEmptyAgg(), children: new Map(), dimId: rawId === '' ? 'none' : rawId, dimName: String(dimValue ?? '') });
                    }
                    node = node.children.get(key);
                    addRow(node, row);
                });
            });
            computeDerived(cmpRoot);
            const byPath = new Map();
            const indexWalk = (node, path) => {
                computeDerived(node);
                byPath.set(path, node);
                node.children.forEach((child, key) => indexWalk(child, `${path}/${key}`));
            };
            cmpRoot.children.forEach((child, key) => indexWalk(child, key));
            cmpIdx = { total: cmpRoot, byPath };
        }

        return { displayRows: out, compareIndex: cmpIdx };
    }, [rows, compareOn, compareRows, layers, layerKeys, language, activeSort]);

    const visibleRows = useMemo(() => displayRows.slice(0, visibleCount), [displayRows, visibleCount]);

    // Server truth for the play-pause toggles: one read per report shape.
    // Server wins by default — only ids with a toggle in flight keep their
    // optimistic value, and the re-run when the flight ends reconciles the
    // mark against what the network actually reports. Spreading `prev` last
    // instead made the first fetched value permanent: a pause never survived
    // closing and reopening the report.
    useEffect(() => {
        const byType = new Map();
        visibleRows.forEach(r => {
            const entityType = ENTITY_TYPE_BY_DIMENSION[layers[r.depth]];
            if (!entityType || !r.dimId || r.dimId === 'Unknown' || r.dimId === 'none') return;
            const entityId = String(r.dimId).trim();
            if (!/^\d+$/.test(entityId)) return;
            if (!byType.has(entityType)) byType.set(entityType, new Set());
            byType.get(entityType).add(entityId);
        });
        if (byType.size === 0) return undefined;

        const items = [...byType.entries()].flatMap(([entity_type, ids]) =>
            [...ids].map(entity_id => ({ entity_type, entity_id })));
        let cancelled = false;
        axios.post(`${API_URL}?action=ad_entity_statuses`, { items })
            .then(res => {
                if (cancelled || res.data.status !== 'success' || !res.data.data) return;
                const fetched = res.data.data;
                setEntityStatus(prev => {
                    const next = { ...prev, ...fetched };
                    togglingIds.forEach(id => { if (id in prev) next[id] = prev[id]; });
                    return next;
                });
            })
            .catch(() => {});
        return () => { cancelled = true; };
        // togglingIds on purpose: the optimistic mark protects the id while
        // the command is in flight, and the post-flight change re-reads the
        // server so a failed command cannot leave a stale PAUSED behind.
    }, [visibleRows, layers, togglingIds]);

    const grandTotal = useMemo(() => {
        const t0 = {
            clicks: 0,
            unique_clicks: 0,
            unique_clicks_stream: 0,
            unique_clicks_global: 0,
            visitors: 0,
            bots: 0,
            possible_bots: 0,
            proxies: 0,
            empty_referrers: 0,
            prelander_clicks: 0,
            lp_views: 0,
            lp_measured: 0,
            lp_clicks: 0,
            offer_clicks: 0,
            real_lp_clicks: 0,
            real_offer_clicks: 0,
            pwa_intents: 0,
            pwa_installs: 0,
            real_pwa_installs: 0,
            pwa_opens: 0,
            push_subscribed: 0,
            pwa_screen_views: 0,
            popup_shown: 0,
            popup_clicked: 0,
            popup_closed: 0,
            popup_conversions: 0,
            conversions: 0,
            purchases: 0,
            holds: 0,
            registrations: 0,
            deposits: 0,
            rejected: 0,
            trash: 0,
            cost: 0,
            fee: 0,
            impressions: 0,
            platform_clicks: 0,
            revenue: 0,
            revenue_confirmed: 0,
            revenue_hold: 0,
            revenue_rejected: 0,
            revenue_trash: 0,
            revenue_registration: 0,
            revenue_deposit: 0,
            profit: 0,
            real_revenue: 0,
            real_profit: 0,
        };

        rows.forEach(r => {
            t0.clicks += Number(r.clicks) || 0;
            t0.unique_clicks += Number(r.unique_clicks) || 0;
            t0.unique_clicks_stream += Number(r.unique_clicks_stream ?? r.unique_clicks) || 0;
            t0.unique_clicks_global += Number(r.unique_clicks_global ?? r.unique_clicks) || 0;
            t0.visitors += Number(r.visitors) || 0;
            t0.bots += Number(r.bots) || 0;
            t0.possible_bots += Number(r.possible_bots) || 0;
            t0.proxies += Number(r.proxies) || 0;
            t0.empty_referrers += Number(r.empty_referrers) || 0;
            const lpViews = Number(r.lp_views ?? r.prelander_clicks ?? r.clicks) || 0;
            t0.prelander_clicks += lpViews;
            t0.lp_views += lpViews;
            t0.lp_measured += Number(r.lp_measured) || 0;
            t0.lp_clicks += Number(r.lp_clicks ?? r.offer_clicks) || 0;
            t0.offer_clicks += Number(r.offer_clicks) || 0;
            t0.real_lp_clicks += Number(r.real_lp_clicks) || 0;
            t0.real_offer_clicks += Number(r.real_offer_clicks) || 0;
            t0.pwa_intents += Number(r.pwa_intents) || 0;
            t0.pwa_installs += Number(r.pwa_installs) || 0;
            t0.real_pwa_installs += Number(r.real_pwa_installs) || 0;
            t0.pwa_opens += Number(r.pwa_opens) || 0;
            t0.push_subscribed += Number(r.push_subscribed) || 0;
            t0.pwa_screen_views += Number(r.pwa_screen_views) || 0;
            t0.popup_shown += Number(r.popup_shown) || 0;
            t0.popup_clicked += Number(r.popup_clicked) || 0;
            t0.popup_closed += Number(r.popup_closed) || 0;
            t0.popup_conversions += Number(r.popup_conversions) || 0;
            t0.conversions += Number(r.conversions) || 0;
            const purchases = Number(r.purchases ?? r.sales) || 0;
            t0.purchases += purchases;
            const holds = Number(r.holds ?? r.leads) || 0;
            t0.holds += holds;
            t0.registrations += Number(r.registrations) || 0;
            t0.deposits += Number(r.deposits) || 0;
            t0.rejected += Number(r.rejected) || 0;
            t0.trash += Number(r.trash) || 0;
            t0.cost += Number(r.cost) || 0;
            t0.fee += Number(r.fee) || 0;
            t0.impressions += Number(r.impressions) || 0;
            t0.platform_clicks += Number(r.platform_clicks) || 0;
            t0.revenue += Number(r.revenue) || 0;
            t0.revenue_confirmed += Number(r.revenue_confirmed) || 0;
            t0.revenue_hold += Number(r.revenue_hold) || 0;
            t0.revenue_rejected += Number(r.revenue_rejected) || 0;
            t0.revenue_trash += Number(r.revenue_trash) || 0;
            t0.revenue_registration += Number(r.revenue_registration) || 0;
            t0.revenue_deposit += Number(r.revenue_deposit) || 0;
            t0.profit += Number(r.profit) || (Number(r.revenue || 0) - Number(r.cost || 0));
            t0.real_revenue += Number(r.real_revenue) || 0;
            t0.real_profit += Number(r.real_profit) || 0;
        });

        const uc_rate = t0.clicks > 0 ? (t0.unique_clicks / t0.clicks) * 100 : 0;
        const uc_rate_stream = t0.clicks > 0 ? (t0.unique_clicks_stream / t0.clicks) * 100 : 0;
        const uc_rate_global = t0.clicks > 0 ? (t0.unique_clicks_global / t0.clicks) * 100 : 0;
        const bot_rate = t0.clicks > 0 ? (t0.bots / t0.clicks) * 100 : 0;
        // Keitaro: EPC/CPC divide by all clicks (mirrors orbitraComputeDerivedMetrics).
        const lpClickDenominator = t0.clicks;
        const lp_ctr = t0.lp_views > 0 ? (t0.lp_clicks / t0.lp_views) * 100 : 0;
        const real_lp_ctr = t0.lp_views > 0 ? (t0.real_lp_clicks / t0.lp_views) * 100 : 0;
        const pwa_install_rate = t0.clicks > 0 && t0.real_pwa_installs > 0
            ? (t0.real_pwa_installs / t0.clicks) * 100
            : null;
        const popup_ctr = t0.popup_shown > 0 ? (t0.popup_clicked / t0.popup_shown) * 100 : null;
        const cr = t0.clicks > 0 ? (t0.conversions / t0.clicks) * 100 : 0;
        const ucr = t0.unique_clicks > 0 ? (t0.conversions / t0.unique_clicks) * 100 : 0;
        const cr_sales = t0.clicks > 0 ? (t0.purchases / t0.clicks) * 100 : 0;
        const cr_holds = t0.clicks > 0 ? (t0.holds / t0.clicks) * 100 : 0;
        const cr_leads = cr_holds;
        const cr_registrations = t0.clicks > 0 ? (t0.registrations / t0.clicks) * 100 : 0;
        const cr_deposits = t0.clicks > 0 ? (t0.deposits / t0.clicks) * 100 : 0;
        const cr_regs_to_deps = t0.registrations > 0 ? (t0.deposits / t0.registrations) * 100 : 0;
        const sales = t0.purchases;
        const leads = t0.holds;
        const profit_confirmed = t0.revenue_confirmed - t0.cost;
        const roi_confirmed = t0.cost > 0 ? (profit_confirmed / t0.cost) * 100 : 0;
        const cpl = t0.holds > 0 ? t0.cost / t0.holds : 0;
        const cps = t0.purchases > 0 ? t0.cost / t0.purchases : 0;
        const cpr = t0.registrations > 0 ? t0.cost / t0.registrations : 0;
        const cpd = t0.deposits > 0 ? t0.cost / t0.deposits : 0;
        const approve_rate = t0.conversions > 0 ? (t0.purchases / t0.conversions) * 100 : 0;
        const nonTrash = t0.purchases + t0.holds + t0.rejected;
        const approve_rate_excl_trash = nonTrash > 0 ? (t0.purchases / nonTrash) * 100 : 0;
        const roi = t0.cost > 0 ? (t0.profit / t0.cost) * 100 : 0;
        const real_roi = t0.cost > 0 ? (t0.real_profit / t0.cost) * 100 : 0;
        const epc = lpClickDenominator > 0 ? t0.revenue / lpClickDenominator : 0;
        const epc_confirmed = lpClickDenominator > 0 ? t0.revenue_confirmed / lpClickDenominator : 0;
        const uepc_confirmed = t0.unique_clicks > 0 ? t0.revenue_confirmed / t0.unique_clicks : 0;
        const epc_hold = lpClickDenominator > 0 ? t0.revenue_hold / lpClickDenominator : 0;
        const uepc_hold = t0.unique_clicks > 0 ? t0.revenue_hold / t0.unique_clicks : 0;
        const epc_registration = lpClickDenominator > 0 ? t0.revenue_registration / lpClickDenominator : 0;
        const uepc_registration = t0.unique_clicks > 0 ? t0.revenue_registration / t0.unique_clicks : 0;
        // CPV/EPV divide by visitors (all hits), mirroring
        // orbitraComputeDerivedMetrics — clicks carries the offer funnel now.
        const epv = t0.visitors > 0 ? t0.revenue / t0.visitors : 0;
        const uepc = t0.unique_clicks > 0 ? t0.revenue / t0.unique_clicks : 0;
        const cpc = lpClickDenominator > 0 ? t0.cost / lpClickDenominator : 0;
        const ucpc = t0.unique_clicks > 0 ? t0.cost / t0.unique_clicks : 0;
        const cpv = t0.visitors > 0 ? t0.cost / t0.visitors : 0;
        const cpa = t0.conversions > 0 ? t0.cost / t0.conversions : 0;
        const ecpm = t0.clicks > 0 ? ((t0.revenue_hold + t0.revenue_registration + t0.revenue_confirmed + t0.revenue_deposit) / t0.clicks) * 1000 : 0;
        const earnings_per_conv = t0.conversions > 0 ? t0.revenue / t0.conversions : 0;

        return {
            ...t0,
            sales,
            leads,
            cabinet_cost: Math.max(0, t0.cost - t0.fee),
            cpm: t0.impressions > 0 ? (t0.cost * 1000) / t0.impressions : null,
            platform_ctr: t0.impressions > 0 ? (t0.platform_clicks / t0.impressions) * 100 : null,
            click_loss: t0.platform_clicks > 0 ? (1 - t0.visitors / t0.platform_clicks) * 100 : null,
            profitability: t0.revenue > 0 ? (t0.profit / t0.revenue) * 100 : 0,
            profit_confirmed,
            roi_confirmed,
            cpl,
            cps,
            cpr,
            cpd,
            uc_rate,
            uc_rate_stream,
            uc_rate_global,
            bot_rate,
            lp_ctr,
            real_lp_ctr,
            pwa_install_rate,
            popup_ctr,
            cr,
            cr_all: cr,
            ucr,
            cr_sales,
            cr_holds,
            cr_leads,
            cr_registrations,
            cr_deposits,
            cr_regs_to_deps,
            approve_rate,
            approve_rate_excl_trash,
            roi,
            real_roi,
            epc,
            epc_all: epc,
            epc_confirmed,
            uepc_confirmed,
            epc_hold,
            uepc_hold,
            epc_registration,
            uepc_registration,
            epv,
            uepc,
            cpc,
            ucpc,
            cpv,
            cpa,
            ecpm,
            earnings_per_conv
        };
    }, [rows]);

    const formatMetricCell = (metricId, row, strong = false) => {
        const val = row[metricId];
        const num = Number(val) || 0;

        // Status counts wear their status colour (Settings → Conversion Types).
        if (isStatusCountMetric(metricId)) return <StatusCount metricId={metricId} value={val} />;

        switch (metricId) {
            case 'clicks':
            case 'unique_clicks':
            case 'visitors':
            case 'unique_clicks_stream':
            case 'unique_clicks_global':
            case 'bots':
            case 'possible_bots':
            case 'proxies':
            case 'empty_referrers':
            case 'prelander_clicks':
            case 'offer_clicks':
            case 'lp_views':
            case 'lp_measured':
            case 'lp_clicks':
            case 'real_lp_clicks':
            case 'real_offer_clicks':
            case 'pwa_intents':
            case 'pwa_installs':
            case 'real_pwa_installs':
            case 'pwa_opens':
            case 'push_subscribed':
            case 'popup_shown':
            case 'popup_clicked':
            case 'popup_closed':
            case 'purchases':
            case 'sales':
            case 'holds':
            case 'leads':
            case 'registrations':
            case 'deposits':
            case 'rejected':
            case 'trash':
                return num.toLocaleString();

            case 'conversions':
                return num > 0 ? <span className="font-semibold" style={{ color: 'var(--color-success)' }}>{num.toLocaleString()}</span> : '0';

            // Conversions whose click came through the popup button — the
            // number that decides whether the plugin pays for itself.
            case 'popup_conversions':
                return num > 0 ? <span className="font-semibold" style={{ color: 'var(--color-success)' }}>{num.toLocaleString()}</span> : '0';

            case 'profitability':
            case 'uc_rate':
            case 'uc_rate_stream':
            case 'uc_rate_global':
            case 'bot_rate':
            case 'approve_rate':
            case 'approve_rate_excl_trash':
            case 'cr':
            case 'cr_all':
            case 'cr_sales':
            case 'cr_holds':
            case 'cr_leads':
            case 'cr_registrations':
            case 'cr_deposits':
            case 'cr_regs_to_deps':
            case 'ucr':
                return `${num.toFixed(2)}%`;

            // Direct-to-offer streams have no CTA to measure — the backend
            // sends null, never a made-up 0%/100%.
            case 'lp_ctr':
            case 'real_lp_ctr':
            case 'pwa_install_rate':
            case 'popup_ctr':
                return val === null || val === undefined ? '—' : `${num.toFixed(2)}%`;

            // The landing timer only reports for pages that ran it, so these
            // are null (dash) rather than a fabricated 0 when nothing measured.
            case 'lp_bounce_rate':
            case 'lp_scroll_depth':
                return val === null || val === undefined ? '—' : `${num.toFixed(1)}%`;

            // Platform-side metrics exist only when the grouping carries
            // ad/adset/campaign ids AND a cost connection reports them; every
            // other view gets null, which renders as a dash, never a fake 0.
            case 'platform_ctr':
            case 'click_loss':
                return val === null || val === undefined ? '—' : `${num.toFixed(1)}%`;

            case 'roi':
            case 'roi_all':
            case 'roi_confirmed':
            case 'real_roi': {
                if (val === null || val === undefined) return '—';
                // Zero ROI (no spend yet) is neutral, not "positive" — a green
                // +0.00% reads as profit on idle rows. Same rule for the Σ row.
                if (num === 0) {
                    return <span style={{ color: 'var(--color-text-muted)' }}>0.00%</span>;
                }
                const isPos = num > 0;
                return (
                    <span style={{ color: isPos ? 'var(--color-success)' : 'var(--color-danger)', fontWeight: strong ? 700 : 600 }}>
                        {isPos ? '+' : ''}{num.toFixed(2)}%
                    </span>
                );
            }

            case 'profit':
            case 'profit_all':
            case 'profit_confirmed':
            case 'real_profit': {
                // $0.00 is neutral gray — zero means "nothing happened yet",
                // not a profitable row. The minus goes before the currency
                // sign (-$5.20, not $-5.20).
                if (Math.abs(num) < 0.0001) {
                    return <span style={{ color: 'var(--color-text-secondary)' }}>{currencySymbol()}{moneyAmount(0)}</span>;
                }
                const isPos = num > 0;
                return (
                    <span style={{ color: isPos ? 'var(--color-success)' : 'var(--color-danger)', fontWeight: strong ? 700 : 600 }}>
                        {isPos ? '+' : '-'}{currencySymbol()}{moneyAmount(Math.abs(num))}
                    </span>
                );
            }

            case 'cost':
            case 'cabinet_cost':
            case 'fee':
            case 'cpm':
            case 'revenue':
            case 'revenue_all':
            case 'revenue_confirmed':
            case 'revenue_hold':
            case 'revenue_rejected':
            case 'revenue_trash':
            case 'revenue_registration':
            case 'revenue_deposit':
            case 'real_revenue':
            case 'cpa':
            case 'cps':
            case 'cpl':
            case 'cpr':
            case 'cpd':
            case 'ecpc':
            case 'ecpm':
            case 'ecpm_all':
            case 'ecpm_confirmed':
            case 'earnings_per_conv':
            case 'ec_all':
            case 'ec_confirmed':
            case 'epc':
            case 'epc_all':
            case 'uepc':
            case 'uepc_all':
            case 'epc_confirmed':
            case 'uepc_confirmed':
            case 'epc_hold':
            case 'uepc_hold':
            case 'epc_registration':
            case 'uepc_registration':
            case 'epv':
            case 'cpc':
            case 'ucpc':
            case 'cpv':
                return `${currencySymbol()}${moneyAmount(num)}`;

            default:
                return val !== undefined && val !== null ? String(val) : '-';
        }
    };

    const exportToCSV = () => {
        if (!displayRows.length) return;
        const headers = [
            layerKeys.map(formatDimensionLabel).join(' > '),
            ...chosenColumns.map(cId => {
                const def = ALL_REPORT_METRICS.find(m => m.id === cId);
                return def?.label || cId;
            })
        ];

        downloadCsv(
            `report_${campaignId || 'all'}_${layerKeys.join('_by_')}_${dateFrom}_to_${dateTo}.csv`,
            headers,
            displayRows.map((r) => [
                `${'  '.repeat(r.depth)}${r.name}`,
                ...chosenColumns.map((cId) => (typeof r[cId] === 'number' ? r[cId].toFixed(2) : String(r[cId] || ''))),
            ]),
        );
    };

    return (
        // Same card shape as the rest of the panel: inset from the screen edge
        // and rounded, instead of a square full-bleed sheet on a dark scrim.
        // On the Reports page the sheet's height comes from the viewport, so
        // the table keeps its own scroll area and its pinned "Totals" row.
        <div
            className={embedded ? 'flex flex-col' : 'fixed top-[88px] left-0 right-0 bottom-0 z-[2000] flex sm:px-6 sm:pb-6'}
            style={{ backgroundColor: 'var(--color-bg-main)', ...(embedded ? { height: 'calc(100vh - 280px)', minHeight: 480 } : {}) }}
        >
            <div className="flex flex-col w-full h-full min-w-0 sm:rounded-[24px] overflow-hidden shadow-lg" style={{ backgroundColor: 'var(--color-bg-main)', color: 'var(--color-text-primary)', border: '1px solid var(--color-border)' }}>
                {/* Header Toolbar */}
                <div
                    className="flex justify-between items-center flex-wrap gap-2 px-4 sm:px-6 py-3.5 border-b shadow-sm"
                    style={{
                        backgroundColor: 'var(--color-bg-header)',
                        color: 'var(--color-text-header)',
                        borderColor: 'var(--color-border)'
                    }}
                >
                    <div className="flex items-center gap-3 min-w-0">
                        {!embedded && onClose && (
                            <button
                                type="button"
                                onClick={onClose}
                                className="btn btn-secondary text-xs py-1.5 px-3 rounded-xl flex items-center gap-1 font-semibold flex-shrink-0"
                                title={t('campaignReports.close')}
                                data-report-back
                            >
                                <ChevronLeft className="w-4 h-4" />
                                {t('campaignReports.back')}
                            </button>
                        )}
                        <BarChart3 className="w-5 h-5 flex-shrink-0" style={{ color: 'var(--color-primary)' }} />
                        <h2 className="text-base font-bold truncate">
                            {t('campaignReports.report')} — {campaignName || t('campaignReports.allCampaigns', 'All Campaigns')}
                        </h2>
                    </div>

                    <div className="flex items-center gap-3">
                        {/* Change log impact (issue #27): this campaign's
                            changes, or — on the all-campaigns report — the
                            newest changes of every campaign, offer, landing
                            and source the user can see. */}
                        <button
                            type="button"
                            onClick={() => setImpactOpen(true)}
                            className="btn btn-secondary text-xs py-1.5 px-3 rounded-xl flex items-center gap-1.5 font-medium"
                            title={t('campaignChanges.impactTitle', 'Impact of changes')}
                        >
                            <NotebookPen className="w-3.5 h-3.5" />
                            {t('campaignChanges.impactShort', 'Impact')}
                        </button>
                        <button
                            type="button"
                            onClick={exportToCSV}
                            className="btn btn-success text-xs py-1.5 px-3 rounded-xl flex items-center gap-1.5 font-medium"
                        >
                            <Download className="w-3.5 h-3.5" />
                            {t('campaignReports.exportCsv')}
                        </button>
                        {!embedded && (
                            <button
                                type="button"
                                onClick={onClose}
                                className="btn-icon"
                                title={t('campaignReports.close')}
                            >
                                <X className="w-5 h-5" />
                            </button>
                        )}
                    </div>
                </div>

                {/* Attribution banner: how much of the period's revenue cannot be
                    tied to an ad. Names the worst traffic source and jumps into
                    its editor (the Fix button navigates to Sources and opens it). */}
                {(() => {
                    const h = attributionHealth;
                    if (!h || !h.totals) return null;
                    const linked = h.totals.linked_share;
                    if (linked === null || linked === undefined || linked >= 0.99 || (h.totals.revenue || 0) <= 0) return null;
                    const worst = (h.sources || []).find(s => s.issue && s.id);
                    const openFix = () => {
                        window.dispatchEvent(new CustomEvent('orbitra:navigate', { detail: { tab: 'sources' } }));
                        window.dispatchEvent(new CustomEvent('orbitra:edit-source', { detail: { id: worst.id, highlight: 'params' } }));
                        if (onClose) onClose();
                    };
                    return (
                        <div
                            className="mx-4 sm:mx-6 mt-3 rounded-xl border px-4 py-2.5 flex items-center gap-3 flex-wrap text-sm"
                            style={{
                                borderColor: 'color-mix(in srgb, var(--color-warning, #f59e0b) 40%, transparent)',
                                backgroundColor: 'color-mix(in srgb, var(--color-warning, #f59e0b) 8%, transparent)',
                                color: 'var(--color-text-primary)'
                            }}
                        >
                            <AlertTriangle className="w-4 h-4 flex-shrink-0" style={{ color: 'var(--color-warning, #f59e0b)' }} />
                            <span>
                                {t('campaignReports.attributionBanner', { linked: Math.round(linked * 100) })}
                                {worst && (
                                    <span style={{ color: 'var(--color-text-secondary)' }}>
                                        {' '}
                                        {worst.issue === 'macros'
                                            ? t('campaignReports.attributionSourceMacros', { name: worst.name || '#' + worst.id })
                                            : t('campaignReports.attributionSource', { name: worst.name || '#' + worst.id })}
                                    </span>
                                )}
                            </span>
                            {worst && (
                                <button type="button" onClick={openFix} className="btn btn-sm btn-primary text-xs py-1 px-3 rounded-lg font-semibold">
                                    {t('campaignReports.attributionFix')}
                                </button>
                            )}
                        </div>
                    );
                })()}

                {/* Sub-Header: Layers Pills, Columns Customizer Button [ ☵ ], DateRangePicker */}
                <div
                    className="py-3 px-4 sm:px-6 flex flex-wrap gap-4 items-center justify-between border-b shadow-sm"
                    style={{
                        backgroundColor: 'var(--color-bg-card)',
                        borderColor: 'var(--color-border)'
                    }}
                >
                    {/* Active Layers and Columns Customizer Button */}
                    <div className="flex items-center gap-2.5 flex-wrap">
                        {/* Columns [ ☵ ] Button */}
                        <button
                            type="button"
                            onClick={() => setCustomizerOpen(true)}
                            className="btn btn-secondary text-xs py-1.5 px-3 rounded-xl flex items-center gap-1.5 font-semibold"
                            style={{
                                backgroundColor: 'var(--color-bg-soft)',
                                border: '1px solid var(--color-border)',
                                color: 'var(--color-text-primary)'
                            }}
                        >
                            <SlidersHorizontal className="w-3.5 h-3.5" style={{ color: 'var(--color-primary)' }} />
                            <span>{t('reportCustomizer.columns')}</span>
                            <span className="text-[10px] px-1.5 py-0.2 rounded-full" style={{ backgroundColor: 'var(--color-primary-light)', color: 'var(--color-primary)' }}>
                                {chosenColumns.length}
                            </span>
                        </button>

                        <div className="h-4 w-[1px]" style={{ backgroundColor: 'var(--color-border)' }}></div>

                        <span className="text-xs font-semibold uppercase" style={{ color: 'var(--color-text-muted)' }}>
                            {t('reportCustomizer.groupBy')}:
                        </span>
                        {layers.map((lName, idx) => (
                            <button
                                type="button"
                                key={idx}
                                onClick={() => setCustomizerOpen(true)}
                                title={t('campaignReports.changeGrouping')}
                                className="text-xs px-2.5 py-1 rounded-lg border font-medium flex items-center gap-1 hover:opacity-80"
                                style={{
                                    backgroundColor: 'var(--color-bg-soft)',
                                    borderColor: 'var(--color-border)',
                                    color: 'var(--color-text-primary)'
                                }}
                            >
                                <span className="text-[10px] font-bold text-blue-500">{idx + 1}.</span>
                                <span>{formatDimensionLabel(lName)}</span>
                            </button>
                        ))}

                        <div className="basis-full flex items-center gap-1.5 flex-wrap" data-quick-group>
                            <span className="text-xs mr-1" style={{ color: 'var(--color-text-muted)' }}>{t('campaignReports.quickGroup')}</span>
                            {[...(campaignId ? [] : ['campaign_id']), ...QUICK_GROUP_DIMENSIONS, ...pins.filter(d => !QUICK_GROUP_DIMENSIONS.includes(d) && d !== 'campaign_id')].map(dim => {
                                const on = layers.length === 1 && layers[0] === dim;
                                return (
                                    <button
                                        type="button"
                                        key={dim}
                                        onClick={() => handleSaveLayers([dim])}
                                        aria-pressed={on}
                                        className="text-xs px-2.5 py-1 rounded-full border font-medium transition-colors"
                                        style={on
                                            ? { backgroundColor: 'var(--color-primary)', borderColor: 'var(--color-primary)', color: '#fff' }
                                            : { backgroundColor: 'transparent', borderColor: 'var(--color-border)', color: 'var(--color-text-primary)' }}
                                    >
                                        {formatDimensionLabel(dim)}
                                    </button>
                                );
                            })}
                            {pinning ? (
                                <span style={{ width: 220 }}>
                                    <FieldSelect
                                        defaultOpen
                                        value=""
                                        fields={REPORT_DIMENSIONS.map(({ id }) => ({ value: id, label: formatDimensionLabel(id) }))}
                                        params={urlParams}
                                        onChange={(dim) => {
                                            if (!pins.includes(dim)) savePins([...pins, dim]);
                                            setPinning(false);
                                            handleSaveLayers([dim]);
                                        }}
                                    />
                                </span>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setPinning(true)}
                                    className="text-xs px-2.5 py-1 rounded-full border border-dashed font-medium inline-flex items-center gap-1"
                                    style={{ borderColor: 'var(--color-primary)', color: 'var(--color-primary)' }}
                                >
                                    <Plus className="w-3 h-3" />{t('urlParams.pin')}
                                </button>
                            )}
                            {pins.length > 0 && !pinning && layers.length === 1 && pins.includes(layers[0]) && (
                                <button type="button" onClick={() => savePins(pins.filter(d => d !== layers[0]))} className="text-xs underline" style={{ color: 'var(--color-text-muted)' }}>
                                    {t('urlParams.unpin', { name: formatDimensionLabel(layers[0]) })}
                                </button>
                            )}
                        </div>

                        {filters.length > 0 && (
                            <>
                                <div className="h-4 w-[1px]" style={{ backgroundColor: 'var(--color-border)' }}></div>
                                <Filter className="w-3.5 h-3.5" style={{ color: 'var(--color-primary)' }} />
                                {filters.map((f, fIdx) => {
                                    const opSymbol = {
                                        eq: '=',
                                        neq: '!=',
                                        contains: '~',
                                        not_contains: '!~',
                                        in: 'IN',
                                        not_in: 'NOT IN'
                                    }[f.op] || f.op;
                                    return (
                                        <span
                                            key={fIdx}
                                            className="text-xs px-2 py-1 rounded-lg border font-medium inline-flex items-center gap-1.5"
                                            style={{
                                                backgroundColor: 'var(--color-primary-light)',
                                                borderColor: 'color-mix(in srgb, var(--color-primary) 35%, transparent)',
                                                color: 'var(--color-primary)'
                                            }}
                                        >
                                            <span>{formatDimensionLabel(f.field)} {opSymbol} {f.value}</span>
                                            <button
                                                type="button"
                                                onClick={() => setFilters(prev => prev.filter((_, idx) => idx !== fIdx))}
                                                className="hover:opacity-75"
                                                title={t('common.delete', 'Remove')}
                                            >
                                                <X className="w-3 h-3" />
                                            </button>
                                        </span>
                                    );
                                })}
                            </>
                        )}
                    </div>

                    {/* Right Side: Compare toggle + DateRangePicker */}
                    <div className="flex items-center gap-2 flex-wrap">
                        <button
                            type="button"
                            onClick={() => setCompareOn(v => !v)}
                            className={`btn btn-sm text-xs py-1.5 px-2.5 rounded-xl flex items-center gap-1.5 font-medium ${compareOn ? 'btn-primary' : 'btn-secondary'}`}
                            title={compareRange
                                ? t('periodCompare.hint', { from: compareRange.from, to: compareRange.to })
                                : t('trends.comparePeriodsHint', 'Compare with previous period')}
                        >
                            <GitCompareArrows className="w-3.5 h-3.5" />
                            <span>{t('periodCompare.label', 'Compare')}</span>
                        </button>
                        {compareOn && (
                            <select
                                value={comparePreset}
                                onChange={(e) => setComparePreset(e.target.value)}
                                className="form-select text-xs"
                                style={{ width: 'auto', padding: '5px 8px' }}
                                title={compareRange ? `${compareRange.from} — ${compareRange.to}` : undefined}
                            >
                                <option value="prev">{t('trends.presetPrev', 'Previous period')}</option>
                                <option value="wow">{t('trends.presetWow', 'Week ago (−7d)')}</option>
                                <option value="mom">{t('trends.presetMom', 'Month ago (−28d)')}</option>
                            </select>
                        )}
                        <DateRangePicker
                            dateFrom={dateFrom}
                            dateTo={dateTo}
                            onChange={(from, to, preset) => {
                                setDateFrom(from);
                                setDateTo(to);
                                const p = preset || 'custom';
                                try { sessionStorage.setItem('orbitra_reports_range', JSON.stringify({ preset: p, from, to })); } catch { /* storage unavailable */ }
                            }}
                            initialPreset={savedRange?.preset || 'today'}
                            selectedTimezone={timezone}
                            onTimezoneChange={setTimezone}
                        />
                    </div>
                </div>

                {/* Table Content */}
                <div className="flex-1 overflow-auto p-3 sm:p-6" style={{ color: 'var(--color-text-primary)' }}>
                    {seamNote && (
                <div className="mb-4 text-sm text-[var(--color-text-secondary)] bg-[var(--color-bg-secondary)] rounded-lg px-4 py-2">
                    {t('dashboard.seamAvailableFrom', { date: seamNote.split(' ')[0] })}
                </div>
            )}
            {loading ? (
                        <div className="flex justify-center items-center h-64">
                            <div className="animate-spin rounded-full h-10 w-10 border-b-2" style={{ borderColor: 'var(--color-primary)' }}></div>
                        </div>
                    ) : (
                        <div className="page-card" style={{ padding: 0 }}>
                            {/* Horizontal scroll for wide column sets (all 65 metrics
                                used to be clipped by overflow:hidden — looked like
                                "selecting columns does nothing"). The name column
                                stays pinned while scrolling. minWidth 0 lets the
                                wrapper actually shrink inside flex ancestors;
                                pan-x keeps iOS from locking the sheet to one scroll
                                axis — horizontal drags scroll the table, vertical
                                ones pass through to the page/sheet. */}
                            <div style={{ overflowX: 'auto', minWidth: 0, touchAction: 'pan-x' }}>
                    {toggleNotice && (
                        <div className={`alert ${toggleNotice.type === 'error' ? 'alert-danger' : 'alert-success'} mb-3 flex items-center gap-2`}>
                            {toggleNotice.type === 'error' ? <X size={14} /> : <BarChart3 size={14} />}
                            {toggleNotice.text}
                        </div>
                    )}

                            <table className="page-table tracker-table" style={{ fontVariantNumeric: 'tabular-nums', ...colResize.tableStyle }}>
                                {colResize.colgroup}
                                <thead>
                                    <tr>
                                        <th
                                            data-col="name"
                                            className="resizable-th report-pinned-name"
                                            aria-sort={activeSort.key === 'name' ? (activeSort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}
                                            style={{
                                                textAlign: 'left',
                                                position: 'sticky', left: 0,
                                                /* above .tracker-table th's z-index:10 — the pinned
                                                   header must not slide under scrolling metric th's */
                                                zIndex: 11,
                                                backgroundColor: 'var(--color-bg-soft)'
                                            }}
                                        >
                                            {/* data-col opts the header out of the panel-wide
                                                centred-header rule, so it lines up with its
                                                left-aligned rows like the Trends headers. */}
                                            <button
                                                type="button"
                                                className="page-sort-btn"
                                                data-active={activeSort.key === 'name' ? 'true' : 'false'}
                                                style={{ whiteSpace: 'normal', textAlign: 'left' }}
                                                onClick={() => requestSort('name')}
                                            >
                                                <span>{layerKeys.map(formatDimensionLabel).join(' → ')}</span>
                                                <SortIcon sortBy={activeSort} colKey="name" />
                                            </button>
                                            <ColumnResizeHandle rt={colResize} colId="name" />
                                        </th>
                                        {chosenColumns.map((colId, colIdx) => {
                                            const def = ALL_REPORT_METRICS.find(m => m.id === colId);
                                            const isDragOver = thDragOverIdx === colIdx && thDragIdx !== null && thDragIdx !== colIdx;
                                            const isSortedBy = activeSort.key === colId;
                                            return (
                                                <th
                                                    key={colId}
                                                    draggable={!colResize.resizingId}
                                                    onDragStart={(e) => handleThDragStart(e, colIdx)}
                                                    onDragOver={(e) => handleThDragOver(e, colIdx)}
                                                    onDrop={(e) => handleThDrop(e, colIdx)}
                                                    onDragEnd={handleThDragEnd}
                                                    aria-sort={isSortedBy ? (activeSort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}
                                                    title={getReportMetricTooltip(def, t)}
                                                    className="resizable-th"
                                                    style={{
                                                        textAlign: 'center',
                                                        cursor: 'grab',
                                                        userSelect: 'none',
                                                        whiteSpace: 'nowrap',
                                                        boxShadow: isDragOver ? 'inset 2px 0 0 var(--color-primary)' : 'none',
                                                        backgroundColor: isDragOver ? 'var(--color-bg-soft)' : undefined
                                                    }}
                                                >
                                                    <div className="inline-flex items-center justify-center gap-1 w-full">
                                                        <GripVertical className="w-3 h-3 opacity-30 -ml-1" />
                                                        {/* The label is the sort button; the grip and the header's
                                                            own padding stay drag sources for the column reorder. */}
                                                        {/* The status dot is its own button (colour palette),
                                                            beside the sort button. */}
                                                        {COLOR_COLUMN_KEYS[colId] && (
                                                            <StatusColorDot status={COLOR_COLUMN_KEYS[colId]} label={def?.shortLabel || def?.label || colId} />
                                                        )}
                                                        <button
                                                            type="button"
                                                            className="page-sort-btn"
                                                            data-active={isSortedBy ? 'true' : 'false'}
                                                            onClick={() => requestSort(colId)}
                                                        >
                                                            {/* English label: lang keeps Turkish uppercasing (i → İ) off it */}
                                                            <span lang="en">{def?.shortLabel || def?.label || colId}</span>
                                                            <SortIcon sortBy={activeSort} colId={colId} />
                                                        </button>
                                                    </div>
                                                    <ColumnResizeHandle rt={colResize} colId={colId} />
                                                </th>
                                            );
                                        })}
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.length === 0 ? (
                                        <tr>
                                            <td colSpan={1 + chosenColumns.length} className="text-center p-8" style={{ color: 'var(--color-text-muted)' }}>
                                                {t('campaignReports.noDataFilters', 'No report data found for this period and grouping.')}
                                            </td>
                                        </tr>
                                    ) : (
                                        <>
                                            {/* Sticky Summary Header Row */}
                                            <tr className="text-xs" style={{ backgroundColor: 'var(--color-bg-soft)', position: 'sticky', top: 0, fontWeight: 700, borderBottom: '2px solid var(--color-border)' }}>
                                                <td className="font-bold report-pinned-name" style={{ position: 'sticky', left: 0, zIndex: 2, backgroundColor: 'var(--color-bg-soft)' }}>
                                                    <div>{t('campaignReports.total', 'Totals')}</div>
                                                    {compareOn && compareRange && (
                                                        <div className="text-[10px] font-normal" style={{ color: 'var(--color-text-muted)' }}>
                                                            vs {compareRange.from} — {compareRange.to}
                                                        </div>
                                                    )}
                                                </td>
                                                {chosenColumns.map(cId => {
                                                    const d = compareIndex ? metricDelta(cId, grandTotal[cId], compareIndex.total[cId]) : null;
                                                    return (
                                                        <td key={cId} className="cell-text" style={{ fontVariantNumeric: 'tabular-nums', whiteSpace: 'nowrap' }}>
                                                            <div>{formatMetricCell(cId, grandTotal, true)}</div>
                                                            {d && <div><DeltaBadge delta={d} t={t} /></div>}
                                                        </td>
                                                    );
                                                })}
                                            </tr>

                                            {/* Hierarchical Breakdown Rows */}
                                            {visibleRows.map((r) => {
                                                const isSubtotal = r.depth < layers.length - 1;
                                                return (
                                                    <tr
                                                        key={r.keyPath}
                                                        className="text-xs transition-colors"
                                                        style={{
                                                            backgroundColor: isSubtotal ? 'color-mix(in srgb, var(--color-bg-soft) 40%, transparent)' : undefined
                                                        }}
                                                    >
                                                        <td className="report-pinned-name" style={{
                                                            paddingLeft: `${12 + r.depth * 20}px`,
                                                            fontWeight: isSubtotal ? 600 : 400,
                                                            color: isSubtotal ? 'var(--color-text-primary)' : 'var(--color-text-secondary)',
                                                            whiteSpace: 'nowrap',
                                                            position: 'sticky', left: 0, zIndex: 2,
                                                            backgroundColor: isSubtotal
                                                                ? 'color-mix(in srgb, var(--color-bg-soft) 55%, transparent)'
                                                                : 'var(--color-bg-card)'
                                                        }}>
                                                            <div className="inline-flex items-center gap-1.5">
                                                                {isSubtotal && <ChevronRight className="w-3 h-3 inline" style={{ color: 'var(--color-primary)' }} />}
                                                                {(() => {
                                                                    const dimKey = layers[r.depth];
                                                                    if (!ENTITY_TYPE_BY_DIMENSION[dimKey] || !r.dimId || r.dimId === 'Unknown' || r.dimId === 'none') return null;
                                                                    const entityId = String(r.dimId).trim();
                                                                    const validEntityId = /^\d+$/.test(entityId);
                                                                    const paused = entityToggleStatus(entityStatus[entityId]) === 'PAUSED';
                                                                    const busy = togglingIds.has(entityId);
                                                                    return (
                                                                        <button
                                                                            type="button"
                                                                            disabled={busy || !validEntityId}
                                                                            onClick={(e) => { e.stopPropagation(); handleToggleEntityStatus(dimKey, r); }}
                                                                            className="relative inline-flex h-4 w-7 flex-shrink-0 items-center rounded-full transition-colors"
                                                                            style={{
                                                                                background: paused || busy || !validEntityId ? 'var(--color-border)' : 'var(--color-success, #10b981)',
                                                                                opacity: busy || !validEntityId ? 0.5 : 1,
                                                                                cursor: validEntityId && !busy ? 'pointer' : 'not-allowed'
                                                                            }}
                                                                            title={validEntityId
                                                                                ? `${dimKey === 'campaign_id' ? 'Orbitra' : 'Facebook'} · ${paused ? t('automation.clickToResume') : t('automation.clickToPause')}`
                                                                                : t('automation.invalidId')}
                                                                        >
                                                                            <span className="inline-block h-3 w-3 transform rounded-full bg-white shadow transition-transform" style={{ transform: paused ? 'translateX(2px)' : 'translateX(12px)' }} />
                                                                        </button>
                                                                    );
                                                                })()}
                                                                {['creative', 'ad_id'].includes((layerKeys.length ? layerKeys : layers)[r.depth]) && thumbByAd[r.dimId] && (
                                                                    <img src={thumbByAd[r.dimId]} alt="" loading="lazy" className="w-7 h-7 rounded object-cover flex-shrink-0" />
                                                                )}
                                                                <span className="font-semibold text-xs text-[var(--color-text-primary)]">
                                                                    {r.name === 'Direct (No Lander)'
                                                                        ? t('dimensions.directNoLander', r.name)
                                                                        : r.name === 'Default / Direct Stream'
                                                                            ? t('dimensions.defaultStream', r.name)
                                                                            : r.name === 'Deleted Stream'
                                                                                ? t('dimensions.deletedStream', r.name)
                                                                                : r.name === 'Unnamed Stream'
                                                                                    ? t('dimensions.unnamedStream', r.name)
                                                                                    : (layerKeys.length ? layerKeys : layers)[r.depth] === 'hour' ? formatDateTime(r.name) : r.name}
                                                                </span>
                                                                {!r.codeLayer && r.dimId && r.dimId !== '0' && r.dimId !== 'Unknown' && r.dimId !== 'none' && r.dimId !== r.name && (
                                                                    <span className="text-[10px] font-mono px-1.5 py-0.5 rounded bg-[var(--color-bg-soft)] text-[var(--color-text-muted)] border border-[var(--color-border)]">
                                                                        #{r.dimId}
                                                                    </span>
                                                                )}
                                                                {(() => {
                                                                    // Effective-status badge: the two states the
                                                                    // toggle itself cannot show — an ad rejected by
                                                                    // moderation or still waiting for it.
                                                                    const eff = entityEffectiveStatus(entityStatus[String(r.dimId ?? '').trim()]);
                                                                    if (eff !== 'DISAPPROVED' && eff !== 'PENDING_REVIEW') return null;
                                                                    const disapproved = eff === 'DISAPPROVED';
                                                                    const color = disapproved ? 'var(--color-danger)' : 'var(--color-warning, #f59e0b)';
                                                                    return (
                                                                        <span
                                                                            className="text-[10px] px-1.5 py-0.5 rounded font-semibold border whitespace-nowrap"
                                                                            style={{
                                                                                color: color,
                                                                                borderColor: `color-mix(in srgb, ${color} 35%, transparent)`,
                                                                                backgroundColor: `color-mix(in srgb, ${color} 10%, transparent)`
                                                                            }}
                                                                            title={eff}
                                                                        >
                                                                            {disapproved
                                                                                ? t('automation.statusDisapproved')
                                                                                : t('automation.statusInReview')}
                                                                        </span>
                                                                    );
                                                                })()}
                                                                {(() => {
                                                                    // Platform status from the hourly ad_entities
                                                                    // refresh: covers TikTok and the states the
                                                                    // toggle's live read doesn't show (deleted,
                                                                    // archived, platform-stopped). ACTIVE hides.
                                                                    const st = r.ad_status;
                                                                    if (!st || st === 'ACTIVE') return null;
                                                                    const eff = entityEffectiveStatus(entityStatus[String(r.dimId ?? '').trim()]);
                                                                    if (eff === 'DISAPPROVED' || eff === 'PENDING_REVIEW') return null;
                                                                    const danger = ['DELETED', 'ARCHIVED', 'WITH_ISSUES', 'SYSTEM_STOP', 'CAMPAIGN_STATUS_DISABLED', 'AD_SET_STATUS_DISABLED'].includes(st);
                                                                    const color = danger ? 'var(--color-danger)' : 'var(--color-warning, #f59e0b)';
                                                                    return (
                                                                        <span
                                                                            className="text-[10px] px-1.5 py-0.5 rounded font-semibold border whitespace-nowrap"
                                                                            style={{
                                                                                color: color,
                                                                                borderColor: `color-mix(in srgb, ${color} 35%, transparent)`,
                                                                                backgroundColor: `color-mix(in srgb, ${color} 10%, transparent)`
                                                                            }}
                                                                            title={st}
                                                                        >
                                                                            {st}
                                                                        </span>
                                                                    );
                                                                })()}
                                                                {isSubtotal && r.childrenCount > 0 && (
                                                                    <span style={{ color: 'var(--color-text-muted)', fontSize: '11px' }}>({r.childrenCount})</span>
                                                                )}
                                                            </div>
                                                        </td>
                                                        {chosenColumns.map(cId => {
                                                            const dimKey = (layerKeys.length ? layerKeys : layers)[r.depth];
                                                            const isTimeDim = dimKey === 'day' || dimKey === 'hour' || dimKey === 'month';
                                                            const prevNode = compareIndex?.byPath?.get(r.keyPath);
                                                            const d = (compareIndex && !isTimeDim) ? metricDelta(cId, r[cId], prevNode ? prevNode[cId] : 0) : null;
                                                            return (
                                                                <td key={cId} className="cell-text" style={{ fontVariantNumeric: 'tabular-nums', whiteSpace: 'nowrap' }}>
                                                                    <div>{formatMetricCell(cId, r, isSubtotal)}</div>
                                                                    {d && <div><DeltaBadge delta={d} t={t} /></div>}
                                                                </td>
                                                            );
                                                        })}
                                                    </tr>
                                                );
                                            })}
                                        </>
                                    )}
                                </tbody>
                            </table>
                            </div>
                            {(displayRows.length > visibleRows.length || truncated) && (
                                <div className="flex flex-wrap items-center gap-3 px-4 py-3 text-xs" style={{ color: 'var(--color-text-secondary)', borderTop: '1px solid var(--color-border)' }}>
                                    {displayRows.length > visibleRows.length && (
                                        <>
                                            <span>{t('campaignReports.rowsShown').replace('{shown}', visibleRows.length).replace('{total}', displayRows.length)}</span>
                                            <button type="button" className="btn btn-secondary btn-sm" onClick={() => setVisibleCount((n) => n + REPORT_RENDER_STEP)}>
                                                {t('campaignReports.showMoreRows')}
                                            </button>
                                        </>
                                    )}
                                    {truncated && <span>{t('campaignReports.rowsTruncated').replace('{count}', rows.length)}</span>}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* Columns, GroupBy & Filter Customizer Modal */}
            <ReportCustomizerModal
                campaignId={campaignId || 0}
                isOpen={customizerOpen}
                onClose={() => setCustomizerOpen(false)}
                selectedColumns={chosenColumns}
                onSaveColumns={handleSaveColumns}
                mode="report"
                currentLayers={layers}
                onSaveLayers={handleSaveLayers}
                layerPresets={REPORT_LAYER_PRESETS}
                currentFilters={filters}
                onSaveFilters={handleSaveFilters}
                onResetColumnWidths={colResize.api.resetAll}
            />
            {impactOpen && (
                <ImpactTableModal
                    entityType={campaignId ? 'campaign' : 'all'}
                    entityId={campaignId || 0}
                    title={campaignName || t('campaignReports.allCampaigns', 'All Campaigns')}
                    windowHours={impactWindow}
                    setWindowHours={setImpactWindow}
                    onClose={() => setImpactOpen(false)}
                />
            )}
        </div>
    );
};

export default CampaignReports;
