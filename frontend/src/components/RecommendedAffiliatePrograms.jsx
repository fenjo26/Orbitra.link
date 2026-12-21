import React, { useState } from 'react';
import { ArrowUpRight, ChevronDown, Sparkles } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';

const programs = [
    {
        id: 'mapgroup',
        name: 'MapGroup',
        url: 'https://mapgroup.affise.com/v2/sign/up?ref=15',
        logo: '/partners/mapgroup-logo.png',
        width: 200,
        height: 52,
        tagKey: 'recommendedPrograms.mapgroupTag',
        descKey: 'recommendedPrograms.mapgroupDesc',
    },
    {
        id: 'travelpayouts',
        name: 'Travelpayouts',
        url: 'https://www.travelpayouts.com/?marker=764046',
        logo: '/partners/travelpayouts-logo.svg',
        width: 203,
        height: 36,
        tagKey: 'recommendedPrograms.travelpayoutsTag',
        descKey: 'recommendedPrograms.travelpayoutsDesc',
    },
    {
        id: 'advertise-net',
        name: 'Advertise.net',
        url: 'https://advertise.net/?ref=155178#signup',
        logo: '/partners/advertise-net-logo.png',
        width: 200,
        height: 125,
        tagKey: 'recommendedPrograms.advertisenetTag',
        descKey: 'recommendedPrograms.advertisenetDesc',
    },
    {
        id: 'pinup-partners',
        name: 'PIN-UP Partners',
        url: 'https://partners-pu.com/?referral=pexd87k3n1',
        logo: '/partners/pinup-partners-logo.svg',
        width: 648,
        height: 252,
        tagKey: 'recommendedPrograms.pinupTag',
        descKey: 'recommendedPrograms.pinupDesc',
    },
];

const COLLAPSED_KEY = 'recommended_programs_collapsed';

const readCollapsed = () => {
    try { return localStorage.getItem(COLLAPSED_KEY) === '1'; } catch { return false; }
};

const RecommendedAffiliatePrograms = () => {
    const { t } = useLanguage();
    const [collapsed, setCollapsed] = useState(readCollapsed);

    const toggle = () => {
        const next = !collapsed;
        setCollapsed(next);
        try { localStorage.setItem(COLLAPSED_KEY, next ? '1' : '0'); } catch { /* private mode */ }
    };

    return (
        <section
            aria-labelledby="recommended-affiliate-programs-title"
            className="page-card relative overflow-hidden"
            style={{
                padding: collapsed ? '14px 22px' : '22px',
                background: 'linear-gradient(135deg, var(--color-bg-card) 0%, var(--color-bg-soft) 100%)',
                border: '1px solid var(--color-border)',
            }}
        >
            <div className={`flex items-start gap-3 ${collapsed ? '' : 'mb-5'}`}>
                <div
                    className="w-10 h-10 rounded-2xl flex items-center justify-center flex-shrink-0"
                    style={{ background: 'var(--color-primary-light)', color: 'var(--color-primary)' }}
                    aria-hidden="true"
                >
                    <Sparkles size={20} />
                </div>
                <div className="min-w-0 flex-1 self-center">
                    <h2
                        id="recommended-affiliate-programs-title"
                        className={`text-lg md:text-xl font-bold leading-tight ${collapsed ? '' : 'mb-1'}`}
                        style={{ color: 'var(--color-text-primary)' }}
                    >
                        {t('recommendedPrograms.title')}
                    </h2>
                    {!collapsed && (
                        <p className="text-sm leading-relaxed max-w-3xl" style={{ color: 'var(--color-text-secondary)' }}>
                            {t('recommendedPrograms.description')}
                        </p>
                    )}
                </div>
                <button
                    type="button"
                    onClick={toggle}
                    aria-expanded={!collapsed}
                    aria-label={collapsed ? t('recommendedPrograms.expand') : t('recommendedPrograms.collapse')}
                    aria-controls="recommended-affiliate-programs-list"
                    className="flex-shrink-0 self-center flex items-center gap-1.5 h-9 px-3 rounded-xl text-sm font-medium border transition-colors hover:bg-[var(--color-bg-soft)]"
                    style={{ borderColor: 'var(--color-border)', color: 'var(--color-text-secondary)', background: 'var(--color-bg-card)' }}
                >
                    <span className="hidden sm:inline">{collapsed ? t('recommendedPrograms.expand') : t('recommendedPrograms.collapse')}</span>
                    <ChevronDown size={16} className={`transition-transform ${collapsed ? '' : 'rotate-180'}`} aria-hidden="true" />
                </button>
            </div>

            {!collapsed && (
            <div id="recommended-affiliate-programs-list" className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-3">
                {programs.map((program) => (
                    <a
                        key={program.id}
                        href={program.url}
                        target="_blank"
                        rel="sponsored noopener noreferrer"
                        className="group flex flex-col h-full p-4 rounded-2xl border transition-all duration-200 hover:-translate-y-0.5 hover:shadow-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--color-primary)] focus-visible:ring-offset-2"
                        style={{
                            background: 'var(--color-bg-card)',
                            borderColor: 'var(--color-border)',
                            color: 'inherit',
                            textDecoration: 'none',
                        }}
                    >
                        <div className="flex items-start justify-between gap-3 mb-4">
                            <div
                                className="h-12 w-[132px] rounded-xl flex items-center justify-center px-3 flex-shrink-0"
                                style={{ background: '#FFFFFF', border: '1px solid var(--color-border)' }}
                            >
                                <img
                                    src={program.logo}
                                    alt=""
                                    width={program.width}
                                    height={program.height}
                                    decoding="async"
                                    className="h-10 max-w-full object-contain"
                                />
                            </div>
                            <span
                                className="w-8 h-8 rounded-full flex items-center justify-center flex-shrink-0 transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5"
                                style={{ background: 'var(--color-primary-light)', color: 'var(--color-primary)' }}
                                aria-hidden="true"
                            >
                                <ArrowUpRight size={16} />
                            </span>
                        </div>

                        <div
                            className="text-[11px] font-semibold uppercase tracking-wide mb-1.5"
                            style={{ color: 'var(--color-primary)' }}
                        >
                            {t(program.tagKey)}
                        </div>
                        <h3 className="font-semibold text-base leading-tight mb-2" style={{ color: 'var(--color-text-primary)' }}>
                            {program.name}
                        </h3>
                        <p className="text-sm leading-relaxed flex-1" style={{ color: 'var(--color-text-secondary)' }}>
                            {t(program.descKey)}
                        </p>
                        <div className="mt-4 flex items-center gap-1.5 text-sm font-semibold" style={{ color: 'var(--color-primary)' }}>
                            {t('recommendedPrograms.cta')}
                            <ArrowUpRight size={15} aria-hidden="true" />
                        </div>
                    </a>
                ))}
            </div>
            )}
        </section>
    );
};

export default RecommendedAffiliatePrograms;
