import { __ } from '@/shared/i18n/wordpress';
import type { CourseMaterialFormValue } from './courseWizardTypes';

export const settings = window.IARF_Settings || {};
export const ROOT = settings.app_root || '/network';

/** Asked before leaving a step with unsaved edits in the course form. */
export const unsavedCoursePrompt = () => ({
    title: __('Leave unsaved course changes?', 'iarf-network'),
    message: __('Save the current form first to keep your edits.', 'iarf-network'),
    confirmLabel: __('Discard unsaved changes', 'iarf-network'),
    cancelLabel: __('Keep editing', 'iarf-network'),
    tone: 'danger' as const,
});

/** Asked before leaving while a file is still being sent; leaving stops the upload. */
export const uploadLeavePrompt = () => ({
    title: __('Leave while the upload runs?', 'iarf-network'),
    message: __('The file is still being sent. Leaving now stops the upload.', 'iarf-network'),
    confirmLabel: __('Leave anyway', 'iarf-network'),
    cancelLabel: __('Stay here', 'iarf-network'),
    tone: 'danger' as const,
});

/** Asked when a file is still being sent and the form has unsaved edits: one question for both. */
export const uploadAndFormLeavePrompt = () => ({
    title: __('Leave while the upload runs?', 'iarf-network'),
    message: __(
        'The file is still being sent and the form has unsaved changes. Leaving now stops the upload and discards the changes.',
        'iarf-network',
    ),
    confirmLabel: __('Leave anyway', 'iarf-network'),
    cancelLabel: __('Stay here', 'iarf-network'),
    tone: 'danger' as const,
});

/** Shown when a Drive file is requested while a form has unsaved edits. Read when shown. */
export const DRIVE_ADOPTION_DIRTY_MESSAGE = () =>
    __(
        'Save your basic course and syllabus changes before choosing a Google Drive file.',
        'iarf-network',
    );

export const isLinkAttachment = (attachment: CourseMaterialFormValue) =>
    attachment.context === 'link';

/** Who may open a course's lessons, files and recordings: one wording wherever it shows. */
export const contentAccessLabels = (): Record<string, string> => ({
    enrollment: __('Enrolled participants only', 'iarf-network'),
    members: __('All signed-in Network members', 'iarf-network'),
    public: __('Fully public (no account needed)', 'iarf-network'),
});
