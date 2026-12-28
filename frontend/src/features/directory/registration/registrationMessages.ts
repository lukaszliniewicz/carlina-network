import axios from 'axios';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { profileFieldSentence } from '../fields/profileErrorMessages';

/**
 * The app's sentence for each field refusal code. The server sends the code beside its own English
 * sentence; the app shows its own, and a code it does not know gets the sentence for the task.
 */
export function registrationFieldSentence(code: string | undefined): string {
    switch (code) {
        case 'registration_answer_invalid':
            return __('Enter a valid value for this field.', 'iarf-network');
        case 'registration_answers_invalid':
            return __('This answer is invalid. Reload the form and try again.', 'iarf-network');
        case 'registration_field_required':
            return __('This field is required.', 'iarf-network');
        case 'registration_field_unavailable':
            return __(
                'This field is no longer part of the form. Reload the form to see the current fields.',
                'iarf-network',
            );
        case 'registration_choose_option':
            return __('Choose one of the options offered.', 'iarf-network');
        case 'registration_username_characters':
            return __(
                'Use only letters without accents, numbers, spaces and the symbols . _ - @ in your username.',
                'iarf-network',
            );
        case 'registration_username_length':
            return __('Use 60 characters or fewer for your username.', 'iarf-network');
        case 'registration_email_invalid':
            return __('Enter an email address such as name@example.org.', 'iarf-network');
        case 'registration_consent_required':
            return __('Tick this box to continue.', 'iarf-network');
        case 'registration_password_short':
            return __('Use at least 8 characters for your password.', 'iarf-network');
        case 'registration_password_invalid':
            return __('Choose a shorter password without control characters.', 'iarf-network');
        case 'registration_password_mismatch':
            return __(
                'The two passwords do not match. Type the same password in both boxes.',
                'iarf-network',
            );
        default:
            return code?.startsWith('profile_')
                ? profileFieldSentence(code)
                : __('Check this field and try again.', 'iarf-network');
    }
}

/** The rule for an account field, shown beside it before anyone submits. */
export function accountRuleSentence(key: string, minPasswordLength: number): string | null {
    if (key === 'username')
        return __(
            'Use letters without accents, numbers, spaces and the symbols . _ - @ only.',
            'iarf-network',
        );
    if (key === 'password')
        /* translators: %d: the least number of characters a password may have. */
        return sprintf(__('Use at least %d characters.', 'iarf-network'), minPasswordLength);
    return null;
}

/** The app's sentence for a whole-form refusal, by the code the server sent with it. */
export function registrationSubmitSentences(): Record<string, string> {
    const unavailable = __(
        'Registration is unavailable right now. Please try again in a moment.',
        'iarf-network',
    );
    const invalidRequest = __(
        'This registration request is no longer valid. Reload the form and try again.',
        'iarf-network',
    );
    return {
        registration_account_unavailable: __(
            'This username or email is already in use. Sign in instead, or use another username or email address.',
            'iarf-network',
        ),
        rate_limited: __(
            'Too many registration attempts. Wait a minute, then try again.',
            'iarf-network',
        ),
        registration_busy: __(
            'Another registration is being processed. Wait a moment, then try again.',
            'iarf-network',
        ),
        registration_attempt_conflict: __(
            'This registration has changed. Reload the form before trying again.',
            'iarf-network',
        ),
        registration_attempt_unavailable: unavailable,
        registration_values_unavailable: unavailable,
        registration_attempt_invalid: invalidRequest,
        registration_request_invalid: invalidRequest,
        registration_incomplete: __(
            'Registration did not finish, so your account is not ready to use. Contact the site administrator before trying again.',
            'iarf-network',
        ),
        registration_logged_in: __(
            'You are already signed in. Sign out before registering another account.',
            'iarf-network',
        ),
    };
}

/** What a failed submission says when the server sent no code the app knows. */
export function registrationSubmitFallback(error: unknown): string {
    // The sentence of the site's anti-spam tool, which knows what the person has to do.
    if (axios.isAxiosError<{ code?: string; message?: string }>(error)) {
        const refusal = error.response?.data;
        if (refusal?.code === 'registration_refused' && refusal.message) return refusal.message;
    }
    return axios.isAxiosError(error) && error.response?.status === 503
        ? __('Registration is unavailable right now. Please try again in a moment.', 'iarf-network')
        : __('Check the highlighted fields.', 'iarf-network');
}
