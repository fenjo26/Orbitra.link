import React, { createContext, useContext } from 'react';
import en from '../locales/en';

// Only English (the fallback every missing key resolves to) ships in the main
// bundle. The other locales are 400–560 KB each; bundling them all made the
// panel's entry script 6 MB, re-parsed on every full reload. Each one is now
// its own chunk, fetched once for the language actually in use.
const LOCALE_LOADERS = {
    ru: () => import('../locales/ru'),
    uk: () => import('../locales/uk'),
    es: () => import('../locales/es'),
    zh: () => import('../locales/zh'),
    fr: () => import('../locales/fr'),
    de: () => import('../locales/de'),
    ko: () => import('../locales/ko'),
    vi: () => import('../locales/vi'),
    pt: () => import('../locales/pt'),
    tr: () => import('../locales/tr'),
};

// Loaded dictionaries by code. Filled by loadLocale(); t() reads it.
export const translations = { en };
export const SUPPORTED_LANGUAGES = ['en', ...Object.keys(LOCALE_LOADERS)];
const SUPPORTED = SUPPORTED_LANGUAGES;

export const isSupportedLanguage = (lang) => typeof lang === 'string' && SUPPORTED.includes(lang);

const pending = {};
// Resolves once the language's dictionary is in `translations`. A failed
// fetch (offline, a chunk gone after an update) rejects and is not cached,
// so the next attempt tries again; the UI keeps English meanwhile.
export const loadLocale = (lang) => {
    if (!isSupportedLanguage(lang)) return Promise.reject(new Error(`Unsupported language: ${lang}`));
    if (translations[lang]) return Promise.resolve(translations[lang]);
    if (!pending[lang]) {
        pending[lang] = LOCALE_LOADERS[lang]()
            .then((mod) => {
                translations[lang] = mod.default;
                return mod.default;
            })
            .finally(() => { delete pending[lang]; });
    }
    return pending[lang];
};
export const LanguageContext = createContext();

// Detect the best matching UI language from the browser preference.
// 'en-US' → 'en', 'ru-RU' → 'ru', 'zh-CN' → 'zh'. Falls back to 'en' so a
// first-time visitor to an international SaaS never lands on Russian just
// because nothing else was configured.
export const detectBrowserLanguage = () => {
    try {
        const candidates = [];
        if (navigator.languages && navigator.languages.length) {
            candidates.push(...navigator.languages);
        }
        if (navigator.language) candidates.push(navigator.language);
        for (const raw of candidates) {
            if (!raw) continue;
            const lower = raw.toLowerCase();
            if (SUPPORTED.includes(lower)) return lower;
            const primary = lower.split('-')[0];
            if (SUPPORTED.includes(primary)) return primary;
        }
    } catch { /* no readable browser language — English below */ }
    return 'en';
};

// The language the panel opens in: user profile → manual choice → browser
// language → 'en'. main.jsx loads its dictionary before the first render so
// the panel never flashes English on a full reload.
export const resolveInitialLanguage = () => {
    try {
        const user = JSON.parse(localStorage.getItem('orbitra_user') || '{}');
        if (user && isSupportedLanguage(user.language)) {
            return user.language;
        }
        const saved = localStorage.getItem('orbitra_lang');
        if (isSupportedLanguage(saved)) {
            return saved;
        }
    } catch { /* no storage access or malformed JSON — detect from the browser */ }
    return detectBrowserLanguage();
};

export const useLanguage = () => useContext(LanguageContext);
