import { useEffect, useId, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import type { Control, FieldPath } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { useMutation } from '@tanstack/react-query';
import { updateContactSettings } from '@/api';
import type { ContactAccess, ContactAudience, ContactSettings } from '@/api';
import { Button } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import { formatList } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';
import AudiencePicker from './AudiencePicker';
import {
    acceptedCount,
    accessSummary,
    editRankName,
    fullAccessLine,
    rankName,
    roleText,
    statementCell,
} from './accessText';
import { readContactFailure } from './contactErrors';
import { emptyStatementMessage } from './contactRefusals';
import { suggestedStatement } from './suggestedStatement';
import { widensAudience } from './whoCanSee';
import {
    ErrorState,
    FieldError,
    InlineNotice,
    LoadingText,
    hintClass,
    textareaClass,
} from './contactUi';
import {
    askAgainApplies,
    buildSettingsInput,
    shownPeriod,
    toSettingsValues,
} from './settingsInput';
import type { SettingsValues } from './settingsInput';
import { useContactAccess, useContactSettings, useRefreshContacts } from './useContactsData';

const GUIDANCE_LIMIT = 4000;
const STATEMENT_LIMIT = 4000;

const audience = z.custom<ContactAudience>();
const schema = () =>
    z
        .object({
            view: audience,
            edit: audience,
            manage: audience,
            restrict_by: z.enum(['editors', 'managers']),
            entry_editing: z.enum(['authors', 'editors']),
            include_inherited: z.enum(['yes', 'no']),
            api_access: z.enum(['off', 'read', 'read_write', 'full']),
            api_full_for: z.enum(['', 'hour', 'day', 'always']),
            calendar: z.enum(['off', 'neutral']),
            guidance: z.string().max(
                GUIDANCE_LIMIT,
                sprintf(
                    /* translators: %d: the most characters the guidance may have. */
                    __('Keep the guidance under %d characters.', 'iarf-network'),
                    GUIDANCE_LIMIT,
                ),
            ),
            statement: z.string().max(
                STATEMENT_LIMIT,
                sprintf(
                    /* translators: %d: the most characters the statement may have. */
                    __('Keep the statement under %d characters.', 'iarf-network'),
                    STATEMENT_LIMIT,
                ),
            ),
            statement_required: z.boolean(),
            statement_ask_again: z.boolean(),
        })
        .superRefine((values, context) => {
            if (values.statement_required && !values.statement.trim())
                context.addIssue({
                    code: 'custom',
                    path: ['statement'],
                    message: emptyStatementMessage(),
                });
        });

function Part({ title, intro, children }: { title: string; intro?: string; children: ReactNode }) {
    const id = useId();
    return (
        <section
            aria-labelledby={id}
            className="space-y-3 border-t border-gray-200 py-6 first:border-t-0 first:pt-0"
        >
            <div className="space-y-1">
                <h4 id={id} className="text-base font-semibold text-gray-900">
                    {title}
                </h4>
                {intro && (
                    <p className="max-w-2xl text-sm leading-relaxed text-gray-600">{intro}</p>
                )}
            </div>
            {children}
        </section>
    );
}

function Choice<Name extends FieldPath<SettingsValues>>({
    control,
    name,
    legend,
    choices,
}: {
    control: Control<SettingsValues>;
    name: Name;
    legend: string;
    choices: Array<{ value: string; label: string; detail?: string; hint?: string }>;
}) {
    return (
        <Controller
            control={control}
            name={name}
            render={({ field }) => (
                <fieldset className="space-y-1.5">
                    <legend className="mb-1 text-sm font-medium text-gray-800">{legend}</legend>
                    {choices.map((choice) => (
                        <label
                            key={choice.value}
                            className="flex min-h-[2.75rem] items-start gap-3 py-1 text-sm text-gray-800 md:min-h-0"
                        >
                            <input
                                type="radio"
                                name={name}
                                value={choice.value}
                                checked={field.value === choice.value}
                                onChange={() => field.onChange(choice.value)}
                                className="mt-0.5 h-4 w-4 text-primary"
                            />
                            <span>
                                <span className="block">{choice.label}</span>
                                {choice.detail && (
                                    <span className="block text-xs leading-relaxed text-gray-500">
                                        {choice.detail}
                                    </span>
                                )}
                                {choice.hint && (
                                    <span className="mt-0.5 block text-xs leading-relaxed text-gray-500">
                                        {choice.hint}
                                    </span>
                                )}
                            </span>
                        </label>
                    ))}
                </fieldset>
            )}
        />
    );
}

/**
 * The confirmation lives in the page, not the form, which stays mounted while the saved settings
 * are read back. A different group gets a new form.
 */
function SettingsForm({
    groupId,
    currentUserId,
    settings,
    access,
    saved,
    setSaved,
}: {
    groupId: number;
    currentUserId: number;
    settings: ContactSettings;
    access: ContactAccess | undefined;
    saved: string;
    setSaved: (message: string) => void;
}) {
    const refresh = useRefreshContacts(groupId);
    const guidanceId = useId();
    const statementId = useId();
    const [failure, setFailure] = useState('');
    // The copy the edits start from. A save sends its revision, so a change someone else made
    // meanwhile is refused rather than written over.
    const baseRef = useRef(settings);
    const {
        control,
        register,
        handleSubmit,
        reset,
        setError: setFieldError,
        setValue,
        setFocus,
        formState: { errors, isDirty },
    } = useForm<SettingsValues>({
        resolver: zodResolver(schema()),
        defaultValues: toSettingsValues(settings),
    });
    // A refreshed copy replaces the form only while no edits are in progress.
    useEffect(() => {
        if (isDirty || settings.revision === baseRef.current.revision) return;
        baseRef.current = settings;
        reset(toSettingsValues(settings));
    }, [settings, isDirty, reset]);
    const values = useWatch({ control }) as SettingsValues;
    const guidance = values.guidance ?? '';
    const statement = values.statement ?? '';
    // A statement members must accept cannot be empty: said as it happens, and Save waits for it.
    const statementMissing = !!values.statement_required && !statement.trim();
    const statementError =
        errors.statement?.message || (statementMissing ? emptyStatementMessage() : '');
    const period = shownPeriod(settings, values);
    const savedFull = settings.api_access === 'full';
    const options = settings.members.map((member) => ({ id: member.id, name: member.name }));

    const save = useMutation({
        mutationFn: (next: SettingsValues) =>
            updateContactSettings(
                groupId,
                baseRef.current.revision,
                buildSettingsInput(baseRef.current, next),
            ),
        onSuccess: (next) => {
            setFailure('');
            setSaved(__('Settings saved.', 'iarf-network'));
            baseRef.current = next;
            reset(toSettingsValues(next));
            void refresh();
        },
        onError: (error) => {
            setSaved('');
            const result = readContactFailure(
                error,
                __('The settings could not be saved.', 'iarf-network'),
            );
            // The server's own check on the statement, shown where the form shows its own.
            if (result.code === 'contacts_statement_empty') {
                setFailure('');
                setFieldError('statement', { message: result.message }, { shouldFocus: true });
                return;
            }
            // A conflict means this copy is out of date, so fetch the current one.
            if (result.status === 409) void refresh();
            setFailure(
                result.status === 409
                    ? __(
                          'These settings were changed by someone else. Reload to see the current settings.',
                          'iarf-network',
                      )
                    : result.message,
            );
        },
    });

    const picker = (
        name: 'view' | 'edit' | 'manage',
        legend: string,
        action: 'see' | 'edit',
        membersLabel: string,
    ) => (
        <Controller
            control={control}
            name={name}
            render={({ field }) => (
                <AudiencePicker
                    legend={legend}
                    action={action}
                    value={field.value}
                    onChange={field.onChange}
                    people={settings.people}
                    options={options}
                    groupId={groupId}
                    currentUserId={currentUserId}
                    membersLabel={membersLabel}
                    showSummary={false}
                />
            )}
        />
    );

    return (
        <form
            noValidate
            onSubmit={handleSubmit(async (values) => {
                setSaved('');
                // A wider audience lets more people see the history of what it covers, so the member is asked first.
                const previous = toSettingsValues(settings);
                const widens = (['view', 'edit', 'manage'] as const).some((key) =>
                    widensAudience(previous[key], values[key]),
                );
                if (
                    widens &&
                    !(await confirmDialog({
                        title: __('Let more people in?', 'iarf-network'),
                        message: __(
                            'People who gain access will also see the history of the contacts this setting covers.',
                            'iarf-network',
                        ),
                        confirmLabel: __('Save', 'iarf-network'),
                    }))
                )
                    return;
                save.mutate(values);
            })}
            className="max-w-3xl"
        >
            {settings.official && (
                <Part title={__('Official records', 'iarf-network')}>
                    <div className="max-w-2xl space-y-2 text-sm leading-relaxed text-gray-700">
                        <p>
                            {settings.official.scopes.length > 0
                                ? sprintf(
                                      /* translators: 1: the name of a source of official records, 2: a list of categories. */
                                      __(
                                          'A site administrator has made this group official. Records %1$s files under %2$s are shared with it and kept in step; their official details are changed at the source.',
                                          'iarf-network',
                                      ),
                                      settings.official.provider_name,
                                      formatList(settings.official.scopes),
                                  )
                                : sprintf(
                                      /* translators: %s: the name of a source of official records. */
                                      __(
                                          'A site administrator has made this group official. Records chosen from %s are shared with it and kept in step; their official details are changed at the source.',
                                          'iarf-network',
                                      ),
                                      settings.official.provider_name,
                                  )}
                        </p>
                        <p>
                            {__(
                                'While it is official, the group stays private or hidden, sits under no other group, counts only its direct members and lets only its admins invite. A site administrator changes those.',
                                'iarf-network',
                            )}
                        </p>
                        {settings.official.stewards.length > 0 && (
                            <p>
                                {sprintf(
                                    /* translators: %s: a list of people's names. */
                                    __('Stewards: %s.', 'iarf-network'),
                                    formatList(
                                        settings.official.stewards.map((steward) => steward.name),
                                    ),
                                )}
                            </p>
                        )}
                    </div>
                </Part>
            )}
            <Part
                title={__('Who can use contacts', 'iarf-network')}
                intro={__(
                    'Managers see every contact, look after the trash and can lift limits. Group admins always manage.',
                    'iarf-network',
                )}
            >
                <div className="space-y-6">
                    {picker(
                        'view',
                        __('Who can see contacts', 'iarf-network'),
                        'see',
                        __('All members', 'iarf-network'),
                    )}
                    {picker(
                        'edit',
                        __('Who can add and edit', 'iarf-network'),
                        'edit',
                        __('All members who can see contacts', 'iarf-network'),
                    )}
                    {picker(
                        'manage',
                        __('Who manages contacts', 'iarf-network'),
                        'edit',
                        __('All members who can see contacts', 'iarf-network'),
                    )}
                </div>
            </Part>
            <Part title={__('Restrictions', 'iarf-network')}>
                <Choice
                    control={control}
                    name="restrict_by"
                    legend={__('Who may limit a contact to fewer people', 'iarf-network')}
                    choices={[
                        { value: 'editors', label: __('Anyone who can edit', 'iarf-network') },
                        { value: 'managers', label: __('Managers only', 'iarf-network') },
                    ]}
                />
                <Choice
                    control={control}
                    name="entry_editing"
                    legend={__('Who may edit a history entry', 'iarf-network')}
                    choices={[
                        { value: 'authors', label: __('Its author and managers', 'iarf-network') },
                        {
                            value: 'editors',
                            label: __('Anyone who can edit the contact', 'iarf-network'),
                        },
                    ]}
                />
            </Part>
            <Part title={__('Members through a parent group', 'iarf-network')}>
                <Choice
                    control={control}
                    name="include_inherited"
                    legend={__(
                        'People who belong to this group through a parent group',
                        'iarf-network',
                    )}
                    choices={[
                        { value: 'yes', label: __('Count them as members here', 'iarf-network') },
                        { value: 'no', label: __('Only direct members count', 'iarf-network') },
                    ]}
                />
            </Part>
            <Part title={__('Agents and connected apps', 'iarf-network')}>
                <Choice
                    control={control}
                    name="api_access"
                    legend={__('What agents and connected apps may do', 'iarf-network')}
                    choices={[
                        {
                            value: 'off',
                            label: __('Off', 'iarf-network'),
                            detail: __(
                                'Agents and connected apps cannot open this group’s contacts.',
                                'iarf-network',
                            ),
                        },
                        {
                            value: 'read',
                            label: __('Read only', 'iarf-network'),
                            detail: __(
                                'They can read what the member they work for can read.',
                                'iarf-network',
                            ),
                        },
                        {
                            value: 'read_write',
                            label: __('Add and edit', 'iarf-network'),
                            detail: __(
                                'They can add and edit records and add restrictions, but not loosen them or change settings.',
                                'iarf-network',
                            ),
                        },
                        {
                            value: 'full',
                            label: __('Everything the member may do', 'iarf-network'),
                            detail: __(
                                'Including restoring from the trash, loosening restrictions and changing these settings, except what is listed below.',
                                'iarf-network',
                            ),
                            hint: __(
                                'Where some contacts are kept from agents, they still cannot loosen anything.',
                                'iarf-network',
                            ),
                        },
                    ]}
                />
                {values.api_access === 'full' && (
                    <div className="ml-7 space-y-2">
                        {savedFull && (
                            <p className="text-sm text-gray-700">
                                {fullAccessLine(
                                    settings.api_access,
                                    settings.api_full_until,
                                    undefined,
                                    settings.api_access_effective,
                                )}
                            </p>
                        )}
                        <Controller
                            control={control}
                            name="api_full_for"
                            render={({ field }) => (
                                <fieldset className="space-y-1.5">
                                    <legend className="mb-1 text-sm font-medium text-gray-800">
                                        {__('For how long', 'iarf-network')}
                                    </legend>
                                    {(
                                        [
                                            ['hour', __('For one hour', 'iarf-network')],
                                            ['day', __('For 24 hours', 'iarf-network')],
                                            ['always', __('Until switched off', 'iarf-network')],
                                        ] as const
                                    ).map(([choice, label]) => (
                                        <label
                                            key={choice}
                                            className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]"
                                        >
                                            <input
                                                type="radio"
                                                name="api_full_for"
                                                value={choice}
                                                checked={period === choice}
                                                onChange={() => field.onChange(choice)}
                                                className="h-4 w-4 text-primary"
                                            />
                                            {label}
                                        </label>
                                    ))}
                                    {savedFull && (
                                        <p className={hintClass}>
                                            {__(
                                                'Choosing a period starts it again from now.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    )}
                                </fieldset>
                            )}
                        />
                    </div>
                )}
                <div className="max-w-2xl rounded-lg border border-gray-200 p-4">
                    <p className="text-sm font-medium text-gray-900">
                        {__('Whatever the setting, agents never:', 'iarf-network')}
                    </p>
                    <ul
                        className="mt-2 space-y-1 text-sm leading-relaxed text-gray-700"
                        style={{ listStyle: 'disc', paddingLeft: '1.25rem' }}
                    >
                        <li>{__('see what is kept from agents', 'iarf-network')}</li>
                        <li>
                            {__(
                                'change these agent settings, the guidance or the statement',
                                'iarf-network',
                            )}
                        </li>
                        <li>{__('delete a record with “never record again”', 'iarf-network')}</li>
                        <li>{__('accept the statement for anyone', 'iarf-network')}</li>
                        <li>
                            {__(
                                'loosen anything, restore from the trash, or change who belongs to this group, while it keeps contacts from agents',
                                'iarf-network',
                            )}
                        </li>
                    </ul>
                    <p className="mt-3 text-sm leading-relaxed text-gray-600">
                        {__(
                            'An agent that uses your signed-in browser counts as you, and none of this applies to it.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </Part>
            <Part title={__('Calendar', 'iarf-network')}>
                <Choice
                    control={control}
                    name="calendar"
                    legend={__('Follow-ups in the lead’s own calendar', 'iarf-network')}
                    choices={[
                        {
                            value: 'neutral',
                            label: __('On', 'iarf-network'),
                            detail: __(
                                'Shown without names in calendar apps that subscribe.',
                                'iarf-network',
                            ),
                        },
                        { value: 'off', label: __('Off', 'iarf-network') },
                    ]}
                />
            </Part>
            <Part title={__('Guidance for contributors', 'iarf-network')}>
                <label htmlFor={guidanceId} className="sr-only">
                    {__('Guidance for contributors', 'iarf-network')}
                </label>
                <textarea
                    id={guidanceId}
                    rows={7}
                    aria-describedby={`${guidanceId}-hint`}
                    {...register('guidance')}
                    className={textareaClass}
                />
                <div
                    id={`${guidanceId}-hint`}
                    className="flex flex-wrap justify-between gap-2 text-xs text-gray-500"
                >
                    <span>
                        {__(
                            'Shown at the top of the Contacts tab and given to assistants working for members.',
                            'iarf-network',
                        )}
                    </span>
                    <span
                        className={guidance.length > GUIDANCE_LIMIT ? 'text-red-600' : ''}
                        aria-live="polite"
                    >
                        {sprintf(
                            /* translators: 1: characters used, 2: the most allowed. */
                            __('%1$d of %2$d characters', 'iarf-network'),
                            guidance.length,
                            GUIDANCE_LIMIT,
                        )}
                    </span>
                </div>
                <FieldError message={errors.guidance?.message} />
            </Part>
            <Part
                title={__('Statement', 'iarf-network')}
                intro={__(
                    'What members agree to before they see contacts: what to record, how to choose a sensitivity level, what must stay in the group, and whom to tell about requests or problems.',
                    'iarf-network',
                )}
            >
                <label htmlFor={statementId} className="sr-only">
                    {__('Statement', 'iarf-network')}
                </label>
                <textarea
                    id={statementId}
                    rows={7}
                    aria-describedby={`${statementId}-hint ${statementId}-error`}
                    aria-invalid={!!statementError}
                    {...register('statement')}
                    className={textareaClass}
                />
                <div
                    id={`${statementId}-hint`}
                    className="flex flex-wrap justify-between gap-2 text-xs text-gray-500"
                >
                    <span>
                        {settings.statement_version > 0 &&
                            [
                                sprintf(
                                    /* translators: %d: the statement's version number. */
                                    __('Version %d.', 'iarf-network'),
                                    settings.statement_version,
                                ),
                                settings.statement_required && access ? acceptedCount(access) : '',
                            ]
                                .filter(Boolean)
                                .join(' ')}
                    </span>
                    <span
                        className={statement.length > STATEMENT_LIMIT ? 'text-red-600' : ''}
                        aria-live="polite"
                    >
                        {sprintf(
                            /* translators: 1: characters used, 2: the most allowed. */
                            __('%1$d of %2$d characters', 'iarf-network'),
                            statement.length,
                            STATEMENT_LIMIT,
                        )}
                    </span>
                </div>
                <FieldError id={`${statementId}-error`} message={statementError} />
                {/* Only into an empty statement: nothing the admin wrote is ever replaced. */}
                {!statement.trim() && (
                    <div>
                        <Button
                            variant="default"
                            size="sm"
                            label={__('Start from a suggested statement', 'iarf-network')}
                            onClick={() => {
                                setValue('statement', suggestedStatement(), {
                                    shouldDirty: true,
                                    shouldValidate: true,
                                });
                                setFocus('statement');
                            }}
                        />
                    </div>
                )}
                <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                    <input
                        type="checkbox"
                        className="h-4 w-4 rounded text-primary"
                        {...register('statement_required')}
                    />
                    {__('Members accept this before they see contacts', 'iarf-network')}
                </label>
                {askAgainApplies(settings, values) && (
                    <div className="ml-7">
                        <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                            <input
                                type="checkbox"
                                className="h-4 w-4 rounded text-primary"
                                {...register('statement_ask_again')}
                            />
                            {__('Ask everyone to accept it again', 'iarf-network')}
                        </label>
                        <p className="text-xs text-gray-500">
                            {__('Leave this off for small corrections.', 'iarf-network')}
                        </p>
                    </div>
                )}
            </Part>
            <div className="sticky bottom-0 -mx-1 space-y-3 border-t border-gray-200 bg-white px-1 py-3">
                <div aria-live="assertive">
                    {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
                </div>
                <p aria-live="polite" className={saved ? 'text-sm text-gray-600' : 'sr-only'}>
                    {saved}
                </p>
                <div className="flex gap-2">
                    <Button
                        type="submit"
                        variant="primary"
                        label={
                            save.isPending
                                ? __('Saving...', 'iarf-network')
                                : __('Save settings', 'iarf-network')
                        }
                        disabled={save.isPending || statementMissing}
                    />
                    {isDirty && (
                        <Button
                            variant="ghost"
                            label={__('Undo changes', 'iarf-network')}
                            onClick={() => reset(toSettingsValues(settings))}
                        />
                    )}
                </div>
            </div>
        </form>
    );
}

function AccessCell({ label, children }: { label: string; children: ReactNode }) {
    return (
        <td role="cell" className="flex gap-3 py-0.5 md:table-cell md:px-4 md:py-2.5">
            <span className="w-24 shrink-0 text-gray-500 md:hidden">{label}</span>
            <span className="min-w-0">{children}</span>
        </td>
    );
}

/** Who can open contacts and how far, computed by the server from the rules above. */
function WhoHasAccess({ query }: { query: ReturnType<typeof useContactAccess> }) {
    const access = query.data;
    const columns = [
        __('Role', 'iarf-network'),
        __('Can see', 'iarf-network'),
        __('Can edit', 'iarf-network'),
        ...(access?.statement_required ? [__('Statement', 'iarf-network')] : []),
    ];
    return (
        <Part title={__('Who has access', 'iarf-network')}>
            {query.isLoading && <LoadingText />}
            {query.isError && (
                <InlineNotice tone="error">
                    {
                        readContactFailure(
                            query.error,
                            __('The list could not be loaded.', 'iarf-network'),
                        ).message
                    }
                </InlineNotice>
            )}
            {access && (
                <>
                    <p className="text-sm text-gray-700">{accessSummary(access)}</p>
                    <div className="rounded-lg border border-gray-200 bg-white md:overflow-x-auto">
                        <table role="table" className="block w-full text-left text-sm md:table">
                            <thead role="rowgroup" className="hidden md:table-header-group">
                                <tr
                                    role="row"
                                    className="border-b border-gray-200 text-xs text-gray-500"
                                >
                                    <th
                                        role="columnheader"
                                        scope="col"
                                        className="px-4 py-2 font-medium"
                                    >
                                        {__('Name', 'iarf-network')}
                                    </th>
                                    {columns.map((column) => (
                                        <th
                                            key={column}
                                            role="columnheader"
                                            scope="col"
                                            className="px-4 py-2 font-medium"
                                        >
                                            {column}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody
                                role="rowgroup"
                                className="block divide-y divide-gray-100 md:table-row-group"
                            >
                                {access.members.map((member) => (
                                    <tr
                                        key={member.user_id}
                                        role="row"
                                        className="block px-4 py-3 align-top text-gray-800 md:table-row md:p-0"
                                    >
                                        <th
                                            role="rowheader"
                                            scope="row"
                                            className="block pb-1 font-medium text-gray-900 md:table-cell md:px-4 md:py-2.5"
                                        >
                                            {member.name}
                                        </th>
                                        <AccessCell label={columns[0]}>
                                            {roleText(member)}
                                        </AccessCell>
                                        <AccessCell label={columns[1]}>
                                            {rankName(member.view_rank, access.levels)}
                                        </AccessCell>
                                        <AccessCell label={columns[2]}>
                                            {editRankName(member, access.levels)}
                                        </AccessCell>
                                        {access.statement_required && (
                                            <AccessCell label={columns[3]}>
                                                {statementCell(member, true)}
                                            </AccessCell>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {access.truncated && (
                        <p className="text-xs text-gray-500">
                            {__('Only the first 500 members are listed.', 'iarf-network')}
                        </p>
                    )}
                </>
            )}
        </Part>
    );
}

/**
 * Needs no contacts context: a group admin reaches it before accepting the group's statement, so
 * that the statement can always be corrected.
 */
export default function ContactSettingsPage({
    groupId,
    currentUserId,
}: {
    groupId: number;
    currentUserId: number;
}) {
    const query = useContactSettings(groupId);
    const access = useContactAccess(groupId);
    const [saved, setSaved] = useState('');
    if (query.isLoading) return <LoadingText />;
    if (query.isError || !query.data)
        return (
            <ErrorState
                message={
                    readContactFailure(
                        query.error,
                        __('The settings could not be loaded.', 'iarf-network'),
                    ).message
                }
                onRetry={() => void query.refetch()}
            />
        );
    const settings = query.data;
    return (
        <div className="space-y-6">
            <div className="max-w-2xl space-y-1">
                <h3 className="text-lg font-semibold text-gray-900">
                    {__('Contacts settings', 'iarf-network')}
                </h3>
            </div>
            {settings.warnings.length > 0 && (
                <InlineNotice tone="warning">
                    <ul className="space-y-1" style={{ listStyle: 'disc', paddingLeft: '1rem' }}>
                        {settings.warnings.map((warning) => (
                            <li key={warning.code}>{warning.message}</li>
                        ))}
                    </ul>
                </InlineNotice>
            )}
            {settings.suppression.enabled && !settings.suppression.available && (
                <InlineNotice tone="warning">
                    {__(
                        'This site cannot yet remember the addresses of people who asked to be erased, so they could be added again. The site administrator can fix this.',
                        'iarf-network',
                    )}
                </InlineNotice>
            )}
            <SettingsForm
                key={groupId}
                groupId={groupId}
                currentUserId={currentUserId}
                settings={settings}
                access={access.data}
                saved={saved}
                setSaved={setSaved}
            />
            <div className="max-w-4xl border-t border-gray-200 pt-6">
                <WhoHasAccess query={access} />
            </div>
            <section className="max-w-3xl rounded-lg border border-gray-200 p-4">
                <h4 className="text-sm font-semibold text-gray-900">
                    {__('What these settings cannot do', 'iarf-network')}
                </h4>
                <ul
                    className="mt-2 space-y-1.5 text-sm leading-relaxed text-gray-700"
                    style={{ listStyle: 'disc', paddingLeft: '1.25rem' }}
                >
                    <li>{__('Group admins always see every contact.', 'iarf-network')}</li>
                    <li>
                        {__('Site administrators can reach any group’s contacts.', 'iarf-network')}
                    </li>
                    <li>
                        {__(
                            'Anyone who can join this group becomes a member, so who may join is the outer wall.',
                            'iarf-network',
                        )}
                    </li>
                    <li>
                        {__('Anyone who can see a contact can copy it elsewhere.', 'iarf-network')}
                    </li>
                </ul>
            </section>
        </div>
    );
}
