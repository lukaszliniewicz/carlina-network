import { useMemo, useState, useId } from 'react';
import type { RosterItem } from '@/api';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import { HeaderRow } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { dayInEventZone, getUserTimezone } from '@/shared/utils/timezone';
import { dateKeyForItem, getCourseColor, isSignedInMember, rosterMoment } from './rosterModels';
import type { CourseColor, RosterMoment } from './rosterModels';
import useModalDialog from '@/shared/components/ui/useModalDialog';

/** The reader's time with the zone's name, and the item's own time beneath where the zones differ. */
function MomentText({
    moment,
}: {
    moment: { viewer: RosterMoment; own: RosterMoment | null } | null;
}) {
    if (!moment) return null;
    return (
        <span className="flex flex-col">
            <span>
                {moment.viewer.text}{' '}
                <span className="text-xs text-gray-500">{moment.viewer.zone}</span>
            </span>
            {moment.own && (
                <span className="text-xs text-gray-500">
                    {sprintf(
                        /* translators: 1: a time in the item's own time zone, 2: that zone's name. */
                        __('Event time: %1$s %2$s', 'iarf-network'),
                        moment.own.text,
                        moment.own.zone,
                    )}
                </span>
            )}
        </span>
    );
}

interface CourseDetailModalProps {
    course?: RosterItem;
    courseItems: RosterItem[];
    color: CourseColor | null;
    onClose: () => void;
    onEditItem?: (item: RosterItem) => void;
    /** Whether the reader may change this item. */
    mayEdit: (item: RosterItem) => boolean;
    onEditCourse: () => void;
    onDeleteCourse: () => void;
}

export function CourseDetailModal({
    course,
    courseItems,
    color,
    onClose,
    onEditItem,
    mayEdit,
    onEditCourse,
    onDeleteCourse,
}: CourseDetailModalProps) {
    const titleId = useId();
    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10060] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4 animate-fade-in"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white w-full max-w-lg max-h-[80vh] rounded-xl shadow-2xl flex flex-col overflow-hidden"
                >
                    {/* Header */}
                    <HeaderRow
                        size="lg"
                        className={`p-5 border-b ${color?.bg || 'bg-gray-50'}`}
                        actions={
                            <button
                                aria-label={__('Close', 'iarf-network')}
                                onClick={onClose}
                                className="text-gray-500 hover:text-gray-600 ml-4 relative before:absolute before:-inset-1 before:content-['']"
                            >
                                <Icon name="times" className="text-lg" />
                            </button>
                        }
                    >
                        <div className="min-w-0">
                            <div
                                className={`text-xs font-bold uppercase tracking-wide mb-1 ${color?.chip || 'text-gray-500'}`}
                            >
                                <Icon name="book-open" className="mr-1" />{' '}
                                {__('Course', 'iarf-network')}
                            </div>
                            <h3 id={titleId} className="text-lg font-bold text-gray-900">
                                {course?.course_name || __('Course Details', 'iarf-network')}
                            </h3>
                            <p className="text-sm text-gray-500 mt-0.5">
                                {sprintf(
                                    _n(
                                        '%d session',
                                        '%d sessions',
                                        courseItems.length,
                                        'iarf-network',
                                    ),
                                    courseItems.length,
                                )}
                            </p>
                        </div>
                    </HeaderRow>

                    {/* Session list */}
                    <div className="p-5 overflow-y-auto custom-scrollbar flex-1 space-y-3">
                        {courseItems.map((item, idx) => {
                            const moment = rosterMoment(
                                item.date,
                                item.timezone,
                                getUserTimezone(),
                                'full',
                            );
                            const roles = item.participants
                                ? Object.entries(item.participants)
                                : [];
                            return (
                                <div
                                    key={item.id}
                                    className={`rounded-xl border-l-4 ${color?.border || 'border-l-gray-300'} bg-white border border-gray-100 p-4 shadow-sm`}
                                >
                                    <HeaderRow
                                        size="sm"
                                        className="gap-2"
                                        actions={
                                            mayEdit(item) && onEditItem ? (
                                                <button
                                                    aria-label={sprintf(
                                                        /* translators: %s: the name of the item. */ __(
                                                            'Edit %s',
                                                            'iarf-network',
                                                        ),
                                                        item.name,
                                                    )}
                                                    onClick={() => {
                                                        onEditItem(item);
                                                        onClose();
                                                    }}
                                                    className="flex-shrink-0 w-8 h-8 flex items-center justify-center rounded-full bg-gray-100 hover:bg-white text-gray-600 hover:text-primary shadow-sm border border-transparent hover:border-gray-200"
                                                >
                                                    <Icon name="pen" className="text-xs" />
                                                </button>
                                            ) : null
                                        }
                                    >
                                        <div className="min-w-0">
                                            <div
                                                className={`text-[11px] font-bold uppercase tracking-wider mb-1 ${color?.chip || 'text-gray-500'}`}
                                            >
                                                {sprintf(
                                                    /* translators: %d: session number. */
                                                    __('Session %d', 'iarf-network'),
                                                    idx + 1,
                                                )}
                                            </div>
                                            <h4 className="font-bold text-gray-800 truncate">
                                                {item.name}
                                            </h4>
                                            <div className="text-sm text-gray-500 mt-1 flex items-center gap-1.5">
                                                <Icon name="clock" className="text-xs" />
                                                {moment ? (
                                                    <MomentText moment={moment} />
                                                ) : (
                                                    __('No date', 'iarf-network')
                                                )}
                                            </div>
                                            {roles.length > 0 && (
                                                <div className="mt-2 flex flex-wrap gap-2">
                                                    {roles.map(([role, person]) =>
                                                        person?.name ? (
                                                            <span
                                                                key={role}
                                                                className="text-xs text-gray-600"
                                                            >
                                                                <span className="font-bold text-gray-500">
                                                                    {role}:
                                                                </span>{' '}
                                                                {person.name}
                                                            </span>
                                                        ) : null,
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    </HeaderRow>
                                    {item.zoom_link && (
                                        <a
                                            href={item.zoom_link}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="mt-2 inline-flex items-center gap-1 text-xs text-primary font-bold hover:underline"
                                        >
                                            <Icon name="video" />{' '}
                                            {__('Join Meeting', 'iarf-network')}
                                        </a>
                                    )}
                                </div>
                            );
                        })}
                        {courseItems.length === 0 && (
                            <p className="text-gray-500 text-sm text-center py-8">
                                {__('No sessions found for this course.', 'iarf-network')}
                            </p>
                        )}
                    </div>
                    {course && mayEdit(course) && (
                        <div className="flex flex-wrap justify-end gap-3 border-t border-gray-100 bg-gray-50 px-5 py-4">
                            <button
                                type="button"
                                onClick={onDeleteCourse}
                                className="rounded-lg px-4 py-2.5 text-sm font-semibold text-red-700 hover:bg-red-50"
                            >
                                {__('Delete course', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                onClick={onEditCourse}
                                className="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-800 hover:bg-gray-100"
                            >
                                {__('Edit course', 'iarf-network')}
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </ScopedPortal>
    );
}

// SCHEDULE TIMELINE (replaces flat list for schedule-type containers)
interface ScheduleTimelineProps {
    items: RosterItem[];
    canEdit: boolean;
    canAdmin: boolean;
    onEdit: (item: RosterItem) => void;
    onDelete: (id: number) => void;
    /** Opens a whole course, which the list knows only by its lessons. */
    onEditCourse: (courseId: number) => void;
    courseColorMap: Map<number, number>;
}

export function ScheduleTimeline({
    items,
    canEdit,
    canAdmin,
    onEdit,
    onDelete,
    onEditCourse,
    courseColorMap,
}: ScheduleTimelineProps) {
    const mayEdit = (item: RosterItem) =>
        canEdit && Boolean(canAdmin || isSignedInMember(item.manager_id) || item.can_edit);
    const [openCourse, setOpenCourse] = useState<{
        courseId: number;
        courseItems: RosterItem[];
        color: CourseColor | null;
    } | null>(null);
    const viewerZone = getUserTimezone();

    // Group items by ISO date day (YYYY-MM-DD)
    const dayGroups = useMemo(() => {
        const groups: Record<string, RosterItem[]> = {};
        items.forEach((item) => {
            if (!item.date) return;
            const day = dateKeyForItem(item);
            if (!day) return;
            if (!groups[day]) groups[day] = [];
            groups[day].push(item);
        });
        return Object.entries(groups).sort(([a], [b]) => a.localeCompare(b));
    }, [items]);

    // Build a lookup of all items by course_id for the course detail modal
    const courseItemsMap = useMemo(() => {
        const map: Record<number, RosterItem[]> = {};
        items.forEach((item) => {
            if (item.course_id) {
                const cid = Number(item.course_id);
                if (!map[cid]) map[cid] = [];
                map[cid].push(item);
            }
        });
        return map;
    }, [items]);

    const handleCourseClick = (item: RosterItem) => {
        const courseId = Number(item.course_id);
        const courseItems = courseItemsMap[courseId] || [];
        const color = getCourseColor(courseId, courseColorMap);
        setOpenCourse({ courseId, courseItems, color });
    };

    if (dayGroups.length === 0) {
        return (
            <div className="p-12 text-center bg-white border border-gray-200 rounded-xl">
                <Icon name="calendar-check" className="text-4xl text-gray-200 mb-3" />
                <p className="text-gray-500 font-medium">
                    {__('No items in this view.', 'iarf-network')}
                </p>
            </div>
        );
    }

    return (
        <>
            <div className="relative">
                {/* Vertical timeline line */}
                <div className="absolute left-[72px] top-0 bottom-0 w-px bg-gray-200 hidden sm:block"></div>

                <div className="space-y-6">
                    {dayGroups.map(([day, dayItems]) => {
                        const dateObj = new Date(day + 'T12:00:00');
                        const dayLabel = dateObj.toLocaleDateString(displayLocale(), {
                            weekday: 'short',
                            month: 'short',
                            day: 'numeric',
                        });
                        const isToday =
                            day === dayInEventZone(new Date().toISOString(), viewerZone);

                        return (
                            <div key={day} className="flex gap-4 sm:gap-6">
                                {/* Date column */}
                                <div className="flex-shrink-0 w-[72px] text-right pt-1 hidden sm:block">
                                    <div
                                        className={`text-xs font-bold uppercase tracking-wide ${isToday ? 'text-primary' : 'text-gray-500'}`}
                                    >
                                        {dateObj.toLocaleDateString(displayLocale(), {
                                            month: 'short',
                                        })}
                                    </div>
                                    <div
                                        className={`text-2xl font-bold leading-none ${isToday ? 'text-primary' : 'text-gray-700'}`}
                                    >
                                        {dateObj.getDate()}
                                    </div>
                                    <div className="text-[11px] text-gray-500 uppercase">
                                        {dateObj.toLocaleDateString(displayLocale(), {
                                            weekday: 'short',
                                        })}
                                    </div>
                                </div>

                                {/* Mobile: day label inline */}
                                <div className="sm:hidden text-xs font-bold text-gray-500 uppercase tracking-wide pt-1.5 flex-shrink-0">
                                    {dayLabel}
                                </div>

                                {/* Items for this day */}
                                <div className="flex-1 min-w-0 space-y-2.5 pb-4">
                                    {dayItems.map((item) => {
                                        const moment = rosterMoment(
                                            item.date,
                                            item.timezone,
                                            viewerZone,
                                            'time',
                                        );
                                        const isCourseSession = !!item.course_id;
                                        const isParent = item.item_type === 'parent';
                                        const color = isCourseSession
                                            ? getCourseColor(Number(item.course_id), courseColorMap)
                                            : null;

                                        return (
                                            <div
                                                key={item.id}
                                                className={`rounded-xl border border-gray-100 shadow-sm p-4 border-l-4 transition-all hover:shadow-md
                                                ${color ? `${color.bg} ${color.border}` : 'bg-white border-l-gray-200'}`}
                                            >
                                                {/* Course badge + name */}
                                                {isCourseSession && (
                                                    <button
                                                        onClick={() => handleCourseClick(item)}
                                                        className={`inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider mb-2 px-2 py-0.5 rounded-full border cursor-pointer hover:opacity-80 transition-opacity ${color?.badge || 'bg-gray-100 text-gray-500 border-gray-200'}`}
                                                    >
                                                        <Icon name="book-open" />
                                                        {item.course_name}
                                                        <Icon
                                                            name="arrow-up-right-from-square"
                                                            className="text-[8px]"
                                                        />
                                                    </button>
                                                )}
                                                {isParent && !isCourseSession && (
                                                    <span className="inline-flex items-center gap-1 text-xs font-bold bg-indigo-50 text-indigo-600 border border-indigo-200 px-1.5 py-0.5 rounded-full mb-2">
                                                        <Icon name="layer-group" />{' '}
                                                        {__('Multi-session', 'iarf-network')}
                                                    </span>
                                                )}

                                                <HeaderRow
                                                    size="sm"
                                                    className="gap-3"
                                                    actions={
                                                        mayEdit(item) ? (
                                                            <div className="flex gap-1 flex-shrink-0">
                                                                <button
                                                                    aria-label={sprintf(
                                                                        /* translators: %s: the name of the item. */ __(
                                                                            'Edit %s',
                                                                            'iarf-network',
                                                                        ),
                                                                        item.name,
                                                                    )}
                                                                    onClick={() => onEdit(item)}
                                                                    className="w-8 h-8 flex items-center justify-center rounded-full bg-white/70 hover:bg-white text-gray-500 hover:text-primary shadow-sm border border-transparent hover:border-gray-200 transition-all"
                                                                >
                                                                    <Icon
                                                                        name="pen"
                                                                        className="text-xs"
                                                                    />
                                                                </button>
                                                                <button
                                                                    aria-label={sprintf(
                                                                        /* translators: %s: the name of the item. */ __(
                                                                            'Delete %s',
                                                                            'iarf-network',
                                                                        ),
                                                                        item.name,
                                                                    )}
                                                                    onClick={async () => {
                                                                        if (
                                                                            await confirmDialog({
                                                                                message: __(
                                                                                    'Delete this item?',
                                                                                    'iarf-network',
                                                                                ),
                                                                                confirmLabel: __(
                                                                                    'Delete',
                                                                                    'iarf-network',
                                                                                ),
                                                                                tone: 'danger',
                                                                            })
                                                                        )
                                                                            onDelete(item.id);
                                                                    }}
                                                                    className="w-8 h-8 flex items-center justify-center rounded-full bg-white/70 hover:bg-white text-gray-500 hover:text-red-500 shadow-sm border border-transparent hover:border-gray-200 transition-all"
                                                                >
                                                                    <Icon
                                                                        name="trash"
                                                                        className="text-xs"
                                                                    />
                                                                </button>
                                                            </div>
                                                        ) : null
                                                    }
                                                >
                                                    <div className="min-w-0">
                                                        <h4 className="font-bold text-gray-800 truncate">
                                                            {item.name}
                                                        </h4>
                                                        <div className="flex items-center gap-3 mt-1 text-sm text-gray-500">
                                                            {moment && (
                                                                <span className="flex items-center gap-1">
                                                                    <Icon
                                                                        name="clock"
                                                                        className="text-xs"
                                                                    />
                                                                    <MomentText moment={moment} />
                                                                </span>
                                                            )}
                                                            <span
                                                                className={`text-xs font-medium ${item.status === 'Confirmed' ? 'text-emerald-600' : item.status === 'Cancelled' ? 'text-red-500' : 'text-gray-500'}`}
                                                            >
                                                                {item.status}
                                                            </span>
                                                        </div>
                                                        {/* Participants */}
                                                        {item.participants &&
                                                            Object.keys(item.participants).length >
                                                                0 && (
                                                                <div className="mt-2 flex flex-wrap gap-3 text-sm">
                                                                    {Object.entries(
                                                                        item.participants,
                                                                    ).map(([role, person]) =>
                                                                        person?.name ? (
                                                                            <div key={role}>
                                                                                <span className="text-gray-500 text-xs">
                                                                                    {role}:
                                                                                </span>{' '}
                                                                                <span className="font-bold text-gray-700">
                                                                                    {person.name}
                                                                                </span>
                                                                            </div>
                                                                        ) : null,
                                                                    )}
                                                                </div>
                                                            )}
                                                        {item.zoom_link && (
                                                            <a
                                                                href={item.zoom_link}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="mt-2 inline-flex items-center gap-1 text-xs text-primary font-bold hover:underline"
                                                            >
                                                                <Icon name="video" />{' '}
                                                                {__('Join Meeting', 'iarf-network')}
                                                            </a>
                                                        )}
                                                    </div>
                                                </HeaderRow>

                                                {/* Inline occurrences for parent items */}
                                                {isParent &&
                                                    Array.isArray(item.sessions) &&
                                                    item.sessions.length > 0 && (
                                                        <div className="mt-3 border-t border-gray-100 pt-3 space-y-1.5">
                                                            <div className="text-[11px] font-bold text-gray-500 uppercase tracking-wide mb-1.5">
                                                                {__('Occurrences', 'iarf-network')}
                                                            </div>
                                                            {item.sessions.map((session) => {
                                                                const sMoment = rosterMoment(
                                                                    session.date,
                                                                    session.timezone ||
                                                                        item.timezone,
                                                                    viewerZone,
                                                                    'full',
                                                                );
                                                                return (
                                                                    <div
                                                                        key={session.id}
                                                                        className="flex items-center gap-2 text-sm text-gray-600 pl-3 border-l-2 border-indigo-200"
                                                                    >
                                                                        <Icon
                                                                            name="clock"
                                                                            className="text-xs text-gray-300"
                                                                        />
                                                                        <span className="font-medium">
                                                                            {session.name}
                                                                        </span>
                                                                        <span className="text-xs text-gray-500 ml-auto">
                                                                            <MomentText
                                                                                moment={sMoment}
                                                                            />
                                                                        </span>
                                                                    </div>
                                                                );
                                                            })}
                                                        </div>
                                                    )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>

            {/* Course Detail Modal */}
            {openCourse && (
                <CourseDetailModal
                    course={openCourse.courseItems[0]}
                    courseItems={openCourse.courseItems}
                    color={openCourse.color}
                    onClose={() => setOpenCourse(null)}
                    onEditItem={(item) => {
                        onEdit(item);
                        setOpenCourse(null);
                    }}
                    mayEdit={mayEdit}
                    onEditCourse={() => {
                        onEditCourse(openCourse.courseId);
                        setOpenCourse(null);
                    }}
                    onDeleteCourse={async () => {
                        const confirmed = await confirmDialog({
                            title: sprintf(
                                /* translators: %s: the name of a course. */
                                __('Delete “%s”?', 'iarf-network'),
                                openCourse.courseItems[0]?.course_name || '',
                            ),
                            message: __(
                                'All its sessions are deleted with it, past ones too. This cannot be undone.',
                                'iarf-network',
                            ),
                            confirmLabel: __('Delete course', 'iarf-network'),
                            tone: 'danger',
                        });
                        if (!confirmed) return;
                        onDelete(openCourse.courseId);
                        setOpenCourse(null);
                    }}
                />
            )}
        </>
    );
}
