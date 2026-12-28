import Icon from '@/shared/components/Icon';
import { Button } from '@/shared/components/ui';
import useMenuButton from '@/shared/components/ui/useMenuButton';
import { __, _x } from '@/shared/i18n/wordpress';
import './feedToolbar.css';

export type FeedLayout = 'feed' | 'compact';
export type FeedScope = 'all' | 'discussion';

export interface FeedFilters {
    layout: FeedLayout;
    onLayout: (layout: FeedLayout) => void;
    scope: FeedScope;
    onScope: (scope: FeedScope) => void;
}

const layouts = () =>
    [
        { value: 'feed', icon: 'stream', label: __('Feed', 'iarf-network') },
        { value: 'compact', icon: 'list', label: __('Topics', 'iarf-network') },
    ] as const;

const scopes = () =>
    [
        { value: 'all', label: __('Show: All Activity', 'iarf-network') },
        { value: 'discussion', label: __('Show: Just Discussions', 'iarf-network') },
    ] as const;

const phoneButton = 'feed-phone-bar__button iarf-ui-button iarf-ui-button--default';

function ViewMenu({ layout, onLayout, scope, onScope }: FeedFilters) {
    const menu = useMenuButton();
    const item = (checked: boolean, label: string, choose: () => void) => (
        <button
            key={label}
            type="button"
            role="menuitemradio"
            aria-checked={checked}
            onClick={menu.choose(choose)}
            className="flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-left text-sm text-gray-700 hover:bg-gray-50"
        >
            <Icon name="check" className={checked ? 'text-primary' : 'invisible'} />
            {label}
        </button>
    );
    return (
        <div className="relative flex-none">
            <button {...menu.button} className={phoneButton}>
                <Icon name="sliders" />
                {_x('View', 'how a list is shown', 'iarf-network')}
            </button>
            {menu.isOpen && (
                <div
                    {...menu.list}
                    aria-label={_x('View', 'how a list is shown', 'iarf-network')}
                    className="absolute right-0 top-full z-30 mt-1 w-64 rounded-xl border border-gray-200 bg-white p-1.5 shadow-xl"
                >
                    <div role="group" aria-label={__('Layout', 'iarf-network')}>
                        {layouts().map(({ value, label }) =>
                            item(value === layout, label, () => onLayout(value)),
                        )}
                    </div>
                    <div role="separator" className="my-1.5 border-t border-gray-100" />
                    {scopes().map(({ value, label }) =>
                        item(value === scope, label, () => onScope(value)),
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * One row above the feed on a phone or a small tablet: what is shown now, which opens the themes,
 * and how it is shown. `filters` is left out where they change nothing.
 */
export function FeedPhoneBar({
    view,
    onBrowse,
    filters,
}: {
    view: string;
    onBrowse: () => void;
    filters?: FeedFilters | false;
}) {
    return (
        <div className="mb-3 flex w-full gap-2 lg:hidden">
            <button
                type="button"
                onClick={onBrowse}
                className={`${phoneButton} min-w-0 flex-1 !justify-start`}
            >
                <Icon name="list-ul" />
                <span className="sr-only">{__('Browse', 'iarf-network')}</span>
                <span className="min-w-0 flex-1 truncate text-left">{view}</span>
                <Icon name="chevron-down" className="text-xs" />
            </button>
            {filters && <ViewMenu {...filters} />}
        </div>
    );
}

/** The same choices on a computer, all in sight. */
export default function FeedToolbar({ layout, onLayout, scope, onScope }: FeedFilters) {
    return (
        <div className="mb-6 hidden items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-2 shadow-sm lg:flex">
            <div
                role="group"
                aria-label={__('Layout', 'iarf-network')}
                className="flex rounded-lg bg-gray-100 p-1"
            >
                {layouts().map(({ value, icon, label }) => (
                    <Button
                        key={value}
                        onClick={() => onLayout(value)}
                        aria-pressed={layout === value}
                        variant={layout === value ? 'selected' : 'ghost'}
                        size="sm"
                        icon={icon}
                        label={label}
                    />
                ))}
            </div>
            <select
                aria-label={_x('View', 'how a list is shown', 'iarf-network')}
                value={scope}
                onChange={(event) => onScope(event.target.value as FeedScope)}
                className="cursor-pointer rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm font-bold text-gray-700 outline-none focus:border-primary"
            >
                {scopes().map(({ value, label }) => (
                    <option key={value} value={value}>
                        {label}
                    </option>
                ))}
            </select>
        </div>
    );
}
