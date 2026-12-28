// One way to write a CSV in the browser: a BOM so Excel reads non-Latin names,
// quoting, and no cell that a spreadsheet would run as a formula.
const csvCell = (value, separator) => {
    let s = value === null || value === undefined ? '' : String(value);
    if (typeof value === 'string' && /^[=+\-@\t\r]/.test(s) && !Number.isFinite(Number(s))) s = `'${s}`;
    return s.includes(separator) || /["\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
};

export const toCsv = (header, rows, separator = ',') => [header, ...rows]
    .map((row) => row.map((v) => csvCell(v, separator)).join(separator))
    .join('\n');

export const downloadCsv = (fileName, header, rows, separator = ',') => {
    const url = URL.createObjectURL(new Blob(['\ufeff' + toCsv(header, rows, separator)], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
};
