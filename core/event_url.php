<?php
/**
 * The pixel's Event URL (pixel_profiles.event_url, campaign_pixels.event_source_url):
 * a full URL or a template with the macros FacebookConversions/TikTokConversions
 * resolve when the event is sent.
 */

/** A URL, or a template that becomes one once the macros are filled in. */
function orbitraEventUrlIsValid(string $url): bool
{
    $sample = str_replace(
        ['{campaign_url}', '{landing_url}', '{offer_url}', '{clickid}'],
        ['https://example.com/campaign', 'https://example.com/landing', 'https://example.com/offer', 'click-id'],
        $url
    );
    return filter_var($sample, FILTER_VALIDATE_URL) !== false;
}

/**
 * Event URL a campaign keeps when its Vault profile is edited or replaced:
 * one set on the campaign itself stays, one inherited from the profile follows it.
 */
function orbitraEventUrlAfterSync(string $campaignUrl, string $oldProfileUrl, string $newProfileUrl): string
{
    $campaignUrl = trim($campaignUrl);
    return $campaignUrl === '' || $campaignUrl === trim($oldProfileUrl) ? $newProfileUrl : $campaignUrl;
}

/** {campaign_url} for the test events, built as postback.php builds it: '' without a domain. */
function orbitraEventCampaignUrl(PDO $pdo, int $campaignId): string
{
    $stmt = $pdo->prepare("SELECT c.alias, d.name FROM campaigns c JOIN domains d ON d.id = c.domain_id WHERE c.id = ? LIMIT 1");
    $stmt->execute([$campaignId]);
    $row = $stmt->fetch(PDO::FETCH_NUM);
    return $row && (string) $row[1] !== '' ? 'https://' . $row[1] . '/' . ltrim((string) $row[0], '/') : '';
}
