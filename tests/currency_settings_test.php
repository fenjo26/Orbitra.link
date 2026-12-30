<?php
/**
 * The tracker's currency: which codes Settings accept, own rates, the spare
 * rate source, what ad platforms receive. No network: rates are stored first.
 *
 * Usage: php tests/currency_settings_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';
require_once dirname(__DIR__) . '/core/CurrencyRates.php';

$failures = 0;
function check($condition, string $label): void
{
    global $failures;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
try {
    $harness->get('/nonexistent-boot-probe');
    $pdo = $harness->getPdo();
    $put = static fn(string $k, string $v) => $pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute([$k, $v]);
    $get = static fn(string $k) => $pdo->query("SELECT value FROM settings WHERE key = '$k'")->fetchColumn();
    $put('fx_rates_json', json_encode(['USD' => 1, 'EUR' => 0.9, 'UAH' => 45, 'VND' => 26000, 'USDT' => 1.001]));
    $put('fx_rates_updated_at', (string) time());

    $pdo->prepare("INSERT INTO users (username, password, role) VALUES ('curadm', ?, 'admin')")->execute([password_hash('x', PASSWORD_DEFAULT)]);
    $pdo->prepare('INSERT INTO user_api_keys (user_id, api_key, key_name, permissions) VALUES (?, ?, ?, ?)')->execute([(int) $pdo->lastInsertId(), 'curkey_1234567890', 'k', 'write']);
    $save = static fn(array $s): array => json_decode($harness->postWithHeaders('/api.php?action=global_settings', json_encode(['settings' => $s]),
        ['Content-Type: application/json', 'Authorization: Bearer curkey_1234567890'])['body'], true) ?: [];

    check(($save(['currency' => 'vnd'])['status'] ?? '') === 'success' && $get('currency') === 'VND', 'VND is accepted, stored in upper case');
    check(($save(['currency' => 'USDT'])['status'] ?? '') === 'success' && $get('currency') === 'USDT', 'USDT is accepted: there is a rate');
    check(($save(['currency' => 'COIN'])['code'] ?? '') === 'currency_rate_required' && $get('currency') === 'USDT', 'an own code without a rate is refused, nothing changes');
    check(($save(['currency' => 'COIN', 'fx_rates_manual_json' => '{"COIN":4,"bad code":1,"EUR":-2}'])['status'] ?? '') === 'success'
        && $get('fx_rates_manual_json') === '{"COIN":4}', 'an own code with a rate is accepted, broken rates are dropped');
    check(($save(['currency' => "U'S"])['code'] ?? '') === 'invalid_currency', 'a wrong code is refused');
    check(($save(['postback_key' => (string) $get('postback_key')])['status'] ?? '') === 'success' && $get('currency') === 'COIN', 'saving other settings leaves the currency alone');

    CurrencyRates::flush();
    check(CurrencyRates::convert($pdo, 10, 'USD', 'COIN') === 40.0 && CurrencyRates::convert($pdo, 100, 'USDT', 'USD') < 100, 'conversion by the own rate and from USDT');
    check(CurrencyRates::forAdPlatform($pdo, 40, 'COIN') === [10.0, 'USD'] && CurrencyRates::forAdPlatform($pdo, 5, 'uah') === [5.0, 'UAH'], 'ad platforms get dollars instead of an own code');
    check(CurrencyRates::forAdPlatform($pdo, 100, 'PTS')[1] === 'PTS' && CurrencyRates::forAdPlatform($pdo, 1.001, 'USDT') === [1.0, 'USD'], 'three letters are not yet a currency: converted when a rate is known');
    $put('fx_rates_manual_json', '{"COIN":4,"PTS":10}');
    check(CurrencyRates::forAdPlatform($pdo, 100, 'PTS') === [10.0, 'USD'], 'an own three-letter code goes to ad platforms in dollars');
    $put('fx_rates_manual_json', '{"COIN":4}');
    check(CurrencyRates::sanitize(['USD' => 500, 'EUR' => 1e309, 'GBP' => true, 'JPY' => [1], 'UAH' => '40abc', 'PLN' => '3.9', 'x' => 1]) === ['PLN' => 3.9], 'rubbish rates are dropped, the dollar cannot be redefined');
    check(($save(['currency' => 'COIN', 'fx_rates_manual_json' => ''])['code'] ?? '') === 'currency_rate_required'
        && ($save(['fx_rates_manual_json' => ''])['code'] ?? '') === 'currency_rate_required' && $get('fx_rates_manual_json') === '{"COIN":4}', 'the rate of the currency in use cannot be erased');
    $put('fx_rates_json', json_encode(['USD' => 1, 'EUR' => 0.9, 'UAH' => 45, 'VND' => 26000, 'USDT' => 1.001, 'BTC' => 0.00002]));
    check(($save(['currency' => 'BTC'])['code'] ?? '') === 'currency_unit_too_large', 'bitcoin is refused: cents of it are thousands of dollars');
    $put('fx_rates_json', json_encode(['USD' => 1, 'EUR' => 0.9, 'UAH' => 45, 'VND' => 26000, 'USDT' => 1.001, 'BTC' => 0.00002, 'XNO' => 4.7]));
    check(($save(['currency' => 'XNO'])['status'] ?? '') === 'success' && $get('currency') === 'XNO'
        && ($save(['currency' => 'COIN'])['status'] ?? '') === 'success', 'Nano (XNO) is accepted: one is worth well under ten dollars');
    $other = json_decode($harness->postWithHeaders('/api.php?action=save_settings', json_encode(['currency' => 'BAD!CODE', 'fx_rates_manual_json' => 'x']),
        ['Content-Type: application/json', 'Authorization: Bearer curkey_1234567890'])['body'], true);
    check(($other['code'] ?? '') === 'invalid_currency' && $get('currency') === 'COIN', 'save_settings checks the same');
    check(CurrencyRates::amount(250000.4, 'vnd') === '250,000' && CurrencyRates::amount(12.5, 'UAH') === '12.50', 'amounts in messages');
    check(CurrencyRates::storedRate($pdo, 'VND') === 26000.0 && CurrencyRates::storedRate($pdo, 'QQQ') === null, 'stored rate');
    $r = json_decode($harness->getWithHeaders('/api.php?action=currency_rates', ['Authorization: Bearer curkey_1234567890'])['body'], true);
    check(($r['data']['rates']['VND'] ?? 0) == 26000 && !isset($r['data']['rates']['COIN']) && !empty($r['data']['updated_at']), 'the list of rates for the panel');
    check(in_array('XNO', $r['data']['crypto'] ?? [], true) && in_array('USDT', $r['data']['crypto'] ?? [], true), 'the panel offers Nano (XNO) among the crypto people count in');
} catch (\Throwable $e) {
    check(false, 'unexpected exception: ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    $harness->stop();
}
echo $failures === 0 ? "Currency settings tests passed\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
