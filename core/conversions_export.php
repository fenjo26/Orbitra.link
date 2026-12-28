<?php
/**
 * CSV export of the conversion log (`action=conversions_export`): the columns,
 * including the data of the click behind each conversion and its URL
 * parameters. The row selection stays in api.php, shared with the log itself.
 */

require_once __DIR__ . '/conversion_clicks.php';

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

/** SELECT additions for the export; needs orbitraClickOrKeptJoinSql(). */
function orbitraConversionsExportClickSql(string $dbTzOffset): string
{
    $col = 'orbitraClickOrKeptCol';
    $sql = ",
                       datetime(COALESCE(cl.created_at, ck.created_at, cv.click_created_at), '$dbTzOffset') as x_click_time,
                       COALESCE(NULLIF({$col('user_agent')}, ''), cv.user_agent) as x_user_agent,
                       (SELECT st.name FROM streams st WHERE st.id = COALESCE(cv.stream_id, cl.stream_id, ck.stream_id)) as x_stream,
                       {$col('parameters_json')} as x_params";
    foreach (['language', 'region', 'city', 'isp', 'domain', 'referer'] as $name) {
        $sql .= ", {$col($name)} as x_$name";
    }
    return $sql;
}

/**
 * URL parameters met among the selected conversions, sub ids first.
 * $where / $params are the log's own filter (aliases cv, c).
 */
function orbitraConversionsExportParamKeys(PDO $pdo, string $where, array $params): array
{
    $keys = orbitraExportParamKeys(
        $pdo,
        orbitraClickOrKeptCol('parameters_json'),
        'conversions cv LEFT JOIN campaigns c ON cv.campaign_id = c.id ' . orbitraClickOrKeptJoinSql('cv.click_id'),
        $where,
        $params
    );
    return orbitraExportSortParamKeys(array_merge(['sub_id_1', 'sub_id_2', 'sub_id_3', 'sub_id_4', 'sub_id_5'], $keys));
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
    // The postback may carry its own sub ids, kept on the conversion.
    for ($i = 1; $i <= 5; $i++) {
        $urlParams["sub_id_$i"] = $urlParams["sub_id_$i"] ?? ($row["sub_id_$i"] ?? '');
    }
    $line = orbitraExportAppendParams($line, $paramKeys, $urlParams);
    return $line;
}
