<?php
/**
 * Keitaro -> Orbitra importer.
 *
 * Accepts a mysqldump SQL file with CREATE TABLE + INSERT INTO ... VALUES (...) statements
 * and imports the "metadata" entities into Orbitra SQLite:
 * - affiliate networks ("companies")
 * - offers
 * - domains
 *
 * This file intentionally does NOT execute the SQL dump against any DB engine.
 * It parses a limited subset and uses prepared statements to insert into SQLite.
 */

declare(strict_types=1);

require_once __DIR__ . '/admin_access.php';

function orbitraKeitaroLoadSqlDump(string $path, int $maxBytes = 104857600): string
{
    if (!is_file($path)) {
        throw new RuntimeException("SQL file not found");
    }

    $size = filesize($path);
    if (is_int($size) && $size > $maxBytes) {
        throw new RuntimeException("SQL file is too large (" . $size . " bytes)");
    }

    $raw = file_get_contents($path);
    if (!is_string($raw)) {
        throw new RuntimeException("Failed to read SQL file");
    }

    // Support a gzip-compressed dump. Detected by the gzip magic bytes, NOT by
    // the file name: the panel hands over PHP's upload temp file
    // ($_FILES['sql_file']['tmp_name'], e.g. /tmp/phpA1b2C3), which never ends
    // in .gz — an extension check left every uploaded .sql.gz undecoded, and
    // the parser then found zero tables in the binary and imported nothing.
    if (strncmp($raw, "\x1f\x8b", 2) === 0) {
        if (!function_exists('gzdecode')) {
            throw new RuntimeException("gzdecode is not available on this server");
        }
        $decoded = @gzdecode($raw);
        if (!is_string($decoded) || $decoded === '') {
            throw new RuntimeException("Failed to decode .gz SQL dump");
        }
        return $decoded;
    }

    return $raw;
}

function orbitraKeitaroExtractCreateTableColumns(string $sql, string $table): array
{
    // Capture column definitions within CREATE TABLE ... ( ... ) ENGINE=...
    $re = '/CREATE\\s+TABLE\\s+`' . preg_quote($table, '/') . '`\\s*\\((.*?)\\)\\s*ENGINE=/si';
    if (!preg_match($re, $sql, $m)) {
        return [];
    }

    $inner = (string) $m[1];
    $cols = [];

    // Column lines start with optional whitespace and a backtick.
    // Example:   `id` int(11) NOT NULL AUTO_INCREMENT,
    $lines = preg_split("/\\r\\n|\\n|\\r/", $inner);
    if (!is_array($lines)) return [];

    foreach ($lines as $line) {
        if (preg_match('/^\\s*`([^`]+)`\\s+/u', (string) $line, $mm)) {
            $cols[] = (string) $mm[1];
        }
    }

    return $cols;
}

function orbitraKeitaroFindStatementEnd(string $sql, int $start): int
{
    // Find the ';' that terminates an INSERT statement, skipping over
    // single-quoted string literals. Values commonly contain semicolons
    // (HTML, URLs, serialized blobs); a naive lazy ".*?;" match cut the
    // statement at the first one inside a literal and silently dropped the
    // remaining rows of the INSERT. Handles both MySQL escapes (\\', \\n)
    // and doubled quotes ('') inside literals. An unterminated statement
    // (truncated dump) yields the rest of the file.
    $len = strlen($sql);
    $i = $start;
    $inString = false;
    while ($i < $len) {
        $ch = $sql[$i];
        if ($inString) {
            if ($ch === '\\') {
                $i += 2; // skip the escaped char
                continue;
            }
            if ($ch === "'") {
                if (($i + 1) < $len && $sql[$i + 1] === "'") {
                    $i += 2; // '' is an escaped quote inside the literal
                    continue;
                }
                $inString = false;
            }
            $i++;
            continue;
        }
        if ($ch === "'") {
            $inString = true;
            $i++;
            continue;
        }
        if ($ch === ';') {
            return $i;
        }
        $i++;
    }
    return $len;
}

function orbitraKeitaroExtractInsertValueBlobs(string $sql, string $table): array
{
    // Extract each INSERT ... VALUES <blob>; — the blob runs to the first ';'
    // that sits OUTSIDE any string literal (see orbitraKeitaroFindStatementEnd).
    $re = '/INSERT\\s+INTO\\s+`' . preg_quote($table, '/') . '`\\s+VALUES\\s*/si';
    if (!preg_match_all($re, $sql, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        return [];
    }
    $out = [];
    foreach ($m as $row) {
        $start = (int) $row[0][1] + strlen((string) $row[0][0]);
        $end = orbitraKeitaroFindStatementEnd($sql, $start);
        $blob = substr($sql, $start, $end - $start);
        if ($blob !== false && trim($blob) !== '') {
            $out[] = $blob;
        }
    }
    return $out;
}

function orbitraKeitaroParseMySqlValue(string $s, int &$i)
{
    $len = strlen($s);
    while ($i < $len && ctype_space($s[$i])) $i++;

    if ($i >= $len) {
        return null;
    }

    // NULL literal
    if (strncasecmp(substr($s, $i, 4), 'NULL', 4) === 0) {
        $i += 4;
        return null;
    }

    // Quoted string
    if ($s[$i] === "'") {
        $i++; // skip opening quote
        $out = '';
        while ($i < $len) {
            $ch = $s[$i];
            if ($ch === '\\') {
                $i++;
                if ($i >= $len) break;
                $esc = $s[$i];
                // MySQL dump escapes
                if ($esc === 'n') $out .= "\n";
                elseif ($esc === 'r') $out .= "\r";
                elseif ($esc === 't') $out .= "\t";
                elseif ($esc === '0') $out .= "\0";
                elseif ($esc === 'Z') $out .= chr(26);
                else $out .= $esc;
                $i++;
                continue;
            }
            if ($ch === "'") {
                // MySQL can represent a quote as '' inside a string
                if (($i + 1) < $len && $s[$i + 1] === "'") {
                    $out .= "'";
                    $i += 2;
                    continue;
                }
                $i++; // skip closing quote
                return $out;
            }
            $out .= $ch;
            $i++;
        }
        return $out;
    }

    // Unquoted: number / bare token
    $start = $i;
    while ($i < $len) {
        $ch = $s[$i];
        if ($ch === ',' || $ch === ')') break;
        $i++;
    }
    $raw = trim(substr($s, $start, $i - $start));
    if ($raw === '') return '';

    if (preg_match('/^-?\\d+$/', $raw)) return (int) $raw;
    if (preg_match('/^-?\\d+\\.\\d+$/', $raw)) return (float) $raw;
    return $raw;
}

function orbitraKeitaroParseInsertValuesBlob(string $blob, array $columns): array
{
    $rows = [];
    $s = trim($blob);
    $len = strlen($s);
    $i = 0;

    while ($i < $len) {
        while ($i < $len && (ctype_space($s[$i]) || $s[$i] === ',')) $i++;
        if ($i >= $len) break;
        if ($s[$i] !== '(') {
            // Unexpected token; bail out to avoid wrong imports.
            throw new RuntimeException("Unexpected INSERT values format near: " . substr($s, max(0, $i - 10), 40));
        }
        $i++; // skip '('

        $vals = [];
        while ($i < $len) {
            $vals[] = orbitraKeitaroParseMySqlValue($s, $i);
            while ($i < $len && ctype_space($s[$i])) $i++;
            if ($i >= $len) break;
            if ($s[$i] === ',') {
                $i++; // next value
                continue;
            }
            if ($s[$i] === ')') {
                $i++; // end row
                break;
            }
            // Unexpected char
            throw new RuntimeException("Unexpected char in row values: " . $s[$i]);
        }

        if (!empty($columns)) {
            $assoc = [];
            foreach ($columns as $idx => $col) {
                $assoc[$col] = $vals[$idx] ?? null;
            }
            $rows[] = $assoc;
        } else {
            $rows[] = $vals;
        }
    }

    return $rows;
}

function orbitraKeitaroParseSqlDump(string $path, array $tables): array
{
    $sql = orbitraKeitaroLoadSqlDump($path);
    $out = [];

    foreach ($tables as $table) {
        $cols = orbitraKeitaroExtractCreateTableColumns($sql, $table);
        $blobs = orbitraKeitaroExtractInsertValueBlobs($sql, $table);
        $rows = [];
        foreach ($blobs as $blob) {
            $rows = array_merge($rows, orbitraKeitaroParseInsertValuesBlob($blob, $cols));
        }
        $out[$table] = [
            'columns' => $cols,
            'rows' => $rows,
        ];
    }

    return $out;
}

function orbitraKeitaroNormalizeGeo(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '""' || $raw === '\"\"') return '';
    // Some dumps have JSON like ["GR"] but escaped in SQL as [\"GR\"]
    $raw2 = $raw;
    // If it looks like JSON, try decode
    if ($raw2 !== '' && ($raw2[0] === '[' || $raw2[0] === '{')) {
        $j = json_decode($raw2, true);
        if (is_array($j)) {
            // Store as comma-separated ISO2 list for now.
            $parts = [];
            foreach ($j as $v) {
                if (is_string($v) && $v !== '') $parts[] = $v;
            }
            return implode(',', $parts);
        }
    }
    return $raw;
}

function orbitraKeitaroMapUniquenessMethod(string $v): string
{
    $v = strtolower(trim($v));
    if ($v === 'ip_ua' || $v === 'ip+ua' || $v === 'ipua') return 'IP_UA';
    if ($v === 'ip') return 'IP';
    if ($v === 'cookies') return 'Cookies';
    // Fallback to Orbitra defaults.
    return 'IP';
}

/**
 * Normalize a Keitaro traffic-source `parameters` blob into Orbitra's
 * traffic_sources.parameters_json shape: a JSON array of {alias, param, macro}.
 *
 * Keitaro stores the parameters in its own schema (PHP-serialized array on
 * older builds, JSON on newer ones; entry keys vary: name/param/alias/
 * placeholder). Storing that blob as-is silently disables parameter capture on
 * every imported source — core/ClickParams.php and the source editor can't read
 * it — which then breaks ad_id/adset_id matching for cost import. Unknown
 * shapes degrade to an empty parameter list rather than to a broken blob.
 */
function orbitraKeitaroNormalizeSourceParameters($raw): string
{
    $raw = is_string($raw) ? trim($raw) : '';
    if ($raw === '' || strcasecmp($raw, 'NULL') === 0) {
        return '[]';
    }

    $decoded = null;
    if (str_starts_with($raw, 'a:') || str_starts_with($raw, 'O:')) {
        $un = @unserialize($raw);
        if (is_array($un)) {
            $decoded = $un;
        }
    }
    if ($decoded === null && ($raw[0] === '[' || $raw[0] === '{')) {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            $decoded = $j;
        }
    }
    if ($decoded === null) {
        return '[]';
    }
    // Some exports wrap the list: {"parameters": [...]}
    if (isset($decoded['parameters']) && is_array($decoded['parameters'])) {
        $decoded = $decoded['parameters'];
    }

    $out = [];
    foreach ($decoded as $entry) {
        if (is_string($entry)) {
            // Bare string list: a param name without a macro.
            $entry = ['param' => $entry];
        }
        if (!is_array($entry)) {
            continue;
        }

        // Keitaro columns map to Orbitra as: Параметр→param, Токен/значение→macro.
        $param  = trim((string) ($entry['param'] ?? $entry['name'] ?? $entry['alias'] ?? ''));
        $alias  = trim((string) ($entry['alias'] ?? $entry['name'] ?? ''));
        $macro  = trim((string) ($entry['macro'] ?? $entry['placeholder'] ?? $entry['token'] ?? $entry['value'] ?? ''));
        if ($param === '') {
            continue;
        }
        if ($alias === '') {
            $alias = $param;
        }
        $out[] = ['alias' => $alias, 'param' => $param, 'macro' => $macro];
    }

    return json_encode($out, JSON_UNESCAPED_UNICODE);
}

function orbitraKeitaroMapCostModel(string $v): string
{
    $v = strtoupper(trim($v));
    if ($v === '') return 'CPC';
    // The spelling the campaign editor offers; anything else is kept as is.
    return ['CPUC' => 'CPuC', 'REVS' => 'RevShare', 'REVSHARE' => 'RevShare'][$v] ?? $v;
}

/**
 * Map a Keitaro campaign row's lifecycle flags to Orbitra's.
 *
 * Keitaro keeps two independent flags on campaigns: `status`
 * (active|deleted — the bin) and, on some builds, `state`
 * (active|disabled — the pause toggle). Both must travel: without this
 * mapping every imported campaign arrived active, so campaigns the operator
 * had deleted or paused in Keitaro resumed serving traffic here.
 *
 * @return array{state: string, is_archived: int, archived_at: ?string}
 */
function orbitraKeitaroMapCampaignStatus(array $row): array
{
    $status = strtolower(trim((string) ($row['status'] ?? '')));
    $state = strtolower(trim((string) ($row['state'] ?? '')));

    if ($status === 'deleted' || $state === 'deleted') {
        // Archived, not removed: the rows and their tokens stay resolvable.
        // UTC, same clock the schema's datetime('now') defaults use.
        return ['state' => 'active', 'is_archived' => 1, 'archived_at' => gmdate('Y-m-d H:i:s')];
    }
    if ($status === 'disabled' || $status === 'paused' || $state === 'disabled' || $state === 'paused') {
        return ['state' => 'disabled', 'is_archived' => 0, 'archived_at' => null];
    }
    return ['state' => 'active', 'is_archived' => 0, 'archived_at' => null];
}

function orbitraKeitaroMapRotationType($v): string
{
    // Keitaro dumps can represent rotation as:
    // - integers (0/1) in some versions
    // - strings like 'position' / 'probability' (common in SQL dumps)
    $s = strtolower(trim((string) $v));

    // Numeric encodings
    if ($s === '0') return 'weight';
    if ($s === '1') return 'position';

    // String encodings
    if ($s === 'probability' || $s === 'weight' || $s === 'weighted' || $s === 'random') return 'weight';
    if ($s === 'position' || $s === 'waterfall') return 'position';

    return 'position';
}

function orbitraKeitaroSqliteHasColumn(PDO $pdo, string $table, string $column): bool
{
    try {
        $stmt = $pdo->query("PRAGMA table_info(" . $table . ")");
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        foreach ($rows as $r) {
            if (isset($r['name']) && (string) $r['name'] === $column) {
                return true;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    return false;
}

function orbitraKeitaroLoadKeitaroIdMap(PDO $pdo, string $table, string $idCol = 'id', string $keitaroIdCol = 'keitaro_id'): array
{
    // Returns keitaro_id => orbitra_id mapping for existing DB rows.
    // Used so imports can be done in multiple steps/runs.
    $map = [];
    if (!orbitraKeitaroSqliteHasColumn($pdo, $table, $keitaroIdCol)) {
        return $map;
    }
    try {
        $stmt = $pdo->query("SELECT {$idCol} AS id, {$keitaroIdCol} AS keitaro_id FROM {$table} WHERE {$keitaroIdCol} IS NOT NULL AND {$keitaroIdCol} > 0");
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        foreach ($rows as $r) {
            $kid = (int) ($r['keitaro_id'] ?? 0);
            $oid = (int) ($r['id'] ?? 0);
            if ($kid > 0 && $oid > 0) {
                $map[$kid] = $oid;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    return $map;
}

function orbitraKeitaroJsonDecodeMaybe($value)
{
    if (!is_string($value)) return null;
    $s = trim($value);
    if ($s === '') return null;
    if ($s[0] !== '[' && $s[0] !== '{') return null;
    $j = json_decode($s, true);
    return (json_last_error() === JSON_ERROR_NONE) ? $j : null;
}

function orbitraKeitaroParseList($value): array
{
    // Parse a payload that might be JSON array, CSV, or a scalar.
    if ($value === null) return [];
    if (is_array($value)) return array_values($value);
    if (is_int($value) || is_float($value)) return [(string) $value];
    $s = trim((string) $value);
    if ($s === '' || strtoupper($s) === 'NULL') return [];
    $j = orbitraKeitaroJsonDecodeMaybe($s);
    if (is_array($j)) {
        return array_values($j);
    }
    if (strpos($s, ',') !== false) {
        $parts = array_map('trim', explode(',', $s));
        $parts = array_values(array_filter($parts, fn($x) => $x !== ''));
        return $parts;
    }
    return [$s];
}

function orbitraKeitaroExtractWeight(array $row): ?int
{
    // Keitaro association tables may use different column names for weights.
    // Important: 0 is a valid weight (Keitaro can show 0%).
    foreach (['share', 'weight', 'percentage', 'percent'] as $k) {
        if (!array_key_exists($k, $row)) continue;
        $v = $row[$k];
        if ($v === null) return null;
        if ($v === '') return null;
        if (!is_numeric($v)) return null;
        return (int) $v;
    }
    return null;
}

function orbitraKeitaroNormalizeWeights(array $items, string $weightKey = 'weight', int $targetSum = 100): array
{
    // Goal: keep weights stable when present, but avoid invalid sums (>100) when a dump lacks weights.
    // Important: weight=0 is a valid value.
    $specifiedIdx = [];
    $unspecifiedIdx = [];
    $sumSpecified = 0;

    foreach ($items as $i => $it) {
        $w = $it[$weightKey] ?? null;
        if ($w === null) {
            $unspecifiedIdx[] = $i;
            continue;
        }
        $w = (int) $w;
        if ($w < 0) $w = 0;
        $items[$i][$weightKey] = $w;
        $specifiedIdx[] = $i;
        $sumSpecified += $w;
    }

    if ($sumSpecified > $targetSum && $sumSpecified > 0) {
        // Scale down proportionally to fit into targetSum.
        $newSum = 0;
        foreach ($specifiedIdx as $i) {
            $w = (int) ($items[$i][$weightKey] ?? 0);
            $nw = (int) floor($w * $targetSum / $sumSpecified);
            if ($nw < 0) $nw = 0;
            $items[$i][$weightKey] = $nw;
            $newSum += $nw;
        }
        $left = $targetSum - $newSum;
        if ($left > 0) {
            // Add remaining points to the largest weights first (stable-ish).
            usort($specifiedIdx, function ($a, $b) use ($items, $weightKey) {
                $wa = (int) ($items[$a][$weightKey] ?? 0);
                $wb = (int) ($items[$b][$weightKey] ?? 0);
                return $wb <=> $wa;
            });
            $j = 0;
            $n = count($specifiedIdx);
            while ($left > 0 && $n > 0) {
                $idx = $specifiedIdx[$j % $n];
                $items[$idx][$weightKey] = (int) ($items[$idx][$weightKey] ?? 0) + 1;
                $left--;
                $j++;
            }
        }
        // Anything unspecified becomes 0 in this case (no remaining budget).
        foreach ($unspecifiedIdx as $i) {
            $items[$i][$weightKey] = 0;
        }
        return $items;
    }

    // Distribute remaining budget to unspecified weights.
    $remaining = $targetSum - $sumSpecified;
    if ($remaining < 0) $remaining = 0;
    $m = count($unspecifiedIdx);
    if ($m > 0) {
        $base = intdiv($remaining, $m);
        $rem = $remaining - ($base * $m);
        foreach ($unspecifiedIdx as $k => $i) {
            $items[$i][$weightKey] = $base + ($k < $rem ? 1 : 0);
        }
    }

    return $items;
}

function orbitraKeitaroMapFilterMode(string $v): string
{
    // Keitaro writes stream filter modes as accept/reject (newer builds) or
    // not_in/in, !, != (older ones). reject must map to exclude: with only
    // the exclude-family recognised here, a "reject RU" filter silently
    // became "include RU" — the exact inverse of what the campaign did.
    $v = strtolower(trim($v));
    if ($v === 'exclude' || $v === 'reject' || $v === 'not_in' || $v === 'notin' || $v === '!' || $v === '!=') return 'exclude';
    if ($v === 'accept' || $v === 'include' || $v === 'in' || $v === '=') return 'include';
    return 'include';
}

function orbitraKeitaroMapDeviceValue(string $v): string
{
    $v = strtolower(trim($v));
    if ($v === 'mobile' || $v === 'm') return 'Mobile';
    if ($v === 'desktop' || $v === 'd' || $v === 'pc') return 'Desktop';
    // Preserve granular aliases; the routing matcher normalizes their group.
    return $v !== '' ? ucfirst($v) : '';
}

function orbitraKeitaroBuildOrbitraFilters(array $keitaroFilters, array &$droppedFilterTypes = [], array &$approxFilterTypes = [], string $logic = 'and'): array
{
    $logic = strtolower($logic) === 'or' ? 'or' : 'and';
    // Best-effort conversion of Keitaro stream filters into Orbitra's filters_json schema.
    // Mapped here: Country, Device, Bot, Language, and sub_id_N / parameter
    // (→ Orbitra's Parameter filter; see index.php streamMatchesFilters()).
    // Keitaro filter types with no Orbitra equivalent (uniqueness,
    // operator filters, ...) used to be dropped silently — a campaign could
    // behave completely differently here and the report would show nothing.
    // They are counted by type into $droppedFilterTypes so the import report
    // can say what did not travel.
    $out = [];

    foreach ($keitaroFilters as $r) {
        if (!is_array($r)) continue;

        $type = strtolower((string) ($r['type'] ?? $r['name'] ?? $r['filter'] ?? $r['field'] ?? ''));
        $field = strtolower((string) ($r['field'] ?? $r['name'] ?? $r['param'] ?? ''));
        $modeRaw = (string) ($r['mode'] ?? $r['operator'] ?? $r['include'] ?? 'include');
        $mode = orbitraKeitaroMapFilterMode($modeRaw);

        $payloadRaw = $r['payload'] ?? $r['value'] ?? $r['values'] ?? $r['data'] ?? $r['selected'] ?? null;
        $payload = orbitraKeitaroParseList($payloadRaw);

        // Uniqueness and OS version have Orbitra filters since 2.1.4; they used
        // to be counted as dropped. Keitaro's uniqueness values say which kind
        // of click the stream wants ("campaign_unique", "stream_non_unique"):
        // anything with "non" in it is the returning visitor.
        if (strpos($type, 'uniq') !== false || strpos($field, 'uniq') !== false) {
            $anyUniq = false;
            $nonUnique = false;
            foreach ($payload as $one) {
                $low = strtolower((string) $one);
                if ($low === '') {
                    continue;
                }
                // Only a value that says which kind of click ("unique",
                // "non_unique", "stream_non_unique") is understood; anything
                // else is a setting this filter has no counterpart for.
                if (strpos($low, 'uniq') === false) {
                    continue;
                }
                $anyUniq = true;
                if (strpos($low, 'non') !== false) {
                    $nonUnique = true;
                }
            }
            if ($anyUniq) {
                $out[] = ['name' => 'Unique', 'mode' => $mode, 'payload' => [$nonUnique ? 'non-unique' : 'unique']];
                continue;
            }
        }
        if (strpos($type, 'os_version') !== false || strpos($type, 'os version') !== false || strpos($field, 'os_version') !== false) {
            if ($payload !== []) {
                $out[] = ['name' => 'OS version', 'mode' => $mode, 'payload' => $payload];
                continue;
            }
        }

        $isBot = (strpos($type, 'bot') !== false) || (strpos($field, 'bot') !== false) || ($type === 'is_bot');
        if ($isBot) {
            // Keitaro's Bot filter only consults its bot database, so the
            // import lands on "medium" (a hard signal or two soft ones), not
            // the legacy "any single signal" that sent whole campaigns of
            // real visitors into bot streams. "yes" is what the editor writes.
            $out[] = ['name' => 'Bot', 'mode' => $mode, 'payload' => ['yes'], 'sensitivity' => 'medium'];
            continue;
        }

        $isCountry = (strpos($type, 'country') !== false) || (strpos($type, 'geo') !== false) || (strpos($field, 'country') !== false);
        if ($isCountry) {
            $cc = [];
            foreach ($payload as $p) {
                // Keitaro's "Неизвестно" → Orbitra's Unknown, which the
                // router matches against visitors with no resolved country.
                if (orbitraKeitaroIsUnknownToken((string) $p) || in_array(strtolower(trim((string) $p)), ['@empty', 'xx', 'zz', '--'], true)) {
                    $cc[] = 'Unknown';
                    continue;
                }
                $p = strtoupper(trim((string) $p));
                if ($p === '') continue;
                // Keep 2-letter ISO2 (Orbitra stores country_code).
                if (preg_match('/^[A-Z]{2}$/', $p)) {
                    $cc[] = $p;
                }
            }
            $cc = array_values(array_unique($cc));
            if (!empty($cc)) {
                $out[] = ['name' => 'Country', 'mode' => $mode, 'payload' => $cc];
            }
            continue;
        }

        $isDevice = (strpos($type, 'device') !== false) || (strpos($field, 'device') !== false);
        if ($isDevice) {
            $dv = [];
            $hadUnknown = false;
            foreach ($payload as $p) {
                // Keitaro's "Неизвестен" has no Orbitra group: the matcher
                // folds every unrecognised alias into desktop, so carrying it
                // over silently turned "unknown device" into "every desktop".
                if (orbitraKeitaroIsUnknownToken((string) $p)) {
                    $hadUnknown = true;
                    continue;
                }
                $m = orbitraKeitaroMapDeviceValue((string) $p);
                if ($m !== '') $dv[] = $m;
            }
            $dv = array_values(array_unique($dv));
            if (!empty($dv)) {
                $out[] = ['name' => 'Device', 'mode' => $mode, 'payload' => $dv];
            }
            if ($hadUnknown) {
                $droppedFilterTypes['device: unknown'] = ($droppedFilterTypes['device: unknown'] ?? 0) + 1;
            }
            continue;
        }

        $isLang = (strpos($type, 'language') !== false) || (strpos($type, 'lang') !== false) || (strpos($field, 'lang') !== false);
        if ($isLang) {
            $lv = [];
            foreach ($payload as $p) {
                $p = strtolower(trim((string) $p));
                // "@empty" = browser sent no language. Kept as the meta word:
                // stripping non-letters used to turn it into a fake "empty".
                if ($p === '@empty' || $p === 'empty') {
                    $lv[] = '@empty';
                    continue;
                }
                $p = preg_split('/[-_]/', $p)[0] ?? $p;
                $p = preg_replace('/[^a-z]/', '', $p);
                if ($p !== '') $lv[] = $p;
            }
            $lv = array_values(array_unique($lv));
            if (!empty($lv)) {
                $out[] = ['name' => 'Language', 'mode' => $mode, 'payload' => $lv];
            }
            continue;
        }

        // sub_id_N and the custom "parameter" filter → Parameter. "@empty"
        // keeps its Keitaro meaning (missing or empty value).
        $paramFilters = orbitraKeitaroMapParameterFilter($type, $r, $mode);
        if ($paramFilters !== null) {
            foreach ($paramFilters as $pf) {
                $out[] = $pf;
            }
            if ($paramFilters !== []) {
                continue;
            }
        }

        // Browser / browser version / OS / proxy: Keitaro names things Orbitra
        // only knows as coarse families; see orbitraKeitaroMapUaFamilyFilter().
        $uaMapped = orbitraKeitaroMapUaFamilyFilter($type, $r, $mode, $logic, $approxFilterTypes, $droppedFilterTypes);
        if ($uaMapped !== null) {
            foreach ($uaMapped as $mf) {
                $out[] = $mf;
            }
            continue;
        }

        // Text-like Keitaro filters with a direct Orbitra counterpart.
        $mapped = orbitraKeitaroMapExtraFilter($type, $field, $r, $mode, $approxFilterTypes);
        if ($mapped !== null) {
            foreach ($mapped as $mf) {
                $out[] = $mf;
            }
            if ($mapped !== []) {
                continue;
            }
        }

        // No Orbitra equivalent for this filter type: count it instead of
        // silently dropping it.
        $droppedKey = $type !== '' ? $type : ($field !== '' ? $field : 'unknown');
        $droppedFilterTypes[$droppedKey] = ($droppedFilterTypes[$droppedKey] ?? 0) + 1;
    }

    // Two Keitaro filters can land on the same Orbitra one (Bot and Proxy
    // both become "Bot, yes, medium"): it is written once.
    $seen = [];
    foreach ($out as $i => $f) {
        $key = json_encode($f, JSON_UNESCAPED_UNICODE);
        if (isset($seen[$key])) {
            unset($out[$i]);
        }
        $seen[$key] = true;
    }

    return array_values($out);
}

/** Keitaro's "unknown / not detected" value in any of its spellings. */
function orbitraKeitaroIsUnknownToken(string $v): bool
{
    $v = mb_strtolower(trim($v), 'UTF-8');
    return in_array($v, ['unknown', 'неизвестен', 'неизвестно', 'неизвестна', 'other', 'undefined', 'n/a', '-'], true);
}

/**
 * Keitaro OS name → Orbitra OS family, or '' when no family stands for it
 * (Windows Phone, Tizen, Windows RT… — caught by User-Agent text instead,
 * see orbitraKeitaroOsUaTokens()). Orbitra stores only Windows, macOS,
 * iOS, Android, Linux, Unknown (orbitraUaOsFamily()).
 */
function orbitraKeitaroOsFamily(string $v): string
{
    $k = mb_strtolower(trim($v), 'UTF-8');
    if ($k === '' || $k === '@empty' || orbitraKeitaroIsUnknownToken($k)) {
        return 'Unknown';
    }
    if (preg_match('/^(windows phone|windows mobile|windows ce|windows rt)\b/', $k)) {
        return '';
    }
    if (strpos($k, 'windows') === 0) {
        return 'Windows';
    }
    if (in_array($k, ['ios', 'ipados', 'iphone os', 'iphone', 'ipad'], true)) {
        return 'iOS';
    }
    // Only plain Android: CyanogenMod / LineageOS / MIUI are Android
    // firmwares, and folding them into the family would send every Android
    // visitor where Keitaro sent only those (they go by UA text instead).
    if ($k === 'android') {
        return 'Android';
    }
    if (in_array($k, ['os x', 'mac os x', 'mac os', 'macos', 'mac', 'macintosh'], true)) {
        return 'macOS';
    }
    // Only Linux and its distributions. The BSDs and SunOS are no Linux:
    // Orbitra reports a FreeBSD or SunOS visitor as OS "Unknown", so a
    // "Linux" filter made from them would never match (they go by UA text).
    if (strpos($k, 'linux') !== false || strpos($k, 'ubuntu') !== false
        || in_array($k, ['fedora', 'debian', 'mint', 'centos', 'red hat', 'redhat', 'rhel', 'suse', 'opensuse',
            'gentoo', 'slackware', 'mandriva', 'mandrake', 'arch', 'archlinux', 'arch linux', 'kubuntu', 'xubuntu',
            'lubuntu', 'vectorlinux', 'chrome os', 'chromeos', 'chromium os', 'mageia', 'pclinuxos', 'puppy',
            'knoppix', 'manjaro'], true)) {
        return 'Linux';
    }
    return '';
}

/**
 * A Keitaro name with no curated signature, as a User-Agent pattern that
 * matches the name as whole words. Not a bare "contains": a short name
 * such as "IE" would then sit inside "like Gecko" and send everyone over.
 */
function orbitraKeitaroUaWordPattern(string $v): string
{
    $name = preg_replace('/\s+/', '\\s+', preg_quote(trim($v, " .-_/"), '/'));
    return '/\b' . $name . '\b/';
}

/** User-Agent text that marks a Keitaro OS with no Orbitra family. */
function orbitraKeitaroOsUaTokens(string $v): array
{
    $k = mb_strtolower(trim($v), 'UTF-8');
    $map = [
        'windows phone' => ['Windows Phone'],
        'windows mobile' => ['Windows Mobile', 'Windows CE'],
        'windows ce' => ['Windows CE'],
        'windows rt' => ['/Windows NT [\d.]+; ARM;/'],
        'tizen' => ['Tizen'],
        'blackberry' => ['BlackBerry', 'BB10'],
        'blackberry os' => ['BlackBerry', 'BB10'],
        'symbian' => ['Symbian', 'SymbOS'],
        'symbianos' => ['Symbian', 'SymbOS'],
        'kaios' => ['KAIOS'],
        'webos' => ['webOS', 'hpwOS'],
        'bada' => ['Bada'],
        'sailfish' => ['Sailfish'],
        'harmonyos' => ['HarmonyOS'],
        'cyanogenmod' => ['CyanogenMod'],
        'lineageos' => ['LineageOS'],
        'miui' => ['MIUI'],
        // The Unixes Orbitra files under OS "Unknown".
        'freebsd' => ['FreeBSD'],
        'openbsd' => ['OpenBSD'],
        'netbsd' => ['NetBSD'],
        'sunos' => ['SunOS'],
        'solaris' => ['Solaris'],
        'aix' => ['AIX'],
        'hp-ux' => ['HP-UX'],
        'hpux' => ['HP-UX'],
        'irix' => ['Irix'],
    ];
    return $map[$k] ?? [orbitraKeitaroUaWordPattern($v)];
}

/**
 * Keitaro browser name → the family name Orbitra's matcher stores, or ''
 * when Orbitra has no family for it. The names browserMatchesToken() knows
 * are kept as Keitaro spells them ("Yandex Browser", "Samsung Browser");
 * the in-app names (TikTok, Facebook…) it recognises by their User-Agent
 * signatures. Only names the matcher would miss are translated:
 * "Samsung Internet" is "Samsung Browser" to it, and IE / IE Mobile land on
 * the family orbitraUaBrowserFamily() reports for Trident and MSIE.
 */
function orbitraKeitaroBrowserFamily(string $v): string
{
    $k = mb_strtolower(trim($v), 'UTF-8');
    $canonical = [
        'samsung internet' => 'Samsung Browser',
        'internet explorer' => 'Internet Explorer', 'ie' => 'Internet Explorer', 'msie' => 'Internet Explorer',
        'ie mobile' => 'Internet Explorer',
    ];
    if (isset($canonical[$k])) {
        return $canonical[$k];
    }
    return in_array($k, [
        'chrome', 'firefox', 'safari', 'edge', 'opera', 'samsung', 'samsung browser',
        'yandex', 'yandex browser', 'internet explorer',
        'tiktok', 'facebook', 'messenger', 'instagram', 'snapchat', 'pinterest', 'telegram', 'twitter',
        'wechat', 'webview',
    ], true) ? trim($v) : '';
}

/** User-Agent text for a Keitaro browser Orbitra has no family for. */
function orbitraKeitaroBrowserUaTokens(string $v): array
{
    $k = mb_strtolower(trim($v), 'UTF-8');
    if ($k === '@empty' || $k === 'empty') {
        return ['@empty'];
    }
    $map = [
        'okhttp' => ['okhttp'],
        'headless chrome' => ['HeadlessChrome'],
        'headlesschrome' => ['HeadlessChrome'],
        'uc browser' => ['UCBrowser', 'UCWEB'],
        'ucbrowser' => ['UCBrowser', 'UCWEB'],
        'uc browser mini' => ['UCBrowser', 'UCWEB'],
        'uc' => ['UCBrowser', 'UCWEB'],
        'opera mini' => ['Opera Mini'],
        'opera mobile' => ['Opera Mobi'],
        'openwave mobile browser' => ['Openwave', 'UP.Browser'],
        'openwave' => ['Openwave', 'UP.Browser'],
        // The stock pre-Chrome Android browser: "Android … Safari" with no Chrome.
        'android browser' => ['/Android(?!.*Chrome).*Safari/'],
        'phantomjs' => ['PhantomJS'],
        'curl' => ['curl/'],
        'wget' => ['Wget/'],
        'python requests' => ['python-requests'],
        'python-requests' => ['python-requests'],
        'java' => ['/^Java\//'],
        // Safari on iPhone / iPad only: "Mobile/15E148 Safari". A bare
        // "Mobile/" sits in every Android Chrome UA too ("… Mobile Safari/").
        'mobile safari' => ['/Mobile\/[0-9A-Za-z]+ Safari/'],
        'chrome mobile' => ['/Chrome\/[\d.]+ Mobile/'],
        // EdgeHTML ("Edge/18…") is no "Edge" to orbitraUaBrowserFamily().
        'edge legacy' => ['Edge/'],
        'edge mobile' => ['EdgA/', 'EdgiOS/'],
        'puffin' => ['Puffin'],
        'silk' => ['Silk/'],
        'maxthon' => ['Maxthon'],
        'vivaldi' => ['Vivaldi'],
        'brave' => ['Brave'],
        'qq browser' => ['QQBrowser'],
        'miui browser' => ['XiaoMi/MiuiBrowser', 'MiuiBrowser/'],
        'huawei browser' => ['HuaweiBrowser'],
    ];
    return $map[$k] ?? [orbitraKeitaroUaWordPattern($v)];
}

/**
 * Keitaro browser / browser_version / os / proxy filters.
 *
 * Orbitra's Browser and OS filters know coarse families only, and it has no
 * browser-version or proxy filter. A Keitaro moderator stream ("OkHttp,
 * Headless Chrome, Opera Mini…", "Ubuntu, Fedora, OS X…", browser versions,
 * proxy) used to lose most of that on import. Now:
 *
 *   browser_version → one UserAgent filter ("/63.0.3239.84" in the UA)
 *   os              → OS families (Ubuntu → Linux, OS X → macOS, …)
 *   browser         → Browser families
 *   names with no family (Windows Phone, Tizen, OkHttp, Headless Chrome…)
 *                   → a UserAgent filter on their UA signature
 *   proxy           → Bot (medium), reported as approximate
 *
 * Family and UA parts can only become two filters when that keeps the
 * meaning: "include A or B" under OR, or "exclude A or B" under AND
 * (= exclude A, exclude B). Otherwise a list that mixes both keeps the
 * part that fits one filter and the rest is reported as dropped.
 *
 * Returns null when $type is none of these, else the filters (maybe []).
 */
function orbitraKeitaroMapUaFamilyFilter(string $type, array $row, string $mode, string $logic, array &$approxFilterTypes, array &$droppedFilterTypes): ?array
{
    $t = str_replace([' ', '-'], '_', $type);
    $raw = $row['payload'] ?? $row['value'] ?? $row['values'] ?? $row['data'] ?? $row['selected'] ?? null;
    $bump = static function (array &$bucket, string $key): void {
        $bucket[$key] = ($bucket[$key] ?? 0) + 1;
    };

    if (in_array($t, ['proxy', 'is_proxy', 'proxies'], true)) {
        $bump($approxFilterTypes, 'proxy → Bot');
        return [['name' => 'Bot', 'mode' => $mode, 'payload' => ['yes'], 'sensitivity' => 'medium']];
    }

    if (in_array($t, ['browser_version', 'browserversion', 'browser_ver'], true)) {
        $decoded = is_string($raw) ? orbitraKeitaroJsonDecodeMaybe(trim($raw)) : $raw;
        if (is_array($decoded) && isset($decoded['values'])) {
            $raw = $decoded['values'];
        } elseif (is_array($decoded) && isset($decoded['list'])) {
            $raw = $decoded['list'];
        }
        $tokens = [];
        foreach (orbitraKeitaroFilterValues($raw, true) as $v) {
            if (preg_match('/^\d+(\.\d+)*$/', $v)) {
                // "/63.0.3239.84" not followed by another digit: Chrome/63.0.3239.84
                $tokens[] = '/\/' . preg_quote($v, '/') . '(?![\d])/';
            }
        }
        if ($tokens === []) {
            $bump($droppedFilterTypes, 'browser_version (range)');
            return [];
        }
        return [['name' => 'UserAgent', 'mode' => $mode, 'payload' => array_values(array_unique($tokens))]];
    }

    $isOs = in_array($t, ['os', 'operating_system', 'os_family'], true);
    $isBrowser = in_array($t, ['browser', 'browsers', 'browser_name'], true);
    if (!$isOs && !$isBrowser) {
        return null;
    }

    $family = [];
    $ua = [];
    foreach (orbitraKeitaroFilterValues($raw) as $v) {
        if ($isOs) {
            $f = orbitraKeitaroOsFamily($v);
            if ($f !== '') {
                $family[] = $f;
            } else {
                $ua = array_merge($ua, orbitraKeitaroOsUaTokens($v));
            }
        } else {
            $f = orbitraKeitaroBrowserFamily($v);
            if ($f !== '') {
                $family[] = $f;
            } else {
                $ua = array_merge($ua, orbitraKeitaroBrowserUaTokens($v));
            }
        }
    }
    $family = array_values(array_unique($family));
    $ua = array_values(array_unique($ua));
    $name = $isOs ? 'OS' : 'Browser';

    $out = [];
    if ($family !== [] && $ua !== []) {
        $canSplit = ($logic === 'or' && $mode === 'include') || ($logic === 'and' && $mode === 'exclude');
        $out[] = ['name' => $name, 'mode' => $mode, 'payload' => $family];
        if ($canSplit) {
            $out[] = ['name' => 'UserAgent', 'mode' => $mode, 'payload' => $ua];
            $bump($approxFilterTypes, strtolower($name) . ' → ' . $name . ' + User Agent');
        } else {
            $bump($droppedFilterTypes, strtolower($name) . ': ' . implode(', ', array_slice($ua, 0, 5)));
        }
    } elseif ($family !== []) {
        $out[] = ['name' => $name, 'mode' => $mode, 'payload' => $family];
    } elseif ($ua !== []) {
        $out[] = ['name' => 'UserAgent', 'mode' => $mode, 'payload' => $ua];
        $bump($approxFilterTypes, strtolower($name) . ' → User Agent');
    }
    return $out;
}

/**
 * Keitaro payload values as plain strings. IP-style lists also come as one
 * text with ";" or new lines between values (Keitaro's textarea format).
 * $splitSemicolon off: only line breaks separate values, for strings that
 * may legally carry ";" themselves (User-Agent).
 */
function orbitraKeitaroFilterValues($raw, bool $splitText = false, bool $splitSemicolon = true): array
{
    $vals = [];
    foreach (orbitraKeitaroParseList($raw) as $v) {
        if (is_array($v) || is_object($v)) {
            continue;
        }
        $v = (string) $v;
        $parts = $splitText ? preg_split($splitSemicolon ? '/[;\r\n]+/' : '/[\r\n]+/', $v) : [$v];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '') {
                $vals[] = $p;
            }
        }
    }
    return array_values(array_unique($vals));
}

/**
 * User-Agent filter values. A User-Agent string carries ";" and ", " of its
 * own ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) …"), so its list is cut on
 * line breaks only. Splitting it like an IP list used to turn every full
 * string into fragments, the first of which ("Mozilla/5.0 (Windows NT 10.0")
 * then matched every Windows browser, not the one string Keitaro listed.
 */
function orbitraKeitaroUserAgentValues($raw): array
{
    if (is_string($raw)) {
        $decoded = orbitraKeitaroJsonDecodeMaybe(trim($raw));
        $raw = is_array($decoded) ? $decoded : preg_split('/\r\n|\n|\r/', $raw);
    }
    return orbitraKeitaroFilterValues($raw, true, false);
}

/**
 * Keitaro filters beyond country/device/bot/language/parameter that Orbitra
 * can run. Returns null when the type is not one of them, [] when it is but
 * nothing usable survived (the caller then counts it as dropped).
 *
 *   source          → Parameter "source" (Keitaro's "Site" filter; the
 *                     traffic-source templates put the site/zone macro there)
 *   isp             → ISP
 *   user_agent      → UserAgent
 *   referrer        → Referer
 *   empty_referrer  → Referer "@empty"
 *   search_engine   → Referer contains the engine (approximate, reported)
 *   keyword         → Keyword (Parameter "keyword" when it uses "@empty")
 *   ip, connection_type, operator → same-named Orbitra filters
 *   (os and browser: orbitraKeitaroMapUaFamilyFilter())
 */
function orbitraKeitaroMapExtraFilter(string $type, string $field, array $row, string $mode, array &$approxFilterTypes): ?array
{
    $raw = $row['payload'] ?? $row['value'] ?? $row['values'] ?? $row['data'] ?? $row['selected'] ?? null;
    $t = $type !== '' ? $type : $field;
    $one = function (string $name, array $values, array $extra = []) use ($mode): array {
        if ($values === []) {
            return [];
        }
        return [array_merge(['name' => $name, 'mode' => $mode], $extra, ['payload' => $values])];
    };

    switch ($t) {
        case 'source':
        case 'site':
            return $one('Parameter', orbitraKeitaroFilterValues($raw), ['param' => 'source']);
        case 'isp':
            return $one('ISP', orbitraKeitaroFilterValues($raw, true));
        case 'user_agent':
        case 'useragent':
        case 'ua':
            return $one('UserAgent', orbitraKeitaroUserAgentValues($raw));
        case 'referrer':
        case 'referer':
            return $one('Referer', orbitraKeitaroFilterValues($raw, true));
        case 'empty_referrer':
        case 'empty_referer':
            // IS = referrer empty. A payload explicitly saying "no" flips it.
            $flag = strtolower(trim((string) (orbitraKeitaroFilterValues($raw)[0] ?? '1')));
            $m = in_array($flag, ['0', 'false', 'no', 'off'], true)
                ? ($mode === 'include' ? 'exclude' : 'include')
                : $mode;
            return [['name' => 'Referer', 'mode' => $m, 'payload' => ['@empty']]];
        case 'search_engine':
        case 'se':
            $hosts = [
                'google' => 'google.', 'yandex' => 'yandex.', 'bing' => 'bing.com', 'yahoo' => 'yahoo.',
                'baidu' => 'baidu.com', 'duckduckgo' => 'duckduckgo.com', 'mail' => 'go.mail.ru',
                'mail.ru' => 'go.mail.ru', 'rambler' => 'rambler.ru', 'ecosia' => 'ecosia.org',
                'naver' => 'naver.com', 'seznam' => 'seznam.cz', 'yahoo japan' => 'yahoo.co.jp',
                'ask' => 'ask.com', 'aol' => 'aol.', 'sogou' => 'sogou.com', 'qwant' => 'qwant.com',
            ];
            $vals = [];
            foreach (orbitraKeitaroFilterValues($raw) as $v) {
                if (strtolower($v) === '@empty') {
                    // "No search engine" cannot be told apart from "a site"
                    // by referrer substrings — leave the filter dropped.
                    return [];
                }
                $key = strtolower(trim($v, '* '));
                $vals[] = $hosts[$key] ?? $key;
            }
            $vals = array_values(array_unique(array_filter($vals, fn($v) => $v !== '')));
            if ($vals !== []) {
                $approxFilterTypes['search_engine → Referer'] = ($approxFilterTypes['search_engine → Referer'] ?? 0) + 1;
            }
            return $one('Referer', $vals);
        case 'keyword':
            $vals = orbitraKeitaroFilterValues($raw);
            foreach ($vals as $v) {
                if (strtolower($v) === '@empty') {
                    // Parameter keeps Keitaro's strict match + "@empty".
                    return $one('Parameter', $vals, ['param' => 'keyword']);
                }
            }
            return $one('Keyword', $vals);
        case 'ip':
            return $one('IP', orbitraKeitaroFilterValues($raw, true));
        case 'connection_type':
        case 'connection':
            return $one('Connection', orbitraKeitaroFilterValues($raw));
        case 'operator':
        case 'mobile_operator':
            return $one('Operator', orbitraKeitaroFilterValues($raw));
    }
    return null;
}

/**
 * Keitaro sub_id_N / parameter filter → Orbitra Parameter filter(s).
 *
 * Returns null when the type is not a parameter filter at all, [] when it is
 * one but carries nothing usable (the caller then counts it as dropped), or
 * the converted filters. The custom-parameter payload is read in every shape
 * seen in dumps: {"name":"xxx","values":[...]} (also value/payload), a list of
 * {"name":..,"value":..} pairs (one filter per name), or "xxx=a,b".
 */
function orbitraKeitaroMapParameterFilter(string $type, array $row, string $mode): ?array
{
    $payloadRaw = $row['payload'] ?? $row['value'] ?? $row['values'] ?? $row['data'] ?? $row['selected'] ?? null;
    $cleanValues = function ($raw): array {
        $vals = [];
        foreach (orbitraKeitaroParseList($raw) as $v) {
            if (is_array($v)) {
                continue;
            }
            $v = trim((string) $v);
            if ($v !== '') {
                $vals[] = $v;
            }
        }
        return array_values(array_unique($vals));
    };
    $make = function (string $param, array $values) use ($mode): ?array {
        $param = trim($param);
        if ($param === '' || $values === []) {
            return null;
        }
        return ['name' => 'Parameter', 'mode' => $mode, 'param' => $param, 'payload' => $values];
    };

    if (preg_match('/^sub_?id_?(\d{1,2})$/', $type, $m)) {
        $f = $make('sub_id_' . (int) $m[1], $cleanValues($payloadRaw));
        return $f ? [$f] : [];
    }
    // Keitaro's own "Creative ID" and "Ad Campaign ID" filters read the URL
    // parameters of the same names. They used to be counted as dropped, and
    // an unreplaced {{macro}} caught by them had to be re-added by hand.
    if (in_array($type, ['creative_id', 'ad_campaign_id'], true)) {
        $f = $make($type, $cleanValues($payloadRaw));
        return $f ? [$f] : [];
    }
    if (!in_array($type, ['parameter', 'param', 'custom_param', 'custom_parameter', 'params'], true)) {
        return null;
    }

    $decoded = is_string($payloadRaw) ? orbitraKeitaroJsonDecodeMaybe(trim($payloadRaw)) : $payloadRaw;
    $out = [];
    if (is_array($decoded)) {
        $nameOf = fn(array $a) => (string) ($a['name'] ?? $a['param'] ?? $a['key'] ?? $a['parameter'] ?? '');
        $valsOf = fn(array $a) => $a['values'] ?? $a['value'] ?? $a['payload'] ?? $a['data'] ?? null;
        if ($nameOf($decoded) !== '') {
            $f = $make($nameOf($decoded), $cleanValues($valsOf($decoded)));
            if ($f) $out[] = $f;
        } else {
            $byName = [];
            foreach ($decoded as $pair) {
                if (!is_array($pair) || $nameOf($pair) === '') continue;
                $byName[$nameOf($pair)] = array_merge($byName[$nameOf($pair)] ?? [], $cleanValues($valsOf($pair)));
            }
            foreach ($byName as $name => $vals) {
                $f = $make((string) $name, array_values(array_unique($vals)));
                if ($f) $out[] = $f;
            }
        }
    } elseif (is_string($payloadRaw) && strpos($payloadRaw, '=') !== false) {
        [$name, $vals] = explode('=', $payloadRaw, 2);
        $f = $make($name, $cleanValues($vals));
        if ($f) $out[] = $f;
    }
    // A name stored beside the payload (row-level "field"/"param" column).
    if ($out === []) {
        $rowName = (string) ($row['param'] ?? $row['field'] ?? '');
        if ($rowName !== '' && strtolower($rowName) !== $type) {
            $f = $make($rowName, $cleanValues($payloadRaw));
            if ($f) $out[] = $f;
        }
    }
    return $out;
}

/**
 * Keitaro stream filter combination → Orbitra filters_logic ('and' | 'or').
 *
 * Keitaro keeps "Отношение: И / ИЛИ" in keitaro_streams.filter_or (1 = OR).
 * The importer used to ignore it, so every OR stream arrived as AND: a
 * "white page" interceptor with 17 OR'ed moderator filters then demanded all
 * 17 at once and stopped catching anyone. Other spellings seen in exports
 * (filters_or, filter_logic, filters_logic) are read too.
 */
function orbitraKeitaroStreamFilterLogic(array $row): string
{
    foreach (['filter_or', 'filters_or'] as $k) {
        if (array_key_exists($k, $row) && $row[$k] !== null) {
            $v = strtolower(trim((string) $row[$k]));
            return in_array($v, ['1', 'true', 'yes', 'on', 'or'], true) ? 'or' : 'and';
        }
    }
    foreach (['filter_logic', 'filters_logic'] as $k) {
        if (array_key_exists($k, $row) && $row[$k] !== null) {
            return strtolower(trim((string) $row[$k])) === 'or' ? 'or' : 'and';
        }
    }
    return 'and';
}

/**
 * Resolve a Keitaro "pass to campaign" target to Orbitra's action payload.
 *
 * Keitaro keeps the target campaign id in the stream's action_payload; the
 * Orbitra equivalent is an action stream with "to_campaign:<id>" (understood
 * by performTrackerAction()). A target outside the import degrades to
 * do_nothing plus a warning instead of a stream that dead-ends at runtime.
 */
function orbitraKeitaroResolveCampaignTargetPayload(
    int $kStreamId,
    int $kTargetCampaignId,
    array &$keitaroCampaignIdToOrbitraId,
    array $dbCampaignsByKeitaroId,
    array &$result
): string {
    $targetId = null;
    if ($kTargetCampaignId > 0) {
        if (!isset($keitaroCampaignIdToOrbitraId[$kTargetCampaignId]) && isset($dbCampaignsByKeitaroId[$kTargetCampaignId])) {
            $keitaroCampaignIdToOrbitraId[$kTargetCampaignId] = (int) $dbCampaignsByKeitaroId[$kTargetCampaignId];
        }
        $targetId = $keitaroCampaignIdToOrbitraId[$kTargetCampaignId] ?? null;
    }
    if ($targetId) {
        return 'to_campaign:' . (int) $targetId;
    }
    $result['warnings'][] = "Stream {$kStreamId}: action target keitaro campaign_id={$kTargetCampaignId} was not mapped (campaign not found/imported)";
    return 'do_nothing';
}

function orbitraKeitaroImportSqlDump(PDO $pdo, string $path, array $opts = []): array
{
    $dryRun = !empty($opts['dry_run']);
    $doDomains = array_key_exists('import_domains', $opts) ? (bool) $opts['import_domains'] : true;
    $doOffers = array_key_exists('import_offers', $opts) ? (bool) $opts['import_offers'] : true;
    $doCompanies = array_key_exists('import_companies', $opts) ? (bool) $opts['import_companies'] : true;
    $doTrafficSources = array_key_exists('import_traffic_sources', $opts) ? (bool) $opts['import_traffic_sources'] : false;
    $doLandings = array_key_exists('import_landings', $opts) ? (bool) $opts['import_landings'] : false;
    $doCampaigns = array_key_exists('import_campaigns', $opts) ? (bool) $opts['import_campaigns'] : false;
    $doStreams = array_key_exists('import_streams', $opts) ? (bool) $opts['import_streams'] : false;
    $doCampaignPostbacks = array_key_exists('import_campaign_postbacks', $opts) ? (bool) $opts['import_campaign_postbacks'] : false;
    $preserveCampaignIds = !empty($opts['preserve_campaign_ids']);

    $tablesToParse = [];
    if ($doCompanies) $tablesToParse[] = 'keitaro_affiliate_networks';
    if ($doOffers) {
        $tablesToParse[] = 'keitaro_groups';
        $tablesToParse[] = 'keitaro_offers';
    }
    if ($doDomains) $tablesToParse[] = 'keitaro_domains';
    if ($doTrafficSources) {
        // Keitaro installs vary: some use keitaro_ref_sources for traffic sources.
        $tablesToParse[] = 'keitaro_traffic_sources';
        $tablesToParse[] = 'keitaro_ref_sources';
    }
    if ($doLandings) {
        $tablesToParse[] = 'keitaro_landings';
    }
    if ($doCampaigns) {
        $tablesToParse[] = 'keitaro_campaigns';
        // campaign groups can also live in keitaro_groups (type='campaign' on some installs)
        $tablesToParse[] = 'keitaro_groups';
        // Needed to map campaign.domain_id -> Orbitra domain_id even if we're not importing domains in this run.
        $tablesToParse[] = 'keitaro_domains';
        if ($doTrafficSources) {
            $tablesToParse[] = 'keitaro_traffic_sources';
            $tablesToParse[] = 'keitaro_ref_sources';
        }
    }
    if ($doStreams) {
        $tablesToParse[] = 'keitaro_streams';
        $tablesToParse[] = 'keitaro_stream_filters';
        $tablesToParse[] = 'keitaro_stream_offer_associations';
        $tablesToParse[] = 'keitaro_stream_landing_associations';
        // Streams need campaigns/offers/landings to be mapped.
        $tablesToParse[] = 'keitaro_campaigns';
        $tablesToParse[] = 'keitaro_offers';
        $tablesToParse[] = 'keitaro_landings';
        $tablesToParse[] = 'keitaro_domains';
    }
    if ($doCampaignPostbacks) {
        $tablesToParse[] = 'keitaro_campaign_postbacks';
        // needs campaigns mapping
        $tablesToParse[] = 'keitaro_campaigns';
        // Needed for domain mapping when campaigns already exist and we re-run import.
        $tablesToParse[] = 'keitaro_domains';
    }

    $parsed = orbitraKeitaroParseSqlDump($path, array_values(array_unique($tablesToParse)));

    $result = [
        'dry_run' => $dryRun ? 1 : 0,
        'parsed' => [],
        'imported' => [
            'affiliate_networks' => ['inserted' => 0, 'skipped' => 0],
            'offer_groups' => ['inserted' => 0, 'skipped' => 0],
            'offers' => ['inserted' => 0, 'skipped' => 0],
            'domains' => ['inserted' => 0, 'skipped' => 0],
            'traffic_sources' => ['inserted' => 0, 'skipped' => 0],
            'landings' => ['inserted' => 0, 'skipped' => 0],
            'landing_groups' => ['inserted' => 0, 'skipped' => 0],
            'campaign_groups' => ['inserted' => 0, 'skipped' => 0],
            'campaigns' => ['inserted' => 0, 'skipped' => 0],
            'streams' => ['inserted' => 0, 'skipped' => 0, 'updated' => 0],
            'campaign_postbacks' => ['inserted' => 0, 'skipped' => 0],
        ],
        'warnings' => [],
    ];

    foreach ($parsed as $tbl => $p) {
        $result['parsed'][$tbl] = [
            'columns' => count($p['columns'] ?? []),
            'rows' => count($p['rows'] ?? []),
        ];
    }

        if ($dryRun) {
            return $result;
        }

        if ($preserveCampaignIds && $doCampaigns) {
            // This is a one-time migration mode to keep Keitaro campaign IDs intact for existing links/scripts.
            // It is only safe if campaigns table is empty (including archived rows).
            $cnt = (int) ($pdo->query("SELECT COUNT(*) FROM campaigns")->fetchColumn() ?: 0);
            if ($cnt > 0) {
                // Schema migration 47 always seeds the archived PWA organic
                // system campaign, so a strictly empty table never exists and
                // this mode was unreachable. System rows (alias
                // 'orbitra-pwa-organic', archived) are not user campaigns:
                // drop them — index.php recreates the campaign on demand — and
                // let the import proceed. Any real campaign still blocks it.
                $systemCnt = (int) ($pdo->query("SELECT COUNT(*) FROM campaigns WHERE is_archived = 1 AND alias = 'orbitra-pwa-organic'")->fetchColumn() ?: 0);
                if ($systemCnt < $cnt) {
                    throw new RuntimeException("preserve_campaign_ids requires empty campaigns table (found {$cnt} rows). Purge campaigns first, then import.");
                }
                $pdo->exec("DELETE FROM campaigns WHERE is_archived = 1 AND alias = 'orbitra-pwa-organic'");
            }
        }

        $hasDomainKeitaroId = orbitraKeitaroSqliteHasColumn($pdo, 'domains', 'keitaro_id');
        $hasAffiliateKeitaroId = orbitraKeitaroSqliteHasColumn($pdo, 'affiliate_networks', 'keitaro_id');
        $hasOfferKeitaroId = orbitraKeitaroSqliteHasColumn($pdo, 'offers', 'keitaro_id');
        $hasCampaignKeitaroId = orbitraKeitaroSqliteHasColumn($pdo, 'campaigns', 'keitaro_id');
        $hasLandingKeitaroId = orbitraKeitaroSqliteHasColumn($pdo, 'landings', 'keitaro_id');
        $hasTrafficSourceKeitaroId = orbitraKeitaroSqliteHasColumn($pdo, 'traffic_sources', 'keitaro_id');
        $hasStreamKeitaroId = orbitraKeitaroSqliteHasColumn($pdo, 'streams', 'keitaro_id');
        $hasStreamFiltersLogic = orbitraKeitaroSqliteHasColumn($pdo, 'streams', 'filters_logic');

        $dbDomainsByKeitaroId = orbitraKeitaroLoadKeitaroIdMap($pdo, 'domains');
        $dbAffiliateByKeitaroId = orbitraKeitaroLoadKeitaroIdMap($pdo, 'affiliate_networks');
        $dbOffersByKeitaroId = orbitraKeitaroLoadKeitaroIdMap($pdo, 'offers');
        $dbCampaignsByKeitaroId = orbitraKeitaroLoadKeitaroIdMap($pdo, 'campaigns');
        $dbLandingsByKeitaroId = orbitraKeitaroLoadKeitaroIdMap($pdo, 'landings');
        $dbTrafficSourcesByKeitaroId = orbitraKeitaroLoadKeitaroIdMap($pdo, 'traffic_sources');
        $dbStreamsByKeitaroId = orbitraKeitaroLoadKeitaroIdMap($pdo, 'streams');

        $pdo->beginTransaction();
        try {
            // ---- Domains (needed by campaigns) ----
            // We build the Keitaro domain_id -> Orbitra domain_id map even if import_domains=0,
            // so campaigns can still be mapped correctly in a separate run.
            $keitaroDomainIdToOrbitraDomainId = [];
            $needDomainMap = $doDomains || $doCampaigns || $doCampaignPostbacks;
            if ($needDomainMap) {
                $rows = $parsed['keitaro_domains']['rows'] ?? [];
                $stmtFind = $pdo->prepare("SELECT id, keitaro_id FROM domains WHERE name = ? LIMIT 1");

                $stmtIns = null;
                if ($doDomains) {
                    $stmtIns = $pdo->prepare("
                        INSERT OR IGNORE INTO domains
                        (name, index_campaign_id, catch_404, group_id, is_noindex, https_only, admin_access)
                        VALUES (?, NULL, ?, NULL, ?, ?, ?)
                    ");
                }
                $stmtUpdK = null;
                if ($hasDomainKeitaroId) {
                    $stmtUpdK = $pdo->prepare("UPDATE domains SET keitaro_id = ? WHERE id = ? AND (keitaro_id IS NULL OR keitaro_id = 0)");
                }

                foreach ($rows as $r) {
                    $kid = (int) ($r['id'] ?? 0);
                    $name = trim((string) ($r['name'] ?? ''));
                    if ($name === '') continue;

                    $catch404 = (int) ($r['catch_not_found'] ?? 0) ? 1 : 0;
                    $httpsOnly = (int) ($r['is_ssl'] ?? 0) ? 1 : 0;
                    $allowIndexing = (int) ($r['allow_indexing'] ?? 1) ? 1 : 0;
                    $isNoindex = $allowIndexing ? 0 : 1;

                    if ($doDomains && $stmtIns) {
                        $stmtIns->execute([$name, $catch404, $isNoindex, $httpsOnly, orbitraNewDomainAdminAccess($name)]);
                    }

                    $stmtFind->execute([$name]);
                    $existing = $stmtFind->fetch(PDO::FETCH_ASSOC);
                    $oid = (int) (($existing['id'] ?? 0) ?: 0);
                    if ($kid > 0 && $oid > 0) {
                        $keitaroDomainIdToOrbitraDomainId[$kid] = $oid;
                        if ($stmtUpdK) {
                            $stmtUpdK->execute([$kid, $oid]);
                        }
                    }

                    if ($doDomains && $stmtIns) {
                        if ($stmtIns->rowCount() > 0) {
                            $result['imported']['domains']['inserted']++;
                        } else {
                            if ($oid > 0) $result['imported']['domains']['skipped']++;
                        }
                    }
                }
            }

            // ---- Companies: affiliate networks ----
            $keitaroAffiliateIdToOrbitraId = [];
        if ($doCompanies) {
            $rows = $parsed['keitaro_affiliate_networks']['rows'] ?? [];
            $stmtFind = $pdo->prepare("SELECT id, postback_url, offer_params, keitaro_id FROM affiliate_networks WHERE is_archived = 0 AND name = ? LIMIT 1");
            $stmtIns = $pdo->prepare("INSERT INTO affiliate_networks (name, template, offer_params, postback_url, notes, state) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtUpdK = null;
            if ($hasAffiliateKeitaroId) {
                $stmtUpdK = $pdo->prepare("UPDATE affiliate_networks SET keitaro_id = ? WHERE id = ? AND (keitaro_id IS NULL OR keitaro_id = 0)");
            }

            foreach ($rows as $r) {
                $kid = (int) ($r['id'] ?? 0);
                $name = trim((string) ($r['name'] ?? ''));
                if ($name === '') continue;

                $offerParam = (string) ($r['offer_param'] ?? '');
                $postbackUrl = (string) ($r['postback_url'] ?? '');
                $templateName = (string) ($r['template_name'] ?? '');
                $state = (string) ($r['state'] ?? 'active');
                if ($state === '') $state = 'active';

                $notes = (string) ($r['notes'] ?? '');
                $notes2 = trim($notes . "\n" . "[Keitaro] affiliate_network_id=" . $kid);

                $stmtFind->execute([$name]);
                $existing = $stmtFind->fetch(PDO::FETCH_ASSOC);
                if ($existing && isset($existing['id'])) {
                    $keitaroAffiliateIdToOrbitraId[$kid] = (int) $existing['id'];
                    if ($stmtUpdK && $kid > 0) {
                        $stmtUpdK->execute([$kid, (int) $existing['id']]);
                    }
                    $result['imported']['affiliate_networks']['skipped']++;
                    continue;
                }

                $stmtIns->execute([
                    $name,
                    $templateName,
                    $offerParam,
                    $postbackUrl,
                    $notes2,
                    $state,
                ]);
                $oid = (int) ($pdo->lastInsertId() ?: 0);
                if ($kid > 0 && $oid > 0) {
                    $keitaroAffiliateIdToOrbitraId[$kid] = $oid;
                    if ($stmtUpdK) {
                        $stmtUpdK->execute([$kid, $oid]);
                    }
                }
                $result['imported']['affiliate_networks']['inserted']++;
            }
        }

            // ---- Traffic sources ----
            $keitaroTrafficSourceIdToOrbitraId = [];
            if ($doTrafficSources) {
                $rows = $parsed['keitaro_traffic_sources']['rows'] ?? [];
                if (empty($rows)) {
                    // Fallback: Keitaro uses ref_sources as "traffic sources" catalog on many installs.
                    $rows = $parsed['keitaro_ref_sources']['rows'] ?? [];
                }

                if (!empty($rows)) {
                    $stmtFind = $pdo->prepare("SELECT id, keitaro_id FROM traffic_sources WHERE name = ? LIMIT 1");
                    $stmtIns = $pdo->prepare("INSERT INTO traffic_sources (name, template, postback_url, postback_statuses, parameters_json, notes, state, keitaro_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmtUpdK = null;
                    if ($hasTrafficSourceKeitaroId) {
                        $stmtUpdK = $pdo->prepare("UPDATE traffic_sources SET keitaro_id = ? WHERE id = ? AND (keitaro_id IS NULL OR keitaro_id = 0)");
                    }

                    foreach ($rows as $r) {
                        $kid = (int) ($r['id'] ?? 0);
                        $name = trim((string) ($r['name'] ?? ''));
                        if ($name === '') continue;

                        $state = (string) ($r['state'] ?? 'active');
                        if ($state === '') $state = 'active';

                        // Keitaro has multiple schemas; keep minimal.
                        $template = (string) ($r['template_name'] ?? ($r['template'] ?? ''));
                        $postbackUrl = (string) ($r['postback_url'] ?? ($r['postback'] ?? ''));
                        $paramsJson = orbitraKeitaroNormalizeSourceParameters($r['parameters'] ?? ($r['params'] ?? ''));
                        $notes = (string) ($r['notes'] ?? '');
                        $postbackStatuses = 'lead,sale,rejected';

                        $stmtFind->execute([$name]);
                        $existing = $stmtFind->fetch(PDO::FETCH_ASSOC);
                        if ($existing && isset($existing['id'])) {
                            $oid = (int) $existing['id'];
                            $keitaroTrafficSourceIdToOrbitraId[$kid] = $oid;
                            if ($stmtUpdK && $kid > 0) $stmtUpdK->execute([$kid, $oid]);
                            $result['imported']['traffic_sources']['skipped']++;
                            continue;
                        }

                        $stmtIns->execute([
                            $name,
                            $template,
                            $postbackUrl,
                            $postbackStatuses,
                            // Normalized {alias, param, macro} list — see the
                            // helper above; never the raw Keitaro blob.
                            $paramsJson !== '' ? $paramsJson : '[]',
                            $notes,
                            $state,
                            $kid > 0 ? $kid : null,
                        ]);
                        $oid = (int) ($pdo->lastInsertId() ?: 0);
                        if ($kid > 0 && $oid > 0) $keitaroTrafficSourceIdToOrbitraId[$kid] = $oid;
                        $result['imported']['traffic_sources']['inserted']++;
                    }
                }
            }

            // ---- Landing groups (from keitaro_groups where type='landings') ----
            $keitaroGroupIdToLandingGroupId = [];
            if ($doLandings) {
                $rows = $parsed['keitaro_groups']['rows'] ?? [];
                $stmtFind = $pdo->prepare("SELECT id FROM landing_groups WHERE name = ? LIMIT 1");
                $stmtIns = $pdo->prepare("INSERT INTO landing_groups (name) VALUES (?)");

                foreach ($rows as $r) {
                    $kid = (int) ($r['id'] ?? 0);
                    $type = strtolower(trim((string) ($r['type'] ?? '')));
                    $name = trim((string) ($r['name'] ?? ''));
                    if ($name === '' || ($type !== 'landings' && $type !== 'landing')) continue;

                    $stmtFind->execute([$name]);
                    $existingId = $stmtFind->fetchColumn();
                    if ($existingId) {
                        $keitaroGroupIdToLandingGroupId[$kid] = (int) $existingId;
                        $result['imported']['landing_groups']['skipped']++;
                        continue;
                    }

                    $stmtIns->execute([$name]);
                    $oid = (int) ($pdo->lastInsertId() ?: 0);
                    if ($kid > 0 && $oid > 0) {
                        $keitaroGroupIdToLandingGroupId[$kid] = $oid;
                    }
                    $result['imported']['landing_groups']['inserted']++;
                }
            }

            // ---- Landings ----
            $keitaroLandingIdToOrbitraId = [];
            if ($doLandings) {
                $rows = $parsed['keitaro_landings']['rows'] ?? [];
                if (!empty($rows)) {
                    $stmtFind = $pdo->prepare("SELECT id, keitaro_id FROM landings WHERE url = ? LIMIT 1");
                    $stmtIns = $pdo->prepare("INSERT INTO landings (name, url, group_id, type, state, action_payload, keitaro_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmtUpdK = null;
                    if ($hasLandingKeitaroId) {
                        $stmtUpdK = $pdo->prepare("UPDATE landings SET keitaro_id = ? WHERE id = ? AND (keitaro_id IS NULL OR keitaro_id = 0)");
                    }

                    foreach ($rows as $r) {
                        $kid = (int) ($r['id'] ?? 0);
                        $name = trim((string) ($r['name'] ?? ''));
                        $url = trim((string) ($r['url'] ?? ''));
                        if ($url === '') {
                            // Some Keitaro builds may store it differently.
                            $url = trim((string) ($r['action_payload'] ?? ''));
                        }
                        if ($url === '') continue;
                        if ($name === '') $name = $url;

                        $state = (string) ($r['state'] ?? 'active');
                        if ($state === '') $state = 'active';

                        $type = 'redirect';
                        $actionPayload = null;

                        $kGroupId = (int) ($r['group_id'] ?? 0);
                        $groupId = ($kGroupId > 0 && isset($keitaroGroupIdToLandingGroupId[$kGroupId]))
                            ? (int) $keitaroGroupIdToLandingGroupId[$kGroupId]
                            : null;

                        $stmtFind->execute([$url]);
                        $existing = $stmtFind->fetch(PDO::FETCH_ASSOC);
                        if ($existing && isset($existing['id'])) {
                            $oid = (int) $existing['id'];
                            $keitaroLandingIdToOrbitraId[$kid] = $oid;
                            if ($stmtUpdK && $kid > 0) $stmtUpdK->execute([$kid, $oid]);
                            $result['imported']['landings']['skipped']++;
                            continue;
                        }

                        $stmtIns->execute([$name, $url, $groupId, $type, $state, $actionPayload, $kid > 0 ? $kid : null]);
                        $oid = (int) ($pdo->lastInsertId() ?: 0);
                        if ($kid > 0 && $oid > 0) $keitaroLandingIdToOrbitraId[$kid] = $oid;
                        $result['imported']['landings']['inserted']++;
                    }
                }
            }

        // ---- Offer groups (from keitaro_groups where type='offers') ----
        $keitaroGroupIdToOfferGroupId = [];
        if ($doOffers) {
            $rows = $parsed['keitaro_groups']['rows'] ?? [];
            $stmtFind = $pdo->prepare("SELECT id FROM offer_groups WHERE name = ? LIMIT 1");
            $stmtIns = $pdo->prepare("INSERT INTO offer_groups (name) VALUES (?)");

            foreach ($rows as $r) {
                $kid = (int) ($r['id'] ?? 0);
                $type = (string) ($r['type'] ?? '');
                $name = trim((string) ($r['name'] ?? ''));
                if ($name === '' || $type !== 'offers') continue;

                $stmtFind->execute([$name]);
                $existingId = $stmtFind->fetchColumn();
                if ($existingId) {
                    $keitaroGroupIdToOfferGroupId[$kid] = (int) $existingId;
                    $result['imported']['offer_groups']['skipped']++;
                    continue;
                }

                $stmtIns->execute([$name]);
                $oid = (int) ($pdo->lastInsertId() ?: 0);
                if ($kid > 0 && $oid > 0) {
                    $keitaroGroupIdToOfferGroupId[$kid] = $oid;
                }
                $result['imported']['offer_groups']['inserted']++;
            }
        }

            // ---- Offers ----
            $keitaroOfferIdToOrbitraOfferId = [];
        if ($doOffers) {
            $rows = $parsed['keitaro_offers']['rows'] ?? [];
            $stmtFind = $pdo->prepare("SELECT id, keitaro_id FROM offers WHERE is_archived = 0 AND name = ? AND COALESCE(url,'') = COALESCE(?, '') LIMIT 1");
            $stmtIns = $pdo->prepare("
                INSERT INTO offers
                (name, group_id, affiliate_network_id, url, redirect_type, is_local, geo, payout_type, payout_value, payout_auto, allow_rebills, capping_limit, capping_timezone, alt_offer_id, notes, values_json, state)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtUpdK = null;
            if ($hasOfferKeitaroId) {
                $stmtUpdK = $pdo->prepare("UPDATE offers SET keitaro_id = ? WHERE id = ? AND (keitaro_id IS NULL OR keitaro_id = 0)");
            }

            foreach ($rows as $r) {
                $kid = (int) ($r['id'] ?? 0);
                $name = trim((string) ($r['name'] ?? ''));
                if ($name === '') continue;

                $kGroupId = (int) ($r['group_id'] ?? 0);
                if ($kGroupId <= 0) $kGroupId = 0;
                $groupId = ($kGroupId > 0 && isset($keitaroGroupIdToOfferGroupId[$kGroupId])) ? (int) $keitaroGroupIdToOfferGroupId[$kGroupId] : null;

                $kAffId = (int) ($r['affiliate_network_id'] ?? 0);
                if ($kAffId <= 0) $kAffId = 0;
                if ($kAffId > 0 && !isset($keitaroAffiliateIdToOrbitraId[$kAffId]) && isset($dbAffiliateByKeitaroId[$kAffId])) {
                    $keitaroAffiliateIdToOrbitraId[$kAffId] = (int) $dbAffiliateByKeitaroId[$kAffId];
                }
                $affiliateId = ($kAffId > 0 && isset($keitaroAffiliateIdToOrbitraId[$kAffId])) ? (int) $keitaroAffiliateIdToOrbitraId[$kAffId] : null;

                $url = trim((string) ($r['url'] ?? ''));
                $actionPayload = trim((string) ($r['action_payload'] ?? ''));
                if ($url === '' && (str_starts_with($actionPayload, 'http://') || str_starts_with($actionPayload, 'https://'))) {
                    $url = $actionPayload;
                }

                $geo = orbitraKeitaroNormalizeGeo((string) ($r['country'] ?? ''));

                $payoutType = strtolower(trim((string) ($r['payout_type'] ?? 'cpa')));
                if ($payoutType === '') $payoutType = 'cpa';
                $payoutValue = (float) ($r['payout_value'] ?? 0.0);
                $payoutAuto = (int) ($r['payout_auto'] ?? 0) ? 1 : 0;

                $notes = (string) ($r['notes'] ?? '');
                $notes2 = trim($notes . "\n" . "[Keitaro] offer_id=" . $kid);

                $state = (string) ($r['state'] ?? 'active');
                if ($state === '') $state = 'active';

                $redirectType = 'redirect';
                $isLocal = 0;
                $allowRebills = 0;
                $cappingLimit = 0;
                $cappingTimezone = (string) ($r['conversion_timezone'] ?? 'UTC');
                if ($cappingTimezone === '') $cappingTimezone = 'UTC';

                $altOfferId = null;

                $stmtFind->execute([$name, $url]);
                $existing = $stmtFind->fetch(PDO::FETCH_ASSOC);
                $existingId = (int) (($existing['id'] ?? 0) ?: 0);
                if ($existingId > 0) {
                    if ($kid > 0) {
                        $keitaroOfferIdToOrbitraOfferId[$kid] = $existingId;
                        if ($stmtUpdK) {
                            $stmtUpdK->execute([$kid, $existingId]);
                        }
                    }
                    $result['imported']['offers']['skipped']++;
                    continue;
                }

                $stmtIns->execute([
                    $name,
                    $groupId,
                    $affiliateId,
                    $url,
                    $redirectType,
                    $isLocal,
                    $geo,
                    $payoutType,
                    $payoutValue,
                    $payoutAuto,
                    $allowRebills,
                    $cappingLimit,
                    $cappingTimezone,
                    $altOfferId,
                    $notes2,
                    json_encode([]),
                    $state,
                ]);
                $oid = (int) ($pdo->lastInsertId() ?: 0);
                if ($kid > 0 && $oid > 0) {
                    $keitaroOfferIdToOrbitraOfferId[$kid] = $oid;
                    if ($stmtUpdK) {
                        $stmtUpdK->execute([$kid, $oid]);
                    }
                }
                $result['imported']['offers']['inserted']++;
            }
        }

        // ---- Campaign groups (from keitaro_groups where type='campaign') ----
        $keitaroCampaignGroupIdToOrbitraId = [];
        if ($doCampaigns) {
            $rows = $parsed['keitaro_groups']['rows'] ?? [];
            $stmtFind = $pdo->prepare("SELECT id FROM campaign_groups WHERE name = ? LIMIT 1");
            $stmtIns = $pdo->prepare("INSERT INTO campaign_groups (name) VALUES (?)");

            foreach ($rows as $r) {
                $kid = (int) ($r['id'] ?? 0);
                $type = (string) ($r['type'] ?? '');
                $name = trim((string) ($r['name'] ?? ''));
                if ($name === '') continue;

                // Keitaro versions vary; keep it conservative.
                if ($type !== 'campaign' && $type !== 'campaigns') continue;

                $stmtFind->execute([$name]);
                $existingId = $stmtFind->fetchColumn();
                if ($existingId) {
                    $keitaroCampaignGroupIdToOrbitraId[$kid] = (int) $existingId;
                    $result['imported']['campaign_groups']['skipped']++;
                    continue;
                }

                $stmtIns->execute([$name]);
                $oid = (int) ($pdo->lastInsertId() ?: 0);
                if ($kid > 0 && $oid > 0) {
                    $keitaroCampaignGroupIdToOrbitraId[$kid] = $oid;
                }
                $result['imported']['campaign_groups']['inserted']++;
            }
        }

            // ---- Campaigns ----
            $keitaroCampaignIdToOrbitraId = [];
            if ($doCampaigns) {
                $rows = $parsed['keitaro_campaigns']['rows'] ?? [];
                // Alias is UNIQUE across archived rows too, so the lookup must
                // see them: with a `is_archived = 0` filter a re-import of a
                // dump containing deleted campaigns crashed on the UNIQUE
                // constraint instead of skipping what it had already imported.
                $stmtFindByAlias = $pdo->prepare("SELECT id, domain_id, keitaro_id, rotation_type, token FROM campaigns WHERE alias = ? LIMIT 1");
                $stmtIns = null;
                if ($preserveCampaignIds) {
                    if ($hasCampaignKeitaroId) {
                        $stmtIns = $pdo->prepare("
                            INSERT INTO campaigns
                            (id, name, alias, domain_id, group_id, source_id, cost_model, cost_value, uniqueness_method, uniqueness_hours, rotation_type, token, catch_404_stream_id, keitaro_id, state, is_archived, archived_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)
                        ");
                    } else {
                        $stmtIns = $pdo->prepare("
                            INSERT INTO campaigns
                            (id, name, alias, domain_id, group_id, source_id, cost_model, cost_value, uniqueness_method, uniqueness_hours, rotation_type, token, catch_404_stream_id, state, is_archived, archived_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?)
                        ");
                    }
                } else {
                    $stmtIns = $pdo->prepare("
                        INSERT INTO campaigns
                        (name, alias, domain_id, group_id, source_id, cost_model, cost_value, uniqueness_method, uniqueness_hours, rotation_type, token, catch_404_stream_id, state, is_archived, archived_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?)
                    ");
                }
                $stmtUpdDomain = $pdo->prepare("UPDATE campaigns SET domain_id = ? WHERE id = ? AND (domain_id IS NULL OR domain_id = 0)");
                // Always update token from Keitaro to preserve compatibility with existing scripts
                $stmtUpdToken = $pdo->prepare("UPDATE campaigns SET token = ? WHERE id = ?");
                $stmtUpdRotation = $pdo->prepare("UPDATE campaigns SET rotation_type = ? WHERE id = ? AND (rotation_type IS NULL OR rotation_type = '' OR rotation_type = 'weight')");
                $stmtUpdK = null;
                if ($hasCampaignKeitaroId) {
                    $stmtUpdK = $pdo->prepare("UPDATE campaigns SET keitaro_id = ? WHERE id = ? AND (keitaro_id IS NULL OR keitaro_id = 0)");
                }

            foreach ($rows as $r) {
                $kid = (int) ($r['id'] ?? 0);
                $alias = trim((string) ($r['alias'] ?? ''));
                if ($alias === '') {
                    $alias = $kid > 0 ? ('k' . $kid) : ('k' . substr(md5(json_encode($r)), 0, 8));
                }

                $name = trim((string) ($r['name'] ?? ''));
                if ($name === '') {
                    $name = $alias;
                }

                $kDomainId = (int) ($r['domain_id'] ?? 0);
                $domainId = null;
                if ($kDomainId > 0 && isset($keitaroDomainIdToOrbitraDomainId[$kDomainId])) {
                    $domainId = (int) $keitaroDomainIdToOrbitraDomainId[$kDomainId];
                }

                $kGroupId = (int) ($r['group_id'] ?? 0);
                $groupId = null;
                if ($kGroupId > 0 && isset($keitaroCampaignGroupIdToOrbitraId[$kGroupId])) {
                    $groupId = (int) $keitaroCampaignGroupIdToOrbitraId[$kGroupId];
                }

                $costModel = orbitraKeitaroMapCostModel((string) ($r['cost_type'] ?? 'CPC'));
                // cost_auto: Keitaro took the price from the link, the amount
                // beside it is a leftover.
                $costValue = !empty($r['cost_auto']) ? 0.0 : (float) ($r['cost_value'] ?? 0.0);
                $uniquenessMethod = orbitraKeitaroMapUniquenessMethod((string) ($r['uniqueness_method'] ?? 'ip'));
                $uniquenessHours = (int) ($r['cookies_ttl'] ?? 24);
                if ($uniquenessHours <= 0) $uniquenessHours = 24;
                // Keitaro dumps commonly store rotation mode in `type` (e.g. 'position'/'probability').
                // Some versions may use `rotation`; support both.
                $rotationRaw = $r['rotation'] ?? ($r['type'] ?? null);
                $rotationType = orbitraKeitaroMapRotationType($rotationRaw);
                $token = trim((string) ($r['token'] ?? ''));
                if ($token === '') $token = null;

                // Deleted/paused Keitaro campaigns must not come back serving
                // traffic (see orbitraKeitaroMapCampaignStatus()).
                $campaignStatus = orbitraKeitaroMapCampaignStatus($r);

                $sourceId = null;
                $kSourceId = (int) ($r['traffic_source_id'] ?? 0);
                if ($kSourceId > 0) {
                    if (!isset($keitaroTrafficSourceIdToOrbitraId[$kSourceId]) && isset($dbTrafficSourcesByKeitaroId[$kSourceId])) {
                        $keitaroTrafficSourceIdToOrbitraId[$kSourceId] = (int) $dbTrafficSourcesByKeitaroId[$kSourceId];
                    }
                    if (isset($keitaroTrafficSourceIdToOrbitraId[$kSourceId])) {
                        $sourceId = (int) $keitaroTrafficSourceIdToOrbitraId[$kSourceId];
                    }
                }

                $stmtFindByAlias->execute([$alias]);
                $existing = $stmtFindByAlias->fetch(PDO::FETCH_ASSOC);
                $existingId = (int) (($existing['id'] ?? 0) ?: 0);
                if ($existingId > 0) {
                    $keitaroCampaignIdToOrbitraId[$kid] = $existingId;
                    // If campaign already exists, we can still fill in missing domain_id and keitaro_id safely.
                    if ($domainId !== null) {
                        $stmtUpdDomain->execute([(int) $domainId, $existingId]);
                    }
                    if ($stmtUpdK && $kid > 0) {
                        $stmtUpdK->execute([$kid, $existingId]);
                    }
                    if ($token !== null) {
                        $stmtUpdToken->execute([$token, $existingId]);
                    }
                    $existingRotation = strtolower(trim((string) ($existing['rotation_type'] ?? '')));
                    if ($rotationType === 'position' && ($existingRotation === '' || $existingRotation === 'weight')) {
                        $stmtUpdRotation->execute([$rotationType, $existingId]);
                    }
                    $result['imported']['campaigns']['skipped']++;
                    continue;
                }

                if ($preserveCampaignIds && $kid > 0) {
                    if ($hasCampaignKeitaroId) {
                        $stmtIns->execute([
                            $kid,
                            $name,
                            $alias,
                            $domainId,
                            $groupId,
                            $sourceId,
                            $costModel,
                            $costValue,
                            $uniquenessMethod,
                            $uniquenessHours,
                            $rotationType,
                            $token,
                            $kid,
                            $campaignStatus['state'],
                            $campaignStatus['is_archived'],
                            $campaignStatus['archived_at'],
                        ]);
                    } else {
                        $stmtIns->execute([
                            $kid,
                            $name,
                            $alias,
                            $domainId,
                            $groupId,
                            $sourceId,
                            $costModel,
                            $costValue,
                            $uniquenessMethod,
                            $uniquenessHours,
                            $rotationType,
                            $token,
                            $campaignStatus['state'],
                            $campaignStatus['is_archived'],
                            $campaignStatus['archived_at'],
                        ]);
                    }
                    $oid = $kid;
                    $keitaroCampaignIdToOrbitraId[$kid] = $oid;
                } else {
                    $stmtIns->execute([
                        $name,
                        $alias,
                        $domainId,
                        $groupId,
                        $sourceId,
                        $costModel,
                        $costValue,
                        $uniquenessMethod,
                        $uniquenessHours,
                        $rotationType,
                        $token,
                        $campaignStatus['state'],
                        $campaignStatus['is_archived'],
                        $campaignStatus['archived_at'],
                    ]);
                    $oid = (int) ($pdo->lastInsertId() ?: 0);
                    if ($kid > 0 && $oid > 0) {
                        $keitaroCampaignIdToOrbitraId[$kid] = $oid;
                        if ($stmtUpdK) {
                            $stmtUpdK->execute([$kid, $oid]);
                        }
                    }
                }
                $result['imported']['campaigns']['inserted']++;

                if ($kDomainId > 0 && $domainId === null) {
                    $result['warnings'][] = "Campaign '{$alias}': keitaro domain_id={$kDomainId} was not mapped (domain not found in import)";
                }
            }
        }

            // ---- Streams (flows) ----
            if ($doStreams) {
                $rows = $parsed['keitaro_streams']['rows'] ?? [];
                $offerAssoc = $parsed['keitaro_stream_offer_associations']['rows'] ?? [];
                $landingAssoc = $parsed['keitaro_stream_landing_associations']['rows'] ?? [];
                $filtersRows = $parsed['keitaro_stream_filters']['rows'] ?? [];

                // Index associations by stream_id for fast lookup.
                $offersByStream = [];
                foreach ($offerAssoc as $a) {
                    $sid = (int) ($a['stream_id'] ?? ($a['streamId'] ?? 0));
                    $oid = (int) ($a['offer_id'] ?? ($a['offerId'] ?? 0));
                    if ($sid <= 0 || $oid <= 0) continue;
                    $w = orbitraKeitaroExtractWeight($a);
                    $offersByStream[$sid][] = ['offer_id' => $oid, 'weight' => $w];
                }
                $landingsByStream = [];
                foreach ($landingAssoc as $a) {
                    $sid = (int) ($a['stream_id'] ?? ($a['streamId'] ?? 0));
                    $lid = (int) ($a['landing_id'] ?? ($a['landingId'] ?? 0));
                    if ($sid <= 0 || $lid <= 0) continue;
                    $w = orbitraKeitaroExtractWeight($a);
                    $landingsByStream[$sid][] = ['landing_id' => $lid, 'weight' => $w];
                }

                // Normalize weights per stream to avoid invalid sums (e.g. when weights are missing in dump).
                foreach ($offersByStream as $sid => $items) {
                    $offersByStream[$sid] = orbitraKeitaroNormalizeWeights($items, 'weight', 100);
                }
                foreach ($landingsByStream as $sid => $items) {
                    $landingsByStream[$sid] = orbitraKeitaroNormalizeWeights($items, 'weight', 100);
                }
                $filtersByStream = [];
                foreach ($filtersRows as $f) {
                    $sid = (int) ($f['stream_id'] ?? ($f['streamId'] ?? 0));
                    if ($sid <= 0) continue;
                    $filtersByStream[$sid][] = $f;
                }

                // Aggregate "did not travel exactly" counters for the report.
                $droppedFilterTypes = [];
                $approxFilterTypes = [];
                $streamActionNotes = [];

                // Prepare SQL.
                $stmtFind = null;
                if ($hasStreamKeitaroId) {
                    $stmtFind = $pdo->prepare("SELECT id FROM streams WHERE keitaro_id = ? LIMIT 1");
                } else {
                    $stmtFind = $pdo->prepare("SELECT id FROM streams WHERE campaign_id = ? AND name = ? AND position = ? LIMIT 1");
                }
                $stmtIns = $pdo->prepare("
                    INSERT INTO streams
                    (campaign_id, offer_id, name, weight, is_active, type, position, filters_json, schema_type, action_payload, schema_custom_json, keitaro_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                // Keitaro's AND/OR per stream, written separately so the
                // statements above keep working on a streams table that
                // predates the filters_logic column.
                $stmtLogic = $hasStreamFiltersLogic
                    ? $pdo->prepare("UPDATE streams SET filters_logic = ? WHERE id = ?")
                    : null;
                $stmtUpd = null;
                if ($hasStreamKeitaroId) {
                    $stmtUpd = $pdo->prepare("
                        UPDATE streams
                        SET offer_id = ?,
                            name = ?,
                            weight = ?,
                            is_active = ?,
                            type = ?,
                            position = ?,
                            filters_json = ?,
                            schema_type = ?,
                            action_payload = ?,
                            schema_custom_json = ?,
                            keitaro_id = COALESCE(keitaro_id, ?)
                        WHERE id = ?
                    ");
                } else {
                    $stmtUpd = $pdo->prepare("
                        UPDATE streams
                        SET offer_id = ?,
                            name = ?,
                            weight = ?,
                            is_active = ?,
                            type = ?,
                            position = ?,
                            filters_json = ?,
                            schema_type = ?,
                            action_payload = ?,
                            schema_custom_json = ?
                        WHERE id = ?
                    ");
                }

                foreach ($rows as $r) {
                    $kStreamId = (int) ($r['id'] ?? 0);
                    $kCampaignId = (int) ($r['campaign_id'] ?? 0);
                    if ($kCampaignId <= 0) continue;

                    if (!isset($keitaroCampaignIdToOrbitraId[$kCampaignId]) && isset($dbCampaignsByKeitaroId[$kCampaignId])) {
                        $keitaroCampaignIdToOrbitraId[$kCampaignId] = (int) $dbCampaignsByKeitaroId[$kCampaignId];
                    }
                    $campaignId = $keitaroCampaignIdToOrbitraId[$kCampaignId] ?? null;
                    if (!$campaignId) {
                        $result['warnings'][] = "Stream {$kStreamId}: keitaro campaign_id={$kCampaignId} not mapped";
                        continue;
                    }

                    $name = trim((string) ($r['name'] ?? ($r['title'] ?? '')));
                    if ($name === '') $name = 'Stream ' . ($kStreamId > 0 ? $kStreamId : '');

                    $position = (int) ($r['position'] ?? 0);
                    $weightRaw = $r['weight'] ?? null;
                    $weight = 100;
                    if ($weightRaw !== null && $weightRaw !== '' && is_numeric($weightRaw)) {
                        $weight = (int) $weightRaw;
                    }
                    if ($weight < 0) $weight = 0;

                    $state = strtolower(trim((string) ($r['state'] ?? ($r['status'] ?? 'active'))));
                    $isActive = ($state === '' || $state === 'active' || $state === 'enabled' || $state === 'on') ? 1 : 0;

                    $kType = strtolower(trim((string) ($r['type'] ?? 'regular')));
                    // Keitaro stream.type: regular | default | forced (varies by version)
                    // Orbitra stream.type: regular | fallback | intercepting
                    $kTypeNorm = $kType;
                    if ($kTypeNorm === 'default') $kTypeNorm = 'fallback';
                    if ($kTypeNorm === 'forced') $kTypeNorm = 'intercepting';
                    $type = in_array($kTypeNorm, ['regular', 'fallback', 'intercepting'], true) ? $kTypeNorm : 'regular';

                    // Keitaro "default" streams are evaluated last even if position=1. Put them at the end of the list.
                    if ($type === 'fallback') {
                        $position = 1000000 + max(0, $position);
                    }

                    $filtersLogic = orbitraKeitaroStreamFilterLogic($r);
                    $filters = orbitraKeitaroBuildOrbitraFilters($filtersByStream[$kStreamId] ?? [], $droppedFilterTypes, $approxFilterTypes, $filtersLogic);
                    if ($type === 'regular') {
                        foreach ($filters as $ff) {
                            if (($ff['name'] ?? '') === 'Bot' && ($ff['mode'] ?? '') === 'include') {
                                $type = 'intercepting';
                                break;
                            }
                        }
                    }

                    // Build schema from associations.
                    $schemaOffers = [];
                    foreach (($offersByStream[$kStreamId] ?? []) as $a) {
                        $kOfferId = (int) ($a['offer_id'] ?? 0);
                        if ($kOfferId <= 0) continue;
                        if (!isset($keitaroOfferIdToOrbitraOfferId[$kOfferId]) && isset($dbOffersByKeitaroId[$kOfferId])) {
                            $keitaroOfferIdToOrbitraOfferId[$kOfferId] = (int) $dbOffersByKeitaroId[$kOfferId];
                        }
                        $oid = $keitaroOfferIdToOrbitraOfferId[$kOfferId] ?? null;
                        if ($oid) {
                            $schemaOffers[] = ['id' => (int) $oid, 'weight' => (int) ($a['weight'] ?? 100)];
                        }
                    }
                    $schemaLandings = [];
                    foreach (($landingsByStream[$kStreamId] ?? []) as $a) {
                        $kLandingId = (int) ($a['landing_id'] ?? 0);
                        if ($kLandingId <= 0) continue;
                        if (!isset($keitaroLandingIdToOrbitraId[$kLandingId]) && isset($dbLandingsByKeitaroId[$kLandingId])) {
                            $keitaroLandingIdToOrbitraId[$kLandingId] = (int) $dbLandingsByKeitaroId[$kLandingId];
                        }
                        $lid = $keitaroLandingIdToOrbitraId[$kLandingId] ?? null;
                        if ($lid) {
                            $schemaLandings[] = ['id' => (int) $lid, 'weight' => (int) ($a['weight'] ?? 100)];
                        }
                    }

                    $schemaType = 'redirect';
                    $actionPayload = null;
                    $custom = [];

                    $kSchema = strtolower(trim((string) ($r['schema'] ?? '')));
                    $kActionType = strtolower(trim((string) ($r['action_type'] ?? ($r['action'] ?? ''))));
                    // Keitaro stores the stream's payload in the same-named
                    // column: the destination URL for the direct-URL schema,
                    // the HTML/text shown by show_html/show_text actions, the
                    // target campaign id for the campaign schema. Ignoring it
                    // made every such stream arrive empty ("URL not found.").
                    $kActionPayload = trim((string) ($r['action_payload'] ?? ''));

                    // The Keitaro schema decides what the stream IS; the action
                    // type only refines it. A stray status404 under the
                    // landings schema used to turn a landing stream into a
                    // 404 page.
                    if ($kSchema === 'action') {
                        $schemaType = 'action';
                        if (strpos($kActionType, '404') !== false) {
                            $actionPayload = 'not_found';
                        } else if (strpos($kActionType, 'html') !== false) {
                            // Orbitra action streams store "type" or
                            // "type:payload" (the editor and the runtime both
                            // split on the first colon).
                            $actionPayload = $kActionPayload !== '' ? 'show_html:' . $kActionPayload : 'show_html';
                        } else if (strpos($kActionType, 'text') !== false) {
                            $actionPayload = $kActionPayload !== '' ? 'show_text:' . $kActionPayload : 'show_text';
                        } else if (strpos($kActionType, 'campaign') !== false) {
                            $actionPayload = orbitraKeitaroResolveCampaignTargetPayload(
                                $kStreamId,
                                (int) $kActionPayload,
                                $keitaroCampaignIdToOrbitraId,
                                $dbCampaignsByKeitaroId,
                                $result
                            );
                        } else {
                            // Keep "action" branch, but do nothing.
                            $actionPayload = 'do_nothing';
                        }
                    } else if ($kSchema === 'campaign') {
                        // "Pass the visitor to another campaign": the target id
                        // lives in action_payload.
                        $schemaType = 'action';
                        $actionPayload = orbitraKeitaroResolveCampaignTargetPayload(
                            $kStreamId,
                            (int) $kActionPayload,
                            $keitaroCampaignIdToOrbitraId,
                            $dbCampaignsByKeitaroId,
                            $result
                        );
                    } else if ($kSchema === 'redirect') {
                        // Direct URL schema: destination in action_payload,
                        // redirect method in action_type ('http' | 'meta' |
                        // 'double_meta'). Stored the way the editor and the
                        // runtime read it back (schema_custom.direct_url).
                        if (preg_match('#^https?://#i', $kActionPayload)) {
                            $custom['redirect_mode'] = 'direct_url';
                            $custom['direct_url'] = $kActionPayload;
                            $custom['offers'] = $schemaOffers;
                            if ($kActionType === 'meta') {
                                $custom['redirect_type'] = 'meta_refresh';
                            } else if ($kActionType === 'double_meta') {
                                $custom['redirect_type'] = 'double_meta';
                            }
                        } else if ($kActionPayload !== '') {
                            $result['warnings'][] = "Stream {$kStreamId}: schema=redirect but action_payload is not a URL";
                            $streamActionNotes['schema=redirect without a URL in action_payload'] = ($streamActionNotes['schema=redirect without a URL in action_payload'] ?? 0) + 1;
                        }
                    }

                    if ($schemaType === 'redirect' && $actionPayload === null && empty($custom['direct_url'])) {
                        if (!empty($schemaLandings)) {
                            $schemaType = 'landing_offer';
                            $custom['landings'] = $schemaLandings;
                            $custom['offers'] = $schemaOffers;
                        } else {
                            $schemaType = 'redirect';
                            $custom['offers'] = $schemaOffers;
                        }
                    }

                    $filtersJson = json_encode($filters, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    $customJson = json_encode($custom, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                    // Try to set legacy offer_id too (for backward compatibility).
                    $legacyOfferId = null;
                    if (!empty($schemaOffers)) {
                        $legacyOfferId = (int) ($schemaOffers[0]['id'] ?? 0) ?: null;
                    }

                    $existingStreamId = null;
                    if ($hasStreamKeitaroId) {
                        $stmtFind->execute([$kStreamId]);
                        $existingStreamId = (int) ($stmtFind->fetchColumn() ?: 0);
                    } else {
                        $stmtFind->execute([(int) $campaignId, $name, $position]);
                        $existingStreamId = (int) ($stmtFind->fetchColumn() ?: 0);
                    }
                    if ($existingStreamId > 0) {
                        // Keep import idempotent: re-running import updates the existing stream.
                        if ($hasStreamKeitaroId) {
                            $stmtUpd->execute([
                                $legacyOfferId,
                                $name,
                                $weight,
                                $isActive,
                                $type,
                                $position,
                                $filtersJson,
                                $schemaType,
                                $actionPayload,
                                $customJson,
                                $kStreamId > 0 ? $kStreamId : null,
                                $existingStreamId,
                            ]);
                        } else {
                            $stmtUpd->execute([
                                $legacyOfferId,
                                $name,
                                $weight,
                                $isActive,
                                $type,
                                $position,
                                $filtersJson,
                                $schemaType,
                                $actionPayload,
                                $customJson,
                                $existingStreamId,
                            ]);
                        }
                        if ($stmtLogic) {
                            $stmtLogic->execute([$filtersLogic, $existingStreamId]);
                        }
                        $result['imported']['streams']['updated']++;
                        continue;
                    }

                    $stmtIns->execute([
                        (int) $campaignId,
                        $legacyOfferId,
                        $name,
                        $weight,
                        $isActive,
                        $type,
                        $position,
                        $filtersJson,
                        $schemaType,
                        $actionPayload,
                        $customJson,
                        $kStreamId > 0 ? $kStreamId : null,
                    ]);
                    if ($stmtLogic) {
                        $stmtLogic->execute([$filtersLogic, (int) $pdo->lastInsertId()]);
                    }
                    $result['imported']['streams']['inserted']++;
                }

                // Surface what could not be migrated exactly, in one line per
                // kind — same spirit as the per-entity warnings above.
                if (!empty($droppedFilterTypes)) {
                    arsort($droppedFilterTypes);
                    $parts = [];
                    foreach ($droppedFilterTypes as $ftype => $n) {
                        $parts[] = $ftype . ' ×' . $n;
                    }
                    $result['warnings'][] = array_sum($droppedFilterTypes) . ' filter(s) not migrated (no Orbitra equivalent): ' . implode(', ', $parts);
                }
                if (!empty($approxFilterTypes)) {
                    $parts = [];
                    foreach ($approxFilterTypes as $ftype => $n) {
                        $parts[] = $ftype . ' ×' . $n;
                    }
                    $result['warnings'][] = array_sum($approxFilterTypes) . ' filter(s) migrated approximately, check them: ' . implode(', ', $parts);
                }
                if (!empty($streamActionNotes)) {
                    $parts = [];
                    foreach ($streamActionNotes as $note => $n) {
                        $parts[] = $note . ' ×' . $n;
                    }
                    $result['warnings'][] = array_sum($streamActionNotes) . ' stream action(s) not migrated exactly: ' . implode(', ', $parts);
                }
            }

        // ---- Campaign postbacks ----
        if ($doCampaignPostbacks) {
            $rows = $parsed['keitaro_campaign_postbacks']['rows'] ?? [];
            $stmtFind = $pdo->prepare("SELECT id FROM campaign_postbacks WHERE campaign_id = ? AND url = ? LIMIT 1");
            $stmtIns = $pdo->prepare("INSERT INTO campaign_postbacks (campaign_id, url, method, statuses) VALUES (?, ?, ?, ?)");

            foreach ($rows as $r) {
                $kCampaignId = (int) ($r['campaign_id'] ?? ($r['campaignId'] ?? 0));
                if ($kCampaignId <= 0) continue;
                $campaignId = $keitaroCampaignIdToOrbitraId[$kCampaignId] ?? null;
                if (!$campaignId) {
                    $result['warnings'][] = "Postback: keitaro campaign_id={$kCampaignId} was not mapped (campaign not found/imported)";
                    continue;
                }

                $url = trim((string) ($r['url'] ?? ($r['postback_url'] ?? '')));
                if ($url === '') continue;
                $method = strtoupper(trim((string) ($r['method'] ?? 'GET')));
                if ($method === '') $method = 'GET';
                $statuses = (string) ($r['statuses'] ?? 'lead,sale,rejected');
                if ($statuses === '') $statuses = 'lead,sale,rejected';

                $stmtFind->execute([(int) $campaignId, $url]);
                if ($stmtFind->fetchColumn()) {
                    $result['imported']['campaign_postbacks']['skipped']++;
                    continue;
                }

                $stmtIns->execute([(int) $campaignId, $url, $method, $statuses]);
                $result['imported']['campaign_postbacks']['inserted']++;
            }
        }

        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
