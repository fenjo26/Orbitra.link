import React, { useState, useEffect } from 'react';
import { X, Save, Copy, Check } from 'lucide-react';
import { copyToClipboard as copyUtil } from '../utils/clipboard';
import { useLanguage } from '../contexts/LanguageContext';
import { cachedGet, cachedPost } from '../utils/apiCache';

const AffiliateNetworkEditor = ({ networkId, onClose, postbackKey }) => {
    const { t } = useLanguage();
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [templates, setTemplates] = useState([]);
    const [copied, setCopied] = useState(false);
    const [copiedMacro, setCopiedMacro] = useState('');
    const [activeTab, setActiveTab] = useState('general');
    const [formData, setFormData] = useState({
        name: '',
        template: 'generic',
        offer_params: '&subid={subid}',
        postback_url: '',
        notes: '',
        state: 'active'
    });

    useEffect(() => {
        fetchTemplates();
        if (networkId) {
            fetchNetwork();
        }
    }, [networkId]);

    // Prefill the postback URL once templates and the postback key are
    // available: new networks get the recommended default, legacy networks
    // with an empty stored URL get their template's URL. Waits for
    // postbackKey so the fallback demo key is never silently baked in.
    useEffect(() => {
        if (loading || !postbackKey || !templates.length) return;
        setFormData(prev => prev.postback_url ? prev : {
            ...prev,
            postback_url: buildPostbackUrl(templates.find(t => t.name === prev.template))
        });
    }, [templates, loading, postbackKey]);

    const fetchTemplates = async () => {
        try {
            const { data } = await cachedGet('affiliate_network_templates', {}, 60000); // Cache templates for 1 minute
            if (data.status === 'success') {
                setTemplates(data.data);
            }
        } catch (err) {
            console.error(err);
        }
    };

    const fetchNetwork = async () => {
        setLoading(true);
        try {
            const { data } = await cachedGet('get_affiliate_network', { id: networkId });
            if (data.status === 'success') {
                setFormData({
                    name: data.data.name || '',
                    template: data.data.template || 'generic',
                    offer_params: data.data.offer_params || '',
                    postback_url: data.data.postback_url || '',
                    notes: data.data.notes || '',
                    state: data.data.state || 'active'
                });
            }
        } catch (err) {
            console.error(err);
        } finally {
            setLoading(false);
        }
    };

    const getGenericPostbackUrl = () => {
        const protocol = window.location.protocol;
        const host = window.location.host;
        const key = postbackKey || 'fd12e72';
        return `${protocol}//${host}/${key}/postback?subid={subid}&status={status}&payout={payout}&tid={tid}`;
    };

    // tid = the network's transaction/deposit id. With it every deposit on a
    // click is its own conversion (summed in reports) and a re-delivered
    // postback updates its row instead of adding one. Without it the click
    // keeps one conversion and each postback overwrites its payout.
    const TID_RE = /[?&]tid=/i;
    const postbackHasTid = TID_RE.test(formData.postback_url || '');
    const setRepeatDeposits = (on) => {
        const url = formData.postback_url || getGenericPostbackUrl();
        let next = url;
        if (on && !TID_RE.test(url)) {
            next = url + (url.includes('?') ? '&' : '?') + 'tid={tid}';
        } else if (!on) {
            next = url.replace(/([?&])tid=[^&]*(&?)/i, (m, sep, tail) => (tail ? sep : ''));
        }
        setFormData({ ...formData, postback_url: next });
    };

    const buildPostbackUrl = (templateObj) => {
        const protocol = window.location.protocol;
        const host = window.location.host;
        const key = postbackKey || 'fd12e72';
        const tpl = templateObj?.postback_url_template;
        if (tpl) {
            return tpl
                .replace(/^https?:\/\/\{domain\}/, `${protocol}//${host}`)
                .replace(/\{domain\}/g, host)
                .replace(/\{postback_key\}/g, key);
        }
        return getGenericPostbackUrl();
    };

    const handleTemplateChange = (templateName) => {
        const template = templates.find(t => t.name === templateName);
        if (template) {
            setFormData({
                ...formData,
                template: templateName,
                offer_params: template.offer_params_template || '',
                postback_url: buildPostbackUrl(template),
                notes: (template.notes_template && template.notes_template.startsWith('tpl.')) ? t(template.notes_template) : (template.notes_template || '')
            });
        }
    };

    const useNetworkTemplate = () => {
        const template = templates.find(t => t.name === formData.template);
        if (!template) return;

        setFormData(prev => ({
            ...prev,
            postback_url: buildPostbackUrl(template),
            offer_params: template.offer_params_template || prev.offer_params
        }));
    };

    const useGenericTemplate = () => {
        setFormData(prev => ({
            ...prev,
            postback_url: getGenericPostbackUrl(),
            offer_params: '&subid={subid}'
        }));
    };

    const handleSave = async () => {
        if (!formData.name) {
            alert(t('botSettings.fillName'));
            return;
        }

        setSaving(true);
        try {
            const payload = { ...formData };
            if (networkId) {
                payload.id = networkId;
            }

            const res = await cachedPost('affiliate_networks', payload);
            if (res.data.status === 'success') {
                onClose(true);
            } else {
                alert(t('offerEditor.saveError') + ' ' + res.data.message);
            }
        } catch {
            alert(t('offerEditor.networkError'));
        } finally {
            setSaving(false);
        }
    };

    // Delegates to the shared helper: navigator.clipboard is unavailable on
    // plain-HTTP/IP installs, where execCommand provides the fallback.
    const copyToClipboard = async (text) => {
        const ok = await copyUtil(text);
        if (ok) {
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        }
    };

    const handleCopyMacro = async (macro) => {
        const ok = await copyUtil(macro);
        if (ok) {
            setCopiedMacro(macro);
            setTimeout(() => setCopiedMacro(''), 1500);
        }
    };

    // Available macros for offer params
    const availableMacros = [
        { macro: '{subid}', description: t('networkEditor.macroSubid') },
        { macro: '{ip}', description: t('networkEditor.macroIp') },
        { macro: '{user_agent}', description: 'User Agent' },
        { macro: '{country}', description: t('networkEditor.macroCountry') },
        { macro: '{device}', description: t('networkEditor.macroDevice') },
        { macro: '{referer}', description: t('networkEditor.macroReferer') },
        { macro: '{exit_url}', description: t('networkEditor.macroExitUrl', 'Exit page (where the visitor clicked)') },
        { macro: '{entry_url}', description: t('networkEditor.macroEntryUrl', 'Entry page (first page of the visit)') },
        { macro: '{tracker_campaign_name}', description: t('networkEditor.macroTrackerCampaignName', 'Campaign name in the tracker') },
        { macro: '{tracker_campaign_id}', description: t('networkEditor.macroTrackerCampaignId', 'Campaign ID in the tracker') },
        { macro: '{keyword}', description: t('networkEditor.macroKeyword') },
        { macro: '{cost}', description: t('networkEditor.macroCost') },
        { macro: '{external_id}', description: t('networkEditor.macroExternalId') },
        { macro: '{creative_id}', description: t('networkEditor.macroCreative') },
        { macro: '{ad_campaign_id}', description: t('networkEditor.macroAdCampaign') },
    ];

    return (
        <div className="modal-overlay">
            <div
                className="modal-content"
                style={{
                    maxWidth: '700px',
                    /* Flex column pins header/footer; only the body scrolls —
                       the base class scrolls the whole card, hiding Save below
                       the fold on short screens. */
                    display: 'flex',
                    flexDirection: 'column',
                    overflow: 'hidden',
                    padding: 0
                }}
            >
                {/* Header */}
                <div className="modal-header px-6 pt-5" style={{ flexShrink: 0 }}>
                    <h2 className="modal-title">
                        {networkId ? `${t('networks.title')}: ${formData.name}` : t('networks.title')}
                    </h2>
                    <button onClick={() => onClose(false)} className="action-btn">
                        <X className="w-5 h-5" />
                    </button>
                </div>

                {/* Tabs — OfferEditor's tab row pattern */}
                <div className="flex px-6 pt-1 gap-7" style={{ borderBottom: '1px solid var(--color-border)', flexShrink: 0 }}>
                    {[
                        { id: 'general', label: t('editor.general') },
                        { id: 'params', label: t('editor.params') },
                        { id: 'notes', label: t('editor.notes') }
                    ].map(tab => (
                        <button
                            key={tab.id}
                            type="button"
                            className="pb-3 px-1 font-semibold text-sm transition border-b-2 whitespace-nowrap"
                            style={{
                                borderColor: activeTab === tab.id ? 'var(--color-primary)' : 'transparent',
                                color: activeTab === tab.id ? 'var(--color-primary)' : 'var(--color-text-secondary)'
                            }}
                            onClick={() => setActiveTab(tab.id)}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>

                {/* Content — the only scrolling region */}
                <div className="flex-1 overflow-y-auto p-6">
                    {loading ? (
                        <div className="flex justify-center py-10">{t('common.loading')}</div>
                    ) : (
                        <div className="space-y-6">
                            {activeTab === 'general' && (<>
                            {/* Basic Settings */}
                            <div className="p-4 rounded border space-y-4" style={{ background: 'var(--color-bg-soft)', borderColor: 'var(--color-border)' }}>
                                <h3 className="font-medium pb-2" style={{ color: 'var(--color-text-primary)', borderBottom: '1px solid var(--color-border)' }}>{t('networkEditor.basicSettings')}</h3>

                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <label className="form-label">
                                            {t('networkEditor.nameLabel')}
                                        </label>
                                        <input
                                            type="text"
                                            value={formData.name}
                                            onChange={(e) => setFormData({ ...formData, name: e.target.value })}
                                            className="form-input"
                                            placeholder={t('networkEditor.namePlaceholder')}
                                        />
                                    </div>
                                    <div>
                                        <label className="form-label">
                                            {t('networkEditor.template')}
                                        </label>
                                        <select
                                            value={formData.template}
                                            onChange={(e) => handleTemplateChange(e.target.value)}
                                            className="form-select"
                                        >
                                            {templates.map((tmpl) => (
                                                <option key={tmpl.name} value={tmpl.name}>{t('tpl.net_' + tmpl.name, tmpl.display_name)}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>

                                <div>
                                    <label className="form-label">
                                        {t('networkEditor.status')}
                                    </label>
                                    <select
                                        value={formData.state}
                                        onChange={(e) => setFormData({ ...formData, state: e.target.value })}
                                        className="form-select"
                                    >
                                        <option value="active">{t('networkEditor.active')}</option>
                                        <option value="paused">{t('networkEditor.disabled')}</option>
                                    </select>
                                </div>
                            </div>

                            {/* Postback URL */}
                            <div className="p-4 rounded border space-y-3" style={{
                                background: 'color-mix(in srgb, var(--color-primary) 8%, transparent)',
                                borderColor: 'color-mix(in srgb, var(--color-primary) 30%, transparent)'
                            }}>
                                <div className="flex items-center justify-between gap-3">
                                    <h3 className="font-medium" style={{ color: 'var(--color-primary)' }}>
                                        {t('affiliateNetworks.postbackUrl', 'Postback URL')}
                                    </h3>
                                    <div className="flex items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={useNetworkTemplate}
                                            className="text-[11px] font-medium text-[var(--color-primary)] hover:underline"
                                            title={t('affiliateNetworks.resetToTemplate', 'Reset to Network Template')}
                                        >
                                            ↻ {t('affiliateNetworks.useNetworkTemplate', 'Network Template')}
                                        </button>
                                        <span className="text-[11px]" style={{ color: 'var(--color-text-muted)' }}>|</span>
                                        <button
                                            type="button"
                                            onClick={useGenericTemplate}
                                            className="text-[11px] font-medium hover:underline"
                                            style={{ color: 'var(--color-text-secondary)' }}
                                        >
                                            {t('affiliateNetworks.useGenericTemplate', 'Generic Postback')}
                                        </button>
                                    </div>
                                </div>
                                <p className="text-sm" style={{ color: 'var(--color-text-secondary)' }}>
                                    {t('networkEditor.postbackHint')}
                                </p>
                                <div className="flex items-center space-x-2">
                                    <input
                                        type="text"
                                        value={formData.postback_url}
                                        onChange={(e) => setFormData({ ...formData, postback_url: e.target.value })}
                                        className="form-input font-mono"
                                        placeholder={getGenericPostbackUrl()}
                                        spellCheck="false"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => copyToClipboard(formData.postback_url || getGenericPostbackUrl())}
                                        className="btn btn-secondary btn-icon"
                                        title={t('common.copy')}
                                        aria-label={t('common.copy')}
                                    >
                                        {copied ? <Check className="w-4 h-4" style={{ color: 'var(--color-success)' }} /> : <Copy className="w-4 h-4" />}
                                    </button>
                                </div>
                                <div className="text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                    <strong>{t('networkEditor.postbackMacros')}</strong>{' '}
                                    {['{subid}', '{status}', '{payout}', '{tid}', '{currency}'].map((m, i) => (
                                        <React.Fragment key={m}>
                                            {i > 0 && ' · '}
                                            <code style={{ color: 'var(--color-primary)' }}>{m}</code>
                                        </React.Fragment>
                                    ))}
                                </div>
                                <div className="pt-2" style={{ borderTop: '1px solid var(--color-border)' }}>
                                    <label className="flex items-start gap-2 cursor-pointer text-sm" style={{ color: 'var(--color-text-primary)' }}>
                                        <input
                                            type="checkbox"
                                            className="mt-1"
                                            checked={postbackHasTid}
                                            onChange={(e) => setRepeatDeposits(e.target.checked)}
                                            data-testid="network-repeat-deposits"
                                        />
                                        <span>
                                            <strong>{t('networkEditor.repeatDepositsLabel')}</strong>
                                            <span className="block text-xs mt-1" style={{ color: 'var(--color-text-secondary)' }}>
                                                {t('networkEditor.repeatDepositsHint')}
                                            </span>
                                            {postbackHasTid && (
                                                <span className="block text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                                    {t('networkEditor.repeatDepositsMacroHint')}
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                </div>
                            </div>
                            </>)}

                            {activeTab === 'params' && (<>
                            {/* Offer Parameters */}
                            <div className="p-4 rounded border space-y-4" style={{ background: 'var(--color-bg-soft)', borderColor: 'var(--color-border)' }}>
                                <h3 className="font-medium pb-2" style={{ color: 'var(--color-text-primary)', borderBottom: '1px solid var(--color-border)' }}>{t('affiliateNetworks.offerParams', 'Offer Parameters')}</h3>
                                <p className="text-sm" style={{ color: 'var(--color-text-secondary)' }}>
                                    {t('networkEditor.offerParamsDesc')}
                                </p>
                                <div>
                                    <label className="form-label">
                                        {t('networkEditor.offerParamsLabel')}
                                    </label>
                                    <input
                                        type="text"
                                        value={formData.offer_params}
                                        onChange={(e) => setFormData({ ...formData, offer_params: e.target.value })}
                                        className="form-input font-mono"
                                        placeholder="&subid={subid}&sub2={ip}"
                                    />
                                    <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                        {t('networkEditor.example')} &sub1={'{subid}'}&ip={'{ip}'}
                                    </p>
                                </div>

                                {/* Available Macros */}
                                <div>
                                    <label className="form-label mb-2">
                                        {t('networkEditor.availableMacros')}
                                    </label>
                                    <div className="grid grid-cols-2 gap-2">
                                        {availableMacros.map((m) => {
                                            const isThisCopied = copiedMacro === m.macro;
                                            return (
                                                <div
                                                    key={m.macro}
                                                    className="flex items-center justify-between px-2 py-1 rounded text-xs cursor-pointer transition-colors"
                                                    style={{
                                                        background: isThisCopied
                                                            ? 'color-mix(in srgb, var(--color-success) 12%, var(--color-bg-card))'
                                                            : 'var(--color-bg-card)',
                                                        border: `1px solid ${isThisCopied ? 'var(--color-success)' : 'var(--color-border)'}`
                                                    }}
                                                    onClick={() => handleCopyMacro(m.macro)}
                                                    title={t('common.copy')}
                                                >
                                                    <code style={{ color: isThisCopied ? 'var(--color-success)' : 'var(--color-primary)', fontWeight: isThisCopied ? 600 : undefined }}>{m.macro}</code>
                                                    <span style={{ color: isThisCopied ? 'var(--color-success)' : 'var(--color-text-muted)' }}>
                                                        {isThisCopied ? t('common.copied') : m.description}
                                                    </span>
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            </div>
                            </>)}

                            {activeTab === 'notes' && (<>
                            {/* Notes */}
                            <div className="p-4 rounded border space-y-4" style={{ background: 'var(--color-bg-soft)', borderColor: 'var(--color-border)' }}>
                                <h3 className="font-medium pb-2" style={{ color: 'var(--color-text-primary)', borderBottom: '1px solid var(--color-border)' }}>{t('networkEditor.notes')}</h3>
                                <textarea
                                    value={formData.notes}
                                    onChange={(e) => setFormData({ ...formData, notes: e.target.value })}
                                    className="form-input"
                                    rows={3}
                                    placeholder={t('networkEditor.notesPlaceholder')}
                                />
                            </div>
                            </>)}
                        </div>
                    )}
                </div>

                {/* Footer */}
                <div className="modal-footer px-6 pb-5" style={{ flexShrink: 0 }}>
                    <button onClick={() => onClose(false)} className="btn btn-secondary">
                        {t('common.cancel')}
                    </button>
                    <button onClick={handleSave} disabled={saving} className="btn btn-primary">
                        {saving ? t('common.saving') : t('common.save')}
                    </button>
                </div>
            </div>
        </div>
    );
};

export default AffiliateNetworkEditor;
