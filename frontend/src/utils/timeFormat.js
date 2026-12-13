import { useEffect, useState } from 'react';

// Clock format from the user's profile: '24h' (default) or '12h' (AM/PM).
// It rides on the stored user (login response, refreshed on profile save) the
// same way first_day_of_week does. Read on every call would JSON.parse the
// stored user once per table cell, so the value is cached and dropped on
// 'userUpdated' (profile save) and cross-tab storage changes.
let cached = null;

const readTimeFormat = () => {
    try {
        const user = JSON.parse(localStorage.getItem('orbitra_user') || 'null');
        return user?.time_format === '12h' ? '12h' : '24h';
    } catch {
        return '24h';
    }
};

export const getTimeFormat = () => {
    if (cached === null) cached = readTimeFormat();
    return cached;
};

export const is12h = () => getTimeFormat() === '12h';

if (typeof window !== 'undefined') {
    window.addEventListener('userUpdated', () => { cached = null; });
    window.addEventListener('storage', (e) => { if (e.key === 'orbitra_user') cached = null; });
}

/** Re-renders the caller when the profile's clock format changes. */
export function useTimeFormat() {
    const [value, setValue] = useState(getTimeFormat);
    useEffect(() => {
        const sync = () => { cached = null; setValue(getTimeFormat()); };
        const onStorage = (e) => { if (e.key === 'orbitra_user') sync(); };
        window.addEventListener('userUpdated', sync);
        window.addEventListener('storage', onStorage);
        return () => {
            window.removeEventListener('userUpdated', sync);
            window.removeEventListener('storage', onStorage);
        };
    }, []);
    return value;
}

const to12 = (h) => {
    const hour = Number(h);
    return { h: hour % 12 === 0 ? 12 : hour % 12, suffix: hour < 12 ? 'AM' : 'PM' };
};

// The first HH:MM[:SS] that starts the string or follows a space / 'T'.
const TIME_RE = /(^|[\sT])([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?(?![\d:])/;

/**
 * Server timestamps ('2026-12-13 14:05:09', '2026-12-13 14:00', '14:05')
 * with the clock in the profile's format. 24h returns the value untouched;
 * anything without a time in it is returned as is.
 */
export const formatDateTime = (value) => {
    if (value === null || value === undefined || value === '') return value;
    const s = String(value);
    if (!is12h()) return s;
    return s.replace(TIME_RE, (_, lead, hh, mm, ss = '') => {
        const { h, suffix } = to12(hh);
        return `${lead === 'T' ? ' ' : lead}${h}:${mm}${ss} ${suffix}`;
    });
};

/** Short hour label for chart axes: '14:00' -> '2 PM' in 12h, untouched in 24h. */
export const formatHourLabel = (hhmm) => {
    if (!is12h() || typeof hhmm !== 'string') return hhmm;
    const m = hhmm.match(/^([01]\d|2[0-3]):([0-5]\d)$/);
    if (!m) return formatDateTime(hhmm);
    const { h, suffix } = to12(m[1]);
    return m[2] === '00' ? `${h} ${suffix}` : `${h}:${m[2]} ${suffix}`;
};

/** Extra Intl options so toLocaleString / toLocaleTimeString follow the profile. */
export const hourCycleOptions = () => ({ hour12: is12h() });
