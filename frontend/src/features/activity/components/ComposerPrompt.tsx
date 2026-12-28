import type { ComponentProps } from 'react';
import Avatar from '@/shared/components/Avatar';
import Icon from '@/shared/components/Icon';
import useMenuButton from '@/shared/components/ui/useMenuButton';
import { __ } from '@/shared/i18n/wordpress';
import './composerPrompt.css';

type IconName = ComponentProps<typeof Icon>['name'];

export type PostKind =
    | 'text'
    | 'image'
    | 'video'
    | 'link'
    | 'poll'
    | 'recommend'
    | 'recommend-article'
    | 'recommend-video';

interface ComposerPromptProps {
    /** The words in the box, such as "What's new, Anna?". */
    prompt: string;
    onOpen: (kind: PostKind) => void;
    /** Without these, only a photo, a video or a link can be added to the text. */
    polls?: boolean;
    recommendations?: boolean;
    /** With it, "Poll" asks which kind of poll. */
    onSchedulingPoll?: () => void;
    onMeeting?: () => void;
}

const actionClass =
    'composer-prompt__action iarf-ui-button iarf-ui-button--ghost iarf-ui-button--sm';

function Action({ icon, label, onClick }: { icon: IconName; label: string; onClick: () => void }) {
    return (
        <button type="button" onClick={onClick} className={actionClass}>
            <Icon name={icon} className="iarf-ui-button__icon" />
            <span>{label}</span>
        </button>
    );
}

interface Choice {
    icon: IconName;
    label: string;
    help?: string;
    choose: () => void;
}

function ActionMenu({
    icon,
    label,
    listLabel,
    choices,
}: {
    icon: IconName;
    label: string;
    listLabel: string;
    choices: Choice[];
}) {
    const menu = useMenuButton();
    return (
        <div className="composer-prompt__menu">
            <button {...menu.button} className={actionClass}>
                <Icon name={icon} className="iarf-ui-button__icon" />
                <span>{label}</span>
            </button>
            {menu.isOpen && (
                <div
                    {...menu.list}
                    aria-label={listLabel}
                    className="absolute right-0 top-full z-30 mt-1 min-w-52 rounded-xl border border-gray-200 bg-white p-1.5 shadow-xl"
                >
                    {choices.map((choice) => (
                        <button
                            key={choice.label}
                            type="button"
                            role="menuitem"
                            onClick={menu.choose(choice.choose)}
                            className="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm text-gray-700 hover:bg-gray-50"
                        >
                            <Icon name={choice.icon} className="w-4 text-primary" />
                            <span>
                                <span className="block font-semibold">{choice.label}</span>
                                {choice.help && (
                                    <span className="text-xs text-gray-500">{choice.help}</span>
                                )}
                            </span>
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

/** Where a post begins: the member's picture, a box that opens the composer, and what can be added. */
export default function ComposerPrompt({
    prompt,
    onOpen,
    polls = false,
    recommendations = false,
    onSchedulingPoll,
    onMeeting,
}: ComposerPromptProps) {
    const settings = window.IARF_Settings || {};
    return (
        <div className="composer-prompt">
            <div className="composer-prompt__start">
                <Avatar url={settings.user_avatar} alt={settings.user_name} />
                <button
                    type="button"
                    onClick={() => onOpen('text')}
                    className="composer-prompt__box"
                >
                    {prompt}
                </button>
            </div>
            <div className="composer-prompt__actions">
                <Action
                    icon="image"
                    label={__('Photo', 'iarf-network')}
                    onClick={() => onOpen('image')}
                />
                <Action
                    icon="video"
                    label={__('Video', 'iarf-network')}
                    onClick={() => onOpen('video')}
                />
                <Action
                    icon="link"
                    label={__('Link', 'iarf-network')}
                    onClick={() => onOpen('link')}
                />
                {recommendations && settings.has_free_library && (
                    <ActionMenu
                        icon="thumbs-up"
                        label={__('Recommend', 'iarf-network')}
                        listLabel={__('Recommend a resource', 'iarf-network')}
                        choices={[
                            {
                                icon: 'book',
                                label: __('Book', 'iarf-network'),
                                choose: () => onOpen('recommend'),
                            },
                            {
                                icon: 'file-lines',
                                label: __('Article', 'iarf-network'),
                                choose: () => onOpen('recommend-article'),
                            },
                            {
                                icon: 'video',
                                label: __('Video', 'iarf-network'),
                                choose: () => onOpen('recommend-video'),
                            },
                        ]}
                    />
                )}
                {polls && !onSchedulingPoll && (
                    <Action
                        icon="square-poll-horizontal"
                        label={__('Poll', 'iarf-network')}
                        onClick={() => onOpen('poll')}
                    />
                )}
                {polls && onSchedulingPoll && (
                    <ActionMenu
                        icon="square-poll-horizontal"
                        label={__('Poll', 'iarf-network')}
                        listLabel={__('Poll type', 'iarf-network')}
                        choices={[
                            {
                                icon: 'square-poll-horizontal',
                                label: __('Opinion poll', 'iarf-network'),
                                help: __('Ask a question with choices', 'iarf-network'),
                                choose: () => onOpen('poll'),
                            },
                            {
                                icon: 'calendar-alt',
                                label: __('Scheduling poll', 'iarf-network'),
                                help: __('Find a date and time', 'iarf-network'),
                                choose: onSchedulingPoll,
                            },
                        ]}
                    />
                )}
                {onMeeting && (
                    <Action
                        icon="calendar-check"
                        label={__('Meeting', 'iarf-network')}
                        onClick={onMeeting}
                    />
                )}
            </div>
        </div>
    );
}
