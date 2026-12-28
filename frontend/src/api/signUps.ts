import client from './client';
import type { AdminSuccessResponse } from './admin';
import type { XProfileGroup } from './members';

/** Somebody who has signed up and waits for an answer. */
export interface SignUp {
    id: number;
    name: string;
    email: string;
    registered: string;
    address_state: 'unconfirmed' | 'confirmed' | '';
}
export interface SignUpPage {
    people: SignUp[];
    total: number;
    page: number;
    total_pages: number;
}
export interface SignUpAnswers extends SignUp {
    /** Only the answers every member would see. */
    xprofile_groups: XProfileGroup[];
    /** Names of the answers the person keeps from other members. */
    kept_private: string[];
}

export const getSignUps = (page: number, signal?: AbortSignal): Promise<SignUpPage> =>
    client
        .get<SignUpPage>('iarf/v1/sign-ups', { params: { page }, signal })
        .then((res) => res.data);

export const getSignUp = (id: number, signal?: AbortSignal): Promise<SignUpAnswers> =>
    client.get<SignUpAnswers>(`iarf/v1/sign-ups/${id}`, { signal }).then((res) => res.data);

export const decideSignUp = (
    id: number,
    decision: 'approve' | 'reject',
): Promise<AdminSuccessResponse> =>
    client.post<AdminSuccessResponse>(`iarf/v1/sign-ups/${id}/${decision}`).then((res) => res.data);
