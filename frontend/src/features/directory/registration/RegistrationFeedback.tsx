import { __ } from '@/shared/i18n/wordpress';
import { getCodedErrorMessage } from '@/shared/utils/errors';
import type { RegistrationFlow } from './useRegistrationFlow';
import { registrationSubmitFallback, registrationSubmitSentences } from './registrationMessages';

export default function RegistrationFeedback({
    errorRef,
    mutation,
    errors,
    form,
    conflict,
    reloading,
    reload,
    reloadError,
    attempt,
    terminal,
    retry,
    formId,
}: Pick<
    RegistrationFlow,
    | 'errorRef'
    | 'mutation'
    | 'errors'
    | 'form'
    | 'conflict'
    | 'reloading'
    | 'reload'
    | 'reloadError'
    | 'attempt'
    | 'terminal'
    | 'retry'
> & { formId: string }) {
    if (!mutation.error && Object.keys(errors).length === 0) return null;
    const focus = (id: string) => {
        const container = document.getElementById(`${formId}-${id}`);
        container?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        container
            ?.querySelector<HTMLElement>('input:not([type="hidden"]), select, textarea')
            ?.focus({ preventScroll: true });
    };
    return (
        <div
            ref={errorRef}
            tabIndex={-1}
            role="alert"
            className="mb-8 rounded-xl border border-red-200 bg-red-50 p-5 text-sm text-red-800 focus:outline-2 focus:outline-red-600"
        >
            {mutation.isError && (
                <p className="mb-2 font-semibold">
                    {__('Registration could not be completed', 'iarf-network')}
                </p>
            )}
            <p>
                {getCodedErrorMessage(
                    mutation.error,
                    registrationSubmitFallback(mutation.error),
                    registrationSubmitSentences(),
                )}
            </p>
            {Object.keys(errors).length > 0 && (
                <ul className="mt-3 list-disc space-y-2 pl-5">
                    {Object.entries(errors).map(([id, message]) => (
                        <li key={id}>
                            <a
                                href={`#${formId}-${id}`}
                                onClick={(event) => {
                                    event.preventDefault();
                                    focus(id);
                                }}
                                className="underline underline-offset-2"
                            >
                                {form?.sections
                                    .flatMap((section) => section.items)
                                    .find((field) => field.id === id)?.label ??
                                    __('Registration', 'iarf-network')}
                                : {message}
                            </a>
                        </li>
                    ))}
                </ul>
            )}
            {conflict && (
                <div className="mt-4 space-y-3">
                    <p>
                        {__(
                            'The form changed. Your entries are still here. Reload the form before submitting.',
                            'iarf-network',
                        )}
                    </p>
                    <button
                        type="button"
                        disabled={mutation.isPending || reloading}
                        onClick={() => void reload()}
                        className="font-semibold underline"
                    >
                        {reloading
                            ? __('Reloading form…', 'iarf-network')
                            : __('Reload registration form', 'iarf-network')}
                    </button>
                    {reloadError && <p>{reloadError}</p>}
                </div>
            )}
            {attempt && !conflict && !terminal && (
                <div className="mt-4 space-y-3">
                    <p>
                        {__(
                            'Your request has been kept. Retry it to check the result and continue safely.',
                            'iarf-network',
                        )}
                    </p>
                    <button
                        type="button"
                        disabled={mutation.isPending}
                        onClick={retry}
                        className="font-semibold underline"
                    >
                        {__('Retry registration', 'iarf-network')}
                    </button>
                </div>
            )}
        </div>
    );
}
