import React from 'react';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';
import { useLanguage } from '../../contexts/LanguageContext';

const KEYS = ['ref', 'api_key', 'product_id'];

const labelKey = {
    ref: 'leadforge.accountId',
    api_key: 'leadforge.m1ApiKey',
    product_id: 'leadforge.m1Product',
};

/**
 * Where each M1 value of one bundle comes from: typed on the card, picked among
 * the ones found, the shared field on the right, or the only one found. The
 * order is the one the build uses (LeadForge::buildBundle).
 */
function resolveField(key, bundle, shared) {
    const field = bundle.m1?.fields?.[key] || { auto: null, options: [] };
    const typed = (bundle.m1Values?.[key] || '').trim();
    if (typed) return { state: 'typed', field };
    const picked = field.options.find(o => o.id === bundle.m1Picks?.[key]);
    if (picked) return { state: 'found', option: picked, field };
    if ((shared[key] || '').trim()) return { state: 'shared', field };
    const auto = field.options.find(o => o.id === field.auto);
    if (auto) return { state: 'found', option: auto, field };
    return { state: field.options.length > 0 ? 'choose' : 'missing', field };
}

/** The M1 block of a bundle card: what was found, from where, what is left to fill. */
export default function M1Fields({ bundle, shared, disabled, onType, onPick }) {
    const { t } = useLanguage();
    const senders = bundle.m1?.senders || [];

    return (
        <div className="mt-3 pt-3 border-t border-[var(--color-border)] space-y-3" data-testid="m1-fields">
            <div className="text-xs font-semibold" style={{ color: 'var(--color-text-primary)' }}>{t('leadforge.m1Title')}</div>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                {KEYS.map(key => {
                    const { state, option, field } = resolveField(key, bundle, shared);
                    const ok = state !== 'missing' && state !== 'choose';
                    const status = {
                        typed: t('leadforge.m1Typed'),
                        shared: t('leadforge.m1Shared'),
                        found: option ? t('leadforge.m1Found', { file: option.file }) : '',
                        choose: field.options.length > 1 ? t('leadforge.m1Choose') : t('leadforge.m1Confirm'),
                        missing: t('leadforge.m1NotFound'),
                    }[state];
                    // One clear value needs no buttons; anything else is the user's call.
                    const showOptions = field.options.length > 1 || (field.options.length === 1 && !field.auto);
                    return (
                        <div key={key} className="min-w-0 space-y-1" data-testid={`m1-${key}`} data-state={state}>
                            <label className="block text-[11px] font-semibold" style={{ color: 'var(--color-text-secondary)' }}>
                                <span className="block truncate">{t(labelKey[key])}</span>
                                <input
                                    type="text"
                                    autoComplete="off"
                                    value={bundle.m1Values?.[key] || ''}
                                    disabled={disabled}
                                    onChange={e => onType(key, e.target.value)}
                                    placeholder={option?.label || ''}
                                    className="block mt-1 w-full px-2.5 py-1.5 rounded-lg border bg-[var(--color-bg-card)] text-xs font-mono focus:outline-none focus:ring-2 focus:ring-[var(--color-primary)]"
                                    style={{ borderColor: ok ? 'var(--color-border)' : 'var(--color-warning, #f59e0b)', color: 'var(--color-text-primary)' }}
                                />
                            </label>
                            <div className={`text-[11px] flex items-start gap-1 ${ok ? 'text-[var(--color-text-muted)]' : 'text-amber-700 dark:text-amber-400'}`}>
                                {ok ? <CheckCircle2 size={12} className="mt-0.5 shrink-0" /> : <AlertTriangle size={12} className="mt-0.5 shrink-0" />}
                                <span className="min-w-0 break-words">{status}</span>
                            </div>
                            {showOptions && (
                                <div className="flex flex-wrap gap-1">
                                    {field.options.map(o => (
                                        <button
                                            key={o.id}
                                            type="button"
                                            disabled={disabled}
                                            onClick={() => onPick(key, o.id)}
                                            title={o.file}
                                            className={`px-2 py-0.5 rounded-lg border text-[11px] font-mono max-w-full truncate cursor-pointer ${
                                                state === 'found' && option?.id === o.id
                                                    ? 'border-[var(--color-primary)] text-[var(--color-primary)]'
                                                    : 'border-[var(--color-border)] text-[var(--color-text-secondary)] hover:bg-[var(--color-bg-hover)]'
                                            }`}
                                        >
                                            {o.label} · {o.file}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>
            {senders.length > 0 && (
                <div className="text-[11px] flex items-start gap-1 text-amber-700 dark:text-amber-400">
                    <AlertTriangle size={12} className="mt-0.5 shrink-0" />
                    <span className="min-w-0 break-words">{t('leadforge.m1Senders', { files: senders.join(', ') })}</span>
                </div>
            )}
        </div>
    );
}
