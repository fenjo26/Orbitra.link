<?php
/**
 * tests/google_ads_conversions_test.php
 *
 * Google Ads conversion upload (core/GoogleAdsConversions.php) and the cost
 * import row parsing it shares an engine with (GoogleAdsEngine::recordFromRow):
 * status→action mapping, click identifiers, the request body, response
 * classification (delivered / retry / dead), queueing with auth_ref and the
 * postback-path idempotency.
 *
 * Запуск из корня проекта:
 *
 *     php tests/google_ads_conversions_test.php
 */

require_once __DIR__ . '/../core/GoogleAdsConversions.php';
require_once __DIR__ . '/../core/PostbackDelivery.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  ok   $name\n";
    } else {
        $failed++;
        echo "  FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

echo "Mapping and identifiers\n";
$pixel = [
    'campaign_id' => 7,
    'type' => 'google_ads',
    'connection_id' => 1,
    'mapping_json' => json_encode(['Lead' => '111', 'sale' => 'customers/9990001111/conversionActions/222', 'rejected' => '']),
    'proxy_url' => '',
];
check('lead maps (case-insensitive key)', GoogleAdsConversions::resolveAction($pixel, 'lead') === '111');
check('sale maps to a resource name', GoogleAdsConversions::resolveAction($pixel, 'SALE') === 'customers/9990001111/conversionActions/222');
check('empty mapping suppresses', GoogleAdsConversions::resolveAction($pixel, 'rejected') === null);
check('unmapped status sends nothing (no defaults)', GoogleAdsConversions::resolveAction($pixel, 'deposit') === null);
check('no mapping at all sends nothing', GoogleAdsConversions::resolveAction(['mapping_json' => null], 'lead') === null);

check('bare id belongs to the connection customer',
    GoogleAdsConversions::actionResource('111', '123-456-7890') === ['1234567890', 'customers/1234567890/conversionActions/111']);
check('resource name keeps its owner (manager account)',
    GoogleAdsConversions::actionResource('customers/9990001111/conversionActions/222', '1234567890') === ['9990001111', 'customers/9990001111/conversionActions/222']);
check('garbage action rejected', GoogleAdsConversions::actionResource('AW-123/abc', '1234567890') === null);

check('gclid preferred', GoogleAdsConversions::clickIdentifier(['wbraid' => 'w1', 'gclid' => 'Cj0KCQ']) === ['gclid', 'Cj0KCQ']);
check('gbraid before wbraid', GoogleAdsConversions::clickIdentifier(['wbraid' => 'w1', 'gbraid' => 'g1']) === ['gbraid', 'g1']);
check('unsubstituted macro is not a click id', GoogleAdsConversions::clickIdentifier(['gclid' => '{gclid}']) === null);
check('no identifier', GoogleAdsConversions::clickIdentifier(['fbclid' => 'x']) === null);

echo "\nRequest body\n";
$payload = GoogleAdsConversions::buildPayload('customers/1234567890/conversionActions/111', ['gclid', 'Cj0KCQ'], [
    'event_time' => 1765000000,
    'payout' => 12.5,
    'currency' => 'eur',
    'event_id' => 'abc123_lead',
]);
$conv = $payload['conversions'][0];
check('gclid field', $conv['gclid'] === 'Cj0KCQ');
check('action resource', $conv['conversionAction'] === 'customers/1234567890/conversionActions/111');
check('UTC timestamp with offset', $conv['conversionDateTime'] === gmdate('Y-m-d H:i:s', 1765000000) . '+00:00');
check('value + upper-case currency', $conv['conversionValue'] === 12.5 && $conv['currencyCode'] === 'EUR');
check('order id is the event id', $conv['orderId'] === 'abc123_lead');
check('partial failure on', $payload['partialFailure'] === true && $payload['validateOnly'] === false);
$zero = GoogleAdsConversions::buildPayload('customers/1/conversionActions/2', ['wbraid', 'w1'], ['payout' => 0]);
check('zero payout leaves value to the action default', !isset($zero['conversions'][0]['conversionValue']));
check('validateOnly flag', GoogleAdsConversions::buildPayload('customers/1/conversionActions/2', ['gclid', 'x'], [], true)['validateOnly'] === true);

check('upload URL', GoogleAdsConversions::uploadUrl('123-456-7890')
    === 'https://googleads.googleapis.com/' . GoogleAdsEngine::API_VERSION . '/customers/1234567890:uploadClickConversions');
check('upload request recognised', GoogleAdsConversions::isUploadRequest(GoogleAdsConversions::uploadUrl('1234567890')));
check('older API version still recognised', GoogleAdsConversions::isUploadRequest('https://googleads.googleapis.com/v25/customers/1:uploadClickConversions'));
check('other hosts are not', !GoogleAdsConversions::isUploadRequest('https://evil.example/v26/customers/1:uploadClickConversions'));

echo "\nResponse classification\n";
$failure = static fn(array $codes): string => json_encode([
    'partialFailureError' => [
        'code' => 3,
        'message' => 'Partial failure',
        'details' => [[
            '@type' => 'type.googleapis.com/google.ads.googleads.v26.errors.GoogleAdsFailure',
            'errors' => array_map(static fn($c) => ['errorCode' => ['conversionUploadError' => $c], 'message' => 'reason ' . $c], $codes),
        ]],
    ],
    'results' => [new stdClass()],
]);
$r = GoogleAdsConversions::evaluate(200, json_encode(['results' => [['gclid' => 'x']]]), '');
check('clean 200 delivered', $r['success'] && !$r['retryable']);
$r = GoogleAdsConversions::evaluate(200, $failure(['CLICK_CONVERSION_ALREADY_EXISTS']), '');
check('already exists counts as delivered', $r['success']);
$r = GoogleAdsConversions::evaluate(200, $failure(['CLICK_NOT_FOUND']), '');
check('click not found yet → retry', !$r['success'] && $r['retryable'] && $r['codes'] === ['CLICK_NOT_FOUND']);
$r = GoogleAdsConversions::evaluate(200, $failure(['EXPIRED_EVENT']), '');
check('expired click → dead', !$r['success'] && !$r['retryable']);
check('reason surfaces in the message', str_contains($r['message'], 'EXPIRED_EVENT'));
$r = GoogleAdsConversions::evaluate(200, $failure(['CLICK_NOT_FOUND', 'INVALID_CONVERSION_ACTION']), '');
check('mixed retryable + permanent → dead', !$r['success'] && !$r['retryable']);
$r = GoogleAdsConversions::evaluate(401, json_encode(['error' => ['code' => 401, 'message' => 'Request had invalid authentication credentials.', 'status' => 'UNAUTHENTICATED']]), '');
check('401 → retry with a fresh token', !$r['success'] && $r['retryable']);
$r = GoogleAdsConversions::evaluate(403, json_encode(['error' => ['code' => 403, 'message' => 'The caller does not have permission',
    'details' => [['errors' => [['errorCode' => ['authorizationError' => 'DEVELOPER_TOKEN_NOT_APPROVED'], 'message' => 'test accounts only']]]]]]), '');
check('unapproved developer token → dead', !$r['success'] && !$r['retryable']);
check('403 reason named', str_contains($r['message'], 'DEVELOPER_TOKEN_NOT_APPROVED'));
$r = GoogleAdsConversions::evaluate(503, 'Service Unavailable', '');
check('5xx → retry', !$r['success'] && $r['retryable']);
$r = GoogleAdsConversions::evaluate(0, false, 'Could not resolve host');
check('transport error → retry', !$r['success'] && $r['retryable']);
check('fake gclid errors are click-only', GoogleAdsConversions::onlyClickErrors(['UNPARSEABLE_GCLID']));
check('action errors are not click-only', !GoogleAdsConversions::onlyClickErrors(['UNPARSEABLE_GCLID', 'INVALID_CONVERSION_ACTION']));

echo "\nQueue + postback idempotency\n";
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE aggregator_connections (id INTEGER PRIMARY KEY, name TEXT, engine TEXT, credentials_json TEXT)");
$pdo->exec("CREATE TABLE s2s_postbacks_log (id INTEGER PRIMARY KEY AUTOINCREMENT, conversion_id INTEGER, url TEXT, method TEXT, status TEXT,
    attempts INTEGER, next_retry_at DATETIME, postback_id INTEGER, payload_json TEXT, content_type TEXT, proxy_url TEXT,
    headers_json TEXT, auth_ref TEXT, updated_at DATETIME)");
$pdo->exec("CREATE TABLE system_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, level TEXT, message TEXT, context TEXT)");
$pdo->prepare("INSERT INTO aggregator_connections (id, name, engine, credentials_json) VALUES (1, 'Acc', 'google_ads', ?)")
    ->execute([json_encode(['customer_id' => '1234567890', 'refresh_token' => 'r', 'developer_token' => 'd', 'client_id' => 'c', 'client_secret' => 's'])]);
$pdo->prepare("INSERT INTO aggregator_connections (id, name, engine, credentials_json) VALUES (2, 'FB', 'facebook', '{}')")->execute();

$ctx = [
    'status' => 'lead', 'payout' => 5, 'currency' => 'USD', 'event_time' => time(),
    'event_id' => 'click1_lead', 'click_params' => ['gclid' => 'Cj0KCQ'],
];
$click = ['id' => 'click1'];

$pdo->exec('BEGIN IMMEDIATE');
check('queued through the postback path', orbitraPostbackEnqueueCapi($pdo, $pixel, $click, $ctx, 10) === true);
check('repeat postback reuses the row', orbitraPostbackEnqueueCapi($pdo, $pixel, $click, $ctx, 10) === true);
$pdo->exec('COMMIT');
$rows = $pdo->query('SELECT * FROM s2s_postbacks_log')->fetchAll(PDO::FETCH_ASSOC);
check('exactly one row', count($rows) === 1, (string) count($rows));
check('auth_ref names the connection, no stored token', ($rows[0]['auth_ref'] ?? '') === 'google_ads:1' && $rows[0]['headers_json'] === null);
check('row URL is the customer upload endpoint', $rows[0]['url'] === GoogleAdsConversions::uploadUrl('1234567890'));
$queued = json_decode($rows[0]['payload_json'], true);
check('queued body carries action and gclid', ($queued['conversions'][0]['conversionAction'] ?? '') === 'customers/1234567890/conversionActions/111'
    && ($queued['conversions'][0]['gclid'] ?? '') === 'Cj0KCQ');

$pdo->exec('BEGIN IMMEDIATE');
check('status change (sale) is a new upload to the owner account',
    orbitraPostbackEnqueueCapi($pdo, $pixel, $click, ['status' => 'sale', 'event_id' => 'click1_sale'] + $ctx, 10) === true);
$pdo->exec('COMMIT');
$saleUrl = $pdo->query("SELECT url FROM s2s_postbacks_log ORDER BY id DESC LIMIT 1")->fetchColumn();
check('manager-owned action uploads to the manager', $saleUrl === GoogleAdsConversions::uploadUrl('9990001111'));

$pdo->exec('BEGIN IMMEDIATE');
check('click without gclid is skipped',
    orbitraPostbackEnqueueCapi($pdo, $pixel, ['id' => 'c2'], ['click_params' => [], 'event_id' => 'c2_lead'] + $ctx, 11) === false);
check('unmapped status is skipped',
    orbitraPostbackEnqueueCapi($pdo, $pixel, $click, ['status' => 'trash', 'event_id' => 'click1_trash'] + $ctx, 10) === false);
check('pixel without connection (browser AW tag) does nothing',
    orbitraPostbackEnqueueCapi($pdo, ['connection_id' => null] + $pixel, $click, $ctx, 12) === false);
check('connection of another engine is refused',
    orbitraPostbackEnqueueCapi($pdo, ['connection_id' => 2] + $pixel, $click, ['event_id' => 'x'] + $ctx, 13) === false);
$pdo->exec('COMMIT');
check('still two queued rows', (int) $pdo->query('SELECT COUNT(*) FROM s2s_postbacks_log')->fetchColumn() === 2);
$logs = $pdo->query('SELECT level, message FROM system_logs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
check('missing gclid leaves an INFO trace', ($logs[0]['level'] ?? '') === 'INFO' && str_contains($logs[0]['message'] ?? '', 'gclid'));
check('unmapped status is silent; dead connection warns', count($logs) === 2 && ($logs[1]['level'] ?? '') === 'WARNING');

try {
    GoogleAdsConversions::authorizeQueueRow($pdo, 'google_ads:99');
    check('deleted connection refuses to sign', false);
} catch (GoogleAdsAuthError $e) {
    check('deleted connection is a permanent failure', $e->retryable === false);
}

echo "\nCost import rows (REST camelCase)\n";
$record = GoogleAdsEngine::recordFromRow([
    'segments' => ['date' => '2026-12-01'],
    'campaign' => ['id' => '555'],
    'adGroup' => ['id' => '666'],
    'adGroupAd' => ['ad' => ['id' => '777']],
    'metrics' => ['costMicros' => '12340000'],
    'customer' => ['currencyCode' => 'EUR'],
]);
check('cost from costMicros string', $record !== null && abs($record['amount'] - 12.34) < 1e-9);
check('ad / ad group / campaign ids', $record['ad_id'] === '777' && $record['adset_id'] === '666' && $record['source_campaign_id'] === '555');
check('currency from customer.currencyCode', $record['currency'] === 'EUR');
check('external id', $record['external_id'] === '555_777_2026-12-01');
$pmax = GoogleAdsEngine::recordFromRow([
    'segments' => ['date' => '2026-12-01'], 'campaign' => ['id' => '888'],
    'metrics' => ['costMicros' => '1000000'], 'customer' => ['currencyCode' => 'USD'],
]);
check('Performance Max campaign-level row', $pmax !== null && $pmax['ad_id'] === '' && $pmax['external_id'] === '888__2026-12-01');
check('zero-cost row dropped', GoogleAdsEngine::recordFromRow(['segments' => ['date' => '2026-12-01'], 'metrics' => ['costMicros' => '0']]) === null);
check('API version is a supported one', (int) substr(GoogleAdsEngine::API_VERSION, 1) >= 23);
$msg = GoogleAdsEngine::errorMessage(['code' => 400, 'message' => 'Request contains an invalid argument.',
    'details' => [['errors' => [['errorCode' => ['queryError' => 'UNRECOGNIZED_FIELD'], 'message' => 'Unrecognized field']]]]]);
check('error message names the real reason', str_contains($msg, 'UNRECOGNIZED_FIELD') && str_contains($msg, 'code 400'));

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
