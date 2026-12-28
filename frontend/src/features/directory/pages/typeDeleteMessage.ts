/** The confirmation for deleting a type: how many people or groups carry it, and that they lose it. */
export function typeDeleteMessage(
    name: string,
    carriers: number,
    noun: 'member' | 'group',
): string {
    const plural = `${noun}s`;
    const carried =
        carriers === 1
            ? `1 ${noun} carries it and loses it.`
            : carriers > 1
              ? `${carriers} ${plural} carry it and lose it.`
              : `No ${plural} carry it.`;
    return `Delete "${name}"? ${carried} This cannot be undone.`;
}
