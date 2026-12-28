import { syncMeetingCalendar } from '@/api';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

/**
 * A change was saved, but the calendar entry was not updated. The warning stays until it is dismissed,
 * and it offers to sync the entry again.
 */
export function warnCalendarNotUpdated(
    warning: string,
    {
        title,
        groupId,
        meetingId,
        onSynced,
    }: { title: string; groupId: number; meetingId: number; onSynced: () => void },
): void {
    toast.warning(warning, {
        title,
        duration: null,
        action: {
            label: __('Sync the calendar', 'iarf-network'),
            onClick: async () => {
                try {
                    await syncMeetingCalendar(groupId, meetingId);
                    onSynced();
                    toast.success(__('Calendar entry synced.', 'iarf-network'));
                } catch (error) {
                    toast.error(
                        getApiErrorMessage(
                            error,
                            __('Could not sync calendar event', 'iarf-network'),
                        ),
                    );
                }
            },
        },
    });
}
