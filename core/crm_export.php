<?php
/**
 * CSV export of the CRM vault (`action=crm_leads_export`). The row selection
 * stays in api.php, shared with the list. The raw network exchange is left out
 * on purpose: it can carry the network's API keys.
 */

/** Header => row key. New columns go to the end: files are read by position too. */
function orbitraCrmExportColumns(): array
{
    return [
        'ID' => 'id', 'Date' => 'created_at', 'SubID' => 'click_id', 'Customer' => 'customer_name',
        'Raw Phone' => 'raw_phone', 'E.164 Phone' => 'clean_phone', 'Network' => 'network',
        'Network Lead' => 'network_lead_id', 'Campaign' => 'campaign_name', 'Status' => 'status',
        'S2S' => 's2s_postback_status', 'Suspect' => 'shave_suspect', 'Duplicate' => 'is_duplicate',
        'QA' => 'is_qa_test', 'Payout' => 'payout', 'Currency' => 'currency',
        'Updated' => 'updated_at', 'Status Reason' => 'status_reason', 'Status Source' => 'status_source',
        'Lost In Transit' => 'lost_in_transit', 'Landing' => 'landing_name', 'Network Offer ID' => 'offer_id',
        'Product' => 'product', 'Price' => 'price', 'Geo' => 'geo', 'IP' => 'ip', 'User Agent' => 'user_agent',
        'Click Time' => 'x_click_time', 'Language' => 'x_language', 'Region' => 'x_region', 'City' => 'x_city',
        'Device' => 'x_device', 'OS' => 'x_os', 'Browser' => 'x_browser', 'ISP' => 'x_isp', 'Referrer' => 'x_referer',
    ];
}

/** Attribution columns of the lead itself; exported among the parameters. */
const ORBITRA_CRM_EXPORT_ATTRIBUTION = ['utm_source', 'utm_campaign', 'utm_placement', 'adset_id', 'adset_name', 'ad_id', 'ad_name'];

/** SELECT additions for the export; needs `LEFT JOIN clicks cl`. */
function orbitraCrmExportClickSql(): string
{
    return ', cl.created_at AS x_click_time, cl.language AS x_language, cl.region AS x_region, cl.city AS x_city,
        cl.device_type AS x_device, cl.os AS x_os, cl.browser AS x_browser, cl.isp AS x_isp, cl.referer AS x_referer,
        cl.parameters_json AS x_params';
}

/** Form fields and URL parameters met among the selected leads (alias l). */
function orbitraCrmExportParamKeys(PDO $pdo, string $where, array $params): array
{
    return orbitraExportSortParamKeys(array_merge(
        ORBITRA_CRM_EXPORT_ATTRIBUTION,
        orbitraExportParamKeys($pdo, 'l.sub_data_json', 'crm_leads l', $where, $params),
        orbitraExportParamKeys($pdo, 'cl.parameters_json', 'crm_leads l JOIN clicks cl ON cl.id = l.click_id', $where, $params)
    ));
}

/** One CSV row, header => value. The lead's own data wins over the click's. */
function orbitraCrmExportRow(array $row, array $paramKeys): array
{
    $line = [];
    foreach (orbitraCrmExportColumns() as $header => $key) {
        $value = $row[$key] ?? '';
        $line[$header] = $value === 'Unknown' ? '' : $value;
    }
    $values = [];
    $filled = static fn($value) => $value !== null && $value !== '';
    foreach ([$row['x_params'] ?? '', $row['sub_data_json'] ?? ''] as $json) {
        $decoded = json_decode((string) $json, true);
        $values = array_replace($values, array_filter(is_array($decoded) ? $decoded : [], $filled));
    }
    foreach (ORBITRA_CRM_EXPORT_ATTRIBUTION as $key) {
        if ($filled($row[$key] ?? null)) {
            $values[$key] = $row[$key];
        }
    }
    return orbitraExportAppendParams($line, $paramKeys, $values);
}
