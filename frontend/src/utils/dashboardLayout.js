// The dashboard's ordered tick-lists: which top-10 blocks, which columns, and
// in what order. Pure, so the settings modal, the dashboard and the tests agree.

// The top-10 tables, in the order a fresh dashboard shows them.
export const TABLE_BLOCKS = ['campaigns', 'offers', 'landings', 'sources', 'countries'];
// visible_blocks also carries the link-checks strip — not a table, so it has
// no place in the tables' order; it stays in the list as an on/off flag.
export const LINK_CHECKS_BLOCK = 'link_checks';
export const DEFAULT_VISIBLE_BLOCKS = [...TABLE_BLOCKS, LINK_CHECKS_BLOCK];

const unique = (list) => list.filter((id, i) => list.indexOf(id) === i);

/** The tables to show, in the user's order; no saved choice means all of them. */
export const orderedTableBlocks = (visibleBlocks) => (
    Array.isArray(visibleBlocks)
        ? unique(visibleBlocks.filter(id => TABLE_BLOCKS.includes(id)))
        : [...TABLE_BLOCKS]
);

/**
 * Two tables share a row; an odd one out takes the whole last row instead of
 * leaving a hole next to it.
 */
export const spansFullRow = (count, index) => count % 2 === 1 && index === count - 1;

/** `id` moved to position `to` of the list (clamped), the rest keeping their order. */
export const moveTo = (list, id, to) => {
    const from = list.indexOf(id);
    if (from === -1) return list;
    const target = Math.max(0, Math.min(list.length - 1, to));
    if (target === from) return list;
    const next = [...list];
    next.splice(from, 1);
    next.splice(target, 0, id);
    return next;
};

/** Ticks or unticks `id`: a new one joins the end; never fewer than `min` stay. */
export const toggleOrdered = (selected, id, min = 0) => {
    if (!selected.includes(id)) return [...selected, id];
    return selected.length > min ? selected.filter(item => item !== id) : selected;
};

/**
 * Before the order could be set, visible_blocks was saved in the order the
 * boxes were ticked, and the dashboard ignored it. Read as an order, it would
 * shuffle the tables — so a saved list starts from the order it had on screen.
 */
export const canonicalBlockOrder = (visibleBlocks) => (
    Array.isArray(visibleBlocks)
        ? DEFAULT_VISIBLE_BLOCKS.filter(id => visibleBlocks.includes(id))
        : [...DEFAULT_VISIBLE_BLOCKS]
);
