import { useState } from 'react';
import { useSearchParams } from 'react-router';
import { useSearchTracking } from '@/shared/hooks/useSearchTracking';
import { useAddressText } from '@/shared/hooks/useAddressText';
import { RouteLoading } from '@/shared/components/RouteLoading';
import { Button, Heading, TextField } from '@/shared/components/ui';
import Icon from '@/shared/components/Icon';
import { countryName } from '@/shared/i18n/countryNames';
import { languageName } from '@/shared/i18n/languageNames';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import DirectoryFilters from '@/shared/members/DirectoryFilters';
import DirectoryMemberCards, { type DetailWording } from '../directory/DirectoryMemberCards';
import { withAnswers, withoutFilters } from '../directory/selection';
import { useDirectoryMembers } from '../directory/useDirectoryMembers';
import type { DirectoryView } from '@/shared/members/directoryModels';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

export default function MembersList() {
    const [params, setParams] = useSearchParams();
    const [viewOverride, setViewOverride] = useState<DirectoryView | null>(null);
    const inAddress = params.get('search') || '';
    const settledSearch = inAddress.trim();
    useSearchTracking(inAddress, 'members_directory');
    const {
        schema,
        selection,
        unavailable,
        query: membersQuery,
    } = useDirectoryMembers(params, settledSearch);
    const sort = selection?.sort ?? params.get('sort') ?? 'active';
    const view = viewOverride ?? schema?.defaults.view ?? 'grid';
    const wording: DetailWording = {};
    for (const { field_key, url_alias } of schema?.filters ?? []) {
        if (url_alias === 'country') wording[field_key] = countryName;
        if (url_alias === 'languages') wording[field_key] = languageName;
    }
    const active =
        unavailable.length > 0 ||
        Boolean(selection?.memberType) ||
        Object.keys(selection?.filters ?? {}).length > 0;
    const change = (next: (previous: URLSearchParams) => URLSearchParams, replace = false) =>
        setParams(next, { replace, preventScrollReset: true });
    const update = (name: string, value: string, replace = false) =>
        change((previous) => {
            const next = new URLSearchParams(previous);
            if (value) next.set(name, value);
            else next.delete(name);
            return next;
        }, replace);
    const [searchTerm, setSearchTerm] = useAddressText(inAddress, (text) =>
        update('search', text, true),
    );
    const clear = (includeSearch = false) =>
        change((previous) => withoutFilters(previous, schema, includeSearch));
    const members = membersQuery.data?.pages.flatMap((page) => page.items) ?? [];
    const error = membersQuery.error;

    return (
        <>
            <div className="mb-6 space-y-4">
                <div className="flex flex-col items-start justify-between gap-4 md:flex-row md:items-center">
                    <Heading as="h1" size="page" className="text-primary">
                        {__('Members', 'iarf-network')}
                    </Heading>
                    <div className="flex w-full flex-wrap items-center gap-2 md:w-auto">
                        <div className="flex h-10 items-center gap-1 rounded-lg bg-gray-100 p-1">
                            <Button
                                icon="th-large"
                                aria-label={__('Grid view', 'iarf-network')}
                                aria-pressed={view === 'grid'}
                                variant={view === 'grid' ? 'selected' : 'ghost'}
                                onClick={() => setViewOverride('grid')}
                            />
                            <Button
                                icon="list"
                                aria-label={__('List view', 'iarf-network')}
                                aria-pressed={view === 'list'}
                                variant={view === 'list' ? 'selected' : 'ghost'}
                                onClick={() => setViewOverride('list')}
                            />
                        </div>
                        <select
                            aria-label={__('Sort members', 'iarf-network')}
                            value={sort}
                            disabled={!schema}
                            onChange={(event) =>
                                update(
                                    'sort',
                                    event.target.value === schema?.defaults.sort
                                        ? ''
                                        : event.target.value,
                                )
                            }
                            className="h-10 rounded-lg border border-border bg-white px-3 text-sm"
                        >
                            <option value="active">{__('Recently Active', 'iarf-network')}</option>
                            <option value="newest">{__('Newest Members', 'iarf-network')}</option>
                            <option value="alphabetical">
                                {__('Alphabetical', 'iarf-network')}
                            </option>
                        </select>
                    </div>
                </div>
                <TextField
                    aria-label={__('Search members', 'iarf-network')}
                    icon="search"
                    fieldSize="lg"
                    placeholder={__('Search by name or username...', 'iarf-network')}
                    value={searchTerm}
                    onChange={(event) => setSearchTerm(event.target.value)}
                    maxLength={200}
                />
                {schema && selection && (
                    <DirectoryFilters
                        schema={schema}
                        filters={selection.filters}
                        memberType={selection.memberType}
                        onFilter={(field, answers) =>
                            change((previous) => withAnswers(previous, field, answers))
                        }
                        onMemberType={(slug) => update('member_type', slug)}
                        onClear={() => clear()}
                    />
                )}
            </div>
            {unavailable.length > 0 ? (
                <div role="alert" className="space-y-3 rounded-lg bg-amber-50 p-4 text-amber-900">
                    <p>
                        {__(
                            'A filter in this link is no longer available. Remove it to browse the directory.',
                            'iarf-network',
                        )}
                    </p>
                    <Button
                        onClick={() =>
                            change((previous) => {
                                const next = new URLSearchParams(previous);
                                for (const name of unavailable) next.delete(name);
                                return next;
                            })
                        }
                    >
                        {__('Remove unavailable filters', 'iarf-network')}
                    </Button>
                </div>
            ) : (
                <>
                    <p className="mb-4 text-sm text-gray-500" role="status">
                        {membersQuery.isPending ||
                        membersQuery.isFetching ||
                        searchTerm.trim() !== settledSearch
                            ? __('Finding members…', 'iarf-network')
                            : members.length
                              ? sprintf(
                                    /* translators: 1: the total number of members the search found, 2: how many of them are shown. */
                                    _n(
                                        '%1$d member found · showing %2$d',
                                        '%1$d members found · showing %2$d',
                                        membersQuery.data?.pages[0]?.total ?? 0,
                                        'iarf-network',
                                    ),
                                    membersQuery.data?.pages[0]?.total ?? 0,
                                    members.length,
                                )
                              : sprintf(
                                    /* translators: %d: the number of members the search found. */
                                    _n(
                                        '%d member found',
                                        '%d members found',
                                        membersQuery.data?.pages[0]?.total ?? 0,
                                        'iarf-network',
                                    ),
                                    membersQuery.data?.pages[0]?.total ?? 0,
                                )}
                    </p>
                    {membersQuery.isLoading && !members.length && (
                        <RouteLoading label={__('Loading members...', 'iarf-network')} />
                    )}
                    {error && (
                        <div
                            role="alert"
                            className="space-y-3 rounded-lg bg-red-50 p-4 text-center text-red-700"
                        >
                            <p>
                                {getApiErrorMessage(
                                    error,
                                    __('Could not load members.', 'iarf-network'),
                                )}
                            </p>
                            <Button onClick={() => void membersQuery.refetch()}>
                                {__('Try again', 'iarf-network')}
                            </Button>
                            {active && (
                                <Button onClick={() => clear()}>
                                    {__('Reset Filters', 'iarf-network')}
                                </Button>
                            )}
                        </div>
                    )}
                    {membersQuery.isSuccess &&
                        schema &&
                        !membersQuery.isLoading &&
                        !error &&
                        members.length === 0 && (
                            <div className="rounded-xl border border-dashed border-gray-300 bg-white p-10 text-center text-gray-500">
                                <Icon name="users-slash" className="mb-3 text-4xl" />
                                <p className="font-bold">
                                    {__('No members found.', 'iarf-network')}
                                </p>
                                <p>
                                    {__(
                                        'Try adjusting your filters or search terms.',
                                        'iarf-network',
                                    )}
                                </p>
                                {(active || searchTerm) && (
                                    <Button className="mt-4" onClick={() => clear(true)}>
                                        {__('Reset Filters', 'iarf-network')}
                                    </Button>
                                )}
                            </div>
                        )}
                    {!error && (
                        <DirectoryMemberCards
                            members={members}
                            view={view}
                            root={ROOT}
                            viewerId={Number(settings.user_id)}
                            administrator={
                                settings.is_site_admin === true ||
                                Number(settings.is_site_admin) === 1
                            }
                            wording={wording}
                        />
                    )}
                    {membersQuery.hasNextPage && !membersQuery.isPlaceholderData && !error && (
                        <div className="mt-8 flex justify-center">
                            <Button
                                disabled={membersQuery.isFetchingNextPage}
                                onClick={() => void membersQuery.fetchNextPage()}
                            >
                                {membersQuery.isFetchingNextPage
                                    ? __('Loading…', 'iarf-network')
                                    : __('Load More', 'iarf-network')}
                            </Button>
                        </div>
                    )}
                </>
            )}
        </>
    );
}
