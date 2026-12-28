import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { getAdminStatsUsers, type AdminStatsUserSort } from '@/api';
import { Button, SelectField, TextField } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { dayLabel, timeLabel } from './statsFormat';

export default function UsersTab() {
    const [page, setPage] = useState(1);
    const [sort, setSort] = useState<AdminStatsUserSort>('last_login');
    const [search, setSearch] = useState('');
    const { data, error, isPending } = useQuery({
        queryKey: ['admin-stats-users', page, sort, search],
        queryFn: () => getAdminStatsUsers(page, sort, search),
        placeholderData: keepPreviousData,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
    const pages = data?.pages || 1;

    return (
        <div className="space-y-6 animate-fade-in">
            <div className="flex flex-wrap justify-between items-center gap-4">
                <TextField
                    shellClassName="max-w-[16rem]"
                    placeholder={__('Search users…', 'iarf-network')}
                    aria-label={__('Search users', 'iarf-network')}
                    value={search}
                    onChange={(event) => {
                        setSearch(event.target.value);
                        setPage(1);
                    }}
                />
                <div className="w-56">
                    <SelectField
                        aria-label={__('Order', 'iarf-network')}
                        value={sort}
                        onChange={(event) => {
                            setSort(event.target.value as AdminStatsUserSort);
                            setPage(1);
                        }}
                    >
                        <option value="last_login">{__('Last seen first', 'iarf-network')}</option>
                        <option value="registered">
                            {__('Newest members first', 'iarf-network')}
                        </option>
                    </SelectField>
                </div>
            </div>

            <div className="analytics-panel overflow-x-auto">
                <table className="analytics-table analytics-table--text w-full text-sm">
                    <thead>
                        <tr>
                            <th scope="col">{__('User', 'iarf-network')}</th>
                            <th scope="col">{__('Email', 'iarf-network')}</th>
                            <th scope="col">{__('Registered', 'iarf-network')}</th>
                            <th scope="col">{__('Last seen', 'iarf-network')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {data?.users.map((user) => (
                            <tr key={user.id}>
                                <th scope="row">
                                    <span className="flex items-center gap-3">
                                        <img
                                            loading="lazy"
                                            decoding="async"
                                            src={user.avatar}
                                            className="w-8 h-8 rounded-full"
                                            alt=""
                                        />
                                        {user.name}
                                    </span>
                                </th>
                                <td>{user.email}</td>
                                <td>{dayLabel(user.registered)}</td>
                                <td>
                                    {user.last_login_hidden
                                        ? __('Hidden', 'iarf-network')
                                        : user.last_login
                                          ? timeLabel(user.last_login)
                                          : __('Never', 'iarf-network')}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                {isPending && (
                    <p role="status" className="p-8 text-center">
                        {__('Loading users…', 'iarf-network')}
                    </p>
                )}
                {error && (
                    <p role="alert" className="p-8 text-center">
                        {getApiErrorMessage(
                            error,
                            __('The users could not be loaded.', 'iarf-network'),
                        )}
                    </p>
                )}
                {data?.users.length === 0 && (
                    <p className="p-8 text-center">
                        {__('Nobody matches this search.', 'iarf-network')}
                    </p>
                )}
            </div>

            <nav
                aria-label={__('User list pages', 'iarf-network')}
                className="flex items-center justify-center gap-2"
            >
                <Button
                    disabled={page === 1}
                    onClick={() => setPage(page - 1)}
                    variant="ghost"
                    size="sm"
                    label={__('Previous', 'iarf-network')}
                />
                <span className="px-4 text-sm text-gray-500">
                    {sprintf(
                        /* translators: 1: page number, 2: number of pages. */
                        __('Page %1$d of %2$d', 'iarf-network'),
                        page,
                        pages,
                    )}
                </span>
                <Button
                    disabled={page >= pages}
                    onClick={() => setPage(page + 1)}
                    variant="ghost"
                    size="sm"
                    label={__('Next', 'iarf-network')}
                />
            </nav>
        </div>
    );
}
