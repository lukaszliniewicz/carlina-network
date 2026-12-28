import { useState } from 'react';
import Icon from '@/shared/components/Icon';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import type { SelectableMember } from './types';

interface Props {
    members: SelectableMember[];
    onRemove: (member: SelectableMember) => void;
    onClear: () => void;
}

/** How many of them a closed list shows. */
const SHOWN_CLOSED = 4;

/** The members picked so far, above the search. */
export default function SelectedMembers({ members, onRemove, onClear }: Props) {
    const [expanded, setExpanded] = useState(false);
    if (members.length === 0) return null;
    const shown = expanded ? members : members.slice(0, SHOWN_CLOSED);
    return (
        <div className="px-4 sm:px-5 py-3 sm:py-4 border-b border-gray-100 bg-blue-50/40 flex flex-col shrink-0">
            <div className="flex justify-between items-center mb-3">
                <span className="text-xs font-bold text-blue-800 uppercase tracking-wider">
                    {sprintf(
                        /* translators: %d: number of selected members. */
                        _n('%d user selected', '%d users selected', members.length, 'iarf-network'),
                        members.length,
                    )}
                </span>
                <div className="flex gap-4 items-center">
                    <button
                        onClick={onClear}
                        className="text-xs font-bold text-red-500 hover:text-red-700 hover:underline bg-transparent border-none p-0 !m-0 outline-none"
                    >
                        {__('Clear', 'iarf-network')}
                    </button>
                    {members.length > SHOWN_CLOSED && (
                        <button
                            onClick={() => setExpanded(!expanded)}
                            className="text-xs font-bold text-primary hover:text-blue-800 hover:underline bg-transparent border-none p-0 !m-0 outline-none"
                        >
                            {expanded
                                ? __('Collapse', 'iarf-network')
                                : __('Expand', 'iarf-network')}
                        </button>
                    )}
                </div>
            </div>

            <div className="flex flex-wrap gap-2 max-h-48 overflow-y-auto custom-scrollbar">
                {shown.map((user) => (
                    <div
                        key={user.id}
                        className="flex items-center gap-1.5 bg-white border border-blue-200 text-blue-800 text-[13px] font-medium px-2 py-1 rounded-md shadow-sm"
                    >
                        <img
                            loading="lazy"
                            decoding="async"
                            src={user.avatar_urls?.thumb || user.avatar_urls?.full || ''}
                            className="w-5 h-5 rounded object-cover bg-gray-100"
                            alt=""
                        />
                        <span className="truncate max-w-[140px]">{user.name}</span>
                        <button
                            onClick={() => onRemove(user)}
                            aria-label={sprintf(
                                /* translators: %s: member name. */
                                __('Remove %s', 'iarf-network'),
                                user.name,
                            )}
                            className="text-gray-500 hover:text-red-500 ml-1 bg-transparent border-none p-0 !m-0 outline-none flex items-center justify-center"
                        >
                            <Icon name="times" className="text-xs" />
                        </button>
                    </div>
                ))}
            </div>
            {!expanded && members.length > SHOWN_CLOSED && (
                <div className="text-xs text-blue-500 mt-2 font-bold">
                    {sprintf(
                        /* translators: %d: number of selected members not shown. */
                        __('+%d more...', 'iarf-network'),
                        members.length - SHOWN_CLOSED,
                    )}
                </div>
            )}
        </div>
    );
}
