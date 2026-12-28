import SafeHtml from '@/shared/components/SafeHtml';
import { __ } from '@/shared/i18n/wordpress';
import type { Text } from './translationDraft';

/**
 * Two people changed the same place. Both versions stand side by side until one is chosen;
 * what only one of them changed is kept whichever it is.
 */
export default function ConflictNotice({
    heading,
    mine,
    theirs,
    fields,
    choose,
}: {
    heading: string;
    mine: Text;
    theirs: Text;
    fields: (keyof Text)[];
    choose: (prefer: 'mine' | 'theirs') => void;
}) {
    const versions = [
        { label: __('Your version', 'iarf-network'), text: mine },
        { label: __('Their version', 'iarf-network'), text: theirs },
    ];
    return (
        <div
            role="alert"
            tabIndex={-1}
            aria-label={heading}
            className="border-b border-amber-300 bg-amber-50 p-4 text-sm text-gray-900 lg:px-6"
        >
            <p className="font-bold">
                {heading}:{' '}
                {__(
                    'Someone else saved this while you were writing. Choose the version to keep.',
                    'iarf-network',
                )}
            </p>
            <div className="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
                {versions.map(({ label, text }) => (
                    <section
                        key={label}
                        aria-label={label}
                        className="max-h-60 overflow-y-auto rounded-lg border border-amber-200 bg-white p-3"
                    >
                        <p className="mb-1 text-xs font-bold text-gray-500">{label}</p>
                        {fields.includes('title') && <p className="font-medium">{text.title}</p>}
                        {fields.includes('description') && (
                            <SafeHtml
                                className="prose prose-sm max-w-none"
                                html={text.description}
                            />
                        )}
                        {fields.includes('reviewNotes') && <p>{text.reviewNotes}</p>}
                    </section>
                ))}
            </div>
            <div className="mt-3 flex flex-wrap gap-2">
                <button
                    type="button"
                    onClick={() => choose('mine')}
                    className="rounded-lg bg-primary px-3 py-2 text-sm font-bold text-white"
                >
                    {__('Keep my version', 'iarf-network')}
                </button>
                <button
                    type="button"
                    onClick={() => choose('theirs')}
                    className="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-gray-700"
                >
                    {__('Use their version', 'iarf-network')}
                </button>
            </div>
        </div>
    );
}
