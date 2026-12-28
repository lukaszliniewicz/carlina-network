import { useEffect, useRef, useState, type FormEvent } from 'react';
import axios from 'axios';
import { useMutation, useQuery } from '@tanstack/react-query';
import { getRegistrationSchema, submitRegistration } from '@/api/profileManagement';
import {
    fieldHasValue,
    registrationFieldState,
    visibleRegistrationAnswers,
} from '@/features/directory/fields/registrationFieldState';
import type { FieldValue } from '@/features/directory/fields/schema';
import { getCodedErrorMessage } from '@/shared/utils/errors';
import { announceChallenge, challengeAnswers } from './registrationChallenge';
import { registrationFieldSentence, registrationSubmitSentences } from './registrationMessages';
import { __ } from '@/shared/i18n/wordpress';
import { ROUTE_PREFIX } from '@/shared/navigation/routePrefix';
import { accountLanguageForPage, accountLanguagesFromSettings } from './accountLanguages';

// The site's one password minimum. A form published with six characters is read as this minimum.
const REGISTRATION_PASSWORD_MINIMUM = 8;

type Submission = {
    key: string;
    body: {
        schema_revision: string;
        answers: Record<string, FieldValue>;
        iarf_registration_guard: string;
        challenge?: Record<string, string>;
        language: string;
    };
};
type RegistrationError = {
    code?: string;
    message?: string;
    data?: { errors?: Record<string, string>; codes?: Record<string, string> };
};

export function useRegistrationFlow() {
    const schema = useQuery({
        queryKey: ['registration-schema', ROUTE_PREFIX],
        queryFn: ({ signal }) => getRegistrationSchema(signal, ROUTE_PREFIX),
        staleTime: 60_000,
        retry: false,
        refetchOnWindowFocus: false,
    });
    const [answers, setAnswers] = useState<Record<string, FieldValue>>({});
    const [guard, setGuard] = useState('');
    const [language, setLanguage] = useState(() =>
        accountLanguageForPage(
            accountLanguagesFromSettings(window.IARF_Settings),
            ROUTE_PREFIX,
            typeof document === 'undefined' ? '' : document.documentElement.lang,
        ),
    );
    const [attempt, setAttempt] = useState<Submission | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [success, setSuccess] = useState(false);
    const [approvalMode, setApprovalMode] = useState<'manual' | 'automatic'>('manual');
    const [waitingMessage, setWaitingMessage] = useState('');
    const [emailSent, setEmailSent] = useState<boolean | undefined>();
    const [reloading, setReloading] = useState(false);
    const [reloadError, setReloadError] = useState('');
    const errorRef = useRef<HTMLDivElement>(null);
    const challengeRef = useRef<HTMLDivElement>(null);
    const pendingRef = useRef(false);
    const mutation = useMutation({
        mutationFn: async (submission: Submission) => {
            const result = await submitRegistration(submission.body, submission.key);
            if (!result.success)
                throw new Error(
                    __('Registration did not complete. Please retry your request.', 'iarf-network'),
                );
            return result;
        },
        onSuccess: (result) => {
            setApprovalMode(result.approval_mode ?? 'manual');
            setWaitingMessage(result.address_confirmation ? (result.message ?? '') : '');
            setEmailSent(result.email_sent);
            setSuccess(true);
            setAnswers({});
            setAttempt(null);
            window.scrollTo({ top: 0 });
        },
        onError: (error: unknown) => {
            const payload = axios.isAxiosError<RegistrationError>(error)
                ? error.response?.data
                : undefined;
            // The app's own sentence for each field's code; the server's English is not shown.
            const codes = payload?.data?.codes ?? {};
            setErrors(
                Object.fromEntries(
                    Object.keys(payload?.data?.errors ?? {}).map((id) => [
                        id,
                        registrationFieldSentence(codes[id]),
                    ]),
                ),
            );
            if (axios.isAxiosError(error) && error.response?.status === 400) {
                setAttempt(null);
                announceChallenge(challengeRef.current, 'again');
            }
        },
        onSettled: () => {
            pendingRef.current = false;
        },
    });
    const payload = axios.isAxiosError<RegistrationError>(mutation.error)
        ? mutation.error.response?.data
        : undefined;
    useEffect(() => {
        if (mutation.error) errorRef.current?.focus();
    }, [mutation.error]);
    const conflict = payload?.code === 'registration_attempt_conflict';
    const terminal =
        payload?.code === 'registration_incomplete' || payload?.code === 'registration_logged_in';
    const locked = mutation.isPending || attempt !== null || reloading;
    const form = schema.data;
    const state = form
        ? registrationFieldState(form, answers)
        : {
              visible: new Set<string>(),
              required: new Set<string>(),
              excludedChoices: {},
              selectionErrors: {},
          };

    const send = (submission: Submission) => {
        if (pendingRef.current) return;
        pendingRef.current = true;
        setErrors({});
        mutation.mutate(submission);
    };
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!form || locked) return;
        // Length and equality are checked here as well as by the server, so the sentence is the app's and no request is sent.
        const fields = form.sections.flatMap((section) => section.items);
        const account = (key: string) =>
            fields.find(
                (item) => item.kind === 'account' && item.key === key && state.visible.has(item.id),
            );
        const password = account('password');
        const confirm = account('confirm_password');
        const passwordText = password ? String(answers[password.id] ?? '') : '';
        const confirmText = confirm ? String(answers[confirm.id] ?? '') : '';
        const checks: Record<string, string> = {};
        if (
            password &&
            passwordText !== '' &&
            Array.from(passwordText).length <
                Math.max(
                    REGISTRATION_PASSWORD_MINIMUM,
                    password.constraints.min_length ?? REGISTRATION_PASSWORD_MINIMUM,
                )
        )
            checks[password.id] = registrationFieldSentence('registration_password_short');
        if (password && confirm && confirmText !== '' && confirmText !== passwordText)
            checks[confirm.id] = registrationFieldSentence('registration_password_mismatch');
        const missing = {
            ...state.selectionErrors,
            ...checks,
            ...Object.fromEntries(
                [...state.required]
                    .filter((id) => !fieldHasValue(answers[id]))
                    .map((id) => [id, __('This field is required.', 'iarf-network')]),
            ),
        };
        if (Object.keys(missing).length) {
            setErrors(missing);
            window.requestAnimationFrame(() => errorRef.current?.focus());
            return;
        }
        const challenge = challengeAnswers(challengeRef.current);
        const submission = {
            key: crypto.randomUUID(),
            body: {
                schema_revision: form.revision,
                answers: visibleRegistrationAnswers(form, structuredClone(answers)),
                iarf_registration_guard: guard,
                ...(challenge ? { challenge } : {}),
                language,
            },
        };
        setAttempt(submission);
        send(submission);
    };
    const reload = async () => {
        if (reloading) return;
        setReloading(true);
        setReloadError('');
        try {
            const previous = new Map(
                form?.sections.flatMap((section) =>
                    section.items.map((field) => [field.id, field] as const),
                ) ?? [],
            );
            const result = await schema.refetch();
            if (result.isError || !result.data) {
                setReloadError(
                    getCodedErrorMessage(
                        result.error,
                        __('The form could not be reloaded. Please try again.', 'iarf-network'),
                        registrationSubmitSentences(),
                    ),
                );
                return;
            }
            const keys = new Set(
                result.data.sections.flatMap((section) =>
                    section.items
                        .filter((field) => {
                            const old = previous.get(field.id);
                            return (
                                old?.kind === field.kind &&
                                old.key === field.key &&
                                old.value_kind === field.value_kind
                            );
                        })
                        .map((field) => field.id),
                ),
            );
            setAnswers((current) =>
                Object.fromEntries(Object.entries(current).filter(([id]) => keys.has(id))),
            );
            setAttempt(null);
            mutation.reset();
            setErrors({});
        } finally {
            setReloading(false);
        }
    };

    return {
        schema,
        form,
        answers,
        setAnswers,
        errors,
        setErrors,
        success,
        approvalMode,
        emailSent,
        waitingMessage,
        mutation,
        errorRef,
        conflict,
        terminal,
        attempt,
        locked,
        reloading,
        reloadError,
        state,
        guard,
        setGuard,
        challengeRef,
        language,
        setLanguage,
        submit,
        reload,
        retry: () => {
            if (attempt) send(attempt);
        },
    };
}

export type RegistrationFlow = ReturnType<typeof useRegistrationFlow>;
