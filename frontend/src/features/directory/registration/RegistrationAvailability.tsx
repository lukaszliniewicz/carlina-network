import { __ } from '@/shared/i18n/wordpress';
import { getCodedErrorMessage } from '@/shared/utils/errors';

export function RegistrationOutcome({
    approvalMode = 'manual',
    emailSent,
    waitingMessage = '',
}: {
    approvalMode?: 'manual' | 'automatic';
    emailSent?: boolean;
    waitingMessage?: string;
}) {
    return (
        <div className="mx-auto max-w-2xl px-6 py-20 text-center">
            <div
                role="status"
                className="space-y-5 rounded-2xl border border-gray-200 bg-white p-8 sm:p-12"
            >
                <h1 className="text-3xl font-heading font-bold text-primary">
                    {__('Thank you for registering', 'iarf-network')}
                </h1>
                <p className="text-base leading-relaxed text-gray-700">
                    {waitingMessage ||
                        (approvalMode === 'automatic'
                            ? __('Your account is ready. You can now sign in.', 'iarf-network')
                            : __(
                                  'Your account has been created and is awaiting approval. You can sign in to check its status.',
                                  'iarf-network',
                              ))}
                </p>
                {emailSent === false && (
                    <p role="alert" className="rounded-lg bg-amber-50 p-4 text-sm text-amber-950">
                        {__(
                            'Your account was saved, but the confirmation email could not be sent yet. You can still sign in to check your account status.',
                            'iarf-network',
                        )}
                    </p>
                )}
                <a
                    href={window.IARF_Settings?.login_url ?? '/wp-login.php'}
                    className="inline-block rounded-lg bg-primary px-5 py-3 font-semibold text-white"
                >
                    {__('Sign in', 'iarf-network')}
                </a>
                <a
                    href={window.IARF_Settings?.home_url ?? '/'}
                    className="inline-block font-semibold text-primary underline underline-offset-4"
                >
                    {__('Return to the website', 'iarf-network')}
                </a>
            </div>
        </div>
    );
}
export function RegistrationAvailability({
    loading,
    error,
    retry,
}: {
    loading: boolean;
    error: unknown;
    retry: () => void;
}) {
    return (
        <div className="mx-auto max-w-2xl px-6 py-20">
            {loading ? (
                <p role="status">{__('Loading registration form…', 'iarf-network')}</p>
            ) : (
                <div className="space-y-5">
                    <h1 className="text-3xl font-heading font-bold text-primary">
                        {__('Registration', 'iarf-network')}
                    </h1>
                    <p role="alert" className="text-gray-700">
                        {getCodedErrorMessage(
                            error,
                            __(
                                'The registration form is unavailable. Please try again.',
                                'iarf-network',
                            ),
                            {
                                registration_closed: __(
                                    'Registration is currently closed.',
                                    'iarf-network',
                                ),
                            },
                        )}
                    </p>
                    <button
                        type="button"
                        onClick={retry}
                        className="rounded-lg bg-primary px-5 py-3 font-semibold text-white"
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                </div>
            )}
        </div>
    );
}
