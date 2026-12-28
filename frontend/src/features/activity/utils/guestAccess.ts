import api, { getSharedGroupTopicThread } from '@/api';
import { confirmDialog } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { createAskGuestAccess } from './guestAccessQuestion.ts';

/** The guest question as the discussion composer and the reply forms all ask it. */
export const askGuestAccess = createAskGuestAccess({
    api: { get: (url, config) => api.get(url, config) },
    getSharedGroupTopicThread,
    confirm: confirmDialog,
    translate: { __, sprintf },
});

export {
    answerReplyGuestQuestion,
    refreshTopicGuests,
    topicGuestsQueryKey,
} from './guestAccessQuestion.ts';
