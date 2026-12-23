import React, { useState, useEffect } from 'react';
import { Save, Key } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import CurrencySettings from './CurrencySettings';

const API_URL = '/api.php';

const GeneralSettings = () => {
    const { t } = useLanguage();
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [message, setMessage] = useState({ text: '', type: '' });

    const [settings, setSettings] = useState({
        postback_key: '',
        currency: 'USD',
        fx_rates_manual_json: '',
        allow_php_landings: '1',
        php_landing_timeout: '3',
        server_ip_override: '',
    });

    const [savedCurrency, setSavedCurrency] = useState('USD');
    const [rateValid, setRateValid] = useState(true);

    useEffect(() => {
        fetch(`${API_URL}?action=global_settings`)
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success' && data.data) {
                    setSettings(prev => ({ ...prev, ...data.data }));
                    setSavedCurrency(data.data.currency || 'USD');
                }
                setLoading(false);
            })
            .catch(() => setLoading(false));
    }, []);

    const handleChange = (e) => {
        const { name, value } = e.target;
        setSettings(prev => ({ ...prev, [name]: value }));
    };

    const handleSave = async () => {
        setSaving(true);
        setMessage({ text: '', type: '' });
        try {
            const res = await fetch(`${API_URL}?action=global_settings`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    settings: {
                        postback_key: settings.postback_key,
                        currency: settings.currency,
                        fx_rates_manual_json: settings.fx_rates_manual_json || '',
                        allow_php_landings: settings.allow_php_landings,
                        php_landing_timeout: settings.php_landing_timeout,
                        server_ip_override: settings.server_ip_override,
                    }
                })
            });
            const data = await res.json();
            if (data.status === 'success') {
                // A changed currency reaches the money cells and the charts now
                // (App refetches global_settings), not after a reload.
                setSavedCurrency(settings.currency);
                window.dispatchEvent(new CustomEvent('orbitra:global-settings-changed'));
                setMessage({ text: t('generalSettings.saveSuccess'), type: 'success' });
            } else {
                setMessage({
                    text: data.code === 'currency_rate_required' ? t('generalSettings.rateNone')
                        : data.code === 'currency_unit_too_large' ? t('generalSettings.unitTooLarge') : data.message || t('generalSettings.saveError'),
                    type: 'error'
                });
            }
        } catch {
            setMessage({ text: t('generalSettings.networkError'), type: 'error' });
        } finally {
            setSaving(false);
        }
    };

    if (loading) {
        return (
            <div className="page-card">
                <p style={{ color: 'var(--color-text-muted)' }}>{t('common.loading')}</p>
            </div>
        );
    }

    return (
        <div className="page-card">
            <div className="page-header" style={{ borderBottom: 'none', paddingBottom: 0, marginBottom: 0 }}>
                <h3 className="page-title" style={{ margin: 0 }}>{t('generalSettings.title')}</h3>
            </div>

            <div style={{ marginTop: '24px', maxWidth: '480px' }}>
                {message.text && (
                    <div className={`alert ${message.type === 'success' ? 'alert-success' : 'alert-danger'}`} style={{ marginBottom: '16px' }}>
                        {message.text}
                    </div>
                )}

                <div style={{ display: 'flex', flexDirection: 'column', gap: '20px' }}>
                    <div>
                        <label className="form-label">{t('generalSettings.postbackKey')}</label>
                        <div className="relative">
                            <Key className="absolute left-4 top-1/2 -translate-y-1/2 h-5 w-5 text-[var(--color-text-muted)] pointer-events-none" />
                            <input
                                type="text"
                                name="postback_key"
                                value={settings.postback_key || ''}
                                onChange={handleChange}
                                className="form-input pl-12"
                            />
                        </div>
                        <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '6px' }}>
                            {t('generalSettings.postbackKeyHint')}
                        </p>
                    </div>

                    <CurrencySettings
                        currency={settings.currency}
                        saved={savedCurrency}
                        ratesJson={settings.fx_rates_manual_json}
                        onChange={(patch) => setSettings(prev => ({ ...prev, ...patch }))}
                        onValid={setRateValid}
                    />
                </div>

                {/* PHP landings run uploaded code in the web root, so the switch
                    says what it costs rather than just what it does. */}
                <div style={{ marginTop: '24px', paddingTop: '20px', borderTop: '1px solid var(--color-border)' }}>
                    <label className="flex items-start gap-2" style={{ cursor: 'pointer' }}>
                        <input
                            type="checkbox"
                            name="allow_php_landings"
                            checked={String(settings.allow_php_landings) === '1'}
                            onChange={e => setSettings(prev => ({ ...prev, allow_php_landings: e.target.checked ? '1' : '0' }))}
                            style={{ marginTop: '3px' }}
                        />
                        <span>
                            <span style={{ fontWeight: 600 }}>{t('generalSettings.allowPhpLandings')}</span>
                            <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '4px', lineHeight: 1.55 }}>
                                {t('generalSettings.allowPhpLandingsHint')}
                            </p>
                        </span>
                    </label>

                    {String(settings.allow_php_landings) === '1' && (
                        <div style={{ marginTop: '14px', maxWidth: '260px' }}>
                            <label className="form-label">{t('generalSettings.phpLandingTimeout')}</label>
                            <input
                                type="number"
                                min="1"
                                max="9"
                                name="php_landing_timeout"
                                value={settings.php_landing_timeout || '3'}
                                onChange={handleChange}
                                className="form-input"
                            />
                            <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '6px', lineHeight: 1.55 }}>
                                {t('generalSettings.phpLandingTimeoutHint')}
                            </p>
                        </div>
                    )}
                </div>

                {/* Server IP Override - ORB-005 */}
                <div style={{ marginTop: '24px', paddingTop: '20px', borderTop: '1px solid var(--color-border)' }}>
                    <label className="form-label">{t('generalSettings.serverIpOverride')}</label>
                    <input
                        type="text"
                        name="server_ip_override"
                        value={settings.server_ip_override || ''}
                        onChange={handleChange}
                        className="form-input"
                        placeholder="1.2.3.4"
                    />
                    <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginTop: '6px', lineHeight: 1.55 }}>
                        {t('generalSettings.serverIpOverrideHint')}
                    </p>
                </div>
            </div>

            <div style={{ marginTop: '24px', display: 'flex', justifyContent: 'flex-end' }}>
                <button
                    onClick={handleSave}
                    disabled={saving || !rateValid}
                    className="btn btn-primary"
                >
                    <Save size={18} />
                    {saving ? t('common.saving') : t('common.save')}
                </button>
            </div>
        </div>
    );
};

export default GeneralSettings;