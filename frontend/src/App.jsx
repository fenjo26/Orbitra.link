import React, { useState, useEffect, useLayoutEffect, useRef, lazy, Suspense } from 'react';
import axios from 'axios';
import { AlertCircle, X } from 'lucide-react';
import { useLanguage } from './contexts/LanguageContext';
import { setCurrencySymbol } from './utils/currency';
import Navbar from './components/Navbar';
import Login from './components/Login';
import SetupWizard from './components/SetupWizard';
import StatCards from './components/StatCards';
import MainChart from './components/MainChart';
import DataTables from './components/DataTables';
import LinkChecksBlock from './components/linkchecks/LinkChecksBlock';
import { useLinkChecksSummary } from './components/linkchecks/useLinkChecks';
import { DEFAULT_BLOCK_COLUMNS } from './components/dashboardBlockColumns';
import { DEFAULT_VISIBLE_BLOCKS, canonicalBlockOrder } from './utils/dashboardLayout';
import RecentClicks from './components/RecentClicks';
import DashboardHeader from './components/DashboardHeader';
import GeoDbBanner from './components/GeoDbBanner';
import BrowserCheckBanner from './components/BrowserCheckBanner';
import ServerSetupBanner from './components/ServerSetupBanner';
import DashboardSettingsModal from './components/DashboardSettingsModal';
import { DEFAULT_METRICS } from './components/dashboardMetrics';
import { DEFAULT_CLICK_COLUMNS, migrateClickColumns } from './components/recentClicksColumns';
import { useAiContext } from './components/ai/aiContext';
import { canAccessTab, firstAllowedTab, canWriteResource, financeVisibility, financeHiddenMetric } from './utils/permissions';
import { applyCustomThemeVars, clearInverseText } from './utils/themeContrast';
import { syncModeWithPref } from './utils/themeMode';
import { useTimezone, adoptProfileTimezone } from './utils/useTimezone';
import { CHART_METRIC_IDS, EMPTY_CHART_PREFS, sanitizeChartPrefs } from './utils/chartMetrics';
import { ChangeLogModal } from './components/CampaignChangeLog';
import { formatDateTime, hourCycleOptions, useTimeFormat } from './utils/timeFormat';

// Every section but the dashboard is its own chunk, fetched the first time
// it is opened. The dashboard (the page a reload lands on most) stays in the
// entry bundle; the rest no longer has to be downloaded and parsed before it.
const Domains = lazy(() => import('./components/Domains'));
const BackorderDomains = lazy(() => import('./components/BackorderDomains'));
const Campaigns = lazy(() => import('./components/Campaigns'));
const TrafficSimulation = lazy(() => import('./components/TrafficSimulation'));
const Landings = lazy(() => import('./components/Landings'));
const Offers = lazy(() => import('./components/Offers'));
const TrafficSources = lazy(() => import('./components/TrafficSources'));
const ConversionsLog = lazy(() => import('./components/ConversionsLog'));
const PostbackSettings = lazy(() => import('./components/PostbackSettings'));
const AffiliateNetworks = lazy(() => import('./components/AffiliateNetworks'));
const AdminPage = lazy(() => import('./components/AdminPage'));
const TrendsPage = lazy(() => import('./components/TrendsPage'));
const CampaignEditor = lazy(() => import('./components/CampaignEditor'));
const LeadForgePage = lazy(() => import('./components/LeadForgePage'));
const CRMPage = lazy(() => import('./components/CRMPage'));
const GalleryPage = lazy(() => import('./components/GalleryPage'));
const PushBasePage = lazy(() => import('./components/PushBasePage'));
const NotificationsPage = lazy(() => import('./components/NotificationsPage'));
const AiAssistant = lazy(() => import('./components/ai/AiAssistant'));

// In development, Vite runs on port 5173 and the API on 8080.
// In production they are served from the same domain.
const API_URL = '/api.php';

// Stash the browser's PWA-install offer so the panel can surface it on its
// own terms (the navbar pill and Integrations → Panel push) instead of the
// one-shot mini-infobar. preventDefault keeps the event eligible for a later
// prompt() call; module level because the event can fire before any panel
// component mounts.
if (typeof window !== 'undefined') {
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        window.__orbitraInstallPrompt = e;
        window.dispatchEvent(new CustomEvent('orbitra:install-available'));
    });
    window.addEventListener('appinstalled', () => {
        window.__orbitraInstallPrompt = null;
        window.dispatchEvent(new CustomEvent('orbitra:install-available'));
    });
}

const DEFAULT_ACTIVE_METRICS = [
  'clicks',
  'unique_clicks',
  'conversions',
  'cost',
  'revenue',
  'profit',
  'roi'
];

// Every metric card can be drawn (utils/chartMetrics.js): each family of
// metrics has its own scale, so nothing has to be left out for being in
// different units.
const CHART_METRICS = new Set(CHART_METRIC_IDS);

// Chart colours / line styles are the signed-in user's own. The server copy
// (action=dashboard_chart_prefs) is the truth; this per-user cache only paints
// the first frame in the right colours before that request returns.
const getChartPrefsStorageKey = (user) => {
  const userKey = user?.id ?? user?.username;
  return userKey ? `orbitra_dashboard_chart_prefs_${userKey}` : null;
};

const loadCachedChartPrefs = (user) => {
  const storageKey = getChartPrefsStorageKey(user);
  if (!storageKey) return EMPTY_CHART_PREFS;
  try {
    return sanitizeChartPrefs(JSON.parse(localStorage.getItem(storageKey) || 'null'));
  } catch {
    return EMPTY_CHART_PREFS;
  }
};

const cacheChartPrefs = (user, prefs) => {
  const storageKey = getChartPrefsStorageKey(user);
  if (!storageKey) return;
  try {
    localStorage.setItem(storageKey, JSON.stringify(prefs));
  } catch {
    // Ignore storage issues (private mode, quota, etc.).
  }
};

const getActiveMetricsStorageKey = (user) => {
  const userKey = user?.id ?? user?.username;
  return userKey ? `orbitra_dashboard_active_metrics_${userKey}` : null;
};

const loadActiveMetrics = (user) => {
  const storageKey = getActiveMetricsStorageKey(user);
  if (!storageKey) return [...DEFAULT_ACTIVE_METRICS];

  try {
    const saved = localStorage.getItem(storageKey);
    if (saved === null) return [...DEFAULT_ACTIVE_METRICS];

    const parsed = JSON.parse(saved);
    if (!Array.isArray(parsed)) return [...DEFAULT_ACTIVE_METRICS];

    const validMetrics = [...new Set(parsed.filter(metric => CHART_METRICS.has(metric)))];
    return parsed.length > 0 && validMetrics.length === 0
      ? [...DEFAULT_ACTIVE_METRICS]
      : validMetrics;
  } catch {
    return [...DEFAULT_ACTIVE_METRICS];
  }
};


// Shown while a section's chunk downloads (first open after a reload).
function PageChunkSpinner() {
  return (
    <div className="flex items-center justify-center h-64">
      <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-[var(--color-primary)]"></div>
    </div>
  );
}

function App() {
  const { t } = useLanguage();
  const ACTIVE_TAB_STORAGE_KEY = 'orbitra_active_tab';
  const SESSION_TAB_KEY = 'orbitra_session_tab';
  const SESSION_CAMPAIGN_KEY = 'orbitra_session_campaign_id';
  const HISTORY_TAB_KEY = 'orbitraTab';

  const normalizeActiveTab = (tab) => {
    if (!tab || typeof tab !== 'string') return 'dashboard';

    // Avoid restoring the editor on reload: it depends on transient state (editingCampaignId).
    if (tab === 'campaign_editor') return 'campaigns';

    // Reports now live inside Analytics as a sub-view; migrate saved tabs and ?tab=reports links.
    if (tab === 'reports') {
      localStorage.setItem('orbitra_analytics_view', 'reports');
      return 'trends';
    }

    const baseTabs = new Set([
      'dashboard',
      'domains',
      'backorder',
      'campaigns',
      'landings',
      'offers',
      'sources',
      'networks',
      'conversions',
      'trends',
      'postback',
      'simulation',
      'logs',
      'leadforge',
      'crm',
      // Gallery and Push base are real tabs (rendered and permission-keyed),
      // but were missing here — their ?tab= deep links and the localStorage
      // restore both collapsed to the dashboard.
      'media',
      'push',
      'notifications'
    ]);

    if (baseTabs.has(tab)) return tab;
    if (tab.startsWith('admin_')) return tab;

    return 'dashboard';
  };

  const [user, setUser] = useState(() => {
    const saved = localStorage.getItem('orbitra_user');
    return saved ? JSON.parse(saved) : null;
  });
  // Timestamps across the panel read the profile's clock format; subscribing
  // here re-renders the tree the moment it is saved.
  useTimeFormat();
  const [needsSetup, setNeedsSetup] = useState(null); // null = checking, true = needs setup, false = has users
  // Each browser tab remembers its own section in sessionStorage (per tab,
  // survives F5): Domains in one tab, Offers in another, and a refresh keeps
  // each where it was. localStorage stays the fallback for a brand-new tab.
  // An open campaign editor is restored too, by its campaign id.
  const readSessionTab = () => {
    try {
      const tab = sessionStorage.getItem(SESSION_TAB_KEY);
      if (!tab) return null;
      if (tab === 'campaign_editor') {
        const cid = Number(sessionStorage.getItem(SESSION_CAMPAIGN_KEY));
        return cid > 0 ? { tab, campaignId: cid } : { tab: 'campaigns', campaignId: null };
      }
      return { tab: normalizeActiveTab(tab), campaignId: null };
    } catch {
      return null;
    }
  };
  const [activeTab, setActiveTab] = useState(() => {
    const session = readSessionTab();
    if (session) return session.tab;
    const saved = localStorage.getItem(ACTIVE_TAB_STORAGE_KEY);
    return normalizeActiveTab(saved);
  });
  const [metrics, setMetrics] = useState(null);
  const [chartData, setChartData] = useState(null);
  const [globalSettings, setGlobalSettings] = useState({ currency: 'USD' });
  const [campaigns, setCampaigns] = useState([]);
  const [offers, setOffers] = useState([]);
  const [landings, setLandings] = useState([]);
  const [sources, setSources] = useState([]);
  // The dashboard's Countries (Top 10) block — action=top_countries.
  const [topCountries, setTopCountries] = useState([]);
  // The dashboard's link-checks strip — action=link_checks_summary, polled
  // only while the dashboard is the page being looked at.
  const linkChecksSummary = useLinkChecksSummary(Boolean(user) && activeTab === 'dashboard');
  const [logs, setLogs] = useState([]);
  const [loading, setLoading] = useState(true);
  const [updateAvailable, setUpdateAvailable] = useState(null);
  const [dismissUpdate, setDismissUpdate] = useState(false);
  // Background workers that fail by being silent: the queue that delivers every
  // S2S postback and CAPI event, and the cost aggregator. Nothing else in the panel
  // says when they are not running.
  const [workerHealth, setWorkerHealth] = useState(null);
  const [dismissWorkerHealth, setDismissWorkerHealth] = useState(false);
  const [editingCampaignId, setEditingCampaignId] = useState(() => readSessionTab()?.campaignId ?? null);
  // Tell the assistant which campaign "this one" is while its editor is open.
  useAiContext('campaign', editingCampaignId);
  // A dashboard "data block" row click asks to land on the entity's page with
  // its editor open. One-shot: the target page consumes it and clears it, so
  // later visits to that tab stay plain list views.
  const [entityJump, setEntityJump] = useState(null);

  const [serverTime, setServerTime] = useState('');
  const [statsSeam, setStatsSeam] = useState(null);
  const [activeMetrics, setActiveMetrics] = useState(() => loadActiveMetrics(user));
  const [chartPrefs, setChartPrefs] = useState(() => loadCachedChartPrefs(user));
  const [dashboardFilters, setDashboardFilters] = useState({
    campaign_id: '',
    date_range: 'today',
    custom_from: null,
    custom_to: null
  });

  // Shared with every list view, so applying a timezone anywhere moves the
  // dashboard too instead of leaving it on the period it mounted with.
  const [dashboardTimezone] = useTimezone();

  // LeadForge/CRM pages call admin-only API actions (leadforge_*/crm_*), so
  // another role lands on the tracker dashboard instead of a wall of 403s.
  useEffect(() => {
    if (user && user.role !== 'admin' && ['leadforge', 'crm'].includes(activeTab)) {
      setActiveTab('dashboard');
    }
  }, [user, activeTab]);

  // Handle API Session Expiration (401 Unauthorized) globally
  useEffect(() => {
    // CSRF Token Request Interceptor
    const getCsrfToken = () => {
      // Priority: current-session token from HTML meta > localStorage fallback.
      const metaToken = document.querySelector('meta[name="csrf-token"]')?.content;
      if (metaToken && metaToken !== '{{ csrf_token }}') return metaToken;
      const storedToken = localStorage.getItem('orbitra_csrf_token');
      return storedToken || '';
    };

    const reqIntercept = axios.interceptors.request.use((config) => {
      const csrfToken = getCsrfToken();
      if (csrfToken && csrfToken !== '{{ csrf_token }}') {
        config.headers['X-CSRF-TOKEN'] = csrfToken;
      }
      return config;
    });

    const mintercept = axios.interceptors.response.use(
      response => response,
      error => {
        if (error.response && error.response.status === 401) {
          localStorage.removeItem('orbitra_user');
          localStorage.removeItem('orbitra_csrf_token');
          setUser(null);
          // Optional: Handle token refresh or show message
        }
        return Promise.reject(error);
      }
    );
    // Add interceptor for native fetch as well
    const originalFetch = window.fetch;
    window.fetch = async (input, init = {}) => {
      const requestInit = { ...init };
      const method = (requestInit.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
      const requestUrl = typeof input === 'string' ? input : input?.url || '';

      const isApiRequest = requestUrl.includes('/api.php') || requestUrl.startsWith('/api.php');
      const isMutating = ['POST', 'PUT', 'PATCH', 'DELETE'].includes(method);

      if (isApiRequest) {
        requestInit.credentials = requestInit.credentials || 'same-origin';

        if (isMutating) {
          const csrfToken = getCsrfToken();
          if (csrfToken && csrfToken !== '{{ csrf_token }}') {
            const headers = new Headers(requestInit.headers || (input instanceof Request ? input.headers : undefined));
            if (!headers.has('X-CSRF-TOKEN')) {
              headers.set('X-CSRF-TOKEN', csrfToken);
            }
            requestInit.headers = headers;
          }
        }
      }

      const response = await originalFetch(input, requestInit);
      if (response.status === 401) {
        localStorage.removeItem('orbitra_user');
        localStorage.removeItem('orbitra_csrf_token');
        setUser(null);
      }
      return response;
    };

    return () => {
      axios.interceptors.request.eject(reqIntercept);
      axios.interceptors.response.eject(mintercept);
      window.fetch = originalFetch; // restore
    };
  }, []);

  // Cross-page navigation for components that don't receive setActiveTab as a
  // prop (Integrations lives inside AdminPage): they dispatch
  // 'orbitra:navigate' with { tab } instead. An optional { sub } rides along
  // for pages with subtabs (notifications: push|telegram, users: profile).
  const [subTabHint, setSubTabHint] = useState(null);
  useEffect(() => {
    const onNavigate = (e) => {
      const tab = e?.detail?.tab;
      if (typeof tab === 'string' && tab) setActiveTab(tab);
      setSubTabHint(typeof e?.detail?.sub === 'string' && e.detail.sub ? e.detail.sub : null);
    };
    window.addEventListener('orbitra:navigate', onNavigate);
    return () => window.removeEventListener('orbitra:navigate', onNavigate);
  }, []);

  // A push-notification tap on an ALREADY-OPEN panel: the service worker
  // postMessages { orbitraNavigate: '/admin.php?tab=conversions' } — switch
  // tabs in place, no reload. Fresh windows go through the ?tab= deep link.
  useEffect(() => {
    const onMessage = (e) => {
      const raw = e?.data?.orbitraNavigate;
      if (typeof raw !== 'string' || !raw) return;
      try {
        const params = new URLSearchParams(raw.split('?')[1] || '');
        const tab = params.get('tab');
        const sub = params.get('sub');
        if (tab && canAccessTab(user, tab)) {
          setActiveTab(normalizeActiveTab(tab));
          setSubTabHint(sub || null);
        }
      } catch { /* not a path we understand — ignore */ }
    };
    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, [user]);

  // Settings → Plugins asks to open a campaign (at an editor tab) or a top tab.
  useEffect(() => {
    const onOpen = (e) => {
      const d = e?.detail || {};
      if (d.id) {
        try { if (d.tab) sessionStorage.setItem('orbitra_campaign_editor_tab', d.tab); } catch { /* private mode */ }
        setEditingCampaignId(d.id);
        setActiveTab('campaign_editor');
      } else if (d.tab && canAccessTab(user, d.tab)) {
        setActiveTab(normalizeActiveTab(d.tab));
      }
    };
    window.addEventListener('orbitra:open-campaign', onOpen);
    return () => window.removeEventListener('orbitra:open-campaign', onOpen);
  }, [user]);

  // The change log of an offer, a landing or a source (row menus, chart
  // flags): one dialog for the whole panel.
  const [changeLogTarget, setChangeLogTarget] = useState(null);
  useEffect(() => {
    const onOpenLog = (e) => {
      const d = e?.detail || {};
      if (d.entityType && d.entityId) setChangeLogTarget({ entityType: d.entityType, entityId: Number(d.entityId), name: d.name || '' });
    };
    window.addEventListener('orbitra:open-change-log', onOpenLog);
    return () => window.removeEventListener('orbitra:open-change-log', onOpenLog);
  }, []);

  // Dashboard data blocks: clicking a row jumps to that entity's settings —
  // the Keitaro habit. Campaigns open the multi-tab editor directly; offers,
  // landings and sources land on their list page with the editor open (the
  // page mounts only after the tab switch, so the target id rides a prop
  // instead of an event). Write access gates the editor: a read-only user
  // gets the plain list page rather than a form every save on would 403.
  const openDashboardEntity = ({ type, id }) => {
    if (!id) return;
    if (type === 'campaign') {
      if (canWriteResource(user, 'campaigns')) {
        setEditingCampaignId(id);
        setActiveTab('campaign_editor');
      } else {
        setActiveTab('campaigns');
      }
      return;
    }
    const tab = { offer: 'offers', landing: 'landings', source: 'sources' }[type];
    if (!tab || !canAccessTab(user, tab)) return;
    if (canWriteResource(user, tab)) setEntityJump({ type, id });
    setActiveTab(tab);
  };

  // Deep link on boot: /?tab=notifications&sub=telegram lands straight on
  // the subtab (notification taps open this URL). Consumed once, then the
  // URL is cleaned so a refresh goes back to the restored tab.
  useEffect(() => {
    if (!user) return undefined;
    const params = new URLSearchParams(window.location.search);
    const tab = params.get('tab');
    if (!tab) return undefined;
    if (tab === 'campaign_editor') {
      const rawId = params.get('campaign_id');
      const cid = rawId ? Number(rawId) : null;
      if (cid && Number.isFinite(cid) && canAccessTab(user, 'campaigns')) {
        setEditingCampaignId(cid);
        setActiveTab('campaign_editor');
      } else if (canAccessTab(user, 'campaigns')) {
        setActiveTab('campaigns');
      }
      window.history.replaceState(window.history.state, '', window.location.pathname + window.location.hash);
      return undefined;
    }
    if (canAccessTab(user, tab)) {
      setActiveTab(normalizeActiveTab(tab));
      const sub = params.get('sub');
      if (sub) setSubTabHint(sub);
    }
    // The hash survives: ?tab=campaigns#report/<id> (a campaign report
    // opened in a new tab) is read by Campaigns on mount.
    window.history.replaceState(window.history.state, '', window.location.pathname + window.location.hash);
    return undefined;
  }, [user]);

  // Global Theme Manager
  useEffect(() => {
    const applyTheme = () => {
      const savedMode = localStorage.getItem('orbitra_mode') || 'light';
      const root = document.documentElement;

      if (['dark', 'green', 'green-dark', 'neon', 'neon-light', 'terminal', 'terminal-light', 'aurora', 'aurora-light', 'cobalt', 'cobalt-dark', 'canary', 'canary-dark', 'parchment', 'parchment-dark', 'indigo', 'indigo-dark', 'custom'].includes(savedMode)) {
        root.setAttribute('data-theme', savedMode);
        root.setAttribute('data-mode', savedMode);
      } else {
        root.removeAttribute('data-theme');
        root.removeAttribute('data-mode');
      }

      if (savedMode === 'custom') {
        const customColorsStr = localStorage.getItem('orbitra_custom_colors');
        let applied = false;
        if (customColorsStr) {
          try {
            applyCustomThemeVars(JSON.parse(customColorsStr), root);
            applied = true;
          } catch { /* a broken stored palette — clearInverseText below resets it */ }
        }
        // A broken/missing palette must not leave a stale inline inverse
        // overriding the theme's own value.
        if (!applied) clearInverseText(root);
      } else {
        root.style.removeProperty('--color-primary');
        root.style.removeProperty('--color-bg-main');
        root.style.removeProperty('--color-bg-card');
        root.style.removeProperty('--color-text-primary');
        root.style.removeProperty('--color-bg-header');
        root.style.removeProperty('--color-text-header');
        clearInverseText(root);
      }
    };

    // Auto mode (the default): the chosen palette's light or dark half
    // follows the OS, live — see utils/themeMode.js.
    syncModeWithPref();
    applyTheme(); // Run on mount

    const media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    const onSystemChange = (e) => {
      if (syncModeWithPref(window.localStorage, e.matches)) {
        window.dispatchEvent(new Event('themeChanged'));
      }
    };
    if (media) {
      if (media.addEventListener) media.addEventListener('change', onSystemChange);
      else if (media.addListener) media.addListener(onSystemChange);
    }

    window.addEventListener('storage', applyTheme);
    window.addEventListener('themeChanged', applyTheme);
    return () => {
      if (media) {
        if (media.removeEventListener) media.removeEventListener('change', onSystemChange);
        else if (media.removeListener) media.removeListener(onSystemChange);
      }
      window.removeEventListener('storage', applyTheme);
      window.removeEventListener('themeChanged', applyTheme);
    };
  }, []);

  const [dashboardPreferences, setDashboardPreferences] = useState(() => {
    const saved = localStorage.getItem('ltt_dash_prefs');
    if (saved) {
      const parsed = JSON.parse(saved);
      // One-time default cleanup: CPC/CPA left the default metric row, but the
      // old default was auto-persisted on first visit. A saved copy still
      // identical to that old default migrates; a customized one is untouched.
      if (Array.isArray(parsed.visible_metrics) && parsed.visible_metrics.join(',') === 'clicks,unique_clicks,conversions,cost,revenue,profit,roi,cpc,cpa') {
        parsed.visible_metrics = [...DEFAULT_METRICS];
      }
      // Same rule for the Recent clicks columns (Keitaro-style default since 1.6.17).
      parsed.click_columns = migrateClickColumns(parsed.click_columns);
      // One-time: the Countries block arrived after these choices were saved.
      // It joins the visible blocks once — hiding it afterwards sticks.
      if (!Array.isArray(parsed.visible_blocks)) {
        parsed.visible_blocks = [...DEFAULT_VISIBLE_BLOCKS];
      } else if (!parsed.blocks_v2 && !parsed.visible_blocks.includes('countries')) {
        parsed.visible_blocks = [...parsed.visible_blocks, 'countries'];
      }
      // Same for the link-checks strip (it renders nothing while the feature is off).
      if (!parsed.blocks_v3 && !parsed.visible_blocks.includes('link_checks')) {
        parsed.visible_blocks = [...parsed.visible_blocks, 'link_checks'];
      }
      parsed.blocks_v3 = true;
      // The tables now follow the order of visible_blocks. Until now it held
      // the order the boxes were ticked in, which nobody saw: start from the
      // order the dashboard showed.
      if (!parsed.blocks_order_v1) {
        parsed.visible_blocks = canonicalBlockOrder(parsed.visible_blocks);
        parsed.blocks_order_v1 = true;
      }
      // The columns of the top 10 tables: what was saved, else the default three.
      if (!Array.isArray(parsed.block_columns) || parsed.block_columns.length === 0) {
        parsed.block_columns = [...DEFAULT_BLOCK_COLUMNS];
      }
      return parsed;
    }
    return {
      visible_metrics: [...DEFAULT_METRICS],
      visible_blocks: [...DEFAULT_VISIBLE_BLOCKS],
      blocks_v2: true,
      blocks_v3: true,
      blocks_order_v1: true,
      block_columns: [...DEFAULT_BLOCK_COLUMNS],
      click_columns: [...DEFAULT_CLICK_COLUMNS]
    };
  });
  const [showSettingsModal, setShowSettingsModal] = useState(false);
  // Which section the settings modal scrolls to: the Recent clicks gear opens it on the columns.
  const [settingsModalSection, setSettingsModalSection] = useState(null);

  useEffect(() => {
    localStorage.setItem('ltt_dash_prefs', JSON.stringify({ ...dashboardPreferences, blocks_v2: true }));
  }, [dashboardPreferences]);

  // Chart selection is independent from card visibility settings and belongs to
  // the signed-in user. An empty array is valid: the user may disable all series.
  useEffect(() => {
    const storageKey = getActiveMetricsStorageKey(user);
    if (!storageKey) return;

    try {
      localStorage.setItem(storageKey, JSON.stringify(activeMetrics));
    } catch {
      // Ignore storage issues (private mode, quota, etc.).
    }
  }, [activeMetrics, user]);

  // Chart colours and line styles follow the profile, not the browser: load
  // them for whoever is signed in (the cached copy is already on screen).
  const chartPrefsUserKey = user?.id ?? user?.username ?? null;
  useEffect(() => {
    if (chartPrefsUserKey === null) return undefined;
    let cancelled = false;
    setChartPrefs(loadCachedChartPrefs(user));
    axios.get(`${API_URL}?action=dashboard_chart_prefs`)
      .then((res) => {
        if (cancelled || res.data?.status !== 'success') return;
        const next = sanitizeChartPrefs(res.data.data);
        setChartPrefs(next);
        cacheChartPrefs(user, next);
      })
      .catch(() => {
        // Offline or an older backend: keep the cached colours.
      });
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [chartPrefsUserKey]);

  const saveChartPrefs = (nextPrefs) => {
    const next = sanitizeChartPrefs(nextPrefs);
    setChartPrefs(next);
    cacheChartPrefs(user, next);
    axios.post(`${API_URL}?action=dashboard_chart_prefs`, next).catch((error) => {
      if (error?.response?.status !== 401) {
        console.error('Error saving chart colours:', error);
      }
    });
  };

  // The chart draws exactly the cards the user can see: a series whose card is
  // hidden in dashboard settings (or by finance permissions) has no card to click
  // it off, so it must not linger on the chart. Clicking a visible card still
  // toggles its line on and off.
  const visibleCardMetrics = Array.isArray(dashboardPreferences?.visible_metrics)
    ? dashboardPreferences.visible_metrics
    : null;
  const chartFinanceVis = financeVisibility(user);
  const chartSeries = activeMetrics.filter(metric =>
    (!visibleCardMetrics || visibleCardMetrics.includes(metric))
    && !financeHiddenMetric(metric, chartFinanceVis)
  );

  // Saving dashboard settings: a chartable metric that was just switched on in
  // settings also appears on the chart — what you pick there is what you see.
  const saveDashboardPreferences = (nextPrefs) => {
    const before = new Set(dashboardPreferences?.visible_metrics || []);
    const added = (nextPrefs?.visible_metrics || [])
      .filter(metric => !before.has(metric) && CHART_METRICS.has(metric));
    if (added.length > 0) {
      setActiveMetrics(prev => [...new Set([...prev, ...added])]);
    }
    setDashboardPreferences(nextPrefs);
  };

  // Dashboard polling guard. On a big database one round of the eight dashboard
  // queries can take longer than the 15s poll; without this the ticks stacked
  // up, each tick adding eight more queries to the same SQLite file. A poll
  // tick is skipped while a round is in flight; an explicit fetch (filter
  // change, refresh after a save) cancels the old round, and only the newest
  // round may write its results into state.
  const fetchSeqRef = useRef(0);
  const fetchInFlightRef = useRef(null);

  // Children get this as refreshData and may call it with anything (an event,
  // null) — only a literal { poll: true } marks a poll tick.
  const fetchData = async (fetchOptions) => {
    const poll = fetchOptions?.poll === true;
    if (poll && fetchInFlightRef.current) return;
    if (fetchInFlightRef.current) fetchInFlightRef.current.abort();
    const controller = new AbortController();
    fetchInFlightRef.current = controller;
    const seq = ++fetchSeqRef.current;
    const isCurrent = () => seq === fetchSeqRef.current;
    const opts = { signal: controller.signal };
    try {
      // Build query string for dashboard filters
      const params = new URLSearchParams();
      if (dashboardFilters.campaign_id) params.append('campaign_id', dashboardFilters.campaign_id);
      if (dashboardFilters.date_range) params.append('date_range', dashboardFilters.date_range);
      if (dashboardFilters.date_range === 'custom' && dashboardFilters.custom_from && dashboardFilters.custom_to) {
        // format as YYYY-MM-DD
        const fDate = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
        params.append('custom_from', fDate(dashboardFilters.custom_from));
        params.append('custom_to', fDate(dashboardFilters.custom_to));
      }
      // The date-range picker persists its timezone here; the API shifts every
      // date condition by it, so without this param the selector was decorative.
      if (dashboardTimezone) params.append('timezone', dashboardTimezone);

      const pStr = params.toString() ? `&${params.toString()}` : '';

      const requests = [
        axios.get(`${API_URL}?action=metrics${pStr}`, opts),
        axios.get(`${API_URL}?action=chart${pStr}`, opts),
        axios.get(`${API_URL}?action=campaigns${pStr}`, opts).catch(err => ({ ok: false, error: err })), // Removed limit=10 to show all
        axios.get(`${API_URL}?action=offers${pStr}`, opts).catch(err => ({ ok: false, error: err })),
        axios.get(`${API_URL}?action=logs${pStr}&dashboard=true&per_page=20`, opts).catch(err => ({ ok: false, error: err })),
        axios.get(`${API_URL}?action=landings${pStr}`, opts).catch(err => ({ ok: false, error: err })),
        axios.get(`${API_URL}?action=traffic_sources${pStr}`, opts).catch(err => ({ ok: false, error: err }))
      ];
      // The Countries block costs one more aggregate per poll — asked for only
      // while the block is on screen.
      requests.push(dashboardPreferences.visible_blocks?.includes('countries')
        ? axios.get(`${API_URL}?action=top_countries${pStr}`, opts).catch(err => ({ ok: false, error: err }))
        : Promise.resolve(null));

      const [resMetrics, resChart, resCampaigns, resOffers, resLogs, resLandings, resSources, resCountries] = await Promise.all(requests);
      // A newer round (other filters) started meanwhile: its data wins.
      if (!isCurrent()) return;

      if (resMetrics.data.status === 'success') {
        setMetrics(resMetrics.data.data);
        if (resMetrics.data.server_time) {
          setServerTime(resMetrics.data.server_time);
        }
        setStatsSeam(resMetrics.data.stats_seam || null);
      }
      if (resChart.data.status === 'success') setChartData(resChart.data.data);
      // A 403 means the signed-in user's resource scope is 'none' (the tab is
      // hidden too) — degrade to an empty list instead of failing the whole
      // dashboard load.
      if (resCampaigns.data?.status === 'success') setCampaigns(resCampaigns.data.data || []);
      if (resOffers.data?.status === 'success') setOffers(resOffers.data.data || []);
      if (resLogs.data?.status === 'success') setLogs(resLogs.data.data || []);
      if (resLandings.data?.status === 'success') setLandings(resLandings.data.data || []);
      if (resSources.data?.status === 'success') setSources(resSources.data.data || []);
      if (resCountries?.data?.status === 'success') setTopCountries(resCountries.data.data || []);
    } catch (error) {
      if (!axios.isCancel(error) && isCurrent() && error?.response?.status !== 401) {
        console.error("Error fetching data:", error);
      }
    } finally {
      if (isCurrent()) {
        fetchInFlightRef.current = null;
        setLoading(false);
      }
    }
  };

  useEffect(() => {
    if (!user) return;
    fetchData();
    // Only the dashboard renders this data. Polling on every tab fired seven
    // requests per 10s at the single SQLite writer (~60k/day, queued behind
    // the crons — the real cause of "reports are slow"). The interval is
    // dashboard-scoped, 15s, and silent while the tab is hidden; the initial
    // fetch still runs per tab change — a burst, not a stream.
    if (activeTab !== 'dashboard') return;
    const interval = setInterval(() => {
      if (!document.hidden) fetchData({ poll: true });
    }, 15000);
    return () => clearInterval(interval);
    // dashboardTimezone: the dashboard's own numbers are bucketed by it server-side,
    // so a timezone change has to refetch, not just relabel.
    // visible_blocks: switching the Countries block on fetches it at once, not on the next poll.
  }, [user, dashboardFilters, dashboardTimezone, activeTab, dashboardPreferences.visible_blocks]);

  // Fetch global settings (e.g., default currency) once per session, and
  // again whenever they are saved: Settings → General announces that with
  // 'orbitra:global-settings-changed', so a new currency reaches the money
  // cells and the charts without a reload.
  useEffect(() => {
    const fetchGlobalSettings = async () => {
      try {
        const res = await axios.get(`${API_URL}?action=global_settings`);
        if (res?.data?.status === 'success' && res?.data?.data) {
          setGlobalSettings(prev => ({ ...prev, ...res.data.data }));
          // Amounts across the panel follow the configured currency code
          // (RUB → ₽, EUR → €, ...) instead of the hard-coded "$".
          setCurrencySymbol(res.data.data.currency);
        }
      } catch {
        // ignore
      }
    };
    if (user) {
      fetchGlobalSettings();
    }
    window.addEventListener('orbitra:global-settings-changed', fetchGlobalSettings);
    return () => window.removeEventListener('orbitra:global-settings-changed', fetchGlobalSettings);
  }, [user]);

  // Check for updates on mount.
  //
  // check_update reaches raw.githubusercontent over a synchronous cURL, which
  // holds a PHP-FPM worker for the round trip. The "notify me about new
  // versions" toggle used to hide only the banner — the request fired either
  // way, so an unreachable GitHub cost a worker and a wait for a feature the
  // operator had switched off. Off now means no call at all, and the effect
  // depends on the flag so flipping it takes effect immediately rather than at
  // the next reload. The response itself is cached server-side (1h for a good
  // answer, 10min for a failed one), so a mount is normally free.
  const updateNotify = globalSettings.update_notify;
  useEffect(() => {
    const checkUpdate = async () => {
      try {
        const res = await axios.get(`${API_URL}?action=check_update`);
        if (res.data.status === 'success' && res.data.data.update_available) {
          // Version-scoped dismissal: silencing 1.3.x must not silence 1.3.y
          setDismissUpdate(localStorage.getItem('orbitra_update_dismissed') === res.data.data.latest_version);
          setUpdateAvailable(res.data.data);
        }
      } catch {
        // Silently fail
      }
    };
    // undefined means global_settings has not answered yet: wait for it rather
    // than firing the request the toggle may be about to forbid.
    if (user && updateNotify === '1') {
      checkUpdate();
    }
  }, [user, updateNotify]);

  // Worker health. Polled slowly — this answers "is the cron installed", which does
  // not change minute to minute.
  useEffect(() => {
    const checkWorkers = async () => {
      try {
        const res = await axios.get(`${API_URL}?action=worker_health`);
        if (res.data.status === 'success') {
          setWorkerHealth(res.data.data);
        }
      } catch {
        // Silently fail — a health check must never block the panel.
      }
    };
    if (user) {
      checkWorkers();
      const interval = setInterval(checkWorkers, 300000);
      return () => clearInterval(interval);
    }
  }, [user]);

  // Check if setup is needed on mount
  useEffect(() => {
    const checkSetup = async () => {
      try {
        const res = await axios.get(`${API_URL}?action=check_setup`);
        if (res.data.status === 'success') {
          setNeedsSetup(res.data.needs_setup);
        } else {
          setNeedsSetup(false);
        }
      } catch {
        setNeedsSetup(false);
      }
    };
    checkSetup();
  }, []);

  const handleLogin = (userData) => {
    localStorage.setItem('orbitra_user', JSON.stringify(userData));
    adoptProfileTimezone(userData?.timezone);
    setActiveMetrics(loadActiveMetrics(userData));
    setUser(userData);
    // The language provider and the week-start helper sit above the app and
    // follow the profile only on this event. A login does not reload the
    // page, so without it the interface stays in the browser language until
    // the first reload.
    window.dispatchEvent(new Event('userUpdated'));
  };

  const handleLogout = () => {
    localStorage.removeItem('orbitra_user');
    localStorage.removeItem(ACTIVE_TAB_STORAGE_KEY);
    try {
      sessionStorage.removeItem(SESSION_TAB_KEY);
      sessionStorage.removeItem(SESSION_CAMPAIGN_KEY);
    } catch { /* storage unavailable */ }
    setUser(null);
  };

  // Persist the current tab so a full page refresh returns the user to the same place.
  useEffect(() => {
    if (!user) return;
    try {
      if (activeTab === 'campaign_editor') {
        // A saved campaign's editor reopens on refresh; an unsaved new one
        // cannot, so that tab falls back to the list.
        if (editingCampaignId) {
          sessionStorage.setItem(SESSION_TAB_KEY, 'campaign_editor');
          sessionStorage.setItem(SESSION_CAMPAIGN_KEY, String(editingCampaignId));
        } else {
          sessionStorage.setItem(SESSION_TAB_KEY, 'campaigns');
        }
        return;
      }
      const tab = normalizeActiveTab(activeTab);
      sessionStorage.setItem(SESSION_TAB_KEY, tab);
      sessionStorage.removeItem(SESSION_CAMPAIGN_KEY);
      localStorage.setItem(ACTIVE_TAB_STORAGE_KEY, tab);
    } catch {
      // Ignore storage issues (private mode, quota, etc.)
    }
  }, [activeTab, editingCampaignId, user]);

  // Browser history per section. The panel switches sections in React state,
  // so without entries of its own a browser Back — on iPhone, the edge swipe
  // people make while flipping between sections — left the panel entirely
  // and landed on a blank page that only a reload got out of. Every section
  // change now pushes an entry and popstate restores the section from it.
  //
  // useLayoutEffect, not useEffect: it must run before CampaignEditor's own
  // mount effect, which pushes an entry unless the current one already
  // carries its 'orbitraCampaignEditor' flag — ours does, so the editor gets
  // exactly one entry. A change within the same section (a new campaign
  // getting its id on save) replaces instead of pushing.
  const activeTabRef = useRef(activeTab);
  activeTabRef.current = activeTab;
  // Section Back is heading to while the campaign editor closes itself
  // (after its unsaved-changes guard) through onClose.
  const historyPopTargetRef = useRef(null);
  useLayoutEffect(() => {
    if (!user) return;
    try {
      const st = window.history.state || {};
      const cid = activeTab === 'campaign_editor' ? (editingCampaignId ?? null) : null;
      if (st[HISTORY_TAB_KEY] === activeTab && (st.orbitraCampaignId ?? null) === cid) return;
      const entry = { [HISTORY_TAB_KEY]: activeTab, orbitraCampaignId: cid };
      if (activeTab === 'campaign_editor') entry.orbitraCampaignEditor = true;
      if (!st[HISTORY_TAB_KEY]) {
        // First section of this page load: tag the entry we are on.
        window.history.replaceState({ ...st, ...entry }, '');
      } else if (st[HISTORY_TAB_KEY] === activeTab) {
        window.history.replaceState(entry, '');
      } else {
        window.history.pushState(entry, '');
      }
    } catch { /* history API unavailable — sections still switch */ }
  }, [activeTab, editingCampaignId, user]);

  useEffect(() => {
    if (!user) return undefined;
    const onPopState = (e) => {
      const st = e.state;
      const tab = st && typeof st[HISTORY_TAB_KEY] === 'string' ? st[HISTORY_TAB_KEY] : null;
      if (!tab) return;
      if (activeTabRef.current === 'campaign_editor' && tab !== 'campaign_editor') {
        // Leaving the editor: its own popstate listener (registered after
        // this one) runs the unsaved-changes guard and closes through
        // onClose, which lands on this section.
        historyPopTargetRef.current = tab;
        return;
      }
      if (tab === 'campaign_editor') {
        const cid = Number(st.orbitraCampaignId);
        if (cid > 0) {
          setEditingCampaignId(cid);
          setActiveTab('campaign_editor');
        } else {
          // An unsaved new campaign cannot be reopened — show the list and
          // retag the entry so it is not pushed a second time.
          window.history.replaceState({ [HISTORY_TAB_KEY]: 'campaigns', orbitraCampaignId: null }, '');
          setActiveTab('campaigns');
        }
        return;
      }
      setActiveTab(normalizeActiveTab(tab));
    };
    window.addEventListener('popstate', onPopState);
    return () => window.removeEventListener('popstate', onPopState);
  }, [user]);

  // Route guard: keep the user away from tabs they cannot open — admin-only
  // gear sections, gear entries tied to a revoked resource, or a permission
  // key set to 'none' (restored from localStorage or a stale link).
  useEffect(() => {
    if (!user) return;
    if (!canAccessTab(user, activeTab)) {
      setActiveTab(firstAllowedTab(user));
    }
  }, [activeTab, user]);

  // Boot handover. #ob-boot is the pre-paint screen in index.html, outside
  // #root: it covers the viewport from raw HTML while the bundle fetches and
  // parses. Once this tree has rendered its own copy of the same markup (the
  // inline boot below), fade the fixed one out and drop it — identical
  // classes, so there is no flash at handover. If the bundle dies before this
  // runs, the boot screen simply stays, which is the honest state.
  useEffect(() => {
    if (needsSetup === null) return;
    const el = document.getElementById('ob-boot');
    if (!el) return;
    el.classList.add('ob-boot--fading');
    setTimeout(() => el.remove(), 240);
  }, [needsSetup]);

  // Show loading while checking setup. Same markup as #ob-boot in index.html
  // on purpose — the pre-mount screen and this one are pixel-identical.
  // Change one, change both.
  if (needsSetup === null) {
    return (
      <div className="ob-boot ob-boot--inline" role="status" aria-live="polite">
        <div className="ob-boot-orbit"><span className="ob-boot-dot"></span></div>
        <div className="ob-boot-mark">Orbitra<span className="ob-boot-tld">.link</span></div>
        <div className="ob-boot-bar"><span></span></div>
        <div className="ob-boot-caption">LOADING</div>
      </div>
    );
  }

  // Show setup wizard if no users exist
  if (needsSetup === true) {
    return <SetupWizard onComplete={() => setNeedsSetup(false)} />;
  }

  if (!user) {
    return <Login onLogin={handleLogin} />;
  }

  return (
    <div className="min-h-screen relative pb-10">
      <Navbar activeTab={activeTab} setActiveTab={setActiveTab} user={user} onLogout={handleLogout} />
      {changeLogTarget && (
        <ChangeLogModal
          entityType={changeLogTarget.entityType}
          entityId={changeLogTarget.entityId}
          name={changeLogTarget.name}
          onClose={() => setChangeLogTarget(null)}
        />
      )}
      {/* 84px of top padding below 480px: the navbar shrinks to 48px there,
          pt-32 (128px) strands the page title in empty space. overflow-x clip
          (not hidden): hidden would make <main> a scroll container and break
          sticky table headers — clip only stops one wide child from dragging
          the viewport sideways. */}
      <main className="pt-32 max-[480px]:pt-[84px] px-4 md:px-6 w-full mx-auto [overflow-x:clip]">
        {loading ? (
          <div className="flex items-center justify-center h-64">
            <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-[var(--color-primary)]"></div>
          </div>
        ) : (
          <>
            {/* CRM and LeadForge carry their own hero headers with actions —
                rendering this generic h1 on top duplicated the title twice. */}
            {!['leadforge', 'crm'].includes(activeTab) && (
            <div className="flex justify-between items-center mb-2">
              <h1 className="text-2xl font-bold" style={{ color: 'var(--color-text-primary)' }}>
                {activeTab === 'dashboard' && t('app.dashboard')}
                {activeTab === 'domains' && t('app.domains')}
                {activeTab === 'backorder' && t('app.backorder')}
                {activeTab === 'campaigns' && t('app.campaigns')}
                {activeTab === 'offers' && t('app.offers')}
                {activeTab === 'sources' && t('app.sources')}
                {activeTab === 'networks' && t('app.networks')}
                {activeTab === 'conversions' && t('app.conversions')}
                {activeTab === 'postback' && t('app.postback')}
                {activeTab === 'landings' && t('app.landings')}
                {activeTab === 'simulation' && t('app.simulation')}
                {activeTab === 'leadforge' && (t('leadforge.title') || 'LeadForge')}
                {activeTab === 'crm' && (t('crm.title') || 'CRM')}
              </h1>
              {activeTab === 'dashboard' && (
                <div className="text-sm hidden md:block" style={{ color: 'var(--color-text-secondary)' }}>
                  {t('app.updated')} {serverTime ? formatDateTime(serverTime) : new Date().toLocaleTimeString(undefined, hourCycleOptions())}
                  {statsSeam?.tz_rounding === 'nearest_hour' && (
                    <span className="text-xs text-[var(--color-text-secondary)] ml-2">· {t('dashboard.seamHourRounding')}</span>
                  )}
                </div>
              )}
            </div>
            )}

            {/* Update Available Banner */}
            {updateAvailable && !dismissUpdate && (
              <div className="mb-4 bg-[var(--color-warning-bg)] border border-[var(--color-warning-border)] rounded-lg p-4 flex items-center justify-between">
                <div
                  role="button"
                  tabIndex={0}
                  onClick={() => setActiveTab('admin_update')}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                      e.preventDefault();
                      setActiveTab('admin_update');
                    }
                  }}
                  className="flex items-center gap-3 cursor-pointer"
                >
                  <AlertCircle className="w-6 h-6 text-[var(--color-warning)]" />
                  <div>
                    <span className="font-medium text-[var(--color-text-primary)]">{t('app.updateAvailable')}</span>
                    <span className="text-[var(--color-text-secondary)] ml-2">{t('app.updateDesc').replace('{version}', updateAvailable.latest_version)}</span>
                  </div>
                </div>
                <button
                  onClick={() => {
                    setDismissUpdate(true);
                    localStorage.setItem('orbitra_update_dismissed', updateAvailable.latest_version || '');
                  }}
                  aria-label={t('common.close')}
                  className="p-1 hover:bg-[var(--color-bg-hover)] rounded"
                >
                  <X className="w-5 h-5 text-[var(--color-warning)]" />
                </button>
              </div>
            )}

            {/* Geo databases missing — a fresh install has none, and empty
                country columns read as "cloaking is broken" */}
            <GeoDbBanner />

            {/* One-time offer to switch the browser check on (installs upgraded
                to schema 77 start with it off) — admins only */}
            {user?.role === 'admin' && (
              <BrowserCheckBanner onOpenSettings={() => {
                try { sessionStorage.setItem('orbitra_settings_tab', 'bots'); } catch { /* private mode */ }
                setActiveTab('admin_settings');
                window.dispatchEvent(new CustomEvent('orbitra:settings-tab', { detail: { tab: 'bots' } }));
              }} />
            )}

            {/* One-time root step after an update (cli/server_setup.sh) — admins only */}
            {user?.role === 'admin' && activeTab !== 'admin_update' && (
              <ServerSetupBanner onNavigate={() => setActiveTab('admin_update')} />
            )}

            {/* Background worker warnings — see worker_health in api.php */}
            {workerHealth && !workerHealth.healthy && !dismissWorkerHealth && (
              <div className="mb-4 bg-[var(--color-warning-bg)] border border-[var(--color-warning-border)] rounded-lg p-4 flex items-start justify-between gap-3">
                <div className="flex items-start gap-3">
                  <AlertCircle className="w-6 h-6 text-[var(--color-warning)] flex-shrink-0" />
                  <div>
                    <span className="font-medium text-[var(--color-text-primary)]">{t('workerHealth.title')}</span>
                    <ul className="mt-1 space-y-0.5">
                      {workerHealth.issues.map((issue, i) => (
                        <li key={i} className="text-[var(--color-text-secondary)] text-sm">
                          {t(`workerHealth.${issue.key}`)
                            .replace('{count}', issue.count ?? 0)
                            .replace('{minutes}', issue.minutes ?? 0)
                            .replace('{statuses}', (issue.statuses || []).join(', '))}
                        </li>
                      ))}
                    </ul>
                  </div>
                </div>
                <button
                  onClick={() => setDismissWorkerHealth(true)}
                  aria-label={t('common.close')}
                  className="p-1 hover:bg-[var(--color-bg-hover)] rounded flex-shrink-0"
                >
                  <X className="w-5 h-5 text-[var(--color-warning)]" />
                </button>
              </div>
            )}

            {activeTab === 'dashboard' && (
              <>
                <DashboardHeader
                  filters={dashboardFilters}
                  setFilters={setDashboardFilters}
                  campaigns={campaigns}
                  onOpenSettings={() => { setSettingsModalSection(null); setShowSettingsModal(true); }}
                />
                <StatCards metrics={metrics} preferences={dashboardPreferences} activeMetrics={activeMetrics} setActiveMetrics={setActiveMetrics} chartMetrics={CHART_METRICS} chartPrefs={chartPrefs} user={user} />
                {dashboardPreferences.visible_blocks?.includes('link_checks') && (
                    <LinkChecksBlock summary={linkChecksSummary} />
                )}
                <MainChart chartData={chartData} activeMetrics={chartSeries} currency={globalSettings.currency || 'USD'} chartPrefs={chartPrefs} changeQuery={{ campaignIds: dashboardFilters.campaign_id ? [Number(dashboardFilters.campaign_id)] : null, timezone: dashboardTimezone || '' }} />
                <DataTables
                  campaigns={campaigns}
                  offers={offers}
                  landings={landings}
                  sources={sources}
                  countries={topCountries}
                  preferences={dashboardPreferences}
                  onOpenEntity={openDashboardEntity}
                  user={user}
                />
                <RecentClicks
                  logs={logs}
                  preferences={dashboardPreferences}
                  setPreferences={setDashboardPreferences}
                  onShowAll={() => setActiveTab('logs')}
                  onOpenSettings={() => { setSettingsModalSection('click_columns'); setShowSettingsModal(true); }}
                />
              </>
            )}

            <Suspense fallback={<PageChunkSpinner />}>
            {activeTab === 'domains' && (
              <Domains campaigns={campaigns} user={user} />
            )}

            {activeTab === 'backorder' && (
              <BackorderDomains
                onOpenAutomation={() => {
                  localStorage.setItem('orbitra_settings_tab', 'automation');
                  setActiveTab('admin_settings');
                }}
              />
            )}

            {activeTab === 'campaigns' && (
              <Campaigns
                campaigns={campaigns}
                refreshData={fetchData}
                setActiveTab={setActiveTab}
                setEditingCampaignId={setEditingCampaignId}
                user={user}
              />
            )}

            {activeTab === 'landings' && (
              <Landings
                landings={landings}
                refreshData={fetchData}
                user={user}
                autoOpenId={entityJump?.type === 'landing' ? entityJump.id : null}
                onAutoOpenHandled={() => setEntityJump(null)}
              />
            )}

            {activeTab === 'offers' && (
              <Offers
                offers={offers}
                refreshData={fetchData}
                user={user}
                autoOpenId={entityJump?.type === 'offer' ? entityJump.id : null}
                onAutoOpenHandled={() => setEntityJump(null)}
              />
            )}

            {activeTab === 'media' && (
              <GalleryPage user={user} />
            )}

            {activeTab === 'push' && (
              <PushBasePage user={user} />
            )}

            {activeTab === 'notifications' && (
              <NotificationsPage user={user} subTabHint={subTabHint} />
            )}

            {activeTab === 'sources' && (
              <TrafficSources
                refreshData={fetchData}
                user={user}
                autoOpenId={entityJump?.type === 'source' ? entityJump.id : null}
                onAutoOpenHandled={() => setEntityJump(null)}
              />
            )}

            {activeTab === 'networks' && (
              <AffiliateNetworks user={user} />
            )}

            {activeTab === 'conversions' && (
              <ConversionsLog />
            )}

            {activeTab === 'trends' && (
              <TrendsPage
                user={user}
                chartPrefs={chartPrefs}
                currency={globalSettings.currency || 'USD'}
              />
            )}

            {activeTab === 'postback' && (
              <PostbackSettings />
            )}

            {activeTab === 'simulation' && (
              <TrafficSimulation />
            )}

            {activeTab === 'leadforge' && (
              <LeadForgePage
                setActiveTab={setActiveTab}
                refreshData={fetchData}
              />
            )}

            {activeTab === 'crm' && (
              <CRMPage
                setActiveTab={setActiveTab}
                user={user}
              />
            )}

            {activeTab === 'campaign_editor' && (
              <CampaignEditor
                campaignId={editingCampaignId}
                onClose={(saved) => {
                  // Closed by browser Back / iOS swipe: land on the section
                  // that Back went to, not always the campaign list.
                  const target = historyPopTargetRef.current;
                  historyPopTargetRef.current = null;
                  const st = window.history.state;
                  const backTo = target && st?.[HISTORY_TAB_KEY] === target && !st?.orbitraCampaignEditor ? target : null;
                  setActiveTab(backTo ? normalizeActiveTab(backTo) : 'campaigns');
                  if (saved) fetchData();
                }}
              />
            )}

            {/* Admin Pages */}
            {activeTab === 'logs' ? (
              <AdminPage page="admin_logs" />
            ) : activeTab.startsWith('admin_') && (
              <AdminPage page={activeTab} user={user} subTabHint={activeTab === 'admin_users' ? subTabHint : null} />
            )}
            </Suspense>

            {showSettingsModal && (
              <DashboardSettingsModal
                preferences={dashboardPreferences}
                user={user}
                setPreferences={saveDashboardPreferences}
                chartPrefs={chartPrefs}
                onSaveChartPrefs={saveChartPrefs}
                initialSection={settingsModalSection}
                onClose={() => setShowSettingsModal(false)}
              />
            )}
          </>
        )}
      </main>
      {/* Built-in AI assistant: a floating button on every page; without a
          key it opens on the setup step instead of hiding. */}
      {!loading && (
        <Suspense fallback={null}>
          <AiAssistant user={user} />
        </Suspense>
      )}
    </div>
  );
}

export default App;
