import type { BookSearchResult, LibraryItem, RecommendedBook } from '@/api';
import { libraryItemToBookResult } from '@/api';

export const MOST_BOOKS = 6;
export const LONGEST_NOTE = 160;

/** A book ready to show: a Library book as the Library describes it, or the member's own words. */
export interface ShownBook {
    key: string;
    title: string;
    author: string;
    href: string;
    cover?: string;
    why: string;
    /** The Library has not answered for this list yet, so it cannot be said whether the book is there. */
    pending?: boolean;
    /** The Library answered and no longer has the book, or does not show it to this reader. */
    missing?: boolean;
}

export const bookKey = (book: RecommendedBook): string =>
    'library_id' in book ? `library:${book.library_id}` : `own:${book.title}:${book.author}`;

export const libraryIds = (books: RecommendedBook[]): number[] =>
    books.flatMap((book) => ('library_id' in book ? [book.library_id] : []));

export function shownBook(
    book: RecommendedBook,
    items: LibraryItem[],
    answered: boolean,
): ShownBook {
    const key = bookKey(book);
    if (!('library_id' in book))
        return { key, title: book.title, author: book.author, href: book.url, why: book.why };
    const item = items.find(({ id }) => Number(id) === book.library_id);
    const found = item && libraryItemToBookResult(item);
    if (!found)
        return {
            key,
            title: '',
            author: '',
            href: '',
            why: book.why,
            missing: answered,
            pending: !answered,
        };
    return {
        key,
        title: found.title,
        author: found.author ?? '',
        href: found.libraryItem?.permalink ?? '',
        cover: found.thumbnail_url,
        why: book.why,
    };
}

/** A search result as it is stored. Outside the Library that is only what identifies the book. */
export const recommendedBook = (book: BookSearchResult): RecommendedBook =>
    book.libraryItem
        ? { library_id: Number(book.libraryItem.id), why: '' }
        : {
              title: book.title,
              author: book.author || (book.authors ?? []).join(', '),
              url: book.infoLink ?? '',
              why: '',
          };

export function moveBook<T>(books: T[], from: number, to: number): T[] {
    if (to < 0 || to >= books.length) return books;
    const next = [...books];
    next.splice(to, 0, ...next.splice(from, 1));
    return next;
}
