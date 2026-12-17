import React from 'react';
import { useLanguage } from '../contexts/LanguageContext';

// "Direction" of a click, Keitaro-style: the URL the visitor was really sent to
// (offer + the network's sub1 + resolved macros) or what a non-offer stream did
// with them (404, text, safe page…). `destination` comes from the API
// (core/ClickDestination.php); `fallbackUrl` is the raw offer URL older API
// responses carried.
//
// Not every place has a URL — an offer whose page the tracker itself serves
// (an uploaded archive, a LeadForge page), an offer or landing deleted after
// the click, a click that recorded only its stream — and every such row used
// to render "-": an empty cell exactly where the reader looks for where the
// visitor went. The API now sends the NAME of the place with its kind, and
// these rows say where the visitor went instead of a dash.
//
// Two layouts. One line (the traffic log, the campaign click log): the URL, or
// a short line that the "Destination" column next to it cannot say — the page
// was shown by the tracker, the offer has no URL, the click went through
// stream X; the name is in the tooltip. Roomy — `stacked` (the dashboard's
// compact table, which has no column of its own for the name) or `wrap` (the
// click card, long URLs break instead of truncating): the name on its own line
// above the URL or the note.
const ACTION_KEYS = {
    not_found: ['logs.dirNotFound', '404 Not Found'],
    forbidden: ['logs.dirForbidden', '403 Forbidden'],
    server_error: ['logs.dirServerError', '500 Server Error'],
    unavailable: ['logs.dirUnavailable', '503 Unavailable'],
    show_text: ['logs.dirShowText', 'Text shown'],
    show_html: ['logs.dirShowHtml', 'HTML shown'],
    do_nothing: ['logs.dirDoNothing', 'Empty response'],
    to_campaign: ['logs.dirToCampaign', 'To campaign #{id}'],
};

// Kinds whose place can be opened by a URL.
const URL_KINDS = ['offer', 'direct_url', 'landing'];
// Kinds whose place is a catalog entity: it has — or had — a name and an id.
const CATALOG_KINDS = ['offer', 'landing'];

const ClickDirection = ({ destination, fallbackUrl = '', wrap = false, stacked = false }) => {
    const { t } = useLanguage();
    const d = destination || {};
    const muted = { color: 'var(--color-text-muted)' };
    const name = String(d.name || '').trim();
    const url = String(d.url || '').trim();
    const line = wrap ? 'block break-all' : 'block truncate';
    const noteLine = `text-[11px] block ${wrap ? 'break-all' : 'truncate'}`;
    const isHttp = /^https?:\/\//i.test(url);
    const link = `text-[var(--color-primary)] hover:underline ${line}`;
    // A short line: inline where there is room for it ("Direction: Safe page"
    // in the campaign click log), cut with an ellipsis where there is not (a
    // narrowed table cell).
    const short = 'inline-block max-w-full truncate';

    if (URL_KINDS.includes(d.kind) && url) {
        const title = [url, name, d.kind === 'landing' ? '' : t('logs.dirReconstructed')].filter(Boolean).join('\n');
        const place = (text) => (isHttp
            ? <a href={url} target="_blank" rel="noreferrer" title={title} className={link}>{text}</a>
            : <span className={line} title={title}>{text}</span>);
        if (stacked && name) {
            return (
                <span title={title}>
                    {place(name)}
                    <span className={noteLine} style={muted}>{url}</span>
                </span>
            );
        }
        return place(url);
    }

    if (CATALOG_KINDS.includes(d.kind)) {
        const isOffer = d.kind === 'offer';
        const heading = d.missing
            ? (isOffer ? t('logs.dirOfferDeleted', { id: d.id }) : t('logs.dirLandingDeleted', { id: d.id }))
            : (name || `${isOffer ? t('clickDetails.fields.offer') : t('clickDetails.fields.landing')} #${d.id}`);
        // Why there is no URL: the tracker shows the page itself (an uploaded
        // offer, a local or action landing) — or the offer simply has none, and
        // the visitor had nowhere to go.
        const why = d.missing ? '' : (d.local || !isOffer ? t('logs.dirOnTracker') : t('logs.dirOfferNoUrl'));
        const title = why ? `${heading}\n${why}` : heading;
        if (!why || !(stacked || wrap)) {
            return <span className={short} title={title} style={muted}>{why || heading}</span>;
        }
        return (
            <span title={title}>
                <span className={line}>{heading}</span>
                <span className={noteLine} style={muted}>{why}</span>
            </span>
        );
    }

    if (d.kind === 'action') {
        const [key, fallback] = ACTION_KEYS[d.action] || ACTION_KEYS.do_nothing;
        const label = t(key, fallback).replace('{id}', d.payload || '?');
        return <span className="whitespace-nowrap" style={muted}>{label}</span>;
    }
    if (d.kind === 'safe_page') {
        // The white page's own landing / offer, when the row names one.
        return (
            <span title={name || undefined}>
                <span className="whitespace-nowrap" style={muted}>{t('logs.dirSafePage')}</span>
                {stacked && name && <span className={noteLine} style={muted}>{name}</span>}
            </span>
        );
    }
    if (d.kind === 'stream') {
        // Nothing was recorded beyond the stream that took the click.
        const label = d.missing
            ? `${t('dimensions.deletedStream')} #${d.id}`
            : (name ? t('logs.dirStream', { name }) : t('dimensions.unnamedStream'));
        return <span className={short} style={muted} title={d.missing ? undefined : t('logs.dirStreamHint')}>{label}</span>;
    }
    if (fallbackUrl) {
        return (
            <a href={fallbackUrl} target="_blank" rel="noreferrer" title={fallbackUrl}
                className={`text-[var(--color-primary)] hover:underline ${wrap ? 'break-all' : 'block truncate'}`}>
                {fallbackUrl}
            </a>
        );
    }
    // The tracker sent this click nowhere: a pixel impression on an outside
    // site, a campaign whose streams all declined the visitor.
    return <span className={short} style={muted}>{t('logs.dirNoRedirect')}</span>;
};

export default ClickDirection;
