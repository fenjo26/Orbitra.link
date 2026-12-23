import React, { useEffect, useMemo, useState } from 'react';
import { AlertTriangle } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import SearchableSelect from './common/SearchableSelect';
import { currencySymbolOf } from '../utils/currency';

const OTHER = '__other__';
// Offered first; the rest follow by code.
const COMMON = ['USD', 'EUR', 'UAH', 'RUB', 'KZT', 'CNY', 'VND', 'INR', 'GBP', 'PLN', 'TRY', 'BRL', 'USDT'];

const readRates = (json) => {
    try {
        const v = JSON.parse(json || '{}');
        return v && typeof v === 'object' && !Array.isArray(v) ? v : {};
    } catch {
        return {};
    }
};

/**
 * The tracker's currency and its rate. `saved` is the currency in force, so
 * the warning about past amounts shows only while a change is pending.
 */
const CurrencySettings = ({ currency, saved, ratesJson, onChange, onValid }) => {
    const { t, language } = useLanguage();
    const [auto, setAuto] = useState(null);
    const [own, setOwn] = useState(false);

    useEffect(() => {
        fetch('/api.php?action=currency_rates')
            .then((r) => r.json())
            .then((j) => setAuto(j.status === 'success' ? j.data : { rates: {}, crypto: [] }))
            .catch(() => setAuto({ rates: {}, crypto: [] }));
    }, []);

    const code = String(currency || 'USD').toUpperCase();
    const ownRates = readRates(ratesJson);
    const ownRate = ownRates[code];
    // Five significant digits: 26072 dong, 0.93437 euro, 0.000021278 bitcoin.
    const autoRate = auto?.rates?.[code] ? Number(Number(auto.rates[code]).toPrecision(5)) : undefined;

    const options = useMemo(() => {
        let names = null;
        try { names = new Intl.DisplayNames([language], { type: 'currency' }); } catch { /* codes alone will do */ }
        const crypto = auto?.crypto || [];
        const codes = [...new Set([...COMMON, code, ...Object.keys(auto?.rates || {})])]
            // The spare source lists hundreds of tokens; keep real currencies and the crypto people count in.
            .filter((c) => c === code || !auto?.rates?.[c] || auto.rates[c] >= (auto.min_rate || 0))
            .filter((c) => c === code || crypto.includes(c) || (/^[A-Z]{3}$/.test(c) && names?.of(c) !== c));
        const rank = (c) => (COMMON.includes(c) ? COMMON.indexOf(c) : COMMON.length);
        codes.sort((a, b) => rank(a) - rank(b) || a.localeCompare(b));
        const list = codes.map((c) => {
            const sign = currencySymbolOf(c);
            let name = c;
            try { name = names?.of(c) || c; } catch { /* an own code has no name */ }
            return { value: c, label: `${c}${name !== c ? ` — ${name}` : ''}${sign !== c ? ` (${sign})` : ''}`, searchText: `${c} ${name} ${sign}` };
        });
        return [...list, { value: OTHER, label: t('generalSettings.currencyOther') }];
    }, [auto, code, language, t]);

    const setRate = (value) => {
        const next = { ...ownRates };
        const n = Number(String(value).replace(',', '.'));
        if (value === '' || !(n > 0)) delete next[code]; else next[code] = n;
        onChange({ fx_rates_manual_json: Object.keys(next).length ? JSON.stringify(next) : '' });
    };
    const [rateDraft, setRateDraft] = useState(null);
    const rateText = rateDraft?.code === code ? rateDraft.text : ownRate ?? '';
    const badRate = rateText !== '' && !(Number(String(rateText).replace(',', '.')) > 0);
    useEffect(() => { onValid?.(!badRate); }, [badRate, onValid]);

    return (
        <div className="space-y-3">
            <div>
                <label className="form-label">{t('generalSettings.currencyTitle')}</label>
                <SearchableSelect
                    testId="tracker-currency"
                    options={options}
                    value={own ? OTHER : code}
                    emptyLabel=""
                    searchPlaceholder={t('generalSettings.currencySearch')}
                    onChange={(v) => {
                        if (!v) return;
                        setOwn(v === OTHER);
                        if (v !== OTHER) onChange({ currency: v });
                    }}
                />
                {own && (
                    <input
                        className="form-input mt-2" maxLength={6} autoFocus placeholder={t('generalSettings.currencyCode')} aria-label={t('generalSettings.currencyCode')}
                        defaultValue="" onChange={(e) => onChange({ currency: e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '') || saved })}
                    />
                )}
                <p className="text-xs mt-1.5" style={{ color: 'var(--color-text-muted)' }}>{t('generalSettings.currencyHint')}</p>
            </div>
            {code !== saved && (
                <div className="flex items-start gap-2 rounded-xl p-3 text-sm" style={{ background: 'var(--color-bg-soft)', border: '1px solid var(--color-warning)' }}>
                    <AlertTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" style={{ color: 'var(--color-warning)' }} />
                    <span>{t('generalSettings.currencyWarning', { from: saved, to: code })}</span>
                </div>
            )}
            {code !== 'USD' && auto && (
                <div>
                    <label className="form-label" htmlFor="fx-rate">{t('generalSettings.rateTitle')}</label>
                    <input
                        id="fx-rate" className="form-input" inputMode="decimal" value={rateText} placeholder={autoRate ? String(autoRate) : ''}
                        onChange={(e) => {
                            const text = e.target.value.replace(/[^0-9.,]/g, '');
                            setRateDraft({ code, text });
                            setRate(text);
                        }}
                    />
                    <p className="text-xs mt-1.5" style={{ color: !badRate && (autoRate || ownRate) ? 'var(--color-text-muted)' : 'var(--color-danger)' }}>
                        {badRate ? t('generalSettings.rateBad') : autoRate ? t('generalSettings.rateAuto', { rate: `${autoRate.toLocaleString(language, { maximumSignificantDigits: 5 })} ${code}` }) : !ownRate && t('generalSettings.rateNone')}
                    </p>
                    <p className="text-xs mt-1" style={{ color: 'var(--color-text-muted)' }}>
                        <a href="https://www.exchangerate-api.com" target="_blank" rel="noreferrer" className="underline">{t('generalSettings.rateSource', { source: 'Exchange Rate API, currency-api' })}</a>
                    </p>
                </div>
            )}
        </div>
    );
};

export default CurrencySettings;
