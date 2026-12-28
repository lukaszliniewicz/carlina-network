import { __ } from '@/shared/i18n/wordpress';
import { getCodedErrorMessage } from '@/shared/utils/errors';
import {
    registrationSubmitFallback,
    registrationSubmitSentences,
} from '../registration/registrationMessages';
import type { useIdentityOnboarding } from './useIdentityOnboarding';

export default function IdentityFeedback({
    errorRef,
    mutation,
    errors,
    form,
    conflict,
    terminal,
    attempt,
    reload,
    retry,
    formId,
}: Pick<
    ReturnType<typeof useIdentityOnboarding>,
    | 'errorRef'
    | 'mutation'
    | 'errors'
    | 'form'
    | 'conflict'
    | 'terminal'
    | 'attempt'
    | 'reload'
    | 'retry'
> & { formId: string }) {
    if (!mutation.error && !Object.keys(errors).length && !attempt) return null;
    return (
        <div
            ref={errorRef}
            role="alert"
            tabIndex={-1}
            className="mb-8 space-y-3 rounded-xl border border-red-200 bg-red-50 p-5 text-sm text-red-800 focus:outline-2 focus:outline-red-600"
        >
            {(mutation.error || Object.keys(errors).length > 0) && (
                <p className="font-semibold">
                    {getCodedErrorMessage(
                        mutation.error,
                        registrationSubmitFallback(mutation.error),
                        registrationSubmitSentences(),
                    )}
                </p>
            )}
            {Object.entries(errors).length > 0 && (
                <ul className="list-disc space-y-2 pl-5">
                    {Object.entries(errors).map(([id, message]) => (
                        <li key={id}>
                            <a
                                href={`#${formId}-${id}`}
                                onClick={(event) => {
                                    event.preventDefault();
                                    const field = document.getElementById(`${formId}-${id}`);
                                    field?.scrollIntoView({ block: 'center' });
                                    field
                                        ?.querySelector<HTMLElement>(
                                            'input:not([type="hidden"]),select,textarea',
                                        )
                                        ?.focus();
                                }}
                                className="underline"
                            >
                                {form?.sections
                                    .flatMap((section) => section.items)
                                    .find((field) => field.id === id)?.label ??
                                    __('Profile', 'iarf-network')}
                                : {message}
                            </a>
                        </li>
                    ))}
                </ul>
            )}
            {conflict && (
                <>
                    <p>
                        {__(
                            'The form or sign-in session changed. Reload to check its current state. Your entries are kept where fields still match.',
                            'iarf-network',
                        )}
                    </p>
                    <button
                        type="button"
                        onClick={() => void reload()}
                        disabled={mutation.isPending}
                        className="font-semibold underline"
                    >
                        {__('Reload form', 'iarf-network')}
                    </button>
                </>
            )}
            {attempt && !conflict && !terminal && (
                <>
                    <p>{__('Your request is kept for an exact retry.', 'iarf-network')}</p>
                    <button
                        type="button"
                        onClick={retry}
                        disabled={mutation.isPending}
                        className="font-semibold underline"
                    >
                        {__('Retry request', 'iarf-network')}
                    </button>
                </>
            )}
            {terminal && (
                <p>
                    {__('Start sign-in again, or use your local account password.', 'iarf-network')}
                </p>
            )}
        </div>
    );
}
