/**
 * A name's initials for a portrait that has no photo: the first letters of its first and last
 * words, leaving out abbreviated titles ("Dr.", "Rev.").
 */
export const nameInitials = (name: string): string => {
    const words = name
        .trim()
        .split(/\s+/)
        .filter((word) => /^\p{L}/u.test(word) && !word.endsWith('.'));
    if (!words.length) return '';
    const first = Array.from(words[0])[0] ?? '';
    const last = words.length > 1 ? (Array.from(words[words.length - 1])[0] ?? '') : '';
    return `${first}${last}`.toLocaleUpperCase();
};
