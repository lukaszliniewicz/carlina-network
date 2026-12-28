import { __, sprintf } from '@/shared/i18n/wordpress';
import { languageName } from '@/shared/i18n/locale';

/** The one line that says a text is shown in its source language. */
export function TextFallbackLine({ requested, shown }: { requested: string; shown: string }) {
    return (
        <p role="status" className="course-text-fallback">
            {sprintf(
                /* translators: 1: the language the reader chose, 2: the language shown instead. */
                __('Not yet available in %1$s. Showing the %2$s original.', 'iarf-network'),
                languageName(requested),
                languageName(shown),
            )}
        </p>
    );
}

/** Lines of the reading column while the text loads, so the page does not jump (0: a gap). */
const SKELETON_LINES = [
    ['a', 96],
    ['b', 100],
    ['c', 88],
    ['d', 100],
    ['e', 72],
    ['gap', 0],
    ['f', 100],
    ['g', 94],
    ['h', 100],
    ['i', 60],
] as const;

export function TextBodySkeleton() {
    return (
        <div className="course-text-skeleton" aria-hidden="true">
            {SKELETON_LINES.map(([key, width]) => (
                <span
                    key={key}
                    className={width ? undefined : 'course-text-skeleton-gap'}
                    style={width ? { width: `${width}%` } : undefined}
                />
            ))}
        </div>
    );
}

export function TextLoadError({ title, onRetry }: { title: string; onRetry: () => void }) {
    return (
        <div role="alert" className="course-text-error">
            <p>
                {sprintf(
                    /* translators: %s: the title of a course text. */
                    __('“%s” could not be loaded.', 'iarf-network'),
                    title,
                )}
            </p>
            <button type="button" className="course-text-button" onClick={onRetry}>
                {__('Try again', 'iarf-network')}
            </button>
        </div>
    );
}
