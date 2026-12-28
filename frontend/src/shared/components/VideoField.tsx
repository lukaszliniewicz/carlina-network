import { useState, useId } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import Icon from './Icon';
import { videoEmbedUrl } from '@/shared/utils/activityVideo';

export default function VideoField({
    url,
    fileName,
    onUrlChange,
    onSelectFile,
    onRemoveFile,
}: {
    url: string;
    fileName?: string;
    onUrlChange: (url: string) => void;
    onSelectFile: () => void;
    onRemoveFile: () => void;
}) {
    const [embedOpen, setEmbedOpen] = useState(Boolean(url));
    const inputId = useId();
    const embed = videoEmbedUrl(url);
    return (
        <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
                <button
                    type="button"
                    onClick={onSelectFile}
                    className="flex min-h-24 flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-gray-300 bg-gray-50 p-3 text-sm font-semibold text-gray-700 hover:border-primary hover:bg-blue-50"
                >
                    <Icon name="cloud-arrow-up" className="text-xl" />
                    {fileName
                        ? __('Change video file', 'iarf-network')
                        : __('Upload / select video', 'iarf-network')}
                </button>
                <button
                    type="button"
                    aria-expanded={embedOpen || Boolean(url)}
                    aria-controls={inputId}
                    onClick={() => setEmbedOpen(true)}
                    className="flex min-h-24 flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-gray-300 bg-gray-50 p-3 text-sm font-semibold text-gray-700 hover:border-primary hover:bg-blue-50"
                >
                    <Icon name="link" className="text-xl" />
                    {__('Embed from a URL', 'iarf-network')}
                </button>
            </div>
            {fileName && (
                <div className="flex items-center justify-between gap-3 rounded-lg bg-blue-50 p-3 text-sm">
                    <span className="min-w-0 truncate">
                        <Icon name="film" className="mr-2" />
                        {fileName}
                    </span>
                    <button
                        type="button"
                        aria-label={__('Remove video file', 'iarf-network')}
                        onClick={onRemoveFile}
                        className="p-1 text-gray-600"
                    >
                        <Icon name="times" />
                    </button>
                </div>
            )}
            {(embedOpen || url) && (
                <label className="block text-sm font-semibold text-gray-700" htmlFor={inputId}>
                    {__('Video URL', 'iarf-network')}
                    <input
                        id={inputId}
                        type="url"
                        value={url}
                        onChange={(e) => onUrlChange(e.target.value)}
                        className="iarf-input mt-1"
                        placeholder="https://www.youtube.com/watch?v=…"
                    />
                    <span className="mt-1 block text-xs font-normal text-gray-500">
                        {__(
                            'YouTube or Vimeo. Entering a URL replaces the selected file.',
                            'iarf-network',
                        )}
                    </span>
                </label>
            )}
            {embed && (
                <iframe
                    src={embed}
                    title={__('Selected video preview', 'iarf-network')}
                    referrerPolicy="strict-origin-when-cross-origin"
                    className="aspect-video w-full rounded-lg border-0"
                    allowFullScreen
                />
            )}
        </div>
    );
}
