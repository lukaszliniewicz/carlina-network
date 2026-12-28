import axios from 'axios';
import { getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { refusalMessage } from './contactRefusals';

interface ContactErrorPayload {
    code?: string;
    message?: string;
    data?: { status?: number; field?: string } & Record<string, unknown>;
}

export interface ContactFailure {
    status: number | undefined;
    code: string;
    field: string;
    message: string;
    /** The refusal's own data, such as the statement a member is asked to accept. */
    data: Record<string, unknown>;
}

/**
 * The server's own words, its code and the field it blames, from a failed contacts request. A few
 * codes read better in words of our own (see contactRefusals.ts).
 */
export function readContactFailure(error: unknown, fallback: string): ContactFailure {
    const payload = axios.isAxiosError<ContactErrorPayload>(error)
        ? error.response?.data
        : undefined;
    const code = typeof payload?.code === 'string' ? payload.code : '';
    return {
        status: getApiErrorStatus(error),
        code,
        field: typeof payload?.data?.field === 'string' ? payload.data.field : '',
        message: refusalMessage(code) ?? getApiErrorMessage(error, fallback),
        data: payload?.data && typeof payload.data === 'object' ? payload.data : {},
    };
}

/** The server said no to this member. What was loaded before may not stay on screen, as it does
 * when a reload fails for want of a connection. */
export const isRefused = (error: unknown): boolean =>
    [403, 404].includes(Number(getApiErrorStatus(error)));

/** Refusals that belong next to an audience picker rather than in a toast. */
export const AUDIENCE_REFUSALS = new Set([
    'contacts_restriction_excludes_you',
    'contacts_lead_cannot_see',
    'contacts_restriction_forbidden',
    'contacts_audience_invalid',
]);
