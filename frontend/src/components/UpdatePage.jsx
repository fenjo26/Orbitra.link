import React, { useState, useEffect, useCallback } from 'react';
import { RefreshCw, Download, AlertCircle, CheckCircle, Info, ExternalLink, X } from 'lucide-react';
import axios from 'axios';
import { useLanguage } from '../contexts/LanguageContext';
import ServerSetupBanner from './ServerSetupBanner';
import { hourCycleOptions } from '../utils/timeFormat';
import { parseUpdateReport, isCommandLine } from '../utils/updateReport';

const API_URL = '/api.php';

// What the panel's own last update reported. It is written right before the
// reload that moves the tab onto the new build (finishUpdate in UpdatePage)
// and read back on the next mount: the server's notes — a Composer warning,
// "nginx kept as it was" — must outlive that reload.
const INSTALLED_REPORT_KEY = 'orbitra_update_installed';
const INSTALLED_REPORT_TTL_MS = 15 * 60 * 1000;

const readInstalledReport = () => {
    try {
        const raw = sessionStorage.getItem(INSTALLED_REPORT_KEY);
        if (!raw) return null;
        const report = JSON.parse(raw);
        const fresh = report && typeof report.message === 'string'
            && Date.now() - (Number(report.at) || 0) <= INSTALLED_REPORT_TTL_MS;
        if (!fresh) {
            sessionStorage.removeItem(INSTALLED_REPORT_KEY);
            return null;
        }
        return report;
    } catch {
        return null;
    }
};

const WarningText = ({ text }) => (
    <>
        {text.split('\n').map((line, i) => (isCommandLine(line)
            ? <code key={i} style={{ display: 'block', margin: '6px 0', padding: '6px 8px', borderRadius: '8px', background: 'var(--color-bg-soft)', fontSize: '12px', overflowWrap: 'anywhere', whiteSpace: 'pre-wrap' }}>{line.trim()}</code>
            : <p key={i} style={{ margin: '4px 0' }}>{line}</p>))}
    </>
);

const UpdatePage = () => {
    const { t } = useLanguage();
    const [updateInfo, setUpdateInfo] = useState(null);
    const [loading, setLoading] = useState(true);
    const [updating, setUpdating] = useState(false);
    const [updateStep, setUpdateStep] = useState(''); // 'downloading', 'installing'
    const [installedReport, setInstalledReport] = useState(readInstalledReport);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    // `force` is only ever passed by the manual button. The server still floors
    // live checks at one per 30s, so holding the button down cannot bring back
    // the stall this caching was added to remove.
    const checkUpdate = useCallback(async (force = false) => {
        setLoading(true);
        try {
            const res = await axios.get(`${API_URL}?action=check_update${force ? '&force=1' : ''}`);
            if (res.data.status === 'success') {
                setUpdateInfo(res.data.data);
                const dependencyState = res.data.data?.dependency_bootstrap;
                if (dependencyState && dependencyState.success === false && dependencyState.message) {
                    setError(dependencyState.message);
                } else {
                    setError('');
                }
            }
        } catch {
            setError(t('update.checkError'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        checkUpdate();
    }, [checkUpdate]);

    // An update replaces the panel build under the running tab. The old bundle
    // is not switched by itself: a tab that is not reloaded keeps working from
    // the service worker's cache (the old chunks answer from there, so the
    // missing-file reload never fires) and goes on showing the old forms. So
    // the tab is reloaded here, onto the new build; the report goes to
    // sessionStorage first, see INSTALLED_REPORT_KEY.
    const finishUpdate = (text) => {
        try {
            sessionStorage.setItem(INSTALLED_REPORT_KEY, JSON.stringify({ message: text, at: Date.now() }));
        } catch { /* storage unavailable — reload onto the new build anyway */ }
        window.location.reload();
    };

    const dismissInstalledReport = () => {
        try { sessionStorage.removeItem(INSTALLED_REPORT_KEY); } catch { /* nothing stored */ }
        setInstalledReport(null);
    };

    const handleUpdate = async () => {
        if (updateInfo && updateInfo.update_available === false) {
            // Version-based checker may say "up to date" even when the user just wants to pull latest commits.
            // Allow it for admins, but ask for confirmation to avoid confusing clicks.
            const ok = window.confirm(t('update.forceConfirm'));
            if (!ok) return;
        }

        setUpdating(true);
        setMessage('');
        setError('');
        setUpdateStep('downloading');

        try {
            // Simulate progress steps
            await new Promise(r => setTimeout(r, 800));
            setUpdateStep('installing');

            const res = await axios.post(`${API_URL}?action=run_update`);
            const data = res.data;

            if (data.status === 'success') {
                finishUpdate(data.message || t('update.updateSuccess'));
            } else {
                setUpdateStep('');
                setError(data.message || t('update.updateError'));
            }
        } catch (e) {
            // A proxy timeout (Cloudflare 524) cuts the ANSWER, not the work:
            // PHP keeps running after the connection dies, so the update may
            // have completed anyway. Re-check what actually landed before
            // telling the operator it failed.
            const beforeVersion = updateInfo?.current_version || '';
            const beforeCommit = updateInfo?.current_commit || null;
            setUpdateStep('downloading');
            setMessage(t('update.answeringSlow'));
            let landedText = '';
            for (const waitMs of [4000, 10000, 20000]) {
                await new Promise(r => setTimeout(r, waitMs));
                try {
                    const check = await axios.get(`${API_URL}?action=check_update&force=1`);
                    const info = check.data?.data;
                    if (check.data.status === 'success' && info && info.update_available === false
                        && ((info.current_version && info.current_version !== beforeVersion)
                            // A no-bump push (a pre-release look-at-it push)
                            // keeps the version identical; the local commit
                            // moving is then the only honest "it landed".
                            || (info.current_commit && beforeCommit && info.current_commit !== beforeCommit))) {
                        const landedLabel = (info.current_version && info.current_version !== beforeVersion)
                            ? info.current_version
                            : (info.current_commit || info.current_version);
                        landedText = t('update.silentTimeoutSuccess', { version: landedLabel });
                        break;
                    }
                } catch { /* still updating, or the panel is mid-restart — keep waiting */ }
            }
            if (landedText) {
                // The commit has moved, but the answer never came back, so
                // nothing says the server's post-pull steps are over. Give
                // them a moment before the reload's own requests arrive.
                await new Promise(r => setTimeout(r, 1500));
                finishUpdate(landedText);
            } else {
                setUpdateStep('');
                setMessage('');
                setError((e?.message ? String(e.message) : t('common.networkError')) + '. ' + t('update.silentTimeoutHint'));
            }
        } finally {
            setUpdating(false);
        }
    };

    if (loading) {
        return (
            <div className="page-card">
                <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center', padding: '48px' }}>
                    <RefreshCw className="w-8 h-8 animate-spin" style={{ color: 'var(--color-primary)' }} />
                    <p style={{ marginTop: '16px', color: 'var(--color-text-secondary)' }}>{t('update.checkingUpdates')}</p>
                </div>
            </div>
        );
    }

    return (
        <div className="space-y-6">
            {/* Current Version */}
            <div className="page-card">
                <div className="page-header">
                    <h2 className="page-title">{t('update.versionInfo')}</h2>
                    <button
                        onClick={() => checkUpdate(true)}
                        className="btn btn-ghost"
                    >
                        <RefreshCw className="w-4 h-4" />
                        {t('update.checkUpdates')}
                    </button>
                </div>
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(2, 1fr)', gap: '24px' }}>
                    <div>
                        <p style={{ fontSize: '14px', color: 'var(--color-text-secondary)', marginBottom: '4px' }}>{t('update.currentVersion')}</p>
                        <p style={{ fontSize: '24px', fontWeight: 600, color: 'var(--color-text-primary)' }}>
                            {updateInfo?.current_version || '—'}
                        </p>
                        {/* The commit of the installed build. Null on a zip install. */}
                        {updateInfo?.current_commit && (
                            <div style={{ marginTop: '4px' }}>
                                <p style={{ fontSize: '13px', color: 'var(--color-text-secondary)' }}>
                                    {t('update.currentBuild')}{' '}
                                    <code style={{
                                        background: 'var(--color-bg-soft)',
                                        padding: '1px 6px',
                                        borderRadius: '6px',
                                        fontSize: '13px',
                                        color: 'var(--color-text-primary)'
                                    }}>{updateInfo.current_commit}</code>
                                </p>
                                <p className="text-xs" style={{ color: 'var(--color-text-muted)', marginTop: '2px' }}>
                                    {t('update.currentBuildHint')}
                                </p>
                            </div>
                        )}
                    </div>
                    <div>
                        <p style={{ fontSize: '14px', color: 'var(--color-text-secondary)', marginBottom: '4px' }}>{t('update.latestVersion')}</p>
                        <p style={{ fontSize: '24px', fontWeight: 600, color: 'var(--color-text-primary)' }}>
                            {updateInfo?.latest_version || '—'}
                        </p>
                        {updateInfo?.check_failed && (
                            <p className="text-xs" style={{ color: 'var(--color-warning)', maxWidth: '360px' }}>
                                {t('update.checkFailed', 'Не удалось проверить обновления на GitHub — «актуальная версия» может быть устаревшей. Обновитесь вручную: SSH → cd /var/www/orbitra && git pull')}
                            </p>
                        )}
                        {/* The check is cached server-side (1h good / 10min failed).
                            Without this stamp a pre-release answer reads as a live
                            verdict — "Latest 1.5.1" an hour after the push looked
                            like a missed version bump, when it was just the cache. */}
                        {updateInfo?.cached && updateInfo?.checked_at && (
                            <p className="text-xs" style={{ color: 'var(--color-text-muted)', maxWidth: '360px', marginTop: '4px' }}>
                                {t('update.cachedResult')} {new Date(updateInfo.checked_at * 1000).toLocaleString(undefined, hourCycleOptions())}
                            </p>
                        )}
                    </div>
                </div>
            </div>

            {/* Root-side step the in-panel update cannot do (cli/server_setup.sh).
                The update's own reload mounts it fresh, so it re-checks the new
                code's requirement without help. */}
            <ServerSetupBanner variant="card" />

            {/* Update Status */}
            {updateInfo?.update_available ? (
                <div style={{
                    background: 'var(--color-warning-bg)',
                    borderRadius: '16px',
                    padding: '16px'
                }}>
                    <div style={{ display: 'flex', alignItems: 'flex-start', gap: '12px' }}>
                        <AlertCircle className="w-6 h-6 flex-shrink-0" style={{ color: 'var(--color-warning)' }} />
                        <div>
                            <h4 style={{ fontWeight: 500, color: 'var(--color-warning)', marginBottom: '4px' }}>
                                {t('update.updateAvailable')}
                            </h4>
                            <p style={{ fontSize: '14px', color: 'var(--color-warning)', opacity: 0.8 }}>
                                {t('update.newVersionText')} {updateInfo.latest_version}. {t('update.recommendUpdate')}
                            </p>
                            {updateInfo.release_notes && (
                                <div style={{
                                    marginTop: '12px',
                                    padding: '12px',
                                    background: 'var(--color-bg-card)',
                                    borderRadius: '12px',
                                    fontSize: '14px',
                                    color: 'var(--color-text-primary)'
                                }}>
                                    <p style={{ fontWeight: 500, marginBottom: '8px' }}>{t('update.changelog')}</p>
                                    <pre style={{ whiteSpace: 'pre-wrap', fontFamily: 'inherit', margin: 0 }}>{updateInfo.release_notes}</pre>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            ) : (
                <div style={{
                    background: 'var(--color-success-bg)',
                    borderRadius: '16px',
                    padding: '16px'
                }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '12px' }}>
                        <CheckCircle className="w-6 h-6" style={{ color: 'var(--color-success)' }} />
                        <div>
                            <h4 style={{ fontWeight: 500, color: 'var(--color-success)', marginBottom: '4px' }}>
                                {t('update.upToDate')}
                            </h4>
                            <p style={{ fontSize: '14px', color: 'var(--color-success)', opacity: 0.8 }}>
                                {t('update.noUpdates')}
                            </p>
                        </div>
                    </div>
                </div>
            )}

            {/* The update that just ran: shown again after the reload onto the new build */}
            {installedReport && (
                <div style={{
                    background: 'var(--color-success-bg)',
                    borderRadius: '16px',
                    padding: '20px',
                    border: '1px solid var(--color-success)'
                }}>
                    <div style={{ display: 'flex', alignItems: 'flex-start', gap: '12px' }}>
                        <div style={{
                            width: '48px',
                            height: '48px',
                            background: 'var(--color-success)',
                            borderRadius: '50%',
                            display: 'flex',
                            alignItems: 'center',
                            justifyContent: 'center',
                            flexShrink: 0
                        }}>
                            <CheckCircle className="w-6 h-6" style={{ color: 'white' }} />
                        </div>
                        <div style={{ flex: 1, minWidth: 0 }}>
                            <h4 style={{ fontWeight: 600, color: 'var(--color-success)', marginBottom: '4px', fontSize: '16px' }}>
                                ✅ {t('update.updateComplete')}
                            </h4>
                            <p style={{ fontSize: '14px', color: 'var(--color-success)', opacity: 0.9 }}>
                                {t('update.updateCompleteDesc')}
                            </p>
                            <p style={{ fontSize: '14px', color: 'var(--color-success)', opacity: 0.9 }}>
                                {t('update.reloadedOntoNewBuild')}
                            </p>
                            {installedReport.message && (() => {
                                const report = parseUpdateReport(installedReport.message);
                                const box = {
                                    marginTop: '10px',
                                    background: 'var(--color-bg-card)',
                                    borderRadius: '12px',
                                    padding: '10px 12px',
                                    fontSize: '13px',
                                    color: 'var(--color-text-primary)'
                                };
                                if (!report.structured) {
                                    return (
                                        <div style={box}>
                                            <p style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', margin: 0 }}>{installedReport.message}</p>
                                        </div>
                                    );
                                }
                                return (
                                    <>
                                        {report.warnings.map((w, i) => (
                                            <div key={i} className="alert alert-warning mt-3 flex items-start gap-2" style={{ fontSize: '13px' }}>
                                                <AlertCircle className="w-4 h-4 flex-shrink-0 mt-1" />
                                                <div style={{ minWidth: 0 }}><WarningText text={w} /></div>
                                            </div>
                                        ))}
                                        {report.notes.length > 0 && (
                                            <div style={box}>
                                                <p style={{ fontWeight: 500, marginBottom: '6px' }}>{t('update.updateOutput')}</p>
                                                <ul style={{ margin: 0, paddingLeft: '18px', listStyle: 'disc' }}>
                                                    {report.notes.map((n, i) => (
                                                        <li key={i} style={{ overflowWrap: 'anywhere' }}>{n}</li>
                                                    ))}
                                                </ul>
                                            </div>
                                        )}
                                        {report.log && (
                                            <details style={box}>
                                                <summary style={{ cursor: 'pointer', fontWeight: 500 }}>{t('update.technicalLog')}</summary>
                                                <pre style={{ marginTop: '8px', maxHeight: '320px', overflow: 'auto', whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', fontSize: '12px' }}>{report.log}</pre>
                                            </details>
                                        )}
                                    </>
                                );
                            })()}
                        </div>
                        <button
                            type="button"
                            onClick={dismissInstalledReport}
                            className="p-2 rounded-lg"
                            style={{ color: 'var(--color-text-muted)', minHeight: 44, minWidth: 44 }}
                            aria-label={t('common.close')}
                        >
                            <X className="w-4 h-4" />
                        </button>
                    </div>
                </div>
            )}

            {/* Messages */}
            {message && (
                <div style={{
                    background: 'var(--color-success-bg)',
                    borderRadius: '16px',
                    padding: '16px',
                    color: 'var(--color-success)',
                    fontSize: '14px'
                }}>
                    {message}
                </div>
            )}

            {error && (
                <div style={{
                    background: 'var(--color-danger-bg)',
                    borderRadius: '16px',
                    padding: '16px',
                    color: 'var(--color-danger)',
                    fontSize: '14px',
                    whiteSpace: 'pre-wrap',
                    overflowWrap: 'anywhere',
                    maxHeight: '420px',
                    overflow: 'auto'
                }}>
                    {error}
                </div>
            )}

            {/* Update Methods */}
            <div className="page-card">
                <div className="page-header">
                    <h2 className="page-title">{t('update.updateMethods')}</h2>
                </div>
                <div style={{ display: 'flex', flexDirection: 'column', gap: '16px' }}>
                    {/* Auto Update */}
                    <div style={{
                        border: updating ? '2px solid var(--color-primary)' : '1px solid var(--color-border)',
                        borderRadius: '16px',
                        padding: '16px',
                        transition: 'all 0.3s ease'
                    }}>
                        <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: '12px' }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: '12px' }}>
                                <div style={{
                                    width: '40px',
                                    height: '40px',
                                    background: updating ? 'var(--color-primary)' : 'var(--color-bg-soft)',
                                    borderRadius: '10px',
                                    display: 'flex',
                                    alignItems: 'center',
                                    justifyContent: 'center',
                                    transition: 'all 0.3s ease'
                                }}>
                                    {updating ? (
                                        <RefreshCw className="w-5 h-5 animate-spin" style={{ color: 'white' }} />
                                    ) : (
                                        <Download className="w-5 h-5" style={{ color: 'var(--color-primary)' }} />
                                    )}
                                </div>
                                <div>
                                    <p style={{ fontWeight: 500, color: 'var(--color-text-primary)' }}>
                                        {updating ? t('update.updatingTitle') : t('update.autoUpdate')}
                                    </p>
                                    <p style={{ fontSize: '12px', color: 'var(--color-text-muted)' }}>
                                        {updating ? (
                                            updateStep === 'downloading' ? t('update.downloading') : t('update.installing')
                                        ) : t('update.autoUpdateDesc')}
                                    </p>
                                </div>
                            </div>
                            <button
                                onClick={handleUpdate}
                                disabled={updating}
                                className="btn btn-primary"
                                style={{ minWidth: '140px' }}
                            >
                                {updating ? (
                                    <>
                                        <RefreshCw className="w-4 h-4 animate-spin" />
                                        {t('update.updating')}
                                    </>
                                ) : (
                                    <>
                                        <Download className="w-4 h-4" />
                                        {t('update.updateBtn')}
                                    </>
                                )}
                            </button>
                        </div>

                        {/* Progress bar during update */}
                        {updating && (
                            <div style={{ marginTop: '16px' }}>
                                <div style={{
                                    height: '4px',
                                    background: 'var(--color-bg-soft)',
                                    borderRadius: '2px',
                                    overflow: 'hidden'
                                }}>
                                    <div style={{
                                        height: '100%',
                                        background: 'var(--color-primary)',
                                        borderRadius: '2px',
                                        width: updateStep === 'downloading' ? '33%' : '66%',
                                        transition: 'width 0.5s ease'
                                    }} />
                                </div>
                                <div style={{
                                    display: 'flex',
                                    justifyContent: 'space-between',
                                    marginTop: '8px',
                                    fontSize: '11px',
                                    color: 'var(--color-text-muted)'
                                }}>
                                    <span style={{ color: updateStep === 'downloading' ? 'var(--color-primary)' : 'var(--color-text-muted)' }}>
                                        1. {t('update.stepDownload')}
                                    </span>
                                    <span style={{ color: updateStep === 'installing' ? 'var(--color-primary)' : 'var(--color-text-muted)' }}>
                                        2. {t('update.stepInstall')}
                                    </span>
                                    <span style={{ color: 'var(--color-text-muted)' }}>
                                        3. {t('update.stepComplete')}
                                    </span>
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Manual Update via Git */}
                    <div style={{
                        border: '1px solid var(--color-border)',
                        borderRadius: '16px',
                        padding: '16px'
                    }}>
                        <div style={{ display: 'flex', alignItems: 'flex-start', gap: '12px' }}>
                            <div style={{
                                width: '32px',
                                height: '32px',
                                background: 'var(--color-bg-soft)',
                                borderRadius: '10px',
                                display: 'flex',
                                alignItems: 'center',
                                justifyContent: 'center'
                            }}>
                                <span style={{ fontSize: '16px' }}>📦</span>
                            </div>
                            {/* minWidth 0 on both flex child and scroll block:
                                a flex item refuses to shrink below its content
                                otherwise, and the page dragged sideways instead
                                of the command block scrolling. */}
                            <div style={{ flex: 1, minWidth: 0 }}>
                                <p style={{ fontWeight: 500, color: 'var(--color-text-primary)', marginBottom: '4px' }}>{t('update.gitUpdate')}</p>
                                <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginBottom: '12px' }}>
                                    {t('update.gitUpdateDesc')}
                                </p>
                                <div style={{
                                    background: '#1a1a1a',
                                    borderRadius: '12px',
                                    padding: '12px',
                                    fontFamily: 'monospace',
                                    fontSize: '13px',
                                    color: '#a3e635',
                                    overflowX: 'auto',
                                    minWidth: 0,
                                    maxWidth: '100%',
                                    whiteSpace: 'nowrap'
                                }}>
                                    <code>cd /path/to/orbitra</code><br />
                                    <code>git pull --ff-only origin main</code><br />
                                    <code>[ -f composer.phar ] || curl -fsSL https://getcomposer.org/download/2.10.3/composer.phar -o composer.phar</code><br />
                                    <code>php composer.phar install --no-dev --prefer-dist --no-interaction --optimize-autoloader</code>
                                </div>
                                <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '10px' }}>
                                    {t('update.gitUpdateComposerNote')}
                                </p>
                            </div>
                        </div>
                    </div>

                    {/* Manual Update via Download */}
                    <div style={{
                        border: '1px solid var(--color-border)',
                        borderRadius: '16px',
                        padding: '16px'
                    }}>
                        <div style={{ display: 'flex', alignItems: 'flex-start', gap: '12px' }}>
                            <div style={{
                                width: '32px',
                                height: '32px',
                                background: 'var(--color-bg-soft)',
                                borderRadius: '10px',
                                display: 'flex',
                                alignItems: 'center',
                                justifyContent: 'center'
                            }}>
                                <ExternalLink className="w-4 h-4" style={{ color: 'var(--color-text-muted)' }} />
                            </div>
                            <div style={{ flex: 1 }}>
                                <p style={{ fontWeight: 500, color: 'var(--color-text-primary)', marginBottom: '4px' }}>{t('update.downloadArchive')}</p>
                                <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginBottom: '12px' }}>
                                    {t('update.downloadArchiveDesc')}
                                </p>
                                <a
                                    href="#"
                                    style={{ fontSize: '14px', color: 'var(--color-primary)' }}
                                    onClick={(e) => e.preventDefault()}
                                >
                                    {t('update.downloadLink')}
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {/* Update Server Configuration */}
            <div style={{
                background: 'var(--color-info-bg)',
                borderRadius: '16px',
                padding: '16px'
            }}>
                <div style={{ display: 'flex', alignItems: 'flex-start', gap: '12px' }}>
                    <Info className="w-5 h-5 flex-shrink-0" style={{ color: 'var(--color-info)' }} />
                    <div style={{ fontSize: '14px', color: 'var(--color-info)' }}>
                        <p style={{ fontWeight: 500, marginBottom: '4px' }}>{t('update.serverConfig')}</p>
                        <p style={{ opacity: 0.8 }}>
                            {t('update.serverConfigDesc')}{' '}
                            <code style={{
                                background: 'var(--color-bg-card)',
                                padding: '2px 6px',
                                borderRadius: '6px',
                                fontSize: '13px'
                            }}>api.php</code>{' '}
                            {t('update.serverConfigBlock')}{' '}
                            <code style={{
                                background: 'var(--color-bg-card)',
                                padding: '2px 6px',
                                borderRadius: '6px',
                                fontSize: '13px'
                            }}>case 'check_update'</code>.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default UpdatePage;
