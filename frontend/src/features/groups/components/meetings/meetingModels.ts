import type {
    DocItem,
    GroupMeeting,
    MeetingArtifactKind,
    MeetingDriveSearchResult,
    MeetingPhase,
    MeetingStorageProvider,
    MeetingType,
} from '@/api';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { formatEventDate } from '@/shared/utils/timezone';

export const ROOT = window.IARF_Settings?.app_root || '/network';
export const artifactKinds: MeetingArtifactKind[] = [
    'agenda',
    'minutes',
    'transcript',
    'recording',
    'package',
    'substantive',
    'other',
];

/**
 * Titles used for documents the frontend creates stay in English: they are
 * stored and then read by every member, whatever the creator's language.
 */
export const kindTitles: Record<string, string> = {
    agenda: 'Agenda',
    minutes: 'Minutes',
    transcript: 'Transcript',
    recording: 'Recording',
    package: 'Meeting Package',
    substantive: 'Substantive Document',
    other: 'Other',
};

/** The same kinds as reader-facing labels in the current locale. */
export const kindLabels = (): Record<string, string> => ({
    agenda: __('Agenda', 'iarf-network'),
    minutes: __('Minutes', 'iarf-network'),
    transcript: __('Transcript', 'iarf-network'),
    recording: __('Recording', 'iarf-network'),
    package: __('Meeting Package', 'iarf-network'),
    substantive: __('Substantive Document', 'iarf-network'),
    other: __('Other', 'iarf-network'),
});

export const getArtifactIcon = (kind: string) => {
    switch (kind) {
        case 'recording':
            return 'video';
        case 'agenda':
            return 'list-check';
        case 'minutes':
            return 'pen-to-square';
        case 'transcript':
            return 'audio-description';
        case 'package':
            return 'box-archive';
        case 'substantive':
            return 'file-shield';
        default:
            return 'file-lines';
    }
};

export function generateGCalLink(meeting: GroupMeeting) {
    if (!meeting.start_at) return '';
    const startAtIso = meeting.start_at.includes('T')
        ? meeting.start_at
        : meeting.start_at.replace(' ', 'T') + 'Z';
    const startTs = new Date(startAtIso).getTime();
    const duration = meeting.duration_minutes || 60;
    const endTs = startTs + duration * 60 * 1000;

    const formatDate = (d: Date) => {
        return d.toISOString().replace(/[-:]/g, '').split('.')[0] + 'Z';
    };

    const dates = `${formatDate(new Date(startTs))}/${formatDate(new Date(endTs))}`;
    const title = encodeURIComponent(meeting.title || __('Meeting', 'iarf-network'));

    let descText = meeting.description ? meeting.description.replace(/<[^>]*>/g, '') : '';
    if (meeting.zoom_join_url) {
        descText += `\n\n${sprintf(__('Zoom Link: %s', 'iarf-network'), meeting.zoom_join_url)}`;
        if (meeting.zoom_passcode) {
            descText += `\n${sprintf(__('Passcode: %s', 'iarf-network'), meeting.zoom_passcode)}`;
        }
    }
    const details = encodeURIComponent(descText);
    const location = encodeURIComponent(meeting.zoom_join_url || '');

    return `https://calendar.google.com/calendar/render?action=TEMPLATE&text=${title}&dates=${dates}&details=${details}&location=${location}`;
}

export function groupMeetingsByMonth(meetings: GroupMeeting[]) {
    return meetings.reduce((acc: Record<string, GroupMeeting[]>, meeting) => {
        const date = formatEventDate(meeting.start_at, 'event', meeting.timezone);
        const key =
            date?.dateObj.toLocaleDateString(displayLocale(), { month: 'long', year: 'numeric' }) ||
            __('Unscheduled', 'iarf-network');
        acc[key] = acc[key] || [];
        acc[key].push(meeting);
        return acc;
    }, {});
}

export function buildMeetingSections(
    meetings: GroupMeeting[],
    types: MeetingType[],
    typeId: string,
) {
    const selectedType = types.find((type) => String(type.id) === typeId);
    if (!typeId && types.length > 1) {
        const typeOrder = new Map<number, number>(
            types.map((type, index) => [Number(type.id), index]),
        );
        const buckets = new Map<
            string,
            { key: string; title: string; color?: string; meetings: GroupMeeting[]; order: number }
        >();

        meetings.forEach((meeting) => {
            const key = meeting.type_id ? String(meeting.type_id) : 'none';
            if (!buckets.has(key)) {
                const type = types.find((item) => Number(item.id) === Number(meeting.type_id));
                buckets.set(key, {
                    key,
                    title: type?.name || meeting.type_name || __('No meeting type', 'iarf-network'),
                    color: type?.color || meeting.type_color,
                    meetings: [],
                    order: meeting.type_id ? (typeOrder.get(Number(meeting.type_id)) ?? 999) : 1000,
                });
            }
            buckets.get(key)!.meetings.push(meeting);
        });

        return [...buckets.values()]
            .sort((a, b) => a.order - b.order || a.title.localeCompare(b.title))
            .map((section) => ({ ...section, months: groupMeetingsByMonth(section.meetings) }));
    }

    return [
        {
            key: typeId || 'all',
            title: selectedType?.name || __('Meetings', 'iarf-network'),
            color: selectedType?.color,
            meetings,
            months: groupMeetingsByMonth(meetings),
        },
    ];
}

export type MeetingArtifactSource =
    | 'google_doc'
    | 'drive_link'
    | 'drive_shortcut'
    | 'drive_copy'
    | 'folder_file'
    | 'upload'
    | 'external';

export interface MeetingArtifactDraft {
    shared_with_calendar?: boolean;
    kind: MeetingArtifactKind;
    title: string;
    source: MeetingArtifactSource;
    gdrive_file_id: string;
    url: string;
    /** Not shown by the editor; a material keeps what it was saved with. */
    google_type?: 'doc' | 'sheet';
    origin?: string;
}

export interface MeetingArtifactCreatorDraft extends MeetingArtifactDraft {
    provider: MeetingStorageProvider;
    google_type: 'doc' | 'sheet';
}

export type SelectableDriveFile = MeetingDriveSearchResult | DocItem;

/**
 * Where a meeting stands now. The server's answer is used when it has one; an answer from before it
 * did is read from the start time and the length. A meeting with no length is never called over.
 */
export function meetingPhase(meeting: GroupMeeting, now = Date.now()): MeetingPhase | null {
    if (meeting.phase) return meeting.phase;
    const start = meeting.start_at ? Date.parse(meeting.start_at) : Number.NaN;
    if (Number.isNaN(start)) return null;
    const parsedEnd = meeting.ends_at ? Date.parse(meeting.ends_at) : Number.NaN;
    const hasLength = meeting.duration_minutes > 0;
    if (Number.isNaN(parsedEnd) && !hasLength) return now >= start ? 'now' : 'upcoming';
    const end = Number.isNaN(parsedEnd) ? start + meeting.duration_minutes * 60_000 : parsedEnd;
    if (now >= end) return 'past';
    return now >= start ? 'now' : 'upcoming';
}
