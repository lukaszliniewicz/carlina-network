/**
 * The query a person picker sends for one field: the name being searched, and the person
 * already chosen, so that the list still names them when they are not among the matches.
 */
export function assigneeRequestParams(
    search: string,
    selectedUserId: number,
): { search?: string; include?: string } {
    const term = search.trim();
    const selected =
        Number.isInteger(selectedUserId) && selectedUserId > 0 ? String(selectedUserId) : '';
    return { search: term || undefined, include: selected || undefined };
}
