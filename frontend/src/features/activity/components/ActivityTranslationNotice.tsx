import { lazy, Suspense } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';

// Loaded only where a signed-in reader sees a translation that takes suggestions, so the
// feed and the course discussions that show this notice carry none of it.
const SuggestAction = lazy(() =>
    loadChunkWithRecovery(() => import('@/features/translations/SuggestAction')),
);

const ACTION_CLASS =
    'underline text-[var(--iarf-appearance-link)] rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2';

/**
 * Shown only on a translated post: says so, and switches to the original and back. While the
 * translation shows, a signed-in reader may also suggest a correction where the feed marks the
 * post suggestible, so no post costs a request until the reader opens the form.
 */
export default function ActivityTranslationNotice({
    showOriginal,
    onToggle,
    activityId = 0,
    language = '',
    suggestible = false,
}: {
    showOriginal: boolean;
    onToggle: () => void;
    /** The post, for "Suggest a correction"; without it the action is not offered. */
    activityId?: number;
    /** The language the translation shown is in. */
    language?: string;
    /** The feed's word that this translation takes suggestions (content_translation.suggestible). */
    suggestible?: boolean;
}) {
    const state = showOriginal
        ? __('Original text', 'iarf-network')
        : __('Translated from English', 'iarf-network');
    const action = showOriginal
        ? __('Show translation', 'iarf-network')
        : __('Show original', 'iarf-network');
    const suggest =
        !showOriginal &&
        suggestible &&
        activityId > 0 &&
        language !== '' &&
        Number(window.IARF_Settings?.user_id) > 0;
    return (
        <div className="flex flex-wrap items-center gap-x-2 gap-y-1 mt-2 text-xs text-[var(--iarf-appearance-muted)]">
            <span>{state}</span>
            <span aria-hidden="true">·</span>
            <button
                type="button"
                onClick={onToggle}
                aria-pressed={showOriginal}
                className={ACTION_CLASS}
            >
                {action}
            </button>
            {suggest && (
                <Suspense fallback={null}>
                    <SuggestAction
                        activityId={activityId}
                        language={language}
                        className={ACTION_CLASS}
                    />
                </Suspense>
            )}
        </div>
    );
}
