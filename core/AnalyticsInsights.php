<?php
// core/AnalyticsInsights.php
//
// Analytics → Insights (action=analytics_insights): reports that answer a
// question instead of listing numbers. Read-only, computed from the same
// clicks and conversions, with the same filters, campaign scope and Safe Page
// rule as Trends (orbitraAnalyticsFilterSql).
//
//   heatmap      hour × weekday: when traffic pays
//   funnel       click → offer → conversion → sale, against the previous period
//   advice       what to stop, what to scale (Poisson test against break-even)
//   significance is the difference between variants real or luck
//   fatigue      ads whose CTR / CR / ROI fell against the previous period
//   delay        how long after the click conversions arrive
//   payback      return on ad spend by day of a click's life (D0, D1, D7…)
//   forecast     the next days from recent level, trend and weekday pattern
//   organic      free traffic (search, social, links in the real world): pages,
//                referrers and link tags, what grew, what fell
//   summary      the above in one answer, for the overview screen and AI
//
// Money: `cost` as in every report; `revenue` without rejected and trash
// conversions, because these reports advise on spending and a rejected lead
// must not look like income. The forecast is the exception: it continues the
// Trends chart, so it uses the chart's revenue.
//
// Verdicts are codes, never prose: the panel translates them, and an AI
// assistant gets the numbers behind each one.

require_once __DIR__ . '/AnalyticsTrends.php';
require_once __DIR__ . '/ReportMetrics.php';
require_once __DIR__ . '/ClickParams.php';
require_once __DIR__ . '/ReferrerDimension.php';

if (!function_exists('orbitraAnalyticsInsights')) {

    /** SQL of one grouping dimension over `clicks cl`, or null when unknown. */
    function orbitraInsightDimensionSql(PDO $pdo, string $dim): ?string
    {
        $columns = [
            'campaign_id' => 'cl.campaign_id', 'offer_id' => 'cl.offer_id', 'landing_id' => 'cl.landing_id',
            'stream_id' => 'cl.stream_id', 'source_id' => 'cl.source_id', 'country' => 'cl.country_code',
            'device_type' => 'cl.device_type', 'os' => 'cl.os', 'browser' => 'cl.browser',
            'creative' => 'cl.ad_ref',
        ];
        if (isset($columns[$dim])) {
            // 0 and '' both mean "not set" for ids and names.
            return "NULLIF(NULLIF(CAST({$columns[$dim]} AS TEXT), ''), '0')";
        }
        if ($dim === 'referrer_or_tag') {
            $source = orbitraInsightDimensionSql($pdo, 'param_utm_source');
            $medium = orbitraInsightDimensionSql($pdo, 'param_utm_medium');
            // Mail programs send no referrer: a mailing is known by its tag.
            return "CASE WHEN LOWER(COALESCE($medium, '')) IN ('email', 'e-mail', 'mail', 'newsletter')
                          OR LOWER(COALESCE($source, '')) IN ('email', 'e-mail', 'mail', 'newsletter') THEN '#email'
                    ELSE COALESCE(" . orbitraInsightDimensionSql($pdo, 'referrer_domain') . ", CASE WHEN $source IS NOT NULL THEN '#tag' END) END";
        }
        if ($dim === 'referrer_domain' || $dim === 'entry_page') {
            orbitraRegisterReferrerSql($pdo);
            if ($dim === 'referrer_domain') {
                return 'orbitra_referrer_domain(' . orbitraReferrerSql('cl') . ')';
            }
            // The first page of the visit, as the script on the site reports it.
            return "CASE WHEN json_valid(cl.parameters_json) THEN orbitra_referrer_page(COALESCE("
                . "NULLIF(json_extract(cl.parameters_json, '\$.entry_url'), ''), NULLIF(json_extract(cl.parameters_json, '\$.page_url'), ''))) END";
        }
        if (preg_match('/^sub_id_([1-9]|[12][0-9]|30)$/', $dim)) {
            return orbitraParamJsonSql($pdo, $dim, 'cl.parameters_json');
        }
        if (preg_match('/^param_([A-Za-z0-9_-]{1,64})$/', $dim, $m)) {
            return orbitraParamJsonSql($pdo, $m[1], 'cl.parameters_json');
        }
        return null;
    }

    /** id => display name for the dimensions that store ids. */
    function orbitraInsightNames(PDO $pdo, string $dim, array $ids): array
    {
        $tables = ['campaign_id' => 'campaigns', 'offer_id' => 'offers', 'landing_id' => 'landings',
            'stream_id' => 'streams', 'source_id' => 'traffic_sources'];
        $ids = array_values(array_unique(array_map('strval', $ids)));
        if (!$ids) {
            return [];
        }
        $names = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $queries = [];
            if (isset($tables[$dim])) {
                $queries[] = "SELECT id, name FROM {$tables[$dim]} WHERE id IN ($in)";
            } elseif ($dim === 'creative') {
                // The library's file name wins over the platform's ad name.
                $queries[] = "SELECT external_id, name FROM ad_entities WHERE level = 'ad' AND external_id IN ($in)";
                $queries[] = "SELECT cu.ad_id, ma.orig_name FROM creative_usages cu
                              JOIN media_assets ma ON ma.id = cu.asset_id WHERE cu.ad_id IN ($in)";
            }
            foreach ($queries as $sql) {
                try {
                    $st = $pdo->prepare($sql);
                    $st->execute($chunk);
                    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $name]) {
                        if (trim((string) $name) !== '') {
                            $names[(string) $id] = (string) $name;
                        }
                    }
                } catch (\Throwable $e) {
                    // Table not there yet on this install: ids stay ids.
                }
            }
        }
        return $names;
    }

    /**
     * Per-click revenue without rejected and trash conversions.
     *
     * $asOf (UTC, optional) here and below: only what was known at that moment.
     * Conversions arrive hours or days after the click, so the previous period
     * has had longer to collect them; comparing it with the current one as is
     * would make every recent period look worse.
     */
    function orbitraInsightNetRevenueSql(PDO $pdo, ?string $asOf = null): string
    {
        $value = getConversionsValueColumn($pdo);
        if ($value === null) {
            return '0';
        }
        $bad = orbitraConversionStatusMatchSql('icv.status', 'rejected') . ' OR ' . orbitraConversionStatusMatchSql('icv.status', 'trash');
        return "(SELECT COALESCE(SUM(icv.$value), 0) FROM conversions icv WHERE icv.click_id = cl.id AND NOT ($bad)"
            . ($asOf !== null ? " AND icv.created_at < '$asOf'" : '') . ')';
    }

    /** 1 when the click has an approved sale or a deposit. */
    function orbitraInsightSaleSql(?string $asOf = null): string
    {
        $good = orbitraConversionStatusMatchSql('isv.status', 'sale') . ' OR ' . orbitraConversionStatusMatchSql('isv.status', 'deposit');
        return "EXISTS (SELECT 1 FROM conversions isv WHERE isv.click_id = cl.id AND ($good)"
            . ($asOf !== null ? " AND COALESCE(isv.updated_at, isv.created_at) < '$asOf'" : '') . ')';
    }

    /** Condition: the click has converted (by $asOf). */
    function orbitraInsightConvertedSql(?string $asOf = null): string
    {
        return $asOf === null ? 'COALESCE(cl.is_conversion, 0) = 1'
            : "(COALESCE(cl.is_conversion, 0) = 1 AND COALESCE((SELECT MIN(acv.created_at) FROM conversions acv WHERE acv.click_id = cl.id), '') < '$asOf')";
    }

    // ---- statistics --------------------------------------------------------

    /** Poisson P(X <= k | mean). */
    function orbitraPoissonCdf(int $k, float $mean): float
    {
        if ($k < 0) {
            return 0.0;
        }
        if ($mean <= 0) {
            return 1.0;
        }
        if ($mean > 500) {
            // Normal approximation with a continuity correction.
            return orbitraNormalCdf(($k + 0.5 - $mean) / sqrt($mean));
        }
        $term = exp(-$mean);
        $sum = $term;
        for ($i = 1; $i <= $k; $i++) {
            $term *= $mean / $i;
            $sum += $term;
        }
        return min(1.0, $sum);
    }

    /** Standard normal CDF (Abramowitz–Stegun 26.2.17, error < 1e-7). */
    function orbitraNormalCdf(float $z): float
    {
        $t = 1 / (1 + 0.2316419 * abs($z));
        $d = 0.3989422804014327 * exp(-$z * $z / 2);
        $p = $d * $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));
        return $z >= 0 ? 1 - $p : $p;
    }

    /** Two-sided p-value for the difference of two conversion rates. */
    function orbitraTwoProportionP(int $k1, int $n1, int $k2, int $n2): float
    {
        if ($n1 <= 0 || $n2 <= 0) {
            return 1.0;
        }
        $pool = ($k1 + $k2) / ($n1 + $n2);
        $se = sqrt($pool * (1 - $pool) * (1 / $n1 + 1 / $n2));
        if ($se <= 0) {
            return 1.0;
        }
        return 2 * (1 - orbitraNormalCdf(abs($k1 / $n1 - $k2 / $n2) / $se));
    }

    /** Wilson 95% interval of a rate, in percent. */
    function orbitraWilson(int $k, int $n): array
    {
        if ($n <= 0) {
            return [0.0, 0.0];
        }
        $z = 1.96;
        $p = $k / $n;
        $den = 1 + $z * $z / $n;
        $mid = ($p + $z * $z / (2 * $n)) / $den;
        $half = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $den;
        return [round(max(0, $mid - $half) * 100, 2), round(min(1, $mid + $half) * 100, 2)];
    }

    // ---- shared context ----------------------------------------------------

    /** Clicks WHERE for one local date range (and clicks before $asOf): [sql, params]. */
    function orbitraInsightWhere(array $ctx, string $from, string $to, ?string $asOf = null): array
    {
        [$fromUtc] = orbitraLocalDayBoundsUtc($from, $ctx['tz']);
        [, $toUtc] = orbitraLocalDayBoundsUtc($to, $ctx['tz']);
        if ($asOf !== null && strcmp($asOf, $toUtc) < 0) {
            $toUtc = $asOf;
        }
        return [
            implode(' AND ', array_merge(['cl.created_at >= ? AND cl.created_at < ?'], $ctx['clauses'])),
            array_merge([$fromUtc, $toUtc], $ctx['params']),
        ];
    }

    /**
     * The recent-hours rollup for one range of a report, or null: read the clicks.
     * The bounds are those of orbitraInsightWhere(). See orbitraHotPlan().
     */
    function orbitraInsightPlan(PDO $pdo, array $ctx, array $fields, string $from, string $to, ?string $asOf = null, bool $anyFields = false): ?array
    {
        [, $bounds] = orbitraInsightWhere($ctx, $from, $to, $asOf);
        return orbitraHotPlan($pdo, 'cl', array_merge($ctx['fields'], $fields), $bounds[0], $bounds[1], $ctx['tz'], false, $anyFields);
    }

    function orbitraInsightAddDays(string $day, int $n): string
    {
        return gmdate('Y-m-d', strtotime($day . ' 00:00:00 UTC') + $n * 86400);
    }

    function orbitraInsightDaysBetween(string $from, string $to): int
    {
        return (int) round((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400);
    }

    /** Whole-period sums per value of one dimension. */
    function orbitraInsightGroupRows(PDO $pdo, array $ctx, string $dim, string $from, string $to, int $limit = 500, ?string $asOf = null): array
    {
        $expr = orbitraInsightDimensionSql($pdo, $dim);
        [$where, $params] = orbitraInsightWhere($ctx, $from, $to, $asOf);
        $net = orbitraInsightNetRevenueSql($pdo, $asOf);
        $sale = orbitraInsightSaleSql($asOf);
        $conv = orbitraInsightConvertedSql($asOf);
        $hot = orbitraInsightPlan($pdo, $ctx, [$expr], $from, $to, $asOf, true);
        if ($hot !== null) {
            $st = $pdo->prepare('SELECT dim, SUM(clicks) AS clicks, SUM(conversions) AS conversions, SUM(sales) AS sales,
                       SUM(cost) AS cost, SUM(revenue) AS revenue, SUM(paid) AS paid FROM ('
                . orbitraHotHalves($hot, "$expr AS dim, ", [
                    ['clicks', 'COUNT(cl.id)', 'SUM(clicks)'],
                    ['conversions', "COALESCE(SUM(CASE WHEN $conv THEN 1 ELSE 0 END), 0)", '0'],
                    ['sales', "COALESCE(SUM(CASE WHEN cl.is_conversion = 1 THEN $sale ELSE 0 END), 0)", '0'],
                    ['cost', 'COALESCE(SUM(cl.cost), 0)', 'SUM(cost)'],
                    ['revenue', "COALESCE(SUM(CASE WHEN cl.is_conversion = 1 THEN $net ELSE 0 END), 0)", '0'],
                    ['paid', "COALESCE(SUM(CASE WHEN cl.is_conversion = 1 AND $net > 0 THEN 1 ELSE 0 END), 0)", '0'],
                ], '', "WHERE $where", 'GROUP BY dim')
                . ') GROUP BY dim ORDER BY cost DESC, clicks DESC LIMIT ' . (int) $limit);
            $st->execute(array_merge($params, $params, $params));
        } else {
        // MATERIALIZED keeps SQLite from evaluating the per-click lookups once
        // per outer reference.
        $st = $pdo->prepare("
            WITH x AS MATERIALIZED (
                SELECT $expr AS dim, CASE WHEN $conv THEN 1 ELSE 0 END AS conv, COALESCE(cl.cost, 0) AS cost,
                       CASE WHEN cl.is_conversion = 1 THEN $net ELSE 0 END AS net,
                       CASE WHEN cl.is_conversion = 1 THEN $sale ELSE 0 END AS sale
                FROM clicks cl WHERE $where
            )
            SELECT dim, COUNT(*) AS clicks, SUM(conv) AS conversions, SUM(sale) AS sales,
                   SUM(cost) AS cost, SUM(net) AS revenue, SUM(CASE WHEN net > 0 THEN 1 ELSE 0 END) AS paid
            FROM x GROUP BY dim ORDER BY cost DESC, clicks DESC LIMIT " . (int) $limit);
        $st->execute($params);
        }
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id' => $r['dim'] === null ? null : (string) $r['dim'],
                'clicks' => (int) $r['clicks'], 'conversions' => (int) $r['conversions'], 'sales' => (int) $r['sales'],
                'cost' => (float) $r['cost'], 'revenue' => (float) $r['revenue'], 'paid' => (int) $r['paid'],
            ];
        }
        return $rows;
    }

    function orbitraInsightRate(float $a, float $b, int $digits = 2): ?float
    {
        return $b > 0 ? round($a / $b * 100, $digits) : null;
    }

    function orbitraInsightRoi(float $revenue, float $cost): ?float
    {
        return $cost > 0 ? round(($revenue - $cost) / $cost * 100, 2) : null;
    }

    // ---- reports -----------------------------------------------------------

    function orbitraInsightHeatmap(PDO $pdo, array $ctx): array
    {
        [$where, $params] = orbitraInsightWhere($ctx, $ctx['from'], $ctx['to']);
        $net = orbitraInsightNetRevenueSql($pdo);
        $tz = $ctx['tz'];
        $keys = "CAST(strftime('%w', cl.created_at, '$tz') AS INTEGER) AS wd, CAST(strftime('%H', cl.created_at, '$tz') AS INTEGER) AS h, ";
        $columns = [
            ['clicks', 'COUNT(cl.id)', 'SUM(clicks)'],
            ['conversions', 'SUM(COALESCE(cl.is_conversion, 0))', '0'],
            ['cost', 'SUM(COALESCE(cl.cost, 0))', 'SUM(cost)'],
            ['revenue', "SUM(CASE WHEN cl.is_conversion = 1 THEN $net ELSE 0 END)", '0'],
        ];
        $hot = orbitraInsightPlan($pdo, $ctx, ['cl.created_at'], $ctx['from'], $ctx['to'], null, true);
        $source = $hot !== null
            ? orbitraHotHalves($hot, $keys, $columns, '', "WHERE $where", 'GROUP BY wd, h')
            : "SELECT $keys" . implode(', ', array_map(static fn($c) => "{$c[1]} AS {$c[0]}", $columns)) . " FROM clicks cl WHERE $where GROUP BY wd, h";
        $st = $pdo->prepare("SELECT wd, h, SUM(clicks) AS clicks, SUM(conversions) AS conversions, SUM(cost) AS cost, SUM(revenue) AS revenue
            FROM ($source) GROUP BY wd, h");
        $st->execute($hot !== null ? array_merge($params, $params, $params) : $params);
        $cells = [];
        $total = ['clicks' => 0, 'conversions' => 0, 'cost' => 0.0, 'revenue' => 0.0];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cell = [
                'weekday' => (int) $r['wd'], 'hour' => (int) $r['h'],
                'clicks' => (int) $r['clicks'], 'conversions' => (int) $r['conversions'],
                'cost' => round((float) $r['cost'], 2), 'revenue' => round((float) $r['revenue'], 2),
                'profit' => round((float) $r['revenue'] - (float) $r['cost'], 2),
                'cr' => orbitraInsightRate((float) $r['conversions'], (float) $r['clicks']),
                'roi' => orbitraInsightRoi((float) $r['revenue'], (float) $r['cost']),
            ];
            foreach ($total as $k => $_) {
                $total[$k] += (float) $r[$k];
            }
            $cells[] = $cell;
        }

        // Hours of the day (all weekdays together) that convert better or worse
        // than the rest of the day beyond chance. 24 comparisons at once, hence
        // the stricter threshold.
        $hours = array_fill(0, 24, ['clicks' => 0, 'conversions' => 0]);
        foreach ($cells as $c) {
            $hours[$c['hour']]['clicks'] += $c['clicks'];
            $hours[$c['hour']]['conversions'] += $c['conversions'];
        }
        $best = [];
        $worst = [];
        foreach ($hours as $h => $v) {
            $restN = (int) $total['clicks'] - $v['clicks'];
            $restK = (int) $total['conversions'] - $v['conversions'];
            if ($v['clicks'] < 30 || $restN < 30 || orbitraTwoProportionP($v['conversions'], $v['clicks'], $restK, $restN) > 0.05 / 24) {
                continue;
            }
            $row = ['hour' => $h, 'clicks' => $v['clicks'], 'cr' => orbitraInsightRate($v['conversions'], $v['clicks'])];
            if ($v['conversions'] / $v['clicks'] > $restK / $restN) {
                $best[] = $row;
            } else {
                $worst[] = $row;
            }
        }
        // How many times each weekday occurs: a range with two Mondays and one
        // Sunday must not read as "Monday is twice as strong".
        $days = array_fill(0, 7, 0);
        $last = min($ctx['to'], $ctx['today']);
        for ($d = $ctx['from'], $i = 0; strcmp($d, $last) <= 0 && $i < 800; $d = orbitraInsightAddDays($d, 1), $i++) {
            $days[(int) gmdate('w', strtotime($d . ' UTC'))]++;
        }
        // Hours of today that are still ahead have not happened yet.
        $hourNow = (int) gmdate('G', time() + orbitraTzOffsetSeconds($tz));
        $todayWd = $last === $ctx['today'] ? (int) gmdate('w', strtotime($last . ' UTC')) : -1;
        foreach ($cells as &$cell) {
            $cell['times'] = max(1, $days[$cell['weekday']] - ($cell['weekday'] === $todayWd && $cell['hour'] > $hourNow ? 1 : 0));
        }
        unset($cell);
        return [
            'cells' => $cells,
            'weekday_days' => $days,
            'totals' => ['clicks' => (int) $total['clicks'], 'conversions' => (int) $total['conversions'],
                'cost' => round($total['cost'], 2), 'revenue' => round($total['revenue'], 2),
                'cr' => orbitraInsightRate($total['conversions'], $total['clicks'])],
            'best_hours' => $best,
            'worst_hours' => $worst,
            'enough_data' => $total['conversions'] >= 50,
        ];
    }

    function orbitraInsightFunnel(PDO $pdo, array $ctx): array
    {
        $load = static function (string $from, string $to, ?string $asOf = null) use ($pdo, $ctx): array {
            [$where, $params] = orbitraInsightWhere($ctx, $from, $to, $asOf);
            $sale = orbitraInsightSaleSql($asOf);
            $conv = orbitraInsightConvertedSql($asOf);
            $lp = '(cl.landing_id IS NOT NULL AND cl.landing_id > 0)';
            // Reached the offer: left the landing through the offer link, or
            // was sent straight to an offer. A click that converted on the
            // landing's own form went at least as far, so it counts too —
            // otherwise the next step could be larger than this one.
            $offer = "(($lp AND cl.offer_at IS NOT NULL) OR (NOT COALESCE($lp, 0) AND (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1)) OR $conv)";
            // Already counted by the rollup; a converted click adds itself otherwise.
            $reached = "COALESCE(($lp AND cl.offer_at IS NOT NULL) OR (NOT COALESCE($lp, 0) AND (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1)), 0)";
            $columns = [
                ['clicks', 'COUNT(cl.id)', 'SUM(clicks)'],
                ['landing_views', "SUM(CASE WHEN $lp THEN 1 ELSE 0 END)", 'SUM(prelander_clicks)'],
                ['landing_passed', "SUM(CASE WHEN $lp AND $offer THEN 1 ELSE 0 END)", 'SUM(lp_clicks)', "SUM(CASE WHEN $lp AND NOT $reached AND $conv THEN 1 ELSE 0 END)"],
                ['offer', "SUM(CASE WHEN $offer THEN 1 ELSE 0 END)", 'SUM(lp_clicks) + SUM(straight_offers)', "SUM(CASE WHEN NOT $reached AND $conv THEN 1 ELSE 0 END)"],
                ['conversion', "SUM(CASE WHEN $conv THEN 1 ELSE 0 END)", '0'],
                ['sale', "SUM(CASE WHEN $conv AND $sale THEN 1 ELSE 0 END)", '0'],
            ];
            $hot = orbitraInsightPlan($pdo, $ctx, [], $from, $to, $asOf);
            $source = $hot !== null
                ? orbitraHotHalves($hot, '', $columns, '', "WHERE $where", '')
                : 'SELECT ' . implode(', ', array_map(static fn($c) => "{$c[1]} AS {$c[0]}", $columns)) . " FROM clicks cl WHERE $where";
            $st = $pdo->prepare('SELECT ' . implode(', ', array_map(static fn($c) => "SUM({$c[0]}) AS {$c[0]}", $columns)) . " FROM ($source)");
            $st->execute($hot !== null ? array_merge($params, $params, $params) : $params);
            return array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);
        };
        $cur = $load($ctx['from'], $ctx['to']);
        $prev = $load($ctx['prev_from'], $ctx['prev_to'], $ctx['prev_as_of']);

        $keys = ['clicks', 'offer', 'conversion', 'sale'];
        $steps = [];
        $worse = null;
        foreach ($keys as $i => $key) {
            $step = ['key' => $key, 'count' => $cur[$key], 'prev_count' => $prev[$key],
                'of_all' => orbitraInsightRate($cur[$key], $cur['clicks']), 'rate' => null, 'prev_rate' => null,
                'change' => null];
            if ($i > 0) {
                $before = $keys[$i - 1];
                $step['rate'] = orbitraInsightRate($cur[$key], $cur[$before]);
                $step['prev_rate'] = orbitraInsightRate($prev[$key], $prev[$before]);
                $p = orbitraTwoProportionP($cur[$key], $cur[$before], $prev[$key], $prev[$before]);
                // "worse"/"better" only when the move is larger than chance.
                if ($step['rate'] !== null && $step['prev_rate'] !== null) {
                    // Raw shares: rounded, two tiny rates look equal.
                    $now = $cur[$key] / $cur[$before];
                    $was = $prev[$key] / $prev[$before];
                    $step['change'] = $p < 0.05 ? ($now < $was ? 'worse' : 'better') : 'same';
                    if ($step['change'] === 'worse') {
                        $drop = 1 - $now / $was;
                        if ($worse === null || $drop > $worse['drop']) {
                            $worse = ['key' => $key, 'drop' => round($drop, 4)];
                        }
                    }
                }
            }
            $steps[] = $step;
        }
        return [
            'steps' => $steps,
            'landing' => [
                'views' => $cur['landing_views'], 'passed' => $cur['landing_passed'],
                'rate' => orbitraInsightRate($cur['landing_passed'], $cur['landing_views']),
                'prev_rate' => orbitraInsightRate($prev['landing_passed'], $prev['landing_views']),
            ],
            'worst_drop' => $worse ? ['key' => $worse['key'], 'drop_pct' => round($worse['drop'] * 100, 1)] : null,
            'prev_from' => $ctx['prev_from'], 'prev_to' => $ctx['prev_to'],
        ];
    }

    /**
     * Stop / scale / wait for every value of one dimension.
     *
     * Break-even needs cost ÷ (average payout) paid conversions. How likely is
     * the count we actually saw if the group merely broke even? Under 5% on the
     * low side → stop, under 5% on the high side → scale, else wait. With no
     * paid conversions at all this is the familiar "spent three payouts and
     * nothing came" rule (e^-3 ≈ 5%).
     */
    function orbitraInsightAdvice(PDO $pdo, array $ctx): array
    {
        $dim = $ctx['dimension'];
        $rows = orbitraInsightGroupRows($pdo, $ctx, $dim, $ctx['from'], $ctx['to']);
        $sumRevenue = array_sum(array_column($rows, 'revenue'));
        $sumPaid = array_sum(array_column($rows, 'paid'));
        $payout = $sumPaid > 0 ? $sumRevenue / $sumPaid : null;
        $names = orbitraInsightNames($pdo, $dim, array_filter(array_column($rows, 'id'), static fn($v) => $v !== null));

        $out = [];
        $counts = ['stop' => 0, 'scale' => 0, 'wait' => 0];
        $loss = 0.0;
        foreach ($rows as $r) {
            if ($r['cost'] <= 0 || $r['id'] === null) {
                continue; // nothing spent, or traffic without this value: nothing to switch off
            }
            // The group's own payout once it has some sales, else the average.
            // One or two large payouts are the group's own too: an average of
            // cheap leads must not call a profitable deposit a loss.
            $own = $r['paid'] > 0 ? $r['revenue'] / $r['paid'] : $payout;
            if ($r['paid'] < 3) {
                $own = max($own ?? 0.0, $payout ?? 0.0);
            }
            $profit = $r['revenue'] - $r['cost'];
            $need = $own !== null && $own > 0 ? $r['cost'] / $own : null;
            $verdict = 'wait';
            $reason = 'little_data';
            if ($need === null) {
                $reason = 'no_payouts';
            } elseif ($profit < 0 && orbitraPoissonCdf($r['paid'], $need) < 0.05) {
                $verdict = 'stop';
                $reason = $r['paid'] === 0 ? 'spend_no_sales' : 'loses_money';
            } elseif ($r['paid'] >= 5 && 1 - orbitraPoissonCdf($r['paid'] - 1, $need) < 0.05) {
                $verdict = 'scale';
                $reason = 'earns_money';
            } elseif ($need >= 20) {
                $reason = 'near_break_even';
            }
            if ($verdict === 'stop') {
                $loss += -$profit;
            }
            $counts[$verdict]++;
            $out[] = [
                'id' => $r['id'], 'name' => $names[$r['id']] ?? $r['id'],
                'verdict' => $verdict, 'reason' => $reason,
                'clicks' => $r['clicks'], 'conversions' => $r['conversions'], 'paid_conversions' => $r['paid'],
                'break_even_conversions' => $need !== null ? round($need, 1) : null,
                'cost' => round($r['cost'], 2), 'revenue' => round($r['revenue'], 2), 'profit' => round($profit, 2),
                'roi' => orbitraInsightRoi($r['revenue'], $r['cost']),
            ];
        }
        $order = ['stop' => 0, 'scale' => 1, 'wait' => 2];
        usort($out, static fn($a, $b) => [$order[$a['verdict']], -abs($a['profit'])] <=> [$order[$b['verdict']], -abs($b['profit'])]);
        return [
            'dimension' => $dim, 'rows' => array_slice($out, 0, 200), 'counts' => $counts,
            'wasted_cost' => round(max(0.0, $loss), 2),
            'has_cost' => $out !== [],
            // Recent spend whose conversions are still on their way looks like a loss.
            'conversions_arrive_minutes' => ($ctx['delay'] ?? orbitraInsightDelay($pdo, $ctx))['minutes']['p80'],
        ];
    }

    function orbitraInsightSignificance(PDO $pdo, array $ctx): array
    {
        $dim = $ctx['dimension'];
        $goal = $ctx['goal'] === 'sale' ? 'sales' : 'conversions';
        $rows = array_values(array_filter(
            orbitraInsightGroupRows($pdo, $ctx, $dim, $ctx['from'], $ctx['to'], 1000),
            static fn($r) => $r['id'] !== null
        ));
        usort($rows, static fn($a, $b) => $b['clicks'] <=> $a['clicks']);
        $rows = array_slice($rows, 0, 12);
        $names = orbitraInsightNames($pdo, $dim, array_column($rows, 'id'));

        // The leader is picked among variants with a minimum of traffic: one
        // conversion from three clicks is not a 33% conversion rate.
        $leader = null;
        foreach ($rows as $i => $r) {
            if ($r['clicks'] >= 30 && $r[$goal] > 0
                && ($leader === null || $r[$goal] / $r['clicks'] > $rows[$leader][$goal] / $rows[$leader]['clicks'])) {
                $leader = $i;
            }
        }
        $rivals = max(1, count($rows) - 1);
        $out = [];
        $allBeaten = $leader !== null && count($rows) > 1;
        $needMore = null;
        foreach ($rows as $i => $r) {
            [$low, $high] = orbitraWilson($r[$goal], $r['clicks']);
            $row = [
                'id' => $r['id'], 'name' => $names[$r['id']] ?? $r['id'],
                'clicks' => $r['clicks'], 'conversions' => $r[$goal],
                'cr' => orbitraInsightRate($r[$goal], $r['clicks']), 'cr_low' => $low, 'cr_high' => $high,
                'epc' => $r['clicks'] > 0 ? round($r['revenue'] / $r['clicks'], 4) : null,
                'verdict' => 'little_data', 'confidence' => null, 'clicks_needed' => null,
            ];
            if ($i === $leader) {
                $row['verdict'] = 'leader';
            } elseif ($leader !== null) {
                $l = $rows[$leader];
                $p = orbitraTwoProportionP($l[$goal], $l['clicks'], $r[$goal], $r['clicks']);
                // The normal test needs a handful of expected conversions on each side.
                $pool = ($l[$goal] + $r[$goal]) / max(1, $l['clicks'] + $r['clicks']);
                $testable = $pool * min($l['clicks'], $r['clicks']) >= 5;
                // The leader is chosen among variants with enough clicks, so a
                // fresh one may convert better: that is not "worse".
                $behind = $r['clicks'] === 0 || $r[$goal] / $r['clicks'] < $l[$goal] / $l['clicks'];
                $row['confidence'] = $testable && $behind ? round((1 - $p) * 100, 1) : null;
                if ($testable && $behind && $p < 0.05 / $rivals) {
                    $row['verdict'] = 'worse';
                } else {
                    $allBeaten = false;
                    $row['verdict'] = $testable && $r['clicks'] >= 30 ? 'unclear' : 'little_data';
                    // Clicks per variant to tell these two rates apart (95% / 80%).
                    $p1 = $l[$goal] / $l['clicks'];
                    $p2 = $r['clicks'] > 0 ? $r[$goal] / $r['clicks'] : 0;
                    if (abs($p1 - $p2) > 0.00001) {
                        $n = 7.85 * ($p1 * (1 - $p1) + $p2 * (1 - $p2)) / (($p1 - $p2) ** 2);
                        $row['clicks_needed'] = (int) min(10000000, max($n, 30));
                        $needMore = max($needMore ?? 0, max(0, $row['clicks_needed'] - min($l['clicks'], $r['clicks'])));
                    }
                }
            }
            $out[] = $row;
        }
        usort($out, static fn($a, $b) => ($b['verdict'] === 'leader') <=> ($a['verdict'] === 'leader') ?: ($b['cr'] <=> $a['cr']));

        $epcLeader = null;
        foreach ($out as $r) {
            if ($r['clicks'] >= 30 && $r['epc'] > 0 && ($epcLeader === null || $r['epc'] > $epcLeader['epc'])) {
                $epcLeader = $r;
            }
        }
        $verdict = count($rows) < 2 ? 'one_variant' : ($leader === null ? 'little_data' : ($allBeaten ? 'winner' : 'unclear'));
        return [
            'dimension' => $dim, 'goal' => $ctx['goal'], 'verdict' => $verdict, 'rows' => $out,
            'more_clicks_needed' => $verdict === 'unclear' ? $needMore : null,
            // The best converter is not always the best earner.
            'epc_leader' => $ctx['finance'] && $epcLeader !== null && $leader !== null && $epcLeader['id'] !== $rows[$leader]['id'] ? $epcLeader['name'] : null,
        ];
    }

    function orbitraInsightFatigue(PDO $pdo, array $ctx): array
    {
        $dim = $ctx['dimension'] === 'creative' || str_starts_with($ctx['dimension'], 'param_') || str_starts_with($ctx['dimension'], 'sub_id_')
            ? $ctx['dimension'] : 'creative';
        $index = static function (array $rows): array {
            $by = [];
            foreach ($rows as $r) {
                if ($r['id'] !== null) {
                    $by[$r['id']] = $r;
                }
            }
            return $by;
        };
        $cur = $index(orbitraInsightGroupRows($pdo, $ctx, $dim, $ctx['from'], $ctx['to']));
        $prev = $index(orbitraInsightGroupRows($pdo, $ctx, $dim, $ctx['prev_from'], $ctx['prev_to'], 500, $ctx['prev_as_of']));
        $names = orbitraInsightNames($pdo, $dim, array_keys($cur));

        // Impressions and clicks as the ad network counts them, by ad id.
        $ctr = [];
        if ($dim === 'creative' && $cur) {
            try {
                foreach (array_chunk(array_map('strval', array_keys($cur)), 400) as $chunk) {
                    $in = implode(',', array_fill(0, count($chunk), '?'));
                    $st = $pdo->prepare("
                        SELECT ad_id,
                               SUM(CASE WHEN click_date >= ? THEN impressions ELSE 0 END) AS i2,
                               SUM(CASE WHEN click_date >= ? THEN platform_clicks ELSE 0 END) AS c2,
                               SUM(CASE WHEN click_date < ? THEN impressions ELSE 0 END) AS i1,
                               SUM(CASE WHEN click_date < ? THEN platform_clicks ELSE 0 END) AS c1
                        FROM cost_records WHERE click_date >= ? AND click_date <= ? AND ad_id IN ($in) GROUP BY ad_id");
                    $f = $ctx['from'];
                    $st->execute(array_merge([$f, $f, $f, $f, $ctx['prev_from'], $ctx['to']], $chunk));
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $ctr[(string) $r['ad_id']] = array_map('intval', $r);
                    }
                }
            } catch (\Throwable $e) {
                // No platform counters on this install: judged by CR alone.
            }
        }

        $out = [];
        $counts = ['tired' => 0, 'watch' => 0, 'ok' => 0, 'little_data' => 0];
        foreach ($cur as $id => $c) {
            $id = (string) $id;
            $p = $prev[$id] ?? null;
            $row = [
                'id' => $id, 'name' => $names[$id] ?? $id,
                'clicks' => $c['clicks'], 'prev_clicks' => $p['clicks'] ?? 0,
                'cr' => orbitraInsightRate($c['conversions'], $c['clicks']),
                'prev_cr' => $p ? orbitraInsightRate($p['conversions'], $p['clicks']) : null,
                'ctr' => null, 'prev_ctr' => null,
                'cost' => round($c['cost'], 2), 'revenue' => round($c['revenue'], 2),
                'roi' => orbitraInsightRoi($c['revenue'], $c['cost']),
                'prev_roi' => $p ? orbitraInsightRoi($p['revenue'], $p['cost']) : null,
                'verdict' => 'little_data', 'reasons' => [],
            ];
            $judged = false;
            $drops = [];
            $x = $ctr[$id] ?? null;
            if ($x && $x['i1'] >= 1000 && $x['i2'] >= 1000 && $x['c1'] > 0) {
                $judged = true;
                $row['ctr'] = orbitraInsightRate($x['c2'], $x['i2']);
                $row['prev_ctr'] = orbitraInsightRate($x['c1'], $x['i1']);
                $drops['ctr'] = [1 - ($x['c2'] / $x['i2']) / ($x['c1'] / $x['i1']), orbitraTwoProportionP($x['c2'], $x['i2'], $x['c1'], $x['i1'])];
            }
            if ($p && $c['clicks'] >= 100 && $p['clicks'] >= 100 && $p['conversions'] >= 5) {
                $judged = true;
                $drops['cr'] = [1 - ($c['conversions'] / $c['clicks']) / ($p['conversions'] / $p['clicks']),
                    orbitraTwoProportionP($c['conversions'], $c['clicks'], $p['conversions'], $p['clicks'])];
            }
            if ($judged) {
                $row['verdict'] = 'ok';
                foreach ($drops as $key => [$drop, $pv]) {
                    if ($drop >= 0.3 && $pv < 0.05) {
                        $row['verdict'] = 'tired';
                        $row['reasons'][] = $key;
                    } elseif (($drop >= 0.15 && $pv < 0.05) || $drop >= 0.3) {
                        if ($row['verdict'] === 'ok') {
                            $row['verdict'] = 'watch';
                        }
                        $row['reasons'][] = $key;
                    }
                }
            }
            $counts[$row['verdict']]++;
            $out[] = $row;
        }
        $order = ['tired' => 0, 'watch' => 1, 'ok' => 2, 'little_data' => 3];
        // By spend, unless the viewer may not know it.
        $weight = static fn(array $r) => $ctx['finance'] ? $r['cost'] : 0;
        usort($out, static fn($a, $b) => [$order[$a['verdict']], -$weight($a), -$a['clicks']] <=> [$order[$b['verdict']], -$weight($b), -$b['clicks']]);
        return ['dimension' => $dim, 'rows' => array_slice($out, 0, 200), 'counts' => $counts,
            'prev_from' => $ctx['prev_from'], 'prev_to' => $ctx['prev_to']];
    }

    /**
     * The grouping that says most about free traffic here: pages when the site
     * script reports them, else the tags on the links, else the links themselves.
     */
    function orbitraInsightOrganicDimension(PDO $pdo, array $ctx): string
    {
        [$where, $params] = orbitraInsightWhere($ctx, $ctx['from'], $ctx['to']);
        $page = orbitraInsightDimensionSql($pdo, 'entry_page');
        $tag = orbitraInsightDimensionSql($pdo, 'param_utm_source');
        $st = $pdo->prepare("SELECT COUNT(*), COUNT($page), COUNT($tag) FROM clicks cl WHERE $where");
        $st->execute($params);
        [$all, $pages, $tags] = array_map('intval', $st->fetch(PDO::FETCH_NUM) ?: [0, 0, 0]);
        return $pages > 0 && $pages >= $all * 0.2 && $pages >= $tags ? 'entry_page'
            : ($tags > 0 && $tags >= $all * 0.2 ? 'param_utm_source' : 'campaign_id');
    }

    /** Condition: the click is only the next page of a visit already counted. */
    function orbitraInsightInternalSql(PDO $pdo, string $table = 'cl'): string
    {
        orbitraRegisterReferrerSql($pdo);
        return 'orbitra_internal_move(' . orbitraReferrerSql($table) . ", CASE WHEN json_valid($table.parameters_json) THEN json_extract($table.parameters_json, '\$.page_url') END) = 1";
    }

    /**
     * Conversions that happened on a later page of a visit, each with the click
     * the visit began with: the same visitor's latest entry within a day before.
     *
     * One pass over the period: the candidates are the clicks of the visitors
     * who converted, not every click of the day for every conversion.
     *
     * @return array<array{0: ?string, 1: float}> [entry click id or null, revenue]
     */
    function orbitraInsightMovedConversions(PDO $pdo, array $ctx, string $from, string $to, ?string $asOf = null): array
    {
        [$where, $params] = orbitraInsightWhere($ctx, $from, $to, $asOf);
        $net = orbitraInsightNetRevenueSql($pdo, $asOf);
        $conv = orbitraInsightConvertedSql($asOf);
        $internal = orbitraInsightInternalSql($pdo);
        $entryInternal = orbitraInsightInternalSql($pdo, 'e');
        $entrySafe = orbitraSafePagePredicate('e.');
        $st = $pdo->prepare("
            WITH moved AS MATERIALIZED (
                SELECT cl.id, cl.campaign_id, cl.ip, COALESCE(cl.user_agent, '') AS ua, cl.created_at, $net AS net
                FROM clicks cl WHERE $where AND $conv AND $internal
            ), entry AS MATERIALIZED (
                SELECT e.id, e.campaign_id, e.ip, COALESCE(e.user_agent, '') AS ua, e.created_at
                FROM clicks e
                WHERE e.created_at >= datetime(?, '-1 day') AND e.created_at < ?
                  AND e.ip IN (SELECT ip FROM moved) AND $entrySafe AND NOT ($entryInternal)
            )
            -- MAX() makes SQLite take entry.id from the row with the latest time.
            SELECT entry.id, MAX(entry.created_at), moved.net
            FROM moved LEFT JOIN entry ON entry.ip = moved.ip AND entry.campaign_id = moved.campaign_id AND entry.ua = moved.ua
                 AND entry.created_at <= moved.created_at AND entry.created_at >= datetime(moved.created_at, '-1 day')
            GROUP BY moved.id");
        $st->execute(array_merge($params, [$params[0], $params[1]]));
        return array_map(static fn($r) => [$r[0] === null ? null : (string) $r[0], (float) $r[2]], $st->fetchAll(PDO::FETCH_NUM));
    }

    /**
     * Visits per value of a dimension and per kind of source, in one pass over
     * the period. Moves between the site's own pages are not visits, but their
     * conversions ($moved) count for the visit they belong to.
     *
     * @return array{by: array, channels: array}
     */
    function orbitraInsightVisits(PDO $pdo, array $ctx, string $dim, string $from, string $to, ?string $asOf, array $moved): array
    {
        $expr = orbitraInsightDimensionSql($pdo, $dim);
        $channel = 'orbitra_channel(' . orbitraInsightDimensionSql($pdo, 'referrer_or_tag') . ')';
        [$where, $params] = orbitraInsightWhere($ctx, $from, $to, $asOf);
        $net = orbitraInsightNetRevenueSql($pdo, $asOf);
        $conv = orbitraInsightConvertedSql($asOf);
        $st = $pdo->prepare("
            WITH x AS MATERIALIZED (
                SELECT $expr AS dim, $channel AS channel, CASE WHEN $conv THEN 1 ELSE 0 END AS conv,
                       CASE WHEN cl.is_conversion = 1 THEN $net ELSE 0 END AS net
                FROM clicks cl WHERE $where AND NOT (" . orbitraInsightInternalSql($pdo) . ")
            )
            SELECT dim, channel, COUNT(*), SUM(conv), SUM(net) FROM x GROUP BY dim, channel");
        $st->execute($params);
        $out = ['by' => [], 'channels' => []];
        $add = static function (?string $id, string $channel, int $clicks, int $conversions, float $revenue) use (&$out): void {
            foreach (['by' => (string) $id, 'channels' => $channel] as $set => $key) {
                $out[$set][$key] ??= ['id' => $key === '' ? null : $key, 'clicks' => 0, 'conversions' => 0, 'revenue' => 0.0];
                $out[$set][$key]['clicks'] += $clicks;
                $out[$set][$key]['conversions'] += $conversions;
                $out[$set][$key]['revenue'] += $revenue;
            }
        };
        while ($r = $st->fetch(PDO::FETCH_NUM)) {
            $add($r[0] === null ? null : (string) $r[0], (string) $r[1], (int) $r[2], (int) $r[3], (float) $r[4]);
        }
        $values = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_column($moved, 0), 'is_string'))), 500) as $chunk) {
            $st = $pdo->prepare("SELECT cl.id, $expr, $channel FROM clicks cl WHERE cl.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) {
                $values[$r[0]] = [$r[1] === null ? null : (string) $r[1], (string) $r[2]];
            }
        }
        foreach ($moved as [$entryId, $revenue]) {
            [$id, $channel] = $values[$entryId ?? ''] ?? [null, 'direct'];
            $add($id, $channel, 0, 1, $revenue);
        }
        return $out;
    }

    /** Free traffic: volume against the previous period, by page, referrer, link tag… */
    function orbitraInsightOrganic(PDO $pdo, array $ctx): array
    {
        $change = static function (int $now, int $was): string {
            if ($now + $was < 20) {
                return 'little_data';
            }
            if ($was === 0) {
                return 'new';
            }
            // Visits scatter around their average by about the square root; a
            // move counts when it is beyond that and at least a fifth.
            $z = ($now - $was) / sqrt($now + $was);
            return abs($z) < 2.58 || abs($now - $was) < 0.2 * $was ? 'steady' : ($z > 0 ? 'grew' : 'fell');
        };
        $movedNow = orbitraInsightMovedConversions($pdo, $ctx, $ctx['from'], $ctx['to']);
        $movedWas = orbitraInsightMovedConversions($pdo, $ctx, $ctx['prev_from'], $ctx['prev_to'], $ctx['prev_as_of']);
        $dim = $ctx['dimension'];
        $visitsNow = orbitraInsightVisits($pdo, $ctx, $dim, $ctx['from'], $ctx['to'], null, $movedNow);
        $visitsWas = orbitraInsightVisits($pdo, $ctx, $dim, $ctx['prev_from'], $ctx['prev_to'], $ctx['prev_as_of'], $movedWas);
        $by = [];
        foreach (['now' => $visitsNow['by'], 'was' => $visitsWas['by']] as $when => $rows) {
            foreach ($rows as $id => $r) {
                $by[(string) $id][$when] = $r;
            }
        }
        $unknown = (int) ($by['']['now']['clicks'] ?? 0);
        unset($by['']);
        $names = orbitraInsightNames($pdo, $dim, array_keys($by));
        $rows = [];
        $counts = ['grew' => 0, 'fell' => 0, 'new' => 0, 'steady' => 0, 'little_data' => 0];
        foreach ($by as $id => $pair) {
            $n = $pair['now'] ?? ['clicks' => 0, 'conversions' => 0, 'revenue' => 0.0];
            $was = (int) ($pair['was']['clicks'] ?? 0);
            $verdict = $change($n['clicks'], $was);
            $counts[$verdict]++;
            $rows[] = [
                'id' => (string) $id, 'name' => $names[$id] ?? (string) $id, 'verdict' => $verdict,
                'clicks' => $n['clicks'], 'prev_clicks' => $was,
                'change_pct' => $was > 0 ? round(($n['clicks'] - $was) / $was * 100, 1) : null,
                'conversions' => $n['conversions'], 'prev_conversions' => (int) ($pair['was']['conversions'] ?? 0),
                'cr' => orbitraInsightRate($n['conversions'], $n['clicks']),
                'revenue' => round($n['revenue'], 2),
                'epc' => $n['clicks'] > 0 ? round($n['revenue'] / $n['clicks'], 4) : null,
            ];
        }
        $pick = static function (array $verdicts) use ($rows): array {
            $hit = array_values(array_filter($rows, static fn($r) => in_array($r['verdict'], $verdicts, true)));
            usort($hit, static fn($a, $b) => abs($b['clicks'] - $b['prev_clicks']) <=> abs($a['clicks'] - $a['prev_clicks']));
            return array_slice($hit, 0, 5);
        };
        $grew = $pick(['grew', 'new']);
        $fell = $pick(['fell']);
        // Pages that lost everything have no clicks now; keep them near the top
        // by the larger of the two periods.
        usort($rows, static fn($a, $b) => max($b['clicks'], $b['prev_clicks']) <=> max($a['clicks'], $a['prev_clicks']));

        $channels = [];
        foreach (['search', 'ai', 'social', 'email', 'site', 'tagged', 'direct'] as $key) {
            $channels[$key] = ['key' => $key, 'clicks' => 0, 'prev_clicks' => 0, 'conversions' => 0, 'revenue' => 0.0];
        }
        $totals = ['clicks' => 0, 'prev_clicks' => 0, 'conversions' => 0, 'prev_conversions' => 0, 'revenue' => 0.0];
        foreach ($channels as $key => &$c) {
            $n = $visitsNow['channels'][$key] ?? ['clicks' => 0, 'conversions' => 0, 'revenue' => 0.0];
            $w = $visitsWas['channels'][$key] ?? ['clicks' => 0, 'conversions' => 0];
            $c = ['key' => $key, 'clicks' => $n['clicks'], 'prev_clicks' => $w['clicks'], 'conversions' => $n['conversions'], 'revenue' => $n['revenue']];
            $totals['prev_conversions'] += $w['conversions'];
        }
        unset($c);
        foreach ($channels as &$c) {
            foreach (['clicks', 'prev_clicks', 'conversions', 'revenue'] as $k) {
                $totals[$k] += $c[$k];
            }
            $c['revenue'] = round($c['revenue'], 2);
            $c['verdict'] = $change($c['clicks'], $c['prev_clicks']);
        }
        unset($c);
        foreach ($channels as &$c) {
            $c['share'] = orbitraInsightRate($c['clicks'], $totals['clicks'], 1);
        }
        unset($c);
        $totals['revenue'] = round($totals['revenue'], 2);
        $totals['verdict'] = $change($totals['clicks'], $totals['prev_clicks']);
        return ['dimension' => $dim, 'totals' => $totals, 'channels' => array_values($channels),
            'rows' => array_slice($rows, 0, 200), 'counts' => $counts, 'grew' => $grew, 'fell' => $fell,
            'unknown_clicks' => $unknown, 'prev_from' => $ctx['prev_from'], 'prev_to' => $ctx['prev_to']];
    }

    function orbitraInsightDelay(PDO $pdo, array $ctx): array
    {
        [$where, $params] = orbitraInsightWhere($ctx, $ctx['from'], $ctx['to']);
        $hot = orbitraInsightPlan($pdo, $ctx, [], $ctx['from'], $ctx['to']);
        // julianday(), not strftime('%s'): imported rows may carry fractions.
        $st = $pdo->prepare("SELECT MAX(0, (julianday(cv.created_at) - julianday(cl.created_at)) * 1440.0) AS d
                             FROM " . ($hot !== null ? orbitraHotEventClicks($hot, 'cl') : 'clicks cl') . " JOIN conversions cv ON cv.click_id = cl.id
                             WHERE $where AND julianday(cv.created_at) IS NOT NULL ORDER BY d");
        $st->execute($params);
        $minutes = array_map('floatval', $st->fetchAll(PDO::FETCH_COLUMN));
        $n = count($minutes);
        $limits = ['10m' => 10, '1h' => 60, '3h' => 180, '24h' => 1440, '3d' => 4320, '7d' => 10080, '14d' => 20160, 'more' => INF];
        $buckets = [];
        $seen = 0;
        foreach ($limits as $key => $max) {
            $before = $seen;
            while ($seen < $n && $minutes[$seen] < $max) {
                $seen++;
            }
            $buckets[] = ['key' => $key, 'count' => $seen - $before,
                'share' => orbitraInsightRate($seen - $before, $n), 'cumulative' => orbitraInsightRate($seen, $n)];
        }
        $pct = [];
        foreach ([50, 80, 90] as $q) {
            $pct["p$q"] = $n > 0 ? round($minutes[(int) max(0, ceil($n * $q / 100) - 1)], 1) : null;
        }
        return ['conversions' => $n, 'buckets' => $buckets, 'minutes' => $pct, 'enough_data' => $n >= 30];
    }

    function orbitraInsightPayback(PDO $pdo, array $ctx): array
    {
        $value = getConversionsValueColumn($pdo) ?? '0';
        [$where, $params] = orbitraInsightWhere($ctx, $ctx['from'], $ctx['to']);
        $tz = $ctx['tz'];
        $hot = orbitraInsightPlan($pdo, $ctx, ['cl.created_at'], $ctx['from'], $ctx['to']);
        $source = $hot !== null
            ? orbitraHotHalves($hot, "date(cl.created_at, '$tz') AS day, ",
                [['clicks', 'COUNT(cl.id)', 'SUM(clicks)'], ['cost', 'SUM(COALESCE(cl.cost, 0))', 'SUM(cost)']], '', "WHERE $where", 'GROUP BY day')
            : "SELECT date(cl.created_at, '$tz') AS day, COUNT(*) AS clicks, SUM(COALESCE(cl.cost, 0)) AS cost FROM clicks cl WHERE $where GROUP BY day";
        $st = $pdo->prepare("SELECT day, SUM(clicks) AS clicks, SUM(cost) AS cost FROM ($source) GROUP BY day HAVING SUM(clicks) > 0 ORDER BY day");
        $st->execute($hot !== null ? array_merge($params, $params, $params) : $params);
        $days = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $days[$r['day']] = ['clicks' => (int) $r['clicks'], 'cost' => (float) $r['cost'], 'rev' => []];
        }
        $bad = orbitraConversionStatusMatchSql('cv.status', 'rejected') . ' OR ' . orbitraConversionStatusMatchSql('cv.status', 'trash');
        $money = $value === '0' ? '0' : "cv.$value";
        $st = $pdo->prepare("
            SELECT date(cl.created_at, '$tz') AS day,
                   MAX(0, CAST(julianday(date(cv.created_at, '$tz')) - julianday(date(cl.created_at, '$tz')) AS INTEGER)) AS age,
                   SUM($money) AS rev
            FROM " . ($hot !== null ? orbitraHotEventClicks($hot, 'cl') : 'clicks cl') . " JOIN conversions cv ON cv.click_id = cl.id
            WHERE $where AND NOT ($bad) GROUP BY day, age");
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($days[$r['day']])) {
                $days[$r['day']]['rev'][(int) $r['age']] = (float) $r['rev'];
            }
        }

        $marks = [0, 1, 3, 7, 14, 30, 60, 90];
        // Return by day N for a set of click days. Only days old enough to have
        // reached N take part — in the cost as well as in the income.
        $curve = static function (array $set) use ($marks, $ctx): array {
            $out = [];
            foreach ($marks as $n) {
                $cost = 0.0;
                $rev = 0.0;
                $used = 0;
                foreach ($set as $day => $d) {
                    if (orbitraInsightDaysBetween($day, $ctx['today']) <= $n) {
                        continue;
                    }
                    $used++;
                    $cost += $d['cost'];
                    foreach ($d['rev'] as $age => $v) {
                        if ($age <= $n) {
                            $rev += $v;
                        }
                    }
                }
                $out[] = ['day' => $n, 'click_days' => $used,
                    'complete' => $used === count($set),
                    'cost' => round($cost, 2), 'revenue' => round($rev, 2),
                    'returned_pct' => $used > 0 && $cost > 0 ? round($rev / $cost * 100, 1) : null];
            }
            return $out;
        };

        $total = $curve($days);
        $payback = null;
        foreach ($total as $p) {
            if ($p['returned_pct'] !== null && $p['returned_pct'] >= 100) {
                $payback = $p['day'];
                break;
            }
        }
        // Rows: click weeks (Monday), or click days on a range up to two weeks.
        $byWeek = count($days) > 14;
        $sets = [];
        foreach ($days as $day => $d) {
            $key = $byWeek ? orbitraInsightAddDays($day, -((int) gmdate('N', strtotime($day . ' UTC')) - 1)) : $day;
            $sets[$key][$day] = $d;
        }
        $cohorts = [];
        foreach ($sets as $key => $set) {
            $cohorts[] = ['start' => $key, 'clicks' => array_sum(array_column($set, 'clicks')),
                'cost' => round(array_sum(array_column($set, 'cost')), 2), 'points' => $curve($set)];
        }
        $cost = array_sum(array_column($days, 'cost'));
        return ['points' => $total, 'payback_day' => $payback, 'cohorts' => $cohorts,
            'cohort_unit' => $byWeek ? 'week' : 'day', 'has_cost' => $cost > 0];
    }

    /**
     * Continue one daily series: recent level + damped trend + weekday offsets.
     *
     * @param float[] $y history, oldest first; the last value is yesterday
     * @param int $nextWeekday weekday (0 = Sunday) of the first forecast day
     * @return array{values: float[], low: float[], high: float[], sigma: float}
     */
    function orbitraForecastSeries(array $y, int $nextWeekday, int $horizon, bool $canBeNegative): array
    {
        $n = count($y);
        $weekdayOf = static fn(int $i): int => (($nextWeekday - ($n - $i)) % 7 + 7) % 7;
        $mean = array_sum($y) / max(1, $n);

        // Weekday offsets need every weekday at least three times, and are
        // pulled toward zero: three Sundays are weak evidence.
        $offset = array_fill(0, 7, 0.0);
        if ($n >= 21) {
            $sum = array_fill(0, 7, 0.0);
            $cnt = array_fill(0, 7, 0);
            foreach ($y as $i => $v) {
                // Against the surrounding week, so growth is not read as a weekday effect.
                $a = max(0, min($n - 7, $i - 3));
                $sum[$weekdayOf($i)] += $v - array_sum(array_slice($y, $a, 7)) / 7;
                $cnt[$weekdayOf($i)]++;
            }
            foreach ($offset as $w => $_) {
                $offset[$w] = $cnt[$w] > 0 ? $sum[$w] / ($cnt[$w] + 1) : 0.0;
            }
            $shift = array_sum($offset) / 7;
            $offset = array_map(static fn($v) => $v - $shift, $offset);
        }

        // Straight line through the last 28 deseasonalised days.
        $m = min(28, $n);
        $z = [];
        for ($i = $n - $m; $i < $n; $i++) {
            $z[] = $y[$i] - $offset[$weekdayOf($i)];
        }
        $xm = ($m - 1) / 2;
        $zm = array_sum($z) / max(1, $m);
        $sxx = 0.0;
        $sxy = 0.0;
        foreach ($z as $i => $v) {
            $sxx += ($i - $xm) ** 2;
            $sxy += ($i - $xm) * ($v - $zm);
        }
        $slope = $sxx > 0 ? $sxy / $sxx : 0.0;
        $rss = 0.0;
        foreach ($z as $i => $v) {
            $rss += ($v - ($zm + $slope * ($i - $xm))) ** 2;
        }
        $sigma = $m > 2 ? sqrt($rss / ($m - 2)) : abs($mean);
        $slopeSe = $sxx > 0 ? $sigma / sqrt($sxx) : INF;
        if (abs($slope) < 2 * $slopeSe) {
            // The trend is not distinguishable from noise: no trend, and the
            // level leans on the last two weeks.
            $slope = 0.0;
            $tail = array_slice($z, -14);
            $level = array_sum($tail) / count($tail);
        } else {
            $level = $zm + $slope * (($m - 1) - $xm);
        }

        $values = $low = $high = [];
        $drift = 0.0;
        for ($h = 1; $h <= $horizon; $h++) {
            $drift += 0.9 ** $h; // damped: growth fades instead of running away
            $v = $level + $slope * $drift + $offset[($nextWeekday + $h - 1) % 7];
            $band = 1.28 * $sigma * sqrt(1 + 1 / min(14, $m) + ($slope != 0.0 ? ($drift ** 2) / max(1.0, $sxx) : 0) + $h / 60);
            $values[] = $canBeNegative ? $v : max(0.0, $v);
            $low[] = $canBeNegative ? $v - $band : max(0.0, $v - $band);
            $high[] = $canBeNegative ? $v + $band : max(0.0, $v + $band);
        }
        return ['values' => $values, 'low' => $low, 'high' => $high, 'sigma' => $sigma];
    }

    function orbitraInsightForecast(PDO $pdo, array $ctx): array
    {
        $horizon = $ctx['horizon'];
        $today = $ctx['today'];
        $trend = orbitraAnalyticsRunTrendQuery($pdo, [
            'group_by' => 'day', 'date_from' => orbitraInsightAddDays($today, -56), 'date_to' => orbitraInsightAddDays($today, -1),
            'filters' => $ctx['filters'], 'db_tz_offset' => $ctx['tz'],
        ]);
        $rows = $trend['table'] ?? [];
        // History starts with the first day that had traffic, not with the
        // empty weeks before the campaign existed.
        while ($rows && (int) $rows[0]['clicks'] === 0) {
            array_shift($rows);
        }
        $n = count($rows);
        $active = count(array_filter($rows, static fn($r) => (int) $r['clicks'] > 0));
        $lastActive = $n > 0 && array_sum(array_column(array_slice($rows, -3), 'clicks')) > 0;
        $base = ['horizon' => $horizon, 'history_days' => $n, 'active_days' => $active];
        if ($n < 14 || $active < 10 || !$lastActive) {
            return $base + ['enough_data' => false, 'reason' => $n >= 14 && !$lastActive ? 'no_recent_traffic' : 'short_history',
                'history' => [], 'days' => [], 'totals' => null, 'reliability' => null, 'typical_error_pct' => null, 'month' => null];
        }

        $metrics = ['clicks' => false, 'conversions' => false, 'cost' => false, 'revenue' => false, 'profit' => true];
        $wd = (int) gmdate('w', strtotime($today . ' UTC'));
        // The first forecast day is today: today's own numbers are incomplete.
        $monthEnd = gmdate('Y-m-t', strtotime($today . ' UTC'));
        $toMonthEnd = orbitraInsightDaysBetween($today, $monthEnd) + 1;
        $len = max($horizon, $toMonthEnd);
        $fc = [];
        foreach ($metrics as $key => $neg) {
            $fc[$key] = orbitraForecastSeries(array_map('floatval', array_column($rows, $key)), $wd, $len, $neg);
        }
        // Income minus spend, not a third opinion of its own.
        foreach ($fc['profit']['values'] as $i => $v) {
            $p = $fc['revenue']['values'][$i] - $fc['cost']['values'][$i];
            $fc['profit']['low'][$i] += $p - $v;
            $fc['profit']['high'][$i] += $p - $v;
            $fc['profit']['values'][$i] = $p;
        }
        $days = [];
        for ($i = 0; $i < $horizon; $i++) {
            $day = ['date' => orbitraInsightAddDays($today, $i)];
            foreach ($metrics as $key => $_) {
                $day[$key] = round($fc[$key]['values'][$i], 2);
                $day["low_$key"] = round($fc[$key]['low'][$i], 2);
                $day["high_$key"] = round($fc[$key]['high'][$i], 2);
            }
            $days[] = $day;
        }
        // Daily misses partly cancel out over a period, the level's own error does not.
        $sumUp = static function (int $count) use ($fc, $metrics, $n): array {
            $out = [];
            foreach ($metrics as $key => $neg) {
                $v = array_sum(array_slice($fc[$key]['values'], 0, $count));
                $band = 1.28 * $fc[$key]['sigma'] * sqrt($count + $count * $count / min(14, $n));
                $out[$key] = round($v, 2);
                $out["low_$key"] = round($neg ? $v - $band : max(0.0, $v - $band), 2);
                $out["high_$key"] = round($v + $band, 2);
            }
            return $out;
        };

        // How wrong would it have been a week ago? Clicks and revenue of the
        // last seven days, forecast from the days before them.
        $error = null;
        if ($n >= 21) {
            $errors = [];
            foreach (['clicks', 'revenue'] as $key) {
                $y = array_map('floatval', array_column($rows, $key));
                $real = array_sum(array_slice($y, -7));
                if ($real > 0) {
                    $was = orbitraForecastSeries(array_slice($y, 0, -7), $wd, 7, false);
                    $errors[$key] = abs(array_sum($was['values']) - $real) / $real * 100;
                }
            }
            $error = $errors ? round(max($errors), 0) : null;
        }
        $reliability = $error === null || $n < 28 || $error > 40 ? 'low' : ($error > 15 ? 'medium' : 'high');

        $month = null;
        $monthStart = substr($today, 0, 8) . '01';
        $done = array_filter($rows, static fn($r) => strcmp((string) $r['period_key'], $monthStart) >= 0);
        $rest = $sumUp($toMonthEnd);
        $month = ['until' => $monthEnd];
        foreach ($metrics as $key => $_) {
            $sofar = array_sum(array_column($done, $key));
            foreach (['', 'low_', 'high_'] as $p) {
                $month[$p . $key] = round($sofar + $rest[$p . $key], 2);
            }
        }
        $history = array_map(static fn($r) => [
            'date' => $r['period_key'], 'clicks' => $r['clicks'], 'conversions' => $r['conversions'],
            'cost' => $r['cost'], 'revenue' => $r['revenue'], 'profit' => $r['profit'],
        ], array_slice($rows, -28));

        return $base + ['enough_data' => true, 'reason' => null, 'history' => $history, 'days' => $days,
            'totals' => $sumUp($horizon), 'month' => $month, 'reliability' => $reliability, 'typical_error_pct' => $error];
    }

    /**
     * What a report needs and what the selected traffic has, so an empty or
     * weak report can say what to set up instead of just being empty.
     *
     * Only what is not in order is listed. state: missing (nothing there) or
     * partial (some, but too little for a firm answer). blocked: the report has
     * nothing to show until the missing part is there.
     *
     * @return array{items: array, blocked: bool, no_spend: ?bool} no_spend null = not known or not for this user
     */
    function orbitraInsightNeeds(PDO $pdo, array $ctx, string $report, array $data, bool $finance): array
    {
        if ($report === 'forecast') {
            $items = [];
            if (empty($data['enough_data'])) {
                $items[] = $data['reason'] === 'no_recent_traffic'
                    ? ['key' => 'recent', 'state' => 'missing', 'have' => 0, 'need' => 1]
                    : ['key' => 'history', 'state' => $data['active_days'] > 0 ? 'partial' : 'missing',
                        'have' => $data['active_days'], 'need' => $data['history_days'] < 14 ? 14 : 10];
            }
            return ['items' => $items, 'blocked' => $items !== [], 'no_spend' => null];
        }
        $dim = orbitraInsightDimensionSql($pdo, $report === 'fatigue' ? $data['dimension'] : $ctx['dimension']);
        [$where, $params] = orbitraInsightWhere($ctx, $ctx['from'], $ctx['to']);
        $net = orbitraInsightNetRevenueSql($pdo);
        $hot = $report === 'organic' ? null : orbitraInsightPlan($pdo, $ctx, [$dim], $ctx['from'], $ctx['to'], null, true);
        if ($hot !== null) {
            $st = $pdo->prepare('SELECT SUM(clicks) AS clicks, SUM(cost) AS cost, SUM(conversions) AS conversions, SUM(paid) AS paid, SUM(ad_id) AS ad_id,
                       SUM(CASE WHEN dim IS NOT NULL THEN clicks ELSE 0 END) AS dimension, COUNT(DISTINCT CASE WHEN clicks > 0 THEN dim END) AS variants
                FROM (SELECT dim, SUM(clicks) AS clicks, SUM(cost) AS cost, SUM(conversions) AS conversions, SUM(paid) AS paid, SUM(ad_id) AS ad_id FROM ('
                . orbitraHotHalves($hot, "$dim AS dim, ", [
                    ['clicks', 'COUNT(cl.id)', 'SUM(clicks)'],
                    ['cost', 'SUM(CASE WHEN cl.cost > 0 THEN 1 ELSE 0 END)', 'SUM(cost_clicks)'],
                    ['conversions', 'SUM(COALESCE(cl.is_conversion, 0))', '0'],
                    ['paid', "SUM(CASE WHEN cl.is_conversion = 1 AND $net > 0 THEN 1 ELSE 0 END)", '0'],
                    ['ad_id', "SUM(CASE WHEN COALESCE(cl.ad_ref, '') <> '' THEN 1 ELSE 0 END)", 'SUM(ad_clicks)'],
                ], '', "WHERE $where", 'GROUP BY dim') . ') GROUP BY dim)');
            $st->execute(array_merge($params, $params, $params));
            $f = array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);
            // The share of moves inside the site is a hint shown from 5% up: on
            // a tracker this big the latest clicks are sample enough.
            $st = $pdo->prepare('SELECT COUNT(*), SUM(moved) FROM (SELECT ' . orbitraInsightInternalSql($pdo) . " AS moved
                FROM clicks cl WHERE $where ORDER BY cl.created_at DESC LIMIT 20000)");
            $st->execute($params);
            [$sampled, $moved] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
            $f['internal'] = $sampled > 0 ? (int) round($f['clicks'] * $moved / $sampled) : 0;
        } else {
        $st = $pdo->prepare("
            SELECT COUNT(*) AS clicks, SUM(CASE WHEN cl.cost > 0 THEN 1 ELSE 0 END) AS cost,
                   SUM(COALESCE(cl.is_conversion, 0)) AS conversions,
                   SUM(CASE WHEN cl.is_conversion = 1 AND $net > 0 THEN 1 ELSE 0 END) AS paid,
                   SUM(CASE WHEN COALESCE(cl.ad_ref, '') <> '' THEN 1 ELSE 0 END) AS ad_id,
                   SUM(CASE WHEN " . orbitraInsightInternalSql($pdo) . " THEN 1 ELSE 0 END) AS internal,
                   COUNT($dim) AS dimension, COUNT(DISTINCT $dim) AS variants
            FROM clicks cl WHERE $where");
        $st->execute($params);
        $f = array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);
        }
        // Whether money is spent at all is a money answer too.
        $noSpend = $finance ? $f['clicks'] > 0 && $f['cost'] === 0 : null;
        if ($f['clicks'] === 0) {
            return ['items' => [['key' => 'clicks', 'state' => 'missing', 'have' => 0, 'need' => 1]],
                // Traffic that fell to zero is exactly what this report must show.
                'blocked' => !($report === 'organic' && $data['totals']['prev_clicks'] > 0), 'no_spend' => null];
        }

        // key => [minimum, report is empty without it]. For cost, ad_id and
        // dimension the minimum is a share of clicks, in percent.
        $byDim = $report === 'fatigue' && $data['dimension'] === 'creative' ? 'ad_id' : 'dimension';
        $rules = [
            'summary'      => ['conversions' => [10, false], 'paid' => [1, false], 'cost' => [80, false], 'ad_id' => [80, false]],
            'advice'       => ['cost' => [80, true], 'paid' => [1, false], 'dimension' => [80, true]],
            'organic'      => ['dimension' => [20, false], 'conversions' => [1, false]],
            'heatmap'      => ['conversions' => [50, false]],
            'funnel'       => ['conversions' => [1, false]],
            'fatigue'      => [$byDim => [80, true], 'conversions' => [10, false]],
            'significance' => ['variants' => [2, true], 'conversions' => [10, true]],
            'delay'        => ['conversions' => [30, true]],
            'payback'      => ['cost' => [80, true], 'paid' => [1, false]],
        ][$report] ?? [];
        $items = [];
        $blocked = false;
        foreach ($rules as $key => [$need, $blocks]) {
            if (!$finance && in_array($key, ['cost', 'paid'], true)) {
                continue;
            }
            // No conversions at all already says it; "no paid ones" adds nothing.
            if ($key === 'paid' && $f['conversions'] === 0) {
                $key = 'conversions';
                $need = 10;
                if (in_array('conversions', array_column($items, 'key'), true)) {
                    continue;
                }
            }
            $have = in_array($key, ['cost', 'ad_id', 'dimension'], true)
                ? (int) floor($f[$key] / $f['clicks'] * 100) : $f[$key];
            if ($have >= $need) {
                continue;
            }
            $empty = $key === 'variants' ? $have < 2 : $f[$key] === 0;
            // Pages come from the script on the site: that is what to install.
            if ($key === 'dimension' && $ctx['dimension'] === 'entry_page') {
                $key = 'site';
            } elseif ($key === 'dimension' && str_starts_with($ctx['dimension'], 'param_utm_')) {
                $key = 'tag';
            }
            $items[] = ['key' => $key, 'state' => $empty ? 'missing' : 'partial', 'have' => $have, 'need' => $need];
            $blocked = $blocked || ($empty && $blocks);
        }
        // Page views registered as clicks distort every rate, whatever the report.
        $moves = (int) floor($f['internal'] / $f['clicks'] * 100);
        if ($moves >= 5) {
            $items[] = ['key' => 'one_visit', 'state' => 'partial', 'have' => $moves, 'need' => 0];
        }
        return ['items' => $items, 'blocked' => $blocked, 'no_spend' => $noSpend];
    }

    // ---- entry point -------------------------------------------------------

    /**
     * @param array $opts report, date_from, date_to, filters, dimension, goal,
     *                    horizon, db_tz_offset, finance (false: money hidden)
     */
    function orbitraAnalyticsInsights(PDO $pdo, array $opts): array
    {
        $reports = ['summary', 'organic', 'advice', 'heatmap', 'funnel', 'fatigue', 'significance', 'delay', 'payback', 'forecast'];
        $report = (string) ($opts['report'] ?? 'summary');
        if (!in_array($report, $reports, true)) {
            return ['ok' => false, 'code' => 'bad_report', 'message' => 'Unknown report. Use one of: ' . implode(', ', $reports)];
        }
        $tz = (string) ($opts['db_tz_offset'] ?? '+00:00');
        if (!preg_match('/^[+-]\d{2}:\d{2}$/', $tz)) {
            $tz = '+00:00'; // goes into SQL as text
        }
        $today = gmdate('Y-m-d', time() + orbitraTzOffsetSeconds($tz));
        $isDay = static fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d . ' UTC') !== false;
        $to = $isDay($opts['date_to'] ?? null) ? $opts['date_to'] : $today;
        $from = $isDay($opts['date_from'] ?? null) ? $opts['date_from'] : orbitraInsightAddDays($to, -29);
        if (strcmp($from, $to) > 0) {
            [$from, $to] = [$to, $from];
        }
        if (orbitraInsightDaysBetween($from, $to) > 366) {
            $from = orbitraInsightAddDays($to, -366);
        }
        $dim = (string) ($opts['dimension'] ?? '');
        if ($dim === '') {
            $dim = ['significance' => 'offer_id', 'fatigue' => 'creative'][$report] ?? 'campaign_id';
        }
        if (orbitraInsightDimensionSql($pdo, $dim) === null) {
            return ['ok' => false, 'code' => 'bad_dimension', 'message' => 'Unknown dimension: ' . $dim];
        }
        $filters = array_values(array_filter(is_array($opts['filters'] ?? null) ? $opts['filters'] : [], 'is_array'));
        $filterSql = orbitraAnalyticsFilterSql($pdo, $filters);
        if (!$filterSql['ok']) {
            return $filterSql;
        }
        $span = orbitraInsightDaysBetween($from, $to) + 1;
        $ctx = [
            'from' => $from, 'to' => $to, 'today' => $today, 'tz' => $tz,
            'prev_from' => orbitraInsightAddDays($from, -$span), 'prev_to' => orbitraInsightAddDays($from, -1),
            // The previous period seen at the same age as the current one is now.
            'prev_as_of' => gmdate('Y-m-d H:i:s', time() - $span * 86400),
            'filters' => $filters, 'clauses' => $filterSql['clauses'], 'params' => $filterSql['params'], 'fields' => $filterSql['fields'],
            'dimension' => $dim, 'goal' => ($opts['goal'] ?? '') === 'sale' ? 'sale' : 'conversion',
            'finance' => ($opts['finance'] ?? true) !== false,
            'horizon' => max(1, min(30, (int) ($opts['horizon'] ?? 14) ?: 14)),
        ];
        if ($report === 'organic' && ($opts['dimension'] ?? '') === '') {
            $ctx['dimension'] = orbitraInsightOrganicDimension($pdo, $ctx);
        }
        $result = ['ok' => true, 'report' => $report, 'date_from' => $from, 'date_to' => $to];

        // Verdicts about money give the amounts away even with the numbers hidden.
        if (($opts['finance'] ?? true) === false && in_array($report, ['advice', 'payback', 'summary'], true)) {
            return $result + ['data' => ['finance_hidden' => true]];
        }
        if ($report === 'summary') {
            $ctx['delay'] = orbitraInsightDelay($pdo, $ctx);
            $heat = orbitraInsightHeatmap($pdo, $ctx);
            $advice = orbitraInsightAdvice($pdo, $ctx);
            $fatigue = orbitraInsightFatigue($pdo, array_merge($ctx, ['dimension' => 'creative']));
            $forecast = orbitraInsightForecast($pdo, $ctx);
            $data = [
                'totals' => $heat['totals'] + ['profit' => round($heat['totals']['revenue'] - $heat['totals']['cost'], 2),
                    'roi' => orbitraInsightRoi($heat['totals']['revenue'], $heat['totals']['cost'])],
                'advice' => ['dimension' => $dim, 'counts' => $advice['counts'], 'wasted_cost' => $advice['wasted_cost'], 'has_cost' => $advice['has_cost'],
                    'stop' => array_slice(array_values(array_filter($advice['rows'], static fn($r) => $r['verdict'] === 'stop')), 0, 3),
                    'scale' => array_slice(array_values(array_filter($advice['rows'], static fn($r) => $r['verdict'] === 'scale')), 0, 3)],
                'hours' => ['best' => $heat['best_hours'], 'worst' => $heat['worst_hours'], 'enough_data' => $heat['enough_data']],
                'funnel' => orbitraInsightFunnel($pdo, $ctx),
                'fatigue' => ['counts' => $fatigue['counts'], 'tired' => array_slice(array_values(array_filter($fatigue['rows'], static fn($r) => $r['verdict'] === 'tired')), 0, 3)],
                'delay' => array_diff_key($ctx['delay'], ['buckets' => 1]),
                'forecast' => array_diff_key($forecast, ['days' => 1, 'history' => 1]),
            ];
            // Free traffic is judged by pages, not by spend. Asked for, or
            // recognised by the absence of any spend.
            $free = in_array($opts['traffic'] ?? '', ['free', 'paid'], true)
                ? $opts['traffic'] === 'free' : $heat['totals']['clicks'] > 0 && $heat['totals']['cost'] <= 0;
            $data['traffic'] = $free ? 'free' : 'paid';
            $data['organic'] = $free ? array_diff_key(
                orbitraInsightOrganic($pdo, array_merge($ctx, ['dimension' => orbitraInsightOrganicDimension($pdo, $ctx)])), ['rows' => 1]) : null;
        } else {
            $data = ('orbitraInsight' . ucfirst($report))($pdo, $ctx);
        }

        $result['needs'] = orbitraInsightNeeds($pdo, $ctx, $report, $data, ($opts['finance'] ?? true) !== false);

        // Raw clicks may already be deleted at the start of the range.
        $seam = orbitraStatsSeamUtc($pdo);
        $needs = in_array($report, ['funnel', 'fatigue', 'summary', 'organic'], true) ? $ctx['prev_from']
            : ($report === 'forecast' ? orbitraInsightAddDays($today, -56) : $from);
        [$fromUtc] = orbitraLocalDayBoundsUtc($needs, $tz);
        $result['stats_seam'] = $seam !== null && strcmp($fromUtc, $seam) < 0 ? ['raw_available_from' => $seam, 'reason' => 'filters'] : null;
        return $result + ['data' => $data];
    }
}
