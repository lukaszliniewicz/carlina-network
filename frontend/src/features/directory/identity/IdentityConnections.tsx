import { useEffect, useId, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router';
import { changeIdentityConnection, getIdentitySession, navigateIdentity } from '@/api/identity';
import { Button, TextField } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { getCodedErrorMessage } from '@/shared/utils/errors';
import { IdentityNote } from './IdentityPanel';

const CONNECTION_PARAM = 'google_connection';

/** The server's word for a connection started from this page, said in the app's own sentences. */
const connectionOutcome = (outcome: string | null) => {
    switch (outcome) {
        case 'connected':
            return {
                tone: 'success' as const,
                text: __('Google is now connected to your account.', 'iarf-network'),
            };
        case 'cancelled':
            return {
                tone: 'info' as const,
                text: __(
                    'Nothing was connected, because the request was cancelled at Google.',
                    'iarf-network',
                ),
            };
        case 'used_elsewhere':
            return {
                tone: 'error' as const,
                text: __(
                    'This Google account is already connected to another member, so it cannot be connected here.',
                    'iarf-network',
                ),
            };
        case 'failed':
            return {
                tone: 'error' as const,
                text: __(
                    'Google could not be connected this time. Please try again in a moment.',
                    'iarf-network',
                ),
            };
        default:
            return null;
    }
};

export default function IdentityConnections() {
    const id = useId();
    const [params, setParams] = useSearchParams();
    // Read once: taking the outcome out of the address keeps a reload from showing it again.
    const [outcome] = useState(() => connectionOutcome(params.get(CONNECTION_PARAM)));
    useEffect(() => {
        if (!params.has(CONNECTION_PARAM)) return;
        const next = new URLSearchParams(params);
        next.delete(CONNECTION_PARAM);
        setParams(next, { replace: true });
    }, [params, setParams]);
    const [password, setPassword] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const session = useQuery({
        queryKey: ['identity-connection', window.IARF_Settings?.user_id],
        queryFn: ({ signal }) => getIdentitySession(signal),
        retry: false,
        staleTime: Infinity,
        gcTime: 0,
        refetchOnWindowFocus: false,
    });
    const change = async () => {
        if (busy || !password || !session.data) return;
        const proof = password;
        setPassword('');
        setError('');
        setMessage('');
        setBusy(true);
        try {
            const operation = session.data.connected ? 'unlink' : 'link';
            const result = await changeIdentityConnection(
                operation,
                proof,
                session.data.csrf_nonce,
            );
            if (operation === 'link') navigateIdentity(result.redirect_url, true);
            else {
                setMessage(
                    __(
                        'Google disconnected. You can continue signing in with your password.',
                        'iarf-network',
                    ),
                );
                await session.refetch();
            }
        } catch (failure) {
            setError(
                getCodedErrorMessage(
                    failure,
                    __(
                        'The connection could not be changed. Reload and try again.',
                        'iarf-network',
                    ),
                    {
                        google_identity_local_proof_required: __(
                            'Your password is not correct. Check it and try again.',
                            'iarf-network',
                        ),
                        google_identity_transaction_invalid: __(
                            'This page has expired. Reload and try again.',
                            'iarf-network',
                        ),
                        google_identity_nonce_invalid: __(
                            'This page has expired. Reload and try again.',
                            'iarf-network',
                        ),
                        google_identity_conflict: __(
                            'This connection changed in another window. Reload and try again.',
                            'iarf-network',
                        ),
                    },
                ),
            );
        } finally {
            setBusy(false);
        }
    };
    return (
        // Settings gives this its card and heading ("Sign in with Google").
        <div className="space-y-5">
            {outcome && <IdentityNote tone={outcome.tone}>{outcome.text}</IdentityNote>}
            {session.isPending && (
                <p role="status">{__('Loading your Google connection…', 'iarf-network')}</p>
            )}
            {session.isError && (
                <>
                    <p role="alert">
                        {getCodedErrorMessage(
                            session.error,
                            __('The connection could not be loaded.', 'iarf-network'),
                            {},
                        )}
                    </p>
                    <Button onClick={() => void session.refetch()}>
                        {__('Reload connection', 'iarf-network')}
                    </Button>
                </>
            )}
            {session.data && (
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        void change();
                    }}
                    className="space-y-4"
                >
                    <p className="text-sm text-gray-600">
                        {session.data.connected
                            ? __('Google is connected to your account.', 'iarf-network')
                            : __(
                                  'Connect Google to this account after confirming your local password.',
                                  'iarf-network',
                              )}
                    </p>
                    <label htmlFor={id} className="block text-sm font-medium">
                        {__('Current local password', 'iarf-network')}
                    </label>
                    <TextField
                        id={id}
                        type="password"
                        autoComplete="current-password"
                        value={password}
                        onChange={(event) => setPassword(event.target.value)}
                        disabled={busy}
                        required
                    />
                    <p className="text-sm text-gray-600">
                        {__(
                            'If you joined with Google, set or reset your local password before disconnecting.',
                            'iarf-network',
                        )}
                    </p>
                    <Button type="submit" variant="primary" disabled={busy || !password}>
                        {busy
                            ? __('Checking…', 'iarf-network')
                            : session.data.connected
                              ? __('Disconnect Google', 'iarf-network')
                              : __('Connect Google', 'iarf-network')}
                    </Button>
                </form>
            )}
            {error && (
                <p role="alert" className="text-sm text-red-700">
                    {error}
                </p>
            )}
            {message && (
                <p role="status" className="text-sm text-green-800">
                    {message}
                </p>
            )}
        </div>
    );
}
