/** A picture, as far as a browser says so: HEIC has no type in most of them, and SVG has none on some systems. */
export const isPicture = (file: File): boolean =>
    file.type.startsWith('image/') || /\.(?:heic|heif|svg)$/i.test(file.name);

/**
 * The files a paste is about. Office applications put a picture of the selection beside its text, and there the text
 * is meant. The name or address of a file, which file managers add, does not count as text.
 */
export function pastedFiles(clipboard: DataTransfer | null): File[] {
    const files = Array.from(clipboard?.files ?? []);
    if (!clipboard || !files.length) return [];
    const names = files.map((file) => file.name);
    const onlyNames = clipboard
        .getData('text/plain')
        .trim()
        .split(/\r?\n/)
        .every((line) => {
            const last = line.trim().split(/[\\/]/).pop() ?? '';
            return (
                !last || names.some((name) => last === name || last === encodeURIComponent(name))
            );
        });
    return onlyNames ? files : [];
}
