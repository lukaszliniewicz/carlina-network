import type { CourseLocalizationStatus } from '@/types';

/**
 * A draft that carries a review note. The note stands above the translation, and the outline
 * marks the item, until the translation is sent again (once it is in review, the note is
 * kept on the item but no longer shown here).
 */
export const carriesReviewNote = (
    status: CourseLocalizationStatus,
    note: string | null | undefined,
): boolean => status === 'draft' && Boolean(note?.trim());
