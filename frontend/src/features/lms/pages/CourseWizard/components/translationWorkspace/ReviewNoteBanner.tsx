import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

/** A draft's review note, above its translation, where the translator reads it before changing the text. */
export default function ReviewNoteBanner({ note }: { note: string }) {
    return (
        <div
            role="note"
            className="flex flex-none items-start gap-3 border-b border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950"
        >
            <Icon name="comments" className="mt-0.5 flex-none text-amber-600" />
            <div className="min-w-0 flex-1">
                <div className="font-bold">{__('Review notes', 'iarf-network')}</div>
                <p className="m-0 mt-1 whitespace-pre-wrap break-words">{note}</p>
                <p className="m-0 mt-1 text-xs text-amber-800">
                    {__(
                        'Read this before you change the translation. It stays here until the translation is sent again.',
                        'iarf-network',
                    )}
                </p>
            </div>
        </div>
    );
}
