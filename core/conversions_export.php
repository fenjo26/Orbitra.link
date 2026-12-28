<?php
/**
 * CSV export of the conversion log (`action=conversions_export`): the columns,
 * including the data of the click behind each conversion and its URL
 * parameters. The row selection stays in api.php, shared with the log itself.
 */

/** Upper bound of URL-parameter columns; the most frequent ones win. */
const ORBITRA_CONV_EXPORT_PARAM_MAX = 60;

/**
 * Header => row key. New columns go to the end: files are read by position too.
 */
function orbitraConversionsExportColumns(): array
{
    return [
        'ID' => 'id', 'Click ID' => 'click_id', 'TID' => 'tid', 'Status' => 'status',
        'Payout' => 'payout', 'Currency' => 'currency', 'Campaign' => 'campaign_name',
        'Offer' => 'offer_name', 'Country' => 'country_code', 'Source' => 'source_name',
        'Landing' => 'landing_name', 'IP' => 'ip', 'Created' => 'created_at',
        'Original Status' => 'original_status', 'Click Time' => 'x_click_time',
        'Language' => 'x_language', 'Region' => 'x_region', 'City' => 'x_city',
        'Device' => 'device_type', 'OS' => 'os', 'Browser' => 'browser',
        'ISP' => 'x_isp', 'Stream' => 'x_stream', 'Domain' => 'x_domain',
        'Referrer' => 'x_referer', 'User Agent' => 'x_user_agent',
    ];
}

/** SELECT additions for the export; needs `LEFT JOIN clicks cl`. */
function orbitraConversionsExportClickSql(string $dbTzOffset): string
{
    return ",
                       datetime(COALESCE(cl.created_at, cv.click_created_at), '$dbTzOffset') as x_click_time,
                       cl.language as x_language,
                       cl.region as x_region,
                       cl.city as x_city,
                       cl.isp as x_isp,
                       cl.domain as x_domain,
                       cl.referer as x_referer,
                       COALESCE(NULLIF(cl.user_agent, ''), cv.user_agent) as x_user_agent,
                       (SELECT st.name FROM streams st WHERE st.id = COALESCE(cv.stream_id, cl.stream_id)) as x_stream,
                       cl.parameters_json as x_params";
}

/**
 * URL parameters met among the selected conversions, sub ids first.
 * $where / $params are the log's own filter (aliases cv, c).
 */
function orbitraConversionsExportParamKeys(PDO $pdo, string $where, array $params): array
{
    $stmt = $pdo->prepare("
        SELECT je.key AS k, COUNT(*) AS n
        FROM conversions cv
        LEFT JOIN campaigns c ON cv.campaign_id = c.id
        JOIN clicks cl ON cl.id = cv.click_id,
             json_each(CASE WHEN json_valid(cl.parameters_json) THEN cl.parameters_json END) je
        WHERE $where
        GROUP BY je.key
        ORDER BY n DESC, k ASC
    ");
    $stmt->execute($params);
    $keys = [];
    while (($key = $stmt->fetchColumn()) !== false) {
        // Names come from visitors' URLs: only plain identifiers become headers.
        if (orbitraLogsValidParamName((string) $key)) {
            $keys[] = (string) $key;
            if (count($keys) >= ORBITRA_CONV_EXPORT_PARAM_MAX) {
                break;
            }
        }
    }
    $stmt->closeCursor();
    $subIds = ['sub_id_1', 'sub_id_2', 'sub_id_3', 'sub_id_4', 'sub_id_5'];
    $rest = array_diff($keys, $subIds);
    natcasesort($rest);
    return array_merge($subIds, array_values($rest));
}

/** One CSV row, header => value, with the money the user may not see blanked. */
function orbitraConversionsExportRow(array $row, array $paramKeys, array $financeFlags): array
{
    $urlParams = json_decode((string) ($row['x_params'] ?? ''), true);
    $urlParams = is_array($urlParams) ? $urlParams : [];
    if (!orbitraAllFinanceVisible($financeFlags)) {
        $row = orbitraMaskFinance($row, $financeFlags);
        $urlParams = orbitraMaskFinance($urlParams, $financeFlags);
    }
    $line = [];
    foreach (orbitraConversionsExportColumns() as $header => $key) {
        $value = $row[$key] ?? '';
        $line[$header] = $value === 'Unknown' ? '' : $value;
    }
    foreach ($paramKeys as $key) {
        // The postback may carry its own sub ids, kept on the conversion.
        $value = $urlParams[$key] ?? (strpos($key, 'sub_id_') === 0 ? ($row[$key] ?? '') : '');
        // A parameter called like a built-in column must not replace it.
        $line[array_key_exists($key, $line) ? 'param_' . $key : $key] = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
    }
    return $line;
}
