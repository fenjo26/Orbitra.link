// Single source of truth for a PWA landing's public address — the URL an
// operator pastes into an ad campaign.
//
// With a bound domain the link IS the domain root (https://<domain>/): the
// binding serves the app from "/" (install sheet, root-scoped service worker,
// organic click), and that is what the editor's hint promises. It mirrors
// orbitraPwaPublicUrl() in api.php — keep the two in step. Without a binding
// the link falls back to the panel origin — the *server* address, fine for a
// look, not for traffic.
//
// The editor footer, its copy button and the Landings row menu all build the
// link here, or the copied URL and the one the operator clicks drift apart.
export function pwaLandingUrl(slug, id, domainName) {
    const tail = slug ? encodeURIComponent(slug) : (id ? String(id) : '');
    if (!tail) return '';
    if (domainName) {
        return `https://${domainName}/`;
    }
    const origin = typeof window !== 'undefined' ? window.location.origin : '';
    return `${origin}/lander/${tail}/`;
}

// The look-see address — what "Open preview" means. It is deliberately NOT
// the campaign link above: a freshly bound domain may have no SSL yet or its
// DNS may still point elsewhere, and the operator clicking preview would land
// on an error page instead of their app. The panel itself serves the generated
// statics at /lander/<slug>/ unconditionally, so the preview always works.
// The _preview stamp busts a cached index.html so the preview shows the
// latest render, not whatever the browser kept from the last look.
export function pwaPreviewUrl(slug, id) {
    const tail = slug ? encodeURIComponent(slug) : (id ? String(id) : '');
    if (!tail) return '';
    return `/lander/${tail}/?_preview=${Date.now()}`;
}

