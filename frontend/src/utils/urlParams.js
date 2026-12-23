// URL parameters the clicks really carry (api.php?action=report_params),
// offered on every analytics screen next to the built-in fields. A parameter
// is addressed as param_<name>.
import { useEffect, useState } from 'react';
import { REPORT_DIMENSIONS } from './reportMetrics';

const CACHE_MS = 60000;
const cache = new Map();

const load = (campaignId) => {
    const hit = cache.get(campaignId);
    if (hit && Date.now() - hit.at < CACHE_MS) return hit.promise;
    const promise = fetch(`/api.php?action=report_params${campaignId ? `&campaign_id=${campaignId}` : ''}`)
        .then((r) => r.json())
        .then((j) => (j.status === 'success' && Array.isArray(j.data) ? j.data : []))
        .catch(() => { cache.delete(campaignId); return []; }); // typing a name still works
    cache.set(campaignId, { at: Date.now(), promise });
    return promise;
};

/** [{ key, clicks, example }], most frequent first; [] until loaded. */
export const useUrlParams = (campaignId = 0, enabled = true) => {
    const [params, setParams] = useState([]);
    useEffect(() => {
        if (!enabled) return undefined;
        let alive = true;
        load(Number(campaignId) || 0).then((list) => { if (alive) setParams(list); });
        return () => { alive = false; };
    }, [campaignId, enabled]);
    return params;
};

export const cleanParamName = (raw) => String(raw || '').trim().replace(/^[?&]+/, '').split('=')[0].replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 64);

const BUILT_IN = new Set(REPORT_DIMENSIONS.map((d) => d.id));

/** Field id of a parameter: a built-in one where it exists, so nothing is listed twice. */
export const paramField = (name) => (BUILT_IN.has(`param_${name}`) || !BUILT_IN.has(name) ? `param_${name}` : name);

/** Parameters that have no field of their own yet. */
export const extraParams = (params) => params.filter((p) => !BUILT_IN.has(p.key) && !BUILT_IN.has(`param_${p.key}`));
