import { lazy, Suspense, useRef, useState } from 'react';
import Icon from '@/shared/components/Icon';
import PendingEditorDialog from '@/shared/components/PendingEditorDialog';
import { __ } from '@/shared/i18n/wordpress';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import type { CourseTextQuickEditProps } from './courseTextQuickEditTypes';

const TextDialog = lazy(() => loadChunkWithRecovery(() => import('./CourseTextQuickEditDialog')));

export default function CourseTextQuickEdit({
    course,
    field,
    triggerLabel,
}: CourseTextQuickEditProps & { triggerLabel?: string }) {
    const [open, setOpen] = useState(false);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const close = () => {
        setOpen(false);
        triggerRef.current?.focus();
    };
    const editLabel =
        field === 'title'
            ? __('Edit title', 'iarf-network')
            : __('Edit description', 'iarf-network');
    if (!course.capabilities?.can_manage_course) return null;
    return (
        <>
            <button
                ref={triggerRef}
                type="button"
                aria-label={editLabel}
                title={editLabel}
                onClick={() => setOpen(true)}
                className={
                    triggerLabel
                        ? 'course-manager-action'
                        : 'inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-gray-500 transition-colors hover:bg-gray-100 hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary'
                }
            >
                <Icon name="pen" />
                {triggerLabel && <span>{triggerLabel}</span>}
            </button>
            {open && (
                <Suspense fallback={<PendingEditorDialog title={editLabel} onClose={close} />}>
                    <TextDialog course={course} field={field} onClose={close} />
                </Suspense>
            )}
        </>
    );
}
