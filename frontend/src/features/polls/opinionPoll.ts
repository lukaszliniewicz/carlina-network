export const MAX_OPINION_POLL_OPTIONS = 100;
export const MAX_OPINION_POLL_TEXT_LENGTH = 500;

export interface PreparedOpinionPoll {
    question: string;
    options: string[];
    duplicateOptions: string[];
    oversizedOptions: string[];
}

export function prepareOpinionPoll(question: string, rawOptions: string[]): PreparedOpinionPoll {
    const options: string[] = [];
    const duplicateOptions: string[] = [];
    const oversizedOptions: string[] = [];
    const seen = new Set<string>();

    rawOptions.forEach((rawOption) => {
        const option = rawOption.trim();
        if (!option) return;
        if (option.length > MAX_OPINION_POLL_TEXT_LENGTH) oversizedOptions.push(option);
        if (seen.has(option)) {
            if (!duplicateOptions.includes(option)) duplicateOptions.push(option);
            return;
        }
        seen.add(option);
        options.push(option);
    });

    return {
        question: question.trim(),
        options,
        duplicateOptions,
        oversizedOptions,
    };
}

/** The poll object a composer posts: the prepared question and options, and the form's poll settings. */
export function opinionPollRequest(
    poll: Pick<PreparedOpinionPoll, 'question' | 'options'>,
    settings: {
        is_anonymous: boolean;
        is_multiple: boolean;
        max_choices: unknown;
        allow_vote_change: boolean;
    },
) {
    return {
        question: poll.question,
        options: poll.options,
        is_anonymous: settings.is_anonymous,
        is_multiple: settings.is_multiple,
        max_choices: settings.is_multiple ? parseInt(String(settings.max_choices), 10) || 0 : 0,
        allow_vote_change: settings.is_anonymous ? false : settings.allow_vote_change,
    };
}
