import React from 'react';
import { YOUTUBE_DESCRIPTION_MAX_LENGTH, YOUTUBE_TITLE_MAX_LENGTH } from './youtubeMetadata';
import { __ } from '@/shared/i18n/wordpress';

interface YouTubeMetadataFieldsProps {
    title: string;
    description: string;
    onTitleChange: (value: string) => void;
    onDescriptionChange: (value: string) => void;
    disabled?: boolean;
    compact?: boolean;
}

export default function YouTubeMetadataFields({
    title,
    description,
    onTitleChange,
    onDescriptionChange,
    disabled = false,
    compact = false,
}: YouTubeMetadataFieldsProps) {
    return (
        <fieldset
            className={`rounded-lg border border-gray-200 bg-gray-50 ${compact ? 'p-2.5' : 'p-3'}`}
        >
            <legend className="px-1 text-[11px] font-bold uppercase tracking-wide text-gray-700">
                {__('YouTube details', 'iarf-network')}
            </legend>
            <div className={compact ? 'space-y-2' : 'space-y-3'}>
                <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-600">
                    {__('Title', 'iarf-network')}
                    <input
                        value={title}
                        onChange={(event) => onTitleChange(event.target.value)}
                        maxLength={YOUTUBE_TITLE_MAX_LENGTH}
                        disabled={disabled}
                        className="mt-1 w-full rounded-md border border-gray-300 bg-white px-2.5 py-2 text-sm font-medium normal-case tracking-normal text-gray-900 disabled:opacity-60"
                        placeholder={__('Title shown on YouTube', 'iarf-network')}
                    />
                    <span className="mt-1 block text-right text-xs font-medium normal-case tracking-normal text-gray-500">
                        {title.length}/{YOUTUBE_TITLE_MAX_LENGTH}
                    </span>
                </label>
                <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-600">
                    {__('Description', 'iarf-network')}
                    <textarea
                        value={description}
                        onChange={(event) => onDescriptionChange(event.target.value)}
                        maxLength={YOUTUBE_DESCRIPTION_MAX_LENGTH}
                        rows={compact ? 2 : 3}
                        disabled={disabled}
                        className="mt-1 w-full resize-y rounded-md border border-gray-300 bg-white px-2.5 py-2 text-sm font-normal normal-case tracking-normal text-gray-800 disabled:opacity-60"
                        placeholder={__('Context, speaker, links, or credits', 'iarf-network')}
                    />
                    <span className="mt-1 flex justify-between gap-2 text-xs font-medium normal-case tracking-normal text-gray-500">
                        <span>
                            {__('Applied to the new unlisted YouTube upload.', 'iarf-network')}
                        </span>
                        <span>
                            {description.length}/{YOUTUBE_DESCRIPTION_MAX_LENGTH}
                        </span>
                    </span>
                </label>
            </div>
        </fieldset>
    );
}
