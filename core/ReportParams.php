<?php
// core/ReportParams.php
//
// Which URL parameters the clicks actually carry: the list every analytics
// screen offers next to its own dimensions, so nothing has to be declared in
// the campaign first.

require_once __DIR__ . '/resource_access.php';

const ORBITRA_REPORT_PARAMS_SAMPLE = 50000;
const ORBITRA_REPORT_PARAMS_MAX = 150;

/**
 * Parameter names of the latest clicks (30 days, at most 50 000 of them: a
 * suggestion list must not scan a large tracker), most frequent first, each
 * with an example value. Only campaigns the user may see.
 *
 * @return array<array{key: string, clicks: int, example: string}>
 */
function orbitraReportParams(PDO $pdo, int $campaignId = 0): array
{
    $where = ["cl.created_at >= datetime('now', '-30 days')"];
    $scope = orbitraCampaignScopeInSql(orbitraCampaignScope($pdo), 'cl.campaign_id');
    if ($scope !== '') {
        $where[] = $scope;
    }
    if ($campaignId > 0) {
        $where[] = 'cl.campaign_id = ' . $campaignId;
    }
    // Not something to compare traffic by: whole addresses, the click's price,
    // and ids that are different on every click.
    $skip = "'" . implode("','", [
        'page_url', 'entry_url', 'se_referrer', 'landing_page_url', 'request_url', 'meta_matching', 'meta_external_id', 'cost', 'currency',
        'fbc', 'fbp', 'fbclid', 'gclid', 'gbraid', 'wbraid', 'ttclid', 'msclkid', 'twclid', 'rdt_cid', 'li_fat_id', 'epik', 'obclid', 'ScCid', 'yclid', 'ttp',
    ]) . "'";
    $rows = $pdo->query('
        SELECT je.key AS k, COUNT(*) AS c, MAX(CAST(je.value AS TEXT)) AS v
        FROM (SELECT cl.parameters_json AS p FROM clicks cl WHERE ' . implode(' AND ', $where) . '
              ORDER BY cl.created_at DESC LIMIT ' . ORBITRA_REPORT_PARAMS_SAMPLE . ") s,
             json_each(CASE WHEN json_valid(s.p) THEN s.p END) je
        WHERE je.key NOT IN ($skip) AND je.key NOT LIKE 'fx\\_%' ESCAPE '\\' AND je.value IS NOT NULL AND je.value <> ''
        GROUP BY je.key ORDER BY c DESC, k ASC LIMIT " . ORBITRA_REPORT_PARAMS_MAX)->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $r['k'])) {
            $out[] = ['key' => (string) $r['k'], 'clicks' => (int) $r['c'], 'example' => mb_substr((string) $r['v'], 0, 60)];
        }
    }
    return $out;
}
