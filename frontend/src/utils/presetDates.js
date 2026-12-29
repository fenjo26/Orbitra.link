// Calendar-day helpers without React, so tests can load them directly.
import { nowInTimezone } from './periodCompare.js';

export const formatDate = (d) => {
    if (!d) return '';
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

export const parseDate = (str) => {
    if (!str) return null;
    const parts = str.split('-');
    if (parts.length !== 3) return null;
    return new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
};

/**
 * Dates of a preset as seen in `timezone`: at 21:32 UTC on Dec 29 "today" is
 * already Dec 30 in Bangkok, whatever the browser's own clock says.
 * weekStart: 0 = Sunday, 1 = Monday.
 */
export const presetDatesIn = (presetKey, timezone, weekStart = 1, now = new Date()) => {
    const today = parseDate(nowInTimezone(timezone, now).date);

    switch (presetKey) {
        case 'today':
            return { from: formatDate(today), to: formatDate(today) };
        case 'yesterday': {
            const y = new Date(today);
            y.setDate(y.getDate() - 1);
            return { from: formatDate(y), to: formatDate(y) };
        }
        case 'thisWeek': {
            const startOffset = -((today.getDay() - weekStart + 7) % 7);
            const startOfWeek = new Date(today);
            startOfWeek.setDate(today.getDate() + startOffset);
            return { from: formatDate(startOfWeek), to: formatDate(today) };
        }
        case 'last7Days': {
            const start = new Date(today);
            start.setDate(today.getDate() - 6);
            return { from: formatDate(start), to: formatDate(today) };
        }
        case 'thisMonth': {
            const startOfMonth = new Date(today.getFullYear(), today.getMonth(), 1);
            return { from: formatDate(startOfMonth), to: formatDate(today) };
        }
        case 'last30Days': {
            const start = new Date(today);
            start.setDate(today.getDate() - 29);
            return { from: formatDate(start), to: formatDate(today) };
        }
        case 'previousMonth': {
            const startOfPrevMonth = new Date(today.getFullYear(), today.getMonth() - 1, 1);
            const endOfPrevMonth = new Date(today.getFullYear(), today.getMonth(), 0);
            return { from: formatDate(startOfPrevMonth), to: formatDate(endOfPrevMonth) };
        }
        default:
            return null;
    }
};
