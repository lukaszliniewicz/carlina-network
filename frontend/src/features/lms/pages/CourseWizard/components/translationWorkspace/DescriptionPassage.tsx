import RichTextEditor from '@/shared/components/RichTextEditor';
import SafeHtml from '@/shared/components/SafeHtml';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { segmentKindLabel } from './translationPassages';

export type PassageSide = {
    language: string;
    direction: 'ltr' | 'rtl';
    editable: boolean;
};

/** One block of a description, in the source or in the translation. */
export default function DescriptionPassage({
    side,
    text,
    kind,
    number,
    itemName,
    html,
    onChange,
}: {
    side: 'source' | 'target';
    text: PassageSide;
    kind: string;
    number: number;
    /** The item being translated, for example "Session 3". */
    itemName: string;
    html: string;
    onChange: (html: string) => void;
}) {
    const source = side === 'source';
    return (
        <>
            <div
                className={`mb-2 flex items-center gap-2 text-[11px] font-bold uppercase tracking-wider ${source ? 'text-gray-500' : 'text-indigo-500'}`}
            >
                <span
                    className={`flex h-5 w-5 items-center justify-center rounded-full ${source ? 'bg-gray-200 text-gray-700' : 'bg-indigo-100 text-indigo-700'}`}
                >
                    {number}
                </span>
                {segmentKindLabel(kind)}
            </div>
            <div className="min-h-0 flex-1">
                {text.editable ? (
                    <RichTextEditor
                        pictures={false}
                        value={html}
                        onChange={onChange}
                        lang={text.language}
                        dir={text.direction}
                        ariaLabel={sprintf(
                            /* translators: 1: the item being translated (for example "Session 3"), 2: segment number. */
                            source
                                ? __('Source description, %1$s, segment %2$d', 'iarf-network')
                                : __('Translated description, %1$s, segment %2$d', 'iarf-network'),
                            itemName,
                            number,
                        )}
                        growWithContent
                        trailingNode={false}
                    />
                ) : (
                    <SafeHtml
                        lang={text.language}
                        dir={text.direction}
                        className={`prose h-full max-w-none rounded-lg border border-gray-200 p-4 ${source ? 'bg-white text-gray-700' : 'bg-gray-50 text-gray-600'}`}
                        html={
                            html ||
                            `<p>${source ? __('No source description.', 'iarf-network') : __('No translated description yet.', 'iarf-network')}</p>`
                        }
                    />
                )}
            </div>
        </>
    );
}
