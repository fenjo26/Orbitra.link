import React, { useState, useEffect, useRef, useCallback } from 'react';
import { createPortal } from 'react-dom';
import { Calendar, ChevronLeft, ChevronRight, Globe, Check } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { getTimezone, setTimezone as setSharedTimezone, profileTimezone } from '../utils/useTimezone';
import { TIMEZONE_GROUPS, TIMEZONE_VALUES } from '../utils/timezones';
import { useFirstDayOfWeek } from '../utils/weekStart';
import { formatTimezoneChip, formatDate, parseDate, getPresetDates, todayDate } from '../utils/dateRange';

// The open panel lives in a document.body portal, placed from the trigger's
// viewport rect. Inside the page it was at the mercy of its ancestors: every
// card with overflow-hidden cut it off at its own edge (Reports — the toolbar
// with the timezone and Apply ended up under the card's bottom as soon as the
// trigger sat one row lower), and on a phone an ancestor with a transform
// turned the "fixed" sheet into a block at the bottom of the page content,
// behind the table and out of reach.
const DESKTOP_QUERY = '(min-width: 640px)'; // Tailwind's sm: below it the panel is a bottom sheet
const PANEL_WIDTH = 540;       // px on desktop
const PANEL_GAP = 8;           // px between the trigger and the panel
const VIEWPORT_MARGIN = 12;    // px between the panel and the viewport edges
const PANEL_MIN_HEIGHT = 300;  // px — less than this and the calendar is not usable
const PANEL_NATURAL_HEIGHT = 480; // px, roughly the open panel's height with all its rows
const PANEL_Z_INDEX = 2100;    // the modal scale: above .modal-overlay (2000) and the Reports pane

const isDesktopViewport = () => typeof window !== 'undefined'
    && typeof window.matchMedia === 'function'
    && window.matchMedia(DESKTOP_QUERY).matches;

const DateRangePicker = ({
    dateFrom,
    dateTo,
    onChange,
    selectedTimezone,
    onTimezoneChange,
    className = '',
    align = 'auto',
    // Preset id that produced the initial dates, so a restored range
    // highlights the right chip instead of always "today". Optional: callers
    // that ignore preset persistence keep working unchanged.
    initialPreset
}) => {
    const { t } = useLanguage();
    const weekStart = useFirstDayOfWeek();
    const [isOpen, setIsOpen] = useState(false);
    const [activePreset, setActivePreset] = useState(initialPreset || 'today');

    // Calendar navigation state
    const [viewDate, setViewDate] = useState(() => {
        const initial = parseDate(dateTo || todayDate());
        return new Date(initial.getFullYear(), initial.getMonth(), 1);
    });

    // Temporary selection inside modal
    const [tempFrom, setTempFrom] = useState(dateFrom || todayDate());
    const [tempTo, setTempTo] = useState(dateTo || todayDate());
    const [hoverDate, setHoverDate] = useState(null);
    const [selectionStep, setSelectionStep] = useState(0); // 0 = ready for start, 1 = picking end

    // Draft selection: local until Apply, which is what commits it to the shared store.
    const [timezone, setTimezone] = useState(selectedTimezone || getTimezone());
    const containerRef = useRef(null);
    const triggerRef = useRef(null);
    const panelRef = useRef(null);

    // Where the open panel sits in the viewport: { sheet: true } below sm,
    // otherwise { left, width, top | bottom, maxHeight }. Re-measured on open,
    // resize and scroll; the portal renders once it is known.
    const [panelPos, setPanelPos] = useState(null);

    // Which edge of the trigger the panel hangs from: 'right' keeps the
    // historical right-0 (panel grows leftward), 'left' opens it rightward.
    // 'auto' measures the viewport on every open — the picker sits at either
    // end of a page toolbar, and a fixed side sends the 540px panel off-screen.
    const measurePanel = useCallback(() => {
        const trigger = triggerRef.current;
        if (!trigger) return;
        const rect = trigger.getBoundingClientRect();
        if (!isDesktopViewport()) {
            setPanelPos({ sheet: true });
            return;
        }
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const width = Math.min(PANEL_WIDTH, vw - VIEWPORT_MARGIN * 2);

        let side = align;
        if (side === 'auto') {
            const roomLeft = rect.right - VIEWPORT_MARGIN;
            const roomRight = vw - rect.left - VIEWPORT_MARGIN;
            side = roomLeft >= width ? 'right'
                : roomRight >= width ? 'left'
                    : (roomRight > roomLeft ? 'left' : 'right');
        }
        let left = side === 'left' ? rect.left : rect.right - width;
        left = Math.max(VIEWPORT_MARGIN, Math.min(left, vw - VIEWPORT_MARGIN - width));

        // Downwards, unless the trigger sits so low that more room is above.
        // The height is capped by the room there is, so the panel always ends
        // inside the viewport; the body scrolls and the toolbar stays pinned.
        const spaceBelow = vh - rect.bottom - PANEL_GAP - VIEWPORT_MARGIN;
        const spaceAbove = rect.top - PANEL_GAP - VIEWPORT_MARGIN;
        let placement;
        if (Math.max(spaceBelow, spaceAbove) < PANEL_MIN_HEIGHT) {
            // A window too short for a usable panel on either side of the
            // trigger: the panel takes the viewport and covers the trigger.
            placement = { top: VIEWPORT_MARGIN, bottom: undefined, maxHeight: vh - VIEWPORT_MARGIN * 2 };
        } else if (spaceBelow < PANEL_NATURAL_HEIGHT && spaceAbove > spaceBelow) {
            placement = {
                top: undefined,
                // Clamped: a trigger partly past the viewport edge keeps the panel in view.
                bottom: Math.max(VIEWPORT_MARGIN, vh - rect.top + PANEL_GAP),
                maxHeight: Math.max(PANEL_MIN_HEIGHT, Math.min(Math.round(vh * 0.85), spaceAbove)),
            };
        } else {
            placement = {
                top: Math.max(VIEWPORT_MARGIN, rect.bottom + PANEL_GAP),
                bottom: undefined,
                maxHeight: Math.max(PANEL_MIN_HEIGHT, Math.min(Math.round(vh * 0.85), spaceBelow)),
            };
        }
        setPanelPos({ sheet: false, left, width, ...placement });
    }, [align]);

    // Measured in the click itself, so the portal is placed in the very render
    // it mounts and never flashes at a viewport corner.
    const toggleOpen = () => {
        if (!isOpen) measurePanel();
        setIsOpen(!isOpen);
    };

    // Close on outside click / Escape; follow the trigger on resize and scroll.
    useEffect(() => {
        if (!isOpen) return;
        const onReflow = (e) => {
            // Scrolling inside the panel's own body moves nothing.
            if (panelRef.current && e?.target && panelRef.current.contains(e.target)) return;
            const rect = triggerRef.current?.getBoundingClientRect();
            // A panel anchored to a trigger that scrolled out of the viewport
            // would hang over unrelated content.
            if (rect && isDesktopViewport() && (rect.bottom <= 0 || rect.top >= window.innerHeight)) {
                setIsOpen(false);
                return;
            }
            measurePanel();
        };
        const onMouseDown = (e) => {
            if (containerRef.current?.contains(e.target) || panelRef.current?.contains(e.target)) return;
            setIsOpen(false);
        };
        const onKeyDown = (e) => {
            if (e.key === 'Escape') setIsOpen(false);
        };
        window.addEventListener('resize', onReflow, { passive: true });
        window.addEventListener('scroll', onReflow, { capture: true, passive: true });
        document.addEventListener('mousedown', onMouseDown);
        document.addEventListener('keydown', onKeyDown);
        return () => {
            window.removeEventListener('resize', onReflow);
            window.removeEventListener('scroll', onReflow, { capture: true });
            document.removeEventListener('mousedown', onMouseDown);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [isOpen, measurePanel]);

    // Sync when props change
    useEffect(() => {
        if (dateFrom) setTempFrom(dateFrom);
        if (dateTo) setTempTo(dateTo);
    }, [dateFrom, dateTo]);

    useEffect(() => {
        if (initialPreset) setActivePreset(initialPreset);
    }, [initialPreset]);

    const presets = [
        { id: 'today', label: t('dateRangePicker.today') },
        { id: 'yesterday', label: t('dateRangePicker.yesterday') },
        { id: 'thisWeek', label: t('dateRangePicker.thisWeek') },
        { id: 'last7Days', label: t('dateRangePicker.last7Days') },
        { id: 'thisMonth', label: t('dateRangePicker.thisMonth') },
        { id: 'last30Days', label: t('dateRangePicker.last30Days') },
        { id: 'previousMonth', label: t('dateRangePicker.previousMonth') },
        { id: 'custom', label: t('dateRangePicker.custom') },
    ];

    const handleSelectPreset = (pId, tz = timezone) => {
        setActivePreset(pId);
        if (pId !== 'custom') {
            const range = getPresetDates(pId, tz);
            if (range) {
                setTempFrom(range.from);
                setTempTo(range.to);
                const d = parseDate(range.to);
                if (d) setViewDate(new Date(d.getFullYear(), d.getMonth(), 1));
            }
        }
    };

    // "Today" is another date in another timezone: re-derive the active preset.
    const handleTimezoneSelect = (tz) => {
        setTimezone(tz);
        handleSelectPreset(activePreset, tz);
    };

    const handleDayClick = (dayStr) => {
        setActivePreset('custom');
        if (selectionStep === 0 || !tempFrom || (tempFrom && tempTo && tempFrom !== tempTo)) {
            // First click - set start date
            setTempFrom(dayStr);
            setTempTo(dayStr);
            setSelectionStep(1);
        } else {
            // Second click - set end date
            if (dayStr < tempFrom) {
                setTempTo(tempFrom);
                setTempFrom(dayStr);
            } else {
                setTempTo(dayStr);
            }
            setSelectionStep(0);
        }
    };

    const handleApply = () => {
        // The preset id rides along as an optional third argument: callers
        // that persist the range can store {preset, from, to} and re-derive
        // on mount instead of replaying frozen dates.
        // Commit the timezone through the shared store first, so every mounted
        // view moves together and onChange already reads the new one.
        setSharedTimezone(timezone);
        onChange(tempFrom, tempTo, activePreset);
        if (onTimezoneChange) {
            onTimezoneChange(timezone);
        }
        setIsOpen(false);
    };

    const handlePrevMonth = () => {
        setViewDate(new Date(viewDate.getFullYear(), viewDate.getMonth() - 1, 1));
    };

    const handleNextMonth = () => {
        setViewDate(new Date(viewDate.getFullYear(), viewDate.getMonth() + 1, 1));
    };

    // Calendar grid generation
    const year = viewDate.getFullYear();
    const month = viewDate.getMonth();
    // Leading filler cells before the 1st, counted from the profile's week start.
    const firstDayIndex = (new Date(year, month, 1).getDay() - weekStart + 7) % 7;
    const daysInMonth = new Date(year, month + 1, 0).getDate();
    const daysInPrevMonth = new Date(year, month, 0).getDate();

    const monthNames = [
        t('dateRangePicker.months.0', 'January'),
        t('dateRangePicker.months.1', 'February'),
        t('dateRangePicker.months.2', 'March'),
        t('dateRangePicker.months.3', 'April'),
        t('dateRangePicker.months.4', 'May'),
        t('dateRangePicker.months.5', 'June'),
        t('dateRangePicker.months.6', 'July'),
        t('dateRangePicker.months.7', 'August'),
        t('dateRangePicker.months.8', 'September'),
        t('dateRangePicker.months.9', 'October'),
        t('dateRangePicker.months.10', 'November'),
        t('dateRangePicker.months.11', 'December')
    ];

    const allWeekDayHeaders = [
        t('dateRangePicker.days.0', 'Su'),
        t('dateRangePicker.days.1', 'Mo'),
        t('dateRangePicker.days.2', 'Tu'),
        t('dateRangePicker.days.3', 'We'),
        t('dateRangePicker.days.4', 'Th'),
        t('dateRangePicker.days.5', 'Fr'),
        t('dateRangePicker.days.6', 'Sa')
    ];
    const weekDayHeaders = [...allWeekDayHeaders.slice(weekStart), ...allWeekDayHeaders.slice(0, weekStart)];

    const calendarCells = [];
    // Previous month filler
    for (let i = firstDayIndex - 1; i >= 0; i--) {
        const d = daysInPrevMonth - i;
        const prevMonth = month === 0 ? 11 : month - 1;
        const prevYear = month === 0 ? year - 1 : year;
        const str = formatDate(new Date(prevYear, prevMonth, d));
        calendarCells.push({ dayNumber: d, dateStr: str, isCurrentMonth: false });
    }
    // Current month days
    for (let d = 1; d <= daysInMonth; d++) {
        const str = formatDate(new Date(year, month, d));
        calendarCells.push({ dayNumber: d, dateStr: str, isCurrentMonth: true });
    }
    // Next month filler to complete 35 or 42 grid
    const totalCells = calendarCells.length <= 35 ? 35 : 42;
    const remaining = totalCells - calendarCells.length;
    for (let d = 1; d <= remaining; d++) {
        const nextMonth = month === 11 ? 0 : month + 1;
        const nextYear = month === 11 ? year + 1 : year;
        const str = formatDate(new Date(nextYear, nextMonth, d));
        calendarCells.push({ dayNumber: d, dateStr: str, isCurrentMonth: false });
    }

    // Format display range for trigger button. Raw dates by the operator's
    // preference — the day switching at midnight is what makes them current,
    // not a preset label.
    const formatDisplay = () => {
        if (!dateFrom && !dateTo) return t('dateRangePicker.today');
        if (dateFrom === dateTo) return dateFrom;
        return `${dateFrom} - ${dateTo}`;
    };

    return (
        <div className={`relative inline-block ${className}`} ref={containerRef}>
            {/* Trigger Button */}
            <button
                ref={triggerRef}
                type="button"
                onClick={toggleOpen}
                aria-haspopup="dialog"
                aria-expanded={isOpen}
                className="btn btn-secondary flex items-center gap-2 text-xs py-1.5 px-3 rounded-xl whitespace-nowrap"
                style={{
                    backgroundColor: 'var(--color-bg-card)',
                    border: '1px solid var(--color-border)',
                    color: 'var(--color-text-primary)'
                }}
            >
                <Calendar className="w-3.5 h-3.5" style={{ color: 'var(--color-primary)' }} />
                <span className="font-medium">{formatDisplay()}</span>
                <span className="text-xs px-1.5 py-0.5 rounded" style={{ backgroundColor: 'var(--color-bg-soft)', color: 'var(--color-text-muted)' }}>
                    {formatTimezoneChip(timezone)}
                </span>
                <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>▾</span>
            </button>

            {/* Dropdown Calendar Panel — rendered into document.body (top of file) */}
            {isOpen && panelPos && typeof document !== 'undefined' && createPortal(
                <>
                    {/* Below sm the sheet dims the page behind it and closes on a tap. */}
                    {panelPos.sheet && (
                        <div
                            className="fixed inset-0 animate-in fade-in duration-150"
                            style={{ zIndex: PANEL_Z_INDEX, backgroundColor: 'rgba(0, 0, 0, 0.45)', touchAction: 'none' }}
                        />
                    )}
                    <div
                        ref={panelRef}
                        role="dialog"
                        className={panelPos.sheet
                            ? 'fixed inset-x-0 bottom-0 rounded-t-2xl shadow-2xl p-4 flex flex-col gap-4 animate-in fade-in duration-150'
                            : 'fixed rounded-2xl shadow-2xl p-4 flex flex-col gap-4 animate-in fade-in zoom-in-95 duration-150'}
                        style={{
                            zIndex: PANEL_Z_INDEX + 1,
                            backgroundColor: 'var(--color-bg-card)',
                            border: '1px solid var(--color-border)',
                            color: 'var(--color-text-primary)',
                            ...(panelPos.sheet
                                ? {
                                    // dvh, not vh — iOS Safari's collapsing toolbar eats a vh footer.
                                    maxHeight: '85dvh',
                                    paddingBottom: 'calc(16px + env(safe-area-inset-bottom))'
                                }
                                : {
                                    left: panelPos.left,
                                    top: panelPos.top,
                                    bottom: panelPos.bottom,
                                    width: panelPos.width,
                                    maxHeight: panelPos.maxHeight
                                })
                        }}
                    >
                        {/* Presets + calendar: the part that scrolls when the panel is
                            taller than the room the viewport leaves it. The toolbar
                            below is pinned, so Apply and the timezone stay reachable. */}
                        <div className="flex flex-col sm:flex-row gap-4 min-h-0 overflow-y-auto overscroll-contain">
                            {/* Left Side: Presets Menu — horizontal chip strip on
                                phones, the 160px sidebar from sm up. */}
                            <div
                                className="flex sm:flex-col gap-1 w-full sm:w-[160px] sm:flex-shrink-0 overflow-x-auto sm:overflow-visible pb-1 sm:pb-0 border-b sm:border-b-0 sm:border-r"
                                style={{ borderColor: 'var(--color-border)' }}
                            >
                                <span className="hidden sm:block text-xs font-semibold uppercase px-2 mb-1" style={{ color: 'var(--color-text-muted)' }}>
                                    {t('reportCustomizer.presets')}
                                </span>
                                {presets.map((p) => {
                                    const isSelected = activePreset === p.id;
                                    return (
                                        <button
                                            key={p.id}
                                            type="button"
                                            onClick={() => handleSelectPreset(p.id)}
                                            className="touch-min-44 text-left text-xs px-2.5 py-1.5 rounded-lg transition-colors flex items-center justify-between whitespace-nowrap flex-shrink-0 sm:flex-shrink"
                                            style={{
                                                backgroundColor: isSelected ? 'var(--color-primary-light)' : 'transparent',
                                                color: isSelected ? 'var(--color-primary)' : 'var(--color-text-secondary)',
                                                fontWeight: isSelected ? 600 : 400
                                            }}
                                        >
                                            <span>{p.label}</span>
                                            {isSelected && <Check className="w-3.5 h-3.5" />}
                                        </button>
                                    );
                                })}
                            </div>

                            {/* Right Side: Interactive Calendar */}
                            <div className="flex-1 flex flex-col gap-3">
                                {/* Month Header Navigation */}
                                <div className="flex items-center justify-between">
                                    <button
                                        type="button"
                                        onClick={handlePrevMonth}
                                        className="p-1 rounded-lg hover:bg-black/5 dark:hover:bg-white/5 transition-colors"
                                        style={{ color: 'var(--color-text-secondary)' }}
                                    >
                                        <ChevronLeft className="w-4 h-4" />
                                    </button>
                                    <span className="text-sm font-bold" style={{ color: 'var(--color-text-primary)' }}>
                                        {monthNames[month]} {year}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={handleNextMonth}
                                        className="p-1 rounded-lg hover:bg-black/5 dark:hover:bg-white/5 transition-colors"
                                        style={{ color: 'var(--color-text-secondary)' }}
                                    >
                                        <ChevronRight className="w-4 h-4" />
                                    </button>
                                </div>

                                {/* Weekday headers */}
                                <div className="grid grid-cols-7 gap-1 text-center">
                                    {weekDayHeaders.map((dh, idx) => (
                                        <span key={idx} className="text-xs font-semibold" style={{ color: 'var(--color-text-muted)' }}>
                                            {dh}
                                        </span>
                                    ))}
                                </div>

                                {/* Calendar Days Grid */}
                                <div className="grid grid-cols-7 gap-1">
                                    {calendarCells.map((cell, idx) => {
                                        const isStart = cell.dateStr === tempFrom;
                                        const isEnd = cell.dateStr === tempTo;
                                        const effectiveEnd = selectionStep === 1 && hoverDate ? hoverDate : tempTo;
                                        const isInRange = tempFrom && effectiveEnd && (
                                            (cell.dateStr >= tempFrom && cell.dateStr <= effectiveEnd) ||
                                            (cell.dateStr >= effectiveEnd && cell.dateStr <= tempFrom)
                                        );

                                        let bg = 'transparent';
                                        let textColor = cell.isCurrentMonth ? 'var(--color-text-primary)' : 'var(--color-text-muted)';
                                        let borderRadius = '6px';

                                        if (isStart || isEnd) {
                                            bg = 'var(--color-primary)';
                                            textColor = 'var(--color-text-inverse)';
                                        } else if (isInRange) {
                                            bg = 'var(--color-primary-light)';
                                            textColor = 'var(--color-primary)';
                                        }

                                        return (
                                            <button
                                                key={idx}
                                                type="button"
                                                onClick={() => handleDayClick(cell.dateStr)}
                                                onMouseEnter={() => {
                                                    if (selectionStep === 1) setHoverDate(cell.dateStr);
                                                }}
                                                className="h-8 text-xs font-medium flex items-center justify-center transition-all"
                                                style={{
                                                    backgroundColor: bg,
                                                    color: textColor,
                                                    borderRadius,
                                                    opacity: cell.isCurrentMonth ? 1 : 0.4
                                                }}
                                            >
                                                {cell.dayNumber}
                                            </button>
                                        );
                                    })}
                                </div>

                                {/* Date Inputs summary */}
                                <div className="flex items-center gap-2 pt-2" style={{ borderTop: '1px solid var(--color-border)' }}>
                                    <input
                                        type="date"
                                        value={tempFrom}
                                        onChange={(e) => {
                                            setTempFrom(e.target.value);
                                            setActivePreset('custom');
                                        }}
                                        className="form-input text-xs py-1 px-2 flex-1 rounded-lg"
                                    />
                                    <span style={{ color: 'var(--color-text-muted)' }}>—</span>
                                    <input
                                        type="date"
                                        value={tempTo}
                                        onChange={(e) => {
                                            setTempTo(e.target.value);
                                            setActivePreset('custom');
                                        }}
                                        className="form-input text-xs py-1 px-2 flex-1 rounded-lg"
                                    />
                                </div>
                            </div>
                        </div>

                        {/* Bottom Toolbar: Timezone and Action Buttons */}
                        <div
                            className="flex items-center justify-between flex-wrap gap-2 pt-3 shrink-0"
                            style={{ borderTop: '1px solid var(--color-border)' }}
                        >
                            {/* Timezone picker */}
                            <div className="flex items-center gap-2">
                                <Globe className="w-3.5 h-3.5" style={{ color: 'var(--color-text-muted)' }} />
                                <select
                                    value={timezone}
                                    onChange={(e) => handleTimezoneSelect(e.target.value)}
                                    className="form-select text-xs py-1 px-2 rounded-lg"
                                    style={{ width: '200px' }}
                                >
                                    {/* Same full list as the profile, with the profile zone on top:
                                        the old 14-zone list had no Athens, so a profile zone
                                        outside it showed up here as "UTC". */}
                                    {(() => {
                                        const mine = profileTimezone();
                                        const zoneLabel = (v) => TIMEZONE_GROUPS.flatMap(g => g.zones).find(z => z.value === v)?.label || v;
                                        return (
                                            <>
                                                {mine && (
                                                    <optgroup label={t('dateRangePicker.myTimezone')}>
                                                        <option value={mine}>{zoneLabel(mine)}</option>
                                                    </optgroup>
                                                )}
                                                {timezone && timezone !== mine && !TIMEZONE_VALUES.has(timezone) && (
                                                    <option value={timezone}>{timezone}</option>
                                                )}
                                                {TIMEZONE_GROUPS.map(g => (
                                                    <optgroup key={g.region} label={g.region}>
                                                        {g.zones.filter(z => z.value !== mine).map(z => (
                                                            <option key={z.value} value={z.value}>{z.label}</option>
                                                        ))}
                                                    </optgroup>
                                                ))}
                                            </>
                                        );
                                    })()}
                                </select>
                            </div>

                            {/* Buttons */}
                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => setIsOpen(false)}
                                    className="btn btn-ghost text-xs py-1.5 px-3 rounded-xl"
                                >
                                    {t('dateRangePicker.cancel')}
                                </button>
                                <button
                                    type="button"
                                    onClick={handleApply}
                                    className="btn btn-primary text-xs py-1.5 px-4 rounded-xl font-medium"
                                >
                                    {t('dateRangePicker.apply')}
                                </button>
                            </div>
                        </div>
                    </div>
                </>,
                document.body
            )}
        </div>
    );
};

export default DateRangePicker;
