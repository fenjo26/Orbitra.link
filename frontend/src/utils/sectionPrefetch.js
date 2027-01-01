// Loads a section's code while the pointer rests on its menu item, so the click
// opens it at once. Passing over the menu loads nothing: the pointer has to
// stay PREFETCH_DELAY_MS on one item, and each section is fetched once.
export const PREFETCH_DELAY_MS = 150;

// Save-Data and 2g/3g connections keep their bandwidth for what was clicked.
// Browsers without the Network Information API (Safari, Firefox) prefetch.
export const connectionAllowsPrefetch = (connection) =>
    !connection || (!connection.saveData && !/(^|-)[23]g$/.test(connection.effectiveType || ''));

// loadersFor(tab) → the import functions behind a tab.
export const createSectionPrefetcher = (loadersFor, getConnection = () => globalThis.navigator?.connection) => {
    const requested = new Set();
    let timer = null;
    let running = 0;
    let opening = 0;

    const cancel = () => {
        clearTimeout(timer);
        timer = null;
    };
    const load = async (tab) => {
        requested.add(tab);
        running++;
        try {
            await Promise.all(loadersFor(tab).map((loader) => loader()));
        } catch {
            // Offline, or the chunk is gone after an update: the click will
            // try again and handle it.
            requested.delete(tab);
        } finally {
            running--;
        }
    };
    const schedule = (tab) => {
        cancel();
        if (requested.has(tab) || !loadersFor(tab).length || !connectionAllowsPrefetch(getConnection())) return;
        timer = setTimeout(() => load(tab), PREFETCH_DELAY_MS);
    };

    // Loads a section the user opened (React.lazy calls it on render).
    const open = async (loader) => {
        cancel(); // a menu that closed on click never sends mouseleave
        opening++;
        try {
            return await loader();
        } finally {
            opening--;
        }
    };

    return {
        // Spread onto a menu item.
        handlers: (tab) => ({ onMouseEnter: () => schedule(tab), onMouseLeave: cancel }),
        open,
        // True while only a prefetch is loading: nobody waits for that code,
        // so its failure is nobody's problem. Once a section is being opened
        // the answer is false, even if a prefetch of it is still in flight.
        isBackgroundOnly: () => running > 0 && opening === 0,
    };
};
