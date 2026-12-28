/** Move one selected entry without changing its stable identity. */
export function moveDirectoryEntry<T>(entries: T[], index: number, direction: number): T[] {
    const next = [...entries];
    const destination = index + direction;
    if (destination >= 0 && destination < next.length)
        [next[index], next[destination]] = [next[destination], next[index]];
    return next;
}
