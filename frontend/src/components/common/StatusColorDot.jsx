import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Check, RotateCcw } from 'lucide-react';
import { useLanguage } from '../../contexts/LanguageContext';
import { CONVERSION_COLOR_SWATCHES } from '../../utils/conversionColors';
import { setPersonalStatusColor, useCardBg, useStatusColorResolver } from '../../utils/conversionTypesStore';

// The colour dot in a status column's header (Sales, Leads, …). A click opens
// a palette right there in the table: the user's own colour for that status,
// applied to the dot and to every count in the column, in every table. It is
// personal (this browser) — Settings → Conversion Types stays the shared
// default. Its own button beside the sort button, never inside it: a click on
// the dot must not re-sort the table.
const StatusColorDot = ({ status, label }) => {
    const { t } = useLanguage();
    const resolve = useStatusColorResolver();
    // Re-render on a theme switch: Conversions' default is the theme's green.
    useCardBg();
    const { color, personal, base } = resolve(status);
    const [anchor, setAnchor] = useState(null);
    const popRef = useRef(null);

    useEffect(() => {
        if (!anchor) return undefined;
        const onDown = (e) => {
            if (popRef.current && !popRef.current.contains(e.target)) setAnchor(null);
        };
        const onKey = (e) => { if (e.key === 'Escape') setAnchor(null); };
        const onScroll = () => setAnchor(null);
        document.addEventListener('mousedown', onDown);
        document.addEventListener('keydown', onKey);
        window.addEventListener('scroll', onScroll, true);
        return () => {
            document.removeEventListener('mousedown', onDown);
            document.removeEventListener('keydown', onKey);
            window.removeEventListener('scroll', onScroll, true);
        };
    }, [anchor]);

    const open = (e) => {
        e.preventDefault();
        e.stopPropagation();
        if (anchor) { setAnchor(null); return; }
        const r = e.currentTarget.getBoundingClientRect();
        const width = 196;
        setAnchor({
            left: Math.max(8, Math.min(r.left - width / 2, window.innerWidth - width - 8)),
            top: r.bottom + 6,
        });
    };

    const pick = (value) => {
        setPersonalStatusColor(status, value);
        setAnchor(null);
    };

    const title = t('statusColors.pick', 'Column colour: click to change');

    return (
        <>
            <button
                type="button"
                onClick={open}
                onMouseDown={(e) => e.stopPropagation()}
                draggable={false}
                title={`${label ? label + ' — ' : ''}${title}`}
                aria-label={title}
                className="status-color-dot inline-flex items-center justify-center flex-shrink-0 rounded-full"
                style={{ width: '13px', height: '13px', margin: '0 -3px', cursor: 'pointer' }}
            >
                <span style={{ width: '7px', height: '7px', borderRadius: '50%', backgroundColor: color, display: 'block' }} />
            </button>
            {anchor && createPortal(
                <div
                    ref={popRef}
                    role="dialog"
                    className="card"
                    style={{
                        position: 'fixed',
                        left: anchor.left,
                        top: anchor.top,
                        width: 196,
                        zIndex: 1000,
                        padding: 10,
                        boxShadow: '0 10px 30px rgba(0,0,0,0.25)',
                        textTransform: 'none',
                        letterSpacing: 'normal',
                    }}
                >
                    <div className="text-xs font-semibold mb-2" style={{ color: 'var(--color-text-primary)' }}>
                        {label || status}
                    </div>
                    <div className="grid grid-cols-8 gap-1.5">
                        {CONVERSION_COLOR_SWATCHES.map((sw) => {
                            const active = sw.toLowerCase() === String(color).toLowerCase();
                            return (
                                <button
                                    key={sw}
                                    type="button"
                                    onClick={() => pick(sw)}
                                    title={sw}
                                    aria-label={sw}
                                    className="flex items-center justify-center rounded-full"
                                    style={{
                                        width: 18,
                                        height: 18,
                                        backgroundColor: sw,
                                        outline: active ? '2px solid var(--color-text-primary)' : 'none',
                                        outlineOffset: 1,
                                    }}
                                >
                                    {active && <Check size={11} color="#fff" strokeWidth={3} />}
                                </button>
                            );
                        })}
                    </div>
                    <div className="flex items-center gap-2 mt-2.5">
                        <input
                            type="color"
                            value={color}
                            onChange={(e) => setPersonalStatusColor(status, e.target.value)}
                            title={t('statusColors.custom', 'Any colour')}
                            className="w-7 h-6 p-0 border-0 bg-transparent cursor-pointer"
                        />
                        <span className="text-[11px] flex-1 whitespace-nowrap" style={{ color: 'var(--color-text-muted)' }}>
                            {t('statusColors.custom', 'Any colour')}
                        </span>
                        {personal && (
                            <button
                                type="button"
                                onClick={() => pick(null)}
                                className="inline-flex items-center gap-1 text-[11px] hover:underline"
                                style={{ color: 'var(--color-text-secondary)' }}
                                title={base}
                            >
                                <RotateCcw size={11} />
                                {t('statusColors.reset', 'Reset')}
                            </button>
                        )}
                    </div>
                    <div className="text-[10px] mt-2 leading-snug" style={{ color: 'var(--color-text-muted)' }}>
                        {String(status).startsWith('cat:')
                            ? t('campaignChanges.colorHint', 'Only for you: markers on every chart and in the change log.')
                            : status === 'conversions'
                                ? t('statusColors.hintConversions', 'Only for you, in every table. By default, the theme colour.')
                                : t('statusColors.hint', 'Only for you, in every table. The shared default is in Settings → Conversion Types.')}
                    </div>
                </div>,
                document.body
            )}
        </>
    );
};

export default StatusColorDot;
