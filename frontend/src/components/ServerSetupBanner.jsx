import React, { useState, useEffect, useCallback } from 'react';
import { ShieldAlert, Copy, CheckCircle, RefreshCw, X } from 'lucide-react';
import axios from 'axios';
import { useLanguage } from '../contexts/LanguageContext';
import { copyToClipboard } from '../utils/clipboard';

const API_URL = '/api.php';
const DISMISS_KEY = 'orbitra_server_setup_dismissed';

const BACKPORT_KEY = 'orbitra_php_backport_ok';

// The running PHP against the php2shell advisory (server_setup_status →
// php_security). The panel's update cannot upgrade PHP (no root), so the
// commands live here with the other manual server steps — on the Update
// page's card only: version-only verdicts cry wolf at distro backports, so
// there is no dashboard banner, and "the fix is already in" hides the block
// for this exact PHP version.
const PhpSecurityBlock = ({ php, onRecheck, onHide, checking }) => {
    const { t } = useLanguage();
    const [copied, setCopied] = useState(false);
    const vars = { version: php.php_version, fixed: php.fixed_in || '', cves: (php.cves || []).join(', ') };
    const commands = (php.commands || []).join('\n');
    const copy = async () => {
        const ok = await copyToClipboard(commands);
        if (ok !== false) {
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        }
    };
    const codeStyle = {
        display: 'block', padding: '8px 10px', borderRadius: '8px', fontSize: '12px',
        background: 'var(--color-bg-card)', border: '1px solid var(--color-border)',
        color: 'var(--color-text-primary)', overflowX: 'auto', whiteSpace: 'pre', userSelect: 'all'
    };

    return (
        <div style={{ background: 'var(--color-warning-bg)', border: '1px solid var(--color-warning-border)', borderRadius: '16px', padding: '16px' }}>
            <div style={{ display: 'flex', alignItems: 'flex-start', gap: '12px', minWidth: 0 }}>
                <ShieldAlert className="w-6 h-6 flex-shrink-0" style={{ color: 'var(--color-warning)' }} />
                <div style={{ minWidth: 0, flex: 1 }}>
                    <div style={{ fontWeight: 600, color: 'var(--color-text-primary)' }}>
                        {t(`serverSetup.php.title_${php.level}`, vars)}
                    </div>
                    <p style={{ fontSize: '13px', color: 'var(--color-text-secondary)', marginTop: '4px', lineHeight: 1.55 }}>
                        {t(`serverSetup.php.text_${php.level}`, vars)}
                    </p>
                    <div style={{ display: 'flex', alignItems: 'stretch', gap: '8px', marginTop: '8px', flexWrap: 'wrap' }}>
                        <code style={{ ...codeStyle, flex: '1 1 320px', minWidth: 0 }}>{commands}</code>
                        <button type="button" onClick={copy} className="btn btn-secondary btn-sm">
                            {copied ? <CheckCircle className="w-4 h-4" /> : <Copy className="w-4 h-4" />}
                            <span>{copied ? t('serverSetup.copied') : t('serverSetup.copy')}</span>
                        </button>
                    </div>
                    {php.check_command && (
                        <>
                            <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '10px', lineHeight: 1.5 }}>
                                {t('serverSetup.php.backportHint')}
                            </p>
                            <code style={{ ...codeStyle, marginTop: '6px' }}>{php.check_command}</code>
                        </>
                    )}
                    <div style={{ display: 'flex', gap: '8px', marginTop: '10px', flexWrap: 'wrap', alignItems: 'center' }}>
                        <button type="button" onClick={onRecheck} disabled={checking} className="btn btn-primary btn-sm">
                            <RefreshCw className={`w-4 h-4 ${checking ? 'animate-spin' : ''}`} />
                            <span>{t('serverSetup.recheck')}</span>
                        </button>
                        {php.check_command && (
                            <button type="button" onClick={onHide} className="btn btn-ghost btn-sm">
                                {t('serverSetup.php.backportDone')}
                            </button>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
};

// The panel's update runs as the web user and cannot touch sudoers or install
// root helpers. When a release needs that (cli/server_setup.sh), this shows the
// one SSH command until the server reports the required setup version — in the
// dashboard banner stack (dismissible for the browser session only: it is a
// security step, it comes back) and on the Update page (never dismissible).
// Admins only; the endpoint answers 403 to everyone else.
const ServerSetupBanner = ({ variant = 'banner', onNavigate }) => {
    const { t } = useLanguage();
    const [status, setStatus] = useState(null);
    const [checking, setChecking] = useState(false);
    const [copied, setCopied] = useState(false);
    const [stillNeeded, setStillNeeded] = useState(false);
    const [backportOk, setBackportOk] = useState(() => {
        try { return localStorage.getItem(BACKPORT_KEY); } catch { return null; }
    });
    const [dismissed, setDismissed] = useState(() => {
        if (variant !== 'banner') return false;
        try { return sessionStorage.getItem(DISMISS_KEY) === '1'; } catch { return false; }
    });

    const load = useCallback(async (manual = false) => {
        setChecking(true);
        try {
            const res = await axios.get(`${API_URL}?action=server_setup_status`);
            if (res.data.status === 'success') {
                setStatus(res.data.data);
                setStillNeeded(manual && res.data.data?.state === 'needed');
            }
        } catch {
            // Not an admin, or the check failed: render nothing.
        } finally {
            setChecking(false);
        }
    }, []);

    useEffect(() => { load(); }, [load]);

    if (dismissed || !status) return null;

    const php = variant === 'card' && status.php_security && status.php_security.level !== 'ok'
        && (status.php_security.commands || []).length > 0
        && backportOk !== status.php_security.php_version ? status.php_security : null;
    const hidePhp = () => {
        try { localStorage.setItem(BACKPORT_KEY, php.php_version); } catch { /* private mode */ }
        setBackportOk(php.php_version);
    };
    const phpBlock = php
        ? <PhpSecurityBlock php={php} onRecheck={() => load(true)} onHide={hidePhp} checking={checking} />
        : null;

    if (status.state !== 'needed') {
        if (phpBlock) return phpBlock;
        if (variant === 'card' && status.state === 'ok') {
            return (
                <div className="page-card" title={`setup v${status.installed}`} style={{ display: 'flex', alignItems: 'center', gap: '10px' }}>
                    <CheckCircle className="w-5 h-5" style={{ color: 'var(--color-success)' }} />
                    <span style={{ fontSize: '14px', color: 'var(--color-text-secondary)' }}>
                        {t('serverSetup.ok')}
                    </span>
                </div>
            );
        }
        return null;
    }

    const copy = async () => {
        const ok = await copyToClipboard(status.command);
        if (ok !== false) {
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        }
    };

    // v2's only new step (nginx limits) is a recommendation: a server that
    // already ran v1 is fully functional, so the wording must inform, not
    // alarm. Everything security-related keeps the original texts.
    const recommended = status.severity === 'recommended';
    // reason=background: the server already ran the current setup version,
    // but its background tasks are provably broken (cron gone, jobs missing,
    // daemon down, or no heartbeat past the grace window) — its own text,
    // because "this version needs a change" would be a lie there. The
    // missing-key guard covers a bundle that predates the locales entry.
    const textBackground = t('serverSetup.textBackground');
    const hasBackgroundText = status.reason === 'background' && textBackground !== 'serverSetup.textBackground';

    const body = (
        <div style={{ display: 'flex', alignItems: 'flex-start', gap: '12px', minWidth: 0 }}>
            <ShieldAlert className="w-6 h-6 flex-shrink-0" style={{ color: 'var(--color-warning)' }} />
            <div style={{ minWidth: 0, flex: 1 }}>
                <div style={{ fontWeight: 600, color: 'var(--color-text-primary)' }}>
                    {recommended ? t('serverSetup.titleRecommended') : t('serverSetup.title')}
                </div>
                <p style={{ fontSize: '13px', color: 'var(--color-text-secondary)', marginTop: '4px', lineHeight: 1.55 }}>
                    {status.legacy_rules
                        ? t('serverSetup.textLegacy')
                        : (hasBackgroundText
                            ? textBackground
                            : (recommended ? t('serverSetup.textRecommended') : t('serverSetup.text')))}
                </p>
                <ol style={{ fontSize: '13px', color: 'var(--color-text-secondary)', margin: '8px 0 0 18px', listStyle: 'decimal', lineHeight: 1.6 }}>
                    <li>{t('serverSetup.step1')}</li>
                    <li>{t('serverSetup.step2')}</li>
                </ol>
                <div style={{ display: 'flex', alignItems: 'stretch', gap: '8px', marginTop: '8px', flexWrap: 'wrap' }}>
                    <code style={{
                        flex: '1 1 320px', minWidth: 0, padding: '8px 10px', borderRadius: '8px', fontSize: '12px',
                        background: 'var(--color-bg-card)', border: '1px solid var(--color-border)',
                        color: 'var(--color-text-primary)', overflowX: 'auto', whiteSpace: 'nowrap', userSelect: 'all'
                    }}>{status.command}</code>
                    <button type="button" onClick={copy} className="btn btn-secondary btn-sm">
                        {copied ? <CheckCircle className="w-4 h-4" /> : <Copy className="w-4 h-4" />}
                        <span>{copied ? t('serverSetup.copied') : t('serverSetup.copy')}</span>
                    </button>
                </div>
                <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '8px', lineHeight: 1.5 }}>
                    {t('serverSetup.step3')}
                </p>
                <div style={{ display: 'flex', gap: '8px', marginTop: '10px', flexWrap: 'wrap', alignItems: 'center' }}>
                    <button type="button" onClick={() => load(true)} disabled={checking} className="btn btn-primary btn-sm">
                        <RefreshCw className={`w-4 h-4 ${checking ? 'animate-spin' : ''}`} />
                        <span>{t('serverSetup.recheck')}</span>
                    </button>
                    {variant === 'banner' && onNavigate && (
                        <button type="button" onClick={onNavigate} className="btn btn-ghost btn-sm">
                            {t('serverSetup.moreOnUpdatePage')}
                        </button>
                    )}
                    {stillNeeded && !checking && (
                        <span style={{ fontSize: '12px', color: 'var(--color-warning)' }}>{t('serverSetup.stillNeeded')}</span>
                    )}
                </div>
            </div>
        </div>
    );

    if (variant === 'card') {
        return (
            <>
                <div style={{ background: 'var(--color-warning-bg)', border: '1px solid var(--color-warning-border)', borderRadius: '16px', padding: '16px' }}>
                    {body}
                </div>
                {phpBlock}
            </>
        );
    }

    return (
        <div className="mb-4 bg-[var(--color-warning-bg)] border border-[var(--color-warning-border)] rounded-lg p-4 flex items-start justify-between gap-3">
            {body}
            <button
                onClick={() => {
                    setDismissed(true);
                    try { sessionStorage.setItem(DISMISS_KEY, '1'); } catch { /* private mode */ }
                }}
                aria-label={t('common.close')}
                className="p-1 hover:bg-[var(--color-bg-hover)] rounded flex-shrink-0"
            >
                <X className="w-5 h-5 text-[var(--color-warning)]" />
            </button>
        </div>
    );
};

export default ServerSetupBanner;
