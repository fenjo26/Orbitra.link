/**
 * Currency symbol lookup for the panel.
 *
 * The panel stores only an ISO-4217 code in settings.currency (e.g. "RUB")
 * while the UI historically hard-coded "$" everywhere. This module maps the
 * code to the symbol the operator actually means, and is the single place
 * that decides the symbol — replace a hard-coded "$" in a component with
 * currencySymbol() so the amount follows the configured currency.
 *
 * core/CurrencyRates.php::symbol() carries the same table for the messages
 * PHP builds (Telegram bot, digests); tests/currency_symbol_parity_test.php
 * keeps the two equal. Mirrors the map in core/PopupConfig.php
 * (orbitraPopupCurrencyForCountry), keyed by ISO code instead of country.
 */

const CURRENCY_SYMBOLS = {
    USD: '$', CAD: 'C$', GBP: '£', EUR: '€',
    PLN: 'zł', CZK: 'Kč', HUF: 'Ft', RON: 'lei', RSD: 'дин',
    UAH: '₴', TRY: '₺', RUB: '₽', KZT: '₸', UZS: 'сум',
    AZN: '₼', AMD: '֏', GEL: '₾', ILS: '₪', AED: 'د.إ',
    SAR: 'ر.س', QAR: 'ر.ق', KWD: 'د.ك', EGP: 'ج.م', MAD: 'د.م.',
    DZD: 'د.ج', TND: 'د.ت', ZAR: 'R', NGN: '₦', KES: 'KSh',
    GHS: '₵', BRL: 'R$', MXN: 'MX$', ARS: 'AR$', CLP: 'CL$',
    COP: 'COL$', PEN: 'S/', VES: 'Bs', AUD: 'A$', NZD: 'NZ$',
    JPY: '¥', KRW: '₩', CNY: '¥', HKD: 'HK$', TWD: 'NT$',
    SGD: 'S$', MYR: 'RM', THB: '฿', VND: '₫', IDR: 'Rp',
    PHP: '₱', INR: '₹', PKR: 'Rs', BDT: '৳', LKR: 'Rs',
    NPR: 'रू', MMK: 'K', KHR: '៛', LAK: '₭', MNT: '₮',
    SEK: 'kr', NOK: 'kr', DKK: 'kr', ISK: 'kr', CHF: 'CHF',
};

// The symbol the panel currently shows. Set from the global_settings.currency
// code once per session (see App.jsx). Defaults to USD so nothing renders
// empty before settings load.
let currentSymbol = '$';
let currentDecimals = 2;

// Yen, won and dong have no small change; Intl knows which currencies do.
const decimalsOf = (code) => {
    try {
        return Math.min(2, new Intl.NumberFormat('en-US', { style: 'currency', currency: code }).resolvedOptions().maximumFractionDigits);
    } catch {
        return 2; // an own code (USDT)
    }
};

/** Make the whole panel format amounts in the given ISO-4217 code. */
export const setCurrencySymbol = (isoCode) => {
    const code = String(isoCode || '').trim().toUpperCase();
    // A code without a sign is shown by its letters: "USDT 12.00" is true,
    // "$12.00" would not be.
    currentSymbol = !code ? '$' : CURRENCY_SYMBOLS[code] || `${code}\u00a0`;
    currentDecimals = decimalsOf(code || 'USD');
};

/** The currency symbol for the configured currency (default '$'). */
export const currencySymbol = () => currentSymbol;

/** How many decimals the tracker's currency is shown with: 0 or 2. */
export const currencyDecimals = () => currentDecimals;

/**
 * The number after currencySymbol(), with as many decimals as the currency
 * has: 12.50, or 250,000 for dong — such amounts are long, hence the commas.
 */
export const moneyAmount = (value) => {
    const n = Number(value) || 0;
    return currentDecimals === 0
        ? n.toLocaleString('en-US', { maximumFractionDigits: Math.abs(n) > 0 && Math.abs(n) < 10 ? 2 : 0 })
        : n.toFixed(currentDecimals);
};

/**
 * The symbol of one amount's own currency, for rows that are not in the
 * tracker's currency: an aggregator revenue record or a conversion keeps the
 * currency it arrived in, so it must not borrow the tracker's symbol.
 * A code the table does not know keeps its own letters — "CHF12.00" reads
 * true where "$12.00" would not.
 */
export const currencySymbolOf = (isoCode) => {
    const code = String(isoCode || '').trim().toUpperCase();
    return CURRENCY_SYMBOLS[code] || code;
};

/** An amount in a currency of its own: "₫250,000", "USDT 12.50". */
export const moneyOf = (value, isoCode) => {
    const code = String(isoCode || '').trim().toUpperCase();
    const digits = decimalsOf(code || 'USD');
    const sign = currencySymbolOf(code);
    const n = Number(value) || 0;
    return `${sign}${sign === code && code ? '\u00a0' : ''}${digits === 0 ? n.toLocaleString('en-US', { maximumFractionDigits: 0 }) : n.toFixed(digits)}`;
};
