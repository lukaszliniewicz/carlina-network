/**
 * Whether the catalogue has an answer for its list of courses. A first load that failed is not
 * an answer: "No courses" may be said only once a list has come back.
 */
export type CatalogueListState = 'loading' | 'failed' | 'answered';

export const catalogueListState = ({
    isLoading,
    isLoadingError,
}: {
    isLoading: boolean;
    isLoadingError: boolean;
}): CatalogueListState => {
    if (isLoadingError) return 'failed';
    return isLoading ? 'loading' : 'answered';
};
