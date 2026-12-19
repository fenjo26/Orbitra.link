import React, { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { LayoutTemplate, Eye, Sparkles, Loader2, X, Monitor, Smartphone } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';

const API_URL = '/api.php';

/**
 * Built-in page templates (landings / offers).
 *
 * Fetches page_template_list, shows a card per template with its preview
 * screenshot, and opens a live preview: the template itself in an iframe (same
 * domain, so its CSS, JS and images load exactly as they will for a visitor).
 * Applying creates a real local entity server-side (files copied, no ZIP),
 * then calls onApplied(data) so the editor can jump into the new entity.
 */

// Labels of the template types (meta.json "type"); unknown ones show as they are.
const TYPE_LABELS = {
    listicle: 'pageTemplates.type.listicle',
    quiz: 'pageTemplates.type.quiz',
    interactive: 'pageTemplates.type.interactive',
    calculator: 'pageTemplates.type.calculator',
    storefront: 'pageTemplates.type.storefront',
    signup: 'pageTemplates.type.signup',
    'prize-claim': 'pageTemplates.type.prize-claim',
    'lead-form': 'pageTemplates.type.lead-form',
};

// Titles of the pages every multi-page template ships; other files show their name.
const PAGE_LABELS = {
    'index.html': 'pageTemplates.pageHome',
    'product.html': 'pageTemplates.page.product',
    'cart.html': 'pageTemplates.page.cart',
    'policies.html': 'pageTemplates.page.policies',
    'thanks.html': 'pageTemplates.page.thanks',
    'browse.html': 'pageTemplates.page.browse',
    'profile.html': 'pageTemplates.page.profile',
    'signup.html': 'pageTemplates.page.signup',
};

const PageTemplatePicker = ({ kind, extra = {}, onApplied }) => {
    const { t } = useLanguage();
    const [templates, setTemplates] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [applyingId, setApplyingId] = useState(null);
    // Live preview state: the template being shown, its page, the device width.
    const [previewTpl, setPreviewTpl] = useState(null);
    const [previewPage, setPreviewPage] = useState('index.html');
    const [previewMode, setPreviewMode] = useState('desktop');
    const [offerNotice, setOfferNotice] = useState(false);
    const frameRef = useRef(null);
    const closeRef = useRef(null);
    const noticeTimer = useRef(null);

    useEffect(() => {
        let cancelled = false;
        setLoading(true);
        axios.get(`${API_URL}?action=page_template_list&kind=${encodeURIComponent(kind)}`)
            .then((res) => {
                if (!cancelled) {
                    if (res.data.status === 'success') setTemplates(res.data.data || []);
                    else setError(t('pageTemplates.loadError', 'Could not load templates.'));
                }
            })
            .catch(() => { if (!cancelled) setError(t('pageTemplates.loadError', 'Could not load templates.')); })
            .finally(() => { if (!cancelled) setLoading(false); });
        return () => { cancelled = true; };
    }, [kind, t]);

    // The preview is a dialog: Esc closes it and the close button takes focus.
    useEffect(() => {
        if (!previewTpl) return undefined;
        closeRef.current?.focus();
        const onKey = (e) => { if (e.key === 'Escape') closePreview(); };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [previewTpl]);

    useEffect(() => () => { if (noticeTimer.current) clearTimeout(noticeTimer.current); }, []);

    const closePreview = () => {
        setPreviewTpl(null);
        setOfferNotice(false);
    };

    const openPreview = (tpl) => {
        setPreviewTpl(tpl);
        setPreviewPage('index.html');
        setPreviewMode('desktop');
        setOfferNotice(false);
    };

    // Every page load of the iframe: keep the page switcher in sync with what
    // the visitor clicked inside, and intercept the links that would leave for
    // the campaign's offer — in the preview the {offer} macro has no value.
    const onFrameLoad = () => {
        const doc = frameRef.current?.contentDocument;
        if (!doc || !previewTpl) return;
        const current = (previewTpl.pages_info || []).find((p) => doc.URL.split(/[?#]/)[0].endsWith(`/${p.page}`));
        if (current && current.page !== previewPage) setPreviewPage(current.page);
        doc.addEventListener('click', (e) => {
            const link = e.target?.closest?.('a[href]');
            if (link && String(link.getAttribute('href')).startsWith('{offer}')) {
                e.preventDefault();
                setOfferNotice(true);
                if (noticeTimer.current) clearTimeout(noticeTimer.current);
                noticeTimer.current = setTimeout(() => setOfferNotice(false), 4000);
            }
        }, true);
    };

    const useTemplate = async (tpl) => {
        setApplyingId(tpl.id);
        try {
            const res = await axios.post(`${API_URL}?action=page_template_apply`, {
                kind, template_id: tpl.id, ...extra,
            });
            if (res.data.status !== 'success') throw new Error(res.data.message || 'apply');
            onApplied?.(res.data.data);
        } catch (e) {
            alert(e.response?.data?.message || t('pageTemplates.applyError', 'Could not create from this template.'));
        } finally {
            setApplyingId(null);
        }
    };

    const pageLabel = (file) => (PAGE_LABELS[file]
        ? t(PAGE_LABELS[file], file.replace(/\.html?$/, ''))
        : file.replace(/\.html?$/, '').replace(/^./, (c) => c.toUpperCase()));

    const previewPages = previewTpl?.pages_info || [];
    const activePage = previewPages.find((p) => p.page === previewPage) || previewPages[0];
    const mobile = previewMode === 'mobile';

    return (
        <div className="p-4 rounded-2xl" style={{ border: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-soft)' }}>
            <div className="font-semibold mb-1 text-sm flex items-center gap-2" style={{ color: 'var(--color-text-primary)' }}>
                <LayoutTemplate className="h-4 w-4" />
                {t('pageTemplates.title', 'Start from a template')}
            </div>
            <p className="mb-3 text-xs" style={{ color: 'var(--color-text-muted)', lineHeight: 1.5 }}>
                {t('pageTemplates.hint', 'Ready-made English pages — preview one, then use it as the starting point and edit everything afterwards.')}
            </p>
            {loading && <div className="flex items-center gap-2 text-sm" style={{ color: 'var(--color-text-muted)' }}><Loader2 className="h-4 w-4 animate-spin" />{t('pageTemplates.loading', 'Loading templates…')}</div>}
            {error && <p className="text-sm" style={{ color: 'var(--color-danger, #dc2626)' }}>{error}</p>}
            {!loading && !error && templates.length === 0 && (
                <p className="text-sm" style={{ color: 'var(--color-text-muted)' }}>{t('pageTemplates.empty', 'No templates are available yet.')}</p>
            )}
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {templates.map((tpl) => (
                    <article key={tpl.id} className="rounded-xl overflow-hidden flex flex-col" style={{ border: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-card)' }}>
                        <button
                            type="button"
                            className="relative block w-full text-left"
                            style={{ aspectRatio: '16 / 10', backgroundColor: 'var(--color-bg-soft)' }}
                            onClick={() => openPreview(tpl)}
                            aria-label={`${t('pageTemplates.preview', 'Preview')}: ${tpl.name}`}
                        >
                            {tpl.preview_image ? (
                                <img
                                    src={tpl.preview_image}
                                    alt=""
                                    width={1280}
                                    height={800}
                                    loading="lazy"
                                    className="w-full h-full object-cover object-top"
                                    style={{ transition: 'transform 200ms ease' }}
                                />
                            ) : (
                                <span className="absolute inset-0 flex items-center justify-center" style={{ backgroundColor: tpl.accent || '#0ea5e9', opacity: 0.18 }} />
                            )}
                        </button>
                        <div className="p-3 flex flex-col gap-2 flex-1">
                            <div className="flex items-start justify-between gap-2">
                                <strong className="text-sm" style={{ color: 'var(--color-text-primary)' }}>{tpl.name}</strong>
                                <span className="badge" style={{ flexShrink: 0 }}>{tpl.vertical}</span>
                            </div>
                            <div className="text-xs font-medium" style={{ color: 'var(--color-text-secondary)' }}>
                                {TYPE_LABELS[tpl.type] ? t(TYPE_LABELS[tpl.type], tpl.type) : tpl.type}
                            </div>
                            {tpl.tagline && <p className="text-sm m-0" style={{ color: 'var(--color-text-primary)', lineHeight: 1.45 }}>{tpl.tagline}</p>}
                            {tpl.description && <p className="text-xs m-0" style={{ color: 'var(--color-text-muted)', lineHeight: 1.5 }}>{tpl.description}</p>}
                            <div className="mt-auto flex gap-2 pt-1">
                                <button type="button" className="btn btn-secondary btn-sm" onClick={() => openPreview(tpl)}>
                                    <Eye className="h-3.5 w-3.5 mr-1" />{t('pageTemplates.preview', 'Preview')}
                                </button>
                                <button type="button" className="btn btn-primary btn-sm" disabled={applyingId === tpl.id} onClick={() => useTemplate(tpl)}>
                                    {applyingId === tpl.id
                                        ? <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        : <><Sparkles className="h-3.5 w-3.5 mr-1" />{t('pageTemplates.use', 'Use')}</>}
                                </button>
                            </div>
                        </div>
                    </article>
                ))}
            </div>

            {previewTpl && activePage && (
                <div className="modal-overlay" onClick={closePreview}>
                    <div
                        className="modal-content flex flex-col"
                        role="dialog"
                        aria-modal="true"
                        aria-label={previewTpl.name}
                        style={{
                            backgroundColor: 'var(--color-bg-card)',
                            border: '1px solid var(--color-border)',
                            position: 'relative',
                            width: 'min(1180px, 96vw)',
                            maxWidth: 'none',
                            height: '90vh',
                            maxHeight: '90vh',
                        }}
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between gap-3 pb-3" style={{ borderBottom: '1px solid var(--color-border)' }}>
                            <div className="min-w-0">
                                <h3 className="modal-title !mb-0">{previewTpl.name}</h3>
                                {previewTpl.tagline && (
                                    <div className="text-xs truncate" style={{ color: 'var(--color-text-muted)' }}>{previewTpl.tagline}</div>
                                )}
                            </div>
                            <div className="flex items-center gap-2 flex-wrap justify-end">
                                {previewPages.length > 1 && (
                                    <select
                                        className="text-xs rounded-lg px-2 py-1.5"
                                        style={{ border: '1px solid var(--color-border)', backgroundColor: 'var(--color-bg-card)', color: 'var(--color-text-primary)', minHeight: 32 }}
                                        value={activePage.page}
                                        aria-label={t('pageTemplates.pageSelector', 'Page')}
                                        onChange={(e) => setPreviewPage(e.target.value)}
                                    >
                                        {previewPages.map((p) => (
                                            <option key={p.page} value={p.page}>{pageLabel(p.page)}</option>
                                        ))}
                                    </select>
                                )}
                                <div className="flex rounded-lg p-0.5" style={{ backgroundColor: 'var(--color-bg-soft)', border: '1px solid var(--color-border)' }} role="group">
                                    {['desktop', 'mobile'].map((m) => (
                                        <button
                                            key={m}
                                            type="button"
                                            onClick={() => setPreviewMode(m)}
                                            className="flex items-center gap-1 text-xs px-2.5 rounded-md"
                                            style={{
                                                minHeight: 32,
                                                backgroundColor: previewMode === m ? 'var(--color-bg-card)' : 'transparent',
                                                color: previewMode === m ? 'var(--color-text-primary)' : 'var(--color-text-secondary)',
                                                boxShadow: previewMode === m ? '0 1px 2px rgba(0,0,0,0.12)' : 'none',
                                            }}
                                            aria-pressed={previewMode === m}
                                        >
                                            {m === 'desktop' ? <Monitor className="h-3.5 w-3.5" /> : <Smartphone className="h-3.5 w-3.5" />}
                                            {m === 'desktop' ? t('pageTemplates.desktop', 'Desktop') : t('pageTemplates.mobile', 'Mobile')}
                                        </button>
                                    ))}
                                </div>
                                <button type="button" className="btn btn-ghost btn-icon" onClick={closePreview} ref={closeRef} aria-label={t('common.close', 'Close')}>
                                    <X className="w-5 h-5" />
                                </button>
                            </div>
                        </div>

                        <div className="flex-1 min-h-0 overflow-auto py-3" style={{ backgroundColor: 'var(--color-bg-main)' }}>
                            <div className="flex justify-center">
                                <iframe
                                    key={`${activePage.page}-${previewMode}`}
                                    ref={frameRef}
                                    src={activePage.url}
                                    title={`${previewTpl.name} — ${pageLabel(activePage.page)}`}
                                    onLoad={onFrameLoad}
                                    style={{
                                        display: 'block',
                                        width: mobile ? 390 : '100%',
                                        height: mobile ? 760 : 'calc(90vh - 170px)',
                                        border: '1px solid var(--color-border)',
                                        borderRadius: mobile ? 22 : 10,
                                        backgroundColor: '#fff',
                                        flexShrink: 0,
                                    }}
                                />
                            </div>
                        </div>

                        <div className="flex items-center justify-between gap-3 pt-3 text-xs" style={{ borderTop: '1px solid var(--color-border)', color: 'var(--color-text-secondary)' }}>
                            <span>{t('pageTemplates.offerNote', 'Buttons that lead to the offer are switched off in the preview.')}</span>
                            <button
                                type="button"
                                className="btn btn-primary text-xs py-1.5 px-3 rounded-xl flex items-center gap-1.5 font-medium"
                                onClick={() => useTemplate(previewTpl)}
                                disabled={applyingId === previewTpl.id}
                            >
                                {applyingId === previewTpl.id ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Sparkles className="h-3.5 w-3.5" />}
                                {t('pageTemplates.use', 'Use')}
                            </button>
                        </div>

                        {offerNotice && (
                            <div
                                role="status"
                                className="absolute left-1/2 bottom-16 -translate-x-1/2 px-4 py-2.5 rounded-xl text-sm font-medium"
                                style={{ backgroundColor: 'var(--color-bg-card)', border: '1px solid var(--color-primary)', color: 'var(--color-text-primary)', boxShadow: '0 8px 24px rgba(0,0,0,0.18)', whiteSpace: 'nowrap' }}
                            >
                                {t('pageTemplates.offerHint', "This button leads to the campaign's offer")}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
};

export default PageTemplatePicker;
