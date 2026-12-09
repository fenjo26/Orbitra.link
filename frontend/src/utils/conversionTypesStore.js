import { useEffect, useState } from 'react';
import axios from 'axios';
import { resolveConversionColor, STATUS_COLUMN_STATUSES } from './conversionColors.js';

// conversion_types (Settings → Conversion Types), loaded once per page for
// every table cell that colours a status count. Each cell asking for itself
// would be one request per row.

let typesCache = null;
let typesPromise = null;
const listeners = new Set();

const loadTypes = () => {
    if (typesCache) return Promise.resolve(typesCache);
    if (!typesPromise) {
        typesPromise = axios.get('/api.php?action=conversion_types')
            .then((res) => {
                typesCache = res?.data?.status === 'success' ? (res.data.data || []) : [];
                listeners.forEach((fn) => fn(typesCache));
                return typesCache;
            })
            .catch(() => {
                // Built-in palette until the next attempt.
                typesPromise = null;
                return [];
            });
    }
    return typesPromise;
};

// A colour edited in Settings → Conversion Types applies without a reload.
export const invalidateConversionTypes = () => {
    typesCache = null;
    typesPromise = null;
    loadTypes();
};

export const useConversionTypes = () => {
    const [types, setTypes] = useState(typesCache || []);
    useEffect(() => {
        listeners.add(setTypes);
        loadTypes().then(setTypes);
        return () => { listeners.delete(setTypes); };
    }, []);
    return types;
};

// Columns whose counts wear a colour the user can pick from the header dot:
// the conversion statuses, plus Conversions itself (theme green by default).
export const COLOR_COLUMN_KEYS = { ...STATUS_COLUMN_STATUSES, conversions: 'conversions' };

export const isStatusCountMetric = (metricId) => Boolean(COLOR_COLUMN_KEYS[metricId]);

// Conversions has no conversion type: its default is the theme's success
// colour, read live so a theme switch carries it.
const themeSuccessHex = () => {
    try {
        const rgb = parseCssColor(getComputedStyle(document.documentElement).getPropertyValue('--color-success'));
        return rgb ? toHex(rgb) : '#10b981';
    } catch {
        return '#10b981';
    }
};

// Change-log categories (utils/campaignChanges.js): their default marker
// colours live here so the personal-colour resolver below can fall back to
// them for the 'cat:<category>' keys without a circular import.
export const CHANGE_CATEGORY_COLORS = {
    bid: '#f97316',
    creative: '#8b5cf6',
    landing: '#06b6d4',
    offer: '#10b981',
    stream: '#3b82f6',
    budget: '#eab308',
    geo: '#14b8a6',
    targeting: '#ec4899',
    external: '#ef4444',
    other: '#6b7280',
    auto: '#9ca3af',
};

// --- personal status colours ----------------------------------------------
//
// A user's own colour for a status column (picked from the dot in the column
// header), kept in this browser. It wins over the conversion type's colour in
// the tables only: Settings → Conversion Types stays the shared, admin-owned
// default, and a user who wants approves yellow does not repaint them for the
// whole team — nor has to be an admin to do it.

const PERSONAL_KEY = 'orbitra_status_colors';
const personalListeners = new Set();

const readPersonal = () => {
    try {
        const raw = JSON.parse(localStorage.getItem(PERSONAL_KEY) || '{}');
        const out = {};
        Object.entries(raw && typeof raw === 'object' ? raw : {}).forEach(([k, v]) => {
            if (/^#[0-9a-fA-F]{6}$/.test(String(v))) out[k] = String(v);
        });
        return out;
    } catch {
        return {};
    }
};

let personalCache = null;
const getPersonal = () => {
    if (!personalCache) personalCache = readPersonal();
    return personalCache;
};

export const setPersonalStatusColor = (status, color) => {
    const next = { ...getPersonal() };
    if (color && /^#[0-9a-fA-F]{6}$/.test(color)) next[status] = color;
    else delete next[status];
    personalCache = next;
    try { localStorage.setItem(PERSONAL_KEY, JSON.stringify(next)); } catch { /* storage unavailable */ }
    personalListeners.forEach((fn) => fn(next));
};

const usePersonalColors = () => {
    const [colors, setColors] = useState(getPersonal);
    useEffect(() => {
        personalListeners.add(setColors);
        // Another tab changed them.
        const onStorage = (e) => {
            if (e.key === PERSONAL_KEY) {
                personalCache = readPersonal();
                setColors(personalCache);
            }
        };
        window.addEventListener('storage', onStorage);
        return () => {
            personalListeners.delete(setColors);
            window.removeEventListener('storage', onStorage);
        };
    }, []);
    return colors;
};

/**
 * (status) => { color, personal, base } for the tables: the user's own colour
 * if they picked one, else the conversion type's, else the built-in palette.
 */
export const useStatusColorResolver = () => {
    const types = useConversionTypes();
    const personal = usePersonalColors();
    return (status) => {
        const base = status === 'conversions'
            ? themeSuccessHex()
            : String(status).startsWith('cat:')
                ? (CHANGE_CATEGORY_COLORS[String(status).slice(4)] || CHANGE_CATEGORY_COLORS.other)
                : resolveConversionColor(status, types);
        return { color: personal[status] || base, personal: Boolean(personal[status]), base };
    };
};

// --- legibility on the current theme --------------------------------------
//
// The palette is fixed hex while the panel has light and dark themes: yellow
// that glows on the dark card all but disappears on a white one. Text gets
// nudged toward black (light card) or white (dark card) until it reaches 3:1
// against the card; the dot in the header keeps the exact colour picked.

const hexToRgb = (hex) => {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim());
    if (!m) return null;
    const n = parseInt(m[1], 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
};
const parseCssColor = (value) => {
    const v = String(value || '').trim();
    const hex = hexToRgb(v);
    if (hex) return hex;
    const short = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/i.exec(v);
    if (short) return [short[1], short[2], short[3]].map((c) => parseInt(c + c, 16));
    const rgb = /rgba?\(\s*([\d.]+)[ ,]+([\d.]+)[ ,]+([\d.]+)/i.exec(v);
    if (rgb) return [Number(rgb[1]), Number(rgb[2]), Number(rgb[3])];
    return null;
};
const luminance = ([r, g, b]) => {
    const f = (c) => {
        const s = c / 255;
        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    };
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
};
const contrast = (a, b) => {
    const [l1, l2] = [luminance(a), luminance(b)].sort((x, y) => y - x);
    return (l1 + 0.05) / (l2 + 0.05);
};
const toHex = (rgb) => '#' + rgb.map((c) => Math.round(c).toString(16).padStart(2, '0')).join('');

const readCardBg = () => {
    try {
        return parseCssColor(getComputedStyle(document.documentElement).getPropertyValue('--color-bg-card'));
    } catch {
        return null;
    }
};

/** The card background of the active theme; follows theme switches. */
export const useCardBg = () => {
    const [bg, setBg] = useState(readCardBg);
    useEffect(() => {
        const update = () => setBg(readCardBg());
        const obs = new MutationObserver(update);
        obs.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme', 'data-mode', 'style', 'class'] });
        update();
        return () => obs.disconnect();
    }, []);
    return bg;
};

export const MIN_TEXT_CONTRAST = 3;

/** `hex`, darkened or lightened just enough to read on `bg` (an [r,g,b]). */
export const readableOn = (hex, bg) => {
    const fg = hexToRgb(hex);
    if (!fg || !bg || contrast(fg, bg) >= MIN_TEXT_CONTRAST) return hex;
    const target = luminance(bg) > 0.4 ? [0, 0, 0] : [255, 255, 255];
    for (let t = 0.05; t <= 1.0001; t += 0.05) {
        const mixed = fg.map((c, i) => c + (target[i] - c) * t);
        if (contrast(mixed, bg) >= MIN_TEXT_CONTRAST) return toHex(mixed);
    }
    return toHex(target);
};
