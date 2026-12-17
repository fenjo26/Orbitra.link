import test from 'node:test';
import assert from 'node:assert/strict';
import { parseUpdateReport, isCommandLine } from '../frontend/src/utils/updateReport.js';

// The Update page showed the updater's whole answer as one paragraph: the
// PHP advisory, git's file list and composer's chatter run together. The
// report is now read into notices, the updater's own notes and a log.

test('a pre-2.5.1 report (space-joined) still splits into notice, notes and log', () => {
    const r = parseUpdateReport('Обновлено успешно. ВНИМАНИЕ: PHP 8.5.4 уязвим к CVE-2026-109618/109619. Вывод: [Database backup: var/backups/a.log] From https://github.com/x  * [new tag] v2.5.0 -> v2.5.0 [Stash restored] [Composer dependencies] Nothing to install');
    assert.equal(r.structured, true);
    assert.deepEqual(r.warnings, ['PHP 8.5.4 уязвим к CVE-2026-109618/109619.']);
    assert.deepEqual(r.notes, ['Database backup: var/backups/a.log']);
    assert.match(r.log, /^\[Database backup/);
});

test('a newline report keeps commands on their own lines', () => {
    const r = parseUpdateReport("Обновлено успешно.\nВНИМАНИЕ: PHP 8.5.4 уязвим. Выполните:\nsudo NEEDRESTART_MODE=a apt install -y --only-upgrade 'php8.5-*'\nsudo systemctl restart php8.5-fpm nginx\nВНИМАНИЕ: composer hint\nВывод:\n[Nginx vhost kept as it was: x. Finish by hand: sudo php /var/www/orbitra/cli/nginx_sync.php]\nFrom github");
    assert.equal(r.warnings.length, 2);
    const lines = r.warnings[0].split('\n');
    assert.equal(lines.filter(isCommandLine).length, 2);
    assert.equal(isCommandLine(lines[0]), false);
    assert.deepEqual(r.notes, ['Nginx vhost kept as it was: x. Finish by hand: sudo php /var/www/orbitra/cli/nginx_sync.php']);
});

test('a plain message without an output section is left as is', () => {
    const r = parseUpdateReport('Обновлено успешно.');
    assert.equal(r.structured, false);
    assert.deepEqual(r.warnings, []);
    assert.equal(r.log, '');
});
