import type { GroupMeeting, MeetingType } from '@/api';
import Icon from '@/shared/components/Icon';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { formatEventDate } from '@/shared/utils/timezone';
import { buildMeetingSections } from './meetingModels';

type MeetingCollectionProps = {
    id: string;
    title: string;
    emptyMessage: string;
    meetings: GroupMeeting[];
    sections: ReturnType<typeof buildMeetingSections>;
    types: MeetingType[];
    typeId: string;
    displayTimezone: string;
    isLoading: boolean;
    canManage?: boolean;
    onCreate?: () => void;
    onOpen: (meeting: GroupMeeting) => void;
    hasMore?: boolean;
    onLoadMore?: () => void;
    isLoadingMore?: boolean;
    loadMoreLabel?: string;
    errorMessage?: string;
    onRetry?: () => void;
};

export function MeetingCollection({
    id,
    title,
    emptyMessage,
    meetings,
    sections,
    types,
    typeId,
    displayTimezone,
    isLoading,
    canManage = false,
    onCreate,
    onOpen,
    hasMore = false,
    onLoadMore,
    isLoadingMore = false,
    loadMoreLabel = __('Load 5 more past meetings', 'iarf-network'),
    errorMessage,
    onRetry,
}: MeetingCollectionProps) {
    return (
        <section
            aria-labelledby={id}
            className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6"
        >
            <div className="mb-6 flex items-center gap-3 border-b border-gray-200 pb-4">
                <h3 id={id} className="text-xl font-heading font-bold text-gray-900">
                    {title}
                </h3>
                {!isLoading && (
                    <span className="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-bold text-gray-500">
                        {meetings.length}
                    </span>
                )}
            </div>

            {errorMessage && (
                <div
                    role="alert"
                    className="mb-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800"
                >
                    <p>{errorMessage}</p>
                    {onRetry && (
                        <button
                            type="button"
                            onClick={onRetry}
                            disabled={isLoadingMore}
                            className="mt-2 font-bold underline disabled:opacity-50"
                        >
                            {__('Retry loading meetings', 'iarf-network')}
                        </button>
                    )}
                </div>
            )}
            {isLoading ? (
                <div className="py-12 text-center text-gray-500" role="status">
                    <Icon name="spinner" className="animate-spin text-2xl" />{' '}
                    {__('Loading meetings...', 'iarf-network')}
                </div>
            ) : meetings.length === 0 ? (
                errorMessage ? null : (
                    <div className="rounded-xl border-2 border-dashed border-gray-200 bg-gray-50 py-10 text-center">
                        <Icon name="calendar-check" className="mb-3 text-3xl text-gray-300" />
                        <p className="font-medium text-gray-500">{emptyMessage}</p>
                        {canManage && onCreate && (
                            <button
                                onClick={onCreate}
                                className="mt-2 text-sm font-bold text-primary hover:underline"
                            >
                                {__('Create a meeting', 'iarf-network')}
                            </button>
                        )}
                    </div>
                )
            ) : (
                <div className="space-y-9">
                    {sections.map((section) => (
                        <div key={section.key} className="space-y-5">
                            {!typeId && types.length > 1 && (
                                <div className="flex items-center gap-3">
                                    <span
                                        className="h-2.5 w-2.5 rounded-full"
                                        style={{ backgroundColor: section.color || '#94a3b8' }}
                                    />
                                    <h4 className="font-heading text-lg font-bold text-gray-900">
                                        {section.title}
                                    </h4>
                                    <span className="text-xs font-bold text-gray-500">
                                        {section.meetings.length}
                                    </span>
                                    <div className="h-px flex-1 bg-gray-200" />
                                </div>
                            )}
                            <div className="space-y-8">
                                {(Object.entries(section.months) as [string, GroupMeeting[]][]).map(
                                    ([label, items]) => (
                                        <div key={`${section.key}-${label}`}>
                                            <div className="mb-4 flex items-center gap-4">
                                                <h5 className="font-heading text-base font-bold text-gray-700">
                                                    {label}
                                                </h5>
                                                <div className="h-px flex-1 bg-gray-200" />
                                            </div>
                                            <div className="space-y-3">
                                                {items.map((meeting) => (
                                                    <MeetingRow
                                                        key={meeting.id}
                                                        meeting={meeting}
                                                        displayTimezone={displayTimezone}
                                                        onOpen={() => onOpen(meeting)}
                                                    />
                                                ))}
                                            </div>
                                        </div>
                                    ),
                                )}
                            </div>
                        </div>
                    ))}
                    {hasMore && onLoadMore && (
                        <div className="flex justify-center border-t border-gray-100 pt-5">
                            <button
                                type="button"
                                onClick={onLoadMore}
                                disabled={isLoadingMore}
                                className="min-h-10 rounded-lg border border-primary bg-white px-5 py-2 text-sm font-bold text-primary disabled:opacity-50"
                            >
                                {isLoadingMore ? __('Loading…', 'iarf-network') : loadMoreLabel}
                            </button>
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}

export function MeetingRow({
    meeting,
    displayTimezone,
    onOpen,
}: {
    meeting: GroupMeeting;
    displayTimezone: string;
    onOpen: () => void;
}) {
    const date = meeting.start_at
        ? formatEventDate(meeting.start_at, displayTimezone, meeting.timezone)
        : null;
    /* translators: Short badge on a meeting or card whose date a scheduling poll is still choosing. */
    const pollBadge = _x('Poll', 'scheduling poll', 'iarf-network');
    return (
        <button
            onClick={onOpen}
            className="group w-full text-left flex items-center bg-white border border-border rounded-xl p-4 hover:shadow-md transition-all"
        >
            <div className="flex-shrink-0 w-16 text-center mr-5 border-r border-gray-100 pr-5">
                <div className="text-xs font-bold text-primary uppercase">
                    {date?.month || pollBadge}
                </div>
                <div className="text-2xl font-bold text-gray-800 leading-none my-1">
                    {date?.day || '?'}
                </div>
                <div className="text-xs text-gray-500">
                    {date?.dateObj.toLocaleDateString(displayLocale(), { weekday: 'short' }) ||
                        __('Pending', 'iarf-network')}
                </div>
            </div>
            <div className="flex-1 min-w-0">
                <div className="flex items-center gap-2 mb-1">
                    {meeting.type_name && (
                        <span className="inline-flex items-center gap-1 text-xs font-bold px-2 py-0.5 rounded-full bg-gray-100 text-gray-700">
                            <span
                                className="w-2 h-2 rounded-full"
                                style={{ backgroundColor: meeting.type_color || '#246FBD' }}
                            ></span>
                            {meeting.type_name}
                        </span>
                    )}
                    {meeting.calendar_event_id ? (
                        <span className="text-xs text-green-700 font-bold">
                            {__('Calendar', 'iarf-network')}
                        </span>
                    ) : null}
                    {meeting.zoom_join_url ? (
                        <span className="text-xs text-blue-700 font-bold">Zoom</span>
                    ) : null}
                    {meeting.status === 'polling' ? (
                        <span className="text-xs text-amber-700 font-bold">{pollBadge}</span>
                    ) : null}
                </div>
                <h4 className="font-heading font-bold text-lg text-gray-900 group-hover:text-primary transition-colors truncate">
                    {meeting.title}
                </h4>
                <div className="flex flex-wrap gap-x-5 gap-y-1 mt-1 text-sm text-gray-600">
                    <span>
                        <Icon name="clock" className="text-gray-400 mr-2" />
                        {date ? (
                            <>
                                {date.time}{' '}
                                <span className="text-xs text-gray-500">({date.label})</span>
                            </>
                        ) : (
                            __('Date poll open', 'iarf-network')
                        )}
                    </span>
                    <span>
                        <Icon name="hourglass-half" className="text-gray-400 mr-2" />
                        {sprintf(__('%d min', 'iarf-network'), meeting.duration_minutes)}
                    </span>
                    <span>
                        <Icon name="folder" className="text-gray-400 mr-2" />
                        {meeting.storage_provider === 'gdrive'
                            ? __('Google Drive', 'iarf-network')
                            : __('Private files', 'iarf-network')}
                    </span>
                </div>
            </div>
            <Icon
                name="chevron-right"
                className="text-gray-300 group-hover:text-primary transition-colors"
            />
        </button>
    );
}
