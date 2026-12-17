import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Copy, CheckCircle2, AlertTriangle, XCircle, Info, ExternalLink, Search, Database } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { copyToClipboard } from '../utils/clipboard';

const API_URL = '/api.php';

// Outside the component: a component declared inside would be a new type on
// every render, remounting its children (the URL field would lose focus on
// each keystroke).
function Step({ n, title, hint, children }) {
    return (
        <div style={{ border: '1px solid var(--color-border)', borderRadius: 14, padding: 16 }}>
            <div style={{ display: 'flex', gap: 10, alignItems: 'baseline' }}>
                <span style={{ fontWeight: 700, color: 'var(--color-primary)' }}>{n}</span>
                <div style={{ flex: 1, minWidth: 0 }}>
                    <div style={{ fontWeight: 600, fontSize: 14, color: 'var(--color-text-primary)' }}>{title}</div>
                    {hint && <div style={{ fontSize: 12.5, color: 'var(--color-text-muted)', marginTop: 4, lineHeight: 1.5 }}>{hint}</div>}
                </div>
            </div>
            {children && <div style={{ marginTop: 12 }}>{children}</div>}
        </div>
    );
}

function CodeBlock({ code, copied, onCopy, copyLabel, copiedLabel }) {
    return (
        <div style={{ position: 'relative' }}>
            <pre style={{ margin: 0, padding: '12px 14px', paddingRight: 120, borderRadius: 10, background: 'var(--color-bg-soft)', border: '1px solid var(--color-border)', fontSize: 12, lineHeight: 1.55, overflowX: 'auto', whiteSpace: 'pre' }}>{code}</pre>
            <button type="button" className="btn btn-secondary btn-sm" style={{ position: 'absolute', top: 8, right: 8 }} onClick={onCopy}>
                {copied ? <CheckCircle2 size={14} /> : <Copy size={14} />} {copied ? copiedLabel : copyLabel}
            </button>
        </div>
    );
}

/**
 * Orbitra Pixel (Integrations → Tracking & Sites): tracking.js presented as
 * the tracker's own pixel. Pick a campaign → see what the pixel switches on →
 * copy the code for every page and for the thank-you page → check a page.
 * Server side: core/OrbitraPixel.php (summary, page check), tracking.js.
 */
export default function OrbitraPixelPanel({ onOpenVault }) {
    const { t } = useLanguage();
    const [campaigns, setCampaigns] = useState([]);
    const [campaignId, setCampaignId] = useState('');
    const [summary, setSummary] = useState(null);
    const [loading, setLoading] = useState(false);
    const [copied, setCopied] = useState('');
    const [checkUrl, setCheckUrl] = useState('');
    const [checking, setChecking] = useState(false);
    const [checkResult, setCheckResult] = useState(null);

    useEffect(() => {
        axios.get(`${API_URL}?action=campaigns_simple`)
            .then(res => { if (res.data?.status === 'success') setCampaigns(res.data.data || []); })
            .catch(() => {});
    }, []);

    useEffect(() => {
        setSummary(null);
        setCheckResult(null);
        if (!campaignId) return;
        setLoading(true);
        axios.get(`${API_URL}?action=orbitra_pixel_summary&campaign_id=${encodeURIComponent(campaignId)}`)
            .then(res => { if (res.data?.status === 'success') setSummary(res.data.data); })
            .catch(() => {})
            .finally(() => setLoading(false));
    }, [campaignId]);

    // The campaign's own tracking domain when it has one: the script then
    // runs on the same host as the campaign links.
    const base = summary?.campaign?.domain ? `https://${summary.campaign.domain}` : window.location.origin;
    const token = summary?.campaign?.token || '';

    const codeMain = useMemo(() => `<!-- Orbitra Pixel -->
<script>
  var orbitra_db_url = '${base}';
  var orbitra_campaign_token = '${token}';
</script>
<script src="${base}/tracking.js"></script>`, [base, token]);

    const codeThankYou = useMemo(() => `<!-- Orbitra Pixel: thank-you page -->
<script>
  var orbitra_db_url = '${base}';
  var orbitra_campaign_token = '${token}';
  var orbitra_conversion = 'lead';
</script>
<script src="${base}/tracking.js"></script>`, [base, token]);

    const codeButton = `<a href="{offer}" data-orbitra-offer>${t('orbitraPixel.buttonText')}</a>`;

    const copy = async (key, text) => {
        await copyToClipboard(text);
        setCopied(key);
        setTimeout(() => setCopied(''), 1800);
    };

    const runCheck = async () => {
        if (!checkUrl.trim() || !campaignId) return;
        setChecking(true);
        setCheckResult(null);
        try {
            const res = await axios.post(`${API_URL}?action=orbitra_pixel_check`, { campaign_id: Number(campaignId), url: checkUrl.trim() });
            setCheckResult(res.data?.status === 'success' ? res.data.data : { error: 'unreachable', error_detail: res.data?.message || '' });
        } catch (err) {
            setCheckResult({ error: 'unreachable', error_detail: err.response?.data?.message || err.message });
        } finally {
            setChecking(false);
        }
    };

    const browserPixels = (summary?.pixels || []).filter(p => p.browser);
    const otherPixels = (summary?.pixels || []).filter(p => !p.browser);

    const stateIcon = (state) => {
        if (state === 'ok') return <CheckCircle2 size={16} style={{ color: 'var(--color-success)', flexShrink: 0 }} />;
        if (state === 'warn') return <AlertTriangle size={16} style={{ color: 'var(--color-warning)', flexShrink: 0 }} />;
        if (state === 'fail') return <XCircle size={16} style={{ color: 'var(--color-danger)', flexShrink: 0 }} />;
        return <Info size={16} style={{ color: 'var(--color-text-muted)', flexShrink: 0 }} />;
    };

    const checkText = (c) => {
        const key = `orbitraPixel.check_${c.key}`;
        return t(key, { value: c.value || '' });
    };

    return (
        <div style={{ padding: '20px 24px', display: 'flex', flexDirection: 'column', gap: 14, overflow: 'auto' }}>
            {/* What it is — in plain words */}
            <div style={{ borderRadius: 14, padding: 16, background: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                <div style={{ fontWeight: 600, fontSize: 14, color: 'var(--color-text-primary)', marginBottom: 8 }}>{t('orbitraPixel.whatTitle')}</div>
                <ul style={{ margin: 0, paddingLeft: 18, fontSize: 13, color: 'var(--color-text-secondary)', lineHeight: 1.7 }}>
                    <li>{t('orbitraPixel.what1')}</li>
                    <li>{t('orbitraPixel.what2')}</li>
                    <li>{t('orbitraPixel.what3')}</li>
                    <li>{t('orbitraPixel.what4')}</li>
                </ul>
                <div style={{ fontSize: 12.5, color: 'var(--color-text-muted)', marginTop: 10, lineHeight: 1.5 }}>{t('orbitraPixel.whenNeeded')}</div>
            </div>

            <Step n="1" title={t('orbitraPixel.step1')} hint={t('orbitraPixel.step1Hint')}>
                <select className="form-select" value={campaignId} onChange={e => setCampaignId(e.target.value)}>
                    <option value="">{t('orbitraPixel.chooseCampaign')}</option>
                    {campaigns.map(c => (
                        <option key={c.id} value={c.id}>#{c.id} {c.name}{c.domain_name ? ` · ${c.domain_name}` : ''}</option>
                    ))}
                </select>
                {loading && <div style={{ fontSize: 12.5, color: 'var(--color-text-muted)', marginTop: 8 }}>{t('orbitraPixel.loading')}</div>}
                {summary && (
                    <div style={{ marginTop: 12, display: 'flex', flexDirection: 'column', gap: 8, fontSize: 13 }}>
                        <div style={{ fontWeight: 600, color: 'var(--color-text-primary)' }}>{t('orbitraPixel.onForCampaign')}</div>
                        {browserPixels.map(p => (
                            <div key={p.type + p.pixel_id} style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                                {stateIcon('ok')}
                                <span>{p.type === 'tiktok' ? 'TikTok' : 'Meta'} <code>{p.pixel_id}</code>{p.name ? ` — ${p.name}` : ''}{p.capi ? ` · ${t('orbitraPixel.plusCapi')}` : ''}</span>
                            </div>
                        ))}
                        {summary.link_params?.length > 0 && (
                            <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                                {stateIcon('ok')}
                                <span>{t('orbitraPixel.linkPixel', { param: summary.link_params.join(', ') })}</span>
                            </div>
                        )}
                        {browserPixels.length === 0 && (
                            <div style={{ display: 'flex', gap: 8, alignItems: 'flex-start' }}>
                                {stateIcon('warn')}
                                <span>
                                    {otherPixels.length > 0 ? t('orbitraPixel.noBrowserButCapi') : t('orbitraPixel.noBrowser')}
                                    {onOpenVault && (
                                        <button type="button" className="btn btn-secondary btn-sm" style={{ marginLeft: 8 }} onClick={onOpenVault}>
                                            <Database size={13} /> {t('orbitraPixel.openVault')}
                                        </button>
                                    )}
                                </span>
                            </div>
                        )}
                        <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                            {stateIcon(summary.replay ? 'ok' : 'info')}
                            <span>{summary.replay ? t('orbitraPixel.replayOn') : t('orbitraPixel.replayOff')}</span>
                        </div>
                        <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                            {stateIcon(summary.popup ? 'ok' : 'info')}
                            <span>{summary.popup ? t('orbitraPixel.popupOn') : t('orbitraPixel.popupOff')}</span>
                        </div>
                    </div>
                )}
            </Step>

            {summary && (
                <>
                    <Step n="2" title={t('orbitraPixel.step2')} hint={t('orbitraPixel.step2Hint')}>
                        <CodeBlock code={codeMain} copied={copied === 'main'} onCopy={() => copy('main', codeMain)} copyLabel={t('orbitraPixel.copy')} copiedLabel={t('orbitraPixel.copied')} />
                        <div style={{ fontSize: 12.5, color: 'var(--color-text-muted)', marginTop: 10, lineHeight: 1.5 }}>{t('orbitraPixel.buttonHint')}</div>
                        <div style={{ marginTop: 8 }}><CodeBlock code={codeButton} copied={copied === 'button'} onCopy={() => copy('button', codeButton)} copyLabel={t('orbitraPixel.copy')} copiedLabel={t('orbitraPixel.copied')} /></div>
                    </Step>

                    <Step n="3" title={t('orbitraPixel.step3')} hint={t('orbitraPixel.step3Hint')}>
                        <CodeBlock code={codeThankYou} copied={copied === 'ty'} onCopy={() => copy('ty', codeThankYou)} copyLabel={t('orbitraPixel.copy')} copiedLabel={t('orbitraPixel.copied')} />
                        <div style={{ fontSize: 12.5, color: 'var(--color-text-muted)', marginTop: 10, lineHeight: 1.5 }}>{t('orbitraPixel.step3Other')}</div>
                    </Step>

                    <Step n="4" title={t('orbitraPixel.step4')} hint={t('orbitraPixel.step4Hint')}>
                        <div style={{ display: 'flex', gap: 8 }}>
                            <input className="form-input" placeholder="https://my-landing.com/" value={checkUrl}
                                onChange={e => setCheckUrl(e.target.value)} onKeyDown={e => { if (e.key === 'Enter') runCheck(); }} />
                            <button className="btn btn-primary" disabled={checking || !checkUrl.trim()} onClick={runCheck}>
                                <Search size={14} /> {checking ? t('orbitraPixel.checking') : t('orbitraPixel.check')}
                            </button>
                        </div>
                        {checkResult && (
                            <div style={{ marginTop: 12, display: 'flex', flexDirection: 'column', gap: 8, fontSize: 13 }}>
                                {checkResult.error ? (
                                    <div style={{ display: 'flex', gap: 8, alignItems: 'flex-start' }}>
                                        {stateIcon('fail')}
                                        <span>{t(`orbitraPixel.err_${checkResult.error}`)}{checkResult.error_detail ? ` (${checkResult.error_detail})` : ''}</span>
                                    </div>
                                ) : (
                                    <>
                                        <div style={{ fontWeight: 600, color: checkResult.ok ? 'var(--color-success)' : 'var(--color-danger)' }}>
                                            {checkResult.ok ? t('orbitraPixel.checkAllGood') : t('orbitraPixel.checkProblems')}
                                        </div>
                                        {checkResult.checks.map((c, i) => (
                                            <div key={i} style={{ display: 'flex', gap: 8, alignItems: 'flex-start' }}>
                                                {stateIcon(c.state)}
                                                <span>{checkText(c)}</span>
                                            </div>
                                        ))}
                                        <div style={{ fontSize: 12, color: 'var(--color-text-muted)' }}>
                                            {t('orbitraPixel.checkNote')}{' '}
                                            <a href={checkResult.final_url} target="_blank" rel="noreferrer">{t('orbitraPixel.openPage')} <ExternalLink size={11} /></a>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}
                    </Step>
                </>
            )}
        </div>
    );
}
