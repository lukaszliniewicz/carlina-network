import { toast } from '@/shared/feedback';
import React, { useState, useEffect, useMemo, useRef, useId } from 'react';
import {
    useForm,
    Controller,
    useFieldArray,
    useWatch,
    type FieldErrors,
    type FieldPath,
} from 'react-hook-form';
import { useMutation, useQueryClient, useQuery } from '@tanstack/react-query';
import {
    createEvent,
    updateEvent,
    getCalCategories,
    getCalOrganiserTypes,
    uploadEventPicture,
} from '@/api';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { getTimezones, getUserTimezone, formatForInput } from '@/shared/utils/timezone';
import RichTextEditor from '@/shared/components/RichTextEditor';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import Icon from '../../../shared/components/Icon';
import { HeaderRow, IconButton } from '@/shared/components/ui';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { HEIC_ACCEPT, convertHeicToJpeg } from '@/shared/utils/heic';
import { createPictureChoices } from '../utils/eventPicture';
import type { CalendarEvent } from '@/api';
import type { Group } from '@/types';
import { eventLanguageOptions } from '../utils/eventLanguage';
import { eventWritePayload, type EventFormValues } from '../utils/eventWritePayload';
import { useGuardedClose } from '@/shared/unsaved/useGuardedClose';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import { defaultOrganiserType, organiserTypeChoices } from '../utils/organiserTypes';

/** The calendar's default organiser types are translated; any other name is shown as the calendar stores it. */
function organiserTypeLabel(name: string): string {
    switch (name) {
        case 'Member Group':
            return __('Member Group', 'iarf-network');
        case 'Chapter':
            return __('Chapter', 'iarf-network');
        case 'Region':
            return __('Region', 'iarf-network');
        case 'Other':
            return __('Other', 'iarf-network');
        default:
            return name;
    }
}

type EventTabId = 'general' | 'time' | 'registration';

const eventTabOrder: EventTabId[] = ['general', 'time', 'registration'];
// The fields each tab holds. A save with errors opens the first tab that has one.
const eventTabFields: Record<EventTabId, (keyof EventFormValues)[]> = {
    general: ['title', 'description', 'category_id'],
    time: ['sessions', 'start_date', 'online_link', 'location_detail', 'country'],
    registration: ['registration_link', 'recurrence_end_date', 'recurrence_occurrences'],
};

// The first invalid field in on-screen order, named as react-hook-form names it.
const firstInvalidField = (
    formErrors: FieldErrors<EventFormValues>,
): FieldPath<EventFormValues> | null => {
    for (const tab of eventTabOrder) {
        for (const field of eventTabFields[tab]) {
            if (!formErrors[field]) continue;
            if (field !== 'sessions') return field as FieldPath<EventFormValues>;
            const sessionErrors = Array.isArray(formErrors.sessions) ? formErrors.sessions : [];
            const index = sessionErrors.findIndex(Boolean);
            if (index < 0) continue;
            const name = sessionErrors[index]?.title
                ? `sessions.${index}.title`
                : `sessions.${index}.start_date`;
            return name as FieldPath<EventFormValues>;
        }
    }
    return null;
};

const locationTypeLabels = (): Record<string, string> => ({
    online: __('Online', 'iarf-network'),
    physical: __('Physical', 'iarf-network'),
    hybrid: __('Hybrid', 'iarf-network'),
});

interface EventModalProps {
    group: Group;
    event: CalendarEvent | null;
    onClose: () => void;
}

function EventTabButton({
    id,
    label,
    icon,
    active,
    hasErrors,
    onSelect,
}: {
    id: EventTabId;
    label: string;
    icon: string;
    active: boolean;
    hasErrors: boolean;
    onSelect: (id: EventTabId) => void;
}) {
    return (
        <button
            type="button"
            onClick={() => onSelect(id)}
            aria-current={active ? 'step' : undefined}
            className={`flex-1 min-w-0 px-1 py-2 sm:py-3 text-xs sm:text-sm font-bold border-b-2 flex flex-col sm:flex-row items-center justify-center gap-1 sm:gap-2 ${active ? 'border-primary text-primary' : 'border-transparent text-gray-500 hover:text-gray-700'}`}
        >
            <Icon name={icon} /> <span>{label}</span>
            {hasErrors && (
                <>
                    <span aria-hidden="true" className="h-2 w-2 rounded-full bg-red-500" />
                    <span className="sr-only">{__('Needs attention', 'iarf-network')}</span>
                </>
            )}
        </button>
    );
}

export default function EventModal({ group, event, onClose }: EventModalProps) {
    const queryClient = useQueryClient();
    const picturesPending = usePicturesPending();
    const isEdit = !!event;
    const [activeTab, setActiveTab] = useState<EventTabId>('general');
    const [showMediaLibrary, setShowMediaLibrary] = useState(false);
    const [pendingPictures, setPendingPictures] = useState(0);
    const [pictureChoices] = useState(createPictureChoices);
    const pictureUploading = pendingPictures > 0;
    const [localPicture, setLocalPicture] = useState('');
    const pictureInputRef = useRef<HTMLInputElement>(null);

    const { data: categories } = useQuery({
        queryKey: ['cal-categories'],
        queryFn: () => getCalCategories(),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const { data: organiserTypes } = useQuery({
        queryKey: ['cal-organiser-types'],
        queryFn: () => getCalOrganiserTypes(),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const organiserChoices = useMemo(
        () => organiserTypeChoices(organiserTypes, event?.organiser_type),
        [organiserTypes, event?.organiser_type],
    );
    const calendarCategoriesUrl = window.IARF_Settings?.calendar_categories_url ?? '';

    const defaultTimezone = event?.event_timezone || getUserTimezone();
    const languageChoices = eventLanguageOptions(
        window.IARF_Settings?.event_languages,
        event?.content_language,
    );

    const {
        register,
        control,
        handleSubmit,
        getValues,
        setValue,
        setFocus,
        formState: { errors, isSubmitting, isDirty, dirtyFields },
    } = useForm<EventFormValues>({
        defaultValues: {
            title: event?.title || '',
            image_id: event?.image_id || 0,
            image_url: event?.image_url || '',
            description: event?.description || '',
            // Dates: Convert UTC DB value to Local Time for Input
            start_date: formatForInput(event?.start_date, defaultTimezone),
            end_date: formatForInput(event?.end_date, defaultTimezone),
            event_timezone: defaultTimezone,
            // Sessions
            has_sessions: event?.event_type === 'parent' || false,
            sessions:
                event?.sessions?.map((s) => ({
                    id: s.id,
                    title: s.title,
                    start_date: formatForInput(s.start_date, defaultTimezone),
                    end_date: formatForInput(s.end_date, defaultTimezone),
                })) || [],
            // Location
            location_type: event?.location_type || 'online',
            location_detail: event?.location_detail || '',
            online_link: event?.online_link || '',
            online_link_pending: !!event?.online_link_pending,
            country: event?.country || '',
            // Settings
            requires_registration: Boolean(event?.requires_registration),
            registration_link: event?.registration_link || '',
            registration_deadline: formatForInput(event?.registration_deadline, defaultTimezone),
            ask_attendance: Boolean(Number(event?.ask_attendance)),
            // Recurrence
            is_recurring: false,
            recurrence_type: 'weekly',
            recurrence_end_type: 'on_date',
            recurrence_end_date: '',
            recurrence_occurrences: 8,
            // Group
            organiser_type: event?.organiser_type || '',
            organiser_detail: event?.organiser_detail || group.name,
            category_id: event?.category_id || '',
            // Sent with every save, so the form starts with the rule that is stored.
            group_reminder_choice:
                (Number(event?.group_reminder_by_admin) && event?.group_reminder_choice) || '',
            content_language: event?.content_language || languageChoices?.default || '',
        },
    });

    const { fields, append, remove } = useFieldArray({
        control,
        name: 'sessions',
    });

    // The list of categories may arrive after the form. A select drops a value it has no option for,
    // so the stored category is put back once the options are there.
    useEffect(() => {
        if (categories?.length)
            setValue('category_id', getValues('category_id') || event?.category_id || '');
    }, [categories, event?.category_id, getValues, setValue]);

    // The organiser types come from the calendar, so the form takes the first of them until the event has one.
    useEffect(() => {
        if (organiserChoices.length)
            setValue(
                'organiser_type',
                getValues('organiser_type') || defaultOrganiserType(organiserChoices),
            );
    }, [organiserChoices, getValues, setValue]);

    // Watchers for conditional fields
    const locationType = useWatch({ control, name: 'location_type' });
    const requiresRegistration = useWatch({ control, name: 'requires_registration' });
    const onlineLinkPending = useWatch({ control, name: 'online_link_pending' });
    const isRecurring = useWatch({ control, name: 'is_recurring' });
    const hasSessions = useWatch({ control, name: 'has_sessions' });
    const recurrenceEndType = useWatch({ control, name: 'recurrence_end_type' });
    // Series and sessions have no replies, courses keep attendance of their own, and a meeting's event shows the meeting's.
    const canAskAttendance =
        !isRecurring &&
        !hasSessions &&
        !event?.source_type &&
        !event?.recurrence_id &&
        event?.event_type !== 'session';
    const imageUrl = useWatch({ control, name: 'image_url' });
    const imageId = useWatch({ control, name: 'image_id' });

    useEffect(
        () => () => {
            if (localPicture) URL.revokeObjectURL(localPicture);
        },
        [localPicture],
    );

    const choosePicture = async (file: File) => {
        const choice = pictureChoices.begin();
        setPendingPictures((count) => count + 1);
        try {
            // The picture goes to the calendar's protected storage; the media library is not used.
            const picture = await convertHeicToJpeg(file);
            const uploaded = await uploadEventPicture(picture);
            if (pictureChoices.isLatest(choice)) {
                setValue('image_id', uploaded.attachment_id, { shouldDirty: true });
                setValue('image_url', '', { shouldDirty: true });
                setLocalPicture(URL.createObjectURL(picture));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, __('Upload failed', 'iarf-network')));
        } finally {
            setPendingPictures((count) => count - 1);
        }
    };

    const handlePictureChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (file) await choosePicture(file);
    };

    const chooseLibraryPicture = (url: string) => {
        pictureChoices.begin();
        setValue('image_id', 0, { shouldDirty: true });
        setValue('image_url', url, { shouldDirty: true });
        setLocalPicture('');
        setShowMediaLibrary(false);
    };

    const removePicture = () => {
        pictureChoices.begin();
        setValue('image_id', 0, { shouldDirty: true });
        setValue('image_url', '', { shouldDirty: true });
        setLocalPicture('');
    };

    useEffect(() => {
        if (onlineLinkPending) {
            setValue('online_link', '');
        }
    }, [onlineLinkPending, setValue]);

    const mutation = useMutation({
        mutationFn: (data: EventFormValues) => {
            const payload = eventWritePayload(
                data,
                group.id,
                languageChoices,
                Boolean(event),
                Boolean(dirtyFields.content_language),
            );

            if (event) return updateEvent(event.id, payload);
            return createEvent(payload);
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-events', group.id] });
            onClose();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Error saving event', 'iarf-network'))),
    });

    const tabHasErrors = (tab: EventTabId) =>
        eventTabFields[tab].some((field) => Boolean(errors[field]));
    // Tabs are hidden rather than unmounted, so a field on another tab can fail unseen. A failed
    // save opens the first tab with an error and focuses its field once that tab is on screen.
    // A new object per failed save, so a second save focuses the field again.
    const [focusRequest, setFocusRequest] = useState<{ field: FieldPath<EventFormValues> } | null>(
        null,
    );
    useEffect(() => {
        if (focusRequest) setFocus(focusRequest.field);
    }, [focusRequest, setFocus]);
    const submitForm = handleSubmit(
        (values) => mutation.mutateAsync(values),
        (invalid) => {
            const tab = eventTabOrder.find((item) =>
                eventTabFields[item].some((field) => Boolean(invalid[field])),
            );
            if (tab) setActiveTab(tab);
            const focusField = firstInvalidField(invalid);
            if (focusField) setFocusRequest({ field: focusField });
        },
    );
    const isSaving = isSubmitting || mutation.isPending;
    // A picture still uploading must reach the event before it is saved.
    const saveEvent = () => {
        if (!pictureUploading) void submitForm();
    };
    const requestClose = useGuardedClose(isDirty, onClose);

    const titleId = useId();
    const pictureLabelId = useId();
    const locationTypeLabelId = useId();
    const endsLabelId = useId();
    const dialog = useModalDialog(() => void requestClose(), { closeOnBackdrop: false });

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10050] flex items-center justify-center bg-black/50 backdrop-blur-sm p-4"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white w-full max-w-2xl rounded-xl shadow-2xl overflow-hidden flex flex-col max-h-[90vh]"
                >
                    <HeaderRow
                        size="sm"
                        className="p-5 border-b border-gray-100 bg-gray-50"
                        actions={
                            <IconButton
                                onClick={() => void requestClose()}
                                className="text-gray-500 hover:text-gray-600"
                                variant="ghost"
                                size="sm"
                                icon="times"
                                iconClassName="text-xl"
                                aria-label={__('Close event dialog', 'iarf-network')}
                            />
                        }
                    >
                        <h3 id={titleId} className="text-xl font-heading font-bold text-gray-800">
                            {isEdit
                                ? __('Edit Event', 'iarf-network')
                                : __('New Group Event', 'iarf-network')}
                        </h3>
                    </HeaderRow>

                    <div className="flex border-b border-gray-100 bg-white">
                        <EventTabButton
                            id="general"
                            label={__('Details', 'iarf-network')}
                            icon="info-circle"
                            active={activeTab === 'general'}
                            hasErrors={tabHasErrors('general')}
                            onSelect={setActiveTab}
                        />
                        <EventTabButton
                            id="time"
                            label={__('Time & Place', 'iarf-network')}
                            icon="clock"
                            active={activeTab === 'time'}
                            hasErrors={tabHasErrors('time')}
                            onSelect={setActiveTab}
                        />
                        <EventTabButton
                            id="registration"
                            label={__('Registration and options', 'iarf-network')}
                            icon="cog"
                            active={activeTab === 'registration'}
                            hasErrors={tabHasErrors('registration')}
                            onSelect={setActiveTab}
                        />
                    </div>

                    <form
                        onSubmit={submitForm}
                        className="flex-1 overflow-y-auto custom-scrollbar p-6"
                    >
                        {/* GENERAL TAB */}
                        <div className={activeTab === 'general' ? 'block space-y-5' : 'hidden'}>
                            <div>
                                <label
                                    htmlFor="event-modal-title"
                                    className="block text-sm font-bold text-gray-700 mb-1"
                                >
                                    {__('Title *', 'iarf-network')}
                                </label>
                                <input
                                    id="event-modal-title"
                                    {...register('title', { required: true })}
                                    className="w-full p-2.5 border border-gray-300 rounded-lg"
                                />
                                {errors.title && (
                                    <span className="text-red-500 text-xs">
                                        {__('Required', 'iarf-network')}
                                    </span>
                                )}
                            </div>
                            <div>
                                <label className="block text-sm font-bold text-gray-700 mb-1">
                                    {__('Description *', 'iarf-network')}
                                </label>
                                <Controller
                                    name="description"
                                    control={control}
                                    rules={{ required: true }}
                                    render={({ field }) => (
                                        <RichTextEditor
                                            value={field.value}
                                            onChange={field.onChange}
                                            ariaLabel={__('Description', 'iarf-network')}
                                        />
                                    )}
                                />
                                {errors.description && (
                                    <span className="text-red-500 text-xs">
                                        {__('Required', 'iarf-network')}
                                    </span>
                                )}
                            </div>
                            {languageChoices && (
                                <div>
                                    <label
                                        htmlFor="event-content-language"
                                        className="block text-sm font-bold text-gray-700 mb-1"
                                    >
                                        {__('Written in', 'iarf-network')}
                                    </label>
                                    <select
                                        id="event-content-language"
                                        {...register('content_language')}
                                        aria-describedby="event-content-language-help"
                                        className="w-full sm:max-w-xs p-2.5 border border-gray-300 rounded-lg bg-white"
                                    >
                                        {languageChoices.languages.map((language) => (
                                            <option key={language.code} value={language.code}>
                                                {language.name}
                                            </option>
                                        ))}
                                    </select>
                                    <p
                                        id="event-content-language-help"
                                        className="mt-1 text-xs text-gray-500"
                                    >
                                        {__(
                                            'The language of the title and description. Translations start from it.',
                                            'iarf-network',
                                        )}
                                    </p>
                                </div>
                            )}
                            <div role="group" aria-labelledby={pictureLabelId}>
                                <label
                                    id={pictureLabelId}
                                    className="block text-sm font-bold text-gray-700 mb-1"
                                >
                                    {__('Event Image', 'iarf-network')}
                                </label>
                                <input type="hidden" {...register('image_id')} />
                                <input type="hidden" {...register('image_url')} />
                                <div className="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={() => pictureInputRef.current?.click()}
                                        disabled={pictureUploading}
                                        className="bg-white border border-gray-300 text-gray-700 px-4 py-2 rounded-lg font-bold text-sm hover:bg-gray-50 flex items-center gap-2"
                                    >
                                        <Icon
                                            name={pictureUploading ? 'spinner' : 'upload'}
                                            className={pictureUploading ? 'animate-spin' : ''}
                                        />{' '}
                                        {pictureUploading
                                            ? __('Uploading...', 'iarf-network')
                                            : __('Upload Picture', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setShowMediaLibrary(true)}
                                        className="bg-white border border-gray-300 text-gray-700 px-4 py-2 rounded-lg font-bold text-sm hover:bg-gray-50 flex items-center gap-2"
                                    >
                                        <Icon name="image" /> {__('Select', 'iarf-network')}
                                    </button>
                                    <input
                                        ref={pictureInputRef}
                                        type="file"
                                        className="hidden"
                                        accept={`image/jpeg,image/png,image/gif,image/webp,${HEIC_ACCEPT}`}
                                        onChange={handlePictureChange}
                                    />
                                </div>
                                <p className="text-xs text-gray-500 mt-1">
                                    {__(
                                        'A picture chosen from the media library stays public.',
                                        'iarf-network',
                                    )}
                                </p>
                                {(imageUrl || localPicture || imageId > 0) && (
                                    <div className="mt-3 w-full h-40 bg-gray-100 rounded-lg overflow-hidden border border-gray-200 relative group flex items-center justify-center">
                                        {localPicture || imageUrl ? (
                                            <img
                                                src={localPicture || imageUrl}
                                                className="w-full h-full object-cover"
                                                alt={__('Preview', 'iarf-network')}
                                            />
                                        ) : (
                                            <p className="text-sm text-gray-600">
                                                {__(
                                                    'A picture is saved on this event.',
                                                    'iarf-network',
                                                )}
                                            </p>
                                        )}
                                        <button
                                            type="button"
                                            onClick={removePicture}
                                            className="absolute top-2 right-2 bg-red-500 text-white w-7 h-7 rounded-full flex items-center justify-center hover:bg-red-600 reveal-on-hover group-hover:opacity-100 transition-opacity shadow-md"
                                            title={__('Remove Image', 'iarf-network')}
                                        >
                                            <Icon name="times" className="text-xs" />
                                        </button>
                                    </div>
                                )}
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                <div>
                                    <label
                                        htmlFor="event-modal-category"
                                        className="block text-sm font-bold text-gray-700 mb-1"
                                    >
                                        {__('Category *', 'iarf-network')}
                                    </label>
                                    <select
                                        id="event-modal-category"
                                        {...register('category_id', { required: true })}
                                        className="w-full p-2.5 border border-gray-300 rounded-lg bg-white"
                                    >
                                        <option value="">
                                            {__('Select Category', 'iarf-network')}
                                        </option>
                                        {categories?.map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.category_name}
                                            </option>
                                        ))}
                                    </select>
                                    {calendarCategoriesUrl && (
                                        <a
                                            href={calendarCategoriesUrl}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="mt-1 inline-block text-xs font-semibold text-primary hover:underline"
                                        >
                                            {__('Add category', 'iarf-network')}
                                        </a>
                                    )}
                                    {errors.category_id && (
                                        <span className="text-red-500 text-xs">
                                            {__('Required', 'iarf-network')}
                                        </span>
                                    )}
                                </div>
                                <div>
                                    <label
                                        htmlFor="event-modal-organiser-name"
                                        className="block text-sm font-bold text-gray-700 mb-1"
                                    >
                                        {__('Organiser Name', 'iarf-network')}
                                    </label>
                                    <input
                                        id="event-modal-organiser-name"
                                        {...register('organiser_detail')}
                                        className="w-full p-2.5 border border-gray-300 rounded-lg"
                                    />
                                </div>
                                <div>
                                    <label
                                        htmlFor="event-modal-organiser-type"
                                        className="block text-sm font-bold text-gray-700 mb-1"
                                    >
                                        {__('Organiser Type', 'iarf-network')}
                                    </label>
                                    <select
                                        id="event-modal-organiser-type"
                                        {...register('organiser_type')}
                                        className="w-full p-2.5 border border-gray-300 rounded-lg bg-white"
                                    >
                                        {organiserChoices.map((type) => (
                                            <option key={type.slug} value={type.slug}>
                                                {organiserTypeLabel(type.name)}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        </div>

                        {/* TIME TAB */}
                        <div className={activeTab === 'time' ? 'block space-y-5' : 'hidden'}>
                            <div className="bg-primary-subtle p-4 rounded-lg border border-primary/20">
                                <label
                                    htmlFor="event-modal-timezone"
                                    className="block text-sm font-bold text-primary-dark mb-2"
                                >
                                    {__('Timezone', 'iarf-network')}
                                </label>
                                <select
                                    id="event-modal-timezone"
                                    {...register('event_timezone')}
                                    className="w-full p-2 border border-primary/30 rounded bg-white text-sm"
                                >
                                    {getTimezones().map((tz) => (
                                        <option key={tz} value={tz}>
                                            {tz.replace(/_/g, ' ')}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            {/* Session / Multi-session Toggle */}
                            <div className="mb-4">
                                <label className="flex items-center gap-3 font-bold cursor-pointer select-none">
                                    <input
                                        type="checkbox"
                                        {...register('has_sessions', {
                                            onChange: (event) => {
                                                if (event.target.checked)
                                                    setValue('is_recurring', false);
                                            },
                                        })}
                                        className="w-5 h-5 text-primary rounded"
                                    />
                                    {__('Multi-session Event', 'iarf-network')}
                                </label>
                                <p className="text-xs text-gray-500 mt-1 ml-8">
                                    {__('Multiple dates/times for the same event.', 'iarf-network')}
                                </p>
                            </div>

                            {hasSessions ? (
                                <div className="space-y-4 bg-gray-50 p-4 rounded-lg border border-gray-200">
                                    <div className="space-y-4">
                                        {fields.map((field, index) => (
                                            <div
                                                key={field.id}
                                                className="p-3 bg-white rounded border border-gray-200 relative group"
                                            >
                                                <button
                                                    aria-label={__(
                                                        'Remove session',
                                                        'iarf-network',
                                                    )}
                                                    type="button"
                                                    onClick={() => remove(index)}
                                                    className="absolute top-2 right-2 text-gray-500 hover:text-red-500 before:absolute before:-inset-1 before:content-['']"
                                                >
                                                    <Icon name="times" />
                                                </button>
                                                <div className="mb-2 pr-6">
                                                    <label
                                                        htmlFor={`event-modal-session-title-${index}`}
                                                        className="block text-xs font-bold text-gray-500 mb-1"
                                                    >
                                                        {__('Session Title', 'iarf-network')}
                                                    </label>
                                                    <input
                                                        id={`event-modal-session-title-${index}`}
                                                        {...register(`sessions.${index}.title`, {
                                                            required: true,
                                                        })}
                                                        className="w-full p-2 border border-gray-300 rounded text-sm"
                                                        placeholder={__(
                                                            'e.g. Session 1',
                                                            'iarf-network',
                                                        )}
                                                    />
                                                    {errors.sessions?.[index]?.title && (
                                                        <span className="text-red-500 text-xs">
                                                            {__('Required', 'iarf-network')}
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="grid grid-cols-2 gap-2">
                                                    <div>
                                                        <label
                                                            htmlFor={`event-modal-session-start-${index}`}
                                                            className="block text-xs font-bold text-gray-500 mb-1"
                                                        >
                                                            {__('Start', 'iarf-network')}
                                                        </label>
                                                        <input
                                                            id={`event-modal-session-start-${index}`}
                                                            type="datetime-local"
                                                            {...register(
                                                                `sessions.${index}.start_date`,
                                                                { required: true },
                                                            )}
                                                            className="w-full p-2 border border-gray-300 rounded text-sm"
                                                        />
                                                        {errors.sessions?.[index]?.start_date && (
                                                            <span className="text-red-500 text-xs">
                                                                {__('Required', 'iarf-network')}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <div>
                                                        <label
                                                            htmlFor={`event-modal-session-end-${index}`}
                                                            className="block text-xs font-bold text-gray-500 mb-1"
                                                        >
                                                            {__('End', 'iarf-network')}
                                                        </label>
                                                        <input
                                                            id={`event-modal-session-end-${index}`}
                                                            type="datetime-local"
                                                            {...register(
                                                                `sessions.${index}.end_date`,
                                                            )}
                                                            className="w-full p-2 border border-gray-300 rounded text-sm"
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            append({ title: '', start_date: '', end_date: '' })
                                        }
                                        className="text-sm font-bold text-primary hover:text-primary-dark flex items-center gap-2"
                                    >
                                        <Icon name="plus-circle" />{' '}
                                        {__('Add Session', 'iarf-network')}
                                    </button>
                                </div>
                            ) : (
                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <label
                                            htmlFor="event-modal-start"
                                            className="block text-sm font-bold text-gray-700 mb-1"
                                        >
                                            {__('Start *', 'iarf-network')}
                                        </label>
                                        <input
                                            id="event-modal-start"
                                            type="datetime-local"
                                            {...register('start_date', { required: !hasSessions })}
                                            className="w-full p-2.5 border border-gray-300 rounded-lg"
                                        />
                                        {errors.start_date && (
                                            <span className="text-red-500 text-xs">
                                                {__('Required', 'iarf-network')}
                                            </span>
                                        )}
                                    </div>
                                    <div>
                                        <label
                                            htmlFor="event-modal-end"
                                            className="block text-sm font-bold text-gray-700 mb-1"
                                        >
                                            {__('End', 'iarf-network')}
                                        </label>
                                        <input
                                            id="event-modal-end"
                                            type="datetime-local"
                                            {...register('end_date')}
                                            className="w-full p-2.5 border border-gray-300 rounded-lg"
                                        />
                                    </div>
                                </div>
                            )}

                            {/* Location Type */}
                            <div role="radiogroup" aria-labelledby={locationTypeLabelId}>
                                <label
                                    id={locationTypeLabelId}
                                    className="block text-sm font-bold text-gray-700 mb-2"
                                >
                                    {__('Location Type', 'iarf-network')}
                                </label>
                                <div className="flex gap-4">
                                    {['online', 'physical', 'hybrid'].map((type) => (
                                        <label
                                            key={type}
                                            className="flex items-center gap-2 cursor-pointer capitalize"
                                        >
                                            <input
                                                type="radio"
                                                value={type}
                                                {...register('location_type')}
                                                className="text-primary"
                                            />
                                            {locationTypeLabels()[type] ?? type}
                                        </label>
                                    ))}
                                </div>
                            </div>

                            {(locationType === 'online' || locationType === 'hybrid') && (
                                <div className="space-y-2">
                                    <label
                                        htmlFor="event-modal-online-link"
                                        className="block text-sm font-bold text-gray-700 mb-1"
                                    >
                                        {__('Online Link', 'iarf-network')}
                                    </label>
                                    <input
                                        id="event-modal-online-link"
                                        type="url"
                                        {...register('online_link', {
                                            validate: (value, formValues) => {
                                                const needsOnlineAccess = [
                                                    'online',
                                                    'hybrid',
                                                ].includes(formValues.location_type);
                                                const hasRegistrationPage =
                                                    formValues.requires_registration &&
                                                    !!formValues.registration_link;
                                                if (
                                                    !needsOnlineAccess ||
                                                    formValues.online_link_pending ||
                                                    hasRegistrationPage ||
                                                    value
                                                )
                                                    return true;
                                                return __(
                                                    'Add an online link, registration page, or mark the link as pending',
                                                    'iarf-network',
                                                );
                                            },
                                        })}
                                        disabled={onlineLinkPending}
                                        className="w-full p-2.5 border border-gray-300 rounded-lg disabled:bg-gray-100 disabled:text-gray-400"
                                        placeholder="https://zoom.us/..."
                                    />
                                    <label className="flex items-center gap-2 text-sm font-medium text-gray-700">
                                        <input
                                            type="checkbox"
                                            {...register('online_link_pending')}
                                            className="w-4 h-4 text-primary rounded"
                                        />
                                        {__(
                                            'Zoom link pending / to be added later',
                                            'iarf-network',
                                        )}
                                    </label>
                                    {errors.online_link && (
                                        <span className="text-red-500 text-xs">
                                            {String(
                                                errors.online_link.message ||
                                                    __(
                                                        'Online access details are required',
                                                        'iarf-network',
                                                    ),
                                            )}
                                        </span>
                                    )}
                                </div>
                            )}
                            {(locationType === 'physical' || locationType === 'hybrid') && (
                                <div className="space-y-4">
                                    <div>
                                        <label
                                            htmlFor="event-modal-venue-address"
                                            className="block text-sm font-bold text-gray-700 mb-1"
                                        >
                                            {__('Venue / Address *', 'iarf-network')}
                                        </label>
                                        <input
                                            id="event-modal-venue-address"
                                            {...register('location_detail', {
                                                required:
                                                    locationType === 'physical' ||
                                                    locationType === 'hybrid',
                                            })}
                                            className="w-full p-2.5 border border-gray-300 rounded-lg"
                                        />
                                        {errors.location_detail && (
                                            <span className="text-red-500 text-xs">
                                                {__('Required', 'iarf-network')}
                                            </span>
                                        )}
                                    </div>
                                    <div>
                                        <label
                                            htmlFor="event-modal-country"
                                            className="block text-sm font-bold text-gray-700 mb-1"
                                        >
                                            {__('Country *', 'iarf-network')}
                                        </label>
                                        <input
                                            id="event-modal-country"
                                            {...register('country', {
                                                required:
                                                    locationType === 'physical' ||
                                                    locationType === 'hybrid',
                                            })}
                                            className="w-full p-2.5 border border-gray-300 rounded-lg"
                                        />
                                        {errors.country && (
                                            <span className="text-red-500 text-xs">
                                                {__('Required', 'iarf-network')}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* OPTIONS TAB */}
                        <div
                            className={activeTab === 'registration' ? 'block space-y-6' : 'hidden'}
                        >
                            {/* Registration Logic */}
                            <div className="space-y-4 border-b border-gray-200 pb-6">
                                <label className="flex items-center gap-3 font-bold cursor-pointer">
                                    <input
                                        type="checkbox"
                                        {...register('requires_registration')}
                                        className="w-5 h-5 text-primary rounded"
                                    />
                                    {__('Requires Registration', 'iarf-network')}
                                </label>
                                {requiresRegistration && (
                                    <div className="pl-8 space-y-4 animate-fade-in">
                                        <div>
                                            <label
                                                htmlFor="event-modal-link"
                                                className="block text-xs font-bold text-gray-500 mb-1"
                                            >
                                                {__('Link', 'iarf-network')}
                                            </label>
                                            <input
                                                id="event-modal-link"
                                                type="url"
                                                {...register('registration_link', {
                                                    required: requiresRegistration,
                                                })}
                                                className="w-full p-2 border border-gray-300 rounded"
                                            />
                                            {errors.registration_link && (
                                                <span className="text-red-500 text-xs">
                                                    {__('Required', 'iarf-network')}
                                                </span>
                                            )}
                                        </div>
                                        <div>
                                            <label
                                                htmlFor="event-modal-deadline"
                                                className="block text-xs font-bold text-gray-500 mb-1"
                                            >
                                                {__('Deadline', 'iarf-network')}
                                            </label>
                                            <input
                                                id="event-modal-deadline"
                                                type="datetime-local"
                                                {...register('registration_deadline')}
                                                className="w-full p-2 border border-gray-300 rounded"
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>

                            {canAskAttendance && (
                                <div className="border-b border-gray-200 pb-6">
                                    <label className="flex items-center gap-3 font-bold cursor-pointer">
                                        <input
                                            type="checkbox"
                                            {...register('ask_attendance')}
                                            aria-describedby="event-modal-ask-attendance-help"
                                            className="w-5 h-5 text-primary rounded"
                                        />
                                        {__('Ask people whether they are coming', 'iarf-network')}
                                    </label>
                                    <p
                                        id="event-modal-ask-attendance-help"
                                        className="mt-1 pl-8 text-sm text-gray-600"
                                    >
                                        {__(
                                            'Organisers see who is coming. Everyone else sees only how many.',
                                            'iarf-network',
                                        )}
                                    </p>
                                </div>
                            )}

                            {/* Recurrence — only for new single events */}
                            {!isEdit && !hasSessions && (
                                <div className="space-y-4 border-b border-gray-200 pb-6">
                                    <label className="flex items-center gap-3 font-bold cursor-pointer">
                                        <input
                                            type="checkbox"
                                            {...register('is_recurring', {
                                                onChange: (event) => {
                                                    if (event.target.checked)
                                                        setValue('has_sessions', false);
                                                },
                                            })}
                                            className="w-5 h-5 text-primary rounded"
                                        />
                                        {__('Recurring Event', 'iarf-network')}
                                    </label>
                                    {isRecurring && (
                                        <div className="pl-8 space-y-4 bg-gray-50 p-4 rounded-lg border border-gray-200">
                                            <div>
                                                <label
                                                    htmlFor="event-modal-frequency"
                                                    className="block text-xs font-bold text-gray-500 mb-1"
                                                >
                                                    {__('Frequency', 'iarf-network')}
                                                </label>
                                                <select
                                                    id="event-modal-frequency"
                                                    {...register('recurrence_type')}
                                                    className="w-full p-2 border border-gray-300 rounded text-sm bg-white"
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
                                                    <option value="monthly">
                                                        {__('Monthly', 'iarf-network')}
                                                    </option>
                                                </select>
                                            </div>
                                            <div role="group" aria-labelledby={endsLabelId}>
                                                <label
                                                    id={endsLabelId}
                                                    className="block text-xs font-bold text-gray-500 mb-2"
                                                >
                                                    {__('Ends', 'iarf-network')}
                                                </label>
                                                <div className="flex gap-6 mb-3">
                                                    <label className="flex items-center gap-2 cursor-pointer text-sm">
                                                        <input
                                                            type="radio"
                                                            value="on_date"
                                                            {...register('recurrence_end_type')}
                                                            className="text-primary"
                                                        />
                                                        {__('On a specific date', 'iarf-network')}
                                                    </label>
                                                    <label className="flex items-center gap-2 cursor-pointer text-sm">
                                                        <input
                                                            type="radio"
                                                            value="after_occurrences"
                                                            {...register('recurrence_end_type')}
                                                            className="text-primary"
                                                        />
                                                        {__('After N occurrences', 'iarf-network')}
                                                    </label>
                                                </div>
                                                {recurrenceEndType === 'on_date' ? (
                                                    <input
                                                        type="date"
                                                        {...register('recurrence_end_date', {
                                                            required:
                                                                isRecurring &&
                                                                recurrenceEndType === 'on_date',
                                                        })}
                                                        aria-label={__(
                                                            'On a specific date',
                                                            'iarf-network',
                                                        )}
                                                        className="w-full p-2 border border-gray-300 rounded text-sm"
                                                    />
                                                ) : (
                                                    <div className="flex items-center gap-3">
                                                        <input
                                                            type="number"
                                                            aria-label={__(
                                                                'After N occurrences',
                                                                'iarf-network',
                                                            )}
                                                            {...register('recurrence_occurrences', {
                                                                required:
                                                                    isRecurring &&
                                                                    recurrenceEndType ===
                                                                        'after_occurrences',
                                                                min: 2,
                                                                max: 52,
                                                            })}
                                                            className="w-24 p-2 border border-gray-300 rounded text-sm"
                                                            min={2}
                                                            max={52}
                                                        />
                                                        <span className="text-sm text-gray-500">
                                                            {__(
                                                                'occurrences (2–52)',
                                                                'iarf-network',
                                                            )}
                                                        </span>
                                                    </div>
                                                )}
                                                {recurrenceEndType === 'on_date' &&
                                                    errors.recurrence_end_date && (
                                                        <span className="text-red-500 text-xs">
                                                            {__('Required', 'iarf-network')}
                                                        </span>
                                                    )}
                                                {recurrenceEndType !== 'on_date' &&
                                                    errors.recurrence_occurrences && (
                                                        <span className="text-red-500 text-xs">
                                                            {errors.recurrence_occurrences.type ===
                                                            'required'
                                                                ? __('Required', 'iarf-network')
                                                                : __(
                                                                      'Choose between 2 and 52 occurrences.',
                                                                      'iarf-network',
                                                                  )}
                                                        </span>
                                                    )}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}

                            {/* Reminders */}
                            <div className="bg-yellow-50 p-4 rounded-lg border border-yellow-100">
                                <h4 className="font-bold text-yellow-800 text-sm mb-2">
                                    <Icon name="bell" /> {__('Group Reminders', 'iarf-network')}
                                </h4>
                                <p className="text-xs text-yellow-700 mb-2">
                                    {__(
                                        'Email all group members about this event.',
                                        'iarf-network',
                                    )}
                                </p>
                                <select
                                    {...register('group_reminder_choice')}
                                    aria-label={__('Group Reminders', 'iarf-network')}
                                    className="w-full p-2 border border-yellow-200 rounded text-sm bg-white"
                                >
                                    <option value="">
                                        {__('Do not send reminders', 'iarf-network')}
                                    </option>
                                    <option value="all">
                                        {__(
                                            'Send 1 hour, 1 day, and 1 week before',
                                            'iarf-network',
                                        )}
                                    </option>
                                    <option value="60">
                                        {__('1 hour before', 'iarf-network')}
                                    </option>
                                    <option value="1440">
                                        {__('1 day before', 'iarf-network')}
                                    </option>
                                    <option value="10080">
                                        {__('1 week before', 'iarf-network')}
                                    </option>
                                </select>
                            </div>
                        </div>
                    </form>

                    <div className="p-5 border-t border-gray-100 bg-gray-50 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => void requestClose()}
                            className="px-5 py-2 text-gray-600 font-bold hover:bg-gray-200 rounded-lg"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        {pictureUploading && (
                            <span className="self-center text-sm text-gray-500" role="status">
                                {__('Uploading picture...', 'iarf-network')}
                            </span>
                        )}
                        <button
                            onClick={saveEvent}
                            disabled={isSaving || pictureUploading || picturesPending}
                            className="bg-primary text-white px-6 py-2 rounded-lg font-bold hover:bg-primary-light shadow-md disabled:opacity-50"
                        >
                            {isSaving
                                ? __('Saving...', 'iarf-network')
                                : __('Save Event', 'iarf-network')}
                        </button>
                    </div>
                </div>

                {showMediaLibrary && (
                    <MediaLibraryModal
                        allowUpload={false}
                        onSelect={chooseLibraryPicture}
                        onClose={() => setShowMediaLibrary(false)}
                    />
                )}
            </div>
        </ScopedPortal>
    );
}
