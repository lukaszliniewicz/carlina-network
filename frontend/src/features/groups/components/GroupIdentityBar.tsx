import { __ } from '@/shared/i18n/wordpress';
import type { Group } from '@/types';
import Icon from '../../../shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import JoinGroupButton from '../membership/JoinGroupButton';

interface GroupIdentityBarProps {
    group: Group;
    statusLabel: string;
    isPrivateStatus: boolean;
    showSearch: boolean;
    detailsOpen: boolean;
    onToggleDetails: () => void;
}

/**
 * The one-line group identity above every page of a group but the first, and
 * there too once a member scrolls past the full header. It replaces the full
 * header (never sits alongside it), so the group name stays the page's
 * single h1. Description, chips and Subgroups live behind the details
 * disclosure instead of in the bar.
 */
export default function GroupIdentityBar({
    group,
    statusLabel,
    isPrivateStatus,
    showSearch,
    detailsOpen,
    onToggleDetails,
}: GroupIdentityBarProps) {
    const avatarUrl = group.avatar_urls?.thumb || group.avatar_urls?.full;
    const searchLabel = __('Search this group', 'iarf-network');

    return (
        <div className="iarf-group-identity-bar" data-testid="group-identity-bar">
            {avatarUrl && (
                <img src={avatarUrl} alt="" className="iarf-group-identity-bar__avatar" />
            )}
            <SafeHtml
                as="h1"
                className="iarf-group-identity-bar__title"
                html={group.name}
                policy="inline"
            />
            <span
                className="iarf-group-identity-bar__status"
                role="img"
                aria-label={statusLabel}
                title={statusLabel}
            >
                <Icon name={isPrivateStatus ? 'lock' : 'globe'} />
            </span>
            <button
                type="button"
                onClick={onToggleDetails}
                aria-expanded={detailsOpen}
                aria-controls="group-details-panel"
                aria-label={__('Group details', 'iarf-network')}
                className="inline-flex flex-none items-center gap-1 rounded-md px-2 py-1 text-sm font-semibold text-primary hover:bg-blue-50"
            >
                <span className="iarf-group-identity-bar__details-label">
                    {__('Group details', 'iarf-network')}
                </span>
                <Icon
                    name="chevron-down"
                    className={`text-[9px] transition-transform ${detailsOpen ? 'rotate-180' : ''}`}
                />
            </button>
            {showSearch && <JoinGroupButton group={group} size="sm" />}
            {showSearch && (
                <button
                    type="button"
                    data-iarf-search-trigger
                    data-iarf-search-scope="group"
                    data-iarf-search-group-id={group.id}
                    data-iarf-search-group-name={group.name}
                    data-iarf-search-group-slug={group.slug}
                    aria-label={__('Search this group', 'iarf-network')}
                    className="inline-flex flex-none items-center justify-center gap-2 rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 text-sm font-bold text-primary shadow-none transition-colors hover:border-blue-300 hover:bg-blue-100"
                >
                    <Icon name="search" />
                    <span className="iarf-group-identity-bar__search-label">{searchLabel}</span>
                </button>
            )}
        </div>
    );
}
