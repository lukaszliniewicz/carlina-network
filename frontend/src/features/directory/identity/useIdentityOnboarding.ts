import { useEffect, useRef, useState, type FormEvent } from 'react';
import axios from 'axios';
import { useMutation, useQuery } from '@tanstack/react-query';
import {
    getIdentitySession,
    getLocalCompletion,
    navigateIdentity,
    submitIdentityProfile,
    type IdentitySession,
    type IdentitySubmission,
} from '@/api/identity';
import type { FieldValue } from '../fields/schema';
import {
    fieldHasValue,
    registrationFieldState,
    visibleRegistrationAnswers,
} from '../fields/registrationFieldState';
import { __ } from '@/shared/i18n/wordpress';
import { registrationFieldSentence } from '../registration/registrationMessages';

type Failure = {
    code?: string;
    data?: { errors?: Record<string, string>; codes?: Record<string, string> };
};
export function useIdentityOnboarding() {
    const settings = window.IARF_Settings;
    const local = Number(settings?.user_id) > 0 && settings?.profile_completion_required === true;
    const session = useQuery({
        queryKey: ['identity-onboarding', local, settings?.user_id ?? 0],
        queryFn: async ({ signal }): Promise<IdentitySession> =>
            local
                ? {
                      ...(await getLocalCompletion(signal)),
                      phase: 'completion',
                      connected: true,
                      existing_account: false,
                      csrf_nonce: '',
                      identity: null,
                      approval_mode: null,
                  }
                : getIdentitySession(signal),
        retry: false,
        staleTime: Infinity,
        gcTime: 0,
        refetchOnWindowFocus: false,
    });
    const [edited, setEdited] = useState<Record<string, FieldValue> | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [attempt, setAttempt] = useState<IdentitySubmission | null>(null);
    const errorRef = useRef<HTMLDivElement>(null);
    const pendingRef = useRef(false);
    const data = session.data;
    const form = data?.schema;
    const answers = edited ?? data?.answers ?? {};
    const state = form
        ? registrationFieldState(form, answers)
        : {
              visible: new Set<string>(),
              required: new Set<string>(),
              excludedChoices: {},
              selectionErrors: {},
          };
    const operation = local ? 'local' : data?.phase === 'completion' ? 'complete' : 'enroll';
    const mutation = useMutation({
        mutationFn: (body: IdentitySubmission) =>
            submitIdentityProfile(operation, body, data?.csrf_nonce ?? ''),
        onSuccess: (result) => {
            setEdited(null);
            setAttempt(null);
            const home = `${settings?.base_path ?? ''}${settings?.app_root ?? '/network'}/`;
            navigateIdentity(result.redirect_url ?? home);
        },
        onError: (error: unknown) => {
            const payload = axios.isAxiosError<Failure>(error) ? error.response?.data : undefined;
            const items = form?.sections.flatMap((section) => section.items) ?? [];
            // The app's own sentence for each field's code; the server's English is not shown.
            const codes = payload?.data?.codes ?? {};
            setErrors(
                Object.fromEntries(
                    Object.keys(payload?.data?.errors ?? {}).map((key) => [
                        items.find((item) => item.key === key)?.id ?? key,
                        registrationFieldSentence(codes[key]),
                    ]),
                ),
            );
            if (axios.isAxiosError(error) && error.response?.status === 400) setAttempt(null);
        },
        onSettled: () => {
            pendingRef.current = false;
        },
        gcTime: 0,
    });
    const failure = axios.isAxiosError(mutation.error) ? mutation.error.response : undefined;
    const conflict = failure?.status === 409;
    const terminal = failure?.status === 401 || failure?.status === 403;
    const retained =
        data?.phase === 'submitting' && data.context_revision
            ? { answers: data.answers, context_revision: data.context_revision }
            : null;
    const retryBody = attempt ?? retained;
    const locked =
        mutation.isPending ||
        session.isFetching ||
        attempt !== null ||
        data?.phase === 'submitting' ||
        data?.phase === 'completing';
    useEffect(() => {
        if (mutation.error) errorRef.current?.focus();
    }, [mutation.error]);
    const send = (body: IdentitySubmission) => {
        if (pendingRef.current) return;
        pendingRef.current = true;
        setErrors({});
        mutation.mutate(body);
    };
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (locked || !data?.context_revision) return;
        const missing = {
            ...state.selectionErrors,
            ...Object.fromEntries(
                [...state.required]
                    .filter((id) => !fieldHasValue(answers[id]))
                    .map((id) => [id, __('This field is required.', 'iarf-network')]),
            ),
        };
        if (Object.keys(missing).length) {
            setErrors(missing);
            requestAnimationFrame(() => errorRef.current?.focus());
            return;
        }
        const body = {
            answers: form ? visibleRegistrationAnswers(form, structuredClone(answers)) : {},
            context_revision: data.context_revision,
        };
        setAttempt(body);
        send(body);
    };
    const reload = async (): Promise<'changed' | 'unchanged' | 'failed'> => {
        const result = await session.refetch();
        if (!result.data || result.isError) return 'failed';
        const previous = new Map(
            form?.sections.flatMap((section) =>
                section.items.map((item) => [item.id, item] as const),
            ) ?? [],
        );
        const ids = new Set(
            result.data.schema?.sections.flatMap((section) =>
                section.items
                    .filter((item) => {
                        const old = previous.get(item.id);
                        return old?.key === item.key && old.value_kind === item.value_kind;
                    })
                    .map((item) => item.id),
            ) ?? [],
        );
        setEdited(Object.fromEntries(Object.entries(answers).filter(([id]) => ids.has(id))));
        setAttempt(null);
        setErrors({});
        mutation.reset();
        return result.data.phase === data?.phase ? 'unchanged' : 'changed';
    };
    return {
        session,
        data,
        form,
        answers,
        state,
        errors,
        errorRef,
        mutation,
        attempt: retryBody,
        conflict,
        terminal,
        locked,
        local,
        submit,
        reload,
        retry: () => {
            if (retryBody) {
                setAttempt(retryBody);
                send(retryBody);
            }
        },
        change: (id: string, value: FieldValue) => {
            setEdited({ ...answers, [id]: value });
            setErrors((current) => {
                const next = { ...current };
                delete next[id];
                return next;
            });
        },
    };
}
