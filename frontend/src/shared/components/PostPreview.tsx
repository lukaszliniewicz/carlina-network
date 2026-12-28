import { useState } from 'react';
import { Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import ActivityContent from '@/features/activity/components/ActivityContent';
import { processContent } from '@/features/activity/components/activityUtils';
import type { Activity, ActivityPostPayload } from '@/types';
import type { PostPollFormValues } from './postDraft';

export default function PostPreview({
    payload,
    poll,
}: {
    payload: ActivityPostPayload;
    poll?: PostPollFormValues;
}) {
    const settings = window.IARF_Settings;
    const [date] = useState(() => new Date().toISOString());
    const activity: Activity = {
        id: 0,
        action: '',
        type: 'activity_update',
        content: { rendered: payload.content },
        iarf_attachments: payload.attachments || [],
        date,
        user_id: settings?.user_id || 0,
    };
    return (
        <section
            aria-label={__('Post preview', 'iarf-network')}
            className="rounded-xl border border-gray-200 bg-white p-4 sm:p-6"
        >
            <div className="mb-4 flex items-center gap-3">
                {settings?.user_avatar && (
                    <img
                        src={settings.user_avatar}
                        alt=""
                        className="h-10 w-10 rounded-full object-cover"
                    />
                )}
                <div>
                    <div className="font-semibold text-gray-900">
                        {settings?.user_name || __('You', 'iarf-network')}
                    </div>
                    <div className="text-xs text-gray-500">
                        {__('Preview · not published yet', 'iarf-network')}
                    </div>
                </div>
            </div>
            {payload.iarf_topic_title && (
                <Heading as="h3" size="subsection" className="mb-3">
                    {payload.iarf_topic_title}
                </Heading>
            )}
            {poll && (
                <div className="mb-4 space-y-2 rounded-lg border border-gray-200 p-4">
                    <Heading as="h4" size="body" weight="bold">
                        {poll.question}
                    </Heading>
                    {poll.options
                        .filter((option) => option.value.trim())
                        .map((option) => (
                            <div
                                key={option.value}
                                className="rounded border border-gray-200 p-2 text-sm"
                            >
                                {option.value}
                            </div>
                        ))}
                    <p className="text-xs text-gray-500">
                        {poll.is_anonymous
                            ? __('Anonymous poll', 'iarf-network')
                            : __('Named votes', 'iarf-network')}{' '}
                        ·{' '}
                        {poll.is_multiple
                            ? __('Multiple selections', 'iarf-network')
                            : __('One selection', 'iarf-network')}
                    </p>
                </div>
            )}
            <ActivityContent
                item={activity}
                isLibraryItem={false}
                isRichType={false}
                processedContentBlocks={processContent(payload.content)}
                openLightbox={() => {}}
                imageStyle="full"
                ROOT={settings?.app_root || '/network'}
            />
            {!!payload.tags?.length && (
                <p className="mt-4 text-xs text-gray-500">
                    {payload.tags.map((tag) => `#${tag}`).join(' ')}
                </p>
            )}
        </section>
    );
}
