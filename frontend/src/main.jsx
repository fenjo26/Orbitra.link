import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import App from './App.jsx'
import UpdateToast from './components/UpdateToast'
import { LanguageProvider } from './contexts/LanguageProvider'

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

// UpdateToast sits outside App so the service worker registers on the login
// screen too — updates are detected before the first authenticated session.
createRoot(document.getElementById('root')).render(
  <StrictMode>
    <LanguageProvider>
      <UpdateToast />
      <App />
    </LanguageProvider>
  </StrictMode>,
)
