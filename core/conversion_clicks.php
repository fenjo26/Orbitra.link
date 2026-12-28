<?php
/**
 * What is kept of a click once cleanup removes it, for the clicks that
 * converted. A conversion outlives its click; without this copy its language,
 * city and URL parameters were gone from the conversion log and the exports.
 *
 * The copy is made right before the deletion, so clicks still in the table are
 * never duplicated and recording a click or a conversion costs nothing extra.
 * It lives as long as a conversion or a CRM lead refers to it.
 */

const ORBITRA_CONVERSION_CLICK_COLUMNS = [
    'id', 'created_at', 'stream_id', 'language', 'region', 'city', 'isp', 'domain', 'referer',
    'user_agent', 'device_type', 'os', 'browser', 'parameters_json',
];

/** Migration 103. Idempotent. */
function orbitraConversionClicksSchema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS conversion_clicks (
        id TEXT PRIMARY KEY,
        created_at DATETIME,
        stream_id INTEGER,
        language TEXT,
        region TEXT,
        city TEXT,
        isp TEXT,
        domain TEXT,
        referer TEXT,
        user_agent TEXT,
        device_type TEXT,
        os TEXT,
        browser TEXT,
        parameters_json TEXT
    ) WITHOUT ROWID');
}

/**
 * Copy the converted clicks a deletion is about to remove. $whereSql is the
 * deletion's own condition over `clicks`. Throws when the copy fails: the
 * caller must not go on deleting.
 */
function orbitraKeepConvertedClicks(PDO $pdo, string $whereSql, array $params = [], int $chunk = 2000): int
{
    $columns = implode(', ', ORBITRA_CONVERSION_CLICK_COLUMNS);
    $stmt = $pdo->prepare("INSERT OR IGNORE INTO conversion_clicks ($columns)
        SELECT $columns FROM clicks
        WHERE ($whereSql)
          AND EXISTS (SELECT 1 FROM conversions kcv WHERE kcv.click_id = clicks.id)
          AND NOT EXISTS (SELECT 1 FROM conversion_clicks kck WHERE kck.id = clicks.id)
        LIMIT $chunk");
    $total = 0;
    do {
        $stmt->execute($params);
        $kept = $stmt->rowCount();
        $total += $kept;
    } while ($kept >= $chunk);
    return $total;
}

/** Drop copies nothing refers to any more (their conversions were deleted). */
function orbitraPurgeOrphanConversionClicks(PDO $pdo): int
{
    return (int) $pdo->exec('DELETE FROM conversion_clicks
        WHERE NOT EXISTS (SELECT 1 FROM conversions cv WHERE cv.click_id = conversion_clicks.id)
          AND NOT EXISTS (SELECT 1 FROM crm_leads l WHERE l.click_id = conversion_clicks.id)');
}

/** JOIN of the click behind a row, or of its kept copy: aliases cl and ck. */
function orbitraClickOrKeptJoinSql(string $clickIdExpr): string
{
    return "LEFT JOIN clicks cl ON cl.id = $clickIdExpr
                LEFT JOIN conversion_clicks ck ON cl.id IS NULL AND ck.id = $clickIdExpr";
}

/** A click column read from whichever of the two exists. */
function orbitraClickOrKeptCol(string $column): string
{
    return "COALESCE(cl.$column, ck.$column)";
}
