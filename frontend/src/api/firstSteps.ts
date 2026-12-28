import client, { silentRequestConfig } from './client';

/** What a newly approved member has done of the three first steps. */
export interface FirstSteps {
    /** False once all three are done, the list is hidden, or the first month is over. */
    show: boolean;
    photo: boolean;
    /** Null on a site without groups. */
    groups: {
        /** The person has joined a group of their own choice. */
        done: boolean;
        /** The groups the site put them in when the account was approved. */
        joined: Array<{ id: number; name: string; link: string }>;
    } | null;
    email: { done: boolean; frequency: string };
}

export const FIRST_STEPS_KEY = ['first-steps'];

/** A 200 with anything else in it, such as the sign-in page of a hotel network, is a failed request. */
const stepsIn = ({ data }: { data: FirstSteps }): FirstSteps => {
    if (!data?.email || data.groups === undefined)
        throw new TypeError('The reply is not a list of steps.');
    return data;
};

const PATH = 'iarf/v1/members/me/first-steps';

export const getFirstSteps = (signal?: AbortSignal): Promise<FirstSteps> =>
    client.get<FirstSteps>(PATH, { signal, ...silentRequestConfig() }).then(stepsIn);

/** `email`: the person has seen the mail settings. `all`: they no longer want the list. */
export const markFirstStep = (done: 'email' | 'all'): Promise<FirstSteps> =>
    client.post<FirstSteps>(PATH, { done }, silentRequestConfig()).then(stepsIn);
