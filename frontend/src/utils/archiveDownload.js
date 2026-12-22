/**
 * A local landing's or local offer's files back as one ZIP archive.
 *
 * The API streams the archive (landing_download / offer_download). The panel
 * first asks with check=1, so a refusal — the landing is not local, nothing was
 * uploaded yet, the files are too large for one archive — arrives as a message.
 * Then the browser itself downloads the file: it shows up in its download list
 * at once, with progress, instead of being collected in the page's memory
 * first with nothing on screen.
 *
 * The server answers errors with codes; archiveDownloadErrorKey maps a code to
 * its locale key, or null for anything the panel has no wording for.
 */

import axios from 'axios';

const API_URL = '/api.php';

const ERROR_KEYS = {
    landing_not_found: 'archiveDownload.notFound',
    offer_not_found: 'archiveDownload.notFound',
    landing_not_local: 'archiveDownload.notLocal',
    offer_not_local: 'archiveDownload.notLocal',
    archive_no_files: 'archiveDownload.noFiles',
    archive_too_large: 'archiveDownload.tooLarge',
};

export function archiveDownloadErrorKey(code) {
    return ERROR_KEYS[code] || null;
}

// Repeated clicks while a download is starting must not queue more copies.
const REPEAT_GUARD_MS = 3000;
const starting = new Set();

/**
 * @param {'landing'|'offer'} kind
 * @param {number|string} id
 * @param {string} fallbackName  used when the server names no file
 * @returns {Promise<{ok: true}|{ok: false, code: string}>}
 */
export async function downloadLocalArchive(kind, id, fallbackName) {
    const action = kind === 'offer' ? 'offer_download' : 'landing_download';
    const key = `${action}:${id}`;
    if (starting.has(key)) return { ok: true };
    starting.add(key);
    try {
        const res = await axios.get(API_URL, { params: { action, id, check: 1 } });
        if (res.data?.status !== 'success') {
            starting.delete(key);
            return { ok: false, code: String(res.data?.message || 'archive_failed') };
        }
        const a = document.createElement('a');
        a.href = `${API_URL}?action=${action}&id=${encodeURIComponent(id)}`;
        a.download = fallbackName; // Content-Disposition from the server wins
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => starting.delete(key), REPEAT_GUARD_MS);
        return { ok: true };
    } catch (err) {
        starting.delete(key);
        return { ok: false, code: String(err?.response?.data?.message || err?.message || 'archive_failed') };
    }
}
