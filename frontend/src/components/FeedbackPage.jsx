import React, { useState } from 'react';
import { useLanguage } from '../contexts/LanguageContext';
import { MessageSquare, Copy, Check, Heart, Mail, MessageCircle, Handshake, ExternalLink } from 'lucide-react';
import { copyToClipboard } from '../utils/clipboard';

// Same links as .github/FUNDING.yml (the repo's "Sponsor" button).
const donationLinks = [
    {
        name: 'GitHub Sponsors',
        url: 'https://github.com/sponsors/fenjo26',
        badge: <Heart size={20} fill="currentColor" />,
        badgeBg: '#FFEFF7',
        badgeFg: '#BF3989',
        descKey: 'feedback.githubSponsorsDesc',
    },
    {
        name: 'Wise',
        url: 'https://wise.com/pay/me/ruslanl238',
        badge: 'W',
        badgeBg: '#9FE870',
        badgeFg: '#163300',
        descKey: 'feedback.wiseDesc',
    },
    {
        name: 'PayPal',
        url: 'https://www.paypal.com/ncp/payment/BGPK42QQZRR5W',
        badge: 'P',
        badgeBg: '#003087',
        badgeFg: '#FFFFFF',
        descKey: 'feedback.paypalDesc',
    },
];

// White-on-transparent logos need a dark chip; add new partners here.
const partners = [
    {
        name: 'Pay2.House',
        url: 'https://pay2.house/p/kc9oevv0?utm_source=orbitra',
        logo: '/partners/pay2house-logo.svg',
        descKey: 'feedback.partnerPay2houseDesc',
        logoChip: '#0F172A',
    },
    {
        name: 'GroupBuySEO',
        url: 'https://my.groupbuyseo.org/register?affiliate_key=8ino4XJTwJ7EJooF67JUOt2tmbcFk1',
        logo: '/partners/groupbuyseo-logo.svg',
        descKey: 'feedback.partnerGroupbuyseoDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'Helodata',
        url: 'https://helodata.com?ref=ruslan1',
        logo: '/partners/helodata-logo.png',
        descKey: 'feedback.partnerHelodataDesc',
        logoChip: '#0F172A',
    },
    {
        name: 'Accsly.io',
        url: 'https://accsly.io/?utm_source=orbitra&utm_medium=referral',
        logo: '/partners/accsly-logo.png',
        descKey: 'feedback.partnerAccslyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'OpenGSC',
        url: 'https://opengsc.org?utm_source=orbitra',
        logo: '/partners/opengsc-logo.svg',
        descKey: 'feedback.partnerOpengscDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'Novproxy',
        url: 'https://novproxy.com?kwd=tt-orb',
        logo: '/partners/novproxy-logo.png',
        descKey: 'feedback.partnerNovproxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: '369 Links Market',
        url: 'https://t.me/marketplace369_bot?start=ref_58bsvidx',
        logo: '/partners/369linksmarket-logo.png',
        descKey: 'feedback.partner369Desc',
        logoChip: '#010103',
    },
    {
        name: 'FieldLink',
        url: 'https://seoboost-root.info/r/flt_oW6P5bnPM5JTkU44PxbVxFWBUF4e8MBRFDy0kG17t5Y',
        logo: '/partners/fieldlink-logo.svg',
        descKey: 'feedback.partnerFieldlinkDesc',
        logoChip: '#07110c',
    },
    {
        name: 'TradeProxy',
        url: 'https://tradeproxy.net/?utm_source=orbitra',
        logo: '/partners/tradeproxy-logo.png',
        descKey: 'feedback.partnerTradeproxyDesc',
        logoChip: '#0F172A',
    },
    {
        name: '1024proxy',
        url: 'https://1024proxy.com/?kwd=channel-fj',
        logo: '/partners/1024proxy-logo.png',
        descKey: 'feedback.partner1024proxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'IPFoxy',
        url: 'https://www.ipfoxy.com/?r=lk_Orbitra',
        logo: '/partners/ipfoxy-logo.png',
        descKey: 'feedback.partnerIpfoxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: '9HTTP',
        url: 'https://www.9http.com?ref=orbitra',
        logo: '/partners/9http-logo.png',
        descKey: 'feedback.partner9httpDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'sk5data',
        url: 'https://www.sk5data.com?ref=orbitra',
        logo: '/partners/sk5data-logo.png',
        descKey: 'feedback.partnerSk5dataDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'Zooproxy',
        url: 'https://zooproxy.com/?kwd=LQ-opengsc',
        logo: '/partners/zooproxy-logo.svg',
        descKey: 'feedback.partnerZooproxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'Loopway',
        url: 'https://loopway.io',
        logo: '/partners/loopway-logo.svg',
        descKey: 'feedback.partnerLoopwayDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'ZikCards',
        url: 'https://zikcards.com',
        logo: '/partners/zikcards-logo.png',
        descKey: 'feedback.partnerZikcardsDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'PSB Proxy',
        url: 'https://psbproxy.io',
        logo: '/partners/psb-logo.png',
        descKey: 'feedback.partnerPsbproxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'PSB Hosting',
        url: 'https://psb.hosting',
        logo: '/partners/psb-logo.png',
        descKey: 'feedback.partnerPsbhostingDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'Rolaproxy',
        url: 'https://www.rolaproxy.com?lj=03&pt=orbitra&rop=wangym',
        logo: '/partners/rolaproxy-logo.png',
        descKey: 'feedback.partnerRolaproxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'EveryInfra',
        url: 'https://everyinfra.com/en?utm_source=orbitra',
        logo: '/partners/everyinfra-logo.png',
        descKey: 'feedback.partnerEveryinfraDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'Telegram Expert',
        url: 'https://goo.su/AQbU',
        logo: '/partners/telegramexpert-logo.png',
        descKey: 'feedback.partnerTelegramexpertDesc',
        logoChip: '#FFFFFF',
        // They placed our links as nofollow sponsored — mirrored back (2026-11-18).
        rel: 'nofollow sponsored noopener noreferrer',
    },
    {
        name: 'Huoxing Shop',
        url: 'https://hxpuzi.com/?utm_source=orbitra',
        logo: '/partners/huoxing-logo.png',
        descKey: 'feedback.partnerHuoxingDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'ProxyLane',
        url: 'https://proxylane.dev/go/orbitra',
        logo: '/partners/proxylane-logo.png',
        descKey: 'feedback.partnerProxylaneDesc',
        logoChip: '#0F172A',
    },
    {
        name: 'deiter-shop.ru',
        url: 'https://deiter-shop.ru/?utm_source=orbitra',
        logo: '/partners/deiter-logo.png',
        descKey: 'feedback.partnerDeiterDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'Portproof',
        url: 'https://portproof.org/?utm_source=orbitra',
        logo: '/partners/portproof-logo.svg',
        descKey: 'feedback.partnerPortproofDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'CliProxy',
        url: 'https://cliproxy.com/?kwd=ty-Orbitra',
        logo: '/partners/cliproxy-logo.png',
        descKey: 'feedback.partnerCliproxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'LyraProxy',
        url: 'https://lyraproxy.com/register/?promo=ORBITRA10&utm_source=orbitra',
        logo: '/partners/lyraproxy-logo.png',
        descKey: 'feedback.partnerLyraproxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'Gooproxy',
        url: 'https://www.gooproxy.com/?utm_source=orbitra',
        logo: '/partners/gooproxy-logo.png',
        descKey: 'feedback.partnerGooproxyDesc',
        logoChip: '#FFFFFF',
    },
    {
        name: 'DID Global',
        // Homepage until DG Partners issues the referral link — swap url then.
        url: 'https://didglobal.biz/?utm_source=orbitra',
        logo: '/partners/didglobal-logo.svg',
        descKey: 'feedback.partnerDidglobalDesc',
        logoChip: '#0F172A',
    },
    {
        name: 'EXSTRU',
        url: 'https://exstru.com/?utm_source=orbitra&utm_medium=partner',
        urlRu: 'https://exstru.com/ru/?utm_source=orbitra&utm_medium=partner',
        logo: '/partners/exstru-logo.svg',
        descKey: 'feedback.partnerExstruDesc',
        logoChip: '#0A0A0B',
    },
    {
        name: 'AresLogin',
        url: 'https://areslogin.io/?utm_source=orbitra&utm_medium=partner_listing',
        logo: '/partners/areslogin-logo.png',
        descKey: 'feedback.partnerAresloginDesc',
        logoChip: '#FFFFFF',
    },
];

const FeedbackPage = () => {
    const { t, language } = useLanguage();
    const [copied, setCopied] = useState(false);

    const cryptoAddress = 'TN7v2NArTXd5J2eMuGFpXmgzAFsoZpWcZu';

    const handleCopy = async () => {
        // execCommand fallback for plain-HTTP panels (no navigator.clipboard).
        if (await copyToClipboard(cryptoAddress)) {
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        }
    };

    return (
        <div className="relative">
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">

                {/* Left Column: Direct Contact Info */}
                <div className="p-6 md:p-8 rounded-[24px] shadow-sm border border-[var(--color-border)] relative overflow-hidden flex flex-col" style={{ background: 'var(--color-bg-card)', backdropFilter: 'blur(10px)' }}>
                    <div className="mb-6 z-10">
                        <h2 className="text-2xl font-bold mb-2 flex items-center gap-2" style={{ color: 'var(--color-text-primary)' }}>
                            <MessageSquare className="text-orange-500" />
                            {t('feedback.formTitle') || 'Contact Us'}
                        </h2>
                        <p style={{ color: 'var(--color-text-secondary)' }}>
                            {t('feedback.formDesc') || 'Have a question, suggestion, or found a bug? Check out these contact options to reach the developer directly.'}
                        </p>
                    </div>

                    <div className="space-y-4 z-10 mb-8 flex-grow">
                        {/* Telegram Button */}
                        <a
                            href="https://t.me/fenjo26"
                            target="_blank"
                            rel="noreferrer"
                            className="flex items-center justify-between p-4 rounded-[16px] transition-all transform hover:-translate-y-1 hover:shadow-lg border"
                            style={{
                                background: 'linear-gradient(135deg, #0088cc 0%, #00aaff 100%)',
                                borderColor: 'rgba(0,136,204,0.3)'
                            }}
                        >
                            <div className="flex items-center gap-4 text-white">
                                <div className="p-2 bg-white/20 rounded-xl">
                                    <MessageCircle size={24} />
                                </div>
                                <div>
                                    <p className="font-semibold text-lg">Telegram</p>
                                    <p className="text-sm text-blue-100 font-medium">@fenjo26</p>
                                </div>
                            </div>
                            <div className="text-white opacity-80">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                    <path d="M5 12h14M12 5l7 7-7 7" />
                                </svg>
                            </div>
                        </a>

                        {/* Email Button */}
                        <a
                            href="mailto:info@orbitra.link"
                            className="flex items-center justify-between p-4 rounded-[16px] transition-all transform hover:-translate-y-1 hover:shadow-lg border"
                            style={{
                                background: 'var(--color-bg-soft)',
                                borderColor: 'var(--color-border)'
                            }}
                        >
                            <div className="flex items-center gap-4">
                                <div className="p-2 rounded-xl text-orange-500 bg-orange-500/10">
                                    <Mail size={24} />
                                </div>
                                <div>
                                    <p className="font-semibold text-lg" style={{ color: 'var(--color-text-primary)' }}>Email</p>
                                    <p className="text-sm font-medium" style={{ color: 'var(--color-text-secondary)' }}>info@orbitra.link</p>
                                </div>
                            </div>
                            <div className="opacity-50" style={{ color: 'var(--color-text-primary)' }}>
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                    <path d="M5 12h14M12 5l7 7-7 7" />
                                </svg>
                            </div>
                        </a>
                    </div>

                    {/* Decorative background circle */}
                    <div className="absolute -bottom-24 -left-24 w-64 h-64 bg-orange-500 rounded-full mix-blend-multiply filter blur-3xl opacity-10 pointer-events-none"></div>
                </div>

                {/* Right Column: Appreciation & Crypto */}
                <div className="flex flex-col gap-6">

                    {/* Appreciation Card */}
                    <div className="p-6 md:p-8 rounded-[24px] shadow-sm border border-[var(--color-border)] relative overflow-hidden" style={{ background: 'var(--color-bg-card)', backdropFilter: 'blur(10px)' }}>
                        <div className="absolute top-6 right-6 text-orange-100 opacity-20 transform rotate-12">
                            <Heart size={80} fill="currentColor" />
                        </div>

                        <h2 className="text-2xl font-bold mb-4 relative z-10" style={{ color: 'var(--color-text-primary)' }}>
                            {t('feedback.appreciationTitle') || 'Thanks for choosing Orbitra.link!'}
                        </h2>

                        <p className="text-[15px] leading-relaxed relative z-10 mb-6" style={{ color: 'var(--color-text-secondary)' }}>
                            {t('feedback.appreciationText') || "I'm developing this tracker as a lightweight, independent alternative for the community. Your support helps me keep the project alive and add new features."}
                        </p>

                        {/* Decorative logo/favicon instead of SVG pi */}
                        <div className="absolute -bottom-10 -right-10 opacity-10 pointer-events-none w-[150px] h-[150px] flex items-center justify-center">
                            <img src="/favicon.svg" alt="" className="w-full h-full object-contain grayscale" />
                        </div>
                    </div>

                    {/* Crypto Donation Card */}
                    <div className="p-6 md:p-8 rounded-[24px] shadow-sm border border-[var(--color-border)] relative overflow-hidden flex-grow flex flex-col justify-center" style={{ background: 'var(--color-bg-card)', backdropFilter: 'blur(10px)' }}>
                        <div className="flex items-center gap-4 mb-5">
                            <div className="w-12 h-12 rounded-full flex justify-center items-center shadow-inner" style={{ background: '#26A17B', color: 'white' }}>
                                {/* USDT Tether Icon */}
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                                    <path d="M12.029 17.56c-4.4 0-8.084-1.12-8.084-2.5 0-1.38 3.684-2.5 8.084-2.5 4.4 0 8.084 1.12 8.084 2.5 0 1.38-3.684 2.5-8.084 2.5zM12.029 4.316v18.156c-4.4 0-8.084-1.12-8.084-2.5v-13.156c0-1.38 3.684-2.5 8.084-2.5 4.4 0 8.084 1.12 8.084 2.5v13.156c0 1.38-3.684 2.5-8.084 2.5V4.316C21.6 3.606 24 6.7 24 8.78c0 2.08-2.4 5.174-11.971 4.464C2.4 13.954 0 10.86 0 8.78c0-2.08 2.4-5.174 11.971-4.464h.058z" />
                                </svg>
                            </div>
                            <div>
                                <h3 className="text-xl font-bold" style={{ color: 'var(--color-text-primary)' }}>
                                    {t('feedback.cryptoTitle') || 'Support the Project'}
                                </h3>
                                <p className="text-sm font-medium" style={{ color: '#26A17B' }}>
                                    Donate via Crypto (USDT TRC20)
                                </p>
                            </div>
                        </div>

                        <div className="mt-2 relative group">
                            <div className="absolute -inset-0.5 rounded-xl border border-transparent bg-gradient-to-r from-[#26A17B] to-blue-500 opacity-20 group-hover:opacity-40 transition duration-500 blur-sm pointer-events-none"></div>
                            <div className="relative flex items-center justify-between p-4 rounded-xl border border-[var(--color-border)] bg-[var(--color-bg-soft)] shadow-sm">
                                <div className="overflow-hidden pr-4">
                                    <p className="text-[10px] uppercase font-bold tracking-wider mb-1" style={{ color: 'var(--color-text-muted)' }}>Network: TRC20</p>
                                    <p className="font-mono text-sm md:text-base truncate select-all" style={{ color: 'var(--color-text-primary)' }}>
                                        {cryptoAddress}
                                    </p>
                                </div>
                                <button
                                    onClick={handleCopy}
                                    className={`flex-shrink-0 h-10 px-4 rounded-lg flex items-center gap-2 font-medium text-sm transition-all ${copied ? 'bg-green-100 text-green-700 border border-green-200' : 'bg-white border border-gray-200 text-gray-700 hover:bg-gray-50'}`}
                                    style={!copied ? { background: 'var(--color-bg-main)', borderColor: 'var(--color-border)', color: 'var(--color-text-primary)' } : {}}
                                >
                                    {copied ? (
                                        <>
                                            <Check size={16} />
                                            <span>{t('feedback.copied') || 'Copied!'}</span>
                                        </>
                                    ) : (
                                        <>
                                            <Copy size={16} />
                                            <span>{t('feedback.copy') || 'Copy'}</span>
                                        </>
                                    )}
                                </button>
                            </div>
                        </div>
                    </div>

                    {/* Card / PayPal / GitHub Sponsors */}
                    <div className="p-6 md:p-8 rounded-[24px] shadow-sm border border-[var(--color-border)]" style={{ background: 'var(--color-bg-card)', backdropFilter: 'blur(10px)' }}>
                        <h3 className="text-xl font-bold mb-1" style={{ color: 'var(--color-text-primary)' }}>
                            {t('feedback.otherWaysTitle')}
                        </h3>
                        <p className="text-sm mb-5" style={{ color: 'var(--color-text-secondary)' }}>
                            {t('feedback.otherWaysDesc')}
                        </p>
                        <div className="flex flex-col gap-3">
                            {donationLinks.map((item) => (
                                <a
                                    key={item.name}
                                    href={item.url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="flex items-center gap-4 p-3 rounded-[16px] border transition-all hover:-translate-y-0.5 hover:shadow-md"
                                    style={{ background: 'var(--color-bg-soft)', borderColor: 'var(--color-border)', textDecoration: 'none' }}
                                >
                                    <div
                                        className="w-11 h-11 rounded-xl flex-shrink-0 flex items-center justify-center font-extrabold text-lg"
                                        style={{ background: item.badgeBg, color: item.badgeFg }}
                                        aria-hidden="true"
                                    >
                                        {item.badge}
                                    </div>
                                    <div className="min-w-0">
                                        <p className="font-semibold leading-tight" style={{ color: 'var(--color-text-primary)' }}>{item.name}</p>
                                        <p className="text-sm leading-snug" style={{ color: 'var(--color-text-secondary)' }}>{t(item.descKey)}</p>
                                    </div>
                                    <ExternalLink size={18} className="ml-auto flex-shrink-0 opacity-50" style={{ color: 'var(--color-text-primary)' }} aria-hidden="true" />
                                </a>
                            ))}
                        </div>
                    </div>

                </div>
            </div>

            {/* Partners */}
            <div className="mt-6 p-6 md:p-8 rounded-[24px] shadow-sm border border-[var(--color-border)] relative overflow-hidden" style={{ background: 'var(--color-bg-card)', backdropFilter: 'blur(10px)' }}>
                <div className="mb-6">
                    <h2 className="text-2xl font-bold mb-2 flex items-center gap-2" style={{ color: 'var(--color-text-primary)' }}>
                        <Handshake className="text-orange-500" />
                        {t('feedback.partnersTitle') || 'Partners'}
                    </h2>
                    <p style={{ color: 'var(--color-text-secondary)' }}>
                        {t('feedback.partnersDesc') || 'Services we recommend for media buying and everyday work.'}
                    </p>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    {partners.map((partner) => (
                        <a
                            key={partner.name}
                            href={(language === 'ru' && partner.urlRu) || partner.url}
                            target="_blank"
                            rel={partner.rel || 'noreferrer'}
                            className="flex items-center gap-4 p-4 rounded-[16px] transition-all transform hover:-translate-y-1 hover:shadow-lg border"
                            style={{
                                background: 'var(--color-bg-soft)',
                                borderColor: 'var(--color-border)',
                                // global a:hover underline leaks through flex children
                                textDecoration: 'none'
                            }}
                        >
                            <div
                                className="w-28 h-14 flex-shrink-0 rounded-xl flex items-center justify-center p-2"
                                style={{ background: partner.logoChip, border: '1px solid var(--color-border)' }}
                            >
                                <img src={partner.logo} alt={partner.name} className="max-w-full max-h-full object-contain" />
                            </div>
                            <div className="min-w-0">
                                <p className="font-semibold text-lg leading-tight mb-1" style={{ color: 'var(--color-text-primary)' }}>{partner.name}</p>
                                <p className="text-sm leading-snug" style={{ color: 'var(--color-text-secondary)' }}>
                                    {t(partner.descKey)}
                                </p>
                            </div>
                            <div className="ml-auto opacity-50 flex-shrink-0" style={{ color: 'var(--color-text-primary)' }}>
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                    <path d="M5 12h14M12 5l7 7-7 7" />
                                </svg>
                            </div>
                        </a>
                    ))}
                </div>
            </div>
        </div>
    );
};

export default FeedbackPage;
