<?php
// core/ReportMetrics.php
//
// Full Keitaro-compatible metric calculation set, shared by the campaigns list and the
// layered campaign report.

if (!function_exists('self_fmtLpSeconds')) {
    /** "1m 12s" / "45s" / "—" for the LP→offer time metric. */
    function self_fmtLpSeconds($seconds): string
    {
        if ($seconds === null || $seconds === '' || (float) $seconds <= 0) {
            return '—';
        }
        $s = (int) round((float) $seconds);
        if ($s < 60) {
            return $s . 's';
        }
        return intdiv($s, 60) . 'm ' . ($s % 60) . 's';
    }
}

if (!function_exists('orbitraConversionStatusGroups')) {

    /**
     * Status vocabulary the tracker groups conversions by.
     *
     * Values are lowercase and every comparison built from them lowercases the
     * column (see orbitraConversionStatusMatchSql): affiliate networks are
     * careless about case, and a stored "Approved" that matched no group was
     * counted in `conversions` while Sales/Leads/Rejected/Trash all stayed 0.
     *
     * A status may appear in exactly one group — the groups are summed
     * independently, so a duplicate would be counted twice.
     */
    function orbitraConversionStatusGroups(): array
    {
        return [
            // 'deposit' deliberately NOT in the sale group: it has its own column,
            // and listing it in both counted every deposit twice (as a sale and
            // again as a deposit) in revenue and approve-rate math.
            'sale'          => ['sale', 'confirmed', 'approved', 'approve', 'accepted', 'purchase', 'paid'],
            'hold'          => ['lead', 'hold', 'pending', 'new', 'wait', 'waiting', 'processing', 'in_work'],
            'rejected'      => ['rejected', 'reject', 'declined', 'decline', 'cancelled', 'canceled', 'cancel'],
            'trash'         => ['trash', 'junk', 'spam', 'duplicate', 'dupe'],
            'registration'  => ['registration', 'reg'],
            'deposit'       => ['deposit', 'dep'],
        ];
    }

    /**
     * `LOWER(col) IN (...)` for one status group, ready to drop into a CASE WHEN.
     *
     * @param string $column already-qualified column expression, e.g. "cv.status"
     */
    function orbitraConversionStatusMatchSql(string $column, string $group): string
    {
        $statuses = orbitraConversionStatusGroups()[$group] ?? [];
        if (!$statuses) {
            return '0';
        }
        $list = "'" . implode("', '", array_map(
            static fn($s) => str_replace("'", "''", strtolower($s)),
            $statuses
        )) . "'";
        return "LOWER($column) IN ($list)";
    }

    /**
     * Per-click conversion aggregate, ready to LEFT JOIN on click id.
     */
    function orbitraConversionAggregateSql(?string $valueColumn): string
    {
        $value = $valueColumn !== null ? $valueColumn : '0';
        // COUNT(*) = conversion EVENTS. clicks.is_conversion is a per-click flag
        // (0/1), so it undercounts every click with several conversions and
        // capped CR at 100% — Keitaro's CR may exceed it, and ours now may too.
        $parts = ["COUNT(*) AS cnt_any", "SUM($value) AS rev_all"];
        foreach (array_keys(orbitraConversionStatusGroups()) as $group) {
            $match = orbitraConversionStatusMatchSql('status', $group);
            $parts[] = "SUM(CASE WHEN $match THEN $value ELSE 0 END) AS rev_$group";
            $parts[] = "SUM(CASE WHEN $match THEN 1 ELSE 0 END) AS cnt_$group";
        }
        return "(SELECT click_id, " . implode(', ', $parts) . " FROM conversions GROUP BY click_id)";
    }

    /** Per-click revenue_records aggregate ("real" revenue), ready to LEFT JOIN. */
    function orbitraRevenueRecordsAggregateSql(?string $valueColumn): string
    {
        $value = $valueColumn !== null ? $valueColumn : '0';
        return "(SELECT click_id, SUM($value) AS real_rev FROM revenue_records GROUP BY click_id)";
    }

    /**
     * One-row raw aggregate for the dashboard cards. The caller appends the
     * dashboard's click WHERE clause and feeds the row through
     * orbitraComputeDerivedMetrics(), keeping card math identical to reports.
     */
    /**
     * @param string $uniqMode 'global' for cross-campaign totals (the default
     *                          dashboards: a person in 3 campaigns is ONE
     *                          unique), 'campaign' when the query is scoped to
     *                          a single campaign (flag and scope agree there).
     */
    function orbitraDashboardMetricsSql(?string $valueColumn, ?string $realRevenueColumn, string $extraSelect = '', string $uniqMode = 'global'): string
    {
        $conversionAggregate = orbitraConversionAggregateSql($valueColumn);
        $realRevenueJoin = '';
        $realRevenueSelect = '0 AS real_revenue';

        if ($realRevenueColumn !== null) {
            $realRevenueAggregate = orbitraRevenueRecordsAggregateSql($realRevenueColumn);
            $realRevenueJoin = "LEFT JOIN $realRevenueAggregate rra ON rra.click_id = cl.id";
            $realRevenueSelect = 'COALESCE(SUM(rra.real_rev), 0) AS real_revenue';
        }

        $uniqCol = $uniqMode === 'campaign' ? 'campaign' : 'global';

        // Keitaro semantics: a click is EVERY hit on the campaign URL —
        // offer, landing, fallback/action stream, bot filter alike — and
        // unique clicks are a subset of it. The offer funnel lives in its own
        // columns (offer_clicks, lp_clicks and the real_* twins), never in
        // `clicks`. CR/EPC/CPC divide by clicks, as in Keitaro. `visitors`
        // stays as an alias of the same count so saved layouts keep resolving.
        // $extraSelect lets the chart reuse this exact SQL with a period
        // column + GROUP BY, so the chart can never drift from the cards.
        return "
            SELECT $extraSelect
                   COUNT(cl.id) AS clicks,
                   COUNT(cl.id) AS visitors,
                   COALESCE(SUM(cl.uniq_{$uniqCol}), 0) AS unique_clicks,
                   COALESCE(SUM(cl.is_bot), 0) AS bots,
                   -- Behavioural hint, not a verdict: the landing timer ran
                   -- (so JS worked and the page rendered) yet not a single
                   -- mousemove/touchstart/pointerdown arrived — NULL never
                   -- counts, only an explicit zero does.
                   COALESCE(SUM(CASE WHEN cl.pointer_activity = 0 THEN 1 ELSE 0 END), 0) AS possible_bots,
                   COALESCE(SUM(cl.is_proxy), 0) AS proxies,
                   COALESCE(SUM(CASE WHEN COALESCE(cl.referer, '') = '' THEN 1 ELSE 0 END), 0) AS empty_referrers,
                   COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0 THEN 1 ELSE 0 END), 0) AS prelander_clicks,
                   COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0
                                          AND cl.offer_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS lp_clicks,
                   COALESCE(SUM(CASE WHEN (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1) THEN 1 ELSE 0 END), 0) AS offer_clicks,
                   COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0
                                          AND cl.offer_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS real_lp_clicks,
                   COALESCE(SUM(CASE WHEN (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1)
                                          AND (cl.landing_id IS NULL OR cl.landing_id = 0 OR cl.offer_at IS NOT NULL)
                                      THEN 1 ELSE 0 END), 0) AS real_offer_clicks,
                   AVG(cl.lp_seconds) AS avg_lp_dwell,
                   AVG(cl.lp_scroll) AS avg_lp_scroll,
                   COALESCE(SUM(CASE WHEN cl.lp_seconds IS NOT NULL THEN 1 ELSE 0 END), 0) AS lp_dwell_samples,
                   COALESCE(SUM(CASE WHEN cl.lp_seconds IS NOT NULL AND cl.lp_seconds < 5 THEN 1 ELSE 0 END), 0) AS lp_bounces,
                   COALESCE(SUM(CASE WHEN cl.pwa_intent_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS pwa_intents,
                   COALESCE(SUM(CASE WHEN cl.pwa_install_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS pwa_installs,
                   COALESCE(SUM(CASE WHEN cl.pwa_install_at IS NOT NULL AND cl.is_bot = 0 THEN 1 ELSE 0 END), 0) AS pwa_installs_real,
                   COALESCE(SUM(COALESCE(cl.pwa_open_count, 0)), 0) AS pwa_opens,
                   COALESCE(SUM(CASE WHEN cl.push_subscribed_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS push_subscribed,
                   -- Conversion popup funnel (/pixel.gif?action=popup): shown
                   -- and closed are flags on the click; conversions counts
                   -- every conversion whose click pressed the popup button,
                   -- so popup conversions need no attribution window.
                   COALESCE(SUM(CASE WHEN cl.popup_shown = 1 THEN 1 ELSE 0 END), 0) AS popup_shown,
                   COALESCE(SUM(CASE WHEN cl.popup_clicked = 1 THEN 1 ELSE 0 END), 0) AS popup_clicked,
                   COALESCE(SUM(CASE WHEN cl.popup_closed = 1 THEN 1 ELSE 0 END), 0) AS popup_closed,
                   COALESCE(SUM(CASE WHEN cl.popup_clicked = 1 THEN COALESCE(cva.cnt_any, 0) ELSE 0 END), 0) AS popup_conversions,
                   -- Per-screen PWA funnel (renderer v16): total flow-screen
                   -- views behind the group. A click can contribute several.
                   COALESCE(SUM((SELECT COUNT(*) FROM pwa_screen_views v WHERE v.click_id = cl.id)), 0) AS pwa_screen_views,
                   COALESCE(SUM(cl.cost), 0) AS cost,
                   COALESCE(SUM(cva.cnt_any), 0) AS conversions,
                   COALESCE(SUM(cva.cnt_sale), 0) AS sales,
                   COALESCE(SUM(cva.cnt_hold), 0) AS leads,
                   COALESCE(SUM(cva.cnt_rejected), 0) AS rejected,
                   COALESCE(SUM(cva.cnt_trash), 0) AS trash,
                   COALESCE(SUM(cva.cnt_registration), 0) AS registrations,
                   COALESCE(SUM(cva.cnt_deposit), 0) AS deposits,
                   COALESCE(SUM(cva.rev_all), 0) AS revenue,
                   COALESCE(SUM(cva.rev_sale), 0) AS revenue_confirmed,
                   COALESCE(SUM(cva.rev_hold), 0) AS revenue_hold,
                   COALESCE(SUM(cva.rev_rejected), 0) AS revenue_rejected,
                   COALESCE(SUM(cva.rev_trash), 0) AS revenue_trash,
                   COALESCE(SUM(cva.rev_registration), 0) AS revenue_registration,
                   COALESCE(SUM(cva.rev_deposit), 0) AS revenue_deposit,
                   $realRevenueSelect
            FROM clicks cl
            LEFT JOIN $conversionAggregate cva ON cva.click_id = cl.id
            $realRevenueJoin
        ";
    }

    /**
     * Full offers list with per-status conversion counters, money and cost,
     * ready to prepare/execute. The offers table page runs this and then feeds
     * each row through orbitraComputeDerivedMetrics(), so its numbers are the
     * verified 65-metric math by construction, not a near copy.
     *
     * Row extras after compute: cr, epc_confirmed, cpc/cpv, profit_confirmed,
     * roi_confirmed (plus raw sales/leads/rejected/trash/revenue_confirmed/cost
     * and lp_clicks — clicks that reached the offer through a landing).
     */
    function orbitraOffersWithStatsSql(string $joinCondition, ?string $valueColumn, ?string $realValueColumn = null): string
    {
        $agg = orbitraConversionAggregateSql($valueColumn);
        $realJoin = $realValueColumn !== null
            ? 'LEFT JOIN ' . orbitraRevenueRecordsAggregateSql($realValueColumn) . ' rr ON rr.click_id = cl.id'
            : '';
        // The aggregate runs in the OUTER query, over the subquery's bare
        // real_rev column — the rr alias only exists inside the subquery.
        $realSelect = $realValueColumn !== null ? 'COALESCE(SUM(real_rev), 0)' : '0';
        $realInner = $realValueColumn !== null ? 'rr.real_rev' : 'NULL as real_rev';
        return "
            SELECT id, name, group_id, affiliate_network_id, url, redirect_type,
                   is_local, geo, payout_type, payout_value, payout_auto,
                   allow_rebills, capping_limit, capping_timezone, alt_offer_id,
                   notes, state, created_at, group_name, affiliate_network_name,
                   -- Keitaro semantics: every click row bound to the offer
                   -- (COUNT skips the LEFT JOIN's null row of a zero-traffic
                   -- offer). The completed-transition count stays in
                   -- real_offer_clicks / lp_clicks.
                   COUNT(click_id) as clicks,
                   COALESCE(SUM(uniq_campaign), 0) as unique_clicks,
                   COALESCE(SUM(uniq_stream), 0) as unique_clicks_stream,
                   COALESCE(SUM(uniq_global), 0) as unique_clicks_global,
                   COUNT(click_id) as visitors,
                   COALESCE(SUM(is_bot), 0) as bots,
                   COALESCE(SUM(CASE WHEN pointer_activity = 0 THEN 1 ELSE 0 END), 0) as possible_bots,
                   COALESCE(SUM(is_proxy), 0) as proxies,
                   COALESCE(SUM(CASE WHEN click_referer IS NULL OR click_referer = '' THEN 1 ELSE 0 END), 0) as empty_referrers,
                   AVG(CASE WHEN landing_at IS NOT NULL AND offer_at IS NOT NULL
                       THEN CAST(strftime('%s', offer_at) - strftime('%s', landing_at) AS REAL) END) as avg_lp_seconds,
                   AVG(lp_seconds) as avg_lp_dwell,
                   AVG(lp_scroll) as avg_lp_scroll,
                   COALESCE(SUM(CASE WHEN lp_seconds IS NOT NULL THEN 1 ELSE 0 END), 0) as lp_dwell_samples,
                   COALESCE(SUM(CASE WHEN lp_seconds IS NOT NULL AND lp_seconds < 5 THEN 1 ELSE 0 END), 0) as lp_bounces,
                   COALESCE(SUM(CASE WHEN via_landing = 1 AND offer_at IS NOT NULL THEN 1 ELSE 0 END), 0) as lp_clicks,
                   COALESCE(SUM(CASE WHEN via_landing = 1 AND offer_at IS NOT NULL THEN 1 ELSE 0 END), 0) as real_lp_clicks,
                   COALESCE(SUM(CASE WHEN click_id IS NOT NULL
                                          AND (via_landing = 0 OR offer_at IS NOT NULL)
                                     THEN 1 ELSE 0 END), 0) as real_offer_clicks,
                   COALESCE(SUM(pwa_screen_views), 0) as pwa_screen_views,
                   COALESCE(SUM(cnt_any), 0) as conversions,
                   COALESCE(SUM(rev_all), 0) as revenue,
                   COALESCE(SUM(rev_sale), 0) as revenue_confirmed,
                   COALESCE(SUM(cnt_sale), 0) as sales,
                   COALESCE(SUM(cnt_hold), 0) as leads,
                   COALESCE(SUM(cnt_rejected), 0) as rejected,
                   COALESCE(SUM(cnt_trash), 0) as trash,
                   COALESCE(SUM(cnt_registration), 0) as registrations,
                   COALESCE(SUM(cnt_deposit), 0) as deposits,
                   COALESCE(SUM(rev_hold), 0) as revenue_hold,
                   COALESCE(SUM(rev_rejected), 0) as revenue_rejected,
                   COALESCE(SUM(rev_trash), 0) as revenue_trash,
                   COALESCE(SUM(rev_registration), 0) as revenue_registration,
                   COALESCE(SUM(rev_deposit), 0) as revenue_deposit,
                   COALESCE(SUM(click_cost), 0) as cost,
                   $realSelect as real_revenue
            FROM (
                SELECT o.id, o.name, o.group_id, o.affiliate_network_id, o.url, o.redirect_type,
                       o.is_local, o.geo, o.payout_type, o.payout_value, o.payout_auto,
                       o.allow_rebills, o.capping_limit, o.capping_timezone, o.alt_offer_id,
                       o.notes, o.state, o.created_at,
                       og.name as group_name,
                       an.name as affiliate_network_name,
                       cl.id as click_id,
                       cl.ip as click_ip,
                       cl.cost as click_cost,
                       cl.uniq_campaign, cl.uniq_stream, cl.uniq_global,
                       cl.is_bot, cl.is_proxy, cl.pointer_activity,
                       cl.referer as click_referer,
                       cl.landing_at, cl.offer_at,
                       cl.lp_seconds, cl.lp_scroll,
                       CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0 THEN 1 ELSE 0 END as via_landing,
                       (SELECT COUNT(*) FROM pwa_screen_views v WHERE v.click_id = cl.id) as pwa_screen_views,
                       cva.cnt_any, cva.rev_all, cva.rev_sale,
                       cva.cnt_sale, cva.cnt_hold, cva.cnt_rejected, cva.cnt_trash,
                       cva.cnt_registration, cva.cnt_deposit,
                       cva.rev_hold, cva.rev_rejected, cva.rev_trash,
                       cva.rev_registration, cva.rev_deposit,
                       $realInner
                FROM offers o
                LEFT JOIN offer_groups og ON o.group_id = og.id
                LEFT JOIN affiliate_networks an ON an.id = o.affiliate_network_id
                LEFT JOIN clicks cl ON o.id = cl.offer_id $joinCondition
                LEFT JOIN $agg cva ON cva.click_id = cl.id
                $realJoin
                WHERE o.is_archived = 0
            )
            GROUP BY id
        ";
    }

    /**
     * Full landings list with the same counters, keyed on the landing instead
     * of the offer. Run it and feed each row through orbitraComputeDerivedMetrics()
     * with prelander_clicks = clicks (every click row bound to a landing is one
     * landing view), so landing numbers are the same verified math as offers.
     *
     * Row extras after compute: lp_ctr, cr, approve_rate, epc/epv family, cpc/cpv,
     * profit, roi (plus raw sales/leads/rejected/trash/revenue_confirmed/cost).
     */
    function orbitraLandingsWithStatsSql(string $joinCondition, ?string $valueColumn, ?string $realValueColumn = null): string
    {
        $agg = orbitraConversionAggregateSql($valueColumn);
        $realJoin = $realValueColumn !== null
            ? 'LEFT JOIN ' . orbitraRevenueRecordsAggregateSql($realValueColumn) . ' rr ON rr.click_id = cl.id'
            : '';
        // The aggregate runs in the OUTER query, over the subquery's bare
        // real_rev column — the rr alias only exists inside the subquery.
        $realSelect = $realValueColumn !== null ? 'COALESCE(SUM(real_rev), 0)' : '0';
        $realInner = $realValueColumn !== null ? 'rr.real_rev' : 'NULL as real_rev';
        return "
            SELECT id, name, group_id, type, url, state, group_name, config_json,
                   COUNT(click_id) as clicks,
                   COALESCE(SUM(uniq_campaign), 0) as unique_clicks,
                   COALESCE(SUM(uniq_stream), 0) as unique_clicks_stream,
                   COALESCE(SUM(uniq_global), 0) as unique_clicks_global,
                   COUNT(click_id) as visitors,
                   COALESCE(SUM(is_bot), 0) as bots,
                   COALESCE(SUM(CASE WHEN pointer_activity = 0 THEN 1 ELSE 0 END), 0) as possible_bots,
                   COALESCE(SUM(is_proxy), 0) as proxies,
                   COALESCE(SUM(CASE WHEN click_referer IS NULL OR click_referer = '' THEN 1 ELSE 0 END), 0) as empty_referrers,
                   AVG(CASE WHEN landing_at IS NOT NULL AND offer_at IS NOT NULL
                       THEN CAST(strftime('%s', offer_at) - strftime('%s', landing_at) AS REAL) END) as avg_lp_seconds,
                   AVG(lp_seconds) as avg_lp_dwell,
                   AVG(lp_scroll) as avg_lp_scroll,
                   COALESCE(SUM(CASE WHEN lp_seconds IS NOT NULL THEN 1 ELSE 0 END), 0) as lp_dwell_samples,
                   COALESCE(SUM(CASE WHEN lp_seconds IS NOT NULL AND lp_seconds < 5 THEN 1 ELSE 0 END), 0) as lp_bounces,
                   -- Honest LP clicks only: a landing row whose visitor
                   -- actually left through the offer link (offer_at recorded).
                   -- The pre-bound offer_id of legacy 'before' streams says
                   -- nothing about the CTA.
                   COALESCE(SUM(CASE WHEN offer_at IS NOT NULL THEN 1 ELSE 0 END), 0) as lp_clicks,
                   COALESCE(SUM(CASE WHEN offer_at IS NOT NULL THEN 1 ELSE 0 END), 0) as real_lp_clicks,
                   COALESCE(SUM(CASE WHEN offer_at IS NOT NULL THEN 1 ELSE 0 END), 0) as real_offer_clicks,
                   COALESCE(SUM(CASE WHEN pwa_intent_at IS NOT NULL THEN 1 ELSE 0 END), 0) as pwa_intents,
                   COALESCE(SUM(CASE WHEN pwa_install_at IS NOT NULL THEN 1 ELSE 0 END), 0) as pwa_installs,
                   COALESCE(SUM(CASE WHEN pwa_install_at IS NOT NULL AND is_bot = 0 THEN 1 ELSE 0 END), 0) as pwa_installs_real,
                   COALESCE(SUM(COALESCE(pwa_open_count, 0)), 0) as pwa_opens,
                   COALESCE(SUM(CASE WHEN push_subscribed_at IS NOT NULL THEN 1 ELSE 0 END), 0) as push_subscribed,
                   COALESCE(SUM(pwa_screen_views), 0) as pwa_screen_views,
                   COALESCE(SUM(cnt_any), 0) as conversions,
                   COALESCE(SUM(rev_all), 0) as revenue,
                   COALESCE(SUM(rev_sale), 0) as revenue_confirmed,
                   COALESCE(SUM(cnt_sale), 0) as sales,
                   COALESCE(SUM(cnt_hold), 0) as leads,
                   COALESCE(SUM(cnt_rejected), 0) as rejected,
                   COALESCE(SUM(cnt_trash), 0) as trash,
                   COALESCE(SUM(cnt_registration), 0) as registrations,
                   COALESCE(SUM(cnt_deposit), 0) as deposits,
                   COALESCE(SUM(rev_hold), 0) as revenue_hold,
                   COALESCE(SUM(rev_rejected), 0) as revenue_rejected,
                   COALESCE(SUM(rev_trash), 0) as revenue_trash,
                   COALESCE(SUM(rev_registration), 0) as revenue_registration,
                   COALESCE(SUM(rev_deposit), 0) as revenue_deposit,
                   COALESCE(SUM(click_cost), 0) as cost,
                   $realSelect as real_revenue,
                   MAX(click_created) as last_event
            FROM (
                SELECT l.id, l.name, l.group_id, l.type, l.url, l.state, l.config_json,
                       lg.name as group_name,
                       cl.id as click_id,
                       cl.ip as click_ip,
                       cl.cost as click_cost,
                       cl.created_at as click_created,
                       cl.uniq_campaign, cl.uniq_stream, cl.uniq_global,
                       cl.is_bot, cl.is_proxy, cl.pointer_activity,
                       cl.referer as click_referer,
                       cl.landing_at, cl.offer_at,
                       cl.lp_seconds, cl.lp_scroll,
                       cl.pwa_intent_at, cl.pwa_install_at, cl.pwa_open_count,
                       cl.push_subscribed_at,
                       (SELECT COUNT(*) FROM pwa_screen_views v WHERE v.click_id = cl.id) as pwa_screen_views,
                       CASE WHEN (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1) THEN 1 ELSE 0 END as offer_clicked,
                       cva.cnt_any, cva.rev_all, cva.rev_sale,
                       cva.cnt_sale, cva.cnt_hold, cva.cnt_rejected, cva.cnt_trash,
                       cva.cnt_registration, cva.cnt_deposit,
                       cva.rev_hold, cva.rev_rejected, cva.rev_trash,
                       cva.rev_registration, cva.rev_deposit,
                       $realInner
                FROM landings l
                LEFT JOIN landing_groups lg ON l.group_id = lg.id
                LEFT JOIN clicks cl ON l.id = cl.landing_id $joinCondition
                LEFT JOIN $agg cva ON cva.click_id = cl.id
                $realJoin
                WHERE l.is_archived = 0
            )
            GROUP BY id
        ";
    }

    /**
     * Derive every Keitaro ratio and metric from the raw counters.
     */
    function orbitraComputeDerivedMetrics(array $raw): array
    {
        $clicks          = (int) ($raw['clicks'] ?? 0);
        $uniqueClicks    = (int) ($raw['unique_clicks'] ?? 0);
        // Callers that don't distinguish the two funnels (legacy raw arrays)
        // pass only a hit count — there clicks IS visitors.
        $visitors        = (int) ($raw['visitors'] ?? $clicks);
        $uniqueStream    = (int) ($raw['unique_clicks_stream'] ?? $uniqueClicks);
        $uniqueGlobal    = (int) ($raw['unique_clicks_global'] ?? $uniqueClicks);
        $bots            = (int) ($raw['bots'] ?? 0);
        $possibleBots    = (int) ($raw['possible_bots'] ?? 0);
        $proxies         = (int) ($raw['proxies'] ?? 0);
        $emptyReferrers  = (int) ($raw['empty_referrers'] ?? 0);

        // Funnel volumes are deliberately distinct. A landing view is the
        // incoming visit; an LP click is the later CTA transition to an offer.
        // `prelander_clicks` is the legacy raw name for landing views.
        $lpViews         = (int) ($raw['prelander_clicks'] ?? $raw['lp_views'] ?? $clicks);
        // lp_clicks/offer_clicks are the HONEST funnel (see the SQL providers):
        // an LP click only counts once the visitor actually left through the
        // offer link (offer_at recorded), and clicks left the SQL layer as
        // offer hits — direct-to-offer visits plus completed landing
        // transitions. The real_* columns carry the same numbers under their
        // v1.4.0 names so saved column layouts keep resolving.
        $lpClicks        = (int) ($raw['lp_clicks'] ?? $raw['offer_clicks'] ?? 0);
        $offerClicks     = (int) ($raw['offer_clicks'] ?? $lpClicks);
        $realLpClicks    = (int) ($raw['real_lp_clicks'] ?? $lpClicks);
        $realOfferClicks = (int) ($raw['real_offer_clicks'] ?? $clicks);
        // PWA funnel (core/PwaLanding.php): the install columns are written by
        // the pixel beacon with a NULL-guard, so they are honest per click.
        // pwa_open_count is a throttled counter, not a flag.
        $pwaIntents      = (int) ($raw['pwa_intents'] ?? 0);
        $pwaInstalls     = (int) ($raw['pwa_installs'] ?? 0);
        $pwaInstallsReal = (int) ($raw['pwa_installs_real'] ?? 0);
        $pwaOpens        = (int) ($raw['pwa_opens'] ?? 0);
        $pushSubscribed  = (int) ($raw['push_subscribed'] ?? 0);
        // Landing dwell (the /pixel.gif?action=lp beacon). Only visits whose
        // page ran the timer report anything, so the sample count travels with
        // the average — an average over three visits is not a verdict.
        $lpDwellSamples  = (int) ($raw['lp_dwell_samples'] ?? 0);
        $lpBounces       = (int) ($raw['lp_bounces'] ?? 0);
        $lpScrollSamples = $lpDwellSamples;
        $lpDwellSeconds  = ($raw['avg_lp_dwell'] ?? null) !== null
            ? round((float) $raw['avg_lp_dwell'], 1) : null;
        // Keitaro: EPC = revenue ÷ clicks, CPC = cost ÷ clicks — over all
        // clicks, not LP clicks, so the numbers match a Keitaro report.
        $clickDenominator = $clicks;

        $conversions     = (int) ($raw['conversions'] ?? 0);
        $purchases       = (int) ($raw['purchases'] ?? $raw['sales'] ?? 0);
        $holds           = (int) ($raw['holds'] ?? $raw['leads'] ?? 0);
        $rejected        = (int) ($raw['rejected'] ?? 0);
        $trash           = (int) ($raw['trash'] ?? 0);
        $registrations   = (int) ($raw['registrations'] ?? $raw['cnt_registration'] ?? 0);
        $deposits        = (int) ($raw['deposits'] ?? $raw['cnt_deposit'] ?? 0);

        $cost            = (float) ($raw['cost'] ?? 0);
        $revenue         = (float) ($raw['revenue'] ?? 0);
        $revConfirmed    = (float) ($raw['revenue_confirmed'] ?? $raw['rev_sale'] ?? 0);
        $revHold         = (float) ($raw['revenue_hold'] ?? $raw['rev_hold'] ?? 0);
        $revRejected     = (float) ($raw['revenue_rejected'] ?? $raw['rev_rejected'] ?? 0);
        $revTrash        = (float) ($raw['revenue_trash'] ?? $raw['rev_trash'] ?? 0);
        $revRegistration = (float) ($raw['revenue_registration'] ?? $raw['rev_registration'] ?? 0);
        $revDeposit      = (float) ($raw['revenue_deposit'] ?? $raw['rev_deposit'] ?? 0);
        $realRevenue     = (float) ($raw['real_revenue'] ?? 0);

        $statused  = $purchases + $holds + $rejected + $trash;
        $exclTrash = $purchases + $holds + $rejected;

        $profit          = $revenue - $cost;
        $profitConfirmed = $revConfirmed - $cost;
        $realProfit      = $realRevenue - $cost;

        $roi          = $cost > 0 ? round(($profit / $cost) * 100, 2) : null;
        $roiConfirmed = $cost > 0 ? round(($profitConfirmed / $cost) * 100, 2) : null;
        $realRoi      = $cost > 0 ? round(($realProfit / $cost) * 100, 2) : null;

        $profitability = $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0;

        return [
            // Traffic & Visits
            'clicks'                  => $clicks,
            'unique_clicks'           => $uniqueClicks,
            'visitors'                => $visitors,
            'unique_clicks_stream'    => $uniqueStream,
            'unique_clicks_global'    => $uniqueGlobal,
            'uc_rate'                 => $clicks > 0 ? round(($uniqueClicks / $clicks) * 100, 2) : 0,
            'uc_rate_stream'          => $clicks > 0 ? round(($uniqueStream / $clicks) * 100, 2) : 0,
            'uc_rate_global'          => $clicks > 0 ? round(($uniqueGlobal / $clicks) * 100, 2) : 0,
            'bots'                    => $bots,
            'bot_rate'                => $clicks > 0 ? round(($bots / $clicks) * 100, 2) : 0,
            // Behavioural hint (see the SQL providers): an explicitly measured
            // absence of pointer activity. Not a bot verdict, no rate — the
            // denominator (measured visits) is not this row's visitors.
            'possible_bots'           => $possibleBots,
            'proxies'                 => $proxies,
            'empty_referrers'         => $emptyReferrers,

            // Landing Pages
            'lp_views'                => $lpViews,
            'prelander_clicks'        => $lpViews,
            'lp_clicks'               => $lpClicks,
            'offer_clicks'            => $offerClicks,
            // LP CTR is a landing-funnel metric: with no landing in the chain
            // there is no CTA to measure, so it is null (rendered as a dash),
            // never a made-up 0% or 100%.
            'lp_ctr'                  => $lpViews > 0 ? round(($lpClicks / $lpViews) * 100, 2) : null,
            // Same CTR over the honest transitions only (offer_at recorded).
            'real_lp_clicks'          => $realLpClicks,
            'real_offer_clicks'       => $realOfferClicks,
            'real_lp_ctr'             => $lpViews > 0 ? round(($realLpClicks / $lpViews) * 100, 2) : null,
            // PWA funnel. The denominator of pwa_install_rate is the row's
            // whole click count, so in a group-by-landing view of a PWA
            // landing it IS view→install. Rows with zero installs render
            // null (dash) — same honesty rule as lp_ctr.
            'pwa_intents'             => $pwaIntents,
            'pwa_installs'            => $pwaInstalls,
            'real_pwa_installs'       => $pwaInstallsReal,
            'pwa_opens'               => $pwaOpens,
            'pwa_install_rate'        => $clicks > 0 && $pwaInstallsReal > 0 ? round(($pwaInstallsReal / $clicks) * 100, 2) : null,
            // Push base funnel (own VAPID): clicks whose visitor accepted the
            // notification prompt and stored a subscription.
            'push_subscribed'         => $pushSubscribed,
            // Conversion popup funnel (Settings → Plugins). CTR denominator is
            // popup_shown — visitors the popup actually rendered for — not
            // clicks; null when nothing was shown yet (dash, like lp_ctr).
            'popup_shown'             => (int) ($raw['popup_shown'] ?? 0),
            'popup_clicked'           => (int) ($raw['popup_clicked'] ?? 0),
            'popup_closed'            => (int) ($raw['popup_closed'] ?? 0),
            'popup_ctr'               => ($raw['popup_shown'] ?? 0) > 0
                                          ? round(((int) ($raw['popup_clicked'] ?? 0) / (int) $raw['popup_shown']) * 100, 2)
                                          : null,
            'popup_conversions'       => (int) ($raw['popup_conversions'] ?? 0),
            // Per-screen funnel (renderer v16): raw 1:N view count summed by
            // the SQL builders — no derived ratio on top, the views carry
            // their own semantics (a click legitimately contributes several).
            'pwa_screen_views'        => (int) ($raw['pwa_screen_views'] ?? 0),
            // Average landing→offer time, human-formatted ("1m 12s").
            'time_since_lp_click'     => self_fmtLpSeconds($raw['avg_lp_seconds'] ?? null),
            // Time actually spent on the landing — measured for EVERY visitor,
            // the ones who never pressed the offer button included (the
            // /pixel.gif?action=lp beacon). time_since_lp_click cannot see
            // those, which is why a landing nobody engages with used to report
            // nothing at all instead of "3s".
            'time_on_lp'              => self_fmtLpSeconds($raw['avg_lp_dwell'] ?? null),
            'lp_dwell_seconds'        => $lpDwellSeconds,
            // Deepest scroll reached, averaged. "3s / 8 %" and "3s / 100 %" are
            // different verdicts on the same page.
            'lp_scroll_depth'         => $lpScrollSamples > 0 && ($raw['avg_lp_scroll'] ?? null) !== null
                                          ? round((float) $raw['avg_lp_scroll'], 1) : null,
            // Share of measured visits shorter than 5 seconds. The denominator
            // is measured visits, not clicks: a redirect landing on someone
            // else's domain (and every bot that never runs JS) reports no time
            // at all, and counting those as engaged would flatter every page.
            'lp_measured'             => $lpDwellSamples,
            'lp_bounce_rate'          => $lpDwellSamples > 0
                                          ? round(($lpBounces / $lpDwellSamples) * 100, 2) : null,

            // Conversions & Events
            'conversions'             => $conversions,
            'purchases'               => $purchases,
            'sales'                   => $purchases,
            'holds'                   => $holds,
            'leads'                   => $holds,
            'registrations'           => $registrations,
            'deposits'                => $deposits,
            'rejected'                => $rejected,
            'trash'                   => $trash,
            'approve_rate'            => $statused > 0 ? round(($purchases / $statused) * 100, 2) : 0,
            'approve_rate_excl_trash' => $exclTrash > 0 ? round(($purchases / $exclTrash) * 100, 2) : 0,

            // Conversion Rates (CR)
            'cr'                      => $clicks > 0 ? round(($conversions / $clicks) * 100, 2) : 0,
            'cr_all'                  => $clicks > 0 ? round(($conversions / $clicks) * 100, 2) : 0,
            'cr_sales'                => $clicks > 0 ? round(($purchases / $clicks) * 100, 2) : 0,
            'cr_holds'                => $clicks > 0 ? round(($holds / $clicks) * 100, 2) : 0,
            'cr_leads'                => $clicks > 0 ? round(($holds / $clicks) * 100, 2) : 0,
            'cr_registrations'        => $clicks > 0 ? round(($registrations / $clicks) * 100, 2) : 0,
            'cr_deposits'             => $clicks > 0 ? round(($deposits / $clicks) * 100, 2) : 0,
            'cr_regs_to_deps'         => $registrations > 0 ? round(($deposits / $registrations) * 100, 2) : 0,
            'ucr'                     => $uniqueClicks > 0 ? round(($registrations / $uniqueClicks) * 100, 2) : 0,

            // Financial
            'cost'                    => round($cost, 2),
            'revenue'                 => round($revenue, 2),
            'revenue_all'             => round($revenue, 2),
            'revenue_confirmed'       => round($revConfirmed, 2),
            'revenue_hold'            => round($revHold, 2),
            'revenue_rejected'        => round($revRejected, 2),
            'revenue_trash'           => round($revTrash, 2),
            'revenue_registration'    => round($revRegistration, 2),
            'revenue_deposit'         => round($revDeposit, 2),
            'real_revenue'            => round($realRevenue, 2),

            'profit'                  => round($profit, 2),
            'profit_all'              => round($profit, 2),
            'profit_confirmed'        => round($profitConfirmed, 2),
            'real_profit'             => round($realProfit, 2),
            'profitability'           => $profitability,

            'roi'                     => $roi,
            'roi_all'                 => $roi,
            'roi_confirmed'           => $roiConfirmed,
            'real_roi'                => $realRoi,

            // Unit Economics
            'epc'                     => $clickDenominator > 0 ? round($revenue / $clickDenominator, 4) : 0,
            'epc_all'                 => $clickDenominator > 0 ? round($revenue / $clickDenominator, 4) : 0,
            'uepc'                    => $uniqueClicks > 0 ? round($revenue / $uniqueClicks, 4) : 0,
            'uepc_all'                => $uniqueClicks > 0 ? round($revenue / $uniqueClicks, 4) : 0,
            'epc_confirmed'           => $clickDenominator > 0 ? round($revConfirmed / $clickDenominator, 4) : 0,
            'uepc_confirmed'          => $uniqueClicks > 0 ? round($revConfirmed / $uniqueClicks, 4) : 0,
            'epc_hold'                => $clickDenominator > 0 ? round($revHold / $clickDenominator, 4) : 0,
            'uepc_hold'               => $uniqueClicks > 0 ? round($revHold / $uniqueClicks, 4) : 0,
            'epc_registration'        => $clickDenominator > 0 ? round($revRegistration / $clickDenominator, 4) : 0,
            'uepc_registration'       => $uniqueClicks > 0 ? round($revRegistration / $uniqueClicks, 4) : 0,

            'cpc'                     => $clickDenominator > 0 ? round($cost / $clickDenominator, 4) : 0,
            'ucpc'                    => $uniqueClicks > 0 ? round($cost / $uniqueClicks, 4) : 0,
            // CPV/EPV are over ALL inbound visits ($visitors). Since clicks
            // are all hits again (Keitaro), they equal CPC/EPC on the SQL
            // surfaces; kept as separate keys for saved column layouts.
            'cpv'                     => $visitors > 0 ? round($cost / $visitors, 4) : 0,
            'epv'                     => $visitors > 0 ? round($revenue / $visitors, 4) : 0,
            'epv_confirmed'           => $visitors > 0 ? round($revConfirmed / $visitors, 4) : 0,
            // eCPC — plain cost per click (identical to CPC).
            'ecpc'                    => $clicks > 0 ? round($cost / $clicks, 4) : 0,

            'cpa'                     => $conversions > 0 ? round($cost / $conversions, 2) : 0,
            'cps'                     => $purchases > 0 ? round($cost / $purchases, 2) : 0,
            'cpl'                     => $holds > 0 ? round($cost / $holds, 2) : 0,
            'cpr'                     => $registrations > 0 ? round($cost / $registrations, 2) : 0,
            'cpd'                     => $deposits > 0 ? round($cost / $deposits, 2) : 0,

            // eCPM: revenue from lead/reg + sale/dep conversions per 1000 clicks
            // (excludes rejected and trash).
            'ecpm'                    => $clicks > 0 ? round((($revHold + $revRegistration + $revConfirmed + $revDeposit) / $clicks) * 1000, 2) : 0,
            'ecpm_all'                => $clicks > 0 ? round(($profit / $clicks) * 1000, 2) : 0,
            'ecpm_confirmed'          => $clicks > 0 ? round(($profitConfirmed / $clicks) * 1000, 2) : 0,

            'earnings_per_conv'       => $conversions > 0 ? round($revenue / $conversions, 2) : 0,
            'ec_all'                  => $conversions > 0 ? round($revenue / $conversions, 2) : 0,
            'ec_confirmed'            => $purchases > 0 ? round($revConfirmed / $purchases, 2) : 0,
        ];
    }
}

if (!function_exists('orbitraSafePagePredicate')) {

/**
 * Per-row SQL deciding whether a click counts towards reports, resolved from
 * each campaign's own "Exclude Safe Page clicks from reports" setting.
 *
 * This replaces orbitraSafePageExclusionNeeded(), which answered a single
 * global yes/no: it counted cloak streams on active campaigns and never read
 * exclude_safe_from_reports at all, so it returned true whenever cloaking
 * existed anywhere in the account. One campaign with the box ticked filtered
 * every other campaign's numbers, and unticking it changed nothing anywhere.
 *
 * A click counts when it is money-side, OR when its campaign is not in the
 * excluding set. The set is a subquery rather than an id list built in PHP: no
 * stale snapshot, and no new bind parameters - getDashboardFilters has been
 * broken before by a placeholder arriving in a branch that did not own the
 * parameter list. It is uncorrelated, so SQLite materialises it once per query.
 *
 * Resolution rules:
 *   - a cloak stream with the flag explicitly false -> include every hit
 *   - the key absent -> exclude, because the checkbox renders ticked by default
 *   - several cloak streams disagreeing -> exclude wins
 *   - no cloak stream -> include, since Direct / Landing+Offer / Action streams
 *     have no safe page and therefore nothing to exclude
 *
 * COALESCE on is_safe_page, not "= 0": a NULL (pre-v38 rows on a half-migrated
 * DB, or any writer that leaves the column unset) is money-side traffic, and in
 * SQLite "is_safe_page = 0" drops NULL rows silently.
 *
 * @param string $prefix Table alias including the dot, e.g. 'cl.' or 'clicks.'
 */
function orbitraSafePageExcludingCampaignsSql(): string
{
    return "SELECT s.campaign_id FROM streams s
                WHERE s.schema_type = 'cloak'
                  AND s.campaign_id IS NOT NULL
                  AND s.schema_custom_json IS NOT NULL
                  AND s.schema_custom_json != '' AND s.schema_custom_json != '{}'
                  AND COALESCE(
                        CASE WHEN json_valid(s.schema_custom_json)
                             THEN json_extract(s.schema_custom_json, '\$.exclude_safe_from_reports')
                             ELSE NULL END,
                        1) NOT IN (0, 'false', '0')";
}

function orbitraSafePagePredicate(string $prefix = ''): string
{
    return "(COALESCE({$prefix}is_safe_page, 0) = 0 OR COALESCE({$prefix}campaign_id, -1) NOT IN ("
        . orbitraSafePageExcludingCampaignsSql() . "))";
}

/**
 * The same report rule over the FROZEN rollup rows: safe hits live in their
 * own bucket rows (is_safe key column), so the predicate stays a plain WHERE.
 */
function orbitraSafePagePredicateStats(string $prefix = ''): string
{
    return "({$prefix}is_safe = 0 OR COALESCE({$prefix}campaign_id, -1) NOT IN ("
        . orbitraSafePageExcludingCampaignsSql() . "))";
}
}

// ---- Report-local day → UTC range helpers -----------------------------------
//
// The report surfaces used to filter clicks with date(created_at, tz) >= date(?)…
// A function over the column defeats every (campaign_id, created_at) index, so
// on aged databases the whole campaign history was scanned for every request.
// These helpers translate a report-local day into the UTC string bounds the
// stored clicks.created_at ('YYYY-MM-DD HH:MM:SS', always UTC) can be compared
// against directly, keeping results identical to the old expressions.

if (!function_exists('orbitraTzOffsetSeconds')) {
    /** '+03:00' / '-05:30' / '+00:00' → seconds east of UTC (0 on garbage). */
    function orbitraTzOffsetSeconds(string $dbTzOffset): int
    {
        if (!preg_match('/^([+-])(\d{2}):(\d{2})$/', $dbTzOffset, $m)) {
            return 0;
        }
        $sign = $m[1] === '-' ? -1 : 1;
        return $sign * ((int) $m[2] * 3600 + (int) $m[3] * 60);
    }
}

if (!function_exists('orbitraLocalDayBoundsUtc')) {
    /**
     * One report-local day under the fixed $dbTzOffset as a half-open UTC
     * interval [start, end), identical to the old
     * date(created_at, tz) >= date(D)  ⇔  created_at >= start
     * date(created_at, tz) <= date(D)  ⇔  created_at < end(D + 1 day)
     *
     * The offset stays the fixed request-time value the old SQL applied, so a
     * DST change between now and a stored click never flips a row across days.
     *
     * @return array{0:string,1:string} 'Y-m-d H:i:s' UTC bounds. A day that is
     *         not 'Y-m-d' yields bounds matching nothing — the old expression
     *         degraded to NULL and dropped every row the same way.
     */
    function orbitraLocalDayBoundsUtc(?string $localDay, string $dbTzOffset): array
    {
        $matchNothing = ['9999-12-31 00:00:00', '0000-01-01 00:00:00'];
        if ($localDay === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $localDay)) {
            return $matchNothing;
        }
        $day = DateTime::createFromFormat('Y-m-d|', $localDay, new DateTimeZone('UTC'));
        if ($day === false) {
            return $matchNothing;
        }
        $start = $day->getTimestamp() - orbitraTzOffsetSeconds($dbTzOffset);
        return [gmdate('Y-m-d H:i:s', $start), gmdate('Y-m-d H:i:s', $start + 86400)];
    }
}

if (!function_exists('orbitraLocalDayLowerBoundSql')) {
    /** `col >= '<start UTC>'` for the local day — the >= date(?) replacement. */
    function orbitraLocalDayLowerBoundSql(string $column, ?string $localDay, string $dbTzOffset): string
    {
        [$start] = orbitraLocalDayBoundsUtc($localDay, $dbTzOffset);
        return "$column >= '$start'";
    }
}

if (!function_exists('orbitraLocalDayUpperBoundSql')) {
    /** `col < '<end UTC>'` for the local day — the <= date(?) replacement. */
    function orbitraLocalDayUpperBoundSql(string $column, ?string $localDay, string $dbTzOffset): string
    {
        [, $end] = orbitraLocalDayBoundsUtc($localDay, $dbTzOffset);
        return "$column < '$end'";
    }
}

if (!function_exists('orbitraDashboardAnchorDay')) {
    /**
     * The local anchor day a dashboard preset compared clicks against
     * (date('now', …modifiers…, tz) in the old SQL). The modifiers apply to
     * the UTC 'now' value in SQLite's left-to-right order and the fixed tz
     * offset is applied only at the end, when the moment truncates to a day —
     * computing it any other way shifts this_week/this_month at week and
     * month edges.
     *
     * @return string|null 'Y-m-d' local day, null for presets without a date
     *         condition ('all' and anything unknown — the old switch skipped
     *         those too).
     */
    function orbitraDashboardAnchorDay(string $preset, string $dbTzOffset, ?int $now = null): ?string
    {
        // $now is injectable so the chart axis (core/DashboardChart.php) and
        // its tests share this exact arithmetic instead of copying it.
        $now = $now ?? time();
        switch ($preset) {
            case 'today':
                $t = $now;
                break;
            case 'yesterday':
                $t = $now - 86400;
                break;
            case 'this_week':
                // 'weekday 1' advances strictly forward to Monday on the UTC
                // timeline (0 = Sunday … 6 = Saturday, same as gmdate('w')),
                // then '-7 days' — last Monday.
                $w = (int) gmdate('w', $now);
                $t = $now + (((1 - $w + 7) % 7) - 7) * 86400;
                break;
            case 'this_month':
                // 'start of month' truncates the UTC moment, then tz shifts.
                $t = DateTime::createFromFormat('Y-m-d|', gmdate('Y-m-01', $now), new DateTimeZone('UTC'))
                    ->getTimestamp();
                break;
            case 'last_7_days':
                $t = $now - 7 * 86400;
                break;
            case 'last_30_days':
                $t = $now - 30 * 86400;
                break;
            default:
                return null;
        }
        return gmdate('Y-m-d', $t + orbitraTzOffsetSeconds($dbTzOffset));
    }
}

if (!function_exists('orbitraDashboardDateCondition')) {
    /**
     * The WHERE fragment getDashboardFilters() filters clicks by, for one
     * dashboard preset or a custom local-day range. This is the whole
     * production date logic in one testable place.
     *
     * Semantics mirror v1.6.2 exactly: today/yesterday select EXACTLY one
     * local day (an equality then, a half-open UTC range now), the week /
     * month / N-day presets keep only the lower bound (future-dated clicks
     * stayed inside those reports then and still do), custom keeps per-end
     * bounds. A day that is not 'Y-m-d' matches nothing — SQLite's date()
     * returned NULL and dropped every row the same way.
     *
     * @return array{0:string,1:array} SQL fragment ('' when the preset adds
     *         no date condition) and bound parameters (always [] — the
     *         bounds are PHP-computed literals).
     */
    function orbitraDashboardDateCondition(string $column, string $date_range, ?string $custom_from, ?string $custom_to, string $dbTzOffset): array
    {
        switch ($date_range) {
            case 'today':
            case 'yesterday':
                [$start, $end] = orbitraLocalDayBoundsUtc(
                    orbitraDashboardAnchorDay($date_range, $dbTzOffset),
                    $dbTzOffset
                );
                return ["$column >= '$start' AND $column < '$end'", []];
            case 'this_week':
            case 'last_7_days':
            case 'this_month':
            case 'last_30_days':
                [$start] = orbitraLocalDayBoundsUtc(
                    orbitraDashboardAnchorDay($date_range, $dbTzOffset),
                    $dbTzOffset
                );
                return ["$column >= '$start'", []];
            case 'custom':
                $conds = [];
                if ($custom_from) {
                    $conds[] = orbitraLocalDayLowerBoundSql($column, $custom_from, $dbTzOffset);
                }
                if ($custom_to) {
                    $conds[] = orbitraLocalDayUpperBoundSql($column, $custom_to, $dbTzOffset);
                }
                return [implode(' AND ', $conds), []];
        }
        return ['', []];
    }
}

// ---- ТЗ 2.1: the raw/rollup seam ----------------------------------------------
//
// stats_frozen_through_hour is the last UTC hour fully folded into
// stats_place_country / stats_device. Reports read raw clicks at or after
// the seam and the rollups below it; the freeze cron is the only writer of
// the watermark, so a report's two halves can never overlap or gap.

if (!function_exists('orbitraStatsSeamUtc')) {
    /** Start of the first raw UTC hour ('Y-m-d H:i:s'), or null when nothing is frozen. */
    function orbitraStatsSeamUtc(PDO $pdo): ?string
    {
        static $seam = false;
        if ($seam !== false) {
            return $seam === null ? null : $seam;
        }
        try {
            $wm = (int) $pdo->query("SELECT value FROM settings WHERE key = 'stats_frozen_through_hour'")->fetchColumn();
        } catch (\Throwable $e) {
            $wm = 0;
        }
        $seam = $wm > 0 ? gmdate('Y-m-d H:i:s', ($wm + 1) * 3600) : null;
        return $seam;
    }
}

if (!function_exists('orbitraStatsSeamHour')) {
    /** The watermark as an epoch hour (0 = nothing frozen). */
    function orbitraStatsSeamHour(PDO $pdo): int
    {
        try {
            return (int) $pdo->query("SELECT value FROM settings WHERE key = 'stats_frozen_through_hour'")->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('orbitraDashboardPeriodHoursUtc')) {
    /**
     * A dashboard preset/custom period as a half-open UTC-hour interval,
     * derived from the SAME anchors as orbitraDashboardDateCondition so a
     * seam split cannot disagree with the raw-only bounds.
     *
     * @return array{0: ?int, 1: ?int} [fromHour, toHour) — null bound = open.
     */
    function orbitraDashboardPeriodHoursUtc(string $date_range, ?string $custom_from, ?string $custom_to, string $dbTzOffset): array
    {
        switch ($date_range) {
            case 'today':
            case 'yesterday':
                [$start, $end] = orbitraLocalDayBoundsUtc(
                    orbitraDashboardAnchorDay($date_range, $dbTzOffset),
                    $dbTzOffset
                );
                return [(int) (strtotime($start . ' UTC') / 3600), (int) (strtotime($end . ' UTC') / 3600)];
            case 'this_week':
            case 'last_7_days':
            case 'this_month':
            case 'last_30_days':
                [$start] = orbitraLocalDayBoundsUtc(
                    orbitraDashboardAnchorDay($date_range, $dbTzOffset),
                    $dbTzOffset
                );
                return [(int) (strtotime($start . ' UTC') / 3600), null];
            case 'custom':
                $from = null;
                $to = null;
                if ($custom_from) {
                    [$start] = orbitraLocalDayBoundsUtc($custom_from, $dbTzOffset);
                    $from = (int) (strtotime($start . ' UTC') / 3600);
                }
                if ($custom_to) {
                    [, $end] = orbitraLocalDayBoundsUtc($custom_to, $dbTzOffset);
                    $to = (int) (strtotime($end . ' UTC') / 3600);
                }
                return [$from, $to];
        }
        return [null, null];
    }
}

if (!function_exists('orbitraDashboardMetricsSqlSeam')) {
    /**
     * The dashboard card aggregate ACROSS the raw/rollup seam: the raw half
     * clamped to created_at >= seam, the frozen half from
     * stats_place_country, merged by an outer SUM. Column names match the
     * raw card SQL (orbitraDashboardMetricsSql) so
     * orbitraComputeDerivedMetrics runs unchanged; averages travel as sum/cnt
     * pairs on BOTH halves, money comes back from the rollup in micro units
     * divided by 1e6.
     *
     * @param string $rawWhere    the dashboard WHERE over cl.* (dates may go
     *                            below the seam — the raw half is clamped).
     * @param string $frozenWhere the same filters expressed over the rollup
     *                            (campaign/scope/safe/hours), empty ALLOWED.
     */
    function orbitraDashboardMetricsSqlSeam(
        ?string $valueColumn,
        ?string $realRevenueColumn,
        string $seamUtc,
        string $rawWhere,
        string $frozenWhere,
        string $uniqMode = 'global',
        ?string $periodFmt = null,
        string $tzModifier = '+00:00'
    ): string {
        $uniqCol = $uniqMode === 'campaign' ? 'campaign' : 'global';
        $conversionAggregate = orbitraConversionAggregateSql($valueColumn);
        $realJoin = $realRevenueColumn !== null
            ? 'LEFT JOIN ' . orbitraRevenueRecordsAggregateSql($realRevenueColumn) . ' rra ON rra.click_id = cl.id'
            : '';
        $rawReal = $realRevenueColumn !== null ? 'COALESCE(SUM(rra.real_rev), 0)' : '0';

        $clamped = $rawWhere !== ''
            ? $rawWhere . " AND cl.created_at >= '$seamUtc'"
            : "WHERE cl.created_at >= '$seamUtc'";

        // [card column, raw-half expression, frozen-half expression]. The raw
        // half mirrors orbitraDashboardMetricsSql exactly (uniqueness is the
        // insert-time flags — decision 2026-11-21); the frozen half mirrors
        // the freeze writers in core/stats_freeze.php.
        $cols = [
            ['clicks', 'COUNT(cl.id)', 'SUM(clicks)'],
            ['visitors', 'COUNT(cl.id)', 'SUM(clicks)'],
            ['unique_clicks', "COALESCE(SUM(cl.uniq_{$uniqCol}), 0)", "SUM(uniq_{$uniqCol})"],
            ['bots', 'COALESCE(SUM(cl.is_bot), 0)', 'SUM(bots)'],
            ['possible_bots', 'COALESCE(SUM(CASE WHEN cl.pointer_activity = 0 THEN 1 ELSE 0 END), 0)', 'SUM(possible_bots)'],
            ['proxies', 'COALESCE(SUM(cl.is_proxy), 0)', 'SUM(proxies)'],
            ['empty_referrers', "COALESCE(SUM(CASE WHEN COALESCE(cl.referer, '') = '' THEN 1 ELSE 0 END), 0)", 'SUM(empty_referrers)'],
            ['prelander_clicks', 'COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0 THEN 1 ELSE 0 END), 0)', 'SUM(prelander_clicks)'],
            ['lp_clicks', 'COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0 AND cl.offer_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(lp_clicks)'],
            ['offer_clicks', 'COALESCE(SUM(CASE WHEN (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1) THEN 1 ELSE 0 END), 0)', 'SUM(offer_clicks)'],
            ['real_lp_clicks', 'COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0 AND cl.offer_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(real_lp_clicks)'],
            ['real_offer_clicks', 'COALESCE(SUM(CASE WHEN (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1) AND (cl.landing_id IS NULL OR cl.landing_id = 0 OR cl.offer_at IS NOT NULL) THEN 1 ELSE 0 END), 0)', 'SUM(real_offer_clicks)'],
            ['lp_dwell_sum', 'COALESCE(SUM(cl.lp_seconds), 0)', 'SUM(lp_dwell_sum)'],
            ['lp_dwell_cnt', 'COALESCE(SUM(CASE WHEN cl.lp_seconds IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(lp_dwell_cnt)'],
            ['lp_bounces', 'COALESCE(SUM(CASE WHEN cl.lp_seconds IS NOT NULL AND cl.lp_seconds < 5 THEN 1 ELSE 0 END), 0)', 'SUM(lp_bounces)'],
            ['lp_scroll_sum', 'COALESCE(SUM(cl.lp_scroll), 0)', 'SUM(scroll_sum)'],
            ['lp_scroll_cnt', 'COALESCE(SUM(CASE WHEN cl.lp_scroll IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(scroll_cnt)'],
            ['pwa_intents', 'COALESCE(SUM(CASE WHEN cl.pwa_intent_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(pwa_intents)'],
            ['pwa_installs', 'COALESCE(SUM(CASE WHEN cl.pwa_install_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(pwa_installs)'],
            ['pwa_installs_real', 'COALESCE(SUM(CASE WHEN cl.pwa_install_at IS NOT NULL AND cl.is_bot = 0 THEN 1 ELSE 0 END), 0)', 'SUM(pwa_installs_real)'],
            ['pwa_opens', 'COALESCE(SUM(COALESCE(cl.pwa_open_count, 0)), 0)', 'SUM(pwa_opens)'],
            ['pwa_screen_views', 'COALESCE(SUM((SELECT COUNT(*) FROM pwa_screen_views v WHERE v.click_id = cl.id)), 0)', 'SUM(pwa_screen_views)'],
            ['push_subscribed', 'COALESCE(SUM(CASE WHEN cl.push_subscribed_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(push_subscribed)'],
            ['popup_shown', 'COALESCE(SUM(CASE WHEN cl.popup_shown = 1 THEN 1 ELSE 0 END), 0)', 'SUM(popup_shown)'],
            ['popup_clicked', 'COALESCE(SUM(CASE WHEN cl.popup_clicked = 1 THEN 1 ELSE 0 END), 0)', 'SUM(popup_clicked)'],
            ['popup_closed', 'COALESCE(SUM(CASE WHEN cl.popup_closed = 1 THEN 1 ELSE 0 END), 0)', 'SUM(popup_closed)'],
            ['popup_conversions', 'COALESCE(SUM(CASE WHEN cl.popup_clicked = 1 THEN COALESCE(cva.cnt_any, 0) ELSE 0 END), 0)', 'SUM(conv_popup_any)'],
            ['cost', 'COALESCE(SUM(cl.cost), 0)', 'SUM(cost_micro) / 1000000.0'],
            ['conversions', 'COALESCE(SUM(cva.cnt_any), 0)', 'SUM(conv_any)'],
            ['sales', 'COALESCE(SUM(cva.cnt_sale), 0)', 'SUM(conv_sale)'],
            ['leads', 'COALESCE(SUM(cva.cnt_hold), 0)', 'SUM(conv_hold)'],
            ['rejected', 'COALESCE(SUM(cva.cnt_rejected), 0)', 'SUM(conv_rejected)'],
            ['trash', 'COALESCE(SUM(cva.cnt_trash), 0)', 'SUM(conv_trash)'],
            ['registrations', 'COALESCE(SUM(cva.cnt_registration), 0)', 'SUM(conv_registration)'],
            ['deposits', 'COALESCE(SUM(cva.cnt_deposit), 0)', 'SUM(conv_deposit)'],
            ['revenue', 'COALESCE(SUM(cva.rev_all), 0)', 'SUM(rev_all_micro) / 1000000.0'],
            ['revenue_confirmed', 'COALESCE(SUM(cva.rev_sale), 0)', 'SUM(rev_sale_micro) / 1000000.0'],
            ['revenue_hold', 'COALESCE(SUM(cva.rev_hold), 0)', 'SUM(rev_hold_micro) / 1000000.0'],
            ['revenue_rejected', 'COALESCE(SUM(cva.rev_rejected), 0)', 'SUM(rev_rejected_micro) / 1000000.0'],
            ['revenue_trash', 'COALESCE(SUM(cva.rev_trash), 0)', 'SUM(rev_trash_micro) / 1000000.0'],
            ['revenue_registration', 'COALESCE(SUM(cva.rev_registration), 0)', 'SUM(rev_registration_micro) / 1000000.0'],
            ['revenue_deposit', 'COALESCE(SUM(cva.rev_deposit), 0)', 'SUM(rev_deposit_micro) / 1000000.0'],
            ['real_revenue', $rawReal, 'SUM(real_rev_micro) / 1000000.0'],
        ];

        $rawSelects = [];
        $frozenSelects = [];
        $outer = [];
        foreach ($cols as [$name, $rawExpr, $frozenExpr]) {
            $rawSelects[] = "$rawExpr AS $name";
            $frozenSelects[] = "$frozenExpr AS $name";
        }
        // Averages leave the halves as pairs and divide in the outer query —
        // identical to AVG over the union only when both halves agree, which
        // the equivalence test pins.
        $outer['avg_lp_dwell'] = 'COALESCE(SUM(lp_dwell_sum) / NULLIF(SUM(lp_dwell_cnt), 0), 0)';
        $outer['avg_lp_scroll'] = 'COALESCE(SUM(lp_scroll_sum) / NULLIF(SUM(lp_scroll_cnt), 0), 0)';
        $outer['lp_dwell_samples'] = 'COALESCE(SUM(lp_dwell_cnt), 0)';
        foreach ($cols as [$name, , ]) {
            if ($name === 'lp_dwell_sum' || $name === 'lp_dwell_cnt' || $name === 'lp_scroll_sum' || $name === 'lp_scroll_cnt') {
                continue;
            }
            $outer[$name] = "COALESCE(SUM($name), 0)";
        }
        $outerSelects = [];
        foreach ($outer as $name => $expr) {
            $outerSelects[] = "$expr AS $name";
        }

        $frozenCond = $frozenWhere !== '' ? "WHERE $frozenWhere" : '';

        // Optional period bucketing (the chart): the raw half buckets
        // cl.created_at with the tz modifier, the frozen half buckets the
        // hour_utc epoch — whole-hour offsets keep the buckets identical.
        $rawPeriod = '';
        $frozenPeriod = '';
        $groupBy = '';
        if ($periodFmt !== null) {
            $rawPeriod = "strftime('{$periodFmt}', cl.created_at, '{$tzModifier}') AS period, ";
            $frozenPeriod = "strftime('{$periodFmt}', hour_utc * 3600, 'unixepoch', '{$tzModifier}') AS period, ";
            $groupBy = 'GROUP BY period ORDER BY period ASC';
        }

        // NB: SQLite rejects a compound with parenthesised operands inside
        // a FROM subquery (FROM ((SELECT..) UNION ALL (SELECT..)) is a parse
        // error) — the operands stay bare.
        return "SELECT " . ($periodFmt !== null ? 'period, ' : '') . implode(', ', $outerSelects) . "
            FROM (
                SELECT $rawPeriod" . implode(', ', $rawSelects) . "
                 FROM clicks cl
                 LEFT JOIN $conversionAggregate cva ON cva.click_id = cl.id
                 $realJoin
                 $clamped
                UNION ALL
                SELECT $frozenPeriod" . implode(', ', $frozenSelects) . "
                 FROM stats_place_country
                 $frozenCond
            ) $groupBy";
    }
}

if (!function_exists('orbitraCampaignsSeamStatsSql')) {
    /**
     * ТЗ 2.1: per-entity stats across the raw/rollup seam for the resource
     * lists (campaigns / offers / landings / traffic sources). One row per
     * $dim value, the same column names the lists render:
     * the raw half is clamped to the seam (its conditions arrive in
     * $rawJoinCond, the "AND ..." fragment the list already builds over
     * cl.*), the frozen half comes from stats_place_country with $frozenWhere
     * (safe-page predicate + hour bounds; campaign scoping stays in the
     * outer query's WHERE over campaigns). Averages travel as sum/cnt pairs
     * over the union and divide in the outer SELECT.
     */
    function orbitraStatsSeamListSql(
        ?string $valueColumn,
        ?string $realRevenueColumn,
        string $dim,            // 'campaign_id' | 'offer_id' | 'landing_id' | 'source_id'
        array $rawConds,        // WHERE fragments over cl.*, with NAMED placeholders (:r_*)
        array $frozenConds      // WHERE fragments over the rollup, placeholders (:f_*)
    ): string {
        $cvAggregate = orbitraConversionAggregateSql($valueColumn);
        $rrAggregate = $realRevenueColumn !== null
            ? 'LEFT JOIN ' . orbitraRevenueRecordsAggregateSql($realRevenueColumn) . ' rr ON rr.click_id = cl.id'
            : '';
        $rawReal = $realRevenueColumn !== null ? 'COALESCE(SUM(rr.real_rev), 0)' : '0';
        // [column, rawExpr over cl/cv/rr/pv, frozenExpr over stats_place_country]
        $pairs = [
            ['clicks', 'COUNT(cl.id)', 'SUM(clicks)'],
            ['unique_clicks', 'COALESCE(SUM(cl.uniq_campaign), 0)', 'SUM(uniq_campaign)'],
            ['unique_clicks_stream', 'COALESCE(SUM(cl.uniq_stream), 0)', 'SUM(uniq_stream)'],
            ['unique_clicks_global', 'COALESCE(SUM(cl.uniq_global), 0)', 'SUM(uniq_global)'],
            ['bots', 'COALESCE(SUM(cl.is_bot), 0)', 'SUM(bots)'],
            ['possible_bots', 'COALESCE(SUM(CASE WHEN cl.pointer_activity = 0 THEN 1 ELSE 0 END), 0)', 'SUM(possible_bots)'],
            ['proxies', 'COALESCE(SUM(cl.is_proxy), 0)', 'SUM(proxies)'],
            ['empty_referrers', "COALESCE(SUM(CASE WHEN cl.referer IS NULL OR cl.referer = '' THEN 1 ELSE 0 END), 0)", 'SUM(empty_referrers)'],
            ['lp_time_sum', "COALESCE(SUM(CASE WHEN cl.landing_at IS NOT NULL AND cl.offer_at IS NOT NULL THEN CAST(strftime('%s', cl.offer_at) - strftime('%s', cl.landing_at) AS INTEGER) ELSE 0 END), 0)", 'SUM(lp_time_sum)'],
            ['lp_time_cnt', 'COALESCE(SUM(CASE WHEN cl.landing_at IS NOT NULL AND cl.offer_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(lp_time_cnt)'],
            ['lp_dwell_sum', 'COALESCE(SUM(cl.lp_seconds), 0)', 'SUM(lp_dwell_sum)'],
            ['lp_dwell_cnt', 'COALESCE(SUM(CASE WHEN cl.lp_seconds IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(lp_dwell_cnt)'],
            ['lp_bounces', 'COALESCE(SUM(CASE WHEN cl.lp_seconds IS NOT NULL AND cl.lp_seconds < 5 THEN 1 ELSE 0 END), 0)', 'SUM(lp_bounces)'],
            ['lp_scroll_sum', 'COALESCE(SUM(cl.lp_scroll), 0)', 'SUM(scroll_sum)'],
            ['lp_scroll_cnt', 'COALESCE(SUM(CASE WHEN cl.lp_scroll IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(scroll_cnt)'],
            ['prelander_clicks', 'COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0 THEN 1 ELSE 0 END), 0)', 'SUM(prelander_clicks)'],
            ['offer_clicks', 'COALESCE(SUM(CASE WHEN (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1) THEN 1 ELSE 0 END), 0)', 'SUM(offer_clicks)'],
            ['lp_clicks', 'COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0 AND cl.offer_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(lp_clicks)'],
            ['real_lp_clicks', 'COALESCE(SUM(CASE WHEN cl.landing_id IS NOT NULL AND cl.landing_id > 0 AND cl.offer_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(real_lp_clicks)'],
            ['real_offer_clicks', 'COALESCE(SUM(CASE WHEN (cl.offer_id > 0 OR COALESCE(cl.direct_offer, 0) = 1) AND (cl.landing_id IS NULL OR cl.landing_id = 0 OR cl.offer_at IS NOT NULL) THEN 1 ELSE 0 END), 0)', 'SUM(real_offer_clicks)'],
            ['pwa_screen_views', 'COALESCE(SUM(pv.pv_cnt), 0)', 'SUM(pwa_screen_views)'],
            ['pwa_intents', 'COALESCE(SUM(CASE WHEN cl.pwa_intent_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(pwa_intents)'],
            ['pwa_installs', 'COALESCE(SUM(CASE WHEN cl.pwa_install_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(pwa_installs)'],
            ['pwa_installs_real', 'COALESCE(SUM(CASE WHEN cl.pwa_install_at IS NOT NULL AND cl.is_bot = 0 THEN 1 ELSE 0 END), 0)', 'SUM(pwa_installs_real)'],
            ['pwa_opens', 'COALESCE(SUM(COALESCE(cl.pwa_open_count, 0)), 0)', 'SUM(pwa_opens)'],
            ['push_subscribed', 'COALESCE(SUM(CASE WHEN cl.push_subscribed_at IS NOT NULL THEN 1 ELSE 0 END), 0)', 'SUM(push_subscribed)'],
            ['conversions', 'COALESCE(SUM(cv.cnt_any), 0)', 'SUM(conv_any)'],
            ['purchases', 'COALESCE(SUM(cv.cnt_sale), 0)', 'SUM(conv_sale)'],
            ['holds', 'COALESCE(SUM(cv.cnt_hold), 0)', 'SUM(conv_hold)'],
            ['rejected', 'COALESCE(SUM(cv.cnt_rejected), 0)', 'SUM(conv_rejected)'],
            ['trash', 'COALESCE(SUM(cv.cnt_trash), 0)', 'SUM(conv_trash)'],
            ['registrations', 'COALESCE(SUM(cv.cnt_registration), 0)', 'SUM(conv_registration)'],
            ['deposits', 'COALESCE(SUM(cv.cnt_deposit), 0)', 'SUM(conv_deposit)'],
            ['cost', 'COALESCE(SUM(cl.cost), 0)', 'SUM(cost_micro) / 1000000.0'],
            ['revenue', 'COALESCE(SUM(cv.rev_all), 0)', 'SUM(rev_all_micro) / 1000000.0'],
            ['revenue_confirmed', 'COALESCE(SUM(cv.rev_sale), 0)', 'SUM(rev_sale_micro) / 1000000.0'],
            ['revenue_hold', 'COALESCE(SUM(cv.rev_hold), 0)', 'SUM(rev_hold_micro) / 1000000.0'],
            ['revenue_rejected', 'COALESCE(SUM(cv.rev_rejected), 0)', 'SUM(rev_rejected_micro) / 1000000.0'],
            ['revenue_trash', 'COALESCE(SUM(cv.rev_trash), 0)', 'SUM(rev_trash_micro) / 1000000.0'],
            ['revenue_registration', 'COALESCE(SUM(cv.rev_registration), 0)', 'SUM(rev_registration_micro) / 1000000.0'],
            ['revenue_deposit', 'COALESCE(SUM(cv.rev_deposit), 0)', 'SUM(rev_deposit_micro) / 1000000.0'],
            ['real_revenue', $rawReal, 'SUM(real_rev_micro) / 1000000.0'],
        ];
        $rawSelects = [];
        $frozenSelects = [];
        foreach ($pairs as [$name, $rawExpr, $frozenExpr]) {
            $rawSelects[] = "$rawExpr AS $name";
            $frozenSelects[] = "$frozenExpr AS $name";
        }
        $outer = [$dim];
        foreach ($pairs as [$name]) {
            $outer[] = "COALESCE(SUM($name), 0) AS $name";
        }
        $avgSeconds = "COALESCE(SUM(lp_time_sum) * 1.0 / NULLIF(SUM(lp_time_cnt), 0), 0) AS avg_lp_seconds";
        $avgDwell = "COALESCE(SUM(lp_dwell_sum) * 1.0 / NULLIF(SUM(lp_dwell_cnt), 0), 0) AS avg_lp_dwell";
        $avgScroll = "COALESCE(SUM(lp_scroll_sum) * 1.0 / NULLIF(SUM(lp_scroll_cnt), 0), 0) AS avg_lp_scroll";

        // Every value crosses the statement boundary as a NAMED placeholder
        // (:r_* raw half, :f_* frozen half) — nothing from the request is
        // ever interpolated, not even pre-validated literals.
        $rawCond = $rawConds ? 'WHERE ' . implode(' AND ', $rawConds) : '';
        $frozenCond = $frozenConds ? 'WHERE ' . implode(' AND ', $frozenConds) : '';

        return "(SELECT {$dim}, " . implode(', ', $outer) . ", $avgSeconds, $avgDwell, $avgScroll, "
            . "COALESCE(SUM(lp_dwell_cnt), 0) AS lp_dwell_samples
              FROM (
                SELECT cl.{$dim} AS {$dim}, " . implode(', ', $rawSelects) . "
                 FROM clicks cl
                 LEFT JOIN {$cvAggregate} cv ON cv.click_id = cl.id
                 {$rrAggregate}
                 LEFT JOIN (SELECT click_id, COUNT(*) AS pv_cnt FROM pwa_screen_views GROUP BY click_id) pv ON pv.click_id = cl.id
                 $rawCond
                 GROUP BY cl.{$dim}
                UNION ALL
                SELECT {$dim}, " . implode(', ', $frozenSelects) . "
                 FROM stats_place_country
                 $frozenCond
                 GROUP BY {$dim}
              ) GROUP BY {$dim})";
    }
}

if (!function_exists('orbitraStatsSeamCountrySql')) {
    /**
     * Per-country aggregate for the dashboard's "Countries" block — the same
     * two halves as orbitraStatsSeamListSql(), keyed by the ISO code
     * (clicks.country_code raw, stat_dim_country.value frozen). The caller
     * hands in the conditions orbitraStatsSeamListFilters() built (period,
     * safe-page predicate, campaign filter and campaign scope on both halves);
     * $frozenConds null means the whole period sits in the raw window.
     *
     * @param string $uniqMode 'global' across campaigns (the dashboard cards'
     *                         rule: a person in 3 campaigns is ONE unique),
     *                         'campaign' when the view is one campaign.
     */
    function orbitraStatsSeamCountrySql(?string $valueColumn, string $uniqMode, array $rawConds, ?array $frozenConds): string
    {
        $cvAggregate = orbitraConversionAggregateSql($valueColumn);
        $uniq = $uniqMode === 'campaign' ? 'uniq_campaign' : 'uniq_global';
        // [column, rawExpr over cl/cv, frozenExpr over stats_place_country]
        $pairs = [
            ['clicks', 'COUNT(cl.id)', 'SUM(clicks)'],
            ['unique_clicks', "COALESCE(SUM(cl.{$uniq}), 0)", "SUM({$uniq})"],
            ['conversions', 'COALESCE(SUM(cv.cnt_any), 0)', 'SUM(conv_any)'],
            ['cost', 'COALESCE(SUM(cl.cost), 0)', 'SUM(cost_micro) / 1000000.0'],
            ['revenue', 'COALESCE(SUM(cv.rev_all), 0)', 'SUM(rev_all_micro) / 1000000.0'],
        ];
        $rawSelects = [];
        $frozenSelects = [];
        $outer = [];
        foreach ($pairs as [$name, $rawExpr, $frozenExpr]) {
            $rawSelects[] = "$rawExpr AS $name";
            $frozenSelects[] = "$frozenExpr AS $name";
            $outer[] = "COALESCE(SUM($name), 0) AS $name";
        }
        $rawKey = "NULLIF(TRIM(cl.country_code), '')";
        $parts = ["SELECT {$rawKey} AS country_code, " . implode(', ', $rawSelects)
            . " FROM clicks cl"
            . " LEFT JOIN {$cvAggregate} cv ON cv.click_id = cl.id"
            . ($rawConds ? ' WHERE ' . implode(' AND ', $rawConds) : '')
            . " GROUP BY {$rawKey}"];
        if ($frozenConds !== null) {
            $frozenKey = "NULLIF(TRIM(dc.value), '')";
            $parts[] = "SELECT {$frozenKey} AS country_code, " . implode(', ', $frozenSelects)
                . " FROM stats_place_country"
                . " LEFT JOIN stat_dim_country dc ON dc.id = country_id"
                . ($frozenConds ? ' WHERE ' . implode(' AND ', $frozenConds) : '')
                . " GROUP BY {$frozenKey}";
        }
        return "SELECT country_code, " . implode(', ', $outer)
            . " FROM (" . implode(' UNION ALL ', $parts) . ") GROUP BY country_code";
    }
}

if (!function_exists('orbitraStatsSeamListFilters')) {
    /**
     * ТЗ 2.1: the shared seam filters for a resource list. Returns null when
     * the period does not reach past the freeze seam (the list keeps its raw
     * query), otherwise the raw-half conditions (named :r_* placeholders over
     * cl.*), the frozen-half conditions (:f_* over the rollup) and the
     * parameter array for both. Dates may arrive as explicit local days
     * ($dateFrom/$dateTo, pre-validated Y-m-d) or as a dashboard preset
     * ($preset/$customFrom/$customTo); the hour bounds come from the same
     * anchors as the raw-only bounds, so the halves cannot disagree.
     *
     * @return array{raw: string[], frozen: string[], params: array<string,mixed>, from_hour: ?int, to_hour: ?int}|null
     */
    function orbitraStatsSeamListFilters(
        PDO $pdo,
        string $dbTzOffset,
        ?string $dateFrom,
        ?string $dateTo,
        ?string $preset = null,
        ?string $customFrom = null,
        ?string $customTo = null,
        ?int $campaignId = null
    ): ?array {
        $seam = orbitraStatsSeamUtc($pdo);
        if ($seam === null) {
            return null;
        }
        $seamHour = orbitraStatsSeamHour($pdo);
        if ($dateFrom !== null || $dateTo !== null) {
            $fromHour = null;
            $toHour = null;
            if ($dateFrom !== null) {
                [$b] = orbitraLocalDayBoundsUtc($dateFrom, $dbTzOffset);
                $fromHour = (int) (strtotime($b . ' UTC') / 3600);
            }
            if ($dateTo !== null) {
                [, $b] = orbitraLocalDayBoundsUtc($dateTo, $dbTzOffset);
                $toHour = (int) (strtotime($b . ' UTC') / 3600);
            }
        } else {
            [$fromHour, $toHour] = orbitraDashboardPeriodHoursUtc(
                (string) ($preset ?? 'all'),
                $customFrom,
                $customTo,
                $dbTzOffset
            );
        }
        if ($fromHour !== null && $fromHour > $seamHour) {
            return null;   // the whole period is above the seam
        }

        $raw = ['cl.created_at >= :r_seam', orbitraSafePagePredicate('cl.')];
        $frozen = [orbitraSafePagePredicateStats(), 'hour_utc <= :f_seam'];
        $params = [':r_seam' => $seam, ':f_seam' => (string) $seamHour];
        if ($fromHour !== null) {
            $raw[] = 'cl.created_at >= :r_from';
            $frozen[] = 'hour_utc >= :f_from';
            $params[':r_from'] = gmdate('Y-m-d H:i:s', $fromHour * 3600);
            $params[':f_from'] = (string) $fromHour;
        }
        if ($toHour !== null) {
            $raw[] = 'cl.created_at < :r_to';
            $frozen[] = 'hour_utc < :f_to';
            $params[':r_to'] = gmdate('Y-m-d H:i:s', $toHour * 3600);
            $params[':f_to'] = (string) $toHour;
        }
        // The campaign filter and the user's campaign scope bind BOTH halves:
        // the rollup rows carry campaign_id too, and a frozen half left
        // unfiltered counted the other campaigns' old clicks (the dashboard
        // filtered to one campaign, and scoped users seeing statistics of
        // campaigns they were not granted).
        if ($campaignId !== null) {
            $raw[] = 'cl.campaign_id = :r_camp';
            $frozen[] = 'campaign_id = :f_camp';
            $params[':r_camp'] = $campaignId;
            $params[':f_camp'] = $campaignId;
        }
        $scope = orbitraCampaignScope($pdo);
        if ($scope !== null) {
            $scopeIds = array_map('intval', $scope['ids'] ?? []);
            if (!$scopeIds) {
                $raw[] = '1 = 0';   // scoped to nothing
                $frozen[] = '1 = 0';
            } else {
                $raw[] = 'cl.campaign_id IN (' . implode(', ', array_map(fn($i) => ":r_sc{$i}", array_keys($scopeIds))) . ')';
                $frozen[] = 'campaign_id IN (' . implode(', ', array_map(fn($i) => ":f_sc{$i}", array_keys($scopeIds))) . ')';
                foreach ($scopeIds as $i => $sid) {
                    $params[":r_sc{$i}"] = $sid;
                    $params[":f_sc{$i}"] = $sid;
                }
            }
        }
        return ['raw' => $raw, 'frozen' => $frozen, 'params' => $params, 'from_hour' => $fromHour, 'to_hour' => $toHour];
    }
}

// Peak memory of one report row on its way from the query to JSON.
const ORBITRA_REPORT_ROW_BYTES = 12288;

if (!function_exists('orbitraReportRowCap')) {
    /**
     * Most rows one report may return: 100,000, or what fits in this server's
     * memory_limit. Bigger servers get longer reports without a setting.
     */
    function orbitraReportRowCap(): int
    {
        $limit = trim((string) ini_get('memory_limit'));
        $bytes = (int) $limit * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($limit, -1))] ?? 1);
        if ($bytes <= 0) {
            return 100000;   // -1: unlimited
        }
        return max(2000, min(100000, intdiv($bytes - 33554432, ORBITRA_REPORT_ROW_BYTES)));
    }
}
