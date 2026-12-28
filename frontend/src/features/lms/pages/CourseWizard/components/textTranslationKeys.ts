/** Query keys for texts in the translation workspace, shared by the outline and the review. */
export const pageTranslationQueryKey = (courseId: number, pageId: number, language: string) => [
    'lms-page-translation',
    courseId,
    pageId,
    language,
];

/** One language's section headings (P7): the outline's count and the headings panel. */
export const sectionHeadingsQueryKey = (courseId: number, language: string) => [
    'lms-section-headings',
    courseId,
    language,
];

/** The outline's reads of one language, whichever texts they name. */
export const outlineStatusQueryScope = (courseId: number, language: string) => [
    ...sectionHeadingsQueryKey(courseId, language),
    'outline',
];

/** The outline's headings and each text's status in one language, read in one request. Under the headings key, so one invalidation reaches both. */
export const outlineStatusQueryKey = (
    courseId: number,
    language: string,
    pageIds: readonly number[],
) => [...outlineStatusQueryScope(courseId, language), pageIds.join(',')];
