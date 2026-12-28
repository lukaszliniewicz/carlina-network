import axios, { type AxiosError } from 'axios';
import { getApiFailure } from '@/api/client';
import { __ } from '@/shared/i18n/wordpress';

type ApiErrorPayload = {
    code?: string;
    message?: string;
};

/** What failed, as a sentence of its own, so that another can follow it. */
const asSentence = (text: string) => (/[\p{L}\p{N}\p{M}”»"')]$/u.test(text) ? `${text}.` : text);

/**
 * A message the server wrote for the reader. WordPress's own answer to a crash, and any with
 * markup, is not, so it is left out.
 */
const readableServerMessage = (error: AxiosError<ApiErrorPayload>): string | undefined => {
    const { code, message } = error.response?.data ?? {};
    if (typeof message !== 'string' || !message.trim()) return undefined;
    if (code === 'internal_server_error' || /<\/?[a-z][^>]*>/i.test(message)) return undefined;
    return message;
};

export const getApiErrorMessage = (error: unknown, fallback: string): string => {
    if (axios.isAxiosError<ApiErrorPayload>(error)) {
        const serverMessage = readableServerMessage(error);
        if (serverMessage) return serverMessage;
        const failure = getApiFailure(error);
        if (failure.kind === 'timeout') {
            return `${asSentence(fallback)} ${__('The request timed out before the server answered. Check the current upload or publication status before retrying a write; it may already have completed.', 'iarf-network')}`;
        }
        if (failure.kind === 'offline') {
            return `${asSentence(fallback)} ${__('Check the network connection and retry.', 'iarf-network')}`;
        }
        return `${asSentence(fallback)} ${__('Please try again.', 'iarf-network')}`;
    }
    if (error instanceof Error) {
        return error.message || fallback;
    }
    return fallback;
};

export const getApiErrorStatus = (error: unknown): number | undefined =>
    axios.isAxiosError(error) ? error.response?.status : undefined;

/** The error's `code` from a WordPress REST answer, such as `course_revision_conflict`. */
export const getApiErrorCode = (error: unknown): string | undefined => {
    if (!axios.isAxiosError<{ code?: unknown }>(error)) return undefined;
    const code = error.response?.data?.code;
    return typeof code === 'string' ? code : undefined;
};

/**
 * The screen's own sentence for each refusal it knows by code. Any other refusal from the server gets the
 * screen's fallback, not the server's text, which is English; a connection that failed keeps its advice.
 */
export const getCodedErrorMessage = (
    error: unknown,
    fallback: string,
    sentences: Readonly<Record<string, string>>,
): string => {
    const code = getApiErrorCode(error);
    if (code !== undefined && Object.prototype.hasOwnProperty.call(sentences, code)) {
        return sentences[code];
    }
    if (axios.isAxiosError(error) && error.response) return fallback;
    return getApiErrorMessage(error, fallback);
};
