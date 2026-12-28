import type { GroupMeeting } from '@/api';
import { Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { generateGCalLink } from './meetingModels';
import { saveMeetingFile } from './saveMeetingFile';

const linkClass =
    'px-3 py-2 rounded-lg border border-meeting-outline bg-meeting-surface text-meeting-body text-sm font-bold hover:bg-meeting-inset';

/** A copy of the meeting for the reader's own calendar. */
export function MeetingCalendarCopy({
    groupId,
    meeting,
}: {
    groupId: number;
    meeting: GroupMeeting;
}) {
    return (
        <section className="bg-meeting-surface border border-meeting-line rounded-xl p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <Heading as="h4" size="card" weight="bold" className="text-meeting-heading">
                    {__('Add to your calendar', 'iarf-network')}
                </Heading>
                <p className="text-sm text-meeting-muted">
                    {__('Save a personal copy of this meeting.', 'iarf-network')}
                </p>
            </div>
            <div className="flex flex-wrap gap-2">
                <a
                    href={generateGCalLink(meeting)}
                    target="_blank"
                    rel="noreferrer"
                    className={linkClass}
                >
                    {__('Google Calendar', 'iarf-network')}
                </a>
                <button
                    type="button"
                    onClick={() => saveMeetingFile(groupId, meeting)}
                    className={linkClass}
                >
                    {__('Outlook / iCal', 'iarf-network')}
                </button>
            </div>
        </section>
    );
}
