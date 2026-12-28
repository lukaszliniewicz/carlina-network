import client from './client';

export interface SchedulerPollOptionDetails {
    value: string;
    label: string;
    start_at: string;
    timezone: string;
    date_only: boolean;
}

export type SchedulerPollOption = string | SchedulerPollOptionDetails;

export interface SchedulerPollSettings {
    require_login: boolean;
    allow_vote_editing: boolean;
    timezone: string;
    duration_minutes: number;
}

export interface SchedulerPollResponse {
    response_id: number;
    user_id?: number;
    /** Left out for a viewer without an approved account. */
    participant_name?: string;
    selected_options: string[];
    none_available?: boolean;
    created_at?: string;
}

export interface SchedulerPollWarning {
    code: string;
    message: string;
}

export type SchedulerPollCompletionEffect = 'zoom' | 'activity' | 'calendar' | 'notification';
export type SchedulerPollCompletionEffectStatus =
    'queued' | 'running' | 'succeeded' | 'retryable' | 'dead_letter' | 'cancelled';

export interface SchedulerPollCompletionEffectState {
    effect: SchedulerPollCompletionEffect;
    status: SchedulerPollCompletionEffectStatus;
    requested: boolean;
    attempts: number;
    next_attempt_at?: string | null;
    error?: string | null;
    retry_eligible?: boolean;
}

export interface SchedulerPollCompletion {
    status: 'not_requested' | 'processing' | 'completed' | 'needs_attention';
    effects: SchedulerPollCompletionEffectState[];
}

export interface SchedulerPoll {
    id: number;
    poll_id: number;
    title: string;
    description?: string;
    poll_options: SchedulerPollOption[];
    options_revision?: string;
    settings?: Partial<SchedulerPollSettings>;
    responses?: SchedulerPollResponse[];
    current_user_response?: SchedulerPollResponse | null;
    bp_group_id?: number;
    meeting_id?: number;
    timezone?: string;
    slug?: string;
    token?: string;
    status?: 'open' | 'called' | 'closed';
    selected_option?: string;
    selected_start_at?: string;
    created_by?: number;
    created_at?: string;
    updated_at?: string;
    activity_id?: number;
    response_count?: number;
    /** In a group's list: whether the reader has answered. */
    has_answered?: boolean;
    guest_link?: string;
    warnings?: SchedulerPollWarning[];
    completion?: SchedulerPollCompletion;
}

export interface SchedulerPollInput {
    title: string;
    description?: string;
    poll_options: SchedulerPollOption[];
    bp_group_id?: number | null;
    meeting_id?: number;
    settings?: Partial<SchedulerPollSettings>;
    publish_activity?: boolean;
}

export interface SchedulerPollResponseInput {
    participant_name: string;
    participant_key: string;
    selected_options: string[];
    none_available?: boolean;
    expected_options_revision?: string;
}

export interface DeleteSchedulerPollResponse {
    success: boolean;
}

export interface CallSchedulerPollDateOptions {
    generate_zoom?: boolean;
    send_schedule_notification?: boolean;
    announcement?: string;
    notification_subject?: string;
}

export interface RescheduleSchedulerPollInput {
    poll_options: SchedulerPollOption[];
    announcement?: string;
    send_notifications?: boolean;
    notification_occurrence_key?: string;
    notification_subject?: string;
}

// External Scheduler (Group Date Polls)
export const getSchedulerPolls = (groupId: number): Promise<SchedulerPoll[]> =>
    client.get<SchedulerPoll[]>(`iarf/v1/groups/${groupId}/polls`).then((res) => res.data);

export const getSchedulerPoll = (id: number, participantKey?: string): Promise<SchedulerPoll> =>
    client
        .get<SchedulerPoll>(`iarf-polls/v1/polls/${id}`, {
            params: { participant_key: participantKey || '' },
        })
        .then((res) => res.data);

export const createSchedulerPoll = (data: SchedulerPollInput): Promise<SchedulerPoll> =>
    client.post<SchedulerPoll>('iarf-polls/v1/polls', data).then((res) => res.data);

export const updateSchedulerPoll = (
    id: number,
    data: Partial<SchedulerPollInput>,
): Promise<SchedulerPoll> =>
    client.put<SchedulerPoll>(`iarf-polls/v1/polls/${id}`, data).then((res) => res.data);

export const deleteSchedulerPoll = (id: number): Promise<DeleteSchedulerPollResponse> =>
    client.delete<DeleteSchedulerPollResponse>(`iarf-polls/v1/polls/${id}`).then((res) => res.data);

export const submitSchedulerResponse = (
    pollId: number,
    data: SchedulerPollResponseInput,
): Promise<SchedulerPoll> =>
    client
        .post<SchedulerPoll>(`iarf-polls/v1/polls/${pollId}/responses`, data)
        .then((res) => res.data);

export const deleteSchedulerResponse = (
    pollId: number,
    responseId: number,
): Promise<DeleteSchedulerPollResponse> =>
    client
        .delete<DeleteSchedulerPollResponse>(
            `iarf-polls/v1/polls/${pollId}/responses/${responseId}`,
        )
        .then((res) => res.data);

export const callSchedulerPollDate = (
    pollId: number,
    optionValue: string,
    options: CallSchedulerPollDateOptions = {},
): Promise<SchedulerPoll> =>
    client
        .post<SchedulerPoll>(`iarf-polls/v1/polls/${pollId}/call-date`, {
            option_value: optionValue,
            ...options,
        })
        .then((res) => res.data);

export const rescheduleSchedulerPoll = (
    pollId: number,
    data: RescheduleSchedulerPollInput,
): Promise<SchedulerPoll> =>
    client
        .post<SchedulerPoll>(`iarf-polls/v1/polls/${pollId}/reschedule`, data)
        .then((res) => res.data);

export const retrySchedulerPollCompletion = (
    pollId: number,
    effects: SchedulerPollCompletionEffect[] = [],
): Promise<SchedulerPoll> =>
    client
        .post<SchedulerPoll>(`iarf-polls/v1/polls/${pollId}/completion/retry`, { effects })
        .then((res) => res.data);

/**
 * The words before a guest's token are decoration, and the token alone opens the poll. Links sent
 * earlier can carry words in another script, which the route does not take.
 */
const guestPollPath = (slug: string, token: string): string =>
    `iarf-polls/v1/public/${/^[a-zA-Z0-9_-]+$/.test(slug) ? slug : 'poll'}/${token}`;

export const getPublicSchedulerPoll = (
    slug: string,
    token: string,
    participantKey?: string,
): Promise<SchedulerPoll> =>
    client
        .get<SchedulerPoll>(guestPollPath(slug, token), {
            params: { participant_key: participantKey || '' },
        })
        .then((res) => res.data);

export const submitPublicSchedulerResponse = (
    slug: string,
    token: string,
    data: SchedulerPollResponseInput,
): Promise<SchedulerPoll> =>
    client
        .post<SchedulerPoll>(`${guestPollPath(slug, token)}/responses`, data)
        .then((res) => res.data);
