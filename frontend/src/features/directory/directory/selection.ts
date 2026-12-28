import type {
    DirectoryAnswers,
    DirectorySchema,
    DirectorySort,
} from '@/shared/members/directoryModels';

/** Parameters of the page itself. The server never offers one of these as a filter's address. */
const PAGE_PARAMETERS = new Set([
    'search',
    'sort',
    'member_type',
    'page',
    'view',
    'include',
    'filter',
    'filters',
]);
/** Filters that have long had a short address, so links to them may outlive the filter. */
const KNOWN_ADDRESSES = ['country', 'chapter', 'organisation'];
const SORTS: readonly string[] = ['active', 'newest', 'alphabetical'];

const filterKey = (name: string) => /^filter\[([^\]]+)\]$/.exec(name)?.[1];
const sortOf = (params: URLSearchParams) =>
    SORTS.includes(params.get('sort') ?? '') ? (params.get('sort') as DirectorySort) : undefined;

const add = (filters: DirectoryAnswers, key: string, value: string) => {
    const answers = (filters[key] ??= []);
    if (!answers.includes(value)) answers.push(value);
};

export interface DirectorySelection {
    filters: DirectoryAnswers;
    memberType: string;
    sort: DirectorySort;
    /** Parameters that ask for something the directory no longer offers. */
    unavailable: string[];
}

/** What the address asks for. Parameters that are nobody's filter stay untouched. */
export function readDirectorySelection(
    params: URLSearchParams,
    schema: DirectorySchema,
): DirectorySelection {
    const filters: DirectoryAnswers = {};
    const unavailable = new Set<string>();
    for (const [name, value] of params) {
        if (!value || PAGE_PARAMETERS.has(name)) continue;
        const key = filterKey(name);
        const field = schema.filters.find((one) =>
            key ? one.field_key === key : one.url_alias === name,
        );
        if (field) add(filters, field.field_key, value);
        else if (key || KNOWN_ADDRESSES.includes(name)) unavailable.add(name);
    }
    const memberType = params.get('member_type') || '';
    if (memberType && !schema.member_types.some(({ slug }) => slug === memberType))
        unavailable.add('member_type');
    return {
        filters,
        memberType,
        sort: sortOf(params) ?? schema.defaults.sort,
        unavailable: [...unavailable],
    };
}

export type DirectoryRequest = Pick<DirectorySelection, 'filters' | 'memberType'> & {
    sort: DirectorySort | undefined;
};

/**
 * The first request, sent before the schema is here; the server knows the short addresses.
 * Null when a parameter may or may not be a filter, which only the schema can tell.
 */
export function requestFromAddress(params: URLSearchParams): DirectoryRequest | null {
    const filters: DirectoryAnswers = {};
    for (const [name, value] of params) {
        if (!value || PAGE_PARAMETERS.has(name)) continue;
        const key = filterKey(name) ?? (KNOWN_ADDRESSES.includes(name) ? name : null);
        if (!key) return null;
        add(filters, key, value);
    }
    return { filters, memberType: params.get('member_type') || '', sort: sortOf(params) };
}

/** Stable key for the list, independent of the loaded schema and of a search still being typed. */
export function directoryQuerySignature(params: URLSearchParams, settledSearch: string): string {
    const entries = [...params]
        .filter(([name, value]) => value && name !== 'search' && name !== 'view')
        .map((entry) => JSON.stringify(entry))
        .sort();
    return JSON.stringify([entries, settledSearch]);
}

/** The address with these answers for one filter, under its short name where it has one. */
export function withAnswers(
    params: URLSearchParams,
    field: DirectorySchema['filters'][number],
    answers: string[],
): URLSearchParams {
    const next = new URLSearchParams(params);
    const long = `filter[${field.field_key}]`;
    next.delete(long);
    if (field.url_alias) next.delete(field.url_alias);
    for (const answer of answers) next.append(field.url_alias ?? long, answer);
    return next;
}

export function withoutFilters(
    params: URLSearchParams,
    schema: DirectorySchema | null,
    includeSearch = false,
): URLSearchParams {
    const addresses = [
        ...KNOWN_ADDRESSES,
        ...(schema?.filters ?? []).map(({ url_alias }) => url_alias),
        'member_type',
        ...(includeSearch ? ['search'] : []),
    ];
    const next = new URLSearchParams(params);
    for (const name of [...next.keys()])
        if (filterKey(name) || addresses.includes(name)) next.delete(name);
    return next;
}
