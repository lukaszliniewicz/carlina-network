import { useState, useId } from 'react';
import { useFieldArray, useForm, useWatch } from 'react-hook-form';
import type { RosterContainer, RosterItem } from '@/api';
import UserSearchModal, { type SelectableMember } from '@/shared/members/UserSearchModal';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { getTimezones, getUserTimezone } from '@/shared/utils/timezone';
import { createRosterSession, toDateTimeLocal } from './rosterModels';
import { buildRosterItemPayload } from './rosterItemPayload';
import { useRosterItemCommand } from './useRosterItemCommand';
import type {
    RosterCourseItemDraft,
    RosterItemFormValues,
    RosterSessionDraft,
} from './rosterModels';
import { useGuardedClose } from '@/shared/unsaved/useGuardedClose';
import useModalDialog from '@/shared/components/ui/useModalDialog';

interface ItemModalProps {
    container: RosterContainer;
    item: RosterItem | null;
    onClose: () => void;
}

export function ItemModal(props: ItemModalProps) {
    return <RosterItemEditor key={`${props.container.id}:${props.item?.id ?? 'new'}`} {...props} />;
}

function RosterItemEditor({ container, item, onClose }: ItemModalProps) {
    const isEdit = !!item;
    const settings = window.IARF_Settings || {};
    const roles = container.role_fields || [];

    const initialParticipants = item?.participants || {};

    // item_type from API: 'single' | 'parent' | 'course'
    // (sessions are never shown top-level; courses never shown in timeline GET)
    const editIsParent = item?.item_type === 'parent';
    const editIsCourse = item?.item_type === 'course';

    // When editing a course, item.course_items[] comes from the API.
    // Each course_item may itself be item_type='parent' with sessions[] (occurrences).
    // The form has one time zone, the course's, so every time is shown in it.
    const openedZone = item?.timezone || getUserTimezone();
    const inCourseZone = ({ date, date_local, timezone }: RosterItem) =>
        toDateTimeLocal(!timezone || timezone === openedZone ? date_local : null, date, openedZone);
    const defaultCourseItems =
        editIsCourse && Array.isArray(item?.course_items)
            ? item.course_items.map((ci): RosterCourseItemDraft => ({
                  id: ci.id,
                  name: ci.name || '',
                  date: inCourseZone(ci),
                  sessions: Array.isArray(ci.sessions)
                      ? ci.sessions.map((s): RosterSessionDraft => ({
                            id: s.id,
                            name: s.name || '',
                            date: inCourseZone(s),
                        }))
                      : [],
              }))
            : [{ name: '', date: '', sessions: [] }];

    const defaultSessions =
        editIsParent && Array.isArray(item?.sessions)
            ? item.sessions.map((s): RosterSessionDraft => ({
                  id: s.id,
                  name: s.name || '',
                  date: toDateTimeLocal(s.date_local, s.date, s.timezone || item?.timezone),
              }))
            : [createRosterSession()];

    const {
        register,
        handleSubmit,
        setValue,
        setError,
        control,
        formState: { isDirty, errors },
    } = useForm<RosterItemFormValues>({
        defaultValues: {
            name: item?.name || '',
            date: toDateTimeLocal(item?.date_local, item?.date, item?.timezone),
            end_date: toDateTimeLocal(item?.end_date_local, item?.end_date, item?.timezone),
            timezone: openedZone,
            zoom_link: item?.zoom_link || '',
            notes: item?.notes || '',
            status: item?.status || 'Planned',
            manager_id: item?.manager_id || settings.user_id,
            participants: initialParticipants,

            // Type flags (locked on edit)
            has_sessions: editIsParent,
            is_course: editIsCourse,
            is_recurring: false,

            recurrence_type: 'weekly',
            recurrence_occurrences: 10,

            sessions: defaultSessions,
            course_items: defaultCourseItems,
        },
    });

    // Field arrays
    const {
        fields: sessionFields,
        append: appendSession,
        remove: removeSession,
    } = useFieldArray({ control, name: 'sessions' });
    const {
        fields: courseItemFields,
        append: appendCourseItem,
        remove: removeCourseItem,
    } = useFieldArray({ control, name: 'course_items' });

    // Nested occurrences per course item (managed via subscriptions + setValue)
    const courseItemValues = useWatch({ control, name: 'course_items' }) || [];
    const addOccurrence = (itemIndex: number) => {
        const updated = [...courseItemValues];
        updated[itemIndex] = {
            ...updated[itemIndex],
            sessions: [...(updated[itemIndex].sessions || []), createRosterSession()],
        };
        setValue('course_items', updated, { shouldDirty: true });
    };
    const removeOccurrence = (itemIndex: number, sessIdx: number) => {
        const updated = [...courseItemValues];
        updated[itemIndex] = {
            ...updated[itemIndex],
            sessions: (updated[itemIndex].sessions || []).filter((_, i) => i !== sessIdx),
        };
        setValue('course_items', updated, { shouldDirty: true });
    };

    const [participantSearch, setParticipantSearch] = useState<{
        open: boolean;
        role: string | null;
    }>({ open: false, role: null });

    const isDutyRoster =
        container.container_type === 'duty_roster' || container.container_type === 'roster';
    const isSchedule = container.container_type === 'schedule';

    const hasSessions = useWatch({ control, name: 'has_sessions' });
    const isCourse = useWatch({ control, name: 'is_course' });
    const isRecurring = useWatch({ control, name: 'is_recurring' });
    const isDateRequired = !hasSessions && !isCourse && !isRecurring;

    const command = useRosterItemCommand(container.id, item?.id, onClose, (field) => {
        // The server refused a time: the form says so at that field, in its own words.
        if (field === 'date') {
            setError('date', {
                type: 'server',
                message: __('Choose a valid date and time.', 'iarf-network'),
            });
            return true;
        }
        if (field === 'end_date') {
            setError('end_date', {
                type: 'server',
                message: __('The end must be after the start.', 'iarf-network'),
            });
            return true;
        }
        return false;
    });
    const requestClose = useGuardedClose(isDirty, onClose);

    const participantValues = useWatch({ control, name: 'participants' });

    const handleMemberSelect = (members: SelectableMember[]) => {
        const role = participantSearch.role;
        const member = members[0];
        if (!role || !member) return;
        setValue(`participants.${role}.id`, String(member.id), { shouldDirty: true });
        setValue(`participants.${role}.name`, member.name, { shouldDirty: true });
        setParticipantSearch({ open: false, role: null });
    };

    const linkedMembers = (role: string): SelectableMember[] => {
        const current = participantValues?.[role];
        return current?.id ? [{ id: current.id, name: current.name || '' }] : [];
    };

    const itemNoun = isDutyRoster
        ? _x('Block', 'roster item', 'iarf-network')
        : container.item_name_singular;
    const heading = editIsCourse
        ? __('Edit course', 'iarf-network')
        : sprintf(
              isEdit
                  ? /* translators: %s: the plan's word for one item, e.g. Block or Session. */
                    __('Edit %s', 'iarf-network')
                  : /* translators: %s: the plan's word for one item, e.g. Block or Session. */
                    __('Add %s', 'iarf-network'),
              itemNoun,
          );

    const titleId = useId();
    const participantFieldId = useId();
    const dialog = useModalDialog(
        () => {
            if (command.canClose()) void requestClose();
        },
        { closeOnBackdrop: false },
    );

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10050] flex items-center justify-center bg-black/50 backdrop-blur-sm p-4 animate-fade-in"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white w-full max-w-2xl rounded-2xl shadow-2xl flex flex-col max-h-[90vh]"
                >
                    <div className="px-6 py-4 border-b border-gray-100 flex justify-between items-center bg-gradient-to-r from-gray-50 to-white rounded-t-2xl shrink-0">
                        <div>
                            <h3 id={titleId} className="text-lg font-bold text-gray-900">
                                {heading}
                            </h3>
                        </div>
                        <button
                            type="button"
                            aria-label={__('Close item editor', 'iarf-network')}
                            onClick={() => {
                                if (command.canClose()) void requestClose();
                            }}
                            disabled={command.isPending}
                            className="w-8 h-8 flex items-center justify-center rounded-full text-gray-500 hover:text-gray-600 hover:bg-gray-100 transition-all"
                        >
                            <Icon name="times" />
                        </button>
                    </div>

                    <form
                        onSubmit={handleSubmit((data) =>
                            command.submit(
                                buildRosterItemPayload(
                                    container,
                                    data,
                                    isEdit,
                                    editIsCourse
                                        ? { timezone: openedZone, lessons: defaultCourseItems }
                                        : undefined,
                                ),
                            ),
                        )}
                        className="flex flex-col flex-1 min-h-0"
                    >
                        <fieldset disabled={command.isPending} className="contents">
                            <div className="px-6 py-5 overflow-y-auto custom-scrollbar flex-1 space-y-5">
                                {/* Title */}
                                {!isDutyRoster && (
                                    <div>
                                        <label
                                            htmlFor="roster-item-modal-course-name"
                                            className="block text-xs font-semibold text-gray-600 mb-1.5"
                                        >
                                            {isCourse
                                                ? __('Course Name', 'iarf-network')
                                                : container.name_field_label ||
                                                  __('Title', 'iarf-network')}{' '}
                                            *
                                        </label>
                                        <input
                                            id="roster-item-modal-course-name"
                                            {...register('name', { required: !isDutyRoster })}
                                            className="w-full px-3 py-2.5 border border-gray-200 rounded-lg focus:ring-2 focus:ring-primary/20 focus:border-primary text-gray-900 placeholder-gray-400 transition-all"
                                            placeholder={
                                                isCourse
                                                    ? __(
                                                          'e.g., Spring Webinar Series 2025',
                                                          'iarf-network',
                                                      )
                                                    : sprintf(
                                                          __('Enter %s', 'iarf-network'),
                                                          container.name_field_label ||
                                                              _x(
                                                                  'title',
                                                                  'name field label',
                                                                  'iarf-network',
                                                              ),
                                                      )
                                            }
                                        />
                                    </div>
                                )}

                                {/* Timezone (always needed) */}
                                <div className="md:w-1/2">
                                    <label
                                        htmlFor="roster-item-modal-timezone"
                                        className="block text-xs font-bold text-gray-500 mb-1"
                                    >
                                        {__('Timezone *', 'iarf-network')}
                                    </label>
                                    <select
                                        id="roster-item-modal-timezone"
                                        {...register('timezone')}
                                        className="w-full p-2 border border-gray-300 rounded bg-white focus:ring-1 focus:ring-primary focus:border-primary"
                                    >
                                        {getTimezones().map((tz) => (
                                            <option key={tz} value={tz}>
                                                {tz.replace(/_/g, ' ')}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                {!hasSessions && !isCourse && !isRecurring && (
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                        <div>
                                            <label
                                                htmlFor="roster-item-modal-start-date-time"
                                                className="block text-xs font-bold text-gray-500 mb-1"
                                            >
                                                {__('Start Date & Time *', 'iarf-network')}
                                            </label>
                                            <input
                                                id="roster-item-modal-start-date-time"
                                                type="datetime-local"
                                                {...register('date', { required: isDateRequired })}
                                                className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                                            />
                                            {errors.date?.message && (
                                                <p
                                                    role="alert"
                                                    className="mt-1 text-xs text-red-700"
                                                >
                                                    {errors.date.message}
                                                </p>
                                            )}
                                        </div>
                                        {isDutyRoster && (
                                            <div>
                                                <label
                                                    htmlFor="roster-item-modal-end-date-time"
                                                    className="block text-xs font-bold text-gray-500 mb-1"
                                                >
                                                    {__('End Date & Time', 'iarf-network')}
                                                </label>
                                                <input
                                                    id="roster-item-modal-end-date-time"
                                                    type="datetime-local"
                                                    {...register('end_date')}
                                                    className="w-full p-2 border border-gray-300 rounded focus:ring-1 focus:ring-primary focus:border-primary"
                                                />
                                                {errors.end_date?.message && (
                                                    <p
                                                        role="alert"
                                                        className="mt-1 text-xs text-red-700"
                                                    >
                                                        {errors.end_date.message}
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                )}

                                {isSchedule && !isEdit && (
                                    <div className="p-3 bg-gray-50 rounded-lg border border-gray-100 space-y-2">
                                        <span className="text-[11px] font-bold text-gray-500 uppercase tracking-wide">
                                            {__('Item type', 'iarf-network')}
                                        </span>
                                        <div className="flex flex-col gap-2">
                                            <label className="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="item_mode"
                                                    defaultChecked
                                                    onChange={() => {
                                                        setValue('has_sessions', false);
                                                        setValue('is_course', false);
                                                        setValue('is_recurring', false);
                                                    }}
                                                    className="mt-0.5 text-primary"
                                                />
                                                <div>
                                                    <div className="font-bold">
                                                        {__('Single', 'iarf-network')}
                                                    </div>
                                                    <div className="text-xs text-gray-500">
                                                        {__('One date/time', 'iarf-network')}
                                                    </div>
                                                </div>
                                            </label>
                                            <label className="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="item_mode"
                                                    onChange={() => {
                                                        setValue('has_sessions', true);
                                                        setValue('is_course', false);
                                                        setValue('is_recurring', false);
                                                    }}
                                                    className="mt-0.5 text-primary"
                                                />
                                                <div>
                                                    <div className="font-bold">
                                                        {__(
                                                            'Multi-timezone occurrences',
                                                            'iarf-network',
                                                        )}
                                                    </div>
                                                    <div className="text-xs text-gray-500">
                                                        {__(
                                                            'Same item, multiple time slots (e.g. EU & US slots)',
                                                            'iarf-network',
                                                        )}
                                                    </div>
                                                </div>
                                            </label>
                                            {container.enable_courses && (
                                                <label className="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
                                                    <input
                                                        type="radio"
                                                        name="item_mode"
                                                        onChange={() => {
                                                            setValue('is_course', true);
                                                            setValue('has_sessions', false);
                                                            setValue('is_recurring', false);
                                                        }}
                                                        className="mt-0.5 text-primary"
                                                    />
                                                    <div>
                                                        <div className="font-bold">
                                                            {__('Course', 'iarf-network')}
                                                        </div>
                                                        <div className="text-xs text-gray-500">
                                                            {__(
                                                                'A named series of multiple separate items (e.g. weekly episodes), each optionally with its own timezone occurrences',
                                                                'iarf-network',
                                                            )}
                                                        </div>
                                                    </div>
                                                </label>
                                            )}
                                            <label className="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="item_mode"
                                                    onChange={() => {
                                                        setValue('is_recurring', true);
                                                        setValue('has_sessions', false);
                                                        setValue('is_course', false);
                                                    }}
                                                    className="mt-0.5 text-primary"
                                                />
                                                <div>
                                                    <div className="font-bold">
                                                        {__('Recurring series', 'iarf-network')}
                                                    </div>
                                                    <div className="text-xs text-gray-500">
                                                        {__(
                                                            'Automatically create repeated items on a schedule',
                                                            'iarf-network',
                                                        )}
                                                    </div>
                                                </div>
                                            </label>
                                        </div>
                                    </div>
                                )}

                                {isRecurring && !isEdit && (
                                    <div className="bg-violet-50 border border-violet-100 rounded-lg p-4 space-y-3">
                                        <div>
                                            <label
                                                htmlFor="roster-item-modal-start-date-time-2"
                                                className="block text-xs font-bold text-gray-500 mb-1"
                                            >
                                                {__('Start Date & Time *', 'iarf-network')}
                                            </label>
                                            <input
                                                id="roster-item-modal-start-date-time-2"
                                                type="datetime-local"
                                                {...register('date', { required: true })}
                                                className="w-full p-2 border border-gray-300 rounded text-sm bg-white"
                                            />
                                        </div>
                                        <div className="grid grid-cols-2 gap-3">
                                            <div>
                                                <label
                                                    htmlFor="roster-item-modal-frequency"
                                                    className="block text-xs font-bold text-gray-500 mb-1"
                                                >
                                                    {__('Frequency', 'iarf-network')}
                                                </label>
                                                <select
                                                    id="roster-item-modal-frequency"
                                                    {...register('recurrence_type')}
                                                    className="w-full p-2 border border-gray-300 rounded bg-white text-sm"
                                                >
                                                    <option value="weekly">
                                                        {__('Weekly', 'iarf-network')}
                                                    </option>
                                                    <option value="biweekly">
                                                        {__('Every 2 Weeks', 'iarf-network')}
                                                    </option>
                                                    <option value="triweekly">
                                                        {__('Every 3 Weeks', 'iarf-network')}
                                                    </option>
                                                    <option value="fourweekly">
                                                        {__('Every 4 Weeks', 'iarf-network')}
                                                    </option>
                                                    <option value="monthly">
                                                        {__('Monthly', 'iarf-network')}
                                                    </option>
                                                </select>
                                            </div>
                                            <div>
                                                <label
                                                    htmlFor="roster-item-modal-occurrences-2-52"
                                                    className="block text-xs font-bold text-gray-500 mb-1"
                                                >
                                                    {__('Occurrences (2-52)', 'iarf-network')}
                                                </label>
                                                <input
                                                    id="roster-item-modal-occurrences-2-52"
                                                    type="number"
                                                    {...register('recurrence_occurrences', {
                                                        min: 2,
                                                        max: 52,
                                                    })}
                                                    className="w-full p-2 border border-gray-300 rounded text-sm bg-white"
                                                    min={2}
                                                    max={52}
                                                />
                                            </div>
                                        </div>
                                    </div>
                                )}

                                {hasSessions && (
                                    <div className="bg-indigo-50 border border-indigo-100 rounded-lg p-4 space-y-2">
                                        <p className="text-xs text-indigo-700 font-bold mb-2">
                                            {__(
                                                'Add one row per timezone slot (same content, different times).',
                                                'iarf-network',
                                            )}
                                        </p>
                                        {sessionFields.map((field, index) => (
                                            <div
                                                key={field.id}
                                                className="flex flex-wrap gap-2 items-center"
                                            >
                                                <input
                                                    {...register(`sessions.${index}.name`)}
                                                    placeholder={__(
                                                        'Label (e.g. EU slot)',
                                                        'iarf-network',
                                                    )}
                                                    aria-label={__(
                                                        'Label (e.g. EU slot)',
                                                        'iarf-network',
                                                    )}
                                                    className="w-32 p-1.5 border border-gray-300 rounded text-sm bg-white"
                                                />
                                                <input
                                                    type="datetime-local"
                                                    aria-label={__(
                                                        'Start Date & Time *',
                                                        'iarf-network',
                                                    )}
                                                    {...register(`sessions.${index}.date`, {
                                                        required: true,
                                                    })}
                                                    className="min-w-48 flex-1 p-1.5 border border-gray-300 rounded text-sm bg-white"
                                                />
                                                {sessionFields.length > 1 && (
                                                    <button
                                                        aria-label={__(
                                                            'Remove session',
                                                            'iarf-network',
                                                        )}
                                                        type="button"
                                                        onClick={() => removeSession(index)}
                                                        className="text-red-400 hover:text-red-600 relative before:absolute before:-inset-1 before:content-['']"
                                                    >
                                                        <Icon name="times" className="text-xs" />
                                                    </button>
                                                )}
                                            </div>
                                        ))}
                                        <button
                                            type="button"
                                            onClick={() => appendSession({ name: '', date: '' })}
                                            className="text-xs text-primary font-bold hover:underline"
                                        >
                                            {__('+ Add slot', 'iarf-network')}
                                        </button>
                                    </div>
                                )}

                                {/* ── Mode: Course ── */}
                                {isCourse && (
                                    <div className="space-y-3">
                                        <div className="border border-blue-100 rounded-xl overflow-hidden">
                                            <div className="px-4 py-2 bg-blue-50 border-b border-blue-100">
                                                <p className="text-xs font-semibold text-blue-700">
                                                    <Icon name="book-open" className="mr-1" />
                                                    {__(
                                                        'Add one item per row. Each item can optionally have multiple occurrences (e.g. EU & US slots).',
                                                        'iarf-network',
                                                    )}
                                                </p>
                                            </div>
                                            <div className="divide-y divide-gray-100">
                                                {courseItemFields.map((field, itemIndex) => {
                                                    const ciValue: RosterCourseItemDraft =
                                                        courseItemValues[itemIndex] || {
                                                            name: '',
                                                            date: '',
                                                            sessions: [],
                                                        };
                                                    const occurrences: RosterSessionDraft[] =
                                                        ciValue.sessions || [];
                                                    return (
                                                        <div key={field.id} className="bg-white">
                                                            <div className="flex gap-2 items-center px-3 py-2.5 bg-gray-50/50">
                                                                <span className="text-xs font-bold text-gray-500 w-7 flex-shrink-0 tabular-nums">
                                                                    #{itemIndex + 1}
                                                                </span>
                                                                <input
                                                                    {...register(
                                                                        `course_items.${itemIndex}.name`,
                                                                        { required: true },
                                                                    )}
                                                                    aria-label={__(
                                                                        'Item name (e.g. Week 1 — Introduction)',
                                                                        'iarf-network',
                                                                    )}
                                                                    placeholder={__(
                                                                        'Item name (e.g. Week 1 — Introduction)',
                                                                        'iarf-network',
                                                                    )}
                                                                    className="min-w-0 flex-1 px-2.5 py-2 border border-gray-200 rounded-lg text-sm bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all"
                                                                />
                                                                {!ciValue.id &&
                                                                    courseItemFields.length > 1 && (
                                                                        <button
                                                                            aria-label={__(
                                                                                'Remove item',
                                                                                'iarf-network',
                                                                            )}
                                                                            type="button"
                                                                            onClick={() =>
                                                                                removeCourseItem(
                                                                                    itemIndex,
                                                                                )
                                                                            }
                                                                            className="w-7 h-7 flex items-center justify-center text-gray-500 hover:text-red-500 rounded-full hover:bg-red-50 transition-all"
                                                                        >
                                                                            <Icon
                                                                                name="times"
                                                                                className="text-xs"
                                                                            />
                                                                        </button>
                                                                    )}
                                                            </div>
                                                            <div className="px-3 pb-3 pt-1.5 space-y-2">
                                                                {occurrences.length === 0 && (
                                                                    <div className="flex gap-2 items-center pl-2 sm:pl-7">
                                                                        <input
                                                                            type="datetime-local"
                                                                            aria-label={__(
                                                                                'Start Date & Time *',
                                                                                'iarf-network',
                                                                            )}
                                                                            {...register(
                                                                                `course_items.${itemIndex}.date`,
                                                                                {
                                                                                    required:
                                                                                        occurrences.length ===
                                                                                        0,
                                                                                },
                                                                            )}
                                                                            className="min-w-48 flex-1 px-2.5 py-2 border border-gray-200 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all"
                                                                        />
                                                                    </div>
                                                                )}
                                                                {occurrences.map((occ, sessIdx) => (
                                                                    <div
                                                                        key={
                                                                            occ.id ||
                                                                            occ._client_key ||
                                                                            `${occ.name}:${occ.date}`
                                                                        }
                                                                        className="flex flex-wrap gap-2 items-center pl-2 sm:pl-7"
                                                                    >
                                                                        <div className="w-1.5 h-1.5 rounded-full bg-indigo-300 flex-shrink-0"></div>
                                                                        <input
                                                                            placeholder={__(
                                                                                'Label (e.g. EU)',
                                                                                'iarf-network',
                                                                            )}
                                                                            aria-label={__(
                                                                                'Label (e.g. EU)',
                                                                                'iarf-network',
                                                                            )}
                                                                            value={occ.name || ''}
                                                                            onChange={(e) => {
                                                                                const updated = [
                                                                                    ...courseItemValues,
                                                                                ];
                                                                                updated[
                                                                                    itemIndex
                                                                                ].sessions[
                                                                                    sessIdx
                                                                                ].name =
                                                                                    e.target.value;
                                                                                setValue(
                                                                                    'course_items',
                                                                                    updated,
                                                                                    {
                                                                                        shouldDirty: true,
                                                                                    },
                                                                                );
                                                                            }}
                                                                            className="w-24 px-2.5 py-2 border border-gray-200 rounded-lg text-sm bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all"
                                                                        />
                                                                        <input
                                                                            type="datetime-local"
                                                                            aria-label={__(
                                                                                'Start Date & Time *',
                                                                                'iarf-network',
                                                                            )}
                                                                            required
                                                                            value={occ.date || ''}
                                                                            onChange={(e) => {
                                                                                const updated = [
                                                                                    ...courseItemValues,
                                                                                ];
                                                                                updated[
                                                                                    itemIndex
                                                                                ].sessions[
                                                                                    sessIdx
                                                                                ].date =
                                                                                    e.target.value;
                                                                                setValue(
                                                                                    'course_items',
                                                                                    updated,
                                                                                    {
                                                                                        shouldDirty: true,
                                                                                    },
                                                                                );
                                                                            }}
                                                                            className="min-w-48 flex-1 px-2.5 py-2 border border-gray-200 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all"
                                                                        />
                                                                        <button
                                                                            aria-label={__(
                                                                                'Remove date',
                                                                                'iarf-network',
                                                                            )}
                                                                            type="button"
                                                                            onClick={() =>
                                                                                removeOccurrence(
                                                                                    itemIndex,
                                                                                    sessIdx,
                                                                                )
                                                                            }
                                                                            className="w-7 h-7 flex items-center justify-center text-gray-500 hover:text-red-500 rounded-full hover:bg-red-50 transition-all"
                                                                        >
                                                                            <Icon
                                                                                name="times"
                                                                                className="text-xs"
                                                                            />
                                                                        </button>
                                                                    </div>
                                                                ))}
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        addOccurrence(itemIndex)
                                                                    }
                                                                    className="text-xs font-semibold text-primary hover:underline pl-2 sm:pl-7 flex items-center gap-1"
                                                                >
                                                                    <Icon
                                                                        name="plus"
                                                                        className="text-[9px]"
                                                                    />
                                                                    {occurrences.length === 0
                                                                        ? __(
                                                                              'Add occurrences instead',
                                                                              'iarf-network',
                                                                          )
                                                                        : __(
                                                                              'Add another occurrence',
                                                                              'iarf-network',
                                                                          )}
                                                                </button>
                                                            </div>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                appendCourseItem({
                                                    name: '',
                                                    date: '',
                                                    sessions: [],
                                                })
                                            }
                                            className="text-sm font-bold text-primary hover:opacity-80 flex items-center gap-1.5"
                                        >
                                            <Icon name="plus" className="text-xs" />{' '}
                                            {__('Add Item', 'iarf-network')}
                                        </button>
                                    </div>
                                )}

                                {/* Link, people, status and notes of a stored course belong to its lessons. */}
                                {isSchedule && !editIsCourse && (
                                    <div>
                                        <label
                                            htmlFor="roster-item-modal-zoom-online-link"
                                            className="block text-xs font-semibold text-gray-600 mb-1.5"
                                        >
                                            {__('Zoom / Online Link', 'iarf-network')}
                                        </label>
                                        <input
                                            id="roster-item-modal-zoom-online-link"
                                            type="url"
                                            {...register('zoom_link')}
                                            className="w-full px-3 py-2.5 border border-gray-200 rounded-lg focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all"
                                            placeholder="https://..."
                                        />
                                    </div>
                                )}

                                {/* Participants + Status */}
                                {(roles.length > 0 || isSchedule) && !editIsCourse && (
                                    <div className="border-t border-gray-100 pt-4 space-y-4">
                                        {roles.length > 0 && (
                                            <div>
                                                <h4 className="text-xs font-bold text-gray-500 uppercase tracking-widest mb-3">
                                                    {__('Assignments', 'iarf-network')}
                                                </h4>
                                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                    {roles.map((role, roleIndex) => (
                                                        <div key={role}>
                                                            <label
                                                                htmlFor={`${participantFieldId}-${roleIndex}`}
                                                                className="block text-xs font-semibold text-gray-600 mb-1.5"
                                                            >
                                                                {role}
                                                            </label>
                                                            <div className="flex gap-1.5">
                                                                <div className="flex-1">
                                                                    <input
                                                                        id={`${participantFieldId}-${roleIndex}`}
                                                                        {...register(
                                                                            `participants.${role}.name`,
                                                                        )}
                                                                        className="w-full px-3 py-2.5 border border-gray-200 rounded-lg focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm"
                                                                        placeholder={__(
                                                                            'Name or select…',
                                                                            'iarf-network',
                                                                        )}
                                                                    />
                                                                    <input
                                                                        type="hidden"
                                                                        {...register(
                                                                            `participants.${role}.id`,
                                                                        )}
                                                                    />
                                                                </div>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setParticipantSearch({
                                                                            open: true,
                                                                            role,
                                                                        })
                                                                    }
                                                                    className="px-2.5 py-2 bg-gray-100 text-gray-500 rounded-lg hover:bg-gray-200 transition-all"
                                                                    title={__(
                                                                        'Select Member',
                                                                        'iarf-network',
                                                                    )}
                                                                    aria-label={sprintf(
                                                                        /* translators: %s: a role in the plan, e.g. Host. */
                                                                        __(
                                                                            'Select a member for %s',
                                                                            'iarf-network',
                                                                        ),
                                                                        role,
                                                                    )}
                                                                >
                                                                    <Icon
                                                                        name="user"
                                                                        className="text-xs"
                                                                    />
                                                                </button>
                                                            </div>
                                                            {participantValues?.[role]?.id && (
                                                                <div className="text-xs text-green-600 flex items-center gap-1 mt-1">
                                                                    <Icon name="check-circle" />{' '}
                                                                    {__('Linked', 'iarf-network')}
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            setValue(
                                                                                `participants.${role}.id`,
                                                                                '',
                                                                                {
                                                                                    shouldDirty: true,
                                                                                },
                                                                            )
                                                                        }
                                                                        className="text-red-500 hover:underline ml-1"
                                                                    >
                                                                        {__(
                                                                            'Unlink',
                                                                            'iarf-network',
                                                                        )}
                                                                    </button>
                                                                </div>
                                                            )}
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        )}
                                        {isSchedule && (
                                            <div className="sm:w-48">
                                                <label
                                                    htmlFor="roster-item-modal-status"
                                                    className="block text-xs font-semibold text-gray-600 mb-1.5"
                                                >
                                                    {__('Status', 'iarf-network')}
                                                </label>
                                                <select
                                                    id="roster-item-modal-status"
                                                    {...register('status')}
                                                    className="w-full px-3 py-2.5 border border-gray-200 rounded-lg bg-white focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm"
                                                >
                                                    <option value="Planned">
                                                        {__('Planned', 'iarf-network')}
                                                    </option>
                                                    <option value="Confirmed">
                                                        {__('Confirmed', 'iarf-network')}
                                                    </option>
                                                    <option value="Cancelled">
                                                        {__('Cancelled', 'iarf-network')}
                                                    </option>
                                                </select>
                                            </div>
                                        )}
                                    </div>
                                )}

                                {/* Notes */}
                                <div hidden={editIsCourse}>
                                    <label
                                        htmlFor="roster-item-modal-notes-description"
                                        className="block text-xs font-semibold text-gray-600 mb-1.5"
                                    >
                                        {__('Notes / Description', 'iarf-network')}
                                    </label>
                                    <textarea
                                        id="roster-item-modal-notes-description"
                                        {...register('notes')}
                                        className="w-full px-3 py-2.5 border border-gray-200 rounded-lg focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all text-sm"
                                        rows={3}
                                    />
                                </div>
                            </div>

                            <div className="px-6 py-4 border-t border-gray-100 bg-gray-50 flex justify-end gap-3 rounded-b-2xl shrink-0">
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (command.canClose()) void requestClose();
                                    }}
                                    disabled={command.isPending}
                                    className="px-4 py-2.5 text-gray-600 font-semibold hover:bg-gray-200 rounded-lg transition-all text-sm"
                                >
                                    {__('Cancel', 'iarf-network')}
                                </button>
                                <button
                                    type="submit"
                                    disabled={command.isPending}
                                    className="bg-primary text-white px-6 py-2.5 rounded-lg font-semibold hover:opacity-90 transition-all text-sm shadow-sm"
                                >
                                    {command.isPending
                                        ? __('Saving...', 'iarf-network')
                                        : __('Save', 'iarf-network')}
                                </button>
                            </div>
                        </fieldset>
                    </form>
                </div>

                {participantSearch.open && participantSearch.role && (
                    <UserSearchModal
                        title={__('Select Member', 'iarf-network')}
                        maxSelections={1}
                        initialSelectedUsers={linkedMembers(participantSearch.role)}
                        onClose={() => setParticipantSearch({ open: false, role: null })}
                        onUsersSelected={handleMemberSelect}
                    />
                )}
            </div>
        </ScopedPortal>
    );
}
