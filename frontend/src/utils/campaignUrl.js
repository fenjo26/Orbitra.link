// Single source of truth for a campaign's public click URL. A campaign bound
// to a tracking domain is served from that host; without one the panel origin
// itself routes /<alias>. The editor preview and the Campaigns row menu must
// build it the same way, or the copied link and the editor drift apart.
export function campaignLinkUrl(alias, domainName) {
    const baseUrl = domainName ? `https://${domainName}` : window.location.origin;
    return `${baseUrl}/${alias}`;
}

// A traffic source's [{alias, param, macro}] as the campaign's {param: macro} map.
export function sourceToParameters(source) {
    const params = {};
    if (source && Array.isArray(source.parameters)) {
        source.parameters.forEach(p => {
            if (p && p.param && String(p.macro ?? '').trim() !== '') {
                params[p.param] = String(p.macro).trim();
            }
        });
    }
    return params;
}

// The link pasted into the ad network: the click URL plus every non-empty
// parameter (macros like {{ad.id}}) as the query string.
export function campaignFullUrl(alias, domainName, parameters) {
    const url = campaignLinkUrl(alias, domainName);
    const pairs = Object.entries(parameters || {})
        .filter(([, v]) => String(v ?? '').trim() !== '')
        .map(([k, v]) => {
            // Ad networks substitute {{ad.id}}, {keyword}, __CID__ etc. in the
            // URL they are handed — encoded braces (%7B%7B) match no macro
            // table, so every value would arrive empty. Keep braces and colons
            // raw (both legal in a query string); the rest stays encoded.
            const safeVal = encodeURIComponent(String(v).trim())
                .replace(/%7B/gi, '{')
                .replace(/%7D/gi, '}')
                .replace(/%3A/gi, ':');
            return `${encodeURIComponent(k)}=${safeVal}`;
        });
    return pairs.length ? `${url}?${pairs.join('&')}` : url;
}

const parseJson = (raw) => {
    try { return JSON.parse(raw || 'null'); } catch { return null; }
};

// The same link for a row of the campaigns list. A campaign without parameters
// of its own takes its traffic source's, as the editor does when it opens one.
export function campaignRowUrl(camp) {
    const own = parseJson(camp.parameters_json);
    const parameters = own && Object.keys(own).length > 0
        ? own
        : sourceToParameters({ parameters: parseJson(camp.source_parameters_json) });
    return campaignFullUrl(camp.alias, camp.domain_name || null, parameters);
}
