import React from 'react';
import { useLanguage } from '../contexts/LanguageContext';
import { financeVisibility, financeHiddenMetric } from '../utils/permissions';
import { metricColorCss } from '../utils/chartMetrics';
import { currencyDecimals, currencySymbol } from '../utils/currency';

const formatInteger = (num) => new Intl.NumberFormat('en-US', {
    maximumFractionDigits: 0
}).format(Number(num) || 0);

const formatDecimal = (num) => new Intl.NumberFormat('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
}).format(Number(num) || 0);

const formatCurrency = (num) => {
    const n = Number(num) || 0;
    // A price per click below ten yen still has to show: ¥0.4, not ¥0.
    const small = currencyDecimals() === 0 && Math.abs(n) > 0 && Math.abs(n) < 10;
    return `${currencySymbol()}${n.toLocaleString('en-US', { minimumFractionDigits: currencyDecimals(), maximumFractionDigits: small ? 2 : currencyDecimals() })}`;
};
const formatPercent = (num) => `${formatDecimal(num)}%`;

const StatCards = ({ metrics, preferences, activeMetrics = [], setActiveMetrics, chartMetrics = null, chartPrefs = null, user }) => {
    const { t } = useLanguage();
    const financeVis = financeVisibility(user);
    const isVisible = (metric) =>
        !preferences || !preferences.visible_metrics || preferences.visible_metrics.includes(metric);

    // Card-level gate for finance-restricted users — the backend also nulls
    // these values, while this keeps restricted cards out of the layout.
    const showCard = (metric) => isVisible(metric) && !financeHiddenMetric(metric, financeVis);

    // Only metrics the chart can draw are toggleable; a click on e.g. CPA used to
    // light the card up while nothing appeared on the chart.
    const isChartable = (metric) => !chartMetrics || chartMetrics.has(metric);

    const toggleMetric = (metricName) => {
        if (!setActiveMetrics || !isChartable(metricName)) return;
        setActiveMetrics(prev =>
            prev.includes(metricName)
                ? prev.filter(metric => metric !== metricName)
                : [...prev, metricName]
        );
    };

    const cards = [
        // Traffic & volume
        { id: 'clicks', title: t('metrics.clicks'), value: formatInteger(metrics?.clicks), color: '--color-primary' },
        { id: 'unique_clicks', title: t('metrics.uniqueClicks'), value: formatInteger(metrics?.unique_clicks), color: '--color-accent-turquoise' },
        { id: 'real_offer_clicks', title: t('metrics.offerClicks'), value: formatInteger(metrics?.real_offer_clicks), color: '--color-accent-purple' },
        { id: 'conversions', title: t('metrics.conversions'), value: formatInteger(metrics?.conversions), color: '--color-success' },
        { id: 'leads', title: t('metrics.leads', 'Leads'), value: formatInteger(metrics?.leads), color: '--color-accent-turquoise' },
        { id: 'sales', title: t('metrics.sales', 'Sales'), value: formatInteger(metrics?.sales), color: '--color-success' },
        { id: 'bots', title: t('metrics.bots', 'Bots'), value: formatInteger(metrics?.bots), color: '--color-danger' },

        // Financials & profit
        { id: 'cost', title: t('metrics.cost'), value: formatCurrency(metrics?.cost), color: '--color-danger' },
        { id: 'revenue', title: t('metrics.revenue'), value: formatCurrency(metrics?.revenue), color: '--color-warning' },
        { id: 'profit', title: t('metrics.profit'), value: formatCurrency(metrics?.profit), color: '--color-info' },
        { id: 'roi', title: t('metrics.roi'), value: formatPercent(metrics?.roi), color: '--color-accent-purple' },
        { id: 'revenue_confirmed', title: t('metrics.revenueConfirmed', 'Confirmed Revenue'), value: formatCurrency(metrics?.revenue_confirmed), color: '--color-success' },
        { id: 'profit_confirmed', title: t('metrics.profitConfirmed', 'Confirmed Profit'), value: formatCurrency(metrics?.profit_confirmed), color: '--color-success' },
        { id: 'roi_confirmed', title: t('metrics.roiConfirmed', 'Confirmed ROI'), value: formatPercent(metrics?.roi_confirmed), color: '--color-accent-purple' },
        {
            id: 'real_revenue',
            title: t('metrics.realRevenue'),
            value: formatCurrency(metrics?.real_revenue),
            // Only while the aggregator has nothing: a connected one speaks for itself.
            subtitle: Number(metrics?.real_revenue || 0) === 0 ? t('metrics.realRevenueHint', 'Requires Revenue Aggregator') : null,
            tooltip: t('metrics.realRevenueTooltip', 'Pulled from the Revenue Aggregator module (not postbacks). For approved postback sales, use Confirmed Revenue.'),
            color: '--color-real-rev'
        },
        { id: 'real_roi', title: t('metrics.realRoi'), value: formatPercent(metrics?.real_roi), color: '--color-real-roi' },

        // Unit economics
        { id: 'cpa', title: t('metrics.cpa'), value: formatCurrency(metrics?.cpa), color: '--color-warning' },
        { id: 'cpc', title: t('metrics.cpc'), value: formatCurrency(metrics?.cpc), color: '--color-info' },
        { id: 'cpv', title: t('metrics.cpv', 'CPV'), value: formatCurrency(metrics?.cpv), color: '--color-accent-turquoise' },
        { id: 'cpl', title: t('metrics.cpl', 'CPL'), value: formatCurrency(metrics?.cpl), color: '--color-warning' },
        { id: 'cps', title: t('metrics.cps', 'CPS'), value: formatCurrency(metrics?.cps), color: '--color-primary' },
        { id: 'epc', title: t('metrics.epc'), value: formatCurrency(metrics?.epc), color: '--color-success' },
        { id: 'epv', title: t('metrics.epv', 'EPV'), value: formatCurrency(metrics?.epv), color: '--color-success' },
        { id: 'ecpm', title: t('metrics.ecpm', 'eCPM'), value: formatCurrency(metrics?.ecpm), color: '--color-success' },

        // Rates
        { id: 'cr', title: t('metrics.cr', 'CR %'), value: formatPercent(metrics?.cr), color: '--color-ctr' },
        { id: 'approve_rate', title: t('metrics.approveRate', 'Approve %'), value: formatPercent(metrics?.approve_rate), color: '--color-success' },
        { id: 'lp_ctr', title: t('metrics.lpCtr', 'LP CTR %'), value: formatPercent(metrics?.lp_ctr), color: '--color-accent-purple' },
        { id: 'bot_rate', title: t('metrics.botRate', 'Bot %'), value: formatPercent(metrics?.bot_rate), color: '--color-danger' },
        { id: 'ctr', title: t('metrics.ctr'), value: formatPercent(metrics?.ctr), color: '--color-ctr' },
    ];

    return (
        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 xl:grid-cols-7 gap-3 sm:gap-4 mt-6 mb-8 w-full">
            {cards.filter(card => showCard(card.id)).map(card => (
                <Card
                    key={card.id}
                    metricId={card.id}
                    title={card.title}
                    value={card.value}
                    isActive={isChartable(card.id) && activeMetrics.includes(card.id)}
                    onClick={isChartable(card.id) ? () => toggleMetric(card.id) : undefined}
                    colorVar={card.color}
                    subtitle={card.subtitle}
                    tooltip={card.tooltip}
                    // The glow under an active card is the colour of its line
                    // on the chart (the user's own pick included), so "which
                    // curve is this?" is answered by the card itself. The
                    // card, its border and its number stay in the theme's
                    // colours — only the glow follows the chart.
                    glowColor={isChartable(card.id) ? metricColorCss(card.id, chartPrefs) : `var(${card.color})`}
                />
            ))}
        </div>
    );
};

const Card = ({ metricId, title, value, subtitle, tooltip, isActive, onClick, colorVar, glowColor }) => (
    <div
        onClick={onClick}
        data-metric-card={metricId}
        data-active={isActive ? 'true' : 'false'}
        title={tooltip || title}
        className={`card ${onClick ? 'cursor-pointer' : 'cursor-default'} select-none flex flex-col justify-center transition-all ${isActive ? 'relative z-10' : ''}`}
        style={{
            padding: '14px 16px',
            border: isActive ? `2px solid var(${colorVar})` : '2px solid transparent',
            boxShadow: isActive
                ? `0 4px 14px color-mix(in srgb, ${glowColor} 35%, transparent)`
                : 'var(--shadow-main)',
            transform: isActive ? 'translateY(-1px)' : 'none'
        }}
    >
        <h3 title={title} className="text-[10px] sm:text-xs uppercase font-bold tracking-wider mb-1 truncate text-[var(--color-text-muted)]">{title}</h3>
        <div className="text-lg sm:text-xl md:text-2xl font-extrabold tracking-tight truncate" style={{ color: `var(${colorVar})` }}>{value}</div>
        {subtitle && (
            <div className="text-[10px] leading-tight mt-0.5 truncate text-[var(--color-text-muted)]">{subtitle}</div>
        )}
    </div>
);

export default StatCards;
