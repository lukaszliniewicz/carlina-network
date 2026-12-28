/**
 * One field of a CSV file. Text that a spreadsheet would run as a formula, one that starts with
 * =, +, -, @, a tab or a carriage return, gets an apostrophe in front so that it is shown as text.
 * Numbers stay numbers and are written without quotation marks.
 */
export function csvCell(value: unknown): string {
    if (typeof value === 'number' && Number.isFinite(value)) return String(value);
    const text = value === null || value === undefined ? '' : String(value);
    const guarded = /^[=+\-@\t\r]/.test(text) ? `'${text}` : text;
    return `"${guarded.replaceAll('"', '""')}"`;
}

/**
 * A whole CSV file. It starts with a UTF-8 byte order mark, without which spreadsheets read accented
 * and non-Latin names as garbled text, and its lines are joined with CRLF.
 */
export function csvFile(lines: string[]): string {
    return `\uFEFF${lines.join('\r\n')}`;
}
