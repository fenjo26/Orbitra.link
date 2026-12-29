import React, { useState, useEffect } from 'react';
import { X } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { getTimezone } from '../utils/useTimezone';
import { cachedGet, invalidateCache } from '../utils/apiCache';
import ClickDetailsModal from './ClickDetailsModal';
import { OsIcon, BrowserIcon } from './PlatformIcons';
import ClickDirection from './ClickDirection';
import { formatDateTime } from '../utils/timeFormat';

/**
 * Click Log overlay for a single campaign.
 *
 * Lifted out of CampaignEditor so the Campaigns list can open the very same
 * screen from its row actions — a user who clicks "Click log" in the table
 * should land on the panel they already know from the editor, pre-filtered,
 * not on a second look-alike. The campaign name rides in the header so it is
 * obvious whose clicks these are when the modal is opened from a list of many.
 *
 * Filtering is entirely server-side: api.php's `campaign_logs` action takes
 * campaign_id (plus route/hours/stream_id) and returns only that campaign's
 * rows, so there is no client-side narrowing to get wrong here.
 */
const ClickLogModal = ({
    campaignId,
    campaignName,
    initialRoute = 'all',
    initialHours = 0,
    initialStreamId = 0,
    // An explicit YYYY-MM-DD range. When set it replaces `hours`, so a caller
    // that shows its own window (the cloak diagnostics strip) can hand the log
    // exactly the period its counts were computed over.
    initialFrom = '',
    initialTo = '',
    onClose,
}) => {
    const { t } = useLanguage();
    const [route, setRoute] = useState(initialRoute); // 'all' | 'safe' | 'money'
    const hours = initialHours;     // 0 = no window
    const streamId = initialStreamId; // 0 = all streams
    const dateFrom = initialFrom;
    const dateTo = initialTo;
    const [logs, setLogs] = useState([]);
    const [loading, setLoading] = useState(false);
    const [selectedClickId, setSelectedClickId] = useState(null);

    // route segments the log by is_safe_page, hours narrows it to a recent
    // window (the cloak diagnostics panel links here with its own 24h window).
    // The cache is dropped first so re-opening always reflects traffic that
    // just arrived.
    const fetchLogs = async (nextRoute = route) => {
        if (!campaignId) return;
        setLoading(true);
        try {
            const params = { campaign_id: campaignId, limit: 100, timezone: getTimezone() };
            if (nextRoute && nextRoute !== 'all') params.route = nextRoute;
            if (dateFrom && dateTo) {
                params.date_from = dateFrom;
                params.date_to = dateTo;
            } else if (hours > 0) {
                params.hours = hours;
            }
            if (streamId > 0) params.stream_id = streamId;
            invalidateCache('campaign_logs');
            const { data } = await cachedGet('campaign_logs', params, 0);
            setLogs(data.status === 'success' ? data.data : []);
        } catch (e) {
            console.error('Error fetching logs:', e);
            setLogs([]);
        } finally {
            setLoading(false);
        }
    };

    // One fetch per campaign the modal is opened for. The modal is mounted
    // only while open, so this doubles as the on-open refresh.
    useEffect(() => {
        fetchLogs(initialRoute);
        setRoute(initialRoute);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [campaignId, initialRoute, initialHours, initialStreamId]);

    return (
        <>
            <div className="modal-overlay">
                <div className="modal-content" style={{ maxWidth: '960px' }}>
                    <div className="modal-header">
                        <div className="min-w-0">
                            <h3 className="modal-title">{t('campaignEditor.clickLogTitle')}</h3>
                            {campaignName && (
                                <div className="text-xs truncate mt-0.5" style={{ color: 'var(--color-text-muted)' }} title={campaignName}>
                                    {campaignName}
                                </div>
                            )}
                        </div>
                        <button onClick={onClose} className="action-btn">
                            <X className="w-5 h-5" />
                        </button>
                    </div>

                    {/* SAFE / MONEY / ALL segmented filter, driven by is_safe_page */}
                    <div className="flex items-center gap-1 p-1 rounded-lg" style={{ backgroundColor: 'var(--color-bg-soft)' }}>
                        {[
                            ['all', t('campaignEditor.clickLogFilterAll', 'ALL')],
                            ['safe', t('campaignEditor.clickLogFilterSafe', 'SAFE')],
                            ['money', t('campaignEditor.clickLogFilterMoney', 'MONEY')]
                        ].map(([value, label]) => (
                            <button
                                key={value}
                                onClick={() => { setRoute(value); fetchLogs(value); }}
                                className={`flex-1 px-3 py-2 rounded-md text-xs font-semibold tracking-wide transition-colors ${route === value
                                    ? 'bg-[var(--color-bg)] shadow-sm'
                                    : 'hover:text-[var(--color-text-primary)]'
                                    }`}
                                style={{ color: route === value ? 'var(--color-primary)' : 'var(--color-text-secondary)' }}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                    {dateFrom && dateTo ? (
                        <div className="text-[11px] mt-2" style={{ color: 'var(--color-text-muted)' }}>
                            {dateFrom === dateTo ? dateFrom : `${dateFrom} — ${dateTo}`}
                        </div>
                    ) : hours > 0 ? (
                        <div className="text-[11px] mt-2" style={{ color: 'var(--color-text-muted)' }}>
                            {t('campaignEditor.clickLogLast24h', 'Last 24 hours')}
                        </div>
                    ) : null}

                    <div className="overflow-y-auto mt-2" style={{ maxHeight: '58vh' }}>
                        {loading ? (
                            <div className="text-center py-10" style={{ color: 'var(--color-text-muted)' }}>{t('common.loading', 'Loading...')}</div>
                        ) : logs.length === 0 ? (
                            <div className="text-center py-10" style={{ color: 'var(--color-text-muted)' }}>{t('campaignEditor.clickLogNoClicks')}</div>
                        ) : (
                            <div className="space-y-3">
                                {logs.map((log) => {
                                    // Reasons arrive as comma-separated `code:evidence`
                                    // strings; split on the FIRST ':' only so evidence
                                    // containing colons (IPv6 CIDR) survives intact.
                                    const reasons = (log.cloak_reasons || '').split(',').map(s => s.trim()).filter(Boolean);
                                    // Only a cloak stream actually judged this click. The old
                                    // row painted "Money" + "Verdict: —" on every click because
                                    // it keyed on is_safe_page, which is 0 on all of them.
                                    const judged = Boolean(log.cloak_verdict) || reasons.length > 0;
                                    const ua = log.ua || {};
                                    const streamLabel = [log.stream_name, log.stream_type ? `(${log.stream_type})` : ''].filter(Boolean).join(' ');
                                    return (
                                        <div
                                            key={log.id}
                                            onClick={() => setSelectedClickId(log.id)}
                                            className="rounded-xl p-3 transition-colors hover:border-[var(--color-primary)]"
                                            style={{ border: '1px solid var(--color-border)', cursor: 'pointer' }}
                                            title={t('campaignEditor.clickLogOpenDetails', 'Open click details')}
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
                                                <div className="flex items-center gap-2 flex-wrap">
                                                    <span
                                                        className="text-[11px] font-mono"
                                                        style={{ color: 'var(--color-text-muted)' }}
                                                        title={log.created_at_utc ? `UTC: ${log.created_at_utc}` : undefined}
                                                    >
                                                        {formatDateTime(log.created_at)}
                                                    </span>
                                                    {log.is_safe_page === 1 && (
                                                        <span className="status-badge status-inactive text-[11px]">{t('logs.routeSafe')}</span>
                                                    )}
                                                    {streamLabel && (
                                                        <span className="text-[10px] px-1.5 py-0.5 rounded font-mono" style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-secondary)', border: '1px solid var(--color-border)' }}>
                                                            {streamLabel}
                                                        </span>
                                                    )}
                                                    {judged && log.cloak_verdict && (
                                                        <span className="text-[11px]" style={{ color: 'var(--color-text-secondary)' }}>
                                                            {t('campaignEditor.clickLogVerdict')}: <b style={{ color: 'var(--color-text-primary)' }}>{log.cloak_verdict}</b>
                                                        </span>
                                                    )}
                                                </div>
                                                <span className="text-[11px] font-mono" style={{ color: 'var(--color-text-muted)' }}>#{log.id}</span>
                                            </div>

                                            {/* Device line: OS / browser logos (version on hover), bot or
                                                in-app name, IP and the domain the click arrived on. */}
                                            <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px]" style={{ color: 'var(--color-text-secondary)' }}>
                                                <OsIcon ua={log.ua} fallbackOs={log.os} unknownLabel="" />
                                                <BrowserIcon ua={log.ua} fallbackBrowser={log.browser} unknownLabel="" />
                                                {ua.bot && <b style={{ color: 'var(--color-text-primary)' }}>{ua.bot}</b>}
                                                {ua.in_app && <span>{ua.in_app}</span>}
                                                {log.ip && <span className="font-mono">{log.ip}</span>}
                                                {log.domain && <span className="font-mono truncate" title={log.domain} style={{ color: 'var(--color-text-muted)' }}>{log.domain}</span>}
                                            </div>

                                            {/* Where the visitor really went (offer URL with the
                                                network's sub1, or the stream action). */}
                                            <div className="mt-1 text-[11px] min-w-0" style={{ color: 'var(--color-text-secondary)' }}>
                                                <span style={{ color: 'var(--color-text-muted)' }}>{t('logs.colDirection')}: </span>
                                                <ClickDirection destination={log.destination} />
                                            </div>

                                            {/* Reason chips: the code plus the evidence that matched, visible inline */}
                                            {reasons.length > 0 && (
                                                <div className="flex flex-wrap gap-1 mt-2">
                                                    {reasons.map((reason, idx) => {
                                                        const colon = reason.indexOf(':');
                                                        const code = colon === -1 ? reason : reason.slice(0, colon);
                                                        const evidence = colon === -1 ? '' : reason.slice(colon + 1);
                                                        return (
                                                            <span
                                                                key={idx}
                                                                className="text-[10px] px-1.5 py-0.5 rounded font-mono inline-flex items-center gap-1"
                                                                style={{
                                                                    backgroundColor: 'var(--color-bg-soft)',
                                                                    color: 'var(--color-text-secondary)',
                                                                    border: '1px solid var(--color-border)'
                                                                }}
                                                                title={t(`cloakReasons.${code}`, '') || code}
                                                            >
                                                                {code}
                                                                {evidence && (
                                                                    <b style={{ color: 'var(--color-primary)', fontWeight: 600 }}>{evidence}</b>
                                                                )}
                                                            </span>
                                                        );
                                                    })}
                                                </div>
                                            )}

                                            {/* ISP / ASN / proxy type */}
                                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2 mt-2 text-[11px]" style={{ color: 'var(--color-text-primary)' }}>
                                                <div className="truncate" title={log.isp || ''}>
                                                    <span style={{ color: 'var(--color-text-muted)' }}>{t('campaignEditor.clickLogIsp')}: </span>{log.isp || '—'}
                                                </div>
                                                <div className="truncate font-mono" title={log.asn || ''}>
                                                    <span style={{ color: 'var(--color-text-muted)' }}>{t('campaignEditor.clickLogAsn')}: </span>{log.asn || '—'}
                                                </div>
                                                <div className="truncate font-mono" title={log.proxy_type || ''}>
                                                    <span style={{ color: 'var(--color-text-muted)' }}>{t('campaignEditor.clickLogProxyType')}: </span>{log.proxy_type || '—'}
                                                </div>
                                            </div>

                                            {/* Full User-Agent */}
                                            <div className="mt-2 text-[11px] font-mono break-all" style={{ color: 'var(--color-text-secondary)' }}>
                                                <span style={{ color: 'var(--color-text-muted)' }}>{t('campaignEditor.clickLogUserAgent')}: </span>{log.user_agent || '—'}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* Click Log → single-click detail modal */}
            {selectedClickId && (
                <ClickDetailsModal
                    clickId={selectedClickId}
                    onClose={() => setSelectedClickId(null)}
                />
            )}
        </>
    );
};

export default ClickLogModal;
