import { menuPrefetch } from './utils/menuPrefetch'
import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import App from './App.jsx'
import UpdateToast from './components/UpdateToast'
import { LanguageProvider } from './contexts/LanguageProvider'
import { loadLocale, resolveInitialLanguage } from './contexts/LanguageContext'

// Browser page translation (Chrome / Google Translate, Yandex, extensions)
// swaps React's text nodes for its own <font> wrappers. When React later
// removes or inserts next to a node it still references, the DOM throws
// NotFoundError and the whole panel unmounts to a white page. index.html
// opts out of translation, but a user can still force it from the browser
// menu — so make those two calls tolerate a node that was moved away.
// (Known workaround, facebook/react#11538.)
if (typeof Node === 'function' && Node.prototype) {
    const originalRemoveChild = Node.prototype.removeChild;
    Node.prototype.removeChild = function removeChild(child) {
        if (child.parentNode !== this) {
            if (child.parentNode) child.parentNode.removeChild(child);
            return child;
        }
        return originalRemoveChild.call(this, child);
    };
    const originalInsertBefore = Node.prototype.insertBefore;
    Node.prototype.insertBefore = function insertBefore(newNode, referenceNode) {
        if (referenceNode && referenceNode.parentNode !== this) {
            return this.appendChild(newNode);
        }
        return originalInsertBefore.call(this, newNode, referenceNode);
    };
}

// A panel opened before an update still runs the old entry script, and the
// update deletes the old hashed chunks it would lazy-load (a page, a locale).
// Vite reports that as vite:preloadError: reload once to pick up the new
// build instead of leaving a blank section. The session flag stops a loop if
// the chunk is missing for another reason.
window.addEventListener('vite:preloadError', (event) => {
    // A prefetch on menu hover that fails must not reload the page under the
    // user; the click that follows loads the chunk again and lands here.
    if (menuPrefetch.isBackgroundOnly()) return;
    try {
        if (sessionStorage.getItem('orbitra_chunk_reload') === '1') return;
        sessionStorage.setItem('orbitra_chunk_reload', '1');
    } catch { return; }
    event.preventDefault();
    window.location.reload();
});

// UpdateToast sits outside App so the service worker registers on the login
// screen too — updates are detected before the first authenticated session.
const render = () => {
    createRoot(document.getElementById('root')).render(
      <StrictMode>
        <LanguageProvider>
          <UpdateToast />
          <App />
        </LanguageProvider>
      </StrictMode>,
    )
    // Re-arm the reload only after the panel has stayed up for a while: a
    // chunk that is still missing right after the reload must not loop.
    setTimeout(() => {
        try { sessionStorage.removeItem('orbitra_chunk_reload'); } catch { /* storage unavailable */ }
    }, 30000)
}

// Fetch the UI language's dictionary before the first render (English is in
// the bundle already). On failure the panel still renders, in English.
loadLocale(resolveInitialLanguage()).catch(() => {}).finally(render)
