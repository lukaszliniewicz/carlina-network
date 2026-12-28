type CatalogueListKey = readonly [string, string, string, string, boolean];

/**
 * The list a catalogue query shows while another loads. A language or filter change keeps the
 * list in view; a change of section does not, because the old list was drawn under the new
 * section's rules (a course one may only join, shown under My Learning as if joined).
 */
export const keepListWithinSection =
    <T>(scope: string, isAdminPanel: boolean) =>
    (
        previousData: T | undefined,
        previousQuery: { queryKey: readonly unknown[] } | undefined,
    ): T | undefined => {
        const key = previousQuery?.queryKey as CatalogueListKey | undefined;
        return key && key[1] === scope && key[4] === isAdminPanel ? previousData : undefined;
    };
