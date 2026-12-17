<?php

/**
 * PHP interpreter security status ("php2shell" advisory, October 2026).
 *
 * CVE-2026-109618 / CVE-2026-109619 are unauthenticated RCE bugs in PHP's
 * request initialisation, disclosed 2026-10-21 with a public exploit. Fixed
 * upstream in 8.5.12 / 8.4.27 / 8.3.36 / 8.2.35; branches at 8.1 and below
 * were already end-of-life and will never receive the fix.
 *
 * The level is derived from PHP_VERSION_ID alone. Distributions backport
 * security fixes into older version numbers (Debian's php8.2 keeps a lower
 * version string with the patch inside), which this check cannot see — the
 * advisory text built on top (the updater's completion report) words itself
 * accordingly and points at the changelog check. The October 2026 dashboard
 * banners around this advisory were retired after the patch wave: installs
 * from install.sh ship a current interpreter, and distro backports made the
 * version-only verdict cry wolf at freshly patched servers.
 *
 * @param int|null $versionId The PHP_VERSION_ID to judge; null judges the
 *                            running interpreter (tests inject other builds).
 * @return array{advisory:string, level:string, php_version:string, php_version_id:int, fixed_in:?string, cves:string[]}
 */
function orbitraPhpSecurityStatus(?int $versionId = null): array
{
    $versionId = $versionId ?? PHP_VERSION_ID;

    // First fixed release of every branch that received the patch.
    $fixed = [
        805 => [80512, '8.5.12'],
        804 => [80427, '8.4.27'],
        803 => [80336, '8.3.36'],
        802 => [80235, '8.2.35'],
    ];

    $branch = intdiv($versionId, 100);

    $level = 'ok';
    $fixedIn = null;
    if ($branch < 802) {
        // 8.1 and older were EOL before the advisory — no fix is coming.
        $level = 'eol';
    } elseif (isset($fixed[$branch]) && $versionId < $fixed[$branch][0]) {
        $level = 'vulnerable';
        $fixedIn = $fixed[$branch][1];
    }
    // Branches above 8.5 (8.6+, 9.x) postdate the advisory: treated as ok.

    return [
        'advisory' => 'php2shell-2026-10',
        'level' => $level,
        'php_version' => $versionId === PHP_VERSION_ID ? PHP_VERSION
            : sprintf('%d.%d.%d', intdiv($versionId, 10000), intdiv($versionId, 100) % 100, $versionId % 100),
        'php_version_id' => $versionId,
        'fixed_in' => $fixedIn,
        'cves' => ['CVE-2026-109618', 'CVE-2026-109619'],
    ];
}

/**
 * What the Update page's server card shows about the running interpreter:
 * the advisory level plus the commands that fix it. level "old" is a
 * patched 8.2 / 8.3 that only stopped getting security updates (a
 * recommendation, not an alarm).
 *
 * Ubuntu / Debian ship the fix as a backport under the old version number
 * (8.5.4-0ubuntu1.7 still reports PHP 8.5.4), so a version-only verdict
 * would flag a patched server forever. The package changelog that dpkg
 * leaves under /usr/share/doc names the CVE once the fix is in: found
 * there, the build counts as patched ("backported" = true, level ok).
 * Minimal images that strip /usr/share/doc fall back to the version check
 * and the card's "the fix is already in" button.
 *
 * @return array{level:string, php_version:string, fixed_in:?string, cves:string[], commands:string[], command:string, check_command:?string, backported:bool}
 */
function orbitraPhpSecurityAction(?int $versionId = null, ?string $docRoot = null): array
{
    $status = orbitraPhpSecurityStatus($versionId);
    $id = $status['php_version_id'];
    $branch = intdiv($id, 10000) . '.' . (intdiv($id, 100) % 100);
    $installer = 'cd ' . dirname(__DIR__) . ' && sudo bash install.sh';

    $level = $status['level'];
    $backported = false;
    if ($level === 'vulnerable' && orbitraPhpChangelogHasFix($branch, $status['cves'], $docRoot ?? '/usr/share/doc')) {
        $level = 'ok';
        $backported = true;
    }
    if ($level === 'ok' && $id < 80400) {
        $level = 'old';
    }
    $commands = [];
    $check = null;
    if ($level === 'vulnerable') {
        // apt update first: a stale index asks the mirror for builds it has
        // already replaced (404). Only the installed php packages are named —
        // the bare 'php8.5-*' glob lists the whole archive and drowns the
        // output in "Skipping …, it is not installed".
        $commands = [
            'sudo apt update',
            "sudo NEEDRESTART_MODE=a apt install -y --only-upgrade \$(dpkg-query -W -f='\${db:Status-Abbrev} \${Package}\\n' 'php{$branch}-*' | awk '/^ii/{print \$2}')",
            "sudo systemctl restart php{$branch}-fpm nginx",
        ];
        // Distribution builds carry the fix as a backport under the old
        // version number; this is how the operator tells a false alarm.
        $check = "apt changelog php{$branch}-fpm | grep 109618";
    } elseif ($level === 'eol' || $level === 'old') {
        $commands = [$installer];
    }

    return [
        'level' => $level,
        'php_version' => $status['php_version'],
        'fixed_in' => $status['fixed_in'],
        'cves' => $status['cves'],
        'commands' => $commands,
        // The one line the card shows with a Copy button.
        'command' => implode(' && ', $commands),
        'check_command' => $check,
        'backported' => $backported,
    ];
}

/** True when a php{branch} package changelog under $docRoot names one of the CVEs. */
function orbitraPhpChangelogHasFix(string $branch, array $cves, string $docRoot): bool
{
    foreach (['common', 'fpm', 'cli'] as $pkg) {
        foreach (['changelog.Debian.gz', 'changelog.gz'] as $file) {
            $path = rtrim($docRoot, '/') . "/php{$branch}-{$pkg}/{$file}";
            if (!is_readable($path)) {
                continue;
            }
            $text = @file_get_contents('compress.zlib://' . $path, false, null, 0, 4 * 1024 * 1024);
            if (!is_string($text)) {
                continue;
            }
            foreach ($cves as $cve) {
                if (strpos($text, $cve) !== false) {
                    return true;
                }
            }
        }
    }
    return false;
}
