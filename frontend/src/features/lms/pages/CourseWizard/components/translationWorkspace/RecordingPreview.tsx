import { __, sprintf } from '@/shared/i18n/wordpress';
import type { ContentLanguage, CourseMediaTrack } from '@/types';
import LocalizedMediaPlayer from '../../../../components/LocalizedMediaPlayer';

/** The source recording, or what a learner of the target language is given. */
export default function RecordingPreview({
    entity,
    title,
    sourceLanguage,
    pageLanguage,
    mediaTracks,
    registry,
    learner = false,
    targetName = '',
    onManageMedia,
}: {
    entity: { id: number };
    title: string;
    sourceLanguage: string;
    pageLanguage: string;
    mediaTracks: CourseMediaTrack[];
    registry: ContentLanguage[];
    learner?: boolean;
    targetName?: string;
    onManageMedia?: () => void;
}) {
    const player = (
        <LocalizedMediaPlayer
            entity={{
                id: entity.id,
                title,
                source_language: sourceLanguage,
                media_tracks: mediaTracks,
            }}
            pageLanguage={pageLanguage}
            languageRegistry={registry}
        />
    );
    if (!learner)
        return (
            <>
                <div className="mb-2 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                    {__('Source recording · read only', 'iarf-network')}
                </div>
                {player}
            </>
        );
    return (
        <div className="rounded-xl border border-indigo-100 bg-indigo-50/40 p-4">
            <div className="mb-1 flex items-center justify-between gap-2">
                <div className="text-[11px] font-bold uppercase tracking-wider text-indigo-700">
                    {sprintf(__('Learner preview · %1$s', 'iarf-network'), targetName)}
                </div>
                {onManageMedia && (
                    <button
                        type="button"
                        onClick={onManageMedia}
                        className="text-xs font-bold text-primary hover:underline"
                    >
                        {__('Manage media', 'iarf-network')}
                    </button>
                )}
            </div>
            <p className="mb-3 text-xs leading-4 text-gray-600">
                {__(
                    'This is how the selected language initializes audio and captions. Viewers can still change either control independently.',
                    'iarf-network',
                )}
            </p>
            {player}
        </div>
    );
}
