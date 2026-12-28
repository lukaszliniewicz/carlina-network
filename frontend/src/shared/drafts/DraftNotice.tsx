import { formatDateTime } from '@/shared/i18n';
import { __ } from '@/shared/i18n/wordpress';

type DraftNoticeProps = {
    keptAt: number;
    onDiscard: () => void;
    className?: string;
};

/** Says that the text in the editor is one the member wrote earlier, and offers an empty start. */
export default function DraftNotice({ keptAt, onDiscard, className = '' }: DraftNoticeProps) {
    return (
        <p
            className={`flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-gray-600 ${className}`}
            role="status"
        >
            <span>
                {__('Kept on this device', 'iarf-network')}
                {', '}
                <time dateTime={new Date(keptAt).toISOString()}>{formatDateTime(keptAt)}</time>
            </span>
            <button
                type="button"
                className="min-h-11 font-semibold text-primary underline-offset-2 hover:underline sm:min-h-0"
                onClick={onDiscard}
            >
                {__('Discard draft', 'iarf-network')}
            </button>
        </p>
    );
}
