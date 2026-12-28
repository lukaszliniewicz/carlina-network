import { Suspense, lazy, useState } from 'react';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { __ } from '@/shared/i18n/wordpress';
import type { SharedPage } from './CourseShareDialog';

const CourseShareDialog = lazy(() => loadChunkWithRecovery(() => import('./CourseShareDialog')));

/** The course toolbar's Share button, for every reader of a published course. */
export default function CourseShareButton({
    course,
    page,
}: {
    course: Course;
    page: SharedPage | null;
}) {
    const [open, setOpen] = useState(false);
    if (course.status !== 'published' || course.is_draft_preview) return null;
    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                aria-haspopup="dialog"
                aria-label={__('Share', 'iarf-network')}
                title={__('Share', 'iarf-network')}
                className="course-utility-button course-share-button"
            >
                <Icon name="share-nodes" />
                <span aria-hidden="true">{__('Share', 'iarf-network')}</span>
            </button>
            {open && (
                <Suspense fallback={null}>
                    <CourseShareDialog course={course} page={page} onClose={() => setOpen(false)} />
                </Suspense>
            )}
        </>
    );
}
