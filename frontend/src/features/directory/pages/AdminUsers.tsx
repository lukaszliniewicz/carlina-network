import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router';
import { adminApproveUser, adminDeleteUser, adminRejectUser } from '@/api/admin';
import { adminGetUser, adminGetUsers, type AdminUser } from '@/api/adminMembers';
import Avatar from '@/shared/components/Avatar';
import { Button, Heading, TextField } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { hasProfileValue } from '../components/profileValue';
import { SuspendAccount, SuspensionNotice } from '../components/AccountSuspension';
import ReviewedFields from '../components/ReviewedFields';
import { __, sprintf } from '@/shared/i18n/wordpress';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';
type AccountAction = { id: number; action: 'approve' | 'reject' | 'delete' };

const avatarUrl = (user: AdminUser) =>
    typeof user.avatar === 'string'
        ? user.avatar
        : user.avatar?.thumb || user.avatar?.full || user.avatar_urls?.thumb;

const registeredDate = (value?: string) => {
    if (!value) return 'Unknown';
    // WordPress user_registered is UTC, without a timezone suffix.
    const date = new Date(value.replace(' ', 'T') + 'Z');
    return Number.isNaN(date.getTime())
        ? 'Unknown'
        : date.toLocaleDateString(undefined, { dateStyle: 'medium' });
};

function ApprovalStatus({ status }: { status: string }) {
    const pending = status === 'pending';
    return (
        <span
            className={`inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ${pending ? 'bg-amber-50 text-amber-800' : 'bg-gray-100 text-gray-600'}`}
        >
            {pending
                ? __('Awaiting approval', 'iarf-network')
                : status === 'approved'
                  ? __('Approved', 'iarf-network')
                  : status === 'suspended'
                    ? __('Suspended', 'iarf-network')
                    : status}
        </span>
    );
}

export default function AdminUsers() {
    const queryClient = useQueryClient();
    // The member directory links straight to one account.
    const [params] = useSearchParams();
    const linkedId = Number(params.get('account')) || null;
    const [activeTab, setActiveTab] = useState<'pending' | 'address_overdue' | 'suspended' | 'all'>(
        linkedId ? 'all' : 'pending',
    );
    const [search, setSearch] = useState('');
    const settledSearch = useDebouncedValue(search.trim());
    const [page, setPage] = useState(1);
    const [selectedId, setSelectedId] = useState<number | null>(linkedId);
    const [confirming, setConfirming] = useState(false);

    const accounts = useQuery({
        queryKey: ['admin-users', activeTab, settledSearch, page],
        queryFn: ({ signal }) =>
            adminGetUsers({ status: activeTab, search: settledSearch, page, per_page: 20 }, signal),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
    const users = accounts.data?.users || [];
    const selected =
        users.find((user) => user.id === selectedId) ||
        // Linked to, or no longer on this page of the list: it stays open until another one is chosen.
        (selectedId ? { id: selectedId, name: 'this account' } : users[0]);
    const detail = useQuery({
        queryKey: ['admin-user', selected?.id],
        queryFn: ({ signal }) => adminGetUser(selected!.id, signal),
        enabled: !!selected,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
    // On a phone the review lies below the list.
    const reviewRef = useRef<HTMLElement>(null);
    const showReview = () => {
        if (window.matchMedia('(max-width: 1023px)').matches)
            reviewRef.current?.scrollIntoView({ block: 'start' });
    };
    const reviewReady = Boolean(detail.data);
    useEffect(() => {
        if (linkedId && reviewReady) showReview();
    }, [linkedId, reviewReady]);

    const actionMutation = useMutation({
        mutationFn: ({ id, action }: AccountAction) =>
            action === 'approve'
                ? adminApproveUser(id)
                : action === 'reject'
                  ? adminRejectUser(id)
                  : adminDeleteUser(id),
        onSuccess: async (result, { id, action }) => {
            setSelectedId(null);
            if (users.length === 1 && page > 1) setPage(page - 1);
            await Promise.all([
                queryClient.invalidateQueries({ queryKey: ['admin-users'] }),
                queryClient.invalidateQueries({ queryKey: ['admin-user', id] }),
                queryClient.invalidateQueries({ queryKey: ['members'] }),
                queryClient.invalidateQueries({ queryKey: ['directory-facets'] }),
            ]);
            if (action === 'approve' && result.email_status === 'processing') {
                toast.info(
                    __(
                        'Account approved. Email submission is awaiting confirmation. Please check again later.',
                        'iarf-network',
                    ),
                );
            } else if (action === 'approve' && result.email_sent === false) {
                toast.warning(
                    __(
                        'Account approved, but the welcome email could not be sent. Open All accounts to retry it.',
                        'iarf-network',
                    ),
                );
            } else {
                toast.success(action === 'approve' ? 'Account approved.' : 'Account deleted.');
            }
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not update this account. Please try again.', 'iarf-network'),
                ),
            ),
    });
    const busy = confirming || actionMutation.isPending;
    const profile = detail.data;
    const groups = profile?.xprofile_groups || [];
    const fields = groups.flatMap((group) => group.fields);
    const filledFields = fields.filter(hasProfileValue).length;

    const approveAccount = async (target: { id: number; name: string; address_state?: string }) => {
        if (busy) return;
        if (target.address_state === 'unconfirmed') {
            // Approving by hand also proves the address, so the question says so.
            const confirmed = await confirmDialog({
                title: __('Approve without a confirmed address?', 'iarf-network'),
                message: sprintf(
                    __(
                        "%1$s's e-mail address has not been confirmed yet. Approving the account also confirms the address.",
                        'iarf-network',
                    ),
                    target.name,
                ),
                confirmLabel: __('Approve account', 'iarf-network'),
            });
            if (!confirmed) return;
        }
        actionMutation.mutate({ id: target.id, action: 'approve' });
    };

    const deleteAccount = async (action: 'reject' | 'delete') => {
        if (!profile || busy) return;
        const target = { id: profile.id, name: profile.name };
        setConfirming(true);
        try {
            const confirmed = await confirmDialog({
                title:
                    action === 'reject'
                        ? __('Reject and delete account?', 'iarf-network')
                        : __('Permanently delete account?', 'iarf-network'),
                message: sprintf(
                    __(
                        "%1$s's sign-in, profile, messages, friendships, notifications, the discussions they follow, course progress and answers, their posts and replies, and the files they sent that nothing else shows are permanently deleted, and this cannot be undone. Certificates stay valid without their name, and groups and public event pages stay.",
                        'iarf-network',
                    ),
                    target.name,
                ),
                confirmLabel:
                    action === 'reject'
                        ? __('Reject and delete', 'iarf-network')
                        : __('Delete permanently', 'iarf-network'),
                tone: 'danger',
            });
            if (confirmed) actionMutation.mutate({ id: target.id, action });
        } finally {
            setConfirming(false);
        }
    };

    return (
        <div className="mx-auto max-w-6xl space-y-6 py-6">
            <header>
                <Heading as="h1" size="page" className="text-primary">
                    {__('User management', 'iarf-network')}
                </Heading>
                <p className="mt-2 text-sm text-gray-600">
                    {__(
                        'Review account details and every saved profile field before making a decision.',
                        'iarf-network',
                    )}
                </p>
            </header>

            <div className="flex flex-wrap gap-2" aria-label={__('Account lists', 'iarf-network')}>
                {(['pending', 'address_overdue', 'suspended', 'all'] as const).map((tab) => (
                    <Button
                        key={tab}
                        variant={activeTab === tab ? 'selected' : 'default'}
                        aria-pressed={activeTab === tab}
                        disabled={busy}
                        onClick={() => {
                            setActiveTab(tab);
                            setSearch('');
                            setPage(1);
                            setSelectedId(null);
                        }}
                    >
                        {tab === 'pending'
                            ? __('Pending approvals', 'iarf-network')
                            : tab === 'address_overdue'
                              ? __('Address not confirmed for 14 days', 'iarf-network')
                              : tab === 'suspended'
                                ? __('Suspended', 'iarf-network')
                                : __('All accounts', 'iarf-network')}
                    </Button>
                ))}
            </div>

            <div className="grid items-start gap-5 lg:grid-cols-3">
                <section
                    className="min-w-0 rounded-xl border border-gray-200 bg-white shadow-sm"
                    aria-label={__('Account queue', 'iarf-network')}
                >
                    <div className="space-y-3 border-b border-gray-100 p-4">
                        <TextField
                            id="admin-account-search"
                            aria-label={__('Search accounts', 'iarf-network')}
                            icon="search"
                            placeholder={__('Name, email or username…', 'iarf-network')}
                            value={search}
                            maxLength={100}
                            disabled={busy}
                            onChange={(event) => {
                                setSearch(event.target.value);
                                setPage(1);
                                setSelectedId(null);
                            }}
                        />
                        <div className="text-xs text-gray-500" role="status">
                            {accounts.isFetching || search.trim() !== settledSearch
                                ? __('Loading accounts…', 'iarf-network')
                                : sprintf(
                                      /* translators: %1$s is the number of accounts, %2$s the phrase for the tab, followed by the sort order. */
                                      __('%1$s %2$s · newest first', 'iarf-network'),
                                      accounts.data?.total ?? 0,
                                      activeTab === 'pending'
                                          ? __('awaiting approval', 'iarf-network')
                                          : activeTab === 'address_overdue'
                                            ? __('with an address not confirmed', 'iarf-network')
                                            : activeTab === 'suspended'
                                              ? __('suspended', 'iarf-network')
                                              : __('accounts', 'iarf-network'),
                                  )}
                        </div>
                    </div>
                    {accounts.isError ? (
                        <div className="space-y-3 p-4" role="alert">
                            <p className="text-sm text-red-700">
                                {getApiErrorMessage(
                                    accounts.error,
                                    __('Could not load accounts.', 'iarf-network'),
                                )}
                            </p>
                            <Button size="sm" onClick={() => void accounts.refetch()}>
                                {__('Try again', 'iarf-network')}
                            </Button>
                        </div>
                    ) : accounts.isLoading ? (
                        <p className="p-5 text-sm text-gray-500">
                            {__('Loading account queue…', 'iarf-network')}
                        </p>
                    ) : users.length === 0 ? (
                        <p className="p-5 text-sm text-gray-500">
                            {settledSearch
                                ? __('No accounts match this search.', 'iarf-network')
                                : activeTab === 'pending'
                                  ? __('No accounts are waiting for approval.', 'iarf-network')
                                  : activeTab === 'address_overdue'
                                    ? __(
                                          'No account has an address that is still unconfirmed after 14 days.',
                                          'iarf-network',
                                      )
                                    : activeTab === 'suspended'
                                      ? __('No account is suspended.', 'iarf-network')
                                      : __('No accounts found.', 'iarf-network')}
                        </p>
                    ) : (
                        <ul className="m-0 max-h-96 list-none divide-y divide-gray-100 overflow-y-auto p-0 lg:max-h-[660px]">
                            {users.map((user) => (
                                <li key={user.id}>
                                    <button
                                        type="button"
                                        aria-pressed={selected?.id === user.id}
                                        disabled={busy}
                                        onClick={() => {
                                            setSelectedId(user.id);
                                            showReview();
                                        }}
                                        className={`flex w-full gap-3 border-l-4 p-4 text-left transition-colors focus-visible:outline-primary ${selected?.id === user.id ? 'border-primary bg-blue-50' : 'border-transparent hover:bg-gray-50'}`}
                                    >
                                        <Avatar
                                            url={avatarUrl(user)}
                                            userId={user.id}
                                            size="md"
                                            alt=""
                                        />
                                        <span className="min-w-0 space-y-1">
                                            <span className="block break-words text-sm font-semibold text-gray-900">
                                                {user.name}
                                            </span>
                                            <span className="block break-all text-xs text-gray-600">
                                                {user.email}
                                            </span>
                                            <span className="block text-xs text-gray-500">
                                                {sprintf(
                                                    __('Joined %1$s', 'iarf-network'),
                                                    registeredDate(user.registered),
                                                )}
                                            </span>
                                            {activeTab === 'all' && (
                                                <ApprovalStatus status={user.approval_status} />
                                            )}
                                            {user.address_state === 'unconfirmed' && (
                                                <span className="inline-flex rounded-full bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800">
                                                    {__(
                                                        'Address not confirmed yet',
                                                        'iarf-network',
                                                    )}
                                                </span>
                                            )}
                                        </span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                    {!!accounts.data && accounts.data.total_pages > 1 && (
                        <div className="flex items-center justify-between gap-2 border-t border-gray-100 p-3">
                            <Button
                                size="sm"
                                disabled={page <= 1 || busy || accounts.isFetching}
                                onClick={() => {
                                    setPage(page - 1);
                                    setSelectedId(null);
                                }}
                                aria-label={__('Previous page', 'iarf-network')}
                                icon="chevron-left"
                                iconOnly
                            />
                            <span className="text-xs text-gray-600">
                                {sprintf(
                                    /* translators: %1$s is the current page, %2$s is the total number of pages. */ __(
                                        'Page %1$s of %2$s',
                                        'iarf-network',
                                    ),
                                    page,
                                    accounts.data.total_pages,
                                )}
                            </span>
                            <Button
                                size="sm"
                                disabled={
                                    page >= accounts.data.total_pages || busy || accounts.isFetching
                                }
                                onClick={() => {
                                    setPage(page + 1);
                                    setSelectedId(null);
                                }}
                                aria-label={__('Next page', 'iarf-network')}
                                icon="chevron-right"
                                iconOnly
                            />
                        </div>
                    )}
                </section>

                <section
                    ref={reviewRef}
                    className="min-w-0 scroll-mt-24 rounded-xl border border-gray-200 bg-white shadow-sm lg:col-span-2"
                    aria-label={__('Account review', 'iarf-network')}
                    aria-busy={detail.isFetching}
                >
                    {!selected ? (
                        <p className="p-8 text-sm text-gray-500">
                            {__('Select an account to review its full profile.', 'iarf-network')}
                        </p>
                    ) : detail.isLoadingError ? (
                        <div className="space-y-3 p-6" role="alert">
                            <Heading size="subsection">
                                {__('Could not load this profile', 'iarf-network')}
                            </Heading>
                            <p className="text-sm text-gray-600">
                                {getApiErrorMessage(
                                    detail.error,
                                    __(
                                        'Please try again before approving this account.',
                                        'iarf-network',
                                    ),
                                )}
                            </p>
                            <Button onClick={() => void detail.refetch()}>
                                {__('Try again', 'iarf-network')}
                            </Button>
                        </div>
                    ) : !profile ? (
                        <p className="p-8 text-sm text-gray-500" role="status">
                            {sprintf(
                                __('Loading full profile for %1$s…', 'iarf-network'),
                                selected.name,
                            )}
                        </p>
                    ) : (
                        <>
                            <header className="space-y-5 border-b border-gray-100 p-5 sm:p-6">
                                <div className="flex items-start gap-4">
                                    <Avatar
                                        url={avatarUrl(profile)}
                                        userId={profile.id}
                                        size="xl"
                                        alt=""
                                    />
                                    <div className="min-w-0 space-y-2">
                                        <Heading size="section" className="break-words">
                                            {profile.name}
                                        </Heading>
                                        <ApprovalStatus status={profile.approval_status} />
                                        {profile.address_state === 'unconfirmed' && (
                                            <span className="inline-flex rounded-full bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800">
                                                {__('Address not confirmed yet', 'iarf-network')}
                                            </span>
                                        )}
                                    </div>
                                </div>
                                {/* The decision stands beside the name, above the profile it is about. */}
                                {profile.registration_incomplete && (
                                    <div
                                        role="alert"
                                        className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950"
                                    >
                                        <p className="font-semibold">
                                            {__(
                                                'Registration needs recovery review',
                                                'iarf-network',
                                            )}
                                        </p>
                                        <p className="mt-2">
                                            {__(
                                                'Signup was interrupted. Review the saved profile and complete account recovery before approval.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    </div>
                                )}
                                {profile.approval_status === 'approved' &&
                                    (profile.approval_email_status === 'failed' ||
                                        profile.approval_email_status === 'skipped' ||
                                        profile.approval_email_status === 'processing') && (
                                        <div
                                            role="alert"
                                            className="space-y-3 text-sm text-amber-950"
                                        >
                                            <p>
                                                {profile.approval_email_status === 'processing'
                                                    ? __(
                                                          'Welcome email submission is awaiting confirmation. An interrupted delivery can be retried after 15 minutes.',
                                                          'iarf-network',
                                                      )
                                                    : __(
                                                          'The account is active, but its welcome email has not been sent.',
                                                          'iarf-network',
                                                      )}
                                            </p>
                                            <Button
                                                disabled={busy || detail.isFetching}
                                                onClick={() =>
                                                    actionMutation.mutate({
                                                        id: profile.id,
                                                        action: 'approve',
                                                    })
                                                }
                                            >
                                                {__('Retry welcome email', 'iarf-network')}
                                            </Button>
                                        </div>
                                    )}
                                {profile.approval_status === 'pending' && (
                                    <p className="text-xs text-gray-600">
                                        {__(
                                            'Approval sends the standard welcome email. Rejection permanently deletes the account.',
                                            'iarf-network',
                                        )}
                                    </p>
                                )}
                                {profile.suspension && (
                                    <SuspensionNotice
                                        key={profile.id}
                                        profile={profile}
                                        suspension={profile.suspension}
                                        disabled={busy || detail.isFetching}
                                    />
                                )}
                                <div className="flex flex-wrap items-center gap-2">
                                    {profile.approval_status === 'pending' && (
                                        <Button
                                            variant="primary"
                                            disabled={
                                                busy ||
                                                detail.isFetching ||
                                                profile.registration_incomplete
                                            }
                                            icon="check"
                                            onClick={() => approveAccount(profile)}
                                        >
                                            {actionMutation.isPending &&
                                            actionMutation.variables.action === 'approve'
                                                ? __('Approving…', 'iarf-network')
                                                : __('Approve account', 'iarf-network')}
                                        </Button>
                                    )}
                                    {profile.slug && (
                                        <Link
                                            to={`${ROOT}/members/${encodeURIComponent(profile.slug)}?edit=1`}
                                            className="iarf-ui-button iarf-ui-button--default iarf-ui-button--sm"
                                        >
                                            {__('Edit profile', 'iarf-network')}
                                        </Link>
                                    )}
                                    {profile.can_suspend && (
                                        <SuspendAccount
                                            key={profile.id}
                                            profile={profile}
                                            disabled={busy || detail.isFetching}
                                            // The first account of the list is shown unasked; a new sign-up would take its place.
                                            onStart={() => setSelectedId(profile.id)}
                                        />
                                    )}
                                    {profile.id !== Number(settings.user_id) && (
                                        <Button
                                            variant="danger"
                                            size="sm"
                                            disabled={busy || detail.isFetching}
                                            onClick={() =>
                                                void deleteAccount(
                                                    profile.approval_status === 'pending'
                                                        ? 'reject'
                                                        : 'delete',
                                                )
                                            }
                                        >
                                            {profile.approval_status === 'pending'
                                                ? __('Reject and delete', 'iarf-network')
                                                : __('Delete account', 'iarf-network')}
                                        </Button>
                                    )}
                                </div>
                                <dl className="grid gap-4 text-sm sm:grid-cols-2">
                                    <div>
                                        <dt className="text-xs font-semibold text-gray-500">
                                            {__('Account email', 'iarf-network')}
                                        </dt>
                                        <dd className="m-0 mt-1 break-all text-gray-900">
                                            {profile.account_email ||
                                                profile.email ||
                                                __('Not provided', 'iarf-network')}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs font-semibold text-gray-500">
                                            {__('Username', 'iarf-network')}
                                        </dt>
                                        <dd className="m-0 mt-1 break-all text-gray-900">
                                            {profile.login || profile.slug}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-xs font-semibold text-gray-500">
                                            {__('Registered', 'iarf-network')}
                                        </dt>
                                        <dd className="m-0 mt-1 text-gray-900">
                                            {registeredDate(profile.registered)}
                                        </dd>
                                    </div>
                                    {profile.approved_by && (
                                        <div>
                                            <dt className="text-xs font-semibold text-gray-500">
                                                {__('Approved by', 'iarf-network')}
                                            </dt>
                                            <dd className="m-0 mt-1 break-words text-gray-900">
                                                {profile.approved_by.name}
                                            </dd>
                                        </div>
                                    )}
                                    <div>
                                        <dt className="text-xs font-semibold text-gray-500">
                                            {__('Profile details', 'iarf-network')}
                                        </dt>
                                        <dd className="m-0 mt-1 text-gray-900">
                                            {sprintf(
                                                /* translators: %1$s is the number of fields provided, %2$s is the number of fields in total. */ __(
                                                    '%1$s of %2$s fields provided',
                                                    'iarf-network',
                                                ),
                                                filledFields,
                                                fields.length,
                                            )}
                                        </dd>
                                    </div>
                                </dl>
                            </header>
                            <div className="space-y-7 p-5 sm:p-6">
                                {groups.length === 0 && (
                                    <p className="text-sm text-gray-500">
                                        {__(
                                            'No saved profile fields are available.',
                                            'iarf-network',
                                        )}
                                    </p>
                                )}
                                {groups.map((group) => (
                                    <section
                                        key={group.id}
                                        aria-labelledby={`review-group-${group.id}`}
                                    >
                                        <Heading
                                            as="h3"
                                            size="card"
                                            id={`review-group-${group.id}`}
                                            className="mb-4 text-gray-900"
                                        >
                                            {group.name}
                                        </Heading>
                                        <ReviewedFields fields={group.fields} allFields={fields} />
                                    </section>
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>
        </div>
    );
}
