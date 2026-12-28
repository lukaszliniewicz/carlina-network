import type { ActivityAttachment } from '@/types';

/** What tells one file of a post from another when they are drawn as a list. */
export const mediaIdentity = (media: ActivityAttachment): string =>
    String(
        media.id ||
            media.attachment_id ||
            media.viewer_url ||
            media.original_url ||
            media.url ||
            media.name ||
            'media',
    );
