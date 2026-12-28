import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import {
    createPersonalCalendarEvent,
    getPersonalCalendarEvent,
    updatePersonalCalendarEvent,
    type PersonalCalendarItem,
} from '@/api/calendar';
import ScopedPortal from '@/shared/components/ScopedPortal';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import Icon from '@/shared/components/Icon';
import { Button, Heading } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import {
    buildPersonalCalendarPatch,
    buildPersonalCalendarPayload,
    createPersonalCalendarIdempotencyKey,
    initialPersonalEventFormValues,
    type PersonalEventFormValues,
} from './PersonalEventFormModal.utils';
import useModalDialog from '@/shared/components/ui/useModalDialog';

type PersonalEventFormModalProps = {
    open: boolean;
    timezone: string;
    event?: PersonalCalendarItem | null;
    onClose: () => void;
    onSaved: () => void;
};

const labelClassName = 'mb-1 block text-sm font-bold text-gray-700';
const inputClassName =
    'min-h-10 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';

export default function PersonalEventFormModal({
    open,
    timezone,
    event = null,
    onClose,
    onSaved,
}: PersonalEventFormModalProps) {
    const titleRef = useRef<HTMLInputElement | null>(null);
    const exactEventHydratedRef = useRef(false);
    // The revision of the copy that filled the form. Saving sends this one, so a change made
    // elsewhere since then is refused rather than overwritten.
    const [loadedRevision, setLoadedRevision] = useState<number | null>(null);
    // An existing event starts blank: a copy from the list is not an answer fetched for this form.
    const [form, setForm] = useState<PersonalEventFormValues>(() =>
        initialPersonalEventFormValues(event?.personal_event_id ? null : event, timezone),
    );
    // One key belongs to one create attempt. It remains stable when a transient request fails and
    // the user retries, while a newly opened modal receives a new key.
    const [idempotencyKey] = useState(createPersonalCalendarIdempotencyKey);
    const exactEvent = useQuery({
        queryKey: ['personal-calendar-event', event?.personal_event_id],
        queryFn: () => getPersonalCalendarEvent(event!.personal_event_id!),
        enabled: open && Boolean(event?.personal_event_id),
        staleTime: 0,
    });

    const mutation = useMutation({
        mutationFn: () => {
            if (event?.personal_event_id) {
                const expectedRevision = loadedRevision;
                if (!expectedRevision)
                    throw new Error(
                        __(
                            'This private event changed elsewhere. Refresh and try again.',
                            'iarf-network',
                        ),
                    );
                return updatePersonalCalendarEvent(
                    event.personal_event_id,
                    buildPersonalCalendarPatch(form, expectedRevision),
                );
            }
            return createPersonalCalendarEvent(buildPersonalCalendarPayload(form, idempotencyKey));
        },
        onSuccess: () => {
            toast.success(
                event
                    ? __('Private event updated.', 'iarf-network')
                    : __('Private event added to your calendar.', 'iarf-network'),
            );
            onSaved();
            onClose();
        },
        onError: (error: unknown) => {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The private event could not be saved.', 'iarf-network'),
                ),
            );
        },
    });

    // Only a successful answer fetched after the form opened fills it. A copy already in the cache
    // can be older than the last save, and saving from it would undo that save. A failed refetch
    // keeps the cached copy as data, so the status is checked as well.
    useEffect(() => {
        if (
            !exactEvent.isSuccess ||
            !exactEvent.isFetchedAfterMount ||
            !exactEvent.data ||
            exactEventHydratedRef.current
        )
            return;
        exactEventHydratedRef.current = true;
        setForm(initialPersonalEventFormValues(exactEvent.data, timezone));
        setLoadedRevision(exactEvent.data.revision);
    }, [exactEvent.data, exactEvent.isFetchedAfterMount, exactEvent.isSuccess, timezone]);

    const dialog = useModalDialog(
        () => {
            if (!mutation.isPending) onClose();
        },
        { closeOnBackdrop: false },
    );

    const editReady = !event?.personal_event_id || loadedRevision !== null;

    useEffect(() => {
        if (!open || !editReady) return;
        queueMicrotask(() => titleRef.current?.focus());
    }, [editReady, open]);

    if (!open) return null;

    const updateField = <K extends keyof PersonalEventFormValues>(
        field: K,
        value: PersonalEventFormValues[K],
    ) => setForm((current) => ({ ...current, [field]: value }));

    const toggleAllDay = (allDay: boolean) => {
        setForm((current) => {
            if (current.allDay === allDay) return current;
            const startDate = current.start.slice(0, 10);
            const endDate = current.end.slice(0, 10) || startDate;
            if (allDay) {
                return { ...current, allDay: true, start: startDate, end: endDate };
            }
            return {
                ...current,
                allDay: false,
                start: `${startDate}T09:00`,
                end: `${endDate}T${endDate === startDate ? '10:00' : '09:00'}`,
            };
        });
    };

    const submit = (submitEvent: React.FormEvent<HTMLFormElement>) => {
        submitEvent.preventDefault();
        mutation.mutate();
    };

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10050] flex items-center justify-center bg-black/50 p-3 backdrop-blur-sm sm:px-5"
            >
                <article
                    {...dialog.frame}
                    aria-labelledby="personal-event-dialog-title"
                    aria-describedby="personal-event-dialog-description"
                    className="flex max-h-[min(52rem,calc(100dvh-1.5rem))] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl"
                >
                    <header className="flex items-start justify-between gap-4 border-b border-gray-200 px-5 pb-3 pt-4 sm:px-6">
                        <div className="min-w-0">
                            <Heading
                                as="h2"
                                size="section"
                                weight="bold"
                                id="personal-event-dialog-title"
                                className="text-gray-900"
                            >
                                {event
                                    ? __('Edit private event', 'iarf-network')
                                    : __('Add private event', 'iarf-network')}
                            </Heading>
                            <p
                                id="personal-event-dialog-description"
                                className="mb-0 mt-1 text-sm text-gray-600"
                            >
                                {__(
                                    'Only you can see it. It is included in your private calendar link, if you use one.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={mutation.isPending}
                            className="flex h-10 w-10 flex-none items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 disabled:opacity-50"
                            aria-label={__('Close private event dialog', 'iarf-network')}
                        >
                            <Icon name="xmark" />
                        </button>
                    </header>

                    <form
                        onSubmit={submit}
                        className="flex min-h-0 flex-1 flex-col"
                        aria-busy={!editReady}
                    >
                        <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-5 sm:px-6">
                            {/* A real fieldset (not `contents`) so the fields get an even gap and the
                                whole form still disables while the event loads or saves. The gap is a
                                grid gap, not margins: the app's base styles reset fieldset margins. */}
                            <fieldset
                                disabled={!editReady}
                                className="personal-event-fields grid min-w-0 shrink-0 gap-4"
                            >
                                <div>
                                    <label
                                        htmlFor="personal-event-title"
                                        className={labelClassName}
                                    >
                                        {__('Title', 'iarf-network')}{' '}
                                        <span aria-hidden="true">*</span>
                                    </label>
                                    <input
                                        ref={titleRef}
                                        id="personal-event-title"
                                        value={form.title}
                                        onChange={(inputEvent) =>
                                            updateField('title', inputEvent.target.value)
                                        }
                                        maxLength={200}
                                        required
                                        autoComplete="off"
                                        className={inputClassName}
                                    />
                                </div>

                                <fieldset className="min-w-0">
                                    <legend className="sr-only">
                                        {__('When', 'iarf-network')}
                                    </legend>
                                    {form.allDay ? (
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <div>
                                                <label
                                                    htmlFor="personal-event-start-date"
                                                    className={labelClassName}
                                                >
                                                    {__('Start date', 'iarf-network')}
                                                </label>
                                                <input
                                                    id="personal-event-start-date"
                                                    type="date"
                                                    value={form.start}
                                                    onChange={(inputEvent) =>
                                                        updateField(
                                                            'start',
                                                            inputEvent.target.value,
                                                        )
                                                    }
                                                    required
                                                    className={inputClassName}
                                                />
                                            </div>
                                            <div>
                                                <label
                                                    htmlFor="personal-event-end-date"
                                                    className={labelClassName}
                                                >
                                                    {__('End date', 'iarf-network')}{' '}
                                                    <span className="font-normal text-gray-500">
                                                        {__('(included)', 'iarf-network')}
                                                    </span>
                                                </label>
                                                <input
                                                    id="personal-event-end-date"
                                                    type="date"
                                                    value={form.end}
                                                    min={form.start || undefined}
                                                    onChange={(inputEvent) =>
                                                        updateField('end', inputEvent.target.value)
                                                    }
                                                    required
                                                    className={inputClassName}
                                                />
                                            </div>
                                        </div>
                                    ) : (
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <div>
                                                <label
                                                    htmlFor="personal-event-start"
                                                    className={labelClassName}
                                                >
                                                    {__('Starts', 'iarf-network')}
                                                </label>
                                                <input
                                                    id="personal-event-start"
                                                    type="datetime-local"
                                                    value={form.start}
                                                    onChange={(inputEvent) =>
                                                        updateField(
                                                            'start',
                                                            inputEvent.target.value,
                                                        )
                                                    }
                                                    required
                                                    className={inputClassName}
                                                />
                                            </div>
                                            <div>
                                                <label
                                                    htmlFor="personal-event-end"
                                                    className={labelClassName}
                                                >
                                                    {__('Ends', 'iarf-network')}
                                                </label>
                                                <input
                                                    id="personal-event-end"
                                                    type="datetime-local"
                                                    value={form.end}
                                                    min={form.start || undefined}
                                                    onChange={(inputEvent) =>
                                                        updateField('end', inputEvent.target.value)
                                                    }
                                                    required
                                                    className={inputClassName}
                                                />
                                            </div>
                                        </div>
                                    )}
                                    <label className="mt-2 inline-flex items-center gap-2 text-sm text-gray-800">
                                        <input
                                            type="checkbox"
                                            checked={form.allDay}
                                            onChange={(inputEvent) =>
                                                toggleAllDay(inputEvent.target.checked)
                                            }
                                            className="h-4 w-4 rounded border-gray-300 text-primary focus:ring-primary"
                                        />
                                        {__('All day', 'iarf-network')}
                                    </label>
                                </fieldset>

                                {/* All-day events are stored as calendar dates, which no zone shifts,
                                    so the picker is shown only for timed events. The form keeps its
                                    zone, which the API still requires. */}
                                {!form.allDay && (
                                    <TimezoneCombobox
                                        id="personal-event-timezone"
                                        value={form.timezone}
                                        onChange={(value) => updateField('timezone', value)}
                                        label={__('Time zone', 'iarf-network')}
                                        labelClassName={labelClassName}
                                        required
                                        description={__(
                                            'Times you enter are in this time zone.',
                                            'iarf-network',
                                        )}
                                        descriptionClassName="mb-0"
                                    />
                                )}

                                <div>
                                    <label
                                        htmlFor="personal-event-location"
                                        className={labelClassName}
                                    >
                                        {__('Location', 'iarf-network')}{' '}
                                        <span className="font-normal text-gray-500">
                                            {__('(optional)', 'iarf-network')}
                                        </span>
                                    </label>
                                    <input
                                        id="personal-event-location"
                                        value={form.location}
                                        onChange={(inputEvent) =>
                                            updateField('location', inputEvent.target.value)
                                        }
                                        maxLength={500}
                                        className={inputClassName}
                                        placeholder={__(
                                            'For example: Home office or a private appointment',
                                            'iarf-network',
                                        )}
                                    />
                                </div>

                                <div>
                                    <label
                                        htmlFor="personal-event-description"
                                        className={labelClassName}
                                    >
                                        {__('Description', 'iarf-network')}{' '}
                                        <span className="font-normal text-gray-500">
                                            {__('(optional)', 'iarf-network')}
                                        </span>
                                    </label>
                                    <textarea
                                        id="personal-event-description"
                                        value={form.description}
                                        onChange={(inputEvent) =>
                                            updateField('description', inputEvent.target.value)
                                        }
                                        maxLength={5000}
                                        rows={3}
                                        className={inputClassName}
                                        placeholder={__('Add notes for yourself', 'iarf-network')}
                                    />
                                </div>
                            </fieldset>

                            {mutation.isError && (
                                <p
                                    className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800"
                                    role="alert"
                                >
                                    {getApiErrorMessage(
                                        mutation.error,
                                        __(
                                            'The private event could not be saved. Check the fields and try again.',
                                            'iarf-network',
                                        ),
                                    )}
                                </p>
                            )}
                            {event?.personal_event_id && exactEvent.isPending && (
                                <p
                                    className="rounded-lg border border-blue-100 bg-blue-50 px-3 py-2 text-sm text-blue-800"
                                    role="status"
                                >
                                    {__(
                                        'Loading the full private event before editing…',
                                        'iarf-network',
                                    )}
                                </p>
                            )}
                            {event?.personal_event_id && exactEvent.isError && (
                                <div
                                    className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800"
                                    role="alert"
                                >
                                    <p>
                                        {__(
                                            'The full private event could not be loaded. Refresh it before saving so no notes are lost.',
                                            'iarf-network',
                                        )}
                                    </p>
                                    <button
                                        type="button"
                                        onClick={() => void exactEvent.refetch()}
                                        className="mt-2 font-bold underline underline-offset-2"
                                    >
                                        {__('Try again', 'iarf-network')}
                                    </button>
                                </div>
                            )}
                        </div>

                        <div className="flex flex-wrap justify-end gap-3 border-t border-gray-200 bg-white px-5 py-3 sm:px-6">
                            <Button
                                onClick={onClose}
                                disabled={mutation.isPending}
                                label={__('Cancel', 'iarf-network')}
                            />
                            <Button
                                type="submit"
                                variant="primary"
                                disabled={mutation.isPending || !editReady}
                                icon={mutation.isPending ? 'spinner' : 'check'}
                                iconClassName={mutation.isPending ? 'animate-spin' : undefined}
                                label={
                                    mutation.isPending
                                        ? __('Saving…', 'iarf-network')
                                        : event
                                          ? __('Save changes', 'iarf-network')
                                          : __('Add private event', 'iarf-network')
                                }
                            />
                        </div>
                    </form>
                </article>
            </div>
        </ScopedPortal>
    );
}
