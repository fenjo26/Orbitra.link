import test from 'node:test';
import assert from 'node:assert/strict';
import { setCurrencySymbol, currencySymbol, currencySymbolOf } from '../frontend/src/utils/currency.js';

// The panel prints money with the sign of the currency configured in
// Settings → General. Before #22 every money cell carried a hard-coded
// dollar; this pins the lookup the cells share, and the separate lookup for
// rows that keep a currency of their own (an aggregator revenue record).
test('before the settings arrive the panel shows the dollar it always showed', () => {
    setCurrencySymbol(undefined);
    assert.equal(currencySymbol(), '$');
});

test('the configured currency decides the sign of the panel', () => {
    for (const [code, sign] of [['USD', '$'], ['EUR', '€'], ['RUB', '₽'], ['UAH', '₴']]) {
        setCurrencySymbol(code);
        assert.equal(currencySymbol(), sign, code);
    }
});

test('the code is read case-insensitively and without surrounding blanks', () => {
    setCurrencySymbol(' rub ');
    assert.equal(currencySymbol(), '₽');
});

test('a currency the table does not know keeps the old dollar output', () => {
    setCurrencySymbol('USDT');
    assert.equal(currencySymbol(), '$');
});

test('a row with its own currency shows that currency, never the tracker symbol', () => {
    setCurrencySymbol('RUB');
    assert.equal(currencySymbolOf('eur'), '€');
    assert.equal(currencySymbolOf('RUB'), '₽');
    assert.equal(currencySymbolOf(' XYZ '), 'XYZ');
    assert.equal(currencySymbolOf(''), '');
    assert.equal(currencySymbol(), '₽', 'a row lookup does not touch the panel symbol');
});
