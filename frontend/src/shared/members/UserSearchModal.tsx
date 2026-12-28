import { useState } from 'react';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import DirectoryFilters from './DirectoryFilters';
import GroupMembersSource from './GroupMembersSource';
import type { DirectoryAnswers } from './directoryModels';
import { Button, HeaderRow, IconButton, TextField } from '@/shared/components/ui';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import MemberResults from './MemberResults';
import SelectedMembers from './SelectedMembers';
import { useMemberSearch } from './useMemberSearch';
import { useMemberSelection } from './useMemberSelection';
import type { SelectableMember } from './types';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import LoadFailed from '@/shared/components/ui/LoadFailed';
export type { SelectableMember } from './types';

interface UserSearchModalProps {
    onClose: () => void;
    onUserSelected?: ((selectedIds: string) => void) | null;
    onUsersSelected?: ((users: SelectableMember[]) => void) | null;
    title?: string;
    initialSelectedUsers?: SelectableMember[];
    maxSelections?: number | null;
    /** Offers to add everyone from one of the person's groups. */
    offerGroups?: boolean;
}

const UserSearchModal = ({
    onClose,
    onUserSelected = null,
    onUsersSelected = null,
    title = __('Select Members', 'iarf-network'),
    initialSelectedUsers = [],
    maxSelections = null,
    offerGroups = false,
}: UserSearchModalProps) => {
    const [searchTerm, setSearchTerm] = useState('');
    const [filters, setFilters] = useState<DirectoryAnswers>({});
    const [memberType, setMemberType] = useState('');
    const { schema, query, members, total, loadPage } = useMemberSearch({
        search: searchTerm,
        memberType,
        filters,
    });
    const isFiltered = Boolean(memberType) || Object.values(filters).some((one) => one.length > 0);
    const clearFilters = () => {
        setFilters({});
        setMemberType('');
    };

    const {
        selectedUsers,
        isBulkSelecting,
        toggleSelection,
        clearSelection,
        cancelSelection,
        selectAll,
        addPages,
        confirmedSelection,
    } = useMemberSelection(initialSelectedUsers, maxSelections, loadPage);

    const handleClose = () => {
        cancelSelection();
        onClose();
    };

    const handleConfirm = () => {
        const users = confirmedSelection();
        if (!users?.length) return;
        if (typeof onUsersSelected === 'function') {
            onUsersSelected(users);
        } else if (typeof onUserSelected === 'function') {
            onUserSelected(users.map((user) => user.id).join(','));
        }
        handleClose();
    };

    const dialog = useModalDialog(handleClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10060] flex items-stretch justify-stretch bg-black/40 backdrop-blur-sm p-0 sm:items-center sm:justify-center sm:p-4 iarf-modal-scope"
            >
                <div
                    {...dialog.frame}
                    aria-label={title}
                    className="bg-white w-full h-[100dvh] max-h-[100dvh] sm:h-[85vh] sm:max-h-[85vh] sm:max-w-2xl rounded-none sm:rounded-2xl shadow-2xl flex flex-col overflow-hidden border border-gray-100"
                >
                    <HeaderRow
                        size="sm"
                        className="px-4 sm:px-5 py-4 pt-[calc(1rem+env(safe-area-inset-top))] sm:pt-4 border-b border-gray-100 bg-[var(--iarf-appearance-elevated)] shrink-0"
                        actions={
                            <IconButton
                                onClick={handleClose}
                                className="text-gray-500 hover:text-gray-600"
                                variant="ghost"
                                size="sm"
                                icon="times"
                                iconClassName="text-xl"
                                aria-label={__('Close member selector', 'iarf-network')}
                            />
                        }
                    >
                        <h3 className="font-heading font-bold text-gray-800 text-lg !mb-0">
                            {title}
                        </h3>
                    </HeaderRow>

                    <fieldset
                        disabled={isBulkSelecting}
                        aria-busy={isBulkSelecting}
                        aria-label={__('Member selection', 'iarf-network')}
                        className="flex-1 overflow-hidden flex flex-col min-h-0 min-w-0 border-0 p-0 m-0"
                    >
                        <SelectedMembers
                            members={selectedUsers}
                            onRemove={toggleSelection}
                            onClear={clearSelection}
                        />

                        <div className="px-4 sm:px-5 py-3 sm:py-4 shrink-0 border-b border-gray-100 bg-white relative z-10">
                            <TextField
                                icon="search"
                                autoFocus
                                aria-label={__('Search by name...', 'iarf-network')}
                                placeholder={__('Search by name...', 'iarf-network')}
                                value={searchTerm}
                                onChange={(event) => setSearchTerm(event.target.value)}
                            />
                            {schema && (
                                <div className="mt-3">
                                    <DirectoryFilters
                                        schema={schema}
                                        filters={filters}
                                        memberType={memberType}
                                        onFilter={({ field_key }, answers) =>
                                            setFilters((all) => ({ ...all, [field_key]: answers }))
                                        }
                                        onMemberType={setMemberType}
                                        onClear={clearFilters}
                                    />
                                </div>
                            )}
                            {offerGroups && <GroupMembersSource addPages={addPages} />}
                        </div>

                        <div className="flex-1 overflow-y-auto custom-scrollbar p-3 sm:p-5 bg-gray-50 relative z-0">
                            {total > 0 && (
                                <div className="flex justify-between items-center bg-white px-4 py-3 rounded-lg mb-4 border border-gray-200 shadow-sm">
                                    <span className="text-sm text-gray-600">
                                        {interpolate(__('<count/> members match', 'iarf-network'), {
                                            count: <strong>{total}</strong>,
                                        })}
                                    </span>
                                    <button
                                        onClick={() => void selectAll(total)}
                                        disabled={isBulkSelecting}
                                        className="!m-0 text-xs bg-gray-100 border border-gray-200 px-4 py-2 rounded-md hover:bg-gray-200 font-bold text-primary flex items-center gap-2 transition-colors disabled:opacity-50 outline-none"
                                    >
                                        {isBulkSelecting ? (
                                            <Icon name="spinner" className="animate-spin" />
                                        ) : (
                                            <Icon name="check-double" />
                                        )}
                                        {isBulkSelecting
                                            ? __('Selecting...', 'iarf-network')
                                            : __('Select All', 'iarf-network')}
                                    </button>
                                </div>
                            )}

                            {query.isPending && (
                                <div className="flex justify-center py-10">
                                    <div className="animate-spin rounded-full h-8 w-8 border-2 border-gray-300 border-t-primary"></div>
                                </div>
                            )}

                            {query.isLoadingError && <LoadFailed query={query} />}

                            {query.isSuccess && members.length === 0 && (
                                <div className="text-center py-12 bg-white rounded-xl border border-dashed border-gray-200">
                                    <Icon
                                        name="users-slash"
                                        className="text-4xl text-gray-300 mb-3"
                                    />
                                    <p className="text-gray-500 font-medium">
                                        {__('No members found.', 'iarf-network')}
                                    </p>
                                    {isFiltered && (
                                        <button
                                            onClick={clearFilters}
                                            className="!m-0 mt-2 text-primary font-bold hover:underline bg-transparent border-none p-0 text-sm"
                                        >
                                            {__('Clear Filters', 'iarf-network')}
                                        </button>
                                    )}
                                </div>
                            )}

                            <MemberResults
                                members={members}
                                selected={selectedUsers}
                                onToggle={toggleSelection}
                            />

                            {query.hasNextPage && (
                                <button
                                    onClick={() => void query.fetchNextPage()}
                                    disabled={query.isFetchingNextPage}
                                    className="!m-0 w-full py-4 mt-6 text-sm font-bold text-primary bg-white border border-gray-200 hover:bg-gray-50 hover:border-gray-300 rounded-xl shadow-sm transition-all outline-none"
                                >
                                    {query.isFetchingNextPage ? (
                                        <>
                                            <Icon name="spinner" className="animate-spin mr-2" />{' '}
                                            {__('Loading...', 'iarf-network')}
                                        </>
                                    ) : (
                                        __('Load More Results', 'iarf-network')
                                    )}
                                </button>
                            )}
                        </div>
                    </fieldset>

                    <div className="p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] sm:p-5 sm:pb-5 border-t border-gray-200 bg-white flex justify-between items-center gap-3 shrink-0 sm:rounded-b-2xl">
                        <span className="text-sm text-gray-500 font-bold">
                            {sprintf(
                                /* translators: %d: number of selected members. */
                                _n(
                                    '%d selected',
                                    '%d selected',
                                    selectedUsers.length,
                                    'iarf-network',
                                ),
                                selectedUsers.length,
                            )}
                        </span>
                        <div className="flex gap-3">
                            <Button variant="ghost" onClick={handleClose}>
                                {__('Cancel', 'iarf-network')}
                            </Button>
                            <Button
                                variant="primary"
                                onClick={handleConfirm}
                                disabled={isBulkSelecting || selectedUsers.length === 0}
                                iconAfter="arrow-right"
                                label={__('Continue', 'iarf-network')}
                            />
                        </div>
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
};

export default UserSearchModal;
