import type { ContactKind, ContactListFilters } from '@/api';

/** What the member is looking at in the list. Kept in memory and router state, never in the address. */
export interface ContactListState {
    search: string;
    kind: ContactKind | 'all';
    stage: string;
    label: number;
    due: boolean;
    mine: boolean;
    sort: NonNullable<ContactListFilters['sort']>;
}

export const DEFAULT_LIST_STATE: ContactListState = {
    search: '',
    kind: 'all',
    stage: '',
    label: 0,
    due: false,
    mine: false,
    sort: 'name',
};

export function listFilters(state: ContactListState, currentUserId: number): ContactListFilters {
    const filters: ContactListFilters = { sort: state.sort };
    if (state.kind !== 'all') filters.kind = state.kind;
    if (state.stage) filters.stage = state.stage;
    if (state.label) filters.label = state.label;
    if (state.due) filters.due = true;
    if (state.mine && currentUserId > 0) filters.lead = currentUserId;
    return filters;
}

export const activeFilterCount = (state: ContactListState) =>
    [state.stage !== '', state.label > 0, state.due, state.mine].filter(Boolean).length;

export function readListState(value: unknown): ContactListState | null {
    if (!value || typeof value !== 'object' || !('contactsList' in value)) return null;
    const stored = (value as { contactsList?: Partial<ContactListState> }).contactsList;
    return stored ? { ...DEFAULT_LIST_STATE, ...stored } : null;
}
