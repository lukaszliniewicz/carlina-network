import { useId } from 'react';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkName } from '@/shared/utils/networkIdentity';
import {
    RegistrationAvailability,
    RegistrationOutcome,
} from '../registration/RegistrationAvailability';
import RegistrationFeedback from '../registration/RegistrationFeedback';
import RegistrationForm from '../registration/RegistrationForm';
import { useRegistrationFlow } from '../registration/useRegistrationFlow';
import GoogleSignIn from '../identity/GoogleSignIn';
import { getGuideUrl } from '@/shared/navigation/guideUrl';

export default function Register() {
    const guideUrl = getGuideUrl();
    const flow = useRegistrationFlow();
    const formId = useId();
    if (flow.success)
        return (
            <RegistrationOutcome
                approvalMode={flow.approvalMode}
                emailSent={flow.emailSent}
                waitingMessage={flow.waitingMessage}
            />
        );
    if (flow.schema.isPending || !flow.form)
        return (
            <RegistrationAvailability
                loading={flow.schema.isPending}
                error={flow.schema.error}
                retry={() => void flow.schema.refetch()}
            />
        );
    return (
        <>
            <RegistrationForm
                schema={flow.form}
                answers={flow.answers}
                state={flow.state}
                formId={formId}
                errors={flow.errors}
                disabled={flow.locked}
                submit={flow.submit}
                submitting={flow.mutation.isPending}
                guard={flow.guard}
                onGuardChange={flow.setGuard}
                challengeRef={flow.challengeRef}
                language={flow.language}
                onLanguageChange={flow.setLanguage}
                feedback={<RegistrationFeedback {...flow} formId={formId} />}
                introduction={
                    <>
                        {guideUrl && (
                            <p className="text-sm text-gray-600">
                                {sprintf(
                                    /* translators: %s: name of the network. */
                                    __('New to the %s?', 'iarf-network'),
                                    networkName(),
                                )}{' '}
                                <a
                                    href={guideUrl}
                                    className="font-bold text-primary hover:underline"
                                >
                                    {__('See how it works', 'iarf-network')}
                                </a>
                            </p>
                        )}
                        <GoogleSignIn intent="signup">
                            <p className="text-sm text-gray-600">
                                {__(
                                    'Or create your account with an email address and password.',
                                    'iarf-network',
                                )}
                            </p>
                        </GoogleSignIn>
                    </>
                }
                onChange={(id, value) => {
                    flow.setAnswers((current) => ({ ...current, [id]: value }));
                    flow.setErrors((current) => {
                        const next = { ...current };
                        delete next[id];
                        return next;
                    });
                }}
            />
            {flow.form.privacy_policy_url && (
                <p className="text-sm text-gray-600">
                    <a
                        href={flow.form.privacy_policy_url}
                        className="text-primary font-bold hover:underline"
                    >
                        {__('Privacy policy', 'iarf-network')}
                    </a>
                </p>
            )}
        </>
    );
}
