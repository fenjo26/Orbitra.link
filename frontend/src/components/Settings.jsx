import React, { useEffect, useState } from 'react';
import { Settings as SettingsIcon, ShieldBan, RefreshCw, BarChart2, HardDrive, Shield, Clock } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';

import GeneralSettings from './GeneralSettings';
import BotSettings from './BotSettings';
import ConversionTypesSettings from './ConversionTypesSettings';
import CustomMetricsSettings from './CustomMetricsSettings';
import AutomationSettings from './AutomationSettings';
import SystemSettings from './SystemSettings';
import PrivacySettings from './PrivacySettings';

class TabErrorBoundary extends React.Component {
    constructor(props) {
        super(props);
        this.state = { hasError: false, error: null };
    }
    static getDerivedStateFromError(error) {
        return { hasError: true, error };
    }
    componentDidCatch(error, info) {
        console.error('[Settings tab crash]', error, info);
    }
    componentDidUpdate(prevProps) {
        if (prevProps.tabKey !== this.props.tabKey) {
            this.setState({ hasError: false, error: null });
        }
    }
    render() {
        if (this.state.hasError) {
            return (
                <div className="page-card" style={{ color: '#b91c1c' }}>
                    <h3 style={{ margin: '0 0 8px' }}>⚠ Render Error (v3)</h3>
                    <pre style={{ whiteSpace: 'pre-wrap', fontSize: 13, background: '#fef2f2', padding: 12, borderRadius: 6 }}>
                        {String(this.state.error)}
                    </pre>
                    <button className="btn btn-secondary" style={{ marginTop: 12 }}
                        onClick={() => this.setState({ hasError: false, error: null })}>
                        Retry
                    </button>
                </div>
            );
        }
        return this.props.children;
    }
}

const Settings = () => {
    const { t } = useLanguage();
    // "Read more" on the browser-check banner opens straight at Bot protection.
    const [activeTab, setActiveTab] = useState(() => {
        try {
            const hint = sessionStorage.getItem('orbitra_settings_tab');
            if (hint) { sessionStorage.removeItem('orbitra_settings_tab'); return hint; }
        } catch { /* private mode */ }
        return 'general';
    });
    useEffect(() => {
        const onTab = (e) => { if (e?.detail?.tab) setActiveTab(e.detail.tab); };
        window.addEventListener('orbitra:settings-tab', onTab);
        return () => window.removeEventListener('orbitra:settings-tab', onTab);
    }, []);

    const tabs = [
        { id: 'general', title: t('settings.general'), icon: SettingsIcon, component: GeneralSettings },
        { id: 'bots', title: t('settings.bots'), icon: ShieldBan, component: BotSettings },
        { id: 'conversions', title: t('settings.conversionTypes'), icon: RefreshCw, component: ConversionTypesSettings },
        { id: 'metrics', title: t('settings.customMetrics'), icon: BarChart2, component: CustomMetricsSettings },
        { id: 'automation', title: t('settings.automation'), icon: Clock, component: AutomationSettings },
        { id: 'system', title: t('settings.system'), icon: HardDrive, component: SystemSettings },
        { id: 'privacy', title: t('settings.privacy'), icon: Shield, component: PrivacySettings },
    ];

    const activeTabObj = tabs.find(t => t.id === activeTab) || tabs[0];
    const ActiveComponent = activeTabObj.component;

    useEffect(() => {
        // Allow other pages to request a specific settings tab (e.g. Backorder -> Automation).
        const requested = localStorage.getItem('orbitra_settings_tab') || '';
        if (!requested) return;
        if (tabs.some(x => x.id === requested)) {
            setActiveTab(requested);
        }
        localStorage.removeItem('orbitra_settings_tab');
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return (
        <div className="space-y-4">
            {/* The same tab strip as in Analytics; every tab titles itself. */}
            <div
                role="tablist"
                aria-label={t('admin.settings')}
                className="flex flex-wrap items-center gap-1 p-1 rounded-2xl"
                style={{ background: 'var(--color-bg-soft)', width: 'fit-content', maxWidth: '100%' }}
            >
                {tabs.map(tab => {
                    const isActive = activeTabObj.id === tab.id;
                    return (
                        <button
                            key={tab.id}
                            type="button"
                            role="tab"
                            aria-selected={isActive}
                            onClick={() => setActiveTab(tab.id)}
                            className="btn btn-sm"
                            style={isActive
                                ? { backgroundColor: 'var(--color-primary)', color: 'var(--color-text-inverse)' }
                                : { background: 'transparent', color: 'var(--color-text-secondary)', boxShadow: 'none' }}
                        >
                            {React.createElement(tab.icon, { className: 'w-4 h-4' })}{tab.title}
                        </button>
                    );
                })}
            </div>
            <TabErrorBoundary tabKey={activeTab}>
                <ActiveComponent />
            </TabErrorBoundary>
        </div>
    );
};

export default Settings;
