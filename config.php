<?php
// config.php
// Landing slug/path helpers are needed by the migration below (slug backfill)
// and by the API + index.php path resolution. Safe to load before $pdo exists:
// the functions only touch the database when given a $pdo argument.
require_once __DIR__ . '/core/landing_path.php';
// Stream filter AND/OR combination — shared by every click-matching engine.
require_once __DIR__ . '/core/StreamFilters.php';

$db_file = __DIR__ . '/orbitra_db.sqlite';
// Placeholder only: overridden from the settings table on every request
// (see the override after $runMigrations()), so installs are not stuck on
// this public value. install.sh randomizes it on fresh installs.
$postback_key = 'fd12e72';

try {
    // 5 seconds timeout ensures PHP waits if the database is temporarily locked by another process
    $pdoOptions = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
        // Persistent connection for web workers (TZ_LOAD_PERFORMANCE_2, stage 1).
        // A per-request connection paid 4 disk syncs per click: WAL header,
        // directory, commit and the checkpoint-on-last-close that also DELETED
        // the -wal file, forcing the next request to rebuild it. A kept-open
        // handle skips all of that (measured p50 24 ms -> 3.8 ms on network
        // storage). CLI stays non-persistent: crons are short-lived processes,
        // and the spool worker manages its own WAL/checkpoint state. Replacing
        // the database file under a live php-fpm is therefore forbidden —
        // install.sh stops php-fpm first (see the restore block there).
        PDO::ATTR_PERSISTENT => (PHP_SAPI !== 'cli'),
    ];
    // ORBITRA_DB_TRACE (ТЗ 1.9.7 diagnostics): swap the handle for a tracing
    // decorator. Off by default and free when off — one getenv, no require.
    // See core/db_trace.php for what it logs and why it stays off in
    // production.
    $dbTraceTarget = getenv('ORBITRA_DB_TRACE');
    if ($dbTraceTarget !== false && $dbTraceTarget !== '' && $dbTraceTarget !== '0') {
        require_once __DIR__ . '/core/db_trace.php';
        $pdo = new OrbitraTracePDO("sqlite:" . $db_file, null, null, $pdoOptions);
    } else {
        $pdo = new PDO("sqlite:" . $db_file, null, null, $pdoOptions);
    }

    // A persistent handle can come back carrying a transaction the previous
    // request on this worker abandoned (fatal error, hard timeout). Without
    // this check the request would silently join it and its commit would land
    // half of the dead request's writes too. Roll it back; a failure here must
    // not take the request down — log and continue on a best-effort handle.
    if (PHP_SAPI !== 'cli') {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
                error_log('Orbitra: rolled back a transaction abandoned by an earlier request on this persistent SQLite connection');
            }
        } catch (\Throwable $abandonedTxn) {
            error_log('Orbitra: could not roll back an abandoned transaction on a persistent connection: ' . $abandonedTxn->getMessage());
        }
    }

    // Set busy timeout FIRST so subsequent commands wait instead of failing when
    // the database is locked. The CLI gets far longer than a web request: the
    // every-minute crons (rotation optimiser, postback queue) hold the write
    // lock in bursts, and five seconds was not enough for the certificate
    // worker — three consecutive runs of cli/ssl_installer.php aborted with
    // "database is locked" on a fresh install, leaving a domain whose
    // certificate had already been issued stuck showing "installing". A web
    // request must still fail fast rather than hold a PHP-FPM worker.
    $pdo->exec('PRAGMA busy_timeout = ' . (PHP_SAPI === 'cli' ? 30000 : 5000) . ';');

    try {
        // SQLite journal mode affects the presence of `*.sqlite-wal/*.sqlite-shm` files.
        // WAL improves concurrency dramatically: readers no longer block writers,
        // and multiple processes can access the database simultaneously without the
        // 5-second busy_timeout queue that caused ORB-013 stalls.
        //
        // Override via env (server-level): ORBITRA_SQLITE_JOURNAL_MODE=WAL|DELETE
        //
        // Default is now WAL + NORMAL. DELETE mode is only for filesystems that
        // don't support WAL (some network mounts).
        $journalMode = getenv('ORBITRA_SQLITE_JOURNAL_MODE');
        $journalMode = is_string($journalMode) ? strtoupper(trim($journalMode)) : '';
        if ($journalMode !== 'WAL' && $journalMode !== 'DELETE') {
            $journalMode = 'WAL'; // DEFAULT TO WAL
        }

        // Read current mode first to avoid unnecessary writes.
        // journal_mode is persistent, so we only set it when it differs.
        $currentMode = $pdo->query("PRAGMA journal_mode")->fetchColumn();
        if (strtolower((string) $currentMode) !== strtolower($journalMode)) {
            $pdo->exec("PRAGMA journal_mode = {$journalMode};");
        }
        // WAL works best with NORMAL; DELETE uses FULL (less risk on power loss).
        $pdo->exec("PRAGMA synchronous = " . ($journalMode === 'WAL' ? "NORMAL" : "FULL") . ";");

        // Verify WAL is actually supported. Some filesystems (e.g., some network
        // mounts) fail to enable WAL even though the PRAGMA succeeds. Fall back
        // to DELETE mode in that case.
        if ($journalMode === 'WAL') {
            $actualMode = strtolower((string) $pdo->query("PRAGMA journal_mode")->fetchColumn());
            if ($actualMode !== 'wal') {
                // WAL failed - fall back to DELETE + FULL
                $pdo->exec("PRAGMA journal_mode = DELETE;");
                $pdo->exec("PRAGMA synchronous = FULL;");
            }
        }
    } catch (\Throwable $e) {
        // Ignore if we can't switch mode right now (it's persistent anyway)
    }

    // WAL housekeeping (TZ_LOAD_PERFORMANCE_2, stage 2). The background
    // checkpoint in cli/click_spool_cron.php owns checkpointing, so no web
    // request fdatasyncs the main database inside a click. Two rails:
    //  - wal_autocheckpoint = 10000 pages (~40 MB) on WEB connections only:
    //    a fuse for installs whose cron is dead, far above what the
    //    every-minute worker leaves behind. CLI keeps SQLite's default
    //    (1000) — the spool worker is exactly the background place a
    //    checkpoint belongs. 0 would be wrong: with a dead cron the WAL
    //    would then grow without bound.
    //  - journal_size_limit caps the -wal file after a checkpoint on every
    //    connection, so even a burst cannot leave a huge file behind.
    if (PHP_SAPI !== 'cli') {
        // 1.9.8: ORBITRA_WEB_AUTOCHECKPOINT (stand A/B only; default keeps
        // the shipped 10000-page fuse). The flush policy itself is unchanged.
        $webAutocheckpoint = 10000;
        $webAutocheckpointEnv = getenv('ORBITRA_WEB_AUTOCHECKPOINT');
        if (is_string($webAutocheckpointEnv) && ctype_digit(ltrim($webAutocheckpointEnv, '-'))) {
            $webAutocheckpoint = max(0, (int) $webAutocheckpointEnv);
        }
        if ($webAutocheckpoint > 0) {
            $pdo->exec('PRAGMA wal_autocheckpoint = ' . $webAutocheckpoint . ';');
        } else {
            $pdo->exec('PRAGMA wal_autocheckpoint = 0;');
        }
    }
    // mon201: WEB connections must NEVER truncate the -wal file. The first
    // writer to commit after a big-WAL restart pays the journal_size_limit
    // ftruncate inside the click — on the stand that was several seconds of
    // near-zero writes right after a 3.6 s restart block (the 8 GB → 64 MB
    // shrink). The cron's quiet fold (cli/click_spool_cron.php) is now the
    // only place the file is shrunk, at a quiet moment via TRUNCATE; CLI
    // keeps the 64 MB cap as a background-place backstop.
    if (PHP_SAPI !== 'cli') {
        $pdo->exec('PRAGMA journal_size_limit = -1;');
    } else {
        $pdo->exec('PRAGMA journal_size_limit = 67108864;');
    }

    // ORBITRA_WAL_TRACE=1 (default off): click requests slower than 500 ms
    // land one line in var/logs/slow_click.log — ts_us,pid,total_ms,insert_ms
    // (insert_ms = the click INSERT/commit time from orbitraPersistClick via
    // $GLOBALS; one isset per click when off). Nothing but the line depends
    // on any of this.
    if (PHP_SAPI !== 'cli' && getenv('ORBITRA_WAL_TRACE') === '1') {
        $GLOBALS['__orbitraWalTrace'] = true;
        register_shutdown_function(static function (): void {
            $totalMs = (microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000.0;
            if ($totalMs <= 500.0 || !isset($GLOBALS['ORBITRA_WAL_TRACE_INSERT_MS'])) {
                return; // fast request, or not a click-writing request
            }
            @mkdir(__DIR__ . '/var/logs', 0770, true);
            $now = microtime(true);
            $tsUs = (int) floor($now) * 1000000 + (int) round(fmod($now, 1.0) * 1000000.0);
            @file_put_contents(
                __DIR__ . '/var/logs/slow_click.log',
                sprintf("%d,%d,%.3f,%.3f
", $tsUs, getmypid(), $totalMs, (float) $GLOBALS['ORBITRA_WAL_TRACE_INSERT_MS']),
                FILE_APPEND
            );
        });
    }

    // No web-side checkpointing — EVER. The acceptance soak (ТЗ part 3)
    // proved the opposite design wrong: a web connection that waits even
    // 250 ms on a RESTART at high load parks every fpm worker in that wait,
    // exhausts pm.max_children and turns a big WAL into an error avalanche
    // (23 281 k6 errors, one per fuse firing). Web requests only write;
    // the background worker owns the WAL, and System status warns when the
    // WAL is huge or the worker's heartbeat is stale.

    // Включаем поддержку внешших ключей в SQLite
    $pdo->exec("PRAGMA foreign_keys = ON;");

    // ---- Schema init/migrations -------------------------------------------------
    //
    // IMPORTANT: Do not run DDL + seed logic on every request.
    // It causes constant writes/locks in SQLite and breaks concurrent API calls
    // (e.g. Backorder auto-check loop) with "database is locked".
    //
    // We use SQLite PRAGMA user_version as a lightweight schema version marker.
    // DDL + seed is executed only when user_version is behind.
    // 46 = push sending (push_messages / push_queue / push_sends); 45 = push
    // subscriber base; 44 = media library (docs/media-core-v1.md); 43 = PWA
    // landings. All migration blocks are additive — whoever adds the next one
    // bumps this and appends below, re-reading the file first (parallel-session rule).
    // 55 = ua_hash column + the pending flag for the IP+UA uniqueness index
    //      (load ТЗ, acceptance blocker 2); the index itself is built by the
    //      click spool worker, never inside a web request.
    // 54 = TOTP two-factor login (users.totp_secret / users.totp_enabled).
    // 56 = pointer_activity on clicks (behavioural bot hint): NULL = the JS
    //      never reported (no landing timer, direct hit), 0 = a landing was
    //      measured and zero mouse/touch events were seen, 1 = real pointer
    //      activity. Written only by /pixel.gif?action=lp beacons.
    // 59 = clicks.domain: the tracker host a click arrived on (Keitaro's
    //      "Domain"). NULL for clicks logged before it and for the Click API.
    // 60 = push engagement: push_messages.image_url (Android rich banner) +
    //      countries/languages targeting; push_sends.clicked_at (first tap per
    //      delivery); clicks.push_click_at throttles the pushclick counter
    //      (push_clicks itself has existed since migration 46, unwritten).
    // 61 = agency commission, written into the import at spend time: the
    //      agencies table, aggregator_connections.agency_id, cost_records
    //      .fee_amount and clicks.fee. clicks.cost carries spend WITH the fee
    //      (honest ROI the moment spend lands); clicks.fee carries each click's
    //      fee share so "cabinet spend" vs "spend + fee" splits in any report
    //      grouping without joining cost_records. A percent change affects new
    //      imports only — history never rewrites.
    // 62 = platform-side ad metadata: ad_entities (name/status per ad / adset /
    //      campaign level, upserted by the cost sync, statuses refreshed
    //      hourly) and cost_records.impressions / platform_clicks (the
    //      platform's own counters) for CPM, CTR and "click loss"
    //      = 1 − tracker clicks / platform clicks in ad reports.
    // 63 = creative library: media_assets grows source/kind/thumb_name/phash/
    //      first_seen/last_seen; creative_refs tie an asset to the platform's
    //      own ids (fb_image_hash / fb_video_id / tt_video_id / tt_image_id);
    //      creative_usages tie it to ads that ran it; creative_daily is the
    //      per-day aggregate (spend / impressions / clicks / installs / regs /
    //      FTD / revenue) rebuilt by the cost sync — json_extract over every
    //      click per report row is too slow on SQLite, so the aggregate is the
    //      only reader path; creative_fetch_queue drives the file worker
    //      (cli/creative_fetch_cron.php); clicks.ad_ref is the indexed copy of
    //      the ad-level parameter the creative join runs on.
    // 67 = external PWAs + Telegram channels (stage 4): external_pwas (a
    //      third-party PWA builder — PWA.Group, TSL.app — as a stream target:
    //      redirect with subid, /eflow/<campaign> receives the return with
    //      eid, clicks.external_pwa_id/_eid/_install_at carry the funnel,
    //      outbound postbacks gain {eid}); tg_start (the click → telegram
    //      user binding behind the "Telegram channel" offer type: /start
    //      start=<subid>, invite link with join request, approve → tg_join
    //      conversion); offers gain tg_channel_id/tg_window_days/tg_welcome.
    // 66 = comment cleaner (stage 3): comment_rulesets (one rule set serves
    //      several FB connections; hide by default, dry-run by default),
    //      comment_posts (the ad posts to watch, discovered from
    //      creative.effective_object_story_id by the creative sync, with an
    //      exponential re-check backoff), comment_log (the journal: what
    //      matched, what was done; comment texts live 60 days). The worker is
    //      cli/comment_cleaner_cron.php; pause state lives in settings
    //      (comment_cleaner_paused) and auto-engages on >30% errors per cycle
    //      or a Graph rate-limit code.
    // 65 = push engagement, phase 2 (stage 2): push_sends.viewed_at (the SW
    //      beacons "shown" from the device the moment it displayed the
    //      notification — delivered%/shown%/CTR become honest), conversions
    //      attributed to push taps within a window (core/PushAttribution.php,
    //      push_attribution_hours / push_attribution_from settings),
    //      push_subscriptions.timezone + push_messages.local_time (send at the
    //      subscriber's local time, quiet hours 23:00–08:00 by default,
    //      push_quiet_hours), offers.country_values (the country → bonus /
    //      freespins / currency table behind the {offer.value} push macros).
    // 64 = in-app browser escape (stage 2): clicks.pwa_inapp_escape_at (the
    //      landing tried to leave the FB/IG/TikTok webview) and
    //      clicks.pwa_ext_return_at (the visitor re-opened in a real browser,
    //      continuing the SAME click via the &subid= escape URL). Their ratio
    //      is the escape success rate in the PWA funnel card.
    // 68 = the Telegram ad funnel moves off the admin bot: tg_funnel_bots
    //      (separate bots for ad visitors, polled by cli/tg_funnel_poll_cron.php),
    //      tg_funnel_channels (channels each bot can invite into, numeric ids),
    //      offers.tg_bot_id, tg_start.bot_id; plus conversion alerts to channels
    //      through the admin bot — tg_notify_rules (chat, statuses, campaigns,
    //      HTML template) and tg_notify_log.
    // 71 = conversion popups (Settings → Plugins): clicks.popup_shown /
    //      popup_clicked / popup_variant (funnel + design×text variant, written
    //      by /pixel.gif?action=popup beacons with the same MAX semantics as
    //      the lp timer) and campaigns.popup_mode ('inherit'|'on'|'off'
    //      overriding the global plugin switch). The plugin itself is
    //      popup.js + core/PopupConfig.php; off by default.
    // 72 = push/pop spend import (AdMaven / HilltopAds / PropellerAds cost
    //      engines): cost_records.zone_id stores the network's zone (site) id
    //      for rows reported per zone. A zone row is attributed ONLY to clicks
    //      carrying both the zone id and the connection's campaign id — bare
    //      zone ids are not unique across networks; a zone row with no such
    //      clicks falls back to the campaign's zone-less clicks, never onto
    //      clicks already priced by their own zone rows. Click param keys gain
    //      zone/zone_id/zoneid/sub_source_id (the Keitaro source pack writes
    //      each network's zone macro into `source`, PropellerAds into `zone`).
    // 73 = zone killer (dry-run by default): zone_rules (one row per campaign:
    //      which cost connection blocks, the window, min spend, the zero-
    //      conversions / max-ROI conditions, dry_run|auto mode, a per-run
    //      block cap) and zone_blocks (the append-only journal — every block/
    //      unblock with the metrics behind it, manual or auto, ok/error).
    //      Candidates come from clicks.cost/revenue per zone param — the same
    //      numbers the reports show.
    // 74 = social link preview: campaigns.preview_enabled/_ack_at/_title/
    //      _description/_image. When enabled, a social preview bot hitting the
    //      campaign URL gets a minimal og:* card instead of the click flow;
    //      humans are routed as always, with no delay. _ack_at records the
    //      operator's one-time acceptance of the platform-rules disclaimer.
    // 75 = popups live in the campaign: campaigns.popup_config (JSON, the
    //      campaign's own popup; NULL = the Settings → Plugins template) and
    //      popup_mode becomes a plain 'on'/'off' switch — the global
    //      popup_enabled switch is gone. Pre-75 'inherit' rows resolve to 'on'
    //      where the global switch was on, else 'off'.
    // 76 = session recordings: session_replays (one row per recorded visit,
    //      events in var/replays/<day>/<click>.ndjson.gz), replay_clicks
    //      (heatmap points) and replay_landing_settings (per-landing switch,
    //      sample %, recording window). See core/SessionReplay.php.
    // 77 = browser check: click_browser_checks (one row per checked click)
    //      and settings.browser_check_mode. A fresh install starts in 'soft';
    //      an existing install starts 'off' with a one-time offer in the panel
    //      (browser_check_offer_pending=1), so an update never changes routing
    //      by itself. See core/BrowserCheck.php.
    // 80 = postbacks that outrun their click: a partial index over
    //      incoming_postbacks_log rows parked as 'pending_click' (the click
    //      was still in var/spool when the network reported the conversion).
    //      cli/click_spool_cron.php replays them through postback.php once
    //      the click lands. See core/PostbackPending.php. Also
    //      clicks.carrier / clicks.connection_type: the mobile operator and
    //      connection type, written when a source for them is installed (a
    //      commercial IP2Location BIN or an operator-uploaded list).
    //  82 — campaign_rules + campaign_rule_log (core/CampaignRules.php).
    //  83 — the built-in AI assistant (ai_chats, core/AiAgent.php) and text
    //       A/B tests on local landings (text_tests, text_test_variants,
    //       text_test_hits — core/TextTests.php).
    //  84 — UUIDv7 click ids: idx_clicks_ip_created dropped, every query it
    //       served is answered by the (ip, ...) prefix of
    //       idx_clicks_ip_ua_created (docs/loadtest-2026-11/DIAG-RANDOM-WRITES.md).
    //  85 — idx_clicks_date dropped: an exact duplicate of
    //       idx_clicks_created_at (both on clicks(created_at)) that the
    //       legacy "Migrations" page (v7) created on installs where it was run.
    //  86 — ТЗ 2.1: conversions loses the ON DELETE CASCADE FK to clicks
    //       (conversions outlive clicks — money rows are never deleted with
    //       their click) and gains denormalised bucket dimensions filled from
    //       the click at conversion time (trigger conv_denorm_fill). Existing
    //       installs only get the flag here; cli/stats_freeze_cron.php
    //       rebuilds the table in batches under the tick budget.
    //  87 — ТЗ 2.1: hourly rollups stats_place_country / stats_device
    //       (WITHOUT ROWID, money in INTEGER micro units ×1e6), dimension
    //       dictionaries stat_dim_*, the late-conversion increment triggers
    //       conv_stats_* / rev_stats_* and the freeze watermark
    //       stats_frozen_through_hour. Reports read raw clicks at or after
    //       the watermark and rollups below it (stage 2); the freeze cron
    //       advances the watermark one closed hour per transaction.
    //  88 — Text A/B tests on local offers: text_tests gains offer_id (an
    //       offer test stores offer_id and landing_id = 0, the column being
    //       NOT NULL). Idempotent.
    if (!function_exists('orbitraStatsRollupSchema')) {
        /**
         * ТЗ 2.1 stage 1: the hourly rollup store. Idempotent — safe to call
         * from migration 87 and from cli/stats_freeze_cron.php after the
         * conversions rebuild swap.
         *
         * Size contract (stage 0 measurements, 2026-11-21):
         *  - 240k clicks/day install: place+country 3 443 rows/day,
         *    device 620 → ~0.6 MB/day against ~185 MB/day of raw clicks;
         *  - long-tail install (725 clicks/day, 258 campaigns): rows ≈ clicks,
         *    the win is the ~150-byte row and eternity, not compression.
         * Every dimension is a smallint dictionary id; every metric is an
         * INTEGER counter; money is micro units of the tracker's base
         * currency (costs are routinely sub-cent: $0.0008/click on pop/push,
         * and CostImporter's fee is natively 6-decimal).
         */
        function orbitraStatsRollupSchema(PDO $pdo): void
        {
            foreach (['country', 'os', 'browser', 'device'] as $dim) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS stat_dim_{$dim} (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    value TEXT NOT NULL UNIQUE
                )");
                // id 0 = NULL/'' (unknown): the bucket NULL dimensions roll
                // into at freeze time and in the late-conversion triggers.
                // A manual id insert never moves the AUTOINCREMENT sequence,
                // so dictionary ids start at 1.
                $pdo->exec("INSERT OR IGNORE INTO stat_dim_{$dim} (id, value) VALUES (0, '')");
            }

            $metrics = "
                clicks INTEGER NOT NULL DEFAULT 0,
                uniq_campaign INTEGER NOT NULL DEFAULT 0,
                uniq_stream INTEGER NOT NULL DEFAULT 0,
                uniq_global INTEGER NOT NULL DEFAULT 0,
                bots INTEGER NOT NULL DEFAULT 0,
                proxies INTEGER NOT NULL DEFAULT 0,
                possible_bots INTEGER NOT NULL DEFAULT 0,
                safe_hits INTEGER NOT NULL DEFAULT 0,
                empty_referrers INTEGER NOT NULL DEFAULT 0,
                prelander_clicks INTEGER NOT NULL DEFAULT 0,
                lp_clicks INTEGER NOT NULL DEFAULT 0,
                offer_clicks INTEGER NOT NULL DEFAULT 0,
                real_lp_clicks INTEGER NOT NULL DEFAULT 0,
                real_offer_clicks INTEGER NOT NULL DEFAULT 0,
                popup_shown INTEGER NOT NULL DEFAULT 0,
                popup_clicked INTEGER NOT NULL DEFAULT 0,
                popup_closed INTEGER NOT NULL DEFAULT 0,
                conv_popup_any INTEGER NOT NULL DEFAULT 0,
                pwa_intents INTEGER NOT NULL DEFAULT 0,
                pwa_installs INTEGER NOT NULL DEFAULT 0,
                pwa_installs_real INTEGER NOT NULL DEFAULT 0,
                pwa_opens INTEGER NOT NULL DEFAULT 0,
                ext_installs INTEGER NOT NULL DEFAULT 0,
                pwa_screen_views INTEGER NOT NULL DEFAULT 0,
                push_subscribed INTEGER NOT NULL DEFAULT 0,
                lp_dwell_cnt INTEGER NOT NULL DEFAULT 0,
                lp_dwell_sum INTEGER NOT NULL DEFAULT 0,
                lp_bounces INTEGER NOT NULL DEFAULT 0,
                lp_time_cnt INTEGER NOT NULL DEFAULT 0,
                lp_time_sum INTEGER NOT NULL DEFAULT 0,
                scroll_cnt INTEGER NOT NULL DEFAULT 0,
                scroll_sum INTEGER NOT NULL DEFAULT 0,
                cost_micro INTEGER NOT NULL DEFAULT 0,
                fee_micro INTEGER NOT NULL DEFAULT 0,
                rev_all_micro INTEGER NOT NULL DEFAULT 0,
                rev_sale_micro INTEGER NOT NULL DEFAULT 0,
                rev_hold_micro INTEGER NOT NULL DEFAULT 0,
                rev_rejected_micro INTEGER NOT NULL DEFAULT 0,
                rev_trash_micro INTEGER NOT NULL DEFAULT 0,
                rev_registration_micro INTEGER NOT NULL DEFAULT 0,
                rev_deposit_micro INTEGER NOT NULL DEFAULT 0,
                real_rev_micro INTEGER NOT NULL DEFAULT 0,
                conv_clicks INTEGER NOT NULL DEFAULT 0,
                conv_any INTEGER NOT NULL DEFAULT 0,
                conv_sale INTEGER NOT NULL DEFAULT 0,
                conv_hold INTEGER NOT NULL DEFAULT 0,
                conv_rejected INTEGER NOT NULL DEFAULT 0,
                conv_trash INTEGER NOT NULL DEFAULT 0,
                conv_registration INTEGER NOT NULL DEFAULT 0,
                conv_deposit INTEGER NOT NULL DEFAULT 0";

            $pdo->exec("CREATE TABLE IF NOT EXISTS stats_place_country (
                hour_utc INTEGER NOT NULL,
                campaign_id INTEGER NOT NULL,
                stream_id INTEGER NOT NULL DEFAULT 0,
                offer_id INTEGER NOT NULL DEFAULT 0,
                landing_id INTEGER NOT NULL DEFAULT 0,
                source_id INTEGER NOT NULL DEFAULT 0,
                country_id INTEGER NOT NULL DEFAULT 0,
                -- Safe-page hits freeze into their OWN bucket rows, so the
                -- reports' safe-page predicate (exclude per campaign config)
                -- stays a plain WHERE over frozen data — a mixed bucket could
                -- not be filtered back apart.
                is_safe INTEGER NOT NULL DEFAULT 0,
                $metrics,
                PRIMARY KEY (hour_utc, campaign_id, stream_id, offer_id, landing_id, source_id, country_id, is_safe)
            ) WITHOUT ROWID");
            $pdo->exec("CREATE TABLE IF NOT EXISTS stats_device (
                hour_utc INTEGER NOT NULL,
                campaign_id INTEGER NOT NULL,
                device_id INTEGER NOT NULL DEFAULT 0,
                os_id INTEGER NOT NULL DEFAULT 0,
                browser_id INTEGER NOT NULL DEFAULT 0,
                is_safe INTEGER NOT NULL DEFAULT 0,
                $metrics,
                PRIMARY KEY (hour_utc, campaign_id, device_id, os_id, browser_id, is_safe)
            ) WITHOUT ROWID");

            // The freeze commit's conversion-side aggregation walks
            // conversions by the denormalised click hour (migration 86):
            // a 1-2M-click hour must never be scanned while the WRITER is
            // held. See core/stats_freeze.php, orbitraStatsCommitFrozenHour.
            // Guarded: an old-shape conversions table (pre-rebuild, no
            // click_created_at yet) cannot carry the index — the rebuild's
            // re-arm creates it once the column exists, and the commit path
            // only runs after the rebuild anyway.
            try {
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_conversions_click_created
                            ON conversions(click_created_at)');
            } catch (\Throwable $e) {
                // Pre-rebuild table shape; retry happens on the next pass.
            }

            foreach (orbitraStatsTriggerDdl() as $ddl) {
                $pdo->exec($ddl);
            }

            // The watermark: the last UTC hour whose raw clicks were folded
            // into the rollups (and may therefore be deleted). 0 = nothing
            // frozen; reports then read raw clicks for every period.
            $pdo->exec("INSERT OR IGNORE INTO settings (key, value, updated_at)
                        VALUES ('stats_frozen_through_hour', '0', datetime('now'))");
            // Existing installs keep their current window verbatim — lowering
            // it is the operator's explicit decision, never the update's.
            $pdo->exec("INSERT OR IGNORE INTO settings (key, value, updated_at)
                        SELECT 'stats_raw_retention_days', value, datetime('now') FROM settings
                        WHERE key = 'stats_retention_days'");
            $pdo->exec("INSERT OR IGNORE INTO settings (key, value, updated_at)
                        VALUES ('stats_raw_retention_days', '60', datetime('now'))");
            $pdo->exec("INSERT OR IGNORE INTO settings (key, value, updated_at)
                        VALUES ('stats_converted_retention_days', '365', datetime('now'))");
        }
    }

    if (!function_exists('orbitraStatsSetting')) {
        /** A stats-rollup settings read for both web (system_status) and CLI. */
        function orbitraStatsSetting(PDO $pdo, string $key, string $default): string
        {
            try {
                $value = $pdo->query('SELECT value FROM settings WHERE key = ' . $pdo->quote($key) . ' LIMIT 1')->fetchColumn();
            } catch (\Throwable $e) {
                return $default;
            }
            return ($value === false || $value === null || $value === '') ? $default : (string) $value;
        }
    }

    if (!function_exists('orbitraStatsRowKeys')) {
        /**
         * The rollup row a conversion belongs to, as SQL by row alias (NEW/OLD):
         * [place key, device key, "its hour is frozen"]. Shared by the
         * conversion counters and the campaign's price (core/CampaignCost.php).
         *
         * @return array{0: callable, 1: callable, 2: callable}
         */
        function orbitraStatsRowKeys(): array
        {
            // Key expressions per row alias and stats table.
            $placeKey = static function (string $r): string {
                return "hour_utc = CAST(strftime('%s', COALESCE({$r}.click_created_at,
                            (SELECT created_at FROM clicks WHERE id = {$r}.click_id))) / 3600 AS INTEGER)
                    AND campaign_id = COALESCE({$r}.campaign_id, (SELECT campaign_id FROM clicks WHERE id = {$r}.click_id))
                    AND stream_id = COALESCE(COALESCE({$r}.stream_id, (SELECT stream_id FROM clicks WHERE id = {$r}.click_id)), 0)
                    AND offer_id = COALESCE(COALESCE({$r}.offer_id, (SELECT offer_id FROM clicks WHERE id = {$r}.click_id)), 0)
                    AND landing_id = COALESCE(COALESCE({$r}.landing_id, (SELECT landing_id FROM clicks WHERE id = {$r}.click_id)), 0)
                    AND source_id = COALESCE(COALESCE({$r}.source_id, (SELECT source_id FROM clicks WHERE id = {$r}.click_id)), 0)
                    AND country_id = COALESCE((SELECT id FROM stat_dim_country
                            WHERE value = COALESCE({$r}.country_code, (SELECT country_code FROM clicks WHERE id = {$r}.click_id))), 0)
                    AND is_safe = COALESCE((SELECT is_safe_page FROM clicks WHERE id = {$r}.click_id), 0)";
            };
            $deviceKey = static function (string $r): string {
                return "hour_utc = CAST(strftime('%s', COALESCE({$r}.click_created_at,
                            (SELECT created_at FROM clicks WHERE id = {$r}.click_id))) / 3600 AS INTEGER)
                    AND campaign_id = COALESCE({$r}.campaign_id, (SELECT campaign_id FROM clicks WHERE id = {$r}.click_id))
                    AND device_id = COALESCE((SELECT id FROM stat_dim_device
                            WHERE value = COALESCE({$r}.device_type, (SELECT device_type FROM clicks WHERE id = {$r}.click_id))), 0)
                    AND os_id = COALESCE((SELECT id FROM stat_dim_os
                            WHERE value = COALESCE({$r}.os, (SELECT os FROM clicks WHERE id = {$r}.click_id))), 0)
                    AND browser_id = COALESCE((SELECT id FROM stat_dim_browser
                            WHERE value = COALESCE({$r}.browser, (SELECT browser FROM clicks WHERE id = {$r}.click_id))), 0)
                    AND is_safe = COALESCE((SELECT is_safe_page FROM clicks WHERE id = {$r}.click_id), 0)";
            };
            $gate = static function (string $r): string {
                return "(SELECT CAST(value AS INTEGER) FROM settings WHERE key = 'stats_frozen_through_hour')
                    >= CAST(strftime('%s', COALESCE({$r}.click_created_at,
                        (SELECT created_at FROM clicks WHERE id = {$r}.click_id))) / 3600 AS INTEGER)";
            };

            return [$placeKey, $deviceKey, $gate];
        }
    }

    if (!function_exists('orbitraStatsTriggerDdl')) {
        /**
         * The late-conversion increment triggers. A conversion that lands
         * (or changes status/payout) after its click's hour was frozen must
         * still move the frozen numbers: the rollup for that hour is already
         * the report source. Triggers are used instead of write-path hooks
         * because conversions are written from a dozen entry points
         * (postback, CSV import, CRM, admin edits, retroactive remap, TG
         * funnel) and every future one gets this for free. Each delta runs
         * inside the same transaction as the conversion write: atomic, no
         * retry state, no double counting.
         *
         * Bucket keys resolve through COALESCE(row denorm, live clicks row):
         * while the click lives, the clicks row is the source; after the
         * click dies (converted clicks are kept 365 days), the denorm
         * snapshot takes over — so a rebill on day 400 still lands in the
         * right bucket. The watermark gate makes every statement a no-op
         * until the hour is actually frozen (unfrozen hours are computed
         * wholesale by the freeze cron instead).
         */
        function orbitraStatsTriggerDdl(): array
        {
            require_once __DIR__ . '/core/ReportMetrics.php';
            $groups = orbitraConversionStatusGroups();

            // `LOWER(col) IN (...)` baked per group, same source as the
            // report aggregates (orbitraConversionStatusMatchSql).
            $match = [];
            foreach ($groups as $g => $statuses) {
                $list = "'" . implode("', '", array_map(
                    static fn($s) => str_replace("'", "''", strtolower($s)), $statuses
                )) . "'";
                $match[$g] = "LOWER(%s.status) IN ($list)";
            }

            [$placeKey, $deviceKey, $gate] = orbitraStatsRowKeys();

            // SET clauses: sign ±1, row alias substituted into the baked
            // group matches. Money: micro units, ROUND before CAST so float
            // dust never truncates (12.8e6 must be 12800000, not 12799999).
            $convSets = static function (string $r, int $sign) use ($match, $groups): string {
                $s = $sign > 0 ? '+' : '-';
                $micro = "CAST(ROUND(COALESCE({$r}.payout, 0) * 1000000, 0) AS INTEGER)";
                $sets = [
                    "conv_any = conv_any {$s} 1",
                    "rev_all_micro = rev_all_micro {$s} {$micro}",
                ];
                // conv_clicks counts CLICKS with at least one conversion
                // (the clicks.is_conversion flag's semantics — what stream
                // stats shows). Path-independent "first conversion": NOT
                // EXISTS another conversion of the same click — works
                // whatever order the write paths use for the click's flag
                // (postback updates the click AFTER the insert; CSV/CRM/admin
                // may set it BEFORE). The DELETE side mirrors it: the counter
                // steps back only when the removed row was the click's last.
                if ($sign > 0) {
                    $sets[] = "conv_clicks = conv_clicks + (CASE WHEN NOT EXISTS (SELECT 1 FROM conversions WHERE click_id = {$r}.click_id AND id <> {$r}.id) THEN 1 ELSE 0 END)";
                } else {
                    $sets[] = "conv_clicks = conv_clicks - (CASE WHEN NOT EXISTS (SELECT 1 FROM conversions WHERE click_id = {$r}.click_id AND id <> {$r}.id) THEN 1 ELSE 0 END)";
                }
                foreach (array_keys($groups) as $g) {
                    $m = sprintf($match[$g], $r);
                    $sets[] = "conv_{$g} = conv_{$g} {$s} (CASE WHEN {$m} THEN 1 ELSE 0 END)";
                    $sets[] = "rev_{$g}_micro = rev_{$g}_micro {$s} (CASE WHEN {$m} THEN {$micro} ELSE 0 END)";
                }
                return implode(', ', $sets);
            };

            $updBoth = static function (string $r, int $sign) use ($placeKey, $deviceKey, $gate, $convSets): string {
                return "
                UPDATE stats_place_country SET {$convSets($r, $sign)}
                WHERE {$placeKey($r)} AND {$gate($r)};
                UPDATE stats_device SET {$convSets($r, $sign)}
                WHERE {$deviceKey($r)} AND {$gate($r)};";
            };

            $ddls = [];
            // Denorm snapshot at conversion time. SQLite triggers cannot
            // write NEW, so this fills the just-inserted row from the click.
            // It does not touch status/payout, so it never re-fires the
            // stats triggers (and recursive_triggers is off by default).
            $denormCols = ['click_created_at', 'stream_id', 'landing_id', 'source_id',
                'country_code', 'device_type', 'os', 'browser'];
            // clicks.created_at is stored as click_created_at; every other
            // column keeps its name. Without the map SQLite resolves a bare
            // click_created_at inside the subquery against the OUTER
            // conversions row (correlated lookup) and silently keeps NULL.
            $clickCol = static fn(string $col): string => $col === 'click_created_at' ? 'created_at' : $col;
            $denormSets = [];
            foreach ($denormCols as $col) {
                $denormSets[] = "{$col} = COALESCE({$col}, (SELECT {$clickCol($col)} FROM clicks WHERE id = NEW.click_id))";
            }
            foreach (['campaign_id', 'offer_id'] as $col) {
                $denormSets[] = "{$col} = COALESCE({$col}, (SELECT {$col} FROM clicks WHERE id = NEW.click_id))";
            }
            $ddls[] = "CREATE TRIGGER IF NOT EXISTS conv_denorm_fill
                AFTER INSERT ON conversions
                BEGIN
                    UPDATE conversions SET " . implode(', ', $denormSets) . " WHERE id = NEW.id;
                END";

            $ddls[] = "CREATE TRIGGER IF NOT EXISTS conv_stats_ins
                AFTER INSERT ON conversions
                BEGIN" . $updBoth('NEW', 1) . " END";

            $ddls[] = "CREATE TRIGGER IF NOT EXISTS conv_stats_upd
                AFTER UPDATE OF status, payout ON conversions
                BEGIN" . $updBoth('OLD', -1) . $updBoth('NEW', 1) . " END";

            $ddls[] = "CREATE TRIGGER IF NOT EXISTS conv_stats_del
                AFTER DELETE ON conversions
                BEGIN" . $updBoth('OLD', -1) . " END";

            // revenue_records ("real" revenue): no denorm — these attach to
            // clicks within days, long before any freeze; a record whose
            // click is already gone matches no bucket and is skipped (the
            // click's hour was folded without it either way).
            $revKeyPlace = "hour_utc = CAST(strftime('%s', (SELECT created_at FROM clicks WHERE id = %s.click_id)) / 3600 AS INTEGER)
                AND campaign_id = (SELECT campaign_id FROM clicks WHERE id = %s.click_id)
                AND stream_id = COALESCE((SELECT stream_id FROM clicks WHERE id = %s.click_id), 0)
                AND offer_id = COALESCE((SELECT offer_id FROM clicks WHERE id = %s.click_id), 0)
                AND landing_id = COALESCE((SELECT landing_id FROM clicks WHERE id = %s.click_id), 0)
                AND source_id = COALESCE((SELECT source_id FROM clicks WHERE id = %s.click_id), 0)
                AND country_id = COALESCE((SELECT id FROM stat_dim_country
                    WHERE value = (SELECT country_code FROM clicks WHERE id = %s.click_id)), 0)";
            $revKeyDevice = "hour_utc = CAST(strftime('%s', (SELECT created_at FROM clicks WHERE id = %s.click_id)) / 3600 AS INTEGER)
                AND campaign_id = (SELECT campaign_id FROM clicks WHERE id = %s.click_id)
                AND device_id = COALESCE((SELECT id FROM stat_dim_device
                    WHERE value = (SELECT device_type FROM clicks WHERE id = %s.click_id)), 0)
                AND os_id = COALESCE((SELECT id FROM stat_dim_os
                    WHERE value = (SELECT os FROM clicks WHERE id = %s.click_id)), 0)
                AND browser_id = COALESCE((SELECT id FROM stat_dim_browser
                    WHERE value = (SELECT browser FROM clicks WHERE id = %s.click_id)), 0)";
            $revGate = "(SELECT CAST(value AS INTEGER) FROM settings WHERE key = 'stats_frozen_through_hour')
                >= CAST(strftime('%s', (SELECT created_at FROM clicks WHERE id = %s.click_id)) / 3600 AS INTEGER)";
            $sub = static fn(string $tmpl, string $r): string => sprintf($tmpl, ...array_fill(0, substr_count($tmpl, '%s'), $r));
            $revUpd = static function (string $r, int $sign) use ($revKeyPlace, $revKeyDevice, $revGate, $sub): string {
                $s = $sign > 0 ? '+' : '-';
                $micro = "CAST(ROUND(COALESCE({$r}.amount, 0) * 1000000, 0) AS INTEGER)";
                return "
                UPDATE stats_place_country SET real_rev_micro = real_rev_micro {$s} {$micro}
                WHERE {$sub($revKeyPlace, $r)} AND {$sub($revGate, $r)};
                UPDATE stats_device SET real_rev_micro = real_rev_micro {$s} {$micro}
                WHERE {$sub($revKeyDevice, $r)} AND {$sub($revGate, $r)};";
            };
            $ddls[] = "CREATE TRIGGER IF NOT EXISTS rev_stats_ins
                AFTER INSERT ON revenue_records
                BEGIN" . $revUpd('NEW', 1) . " END";
            $ddls[] = "CREATE TRIGGER IF NOT EXISTS rev_stats_upd
                AFTER UPDATE OF amount ON revenue_records
                BEGIN" . $revUpd('OLD', -1) . $revUpd('NEW', 1) . " END";
            $ddls[] = "CREATE TRIGGER IF NOT EXISTS rev_stats_del
                AFTER DELETE ON revenue_records
                BEGIN" . $revUpd('OLD', -1) . " END";

            return $ddls;
        }
    }

    if (!function_exists('orbitraEnsureAiTables')) {
        function orbitraEnsureAiTables(PDO $pdo): void
        {
            $pdo->exec("CREATE TABLE IF NOT EXISTS ai_chats (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                title TEXT NOT NULL DEFAULT '',
                messages_json TEXT NOT NULL DEFAULT '[]',
                pending_json TEXT NOT NULL DEFAULT '[]',
                steps INTEGER NOT NULL DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_chats_user ON ai_chats(user_id, updated_at)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS text_tests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                landing_id INTEGER NOT NULL,
                offer_id INTEGER,
                name TEXT NOT NULL DEFAULT '',
                original_text TEXT NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                mode TEXT NOT NULL DEFAULT 'auto',
                winner_variant_id INTEGER,
                last_run_at TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_text_tests_landing ON text_tests(landing_id, is_active)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_text_tests_offer ON text_tests(offer_id, is_active)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS text_test_variants (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                test_id INTEGER NOT NULL,
                text TEXT NOT NULL,
                weight INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                is_original INTEGER NOT NULL DEFAULT 0,
                source TEXT NOT NULL DEFAULT 'manual',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_text_test_variants_test ON text_test_variants(test_id)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS text_test_hits (
                click_id TEXT NOT NULL,
                test_id INTEGER NOT NULL,
                variant_id INTEGER NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (click_id, test_id)
            )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_text_test_hits_test ON text_test_hits(test_id, variant_id)");
        }
    }
    if (!function_exists('orbitraEnsureCampaignRuleTables')) {
        function orbitraEnsureCampaignRuleTables(PDO $pdo): void
        {
            $pdo->exec("CREATE TABLE IF NOT EXISTS campaign_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                campaign_id INTEGER NOT NULL,
                name TEXT NOT NULL DEFAULT '',
                is_active INTEGER NOT NULL DEFAULT 1,
                target TEXT NOT NULL DEFAULT 'campaign',
                action TEXT NOT NULL DEFAULT 'notify',
                conditions_json TEXT NOT NULL DEFAULT '[]',
                window_hours INTEGER NOT NULL DEFAULT 24,
                cooldown_hours INTEGER NOT NULL DEFAULT 24,
                interval_min INTEGER NOT NULL DEFAULT 15,
                last_run_at TEXT,
                last_status TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_campaign_rules_campaign ON campaign_rules(campaign_id)");
            $pdo->exec("CREATE TABLE IF NOT EXISTS campaign_rule_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                rule_id INTEGER NOT NULL,
                campaign_id INTEGER NOT NULL,
                rule_name TEXT,
                target_type TEXT NOT NULL,
                target_id INTEGER NOT NULL,
                target_name TEXT,
                action TEXT NOT NULL,
                status TEXT NOT NULL,
                message TEXT,
                metrics_json TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_campaign_rule_log_rule ON campaign_rule_log(rule_id, target_id, created_at)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_campaign_rule_log_campaign ON campaign_rule_log(campaign_id, id)");
        }
    }
    $LATEST_SCHEMA_VERSION = 104;

    $schemaVersion = 0;
    try {
        $schemaVersion = (int) ($pdo->query("PRAGMA user_version")->fetchColumn() ?: 0);
    } catch (\Throwable $e) {
        $schemaVersion = 0;
    }

    /**
     * Seed the "PWA Presets" gallery folder from the bundled artwork under
     * assets/pwa-presets (one folder per preset, PNG files).
     * Idempotent (folder+orig_name guard), safe to call repeatedly: called by
     * migration 45 and every time the gallery lists its folders, so artwork
     * added to the repo later is picked up without touching the DB version.
     */
    function orbitraSeedPwaGallery(PDO $pdo): void
    {
        $presetRoot = __DIR__ . '/assets/pwa-presets';
        if (!is_dir($presetRoot)) {
            return;
        }
        $folderStmt = $pdo->query("SELECT id FROM media_folders WHERE name = 'PWA Presets' LIMIT 1");
        $presetFolderId = $folderStmt ? $folderStmt->fetchColumn() : false;
        if ($presetFolderId === false) {
            $pdo->exec("INSERT INTO media_folders (name) VALUES ('PWA Presets')");
            $presetFolderId = (int) $pdo->lastInsertId();
        }
        $presetFolderId = (int) $presetFolderId;
        // Names the operator purged forever must never re-import.
        $tombStmt = $pdo->query("SELECT value FROM settings WHERE key = 'media_preset_tombstones' LIMIT 1");
        $tombstones = $tombStmt ? (json_decode((string) $tombStmt->fetchColumn() ?: '[]', true) ?: []) : [];
        $insAsset = $pdo->prepare("INSERT INTO media_assets
            (owner_user_id, folder_id, orig_name, stored_name, sha256, mime, size, width, height)
            VALUES (NULL, ?, ?, ?, ?, 'image/png', ?, ?, ?)");
        foreach (glob($presetRoot . '/*/*.png') ?: [] as $presetFile) {
            $origName = 'pwa/' . basename(dirname($presetFile)) . '/' . basename($presetFile);
            if (in_array($origName, $tombstones, true)) {
                continue;
            }
            $dup = $pdo->prepare("SELECT 1 FROM media_assets WHERE folder_id = ? AND orig_name = ? LIMIT 1");
            $dup->execute([$presetFolderId, $origName]);
            if ($dup->fetchColumn() !== false) {
                continue;
            }
            $info = @getimagesize($presetFile);
            if ($info === false) {
                continue;
            }
            $sha = hash_file('sha256', $presetFile);
            $stored = substr($sha, 0, 2) . '/' . substr($sha, 0, 12) . '-' . bin2hex(random_bytes(4)) . '.png';
            $target = __DIR__ . '/uploads/media/' . $stored;
            @mkdir(dirname($target), 0775, true);
            if (!@copy($presetFile, $target)) {
                continue;
            }
            @chmod($target, 0644);
            $insAsset->execute([
                $presetFolderId,
                $origName,
                $stored,
                $sha,
                (int) filesize($presetFile),
                (int) $info[0],
                (int) $info[1],
            ]);
        }
    }

    /**
     * Seed the "Popup images" Gallery folder with the conversion-popup
     * illustrations shipped in assets/popup-presets/ (one per text vertical,
     * ~50 KB in total), so Settings → Plugins → Image has something to pick
     * on a fresh install. Runs once per preset-set version: the
     * media_popup_presets_seed setting records it, so an operator who deletes or
     * moves these images never gets them back; bump $version
     * when new artwork lands and it imports what is missing.
     */
    function orbitraSeedPopupGallery(PDO $pdo): void
    {
        $version = '1';
        try {
            $done = $pdo->query("SELECT value FROM settings WHERE key = 'media_popup_presets_seed' LIMIT 1");
            if ($done && (string) $done->fetchColumn() === $version) {
                return;
            }
            $root = __DIR__ . '/assets/popup-presets';
            $files = is_dir($root) ? (glob($root . '/*.webp') ?: []) : [];
            if ($files) {
                $folderStmt = $pdo->query("SELECT id FROM media_folders WHERE name = 'Popup images' LIMIT 1");
                $folderId = $folderStmt ? $folderStmt->fetchColumn() : false;
                if ($folderId === false) {
                    $pdo->exec("INSERT INTO media_folders (name) VALUES ('Popup images')");
                    $folderId = (int) $pdo->lastInsertId();
                }
                $folderId = (int) $folderId;
                $dup = $pdo->prepare("SELECT 1 FROM media_assets WHERE orig_name = ? LIMIT 1");
                $ins = $pdo->prepare("INSERT INTO media_assets
                    (owner_user_id, folder_id, orig_name, stored_name, sha256, mime, size, width, height)
                    VALUES (NULL, ?, ?, ?, ?, 'image/webp', ?, ?, ?)");
                foreach ($files as $file) {
                    $origName = 'popup/' . basename($file);
                    $dup->execute([$origName]);
                    if ($dup->fetchColumn() !== false) {
                        continue;
                    }
                    $info = @getimagesize($file);
                    if ($info === false) {
                        continue;
                    }
                    $sha = hash_file('sha256', $file);
                    $stored = substr($sha, 0, 2) . '/' . substr($sha, 0, 12) . '-' . bin2hex(random_bytes(4)) . '.webp';
                    $target = __DIR__ . '/uploads/media/' . $stored;
                    @mkdir(dirname($target), 0775, true);
                    if (!@copy($file, $target)) {
                        continue;
                    }
                    @chmod($target, 0644);
                    $ins->execute([$folderId, $origName, $stored, $sha, (int) filesize($file), (int) $info[0], (int) $info[1]]);
                }
            }
            $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('media_popup_presets_seed', ?)")->execute([$version]);
        } catch (\Throwable $e) {
            // A Gallery that cannot be seeded is cosmetic — never break a page load.
        }
    }

    $runMigrations = function () use ($pdo, $LATEST_SCHEMA_VERSION, &$schemaVersion, &$postback_key) : void {
        if ($schemaVersion >= $LATEST_SCHEMA_VERSION) {
            return;
        }

        // Best-effort single-instance lock for migrations (avoid concurrent DDL attempts).
        $lockDir = __DIR__ . '/var/locks';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0777, true);
        }
        $lockFile = $lockDir . '/db_schema_migrate.lock';
        $fp = @fopen($lockFile, 'c+');
        if ($fp) {
            // Blocking lock: only relevant during deployment/first run.
            @flock($fp, LOCK_EX);
        }

        try {
            // Another process may have migrated while we were waiting for the lock.
            try {
                $schemaVersion = (int) ($pdo->query("PRAGMA user_version")->fetchColumn() ?: 0);
            } catch (\Throwable $e) {
                $schemaVersion = 0;
            }
            if ($schemaVersion >= $LATEST_SCHEMA_VERSION) {
                return;
            }

            // Инициализация базы данных, если она пустая (or old installs without user_version)
    $init_sql = "
    CREATE TABLE IF NOT EXISTS affiliate_networks (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        template TEXT,
        offer_params TEXT,
        postback_url TEXT,
        notes TEXT,
        state TEXT DEFAULT 'active',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        is_archived INTEGER DEFAULT 0,
        archived_at DATETIME
    );

    CREATE TABLE IF NOT EXISTS affiliate_network_templates (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        display_name TEXT NOT NULL,
        offer_params_template TEXT,
        postback_url_template TEXT,
        icon TEXT
    );

    CREATE TABLE IF NOT EXISTS offer_groups (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS offers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        group_id INTEGER,
        affiliate_network_id INTEGER,
        url TEXT,
        redirect_type TEXT DEFAULT 'redirect',
        is_local INTEGER DEFAULT 0,
        geo TEXT,
        payout_type TEXT DEFAULT 'cpa',
        payout_value REAL DEFAULT 0.00,
        payout_auto INTEGER DEFAULT 0,
        allow_rebills INTEGER DEFAULT 0,
        capping_limit INTEGER DEFAULT 0,
        capping_timezone TEXT DEFAULT 'UTC',
        alt_offer_id INTEGER,
        notes TEXT,
        values_json TEXT,
        state TEXT DEFAULT 'active',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        is_archived INTEGER DEFAULT 0,
        archived_at DATETIME,
        owner_user_id INTEGER,                           -- creator, for per-user access scoping
        FOREIGN KEY (group_id) REFERENCES offer_groups(id) ON DELETE SET NULL,
        FOREIGN KEY (affiliate_network_id) REFERENCES affiliate_networks(id) ON DELETE SET NULL,
        FOREIGN KEY (alt_offer_id) REFERENCES offers(id) ON DELETE SET NULL
    );

    CREATE TABLE IF NOT EXISTS landing_groups (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS landings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        url TEXT NOT NULL,
        group_id INTEGER,
        type TEXT DEFAULT 'local',
        state TEXT DEFAULT 'active',
        action_payload TEXT,
        action_type TEXT DEFAULT '',
        slug TEXT DEFAULT '',
        redirect_type TEXT DEFAULT 'redirect',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        is_archived INTEGER DEFAULT 0,
        archived_at DATETIME,
        owner_user_id INTEGER                            -- creator, for per-user access scoping
    );

    CREATE TABLE IF NOT EXISTS domain_groups (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS domains (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        index_campaign_id INTEGER,
        catch_404 INTEGER DEFAULT 0,
        group_id INTEGER,
        is_noindex INTEGER DEFAULT 0,
        https_only INTEGER DEFAULT 0,
        ssl_status TEXT DEFAULT 'none',                  -- 'none'|'pending'|'waiting_dns'|'installing'|'installed'|'failed'|'cloudflare'
        ssl_error TEXT,                                   -- last Certbot output / DNS mismatch detail
        ssl_attempts INTEGER DEFAULT 0,                   -- failures so far, drives the retry backoff
        ssl_last_attempt TEXT,                            -- when the last attempt ran
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        dns_status TEXT, dns_ip TEXT, dns_checked_at DATETIME,
        keitaro_id INTEGER,
        admin_access INTEGER DEFAULT 1,                  -- 0: admin panel returns 404 on this domain
        cloudflare_proxy INTEGER DEFAULT 0,              -- 1: SSL comes from the CF edge, certbot is skipped
        registrar TEXT DEFAULT '',
        dns_provider TEXT DEFAULT '',
        status TEXT DEFAULT 'OK',                        -- 'OK'|'Active'|'Disabled'; Disabled serves 404 on the whole host
        pwa_landing_id INTEGER,                          -- direct 'domain root = this PWA store' binding, no campaign hop
        pwa_offer_id INTEGER,                            -- offer the bound PWA's {lp_url} transitions to (no stream on a direct domain)
        pwa_root INTEGER NOT NULL DEFAULT 1,             -- 1: the bound PWA opens from the domain root; 0: only by its /lander/<slug>/ path
        root_landing_id INTEGER,                         -- direct 'domain root = this local landing' multi-page static site binding
        owner_user_id INTEGER,                           -- creator, for per-user access scoping
        FOREIGN KEY (index_campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL,
        FOREIGN KEY (group_id) REFERENCES domain_groups(id) ON DELETE SET NULL
    );

    -- Backorder / domain availability tracker (separate from tracking domains)
    CREATE TABLE IF NOT EXISTS backorder_domains (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        status TEXT DEFAULT 'unknown',                 -- unknown|registered|available|rate_limited|unsupported|error
        notes TEXT,
        ahrefs_dr REAL,
        ahrefs_ur REAL,
        ahrefs_ref_domains INTEGER,
        last_checked_at DATETIME,
        last_http_code INTEGER,
        last_error TEXT,
        last_rdap_url TEXT,
        last_result_json TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS campaign_groups (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS traffic_sources (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        template TEXT,
        postback_url TEXT,
        postback_statuses TEXT DEFAULT 'lead,sale',
        parameters_json TEXT,
        notes TEXT,
        state TEXT DEFAULT 'active',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS traffic_source_templates (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        display_name TEXT NOT NULL,
        postback_url TEXT,
        parameters_json TEXT,
        icon TEXT
    );

    CREATE TABLE IF NOT EXISTS campaigns (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        alias TEXT NOT NULL UNIQUE,
        domain_id INTEGER,
        group_id INTEGER,
        source_id INTEGER,
        cost_model TEXT DEFAULT 'CPC',
        cost_value REAL DEFAULT 0.00,
        uniqueness_method TEXT DEFAULT 'IP',
        uniqueness_hours INTEGER DEFAULT 24,
        rotation_type TEXT DEFAULT 'position',
        token TEXT,
        catch_404_stream_id INTEGER,
        parameters_json TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        is_archived INTEGER DEFAULT 0,
        archived_at DATETIME,
        state TEXT DEFAULT 'active',                      -- play/pause toggle: 'disabled' stops serving (503)
        owner_user_id INTEGER REFERENCES users(id) ON DELETE SET NULL,   -- issue #6: per-campaign scoping
        FOREIGN KEY (domain_id) REFERENCES domains(id) ON DELETE SET NULL,
        FOREIGN KEY (group_id) REFERENCES campaign_groups(id) ON DELETE SET NULL,
        FOREIGN KEY (source_id) REFERENCES traffic_sources(id) ON DELETE SET NULL
    );

    CREATE TABLE IF NOT EXISTS campaign_postbacks (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER NOT NULL,
        url TEXT NOT NULL,
        method TEXT DEFAULT 'GET',
        statuses TEXT DEFAULT 'lead,sale,rejected',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE
    );

    CREATE TABLE IF NOT EXISTS streams (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER NOT NULL,
        offer_id INTEGER,
        name TEXT,
        weight INTEGER DEFAULT 100,
        is_active INTEGER DEFAULT 1,
        type TEXT DEFAULT 'regular',
        position INTEGER DEFAULT 0,
        filters_json TEXT,
        filters_logic TEXT DEFAULT 'and',
        schema_type TEXT DEFAULT 'redirect',
        action_payload TEXT,
        schema_custom_json TEXT,
        offer_selection TEXT DEFAULT 'before',
        collect_clicks INTEGER DEFAULT 1,                   -- 0: serve the stream without a clicks row (no stats, no sub_id)
        FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
        FOREIGN KEY (offer_id) REFERENCES offers(id) ON DELETE SET NULL
    );

    CREATE TABLE IF NOT EXISTS clicks (
        id TEXT PRIMARY KEY,
        campaign_id INTEGER NOT NULL,
        offer_id INTEGER,
        stream_id INTEGER,
        source_id INTEGER,
        landing_id INTEGER,
        ip TEXT NOT NULL,
        user_agent TEXT,
        ua_hash INTEGER,
        referer TEXT,
        country TEXT,
        country_code TEXT,
        region TEXT,
        city TEXT,
        latitude REAL,
        longitude REAL,
        zipcode TEXT,
        timezone TEXT,
        device_type TEXT DEFAULT 'Unknown',
        os TEXT,
        browser TEXT,
        language TEXT,
        accept_language_raw TEXT,
        is_conversion INTEGER DEFAULT 0,
        revenue REAL DEFAULT 0.00,
        cost REAL DEFAULT 0.00,
        parameters_json TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
        FOREIGN KEY (offer_id) REFERENCES offers(id) ON DELETE CASCADE,
        FOREIGN KEY (source_id) REFERENCES traffic_sources(id) ON DELETE SET NULL
    );
    CREATE TABLE IF NOT EXISTS conversions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        click_id TEXT NOT NULL,
        tid TEXT,
        status TEXT NOT NULL,
        original_status TEXT,
        payout REAL DEFAULT 0.00,
        currency TEXT DEFAULT 'USD',
        cost REAL DEFAULT 0.00,
        sub_id_1 TEXT,
        sub_id_2 TEXT,
        sub_id_3 TEXT,
        sub_id_4 TEXT,
        sub_id_5 TEXT,
        offer_id INTEGER,
        campaign_id INTEGER,
        ip TEXT,
        user_agent TEXT,
        -- ТЗ 2.1: измерения корзины итогов, снимок с клика в момент конверсии
        -- (AFTER INSERT триггером conv_denorm_fill; бэкфилл кроном заморозки).
        -- Нужны, чтобы поздние конверсии/ребиллы инкрементили замороженные
        -- строки stats_* и после того, как сам клик удалён (конверсии живут
        -- дольше кликов). Без FK к clicks: конверсии — деньги, удаляться
        -- вместе с кликом они не должны (между кликом и конверсией больше
        -- нет каскада; очистка раздельная, см. cli/cleanup_cron.php).
        click_created_at TEXT,
        stream_id INTEGER,
        landing_id INTEGER,
        source_id INTEGER,
        country_code TEXT,
        device_type TEXT,
        os TEXT,
        browser TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(click_id, tid)
    );

    CREATE TABLE IF NOT EXISTS postback_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        click_id TEXT,
        status TEXT,
        original_status TEXT,
        payout REAL,
        currency TEXT,
        tid TEXT,
        ip TEXT,
        request_url TEXT,
        request_body TEXT,
        response TEXT,
        is_success INTEGER DEFAULT 0,
        error_message TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS settings (
        key TEXT PRIMARY KEY,
        value TEXT,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE,
        password TEXT NOT NULL,
        email TEXT,
        role TEXT DEFAULT 'user',
        permissions_json TEXT DEFAULT '{}',
        api_key TEXT,
        is_active INTEGER DEFAULT 1,
        last_login DATETIME,
        language TEXT DEFAULT 'ru',
        timezone TEXT DEFAULT 'Europe/Moscow',
        first_day_of_week INTEGER DEFAULT 1,
        time_format TEXT DEFAULT '24h',                   -- '24h' | '12h': clock in every panel timestamp
        totp_secret TEXT,                                 -- base32 TOTP secret; NULL = 2FA never configured
        totp_enabled INTEGER DEFAULT 0,                   -- 1 = second factor required at login
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS user_api_keys (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        key_name TEXT NOT NULL,
        api_key TEXT NOT NULL UNIQUE,
        permissions TEXT DEFAULT 'read',
        allowed_tools TEXT,                               -- JSON list of MCP tool names; NULL = every tool the permission allows
        last_used DATETIME,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    );

    -- One row per MCP tool call that can change data, written BEFORE the call
    -- (status 'pending') and finished after it ('ok' / 'error'). A call whose
    -- row cannot be written is never made, so every change an agent made
    -- through MCP is on record. Keeps key_name: the key may be deleted later.
    CREATE TABLE IF NOT EXISTS mcp_write_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        key_id INTEGER,
        key_name TEXT,
        user_id INTEGER,
        tool TEXT NOT NULL,
        arguments TEXT,
        status TEXT NOT NULL DEFAULT 'pending',
        result TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        finished_at DATETIME
    );
    CREATE INDEX IF NOT EXISTS idx_mcp_write_log_created ON mcp_write_log(created_at);

    CREATE TABLE IF NOT EXISTS geo_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        countries TEXT NOT NULL,
        is_template INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS conversion_types (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        status_values TEXT NOT NULL,
        next_statuses TEXT,
        record_conversion INTEGER DEFAULT 1,
        record_revenue INTEGER DEFAULT 1,
        send_postback INTEGER DEFAULT 1,
        affect_cap INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS custom_metrics (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        formula TEXT NOT NULL,
        format TEXT DEFAULT 'number',
        decimals INTEGER DEFAULT 2,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS bot_ips (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ip_or_cidr TEXT NOT NULL UNIQUE,
        source TEXT DEFAULT 'manual',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS bot_signatures (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        signature TEXT NOT NULL UNIQUE,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS system_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        level TEXT DEFAULT 'INFO',
        message TEXT NOT NULL,
        context TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS audit_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER,
        action TEXT NOT NULL,
        resource TEXT,
        resource_id TEXT,
        context TEXT,
        ip TEXT,
        user_agent TEXT,
        status_code INTEGER DEFAULT 200,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS s2s_postbacks_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        conversion_id INTEGER,
        url TEXT NOT NULL,
        status_code INTEGER,
        response TEXT,
        headers_json TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (conversion_id) REFERENCES conversions(id) ON DELETE SET NULL
    );

    CREATE TABLE IF NOT EXISTS telegram_bot_chats (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        chat_id TEXT NOT NULL UNIQUE,
        username TEXT,
        first_name TEXT,
        language TEXT DEFAULT 'ru',
        notify_conversions INTEGER DEFAULT 1,
        notify_daily INTEGER DEFAULT 1,
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS pixel_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        traffic_source TEXT NOT NULL DEFAULT 'facebook',
        niche TEXT DEFAULT 'General',
        name TEXT NOT NULL,
        pixel_id TEXT NOT NULL,
        token TEXT NOT NULL DEFAULT '',
        event_url TEXT,
        test_event_code TEXT,
        events TEXT DEFAULT 'PageView,Lead,Purchase',
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE INDEX IF NOT EXISTS idx_pixel_profiles_traffic_source ON pixel_profiles(traffic_source);
    CREATE INDEX IF NOT EXISTS idx_pixel_profiles_niche ON pixel_profiles(niche);

    CREATE TABLE IF NOT EXISTS campaign_pixels (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER NOT NULL,
        pixel_profile_id INTEGER,
        type TEXT NOT NULL,
        pixel_id TEXT NOT NULL,
        token TEXT,
        events TEXT DEFAULT 'PageView,Lead',
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
        FOREIGN KEY (pixel_profile_id) REFERENCES pixel_profiles(id) ON DELETE CASCADE
    );

    CREATE TABLE IF NOT EXISTS app_configs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER,
        name TEXT NOT NULL,
        config_key TEXT NOT NULL UNIQUE,
        config_json TEXT NOT NULL DEFAULT '{}',
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL
    );

    CREATE TABLE IF NOT EXISTS schema_migrations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        version INTEGER NOT NULL UNIQUE,
        description TEXT,
        status TEXT DEFAULT 'pending',
        executed_at DATETIME
    );

    CREATE TABLE IF NOT EXISTS aggregator_connections (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        affiliate_network_id INTEGER,
        name TEXT NOT NULL,
        engine TEXT NOT NULL DEFAULT 'generic',
        auth_type TEXT DEFAULT 'api_key',
        credentials_json TEXT,
        base_url TEXT,
        deal_type TEXT DEFAULT 'cpa',
        baseline REAL DEFAULT 0,
        click_id_param TEXT DEFAULT 'sub_id',
        field_mapping_json TEXT,
        sync_interval_hours INTEGER DEFAULT 2,
        last_sync_at DATETIME,
        last_sync_status TEXT,
        last_sync_error TEXT,
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (affiliate_network_id) REFERENCES affiliate_networks(id) ON DELETE SET NULL
    );

    CREATE TABLE IF NOT EXISTS revenue_records (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        connection_id INTEGER NOT NULL,
        external_id TEXT,
        click_id TEXT,
        player_id TEXT,
        event_type TEXT DEFAULT 'ftd',
        amount REAL DEFAULT 0.00,
        currency TEXT DEFAULT 'USD',
        country TEXT,
        brand TEXT,
        sub_id TEXT,
        event_date DATE,
        raw_json TEXT,
        is_matched INTEGER DEFAULT 0,
        amount_original REAL,
        currency_original TEXT,
        updated_at DATETIME,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (connection_id) REFERENCES aggregator_connections(id) ON DELETE CASCADE
    );

    CREATE TABLE IF NOT EXISTS aggregator_sync_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        connection_id INTEGER NOT NULL,
        status TEXT NOT NULL,
        records_fetched INTEGER DEFAULT 0,
        records_matched INTEGER DEFAULT 0,
        records_new INTEGER DEFAULT 0,
        error_message TEXT,
        duration_ms INTEGER DEFAULT 0,
        date_from DATE,
        date_to DATE,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (connection_id) REFERENCES aggregator_connections(id) ON DELETE CASCADE
    );

    CREATE TABLE IF NOT EXISTS media_folders (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        name          TEXT NOT NULL,
        owner_user_id INTEGER,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS media_assets (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        owner_user_id INTEGER,
        folder_id     INTEGER,
        orig_name     TEXT NOT NULL DEFAULT '',
        stored_name   TEXT NOT NULL,
        sha256        TEXT NOT NULL DEFAULT '',
        mime          TEXT NOT NULL DEFAULT '',
        size          INTEGER NOT NULL DEFAULT 0,
        width         INTEGER,
        height        INTEGER,
        is_active     INTEGER NOT NULL DEFAULT 1,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        deleted_at    DATETIME
    );

    CREATE INDEX IF NOT EXISTS idx_media_assets_folder ON media_assets(folder_id, is_active);
    CREATE INDEX IF NOT EXISTS idx_media_assets_owner  ON media_assets(owner_user_id);
    CREATE INDEX IF NOT EXISTS idx_media_assets_sha256 ON media_assets(sha256);

    CREATE TABLE IF NOT EXISTS push_subscriptions (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        click_id      TEXT,
        endpoint      TEXT NOT NULL,
        p256dh        TEXT NOT NULL,
        auth          TEXT NOT NULL,
        expiration_time INTEGER,
        user_agent    TEXT,
        country_code  TEXT,
        language      TEXT,
        is_active     INTEGER NOT NULL DEFAULT 1,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_seen_at  DATETIME
    );
    CREATE UNIQUE INDEX IF NOT EXISTS idx_push_subscriptions_endpoint ON push_subscriptions(endpoint);
    CREATE INDEX IF NOT EXISTS idx_push_subscriptions_active ON push_subscriptions(is_active, created_at);

    ";

    $pdo->exec($init_sql);

    // Migrations for existing tables gracefully
    try {
        $pdo->exec("ALTER TABLE domains ADD COLUMN group_id INTEGER");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE domains ADD COLUMN is_noindex INTEGER DEFAULT 0");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE domains ADD COLUMN https_only INTEGER DEFAULT 0");
    }
    catch (\Exception $e) {
    }

    try {
        $pdo->exec("ALTER TABLE offers ADD COLUMN is_archived INTEGER DEFAULT 0");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE offers ADD COLUMN archived_at DATETIME");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE affiliate_networks ADD COLUMN is_archived INTEGER DEFAULT 0");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE affiliate_networks ADD COLUMN archived_at DATETIME");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE traffic_sources ADD COLUMN is_archived INTEGER DEFAULT 0");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE traffic_sources ADD COLUMN archived_at DATETIME");
    }
    catch (\Exception $e) {
    }

    try {
        $pdo->exec("ALTER TABLE users ADD COLUMN language TEXT DEFAULT 'ru'");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE users ADD COLUMN timezone TEXT DEFAULT 'Europe/Moscow'");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE users ADD COLUMN first_day_of_week INTEGER DEFAULT 1");
    }
    catch (\Exception $e) {
    }

    // Clicks table backward-compatible migrations (older installs may miss these columns)
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN source_id INTEGER");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN parameters_json TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN country_code TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN region TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN city TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN latitude REAL");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN longitude REAL");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN zipcode TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN timezone TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN os TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN browser TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN language TEXT");
    }
    catch (\Exception $e) {
    }
    try {
        $pdo->exec("ALTER TABLE clicks ADD COLUMN accept_language_raw TEXT");
    }
    catch (\Exception $e) {
    }

    // Insert default geo profile templates
    $geoTemplates = [
        ['USA and Canada', ['US', 'CA']],
        ['West Europe', ['GB', 'DE', 'FR', 'IT', 'AT', 'CH', 'ES', 'NL', 'BE', 'DK', 'SE', 'NO', 'PT', 'FI', 'IS', 'IE', 'LI', 'LU', 'MC', 'AD', 'GI', 'GR', 'MT', 'SM', 'VA', 'FO', 'CY']],
        ['Europe', ['AL', 'GB', 'DE', 'FR', 'IT', 'AT', 'CH', 'ES', 'NL', 'BE', 'DK', 'SE', 'NO', 'PT', 'FI', 'IS', 'IE', 'LI', 'LU', 'MC', 'AD', 'GI', 'GR', 'MT', 'SM', 'VA', 'FO', 'CY', 'BY', 'BA', 'BG', 'HR', 'CZ', 'EE', 'HU', 'LV', 'LT', 'MK', 'MD', 'ME', 'PL', 'RO', 'RS', 'SK', 'SI']],
        ['exUSSR', ['AM', 'AZ', 'BY', 'EE', 'GE', 'KZ', 'KG', 'LV', 'LT', 'MD', 'RU', 'TJ', 'TM', 'UA', 'UZ']],
        ['English-Speaking', ['US', 'GB', 'CA', 'AU', 'NZ', 'IE', 'ZA', 'SG', 'JM', 'TT', 'GY', 'BB']],
        ['German-Speaking', ['AT', 'CH', 'LI', 'LU', 'DE']],
        ['French-Speaking', ['FR', 'MC', 'LU', 'CD', 'MG', 'CI', 'CM', 'BF', 'NE', 'SN', 'ML', 'BE']],
        ['Portuguese-Speaking', ['AO', 'BR', 'PT', 'CV', 'GW', 'MZ', 'ST', 'GQ', 'MU']],
        ['Spanish-Speaking', ['CO', 'ES', 'AR', 'MX', 'VE', 'PE', 'CL', 'EC', 'GT', 'CU', 'DO', 'HN', 'BO', 'SV', 'NI', 'PY', 'CR', 'UY', 'PA', 'GQ']],
        ['Italian-Speaking', ['IT', 'CH', 'SM', 'VA', 'MT', 'HR', 'SI']],
        ['North America', ['AI', 'AG', 'AW', 'BS', 'BB', 'BZ', 'BM', 'VI', 'CA', 'KY', 'CR', 'CU', 'DO', 'SV', 'GL', 'GD', 'GP', 'GT', 'HT', 'HN', 'JM', 'MQ', 'MX', 'MS', 'NL', 'NI', 'PA', 'PR', 'KN', 'LC', 'PM', 'VC', 'TT', 'TC', 'US']],
        ['USA, Canada and Europe', ['US', 'CA', 'AL', 'GB', 'DE', 'FR', 'IT', 'AT', 'CH', 'ES', 'NL', 'BE', 'DK', 'SE', 'NO', 'PT', 'FI', 'IS', 'IE', 'LI', 'LU', 'MC', 'AD', 'GI', 'GR', 'MT', 'SM', 'VA', 'FO', 'CY', 'BY', 'BA', 'BG', 'HR', 'CZ', 'EE', 'HU', 'LV', 'LT', 'MK', 'MD', 'ME', 'PL', 'RO', 'RS', 'SK', 'SI']],
        ['English-Speaking and West Europe', ['US', 'GB', 'CA', 'AU', 'NZ', 'IE', 'ZA', 'SG', 'JM', 'TT', 'GY', 'BB', 'DE', 'FR', 'IT', 'AT', 'CH', 'ES', 'NL', 'BE', 'DK', 'SE', 'NO', 'PT', 'FI', 'IS', 'LI', 'LU', 'MC', 'AD', 'GI', 'GR', 'MT', 'SM', 'VA', 'FO', 'CY']],
        ['English-Speaking and Europe', ['US', 'GB', 'CA', 'AU', 'NZ', 'IE', 'ZA', 'SG', 'JM', 'TT', 'GY', 'BB', 'AL', 'DE', 'FR', 'IT', 'AT', 'CH', 'ES', 'NL', 'BE', 'DK', 'SE', 'NO', 'PT', 'FI', 'IS', 'LI', 'LU', 'MC', 'AD', 'GI', 'GR', 'MT', 'SM', 'VA', 'FO', 'CY', 'BY', 'BA', 'BG', 'HR', 'CZ', 'EE', 'HU', 'LV', 'LT', 'MK', 'MD', 'ME', 'PL', 'RO', 'RS', 'SK', 'SI']],
        // Asia
        ['Asia', ['AF', 'BD', 'BT', 'BN', 'KH', 'CN', 'IN', 'ID', 'JP', 'KZ', 'KP', 'KR', 'KG', 'LA', 'MY', 'MV', 'MN', 'MM', 'NP', 'PK', 'PH', 'SG', 'LK', 'TW', 'TJ', 'TH', 'TL', 'TM', 'UZ', 'VN']],
        ['East Asia', ['CN', 'JP', 'KP', 'KR', 'TW', 'MN']],
        ['Southeast Asia', ['BN', 'KH', 'ID', 'LA', 'MY', 'MM', 'PH', 'SG', 'TH', 'TL', 'VN']],
        ['South Asia', ['AF', 'BD', 'BT', 'IN', 'MV', 'NP', 'PK', 'LK']],
        ['Central Asia', ['KZ', 'KG', 'TJ', 'TM', 'UZ']],
        ['Middle East', ['BH', 'CY', 'EG', 'IR', 'IQ', 'IL', 'JO', 'KW', 'LB', 'OM', 'PS', 'QA', 'SA', 'SY', 'TR', 'AE', 'YE']],
        ['Gulf Countries', ['BH', 'KW', 'OM', 'QA', 'SA', 'AE']],
        // Latin America
        ['Latin America', ['AR', 'BO', 'BR', 'CL', 'CO', 'CR', 'CU', 'DO', 'EC', 'SV', 'GT', 'HT', 'HN', 'MX', 'NI', 'PA', 'PY', 'PE', 'PR', 'UY', 'VE']],
        ['South America', ['AR', 'BO', 'BR', 'CL', 'CO', 'EC', 'GY', 'PY', 'PE', 'SR', 'UY', 'VE']],
        ['Central America', ['BZ', 'CR', 'SV', 'GT', 'HN', 'NI', 'PA']],
        ['Caribbean', ['AI', 'AG', 'AW', 'BS', 'BB', 'BM', 'VG', 'KY', 'CU', 'DM', 'DO', 'GD', 'GP', 'HT', 'JM', 'MQ', 'MS', 'PR', 'KN', 'LC', 'VC', 'TT', 'TC', 'VI']],
        // Africa
        ['Africa', ['DZ', 'AO', 'BJ', 'BW', 'BF', 'BI', 'CV', 'CM', 'CF', 'TD', 'KM', 'CG', 'CD', 'CI', 'DJ', 'EG', 'GQ', 'ER', 'SZ', 'ET', 'GA', 'GM', 'GH', 'GN', 'GW', 'KE', 'LS', 'LR', 'LY', 'MG', 'MW', 'ML', 'MR', 'MU', 'MA', 'MZ', 'NA', 'NE', 'NG', 'RW', 'ST', 'SN', 'SC', 'SL', 'SO', 'ZA', 'SS', 'SD', 'TZ', 'TG', 'TN', 'UG', 'ZM', 'ZW']],
        ['North Africa', ['DZ', 'EG', 'LY', 'MA', 'TN', 'EH']],
        ['West Africa', ['BJ', 'BF', 'CV', 'CI', 'GM', 'GH', 'GN', 'GW', 'LR', 'ML', 'MR', 'NE', 'NG', 'SN', 'SL', 'TG']],
        ['East Africa', ['BI', 'KM', 'DJ', 'ER', 'ET', 'KE', 'MG', 'MU', 'MZ', 'RW', 'SC', 'SO', 'TZ', 'UG', 'ZM', 'ZW']],
        ['Southern Africa', ['BW', 'SZ', 'LS', 'NA', 'ZA', 'MZ', 'ZW', 'AO']],
        ['Central Africa', ['AO', 'CM', 'CF', 'TD', 'CG', 'CD', 'GQ', 'GA', 'ST']],
        // Oceania
        ['Oceania', ['AU', 'NZ', 'PG', 'FJ', 'NC', 'PF', 'WS', 'TO', 'VU', 'SB', 'KI', 'TV', 'FM', 'MH', 'PW', 'NR', 'CK']],
    ];

    $stmtGeo = $pdo->prepare("INSERT OR IGNORE INTO geo_profiles (name, countries, is_template) VALUES (?, ?, 1)");
    foreach ($geoTemplates as $tpl) {
        $stmtGeo->execute([$tpl[0], json_encode($tpl[1])]);
    }

    // Insert default settings if not exist
    $defaultSettings = [
        ['postback_key', 'fd12e72'],
        ['currency', 'USD'],
        ['postback_aliases', json_encode(['clickid' => 'subid', 'transaction_id' => 'tid', 'revenue' => 'payout', 'profit' => 'payout', 'type' => 'status'])],
        ['stats_enabled', '1'],
        ['stats_retention_days', '256'],
        ['audit_retention_days', '30'],
        ['landing_token_ttl', '3600'],
        // PHP landings execute uploaded code in the web root. On by default:
        // LeadForge bundles live on order.php/thank_you.php and are unusable
        // without it; still admin-gated in the panel and capped so a hung
        // landing cannot occupy a PHP-FPM worker indefinitely.
        ['allow_php_landings', '1'],
        ['php_landing_timeout', '3'],
        ['archive_retention_days', '30'],
        ['report_display', 'table'],
        ['report_date_type', 'click'],
        ['landing_path', 'landings/'],
        ['s2s_timeout', '10'],
        ['auto_save_campaigns', '0'],
        ['admin_ip_access', '0'],
        ['use_cookies', '1'],
        ['allow_php_in_landings', '0'],
        ['ignore_prefetch', '1'],
        // Global Bot ISP blacklist for cloak streams (Settings → Bots). Matched
        // as whole words against the visitor's ISP+ASN string, so keep entries
        // provider-specific — generic words would hit residential ISPs too.
        ['bot_isp_list', 'facebook,meta,amazon,aws,amazon web services,google,googlebot,google cloud,google fiber,google proxy,digital ocean,digitalocean,hetzner,netstack,beget,kaspersky,microsoft,bingbot,azure,ovh,cloudflare,university of california,terrahost,web hosted group,zscaler,linode,vultr,centurylink,level3,qwarta,host europe,hostinger'],
        ['global_macros', '[]'],
        ['privacy_enabled', '1'],
        // Conversion popups (Settings → Plugins). Disabled by default: an
        // existing install must not suddenly show popups on its landings.
        // Vertical = which text/image pack popup.js renders; '' = neutral.
        // Flexibility knobs: animation (none|fade|zoom|slide), position
        // (center|bottom — bottom is the mobile sheet), lang_mode
        // (auto = navigator.language, forced = always popup_lang), and
        // custom_texts (JSON {title,text,button}) overriding the dictionary.
        ['popup_vertical', ''],
        ['popup_delay', '12'],
        ['popup_require_activity', '1'],
        ['popup_frequency_hours', '24'],
        ['popup_scroll_depth', '0'],
        ['popup_exit_intent', '0'],
        ['popup_designs', 'card,gift,alert'],
        ['popup_image', ''],
        ['popup_amount', ''],
        ['popup_languages', ''],
        ['popup_animation', 'zoom'],
        ['popup_position', 'center'],
        ['popup_accent', ''],
        ['popup_lang_mode', 'auto'],
        ['popup_lang', 'en'],
        ['popup_custom_texts', ''],
        ['telegram_bot_token', ''],
        ['telegram_webhook_set', '0'],
        ['telegram_notify_conversions', '1'],
        ['telegram_daily_time', '21:00'],
        ['recaptcha_v2_site_key', ''],
        ['recaptcha_v2_secret_key', ''],
        ['recaptcha_v3_site_key', ''],
        ['recaptcha_v3_secret_key', ''],
        ['recaptcha_v3_threshold', '0.5'],
        ['turnstile_site_key', ''],
        ['turnstile_secret_key', ''],
        // Link checks (offers and domains on a schedule). Off until the admin
        // turns it on: every check of an offer link is a click in the partner's
        // statistics, so an update must not start sending them on its own.
        ['link_checks_enabled', '0'],
        ['link_checks_offers', 'all'],
        ['link_checks_domains', 'all'],
        ['link_checks_interval_min', '60'],
        ['link_checks_user_agent', ''],
        ['link_checks_autopause', '0'],
        ['link_checks_proxy_mode', 'direct']
    ];
    $stmt = $pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)");
    foreach ($defaultSettings as $s) {
        $stmt->execute($s);
    }

    // ---- v2: store original Keitaro IDs for easier migration/debugging ----
    if ($schemaVersion < 2) {
        $alters = [
            "ALTER TABLE domains ADD COLUMN keitaro_id INTEGER",
            "ALTER TABLE offers ADD COLUMN keitaro_id INTEGER",
            "ALTER TABLE affiliate_networks ADD COLUMN keitaro_id INTEGER",
            "ALTER TABLE campaigns ADD COLUMN keitaro_id INTEGER",
            "ALTER TABLE streams ADD COLUMN keitaro_id INTEGER",
            "ALTER TABLE campaign_postbacks ADD COLUMN keitaro_id INTEGER",
        ];
        foreach ($alters as $sql) {
            try {
                $pdo->exec($sql);
            } catch (Throwable $e) {
                // Ignore on existing installs (column already exists).
            }
        }

        $indexes = [
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_domains_keitaro_id ON domains(keitaro_id)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_offers_keitaro_id ON offers(keitaro_id)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_affiliate_networks_keitaro_id ON affiliate_networks(keitaro_id)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_campaigns_keitaro_id ON campaigns(keitaro_id)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_streams_keitaro_id ON streams(keitaro_id)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_campaign_postbacks_keitaro_id ON campaign_postbacks(keitaro_id)",
        ];
        foreach ($indexes as $sql) {
            try {
                $pdo->exec($sql);
            } catch (Throwable $e) {
                // ignore
            }
        }
    }

    // ---- v3: extend keitaro_id coverage for full migrations ----
    if ($schemaVersion < 3) {
        $alters = [
            "ALTER TABLE landings ADD COLUMN keitaro_id INTEGER",
            "ALTER TABLE traffic_sources ADD COLUMN keitaro_id INTEGER",
        ];
        foreach ($alters as $sql) {
            try {
                $pdo->exec($sql);
            } catch (Throwable $e) {
                // Ignore if already exists.
            }
        }

        $indexes = [
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_landings_keitaro_id ON landings(keitaro_id)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_traffic_sources_keitaro_id ON traffic_sources(keitaro_id)",
        ];
        foreach ($indexes as $sql) {
            try {
                $pdo->exec($sql);
            } catch (Throwable $e) {
                // ignore
            }
        }
    }

    // ---- v4: add token for click API integration ----
    if ($schemaVersion < 4) {
        try {
            $pdo->exec("ALTER TABLE campaigns ADD COLUMN token TEXT");
        } catch (Throwable $e) {
            // Ignore if already exists.
        }
    }

    // Migration 5: Add DNS caching columns to domains table and performance indexes
    if ($schemaVersion < 5) {
        try {
            $pdo->exec("ALTER TABLE domains ADD COLUMN dns_status TEXT");
            $pdo->exec("ALTER TABLE domains ADD COLUMN dns_ip TEXT");
            $pdo->exec("ALTER TABLE domains ADD COLUMN dns_checked_at DATETIME");
            // Create index for faster lookups
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_domains_dns_status ON domains(dns_status)");

            // Performance indexes for affiliate_networks query optimization
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_offers_affiliate_network_id ON offers(affiliate_network_id)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_offers_is_archived ON offers(is_archived)");
            // Composite index for the COUNT query in affiliate_networks endpoint
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_offers_network_archived ON offers(affiliate_network_id, is_archived)");

            // Indexes for affiliate_networks table (used in WHERE and ORDER BY)
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_affiliate_networks_is_archived ON affiliate_networks(is_archived)");

            // Index for campaigns table (used in various queries)
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_campaigns_is_archived ON campaigns(is_archived)");

            // CRITICAL: Index for streams.campaign_id - used in get_campaign!
            // Without this, loading campaigns with many streams is very slow
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_streams_campaign_id ON streams(campaign_id)");

            // Index for campaign_postbacks
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_campaign_postbacks_campaign_id ON campaign_postbacks(campaign_id)");
        } catch (Throwable $e) {
            // Ignore if columns/indexes already exist.
        }
    }

    // Migration 6: Add critical performance indexes for campaign loading
    if ($schemaVersion < 6) {
        try {
            // CRITICAL: Index for streams.campaign_id - used in get_campaign!
            // Without this, loading campaigns with many streams is VERY slow (full table scan)
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_streams_campaign_id ON streams(campaign_id)");

            // Index for campaign_postbacks - also used in get_campaign
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_campaign_postbacks_campaign_id ON campaign_postbacks(campaign_id)");
        } catch (Throwable $e) {
            // Ignore if indexes already exist.
        }
    }

    // Migration 7: Add SSL installation status tracking for domains
    if ($schemaVersion < 7) {
        try {
            $pdo->exec("ALTER TABLE domains ADD COLUMN ssl_status TEXT DEFAULT 'none'");
            $pdo->exec("ALTER TABLE domains ADD COLUMN ssl_error TEXT");

            // Mark existing HTTPS domains as having SSL installed
            $pdo->exec("UPDATE domains SET ssl_status = 'installed' WHERE https_only = 1");
        } catch (Throwable $e) {
            // Ignore if columns already exist.
        }
    }

            // Migration 8: Add URL checking fields to traffic_sources
            if ($schemaVersion < 8) {
                try {
                    $pdo->exec("ALTER TABLE traffic_sources ADD COLUMN url TEXT");
                    $pdo->exec("ALTER TABLE traffic_sources ADD COLUMN http_status TEXT DEFAULT 'unknown'");
                    $pdo->exec("ALTER TABLE traffic_sources ADD COLUMN last_checked DATETIME");
                    $pdo->exec("ALTER TABLE traffic_sources ADD COLUMN status_message TEXT");
                    // Index for faster lookups of sources with URLs
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_traffic_sources_http_status ON traffic_sources(http_status)");
                } catch (Throwable $e) {
                    // Ignore if columns already exist.
                }
            }

            // Migration 9: allow clicks.offer_id to be NULL so a stream with a
            // landing and no offer ("landing only") can log clicks without
            // violating the offers(id) foreign key (which previously caused a 500).
            if ($schemaVersion < 9) {
                try {
                    $offerCol = null;
                    foreach ($pdo->query("PRAGMA table_info(clicks)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                        if ($c['name'] === 'offer_id') {
                            $offerCol = $c;
                            break;
                        }
                    }
                    // Only rebuild if offer_id is still NOT NULL.
                    if ($offerCol && (int) $offerCol['notnull'] === 1) {
                        $createSql = $pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='clicks'")->fetchColumn();
                        if (is_string($createSql) && $createSql !== '') {
                            // Exact column list to copy data faithfully.
                            $colNames = [];
                            foreach ($pdo->query("PRAGMA table_info(clicks)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                                $colNames[] = '"' . $c['name'] . '"';
                            }
                            $colList = implode(', ', $colNames);

                            // Preserve user-defined indexes to recreate after rebuild.
                            $idxSqls = $pdo->query("SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name='clicks' AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);

                            // Clone CREATE, rename table, drop NOT NULL on offer_id.
                            $newSql = preg_replace('/CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?"?clicks"?/i', 'CREATE TABLE clicks_new', $createSql, 1);
                            $newSql = preg_replace('/(\boffer_id\b\s+INTEGER)\s+NOT\s+NULL/i', '$1', $newSql, 1);

                            if ($newSql && strpos($newSql, 'clicks_new') !== false) {
                                $pdo->exec("PRAGMA foreign_keys = OFF");
                                $pdo->exec("BEGIN");
                                $pdo->exec($newSql);
                                $pdo->exec("INSERT INTO clicks_new ($colList) SELECT $colList FROM clicks");
                                $pdo->exec("DROP TABLE clicks");
                                $pdo->exec("ALTER TABLE clicks_new RENAME TO clicks");
                                $pdo->exec("COMMIT");
                                $pdo->exec("PRAGMA foreign_keys = ON");

                                foreach ($idxSqls as $idxSql) {
                                    try {
                                        $pdo->exec($idxSql);
                                    } catch (\Throwable $e) {
                                        // ignore index recreation errors
                                    }
                                }
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        try {
                            $pdo->exec("ROLLBACK");
                        } catch (\Throwable $e2) {
                        }
                    }
                    try {
                        $pdo->exec("PRAGMA foreign_keys = ON");
                    } catch (\Throwable $e3) {
                    }
                    // On failure the schema stays as-is; index.php still guards the
                    // INSERT so visitors never get a 500.
                }
            }

            // Migration 10: Bot Challenge — per-campaign human verification settings
            if ($schemaVersion < 10) {
                try {
                    $pdo->exec("ALTER TABLE campaigns ADD COLUMN challenge_type TEXT DEFAULT 'none'");
                } catch (\Throwable $e) {
                    // Ignore if already exists.
                }
                try {
                    $pdo->exec("ALTER TABLE campaigns ADD COLUMN challenge_custom_code TEXT");
                } catch (\Throwable $e) {
                    // Ignore if already exists.
                }
            }

            // Migration 11: Durable S2S postback queue, cost import, OAuth token store.
            if ($schemaVersion < 11) {
                // s2s_postbacks_log becomes the retry queue: add attempt tracking.
                $s2sCols = [
                    'attempts INTEGER DEFAULT 0',
                    'next_retry_at DATETIME',
                    "status TEXT DEFAULT 'delivered'",
                    'last_error TEXT',
                    'http_code INTEGER',
                    "method TEXT DEFAULT 'GET'",
                    'postback_id INTEGER',
                ];
                foreach ($s2sCols as $colDef) {
                    try {
                        $pdo->exec('ALTER TABLE s2s_postbacks_log ADD COLUMN ' . $colDef);
                    } catch (\Throwable $e) {
                        // Ignore if already exists.
                    }
                }
                // Queue index: pending rows due for retry. CREATE INDEX is idempotent
                // enough for our purposes but we wrap to avoid a hard failure on re-run.
                try {
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_s2s_postbacks_queue ON s2s_postbacks_log(status, next_retry_at)");
                } catch (\Throwable $e) {
                }

                // cost_records — imported spend from traffic sources (FB / Google Ads / ...),
                // parallel to revenue_records. Joined back to clicks via source_campaign_id / ad_id.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS cost_records (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        connection_id INTEGER NOT NULL,
                        external_id TEXT,
                        source_campaign_id TEXT,
                        ad_id TEXT,
                        adset_id TEXT,
                        amount REAL DEFAULT 0.00,
                        currency TEXT DEFAULT 'USD',
                        click_date DATE,
                        raw_json TEXT,
                        is_matched INTEGER DEFAULT 0,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (connection_id) REFERENCES aggregator_connections(id) ON DELETE CASCADE
                    )");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cost_records_conn ON cost_records(connection_id, external_id)");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cost_records_date ON cost_records(click_date)");
                } catch (\Throwable $e) {
                    // Ignore if already exists.
                }

                // oauth_tokens — store for future OAuth2 flows (FB / Google Ads). Today
                // the engines read tokens from aggregator_connections.credentials_json; this
                // table is the forward-compatible home for access/refresh token lifecycles.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_tokens (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        provider TEXT NOT NULL,
                        connection_id INTEGER,
                        access_token TEXT,
                        refresh_token TEXT,
                        expires_at DATETIME,
                        scope TEXT,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (connection_id) REFERENCES aggregator_connections(id) ON DELETE CASCADE
                    )");
                    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_oauth_tokens_provider_conn ON oauth_tokens(provider, connection_id)");
                } catch (\Throwable $e) {
                    // Ignore if already exists.
                }
            }

            if ($schemaVersion < 12) {
                // Migration 12: the queue worker needs to know when a row was last touched
                // so it can reclaim entries left in 'in_flight' by a crashed worker.
                try {
                    $pdo->exec("ALTER TABLE s2s_postbacks_log ADD COLUMN updated_at DATETIME");
                } catch (\Throwable $e) {
                    // Ignore if already exists.
                }
                try {
                    $pdo->exec("UPDATE s2s_postbacks_log SET updated_at = created_at WHERE updated_at IS NULL");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_s2s_postbacks_inflight ON s2s_postbacks_log(status, updated_at)");
                } catch (\Throwable $e) {
                    // Non-critical.
                }
            }

            if ($schemaVersion < 13) {
                // Migration 13: landings gain an explicit action type. Until now the
                // payload alone decided what happened, which meant a landing could
                // only ever render HTML — 404, plain text, "do nothing" and handing
                // the visitor to another campaign had nowhere to live.
                try {
                    $pdo->exec("ALTER TABLE landings ADD COLUMN action_type TEXT DEFAULT ''");
                } catch (\Throwable $e) {
                    // Ignore if already exists.
                }
                try {
                    // Existing action landings kept working by echoing their payload
                    // as HTML, so that is what they are, and an empty one did nothing.
                    $pdo->exec(
                        "UPDATE landings SET action_type = CASE
                            WHEN action_payload IS NULL OR action_payload = '' THEN 'do_nothing'
                            ELSE 'show_html' END
                         WHERE type = 'action' AND (action_type IS NULL OR action_type = '')"
                    );
                } catch (\Throwable $e) {
                    // Non-critical: an empty action_type falls back to the same behaviour.
                }

                // A stream can now decide when the offer is picked. 'before' keeps
                // the existing behaviour — the offer is chosen while the landing is
                // being served — so every existing stream keeps working untouched.
                try {
                    $pdo->exec("ALTER TABLE streams ADD COLUMN offer_selection TEXT DEFAULT 'before'");
                } catch (\Throwable $e) {
                    // Ignore if already exists.
                }
                try {
                    $pdo->exec("UPDATE streams SET offer_selection = 'before' WHERE offer_selection IS NULL OR offer_selection = ''");
                } catch (\Throwable $e) {
                    // Non-critical: an empty value is read as 'before' anyway.
                }
            }

            if ($schemaVersion < 14) {
                // Migration 14: the admin panel can be moved off /admin.php.
                // Empty means "stay at /admin.php", so every existing install
                // keeps the URL its users have bookmarked.
                try {
                    $pdo->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('admin_path', '')");
                } catch (\Throwable $e) {
                    // Non-critical: an absent row reads as empty anyway.
                }
            }

            if ($schemaVersion < 15) {
                // Migration 15: landings gain a slug (so files live in
                // landings/<slug>/ instead of landings/<id>/, matching Keitaro's
                // /lander/<name>) and a redirect_type (so a redirect landing can
                // pick HTTP 302 / JS / meta-refresh like an offer can).
                try {
                    $pdo->exec("ALTER TABLE landings ADD COLUMN slug TEXT DEFAULT ''");
                } catch (\Throwable $e) {
                    // Column may already exist on a half-migrated DB.
                }
                try {
                    $pdo->exec("ALTER TABLE landings ADD COLUMN redirect_type TEXT DEFAULT 'redirect'");
                } catch (\Throwable $e) {
                }

                // Backfill slugs for existing local landings that have none. The
                // folder for these still resolves by id as a fallback, so an empty
                // slug is safe — but generating one lets every landing move to the
                // /lander/<slug> layout on its next edit. Idempotent: only fills
                // rows where slug = ''.
                try {
                    $rows = $pdo->query("SELECT id, name, slug FROM landings WHERE slug IS NULL OR slug = ''")->fetchAll(PDO::FETCH_ASSOC);
                    $used = [];
                    foreach ($rows as $row) {
                        $base = orbitraSlugify($row['name'] ?? ('landing-' . $row['id']));
                        if ($base === '') {
                            $base = 'landing-' . $row['id'];
                        }
                        $slug = $base;
                        $n = 2;
                        while (isset($used[$slug]) || $pdo->query("SELECT 1 FROM landings WHERE slug = " . $pdo->quote($slug) . " LIMIT 1")->fetchColumn()) {
                            $slug = $base . '-' . $n++;
                        }
                        $used[$slug] = true;
                        $pdo->prepare("UPDATE landings SET slug = ? WHERE id = ?")->execute([$slug, $row['id']]);
                    }
                } catch (\Throwable $e) {
                    // Non-critical: an empty slug resolves by id.
                }
            }

            if ($schemaVersion < 16) {
                // Migration 16: certificate issuance retries instead of giving up
                // after one attempt, so it needs to remember how many times it has
                // tried and when — without that there is no way to space attempts
                // and Let's Encrypt's five-failures-per-hour limit gets burned.
                try {
                    $pdo->exec("ALTER TABLE domains ADD COLUMN ssl_attempts INTEGER DEFAULT 0");
                } catch (\Throwable $e) {
                    // Column may already exist on a half-migrated DB.
                }
                try {
                    $pdo->exec("ALTER TABLE domains ADD COLUMN ssl_last_attempt TEXT");
                } catch (\Throwable $e) {
                }
                // A domain left in 'failed' by the old one-shot installer has most
                // likely just never been retried. Put those back in the queue so
                // the worker picks them up on its next run.
                try {
                    $pdo->exec("UPDATE domains SET ssl_status = 'pending', ssl_attempts = 0 WHERE ssl_status = 'failed'");
                } catch (\Throwable $e) {
                    // Non-critical: the worker re-evaluates every domain anyway.
                }
            }

            if ($schemaVersion < 17) {
                // Migration 17: Facebook Conversions API + cost-import correctness.
                //
                // CAPI events are delivered by the same worker as outbound S2S
                // postbacks, so a queue row has to be able to carry a JSON body
                // (and its own proxy) instead of only a URL with a query string.
                $alters = [
                    "ALTER TABLE s2s_postbacks_log ADD COLUMN payload_json TEXT",
                    "ALTER TABLE s2s_postbacks_log ADD COLUMN content_type TEXT",
                    "ALTER TABLE s2s_postbacks_log ADD COLUMN proxy_url TEXT",
                    // Pixel rows gain the server-side half: status→event mapping,
                    // Meta's test event code, API version and an optional egress proxy.
                    "ALTER TABLE campaign_pixels ADD COLUMN mapping_json TEXT",
                    "ALTER TABLE campaign_pixels ADD COLUMN test_event_code TEXT",
                    "ALTER TABLE campaign_pixels ADD COLUMN proxy_url TEXT",
                    "ALTER TABLE campaign_pixels ADD COLUMN api_version TEXT",
                ];
                foreach ($alters as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }

                // Cost import resolves spend to clicks by ad/adset/campaign id for a
                // given day. Without an index on the date that is a full scan of
                // clicks per cost record, which at real traffic volume turns one sync
                // into a minutes-long write lock.
                try {
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_clicks_created_date ON clicks(date(created_at))");
                } catch (\Throwable $e) {
                    // Expression indexes need SQLite 3.9+; matching still works without it.
                }
                try {
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cost_records_conn_ext ON cost_records(connection_id, external_id)");
                } catch (\Throwable $e) {
                }
                try {
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_s2s_queue_pending ON s2s_postbacks_log(status, next_retry_at)");
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 18) {
                // Migration 18: campaign-level URL parameters. The editor's
                // "Параметры" tab used to live only in browser memory, so the
                // macros a campaign link was built from were lost on reopen.
                try {
                    $pdo->exec("ALTER TABLE campaigns ADD COLUMN parameters_json TEXT");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 19) {
                // Migration 19: report indexes.
                //
                // Every report metric is derived from conversions joined on click id,
                // and the campaigns list joins clicks by campaign. Neither had an
                // index, so a dashboard load scanned both tables end to end for each
                // campaign. These three turn that into lookups.
                foreach ([
                    "CREATE INDEX IF NOT EXISTS idx_conversions_click ON conversions(click_id)",
                    "CREATE INDEX IF NOT EXISTS idx_conversions_click_status ON conversions(click_id, status)",
                    "CREATE INDEX IF NOT EXISTS idx_clicks_campaign_created ON clicks(campaign_id, created_at)",
                    "CREATE INDEX IF NOT EXISTS idx_revenue_records_click ON revenue_records(click_id)",
                ] as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Table absent on an older install; the reports fall back to 0.
                    }
                }
            }

            if ($schemaVersion < 20) {
                // Migration 20: honest report-metric flags on clicks.
                //
                // The Keitaro-parity metrics (Bots, Bot %, Proxies, unique clicks by
                // campaign/flow/global, Visitors, Time since LP click) used to render
                // plausible zeros: nothing recorded them. These columns are filled by
                // core/ClickFlags.php right after every click INSERT. Old rows keep the
                // defaults — bots/proxies 0 (unknowable retroactively) and uniqueness 1
                // (period-unique semantics for historical data).
                $alters = [
                    "ALTER TABLE clicks ADD COLUMN is_bot INTEGER DEFAULT 0",
                    "ALTER TABLE clicks ADD COLUMN is_proxy INTEGER DEFAULT 0",
                    "ALTER TABLE clicks ADD COLUMN uniq_campaign INTEGER DEFAULT 1",
                    "ALTER TABLE clicks ADD COLUMN uniq_stream INTEGER DEFAULT 1",
                    "ALTER TABLE clicks ADD COLUMN uniq_global INTEGER DEFAULT 1",
                    "ALTER TABLE clicks ADD COLUMN landing_at TEXT",
                    "ALTER TABLE clicks ADD COLUMN offer_at TEXT",
                ];
                foreach ($alters as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
                // idx_clicks_ip_created was retired by migration 82 (its
                // probes run on the ip prefix of idx_clicks_ip_ua_created);
                // fresh installs never build it. Historical block kept for
                // reference of what shipped pre-1.9.8.
            }

            if ($schemaVersion < 21) {
                // Migration 21: per-stream filter combination logic (AND/OR).
                // Every existing stream keeps AND — the behavior it was built
                // with; OR is opt-in from the stream's FILTERS header.
                try {
                    $pdo->exec("ALTER TABLE streams ADD COLUMN filters_logic TEXT DEFAULT 'and'");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 22) {
                // Migration 22: per-pixel event_source_url for Meta CAPI.
                // Optional thank-you/checkout page URL sent with every event;
                // supports {campaign_url}/{landing_url}/{clickid} macros that
                // postback.php resolves against the converting click.
                try {
                    $pdo->exec("ALTER TABLE campaign_pixels ADD COLUMN event_source_url TEXT");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 23) {
                // Migration 23: dedicated domain groups + Keitaro-style domain
                // attributes (admin access, Cloudflare proxy, registrar/DNS
                // metadata, manual status).
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS domain_groups (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL UNIQUE,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )");
                } catch (\Throwable $e) {}

                // Domains used to share offer_groups for grouping. Carry the
                // group rows a domain actually references into the new table
                // under the same ids, so existing group_id values keep naming
                // the same group.
                try {
                    $pdo->exec("INSERT OR IGNORE INTO domain_groups (id, name, created_at)
                        SELECT og.id, og.name, COALESCE(og.created_at, datetime('now'))
                        FROM offer_groups og
                        WHERE og.id IN (SELECT DISTINCT group_id FROM domains WHERE group_id IS NOT NULL)");
                } catch (\Throwable $e) {}

                // admin_access defaults to 1: flipping existing rows to Deny
                // would lock the operator out of the panel on the very host
                // they are reading it from. Deny stays opt-in per domain.
                $alters = [
                    "ALTER TABLE domains ADD COLUMN admin_access INTEGER DEFAULT 1",
                    "ALTER TABLE domains ADD COLUMN cloudflare_proxy INTEGER DEFAULT 0",
                    "ALTER TABLE domains ADD COLUMN registrar TEXT DEFAULT ''",
                    "ALTER TABLE domains ADD COLUMN dns_provider TEXT DEFAULT ''",
                    "ALTER TABLE domains ADD COLUMN status TEXT DEFAULT 'OK'",
                ];
                foreach ($alters as $sql) {
                    try { $pdo->exec($sql); } catch (\Throwable $e) {}
                }

                // The declared FK on group_id still targets offer_groups, and
                // with foreign_keys=ON deleting an offer group with a matching
                // id would null out unrelated domain groups. Rebuild the table
                // with the FK pointing at domain_groups. Column lists are
                // intersected with what actually exists — installs differ
                // (keitaro_id and the dns_* columns arrived in later
                // migrations) — so a partial column set copies rather than
                // drops. Create-copy-drop-rename order: renaming the old table
                // first would rewrite the domain_id FKs that point at it.
                try {
                    $existingCols = array_map(
                        static fn($r) => (string) $r['name'],
                        $pdo->query("PRAGMA table_info(domains)")->fetchAll(PDO::FETCH_ASSOC)
                    );
                    $canonical = ['id','name','index_campaign_id','catch_404','group_id','is_noindex','https_only','ssl_status','ssl_error','ssl_attempts','ssl_last_attempt','created_at','dns_status','dns_ip','dns_checked_at','keitaro_id','admin_access','cloudflare_proxy','registrar','dns_provider','status'];
                    $common = array_values(array_intersect($existingCols, $canonical));
                    if ($common) {
                        $pdo->exec("PRAGMA foreign_keys = OFF");
                        $pdo->exec("DROP TABLE IF EXISTS domains_v23_tmp");
                        $pdo->exec("CREATE TABLE domains_v23_tmp (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            name TEXT NOT NULL UNIQUE,
                            index_campaign_id INTEGER,
                            catch_404 INTEGER DEFAULT 0,
                            group_id INTEGER,
                            is_noindex INTEGER DEFAULT 0,
                            https_only INTEGER DEFAULT 0,
                            ssl_status TEXT DEFAULT 'none',
                            ssl_error TEXT,
                            ssl_attempts INTEGER DEFAULT 0,
                            ssl_last_attempt TEXT,
                            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                            dns_status TEXT, dns_ip TEXT, dns_reason TEXT DEFAULT '', dns_checked_at DATETIME,
                            keitaro_id INTEGER,
                            admin_access INTEGER DEFAULT 1,
                            cloudflare_proxy INTEGER DEFAULT 0,
                            registrar TEXT DEFAULT '',
                            dns_provider TEXT DEFAULT '',
                            status TEXT DEFAULT 'OK',
                            FOREIGN KEY (index_campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL,
                            FOREIGN KEY (group_id) REFERENCES domain_groups(id) ON DELETE SET NULL
                        )");
                        $colList = implode(', ', $common);
                        $pdo->exec("INSERT INTO domains_v23_tmp ($colList) SELECT $colList FROM domains");
                        $pdo->exec("DROP TABLE domains");
                        $pdo->exec("ALTER TABLE domains_v23_tmp RENAME TO domains");
                        $pdo->exec("PRAGMA foreign_keys = ON");
                    }
                } catch (\Throwable $e) {
                    // The ALTERs above already added the columns, so a failed
                    // rebuild leaves a fully working table with the legacy FK
                    // — only the automatic group cleanup on offer-group delete
                    // stays wrong. Put the original back if the swap died
                    // between DROP and RENAME.
                    try {
                        $hasDomains = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='domains'")->fetchColumn();
                        $hasTmp = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='domains_v23_tmp'")->fetchColumn();
                        if (!$hasDomains && $hasTmp) {
                            $pdo->exec("ALTER TABLE domains_v23_tmp RENAME TO domains");
                        } elseif ($hasTmp) {
                            $pdo->exec("DROP TABLE domains_v23_tmp");
                        }
                    } catch (\Throwable $e2) {}
                    try { $pdo->exec("PRAGMA foreign_keys = ON"); } catch (\Throwable $e2) {}
                }
            }

            if ($schemaVersion < 24) {
                // Migration 24: stream-level "Collect clicks". A stream with
                // collect_clicks=0 still serves its destination, but the visit
                // is never inserted into clicks — white-page fallbacks stop
                // polluting CR/CPA. Default 1 keeps every existing stream
                // counted exactly as before.
                try {
                    $pdo->exec("ALTER TABLE streams ADD COLUMN collect_clicks INTEGER DEFAULT 1");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 25) {
                // Migration 25: campaigns.state. The play/pause toggle writes
                // it and index.php refuses to serve disabled campaigns. It was
                // assumed to exist — landings and offers carry a state column,
                // campaigns never did, on any install.
                try {
                    $pdo->exec("ALTER TABLE campaigns ADD COLUMN state TEXT DEFAULT 'active'");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 26) {
                // Migration 26: reusable Pixel Vault profiles. Campaign pixels
                // keep their existing execution-ready fields and point back to
                // the profile they were attached from; profile edits can then
                // update every linked campaign without changing the CAPI worker.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS pixel_profiles (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        traffic_source TEXT NOT NULL DEFAULT 'facebook',
                        niche TEXT DEFAULT 'General',
                        name TEXT NOT NULL,
                        pixel_id TEXT NOT NULL,
                        token TEXT NOT NULL DEFAULT '',
                        event_url TEXT,
                        test_event_code TEXT,
                        events TEXT DEFAULT 'PageView,Lead,Purchase',
                        is_active INTEGER DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )");
                } catch (\Throwable $e) {
                }
                try {
                    $pdo->exec("ALTER TABLE campaign_pixels ADD COLUMN pixel_profile_id INTEGER");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
                try {
                    // TikTok Events API authenticates with a request header, so
                    // queued JSON deliveries need per-row headers as well as a body.
                    $pdo->exec("ALTER TABLE s2s_postbacks_log ADD COLUMN headers_json TEXT");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
                foreach ([
                    "CREATE INDEX IF NOT EXISTS idx_pixel_profiles_traffic_source ON pixel_profiles(traffic_source)",
                    "CREATE INDEX IF NOT EXISTS idx_pixel_profiles_niche ON pixel_profiles(niche)",
                    "CREATE INDEX IF NOT EXISTS idx_campaign_pixels_profile ON campaign_pixels(pixel_profile_id)",
                ] as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                    }
                }
            }

            if ($schemaVersion < 27) {
                // Migration 27: standalone date index on clicks.
                //
                // The composite (campaign_id, created_at) index covers campaign-
                // scoped ranges, but global date filters (dashboard-wide reports,
                // the campaigns list without a group) cannot use it — the leading
                // column is unconstrained. This one serves those scans.
                try {
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_clicks_created_at ON clicks(created_at)");
                } catch (\Throwable $e) {
                    // Table absent on an older install.
                }
            }

            if ($schemaVersion < 28) {
                // Migration 28: LeadForge 2.0 / CRM Anti-Shaving Vault.
                //
                // crm_leads is the full-fidelity lead snapshot: raw vs E.164
                // phone, every tracking sub-param and UTM/ad attribution field,
                // and the exact network request/response dump. It exists so a
                // network rejecting a lead as "invalid number" can be disproved
                // with the payload that was actually sent. Rejected-with-valid-
                // phone rows are shave suspects; 24h-silent rows are
                // "lost in transit" (computed at read time, not stored).
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS crm_leads (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        click_id VARCHAR(64) NOT NULL,
                        campaign_id INTEGER DEFAULT 0,
                        lander_id INTEGER DEFAULT 0,
                        offer_id VARCHAR(64) DEFAULT '',
                        network VARCHAR(32) NOT NULL DEFAULT 'custom',
                        network_lead_id VARCHAR(128) DEFAULT NULL,
                        product VARCHAR(128) DEFAULT '',
                        customer_name VARCHAR(255) DEFAULT '',
                        raw_phone VARCHAR(64) NOT NULL,
                        clean_phone VARCHAR(64) NOT NULL,
                        price DECIMAL(10, 2) DEFAULT 0.00,
                        payout DECIMAL(10, 2) DEFAULT 0.00,
                        currency VARCHAR(3) DEFAULT 'USD',
                        geo VARCHAR(8) DEFAULT '',
                        ip VARCHAR(45) DEFAULT '',
                        user_agent TEXT DEFAULT '',
                        utm_source VARCHAR(128) DEFAULT '',
                        utm_campaign VARCHAR(128) DEFAULT '',
                        utm_placement VARCHAR(128) DEFAULT '',
                        adset_id VARCHAR(64) DEFAULT '',
                        adset_name VARCHAR(128) DEFAULT '',
                        ad_id VARCHAR(64) DEFAULT '',
                        ad_name VARCHAR(128) DEFAULT '',
                        sub_data_json TEXT DEFAULT '{}',
                        network_request_json TEXT DEFAULT '{}',
                        network_response_json TEXT DEFAULT '{}',
                        status VARCHAR(32) DEFAULT 'lead',
                        status_reason TEXT DEFAULT '',
                        status_source VARCHAR(32) DEFAULT 'form_submit',
                        s2s_postback_status VARCHAR(32) DEFAULT 'pending',
                        is_qa_test INTEGER DEFAULT 0,
                        is_duplicate INTEGER DEFAULT 0,
                        shave_suspect INTEGER DEFAULT 0,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )");
                } catch (\Throwable $e) {
                }
                // leadforge_profiles: per-network send presets. api_key stays
                // empty in seeds — the operator fills it per install, and the
                // generated order.php embeds it at build time anyway.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS leadforge_profiles (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name VARCHAR(128) NOT NULL,
                        network_key VARCHAR(32) NOT NULL,
                        api_endpoint VARCHAR(255) NOT NULL,
                        api_key VARCHAR(255) DEFAULT '',
                        offer_id VARCHAR(64) DEFAULT '',
                        geo VARCHAR(8) DEFAULT '',
                        payout DECIMAL(10, 2) DEFAULT 0.00,
                        currency VARCHAR(3) DEFAULT 'USD',
                        click_id_field VARCHAR(32) DEFAULT 'sub1',
                        custom_headers_json TEXT DEFAULT '{}',
                        payload_template TEXT NOT NULL DEFAULT '{}',
                        api_key_required INTEGER DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )");
                } catch (\Throwable $e) {
                }
                foreach ([
                    "CREATE INDEX IF NOT EXISTS idx_crm_leads_click_id ON crm_leads(click_id)",
                    "CREATE INDEX IF NOT EXISTS idx_crm_leads_network_lead ON crm_leads(network_lead_id)",
                    "CREATE INDEX IF NOT EXISTS idx_crm_leads_clean_phone ON crm_leads(clean_phone)",
                    "CREATE INDEX IF NOT EXISTS idx_crm_leads_status ON crm_leads(status)",
                    "CREATE INDEX IF NOT EXISTS idx_crm_leads_campaign ON crm_leads(campaign_id)",
                    "CREATE INDEX IF NOT EXISTS idx_crm_leads_shave ON crm_leads(shave_suspect)",
                    "CREATE INDEX IF NOT EXISTS idx_crm_leads_created ON crm_leads(created_at)",
                    "CREATE INDEX IF NOT EXISTS idx_leadforge_profiles_network ON leadforge_profiles(network_key)",
                ] as $sql28) {
                    try {
                        $pdo->exec($sql28);
                    } catch (\Throwable $e) {
                    }
                }
                // Seed the networks whose endpoints the generator already
                // speaks, so the table ships populated and Cross mode can show
                // where a detected network would route.
                try {
                    $seed28 = $pdo->prepare("INSERT INTO leadforge_profiles (name, network_key, api_endpoint, click_id_field, api_key_required)
                                             VALUES (?, ?, ?, ?, 1)");
                    foreach ([
                        ['Dr.Cash', 'drcash', 'https://affiliate.dr.cash/api/order/create', 'sub1'],
                        ['LemonAD', 'lemonad', 'https://lemonad.com/api/v2/lead/create', 'click_id'],
                        ['Webvork', 'webvork', 'https://api.webvork.com/v1/lead', 'utm_campaign'],
                        ['Leadbit', 'leadbit', 'http://leadbit.com/api/new-order', 'sub1'],
                        ['Everad', 'everad', 'https://api.everad.com/campaigns/{offer_id}/order', 'sid1'],
                        ['Custom Webhook', 'custom', '', 'subid'],
                    ] as $seedRow28) {
                        try {
                            $seed28->execute($seedRow28);
                        } catch (\Throwable $e) {
                        }
                    }
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 29) {
                // Migration 29: per-type label colors for conversion types.
                //
                // color drives the status badge in the conversions log and the
                // column marker in reports. Empty string = "not customized" —
                // the frontend then falls back to the built-in palette, so the
                // migration UPDATEs only seed the standard names that exist.
                try {
                    $pdo->exec("ALTER TABLE conversion_types ADD COLUMN color TEXT DEFAULT ''");
                } catch (\Throwable $e) {
                    // Column already present (partial install) — colors keep working.
                }
                $defaultTypeColors = [
                    'lead' => '#0ea5e9',
                    'sale' => '#10b981',
                    'rejected' => '#ef4444',
                    'trash' => '#6b7280',
                    'registration' => '#8b5cf6',
                    'deposit' => '#f59e0b',
                ];
                try {
                    $stmt29 = $pdo->prepare("UPDATE conversion_types SET color = ? WHERE LOWER(name) = ? AND (color IS NULL OR color = '')");
                    foreach ($defaultTypeColors as $typeName => $color) {
                        $stmt29->execute([$color, $typeName]);
                    }
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 30) {
                // Migration 30: seed the PHP-landing settings rows on databases
                // that were already at schema 29 when v1.0.4 introduced them.
                // The default-rows block above only runs behind this closure's
                // version guard, so an install updated 1.0.2 -> 1.0.4 skipped it
                // and LeadForge builds failed with php_landings_disabled.
                // INSERT OR IGNORE keeps an explicit '0' (admin turned it off).
                try {
                    $seed30 = $pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)");
                    $seed30->execute(['allow_php_landings', '1']);
                    $seed30->execute(['php_landing_timeout', '3']);
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 31) {
                // Migration 31: Namecheap multi-account. The single legacy
                // connection (nc_api_key/nc_username in settings) becomes the
                // first row of namecheap_accounts, so a v1.0.5 install keeps
                // parking and buying through the same credentials after the
                // upgrade — the legacy settings rows stay untouched for
                // downgrade safety.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS namecheap_accounts (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        username TEXT NOT NULL,
                        api_key TEXT NOT NULL,
                        contact_id TEXT DEFAULT '',
                        sandbox INTEGER DEFAULT 0,
                        last_balance TEXT DEFAULT '',
                        domains_count INTEGER,
                        is_active INTEGER DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )");
                    $legacyNc = $pdo->query("SELECT key, value FROM settings WHERE key IN ('nc_api_key','nc_username','nc_sandbox','nc_address_id')");
                    $legacy = [];
                    foreach ($legacyNc->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $legacy[$row['key']] = (string) $row['value'];
                    }
                    if (trim($legacy['nc_api_key'] ?? '') !== '' && trim($legacy['nc_username'] ?? '') !== '') {
                        $seed31 = $pdo->prepare("INSERT INTO namecheap_accounts (name, username, api_key, contact_id, sandbox) VALUES (?, ?, ?, ?, ?)");
                        $seed31->execute([
                            trim($legacy['nc_username']),
                            trim($legacy['nc_username']),
                            trim($legacy['nc_api_key']),
                            (string) ($legacy['nc_address_id'] ?? ''),
                            ((string) ($legacy['nc_sandbox'] ?? '0')) === '1' ? 1 : 0,
                        ]);
                    }
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 32) {
                // Migration 32: Cloudflare multi-account — the mirror of
                // migration 31. The legacy single token (cf_api_token) becomes
                // row #1 of cloudflare_accounts, and domains get dns_account_id
                // to pin "which account manages this domain's DNS" (paired with
                // the existing dns_provider column: 'cloudflare' or
                // 'namecheap' + the id in that provider's accounts table).
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS cloudflare_accounts (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        api_token TEXT NOT NULL,
                        ssl_mode TEXT DEFAULT 'flexible',
                        proxied INTEGER DEFAULT 1,
                        zones_count INTEGER,
                        is_active INTEGER DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )");
                    try {
                        $pdo->exec("ALTER TABLE domains ADD COLUMN dns_account_id INTEGER");
                    } catch (\Throwable $e) {
                        // Column already present (partial install).
                    }
                    $legacyCf = $pdo->query("SELECT key, value FROM settings WHERE key IN ('cf_api_token','cf_proxied','cf_ssl_mode')");
                    $legacy = [];
                    foreach ($legacyCf->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $legacy[$row['key']] = (string) $row['value'];
                    }
                    if (trim($legacy['cf_api_token'] ?? '') !== '') {
                        $seed32 = $pdo->prepare("INSERT INTO cloudflare_accounts (name, api_token, ssl_mode, proxied) VALUES (?, ?, ?, ?)");
                        $seed32->execute([
                            'Cloudflare',
                            trim($legacy['cf_api_token']),
                            in_array(($legacy['cf_ssl_mode'] ?? ''), ['flexible', 'full', 'strict'], true) ? $legacy['cf_ssl_mode'] : 'flexible',
                            (($legacy['cf_proxied'] ?? '1') !== '0') ? 1 : 0,
                        ]);
                    }
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 33) {
                // Migration 33: attribute historical conversions to their click.
                //
                // conversions has carried campaign_id / offer_id / sub_id_1..5 /
                // ip / user_agent since the beginning, but the postback handler
                // never filled them, so every conversion ingested from an
                // affiliate network sat in the log as an unlinked row: the
                // conversions log showed no campaign or offer, and its
                // campaign/offer filters matched nothing. postback.php stamps new
                // conversions now; this copies the same dimensions onto the rows
                // written before it did. Conversions whose click no longer exists
                // are left alone — there is nothing to attribute them to.
                try {
                    require_once __DIR__ . '/core/ConversionAttribution.php';
                    orbitraBackfillConversionAttribution($pdo);
                } catch (\Throwable $e) {
                    // A failed backfill costs history, not new data — never block
                    // the schema bump (and therefore every request) on it.
                }
            }

            if ($schemaVersion < 34) {
                // Migration 34: incoming_postbacks_log — audit trail for all
                // postback requests, including rejections. Without this, rejected
                // postbacks (unknown subid, missing status, unmapped status) leave
                // no trace anywhere in the product, making debugging impossible.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS incoming_postbacks_log (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        remote_ip TEXT,
                        request_uri TEXT,
                        params_json TEXT,
                        click_id TEXT,
                        matched INTEGER DEFAULT 0,
                        campaign_id INTEGER,
                        original_status TEXT,
                        status TEXT,
                        payout REAL DEFAULT 0.00,
                        currency TEXT DEFAULT 'USD',
                        result TEXT,
                        error TEXT,
                        conversion_id INTEGER,
                        source TEXT DEFAULT 'postback'
                    )");
                    foreach ([
                        "CREATE INDEX IF NOT EXISTS idx_incoming_postbacks_created ON incoming_postbacks_log(created_at)",
                        "CREATE INDEX IF NOT EXISTS idx_incoming_postbacks_click ON incoming_postbacks_log(click_id)",
                        "CREATE INDEX IF NOT EXISTS idx_incoming_postbacks_source ON incoming_postbacks_log(source)",
                    ] as $sql) {
                        try { $pdo->exec($sql); } catch (\Throwable $e) {}
                    }
                } catch (\Throwable $e) {
                    // Non-critical: the postback still works without the log.
                }
            }

            if ($schemaVersion < 35) {
                // Migration 35: DNS reason column for Cloudflare-aware domain DNS states.
                //
                // The dns_status column only stored 'active' or 'pending' with no
                // explanation. Cloudflare-proxied domains were permanently stuck on
                // 'pending' because their resolved IP (a Cloudflare edge) never
                // matched the origin server IP. This adds dns_reason to persist
                // WHY a domain is in its state and enables distinguishing:
                // - Active (direct connection)
                // - Active (Cloudflare proxied)
                // - Awaiting DNS (does not resolve)
                // - Wrong IP (resolves to wrong address)
                try {
                    $pdo->exec("ALTER TABLE domains ADD COLUMN dns_reason TEXT DEFAULT ''");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
                // Backfill existing domains with a reason based on current state.
                // Domains marked active are assumed direct; pending ones get a
                // placeholder reason that will be corrected on the next DNS check.
                try {
                    $pdo->exec("UPDATE domains SET dns_reason = 'direct' WHERE dns_status = 'active' AND (dns_reason IS NULL OR dns_reason = '')");
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 36) {
                // Migration 36: Unmapped status recording and retroactive remapping.
                //
                // Previously, unmapped network statuses were rejected with a 400 and
                // no conversion was written. This caused silent data loss and blocked
                // CAPI firing for leads like "hold" that later convert.
                //
                // This migration adds a color column to conversion_types (if not already
                // present from migration 29) and ensures the table can support unmapped
                // status discovery and one-click mapping.
                //
                // The main logic change is in postback.php: unmapped statuses are now
                // recorded with status='custom' and original_status preserved, rather
                // than being rejected. They don't affect counters until mapped.
                try {
                    $pdo->exec("ALTER TABLE conversion_types ADD COLUMN color TEXT DEFAULT ''");
                } catch (\Throwable $e) {
                    // Column already present from migration 29.
                }

                // Ensure conversions table has original_status column (should exist,
                // but verify for databases created from older schemas).
                try {
                    $pdo->exec("ALTER TABLE conversions ADD COLUMN original_status TEXT");
                } catch (\Throwable $e) {
                    // Column already present.
                }
            }

            if ($schemaVersion < 37) {
                // Migration 37: ORB-014 Custom SSL certificate paths for Cloudflare Full Strict.
                //
                // Cloudflare Full Strict mode requires a valid certificate on the origin.
                // While Orbitra auto-generates self-signed certificates for Full mode,
                // Full Strict requires either a Cloudflare Origin CA certificate or a
                // custom certificate. This migration adds columns to store custom cert paths.
                //
                // Note: The actual certificate files must be placed on the server by the
                // operator. See docs/CLOUDFLARE_FULL_STRICT_SSL.md for instructions.
                try {
                    $pdo->exec("ALTER TABLE domains ADD COLUMN custom_ssl_cert TEXT DEFAULT ''");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
                try {
                    $pdo->exec("ALTER TABLE domains ADD COLUMN custom_ssl_key TEXT DEFAULT ''");
                } catch (\Throwable $e) {
                    // Column already present.
                }
                try {
                    $pdo->exec("ALTER TABLE domains ADD COLUMN ssl_source TEXT DEFAULT 'auto'");
                } catch (\Throwable $e) {
                    // Column already present.
                }

                // ssl_source values:
                // 'auto' - Automatically managed (Let's Encrypt or self-signed)
                // 'letsencrypt' - Let's Encrypt certificate
                // 'self_signed' - Self-signed certificate
                // 'cloudflare_origin' - Cloudflare Origin CA certificate
                // 'custom' - Custom certificate installed manually
            }

            if ($schemaVersion < 38) {
                // Migration 38: Cloak observability — verdict persistence.
                //
                // Adds cloak verdict, reason codes, and network fact columns to the
                // clicks table. Every cloak routing decision is now persisted with its
                // verdict, reason codes, and the network facts it was based on.
                //
                // Columns added:
                // - cloak_verdict: 'money', 'passive_safe', 'targeting_safe', 'js_safe', or NULL
                // - cloak_reasons: comma-separated reason codes (e.g. 'geo_country,device_type')
                // - is_safe_page: denormalised flag for cheap report filtering (1 = safe page)
                // - isp: ISP name from geo lookup
                // - asn: AS number with 'AS' prefix (e.g. 'AS12345')
                // - proxy_type: IP2Proxy proxy type (DCH, VPN, RES, etc.)
                // - cloak_sensitivity: sensitivity level in force for this decision
                //
                // Historical rows keep NULL verdicts; UI renders NULL as '—'.

                $cloakColumns = [
                    'cloak_verdict' => 'TEXT DEFAULT NULL',
                    'cloak_reasons' => 'TEXT DEFAULT NULL',
                    'is_safe_page' => 'INTEGER DEFAULT 0',
                    'isp' => 'TEXT DEFAULT NULL',
                    'asn' => 'TEXT DEFAULT NULL',
                    'proxy_type' => 'TEXT DEFAULT NULL',
                    'cloak_sensitivity' => 'TEXT DEFAULT NULL',
                ];

                foreach ($cloakColumns as $col => $def) {
                    try {
                        $pdo->exec("ALTER TABLE clicks ADD COLUMN $col $def");
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }

                // Index for safe-page filtering in campaign reports.
                try {
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_clicks_safe ON clicks(campaign_id, is_safe_page, created_at)");
                } catch (\Throwable $e) {
                    // Index already exists.
                }

                // W3.3: Suppressed-hit counter table.
                // Tracks clicks that were not persisted due to safe-page suppression
                // or collect_clicks=0. Allows operators to see "something arrived"
                // even when clicks are not logged.
                try {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS cloak_suppressed_stats (
                            campaign_id INTEGER NOT NULL,
                            stream_id   INTEGER,
                            day         TEXT NOT NULL,
                            verdict     TEXT NOT NULL,
                            reason      TEXT NOT NULL DEFAULT '',
                            hits        INTEGER NOT NULL DEFAULT 0,
                            PRIMARY KEY (campaign_id, stream_id, day, verdict, reason)
                        )
                    ");
                } catch (\Throwable $e) {
                    // Table already exists.
                }

                // W3.1: Pin legacy behaviour for existing cloak streams and add new keys.
                // - Write explicit dont_record_safe_clicks=true to all cloak streams
                // - Map legacy dont_record_safe_clicks to new log_safe_clicks and exclude_safe_from_reports
                // This ensures no existing installation changes behaviour after upgrade.
                try {
                    $pdo->beginTransaction();

                    // First, update all cloak streams to have explicit dont_record_safe_clicks
                    $stmt = $pdo->prepare("
                        UPDATE streams
                        SET schema_custom_json = json_set(
                            json_set(schema_custom_json, '$.dont_record_safe_clicks', true),
                            '$.dont_record_safe_clicks_explicit', true
                        )
                        WHERE schema_type = 'cloak'
                          AND json_extract(schema_custom_json, '$.dont_record_safe_clicks') IS NULL
                    ");
                    $stmt->execute();

                    // Map legacy dont_record_safe_clicks to new split keys
                    // When dont_record_safe_clicks=true and new keys are absent:
                    // - log_safe_clicks = false (don't log)
                    // - exclude_safe_from_reports = true (exclude from metrics - already implied by no logging)
                    $stmt = $pdo->prepare("
                        UPDATE streams
                        SET schema_custom_json = json_set(
                            json_set(
                                json_set(schema_custom_json, '$.log_safe_clicks', false),
                                '$.exclude_safe_from_reports', true
                            ),
                            '$.dont_record_safe_clicks_mapped', true
                        )
                        WHERE schema_type = 'cloak'
                          AND json_extract(schema_custom_json, '$.dont_record_safe_clicks') = true
                          AND json_extract(schema_custom_json, '$.log_safe_clicks') IS NULL
                    ");
                    $stmt->execute();

                    // For streams that already have dont_record_safe_clicks=false or the new keys,
                    // ensure exclude_safe_from_reports has a sensible default (true = safe default)
                    $stmt = $pdo->prepare("
                        UPDATE streams
                        SET schema_custom_json = json_set(
                            schema_custom_json,
                            '$.exclude_safe_from_reports',
                            COALESCE(
                                json_extract(schema_custom_json, '$.exclude_safe_from_reports'),
                                true
                            )
                        )
                        WHERE schema_type = 'cloak'
                          AND json_extract(schema_custom_json, '$.exclude_safe_from_reports') IS NULL
                    ");
                    $stmt->execute();

                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    // Don't fail the whole migration for this; log and continue
                    error_log('Orbitra W3.1 migration failed: ' . $e->getMessage());
                }
            }

            if ($schemaVersion < 39) {
                // Migration 39: Stream rotation auto-optimisation audit log.
                //
                // Every weight reallocation the rotation optimiser cron makes
                // writes one row per changed item: stream, item, old/new
                // weight, the metric value and sample size the decision was
                // based on, and the rolling window it looked at — so "why is
                // LP2 now at 34%" is a query, not a guess.
                //
                // Rows are keyed by the rotation key stored inside the
                // stream's schema_custom_json (campaign save DELETEs and
                // re-INSERTs stream rows, so stream ids churn); stream_id and
                // stream_name are informational snapshots of the decision
                // moment.

                try {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS stream_rotation_log (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            campaign_id INTEGER NOT NULL,
                            rotation_key TEXT NOT NULL,
                            stream_id INTEGER,
                            stream_name TEXT,
                            list_type TEXT NOT NULL,
                            item_id INTEGER NOT NULL,
                            item_name TEXT,
                            old_weight INTEGER NOT NULL,
                            new_weight INTEGER NOT NULL,
                            metric TEXT NOT NULL,
                            metric_value REAL,
                            sample_size INTEGER NOT NULL DEFAULT 0,
                            window_from TEXT NOT NULL,
                            window_to TEXT NOT NULL,
                            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                        )
                    ");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_stream_rotation_log_key
                                ON stream_rotation_log(rotation_key, created_at)");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_stream_rotation_log_campaign
                                ON stream_rotation_log(campaign_id, created_at)");
                } catch (\Throwable $e) {
                    // Table/index already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 40) {
                // Migration 40: Ad-entity status cache for the report toggles.
                //
                // ad_entity_statuses does one live Graph call per ad / adset /
                // ad_campaign row (~25 on an ad-level report). Under a rate
                // limit every call failed and every report open retried all of
                // them — the account never got a window to clear the limit.
                // Successes cache for 5 minutes (only a status changed in
                // Facebook's own UI can be missed; panel toggles write
                // through ad_entity_toggle_status), failures for 15 minutes —
                // a cached failure serves nothing rather than a fabricated
                // ACTIVE, and the toggle keeps its optimistic mark.
                try {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS ad_entity_status_cache (
                            entity_id TEXT PRIMARY KEY,
                            status TEXT NOT NULL DEFAULT '',
                            effective TEXT NOT NULL DEFAULT '',
                            ok INTEGER NOT NULL DEFAULT 0,
                            fetched_at TEXT NOT NULL DEFAULT (datetime('now'))
                        )
                    ");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ad_entity_status_cache_fetched
                                ON ad_entity_status_cache(fetched_at)");
                } catch (\Throwable $e) {
                    // Table/index already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 41) {
                // Migration 41: reset the SSL backoff of domains falsely
                // failed by the incomplete_chain conflation (Bug 1 in
                // docs/TZ_SSL_CHAIN_AND_PRIVACY.md). A root-only
                // /etc/letsencrypt made the chain check read 0 blocks, and the
                // worker marked healthy certificates failed — each false
                // verdict also fed the retry ladder, up to a 12-hour backoff.
                // The worker re-verifies immediately now; these rows must not
                // sit in the stale backoff until it expires on its own.
                try {
                    $pdo->exec("UPDATE domains
                                SET ssl_status = 'pending',
                                    ssl_error = NULL,
                                    ssl_attempts = 0,
                                    ssl_last_attempt = NULL
                                WHERE ssl_status = 'failed'
                                  AND ssl_error LIKE '%incomplete_chain%'");
                } catch (\Throwable $e) {
                    // Column set unchanged since the domains table exists.
                }
            }

            if ($schemaVersion < 42) {
                // Migration 42: per-campaign access scoping (issue #6).
                // owner_user_id marks the user a campaign belongs to — the
                // "Own + Selected" permission level resolves visibility from
                // it plus the explicitly assigned ids in
                // permissions_json.campaigns.items. Legacy campaigns are
                // backfilled to the first admin so an upgrade never silently
                // orphans existing campaigns away from full-scope workflows.
                // Fresh installs already get the column from the base DDL.
                // The ALTER carries no REFERENCES clause: SQLite would then
                // enforce the FK on every insert, and hand-built DBs (and the
                // migration-extraction tests) have no users table. A dangling
                // owner_user_id resolves exactly like NULL — unowned.
                try {
                    $pdo->exec("ALTER TABLE campaigns ADD COLUMN owner_user_id INTEGER");
                } catch (\Throwable $e) {
                    // Column already exists (fresh install) — nothing to do.
                }
                try {
                    $pdo->exec("UPDATE campaigns
                                SET owner_user_id = (SELECT MIN(id) FROM users WHERE role = 'admin')
                                WHERE owner_user_id IS NULL");
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 43) {
                // Migration 43: PWA landings + their funnel beacons.
                //
                // landings.config_json holds the PWA constructor config. The
                // `pwa` key inside it marks a landing as a generated PWA —
                // everything else stays a plain local landing, so the click
                // router, rotation and cloak need no new type. The generator
                // (core/PwaLanding.php) renders that config into static files
                // inside the landing dir.
                //
                // clicks.pwa_* keep the honest funnel written by the
                // /pixel.gif?action=pwa beacon:
                //   pwa_intent_at  — tap on the Install button (before the prompt)
                //   pwa_install_at — appinstalled (Android) / first standalone
                //                    open on iOS; NULL-guard in the UPDATE is the
                //                    dedup — the click row IS the install gate
                //   pwa_open_at / pwa_open_count — standalone reopens, throttled
                //                    by the endpoint (one per 10 min per click)
                $alters = [
                    "ALTER TABLE landings ADD COLUMN config_json TEXT",
                    "ALTER TABLE clicks ADD COLUMN pwa_intent_at TEXT",
                    "ALTER TABLE clicks ADD COLUMN pwa_install_at TEXT",
                    "ALTER TABLE clicks ADD COLUMN pwa_open_at TEXT",
                    "ALTER TABLE clicks ADD COLUMN pwa_open_count INTEGER DEFAULT 0",
                ];
                foreach ($alters as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            if ($schemaVersion < 44) {
                // Migration 44: media library (docs/media-core-v1.md).
                //
                // Shared image library behind the MediaPicker: media_assets rows
                // are metadata only — the bytes live in uploads/media/<ab>/ as
                // server-named, extension-whitelisted image files (see
                // orbitraMediaStoreUpload() in api.php). Soft delete keeps the
                // picked-in pages intact: is_active = 0 hides the asset from the
                // gallery and the picker, the file itself stays on disk. Deleting
                // a folder never deletes files — they fall back to the root
                // (folder_id NULL), mirroring the tracker convention the gallery
                // was modelled on.
                $pdo->exec("CREATE TABLE IF NOT EXISTS media_folders (
                    id            INTEGER PRIMARY KEY AUTOINCREMENT,
                    name          TEXT NOT NULL,
                    owner_user_id INTEGER,
                    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("CREATE TABLE IF NOT EXISTS media_assets (
                    id            INTEGER PRIMARY KEY AUTOINCREMENT,
                    owner_user_id INTEGER,
                    folder_id     INTEGER,
                    orig_name     TEXT NOT NULL DEFAULT '',
                    stored_name   TEXT NOT NULL,
                    sha256        TEXT NOT NULL DEFAULT '',
                    mime          TEXT NOT NULL DEFAULT '',
                    size          INTEGER NOT NULL DEFAULT 0,
                    width         INTEGER,
                    height        INTEGER,
                    is_active     INTEGER NOT NULL DEFAULT 1,
                    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                    deleted_at    DATETIME
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_media_assets_folder ON media_assets(folder_id, is_active)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_media_assets_owner  ON media_assets(owner_user_id)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_media_assets_sha256 ON media_assets(sha256)");
            }

            if ($schemaVersion < 45) {
                // Migration 45: push subscriber base (own VAPID, no intermediaries).
                //
                // One row per browser push endpoint — UNIQUE(endpoint) makes the
                // upsert in /push_subscribe idempotent: a re-subscribe rotates the
                // keys instead of duplicating the row. click_id keeps the funnel
                // attribution (the PWA page posts it along with the subscription),
                // is_active goes 0 when the endpoint starts answering 404/410
                // (push bases age 10-20% per month). The clicks.push_* columns
                // follow the pwa_* pattern: written by the pixel beacon with a
                // NULL-guard, so the click row is the dedup gate.
                $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
                    id            INTEGER PRIMARY KEY AUTOINCREMENT,
                    click_id      TEXT,
                    endpoint      TEXT NOT NULL,
                    p256dh        TEXT NOT NULL,
                    auth          TEXT NOT NULL,
                    expiration_time INTEGER,
                    user_agent    TEXT,
                    country_code  TEXT,
                    language      TEXT,
                    is_active     INTEGER NOT NULL DEFAULT 1,
                    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                    last_seen_at  DATETIME
                )");
                $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_push_subscriptions_endpoint ON push_subscriptions(endpoint)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_push_subscriptions_active ON push_subscriptions(is_active, created_at)");
                $alters = [
                    "ALTER TABLE clicks ADD COLUMN push_prompted_at TEXT",
                    "ALTER TABLE clicks ADD COLUMN push_subscribed_at TEXT",
                    "ALTER TABLE clicks ADD COLUMN push_declined_at TEXT",
                ];
                foreach ($alters as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }

                // Seed the "PWA Presets" gallery folder (see the function above);
                // the media_folders listing re-runs it to catch artwork added
                // to the repo after this migration already stamped the DB.
                orbitraSeedPwaGallery($pdo);
            }

            if ($schemaVersion < 46) {
                // Migration 46: push sending (phase 4). push_messages holds the
                // RAW texts — {subid}-style macros expand at send time
                // (PushMacros), so queued copies never go stale. push_queue is
                // the cursor of the delivery worker: due = pending AND
                // run_at <= now, batched ≤300 per run; a (message,
                // subscription) pair is enqueued at most once (NOT EXISTS).
                // push_sends is the per-delivery log behind the panel's
                // sent/failed counters. clicks.push_clicks counts arrivals
                // from push links (the link carries the subscriber's click_id
                // as subid, so conversions attribute via regular postbacks).
                $pdo->exec("CREATE TABLE IF NOT EXISTS push_messages (
                    id            INTEGER PRIMARY KEY AUTOINCREMENT,
                    title         TEXT NOT NULL DEFAULT '',
                    text          TEXT NOT NULL DEFAULT '',
                    icon_url      TEXT,
                    link_url      TEXT,
                    kind          TEXT NOT NULL DEFAULT 'manual',
                    event         TEXT,
                    delay_seconds INTEGER NOT NULL DEFAULT 0,
                    segment       TEXT NOT NULL DEFAULT 'all',
                    active        INTEGER NOT NULL DEFAULT 1,
                    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("CREATE TABLE IF NOT EXISTS push_queue (
                    id              INTEGER PRIMARY KEY AUTOINCREMENT,
                    message_id      INTEGER NOT NULL,
                    subscription_id INTEGER NOT NULL,
                    run_at          DATETIME,
                    status          TEXT NOT NULL DEFAULT 'pending',
                    attempts        INTEGER NOT NULL DEFAULT 0,
                    last_code       INTEGER
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_push_queue_due ON push_queue(status, run_at)");
                $pdo->exec("CREATE TABLE IF NOT EXISTS push_sends (
                    id              INTEGER PRIMARY KEY AUTOINCREMENT,
                    message_id      INTEGER NOT NULL,
                    subscription_id INTEGER NOT NULL,
                    ok              INTEGER NOT NULL DEFAULT 0,
                    response_code   INTEGER,
                    sent_at         DATETIME DEFAULT CURRENT_TIMESTAMP
                )");
                try {
                    $pdo->exec("ALTER TABLE clicks ADD COLUMN push_clicks INTEGER DEFAULT 0");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 47) {
                // Migration 47: direct "domain → PWA" binding. A nullable
                // domains.pwa_landing_id points the domain's root at a PWA
                // landing without the campaign+stream hop: index.php logs an
                // organic click and serves the store page straight from "/"
                // so the install URL stays clean. Several domains may bind
                // the same PWA; a domain binds at most one. Explicit
                // ?campaign_id=/?_lp=1 on the root keep winning over the
                // binding (see index.php).
                try {
                    $pdo->exec("ALTER TABLE domains ADD COLUMN pwa_landing_id INTEGER");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
                // The offer a domain-bound PWA's {lp_url} transitions to. A
                // domain has no stream, so the organic click carries no offer
                // of its own — this column is what makes the store's offer
                // button work on a direct domain: the root server appends
                // offer_id= to the /?_lp=1 link it renders.
                try {
                    $pdo->exec("ALTER TABLE domains ADD COLUMN pwa_offer_id INTEGER");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }

                // Organic PWA clicks still need a campaigns row: clicks has a
                // real FK on campaign_id (enforced on builds compiled with
                // foreign keys on), so "campaign_id 0" is not portable. The
                // system campaign is archived, so it never appears in the
                // campaigns table, yet every root visit attributes to it —
                // the Click Log and the campaign reports show the PWA funnel
                // as their own line item. Recreated on the fly by index.php
                // if an operator ever deletes it.
                $pdo->prepare("INSERT INTO campaigns (name, alias, token, is_archived, archived_at, state)
                    SELECT 'PWA organic (system)', 'orbitra-pwa-organic', 'organic', 1, datetime('now'), 'active'
                    WHERE NOT EXISTS (SELECT 1 FROM campaigns WHERE alias = 'orbitra-pwa-organic')")->execute();
            }

            if ($schemaVersion < 48) {
                // Migration 48: WHY a visitor never became a push subscriber.
                // push_declined_at answers "the visitor said no"; this column
                // answers "the pipe broke" — nokey (VAPID not generated when
                // the installed app was viewed), unsupported/insecure (no
                // PushManager in this browser or context), error/timeout
                // (subscribe or the subscribe POST failed), denied/dismissed
                // (rides the decline stamp). Written by the pwa pixel kinds
                // decline/pushfail; NULL-guarded at both write sites, so a
                // replayed beacon cannot overwrite a stored cause.
                try {
                    $pdo->exec("ALTER TABLE clicks ADD COLUMN push_fail_reason TEXT");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 49) {
                // Migration 49: how long the visitor actually stayed on the
                // landing — INDEPENDENTLY of whether they went on to the offer.
                //
                // landing_at/offer_at only ever produce a number for visitors
                // who clicked through, so a landing that bores everyone away
                // reports nothing at all: the exact case an operator needs to
                // see. These two columns are written by the
                // /pixel.gif?action=lp beacon that every tracker-served
                // landing (and kclient.js/tracking.js on external ones) sends
                // while the page is open:
                //   lp_seconds — visible (unfocused time excluded) seconds on
                //                the landing; the endpoint stores MAX(), so a
                //                late heartbeat only ever raises it and a
                //                replay cannot lower it
                //   lp_scroll  — deepest scroll reached, 0-100 %; answers
                //                "did they read it or bounce off the hero"
                $alters = [
                    "ALTER TABLE clicks ADD COLUMN lp_seconds INTEGER",
                    "ALTER TABLE clicks ADD COLUMN lp_scroll INTEGER",
                ];
                foreach ($alters as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            if ($schemaVersion < 50) {
                // Migration 50: where a bot IP entry came from.
                //
                // Clear All was one DELETE over the whole table, so purging a
                // handful of hand-added entries also wiped anything imported
                // alongside them. `source` scopes that button. Existing rows
                // default to 'manual', which is exactly what they are — before
                // this there was nothing else to be.
                try {
                    $pdo->exec("ALTER TABLE bot_ips ADD COLUMN source TEXT DEFAULT 'manual'");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
                try {
                    $pdo->exec("UPDATE bot_ips SET source = 'manual' WHERE source IS NULL OR source = ''");
                } catch (\Throwable $e) {
                    // Nothing to backfill.
                }
            }

            if ($schemaVersion < 51) {
                // Migration 51: per-screen PWA funnel (docs/pwa-push.md, the
                // funnel section). The renderer's flow beacons every screen it
                // shows via /pixel.gif?action=pwa&kind=screen&screen=<id>:
                //
                //   clicks.pwa_entry_screen — FIRST flow screen this click saw
                //     (NULL-guarded: the click row is the dedup gate, like every
                //     pwa_* column); the report "entry screen" dimension.
                //   clicks.pwa_last_screen — LAST screen shown; last-write-wins,
                //     the "exit screen" of the funnel card.
                //
                //   pwa_screen_views — the raw 1:N event log behind per-screen
                //     counts (a click can see several screens, and one screen
                //     several times — columns on clicks cannot hold that).
                //     Capped per click by the pixel endpoint, so a parked tab
                //     cycling screens cannot pump the table.
                $alters = [
                    "ALTER TABLE clicks ADD COLUMN pwa_entry_screen TEXT",
                    "ALTER TABLE clicks ADD COLUMN pwa_last_screen TEXT",
                ];
                foreach ($alters as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
                $pdo->exec("CREATE TABLE IF NOT EXISTS pwa_screen_views (
                    id         INTEGER PRIMARY KEY AUTOINCREMENT,
                    click_id   TEXT NOT NULL,
                    landing_id INTEGER,
                    screen     TEXT NOT NULL DEFAULT '',
                    created_at TEXT DEFAULT (datetime('now'))
                )");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pwa_screen_views_click
                            ON pwa_screen_views(click_id, screen)");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pwa_screen_views_landing
                            ON pwa_screen_views(landing_id, screen, created_at)");
            }

            if ($schemaVersion < 52) {
                // Migration 52: CAPI idempotency checks run inside the short
                // conversion write transaction. Restrict the lookup to this
                // conversion instead of scanning the historical delivery log.
                // No backfill or replay: existing rows and statuses stay intact.
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_s2s_postbacks_conversion
                            ON s2s_postbacks_log(conversion_id)");
                // Keep the browser-update signing key out of the public settings
                // API, including read-only API keys. Created lazily by matching.
                $pdo->exec("CREATE TABLE IF NOT EXISTS meta_matching_keys (
                    id INTEGER PRIMARY KEY CHECK (id = 1),
                    secret TEXT NOT NULL
                )");
            }

            if ($schemaVersion < 53) {
                // Migration 53: a hop to a stream's "Direct URL" is an offer
                // click. It has no offer_id (the URL is not a catalog offer),
                // so every Clicks figure — which keys on offer_id > 0 — showed
                // 0 for direct-URL campaigns while Visitors counted thousands.
                // index.php now flags those hops; the backfill marks existing
                // clicks of streams that are configured with a direct URL
                // today (clicks of streams re-created by pre-1.5.14 saves
                // cannot be tied back and stay uncounted).
                try {
                    $pdo->exec("ALTER TABLE clicks ADD COLUMN direct_offer INTEGER DEFAULT 0");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
                try {
                    $pdo->exec("UPDATE clicks SET direct_offer = 1
                        WHERE COALESCE(offer_id, 0) = 0 AND COALESCE(landing_id, 0) = 0
                          AND COALESCE(is_safe_page, 0) = 0
                          AND stream_id IN (
                            SELECT id FROM streams
                            WHERE COALESCE(schema_type, 'redirect') = 'redirect'
                              AND json_valid(schema_custom_json)
                              AND TRIM(COALESCE(json_extract(schema_custom_json, '$.direct_url'), '')) != ''
                          )");
                } catch (\Throwable $e) {
                    error_log('Orbitra migration 53 backfill: ' . $e->getMessage());
                }
            }

            if ($schemaVersion < 54) {
                // Migration 54: TOTP two-factor login (audit item #20).
                // totp_secret holds the base32 secret while the user enrolls
                // (totp_enabled stays 0 until a valid code confirms the app
                // scanned it correctly); totp_enabled = 1 makes the panel
                // login demand a code. CLI password resets clear both — an
                // operator locked out of their authenticator must not stay
                // locked out of the panel.
                $alters = [
                    "ALTER TABLE users ADD COLUMN totp_secret TEXT",
                    "ALTER TABLE users ADD COLUMN totp_enabled INTEGER DEFAULT 0",
                ];
                foreach ($alters as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            if ($schemaVersion < 55) {
                // Migration 55: ua_hash for the IP_UA uniqueness probes (load
                // ТЗ, acceptance blocker 2). crc32 of the user agent lets
                // every (ip, ua) lookup — uniqueness, debounce, ClickFlags —
                // seek an index instead of scanning every click of a busy
                // carrier IP. The index itself is NOT built here: on
                // multi-million-row tables that means minutes under the write
                // lock, and clicks would pile into the spool behind a web
                // request. cli/click_spool_cron.php builds it once, gated by
                // the settings flag below; until then the probes still work,
                // just as the old range scans.
                try {
                    $pdo->exec("ALTER TABLE clicks ADD COLUMN ua_hash INTEGER");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
                try {
                    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('clicks_ua_index_state', 'pending')")->execute();
                } catch (\Throwable $e) {
                    // A settings hiccup must not fail the migration: without
                    // the flag the index is simply never built and the probes
                    // keep working without it.
                }
            }

            if ($schemaVersion < 56) {
                // Migration 56: pointer_activity — the landing timer reports
                // whether the visitor ever moved the mouse / touched the
                // screen. NULL (the default) means "not measured", so every
                // pre-migration click and every hit without a landing stays
                // out of the possible-bots metric without a backfill.
                try {
                    $pdo->exec("ALTER TABLE clicks ADD COLUMN pointer_activity INTEGER");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 57) {
                // Migration 57: Dynadot multi-account — the counterpart of
                // namecheap_accounts (migration 31). One API key per account;
                // domains pin it through dns_provider='dynadot' +
                // dns_account_id, like the Namecheap and Cloudflare pins.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS dynadot_accounts (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        api_key TEXT NOT NULL,
                        sandbox INTEGER DEFAULT 0,
                        last_balance TEXT DEFAULT '',
                        domains_count INTEGER,
                        is_active INTEGER DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )");
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 58) {
                // Migration 58: a default "Revshare" conversion type. Revshare
                // networks post status=revshare for every payout, and without a
                // mapping it lands as an unmapped/custom status that does not
                // reach profit — every operator ended up creating the same type
                // by hand. Counts as profit only: not a new conversion (the FTD
                // already was), no S2S postback, no cap. Skipped when any type
                // already maps "revshare" or a type is named that way, so a
                // hand-made one is never duplicated or overridden.
                try {
                    $hasRevshare = false;
                    foreach ($pdo->query("SELECT name, status_values FROM conversion_types")->fetchAll(PDO::FETCH_ASSOC) as $ct58) {
                        if (strcasecmp(trim((string) $ct58['name']), 'revshare') === 0) {
                            $hasRevshare = true;
                            break;
                        }
                        foreach (explode(',', (string) $ct58['status_values']) as $v58) {
                            if (strtolower(trim($v58)) === 'revshare') {
                                $hasRevshare = true;
                                break 2;
                            }
                        }
                    }
                    if (!$hasRevshare) {
                        $pdo->prepare("INSERT OR IGNORE INTO conversion_types (name, status_values, next_statuses, record_conversion, record_revenue, send_postback, affect_cap, color) VALUES (?, ?, '', 0, 1, 0, 0, ?)")
                            ->execute(['Revshare', 'revshare', '#EAB308']);
                    }
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 59) {
                // Migration 59: the host a click arrived on. ADD COLUMN is
                // O(1) in SQLite — no table rewrite on a multi-million-row
                // clicks table. Old rows stay NULL (shown as "-").
                try {
                    $pdo->exec("ALTER TABLE clicks ADD COLUMN domain TEXT");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 60) {
                // Migration 60: push engagement. push_messages gains a banner
                // image (Chrome Android's rich notification layout) and
                // geo/language targeting — comma lists matched against
                // push_subscriptions at enqueue time (core/PushQueue.php).
                // push_sends.clicked_at records the first tap on a delivery so
                // per-message CTR is one JOIN. clicks.push_click_at is the
                // throttle/dedup timestamp behind the pixel's pushclick kind
                // (same 10-minute window as pwa_open_at); the push_clicks
                // counter column itself has existed since migration 46 with
                // no writer — the writer arrives with the SW beacon.
                $alters60 = [
                    "ALTER TABLE push_messages ADD COLUMN image_url TEXT",
                    "ALTER TABLE push_messages ADD COLUMN countries TEXT",
                    "ALTER TABLE push_messages ADD COLUMN languages TEXT",
                    "ALTER TABLE push_sends ADD COLUMN clicked_at DATETIME",
                    "ALTER TABLE clicks ADD COLUMN push_click_at TEXT",
                ];
                foreach ($alters60 as $sql60) {
                    try {
                        $pdo->exec($sql60);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            if ($schemaVersion < 61) {
                // Migration 61: agency commission. See the version map above.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS agencies (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        fee_percent REAL NOT NULL DEFAULT 0,
                        fee_model TEXT NOT NULL DEFAULT 'percent',
                        contacts TEXT NOT NULL DEFAULT '',
                        payment_terms TEXT NOT NULL DEFAULT '',
                        notes TEXT NOT NULL DEFAULT '',
                        created_at DATETIME DEFAULT (datetime('now'))
                    )");
                } catch (\Throwable $e) {
                    // Table already present on a half-migrated DB.
                }
                $alters61 = [
                    "ALTER TABLE aggregator_connections ADD COLUMN agency_id INTEGER",
                    "ALTER TABLE cost_records ADD COLUMN fee_amount REAL NOT NULL DEFAULT 0",
                    "ALTER TABLE clicks ADD COLUMN fee REAL NOT NULL DEFAULT 0",
                ];
                foreach ($alters61 as $sql61) {
                    try {
                        $pdo->exec($sql61);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
                try {
                    // The rematch window query scans by (connection_id, click_date).
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cost_records_conn_date ON cost_records(connection_id, click_date)");
                } catch (\Throwable $e) {
                }
            }

            if ($schemaVersion < 62) {
                // Migration 62: platform-side ad metadata. See the version map
                // above. UNIQUE(platform, level, external_id) makes the sync an
                // upsert; connection_id/parent_id keep the entity tree for the
                // "Cabinet › Campaign › Adset" drill path.
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS ad_entities (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        platform TEXT NOT NULL,
                        level TEXT NOT NULL,
                        external_id TEXT NOT NULL,
                        name TEXT NOT NULL DEFAULT '',
                        status TEXT,
                        parent_id TEXT,
                        connection_id INTEGER,
                        first_seen_at DATETIME,
                        last_seen_at DATETIME,
                        UNIQUE(platform, level, external_id)
                    )");
                } catch (\Throwable $e) {
                }
                $alters62 = [
                    "ALTER TABLE cost_records ADD COLUMN impressions INTEGER",
                    "ALTER TABLE cost_records ADD COLUMN platform_clicks INTEGER",
                ];
                foreach ($alters62 as $sql62) {
                    try {
                        $pdo->exec($sql62);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            if ($schemaVersion < 63) {
                // Migration 63: creative library. See the version map above.
                $alters63 = [
                    "ALTER TABLE media_assets ADD COLUMN source TEXT NOT NULL DEFAULT 'upload'",
                    "ALTER TABLE media_assets ADD COLUMN kind TEXT NOT NULL DEFAULT 'image'",
                    "ALTER TABLE media_assets ADD COLUMN thumb_name TEXT",
                    "ALTER TABLE media_assets ADD COLUMN phash TEXT",
                    "ALTER TABLE media_assets ADD COLUMN first_seen_at DATETIME",
                    "ALTER TABLE media_assets ADD COLUMN last_seen_at DATETIME",
                    "ALTER TABLE media_assets ADD COLUMN ai_status TEXT",
                    "ALTER TABLE media_assets ADD COLUMN tags TEXT NOT NULL DEFAULT '[]'",
                    "ALTER TABLE clicks ADD COLUMN ad_ref TEXT",
                ];
                foreach ($alters63 as $sql63) {
                    try {
                        $pdo->exec($sql63);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
                $tables63 = [
                    // An asset ↔ platform-id binding. One asset can serve two
                    // platforms (same video re-uploaded), one platform id maps
                    // to exactly one asset — the upsert target of the sync.
                    "CREATE TABLE IF NOT EXISTS creative_refs (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        asset_id INTEGER NOT NULL,
                        platform TEXT NOT NULL,
                        ref_type TEXT NOT NULL,
                        ref_id TEXT NOT NULL,
                        created_at DATETIME DEFAULT (datetime('now')),
                        UNIQUE(platform, ref_type, ref_id)
                    )",
                    // An asset ↔ ad binding: which ads ran the file, with the
                    // parent chain for the "Cabinet › Campaign › Adset" drill
                    // and the ad's own text (the platform's title/body).
                    "CREATE TABLE IF NOT EXISTS creative_usages (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        asset_id INTEGER NOT NULL,
                        platform TEXT NOT NULL,
                        ad_id TEXT NOT NULL,
                        adset_id TEXT,
                        campaign_id TEXT,
                        connection_id INTEGER,
                        ad_text TEXT NOT NULL DEFAULT '',
                        ad_title TEXT NOT NULL DEFAULT '',
                        first_seen_at DATETIME DEFAULT (datetime('now')),
                        last_seen_at DATETIME DEFAULT (datetime('now')),
                        UNIQUE(asset_id, platform, ad_id)
                    )",
                    // The per-day aggregate behind the library's metrics; days
                    // are the platform's own calendar days (cost_records
                    // .click_date), tracker counters bucketed into the same
                    // day by the owning connection's timezone.
                    "CREATE TABLE IF NOT EXISTS creative_daily (
                        asset_id INTEGER NOT NULL,
                        day TEXT NOT NULL,
                        spend REAL NOT NULL DEFAULT 0,
                        fee REAL NOT NULL DEFAULT 0,
                        impressions INTEGER NOT NULL DEFAULT 0,
                        platform_clicks INTEGER NOT NULL DEFAULT 0,
                        tracker_clicks INTEGER NOT NULL DEFAULT 0,
                        visitors INTEGER NOT NULL DEFAULT 0,
                        installs INTEGER NOT NULL DEFAULT 0,
                        registrations INTEGER NOT NULL DEFAULT 0,
                        ftd INTEGER NOT NULL DEFAULT 0,
                        revenue REAL NOT NULL DEFAULT 0,
                        updated_at DATETIME,
                        PRIMARY KEY (asset_id, day)
                    )",
                    // Work items for the file worker: what to download, where
                    // the bytes belong (asset bound later, when the refs are
                    // known), and how the last attempt went.
                    "CREATE TABLE IF NOT EXISTS creative_fetch_queue (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        connection_id INTEGER NOT NULL,
                        platform TEXT NOT NULL,
                        kind TEXT NOT NULL,
                        url TEXT NOT NULL,
                        ref_type TEXT NOT NULL,
                        ref_id TEXT NOT NULL,
                        ad_id TEXT NOT NULL DEFAULT '',
                        adset_id TEXT NOT NULL DEFAULT '',
                        campaign_id TEXT NOT NULL DEFAULT '',
                        status TEXT NOT NULL DEFAULT 'pending',
                        attempts INTEGER NOT NULL DEFAULT 0,
                        error TEXT,
                        created_at DATETIME DEFAULT (datetime('now')),
                        updated_at DATETIME DEFAULT (datetime('now')),
                        UNIQUE(platform, ref_type, ref_id, kind)
                    )",
                ];
                foreach ($tables63 as $sql63) {
                    try {
                        $pdo->exec($sql63);
                    } catch (\Throwable $e) {
                        // Table already present on a half-migrated DB.
                    }
                }
                $indexes63 = [
                    "CREATE INDEX IF NOT EXISTS idx_creative_refs_asset ON creative_refs(asset_id)",
                    "CREATE INDEX IF NOT EXISTS idx_creative_usages_ad ON creative_usages(platform, ad_id)",
                    "CREATE INDEX IF NOT EXISTS idx_creative_fetch_pending ON creative_fetch_queue(status, created_at)",
                    "CREATE INDEX IF NOT EXISTS idx_clicks_ad_ref ON clicks(ad_ref)",
                ];
                foreach ($indexes63 as $sql63) {
                    try {
                        $pdo->exec($sql63);
                    } catch (\Throwable $e) {
                    }
                }
            }

            if ($schemaVersion < 64) {
                // Migration 64: in-app escape funnel timestamps. See the
                // version map above.
                $alters64 = [
                    "ALTER TABLE clicks ADD COLUMN pwa_inapp_escape_at TEXT",
                    "ALTER TABLE clicks ADD COLUMN pwa_ext_return_at TEXT",
                ];
                foreach ($alters64 as $sql64) {
                    try {
                        $pdo->exec($sql64);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            if ($schemaVersion < 65) {
                // Migration 65: push engagement phase 2. See the version map.
                $alters65 = [
                    "ALTER TABLE push_sends ADD COLUMN viewed_at DATETIME",
                    "ALTER TABLE push_subscriptions ADD COLUMN timezone TEXT",
                    "ALTER TABLE push_messages ADD COLUMN local_time INTEGER NOT NULL DEFAULT 0",
                    "ALTER TABLE offers ADD COLUMN country_values TEXT NOT NULL DEFAULT '[]'",
                ];
                foreach ($alters65 as $sql65) {
                    try {
                        $pdo->exec($sql65);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            if ($schemaVersion < 66) {
                // Migration 66: the FB comment cleaner. See the version map.
                $tables66 = [
                    "CREATE TABLE IF NOT EXISTS comment_rulesets (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        connection_ids TEXT NOT NULL DEFAULT '[]',
                        action TEXT NOT NULL DEFAULT 'hide',
                        dry_run INTEGER NOT NULL DEFAULT 1,
                        mode TEXT NOT NULL DEFAULT 'rules',
                        include_organic INTEGER NOT NULL DEFAULT 0,
                        block_links INTEGER NOT NULL DEFAULT 0,
                        links_whitelist TEXT NOT NULL DEFAULT '',
                        block_contacts INTEGER NOT NULL DEFAULT 0,
                        emoji_only INTEGER NOT NULL DEFAULT 0,
                        char_repeats INTEGER NOT NULL DEFAULT 0,
                        min_length INTEGER NOT NULL DEFAULT 0,
                        whole_word INTEGER NOT NULL DEFAULT 0,
                        stopwords TEXT NOT NULL DEFAULT '',
                        regexes TEXT NOT NULL DEFAULT '',
                        exceptions TEXT NOT NULL DEFAULT '',
                        state TEXT NOT NULL DEFAULT 'active',
                        created_at DATETIME DEFAULT (datetime('now'))
                    )",
                    "CREATE TABLE IF NOT EXISTS comment_posts (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        connection_id INTEGER NOT NULL,
                        ad_id TEXT NOT NULL DEFAULT '',
                        post_id TEXT NOT NULL,
                        page_id TEXT NOT NULL DEFAULT '',
                        ad_active INTEGER NOT NULL DEFAULT 1,
                        last_check_at DATETIME,
                        next_check_at DATETIME DEFAULT (datetime('now')),
                        check_count INTEGER NOT NULL DEFAULT 0,
                        no_new_count INTEGER NOT NULL DEFAULT 0,
                        UNIQUE(connection_id, post_id)
                    )",
                    "CREATE TABLE IF NOT EXISTS comment_log (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        connection_id INTEGER,
                        ruleset_id INTEGER,
                        post_id TEXT,
                        comment_id TEXT,
                        author_id TEXT,
                        author_name TEXT,
                        text TEXT,
                        matched_rule TEXT,
                        action TEXT,
                        status TEXT NOT NULL DEFAULT 'dry',
                        error TEXT,
                        created_at DATETIME DEFAULT (datetime('now'))
                    )",
                ];
                foreach ($tables66 as $sql66) {
                    try {
                        $pdo->exec($sql66);
                    } catch (\Throwable $e) {
                    }
                }
                $indexes66 = [
                    "CREATE INDEX IF NOT EXISTS idx_comment_posts_due ON comment_posts(connection_id, next_check_at)",
                    "CREATE INDEX IF NOT EXISTS idx_comment_log_created ON comment_log(created_at)",
                    "CREATE INDEX IF NOT EXISTS idx_comment_log_comment ON comment_log(comment_id)",
                ];
                foreach ($indexes66 as $sql66) {
                    try {
                        $pdo->exec($sql66);
                    } catch (\Throwable $e) {
                    }
                }
            }

            if ($schemaVersion < 67) {
                // Migration 67: external PWAs + Telegram attribution. See the
                // version map above.
                $tables67 = [
                    "CREATE TABLE IF NOT EXISTS external_pwas (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        service_key TEXT NOT NULL DEFAULT '',
                        url TEXT NOT NULL DEFAULT '',
                        postback_url TEXT NOT NULL DEFAULT '',
                        state TEXT NOT NULL DEFAULT 'active',
                        installs INTEGER NOT NULL DEFAULT 0,
                        created_at DATETIME DEFAULT (datetime('now'))
                    )",
                    "CREATE TABLE IF NOT EXISTS tg_start (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        click_id TEXT NOT NULL,
                        campaign_id INTEGER,
                        offer_id INTEGER,
                        tg_user_id TEXT NOT NULL,
                        channel_id TEXT NOT NULL DEFAULT '',
                        invite_link TEXT NOT NULL DEFAULT '',
                        joined_at DATETIME,
                        created_at DATETIME DEFAULT (datetime('now'))
                    )",
                ];
                foreach ($tables67 as $sql67) {
                    try {
                        $pdo->exec($sql67);
                    } catch (\Throwable $e) {
                    }
                }
                $alters67 = [
                    "ALTER TABLE clicks ADD COLUMN external_pwa_id INTEGER",
                    "ALTER TABLE clicks ADD COLUMN external_eid TEXT",
                    "ALTER TABLE clicks ADD COLUMN external_install_at DATETIME",
                    "ALTER TABLE offers ADD COLUMN tg_channel_id TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE offers ADD COLUMN tg_window_days INTEGER NOT NULL DEFAULT 2",
                    "ALTER TABLE offers ADD COLUMN tg_welcome TEXT NOT NULL DEFAULT ''",
                ];
                foreach ($alters67 as $sql67) {
                    try {
                        $pdo->exec($sql67);
                    } catch (\Throwable $e) {
                    }
                }
                $indexes67 = [
                    "CREATE INDEX IF NOT EXISTS idx_tg_start_user ON tg_start(tg_user_id, channel_id, created_at)",
                    "CREATE INDEX IF NOT EXISTS idx_tg_start_click ON tg_start(click_id)",
                ];
                foreach ($indexes67 as $sql67) {
                    try {
                        $pdo->exec($sql67);
                    } catch (\Throwable $e) {
                    }
                }
            }

            if ($schemaVersion < 68) {
                $tables68 = [
                    // Ad-funnel bots: the bots a "Telegram channel" offer sends
                    // visitors to. Deliberately NOT the admin bot — strangers
                    // from an ad must never be able to talk to the bot that
                    // reads the panel's statistics.
                    "CREATE TABLE IF NOT EXISTS tg_funnel_bots (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL DEFAULT '',
                        token TEXT NOT NULL,
                        username TEXT NOT NULL DEFAULT '',
                        tg_bot_id TEXT NOT NULL DEFAULT '',
                        is_active INTEGER NOT NULL DEFAULT 1,
                        poll_offset INTEGER NOT NULL DEFAULT 0,
                        webhook_cleared INTEGER NOT NULL DEFAULT 0,
                        last_poll_at DATETIME,
                        last_error TEXT NOT NULL DEFAULT '',
                        created_at DATETIME DEFAULT (datetime('now'))
                    )",
                    // Channels a funnel bot can invite into (it must be an admin
                    // allowed to invite). Filled from my_chat_member updates and
                    // from a manual add (getChat), always under the NUMERIC
                    // chat id Telegram reports in chat_join_request.
                    "CREATE TABLE IF NOT EXISTS tg_funnel_channels (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        bot_id INTEGER NOT NULL,
                        chat_id TEXT NOT NULL,
                        title TEXT NOT NULL DEFAULT '',
                        username TEXT NOT NULL DEFAULT '',
                        can_invite INTEGER NOT NULL DEFAULT 0,
                        updated_at DATETIME DEFAULT (datetime('now')),
                        UNIQUE(bot_id, chat_id)
                    )",
                    // Conversion alerts to a channel/group through the ADMIN bot
                    // (adset-style "Telegram Bot" pixel): which chat, which
                    // statuses, which campaigns, HTML template with macros.
                    "CREATE TABLE IF NOT EXISTS tg_notify_rules (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL DEFAULT '',
                        is_active INTEGER NOT NULL DEFAULT 1,
                        chat_id TEXT NOT NULL,
                        chat_title TEXT NOT NULL DEFAULT '',
                        statuses TEXT NOT NULL DEFAULT '[]',
                        campaign_ids TEXT NOT NULL DEFAULT '[]',
                        template TEXT NOT NULL DEFAULT '',
                        created_at DATETIME DEFAULT (datetime('now')),
                        updated_at DATETIME DEFAULT (datetime('now'))
                    )",
                    "CREATE TABLE IF NOT EXISTS tg_notify_log (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        rule_id INTEGER NOT NULL,
                        click_id TEXT NOT NULL DEFAULT '',
                        status TEXT NOT NULL DEFAULT '',
                        ok INTEGER NOT NULL DEFAULT 0,
                        error TEXT NOT NULL DEFAULT '',
                        created_at DATETIME DEFAULT (datetime('now'))
                    )",
                ];
                foreach ($tables68 as $sql68) {
                    try {
                        $pdo->exec($sql68);
                    } catch (\Throwable $e) {
                    }
                }
                foreach ([
                    "ALTER TABLE offers ADD COLUMN tg_bot_id INTEGER NOT NULL DEFAULT 0",
                    "ALTER TABLE tg_start ADD COLUMN bot_id INTEGER NOT NULL DEFAULT 0",
                    "CREATE INDEX IF NOT EXISTS idx_tg_notify_log_rule ON tg_notify_log(rule_id, id)",
                ] as $sql68) {
                    try {
                        $pdo->exec($sql68);
                    } catch (\Throwable $e) {
                    }
                }
            }

            if ($schemaVersion < 69) {
                // Operator's own devices subscribed from the panel PWA — the
                // web-push twin of the Telegram alerts. Kept strictly apart
                // from push_subscriptions (those are landing visitors being
                // re-engaged; these are the tracker's users being notified).
                $tables69 = [
                    "CREATE TABLE IF NOT EXISTS admin_push_subs (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id INTEGER NOT NULL,
                        endpoint TEXT NOT NULL UNIQUE,
                        p256dh TEXT NOT NULL,
                        auth TEXT NOT NULL,
                        user_agent TEXT NOT NULL DEFAULT '',
                        is_active INTEGER NOT NULL DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        last_seen DATETIME
                    )",
                    "CREATE INDEX IF NOT EXISTS idx_admin_push_subs_user
                        ON admin_push_subs(user_id, is_active)",
                    // One settings row per user: what to notify about. Status
                    // and campaign lists are CSV ('' = no filter = everything).
                    "CREATE TABLE IF NOT EXISTS admin_push_settings (
                        user_id INTEGER PRIMARY KEY,
                        conv_enabled INTEGER NOT NULL DEFAULT 1,
                        conv_statuses TEXT NOT NULL DEFAULT '',
                        conv_campaigns TEXT NOT NULL DEFAULT '',
                        digest_daily INTEGER NOT NULL DEFAULT 0,
                        digest_weekly INTEGER NOT NULL DEFAULT 0,
                        digest_monthly INTEGER NOT NULL DEFAULT 0,
                        digest_time TEXT NOT NULL DEFAULT '21:00',
                        updated_at DATETIME
                    )",
                    // Digest sent-marker: (user, period, period_key) is unique,
                    // so a cron tick racing itself can never double-send.
                    "CREATE TABLE IF NOT EXISTS admin_push_digest_log (
                        user_id INTEGER NOT NULL,
                        period TEXT NOT NULL,
                        period_key TEXT NOT NULL,
                        sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (user_id, period, period_key)
                    )",
                ];
                foreach ($tables69 as $sql69) {
                    try {
                        $pdo->exec($sql69);
                    } catch (\Throwable $e) {
                    }
                }
            }

            if ($schemaVersion < 70) {
                // Telegram weekly/monthly digests (the plan's stage C): the
                // same windows the panel push digests use, delivered to the
                // admin bot's chats. DEFAULT 0 — an existing install must not
                // suddenly start sending anything.
                foreach ([
                    "ALTER TABLE telegram_bot_chats ADD COLUMN notify_weekly INTEGER NOT NULL DEFAULT 0",
                    "ALTER TABLE telegram_bot_chats ADD COLUMN notify_monthly INTEGER NOT NULL DEFAULT 0",
                    // Per-chat once-per-window marker (the admin-push twin is
                    // admin_push_digest_log): the unique key is both the
                    // marker and the lock against a double send.
                    "CREATE TABLE IF NOT EXISTS tg_digest_log (
                        chat_id TEXT NOT NULL,
                        period TEXT NOT NULL,
                        period_key TEXT NOT NULL,
                        sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (chat_id, period, period_key)
                    )",
                ] as $sql70) {
                    try {
                        $pdo->exec($sql70);
                    } catch (\Throwable $e) {
                    }
                }
            }

            if ($schemaVersion < 71) {
                // Conversion popups. clicks carries the funnel (shown / clicked
                // / which design×text variant was rendered), campaigns carries
                // the per-campaign override of the global plugin switch:
                // 'inherit' (default) | 'on' | 'off'. MAX-style semantics are
                // enforced by the pixel handler, not by the schema.
                foreach ([
                    "ALTER TABLE clicks ADD COLUMN popup_shown INTEGER",
                    "ALTER TABLE clicks ADD COLUMN popup_clicked INTEGER",
                    "ALTER TABLE clicks ADD COLUMN popup_closed INTEGER",
                    "ALTER TABLE clicks ADD COLUMN popup_variant TEXT",
                    "ALTER TABLE campaigns ADD COLUMN popup_mode TEXT NOT NULL DEFAULT 'inherit'",
                ] as $sql71) {
                    try {
                        $pdo->exec($sql71);
                    } catch (\Throwable $e) {
                        // Column already exists on an upgraded install.
                    }
                }
                orbitraSeedPopupGallery($pdo);
            }

            if ($schemaVersion < 72) {
                // Push/pop spend import: the zone (site) id of per-zone cost
                // rows from the AdMaven / HilltopAds / PropellerAds engines.
                // '' = campaign-level row (how the FB/Google/TikTok engines and
                // HilltopAds v1 report). See migration 72 in the version map.
                foreach ([
                    "ALTER TABLE cost_records ADD COLUMN zone_id TEXT NOT NULL DEFAULT ''",
                    "CREATE INDEX IF NOT EXISTS idx_cost_records_conn_zone ON cost_records(connection_id, click_date, zone_id)",
                ] as $sql72) {
                    try {
                        $pdo->exec($sql72);
                    } catch (\Throwable $e) {
                        // Column/index already exists on an upgraded install.
                    }
                }
            }

            if ($schemaVersion < 73) {
                // Zone killer. Rules are per campaign; the journal is
                // append-only (the current blocked set = zones whose latest
                // action is 'block' and ok=1). DEFAULT 'dry_run' — an existing
                // install must never start blocking zones on its own.
                $tables73 = [
                    "CREATE TABLE IF NOT EXISTS zone_rules (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        campaign_id INTEGER NOT NULL,
                        connection_id INTEGER NOT NULL,
                        is_active INTEGER NOT NULL DEFAULT 1,
                        mode TEXT NOT NULL DEFAULT 'dry_run',
                        window_days INTEGER NOT NULL DEFAULT 7,
                        min_spend REAL NOT NULL DEFAULT 3,
                        require_zero_conversions INTEGER NOT NULL DEFAULT 1,
                        max_roi REAL,
                        max_blocks_per_run INTEGER NOT NULL DEFAULT 20,
                        last_run_at DATETIME,
                        created_at DATETIME DEFAULT (datetime('now')),
                        updated_at DATETIME,
                        UNIQUE(campaign_id)
                    )",
                    "CREATE TABLE IF NOT EXISTS zone_blocks (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        campaign_id INTEGER NOT NULL,
                        connection_id INTEGER NOT NULL,
                        engine TEXT NOT NULL DEFAULT '',
                        network_campaign_id TEXT NOT NULL DEFAULT '',
                        zone_id TEXT NOT NULL,
                        action TEXT NOT NULL,
                        reason TEXT NOT NULL DEFAULT '',
                        metrics_json TEXT NOT NULL DEFAULT '{}',
                        acted_by TEXT NOT NULL DEFAULT 'manual',
                        ok INTEGER NOT NULL DEFAULT 1,
                        error TEXT NOT NULL DEFAULT '',
                        created_at DATETIME DEFAULT (datetime('now'))
                    )",
                    "CREATE INDEX IF NOT EXISTS idx_zone_blocks_campaign ON zone_blocks(campaign_id, id)",
                ];
                foreach ($tables73 as $sql73) {
                    try {
                        $pdo->exec($sql73);
                    } catch (\Throwable $e) {
                    }
                }
            }

            if ($schemaVersion < 74) {
                // Social link preview. Off by default; preview_ack_at is set
                // once the operator accepts the platform-rules disclaimer in
                // the campaign editor.
                foreach ([
                    "ALTER TABLE campaigns ADD COLUMN preview_enabled INTEGER NOT NULL DEFAULT 0",
                    "ALTER TABLE campaigns ADD COLUMN preview_ack_at DATETIME",
                    "ALTER TABLE campaigns ADD COLUMN preview_title TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE campaigns ADD COLUMN preview_description TEXT NOT NULL DEFAULT ''",
                    "ALTER TABLE campaigns ADD COLUMN preview_image TEXT NOT NULL DEFAULT ''",
                ] as $sql74) {
                    try {
                        $pdo->exec($sql74);
                    } catch (\Throwable $e) {
                        // Column already exists on an upgraded install.
                    }
                }
            }

            if ($schemaVersion < 75) {
                try {
                    $pdo->exec("ALTER TABLE campaigns ADD COLUMN popup_config TEXT");
                } catch (\Throwable $e) {
                    // Column already exists on an upgraded install.
                }
                try {
                    $globalOn = (string) ($pdo->query("SELECT value FROM settings WHERE key = 'popup_enabled' LIMIT 1")->fetchColumn() ?: '0') === '1';
                    $pdo->exec("UPDATE campaigns SET popup_mode = '" . ($globalOn ? 'on' : 'off') . "' WHERE popup_mode IS NULL OR popup_mode NOT IN ('on', 'off')");
                    $pdo->exec("DELETE FROM settings WHERE key = 'popup_enabled'");
                } catch (\Throwable $e) {
                    // No popup columns yet (cannot happen past 71) — nothing to convert.
                }
            }

            if ($schemaVersion < 76 && is_file(__DIR__ . '/core/SessionReplay.php')) {
                require_once __DIR__ . '/core/SessionReplay.php';
                try {
                    orbitraReplayEnsureSchema($pdo);
                } catch (\Throwable $e) {
                    // Real DDL failures only: duplicates no longer throw (see
                    // orbitraReplayAddColumn). Aborting here leaves the schema
                    // version unstamped, so the next request retries instead of
                    // stamping drift shut.
                }
            }

            if ($schemaVersion < 77 && is_file(__DIR__ . '/core/BrowserCheck.php')) {
                require_once __DIR__ . '/core/BrowserCheck.php';
                try {
                    orbitraBcEnsureSchema($pdo);
                    $bcHasMode = $pdo->query("SELECT 1 FROM settings WHERE key = 'browser_check_mode' LIMIT 1")->fetchColumn();
                    if (!$bcHasMode) {
                        // Users exist → an install being upgraded: off + offer.
                        // No users yet → a fresh install: soft from the start.
                        $bcExisting = false;
                        try {
                            $bcExisting = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn() > 0;
                        } catch (\Throwable $e) {
                        }
                        $bcIns = $pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)");
                        $bcIns->execute(['browser_check_mode', $bcExisting ? 'off' : 'soft']);
                        $bcIns->execute(['browser_check_offer_pending', $bcExisting ? '1' : '0']);
                    }
                } catch (\Throwable $e) {
                    // Re-run on a DB that already has the table.
                }
            }

            if ($schemaVersion < 78 && is_file(__DIR__ . '/core/SessionReplay.php')) {
                // Organic sites: campaign-level recording switch + consent,
                // multi-page sessions (entry_url, pages, per-page heatmap
                // points). The DDL also self-heals on every API call.
                require_once __DIR__ . '/core/SessionReplay.php';
                try {
                    orbitraReplayEnsureSchema($pdo);
                } catch (\Throwable $e) {
                    // Real DDL failures only (a locked DB at update time must
                    // NOT get stamped as done — that is exactly how installs
                    // ended up missing entry_url). Duplicates no longer throw.
                }
            }

            if ($schemaVersion < 79) {
                // Binom import (core/binom_import.php): external-id columns
                // on the metadata tables, the same shape as the Keitaro ones.
                // Streams deliberately get NO binom_id: Binom path/rule ids
                // are only unique within a campaign, so streams stay
                // idempotent by (campaign_id, name, position) instead. The
                // catch tolerates only "duplicate column" — a locked DB must
                // abort the migration so it retries, not stamp 79 over drift.
                foreach ([
                    ['domains', null],
                    ['affiliate_networks', 'idx_affiliate_networks_binom_id'],
                    ['traffic_sources', 'idx_traffic_sources_binom_id'],
                    ['landings', 'idx_landings_binom_id'],
                    ['offers', 'idx_offers_binom_id'],
                    ['campaigns', 'idx_campaigns_binom_id'],
                ] as [$binomTable, $binomIdx]) {
                    try {
                        $pdo->exec("ALTER TABLE {$binomTable} ADD COLUMN binom_id INTEGER");
                    } catch (\Throwable $e) {
                        if (stripos($e->getMessage(), 'duplicate column name') === false) {
                            throw $e;
                        }
                    }
                    if ($binomIdx !== null) {
                        try {
                            $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS {$binomIdx} ON {$binomTable}(binom_id)");
                        } catch (\Throwable $e) {
                            if (stripos($e->getMessage(), 'already exists') === false) {
                                throw $e;
                            }
                        }
                    }
                }
            }

            if ($schemaVersion < 80) {
                // Migration 80: postbacks waiting for a spooled click
                // (core/PostbackPending.php). The spool cron looks for
                // result = 'pending_click' every minute; a partial index
                // keeps that lookup at a few bytes however large the log is.
                // The same migration adds the mobile operator and connection
                // type of a click (core/geo_databases.php orbitraLookupNetwork()).
                // ADD COLUMN is O(1) in SQLite whatever the table size.
                foreach (['carrier', 'connection_type'] as $networkColumn) {
                    try {
                        $pdo->exec("ALTER TABLE clicks ADD COLUMN {$networkColumn} TEXT DEFAULT NULL");
                    } catch (\Throwable $e) {
                        if (stripos($e->getMessage(), 'duplicate column name') === false
                            && stripos($e->getMessage(), 'no such table') === false) {
                            throw $e;
                        }
                    }
                }
                // Two indexes, one per state: SQLite uses a partial index
                // only when the query repeats its WHERE term literally.
                try {
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_incoming_postbacks_pending
                                ON incoming_postbacks_log(id)
                                WHERE result = 'pending_click'");
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_incoming_postbacks_processing
                                ON incoming_postbacks_log(id)
                                WHERE result = 'processing'");
                } catch (\Throwable $e) {
                    if (stripos($e->getMessage(), 'no such table') === false) {
                        throw $e;
                    }
                }
            }

            if ($schemaVersion < 81) {
                // Migration 81: per-user access scoping for offers, landings
                // and domains (core/resource_access.php). owner_user_id is
                // the non-admin user who created the entity: a user limited
                // to "selected" groups/items keeps seeing what they made
                // themselves. No backfill — existing rows stay unowned, which
                // only admins and full-access users see, exactly as before.
                // No REFERENCES clause, for the reasons migration 42 gives.
                foreach (['offers', 'landings', 'domains'] as $ownedTable) {
                    try {
                        $pdo->exec("ALTER TABLE {$ownedTable} ADD COLUMN owner_user_id INTEGER");
                    } catch (\Throwable $e) {
                        if (stripos($e->getMessage(), 'duplicate column name') !== false
                            && stripos($e->getMessage(), 'no such table') !== false) {
                            throw $e;
                        }
                    }
                }
            }

            if ($schemaVersion < 82) {
                // Migration 82: campaign rules (core/CampaignRules.php) — "if
                // these numbers over the last N hours, then notify / pause the
                // campaign / switch the offer off in the split" — and their
                // journal. Also re-created by the self-heal block below.
                orbitraEnsureCampaignRuleTables($pdo);
            }

            if ($schemaVersion < 83) {
                // Migration 83: AI assistant chats + landing text A/B tests.
                orbitraEnsureAiTables($pdo);
            }

            if ($schemaVersion < 84) {
                // Migration 84 (load ТЗ 1.9.8): drop idx_clicks_ip_created.
                // Every query it served — the IP-only uniqueness probe
                // (core/click_logger.php) and the ClickFlags ip-scoped probes
                // — is answered by the (ip, ...) prefix of
                // idx_clicks_ip_ua_created (EXPLAIN QUERY PLAN verified in
                // docs/loadtest-2026-11/DIAG-RANDOM-WRITES.md); one random-key
                // index fewer is 0.16 (recycling-IP lab) to ~1.0 (fresh-IP
                // stand traffic) fewer distinct dirty pages per click on the
                // checkpoint transfer. DROP INDEX frees pages — on a huge
                // clicks table it takes a while, which is why this runs in
                // the standard flock'd migration path, never in a web
                // request's hot loop (config only enters it when
                // user_version is behind).
                //
                // GUARD (stand incident, 2026-11-21): idx_clicks_ip_ua_created
                // is NOT built by the schema — the spool worker builds it
                // (migration 55's state machine, clicks_ua_index_state). A
                // database snapshotted before the worker's first tick (the
                // load stand's clean.sqlite is exactly that) has NEITHER
                // index after an unconditional drop, and every probe falls
                // back to scanning idx_clicks_campaign_created /
                // idx_clicks_created_at — the whole 24 h window of the
                // campaign — per click. On the stand that was 0 successful
                // responses out of 144 k at 100% CPU. The drop therefore
                // happens ONLY when the replacement index actually exists in
                // sqlite_master; otherwise the spool worker performs it the
                // moment its build completes (cli/click_spool_cron.php).
                try {
                    $ipUaExists = $pdo->query(
                        "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'idx_clicks_ip_ua_created'"
                    )->fetchColumn();
                    if ($ipUaExists) {
                        $pdo->exec('DROP INDEX IF EXISTS idx_clicks_ip_created');
                    }
                } catch (\Throwable $e) {
                    // A locked/failed drop retries on the next request that
                    // enters the migration path; the probe rewrite below
                    // works with or without the index.
                }
            }

            if ($schemaVersion < 85) {
                // Migration 85: drop idx_clicks_date. The legacy Settings ->
                // Migrations page (api.php, v7) created it on clicks(created_at),
                // the same column set as idx_clicks_created_at (migration 27 /
                // database.sql), so every click insert paid for two identical
                // B-trees. v7 now targets idx_clicks_created_at instead.
                // Guarded like 84: drop only when the twin exists, so a
                // database that somehow lacks idx_clicks_created_at keeps its
                // only date index.
                try {
                    $twin = $pdo->query(
                        "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'idx_clicks_created_at'"
                    )->fetchColumn();
                    if ($twin) {
                        $pdo->exec('DROP INDEX IF EXISTS idx_clicks_date');
                    }
                } catch (\Throwable $e) {
                    // Locked: retried on the next pass through the migration path.
                }
            }

            if ($schemaVersion < 86) {
                // Migration 86 (ТЗ 2.1): conversions keeps money rows alive
                // when their click goes — the ON DELETE CASCADE FK to clicks
                // must not exist anymore, and every conversion carries a
                // denormalised snapshot of its click's bucket dimensions.
                // Fresh installs already have this shape from the base
                // CREATE TABLE above; existing installs only get the flag —
                // cli/stats_freeze_cron.php performs the batched rebuild
                // (copy with the denorm join while every click row is still
                // present: cleanup never deletes ahead of the freeze
                // watermark, and the watermark does not move before the
                // rebuild is done).
                try {
                    $convSql = (string) $pdo->query(
                        "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'conversions'"
                    )->fetchColumn();
                    if ($convSql !== '' && str_contains($convSql, 'REFERENCES clicks')) {
                        $pdo->exec("INSERT INTO settings (key, value, updated_at)
                                    VALUES ('conversions_rebuild_state', 'pending', datetime('now'))
                                    ON CONFLICT(key) DO UPDATE SET value = 'pending', updated_at = datetime('now')");
                    }
                } catch (\Throwable $e) {
                    // Locked: retried on the next pass through the migration path.
                }
            }

            if ($schemaVersion < 87) {
                // Migration 87 (ТЗ 2.1): the hourly rollup store, dimension
                // dictionaries, late-conversion increment triggers and the
                // freeze watermark. Idempotent DDL; the freeze cron can
                // re-run it after the conversions swap.
                try {
                    orbitraStatsRollupSchema($pdo);
                } catch (\Throwable $e) {
                    // Locked: retried on the next pass through the migration path.
                }
            }

            if ($schemaVersion < 88) {
                // Migration 88: Text A/B tests on local offers. An offer test
                // stores offer_id and landing_id = 0. Idempotent.
                try {
                    $ttCols = array_column($pdo->query('PRAGMA table_info(text_tests)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                    if (!in_array('offer_id', $ttCols, true)) {
                        $pdo->exec('ALTER TABLE text_tests ADD COLUMN offer_id INTEGER');
                    }
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_text_tests_offer ON text_tests(offer_id, is_active)');
                } catch (\Throwable $e) {
                    // Locked: retried on the next pass through the migration path.
                }
            }

            if ($schemaVersion < 89) {
                // Migration 89: link checks — the proxies, the monitored offers
                // and domains, and the history of their checks. Idempotent.
                try {
                    $pdo->exec('CREATE TABLE IF NOT EXISTS check_proxies (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        type TEXT NOT NULL,
                        host TEXT NOT NULL,
                        port INTEGER NOT NULL,
                        username TEXT,
                        password TEXT,
                        status TEXT DEFAULT \'unknown\',
                        exit_ip TEXT,
                        exit_country TEXT,
                        last_error TEXT,
                        last_checked_at DATETIME,
                        is_active INTEGER DEFAULT 1,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    )');
                    $pdo->exec('CREATE TABLE IF NOT EXISTS link_checks (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        object_type TEXT NOT NULL,
                        object_id INTEGER NOT NULL,
                        label TEXT,
                        url TEXT NOT NULL,
                        proxy_id INTEGER,
                        interval_min INTEGER,
                        user_agent TEXT,
                        expected_mode TEXT DEFAULT \'auto\',
                        expected_domains TEXT,
                        learned_domain TEXT,
                        is_enabled INTEGER DEFAULT 1,
                        status TEXT DEFAULT \'pending\',
                        error_code TEXT,
                        http_code INTEGER,
                        final_url TEXT,
                        duration_ms INTEGER,
                        fail_streak INTEGER DEFAULT 0,
                        alerted INTEGER DEFAULT 0,
                        last_checked_at DATETIME,
                        next_check_at DATETIME,
                        last_change_at DATETIME,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE(object_type, object_id)
                    )');
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_link_checks_due ON link_checks(is_enabled, next_check_at)');
                    $pdo->exec('CREATE TABLE IF NOT EXISTS link_check_logs (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        check_id INTEGER NOT NULL,
                        started_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        duration_ms INTEGER,
                        status TEXT,
                        error_code TEXT,
                        http_code INTEGER,
                        final_url TEXT,
                        proxy_id INTEGER,
                        user_agent TEXT,
                        hops TEXT
                    )');
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_link_check_logs_check ON link_check_logs(check_id, id)');
                    $tgChatCols = array_column($pdo->query('PRAGMA table_info(telegram_bot_chats)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                    if (!in_array('notify_link_checks', $tgChatCols, true)) {
                        $pdo->exec('ALTER TABLE telegram_bot_chats ADD COLUMN notify_link_checks INTEGER NOT NULL DEFAULT 1');
                    }
                } catch (\Throwable $e) {
                    // Locked: retried on the next pass through the migration path.
                }
            }

            // Migration 90: static site / local landing bound to domain root
            // (domains.root_landing_id). Serves a multi-page local landing
            // directly from "/" and its subpaths without /lander/<slug>/.
            if ($schemaVersion < 90) {
                try {
                    $dCols = array_column($pdo->query('PRAGMA table_info(domains)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                    if (!in_array('root_landing_id', $dCols, true)) {
                        $pdo->exec('ALTER TABLE domains ADD COLUMN root_landing_id INTEGER');
                    }
                } catch (\Throwable $e) {
                    // Locked: retried on the next pass through the migration path.
                }
            }

            // Migration 91: where a bound PWA lives on its domain
            // (domains.pwa_root). 1 — the PWA opens from the domain root (the
            // only way before, and still the default); 0 — only by its own
            // /lander/<slug>/ path, which leaves the root free for a site or a
            // campaign.
            if ($schemaVersion < 91) {
                try {
                    $dCols = array_column($pdo->query('PRAGMA table_info(domains)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                    if (!in_array('pwa_root', $dCols, true)) {
                        $pdo->exec('ALTER TABLE domains ADD COLUMN pwa_root INTEGER NOT NULL DEFAULT 1');
                    }
                } catch (\Throwable $e) {
                    // Locked: retried on the next pass through the migration path.
                }
            }

            // Migration 92: Revenue Aggregator data repair (core/RevenueImporter.php).
            // The old importer re-inserted keyless records on every sync, never
            // converted currency and added amounts into clicks.revenue (which
            // the next postback then overwrote). Keys every record, collapses
            // duplicates, converts to the tracker currency, puts clicks.revenue
            // back to postbacks only and adds UNIQUE(connection_id, external_id).
            if ($schemaVersion < 92) {
                try {
                    require_once __DIR__ . '/core/RevenueImporter.php';
                    $pdo->beginTransaction();
                    RevenueImporter::migrateLegacy($pdo);
                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    // Locked: retried on the next pass through the migration path.
                }
            }

            // Migration 93: campaign change log (core/CampaignChanges.php,
            // GitHub issue #27) — what the operator did to a campaign and
            // when, for chart markers and before/after comparison.
            if ($schemaVersion < 93) {
                try {
                    require_once __DIR__ . '/core/CampaignChanges.php';
                    CampaignChanges::ensureTable($pdo);
                    // The timeline reads campaign state toggles and quick
                    // stream actions out of audit_logs by resource, action and
                    // time on every chart load: without this it scans the log.
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_logs_resource_action_time ON audit_logs(resource, action, created_at)');
                } catch (\Throwable $e) {
                    // Locked: retried on the next pass through the migration path.
                }
            }

            // Migration 94: Google Ads conversion upload (core/GoogleAdsConversions.php).
            // A google_ads campaign pixel points at the cost connection whose OAuth
            // signs the upload; a queue row names that connection in auth_ref so the
            // worker can mint a fresh access token at send time (they live an hour).
            if ($schemaVersion < 94) {
                foreach ([
                    "ALTER TABLE campaign_pixels ADD COLUMN connection_id INTEGER",
                    "ALTER TABLE s2s_postbacks_log ADD COLUMN auth_ref TEXT",
                ] as $sql) {
                    try {
                        $pdo->exec($sql);
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            // Migration 95: VirusTotal domain reputation for link checks
            // (core/VirusTotal.php) — one row per looked-up domain.
            // The DDL is inline (same as orbitraVtEnsureTable()) so the
            // migration never depends on the module file being present.
            if ($schemaVersion < 95) {
                try {
                    $pdo->exec('CREATE TABLE IF NOT EXISTS domain_reputation (
                        domain TEXT PRIMARY KEY,
                        status TEXT,
                        malicious INTEGER DEFAULT 0,
                        suspicious INTEGER DEFAULT 0,
                        harmless INTEGER DEFAULT 0,
                        undetected INTEGER DEFAULT 0,
                        engines INTEGER DEFAULT 0,
                        reputation INTEGER,
                        flagged_by TEXT,
                        analysis_at DATETIME,
                        checked_at DATETIME,
                        flagged_since DATETIME,
                        error TEXT
                    )');
                } catch (\Throwable $e) {
                    // Locked: the pass creates the table on first use anyway.
                }
            }

            // Migration 96: MCP keys limited to a list of tools
            // (user_api_keys.allowed_tools) and the MCP write journal
            // (mcp_write_log, created by $init_sql above).
            if ($schemaVersion < 96) {
                try {
                    $pdo->exec("ALTER TABLE user_api_keys ADD COLUMN allowed_tools TEXT");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 97) {
                // Migration 97: clicks(offer_id, created_at) and
                // clicks(landing_id, created_at) for the offers/landings lists
                // (core/ClicksReportIndexes.php). Only the flag here: the
                // build takes minutes under the write lock on a big table, so
                // cli/click_spool_cron.php runs it, like migration 55.
                try {
                    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('clicks_report_index_state', 'pending')")->execute();
                } catch (\Throwable $e) {
                    // Without the flag the lists keep working, just slowly.
                }
            }

            if ($schemaVersion < 98) {
                // Migration 98: the profile's clock format ('24h' | '12h'),
                // read by every timestamp the panel prints. 24h keeps the
                // panel exactly as it was.
                try {
                    $pdo->exec("ALTER TABLE users ADD COLUMN time_format TEXT DEFAULT '24h'");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 99) {
                // Migration 99: the offer conversion cap (core/offer_cap.php)
                // counts today's conversions of an offer on the click path.
                try {
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_conversions_offer_created ON conversions(offer_id, created_at)");
                } catch (\Throwable $e) {
                    // Index is an optimisation; the count still works without it.
                }
            }

            if ($schemaVersion < 100) {
                // Migration 100: browser pixel (core/BrowserPixels.php). A Pixel
                // Vault profile, and its copy on each campaign, can put the
                // pixel's own browser code on every page the tracker serves for
                // that campaign. Off for existing rows: their landings may
                // already carry the pixel.
                foreach (['pixel_profiles', 'campaign_pixels'] as $pxTable) {
                    try {
                        $pdo->exec("ALTER TABLE {$pxTable} ADD COLUMN browser_pixel INTEGER DEFAULT 0");
                    } catch (\Throwable $e) {
                        // Column already present on a half-migrated DB.
                    }
                }
            }

            if ($schemaVersion < 101) {
                // Migration 101: per-chat status filter for the bot's own
                // conversion alerts (CSV of TelegramNotifyRules status keys,
                // '' = every status). Set from the panel or the bot's /notify.
                try {
                    $pdo->exec("ALTER TABLE telegram_bot_chats ADD COLUMN notify_statuses TEXT NOT NULL DEFAULT ''");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            if ($schemaVersion < 102) {
                // Migration 102: the campaign's price (Finance tab) becomes the
                // spend of its new clicks — see core/CampaignCost.php.
                require_once __DIR__ . '/core/CampaignCost.php';
                orbitraCampaignCostMigrate($pdo);
            }

            if ($schemaVersion < 103) {
                // Migration 103: what stays of a converted click after cleanup
                // (language, city, URL parameters) — core/conversion_clicks.php.
                require_once __DIR__ . '/core/conversion_clicks.php';
                orbitraConversionClicksSchema($pdo);
            }

            if ($schemaVersion < 104) {
                // Migration 104: a Pixel Vault profile's own proxy, inherited by
                // the campaigns it is attached to — core/pixel_proxy.php.
                try {
                    $pdo->exec("ALTER TABLE pixel_profiles ADD COLUMN proxy_url TEXT NOT NULL DEFAULT ''");
                } catch (\Throwable $e) {
                    // Column already present on a half-migrated DB.
                }
            }

            // Mark schema as up-to-date. This must be last.
            $pdo->exec("PRAGMA user_version = " . (int) $LATEST_SCHEMA_VERSION . ";");
            $schemaVersion = $LATEST_SCHEMA_VERSION;
        } finally {
            if (isset($fp) && is_resource($fp)) {
                @flock($fp, LOCK_UN);
                @fclose($fp);
            }
        }
    };

    $runMigrations();

    // Self-heal DDL that must hold on EVERY schema version: databases stamped
    // with the current version by an earlier build of the same migration (the
    // cloak observability migration was iterated after installs had already
    // bumped to its number) never re-run that migration, so these objects can
    // be missing. CREATE ... IF NOT EXISTS is idempotent and cheap.
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cloak_suppressed_stats (
            campaign_id INTEGER NOT NULL,
            stream_id   INTEGER,
            day         TEXT NOT NULL,
            verdict     TEXT NOT NULL,
            reason      TEXT NOT NULL DEFAULT '',
            hits        INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (campaign_id, stream_id, day, verdict, reason)
        )");
    } catch (\Throwable $e) {
        // Read-only or locked DB: cloak_summary degrades gracefully without it.
    }

    // Campaign rules (migration 82) under the same self-heal contract.
    try {
        orbitraEnsureCampaignRuleTables($pdo);
        orbitraEnsureAiTables($pdo);
    } catch (\Throwable $e) {
        // Read-only or locked DB: the rules pass finds no table and skips.
    }

    // Same self-heal contract for the rotation optimiser's audit table (see
    // the note above on why version-stamped DBs can miss a migration).
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS stream_rotation_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            campaign_id INTEGER NOT NULL,
            rotation_key TEXT NOT NULL,
            stream_id INTEGER,
            stream_name TEXT,
            list_type TEXT NOT NULL,
            item_id INTEGER NOT NULL,
            item_name TEXT,
            old_weight INTEGER NOT NULL,
            new_weight INTEGER NOT NULL,
            metric TEXT NOT NULL,
            metric_value REAL,
            sample_size INTEGER NOT NULL DEFAULT 0,
            window_from TEXT NOT NULL,
            window_to TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_stream_rotation_log_key
                    ON stream_rotation_log(rotation_key, created_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_stream_rotation_log_campaign
                    ON stream_rotation_log(campaign_id, created_at)");
    } catch (\Throwable $e) {
        // Read-only or locked DB: the optimiser cron skips audit writes.
    }

    // Same contract for the per-screen PWA funnel: the report SQL references
    // pwa_screen_views unconditionally, so the table must hold on EVERY
    // schema version (the clicks columns are plain NULL-able ALTERs that the
    // migration guarantees; only this table needs the always-on guard).
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pwa_screen_views (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            click_id   TEXT NOT NULL,
            landing_id INTEGER,
            screen     TEXT NOT NULL DEFAULT '',
            created_at TEXT DEFAULT (datetime('now'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pwa_screen_views_click
                    ON pwa_screen_views(click_id, screen)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pwa_screen_views_landing
                    ON pwa_screen_views(landing_id, screen, created_at)");
    } catch (\Throwable $e) {
        // Read-only or locked DB: per-screen stats degrade to zero, the
        // funnel columns on clicks keep working.
    }

    // Override hardcoded postback_key with the one from settings table for routers.
    // Deliberately OUTSIDE the $runMigrations() closure: it must run on every
    // request (schema state is irrelevant), so Settings rotations take effect
    // on the live route immediately.
    try {
        $stmt = $pdo->query("SELECT value FROM settings WHERE key = 'postback_key'");
        if ($stmt) {
            $db_key = $stmt->fetchColumn();
            // This statement survives in the caller's scope. Release its WAL
            // snapshot before a webhook/API/cron does network I/O then writes.
            $stmt->closeCursor();
            if ($db_key) {
                $postback_key = $db_key;
            }
        }
    }
    catch (\Exception $e) {
    }

}
catch (\PDOException $e) {
    // Details (path, credentials-ish fragments) go to the log only — the
    // response body must not help an outsider map the installation.
    error_log('[Orbitra] Database connection failed: ' . $e->getMessage());
    die("Service temporarily unavailable");
}
