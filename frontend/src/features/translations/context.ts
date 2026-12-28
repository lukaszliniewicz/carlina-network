/**
 * What every Translations view shares: the provider's summary, the person, and moving
 * between views on the route's own address (route.ts) through the app's router.
 */
import { createContext, use } from 'react';
import type { TranslationView } from './route';
import type { TranslationSummary } from './types';

export interface GoOptions {
    /** The line the next view shows in its status line: what just happened. */
    status?: string;
    replace?: boolean;
    /** Skip the question asked before unsaved corrections are left behind. */
    force?: boolean;
}

export interface ReviewContextValue {
    summary: TranslationSummary;
    /** The line carried to this view by the act that opened it. */
    status: string;
    go: (view: TranslationView, options?: GoOptions) => Promise<boolean>;
    /** The app-relative address of a view, for links. */
    href: (view: TranslationView) => string;
    /** Whether the view changed inside the page (once): its heading then takes focus. */
    consumeMoved: () => boolean;
    /** Where the reader's sign-in page is, back to this address afterwards. */
    loginUrl: string;
}

export const ReviewContext = createContext<ReviewContextValue | null>(null);

export function useReview(): ReviewContextValue {
    const value = use(ReviewContext);
    if (!value) throw new Error('useReview must be used inside the Translations page');
    return value;
}
