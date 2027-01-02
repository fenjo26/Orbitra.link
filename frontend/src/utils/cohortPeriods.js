// Cohort matrix columns: calendar periods or months of campaign life.
// A period number is the one the server uses: year * 12 + month, or
// year * 4 + quarter, both counted from 1.
const SIZE = { month: 12, quarter: 4 };

export const labelToPeriod = (label, granularity) => {
    const m = granularity === 'quarter'
        ? /^(\d+)-Q([1-4])$/.exec(label || '')
        : /^(\d+)-(\d{1,2})$/.exec(label || '');
    return m ? Number(m[1]) * SIZE[granularity === 'quarter' ? 'quarter' : 'month'] + Number(m[2]) : null;
};

export const periodToLabel = (period, granularity) => {
    const size = granularity === 'quarter' ? 4 : 12;
    const year = Math.floor((period - 1) / size);
    const part = ((period - 1) % size) + 1;
    return granularity === 'quarter' ? `${year}-Q${part}` : `${year}-${String(part).padStart(2, '0')}`;
};

// The label of a cohort's n-th period of life: '2026-10', 2 → '2026-12'.
export const shiftLabel = (label, n, granularity) => {
    const start = labelToPeriod(label, granularity);
    return start === null ? '' : periodToLabel(start + n, granularity);
};

// Every calendar period from the first with data to the last, gaps included.
export const calendarColumns = (rows, granularity) => {
    let min = null, max = null;
    for (const r of rows) {
        const start = labelToPeriod(r.cohort_label, granularity);
        if (start === null) continue;
        const p = start + r.period_index;
        if (min === null || p < min) min = p;
        if (max === null || p > max) max = p;
    }
    return min === null ? [] : Array.from({ length: max - min + 1 }, (_, i) => periodToLabel(min + i, granularity));
};

const ADDITIVE = ['clicks', 'conversions', 'converting_clicks', 'revenue', 'real_revenue', 'cost', 'profit', 'campaigns_active'];

// All cohorts together per calendar period. Rates are recomputed from the
// sums with the server's rules, never averaged. A campaign belongs to one
// cohort, so active campaigns add up too.
export const calendarTotals = (rows, granularity) => {
    const totals = {};
    for (const r of rows) {
        const label = shiftLabel(r.cohort_label, r.period_index, granularity);
        if (!label) continue;
        const sum = totals[label] || (totals[label] = Object.fromEntries(ADDITIVE.map(k => [k, 0])));
        for (const k of ADDITIVE) sum[k] += Number(r[k] ?? (k === 'converting_clicks' ? r.conversions : 0)) || 0;
    }
    const roi = (profit, cost) => (cost > 0 ? (profit / cost) * 100 : profit > 0 ? 100 : 0);
    for (const sum of Object.values(totals)) {
        sum.roi = roi(sum.profit, sum.cost);
        sum.real_roi = roi(sum.real_revenue - sum.cost, sum.cost);
        sum.cr = sum.clicks > 0 ? (sum.converting_clicks / sum.clicks) * 100 : 0;
    }
    return totals;
};
