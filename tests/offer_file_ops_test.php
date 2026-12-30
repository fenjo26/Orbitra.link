<?php
declare(strict_types=1);

/**
 * Test for local offer file operations:
 *  - orbitraOfferFilePath resolution & containment
 *  - orbitraOfferEditableExtensions whitelist
 *  - file create, read, save, rename, delete
 */

$repoRoot = dirname(__DIR__);
$src = file_get_contents($repoRoot . '/api.php');

$extractFunction = static function (string $name) use ($src): string {
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\(.*?\n\}/ms', $src, $m)) {
        fwrite(STDERR, "could not extract function {$name} from api.php\n");
        exit(1);
    }
    // __DIR__ inside eval'd code is tests/; point it back at the repo root.
    return str_replace('__DIR__', var_export(dirname(__DIR__), true), $m[0]);
};

eval($extractFunction('orbitraOfferFilePath'));
eval($extractFunction('orbitraOfferEditableExtensions'));
eval($extractFunction('orbitraLandingEditableExtensions'));
eval($extractFunction('orbitraFileTypeRefusal'));
eval($extractFunction('orbitraMayWritePhp'));
eval($extractFunction('orbitraGuardPhpWrite'));
eval($extractFunction('orbitraGuardedWriteOk'));
eval($extractFunction('orbitraGuardPhpFile'));
require_once $repoRoot . '/core/PhpLanding.php';
// PHP writes are admin-only; tests/security_report_265_test.php covers the refusal.
$_SESSION = ['role' => 'admin'];

$testOfferId = 99999;
$testDir = $repoRoot . '/offers/' . $testOfferId;

// Cleanup any old test directory
if (is_dir($testDir)) {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($testDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $fileinfo) {
        $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
        $todo($fileinfo->getRealPath());
    }
    rmdir($testDir);
}

mkdir($testDir, 0775, true);

function assertOk($condition, $msg) {
    if (!$condition) {
        echo "FAIL: $msg\n";
        exit(1);
    }
    echo "ok  $msg\n";
}

// 0. Issue #28: .php is editable exactly while "Allow PHP landings" is on, for
// landings and offers alike, and every .php write gets the ZIP upload's scan.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)');
$pdo->exec("INSERT INTO settings (key, value) VALUES ('allow_php_landings', '1')");
assertOk(in_array('php', orbitraLandingEditableExtensions(), true), 'Landing editor allows .php when PHP landings are on');
assertOk(in_array('php', orbitraOfferEditableExtensions(), true), 'Offer editor allows .php when PHP landings are on');
$pdo->exec("UPDATE settings SET value = '0' WHERE key = 'allow_php_landings'");
assertOk(!in_array('php', orbitraLandingEditableExtensions(), true), 'Landing editor refuses .php when PHP landings are off');
assertOk(!in_array('php', orbitraOfferEditableExtensions(), true), 'Offer editor refuses .php when PHP landings are off');
assertOk(strpos(orbitraFileTypeRefusal('php'), 'Allow PHP landings') !== false, 'The .php refusal names the setting');
assertOk(orbitraFileTypeRefusal('exe') === 'This file type is not allowed: .exe', 'Other refusals keep their wording');
$pdo->exec("UPDATE settings SET value = '1' WHERE key = 'allow_php_landings'");

$g = orbitraGuardPhpWrite('page.html', '<?php system("id");');
assertOk($g['ok'] && $g['content'] === '<?php system("id");', 'Non-.php writes are not scanned');
$g = orbitraGuardPhpWrite('form.php', '<?php system("id");');
assertOk(!$g['ok'] && strpos($g['message'], 'system') !== false, 'A .php write calling system() is refused');
$g = orbitraGuardPhpWrite('form.PHP', '<?php eval($x);');
assertOk(!$g['ok'], 'The scan is not fooled by an upper-case extension');
$g = orbitraGuardPhpWrite('form.php', '<?php ini_set("display_errors", 1); echo "hi";');
assertOk($g['ok'] && strpos($g['content'], 'ini_set') === false && $g['stripped'] === ['ini_set'], 'Soft calls are stripped and reported');
assertOk(isset(orbitraGuardedWriteOk($g)['warning']), 'A stripped write reports a warning');
$g = orbitraGuardPhpWrite('form.php', '<?php echo "ok";');
assertOk($g['ok'] && !isset(orbitraGuardedWriteOk($g)['warning']), 'Clean PHP saves as is, no warning');
$tmp = tempnam(sys_get_temp_dir(), 'orbphp');
file_put_contents($tmp, '<?php set_time_limit(0); echo 1;');
$g = orbitraGuardPhpFile($tmp, 'renamed.php');
assertOk($g['ok'] && strpos((string) file_get_contents($tmp), 'set_time_limit') === false, 'Rename/upload to .php rewrites the file stripped');
file_put_contents($tmp, '<?php exec("ls");');
assertOk(!orbitraGuardPhpFile($tmp, 'x.php')['ok'], 'Rename/upload of a file calling exec() to .php is refused');
assertOk(orbitraGuardPhpFile($tmp, 'x.txt')['ok'], 'Rename to a non-.php name is not scanned');
@unlink($tmp);

// 1. Test orbitraOfferFilePath containment
assertOk(orbitraOfferFilePath($testOfferId, 'index.html', false) !== null, 'Allows relative path inside offer');
assertOk(orbitraOfferFilePath($testOfferId, 'sub/folder/style.css', false) !== null, 'Allows subfolder relative path inside offer');
assertOk(orbitraOfferFilePath($testOfferId, '../outside.php', false) === null, 'Rejects ../ traversal');
assertOk(orbitraOfferFilePath($testOfferId, '../../config.php', false) === null, 'Rejects deep ../ traversal');
assertOk(orbitraOfferFilePath(0, 'index.html', false) === null, 'Rejects zero ID');
assertOk(orbitraOfferFilePath(-1, 'index.html', false) === null, 'Rejects negative ID');

// 2. Test file creation
$indexPath = orbitraOfferFilePath($testOfferId, 'index.html', false);
file_put_contents($indexPath, '<h1>Hello Offer</h1>');
assertOk(is_file($indexPath), 'index.html created');

// 3. Test reading content
$readPath = orbitraOfferFilePath($testOfferId, 'index.html', true);
assertOk($readPath !== null && file_get_contents($readPath) === '<h1>Hello Offer</h1>', 'Read index.html content matches');

// 4. Test saving modified content
file_put_contents($readPath, '<h1>Updated Offer</h1>');
assertOk(file_get_contents($readPath) === '<h1>Updated Offer</h1>', 'Updated index.html content saved');

// 5. Test subfolder file creation & rename
$subPath = orbitraOfferFilePath($testOfferId, 'css/style.css', false);
@mkdir(dirname($subPath), 0775, true);
file_put_contents($subPath, 'body { color: red; }');
assertOk(is_file($subPath), 'css/style.css created');

$newSubPath = orbitraOfferFilePath($testOfferId, 'css/main.css', false);
rename($subPath, $newSubPath);
assertOk(!is_file($subPath) && is_file($newSubPath), 'css/style.css renamed to css/main.css');

// 6. Test delete
unlink($newSubPath);
assertOk(!is_file($newSubPath), 'css/main.css deleted');

// Clean up test directory
$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($testDir, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($files as $fileinfo) {
    $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
    $todo($fileinfo->getRealPath());
}
rmdir($testDir);

echo "offer_file_ops_test: all assertions passed\n";
