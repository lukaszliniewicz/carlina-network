import DirectoryFieldSettings from './DirectoryFieldSettings';
import { moveDirectoryEntry as move } from '../directory/ordering';
import { useEffect, useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
    getDirectorySettings,
    previewDirectorySettings,
    saveDirectorySettings,
} from '@/api/directory';
import { Button, Heading, TextField } from '@/shared/components/ui';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import type { ProfileManagementState } from '../fields/catalogue';
import {
    type DirectoryAdminState,
    type DirectoryComposition,
    type DirectoryPreview,
} from '@/shared/members/directoryModels';
import DirectoryMemberCards from '../directory/DirectoryMemberCards';
import DirectoryValueRulesEditor from './DirectoryValueRulesEditor';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props {
    management: ProfileManagementState;
    onSaved: () => void;
    onBusyChange: (busy: boolean) => void;
}
const settingsKey = ['directory-settings'] as const;
const control = 'block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm';

/**
 * The problem with one refused directory setting, in words, named by the row or field it belongs to.
 * The server names the setting by its path, such as filters.0.field_key.
 */
const describeDirectoryProblem = (key: string, management: ProfileManagementState): string => {
    if (key.startsWith('references.')) {
        const fieldKey = key.slice('references.'.length);
        const label = management.catalogue.fields[fieldKey]?.name ?? fieldKey;
        return `${label} is no longer available in the directory. Remove it from the layout.`;
    }
    if (key === 'summary_field') return 'The summary field must be one the directory can show.';
    if (key === 'catalogue')
        return __(
            'The profile fields could not be checked. Reload settings and try again.',
            'iarf-network',
        );
    if (key === 'schema')
        return __(
            'This layout does not match the current profile fields and member types. Reload settings and check the preview again.',
            'iarf-network',
        );
    const [section, position, part] = key.split('.');
    const row = /^\d+$/.test(position ?? '') ? Number(position) + 1 : null;
    if (row === null || part === undefined) return 'One setting in the layout is not valid.';
    if (section === 'filters' && part === 'field_key')
        return `Filter ${row} needs a field that can be used as a filter.`;
    if (section === 'details' && part === 'field_key')
        return `Detail ${row} needs a field that the directory can show.`;
    if (section === 'details' && part === 'icon') return `Detail ${row} needs a valid icon.`;
    if (section === 'value_rules' && part === 'field_key')
        return `Value rule ${row} needs a field that can be used for value rules.`;
    if (section === 'value_rules')
        return `Value rule ${row} has a label, badge or value that is not valid.`;
    if (section === 'member_types' && part === 'slug')
        return `Member type ${row} is no longer available. Choose another.`;
    if (section === 'member_types') return `Member type ${row} needs a valid label.`;
    return __('One setting in the layout is not valid.', 'iarf-network');
};
/** A copy the editor can change without touching the saved settings it was read from. */
const copyOf = (composition: DirectoryComposition) => structuredClone(composition);
function DirectoryEditor({
    state,
    management,
    onSaved,
    onBusyChange,
}: Props & { state: DirectoryAdminState }) {
    const client = useQueryClient();
    const [draft, setDraft] = useState(() => structuredClone(state.composition));
    const [preview, setPreview] = useState<DirectoryPreview | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [saved, setSaved] = useState(false);
    const commandKeyRef = useRef<string | null>(null);
    const fields = Object.values(management.catalogue.fields);
    const tokens = {
        configuration_revision: state.configuration_revision,
        native_signature: state.native_signature,
    };
    // The saved settings changed under this copy: a reload, or another administrator. A clean draft
    // takes them silently. Unsaved edits stay, and the preview has to be run again before saving.
    const [adopted, setAdopted] = useState(state);
    if (state !== adopted) {
        setAdopted(state);
        if (
            state.configuration_revision !== adopted.configuration_revision ||
            state.native_signature !== adopted.native_signature
        ) {
            // Just saved here (the page says so): the answer may be tidier than what was sent.
            if (saved || JSON.stringify(draft) === JSON.stringify(adopted.composition))
                setDraft(copyOf(state.composition));
            setPreview(null);
            setError('');
        }
    }
    useEffect(() => {
        commandKeyRef.current = null;
    }, [state.configuration_revision, state.native_signature]);
    const mismatch =
        management.catalogue.configuration_revision !== state.configuration_revision ||
        management.catalogue.native_signature !== state.native_signature;
    useUnsavedWork(JSON.stringify(draft) !== JSON.stringify(state.composition));
    const change = (patch: Partial<DirectoryComposition>) => {
        setDraft((previous) => ({ ...previous, ...patch }));
        setPreview(null);
        setError('');
        setSaved(false);
        commandKeyRef.current = null;
    };
    const perform = async (save: boolean) => {
        setBusy(true);
        onBusyChange(true);
        setError('');
        setSaved(false);
        try {
            if (!save) setPreview(await previewDirectorySettings(draft, tokens));
            else if (preview?.compatible) {
                commandKeyRef.current ??= crypto.randomUUID();
                const result = await saveDirectorySettings(
                    draft,
                    tokens,
                    preview.impact_token,
                    commandKeyRef.current,
                );
                setSaved(true);
                client.setQueryData(settingsKey, result);
                void client.invalidateQueries({ queryKey: ['member-directory-schema'] });
                void client.invalidateQueries({ queryKey: ['members', 'directory'] });
                onSaved();
            }
        } catch (failure) {
            setError(
                getApiErrorMessage(
                    failure,
                    __(
                        'Directory settings could not be saved. Reload settings if another administrator changed them.',
                        'iarf-network',
                    ),
                ),
            );
        } finally {
            setBusy(false);
            onBusyChange(false);
        }
    };
    const eligibleFields = fields.filter((field) => !field.field_key.startsWith('buddypress.'));
    return (
        <div className="space-y-5">
            <div>
                <Heading as="h2" size="card">
                    {__('Member directory', 'iarf-network')}
                </Heading>
                <p className="mt-2 max-w-3xl text-sm text-gray-600">
                    {__(
                        'Choose how existing profile fields appear in the directory. Field definitions, answer choices and privacy stay in Profile fields. Registration can remain closed.',
                        'iarf-network',
                    )}
                </p>
            </div>
            {state.source !== 'configured' && (
                <p className="rounded-lg bg-blue-50 p-3 text-sm text-blue-900">
                    {state.source === 'iarf_preset'
                        ? __(
                              'The directory currently uses the built-in preset. Saving creates an editable configuration.',
                              'iarf-network',
                          )
                        : __(
                              'The directory currently shows basic member identity. Choose optional fields below.',
                              'iarf-network',
                          )}
                </p>
            )}
            {mismatch && (
                <p role="alert" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                    {__(
                        'Profile settings changed. Reload settings before editing the directory.',
                        'iarf-network',
                    )}
                </p>
            )}
            {error && (
                <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">
                    {error}
                </p>
            )}
            <fieldset disabled={busy || mismatch} className="min-w-0 space-y-5">
                <DirectoryFieldSettings
                    management={management}
                    eligibility={state.eligibility}
                    draft={draft}
                    change={change}
                />
                <section className="rounded-xl border border-gray-200 bg-white p-4">
                    <Heading as="h3" size="card">
                        {__('Member-type shortcuts', 'iarf-network')}
                    </Heading>
                    <p className="my-2 text-sm text-gray-600">
                        {__(
                            'Use existing member types. These shortcuts do not change account permissions.',
                            'iarf-network',
                        )}
                    </p>
                    <div className="space-y-2">
                        {management.member_types.map((type) => (
                            <label key={type.id} className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    aria-label={sprintf(
                                        __('Directory shortcut: %1$s', 'iarf-network'),
                                        type.label,
                                    )}
                                    checked={draft.member_types.some(
                                        (entry) => entry.slug === type.id,
                                    )}
                                    onChange={(event) =>
                                        change({
                                            member_types: event.target.checked
                                                ? [
                                                      ...draft.member_types,
                                                      { slug: type.id, label: '' },
                                                  ]
                                                : draft.member_types.filter(
                                                      (entry) => entry.slug !== type.id,
                                                  ),
                                        })
                                    }
                                />
                                {type.label}
                            </label>
                        ))}
                    </div>
                    <div className="mt-4 space-y-2">
                        {draft.member_types.map((entry, index) => (
                            <div key={entry.slug} className="flex flex-wrap gap-2">
                                <TextField
                                    aria-label={sprintf(
                                        __('Shortcut label: %1$s', 'iarf-network'),
                                        entry.slug,
                                    )}
                                    placeholder={
                                        management.member_types.find(
                                            (type) => type.id === entry.slug,
                                        )?.label || entry.slug
                                    }
                                    maxLength={200}
                                    value={entry.label}
                                    onChange={(event) =>
                                        change({
                                            member_types: draft.member_types.map((value) =>
                                                value.slug === entry.slug
                                                    ? { ...value, label: event.target.value }
                                                    : value,
                                            ),
                                        })
                                    }
                                />
                                <Button
                                    size="sm"
                                    aria-label={sprintf(
                                        __('Move shortcut %1$s up', 'iarf-network'),
                                        entry.slug,
                                    )}
                                    disabled={index === 0}
                                    onClick={() =>
                                        change({
                                            member_types: move(draft.member_types, index, -1),
                                        })
                                    }
                                >
                                    {__('Up', 'iarf-network')}
                                </Button>
                                <Button
                                    size="sm"
                                    aria-label={sprintf(
                                        __('Move shortcut %1$s down', 'iarf-network'),
                                        entry.slug,
                                    )}
                                    disabled={index === draft.member_types.length - 1}
                                    onClick={() =>
                                        change({ member_types: move(draft.member_types, index, 1) })
                                    }
                                >
                                    {__('Down', 'iarf-network')}
                                </Button>
                            </div>
                        ))}
                    </div>
                </section>
                <section className="grid gap-4 rounded-xl border border-gray-200 bg-white p-4 sm:grid-cols-2">
                    <label className="space-y-1 text-sm font-medium">
                        {__('Default sorting', 'iarf-network')}
                        <select
                            className={control}
                            aria-label={__('Default sorting', 'iarf-network')}
                            value={draft.defaults.sort}
                            onChange={(event) =>
                                change({
                                    defaults: {
                                        ...draft.defaults,
                                        sort: event.target
                                            .value as DirectoryComposition['defaults']['sort'],
                                    },
                                })
                            }
                        >
                            <option value="active">{__('Recently Active', 'iarf-network')}</option>
                            <option value="newest">{__('Newest Members', 'iarf-network')}</option>
                            <option value="alphabetical">
                                {__('Alphabetical', 'iarf-network')}
                            </option>
                        </select>
                    </label>
                    <label className="space-y-1 text-sm font-medium">
                        {__('Default view', 'iarf-network')}
                        <select
                            className={control}
                            aria-label={__('Default view', 'iarf-network')}
                            value={draft.defaults.view}
                            onChange={(event) =>
                                change({
                                    defaults: {
                                        ...draft.defaults,
                                        view: event.target
                                            .value as DirectoryComposition['defaults']['view'],
                                    },
                                })
                            }
                        >
                            <option value="grid">{__('Grid', 'iarf-network')}</option>
                            <option value="list">{__('List', 'iarf-network')}</option>
                        </select>
                    </label>
                </section>
                <DirectoryValueRulesEditor
                    rules={draft.value_rules}
                    fields={eligibleFields}
                    onChange={(value_rules) => change({ value_rules })}
                />
                <div className="flex flex-wrap gap-2">
                    <Button onClick={() => void perform(false)} disabled={busy}>
                        {__('Preview changes', 'iarf-network')}
                    </Button>
                    <Button
                        variant="primary"
                        onClick={() => void perform(true)}
                        disabled={busy || !preview?.compatible}
                    >
                        {busy
                            ? __('Working…', 'iarf-network')
                            : __('Save directory', 'iarf-network')}
                    </Button>
                    <Button
                        variant="ghost"
                        onClick={() => {
                            setDraft(structuredClone(state.composition));
                            setPreview(null);
                            setError('');
                            commandKeyRef.current = null;
                        }}
                    >
                        {__('Discard changes', 'iarf-network')}
                    </Button>
                </div>
            </fieldset>
            {preview && (
                <section
                    aria-label={__('Directory preview', 'iarf-network')}
                    className="space-y-3 rounded-xl border border-gray-200 p-4"
                >
                    <Heading as="h3" size="card">
                        {__('Directory preview', 'iarf-network')}
                    </Heading>
                    {!preview.compatible ? (
                        <div role="alert">
                            <ul className="list-disc space-y-1 pl-5">
                                {Object.keys(preview.errors).map((key) => (
                                    <li key={key}>{describeDirectoryProblem(key, management)}</li>
                                ))}
                            </ul>
                        </div>
                    ) : (
                        <>
                            <p className="text-sm text-gray-600">
                                {__(
                                    'Synthetic example using the fields available to a signed-in member. Real values still follow each member’s privacy settings.',
                                    'iarf-network',
                                )}
                            </p>
                            {preview.schema && (
                                <DirectoryMemberCards
                                    preview
                                    members={[
                                        {
                                            id: 0,
                                            name: 'Example member',
                                            slug: 'example',
                                            member_types_display: [],
                                            directory_badges: [],
                                            directory_details: preview.schema.details.map(
                                                (detail) => ({
                                                    ...detail,
                                                    value:
                                                        preview.schema?.filters.find(
                                                            (field) =>
                                                                field.field_key ===
                                                                detail.field_key,
                                                        )?.options[0]?.label ||
                                                        __('Example value', 'iarf-network'),
                                                }),
                                            ),
                                            directory_summary: draft.summary_field
                                                ? __('Example profile summary', 'iarf-network')
                                                : '',
                                        },
                                    ]}
                                    view={draft.defaults.view}
                                    root="/network"
                                    viewerId={0}
                                    administrator={false}
                                />
                            )}
                        </>
                    )}
                </section>
            )}
        </div>
    );
}

export default function DirectorySettings(props: Props) {
    const state = useQuery({
        queryKey: settingsKey,
        queryFn: ({ signal }) => getDirectorySettings(signal),
        staleTime: Infinity,
        refetchOnWindowFocus: false,
        retry: false,
    });
    if (state.isPending)
        return <p role="status">{__('Loading directory settings…', 'iarf-network')}</p>;
    if (state.isError)
        return (
            <div role="alert" className="space-y-3">
                <p>
                    {getApiErrorMessage(
                        state.error,
                        __('Directory settings could not be loaded.', 'iarf-network'),
                    )}
                </p>
                <Button onClick={() => void state.refetch()}>
                    {__('Reload directory settings', 'iarf-network')}
                </Button>
            </div>
        );
    return (
        <div className="space-y-4">
            <Button size="sm" onClick={() => void state.refetch()}>
                {__('Reload directory settings', 'iarf-network')}
            </Button>
            <DirectoryEditor {...props} state={state.data} />
        </div>
    );
}
