import { lazy, Suspense, useId } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import { meetingPostEditorValue, meetingPostIsValid } from './meetingPostContent';

const RichTextEditor = lazy(() => import('@/shared/components/RichTextEditor'));

export function MeetingPostEditor({
    value,
    onChange,
    disabled = false,
}: {
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
}) {
    const labelId = useId();
    return (
        <div role="group" aria-labelledby={labelId} className="min-w-0 space-y-2">
            <p id={labelId} className="text-sm font-bold text-meeting-body">
                {__('Post text', 'iarf-network')}
            </p>
            <p className="text-xs text-meeting-muted">
                {__(
                    'Shown above the meeting card and in future meeting notifications.',
                    'iarf-network',
                )}
            </p>
            <div inert={disabled || undefined}>
                <Suspense
                    fallback={
                        <p role="status" className="min-h-[150px] text-sm text-meeting-muted">
                            {__('Loading editor…', 'iarf-network')}
                        </p>
                    }
                >
                    <RichTextEditor
                        value={meetingPostEditorValue(value)}
                        onChange={onChange}
                        placeholder={__('Post text', 'iarf-network')}
                        minHeightClass="min-h-[150px]"
                    />
                </Suspense>
            </div>
            {!meetingPostIsValid(value) && (
                <p role="alert" className="text-sm text-red-700">
                    {__(
                        'Post text must be 5,000 characters or fewer, including formatting.',
                        'iarf-network',
                    )}
                </p>
            )}
        </div>
    );
}
