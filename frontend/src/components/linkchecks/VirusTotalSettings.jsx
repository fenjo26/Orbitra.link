import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useLanguage } from '../../contexts/LanguageContext';
import { agoText } from './reason';

const API_URL = '/api.php';

// VirusTotal card of the link checks setup (core/VirusTotal.php): the owner's
// API key, the alert threshold, today's quota and the domains flagged now.
// Only domain reports are read — a link itself is never submitted.
export default function VirusTotalSettings({ status, onChanged }) {
    const { t } = useLanguage();
    const [form, setForm] = useState(null);
    const [apiKey, setApiKey] = useState('');
    const [busy, setBusy] = useState('');
    const [message, setMessage] = useState(null);

    useEffect(() => {
        if (status && form === null) {
            setForm({ enabled: !!status.enabled, threshold: status.threshold, daily_limit: status.daily_limit });
        }
    }, [status, form]);

    if (!status || !form) return null;

    const errorText = (code, fallback) => ({
        auth: t('linkChecks.vtErrAuth'),
        quota: t('linkChecks.vtErrQuota'),
        invalid_key: t('linkChecks.vtErrInvalid'),
        no_key: t('linkChecks.vtErrNoKey'),
    }[code] || fallback || t('common.error'));

    const post = async (action, payload, okText) => {
        setBusy(action);
        setMessage(null);
        try {
            const res = await axios.post(API_URL, payload, { params: { action } });
            if (res.data?.status === 'success') {
                setMessage({ ok: true, text: okText });
                if (action === 'save_virustotal_settings') {
                    setApiKey('');
                    onChanged?.();
                }
            } else {
                setMessage({ ok: false, text: errorText(res.data?.code, res.data?.message) });
            }
        } catch {
            setMessage({ ok: false, text: t('common.error') });
        } finally {
            setBusy('');
        }
    };

    const label = 'block text-xs font-medium mb-1';
    const labelText = { color: 'var(--color-text-secondary)' };
    const muted = { color: 'var(--color-text-muted)' };
    const flagged = status.flagged || [];

    return (
        <div className="space-y-4">
            <p className="text-xs" style={muted}>{t('linkChecks.vtHint')}</p>
            <label className="flex items-center gap-2 text-sm" style={{ color: 'var(--color-text-primary)' }}>
                <input type="checkbox" checked={form.enabled} onChange={(e) => setForm({ ...form, enabled: e.target.checked })} style={{ accentColor: 'var(--color-primary)' }} />
                {t('linkChecks.vtEnable')}
            </label>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div className="md:col-span-3">
                    <label className={label} style={labelText} htmlFor="vt-key">{t('linkChecks.vtApiKey')}</label>
                    <input
                        id="vt-key"
                        type="password"
                        autoComplete="off"
                        className="form-input w-full font-mono"
                        value={apiKey}
                        onChange={(e) => setApiKey(e.target.value.trim())}
                        placeholder={status.has_key ? t('linkChecks.vtKeySaved', { hint: status.key_hint }) : ''}
                    />
                    <p className="text-xs mt-1" style={muted}>{t('linkChecks.vtKeyHelp')}</p>
                </div>
                <div>
                    <label className={label} style={labelText} htmlFor="vt-threshold">{t('linkChecks.vtThreshold')}</label>
                    <input id="vt-threshold" type="number" min="1" max="50" className="form-input w-full" value={form.threshold}
                        onChange={(e) => setForm({ ...form, threshold: Number(e.target.value) })} />
                    <p className="text-xs mt-1" style={muted}>{t('linkChecks.vtThresholdHint')}</p>
                </div>
                <div>
                    <label className={label} style={labelText} htmlFor="vt-limit">{t('linkChecks.vtDailyLimit')}</label>
                    <input id="vt-limit" type="number" min="1" className="form-input w-full" value={form.daily_limit}
                        onChange={(e) => setForm({ ...form, daily_limit: Number(e.target.value) })} />
                    <p className="text-xs mt-1" style={muted}>{t('linkChecks.vtDailyLimitHint')}</p>
                </div>
            </div>

            <div className="text-xs space-y-1" style={{ color: 'var(--color-text-secondary)' }}>
                <div>{t('linkChecks.vtUsage', { used: status.used_today, limit: status.daily_limit, checked: status.domains_checked, total: status.domains_total })}</div>
                {status.last_run_ts ? <div style={muted}>{t('linkChecks.vtLastRun', { when: agoText(t, status.last_run_ts) })}</div> : null}
                {status.last_error && <div style={{ color: 'var(--color-danger, #dc2626)' }}>{errorText(status.last_error, status.last_error)}</div>}
                {status.cooldown_until_ts ? <div style={{ color: 'var(--color-warning, #d97706)' }}>{t('linkChecks.vtCooldown', { when: agoText(t, status.cooldown_until_ts) })}</div> : null}
            </div>

            {message && (
                <div className="text-sm" style={{ color: message.ok ? 'var(--color-success, #10b981)' : 'var(--color-danger, #dc2626)' }}>{message.text}</div>
            )}
            <div className="flex flex-wrap items-center gap-2">
                <button type="button" className="btn btn-primary" disabled={busy !== ''}
                    onClick={() => post('save_virustotal_settings', { ...form, api_key: apiKey }, t('linkChecks.saved'))}>
                    {busy === 'save_virustotal_settings' ? t('linkChecks.saving') : t('linkChecks.save')}
                </button>
                <button type="button" className="btn btn-secondary" disabled={busy !== '' || (!apiKey && !status.has_key)}
                    onClick={() => post('test_virustotal_key', { api_key: apiKey }, t('linkChecks.vtTestOk'))}>
                    {busy === 'test_virustotal_key' ? t('linkChecks.saving') : t('linkChecks.vtTest')}
                </button>
                {status.has_key && (
                    <button type="button" className="btn btn-ghost" disabled={busy !== ''}
                        onClick={() => window.confirm(t('linkChecks.vtRemoveKeyConfirm')) && post('save_virustotal_settings', { ...form, enabled: false, clear_key: true }, t('linkChecks.saved'))}>
                        {t('linkChecks.vtRemoveKey')}
                    </button>
                )}
            </div>

            <div>
                <div className="text-sm font-semibold mb-2" style={{ color: 'var(--color-text-primary)' }}>{t('linkChecks.vtFlaggedTitle')}</div>
                {flagged.length === 0 ? (
                    <p className="text-xs" style={muted}>{t('linkChecks.vtNoneFlagged')}</p>
                ) : (
                    <div className="overflow-x-auto rounded-lg border" style={{ borderColor: 'var(--color-border)' }}>
                        <table className="w-full text-sm" style={{ borderCollapse: 'collapse' }}>
                            <tbody>
                                {flagged.map((row) => (
                                    <tr key={row.domain} style={{ borderTop: '1px solid var(--color-border)' }}>
                                        <td style={{ padding: '8px 10px' }} className="font-mono text-xs">
                                            <a href={`https://www.virustotal.com/gui/domain/${encodeURIComponent(row.domain)}`} target="_blank" rel="noopener noreferrer" style={{ color: 'var(--color-primary)' }}>{row.domain}</a>
                                        </td>
                                        <td style={{ padding: '8px 10px' }} className="whitespace-nowrap">
                                            <span className="badge badge-danger">{t('linkChecks.vtBadge', { count: row.malicious, total: row.engines })}</span>
                                        </td>
                                        <td style={{ padding: '8px 10px', color: 'var(--color-text-secondary)' }} className="text-xs">
                                            {(row.flagged_by || []).slice(0, 5).join(', ')}
                                        </td>
                                        <td style={{ padding: '8px 10px', color: 'var(--color-text-secondary)' }} className="text-xs">
                                            {t('linkChecks.vtUsedBy', { names: (row.used_by || []).join(', ') })}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </div>
    );
}
