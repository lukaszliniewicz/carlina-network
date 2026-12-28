import { useMemo } from 'react';
import useDynamicAssets from '@/shared/hooks/useDynamicAssets';

const settings = window.IARF_Settings || {};

const LIBRARY_ACTIVITY_CARD_MARKERS = [
    'fl-bp-card',
    '[free-library-activity-card',
    '[free-library-comment-activity-card',
    'free-library-activity-card',
    'free-library-comment-activity-card',
];

const getRenderedContent = (value: unknown): string => {
    if (!value) return '';
    if (typeof value === 'string') return value;
    if (typeof value === 'object' && value !== null && 'rendered' in value) {
        const rendered = (value as { rendered?: unknown }).rendered;
        return typeof rendered === 'string' ? rendered : '';
    }
    return '';
};

const isRecord = (value: unknown): value is Record<string, unknown> =>
    typeof value === 'object' && value !== null;

export const activityNeedsLibraryCardStyles = (activity: unknown): boolean => {
    if (!isRecord(activity)) return false;

    const haystacks = [getRenderedContent(activity.content), getRenderedContent(activity.action)];

    if (
        haystacks.some((html) =>
            LIBRARY_ACTIVITY_CARD_MARKERS.some((marker) => html.includes(marker)),
        )
    ) {
        return true;
    }

    const comments = Array.isArray(activity.comments) ? activity.comments : [];
    if (comments.some(activityNeedsLibraryCardStyles)) {
        return true;
    }

    const shared = activity.shared_activity;
    if (Array.isArray(shared)) {
        return shared.some(activityNeedsLibraryCardStyles);
    }

    return activityNeedsLibraryCardStyles(shared);
};

export default function useActivityCardAssets(activity: unknown): void {
    const needsLibraryActivityCss = useMemo(
        () => activityNeedsLibraryCardStyles(activity),
        [activity],
    );
    const libraryActivityCssUrl =
        settings.free_library_activity_css_url ||
        '/wp-content/plugins/free-library/assets/css/free-library-activity.css';

    const assets = useMemo(() => {
        if (!needsLibraryActivityCss || !libraryActivityCssUrl) return null;

        return {
            css: [
                {
                    id: 'free-library-activity',
                    src: libraryActivityCssUrl,
                },
            ],
        };
    }, [libraryActivityCssUrl, needsLibraryActivityCss]);

    useDynamicAssets(assets);
}
