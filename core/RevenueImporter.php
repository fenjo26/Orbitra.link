<?php
// core/RevenueImporter.php
//
// Revenue Aggregator, revenue side: writes the partner cabinet's records
// (ReferOn, Affilka, Generic API …) into revenue_records — the "Real Revenue"
// of the reports. Shared by aggregator_cron.php and the manual "Sync now" in
// api.php so both behave identically.
//
// Rules:
//  - Upsert, never skip. A record already imported is UPDATED when the
//    cabinet restates it (hold → approved, chargeback, revshare recount) —
//    the rev_stats_upd trigger keeps frozen stats in step.
//  - Every row has a stable key. The cabinet's own id when it sends one;
//    otherwise a hash of what identifies the event (click, type, date,
//    player, sub id, brand, country). Rows of one fetch sharing a hash are
//    summed — an aggregated report is one total per key, and the fetch
//    window always covers whole days. A UNIQUE index enforces the key.
//  - Amounts are stored in the tracker's currency, like postback payouts;
//    amount_original / currency_original keep what the cabinet sent. A
//    currency with no known rate is stored as is (currency = the original).
//  - clicks.revenue is NOT touched: it carries postback revenue only (see
//    core/ClickRevenue.php). Real revenue is read from revenue_records.

require_once __DIR__ . '/CurrencyRates.php';

final class RevenueImporter
{
    /** Columns and the key index; idempotent. Called by migration 92 and before every import. */
    public static function ensureSchema(PDO $pdo): void
    {
        $cols = array_column($pdo->query('PRAGMA table_info(revenue_records)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!$cols) {
            return; // Table not created yet — config.php creates it with the base schema first.
        }
        foreach ([
            'amount_original' => 'REAL',
            'currency_original' => 'TEXT',
            'updated_at' => 'DATETIME',
        ] as $col => $type) {
            if (!in_array($col, $cols, true)) {
                $pdo->exec("ALTER TABLE revenue_records ADD COLUMN $col $type");
            }
        }
    }

    /** UNIQUE(connection_id, external_id) — only once legacy duplicates are gone. */
    public static function ensureKeyIndex(PDO $pdo): void
    {
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_revenue_records_conn_key ON revenue_records(connection_id, external_id)');
    }

    /** The cabinet's id, or a hash of the event's identity (prefixed "k:"). */
    public static function recordKey(array $rec): string
    {
        $ext = trim((string) ($rec['external_id'] ?? ''));
        if ($ext !== '') {
            return $ext;
        }
        $identity = [
            trim((string) ($rec['click_id'] ?? '')),
            strtolower(trim((string) ($rec['event_type'] ?? 'ftd'))) ?: 'ftd',
            substr(trim((string) ($rec['event_date'] ?? '')), 0, 10),
            trim((string) ($rec['player_id'] ?? '')),
            trim((string) ($rec['sub_id'] ?? '')),
            trim((string) ($rec['brand'] ?? '')),
            strtoupper(trim((string) ($rec['country'] ?? ''))),
        ];
        return 'k:' . sha1(json_encode($identity, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Amount in the tracker currency.
     *
     * @return array{0: float, 1: string} [amount, currency it is in]
     */
    public static function toTrackerCurrency(PDO $pdo, float $amount, string $currency, string $trackerCurrency): array
    {
        $currency = strtoupper(trim($currency)) ?: 'USD';
        if ($currency === $trackerCurrency || $amount == 0.0) {
            return [$amount, $trackerCurrency];
        }
        $rates = CurrencyRates::table($pdo);
        if (!isset($rates[$currency], $rates[$trackerCurrency])) {
            // No rate: keep it honest — the row stays in its own currency.
            return [$amount, $currency];
        }
        return [round(CurrencyRates::convert($pdo, $amount, $currency, $trackerCurrency), 6), $trackerCurrency];
    }

    /**
     * Upsert one fetch of records for a connection. The caller owns the
     * transaction.
     *
     * @param array<int, array> $records engine output (external_id, click_id, amount, currency, …)
     * @return array{fetched:int, matched:int, new:int, updated:int, unchanged:int}
     */
    public static function import(PDO $pdo, int $connectionId, array $records, ?string $today = null): array
    {
        self::ensureSchema($pdo);
        $today = $today ?? date('Y-m-d');
        $trackerCurrency = CurrencyRates::trackerCurrency($pdo);

        // 1. Normalise and fold rows sharing a key.
        $rows = [];
        foreach ($records as $rec) {
            if (!is_array($rec)) {
                continue;
            }
            $rec['event_type'] = trim((string) ($rec['event_type'] ?? '')) ?: 'ftd';
            $rec['event_date'] = substr(trim((string) ($rec['event_date'] ?? '')), 0, 10) ?: $today;
            $key = self::recordKey($rec);
            $synthetic = str_starts_with($key, 'k:');

            $origAmount = (float) ($rec['amount'] ?? 0);
            $origCurrency = strtoupper(trim((string) ($rec['currency'] ?? ''))) ?: 'USD';
            [$amount, $currency] = self::toTrackerCurrency($pdo, $origAmount, $origCurrency, $trackerCurrency);

            if (isset($rows[$key]) && $synthetic) {
                // Same event identity twice in one aggregated fetch: one total.
                $row = &$rows[$key];
                if ($row['currency'] === $currency) {
                    $row['amount'] += $amount;
                } // else: a currency we cannot add up — keep the first.
                $row['amount_original'] = $row['currency_original'] === $origCurrency
                    ? $row['amount_original'] + $origAmount
                    : $row['amount_original'];
                unset($row);
                continue;
            }
            // A repeated cabinet id: the later row is the newer state.
            $rows[$key] = [
                'external_id' => $key,
                'click_id' => ($c = trim((string) ($rec['click_id'] ?? ''))) !== '' ? $c : null,
                'player_id' => $rec['player_id'] ?? null,
                'event_type' => $rec['event_type'],
                'amount' => $amount,
                'currency' => $currency,
                'amount_original' => $origAmount,
                'currency_original' => $origCurrency,
                'country' => $rec['country'] ?? null,
                'brand' => $rec['brand'] ?? null,
                'sub_id' => $rec['sub_id'] ?? null,
                'event_date' => $rec['event_date'],
                'raw_json' => $rec['raw_json'] ?? null,
            ];
        }

        // 2. Upsert.
        $stats = ['fetched' => count($records), 'matched' => 0, 'new' => 0, 'updated' => 0, 'unchanged' => 0];
        $clickCheck = $pdo->prepare('SELECT 1 FROM clicks WHERE id = ? LIMIT 1');
        $find = $pdo->prepare('SELECT id, click_id, amount, currency, event_type, event_date, is_matched FROM revenue_records WHERE connection_id = ? AND external_id = ? LIMIT 1');
        $insert = $pdo->prepare('INSERT INTO revenue_records
            (connection_id, external_id, click_id, player_id, event_type, amount, currency, amount_original, currency_original,
             country, brand, sub_id, event_date, raw_json, is_matched, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, datetime(\'now\'))');
        $update = $pdo->prepare('UPDATE revenue_records SET
            click_id = ?, player_id = ?, event_type = ?, amount = ?, currency = ?, amount_original = ?, currency_original = ?,
            country = ?, brand = ?, sub_id = ?, event_date = ?, raw_json = ?, is_matched = ?, updated_at = datetime(\'now\')
            WHERE id = ?');

        foreach ($rows as $key => $r) {
            $isMatched = 0;
            if ($r['click_id'] !== null) {
                $clickCheck->execute([$r['click_id']]);
                $isMatched = $clickCheck->fetchColumn() ? 1 : 0;
                $clickCheck->closeCursor();
            }
            $stats['matched'] += $isMatched;

            $find->execute([$connectionId, $key]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            $find->closeCursor();

            $values = [
                $r['click_id'], $r['player_id'], $r['event_type'], round($r['amount'], 6), $r['currency'],
                round($r['amount_original'], 6), $r['currency_original'], $r['country'], $r['brand'], $r['sub_id'],
                $r['event_date'], $r['raw_json'], $isMatched,
            ];

            if (!$existing) {
                $insert->execute(array_merge([$connectionId, $key], $values));
                $stats['new']++;
                continue;
            }
            $changed = abs((float) $existing['amount'] - round($r['amount'], 6)) > 0.000001
                || (string) $existing['currency'] !== $r['currency']
                || (string) ($existing['click_id'] ?? '') !== (string) ($r['click_id'] ?? '')
                || (string) $existing['event_type'] !== $r['event_type']
                || (string) $existing['event_date'] !== $r['event_date']
                || (int) $existing['is_matched'] !== $isMatched;
            if ($changed) {
                $update->execute(array_merge($values, [(int) $existing['id']]));
                $stats['updated']++;
            } else {
                $stats['unchanged']++;
            }
        }
        return $stats;
    }

    /** Attach records whose click arrived after them. Returns how many matched. */
    public static function rematch(PDO $pdo): int
    {
        return $pdo->exec("UPDATE revenue_records SET is_matched = 1, updated_at = datetime('now')
            WHERE is_matched = 0 AND click_id IS NOT NULL AND click_id != ''
              AND EXISTS (SELECT 1 FROM clicks WHERE clicks.id = revenue_records.click_id)") ?: 0;
    }

    /**
     * One-time cleanup of data the old importer left (migration 92):
     *  1. amount_original / currency_original backfilled;
     *  2. every row gets its key (keyless rows get the hash key);
     *  3. duplicates per (connection, key) collapse onto the newest row — the
     *     old importer re-inserted keyless rows on every sync;
     *  4. foreign-currency amounts converted to the tracker currency;
     *  5. clicks.revenue of every click with aggregator records recomputed
     *     from its postbacks alone (the old importer added amounts into it);
     *  6. the UNIQUE key index.
     *
     * @return array{keyed:int, deleted:int, converted:int, clicks_recomputed:int}
     */
    public static function migrateLegacy(PDO $pdo): array
    {
        $out = ['keyed' => 0, 'deleted' => 0, 'converted' => 0, 'clicks_recomputed' => 0];
        self::ensureSchema($pdo);

        $pdo->exec('UPDATE revenue_records SET amount_original = amount WHERE amount_original IS NULL');
        $pdo->exec("UPDATE revenue_records SET currency_original = COALESCE(NULLIF(UPPER(TRIM(currency)), ''), 'USD') WHERE currency_original IS NULL");

        // 2. Keys.
        $keyless = $pdo->query("SELECT id, click_id, event_type, event_date, player_id, sub_id, brand, country
            FROM revenue_records WHERE external_id IS NULL OR TRIM(external_id) = ''")->fetchAll(PDO::FETCH_ASSOC);
        $setKey = $pdo->prepare('UPDATE revenue_records SET external_id = ? WHERE id = ?');
        foreach ($keyless as $row) {
            $setKey->execute([self::recordKey($row), (int) $row['id']]);
            $out['keyed']++;
        }
        $pdo->exec('UPDATE revenue_records SET external_id = TRIM(external_id) WHERE external_id != TRIM(external_id)');

        // 3. Duplicates: keep the newest row of each key.
        $out['deleted'] = (int) $pdo->exec('DELETE FROM revenue_records WHERE id NOT IN (
            SELECT MAX(id) FROM revenue_records GROUP BY connection_id, external_id)');

        // 4. Currency.
        $trackerCurrency = CurrencyRates::trackerCurrency($pdo);
        $foreign = $pdo->prepare('SELECT id, amount_original, currency_original FROM revenue_records WHERE UPPER(COALESCE(currency, \'\')) != ?');
        $foreign->execute([$trackerCurrency]);
        $setAmount = $pdo->prepare('UPDATE revenue_records SET amount = ?, currency = ? WHERE id = ?');
        foreach ($foreign->fetchAll(PDO::FETCH_ASSOC) as $row) {
            [$amount, $currency] = self::toTrackerCurrency($pdo, (float) $row['amount_original'], (string) $row['currency_original'], $trackerCurrency);
            if ($currency === $trackerCurrency) {
                $setAmount->execute([$amount, $currency, (int) $row['id']]);
                $out['converted']++;
            }
        }

        // 5. clicks.revenue back to postbacks only.
        require_once __DIR__ . '/ClickRevenue.php';
        $clickIds = $pdo->query("SELECT DISTINCT click_id FROM revenue_records WHERE click_id IS NOT NULL AND click_id != ''")->fetchAll(PDO::FETCH_COLUMN);
        $exists = $pdo->prepare('SELECT 1 FROM clicks WHERE id = ? LIMIT 1');
        $present = [];
        foreach ($clickIds as $cid) {
            $exists->execute([$cid]);
            if ($exists->fetchColumn()) {
                $present[] = (string) $cid;
            }
            $exists->closeCursor();
        }
        orbitraRecomputeClickTotals($pdo, $present);
        $out['clicks_recomputed'] = count($present);

        // 6. Key index.
        self::ensureKeyIndex($pdo);
        return $out;
    }
}
