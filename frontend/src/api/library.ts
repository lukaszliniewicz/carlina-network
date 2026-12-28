import client from './client';
import { htmlToPlainText } from '@/shared/utils/plainText';

export interface LibraryItem {
    id: number;
    permalink: string;
    library_permalink?: string;
    thumbnail_url?: string;
    cover_url?: string;
    title: string;
    description?: string;
    date_display?: string;
    is_unlisted?: number | string | boolean;
    is_recommendation?: number | string | boolean;
    authors_full?: Array<{ display_name?: string; name?: string; role?: string }>;
    status?: string;
    content_revision?: number;
    source_url?: string;
    item_author?: string;
    media_type?: string;
    date_created?: string;
    visibility?: 'public' | 'private' | string;
    assets?: Array<{ id?: number; [key: string]: unknown }>;
    terms?: {
        type?: Array<{ id?: number; name: string; slug?: string }>;
    };
}

export interface LibraryCollection {
    id: number;
    title?: string;
    sharing_token?: string;
    share_token?: string;
    bp_group_id?: number;
}

export type BookProvider = 'google' | 'openlibrary';

export interface BookSearchResult {
    provider?: BookProvider;
    id?: number | string;
    title: string;
    author?: string;
    authors?: string[];
    description?: string;
    publisher?: string;
    publication_date?: string;
    year?: string;
    isbn?: string;
    isbn10?: string;
    isbn13?: string;
    infoLink?: string;
    previewLink?: string;
    thumbnail_id?: number;
    thumbnail_url?: string;
    /** Set when the result is an item already in the IARF Library: the post links to it. */
    libraryItem?: { id: number; permalink: string };
}

export interface BookSearchResponse {
    books?: BookSearchResult[];
    provider?: BookProvider;
    pagination?: { total_pages: number; current_page: number };
}

export interface BookImportResponse {
    data?: BookSearchResult;
}

export interface CreateLibraryItemInput {
    item_title?: string;
    title?: string;
    type_slug?: 'book' | 'article' | 'video';
    description?: string;
    identifier_1?: string;
    publisher?: string;
    date_display?: string;
    status?: string;
    thumbnail_id?: number;
    tags?: string[];
    expected_revision?: number;
    collections?: number[];
    visibility?: 'public' | 'private';
    is_unlisted?: boolean;
    item_description?: string;
    is_recommendation?: boolean;
    item_status?: string;
    post_to_activity?: boolean;
    submission_reason?: string;
    authors?: Array<{ name: string; role: string }>;
    item_book_isbn?: string;
    item_book_publisher?: string;
    item_book_publication_date?: string;
    item_tags?: string;
    item_image_id?: number;
    versions?: Array<{
        source_type: string;
        source_value: string;
    }>;
    item_taxonomies?: Record<string, string>;
}

export interface LibraryItemsParams {
    include?: Array<number | string>;
    per_page?: number;
    page?: number;
    search?: string;
    [key: string]: string | number | Array<number | string> | undefined;
}

export const searchBooks = (
    query: string,
    page: number = 1,
    provider: BookProvider | 'auto' = 'auto',
): Promise<BookSearchResponse> => {
    const term = query.trim();
    const isbn = term
        .replace(/^ISBN(?:-1[03])?\s*:\s*/i, '')
        .replace(/[\s-]/g, '')
        .toUpperCase();
    const isISBN = /^(?:[0-9]{9}[0-9X]|97[89][0-9]{10})$/.test(isbn);

    return client
        .get<BookSearchResponse>('free-library/v1/searches/books', {
            params: {
                query: isISBN ? isbn : term,
                search_by: isISBN ? 'isbn' : 'all',
                api: provider,
                page,
            },
        })
        .then((res) => res.data);
};

export const importBookMetadata = (
    isbn: string,
    source: BookProvider = 'google',
): Promise<BookImportResponse> =>
    client
        .post<BookImportResponse>(
            'free-library/v1/searches/books/import',
            {
                isbn,
                source,
            },
            { timeout: 75_000 },
        )
        .then((res) => res.data);

export const createLibraryItem = (data: CreateLibraryItemInput): Promise<LibraryItem> =>
    client.post<LibraryItem>('free-library/v1/items', data).then((res) => res.data);

export const updateLibraryRecommendation = async (
    id: number,
    data: CreateLibraryItemInput,
): Promise<LibraryItem> => {
    const current = await client.get<LibraryItem>(`free-library/v1/items/${id}`, {
        params: { context: 'edit' },
    });
    return client
        .put<LibraryItem>(`free-library/v1/items/${id}`, {
            ...data,
            expected_revision: current.data.content_revision,
        })
        .then((res) => res.data);
};

export const getGroupLibraryCollections = (groupId: number): Promise<LibraryCollection[]> =>
    client
        .get<LibraryCollection[]>('free-library/v1/collections', {
            params: { bp_group_id: groupId },
        })
        .then((res) => res.data);

export const createGroupLibraryCollection = (
    groupId: number,
    name: string,
): Promise<LibraryCollection> =>
    client
        .post<LibraryCollection>('free-library/v1/collections', {
            title: `${name} Library`,
            bp_group_id: groupId,
            visibility: 'private',
            display_mode: 'items',
        })
        .then((res) => res.data);

export const getLibraryItems = (params: LibraryItemsParams): Promise<LibraryItem[]> =>
    client.get<LibraryItem[]>('free-library/v1/items', { params }).then((res) => res.data);

export const getLibraryItem = (id: number | string): Promise<LibraryItem> =>
    client.get<LibraryItem>(`free-library/v1/items/${id}`).then((res) => res.data);

export const getUserBookmarks = (id: number | string): Promise<number[]> =>
    client.get(`free-library/v1/users/${id}/bookmarks`).then((res) => res.data);

/**
 * The Library's own catalogue search, as its Browse screen runs it, narrowed to a few
 * published public items that are not member recommendations. GET free-library/v1/items is
 * public; it already leaves out unlisted items and items the viewer cannot open.
 */
export const LIBRARY_CATALOGUE_SEARCH_PARAMS = {
    search_mode: 'terms',
    search_in: 'all',
    is_recommendation: 0,
    orderby: 'search_relevance',
    // Signed-in callers also get their own private, shared and group items (editors get
    // unlisted ones too), which the composer drops, so ask for twice what it shows.
    per_page: 8,
    hierarchy: 'omit',
} as const;

/** How many Library matches the composer shows. */
export const LIBRARY_CATALOGUE_RESULT_LIMIT = 4;

/**
 * The member's text as plain words for the Library's terms search, which reads a leading
 * hyphen as an exclusion and a double quote as a phrase, and refuses more than 10 fragments,
 * fragments over 64 characters and queries over 200. Returns '' when nothing searchable is left.
 */
export const libraryCatalogueQuery = (query: string): string =>
    query
        .replace(/"/g, ' ')
        .split(/\s+/)
        .map((word) => word.replace(/^-+/, '').slice(0, 64))
        .filter((word) => /[\p{L}\p{N}]/u.test(word))
        .slice(0, 10)
        .join(' ')
        .slice(0, 200)
        .trim();

const isSet = (value: unknown) => value === true || value === 1 || value === '1';

const isWebUrl = (value: string | undefined) => {
    try {
        return Boolean(value) && ['https:', 'http:'].includes(new URL(String(value)).protocol);
    } catch {
        return false;
    }
};

export const libraryItemToBookResult = (item: LibraryItem): BookSearchResult | null => {
    const permalink = item.permalink || item.library_permalink || '';
    const title = htmlToPlainText(item.title || '');
    if (!item.id || !title || !isWebUrl(permalink)) return null;
    // item_author is the Library's own byline; authors_full covers items saved without one.
    const byline =
        htmlToPlainText(item.item_author || '') ||
        (item.authors_full || [])
            .filter((author) => author.role !== 'translator' && author.role !== 'editor')
            .map((author) => htmlToPlainText(author.display_name || author.name || ''))
            .filter(Boolean)
            .join(', ');
    const cover = [item.thumbnail_url, item.cover_url].find(isWebUrl);
    return {
        title,
        author: byline,
        description: htmlToPlainText(item.description || ''),
        year: /\b(\d{4})\b/.exec(item.date_display || '')?.[1] || '',
        thumbnail_url: cover || '',
        libraryItem: { id: Number(item.id), permalink },
    };
};

export const searchLibraryCatalogue = (query: string): Promise<BookSearchResult[]> => {
    const search = libraryCatalogueQuery(query);
    if (!search) return Promise.resolve([]);
    return client
        .get<LibraryItem[]>('free-library/v1/items', {
            params: { ...LIBRARY_CATALOGUE_SEARCH_PARAMS, search },
        })
        .then((res) =>
            (Array.isArray(res.data) ? res.data : [])
                .filter(
                    (item) =>
                        (item.visibility ?? 'public') === 'public' &&
                        !isSet(item.is_unlisted) &&
                        !isSet(item.is_recommendation),
                )
                .map(libraryItemToBookResult)
                .filter((result): result is BookSearchResult => result !== null)
                .slice(0, LIBRARY_CATALOGUE_RESULT_LIMIT),
        );
};
