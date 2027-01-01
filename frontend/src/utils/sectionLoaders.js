// Where each panel section's code lives, keyed by its tab id. The lazy
// components (App.jsx, AdminPage.jsx) and the menu's hover prefetch share these
// functions, so a prefetched section is exactly the chunk a click would load.
// Only code is fetched ahead: a section asks the API for data when it opens.
export const sectionLoaders = {
    domains: () => import('../components/Domains'),
    backorder: () => import('../components/BackorderDomains'),
    campaigns: () => import('../components/Campaigns'),
    simulation: () => import('../components/TrafficSimulation'),
    landings: () => import('../components/Landings'),
    offers: () => import('../components/Offers'),
    sources: () => import('../components/TrafficSources'),
    conversions: () => import('../components/ConversionsLog'),
    postback: () => import('../components/PostbackSettings'),
    networks: () => import('../components/AffiliateNetworks'),
    trends: () => import('../components/TrendsPage'),
    leadforge: () => import('../components/LeadForgePage'),
    crm: () => import('../components/CRMPage'),
    media: () => import('../components/GalleryPage'),
    push: () => import('../components/PushBasePage'),
    notifications: () => import('../components/NotificationsPage'),
};

// The admin sections: AdminPage is only their frame (title, icon).
export const adminFrameLoader = () => import('../components/AdminPage');
export const adminSectionLoaders = {
    admin_users: () => import('../components/UsersPage'),
    admin_branding: () => import('../components/BrandingPage'),
    admin_geo_profiles: () => import('../components/GeoProfilesPage'),
    admin_settings: () => import('../components/Settings'),
    admin_integrations: () => import('../components/IntegrationsPage'),
    admin_mcp: () => import('../components/McpPage'),
    admin_logs: () => import('../components/LogsPage'),
    admin_archive: () => import('../components/ArchivePage'),
    admin_geo_dbs: () => import('../components/GeoDBPage'),
    admin_migrations: () => import('../components/MigrationsPage'),
    admin_update: () => import('../components/UpdatePage'),
    admin_aggregator: () => import('../components/AggregatorPage'),
    admin_feedback: () => import('../components/FeedbackPage'),
};
