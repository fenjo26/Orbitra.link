import React, { useEffect, useRef, useState } from 'react';
import { Check, GripVertical } from 'lucide-react';
import { moveTo, toggleOrdered } from '../../utils/dashboardLayout';

// Tick-boxes whose ticked items have an order: the ticked ones come first, in
// that order, numbered, each with a grip to drag it elsewhere; the unticked
// ones follow. A new tick joins the end of the ticked ones.
//
// Dragging runs on pointer events rather than native HTML drag-and-drop, so a
// finger on a phone moves an item the same way a mouse does. The grip also
// takes the arrow keys: left/up moves the item earlier, right/down later;
// Escape drops a drag where it started.
//
// `selected` may carry ids that are not in `items` (hidden by rights, or kept
// elsewhere): they are left out here and the caller merges them back.
export default function SortableChecklist({ items, selected, onChange, minSelected = 0, moveLabel = (label) => label }) {
    const known = new Set(items.map(item => item.id));
    const chosen = (Array.isArray(selected) ? selected : []).filter((id, i, list) => known.has(id) && list.indexOf(id) === i);
    const containerRef = useRef(null);
    // { id, order }: the item in hand and the order as it stands mid-drag.
    const dragRef = useRef(null);
    const [drag, setDrag] = useState(null);

    const order = drag ? drag.order : chosen;
    const byId = new Map(items.map(item => [item.id, item]));
    const rows = [
        ...order.map(id => byId.get(id)),
        ...items.filter(item => !order.includes(item.id)),
    ];

    const setDragState = (next) => {
        dragRef.current = next;
        setDrag(next);
    };

    // The latest list and callback, for the window listeners of a drag.
    const latest = useRef({ chosen, onChange });
    latest.current = { chosen, onChange };

    const startDrag = (event, id) => {
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        event.preventDefault();
        setDragState({ id, order: chosen });
    };

    // While an item is in hand the window hears the pointer: the grip itself
    // moves around the DOM as the order changes, and a moved node loses any
    // pointer capture it held.
    const dragging = drag !== null;
    useEffect(() => {
        if (!dragging) return undefined;
        const onMove = (event) => {
            const current = dragRef.current;
            if (!current) return;
            const target = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-sort-id]');
            if (!target || !containerRef.current?.contains(target)) return;
            const overId = target.getAttribute('data-sort-id');
            // Over itself — it already took that slot — or over an unticked item.
            if (overId === current.id || !current.order.includes(overId)) return;
            setDragState({ ...current, order: moveTo(current.order, current.id, current.order.indexOf(overId)) });
        };
        const onUp = () => {
            const current = dragRef.current;
            setDragState(null);
            if (!current) return;
            const { chosen: before, onChange: save } = latest.current;
            if (current.order.join('\n') !== before.join('\n')) save(current.order);
        };
        const onCancel = () => setDragState(null);
        const onKey = (event) => { if (event.key === 'Escape') onCancel(); };
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onCancel);
        window.addEventListener('keydown', onKey);
        return () => {
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onCancel);
            window.removeEventListener('keydown', onKey);
        };
    }, [dragging]);

    const onGripKey = (event, id) => {
        const step = { ArrowLeft: -1, ArrowUp: -1, ArrowRight: 1, ArrowDown: 1 }[event.key];
        if (!step) return;
        event.preventDefault();
        const next = moveTo(chosen, id, chosen.indexOf(id) + step);
        if (next !== chosen) onChange(next);
    };

    const toggle = (id) => {
        if (drag) return;
        const next = toggleOrdered(chosen, id, minSelected);
        if (next !== chosen) onChange(next);
    };

    return (
        <div ref={containerRef} className="grid grid-cols-2 sm:grid-cols-3 gap-2">
            {rows.map((item) => {
                const position = order.indexOf(item.id);
                const checked = position !== -1;
                const inHand = drag?.id === item.id;
                return (
                    <div
                        key={item.id}
                        data-sort-id={item.id}
                        title={item.hint || item.label}
                        className="flex items-center rounded-xl border select-none transition-colors"
                        style={{
                            borderColor: checked ? 'var(--color-primary)' : 'var(--color-border)',
                            backgroundColor: checked
                                ? 'color-mix(in srgb, var(--color-primary) 8%, var(--color-bg-card))'
                                : 'var(--color-bg-card)',
                            boxShadow: inHand ? '0 6px 18px rgba(0, 0, 0, 0.25)' : 'none',
                            opacity: drag && !inHand && !checked ? 0.5 : 1,
                            position: 'relative',
                            zIndex: inHand ? 1 : 'auto',
                        }}
                    >
                        {checked ? (
                            <button
                                type="button"
                                aria-label={moveLabel(item.label)}
                                title={moveLabel(item.label)}
                                onPointerDown={(event) => startDrag(event, item.id)}
                                onKeyDown={(event) => onGripKey(event, item.id)}
                                className="self-stretch flex items-center pl-1.5 pr-0.5 rounded-l-xl focus-visible:outline focus-visible:outline-2"
                                style={{
                                    cursor: inHand ? 'grabbing' : 'grab',
                                    touchAction: 'none',
                                    color: 'var(--color-text-muted)',
                                    outlineColor: 'var(--color-primary)',
                                }}
                            >
                                <GripVertical size={14} />
                            </button>
                        ) : (
                            <span className="w-[22px] flex-shrink-0" aria-hidden="true" />
                        )}
                        <label
                            onClick={(event) => { event.preventDefault(); toggle(item.id); }}
                            className="flex-1 min-w-0 flex items-center gap-2.5 py-2 pr-2 pl-1 cursor-pointer"
                        >
                            <span
                                className="w-4 h-4 rounded flex items-center justify-center transition-colors flex-shrink-0"
                                style={{
                                    backgroundColor: checked ? 'var(--color-primary)' : 'transparent',
                                    border: checked ? 'none' : '1px solid var(--color-border)',
                                }}
                            >
                                {checked && <Check size={12} style={{ color: 'var(--color-text-inverse)' }} />}
                            </span>
                            <span
                                className="flex-1 min-w-0 block text-xs font-medium truncate"
                                style={{ color: checked ? 'var(--color-text-primary)' : 'var(--color-text-secondary)' }}
                            >
                                {item.label}
                            </span>
                            {checked && (
                                <span
                                    className="text-[10px] font-semibold tabular-nums flex-shrink-0"
                                    style={{ color: 'var(--color-text-muted)' }}
                                >
                                    {position + 1}
                                </span>
                            )}
                        </label>
                    </div>
                );
            })}
        </div>
    );
}
