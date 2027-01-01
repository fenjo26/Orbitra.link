import React, { useState, useEffect } from 'react';
import { useLanguage } from '../../contexts/LanguageContext';
import { buildProxyAddress, parseProxyAddress } from '../../utils/proxyAddress';

/**
 * Dual-mode proxy entry. Vendors hand out proxies either as a ready URL
 * (http://user:pass@host:port) or as columns / ip:port:user:pass — so the
 * component keeps one canonical URL string in the form state (what the
 * engines' parse_url()-based applyProxy expects) and lets the operator work
 * in whichever shape they received. The string is rewritten to that form on
 * paste or when the field is left, never under the cursor while typing; a line
 * below says how it was understood.
 */
export const ProxyInput = ({ value, onChange, label }) => {
    const { t } = useLanguage();
    const [mode, setMode] = useState('string'); // 'string' | 'blocks'
    const [parts, setParts] = useState({ protocol: 'http', host: '', port: '', user: '', pass: '' });
    const [typing, setTyping] = useState(false);

    // Parse the string into the separate fields (best effort — a half-typed
    // address simply leaves them as they were).
    useEffect(() => {
        if (!value) {
            setParts(prev => (prev.host === '' && prev.port === '' ? prev : { protocol: prev.protocol, host: '', port: '', user: '', pass: '' }));
            return;
        }
        const parsed = parseProxyAddress(value);
        if (parsed) setParts(parsed);
    }, [value]);

    const handlePartChange = (key, val) => {
        const next = { ...parts, [key]: val };
        setParts(next);
        onChange(buildProxyAddress(next));
    };

    const canonical = (str) => {
        const parsed = parseProxyAddress(str);
        return parsed ? buildProxyAddress(parsed) : str.trim();
    };

    const parsedValue = parseProxyAddress(value);

    return (
        <div className="space-y-2" onFocus={() => setTyping(true)} onBlur={() => setTyping(false)}>
            <div className="flex justify-between items-center gap-2">
                {label !== undefined && <label className="form-label mb-0">{label}</label>}
                <div className="flex p-0.5 rounded-lg border text-[11px]" style={{ backgroundColor: 'var(--color-bg-soft)', borderColor: 'var(--color-border)' }}>
                    <button
                        type="button"
                        onClick={() => setMode('string')}
                        className="px-2 py-0.5 rounded-md font-medium transition"
                        style={mode === 'string'
                            ? { backgroundColor: 'var(--color-primary)', color: 'var(--color-text-inverse)' }
                            : { color: 'var(--color-text-muted)' }}
                    >
                        {t('proxy.singleString', 'Single string')}
                    </button>
                    <button
                        type="button"
                        onClick={() => setMode('blocks')}
                        className="px-2 py-0.5 rounded-md font-medium transition"
                        style={mode === 'blocks'
                            ? { backgroundColor: 'var(--color-primary)', color: 'var(--color-text-inverse)' }
                            : { color: 'var(--color-text-muted)' }}
                    >
                        {t('proxy.separateFields', 'Separate fields')}
                    </button>
                </div>
            </div>

            {mode === 'string' ? (
                <div>
                    <input
                        type="text"
                        value={value || ''}
                        onChange={(e) => onChange(e.nativeEvent.inputType === 'insertFromPaste' ? canonical(e.target.value) : e.target.value)}
                        onBlur={(e) => { if (canonical(e.target.value) !== (value || '')) onChange(canonical(e.target.value)); }}
                        className="form-input font-mono text-xs"
                        placeholder="1.2.3.4:8080:user:pass"
                        spellCheck="false"
                    />
                    <p className="text-[11px] mt-1" style={{ color: 'var(--color-text-muted)' }}>
                        {t('proxy.hint')}
                    </p>
                </div>
            ) : (
                <div className="grid grid-cols-12 gap-2">
                    <div className="col-span-3 sm:col-span-2">
                        <select
                            value={parts.protocol}
                            onChange={(e) => handlePartChange('protocol', e.target.value)}
                            className="form-select text-xs"
                            aria-label="Protocol"
                        >
                            <option value="http">HTTP</option>
                            <option value="https">HTTPS</option>
                            <option value="socks5">SOCKS5</option>
                            {!['http', 'https', 'socks5'].includes(parts.protocol) && (
                                <option value={parts.protocol}>{parts.protocol.toUpperCase()}</option>
                            )}
                        </select>
                    </div>
                    <div className="col-span-9 sm:col-span-4">
                        <input
                            type="text"
                            placeholder={t('proxy.host', 'Host / IP')}
                            value={parts.host}
                            onChange={(e) => handlePartChange('host', e.target.value)}
                            className="form-input text-xs font-mono"
                            spellCheck="false"
                        />
                    </div>
                    <div className="col-span-4 sm:col-span-2">
                        <input
                            type="text"
                            placeholder={t('proxy.port', 'Port')}
                            value={parts.port}
                            onChange={(e) => handlePartChange('port', e.target.value.replace(/[^0-9]/g, ''))}
                            className="form-input text-xs font-mono"
                            inputMode="numeric"
                        />
                    </div>
                    <div className="col-span-4 sm:col-span-2">
                        <input
                            type="text"
                            placeholder={t('proxy.username', 'User')}
                            value={parts.user}
                            onChange={(e) => handlePartChange('user', e.target.value)}
                            className="form-input text-xs font-mono"
                            spellCheck="false"
                            autoComplete="off"
                        />
                    </div>
                    <div className="col-span-4 sm:col-span-2">
                        <input
                            type="password"
                            placeholder={t('proxy.password', 'Pass')}
                            value={parts.pass}
                            onChange={(e) => handlePartChange('pass', e.target.value)}
                            className="form-input text-xs font-mono"
                            autoComplete="new-password"
                        />
                    </div>
                </div>
            )}

            {value && parsedValue && (
                <p className="text-[11px]" style={{ color: 'var(--color-success, #10b981)', wordBreak: 'break-all' }}>
                    ✓ {parsedValue.protocol.toUpperCase()} · {parsedValue.host}:{parsedValue.port} · {parsedValue.user
                        ? `${t('proxy.username')}: ${parsedValue.user}`
                        : t('proxy.noLogin')}
                </p>
            )}
            {value && !parsedValue && !typing && (
                <p className="text-[11px]" role="alert" style={{ color: 'var(--color-danger, #ef4444)' }}>{t('proxy.invalid')}</p>
            )}
        </div>
    );
};

export default ProxyInput;
