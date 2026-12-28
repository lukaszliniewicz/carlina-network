import { useEffect, useId, useState, type FormEvent } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { changeAccount, confirmAccountEmail, getAccount, type AccountChange } from '@/api/account';
import { Button, TextField } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

const lostPasswordUrl = () => {
    const login = window.IARF_Settings?.login_url ?? '/wp-login.php';
    return `${login}${login.includes('?') ? '&' : '?'}action=lostpassword`;
};

/**
 * Sign-in email and password. Either change needs the current password; a new address
 * applies only once the member opens the link sent to it and confirms here, signed in.
 */
export default function AccountCredentials({ memberId }: { memberId: number }) {
    const id = useId();
    const account = useQuery({
        queryKey: ['member-account', memberId],
        queryFn: ({ signal }) => getAccount(memberId, signal),
        retry: false,
        // Sign-in details are always read fresh and never kept after leaving the page.
        staleTime: 0,
        gcTime: 0,
        refetchOnWindowFocus: false,
    });
    const [draft, setDraft] = useState<string | null>(null);
    const [password, setPassword] = useState('');
    const [repeat, setRepeat] = useState('');
    const [current, setCurrent] = useState('');
    const [notice, setNotice] = useState('');
    const [problem, setProblem] = useState('');
    // The link sent to a new address opens this page with its token; the member confirms with a click.
    const [confirmToken, setConfirmToken] = useState(
        () => new URLSearchParams(window.location.search).get('confirm_email') ?? '',
    );
    const [banner, setBanner] = useState<{ tone: 'success' | 'warning'; text: string } | null>(
        null,
    );
    // Keep the token out of the address bar and history once it is read.
    useEffect(() => {
        const url = new URL(window.location.href);
        if (!url.searchParams.has('confirm_email')) return;
        url.searchParams.delete('confirm_email');
        window.history.replaceState(window.history.state, '', url);
    }, []);
    const saved = account.data?.email ?? '';
    const email = draft ?? saved;

    const save = useMutation({
        mutationFn: (body: AccountChange) => changeAccount(memberId, body),
        gcTime: 0,
        onSuccess: async (result, body) => {
            setBanner(null);
            setDraft(null);
            setPassword('');
            setRepeat('');
            setCurrent('');
            setProblem('');
            const messages: string[] = [];
            if (body.cancel_pending_email)
                messages.push(__('The email change was cancelled.', 'iarf-network'));
            if (result.pending_email && body.email.toLowerCase() !== saved.toLowerCase())
                messages.push(
                    sprintf(
                        /* translators: %s: the new email address awaiting confirmation. */
                        __(
                            'We sent a confirmation link to %s. Your address changes when you open it.',
                            'iarf-network',
                        ),
                        result.pending_email,
                    ),
                );
            if (result.password_changed)
                messages.push(
                    __(
                        'Password changed. Your other devices have been signed out.',
                        'iarf-network',
                    ),
                );
            setNotice(
                messages.length
                    ? messages.join(' ')
                    : __('There was nothing to change.', 'iarf-network'),
            );
            await account.refetch();
        },
        onError: (failure) => {
            setCurrent('');
            setNotice('');
            setProblem(
                getApiErrorMessage(
                    failure,
                    __('Your account could not be updated. Please try again.', 'iarf-network'),
                ),
            );
        },
    });

    const confirm = useMutation({
        mutationFn: () => confirmAccountEmail(memberId, confirmToken),
        gcTime: 0,
        onSuccess: async () => {
            setConfirmToken('');
            setDraft(null);
            setBanner({
                tone: 'success',
                text: __('Your new email address is confirmed.', 'iarf-network'),
            });
            await account.refetch();
        },
        onError: async (failure) => {
            setConfirmToken('');
            setBanner({
                tone: 'warning',
                text: getApiErrorMessage(
                    failure,
                    __('Your new email address could not be confirmed.', 'iarf-network'),
                ),
            });
            await account.refetch();
        },
    });

    if (account.isPending)
        return <p role="status">{__('Loading your account…', 'iarf-network')}</p>;
    if (account.isError || !account.data)
        return (
            <div className="space-y-3">
                <p role="alert">
                    {getApiErrorMessage(
                        account.error,
                        __('Your account details could not be loaded.', 'iarf-network'),
                    )}
                </p>
                <Button onClick={() => void account.refetch()}>
                    {__('Try again', 'iarf-network')}
                </Button>
            </div>
        );

    const pending = account.data.pending_email;
    const confirming = confirmToken !== '' && !!pending;
    const shownBanner =
        banner ??
        (confirmToken !== '' && !pending
            ? {
                  tone: 'warning' as const,
                  text: __(
                      'That confirmation link has expired or was already used. You can ask for the change again below.',
                      'iarf-network',
                  ),
              }
            : null);
    const emailChanged = email.trim().toLowerCase() !== saved.toLowerCase();
    const proofNeeded = emailChanged || password !== '';
    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (save.isPending) return;
        if (password !== repeat) {
            setNotice('');
            setProblem(__('The new passwords do not match.', 'iarf-network'));
            return;
        }
        save.mutate({
            email: email.trim(),
            ...(password ? { password } : {}),
            ...(proofNeeded ? { current_password: current } : {}),
        });
    };

    return (
        <form onSubmit={submit} className="space-y-6" aria-describedby={`${id}-status`}>
            {shownBanner && (
                <p
                    role="status"
                    className={
                        shownBanner.tone === 'success'
                            ? 'rounded-lg bg-green-50 p-3 text-sm text-green-900'
                            : 'rounded-lg bg-amber-50 p-3 text-sm text-amber-900'
                    }
                >
                    {shownBanner.text}
                </p>
            )}
            {confirming && (
                <div className="space-y-3 rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
                    <p>
                        {sprintf(
                            /* translators: %s: the new email address awaiting confirmation. */
                            __(
                                'Confirm %s as the sign-in address for your account. Your current address stops working for sign-in.',
                                'iarf-network',
                            ),
                            pending,
                        )}
                    </p>
                    <div className="flex flex-wrap items-center gap-3">
                        <Button
                            variant="primary"
                            disabled={confirm.isPending}
                            onClick={() => confirm.mutate()}
                        >
                            {confirm.isPending
                                ? __('Confirming…', 'iarf-network')
                                : __('Confirm address', 'iarf-network')}
                        </Button>
                        <button
                            type="button"
                            className="font-semibold underline"
                            disabled={confirm.isPending}
                            onClick={() => setConfirmToken('')}
                        >
                            {__('Not now', 'iarf-network')}
                        </button>
                    </div>
                </div>
            )}
            <div className="space-y-2">
                <label htmlFor={`${id}-email`} className="block text-sm font-bold text-gray-700">
                    {__('Email address', 'iarf-network')}
                </label>
                <TextField
                    id={`${id}-email`}
                    type="email"
                    autoComplete="email"
                    value={email}
                    onChange={(event) => setDraft(event.target.value)}
                    disabled={save.isPending}
                    required
                />
                {pending && !confirming && (
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg bg-blue-50 p-3 text-sm text-blue-900">
                        <span>
                            {sprintf(
                                /* translators: %s: the new email address awaiting confirmation. */
                                __(
                                    'Waiting for you to confirm %s from its inbox. Until then, your account keeps its current address.',
                                    'iarf-network',
                                ),
                                pending,
                            )}
                        </span>
                        <button
                            type="button"
                            className="font-semibold underline"
                            disabled={save.isPending}
                            onClick={() =>
                                save.mutate({ email: saved, cancel_pending_email: true })
                            }
                        >
                            {__('Cancel change', 'iarf-network')}
                        </button>
                    </div>
                )}
            </div>

            <fieldset className="space-y-4 border-t border-border pt-4">
                <legend className="pt-4 text-lg font-bold text-gray-800">
                    {__('Change password', 'iarf-network')}
                </legend>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div className="space-y-1">
                        <label
                            htmlFor={`${id}-new`}
                            className="block text-sm font-bold text-gray-700"
                        >
                            {__('New password', 'iarf-network')}
                        </label>
                        <TextField
                            id={`${id}-new`}
                            type="password"
                            autoComplete="new-password"
                            minLength={8}
                            value={password}
                            onChange={(event) => setPassword(event.target.value)}
                            disabled={save.isPending}
                        />
                    </div>
                    <div className="space-y-1">
                        <label
                            htmlFor={`${id}-repeat`}
                            className="block text-sm font-bold text-gray-700"
                        >
                            {__('Repeat new password', 'iarf-network')}
                        </label>
                        <TextField
                            id={`${id}-repeat`}
                            type="password"
                            autoComplete="new-password"
                            value={repeat}
                            onChange={(event) => setRepeat(event.target.value)}
                            disabled={save.isPending}
                        />
                    </div>
                </div>
                <p className="text-xs text-muted">
                    {__(
                        'Leave these empty to keep your password. A new one signs out your other devices.',
                        'iarf-network',
                    )}
                </p>
            </fieldset>

            {proofNeeded && (
                <div className="space-y-1 rounded-lg border border-border p-4">
                    <label
                        htmlFor={`${id}-current`}
                        className="block text-sm font-bold text-gray-700"
                    >
                        {__('Current password', 'iarf-network')}
                    </label>
                    <TextField
                        id={`${id}-current`}
                        type="password"
                        autoComplete="current-password"
                        value={current}
                        onChange={(event) => setCurrent(event.target.value)}
                        disabled={save.isPending}
                        required
                    />
                    <p className="text-xs text-muted">
                        {__('Needed to change your email address or password.', 'iarf-network')}{' '}
                        <a href={lostPasswordUrl()} className="text-primary underline">
                            {__(
                                'Forgotten it, or joined with Google? Set one by email.',
                                'iarf-network',
                            )}
                        </a>
                    </p>
                </div>
            )}

            <div id={`${id}-status`}>
                {problem && (
                    <p role="alert" className="text-sm text-red-700">
                        {problem}
                    </p>
                )}
                {notice && (
                    <p role="status" className="text-sm text-green-800">
                        {notice}
                    </p>
                )}
            </div>
            <div className="flex justify-end">
                <Button type="submit" variant="primary" disabled={save.isPending || !proofNeeded}>
                    {save.isPending
                        ? __('Saving…', 'iarf-network')
                        : __('Save changes', 'iarf-network')}
                </Button>
            </div>
        </form>
    );
}
