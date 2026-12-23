<?php
// tests/currency_symbol_parity_test.php
//
// The sign printed in front of a money amount comes from one table that
// lives twice: frontend/src/utils/currency.js draws it in the panel, and
// core/CurrencyRates.php::symbol() in the messages PHP builds (the Telegram
// bot and its digests). A code added to one table and not the other shows
// "TRY" in the chat and "₺" in the panel, so this pins the two together:
//
//   1. both tables carry the same codes with the same signs;
//   2. a code the table does not know keeps its own letters on the PHP side,
//      and nothing in the table is a Telegram Markdown character;
//   3. the panel module exports exactly what the components use.
//
// Both tables are read as text, so nothing is executed but the PHP lookup.
//
// Run: php tests/currency_symbol_parity_test.php

$root = realpath(__DIR__ . '/..');
$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "✓ $name\n";
    } else {
        $failed++;
        fwrite(STDERR, "FAILED: $name" . ($detail !== '' ? " — $detail" : '') . "\n");
    }
}

$root = $root === false ? __DIR__ . '/..' : $root;
require_once $root . '/core/CurrencyRates.php';

// --- the two tables, as text ---------------------------------------------------
$js = (string) file_get_contents($root . '/frontend/src/utils/currency.js');
$php = (string) file_get_contents($root . '/core/CurrencyRates.php');

$panel = [];
if (preg_match('/const CURRENCY_SYMBOLS = \{(.*?)\};/s', $js, $m)) {
    preg_match_all("/([A-Z]{3}):\s*'([^']*)'/", $m[1], $pairs, PREG_SET_ORDER);
    foreach ($pairs as $p) {
        $panel[$p[1]] = $p[2];
    }
}
$serverKeys = [];
if (preg_match('/static \$symbols = \[(.*?)\];/s', $php, $m)) {
    preg_match_all("/'([A-Z]{3})' => '[^']*'/", $m[1], $keys);
    $serverKeys = $keys[1];
}

check('the panel table was found', count($panel) >= 4, 'entries: ' . count($panel));
check('the PHP table was found', count($serverKeys) >= 4, 'entries: ' . count($serverKeys));

// 1. same codes, same signs -------------------------------------------------------
$onlyPanel = array_keys(array_diff_key($panel, array_flip($serverKeys)));
$onlyServer = array_values(array_diff($serverKeys, array_keys($panel)));
check('both tables list the same codes', !$onlyPanel && !$onlyServer,
    'only in currency.js: ' . implode(',', $onlyPanel) . '; only in CurrencyRates.php: ' . implode(',', $onlyServer));

$wrong = [];
foreach ($panel as $code => $sign) {
    if (CurrencyRates::symbol($code) !== $sign) {
        $wrong[] = $code . ': panel ' . var_export($sign, true) . ', PHP ' . var_export(CurrencyRates::symbol($code), true);
    }
}
check('every code has the same sign in both', !$wrong, implode('; ', $wrong));
check('the four currencies Settings offers are all there',
    isset($panel['USD'], $panel['EUR'], $panel['RUB'], $panel['UAH']));

// 2. PHP fallbacks and Telegram Markdown -------------------------------------------
check('an unknown code keeps its own letters', CurrencyRates::symbol('XYZ') === 'XYZ');
check('an empty code gives an empty sign', CurrencyRates::symbol('') === '');
check('the code is trimmed and upper-cased', CurrencyRates::symbol(' rub ') === '₽');
check('USD keeps the dollar the messages always printed', CurrencyRates::symbol('USD') === '$');
$markdown = [];
foreach ($panel as $code => $sign) {
    if (strpbrk($sign, "_*[]`") !== false) {
        $markdown[] = $code;
    }
}
check('no sign is a Telegram Markdown character', !$markdown, implode(',', $markdown));

// 3. the panel module's exports ---------------------------------------------------
preg_match_all('/export const (\w+)/', $js, $exports);
sort($exports[1]);
check('the panel module exports exactly what the components use',
    $exports[1] === ['currencyDecimals', 'currencySymbol', 'currencySymbolOf', 'moneyAmount', 'moneyOf', 'setCurrencySymbol'], implode(',', $exports[1]));

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
