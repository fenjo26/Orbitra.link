<?php

// Keeps uploaded pages away from the panel that shares their origin.
//
// Landings, offers and campaign pages are served by the same host as the
// panel, so without a barrier their JavaScript runs with the operator's
// session: it can read the CSRF token out of admin.php or register a service
// worker over the whole host. On an install where every account is an admin
// the author of a page already has those rights and nothing changes. Once a
// non-admin account exists, a page opened by a signed-in operator is sandboxed
// (an opaque origin: scripts run, the panel is out of reach). Visitors carry no
// panel session, so their pages are served exactly as before.

require_once __DIR__ . '/admin_access.php';

/** The panel's session cookie (session_bootstrap.php) came with this request. */
function orbitraPanelCookiePresent(): bool
{
    return !empty($_COOKIE['ORBITRASESSID']);
}

/** Someone other than an admin may have authored the pages of this install. */
function orbitraHasNonAdminUsers(PDO $pdo): bool
{
    static $cache = null;
    if ($cache === null) {
        try {
            // A deactivated account counts too: the pages it wrote are still here.
            $cache = (bool) $pdo->query("SELECT EXISTS(SELECT 1 FROM users WHERE COALESCE(role, '') <> 'admin')")->fetchColumn();
        } catch (\Throwable $e) {
            $cache = false; // no users table: nobody but the installer
        }
    }
    return $cache;
}

/** Must this response be cut off from the panel's origin? */
function orbitraContentIsolated(PDO $pdo): bool
{
    return orbitraPanelCookiePresent() && orbitraHasNonAdminUsers($pdo);
}

/** Sandbox the page being served. admin.php drops the header for itself. */
function orbitraSendContentIsolation(PDO $pdo): void
{
    if (orbitraContentIsolated($pdo)) {
        header('Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups '
            . 'allow-popups-to-escape-sandbox allow-modals allow-downloads');
        // The same URL answers a visitor without the header.
        header('Vary: Cookie', false);
    }
}

/** Is this landing the one bound to the root of the requested host? */
function orbitraHostRootIsLanding(PDO $pdo, int $landingId): bool
{
    $host = orbitraNormalizeHost($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || $landingId <= 0) {
        return false;
    }
    try {
        $stmt = $pdo->prepare('SELECT * FROM domains WHERE LOWER(name) = ? LIMIT 1');
        $stmt->execute([$host]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    } catch (\Throwable $e) {
        return false;
    }
    if (!$row) {
        return false;
    }
    return (int) ($row['root_landing_id'] ?? 0) === $landingId
        || ((int) ($row['pwa_landing_id'] ?? 0) === $landingId && (int) ($row['pwa_root'] ?? 1) === 1);
}

/**
 * May an uploaded page control the whole host with a service worker?
 *
 * Yes where there is no panel to take over (admin access is off for the host),
 * where only admins author pages, and for the landing an operator bound to the
 * domain's root — that is what a PWA on its own domain needs. Never in a
 * browser that is signed in to the panel of a multi-user install.
 *
 * @param int $landingId 0 for an offer: an offer never owns a root
 */
function orbitraRootWorkerAllowed(PDO $pdo, int $landingId): bool
{
    if (!orbitraHasNonAdminUsers($pdo) || !orbitraHostAdminAllowed($pdo, $_SERVER['HTTP_HOST'] ?? '')) {
        return true;
    }
    return !orbitraPanelCookiePresent() && orbitraHostRootIsLanding($pdo, $landingId);
}
