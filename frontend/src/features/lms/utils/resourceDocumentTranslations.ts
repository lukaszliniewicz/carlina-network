/**
 * Resource document translations (Library independent documents).
 *
 * One course/session/occurrence resource placement keeps its original primary
 * Library item association and canonical source, and may list up to 20 approved
 * alternative Library items in `document_options`. Each alternative is an
 * independently selectable Library item of its ordinary content type; PDF/EPUB
 * copies of the same edition are versions/formats of one record. There is no
 * Carlina integration and no generated translation here.
 *
 * Actual resource languages come from the Library descriptor, never from the
 * course target-language registry. Multiple same-language translations are
 * allowed and stay separate records. The source pointer is never overwritten
 * by a translated document.
 *
 * This module is pure (no network/client imports) so focused node tests can
 * import it directly. Network readers live in
 * `resourceDocumentResourceApi.ts`.
 */

import { __ } from '../../../shared/i18n/wordpress.ts';
import { languageName } from '../../../shared/i18n/locale.ts';

export type DocumentOptionSuitability =
    'complete' | 'assignment_subset' | 'supplementary' | 'unknown';

export interface ResourceDocumentOption {
    library_item_id: number;
    version_ids: number[];
    preferred_languages: string[];
    label: string;
    suitability: DocumentOptionSuitability;
    scope_note: string;
}

export interface LibraryDocumentVersion {
    id: number;
    language_codes: string[];
    file_type?: string | null;
    label?: string | null;
    reader_url?: string | null;
    download_url?: string | null;
    external_url?: string | null;
    reading_start_label?: string;
    reading_start_status?: 'assigned' | 'needs_review';
    reading_start_review_required?: boolean;
}

export interface LibraryDocumentContributor {
    id?: number;
    name: string;
    role: string;
}

export interface LibraryDocumentDescriptor {
    item_id: number;
    title: string;
    language_codes: string[];
    edition_label?: string;
    contributors: LibraryDocumentContributor[];
    provenance?: Record<string, unknown>;
    permalink?: string;
    metadata_only: boolean;
    versions: LibraryDocumentVersion[];
    access?: {
        can_read?: boolean;
        can_download?: boolean;
        reason?: string;
    };
}

/** Metadata-safe related items are keyed by `item_id`, never `id`. */
export interface LibraryRelatedItem {
    item_id: number;
    title?: string;
    relation?: string;
}

/**
 * Learner-facing Network choice (see
 * `IARF_LMS_Document_Resource_Resolver::build_choice`). The Network layer
 * renames the service descriptor `item_id` to `library_item_id` and annotates
 * the curated option. Contributors, provenance, and permalink travel on the
 * choice when the descriptor provides them. `item_id` remains accepted as a
 * legacy read alias only and is never written.
 */
export interface LearnerDocumentChoice {
    library_item_id: number;
    item_id?: number;
    title: string;
    language_codes: string[];
    edition_label?: string;
    contributors?: LibraryDocumentContributor[];
    provenance?: Record<string, unknown>;
    permalink?: string;
    metadata_only: boolean;
    versions: LibraryDocumentVersion[];
    preferred_languages: string[];
    label: string;
    suitability: DocumentOptionSuitability;
    scope_note: string;
    is_primary?: boolean;
    available?: boolean;
    unavailable_reason?: string;
    catalogue_only?: boolean;
    discovered_versions?: boolean;
}

/** Canonical Network key for a choice, with legacy `item_id` fallback. */
export const getChoiceItemId = (
    choice: Pick<LearnerDocumentChoice, 'library_item_id'> &
        Partial<Pick<LearnerDocumentChoice, 'item_id'>>,
): number => {
    const canonical = Number(choice.library_item_id || 0);
    if (Number.isFinite(canonical) && canonical > 0) return Math.trunc(canonical);
    const legacy = Math.trunc(Number(choice.item_id || 0));
    return Number.isFinite(legacy) && legacy > 0 ? legacy : 0;
};

export interface DocumentSelectionSnapshot {
    choices: LearnerDocumentChoice[];
    selected_document_item_id?: number | null;
    document_requested_language?: string;
    document_resolved_languages?: string[];
    document_fallback_used?: boolean;
    document_selection_reason?: string;
}

export const DOCUMENT_OPTIONS_MAX = 20;

const SUITABILITIES: DocumentOptionSuitability[] = [
    'complete',
    'assignment_subset',
    'supplementary',
    'unknown',
];

export const normalizeSuitability = (value: unknown): DocumentOptionSuitability =>
    SUITABILITIES.includes(value as DocumentOptionSuitability)
        ? (value as DocumentOptionSuitability)
        : 'unknown';

export const normalizePositiveInts = (value: unknown): number[] => {
    if (!Array.isArray(value)) return [];
    const unique = new Set<number>();
    value.forEach((entry) => {
        const id = Number(entry);
        if (Number.isFinite(id) && id > 0) unique.add(Math.trunc(id));
    });
    return [...unique].sort((a, b) => a - b);
};

const normalizeLanguageList = (value: unknown): string[] => {
    if (!Array.isArray(value)) return [];
    const seen = new Set<string>();
    const out: string[] = [];
    value.forEach((entry) => {
        const code = String(entry || '')
            .trim()
            .toLowerCase();
        if (code && !seen.has(code)) {
            seen.add(code);
            out.push(code);
        }
    });
    return out;
};

/** Validate, sort pins, and cap editor options without touching the primary. */
export const normalizeDocumentOptions = (value: unknown): ResourceDocumentOption[] => {
    if (!Array.isArray(value)) return [];
    const out: ResourceDocumentOption[] = [];
    const seenItems = new Set<number>();
    for (const entry of value) {
        if (out.length >= DOCUMENT_OPTIONS_MAX) break;
        if (!entry || typeof entry !== 'object') continue;
        const candidate = entry as Partial<ResourceDocumentOption>;
        const library_item_id = Math.trunc(Number(candidate.library_item_id || 0));
        if (!Number.isFinite(library_item_id) || library_item_id <= 0) continue;
        if (seenItems.has(library_item_id)) continue;
        seenItems.add(library_item_id);
        out.push({
            library_item_id,
            version_ids: normalizePositiveInts(candidate.version_ids),
            preferred_languages: normalizeLanguageList(candidate.preferred_languages),
            label: String(candidate.label || ''),
            suitability: normalizeSuitability(candidate.suitability),
            scope_note: String(candidate.scope_note || ''),
        });
    }
    return out;
};

export const cloneDocumentOptions = (
    options: ResourceDocumentOption[] | undefined | null,
): ResourceDocumentOption[] | undefined => {
    if (options === undefined || options === null) return options ?? undefined;
    return normalizeDocumentOptions(options).map((option) => ({
        ...option,
        version_ids: [...option.version_ids],
        preferred_languages: [...option.preferred_languages],
    }));
};

/**
 * Preserve `document_options` through payload clone/reorder operations.
 * The primary Library item association and canonical source are never replaced by a
 * translated document here; only the explicit options list is carried over.
 */
export const withPreservedDocumentOptions = <
    T extends { document_options?: ResourceDocumentOption[] },
>(
    target: T,
    sourceOptions: ResourceDocumentOption[] | undefined | null,
): T => {
    const preserved = cloneDocumentOptions(sourceOptions);
    if (preserved === undefined) {
        const next = { ...target };
        delete next.document_options;
        return next;
    }
    return { ...target, document_options: preserved };
};

export const reorderDocumentOptions = (
    options: ResourceDocumentOption[],
    fromIndex: number,
    toIndex: number,
): ResourceDocumentOption[] => {
    const normalized = normalizeDocumentOptions(options);
    if (
        fromIndex < 0 ||
        toIndex < 0 ||
        fromIndex >= normalized.length ||
        toIndex >= normalized.length
    )
        return normalized;
    const next = [...normalized];
    const [moved] = next.splice(fromIndex, 1);
    next.splice(toIndex, 0, moved);
    return next;
};

/** Catalogue-only/external records expose no hosted files. */
export const isCatalogueOnlyDescriptor = (
    descriptor:
        | Pick<LearnerDocumentChoice, 'metadata_only' | 'versions'>
        | Pick<LibraryDocumentDescriptor, 'metadata_only' | 'versions'>,
): boolean => {
    if (descriptor.metadata_only) return true;
    return !descriptor.versions.some((version) =>
        Boolean(version.reader_url || version.download_url),
    );
};

export const isExternalOnlyVersion = (
    version:
        | Pick<LibraryDocumentVersion, 'reader_url' | 'download_url' | 'external_url'>
        | undefined
        | null,
): boolean => {
    if (!version) return false;
    return !version.reader_url && !version.download_url && Boolean(version.external_url);
};

/** Reject javascript:/data:/vbscript: and other non-http(s)/relative URLs. */
export const isSafeHttpUrl = (rawUrl: string | null | undefined): boolean => {
    if (!rawUrl) return false;
    const trimmed = String(rawUrl).trim();
    if (!trimmed) return false;
    if (/^\s*(javascript|data|vbscript|blob|file)\s*:/i.test(trimmed)) return false;
    try {
        const url = new URL(trimmed, 'https://safe.local');
        return /^https?:$/i.test(url.protocol) && !url.username && !url.password;
    } catch {
        return false;
    }
};

export const asSafeHttpUrl = (rawUrl: string | null | undefined): string => {
    const trimmed = String(rawUrl || '').trim();
    return isSafeHttpUrl(trimmed) ? trimmed : '';
};

/** Human language name with a safe fallback to the raw code. */
export const humanLanguageName = (code: string | null | undefined): string => {
    const trimmed = String(code || '').trim();
    if (!trimmed) return '';
    return languageName(trimmed);
};

export const formatHumanLanguageList = (
    codes: Array<string | null | undefined> | null | undefined,
): string => {
    const clean = (Array.isArray(codes) ? codes : [])
        .map((code) => String(code || '').trim())
        .filter(Boolean);
    const unique: string[] = [];
    const seen = new Set<string>();
    clean.forEach((code) => {
        const key = code.toLowerCase();
        if (!seen.has(key)) {
            seen.add(key);
            unique.push(code);
        }
    });
    const names = unique.map(humanLanguageName).filter(Boolean);
    return names.length ? names.join(', ') : '';
};

/** Versions with at least one safe, addressable file link. */
export const getAccessibleVersions = (
    choice: { versions?: LibraryDocumentVersion[] | undefined | null } | undefined | null,
): LibraryDocumentVersion[] => {
    const versions = Array.isArray(choice?.versions) ? choice.versions : [];
    return versions.filter(
        (version) =>
            isSafeHttpUrl(version.reader_url) ||
            isSafeHttpUrl(version.download_url) ||
            isSafeHttpUrl(version.external_url),
    );
};

const normalizeRequestedLanguage = (value: string | null | undefined): string => {
    const code = String(value || '')
        .trim()
        .toLowerCase()
        .replace(/_/g, '-');
    return /^[a-z]{2,8}(-[a-z0-9]{1,8})*$/.test(code) ? code : '';
};

const languageFallbackChain = (requested: string): string[] => {
    const normalized = normalizeRequestedLanguage(requested);
    if (!normalized) return [];
    const parts = normalized.split('-');
    const chain: string[] = [];
    while (parts.length) {
        chain.push(parts.join('-'));
        parts.pop();
    }
    return chain;
};

/**
 * Open and Download must come from the SAME version descriptor so the reader
 * and the downloaded file cannot silently diverge across editions.
 *
 * When a requested language is supplied, the first accessible version in that
 * language wins; otherwise the first reader-capable version wins, then the
 * first download, then external. Dead/inaccessible versions are ignored.
 */
export const getChoiceVersionActions = (
    choice: { versions?: LibraryDocumentVersion[] | undefined | null } | undefined | null,
    pinnedVersionIds: number[] = [],
    requestedLanguage?: string | null,
): {
    version: LibraryDocumentVersion | null;
    readerUrl: string;
    downloadUrl: string;
    externalUrl: string;
    hasDownload: boolean;
} => {
    const accessible = getAccessibleVersions(choice);
    const pinned = normalizePositiveInts(pinnedVersionIds);
    if (pinnedVersionIds.length) {
        const pinnedVersion =
            accessible.find((candidate) => pinned.includes(Number(candidate.id))) || null;
        return {
            version: pinnedVersion,
            readerUrl: asSafeHttpUrl(pinnedVersion?.reader_url),
            downloadUrl: asSafeHttpUrl(pinnedVersion?.download_url),
            externalUrl: asSafeHttpUrl(pinnedVersion?.external_url),
            hasDownload: Boolean(asSafeHttpUrl(pinnedVersion?.download_url)),
        };
    }
    const chain = languageFallbackChain(String(requestedLanguage || ''));
    let version: LibraryDocumentVersion | null = null;
    if (chain.length) {
        for (const candidate of chain) {
            version =
                accessible.find((entry) =>
                    (entry.language_codes || []).some(
                        (code) => String(code || '').toLowerCase() === candidate,
                    ),
                ) || null;
            if (version) break;
        }
    }
    if (!version) {
        version =
            accessible.find((candidate) => Boolean(asSafeHttpUrl(candidate.reader_url))) ||
            accessible.find((candidate) => Boolean(asSafeHttpUrl(candidate.download_url))) ||
            accessible.find((candidate) => Boolean(asSafeHttpUrl(candidate.external_url))) ||
            null;
    }
    return {
        version,
        readerUrl: asSafeHttpUrl(version?.reader_url),
        downloadUrl: asSafeHttpUrl(version?.download_url),
        externalUrl: asSafeHttpUrl(version?.external_url),
        hasDownload: Boolean(asSafeHttpUrl(version?.download_url)),
    };
};

export const describeChoiceLanguages = (choice: {
    language_codes?: string[] | undefined | null;
}): string => {
    const label = formatHumanLanguageList(choice.language_codes);
    return label || __('Language not listed', 'iarf-network');
};

export const getTranslators = (choice: {
    contributors?: LibraryDocumentContributor[] | undefined | null;
}): string[] =>
    (Array.isArray(choice.contributors) ? choice.contributors : [])
        .filter(
            (contributor) =>
                String(contributor.role || '').toLowerCase() === 'translator' && contributor.name,
        )
        .map((contributor) => contributor.name);

/**
 * Choose one record, never one-entry-per-language. Duplicate same-language
 * translations stay separate choices distinguished by library item id,
 * label, and edition. An explicit learner choice wins when it names a
 * currently available approved choice. Otherwise prefer an exact
 * requested-language match among complete readable records (never a
 * supplementary/assignment_subset/unknown partial merely for language),
 * then an RFC 4647-style fallback across complete records, then the
 * original primary record. Unauthorized ids never create options.
 *
 * The server snapshot (`selected_document_item_id`) stays authoritative for
 * the automatic pick; this helper only mirrors that policy for local
 * validation so a stale explicit pin can fail closed to the server choice.
 */
export const chooseDocumentChoice = (
    snapshot: DocumentSelectionSnapshot,
    primaryDescriptor: {
        item_id?: number | string | null;
        library_item_id?: number | string | null;
    } | null,
    explicitChoiceId?: number | null,
): {
    activeItemId: number | null;
    isFallback: boolean;
    reason: string;
} => {
    const choices = Array.isArray(snapshot.choices) ? snapshot.choices : [];
    const byId = new Map<number, LearnerDocumentChoice>();
    choices.forEach((choice) => {
        const id = getChoiceItemId(choice);
        if (id > 0 && !byId.has(id)) byId.set(id, choice);
    });
    const isUsableExplicit = (id: number): boolean => {
        const choice = byId.get(id);
        return Boolean(choice) && choice?.available !== false;
    };
    const explicitId = Number(explicitChoiceId || snapshot.selected_document_item_id || 0);
    if (explicitId > 0 && isUsableExplicit(explicitId)) {
        const fromSnapshot =
            Number(snapshot.selected_document_item_id || 0) === explicitId && !explicitChoiceId;
        return {
            activeItemId: explicitId,
            isFallback: false,
            reason: fromSnapshot
                ? snapshot.document_selection_reason || 'server_choice'
                : snapshot.document_selection_reason && explicitChoiceId
                  ? snapshot.document_selection_reason
                  : 'learner_choice',
        };
    }
    const requested = normalizeRequestedLanguage(snapshot.document_requested_language);
    const readable = choices.filter((choice) => {
        if (choice.available === false) return false;
        if (choice.catalogue_only) return false;
        return getAccessibleVersions(choice).some((version) =>
            Boolean(asSafeHttpUrl(version.reader_url) || asSafeHttpUrl(version.download_url)),
        );
    });
    const complete = readable.filter((choice) => (choice.suitability || 'unknown') === 'complete');
    if (requested) {
        const exact = complete.filter((choice) =>
            (choice.language_codes || []).some(
                (code) => String(code || '').toLowerCase() === requested,
            ),
        );
        if (exact.length) {
            const preferred = exact.find((choice) =>
                (choice.preferred_languages || []).some(
                    (code) => String(code || '').toLowerCase() === requested,
                ),
            );
            if (preferred)
                return {
                    activeItemId: getChoiceItemId(preferred),
                    isFallback: false,
                    reason: 'preferred_language',
                };
            const ranked = [...exact].sort((left, right) => {
                const leftPrimary = left.is_primary ? 0 : 1;
                const rightPrimary = right.is_primary ? 0 : 1;
                if (leftPrimary !== rightPrimary) return leftPrimary - rightPrimary;
                return getChoiceItemId(left) - getChoiceItemId(right);
            });
            return {
                activeItemId: getChoiceItemId(ranked[0]),
                isFallback: false,
                reason: 'requested_language_match',
            };
        }
        const chain = languageFallbackChain(requested);
        const rankedComplete = [...complete].sort((left, right) => {
            const leftPreferred = (left.preferred_languages || []).some(
                (code) => String(code || '').toLowerCase() === requested,
            )
                ? 0
                : 1;
            const rightPreferred = (right.preferred_languages || []).some(
                (code) => String(code || '').toLowerCase() === requested,
            )
                ? 0
                : 1;
            if (leftPreferred !== rightPreferred) return leftPreferred - rightPreferred;
            const leftPrimary = left.is_primary ? 0 : 1;
            const rightPrimary = right.is_primary ? 0 : 1;
            if (leftPrimary !== rightPrimary) return leftPrimary - rightPrimary;
            return getChoiceItemId(left) - getChoiceItemId(right);
        });
        for (let depth = 1; depth < chain.length; depth += 1) {
            const candidate = chain[depth];
            const match = rankedComplete.find((choice) =>
                (choice.language_codes || []).some(
                    (code) => String(code || '').toLowerCase() === candidate,
                ),
            );
            if (match) {
                const isPreferred = (match.preferred_languages || []).some(
                    (code) => String(code || '').toLowerCase() === requested,
                );
                return {
                    activeItemId: getChoiceItemId(match),
                    isFallback: false,
                    reason: isPreferred ? 'preferred_language' : 'requested_language_match',
                };
            }
        }
    }
    const primaryId = Math.trunc(
        Number(
            primaryDescriptor?.library_item_id ||
                primaryDescriptor?.item_id ||
                (choices.length ? getChoiceItemId(choices[0]) : 0),
        ),
    );
    return {
        activeItemId: Number.isFinite(primaryId) && primaryId > 0 ? primaryId : null,
        isFallback: Boolean(snapshot.document_fallback_used ?? (requested ? true : false)),
        reason: snapshot.document_selection_reason || (requested ? 'original_fallback' : 'primary'),
    };
};

export const getDocumentResourcePath = (itemId: number | string): string =>
    `free-library/v1/items/${encodeURIComponent(String(itemId))}/document-resource`;

/**
 * Pure query builder for the Library document-resource GET. WordPress
 * accepts bracket args, so version pins travel as a real array
 * (`version_ids[]=1&version_ids[]=2`), never a comma string. The metadata
 * viewing context (`view`) is explicit so editor fetches on externally
 * owned books do not demand edit authority.
 */
export const buildDocumentResourceParams = (
    versionIds: number[] = [],
): { context: 'view'; version_ids?: number[] } => {
    const pins = normalizePositiveInts(versionIds);
    return pins.length ? { context: 'view', version_ids: pins } : { context: 'view' };
};

/** Normal Library add-item flow anchored to its translation source. */
export const buildLibraryTranslationUrl = (sourceItemId: number | string): string => {
    const settings = window.IARF_Settings || {};
    const base = String(settings.library_page_url || '/network/library').replace(/\/$/, '');
    return `${base}/add-item?translation_of=${encodeURIComponent(String(sourceItemId))}`;
};

export const formatSuitability = (suitability: DocumentOptionSuitability): string => {
    switch (suitability) {
        case 'complete':
            return 'Complete translation';
        case 'assignment_subset':
            return 'Assignment subset';
        case 'supplementary':
            return 'Supplementary';
        default:
            return 'Scope unknown';
    }
};
