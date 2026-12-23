import React, { useState, useRef, useEffect, useLayoutEffect, useMemo, useCallback } from 'react';
import { createPortal } from 'react-dom';
import { Search, ChevronDown, X, Check } from 'lucide-react';

/**
 * Single-select combobox with instant multi-token search and keyboard navigation.
 * Renders its popup in a document.body portal (z-index 2100) so it is never
 * clipped by modal-content's overflow-y: auto.
 */
const SearchableSelect = ({
    options = [],
    value = '',
    onChange,
    emptyLabel = '--',
    searchPlaceholder = 'Search...',
    noResultsText = 'No results',
    className = '',
    disabled = false,
    testId,
    // (query) => option | null: lets a name that is not in the list be used.
    createOption,
    defaultOpen = false,
}) => {
    const [open, setOpen] = useState(defaultOpen);
    const [query, setQuery] = useState('');
    const [activeIndex, setActiveIndex] = useState(0);
    const [pos, setPos] = useState(null);

    const triggerRef = useRef(null);
    const menuRef = useRef(null);
    const inputRef = useRef(null);
    const listRef = useRef(null);

    const strValue = value === null || value === undefined ? '' : String(value);

    const selectedOption = useMemo(
        () => options.find(o => String(o.value) === strValue) || null,
        [options, strValue]
    );

    const filteredOptions = useMemo(() => {
        const trimmed = query.trim().toLowerCase();
        const tokens = trimmed ? trimmed.split(/\s+/).filter(Boolean) : [];
        const matched = tokens.length === 0
            ? options
            : options.filter(opt => {
                const hay = (opt.searchText || `${opt.label || ''} ${opt.sublabel || ''} ${opt.value || ''}`).toLowerCase();
                return tokens.every(tok => hay.includes(tok));
            });

        // Include the empty/clear option at the top when not actively filtering
        if (tokens.length === 0 && emptyLabel) {
            return [{ value: '', label: emptyLabel, isEmpty: true }, ...matched];
        }
        const created = trimmed && createOption ? createOption(query) : null;
        return created ? [...matched, created] : matched;
    }, [options, query, emptyLabel, createOption]);

    const updatePosition = useCallback(() => {
        if (!triggerRef.current) return;
        const rect = triggerRef.current.getBoundingClientRect();
        const margin = 8;
        const spaceBelow = window.innerHeight - rect.bottom - margin;
        const spaceAbove = rect.top - margin;
        const openUp = spaceBelow < 240 && spaceAbove > spaceBelow;
        const width = Math.min(Math.max(rect.width, 280), window.innerWidth - margin * 2);
        const left = Math.min(Math.max(rect.left, margin), window.innerWidth - width - margin);
        const available = openUp ? spaceAbove : spaceBelow;
        const maxListHeight = Math.max(120, Math.min(260, available - 56));

        setPos({
            left,
            width,
            top: openUp ? undefined : rect.bottom + 4,
            bottom: openUp ? window.innerHeight - rect.top + 4 : undefined,
            maxListHeight,
        });
    }, []);

    useLayoutEffect(() => {
        if (!open) return;
        updatePosition();
    }, [open, updatePosition]);

    useEffect(() => {
        if (!open) return;
        const onReflow = (e) => {
            // Don't recompute when scrolling inside the dropdown list itself
            if (menuRef.current && e?.target && menuRef.current.contains(e.target)) return;
            updatePosition();
        };
        const onMouseDown = (e) => {
            if (
                triggerRef.current?.contains(e.target) ||
                menuRef.current?.contains(e.target)
            ) {
                return;
            }
            setOpen(false);
        };
        window.addEventListener('resize', onReflow, { passive: true });
        window.addEventListener('scroll', onReflow, { capture: true, passive: true });
        document.addEventListener('mousedown', onMouseDown);
        return () => {
            window.removeEventListener('resize', onReflow);
            window.removeEventListener('scroll', onReflow, { capture: true });
            document.removeEventListener('mousedown', onMouseDown);
        };
    }, [open, updatePosition]);

    useEffect(() => {
        if (open) {
            const idx = filteredOptions.findIndex(o => String(o.value) === strValue);
            setActiveIndex(idx >= 0 ? idx : 0);
            // Focus the search field on next frame once portal mounts
            requestAnimationFrame(() => {
                inputRef.current?.focus();
            });
        } else {
            setQuery('');
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    // Reset highlight when search text changes
    useEffect(() => {
        if (!open) return;
        setActiveIndex(0);
    }, [query, open]);

    // Keep the keyboard-highlighted row scrolled into view
    useEffect(() => {
        if (!open || !listRef.current) return;
        const el = listRef.current.querySelector(`[data-option-idx="${activeIndex}"]`);
        if (el && typeof el.scrollIntoView === 'function') {
            el.scrollIntoView({ block: 'nearest' });
        }
    }, [activeIndex, open]);

    const selectValue = (nextVal) => {
        onChange?.(String(nextVal ?? ''));
        setOpen(false);
        requestAnimationFrame(() => {
            triggerRef.current?.focus();
        });
    };

    const handleTriggerKeyDown = (e) => {
        if (disabled) return;
        if (e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            setOpen(true);
        } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
            e.preventDefault();
            setQuery(e.key);
            setOpen(true);
        }
    };

    const handleSearchKeyDown = (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setActiveIndex(i => (filteredOptions.length ? Math.min(i + 1, filteredOptions.length - 1) : 0));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActiveIndex(i => Math.max(i - 1, 0));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const item = filteredOptions[activeIndex];
            if (item) selectValue(item.value);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            setOpen(false);
            triggerRef.current?.focus();
        }
    };

    const hasValue = strValue !== '';
    const displayTitle = selectedOption
        ? (selectedOption.sublabel ? `${selectedOption.label} (${selectedOption.sublabel})` : selectedOption.label)
        : emptyLabel;

    return (
        <div className={`relative ${className}`}>
            <button
                ref={triggerRef}
                type="button"
                disabled={disabled}
                aria-haspopup="listbox"
                aria-expanded={open}
                data-testid={testId}
                title={displayTitle}
                onClick={() => !disabled && setOpen(v => !v)}
                onKeyDown={handleTriggerKeyDown}
                className="form-select w-full text-left flex items-center justify-between gap-2"
                style={{
                    backgroundImage: 'none',
                    paddingRight: hasValue && emptyLabel && !disabled ? '54px' : '34px',
                    minWidth: 0,
                }}
            >
                <span
                    className="truncate block flex-1 min-w-0"
                    style={{ color: selectedOption ? 'var(--color-text-primary)' : 'var(--color-text-muted)' }}
                >
                    {selectedOption ? (
                        <>
                            <span>{selectedOption.label}</span>
                            {selectedOption.sublabel && (
                                <span className="ml-1.5" style={{ color: 'var(--color-text-muted)' }}>
                                    ({selectedOption.sublabel})
                                </span>
                            )}
                        </>
                    ) : (
                        emptyLabel
                    )}
                </span>
            </button>

            {/* Clear & chevron icons sit outside the trigger button to avoid nested buttons */}
            <div className="absolute right-2.5 top-1/2 -translate-y-1/2 flex items-center gap-1 pointer-events-none">
                {hasValue && emptyLabel && !disabled && (
                    <button
                        type="button"
                        tabIndex={-1}
                        onClick={(e) => {
                            e.stopPropagation();
                            onChange?.('');
                        }}
                        className="pointer-events-auto p-1 rounded-md transition-colors hover:opacity-100 opacity-65"
                        style={{ color: 'var(--color-text-muted)', background: 'transparent', border: 'none', cursor: 'pointer', lineHeight: 0 }}
                        aria-label={emptyLabel}
                    >
                        <X className="w-3.5 h-3.5" />
                    </button>
                )}
                <ChevronDown
                    className={`w-4 h-4 transition-transform ${open ? 'rotate-180' : ''}`}
                    style={{ color: 'var(--color-text-muted)' }}
                />
            </div>

            {open && pos && typeof document !== 'undefined' && createPortal(
                <div
                    ref={menuRef}
                    role="listbox"
                    data-testid={testId ? `${testId}-menu` : undefined}
                    style={{
                        position: 'fixed',
                        left: pos.left,
                        top: pos.top,
                        bottom: pos.bottom,
                        width: pos.width,
                        zIndex: 2100,
                        background: 'var(--color-bg-card)',
                        border: '1px solid var(--color-border)',
                        borderRadius: '14px',
                        boxShadow: 'var(--shadow-main)',
                        overflow: 'hidden',
                    }}
                >
                    <div className="p-2" style={{ borderBottom: '1px solid var(--color-border)' }}>
                        <div className="relative">
                            <Search
                                className="w-3.5 h-3.5 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none"
                                style={{ color: 'var(--color-text-muted)' }}
                            />
                            <input
                                ref={inputRef}
                                type="text"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                onKeyDown={handleSearchKeyDown}
                                placeholder={searchPlaceholder}
                                className="form-input w-full text-xs"
                                style={{
                                    padding: '7px 26px 7px 30px',
                                    borderRadius: '10px',
                                }}
                            />
                            {query && (
                                <button
                                    type="button"
                                    tabIndex={-1}
                                    onClick={() => {
                                        setQuery('');
                                        inputRef.current?.focus();
                                    }}
                                    className="absolute right-2 top-1/2 -translate-y-1/2 p-0.5 opacity-70 hover:opacity-100"
                                    style={{ color: 'var(--color-text-muted)', background: 'transparent', border: 'none', cursor: 'pointer', lineHeight: 0 }}
                                >
                                    <X className="w-3.5 h-3.5" />
                                </button>
                            )}
                        </div>
                    </div>

                    <div
                        ref={listRef}
                        className="overflow-y-auto py-1"
                        style={{ maxHeight: pos.maxListHeight }}
                    >
                        {filteredOptions.length === 0 ? (
                            <div className="px-3 py-5 text-center text-xs" style={{ color: 'var(--color-text-muted)' }}>
                                {noResultsText}
                            </div>
                        ) : (
                            filteredOptions.map((opt, idx) => {
                                const isSelected = String(opt.value) === strValue;
                                const isActive = idx === activeIndex;
                                return (
                                    <button
                                        key={opt.isEmpty ? '__empty__' : String(opt.value)}
                                        type="button"
                                        role="option"
                                        aria-selected={isSelected}
                                        data-option-idx={idx}
                                        onMouseEnter={() => setActiveIndex(idx)}
                                        onMouseDown={(e) => {
                                            // Prevent blur before click completes
                                            e.preventDefault();
                                        }}
                                        onClick={() => selectValue(opt.value)}
                                        className="w-full text-left px-3 py-2 text-xs flex items-center justify-between gap-2 transition-colors"
                                        style={{
                                            background: isActive
                                                ? 'var(--color-bg-hover)'
                                                : isSelected
                                                    ? 'var(--color-primary-light)'
                                                    : 'transparent',
                                            color: opt.isEmpty
                                                ? 'var(--color-text-muted)'
                                                : isSelected
                                                    ? 'var(--color-primary)'
                                                    : 'var(--color-text-primary)',
                                            fontWeight: isSelected ? 600 : 400,
                                            border: 'none',
                                            cursor: 'pointer',
                                        }}
                                    >
                                        <span className="truncate flex-1 min-w-0">
                                            <span>{opt.label}</span>
                                            {opt.sublabel && (
                                                <span className="ml-1.5 font-mono text-[11px]" style={{ color: 'var(--color-text-muted)' }}>
                                                    ({opt.sublabel})
                                                </span>
                                            )}
                                        </span>
                                        {isSelected && <Check className="w-3.5 h-3.5 shrink-0" style={{ color: 'var(--color-primary)' }} />}
                                    </button>
                                );
                            })
                        )}
                    </div>
                </div>,
                document.body
            )}
        </div>
    );
};

export default SearchableSelect;
