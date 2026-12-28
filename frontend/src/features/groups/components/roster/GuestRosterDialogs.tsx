import { useId, useMemo, useState, type ReactNode } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import {
    createGuestRosterItem,
    sendRosterContactMessage,
    updateGuestRosterItem,
    type GuestItemAccess,
    type RosterContainer,
    type RosterGuestItemInput,
    type RosterItem,
} from '@/api';
import { Dialog, SelectField, TextAreaField, TextField } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { useGuardedClose } from '@/shared/unsaved/useGuardedClose';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { getTimezones, getUserTimezone } from '@/shared/utils/timezone';
import { invalidParameterField, isTakenConflict } from './rosterErrors';
import { toDateTimeLocal } from './rosterModels';

function Field({ id, label, children }: { id: string; label: string; children: ReactNode }) {
    return (
        <div>
            <label htmlFor={id} className="mb-1.5 block text-sm font-semibold text-slate-800">
                {label}
            </label>
            {children}
        </div>
    );
}

const describedBy = (...ids: Array<string | undefined>): string | undefined =>
    ids.filter(Boolean).join(' ') || undefined;

function dayInWords(isoDay: string): string {
    const day = new Date(`${isoDay}T00:00:00Z`);
    if (Number.isNaN(day.getTime())) return isoDay;
    return new Intl.DateTimeFormat(undefined, {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(day);
}

/** The days a visitor may propose for, in words, shown before they choose a date. */
function openDatesText(start?: string | null, end?: string | null): string | null {
    const from = start ? dayInWords(start) : null;
    const until = end ? dayInWords(end) : null;
    if (from && until) {
        return sprintf(
            /* translators: 1: the first day a visitor may propose for, 2: the last day, e.g. 1 June 2026. */
            __('You can propose dates from %1$s to %2$s.', 'iarf-network'),
            from,
            until,
        );
    }
    if (from) {
        return sprintf(
            /* translators: %s: the first day a visitor may propose for, e.g. 1 June 2026. */
            __('You can propose dates from %s onwards.', 'iarf-network'),
            from,
        );
    }
    if (until) {
        return sprintf(
            /* translators: %s: the last day a visitor may propose for, e.g. 31 August 2026. */
            __('You can propose dates up to %s.', 'iarf-network'),
            until,
        );
    }
    return null;
}

type ProposalValues = {
    name: string;
    date: string;
    timezone: string;
    zoom_link: string;
    notes: string;
    guest_name: string;
    guest_email: string;
};

type ProposalErrors = { date?: string; timezone?: string };

export interface GuestProposalModalProps {
    container: RosterContainer;
    token: string;
    /** Set when the reader came with a proposal's own edit link: the form then changes that proposal. */
    editing?: { item: RosterItem; access: GuestItemAccess };
    onClose: () => void;
}

/** A guest's proposal of one item: sent with the share token, or changed with the item's own edit token. */
export function GuestProposalModal({
    container,
    token,
    editing,
    onClose,
}: GuestProposalModalProps) {
    const queryClient = useQueryClient();
    const baseId = useId();
    const roleKey = container.guest_role_map ?? '';
    const timezones = useMemo(() => getTimezones(), []);
    const current = editing?.item.participants?.[roleKey];
    const openDates = openDatesText(container.guest_start_date, container.guest_end_date);
    const hasDateLimits = Boolean(container.guest_start_date || container.guest_end_date);
    const [errors, setErrors] = useState<ProposalErrors>({});
    const {
        register,
        handleSubmit,
        formState: { isDirty },
    } = useForm<ProposalValues>({
        defaultValues: {
            name: editing?.item.name ?? '',
            date: editing
                ? toDateTimeLocal(editing.item.date_local, editing.item.date, editing.item.timezone)
                : '',
            timezone: editing?.item.timezone || getUserTimezone(),
            zoom_link: editing?.item.zoom_link ?? '',
            notes: '',
            guest_name: current?.name ?? '',
            guest_email: '',
        },
    });
    const requestClose = useGuardedClose(isDirty, onClose);

    const save = useMutation({
        mutationFn: (values: ProposalValues) => {
            const payload: RosterGuestItemInput = {
                roster_id: container.id,
                name: values.name,
                date: values.date,
                timezone: values.timezone,
                zoom_link: values.zoom_link,
                // A guest is named by name alone; the server fills in the rest. It never sends the
                // stored address back, so a change leaves the address out and it stays as it is.
                participants: {
                    [roleKey]: {
                        name: values.guest_name,
                        ...(editing ? {} : { email: values.guest_email }),
                    },
                },
                ...(editing ? {} : { notes: values.notes }),
                ...(!editing && values.guest_email ? { guest_email: values.guest_email } : {}),
            };
            return editing
                ? updateGuestRosterItem(editing.item.id, editing.access, payload)
                : createGuestRosterItem(token, payload);
        },
        onSuccess: () => {
            toast.success(
                editing
                    ? __('Your proposal has been changed.', 'iarf-network')
                    : __('Thank you. Your proposal has been sent.', 'iarf-network'),
            );
            void queryClient.invalidateQueries({ queryKey: ['guest-roster-items', container.id] });
            onClose();
        },
        onError: (error: unknown) => {
            const field = invalidParameterField(error);
            if (field === 'date') {
                setErrors({
                    date: hasDateLimits
                        ? __('Choose a date and time within the dates shown above.', 'iarf-network')
                        : __('Choose a valid date and time.', 'iarf-network'),
                });
                return;
            }
            if (field === 'timezone') {
                setErrors({ timezone: __('Choose a time zone from the list.', 'iarf-network') });
                return;
            }
            if (field) {
                toast.error(
                    __(
                        'Your proposal could not be saved. Check the form and try again.',
                        'iarf-network',
                    ),
                );
                return;
            }
            if (isTakenConflict(error)) {
                void queryClient.invalidateQueries({
                    queryKey: ['guest-roster-items', container.id],
                });
            }
            toast.error(
                getApiErrorMessage(error, __('Your proposal could not be saved.', 'iarf-network')),
            );
        },
    });

    const submit = handleSubmit((values) => {
        setErrors({});
        save.mutate(values);
    });
    const minDate = container.guest_start_date ? `${container.guest_start_date}T00:00` : undefined;
    const maxDate = container.guest_end_date ? `${container.guest_end_date}T23:59` : undefined;
    const dateHintId = `${baseId}-date-hint`;
    const dateErrorId = `${baseId}-date-error`;
    const timezoneErrorId = `${baseId}-timezone-error`;

    return (
        <Dialog
            title={
                editing
                    ? __('Change Your Proposal', 'iarf-network')
                    : sprintf(
                          /* translators: %s: the schedule's word for one item, e.g. Session. */
                          __('Propose %s', 'iarf-network'),
                          container.item_name_singular,
                      )
            }
            onClose={() => void requestClose()}
            onSubmit={() => void submit()}
            submitLabel={
                save.isPending
                    ? __('Sending...', 'iarf-network')
                    : editing
                      ? __('Save Changes', 'iarf-network')
                      : __('Send Proposal', 'iarf-network')
            }
            submitDisabled={save.isPending}
            size="md"
            bodyClassName="px-5 py-5"
        >
            <fieldset disabled={save.isPending} className="space-y-4">
                <Field
                    id={`${baseId}-name`}
                    label={container.name_field_label || __('Title', 'iarf-network')}
                >
                    <TextField id={`${baseId}-name`} required {...register('name')} />
                </Field>
                <Field id={`${baseId}-date`} label={__('Date and time', 'iarf-network')}>
                    <TextField
                        id={`${baseId}-date`}
                        type="datetime-local"
                        required
                        min={minDate}
                        max={maxDate}
                        aria-invalid={errors.date ? true : undefined}
                        aria-describedby={describedBy(
                            openDates ? dateHintId : undefined,
                            errors.date ? dateErrorId : undefined,
                        )}
                        {...register('date')}
                    />
                    {openDates && (
                        <p id={dateHintId} className="mt-1 text-xs text-slate-600">
                            {openDates}
                        </p>
                    )}
                    {errors.date && (
                        <p id={dateErrorId} role="alert" className="mt-1 text-xs text-red-700">
                            {errors.date}
                        </p>
                    )}
                </Field>
                <Field id={`${baseId}-timezone`} label={__('Time zone', 'iarf-network')}>
                    <SelectField
                        id={`${baseId}-timezone`}
                        required
                        aria-invalid={errors.timezone ? true : undefined}
                        aria-describedby={errors.timezone ? timezoneErrorId : undefined}
                        {...register('timezone')}
                    >
                        {timezones.map((zone) => (
                            <option key={zone} value={zone}>
                                {zone}
                            </option>
                        ))}
                    </SelectField>
                    {errors.timezone && (
                        <p id={timezoneErrorId} role="alert" className="mt-1 text-xs text-red-700">
                            {errors.timezone}
                        </p>
                    )}
                </Field>
                <Field id={`${baseId}-zoom`} label={__('Online link', 'iarf-network')}>
                    <TextField id={`${baseId}-zoom`} type="url" {...register('zoom_link')} />
                </Field>
                {!editing && (
                    <Field id={`${baseId}-notes`} label={__('Notes', 'iarf-network')}>
                        <TextAreaField id={`${baseId}-notes`} rows={3} {...register('notes')} />
                    </Field>
                )}
                <Field id={`${baseId}-guest-name`} label={__('Your name', 'iarf-network')}>
                    <TextField
                        id={`${baseId}-guest-name`}
                        required
                        autoComplete="name"
                        {...register('guest_name')}
                    />
                </Field>
                {!editing && (
                    <Field id={`${baseId}-guest-email`} label={__('Your email', 'iarf-network')}>
                        <TextField
                            id={`${baseId}-guest-email`}
                            type="email"
                            autoComplete="email"
                            aria-describedby={`${baseId}-guest-email-hint`}
                            {...register('guest_email')}
                        />
                        <p
                            id={`${baseId}-guest-email-hint`}
                            className="mt-1 text-xs text-slate-600"
                        >
                            {__(
                                'We send you a confirmation with a link to change your proposal.',
                                'iarf-network',
                            )}
                        </p>
                    </Field>
                )}
            </fieldset>
        </Dialog>
    );
}

type ContactValues = { name: string; email: string; message: string };

export interface GuestContactModalProps {
    container: RosterContainer;
    token: string;
    onClose: () => void;
}

/** A visitor's message to the organisers of the roster, sent with the share token. */
export function GuestContactModal({ container, token, onClose }: GuestContactModalProps) {
    const baseId = useId();
    const {
        register,
        handleSubmit,
        formState: { isDirty },
    } = useForm<ContactValues>({ defaultValues: { name: '', email: '', message: '' } });
    const requestClose = useGuardedClose(isDirty, onClose);

    const send = useMutation({
        mutationFn: (values: ContactValues) =>
            sendRosterContactMessage(container.id, token, values),
        onSuccess: () => {
            toast.success(__('Your message has been sent.', 'iarf-network'));
            onClose();
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Your message could not be sent.', 'iarf-network')),
            ),
    });

    const submit = handleSubmit((values) => send.mutate(values));

    return (
        <Dialog
            title={__('Write to the organisers', 'iarf-network')}
            onClose={() => void requestClose()}
            onSubmit={() => void submit()}
            submitLabel={
                send.isPending
                    ? __('Sending...', 'iarf-network')
                    : __('Send Message', 'iarf-network')
            }
            submitDisabled={send.isPending}
            size="md"
            bodyClassName="px-5 py-5"
        >
            <fieldset disabled={send.isPending} className="space-y-4">
                <Field id={`${baseId}-name`} label={__('Your name', 'iarf-network')}>
                    <TextField
                        id={`${baseId}-name`}
                        required
                        autoComplete="name"
                        {...register('name')}
                    />
                </Field>
                <Field id={`${baseId}-email`} label={__('Your email', 'iarf-network')}>
                    <TextField
                        id={`${baseId}-email`}
                        type="email"
                        required
                        autoComplete="email"
                        {...register('email')}
                    />
                </Field>
                <Field id={`${baseId}-message`} label={__('Message', 'iarf-network')}>
                    <TextAreaField
                        id={`${baseId}-message`}
                        rows={5}
                        required
                        {...register('message')}
                    />
                </Field>
            </fieldset>
        </Dialog>
    );
}
