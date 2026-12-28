import type { Course } from '@/types';
import { __, sprintf } from '../../../shared/i18n/wordpress.ts';
import { normalizeCoverPosition, type CoverPosition } from '../../../shared/media/coverPosition.ts';

export interface CatalogueCardImage {
    url: string;
    srcset?: string;
    sizes?: string;
    originalUrl: string;
    width?: number;
    height?: number;
    alt: string;
    position: CoverPosition;
}

export interface PageCoverImage {
    url: string;
    srcset?: string;
    sizes?: string;
    originalUrl: string;
    width?: number;
    height?: number;
    alt: string;
    position: CoverPosition;
}

type CatalogueIdentity = Pick<
    Course,
    | 'catalogue_image_attachment_id'
    | 'catalogue_image_thumbnail_path'
    | 'catalogue_image_url'
    | 'catalogue_image_uses_cover'
>;

const textOrEmpty = (value: unknown): string => (typeof value === 'string' ? value : '');

const numberOrUndefined = (value: unknown): number | undefined =>
    typeof value === 'number' && Number.isFinite(value) ? value : undefined;

const hasStoredCatalogueIdentity = (course: CatalogueIdentity | null | undefined): boolean => {
    if (!course) return false;
    if (Number(course.catalogue_image_attachment_id || 0) > 0) return true;
    if (textOrEmpty(course.catalogue_image_thumbnail_path).trim() !== '') return true;
    if (textOrEmpty(course.catalogue_image_url).trim() !== '') return true;
    return false;
};

/**
 * Whether the catalogue card reuses the page cover image.
 *
 * The backend always projects EFFECTIVE catalogue delivery fields, so a
 * fallback read carries the cover URL (and possibly the cover attachment
 * id). The explicit catalogue_image_uses_cover flag is the only reliable
 * identity signal when present; the stored-identity triple is the legacy
 * fallback for rows and snapshots that predate the flag.
 */
export const usesCatalogueCover = (course: CatalogueIdentity | null | undefined): boolean => {
    if (!course) return true;
    if (typeof course.catalogue_image_uses_cover === 'boolean')
        return course.catalogue_image_uses_cover;
    return !hasStoredCatalogueIdentity(course);
};

export const hasCustomCatalogueImage = (course: CatalogueIdentity | null | undefined): boolean =>
    !usesCatalogueCover(course);

export const resolvePageCoverImage = (
    course:
        | Pick<
              Course,
              | 'image_url'
              | 'image_srcset'
              | 'image_sizes'
              | 'image_original_url'
              | 'image_width'
              | 'image_height'
              | 'image_alt'
              | 'image_position'
              | 'title'
          >
        | null
        | undefined,
): PageCoverImage => {
    const url = textOrEmpty(course?.image_url);
    const originalUrl = textOrEmpty(course?.image_original_url) || url;
    return {
        url,
        srcset: textOrEmpty(course?.image_srcset) || undefined,
        sizes: textOrEmpty(course?.image_sizes) || undefined,
        originalUrl,
        width: numberOrUndefined(course?.image_width),
        height: numberOrUndefined(course?.image_height),
        alt:
            textOrEmpty(course?.image_alt) ||
            (course && 'title' in course && typeof course.title === 'string' && course.title
                ? sprintf(
                      /* translators: %s: the course title. */
                      __('%s course image', 'iarf-network'),
                      course.title,
                  )
                : __('Course image', 'iarf-network')),
        position: normalizeCoverPosition(course?.image_position),
    };
};

export const resolveCatalogueCardImage = (
    course: Course | null | undefined,
): CatalogueCardImage => {
    const page = resolveHeroCoverImage(course);
    const custom = hasCustomCatalogueImage(course);
    const catalogueUrl = textOrEmpty(course?.catalogue_image_url);
    const url = catalogueUrl !== '' ? catalogueUrl : page.url;
    const catalogueText = (value: unknown): string => textOrEmpty(value);
    const pickText = (
        catalogueValue: unknown,
        pageValue: string | undefined,
    ): string | undefined => {
        if (catalogueText(catalogueValue) !== '') return catalogueText(catalogueValue);
        if (!custom) return pageValue;
        return undefined;
    };
    const catalogueOriginal = textOrEmpty(course?.catalogue_image_original_url);
    return {
        url,
        srcset: pickText(course?.catalogue_image_srcset, page.srcset),
        sizes: pickText(course?.catalogue_image_sizes, page.sizes),
        originalUrl: catalogueOriginal !== '' ? catalogueOriginal : custom ? url : page.originalUrl,
        width:
            numberOrUndefined(course?.catalogue_image_width) ?? (custom ? undefined : page.width),
        height:
            numberOrUndefined(course?.catalogue_image_height) ?? (custom ? undefined : page.height),
        alt: textOrEmpty(course?.catalogue_image_alt) || page.alt,
        position:
            course?.catalogue_image_position !== undefined &&
            course?.catalogue_image_position !== null
                ? normalizeCoverPosition(course.catalogue_image_position)
                : normalizeCoverPosition(course?.image_position),
    };
};

/** The server resolves the shared schedule; manual image fields stay editable. */
export const resolveHeroCoverImage = (course: Course | null | undefined): PageCoverImage => {
    const hero = course?.hero_image;
    if (!hero) return resolvePageCoverImage(course);
    return {
        url: textOrEmpty(hero.url),
        originalUrl: textOrEmpty(hero.original_url) || textOrEmpty(hero.url),
        srcset: textOrEmpty(hero.srcset) || undefined,
        sizes: textOrEmpty(hero.sizes) || undefined,
        width: numberOrUndefined(hero.width),
        height: numberOrUndefined(hero.height),
        alt: textOrEmpty(hero.alt) || course.title,
        position: normalizeCoverPosition(hero.position),
    };
};

export const catalogueCardPosition = (
    course: Pick<Course, 'catalogue_image_position' | 'image_position'> | null | undefined,
): CoverPosition =>
    course?.catalogue_image_position !== undefined && course?.catalogue_image_position !== null
        ? normalizeCoverPosition(course.catalogue_image_position)
        : normalizeCoverPosition(course?.image_position);

export const isCatalogueFallbackToPageCover = (course: Course | null | undefined): boolean =>
    usesCatalogueCover(course);

export type CatalogueImageDraft = {
    usesCover: boolean;
    imageUrl: string;
    attachmentId: number;
    thumbnailPath: string;
    position: CoverPosition;
};

export type CatalogueImageWrite = {
    catalogue_image_url: string;
    catalogue_image_attachment_id: number;
    catalogue_image_thumbnail_path: string;
    catalogue_image_position: CoverPosition;
    expected_revision: number;
};

/**
 * Build the catalogue write payload from editor draft state.
 *
 * A fallback draft always writes an empty identity so the card keeps
 * tracking the cover; the stored card crop travels explicitly and is never
 * derived from the page crop here.
 */
export const buildCatalogueImageWrite = (
    draft: CatalogueImageDraft,
    revision: number,
): CatalogueImageWrite => ({
    catalogue_image_url: draft.usesCover ? '' : draft.imageUrl,
    catalogue_image_attachment_id: draft.usesCover ? 0 : draft.attachmentId,
    catalogue_image_thumbnail_path: draft.usesCover ? '' : draft.thumbnailPath,
    catalogue_image_position: normalizeCoverPosition(draft.position),
    expected_revision: revision,
});
