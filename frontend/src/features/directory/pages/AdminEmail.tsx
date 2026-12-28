import { toast } from '@/shared/feedback';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import axios from 'axios';
import { useEffect, useState } from 'react';
import {
    getAdminEmailSettings,
    sendAdminEmailTest,
    updateAdminEmailSettings,
    type AdminEmailResponse,
    type AdminEmailSettings,
} from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { emailSettingsSourceFingerprint, useAdminEmailDraft } from './useAdminEmailDraft';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';

const streamLabels = (): Record<string, string> => ({
    account: __('Account', 'iarf-network'),
    security: __('Security', 'iarf-network'),
    conversation: __('Conversation', 'iarf-network'),
    activity: __('Activity', 'iarf-network'),
    reminder: __('Reminder', 'iarf-network'),
    scheduling_poll: __('Scheduling poll', 'iarf-network'),
    library_share: __('Library sharing', 'iarf-network'),
    coursework: __('Coursework', 'iarf-network'),
    digest: __('Digest', 'iarf-network'),
    calendar_subscription: __('Calendar subscription', 'iarf-network'),
    newsletter: __('Newsletter', 'iarf-network'),
    operational_roster: __('Operational roster', 'iarf-network'),
});

const identityLabels = (): Record<string, string> => ({
    account: __('Account', 'iarf-network'),
    notifications: __('Notifications', 'iarf-network'),
    updates: __('Updates', 'iarf-network'),
    newsletter: __('Newsletter', 'iarf-network'),
});

/** The constants in the server's configuration that fix a value, by the reason the server gives. */
const lockConstants: Record<string, string> = {
    protected_settings: 'IARF_EMAIL_SETTINGS_OVERRIDE',
    protected_brand: 'IARF_EMAIL_BRAND_OVERRIDE',
    protected_default_from: 'IARF_EMAIL_DEFAULT_FROM_ADDRESS',
    protected_default_reply: 'IARF_EMAIL_DEFAULT_REPLY_TO',
    protected_identity: 'IARF_EMAIL_IDENTITY_OVERRIDES',
};

function LockedMark() {
    const meaning = "Set in the server's configuration";
    return (
        <span className="mx-1 inline-block text-gray-500" title={meaning}>
            <Icon name="lock" className="text-xs" />
            <span className="sr-only">{meaning}</span>
        </span>
    );
}

const mandatoryStreams = new Set(['account', 'security', 'operational_roster']);

/** The settings the server refused, each with the server's message, keyed by the setting's path. */
const refusedSettings = (error: unknown): Record<string, string> => {
    if (!axios.isAxiosError<{ data?: { fields?: unknown } }>(error)) return {};
    const fields = error.response?.data?.data?.fields;
    return fields && typeof fields === 'object' && !Array.isArray(fields)
        ? (fields as Record<string, string>)
        : {};
};

const inputId = (path: string) => `email-${path.replace(/[^a-z0-9]+/gi, '-')}`;

/** A refused setting's message, beside its control, which is marked as invalid. */
function RefusedNote({
    path,
    refused,
    className = 'mt-1 text-sm text-red-700',
}: {
    path: string;
    refused: Record<string, string>;
    className?: string;
}) {
    const message = refused[path];
    return message ? (
        <p id={`${inputId(path)}-refused`} className={className}>
            {message}
        </p>
    ) : null;
}

/** Links a control to the message the server gave for its setting. */
const refusedAttributes = (path: string, refused: Record<string, string>) =>
    refused[path]
        ? {
              id: inputId(path),
              'aria-invalid': true,
              'aria-describedby': `${inputId(path)}-refused`,
          }
        : { id: inputId(path) };

export default function AdminEmail() {
    const query = useQuery({
        queryKey: ['admin-email-settings'],
        queryFn: getAdminEmailSettings,
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    if (query.isLoading || !query.data)
        return (
            <div className="max-w-4xl mx-auto py-8">
                {query.isError
                    ? sprintf(
                          __('Unable to load email settings: %s', 'iarf-network'),
                          getApiErrorMessage(query.error, __('Unknown error', 'iarf-network')),
                      )
                    : __('Loading email settings...', 'iarf-network')}
            </div>
        );
    return <AdminEmailEditor response={query.data} />;
}

function AdminEmailEditor({ response }: { response: AdminEmailResponse }) {
    const queryClient = useQueryClient();
    const editor = useAdminEmailDraft(response.settings);
    const draft = editor.values;
    const setDraft = editor.update;
    const [testStream, setTestStream] = useState('account');
    const save = useMutation({
        mutationFn: ({
            settings,
        }: {
            settings: AdminEmailSettings;
            source: AdminEmailSettings;
        }) => {
            if (editor.stale)
                throw new Error(
                    __(
                        'Email settings changed. Load the latest settings before saving.',
                        'iarf-network',
                    ),
                );
            const { locks: _locks, revision, ...payload } = settings;
            return updateAdminEmailSettings({
                ...payload,
                ...(revision ? { expected_revision: revision } : {}),
            });
        },
        onSuccess: async (saved, command) => {
            const key = ['admin-email-settings'];
            const cached = queryClient.getQueryData<AdminEmailResponse>(key);
            // Preserve a newer cache snapshot observed while this command was
            // pending until the authoritative refetch.
            if (
                !cached ||
                emailSettingsSourceFingerprint(cached.settings) ===
                    emailSettingsSourceFingerprint(command.source)
            )
                queryClient.setQueryData(key, saved);
            editor.acknowledge(saved.settings);
            await queryClient.invalidateQueries({ queryKey: ['admin-email-settings'] });
            toast.success(__('Email settings saved', 'iarf-network'));
        },
        onError: async (error) => {
            toast.error(
                `Failed to save email settings: ${getApiErrorMessage(error, __('Unknown error', 'iarf-network'))}`,
            );
            if (getApiErrorStatus(error) === 409)
                await queryClient.invalidateQueries({ queryKey: ['admin-email-settings'] });
        },
    });
    const test = useMutation({
        mutationFn: () => sendAdminEmailTest(testStream),
        onSuccess: async (response) => {
            await queryClient.invalidateQueries({ queryKey: ['admin-email-settings'] });
            toast.success(response.message);
        },
        onError: (error) =>
            toast.error(
                `Test send failed: ${getApiErrorMessage(error, __('The transport rejected the test', 'iarf-network'))}`,
            ),
    });

    const locks = response.settings.locks || {};
    const refused = refusedSettings(save.error);
    useEffect(() => {
        // The first setting the server refused takes the focus, so that its message is read out.
        const [first] = Object.keys(refusedSettings(save.error));
        if (first) document.getElementById(inputId(first))?.focus();
    }, [save.error]);
    const isLocked = (path: string) => Object.prototype.hasOwnProperty.call(locks, path);
    const lockSources = [...new Set(Object.values(locks))].map(
        (reason) => lockConstants[reason] || reason,
    );
    const updateBrand = (key: keyof AdminEmailSettings['brand'], value: string) =>
        setDraft({ ...draft, brand: { ...draft.brand, [key]: value } });
    const updateIdentity = (identity: string, key: string, value: string) =>
        setDraft({
            ...draft,
            identities: {
                ...draft.identities,
                [identity]: { ...draft.identities[identity], [key]: value },
            },
        });
    const updateStream = (
        stream: string,
        identity: AdminEmailSettings['streams'][string]['identity'],
    ) =>
        setDraft({
            ...draft,
            streams: { ...draft.streams, [stream]: { ...draft.streams[stream], identity } },
        });
    const updateStreamEnabled = (stream: string, enabled: boolean) =>
        setDraft({
            ...draft,
            streams: { ...draft.streams, [stream]: { ...draft.streams[stream], enabled } },
        });

    return (
        <div className="max-w-5xl mx-auto py-8 space-y-8">
            <div>
                <Heading as="h1" size="page" weight="bold" className="text-primary">
                    {__('Email configuration', 'iarf-network')}
                </Heading>
                <p className="text-sm text-gray-600 mt-2">
                    {__(
                        'Configure visible sender identities and delivery policy. Provider credentials stay in protected host configuration; WP Mail SMTP is optional.',
                        'iarf-network',
                    )}
                </p>
            </div>

            <p role="status" className="text-sm text-gray-600">
                {editor.dirty
                    ? __('Unsaved email settings', 'iarf-network')
                    : __('Email settings are up to date', 'iarf-network')}
            </p>
            {lockSources.length > 0 && (
                <p className="rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700">
                    {interpolate(
                        /* translators: <lock/> is the padlock mark, <sources/> is the list of settings that fix a value. */
                        __(
                            'Values marked with <lock/> are set in the server’s configuration and can only be changed there, in <sources/>.',
                            'iarf-network',
                        ),
                        { lock: <LockedMark />, sources: <>{lockSources.join(', ')}</> },
                    )}
                </p>
            )}
            {editor.stale && (
                <div
                    role="alert"
                    className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <p>
                        {__(
                            'Your unsaved settings are preserved. The saved configuration changed while you were editing; load it before saving.',
                            'iarf-network',
                        )}
                    </p>
                    <button
                        type="button"
                        disabled={save.isPending}
                        onClick={editor.reloadLatest}
                        className="mt-3 rounded-lg border border-amber-300 bg-white px-3 py-2 font-bold disabled:opacity-50"
                    >
                        {__('Discard edits and load latest settings', 'iarf-network')}
                    </button>
                </div>
            )}

            <section className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm">
                <Heading as="h2" size="subsection" weight="bold" className="text-gray-800 mb-4">
                    {__('Organisation and preference centre', 'iarf-network')}
                </Heading>
                <div className="grid md:grid-cols-2 gap-4">
                    {(
                        [
                            'organisation_name',
                            'legal_name',
                            'support_email',
                            'logo_url',
                            'preference_center_url',
                        ] as const
                    ).map((key) => {
                        const labels = {
                            organisation_name: __('Organisation name', 'iarf-network'),
                            legal_name: __('Legal name', 'iarf-network'),
                            support_email: __('Support email', 'iarf-network'),
                            logo_url: __('Logo URL', 'iarf-network'),
                            preference_center_url: 'Preference-centre URL',
                        };
                        const path = `brand.${key}`;
                        return (
                            <div key={key}>
                                <label className="block text-sm font-semibold text-gray-700">
                                    {labels[key]}
                                    {isLocked(path) && <LockedMark />}
                                    <input
                                        {...refusedAttributes(path, refused)}
                                        value={draft.brand[key]}
                                        disabled={save.isPending || isLocked(path)}
                                        onChange={(event) => updateBrand(key, event.target.value)}
                                        className="mt-1 w-full p-2 border border-gray-300 rounded font-normal disabled:bg-gray-100"
                                    />
                                </label>
                                <RefusedNote path={path} refused={refused} />
                            </div>
                        );
                    })}
                    <label className="block text-sm font-semibold text-gray-700 md:col-span-2">
                        {__('Postal address', 'iarf-network')}
                        {isLocked('brand.postal_address') && <LockedMark />}
                        <textarea
                            {...refusedAttributes('brand.postal_address', refused)}
                            value={draft.brand.postal_address}
                            disabled={save.isPending || isLocked('brand.postal_address')}
                            onChange={(event) => updateBrand('postal_address', event.target.value)}
                            className="mt-1 w-full p-2 border border-gray-300 rounded font-normal disabled:bg-gray-100"
                            rows={3}
                        />
                    </label>
                    <RefusedNote
                        path="brand.postal_address"
                        refused={refused}
                        className="text-sm text-red-700 md:col-span-2"
                    />
                </div>
            </section>

            <section className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm">
                <Heading as="h2" size="subsection" weight="bold" className="text-gray-800 mb-2">
                    {__('Sender identities', 'iarf-network')}
                </Heading>
                <p className="text-sm text-gray-600 mb-4">
                    {__(
                        'Keep From domains aligned with SPF, DKIM, and DMARC. Fixed Reply-To values do not replace capability reply addresses on conversation mail.',
                        'iarf-network',
                    )}
                </p>
                <div className="grid lg:grid-cols-2 gap-5">
                    {Object.entries(identityLabels()).map(([identity, label]) => {
                        const values = draft.identities[identity];
                        return (
                            <div
                                key={identity}
                                className="rounded-lg border border-gray-200 bg-gray-50 p-4 space-y-3"
                            >
                                <Heading
                                    as="h3"
                                    size="body"
                                    weight="bold"
                                    className="text-gray-800"
                                >
                                    {label}
                                </Heading>
                                {(
                                    [
                                        'from_name',
                                        'from_address',
                                        'fixed_reply_to',
                                        'list_id',
                                    ] as const
                                ).map((key) => {
                                    const fieldLabels = {
                                        from_name: __('From name', 'iarf-network'),
                                        from_address: __('From address', 'iarf-network'),
                                        fixed_reply_to: 'Fixed Reply-To',
                                        list_id: 'List-ID (domain-style)',
                                    };
                                    const path = `identities.${identity}.${key}`;
                                    return (
                                        <div key={key}>
                                            <label className="block text-xs font-bold text-gray-600">
                                                {fieldLabels[key]}
                                                {isLocked(path) && <LockedMark />}
                                                <input
                                                    {...refusedAttributes(path, refused)}
                                                    value={values?.[key] || ''}
                                                    disabled={save.isPending || isLocked(path)}
                                                    onChange={(event) =>
                                                        updateIdentity(
                                                            identity,
                                                            key,
                                                            event.target.value,
                                                        )
                                                    }
                                                    className="mt-1 w-full p-2 border border-gray-300 rounded text-sm font-normal disabled:bg-gray-100"
                                                />
                                            </label>
                                            <RefusedNote path={path} refused={refused} />
                                        </div>
                                    );
                                })}
                            </div>
                        );
                    })}
                </div>
            </section>

            <section className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm">
                <Heading as="h2" size="subsection" weight="bold" className="text-gray-800 mb-2">
                    {__('Stream identity mapping', 'iarf-network')}
                </Heading>
                <p className="text-sm text-gray-600 mb-4">
                    {__(
                        'Streams are application policy. They use the built-in WordPress mail boundary, which may be backed by WP Mail SMTP or another provider plugin.',
                        'iarf-network',
                    )}
                </p>
                <div className="grid md:grid-cols-2 gap-3">
                    {Object.entries(draft.streams).map(([stream, values]) => {
                        const identityPath = `streams.${stream}.identity`;
                        const enabledPath = `streams.${stream}.enabled`;
                        const mandatory = mandatoryStreams.has(stream);
                        return (
                            <div key={stream}>
                                <div className="flex items-center justify-between gap-3 border border-gray-200 rounded p-3 text-sm">
                                    <span>{streamLabels()[stream] || stream}</span>
                                    <div className="flex items-center gap-3">
                                        {mandatory ? (
                                            <span
                                                className="text-xs font-semibold text-gray-600"
                                                title={__(
                                                    'This application stream is always enabled',
                                                    'iarf-network',
                                                )}
                                            >
                                                {__('Mandatory · always enabled', 'iarf-network')}
                                            </span>
                                        ) : (
                                            <label className="flex items-center gap-1 text-xs text-gray-600">
                                                <input
                                                    {...refusedAttributes(enabledPath, refused)}
                                                    type="checkbox"
                                                    checked={values.enabled}
                                                    disabled={
                                                        save.isPending || isLocked(enabledPath)
                                                    }
                                                    onChange={(event) =>
                                                        updateStreamEnabled(
                                                            stream,
                                                            event.target.checked,
                                                        )
                                                    }
                                                />
                                                {__('Enabled', 'iarf-network')}
                                                {isLocked(enabledPath) && <LockedMark />}
                                            </label>
                                        )}
                                        <select
                                            {...refusedAttributes(identityPath, refused)}
                                            aria-label={sprintf(
                                                __('%s identity', 'iarf-network'),
                                                streamLabels()[stream] || stream,
                                            )}
                                            value={values.identity}
                                            disabled={save.isPending || isLocked(identityPath)}
                                            onChange={(event) =>
                                                updateStream(
                                                    stream,
                                                    event.target
                                                        .value as AdminEmailSettings['streams'][string]['identity'],
                                                )
                                            }
                                            className="p-2 border border-gray-300 rounded disabled:bg-gray-100"
                                        >
                                            <option value="account">
                                                {__('Account', 'iarf-network')}
                                            </option>
                                            <option value="notifications">
                                                {__('Notifications', 'iarf-network')}
                                            </option>
                                            <option value="updates">
                                                {__('Updates', 'iarf-network')}
                                            </option>
                                            <option value="newsletter">
                                                {__('Newsletter', 'iarf-network')}
                                            </option>
                                        </select>
                                        {isLocked(identityPath) && <LockedMark />}
                                    </div>
                                </div>
                                <RefusedNote path={enabledPath} refused={refused} />
                                <RefusedNote path={identityPath} refused={refused} />
                            </div>
                        );
                    })}
                </div>
                {save.error ? (
                    <p
                        role="alert"
                        className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-800"
                    >
                        {getApiErrorMessage(
                            save.error,
                            __(
                                'The settings were rejected. Check the highlighted values and try again.',
                                'iarf-network',
                            ),
                        )}
                    </p>
                ) : null}
                <div className="flex justify-end mt-5">
                    <button
                        type="button"
                        disabled={save.isPending || test.isPending || editor.stale}
                        onClick={() => save.mutate({ settings: draft, source: response.settings })}
                        className="bg-primary text-white px-6 py-2.5 rounded-lg font-bold disabled:opacity-50"
                    >
                        {save.isPending
                            ? __('Saving...', 'iarf-network')
                            : __('Save email settings', 'iarf-network')}
                    </button>
                </div>
            </section>

            <section className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm">
                <Heading as="h2" size="subsection" weight="bold" className="text-gray-800 mb-4">
                    {__('Diagnostics', 'iarf-network')}
                </Heading>
                <div className="grid md:grid-cols-2 gap-3 text-sm">
                    <div className="flex justify-between">
                        <span>{__('Overall health', 'iarf-network')}</span>
                        <strong
                            className={
                                response.diagnostics.healthy ? 'text-green-700' : 'text-amber-700'
                            }
                        >
                            {response.diagnostics.healthy
                                ? __('Healthy', 'iarf-network')
                                : __('Needs attention', 'iarf-network')}
                        </strong>
                    </div>
                    <div className="flex justify-between">
                        <span>{__('wp_mail available', 'iarf-network')}</span>
                        <strong>
                            {response.diagnostics.transport.wp_mail_available
                                ? __('Yes', 'iarf-network')
                                : __('No', 'iarf-network')}
                        </strong>
                    </div>
                    <div className="flex justify-between">
                        <span>{__('WP Mail SMTP detected', 'iarf-network')}</span>
                        <strong>
                            {response.diagnostics.transport.wp_mail_smtp_detected
                                ? __('Yes', 'iarf-network')
                                : __('No (optional)', 'iarf-network')}
                        </strong>
                    </div>
                    <div className="flex justify-between">
                        <span>{__('Suppression schema', 'iarf-network')}</span>
                        <strong>
                            {response.diagnostics.schema.suppression_ready
                                ? __('Ready', 'iarf-network')
                                : __('Not ready', 'iarf-network')}
                        </strong>
                    </div>
                    <div className="flex justify-between">
                        <span>{__('Post-by-reply issuance', 'iarf-network')}</span>
                        <strong>
                            {response.diagnostics.reply.issuance_configured
                                ? __('Configured', 'iarf-network')
                                : __('Needs deployment config', 'iarf-network')}
                        </strong>
                    </div>
                    <div className="flex justify-between">
                        <span>{__('Unsubscribe gate', 'iarf-network')}</span>
                        <strong>
                            {response.diagnostics.schema.unsubscribe_enabled
                                ? __('Enabled', 'iarf-network')
                                : __('Disabled', 'iarf-network')}
                        </strong>
                    </div>
                </div>
                {response.diagnostics.critical_errors?.length ? (
                    <div className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-900">
                        <strong>{__('Required fixes', 'iarf-network')}</strong>
                        <ul className="list-disc list-inside mt-1">
                            {response.diagnostics.critical_errors.map((warning) => (
                                <li key={warning}>{warning}</li>
                            ))}
                        </ul>
                    </div>
                ) : null}
                {response.diagnostics.alignment_warnings.length ? (
                    <div className="mt-4 rounded border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                        <strong>{__('Alignment warnings', 'iarf-network')}</strong>
                        <ul className="list-disc list-inside mt-1">
                            {response.diagnostics.alignment_warnings.map((warning) => (
                                <li key={warning}>{warning}</li>
                            ))}
                        </ul>
                    </div>
                ) : null}
                {response.diagnostics.reply.warnings?.length ? (
                    <div className="mt-4 rounded border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                        <strong>{__('Reply-by-email readiness', 'iarf-network')}</strong>
                        <ul className="list-disc list-inside mt-1">
                            {response.diagnostics.reply.warnings.map((warning) => (
                                <li key={warning}>{warning}</li>
                            ))}
                        </ul>
                    </div>
                ) : null}
                {response.diagnostics.last_test ? (
                    <p className="mt-4 text-sm text-gray-700">
                        {interpolate(
                            /* translators: <status/> is the result of the last test, <result/> its code, <stream/> the mail stream and <when/> the time it ran. */
                            __(
                                'Last test: <status/> (<result/>) on <stream/> at <when/>',
                                'iarf-network',
                            ),
                            {
                                status: <strong>{response.diagnostics.last_test.status}</strong>,
                                result: <>{response.diagnostics.last_test.code}</>,
                                stream: <>{response.diagnostics.last_test.stream}</>,
                                when: <>{response.diagnostics.last_test.at}</>,
                            },
                        )}
                    </p>
                ) : null}
            </section>

            <section className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm">
                <Heading as="h2" size="subsection" weight="bold" className="text-gray-800 mb-2">
                    {__('Test transport', 'iarf-network')}
                </Heading>
                <p className="text-sm text-gray-600 mb-4">
                    {__(
                        'Tests use saved settings and are sent only to your current administrator account email. Choose an application stream to verify its configured identity. “Accepted” means the configured transport accepted the message, not that it reached the inbox.',
                        'iarf-network',
                    )}
                </p>
                <div className="flex flex-col sm:flex-row gap-3">
                    <select
                        disabled={test.isPending || save.isPending}
                        value={testStream}
                        onChange={(event) => setTestStream(event.target.value)}
                        className="p-2 border border-gray-300 rounded"
                    >
                        {Object.entries(streamLabels()).map(([stream, label]) => (
                            <option key={stream} value={stream}>
                                {label}
                            </option>
                        ))}
                    </select>
                    <button
                        type="button"
                        disabled={test.isPending || save.isPending}
                        onClick={() => test.mutate()}
                        className="bg-gray-800 text-white px-5 py-2.5 rounded-lg font-bold disabled:opacity-50"
                    >
                        {test.isPending
                            ? __('Submitting...', 'iarf-network')
                            : __('Send test message', 'iarf-network')}
                    </button>
                </div>
            </section>
        </div>
    );
}
