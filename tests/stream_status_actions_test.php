<?php
// Stream / landing status actions (core/stream_action.php): 403, 404, 500 and
// 503 answer with the right status and an error page, 503 says Retry-After,
// unknown types keep the legacy HTML meaning. Real HTTP through php -S.
//
//     php tests/stream_status_actions_test.php

$failed = 0;
$check = static function (bool $ok, string $label) use (&$failed): void {
    echo ($ok ? '  ok  ' : 'FAIL  ') . $label . "\n";
    $failed += $ok ? 0 : 1;
};

$dir = sys_get_temp_dir() . '/orbitra_status_actions_' . bin2hex(random_bytes(6));
mkdir($dir);
copy(__DIR__ . '/../core/stream_action.php', $dir . '/stream_action.php');
file_put_contents($dir . '/router.php', '<?php require __DIR__ . "/stream_action.php"; performTrackerAction($_GET["t"] ?? "", $_GET["p"] ?? "");');
$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $dir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

$get = static function (string $query) use ($port): array {
    $ch = curl_init("http://127.0.0.1:$port/?$query");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 5]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [$code, substr($raw, 0, $headerSize), substr($raw, $headerSize)];
};

try {
    require_once __DIR__ . '/../core/stream_action.php';
    $types = orbitraTrackerActionTypes();
    $check(in_array('forbidden', $types, true) && in_array('server_error', $types, true) && in_array('unavailable', $types, true), 'new types are in the shared list');

    foreach ([['forbidden', 403, 'Forbidden'], ['server_error', 500, 'Internal Server Error'], ['unavailable', 503, 'Service Temporarily Unavailable']] as [$type, $code, $reason]) {
        [$got, $headers, $body] = $get('t=' . $type);
        $check($got === $code, "$type answers $code (got $got)");
        $check(str_contains($body, "<title>$code $reason</title>") && str_contains($body, '<center>nginx</center>'), "$type: stock nginx error page");
        $check(!str_contains(strtolower($body), 'orbitra'), "$type: page does not name the tracker");
    }
    [, $headers] = $get('t=unavailable');
    $check(stripos($headers, 'Retry-After: 3600') !== false, '503 carries Retry-After');
    [, $headers] = $get('t=forbidden');
    $check(stripos($headers, 'Retry-After') === false, '403 has no Retry-After');

    [$got] = $get('t=not_found');
    $check($got === 404, '404 unchanged');
    [$got, , $body] = $get('t=show_text&p=hello');
    $check($got === 200 && $body === 'hello', 'show_text unchanged');
    [$got, , $body] = $get('t=bogus&p=' . rawurlencode('<b>x</b>'));
    $check($got === 200 && $body === '<b>x</b>', 'unknown type keeps the legacy HTML meaning');
} finally {
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob($dir . '/*'));
    rmdir($dir);
}

echo $failed === 0 ? "\nALL TESTS PASSED\n" : "\n$failed TESTS FAILED\n";
exit($failed === 0 ? 0 : 1);
