import React, { useState, useEffect, useMemo, useRef } from 'react';
import GeoSelector from './GeoSelector';
import FilterValueSelector from './FilterValueSelector';
import HelpTooltip from './HelpTooltip';
import InfoBanner from './InfoBanner';
import { ArrowLeft, Plus, Check, Link, Copy, Settings, Trash2, ChevronDown, ChevronUp, ChevronsDownUp, ChevronsUpDown, AlertCircle, AlertTriangle, X, Shield, Globe, MousePointerClick, TrendingUp, Activity, BarChart2, BarChart3, DollarSign, RefreshCw, FileText, MoreVertical, Play, Code, Edit3, Eye, Info, Search, SlidersHorizontal } from 'lucide-react';
import CampaignReports from './CampaignReports';
import ConversionsLogModal from './ConversionsLogModal';
import ClickLogModal from './ClickLogModal';
import LandingEditor from './LandingEditor';
import OfferEditor from './OfferEditor';
import EntitySelectorModal from './EntitySelectorModal';
import GroupsModal from './GroupsModal';
import { canManageGroups } from '../utils/permissions';
import TrafficSourceEditor from './TrafficSourceEditor';
import CampaignReplayCard from './replay/CampaignReplayCard';
import StreamFlowDiagram from './StreamFlowDiagram';
import axios from 'axios';
import { useLanguage } from '../contexts/LanguageContext';
import { currencySymbol, moneyAmount } from '../utils/currency';
import { cachedGet, cachedPost, invalidateCache } from '../utils/apiCache';
import { buildSnippet, COUNTDOWN_THEMES, EXIT_BUTTON_COLORS, METHOD_INSTALL_HINTS,
         KCLIENT_PHP_DOCS_URL, kclientPhpSecondary, kclientPhpOfferLink, kclientPhpGetOffer } from '../utils/integrationSnippets';
import { campaignFullUrl, campaignLinkUrl, sourceToParameters } from '../utils/campaignUrl';
import DateRangePicker from './DateRangePicker';
import { getPresetDates, daysAgoDate, todayDate, usePresetRollover } from '../utils/dateRange';
import { useTimezone } from '../utils/useTimezone';
import { ignoredBotIspEntries } from '../utils/botIspList';
import ProxyInput from './common/ProxyInput';
import PixelPicker from './common/PixelPicker';
import Dialog from './common/Dialog';
import CampaignPopupTab from './CampaignPopupTab';
import CampaignRulesCard from './CampaignRulesCard';
import CampaignChangeLog from './CampaignChangeLog';
import { diffCampaignForm, saveChange } from '../utils/campaignChanges';
import { PUSH_COST_ENGINES } from '../utils/pushCostEngines';
import { copyToClipboard } from '../utils/clipboard';
import { hourCycleOptions } from '../utils/timeFormat';

// S2S postback card: URL with macro insertion at the caret, segmented GET/POST
// and statuses as toggle chips (known statuses plus any custom token already
// in the value). The stored value stays the plain comma string the API has
// always used — this is presentation, not a data migration.
const PB_KNOWN_STATUSES = ['sale', 'lead', 'rejected', 'registration', 'deposit', 'trash'];
const PB_MACROS = [
    '{subid}', '{clickid}', '{click_id}', '{status}', '{payout}', '{conversion_revenue}',
    '{currency}', '{external_id}', '{tid}', '{campaign_id}', '{offer_id}', '{cost}',
    '{revenue}', '{profit}', '{sub_id_1}', '{sub_id_2}', '{sub_id_3}', '{sub_id_4}', '{sub_id_5}',
];

function pbStatusTokens(value) {
    return String(value || '').split(',').map(s => s.trim()).filter(Boolean);
}

function PostbackCard({ pb, t, onChange, onRemove }) {
    const urlRef = useRef(null);
    const [customStatus, setCustomStatus] = useState('');
    const tokens = pbStatusTokens(pb.statuses);
    const hasToken = (token) => tokens.some(x => x.toLowerCase() === token.toLowerCase());
    const knownPlusCustom = [...PB_KNOWN_STATUSES, ...tokens.filter(x => !PB_KNOWN_STATUSES.some(k => k.toLowerCase() === x.toLowerCase()))];

    const toggleStatus = (token) => {
        const next = hasToken(token)
            ? tokens.filter(x => x.toLowerCase() !== token.toLowerCase())
            : [...tokens, token];
        onChange('statuses', next.join(','));
    };

    const addCustomStatus = () => {
        const v = customStatus.trim().replace(/,+$/, '');
        if (v && !hasToken(v)) {
            onChange('statuses', [...tokens, v].join(','));
        }
        setCustomStatus('');
    };

    const insertMacro = (macro) => {
        const el = urlRef.current;
        const url = pb.url || '';
        const pos = el && el.selectionStart !== null ? el.selectionStart : url.length;
        onChange('url', url.slice(0, pos) + macro + url.slice(pos));
        requestAnimationFrame(() => {
            if (el) {
                el.focus();
                const p = pos + macro.length;
                el.setSelectionRange(p, p);
            }
        });
    };

    return (
        <div className="rounded-2xl p-3 space-y-2" style={{ border: '1px solid var(--color-border)' }}>
            <div className="flex items-center gap-2 flex-wrap">
                <div className="flex rounded-xl overflow-hidden shrink-0" style={{ border: '1px solid var(--color-border)' }}>
                    {['GET', 'POST'].map(m => (
                        <button
                            key={m}
                            type="button"
                            onClick={() => onChange('method', m)}
                            className="px-3 py-1.5 text-xs font-semibold"
                            style={{
                                backgroundColor: (pb.method || 'GET').toUpperCase() === m ? 'var(--color-primary)' : 'transparent',
                                color: (pb.method || 'GET').toUpperCase() === m ? 'var(--color-text-inverse)' : 'var(--color-text-muted)',
                            }}
                        >
                            {m}
                        </button>
                    ))}
                </div>
                <select
                    value=""
                    onChange={e => { if (e.target.value) insertMacro(e.target.value); }}
                    className="form-select text-xs"
                    style={{ width: 'auto' }}
                    title={t('editor.pb.insertMacro')}
                >
                    <option value="">{t('editor.pb.insertMacro')}</option>
                    {PB_MACROS.map(m => <option key={m} value={m}>{m}</option>)}
                </select>
                <div className="flex-1" />
                <button onClick={onRemove} className="action-btn text-red" title={t('common.delete')}>
                    <Trash2 className="w-4 h-4" />
                </button>
            </div>
            <input
                ref={urlRef}
                type="text"
                value={pb.url}
                onChange={e => onChange('url', e.target.value)}
                placeholder="https://network.com/postback?subid={subid}&status={status}&payout={payout}"
                className="form-input text-xs"
                spellCheck="false"
            />
            <div className="flex items-center gap-1.5 flex-wrap">
                <span className="text-xs shrink-0" style={{ color: 'var(--color-text-muted)' }}>{t('editor.statuses')}:</span>
                {knownPlusCustom.map(s => {
                    const active = hasToken(s);
                    return (
                        <button
                            key={s}
                            type="button"
                            onClick={() => toggleStatus(s)}
                            className="px-2.5 py-1 rounded-full text-xs border transition-colors"
                            style={active
                                ? {
                                    backgroundColor: 'color-mix(in srgb, var(--color-primary) 18%, transparent)',
                                    borderColor: 'color-mix(in srgb, var(--color-primary) 45%, transparent)',
                                    color: 'var(--color-text-primary)',
                                }
                                : {
                                    backgroundColor: 'transparent',
                                    borderColor: 'var(--color-border)',
                                    color: 'var(--color-text-muted)',
                                }}
                        >
                            {s}
                        </button>
                    );
                })}
                <input
                    type="text"
                    value={customStatus}
                    onChange={e => setCustomStatus(e.target.value)}
                    onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); addCustomStatus(); } }}
                    onBlur={addCustomStatus}
                    placeholder={t('editor.pb.customStatus')}
                    className="form-input text-xs rounded-full"
                    style={{ width: 130, padding: '0.25rem 0.75rem' }}
                />
            </div>
        </div>
    );
}

const CAMPAIGN_SUB_ID_KEYS = Array.from({ length: 30 }, (_, index) => `sub_id_${index + 1}`);

// Zone Killer card (Settings tab of a campaign): the push/pop zone rule, the
// computed candidates (dry-run list by default — blocking is a button), and
// the block/unblock journal. Self-contained: only needs the campaign id.
function ZoneKillerCard({ campaignId, t }) {
    const [rule, setRule] = useState(null);
    const [connections, setConnections] = useState([]);
    const [form, setForm] = useState(null);
    const [table, setTable] = useState(null);
    const [journal, setJournal] = useState(null);
    const [selected, setSelected] = useState({});
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState(null);

    const loadRule = async () => {
        try {
            const res = await cachedGet('zone_rule', { campaign_id: campaignId });
            if (res.data.status === 'success') {
                const r = res.data.data.rule;
                setConnections(res.data.data.connections || []);
                setRule(r);
                setForm({
                    connection_id: r ? String(r.connection_id) : (res.data.data.connections?.[0]?.id ? String(res.data.data.connections[0].id) : ''),
                    is_active: r ? !!Number(r.is_active) : true,
                    mode: r?.mode || 'dry_run',
                    window_days: Number(r?.window_days || 7),
                    min_spend: r ? Number(r.min_spend) : 3,
                    require_zero_conversions: r ? Number(r.require_zero_conversions) === 1 : true,
                    max_roi: (r?.max_roi ?? '') === '' || r?.max_roi === null ? '' : Number(r.max_roi),
                    max_blocks_per_run: Number(r?.max_blocks_per_run || 20)
                });
            }
        } catch { /* card simply stays empty */ }
    };

    const loadCandidates = async () => {
        setBusy(true);
        setMessage(null);
        try {
            const [cand, blocks] = await Promise.all([
                cachedGet('zone_candidates', { campaign_id: campaignId }),
                cachedGet('zone_blocks', { campaign_id: campaignId })
            ]);
            if (cand.data.status === 'success') setTable(cand.data.data);
            if (blocks.data.status === 'success') setJournal(blocks.data.data);
            setSelected({});
        } catch {
            setMessage({ ok: false, text: t('common.networkError') });
        } finally {
            setBusy(false);
        }
    };

    useEffect(() => { loadRule(); /* eslint-disable-next-line */ }, [campaignId]);

    const saveRule = async () => {
        setBusy(true);
        try {
            const res = await cachedPost('zone_rule', { campaign_id: campaignId, ...form });
            setBusy(false);
            if (res.data.status === 'success') {
                setRule(res.data.data);
                setMessage({ ok: true, text: t('common.done') });
                loadCandidates();
            } else {
                setMessage({ ok: false, text: res.data.message });
            }
        } catch {
            setBusy(false);
            setMessage({ ok: false, text: t('common.networkError') });
        }
    };

    const act = async (action, zones) => {
        if (!zones.length) return;
        if (action === 'zone_block' && !window.confirm(t('zoneKiller.confirmBlock', { n: zones.length }))) return;
        setBusy(true);
        try {
            const res = await cachedPost(action, { campaign_id: campaignId, zones });
            setBusy(false);
            const d = res.data.data || {};
            setMessage({
                ok: res.data.status === 'success',
                text: res.data.status === 'success'
                    ? t('zoneKiller.done', { n: d.ok || 0 })
                    : (d.error || res.data.message || 'error')
            });
            await loadCandidates();
        } catch {
            setBusy(false);
            setMessage({ ok: false, text: t('common.networkError') });
        }
    };

    // Adsterra / Clickadu: no zone write API — the card stays dry-run and
    // copies the selected zones for the network's blacklist instead.
    const selectedConn = connections.find(c => String(c.id) === String(form?.connection_id));
    const canBlock = !selectedConn || selectedConn.can_block !== false;

    const copySelected = async (list) => {
        if (!list.length) return;
        const ok = await copyToClipboard(list.join('\n'));
        setMessage(ok
            ? { ok: true, text: t('zoneKiller.copied', { n: list.length }) }
            : { ok: false, text: list.join(', ') });
    };

    if (!form) return null;
    const zones = table?.zones || [];
    const candidateSet = new Set(table?.candidates || []);
    const hasCandidates = zones.some(z => z.candidate);

    const field = (label, control, hint) => (
        <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: '0.8rem', color: 'var(--color-text-muted)' }}>
            {label}
            {control}
            {hint && <span style={{ fontSize: '0.72rem' }}>{hint}</span>}
        </label>
    );
    const numInput = (val, onVal, step = '1') => (
        <input type="number" className="input" style={{ padding: '0.3rem 0.6rem' }} step={step}
            value={val} onChange={e => onVal(e.target.value === '' ? '' : Number(e.target.value))} />
    );

    return (
        <div>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginBottom: 10 }}>
                <Activity size={16} style={{ color: 'var(--color-primary)' }} />
                <span style={{ fontWeight: 600, fontSize: '0.85rem' }}>{t('zoneKiller.title')}</span>
                {rule && (
                    <span className="badge" style={{
                        fontSize: '0.7rem', padding: '2px 8px', borderRadius: 8,
                        background: Number(rule.is_active) === 1
                            ? (rule.mode === 'auto' ? 'rgba(239,68,68,0.15)' : 'rgba(245,158,11,0.15)')
                            : 'rgba(107,114,128,0.15)'
                    }}>
                        {Number(rule.is_active) !== 1 ? t('zoneKiller.off')
                            : rule.mode === 'auto' ? t('zoneKiller.modeAuto') : t('zoneKiller.modeDry')}
                    </span>
                )}
            </div>
            <p style={{ fontSize: '0.78rem', color: 'var(--color-text-muted)', margin: '0 0 10px' }}>{t('zoneKiller.hint')}</p>

            {connections.length === 0 ? (
                <p style={{ fontSize: '0.8rem', color: 'var(--color-text-muted)' }}>{t('zoneKiller.noConnection')}</p>
            ) : (
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(150px, 1fr))', gap: 10, marginBottom: 10 }}>
                    {field(t('zoneKiller.connection'),
                        <select className="input" style={{ padding: '0.3rem 0.6rem' }} value={form.connection_id}
                            onChange={e => {
                                const next = connections.find(c => String(c.id) === e.target.value);
                                setForm({ ...form, connection_id: e.target.value, mode: next && next.can_block === false ? 'dry_run' : form.mode });
                            }}>
                            <option value="">{t('zoneKiller.selectConnection')}</option>
                            {connections.map(c => <option key={c.id} value={c.id}>{c.name} ({c.engine})</option>)}
                        </select>)}
                    {field(t('zoneKiller.window'),
                        <select className="input" style={{ padding: '0.3rem 0.6rem' }} value={form.window_days}
                            onChange={e => setForm({ ...form, window_days: Number(e.target.value) })}>
                            {[1, 3, 7, 14, 30].map(d => <option key={d} value={d}>{d}d</option>)}
                        </select>)}
                    {field(t('zoneKiller.minSpend'), numInput(form.min_spend, v => setForm({ ...form, min_spend: v }), '0.5'))}
                    {field(t('zoneKiller.maxRoi'),
                        numInput(form.max_roi, v => setForm({ ...form, max_roi: v }), 'any'),
                        t('zoneKiller.maxRoiHint'))}
                    {field(t('zoneKiller.maxBlocks'), numInput(form.max_blocks_per_run, v => setForm({ ...form, max_blocks_per_run: v })))}
                    {field(t('zoneKiller.mode'),
                        <select className="input" style={{ padding: '0.3rem 0.6rem' }} value={canBlock ? form.mode : 'dry_run'}
                            disabled={!canBlock}
                            onChange={e => setForm({ ...form, mode: e.target.value })}>
                            <option value="dry_run">{t('zoneKiller.modeDry')}</option>
                            {canBlock && <option value="auto">{t('zoneKiller.modeAuto')}</option>}
                        </select>)}
                    <label style={{ display: 'flex', alignItems: 'center', gap: 6, fontSize: '0.8rem', alignSelf: 'end', paddingBottom: 6 }}>
                        <input type="checkbox" checked={!!form.require_zero_conversions}
                            onChange={e => setForm({ ...form, require_zero_conversions: e.target.checked })} />
                        {t('zoneKiller.zeroConversions')}
                    </label>
                    <label style={{ display: 'flex', alignItems: 'center', gap: 6, fontSize: '0.8rem', alignSelf: 'end', paddingBottom: 6 }}>
                        <input type="checkbox" checked={!!form.is_active}
                            onChange={e => setForm({ ...form, is_active: e.target.checked })} />
                        {t('zoneKiller.active')}
                    </label>
                </div>
            )}

            {connections.length > 0 && !canBlock && (
                <p style={{ fontSize: '0.78rem', margin: '0 0 10px', padding: '8px 10px', borderRadius: 8, background: 'var(--color-warning-bg)', border: '1px solid var(--color-warning)', color: 'var(--color-text-secondary)' }}>
                    {t('zoneKiller.manualOnly', { network: selectedConn?.name || selectedConn?.engine || '' })}
                </p>
            )}

            <div style={{ display: 'flex', gap: 8, marginBottom: 12, flexWrap: 'wrap' }}>
                <button className="btn" disabled={busy || !form.connection_id} onClick={saveRule}>{t('common.save')}</button>
                <button className="btn" disabled={busy} onClick={loadCandidates}>{t('zoneKiller.showCandidates')}</button>
                {hasCandidates && canBlock && (
                    <button className="btn btn-primary" disabled={busy || !Object.keys(selected).length}
                        onClick={() => act('zone_block', Object.keys(selected))}>
                        {t('zoneKiller.blockSelected', { n: Object.keys(selected).length })}
                    </button>
                )}
                {hasCandidates && !canBlock && (
                    <button className="btn btn-primary" disabled={!Object.keys(selected).filter(z => selected[z]).length}
                        onClick={() => copySelected(Object.keys(selected).filter(z => selected[z]))}>
                        {t('zoneKiller.copySelected', { n: Object.keys(selected).filter(z => selected[z]).length })}
                    </button>
                )}
            </div>
            {message && (
                <div style={{ fontSize: '0.78rem', marginBottom: 10, color: message.ok ? '#10b981' : '#ef4444' }}>{message.text}</div>
            )}

            {table && (
                <div style={{ overflowX: 'auto', border: '1px solid var(--color-border)', borderRadius: 8 }}>
                    <table className="table" style={{ fontSize: '0.78rem', margin: 0 }}>
                        <thead>
                            <tr>
                                <th></th>
                                <th>{t('zoneKiller.zone')}</th>
                                <th>{t('zoneKiller.clicks')}</th>
                                <th>{t('zoneKiller.spend')}</th>
                                <th>{t('zoneKiller.revenue')}</th>
                                <th>ROI</th>
                                <th>{t('zoneKiller.conversions')}</th>
                                <th>{t('zoneKiller.status')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {zones.map(z => {
                                const isCandidate = candidateSet.has(z.zone) && !z.blocked;
                                return (
                                    <tr key={z.zone}>
                                        <td style={{ width: 32 }}>
                                            {isCandidate && (
                                                <input type="checkbox" checked={!!selected[z.zone]}
                                                    onChange={e => setSelected({ ...selected, [z.zone]: e.target.checked })} />
                                            )}
                                        </td>
                                        <td style={{ fontFamily: 'var(--font-mono, monospace)' }}>{z.zone}</td>
                                        <td>{z.clicks}</td>
                                        <td>{Number(z.spend || 0).toFixed(2)}</td>
                                        <td>{Number(z.revenue || 0).toFixed(2)}</td>
                                        <td style={{ color: (z.roi ?? 0) < 0 ? '#ef4444' : 'inherit' }}>{z.roi === null ? '—' : z.roi + '%'}</td>
                                        <td>{z.conversions}</td>
                                        <td>
                                            {z.blocked ? (
                                                <button className="btn" style={{ padding: '2px 8px', fontSize: '0.72rem' }}
                                                    disabled={busy} onClick={() => act('zone_unblock', [z.zone])}>
                                                    {t('zoneKiller.unblock')}
                                                </button>
                                            ) : isCandidate ? (
                                                <span style={{ color: '#f59e0b', fontSize: '0.72rem' }}>{t('zoneKiller.candidate')}</span>
                                            ) : '—'}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}

            {journal && journal.blocks?.length > 0 && (
                <details style={{ marginTop: 10 }}>
                    <summary style={{ fontSize: '0.78rem', cursor: 'pointer', color: 'var(--color-text-muted)' }}>
                        {t('zoneKiller.journal', { n: journal.blocks.length })}
                    </summary>
                    <div style={{ fontSize: '0.72rem', color: 'var(--color-text-muted)', marginTop: 6, display: 'flex', flexDirection: 'column', gap: 2 }}>
                        {journal.blocks.map(b => (
                            <div key={b.id}>
                                [{b.created_at}] {b.action === 'block' ? '⛔' : '✅'} {b.zone_id}
                                {' '}({b.acted_by}{b.ok ? '' : `: ${b.error}`}){b.reason ? ` — ${b.reason}` : ''}
                            </div>
                        ))}
                    </div>
                </details>
            )}
        </div>
    );
}

// The one history entry the editor pushes per session so browser Back closes
// the editor instead of leaving the tracker. Read in more than one place
// (the mount effect and the unsaved-changes dialog's "stay" handler), hence
// module scope.
const EDITOR_HISTORY_KEY = 'orbitraCampaignEditor';

/**
 * Keitaro-style split button: the main part opens the entity picker, the
 * chevron opens a one-item menu to create a new landing/offer without leaving
 * the stream. The transparent fixed layer behind the menu closes it on any
 * outside click.
 */
const AddDropdownButton = ({ label, createLabel, onMain, onCreate }) => {
    const [open, setOpen] = useState(false);
    return (
        <div className="relative inline-block">
            <div className="flex">
                <button
                    type="button"
                    onClick={onMain}
                    className="btn btn-secondary btn-sm rounded-r-none flex items-center gap-1.5"
                >
                    <Plus className="w-3.5 h-3.5" />
                    {label}
                </button>
                <button
                    type="button"
                    onClick={() => setOpen(!open)}
                    className="btn btn-secondary btn-sm rounded-l-none border-l-0 px-1.5"
                    title={createLabel}
                >
                    <ChevronDown className="w-3.5 h-3.5" />
                </button>
            </div>
            {open && (
                <>
                    <div className="fixed inset-0" style={{ zIndex: 40 }} onClick={() => setOpen(false)} />
                    <div
                        className="absolute right-0 mt-1 rounded-xl py-1 shadow-lg min-w-[200px]"
                        style={{ zIndex: 41, backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-border)' }}
                    >
                        <button
                            type="button"
                            className="w-full text-left px-3 py-2 text-sm flex items-center gap-2 transition-colors hover:bg-[var(--color-bg-soft)]"
                            style={{ color: 'var(--color-text-primary)' }}
                            onClick={() => { setOpen(false); onCreate(); }}
                        >
                            <Plus className="w-3.5 h-3.5" />
                            {createLabel}
                        </button>
                    </div>
                </>
            )}
        </div>
    );
};

// Generate random alias like Keitaro (8 chars: a-z0-9)
// schema_custom must be an object ({offers, landings, ...}). Streams written by
// API clients may hold a bare list of offers — [{id, weight}] — which the editor
// used to show as "no offers" and could not save into (named keys set on a JS
// array vanish in JSON.stringify). Read such a list as the offers list.
// A redirect stream with no offers list still sends traffic to streams.offer_id,
// so show that offer instead of an empty list that hides where clicks go.
const parseStreamSchemaCustom = (stream) => {
    let sc;
    try {
        sc = stream.schema_custom_json ? JSON.parse(stream.schema_custom_json) : null;
    } catch {
        sc = null;
    }
    if (Array.isArray(sc)) sc = { offers: sc.filter(x => x && typeof x === 'object') };
    if (!sc || typeof sc !== 'object') sc = {};
    sc = { landings: [], offers: [], ...sc };
    const offerId = parseInt(stream.offer_id, 10);
    const isDirectUrl = sc.redirect_mode === 'direct_url' || !!sc.direct_url;
    if ((stream.schema_type || 'redirect') === 'redirect' && !isDirectUrl
        && (!Array.isArray(sc.offers) || sc.offers.length === 0) && offerId > 0) {
        sc.offers = [{ id: offerId, weight: 100 }];
    }
    return sc;
};

const generateAlias = () => {    const chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    let result = '';
    for (let i = 0; i < 8; i++) {
        result += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    return result;
};

// Generate random API token (32 hex chars)
const generateToken = () => {
    const chars = '0123456789abcdef';
    let result = '';
    for (let i = 0; i < 32; i++) {
        result += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    return result;
};

// Live previews for the Tracking tab's visual widgets. They read the same
// option values (and COUNTDOWN_THEMES entries) as utils/integrationSnippets.js,
// so what the operator previews is exactly what the generated snippet ships.
const CountdownPreview = ({ hours, minutes, headerText, buttonText, theme, expireAction }) => {
    const themeDef = COUNTDOWN_THEMES[theme] || COUNTDOWN_THEMES.purple;
    const total = Math.max(60, (parseInt(hours, 10) || 0) * 3600 + (parseInt(minutes, 10) || 0) * 60);
    const [left, setLeft] = useState(total);

    useEffect(() => {
        setLeft(total);
        const iv = setInterval(() => setLeft(l => (l > 0 ? l - 1 : 0)), 1000);
        return () => clearInterval(iv);
    }, [total]);

    const hh = String(Math.floor(left / 3600)).padStart(2, '0');
    const mm = String(Math.floor((left % 3600) / 60)).padStart(2, '0');
    const ss = String(left % 60).padStart(2, '0');

    return (
        <div style={{ background: themeDef.gradient, color: '#fff', borderRadius: 12, padding: 20, textAlign: 'center', maxWidth: 400, margin: '0 auto', fontFamily: 'sans-serif', boxShadow: '0 10px 40px rgba(0,0,0,0.2)' }}>
            {left <= 0 ? (
                <h2 style={{ margin: 0, fontSize: 22, letterSpacing: 2 }}>
                    {expireAction === 'redirect' ? '→ REDIRECT' : 'OFFER EXPIRED'}
                </h2>
            ) : (
                <>
                    <div style={{ fontSize: 13, textTransform: 'uppercase', letterSpacing: 2, marginBottom: 10 }}>
                        {headerText || 'OFFER EXPIRES IN'}
                    </div>
                    <div style={{ fontSize: 42, fontWeight: 700, fontVariantNumeric: 'tabular-nums' }}>
                        {hh}:{mm}:{ss}
                    </div>
                    <span style={{ display: 'inline-block', marginTop: 16, padding: '12px 36px', background: themeDef.cta, color: '#fff', borderRadius: 8, fontWeight: 600, fontSize: 15 }}>
                        {buttonText || 'GET SPECIAL OFFER'}
                    </span>
                </>
            )}
        </div>
    );
};

const ExitIntentPreview = ({ heading, text, buttonText, buttonColor }) => (
    <div style={{ background: 'rgba(0,0,0,0.7)', borderRadius: 12, padding: 28, display: 'flex', justifyContent: 'center' }}>
        <div style={{ background: '#fff', padding: 28, borderRadius: 16, maxWidth: 380, textAlign: 'center', position: 'relative', fontFamily: 'sans-serif', color: '#111' }}>
            <span style={{ position: 'absolute', top: 8, right: 14, fontSize: 22, color: '#999' }}>&times;</span>
            <h2 style={{ margin: '0 0 12px', fontSize: 22 }}>{heading || 'Wait! Special Offer!'}</h2>
            <p style={{ fontSize: 14, color: '#666', margin: '0 0 8px' }}>{text || "Don't miss this exclusive deal just for you!"}</p>
            <span style={{ display: 'inline-block', marginTop: 12, padding: '13px 32px', background: buttonColor, color: '#fff', borderRadius: 8, fontWeight: 600, fontSize: 15 }}>
                {buttonText || 'CLAIM 50% OFF'}
            </span>
        </div>
    </div>
);

// --- Traffic-source parameter contract -----------------------------------
// The same rows orbitraSourceParamAliases() (core/ClickParams.php) reads from
// traffic_sources.parameters_json: [{alias, param, macro}]. Layer 1 is
// `param={{macro}}` pasted into the ad network's parameter box; layer 2 is
// `param={alias}` in a Direct URL, resolved from what layer 1 captured.
const parseSourceParamRows = (source) => {
    let rows = source?.parameters_json;
    if (typeof rows === 'string') {
        try { rows = JSON.parse(rows); } catch { rows = null; }
    }
    if (!Array.isArray(rows)) return [];
    const seen = new Set();
    const out = [];
    for (const entry of rows) {
        if (!entry || typeof entry !== 'object') continue;
        const param = String(entry.param ?? '').trim();
        const alias = String(entry.alias ?? param ?? '').trim();
        const macro = String(entry.macro ?? '').trim();
        if (!param || !alias || !macro || seen.has(param)) continue;
        seen.add(param);
        out.push({ param, alias, macro });
    }
    return out;
};

// Fallback when the campaign has no traffic source picked: today's Facebook
// defaults (kept verbatim, including the placement / site_source_name twins).
const DEFAULT_PARAM_ROWS = [
    { param: 'utm_placement', alias: 'utm_placement', macro: '{{placement}}' },
    { param: 'source', alias: 'source', macro: '{{site_source_name}}' },
    { param: 'campaign_id', alias: 'campaign_id', macro: '{{campaign.id}}' },
    { param: 'campaign_name', alias: 'campaign_name', macro: '{{campaign.name}}' },
    { param: 'adset_id', alias: 'adset_id', macro: '{{adset.id}}' },
    { param: 'adset_name', alias: 'adset_name', macro: '{{adset.name}}' },
    { param: 'ad_id', alias: 'ad_id', macro: '{{ad.id}}' },
    { param: 'ad_name', alias: 'ad_name', macro: '{{ad.name}}' },
    { param: 'placement', alias: 'placement', macro: '{{placement}}' },
    { param: 'site_source_name', alias: 'site_source_name', macro: '{{site_source_name}}' },
];

// Tracker-native macros no source declares — the same set the macro chips
// under the Direct URL field offer. Added only when the source rows don't
// already declare the alias.
const TRACKER_NATIVE_MACROS = ['subid', 'clickid', 'country', 'ip', 'cost', 'sub_id_1', 'sub_id_2', 'sub_id_3'];

// Merge generated [key, value] pairs into an existing URL's query without
// destroying what the user typed: existing pairs are kept VERBATIM (raw,
// never decoded/re-encoded — {macros} must not become %7B), user values win
// on key collisions, and no key is ever emitted twice. Re-clicking the
// button is therefore idempotent.
const mergeDirectUrlQuery = (url, generated) => {
    const qIdx = url.indexOf('?');
    const base = qIdx === -1 ? url : url.slice(0, qIdx);
    const rawQuery = qIdx === -1 ? '' : url.slice(qIdx + 1);
    const hashIdx = rawQuery.indexOf('#');
    const hash = hashIdx === -1 ? '' : rawQuery.slice(hashIdx);
    const query = hashIdx === -1 ? rawQuery : rawQuery.slice(0, hashIdx);
    const existingPairs = query.split('&').filter(Boolean);
    const existingKeys = new Set(existingPairs.map(p => {
        const eq = p.indexOf('=');
        return eq === -1 ? p : p.slice(0, eq);
    }));
    const additions = generated.filter(([k]) => k && !existingKeys.has(k));
    const parts = [...existingPairs, ...additions.map(([k, v]) => `${k}=${v}`)];
    return base + (parts.length ? '?' + parts.join('&') : '') + hash;
};

// The snippet <pre> look, shared by the main code block and the KClient (PHP)
// sub-blocks so the panel reads as one document rather than three widgets.
const SNIPPET_PRE_STYLE = {
    fontFamily: 'monospace',
    color: 'var(--color-text-secondary)',
    background: 'var(--color-bg-soft)',
    border: '1px solid var(--color-border)',
    borderRadius: '8px',
    padding: '12px',
    margin: 0,
    overflowX: 'auto',
    overflowY: 'auto',
    maxHeight: '280px',
};

// Rotation optimiser: total weight movement allowed per cron run. Mirror of
// $maxMovePP in core/RotationOptimiser.php — keep in sync.
const ROTATION_MAX_MOVE_PP = 20;

// Starter markup for a stream's custom JS-challenge preloader (#18): a neutral
// centered spinner the visitor sees during the ~100ms browser probe.
const JS_PRELOADER_TEMPLATE = `<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  body { margin:0; height:100vh; display:flex; align-items:center; justify-content:center;
         background:#fff; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif; }
  .box { text-align:center; color:#6b7280; }
  .spinner { width:36px; height:36px; margin:0 auto 14px; border-radius:50%;
             border:3px solid #e5e7eb; border-top-color:#4f46e5; animation:spin .8s linear infinite; }
  @keyframes spin { to { transform:rotate(360deg); } }
</style>
</head>
<body>
<div class="box">
  <div class="spinner"></div>
  <p>Loading&hellip;</p>
</div>
</body>
</html>`;

// Plural pick from pipe-separated forms stored in locales: "offer|offers"
// (one|other), "оффер|оффера|офферов" (one|few|many), single form for zh.
const rotationPlural = (lang, n, formsStr) => {
    const forms = String(formsStr || '').split('|');
    if (forms.length < 2) return forms[0] || '';
    const m100 = Math.abs(n) % 100;
    const m10 = m100 % 10;
    let i;
    if (lang === 'ru' || lang === 'uk') {
        i = (m100 > 10 && m100 < 20) ? 2 : (m10 >= 2 && m10 <= 4) ? 1 : (m10 === 1 ? 0 : 2);
    } else if (lang === 'zh') {
        i = 0;
    } else {
        i = n === 1 ? 0 : 1;
    }
    return forms[Math.min(i, forms.length - 1)];
};

const fillTpl = (tpl, params) => String(tpl || '').replace(/\{(\w+)\}/g, (_, k) => (params[k] != null ? String(params[k]) : ''));

/** Does any stream put a page in front of the visitor (where a conversion
 *  popup can live)? Landing streams with landings or external PWAs, an
 *  action stream showing HTML, and cloak streams (their money side is often
 *  a landing — not worth a false warning) all count. */
function campaignHasPage(streams) {
    return (streams || []).some(st => {
        const sc = st?.schema_custom || {};
        if (st?.schema_type === 'landing_offer') {
            return (sc.landings || []).length > 0 || (sc.external_pwas || []).length > 0;
        }
        if (st?.schema_type === 'action') {
            return String(st.action_payload || '').startsWith('show_html');
        }
        return st?.schema_type === 'cloak';
    });
}

const CampaignEditor = ({ campaignId, onClose }) => {
    const { t, language } = useLanguage();
    const [activeTab, setActiveTab] = useState(() => {
        try {
            const tab = sessionStorage.getItem('orbitra_campaign_editor_tab') || 'general';
            // Notes moved into the change log tab.
            return tab === 'notes' ? 'changes' : tab;
        } catch { return 'general'; }
    });
    useEffect(() => {
        try { sessionStorage.removeItem('orbitra_campaign_editor_tab'); } catch { /* private mode */ }
    }, []);
    const [loading, setLoading] = useState(false);
    const [saveSuccess, setSaveSuccess] = useState(false);
    const [copySuccess, setCopySuccess] = useState(false);
    // Test link state: the _geo country override (2 letters) and the _dbg
    // trace toggle. The signature itself lives on the loaded campaign.
    const [testGeo, setTestGeo] = useState('');
    const [testDbg, setTestDbg] = useState(false);
    const [testCopySuccess, setTestCopySuccess] = useState(false);

    // "Create stream" dropdown — click-toggled (hover-only would be dead on
    // touch screens) and closed by an outside click.
    const [streamMenuOpen, setStreamMenuOpen] = useState(false);
    const streamMenuRef = useRef(null);

    // Split view (xl+): the tab strip on the left wraps onto 1–3 rows while
    // the "Streams" toolbar on the right is one row, so their bottom borders
    // sat at different heights — a visible step across the seam. Both get the
    // taller one's height. Natural heights are read from the children (both
    // bars pack their content, so a min-height never feeds back into the
    // measurement).
    const tabStripRef = useRef(null);
    const streamsBarRef = useRef(null);
    const [splitBarH, setSplitBarH] = useState(null);
    useEffect(() => {
        const tabsEl = tabStripRef.current;
        const barEl = streamsBarRef.current;
        if (!tabsEl || !barEl || typeof ResizeObserver === 'undefined' || !window.matchMedia) return undefined;
        const mq = window.matchMedia('(min-width: 1280px)');
        const natural = (el) => {
            const kids = [...el.children].filter(k => k.offsetParent !== null);
            if (!kids.length) return 0;
            const rects = kids.map(k => k.getBoundingClientRect());
            const top = Math.min(...rects.map(r => r.top));
            const bottom = Math.max(...rects.map(r => r.bottom));
            const cs = getComputedStyle(el);
            return Math.ceil(bottom - top
                + parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom)
                + parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth));
        };
        const update = () => {
            const h = mq.matches ? Math.max(natural(tabsEl), natural(barEl)) : null;
            setSplitBarH(prev => (prev === h ? prev : h));
        };
        const ro = new ResizeObserver(update);
        ro.observe(tabsEl);
        ro.observe(barEl);
        mq.addEventListener?.('change', update);
        update();
        return () => { ro.disconnect(); mq.removeEventListener?.('change', update); };
    }, []);
    useEffect(() => {
        if (!streamMenuOpen) return undefined;
        const close = (e) => {
            if (streamMenuRef.current && !streamMenuRef.current.contains(e.target)) {
                setStreamMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        document.addEventListener('touchstart', close);
        return () => {
            document.removeEventListener('mousedown', close);
            document.removeEventListener('touchstart', close);
        };
    }, [streamMenuOpen]);

    // Modal states
    // Click Log modal: null when closed, otherwise the pre-filter it opens
    // with — route (is_safe_page), the optional time window the cloak
    // diagnostics link carries (24h), and a single stream. The modal itself
    // lives in ClickLogModal so the Campaigns list can open the same screen.
    const [clickLogRequest, setClickLogRequest] = useState(null);
    const [showClearModal, setShowClearModal] = useState(false);
    const [showReportsMenu, setShowReportsMenu] = useState(false);
    const [showReports, setShowReports] = useState(false);
    const [showConversionsLog, setShowConversionsLog] = useState(false);
    const [showGroupsModal, setShowGroupsModal] = useState(false);
    const [showSourceEditor, setShowSourceEditor] = useState(false);

    // Tracking tab: chosen method + per-method options the snippets are built from
    const [trackingMethod, setTrackingMethod] = useState('kclient_js');
    const [snippetCopied, setSnippetCopied] = useState(false);
    const [showWidgetPreview, setShowWidgetPreview] = useState(false);
    // KClient (PHP): getOffer() is a recipe, not an execution mode — it lives
    // behind a disclosure under the snippet instead of in a dropdown that made
    // the buyer choose before knowing what the choices were.
    const [showPhpAdvanced, setShowPhpAdvanced] = useState(false);
    const [phpBlockCopied, setPhpBlockCopied] = useState('');
    const [trackOpts, setTrackOpts] = useState({
        // Countdown Timer
        hours: 2,
        minutes: 30,
        headerText: '',
        buttonText: '',
        offerUrl: '',
        theme: 'purple',            // purple | emerald | fire | dark
        expireAction: 'expired',    // expired | redirect
        expireUrl: '',
        // Back Button Trap
        trapUrl: '',
        logClick: true,
        delay: 0,
        // Exit Intent Popup
        heading: '',
        text: '',
        popupButtonText: '',
        buttonColor: '#22c55e',
        showDelay: 0,
        closeOnBackdrop: true,
        // Banner blocks
        width: 300,
        height: 250,
        // KClient
        base64: false,
        sendParams: true,           // PHP only: kclient.js always passes page params
        // Tracking Pixel
        pixelType: 'click',         // click | conversion
        convStatus: 'lead',
        payout: '',
        subidParam: '{subid}',
    });

    // Cost Sync (campaign's Integrations tab): connections + match diagnostics
    const [costConns, setCostConns] = useState([]);
    const [costMatch, setCostMatch] = useState(null);
    const [syncingConnId, setSyncingConnId] = useState(null);
    const [syncResult, setSyncResult] = useState(null);
    const [showAddCostConnModal, setShowAddCostConnModal] = useState(false);
    const [costConnForm, setCostConnForm] = useState({
        engine: 'facebook',
        name: '',
        account_id: '',
        access_token: '',
        proxy_url: ''
    });
    const [savingCostConn, setSavingCostConn] = useState(false);

    // Campaign list — the "Send to campaign" stream action picks a target here.
    const [allCampaigns, setAllCampaigns] = useState([]);
    const [showTrafficSimModal, setShowTrafficSimModal] = useState(false);
    const [trafficSimResult, setTrafficSimResult] = useState(null);
    const [trafficSimLoading, setTrafficSimLoading] = useState(false);

    // Traffic simulation form state
    const [trafficSimForm, setTrafficSimForm] = useState({
        ip: '127.0.0.1',
        user_agent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        country: 'US',
        device_type: 'desktop',
        language: 'en',
        asn: '',
        isp: '',
        js_executed: true,
        webdriver: false,
        url_params: '',
        referer: ''
    });

    // Pixel states
    const [pixels, setPixels] = useState([]);
    const [editingPixel, setEditingPixel] = useState(null);
    const [pixelForm, setPixelForm] = useState({ type: '', pixel_id: '', token: '', events: 'PageView,Lead', event_source_url: '', is_active: 1, mapping: {}, test_event_code: '', proxy_url: '', connection_id: '' });
    const [capiMeta, setCapiMeta] = useState({ default_mapping: {}, available_events: [] });
    const [capiTest, setCapiTest] = useState(null);
    const [capiTesting, setCapiTesting] = useState(false);
    const [pixelProfiles, setPixelProfiles] = useState([]);
    const [pixelProfileAttaching, setPixelProfileAttaching] = useState(false);
    const [pixelProfileMessage, setPixelProfileMessage] = useState(null);

    const emptyPixelForm = { type: '', pixel_id: '', token: '', events: 'PageView,Lead', event_source_url: '', is_active: 1, mapping: {}, test_event_code: '', proxy_url: '', connection_id: '' };
    // Google Ads conversion upload: the "Import from clicks" actions of the
    // chosen connection, loaded for the status→action mapping editor.
    const [gadsActions, setGadsActions] = useState({ loading: false, error: '', list: [], statuses: [], connectionId: '' });

    // Select options state
    const [groups, setGroups] = useState([]);
    const [sources, setSources] = useState([]);
    const [domains, setDomains] = useState([]);
    const [allOffers, setAllOffers] = useState([]);
    // LeadForge "Direct Local Offer" whites: is_local=1, files in offers/<id>/.
    // Candidates for the cloak Safe Page's "Local Offer" tab.
    const localOffers = (allOffers || []).filter(o => o.is_local);
    const [allLandings, setAllLandings] = useState([]);
    // External PWA builders (stage 4.1): stream targets from a third-party
    // service; they ride the landing rotation's weighted pool (kind external).
    const [allExternalPwas, setAllExternalPwas] = useState([]);
    // Geo targeting readiness for Phase 0 cloak warnings
    const [geoTargetingReady, setGeoTargetingReady] = useState({
        country: null,
        asn: null,
        proxy: null
    });
    // W2: Cloak diagnostics summary for campaign editor
    const [cloakSummary, setCloakSummary] = useState(null);
    // The window the diagnostics strip counts over. It used to be a fixed
    // yesterday-to-today with no way to ask what happened last week, or over the
    // month a campaign has actually been running — cloak_summary accepted from/to
    // all along, the panel simply never sent them. Defaults to the range the
    // panel always used, so nobody's remembered numbers move on upgrade.
    // Campaign-level, matching the fetch: a second cloak stream on one campaign
    // shares it rather than owning its own.
    const [cloakRange, setCloakRange] = useState(() => {
        return { from: getPresetDates('yesterday').from, to: getPresetDates('today').to, preset: 'custom' };
    });
    usePresetRollover(cloakRange.preset, cloakRange.from, cloakRange.to,
        (from, to) => setCloakRange({ from, to, preset: cloakRange.preset }));
    // The shared store every report surface subscribes to. Reading localStorage
    // here instead would let the picker's own dropdown drift from the timezone
    // printed in the window label directly above it.
    const [reportTimezone, setReportTimezone] = useTimezone();
    // Rotation auto-optimisation: cost availability (gates the ROI metric
    // option) + the recent optimiser decisions shown under each Auto toggle.
    const [rotationStatus, setRotationStatus] = useState(null);
    // Which list's Conditions popover is open: { streamIdx, type } | null.
    const [autoPopover, setAutoPopover] = useState(null);
    const [cloakSummaryLoading, setCloakSummaryLoading] = useState(false);
    // Creating a landing or offer without leaving the stream you are wiring up.
    // Going to another page and back used to mean losing the unsaved campaign.
    // Landing groups, the campaign list, the postback key and the offer-link
    // hint state used to live here too, purely to feed a second copy of the
    // landing form; LandingEditor fetches what it needs itself.
    const [quickCreate, setQuickCreate] = useState(null);
    // The Keitaro-style picker a stream's "Add ..." split button opens.
    const [pickerState, setPickerState] = useState({ open: false, streamIdx: null, type: null });
    // Creatives tab: what ran in this campaign (fetched on first open).
    const [campaignCreatives, setCampaignCreatives] = useState(null);
    const [campaignCreativesLoading, setCampaignCreativesLoading] = useState(false);

    // Form State
    const [formData, setFormData] = useState({
        name: t('editor.newCampaign'),
        alias: generateAlias(),
        group_id: '',
        source_id: '',
        domain_id: '',
        cost_model: 'CPC',
        cost_value: 0.00,
        cost_apply: 1,
        uniqueness_method: 'IP',
        uniqueness_hours: 24,
        rotation_type: 'position',
        token: generateToken(), // Generate token immediately for new campaigns
        notes: '',
        catch_404_stream_id: '',
        streams: [],
        postbacks: [],
        parameters: {},
        challenge_type: 'none',
        challenge_custom_code: '',
        popup_mode: 'off',
        popup_config: null,
        social_preview: { enabled: false, ack: false, title: '', description: '', image: '' }
    });
    const activeCampaignId = formData.id || campaignId;
    // After a save: the material edits it made, offered for the change log
    // (opt-in — nothing is written until the user says so).
    const [changeSuggestion, setChangeSuggestion] = useState(null);
    const [changeLogTick, setChangeLogTick] = useState(0);

    // Streams tab counters (hits / unique / bots per stream for a period) —
    // "where does the traffic inside this campaign go" without opening reports.
    const [streamStatsPeriod, setStreamStatsPeriod] = useState('today');
    const [streamStats, setStreamStats] = useState(null);
    const [streamStatsLoading, setStreamStatsLoading] = useState(false);
    const [streamStatsTick, setStreamStatsTick] = useState(0);
    // Streams pane: the cards, or the flow diagram (StreamFlowDiagram). The
    // choice outlives the editor, like the period above.
    const [streamView, setStreamView] = useState(() => {
        try { return localStorage.getItem('orbitra.streamView') === 'flow' ? 'flow' : 'list'; } catch { return 'list'; }
    });
    const chooseStreamView = (view) => {
        setStreamView(view);
        try { localStorage.setItem('orbitra.streamView', view); } catch { /* private mode */ }
    };
    const openStreamFromFlow = (idx) => {
        chooseStreamView('list');
        setTimeout(() => {
            document.querySelector(`[data-stream-idx="${idx}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
    };
    useEffect(() => {
        if (!activeCampaignId) { setStreamStats(null); return undefined; }
        let cancelled = false;
        setStreamStatsLoading(true);
        const qs = new URLSearchParams({ action: 'campaign_stream_stats', campaign_id: String(activeCampaignId), period: streamStatsPeriod, timezone: reportTimezone });
        if (streamView === 'flow') qs.set('flow', '1');
        fetch(`/api.php?${qs.toString()}`)
            .then(r => r.json())
            .then(d => { if (!cancelled) setStreamStats(d.status === 'success' ? d.data : null); })
            .catch(() => { if (!cancelled) setStreamStats(null); })
            .finally(() => { if (!cancelled) setStreamStatsLoading(false); });
        return () => { cancelled = true; };
    }, [activeCampaignId, streamStatsPeriod, streamStatsTick, streamView, reportTimezone]);
    const fmtCount = (n) => Number(n || 0).toLocaleString();

    // Stream Expansion state
    // Collapsed stream cards, by stream id, remembered per campaign in this
    // browser. Everything starts expanded; the chevron next to the stream's
    // copy button folds the card down to its header row.
    const [collapsedStreams, setCollapsedStreams] = useState(() => new Set());
    const collapsedStorageKey = activeCampaignId ? `orbitra.collapsedStreams.${activeCampaignId}` : null;
    useEffect(() => {
        if (!collapsedStorageKey) { setCollapsedStreams(new Set()); return; }
        try {
            const saved = JSON.parse(window.localStorage.getItem(collapsedStorageKey) || '[]');
            setCollapsedStreams(new Set(Array.isArray(saved) ? saved.map(String) : []));
        } catch {
            setCollapsedStreams(new Set());
        }
    }, [collapsedStorageKey]);
    const streamCollapseKey = (stream, idx) => String(stream.id ?? `idx_${idx}`);
    const toggleStreamCollapsed = (key) => {
        setCollapsedStreams(prev => {
            const next = new Set(prev);
            if (next.has(key)) next.delete(key); else next.add(key);
            if (collapsedStorageKey) {
                try {
                    // Temp ids of unsaved streams are not worth remembering.
                    window.localStorage.setItem(collapsedStorageKey, JSON.stringify([...next].filter(k => !k.startsWith('temp_') && !k.startsWith('idx_'))));
                } catch { /* storage unavailable — keep it for this session only */ }
            }
            return next;
        });
    };

    // Unsaved-change tracking: baselineRef holds the serialized formData the
    // editor started from (loaded campaign or the new-campaign template);
    // isDirty is any deviation from it at close time.
    const [isDirty, setIsDirty] = useState(false);
    const baselineRef = useRef(null);
    // Latest-render closures for the mount-only history effect below.
    const latestRef = useRef({});
    latestRef.current = { onClose, t, isDirty };
    // Set when the editor closes through its own UI (Back / ✕ / Save) rather
    // than the browser Back button, which consumes the history entry itself.
    const uiCloseRef = useRef(false);

    // Recompute the dirty flag on every form change once a baseline exists.
    useEffect(() => {
        if (baselineRef.current === null) return;
        setIsDirty(JSON.stringify(formData) !== baselineRef.current);
    }, [formData]);

    // The assistant can change this campaign while its editor is open (stream
    // shares, streams on and off, start and stop). Show what changed — unless
    // the user has edits of their own here, which a reload would throw away.
    const [aiRefresh, setAiRefresh] = useState(0);
    useEffect(() => {
        const onApplied = (e) => {
            if (e.detail?.kind !== 'campaign' || Number(e.detail.id) !== Number(campaignId) || latestRef.current.isDirty) return;
            invalidateCache('get_campaign');
            setAiRefresh((n) => n + 1);
        };
        window.addEventListener('orbitra:ai-applied', onApplied);
        return () => window.removeEventListener('orbitra:ai-applied', onApplied);
    }, [campaignId]);

    // Warn before the tab itself is closed or reloaded with unsaved edits.
    useEffect(() => {
        if (!isDirty) return;
        const warn = (e) => { e.preventDefault(); e.returnValue = ''; };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [isDirty]);

    // The editor is a plain SPA tab with no history integration, so a browser
    // Back used to leave the tracker entirely and burn unsaved edits. Push one
    // history entry per editor session: browser Back then closes the editor
    // (after a dirty check), while a UI close pops the entry again so the
    // history stack stays clean. The state-flag dedupe keeps StrictMode's
    // double-invoked effects from stacking entries.
    useEffect(() => {
        if (!window.history.state?.[EDITOR_HISTORY_KEY]) {
            window.history.pushState({ ...window.history.state, [EDITOR_HISTORY_KEY]: true }, '');
        }

        const onPopState = () => {
            const { onClose: close, isDirty: dirty } = latestRef.current;
            if (dirty) {
                // Themed dialog instead of window.confirm — native dialogs are
                // browser chrome, unthemeable and white in dark themes. The
                // popstate has already consumed the pushed entry; "stay" puts
                // it back, "leave" closes through the normal funnel.
                guardRestoreRef.current = true;
                guardActionRef.current = () => close(true);
                setGuardOpen(true);
                return;
            }
            close(true);
        };

        window.addEventListener('popstate', onPopState);
        return () => {
            window.removeEventListener('popstate', onPopState);
            if (uiCloseRef.current && window.history.state?.[EDITOR_HISTORY_KEY]) {
                window.history.back();
            }
        };
    }, []);

    // All editor exits funnel through here so the pushed history entry is
    // consumed exactly once (browser Back consumes it by itself).
    const closeEditor = (saved) => {
        uiCloseRef.current = true;
        if (onClose) onClose(saved);
    };

    const requestClose = () => {
        if (isDirty) {
            guardRestoreRef.current = false;
            guardActionRef.current = () => closeEditor(true);
            setGuardOpen(true);
            return;
        }
        closeEditor(true);
    };

    // Unsaved-changes guard dialog. "Leave" runs whichever close was pending
    // (UI back button or browser Back); "stay" only restores the history
    // entry when browser Back was the path that opened the dialog.
    const [guardOpen, setGuardOpen] = useState(false);
    const guardActionRef = useRef(null);
    const guardRestoreRef = useRef(false);
    const stayInEditor = () => {
        setGuardOpen(false);
        if (guardRestoreRef.current) {
            // Tagged as the editor section, the way App's history sync tags it.
            window.history.pushState({ orbitraTab: 'campaign_editor', orbitraCampaignId: campaignId ?? null, [EDITOR_HISTORY_KEY]: true }, '');
            guardRestoreRef.current = false;
        }
    };
    const leaveEditor = () => {
        setGuardOpen(false);
        const action = guardActionRef.current;
        guardActionRef.current = null;
        action?.();
    };

    // Cost models
    const costModels = [
        { value: 'CPC', label: t('costModels.cpc') },
        { value: 'CPuC', label: t('costModels.cpuc') },
        { value: 'CPM', label: t('costModels.cpm') },
        { value: 'CPA', label: t('costModels.cpa') },
        { value: 'CPS', label: t('costModels.cps') },
        { value: 'RevShare', label: t('costModels.revShare') }
    ];

    const activeSource = sources.find(source => source.id == formData.source_id);

    // Campaign naming convention: {Base name} - {Traffic source} - [GEO]. The
    // base keeps whatever was typed before the first " - ", so Auto-format on
    // an already-formatted name only refreshes the source and GEO segments.
    const buildStandardName = () => {
        const firstStream = formData.streams?.[0];
        const offerId = parseInt(firstStream?.schema_custom?.offers?.[0]?.id || firstStream?.offer_id, 10);
        const offerObj = offerId ? allOffers.find(o => parseInt(o.id, 10) === offerId) : null;
        const sourceObj = sources.find(s => s.id == formData.source_id);
        const sourceName = sourceObj ? sourceObj.name : t('editor.nameSourceOrganic');

        // The product segment is whatever is left of the current name once the parts
        // this function itself appends are stripped back off. Taking `split(' - ')[0]`
        // instead made the suggestion non-idempotent: applied to an already-formatted
        // name it read the traffic source as the product and produced
        // "Facebook Ads - Facebook Ads - [IN]". Stripping also keeps product names
        // that legitimately contain " - " intact.
        const escapeRe = (value) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        let baseName = (formData.name || '')
            .trim()
            .replace(/\s*-\s*\[[^\]]*\]\s*$/, '')                                  // trailing " - [GEO]"
            .replace(new RegExp(`\\s*-\\s*${escapeRe(sourceName)}\\s*$`, 'i'), '')     // trailing " - <source>"
            .trim();
        if (baseName.toLowerCase() === sourceName.toLowerCase()) baseName = '';
        if (!baseName && offerObj) baseName = offerObj.name.replace(/\s*\[.*?\]\s*/g, '').trim();

        let geo = offerObj?.geo ? String(offerObj.geo).split(',')[0].trim().toUpperCase() : '';
        if (!geo) {
            const countryFilter = (firstStream?.filters || []).find(f => f.name === 'Country' && (f.mode || 'include') === 'include');
            geo = String(countryFilter?.payload?.[0] || '').trim().toUpperCase();
        }

        // No product to name: omit the segment rather than padding it with a
        // placeholder that the next apply would then treat as the product.
        const head = baseName ? `${baseName} - ${sourceName}` : sourceName;
        return `${head} - [${geo || 'GLOBAL'}]`;
    };
    const suggestedName = buildStandardName();
    const displayParameters = useMemo(() => {
        const standardParameters = [
            { key: 'utm_placement', label: t('parameters.placement', 'Placement (utm_placement)') },
            { key: 'ad_id', label: t('parameters.adId', 'Ad ID') },
            { key: 'adset_id', label: t('parameters.adsetId', 'Adset ID') },
            { key: 'campaign_id', label: t('parameters.campaignId', 'Campaign ID') },
            { key: 'ad_name', label: t('parameters.adName', 'Ad name') },
            { key: 'adset_name', label: t('parameters.adsetName', 'Adset name') },
            { key: 'campaign_name', label: t('parameters.campaignName', 'Campaign name') },
            { key: 'source', label: t('parameters.source', 'Source') },
            { key: 'site', label: t('parameters.site', 'Site') },
            { key: 'keyword', label: t('parameters.keyword', 'Keyword') },
            { key: 'cost', label: t('parameters.cost', 'Cost') },
            { key: 'currency', label: t('parameters.currency', 'Currency') },
            { key: 'external_id', label: t('parameters.externalId', 'External ID') },
            { key: 'creative_id', label: t('parameters.creativeId', 'Creative ID') },
            { key: 'ad_campaign_id', label: t('parameters.adCampaignId', 'Ad campaign ID') },
            { key: 'ttclid', label: 'ttclid (TikTok)' },
            { key: 'utm_source', label: 'utm_source' },
            { key: 'utm_medium', label: 'utm_medium' },
            { key: 'utm_campaign', label: 'utm_campaign' },
            { key: 'utm_content', label: 'utm_content' },
            { key: 'utm_term', label: 'utm_term' },
        ];
        const standardByKey = new Map(standardParameters.map(parameter => [parameter.key, parameter]));
        const list = [];
        const seenKeys = new Set();

        if (activeSource && Array.isArray(activeSource.parameters)) {
            activeSource.parameters.forEach(parameter => {
                const key = String(parameter?.param || '').trim();
                if (!key || seenKeys.has(key) || CAMPAIGN_SUB_ID_KEYS.includes(key)) return;
                seenKeys.add(key);
                list.push({
                    key,
                    label: standardByKey.get(key)?.label || parameter.alias || key,
                    isFromSource: true,
                    isCustom: false,
                });
            });
        }

        Object.keys(formData.parameters || {}).forEach(key => {
            if (seenKeys.has(key) || CAMPAIGN_SUB_ID_KEYS.includes(key)) return;
            const standard = standardByKey.get(key);
            seenKeys.add(key);
            list.push({
                key,
                label: standard?.label || key,
                isFromSource: false,
                isCustom: !standard,
            });
        });

        standardParameters.forEach(parameter => {
            if (seenKeys.has(parameter.key)) return;
            seenKeys.add(parameter.key);
            list.push({ ...parameter, isFromSource: false, isCustom: false });
        });

        return list;
    }, [activeSource, formData.parameters, t]);

    const addCustomParameter = () => {
        const rawKey = window.prompt(t('parameters.enterParamKey', 'Enter parameter key (e.g. utm_placement, placement, custom_id):'));
        if (!rawKey) return;
        const cleanKey = rawKey.trim().replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 100);
        if (!cleanKey) return;

        setFormData(prev => {
            if (Object.prototype.hasOwnProperty.call(prev.parameters || {}, cleanKey)) return prev;
            return {
                ...prev,
                parameters: { ...(prev.parameters || {}), [cleanKey]: '' }
            };
        });
    };

    const clearParameter = (key) => {
        setFormData(prev => {
            const parameters = { ...(prev.parameters || {}) };
            delete parameters[key];
            return { ...prev, parameters };
        });
    };

    // Pixel platforms
    const pixelPlatforms = [
        { id: 'facebook', name: 'Facebook Pixel', icon: '📘', placeholder: '123456789012345' },
        { id: 'google_ads', name: 'Google Ads', icon: '🔎', placeholder: 'AW-123456789' },
        { id: 'tiktok', name: 'TikTok Pixel', icon: '🎵', placeholder: 'C1234567890' },
        { id: 'vk', name: 'VK Pixel', icon: '💬', placeholder: 'VK-RTRG-123456-abc' },
        { id: 'yandex', name: t('integrations.yandex'), icon: '🔍', placeholder: '12345678' }
    ];

    // Get campaign URL
    const getCampaignUrl = () => {
        const domain = domains.find(d => d.id == formData.domain_id);
        return campaignFullUrl(formData.alias, domain ? domain.name : null, formData.parameters);
    };

    // Signed test link: the real routing pipeline, nothing logged. Built from
    // the server-issued signature (get_campaign), the chosen domain and the
    // _geo/_dbg toggles. Campaign URL parameters stay off on purpose — a test
    // checks WHERE traffic goes, not what the ad network substitutes.
    const getTestUrl = () => {
        if (!formData.test_signature) return '';
        const domain = domains.find(d => d.id == formData.domain_id);
        let url = campaignLinkUrl(formData.alias, domain ? domain.name : null)
            + '?_t=' + encodeURIComponent(formData.test_signature);
        if (/^[A-Za-z]{2}$/.test(testGeo)) {
            url += '&_geo=' + testGeo.toUpperCase();
        }
        if (testDbg) {
            url += '&_dbg=1';
        }
        return url;
    };

    // Keitaro parity: switching the traffic source REPLACES the campaign's
    // parameter set with the parameters of the newly selected source.
    // Keitaro behaviour: a traffic source can carry its own S2S postback
    // (postback_url/postback_statuses). Picking such a source seeds the
    // campaign's postbacks when the list is empty; when postbacks already
    // exist, the S2S tab offers the source's URL instead of duplicating it —
    // switching sources must never multiply rows.
    // A template URL with unfilled slots (bbg=xxx, event_id=[YOUR_...] — the
    // Keitaro packs ship them like that) is never seeded: it would send garbage
    // to the source. Same value-level check as the backend's tester verdict.
    const urlHasTemplatePlaceholders = (url) => {
        const query = String(url || '').split('?')[1] || '';
        if (!query) return false;
        return query.split('&').some((pair) => {
            const eq = pair.indexOf('=');
            let value = eq === -1 ? pair : pair.slice(eq + 1);
            try { value = decodeURIComponent(value); } catch { /* keep raw */ }
            value = value.trim();
            if (!value) return false;
            return ['xxx', 'your-parameter', 'your_parameter'].includes(value.toLowerCase())
                || /^\[[A-Za-z0-9_ -]{3,}\]$/.test(value);
        });
    };

    const sourcePostbackFor = (source) => {
        if (!source || !source.postback_url || urlHasTemplatePlaceholders(source.postback_url)) {
            return null;
        }
        return {
            url: source.postback_url,
            method: 'GET',
            statuses: source.postback_statuses || 'lead,sale,rejected',
        };
    };

    const handleSourceChange = (sourceId) => {
        const source = sources.find(s => s.id == sourceId);
        setFormData(prev => {
            const next = {
                ...prev,
                source_id: sourceId,
                parameters: source ? sourceToParameters(source) : {}
            };
            const srcPb = sourcePostbackFor(source);
            if (srcPb && (!prev.postbacks || prev.postbacks.length === 0)) {
                next.postbacks = [srcPb];
            }
            return next;
        });
    };

    // Called after a source created from the editor's "+" button is saved:
    // refresh the list and select the new source with its parameters applied.
    const handleSourceCreated = async (saved, shouldClose = true) => {
        if (shouldClose) setShowSourceEditor(false);
        invalidateCache('traffic_sources');
        try {
            const res = await cachedGet('traffic_sources', {}, 300000);
            if (res.data.status === 'success') {
                setSources(res.data.data);
                const created = res.data.data.find(s => s.id == (saved?.id ?? -1));
                if (created) {
                    setFormData(prev => {
                        const next = {
                            ...prev,
                            source_id: String(created.id),
                            parameters: sourceToParameters(created)
                        };
                        const srcPb = sourcePostbackFor(created);
                        if (srcPb && (!prev.postbacks || prev.postbacks.length === 0)) {
                            next.postbacks = [srcPb];
                        }
                        return next;
                    });
                }
            }
        } catch (err) {
            console.error(err);
        }
    };

    // The campaign context every integration snippet is built from — the
    // Tracking tab's single source of truth is utils/integrationSnippets.js.
    const trackerUrl = window.location.origin;
    const snippetCtx = () => ({
        trackerUrl,
        campaign: {
            id: formData.id || campaignId || '',
            alias: formData.alias || '',
            token: formData.token || '',
            url: getCampaignUrl(),
        }
    });

    const copyIntegrationSnippet = async (text) => {
        let copied = false;
        if (navigator.clipboard && window.isSecureContext) {
            try { await navigator.clipboard.writeText(text); copied = true; } catch { copied = false; }
        }
        if (!copied) {
            try {
                const textarea = document.createElement('textarea');
                textarea.value = text;
                textarea.setAttribute('readonly', '');
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                document.body.appendChild(textarea);
                textarea.select();
                copied = document.execCommand('copy');
                document.body.removeChild(textarea);
            } catch { copied = false; }
        }
        if (!copied) alert(t('common.error'));
    };

    // Test-link copy: same clipboard fallback path, its own success tick so
    // the two copy buttons do not flash each other's checkmarks.
    const copyTestUrl = async () => {
        await copyIntegrationSnippet(getTestUrl());
        setTestCopySuccess(true);
        setTimeout(() => setTestCopySuccess(false), 1500);
    };

    // Copy URL to clipboard with fallback for non-secure contexts / older browsers
    const copyUrl = async () => {
        const url = getCampaignUrl();
        let copied = false;

        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(url);
                copied = true;
            } catch {
                copied = false;
            }
        }

        if (!copied) {
            try {
                const textarea = document.createElement('textarea');
                textarea.value = url;
                textarea.setAttribute('readonly', '');
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                textarea.style.pointerEvents = 'none';
                document.body.appendChild(textarea);
                textarea.focus();
                textarea.select();
                copied = document.execCommand('copy');
                document.body.removeChild(textarea);
            } catch {
                copied = false;
            }
        }

        if (copied) {
            setCopySuccess(true);
            setTimeout(() => setCopySuccess(false), 1500);
        } else {
            alert(t('common.error'));
        }
    };

    // Generate and copy the ad-network URL Parameters string (no leading ?)
    // for pasting into e.g. Meta Ads Manager. The list is the campaign's
    // traffic source parameters_json — param={{macro}} per row, in the
    // source's own order — falling back to the Facebook defaults while no
    // source is picked.
    const copyFacebookParams = async () => {
        const rows = parseSourceParamRows(activeSource);
        const activeRows = rows.length ? rows : DEFAULT_PARAM_ROWS;
        const fbParams = activeRows.map(r => `${r.param}=${r.macro}`);

        // Campaign-level custom parameters keep being appended; a custom key
        // wins over a source row with the same name (explicit beats template)
        // so the pasted string never carries a key twice.
        const customParams = Object.entries(formData.parameters || {})
            .filter(([, v]) => String(v ?? '').trim() !== '')
            .filter(([k]) => !activeRows.some(r => r.param === String(k).trim()))
            .map(([k, v]) => {
                const safeVal = encodeURIComponent(String(v).trim())
                    .replace(/%7B/gi, '{')
                    .replace(/%7D/gi, '}')
                    .replace(/%3A/gi, ':');
                return `${encodeURIComponent(k)}=${safeVal}`;
            });

        const paramString = [...fbParams, ...customParams].join('&');
        let copied = false;

        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(paramString);
                copied = true;
            } catch {
                copied = false;
            }
        }

        if (!copied) {
            try {
                const textarea = document.createElement('textarea');
                textarea.value = paramString;
                textarea.setAttribute('readonly', '');
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                document.body.appendChild(textarea);
                textarea.select();
                copied = document.execCommand('copy');
                document.body.removeChild(textarea);
            } catch {
                copied = false;
            }
        }

        if (copied) {
            setCopySuccess(true);
            setTimeout(() => setCopySuccess(false), 2000);
        } else {
            alert(t('common.error'));
        }
    };

    // Open the Click Log modal, optionally pre-filtered (the cloak diagnostics
    // panel passes route='safe' with its 24h window). Fetching belongs to
    // ClickLogModal, which is mounted only while open — so a fresh open is
    // always a fresh read of the log.
    const openClickLog = ({ route = 'all', hours = 0, streamId = 0, from = '', to = '' } = {}) => {
        setClickLogRequest({ route, hours, streamId, from, to });
    };

    useEffect(() => {
        const fetchDeps = async () => {
            try {
                // Cache dropdown data for 5 minutes - rarely changes
                const TTL = 300000;
                const [gRes, sRes, dRes, oRes, lRes, cRes] = await Promise.all([
                    cachedGet('campaign_groups', {}, TTL),
                    cachedGet('traffic_sources', {}, TTL),
                    cachedGet('domains', {}, TTL),
                    cachedGet('all_offers', {}, TTL),
                    cachedGet('landings_simple', {}, TTL), // Use optimized endpoint without heavy joins
                    cachedGet('campaigns', {}, TTL)
                ]);
                if (gRes.data.status === 'success') setGroups(gRes.data.data);
                if (sRes.data.status === 'success') setSources(sRes.data.data);
                if (dRes.data.status === 'success') setDomains(dRes.data.data);
                if (oRes.data.status === 'success') setAllOffers(oRes.data.data);
                if (lRes.data.status === 'success') setAllLandings(lRes.data.data);
                if (cRes.data.status === 'success') setAllCampaigns(cRes.data.data);
            } catch (err) {
                console.error(err);
            }
        };
        fetchDeps();

        if (campaignId) {
            setLoading(true);
            cachedGet('get_campaign', { id: campaignId })
                .then(res => {
                    if (res.data.status === 'success') {
                        const data = res.data.data;
                        const loaded = {
                            id: data.id,
                            name: data.name || '',
                            alias: data.alias || generateAlias(),
                            group_id: data.group_id || '',
                            source_id: data.source_id || '',
                            domain_id: data.domain_id || '',
                            domain_name: data.domain_name || '',
                            cost_model: data.cost_model || 'CPC',
                            cost_value: data.cost_value || 0,
                            cost_apply: Number(data.cost_apply ?? 1),
                            uniqueness_method: data.uniqueness_method || 'IP',
                            uniqueness_hours: data.uniqueness_hours || 24,
                            rotation_type: data.rotation_type || 'position',
                            token: data.token || '',
                            notes: data.notes || '',
                            catch_404_stream_id: data.catch_404_stream_id || '',
                            streams: (data.streams || []).map(s => ({
                                ...s,
                                // Persisted stream filters live in filters_json in DB; editor works with stream.filters array.
                                filters: (() => {
                                    try {
                                        if (Array.isArray(s.filters)) return s.filters;
                                        if (!s.filters_json) return [];
                                        const parsed = JSON.parse(s.filters_json);
                                        return Array.isArray(parsed) ? parsed : [];
                                    } catch {
                                        return [];
                                    }
                                })(),
                                schema_custom: parseStreamSchemaCustom(s)
                            })),
                            postbacks: data.postbacks || [],
                            parameters: data.parameters || {},
                            challenge_type: data.challenge_type || 'none',
                            challenge_custom_code: data.challenge_custom_code || '',
                            popup_mode: data.popup_mode === 'on' ? 'on' : 'off',
                            popup_config: (() => {
                                try {
                                    const pc = data.popup_config ? JSON.parse(data.popup_config) : null;
                                    return pc && typeof pc === 'object' ? pc : null;
                                } catch { return null; }
                            })(),
                            social_preview: {
                                enabled: !!data.preview_enabled,
                                ack: !!data.preview_ack_at,
                                title: data.preview_title || '',
                                description: data.preview_description || '',
                                image: data.preview_image || ''
                            },
                            test_signature: data.test_signature || ''
                        };
                        setFormData(loaded);
                        // The loaded campaign is the clean baseline for the dirty check.
                        baselineRef.current = JSON.stringify(loaded);
                    }
                })
                .finally(() => setLoading(false));
        } else {
            // New campaign: the template the form starts from is the baseline.
            // (Deps stay [campaignId] on purpose: tracking formData here would
            // reset the baseline on every keystroke and break dirty tracking.)
            baselineRef.current = JSON.stringify(formData);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [campaignId, aiRefresh]);

    // Prefill URL parameters from the campaign's traffic source when the editor
    // opens on a campaign that never had any (saved before parameters persisted).
    // Only fires while the map is empty, so manual edits are never overwritten.
    useEffect(() => {
        if (!formData.source_id || !sources.length) return;
        if (formData.parameters && Object.keys(formData.parameters).length > 0) return;
        const source = sources.find(s => s.id == formData.source_id);
        if (!source) return;
        const prefilled = sourceToParameters(source);
        if (Object.keys(prefilled).length === 0) return;
        setFormData(prev => {
            const next = { ...prev, parameters: prefilled };
            // Prefill is normalization rather than a user edit — count it as clean.
            baselineRef.current = JSON.stringify(next);
            return next;
        });
    }, [sources, formData.source_id]);

    // Cost Sync (campaign's Integrations tab): the spend connections that can
    // feed this campaign + whether its clicks carry the IDs they match on.
    useEffect(() => {
        if (!activeCampaignId) return;
        axios.get('/api.php?action=aggregator_connections')
            .then(res => {
                if (res.data.status === 'success') {
                    setCostConns((res.data.data || []).filter(c => ['facebook', 'google_ads', 'tiktok', ...PUSH_COST_ENGINES].includes(c.engine)));
                }
            })
            .catch(() => {});
        cachedGet('campaign_cost_match', { campaign_id: activeCampaignId }, 60000)
            .then(({ data }) => { if (data.status === 'success') setCostMatch(data.data); })
            .catch(() => {});
    }, [activeCampaignId]);

    // Fetch geo targeting readiness for Phase 0 cloak warnings
    useEffect(() => {
        axios.get('/api.php?action=global_settings')
            .then(res => {
                if (res.data.status === 'success' && res.data.data?.geo_targeting_ready) {
                    setGeoTargetingReady(res.data.data.geo_targeting_ready);
                }
            })
            .catch(() => {});
    }, []);

    // W2: Fetch cloak diagnostics summary when campaign changes
    useEffect(() => {
        if (!activeCampaignId) {
            setCloakSummary(null);
            return;
        }
        setCloakSummaryLoading(true);
        axios.get('/api.php?action=cloak_summary', {
            params: {
                campaign_id: activeCampaignId,
                from: cloakRange.from,
                to: cloakRange.to,
                // api.php validates this against DateTimeZone::listIdentifiers()
                // and feeds $dbTzOffset before any query runs, so changing it
                // moves the counts rather than only the label.
                timezone: reportTimezone
            }
        })
            .then(res => {
                if (res.data.status === 'success') {
                    setCloakSummary(res.data.data);
                } else {
                    setCloakSummary(null);
                }
                setCloakSummaryLoading(false);
            })
            .catch(() => {
                setCloakSummary(null);
                setCloakSummaryLoading(false);
            });
    }, [activeCampaignId, cloakRange.from, cloakRange.to, reportTimezone]);

    // Rotation optimiser status: cost availability + recent weight decisions,
    // fresh on every editor open (the cron keeps writing while it's closed).
    useEffect(() => {
        if (!activeCampaignId) {
            setRotationStatus(null);
            return;
        }
        cachedGet('rotation_status', { campaign_id: activeCampaignId, _: Date.now() }, 0)
            .then(({ data }) => {
                if (data.status === 'success') setRotationStatus(data.data);
                else setRotationStatus(null);
            })
            .catch(() => setRotationStatus(null));
    }, [activeCampaignId]);

    // Manual 7-day spend pull for one connection — the same action the
    // Integrations page's "Update spend" button runs.
    const syncCostConnection = async (connId) => {
        setSyncingConnId(connId);
        setSyncResult(null);
        try {
            const dateFrom = daysAgoDate(6);
            const dateTo = todayDate();
            const res = await axios.post('/api.php?action=aggregator_sync', { connection_id: connId, date_from: dateFrom, date_to: dateTo });
            if (res.data.status === 'success') {
                const d = res.data.data || {};
                setSyncResult(`✓ ${t('costSync.synced', 'Synced')}: fetched ${d.fetched ?? 0}, matched ${d.matched ?? 0}, new ${d.new ?? 0}`);
                invalidateCache('campaign_cost_match');
                cachedGet('campaign_cost_match', { campaign_id: activeCampaignId }, 60000)
                    .then(({ data }) => { if (data.status === 'success') setCostMatch(data.data); })
                    .catch(() => {});
            } else {
                setSyncResult(`⚠ ${res.data.message || t('common.error')}`);
            }
        } catch (err) {
            setSyncResult(`⚠ ${(err?.message ? String(err.message) : t('common.networkError'))}`);
        } finally {
            setSyncingConnId(null);
        }
    };

    const handleSaveCostConnection = async (e) => {
        if (e && e.preventDefault) e.preventDefault();
        setSavingCostConn(true);
        try {
            const res = await axios.post('/api.php?action=save_aggregator_connection', costConnForm);
            if (res.data.status === 'success') {
                setShowAddCostConnModal(false);
                setCostConnForm({ engine: 'facebook', name: '', account_id: '', access_token: '', proxy_url: '' });
                const cRes = await axios.get('/api.php?action=aggregator_connections');
                if (cRes.data.status === 'success') {
                    setCostConns((cRes.data.data || []).filter(c => ['facebook', 'google_ads', 'tiktok', ...PUSH_COST_ENGINES].includes(c.engine)));
                }
            } else {
                alert(res.data.message || 'Error saving cost connection');
            }
        } catch {
            alert('Error saving cost connection');
        } finally {
            setSavingCostConn(false);
        }
    };

    const fetchPixels = async () => {
        if (!activeCampaignId) return;
        try {
            const { data } = await cachedGet('campaign_pixels', { campaign_id: activeCampaignId });
            if (data.status === 'success') setPixels(data.data || []);
        } catch (err) { console.error(err); }
    };

    useEffect(() => { if (activeCampaignId) fetchPixels(); }, [activeCampaignId]);

    useEffect(() => {
        cachedGet('pixel_profiles_list', {}, 60000)
            .then(({ data }) => { if (data.status === 'success') setPixelProfiles(data.data || []); })
            .catch(() => setPixelProfiles([]));
    }, []);

    const groupedPixelProfiles = useMemo(() => pixelProfiles.reduce((groups, profile) => {
        const niche = profile.niche || 'General';
        if (!groups[niche]) groups[niche] = [];
        groups[niche].push(profile);
        return groups;
    }, {}), [pixelProfiles]);

    const selectedPixelProfileId = pixels.find(pixel => pixel.pixel_profile_id)?.pixel_profile_id || '';

    const handleSelectPixelProfile = async (profileId) => {
        if (!activeCampaignId || pixelProfileAttaching) return;
        setPixelProfileAttaching(true);
        setPixelProfileMessage(null);
        try {
            const { data } = await cachedPost('attach_pixel_profile', {
                campaign_id: activeCampaignId,
                pixel_profile_id: profileId || null,
            });
            if (data.status === 'success') {
                setPixelProfileMessage({ type: 'success', text: profileId ? t('pixelVault.attached') : t('pixelVault.detached') });
                await fetchPixels();
            } else {
                setPixelProfileMessage({ type: 'error', text: data.message || t('common.error') });
            }
        } catch (err) {
            setPixelProfileMessage({ type: 'error', text: err.response?.data?.message || err.message });
        } finally {
            setPixelProfileAttaching(false);
        }
    };

    // Status→event map and the Meta event list come from the backend so the two
    // cannot drift: FacebookConversions.php is the single source of truth.
    useEffect(() => {
        cachedGet('facebook_capi_meta')
            .then(({ data }) => { if (data.status === 'success') setCapiMeta(data.data); })
            .catch(() => { /* mapping UI falls back to the defaults below */ });
    }, []);

    const openPixelForEdit = (px) => {
        let mapping = {};
        if (px.mapping_json) {
            try { mapping = JSON.parse(px.mapping_json) || {}; } catch { mapping = {}; }
        }
        setPixelForm({
            id: px.id,
            type: px.type,
            pixel_id: px.pixel_id || '',
            token: px.token || '',
            events: px.events || 'PageView,Lead',
            is_active: px.is_active ? 1 : 0,
            mapping,
            event_source_url: px.event_source_url || '',
            test_event_code: px.test_event_code || '',
            proxy_url: px.proxy_url || '',
            connection_id: px.connection_id ? String(px.connection_id) : '',
        });
        setCapiTest(null);
        setEditingPixel(px.id);
    };

    const loadGadsActions = async (connectionId) => {
        if (!connectionId) {
            setGadsActions({ loading: false, error: '', list: [], statuses: [], connectionId: '' });
            return;
        }
        setGadsActions(prev => ({ ...prev, loading: true, error: '', connectionId }));
        try {
            const { data } = await axios.get('/api.php', { params: { action: 'google_ads_conversion_actions', connection_id: connectionId } });
            if (data.status === 'success') {
                setGadsActions({ loading: false, error: '', list: data.data?.actions || [], statuses: data.data?.statuses || [], connectionId });
            } else {
                setGadsActions({ loading: false, error: data.message || 'Error', list: [], statuses: [], connectionId });
            }
        } catch (err) {
            setGadsActions({ loading: false, error: String(err?.message || err), list: [], statuses: [], connectionId });
        }
    };

    useEffect(() => {
        if (editingPixel && pixelForm.type === 'google_ads' && pixelForm.connection_id && pixelForm.connection_id !== gadsActions.connectionId) {
            loadGadsActions(pixelForm.connection_id);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [editingPixel, pixelForm.type, pixelForm.connection_id]);

    const sendGadsTest = async () => {
        setCapiTesting(true);
        setCapiTest(null);
        try {
            const { data } = await cachedPost('google_ads_conversion_test', {
                campaign_id: activeCampaignId,
                connection_id: pixelForm.connection_id,
                mapping: pixelForm.mapping || {},
                proxy_url: pixelForm.proxy_url,
            });
            const okMessages = {
                ok: t('pixels.gadsTestOkNoClick'),
                ok_real_click: t('pixels.gadsTestOk'),
                ok_no_click: t('pixels.gadsTestOkNoClick'),
                ok_click_pending: t('pixels.gadsTestPending'),
            };
            const ok = data.status === 'success';
            setCapiTest({ ok, message: ok ? (okMessages[data.code] || data.message) : data.message, usedRealClick: true });
        } catch (err) {
            setCapiTest({ ok: false, message: String(err?.message || err) });
        } finally {
            setCapiTesting(false);
        }
    };

    const sendCapiTest = async () => {
        setCapiTesting(true);
        setCapiTest(null);
        try {
            const { data } = await cachedPost('facebook_capi_test', {
                id: pixelForm.id,
                campaign_id: activeCampaignId,
                pixel_id: pixelForm.pixel_id,
                token: pixelForm.token,
                test_event_code: pixelForm.test_event_code,
                proxy_url: pixelForm.proxy_url,
                event_source_url: pixelForm.event_source_url,
                event_name: 'Lead',
            });
            setCapiTest({ ok: data.status === 'success', message: data.message, usedRealClick: data.data?.used_real_click });
        } catch (err) {
            setCapiTest({ ok: false, message: String(err?.message || err) });
        } finally {
            setCapiTesting(false);
        }
    };

    const handleSave = async () => {
        if (loading || saveSuccess) return;
        if (!formData.name || !formData.alias) {
            alert(t('editor.fillNameAndAlias'));
            return;
        }
        try {
            setLoading(true);
            // Token is managed server-side / via a dedicated action.
            // Do not send it from the editor by default to avoid accidental wipes during edits/migrations.
            const payload = { ...formData };
            delete payload.token;
            // Server-computed (HMAC of the postback_key) — never sent back.
            delete payload.test_signature;
            const res = await cachedPost('save_campaign', payload);
            if (res.data.status === 'success') {
                const saved = res.data.data || {};
                // Adopt the IDs the server gave the streams: without them a
                // second save from the same open editor would treat new streams
                // as new again and re-mint their IDs.
                const savedStreamIds = Array.isArray(saved.stream_ids) ? saved.stream_ids : null;
                const nextFormData = {
                    ...formData,
                    streams: savedStreamIds && savedStreamIds.length === formData.streams.length
                        ? formData.streams.map((st, i) => ({ ...st, id: savedStreamIds[i] }))
                        : formData.streams,
                    id: saved.id || formData.id || campaignId,
                    token: saved.token || formData.token,
                    rotation_type: saved.rotation_type || formData.rotation_type,
                    // The alias may have changed in this save — the signature
                    // covers it, so adopt the fresh one.
                    test_signature: saved.test_signature || formData.test_signature
                };
                // Diff against what was saved before (existing campaigns only:
                // a brand-new campaign has no "before").
                try {
                    const prevSaved = baselineRef.current ? JSON.parse(baselineRef.current) : null;
                    if (prevSaved && (prevSaved.id || campaignId)) {
                        const offerName = (id) => allOffers.find(o => String(o.id) === String(id))?.name || `#${id}`;
                        const landingName = (id) => allLandings.find(l => String(l.id) === String(id))?.name || `#${id}`;
                        const diffs = diffCampaignForm(prevSaved, nextFormData, { offerName, landingName, t });
                        if (diffs.length) setChangeSuggestion({ campaignId: nextFormData.id, items: diffs.map(d => ({ ...d, on: true })) });
                    }
                } catch { /* a baseline that does not parse: no suggestion */ }
                setFormData(nextFormData);
                setStreamStatsTick(x => x + 1);
                baselineRef.current = JSON.stringify(nextFormData);
                setIsDirty(false);
                // A green "Saved!" flash, and the editor stays open: the operator
                // closes it when done (the same choreography in every editor).
                setSaveSuccess(true);
                setTimeout(() => setSaveSuccess(false), 1000);
            } else {
                alert(`${t('common.error')}: ${res.data.message}`);
            }
        } catch (err) {
            alert((err?.message ? String(err.message) : t('common.networkError')));
        } finally {
            setLoading(false);
        }
    };

    const [tokenCopySuccess, setTokenCopySuccess] = useState(false);
    const [tokenBusy, setTokenBusy] = useState(false);

    const copyToken = async () => {
        const val = (formData.token || '').trim();
        if (!val) return;
        let copied = false;

        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(val);
                copied = true;
            } catch {
                copied = false;
            }
        }

        if (!copied) {
            try {
                const textarea = document.createElement('textarea');
                textarea.value = val;
                textarea.setAttribute('readonly', '');
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                textarea.style.pointerEvents = 'none';
                document.body.appendChild(textarea);
                textarea.focus();
                textarea.select();
                copied = document.execCommand('copy');
                document.body.removeChild(textarea);
            } catch {
                copied = false;
            }
        }

        if (copied) {
            setTokenCopySuccess(true);
            setTimeout(() => setTokenCopySuccess(false), 1500);
        } else {
            alert(t('common.error'));
        }
    };

    const regenerateToken = async () => {
        const id = activeCampaignId;
        if (!id) return;
        if (!window.confirm(t('editor.regenerateTokenConfirm'))) return;
        try {
            setTokenBusy(true);
            const res = await cachedPost('regenerate_campaign_token', { campaign_id: id });
            if (res.data.status === 'success') {
                const token = res.data.data?.token || '';
                // The token is persisted by its own endpoint right away, so the
                // local refresh must not count as an unsaved edit.
                baselineRef.current = JSON.stringify({ ...formData, token });
                setFormData(prev => ({ ...prev, token }));
            } else {
                alert(`${t('common.error')}: ${res.data.message || 'Unknown error'}`);
            }
        } catch (e) {
            alert((e?.message ? String(e.message) : t('common.networkError')));
        } finally {
            setTokenBusy(false);
        }
    };

    const clearStats = async () => {
        if (!activeCampaignId) return;
        if (!window.confirm(t('campaigns.clearStatsWarning'))) return;
        try {
            const res = await cachedPost('clear_campaign_stats', { campaign_id: activeCampaignId });
            if (res.data.status === 'success') {
                alert(t('editor.saved'));
                setShowClearModal(false);
                closeEditor(true);
            }
        } catch {
            alert(t('common.clearError'));
        }
    };

    const loadConversionLogs = () => {
        setShowReportsMenu(false);
        setShowConversionsLog(true);
    };

    const openTrafficSimulation = () => {
        setShowReportsMenu(false);
        setShowTrafficSimModal(true);
        setTrafficSimResult(null);
    };

    const runTrafficSimulation = async () => {
        if (!activeCampaignId) return;
        setTrafficSimLoading(true);
        setTrafficSimResult(null);
        try {
            const res = await cachedPost('simulate_traffic', {
                campaign_id: activeCampaignId,
                ...trafficSimForm
            });
            setTrafficSimResult(res.data);
        } catch (e) {
            setTrafficSimResult({ status: 'error', message: (e?.message ? String(e.message) : t('common.networkError')) });
        } finally {
            setTrafficSimLoading(false);
        }
    };

    // Stream management
    // "Stream 3", not a third "New stream": identical names made the report's
    // Stream grouping unreadable (every row looked the same).
    const nextStreamName = () => {
        const taken = new Set(formData.streams.map(s => (s.name || '').trim()));
        let n = formData.streams.length + 1;
        while (taken.has(t('editor.streamDefaultName', { n }))) n += 1;
        return t('editor.streamDefaultName', { n });
    };

    const addStream = (type) => {
        const newStream = {
            id: "temp_" + Date.now(),
            type: type,
            name: nextStreamName(),
            position: formData.streams.length + 1,
            is_active: 1,
            collect_clicks: 1,
            schema_type: 'redirect',
            offer_id: 0,
            action_payload: '',
            filters: [],
            // An intercepting stream is a catch-list (bots, moderators, IPs,
            // referrers…): one hit is enough, so it starts with OR. Users
            // coming from Keitaro set "Relation: OR" there and kept getting
            // AND here, which caught nobody. Other streams keep AND; streams
            // already saved are untouched.
            filters_logic: type === 'intercepting' ? 'or' : 'and',
            schema_custom: { landings: [], offers: [] },
            // "After the click" is the honest default: offer_id (and offer_at)
            // land on the click only when the visitor actually leaves through
            // the offer link, so LP clicks / LP CTR / real transitions measure
            // the CTA, not the landing view. Streams saved without the field
            // keep the legacy "before" behavior on the backend.
            offer_selection: 'after'
        };
        setFormData(prev => ({ ...prev, streams: [...prev.streams, newStream] }));
    };

    const updateStream = (index, field, value) => {
        const s = [...formData.streams];
        s[index][field] = value;
        setFormData({ ...formData, streams: s });
    };

    const removeStream = (index) => {
        const s = [...formData.streams];
        s.splice(index, 1);
        setFormData({ ...formData, streams: s });
    };

    const duplicateStream = (index) => {
        const sourceStream = formData.streams[index];
        const newStream = JSON.parse(JSON.stringify(sourceStream));
        newStream.id = "temp_" + Date.now();
        newStream.name = `${sourceStream.name} (${t('editor.copy')})`;

        const s = [...formData.streams];
        s.splice(index + 1, 0, newStream);

        // Re-calculate positions
        s.forEach((stream, i) => { stream.position = i + 1; });
        setFormData({ ...formData, streams: s });
    };

    const moveStreamUp = (index) => {
        if (index === 0) return;
        const s = [...formData.streams];
        const temp = s[index - 1];
        s[index - 1] = s[index];
        s[index] = temp;
        // Re-calculate positions
        s.forEach((stream, i) => { stream.position = i + 1; });
        setFormData({ ...formData, streams: s });
    };

    const moveStreamDown = (index) => {
        if (index === formData.streams.length - 1) return;
        const s = [...formData.streams];
        const temp = s[index + 1];
        s[index + 1] = s[index];
        s[index] = temp;
        // Re-calculate positions
        s.forEach((stream, i) => { stream.position = i + 1; });
        setFormData({ ...formData, streams: s });
    };

    // Postback management
    const [pbTestWord, setPbTestWord] = useState('approved');
    const [pbTestLoading, setPbTestLoading] = useState(false);
    const [pbBackfillLoading, setPbBackfillLoading] = useState(false);
    const [pbBackfillResult, setPbBackfillResult] = useState(null);
    const [pbBackfillError, setPbBackfillError] = useState(null);
    const [pbTestResult, setPbTestResult] = useState(null);
    const [pbTestError, setPbTestError] = useState(null);

    // One-click fool-proof probe of the whole incoming pipeline: fires a real
    // postback at this server with a throwaway click, reports the status
    // mapping, S2S enqueue, a probe delivery and worker health.
    const runPostbackTest = async () => {
        const campaignIdForTest = formData.id || campaignId;
        if (!campaignIdForTest) return;
        setPbTestLoading(true);
        setPbTestError(null);
        setPbTestResult(null);
        try {
            const res = await axios.post('/api.php?action=postback_test', {
                campaign_id: campaignIdForTest,
                status: (pbTestWord || 'approved').trim(),
            });
            if (res.data?.status === 'success') {
                setPbTestResult(res.data.data);
            } else {
                setPbTestError(res.data?.message || t('common.error'));
            }
        } catch (e) {
            setPbTestError(e.response?.data?.message || e.message);
        } finally {
            setPbTestLoading(false);
        }
    };

    // Repair for the v1.5.11 filter break: conversions recorded while a
    // pre-1.5.11 statuses filter silently stopped matching never queued an
    // outbound row. Re-enqueues the missed window — admin-triggered, idempotent.
    const runPostbackBackfill = async () => {
        const campaignIdForBackfill = formData.id || campaignId;
        if (!campaignIdForBackfill) return;
        setPbBackfillLoading(true);
        setPbBackfillError(null);
        setPbBackfillResult(null);
        try {
            const res = await axios.post('/api.php?action=postback_backfill', {
                campaign_id: campaignIdForBackfill,
                hours: 72,
            });
            if (res.data?.status === 'success') {
                setPbBackfillResult(res.data.data);
            } else {
                setPbBackfillError(res.data?.message || t('common.error'));
            }
        } catch (e) {
            setPbBackfillError(e.response?.data?.message || e.message);
        } finally {
            setPbBackfillLoading(false);
        }
    };

    const addPostback = () => {
        setFormData({
            ...formData,
            postbacks: [...formData.postbacks, { url: '', method: 'GET', statuses: 'lead,sale,rejected' }]
        });
    };
    const updatePostback = (index, field, value) => {
        const p = [...formData.postbacks];
        p[index][field] = value;
        setFormData({ ...formData, postbacks: p });
    };
    const removePostback = (index) => {
        const p = [...formData.postbacks];
        p.splice(index, 1);
        setFormData({ ...formData, postbacks: p });
    };

    // Weighted rotation: total weight across active regular streams and a
    // one-click even split (floor(100/N) + remainder on the first stream).
    const totalStreamWeight = useMemo(() => {
        return (formData.streams || [])
            .filter(s => s.type === 'regular' && (s.is_active ?? 1))
            .reduce((sum, s) => sum + (parseInt(s.weight, 10) || 0), 0);
    }, [formData.streams]);

    const handleEqualizeStreamWeights = () => {
        const activeCount = (formData.streams || []).filter(s => s.type === 'regular' && (s.is_active ?? 1)).length;
        if (!activeCount) return;
        const base = Math.floor(100 / activeCount);
        const remainder = 100 - base * activeCount;
        let seen = 0;
        setFormData({
            ...formData,
            streams: formData.streams.map(s => {
                if (s.type !== 'regular' || !(s.is_active ?? 1)) return s;
                const w = base + (seen === 0 ? remainder : 0);
                seen += 1;
                return { ...s, weight: w };
            })
        });
    };

    // Mirrors selectWeightedItem()'s filter in index.php/click.php/click_api.php
    // exactly: state 'disabled' OR 'paused' is out, and so is is_active
    // false/0/'0'. If this drifts from the router, the on-screen shares stop
    // matching the traffic split.
    const isSchemaItemEnabled = (it) => {
        if (it?.state === 'disabled' || it?.state === 'paused') return false;
        const a = it?.is_active;
        if (a === false || a === 0 || a === '0') return false;
        return true;
    };

    const schemaEnabledWeight = (list) =>
        (list || []).filter(isSchemaItemEnabled).reduce((sum, it) => sum + (parseInt(it.weight, 10) || 0), 0);

    // ——— Rotation auto-optimisation ————————————————————————————
    // Settings live inside schema_custom.auto[list] and persist with the
    // campaign; the cron (rotation_optimiser_cron.php) rewrites the weights
    // while enabled. While Auto is on the weights belong to the cron: inputs
    // go read-only and Split Evenly is disabled.
    // needsCost mirrors the backend's orbitraRotationMetricNeedsCost(): only
    // ROI (profit ÷ spend) requires cost; EPC/EPV are revenue-per-click.
    const ROTATION_METRICS = [
        { id: 'sales', label: t('rotationAuto.metricSales') },
        { id: 'cr', label: t('rotationAuto.metricCr') },
        { id: 'epv_confirmed', label: t('rotationAuto.metricEpv') },
        { id: 'epc_confirmed', label: t('rotationAuto.metricEpc') },
        { id: 'roi_confirmed', label: t('rotationAuto.metricRoi'), needsCost: true },
    ];
    const ROTATION_DEFAULTS = { metric: 'epv_confirmed', min_sample: 3, lookback_days: 7, floor_pct: 5, cap_pct: 70, interval_min: 60 };

    const genRotationKey = () => `rot_${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`;
    const getAutoCfg = (stream, type) => (stream?.schema_custom?.auto?.[type]) || {};
    const isAutoRotationOn = (stream, type) => !!getAutoCfg(stream, type).enabled;

    const setAutoCfg = (streamIdx, type, patch) => {
        setFormData(prev => {
            const s = prev.streams[streamIdx];
            if (!s) return prev;
            const sc = { ...(s.schema_custom || {}) };
            const auto = { ...(sc.auto || {}) };
            auto[type] = { ...ROTATION_DEFAULTS, ...(auto[type] || {}), ...patch };
            sc.auto = auto;
            const streams = [...prev.streams];
            streams[streamIdx] = { ...s, schema_custom: sc };
            return { ...prev, streams };
        });
    };

    // Toggling on mints the rotation key the audit history hangs on; toggling
    // off just freezes the weights where they are (the key survives, so a
    // later re-enable continues the same decision trail).
    const toggleAutoRotation = (streamIdx, type, on) => {
        const stream = formData.streams[streamIdx];
        if (on && !getAutoCfg(stream, type).key) {
            // First enable: Telegram reports on by default, so a buyer sees
            // the optimiser working without digging into the stream card.
            setAutoCfg(streamIdx, type, { key: genRotationKey(), notify_tg: true });
        }
        setAutoCfg(streamIdx, type, { enabled: on });
    };

    // Compact Auto switch + Conditions opener, shared by every per-stream
    // Landings/Offers list header (landing_offer, cloak money page, redirect).
    const renderSchemaAutoControls = (streamIdx, type, list) => {
        const stream = formData.streams[streamIdx];
        const on = isAutoRotationOn(stream, type);
        const enabledCount = (list || []).filter(isSchemaItemEnabled).length;
        // Auto needs at least two enabled items to ever do anything; allow
        // switching OFF regardless.
        const canToggle = on || enabledCount >= 2;
        return (
            <div className="flex items-center gap-1.5">
                <button
                    type="button"
                    disabled={!canToggle}
                    onClick={() => toggleAutoRotation(streamIdx, type, !on)}
                    className="relative inline-flex h-4 w-7 flex-shrink-0 items-center rounded-full transition-colors"
                    style={{
                        background: on ? 'var(--color-primary)' : 'var(--color-border)',
                        cursor: canToggle ? 'pointer' : 'not-allowed',
                        opacity: canToggle ? 1 : 0.5
                    }}
                    title={on ? t('rotationAuto.toggleOnHint') : t('rotationAuto.toggleOffHint')}
                >
                    <span
                        className="inline-block h-3 w-3 transform rounded-full bg-white transition-transform"
                        style={{ transform: on ? 'translateX(14px)' : 'translateX(2px)' }}
                    />
                </button>
                <span
                    className="text-[11px] font-bold uppercase tracking-wide whitespace-nowrap"
                    style={{ color: on ? 'var(--color-primary)' : 'var(--color-text-muted)' }}
                >
                    {t('rotationAuto.auto')}
                </span>
                {on && (
                    <div className="relative">
                        <button
                            type="button"
                            onClick={() => setAutoPopover(prev => (prev && prev.streamIdx === streamIdx && prev.type === type ? null : { streamIdx, type }))}
                            className="text-[11px] px-2 py-0.5 rounded-lg border font-semibold flex items-center gap-1 transition-colors"
                            style={{
                                backgroundColor: autoPopover && autoPopover.streamIdx === streamIdx && autoPopover.type === type ? 'var(--color-primary-light)' : 'var(--color-bg-card)',
                                borderColor: 'var(--color-border)',
                                color: 'var(--color-primary)'
                            }}
                        >
                            <SlidersHorizontal className="w-3 h-3" />
                            {t('rotationAuto.conditions')}
                        </button>
                        {autoPopover && autoPopover.streamIdx === streamIdx && autoPopover.type === type && renderAutoConditionsPopover(streamIdx, type, list)}
                    </div>
                )}
            </div>
        );
    };

    // Conditions popover: metric + thresholds. Cost-dependent metrics are
    // disabled with the reason right there when the campaign has no cost.
    // Field labels are buyer sentences with the input inline ("Never send
    // less than [5] %"), one hint under each field, and a live example line
    // that recomputes from the current settings and THIS list on every edit.
    const renderAutoConditionsPopover = (streamIdx, type, list) => {
        const stream = formData.streams[streamIdx];
        const cfg = { ...ROTATION_DEFAULTS, ...getAutoCfg(stream, type) };
        const costAvailable = rotationStatus ? !!rotationStatus.cost_available : true;

        // Live example: equal share over the ENABLED items of this list, and
        // the hourly drift budget (20pp is per optimiser RUN; the cron runs
        // every interval_min, so the hourly budget scales with it).
        const enabledCount = (list || []).filter(isSchemaItemEnabled).length;
        const equalShare = enabledCount > 0 ? 100 / enabledCount : 0;
        // Bare number: the % (and its locale spacing) lives in the templates.
        const shareTxt = enabledCount > 0
            ? (Number.isInteger(equalShare) ? `${equalShare}` : `${Math.floor(equalShare)}-${Math.ceil(equalShare)}`)
            : '';
        const movePerHour = Math.round(ROTATION_MAX_MOVE_PP * 60 / (cfg.interval_min || 60) * 10) / 10;
        const itemOne = t(type === 'offers' ? 'rotationAuto.itemOfferOne' : 'rotationAuto.itemLandingOne');
        const cap1 = (s) => s.charAt(0).toUpperCase() + s.slice(1);
        const example = enabledCount >= 2 ? [
            fillTpl(t('rotationAuto.exampleShare'), {
                count: enabledCount,
                items: rotationPlural(language, enabledCount, t(type === 'offers' ? 'rotationAuto.itemOfferForms' : 'rotationAuto.itemLandingForms')),
                share: shareTxt,
            }),
            fillTpl(t('rotationAuto.exampleNeeds'), {
                item: itemOne,
                Item: cap1(itemOne),
                min: cfg.min_sample,
                sales: rotationPlural(language, cfg.min_sample, t('rotationAuto.salesForms')),
                days: cfg.lookback_days,
                daysWord: rotationPlural(language, cfg.lookback_days, t('rotationAuto.daysForms')),
            }),
            fillTpl(t('rotationAuto.exampleBounds'), {
                floor: cfg.floor_pct,
                cap: cfg.cap_pct,
                move: movePerHour,
                points: rotationPlural(language, movePerHour, t('rotationAuto.pointsForms')),
            }),
        ].join(' ') : t('rotationAuto.exampleFew');

        const hintEl = (key) => (
            <span className="text-[10.5px] leading-snug" style={{ color: 'var(--color-text-muted)' }}>{t(key)}</span>
        );
        const numInput = (field, lo, hi, cls) => (
            <input
                type="number"
                min={lo}
                max={hi}
                value={cfg[field]}
                onChange={e => {
                    const v = Math.max(lo, Math.min(hi, parseInt(e.target.value, 10) || lo));
                    setAutoCfg(streamIdx, type, { [field]: v });
                }}
                className={cls || 'w-full rounded-lg px-2 py-1 text-xs'}
                style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)', color: 'var(--color-text-primary)' }}
            />
        );
        // Sentence label with the number inline: "Look at the last [7] days".
        // The unit word pluralises with the value (day/days, Tag/Tagen…).
        const sentenceField = (field, prefixKey, suffix, lo, hi, hintKey) => (
            <div key={field} className="flex flex-col gap-1">
                <label className="flex flex-wrap items-center gap-1.5 text-[11px] font-semibold" style={{ color: 'var(--color-text-muted)' }}>
                    <span>{t(prefixKey)}</span>
                    {numInput(field, lo, hi, 'w-14 text-center px-1.5 py-1 text-xs rounded-lg')}
                    <span>{suffix}</span>
                </label>
                {hintEl(hintKey)}
            </div>
        );
        return (
            <>
                <div className="fixed inset-0 z-40" onClick={() => setAutoPopover(null)} />
                {/* Below lg the popover is a bottom sheet: a 320px panel
                    anchored right-0 to a button near the screen edge hangs off
                    the left side and half its text is unreachable. The fixed
                    backdrop above already provides the tap-outside exit. */}
                <div
                    className="fixed inset-x-0 bottom-0 rounded-t-2xl shadow-lg p-3.5 space-y-3 z-50 text-left lg:absolute lg:inset-x-auto lg:bottom-auto lg:right-0 lg:top-full lg:mt-1.5 lg:w-80 lg:rounded-2xl"
                    style={{
                        backgroundColor: 'var(--color-bg-card)',
                        border: '1px solid var(--color-border)',
                        // dvh, not vh: iOS Safari's collapsing toolbar puts a
                        // vh footer underneath it. Safe-area keeps the foot
                        // clear of the home indicator (viewport-fit=cover).
                        maxHeight: 'min(85dvh, 640px)',
                        overflowY: 'auto',
                        paddingBottom: 'calc(14px + env(safe-area-inset-bottom))'
                    }}
                    onClick={e => e.stopPropagation()}
                >
                    <div className="text-xs font-bold uppercase tracking-wider" style={{ color: 'var(--color-text-primary)' }}>
                        {t('rotationAuto.conditionsTitle', 'Optimisation conditions')}
                    </div>
                    <label className="flex flex-col gap-1">
                        <span className="text-[11px] font-semibold" style={{ color: 'var(--color-text-muted)' }}>{t('rotationAuto.metricLabel')}</span>
                        <select
                            value={cfg.metric}
                            onChange={e => setAutoCfg(streamIdx, type, { metric: e.target.value })}
                            className="form-select text-xs"
                        >
                            {ROTATION_METRICS.map(m => {
                                const blocked = m.needsCost && !costAvailable;
                                return (
                                    <option key={m.id} value={m.id} disabled={blocked}>
                                        {m.label}{blocked ? ` — ${t('rotationAuto.needsCost')}` : ''}
                                    </option>
                                );
                            })}
                        </select>
                        {!costAvailable && (
                            <span className="text-[10.5px] leading-snug" style={{ color: 'var(--color-warning, #f59e0b)' }}>
                                {t('rotationAuto.needsCostHint')}
                            </span>
                        )}
                    </label>
                    <div className="space-y-2.5">
                        {/* min_sample keeps the stacked shape — its label is a full sentence. */}
                        <div className="flex flex-col gap-1">
                            <label className="flex flex-col gap-1 text-[11px] font-semibold" style={{ color: 'var(--color-text-muted)' }}>
                                <span>{t('rotationAuto.minSampleLabel')}</span>
                                {numInput('min_sample', 1, 10000)}
                            </label>
                            {hintEl('rotationAuto.minSampleHint')}
                        </div>
                        {sentenceField('lookback_days', 'rotationAuto.lookbackPrefix', rotationPlural(language, cfg.lookback_days, t('rotationAuto.lookbackUnitForms')), 1, 90, 'rotationAuto.lookbackHint')}
                        {/* floor_pct deliberately has no field: the default from
                            ROTATION_DEFAULTS (spread first by setAutoCfg) is what
                            every config needs, so the saved value is unchanged and
                            the cron's floor_pct >= cap_pct guard still holds. */}
                        {sentenceField('cap_pct', 'rotationAuto.capPrefix', t('rotationAuto.pctSuffix'), 10, 100, 'rotationAuto.capHint')}
                        {sentenceField('interval_min', 'rotationAuto.intervalPrefix', t('rotationAuto.intervalSuffix'), 5, 1440, 'rotationAuto.intervalHint')}
                    </div>
                    <label className="flex items-start gap-2 cursor-pointer" data-testid="rotation-notify-tg">
                        <input
                            type="checkbox"
                            className="mt-0.5"
                            checked={!!cfg.notify_tg}
                            onChange={e => setAutoCfg(streamIdx, type, { notify_tg: e.target.checked })}
                        />
                        <span className="flex flex-col gap-0.5">
                            <span className="text-[11px] font-semibold" style={{ color: 'var(--color-text-secondary)' }}>{t('rotationAuto.notifyTg')}</span>
                            {hintEl('rotationAuto.notifyTgHint')}
                        </span>
                    </label>
                    <p className="text-[10.5px] leading-relaxed" style={{ color: 'var(--color-text-muted)' }}>
                        {example}
                    </p>
                </div>
            </>
        );
    };

    // Status line + last decisions, shown under a list header while Auto is
    // on: "why is LP2 now at 34%" reads from here, straight off the audit log.
    const renderAutoStatusPanel = (streamIdx, type) => {
        const stream = formData.streams[streamIdx];
        const cfg = { ...getAutoCfg(stream, type) };
        if (!cfg.enabled) return null;
        const decisions = (rotationStatus?.decisions || [])
            .filter(d => d.rotation_key === cfg.key)
            .slice(0, 6);
        const metricLabel = (id) => (ROTATION_METRICS.find(m => m.id === id) || {}).label || id;
        const fmtValue = (d) => {
            const v = parseFloat(d.metric_value);
            if (!isFinite(v)) return '—';
            return ['epv_confirmed', 'epc_confirmed'].includes(d.metric) ? v.toFixed(4) : String(Math.round(v * 100) / 100);
        };
        const fmtTime = (iso) => {
            if (!iso) return '';
            const d = new Date(String(iso).replace(' ', 'T') + (String(iso).includes('Z') ? '' : 'Z'));
            return isNaN(d.getTime()) ? String(iso) : d.toLocaleString(undefined, hourCycleOptions());
        };
        return (
            <div className="mt-2 rounded-xl px-3 py-2 space-y-1.5" style={{
                backgroundColor: 'color-mix(in srgb, var(--color-primary) 5%, transparent)',
                border: '1px solid var(--color-border)'
            }}>
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px]" style={{ color: 'var(--color-text-secondary)' }}>
                    {cfg.last_updated_at ? (
                        <span>
                            <span style={{ color: 'var(--color-text-muted)' }}>{t('rotationAuto.lastUpdated')}:</span>{' '}
                            <span className="font-semibold">{fmtTime(cfg.last_updated_at)}</span>
                        </span>
                    ) : (
                        <span style={{ color: 'var(--color-text-muted)' }}>{t('rotationAuto.waitingFirstRun')}</span>
                    )}
                    {cfg.last_status === 'skipped_no_cost' && (
                        <span className="font-semibold" style={{ color: 'var(--color-warning, #f59e0b)' }}>
                            ⚠ {t('rotationAuto.skippedNoCost')}
                        </span>
                    )}
                    {cfg.metric && (
                        <span>
                            <span style={{ color: 'var(--color-text-muted)' }}>{t('rotationAuto.metricLabel')}:</span>{' '}
                            {metricLabel(cfg.metric)} · {t('rotationAuto.window')} {cfg.lookback_days ?? 7}d
                        </span>
                    )}
                </div>
                {decisions.length > 0 && (
                    <div className="space-y-1">
                        {decisions.map((d, i) => (
                            <div key={i} className="flex flex-wrap items-center gap-x-2 text-[11px]" style={{ color: 'var(--color-text-secondary)' }}>
                                <span className="font-semibold truncate max-w-[140px]" title={d.item_name} style={{ color: 'var(--color-text-primary)' }}>{d.item_name}</span>
                                <span className="font-mono">{d.old_weight}% → <span style={{ color: 'var(--color-primary)' }}>{d.new_weight}%</span></span>
                                <span style={{ color: 'var(--color-text-muted)' }}>
                                    {metricLabel(d.metric)} {fmtValue(d)} · {t('rotationAuto.sampleLabel')}: {d.sample_size}
                                </span>
                                <span className="ml-auto whitespace-nowrap" style={{ color: 'var(--color-text-muted)' }}>{fmtTime(d.created_at)}</span>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        );
    };

    // Even split across ENABLED items only; paused rows keep their weight. The
    // rounding remainder lands on the first enabled item so enabled weights
    // total 100 — same convention as handleEqualizeStreamWeights.
    const handleEqualizeSchemaWeights = (streamIdx, type) => {
        setFormData(prev => {
            const stream = prev.streams[streamIdx];
            const list = stream?.schema_custom?.[type];
            if (!Array.isArray(list)) return prev;
            const enabledCount = list.filter(isSchemaItemEnabled).length;
            if (!enabledCount) return prev;
            const base = Math.floor(100 / enabledCount);
            const remainder = 100 - base * enabledCount;
            let seen = 0;
            const nextList = list.map(it => {
                if (!isSchemaItemEnabled(it)) return it;
                const w = base + (seen === 0 ? remainder : 0);
                seen += 1;
                return { ...it, weight: w };
            });
            const streams = [...prev.streams];
            streams[streamIdx] = { ...stream, schema_custom: { ...stream.schema_custom, [type]: nextList } };
            return { ...prev, streams };
        });
    };

    // Shared header action for every per-stream Offers/Landings list header
    // (landing_offer schema, redirect schema offers, cloak money page).
    // Disabled while Auto owns the list — an even split would be overwritten
    // by the cron's next pass anyway.
    const renderSchemaEqualizeButton = (streamIdx, type, list) => {
        const enabledCount = (list || []).filter(isSchemaItemEnabled).length;
        const autoOn = isAutoRotationOn(formData.streams[streamIdx], type);
        return (
            <button
                type="button"
                disabled={enabledCount < 2 || autoOn}
                onClick={() => handleEqualizeSchemaWeights(streamIdx, type)}
                className="btn btn-secondary btn-sm text-xs py-1 px-2.5 rounded-lg flex items-center gap-1 font-semibold"
                title={autoOn ? t('rotationAuto.equalizeBlocked') : t('editor.equalizeSplit', 'Split Evenly')}
                style={autoOn ? { opacity: 0.5, cursor: 'not-allowed' } : undefined}
            >
                <span>⚖</span>
                <span>{t('editor.equalizeSplit', 'Split Evenly')}</span>
            </button>
        );
    };

    // Schema item management
    /**
     * Add landings/offers to a stream's rotation and split the weights evenly:
     * floor(100/N) each with the remainder on the first item (2 → 50/50,
     * 3 → 34/33/33), so the total always stays 100%. Used by the picker's Add
     * button and by both quick-create attach paths.
     */
    const addEntitiesToStream = (streamIdx, type, ids) => {
        const numeric = (ids || []).map(id => parseInt(id, 10)).filter(id => !!id);
        if (!numeric.length) return;
        const s = [...formData.streams];
        if (!s[streamIdx]) return;
        if (!s[streamIdx].schema_custom) s[streamIdx].schema_custom = { landings: [], offers: [] };
        const list = (s[streamIdx].schema_custom[type] || []).map(x => ({ ...x }));
        numeric.forEach(id => {
            if (!list.some(x => parseInt(x.id, 10) === id)) list.push({ id, weight: 100 });
        });
        if (list.length > 1) {
            const base = Math.floor(100 / list.length);
            list.forEach((item, i) => { item.weight = base + (i === 0 ? 100 - base * list.length : 0); });
        } else if (list.length === 1) {
            list[0].weight = 100;
        }
        s[streamIdx].schema_custom[type] = list;
        setFormData({ ...formData, streams: s });
    };

    // The 5-minute dropdown cache predates anything created elsewhere — a
    // LeadForge build, the Offers screen, a teammate in another tab. The
    // picker must never serve a stale list, so every open re-fetches it.
    const refreshEntityList = (type) => {
        const action = type === 'landings' ? 'landings_simple' : 'all_offers';
        invalidateCache(action);
        cachedGet(action, { _: Date.now() }, 0)
            .then(({ data }) => {
                if (data?.status !== 'success') return;
                if (type === 'landings') setAllLandings(data.data);
                else setAllOffers(data.data);
            })
            .catch(() => { /* a stale list is survivable; the picker still opens */ });
    };

    const openEntityPicker = (streamIdx, type) => {
        setPickerState({ open: true, streamIdx, type, safeField: null });
        refreshEntityList(type);
    };

    // The Safe Page block reuses the same picker, but as a single pick that
    // writes one cloak field (safe_landing_id / safe_offer_id) instead of
    // appending to the stream rotation.
    const openSafePicker = (streamIdx, safeField) => {
        const type = safeField === 'safe_offer_id' ? 'offers' : 'landings';
        setPickerState({ open: true, streamIdx, type, safeField });
        refreshEntityList(type);
    };

    /**
     * An offer was created inside the stream's embedded OfferEditor — refresh
     * the picker's list and, when it is new, wire it into this stream's
     * rotation. Mirrors attachLandingToStream below.
     */
    const attachOfferToStream = async (newId) => {
        const id = parseInt(newId, 10);
        if (!id) return;
        try {
            const listRes = await cachedGet('all_offers', { _: Date.now() }, 0);
            if (listRes.data.status === 'success') {
                setAllOffers(listRes.data.data);
            }
        } catch {
            // A stale list is survivable; the offer itself is already saved.
        }

        if (quickCreate?.editingId) return;
        const streamIdx = quickCreate?.streamIdx;
        if (streamIdx === undefined || streamIdx === null) return;
        addEntitiesToStream(streamIdx, 'offers', [id]);
    };

    /**
     * Open an existing offer in the shared editor, straight from a stream row.
     */
    const openOfferEdit = (offerId, streamIdx) => {
        setQuickCreate({ kind: 'offers', streamIdx, editingId: offerId });
    };

    /**
     * A landing was saved inside the stream's modal — refresh the dropdown and,
     * when it is new, wire it into this stream's rotation.
     *
     * Called on every save, including the one that creates the landing before its
     * archive is uploaded, so the stream holds the id from the first moment. The
     * guard against duplicates matters because the editor stays open after
     * creating: saving twice must not add the landing to the rotation twice.
     */
    const attachLandingToStream = async (newId) => {
        const id = parseInt(newId, 10);
        if (!id) return;
        try {
            const listRes = await cachedGet('landings_simple', { _: Date.now() }, 0);
            if (listRes.data.status === 'success') {
                setAllLandings(listRes.data.data);
            }
        } catch {
            // A stale dropdown is survivable; the landing itself is already saved.
        }

        if (quickCreate?.editingId) return;

        const streamIdx = quickCreate?.streamIdx;
        if (streamIdx === undefined || streamIdx === null) return;
        addEntitiesToStream(streamIdx, 'landings', [id]);
    };

    /**
     * Open an existing landing in the shared editor. Nothing to prefetch: the
     * editor loads the full row itself from the id, which is the whole point of
     * reusing it instead of copying its fields into local state.
     */
    const openLandingEdit = (landingId, streamIdx) => {
        setQuickCreate({ kind: 'landings', streamIdx, editingId: landingId });
    };

    const updateSchemaItem = (streamIdx, type, itemIdx, field, value) => {
        const s = [...formData.streams];
        s[streamIdx].schema_custom[type][itemIdx][field] = value;
        setFormData({ ...formData, streams: s });
    };

    const loadExternalPwas = () => {
        axios.get('/api.php', { params: { action: 'external_pwas' } })
            .then((res) => { if (res.data?.status === 'success') setAllExternalPwas((res.data.data || []).filter(r => r.state === 'active')); })
            .catch(() => {});
    };

    // Add an external PWA builder to the stream's rotation (same weight split
    // as addEntitiesToStream, its own list under schema_custom.external_pwas).
    const addExternalPwaToStream = (streamIdx, extId) => {
        const id = parseInt(extId, 10);
        if (!id) return;
        const s = [...formData.streams];
        if (!s[streamIdx]) return;
        if (!s[streamIdx].schema_custom) s[streamIdx].schema_custom = { landings: [], offers: [] };
        if (!Array.isArray(s[streamIdx].schema_custom.external_pwas)) s[streamIdx].schema_custom.external_pwas = [];
        const list = s[streamIdx].schema_custom.external_pwas.map(x => ({ ...x }));
        if (!list.some(x => parseInt(x.id, 10) === id)) list.push({ id, weight: 100 });
        s[streamIdx].schema_custom.external_pwas = list;
        setFormData({ ...formData, streams: s });
    };

    const removeExternalPwa = (streamIdx, itemIdx) => {
        const s = [...formData.streams];
        const list = (s[streamIdx]?.schema_custom?.external_pwas || []).filter((_, i) => i !== itemIdx);
        if (s[streamIdx]) {
            s[streamIdx].schema_custom = { ...(s[streamIdx].schema_custom || {}), external_pwas: list };
            setFormData({ ...formData, streams: s });
        }
    };

    const renderExternalPwaRow = (streamIdx, item, itemIdx) => {
        const info = allExternalPwas.find(x => x.id === parseInt(item.id, 10));
        if (!info) return null; // сервис удалён/на паузе — строка не рендерится
        const setWeight = (w) => {
            const s = [...formData.streams];
            const list = [...(s[streamIdx].schema_custom.external_pwas || [])];
            list[itemIdx] = { ...list[itemIdx], weight: Math.max(0, Math.min(100, parseInt(w, 10) || 0)) };
            s[streamIdx].schema_custom = { ...s[streamIdx].schema_custom, external_pwas: list };
            setFormData({ ...formData, streams: s });
        };
        return (
            <div key={'ext' + itemIdx} className="flex items-center gap-2 px-3 py-2 rounded-xl"
                 style={{ backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-border)' }}>
                <span className="text-sm font-medium flex-1 min-w-0 truncate" title={info.name}>{info.name}</span>
                {schemaBadge('EXT PWA')}
                <input type="number" min={0} max={100} value={item.weight ?? 100}
                       onChange={(e) => setWeight(e.target.value)}
                       className="form-input" style={{ width: 64 }} title={t('editor.weight')} />
                <button onClick={() => removeExternalPwa(streamIdx, itemIdx)} className="action-btn text-red" title={t('common.delete')}>✕</button>
            </div>
        );
    };

    const removeSchemaItem = (streamIdx, type, itemIdx) => {
        const s = [...formData.streams];
        s[streamIdx].schema_custom[type].splice(itemIdx, 1);
        setFormData({ ...formData, streams: s });
    };

    // Rows below the "Add ..." split buttons. They used to be raw <select>s;
    // entities are now picked through EntitySelectorModal, so a row shows the
    // resolved name plus badges instead of a dropdown, with the weight, edit
    // and delete controls kept inline.
    const schemaBadge = (label) => (
        <span key={label} className="text-[10.5px] leading-none px-1.5 py-1 rounded-md" style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-muted)', border: '1px solid var(--color-border)' }}>
            {label}
        </span>
    );

    // Weights are relative to the sum of ENABLED items (the router rotates
    // over those only), so the badge next to the input shows the live share —
    // weight / enabled-total, one decimal — the same badge the stream rows
    // use. A paused item has no share: it is not in the rotation at all.
    // While Auto is on the input is read-only: the cron rewrites these
    // numbers, and the visible value is the computed share it last wrote.
    const schemaWeightInput = (streamIdx, type, item, itemIdx, list) => {
        const enabledTotal = schemaEnabledWeight(list);
        const w = list.length === 1 ? 100 : (parseInt(item.weight, 10) || 0);
        const paused = !isSchemaItemEnabled(item);
        const autoOn = isAutoRotationOn(formData.streams[streamIdx], type);
        const share = !paused && enabledTotal > 0 ? `${((w / enabledTotal) * 100).toFixed(1)}%` : '—';
        return (
            <div className="flex items-center gap-1 flex-shrink-0 col-start-2 row-start-2">
                <input
                    type="number"
                    value={list.length === 1 ? 100 : item.weight}
                    disabled={list.length === 1 || autoOn}
                    onChange={e => updateSchemaItem(streamIdx, type, itemIdx, 'weight', parseInt(e.target.value))}
                    className="w-14 text-center rounded-lg px-1 py-1 text-xs"
                    style={{
                        backgroundColor: (list.length === 1 || autoOn) ? 'var(--color-bg-soft)' : 'var(--color-bg-card)',
                        border: '1px solid var(--color-border)',
                        color: (list.length === 1 || autoOn) ? 'var(--color-text-muted)' : 'var(--color-text-primary)'
                    }}
                    title={autoOn ? t('rotationAuto.managedWeight') : t('editor.weight')}
                />
                <span
                    className="text-xs font-extrabold px-1.5 py-0.5 rounded-md whitespace-nowrap"
                    style={{ backgroundColor: 'var(--color-primary-light)', color: 'var(--color-primary)' }}
                    title={paused ? `${w} (paused — not in rotation)` : `${w} / ${enabledTotal}`}
                >
                    {share}
                </span>
            </div>
        );
    };

    const renderLandingRow = (idx, l, lIdx, list) => {
        const info = allLandings.find(al => al.id === parseInt(l.id, 10));
        // A row without an id is legacy junk from the old add-a-blank-select flow.
        // It reads as a clickable placeholder: clicking drops the empty row and
        // opens the picker, so the slot is only ever filled with a real landing.
        const empty = !info && !l.id;
        const name = info ? info.name : (l.id ? `#${l.id}` : t('editor.selectLandingPlaceholder'));
        const typeLabels = {
            local: t('landingEditor.typeLocal'),
            redirect: t('landingEditor.typeRedirect'),
            preload: t('landingEditor.typePreload'),
            action: t('landingEditor.typeAction'),
        };
        const isItemActive = isSchemaItemEnabled(l);
        return (
            <div
                key={lIdx}
                className="grid grid-cols-[auto_1fr_auto] items-center gap-x-2 gap-y-1 px-3 py-2 rounded-xl transition-opacity sm:flex sm:flex-wrap sm:gap-2"
                style={{
                    backgroundColor: 'var(--color-bg-card)',
                    border: empty ? '1px dashed var(--color-border)' : '1px solid var(--color-border)',
                    cursor: empty ? 'pointer' : 'default',
                    opacity: isItemActive ? 1 : 0.6
                }}
                onClick={empty ? () => { removeSchemaItem(idx, 'landings', lIdx); openEntityPicker(idx, 'landings'); } : undefined}
            >
                {!empty && (
                    <button
                        type="button"
                        onClick={(e) => { e.stopPropagation(); updateSchemaItem(idx, 'landings', lIdx, 'state', isItemActive ? 'disabled' : 'active'); }}
                        className="relative inline-flex h-4 w-7 flex-shrink-0 items-center rounded-full transition-colors cursor-pointer col-start-1 row-start-1 row-span-2 self-center"
                        style={{ background: isItemActive ? 'var(--color-success, #10b981)' : 'var(--color-border)' }}
                        title={isItemActive ? t('automation.clickToPause', 'Click to pause') : t('automation.clickToResume', 'Click to resume')}
                    >
                        <span
                            className="inline-block h-3 w-3 transform rounded-full bg-white transition-transform"
                            style={{ transform: isItemActive ? 'translateX(14px)' : 'translateX(2px)' }}
                        />
                    </button>
                )}
                {/* Below sm the row is a 3-column grid — toggle | name stack |
                    actions — with explicit placement: a wrapped flex line lets
                    content width decide where the pieces land. sm+ restores
                    the original single flex row, where the grid placement
                    classes are ignored and flex-1/min-w-0 govern instead. */}
                <div className="flex-1 min-w-0 col-start-2 row-start-1">
                    <div className="text-sm font-medium break-words sm:truncate" style={{ color: empty ? 'var(--color-warning)' : 'var(--color-text-primary)' }} title={name}>{name}</div>
                    {info && (
                        <div className="flex flex-wrap gap-1 mt-1">
                            {info.is_pwa ? schemaBadge('PWA') : schemaBadge(typeLabels[info.type] || info.type)}
                            {info.group_name && schemaBadge(info.group_name)}
                        </div>
                    )}
                </div>
                {schemaWeightInput(idx, 'landings', l, lIdx, list)}
                {/* One action rail in grid col 3, centered across the row;
                    sm:contents dissolves it back into the plain flex row. */}
                <div className="flex flex-col items-center gap-1 col-start-3 row-start-1 row-span-2 self-center sm:contents">
                    <button
                        onClick={() => l.id && openLandingEdit(l.id, idx)}
                        disabled={!l.id}
                        className="action-btn"
                        style={{ color: 'var(--color-primary)', opacity: l.id ? 1 : 0.4 }}
                        title={t('editor.editLanding')}
                    >
                        <Edit3 className="w-3.5 h-3.5" />
                    </button>
                    <button onClick={() => removeSchemaItem(idx, 'landings', lIdx)} className="action-btn text-red" title={t('common.delete')}>
                        <X className="w-3.5 h-3.5" />
                    </button>
                </div>
            </div>
        );
    };

    // "Before / After the click", shared by the Landing + Offer schema and by
    // the cloak schema's money page. The money page runs the same weighted
    // landing-and-offer selection, so the same choice applies to it — it was
    // simply never rendered there, and index.php's cloak branch never read the
    // setting either. One renderer rather than a second copy: two copies of a
    // control is how the same setting ends up behaving differently depending on
    // which schema you opened.
    const renderOfferSelection = (idx, stream) => (
        <div className="mt-3 pt-3" style={{ borderTop: '1px dashed var(--color-border)' }}>
            <div className="text-xs font-semibold mb-1.5" style={{ color: 'var(--color-text-primary)' }}>{t('editor.offerSelection')}</div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                {['before', 'after'].map(mode => {
                    const selected = (stream.offer_selection || 'before') === mode;
                    return (
                        <label
                            key={mode}
                            className="flex items-start gap-2.5 text-xs cursor-pointer p-3 rounded-xl border transition"
                            style={{
                                borderColor: selected ? 'color-mix(in srgb, var(--color-primary) 45%, transparent)' : 'var(--color-border)',
                                backgroundColor: selected ? 'color-mix(in srgb, var(--color-primary) 7%, transparent)' : 'transparent',
                            }}
                        >
                            <input
                                type="radio"
                                name={`offer_selection_${stream.id || idx}`}
                                className="mt-0.5 w-4 h-4 shrink-0"
                                style={{ accentColor: 'var(--color-primary)' }}
                                checked={selected}
                                onChange={() => updateStream(idx, 'offer_selection', mode)}
                            />
                            <span className="min-w-0">
                                <span className="font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                    {mode === 'before' ? t('editor.offerSelectionBefore') : t('editor.offerSelectionAfter')}
                                </span>
                                <span className="block mt-0.5" style={{ fontSize: '11px', color: 'var(--color-text-muted)', lineHeight: 1.45 }}>
                                    {mode === 'before' ? t('editor.offerSelectionBeforeHint') : t('editor.offerSelectionAfterHint')}
                                </span>
                            </span>
                        </label>
                    );
                })}
            </div>
            <p className="mt-1.5" style={{ fontSize: '11.5px', color: 'var(--color-text-muted)', lineHeight: 1.5 }}>{t('editor.offerSelectionHint')}</p>
        </div>
    );

    // What a RETURNING visitor gets (core/unseen_rotation.php), one choice of
    // three stored as two exclusive schema_custom flags:
    //   - default: the weights roll again on every visit;
    //   - rotate_unseen: a landing / offer of this stream they have not seen
    //     yet; once they have seen them all, the one seen longest ago;
    //   - rotate_sticky: the one this stream showed them last (page reloads
    //     included), as long as it is still enabled.
    const REPEAT_MODES = [
        { key: 'default', label: 'editor.repeatVisitDefault', hint: 'editor.repeatVisitDefaultHint' },
        { key: 'unseen', label: 'editor.rotateUnseen', hint: 'editor.rotateUnseenHint' },
        { key: 'sticky', label: 'editor.rotateSticky', hint: 'editor.rotateStickyHint' },
    ];
    const renderUnseenToggle = (idx, stream) => {
        const sc = stream.schema_custom || {};
        const current = sc.rotate_sticky ? 'sticky' : (sc.rotate_unseen ? 'unseen' : 'default');
        const setMode = (mode) => {
            const next = { ...sc };
            delete next.rotate_unseen;
            delete next.rotate_sticky;
            if (mode === 'unseen') next.rotate_unseen = true;
            if (mode === 'sticky') next.rotate_sticky = true;
            else {
                delete next.rotate_sticky_ttl;
                delete next.rotate_sticky_param;
            }
            updateStream(idx, 'schema_custom', next);
        };
        // Hours the binding lasts (schema_custom.rotate_sticky_ttl); empty = no end.
        const ttl = String(sc.rotate_sticky_ttl ?? '');
        const setTtl = (value) => {
            const hours = parseInt(value, 10);
            const next = { ...sc };
            if (hours > 0) next.rotate_sticky_ttl = hours;
            else delete next.rotate_sticky_ttl;
            updateStream(idx, 'schema_custom', next);
        };
        // Click parameter that names the ad (schema_custom.rotate_sticky_param):
        // another value = another ad = not held.
        const adParam = String(sc.rotate_sticky_param ?? '');
        const setAdParam = (value) => {
            const next = { ...sc };
            const name = /^[A-Za-z0-9_]{1,64}$/.test(value) ? value : '';
            if (name) next.rotate_sticky_param = name;
            else delete next.rotate_sticky_param;
            updateStream(idx, 'schema_custom', next);
        };
        return (
            <div className="mt-3">
                <div className="text-xs font-semibold mb-1.5" style={{ color: 'var(--color-text-primary)' }}>{t('editor.repeatVisit')}</div>
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    {REPEAT_MODES.map(m => {
                        const selected = current === m.key;
                        return (
                            <label
                                key={m.key}
                                className="flex items-start gap-2.5 text-xs cursor-pointer p-3 rounded-xl border transition"
                                style={{
                                    borderColor: selected ? 'color-mix(in srgb, var(--color-primary) 45%, transparent)' : 'var(--color-border)',
                                    backgroundColor: selected ? 'color-mix(in srgb, var(--color-primary) 7%, transparent)' : 'transparent',
                                }}
                            >
                                <input
                                    type="radio"
                                    name={`repeat_visit_${stream.id || idx}`}
                                    className="mt-0.5 w-4 h-4 shrink-0"
                                    style={{ accentColor: 'var(--color-primary)' }}
                                    checked={selected}
                                    onChange={() => setMode(m.key)}
                                />
                                <span className="min-w-0">
                                    <span className="font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t(m.label)}</span>
                                    <span className="block mt-0.5" style={{ fontSize: '11px', color: 'var(--color-text-muted)', lineHeight: 1.45 }}>{t(m.hint)}</span>
                                </span>
                            </label>
                        );
                    })}
                </div>
                {current === 'sticky' && (
                    <div className="mt-2 flex flex-wrap items-center gap-2 text-xs">
                        <label className="flex items-center gap-2" style={{ color: 'var(--color-text-secondary)' }}>
                            <span>{t('editor.rotateStickyTtl')}</span>
                            <input
                                type="number"
                                min="1"
                                step="1"
                                value={ttl}
                                onChange={e => setTtl(e.target.value)}
                                placeholder="∞"
                                className="w-20 px-2 py-1 rounded-lg border"
                                style={{ borderColor: 'var(--color-border)', backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-primary)' }}
                            />
                        </label>
                        <span style={{ fontSize: '11px', color: 'var(--color-text-muted)', lineHeight: 1.45 }}>{t('editor.rotateStickyTtlHint')}</span>
                    </div>
                )}
                {current === 'sticky' && (
                    <div className="mt-2 flex flex-wrap items-center gap-2 text-xs">
                        <label className="flex items-center gap-2" style={{ color: 'var(--color-text-secondary)' }}>
                            <span>{t('editor.rotateStickyParam')}</span>
                            <input
                                type="text"
                                maxLength="64"
                                value={adParam}
                                onChange={e => setAdParam(e.target.value.trim())}
                                placeholder="creative"
                                className="w-36 px-2 py-1 rounded-lg border"
                                style={{ borderColor: 'var(--color-border)', backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-primary)' }}
                            />
                        </label>
                        <span style={{ fontSize: '11px', color: 'var(--color-text-muted)', lineHeight: 1.45 }}>{t('editor.rotateStickyParamHint')}</span>
                    </div>
                )}
            </div>
        );
    };

    const renderOfferRow = (idx, o, oIdx, list) => {
        const info = allOffers.find(ao => ao.id === parseInt(o.id, 10));
        // Same legacy-no-id handling as landing rows: clickable placeholder that
        // swaps itself for a real pick.
        const empty = !info && !o.id;
        const name = info ? info.name : (o.id ? `#${o.id}` : t('editor.selectOfferPlaceholder'));
        const isItemActive = isSchemaItemEnabled(o);
        return (
            <div
                key={oIdx}
                className="grid grid-cols-[auto_1fr_auto] items-center gap-x-2 gap-y-1 px-3 py-2 rounded-xl transition-opacity sm:flex sm:flex-wrap sm:gap-2"
                style={{
                    backgroundColor: 'var(--color-bg-card)',
                    border: empty ? '1px dashed var(--color-border)' : '1px solid var(--color-border)',
                    cursor: empty ? 'pointer' : 'default',
                    opacity: isItemActive ? 1 : 0.6
                }}
                onClick={empty ? () => { removeSchemaItem(idx, 'offers', oIdx); openEntityPicker(idx, 'offers'); } : undefined}
            >
                {!empty && (
                    <button
                        type="button"
                        onClick={(e) => { e.stopPropagation(); updateSchemaItem(idx, 'offers', oIdx, 'state', isItemActive ? 'disabled' : 'active'); }}
                        className="relative inline-flex h-4 w-7 flex-shrink-0 items-center rounded-full transition-colors cursor-pointer col-start-1 row-start-1 row-span-2 self-center"
                        style={{ background: isItemActive ? 'var(--color-success, #10b981)' : 'var(--color-border)' }}
                        title={isItemActive ? t('automation.clickToPause', 'Click to pause') : t('automation.clickToResume', 'Click to resume')}
                    >
                        <span
                            className="inline-block h-3 w-3 transform rounded-full bg-white transition-transform"
                            style={{ transform: isItemActive ? 'translateX(14px)' : 'translateX(2px)' }}
                        />
                    </button>
                )}
                {/* Below sm the row is a 3-column grid — toggle | name stack |
                    actions — with explicit placement: a wrapped flex line lets
                    content width decide where the pieces land. sm+ restores
                    the original single flex row, where the grid placement
                    classes are ignored and flex-1/min-w-0 govern instead. */}
                <div className="flex-1 min-w-0 col-start-2 row-start-1">
                    <div className="text-sm font-medium break-words sm:truncate" style={{ color: empty ? 'var(--color-warning)' : 'var(--color-text-primary)' }} title={name}>{name}</div>
                    {info && (
                        <div className="flex flex-wrap gap-1 mt-1">
                            {schemaBadge(info.is_local ? t('offers.local') : t('offers.redirect'))}
                            {info.affiliate_network_name && schemaBadge(info.affiliate_network_name)}
                            {info.geo && schemaBadge(`GEO: ${info.geo}`)}
                            {parseFloat(info.payout_value) > 0 && schemaBadge(`${info.payout_value}${currencySymbol()} · ${String(info.payout_type || 'cpa').toUpperCase()}`)}
                            {info.group_name && schemaBadge(info.group_name)}
                        </div>
                    )}
                </div>
                {schemaWeightInput(idx, 'offers', o, oIdx, list)}
                {/* Mirror of the landing row's action rail — keep in lockstep. */}
                <div className="flex flex-col items-center gap-1 col-start-3 row-start-1 row-span-2 self-center sm:contents">
                    <button
                        onClick={() => o.id && openOfferEdit(o.id, idx)}
                        disabled={!o.id}
                        className="action-btn"
                        style={{ color: 'var(--color-primary)', opacity: o.id ? 1 : 0.4 }}
                        title={t('common.edit')}
                    >
                        <Edit3 className="w-3.5 h-3.5" />
                    </button>
                    <button onClick={() => removeSchemaItem(idx, 'offers', oIdx)} className="action-btn text-red" title={t('common.delete')}>
                        <X className="w-3.5 h-3.5" />
                    </button>
                </div>
            </div>
        );
    };

    // Filter management
    const [filterModal, setFilterModal] = useState({ open: false, streamIdx: null });
    const [newFilter, setNewFilter] = useState({ name: 'Country', mode: 'include', payload: '', param: '', matchEmpty: false, sensitivity: 'medium' });
    // "Bot" filter strictness (core/StreamFilters.php orbitraBotFilterSensitivity):
    // filters saved before the setting existed have none and run as "high".
    const BOT_SENSITIVITIES = ['low', 'medium', 'high'];
    const botSensitivityOf = (f) => (BOT_SENSITIVITIES.includes(f?.sensitivity) ? f.sensitivity : 'high');
    const isAdminUser = (() => {
        try { return JSON.parse(localStorage.getItem('orbitra_user') || 'null')?.role === 'admin'; } catch { return false; }
    })();
    // A new browser tab, so unsaved campaign edits are not lost.
    const openBotSettings = () => {
        try { localStorage.setItem('orbitra_settings_tab', 'bots'); } catch { /* private mode */ }
        window.open(`${window.location.pathname}?tab=admin_settings`, '_blank', 'noopener');
    };
    // Parameter filter: "@empty" in the payload means "missing or empty" —
    // the same token the router (core/StreamFilters.php) and Keitaro use.
    const PARAM_EMPTY_TOKEN = '@empty';
    const isParamEmptyToken = (v) => String(v).trim().toLowerCase() === PARAM_EMPTY_TOKEN;
    // Filters with an "Empty" checkbox, and its label. Language also takes a
    // bare "empty": imports before 1.9.8 saved Keitaro's "@empty" that way.
    const EMPTY_CAPABLE_FILTERS = {
        Parameter: 'filters.parameterEmpty',
        Language: 'filters.languageEmpty',
        Referer: 'filters.refererEmpty',
        UserAgent: 'filters.userAgentEmpty',
    };
    const isEmptyTokenFor = (name, v) => isParamEmptyToken(v)
        || (name === 'Language' && String(v).trim().toLowerCase() === 'empty');

    const availableFilters = [
        { name: 'Country', label: t('filters.country'), placeholder: 'RU, US, UK...' },
        { name: 'Device', label: t('filters.device'), placeholder: 'mobile, desktop, tablet...' },
        { name: 'OS', label: t('filters.os'), placeholder: 'windows, macos, ios, android...' },
        // Since 2.1.4. "OS version" reads the version the browser announces:
        // real for iOS, frozen ("Android 10", "Windows NT 10.0") elsewhere.
        { name: 'OS version', label: t('filters.osVersion'), placeholder: t('filters.osVersionPlaceholder', 'iOS 15-18, iOS <=14, Android 10') },
        { name: 'Unique', label: t('filters.unique'), placeholder: t('filters.uniquePlaceholder', 'unique or non-unique') },
        { name: 'Browser', label: t('filters.browser'), placeholder: 'chrome, firefox, safari...' },
        { name: 'Bot', label: t('filters.bot'), placeholder: t('filters.botYes') },
        { name: 'Language', label: t('filters.language'), placeholder: 'en, en-IN, de (from browser header)' },
        { name: 'ISP', label: t('filters.isp'), placeholder: t('filters.ispPlaceholder') },
        { name: 'Connection', label: t('filters.connection'), placeholder: 'mobile, wifi, dialup, corporate' },
        { name: 'Operator', label: t('filters.operator'), placeholder: t('filters.operatorPlaceholder') },
        { name: 'IP', label: t('filters.ip'), placeholder: '192.168.1.1, 10.0.0.*...' },
        { name: 'Keyword', label: t('filters.keyword'), placeholder: 'keyword1, keyword2...' },
        { name: 'Parameter', label: t('filters.parameter'), placeholder: t('filters.parameterValuesPlaceholder') },
        { name: 'Referer', label: t('filters.referer'), placeholder: 'google.com, *facebook.com*...' },
        { name: 'UserAgent', label: t('filters.userAgent'), placeholder: t('filters.userAgentPlaceholder') },
        { name: 'Weekday', label: t('filters.weekday'), placeholder: 'monday, tuesday...' },
        { name: 'Time', label: t('filters.time'), placeholder: '9-18, 10:00-20:00...' },
    ];

    // Values the router actually recognises for each picker-backed filter —
    // mirrors getDeviceType()/detectOs()/browserMatchesToken() in index.php.
    const languageDisplayNames = (() => {
        try {
            return new Intl.DisplayNames([language || 'en'], { type: 'language' });
        } catch {
            return null;
        }
    })();
    const languageLabel = (code) => {
        try {
            const name = languageDisplayNames?.of(code) || code;
            return name.charAt(0).toUpperCase() + name.slice(1);
        } catch {
            return code;
        }
    };
    const filterValueOptions = {
        Device: [
            { value: 'mobile', label: t('filterValues.deviceMobile') },
            { value: 'tablet', label: t('filterValues.deviceTablet') },
            { value: 'desktop', label: t('filterValues.deviceDesktop') },
        ],
        OS: ['Android', 'iOS', 'Windows', 'macOS', 'Linux'].map(v => ({ value: v }))
            .concat([{ value: 'Unknown', label: t('filterValues.unknown') }]),
        Browser: [
            ...['Chrome', 'Safari', 'Firefox', 'Edge', 'Opera', 'Yandex'].map(v => ({ value: v, group: t('filterValues.browsers') })),
            { value: 'Samsung', label: 'Samsung Internet', group: t('filterValues.browsers') },
            { value: 'Unknown', label: t('filterValues.unknown'), group: t('filterValues.browsers') },
            ...[
                ['tiktok', 'TikTok'], ['facebook', 'Facebook'], ['instagram', 'Instagram'],
                ['messenger', 'Messenger'], ['telegram', 'Telegram'], ['snapchat', 'Snapchat'],
                ['pinterest', 'Pinterest'], ['twitter', 'X (Twitter)'], ['wechat', 'WeChat'],
                ['webview', 'Android WebView'],
            ].map(([value, label]) => ({ value, label, group: t('filterValues.inAppBrowsers') })),
        ],
        Language: [
            'en', 'en-US', 'en-GB', 'en-CA', 'en-AU', 'en-NZ', 'en-IE', 'en-IN', 'en-PK', 'en-PH', 'en-NG', 'en-ZA',
            'de', 'de-DE', 'de-AT', 'de-CH', 'fr', 'fr-FR', 'fr-CA', 'fr-BE', 'es', 'es-ES', 'es-MX', 'es-US',
            'it', 'pt', 'pt-PT', 'pt-BR', 'nl', 'pl', 'ru', 'uk', 'tr', 'el', 'ro', 'cs', 'hu', 'sv', 'da', 'nb', 'fi',
            'ar', 'he', 'hi', 'bn', 'ur', 'id', 'ms', 'th', 'vi', 'ja', 'ko', 'zh', 'zh-CN', 'zh-TW',
        ].map(code => ({ value: code, label: languageLabel(code) })),
    };

    const openFilterModal = (streamIdx, filterIdx = null) => {
        if (filterIdx !== null && filterIdx >= 0) {
            const f = formData.streams[streamIdx]?.filters?.[filterIdx];
            if (f) {
                setFilterModal({ open: true, streamIdx, filterIdx });
                const items = Array.isArray(f.payload)
                    ? f.payload.map(String)
                    : String(f.payload || '').split(',').map(p => p.trim()).filter(Boolean);
                const isParam = f.name === 'Parameter';
                const canEmpty = !!EMPTY_CAPABLE_FILTERS[f.name];
                setNewFilter({
                    name: f.name || 'Country',
                    mode: f.mode || 'include',
                    payload: (canEmpty ? items.filter(v => !isEmptyTokenFor(f.name, v)) : items).join(', '),
                    param: isParam ? String(f.param || '') : '',
                    matchEmpty: canEmpty && items.some(v => isEmptyTokenFor(f.name, v)),
                    sensitivity: f.name === 'Bot' ? botSensitivityOf(f) : 'medium'
                });
                return;
            }
        }
        setFilterModal({ open: true, streamIdx, filterIdx: null });
        setNewFilter({ name: 'Country', mode: 'include', payload: '', param: '', matchEmpty: false, sensitivity: 'medium' });
    };

    // Same key rule as "Add Parameter" on the Parameters tab (PHP would turn
    // "." into "_" and "[]" into an array, so neither can be matched by name).
    const cleanParamName = (raw) => String(raw || '').trim().replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 100);

    const filterCanSave = (() => {
        if (newFilter.name === 'Parameter') {
            return cleanParamName(newFilter.param) !== ''
                && (newFilter.matchEmpty || !!newFilter.payload?.trim());
        }
        if (EMPTY_CAPABLE_FILTERS[newFilter.name] && newFilter.matchEmpty) return true;
        return !!newFilter.payload?.trim();
    })();

    const saveFilter = () => {
        if (!filterCanSave) return;
        const s = [...formData.streams];
        if (!s[filterModal.streamIdx].filters) s[filterModal.streamIdx].filters = [];
        let values = String(newFilter.payload || '').split(',').map(p => p.trim()).filter(p => p);
        const filterObj = { name: newFilter.name, mode: newFilter.mode };
        if (EMPTY_CAPABLE_FILTERS[newFilter.name]) {
            // "@empty" typed into the values counts the same as the checkbox.
            const typedEmpty = values.some(v => isEmptyTokenFor(newFilter.name, v));
            values = values.filter(v => !isEmptyTokenFor(newFilter.name, v));
            if (newFilter.matchEmpty || typedEmpty) values.push(PARAM_EMPTY_TOKEN);
        }
        if (newFilter.name === 'Parameter') {
            filterObj.param = cleanParamName(newFilter.param);
        }
        if (newFilter.name === 'Bot') {
            values = ['yes'];
            filterObj.sensitivity = BOT_SENSITIVITIES.includes(newFilter.sensitivity) ? newFilter.sensitivity : 'medium';
        }
        filterObj.payload = values;
        if (filterModal.filterIdx !== null && filterModal.filterIdx >= 0) {
            s[filterModal.streamIdx].filters[filterModal.filterIdx] = filterObj;
        } else {
            s[filterModal.streamIdx].filters.push(filterObj);
        }
        setFormData({ ...formData, streams: s });
        setFilterModal({ open: false, streamIdx: null, filterIdx: null });
    };

    const removeFilter = (streamIdx, filterIdx) => {
        const s = [...formData.streams];
        s[streamIdx].filters.splice(filterIdx, 1);
        setFormData({ ...formData, streams: s });
    };

    return (
        <>
            {/* Below lg the two panes stack into one column and the page
                itself scrolls; from lg up the fixed split-view stays. */}
            <div className="w-full xl:h-[calc(100vh-80px)] flex flex-col rounded-[24px] shadow-lg" style={{ backgroundColor: 'var(--color-bg-card)', border: 'none' }}>
                {/* Header */}
                <div className="flex justify-between items-center flex-wrap gap-2 px-4 py-3 lg:px-6 lg:py-4 flex-shrink-0 rounded-t-[24px]" style={{ borderBottom: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-soft)' }}>
                    <div className="flex items-center gap-3 min-w-0">
                        <button
                            onClick={requestClose}
                            className="btn btn-secondary btn-icon"
                            title={t('common.back')}
                            aria-label={t('common.back')}
                        >
                            <ArrowLeft className="w-5 h-5" />
                        </button>
                        <h2 className="text-base lg:text-xl font-bold truncate" style={{ color: 'var(--color-text-primary)' }}>
                            {activeCampaignId ? `${t('editor.campaign')}: ${formData.name}` : t('editor.createCampaign')}
                        </h2>
                        {formData.alias && (
                            <span className="hidden sm:inline text-sm font-mono px-2 py-1 rounded-lg" style={{ color: 'var(--color-text-muted)', backgroundColor: 'var(--color-bg-hover)' }}>
                                /{formData.alias}
                            </span>
                        )}
                    </div>

                    <div className="flex items-center flex-wrap gap-2">
                        {/* Save button */}
                        <button
                            type="button"
                            onClick={handleSave}
                            disabled={loading || saveSuccess}
                            className="btn btn-primary"
                            style={saveSuccess ? { backgroundColor: 'var(--color-success)' } : {}}
                        >
                            {saveSuccess ? <Check className="w-4 h-4" /> : <Settings className="w-4 h-4" />}
                            {saveSuccess ? t('editor.saved') : t('editor.save')}
                        </button>

                        {/* Copy URL */}
                        <button onClick={copyUrl} className="btn btn-ghost btn-icon" title={t('editor.copyUrl')}>
                            {copySuccess ? <Check className="w-5 h-5" /> : <Copy className="w-5 h-5" />}
                        </button>

                        {/* Log button */}
                        <button onClick={() => openClickLog()} className="btn btn-ghost btn-icon" title={t('campaignEditor.clickLog')}>
                            <FileText className="w-5 h-5" />
                        </button>

                        {/* More menu */}
                        <div className="relative">
                            <button onClick={() => setShowReportsMenu(!showReportsMenu)} className="btn btn-ghost btn-icon">
                                <MoreVertical className="w-5 h-5" />
                            </button>

                            {showReportsMenu && (
                                <div className="absolute right-0 top-full mt-1 w-56 rounded-2xl shadow-xl z-50 py-2" style={{ backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-border)' }}>
                                    <div className="px-3 py-2 text-xs font-semibold uppercase" style={{ color: 'var(--color-text-muted)' }}>{t('campaignEditor.reports')}</div>
                                    <button
                                        onClick={() => { try { sessionStorage.removeItem('orbitra_reports_range'); } catch { /* storage unavailable */ } setShowReportsMenu(false); setShowReports(true); }}
                                        className="w-full text-left px-4 py-2 text-sm flex items-center gap-2"
                                        style={{ color: 'var(--color-success)' }}
                                    >
                                        <BarChart3 className="w-4 h-4" /> {t('editor.fullReportCsv')}
                                    </button>
                                    <button
                                        onClick={loadConversionLogs}
                                        className="w-full text-left px-4 py-2 text-sm flex items-center gap-2" style={{ color: 'var(--color-text-primary)' }}
                                    >
                                        <Activity className="w-4 h-4" /> {t('editor.conversionsLog')}
                                    </button>
                                    <div className="my-1" style={{ borderTop: '1px solid var(--color-border)' }}></div>
                                    <div className="px-3 py-2 text-xs font-semibold uppercase" style={{ color: 'var(--color-text-muted)' }}>{t('common.actions')}</div>
                                    {/* <div className="h-px mx-2 my-1" style={{ backgroundColor: 'var(--color-border)' }}></div> */}
                                    <button
                                        onClick={openTrafficSimulation}
                                        className="w-full text-left px-4 py-2 text-sm flex items-center gap-2"
                                        style={{ color: 'var(--color-text-primary)' }}
                                    >
                                        <Play className="w-4 h-4" /> {t('editor.trafficSimulation')}
                                    </button>
                                    <button
                                        onClick={() => { setShowReportsMenu(false); setShowClearModal(true); }}
                                        className="w-full text-left px-4 py-2 text-sm flex items-center gap-2"
                                        style={{ color: 'var(--color-danger)' }}
                                    >
                                        <Trash2 className="w-4 h-4" /> {t('common.clearStats')}
                                    </button>
                                </div>
                            )}
                        </div>

                    </div>
                    {/* Close button — hidden below xl; the Back arrow next to
                        the title already leaves the editor there. */}
                    <button onClick={requestClose} className="btn btn-secondary hidden xl:flex">
                        <X className="w-5 h-5 mr-2" />
                        {t('common.close')}
                    </button>
                </div>

                {/* Main Content: single column below xl, left tabs + right streams from xl up.
                    Split view starts at xl, not lg: at 1024–1279 the 30% sidebar
                    was ~300px and the Parameters/Integrations tabs broke in it. */}
                <div className="flex-1 flex flex-col xl:flex-row min-h-0">
                    {/* Tab column: full-width strip below xl, 30% sidebar from xl up */}
                    <div className="w-full xl:w-[30%] min-w-0 xl:min-w-[340px] flex flex-col border-b xl:border-b-0 xl:rounded-bl-[24px]" style={{ borderColor: 'var(--color-border)', backgroundColor: 'var(--color-bg-soft)' }}>
                        {/* Tabs — they wrap onto a second row instead of scrolling
                            sideways: a hidden-scrollbar strip left "S2S Postbacks"
                            and "Notes" invisible in the ~380px sidebar, and nobody
                            knew they existed. */}
                        <div ref={tabStripRef} className="flex flex-wrap content-end px-2 pt-2 gap-x-0.5" style={{ borderBottom: '1px solid var(--color-border)', minHeight: splitBarH ?? undefined }}>
                            {[
                                { key: 'general', label: t('editor.general') },
                                { key: 'finance', label: t('editor.finance') + (Number(formData.cost_apply) === 0 && Number(formData.cost_value) > 0 ? ' ⚠' : '') },
                                { key: 'params', label: t('editor.params') },
                                { key: 'integrations', label: t('editor.integrations') },
                                { key: 'popup', label: t('popup.tabTitle') + (formData.popup_mode === 'on' ? ' ●' : '') },
                                { key: 'tracking', label: t('editor.tracking', 'Tracking') },
                                { key: 'creatives', label: t('campaignEditor.creativesTab', 'Creatives') },
                                // Rules of their own tab: at the bottom of "General" the card sat
                                // more than two screens down and people did not find it.
                                { key: 'rules', label: t('campaignRules.tab') },
                                // Change log (issue #27): what was changed and when, before/after.
                                // The campaign's free-form note lives on top of it (it was
                                // a tab of its own: one tab fewer in a crowded strip).
                                { key: 'changes', label: t('campaignChanges.tabNotes', 'Notes & changes') },
                                { key: 'postbacks', label: 'S2S Postbacks' }
                            ].map(tab => (
                                <button
                                    key={tab.key}
                                    onClick={() => {
                                        setActiveTab(tab.key);
                                        // Creatives load lazily on first open —
                                        // most edits never visit the tab.
                                        if (tab.key === 'creatives' && campaignCreatives === null && campaignId) {
                                            setCampaignCreativesLoading(true);
                                            axios.get(`/api.php?action=campaign_creatives&campaign_id=${campaignId}`)
                                                .then(res => {
                                                    if (res.data?.status === 'success') setCampaignCreatives(res.data.data || []);
                                                    else setCampaignCreatives([]);
                                                })
                                                .catch(() => setCampaignCreatives([]))
                                                .finally(() => setCampaignCreativesLoading(false));
                                        }
                                    }}
                                    className="px-3 max-xl:py-2.5 py-2 text-sm font-medium border-b-2 transition whitespace-nowrap rounded-t-lg"
                                    style={{
                                        borderColor: activeTab === tab.key ? 'var(--color-primary)' : 'transparent',
                                        color: activeTab === tab.key ? 'var(--color-primary)' : 'var(--color-text-secondary)',
                                        backgroundColor: activeTab === tab.key ? 'var(--color-bg-card)' : 'transparent'
                                    }}
                                >
                                    {tab.label}
                                </button>
                            ))}
                        </div>

                        {/* Tab content — the page scrolls below xl, so the pane
                            itself only becomes a scroll context from xl up. It is
                            also a size container: what is inside lays out by the
                            pane's own width (@md:, @lg:), not the screen's — the
                            same pane is full-width on a tablet and ~380px beside
                            the streams on a laptop. */}
                        <div className="@container flex-1 p-4 xl:p-5 xl:overflow-y-auto xl:rounded-bl-[24px]" style={{ backgroundColor: 'var(--color-bg-card)' }}>
                            {loading ? (
                                <div className="text-center py-10 flex flex-col items-center" style={{ color: 'var(--color-text-muted)' }}>
                                    <div className="animate-spin rounded-full h-8 w-8 border-b-2 mb-2" style={{ borderColor: 'var(--color-primary)' }}></div>
                                    {t('common.loading')}
                                </div>
                            ) : (
                                <>
                                    {/* General Tab */}
                                    {activeTab === 'general' && (
                                        <div className="space-y-4">
                                            <div className="md:col-span-1 border rounded-xl overflow-hidden" style={{ borderColor: 'var(--color-border)' }}>
                                                <div className="px-4 py-2" style={{ backgroundColor: 'var(--color-bg-hover)', borderBottom: '1px solid var(--color-border)' }}>
                                                    <h3 className="font-semibold text-sm" style={{ color: 'var(--color-text-primary)' }}>{t('editor.general')}</h3>
                                                </div>
                                                <div className="p-4 space-y-4">
                                                    <div>
                                                        <div className="flex items-center justify-between gap-2 mb-1.5">
                                                            <label className="form-label" style={{ marginBottom: 0 }}>{t('editor.name')}</label>
                                                            <button
                                                                type="button"
                                                                onClick={() => setFormData({ ...formData, name: suggestedName })}
                                                                className="btn btn-secondary text-xs font-medium"
                                                                style={{ padding: '4px 10px', borderRadius: 10 }}
                                                                title={t('editor.autoFormatHint')}
                                                            >
                                                                🪄 {t('editor.autoFormat')}
                                                            </button>
                                                        </div>
                                                        <input
                                                            type="text"
                                                            value={formData.name}
                                                            onChange={e => setFormData({ ...formData, name: e.target.value })}
                                                            className="form-input"
                                                        />
                                                        {suggestedName !== formData.name && (
                                                            <div
                                                                className="flex items-center justify-between gap-2 mt-1.5 pl-3 pr-1.5 py-1.5 rounded-lg text-xs"
                                                                style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)', color: 'var(--color-text-secondary)' }}
                                                            >
                                                                <div className="flex items-baseline gap-1.5 min-w-0">
                                                                    <span className="shrink-0" style={{ color: 'var(--color-text-muted)' }}>{t('editor.nameFormatPrefix')}</span>
                                                                    <span className="font-semibold truncate" style={{ color: 'var(--color-text-primary)' }} title={suggestedName}>{suggestedName}</span>
                                                                </div>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setFormData({ ...formData, name: suggestedName })}
                                                                    className="btn btn-primary text-xs font-medium shrink-0"
                                                                    style={{ padding: '3px 12px', borderRadius: 8 }}
                                                                >
                                                                    {t('common.apply')}
                                                                </button>
                                                            </div>
                                                        )}
                                                    </div>
                                                    <div>
                                                        <label className="form-label">{t('editor.alias')} <HelpTooltip textKey="help.aliasTooltip" /></label>
                                                        <div className="flex gap-2">
                                                            <input
                                                                type="text"
                                                                value={formData.alias}
                                                                onChange={e => setFormData({ ...formData, alias: e.target.value })}
                                                                className="form-input font-mono text-sm"
                                                            />
                                                            <button
                                                                onClick={() => setFormData({ ...formData, alias: generateAlias() })}
                                                                className="btn btn-secondary"
                                                                title={t('editor.generateRandom')}
                                                            >
                                                                🎲
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <div>
                                                        <label className="form-label">{t('campaigns.group')}</label>
                                                        <div className="flex gap-2">
                                                            <select
                                                                value={formData.group_id}
                                                                onChange={e => setFormData({ ...formData, group_id: e.target.value })}
                                                                className="form-select"
                                                            >
                                                            <option value="">{t('editor.noGroup')}</option>
                                                            {groups.map(g => <option key={g.id} value={g.id}>{g.name}</option>)}
                                                        </select>
                                                            {canManageGroups('campaigns') && (
                                                            <button
                                                                type="button"
                                                                className="btn btn-secondary btn-icon"
                                                                onClick={() => setShowGroupsModal(true)}
                                                                title={t('groupsModal.campaignGroups')}
                                                            >
                                                                <Plus className="w-4 h-4" />
                                                            </button>
                                                            )}
                                                        </div>
                                                    </div>
                                                    
                                                    <div className="pt-2 border-t" style={{ borderColor: 'var(--color-border)' }}>
                                                        <label className="form-label">{t('editor.rotationType')}</label>
                                                        <select
                                                            value={formData.rotation_type}
                                                            onChange={e => setFormData({ ...formData, rotation_type: e.target.value })}
                                                            className="form-select"
                                                        >
                                                            <option value="position">{t('rotationType.position')}</option>
                                                            <option value="weight">{t('rotationType.weight')}</option>
                                                        </select>
                                                    </div>

                                                    <div>
                                                        <label className="form-label">{t('editor.clickApiToken')}</label>
                                                        <div className="flex gap-2">
                                                            <input
                                                                type="text"
                                                                value={formData.token || ''}
                                                                readOnly
                                                                className="form-input font-mono text-sm"
                                                                placeholder="3pTKR1fmNNHgp4X9"
                                                                title={t('editor.clickApiTokenHint')}
                                                            />
                                                            <button
                                                                type="button"
                                                                className="btn btn-secondary btn-icon"
                                                                onClick={copyToken}
                                                                disabled={!formData.token}
                                                                title={t('common.copy')}
                                                            >
                                                                {tokenCopySuccess ? <Check className="w-4 h-4" /> : <Copy className="w-4 h-4" />}
                                                            </button>
                                                            <button
                                                                type="button"
                                                                className="btn btn-secondary btn-icon"
                                                                onClick={regenerateToken}
                                                                disabled={tokenBusy || !activeCampaignId}
                                                                title={t('editor.regenerateToken') || t('common.refresh')}
                                                            >
                                                                <RefreshCw className={`w-4 h-4 ${tokenBusy ? 'animate-spin' : ''}`} />
                                                            </button>
                                                        </div>
                                                        <p className="text-xs mt-2" style={{ color: 'var(--color-text-muted)' }}>
                                                            {t('editor.clickApiTokenHint')}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>

                                            <div className="md:col-span-1 border rounded-xl overflow-hidden" style={{ borderColor: 'var(--color-border)' }}>
                                                <div className="px-4 py-2" style={{ backgroundColor: 'var(--color-bg-hover)', borderBottom: '1px solid var(--color-border)' }}>
                                                    <h3 className="font-semibold text-sm" style={{ color: 'var(--color-text-primary)' }}>{t('editor.domain')} & {t('editor.trafficSource')}</h3>
                                                </div>
                                                <div className="p-4 space-y-4">
                                                    <div>
                                                        <label className="form-label">{t('editor.domain')}</label>
                                                        <select
                                                            value={formData.domain_id}
                                                            onChange={e => setFormData({ ...formData, domain_id: e.target.value })}
                                                            className="form-select"
                                                        >
                                                            <option value="">{t('editor.indexDomain')}</option>
                                                            {/* A campaign can sit on a domain this user is not
                                                                allowed to manage: keep it selected instead of
                                                                silently showing the default. */}
                                                            {formData.domain_id && !domains.some(d => d.id == formData.domain_id) && (
                                                                <option value={formData.domain_id}>{formData.domain_name || `#${formData.domain_id}`}</option>
                                                            )}
                                                            {domains.map(d => <option key={d.id} value={d.id}>{d.name}</option>)}
                                                        </select>
                                                    </div>
                                                    <div>
                                                        <label className="form-label">{t('editor.trafficSource')}</label>
                                                        <div className="flex gap-2">
                                                            <select
                                                                value={formData.source_id}
                                                                onChange={e => handleSourceChange(e.target.value)}
                                                                className="form-select"
                                                            >
                                                                <option value="">{t('editor.organicTraffic')}</option>
                                                                {sources.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
                                                            </select>
                                                            <button
                                                                type="button"
                                                                className="btn btn-secondary btn-icon"
                                                                onClick={() => setShowSourceEditor(true)}
                                                                title={t('sources.title')}
                                                            >
                                                                <Plus className="w-4 h-4" />
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <div className="pt-4 flex flex-col gap-3" style={{ borderTop: '1px solid var(--color-border)' }}>
                                                <div>
                                                    <label className="form-label">{t('editor.uniqueness')} <HelpTooltip textKey="help.uniquenessTooltip" /></label>
                                                    <select
                                                        value={formData.uniqueness_method}
                                                        onChange={e => setFormData({ ...formData, uniqueness_method: e.target.value })}
                                                        className="form-select"
                                                    >
                                                        <option value="IP">{t('editor.uniquenessIp')}</option>
                                                        <option value="IP_UA">{t('editor.uniquenessIpUa')}</option>
                                                        <option value="Cookies">{t('editor.uniquenessCookies')}</option>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label className="form-label">{t('editor.uniquenessHours')}</label>
                                                    <input
                                                        type="number" min="1" max="8760"
                                                        value={formData.uniqueness_hours}
                                                        onChange={e => setFormData({ ...formData, uniqueness_hours: e.target.value })}
                                                        className="form-input"
                                                    />
                                                </div>
                                            </div>


                                            <div className="pt-4 mt-4" style={{ borderTop: '1px solid var(--color-border)' }}>
                                                <label className="form-label">{t('editor.campaignUrl')}</label>
                                                <div className="flex gap-2">
                                                    <input
                                                        type="text"
                                                        value={getCampaignUrl()}
                                                        readOnly
                                                        className="form-input text-xs"
                                                        style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-secondary)' }}
                                                    />
                                                    <button onClick={copyUrl} className="btn btn-secondary btn-icon">
                                                        {copySuccess ? <Check className="w-4 h-4" /> : <Copy className="w-4 h-4" />}
                                                    </button>
                                                </div>
                                            </div>

                                            {/* Test link — the real routing, zero statistics. */}
                                            {formData.test_signature && (
                                                <div className="pt-4 mt-4" style={{ borderTop: '1px solid var(--color-border)' }}>
                                                    <label className="form-label">{t('editor.testLink', 'Test link')}</label>
                                                    <div className="flex gap-2">
                                                        <input
                                                            type="text"
                                                            value={getTestUrl()}
                                                            readOnly
                                                            className="form-input text-xs"
                                                            style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-secondary)' }}
                                                        />
                                                        <button onClick={copyTestUrl} className="btn btn-secondary btn-icon" title={t('editor.copyUrl')}>
                                                            {testCopySuccess ? <Check className="w-4 h-4" /> : <Copy className="w-4 h-4" />}
                                                        </button>
                                                    </div>
                                                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2 mt-2" style={{ fontSize: '12px', color: 'var(--color-text-muted)' }}>
                                                        <label className="flex items-center gap-1.5">
                                                            <span>_geo</span>
                                                            <input
                                                                type="text"
                                                                value={testGeo}
                                                                maxLength={2}
                                                                placeholder="DE"
                                                                onChange={e => setTestGeo(e.target.value.replace(/[^A-Za-z]/g, '').toUpperCase())}
                                                                className="form-input"
                                                                style={{ width: '52px', padding: '4px 8px' }}
                                                            />
                                                        </label>
                                                        <label className="flex items-center gap-1.5 cursor-pointer">
                                                            <input
                                                                type="checkbox"
                                                                checked={testDbg}
                                                                onChange={e => setTestDbg(e.target.checked)}
                                                            />
                                                            <span>_dbg=1</span>
                                                        </label>
                                                        <span>{t('editor.testLinkHint', 'Real routing, nothing is logged. _geo tests another country, _dbg shows why each stream won or lost.')}</span>
                                                    </div>
                                                </div>
                                            )}

                                            {/* Social Link Preview Section */}
                                            <div style={{ marginTop: '24px', paddingTop: '24px', borderTop: '1px solid var(--color-border)' }}>
                                                <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '8px' }}>
                                                    <Globe size={18} style={{ color: 'var(--color-primary)' }} />
                                                    <h3 style={{ fontSize: '15px', fontWeight: '600', color: 'var(--color-text-primary)', margin: 0 }}>
                                                        {t('socialPreview.title')}
                                                    </h3>
                                                </div>
                                                <p style={{ fontSize: '0.82rem', color: 'var(--color-text-muted)', margin: '0 0 12px' }}>
                                                    {t('socialPreview.hint')}
                                                </p>

                                                {!formData.social_preview?.ack && (
                                                    <div style={{ padding: 12, marginBottom: 12, borderRadius: 8, background: 'rgba(245,158,11,0.08)', border: '1px solid rgba(245,158,11,0.4)', fontSize: '0.8rem' }}>
                                                        <div style={{ display: 'flex', gap: 8, alignItems: 'flex-start' }}>
                                                            <AlertTriangle size={16} style={{ color: '#f59e0b', flexShrink: 0, marginTop: 2 }} />
                                                            <div>
                                                                {t('socialPreview.disclaimer')}
                                                                <label style={{ display: 'flex', gap: 6, alignItems: 'center', marginTop: 8, cursor: 'pointer' }}>
                                                                    <input type="checkbox" checked={!!formData.social_preview?.enabled}
                                                                        onChange={e => setFormData({ ...formData, social_preview: { ...formData.social_preview, enabled: e.target.checked, ack: e.target.checked } })} />
                                                                    {t('socialPreview.ack')}
                                                                </label>
                                                            </div>
                                                        </div>
                                                    </div>
                                                )}
                                                {formData.social_preview?.ack && (
                                                    <label style={{ display: 'flex', gap: 8, alignItems: 'center', fontSize: '0.82rem', marginBottom: 12 }}>
                                                        <input type="checkbox" checked={!!formData.social_preview?.enabled}
                                                            onChange={e => setFormData({ ...formData, social_preview: { ...formData.social_preview, enabled: e.target.checked } })} />
                                                        {t('socialPreview.enable')}
                                                    </label>
                                                )}

                                                {(formData.social_preview?.enabled || formData.social_preview?.ack) && (
                                                    <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 12, marginBottom: 12 }}>
                                                        <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: '0.8rem', color: 'var(--color-text-muted)' }}>
                                                            {t('socialPreview.titleLabel')}
                                                            <input className="input" value={formData.social_preview?.title || ''}
                                                                onChange={e => setFormData({ ...formData, social_preview: { ...formData.social_preview, title: e.target.value } })} />
                                                        </label>
                                                        <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: '0.8rem', color: 'var(--color-text-muted)' }}>
                                                            {t('socialPreview.imageLabel')}
                                                            <input className="input" placeholder="https://… or /uploads/…" value={formData.social_preview?.image || ''}
                                                                onChange={e => setFormData({ ...formData, social_preview: { ...formData.social_preview, image: e.target.value } })} />
                                                        </label>
                                                        <label style={{ display: 'flex', flexDirection: 'column', gap: 4, fontSize: '0.8rem', color: 'var(--color-text-muted)', gridColumn: '1 / -1' }}>
                                                            {t('socialPreview.descriptionLabel')}
                                                            <textarea className="input" rows={2} value={formData.social_preview?.description || ''}
                                                                onChange={e => setFormData({ ...formData, social_preview: { ...formData.social_preview, description: e.target.value } })} />
                                                        </label>
                                                    </div>
                                                )}

                                                {formData.social_preview?.enabled && (
                                                    <div>
                                                        <div style={{ fontSize: '0.75rem', color: 'var(--color-text-muted)', marginBottom: 6 }}>{t('socialPreview.cardPreview')}</div>
                                                        <div style={{ maxWidth: 420, border: '1px solid var(--color-border)', borderRadius: 10, overflow: 'hidden' }}>
                                                            {formData.social_preview?.image ? (
                                                                <div style={{ height: 140, background: 'var(--color-bg-secondary, #f1f5f9)', display: 'flex', alignItems: 'center', justifyContent: 'center', overflow: 'hidden' }}>
                                                                    <img src={formData.social_preview.image} alt="" style={{ width: '100%', height: '100%', objectFit: 'cover' }}
                                                                        onError={e => { e.target.style.display = 'none'; }} />
                                                                </div>
                                                            ) : (
                                                                <div style={{ height: 80, background: 'var(--color-bg-secondary, #f1f5f9)', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: '0.75rem', color: 'var(--color-text-muted)' }}>
                                                                    {t('socialPreview.noImage')}
                                                                </div>
                                                            )}
                                                            <div style={{ padding: '8px 12px', background: 'var(--color-bg-card)' }}>
                                                                <div style={{ fontSize: '0.65rem', color: 'var(--color-text-muted)', textTransform: 'uppercase' }}>
                                                                    {typeof window !== 'undefined' ? window.location.hostname : ''}
                                                                </div>
                                                                <div style={{ fontSize: '0.85rem', fontWeight: 600, color: 'var(--color-text-primary)' }}>
                                                                    {formData.social_preview?.title || t('socialPreview.noTitle')}
                                                                </div>
                                                                {formData.social_preview?.description && (
                                                                    <div style={{ fontSize: '0.75rem', color: 'var(--color-text-muted)' }}>
                                                                        {formData.social_preview.description.length > 90
                                                                            ? formData.social_preview.description.slice(0, 90) + '…'
                                                                            : formData.social_preview.description}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>

                                            {/* Zone Killer Section */}
                                            {activeCampaignId && (
                                                <div style={{ marginTop: '24px', paddingTop: '24px', borderTop: '1px solid var(--color-border)' }}>
                                                    <ZoneKillerCard campaignId={activeCampaignId} t={t} />
                                                </div>
                                            )}

                                            {/* Bot Challenge Section */}
                                            <div style={{ marginTop: '24px', paddingTop: '24px', borderTop: '1px solid var(--color-border)' }}>
                                                <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '8px' }}>
                                                    <Shield size={18} style={{ color: 'var(--color-primary)' }} />
                                                    <h3 style={{ fontSize: '15px', fontWeight: '600', color: 'var(--color-text-primary)', margin: 0 }}>
                                                        {t('challenge.sectionTitle')}
                                                    </h3>
                                                </div>
                                                <p style={{ fontSize: '13px', color: 'var(--color-text-muted)', marginBottom: '16px' }}>
                                                    {t('challenge.sectionDesc')}
                                                </p>

                                                {/* Email info banner */}
                                                {formData.source_id && (
                                                    <div style={{ background: 'var(--color-info-bg, #eff6ff)', border: '1px solid var(--color-info-border, #bfdbfe)', borderRadius: '8px', padding: '12px 14px', marginBottom: '16px', display: 'flex', gap: '10px' }}>
                                                        <span style={{ fontSize: '16px' }}>✉️</span>
                                                        <div>
                                                            <div style={{ fontSize: '13px', fontWeight: '600', color: 'var(--color-info-text, #1d4ed8)', marginBottom: '2px' }}>{t('challenge.infoEmailTitle')}</div>
                                                            <div style={{ fontSize: '12px', color: 'var(--color-info-text, #1d4ed8)' }}>{t('challenge.infoEmailDesc')}</div>
                                                        </div>
                                                    </div>
                                                )}

                                                <div style={{ display: 'flex', flexDirection: 'column', gap: '8px', marginBottom: '16px' }}>
                                                    <label style={{ fontSize: '13px', fontWeight: '500', color: 'var(--color-text-secondary)', marginBottom: '4px', display: 'block' }}>
                                                        {t('challenge.typeLabel')}
                                                    </label>
                                                    {[
                                                        { value: 'none', label: t('challenge.typeNone'), desc: t('challenge.typeNoneDesc') },
                                                        { value: 'turnstile', label: t('challenge.typeTurnstile'), desc: t('challenge.typeTurnstileDesc') },
                                                        { value: 'recaptcha_v2', label: t('challenge.typeV2'), desc: t('challenge.typeV2Desc') },
                                                        { value: 'recaptcha_v3', label: t('challenge.typeV3'), desc: t('challenge.typeV3Desc') },
                                                        { value: 'custom', label: t('challenge.typeCustom'), desc: t('challenge.typeCustomDesc') },
                                                    ].map(opt => (
                                                        <label key={opt.value} style={{ display: 'flex', alignItems: 'flex-start', gap: '10px', padding: '10px 14px', borderRadius: '8px', border: `1px solid ${formData.challenge_type === opt.value ? 'var(--color-primary)' : 'var(--color-border)'}`, background: formData.challenge_type === opt.value ? 'var(--color-primary-alpha, rgba(79,70,229,0.06))' : 'var(--color-bg-card)', cursor: 'pointer' }}>
                                                            <input
                                                                type="radio"
                                                                name="challenge_type"
                                                                value={opt.value}
                                                                checked={formData.challenge_type === opt.value}
                                                                onChange={e => setFormData(prev => ({ ...prev, challenge_type: e.target.value }))}
                                                                style={{ marginTop: '4px', width: '16px', height: '16px', flexShrink: 0, cursor: 'pointer' }}
                                                            />
                                                            <div>
                                                                <div style={{ fontSize: '14px', fontWeight: '500', color: 'var(--color-text-primary)' }}>{opt.label}</div>
                                                                <div style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '2px' }}>{opt.desc}</div>
                                                            </div>
                                                        </label>
                                                    ))}
                                                </div>

                                                {/* Cloudflare Turnstile setup guide */}
                                                {formData.challenge_type === 'turnstile' && (
                                                    <div style={{ background: 'var(--color-warning-bg, #fffbeb)', border: '1px solid var(--color-warning-border, #fcd34d)', borderRadius: '10px', padding: '14px 16px', marginBottom: '4px' }}>
                                                        <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '10px' }}>
                                                            <span style={{ fontSize: '15px' }}>⚡</span>
                                                            <span style={{ fontSize: '13px', fontWeight: '700', color: 'var(--color-warning-text, #92400e)' }}>
                                                                {t('challenge.setupGuideTitle')}
                                                            </span>
                                                        </div>
                                                        <ol style={{ margin: 0, paddingLeft: '18px', display: 'flex', flexDirection: 'column', gap: '6px' }}>
                                                            <li style={{ fontSize: '12px', color: 'var(--color-warning-text, #92400e)', lineHeight: '1.5' }}>
                                                                {t('challenge.setupStep1')}{' '}
                                                                <a
                                                                    href="https://dash.cloudflare.com/?to=/:account/turnstile"
                                                                    target="_blank"
                                                                    rel="noreferrer"
                                                                    style={{ color: 'var(--color-primary)', fontWeight: '600', textDecoration: 'underline' }}
                                                                >
                                                                    Cloudflare Turnstile ↗
                                                                </a>
                                                            </li>
                                                            <li style={{ fontSize: '12px', color: 'var(--color-warning-text, #92400e)', lineHeight: '1.5' }}>
                                                                {t('challenge.setupStep3')}{' '}
                                                                <strong>{t('challenge.setupStep3Path')}</strong>
                                                            </li>
                                                            <li style={{ fontSize: '12px', color: 'var(--color-warning-text, #92400e)', lineHeight: '1.5' }}>
                                                                {t('challenge.setupStep4')}
                                                            </li>
                                                        </ol>
                                                    </div>
                                                )}

                                                {/* reCAPTCHA setup guide */}
                                                {(formData.challenge_type === 'recaptcha_v2' || formData.challenge_type === 'recaptcha_v3') && (
                                                    <div style={{ background: 'var(--color-warning-bg, #fffbeb)', border: '1px solid var(--color-warning-border, #fcd34d)', borderRadius: '10px', padding: '14px 16px', marginBottom: '4px' }}>
                                                        <div style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '10px' }}>
                                                            <span style={{ fontSize: '15px' }}>⚡</span>
                                                            <span style={{ fontSize: '13px', fontWeight: '700', color: 'var(--color-warning-text, #92400e)' }}>
                                                                {t('challenge.setupGuideTitle')}
                                                            </span>
                                                        </div>
                                                        <ol style={{ margin: 0, paddingLeft: '18px', display: 'flex', flexDirection: 'column', gap: '6px' }}>
                                                            <li style={{ fontSize: '12px', color: 'var(--color-warning-text, #92400e)', lineHeight: '1.5' }}>
                                                                {t('challenge.setupStep1')}{' '}
                                                                <a
                                                                    href="https://www.google.com/recaptcha/admin/create"
                                                                    target="_blank"
                                                                    rel="noreferrer"
                                                                    style={{ color: 'var(--color-primary)', fontWeight: '600', textDecoration: 'underline' }}
                                                                >
                                                                    Google reCAPTCHA Admin ↗
                                                                </a>
                                                            </li>
                                                            <li style={{ fontSize: '12px', color: 'var(--color-warning-text, #92400e)', lineHeight: '1.5' }}>
                                                                {t('challenge.setupStep2', {
                                                                    type: formData.challenge_type === 'recaptcha_v2' ? "v2 («I'm not a robot»)" : 'v3'
                                                                })}
                                                            </li>
                                                            <li style={{ fontSize: '12px', color: 'var(--color-warning-text, #92400e)', lineHeight: '1.5' }}>
                                                                {t('challenge.setupStep3')}{' '}
                                                                <strong>{t('challenge.setupStep3Path')}</strong>
                                                            </li>
                                                            <li style={{ fontSize: '12px', color: 'var(--color-warning-text, #92400e)', lineHeight: '1.5' }}>
                                                                {t('challenge.setupStep4')}
                                                            </li>
                                                        </ol>
                                                    </div>
                                                )}

                                                {formData.challenge_type === 'custom' && (
                                                    <div>
                                                        <label style={{ fontSize: '13px', fontWeight: '500', color: 'var(--color-text-secondary)', marginBottom: '6px', display: 'block' }}>
                                                            {t('challenge.customCodeLabel')}
                                                        </label>
                                                        <textarea
                                                            value={formData.challenge_custom_code}
                                                            onChange={e => setFormData(prev => ({ ...prev, challenge_custom_code: e.target.value }))}
                                                            rows={8}
                                                            placeholder={t('challenge.customCodePlaceholder')}
                                                            style={{ width: '100%', padding: '12px', borderRadius: '8px', border: '1px solid var(--color-border)', background: 'var(--color-bg-input)', color: 'var(--color-text-primary)', fontSize: '13px', fontFamily: 'monospace', resize: 'vertical' }}
                                                        />
                                                        <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '6px' }}>
                                                            {t('challenge.customCodeHint')}
                                                        </p>
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    )}

                                    {/* Finance Tab */}
                                    {activeTab === 'finance' && (
                                        <div className="space-y-4">
                                            <div>
                                                <label className="form-label">{t('editor.rewardModel')} <HelpTooltip textKey="help.costModelTooltip" /></label>
                                                <select
                                                    value={formData.cost_model}
                                                    onChange={e => setFormData({ ...formData, cost_model: e.target.value, cost_apply: 1 })}
                                                    className="form-select"
                                                >
                                                    {costModels.map(m => (
                                                        <option key={m.value} value={m.value}>{m.label}</option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div>
                                                <label className="form-label">{t('editor.costValue')}</label>
                                                <input
                                                    type="number" step="any" min="0"
                                                    value={formData.cost_value}
                                                    onChange={e => setFormData({ ...formData, cost_value: e.target.value, cost_apply: 1 })}
                                                    className="form-input"
                                                />
                                                <p className="text-xs mt-1.5" style={{ color: 'var(--color-text-secondary)' }}>{t('editor.costHint')}</p>
                                            </div>
                                            {Number(formData.cost_apply) === 0 && Number(formData.cost_value) > 0 && (
                                                <div className="rounded-xl p-3 text-sm space-y-2" style={{ background: 'var(--color-bg-soft)', border: '1px solid var(--color-warning)' }}>
                                                    <p>{t('editor.costHeld')}</p>
                                                    <button type="button" className="btn btn-secondary btn-sm" onClick={() => setFormData({ ...formData, cost_apply: 1 })}>
                                                        {t('editor.costUse')}
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {/* Parameters Tab */}
                                    {activeTab === 'params' && (
                                        <div className="space-y-4">
                                            <div className="flex flex-wrap items-start justify-between gap-3">
                                                <div>
                                                    <p className="text-xs" style={{ color: 'var(--color-text-secondary)' }}>{t('editor.setupParams')}</p>
                                                    {activeSource && (
                                                        <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                                            {t('editor.trafficSource')}: <span style={{ color: 'var(--color-text-primary)', fontWeight: 600 }}>{activeSource.name}</span>
                                                        </p>
                                                    )}
                                                </div>
                                                <div className="flex items-center flex-wrap gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={copyFacebookParams}
                                                        className="btn btn-secondary text-xs py-1 px-2.5 rounded-xl font-medium flex items-center gap-1.5 whitespace-nowrap"
                                                        title={t('parameters.facebookParamsHint', 'Copy Facebook Ads URL Parameters (without leading ?) for pasting into Meta Ads Manager')}
                                                        style={copySuccess ? { backgroundColor: 'var(--color-success)', borderColor: 'var(--color-success)' } : {}}
                                                    >
                                                        {copySuccess ? (
                                                            <>
                                                                <Check className="w-3.5 h-3.5" />
                                                                {t('common.copied', 'Copied!')}
                                                            </>
                                                        ) : (
                                                            <>
                                                                <Copy className="w-3.5 h-3.5" />
                                                                {t('parameters.facebookParams', 'Facebook Parameters')}
                                                            </>
                                                        )}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={addCustomParameter}
                                                        className="btn btn-secondary text-xs py-1 px-2.5 rounded-xl font-medium whitespace-nowrap"
                                                    >
                                                        <Plus className="w-3.5 h-3.5" />
                                                        {t('parameters.addParam', 'Add Parameter')}
                                                    </button>
                                                </div>
                                            </div>

                                            {parseSourceParamRows(activeSource).length === 0 && (
                                                <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                                    {t('parameters.sourceDrivenHint', 'The parameter list comes from the campaign\'s traffic source — it stays generic until one is picked.')}
                                                </p>
                                            )}

                                            <div className="hidden @lg:grid grid-cols-12 gap-2 px-2 text-[11px] font-semibold uppercase tracking-wide" style={{ color: 'var(--color-text-muted)' }}>
                                                <span className="col-span-3">{t('sourceEditor.alias')}</span>
                                                <span className="col-span-3">{t('sourceEditor.param')}</span>
                                                <span className="col-span-6">{t('sourceEditor.sourceMacro')}</span>
                                            </div>

                                            <div className="space-y-2 max-h-[420px] overflow-y-auto pr-1">
                                                {displayParameters.map(param => {
                                                    const hasMapping = Object.prototype.hasOwnProperty.call(formData.parameters || {}, param.key);
                                                    return (
                                                        <div key={param.key} className="grid grid-cols-[minmax(0,1fr)_auto] @lg:grid-cols-12 items-center gap-2 p-2 rounded-xl transition-colors" style={{ backgroundColor: 'var(--color-bg-soft)' }}>
                                                            <span className="@lg:col-span-3 text-xs font-medium truncate min-w-0" style={{ color: 'var(--color-text-primary)' }} title={param.label}>
                                                                {param.label}
                                                            </span>
                                                            <code className="@lg:col-span-3 text-xs px-2 py-1 rounded-lg border truncate max-w-[10rem] @lg:max-w-none" style={{ backgroundColor: 'var(--color-bg-card)', borderColor: 'var(--color-border)', color: 'var(--color-text-muted)' }} title={param.key}>
                                                                {param.key}
                                                            </code>
                                                            <div className="col-span-2 @lg:col-span-6 flex items-center gap-2 min-w-0">
                                                                <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>=</span>
                                                                <input
                                                                    type="text"
                                                                    placeholder="{{macro}} or {keyword}"
                                                                    value={formData.parameters?.[param.key] ?? ''}
                                                                    onChange={event => setFormData(prev => ({
                                                                        ...prev,
                                                                        parameters: { ...(prev.parameters || {}), [param.key]: event.target.value }
                                                                    }))}
                                                                    className="form-input text-xs font-mono flex-1 min-w-0 py-1.5 rounded-xl"
                                                                />
                                                                {hasMapping && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => clearParameter(param.key)}
                                                                        className="btn btn-ghost btn-icon btn-sm flex-shrink-0"
                                                                        title={t('common.clear')}
                                                                        aria-label={`${t('common.clear')}: ${param.key}`}
                                                                    >
                                                                        <X className="w-3.5 h-3.5" />
                                                                    </button>
                                                                )}
                                                            </div>
                                                        </div>
                                                    );
                                                })}
                                            </div>

                                            <details
                                                className="pt-3"
                                                style={{ borderTop: '1px solid var(--color-border)' }}
                                            >
                                                <summary className="text-xs font-semibold cursor-pointer select-none" style={{ color: 'var(--color-text-secondary)' }}>
                                                    {t('parameters.additionalSubIds', 'Sub IDs (sub_id_1 .. sub_id_30)')}
                                                </summary>
                                                <div className="grid grid-cols-1 @lg:grid-cols-2 gap-2 mt-3 max-h-60 overflow-y-auto pr-1">
                                                    {CAMPAIGN_SUB_ID_KEYS.map(subKey => (
                                                        <div key={subKey} className="flex items-center gap-2">
                                                            <code className="text-xs w-20 flex-shrink-0" style={{ color: 'var(--color-text-muted)' }}>{subKey}</code>
                                                            <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>=</span>
                                                            <input
                                                                type="text"
                                                                value={formData.parameters?.[subKey] ?? ''}
                                                                onChange={event => setFormData(prev => ({
                                                                    ...prev,
                                                                    parameters: { ...(prev.parameters || {}), [subKey]: event.target.value }
                                                                }))}
                                                                className="form-input text-xs font-mono py-1 rounded-lg flex-1 min-w-0"
                                                            />
                                                        </div>
                                                    ))}
                                                </div>
                                            </details>
                                        </div>
                                    )}

                                    {/* Integrations Tab */}
                                    {activeTab === 'integrations' && (
                                        <div className="space-y-4">
                                            {/* Cost Sync: spend sources + match diagnostics for THIS campaign */}
                                            <div style={{
                                                border: '1px solid var(--color-border)',
                                                borderRadius: '16px',
                                                padding: '14px 16px',
                                                background: 'var(--color-bg-card)'
                                            }}>
                                                <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                                                    <div style={{ fontWeight: 600, fontSize: '14px', color: 'var(--color-text-primary)' }}>
                                                        {t('streamRefine.costSyncTitle', 'Cost Sync')}
                                                    </div>
                                                    <div className="flex items-center flex-wrap gap-2">
                                                        <button
                                                            type="button"
                                                            onClick={() => setShowAddCostConnModal(true)}
                                                            className="btn btn-secondary text-xs py-1 px-2.5 rounded-xl flex items-center gap-1.5 whitespace-nowrap"
                                                        >
                                                            <Plus className="w-3.5 h-3.5" />
                                                            {t('streamRefine.addCostConnection', 'Add Cost Connection')}
                                                        </button>
                                                    </div>
                                                </div>

                                                {/* Match diagnostics: do the clicks carry the ad IDs? */}
                                                {costMatch && (
                                                    <div style={{
                                                        padding: '10px 12px',
                                                        borderRadius: '8px',
                                                        marginBottom: '12px',
                                                        fontSize: '13px',
                                                        border: '1px solid var(--color-border)',
                                                        background: (costMatch.clicks7d > 0 && (costMatch.with_ad_id > 0 || costMatch.with_adset_id > 0 || costMatch.with_campaign_id > 0))
                                                            ? 'color-mix(in srgb, var(--color-success) 12%, transparent)'
                                                            : 'var(--color-bg-soft)',
                                                        color: 'var(--color-text-primary)'
                                                    }}>
                                                        {costMatch.clicks7d === 0 && (
                                                            <span>{t('costSync.noClicks', 'No clicks in the last 7 days — nothing to attach spend to yet.')}</span>
                                                        )}
                                                        {costMatch.clicks7d > 0 && (costMatch.with_ad_id > 0 || costMatch.with_adset_id > 0 || costMatch.with_campaign_id > 0) ? (
                                                            <span>
                                                                {t('costSync.matchOk', 'Last 7 days')}: {costMatch.clicks7d} clicks · ad_id ×{costMatch.with_ad_id} · adset_id ×{costMatch.with_adset_id} · campaign_id ×{costMatch.with_campaign_id}
                                                            </span>
                                                        ) : costMatch.clicks7d > 0 ? (
                                                            <span>
                                                                {t('costSync.matchWarn', 'Clicks of the last 7 days carry no ad_id / adset_id / campaign_id — imported spend will not attach. Pick a traffic source (e.g. Facebook) in the campaign settings so the URL parameters reach the tracker.')}
                                                            </span>
                                                        ) : null}
                                                        {costMatch.source_name && (
                                                            <span style={{ color: 'var(--color-text-muted)' }}> · {t('costSync.source', 'Source')}: {costMatch.source_name}</span>
                                                        )}
                                                    </div>
                                                )}

                                                {/* Pull connections (Facebook / Google Ads / TikTok) */}
                                                {costConns.length === 0 ? (
                                                    <p className="text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                                        {t('costSync.noConnections', 'No cost connections yet — create one under Integrations (Facebook Costs / TikTok Ads) or Aggregators.')}
                                                    </p>
                                                ) : (
                                                    <div className="space-y-2">
                                                        {costConns.map(conn => (
                                                            <div key={conn.id} className="flex items-center justify-between gap-2" style={{ fontSize: '13px' }}>
                                                                <div className="flex items-center gap-2" style={{ color: 'var(--color-text-primary)' }}>
                                                                    <span className="badge badge-secondary">{conn.engine}</span>
                                                                    <span>{conn.name}</span>
                                                                    {!Number.isInteger(Number(conn.is_active)) || Number(conn.is_active) === 0 ? (
                                                                        <span style={{ color: 'var(--color-text-muted)' }}>({t('costSync.paused', 'paused')})</span>
                                                                    ) : null}
                                                                    {conn.last_sync_at && (
                                                                        <span style={{ color: 'var(--color-text-muted)' }}>
                                                                            · {t('costSync.lastSync')}: {String(conn.last_sync_at).slice(0, 16).replace('T', ' ')}
                                                                            {conn.last_sync_status === 'error' ? ' ⚠' : ''}
                                                                        </span>
                                                                    )}
                                                                </div>
                                                                <button
                                                                    type="button"
                                                                    className="btn btn-secondary"
                                                                    style={{ padding: '4px 10px', fontSize: '12px' }}
                                                                    disabled={syncingConnId === conn.id}
                                                                    onClick={() => syncCostConnection(conn.id)}
                                                                >
                                                                    {syncingConnId === conn.id ? t('common.saving') : t('costSync.syncNow', 'Sync now')}
                                                                </button>
                                                            </div>
                                                        ))}
                                                        {syncResult && (
                                                            <p className="text-xs" style={{ color: 'var(--color-text-secondary)' }}>{syncResult}</p>
                                                        )}
                                                    </div>
                                                )}

                                                {/* Push endpoint (Dolphin / Fbtool) — ready for THIS campaign */}
                                                <div style={{ marginTop: '12px', paddingTop: '10px', borderTop: '1px solid var(--color-border)' }}>
                                                    <div style={{ fontSize: '13px', fontWeight: 500, color: 'var(--color-text-primary)', marginBottom: '4px' }}>
                                                        Dolphin / Fbtool — {t('costSync.pushHint', 'cost push URL for this campaign (API key: Users page, write permissions)')}
                                                    </div>
                                                    <code className="text-xs" style={{ color: 'var(--color-text-secondary)', wordBreak: 'break-all' }}>
                                                        POST {trackerUrl}/admin_api/v1/campaigns/{activeCampaignId}/update_costs
                                                    </code>
                                                </div>
                                            </div>

                                            {/* One-click attachment from the central Pixel Vault. The backend
                                                resolves the secret token and keeps the campaign snapshot synced. */}
                                            <div style={{
                                                border: '1px solid var(--color-border)',
                                                borderRadius: '16px',
                                                padding: '14px 16px',
                                                background: 'var(--color-bg-card)'
                                            }}>
                                                <div style={{ display: 'flex', alignItems: 'center', gap: '8px', fontWeight: 600, fontSize: '14px', color: 'var(--color-text-primary)', marginBottom: '10px' }}>
                                                    <Shield size={16} /> {t('pixelVault.attachPixel')}
                                                </div>
                                                <select
                                                    value={selectedPixelProfileId}
                                                    onChange={event => handleSelectPixelProfile(event.target.value)}
                                                    className="form-select"
                                                    disabled={!activeCampaignId || pixelProfileAttaching}
                                                >
                                                    <option value="">{t('pixelVault.noPixel')}</option>
                                                    {Object.entries(groupedPixelProfiles).map(([niche, profiles]) => (
                                                        <optgroup key={niche} label={`📁 ${t('pixelVault.niche')}: ${niche}`}>
                                                            {profiles.map(profile => {
                                                                const source = pixelPlatforms.find(platform => platform.id === profile.traffic_source)?.name || profile.traffic_source;
                                                                return (
                                                                    <option key={profile.id} value={profile.id} disabled={!profile.is_active}>
                                                                        {profile.name} ({profile.pixel_id}) · {source}{!profile.is_active ? ` — ${t('pixelVault.inactive')}` : ''}
                                                                    </option>
                                                                );
                                                            })}
                                                        </optgroup>
                                                    ))}
                                                </select>
                                                <p style={{ fontSize: '11px', color: 'var(--color-text-muted)', marginTop: '6px' }}>
                                                    {activeCampaignId ? t('pixelVault.pixelHint') : t('pixelVault.saveCampaignFirst')}
                                                </p>
                                                {pixelProfileMessage && (
                                                    <p style={{ fontSize: '11px', marginTop: '6px', color: pixelProfileMessage.type === 'success' ? 'var(--color-success, #10b981)' : 'var(--color-danger, #ef4444)' }}>
                                                        {pixelProfileMessage.text}
                                                    </p>
                                                )}
                                            </div>

                                            {/* Session recordings (organic sites): campaign-level switch,
                                                multi-page sessions, consent gate. */}
                                            <CampaignReplayCard
                                                campaignId={activeCampaignId}
                                                campaignName={formData.name}
                                                onNavigateAway={onClose}
                                            />

                                            <p className="text-xs mb-2" style={{ color: 'var(--color-text-secondary)' }}>{t('pixels.selectPlatform')}</p>

                                            {/* Existing pixels */}
                                            {pixels.map(px => {
                                                const platform = pixelPlatforms.find(p => p.id === px.type) || { name: px.type, icon: '📊' };
                                                return (
                                                    <div key={px.id} style={{
                                                        border: '1px solid var(--color-border)',
                                                        borderRadius: '16px',
                                                        padding: '14px 16px',
                                                        background: px.is_active ? 'var(--color-bg-card)' : 'var(--color-bg-soft)',
                                                        opacity: px.is_active ? 1 : 0.7
                                                    }}>
                                                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '8px' }}>
                                                            <div style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                                                                <span className="text-xl">{platform.icon}</span>
                                                                <span style={{ fontWeight: 600, fontSize: '14px' }}>{platform.name}</span>
                                                                <span style={{ fontSize: '12px', color: 'var(--color-text-muted)', fontFamily: 'monospace' }}>{px.pixel_id}</span>
                                                                {px.profile_name && (
                                                                    <span style={{ fontSize: '10px', color: 'var(--color-primary)', background: 'var(--color-primary-light)', padding: '2px 6px', borderRadius: '6px' }}>
                                                                        {t('pixelVault.vaultProfile')}: {px.profile_name}
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <div style={{ display: 'flex', gap: '8px', alignItems: 'center' }}>
                                                                <label style={{ display: 'flex', alignItems: 'center', gap: '6px', cursor: 'pointer', fontSize: '12px', color: 'var(--color-text-secondary)' }}>
                                                                    <input type="checkbox" checked={!!px.is_active} onChange={async (e) => {
                                                                        try {
                                                                            await cachedPost('save_campaign_pixel', { ...px, is_active: e.target.checked ? 1 : 0 });
                                                                            fetchPixels();
                                                                        } catch (err) { console.error(err); }
                                                                    }} />
                                                                    {t('pixels.active')}
                                                                </label>
                                                                <button onClick={() => openPixelForEdit(px)} className="action-btn" style={{ padding: '4px' }} title={t('common.edit')}>
                                                                    <Edit3 size={14} />
                                                                </button>
                                                                <button onClick={() => {
                                                                    if (confirm(t('pixels.confirmDelete'))) {
                                                                        cachedPost('delete_campaign_pixel', { id: px.id }).then(() => fetchPixels());
                                                                    }
                                                                }} className="action-btn text-red" style={{ padding: '4px' }}>
                                                                    <Trash2 size={14} />
                                                                </button>
                                                            </div>
                                                        </div>
                                                        <div style={{ fontSize: '12px', color: 'var(--color-text-muted)' }}>
                                                            {t('pixels.events')}: {px.events}
                                                            {px.token && <span> • Token: ••••{px.token.slice(-4)}</span>}
                                                            {px.type === 'google_ads' && Number(px.connection_id) > 0 && (
                                                                <span> • {t('pixels.gadsServerSide')}: {costConns.find(c => String(c.id) === String(px.connection_id))?.name || `#${px.connection_id}`}</span>
                                                            )}
                                                        </div>
                                                        {px.proxy_masked && (
                                                            <div style={{ marginTop: '3px', fontSize: '12px', color: 'var(--color-text-muted)', wordBreak: 'break-all' }}>
                                                                {t('pixelVault.proxyShort')}: <span style={{ fontFamily: 'monospace' }}>{px.proxy_masked}</span>
                                                                {px.pixel_profile_id ? ` (${px.proxy_source === 'profile' ? t('pixelVault.proxyFromProfile') : t('pixelVault.proxyOwn')})` : ''}
                                                            </div>
                                                        )}
                                                    </div>
                                                );
                                            })}

                                            {/* Add pixel form */}
                                            {editingPixel ? (
                                                <div style={{ border: '1px solid var(--color-primary)', borderRadius: '16px', padding: '16px', background: 'var(--color-primary-light)' }}>
                                                    <div style={{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: '12px' }}>
                                                        <span className="text-xl">{pixelPlatforms.find(p => p.id === pixelForm.type)?.icon}</span>
                                                        <span style={{ fontWeight: 600, fontSize: '14px' }}>{pixelPlatforms.find(p => p.id === pixelForm.type)?.name}</span>
                                                    </div>
                                                    <div className="space-y-3">
                                                        <div>
                                                            <PixelPicker
                                                                label={t('pixels.pixelId')}
                                                                value={pixelForm.pixel_id}
                                                                onPick={(patch) => setPixelForm(prev => ({ ...prev, ...patch }))}
                                                            />
                                                            {pixelForm.type === 'google_ads' && (
                                                                <p style={{ fontSize: '11px', color: 'var(--color-text-muted)', marginTop: '4px' }}>{t('pixels.gadsPixelIdHint')}</p>
                                                            )}
                                                        </div>
                                                        {pixelForm.type !== 'google_ads' && (
                                                        <div>
                                                            <label className="form-label">{t('pixels.apiToken')}</label>
                                                            <input
                                                                type="text"
                                                                value={pixelForm.token}
                                                                onChange={e => setPixelForm({ ...pixelForm, token: e.target.value })}
                                                                placeholder="EAAxxxx..."
                                                                className="form-input font-mono text-sm"
                                                            />
                                                        </div>
                                                        )}
                                                        <div>
                                                            <label className="form-label">{t('pixels.events')}</label>
                                                            <input
                                                                type="text"
                                                                value={pixelForm.events}
                                                                onChange={e => setPixelForm({ ...pixelForm, events: e.target.value })}
                                                                className="form-input text-sm"
                                                            />
                                                            <p style={{ fontSize: '11px', color: 'var(--color-text-muted)', marginTop: '4px' }}>{t('pixels.eventsHint')}</p>
                                                        </div>

                                                        {/* Google Ads conversion upload — server-side, signed by a
                                                            Google Ads cost connection (core/GoogleAdsConversions.php). */}
                                                        {pixelForm.type === 'google_ads' && (() => {
                                                            const gadsConns = costConns.filter(c => c.engine === 'google_ads');
                                                            const statuses = gadsActions.statuses.length ? gadsActions.statuses : ['lead', 'registration', 'deposit', 'sale', 'rejected', 'trash'];
                                                            const hasMapping = Object.values(pixelForm.mapping || {}).some(v => String(v || '').trim() !== '');
                                                            return (
                                                            <div style={{ borderTop: '1px dashed var(--color-border)', paddingTop: '12px' }}>
                                                                <div style={{ fontWeight: 600, fontSize: '13px', marginBottom: '4px' }}>{t('pixels.gadsTitle')}</div>
                                                                <p style={{ fontSize: '11px', color: 'var(--color-text-muted)', marginBottom: '10px' }}>{t('pixels.gadsHint')}</p>

                                                                <label className="form-label">{t('pixels.gadsAccount')}</label>
                                                                <select
                                                                    className="form-input text-sm"
                                                                    value={pixelForm.connection_id || ''}
                                                                    onChange={e => setPixelForm({ ...pixelForm, connection_id: e.target.value, mapping: e.target.value === pixelForm.connection_id ? pixelForm.mapping : {} })}
                                                                >
                                                                    <option value="">{t('pixels.gadsNoAccount')}</option>
                                                                    {gadsConns.map(c => <option key={c.id} value={String(c.id)}>{c.name}</option>)}
                                                                </select>
                                                                {gadsConns.length === 0 && (
                                                                    <p style={{ fontSize: '11px', color: 'var(--color-text-muted)', marginTop: '4px' }}>{t('pixels.gadsConnectHint')}</p>
                                                                )}

                                                                {pixelForm.connection_id && (
                                                                    <div style={{ marginTop: '10px' }}>
                                                                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                                                                            <label className="form-label">{t('pixels.gadsMapping')}</label>
                                                                            <button type="button" className="btn btn-secondary btn-sm" onClick={() => loadGadsActions(pixelForm.connection_id)} disabled={gadsActions.loading} style={{ padding: '2px 8px' }}>
                                                                                <RefreshCw size={12} /> {t('pixels.gadsReload')}
                                                                            </button>
                                                                        </div>
                                                                        {gadsActions.loading && <p style={{ fontSize: '11px', color: 'var(--color-text-muted)' }}>{t('pixels.gadsLoading')}</p>}
                                                                        {gadsActions.error && <p style={{ fontSize: '11px', color: 'var(--color-danger, #ef4444)' }}>{gadsActions.error}</p>}
                                                                        {!gadsActions.loading && !gadsActions.error && gadsActions.list.length === 0 && (
                                                                            <p style={{ fontSize: '11px', color: 'var(--color-warning, #f59e0b)' }}>{t('pixels.gadsNoActions')}</p>
                                                                        )}
                                                                        <div style={{ display: 'grid', gap: '6px', marginTop: '6px', marginBottom: '10px' }}>
                                                                            {statuses.map(status => {
                                                                                const current = pixelForm.mapping?.[status] ?? '';
                                                                                const known = gadsActions.list.some(a => a.resource_name === current);
                                                                                return (
                                                                                    <div key={status} style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '8px', alignItems: 'center' }}>
                                                                                        <span style={{ fontSize: '12px', color: 'var(--color-text-secondary)' }}>{t('conversions.' + status, status)}</span>
                                                                                        <select
                                                                                            className="form-input text-sm"
                                                                                            value={current}
                                                                                            onChange={e => setPixelForm({ ...pixelForm, mapping: { ...pixelForm.mapping, [status]: e.target.value } })}
                                                                                        >
                                                                                            <option value="">{t('pixels.doNotSend')}</option>
                                                                                            {current && !known && <option value={current}>{current}</option>}
                                                                                            {gadsActions.list.map(a => <option key={a.resource_name} value={a.resource_name}>{a.name}</option>)}
                                                                                        </select>
                                                                                    </div>
                                                                                );
                                                                            })}
                                                                        </div>

                                                                        <ProxyInput
                                                                            label={t('pixels.proxy')}
                                                                            value={pixelForm.proxy_url}
                                                                            onChange={(val) => setPixelForm({ ...pixelForm, proxy_url: val })}
                                                                        />
                                                                        {pixels.find(px => px.id === pixelForm.id)?.pixel_profile_id ? (
                                                                            <p className="text-[11px] mt-1" style={{ color: 'var(--color-text-muted)' }}>{t('pixelVault.proxyInherit')}</p>
                                                                        ) : null}

                                                                        <div style={{ marginTop: '10px' }}>
                                                                            <button
                                                                                onClick={sendGadsTest}
                                                                                className="btn btn-secondary btn-sm"
                                                                                disabled={!hasMapping || capiTesting}
                                                                            >
                                                                                <Play size={14} /> {capiTesting ? t('pixels.sending') : t('pixels.gadsTest')}
                                                                            </button>
                                                                            {capiTest && (
                                                                                <p style={{ fontSize: '11px', marginTop: '6px', color: capiTest.ok ? 'var(--color-success, #10b981)' : 'var(--color-danger, #ef4444)' }}>
                                                                                    {capiTest.message}
                                                                                </p>
                                                                            )}
                                                                        </div>
                                                                    </div>
                                                                )}
                                                            </div>
                                                            );
                                                        })()}

                                                        {/* Conversions API — server-side delivery. Only meaningful for Meta,
                                                            and only once a Conversions API token is present. */}
                                                        {pixelForm.type === 'tiktok' && (
                                                            <div style={{ marginTop: '12px' }}>
                                                                <ProxyInput
                                                                    label={t('pixels.proxy')}
                                                                    value={pixelForm.proxy_url}
                                                                    onChange={(val) => setPixelForm({ ...pixelForm, proxy_url: val })}
                                                                />
                                                                {pixels.find(px => px.id === pixelForm.id)?.pixel_profile_id ? (
                                                                    <p className="text-[11px] mt-1" style={{ color: 'var(--color-text-muted)' }}>{t('pixelVault.proxyInherit')}</p>
                                                                ) : null}
                                                            </div>
                                                        )}

                                                        {pixelForm.type === 'facebook' && (
                                                            <div style={{ borderTop: '1px dashed var(--color-border)', paddingTop: '12px' }}>
                                                                <div style={{ fontWeight: 600, fontSize: '13px', marginBottom: '4px' }}>{t('pixels.capiTitle')}</div>
                                                                <p style={{ fontSize: '11px', color: 'var(--color-text-muted)', marginBottom: '10px' }}>{t('pixels.capiHint')}</p>

                                                                <label className="form-label">{t('pixels.mapping')}</label>
                                                                <div style={{ display: 'grid', gap: '6px', marginBottom: '10px' }}>
                                                                    {Object.keys(capiMeta.default_mapping || {}).map(status => (
                                                                        <div key={status} style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '8px', alignItems: 'center' }}>
                                                                            <span style={{ fontSize: '12px', color: 'var(--color-text-secondary)' }}>{t('conversions.' + status, status)}</span>
                                                                            <select
                                                                                className="form-input text-sm"
                                                                                value={pixelForm.mapping?.[status] ?? capiMeta.default_mapping[status] ?? ''}
                                                                                onChange={e => setPixelForm({ ...pixelForm, mapping: { ...pixelForm.mapping, [status]: e.target.value } })}
                                                                            >
                                                                                <option value="">{t('pixels.doNotSend')}</option>
                                                                                {(capiMeta.available_events || []).map(ev => <option key={ev} value={ev}>{ev}</option>)}
                                                                            </select>
                                                                        </div>
                                                                    ))}
                                                                </div>

                                                                <div>
                                                                    <label className="form-label">{t('pixels.eventSourceUrl', 'Event URL / Thank You Page URL')}</label>
                                                                    <input
                                                                        type="text"
                                                                        value={pixelForm.event_source_url || ''}
                                                                        onChange={e => setPixelForm({ ...pixelForm, event_source_url: e.target.value })}
                                                                        placeholder="https://example.com/thankyou.php"
                                                                        className="form-input font-mono text-sm"
                                                                    />
                                                                    <p style={{ fontSize: '11px', color: 'var(--color-text-muted)', marginTop: '4px' }}>
                                                                        {t('pixels.eventSourceUrlHint', 'Sent to Meta CAPI as event_source_url. Supports {campaign_url}, {landing_url}, {offer_url}, {clickid}, or a JSON map keyed by Meta event name.')}
                                                                    </p>
                                                                </div>

                                                                <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '8px' }}>
                                                                    <div>
                                                                        <label className="form-label">{t('pixels.testEventCode')}</label>
                                                                        <input
                                                                            type="text"
                                                                            value={pixelForm.test_event_code}
                                                                            onChange={e => setPixelForm({ ...pixelForm, test_event_code: e.target.value })}
                                                                            placeholder="TEST12345"
                                                                            className="form-input font-mono text-sm"
                                                                        />
                                                                    </div>
                                                                    <div>
                                                                        <ProxyInput
                                                                            label={t('pixels.proxy')}
                                                                            value={pixelForm.proxy_url}
                                                                            onChange={(val) => setPixelForm({ ...pixelForm, proxy_url: val })}
                                                                        />
                                                                        {pixels.find(px => px.id === pixelForm.id)?.pixel_profile_id ? (
                                                                            <p className="text-[11px] mt-1" style={{ color: 'var(--color-text-muted)' }}>{t('pixelVault.proxyInherit')}</p>
                                                                        ) : null}
                                                                    </div>
                                                                </div>

                                                                <div style={{ marginTop: '10px' }}>
                                                                    <button
                                                                        onClick={sendCapiTest}
                                                                        className="btn btn-secondary btn-sm"
                                                                        disabled={!pixelForm.pixel_id || !pixelForm.token || capiTesting}
                                                                    >
                                                                        <Play size={14} /> {capiTesting ? t('pixels.sending') : t('pixels.sendTestEvent')}
                                                                    </button>
                                                                    {capiTest && (
                                                                        <p style={{ fontSize: '11px', marginTop: '6px', color: capiTest.ok ? 'var(--color-success, #10b981)' : 'var(--color-danger, #ef4444)' }}>
                                                                            {capiTest.message}
                                                                            {capiTest.ok && !capiTest.usedRealClick ? ' ' + t('pixels.syntheticClick') : ''}
                                                                        </p>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        )}

                                                        <div style={{ display: 'flex', gap: '8px', justifyContent: 'flex-end' }}>
                                                            <button onClick={() => { setEditingPixel(null); setCapiTest(null); }} className="btn btn-secondary btn-sm">
                                                                <X size={14} /> {t('common.cancel')}
                                                            </button>
                                                            <button
                                                                onClick={async () => {
                                                                    const serverOnlyGads = pixelForm.type === 'google_ads' && !!pixelForm.connection_id;
                                                                    if (!pixelForm.pixel_id && !serverOnlyGads) return;
                                                                    try {
                                                                        await cachedPost('save_campaign_pixel', {
                                                                            campaign_id: activeCampaignId,
                                                                            ...pixelForm,
                                                                            mapping_json: JSON.stringify(pixelForm.mapping || {}),
                                                                        });
                                                                        setEditingPixel(null);
                                                                        setCapiTest(null);
                                                                        setPixelForm(emptyPixelForm);
                                                                        fetchPixels();
                                                                    } catch (err) { console.error(err); }
                                                                }}
                                                                className="btn btn-primary btn-sm"
                                                                disabled={!pixelForm.pixel_id && !(pixelForm.type === 'google_ads' && pixelForm.connection_id)}
                                                            >
                                                                <Check size={14} /> {t('common.save')}
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            ) : (
                                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(165px, 1fr))', gap: '8px' }}>
                                                    {pixelPlatforms.map(platform => (
                                                        <button
                                                            key={platform.id}
                                                            onClick={() => {
                                                                setPixelForm({ ...emptyPixelForm, type: platform.id });
                                                                setCapiTest(null);
                                                                setEditingPixel('new');
                                                            }}
                                                            className="w-full flex items-center gap-3 p-3 rounded-2xl text-left transition"
                                                            style={{ border: '1px solid var(--color-border)', cursor: 'pointer' }}
                                                            onMouseOver={e => e.currentTarget.style.borderColor = 'var(--color-primary)'}
                                                            onMouseOut={e => e.currentTarget.style.borderColor = 'var(--color-border)'}
                                                        >
                                                            <span className="text-xl flex-shrink-0">{platform.icon}</span>
                                                            <span className="text-sm font-medium truncate min-w-0" style={{ color: 'var(--color-text-primary)' }} title={platform.name}>{platform.name}</span>
                                                        </button>
                                                    ))}
                                                </div>
                                            )}

                                            {pixels.length === 0 && !editingPixel && (
                                                <p style={{ textAlign: 'center', color: 'var(--color-text-muted)', fontSize: '13px', padding: '20px 0' }}>
                                                    {t('pixels.noPixelsDesc')}
                                                </p>
                                            )}
                                        </div>
                                    )}

                                    {/* Tracking Tab — connection methods with the campaign baked in.
                                        Keitaro-style two columns: settings left, live-generated
                                        code + install instruction + widget preview right. */}
                                    {activeTab === 'tracking' && (
                                        <div className="space-y-4">
                                            {!(formData.token || '').trim() && (
                                                <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>
                                                    {t('tracking.saveFirst', 'Save the campaign first — the tracking code embeds the campaign token.')}
                                                </p>
                                            )}

                                            <div>
                                                <label className="form-label">{t('tracking.method', 'Connection method')}</label>
                                                <select
                                                    className="form-select"
                                                    value={trackingMethod}
                                                    onChange={e => {
                                                        setTrackingMethod(e.target.value);
                                                        setShowWidgetPreview(false);
                                                        setSnippetCopied(false);
                                                    }}
                                                >
                                                    <optgroup label={t('tracking.groupSite', 'Sites')}>
                                                        <option value="kclient_js">Tracking Client (JS)</option>
                                                        <option value="kclient_php">Tracking Client (PHP)</option>
                                                        <option value="tracking_script">{t('tracking.trackingScript', 'Tracking Script')}</option>
                                                    </optgroup>
                                                    <optgroup label={t('tracking.groupBanners', 'Banner blocks')}>
                                                        <option value="banner_script">{t('tracking.bannerScript', 'Banner block (script)')}</option>
                                                        <option value="banner_iframe">{t('tracking.bannerIframe', 'Banner block (iframe)')}</option>
                                                    </optgroup>
                                                    <optgroup label={t('tracking.groupAds', 'Ad networks')}>
                                                        <option value="campaign_url">Campaign URL</option>
                                                        <option value="link">{t('editor.intCode_link', 'Link')}</option>
                                                        <option value="iframe">Iframe</option>
                                                        <option value="script">Script</option>
                                                    </optgroup>
                                                    <optgroup label={t('tracking.groupMisc', 'Tools')}>
                                                        <option value="pixel">Tracking Pixel</option>
                                                        <option value="countdown">Countdown Timer</option>
                                                        <option value="back_button">Back Button Trap</option>
                                                        <option value="exit_intent">Exit Intent Popup</option>
                                                        <option value="wordpress">WordPress</option>
                                                    </optgroup>
                                                </select>
                                            </div>

                                            <div className="flex flex-col space-y-4">
                                                {/* Settings & Options — compact, shown only when method has options */}
                                                {(trackingMethod === 'kclient_js' ||
                                                  trackingMethod === 'kclient_php' ||
                                                  (trackingMethod === 'banner_script' || trackingMethod === 'banner_iframe') ||
                                                  trackingMethod === 'countdown' ||
                                                  trackingMethod === 'back_button' ||
                                                  trackingMethod === 'exit_intent' ||
                                                  trackingMethod === 'pixel') ? (
                                                <div className="rounded-xl p-3 space-y-3" style={{ border: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-card)' }}>
                                                    <div style={{ fontWeight: 600, fontSize: '13px', color: 'var(--color-text-primary)', textTransform: 'uppercase', letterSpacing: '0.5px' }}>
                                                        {t('tracking.settings', 'Settings & Options')}
                                                    </div>

                                                    {trackingMethod === 'kclient_js' && (
                                                        <>
                                                        <label className="flex items-center gap-2 text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                                            <input
                                                                type="checkbox"
                                                                checked={trackOpts.base64}
                                                                onChange={e => setTrackOpts({ ...trackOpts, base64: e.target.checked })}
                                                            />
                                                            {t('tracking.base64', 'Base64 (hide from source scanners)')}
                                                        </label>
                                                        {trackOpts.base64 && (
                                                            <div className="text-xs" style={{ color: 'var(--color-text-muted)' }}>
                                                                {t('tracking.base64Hint', 'Hides the code only from scanners that read the page source. Ad blockers block by domain, and the browser still loads kclient.js from the tracker. Against them, use a tracker domain of your own, best a subdomain of the site.')}
                                                            </div>
                                                        )}
                                                        </>
                                                    )}

                                                    {trackingMethod === 'kclient_php' && (
                                                        <>
                                                            <label className="flex items-center gap-2 text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                                                <input
                                                                    type="checkbox"
                                                                    checked={trackOpts.sendParams}
                                                                    onChange={e => setTrackOpts({ ...trackOpts, sendParams: e.target.checked })}
                                                                />
                                                                {t('tracking.sendParams', 'Pass UTM / SubID parameters from the URL')}
                                                            </label>
                                                            <a
                                                                href={`${trackerUrl}/kclient.php?download=1`}
                                                                target="_blank"
                                                                rel="noopener noreferrer"
                                                                className="btn btn-secondary"
                                                                style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}
                                                            >
                                                                <FileText className="w-4 h-4" />
                                                                {t('tracking.downloadKclient', 'Download kclient.php')}
                                                            </a>
                                                        </>
                                                    )}

                                                    {(trackingMethod === 'banner_script' || trackingMethod === 'banner_iframe') && (
                                                        <div className="flex gap-2">
                                                            <div className="flex-1">
                                                                <label className="form-label">W</label>
                                                                <input type="number" className="form-input" value={trackOpts.width} onChange={e => setTrackOpts({ ...trackOpts, width: parseInt(e.target.value) || 300 })} />
                                                            </div>
                                                            <div className="flex-1">
                                                                <label className="form-label">H</label>
                                                                <input type="number" className="form-input" value={trackOpts.height} onChange={e => setTrackOpts({ ...trackOpts, height: parseInt(e.target.value) || 250 })} />
                                                            </div>
                                                        </div>
                                                    )}

                                                    {trackingMethod === 'countdown' && (
                                                        <>
                                                            <div className="grid grid-cols-2 gap-2">
                                                                <div>
                                                                    <label className="form-label">{t('tracking.hours', 'Duration, hours')}</label>
                                                                    <input type="number" min="0" className="form-input" value={trackOpts.hours} onChange={e => setTrackOpts({ ...trackOpts, hours: parseInt(e.target.value) || 0 })} />
                                                                </div>
                                                                <div>
                                                                    <label className="form-label">{t('tracking.minutes', 'Duration, minutes')}</label>
                                                                    <input type="number" min="0" className="form-input" value={trackOpts.minutes} onChange={e => setTrackOpts({ ...trackOpts, minutes: parseInt(e.target.value) || 0 })} />
                                                                </div>
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.headerText', 'Header text')}</label>
                                                                <input type="text" className="form-input" placeholder="OFFER EXPIRES IN" value={trackOpts.headerText} onChange={e => setTrackOpts({ ...trackOpts, headerText: e.target.value })} />
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.ctaButtonText', 'Button text')}</label>
                                                                <input type="text" className="form-input" placeholder="GET SPECIAL OFFER" value={trackOpts.buttonText} onChange={e => setTrackOpts({ ...trackOpts, buttonText: e.target.value })} />
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.offerUrl', 'Offer URL')}</label>
                                                                <input type="text" className="form-input" placeholder="https://your-offer.com" value={trackOpts.offerUrl} onChange={e => setTrackOpts({ ...trackOpts, offerUrl: e.target.value })} />
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.theme', 'Style theme')}</label>
                                                                <select className="form-select" value={trackOpts.theme} onChange={e => setTrackOpts({ ...trackOpts, theme: e.target.value })}>
                                                                    <option value="purple">{t('tracking.themePurple', 'Purple / Indigo')}</option>
                                                                    <option value="emerald">{t('tracking.themeEmerald', 'Emerald Green')}</option>
                                                                    <option value="fire">{t('tracking.themeFire', 'Fire Red')}</option>
                                                                    <option value="dark">{t('tracking.themeDark', 'Dark Minimal')}</option>
                                                                </select>
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.expireAction', 'On expire')}</label>
                                                                <select className="form-select" value={trackOpts.expireAction} onChange={e => setTrackOpts({ ...trackOpts, expireAction: e.target.value })}>
                                                                    <option value="expired">{t('tracking.expireShowBadge', 'Show "EXPIRED"')}</option>
                                                                    <option value="redirect">{t('tracking.expireRedirect', 'Redirect to fallback URL')}</option>
                                                                </select>
                                                            </div>
                                                            {trackOpts.expireAction === 'redirect' && (
                                                                <div>
                                                                    <label className="form-label">{t('tracking.expireUrl', 'Fallback URL (empty = offer URL)')}</label>
                                                                    <input type="text" className="form-input" placeholder="https://your-fallback.com" value={trackOpts.expireUrl} onChange={e => setTrackOpts({ ...trackOpts, expireUrl: e.target.value })} />
                                                                </div>
                                                            )}
                                                        </>
                                                    )}

                                                    {trackingMethod === 'back_button' && (
                                                        <>
                                                            <div>
                                                                <label className="form-label">{t('tracking.trapUrl', 'Trap Redirect URL')}</label>
                                                                <input type="text" className="form-input" placeholder={getCampaignUrl() || 'https://your-special-offer.com'} value={trackOpts.trapUrl} onChange={e => setTrackOpts({ ...trackOpts, trapUrl: e.target.value })} />
                                                                <div className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                                                    {t('tracking.trapUrlHint', 'Leave empty to send the visitor back into this campaign. You can also paste another campaign link or any site.')}
                                                                </div>
                                                            </div>
                                                            <label className="flex items-center gap-2 text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                                                <input
                                                                    type="checkbox"
                                                                    checked={trackOpts.logClick}
                                                                    onChange={e => setTrackOpts({ ...trackOpts, logClick: e.target.checked })}
                                                                />
                                                                {t('tracking.logClick', 'Log click in tracker (sub1=back_button)')}
                                                            </label>
                                                            <div>
                                                                <label className="form-label">{t('tracking.activationDelay', 'Activation delay, seconds')}</label>
                                                                <input type="number" min="0" className="form-input" value={trackOpts.delay} onChange={e => setTrackOpts({ ...trackOpts, delay: parseInt(e.target.value) || 0 })} />
                                                            </div>
                                                        </>
                                                    )}

                                                    {trackingMethod === 'exit_intent' && (
                                                        <>
                                                            <div>
                                                                <label className="form-label">{t('tracking.heading', 'Heading')}</label>
                                                                <input type="text" className="form-input" placeholder="Wait! Special Offer!" value={trackOpts.heading} onChange={e => setTrackOpts({ ...trackOpts, heading: e.target.value })} />
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.description', 'Description')}</label>
                                                                <input type="text" className="form-input" placeholder="Don't miss this exclusive deal just for you!" value={trackOpts.text} onChange={e => setTrackOpts({ ...trackOpts, text: e.target.value })} />
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.popupButtonText', 'Button text')}</label>
                                                                <input type="text" className="form-input" placeholder="CLAIM 50% OFF" value={trackOpts.popupButtonText} onChange={e => setTrackOpts({ ...trackOpts, popupButtonText: e.target.value })} />
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.buttonColor', 'Button color')}</label>
                                                                <select className="form-select" value={trackOpts.buttonColor} onChange={e => setTrackOpts({ ...trackOpts, buttonColor: e.target.value })}>
                                                                    {EXIT_BUTTON_COLORS.map(c => (
                                                                        <option key={c.value} value={c.value}>{t(c.labelKey)}</option>
                                                                    ))}
                                                                </select>
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.offerUrl', 'Offer URL')}</label>
                                                                <input type="text" className="form-input" placeholder="https://your-offer.com" value={trackOpts.offerUrl} onChange={e => setTrackOpts({ ...trackOpts, offerUrl: e.target.value })} />
                                                            </div>
                                                            <div>
                                                                <label className="form-label">{t('tracking.showDelay', 'Show delay, seconds')}</label>
                                                                <input type="number" min="0" className="form-input" value={trackOpts.showDelay} onChange={e => setTrackOpts({ ...trackOpts, showDelay: parseInt(e.target.value) || 0 })} />
                                                            </div>
                                                            <label className="flex items-center gap-2 text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                                                <input
                                                                    type="checkbox"
                                                                    checked={trackOpts.closeOnBackdrop}
                                                                    onChange={e => setTrackOpts({ ...trackOpts, closeOnBackdrop: e.target.checked })}
                                                                />
                                                                {t('tracking.closeOnBackdrop', 'Close on backdrop click')}
                                                            </label>
                                                        </>
                                                    )}

                                                    {trackingMethod === 'pixel' && (
                                                        <>
                                                            <div>
                                                                <label className="form-label">{t('tracking.pixelType', 'Pixel type')}</label>
                                                                <select className="form-select" value={trackOpts.pixelType} onChange={e => setTrackOpts({ ...trackOpts, pixelType: e.target.value })}>
                                                                    <option value="click">{t('tracking.pixelClick', 'Click Tracking (email / banners)')}</option>
                                                                    <option value="conversion">{t('tracking.pixelConversion', 'Conversion (Thank You page)')}</option>
                                                                </select>
                                                            </div>
                                                            {trackOpts.pixelType === 'conversion' && (
                                                                <>
                                                                    <div>
                                                                        <label className="form-label">{t('tracking.convStatus', 'Conversion status')}</label>
                                                                        <select className="form-select" value={trackOpts.convStatus} onChange={e => setTrackOpts({ ...trackOpts, convStatus: e.target.value })}>
                                                                            {['lead', 'sale', 'deposit', 'registration'].map(st => (
                                                                                <option key={st} value={st}>{t('conversions.' + st, st)}</option>
                                                                            ))}
                                                                        </select>
                                                                    </div>
                                                                    <div>
                                                                        <label className="form-label">{t('tracking.payoutValue', 'Payout value (optional)')}</label>
                                                                        <input type="number" min="0" step="0.01" className="form-input" placeholder="10.00" value={trackOpts.payout} onChange={e => setTrackOpts({ ...trackOpts, payout: e.target.value })} />
                                                                    </div>
                                                                    <div>
                                                                        <label className="form-label">{t('tracking.subidParam', 'SubID parameter')}</label>
                                                                        <select className="form-select" value={trackOpts.subidParam} onChange={e => setTrackOpts({ ...trackOpts, subidParam: e.target.value })}>
                                                                            <option value="{subid}">{t('tracking.subidTemplate', '{subid} — templated by your email/CRM platform')}</option>
                                                                            <option value="{clickid}">{t('tracking.clickidTemplate', '{clickid} — templated click id')}</option>
                                                                        </select>
                                                                    </div>
                                                                </>
                                                            )}
                                                        </>
                                                    )}
                                                </div>
                                                ) : null}

                                                {/* Generated code section */}
                                                <div className="flex items-center justify-between mb-2">
                                                    <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                        {t('tracking.generatedCode', 'Generated integration code')}
                                                    </span>
                                                    <button
                                                        type="button"
                                                        onClick={async () => {
                                                            await copyIntegrationSnippet(buildSnippet(trackingMethod, snippetCtx(), trackOpts));
                                                            setSnippetCopied(true);
                                                            setTimeout(() => setSnippetCopied(false), 2000);
                                                        }}
                                                        className={snippetCopied ? 'btn btn-primary btn-sm' : 'btn btn-secondary btn-sm'}
                                                        style={{ display: 'inline-flex', alignItems: 'center', gap: '4px', padding: '4px 10px', fontSize: '12px' }}
                                                        title={t('common.copy')}
                                                    >
                                                        {snippetCopied
                                                            ? <><Check className="w-3.5 h-3.5" /> {t('tracking.copied', 'Copied!')}</>
                                                            : <><Copy className="w-3.5 h-3.5" /> {t('tracking.copyCode', 'Copy code')}</>}
                                                    </button>
                                                </div>
                                                {trackingMethod === 'kclient_php' && (
                                                    <p className="text-xs mb-2" style={{ color: 'var(--color-text-muted)' }}>
                                                        {t('tracking.phpStreamNote', "What the visitor gets — a local page, a redirect, or the white page — is decided by the campaign's streams, not by this snippet.")}
                                                    </p>
                                                )}
                                                <pre
                                                    className="text-xs"
                                                    style={{
                                                        fontFamily: 'monospace',
                                                        color: 'var(--color-text-secondary)',
                                                        background: 'var(--color-bg-soft)',
                                                        border: '1px solid var(--color-border)',
                                                        borderRadius: '8px',
                                                        padding: '12px',
                                                        margin: 0,
                                                        overflowX: 'auto',
                                                        overflowY: 'auto',
                                                        maxHeight: '280px'
                                                    }}
                                                >
                                                    {buildSnippet(trackingMethod, snippetCtx(), trackOpts)}
                                                </pre>

                                                {/* KClient (PHP) — the pieces Keitaro ships next to the main
                                                    snippet: secondary pages, the offer link, and getOffer() as
                                                    an advanced recipe rather than an execution mode. */}
                                                {trackingMethod === 'kclient_php' && (
                                                    <div className="space-y-4 mt-4">
                                                        <div>
                                                            <div className="flex items-center justify-between mb-1">
                                                                <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                                    {t('tracking.phpSecondaryTitle', 'Code for secondary pages (optional)')}
                                                                </span>
                                                                <button
                                                                    type="button"
                                                                    onClick={async () => {
                                                                        await copyIntegrationSnippet(kclientPhpSecondary(snippetCtx()));
                                                                        setPhpBlockCopied('secondary');
                                                                        setTimeout(() => setPhpBlockCopied(''), 2000);
                                                                    }}
                                                                    className={phpBlockCopied === 'secondary' ? 'btn btn-primary btn-sm' : 'btn btn-secondary btn-sm'}
                                                                    style={{ display: 'inline-flex', alignItems: 'center', gap: '4px', padding: '4px 10px', fontSize: '12px' }}
                                                                    title={t('common.copy')}
                                                                >
                                                                    {phpBlockCopied === 'secondary'
                                                                        ? <><Check className="w-3.5 h-3.5" /> {t('tracking.copied', 'Copied!')}</>
                                                                        : <><Copy className="w-3.5 h-3.5" /> {t('tracking.copyCode', 'Copy code')}</>}
                                                                </button>
                                                            </div>
                                                            <p className="text-xs mb-2" style={{ color: 'var(--color-text-muted)' }}>
                                                                {t('tracking.phpSecondaryHint', 'For pages the landing sends visitors on to: the click keeps being tracked instead of a new one being registered.')}
                                                            </p>
                                                            <pre className="text-xs" style={SNIPPET_PRE_STYLE}>
                                                                {kclientPhpSecondary(snippetCtx())}
                                                            </pre>
                                                        </div>

                                                        <div>
                                                            <div className="flex items-center justify-between mb-1">
                                                                <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                                    {t('tracking.phpOfferLinkTitle', 'How to link to the offer')}
                                                                </span>
                                                                <button
                                                                    type="button"
                                                                    onClick={async () => {
                                                                        await copyIntegrationSnippet(kclientPhpOfferLink());
                                                                        setPhpBlockCopied('offer');
                                                                        setTimeout(() => setPhpBlockCopied(''), 2000);
                                                                    }}
                                                                    className={phpBlockCopied === 'offer' ? 'btn btn-primary btn-sm' : 'btn btn-secondary btn-sm'}
                                                                    style={{ display: 'inline-flex', alignItems: 'center', gap: '4px', padding: '4px 10px', fontSize: '12px' }}
                                                                    title={t('common.copy')}
                                                                >
                                                                    {phpBlockCopied === 'offer'
                                                                        ? <><Check className="w-3.5 h-3.5" /> {t('tracking.copied', 'Copied!')}</>
                                                                        : <><Copy className="w-3.5 h-3.5" /> {t('tracking.copyCode', 'Copy code')}</>}
                                                                </button>
                                                            </div>
                                                            <pre className="text-xs" style={SNIPPET_PRE_STYLE}>
                                                                {kclientPhpOfferLink()}
                                                            </pre>
                                                            <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                                                {t('tracking.phpOfferLinkHint', 'getOffer(42) picks a specific offer of the stream instead of the one the tracker chose.')}
                                                            </p>
                                                        </div>

                                                        <div>
                                                            <button
                                                                type="button"
                                                                onClick={() => setShowPhpAdvanced(!showPhpAdvanced)}
                                                                className="btn btn-secondary btn-sm"
                                                                style={{ display: 'inline-flex', alignItems: 'center', gap: '6px', padding: '4px 10px', fontSize: '12px' }}
                                                            >
                                                                <ChevronDown className={`w-3.5 h-3.5 transition-transform ${showPhpAdvanced ? 'rotate-180' : ''}`} />
                                                                {t('tracking.phpAdvanced', 'Get the offer link into a variable')}
                                                            </button>
                                                            {showPhpAdvanced && (
                                                                <div className="mt-2">
                                                                    <p className="text-xs mb-2" style={{ color: 'var(--color-text-muted)' }}>
                                                                        {t('tracking.phpAdvancedHint', 'getOffer() hands you the offer URL without letting the tracker act on the page — for a button you draw yourself.')}
                                                                    </p>
                                                                    <pre className="text-xs" style={SNIPPET_PRE_STYLE}>
                                                                        {kclientPhpGetOffer()}
                                                                    </pre>
                                                                </div>
                                                            )}
                                                        </div>
                                                    </div>
                                                )}

                                                    {(trackingMethod === 'countdown' || trackingMethod === 'exit_intent') && (
                                                        <div className="space-y-2">
                                                            <button
                                                                type="button"
                                                                onClick={() => setShowWidgetPreview(!showWidgetPreview)}
                                                                className="btn btn-secondary btn-icon"
                                                                style={{ display: 'inline-flex', alignItems: 'center', gap: '6px', padding: '6px 12px' }}
                                                            >
                                                                <Eye className="w-4 h-4" />
                                                                {showWidgetPreview
                                                                    ? t('tracking.hidePreview', 'Hide preview')
                                                                    : t('tracking.previewWidget', 'Preview widget')}
                                                            </button>
                                                            {showWidgetPreview && (
                                                                <div className="rounded-2xl p-4" style={{ border: '1px dashed var(--color-border)', backgroundColor: 'var(--color-bg-card)' }}>
                                                                    {trackingMethod === 'countdown' ? (
                                                                        <CountdownPreview
                                                                            hours={trackOpts.hours}
                                                                            minutes={trackOpts.minutes}
                                                                            headerText={trackOpts.headerText}
                                                                            buttonText={trackOpts.buttonText}
                                                                            theme={trackOpts.theme}
                                                                            expireAction={trackOpts.expireAction}
                                                                        />
                                                                    ) : (
                                                                        <ExitIntentPreview
                                                                            heading={trackOpts.heading}
                                                                            text={trackOpts.text}
                                                                            buttonText={trackOpts.popupButtonText}
                                                                            buttonColor={trackOpts.buttonColor}
                                                                        />
                                                                    )}
                                                                </div>
                                                            )}
                                                        </div>
                                                    )}

                                                    <div className="w-full rounded-xl p-3 flex items-start gap-2.5" style={{ border: '1px solid var(--color-border)', backgroundColor: 'color-mix(in srgb, var(--color-primary) 6%, transparent)' }}>
                                                        <Info className="w-4 h-4 flex-shrink-0" style={{ color: 'var(--color-primary)', marginTop: '1px' }} />
                                                        <div>
                                                            <div className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)', marginBottom: '2px' }}>
                                                                {t('tracking.howToInstall', 'How to install')}
                                                            </div>
                                                            <div className="text-xs leading-relaxed" style={{ color: 'var(--color-text-secondary)' }}>
                                                                {t(METHOD_INSTALL_HINTS[trackingMethod] || 'tracking.instWidgets')}
                                                            </div>
                                                            {trackingMethod === 'kclient_php' && (
                                                                <a
                                                                    href={KCLIENT_PHP_DOCS_URL}
                                                                    target="_blank"
                                                                    rel="noopener noreferrer"
                                                                    className="text-xs"
                                                                    style={{ color: 'var(--color-primary)', display: 'inline-block', marginTop: '6px' }}
                                                                >
                                                                    {t('tracking.phpDocs', 'Tracking Client (PHP) — full reference')}
                                                                </a>
                                                            )}
                                                        </div>
                                                    </div>
                                            </div>
                                        </div>
                                    )}

                                    {/* Creatives Tab — what ran in this campaign */}
                                    {activeTab === 'creatives' && (
                                        <div className="space-y-4">
                                            <div className="border rounded-xl overflow-hidden" style={{ borderColor: 'var(--color-border)' }}>
                                                <div className="px-4 py-2" style={{ backgroundColor: 'var(--color-bg-hover)', borderBottom: '1px solid var(--color-border)' }}>
                                                    <h3 className="font-semibold text-sm" style={{ color: 'var(--color-text-primary)' }}>{t('campaignEditor.creativesTab', 'Creatives')}</h3>
                                                    <p className="text-xs m-0 mt-0.5" style={{ color: 'var(--color-text-muted)' }}>
                                                        {t('campaignEditor.creativesHint', 'Creatives that carried traffic into this campaign over the last 7 days, with their tracker-wide ROI.')}
                                                    </p>
                                                </div>
                                                <div className="p-3">
                                                    {!campaignId ? (
                                                        <div className="text-sm py-4 text-center" style={{ color: 'var(--color-text-muted)' }}>
                                                            {t('campaignEditor.creativesSaveFirst', 'Save the campaign first — creatives appear once it receives clicks.')}
                                                        </div>
                                                    ) : campaignCreativesLoading ? (
                                                        <div className="text-center py-6" style={{ color: 'var(--color-text-muted)' }}>{t('common.loading')}</div>
                                                    ) : !campaignCreatives?.length ? (
                                                        <div className="text-sm py-4 text-center" style={{ color: 'var(--color-text-muted)' }}>
                                                            {t('campaignEditor.creativesEmpty', 'No creatives yet: either the campaign saw no ad-attributed clicks, or the cost sync has not run.')}
                                                        </div>
                                                    ) : (
                                                        <div className="overflow-x-auto">
                                                            <table className="page-table">
                                                                <thead>
                                                                    <tr>
                                                                        <th style={{ textAlign: 'left' }}>{t('creatives.colCreative', 'Creative')}</th>
                                                                        <th>{t('campaignEditor.creativesCampaignClicks', 'Clicks (campaign)')}</th>
                                                                        <th>{t('creatives.colSpend', 'Spend + fee')}</th>
                                                                        <th>{t('creatives.colRevenue', 'Revenue')}</th>
                                                                        <th>ROI</th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    {campaignCreatives.map(c => {
                                                                        const roiColor = c.roi === null ? 'var(--color-text-muted)'
                                                                            : c.roi >= 30 ? 'var(--color-success)'
                                                                            : c.roi >= 0 ? 'var(--color-warning, #f59e0b)'
                                                                            : 'var(--color-danger)';
                                                                        return (
                                                                            <tr key={c.id}>
                                                                                <td style={{ textAlign: 'left' }}>
                                                                                    <div className="flex items-center gap-2">
                                                                                        <img src={c.thumb_url || c.url} alt="" className="h-8 w-8 rounded object-cover flex-shrink-0" loading="lazy" />
                                                                                        <span className="max-w-[220px] truncate" title={c.name}>{c.name}</span>
                                                                                        <span className="rounded px-1.5 py-0.5 text-[9px] font-bold uppercase" style={{ background: 'var(--color-bg-soft)', color: 'var(--color-text-muted)' }}>
                                                                                            {c.platform === 'facebook' ? 'FB' : 'TT'}
                                                                                        </span>
                                                                                    </div>
                                                                                </td>
                                                                                <td>{c.campaign_clicks}</td>
                                                                                <td>{currencySymbol()}{moneyAmount(Number(c.spend_total || 0))}</td>
                                                                                <td>{currencySymbol()}{moneyAmount(Number(c.revenue || 0))}</td>
                                                                                <td style={{ color: roiColor, fontWeight: 600 }}>
                                                                                    {c.roi === null ? '—' : `${c.roi > 0 ? '+' : ''}${Number(c.roi).toFixed(1)}%`}
                                                                                </td>
                                                                            </tr>
                                                                        );
                                                                    })}
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    )}

                                    {/* Postbacks Tab */}
                                    {activeTab === 'postbacks' && (
                                        <div className="space-y-4">
                                            {/* The campaign's source has an S2S postback the campaign
                                                does not use yet — one click adds it. Covers campaigns
                                                created before the auto-seeding, without re-picking the
                                                source. */}
                                            {(() => {
                                                const srcPb = sourcePostbackFor(activeSource);
                                                const missing = srcPb
                                                    && !(formData.postbacks || []).some(p => String(p.url || '').trim() === String(srcPb.url).trim());
                                                if (!missing) return null;
                                                return (
                                                    <div className="rounded-2xl p-2.5 flex items-center gap-2 flex-wrap" style={{ backgroundColor: 'color-mix(in srgb, var(--color-primary) 8%, transparent)', border: '1px dashed color-mix(in srgb, var(--color-primary) 35%, transparent)' }}>
                                                        <span className="text-xs flex-1 min-w-[200px]" style={{ color: 'var(--color-text-primary)' }}>
                                                            {t('editor.pb.sourceHint', { name: activeSource?.name || '' })}
                                                        </span>
                                                        <button
                                                            type="button"
                                                            className="btn btn-primary text-xs flex items-center gap-1"
                                                            onClick={() => setFormData({ ...formData, postbacks: [...(formData.postbacks || []), srcPb] })}
                                                        >
                                                            <Plus className="w-3.5 h-3.5" />
                                                            {t('editor.pb.addSource')}
                                                        </button>
                                                    </div>
                                                );
                                            })()}
                                            {/* Fool-proof tester: real postback through the whole
                                                pipeline, verdicts for every stage, throwaway rows. */}
                                            <div className="rounded-2xl p-3 space-y-2" style={{ border: '1px dashed var(--color-border)' }}>
                                                <div className="flex items-center gap-2 flex-wrap">
                                                    <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                        {t('editor.pbTest.title')}
                                                    </span>
                                                    <input
                                                        type="text"
                                                        value={pbTestWord}
                                                        onChange={e => setPbTestWord(e.target.value)}
                                                        placeholder="approved"
                                                        className="form-input text-xs"
                                                        style={{ width: 120 }}
                                                    />
                                                    <button
                                                        type="button"
                                                        className="btn btn-primary text-xs flex items-center gap-1"
                                                        disabled={pbTestLoading || !(formData.id || campaignId)}
                                                        onClick={runPostbackTest}
                                                    >
                                                        <Play className="w-3.5 h-3.5" />
                                                        {pbTestLoading ? t('common.loading') : t('editor.pbTest.run')}
                                                    </button>
                                                </div>
                                                {!(formData.id || campaignId) && (
                                                    <div className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('editor.pbTest.needSaved')}</div>
                                                )}
                                                {pbTestError && (
                                                    <div className="alert alert-error text-xs">{pbTestError}</div>
                                                )}
                                                <div className="flex items-center gap-2 flex-wrap">
                                                    <button
                                                        type="button"
                                                        className="btn text-xs flex items-center gap-1"
                                                        style={{ border: '1px solid var(--color-border)' }}
                                                        disabled={pbBackfillLoading || !(formData.id || campaignId)}
                                                        onClick={runPostbackBackfill}
                                                    >
                                                        <RefreshCw className={'w-3.5 h-3.5' + (pbBackfillLoading ? ' animate-spin' : '')} />
                                                        {t('editor.pb.backfillBtn', { hours: 72 })}
                                                    </button>
                                                    <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('editor.pb.backfillHint')}</span>
                                                </div>
                                                {pbBackfillError && (
                                                    <div className="alert alert-error text-xs">{pbBackfillError}</div>
                                                )}
                                                {pbBackfillResult && (
                                                    <div className="text-xs" style={{ color: 'var(--color-text-primary)' }}>
                                                        {t('editor.pb.backfillDone', {
                                                            queued: pbBackfillResult.enqueued,
                                                            scanned: pbBackfillResult.scanned,
                                                            existing: pbBackfillResult.existing,
                                                            filtered: pbBackfillResult.filtered,
                                                        })}
                                                    </div>
                                                )}
                                                {pbTestResult && (
                                                    <div className="space-y-1.5 text-xs">
                                                        <div className="flex items-start gap-1.5">
                                                            {pbTestResult.recorded?.ok
                                                                ? <Check className="w-3.5 h-3.5 mt-0.5 shrink-0 text-emerald-500" />
                                                                : <AlertTriangle className="w-3.5 h-3.5 mt-0.5 shrink-0 text-red-500" />}
                                                            <span style={{ color: 'var(--color-text-primary)' }}>
                                                                {pbTestResult.recorded?.ok
                                                                    ? (pbTestResult.recorded.internal_status === 'custom'
                                                                        ? t('editor.pbTest.noMapping', { from: pbTestResult.status_word })
                                                                        : t('editor.pbTest.recorded', { from: pbTestResult.status_word, to: pbTestResult.recorded.internal_status }))
                                                                    : t('editor.pbTest.notRecorded', { code: pbTestResult.request?.http_code })}
                                                                {pbTestResult.recorded?.ok && pbTestResult.recorded.result ? ` (${pbTestResult.recorded.result})` : ''}
                                                            </span>
                                                        </div>
                                                        {!pbTestResult.recorded?.ok && (pbTestResult.logs?.length > 0) && (
                                                            <div className="rounded-xl p-2 font-mono" style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-muted)', fontSize: '10px', wordBreak: 'break-all' }}>
                                                                {pbTestResult.logs.map((l, i) => <div key={i}>{l.level}: {l.message}</div>)}
                                                            </div>
                                                        )}
                                                        {(pbTestResult.s2s || []).map((s, i) => (
                                                            <div key={i} className="flex items-start gap-1.5">
                                                                {s.queued
                                                                    ? <Check className="w-3.5 h-3.5 mt-0.5 shrink-0 text-emerald-500" />
                                                                    : <AlertTriangle className="w-3.5 h-3.5 mt-0.5 shrink-0 text-amber-500" />}
                                                                <span className="min-w-0" style={{ color: 'var(--color-text-primary)', wordBreak: 'break-all' }}>
                                                                    {(s.url || '').slice(0, 70)}{(s.url || '').length > 70 ? '…' : ''} — {' '}
                                                                    {s.queued
                                                                        ? (s.probe
                                                                            ? (s.probe.http_code >= 200 && s.probe.http_code < 400
                                                                                ? t('editor.pbTest.probeOk', { code: s.probe.http_code, ms: s.probe.time_ms })
                                                                                : t('editor.pbTest.probeFail', { err: s.probe.error || `HTTP ${s.probe.http_code}` }))
                                                                            : t('editor.pbTest.queued'))
                                                                        : t('editor.pbTest.filterMiss', { filter: s.statuses_filter, status: pbTestResult.recorded?.internal_status || pbTestResult.status_word })}
                                                                </span>
                                                            </div>
                                                        ))}
                                                        {(s => s && (
                                                            <div className="flex items-start gap-1.5">
                                                                <AlertTriangle className="w-3.5 h-3.5 mt-0.5 shrink-0 text-amber-500" />
                                                                <span style={{ color: 'var(--color-text-primary)' }}>
                                                                    {t('editor.pbTest.macrosLeft', { list: s.unresolved_macros.join(', ') })}
                                                                </span>
                                                            </div>
                                                        ))((pbTestResult.s2s || []).find(x => x.queued && x.unresolved_macros?.length))}
                                                        {(s => s && (
                                                            <div className="flex items-start gap-1.5">
                                                                <AlertTriangle className="w-3.5 h-3.5 mt-0.5 shrink-0 text-amber-500" />
                                                                <span style={{ color: 'var(--color-text-primary)' }}>
                                                                    {t('editor.pbTest.placeholdersLeft', { list: s.placeholder_values.join(', ') })}
                                                                </span>
                                                            </div>
                                                        ))((pbTestResult.s2s || []).find(x => x.queued && x.placeholder_values?.length))}
                                                        {(s => s && (
                                                            <div className="flex items-start gap-1.5">
                                                                <AlertTriangle className="w-3.5 h-3.5 mt-0.5 shrink-0 text-amber-500" />
                                                                <span style={{ color: 'var(--color-text-primary)' }}>
                                                                    {s.match_reason === 'alias_custom'
                                                                        ? t('editor.pbTest.filterViaAlias', { word: pbTestResult.status_word, status: pbTestResult.recorded?.internal_status })
                                                                        : t('editor.pbTest.filterViaOriginal', { word: pbTestResult.status_word, status: pbTestResult.recorded?.internal_status })}
                                                                </span>
                                                            </div>
                                                        ))((pbTestResult.s2s || []).find(x => x.queued && (x.match_reason === 'original' || x.match_reason === 'alias_custom')))}
                                                        <div className="flex items-start gap-1.5">
                                                            {pbTestResult.worker?.healthy
                                                                ? <Check className="w-3.5 h-3.5 mt-0.5 shrink-0 text-emerald-500" />
                                                                : <AlertTriangle className="w-3.5 h-3.5 mt-0.5 shrink-0 text-red-500" />}
                                                            <span style={{ color: 'var(--color-text-primary)' }}>
                                                                {pbTestResult.worker?.healthy
                                                                    ? t('editor.pbTest.workerAlive', { sec: pbTestResult.worker.ping_age_seconds })
                                                                    : (pbTestResult.worker?.ping_age_seconds !== null && pbTestResult.worker?.ping_age_seconds !== undefined
                                                                        ? t('editor.pbTest.workerDead')
                                                                        : t('editor.pbTest.workerNever'))}
                                                                {pbTestResult.worker?.last_error ? ` — ${pbTestResult.worker.last_error}` : ''}
                                                            </span>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                            <button
                                                onClick={addPostback}
                                                className="w-full py-2 border-2 border-dashed rounded-2xl text-sm"
                                                style={{ color: 'var(--color-text-muted)', borderColor: 'var(--color-border)' }}
                                            >
                                                {t('editor.addPostback')}
                                            </button>
                                            {formData.postbacks.map((pb, idx) => (
                                                <PostbackCard
                                                    key={idx}
                                                    pb={pb}
                                                    t={t}
                                                    onChange={(field, value) => updatePostback(idx, field, value)}
                                                    onRemove={() => removePostback(idx)}
                                                />
                                            ))}
                                        </div>
                                    )}

                                    {activeTab === 'popup' && (
                                        <CampaignPopupTab
                                            formData={formData}
                                            setFormData={setFormData}
                                            hasPage={campaignHasPage(formData.streams)}
                                            onOpenIntegrations={() => setActiveTab('integrations')}
                                        />
                                    )}


                                    {/* Rules Tab: notify / pause the campaign / switch an offer or
                                        landing off in the split (core/CampaignRules.php) */}
                                    {activeTab === 'rules' && (
                                        activeCampaignId
                                            ? <CampaignRulesCard campaignId={activeCampaignId} t={t} />
                                            : <p className="text-sm" style={{ color: 'var(--color-text-muted)' }}>{t('campaignRules.saveFirst')}</p>
                                    )}

                                    {activeTab === 'changes' && (() => {
                                        // The campaign note: part of the form, saved with the campaign.
                                        const noteBlock = (
                                            <div>
                                                <label className="block text-[11px] font-medium mb-1" style={{ color: 'var(--color-text-muted)' }}>
                                                    {t('campaignChanges.campaignNote', 'Campaign note')}
                                                </label>
                                                <textarea
                                                    value={formData.notes || ''}
                                                    onChange={e => setFormData({ ...formData, notes: e.target.value })}
                                                    placeholder={t('editor.yourNotes')}
                                                    className="form-input text-sm h-24 resize-y"
                                                />
                                                <p className="text-[10px] mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                                    {t('campaignChanges.campaignNoteHint', 'Anything that does not change: manager contacts, offer terms. Saved with the campaign.')}
                                                </p>
                                            </div>
                                        );
                                        return activeCampaignId
                                            ? <CampaignChangeLog entityType="campaign" entityId={activeCampaignId} entityName={formData.name} streams={formData.streams} refreshKey={changeLogTick} topSlot={noteBlock} />
                                            : <div className="space-y-3">{noteBlock}<p className="text-sm" style={{ color: 'var(--color-text-muted)' }}>{t('campaignChanges.saveFirst', 'Save the campaign first.')}</p></div>;
                                    })()}
                                </>
                            )}
                        </div>
                    </div>

                    {/* Streams Area: below the tabs on narrow viewports, 70% pane from xl up */}
                    <div className="flex-1 min-w-0 flex flex-col border-t xl:border-t-0 rounded-b-[24px] xl:rounded-bl-none" style={{ borderColor: 'var(--color-border)', backgroundColor: 'var(--color-bg-main)' }}>
                        <div ref={streamsBarRef} className="p-4 flex justify-between items-center content-center flex-wrap gap-x-3 gap-y-2 z-10" style={{ borderBottom: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-card)', minHeight: splitBarH ?? undefined }}>
                            <h3 className="font-bold text-base lg:text-lg" style={{ color: 'var(--color-text-primary)' }}>
                                {t('editor.streams')}
                                <span className="font-normal text-sm ml-1" style={{ color: 'var(--color-text-muted)' }}>({formData.streams.length})</span>
                            </h3>

                            <div className="flex items-center flex-wrap justify-end gap-2 ml-auto min-w-0">
                            {activeCampaignId ? (
                                <div className="flex items-center gap-2">
                                    {/* Segmented control in the look of the period select next to
                                        it (same height, radius and fill). shrink-0: the select is
                                        width:100% and used to squeeze this group until its second
                                        button was clipped away. */}
                                    <div
                                        className="flex shrink-0 items-center gap-1"
                                        style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)', borderRadius: 16, padding: 4 }}
                                        role="group"
                                        aria-label={t('editor.viewFlow')}
                                    >
                                        {[['list', t('editor.viewList')], ['flow', t('editor.viewFlow')]].map(([view, label]) => (
                                            <button
                                                key={view}
                                                type="button"
                                                onClick={() => chooseStreamView(view)}
                                                aria-pressed={streamView === view}
                                                className="font-medium transition whitespace-nowrap"
                                                style={{
                                                    fontSize: 14,
                                                    lineHeight: '20px',
                                                    padding: '9px 16px',
                                                    borderRadius: 12,
                                                    backgroundColor: streamView === view ? 'var(--color-primary-light)' : 'transparent',
                                                    color: streamView === view ? 'var(--color-primary)' : 'var(--color-text-secondary)',
                                                }}
                                            >
                                                {label}
                                            </button>
                                        ))}
                                    </div>
                                    <select
                                        value={streamStatsPeriod}
                                        onChange={e => setStreamStatsPeriod(e.target.value)}
                                        className="form-select text-xs py-1.5 rounded-lg"
                                        title={t('editor.streamStatsHint')}
                                        aria-label={t('editor.streamStatsPeriod')}
                                    >
                                        <option value="today">{t('editor.streamStatsToday')}</option>
                                        <option value="yesterday">{t('editor.streamStatsYesterday')}</option>
                                        <option value="7d">{t('editor.streamStats7d')}</option>
                                        <option value="30d">{t('editor.streamStats30d')}</option>
                                    </select>
                                    <button
                                        type="button"
                                        className="btn-icon"
                                        onClick={() => setStreamStatsTick(x => x + 1)}
                                        title={t('editor.streamStatsRefresh')}
                                        aria-label={t('editor.streamStatsRefresh')}
                                    >
                                        <RefreshCw className={`w-4 h-4 ${streamStatsLoading ? 'animate-spin' : ''}`} />
                                    </button>
                                </div>
                            ) : null}

                            <div className="relative" ref={streamMenuRef}>
                                {/* Click-toggle, not hover: hover never fires on a
                                    phone, and this menu is the only way to add a
                                    stream. Outside clicks close it. */}
                                <button type="button" className="btn btn-primary whitespace-nowrap" onClick={() => setStreamMenuOpen(!streamMenuOpen)}>
                                    <Plus className="w-4 h-4" />
                                    {t('editor.createStream')}
                                    <ChevronDown className={`w-4 h-4 ml-1 opacity-70 transition-transform ${streamMenuOpen ? 'rotate-180' : ''}`} />
                                </button>
                                {streamMenuOpen && (
                                    <div className="absolute right-0 top-full mt-1 w-48 rounded-2xl shadow-lg transition-all duration-200 z-50 py-2" style={{ backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-border)' }}>
                                        <button onClick={() => { setStreamMenuOpen(false); addStream('intercepting'); }} className="w-full text-left px-4 py-2 text-sm flex items-center gap-2" style={{ color: 'var(--color-text-primary)' }}>
                                            <div className="w-2 h-2 rounded-full bg-orange-500"></div>
                                            {t('editor.streamIntercepting')}
                                        </button>
                                        <button onClick={() => { setStreamMenuOpen(false); addStream('regular'); }} className="w-full text-left px-4 py-2 text-sm flex items-center gap-2" style={{ color: 'var(--color-text-primary)' }}>
                                            <div className="w-2 h-2 rounded-full bg-blue-500"></div>
                                            {t('editor.streamRegular')}
                                        </button>
                                        {!formData.streams.find(s => s.type === 'fallback') && (
                                            <button onClick={() => { setStreamMenuOpen(false); addStream('fallback'); }} className="w-full text-left px-4 py-2 text-sm flex items-center gap-2" style={{ color: 'var(--color-text-primary)' }}>
                                                <div className="w-2 h-2 rounded-full" style={{ backgroundColor: 'var(--color-text-muted)' }}></div>
                                                {t('editor.streamFallback')}
                                            </button>
                                        )}
                                    </div>
                                )}
                            </div>
                            </div>
                        </div>

                        <div className="flex-1 p-4 lg:p-6 xl:overflow-y-auto">
                            {formData.streams.length === 0 ? (
                                <div className="h-full flex flex-col items-center justify-center text-center max-w-sm mx-auto">
                                    <div className="w-20 h-20 rounded-full flex items-center justify-center mb-6" style={{ backgroundColor: 'var(--color-bg-soft)' }}>
                                        <Plus className="w-8 h-8" style={{ color: 'var(--color-text-muted)' }} />
                                    </div>
                                    <h4 className="text-lg font-bold mb-2" style={{ color: 'var(--color-text-primary)' }}>{t('editor.noStreamsTitle')}</h4>
                                    <p className="text-sm" style={{ color: 'var(--color-text-secondary)' }}>
                                        {t('editor.noStreamsDesc')}
                                    </p>
                                </div>
                            ) : streamView === 'flow' && activeCampaignId ? (
                                <StreamFlowDiagram
                                    streams={formData.streams}
                                    stats={streamStats}
                                    offers={allOffers}
                                    landings={allLandings}
                                    campaignName={formData.name}
                                    onOpenStream={openStreamFromFlow}
                                    t={t}
                                />
                            ) : (
                                <div className="space-y-4">
                                    {formData.rotation_type === 'weight' && (
                                        <div className="flex items-center justify-between p-3 rounded-xl border text-xs" style={{
                                            backgroundColor: `color-mix(in srgb, ${totalStreamWeight === 100 ? 'var(--color-success)' : 'var(--color-warning)'} 8%, transparent)`,
                                            borderColor: totalStreamWeight === 100 ? 'var(--color-success)' : 'var(--color-warning)'
                                        }}>
                                            <div className="flex items-center gap-2">
                                                <span>{totalStreamWeight === 100 ? '✓' : '⚠️'}</span>
                                                <span className="font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                    {t('editor.totalWeight', 'Total Stream Weight')}: {totalStreamWeight}%
                                                </span>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={handleEqualizeStreamWeights}
                                                className="btn btn-secondary btn-sm text-xs py-1 px-2.5 rounded-lg flex items-center gap-1 font-semibold"
                                            >
                                                <span>⚖</span>
                                                <span>{t('editor.equalizeSplit', 'Split Evenly')}</span>
                                            </button>
                                        </div>
                                    )}
                                    {streamStats?.other && streamStats.other.visitors > 0 && (
                                        <div className="text-xs px-3 py-2 rounded-xl" style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-muted)', border: '1px dashed var(--color-border)' }}>
                                            {t('editor.streamStatsOther', { visitors: fmtCount(streamStats.other.visitors), share: streamStats.other.share })}
                                        </div>
                                    )}
                                    {formData.streams.map((stream, idx) => (
                                        <div key={stream.id || idx} data-stream-idx={idx} className="rounded-2xl overflow-hidden shadow-sm" style={{
                                            backgroundColor: 'var(--color-bg-card)',
                                            border: '1px solid var(--color-border)',
                                            borderLeftWidth: '4px',
                                            borderLeftColor: stream.type === 'intercepting' ? '#f97316' : stream.type === 'fallback' ? 'var(--color-text-muted)' : '#3b82f6'
                                        }}>

                                            <div className="flex items-center justify-between flex-wrap gap-2 px-4 py-2" style={{ borderBottom: collapsedStreams.has(streamCollapseKey(stream, idx)) ? 'none' : '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-soft)' }}>
                                                <div className="flex items-center flex-wrap gap-x-3 gap-y-1.5 min-w-0">
                                                    <span className="text-xs font-bold uppercase whitespace-nowrap" style={{
                                                        color: stream.type === 'intercepting' ? '#f97316' : stream.type === 'fallback' ? 'var(--color-text-muted)' : '#3b82f6'
                                                    }}>
                                                        {stream.type === 'intercepting' ? t('editor.streamInterceptingShort') : stream.type === 'fallback' ? t('editor.streamFallbackShort') : t('editor.streamRegularShort')}
                                                    </span>
                                                    <input
                                                        type="text"
                                                        value={stream.name || ''}
                                                        onChange={e => updateStream(idx, 'name', e.target.value)}
                                                        className="bg-transparent border-none font-semibold px-0 min-w-0 w-56 max-w-full"
                                                        style={{ color: 'var(--color-text-primary)' }}
                                                        placeholder={t('editor.streamName')}
                                                    />

                                                    {/* Weight + live share badge — the single weight control
                                                        for weighted rotation (the old duplicate inside stream
                                                        settings is gone). */}
                                                    {formData.rotation_type === 'weight' && stream.type === 'regular' && (
                                                        <div className="flex items-center gap-1.5 px-2 py-0.5 rounded-lg flex-shrink-0" style={{ backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-border)' }}>
                                                            <span className="text-[11px] font-semibold whitespace-nowrap" style={{ color: 'var(--color-text-muted)' }}>{t('editor.streamWeight')}:</span>
                                                            <input
                                                                type="number"
                                                                min="0"
                                                                value={stream.weight ?? 100}
                                                                onChange={e => updateStream(idx, 'weight', Math.max(0, parseInt(e.target.value, 10) || 0))}
                                                                className="w-14 text-center text-xs font-bold py-0.5 px-1 rounded-md"
                                                                style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)', color: 'var(--color-text-primary)' }}
                                                                title={t('editor.streamWeightHelp')}
                                                            />
                                                            <span
                                                                className="text-xs font-extrabold px-1.5 py-0.5 rounded-md whitespace-nowrap"
                                                                style={{ backgroundColor: 'var(--color-primary-light)', color: 'var(--color-primary)' }}
                                                                title={`${stream.weight ?? 100} / ${totalStreamWeight || 0}`}
                                                            >
                                                                {totalStreamWeight > 0 ? `${(((stream.weight ?? 100) / totalStreamWeight) * 100).toFixed(1)}%` : '—'}
                                                            </span>
                                                        </div>
                                                    )}

                                                    {streamStats && (() => {
                                                        const st = streamStats.streams?.[stream.id];
                                                        const unsaved = !stream.id || String(stream.id).startsWith('temp_');
                                                        return (
                                                            <div
                                                                className="flex items-center flex-wrap gap-x-2 gap-y-0.5 px-2 py-0.5 rounded-lg text-[11px] whitespace-nowrap flex-shrink-0 max-w-full"
                                                                style={{ backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-border)', color: 'var(--color-text-muted)' }}
                                                                title={unsaved ? t('editor.streamStatsUnsaved') : t('editor.streamStatsHint')}
                                                                data-stream-stats={stream.id || ''}
                                                            >
                                                                {unsaved ? (
                                                                    <span>{t('editor.streamStatsUnsaved')}</span>
                                                                ) : (
                                                                    <>
                                                                        <span>{t('editor.streamStatsVisitors')} <b style={{ color: 'var(--color-text-primary)' }}>{fmtCount(st?.visitors)}</b></span>
                                                                        <span>{t('editor.streamStatsUnique')} <b style={{ color: 'var(--color-text-primary)' }}>{fmtCount(st?.unique)}</b></span>
                                                                        <span>{t('editor.streamStatsBots')} <b style={{ color: (st?.bots || 0) > 0 ? '#f97316' : 'var(--color-text-primary)' }}>{fmtCount(st?.bots)}</b></span>
                                                                        <span className="font-extrabold px-1.5 py-0.5 rounded-md" style={{ backgroundColor: 'var(--color-primary-light)', color: 'var(--color-primary)' }}>{st ? `${st.share}%` : '0%'}</span>
                                                                    </>
                                                                )}
                                                            </div>
                                                        );
                                                    })()}
                                                </div>
                                                <div className="flex items-center gap-4">
                                                    <label className="flex items-center gap-2 text-sm cursor-pointer" style={{ color: 'var(--color-text-primary)' }}>
                                                        <input
                                                            type="checkbox"
                                                            checked={stream.is_active}
                                                            onChange={e => updateStream(idx, 'is_active', e.target.checked ? 1 : 0)}
                                                            className="rounded"
                                                        />
                                                        {t('editor.on')}
                                                    </label>
                                                    <label
                                                        className="flex items-center gap-2 text-sm cursor-pointer"
                                                        style={{ color: (stream.collect_clicks ?? 1) == 1 ? 'var(--color-text-primary)' : 'var(--color-text-muted)' }}
                                                        title={t('editor.collectClicksHint')}
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            checked={(stream.collect_clicks ?? 1) == 1}
                                                            onChange={e => updateStream(idx, 'collect_clicks', e.target.checked ? 1 : 0)}
                                                            className="rounded"
                                                        />
                                                        {t('editor.collectClicks')}
                                                    </label>
                                                </div>
                                                <div className="flex items-center gap-2">
                                                    <button
                                                        onClick={() => moveStreamUp(idx)}
                                                        disabled={idx === 0}
                                                        className="action-btn"
                                                        title={t('editor.moveUp')}
                                                    >
                                                        <ChevronUp className="w-5 h-5" />
                                                    </button>
                                                    <button
                                                        onClick={() => moveStreamDown(idx)}
                                                        disabled={idx === formData.streams.length - 1}
                                                        className="action-btn"
                                                        title={t('editor.moveDown')}
                                                    >
                                                        <ChevronDown className="w-5 h-5" />
                                                    </button>

                                                    <div className="w-px h-6" style={{ backgroundColor: 'var(--color-border)' }}></div>

                                                    {(() => {
                                                        const collapsed = collapsedStreams.has(streamCollapseKey(stream, idx));
                                                        const label = collapsed ? t('editor.expandStream') : t('editor.collapseStream');
                                                        return (
                                                            <button
                                                                type="button"
                                                                onClick={() => toggleStreamCollapsed(streamCollapseKey(stream, idx))}
                                                                className="action-btn"
                                                                title={label}
                                                                aria-label={label}
                                                                aria-expanded={!collapsed}
                                                                data-stream-collapse={stream.id || idx}
                                                            >
                                                                {collapsed ? <ChevronsUpDown className="w-5 h-5" /> : <ChevronsDownUp className="w-5 h-5" />}
                                                            </button>
                                                        );
                                                    })()}
                                                    <button onClick={() => duplicateStream(idx)} className="action-btn text-blue" title={t('editor.duplicate')}>
                                                        <Copy className="w-4 h-4" />
                                                    </button>
                                                    <button onClick={() => removeStream(idx)} className="action-btn text-red" title={t('common.delete')}>
                                                        <Trash2 className="w-4 h-4" />
                                                    </button>
                                                </div>
                                            </div>

                                            {!collapsedStreams.has(streamCollapseKey(stream, idx)) && (
                                            <div className="p-4 space-y-4" data-stream-body={stream.id || idx}>
                                                {(stream.collect_clicks ?? 1) == 0 && (
                                                    <div className="rounded-2xl px-3 py-2 flex items-center gap-2" style={{
                                                        backgroundColor: 'color-mix(in srgb, var(--color-warning, #f59e0b) 10%, transparent)',
                                                        border: '1px solid var(--color-warning, #f59e0b)'
                                                    }}>
                                                        <span className="text-sm" style={{ color: 'var(--color-warning, #f59e0b)' }}>ℹ️</span>
                                                        <span className="text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                                            {t('editor.collectClicksDisabledNote')}
                                                        </span>
                                                    </div>
                                                )}
                                                {/* Schema */}
                                                <div>
                                                    <label className="text-xs font-semibold uppercase mb-2 block" style={{ color: 'var(--color-text-muted)' }}>{t('editor.schema')}</label>
                                                    <select
                                                        value={stream.schema_type}
                                                        onChange={e => updateStream(idx, 'schema_type', e.target.value)}
                                                        className="form-select"
                                                    >
                                                        <option value="redirect">{t('editor.directLinking')}</option>
                                                        <option value="landing_offer">{t('editor.landingOffer')}</option>
                                                        <option value="action">{t('editor.action')}</option>
                                                        <option value="cloak">{t('cloaking.mode')}</option>
                                                    </select>
                                                </div>

                                                {stream.schema_type === 'action' && (() => {
                                                    // The router accepts "type" or "type:payload" — the
                                                    // payload carries the HTML/text, or the target campaign id.
                                                    const raw = String(stream.action_payload || '');
                                                    const sep = raw.indexOf(':');
                                                    const aType = sep === -1 ? raw : raw.slice(0, sep);
                                                    const aPayload = sep === -1 ? '' : raw.slice(sep + 1);
                                                    const setAction = (type, payload) => updateStream(idx, 'action_payload',
                                                        (type === 'to_campaign' || type === 'show_html' || type === 'show_text') && payload !== '' && payload != null
                                                            ? `${type}:${payload}`
                                                            : type);
                                                    return (
                                                        <div className="space-y-2" style={{ minWidth: '220px' }}>
                                                            <select
                                                                value={aType}
                                                                onChange={e => {
                                                                    const nextType = e.target.value;
                                                                    // Keep the payload only for types that use one.
                                                                    setAction(nextType, ['show_html', 'show_text', 'to_campaign'].includes(nextType) ? aPayload : '');
                                                                }}
                                                                className="form-select"
                                                                style={{ backgroundColor: 'var(--color-bg-soft)' }}
                                                            >
                                                                <option value="">{t('editor.selectAction')}</option>
                                                                <option value="do_nothing">{t('editor.doNothing')}</option>
                                                                <option value="not_found">{t('editor.show404')}</option>
                                                                <option value="forbidden">{t('editor.show403')}</option>
                                                                <option value="server_error">{t('editor.show500')}</option>
                                                                <option value="unavailable">{t('editor.show503')}</option>
                                                                <option value="show_text">{t('editor.showText', 'Show text / blank')}</option>
                                                                <option value="show_html">{t('editor.showHtml')}</option>
                                                                <option value="to_campaign">{t('editor.toCampaign', 'Send to campaign')}</option>
                                                            </select>

                                                            {(aType === 'show_html' || aType === 'show_text') && (
                                                                <textarea
                                                                    className="form-input text-xs"
                                                                    rows={aType === 'show_html' ? 3 : 1}
                                                                    value={aPayload}
                                                                    onChange={e => setAction(aType, e.target.value)}
                                                                    placeholder={aType === 'show_html' ? '<h1>...</h1>' : t('editor.textPayloadHint', 'текст; пусто = пустая белая страница')}
                                                                />
                                                            )}

                                                            {aType === 'to_campaign' && (
                                                                <select
                                                                    className="form-select"
                                                                    value={aPayload || ''}
                                                                    onChange={e => setAction('to_campaign', e.target.value)}
                                                                >
                                                                    <option value="">{t('editor.selectCampaign')}</option>
                                                                    {allCampaigns
                                                                        .filter(c => String(c.id) !== String(activeCampaignId || ''))
                                                                        .map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                                                                </select>
                                                            )}
                                                        </div>
                                                    );
                                                })()}

                                                {stream.schema_type === 'landing_offer' && (
                                                    <div className="space-y-3 rounded-2xl p-3" style={{ border: '1px solid var(--color-border)', backgroundColor: 'rgba(59, 130, 246, 0.05)' }}>
                                                    <div>
                                                        <div className="flex justify-between items-center flex-wrap gap-2 mb-2">
                                                            <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t('editor.landings')}</span>
                                                            <div className="flex items-center gap-2 flex-wrap justify-end min-w-0">
                                                                {renderSchemaAutoControls(idx, 'landings', stream.schema_custom?.landings)}
                                                                {renderSchemaEqualizeButton(idx, 'landings', stream.schema_custom?.landings)}
                                                                <AddDropdownButton
                                                                    label={t('editor.addLandings')}
                                                                    createLabel={t('editor.createLandingDropdown')}
                                                                    onMain={() => openEntityPicker(idx, 'landings')}
                                                                    onCreate={() => setQuickCreate({ kind: 'landings', streamIdx: idx })}
                                                                />
                                                                {/* External PWA builders ride the same weighted pool (stage 4.1) */}
                                                                {(stream.schema_custom?.external_pwas || []).map((item, i) => renderExternalPwaRow(idx, item, i))}
                                                                {allExternalPwas.length > 0 && (
                                                                    <select
                                                                        className="form-select text-xs"
                                                                        style={{ backgroundColor: 'var(--color-bg-soft)' }}
                                                                        value=""
                                                                        onClick={loadExternalPwas}
                                                                        onChange={(e) => { if (e.target.value) addExternalPwaToStream(idx, e.target.value); }}
                                                                        title={t('editor.addExternalPwa', 'Add external PWA')}
                                                                    >
                                                                        <option value="">+ {t('editor.addExternalPwa', 'Add external PWA')}</option>
                                                                        {allExternalPwas.map(x => <option key={x.id} value={x.id}>{x.name}</option>)}
                                                                    </select>
                                                                )}
                                                            </div>
                                                        </div>
                                                        {renderAutoStatusPanel(idx, 'landings')}
                                                            {(stream.schema_custom?.landings || []).length === 0 ? (
                                                                <div className="text-xs py-3 px-4 rounded-xl border border-dashed text-center" style={{ backgroundColor: 'var(--color-bg-soft)', borderColor: 'var(--color-border)', color: 'var(--color-text-muted)' }}>
                                                                    {t('editor.noLandingsAdded')}
                                                                </div>
                                                            ) : (
                                                                <div className="space-y-1.5">
                                                                    {(stream.schema_custom?.landings || []).map((l, lIdx, list) => renderLandingRow(idx, l, lIdx, list))}
                                                                </div>
                                                            )}
                                                        </div>
                                                        <div className="pt-3" style={{ borderTop: '1px solid var(--color-border)' }}>
                                                            <div className="flex justify-between items-center flex-wrap gap-2 mb-2">
                                                                <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t('editor.offers')}</span>
                                                                <div className="flex items-center gap-2 flex-wrap justify-end min-w-0">
                                                                    {renderSchemaAutoControls(idx, 'offers', stream.schema_custom?.offers)}
                                                                    {renderSchemaEqualizeButton(idx, 'offers', stream.schema_custom?.offers)}
                                                                    <AddDropdownButton
                                                                        label={t('editor.addOffers')}
                                                                        createLabel={t('editor.createOfferDropdown')}
                                                                        onMain={() => openEntityPicker(idx, 'offers')}
                                                                        onCreate={() => setQuickCreate({ kind: 'offers', streamIdx: idx })}
                                                                    />
                                                                </div>
                                                            </div>
                                                            {renderAutoStatusPanel(idx, 'offers')}
                                                            {(stream.schema_custom?.offers || []).length === 0 ? (
                                                                <div className="text-xs py-3 px-4 rounded-xl border border-dashed text-center" style={{ backgroundColor: 'var(--color-bg-soft)', borderColor: 'var(--color-border)', color: 'var(--color-text-muted)' }}>
                                                                    {t('editor.noOffersAdded')}
                                                                </div>
                                                            ) : (
                                                                <div className="space-y-1.5">
                                                                    {(stream.schema_custom?.offers || []).map((o, oIdx, list) => renderOfferRow(idx, o, oIdx, list))}
                                                                </div>
                                                            )}

                                                            {renderOfferSelection(idx, stream)}
                                                            {renderUnseenToggle(idx, stream)}
                                                        </div>
                                                    </div>
                                                )}

                                                {stream.schema_type === 'cloak' && (() => {
                                                    const sc = stream.schema_custom || {};
                                                    // Normalize boolean values from JSON - strings 'true'/'false' to actual booleans
                                                    const normBool = (v) => typeof v === 'string' ? (v === 'true' || v === '1') : Boolean(v);
                                                    const normalizedSc = {
                                                        ...sc,
                                                        log_safe_clicks: sc.log_safe_clicks !== undefined ? normBool(sc.log_safe_clicks) : undefined,
                                                        exclude_safe_from_reports: sc.exclude_safe_from_reports !== undefined ? normBool(sc.exclude_safe_from_reports) : undefined,
                                                    };
                                                    const setCloakField = (field, value) => updateStream(idx, 'schema_custom', { ...sc, [field]: value });
                                                    const safeMode = sc.safe_mode || (sc.safe_landing_id ? 'landing' : sc.safe_offer_id ? 'offer' : sc.safe_html ? 'html' : 'url');
                                                    const setSafeMode = (mode) => updateStream(idx, 'schema_custom', { ...sc, safe_mode: mode });

                                                    // Whites are filed in groups ("White Nutra", "Safe Ecom"…);
                                                    // a flat select is unusable past a few dozen pages, so both
                                                    // Safe Page selects group their items by group_name, with
                                                    // ungrouped entries collected at the bottom.
                                                    const renderGroupedEntities = (items) => {
                                                        const groups = new Map();
                                                        (items || []).forEach(it => {
                                                            const key = it.group_name ? String(it.group_name) : '';
                                                            if (!groups.has(key)) groups.set(key, []);
                                                            groups.get(key).push(it);
                                                        });
                                                        const named = Array.from(groups.entries())
                                                            .filter(([k]) => k !== '')
                                                            .sort((a, b) => a[0].localeCompare(b[0]));
                                                        if (groups.has('')) named.push(['', groups.get('')]);
                                                        return named.map(([groupName, groupItems]) => (
                                                            <optgroup
                                                                key={groupName || '__none__'}
                                                                label={`📁 ${groupName || t('landings.noGroup', 'No group')}`}
                                                            >
                                                                {groupItems.map(al => <option key={al.id} value={al.id}>{al.name}{al.is_pwa ? ' · PWA' : ''}</option>)}
                                                            </optgroup>
                                                        ));
                                                    };

                                                    return (
                                                        <div className="space-y-4 rounded-2xl p-4" style={{ border: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-card)' }}>
                                                            <div className="text-xs" style={{ color: 'var(--color-text-muted)', lineHeight: 1.5 }}>
                                                                {t('cloaking.description')}
                                                            </div>

                                                            {/* Detection Layers Pills */}
                                                            <div>
                                                                <span className="text-xs font-semibold uppercase tracking-wider block mb-2" style={{ color: 'var(--color-text-muted)' }}>
                                                                    {t('streamRefine.detectionLayers', 'Bot Protection Layers')}
                                                                </span>
                                                                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                                                                    {[
                                                                        ['detect_datacenter', t('cloaking.datacenter', 'Datacenter / ASN')],
                                                                        ['detect_vpn', t('cloaking.vpnProxy', 'VPN / Proxy')],
                                                                        ['detect_bots', t('cloaking.bots', 'Known Bots / Crawlers')],
                                                                        ['detect_ua', t('cloaking.uaHeuristics', 'UA Heuristics')],
                                                                    ].map(([key, label]) => {
                                                                        const isChecked = sc[key] !== false;
                                                                        return (
                                                                            <label
                                                                                key={key}
                                                                                className="flex items-center gap-2 p-2 rounded-xl border cursor-pointer select-none transition-all text-xs font-medium"
                                                                                style={{
                                                                                    backgroundColor: isChecked ? 'var(--color-primary-light)' : 'var(--color-bg-soft)',
                                                                                    borderColor: isChecked ? 'var(--color-primary)' : 'var(--color-border)',
                                                                                    color: isChecked ? 'var(--color-primary)' : 'var(--color-text-primary)'
                                                                                }}
                                                                            >
                                                                                <input
                                                                                    type="checkbox"
                                                                                    checked={isChecked}
                                                                                    onChange={e => setCloakField(key, e.target.checked)}
                                                                                    className="w-3.5 h-3.5 rounded"
                                                                                    style={{ accentColor: 'var(--color-primary)' }}
                                                                                />
                                                                                <span>{label}</span>
                                                                            </label>
                                                                        );
                                                                    })}
                                                                </div>
                                                            </div>

                                                            {/* W4: Detection layer degradation warnings */}
                                                            {(sc.detect_datacenter !== false || sc.detect_vpn !== false) && (
                                                                <div className="space-y-2">
                                                                    {sc.detect_datacenter !== false && geoTargetingReady.asn === false && (
                                                                        <div style={{
                                                                            padding: '8px 10px',
                                                                            background: 'var(--color-warning-bg)',
                                                                            borderRadius: '8px',
                                                                            fontSize: '11px',
                                                                            color: 'var(--color-warning)',
                                                                            display: 'flex',
                                                                            alignItems: 'flex-start',
                                                                            gap: '6px'
                                                                        }}>
                                                                            <AlertTriangle className="w-3.5 h-3.5 shrink-0" style={{ marginTop: '1px' }} />
                                                                            <span>{t('cloaking.inactiveDatacenterWarning')}</span>
                                                                        </div>
                                                                    )}
                                                                    {sc.detect_vpn !== false && geoTargetingReady.proxy === false && (
                                                                        <div style={{
                                                                            padding: '8px 10px',
                                                                            background: 'var(--color-warning-bg)',
                                                                            borderRadius: '8px',
                                                                            fontSize: '11px',
                                                                            color: 'var(--color-warning)',
                                                                            display: 'flex',
                                                                            alignItems: 'flex-start',
                                                                            gap: '6px'
                                                                        }}>
                                                                            <AlertTriangle className="w-3.5 h-3.5 shrink-0" style={{ marginTop: '1px' }} />
                                                                            <span>{t('cloaking.inactiveVpnWarning')}</span>
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            )}

                                                            {/* Sensitivity & JS Challenge row */}
                                                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2" style={{ borderTop: '1px solid var(--color-border)' }}>
                                                                <div>
                                                                    <label className="text-xs font-semibold uppercase mb-1 block" style={{ color: 'var(--color-text-muted)' }}>
                                                                        {t('cloaking.sensitivity')}
                                                                    </label>
                                                                    <select
                                                                        value={sc.sensitivity || 'medium'}
                                                                        onChange={e => setCloakField('sensitivity', e.target.value)}
                                                                        className="form-select text-xs py-1.5 rounded-xl"
                                                                    >
                                                                        <option value="low">{t('cloaking.sensitivityLow', 'Low (Fewer false positives)')}</option>
                                                                        <option value="medium">{t('cloaking.sensitivityMedium', 'Medium (Recommended balance)')}</option>
                                                                        <option value="high">{t('cloaking.sensitivityHigh', 'High (Aggressive blocking)')}</option>
                                                                    </select>
                                                                </div>
                                                                <div>
                                                                    <label className="text-xs font-semibold uppercase mb-1 block" style={{ color: 'var(--color-text-muted)' }}>
                                                                        {t('cloaking.jsChallenge', 'Active Browser Verification')}
                                                                    </label>
                                                                    <label
                                                                        className="flex items-center gap-2 p-1.5 rounded-xl border cursor-pointer select-none text-xs"
                                                                        style={{
                                                                            backgroundColor: sc.js_challenge ? 'var(--color-primary-light)' : 'var(--color-bg-soft)',
                                                                            borderColor: sc.js_challenge ? 'var(--color-primary)' : 'var(--color-border)',
                                                                            color: 'var(--color-text-primary)'
                                                                        }}
                                                                    >
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={Boolean(sc.js_challenge)}
                                                                            onChange={e => setCloakField('js_challenge', e.target.checked)}
                                                                            className="w-3.5 h-3.5"
                                                                            style={{ accentColor: 'var(--color-primary)' }}
                                                                        />
                                                                        <span>{t('cloaking.jsChallenge', 'JS Fingerprint Challenge')}</span>
                                                                    </label>
                                                                </div>
                                                                <div>
                                                                    <label className="text-xs font-semibold uppercase mb-1 block" style={{ color: 'var(--color-text-muted)' }}>
                                                                        {t('browserCheck.streamLabel')}
                                                                    </label>
                                                                    <select
                                                                        value={sc.browser_check === 'off' ? 'off' : 'inherit'}
                                                                        onChange={e => setCloakField('browser_check', e.target.value)}
                                                                        className="form-select text-xs py-1.5 rounded-xl"
                                                                        data-testid="stream-browser-check"
                                                                    >
                                                                        <option value="inherit">{t('browserCheck.streamInherit')}</option>
                                                                        <option value="off">{t('browserCheck.streamOff')}</option>
                                                                    </select>
                                                                    <p className="text-[11px] mt-1 mb-0" style={{ color: 'var(--color-text-muted)' }}>
                                                                        {sc.js_challenge ? t('browserCheck.streamHintJs') : t('browserCheck.streamHintNoJs')}
                                                                    </p>
                                                                </div>
                                                                <div>
                                                                    <label className="text-xs font-semibold uppercase mb-1 block" style={{ color: 'var(--color-text-muted)' }}>
                                                                        {t('cloaking.referrerSource', 'Referral source')}
                                                                    </label>
                                                                    <select
                                                                        value={sc.search_referrer ? 'search' : 'any'}
                                                                        onChange={e => setCloakField('search_referrer', e.target.value === 'search')}
                                                                        className="form-select text-xs py-1.5 rounded-xl"
                                                                        data-testid="stream-search-referrer"
                                                                    >
                                                                        <option value="any">{t('cloaking.referrerAny', 'Any / direct allowed')}</option>
                                                                        <option value="search">{t('cloaking.referrerSearch', 'From search only')}</option>
                                                                    </select>
                                                                    <p className="text-[11px] mt-1 mb-0" style={{ color: 'var(--color-text-muted)' }}>
                                                                        {t('cloaking.referrerHint')}
                                                                    </p>
                                                                </div>
                                                            </div>

                                                            {/* JS-challenge preloader (#18): what the visitor sees
                                                                while the probe runs, independent of the Safe Page */}
                                                            {Boolean(sc.js_challenge) && (() => {
                                                                const custom = Boolean(sc.js_challenge_html);
                                                                return (
                                                                    <div className="mt-3 p-3 rounded-xl" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                                                        <div className="flex items-center justify-between gap-2 flex-wrap">
                                                                            <div className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                                                {t('cloaking.jsPreloader', 'JS Challenge Preloader')}
                                                                            </div>
                                                                            <select
                                                                                value={custom ? 'custom' : 'default'}
                                                                                onChange={e => updateStream(idx, 'schema_custom', {
                                                                                    ...sc,
                                                                                    js_challenge_html: e.target.value === 'custom'
                                                                                        ? (sc.js_challenge_html || JS_PRELOADER_TEMPLATE)
                                                                                        : '',
                                                                                })}
                                                                                className="form-select text-xs py-1.5 rounded-xl"
                                                                                data-testid="stream-js-preloader-mode"
                                                                            >
                                                                                <option value="default">{t('cloaking.jsPreloaderDefault', 'Built-in loading page')}</option>
                                                                                <option value="custom">{t('cloaking.jsPreloaderCustom', 'Custom HTML')}</option>
                                                                            </select>
                                                                        </div>
                                                                        {!custom ? (
                                                                            <p className="text-[11px] mt-2 mb-0" style={{ color: 'var(--color-text-muted)', lineHeight: 1.4 }}>
                                                                                {sc.safe_html
                                                                                    ? t('cloaking.jsPreloaderLegacyNote', 'The Safe Page HTML is currently shown during the check (legacy behavior). Choose Custom HTML to override it.')
                                                                                    : t('cloaking.jsPreloaderHint', 'Visitors see the built-in loading page while the browser check runs.')}
                                                                            </p>
                                                                        ) : (
                                                                            <>
                                                                                <p className="text-[11px] mt-2 mb-2" style={{ color: 'var(--color-text-muted)', lineHeight: 1.4 }}>
                                                                                    {t('cloaking.jsPreloaderHintCustom', 'Shown while the browser check runs (a fraction of a second). Avoid redirect scripts — the verification probe is injected automatically.')}
                                                                                </p>
                                                                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-2">
                                                                                    <textarea
                                                                                        value={sc.js_challenge_html || ''}
                                                                                        onChange={e => setCloakField('js_challenge_html', e.target.value)}
                                                                                        className="form-input text-xs font-mono py-1.5 rounded-xl"
                                                                                        rows={10}
                                                                                        spellCheck={false}
                                                                                        data-testid="stream-js-preloader-html"
                                                                                    />
                                                                                    <div className="rounded-xl overflow-hidden" style={{ border: '1px solid var(--color-border)' }}>
                                                                                        <div className="px-2 py-1 text-[10px] font-semibold uppercase" style={{ color: 'var(--color-text-muted)', borderBottom: '1px solid var(--color-border)' }}>
                                                                                            {t('cloaking.jsPreloaderPreview', 'Live preview')}
                                                                                        </div>
                                                                                        <iframe
                                                                                            title={t('cloaking.jsPreloaderPreview', 'Live preview')}
                                                                                            srcDoc={sc.js_challenge_html || ''}
                                                                                            sandbox="allow-scripts"
                                                                                            className="w-full border-0"
                                                                                            style={{ height: 220, background: '#fff', display: 'block' }}
                                                                                            data-testid="stream-js-preloader-preview"
                                                                                        />
                                                                                    </div>
                                                                                </div>
                                                                            </>
                                                                        )}
                                                                    </div>
                                                                );
                                                            })()}

                                                            {/* W2: Cloak diagnostics panel */}
                                                            {(() => {
                                                                if (cloakSummaryLoading) {
                                                                    return (
                                                                        <div className="p-3 rounded-xl mt-3" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                                                            <div className="text-xs text-[var(--color-text-muted)]">{t('common.loading', 'Loading...')}</div>
                                                                        </div>
                                                                    );
                                                                }
                                                                if (!cloakSummary) {
                                                                    return (
                                                                        <div className="p-3 rounded-xl mt-3" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                                                            <div className="text-xs text-[var(--color-text-muted)]">{t('cloaking.diagnosticsEmpty')}</div>
                                                                        </div>
                                                                    );
                                                                }
                                                                const { total, money, safe, suppressed, by_reason, window: cloakWindow } = cloakSummary;
                                                                const totalHits = total + suppressed;
                                                                const safeRatio = totalHits > 0 ? safe / totalHits : 0;
                                                                const showWarning = safeRatio >= 0.9 && totalHits >= 10;

                                                                return (
                                                                    <div className="mt-3 space-y-3">
                                                                        {/* Warning banner when almost all traffic is safe */}
                                                                        {showWarning && (
                                                                            <div style={{
                                                                                padding: '10px 12px',
                                                                                background: 'var(--color-warning-bg)',
                                                                                borderRadius: '10px',
                                                                                fontSize: '12px',
                                                                                color: 'var(--color-warning)',
                                                                                display: 'flex',
                                                                                alignItems: 'flex-start',
                                                                                gap: '8px'
                                                                            }}>
                                                                                <AlertTriangle className="w-4 h-4 shrink-0" style={{ marginTop: '1px' }} />
                                                                                <div style={{ fontWeight: 500 }}>
                                                                                    {t('cloaking.almostAllSafeWarning')}
                                                                                </div>
                                                                            </div>
                                                                        )}

                                                                        {/* Diagnostics stats */}
                                                                        <div className="p-3 rounded-xl" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                                                            <div className="flex items-center justify-between mb-2">
                                                                                <span className="text-xs font-semibold" style={{ color: 'var(--color-text-muted)' }}>
                                                                                    {/* Window is stated explicitly: the panel and the
                                                                                        Campaigns list must never be compared across
                                                                                        different periods or timezones silently. */}
                                                                                    {cloakWindow
                                                                                        ? t('cloaking.diagnosticsWindow', {
                                                                                            from: cloakWindow.from,
                                                                                            to: cloakWindow.to,
                                                                                            tz: cloakWindow.timezone
                                                                                        })
                                                                                        : t('cloaking.diagnosticsTitle')}
                                                                                </span>
                                                                                <button
                                                                                    onClick={() => {
                                                                                        // W3: open the Click Log modal
                                                                                        // pre-filtered to this campaign's safe
                                                                                        // traffic, over the SAME window the counts
                                                                                        // above were computed for — a hardcoded 24h
                                                                                        // disagrees with them the moment the range moves.
                                                                                        openClickLog({
                                                                                            route: 'safe',
                                                                                            streamId: Number(stream.id) > 0 ? Number(stream.id) : 0,
                                                                                            from: cloakRange.from,
                                                                                            to: cloakRange.to
                                                                                        });
                                                                                    }}
                                                                                    className="text-xs hover:underline"
                                                                                    style={{ color: 'var(--color-primary)', background: 'none', border: 'none', cursor: 'pointer', padding: 0 }}
                                                                                >
                                                                                    {t('cloaking.diagnosticsViewLogs')}
                                                                                </button>
                                                                            </div>
                                                                            {/* The shared picker rather than a second one: presets,
                                                                                calendar, typed fields, timezone select and the mobile
                                                                                bottom sheet all arrive with it, and it cannot drift
                                                                                from the picker on every other page. An earlier pass
                                                                                used native <input type="date">, which opens Chrome's
                                                                                own unthemeable calendar — white on a dark panel.
                                                                                onChange is positional: (from, to, preset). */}
                                                                            <div className="mb-2 flex justify-end">
                                                                                <DateRangePicker
                                                                                    dateFrom={cloakRange.from}
                                                                                    dateTo={cloakRange.to}
                                                                                    initialPreset={cloakRange.preset}
                                                                                    onChange={(from, to, preset) => setCloakRange({ from, to, preset })}
                                                                                    selectedTimezone={reportTimezone}
                                                                                    onTimezoneChange={setReportTimezone}
                                                                                />
                                                                            </div>
                                                                            <div className="text-sm font-medium mb-2" style={{ color: 'var(--color-text-primary)' }}>
                                                                                {t('cloaking.diagnosticsStats', {
                                                                                    hits: totalHits,
                                                                                    money: money,
                                                                                    safe: safe + (suppressed || 0)
                                                                                })}
                                                                            </div>
                                                                            {by_reason && by_reason.length > 0 && (
                                                                                <div>
                                                                                    <div className="text-xs mb-1" style={{ color: 'var(--color-text-muted)' }}>
                                                                                        {t('cloaking.diagnosticsTopReasons')}
                                                                                    </div>
                                                                                    <div className="flex flex-wrap gap-1">
                                                                                        {by_reason.slice(0, 5).map((r, i) => (
                                                                                            <span
                                                                                                key={i}
                                                                                                className="text-[10px] px-2 py-0.5 rounded"
                                                                                                style={{
                                                                                                    backgroundColor: 'var(--color-bg-card)',
                                                                                                    color: 'var(--color-text-secondary)',
                                                                                                    border: '1px solid var(--color-border)'
                                                                                                }}
                                                                                                title={t(`cloakReasons.${r.reason}`, r.reason)}
                                                                                            >
                                                                                                {t('cloaking.diagnosticsReasonItem', {
                                                                                                    reason: r.reason,
                                                                                                    count: r.count
                                                                                                })}
                                                                                            </span>
                                                                                        ))}
                                                                                    </div>
                                                                                </div>
                                                                            )}
                                                                        </div>
                                                                    </div>
                                                                );
                                                            })()}

                                                            {/* Targeting Filters: hard routing rules — any miss goes to the Safe Page */}
                                                            <div className="space-y-3 pt-2" style={{ borderTop: '1px solid var(--color-border)' }}>
                                                                <span className="text-xs font-semibold uppercase tracking-wider block" style={{ color: 'var(--color-text-muted)' }}>
                                                                    🎯 {t('cloaking.targetingTitle', 'Targeting Filters (Mismatch → Safe Page)')}
                                                                </span>

                                                                {/* Country (GEO) */}
                                                                <div>
                                                                    <div className="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                                                                        <label className="text-xs font-semibold" style={{ color: 'var(--color-text-secondary)' }}>
                                                                            🌍 {t('cloaking.geoFilter', 'Country Filter')}
                                                                        </label>
                                                                        <div className="flex items-center gap-3 text-xs">
                                                                            {[['allow', t('cloaking.allowIn', 'Allow (in)')], ['deny', t('cloaking.blockIn', 'Block (in list)')]].map(([mode, label]) => (
                                                                                <label key={mode} className="flex items-center gap-1 cursor-pointer">
                                                                                    <input
                                                                                        type="radio"
                                                                                        name={`cloak_geo_mode_${idx}`}
                                                                                        checked={(sc.geo_mode || 'allow') === mode}
                                                                                        onChange={() => setCloakField('geo_mode', mode)}
                                                                                        className="w-3 h-3"
                                                                                        style={{ accentColor: 'var(--color-primary)' }}
                                                                                    />
                                                                                    <span>{label}</span>
                                                                                </label>
                                                                            ))}
                                                                        </div>
                                                                    </div>
                                                                    <GeoSelector
                                                                        value={sc.countries || ''}
                                                                        onChange={selected => setCloakField('countries', selected)}
                                                                        placeholder={t('cloaking.geoPlaceholder', 'Select target countries (e.g. US, DE, GB)...')}
                                                                    />
                                                                    {/* Phase 0: Warning when country filter is configured but no geo database */}
                                                                    {(() => {
                                                                        // Only warn in 'allow' mode - missing geo DB in 'deny' mode doesn't block traffic
                                                                        if ((sc.geo_mode || 'allow') !== 'allow') return false;
                                                                        // Normalize countries to string (handle array case from API imports)
                                                                        const countriesStr = Array.isArray(sc.countries)
                                                                            ? sc.countries.join(',')
                                                                            : (sc.countries || '');
                                                                        // Check if Unknown is in the allow-list (suppress warning if so)
                                                                        const countriesList = countriesStr.split(',')
                                                                            .map(c => c.trim().toUpperCase())
                                                                            .filter(Boolean);
                                                                        const hasUnknown = countriesList.includes('UNKNOWN');
                                                                        // Show warning only when: has countries, confirmed no DB, and Unknown not in list
                                                                        return countriesStr.trim() !== '' &&
                                                                            geoTargetingReady.country === false &&
                                                                            !hasUnknown;
                                                                    })() && (
                                                                        <div style={{
                                                                            marginTop: '12px',
                                                                            padding: '10px 12px',
                                                                            background: 'var(--color-warning-bg)',
                                                                            borderRadius: '10px',
                                                                            fontSize: '12px',
                                                                            color: 'var(--color-warning)',
                                                                            display: 'flex',
                                                                            alignItems: 'flex-start',
                                                                            gap: '8px'
                                                                        }}>
                                                                            <AlertTriangle className="w-4 h-4 shrink-0" style={{ marginTop: '1px' }} />
                                                                            <div style={{ flex: 1 }}>
                                                                                <div style={{ fontWeight: 600, marginBottom: '4px' }}>
                                                                                    {t('admin.noGeoDb')}
                                                                                </div>
                                                                                <div style={{ fontSize: '11px', opacity: 0.9 }}>
                                                                                    {t('cloaking.noGeoDbWarning')}
                                                                                </div>
                                                                                <span style={{ display: 'inline-block', marginTop: '6px', fontSize: '11px', color: 'var(--color-text-muted)' }}>
                                                                                    {t('geoDb.title', 'Geo Databases')}
                                                                                </span>
                                                                            </div>
                                                                        </div>
                                                                    )}
                                                                </div>

                                                                {/* Canonical device groups shared by routing and cloaking */}
                                                                <div>
                                                                    <div className="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                                                                        <label className="text-xs font-semibold" style={{ color: 'var(--color-text-secondary)' }}>
                                                                            📱 {t('cloaking.deviceFilter', 'Device Types')}
                                                                        </label>
                                                                        <div className="flex items-center gap-3 text-xs">
                                                                            {[['allow', t('cloaking.allowOnly', 'Allow only')], ['deny', t('cloaking.blockSelected', 'Block selected')]].map(([mode, label]) => (
                                                                                <label key={mode} className="flex items-center gap-1 cursor-pointer">
                                                                                    <input
                                                                                        type="radio"
                                                                                        name={`cloak_device_mode_${idx}`}
                                                                                        checked={(sc.device_mode || 'allow') === mode}
                                                                                        onChange={() => setCloakField('device_mode', mode)}
                                                                                        className="w-3 h-3"
                                                                                        style={{ accentColor: 'var(--color-primary)' }}
                                                                                    />
                                                                                    <span>{label}</span>
                                                                                </label>
                                                                            ))}
                                                                        </div>
                                                                    </div>
                                                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                                                        {[
                                                                            { id: 'mobile', label: t('streams.mobile', 'Mobile') },
                                                                            { id: 'tablet', label: t('streams.tablet', 'Tablet') },
                                                                            { id: 'desktop', label: t('streams.desktop', 'Desktop') }
                                                                        ].map(({ id: dev, label }) => {
                                                                            const currentDevs = typeof sc.devices === 'string' && sc.devices.trim() !== ''
                                                                                ? sc.devices.split(',').map(d => d.trim().toLowerCase()).filter(Boolean)
                                                                                : ['mobile', 'tablet', 'desktop'];
                                                                            const isSelected = currentDevs.includes(dev);
                                                                            return (
                                                                                <label
                                                                                    key={dev}
                                                                                    className="flex items-center gap-2 p-2 rounded-xl border cursor-pointer select-none transition-all text-xs font-medium"
                                                                                    style={{
                                                                                        backgroundColor: isSelected ? 'var(--color-primary-light)' : 'var(--color-bg-soft)',
                                                                                        borderColor: isSelected ? 'var(--color-primary)' : 'var(--color-border)',
                                                                                        color: isSelected ? 'var(--color-primary)' : 'var(--color-text-primary)'
                                                                                    }}
                                                                                >
                                                                                    <input
                                                                                        type="checkbox"
                                                                                        checked={isSelected}
                                                                                        onChange={e => {
                                                                                            const next = e.target.checked
                                                                                                ? [...currentDevs, dev]
                                                                                                : currentDevs.filter(d => d !== dev);
                                                                                            setCloakField('devices', next.join(','));
                                                                                        }}
                                                                                        className="w-3.5 h-3.5 rounded"
                                                                                        style={{ accentColor: 'var(--color-primary)' }}
                                                                                    />
                                                                                    <span>{label}</span>
                                                                                </label>
                                                                            );
                                                                        })}
                                                                    </div>
                                                                </div>

                                                                {/* Bot ISP blocklist */}
                                                                <div className="space-y-1.5">
                                                                    <label
                                                                        className="flex items-center gap-2 p-2 rounded-xl border cursor-pointer select-none text-xs font-medium"
                                                                        style={{
                                                                            backgroundColor: sc.block_bot_isps !== false ? 'var(--color-primary-light)' : 'var(--color-bg-soft)',
                                                                            borderColor: sc.block_bot_isps !== false ? 'var(--color-primary)' : 'var(--color-border)',
                                                                            color: 'var(--color-text-primary)'
                                                                        }}
                                                                    >
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={sc.block_bot_isps !== false}
                                                                            onChange={e => setCloakField('block_bot_isps', e.target.checked)}
                                                                            className="w-3.5 h-3.5 rounded"
                                                                            style={{ accentColor: 'var(--color-primary)' }}
                                                                        />
                                                                        <span>🛡️ {t('cloaking.blockBotIsps', 'Block Bot & Datacenter ISPs (Facebook, Google, Amazon, Hetzner, etc.)')}</span>
                                                                    </label>
                                                                    {sc.block_bot_isps !== false && (
                                                                        <div>
                                                                            <textarea
                                                                                rows={2}
                                                                                className="form-input text-xs font-mono py-1.5 rounded-xl"
                                                                                placeholder={t('cloaking.botIspPlaceholder', 'Local override: one provider per line (leave empty for the global list)')}
                                                                                value={sc.custom_bot_isps || ''}
                                                                                onChange={e => setCloakField('custom_bot_isps', e.target.value)}
                                                                            />
                                                                            {(() => {
                                                                                // Mirrors CloakDetector::parseBotIspEntries():
                                                                                // entries the tracker will drop (too short / bare
                                                                                // corporate suffix — they match almost every ISP).
                                                                                const ignored = [...new Set(ignoredBotIspEntries(sc.custom_bot_isps || ''))];
                                                                                if (ignored.length === 0) return null;
                                                                                return (
                                                                                    <div style={{
                                                                                        marginTop: '4px',
                                                                                        padding: '6px 8px',
                                                                                        background: 'var(--color-warning-bg)',
                                                                                        borderRadius: '8px',
                                                                                        fontSize: '10px',
                                                                                        color: 'var(--color-warning)',
                                                                                        display: 'flex',
                                                                                        alignItems: 'flex-start',
                                                                                        gap: '6px',
                                                                                        lineHeight: 1.4
                                                                                    }}>
                                                                                        <AlertTriangle className="w-3 h-3 shrink-0" style={{ marginTop: '1px' }} />
                                                                                        <span>
                                                                                            {t('cloaking.botIspIgnoredWarning')}:{' '}
                                                                                            <b>
                                                                                                {ignored.slice(0, 8).join(', ')}
                                                                                                {ignored.length > 8 ? ` +${ignored.length - 8}` : ''}
                                                                                            </b>
                                                                                        </span>
                                                                                    </div>
                                                                                );
                                                                            })()}
                                                                            <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)', lineHeight: 1.5 }}>
                                                                                {t('cloaking.botIspHint', "One provider per line, matched against the visitor's ISP and ASN. Leave empty to use the global list from Settings → Bots.")}
                                                                            </p>
                                                                            {/* W4: ASN database degradation warning */}
                                                                            {geoTargetingReady.asn === false && (
                                                                                <div style={{
                                                                                    marginTop: '8px',
                                                                                    padding: '8px 10px',
                                                                                    background: 'var(--color-warning-bg)',
                                                                                    borderRadius: '8px',
                                                                                    fontSize: '11px',
                                                                                    color: 'var(--color-warning)',
                                                                                    display: 'flex',
                                                                                    alignItems: 'flex-start',
                                                                                    gap: '6px'
                                                                                }}>
                                                                                    <AlertTriangle className="w-3.5 h-3.5 shrink-0" style={{ marginTop: '1px' }} />
                                                                                    <span>{t('cloaking.inactiveBotWarning')}</span>
                                                                                </div>
                                                                            )}
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            </div>

                                                            {/* Safe Page Section */}
                                                            <div className="p-3.5 rounded-xl space-y-3" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                                    <span className="text-xs font-bold uppercase tracking-wider" style={{ color: 'var(--color-text-primary)' }}>
                                                                        🛡️ {t('streamRefine.safePageTitle', 'Safe Page (For Reviewers & Bots)')}
                                                                    </span>
                                                                    <div className="flex flex-wrap rounded-lg overflow-hidden border max-w-full" style={{ borderColor: 'var(--color-border)' }}>
                                                                    {[
                                                                        ['url', t('streamRefine.tabUrl', 'External URL')],
                                                                        ['landing', t('streamRefine.tabLanding', 'Tracker Landing')],
                                                                        ['offer', t('streamRefine.tabOffer', 'Local Offer')],
                                                                        ['html', t('streamRefine.tabHtml', 'Inline HTML')]
                                                                    ].map(([mode, label]) => (
                                                                            <button
                                                                                key={mode}
                                                                                type="button"
                                                                                onClick={() => setSafeMode(mode)}
                                                                                className="flex-auto px-2.5 py-1 text-[11px] font-medium transition whitespace-nowrap"
                                                                                style={{
                                                                                    backgroundColor: safeMode === mode ? 'var(--color-primary)' : 'var(--color-bg-card)',
                                                                                    color: safeMode === mode ? 'var(--color-text-inverse)' : 'var(--color-text-secondary)'
                                                                                }}
                                                                            >
                                                                                {label}
                                                                            </button>
                                                                        ))}
                                                                    </div>
                                                                </div>

                                                                {safeMode === 'url' && (
                                                                    <div>
                                                                        <input
                                                                            type="url"
                                                                            value={sc.safe_url || ''}
                                                                            onChange={e => setCloakField('safe_url', e.target.value)}
                                                                            className="form-input text-xs font-mono py-1.5 rounded-xl"
                                                                            placeholder="https://safe-white-page.com"
                                                                        />
                                                                    </div>
                                                                )}

                                                                {safeMode === 'landing' && (
                                                                    <div className="flex items-center gap-2">
                                                                        <select
                                                                            value={sc.safe_landing_id || ''}
                                                                            onChange={e => setCloakField('safe_landing_id', e.target.value ? parseInt(e.target.value) : null)}
                                                                            className="form-select text-xs py-1.5 rounded-xl flex-1 min-w-0"
                                                                        >
                                                                            <option value="">{t('cloaking.safeLandingNone', 'Select a Safe Landing...')}</option>
                                                                            {renderGroupedEntities(allLandings)}
                                                                        </select>
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => openSafePicker(idx, 'safe_landing_id')}
                                                                            className="action-btn shrink-0"
                                                                            title={t('picker.safeLandingsTitle', 'Select a Safe Landing')}
                                                                        >
                                                                            <Search className="w-4 h-4" />
                                                                        </button>
                                                                    </div>
                                                                )}

                                                                {safeMode === 'offer' && (
                                                                    localOffers.length > 0 ? (
                                                                        <div className="flex items-center gap-2">
                                                                            <select
                                                                                value={sc.safe_offer_id || ''}
                                                                                onChange={e => setCloakField('safe_offer_id', e.target.value ? parseInt(e.target.value) : null)}
                                                                                className="form-select text-xs py-1.5 rounded-xl flex-1 min-w-0"
                                                                            >
                                                                                <option value="">{t('cloaking.safeOfferNone', 'Select a Safe Offer...')}</option>
                                                                                {renderGroupedEntities(localOffers)}
                                                                            </select>
                                                                            <button
                                                                                type="button"
                                                                                onClick={() => openSafePicker(idx, 'safe_offer_id')}
                                                                                className="action-btn shrink-0"
                                                                                title={t('picker.safeOffersTitle', 'Select a Safe Offer')}
                                                                            >
                                                                                <Search className="w-4 h-4" />
                                                                            </button>
                                                                        </div>
                                                                    ) : (
                                                                        <div className="text-xs py-2 px-3 rounded-xl border border-dashed" style={{ borderColor: 'var(--color-border)', color: 'var(--color-text-muted)' }}>
                                                                            {t('cloaking.noLocalOffers', 'No local offers yet — create one in Offers (type Local) or build it in LeadForge.')}
                                                                        </div>
                                                                    )
                                                                )}

                                                                {safeMode === 'html' && (
                                                                    <div>
                                                                        <textarea
                                                                            value={sc.safe_html || ''}
                                                                            onChange={e => setCloakField('safe_html', e.target.value)}
                                                                            className="form-input text-xs font-mono py-1.5 rounded-xl"
                                                                            rows={3}
                                                                            placeholder="<!DOCTYPE html><html><body><h1>Welcome</h1></body></html>"
                                                                        />
                                                                    </div>
                                                                )}

                                                                {/* W3.2: Split click logging and report filtering checkboxes */}
                                                                <div className="pt-2 space-y-3" style={{ borderTop: '1px solid var(--color-border)' }}>
                                                                    {/* Log Safe Page clicks */}
                                                                    <label className="flex items-start gap-2 cursor-pointer select-none">
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={normalizedSc.log_safe_clicks !== false}
                                                                            onChange={e => setCloakField('log_safe_clicks', e.target.checked)}
                                                                            className="w-4 h-4 rounded mt-0.5"
                                                                            style={{ accentColor: 'var(--color-primary)' }}
                                                                        />
                                                                        <span>
                                                                            <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                                                📝 {t('cloaking.logSafeClicks', 'Log Safe Page clicks')}
                                                                            </span>
                                                                            <span className="block text-[11px]" style={{ color: 'var(--color-text-muted)', lineHeight: 1.4 }}>
                                                                                {t('cloaking.logSafeClicksHint', 'Safe Page hits are written to the click log with is_safe_page=1. Uncheck to drop them from the database entirely.')}
                                                                            </span>
                                                                        </span>
                                                                    </label>

                                                                    {/* Exclude Safe Page clicks from reports */}
                                                                    <label className="flex items-start gap-2 cursor-pointer select-none">
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={normalizedSc.exclude_safe_from_reports !== false}
                                                                            onChange={e => setCloakField('exclude_safe_from_reports', e.target.checked)}
                                                                            className="w-4 h-4 rounded mt-0.5"
                                                                            style={{ accentColor: 'var(--color-primary)' }}
                                                                        />
                                                                        <span>
                                                                            <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                                                📊 {t('cloaking.excludeSafeFromReports', 'Exclude Safe Page clicks from reports')}
                                                                            </span>
                                                                            <span className="block text-[11px]" style={{ color: 'var(--color-text-muted)', lineHeight: 1.4 }}>
                                                                                {t('cloaking.excludeSafeFromReportsHint', 'Safe Page hits stay visible in the click log but drop out of every report metric — Clicks, Visitors, uniques, bots, cost, CPC and CR. A safe hit is still a visit to the campaign link, so unticking puts it back into Clicks too.')}
                                                                            </span>
                                                                        </span>
                                                                    </label>
                                                                </div>
                                                            </div>

                                                            {/* Gate mode: clean visitors continue to the streams below */}
                                                            <div className="p-3.5 rounded-xl space-y-2" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                                                <label className="flex items-start gap-2 cursor-pointer select-none">
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={normBool(sc.pass_clean_to_next)}
                                                                        onChange={e => setCloakField('pass_clean_to_next', e.target.checked)}
                                                                        className="w-4 h-4 rounded mt-0.5"
                                                                        style={{ accentColor: 'var(--color-primary)' }}
                                                                    />
                                                                    <span>
                                                                        <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                                            {t('cloaking.passCleanToNext')}
                                                                        </span>
                                                                        <span className="block text-[11px]" style={{ color: 'var(--color-text-muted)', lineHeight: 1.4 }}>
                                                                            {t('cloaking.passCleanToNextHint')}
                                                                        </span>
                                                                    </span>
                                                                </label>
                                                                {normBool(sc.pass_clean_to_next) && (
                                                                    <div className="text-[11px] px-2.5 py-1.5 rounded-lg" style={{ backgroundColor: 'var(--color-primary-light)', color: 'var(--color-text-secondary)', lineHeight: 1.4 }}>
                                                                        {t('cloaking.passCleanToNextOrder')}
                                                                    </div>
                                                                )}
                                                            </div>
                                                            {!normBool(sc.pass_clean_to_next) && (<>
                                                            {/* Money Page Section */}
                                                            <div className="p-3.5 rounded-xl space-y-3" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                                                <span className="text-xs font-bold uppercase tracking-wider block" style={{ color: 'var(--color-text-primary)' }}>
                                                                    💰 {t('streamRefine.moneyPageTitle', 'Money Page (For Real Visitors)')}
                                                                </span>

                                                                {/* Money Landings */}
                                                                <div>
                                                                    <div className="flex justify-between items-center flex-wrap gap-2 mb-1.5">
                                                                        <span className="text-xs font-semibold" style={{ color: 'var(--color-text-secondary)' }}>{t('editor.landings')}</span>
                                                                        <div className="flex items-center gap-2 flex-wrap justify-end min-w-0">
                                                                            {renderSchemaAutoControls(idx, 'landings', sc.landings)}
                                                                            {renderSchemaEqualizeButton(idx, 'landings', sc.landings)}
                                                                            <AddDropdownButton
                                                                                label={t('editor.addLandings')}
                                                                                createLabel={t('editor.createLandingDropdown')}
                                                                                onMain={() => openEntityPicker(idx, 'landings')}
                                                                                onCreate={() => setQuickCreate({ kind: 'landings', streamIdx: idx })}
                                                                            />
                                                                        </div>
                                                                    </div>
                                                                    {renderAutoStatusPanel(idx, 'landings')}
                                                                    {(sc.landings || []).length === 0 ? (
                                                                        <div className="text-xs py-3 px-4 rounded-xl border border-dashed text-center" style={{ backgroundColor: 'var(--color-bg-soft)', borderColor: 'var(--color-border)', color: 'var(--color-text-muted)' }}>
                                                                            {t('editor.noLandingsAdded')}
                                                                        </div>
                                                                    ) : (
                                                                        <div className="space-y-1.5">
                                                                            {(sc.landings || []).map((l, lIdx, list) => renderLandingRow(idx, l, lIdx, list))}
                                                                        </div>
                                                                    )}
                                                                </div>

                                                                {/* Money Offers */}
                                                                <div className="pt-2" style={{ borderTop: '1px solid var(--color-border)' }}>
                                                                    <div className="flex justify-between items-center flex-wrap gap-2 mb-1.5">
                                                                        <span className="text-xs font-semibold" style={{ color: 'var(--color-text-secondary)' }}>{t('editor.offers')}</span>
                                                                        <div className="flex items-center gap-2 flex-wrap justify-end min-w-0">
                                                                            {renderSchemaAutoControls(idx, 'offers', sc.offers)}
                                                                            {renderSchemaEqualizeButton(idx, 'offers', sc.offers)}
                                                                            <AddDropdownButton
                                                                                label={t('editor.addOffers')}
                                                                                createLabel={t('editor.createOfferDropdown')}
                                                                                onMain={() => openEntityPicker(idx, 'offers')}
                                                                                onCreate={() => setQuickCreate({ kind: 'offers', streamIdx: idx })}
                                                                            />
                                                                        </div>
                                                                    </div>
                                                                    {renderAutoStatusPanel(idx, 'offers')}
                                                                    {(sc.offers || []).length === 0 ? (
                                                                        <div className="text-xs py-3 px-4 rounded-xl border border-dashed text-center" style={{ backgroundColor: 'var(--color-bg-soft)', borderColor: 'var(--color-border)', color: 'var(--color-text-muted)' }}>
                                                                            {t('editor.noOffersAdded')}
                                                                        </div>
                                                                    ) : (
                                                                        <div className="space-y-1.5">
                                                                            {(sc.offers || []).map((o, oIdx, list) => renderOfferRow(idx, o, oIdx, list))}
                                                                        </div>
                                                                    )}
                                                                    {renderOfferSelection(idx, stream)}
                                                                    {renderUnseenToggle(idx, stream)}
                                                                </div>
                                                            </div>
                                                            </>)}
                                                        </div>
                                                    );
                                                })()}

                                                {stream.schema_type === 'redirect' && (() => {
                                                    const sc = stream.schema_custom || {};
                                                    const isDirectUrl = sc.redirect_mode === 'direct_url' || !!sc.direct_url;
                                                    const setRedirectMode = (mode) => {
                                                        updateStream(idx, 'schema_custom', { ...sc, redirect_mode: mode });
                                                    };
                                                    const setDirectUrl = (url) => {
                                                        updateStream(idx, 'schema_custom', { ...sc, redirect_mode: 'direct_url', direct_url: url });
                                                    };

                                                    return (
                                                        <div className="space-y-4 rounded-2xl p-4" style={{ border: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-card)' }}>
                                                            {/* Segmented Destination Mode Selector: Tracker Offer vs Direct URL */}
                                                            <div>
                                                                <label className="text-xs font-semibold uppercase mb-1.5 block" style={{ color: 'var(--color-text-muted)' }}>
                                                                    {t('streamRefine.directMode', 'Destination Type')}
                                                                </label>
                                                                <div className="flex rounded-xl overflow-hidden max-w-sm" style={{ border: '1px solid var(--color-border)' }}>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setRedirectMode('offers')}
                                                                        className="flex-1 px-3 py-1.5 text-xs font-medium transition"
                                                                        style={{
                                                                            backgroundColor: !isDirectUrl ? 'var(--color-primary-light)' : 'var(--color-bg-soft)',
                                                                            color: !isDirectUrl ? 'var(--color-primary)' : 'var(--color-text-secondary)',
                                                                            borderRight: '1px solid var(--color-border)'
                                                                        }}
                                                                    >
                                                                        {t('streamRefine.trackerOffer', 'Tracker Offer')}
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setRedirectMode('direct_url')}
                                                                        className="flex-1 px-3 py-1.5 text-xs font-medium transition"
                                                                        style={{
                                                                            backgroundColor: isDirectUrl ? 'var(--color-primary-light)' : 'var(--color-bg-soft)',
                                                                            color: isDirectUrl ? 'var(--color-primary)' : 'var(--color-text-secondary)'
                                                                        }}
                                                                    >
                                                                        {t('streamRefine.directUrl', 'Direct URL')}
                                                                    </button>
                                                                </div>
                                                            </div>

                                                            {isDirectUrl ? (
                                                                <div className="space-y-2">
                                                                    <label className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>
                                                                        {t('streamRefine.directUrl', 'Direct Target URL')}
                                                                    </label>
                                                                    <input
                                                                        type="url"
                                                                        value={sc.direct_url || ''}
                                                                        onChange={e => setDirectUrl(e.target.value)}
                                                                        placeholder={t('streamRefine.directUrlPlaceholder', 'https://affiliate-offer.com/?subid={subid}&clickid={clickid}')}
                                                                        className="form-input text-xs font-mono py-2 rounded-xl"
                                                                    />
                                                                    <p className="text-xs" style={{ color: 'var(--color-text-muted)', lineHeight: 1.5 }}>
                                                                        {t('streamRefine.directUrlHelp')}
                                                                    </p>
                                                                    {/* Query String Passthrough: Auto-add all tracking parameters */}
                                                                    <div className="flex items-center gap-2 pt-1">
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => {
                                                                                // param={alias} for every traffic-source
                                                                                // row (resolved from what layer 1 captured),
                                                                                // plus the tracker-native macros no source
                                                                                // declares. Merged into the existing query —
                                                                                // hand-typed values are kept, keys never
                                                                                // duplicated, so re-clicking is a no-op.
                                                                                const rows = parseSourceParamRows(activeSource);
                                                                                const activeRows = rows.length ? rows : DEFAULT_PARAM_ROWS;
                                                                                const seen = new Set();
                                                                                const generated = [];
                                                                                for (const r of activeRows) {
                                                                                    if (seen.has(r.param)) continue;
                                                                                    seen.add(r.param);
                                                                                    generated.push([r.param, `{${r.alias}}`]);
                                                                                }
                                                                                for (const native of TRACKER_NATIVE_MACROS) {
                                                                                    if (seen.has(native)) continue;
                                                                                    seen.add(native);
                                                                                    generated.push([native, `{${native}}`]);
                                                                                }
                                                                                setDirectUrl(mergeDirectUrlQuery(sc.direct_url || '', generated));
                                                                            }}
                                                                            className="text-[11px] px-2 py-1 rounded-lg border font-medium transition-colors hover:border-blue-400"
                                                                            style={{ backgroundColor: 'var(--color-primary-soft)', borderColor: 'var(--color-primary)', color: 'var(--color-primary)' }}
                                                                            title={t('streamRefine.passthroughHint', 'Add all Facebook & UTM tracking parameters to forward to the destination')}
                                                                        >
                                                                            <RefreshCw className="w-3 h-3 inline mr-1" />
                                                                            {t('streamRefine.passthroughParams', 'Add All Tracking Parameters')}
                                                                        </button>
                                                                        <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>
                                                                            {t('streamRefine.passthroughHelp', 'Auto-add Facebook & UTM macros')}
                                                                        </span>
                                                                    </div>
                                                                    {/* Macro Helper Tags */}
                                                                    <div className="flex flex-wrap gap-1.5 pt-1">
                                                                        {['{subid}', '{clickid}', '{country}', '{ip}', '{sub_id_1}', '{sub_id_2}', '{sub_id_3}', '{cost}', '{tracker_campaign_name}', '{exit_url}', '{entry_url}', '{referrer}'].map(tag => (
                                                                            <button
                                                                                key={tag}
                                                                                type="button"
                                                                                onClick={() => setDirectUrl((sc.direct_url || '') + (sc.direct_url?.includes('?') ? '&' : '?') + `${tag.slice(1,-1)}=${tag}`)}
                                                                                className="text-[11px] px-2 py-0.5 rounded-lg border font-mono transition-colors hover:border-blue-400"
                                                                                style={{ backgroundColor: 'var(--color-bg-soft)', borderColor: 'var(--color-border)', color: 'var(--color-text-secondary)' }}
                                                                            >
                                                                                + {tag}
                                                                            </button>
                                                                        ))}
                                                                    </div>
                                                                </div>
                                                            ) : (
                                                                <div className="space-y-3">
                                                                    <div className="flex justify-between items-center">
                                                                        <span className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t('editor.offers')}</span>
                                                                        <div className="flex items-center gap-2 flex-wrap justify-end min-w-0">
                                                                            {renderSchemaAutoControls(idx, 'offers', sc.offers)}
                                                                            {renderSchemaEqualizeButton(idx, 'offers', sc.offers)}
                                                                            <AddDropdownButton
                                                                                label={t('editor.addOffers')}
                                                                                createLabel={t('editor.createOfferDropdown')}
                                                                                onMain={() => openEntityPicker(idx, 'offers')}
                                                                                onCreate={() => setQuickCreate({ kind: 'offers', streamIdx: idx })}
                                                                            />
                                                                        </div>
                                                                    </div>
                                                                    {renderAutoStatusPanel(idx, 'offers')}

                                                                    {(() => {
                                                                        const offers = sc.offers || [];
                                                                        const totalWeight = offers.reduce((sum, o) => sum + (parseInt(o.weight) || 0), 0);
                                                                        const isOverWeight = totalWeight > 100 && offers.length > 1;

                                                                        return (
                                                                            <>
                                                                                {offers.length === 0 && (
                                                                                    <div className="text-xs text-center py-4 rounded-xl border border-dashed" style={{ color: 'var(--color-text-muted)', borderColor: 'var(--color-border)' }}>
                                                                                        {t('editor.addOffersHelp')}
                                                                                    </div>
                                                                                )}
                                                                                {isOverWeight && (
                                                                                    <div className="text-xs rounded-lg p-2" style={{ color: 'var(--color-warning)', backgroundColor: 'var(--color-warning-bg)', border: '1px solid var(--color-warning)' }}>
                                                                                        {t('editor.weightWarning')} {totalWeight}{t('editor.weightWarningEnd')}
                                                                                    </div>
                                                                                )}
                                                                                {offers.map((o, oIdx, list) => renderOfferRow(idx, o, oIdx, list))}
                                                                            </>
                                                                        );
                                                                    })()}
                                                                    {renderUnseenToggle(idx, stream)}
                                                                    <p className="text-[11px] flex items-center gap-1 flex-wrap mb-0" style={{ color: 'var(--color-text-muted)' }}>
                                                                        <span>{t('editor.needLandingHint')}</span>
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => updateStream(idx, 'schema_type', 'landing_offer')}
                                                                            className="font-medium underline cursor-pointer"
                                                                            style={{ color: 'var(--color-primary)', background: 'none', border: 'none', padding: 0 }}
                                                                        >
                                                                            {t('editor.landingOffer')}
                                                                        </button>
                                                                    </p>
                                                                </div>
                                                            )}
                                                        </div>
                                                    );
                                                })()}

                                                {/* Filters */}
                                                {stream.type !== 'fallback' && (
                                                    <div>
                                                        <div className="flex justify-between items-center flex-wrap gap-2 mb-2">
                                                            <div className="flex items-center gap-2">
                                                                <span className="text-xs font-semibold uppercase" style={{ color: 'var(--color-text-muted)' }}>{t('editor.filters')}</span>
                                                                {/* AND / OR is always in view, the way Keitaro's "Relation" is. It used
                                                                    to appear from the second filter on: a user who had not added the
                                                                    filters yet could not find the switch the instructions named. */}
                                                                <div className="inline-flex rounded-lg p-0.5" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }} title={t('editor.filtersLogicHint')}>
                                                                    {['and', 'or'].map(mode => {
                                                                        const active = (stream.filters_logic || 'and') === mode;
                                                                        return (
                                                                            <button
                                                                                key={mode}
                                                                                type="button"
                                                                                aria-pressed={active}
                                                                                onClick={() => updateStream(idx, 'filters_logic', mode)}
                                                                                className="px-2 py-0.5 text-[11px] font-bold rounded-md transition-colors"
                                                                                style={{
                                                                                    backgroundColor: active ? 'var(--color-primary)' : 'transparent',
                                                                                    color: active ? 'var(--color-text-inverse)' : 'var(--color-text-secondary)'
                                                                                }}
                                                                            >
                                                                                {mode.toUpperCase()}
                                                                            </button>
                                                                        );
                                                                    })}
                                                                </div>
                                                            </div>
                                                            <button onClick={() => openFilterModal(idx)} className="text-xs" style={{ color: 'var(--color-primary)' }}>{t('editor.addFilter')}</button>
                                                        </div>
                                                        {/* How AND / OR work, in plain words. Only in the first stream that has
                                                            filters (not repeated per stream), and once closed it stays closed
                                                            everywhere — the hover hint on the switch is still there. */}
                                                        {idx === formData.streams.findIndex(st => st.type !== 'fallback') && (
                                                            <InfoBanner storageKey="filters_logic" title={t('help.filtersLogicTitle')}>
                                                                <p className="mb-1"><b>AND</b> — {t('help.filtersLogicAnd')}</p>
                                                                <p className="mb-1"><b>OR</b> — {t('help.filtersLogicOr')}</p>
                                                                <p className="mb-0">{t('help.filtersLogicExample')}</p>
                                                            </InfoBanner>
                                                        )}
                                                        {stream.filters && stream.filters.length > 0 ? (
                                                            <div className="space-y-1">
                                                                {stream.filters.map((f, fIdx) => (
                                                                    <div key={fIdx} className="flex rounded-lg text-sm overflow-hidden items-center" style={{ border: '1px solid var(--color-border)' }}>
                                                                        <div className="px-2 py-1 font-semibold whitespace-nowrap" style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-primary)' }}>
                                                                            {f.name === 'Parameter'
                                                                                ? <>{t('filters.parameter')} <span className="font-mono">{f.param || '?'}</span></>
                                                                                : f.name}
                                                                        </div>
                                                                        <div className="px-2 py-1 font-bold" style={{ color: f.mode === 'include' ? 'var(--color-success)' : 'var(--color-danger)' }}>
                                                                            {f.mode === 'include' ? '✓' : '✗'}
                                                                        </div>
                                                                        <div
                                                                            className="flex-1 px-2 py-1 truncate cursor-pointer hover:underline"
                                                                            style={{ color: 'var(--color-text-secondary)' }}
                                                                            onClick={() => openFilterModal(idx, fIdx)}
                                                                            title={t('editor.editFilter')}
                                                                        >
                                                                            {(Array.isArray(f.payload) ? f.payload : String(f.payload || '').split(','))
                                                                                .map(v => (EMPTY_CAPABLE_FILTERS[f.name] && isEmptyTokenFor(f.name, v)) ? t('filters.parameterEmptyShort') : String(v).trim())
                                                                                .filter(Boolean)
                                                                                .filter(() => f.name !== 'Bot')
                                                                                .join(', ')}
                                                                            {f.name === 'Bot' && t(`filters.bot_${botSensitivityOf(f)}`)}
                                                                        </div>
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => openFilterModal(idx, fIdx)}
                                                                            className="px-1.5 py-1 text-blue-500 hover:text-blue-700"
                                                                            title={t('editor.editFilter')}
                                                                        >
                                                                            <Edit3 className="w-3.5 h-3.5" />
                                                                        </button>
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => removeFilter(idx, fIdx)}
                                                                            className="px-2 py-1"
                                                                            style={{ color: 'var(--color-danger)' }}
                                                                            title={t('common.delete')}
                                                                        >
                                                                            <X className="w-3.5 h-3.5" />
                                                                        </button>
                                                                    </div>
                                                                ))}
                                                            </div>
                                                        ) : (
                                                            <div className="text-xs rounded-lg p-3 text-center border-2 border-dashed" style={{ color: 'var(--color-text-muted)', backgroundColor: 'var(--color-bg-soft)', borderColor: 'var(--color-border)' }}>
                                                                {t('editor.noFilters')}
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </div>

            {/* Filter Modal */}
            {filterModal.open && (
                <div className="modal-overlay">
                    <div className="modal-content" style={{ maxWidth: '600px', minHeight: '480px', overflow: 'visible', display: 'flex', flexDirection: 'column' }}>
                        <div className="modal-header">
                            <h3 className="modal-title">
                                {filterModal.filterIdx !== null ? t('editor.editFilter') : t('editor.addFilter')}
                            </h3>
                            <button onClick={() => setFilterModal({ open: false, streamIdx: null, filterIdx: null })} className="action-btn">
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <div className="space-y-4 flex-1">
                            <div>
                                <label className="form-label">{t('editor.filterType')}</label>
                                <select
                                    value={newFilter.name}
                                    onChange={e => setNewFilter({
                                        ...newFilter,
                                        name: e.target.value,
                                        payload: e.target.value === 'Bot' ? 'yes' : '',
                                        param: '',
                                        matchEmpty: false,
                                        sensitivity: 'medium'
                                    })}
                                    className="form-select"
                                >
                                    {availableFilters.map(f => (
                                        <option key={f.name} value={f.name}>{f.label}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="form-label">{t('editor.filterMode')}</label>
                                <div className="flex gap-4">
                                    <label className="flex items-center cursor-pointer">
                                        <input
                                            type="radio"
                                            checked={newFilter.mode === 'include'}
                                            onChange={() => setNewFilter({ ...newFilter, mode: 'include' })}
                                            className="mr-2"
                                        />
                                        <span className="font-medium" style={{ color: 'var(--color-success)' }}>{t('editor.allow')}</span>
                                    </label>
                                    <label className="flex items-center cursor-pointer">
                                        <input
                                            type="radio"
                                            checked={newFilter.mode === 'exclude'}
                                            onChange={() => setNewFilter({ ...newFilter, mode: 'exclude' })}
                                            className="mr-2"
                                        />
                                        <span className="font-medium" style={{ color: 'var(--color-danger)' }}>{t('editor.deny')}</span>
                                    </label>
                                </div>
                            </div>
                            {newFilter.name === 'Parameter' && (
                                <div>
                                    <label className="form-label">{t('filters.parameterName')}</label>
                                    <input
                                        type="text"
                                        value={newFilter.param}
                                        onChange={e => setNewFilter({ ...newFilter, param: cleanParamName(e.target.value) })}
                                        className="form-input font-mono"
                                        placeholder={t('filters.parameterNamePlaceholder')}
                                        data-filter-param-name
                                        autoFocus
                                    />
                                </div>
                            )}
                            <div>
                                <label className="form-label">{t('editor.values')}</label>
                                {newFilter.name === 'Country' ? (
                                    <GeoSelector
                                        value={newFilter.payload}
                                        onChange={payload => setNewFilter({ ...newFilter, payload })}
                                        placeholder={t('editor.geoPlaceholder')}
                                    />
                                ) : newFilter.name === 'Bot' ? (
                                    <div className="space-y-2" data-bot-sensitivity>
                                        <div className="text-xs font-semibold" style={{ color: 'var(--color-text-secondary)' }}>{t('filters.botSensitivity')}</div>
                                        {BOT_SENSITIVITIES.map(level => (
                                            <label
                                                key={level}
                                                className="flex items-start gap-2 p-2 rounded-lg cursor-pointer"
                                                style={{
                                                    display: 'flex',
                                                    border: `1px solid ${newFilter.sensitivity === level ? 'var(--color-primary)' : 'var(--color-border)'}`,
                                                    backgroundColor: newFilter.sensitivity === level ? 'var(--color-bg-soft)' : 'transparent'
                                                }}
                                            >
                                                <input
                                                    type="radio"
                                                    name="bot-sensitivity"
                                                    className="mt-1"
                                                    style={{ width: 'auto', flex: 'none', margin: '3px 0 0' }}
                                                    value={level}
                                                    checked={newFilter.sensitivity === level}
                                                    onChange={() => setNewFilter({ ...newFilter, payload: 'yes', sensitivity: level })}
                                                    data-bot-sensitivity-option={level}
                                                />
                                                <span className="flex-1 text-left">
                                                    <span className="block text-sm font-medium" style={{ color: 'var(--color-text-primary)' }}>
                                                        {t(`filters.bot_${level}`)}
                                                    </span>
                                                    <span className="block text-xs" style={{ color: 'var(--color-text-muted)' }}>
                                                        {t(`filters.bot_${level}Hint`)}
                                                    </span>
                                                </span>
                                            </label>
                                        ))}
                                        <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>{t('filters.botReasonsHint')}</p>
                                        {isAdminUser && (
                                            <button type="button" onClick={openBotSettings} className="text-xs underline" style={{ color: 'var(--color-primary)' }} data-bot-settings-link>
                                                {t('filters.botSettingsLink')}
                                            </button>
                                        )}
                                    </div>
                                ) : filterValueOptions[newFilter.name] ? (
                                    <FilterValueSelector
                                        key={newFilter.name}
                                        value={newFilter.payload}
                                        onChange={payload => setNewFilter({ ...newFilter, payload })}
                                        options={filterValueOptions[newFilter.name]}
                                        allowCustom={newFilter.name !== 'Device'}
                                        hint={newFilter.name === 'Language' ? t('filterValues.languageHint') : null}
                                    />
                                ) : (
                                    <input
                                        type="text"
                                        value={newFilter.payload}
                                        onChange={e => setNewFilter({ ...newFilter, payload: e.target.value })}
                                        className={`form-input${newFilter.name === 'Parameter' ? ' font-mono' : ''}`}
                                        placeholder={availableFilters.find(f => f.name === newFilter.name)?.placeholder}
                                        data-filter-values
                                    />
                                )}
                                {EMPTY_CAPABLE_FILTERS[newFilter.name] && (
                                    <label className="form-checkbox-label mt-2">
                                        <input
                                            type="checkbox"
                                            checked={newFilter.matchEmpty}
                                            onChange={e => setNewFilter({ ...newFilter, matchEmpty: e.target.checked })}
                                            data-filter-match-empty
                                        />
                                        {t(EMPTY_CAPABLE_FILTERS[newFilter.name])}
                                    </label>
                                )}
                                {newFilter.name === 'Parameter' && (
                                    <p className="text-xs mt-2" style={{ color: 'var(--color-text-muted)' }}>{t('filters.parameterHint')}</p>
                                )}
                                {(newFilter.name === 'Referer' || newFilter.name === 'UserAgent') && (
                                    <p className="text-xs mt-2" style={{ color: 'var(--color-text-muted)' }}>{t('filters.textPatternHint')}</p>
                                )}
                            </div>
                        </div>

                        <div className="modal-footer">
                            <button onClick={() => setFilterModal({ open: false, streamIdx: null, filterIdx: null })} className="btn btn-secondary">{t('common.cancel')}</button>
                            <button onClick={saveFilter} disabled={!filterCanSave} className="btn btn-primary">
                                {filterModal.filterIdx !== null ? t('common.save') : t('common.add')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Click Log — the shared modal, also opened from the Campaigns list */}
            {clickLogRequest && activeCampaignId && (
                <ClickLogModal
                    campaignId={activeCampaignId}
                    campaignName={formData.name}
                    initialRoute={clickLogRequest.route}
                    initialHours={clickLogRequest.hours}
                    initialStreamId={clickLogRequest.streamId}
                    initialFrom={clickLogRequest.from}
                    initialTo={clickLogRequest.to}
                    onClose={() => setClickLogRequest(null)}
                />
            )}

            {/* Add Cost Connection Modal */}
            {showAddCostConnModal && (
                <div className="modal-overlay">
                    <div className="modal-content max-w-md w-full rounded-2xl shadow-2xl p-6" style={{ backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-border)' }}>
                        <div className="flex items-center justify-between pb-3 mb-4" style={{ borderBottom: '1px solid var(--color-border)' }}>
                            <h3 className="text-base font-bold" style={{ color: 'var(--color-text-primary)' }}>
                                {t('streamRefine.addCostConnection', 'Add Cost Connection')}
                            </h3>
                            <button onClick={() => setShowAddCostConnModal(false)} className="btn-icon">
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <form onSubmit={handleSaveCostConnection} className="space-y-4">
                            <div>
                                <label className="form-label text-xs">{t('editor.trafficSource', 'Platform / Engine')}</label>
                                <select
                                    value={costConnForm.engine}
                                    onChange={e => setCostConnForm({ ...costConnForm, engine: e.target.value })}
                                    className="form-select text-xs py-2 rounded-xl"
                                >
                                    <option value="facebook">Facebook Ads (Graph API / Marketing API)</option>
                                    <option value="google_ads">Google Ads</option>
                                    <option value="tiktok">TikTok Ads</option>
                                </select>
                            </div>

                            <div>
                                <label className="form-label text-xs">{t('editor.name', 'Connection Name')}</label>
                                <input
                                    type="text"
                                    required
                                    value={costConnForm.name}
                                    onChange={e => setCostConnForm({ ...costConnForm, name: e.target.value })}
                                    placeholder="e.g. FB Ad Account Main"
                                    className="form-input text-xs py-2 rounded-xl"
                                />
                            </div>

                            <div>
                                <label className="form-label text-xs">Ad Account ID</label>
                                <input
                                    type="text"
                                    required
                                    value={costConnForm.account_id}
                                    onChange={e => setCostConnForm({ ...costConnForm, account_id: e.target.value })}
                                    placeholder="act_1234567890"
                                    className="form-input text-xs font-mono py-2 rounded-xl"
                                />
                            </div>

                            <div>
                                <label className="form-label text-xs">Access Token</label>
                                <input
                                    type="password"
                                    required
                                    value={costConnForm.access_token}
                                    onChange={e => setCostConnForm({ ...costConnForm, access_token: e.target.value })}
                                    placeholder="EAA..."
                                    className="form-input text-xs font-mono py-2 rounded-xl"
                                />
                            </div>

                            <div>
                                <ProxyInput
                                    label={t('pixels.proxy')}
                                    value={costConnForm.proxy_url}
                                    onChange={(val) => setCostConnForm({ ...costConnForm, proxy_url: val })}
                                />
                            </div>

                            <div className="flex justify-end gap-2 pt-3" style={{ borderTop: '1px solid var(--color-border)' }}>
                                <button
                                    type="button"
                                    onClick={() => setShowAddCostConnModal(false)}
                                    className="btn btn-ghost text-xs py-1.5 px-3 rounded-xl"
                                >
                                    {t('common.cancel')}
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingCostConn}
                                    className="btn btn-primary text-xs py-1.5 px-4 rounded-xl font-semibold"
                                >
                                    {savingCostConn ? t('common.saving') : t('common.save')}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Clear Stats Modal */}
            {showClearModal && (
                <div className="modal-overlay">
                    <div className="modal-content">
                        <div className="flex items-center gap-3" style={{ color: 'var(--color-danger)' }}>
                            <AlertCircle className="w-8 h-8" />
                            <div>
                                <h3 className="modal-title" style={{ color: 'var(--color-text-primary)' }}>{t('common.clearStats')}</h3>
                                <p className="text-sm" style={{ color: 'var(--color-text-secondary)' }}>{t('campaigns.clearStatsWarning')}</p>
                            </div>
                        </div>
                        <div className="modal-footer">
                            <button onClick={() => setShowClearModal(false)} className="btn btn-secondary">{t('common.cancel')}</button>
                            <button onClick={clearStats} className="btn btn-danger">{t('common.clear')}</button>
                        </div>
                    </div>
                </div>
            )}

            {showReports && activeCampaignId && (
                <CampaignReports
                    campaignId={activeCampaignId}
                    campaignName={formData.name}
                    onClose={() => setShowReports(false)}
                />
            )}

            {showConversionsLog && activeCampaignId && (
                <ConversionsLogModal
                    campaignId={activeCampaignId}
                    campaignName={formData.name}
                    onClose={() => setShowConversionsLog(false)}
                />
            )}

            {/* Traffic Simulation Modal */}
            {showTrafficSimModal && (
                <div className="modal-overlay">
                    <div className="modal-content" style={{ maxWidth: '600px' }}>
                        <div className="flex items-center justify-between mb-4">
                            <h3 className="modal-title">{t('editor.trafficSimulation')}</h3>
                            <button onClick={() => setShowTrafficSimModal(false)} className="btn btn-ghost btn-icon">
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <div className="space-y-4">
                            <div>
                                <label className="form-label">{t('editor.ipAddress')}</label>
                                <input
                                    type="text"
                                    value={trafficSimForm.ip}
                                    onChange={(e) => setTrafficSimForm({ ...trafficSimForm, ip: e.target.value })}
                                    className="form-input"
                                    placeholder="127.0.0.1"
                                />
                            </div>
                            <div>
                                <label className="form-label">{t('editor.userAgent')}</label>
                                <input
                                    type="text"
                                    value={trafficSimForm.user_agent}
                                    onChange={(e) => setTrafficSimForm({ ...trafficSimForm, user_agent: e.target.value })}
                                    className="form-input"
                                />
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div>
                                    <label className="form-label">{t('editor.trafficAsn')}</label>
                                    <input
                                        type="text"
                                        value={trafficSimForm.asn}
                                        onChange={(e) => setTrafficSimForm({ ...trafficSimForm, asn: e.target.value })}
                                        className="form-input"
                                        placeholder="AS7922"
                                    />
                                </div>
                                <div>
                                    <label className="form-label">{t('editor.trafficIsp')}</label>
                                    <input
                                        type="text"
                                        value={trafficSimForm.isp}
                                        onChange={(e) => setTrafficSimForm({ ...trafficSimForm, isp: e.target.value })}
                                        className="form-input"
                                        placeholder="Comcast Cable Communications"
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div>
                                    <label className="form-label">{t('editor.country')}</label>
                                    <select
                                        value={trafficSimForm.country}
                                        onChange={(e) => setTrafficSimForm({ ...trafficSimForm, country: e.target.value })}
                                        className="form-select"
                                    >
                                        <option value="US">US</option>
                                        <option value="RU">RU</option>
                                        <option value="DE">DE</option>
                                        <option value="GB">GB</option>
                                        <option value="FR">FR</option>
                                        <option value="CA">CA</option>
                                        <option value="AU">AU</option>
                                        <option value="BR">BR</option>
                                        <option value="IN">IN</option>
                                        <option value="CN">CN</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="form-label">{t('editor.deviceType')}</label>
                                    <select
                                        value={trafficSimForm.device_type}
                                        onChange={(e) => setTrafficSimForm({ ...trafficSimForm, device_type: e.target.value })}
                                        className="form-select"
                                    >
                                        <option value="desktop">{t('streams.desktop')}</option>
                                        <option value="mobile">{t('streams.mobile')}</option>
                                        <option value="tablet">{t('streams.tablet')}</option>
                                    </select>
                                </div>
                            </div>
                            <div>
                                <label className="form-label">{t('editor.language')}</label>
                                <select
                                    value={trafficSimForm.language}
                                    onChange={(e) => setTrafficSimForm({ ...trafficSimForm, language: e.target.value })}
                                    className="form-select"
                                >
                                    <option value="en">en</option>
                                    <option value="ru">ru</option>
                                    <option value="de">de</option>
                                    <option value="fr">fr</option>
                                    <option value="es">es</option>
                                    <option value="pt">pt</option>
                                    <option value="zh">zh</option>
                                </select>
                            </div>
                            <div>
                                <label className="form-label">{t('simulation.urlParams')}</label>
                                <input
                                    type="text"
                                    value={trafficSimForm.url_params}
                                    onChange={(e) => setTrafficSimForm({ ...trafficSimForm, url_params: e.target.value })}
                                    className="form-input font-mono"
                                    placeholder="xxx=__PLACEMENT__&sub_id_1=abc"
                                    data-sim-url-params
                                />
                                <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>{t('simulation.urlParamsHint')}</p>
                            </div>
                            <div>
                                <label className="form-label">{t('simulation.referer')}</label>
                                <input
                                    type="text"
                                    value={trafficSimForm.referer}
                                    onChange={(e) => setTrafficSimForm({ ...trafficSimForm, referer: e.target.value })}
                                    className="form-input font-mono"
                                    placeholder="https://target.my.com/"
                                    data-sim-referer
                                />
                                <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>{t('simulation.refererHint')}</p>
                            </div>
                            <div className="flex flex-wrap gap-4">
                                <label className="form-checkbox-label">
                                    <input
                                        type="checkbox"
                                        checked={trafficSimForm.js_executed}
                                        onChange={(e) => setTrafficSimForm({ ...trafficSimForm, js_executed: e.target.checked })}
                                    />
                                    {t('editor.jsExecuted')}
                                </label>
                                <label className="form-checkbox-label">
                                    <input
                                        type="checkbox"
                                        checked={trafficSimForm.webdriver}
                                        onChange={(e) => setTrafficSimForm({ ...trafficSimForm, webdriver: e.target.checked })}
                                    />
                                    {t('simulation.webdriverFlag')}
                                </label>
                            </div>
                        </div>

                        {trafficSimResult && (
                            <div className="mt-4 p-4 rounded" style={{
                                background: trafficSimResult.status === 'success' ? 'var(--color-success-bg)' : 'var(--color-danger-bg)',
                                color: trafficSimResult.status === 'success' ? 'var(--color-success)' : 'var(--color-danger)'
                            }}>
                                <div className="font-semibold mb-2">
                                    {trafficSimResult.status === 'success' ? `✓ ${t('common.success')}` : `✗ ${t('common.error')}`}
                                </div>
                                {trafficSimResult.message && <div>{trafficSimResult.message}</div>}
                                {trafficSimResult.trace && (
                                    <div className="mt-2 text-xs" style={{ whiteSpace: 'pre-wrap', opacity: 0.8 }}>
                                        {typeof trafficSimResult.trace === 'string'
                                            ? trafficSimResult.trace
                                            : JSON.stringify(trafficSimResult.trace, null, 2)}
                                    </div>
                                )}
                                {trafficSimResult.data && (
                                    <div className="mt-2 text-xs" style={{ whiteSpace: 'pre-wrap', opacity: 0.8 }}>
                                        {JSON.stringify(trafficSimResult.data, null, 2)}
                                    </div>
                                )}
                            </div>
                        )}

                        <div className="modal-footer">
                            <button onClick={() => setShowTrafficSimModal(false)} className="btn btn-secondary">
                                {t('common.cancel')}
                            </button>
                            <button
                                onClick={runTrafficSimulation}
                                disabled={trafficSimLoading}
                                className="btn btn-primary"
                            >
                                {trafficSimLoading ? (
                                    <span className="flex items-center gap-2">
                                        <span className="animate-spin">⟳</span> {t('common.loading')}...
                                    </span>
                                ) : (
                                    <span className="flex items-center gap-2">
                                        <Play size={16} /> {t('editor.runSimulation')}
                                    </span>
                                )}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* Landings render the one landing form there is. The stream used to
                carry its own copy of this markup, which is exactly why the two
                drifted: an archive picker in one, none in the other, and every
                fix written twice. */}
            {quickCreate && quickCreate.kind === 'landings' && (
                <LandingEditor
                    landingId={quickCreate.editingId || null}
                    onSaved={attachLandingToStream}
                    onClose={() => setQuickCreate(null)}
                />
            )}

            {/* Offers render the shared OfferEditor now. It used to be a
                stripped-down name+URL form; the split button's "Create Offer"
                and the row edit button both land here, and a newly created
                offer wires itself into the stream via onCreated. */}
            {quickCreate && quickCreate.kind === 'offers' && (
                <OfferEditor
                    offerId={quickCreate.editingId || null}
                    onCreated={attachOfferToStream}
                    onClose={() => setQuickCreate(null)}
                />
            )}

            {/* Keitaro-style entity picker opened by a stream's "Add ..." button,
                and by the Safe Page selects (single pick → safe_landing_id / safe_offer_id) */}
            {pickerState.open && (
                <EntitySelectorModal
                    type={pickerState.type}
                    items={pickerState.safeField === 'safe_offer_id'
                        ? localOffers
                        : (pickerState.type === 'landings' ? allLandings : allOffers)}
                    existingIds={pickerState.safeField
                        ? []
                        : (formData.streams[pickerState.streamIdx]?.schema_custom?.[pickerState.type] || [])
                            .map(x => parseInt(x.id, 10))
                            .filter(Boolean)}
                    singleSelect={!!pickerState.safeField}
                    title={pickerState.safeField === 'safe_landing_id'
                        ? t('picker.safeLandingsTitle', 'Select a Safe Landing')
                        : pickerState.safeField === 'safe_offer_id'
                            ? t('picker.safeOffersTitle', 'Select a Safe Offer')
                            : undefined}
                    onClose={() => setPickerState({ open: false, streamIdx: null, type: null, safeField: null })}
                    onAdd={(ids) => {
                        if (pickerState.safeField) {
                            const i = pickerState.streamIdx;
                            const s = [...formData.streams];
                            if (s[i]) {
                                const scNext = { ...(s[i].schema_custom || {}) };
                                scNext[pickerState.safeField] = parseInt(ids[0], 10) || null;
                                scNext.safe_mode = pickerState.safeField === 'safe_offer_id' ? 'offer' : 'landing';
                                s[i] = { ...s[i], schema_custom: scNext };
                                setFormData({ ...formData, streams: s });
                            }
                        } else {
                            addEntitiesToStream(pickerState.streamIdx, pickerState.type, ids);
                        }
                        setPickerState({ open: false, streamIdx: null, type: null, safeField: null });
                    }}
                />
            )}

            {/* Groups quick-create from the "+" next to the group select */}
            {showGroupsModal && (
                <GroupsModal
                    type="campaign"
                    onClose={() => {
                        setShowGroupsModal(false);
                        invalidateCache('campaign_groups');
                    }}
                    onGroupCreated={(g) => {
                        if (!g || !g.id) return;
                        setGroups(prev => prev.some(x => x.id == g.id) ? prev : [...prev, g]);
                        setFormData(prev => ({ ...prev, group_id: String(g.id) }));
                    }}
                />
            )}

            {/* Traffic source quick-create from the "+" next to the source select */}
            {showSourceEditor && (
                <TrafficSourceEditor
                    onClose={() => setShowSourceEditor(false)}
                    onSave={handleSourceCreated}
                />
            )}

            {/* Offer to record what this save changed in the change log. */}
            {changeSuggestion && (
                <div className="fixed bottom-24 right-4 z-[1400] w-[min(420px,calc(100vw-2rem))] card p-4 shadow-2xl" role="dialog" aria-live="polite">
                    <div className="text-sm font-semibold mb-1">{t('campaignChanges.suggestTitle', 'Record these changes in the log?')}</div>
                    <p className="text-[11px] mb-2" style={{ color: 'var(--color-text-muted)' }}>
                        {t('campaignChanges.suggestHint', 'They will show on the charts, with the numbers before and after.')}
                    </p>
                    <ul className="space-y-1 max-h-48 overflow-auto mb-3">
                        {changeSuggestion.items.map((it, i) => (
                            <li key={i}>
                                <label className="flex items-start gap-2 text-xs leading-4 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        className="!w-3.5 !h-3.5 shrink-0 m-0 mt-px"
                                        checked={it.on}
                                        onChange={(e) => setChangeSuggestion(cs => ({ ...cs, items: cs.items.map((x, j) => j === i ? { ...x, on: e.target.checked } : x) }))}
                                    />
                                    <span className="break-words">{it.title}</span>
                                </label>
                            </li>
                        ))}
                    </ul>
                    <div className="flex justify-end gap-2">
                        <button type="button" className="btn btn-secondary text-xs py-1.5 px-3" onClick={() => setChangeSuggestion(null)}>
                            {t('campaignChanges.suggestNo', 'No, thanks')}
                        </button>
                        <button
                            type="button"
                            className="btn btn-primary text-xs py-1.5 px-3"
                            disabled={!changeSuggestion.items.some(x => x.on)}
                            onClick={async () => {
                                const cs = changeSuggestion;
                                setChangeSuggestion(null);
                                for (const it of cs.items.filter(x => x.on)) {
                                    // One by one, in order: entries keep the save's sequence.
                                    await saveChange({ entity_type: 'campaign', entity_id: cs.campaignId, category: it.category, title: it.title, stream_id: it.stream_id || null, payload: it.payload || null, source: 'editor' }).catch(() => null);
                                }
                                setChangeLogTick(x => x + 1);
                            }}
                        >
                            {t('campaignChanges.suggestYes', 'Record')}
                        </button>
                    </div>
                </div>
            )}

            {/* Unsaved-changes guard, themed — see requestClose / onPopState. */}
            <Dialog
                open={guardOpen}
                tone="confirm"
                message={t('editor.unsavedChanges')}
                confirmLabel={t('editor.unsavedLeave')}
                cancelLabel={t('editor.unsavedStay')}
                onConfirm={leaveEditor}
                onClose={stayInEditor}
            />
        </>
    );
};

export default CampaignEditor;
