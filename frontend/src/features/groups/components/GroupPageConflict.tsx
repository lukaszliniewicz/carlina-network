import { __, sprintf } from '@/shared/i18n/wordpress';
import { formatDisplayDate } from '@/shared/utils/timezone';

type GroupPageConflictProps = {
    /** The newer version another member saved while this edit was open. */
    latest: { title: string; modified_at?: string };
    busy: boolean;
    onKeep: () => void;
    onUseLatest: () => void;
};

/**
 * Shown above an edit of a group page that was saved elsewhere. The draft stays as it is until
 * the member chooses between it and the latest version.
 */
export default function GroupPageConflict({
    latest,
    busy,
    onKeep,
    onUseLatest,
}: GroupPageConflictProps) {
    const savedAt = formatDisplayDate(latest.modified_at)?.full;
    return (
        <div
            role="alert"
            className="mb-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm"
        >
            <p className="font-bold text-gray-900">
                {__('This page was saved elsewhere while you were editing.', 'iarf-network')}
            </p>
            <p className="mt-1 text-gray-700">
                {savedAt
                    ? sprintf(
                          __(
                              'The latest version is “%s”, saved %s. Your draft is still here.',
                              'iarf-network',
                          ),
                          latest.title,
                          savedAt,
                      )
                    : sprintf(
                          __(
                              'The latest version is “%s”. Your draft is still here.',
                              'iarf-network',
                          ),
                          latest.title,
                      )}
            </p>
            <div className="mt-3 flex flex-wrap gap-2">
                <button
                    type="button"
                    disabled={busy}
                    onClick={onKeep}
                    className="min-h-10 rounded-lg bg-primary px-4 py-2 font-bold text-white disabled:opacity-50"
                >
                    {__('Keep my version', 'iarf-network')}
                </button>
                <button
                    type="button"
                    disabled={busy}
                    onClick={onUseLatest}
                    className="min-h-10 rounded-lg border border-gray-300 bg-white px-4 py-2 font-bold text-gray-700 disabled:opacity-50"
                >
                    {__('Use the latest version', 'iarf-network')}
                </button>
            </div>
        </div>
    );
}
