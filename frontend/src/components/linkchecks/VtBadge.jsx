import React from 'react';

// VirusTotal verdict of a domain a link check touches (its own or the one
// its redirect chain ends on). Flagged is loud; clean stays a quiet mark.
export default function VtBadge({ rep, t }) {
    if (!rep || !['flagged', 'clean'].includes(rep.status)) return null;
    const href = `https://www.virustotal.com/gui/domain/${encodeURIComponent(rep.domain)}`;
    if (rep.status === 'flagged') {
        return (
            <a href={href} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()}
                className="badge badge-danger whitespace-nowrap"
                title={t('linkChecks.vtBadgeTitle', { domain: rep.domain, count: rep.malicious, total: rep.engines, engines: (rep.flagged_by || []).slice(0, 5).join(', ') })}>
                {t('linkChecks.vtBadge', { count: rep.malicious, total: rep.engines })} · {rep.domain}
            </a>
        );
    }
    return (
        <span className="whitespace-nowrap" style={{ color: 'var(--color-text-muted)', fontSize: '11px' }}
            title={t('linkChecks.vtCleanTitle', { domain: rep.domain, total: rep.engines })}>
            VT ✓
        </span>
    );
}
