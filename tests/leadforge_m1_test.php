<?php
/**
 * LeadForge M1.top adapter: the order contract is M1's own landing export
 * (sendData() in its index.html → POST m1.top/send_order/). Pins:
 *  - the export's parameters are read (webmaster_id, webmaster_api, product_id,
 *    landing_id, prokl_id, ldlId, langCode, landType) and detected as M1;
 *  - the build strips M1's client-side order code (key in plain text, a
 *    second send path) and keeps the key in order.php only;
 *  - the generated order.php speaks M1's field names, accepts only
 *    {"result":"ok"} and never stores the key in the CRM snapshot;
 *  - an export without real credentials (the all-zero sample key) is refused.
 *
 *     php tests/leadforge_m1_test.php
 */
require_once __DIR__ . '/../core/LeadForge.php';

$fails = 0;
$checks = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails, $checks;
    $checks++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $fails += $ok ? 0 : 1;
}

// Shaped after an M1 export (values invented).
function m1Fixture(string $apiKey): string
{
    return <<<HTML
<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"></head><body>
<form class="main-order-form form" method="post" action=""><input name="name"><input name="phone"><button type="submit">Pedir</button></form>
<form method="post" action="" class="main-order-form popup-m1-form" onsubmit="return false;"><input name="name"><input name="phone"></form>
<script type="text/javascript" src="assets_pages/js/m1ref.js"></script>
<script type="text/javascript">
var m1_product_id = 555;
var ref = 424242;
var script = document.createElement("script");
script.src = "//m1.top/send_order/?ref=" + ref + "&product_id=" + m1_product_id + "&out=1";
document.body.appendChild(script);
</script>
<script type="text/javascript">
var webmaster_id = 424242,
    webmaster_api = '{$apiKey}',
    product_id = '17976',
    landing_id = '30695',
    prokl_id = '0',
    ldlId = '197394';
let langCode = 'cr';
let landType = 'multigeo';
function sendData(n, p) { $.ajax({ type: 'POST', data: { ref: webmaster_id, api_key: webmaster_api }, url: '//m1.top/send_order/' }); }
$('input[name="phone"]').bind('keyup', function(){ $.ajax({ url: '//m1.top/send_stat_order/' }); });
</script>
<script>console.log('keep me');</script>
</body></html>
HTML;
}

$realKey = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
$dir = sys_get_temp_dir() . '/lf_m1_' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents($dir . '/index.html', m1Fixture($realKey));

// --- Params + detection --------------------------------------------------
$p = LeadForge::m1Params($dir);
check('ref read from webmaster_id', ($p['ref'] ?? '') === '424242');
check('api key read from webmaster_api', ($p['api_key'] ?? '') === $realKey);
check('product_id from the order config, not m1_product_id', ($p['product_id'] ?? '') === '17976', json_encode($p));
check('landing_id / prokl_id / ldlId read', ($p['landing_id'] ?? '') === '30695' && ($p['prokl_id'] ?? '') === '0' && ($p['ldlId'] ?? '') === '197394');
check('langCode / landType read', ($p['langCode'] ?? '') === 'cr' && ($p['landType'] ?? '') === 'multigeo');

$card = LeadForge::analyzeDir($dir);
check('export detected as m1', ($card['network'] ?? '') === 'm1', (string) ($card['network'] ?? ''));

// --- Client-side order code is cut out -----------------------------------
[$html, $removed] = LeadForge::m1StripClientOrder(m1Fixture($realKey));
check('both M1 inline order scripts removed', $removed === 2, (string) $removed);
check('no API key left in the page', strpos($html, $realKey) === false && stripos($html, 'webmaster_api') === false);
check('no direct send to m1.top left', stripos($html, 'm1.top/send_order') === false && stripos($html, 'send_stat_order') === false);
check('unrelated inline script kept', strpos($html, "console.log('keep me')") !== false);
check('external script tags kept', strpos($html, 'm1ref.js') !== false);
check('onsubmit="return false" dropped so the form reaches order.php', stripos($html, 'onsubmit') === false);

// --- order.php -------------------------------------------------------------
$src = LeadForge::orderPhp(['network' => 'm1', 'api_key' => $realKey, 'offer_id' => '17976', 'geo' => 'CR',
    'net_extra' => ['ref' => '424242', 'landing_id' => '30695', 'prokl_id' => '0', 'ldlId' => '197394', 'langCode' => 'cr', 'landType' => 'multigeo', 'bad key!' => 'x']]);
check('m1 case present', strpos($src, "case 'm1':") !== false);
check('endpoint is m1.top/send_order', strpos($src, "M1_ENDPOINT = 'https://m1.top/send_order/'") !== false);
check('net_extra baked in', strpos($src, "'ldlId' => '197394'") !== false && strpos($src, "'ref' => '424242'") !== false);
check('net_extra drops invalid keys', strpos($src, 'bad key!') === false);
check('M1 field names: click id in s, auth in ref/api_key', strpos($src, "'s' => \$subid") !== false && strpos($src, "'ref' => \$m1x['ref']") !== false);
check('only result=ok counts as accepted', strpos($src, "(\$m1Json['result'] ?? '') !== 'ok'") !== false);
check('API key masked in the CRM snapshot', strpos($src, "'api_key' => '***'") !== false);
$lint = sys_get_temp_dir() . '/lf_m1_order_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($lint, $src);
exec('php -l ' . escapeshellarg($lint) . ' 2>&1', $lintOut, $lintRc);
@unlink($lint);
check('generated order.php is valid PHP', $lintRc === 0, implode("\n", $lintOut));

// --- buildBundle -------------------------------------------------------------
function m1Build(string $html, array $opts): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'lf_m1b_') . '.html';
    file_put_contents($tmp, $html);
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
    $pdo->exec("INSERT INTO settings (key, value) VALUES ('allow_php_landings', '1')");
    return LeadForge::buildBundle($pdo, $tmp, null, $opts + ['network' => 'm1', 'mode' => 'auto', 'geo' => 'CR',
        'generate_order_php' => true, 'generate_thank_you' => false, 'auto_save_tracker' => false]);
}
function zipEntries(array $r): array
{
    $tok = (string) ($r['result']['download_token'] ?? '');
    $path = __DIR__ . '/../data/leadforge_downloads/' . $tok . '.zip';
    $out = [];
    $z = new ZipArchive();
    if ($tok !== '' && $z->open($path) === true) {
        for ($i = 0; $i < $z->numFiles; $i++) {
            $out[$z->getNameIndex($i)] = (string) $z->getFromIndex($i);
        }
        $z->close();
        @unlink($path);
    }
    return $out;
}

$r = m1Build(m1Fixture('00000000000000000000000000000000'), []);
check('sample export with an all-zero key is refused', ($r['message'] ?? '') === 'm1_params_missing'
    && in_array('api_key', $r['detail']['missing'] ?? [], true), json_encode($r['detail'] ?? null));

$r = m1Build(m1Fixture('00000000000000000000000000000000'), ['api_key' => $realKey, 'account_id' => '777']);
check('panel fields fill in for the export', ($r['ok'] ?? false) === true, (string) ($r['message'] ?? ''));
$files = zipEntries($r);
check('panel webmaster ID overrides the export', strpos($files['order.php'] ?? '', "'ref' => '777'") !== false);
check('key from the panel lands in order.php', strpos($files['order.php'] ?? '', $realKey) !== false);

$r = m1Build(m1Fixture($realKey), []);
check('original export builds with nothing typed', ($r['ok'] ?? false) === true, (string) ($r['message'] ?? ''));
$files = zipEntries($r);
check('index.html carries no API key', isset($files['index.html']) && strpos($files['index.html'], $realKey) === false);
check('forms post to order.php', substr_count($files['index.html'] ?? '', 'action="order.php"') === 2);
check('order.php carries the export\'s product and key', strpos($files['order.php'] ?? '', "'offer_id'     => '17976'") !== false
    && strpos($files['order.php'] ?? '', $realKey) !== false);
check('build log names the M1 parameters without the key', (bool) array_filter($r['logs'] ?? [], fn($l) => str_contains($l, 'ref 424242'))
    && !array_filter($r['logs'] ?? [], fn($l) => str_contains($l, $realKey)));

// --- Reworked landings: the values sit in other files ----------------------------
function m1Zip(array $files): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'lf_m1z_') . '.zip';
    $z = new ZipArchive();
    $z->open($tmp, ZipArchive::CREATE);
    foreach ($files as $name => $content) {
        $z->addFromString($name, $content);
    }
    $z->close();
    return $tmp;
}
function m1BuildZip(array $files, array $opts, ?array $card = null): array
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
    $pdo->exec("INSERT INTO settings (key, value) VALUES ('allow_php_landings', '1')");
    return LeadForge::buildBundle($pdo, m1Zip($files), $card, $opts + ['network' => 'm1', 'mode' => 'auto', 'geo' => 'ES',
        'generate_order_php' => true, 'generate_thank_you' => false, 'auto_save_tracker' => false]);
}
$page = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"></head><body><form action="send.php"><input name="name"><input name="phone"></form></body></html>';
$sendPhp = "<?php\n\$data = ['ref' => '424242', 'api_key' => \"{$realKey}\", 'product_id' => 17976, 'landing_id' => '30695'];\n\$x['s'] = \$_POST['s'];\n\$m1_product_id = 555;\ncurl_init('https://m1.top/send_order/');";
$reworked = ['index.html' => $page, 'send.php' => $sendPhp];

$card = LeadForge::analyzeUploaded(m1Zip($reworked), 'offer.zip');
$f = $card['m1']['fields'] ?? [];
check('reworked: all three found in send.php', !empty($f['ref']['auto']) && !empty($f['api_key']['auto']) && !empty($f['product_id']['auto'])
    && ($f['product_id']['options'][0]['file'] ?? '') === 'send.php', json_encode($card['m1'] ?? null));
check('m1_product_id is not taken for product_id', count($f['product_id']['options'] ?? []) === 1 && $f['product_id']['options'][0]['label'] === '17976');
check('the card never carries the API key', strpos(json_encode($card), $realKey) === false && str_ends_with($f['api_key']['options'][0]['label'], substr($realKey, -4)));
check('a sender left in its own file is reported', ($card['m1']['senders'] ?? []) === ['send.php']);
$r = m1BuildZip($reworked, []);
$files = zipEntries($r);
check('reworked landing builds with nothing typed', ($r['ok'] ?? false) === true && strpos($files['order.php'] ?? '', "'offer_id'     => '17976'") !== false
    && strpos($files['order.php'] ?? '', "'ref' => '424242'") !== false && strpos($files['order.php'] ?? '', "'landing_id' => '30695'") !== false, (string) ($r['message'] ?? ''));
check('the build log warns about the left sender', (bool) array_filter($r['logs'] ?? [], fn($l) => str_contains($l, 'WARNING') && str_contains($l, 'send.php')));

// Two different product IDs: never guessed, the pick decides.
$two = $reworked + ['js/form.js' => "\$.post('//m1.top/send_order/', {product_id: '99999'});"];
$r = m1BuildZip($two, []);
check('two product IDs: the build asks instead of guessing', ($r['message'] ?? '') === 'm1_params_missing' && ($r['detail']['missing'] ?? []) === ['product_id'], json_encode($r['detail'] ?? null));
$opts2 = LeadForge::analyzeUploaded(m1Zip($two), 'offer.zip')['m1']['fields']['product_id'];
$pick = array_column($opts2['options'], 'id', 'label')['99999'] ?? '';
check('both are offered, none preselected', $opts2['auto'] === null && count($opts2['options']) === 2);
$files = zipEntries(m1BuildZip($two, ['m1' => ['picks' => ['product_id' => $pick]]]));
check('the picked product goes to order.php', strpos($files['order.php'] ?? '', "'offer_id'     => '99999'") !== false);
$files = zipEntries(m1BuildZip($two, ['offer_id' => '222', 'm1' => ['values' => ['product_id' => '111'], 'picks' => ['product_id' => $pick]]]));
check('a typed value beats the pick and the shared field', strpos($files['order.php'] ?? '', "'offer_id'     => '111'") !== false);

// Names in a PHP file that does not mention M1 are only a suggestion.
$split = ['index.html' => $page, 'config.php' => "<?php define('PRODUCT_ID', '17976'); \$ref = 424242; \$api_key = '{$realKey}';", 'send.php' => "<?php curl_init('https://m1.top/send_order/');"];
$f = LeadForge::analyzeUploaded(m1Zip($split), 'offer.zip')['m1']['fields'];
check('config without M1 in it: suggested, not used', $f['product_id']['auto'] === null && ($f['product_id']['options'][0]['label'] ?? '') === '17976' && $f['api_key']['auto'] === null && count($f['api_key']['options']) === 1);
check('…and the build waits for a confirmation', count(m1BuildZip($split, [])['detail']['missing'] ?? []) === 3);

// A landing LeadForge itself built, downloaded and uploaded again.
$own = static fn(string $net): array => ['index.html' => $page, 'order.php' => LeadForge::orderPhp(['network' => $net, 'api_key' => $realKey, 'offer_id' => '17976', 'geo' => 'ES', 'net_extra' => ['ref' => '424242']])];
$r = m1BuildZip($own('m1'), []);
check('our own M1 build is rebuilt from its order.php', ($r['ok'] ?? false) === true && strpos(zipEntries($r)['order.php'] ?? '', "'offer_id'     => '17976'") !== false, json_encode($r['detail'] ?? null));
$r = m1BuildZip($own('drcash'), []);
check("another network's order.php gives M1 nothing", count($r['detail']['missing'] ?? []) === 3, json_encode($r['detail'] ?? null));

// Auto routes to M1 while the panel holds another network's key.
$r = m1BuildZip($reworked, ['network' => 'drcash', 'api_key' => 'DRCASHKEYDRCASHKEY00', 'offer_id' => 'abcd'], $card);
$files = zipEntries($r);
check("another network's shared key is not sent to M1", ($r['ok'] ?? false) === true && strpos($files['order.php'] ?? '', 'DRCASHKEY') === false && strpos($files['order.php'] ?? '', $realKey) !== false, (string) ($r['message'] ?? ''));

@unlink($dir . '/index.html');
@rmdir($dir);
echo "\nleadforge_m1_test: " . ($fails === 0 ? 'OK' : 'FAILED') . " ($checks checks)\n";
exit($fails === 0 ? 0 : 1);
