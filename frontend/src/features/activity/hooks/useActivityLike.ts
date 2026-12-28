import { useCallback } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import api from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { Activity } from '@/types';
import { pressLike } from '../utils/activityUpdates';
import useActivityTranslationLanguage from './useActivityTranslationLanguage';

/** The like button of a post or a reply: it changes at once and the request follows in the background. */
export default function useActivityLike(activity: Activity, rootId: number): () => void {
    const queryClient = useQueryClient();
    const translationLanguage = useActivityTranslationLanguage();
    const { id, favorited, favorite_count: favoriteCount } = activity;
    return useCallback(
        () =>
            pressLike(
                {
                    client: api,
                    queryClient,
                    onFailure: (error) =>
                        toast.error(
                            getApiErrorMessage(
                                error,
                                /* translators: Shown when a like on an activity post could not be saved. */
                                __('Your like was not saved.', 'iarf-network'),
                            ),
                        ),
                },
                {
                    activityId: id,
                    rootId,
                    translationLanguage,
                    current: { favorited, favorite_count: favoriteCount },
                },
            ),
        [id, favorited, favoriteCount, queryClient, rootId, translationLanguage],
    );
}
