import { Button } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';

/** Says which tag the feed is filtered by, so that a short list is not taken for a missing one. */
export default function ActivityTagNotice({ tag, onClear }: { tag: string; onClear: () => void }) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-3 bg-white p-2 rounded-xl border border-gray-200 shadow-sm mb-4">
            <p className="px-2 text-sm font-bold text-gray-900">
                {sprintf(
                    /* translators: %s: a tag the feed is filtered by, shown with its # sign. */
                    __('Showing posts tagged %s.', 'iarf-network'),
                    `#${tag}`,
                )}
            </p>
            <Button variant="outline" onClick={onClear}>
                {__('Clear', 'iarf-network')}
            </Button>
        </div>
    );
}
