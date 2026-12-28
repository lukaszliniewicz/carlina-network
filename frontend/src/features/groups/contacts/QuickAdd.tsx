import { useEffect, useId, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { useMutation } from '@tanstack/react-query';
import { createContact } from '@/api';
import type { ContactCreateResponse } from '@/api';
import { Button } from '@/shared/components/ui';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { __, sprintf } from '@/shared/i18n/wordpress';
import ContactMatches from './ContactMatches';
import ContactSearchPicker from './ContactSearchPicker';
import { SensitivityControl } from './Sensitivity';
import { useLevels } from './useLevels';
import { todayIso } from './contactDates';
import { readContactFailure } from './contactErrors';
import { LEVEL_REFUSALS } from './contactRefusals';
import { useContacts } from './contactsContext';
import { Field, InlineNotice, inputClass, textareaClass } from './contactUi';
import { defaultLevel, levelChoices, levelDescription, levelRank } from './levels';
import { buildQuickAddInput } from './quickAddInput';
import type { QuickAddValues } from './quickAddInput';
import { useContactMatches } from './useContactMatches';
import { useRefreshContacts } from './useContactsData';

const schema = () =>
    z.object({
        name: z.string().trim().min(1, __('Add a name.', 'iarf-network')),
        organisation: z.custom<QuickAddValues['organisation']>(),
        where: z.string(),
        date: z.string(),
        note: z.string(),
        level: z.number().nullable(),
    });

/** Quick add asks for no address, so only the name can point to somebody already there. */
const NO_EMAILS: string[] = [];

const bigField = `${inputClass} min-h-[3rem] text-base md:min-h-0 md:text-sm`;

/** A few lines to note someone met at an event, saved with a first history entry. */
export default function QuickAdd({
    onClose,
    onSaved,
}: {
    onClose: () => void;
    onSaved: (response: ContactCreateResponse) => void;
}) {
    const { groupId, showNotice, currentUserId } = useContacts();
    const { ranked, people: labelPeople } = useLevels();
    const refresh = useRefreshContacts(groupId);
    const headingId = useId();
    const formId = useId();
    const ids = {
        name: `${formId}-name`,
        organisation: `${formId}-organisation`,
        where: `${formId}-where`,
        date: `${formId}-date`,
        note: `${formId}-note`,
    };
    // A chosen level stays for "Save and add another": several people from one meeting share it.
    const [levelTouched, setLevelTouched] = useState(false);
    const [levelError, setLevelError] = useState('');
    const [key, setKey] = useState(() => crypto.randomUUID());
    const [saved, setSaved] = useState('');
    const [failure, setFailure] = useState('');
    // A typed organisation that was not picked is refused on save, not dropped.
    const [organisationTyped, setOrganisationTyped] = useState('');
    const [organisationError, setOrganisationError] = useState('');
    const {
        register,
        control,
        handleSubmit,
        reset,
        setFocus,
        getValues,
        setValue,
        setError: setFieldError,
        formState: { errors, isDirty },
    } = useForm<QuickAddValues>({
        resolver: zodResolver(schema()),
        defaultValues: {
            name: '',
            organisation: null,
            where: '',
            date: todayIso(),
            note: '',
            level: null,
        },
    });
    const { matches } = useContactMatches(
        useWatch({ control, name: 'name' }),
        NO_EMAILS,
        'person',
        true,
    );
    const chosenLevel = useWatch({ control, name: 'level' });
    const startLevel = defaultLevel(ranked, 'person');
    const floor = startLevel?.rank ?? 0;
    const level =
        !levelTouched || levelRank(chosenLevel, ranked) < floor
            ? (startLevel?.id ?? null)
            : chosenLevel;

    useEffect(() => setFocus('name'), [setFocus]);

    const mutation = useMutation({
        mutationFn: ({ values }: { values: QuickAddValues; another: boolean }) =>
            createContact(groupId, buildQuickAddInput(values, startLevel?.id ?? null), key),
        onSuccess: (response, { another }) => {
            setFailure('');
            setKey(crypto.randomUUID());
            void refresh();
            if (!response.visible) {
                showNotice(
                    response.notice ||
                        __(
                            'The contact was saved, but this group keeps it from you.',
                            'iarf-network',
                        ),
                );
            }
            if (another) {
                const { where, date, level: kept } = getValues();
                reset({ name: '', organisation: null, where, date, note: '', level: kept });
                setSaved(__('Saved. You can add the next person.', 'iarf-network'));
                setFocus('name');
                return;
            }
            onSaved(response);
        },
        onError: (error) => {
            const result = readContactFailure(
                error,
                __('The contact could not be saved.', 'iarf-network'),
            );
            if (result.field === 'display_name') setFieldError('name', { message: result.message });
            else if (LEVEL_REFUSALS.has(result.code)) setLevelError(result.message);
            else setFailure(result.message);
        },
    });

    useUnsavedWork(isDirty);

    const submit = (addAnother: boolean) =>
        handleSubmit((values) => {
            setSaved('');
            setLevelError('');
            if (organisationTyped.trim()) {
                setOrganisationError(
                    __(
                        'Pick a name from the list before saving, or clear the field.',
                        'iarf-network',
                    ),
                );
                return;
            }
            mutation.mutate({ values: { ...values, level }, another: addAnother });
        });

    return (
        <section
            aria-labelledby={headingId}
            className="border-b border-gray-200 bg-white p-4 md:p-4"
        >
            <div className="mb-3 flex items-baseline justify-between gap-3">
                <h3 id={headingId} className="text-base font-semibold text-gray-900">
                    {__('Quick add', 'iarf-network')}
                </h3>
                <button
                    type="button"
                    onClick={onClose}
                    className="min-h-[2.75rem] text-sm text-gray-600 hover:text-gray-900 md:min-h-0"
                >
                    {__('Close', 'iarf-network')}
                </button>
            </div>
            <form className="space-y-3" onSubmit={submit(false)} noValidate>
                <Field
                    label={__('Name', 'iarf-network')}
                    htmlFor={ids.name}
                    error={errors.name?.message}
                >
                    <input
                        type="text"
                        id={ids.name}
                        {...register('name')}
                        autoComplete="off"
                        aria-invalid={!!errors.name}
                        className={bigField}
                    />
                </Field>
                <ContactMatches matches={matches} />
                <Field label={__('Organisation', 'iarf-network')} htmlFor={ids.organisation}>
                    <Controller
                        control={control}
                        name="organisation"
                        render={({ field }) => (
                            <ContactSearchPicker
                                groupId={groupId}
                                kind="organisation"
                                inputId={ids.organisation}
                                label={__('Organisation', 'iarf-network')}
                                value={field.value}
                                onChange={field.onChange}
                                allowCreate
                                large
                                onTypedChange={(typed) => {
                                    setOrganisationTyped(typed);
                                    setOrganisationError('');
                                }}
                                error={organisationError || undefined}
                            />
                        )}
                    />
                </Field>
                <div className="space-y-3">
                    <Field label={__('Where you met', 'iarf-network')} htmlFor={ids.where}>
                        <input
                            type="text"
                            id={ids.where}
                            {...register('where')}
                            className={bigField}
                        />
                    </Field>
                    <Field label={__('Date', 'iarf-network')} htmlFor={ids.date}>
                        <input
                            id={ids.date}
                            type="date"
                            {...register('date')}
                            className={bigField}
                        />
                    </Field>
                </div>
                <Field label={__('Note', 'iarf-network')} htmlFor={ids.note}>
                    <textarea
                        id={ids.note}
                        rows={3}
                        {...register('note')}
                        className={`${textareaClass} text-base md:text-sm`}
                    />
                </Field>
                {ranked.length > 0 && (
                    <SensitivityControl
                        legend={__('Sensitivity', 'iarf-network')}
                        choices={levelChoices(ranked, floor)}
                        value={level}
                        onChange={(id) => {
                            setLevelTouched(true);
                            setLevelError('');
                            setValue('level', id);
                        }}
                        description={levelDescription(
                            ranked.find((label) => label.id === level) ?? null,
                            ranked,
                            labelPeople,
                            currentUserId,
                        )}
                        hint={
                            startLevel
                                ? sprintf(
                                      /* translators: %s: a sensitivity level, e.g. "Restricted". */
                                      __('New people start at %s in this group.', 'iarf-network'),
                                      startLevel.label,
                                  )
                                : undefined
                        }
                        error={levelError}
                    />
                )}
                {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
                <p aria-live="polite" className={saved ? 'text-sm text-gray-600' : 'sr-only'}>
                    {saved}
                </p>
                <div className="flex flex-wrap gap-2 pt-1">
                    <Button
                        type="submit"
                        variant="primary"
                        label={__('Save', 'iarf-network')}
                        disabled={mutation.isPending}
                        className="min-h-[3rem] flex-1 md:min-h-0 md:flex-none"
                    />
                    <Button
                        type="button"
                        variant="default"
                        label={__('Save and add another', 'iarf-network')}
                        disabled={mutation.isPending}
                        onClick={submit(true)}
                        className="min-h-[3rem] flex-1 md:min-h-0 md:flex-none"
                    />
                </div>
            </form>
        </section>
    );
}
