/** The composer's one label style, shared by FieldLabel and the recommendation fields. */
export const composerLabelClassName =
    'block text-xs font-bold text-gray-700 uppercase tracking-wide';

/** Help under a recommendation field or choice. */
export const composerHelpClassName = 'text-xs leading-5 text-gray-500';

/** Book providers the Library's search answers from, by their own names. */
export const bookProviderName = (provider?: string): string =>
    provider === 'openlibrary' ? 'Open Library' : provider === 'google' ? 'Google Books' : '';
