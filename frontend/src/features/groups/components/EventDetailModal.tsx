import { promptDialog, toast } from '@/shared/feedback';
import React, { useState, useId } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { eventDate } from './eventDate';
import { deleteEvent } from '@/api';
import AttendanceReplies from '@/shared/attendance/AttendanceReplies';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '../../../shared/components/Icon';
import { HeaderRow } from '@/shared/components/ui';
import SafeHtml from '@/shared/components/SafeHtml';
import type { CalendarEvent } from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { resolveSafeNavigationUrl } from '@/shared/navigation/safeNavigation';
import useModalDialog from '@/shared/components/ui/useModalDialog';

type DeleteRequest = { deleteSeries: boolean; reason?: string };

interface EventDetailModalProps {
    event: CalendarEvent;
    onClose: () => void;
    onEdit: () => void;
    canEdit: boolean;
    displayTimezone: string;
    onCopyLink?: (event: React.MouseEvent, eventId: number) => void;
}

export default function EventDetailModal({
    event,
    onClose,
    onEdit,
    canEdit,
    displayTimezone,
    onCopyLink,
}: EventDetailModalProps) {
    const queryClient = useQueryClient();
    const [showDeleteConfirm, setShowDeleteConfirm] = useState(false);

    const deleteMutation = useMutation({
        mutationFn: ({ deleteSeries, reason }: DeleteRequest) => {
            // A single event goes to Trash with the optional reason. A whole series is removed for good,
            // because the server trashes one occurrence at a time.
            if (deleteSeries) {
                return deleteEvent(event.id, { delete_series: true });
            }
            return deleteEvent(event.id, { force: false, reason });
        },
        onSuccess: (_data, { deleteSeries }) => {
            queryClient.invalidateQueries({ queryKey: ['group-events'] });
            if (!deleteSeries) {
                toast.success(__('Event moved to Trash.', 'iarf-network'));
            }
            onClose();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to delete event', 'iarf-network'))),
    });

    const moveToTrash = async () => {
        // The reason is for the person who created the event, so nobody is asked about their own.
        if (
            event.created_by &&
            Number(event.created_by) === Number(window.IARF_Settings?.user_id)
        ) {
            deleteMutation.mutate({ deleteSeries: false });
            return;
        }
        const reason = await promptDialog(
            __(
                'The event will move to Trash. If you give a reason, it is emailed to the person who created the event. Leave the box empty to move it without an email.',
                'iarf-network',
            ),
        );
        if (reason === null) {
            return;
        }
        deleteMutation.mutate({ deleteSeries: false, reason: reason.trim() });
    };

    const dateInfo = eventDate(event, displayTimezone);
    const isMultiSession =
        event.event_type === 'parent' || (event.sessions && event.sessions.length > 0);
    const isRecurringSeries = !!event.recurrence_id;
    const isChildSession = event.event_type === 'session';

    // Helper for sessions
    const renderSession = (session: CalendarEvent) => {
        const sDate = eventDate(session, displayTimezone);
        return (
            <div
                key={session.id}
                className="bg-gray-50 p-3 rounded border border-gray-100 flex justify-between items-center text-sm"
            >
                <span className="font-medium text-gray-700">{session.title}</span>
                <span className="text-gray-500 whitespace-nowrap">{sDate?.full}</span>
            </div>
        );
    };
    const onlineHref = resolveSafeNavigationUrl(event.online_link, window.location.origin)?.href;
    const registrationHref = resolveSafeNavigationUrl(
        event.registration_link,
        window.location.origin,
    )?.href;

    const titleId = useId();
    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10050] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4 animate-fade-in"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white w-full max-w-2xl max-h-[90vh] rounded-xl shadow-2xl flex flex-col overflow-hidden"
                >
                    {/* Header Image or Colored Bar */}
                    <div className="relative h-48 bg-gray-100 flex-shrink-0">
                        {event.image_url ? (
                            <img
                                src={event.image_url}
                                alt=""
                                className="w-full h-full object-cover"
                            />
                        ) : (
                            <div className="w-full h-full bg-gradient-to-r from-primary to-primary-dark flex items-center justify-center text-white/20">
                                <Icon name="calendar" className="text-6xl" />
                            </div>
                        )}
                        <div className="absolute top-4 right-4 flex gap-2">
                            {onCopyLink && (
                                <button
                                    type="button"
                                    onClick={(e) => onCopyLink(e, event.id)}
                                    className="w-8 h-8 flex items-center justify-center bg-black/30 hover:bg-black/50 text-white rounded-full transition-colors backdrop-blur-sm"
                                    aria-label={__('Copy Link', 'iarf-network')}
                                    title={__('Copy Link', 'iarf-network')}
                                >
                                    <Icon name="link" />
                                </button>
                            )}
                            <button
                                aria-label={__('Close', 'iarf-network')}
                                type="button"
                                onClick={onClose}
                                className="w-8 h-8 flex items-center justify-center bg-black/30 hover:bg-black/50 text-white rounded-full transition-colors backdrop-blur-sm"
                            >
                                <Icon name="times" />
                            </button>
                        </div>
                    </div>

                    {/* Content */}
                    <div className="p-6 overflow-y-auto custom-scrollbar flex-1">
                        <HeaderRow
                            size="md"
                            className="mb-3"
                            actions={
                                <div className="flex gap-2 flex-shrink-0">
                                    {canEdit && (
                                        <button
                                            type="button"
                                            onClick={onEdit}
                                            className="text-sm font-bold text-gray-500 hover:text-primary flex items-center gap-1 bg-gray-100 hover:bg-blue-50 px-3 py-1.5 rounded transition-colors"
                                        >
                                            <Icon name="pen" /> {__('Edit', 'iarf-network')}
                                        </button>
                                    )}
                                    {canEdit && (
                                        <button
                                            type="button"
                                            onClick={() => setShowDeleteConfirm(true)}
                                            className="text-sm font-bold text-gray-600 hover:text-red-600 flex items-center gap-1 bg-gray-100 hover:bg-red-50 px-3 py-1.5 rounded transition-colors"
                                            aria-label={__('Delete event', 'iarf-network')}
                                            title={__('Delete event', 'iarf-network')}
                                        >
                                            <Icon name="trash" />
                                        </button>
                                    )}
                                </div>
                            }
                        >
                            <h2
                                id={titleId}
                                className="text-2xl font-heading font-bold text-gray-900 leading-tight"
                            >
                                {event.title}
                            </h2>
                        </HeaderRow>

                        {/* Series / Type Badges */}
                        <div className="flex flex-wrap gap-2 mb-4">
                            {isRecurringSeries && (
                                <span className="inline-flex items-center gap-1.5 text-xs font-bold bg-violet-50 text-violet-700 border border-violet-200 px-2.5 py-1 rounded-full">
                                    <Icon name="rotate" /> {__('Recurring Series', 'iarf-network')}
                                </span>
                            )}
                            {isChildSession && (
                                <span className="inline-flex items-center gap-1.5 text-xs font-bold bg-blue-50 text-blue-700 border border-blue-200 px-2.5 py-1 rounded-full">
                                    <Icon name="layer-group" /> {__('Session', 'iarf-network')}
                                </span>
                            )}
                            {isMultiSession && !isChildSession && (
                                <span className="inline-flex items-center gap-1.5 text-xs font-bold bg-indigo-50 text-indigo-700 border border-indigo-200 px-2.5 py-1 rounded-full">
                                    <Icon name="layer-group" />{' '}
                                    {__('Multi-session', 'iarf-network')}
                                </span>
                            )}
                        </div>

                        {/* Meta Grid */}
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-6 text-sm text-gray-600">
                            <div className="flex items-center gap-3">
                                <div className="w-8 h-8 rounded-full bg-primary-subtle text-primary flex items-center justify-center flex-shrink-0">
                                    <Icon name="clock" />
                                </div>
                                <div>
                                    <div className="font-bold text-gray-900">{dateInfo?.full}</div>
                                    <div className="text-xs text-gray-500">
                                        {dateInfo?.label || dateInfo?.time}
                                    </div>
                                </div>
                            </div>

                            <div className="flex items-center gap-3">
                                <div className="w-8 h-8 rounded-full bg-primary-subtle text-primary flex items-center justify-center flex-shrink-0">
                                    <Icon
                                        name={
                                            event.location_type === 'online'
                                                ? 'globe'
                                                : 'map-marker-alt'
                                        }
                                    />
                                </div>
                                <div>
                                    <div className="font-bold text-gray-900">
                                        {event.location_type === 'online'
                                            ? __('Online', 'iarf-network')
                                            : event.location_detail}
                                    </div>
                                    {event.country && (
                                        <div className="text-xs text-gray-500">{event.country}</div>
                                    )}
                                </div>
                            </div>
                        </div>

                        {(Boolean(Number(event.ask_attendance)) ||
                            event.source_type === 'iarf_meeting') && (
                            <AttendanceReplies
                                kind="event"
                                id={event.id}
                                shownTime={dateInfo?.full}
                                timeText={(startAt) =>
                                    eventDate({ ...event, start_date: startAt }, displayTimezone)
                                        ?.full
                                }
                                className="mb-6 rounded-lg border border-gray-200 p-4"
                            />
                        )}

                        {/* Actions Bar */}
                        <div className="flex flex-wrap gap-3 mb-6">
                            {onlineHref && (
                                <a
                                    href={onlineHref}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="bg-primary text-white px-4 py-2 rounded-lg font-bold text-sm hover:opacity-90 transition-colors flex items-center gap-2"
                                >
                                    <Icon name="video" /> {__('Join Online', 'iarf-network')}
                                </a>
                            )}
                            {!onlineHref &&
                                event.online_link_pending &&
                                ['online', 'hybrid'].includes(event.location_type || '') && (
                                    <span className="bg-gray-100 text-gray-700 px-4 py-2 rounded-lg font-bold text-sm flex items-center gap-2">
                                        <Icon name="clock" />{' '}
                                        {__('Online link pending', 'iarf-network')}
                                    </span>
                                )}
                            {registrationHref && (
                                <a
                                    href={registrationHref}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="bg-white border border-gray-300 text-gray-700 px-4 py-2 rounded-lg font-bold text-sm hover:bg-gray-50 transition-colors"
                                >
                                    {__('Register', 'iarf-network')}
                                </a>
                            )}
                        </div>

                        {/* Description */}
                        <SafeHtml
                            as="div"
                            className="prose prose-sm max-w-none text-gray-600 mb-8"
                            html={event.description}
                        />

                        {/* Sessions */}
                        {isMultiSession && event.sessions && (
                            <div className="border-t border-gray-100 pt-6">
                                <h3 className="font-bold text-gray-900 mb-3 flex items-center gap-2">
                                    <Icon name="layer-group" className="text-primary" />{' '}
                                    {__('Sessions', 'iarf-network')}
                                </h3>
                                <div className="space-y-2">
                                    {event.sessions.map((session) => renderSession(session))}
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Delete confirmation overlay */}
                    {showDeleteConfirm && (
                        <div className="absolute inset-0 bg-white/95 backdrop-blur-sm flex flex-col items-center justify-center p-8 rounded-xl z-10 animate-fade-in">
                            <div className="w-14 h-14 bg-red-100 rounded-full flex items-center justify-center mb-4">
                                <Icon name="trash" className="text-red-500 text-2xl" />
                            </div>
                            <h3 className="text-lg font-bold text-gray-900 mb-2 text-center">
                                {isRecurringSeries
                                    ? __('Delete this event?', 'iarf-network')
                                    : __('Move this event to Trash?', 'iarf-network')}
                            </h3>
                            {isRecurringSeries && (
                                <p className="text-sm text-gray-500 text-center mb-6">
                                    {__(
                                        'This event is part of a recurring series. Would you like to move just this occurrence to Trash, or delete the entire series for good?',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                            {!isRecurringSeries && (
                                <p className="text-sm text-gray-500 text-center mb-6">
                                    {__('It will move to Trash.', 'iarf-network')}
                                </p>
                            )}
                            <div className="flex flex-col sm:flex-row gap-3 w-full max-w-xs">
                                <button
                                    type="button"
                                    onClick={() => setShowDeleteConfirm(false)}
                                    className="flex-1 px-4 py-2 border border-gray-300 rounded-lg text-gray-700 font-bold hover:bg-gray-50 text-sm"
                                >
                                    {__('Cancel', 'iarf-network')}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => void moveToTrash()}
                                    disabled={deleteMutation.isPending}
                                    className="flex-1 px-4 py-2 bg-red-600 text-white rounded-lg font-bold hover:bg-red-700 text-sm disabled:opacity-50"
                                >
                                    {isRecurringSeries
                                        ? __('This event only', 'iarf-network')
                                        : __('Move to Trash', 'iarf-network')}
                                </button>
                                {isRecurringSeries && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            deleteMutation.mutate({ deleteSeries: true })
                                        }
                                        disabled={deleteMutation.isPending}
                                        className="flex-1 px-4 py-2 bg-red-800 text-white rounded-lg font-bold hover:bg-red-900 text-sm disabled:opacity-50"
                                    >
                                        {__('Entire series', 'iarf-network')}
                                    </button>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </ScopedPortal>
    );
}
