import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateLmsSettings } from '@/api';
import type {
    LmsSettings,
    LmsSettingsUpdate,
    PartnerLearningCatalogue,
    PartnerLearningStatus,
} from '@/api';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import { interpolate } from '@/shared/i18n/interpolate';
import { getApiErrorMessage } from '@/shared/utils/errors';
import SiteLink from '@/shared/components/SiteLink';

interface PartnerLearningSettingsPanelProps {
    lmsSettings?: LmsSettings;
    partnerLearning?: PartnerLearningCatalogue;
}

const statusPresentation = (): Record<
    PartnerLearningStatus,
    { label: string; message: string; tone: string }
> => ({
    not_loaded: {
        label: __('Not inspected', 'iarf-network'),
        message: __('Open the Settings panel to validate the Library collection.', 'iarf-network'),
        tone: 'border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-sunken)] text-[var(--iarf-appearance-text)]',
    },
    disabled: {
        label: __('Off', 'iarf-network'),
        message: __(
            'Partner content stays untouched in the Library and is not shown in the E-Learning catalogue.',
            'iarf-network',
        ),
        tone: 'border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-sunken)] text-[var(--iarf-appearance-text)]',
    },
    unconfigured: {
        label: __('Collection needed', 'iarf-network'),
        message: __(
            'Choose a public Library collection whose direct child collections represent learning providers.',
            'iarf-network',
        ),
        tone: 'border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-warning-surface)] text-[var(--iarf-appearance-warning)]',
    },
    library_unavailable: {
        label: __('Library unavailable', 'iarf-network'),
        message: __(
            'The Library or the configured collection structure could not be verified. The public catalogue remains unaffected while the integration is unavailable.',
            'iarf-network',
        ),
        tone: 'border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-danger-surface)] text-[var(--iarf-appearance-danger)]',
    },
    collection_missing: {
        label: __('Collection not found', 'iarf-network'),
        message: __(
            'The configured collection no longer exists or cannot be reached through the public Library API.',
            'iarf-network',
        ),
        tone: 'border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-danger-surface)] text-[var(--iarf-appearance-danger)]',
    },
    collection_not_public: {
        label: __('Collection is not public', 'iarf-network'),
        message: __(
            'Publish the root collection in the Library before Partner Learning can appear to learners.',
            'iarf-network',
        ),
        tone: 'border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-warning-surface)] text-[var(--iarf-appearance-warning)]',
    },
    collection_invalid: {
        label: __('Collection structure needs attention', 'iarf-network'),
        message: __(
            'Set the root collection display mode to Subcollections in the Library. Its direct children represent learning providers.',
            'iarf-network',
        ),
        tone: 'border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-warning-surface)] text-[var(--iarf-appearance-warning)]',
    },
    ready: {
        label: __('Ready', 'iarf-network'),
        message: __(
            'The public Library collection is valid and its eligible partner courses can be shown safely.',
            'iarf-network',
        ),
        tone: 'border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-success-surface)] text-[var(--iarf-appearance-success)]',
    },
});

export default function PartnerLearningSettingsPanel({
    lmsSettings,
    partnerLearning,
}: PartnerLearningSettingsPanelProps) {
    const queryClient = useQueryClient();
    const configuredId = lmsSettings?.partner_learning_collection_id || null;
    const [collectionIdDraft, setCollectionIdDraft] = useState<string | null>(null);
    const collectionId = collectionIdDraft ?? (configuredId ? String(configuredId) : '');
    const status = lmsSettings?.partner_learning_status || 'disabled';
    const presentation = statusPresentation()[status];
    const collectionUrl =
        lmsSettings?.partner_learning_collection_url || partnerLearning?.root?.permalink;
    const libraryUrl = collectionUrl || window.IARF_Settings?.library_page_url || '';

    const mutation = useMutation({
        mutationFn: (payload: LmsSettingsUpdate) => updateLmsSettings(payload),
        onSuccess: async () => {
            await Promise.all([
                queryClient.invalidateQueries({ queryKey: ['lms-settings'] }),
                queryClient.invalidateQueries({ queryKey: ['partner-learning'] }),
            ]);
            setCollectionIdDraft(null);
            toast.success(__('Partner Learning settings updated.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Could not update Partner Learning.', 'iarf-network')),
            ),
    });

    const saveCollection = () => {
        const rawId = collectionId.trim();
        const normalizedId = /^\d+$/.test(rawId) ? Number(rawId) : 0;
        if (!Number.isSafeInteger(normalizedId) || normalizedId < 1) {
            toast.error(__('Enter a valid public Library collection ID.', 'iarf-network'));
            return;
        }
        mutation.mutate({
            partner_learning_collection_id: normalizedId,
            ...(normalizedId !== configuredId ? { partner_learning_enabled: false } : {}),
        });
    };

    const clearCollection = async () => {
        if (
            !(await confirmDialog({
                title: __('Clear Partner Learning configuration?', 'iarf-network'),
                message: __(
                    'This turns the catalogue section off and forgets the configured root ID. Library collections and items will not be changed.',
                    'iarf-network',
                ),
                confirmLabel: __('Clear configuration', 'iarf-network'),
                cancelLabel: __('Keep it', 'iarf-network'),
                tone: 'danger',
            }))
        )
            return;
        setCollectionIdDraft('');
        mutation.mutate({
            partner_learning_enabled: false,
            partner_learning_collection_id: null,
        });
    };

    const toggleEnabled = (enabled: boolean) => {
        if (enabled && !configuredId) {
            toast.error(
                __(
                    'Configure a Library collection before enabling Partner Learning.',
                    'iarf-network',
                ),
            );
            return;
        }
        if (enabled && !lmsSettings?.partner_learning_ready) {
            toast.error(
                __(
                    'Resolve the collection validation warning before enabling Partner Learning.',
                    'iarf-network',
                ),
            );
            return;
        }
        mutation.mutate(
            enabled
                ? { partner_learning_enabled: true, partner_learning_collection_id: configuredId }
                : { partner_learning_enabled: false },
        );
    };

    return (
        <section
            className="overflow-hidden rounded-2xl border border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-surface)] shadow-sm"
            aria-labelledby="partner-learning-settings-heading"
        >
            <div className="border-b border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-sunken)] px-5 py-5 sm:px-7">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div className="max-w-2xl">
                        <div className="mb-2 flex items-center gap-2 text-xs font-bold uppercase tracking-[0.14em] text-[var(--iarf-appearance-link)]">
                            <Icon name="handshake" />{' '}
                            {__('External learning catalogue', 'iarf-network')}
                        </div>
                        <Heading
                            as="h2"
                            size="section"
                            weight="bold"
                            id="partner-learning-settings-heading"
                            className="partner-learning-settings-title text-xl text-[var(--iarf-appearance-text)]"
                        >
                            {__('Partner Learning', 'iarf-network')}
                        </Heading>
                        <p className="mt-1 text-sm leading-6 text-[var(--iarf-appearance-muted)]">
                            {sprintf(
                                /* translators: %s: short name of the organisation. */
                                __(
                                    'Surface selected Library recommendations alongside %s courses without importing them into LMS delivery, enrolment, or progress.',
                                    'iarf-network',
                                ),
                                networkShortName(),
                            )}
                        </p>
                    </div>
                    <span
                        className={`inline-flex w-fit items-center gap-2 rounded-full border px-3 py-1.5 text-xs font-bold ${presentation.tone}`}
                    >
                        <span
                            className={`h-2 w-2 rounded-full ${status === 'ready' ? 'bg-[var(--iarf-appearance-success)]' : status === 'disabled' ? 'bg-[var(--iarf-appearance-muted)]' : 'bg-current'}`}
                        />
                        {presentation.label}
                    </span>
                </div>
            </div>

            <div className="grid gap-0 lg:grid-cols-[minmax(0,1.35fr)_minmax(18rem,0.65fr)]">
                <div className="space-y-6 p-5 sm:p-7">
                    <div
                        className={`rounded-xl border p-4 text-sm leading-6 ${presentation.tone}`}
                        role={status === 'ready' || status === 'disabled' ? 'status' : 'alert'}
                    >
                        <strong className="block">{presentation.label}</strong>
                        {presentation.message}
                        {status === 'ready' && !lmsSettings?.partner_learning_enabled && (
                            <p className="mt-2 font-medium">
                                {__(
                                    'Validated while switched off. Nothing is shown in the E-Learning catalogue until you enable it.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                        {status === 'ready' && !lmsSettings?.partner_learning_item_count && (
                            <p className="mt-2">
                                {__(
                                    'No eligible courses were found. Add public Course recommendations with explicit Public access and one ready primary URL resource to a provider collection.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                        {status === 'ready' && (
                            <div className="mt-3 flex flex-wrap gap-2 text-xs font-bold">
                                <span className="rounded-full bg-[var(--iarf-appearance-surface)] px-2.5 py-1">
                                    {sprintf(
                                        /* translators: %d: the number of learning providers. */
                                        _n(
                                            '%d provider',
                                            '%d providers',
                                            lmsSettings?.partner_learning_provider_count || 0,
                                            'iarf-network',
                                        ),
                                        lmsSettings?.partner_learning_provider_count || 0,
                                    )}
                                </span>
                                <span className="rounded-full bg-[var(--iarf-appearance-surface)] px-2.5 py-1">
                                    {sprintf(
                                        /* translators: %d: the number of recommended learning items. */
                                        _n(
                                            '%d learning item',
                                            '%d learning items',
                                            lmsSettings?.partner_learning_item_count || 0,
                                            'iarf-network',
                                        ),
                                        lmsSettings?.partner_learning_item_count || 0,
                                    )}
                                </span>
                            </div>
                        )}
                    </div>

                    <div>
                        <label
                            htmlFor="partner-learning-collection-id"
                            className="block text-sm font-bold text-[var(--iarf-appearance-text)]"
                        >
                            {__('Root Library collection ID', 'iarf-network')}
                        </label>
                        <p
                            id="partner-learning-collection-help"
                            className="mt-1 text-xs leading-5 text-[var(--iarf-appearance-muted)]"
                        >
                            {interpolate(
                                __(
                                    'Use a public collection in <strong>Subcollections</strong> display mode. Each direct child becomes a provider. Changing the root switches this section off until you enable it again.',
                                    'iarf-network',
                                ),
                                { strong: <strong /> },
                            )}
                        </p>
                        <div className="mt-3 flex flex-col gap-2 sm:flex-row">
                            <input
                                id="partner-learning-collection-id"
                                type="number"
                                min="1"
                                inputMode="numeric"
                                value={collectionId}
                                onChange={(event) => setCollectionIdDraft(event.target.value)}
                                aria-describedby="partner-learning-collection-help"
                                placeholder={__('e.g. 142', 'iarf-network')}
                                className="min-w-0 flex-1 rounded-lg border border-[var(--iarf-appearance-control-border)] bg-[var(--iarf-appearance-surface)] px-3 py-2.5 text-sm text-[var(--iarf-appearance-text)] shadow-sm focus:border-[var(--iarf-appearance-focus)] focus:outline-none focus:ring-2 focus:ring-[var(--iarf-appearance-focus)]"
                            />
                            <button
                                type="button"
                                onClick={saveCollection}
                                disabled={mutation.isPending || collectionId.trim() === ''}
                                className="rounded-lg bg-[var(--iarf-appearance-action)] px-4 py-2.5 text-sm font-bold text-[var(--iarf-appearance-on-action)] shadow-sm hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {mutation.isPending
                                    ? __('Saving…', 'iarf-network')
                                    : configuredId
                                      ? __('Save collection', 'iarf-network')
                                      : __('Use collection', 'iarf-network')}
                            </button>
                        </div>
                        {configuredId && (
                            <button
                                type="button"
                                onClick={clearCollection}
                                disabled={mutation.isPending}
                                className="mt-2 text-xs font-bold text-[var(--iarf-appearance-danger)] hover:underline disabled:opacity-50"
                            >
                                {__('Clear configuration', 'iarf-network')}
                            </button>
                        )}
                    </div>

                    <div className="flex flex-col gap-3 rounded-xl border border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-sunken)] p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <div className="text-sm font-bold text-[var(--iarf-appearance-text)]">
                                {__('Show in the public E-Learning catalogue', 'iarf-network')}
                            </div>
                            <p className="mt-1 text-xs leading-5 text-[var(--iarf-appearance-muted)]">
                                {__(
                                    'Turning this off never changes or unpublishes Library content.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                        <label className="inline-flex cursor-pointer items-center gap-3 self-start sm:self-center">
                            <span className="text-sm font-bold text-[var(--iarf-appearance-text)]">
                                {lmsSettings?.partner_learning_enabled
                                    ? __('Enabled', 'iarf-network')
                                    : __('Disabled', 'iarf-network')}
                            </span>
                            <input
                                type="checkbox"
                                className="peer sr-only"
                                checked={Boolean(lmsSettings?.partner_learning_enabled)}
                                disabled={mutation.isPending}
                                onChange={(event) => toggleEnabled(event.target.checked)}
                            />
                            <span className="partner-learning-enable-track relative h-7 w-12 rounded-full bg-[var(--iarf-appearance-control-border)] shadow-inner transition peer-focus-visible:ring-2 peer-focus-visible:ring-primary peer-focus-visible:ring-offset-2 ring-offset-[var(--iarf-appearance-surface)] peer-checked:bg-[var(--iarf-appearance-action)] after:absolute after:left-1 after:top-1 after:h-5 after:w-5 after:rounded-full after:bg-[var(--iarf-appearance-on-action)] after:shadow after:transition peer-checked:after:translate-x-5" />
                        </label>
                    </div>
                </div>

                <aside className="border-t border-[var(--iarf-appearance-border)] bg-[var(--iarf-appearance-sunken)] p-5 sm:p-7 lg:border-l lg:border-t-0">
                    <Heading
                        as="h3"
                        size="card"
                        weight="bold"
                        className="text-sm text-[var(--iarf-appearance-text)]"
                    >
                        {__('Set up the collection', 'iarf-network')}
                    </Heading>
                    <ol className="mt-4 space-y-4 text-sm text-[var(--iarf-appearance-muted)]">
                        <li className="flex gap-3">
                            <span className="flex h-6 w-6 flex-none items-center justify-center rounded-full bg-[var(--iarf-appearance-surface)] text-xs font-bold text-[var(--iarf-appearance-link)] shadow-sm">
                                1
                            </span>
                            <span>
                                {interpolate(
                                    __(
                                        'Create or choose the public <strong>Partner Learning</strong> collection in the Library.',
                                        'iarf-network',
                                    ),
                                    { strong: <strong /> },
                                )}
                            </span>
                        </li>
                        <li className="flex gap-3">
                            <span className="flex h-6 w-6 flex-none items-center justify-center rounded-full bg-[var(--iarf-appearance-surface)] text-xs font-bold text-[var(--iarf-appearance-link)] shadow-sm">
                                2
                            </span>
                            <span>
                                {__(
                                    'Add one direct child collection per provider. Its Course recommendations need public visibility, explicit Public access, and one ready primary URL resource.',
                                    'iarf-network',
                                )}
                            </span>
                        </li>
                        <li className="flex gap-3">
                            <span className="flex h-6 w-6 flex-none items-center justify-center rounded-full bg-[var(--iarf-appearance-surface)] text-xs font-bold text-[var(--iarf-appearance-link)] shadow-sm">
                                3
                            </span>
                            <span>
                                {__(
                                    'Save the root ID, check validation and the Library handoff while switched off, then enable the catalogue when ready.',
                                    'iarf-network',
                                )}
                            </span>
                        </li>
                    </ol>
                    <SiteLink
                        href={libraryUrl}
                        className="mt-6 inline-flex items-center gap-2 rounded-lg border border-[var(--iarf-appearance-control-border)] bg-[var(--iarf-appearance-surface)] px-4 py-2.5 text-sm font-bold text-[var(--iarf-appearance-link)] shadow-sm hover:bg-[var(--iarf-appearance-selection)]"
                    >
                        {collectionUrl
                            ? __('Manage Partner Learning', 'iarf-network')
                            : __('Open the Library', 'iarf-network')}{' '}
                        <Icon name="arrow-right" />
                    </SiteLink>
                    <p className="mt-4 text-xs leading-5 text-[var(--iarf-appearance-muted)]">
                        {__(
                            'Library content remains editable through the Library UI and its own MCP tools.',
                            'iarf-network',
                        )}
                    </p>
                </aside>
            </div>
        </section>
    );
}
