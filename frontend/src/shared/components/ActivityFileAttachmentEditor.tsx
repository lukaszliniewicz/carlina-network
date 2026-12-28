import type { ActivityAttachment } from '@/types';
import { __, sprintf } from '@/shared/i18n/wordpress';
import Icon from './Icon';

interface Props {
    attachment: ActivityAttachment;
    onNameChange: (name: string) => void;
    onRemove: () => void;
}

export default function ActivityFileAttachmentEditor({
    attachment,
    onNameChange,
    onRemove,
}: Props) {
    return (
        <div className="col-span-full min-w-0 rounded-lg border border-gray-200 bg-gray-50 p-3">
            <div className="mb-2 flex items-center justify-between gap-2">
                <Icon
                    name={attachment.type.includes('pdf') ? 'file-pdf' : 'file-lines'}
                    className="text-xl text-gray-500"
                />
                <button
                    type="button"
                    onClick={onRemove}
                    aria-label={sprintf(
                        /* translators: %s: attachment display name. */
                        __('Remove %s', 'iarf-network'),
                        attachment.name || __('attachment', 'iarf-network'),
                    )}
                    className="inline-flex h-8 w-8 items-center justify-center rounded text-gray-500 hover:bg-red-50 hover:text-red-600 focus-visible:outline-2 focus-visible:outline-primary"
                >
                    <Icon name="times" />
                </button>
            </div>
            <label className="block text-xs font-medium text-gray-600">
                {__('Display name', 'iarf-network')}
                <input
                    type="text"
                    value={attachment.name || ''}
                    maxLength={255}
                    onChange={(event) => onNameChange(event.target.value)}
                    placeholder={attachment.filename || __('File name', 'iarf-network')}
                    autoComplete="off"
                    className="mt-1 block w-full min-w-0 rounded border border-gray-300 bg-white px-2 py-2 text-sm text-gray-900 focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                />
            </label>
        </div>
    );
}
