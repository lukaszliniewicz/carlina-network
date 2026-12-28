import client from './client';

/** A post and a reply are both an activity; the server says which of the two a case is about. */
export type ReportKind = 'activity' | 'message' | 'member';
export type ReportReason = 'danger' | 'abuse' | 'privacy' | 'spam' | 'other';

export interface ReportPerson {
    id: number;
    name: string;
    slug: string;
}

/** Everything that was reported about one thing, decided together. */
export interface ReportCase {
    id: number;
    kind: ReportKind;
    object_id: number;
    type: 'post' | 'reply' | 'message' | 'member';
    state: 'open' | 'dismissed' | 'removed' | 'gone';
    /** The text as it was when it was reported. Empty for a member. */
    words: string;
    /** The topic of a post, or the name of the file in a message. */
    context: string;
    /** The text there now differs from `words`. */
    changed: boolean;
    /** Empty for a message: the conversation stays closed. */
    link: string;
    /** Where an administrator can open the file of a reported message, for as long as the report is open. */
    file: string;
    group: { id: number; name: string; slug: string } | null;
    author: (ReportPerson & { avatar: string }) | null;
    can_remove: boolean;
    /** `reporter` is null for the people who run a group. */
    reports: Array<{
        id: number;
        reason: ReportReason;
        note: string;
        at: string;
        reporter: ReportPerson | null;
    }>;
    first_at: string;
    closed_by: { id: number; name: string } | null;
    closed_at: string | null;
}

export interface ReportPage {
    items: ReportCase[];
    total: number;
    page: number;
    total_pages: number;
    open_count: number;
}

export const sendReport = (report: {
    kind: ReportKind;
    id: number;
    reason: ReportReason;
    note: string;
}): Promise<{ success: true }> => client.post('iarf/v1/reports', report).then((res) => res.data);

export const getReports = (
    params: { state: 'open' | 'closed'; page: number },
    signal?: AbortSignal,
): Promise<ReportPage> =>
    client.get<ReportPage>('iarf/v1/reports', { params, signal }).then((res) => res.data);

export const getOpenReportCount = (signal?: AbortSignal): Promise<number> =>
    client.get<{ open: number }>('iarf/v1/reports/count', { signal }).then((res) => res.data.open);

export const decideReport = (
    id: number,
    decision: {
        decision: 'dismiss' | 'remove';
        /** The newest report the decision is based on. The server refuses when another has come in since. */
        latest: number;
        notify: boolean;
        message: string;
    },
): Promise<{ success: true; email_sent: boolean }> =>
    client.post(`iarf/v1/reports/${id}/decision`, decision).then((res) => res.data);
