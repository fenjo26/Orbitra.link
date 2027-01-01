import React from 'react';
import { UserCog, Palette, Map, Link, Settings as SettingsIcon, Plug, Server, FileStack, Archive, Upload, Trash2, Database, ArrowRightLeft, RefreshCw, AlertCircle, HardDrive, MessageSquare, Sparkles } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';

import { hourCycleOptions } from '../utils/timeFormat';
import { adminSectionLoaders } from '../utils/sectionLoaders';
import { lazySection } from '../utils/menuPrefetch';
import PageChunkSpinner from './common/PageChunkSpinner';

const API_URL = '/api.php';

// Each section is its own chunk: opening System status must not download the
// integrations page, which is as big as all the others together.
const UsersPage = lazySection(adminSectionLoaders.admin_users);
const BrandingPage = lazySection(adminSectionLoaders.admin_branding);
const GeoProfilesPage = lazySection(adminSectionLoaders.admin_geo_profiles);
const Settings = lazySection(adminSectionLoaders.admin_settings);
const IntegrationsPage = lazySection(adminSectionLoaders.admin_integrations);
const LogsPage = lazySection(adminSectionLoaders.admin_logs);
const ArchivePage = lazySection(adminSectionLoaders.admin_archive);
const GeoDBPage = lazySection(adminSectionLoaders.admin_geo_dbs);
const McpPage = lazySection(adminSectionLoaders.admin_mcp);
const MigrationsPage = lazySection(adminSectionLoaders.admin_migrations);
const UpdatePage = lazySection(adminSectionLoaders.admin_update);
const AggregatorPage = lazySection(adminSectionLoaders.admin_aggregator);
const FeedbackPage = lazySection(adminSectionLoaders.admin_feedback);

const StatusContent = () => {
    const { t } = useLanguage();
    const [statusData, setStatusData] = React.useState(null);
    const [loading, setLoading] = React.useState(true);

    React.useEffect(() => {
        fetch(`${API_URL}?action=system_status`)
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    setStatusData(data.data);
                }
                setLoading(false);
            })
            .catch(() => setLoading(false));
    }, []);

    const formatBytes = (bytes, decimals = 2) => {
        if (!+bytes) return '0 Bytes';
        const k = 1024;
        const dm = decimals < 0 ? 0 : decimals;
        const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return `${parseFloat((bytes / Math.pow(k, i)).toFixed(dm))} ${sizes[i]}`;
    };

    const getProgressColor = (percent) => {
        if (percent > 90) return 'bg-red-500';
        if (percent > 75) return 'bg-yellow-500';
        return 'bg-green-500';
    };

    const getStatusIcon = (score) => {
        if (score >= 80) return { icon: '🟢', text: t('admin.systemNormal') };
        if (score >= 50) return { icon: '🟡', text: t('admin.attention') };
        return { icon: '🔴', text: t('admin.critical') };
    };

    if (loading) return <div className="page-card text-[var(--color-text-muted)]">{t('admin.detectingSystem')}</div>;
    if (!statusData) return <div className="page-card alert alert-danger">{t('admin.errorGettingStatus')}</div>;

    const statusInfo = getStatusIcon(statusData.capacity_score || 100);

    return (
        <div className="space-y-4">
            {/* Status Overview */}
            <div className="page-card">
                <div className="flex items-center justify-between mb-4">
                    <div className="flex items-center gap-2">
                        <Server size={18} className="text-[var(--color-primary)]" />
                        <h3 className="page-title m-0">{t('admin.systemStatus')}</h3>
                    </div>
                    <div className="flex items-center gap-2 text-sm">
                        <span className="text-lg">{statusInfo.icon}</span>
                        <span className="font-medium">{statusInfo.text}</span>
                        <span className="text-[var(--color-text-muted)]">({statusData.capacity_score || 100}%)</span>
                    </div>
                </div>

                {/* Warnings */}
                {statusData.warnings && statusData.warnings.length > 0 && (
                    <div className="mb-4 space-y-2">
                        {statusData.warnings.map((w, idx) => (
                            <div key={idx} className={`alert ${w.level === 'critical' ? 'alert-danger' : 'alert-warning'} flex items-start gap-2`}>
                                <span>{w.level === 'critical' ? '🔴' : '🟡'}</span>
                                <span style={{ minWidth: 0, flex: 1 }}>
                                    {w.messageKey ? t(`admin.${w.messageKey}`, w.params || {}) : w.message}
                                    {/* "Background tasks not configured" travels with the
                                        same SSH command the server-setup banner shows,
                                        plus what the server said about its own cron */}
                                    {w.detail && (
                                        <span style={{ display: 'block', marginTop: '4px', fontSize: '12px', color: 'var(--color-text-muted)' }}>
                                            {w.detail}
                                        </span>
                                    )}
                                    {w.command && (
                                        <code style={{
                                            display: 'block', marginTop: '6px', padding: '6px 8px', borderRadius: '6px',
                                            fontSize: '12px', background: 'var(--color-bg-card)',
                                            border: '1px solid var(--color-border)', color: 'var(--color-text-primary)',
                                            overflowX: 'auto', whiteSpace: 'nowrap', userSelect: 'all'
                                        }}>{w.command}</code>
                                    )}
                                </span>
                            </div>
                        ))}
                    </div>
                )}

                {/* Resource Bars */}
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                    {/* Disk Usage */}
                    <div className="p-3 rounded-lg bg-[var(--color-bg-soft)] border border-[var(--color-border)]">
                        <div className="flex justify-between items-center mb-2">
                            <span className="text-sm text-[var(--color-text-secondary)]">{t('admin.disk')}</span>
                            <span className="text-xs font-mono">{statusData.disk_used_percent}%</span>
                        </div>
                        <div className="w-full h-2 bg-[var(--color-border)] rounded-full overflow-hidden">
                            <div
                                className={`h-full transition-all ${getProgressColor(statusData.disk_used_percent)}`}
                                style={{ width: `${statusData.disk_used_percent}%` }}
                            />
                        </div>
                        <div className="text-xs text-[var(--color-text-muted)] mt-1">
                            {formatBytes(statusData.disk_free_bytes)} {t('admin.free')} {t('admin.of')} {formatBytes(statusData.disk_total_bytes)}
                        </div>
                    </div>

                    {/* Memory Usage */}
                    <div className="p-3 rounded-lg bg-[var(--color-bg-soft)] border border-[var(--color-border)]">
                        <div className="flex justify-between items-center mb-2">
                            <span className="text-sm text-[var(--color-text-secondary)]">{t('admin.ram')}</span>
                            {/* total 0 = the host hides /proc and blocks exec: say N/A
                                instead of a meaningless 0% bar */}
                            <span className="text-xs font-mono">{statusData.system_total_memory ? (statusData.system_memory_used_percent || 0) + '%' : 'N/A'}</span>
                        </div>
                        <div className="w-full h-2 bg-[var(--color-border)] rounded-full overflow-hidden">
                            <div
                                className={`h-full transition-all ${getProgressColor(statusData.system_memory_used_percent || 0)}`}
                                style={{ width: `${statusData.system_total_memory ? (statusData.system_memory_used_percent || 0) : 0}%` }}
                            />
                        </div>
                        <div className="text-xs text-[var(--color-text-muted)] mt-1">
                            {statusData.system_total_memory ? formatBytes(statusData.system_total_memory - statusData.system_free_memory) + ' ' + t('admin.of') + ' ' + formatBytes(statusData.system_total_memory) : 'N/A'}
                        </div>
                    </div>

                    {/* CPU Load */}
                    <div className="p-3 rounded-lg bg-[var(--color-bg-soft)] border border-[var(--color-border)]">
                        <div className="flex justify-between items-center mb-2">
                            <span className="text-sm text-[var(--color-text-secondary)]">{t('admin.cpuLoad')}</span>
                            <span className="text-xs font-mono">{statusData.cpu_load_per_core || statusData.cpu_load}</span>
                        </div>
                        <div className="w-full h-2 bg-[var(--color-border)] rounded-full overflow-hidden">
                            <div
                                className={`h-full transition-all ${getProgressColor(Math.min((statusData.cpu_load_per_core || statusData.cpu_load) * 50, 100))}`}
                                style={{ width: `${Math.min((statusData.cpu_load_per_core || statusData.cpu_load) * 50, 100)}%` }}
                            />
                        </div>
                        <div className="text-xs text-[var(--color-text-muted)] mt-1">
                            {statusData.cpu_cores} {t('admin.cores')} • LA: {statusData.cpu_load}, {statusData.cpu_load_5}, {statusData.cpu_load_15}
                        </div>
                    </div>
                </div>

                {/* Stats Grid */}
                <div className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
                    <div className="p-3 rounded-lg bg-[var(--color-bg-soft)] border border-[var(--color-border)] text-center">
                        <div className="text-2xl font-bold text-[var(--color-primary)]">{statusData.clicks?.toLocaleString('ru-RU') || 0}</div>
                        <div className="text-xs text-[var(--color-text-muted)]">{t('admin.clicks')}</div>
                    </div>
                    <div className="p-3 rounded-lg bg-[var(--color-bg-soft)] border border-[var(--color-border)] text-center">
                        <div className="text-2xl font-bold text-[var(--color-success)]">{statusData.conversions?.toLocaleString('ru-RU') || 0}</div>
                        <div className="text-xs text-[var(--color-text-muted)]">{t('admin.conversions')}</div>
                    </div>
                    <div className="p-3 rounded-lg bg-[var(--color-bg-soft)] border border-[var(--color-border)] text-center">
                        <div className="text-2xl font-bold text-[var(--color-text-primary)]">{formatBytes(statusData.db_size_bytes)}</div>
                        <div className="text-xs text-[var(--color-text-muted)]">{t('admin.dbSize')}</div>
                    </div>
                    <div className="p-3 rounded-lg bg-[var(--color-bg-soft)] border border-[var(--color-border)] text-center">
                        <div className="text-2xl font-bold text-[var(--color-text-primary)]">{statusData.version}</div>
                        <div className="text-xs text-[var(--color-text-muted)]">{t('admin.version')}</div>
                    </div>
                </div>
            </div>

            {/* Components */}
            <div className="page-card">
                <h4 className="text-sm font-semibold mb-4 flex items-center gap-2">
                    <HardDrive size={16} className="text-[var(--color-primary)]" />
                    {t('admin.systemComponents')}
                </h4>
                <div className="overflow-x-auto rounded-xl border border-[var(--color-border)]">
                    <table className="page-table">
                        <thead>
                            <tr>
                                <th>{t('admin.component')}</th>
                                <th>{t('admin.versionDetails')}</th>
                                <th className="text-right">{t('common.size')}</th>
                                <th className="text-right">{t('common.status')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {statusData.components && statusData.components.map((comp, idx) => (
                                <tr key={idx}>
                                    <td className="font-medium">{comp.name}</td>
                                    <td className="text-sm text-[var(--color-text-secondary)]">
                                        {comp.version && <span>v{comp.version}</span>}
                                        {comp.type && <span>{comp.type} {comp.version}</span>}
                                        {comp.journal_mode && <span>{comp.journal_mode} mode</span>}
                                        {comp.cron_details && <span className="text-xs">{comp.cron_details}</span>}
                                        {comp.wal_size_bytes !== undefined && (
                                            <span className="text-xs">
                                                {' '}WAL {formatBytes(comp.wal_size_bytes)}
                                                {comp.wal_disk_free_bytes !== undefined && comp.wal_disk_free_bytes !== null
                                                    ? ` · ${t('admin.walDiskFree')} ${formatBytes(comp.wal_disk_free_bytes)}`
                                                    : ''}
                                                {comp.wal_space_warned
                                                    ? ` · ⚠ ${t('admin.walSpaceWarned')}`
                                                    : ''}
                                                {comp.wal_quiet_pending
                                                    ? ` · ⏳ ${t('admin.walQuietPending')}`
                                                    : ''}
                                                {comp.wal_divert_active
                                                    // The text lives in the dashboard section, not admin: asking for
                                                    // admin.walDivertActive rendered the raw key in every language.
                                                    ? ` · ⚠ ${t('dashboard.walDivertActive', { count: comp.click_spool_queue ?? 0 })}`
                                                    : ''}
                                                {comp.wal_checkpoint_at
                                                    ? ` · ${t('admin.walCheckpoint')}: ${new Date(comp.wal_checkpoint_at * 1000).toLocaleTimeString(undefined, hourCycleOptions())}`
                                                    : ''}
                                                {comp.wal_restarts_ok !== undefined
                                                    ? ` · ${t('admin.walRestartsBg')} ${comp.wal_restarts_ok} · ${t('admin.walRestartsNat')} ${comp.wal_natural_restarts ?? 0}`
                                                    : ''}
                                            </span>
                                        )}
                                        {comp.stats_frozen_through !== undefined && (
                                            <span className="text-xs">
                                                {' '}{t('admin.statsFrozenThrough')}: {comp.stats_frozen_through}
                                                {comp.stats_freeze_pending_hours > 0
                                                    ? ` · ${t('admin.statsFreezeBacklog')} ${comp.stats_freeze_pending_hours}h`
                                                    : ''}
                                                {comp.hot_hours
                                                    ? ` · ${t('admin.fastReportsReady', { ready: comp.hot_hours.ready, total: comp.hot_hours.total, size: formatBytes(comp.hot_hours.size_bytes, 1) })}`
                                                    : ''}
                                                {comp.stats_freeze_rebuild_pending
                                                    ? ` · ⏳ ${t('admin.statsFreezeRebuild')}`
                                                    : ''}
                                                {comp.stats_freeze_heartbeat_at
                                                    ? ` · ${t('admin.statsFreezeLastTick')}: ${new Date(comp.stats_freeze_heartbeat_at * 1000).toLocaleTimeString(undefined, hourCycleOptions())}`
                                                    : ''}
                                            </span>
                                        )}
                                        {comp.updated && <span className="text-xs">({comp.updated})</span>}
                                    </td>
                                    <td className="text-right font-mono text-xs">
                                        {comp.memory_bytes > 0 ? formatBytes(comp.memory_bytes) :
                                            (comp.size_bytes ? formatBytes(comp.size_bytes) : '-')}
                                    </td>
                                    <td className="text-right">
                                        <span className={`inline-flex items-center ${comp.status === 'running' || comp.status === 'ok' ? 'status-active' : 'status-inactive'}`}>
                                            <span className={`w-2 h-2 rounded-full mr-2 shadow-sm ${comp.status === 'running' || comp.status === 'ok' ? 'bg-[var(--color-success)]' : 'bg-[var(--color-danger)]'}`}></span>
                                            {comp.status === 'running' || comp.status === 'ok' ? 'OK' : 'Error'}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            {/* PHP & Server Info */}
            <div className="page-card">
                <h4 className="text-sm font-semibold mb-4 flex items-center gap-2">
                    <Database size={16} className="text-[var(--color-primary)]" />
                    {t('admin.environment')}
                </h4>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                    <div className="space-y-2">
                        <div className="flex justify-between border-b border-[var(--color-border)] pb-2">
                            <span className="text-[var(--color-text-secondary)]">{t('admin.phpVersion')}</span>
                            <span className="font-medium">{statusData.php_version}</span>
                        </div>
                        <div className="flex justify-between border-b border-[var(--color-border)] pb-2">
                            <span className="text-[var(--color-text-secondary)]">{t('admin.phpSapi')}</span>
                            <span className="font-medium">{statusData.php_sapi}</span>
                        </div>
                        <div className="flex justify-between border-b border-[var(--color-border)] pb-2">
                            <span className="text-[var(--color-text-secondary)]">{t('admin.memoryLimit')}</span>
                            <span className="font-medium">{statusData.php_memory_limit}</span>
                        </div>
                        <div className="flex justify-between border-b border-[var(--color-border)] pb-2">
                            <span className="text-[var(--color-text-secondary)]">{t('admin.phpMemory')}</span>
                            <span className="font-medium">{formatBytes(statusData.php_memory_bytes)} / {formatBytes(statusData.php_memory_peak_bytes)} peak</span>
                        </div>
                    </div>
                    <div className="space-y-2">
                        <div className="flex justify-between border-b border-[var(--color-border)] pb-2">
                            <span className="text-[var(--color-text-secondary)]">{t('admin.webServer')}</span>
                            <span className="font-medium">{statusData.web_server} {statusData.web_server_version}</span>
                        </div>
                        <div className="flex justify-between border-b border-[var(--color-border)] pb-2">
                            <span className="text-[var(--color-text-secondary)]">{t('admin.serverSoftware')}</span>
                            <span className="font-medium text-xs truncate max-w-[200px]" title={statusData.server_software}>{statusData.server_software}</span>
                        </div>
                        <div className="flex justify-between border-b border-[var(--color-border)] pb-2">
                            <span className="text-[var(--color-text-secondary)]">{t('admin.cpuCores')}</span>
                            <span className="font-medium">{statusData.cpu_cores}</span>
                        </div>
                        <div className="flex justify-between border-b border-[var(--color-border)] pb-2">
                            <span className="text-[var(--color-text-secondary)]">{t('admin.extensions')}</span>
                            <span className="font-medium text-xs">
                                {statusData.php_extensions && Object.entries(statusData.php_extensions).filter(([, v]) => v).map(([k]) => k).join(', ')}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            {/* Recommendations */}
            {statusData.recommendations && statusData.recommendations.length > 0 && (
                <div className="page-card">
                    <h4 className="text-sm font-semibold mb-4 flex items-center gap-2">
                        💡 {t('admin.recommendations')}
                    </h4>
                    <div className="space-y-2">
                        {statusData.recommendations.map((r, idx) => (
                            <div key={idx} className="alert alert-info flex items-start gap-2">
                                <span>ℹ️</span>
                                <span>{r.messageKey ? t(`admin.${r.messageKey}`) : r.message}</span>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
};


const ImportContent = () => {
    const { t } = useLanguage();
    const [csvData, setCsvData] = React.useState('');
    const [loading, setLoading] = React.useState(false);
    const [message, setMessage] = React.useState('');
    const [errorMsg, setErrorMsg] = React.useState('');

    const handleImport = async () => {
        if (!csvData.trim()) {
            setErrorMsg(t('admin.enterImportData'));
            return;
        }
        setLoading(true);
        setMessage('');
        setErrorMsg('');

        try {
            const res = await fetch(`${API_URL}?action=import_conversions`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csv_data: csvData })
            });
            const data = await res.json();
            if (data.status === 'success') {
                setMessage(data.message);
                if (data.errors && data.errors.length > 0) {
                    setErrorMsg(t('admin.errorsInRows') + '\n' + data.errors.join('\n'));
                } else {
                    setCsvData('');
                }
            } else {
                setErrorMsg(data.message || t('admin.networkError'));
            }
        } catch (e) {
            setErrorMsg(t('admin.networkErrorSending') + ' ' + e.message);
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className="page-card">
            <div className="page-header" style={{ borderBottom: 'none', paddingBottom: 0, marginBottom: 0 }}>
                <h3 className="page-title m-0">{t('admin.importTitle')}</h3>
            </div>

            <div className="mt-6 alert alert-info">
                <p className="mb-2">{t('admin.importDesc')}</p>
                <p className="font-medium mt-3 mb-1">{t('admin.formatList')}</p>
                <code>subid,payout,tid,status</code>

                <ul className="list-disc pl-5 mt-2 space-y-1">
                    <li><strong>subid</strong>: {t('admin.subid')}</li>
                    <li><strong>payout (revenue)</strong>: {t('admin.payoutOrRevenue')}</li>
                    <li><strong>tid</strong>: {t('admin.tidOptional')}</li>
                    <li><strong>status</strong>: {t('admin.statusField')}</li>
                </ul>

                <p className="font-medium mt-3 mb-1">{t('admin.exampleWithoutTid')}</p>
                <pre className="bg-[var(--color-bg-soft)] p-2 rounded text-xs">19j4mhg1br4sa6nhc0,100,,lead{'\n'}19j4mhg1br4sa7m1u1,2.5,,sale</pre>

                <p className="font-medium mt-3 mb-1">{t('admin.exampleWithTid')}</p>
                <pre className="bg-[var(--color-bg-soft)] p-2 rounded text-xs">19j4mhg1br4sa6nhc0,100,1234567890,lead{'\n'}19j4mhg1br4sa7m1u1,2.5,0987654321,sale</pre>

                <p className="font-medium mt-3 mb-1 text-[var(--color-danger)]">{t('admin.warningTitle')}</p>
                <ul className="list-disc pl-5 mt-1">
                    <li>{t('admin.warningText')} <code>subid,0,tid,rejected</code>.</li>
                </ul>
            </div>

            <div className="mt-6">
                <label className="form-label">{t('admin.csvData')}</label>
                <textarea
                    className="form-input"
                    rows={8}
                    placeholder="19j4mhg1br4sa6nhc0,100,,lead"
                    value={csvData}
                    onChange={(e) => setCsvData(e.target.value)}
                    style={{ fontFamily: 'monospace', fontSize: '13px', lineHeight: '1.5', whiteSpace: 'pre' }}
                />
            </div>

            {message && (
                <div className="alert alert-success mt-4">
                    {message}
                </div>
            )}

            {errorMsg && (
                <div className="alert alert-danger mt-4 whitespace-pre-wrap text-sm">
                    {errorMsg}
                </div>
            )}

            <div className="mt-6 flex justify-end">
                <button
                    onClick={handleImport}
                    disabled={loading}
                    className="btn btn-primary"
                >
                    <Upload size={18} />
                    {loading ? t('admin.importing') : t('admin.importButton')}
                </button>
            </div>
        </div>
    );
};

const CleanupAllSection = () => {
    const { t } = useLanguage();
    const [days, setDays] = React.useState('30');
    const [busy, setBusy] = React.useState(null);
    const [message, setMessage] = React.useState('');
    const [errorMsg, setErrorMsg] = React.useState('');

    const periodLabels = {
        '30': t('admin.olderThan30'),
        '60': t('admin.olderThan60'),
        '90': t('admin.olderThan90'),
        '0': t('admin.allStatistics'),
    };
    const scopeConfirm = {
        clicks: 'admin.cleanupConfirmClicks',
        conversions: 'admin.cleanupConfirmConversions',
        all: 'admin.cleanupConfirmAll',
    };

    const runCleanup = async (scope) => {
        if (busy) return;
        const question = t(scopeConfirm[scope]).replace('{period}', periodLabels[days]);
        if (!window.confirm(question)) return;
        setBusy(scope);
        setMessage('');
        setErrorMsg('');
        try {
            const res = await fetch(`${API_URL}?action=cleanup_stats`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ scope, days: Number(days) }),
            });
            const data = await res.json();
            if (data.status !== 'success') {
                setErrorMsg(data.code === 'conversions_rebuild_pending'
                    ? t('admin.cleanupRebuildPending')
                    : (data.message || t('common.error')));
                return;
            }
            const r = data.data || {};
            setMessage(t('admin.cleanupDone')
                .replace('{clicks}', String(r.clicks ?? 0))
                .replace('{conversions}', String(r.conversions ?? 0)));
        } catch (e) {
            setErrorMsg(e?.message ? String(e.message) : t('admin.networkError'));
        } finally {
            setBusy(null);
        }
    };

    const buttonLabel = (scope, key) => (busy === scope ? t('admin.cleanupRunning') : t(key));

    return (
        <section className="mt-6">
            <h4 className="text-sm font-semibold mb-1">{t('admin.cleanupAllTitle')}</h4>
            <p className="text-sm mb-3" style={{ color: 'var(--color-text-secondary)' }}>{t('admin.cleanupAllHint')}</p>
            <div className="form-section">
                <div>
                    <label className="form-label">{t('admin.deleteData')}</label>
                    <select className="form-select" value={days} onChange={(e) => setDays(e.target.value)} disabled={!!busy}>
                        <option value="30">{t('admin.olderThan30')}</option>
                        <option value="60">{t('admin.olderThan60')}</option>
                        <option value="90">{t('admin.olderThan90')}</option>
                        <option value="0">{t('admin.allStatistics')}</option>
                    </select>
                </div>
                <div className="flex gap-2 flex-wrap">
                    <button className="btn btn-secondary" disabled={!!busy} onClick={() => runCleanup('clicks')}>{buttonLabel('clicks', 'admin.clearClicks')}</button>
                    <button className="btn btn-secondary" disabled={!!busy} onClick={() => runCleanup('conversions')}>{buttonLabel('conversions', 'admin.clearConversions')}</button>
                    <button className="btn btn-danger" disabled={!!busy} onClick={() => runCleanup('all')}>{buttonLabel('all', 'admin.clearAll')}</button>
                </div>
            </div>

            {message && <div className="alert alert-success mt-4">{message}</div>}
            {errorMsg && <div className="alert alert-danger mt-4 text-sm">{errorMsg}</div>}
        </section>
    );
};


const postJson = async (action, body) => {
    const res = await fetch(`${API_URL}?action=${action}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    });
    return res.json();
};

// One campaign's clicks + conversions for the last N hours — wiping a test
// run that went through a live campaign (see orbitraStatsCleanupCampaign).
const CleanupCampaignSection = ({ campaigns }) => {
    const { t } = useLanguage();
    const [campaignId, setCampaignId] = React.useState('');
    const [hours, setHours] = React.useState('24');
    const [busy, setBusy] = React.useState(false);
    const [message, setMessage] = React.useState('');
    const [errorMsg, setErrorMsg] = React.useState('');

    const periodLabels = {
        '1': t('admin.cleanupLastHour'),
        '24': t('admin.cleanupLast24h'),
        '168': t('admin.cleanupLast7d'),
        '0': t('admin.cleanupAllTime'),
    };

    const run = async () => {
        if (busy || !campaignId) return;
        const campaign = campaigns.find(c => String(c.id) === String(campaignId));
        const question = t('admin.cleanupCampaignConfirm')
            .replace('{campaign}', campaign ? campaign.name : `#${campaignId}`)
            .replace('{period}', periodLabels[hours]);
        if (!window.confirm(question)) return;
        setBusy(true);
        setMessage('');
        setErrorMsg('');
        try {
            const data = await postJson('cleanup_campaign_stats', { campaign_id: Number(campaignId), hours: Number(hours) });
            if (data.status !== 'success') {
                setErrorMsg(data.code === 'conversions_rebuild_pending'
                    ? t('admin.cleanupRebuildPending')
                    : (data.message || t('common.error')));
                return;
            }
            const r = data.data || {};
            setMessage(t('admin.cleanupDone')
                .replace('{clicks}', String(r.clicks ?? 0))
                .replace('{conversions}', String(r.conversions ?? 0)));
        } catch (e) {
            setErrorMsg(e?.message ? String(e.message) : t('admin.networkError'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <section className="mt-8 pt-6" style={{ borderTop: '1px solid var(--color-border)' }}>
            <h4 className="text-sm font-semibold mb-1">{t('admin.cleanupCampaignTitle')}</h4>
            <p className="text-sm mb-3" style={{ color: 'var(--color-text-secondary)' }}>{t('admin.cleanupCampaignHint')}</p>
            <div className="form-section">
                <div className="flex gap-3 flex-wrap">
                    <div style={{ minWidth: 260, flex: '1 1 260px' }}>
                        <label className="form-label">{t('admin.cleanupCampaign')}</label>
                        <select className="form-select" value={campaignId} onChange={(e) => setCampaignId(e.target.value)} disabled={busy}>
                            <option value="">{t('admin.cleanupPickCampaign')}</option>
                            {campaigns.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </select>
                    </div>
                    <div style={{ minWidth: 200, flex: '0 1 220px' }}>
                        <label className="form-label">{t('admin.cleanupPeriod')}</label>
                        <select className="form-select" value={hours} onChange={(e) => setHours(e.target.value)} disabled={busy}>
                            {Object.entries(periodLabels).map(([v, label]) => <option key={v} value={v}>{label}</option>)}
                        </select>
                    </div>
                </div>
                <div className="flex gap-2 flex-wrap">
                    <button className="btn btn-danger" disabled={busy || !campaignId} onClick={run}>
                        {busy ? t('admin.cleanupRunning') : t('admin.cleanupCampaignButton')}
                    </button>
                </div>
            </div>
            {message && <div className="alert alert-success mt-4">{message}</div>}
            {errorMsg && <div className="alert alert-danger mt-4 text-sm">{errorMsg}</div>}
        </section>
    );
};

// Hand-picked conversions: newest first, ticked and deleted.
const CleanupConversionsSection = ({ campaigns }) => {
    const { t } = useLanguage();
    const PER_PAGE = 50;
    const [campaignId, setCampaignId] = React.useState('');
    const [search, setSearch] = React.useState('');
    const [appliedSearch, setAppliedSearch] = React.useState('');
    const [page, setPage] = React.useState(1);
    const [rows, setRows] = React.useState([]);
    const [totalPages, setTotalPages] = React.useState(1);
    const [loading, setLoading] = React.useState(false);
    const [selected, setSelected] = React.useState(() => new Set());
    const [busy, setBusy] = React.useState(false);
    const [message, setMessage] = React.useState('');
    const [errorMsg, setErrorMsg] = React.useState('');

    const load = React.useCallback(async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams({ action: 'conversions', page: String(page), per_page: String(PER_PAGE), sort_by: 'date', sort_dir: 'desc' });
            if (campaignId) params.set('campaign_id', campaignId);
            if (appliedSearch) params.set('search', appliedSearch);
            const res = await fetch(`${API_URL}?${params.toString()}`);
            const data = await res.json();
            if (data.status === 'success') {
                setRows(data.data || []);
                setTotalPages(Math.max(1, Number(data.pagination?.total_pages) || 1));
            } else {
                setRows([]);
                setErrorMsg(data.message || t('common.error'));
            }
        } catch (e) {
            setRows([]);
            setErrorMsg(e?.message ? String(e.message) : t('admin.networkError'));
        } finally {
            setLoading(false);
        }
    }, [campaignId, appliedSearch, page, t]);

    React.useEffect(() => { load(); }, [load]);
    // A new filter or page shows other rows: never carry ticks over to them.
    React.useEffect(() => { setSelected(new Set()); }, [campaignId, appliedSearch, page]);

    const toggle = (id) => setSelected(prev => {
        const next = new Set(prev);
        if (next.has(id)) next.delete(id); else next.add(id);
        return next;
    });
    const allTicked = rows.length > 0 && rows.every(r => selected.has(r.id));
    const toggleAll = () => setSelected(allTicked ? new Set() : new Set(rows.map(r => r.id)));

    const remove = async () => {
        if (busy || selected.size === 0) return;
        if (!window.confirm(t('admin.cleanupConversionsConfirm').replace('{count}', String(selected.size)))) return;
        setBusy(true);
        setMessage('');
        setErrorMsg('');
        try {
            const data = await postJson('cleanup_delete_conversions', { ids: [...selected] });
            if (data.status !== 'success') {
                setErrorMsg(data.message || t('common.error'));
                return;
            }
            setMessage(t('admin.cleanupConversionsDone').replace('{count}', String(data.data?.conversions ?? 0)));
            setSelected(new Set());
            await load();
        } catch (e) {
            setErrorMsg(e?.message ? String(e.message) : t('admin.networkError'));
        } finally {
            setBusy(false);
        }
    };

    const cell = { padding: '6px 8px', textAlign: 'left', whiteSpace: 'nowrap' };

    return (
        <section className="mt-8 pt-6" style={{ borderTop: '1px solid var(--color-border)' }}>
            <h4 className="text-sm font-semibold mb-1">{t('admin.cleanupConversionsTitle')}</h4>
            <p className="text-sm mb-3" style={{ color: 'var(--color-text-secondary)' }}>{t('admin.cleanupConversionsHint')}</p>
            <div className="flex gap-3 flex-wrap items-end">
                <div style={{ minWidth: 260, flex: '1 1 260px' }}>
                    <label className="form-label">{t('admin.cleanupCampaign')}</label>
                    <select className="form-select" value={campaignId} onChange={(e) => { setCampaignId(e.target.value); setPage(1); }}>
                        <option value="">{t('admin.cleanupAllCampaigns')}</option>
                        {campaigns.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </select>
                </div>
                <form
                    style={{ minWidth: 220, flex: '1 1 220px' }}
                    onSubmit={(e) => { e.preventDefault(); setAppliedSearch(search.trim()); setPage(1); }}
                >
                    <label className="form-label">{t('admin.cleanupSearch')}</label>
                    <input className="form-input" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Click ID / TID / IP" />
                </form>
                <button className="btn btn-danger" disabled={busy || selected.size === 0} onClick={remove}>
                    {busy ? t('admin.cleanupRunning') : t('admin.cleanupConversionsButton').replace('{count}', String(selected.size))}
                </button>
            </div>

            <div className="mt-4 overflow-x-auto" style={{ maxHeight: 480, overflowY: 'auto', border: '1px solid var(--color-border)', borderRadius: 8 }}>
                <table className="page-table" style={{ width: '100%', fontVariantNumeric: 'tabular-nums', fontSize: 13 }}>
                    <thead>
                        <tr>
                            <th style={{ ...cell, width: 32 }}>
                                <input type="checkbox" checked={allTicked} onChange={toggleAll} disabled={rows.length === 0} aria-label={t('admin.cleanupSelectAll')} />
                            </th>
                            <th style={cell}>{t('conversions.date')}</th>
                            <th style={cell}>{t('conversions.campaign')}</th>
                            <th style={cell}>{t('conversions.offer')}</th>
                            <th style={cell}>{t('conversions.status')}</th>
                            <th style={{ ...cell, textAlign: 'right' }}>{t('conversions.payout')}</th>
                            <th style={cell}>Click ID</th>
                            <th style={cell}>TID</th>
                        </tr>
                    </thead>
                    <tbody>
                        {loading && rows.length === 0 ? (
                            <tr><td colSpan={8} style={{ ...cell, textAlign: 'center', padding: 24 }}>{t('common.loading')}</td></tr>
                        ) : rows.length === 0 ? (
                            <tr><td colSpan={8} style={{ ...cell, textAlign: 'center', padding: 24, color: 'var(--color-text-secondary)' }}>{t('conversions.noConversions')}</td></tr>
                        ) : rows.map(r => (
                            <tr key={r.id} onClick={() => toggle(r.id)} style={{ cursor: 'pointer', background: selected.has(r.id) ? 'var(--color-bg-soft)' : undefined }}>
                                <td style={cell} onClick={(e) => e.stopPropagation()}>
                                    <input type="checkbox" checked={selected.has(r.id)} onChange={() => toggle(r.id)} />
                                </td>
                                <td style={cell}>{r.created_at}</td>
                                <td style={cell}>{r.campaign_name || '—'}</td>
                                <td style={cell}>{r.offer_name || '—'}</td>
                                <td style={cell}>{r.status}</td>
                                <td style={{ ...cell, textAlign: 'right' }}>{r.payout === null || r.payout === undefined ? '—' : `${Number(r.payout).toFixed(2)} ${r.currency || ''}`}</td>
                                <td style={{ ...cell, fontFamily: 'monospace', fontSize: 11, maxWidth: 220, overflow: 'hidden', textOverflow: 'ellipsis' }} title={r.click_id}>{r.click_id}</td>
                                <td style={{ ...cell, color: 'var(--color-text-secondary)' }}>{r.tid || '—'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {totalPages > 1 && (
                <div className="flex gap-2 items-center mt-3 text-sm">
                    <button className="btn btn-secondary" disabled={page <= 1 || loading} onClick={() => setPage(p => p - 1)}>←</button>
                    <span>{page} / {totalPages}</span>
                    <button className="btn btn-secondary" disabled={page >= totalPages || loading} onClick={() => setPage(p => p + 1)}>→</button>
                </div>
            )}

            {message && <div className="alert alert-success mt-4">{message}</div>}
            {errorMsg && <div className="alert alert-danger mt-4 text-sm">{errorMsg}</div>}
        </section>
    );
};

const CleanupContent = () => {
    const { t } = useLanguage();
    const [campaigns, setCampaigns] = React.useState([]);

    React.useEffect(() => {
        fetch(`${API_URL}?action=campaigns_simple`)
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    const list = [...(data.data || [])].sort((a, b) => String(a.name).localeCompare(String(b.name)));
                    setCampaigns(list);
                }
            })
            .catch(() => {});
    }, []);

    return (
        <div className="page-card">
            <div className="page-header" style={{ borderBottom: 'none', paddingBottom: 0, marginBottom: 0 }}>
                <h3 className="page-title m-0">{t('admin.cleanupTitle')}</h3>
            </div>

            <div className="alert alert-danger mt-6 flex items-start gap-3">
                <AlertCircle className="w-5 h-5 flex-shrink-0 mt-0.5" />
                <div>
                    <h4 className="font-medium">{t('admin.warningTitle')}</h4>
                    <p className="text-sm">{t('admin.cleanupWarning')}</p>
                </div>
            </div>

            <CleanupAllSection />
            <CleanupCampaignSection campaigns={campaigns} />
            <CleanupConversionsSection campaigns={campaigns} />
        </div>
    );
};

// Main AdminPage component - uses useLanguage for dynamic titles
const AdminPage = ({ page, user, subTabHint = null }) => {
    const { t } = useLanguage();
    const isUsersTabSelfService = (user?.role ?? 'admin') !== 'admin';

    const adminPages = {
        admin_users: {
            title: t('users.usersAndProfile'),
            icon: <UserCog className="w-6 h-6" />,
            description: isUsersTabSelfService ? t('settings.profile') : (t('nav.adminUsers') || t('admin.users')),
            comingSoon: false,
            content: <UsersPage user={user} subTabHint={subTabHint} />
        },
        admin_branding: {
            title: t('admin.branding'),
            icon: <Palette className="w-6 h-6" />,
            description: t('nav.adminBranding') || t('admin.branding'),
            comingSoon: false,
            content: <BrandingPage />
        },
        admin_geo_profiles: {
            title: t('admin.geoProfiles'),
            icon: <Map className="w-6 h-6" />,
            description: t('nav.adminGeoProfiles') || t('admin.geoProfiles'),
            comingSoon: false,
            content: <GeoProfilesPage />
        },
        admin_settings: {
            title: t('admin.settings'),
            icon: <SettingsIcon className="w-6 h-6" />,
            description: t('nav.adminSettings') || t('admin.settings'),
            comingSoon: false,
            content: <Settings />
        },
        admin_integrations: {
            title: t('admin.integrations'),
            icon: <Plug className="w-6 h-6" />,
            description: t('nav.adminIntegrations') || t('admin.integrations'),
            comingSoon: false,
            content: <IntegrationsPage />
        },
        admin_mcp: {
            title: t('admin.mcp') || 'AI Assistant (MCP)',
            icon: <Sparkles className="w-6 h-6" />,
            description: t('nav.adminMcp') || t('admin.mcp') || 'AI Assistant (MCP)',
            comingSoon: false,
            content: <McpPage />
        },
        admin_status: {
            title: t('admin.status'),
            icon: <Server className="w-6 h-6" />,
            description: t('nav.adminStatus') || t('admin.status'),
            comingSoon: false,
            content: <StatusContent />
        },
        admin_logs: {
            title: t('admin.logs'),
            icon: <FileStack className="w-6 h-6" />,
            description: t('nav.adminLogs') || t('admin.logs'),
            comingSoon: false,
            content: <LogsPage />
        },
        admin_archive: {
            title: t('admin.archive'),
            icon: <Archive className="w-6 h-6" />,
            description: t('nav.adminArchive') || t('admin.archive'),
            comingSoon: false,
            content: <ArchivePage />
        },
        admin_import: {
            title: t('admin.import'),
            icon: <Upload className="w-6 h-6" />,
            description: t('nav.adminImport') || t('admin.import'),
            comingSoon: false,
            content: <ImportContent />
        },
        admin_geo_dbs: {
            title: t('admin.geoDbs'),
            icon: <Database className="w-6 h-6" />,
            description: t('nav.adminGeoDbs') || t('admin.geoDbs'),
            comingSoon: false,
            content: <GeoDBPage />
        },
        admin_migrations: {
            title: t('admin.migrations'),
            icon: <ArrowRightLeft className="w-6 h-6" />,
            description: t('nav.adminMigrations') || t('admin.migrations'),
            comingSoon: false,
            content: <MigrationsPage />
        },
        admin_cleanup: {
            title: t('admin.cleanup'),
            icon: <Trash2 className="w-6 h-6" />,
            description: t('nav.adminCleanup') || t('admin.cleanup'),
            comingSoon: false,
            content: <CleanupContent />
        },
        admin_geo_db: {
            title: t('admin.geoDbs'),
            icon: <Database className="w-6 h-6" />,
            description: t('nav.adminGeoDbs') || t('admin.geoDbs'),
            comingSoon: true
        },
        admin_migration: {
            title: t('admin.migrations'),
            icon: <ArrowRightLeft className="w-6 h-6" />,
            description: t('nav.adminMigrations') || t('admin.migrations'),
            comingSoon: true
        },
        admin_update: {
            title: t('admin.update'),
            icon: <RefreshCw className="w-6 h-6" />,
            description: t('nav.adminUpdate') || t('admin.update'),
            comingSoon: false,
            content: <UpdatePage />
        },
        admin_aggregator: {
            title: t('admin.aggregator'),
            icon: <Database className="w-6 h-6" />,
            description: t('nav.adminAggregator') || t('admin.aggregator'),
            comingSoon: false,
            content: <AggregatorPage user={user} />
        },
        admin_feedback: {
            title: t('adminMenu.feedback') || 'Feedback & Support',
            icon: <MessageSquare className="w-6 h-6" />,
            description: t('adminMenu.feedback') || 'Feedback & Support',
            comingSoon: false,
            content: <FeedbackPage />
        }
    };

    const config = adminPages[page] || adminPages.admin_settings;

    return (
        <div className="space-y-4">
            <div className="flex items-center space-x-3">
                <div
                    className="p-2.5 rounded-2xl flex items-center justify-center"
                    style={{
                        backgroundColor: 'var(--color-bg-card)',
                        border: '1px solid var(--color-border)',
                        color: 'var(--color-primary)'
                    }}
                >
                    {config.icon}
                </div>
                <div>
                    <h1 className="text-xl font-bold tracking-tight" style={{ color: 'var(--color-text-primary)' }}>
                        {config.title}
                    </h1>
                    {config.description && (
                        <p className="text-xs" style={{ color: 'var(--color-text-muted)' }}>
                            {config.description}
                        </p>
                    )}
                </div>
            </div>

            {config.comingSoon ? (
                <div className="rounded border p-8 text-center" style={{ backgroundColor: 'var(--color-bg-card)', borderColor: 'var(--color-border)' }}>
                    <div className="text-gray-400 mb-4">
                        <SettingsIcon className="w-16 h-16 mx-auto opacity-50" />
                    </div>
                    <h3 className="text-lg font-medium text-gray-700 mb-2">{t('admin.sectionInDevelopment')}</h3>
                    <p className="text-gray-500">{t('admin.comingSoonText')}</p>
                </div>
            ) : (
                <React.Suspense fallback={<PageChunkSpinner />}>
                    {config.content}
                </React.Suspense>
            )}
        </div>
    );
};

export default AdminPage;