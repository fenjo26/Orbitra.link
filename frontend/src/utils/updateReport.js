// The server's report is one string: "Обновлено успешно.", any number of
// "ВНИМАНИЕ: …" notices, then "Вывод:" and the raw git / composer output.
// Older servers joined everything with spaces, newer ones with newlines;
// both read here. Bracketed lines in the output ("[Database backup: …]",
// "[Nginx vhost kept as it was …]") are the updater's own notes and are
// lifted out of the log; routine markers are dropped.
const ROUTINE_NOTES = /^(Stash restored|Composer dependencies)$/;

export const parseUpdateReport = (text) => {
    const raw = String(text || '');
    const m = raw.match(/\s*Вывод:\s*/);
    const head = m ? raw.slice(0, m.index) : raw;
    const log = m ? raw.slice(m.index + m[0].length).trim() : '';
    const [, ...warnings] = head.split(/\s*ВНИМАНИЕ:\s*/);
    const notes = [];
    for (const found of log.matchAll(/\[([^[\]]+)\]/g)) {
        const note = found[1].trim();
        // git's own brackets ("[new tag]", "[up to date]") are lowercase.
        if (/^[A-ZА-ЯЁ]/.test(note) && !ROUTINE_NOTES.test(note)) notes.push(note);
    }
    return {
        warnings: warnings.map((w) => w.trim()).filter(Boolean),
        notes,
        log,
        structured: Boolean(m),
    };
};

// A line of a notice that is a shell command, shown as code.
export const isCommandLine = (line) => /^(sudo |apt |apt-get |php |crontab |tail |NEEDRESTART_MODE=|bash )/.test(String(line).trim());
