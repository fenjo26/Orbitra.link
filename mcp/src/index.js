#!/usr/bin/env node
// Orbitra MCP server
// Exposes the Orbitra Tracker to MCP-compatible AI assistants (Claude Desktop, etc.).
// Read tools work with any API key; management (write) tools require a "write"-scoped key.

import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import { z } from 'zod';
import { apiGet, apiPost, config } from './client.js';
import { mergeStreamsForUpdate, streamLogicForSave } from './streamMerge.js';

const server = new McpServer({ name: 'orbitra-mcp', version: '0.9.9.2' });

// ---- helpers ---------------------------------------------------------------

const asText = (data) => ({
  content: [{ type: 'text', text: typeof data === 'string' ? data : JSON.stringify(data, null, 2) }],
});

const asError = (err) => ({
  isError: true,
  content: [{ type: 'text', text: `Error: ${err?.message || String(err)}` }],
});

// Wrap a handler so thrown errors become MCP tool errors instead of crashing the process.
const tool = (name, description, shape, handler) =>
  server.tool(name, description, shape, async (args) => {
    try {
      return await handler(args || {});
    } catch (err) {
      return asError(err);
    }
  });

const DATE_RANGES = [
  'today',
  'yesterday',
  'this_week',
  'last_7_days',
  'this_month',
  'last_30_days',
  'custom',
  'all',
];

// schema_custom is an object ({offers:[...], landings:[...], ...}). A bare list of
// offers used to be accepted and left the panel showing an empty offer list;
// read one as the offers list. The tracker normalises the same way on save.
function toSchemaObject(v) {
  if (Array.isArray(v)) return v.length ? { offers: v } : {};
  return v && typeof v === 'object' ? v : {};
}

// Map a DB stream row (from get_campaign) back into the shape save_campaign expects.
function normalizeStreamForSave(s) {
  const parse = (v, fallback) => {
    if (v === undefined || v === null || v === '') return fallback;
    if (typeof v === 'object') return v;
    try {
      return JSON.parse(v);
    } catch {
      return fallback;
    }
  };
  // id keeps the stream (and its click history) across the save; name,
  // filters_logic, offer_selection and collect_clicks used to be dropped here,
  // which renamed streams, turned OR filters into AND and reset offer
  // selection on every update_campaign call.
  const out = {
    offer_id: s.offer_id ?? null,
    weight: s.weight ?? 100,
    is_active: s.is_active ?? 1,
    type: s.type ?? 'regular',
    position: s.position ?? 0,
    filters: s.filters ?? parse(s.filters_json, []),
    filters_logic: streamLogicForSave(s.filters_logic, s.type ?? 'regular'),
    schema_type: s.schema_type ?? 'redirect',
    action_payload: s.action_payload ?? '',
    schema_custom: toSchemaObject(s.schema_custom ?? parse(s.schema_custom_json, {})),
    offer_selection: s.offer_selection === 'after' ? 'after' : 'before',
    collect_clicks: Number(s.collect_clicks ?? 1) === 0 ? 0 : 1,
  };
  if (s.id) out.id = s.id;
  if (s.name !== undefined && s.name !== null) out.name = s.name;
  return out;
}

// =============================================================================
// READ TOOLS
// =============================================================================

const REPORT_DIMENSIONS =
  'Dimensions: campaign_id, stream_id, offer_id, landing_id, source_id, domain, referrer_domain, referrer, country, region, city, device_type, os, browser, language, isp, carrier, day, hour, lp_time, creative (ad file), ad_id, adset_id, ad_campaign_id, keyword, sub_id_1..sub_id_30, and any URL parameter as param_<name> (param_ad_name, param_utm_campaign, param_utm_content).';

const TREND_FILTERS =
  'JSON array of {"field","operator","value"}. field: campaign_id, offer_id, landing_id, source_id, country_code, device_type, os, browser, ip, or a URL parameter as param_<name> (param_ad_name, param_utm_campaign). operator: equals|not_equals|contains|not_contains|starts_with|ends_with|in|regexp|regexp_exclude. Example: [{"field":"campaign_id","operator":"in","value":"12,15"}]';

const periodShape = {
  date_from: z.string().optional().describe('YYYY-MM-DD'),
  date_to: z.string().optional().describe('YYYY-MM-DD'),
  filters: z.string().optional().describe(TREND_FILTERS),
  timezone: z.string().optional().describe('IANA zone for days and hours, e.g. "Europe/Kyiv".'),
};

tool(
  'orbitra_ping',
  'Verify connectivity and credentials. Returns the configured Orbitra URL and live system status (DB size, click/conversion counts, resource usage).',
  {},
  async () => {
    const cfg = config();
    if (!cfg.url) throw new Error('ORBITRA_URL is not configured.');
    const status = await apiGet('system_status');
    return asText({ config: cfg, system_status: status.data ?? status });
  }
);

tool(
  'orbitra_get_metrics',
  'Aggregated dashboard metrics (clicks, unique clicks, conversions, revenue, cost, profit) for a period. Use for "how are my campaigns doing" style questions.',
  {
    date_range: z.enum(DATE_RANGES).default('today').describe('Reporting period.'),
    custom_from: z.string().optional().describe('YYYY-MM-DD, required when date_range=custom.'),
    custom_to: z.string().optional().describe('YYYY-MM-DD, required when date_range=custom.'),
    campaign_id: z.number().int().optional().describe('Limit metrics to one campaign.'),
  },
  async (a) => asText(await apiGet('metrics', a))
);

tool(
  'orbitra_get_chart',
  'Time-series chart data (clicks and conversions per day/hour) for building trend views.',
  {
    date_range: z.enum(DATE_RANGES).default('last_7_days'),
    custom_from: z.string().optional(),
    custom_to: z.string().optional(),
    campaign_id: z.number().int().optional(),
  },
  async (a) => asText(await apiGet('chart', a))
);

tool(
  'orbitra_list_campaigns',
  'Compact campaign list: id, name, alias, state, domain and the public link — no stats, so it stays small with thousands of campaigns. Paged (limit/offset, meta.next_offset) and filterable by id range or domain. The primary way to find campaign IDs; use orbitra_campaigns_stats for metrics.',
  {
    id_from: z.number().int().optional().describe('Only campaigns with id >= this.'),
    id_to: z.number().int().optional().describe('Only campaigns with id <= this.'),
    domain_id: z.number().int().optional().describe('Only campaigns bound to this domain.'),
    domain_suffix: z.string().optional().describe('Only campaigns whose domain ends with this, e.g. ".ru".'),
    archived: z.enum(['0', '1', 'all']).optional().describe("'0' active (default), '1' archived, 'all'."),
    limit: z.number().int().optional().describe('Page size, 1-1000 (default 200).'),
    offset: z.number().int().optional().describe('Rows to skip; pass meta.next_offset for the next page.'),
  },
  async (a) => asText(await apiGet('campaigns_brief', a))
);

tool(
  'orbitra_campaigns_stats',
  'Campaigns WITH full traffic stats (clicks, conversions, revenue, ROI, ~130 fields per campaign). Heavy: with many campaigns the answer is megabytes — prefer orbitra_list_campaigns to find campaigns and orbitra_campaign_report for one campaign. limit keeps only campaigns that had clicks in the period, capped to N.',
  {
    date_range: z.enum(DATE_RANGES).default('today'),
    custom_from: z.string().optional(),
    custom_to: z.string().optional(),
    limit: z.number().int().optional().describe('Only campaigns with clicks > 0 in the period, capped to N.'),
  },
  async (a) => asText(await apiGet('campaigns', a))
);

tool(
  'orbitra_get_campaign',
  'Full details of one campaign including its streams (rotation/filters/offers) and postbacks.',
  { id: z.number().int().describe('Campaign ID.') },
  async (a) => asText(await apiGet('get_campaign', { id: a.id }))
);

tool(
  'orbitra_campaign_report',
  'Breakdown report (Analytics → Reports): clicks, conversions, spend, revenue, ROI and 80+ metrics grouped by up to 5 dimensions, e.g. "country,offer_id" or by ad names "param_campaign_name,param_adset_name,param_ad_name". For one campaign, or all of them with campaign_id 0. Default grouping: country, all time.',
  {
    campaign_id: z.number().int().default(0).describe('Campaign ID; 0 = all campaigns.'),
    group_by: z.string().optional().describe(`Comma-separated dimensions, outer first. ${REPORT_DIMENSIONS}`),
    date_from: z.string().optional().describe('YYYY-MM-DD'),
    date_to: z.string().optional().describe('YYYY-MM-DD'),
    filters: z.string().optional().describe('JSON array of {"field","op","value"}; field = any dimension, op = eq|neq|contains|not_contains|in|not_in. Example: [{"field":"param_ad_name","op":"contains","value":"Video"}]'),
    timezone: z.string().optional().describe('IANA zone for the dates, e.g. "Europe/Kyiv".'),
  },
  async (a) => asText(await apiGet('campaign_report', a))
);

tool(
  'orbitra_list_offers',
  'List offers with basic stats.',
  {},
  async () => asText(await apiGet('offers'))
);

tool(
  'orbitra_all_offers',
  'Compact list of active offers (id + name), handy for picking an offer_id when building streams.',
  {},
  async () => asText(await apiGet('all_offers'))
);

tool(
  'orbitra_get_offer',
  'Full details of one offer.',
  { id: z.number().int() },
  async (a) => asText(await apiGet('get_offer', { id: a.id }))
);

tool(
  'orbitra_list_domains',
  'Compact list of tracking domains: id, name, status, cached DNS/SSL state, Cloudflare proxy, admin access and how many active campaigns use each. Optional suffix filter (e.g. ".de").',
  { suffix: z.string().optional().describe('Only domains ending with this, e.g. ".de".') },
  async (a) => asText(await apiGet('domains_brief', a))
);

tool(
  'orbitra_list_traffic_sources',
  'List traffic sources (Facebook, TikTok, Google Ads, etc.) with their postback config.',
  {},
  async () => asText(await apiGet('traffic_sources'))
);

tool(
  'orbitra_list_landings',
  'List landing pages.',
  {},
  async () => asText(await apiGet('landings'))
);

tool(
  'orbitra_list_affiliate_networks',
  'List affiliate/CPA networks.',
  {},
  async () => asText(await apiGet('affiliate_networks'))
);

tool(
  'orbitra_list_conversions',
  'Conversion log with filters and pagination.',
  {
    page: z.number().int().optional().default(1),
    per_page: z.number().int().optional().default(50),
    status: z.string().optional().describe('Filter by status: lead, sale, rejected, trash, ...'),
    campaign_id: z.number().int().optional(),
  },
  async (a) => asText(await apiGet('conversions', a))
);

tool(
  'orbitra_recent_clicks',
  'Recent raw clicks (the "Recent Clicks" table).',
  { limit: z.number().int().optional().default(50) },
  async (a) => asText(await apiGet('logs', a))
);

tool(
  'orbitra_report_params',
  'URL parameters found in recent clicks (name, number of clicks, example value). Any of them works as param_<name> for grouping in orbitra_campaign_report, as a dimension in orbitra_insights and as a filter field everywhere. Nothing has to be declared in the campaign.',
  { campaign_id: z.number().int().optional().describe('Only this campaign.') },
  async (a) => asText(await apiGet('report_params', a))
);

tool(
  'orbitra_trends',
  'Metrics over time (Analytics → Trends) by day, hour, month or weekday, with totals, optionally against a second period. Use for "how did it change", "today vs yesterday".',
  {
    group_by: z.enum(['day', 'hour', 'month', 'day_of_week']).default('day'),
    ...periodShape,
    compare_from: z.string().optional().describe('YYYY-MM-DD, start of the period to compare with.'),
    compare_to: z.string().optional().describe('YYYY-MM-DD'),
  },
  async (a) => asText(await apiGet('trends', a))
);

tool(
  'orbitra_analytics_compare',
  'Up to 16 series side by side (Analytics → Compare): campaigns, offers, landings, creatives, periods or any filter segments, each with a time series and totals.',
  {
    series: z.string().describe('JSON array of {"id","date_from","date_to","filters":[...]}; filters as in orbitra_trends, plus field creative_asset_id. Example: [{"id":"DE","filters":[{"field":"country_code","operator":"equals","value":"DE"}]},{"id":"FR","filters":[{"field":"country_code","operator":"equals","value":"FR"}]}]'),
    group_by: z.enum(['day', 'hour', 'month', 'day_of_week']).default('day'),
    date_from: periodShape.date_from,
    date_to: periodShape.date_to,
    timezone: periodShape.timezone,
  },
  async (a) => asText(await apiGet('analytics_compare', a))
);

tool(
  'orbitra_cohort',
  'Launch cohorts (Analytics → Cohort): campaigns grouped by launch month or quarter and how each group performs over the months of its life.',
  {
    granularity: z.enum(['month', 'quarter']).default('month'),
    ...periodShape,
    filters: z.string().optional().describe('JSON array of {"field","operator","value"}. field: campaign_id, offer_id, landing_id, source_id, stream_id, country_code, device_type, os, browser, language, domain, ip, or a URL parameter as param_<name>. operator: equals|not_equals|contains|not_contains|starts_with|ends_with|in.'),
    max_periods: z.number().int().optional().describe('Months or quarters of life to return, up to 120 (default 12).'),
  },
  async (a) => asText(await apiGet('cohort', a))
);

tool(
  'orbitra_insights',
  'Ready answers about traffic (Analytics → Insights), with the statistics already done. Start with report=summary for "how is my traffic doing", "what should I do". Reports: summary = all of the below in short; advice = what to stop (loses money beyond chance) and what to scale; heatmap = hour × weekday, best and worst hours; funnel = click → offer → conversion → sale against the previous period; fatigue = ads whose CTR/CR fell; organic = free traffic (search, AI chats, social, email, tagged links): pages, referrers or link tags with change against the previous period; significance = is the best variant really better or lucky, how many more clicks are needed; delay = how long conversions take to arrive; payback = % of spend returned by day 0/1/3/7/14/30/60/90; forecast = next days with a range. Read-only. data.needs lists what the report lacks (key, have, need; blocked = nothing to show yet): tell the user what to set up instead of calling it an error. No spend is normal for free traffic. When explaining: forecast is an estimate, give the low–high range and reliability; verdict "wait"/"unclear"/"little_data" means there is not enough data, do not turn it into advice. Revenue excludes rejected and trash conversions, except in forecast.',
  {
    report: z.enum(['summary', 'organic', 'advice', 'heatmap', 'funnel', 'fatigue', 'significance', 'delay', 'payback', 'forecast']).default('summary'),
    ...periodShape,
    dimension: z.string().optional().describe('What to judge, for advice, significance, fatigue and summary: campaign_id, offer_id, landing_id, source_id, stream_id, country, device_type, os, browser, creative, sub_id_N or param_<name> (param_ad_name). For organic also entry_page, referrer_domain, param_utm_source, param_utm_campaign. Defaults: campaign_id; offer_id for significance; creative for fatigue; the best available for organic.'),
    goal: z.enum(['conversion', 'sale']).optional().describe('significance only: any conversion, or approved sales and deposits.'),
    traffic: z.enum(['free', 'paid']).optional().describe('summary only: free adds pages and sources, paid is about spend. Default: free when no spend is recorded.'),
    horizon: z.number().int().min(1).max(30).optional().describe('forecast only: days ahead (default 14).'),
  },
  async (a) => asText(await apiGet('analytics_insights', a))
);

tool(
  'orbitra_revenue_attribution',
  'What share of revenue is linked to an ad id, per traffic source, and why the rest is not (missing or unreplaced macro). Use when ad reports show less revenue than the totals.',
  { date_from: z.string().optional().describe('YYYY-MM-DD'), date_to: z.string().optional().describe('YYYY-MM-DD') },
  async (a) => asText(await apiGet('revenue_attribution_health', a))
);

tool(
  'orbitra_creatives_top',
  'Creative library: creatives by spend/revenue/ROI over a period (the Creatives tab). Answers "which creatives are burning out".',
  {
    date_from: z.string().optional().describe('YYYY-MM-DD; default last 7 days'),
    date_to: z.string().optional().describe('YYYY-MM-DD; default today'),
    platform: z.enum(['facebook', 'tiktok']).optional(),
    sort: z.enum(['spend', 'revenue', 'roi', 'clicks']).optional().default('spend'),
    active_only: z.boolean().optional(),
  },
  async (a) => asText(await apiGet('creatives_list', a))
);

tool(
  'orbitra_creative_detail',
  'One creative from the library: per-day metrics series, the ads that ran it (with statuses and spend) and near-duplicate family.',
  {
    id: z.number().int().describe('Asset id from orbitra_creatives_top.'),
    date_from: z.string().optional(),
    date_to: z.string().optional(),
  },
  async (a) => asText(await apiGet('creative_detail', a))
);

tool(
  'orbitra_system_status',
  'Server/system status: DB size, disk, memory, PHP/SQLite info, geo DB status.',
  {},
  async () => asText(await apiGet('system_status'))
);

// =============================================================================
// MANAGEMENT TOOLS (require a write-scoped API key)
// =============================================================================

const streamSchema = z
  .object({
    id: z.number().int().optional().describe('Of an existing stream: update it in place.'),
    name: z.string().nullable().optional(),
    offer_id: z.number().int().nullable().optional(),
    weight: z.number().int().optional(),
    is_active: z.union([z.number().int(), z.boolean()]).optional(),
    type: z.string().optional().describe("regular | intercepting (checked first) | fallback (served last)"),
    position: z.number().int().optional(),
    // The filter shape is spelled out for assistants: without it a model has
    // to guess the format from what orbitra_get_campaign returns, and OR
    // streams quietly arrived as AND.
    filters: z
      .array(z.any())
      .optional()
      .describe('Each: {name, mode: include|exclude, payload: [values], param (Parameter), sensitivity (Bot)}'),
    filters_logic: z
      .enum(['and', 'or'])
      .optional()
      .describe(
        "'or' = one matching filter is enough (the default for an intercepting stream); 'and' (the default for other streams) = all must match. Leave it out on an existing stream to keep what it has."
      ),
    schema_type: z.string().optional().describe("e.g. 'redirect'."),
    action_payload: z.string().optional(),
    schema_custom: z
      .object({
        offers: z
          .array(z.object({ id: z.number().int(), weight: z.number().int().optional() }).passthrough())
          .optional()
          .describe('Offers to rotate: [{id, weight}]. Weights are relative (100 = all traffic for one offer).'),
        landings: z
          .array(z.object({ id: z.number().int(), weight: z.number().int().optional() }).passthrough())
          .optional()
          .describe("Landings for schema_type 'landing_offer': [{id, weight}]."),
      })
      .passthrough()
      .optional()
      .describe("Stream schema OBJECT, e.g. {\"offers\":[{\"id\":170,\"weight\":100}]}. Not a bare array. For schema_type 'redirect' also set offer_id to the first offer."),
  })
  .passthrough();

const campaignFields = {
  name: z.string().describe('Display name.'),
  alias: z.string().describe('URL alias (unique).'),
  domain_id: z.number().int().nullable().optional(),
  group_id: z.number().int().nullable().optional(),
  source_id: z.number().int().nullable().optional().describe('Traffic source ID.'),
  cost_model: z.enum(['CPC', 'CPuC', 'CPM', 'CPA', 'CPS', 'RevShare']).optional().describe("What the OWNER PAYS for traffic (spend, not payout). Default 'CPC'."),
  cost_value: z.number().optional().describe('Price in the tracker currency (percent for RevShare); becomes the spend of new clicks. 0 for free traffic or when spend is imported.'),
  uniqueness_method: z.string().optional().describe("Default 'IP'."),
  uniqueness_hours: z.number().int().optional().describe('Default 24.'),
  rotation_type: z.enum(['position', 'weight']).optional().describe("Default 'position'."),
  catch_404_stream_id: z.number().int().nullable().optional(),
  streams: z.array(streamSchema).optional().describe('Rotation streams (offers + filters).'),
  postbacks: z.array(z.any()).optional(),
};

tool(
  'orbitra_create_campaign',
  'Create a new campaign. Requires name and alias. Returns the new id and Click API token. Optionally pass streams (offers/rotation).',
  campaignFields,
  async (a) => {
    const res = await apiPost('save_campaign', a);
    return asText(res);
  }
);

tool(
  'orbitra_update_campaign',
  "Update an existing campaign. Only the fields you pass are changed. A stream carrying the id of an existing stream is updated in place (only its sent fields change), one without an id is added, streams you do not mention stay; delete_stream_ids removes. For weights, on/off or the campaign's state use orbitra_set_stream_weights, orbitra_set_stream_active, orbitra_set_rotation_weights, orbitra_set_campaign_state. Postbacks you pass replace the old list.",
  {
    id: z.number().int().describe('Campaign ID to update.'),
    name: z.string().optional(),
    alias: z.string().optional(),
    domain_id: z.number().int().nullable().optional(),
    group_id: z.number().int().nullable().optional(),
    source_id: z.number().int().nullable().optional(),
    cost_model: z.enum(['CPC', 'CPuC', 'CPM', 'CPA', 'CPS', 'RevShare']).optional().describe('What the owner pays for traffic (spend, not payout).'),
    cost_value: z.number().optional(),
    uniqueness_method: z.string().optional(),
    uniqueness_hours: z.number().int().optional(),
    rotation_type: z.enum(['position', 'weight']).optional(),
    catch_404_stream_id: z.number().int().nullable().optional(),
    streams: z
      .array(streamSchema)
      .optional()
      .describe('Streams to update or add. With the id of an existing stream: only the fields you send change. Without an id: added. Streams not mentioned stay.'),
    delete_stream_ids: z.array(z.number().int()).optional().describe('Ids of streams to remove.'),
    postbacks: z.array(z.any()).optional().describe('Replace postbacks. Omit to keep existing.'),
  },
  async (a) => {
    const current = (await apiGet('get_campaign', { id: a.id })).data;
    if (!current) throw new Error(`Campaign ${a.id} not found.`);

    const payload = {
      id: a.id,
      name: a.name ?? current.name,
      alias: a.alias ?? current.alias,
      domain_id: a.domain_id !== undefined ? a.domain_id : current.domain_id,
      group_id: a.group_id !== undefined ? a.group_id : current.group_id,
      source_id: a.source_id !== undefined ? a.source_id : current.source_id,
      cost_model: a.cost_model ?? current.cost_model,
      cost_value: a.cost_value !== undefined ? a.cost_value : current.cost_value,
      uniqueness_method: a.uniqueness_method ?? current.uniqueness_method,
      uniqueness_hours: a.uniqueness_hours ?? current.uniqueness_hours,
      rotation_type: a.rotation_type ?? current.rotation_type,
      catch_404_stream_id:
        a.catch_404_stream_id !== undefined ? a.catch_404_stream_id : current.catch_404_stream_id,
      // Absent challenge_type resets the bot challenge to 'none' on save.
      challenge_type: current.challenge_type ?? 'none',
      challenge_custom_code: current.challenge_custom_code ?? null,
      parameters: current.parameters ?? [],
      streams: mergeStreamsForUpdate(current.streams ?? [], a.streams, a.delete_stream_ids).map(normalizeStreamForSave),
      postbacks:
        a.postbacks ??
        (current.postbacks || []).map((p) => ({
          url: p.url,
          method: p.method || 'GET',
          statuses: p.statuses || 'lead,sale,rejected',
        })),
    };
    return asText(await apiPost('save_campaign', payload));
  }
);

tool(
  'orbitra_bulk_set_campaign_domain',
  'Move many campaigns to other tracking domains in ONE call. Changes only the campaign domain — streams, filters, offers and postbacks are not touched (unlike update_campaign, which re-saves the whole campaign). Pass items:[{id, domain_id}] for a per-campaign mapping, or ids + domain_id to put them all on one domain (domain_id null unbinds). Returns old_link/new_link for every campaign.',
  {
    items: z
      .array(z.object({ id: z.number().int(), domain_id: z.number().int().nullable() }))
      .optional()
      .describe('Per-campaign target domains.'),
    ids: z.array(z.number().int()).optional().describe('Campaign ids that all go to domain_id.'),
    domain_id: z.number().int().nullable().optional().describe('Target domain for ids.'),
  },
  async (a) => asText(await apiPost('bulk_set_campaign_domain', a))
);

tool(
  'orbitra_bulk_create_campaigns',
  'Create many campaigns in one call. Pass an array; each item needs at least name and alias. Returns a per-item result with new ids/tokens or errors.',
  {
    campaigns: z
      .array(z.object(campaignFields).passthrough())
      .min(1)
      .describe('Array of campaign definitions.'),
  },
  async (a) => {
    const results = [];
    for (const c of a.campaigns) {
      try {
        const res = await apiPost('save_campaign', c);
        results.push({ name: c.name, alias: c.alias, ok: true, data: res.data ?? res });
      } catch (err) {
        results.push({ name: c.name, alias: c.alias, ok: false, error: err.message });
      }
    }
    const created = results.filter((r) => r.ok).length;
    return asText({ requested: a.campaigns.length, created, failed: results.length - created, results });
  }
);

tool(
  'orbitra_delete_campaign',
  'Soft-delete a campaign (moves it to the archive).',
  { id: z.number().int() },
  async (a) => asText(await apiPost('delete_campaign', { id: a.id }))
);

tool(
  'orbitra_copy_campaign',
  'Duplicate an existing campaign (with its streams).',
  { id: z.number().int() },
  async (a) => asText(await apiPost('copy_campaign', { id: a.id }))
);

// ---- Routine actions -------------------------------------------------------
// One clear job each, on api.php actions that touch only what they name. The
// editor's save replaces the whole campaign (every stream, every postback),
// which is right for the form and wrong for "give stream 3 seventy percent".

const rotationWeight = z.object({
  id: z.number().int().describe('Offer or landing ID.'),
  weight: z.number().int().min(0).max(100).describe('New weight: share of traffic in %.'),
});

tool(
  'orbitra_set_stream_weights',
  'Set the traffic share (weight, %) of one or more streams of a campaign. Streams you do not list keep their weight. Stream ids come from orbitra_get_campaign. Returns every stream with its resulting share.',
  {
    campaign_id: z.number().int().describe('Campaign ID.'),
    weights: z
      .array(z.object({ stream_id: z.number().int().describe('Stream ID.'), weight: z.number().int().min(0).max(100).describe('New weight: share of traffic in %.') }))
      .min(1)
      .describe('Streams to change.'),
    rotation_type: z.enum(['position', 'weight']).optional().describe("Pass 'weight' to switch the campaign to rotation by weight; the default 'position' ignores stream weights."),
  },
  async (a) => asText(await apiPost('campaign_set_stream_weights', a))
);

tool(
  'orbitra_set_stream_active',
  'Switch streams of a campaign on or off; the rest of the campaign is not touched. The last enabled stream cannot be switched off: stop the campaign instead (orbitra_set_campaign_state).',
  {
    campaign_id: z.number().int().describe('Campaign ID.'),
    streams: z
      .array(z.object({ stream_id: z.number().int().describe('Stream ID.'), is_active: z.boolean().describe('true = on, false = off.') }))
      .min(1)
      .describe('Streams to switch.'),
  },
  async (a) => asText(await apiPost('campaign_set_stream_active', a))
);

tool(
  'orbitra_set_campaign_state',
  "Start or stop a campaign. A stopped (paused) campaign keeps its settings but no longer serves traffic. Stopping spend usually means pausing the ads at the traffic source too: pass sync_ads=true for that, as the panel's switch does.",
  {
    campaign_id: z.number().int().describe('Campaign ID.'),
    state: z.enum(['active', 'paused']).describe("'active' = running, 'paused' = stopped."),
    sync_ads: z.boolean().optional().describe('Also pause/resume the linked ad-network campaigns (Facebook, TikTok…). Default false.'),
  },
  async (a) => asText(await apiPost('campaign_set_state', a))
);

tool(
  'orbitra_set_rotation_weights',
  "Set the weights of offers or landings inside one stream's rotation. Items you do not list keep theirs. Refused while auto-optimisation manages that list (pass turn_off_auto to switch it off here). Returns the items with their shares.",
  {
    campaign_id: z.number().int().describe('Campaign ID.'),
    stream_id: z.number().int().describe('Stream ID (from orbitra_get_campaign).'),
    offers: z.array(rotationWeight).min(1).optional().describe('Offers to re-weigh: [{id, weight}].'),
    landings: z.array(rotationWeight).min(1).optional().describe('Landings to re-weigh: [{id, weight}].'),
    turn_off_auto: z.boolean().optional().describe('Switch auto-optimisation off for the lists you are changing.'),
  },
  async (a) => asText(await apiPost('stream_set_rotation_weights', a))
);

// ---- Offers ----------------------------------------------------------------

const offerFields = {
  name: z.string(),
  url: z.string().optional().describe('Offer/destination URL.'),
  affiliate_network_id: z.number().int().nullable().optional(),
  group_id: z.number().int().nullable().optional(),
  redirect_type: z.string().optional().describe("How the visitor is sent to the offer. One of: 'redirect' (HTTP 302, default), 'js' (client-side window.location), 'meta_refresh' (meta refresh tag), 'double_meta' (two meta refresh hops with no referrer, hides the traffic source from the offer), 'frame'/'iframe' (rendered in a full-page iframe), 'form_submit' (auto-submitted POST form), 'preload'/'curl_proxy' (remote page served through this server)."),
  is_local: z.boolean().optional(),
  geo: z.string().optional().describe('Comma-separated country codes, e.g. "US,CA".'),
  payout_type: z.enum(['cpa', 'cpl', 'crg', 'revshare']).optional().describe("Default 'cpa'."),
  payout_value: z.number().optional(),
  payout_auto: z.boolean().optional(),
  allow_rebills: z.boolean().optional(),
  capping_limit: z.number().int().optional(),
  capping_timezone: z.string().optional(),
  alt_offer_id: z.number().int().nullable().optional(),
  notes: z.string().optional(),
  state: z.enum(['active', 'paused', 'archived']).optional(),
};

tool(
  'orbitra_create_offer',
  'Create a new offer.',
  offerFields,
  async (a) => asText(await apiPost('save_offer', a))
);

tool(
  'orbitra_update_offer',
  'Update an existing offer. Only fields you pass are changed (re-reads the offer and merges).',
  { id: z.number().int(), ...Object.fromEntries(Object.entries(offerFields).map(([k, v]) => [k, v.optional?.() ?? v])) },
  async (a) => {
    const current = (await apiGet('get_offer', { id: a.id })).data;
    if (!current) throw new Error(`Offer ${a.id} not found.`);
    const payload = { ...current, ...a };
    return asText(await apiPost('save_offer', payload));
  }
);

tool(
  'orbitra_delete_offer',
  'Delete an offer.',
  { id: z.number().int() },
  async (a) => asText(await apiPost('delete_offer', { id: a.id }))
);

// ---- Domains ---------------------------------------------------------------

tool(
  'orbitra_create_domain',
  'Add a tracking domain. After DNS points to the server you can trigger SSL separately in the UI. cloudflare_create_zone=true provisions the CF zone when it does not exist yet and delegates the registrar (Namecheap/Dynadot) to Cloudflare\'s name servers.',
  {
    name: z.string().describe('Domain name, e.g. track.example.com.'),
    group_id: z.number().int().nullable().optional(),
    index_campaign_id: z.number().int().nullable().optional().describe('Campaign to serve on the root path. The root has one owner (a campaign, a static site or a PWA): refused with domain_root_taken when a site or a PWA opening from it already holds this domain\'s root.'),
    root_landing_id: z.number().int().nullable().optional().describe('Local (non-PWA) landing archive to serve as a multi-page static site directly at the domain root without /lander/<slug>/ prefixes. Live campaign aliases and tracker routes keep priority. The root has one owner: refused with domain_root_taken when a campaign or a PWA opening from it already holds this domain\'s root.'),
    catch_404: z.boolean().optional(),
    is_noindex: z.boolean().optional(),
    https_only: z.boolean().optional(),
    cloudflare_create_zone: z.boolean().optional().describe('Create the domain\'s Cloudflare zone when no account has it, reveal the assigned name servers and set them at the registrar holding the domain (Namecheap/Dynadot). The token needs Zone:Edit; a missing registrar leaves the NS for the operator.'),
  },
  async (a) => asText(await apiPost('save_domain', a))
);

tool(
  'orbitra_delete_domain',
  'Delete a tracking domain.',
  { id: z.number().int() },
  async (a) => asText(await apiPost('delete_domain', { id: a.id }))
);

tool(
  'orbitra_check_domain_dns',
  'Check DNS resolution for a domain (does it point at this server yet).',
  { id: z.number().int() },
  async (a) => asText(await apiGet('check_domain_dns', { id: a.id }))
);

tool(
  'orbitra_ssl_environment',
  'Read-only SSL diagnostics: whether this server can issue certificates at all (certbot installed, sudo rule for the web user, ACME dir writable) and the detected server IP that DNS pre-flights compare A records against. When domains sit in waiting_dns despite DNS pointing at the server, call this first: a wrong detected IP is fixed with the server_ip_override setting, environment problems are fixed on the server. Admin API key required.',
  {},
  async () => asText(await apiGet('ssl_environment'))
);

tool(
  'orbitra_reissue_ssl',
  'Issue or re-issue the Let\'s Encrypt certificate for ONE domain now, synchronously — certbot runs for tens of seconds, so expect a slow answer. Doubles as "issue now" for a first certificate. Refuses Cloudflare-proxied domains (their SSL is at the edge) and domains whose DNS does not point at this server; the error says which IP was expected and which was seen, so diagnose with orbitra_ssl_environment / orbitra_check_domain_dns before retrying. Admin API key required. Mind the Let\'s Encrypt rate limits (50 certs per registered domain per week) when looping over many domains — prefer orbitra_run_ssl_worker, which respects the retry backoff.',
  { id: z.number().int().describe('Domain ID (from orbitra_list_domains).') },
  async (a) => asText(await apiPost('reissue_ssl', { id: a.id }))
);

tool(
  'orbitra_run_ssl_worker',
  'Work the certificate queue once, now, instead of waiting for cron: issues up to 5 pending certificates (respecting the failure backoff and the DNS gate), re-probes already-installed ones, and returns counters plus the environment report (certbot present, detected server IP). Slow — certbot runs per domain, so a full batch can take minutes. Call repeatedly while domains remain pending; if domains sit in waiting_dns although their DNS points here, check the reported server_ip (fixable via the server_ip_override setting). Admin API key required.',
  {},
  async () => asText(await apiPost('run_ssl_worker'))
);

// ---- Integrations ----------------------------------------------------------

const INTEGRATION_METHODS = [
  'kclient_js', 'kclient_php', 'kclient_php_secondary', 'kclient_php_offer_link',
  'kclient_php_get_offer', 'tracking_script', 'banner_script', 'banner_iframe',
  'campaign_url', 'link', 'iframe', 'script', 'pixel', 'countdown',
  'back_button', 'exit_intent', 'wordpress',
];

tool(
  'orbitra_get_integration_code',
  'Ready-to-paste integration code for a campaign: KClient JS/PHP, tracking script, banners, ad-network snippets (link/iframe/script), click/conversion pixel, countdown widget, Back Button trap, exit-intent popup, WordPress shortcodes, plain campaign URL. Generated by the SAME generator the panel uses, with the campaign\'s own https domain, token and id already substituted — what you get is what the Tracking tab would copy. The tracker address defaults to the campaign\'s bound domain (its https host) and falls back to the panel\'s own origin; pass tracker_url to override, e.g. a CDN front. options carries per-method knobs as an object: pixel {pixel_type:"conversion", conv_status:"sale", payout, subid_param}, countdown {hours, minutes, theme:"purple|emerald|fire|dark", header_text, button_text, offer_url, expire_action:"redirect", expire_url}, back_button {trap_url, delay, log_click:false}, exit_intent {heading, text, popup_button_text, button_color, offer_url, show_delay, close_on_backdrop}, banner_script/banner_iframe {width, height}, kclient_js {base64:true}, kclient_php {send_params:false}.',
  {
    campaign_id: z.number().int().describe('Campaign ID (from orbitra_list_campaigns).'),
    method: z.enum(INTEGRATION_METHODS).describe('Snippet kind to generate.'),
    tracker_url: z.string().optional().describe('Base URL written into the code; default = the campaign domain or the panel origin.'),
    options: z.record(z.string(), z.unknown()).optional().describe('Per-method options object, see the tool description.'),
  },
  async (a) => asText(await apiGet('integration_code', {
    campaign_id: a.campaign_id,
    method: a.method,
    tracker_url: a.tracker_url ?? '',
    options: a.options === undefined ? '' : JSON.stringify(a.options),
  }))
);

tool(
  'orbitra_list_app_configs',
  'App Configs stored on the tracker: named JSON payloads (stub page, banner, WebView config) served publicly at /api.php?action=app_config&key=<config_key> for landings and third-party sites. Each row carries its config_key, the campaign it can be bound to and its payload.',
  {},
  async () => asText(await apiGet('app_configs'))
);

tool(
  'orbitra_save_app_config',
  'Create or update an App Config (named JSON payload served at /api.php?action=app_config&key=<config_key>). Pass id to update; without id a new config_key is minted. config_json may be an object or a JSON string. Set is_active=false to keep the entry but serve {"active":false}.',
  {
    id: z.number().int().optional().describe('Existing config id to update; omit to create.'),
    name: z.string().describe('Human-readable name.'),
    config_json: z.union([z.record(z.string(), z.unknown()), z.string()]).describe('The payload: object or JSON string.'),
    campaign_id: z.number().int().nullable().optional().describe('Optional campaign binding.'),
    is_active: z.boolean().optional(),
  },
  async (a) => asText(await apiPost('save_app_config', {
    id: a.id ?? 0,
    name: a.name,
    config_json: typeof a.config_json === 'string' ? a.config_json : JSON.stringify(a.config_json),
    campaign_id: a.campaign_id ?? 0,
    is_active: a.is_active === undefined ? 1 : (a.is_active ? 1 : 0),
  }))
);

tool(
  'orbitra_telegram_status',
  'Telegram bot state: connected or not, bot username, webhook vs polling mode, last poll run and last error, notify/daily settings. Read-only.',
  {},
  async () => asText(await apiGet('telegram_settings'))
);

tool(
  'orbitra_integrations_status',
  'What is connected on this tracker, in one call: Cloudflare (accounts, proxied domains), the Telegram bot, and traffic sources with their OAuth/token state (Facebook, TikTok, Google Ads, custom). Each section reports its own connected/error state — one failing section never hides the rest.',
  {},
  async () => {
    const grab = async (action) => {
      try {
        const res = await apiGet(action);
        return res.data ?? res;
      } catch (err) {
        return { error: err?.message || String(err) };
      }
    };
    const [cloudflare, telegram, sources] = await Promise.all([
      grab('cloudflare_status'),
      grab('telegram_settings'),
      grab('traffic_sources'),
    ]);
    return asText({ cloudflare, telegram, traffic_sources: sources });
  }
);

// ---- Pixel Vault -----------------------------------------------------------

tool(
  'orbitra_list_pixel_profiles',
  'Pixel Vault: saved ad pixels (Facebook, TikTok, ...) with id, name, pixel_id, status, masked token and proxy, and the campaigns each is attached to (proxy_source: profile = inherited, campaign = its own, none = events leave from the tracker server IP). Secrets are never returned.',
  {},
  async () => asText(await apiGet('pixel_profiles_list'))
);

tool(
  'orbitra_save_pixel_profile',
  'Create or edit a Pixel Vault profile, including the proxy its server-side events (Conversions API) go through. With id only the passed fields change: to set a proxy send {id, proxy_url}. Every attached campaign follows, except one with its own proxy. Needs an admin key to edit.',
  {
    id: z.number().int().optional().describe('Profile id to edit; omit to create.'),
    name: z.string().optional().describe('Required to create.'),
    pixel_id: z.string().optional().describe('Required to create.'),
    traffic_source: z.enum(['facebook', 'tiktok', 'google_ads', 'snapchat', 'pinterest']).optional(),
    niche: z.string().optional().describe('Free-form tag for grouping.'),
    token: z.string().optional().describe('Conversions API token. Omit to keep the saved one.'),
    proxy_url: z.string().optional().describe('scheme://user:pass@host:port (http, https, socks5, socks4) or host:port:user:pass. "" removes it.'),
    event_url: z.string().optional(),
    test_event_code: z.string().optional(),
    events: z.string().optional().describe('Comma-separated, e.g. PageView,Lead,Purchase.'),
    is_active: z.boolean().optional(),
    browser_pixel: z.boolean().optional().describe('Also put the browser pixel on pages the tracker serves.'),
  },
  async (a) => asText(await apiPost('save_pixel_profile', a))
);

tool(
  'orbitra_attach_pixel_profile',
  'Attach a Pixel Vault profile to a campaign; it replaces the profile attached before. The profile proxy is inherited unless proxy_url gives this campaign its own. Admin key.',
  {
    campaign_id: z.number().int(),
    pixel_profile_id: z.number().int().describe('Profile id; 0 detaches the current one.'),
    proxy_url: z.string().optional().describe('Own proxy for this campaign only; "" returns to the profile proxy.'),
  },
  async (a) => asText(await apiPost('attach_pixel_profile', a))
);

tool(
  'orbitra_test_pixel_profile',
  'Send a test event to Facebook or TikTok through the proxy of the profile (and of each attached campaign with its own) and report per proxy whether it was accepted. Without a test_event_code on a Facebook profile the event counts as a real one. Admin key.',
  {
    id: z.number().int().describe('Pixel Vault profile id.'),
    event_name: z.string().optional().describe('Default: Lead (Facebook), CompleteRegistration (TikTok).'),
  },
  async (a) => asText(await apiPost('pixel_profile_test_event', a))
);

// ---- Traffic sources -------------------------------------------------------

tool(
  'orbitra_create_traffic_source',
  'Create a traffic source. Use orbitra_list_traffic_source_templates first to grab a template + parameters for known platforms.',
  {
    name: z.string(),
    template: z.string().optional().describe('Template key, e.g. facebook, tiktok, google_ads.'),
    postback_url: z.string().optional(),
    postback_statuses: z.string().optional().describe("Default 'lead,sale'."),
    parameters_json: z.any().optional().describe('Token/param mapping object or JSON string.'),
    notes: z.string().optional(),
    state: z.enum(['active', 'paused']).optional(),
  },
  async (a) => asText(await apiPost('traffic_sources', a))
);

tool(
  'orbitra_list_traffic_source_templates',
  'List built-in traffic source templates (Facebook, TikTok, Google Ads, ...) with their default parameters.',
  {},
  async () => asText(await apiGet('traffic_source_templates'))
);

// ---- Landings --------------------------------------------------------------

tool(
  'orbitra_create_landing',
  'Create a landing page entry (external URL). For local ZIP landings use the Orbitra UI upload.',
  {
    name: z.string(),
    url: z.string().optional(),
    group_id: z.number().int().nullable().optional(),
    type: z.string().optional().describe("e.g. 'external'."),
    action_payload: z.string().optional(),
    state: z.enum(['active', 'paused']).optional(),
  },
  async (a) => asText(await apiPost('save_landing', a))
);

// =============================================================================
// AUTOMATION: campaign rules and landing text A/B tests
// =============================================================================

const RULE_METRICS = ['clicks', 'conversions', 'sales', 'registrations', 'deposits', 'cost', 'revenue', 'profit', 'roi', 'cr', 'epc'];

tool(
  'orbitra_campaign_rules',
  'List the automation rules of a campaign ("if these numbers over the last N hours, then notify / pause the campaign / switch an offer or landing off in the split").',
  { campaign_id: z.number().int() },
  async (a) => asText(await apiGet('campaign_rules', a))
);

tool(
  'orbitra_save_campaign_rule',
  'Create or update a campaign rule. target: campaign | offers | landings (each offer/landing in the campaign split is judged separately). action: notify (Telegram only) | pause_campaign (campaign target) | disable_item (offers/landings target; never switches off the last enabled item). Conditions are ANDed; ROI and CR are percentages. Pass id to update.',
  {
    campaign_id: z.number().int(),
    id: z.number().int().optional(),
    name: z.string().optional(),
    target: z.enum(['campaign', 'offers', 'landings']),
    action: z.enum(['notify', 'pause_campaign', 'disable_item']),
    conditions: z
      .array(z.object({ metric: z.enum(RULE_METRICS), op: z.enum(['gt', 'gte', 'lt', 'lte', 'eq']), value: z.number() }))
      .min(1)
      .max(5),
    window_hours: z.number().int().min(1).max(720).optional(),
    cooldown_hours: z.number().int().min(1).max(720).optional(),
    interval_min: z.number().int().min(5).max(1440).optional(),
    is_active: z.boolean().optional(),
  },
  async (a) => asText(await apiPost('campaign_rule_save', a))
);

// Change log (issue #27): what was changed on a campaign, offer, landing or
// traffic source and when, with the numbers before and after each change.
const CHANGE_CATEGORIES = ['bid', 'creative', 'landing', 'offer', 'stream', 'budget', 'geo', 'targeting', 'external', 'other'];
const CHANGE_ENTITIES = ['campaign', 'offer', 'landing', 'source'];

tool(
  'orbitra_change_log',
  'The change log of one object (entity_type + entity_id; campaign_id alone means a campaign) or of everything visible (no object): manual entries ("CPC 0.12 → 0.15", "added creative #4") plus, for campaigns, the tracker\'s own actions (rules that acted, rotation passes, state toggles; auto="0" hides them). campaign_ids / offer_ids / landing_ids / source_ids (comma-separated) narrow the "everything" mode. Times: changed_at UTC, local_time in the tracker timezone; date_from/date_to are local Y-m-d.',
  {
    entity_type: z.enum([...CHANGE_ENTITIES, 'all']).optional(),
    entity_id: z.number().int().optional(),
    campaign_id: z.number().int().optional(),
    campaign_ids: z.string().optional(),
    offer_ids: z.string().optional(),
    landing_ids: z.string().optional(),
    source_ids: z.string().optional(),
    date_from: z.string().optional(),
    date_to: z.string().optional(),
    auto: z.enum(['0', '1']).optional(),
    limit: z.number().int().min(1).max(2000).optional(),
  },
  async (a) => asText(await apiGet('campaign_changes', a))
);

tool(
  'orbitra_record_change',
  'Record a change in the change log of a campaign, offer, landing or traffic source, so it shows on the charts and gets a before/after comparison. Use it after changing something — in the tracker or in the ad account (category external). changed_at is local "Y-m-d H:i" in the tracker timezone; omit for now; never in the future. stream_id narrows a campaign entry to one stream. Pass id to edit an entry.',
  {
    entity_type: z.enum(CHANGE_ENTITIES),
    entity_id: z.number().int(),
    id: z.number().int().optional(),
    category: z.enum(CHANGE_CATEGORIES),
    title: z.string().min(1).max(200),
    note: z.string().max(4000).optional(),
    changed_at: z.string().optional(),
    stream_id: z.number().int().optional(),
  },
  async (a) => asText(await apiPost('campaign_change_save', a))
);

tool(
  'orbitra_change_impact',
  'Before / after numbers of recorded changes: one (id), every change of one object (entity_type + entity_id), or the newest changes across everything visible (no object). Clicks, conversions, CR, approve, EPC, CPC, ROI, profit in equal windows (window = 24, 72, 168, 336 or 720 hours — 1, 3, 7, 14, 30 days) clipped at the object\'s neighbouring change and at its first click. An offer/landing/source counts its traffic across all campaigns. Counted by click time. settling=true: postbacks for the "after" clicks are still arriving; low_sample=true: too few events for the deltas to mean much.',
  {
    entity_type: z.enum([...CHANGE_ENTITIES, 'all']).optional(),
    entity_id: z.number().int().optional(),
    campaign_id: z.number().int().optional(),
    id: z.number().int().optional(),
    window: z.union([z.literal(24), z.literal(72), z.literal(168), z.literal(336), z.literal(720)]).optional(),
  },
  async (a) => asText(await apiGet('campaign_change_impact', a))
);

// A text A/B test belongs to a page the tracker serves itself: a local
// landing (landing_id) or a local offer's page (offer_id). Exactly one of the
// two — the panel's editors send the one they are open on.
const TEXT_TEST_PAGE = {
  landing_id: z.number().int().optional(),
  offer_id: z.number().int().optional(),
};
const textTestPage = (a) => {
  const page = a.landing_id != null ? { landing_id: a.landing_id } : a.offer_id != null ? { offer_id: a.offer_id } : null;
  if (!page) {
    throw new Error('Pass landing_id (a local landing) or offer_id (a local offer page).');
  }
  return page;
};

tool(
  'orbitra_text_tests',
  'Text A/B tests of a page the tracker serves itself — a local landing (landing_id) or a local offer page (offer_id); exactly one of the two. Each test swaps one piece of text (headline, paragraph, button) for variants and reports views, conversions and the probability each variant is best. The goal follows the page: lp CTR (the share who went on to the offer) on a landing, the conversion rate on an offer page.',
  TEXT_TEST_PAGE,
  async (a) => asText(await apiGet('text_tests', textTestPage(a)))
);

tool(
  'orbitra_text_test_candidates',
  'Texts on a page the tracker serves itself that can be A/B tested (title, headings, buttons, paragraphs), exactly as the tracker can find them on the page. landing_id for a local landing, offer_id for a local offer page — exactly one of the two.',
  TEXT_TEST_PAGE,
  async (a) => asText(await apiGet('text_test_candidates', textTestPage(a)))
);

tool(
  'orbitra_save_text_test',
  'Create or update a text A/B test on a page the tracker serves itself: a local landing (landing_id) or a local offer page (offer_id), exactly one of the two. original_text must be text that is on the page (see orbitra_text_test_candidates); variants are the alternatives (the original is always kept as the control). mode auto shifts traffic to the likely winner; equal keeps an even split. Pass id to update.',
  {
    ...TEXT_TEST_PAGE,
    id: z.number().int().optional(),
    name: z.string().optional(),
    original_text: z.string(),
    variants: z.array(z.string()).min(1).max(7),
    mode: z.enum(['auto', 'equal']).optional(),
    is_active: z.boolean().optional(),
  },
  async (a) => asText(await apiPost('text_test_save', { ...textTestPage(a), id: a.id, name: a.name, original_text: a.original_text, mode: a.mode, is_active: a.is_active, variants: a.variants.map((t) => ({ text: t, source: 'ai' })) }))
);

// =============================================================================
// CRM — ORDERS & ANTI-SHAVING VAULT (admin-only)
// =============================================================================

tool(
  'orbitra_crm_leads',
  'Admin-only. List CRM vault leads with anti-shaving reconciliation flags and KPI totals (total, approved, processing, rejected, trash, suspects, lost, duplicates, revenue). Use status="suspect", "lost", or "duplicate" to check for shaving.',
  {
    status: z.enum(['all', 'processing', 'approved', 'rejected', 'trash', 'qa', 'suspect', 'lost', 'duplicate']).default('all').describe('Filter by lead status or anti-shaving flag.'),
    campaign_id: z.number().int().positive().optional().describe('Optional campaign id filter.'),
    search: z.string().optional().describe('Search by click_id, customer name, raw/clean phone, network lead id or network.'),
    page: z.number().int().positive().default(1).describe('Page number (default 1).'),
    per_page: z.number().int().min(10).max(500).default(50).describe('Rows per page (10-500, default 50).'),
  },
  async (a) => asText(await apiGet('crm_leads', a))
);

tool(
  'orbitra_crm_lead_evidence',
  'Admin-only. Fetch full anti-shaving evidence for one CRM lead by numeric id or click_id: raw & E.164 phone, exact network API request/response, S2S postbacks, flags and a ready-to-send support summary.',
  {
    id: z.number().int().positive().optional().describe('Numeric CRM lead id.'),
    click_id: z.string().optional().describe('ClickID / SubID if numeric id is not known.'),
  },
  async (a) => asText(await apiGet('crm_lead_evidence', a))
);

tool(
  'orbitra_crm_update_lead',
  'Admin-only. Manually update a CRM lead status (and optional payout); also updates the matching conversion row.',
  {
    id: z.number().int().positive().describe('Numeric CRM lead id.'),
    status: z.enum(['lead', 'processing', 'sale', 'approved', 'rejected', 'trash']).describe('New status.'),
    payout: z.number().min(0).optional().describe('Optional payout override.'),
  },
  async (a) => asText(await apiPost('crm_lead_update', a))
);

// =============================================================================
// LOCAL LANDINGS & OFFERS (STATIC GENERATION / ADAPTATION)
// =============================================================================

tool(
  'orbitra_list_landing_files',
  'List text/code files inside a local landing folder (e.g. index.html, styles.css, app.js). Use before reading or translating a landing.',
  {
    id: z.number().int().positive().describe('Landing id.'),
  },
  async ({ id }) => asText(await apiGet('landing_files', { id }))
);

tool(
  'orbitra_read_landing_file',
  'Read a file from a local landing folder (e.g. "index.html", "styles.css").',
  {
    id: z.number().int().positive().describe('Landing id.'),
    path: z.string().min(1).describe('Relative file path inside the landing folder.'),
  },
  async ({ id, path }) => asText(await apiGet('get_landing_file', { id, path }))
);

tool(
  'orbitra_create_local_landing',
  'Create a new local landing (or a static copy of an existing local landing via copy_from_id). Never overwrites live pages. Optionally write initial index.html or files (HTML/CSS/JS/SVG/JSON/TXT only; no PHP).',
  {
    name: z.string().min(1).describe('Name for the new local landing.'),
    copy_from_id: z.number().int().positive().optional().describe('Optional existing local landing id to copy static files from (for translation or adaptation).'),
    group_id: z.number().int().positive().optional().describe('Optional landing group id.'),
    slug: z.string().optional().describe('Optional URL folder slug (auto-generated from name if omitted).'),
    html: z.string().optional().describe('Optional initial index.html content.'),
    files: z.array(z.object({
      path: z.string().min(1).describe('Relative path, e.g. "styles.css" or "app.js".'),
      content: z.string().describe('File contents.'),
    })).optional().describe('Optional additional static files to create.'),
  },
  async (a) => asText(await apiPost('local_landing_create', a))
);

tool(
  'orbitra_write_landing_file',
  'Create or update one static file (HTML, CSS, JS, SVG, JSON, TXT) inside a local landing. Refuses to edit landings used by an active campaign — copy them first with orbitra_create_local_landing. PHP is blocked.',
  {
    id: z.number().int().positive().describe('Local landing id.'),
    path: z.string().min(1).describe('Relative file path, e.g. "index.html", "styles.css", "app.js".'),
    content: z.string().describe('Full file content.'),
  },
  async (a) => asText(await apiPost('local_landing_write_file', a))
);

tool(
  'orbitra_list_offer_files',
  'List files inside a local offer folder (offers/<id>/).',
  {
    id: z.number().int().positive().describe('Offer id.'),
  },
  async ({ id }) => asText(await apiGet('offer_files', { id }))
);

tool(
  'orbitra_read_offer_file',
  'Read a file from a local offer folder (e.g. "index.html").',
  {
    id: z.number().int().positive().describe('Offer id.'),
    path: z.string().min(1).describe('Relative file path inside the offer folder.'),
  },
  async ({ id, path }) => asText(await apiGet('get_offer_file', { id, path }))
);

tool(
  'orbitra_create_local_offer',
  'Create a new local offer (is_local=1) or a static copy of an existing local offer via copy_from_id. Optionally write initial index.html or static files (HTML/CSS/JS/SVG/JSON/TXT only; no PHP).',
  {
    name: z.string().min(1).describe('Name for the new local offer.'),
    copy_from_id: z.number().int().positive().optional().describe('Optional existing local offer id to copy static files and defaults from.'),
    group_id: z.number().int().positive().optional().describe('Optional offer group id.'),
    geo: z.string().optional().describe('Optional GEO code, e.g. "DE" or "IT".'),
    payout_value: z.number().min(0).optional().describe('Optional payout value.'),
    payout_type: z.enum(['cpa', 'cpc']).optional().describe('Optional payout type (cpa or cpc).'),
    notes: z.string().optional().describe('Optional notes.'),
    html: z.string().optional().describe('Optional initial index.html content.'),
    files: z.array(z.object({
      path: z.string().min(1).describe('Relative path, e.g. "styles.css".'),
      content: z.string().describe('File contents.'),
    })).optional().describe('Optional additional static files to create.'),
  },
  async (a) => asText(await apiPost('local_offer_create', a))
);

tool(
  'orbitra_write_offer_file',
  'Create or update one static file (HTML, CSS, JS, SVG, JSON, TXT) inside a local offer. Refuses to edit offers used by an active campaign — copy them first with orbitra_create_local_offer. PHP is blocked.',
  {
    id: z.number().int().positive().describe('Local offer id.'),
    path: z.string().min(1).describe('Relative file path, e.g. "index.html", "styles.css".'),
    content: z.string().describe('Full file content.'),
  },
  async (a) => asText(await apiPost('local_offer_write_file', a))
);

// =============================================================================
// ADVANCED ESCAPE HATCH
// =============================================================================

tool(
  'orbitra_api_request',
  'Advanced: call any Orbitra api.php endpoint directly. Use when no dedicated tool exists. method=GET for reads, POST for writes (needs a write key). See docs/api.md for actions.',
  {
    method: z.enum(['GET', 'POST']).default('GET'),
    action: z.string().describe('The api.php action, e.g. "trends", "settings".'),
    params: z.record(z.any()).optional().describe('Query-string params (for GET or extra POST params).'),
    body: z.record(z.any()).optional().describe('JSON body for POST.'),
  },
  async (a) => {
    if (a.method === 'POST') {
      return asText(await apiPost(a.action, a.body || {}, a.params || {}));
    }
    return asText(await apiGet(a.action, a.params || {}));
  }
);

// ---- link checks -------------------------------------------------------------

tool(
  'orbitra_link_checks_summary',
  'Link checks: how many tracked offers and domains are OK / need attention / broken — the number behind the badge in the panel. Read-only.',
  {},
  async () => asText(await apiGet('link_checks_summary'))
);

tool(
  'orbitra_link_checks_list',
  'Link checks: the offers and domains the tracker opens on a schedule, with status, the reason in words, last and next check and the redirect chain of the last check. Problems come first. Filters: type (offer|domain), status (failed|warning|ok|pending|problem), q (name or URL). Pass an id to get one link.',
  {
    id: z.number().int().optional(),
    type: z.enum(['offer', 'domain']).optional(),
    status: z.enum(['failed', 'warning', 'ok', 'pending', 'problem']).optional(),
    q: z.string().optional(),
    limit: z.number().int().min(1).max(500).optional(),
  },
  async (a) => asText(await apiGet('link_checks_list', {
    ...(a.id ? { id: a.id } : {}),
    ...(a.type ? { type: a.type } : {}),
    ...(a.status ? { status: a.status } : {}),
    ...(a.q ? { q: a.q } : {}),
    ...(a.limit ? { limit: a.limit } : {}),
  }))
);

tool(
  'orbitra_link_check_now',
  "Book link checks for the worker's next run (within a minute): pass ids from orbitra_link_checks_list. Capped at 100 per 10 minutes — every check of an offer link is a click in the partner network's statistics. Write key required.",
  { ids: z.array(z.number().int()).min(1) },
  async (a) => asText(await apiPost('link_check_now', { ids: a.ids }))
);

// ---- published schemas ------------------------------------------------------

// tools/list (and the tools.json manifest generated from it) carries each tool's
// arguments as JSON Schema, and clients read that document as the contract. zod 3's
// converter wrote it one way; zod 4's built-in toJSONSchema describes the same zod
// types another way: every integer carries the safe-integer bounds, a plain object has
// no additionalProperties, "anything" is {} rather than true, records get propertyNames,
// and the keys come in another order. Every schema is written back into the shape
// clients have always seen, so a zod upgrade does not move the contract.
// (manifest.js --check fails when this stops holding.)
const SAFE_INTEGER = 9007199254740991;
const KEY_ORDER = [
  'type',
  'enum',
  'items',
  'minItems',
  'maxItems',
  'minLength',
  'maxLength',
  'minimum',
  'maximum',
  'exclusiveMinimum',
  'exclusiveMaximum',
  'anyOf',
  'properties',
  'required',
  'additionalProperties',
  'default',
  'description',
];
const isEmptyObject = (v) =>
  Boolean(v) && typeof v === 'object' && !Array.isArray(v) && Object.keys(v).length === 0;

function toContractSchema(node, isRoot = false) {
  if (Array.isArray(node)) return node.map((item) => toContractSchema(item));
  if (!node || typeof node !== 'object' || isEmptyObject(node)) return node;
  const out = {};
  for (const [key, value] of Object.entries(node)) {
    if ((key === 'minimum' && value === -SAFE_INTEGER) || (key === 'maximum' && value === SAFE_INTEGER)) continue;
    if (key === 'propertyNames' || (key === 'items' && isEmptyObject(value))) continue;
    if (key === 'additionalProperties' && isEmptyObject(value)) {
      // A .passthrough() object: zod 3 wrote true. A record of anything: zod 3 kept {}.
      out.additionalProperties = 'properties' in node ? true : value;
      continue;
    }
    // The keys of a properties map are argument names (a tool may well have one called
    // "type" or "items"); only schema keywords are ordered.
    if (key === 'properties' && value && typeof value === 'object' && !Array.isArray(value)) {
      out.properties = Object.fromEntries(Object.entries(value).map(([name, schema]) => [name, toContractSchema(schema)]));
      continue;
    }
    out[key] = toContractSchema(value);
  }
  // zod 3's converter marked a plain object that has fields with additionalProperties:
  // false (unknown keys are dropped when the arguments are parsed); zod 4 leaves the key out.
  if (out.type === 'object' && !isEmptyObject(out.properties) && !('additionalProperties' in out)) {
    out.additionalProperties = false;
  }
  if (isRoot) out.$schema = 'http://json-schema.org/draft-07/schema#';
  const rank = (key) => (KEY_ORDER.indexOf(key) === -1 ? KEY_ORDER.length : KEY_ORDER.indexOf(key));
  return Object.fromEntries(Object.keys(out).sort((a, b) => rank(a) - rank(b)).map((key) => [key, out[key]]));
}

// The server converts schemas inside its tools/list handler, so the one place to put
// the published shape back is the way out: the transport.
function publishContractSchemas(message) {
  const tools = message?.result?.tools;
  if (!Array.isArray(tools)) return message;
  return {
    ...message,
    result: {
      ...message.result,
      tools: tools.map((t) => (t.inputSchema ? { ...t, inputSchema: toContractSchema(t.inputSchema, true) } : t)),
    },
  };
}

// ---- boot ------------------------------------------------------------------

async function main() {
  const transport = new StdioServerTransport();
  const send = transport.send.bind(transport);
  transport.send = (...args) => send(publishContractSchemas(args[0]), ...args.slice(1));
  await server.connect(transport);
  // stderr is safe for logging (stdout is the MCP transport).
  console.error('[orbitra-mcp] ready. URL:', config().url || '(ORBITRA_URL not set)');
}

main().catch((err) => {
  console.error('[orbitra-mcp] fatal:', err);
  process.exit(1);
});
