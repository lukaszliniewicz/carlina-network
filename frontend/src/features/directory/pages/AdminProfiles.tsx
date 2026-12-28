import { lazy, Suspense, useId, useState, type KeyboardEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
    getManagedField,
    getProfileManagement,
    getRegistrationAdminState,
    type ConfigurationTokens,
} from '@/api/profileManagement';
import { Button, Heading, TextField } from '@/shared/components/ui';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { RegistrationAdminState } from '../fields/schema';
import ProfileFieldEditor from '../management/ProfileFieldEditor';
import RegistrationBuilder from '../management/RegistrationBuilder';
import { __, sprintf } from '@/shared/i18n/wordpress';

const workspaceKey = ['profile-management-workspace'] as const;
const RegistrationAccessSettings = lazy(
    () => import('../management/settings/RegistrationAccessSettings'),
);
const DirectorySettings = lazy(() => import('../management/DirectorySettings'));
const tabs = ['fields', 'registration', 'directory', 'access'] as const;
type Tab = (typeof tabs)[number];
type EditorSelection = { fieldKey: string | null; session: string; tokens: ConfigurationTokens };

function isAdministratorFlag(value: unknown): boolean {
    return value === true || value === 1 || value === '1';
}

async function readWorkspace(signal?: AbortSignal) {
    const [management, registration] = await Promise.all([
        getProfileManagement(signal),
        getRegistrationAdminState(signal),
    ]);
    if (
        management.catalogue.configuration_revision !== registration.configuration_revision ||
        management.catalogue.native_signature !== registration.native_signature
    ) {
        throw new Error(
            __(
                'Profile settings changed while loading. Reload the settings to continue.',
                'iarf-network',
            ),
        );
    }
    return { management, registration };
}

export default function AdminProfiles() {
    const id = useId();
    const queryClient = useQueryClient();
    const isAdmin = isAdministratorFlag(window.IARF_Settings?.is_site_admin);
    const [tab, setTab] = useState<Tab>('fields');
    const [accessOpened, setAccessOpened] = useState(false);
    const [builderOpened, setBuilderOpened] = useState(false);
    const [directoryOpened, setDirectoryOpened] = useState(false);
    const [directoryBusy, setDirectoryBusy] = useState(false);
    const [search, setSearch] = useState('');
    const [groupId, setGroupId] = useState('all');
    const [editor, setEditor] = useState<EditorSelection | null>(null);
    const [fieldBusy, setFieldBusy] = useState(false);
    const [formBusy, setFormBusy] = useState(false);
    const [message, setMessage] = useState('');
    const workspace = useQuery({
        queryKey: workspaceKey,
        queryFn: ({ signal }) => readWorkspace(signal),
        enabled: isAdmin,
        staleTime: Infinity,
        refetchOnWindowFocus: false,
        retry: false,
    });
    const detail = useQuery({
        queryKey: ['profile-manager-field', editor],
        queryFn: async ({ signal }) => {
            if (!editor?.fieldKey) throw new Error(__('Select a field first.', 'iarf-network'));
            const field = await getManagedField(editor.fieldKey, signal);
            if (
                field.configuration_revision !== editor.tokens.configuration_revision ||
                field.native_signature !== editor.tokens.native_signature
            ) {
                throw new Error(
                    __(
                        'This field changed while loading. Reload the settings and select it again.',
                        'iarf-network',
                    ),
                );
            }
            return field;
        },
        enabled: isAdmin && !!editor?.fieldKey && !!workspace.data,
        staleTime: Infinity,
        gcTime: 0,
        refetchOnWindowFocus: false,
        retry: false,
    });
    // The workspace and the directory settings both show the profile configuration, so both refresh.
    const reload = () =>
        Promise.all([
            queryClient.invalidateQueries({ queryKey: workspaceKey }),
            queryClient.invalidateQueries({ queryKey: ['directory-settings'] }),
        ]);
    const acceptFormState = (registration: RegistrationAdminState) => {
        queryClient.setQueryData<Awaited<ReturnType<typeof readWorkspace>>>(
            workspaceKey,
            (current) => (current ? { ...current, registration } : current),
        );
        void reload();
    };
    const closeEditor = () => {
        setEditor(null);
        setFieldBusy(false);
        void reload();
    };

    if (!isAdmin)
        return (
            <p role="alert" className="p-6">
                {__('Profile management requires administrator access.', 'iarf-network')}
            </p>
        );
    const data = workspace.data;
    const fields = Object.values(data?.management.catalogue.fields ?? {});
    const query = search.trim().toLocaleLowerCase();
    const filtered = fields.filter(
        (field) =>
            (groupId === 'all' || String(field.group.id) === groupId) &&
            `${field.name} ${field.group.name} ${field.description}`
                .toLocaleLowerCase()
                .includes(query),
    );
    const blocked =
        fieldBusy || formBusy || directoryBusy || workspace.isFetching || workspace.isError;
    const activateTab = (next: Tab) => {
        if (next === 'registration') setBuilderOpened(true);
        if (next === 'access') setAccessOpened(true);
        if (next === 'directory') setDirectoryOpened(true);
        setTab(next);
    };
    const moveTabFocus = (event: KeyboardEvent<HTMLButtonElement>) => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const next =
            tabs[
                event.key === 'Home'
                    ? 0
                    : event.key === 'End'
                      ? tabs.length - 1
                      : (tabs.indexOf(tab) + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) %
                        tabs.length
            ];
        activateTab(next);
        document.getElementById(`${id}-${next}-tab`)?.focus();
    };

    return (
        <div className="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6 min-w-0">
            <header className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <Heading as="h1" size="page">
                        {__('Profiles and registration', 'iarf-network')}
                    </Heading>
                    <p className="mt-2 max-w-2xl text-sm text-gray-600">
                        {__(
                            'Manage profile fields, editing permissions, and the form people complete when joining.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <Button
                    disabled={fieldBusy || formBusy || directoryBusy || workspace.isFetching}
                    onClick={() => void reload()}
                >
                    {__('Reload settings', 'iarf-network')}
                </Button>
            </header>
            {workspace.isPending && (
                <p role="status">{__('Loading profile settings…', 'iarf-network')}</p>
            )}
            {workspace.isError && (
                <p role="alert" className="rounded-xl bg-red-50 p-4 text-sm text-red-800">
                    {getApiErrorMessage(
                        workspace.error,
                        __(
                            'Profile settings could not be loaded. Reload to try again.',
                            'iarf-network',
                        ),
                    )}
                </p>
            )}
            {message && (
                <p role="status" className="rounded-xl bg-green-50 p-3 text-sm text-green-900">
                    {message}
                </p>
            )}
            {data && (
                <>
                    <div
                        role="tablist"
                        aria-label={__('Profile management', 'iarf-network')}
                        className="flex flex-wrap gap-2 border-b border-gray-200 pb-3"
                    >
                        <Button
                            role="tab"
                            id={`${id}-fields-tab`}
                            aria-controls={`${id}-fields`}
                            aria-selected={tab === 'fields'}
                            tabIndex={tab === 'fields' ? 0 : -1}
                            variant={tab === 'fields' ? 'selected' : 'ghost'}
                            disabled={fieldBusy || formBusy || directoryBusy}
                            onClick={() => activateTab('fields')}
                            onKeyDown={moveTabFocus}
                        >
                            {sprintf(__('Profile fields (%1$s)', 'iarf-network'), fields.length)}
                        </Button>
                        <Button
                            role="tab"
                            id={`${id}-registration-tab`}
                            aria-controls={`${id}-registration`}
                            aria-selected={tab === 'registration'}
                            tabIndex={tab === 'registration' ? 0 : -1}
                            variant={tab === 'registration' ? 'selected' : 'ghost'}
                            disabled={fieldBusy || formBusy || directoryBusy}
                            onClick={() => activateTab('registration')}
                            onKeyDown={moveTabFocus}
                        >
                            {__('Registration form', 'iarf-network')}
                        </Button>
                        <Button
                            role="tab"
                            id={`${id}-directory-tab`}
                            aria-controls={`${id}-directory`}
                            aria-selected={tab === 'directory'}
                            tabIndex={tab === 'directory' ? 0 : -1}
                            variant={tab === 'directory' ? 'selected' : 'ghost'}
                            disabled={fieldBusy || formBusy || directoryBusy}
                            onClick={() => activateTab('directory')}
                            onKeyDown={moveTabFocus}
                        >
                            {__('Directory', 'iarf-network')}
                        </Button>
                        <Button
                            role="tab"
                            id={`${id}-access-tab`}
                            aria-controls={`${id}-access`}
                            aria-selected={tab === 'access'}
                            tabIndex={tab === 'access' ? 0 : -1}
                            variant={tab === 'access' ? 'selected' : 'ghost'}
                            disabled={fieldBusy || formBusy || directoryBusy}
                            onClick={() => activateTab('access')}
                            onKeyDown={moveTabFocus}
                        >
                            {__('Access and sign-in', 'iarf-network')}
                        </Button>
                    </div>
                    <fieldset
                        disabled={
                            workspace.isFetching || workspace.isError || formBusy || directoryBusy
                        }
                        className="min-w-0"
                    >
                        <section
                            role="tabpanel"
                            id={`${id}-fields`}
                            aria-labelledby={`${id}-fields-tab`}
                            hidden={tab !== 'fields'}
                            className="space-y-5"
                        >
                            <div className="flex flex-wrap items-end justify-between gap-4">
                                <div className="flex flex-wrap gap-3">
                                    <label className="text-sm font-medium" htmlFor={`${id}-search`}>
                                        {__('Find a field', 'iarf-network')}
                                        <TextField
                                            id={`${id}-search`}
                                            type="search"
                                            value={search}
                                            onChange={(event) => setSearch(event.target.value)}
                                            placeholder={__(
                                                'Search field names or help text',
                                                'iarf-network',
                                            )}
                                        />
                                    </label>
                                    <label className="text-sm font-medium" htmlFor={`${id}-group`}>
                                        {__('Profile group', 'iarf-network')}
                                        <select
                                            id={`${id}-group`}
                                            value={groupId}
                                            onChange={(event) => setGroupId(event.target.value)}
                                            className="mt-1 block rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm"
                                        >
                                            <option value="all">
                                                {__('All groups', 'iarf-network')}
                                            </option>
                                            {data.management.groups.map((group) => (
                                                <option key={group.id} value={group.id}>
                                                    {group.name}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                </div>
                                <Button
                                    variant="primary"
                                    disabled={
                                        blocked ||
                                        editor !== null ||
                                        data.management.groups.length === 0
                                    }
                                    onClick={() => {
                                        setMessage('');
                                        setEditor({
                                            fieldKey: null,
                                            session: crypto.randomUUID(),
                                            tokens: {
                                                configuration_revision:
                                                    data.management.catalogue
                                                        .configuration_revision,
                                                native_signature:
                                                    data.management.catalogue.native_signature,
                                            },
                                        });
                                    }}
                                >
                                    {__('Add profile field', 'iarf-network')}
                                </Button>
                            </div>
                            <div
                                className={`grid items-start gap-5 ${editor ? 'xl:grid-cols-2' : ''}`}
                            >
                                <section
                                    aria-label={__('Profile field list', 'iarf-network')}
                                    className="min-w-0 overflow-hidden rounded-xl border border-gray-200 bg-white"
                                >
                                    <p className="border-b border-gray-100 px-4 py-3 text-sm text-gray-600">
                                        {sprintf(
                                            /* translators: %1$d is the number of fields shown, %2$d is the number of fields in the list. */
                                            __(
                                                '%1$d of %2$d fields. Archiving a field hides it from members and keeps its stored values.',
                                                'iarf-network',
                                            ),
                                            filtered.length,
                                            fields.length,
                                        )}
                                    </p>
                                    <ul className="divide-y divide-gray-100">
                                        {filtered.map((field) => (
                                            <li
                                                key={field.field_key}
                                                className="flex items-start justify-between gap-3 p-4"
                                            >
                                                <div className="min-w-0">
                                                    <Heading
                                                        as="h2"
                                                        size="body"
                                                        weight="bold"
                                                        className="m-0 break-words text-gray-900"
                                                    >
                                                        {field.name}
                                                    </Heading>
                                                    <p className="mt-1 text-xs text-gray-500">
                                                        {field.group.name} ·{' '}
                                                        {field.kind?.replaceAll('_', ' ') ??
                                                            sprintf(
                                                                __(
                                                                    'Provider field: %s',
                                                                    'iarf-network',
                                                                ),
                                                                field.native_type,
                                                            )}
                                                    </p>
                                                    <div className="mt-2 flex flex-wrap gap-2 text-xs text-gray-600">
                                                        {field.native_required && (
                                                            <span className="rounded bg-amber-50 px-2 py-1">
                                                                {__('Required', 'iarf-network')}
                                                            </span>
                                                        )}
                                                        {field.policy.archived ? (
                                                            <span className="rounded bg-gray-100 px-2 py-1">
                                                                {__('Archived', 'iarf-network')}
                                                            </span>
                                                        ) : !field.policy.enabled ? (
                                                            <span className="rounded bg-gray-100 px-2 py-1">
                                                                {__(
                                                                    'Editing disabled',
                                                                    'iarf-network',
                                                                )}
                                                            </span>
                                                        ) : (
                                                            field.policy.edit_contexts.map(
                                                                (context) => (
                                                                    <span
                                                                        key={context}
                                                                        className="rounded bg-gray-50 px-2 py-1"
                                                                    >
                                                                        {context === 'registration'
                                                                            ? __(
                                                                                  'Registration',
                                                                                  'iarf-network',
                                                                              )
                                                                            : context === 'profile'
                                                                              ? __(
                                                                                    'Member profile',
                                                                                    'iarf-network',
                                                                                )
                                                                              : __(
                                                                                    'Admin editing',
                                                                                    'iarf-network',
                                                                                )}
                                                                    </span>
                                                                ),
                                                            )
                                                        )}
                                                    </div>
                                                </div>
                                                <Button
                                                    size="sm"
                                                    aria-label={sprintf(
                                                        __('Edit %1$s', 'iarf-network'),
                                                        field.name,
                                                    )}
                                                    disabled={blocked || editor !== null}
                                                    onClick={() => {
                                                        setMessage('');
                                                        setEditor({
                                                            fieldKey: field.field_key,
                                                            session: crypto.randomUUID(),
                                                            tokens: {
                                                                configuration_revision:
                                                                    data.management.catalogue
                                                                        .configuration_revision,
                                                                native_signature:
                                                                    data.management.catalogue
                                                                        .native_signature,
                                                            },
                                                        });
                                                    }}
                                                >
                                                    {__('Edit', 'iarf-network')}
                                                </Button>
                                            </li>
                                        ))}
                                    </ul>
                                    {filtered.length === 0 && (
                                        <p className="p-5 text-sm text-gray-500">
                                            {__('No fields match these filters.', 'iarf-network')}
                                        </p>
                                    )}
                                </section>
                                {editor &&
                                    (editor.fieldKey === null || detail.data ? (
                                        <ProfileFieldEditor
                                            key={editor.session}
                                            state={editor.fieldKey === null ? null : detail.data!}
                                            field={
                                                editor.fieldKey === null
                                                    ? undefined
                                                    : data.management.catalogue.fields[
                                                          editor.fieldKey
                                                      ]
                                            }
                                            management={data.management}
                                            registrationOpen={data.registration.enabled}
                                            onBusyChange={setFieldBusy}
                                            onClose={closeEditor}
                                            onSaved={() => {
                                                setMessage(
                                                    __('Profile field saved.', 'iarf-network'),
                                                );
                                                closeEditor();
                                            }}
                                        />
                                    ) : (
                                        <section
                                            aria-label={__(
                                                'Profile field settings',
                                                'iarf-network',
                                            )}
                                            className="rounded-xl border border-gray-200 bg-white p-5"
                                        >
                                            {detail.isError ? (
                                                <p role="alert" className="text-sm text-red-700">
                                                    {getApiErrorMessage(
                                                        detail.error,
                                                        __(
                                                            'The field could not be loaded.',
                                                            'iarf-network',
                                                        ),
                                                    )}
                                                </p>
                                            ) : (
                                                <p role="status">
                                                    {__('Loading field settings…', 'iarf-network')}
                                                </p>
                                            )}
                                            <Button className="mt-4" onClick={closeEditor}>
                                                {__('Back to fields', 'iarf-network')}
                                            </Button>
                                        </section>
                                    ))}
                            </div>
                        </section>
                    </fieldset>
                    <section
                        role="tabpanel"
                        id={`${id}-registration`}
                        aria-labelledby={`${id}-registration-tab`}
                        hidden={tab !== 'registration'}
                    >
                        {builderOpened && (
                            <fieldset
                                disabled={
                                    workspace.isFetching ||
                                    workspace.isError ||
                                    fieldBusy ||
                                    directoryBusy
                                }
                                className="min-w-0"
                            >
                                <RegistrationBuilder
                                    state={data.registration}
                                    management={data.management}
                                    onStateChange={acceptFormState}
                                    onBusyChange={setFormBusy}
                                />
                            </fieldset>
                        )}
                    </section>
                    <section
                        role="tabpanel"
                        id={`${id}-directory`}
                        aria-labelledby={`${id}-directory-tab`}
                        hidden={tab !== 'directory'}
                    >
                        {directoryOpened && (
                            <fieldset
                                disabled={
                                    workspace.isFetching ||
                                    workspace.isError ||
                                    fieldBusy ||
                                    formBusy
                                }
                                className="min-w-0"
                            >
                                <Suspense
                                    fallback={
                                        <p role="status">
                                            {__('Loading directory settings…', 'iarf-network')}
                                        </p>
                                    }
                                >
                                    <DirectorySettings
                                        management={data.management}
                                        onBusyChange={setDirectoryBusy}
                                        onSaved={() => {
                                            setMessage(
                                                __('Directory settings saved.', 'iarf-network'),
                                            );
                                            void reload();
                                        }}
                                    />
                                </Suspense>
                            </fieldset>
                        )}
                    </section>
                    <section
                        role="tabpanel"
                        id={`${id}-access`}
                        aria-labelledby={`${id}-access-tab`}
                        hidden={tab !== 'access'}
                    >
                        {accessOpened && (
                            <Suspense
                                fallback={
                                    <p role="status">
                                        {__('Loading access settings…', 'iarf-network')}
                                    </p>
                                }
                            >
                                <RegistrationAccessSettings fields={fields} />
                            </Suspense>
                        )}
                    </section>
                </>
            )}
        </div>
    );
}
