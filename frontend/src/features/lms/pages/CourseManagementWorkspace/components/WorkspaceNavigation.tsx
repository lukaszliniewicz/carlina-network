import { Link } from 'react-router';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { __ } from '@/shared/i18n/wordpress';
import type { ModuleKey, NavigationItem } from '../workspaceNavigation';

const groups = () =>
    [
        { id: 'build', label: __('Build', 'iarf-network') },
        { id: 'operate', label: __('Operate', 'iarf-network') },
        { id: 'govern', label: __('Govern', 'iarf-network') },
    ] as const;

/** The module list: beside the module from lg up, a drawer below that. */
export default function WorkspaceNavigation({
    items,
    active,
    open,
    onClose,
    pathOf,
}: {
    items: NavigationItem[];
    active: ModuleKey;
    open: boolean;
    onClose: () => void;
    pathOf: (module: ModuleKey) => string;
}) {
    return (
        <>
            {open && (
                <button
                    type="button"
                    className="fixed inset-0 z-40 bg-black/40 lg:hidden"
                    onClick={onClose}
                    aria-label={__('Close management navigation', 'iarf-network')}
                />
            )}
            <aside
                className={`hover-scrollbar fixed bottom-0 left-0 top-0 z-50 w-[280px] overflow-y-auto border-r border-gray-200 bg-white p-3 transition-transform lg:static lg:z-auto lg:w-auto lg:translate-x-0 lg:shadow-none ${open ? 'translate-x-0 shadow-2xl' : '-translate-x-full'}`}
            >
                <div className="mb-3 flex items-center justify-between px-2 py-2 lg:hidden">
                    <span className="font-bold text-gray-900">
                        {__('Course management', 'iarf-network')}
                    </span>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg p-2 text-gray-500"
                        aria-label={__('Close management navigation', 'iarf-network')}
                    >
                        <Icon name="times" />
                    </button>
                </div>
                {groups().map(({ id, label }) => {
                    const rows = items.filter((item) => item.group === id);
                    if (!rows.length) return null;
                    return (
                        <div key={id} className="mb-5">
                            <Heading
                                as="h2"
                                size="caption"
                                weight="bold"
                                className="px-3 text-[11px] font-bold uppercase tracking-[0.16em] text-gray-500"
                            >
                                {label}
                            </Heading>
                            <nav className="mt-2 space-y-1" aria-label={label}>
                                {rows.map((item) => (
                                    <Link
                                        key={item.key}
                                        to={pathOf(item.key)}
                                        onClick={onClose}
                                        className={`flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-bold no-underline transition ${active === item.key ? 'bg-blue-50 text-primary ring-1 ring-blue-100' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'}`}
                                    >
                                        <span className="flex w-5 justify-center">
                                            <Icon name={item.icon} />
                                        </span>
                                        <span className="min-w-0 flex-1 truncate">
                                            {item.label}
                                        </span>
                                        {item.badge ? (
                                            <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800">
                                                {item.badge}
                                            </span>
                                        ) : null}
                                    </Link>
                                ))}
                            </nav>
                        </div>
                    );
                })}
                <div className="mt-8 rounded-xl bg-gray-50 p-3 text-xs leading-5 text-gray-500">
                    <Icon name="lock" className="mr-1" />{' '}
                    {__(
                        'Only the course team sees this workspace. Learners use the course page.',
                        'iarf-network',
                    )}
                </div>
            </aside>
        </>
    );
}
