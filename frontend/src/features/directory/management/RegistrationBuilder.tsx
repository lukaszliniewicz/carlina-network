import { useId, useRef, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import {
    getRegistrationAdminState,
    previewRegistrationForm,
    publishRegistrationForm,
    restoreRegistrationForm,
    saveRegistrationDraft,
    setRegistrationEnabled,
} from '@/api/profileManagement';
import { Button, Heading } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { confirmDialog } from '@/shared/feedback';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { ProfileManagementState } from '../fields/catalogue';
import type {
    CompiledField,
    FormComposition,
    CompositionItem,
    RegistrationAdminState,
} from '../fields/schema';
import FormOutline from './builder/FormOutline';
import FormItemSettings from './builder/FormItemSettings';
import {
    initialComposition,
    itemDefinition,
    newId,
    refusalItem,
} from './builder/registrationBuilderModel';
import RegistrationPreview from './RegistrationPreview';

/** Key-order-independent JSON, so two copies of the same form compare equal. */
const canonicalJson = (value: unknown): string =>
    JSON.stringify(value, (_key, entry: unknown) =>
        entry && typeof entry === 'object' && !Array.isArray(entry)
            ? Object.fromEntries(
                  Object.entries(entry as Record<string, unknown>).sort(([left], [right]) =>
                      left.localeCompare(right),
                  ),
              )
            : entry,
    );

// Follows the site's language rather than the browser's.
const historyDate = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});

export default function RegistrationBuilder({
    state,
    management,
    onStateChange,
    onBusyChange,
}: {
    state: RegistrationAdminState;
    management: ProfileManagementState;
    onStateChange: (state: RegistrationAdminState) => void;
    onBusyChange: (busy: boolean) => void;
}) {
    const fields = Object.values(management.catalogue.fields);
    const [base, setBase] = useState(state);
    const [draft, setDraft] = useState(() => initialComposition(state, fields));
    const [selectedId, setSelectedId] = useState(draft.sections[0]?.items[0]?.id || '');
    const [busy, setBusy] = useState(false);
    const busyRef = useRef(false);
    // A message belongs to the draft it was written for and disappears once the draft changes.
    const [notice, setNotice] = useState({ text: '', draft: '' });
    const [error, setError] = useState('');
    const [previewWidth, setPreviewWidth] = useState<'desktop' | 'mobile'>('desktop');
    const serialized = JSON.stringify(draft);
    const settledDraft = useDebouncedValue(serialized);
    const dirty = serialized !== JSON.stringify(base.draft);
    const message = notice.draft === serialized ? notice.text : '';
    const setMessage = (text: string, forDraft: FormComposition = draft) =>
        setNotice({ text, draft: JSON.stringify(forDraft) });
    const matchesPublished =
        !!base.draft &&
        !!base.active_composition &&
        canonicalJson(base.draft) === canonicalJson(base.active_composition);
    const publishBlocker = dirty
        ? __('Save the draft before publishing.', 'iarf-network')
        : !base.draft_compilation.ok
          ? __('The saved draft has problems to resolve first.', 'iarf-network')
          : matchesPublished
            ? __('The published form already matches the saved draft.', 'iarf-network')
            : '';
    useUnsavedWork(dirty);
    const publishHintId = useId();
    const openBlocker =
        !base.enabled && !base.active_compilation.ok
            ? __('Registration can open once a valid form is published.', 'iarf-network')
            : '';
    const remoteChanged =
        state.configuration_revision !== base.configuration_revision ||
        state.native_signature !== base.native_signature;
    // The saved form changed outside this copy: another administrator, or a profile field edited on
    // this page. A clean draft takes the saved form silently. Unsaved work stays and is checked
    // against the saved form, so the next save uses the revision it was checked against.
    if (remoteChanged && !busy) {
        setBase(state);
        if (dirty) {
            setMessage(
                __(
                    'The saved form changed while you were editing. Your draft has been kept. If you save it, it replaces the saved form as it is now.',
                    'iarf-network',
                ),
            );
        } else {
            const shown = initialComposition(state, fields);
            setDraft(shown);
            if (
                !shown.sections.some((section) =>
                    section.items.some((item) => item.id === selectedId),
                )
            )
                setSelectedId(shown.sections[0]?.items[0]?.id || '');
        }
    }
    const tokens = {
        configuration_revision: base.configuration_revision,
        native_signature: base.native_signature,
    };
    const preview = useQuery({
        queryKey: ['registration-form-preview', settledDraft, tokens],
        queryFn: ({ signal }) =>
            previewRegistrationForm(JSON.parse(settledDraft) as FormComposition, tokens, signal),
        enabled: !remoteChanged,
        // The last preview stays on screen while a new one is prepared; Save waits for it below.
        placeholderData: keepPreviousData,
        retry: false,
        gcTime: 30_000,
        staleTime: Infinity,
    });
    const compiling = serialized !== settledDraft || preview.isFetching;
    const selected = draft.sections
        .flatMap((section) => section.items)
        .find((item) => item.id === selectedId);
    // Choices come from the server's compiled preview when it has them: it resolves choice
    // sources and catalogue lists that the local model cannot see.
    const compiled = new Map(
        (preview.data?.schema?.sections ?? []).flatMap((section) =>
            section.items.map((item) => [item.id, item] as const),
        ),
    );
    const definitionOf = (item: CompositionItem): CompiledField | null => {
        const local = itemDefinition(item, management);
        const server = compiled.get(item.id);
        return local && server?.choices.length ? { ...local, choices: server.choices } : local;
    };
    const selectedDefinition = selected ? definitionOf(selected) : null;
    const definitions = draft.sections
        .flatMap((section) => section.items)
        .map(definitionOf)
        .filter((item): item is CompiledField => item !== null);
    const usedProfiles = new Set(
        draft.sections
            .flatMap((section) => section.items)
            .filter((item) => item.kind === 'profile')
            .map((item) => item.field_key),
    );
    const usedControls = new Set(
        draft.sections
            .flatMap((section) => section.items)
            .filter((item) => item.kind === 'control')
            .map((item) => item.control_key),
    );
    const usedConsents = new Set(
        draft.sections
            .flatMap((section) => section.items)
            .filter((item) => item.kind === 'consent')
            .map((item) => item.consent_key),
    );
    const itemCount = draft.sections.reduce((count, section) => count + section.items.length, 0);

    const updateItem = (id: string, update: (item: CompositionItem) => CompositionItem) =>
        setDraft((current) => ({
            ...current,
            schema_version: 2,
            sections: current.sections.map((section) => ({
                ...section,
                items: section.items.map((item) => (item.id === id ? update(item) : item)),
            })),
        }));
    /** Adopt the server state; returns the draft now shown, so messages can attach to it. */
    const acceptState = (next: RegistrationAdminState, preserveLocalDraft = false) => {
        const shown = preserveLocalDraft ? draft : initialComposition(next, fields);
        setBase(next);
        if (!preserveLocalDraft) setDraft(shown);
        onStateChange(next);
        return shown;
    };
    const changeBusy = (value: boolean) => {
        busyRef.current = value;
        setBusy(value);
        onBusyChange(value);
    };
    const command = async (
        run: () => Promise<{ state: RegistrationAdminState }>,
        success: string,
        preserveLocalDraft = false,
    ) => {
        if (busyRef.current || remoteChanged) return;
        changeBusy(true);
        setError('');
        setMessage('');
        try {
            const result = await run();
            setMessage(success, acceptState(result.state, preserveLocalDraft));
        } catch (failure) {
            setError(
                getApiErrorMessage(
                    failure,
                    __(
                        'This change could not be verified. Reload the saved configuration before trying again.',
                        'iarf-network',
                    ),
                ),
            );
        } finally {
            changeBusy(false);
        }
    };
    const addItem = (sectionId: string, value: string) => {
        const [kind, ...rest] = value.split(':');
        const key = rest.join(':');
        let item: CompositionItem;
        if (kind === 'profile')
            item = {
                id: newId('profile'),
                kind,
                field_key: key,
                required: !!management.catalogue.fields[key]?.native_required,
            };
        else if (kind === 'control')
            item = { id: newId('control'), kind, control_key: key, required: false };
        else if (kind === 'consent')
            item = { id: newId('consent'), kind, consent_key: key, required: false };
        else return;
        setDraft((current) => ({
            ...current,
            sections: current.sections.map((section) =>
                section.id === sectionId
                    ? { ...section, items: [...section.items, item] }
                    : section,
            ),
        }));
        setSelectedId(item.id);
    };
    const moveItem = (sectionId: string, index: number, direction: -1 | 1) =>
        setDraft((current) => ({
            ...current,
            sections: current.sections.map((section) => {
                if (section.id !== sectionId) return section;
                const items = [...section.items];
                const target = index + direction;
                if (target < 0 || target >= items.length) return section;
                [items[index], items[target]] = [items[target], items[index]];
                return { ...section, items };
            }),
        }));
    const reload = async () => {
        if (busyRef.current) return;
        if (
            dirty &&
            !(await confirmDialog({
                title: __('Reload the saved form?', 'iarf-network'),
                message: __('Unsaved layout changes will be discarded.', 'iarf-network'),
                confirmLabel: __('Reload saved form', 'iarf-network'),
            }))
        )
            return;
        changeBusy(true);
        setError('');
        try {
            setMessage(
                __('Saved configuration reloaded.', 'iarf-network'),
                acceptState(await getRegistrationAdminState()),
            );
        } catch (failure) {
            setError(getApiErrorMessage(failure, __('Could not reload the form.', 'iarf-network')));
        } finally {
            changeBusy(false);
        }
    };

    return (
        <div className="space-y-5">
            <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-4">
                <div>
                    <p className="font-semibold text-gray-900">
                        {base.enabled
                            ? __('Registration is open', 'iarf-network')
                            : __('Registration is closed', 'iarf-network')}
                    </p>
                    <p className="text-sm text-gray-600">
                        {base.active_revision
                            ? __('Visitors use the published form.', 'iarf-network')
                            : __(
                                  'Publish a form to make registration available.',
                                  'iarf-network',
                              )}{' '}
                        {dirty
                            ? __('Draft has unsaved changes.', 'iarf-network')
                            : __('Draft is saved.', 'iarf-network')}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button disabled={busy} onClick={reload}>
                        {__('Reload saved form', 'iarf-network')}
                    </Button>
                    <Button
                        disabled={
                            busy || remoteChanged || (!base.enabled && !base.active_compilation.ok)
                        }
                        onClick={() =>
                            command(
                                () => setRegistrationEnabled(!base.enabled, tokens),
                                base.enabled
                                    ? __('Registration closed.', 'iarf-network')
                                    : __('Registration opened.', 'iarf-network'),
                                true,
                            )
                        }
                    >
                        {base.enabled
                            ? __('Close registration', 'iarf-network')
                            : __('Open registration', 'iarf-network')}
                    </Button>
                    <Button
                        disabled={
                            busy ||
                            remoteChanged ||
                            !dirty ||
                            compiling ||
                            preview.isPlaceholderData ||
                            !preview.data?.ok
                        }
                        onClick={() =>
                            command(
                                () => saveRegistrationDraft(draft, tokens),
                                __('Draft saved.', 'iarf-network'),
                            )
                        }
                    >
                        {__('Save draft', 'iarf-network')}
                    </Button>
                    <Button
                        variant="primary"
                        disabled={busy || remoteChanged || !!publishBlocker}
                        aria-describedby={publishBlocker ? publishHintId : undefined}
                        onClick={async () => {
                            if (
                                await confirmDialog({
                                    title: __('Publish this registration form?', 'iarf-network'),
                                    message: __(
                                        'New visitors will use this saved draft. Existing accounts and their profile values are preserved.',
                                        'iarf-network',
                                    ),
                                    confirmLabel: __('Publish form', 'iarf-network'),
                                })
                            )
                                await command(
                                    () => publishRegistrationForm(tokens),
                                    __('Registration form published.', 'iarf-network'),
                                );
                        }}
                    >
                        {__('Publish', 'iarf-network')}
                    </Button>
                </div>
            </div>
            {(publishBlocker || openBlocker) && !remoteChanged && (
                <p id={publishHintId} className="-mt-2 text-right text-xs text-gray-600">
                    {[publishBlocker, openBlocker].filter(Boolean).join(' ')}
                </p>
            )}
            {error && (
                <p
                    role="alert"
                    className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800"
                >
                    {error}
                </p>
            )}
            {message && (
                <p role="status" className="rounded-xl bg-green-50 p-3 text-sm text-green-900">
                    {message}
                </p>
            )}
            <fieldset disabled={busy} className="grid min-w-0 items-start gap-5 xl:grid-cols-2">
                <div className="min-w-0 space-y-4">
                    <FormOutline
                        draft={draft}
                        setDraft={setDraft}
                        management={management}
                        fields={fields}
                        selectedId={selectedId}
                        setSelectedId={setSelectedId}
                        busy={busy}
                        usedProfiles={usedProfiles}
                        usedControls={usedControls}
                        usedConsents={usedConsents}
                        itemCount={itemCount}
                        moveItem={moveItem}
                        addItem={addItem}
                    />
                    {selected && (
                        <FormItemSettings
                            selected={selected}
                            selectedDefinition={selectedDefinition}
                            definitions={definitions}
                            management={management}
                            busy={busy}
                            updateItem={updateItem}
                            draft={draft}
                            setDraft={setDraft}
                            setSelectedId={setSelectedId}
                        />
                    )}
                </div>
                <div className="min-w-0 space-y-4 xl:sticky xl:top-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <Heading as="h2" size="card" className="m-0 text-gray-900">
                            {__('Draft preview', 'iarf-network')}
                        </Heading>
                        <div className="flex gap-2">
                            {(['desktop', 'mobile'] as const).map((width) => (
                                <Button
                                    key={width}
                                    size="sm"
                                    variant={previewWidth === width ? 'selected' : 'default'}
                                    aria-pressed={previewWidth === width}
                                    onClick={() => setPreviewWidth(width)}
                                >
                                    {width === 'desktop'
                                        ? __('Desktop', 'iarf-network')
                                        : __('Mobile', 'iarf-network')}
                                </Button>
                            ))}
                        </div>
                    </div>
                    {compiling && (
                        <p role="status" className="text-sm text-gray-600">
                            {__('Updating preview…', 'iarf-network')}
                        </p>
                    )}
                    {preview.error && (
                        <p role="alert" className="text-sm text-red-700">
                            {getApiErrorMessage(
                                preview.error,
                                __('Could not preview this form.', 'iarf-network'),
                            )}
                        </p>
                    )}
                    {preview.data && !preview.data.ok && (
                        <div
                            role="alert"
                            className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                        >
                            <p className="font-semibold">
                                {__('Resolve these fields before saving:', 'iarf-network')}
                            </p>
                            <ul className="mt-2 list-disc space-y-1 pl-5">
                                {Object.entries(preview.data.errors).map(([key, value]) => {
                                    const item = refusalItem(
                                        key,
                                        value,
                                        preview.data.codes,
                                        preview.data.params,
                                        definitions.find((field) => field.id === key)?.label,
                                    );
                                    return (
                                        <li key={key}>
                                            {item.label}: {item.text}
                                            {item.linksToField && (
                                                <>
                                                    {' '}
                                                    <Link
                                                        to="/admin/profiles"
                                                        className="font-semibold text-primary underline"
                                                    >
                                                        {__(
                                                            'Open the profile fields',
                                                            'iarf-network',
                                                        )}
                                                    </Link>
                                                </>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    )}
                    {preview.data?.schema && (
                        <div
                            className="mx-auto w-full max-w-full overflow-hidden rounded-xl border border-gray-200 shadow-sm"
                            style={{ maxWidth: previewWidth === 'mobile' ? 390 : undefined }}
                        >
                            {/* No key: test answers survive edits, so conditions can be tried as the form changes. */}
                            <RegistrationPreview
                                schema={{
                                    ...preview.data.schema,
                                    field_visibility: preview.data.field_visibility ?? undefined,
                                }}
                            />
                        </div>
                    )}
                    <section className="rounded-xl border border-gray-200 bg-white p-4">
                        <Heading as="h2" size="card" className="m-0 text-gray-900">
                            {__('Publication history', 'iarf-network')}
                        </Heading>
                        <p className="mt-1 text-sm text-gray-600">
                            {__(
                                'Restore a previous layout after checking it against current fields.',
                                'iarf-network',
                            )}
                        </p>
                        {!base.history.length ? (
                            <p className="mt-3 text-sm text-gray-500">
                                {__('No published forms yet.', 'iarf-network')}
                            </p>
                        ) : (
                            <ol className="mt-3 space-y-3">
                                {base.history.map((entry) => (
                                    <li
                                        key={entry.revision}
                                        className="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3"
                                    >
                                        <div>
                                            <p className="text-sm font-medium text-gray-800">
                                                {entry.published_at
                                                    ? historyDate.format(
                                                          new Date(entry.published_at),
                                                      )
                                                    : __('Unavailable publication', 'iarf-network')}
                                            </p>
                                            {(entry.published_by_name || entry.published_by) && (
                                                <p className="text-xs text-gray-600">
                                                    {__('By', 'iarf-network')}{' '}
                                                    {entry.published_by_name ||
                                                        sprintf(
                                                            __('user %s', 'iarf-network'),
                                                            entry.published_by,
                                                        )}
                                                </p>
                                            )}
                                            {entry.revision === base.active_revision && (
                                                <p className="text-xs font-medium text-green-800">
                                                    {__('Current published form', 'iarf-network')}
                                                </p>
                                            )}
                                        </div>
                                        <Button
                                            size="sm"
                                            disabled={
                                                busy ||
                                                remoteChanged ||
                                                entry.status !== 'available' ||
                                                entry.revision === base.active_revision
                                            }
                                            onClick={async () => {
                                                if (
                                                    await confirmDialog({
                                                        title: __(
                                                            'Restore this registration form?',
                                                            'iarf-network',
                                                        ),
                                                        message: dirty
                                                            ? __(
                                                                  'This replaces your unsaved draft and the published form. Existing profile values are preserved.',
                                                                  'iarf-network',
                                                              )
                                                            : __(
                                                                  'This replaces the draft and published layout. Existing profile values are preserved.',
                                                                  'iarf-network',
                                                              ),
                                                        confirmLabel: __(
                                                            'Restore form',
                                                            'iarf-network',
                                                        ),
                                                    })
                                                )
                                                    await command(
                                                        () =>
                                                            restoreRegistrationForm(
                                                                entry.revision,
                                                                tokens,
                                                            ),
                                                        __(
                                                            'Previous form restored.',
                                                            'iarf-network',
                                                        ),
                                                    );
                                            }}
                                        >
                                            {__('Restore', 'iarf-network')}
                                        </Button>
                                    </li>
                                ))}
                            </ol>
                        )}
                    </section>
                </div>
            </fieldset>
        </div>
    );
}
