<?php
/**
 * The freeze moves its watermark while clicks are being written. A cursor left
 * open before that pinned an old snapshot, and one click written in between
 * failed the whole minute task with "database is locked", WAL loop included.
 *
 * Usage: php tests/stats_freeze_busy_test.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/lib/http.php';

$failures = 0;
function check(bool $ok, string $label): void
{
    global $failures;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    $failures += $ok ? 0 : 1;
}

/** Another connection writes a click right before the watermark is stored. */
class BusyPdo extends PDO
{
    public ?PDO $writer = null;
    public int $written = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->writer && str_contains($query, "INSERT INTO settings") && str_contains($query, 'stats_frozen_through_hour')) {
            $this->writer->exec("INSERT INTO clicks (id, campaign_id, ip, user_agent) VALUES ('busy-" . ++$this->written . "', 1, '1.1.1.1', 'UA')");
        }
        return parent::prepare($query, $options);
    }
}

$harness = new OrbitraTestHarness(dirname(__DIR__));
$harness->useProductionRouter();
$harness->start();
try {
    $pdo = $harness->getPdo();
    $file = (string) $pdo->query("SELECT file FROM pragma_database_list WHERE name = 'main'")->fetchColumn();
    $work = (string) $harness->getWorkingDir();
    function orbitraStatsSetting(PDO $pdo, string $key, string $default): string    // from config.php
    {
        $stmt = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? $default : (string) $value;
    }
    function orbitraStatsRollupSchema(PDO $pdo): void {}
    require_once $work . '/core/stats_freeze.php';

    foreach (['no clicks' => null, 'a gap before the oldest click' => gmdate('Y-m-d H:i:s', time() - 3600)] as $case => $clickAt) {
        $pdo->exec('DELETE FROM clicks');
        if ($clickAt !== null) {
            $pdo->exec("INSERT INTO clicks (id, campaign_id, ip, user_agent, created_at) VALUES ('old', 1, '1.1.1.1', 'UA', '$clickAt')");
        }
        $pdo->exec("DELETE FROM settings WHERE key = 'stats_frozen_through_hour'");
        $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('conversions_rebuild_state', 'done')");
        $busy = new BusyPdo('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $busy->exec('PRAGMA busy_timeout = 2000');
        $busy->writer = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $error = '';
        try {
            $state = orbitraStatsFreezeTick($busy, 5.0, 0);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
        check($busy->written > 0 && $error === '' && $state['watermark'] === $state['target'], "$case: the watermark moves while clicks are written" . ($error !== '' ? " ($error)" : ''));
        unset($busy);
    }
} finally {
    $harness->stop();
}
echo $failures === 0 ? "ALL PASS\n" : "$failures check(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
