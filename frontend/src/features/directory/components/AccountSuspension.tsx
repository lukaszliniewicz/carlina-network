import { useId, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
    adminRestoreUser,
    adminSuspendUser,
    type AccountSuspension,
    type AdminUserProfile,
} from '@/api/adminMembers';
import { Button, Dialog, Heading, TextAreaField } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { displayLocale, formatList } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

const SHORTEST_REASON = 3;
const LONGEST_REASON = 1000;

const day = (value: string) => {
    // The server's times are UTC, without a time zone suffix.
    const date = new Date(`${value.replace(' ', 'T').replace(/Z$/, '')}Z`);
    return Number.isNaN(date.getTime())
        ? ''
        : date.toLocaleDateString(displayLocale(), { dateStyle: 'medium' });
};

/** Every list and every page that shows the person changes with the state of the account. */
function useAccountChanged(id: number) {
    const queryClient = useQueryClient();
    return () =>
        Promise.all(
            [['admin-users'], ['admin-user', id], ['members'], ['directory-facets']].map(
                (queryKey) => queryClient.invalidateQueries({ queryKey }),
            ),
        );
}

function Choice({
    checked,
    onChange,
    label,
    hint,
}: {
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
    hint: string;
}) {
    const hintId = useId();
    return (
        <div>
            <label className="flex items-start gap-3 text-sm font-medium text-gray-900">
                <input
                    type="checkbox"
                    checked={checked}
                    aria-describedby={hintId}
                    onChange={(event) => onChange(event.target.checked)}
                    className="m-0 mt-0.5 h-4 w-4 shrink-0 accent-primary"
                />
                <span>{label}</span>
            </label>
            <p id={hintId} className="mb-0 ml-7 mt-1 text-xs text-gray-600">
                {hint}
            </p>
        </div>
    );
}

/** The button that suspends an account, and the dialog that asks why. */
export function SuspendAccount({
    profile,
    disabled,
    onStart,
}: {
    profile: AdminUserProfile;
    disabled: boolean;
    onStart: () => void;
}) {
    const reasonId = useId();
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    const [notify, setNotify] = useState(true);
    const [hidePosts, setHidePosts] = useState(false);
    const accountChanged = useAccountChanged(profile.id);
    const suspend = useMutation({
        mutationFn: () =>
            adminSuspendUser(profile.id, {
                reason: reason.trim(),
                notify,
                hide_posts: hidePosts,
            }),
        onSuccess: async (result) => {
            setOpen(false);
            await accountChanged();
            if (notify && !result.email_sent) {
                toast.warning(
                    __(
                        'Account suspended, but the e-mail to the member could not be sent.',
                        'iarf-network',
                    ),
                );
            } else {
                toast.success(__('Account suspended.', 'iarf-network'));
            }
        },
    });
    const start = () => {
        onStart();
        setReason('');
        setNotify(true);
        setHidePosts(false);
        suspend.reset();
        setOpen(true);
    };
    const close = () => {
        if (!suspend.isPending) setOpen(false);
    };
    const groups = profile.sole_admin_groups ?? [];

    return (
        <>
            <Button size="sm" disabled={disabled} onClick={start}>
                {__('Suspend account', 'iarf-network')}
            </Button>
            {open && (
                <Dialog
                    title={sprintf(
                        /* translators: %1$s is a member's name. */
                        __('Suspend %1$s?', 'iarf-network'),
                        profile.name,
                    )}
                    description={__(
                        'They are signed out everywhere and cannot sign in until you restore the account. Nothing is deleted.',
                        'iarf-network',
                    )}
                    onClose={close}
                    onSubmit={() => suspend.mutate()}
                    submitLabel={
                        suspend.isPending
                            ? __('Suspending…', 'iarf-network')
                            : __('Suspend account', 'iarf-network')
                    }
                    submitDisabled={suspend.isPending || reason.trim().length < SHORTEST_REASON}
                >
                    <div className="space-y-5">
                        {suspend.isError && (
                            <p role="alert" className="m-0 text-sm font-semibold text-red-700">
                                {getApiErrorMessage(
                                    suspend.error,
                                    __(
                                        'Could not suspend this account. Please try again.',
                                        'iarf-network',
                                    ),
                                )}
                            </p>
                        )}
                        {groups.length > 0 && (
                            <p className="m-0 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
                                {sprintf(
                                    /* translators: %1$s is a list of group names. */
                                    __(
                                        'Nobody else administers %1$s. You may want to name another administrator there.',
                                        'iarf-network',
                                    ),
                                    formatList(groups),
                                )}
                            </p>
                        )}
                        <div>
                            <label
                                htmlFor={reasonId}
                                className="mb-1 block text-sm font-medium text-gray-900"
                            >
                                {__('Reason', 'iarf-network')}
                            </label>
                            <TextAreaField
                                id={reasonId}
                                data-autofocus
                                required
                                rows={4}
                                maxLength={LONGEST_REASON}
                                value={reason}
                                onChange={(event) => setReason(event.target.value)}
                            />
                        </div>
                        <Choice
                            checked={notify}
                            onChange={setNotify}
                            label={__('Send them an e-mail with this reason', 'iarf-network')}
                            hint={__(
                                'Without it they find out when they try to sign in, and are not told why.',
                                'iarf-network',
                            )}
                        />
                        <Choice
                            checked={hidePosts}
                            onChange={setHidePosts}
                            label={__('Hide their posts and replies', 'iarf-network')}
                            hint={__(
                                'Useful when an account was taken over and is sending spam. The posts come back when you restore the account.',
                                'iarf-network',
                            )}
                        />
                    </div>
                </Dialog>
            )}
        </>
    );
}

/** What an administrator reads about a suspended account, with the way back. */
export function SuspensionNotice({
    profile,
    suspension,
    disabled,
}: {
    profile: AdminUserProfile;
    suspension: AccountSuspension;
    disabled: boolean;
}) {
    const accountChanged = useAccountChanged(profile.id);
    const restore = useMutation({
        mutationFn: () => adminRestoreUser(profile.id),
        onSuccess: async () => {
            await accountChanged();
            toast.success(__('Account restored.', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not restore this account. Please try again.', 'iarf-network'),
                ),
            ),
    });
    const ask = async () => {
        const confirmed = await confirmDialog({
            title: __('Restore this account?', 'iarf-network'),
            message: sprintf(
                /* translators: %1$s is a member's name. */
                __(
                    '%1$s can sign in again and has everything they had before. They are not told by e-mail.',
                    'iarf-network',
                ),
                profile.name,
            ),
            confirmLabel: __('Restore account', 'iarf-network'),
        });
        if (confirmed) restore.mutate();
    };
    return (
        <section
            aria-label={__('Suspension', 'iarf-network')}
            className="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950"
        >
            <Heading as="h3" size="card" className="text-amber-950">
                {!suspension.at
                    ? __('Suspended', 'iarf-network')
                    : suspension.by_name
                      ? sprintf(
                            /* translators: %1$s is a date, %2$s is an administrator's name. */
                            __('Suspended on %1$s by %2$s', 'iarf-network'),
                            day(suspension.at),
                            suspension.by_name,
                        )
                      : sprintf(
                            /* translators: %1$s is a date. */
                            __('Suspended on %1$s', 'iarf-network'),
                            day(suspension.at),
                        )}
            </Heading>
            <p className="m-0 whitespace-pre-line break-words">
                {suspension.reason ||
                    __('It is no longer recorded when, by whom or why.', 'iarf-network')}
            </p>
            <p className="m-0">
                {suspension.hide_posts
                    ? __('Their posts and replies are hidden.', 'iarf-network')
                    : __('Their posts and replies stay visible.', 'iarf-network')}
            </p>
            <Button disabled={disabled || restore.isPending} onClick={() => void ask()}>
                {restore.isPending
                    ? __('Restoring…', 'iarf-network')
                    : __('Restore account', 'iarf-network')}
            </Button>
        </section>
    );
}
