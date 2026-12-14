import React, { useState, useEffect } from 'react';
import axios from 'axios';
import { X, Save, Plus, Trash2, Info, Check } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { hourCycleOptions } from '../utils/timeFormat';

const API_URL = '/api.php';

// Templates are static per build — cached at module level so reopening the
// editor never refetches the list.
let cachedTrafficSourceTemplates = null;

const TrafficSourceEditor = ({ id, onClose, onSave, highlightSection }) => {
    const { t, language } = useLanguage();
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [saveSuccess, setSaveSuccess] = useState(false);
    const [savedId, setSavedId] = useState(null);
    const currentId = id || savedId;
    const [showEspHints, setShowEspHints] = useState(false);
    const [activeTab, setActiveTab] = useState('general');
    // "Fill in past clicks" reads the parameters as SAVED on the server, so it
    // is offered only while the form matches them.
    const [savedParamsKey, setSavedParamsKey] = useState(null);
    const [backfill, setBackfill] = useState(null); // {running, percent, updated, error, done}
    const [templates, setTemplates] = useState(cachedTrafficSourceTemplates || []);
    const [formData, setFormData] = useState({
        name: '',
        template: '',
        postback_url: '',
        postback_statuses: 'lead,sale',
        parameters: [],
        notes: '',
        state: 'active',
        url: '',
        http_status: 'unknown',
        last_checked: null,
        status_message: null
    });

    useEffect(() => {
        // Load templates (once per session — then served from the module cache)
        if (cachedTrafficSourceTemplates) {
            setTemplates(cachedTrafficSourceTemplates);
        } else {
            axios.get(`${API_URL}?action=traffic_source_templates`).then(res => {
                if (res.data.status === 'success') {
                    cachedTrafficSourceTemplates = res.data.data;
                    setTemplates(res.data.data);
                }
            });
        }

        // Load existing source if editing
        if (id) {
            setLoading(true);
            axios.get(`${API_URL}?action=get_traffic_source&id=${id}`).then(res => {
                if (res.data.status === 'success') {
                    const data = res.data.data;
                    setFormData({
                        name: data.name || '',
                        template: data.template || '',
                        postback_url: data.postback_url || '',
                        postback_statuses: data.postback_statuses || 'lead,sale',
                        parameters: data.parameters || [],
                        notes: data.notes || '',
                        state: data.state || 'active',
                        url: data.url || '',
                        http_status: data.http_status || 'unknown',
                        last_checked: data.last_checked || null,
                        status_message: data.status_message || null
                    });
                    setSavedParamsKey(JSON.stringify(data.parameters || []));
                }
                setLoading(false);
            });
        }
    }, [id]);

    // Cross-page opens (the reports' attribution banner) can ask for the
    // parameters tab directly: switch to it once the form has loaded and
    // flash the section so the missing macro is impossible to miss.
    useEffect(() => {
        if (highlightSection !== 'params' || loading) return;
        setActiveTab('params');
        const timer = setTimeout(() => {
            const el = document.getElementById('source-editor-params');
            if (el) {
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                el.classList.add('orbitra-highlight-flash');
                setTimeout(() => el.classList.remove('orbitra-highlight-flash'), 2400);
            }
        }, 120);
        return () => clearTimeout(timer);
    }, [highlightSection, loading]);

    const handleTemplateChange = (templateName) => {
        const template = templates.find(t => t.name === templateName);
        if (template) {
            setFormData(prev => ({
                ...prev,
                template: templateName,
                name: prev.name || template.display_name,
                postback_url: template.postback_url || '',
                parameters: template.parameters ? [...template.parameters] : []
            }));
        } else {
            setFormData(prev => ({
                ...prev,
                template: '',
                parameters: []
            }));
        }
    };

    const handleParameterChange = (index, field, value) => {
        const newParams = [...formData.parameters];
        newParams[index] = { ...newParams[index], [field]: value };
        setFormData(prev => ({ ...prev, parameters: newParams }));
    };

    const addParameter = () => {
        setFormData(prev => ({
            ...prev,
            parameters: [...prev.parameters, { alias: '', param: '', macro: '' }]
        }));
    };

    const removeParameter = (index) => {
        const newParams = formData.parameters.filter((_, i) => i !== index);
        setFormData(prev => ({ ...prev, parameters: newParams }));
    };

    const runBackfill = async () => {
        if (!currentId || (backfill && backfill.running)) return;
        let cursor = 0;
        let updated = 0;
        let failures = 0;
        setBackfill({ running: true, percent: 0, updated: 0 });
        for (;;) {
            try {
                const res = await axios.post(`${API_URL}?action=backfill_source_click_params`, { source_id: currentId, cursor });
                const body = res.data || {};
                if (body.status !== 'success') {
                    // A busy database answers "locked": the same window is retried.
                    if (body.retry && failures < 5) {
                        failures++;
                        await new Promise(r => setTimeout(r, 1500));
                        continue;
                    }
                    setBackfill({ running: false, updated, error: body.message || t('common.error') });
                    return;
                }
                failures = 0;
                const d = body.data || {};
                updated += Number(d.updated || 0);
                cursor = Number(d.cursor || cursor);
                const max = Number(d.max_rowid || 0);
                if (d.done || max <= 0) {
                    setBackfill({ running: false, done: true, updated });
                    return;
                }
                setBackfill({ running: true, percent: Math.min(99, Math.floor((cursor / max) * 100)), updated });
            } catch {
                if (failures < 5) {
                    failures++;
                    await new Promise(r => setTimeout(r, 1500));
                    continue;
                }
                setBackfill({ running: false, updated, error: t('common.error') });
                return;
            }
        }
    };

    const handleSubmit = async () => {
        if (loading || saving || saveSuccess) return;
        if (!formData.name) {
            alert(t('botSettings.fillName'));
            return;
        }

        try {
            setSaving(true);
            const payload = { ...formData, id: currentId };
            const res = await axios.post(`${API_URL}?action=traffic_sources`, payload);
            if (res.data.status !== 'success') {
                alert(res.data.message || t('common.error'));
                return;
            }
            // Pass {id} so callers (e.g. the campaign editor's "+") can select
            // the freshly created source instead of guessing by name.
            const saved = res.data.data || {};
            if (!currentId && saved.id) setSavedId(saved.id);
            setSavedParamsKey(JSON.stringify(formData.parameters || []));
            if (onSave) onSave(saved, false);
            // A green "Saved!" flash, and the editor stays open: the operator
            // closes it when done (the same choreography in every editor).
            setSaveSuccess(true);
            setTimeout(() => setSaveSuccess(false), 1000);
        } catch (error) {
            console.error('Error saving traffic source:', error);
            alert(t('common.error'));
        } finally {
            setSaving(false);
        }
    };

    const statusOptions = ['lead', 'sale', 'rejected', 'rebill', 'trash'];

    const ESP_HINTS = [
        { esp: 'Mailchimp', subscriber_id: '*|UNIQUEID|*', campaign_id: '*|MC:SUBJECT|*', list_id: '*|LIST:NAME|*', broadcast_id: '', esp_val: 'mailchimp' },
        { esp: 'Klaviyo', subscriber_id: '{{ person.id }}', campaign_id: '{{ campaign.id }}', list_id: '{{ list.id }}', broadcast_id: '{{ flow.id }}', esp_val: 'klaviyo' },
        { esp: 'ActiveCampaign', subscriber_id: '%SUBSCRIBEREMAIL%', campaign_id: '%CAMPAIGNID%', list_id: '%LISTID%', broadcast_id: '%MESSAGEID%', esp_val: 'activecampaign' },
        { esp: 'GetResponse', subscriber_id: '{{CONTACT_ID}}', campaign_id: '{{CAMPAIGN_ID}}', list_id: '{{LIST_ID}}', broadcast_id: '', esp_val: 'getresponse' },
        { esp: 'Brevo (Sendinblue)', subscriber_id: '{{ contact.email }}', campaign_id: '{{ message.id }}', list_id: '{{ contact.listid }}', broadcast_id: '', esp_val: 'brevo' },
        { esp: 'SendGrid', subscriber_id: '{{contact_id}}', campaign_id: '{{campaign_id}}', list_id: '{{list_id}}', broadcast_id: '', esp_val: 'sendgrid' },
    ];

    const toggleStatus = (status) => {
        const current = formData.postback_statuses.split(',').filter(s => s);
        if (current.includes(status)) {
            setFormData(prev => ({
                ...prev,
                postback_statuses: current.filter(s => s !== status).join(',')
            }));
        } else {
            setFormData(prev => ({
                ...prev,
                postback_statuses: [...current, status].join(',')
            }));
        }
    };

    return (
        <div className="modal-overlay">
            <div
                className="modal-content"
                style={{
                    maxWidth: '800px',
                    /* Flex column pins header/footer; only the body scrolls. */
                    display: 'flex',
                    flexDirection: 'column',
                    overflow: 'hidden',
                    padding: 0
                }}
            >
                {/* Header */}
                <div className="modal-header px-6 pt-5" style={{ flexShrink: 0 }}>
                    <h2 className="modal-title">
                        {currentId ? t('sources.title') : t('sources.title')}
                    </h2>
                    <button onClick={onClose} className="action-btn">
                        <X size={20} />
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
                        <div className="flex justify-center py-8">
                            <div className="animate-spin rounded-full h-8 w-8 border-b-2" style={{ borderColor: 'var(--color-primary)' }}></div>
                        </div>
                    ) : (
                        <div className="space-y-5">
                            {activeTab === 'general' && (<>
                            {/* Template Selection */}
                            <div>
                                <label className="form-label">{t('sourceEditor.templateLabel')}</label>
                                <select
                                    value={formData.template}
                                    onChange={(e) => handleTemplateChange(e.target.value)}
                                    className="form-select"
                                >
                                    <option value="">⚡ {t('sourceEditor.noTemplateOption')}</option>
                                    <option disabled>──────────</option>
                                    {templates.map(tmpl => (
                                        <option key={tmpl.name} value={tmpl.name}>{t('tpl.src_' + tmpl.name, tmpl.display_name)}</option>
                                    ))}
                                </select>
                                <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                    {!formData.template
                                        ? t('sourceEditor.noTemplateHint')
                                        : t('sourceEditor.templateHint')
                                    }
                                </p>
                            </div>

                            {/* Name */}
                            <div>
                                <label className="form-label">{t('sourceEditor.nameLabel')}</label>
                                <input
                                    type="text"
                                    value={formData.name}
                                    onChange={(e) => setFormData(prev => ({ ...prev, name: e.target.value }))}
                                    className="form-input"
                                    placeholder={t('sourceEditor.namePlaceholder')}
                                />
                            </div>

                            {/* URL for availability check */}
                            <div>
                                <label className="form-label">{t('sourceEditor.checkUrlLabel')}</label>
                                <input
                                    type="url"
                                    value={formData.url || ''}
                                    onChange={(e) => setFormData(prev => ({ ...prev, url: e.target.value }))}
                                    className="form-input"
                                    placeholder="https://example.com"
                                />
                                {formData.http_status && formData.http_status !== 'unknown' && (
                                    <div className="flex items-center gap-2 mt-1">
                                        <span className={`text-xs ${formData.http_status === '200' ? 'text-green-600' : 'text-red-600'}`}>
                                            {formData.http_status === '200' ? `✓ ${t('sourceEditor.available')}` : `✗ ${formData.http_status}`}
                                        </span>
                                        {formData.last_checked && (
                                            <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>
                                                {t('sourceEditor.checkedAt')}: {new Date(formData.last_checked).toLocaleString(language === 'ru' ? 'ru-RU' : 'en-US', hourCycleOptions())}
                                            </span>
                                        )}
                                    </div>
                                )}
                            </div>

                            {/* State */}
                            <div>
                                <label className="form-label">{t('sourceEditor.status')}</label>
                                <select
                                    value={formData.state}
                                    onChange={(e) => setFormData(prev => ({ ...prev, state: e.target.value }))}
                                    className="form-select"
                                >
                                    <option value="active">{t('sourceEditor.active')}</option>
                                    <option value="paused">{t('sourceEditor.paused')}</option>
                                </select>
                            </div>

                            {/* S2S Postback */}
                            <div className="p-4 rounded-xl" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                <h3 className="font-medium mb-3" style={{ color: 'var(--color-text-primary)' }}>S2S Postback</h3>
                                <p className="text-sm mb-3" style={{ color: 'var(--color-text-secondary)' }}>
                                    {t('sourceEditor.postbackDesc')}
                                </p>
                                <div className="space-y-3">
                                    <div>
                                        <label className="form-label">Postback URL</label>
                                        <input
                                            type="text"
                                            value={formData.postback_url}
                                            onChange={(e) => setFormData(prev => ({ ...prev, postback_url: e.target.value }))}
                                            className="form-input"
                                            placeholder="https://example.com/postback?clickid={external_id}&sum={payout}"
                                        />
                                    </div>
                                    <div>
                                        <label className="form-label">{t('sourceEditor.sendStatuses')}</label>
                                        <div className="flex flex-wrap gap-3">
                                            {statusOptions.map(status => (
                                                <label key={status} className="flex items-center gap-2 cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        checked={formData.postback_statuses.split(',').includes(status)}
                                                        onChange={() => toggleStatus(status)}
                                                        className="rounded"
                                                    />
                                                    <span className="text-sm" style={{ color: 'var(--color-text-primary)' }}>{status}</span>
                                                </label>
                                            ))}
                                        </div>
                                    </div>
                                </div>

                                {/* Macros help */}
                                <div className="mt-3 p-3 rounded-xl text-xs" style={{ backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-border)' }}>
                                    <p className="font-medium mb-1" style={{ color: 'var(--color-text-primary)' }}>{t('sourceEditor.availableMacros')}</p>
                                    <code style={{ color: 'var(--color-primary)' }}>
                                        {'{clickid} {external_id} {payout} {status} {offer_id} {campaign_id} {campaign_name}'}
                                    </code>
                                </div>
                            </div>
                            </>)}

                            {activeTab === 'params' && (<>
                            {/* Parameters */}
                            <div id="source-editor-params" className="p-4 rounded-xl" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }}>
                                <div className="flex items-center justify-between mb-3">
                                    <h3 className="font-medium" style={{ color: 'var(--color-text-primary)' }}>{t('sourceEditor.parameters')}</h3>
                                    <button
                                        onClick={addParameter}
                                        className="btn btn-primary btn-sm"
                                    >
                                        <Plus size={14} />
                                        <span>{t('sourceEditor.addParam')}</span>
                                    </button>
                                </div>
                                <p className="text-sm mb-3" style={{ color: 'var(--color-text-secondary)' }}>
                                    {t('sourceEditor.paramsDesc')}
                                </p>

                                {formData.parameters.length > 0 ? (
                                    <div className="space-y-2">
                                        {/* Header */}
                                        <div className="grid grid-cols-12 gap-2 text-xs px-2" style={{ color: 'var(--color-text-muted)' }}>
                                            <div className="col-span-3">{t('sourceEditor.alias')}</div>
                                            <div className="col-span-4">{t('sourceEditor.param')}</div>
                                            <div className="col-span-4">{t('sourceEditor.sourceMacro')}</div>
                                            <div className="col-span-1"></div>
                                        </div>
                                        {/* Rows */}
                                        {formData.parameters.map((param, index) => (
                                            <React.Fragment key={index}>
                                            <div className="grid grid-cols-12 gap-2 items-center">
                                                <input
                                                    type="text"
                                                    value={param.alias || ''}
                                                    onChange={(e) => handleParameterChange(index, 'alias', e.target.value)}
                                                    className="form-input col-span-3 text-sm py-1.5"
                                                    placeholder="utm_source"
                                                />
                                                <input
                                                    type="text"
                                                    value={param.param || ''}
                                                    onChange={(e) => handleParameterChange(index, 'param', e.target.value)}
                                                    className="form-input col-span-4 text-sm py-1.5"
                                                    placeholder="sub_id_1"
                                                />
                                                <input
                                                    type="text"
                                                    value={param.macro || ''}
                                                    onChange={(e) => handleParameterChange(index, 'macro', e.target.value)}
                                                    className="form-input col-span-4 text-sm py-1.5"
                                                    placeholder="{source_id}"
                                                />
                                                <button
                                                    onClick={() => removeParameter(index)}
                                                    className="action-btn col-span-1 text-red"
                                                >
                                                    <Trash2 size={14} />
                                                </button>
                                            </div>
                                            {/* A value without {…}/{{…}} is not a macro: the
                                                source sends it as typed, so every click carries
                                                the same text. Fine for a constant ("all",
                                                "facebook"); a silent mistake when it reads like a
                                                macro name ("creative_name_or_id", "ad.name") —
                                                only that shape gets the note. */}
                                            {/^[A-Za-z][A-Za-z0-9]*([._][A-Za-z0-9]+)+$/.test(String(param.macro || '').trim()) && (
                                                <div className="text-xs px-2 -mt-1" style={{ color: 'var(--color-text-muted)' }}>
                                                    {t('sourceEditor.literalMacroHint', { value: String(param.macro).trim() })}
                                                </div>
                                            )}
                                            </React.Fragment>
                                        ))}
                                        <p className="text-xs px-2 pt-1" style={{ color: 'var(--color-text-muted)' }}>
                                            {t('sourceEditor.aliasHint', 'Clicks store the value under the alias: that is the column name in the click log. Reports accept either the alias or the parameter name.')}
                                        </p>
                                        {currentId && (
                                            <div
                                                className="mt-2 rounded-xl border p-3 flex flex-wrap items-center gap-3"
                                                style={{ borderColor: 'var(--color-border)' }}
                                            >
                                                <div className="flex-1 min-w-[220px] text-xs" style={{ color: 'var(--color-text-secondary)' }}>
                                                    {t('sourceEditor.backfillHint')}
                                                </div>
                                                {savedParamsKey !== null && savedParamsKey !== JSON.stringify(formData.parameters || []) ? (
                                                    <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>
                                                        {t('sourceEditor.backfillSaveFirst')}
                                                    </span>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        onClick={runBackfill}
                                                        disabled={!!(backfill && backfill.running)}
                                                        className="btn btn-secondary text-xs py-1.5 px-3 rounded-xl font-medium border disabled:opacity-60"
                                                        style={{ borderColor: 'var(--color-primary)', color: 'var(--color-primary)' }}
                                                    >
                                                        {backfill && backfill.running
                                                            ? t('sourceEditor.backfillRunning', { percent: backfill.percent || 0 })
                                                            : t('sourceEditor.backfillButton')}
                                                    </button>
                                                )}
                                                {backfill && !backfill.running && (
                                                    <div className="w-full text-xs" style={{ color: backfill.error ? 'var(--color-red, #ef4444)' : 'var(--color-text-secondary)' }}>
                                                        {backfill.error
                                                            ? t('sourceEditor.backfillError', { error: backfill.error, count: backfill.updated || 0 })
                                                            : t('sourceEditor.backfillDone', { count: backfill.updated || 0 })}
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                ) : (
                                    <p className="text-sm italic" style={{ color: 'var(--color-text-muted)' }}>
                                        {t('sourceEditor.noParams')}
                                    </p>
                                )}
                            </div>

                            {/* ESP Hints for Email template */}
                            {formData.template === 'email' && (
                                <div style={{ marginTop: '16px', border: '1px solid var(--color-border)', borderRadius: '10px', overflow: 'hidden' }}>
                                    <button
                                        type="button"
                                        onClick={() => setShowEspHints(h => !h)}
                                        style={{ width: '100%', padding: '12px 16px', display: 'flex', alignItems: 'center', justifyContent: 'space-between', background: 'var(--color-bg-secondary)', border: 'none', cursor: 'pointer', fontSize: '13px', fontWeight: '600', color: 'var(--color-text-primary)' }}
                                    >
                                        <span>📧 {t('emailSource.espHintsTitle')}</span>
                                        <span style={{ fontSize: '11px', color: 'var(--color-text-muted)' }}>{showEspHints ? t('emailSource.hideHints') : t('emailSource.showHints')}</span>
                                    </button>
                                    {showEspHints && (
                                        <div style={{ padding: '16px', background: 'var(--color-bg-card)' }}>
                                            <p style={{ fontSize: '12px', color: 'var(--color-text-muted)', marginBottom: '12px' }}>{t('emailSource.espHintsDesc')}</p>
                                            <div style={{ overflowX: 'auto' }}>
                                                <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '12px' }}>
                                                    <thead>
                                                        <tr style={{ borderBottom: '1px solid var(--color-border)' }}>
                                                            {[t('emailSource.espCol'), t('emailSource.subscriberIdCol'), t('emailSource.campaignIdCol'), t('emailSource.listIdCol'), t('emailSource.broadcastIdCol'), t('emailSource.espNameCol')].map(h => (
                                                                <th key={h} style={{ padding: '6px 8px', textAlign: 'left', fontWeight: '600', color: 'var(--color-text-secondary)', whiteSpace: 'nowrap' }}>{h}</th>
                                                            ))}
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {ESP_HINTS.map(row => (
                                                            <tr key={row.esp} style={{ borderBottom: '1px solid var(--color-border)' }}>
                                                                <td style={{ padding: '7px 8px', fontWeight: '600', color: 'var(--color-text-primary)', whiteSpace: 'nowrap' }}>{row.esp}</td>
                                                                {[row.subscriber_id, row.campaign_id, row.list_id, row.broadcast_id, row.esp_val].map((val, idx) => (
                                                                    <td key={idx} style={{ padding: '7px 8px', color: 'var(--color-text-muted)', fontFamily: 'monospace', fontSize: '11px' }}>{val || '—'}</td>
                                                                ))}
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                            <p style={{ fontSize: '11px', color: 'var(--color-text-muted)', marginTop: '10px' }}>{t('emailSource.hintsNote')}</p>
                                        </div>
                                    )}
                                </div>
                            )}
                            </>)}

                            {activeTab === 'notes' && (<>
                            {/* Notes */}
                            <div>
                                <label className="form-label">{t('sourceEditor.notes')}</label>
                                <textarea
                                    value={formData.notes}
                                    onChange={(e) => setFormData(prev => ({ ...prev, notes: e.target.value }))}
                                    rows={3}
                                    className="form-input resize-none"
                                    placeholder={t('sourceEditor.notesPlaceholder')}
                                />
                            </div>
                            </>)}
                        </div>
                    )}
                </div>

                {/* Footer */}
                <div className="modal-footer px-6 pb-5" style={{ flexShrink: 0 }}>
                    <button onClick={onClose} className="btn btn-secondary">
                        {t('common.cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={handleSubmit}
                        disabled={loading || saving || saveSuccess}
                        className="btn btn-primary"
                        style={saveSuccess ? { backgroundColor: 'var(--color-success)' } : {}}
                    >
                        {saveSuccess ? <Check size={18} /> : <Save size={18} />}
                        <span>{saveSuccess ? t('editor.saved') : (saving ? t('common.saving') : t('common.save'))}</span>
                    </button>
                </div>
            </div>
        </div>
    );
};

export default TrafficSourceEditor;

// Flash animation for the cross-page "Fix" open (reports' attribution banner).
// Injected here instead of the global sheet to keep the editor self-contained.
if (typeof document !== 'undefined' && !document.getElementById('orbitra-highlight-flash-style')) {
    const style = document.createElement('style');
    style.id = 'orbitra-highlight-flash-style';
    style.textContent = `@keyframes orbitraHighlightFlash {
        0%, 100% { box-shadow: 0 0 0 0 transparent; }
        20%, 60% { box-shadow: 0 0 0 4px color-mix(in srgb, var(--color-warning, #f59e0b) 45%, transparent); }
    }
    .orbitra-highlight-flash { animation: orbitraHighlightFlash 2.4s ease-in-out 1; }`;
    document.head.appendChild(style);
}
