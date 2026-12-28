import { pageApiError } from '@/api/lms/pages';
import { confirmDialog } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';

/**
 * Sends a change of the course. While a publication runs, the server refuses it; then this asks
 * whether the change may cancel the publication. Null when the person would rather wait.
 */
export async function sendOverPublication<T>(
    send: (supersede: { supersede_candidate?: true }) => Promise<T>,
): Promise<T | null> {
    try {
        return await send({});
    } catch (error) {
        if (pageApiError(error)?.code !== 'publication_candidate_active') throw error;
        const confirmed = await confirmDialog({
            title: __('Change it now and stop the publication?', 'iarf-network'),
            message: __(
                'A publication of this course is running. This change cancels it; it can be started again from the workspace.',
                'iarf-network',
            ),
            confirmLabel: __('Change and cancel the publication', 'iarf-network'),
            cancelLabel: __('Keep waiting', 'iarf-network'),
            tone: 'danger',
        });
        return confirmed ? send({ supersede_candidate: true }) : null;
    }
}
