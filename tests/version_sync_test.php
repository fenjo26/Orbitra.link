<?php
// version.php (ORBITRA_VERSION) and version.json must name the same release.
// check_update / ping / the panel read the PHP constant, the updater's
// "latest" comes from version.json — a release that bumps only one of them
// leaves every server on "update available" forever, even after a good pull
// (1.8.8 shipped with version.php still at 1.8.7).
require __DIR__ . '/../version.php';
// 2.5.4 shipped with version.php truncated to 0 bytes: the constant was
// simply missing, and every panel showed the '0.9.2.9' fallback as its
// current version (and built a server-setup command for tag v0.9.2.9).
if (!defined('ORBITRA_VERSION') || !preg_match('/^\d+\.\d+\.\d+(\.\d+)?$/', (string) ORBITRA_VERSION)) {
    fwrite(STDERR, "FAIL: version.php does not define ORBITRA_VERSION (empty or broken file)\n");
    exit(1);
}
$json = json_decode((string) file_get_contents(__DIR__ . '/../version.json'), true);
$jsonVersion = is_array($json) ? (string) ($json['version'] ?? '') : '';
if ($jsonVersion === '' || $jsonVersion !== ORBITRA_VERSION) {
    fwrite(STDERR, "FAIL: version.php " . ORBITRA_VERSION . " != version.json {$jsonVersion}\n");
    exit(1);
}
echo "OK: version.php and version.json both at " . ORBITRA_VERSION . "\n";
