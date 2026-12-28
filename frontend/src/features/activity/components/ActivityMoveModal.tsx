import { useId, type ChangeEventHandler } from 'react';
import { __ } from '@/shared/i18n/wordpress';

interface ActivityMoveModalProps {
    onClose: () => void;
    topic: string;
    onTopicChange: ChangeEventHandler<HTMLInputElement>;
    /** Topics that exist already. The browser offers them while the reader types. */
    topics: string[];
    move: {
        mutate: () => void;
        isPending: boolean;
    };
}

export default function ActivityMoveModal({
    onClose,
    topic,
    onTopicChange,
    topics,
    move,
}: ActivityMoveModalProps) {
    const id = useId();
    return (
        <form
            aria-labelledby={`${id}-title`}
            className="mt-4 space-y-3 rounded-lg border border-blue-100 bg-blue-50 p-4"
            onSubmit={(event) => {
                event.preventDefault();
                event.stopPropagation();
                if (topic.trim() && !move.isPending) move.mutate();
            }}
        >
            <h4 id={`${id}-title`} className="m-0 text-sm font-bold text-blue-900">
                {__('Move to another topic', 'iarf-network')}
            </h4>
            <p className="m-0 text-sm text-blue-900">
                {__(
                    'The post and all its replies move to the topic you name, and stand there in the order they were written.',
                    'iarf-network',
                )}
            </p>
            <div>
                <label htmlFor={id} className="mb-1 block text-xs font-bold text-blue-900">
                    {__('Topic', 'iarf-network')}
                </label>
                <input
                    id={id}
                    type="text"
                    list={`${id}-topics`}
                    value={topic}
                    onChange={onTopicChange}
                    className="w-full rounded border border-blue-200 p-2 text-sm"
                    placeholder={__('Type topic name...', 'iarf-network')}
                    autoComplete="off"
                />
                <datalist id={`${id}-topics`}>
                    {topics.map((title) => (
                        <option key={title} value={title} />
                    ))}
                </datalist>
            </div>
            <div className="flex justify-end gap-2">
                <button
                    type="button"
                    onClick={onClose}
                    className="rounded px-3 py-2 text-sm font-bold text-blue-800 hover:bg-blue-100"
                >
                    {__('Cancel', 'iarf-network')}
                </button>
                <button
                    type="submit"
                    disabled={move.isPending || !topic.trim()}
                    className="rounded bg-primary px-4 py-2 text-sm font-bold text-white hover:opacity-90 disabled:opacity-50"
                >
                    {move.isPending ? __('Moving...', 'iarf-network') : __('Move', 'iarf-network')}
                </button>
            </div>
        </form>
    );
}
