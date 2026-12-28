import Icon from '@/shared/components/Icon';
import type { SelectableMember } from './types';

interface Props {
    members: SelectableMember[];
    selected: SelectableMember[];
    onToggle: (member: SelectableMember) => void;
}

/** The members a search found, each a button that picks or drops them. */
export default function MemberResults({ members, selected, onToggle }: Props) {
    return (
        <div className="flex flex-col gap-2">
            {members.map((member) => {
                const isSelected = selected.some((one) => String(one.id) === String(member.id));
                return (
                    <button
                        key={member.id}
                        onClick={() => onToggle(member)}
                        aria-pressed={isSelected}
                        className={`!m-0 w-full flex items-center justify-between p-3.5 rounded-xl transition-all text-left border outline-none focus:ring-2 focus:ring-primary/20 ${isSelected ? 'bg-blue-50/50 border-blue-200 shadow-sm' : 'bg-white border-gray-200 hover:border-gray-300 hover:shadow-sm'}`}
                    >
                        <div className="flex items-center gap-4 min-w-0 pr-4">
                            {member.avatar_urls?.full ? (
                                <img
                                    loading="lazy"
                                    decoding="async"
                                    src={member.avatar_urls.full}
                                    className="w-11 h-11 rounded-full border border-gray-100 object-cover flex-shrink-0 bg-white"
                                    alt=""
                                />
                            ) : (
                                <div className="w-11 h-11 rounded-full border border-gray-100 bg-gray-50 flex items-center justify-center text-gray-500 flex-shrink-0">
                                    <Icon name="user" />
                                </div>
                            )}
                            <div className="min-w-0">
                                <div className="font-bold text-gray-900 leading-tight truncate text-base">
                                    {member.name}
                                </div>
                                <div className="text-xs text-gray-500 truncate mt-0.5">
                                    @{member.mention_name}
                                </div>
                            </div>
                        </div>

                        <div
                            className={`w-6 h-6 rounded-full border-2 flex items-center justify-center transition-all flex-shrink-0 ${isSelected ? 'bg-primary border-primary text-white scale-110' : 'border-gray-300 text-transparent scale-100'}`}
                        >
                            <Icon name="check" className="text-[10px]" />
                        </div>
                    </button>
                );
            })}
        </div>
    );
}
