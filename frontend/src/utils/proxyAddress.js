// The proxy formats the tracker accepts, read the same way as
// core/pixel_proxy.php does on the server.

const PROTOCOLS = ['http', 'https', 'socks5', 'socks5h', 'socks4'];

const decode = (s) => {
    try { return decodeURIComponent(s); } catch { return s; }
};

/** {protocol, host, port, user, pass}, or null when the text is not one proxy address. */
export function parseProxyAddress(text) {
    let rest = String(text || '').trim();
    if (!rest || /\s/.test(rest)) return null;
    let protocol = 'http';
    const scheme = rest.match(/^([a-z][a-z0-9+.-]*):\/\//i);
    if (scheme) {
        protocol = scheme[1].toLowerCase();
        rest = rest.slice(scheme[0].length);
    }
    if (!PROTOCOLS.includes(protocol)) return null;
    rest = rest.replace(/\/+$/, '');
    let user = '';
    let pass = '';
    // The last @: provider passwords contain unencoded ones.
    const at = rest.lastIndexOf('@');
    if (at >= 0) {
        const auth = rest.slice(0, at);
        const colon = auth.indexOf(':');
        user = colon < 0 ? auth : auth.slice(0, colon);
        pass = colon < 0 ? '' : auth.slice(colon + 1);
        if (!user) return null;
        rest = rest.slice(at + 1);
    } else {
        const exported = rest.match(/^([A-Za-z0-9.-]+:\d{1,5}):([^:]+):(.+)$/);
        if (exported) [, rest, user, pass] = exported;
    }
    const address = rest.match(/^([A-Za-z0-9._-]+|\[[0-9A-Fa-f:.]+\]):(\d{1,5})$/);
    if (!address || Number(address[2]) < 1 || Number(address[2]) > 65535) return null;
    return { protocol, host: address[1], port: String(Number(address[2])), user: decode(user), pass: decode(pass) };
}

/** The one form that is stored: scheme://user:pass@host:port. */
export function buildProxyAddress({ protocol, host, port, user, pass }) {
    if (!host) return '';
    const auth = user || pass ? `${encodeURIComponent(user || '')}:${encodeURIComponent(pass || '')}@` : '';
    return `${protocol || 'http'}://${auth}${host}${port ? `:${port}` : ''}`;
}
