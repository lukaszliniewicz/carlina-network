import React from 'react';
import type { ContentLanguage, Course, CourseSyllabusItem } from '@/types';
import PendingEditorDialog from '@/shared/components/PendingEditorDialog';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { __ } from '@/shared/i18n/wordpress';

const CourseRecordingDialog = React.lazy(() =>
    loadChunkWithRecovery(() => import('../../components/CourseRecordingDialog')),
);

/** The session's recording, edited from the item's own menu. */
export default function CourseRecordingEditor({
    course,
    session,
    languages,
    onClose,
}: {
    course: Course;
    session: CourseSyllabusItem;
    languages: ContentLanguage[];
    onClose: () => void;
}) {
    return (
        <React.Suspense
            fallback={
                <PendingEditorDialog
                    title={__('Session recording', 'iarf-network')}
                    onClose={onClose}
                />
            }
        >
            <CourseRecordingDialog
                course={course}
                session={session}
                languages={languages}
                onClose={onClose}
            />
        </React.Suspense>
    );
}
