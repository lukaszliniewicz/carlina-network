import { useId } from 'react';
import axios from 'axios';
import RegistrationForm from '../registration/RegistrationForm';
import GoogleSignIn from '../identity/GoogleSignIn';
import IdentityEmailChallenge from '../identity/IdentityEmailChallenge';
import IdentityFeedback from '../identity/IdentityFeedback';
import IdentityPanel, { IdentityNote } from '../identity/IdentityPanel';
import { useIdentityOnboarding } from '../identity/useIdentityOnboarding';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

/** Plain words for a session that could not be loaded. Identity codes carry no user-facing text. */
function sessionProblem(error: unknown): { title: string; body: string } {
    const code = axios.isAxiosError<{ code?: string }>(error)
        ? error.response?.data?.code
        : undefined;
    if (code === 'google_identity_transaction_invalid')
        return {
            title: __('This sign-in has expired', 'iarf-network'),
            body: __(
                'For your security, an unfinished Google sign-in lasts only a short while and works only in the browser where it began. Please start again.',
                'iarf-network',
            ),
        };
    if (code === 'google_identity_unavailable' || code === 'google_identity_not_configured')
        return {
            title: __('Google sign-in is unavailable', 'iarf-network'),
            body: __(
                'Please try again in a few minutes, or sign in with your password.',
                'iarf-network',
            ),
        };
    if (code === 'google_identity_rate_limited')
        return {
            title: __('Please wait a moment', 'iarf-network'),
            body: __(
                'There have been several attempts in a short time. Please wait a few minutes, then start again.',
                'iarf-network',
            ),
        };
    if (!code || code.startsWith('google_identity_'))
        return {
            title: __('We couldn’t continue your sign-in', 'iarf-network'),
            body: __(
                'Please start again with Google, or sign in with your password.',
                'iarf-network',
            ),
        };
    return {
        title: __('We couldn’t continue your sign-in', 'iarf-network'),
        body: getApiErrorMessage(
            error,
            __('Please start again with Google, or sign in with your password.', 'iarf-network'),
        ),
    };
}

export default function GoogleOnboarding() {
    const flow = useIdentityOnboarding();
    const id = useId();
    const login = window.IARF_Settings?.login_url ?? '/wp-login.php';
    const passwordLink = (
        <a href={login} className="text-gray-600 underline underline-offset-4">
            {__('Sign in with a password', 'iarf-network')}
        </a>
    );
    if (flow.session.isPending)
        return (
            <p
                role="status"
                className="mx-auto flex max-w-xl items-center justify-center gap-3 px-5 py-24 text-gray-600"
            >
                <Icon name="circle-notch" className="animate-spin" />
                {__('Loading your sign-in…', 'iarf-network')}
            </p>
        );
    if (!flow.data && Number(window.IARF_Settings?.user_id) > 0)
        return (
            <IdentityPanel
                icon="circle-exclamation"
                title={__('We couldn’t load your profile details', 'iarf-network')}
                footer={
                    <a
                        href={window.IARF_Settings?.home_url ?? '/'}
                        className="text-gray-600 underline underline-offset-4"
                    >
                        {__('Go to the homepage', 'iarf-network')}
                    </a>
                }
            >
                <p role="alert">{__('Please reload the page in a moment.', 'iarf-network')}</p>
            </IdentityPanel>
        );
    if (!flow.data) {
        const problem = sessionProblem(flow.session.error);
        return (
            <IdentityPanel icon="clock" title={problem.title} footer={passwordLink}>
                <p role="alert">{problem.body}</p>
                <GoogleSignIn intent="continue" block />
            </IdentityPanel>
        );
    }
    if (flow.data.phase === 'email_challenge')
        return (
            <IdentityEmailChallenge
                email={flow.data.identity?.email ?? ''}
                nonce={flow.data.csrf_nonce}
                existingAccount={flow.data.existing_account === true}
                reload={() => flow.reload()}
            />
        );
    if (!['enrollment', 'submitting', 'completion', 'completing'].includes(flow.data.phase))
        return (
            <IdentityPanel
                icon="arrows-rotate"
                title={__('Start signing in again', 'iarf-network')}
                footer={passwordLink}
            >
                <p>
                    {__(
                        'This sign-in is no longer open. Please start again with Google.',
                        'iarf-network',
                    )}
                </p>
                <GoogleSignIn intent="continue" block />
            </IdentityPanel>
        );
    const completing = flow.data.phase === 'completion' || flow.data.phase === 'completing';
    const introduction = (
        <div className="flex flex-col gap-4 *:m-0">
            {flow.data.identity && (
                <div className="flex items-start gap-3 rounded-xl border border-gray-200 bg-white p-4">
                    <Icon
                        name="user-check"
                        width="1.25rem"
                        height="1.25rem"
                        className="mt-0.5 text-green-700"
                    />
                    <div className="min-w-0 text-sm *:m-0">
                        <p className="font-semibold text-gray-900">
                            {__('Verified with Google', 'iarf-network')}
                        </p>
                        <p className="break-all text-gray-600">{flow.data.identity.email}</p>
                    </div>
                </div>
            )}
            <p className="text-sm leading-relaxed text-gray-600">
                {completing
                    ? __(
                          'Please complete these profile details to continue to member features.',
                          'iarf-network',
                      )
                    : __('Please complete your details to create your account.', 'iarf-network')}
            </p>
            <a
                href={login}
                className="self-start text-sm text-gray-600 underline underline-offset-4"
            >
                {__('Use a password instead', 'iarf-network')}
            </a>
        </div>
    );
    const feedback = (
        <>
            {flow.data.phase === 'completing' && (
                <div className="mb-8">
                    <IdentityNote tone="info">
                        <p>
                            {__(
                                'Your profile request is still finishing. Check its status before continuing.',
                                'iarf-network',
                            )}
                        </p>
                        <button
                            type="button"
                            onClick={() => void flow.reload()}
                            className="font-semibold underline"
                        >
                            {__('Check status', 'iarf-network')}
                        </button>
                    </IdentityNote>
                </div>
            )}
            <IdentityFeedback {...flow} formId={id} />
        </>
    );
    if (!flow.form)
        return (
            <IdentityPanel icon="user-check" title={__('Finish signing in', 'iarf-network')}>
                {introduction}
                {feedback}
                <form onSubmit={flow.submit}>
                    <button
                        type="submit"
                        disabled={flow.locked}
                        className="min-h-12 w-full rounded-xl bg-primary px-6 py-3 text-base font-semibold text-white disabled:cursor-not-allowed disabled:opacity-70"
                    >
                        {__('Continue', 'iarf-network')}
                    </button>
                </form>
            </IdentityPanel>
        );
    return (
        <RegistrationForm
            schema={{
                ...flow.form,
                title: completing ? __('Complete your profile', 'iarf-network') : flow.form.title,
            }}
            answers={flow.answers}
            state={flow.state}
            errors={flow.errors}
            formId={id}
            disabled={flow.locked}
            submit={flow.submit}
            submitting={flow.mutation.isPending}
            onChange={flow.change}
            introduction={introduction}
            feedback={feedback}
            submitLabel={
                completing
                    ? __('Save and continue', 'iarf-network')
                    : __('Create account', 'iarf-network')
            }
            submittingLabel={
                completing
                    ? __('Saving your profile…', 'iarf-network')
                    : __('Creating your account…', 'iarf-network')
            }
        />
    );
}
