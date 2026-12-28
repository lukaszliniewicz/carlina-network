import type { PeopleAnswer, PersonAnswer } from '@/api/people';

/** The most people one request names. A longer list goes in several requests, one after another. */
const BATCH_SIZE = 100;

export interface BatchedAnswers {
    accepted: number;
    refused: PersonAnswer[];
    /** People no request reached, because one before them failed. */
    notAnswered: number;
    /** What stopped the list, if anything did. */
    failure: unknown;
}

/** Sends a list of people in batches, each once, and stops at the first request that fails. */
export async function answerInBatches(
    userIds: number[],
    send: (batch: number[]) => Promise<PeopleAnswer>,
    onProgress: (done: number) => void,
): Promise<BatchedAnswers> {
    const people = [...new Set(userIds)];
    const answers: PersonAnswer[] = [];
    let failure: unknown = null;
    for (let start = 0; start < people.length && !failure; start += BATCH_SIZE) {
        try {
            const { results } = await send(people.slice(start, start + BATCH_SIZE));
            answers.push(...results);
            onProgress(answers.length);
        } catch (error: unknown) {
            failure = error || new Error('The request failed.');
        }
    }
    const refused = answers.filter((person) => !person.ok);
    return {
        accepted: answers.length - refused.length,
        refused,
        notAnswered: people.length - answers.length,
        failure,
    };
}
