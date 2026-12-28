import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import axios from 'axios';
import { sendIdentityEmail } from '@/api/identity';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorStatus } from '@/shared/utils/errors';
import GoogleSignIn from './GoogleSignIn';
import IdentityPanel, { IdentityNote } from './IdentityPanel';

const rateLimited = (error: unknown) =>
    axios.isAxiosError<{ code?: string }>(error) &&
    error.response?.data?.code === 'google_identity_rate_limited';

/** Proves the address by email: for a new account, or before connecting Google to an existing one. */
export default function IdentityEmailChallenge({
    email,
    nonce,
    existingAccount,
    reload,
}: {
    email: string;
    nonce: string;
    existingAccount: boolean;
    reload: () => Promise<'changed' | 'unchanged' | 'failed'>;
}) {
    const [checking, setChecking] = useState(false);
    const [checkResult, setCheckResult] = useState<'unchanged' | 'failed' | null>(null);
    const check = async () => {
        setChecking(true);
        setCheckResult(null);
        const outcome = await reload();
        setChecking(false);
        setCheckResult(outcome === 'changed' ? null : outcome);
    };
    const send = useMutation({
        mutationFn: () => sendIdentityEmail(nonce),
        gcTime: 0,
        // The sign-in moved on (the link was opened in another tab, or the address now has an account).
        onError: (error) => {
            if (getApiErrorStatus(error) === 409) reload();
        },
    });
    const status = getApiErrorStatus(send.error);
    const expired = status === 401 || status === 403;
    const login = window.IARF_Settings?.login_url ?? '/wp-login.php';
    return (
        <IdentityPanel
            icon="envelope-open"
            eyebrow={
                existingAccount
                    ? __('Connecting Google to your account', 'iarf-network')
                    : __('Signing up with Google', 'iarf-network')
            }
            title={
                existingAccount
                    ? __('Confirm it’s you', 'iarf-network')
                    : __('Confirm your email address', 'iarf-network')
            }
            footer={
                <>
                    {!existingAccount && (
                        <button
                            type="button"
                            disabled={checking}
                            onClick={() => void check()}
                            className="inline-flex items-center gap-2 font-semibold text-primary underline-offset-4 hover:underline disabled:cursor-not-allowed disabled:opacity-70"
                        >
                            <Icon name="arrows-rotate" />
                            {checking
                                ? __('Checking…', 'iarf-network')
                                : __('I’ve opened the link', 'iarf-network')}
                        </button>
                    )}
                    <a href={login} className="text-gray-600 underline underline-offset-4">
                        {__('Use a password instead', 'iarf-network')}
                    </a>
                </>
            }
        >
            <p>
                {existingAccount
                    ? __(
                          'An account already uses this address. To connect your Google sign-in to it, we’ll email you a one-time link.',
                          'iarf-network',
                      )
                    : __(
                          'Before we create your account, we need to check that this address can receive our emails.',
                          'iarf-network',
                      )}
            </p>
            <div className="flex items-center gap-3 rounded-xl bg-gray-50 px-4 py-3">
                <Icon name="envelope" width="1.25rem" height="1.25rem" className="text-gray-600" />
                <span className="min-w-0 break-all font-semibold text-gray-900">{email}</span>
            </div>
            {existingAccount && (
                <p className="text-sm text-gray-600">
                    {__(
                        'Once you’re signed in this way, your old password stops working. You can set a new one at any time.',
                        'iarf-network',
                    )}
                </p>
            )}
            <button
                type="button"
                disabled={send.isPending}
                onClick={() => send.mutate()}
                className="inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-primary px-6 py-3 text-base font-semibold text-white disabled:cursor-not-allowed disabled:opacity-70"
            >
                <Icon name="paper-plane" />
                {send.isPending
                    ? __('Sending…', 'iarf-network')
                    : send.isSuccess
                      ? __('Send another link', 'iarf-network')
                      : __('Email me a link', 'iarf-network')}
            </button>
            {send.isSuccess && !send.isPending && (
                <IdentityNote tone="success">
                    <p className="font-semibold">
                        {__('Link sent. Please check your inbox.', 'iarf-network')}
                    </p>
                    <p>
                        {__(
                            'It works for 10 minutes, in this browser. If it hasn’t arrived in a few minutes, look in your spam folder.',
                            'iarf-network',
                        )}
                    </p>
                </IdentityNote>
            )}
            {send.isError && status !== 409 && (
                <IdentityNote tone="error">
                    <p>
                        {expired
                            ? __(
                                  'This sign-in has expired. Please start again with Google.',
                                  'iarf-network',
                              )
                            : rateLimited(send.error)
                              ? __(
                                    'You’ve asked for several links in a short time. Please wait a few minutes before asking again.',
                                    'iarf-network',
                                )
                              : __(
                                    'We couldn’t send the email just now. Please try again in a moment.',
                                    'iarf-network',
                                )}
                    </p>
                </IdentityNote>
            )}
            {checkResult === 'unchanged' && (
                <IdentityNote tone="info">
                    <p>
                        {__(
                            'We haven’t seen the link in this browser yet. Open it in the browser where you started, then check again.',
                            'iarf-network',
                        )}
                    </p>
                </IdentityNote>
            )}
            {checkResult === 'failed' && (
                <IdentityNote tone="error">
                    <p>
                        {__(
                            'We couldn’t check just now. Please try again in a moment.',
                            'iarf-network',
                        )}
                    </p>
                </IdentityNote>
            )}
            {send.isError && expired && <GoogleSignIn intent="continue" block />}
        </IdentityPanel>
    );
}
