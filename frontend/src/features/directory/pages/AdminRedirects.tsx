import React, { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    auditNetworkRedirects,
    createNetworkRedirect,
    deleteNetworkRedirect,
    getNetworkRedirects,
    updateNetworkRedirect,
    type NetworkRedirect,
} from '@/api';
import { confirmDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import Icon from '@/shared/components/Icon';
import { HeaderRow } from '@/shared/components/ui';
import { __, sprintf, _n } from '@/shared/i18n/wordpress';

type RedirectDraft = {
    source_path: string;
    target_path: string;
    is_permanent: boolean;
};

const emptyDraft: RedirectDraft = {
    source_path: '',
    target_path: '',
    is_permanent: false,
};

export default function AdminRedirects() {
    const queryClient = useQueryClient();
    const [search, setSearch] = useState('');
    const [draft, setDraft] = useState<RedirectDraft>(emptyDraft);
    const [editing, setEditing] = useState<NetworkRedirect | null>(null);
    const [auditOpen, setAuditOpen] = useState(false);
    const [searchApplied, setSearchApplied] = useState('');
    const redirectsQuery = useQuery({
        queryKey: ['admin-redirects', searchApplied],
        queryFn: () => getNetworkRedirects(searchApplied),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const auditQuery = useQuery({
        queryKey: ['admin-redirects-audit'],
        queryFn: auditNetworkRedirects,
        enabled: auditOpen,
        staleTime: 0,
    });
    const invalidate = () => queryClient.invalidateQueries({ queryKey: ['admin-redirects'] });

    const createMutation = useMutation({
        mutationFn: createNetworkRedirect,
        onSuccess: () => {
            setDraft(emptyDraft);
            invalidate();
            toast.success(__('Redirect created.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('The redirect could not be created.', 'iarf-network')),
            ),
    });
    const updateMutation = useMutation({
        mutationFn: ({
            id,
            data,
        }: {
            id: number;
            data: { target_path: string; is_permanent: boolean; is_enabled: boolean };
        }) => updateNetworkRedirect(id, data),
        onSuccess: () => {
            setEditing(null);
            invalidate();
            toast.success(__('Redirect updated.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('The redirect could not be updated.', 'iarf-network')),
            ),
    });
    const deleteMutation = useMutation({
        mutationFn: deleteNetworkRedirect,
        onSuccess: () => {
            invalidate();
            toast.success(__('Redirect deleted.', 'iarf-network'));
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('The redirect could not be deleted.', 'iarf-network')),
            ),
    });

    const redirects = useMemo(() => redirectsQuery.data || [], [redirectsQuery.data]);
    const submitCreate = (event: React.FormEvent) => {
        event.preventDefault();
        if (!draft.source_path.trim() || !draft.target_path.trim() || createMutation.isPending)
            return;
        createMutation.mutate({
            ...draft,
            source_path: draft.source_path.trim(),
            target_path: draft.target_path.trim(),
        });
    };

    return (
        <main className="mx-auto max-w-6xl px-4 py-6 sm:py-8">
            <header className="mb-6">
                <h1 className="text-2xl font-bold text-primary sm:text-3xl">
                    {__('Redirects', 'iarf-network')}
                </h1>
                <p className="mt-2 max-w-3xl text-sm text-gray-600">
                    {__(
                        'Repair exact Network paths without sending visitors to another site. Automatic custom-page aliases are intentionally read-only: change the page address to manage their destination.',
                        'iarf-network',
                    )}
                </p>
            </header>

            <section
                className="mb-6 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6"
                aria-labelledby="new-redirect-title"
            >
                <HeaderRow
                    id="new-redirect-title"
                    role="heading"
                    aria-level={2}
                    size="sm"
                    titleClassName="text-lg font-bold text-gray-900"
                >
                    {__('Add manual redirect', 'iarf-network')}
                </HeaderRow>
                <form
                    className="mt-4 grid gap-4 lg:grid-cols-[1fr_1fr_auto] lg:items-end"
                    onSubmit={submitCreate}
                >
                    <label className="block text-sm font-bold text-gray-700">
                        {__('Source path', 'iarf-network')}
                        <input
                            value={draft.source_path}
                            onChange={(event) =>
                                setDraft({ ...draft, source_path: event.target.value })
                            }
                            required
                            placeholder={__('/network/old-address/', 'iarf-network')}
                            className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm"
                        />
                    </label>
                    <label className="block text-sm font-bold text-gray-700">
                        {__('Target path', 'iarf-network')}
                        <input
                            value={draft.target_path}
                            onChange={(event) =>
                                setDraft({ ...draft, target_path: event.target.value })
                            }
                            required
                            placeholder={__('/network/new-address/', 'iarf-network')}
                            className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm"
                        />
                    </label>
                    <div className="flex flex-wrap items-center gap-3 lg:justify-end">
                        <label className="flex min-h-10 items-center gap-2 text-sm text-gray-700">
                            <input
                                type="checkbox"
                                checked={draft.is_permanent}
                                onChange={(event) =>
                                    setDraft({ ...draft, is_permanent: event.target.checked })
                                }
                            />
                            {__('Permanent (301)', 'iarf-network')}
                        </label>
                        <button
                            type="submit"
                            disabled={createMutation.isPending}
                            className="min-h-10 rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                        >
                            {createMutation.isPending
                                ? __('Adding…', 'iarf-network')
                                : __('Add redirect', 'iarf-network')}
                        </button>
                    </div>
                </form>
                <p className="mt-3 text-xs text-gray-500">
                    {__(
                        'Paths only—no domain, protocol, query string, or fragment. Native group tabs and current custom-page addresses are protected.',
                        'iarf-network',
                    )}
                </p>
            </section>

            <section
                className="rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6"
                aria-labelledby="redirect-list-title"
            >
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <HeaderRow
                            id="redirect-list-title"
                            role="heading"
                            aria-level={2}
                            size="sm"
                            titleClassName="text-lg font-bold text-gray-900"
                        >
                            {__('Redirect registry', 'iarf-network')}
                        </HeaderRow>
                        <p className="text-sm text-gray-500">
                            {__('Exact source paths only.', 'iarf-network')}
                        </p>
                    </div>
                    <form
                        className="flex w-full gap-2 sm:w-auto"
                        onSubmit={(event) => {
                            event.preventDefault();
                            setSearchApplied(search.trim());
                        }}
                    >
                        <label className="sr-only" htmlFor="redirect-search">
                            {__('Search redirects', 'iarf-network')}
                        </label>
                        <input
                            id="redirect-search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={__('Search paths', 'iarf-network')}
                            className="min-h-10 min-w-0 flex-1 rounded-lg border border-gray-300 px-3 text-sm sm:w-72"
                        />
                        <button
                            type="submit"
                            className="min-h-10 rounded-lg border border-gray-300 px-3 text-sm font-bold text-primary"
                        >
                            {__('Search', 'iarf-network')}
                        </button>
                    </form>
                </div>

                {redirectsQuery.isLoading ? (
                    <p className="py-8 text-center text-sm text-gray-500" role="status">
                        {__('Loading redirects…', 'iarf-network')}
                    </p>
                ) : redirectsQuery.isError ? (
                    <p className="mt-5 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                        {getApiErrorMessage(
                            redirectsQuery.error,
                            __('Redirects are not available yet.', 'iarf-network'),
                        )}
                    </p>
                ) : (
                    <ul
                        className="mt-5 divide-y divide-gray-200"
                        aria-label={__('Redirects', 'iarf-network')}
                    >
                        {redirects.length === 0 ? (
                            <li className="py-7 text-center text-sm text-gray-500">
                                {__('No redirects match this search.', 'iarf-network')}
                            </li>
                        ) : (
                            redirects.map((redirect) => (
                                <li key={redirect.id} className="py-4">
                                    {editing?.id === redirect.id ? (
                                        <RedirectEditForm
                                            redirect={editing}
                                            pending={updateMutation.isPending}
                                            onCancel={() => setEditing(null)}
                                            onSubmit={(next) =>
                                                updateMutation.mutate({
                                                    id: redirect.id,
                                                    data: next,
                                                })
                                            }
                                        />
                                    ) : (
                                        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                                            <div className="min-w-0">
                                                <p className="break-all font-mono text-sm font-semibold text-gray-900">
                                                    {redirect.source_path}
                                                </p>
                                                <p className="mt-1 break-all font-mono text-sm text-gray-600">
                                                    → {redirect.target_path}
                                                </p>
                                                <div className="mt-2 flex flex-wrap gap-2 text-xs">
                                                    <span className="rounded-full bg-gray-100 px-2 py-1 font-semibold text-gray-700">
                                                        {redirect.origin_label}
                                                    </span>
                                                    <span
                                                        className={`rounded-full px-2 py-1 font-semibold ${redirect.is_enabled ? 'bg-green-50 text-green-800' : 'bg-gray-100 text-gray-600'}`}
                                                    >
                                                        {redirect.is_enabled
                                                            ? __('Enabled', 'iarf-network')
                                                            : __('Disabled', 'iarf-network')}
                                                    </span>
                                                    <span className="rounded-full bg-blue-50 px-2 py-1 font-semibold text-blue-800">
                                                        {redirect.is_permanent
                                                            ? __('301 when public', 'iarf-network')
                                                            : '302'}
                                                    </span>
                                                </div>
                                            </div>
                                            {redirect.is_editable ? (
                                                <div className="flex shrink-0 gap-2">
                                                    <button
                                                        type="button"
                                                        onClick={() => setEditing(redirect)}
                                                        className="min-h-10 rounded-lg border border-gray-300 px-3 text-sm font-bold text-primary"
                                                    >
                                                        {__('Edit', 'iarf-network')}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={deleteMutation.isPending}
                                                        onClick={async () => {
                                                            if (
                                                                await confirmDialog({
                                                                    title: __(
                                                                        'Delete redirect?',
                                                                        'iarf-network',
                                                                    ),
                                                                    message: sprintf(
                                                                        __(
                                                                            '%1$s will stop redirecting immediately.',
                                                                            'iarf-network',
                                                                        ),
                                                                        redirect.source_path,
                                                                    ),
                                                                    confirmLabel: __(
                                                                        'Delete redirect',
                                                                        'iarf-network',
                                                                    ),
                                                                    tone: 'danger',
                                                                })
                                                            )
                                                                deleteMutation.mutate(redirect.id);
                                                        }}
                                                        className="min-h-10 rounded-lg border border-red-200 px-3 text-sm font-bold text-red-700 disabled:opacity-50"
                                                    >
                                                        {__('Delete', 'iarf-network')}
                                                    </button>
                                                </div>
                                            ) : (
                                                <p className="text-xs font-semibold text-gray-500">
                                                    {__(
                                                        'Managed by the linked group page',
                                                        'iarf-network',
                                                    )}
                                                </p>
                                            )}
                                        </div>
                                    )}
                                </li>
                            ))
                        )}
                    </ul>
                )}
            </section>

            <section
                className="mt-6 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6"
                aria-labelledby="redirect-audit-title"
            >
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <HeaderRow
                            id="redirect-audit-title"
                            role="heading"
                            aria-level={2}
                            size="sm"
                            titleClassName="text-lg font-bold text-gray-900"
                        >
                            {__('Stale-link audit', 'iarf-network')}
                        </HeaderRow>
                        <p className="text-sm text-gray-500">
                            {__(
                                'Find post and group-activity content that still links to a registered alias. This report never edits content.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                    <button
                        type="button"
                        disabled={auditQuery.isFetching}
                        onClick={() => {
                            // Once the audit is open, pressing the button scans again.
                            if (auditOpen) void auditQuery.refetch();
                            else setAuditOpen(true);
                        }}
                        className="min-h-10 rounded-lg border border-gray-300 px-4 text-sm font-bold text-primary"
                    >
                        <Icon name="search" className="mr-2" />
                        {__('Run audit', 'iarf-network')}
                    </button>
                </div>
                {auditOpen &&
                    (auditQuery.isFetching ? (
                        <p className="mt-4 text-sm text-gray-500" role="status">
                            {__('Scanning post content…', 'iarf-network')}
                        </p>
                    ) : auditQuery.isError ? (
                        <p className="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                            {getApiErrorMessage(
                                auditQuery.error,
                                __('The stale-link audit could not run.', 'iarf-network'),
                            )}
                        </p>
                    ) : (
                        <div className="mt-4">
                            <p className="text-sm font-semibold text-gray-800">
                                {sprintf(
                                    _n(
                                        '%d stale link found.',
                                        '%d stale links found.',
                                        auditQuery.data?.count || 0,
                                        'iarf-network',
                                    ),
                                    auditQuery.data?.count || 0,
                                )}
                            </p>
                            <ul className="mt-3 space-y-2 text-sm">
                                {(auditQuery.data?.matches || []).map((match) => (
                                    <li
                                        key={`${match.content_type}:${match.content_id}:${match.source_path}`}
                                        className="rounded-lg bg-gray-50 p-3"
                                    >
                                        <span className="font-semibold">
                                            {match.content_type === 'bp_activity'
                                                ? __('Group activity', 'iarf-network')
                                                : __('Post', 'iarf-network')}{' '}
                                            #{match.content_id}:{' '}
                                            {match.content_label ||
                                                __('(untitled)', 'iarf-network')}
                                        </span>
                                        <br />
                                        <span className="text-xs text-gray-500">
                                            {match.content_status}
                                            {match.group_id
                                                ? sprintf(
                                                      __(' · group #%1$s', 'iarf-network'),
                                                      match.group_id,
                                                  )
                                                : ''}
                                        </span>
                                        <br />
                                        <code className="break-all text-xs">
                                            {match.source_path} → {match.target_path}
                                        </code>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ))}
            </section>
        </main>
    );
}

function RedirectEditForm({
    redirect,
    pending,
    onCancel,
    onSubmit,
}: {
    redirect: NetworkRedirect;
    pending: boolean;
    onCancel: () => void;
    onSubmit: (value: { target_path: string; is_permanent: boolean; is_enabled: boolean }) => void;
}) {
    const [targetPath, setTargetPath] = useState(redirect.target_path);
    const [permanent, setPermanent] = useState(redirect.is_permanent);
    const [enabled, setEnabled] = useState(redirect.is_enabled);
    return (
        <form
            className="grid gap-3 lg:grid-cols-[1fr_auto] lg:items-end"
            onSubmit={(event) => {
                event.preventDefault();
                onSubmit({ target_path: targetPath, is_permanent: permanent, is_enabled: enabled });
            }}
        >
            <div>
                <p className="break-all font-mono text-sm text-gray-600">{redirect.source_path}</p>
                <label className="mt-2 block text-sm font-bold text-gray-700">
                    {__('Target path', 'iarf-network')}
                    <input
                        value={targetPath}
                        onChange={(event) => setTargetPath(event.target.value)}
                        required
                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm"
                    />
                </label>
                <div className="mt-3 flex flex-wrap gap-4 text-sm text-gray-700">
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={enabled}
                            onChange={(event) => setEnabled(event.target.checked)}
                        />
                        {__('Enabled', 'iarf-network')}
                    </label>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={permanent}
                            onChange={(event) => setPermanent(event.target.checked)}
                        />
                        {__('Permanent (301)', 'iarf-network')}
                    </label>
                </div>
            </div>
            <div className="flex gap-2">
                <button
                    type="button"
                    disabled={pending}
                    onClick={onCancel}
                    className="min-h-10 rounded-lg border border-gray-300 px-3 text-sm font-bold text-gray-700"
                >
                    {__('Cancel', 'iarf-network')}
                </button>
                <button
                    type="submit"
                    disabled={pending || !targetPath.trim()}
                    className="min-h-10 rounded-lg bg-primary px-3 text-sm font-bold text-white disabled:opacity-50"
                >
                    {pending ? __('Saving…', 'iarf-network') : __('Save', 'iarf-network')}
                </button>
            </div>
        </form>
    );
}
