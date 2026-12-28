/**
 * The Translations views as search parameters on `${ROOT}/translations` (anatomy 7.3):
 * `?language=pl` the start, `&kind=&filter=&q=&page=` the queue, `&ref=activity.123`
 * an item, `&view=versions` its earlier versions and `&version=` one of them. Every
 * view has its own address and survives a reload. Pure: no imports but types.
 */
import type { ItemFilter, ReviewKind } from './types';

/** The filters the queue offers, in the order it shows them. */
export const FILTERS: readonly ItemFilter[] = [
    'all',
    'to_review',
    'source_changed',
    'has_draft',
    'submitted',
    'suggestions',
    'reviewed',
    'missing',
];

const KINDS: readonly ReviewKind[] = ['activity', 'event', 'course', 'session', 'subtitle'];

/** Where an item was opened from, so its back link and its `next` keep that queue. */
export interface QueuePlace {
    kind: ReviewKind | null;
    filter: ItemFilter | null;
    q: string;
    page: number;
}

export type TranslationView =
    | { name: 'start'; language: string | null }
    | ({ name: 'queue'; language: string | null } & QueuePlace)
    | ({ name: 'item'; language: string | null; ref: string } & QueuePlace)
    | ({
          name: 'versions';
          language: string | null;
          ref: string;
          version: number | null;
      } & QueuePlace);

/** A review ref: `<kind>.<id>`, as the contract's schema allows. */
export const REF = /^[a-z][a-z0-9_]{0,31}\.[A-Za-z0-9_-]{1,64}$/;
const LANGUAGE = /^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/;

const positive = (value: string | null): number | null =>
    value && /^[1-9][0-9]{0,8}$/.test(value) ? Number(value) : null;

/** The view an address names; anything malformed is left out, never guessed. */
export function readView(params: URLSearchParams): TranslationView {
    const languageValue = params.get('language');
    const language = languageValue && LANGUAGE.test(languageValue) ? languageValue : null;
    const kindValue = params.get('kind');
    const filterValue = params.get('filter');
    const place: QueuePlace = {
        kind: KINDS.includes(kindValue as ReviewKind) ? (kindValue as ReviewKind) : null,
        filter: FILTERS.includes(filterValue as ItemFilter) ? (filterValue as ItemFilter) : null,
        q: (params.get('q') || '').slice(0, 100),
        page: positive(params.get('page')) ?? 1,
    };
    const refValue = params.get('ref');
    const ref = refValue && REF.test(refValue) ? refValue : null;
    if (ref && params.get('view') === 'versions')
        return {
            name: 'versions',
            language,
            ref,
            version: positive(params.get('version')),
            ...place,
        };
    if (ref) return { name: 'item', language, ref, ...place };
    const queue =
        place.kind !== null ||
        place.filter !== null ||
        place.q !== '' ||
        positive(params.get('page')) !== null;
    return queue ? { name: 'queue', language, ...place } : { name: 'start', language };
}

/** The search string for a view (with its leading `?`); empty and default values are left out. */
export function viewSearch(view: TranslationView): string {
    const next = new URLSearchParams();
    const set = (key: string, value: string | number | null | undefined) => {
        if (value !== null && value !== undefined && value !== '') next.set(key, String(value));
    };
    set('language', view.language);
    if (view.name !== 'start') {
        set('kind', view.kind);
        set('filter', view.filter);
        set('q', view.q);
        if (view.page > 1) set('page', view.page);
        // A bare queue says so with its filter, so it is not read back as the start.
        if (
            view.name === 'queue' &&
            view.kind === null &&
            view.filter === null &&
            view.q === '' &&
            view.page === 1
        )
            set('filter', 'all');
    }
    if (view.name === 'item' || view.name === 'versions') set('ref', view.ref);
    if (view.name === 'versions') {
        set('view', 'versions');
        set('version', view.version);
    }
    const text = next.toString();
    return text ? `?${text}` : '';
}

/** The queue an item or its versions were opened from. */
export function placeOf(view: TranslationView): QueuePlace {
    if (view.name === 'start') return { kind: null, filter: null, q: '', page: 1 };
    return { kind: view.kind, filter: view.filter, q: view.q, page: view.page };
}

/** Whether an item was opened from a queue (else from the start or a link). */
export function fromQueue(place: QueuePlace): boolean {
    return place.kind !== null || place.filter !== null || place.q !== '' || place.page > 1;
}
